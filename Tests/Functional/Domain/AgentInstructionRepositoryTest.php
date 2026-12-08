<?php

declare(strict_types=1);

namespace Hn\Agent\Tests\Functional\Domain;

use Hn\Agent\Domain\AgentInstructionRepository;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

class AgentInstructionRepositoryTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = [
        'workspaces',
        'frontend',
    ];

    protected array $testExtensionsToLoad = [
        'mcp_server',
        'agent',
    ];

    private ConnectionPool $connectionPool;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connectionPool = GeneralUtility::makeInstance(ConnectionPool::class);
    }

    /**
     * @param array<string, int|string> $fields
     */
    private function createInstruction(string $title, array $fields = []): void
    {
        $this->connectionPool->getConnectionForTable('tx_agent_instruction')->insert('tx_agent_instruction', array_merge([
            'pid' => 0,
            'title' => $title,
            'instruction' => '<p>Body</p>',
            'mode' => 'always',
            'hidden' => 0,
            'deleted' => 0,
            'starttime' => 0,
            'endtime' => 0,
            'sorting' => 0,
        ], $fields));
    }

    public function testBackendListContainsInactiveRecordsButNotDeletedOnes(): void
    {
        $now = time();
        $this->createInstruction('Active', ['sorting' => 10]);
        $this->createInstruction('Hidden', ['hidden' => 1, 'sorting' => 20]);
        $this->createInstruction('Future', ['starttime' => $now + 3600, 'sorting' => 30]);
        $this->createInstruction('Expired', ['endtime' => $now - 3600, 'sorting' => 40]);
        $this->createInstruction('Empty', ['instruction' => '', 'sorting' => 50]);
        $this->createInstruction('Deleted', ['deleted' => 1, 'sorting' => 60]);

        $repository = new AgentInstructionRepository($this->connectionPool);
        $list = $repository->findAllForBackendList();

        $activeByTitle = array_column($list, 'active', 'title');
        self::assertSame([
            'Active' => true,
            'Hidden' => false,
            'Future' => false,
            'Expired' => false,
            'Empty' => false,
        ], $activeByTitle);

        // The agent-facing lookup still only returns the active one.
        self::assertSame(['Active'], array_column($repository->findActive(), 'title'));
    }
}
