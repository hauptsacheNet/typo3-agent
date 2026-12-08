<?php

declare(strict_types=1);

namespace Hn\Agent\Tests\Functional\Controller;

use Hn\Agent\Controller\ChatController;
use Hn\Agent\Domain\TaskStatus;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\RedirectResponse;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * The prompt card above the Page module, List module and FormEngine runs a
 * new chat in place: it asks ChatController::newAction for JSON instead of
 * the redirect into the chat module, and reopens the chat via
 * inlineChatAction after the page reloaded.
 */
class ChatControllerInlineChatTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = [
        'workspaces',
        'frontend',
    ];

    protected array $testExtensionsToLoad = [
        'mcp_server',
        'agent',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/be_users.csv');
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/pages.csv');
        GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('sys_workspace')
            ->insert('sys_workspace', ['uid' => 1, 'pid' => 0, 'title' => 'Agent tests', 'adminusers' => 'be_users_1']);
        $GLOBALS['BE_USER'] = $this->setUpBackendUser(1);
        $GLOBALS['BE_USER']->setWorkspace(1);
        $GLOBALS['LANG'] = GeneralUtility::makeInstance(LanguageServiceFactory::class)->create('default');
    }

    private function newChatRequest(string $accept): ServerRequest
    {
        return (new ServerRequest('http://localhost/typo3/module/web/typo3-agent-tasks/new?id=2', 'POST'))
            ->withQueryParams(['id' => '2'])
            ->withParsedBody([
                'message' => 'Rewrite the teaser',
                'table' => 'pages',
                'uid' => '2',
                'return_url' => '/typo3/module/web/layout?id=2',
                'attachments' => '[]',
            ])
            ->withHeader('Accept', $accept);
    }

    /**
     * @return array<string, mixed>
     */
    private function json(\Psr\Http\Message\ResponseInterface $response): array
    {
        return json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testTheCardGetsTheNewChatAsJsonToRunItInPlace(): void
    {
        $response = $this->get(ChatController::class)->newAction($this->newChatRequest('application/json'));

        self::assertSame(200, $response->getStatusCode());
        $chat = $this->json($response);
        self::assertGreaterThan(0, $chat['uid']);
        self::assertSame('Rewrite the teaser', $chat['title']);
        // Not run yet: the chat element starts it and streams the conversation.
        self::assertTrue($chat['isNew']);
        self::assertSame([], $chat['messages']);
        self::assertSame(1, $chat['taskWorkspace']['id']);
        self::assertSame(1, $chat['activeWorkspace']['id']);
        self::assertStringContainsString('streamMessage', $chat['streamUri']);
        self::assertStringContainsString('task=' . $chat['uid'], $chat['streamUri']);
        self::assertStringContainsString('cancelMessage', $chat['cancelUri']);
        self::assertStringContainsString('typo3-agent-tasks/show', $chat['chatUri']);

        $task = GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('tx_agent_task')
            ->select(['pid', 'context_table', 'context_uid', 'workspace_id'], 'tx_agent_task', ['uid' => $chat['uid']])
            ->fetchAssociative();
        self::assertSame(['pid' => 2, 'context_table' => 'pages', 'context_uid' => 2, 'workspace_id' => 1], $task);
    }

    public function testTheAgentModuleItselfStillRedirectsIntoTheChat(): void
    {
        $response = $this->get(ChatController::class)->newAction($this->newChatRequest('text/html'));

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertStringContainsString('typo3-agent-tasks/show', $response->getHeaderLine('Location'));
    }

    public function testTheCardGetsAnErrorInsteadOfAChatInTheLiveWorkspace(): void
    {
        $GLOBALS['BE_USER']->setWorkspace(0);

        $response = $this->get(ChatController::class)->newAction($this->newChatRequest('application/json'));

        self::assertSame(400, $response->getStatusCode());
        self::assertArrayHasKey('error', $this->json($response));
        self::assertSame(0, GeneralUtility::makeInstance(ConnectionPool::class)
            ->getConnectionForTable('tx_agent_task')->count('uid', 'tx_agent_task', []));
    }

    public function testAChatOpenInTheCardIsReopenedWithItsConversation(): void
    {
        $created = $this->json($this->get(ChatController::class)->newAction($this->newChatRequest('application/json')));
        GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('tx_agent_task')
            ->update('tx_agent_task', ['status' => TaskStatus::Ended->value], ['uid' => $created['uid']]);

        $request = (new ServerRequest('http://localhost/typo3/module/web/typo3-agent-tasks/inlineChat?id=2&task=' . $created['uid']))
            ->withQueryParams(['id' => '2', 'task' => (string)$created['uid']]);
        $response = $this->get(ChatController::class)->inlineChatAction($request);

        self::assertSame(200, $response->getStatusCode());
        $chat = $this->json($response);
        self::assertSame($created['uid'], $chat['uid']);
        self::assertFalse($chat['isNew']);
        $userMessages = array_values(array_filter($chat['messages'], static fn(array $m): bool => $m['role'] === 'user'));
        self::assertSame('Rewrite the teaser', $userMessages[0]['content'] ?? null);
    }

    public function testTheCardRefreshesItsRecentChatsWithTheNewChat(): void
    {
        $created = $this->json($this->get(ChatController::class)->newAction($this->newChatRequest('application/json')));

        $request = (new ServerRequest('http://localhost/typo3/module/web/typo3-agent-tasks/recentChats?id=2'))
            ->withQueryParams(['id' => '2']);
        $response = $this->get(ChatController::class)->recentChatsAction($request);

        self::assertSame(200, $response->getStatusCode());
        $chats = $this->json($response);
        self::assertSame($created['uid'], $chats[0]['uid']);
        self::assertSame('Rewrite the teaser', $chats[0]['title']);
        self::assertSame('About', $chats[0]['pageTitle']);
        self::assertStringContainsString('/module/web/layout', $chats[0]['originUri']);
    }

    public function testAnUnknownChatIsNotReopened(): void
    {
        $request = (new ServerRequest('http://localhost/typo3/module/web/typo3-agent-tasks/inlineChat?task=999'))
            ->withQueryParams(['task' => '999']);

        self::assertSame(404, $this->get(ChatController::class)->inlineChatAction($request)->getStatusCode());
    }
}
