<?php

declare(strict_types=1);

namespace Hn\Agent\Renderer;

use Hn\Agent\Domain\AgentTaskRepository;
use Hn\Agent\Service\AgentScratchStorage;
use Hn\Agent\Service\TaskOriginUriResolver;
use TYPO3\CMS\Backend\Configuration\BackendUserConfiguration;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Page\PageRenderer;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Workspaces\Service\WorkspaceService;

class PromptRenderer
{
    /**
     * uc key under which the collapsed state of the embedded prompt card is
     * stored. Written client-side via TYPO3's Persistent storage
     * (dotted notation), read here so the card renders in the right state
     * without a flash.
     */
    public const COLLAPSED_UC_KEY = 'agent.newTaskCollapsed';

    /** uc key of the collapsed state of the recent-chats list in the card. */
    public const RECENT_CHATS_COLLAPSED_UC_KEY = 'agent.recentChatsCollapsed';

    /** Hard cap of the recent-chats list; the card pages through it client-side. */
    public const MAX_RECENT_CHATS = 20;

    public function __construct(
        private readonly UriBuilder $uriBuilder,
        private readonly PageRenderer $pageRenderer,
        private readonly AgentScratchStorage $scratchStorage,
        private readonly WorkspaceService $workspaceService,
        private readonly AgentTaskRepository $taskRepository,
        private readonly TaskOriginUriResolver $originUriResolver,
    ) {}

    /**
     * The current backend user's most recent chats on any page, for the list
     * in the embedded prompt card. Only the user's own chats, also for
     * admins: it is "what was I working on", not an overview of all users.
     *
     * `originUri` leads back to where the chat was started (page module,
     * record list or a record's edit form); it falls back to the chat itself
     * when that place is gone. `chatUri` opens the chat. `recordTitle` and
     * `recordType` name the context record when it is not the page itself,
     * e.g. a content element; both are empty otherwise.
     *
     * @return list<array{uid: int, title: string, status: int, tstamp: int, pageTitle: string, recordTitle: string, recordType: string, originUri: string, chatUri: string}>
     */
    public function recentChats(): array
    {
        $userId = (int)($GLOBALS['BE_USER']->user['uid'] ?? 0);
        if ($userId <= 0) {
            return [];
        }
        $chats = [];
        foreach ($this->taskRepository->findRecentTasksOfUser($userId, self::MAX_RECENT_CHATS) as $task) {
            $chatUri = (string)$this->uriBuilder->buildUriFromRoute(
                'web_typo3_agent_tasks.show',
                ['task' => (int)$task['uid'], 'id' => (int)$task['pid']],
            );
            $chats[] = [
                'uid' => (int)$task['uid'],
                'title' => (string)$task['title'],
                'status' => (int)$task['status'],
                'tstamp' => (int)$task['tstamp'],
                'pageTitle' => (string)$task['pageTitle'],
                ...$this->contextRecordLabels((string)($task['context_table'] ?? ''), (int)($task['context_uid'] ?? 0)),
                'originUri' => $this->originUriResolver->resolve($task) ?? $chatUri,
                'chatUri' => $chatUri,
            ];
        }
        return $chats;
    }

    /**
     * Title and record type of a chat's context record, unless that is the
     * page itself (already shown as the page title) or gone.
     *
     * @return array{recordTitle: string, recordType: string}
     */
    private function contextRecordLabels(string $table, int $uid): array
    {
        $empty = ['recordTitle' => '', 'recordType' => ''];
        if ($table === '' || $table === 'pages' || $uid <= 0 || !isset($GLOBALS['TCA'][$table])) {
            return $empty;
        }
        $record = BackendUtility::getRecordWSOL($table, $uid);
        if (!is_array($record)) {
            return $empty;
        }
        return [
            'recordTitle' => BackendUtility::getRecordTitle($table, $record),
            'recordType' => $GLOBALS['LANG']->sL($GLOBALS['TCA'][$table]['ctrl']['title'] ?? '') ?: $table,
        ];
    }

    /**
     * Resolve the current backend user's workspace into [id, title] for the UI.
     *
     * @return array{id:int,title:string}
     */
    private function getCurrentWorkspaceInfo(): array
    {
        $workspaceId = (int)($GLOBALS['BE_USER']->workspace ?? 0);
        if ($workspaceId <= 0) {
            $title = $GLOBALS['LANG']->sL('LLL:EXT:agent/Resources/Private/Language/locallang.xlf:workspace.live') ?: 'Live';
            return ['id' => 0, 'title' => $title];
        }
        $record = BackendUtility::getRecord('sys_workspace', $workspaceId, 'title');
        return [
            'id' => $workspaceId,
            'title' => (string)($record['title'] ?? ('#' . $workspaceId)),
        ];
    }

    /**
     * Whether the current backend user is in, or can switch to, any non-live
     * workspace. The agent only writes in workspaces, so without one the
     * new-task prompt is not rendered at all — the user could not act on it.
     */
    public function userHasWorkspace(): bool
    {
        if ((int)($GLOBALS['BE_USER']->workspace ?? 0) > 0) {
            return true;
        }
        foreach (array_keys($this->workspaceService->getAvailableWorkspaces()) as $uid) {
            if ((int)$uid > 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Registriert alles, was der Message-Composer im Modul-Iframe braucht, um
     * Upload & File-Picking betreiben zu können — als Inline-Settings, die der
     * Composer im JS liest:
     *   - `TYPO3.settings.Agent.defaultUploadFolder` — Combined Identifier
     *     eines BE-User-scoped Ordners im nicht-öffentlichen Scratch-Storage
     *     (z.B. "3:/user_42/"). Chat-Uploads landen damit außerhalb von
     *     fileadmin/ und müssen bei Record-Verwendung durch den Agent via
     *     PromoteScratchFile in den regulären fileadmin-Zielordner
     *     promotet werden.
     *   - `TYPO3.settings.Agent.elementBrowserUrl` (Basis-URL des Element-
     *     Browsers; der Core setzt sie nur im äußeren Backend-Shell, nicht im
     *     Modul-Iframe).
     *   - DragUploader-Sprach-Labels (`TYPO3.lang["file_upload.*"]`).
     */
    public function registerUploadContext(int $pageId, string $tableName): void
    {
        $beUserUid = (int)($GLOBALS['BE_USER']->user['uid'] ?? 0);
        $defaultUploadFolder = $beUserUid > 0
            ? $this->scratchStorage->ensureUploadIdentifierForUser($beUserUid)
            : '';

        $this->pageRenderer->addInlineLanguageLabelFile('EXT:core/Resources/Private/Language/locallang_core.xlf', 'file_upload');
        $this->pageRenderer->addInlineSetting('Agent', 'defaultUploadFolder', $defaultUploadFolder);
        $this->pageRenderer->addInlineSetting(
            'Agent',
            'elementBrowserUrl',
            (string)$this->uriBuilder->buildUriFromRoute('wizard_element_browser'),
        );
    }

    /**
     * Render the <hn-agent-new-task> HTML element with context attributes.
     * Used by Page module and List module providers that can inject HTML directly.
     */
    public function renderHtml(int $pageId, string $placeholder, string $tableName = '', int $uid = 0): string
    {
        if ($pageId <= 0) {
            return '';
        }

        if (!$this->userHasWorkspace()) {
            return '';
        }

        $workspace = $this->getCurrentWorkspaceInfo();

        $actionUri = (string)$this->uriBuilder->buildUriFromRoute('web_typo3_agent_tasks.new', ['id' => $pageId]);
        $this->registerUploadContext($pageId, $tableName);

        $this->pageRenderer->addInlineLanguageLabelFile('EXT:agent/Resources/Private/Language/locallang.xlf');
        $this->pageRenderer->addCssFile('EXT:agent/Resources/Public/Css/agent-chat.css');

        return sprintf(
            '<hn-agent-new-task action-uri="%s" table="%s" uid="%d" placeholder="%s" workspace-id="%d" workspace-title="%s"></hn-agent-new-task>',
            htmlspecialchars($actionUri, ENT_QUOTES | ENT_HTML5),
            htmlspecialchars($tableName, ENT_QUOTES | ENT_HTML5),
            $uid,
            htmlspecialchars($placeholder, ENT_QUOTES | ENT_HTML5),
            $workspace['id'],
            htmlspecialchars($workspace['title'], ENT_QUOTES | ENT_HTML5),
        );
    }

    private function isPromptCollapsed(): bool
    {
        return $this->isUcFlagSet(self::COLLAPSED_UC_KEY);
    }

    private function isUcFlagSet(string $key): bool
    {
        return (bool)GeneralUtility::makeInstance(BackendUserConfiguration::class)->get($key);
    }

    /**
     * Register context as inline settings and load the JS module via PageRenderer.
     * Used by the Page module, List module and FormEngine providers, which
     * get the prompt as a prominent, collapsible card above the module body.
     *
     * @param string $contextTitle what the agent will work on (page or record title), shown in the card header
     */
    public function registerSettings(int $pageId, string $placeholder, string $tableName = '', int $uid = 0, string $contextTitle = ''): void
    {
        if ($pageId <= 0) {
            return;
        }

        if (!$this->userHasWorkspace()) {
            return;
        }

        $workspace = $this->getCurrentWorkspaceInfo();
        $actionUri = (string)$this->uriBuilder->buildUriFromRoute('web_typo3_agent_tasks.new', ['id' => $pageId]);
        $this->registerUploadContext($pageId, $tableName);

        $this->pageRenderer->addInlineSetting('Agent', 'newTaskUri', $actionUri);
        // The card runs new chats in place and reopens them from here after
        // the page reloaded to show the agent's changes.
        $this->pageRenderer->addInlineSetting(
            'Agent',
            'inlineChatUri',
            (string)$this->uriBuilder->buildUriFromRoute('web_typo3_agent_tasks.inlineChat', ['id' => $pageId]),
        );
        $this->pageRenderer->addInlineSetting('Agent', 'pageId', $pageId);
        $this->pageRenderer->addInlineSetting('Agent', 'table', $tableName);
        $this->pageRenderer->addInlineSetting('Agent', 'uid', (string)$uid);
        $this->pageRenderer->addInlineSetting('Agent', 'placeholder', $placeholder);
        $this->pageRenderer->addInlineSetting('Agent', 'workspaceId', (string)$workspace['id']);
        $this->pageRenderer->addInlineSetting('Agent', 'workspaceTitle', $workspace['title']);
        $this->pageRenderer->addInlineSetting('Agent', 'contextTitle', $contextTitle);
        $this->pageRenderer->addInlineSetting('Agent', 'collapsed', $this->isPromptCollapsed());
        $this->pageRenderer->addInlineSetting('Agent', 'collapsedStorageKey', self::COLLAPSED_UC_KEY);
        $this->pageRenderer->addInlineSetting('Agent', 'recentChats', $this->recentChats());
        $this->pageRenderer->addInlineSetting(
            'Agent',
            'recentChatsUri',
            (string)$this->uriBuilder->buildUriFromRoute('web_typo3_agent_tasks.recentChats', ['id' => $pageId]),
        );
        $this->pageRenderer->addInlineSetting('Agent', 'recentChatsCollapsed', $this->isUcFlagSet(self::RECENT_CHATS_COLLAPSED_UC_KEY));
        $this->pageRenderer->addInlineSetting('Agent', 'recentChatsCollapsedStorageKey', self::RECENT_CHATS_COLLAPSED_UC_KEY);
        $this->pageRenderer->addInlineLanguageLabelFile('EXT:agent/Resources/Private/Language/locallang.xlf');
        $this->pageRenderer->addCssFile('EXT:agent/Resources/Public/Css/agent-chat.css');
        $this->pageRenderer->loadJavaScriptModule('@hn/agent/auto-insert-new-task.js');
    }
}
