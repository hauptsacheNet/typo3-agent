<?php

declare(strict_types=1);

namespace Hn\Agent\Updates;

use Doctrine\DBAL\ParameterType;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Install\Attribute\UpgradeWizard;
use TYPO3\CMS\Install\Updates\ChattyInterface;
use TYPO3\CMS\Install\Updates\UpgradeWizardInterface;

/**
 * The agent instructions used to be part of the task module. Since they live
 * in a submodule of their own, groups and users that may use the task module
 * would lose access to the instructions until an admin grants the new
 * module. This wizard grants it wherever the task module is granted, so the
 * update keeps what every editor could see before.
 *
 * TYPO3 marks the wizard as done after it ran once, so an admin who later
 * revokes the instructions module from a group is not overruled.
 */
#[UpgradeWizard('agent_grantInstructionsModule')]
final class GrantInstructionsModuleUpdateWizard implements UpgradeWizardInterface, ChattyInterface
{
    private const TASKS_MODULE = 'web_typo3_agent_tasks';
    private const INSTRUCTIONS_MODULE = 'agent_instructions';

    /**
     * Module lists of backend groups and of the users' own module setting.
     */
    private const MODULE_FIELDS = [
        'be_groups' => 'groupMods',
        'be_users' => 'userMods',
    ];

    private ?OutputInterface $output = null;

    public function __construct(
        private readonly ConnectionPool $connectionPool,
    ) {}

    public function setOutput(OutputInterface $output): void
    {
        $this->output = $output;
    }

    public function getTitle(): string
    {
        return 'Grant the new "AI Agent › Instructions" module to everyone who has "AI Agent › Tasks"';
    }

    public function getDescription(): string
    {
        return 'The agent instructions moved from the task module into a submodule of their own. This wizard '
            . 'adds the new module to every backend group and backend user that may access the task module, '
            . 'so editors keep access to the instructions after the update.';
    }

    public function getPrerequisites(): array
    {
        return [];
    }

    public function updateNecessary(): bool
    {
        foreach (self::MODULE_FIELDS as $table => $field) {
            if ($this->findRowsToUpdate($table, $field) !== []) {
                return true;
            }
        }
        return false;
    }

    public function executeUpdate(): bool
    {
        foreach (self::MODULE_FIELDS as $table => $field) {
            $rows = $this->findRowsToUpdate($table, $field);
            $connection = $this->connectionPool->getConnectionForTable($table);
            foreach ($rows as $uid => $modules) {
                $connection->update(
                    $table,
                    [$field => $this->addInstructionsModule($modules)],
                    ['uid' => $uid],
                    [$field => ParameterType::STRING],
                );
            }
            $this->output?->writeln(sprintf('%s: granted the instructions module to %d record(s).', $table, count($rows)));
        }
        return true;
    }

    /**
     * Rows whose module list contains the task module but not yet the
     * instructions module. Hidden and deleted records are included, so
     * re-enabling one later restores the access it had before.
     *
     * @return array<int, string> module list by uid
     */
    private function findRowsToUpdate(string $table, string $field): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable($table);
        $qb->getRestrictions()->removeAll();
        $rows = $qb
            ->select('uid', $field)
            ->from($table)
            ->where($qb->expr()->like(
                $field,
                $qb->createNamedParameter('%' . $qb->escapeLikeWildcards(self::TASKS_MODULE) . '%'),
            ))
            ->executeQuery()
            ->fetchAllAssociative();

        $result = [];
        foreach ($rows as $row) {
            $modules = GeneralUtility::trimExplode(',', (string)$row[$field], true);
            if (in_array(self::TASKS_MODULE, $modules, true) && !in_array(self::INSTRUCTIONS_MODULE, $modules, true)) {
                $result[(int)$row['uid']] = (string)$row[$field];
            }
        }
        return $result;
    }

    private function addInstructionsModule(string $moduleList): string
    {
        $modules = [];
        foreach (GeneralUtility::trimExplode(',', $moduleList, true) as $module) {
            $modules[] = $module;
            if ($module === self::TASKS_MODULE) {
                $modules[] = self::INSTRUCTIONS_MODULE;
            }
        }
        return implode(',', $modules);
    }
}
