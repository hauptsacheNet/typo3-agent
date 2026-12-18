<?php

declare(strict_types=1);

namespace Hn\Agent\Tests\Functional\Service;

use Hn\Agent\Service\AgentScratchStorage;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Provisioning of the scratch storage record next to the installation's
 * other storages.
 */
class AgentScratchStorageTest extends FunctionalTestCase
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
        $GLOBALS['BE_USER'] = $this->setUpBackendUser(1);
        $GLOBALS['LANG'] = GeneralUtility::makeInstance(LanguageServiceFactory::class)->create('default');
    }

    /**
     * Core creates fileadmin/ only while sys_file_storage is empty. On a fresh
     * installation the scratch storage is often the first storage anyone asks
     * for, and it must not take that slot.
     */
    public function testFirstUseOnAFreshInstallationKeepsFileadminAsDefaultStorage(): void
    {
        self::assertSame([], $this->storageRows(), 'The test starts without any storage.');

        $identifier = $this->createScratchStorage()->ensureUploadIdentifierForUser(1);

        $rows = $this->storageRows();
        self::assertSame(['Agent Scratch', 'fileadmin'], array_keys($rows));

        self::assertSame(1, (int)$rows['fileadmin']['is_default']);
        self::assertSame(1, (int)$rows['fileadmin']['is_public']);

        $scratch = $rows['Agent Scratch'];
        self::assertSame(0, (int)$scratch['is_default']);
        self::assertSame(0, (int)$scratch['is_public']);
        self::assertSame(1, (int)$scratch['is_browsable']);
        self::assertSame(1, (int)$scratch['is_writable']);
        self::assertSame(0, (int)$scratch['auto_extract_metadata']);
        self::assertStringContainsString('agent-scratch/', (string)$scratch['configuration']);
        self::assertStringStartsWith((int)$scratch['uid'] . ':/user_1/', $identifier);

        $default = GeneralUtility::makeInstance(StorageRepository::class)->getDefaultStorage();
        self::assertSame('fileadmin', $default?->getName());
    }

    public function testExistingStoragesAreLeftAsTheyAre(): void
    {
        GeneralUtility::mkdir_deep(Environment::getPublicPath() . '/media/');
        GeneralUtility::makeInstance(StorageRepository::class)
            ->createLocalStorage('media', 'media/', 'relative', '', true);

        $this->createScratchStorage()->ensureUploadIdentifierForUser(1);

        self::assertSame(['Agent Scratch', 'media'], array_keys($this->storageRows()));
    }

    public function testTheStorageRecordIsCreatedOnlyOnce(): void
    {
        $this->createScratchStorage()->ensureUploadIdentifierForUser(1);
        // A second instance has no cached state and must find the record.
        $this->createScratchStorage()->ensureUploadIdentifierForUser(2);

        self::assertSame(['Agent Scratch', 'fileadmin'], array_keys($this->storageRows()));
        // storageRows() keys by name, which would merge duplicates.
        $scratchRows = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getConnectionForTable('sys_file_storage')
            ->count('uid', 'sys_file_storage', ['name' => 'Agent Scratch', 'deleted' => 0]);
        self::assertSame(1, $scratchRows);
    }

    private function createScratchStorage(): AgentScratchStorage
    {
        return new AgentScratchStorage(
            GeneralUtility::makeInstance(StorageRepository::class),
            GeneralUtility::makeInstance(ResourceFactory::class),
            GeneralUtility::makeInstance(ConnectionPool::class),
        );
    }

    /**
     * @return array<string, array<string, mixed>> storage rows keyed by name
     */
    private function storageRows(): array
    {
        $rows = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getConnectionForTable('sys_file_storage')
            ->select(['*'], 'sys_file_storage', ['deleted' => 0], [], ['name' => 'ASC'])
            ->fetchAllAssociative();
        return array_column($rows, null, 'name');
    }
}
