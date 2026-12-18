# Chat architecture: what is stored, streamed, and sent to the LLM?

This document describes the typo3-agent chat pipeline from a developer's
point of view: the data model, the message schema, the three
representations of a conversation (DB, LLM, client stream), and the
sequence from "new chat" to "answer done".

---

## 1. Data model: what lives in the database?

A conversation is **one** `tx_agent_task` record plus an ordered list of
`tx_agent_message` records (one per turn).

### `tx_agent_task`: the conversation header

| Column                          | Type         | Content |
|---------------------------------|--------------|---------|
| `title`                         | varchar      | First 80 characters of the prompt (or the first attachment's name) |
| `prompt`                        | text         | The original user text from the "new chat" form, or the prompt of a task created in the List module or by an import. For chat tasks it is an input snapshot only, the canonical copy is the first `user` message. For a task without messages, `run()` builds the first `user` message from it |
| `status`                        | int          | `TaskStatus`: `0` Pending, `1` InProgress, `2` Ended, `3` Failed, `4` Cancelled |
| `result`                        | text         | Final assistant text, or `Error: …` (denormalized for the list view) |
| `cruser_id`                     | int          | Backend user who owns the task. The agent always acts as this user |
| `workspace_id`                  | int          | Workspace the task runs in. Never 0: Live is rejected |
| `context_table` / `context_uid` | varchar/int  | Record the chat was started from (page module, record list, FormEngine) |
| `return_url`                    | text         | Link back to the originating screen |
| `chat_messages`                 | int          | Inline relation to `tx_agent_message` (`foreign_field = task`, sorted by `sorting`), used by the backend record view. Count column only: `AgentMessageRepository` does not maintain it, and the code always reads messages via `tx_agent_message.task` |

### `tx_agent_message`: one row per conversation turn

| Column         | Type     | Content |
|----------------|----------|---------|
| `task`         | int      | UID of the owning `tx_agent_task` |
| `sorting`      | int      | Insertion order (`max + 256`); messages are loaded `ORDER BY sorting, uid` |
| `role`         | varchar  | `system` / `user` / `assistant` / `tool` |
| `content`      | longtext | Plain text. Non-string content would be stored JSON-encoded; in practice it is always text |
| `reasoning`    | longtext | Assistant reasoning text streamed by the provider (may be empty) |
| `tool_calls`   | json     | Assistant only: OpenAI-style `tool_calls` array, `NULL` otherwise |
| `tool_call_id` | varchar  | Tool only: ID of the call this message answers |
| `tool_name`    | varchar  | Tool only: name of the executed tool |
| `attachments`  | int      | TCA `type=file`. Files are real `sys_file_reference` rows (`tablenames=tx_agent_message`, `fieldname=attachments`); this column holds their count |

Messages are **append-only**: `AgentMessageRepository::append()` inserts
a new row, and nothing updates or deletes existing rows. Attachments are
never stored as bytes on the message. They are `sys_file` UIDs, either
files the user attached in the composer or binary tool output (e.g.
images returned by `ReadFile`) that `ToolConverterService` writes into
the non-public agent scratch storage.

### `tx_agent_task_change`: workspace audit trail

One row per record a tool created/changed in the workspace (`task_uid`,
`tablename`, `record_uid`, `workspace_record_uid`, `page_id`,
`workspace_page_id`). Written by `ChangeTracker::track()` after each tool
call and shown in the "Workspace changes" drawer of the chat view.

### Status transitions

```
            claim()  (CAS: status != InProgress)
Pending ─────────────────────────────────► InProgress
Ended / Failed / Cancelled ──────────────►     │
        (follow-up message)                    │ TaskStateMachine::trigger()
                                               │ (CAS: status == InProgress)
                       ┌───────────────────────┼──────────────────────┐
                       ▼                       ▼                      ▼
                    Ended                    Failed               Cancelled
               (TaskEvent::End)         (TaskEvent::Fail)     (TaskEvent::Cancel,
                                                               non-admins: own
                                                               tasks only)
```

- `AgentTaskRepository::claim()` acquires the lease. Because its predicate is
  `status != InProgress`, two processes cannot claim the same task at the
  same time. This is not a full guarantee of exclusive execution: see the
  reclaim below.
- `TaskStateMachine` only moves a task **out of** InProgress
  (`AgentTaskRepository::casFromInProgress()`), so a Cancel that arrives
  first is never overwritten by a later End/Fail.
- `AgentTaskRepository::reclaimStaleInProgressTasks()` (used by the
  `agent:run` CLI command) resets InProgress tasks whose `tstamp` is older
  than a timeout (`--timeout-seconds`, default 300) back to Pending.
  `claim()` and status changes set `tstamp`, and the running loop renews it
  as a heartbeat (`AgentService::heartbeat()` →
  `AgentTaskRepository::refreshLease()`): at the start of every iteration,
  after every tool call, and at most every 30 seconds while an LLM response
  streams. Any chunk of the stream counts, SSE keepalive comments included
  (`LlmService` reports it via the `$onActivity` callback). The heartbeat is
  a CAS on `status = InProgress` and on the `lease_token` that `claim()`
  wrote for this run, so it never revives a cancelled or finished task, and
  a run that was reclaimed cannot keep the lease of the next claim alive.
  The run's final `saveResult()` and End/Fail transition carry the same
  token, and `saveResult()` also requires `status = InProgress`: a reclaimed
  run cannot end or fail the run that took over, and a cancelled run does
  not write into the cancelled task. When its final transition is refused
  and the task is not cancelled, the run throws `LeaseLostException`, so the
  chat and `agent:run` report an error instead of "done". The cancellation
  check at the start of each iteration does the same when the task is no
  longer In Progress under this run's token. A failed heartbeat
  is only logged and does not abort the run. Because keepalives count, a
  stalled response could hold the lease forever; `LlmService::parseSseStream()`
  therefore aborts a stream 10 minutes (`$maxStreamSeconds`) after it started
  reading, which fails the task. It is a parser deadline, checked after each
  read: connecting and waiting for the response headers come on top.
- Between two heartbeats, up to 30 seconds plus the gap to the next chunk
  pass while streaming (the 60-second stream read timeout bounds the gap),
  plus the duration of the first tool call after the stream. The timeout of
  `agent:run` must therefore stay well above the longest single tool call
  plus 90 seconds. This assumes the heartbeat writes succeed: a failed
  write does not renew the lease, so a database outage longer than the
  timeout can also let the task be reclaimed. **Remaining limitation:** if
  a run misses its deadline (long tool call, long stream gap, failing
  heartbeat writes) and another process claims the task, the first run does
  not stop, because the status is InProgress for both; both runs then
  execute tools. Only its heartbeats, result and final status stop counting,
  because its token no longer matches.

---

## 2. The message schema (in memory)

`AgentMessageRepository::findByTask()` hydrates rows into associative
arrays. Optional keys are omitted when empty:

```
{
  uid:            int,                       // tx_agent_message.uid
  role:           'system' | 'user' | 'assistant' | 'tool',
  content:        string,

  // assistant only
  reasoning?:     string,
  tool_calls?:    [ { id: string, type: 'function',
                      function: { name: string, arguments: string /* JSON */ } } ],

  // tool only
  tool_call_id?:  string,
  tool_name?:     string,

  // user (composer uploads) or tool (binary tool output)
  attachments?:   [ int, … ]                  // sys_file UIDs, from sys_file_reference
}
```

`append()` takes the same shape (without `uid` and `attachments`). The
attachments are passed separately as a list of `sys_file` UIDs, and
`append()` creates the `sys_file_reference` rows itself.

---

## 3. Three views of the same conversation

The same messages exist in three representations. All are called
"messages", but they look different:

```
              ┌──────────────────────────────────────┐
              │  tx_agent_message rows (DB)          │  ◄── canonical
              │  + sys_file_reference (attachments)  │
              │  AgentMessageRepository::findByTask  │
              │  → attachments = [sys_file UIDs]     │
              └──────────────────────────────────────┘
                     │                        │
        ┌────────────┘                        └─────────────┐
        ▼                                                   ▼
┌───────────────────────────────┐   ┌──────────────────────────────────────┐
│ MessageLlmSerializer          │   │ AttachmentService::                  │
│   ::serialize()               │   │   hydrateAttachmentsForClient()      │
│                               │   │ + SSE events                         │
│ - drops uid, attachments      │   │                                      │
│ - images → image_url blocks   │   │ attachments → {uid, identifier,      │
│   (base64 data URI)           │   │   name, mime_type, size} objects     │
│ - every attachment → marker   │   │                                      │
│   block in the text content   │   │ llm_start, content_delta,            │
│                               │   │ reasoning_delta, tool_call_delta,    │
│                               │   │ user_message, assistant_message,     │
│                               │   │ tool_start, tool_result,             │
│                               │   │ change_tracked, done, error          │
└───────────────────────────────┘   └──────────────────────────────────────┘
        ▼                                                   ▼
  LlmService::chatCompletionStream                      Browser
  (OpenAI-compatible API,                     (chat-element.ts, handleSseEvent)
   e.g. OpenRouter)
```

### 3a. DB view (canonical)

The `tx_agent_message` rows are the source of truth. Every message is
written immediately: the assistant reply after each LLM call, each tool
result after each tool call. `runLoop()` reloads the full history from
the DB (`findByTask()`) before **every** LLM call, so the LLM always sees
exactly what is persisted. The show view (`ChatController::showAction`)
and the final `done` event read the same rows.

### 3b. LLM view (`MessageLlmSerializer::serialize`)

Built transiently before each LLM call and never persisted. Per message:

1. `uid` and `attachments` are removed. All other keys are passed
   through unchanged, including `reasoning` and `tool_name`.
2. If the message has attachments, each `sys_file` UID is resolved:
   - **Inline images** (PNG/JPEG/WebP/GIF up to
     `AttachmentService::MAX_IMAGE_BYTES`, 5 MB) become an OpenAI-style
     `{"type":"image_url","image_url":{"url":"data:<mime>;base64,…"}}`
     block. They still get a marker line flagged as "already inline", so
     the LLM knows the `sys_file` UID (for `uid_local`, choice UIs, etc.).
   - **Everything else** (PDF, Office, oversize images, unknown types)
     gets only a marker line. The LLM must call `ReadFile` to read it.
   - **Unresolvable** UIDs get a marker saying the file cannot be resolved.
3. `AttachmentService::mergeMarkersIntoContent()` appends a marker block
   to the text, introduced by `---` and a short instruction on how to use
   `ReadFile`. Each line looks like
   `- sys_file:<uid> — <combined identifier> (<mime>, <note>)`. The
   instruction and the notes are German strings in the code.
4. If there are image blocks, `content` becomes an array:
   `[{type:text, text:<text + markers>}, {type:image_url, …}, …]`.
   Otherwise `content` stays a plain string.

This applies to **every role**. A user message with uploaded images and
a `tool` message whose tool returned images (e.g. `ReadFile` on a PNG)
are both serialized with inline `image_url` blocks. Tool images do not
become a separate follow-up message.

`LlmService::buildRequestBody()` then adds `model`, `stream`, `tools`
(from `ToolConverterService::convertTools()`), provider server tools, and
the reasoning settings.

### 3c. Client view (SSE stream)

The browser receives the conversation as a stream of events rather than
a snapshot. Events are emitted through the `$progress` callback that
`ChatStreamController::streamMessageAction` passes to `AgentService::run()`.
`SseStream` writes each event as `event: <name>` / `data: <json>`.
Payload attachments are always client-hydrated objects, not bare UIDs:
`{uid, identifier, name, mime_type, size}`. A file that can no longer be
resolved comes as `{uid, name: 'sys_file:<uid>', unresolvable: true}`
without the other fields, so clients must not assume they are present.

| Event               | Emitted by / when                                                                 | Payload |
|---------------------|-----------------------------------------------------------------------------------|---------|
| `llm_start`         | `runLoop`, at the start of each iteration (before the LLM call)                   | `{}` |
| `content_delta`     | Each streamed text chunk                                                          | `text` |
| `reasoning_delta`   | Each streamed reasoning chunk                                                     | `text` |
| `tool_call_delta`   | Each streamed tool-call fragment (the client ignores it)                          | `index`, `id?`, `name?`, `arguments?` |
| `user_message`      | **Replay only** (`emitInitialContextEvents`): each persisted user message         | `message` |
| `assistant_message` | After each LLM reply is persisted; also during replay for persisted assistant messages | `message` |
| `tool_start`        | Before a tool runs; during replay once per `tool_calls` entry                     | `tool_call_id`, `tool_name`, `arguments` |
| `change_tracked`    | `ChangeTracker::track()` recorded a workspace change (sent **before** `tool_result`) | `tablename`, `record_uid`, `workspace_record_uid`, `page_id`, `workspace_page_id`, `task_uid` |
| `tool_result`       | After the tool message is persisted; during replay for persisted tool messages    | `tool_call_id`, `tool_name`, `content`, `attachments` |
| `done`              | `ChatStreamController`, after `run()` returns                                     | `status` (always `2`), `messages` (full hydrated list from the DB) |
| `error`             | `ChatStreamController`, on an exception, unknown/foreign task, or empty input     | `error`, `status` (`3`) |

The client builds its own local message list from these events. For a
follow-up, the user bubble is added optimistically before the request.
On `done`, the local list is **replaced** by the authoritative `messages`
payload (after `mergeToolResults()` folds tool messages into their
assistant's `tool_calls`), so after a `done` event the browser view
matches the DB view, with one exception: the merge keeps only the
`content` of each tool result, so attachments of tool results are not
shown after `done`. A stream that ends without `done` (Stop
button, `error`, lost connection) leaves the local list as it was: it may
hold a partial assistant message while the server keeps persisting. The
DB view is restored the next time the chat is loaded.

---

## 4. Lifecycle of a conversation

All routes are sub-routes of the backend module `web_typo3_agent_tasks`
(`Configuration/Backend/Modules.php`, path `/module/agent/tasks`; the module
keeps its historic identifier although it now sits in the *AI Agent* group).
Attachment preflight and preview live in `Configuration/Backend/AjaxRoutes.php`
(`AttachmentController`).

```
USER (browser)             HTTP / SSE                 SERVER                                  LLM
══════════════             ══════════                 ══════                                  ═══

(1) POST prompt+attachments ─────────────────►  ChatController::newAction
    route …tasks.new                            │   refuses Live workspace (redirect to list)
    body: {message, table, uid,                 │   AgentTaskRepository::insert(…)  → status = Pending
           return_url, attachments:"[json]"}    │
                                                │   AgentService::persistInitialMessages(…)
                                                │     append {system}   (config systemPrompt
                                                │                         + instructions + hints)
                                                │     append {user, prompt} + sys_file_reference rows
                                                │     run GetPage / ReadTable once (if context exists)
                                                │     append {assistant, "loading context…",
                                                │             tool_calls:[GetPage?, ReadTable?]}
                                                │     append {tool, GetPage result}
                                                │     append {tool, ReadTable result}
                                                ▼
                                              302 → …tasks.show?task=N
                      ◄──────────────────────


(2) GET …tasks.show  ───────────────────────►  ChatController::showAction
                                                │   isNewTask = status == Pending
                                                │   messages  = isNewTask ? [] : hydrated findByTask()
                                                ▼
                      ◄── HTML: <hn-agent-chat auto-start="1"
                                               initial-messages="[]"
                                               stream-uri="…streamMessage?task=N"
                                               cancel-uri="…cancelMessage?task=N" …>


(3) firstUpdated() → doAutoStart()
    (skipped if task workspace ≠ active workspace)
    POST …streamMessage ═══════════════════►  ChatStreamController::streamMessageAction
    body: {message:""}                          │   isInitialProcessing = Pending && no message && no attachments
                                                │   ── AgentService::run(task, null, $send) ──
                                                │   ├ setupBackendUserContext(cruser_id, workspace_id)
                                                │   │   (no owner or Live → rejectTask → Failed)
                                                │   ├ isFresh = status == Pending
                                                │   ├ claim()  → InProgress
                                                │   ├ emitInitialContextEvents(findByTask())
      SSE ◄── user_message                      │   │   (system skipped; no tool is re-executed)
      SSE ◄── assistant_message (context turn)  │   │
      SSE ◄── tool_start  × N                   │   │
      SSE ◄── tool_result × N                   │   │
                                                │   └ runLoop():
                                                │       FOR iteration < maxIterations (default 20):
                                                │         status != InProgress → return (cancelled)
      SSE ◄── llm_start                         │         messages = findByTask()
                                                │         payload  = MessageLlmSerializer::serialize(messages)
                                                │         LlmService::chatCompletionStream ════════════════►  provider
      SSE ◄── content_delta / reasoning_delta   │              ◄──────── streamed chunks ──────────────────
      SSE ◄── tool_call_delta                   │
                                                │         append {assistant, content, reasoning?, tool_calls?}  ◄── PERSIST
      SSE ◄── assistant_message                 │
                                                │         no tool_calls → break
                                                │         FOR each tool_call:
      SSE ◄── tool_start                        │           result = ToolConverterService::executeToolCall()
      SSE ◄── change_tracked (if any)           │           ChangeTracker::track()  → tx_agent_task_change
                                                │           append {tool, content, tool_name}
                                                │                  + result attachments                  ◄── PERSIST
      SSE ◄── tool_result                       │
                                                │       END FOR
                                                │       saveResult(last assistant text)
                                                │       TaskStateMachine: End  (or Fail when the
                                                │                          iteration limit was hit)
      SSE ◄── done {messages:[…]}  ─────────────┘
      (client replaces its local list with the payload)


(4) User sends a follow-up
    POST …streamMessage ═══════════════════►  ChatStreamController::streamMessageAction
    body: {message, attachments:"[json]"}       │   isInitialProcessing = false
                                                │   ── AgentService::run(task, message, $send, attachments) ──
                                                │   ├ setupBackendUserContext(…)
                                                │   ├ fileUids = resolveClientAttachmentsToFileUids(raw)
                                                │   ├ append {user, message} + sys_file_reference rows   ◄── PERSIST
                                                │   ├ claim()  → InProgress  (from Ended/Failed/Cancelled)
                                                │   └ runLoop()   // identical to (3), no replay
                                                ▼
```

### Cancellation, disconnects, failures

- **Stop button**: the client POSTs to `…cancelMessage` (`keepalive`) and
  aborts its fetch. `ChatStreamController::cancelMessageAction` fires
  `TaskEvent::Cancel` (InProgress → Cancelled). `runLoop()` checks the
  status only at the start of each iteration. A running LLM call is
  finished first, and **every tool call of that LLM response still runs**,
  not only the one that was running when Stop arrived. Those later tools
  can still change workspace records. Messages persisted so far are
  kept.
- **Closing the tab is not a cancel.** `SseStream` sets
  `ignore_user_abort(true)` and stops writing once the connection is
  gone. The loop runs to completion and persists everything.
- **Exceptions** in the loop: `saveResult('Error: …')`, `TaskEvent::Fail`,
  rethrow. The controller turns this into an SSE `error` event. Request
  validation errors (invalid task, empty message) are also SSE `error`
  events, not HTTP errors.
- **Iteration limit** (`maxIterations` extension setting, default 20): the
  result is prefixed with `[Agent stopped: …]` and the task ends as
  Failed. The SSE `done` event is still sent with `status: 2`.

---

## 5. `isInitialProcessing`: the central trigger

In `ChatStreamController::streamMessageAction`, one condition decides
whether the agent processes a fresh task or appends a follow-up:

```
isInitialProcessing := task.status == Pending
                       && trim(message) == ""
                       && attachments == []
```

- `true` → `AgentService::run($taskUid, null, $send)`. The initial
  conversation that `newAction` persisted is replayed to the client by
  `emitInitialContextEvents()` (only when the task was Pending before
  `claim()`), and then the loop starts.
- `false` with an empty message and no attachments → SSE `error`
  "Empty message".
- otherwise → `AgentService::run($taskUid, $message, $send, $attachments)`.
  The user message is appended first, then `claim()` and the loop run.

For chat tasks the initial conversation is **built in `newAction`**
(`AgentService::persistInitialMessages()` runs `GetPage`/`ReadTable` once
and writes the result to `tx_agent_message`). Auto-start therefore never
re-executes tools: `run()` only loads and replays.

Tasks created in the List module or by an import have no messages. For
them, `run()` calls `persistInitialMessages()` itself after `claim()`,
which reads `tx_agent_task.prompt` and runs the context tools. It does so
in one transaction that starts with `AgentTaskRepository::confirmLease()`:
the lease update locks the task row until the commit, so a run that lost
the task cannot add a conversation to its successor's, and a failed build
leaves no partial conversation that a retry would take as complete.

The `agent:run` CLI command uses the same entry point
(`run($uid, null, $progress)`) for Pending tasks, without SSE.

---

## 6. Upgrading from the JSON column

Older versions stored the whole conversation as a JSON array in
`tx_agent_task.messages`. The upgrade wizard
`MigrateTaskMessagesUpdateWizard` (`agent_migrateTaskMessages`) converts
it into `tx_agent_message` rows. It reads the column under its original
name or as `zzz_deleted_messages`, turns attachment refs into
`sys_file_reference` rows, flattens multimodal tool content to text,
derives `tool_name` from the preceding `tool_calls`, fills the
`chat_messages` counter, and NULLs the legacy value. A task is skipped and
keeps its legacy value when that value is not a non-empty JSON array or
object, or when none of its entries decodes to an array; the wizard
reports it and still finishes successfully. Otherwise every entry that
decodes to an array is migrated, even one that is not a valid message,
and all other entries are dropped without a report, so the column should
be backed up before the wizard runs. Each task is migrated
in one transaction, so the three tables must use the same database
connection; the wizard refuses to run otherwise. The order of the upgrade
steps is described in the 0.2.0 section of [CHANGELOG.md](../../CHANGELOG.md).

---

## 7. Glossary

- **Synthetic context turn**: the assistant message with `GetPage` /
  `ReadTable` `tool_calls` (IDs `page_context_<pid>`,
  `record_context_<table>_<uid>`) plus its tool results, which
  `persistInitialMessages()` appends **after** the user prompt. The LLM
  then "knows" the working context without a real round trip.
  `ReadTable` is skipped when the context record is the page itself.
- **Replay** (`emitInitialContextEvents`): streams every persisted
  non-system message of a Pending task as `user_message` /
  `assistant_message` / `tool_start` / `tool_result` events. The UI then
  shows the initial conversation as live activity, and the live and
  reload renderings are identical. This is why `showAction` leaves
  `initial-messages` empty for Pending tasks; otherwise the user bubble
  would appear twice.
- **Fresh vs. resume**: decided by `task.status` before `claim()`.
  Pending means the agent has never run (or the task was reclaimed after
  a timeout), so the history is replayed. Any other status means no
  replay; the client already has the history via `initial-messages`.
- **Attachments**: always `sys_file` UIDs linked through
  `sys_file_reference`. They are turned into `image_url` blocks and
  markers for the LLM (`MessageLlmSerializer`), and into
  `{uid, identifier, name, mime_type, size}` objects for the browser
  (`AttachmentService::hydrateAttachmentsForClient`).
- **Scratch storage**: non-public FAL storage (`AgentScratchStorage`,
  `var/agent-scratch/`) for chat uploads and binary tool output. A file
  must be promoted to a public storage (`PromoteScratchFile`, or
  automatically when `WriteTable` writes it as a `sys_file_reference`,
  via `BeforeRecordWriteEvent`) before a regular record can use it. Other
  write paths (DataHandler, direct SQL) do not promote it.
- **Lease**: the InProgress status and the `lease_token` set by `claim()`,
  kept alive by the loop's heartbeat on `tstamp`. Only the lease holder runs
  the loop, unless
  one step runs longer than the reclaim timeout of `agent:run` without a
  heartbeat (see section 1); terminal transitions go through
  `TaskStateMachine`.
