<?php

declare(strict_types=1);

namespace Hn\Agent\Service;

use Hn\Agent\Domain\AgentInstructionRepository;
use Hn\Agent\Domain\AgentMessageRepository;
use Hn\Agent\Domain\AgentTaskRepository;
use Hn\Agent\Domain\LeaseLostException;
use Hn\Agent\Domain\TaskEvent;
use Hn\Agent\Domain\TaskStateMachine;
use Hn\Agent\Domain\TaskStatus;
use Hn\Agent\MCP\AgentToolRegistry;
use Hn\McpServer\Service\WorkspaceContextService;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Configuration\Tca\TcaFactory;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\UserAspect;
use TYPO3\CMS\Core\Context\WorkspaceAspect;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;

class AgentService implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    /**
     * Minimum gap between two lease heartbeats sent while an LLM response is
     * streaming (see heartbeat()). Well below the 300 s default of
     * `agent:run --timeout-seconds`, and coarse enough that a response with
     * hundreds of deltas costs only a handful of UPDATEs.
     */
    protected int $streamHeartbeatIntervalSeconds = 30;

    private int $lastHeartbeatAt = 0;

    /** Token of the current run's claim (AgentTaskRepository::claim()). */
    private string $leaseToken = '';

    public function __construct(
        private readonly LlmService $llmService,
        private readonly ToolConverterService $toolConverterService,
        private readonly AgentToolRegistry $toolRegistry,
        private readonly ExtensionConfiguration $extensionConfiguration,
        private readonly ConnectionPool $connectionPool,
        private readonly AgentTaskRepository $repository,
        private readonly AgentMessageRepository $messageRepository,
        private readonly TaskStateMachine $stateMachine,
        private readonly AttachmentService $attachmentService,
        private readonly MessageLlmSerializer $llmSerializer,
        private readonly AgentInstructionRepository $instructionRepository,
        private readonly InstructionTextFormatter $instructionTextFormatter,
        private readonly ChangeTracker $changeTracker,
    ) {}

    /**
     * Run the agent for an existing task — either to process its initial
     * conversation (no $userMessage) or to append a follow-up message and
     * continue the chat.
     *
     * Initial-processing path ($userMessage === null):
     *   - Claims the task atomically from its current status.
     *   - For fresh (Pending) tasks the persisted messages already contain a
     *     synthetic assistant turn with pre-loaded GetPage/ReadTable context;
     *     those turns are streamed to the UI via $progress so live-stream and
     *     reload-view render identically.
     *
     * Follow-up path ($userMessage !== null):
     *   - Appends a new user message (and optional attachment refs) to
     *     tx_agent_message, creating sys_file_reference rows for the files.
     *   - Then acquires the lease via claim(). The lease CAS
     *     (status != InProgress) guards against concurrent follow-ups.
     *
     * Both paths converge in runLoop() (LLM call → tool execution → repeat).
     *
     * @param callable(string, array): void|null $progress Invoked with (string $event, array $data).
     * @param array<int, array{uid?: int|string, identifier?: string, name?: string}> $attachments
     *        Only consumed on the follow-up path.
     * @return list<array<string, mixed>> The full updated messages array (after runLoop).
     */
    public function run(
        int $taskUid,
        ?string $userMessage = null,
        ?callable $progress = null,
        array $attachments = [],
    ): array {
        $task = $this->repository->findByUid($taskUid);
        if ($task === false) {
            throw new \RuntimeException('Task with UID ' . $taskUid . ' not found.');
        }

        $workspaceId = $this->setupBackendUserContext((int)($task['cruser_id'] ?? 0), (int)($task['workspace_id'] ?? 0));
        if ($workspaceId === null) {
            $this->rejectTask($taskUid, sprintf(
                'Task #%d has no valid owner (cruser_id = %d). The agent always acts as the backend user who owns the task;'
                . ' set cruser_id to an existing backend user.',
                $taskUid,
                (int)($task['cruser_id'] ?? 0),
            ));
        }
        if ($workspaceId === 0) {
            $this->rejectTask($taskUid, sprintf(
                'Task #%d would run in the Live workspace, where changes are public immediately.'
                . ' Give backend user #%d access to a workspace (or set workspace_id on the task).',
                $taskUid,
                (int)$task['cruser_id'],
            ));
        }

        $pid = (int)($task['pid'] ?? 0);

        if ($userMessage !== null) {
            // Follow-up: resolve attachments under the task's BE_USER (not the request context),
            // append the new user message, then claim the lease.
            $fileUids = $this->attachmentService->resolveClientAttachmentsToFileUids($attachments);
            $this->messageRepository->append(
                $taskUid,
                $pid,
                ['role' => 'user', 'content' => $userMessage],
                $fileUids,
            );

            $leaseToken = $this->repository->claim($taskUid);
            if ($leaseToken === null) {
                throw new \RuntimeException('Task #' . $taskUid . ' could not be claimed (already in progress by another process?).');
            }
            $this->leaseToken = $leaseToken;
        } else {
            // Initial processing. Pending = the agent has never run. Tasks
            // created in the chat module already have their initial
            // conversation (system + user + synthetic GetPage/ReadTable).
            $isFreshTask = (int)$task['status'] === TaskStatus::Pending->value;

            $leaseToken = $this->repository->claim($taskUid);
            if ($leaseToken === null) {
                throw new \RuntimeException('Task #' . $taskUid . ' could not be claimed (already in progress by another process?).');
            }
            $this->leaseToken = $leaseToken;

            // Tasks created in the List module or by an import only have a
            // title and a prompt: build their conversation now. It is
            // written in one transaction that first confirms this run's
            // lease, so a failed build leaves no partial conversation, and
            // a run that lost the task cannot add to its successor's.
            if ($this->messageRepository->findByTask($taskUid) === []) {
                try {
                    $this->connectionPool->getConnectionForTable('tx_agent_message')->transactional(
                        function () use ($taskUid, $pid, $task): void {
                            if (!$this->repository->confirmLease($taskUid, $this->leaseToken)) {
                                throw new LeaseLostException(sprintf(
                                    'Task #%d was taken over by another run before its conversation was created.',
                                    $taskUid,
                                ));
                            }
                            $this->persistInitialMessages(
                                $taskUid,
                                $pid,
                                (string)($task['context_table'] ?? ''),
                                (int)($task['context_uid'] ?? 0),
                                (string)($task['prompt'] ?? ''),
                            );
                        },
                    );
                } catch (\Throwable $e) {
                    $this->repository->saveResult($taskUid, 'Error: ' . $e->getMessage(), $this->leaseToken);
                    $this->stateMachine->trigger($taskUid, TaskEvent::Fail, $this->leaseToken);
                    throw $e;
                }
            }

            if ($isFreshTask && $progress !== null) {
                $messages = $this->messageRepository->findByTask($taskUid);
                $this->emitInitialContextEvents($messages, $progress);
            }
        }

        return $this->runLoop($taskUid, $pid, $progress);
    }

    /**
     * Core agent loop: call LLM, execute tool calls, repeat until done or max iterations.
     *
     * Caller must ensure: task is claimed (status=1), BE_USER context is set up.
     *
     * @param callable(string, array): void|null $progress
     * @return list<array<string, mixed>>
     */
    private function runLoop(int $taskUid, int $pid, ?callable $progress): array
    {
        try {
            $tools = $this->toolConverterService->convertTools($this->toolRegistry);

            $config = $this->extensionConfiguration->get('agent');
            $maxIterations = (int)($config['maxIterations'] ?? 20);
            $reachedLimit = false;

            for ($iteration = 0; $iteration < $maxIterations; $iteration++) {
                $this->heartbeat($taskUid);

                // Cooperative cancellation point. The cancel endpoint flips
                // status from InProgress to Cancelled via TaskStateMachine;
                // we see that on the next iteration and bail. A task that
                // was reclaimed, or claimed by another run meanwhile, is not
                // this run's anymore: assertRunStillOwnsTask() reports that.
                $current = $this->repository->findByUid($taskUid);
                if ($current === false) {
                    return [];
                }
                if ((int)$current['status'] !== TaskStatus::InProgress->value
                    || (string)($current['lease_token'] ?? '') !== $this->leaseToken
                ) {
                    $this->assertRunStillOwnsTask($taskUid);
                    return $this->messageRepository->findByTask($taskUid);
                }

                if ($progress !== null) {
                    $progress('llm_start', []);
                }

                // Every chunk the stream delivers, keepalive comments
                // included, renews the lease, also without a progress
                // listener (CLI), so a long LLM response is not mistaken
                // for a dead run (see heartbeat()).
                $onActivity = function () use ($taskUid): void {
                    $this->heartbeat($taskUid, throttled: true);
                };
                $onDelta = $progress === null ? null : function (string $deltaType, array $payload) use ($progress): void {
                    if ($deltaType === 'content') {
                        $progress('content_delta', ['text' => $payload['text'] ?? '']);
                        return;
                    }
                    if ($deltaType === 'reasoning') {
                        $progress('reasoning_delta', ['text' => $payload['text'] ?? '']);
                        return;
                    }
                    if ($deltaType === 'tool_call') {
                        $progress('tool_call_delta', $payload);
                    }
                };

                $messages = $this->messageRepository->findByTask($taskUid);
                $llmPayload = $this->llmSerializer->serialize($messages);

                $assistantMessage = $this->llmService->chatCompletionStream(
                    $llmPayload,
                    $tools,
                    $onDelta,
                    $onActivity,
                );

                $this->messageRepository->append($taskUid, $pid, $assistantMessage);

                if ($progress !== null) {
                    $progress('assistant_message', [
                        'message' => $this->attachmentService->hydrateAttachmentsForClient([$assistantMessage])[0],
                    ]);
                }

                $toolCalls = $assistantMessage['tool_calls'] ?? null;
                if (empty($toolCalls)) {
                    break;
                }

                foreach ($toolCalls as $toolCall) {
                    $toolName = $toolCall['function']['name'] ?? '';
                    $toolArguments = $toolCall['function']['arguments'] ?? '{}';
                    $toolCallId = $toolCall['id'] ?? '';

                    if ($progress !== null) {
                        $progress('tool_start', [
                            'tool_call_id' => $toolCallId,
                            'tool_name' => $toolName,
                            'arguments' => $toolArguments,
                        ]);
                    }

                    $toolResult = $this->toolConverterService->executeToolCall(
                        $this->toolRegistry,
                        $toolName,
                        $toolArguments,
                        $taskUid,
                    );

                    $this->heartbeat($taskUid);

                    $change = $this->changeTracker->track($taskUid, $toolResult['text']);
                    if ($change !== null && $progress !== null) {
                        $progress('change_tracked', $change);
                    }

                    $this->messageRepository->append(
                        $taskUid,
                        $pid,
                        [
                            'role' => 'tool',
                            'tool_call_id' => $toolCallId,
                            'tool_name' => $toolName,
                            'content' => $toolResult['text'],
                        ],
                        $toolResult['attachments'],
                    );

                    if ($progress !== null) {
                        $progress('tool_result', [
                            'tool_call_id' => $toolCallId,
                            'tool_name' => $toolName,
                            'content' => $toolResult['text'],
                            'attachments' => $this->attachmentService->hydrateAttachmentsForClient([
                                ['attachments' => $toolResult['attachments']],
                            ])[0]['attachments'] ?? [],
                        ]);
                    }
                }

                if ($iteration === $maxIterations - 1) {
                    $reachedLimit = true;
                }
            }

            $finalMessages = $this->messageRepository->findByTask($taskUid);
            $result = $this->extractResult($finalMessages);

            if ($reachedLimit) {
                $result = '[Agent stopped: reached maximum of ' . $maxIterations . ' iterations]'
                    . ($result !== '' ? "\n\n" . $result : '');
            }
            // Bound to this run's claim: if the task was reclaimed and
            // claimed again meanwhile, the result belongs to that run.
            $this->repository->saveResult($taskUid, $result, $this->leaseToken);
            if (!$this->stateMachine->trigger($taskUid, $reachedLimit ? TaskEvent::Fail : TaskEvent::End, $this->leaseToken)) {
                $this->assertRunStillOwnsTask($taskUid);
            }

            return $finalMessages;
        } catch (\Throwable $e) {
            $this->repository->saveResult($taskUid, 'Error: ' . $e->getMessage(), $this->leaseToken);
            $this->stateMachine->trigger($taskUid, TaskEvent::Fail, $this->leaseToken);
            throw $e;
        }
    }

    /**
     * Called when the final transition of a run was refused. A cancel by the
     * user is a regular outcome. Otherwise the task was reclaimed and claimed
     * by another run, which now owns its result and status; the caller must
     * learn that instead of reporting this run as completed.
     *
     * @throws LeaseLostException
     */
    private function assertRunStillOwnsTask(int $taskUid): void
    {
        $task = $this->repository->findByUid($taskUid);
        if ($task !== false
            && (int)$task['status'] === TaskStatus::Cancelled->value
            && (string)($task['lease_token'] ?? '') === $this->leaseToken
        ) {
            return;
        }
        throw new LeaseLostException(sprintf(
            'Task #%d was taken over by another run after this run missed its lease (see agent:run --timeout-seconds). This run\'s result was discarded.',
            $taskUid,
        ));
    }

    /**
     * Renew the task's lease so that `agent:run` (reclaimStaleInProgressTasks)
     * does not reset a run that is still alive to Pending and start a second,
     * concurrent run of the same task.
     *
     * Called at the start of every loop iteration, after every tool call and,
     * throttled to $streamHeartbeatIntervalSeconds, for every chunk of the LLM
     * stream. The UPDATE is a CAS on `status = InProgress` and on this run's
     * lease token, so a heartbeat never revives a task that was cancelled or
     * finished meanwhile, nor renews the lease of a later claim.
     *
     * What still lets the lease expire (the stale timeout must stay above):
     *   - a single tool call that runs longer than the timeout, because
     *     tools execute synchronously without a heartbeat in between;
     *   - while streaming, up to $streamHeartbeatIntervalSeconds plus the
     *     gap to the next chunk pass between two heartbeats; the stream read
     *     timeout (60 s, LlmService::executeRequest) bounds that gap.
     * If the lease does expire and another process claims the task, this
     * run does not stop: the status is InProgress either way. Its heartbeats
     * no longer match the token, though.
     *
     * A failed heartbeat is only logged. The lease is a safeguard against
     * dead runs; losing one renewal must not abort a run that may already
     * have changed records, before those changes are tracked.
     */
    private function heartbeat(int $taskUid, bool $throttled = false): void
    {
        $now = time();
        if ($throttled && $now - $this->lastHeartbeatAt < $this->streamHeartbeatIntervalSeconds) {
            return;
        }
        // Set before the write, so a failing write is retried at the same
        // throttled pace instead of on every chunk.
        $this->lastHeartbeatAt = $now;
        try {
            $this->repository->refreshLease($taskUid, $this->leaseToken);
        } catch (\Throwable $e) {
            $this->logger?->warning('Could not renew the lease of task #{task}: {message}', [
                'task' => $taskUid,
                'message' => $e->getMessage(),
                'exception' => $e,
            ]);
        }
    }

    /**
     * Build the initial conversation for a brand-new task and persist it
     * to tx_agent_message. Returns the taskUid → caller inserted the task,
     * we own the message rows.
     *
     * @param array<int, array{uid?: int|string, identifier?: string, name?: string}> $rawAttachments
     */
    public function persistInitialMessages(int $taskUid, int $pid, string $contextTable, int $contextUid, string $prompt, array $rawAttachments = []): void
    {
        $config = $this->extensionConfiguration->get('agent');
        $systemPrompt = $config['systemPrompt'] ?? 'You are a helpful TYPO3 CMS assistant.';
        $systemPrompt .= $this->buildInstructionsSection();
        $systemPrompt .= $this->buildScratchStorageHint();
        $systemPrompt .= $this->buildChoiceUiHint();

        $this->messageRepository->append($taskUid, $pid, [
            'role' => 'system',
            'content' => $systemPrompt,
        ]);

        // Persist the user prompt right after system, BEFORE the synthetic
        // context turn — the chat UI then renders "user asks" first and the
        // simulated "let me load the working context" bot turn below it,
        // matching the natural conversational order.
        $fileUids = $this->attachmentService->resolveClientAttachmentsToFileUids($rawAttachments);
        $this->messageRepository->append(
            $taskUid,
            $pid,
            ['role' => 'user', 'content' => $prompt],
            $fileUids,
        );

        $toolCalls = [];
        $toolResults = [];
        $loadedParts = [];

        if ($pid > 0) {
            $pageContext = $this->getPageContext($pid);
            if ($pageContext !== '') {
                $callId = 'page_context_' . $pid;
                $toolCalls[] = [
                    'id' => $callId,
                    'type' => 'function',
                    'function' => [
                        'name' => 'GetPage',
                        'arguments' => json_encode(['uid' => $pid]),
                    ],
                ];
                $toolResults[] = [
                    'role' => 'tool',
                    'tool_call_id' => $callId,
                    'tool_name' => 'GetPage',
                    'content' => $pageContext,
                ];
                $loadedParts[] = 'page #' . $pid;
            }
        }

        $isPageDuplicate = $contextTable === 'pages' && $contextUid === $pid && $pid > 0;
        if ($contextTable !== '' && $contextUid > 0 && !$isPageDuplicate) {
            $recordContext = $this->getRecordContext($contextTable, $contextUid);
            if ($recordContext !== '') {
                $callId = 'record_context_' . $contextTable . '_' . $contextUid;
                $toolCalls[] = [
                    'id' => $callId,
                    'type' => 'function',
                    'function' => [
                        'name' => 'ReadTable',
                        'arguments' => json_encode(['table' => $contextTable, 'uid' => $contextUid]),
                    ],
                ];
                $toolResults[] = [
                    'role' => 'tool',
                    'tool_call_id' => $callId,
                    'tool_name' => 'ReadTable',
                    'content' => $recordContext,
                ];
                $loadedParts[] = $contextTable . ' #' . $contextUid;
            }
        }

        if ($toolCalls !== []) {
            $this->messageRepository->append($taskUid, $pid, [
                'role' => 'assistant',
                'content' => 'Loading the current context first: ' . implode(', ', $loadedParts) . '.',
                'tool_calls' => $toolCalls,
            ]);
            foreach ($toolResults as $toolResult) {
                $this->messageRepository->append($taskUid, $pid, $toolResult);
            }
        }
    }

    /**
     * Build the editor-maintained instructions block appended to the system
     * prompt. Instructions are tx_agent_instruction records (tone of voice,
     * how to handle certain content elements/records, …) following the
     * SKILL.md progressive-disclosure idea:
     *
     *  - "always" instructions are inlined in full (global base rules).
     *  - "on_demand" instructions are only indexed (name + "when to use"); the
     *    agent loads the full body via the GetInstruction tool when relevant.
     */
    private function buildInstructionsSection(): string
    {
        $always = $this->instructionRepository->findAlways();
        $onDemand = $this->instructionRepository->findOnDemand();
        if ($always === [] && $onDemand === []) {
            return '';
        }

        $section = '';

        if ($always !== []) {
            $section .= "\n\n# Editorial guidelines\n"
                . "The following guidance was maintained by the editorial team and must be "
                . "followed for all texts and changes you produce:\n";
            foreach ($always as $instruction) {
                $name = trim($instruction['title']) !== '' ? trim($instruction['title']) : 'Guideline';
                $section .= "\n## " . $name . "\n"
                    . $this->instructionTextFormatter->toPromptText($instruction['instruction']) . "\n";
            }
        }

        if ($onDemand !== []) {
            $section .= "\n\n# On-demand instructions\n"
                . "Detailed editorial guidelines are available on demand. Before producing the "
                . "kind of content described below, call the `GetInstruction` tool with the "
                . "relevant id(s) to load the full guideline:\n";
            foreach ($onDemand as $instruction) {
                $name = trim($instruction['title']) !== '' ? trim($instruction['title']) : 'Instruction';
                $hint = trim($instruction['description']);
                $section .= "- [#" . $instruction['uid'] . '] ' . $name
                    . ($hint !== '' ? ' — ' . $hint : '') . "\n";
            }
        }

        return $section;
    }

    /**
     * Reminds the model that chat-composer uploads live in the non-public
     * scratch storage and must be promoted before use in regular records.
     * Without a PromoteScratchFile call, sys_file_references pointing to
     * scratch files will 404 in the frontend.
     */
    private function buildScratchStorageHint(): string
    {
        return "\n\n# File attachments"
            . "\nFiles uploaded by the user via the chat composer, as well as binary"
            . " outputs of tools such as ExtractImages or ReadFile, are stored in a"
            . " non-public scratch storage and are NOT web-reachable. Before you"
            . " reference such a file in a regular record (tt_content image,"
            . " tx_news_domain_model_news, sys_file_reference on any table other"
            . " than tx_agent_message), you MUST call `PromoteScratchFile` to"
            . " copy the file into the regular fileadmin storage and use the"
            . " returned sys_file UID as `uid_local`. Skipping this step leaves a"
            . " reference to a non-public file and the image will 404 in the"
            . " frontend.";
    }

    /**
     * Teaches the model to offer a clickable choice UI instead of asking the
     * user to type a selection. When the model emits a fenced ```agent-choices```
     * block, the chat frontend renders it as radio/checkbox cards; the user's
     * click comes back as a normal follow-up message containing the chosen
     * label(s), so no special tool or loop handling is required server-side.
     */
    private function buildChoiceUiHint(): string
    {
        return "\n\n# Asking the user to choose"
            . "\nWhen you need the user to pick from a small set of discrete options"
            . " (e.g. which of several proposed titles/variants to use), do NOT ask"
            . " them to type a number or the answer in prose. Instead render a"
            . " clickable choice UI by emitting a fenced code block whose info"
            . " string is exactly `agent-choices` and whose body is a single JSON"
            . " object:"
            . "\n\n```agent-choices"
            . "\n{\"question\": \"<short question>\", \"multiselect\": false, \"options\": ["
            . "{\"label\": \"<option text>\", \"description\": \"<optional one-line hint>\"}]}"
            . "\n```"
            . "\n\nRules:"
            . "\n- Use it only for a genuine multiple-choice decision with 2–6 discrete options."
            . "\n- Every option needs a non-empty `label` (this exact text is sent back to you"
            . " when clicked); `description` is optional."
            . "\n- Set `multiselect` to true only when several options may be combined; otherwise false."
            . "\n- Emit at most ONE such block per message and place it at the very end of the message."
            . " Do not also repeat the same question in prose."
            . "\n- The user's click arrives as a normal user message containing the chosen label(s)"
            . " (comma-separated for multiselect). Continue the task from that answer."
            . "\n\n## Choosing between images"
            . "\nWhen the choice is about images, add an image reference to each option and the"
            . " frontend renders the options as clickable thumbnails. Two kinds of reference:"
            . "\n- `uid` (integer): the `sys_file` UID of an image you ALREADY received in this"
            . " conversation (e.g. via ExtractImages or ReadFile, each shown to you inline with a"
            . " `sys_file:<uid>` marker)."
            . "\n- `url` (string): a direct http(s) image URL for images that are NOT sys_file records,"
            . " e.g. images found in tool results or on the web."
            . "\n\n```agent-choices"
            . "\n{\"question\": \"Welche Bilder soll ich einbauen?\", \"multiselect\": true, \"options\": ["
            . "{\"label\": \"Logo oben links\", \"uid\": 123}, "
            . "{\"label\": \"Stock-Foto\", \"url\": \"https://example.com/photo.jpg\"}]}"
            . "\n```"
            . "\n- Use `uid` ONLY with the real sys_file UID of an image you actually received in this"
            . " conversation (from its inline `sys_file:<uid>` marker) — never invent UIDs. Likewise,"
            . " use `url` only with a real image URL you actually encountered — never invent URLs."
            . "\n- Give each image a short, distinguishing `label`."
            . "\n- The click comes back as a message listing the chosen labels with their refs, e.g."
            . " `Ausgewählte Bilder: Logo oben links (sys_file:123), Stock-Foto (https://example.com/photo.jpg)`."
            . " To place a chosen sys_file image, reference its UID directly as `uid_local` in a"
            . " WriteTable sys_file_reference — scratch images are auto-promoted to public storage"
            . " on write, so you do NOT need to call PromoteScratchFile first.";
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @param callable(string, array): void $progress
     */
    private function emitInitialContextEvents(array $messages, callable $progress): void
    {
        $toolNameByCallId = [];
        foreach ($messages as $msg) {
            if (($msg['role'] ?? '') !== 'assistant' || empty($msg['tool_calls'])) {
                continue;
            }
            foreach ($msg['tool_calls'] as $toolCall) {
                $toolNameByCallId[(string)($toolCall['id'] ?? '')] = (string)($toolCall['function']['name'] ?? '');
            }
        }

        $hydrated = $this->attachmentService->hydrateAttachmentsForClient($messages);

        foreach ($hydrated as $msg) {
            $role = $msg['role'] ?? '';
            if ($role === 'system') {
                continue;
            }
            if ($role === 'user') {
                $progress('user_message', ['message' => $msg]);
                continue;
            }
            if ($role === 'assistant') {
                $progress('assistant_message', ['message' => $msg]);
                foreach ($msg['tool_calls'] ?? [] as $toolCall) {
                    $progress('tool_start', [
                        'tool_call_id' => (string)($toolCall['id'] ?? ''),
                        'tool_name' => (string)($toolCall['function']['name'] ?? ''),
                        'arguments' => $toolCall['function']['arguments'] ?? '{}',
                    ]);
                }
                continue;
            }
            if ($role === 'tool') {
                $toolCallId = (string)($msg['tool_call_id'] ?? '');
                $progress('tool_result', [
                    'tool_call_id' => $toolCallId,
                    'tool_name' => (string)($msg['tool_name'] ?? $toolNameByCallId[$toolCallId] ?? ''),
                    'content' => (string)($msg['content'] ?? ''),
                    'attachments' => $msg['attachments'] ?? [],
                ]);
            }
        }
    }

    /**
     * Get page context by executing the GetPage tool.
     */
    private function getPageContext(int $pid): string
    {
        $getPageTool = $this->toolRegistry->getTool('GetPage');
        if ($getPageTool === null) {
            return '';
        }

        try {
            $result = $getPageTool->execute(['uid' => $pid]);
            $parts = [];
            foreach ($result->content as $content) {
                if ($content instanceof \Mcp\Types\TextContent) {
                    $parts[] = $content->text;
                }
            }
            return implode("\n", $parts);
        } catch (\Throwable $e) {
            return 'Could not load page context: ' . $e->getMessage();
        }
    }

    /**
     * Get record context by executing the ReadTable tool.
     */
    private function getRecordContext(string $table, int $uid): string
    {
        $readTableTool = $this->toolRegistry->getTool('ReadTable');
        if ($readTableTool === null) {
            return '';
        }

        try {
            $result = $readTableTool->execute(['table' => $table, 'uid' => $uid]);
            $parts = [];
            foreach ($result->content as $content) {
                if ($content instanceof \Mcp\Types\TextContent) {
                    $parts[] = $content->text;
                }
            }
            return implode("\n", $parts);
        } catch (\Throwable $e) {
            return 'Could not load record context: ' . $e->getMessage();
        }
    }

    /**
     * Extract the final text result from the messages array.
     *
     * @param list<array<string, mixed>> $messages
     */
    private function extractResult(array $messages): string
    {
        for ($i = count($messages) - 1; $i >= 0; $i--) {
            if (($messages[$i]['role'] ?? '') === 'assistant' && !empty($messages[$i]['content'])) {
                $content = $messages[$i]['content'];
                if (is_string($content)) {
                    return $content;
                }
                if (is_array($content)) {
                    foreach ($content as $block) {
                        if (is_array($block) && ($block['type'] ?? '') === 'text' && isset($block['text'])) {
                            return (string)$block['text'];
                        }
                    }
                }
            }
        }
        return '';
    }

    /**
     * Set up backend user context for tool execution.
     *
     * Follows the pattern from McpEndpoint::setupBackendUserContext().
     *
     * There is deliberately no fallback identity: a task without an existing
     * owner used to run as a synthetic admin in the Live workspace.
     *
     * @return int|null The workspace the agent runs in, or null when the
     *                  task has no existing backend user as owner.
     */
    private function setupBackendUserContext(int $userId, int $persistedWorkspaceId = 0): ?int
    {
        if (empty($GLOBALS['TCA'])) {
            $tcaFactory = GeneralUtility::getContainer()->get(TcaFactory::class);
            $GLOBALS['TCA'] = $tcaFactory->get();
        }

        $beUser = GeneralUtility::makeInstance(BackendUserAuthentication::class);

        if ($userId > 0) {
            $queryBuilder = $this->connectionPool
                ->getConnectionForTable('be_users')
                ->createQueryBuilder();

            $userData = $queryBuilder
                ->select('*')
                ->from('be_users')
                ->where($queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter($userId)))
                ->executeQuery()
                ->fetchAssociative();

            if ($userData) {
                $beUser->user = $userData;
                $GLOBALS['BE_USER'] = $beUser;

                $beUser->fetchGroupData();

                $languageServiceFactory = GeneralUtility::makeInstance(LanguageServiceFactory::class);
                $GLOBALS['LANG'] = $languageServiceFactory->createFromUserPreferences($beUser);

                $workspaceService = GeneralUtility::makeInstance(WorkspaceContextService::class);
                if ($persistedWorkspaceId > 0) {
                    if (!$beUser->checkWorkspace($persistedWorkspaceId)) {
                        throw new \RuntimeException(sprintf(
                            'Task workspace #%d is not accessible for user #%d.',
                            $persistedWorkspaceId,
                            $userId,
                        ));
                    }
                    $workspaceService->setWorkspaceContext($beUser, $persistedWorkspaceId);
                    $workspaceId = $persistedWorkspaceId;
                } else {
                    $workspaceId = $workspaceService->switchToOptimalWorkspace($beUser);
                }

                $context = GeneralUtility::makeInstance(Context::class);
                $context->setAspect('backend.user', new UserAspect($beUser));
                $context->setAspect('workspace', new WorkspaceAspect($workspaceId));

                return $workspaceId;
            }
        }

        return null;
    }

    /**
     * Mark a task as failed with a human-readable reason and abort the run.
     * The task is claimed first so the Fail transition (InProgress → Failed)
     * applies; if another process holds the lease, only the exception is thrown.
     *
     * @throws \RuntimeException always
     */
    private function rejectTask(int $taskUid, string $reason): never
    {
        $leaseToken = $this->repository->claim($taskUid);
        if ($leaseToken !== null) {
            $this->repository->saveResult($taskUid, 'Error: ' . $reason, $leaseToken);
            $this->stateMachine->trigger($taskUid, TaskEvent::Fail, $leaseToken);
        }
        throw new \RuntimeException($reason);
    }
}
