# Changelog

All notable changes to this extension are documented here. Versions before
0.2.0 are listed on the [GitHub releases page](https://github.com/hauptsacheNet/typo3-agent/releases).

## 0.2.0 – unreleased

### Upgrading from 0.0.3

Read this section completely before you update. Your chats, agent instructions
and permissions survive the update if you follow these steps in this order.

1. **Check task owners and their workspaces** (see "Tasks need an owner and a
   workspace" below). Tasks without a valid owner fail after the update:

   ```sql
   SELECT uid, title, status FROM tx_agent_task
   WHERE deleted = 0
     AND (cruser_id = 0 OR cruser_id NOT IN (SELECT uid FROM be_users WHERE deleted = 0));
   ```

   Tasks whose owner has no workspace fail as well. Admins always get one; for
   the other owners, this lists the users to check:

   ```sql
   SELECT DISTINCT u.uid, u.username FROM tx_agent_task t
   JOIN be_users u ON u.uid = t.cruser_id
   WHERE t.deleted = 0 AND t.workspace_id = 0 AND u.deleted = 0 AND u.admin = 0;
   ```

   Each of these users needs write access to a workspace, or access to the
   *Workspaces* module so the agent can create one. Tasks that are still
   rejected after the update say so in their result ("would run in the Live
   workspace"); nothing is changed in Live.

2. **Stop the agent before you update.** A run of the old version and one of
   the new version must not work on the same task: the old version does not
   maintain the new lease token. Until step 5 is done:
   - disable the `agent:run` scheduler task and wait until no `agent:run`
     process is left;
   - lock the backend for editors (`vendor/bin/typo3 backend:lock`), so no
     chat can start or continue a run;
   - make sure no old run is still working, also not on a task that is
     already *Cancelled*: a cancelled run only stops after its current step.
     Restarting PHP-FPM or the web server ends all of them.

   Unlock the backend again with `vendor/bin/typo3 backend:unlock`.

   Classic installations only: chat uploads in `var/agent-scratch/` lie
   inside the web root, and the folder is only protected once the upgrade
   wizard `agent_protectScratchStorage` ran in step 5. The wizard writes a
   `.htaccess`, which nginx and Apache with `AllowOverride None` ignore. On
   those servers, deny access to `var/agent-scratch/` in the server
   configuration before you update (see "Files: uploads and where they end
   up" in the README). On Apache with `.htaccess` support, either do the same
   or keep the site unreachable until step 5 is done.

3. **Update the extension.**
   - Composer: raise the version constraint, a plain `composer update` keeps a
     constraint like `^0.0.3` on 0.0.x. The parser libraries are no longer
     installed automatically (see "Reading PDF and Office files" below), so
     require the ones you need in the same command:

     ```bash
     composer require "hn/typo3-agent:^0.2" --with-all-dependencies \
         smalot/pdfparser \
         phpoffice/phpword \
         phpoffice/phpspreadsheet \
         phpoffice/phppresentation
     ```

     `smalot/pdfparser` reads PDFs, `phpoffice/phpword` DOCX, ODT and RTF,
     `phpoffice/phpspreadsheet` spreadsheets and `phpoffice/phppresentation`
     presentations (it installs PhpSpreadsheet too). Leave out what you don't
     need. If your `composer.json` requires `hn/typo3-mcp-server` itself, remove
     that requirement or make sure it allows 0.6.1 or newer.

   - Classic installation: update the extension in the Extension Manager. The
     TER package bundles all parser libraries.

4. **Update the database schema, but do not remove anything yet.** Run
   `vendor/bin/typo3 extension:setup`, or use *Maintenance › Analyze Database
   Structure* and apply only the "Add" and "Change" steps. Then flush all
   caches with `vendor/bin/typo3 cache:flush` (or *Maintenance › Flush TYPO3
   and PHP Cache*): until then, the backend keeps the labels cached by 0.0.3
   and shows `LLL:EXT:agent/…` instead of "AI Agent" and "Instructions" in the
   module menu.

   > **Warning:** do not run "Remove" or "Drop" steps before step 5. The chat
   > histories are still stored in the old `tx_agent_task.messages` column. If
   > your deployment runs a full schema update including drops (for example
   > `database:updateschema "*"` of typo3_console), restrict it to safe changes for this update,
   > or the chat histories are lost.

5. **Run the upgrade wizards** right after the schema update, before editors
   continue their chats. Back up the `tx_agent_task.messages` column first:
   the wizard migrates every entry of the value that decodes to an array,
   even one that is not a valid message, and drops all other entries
   without reporting them.
   Run the wizards in the Install Tool (*Upgrade › Upgrade Wizard*) or on
   the command line:

   ```bash
   vendor/bin/typo3 upgrade:run agent_migrateTaskMessages
   vendor/bin/typo3 upgrade:run agent_grantInstructionsModule
   vendor/bin/typo3 upgrade:run agent_protectScratchStorage
   ```

   - `agent_migrateTaskMessages` moves every chat history into the new
     `tx_agent_message` records. Chats that were already continued after the
     update keep their old history in front of the new messages.
   - `agent_grantInstructionsModule` grants the new *AI Agent › Instructions*
     module to every backend group and user that may use the task module.
     Revoke it afterwards from groups that should not see the instructions.
   - `agent_protectScratchStorage` writes a `.htaccess` that denies web
     access into `var/agent-scratch/`, where chat uploads are stored. In
     classic installations this folder lies inside the web root.

6. **Clean up.** Once the wizards ran, the emptied `messages` column can be
   removed with the "Remove" steps of *Analyze Database Structure*. First check
   the output of `agent_migrateTaskMessages`: it ends with "Migrated N task(s),
   skipped M." and names each skipped task. A task is skipped when its legacy
   value is not a non-empty JSON array or object, or none of its entries
   decodes to an array; the wizard leaves such a value in the column.
   Saving those values keeps a copy, but does not restore the chat. To
   restore a skipped task, turn its value into a JSON list of message objects
   (a single object, for example, wrapped in `[ ]`), mark the wizard as undone
   with `vendor/bin/typo3 upgrade:mark:undone agent_migrateTaskMessages` and
   run it again. It only touches tasks that still have a legacy value. Remove
   the column only after that.

### Breaking changes

#### Tasks need an owner and a workspace

In 0.0.3, a task without a valid owner (`cruser_id` 0 or a deleted user) ran as
a built-in admin in the Live workspace, so its changes went public immediately.
The same happened when the owner had no workspace. Such tasks are now set to
*Failed* before the agent starts, with the reason in the task result.

This affects tasks created in the List module before this version (TYPO3 12+
no longer fills `cruser_id`), backend users without workspace access, and own
integrations that insert tasks without `cruser_id`. Tasks created in the chat
module are not affected, and new tasks created in the List module now get their
creator and workspace automatically.

To run an affected task: set `cruser_id` to an existing backend user, give that
user access to a workspace, then start it again with
`vendor/bin/typo3 agent:run --task=<uid>`.

#### Reading PDF and Office files needs optional packages (Composer)

`smalot/pdfparser`, `phpoffice/phpword`, `phpoffice/phpspreadsheet` and
`phpoffice/phppresentation` moved from `require` to `suggest`. Without them the
agent reports which package is missing when it is asked to read such a file.
Images and plain text (TXT, Markdown, HTML) work without extra packages.

This also makes the extension installable next to extensions that need
PhpSpreadsheet 5, such as powermail
([#11](https://github.com/hauptsacheNet/typo3-agent/issues/11)). PhpPresentation
cannot be installed next to PhpSpreadsheet 5 yet, so presentations cannot be read
in that setup.

#### Agent tools are no longer available to external MCP clients

0.0.3 registered its file tools (`GetFileInfo`, `ReadDocument`, `ReadPdfText`,
`ReadPresentation`, `ReadSpreadsheet`, `ViewImage`, `ViewPdfPage` and
`GetInstruction`) in the MCP server of `hn/typo3-mcp-server`, so external MCP
clients could call them. The agent's tools are now internal to the agent. To
expose one anyway, tag its service with `mcp.tool` in your own
`Services.yaml`.

#### Instructions have their own module

The backend module is now a module group **AI Agent** with the submodules
**Tasks** and **Instructions**. The task module keeps its identifier
`web_typo3_agent_tasks`, so existing permissions stay valid, but its URL changed
to `/module/agent/tasks` and old bookmarks no longer work. Run the
`agent_grantInstructionsModule` wizard (see above) so editors keep seeing the
instructions.

#### Requirements

- PHP 8.2 or newer (was 8.1).
- `hn/typo3-mcp-server` 0.6.1 or newer, below 1.0 (was any version).

### Changed configuration

- **Model** is a free-text field now. The default changed from
  `anthropic/claude-haiku-4.5` to `anthropic/claude-haiku-5.5`. Installations
  that saved their settings keep the model they stored.
- **Reasoning effort** is sent in the format of the configured provider:
  `reasoning: {effort}` for OpenRouter, a top-level `reasoning_effort` for
  OpenAI, Mistral, Cortecs and unknown hosts. If your provider rejects
  `reasoning_effort`, set the option to `off`. The new value `none` sends
  `none` and disables reasoning; OpenAI requires it for tool calls through
  Chat Completions from GPT-5.4 on.
- **Web fetch** is only sent to providers that offer it (currently
  openrouter.ai, not its regional endpoints). Other providers ignore the setting
  instead of failing the request.
- New option **pdfimages Binary Path** enables extracting images from PDFs with
  poppler-utils `pdfimages`.

### Added

- Chat histories are stored as `tx_agent_message` records with real file
  references for attachments.
- One `ReadFile` tool replaces the seven format-specific file tools. It reads
  images, PDFs (as text or one page as image), spreadsheets, text documents and
  presentations.
- `ExtractImages` pulls images embedded in Office files and PDFs into the
  agent's scratch storage. `PromoteScratchFile` copies scratch files into a
  public folder when the agent uses them in a record.
- Uploads from the chat go into a non-public scratch storage under
  `var/agent-scratch/`. The extension creates the file storage "Agent Scratch"
  for it on first use.
- Large images are scaled down before they are sent to the model.
- The agent can ask questions with clickable choices in the chat.
- Images in the chat open in a lightbox.
- Provider profiles for OpenRouter, OpenAI, Mistral and Cortecs.
- The new-task prompt above the Page module, List module and record forms is a
  collapsible card. The collapsed state is stored per user.

### Fixed

- `agent:run` is much less likely to start a second, concurrent run of a task
  that is still running. A running task now renews its lease while it works,
  so `--timeout-seconds` counts from the last activity instead of the start
  of the run. Keep it well above the longest single tool call plus 90
  seconds: if a tool call or a gap in the AI response lasts longer, a second
  run can still start while the first one keeps working. The same happens
  when the renewal itself fails for that long, e.g. during a database
  outage; a failed renewal is only logged. The renewal, the result and the
  final status are bound to the run that claimed the task (new column
  `tx_agent_task.lease_token`, added by the schema update), so a run that
  was reclaimed can no longer end or fail the run that took over. Such a run
  now reports an error ("taken over by another run") instead of claiming
  that the task is done, also when it notices the takeover only at the start
  of its next step, and a run that was cancelled no longer writes an error
  into the cancelled task.
- The streaming of a single AI response is aborted after 10 minutes, and the
  task fails. The limit counts from the start of the streamed answer; the
  whole request can take somewhat longer. Before, a response that a provider
  or proxy kept open without sending content could keep a task *In Progress*
  indefinitely.
- Tasks created in the List module or by an import now get their initial
  conversation (system prompt, their prompt, page and record context) when
  `agent:run` starts them. Before, their prompt did not reach the AI. The
  conversation is written in one transaction: if that fails, nothing is
  kept, and a retry with `agent:run --task` builds it again.
- The agent scratch storage (`var/agent-scratch/`, chat uploads and tool
  output) now contains a `.htaccess` that denies web access; the upgrade
  wizard `agent_protectScratchStorage` writes it right at the update. In
  classic installations this folder lies inside the web root, and the storage
  refuses to work if the file cannot be written; in Composer installations
  the folder is outside the web root and the file is only a fallback. Deny access to
  it in the server configuration wherever the `.htaccess` has no effect: on
  Apache with `AllowOverride None` and on web servers other than Apache (see
  README).
- The new-task prompt is hidden for users without any workspace instead of
  asking them to switch to a workspace they cannot select.
- The workspace overview in the chat no longer fails when a changed record sits
  on a page that was deleted.
- The split module layout (chat view) no longer scrolls horizontally on
  TYPO3 14.3.
- TER package: the bundled PDF and Office parsers keep working after the first
  request. The fallback autoloader was only found while the TYPO3 caches were
  empty.
- TER package on TYPO3 14.3: the Extension Manager keeps the dependency on
  EXT:mcp_server and no longer reads the deprecated `ext_emconf.php`.
