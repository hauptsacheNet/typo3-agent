<?php

declare(strict_types=1);

namespace Hn\Agent\Tests\Functional\Updates;

use Doctrine\DBAL\ParameterType;
use Hn\Agent\Updates\GrantInstructionsModuleUpdateWizard;
use TYPO3\CMS\Backend\Module\ModuleRegistry;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

class GrantInstructionsModuleUpdateWizardTest extends FunctionalTestCase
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

    public function testNothingToDoWithoutTaskModulePermissions(): void
    {
        $this->insertGroup('web_layout,file_FilelistList');

        self::assertFalse($this->createWizard()->updateNecessary());
    }

    public function testGrantsInstructionsModuleRightAfterTaskModule(): void
    {
        $uid = $this->insertGroup('web_layout,web_typo3_agent_tasks,file_FilelistList');
        $wizard = $this->createWizard();

        self::assertTrue($wizard->updateNecessary());
        self::assertTrue($wizard->executeUpdate());

        self::assertSame(
            'web_layout,web_typo3_agent_tasks,agent_instructions,file_FilelistList',
            $this->moduleList('be_groups', 'groupMods', $uid),
        );
        self::assertFalse($wizard->updateNecessary());
    }

    public function testGrantsInstructionsModuleToUsersOwnModuleList(): void
    {
        $uid = $this->insertUser('web_typo3_agent_tasks');

        $this->createWizard()->executeUpdate();

        self::assertSame('web_typo3_agent_tasks,agent_instructions', $this->moduleList('be_users', 'userMods', $uid));
    }

    public function testLeavesOtherRecordsUntouched(): void
    {
        $withoutTasks = $this->insertGroup('web_layout');
        $alreadyGranted = $this->insertGroup('agent_instructions,web_typo3_agent_tasks');
        // Underscores are LIKE wildcards: this must neither match the
        // pre-filter by accident nor be treated as the task module.
        $lookalike = $this->insertGroup('webXtypo3XagentXtasks,web_typo3_agent_tasks_legacy');
        $withTasks = $this->insertGroup('web_typo3_agent_tasks');

        $this->createWizard()->executeUpdate();

        self::assertSame('web_layout', $this->moduleList('be_groups', 'groupMods', $withoutTasks));
        self::assertSame('agent_instructions,web_typo3_agent_tasks', $this->moduleList('be_groups', 'groupMods', $alreadyGranted));
        self::assertSame(
            'webXtypo3XagentXtasks,web_typo3_agent_tasks_legacy',
            $this->moduleList('be_groups', 'groupMods', $lookalike),
        );
        self::assertSame('web_typo3_agent_tasks,agent_instructions', $this->moduleList('be_groups', 'groupMods', $withTasks));
    }

    public function testIncludesHiddenAndDeletedGroups(): void
    {
        $hidden = $this->insertGroup('web_typo3_agent_tasks', ['hidden' => 1]);
        $deleted = $this->insertGroup('web_typo3_agent_tasks', ['deleted' => 1]);

        $this->createWizard()->executeUpdate();

        self::assertSame('web_typo3_agent_tasks,agent_instructions', $this->moduleList('be_groups', 'groupMods', $hidden));
        self::assertSame('web_typo3_agent_tasks,agent_instructions', $this->moduleList('be_groups', 'groupMods', $deleted));
    }

    public function testInstructionsModuleIsRegisteredUnderThisIdentifier(): void
    {
        $registry = $this->get(ModuleRegistry::class);

        self::assertTrue($registry->hasModule('web_typo3_agent_tasks'));
        self::assertTrue($registry->hasModule('agent_instructions'));
    }

    private function createWizard(): GrantInstructionsModuleUpdateWizard
    {
        return new GrantInstructionsModuleUpdateWizard($this->connectionPool);
    }

    /**
     * @param array<string, int> $extra
     */
    private function insertGroup(string $groupMods, array $extra = []): int
    {
        $connection = $this->connectionPool->getConnectionForTable('be_groups');
        $connection->insert('be_groups', ['pid' => 0, 'title' => 'Editors', 'groupMods' => $groupMods] + $extra);
        return (int)$connection->lastInsertId();
    }

    private function insertUser(string $userMods): int
    {
        $connection = $this->connectionPool->getConnectionForTable('be_users');
        $connection->insert('be_users', ['pid' => 0, 'username' => 'editor' . random_int(1, PHP_INT_MAX), 'userMods' => $userMods]);
        return (int)$connection->lastInsertId();
    }

    private function moduleList(string $table, string $field, int $uid): string
    {
        $qb = $this->connectionPool->getQueryBuilderForTable($table);
        $qb->getRestrictions()->removeAll();
        return (string)$qb
            ->select($field)
            ->from($table)
            ->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid, ParameterType::INTEGER)))
            ->executeQuery()
            ->fetchOne();
    }
}
