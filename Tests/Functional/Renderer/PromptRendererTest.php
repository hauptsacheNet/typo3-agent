<?php

declare(strict_types=1);

namespace Hn\Agent\Tests\Functional\Renderer;

use Hn\Agent\Renderer\PromptRenderer;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * The agent only writes in workspaces. Users without any workspace to switch
 * to get no new-task prompt at all, because they could not act on it.
 */
class PromptRendererTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = [
        'workspaces',
        'frontend',
    ];

    protected array $testExtensionsToLoad = [
        'mcp_server',
        'agent',
    ];

    private const EDITOR_UID = 2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/be_users.csv');
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/pages.csv');
        GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('be_users')
            ->insert('be_users', [
                'uid' => self::EDITOR_UID,
                'pid' => 0,
                'username' => 'editor',
                'password' => 'not-used',
                'admin' => 0,
                'workspace_perms' => 1,
            ]);
        $GLOBALS['LANG'] = GeneralUtility::makeInstance(LanguageServiceFactory::class)->create('default');
    }

    private function createWorkspace(string $members): void
    {
        GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('sys_workspace')
            ->insert('sys_workspace', ['uid' => 5, 'pid' => 0, 'title' => 'AI drafts', 'members' => $members]);
    }

    private function renderer(): PromptRenderer
    {
        return $this->get(PromptRenderer::class);
    }

    public function testEditorNotAssignedToAnyWorkspaceGetsNoPrompt(): void
    {
        $this->createWorkspace('');
        $GLOBALS['BE_USER'] = $this->setUpBackendUser(self::EDITOR_UID);

        self::assertFalse($this->renderer()->userHasWorkspace());
        self::assertSame('', $this->renderer()->renderHtml(1, 'Ask the agent'));
    }

    public function testAdminWithoutAnyExistingWorkspaceGetsNoPrompt(): void
    {
        $GLOBALS['BE_USER'] = $this->setUpBackendUser(1);

        self::assertFalse($this->renderer()->userHasWorkspace());
        self::assertSame('', $this->renderer()->renderHtml(1, 'Ask the agent'));
    }

    public function testEditorAssignedToWorkspaceButInLiveGetsPrompt(): void
    {
        $this->createWorkspace('be_users_' . self::EDITOR_UID);
        $GLOBALS['BE_USER'] = $this->setUpBackendUser(self::EDITOR_UID);

        self::assertTrue($this->renderer()->userHasWorkspace());
        self::assertStringContainsString('workspace-id="0"', $this->renderer()->renderHtml(1, 'Ask the agent'));
    }

    public function testEditorInsideWorkspaceGetsPrompt(): void
    {
        $this->createWorkspace('be_users_' . self::EDITOR_UID);
        $backendUser = $this->setUpBackendUser(self::EDITOR_UID);
        $backendUser->setWorkspace(5);
        $GLOBALS['BE_USER'] = $backendUser;

        self::assertTrue($this->renderer()->userHasWorkspace());
        self::assertStringContainsString('workspace-id="5"', $this->renderer()->renderHtml(1, 'Ask the agent'));
    }

    private function insertTask(int $pid, int $userId, string $title, int $tstamp, string $contextTable = '', int $contextUid = 0): void
    {
        GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('tx_agent_task')
            ->insert('tx_agent_task', [
                'pid' => $pid,
                'title' => $title,
                'prompt' => $title,
                'status' => 2,
                'tstamp' => $tstamp,
                'crdate' => $tstamp,
                'cruser_id' => $userId,
                'context_table' => $contextTable,
                'context_uid' => $contextUid,
            ]);
    }

    public function testRecentChatsNameTheContentElementTheyWereAbout(): void
    {
        GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('tt_content')
            ->insert('tt_content', ['uid' => 5, 'pid' => 2, 'header' => 'Teaser', 'CType' => 'text']);
        $now = time();
        $this->insertTask(2, self::EDITOR_UID, 'About the teaser', $now, 'tt_content', 5);
        $this->insertTask(2, self::EDITOR_UID, 'About the page', $now - 10, 'pages', 2);
        $this->insertTask(2, self::EDITOR_UID, 'About a deleted element', $now - 20, 'tt_content', 99);
        $GLOBALS['BE_USER'] = $this->setUpBackendUser(self::EDITOR_UID);

        $chats = $this->renderer()->recentChats();

        self::assertSame(['Teaser', '', ''], array_column($chats, 'recordTitle'));
        self::assertSame('Page Content', $chats[0]['recordType']);
        self::assertSame(['About', 'About', 'About'], array_column($chats, 'pageTitle'));
    }

    public function testRecentChatsAreTheUsersOwnChatsOnAnyPageNewestFirst(): void
    {
        $now = time();
        $this->insertTask(1, self::EDITOR_UID, 'Older chat on Home', $now - 20);
        $this->insertTask(2, self::EDITOR_UID, 'Newer chat on About', $now - 10);
        $this->insertTask(1, 1, 'Chat of the admin', $now);
        $GLOBALS['BE_USER'] = $this->setUpBackendUser(self::EDITOR_UID);

        $chats = $this->renderer()->recentChats();

        self::assertSame(['Newer chat on About', 'Older chat on Home'], array_column($chats, 'title'));
        self::assertSame(['About', 'Home'], array_column($chats, 'pageTitle'));
        // Without a recorded origin the entry leads to the page module of the chat's page …
        self::assertStringContainsString('/module/web/layout', $chats[0]['originUri']);
        self::assertStringContainsString('id=2', $chats[0]['originUri']);
        // … and the chat button opens the chat itself.
        self::assertStringContainsString('/typo3-agent-tasks/show', $chats[0]['chatUri']);
        self::assertStringContainsString('task=', $chats[0]['chatUri']);
    }

    public function testRecentChatsOfAnAdminAreAlsoOnlyTheirOwnAndCapped(): void
    {
        $now = time();
        for ($i = 1; $i <= 22; $i++) {
            $this->insertTask(1, 1, 'Chat ' . $i, $now - 100 + $i);
        }
        $this->insertTask(1, self::EDITOR_UID, 'Chat of the editor', $now);
        $GLOBALS['BE_USER'] = $this->setUpBackendUser(1);

        $chats = $this->renderer()->recentChats();

        self::assertCount(PromptRenderer::MAX_RECENT_CHATS, $chats);
        self::assertSame('Chat 22', $chats[0]['title']);
        self::assertNotContains('Chat of the editor', array_column($chats, 'title'));
    }
}
