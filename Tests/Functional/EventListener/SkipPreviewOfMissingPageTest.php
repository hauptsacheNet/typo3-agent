<?php

declare(strict_types=1);

namespace Hn\Agent\Tests\Functional\EventListener;

use Hn\Agent\EventListener\SkipPreviewOfMissingPage;
use TYPO3\CMS\Backend\Routing\Event\BeforePagePreviewUriGeneratedEvent;
use TYPO3\CMS\Backend\Routing\PreviewUriBuilder;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\WorkspaceAspect;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Routing\UnableToLinkToPageException;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Workspace record lists build a preview link for every row. A versioned
 * record on a page that no longer exists used to make the workspaces link
 * listener throw an uncaught \InvalidArgumentException, which broke the whole
 * list in the agent's workspace drawer.
 */
class SkipPreviewOfMissingPageTest extends FunctionalTestCase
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
        $this->importCSVDataSet(__DIR__ . '/Fixtures/SkipPreviewOfMissingPage.csv');
        $GLOBALS['BE_USER'] = $this->setUpBackendUser(1);
        $GLOBALS['LANG'] = GeneralUtility::makeInstance(LanguageServiceFactory::class)->create('default');
    }

    public function testPreviewOfDeletedPageInWorkspaceYieldsNoLinkInsteadOfException(): void
    {
        self::assertNull(PreviewUriBuilder::create(74)->buildUri(null, $this->createContext(1)));
    }

    public function testPreviewOfNonExistentPageInWorkspaceYieldsNoLinkInsteadOfException(): void
    {
        self::assertNull(PreviewUriBuilder::create(999)->buildUri(null, $this->createContext(1)));
    }

    public function testPreviewOfExistingPageInWorkspaceStillLinksToWorkspacePreview(): void
    {
        $uri = PreviewUriBuilder::create(1)->buildUri(null, $this->createContext(1));

        self::assertNotNull($uri);
        self::assertStringContainsString('workspace', (string)$uri);
    }

    public function testExistingPageIsLeftToTheWorkspacesListener(): void
    {
        $event = $this->createEvent(1, $this->createContext(1));

        (new SkipPreviewOfMissingPage())($event);

        self::assertNull($event->getPreviewUri());
    }

    public function testMissingPageInWorkspaceStopsLinkGeneration(): void
    {
        $this->expectException(UnableToLinkToPageException::class);

        (new SkipPreviewOfMissingPage())($this->createEvent(74, $this->createContext(1)));
    }

    public function testLiveWorkspaceIsNotTouched(): void
    {
        $event = $this->createEvent(74, $this->createContext(0));

        (new SkipPreviewOfMissingPage())($event);

        self::assertNull($event->getPreviewUri());
    }

    private function createContext(int $workspaceId): Context
    {
        $context = new Context();
        $context->setAspect('workspace', new WorkspaceAspect($workspaceId));
        return $context;
    }

    private function createEvent(int $pageId, Context $context): BeforePagePreviewUriGeneratedEvent
    {
        return new BeforePagePreviewUriGeneratedEvent($pageId, 0, [], '', [], $context, []);
    }
}
