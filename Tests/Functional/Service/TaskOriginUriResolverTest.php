<?php

declare(strict_types=1);

namespace Hn\Agent\Tests\Functional\Service;

use Hn\Agent\Service\TaskOriginUriResolver;
use TYPO3\CMS\Backend\Module\ModuleRegistry;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * A chat in the recent-chats list leads back to where it was started: the
 * page module, the record list or the edit form of a record. The link is
 * built fresh instead of reusing the stored return_url with its old token.
 */
class TaskOriginUriResolverTest extends FunctionalTestCase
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
        GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('tt_content')
            ->insert('tt_content', ['uid' => 5, 'pid' => 2, 'header' => 'Teaser', 'CType' => 'text']);
        $GLOBALS['BE_USER'] = $this->setUpBackendUser(1);
        $GLOBALS['LANG'] = GeneralUtility::makeInstance(LanguageServiceFactory::class)->create('default');
    }

    private function resolve(int $pid, string $table, int $uid, string $returnUrl): ?string
    {
        return $this->get(TaskOriginUriResolver::class)->resolve([
            'pid' => $pid,
            'context_table' => $table,
            'context_uid' => $uid,
            'return_url' => $returnUrl,
        ]);
    }

    public function testChatFromThePageModuleLeadsBackToThePageModule(): void
    {
        $uri = $this->resolve(2, 'pages', 2, '/typo3/module/web/layout?token=stale&id=2');

        self::assertStringContainsString('/module/web/layout', $uri);
        self::assertStringContainsString('id=2', $uri);
        self::assertStringNotContainsString('token=stale', $uri);
    }

    public function testChatFromAContentElementFormLeadsBackToItsEditForm(): void
    {
        $uri = $this->resolve(2, 'tt_content', 5, '/typo3/record/edit?token=stale&edit%5Btt_content%5D%5B5%5D=edit');

        self::assertStringContainsString('/record/edit', $uri);
        self::assertStringContainsString(rawurlencode('edit[tt_content][5]') . '=edit', $uri);
        self::assertStringNotContainsString('token=stale', $uri);
    }

    public function testChatFromThePagePropertiesFormLeadsBackToThatForm(): void
    {
        $uri = $this->resolve(2, 'pages', 2, '/typo3/record/edit?edit%5Bpages%5D%5B2%5D=edit');

        self::assertStringContainsString(rawurlencode('edit[pages][2]') . '=edit', $uri);
    }

    public function testChatFromTheRecordListLeadsBackToTheListOfThatTable(): void
    {
        // The record list lives at /module/web/list in TYPO3 13 and at
        // /module/content/records in TYPO3 14 (where web_list is an alias).
        $recordListPath = $this->get(ModuleRegistry::class)->getModule('web_list')->getPath();
        $uri = $this->resolve(1, 'tt_content', 0, '/typo3' . $recordListPath . '?id=1&table=tt_content');

        self::assertStringContainsString($recordListPath, $uri);
        self::assertStringContainsString('id=1', $uri);
        self::assertStringContainsString('table=tt_content', $uri);
    }

    public function testChatAboutADeletedRecordLeadsToItsPage(): void
    {
        $uri = $this->resolve(2, 'tt_content', 99, '/typo3/record/edit?edit%5Btt_content%5D%5B99%5D=edit');

        self::assertStringContainsString('/module/web/layout', $uri);
        self::assertStringContainsString('id=2', $uri);
    }

    public function testChatStartedOnTheWebsiteLeadsToThePageModule(): void
    {
        $uri = $this->resolve(1, 'pages', 1, '');

        self::assertStringContainsString('/module/web/layout', $uri);
        self::assertStringContainsString('id=1', $uri);
    }

    public function testChatOnADeletedPageHasNoOrigin(): void
    {
        self::assertNull($this->resolve(999, 'pages', 999, '/typo3/module/web/layout?id=999'));
    }
}
