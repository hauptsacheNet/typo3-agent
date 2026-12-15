<?php

declare(strict_types=1);

namespace Hn\Agent\Updates;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Types\BigIntType;
use Doctrine\DBAL\Types\IntegerType;
use Doctrine\DBAL\Types\SmallIntType;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Install\Attribute\UpgradeWizard;
use TYPO3\CMS\Install\Updates\ChattyInterface;
use TYPO3\CMS\Install\Updates\DatabaseUpdatedPrerequisite;
use TYPO3\CMS\Install\Updates\UpgradeWizardInterface;

/**
 * Converts the legacy `tx_agent_task.messages` JSON column (the complete
 * conversation as one JSON array) into individual tx_agent_message records.
 *
 * The new counter column is named `chat_messages` precisely so the schema
 * migrator never touches the legacy column: it merely reports `messages` as
 * unused (or renames it to `zzz_deleted_messages` when the admin confirms
 * the cleanup). This wizard therefore looks for both names, migrates the
 * content, and NULLs the legacy value afterwards so the column can be
 * dropped safely.
 *
 * Mapping notes (old JSON message → tx_agent_message row):
 *  - `attachments` used to be a list of ref objects ({uid, identifier,
 *    name, mime_type} or {name, unresolvable}); they become real
 *    sys_file_reference rows on the message. Unresolvable refs and refs
 *    whose sys_file no longer exists are dropped (they could not be
 *    displayed before the migration either).
 *  - Tool results with multimodal block content ([{type:text},
 *    {type:image_url,…base64…}]) are flattened to their text parts; inline
 *    base64 images are replaced by a short marker since they have no
 *    sys_file identity to reference.
 *  - `tool_name` was not persisted per tool message before; it is derived
 *    from the preceding assistant message's tool_calls (id → function.name).
 *  - A chat continued before this wizard ran already has records for the
 *    follow-up; the legacy messages are inserted in front of them.
 */
#[UpgradeWizard('agent_migrateTaskMessages')]
final class MigrateTaskMessagesUpdateWizard implements UpgradeWizardInterface, ChattyInterface
{
    private const TASK_TABLE = 'tx_agent_task';
    private const MESSAGE_TABLE = 'tx_agent_message';
    private const REFERENCE_TABLE = 'sys_file_reference';
    private const COUNTER_COLUMN = 'chat_messages';

    /**
     * Names the legacy JSON column can have: as-is, or after the admin ran
     * the "remove unused fields" rename step of the database analyzer.
     */
    private const LEGACY_COLUMNS = ['messages', 'zzz_deleted_messages'];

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
        return 'Migrate agent task chat histories to tx_agent_message records';
    }

    public function getDescription(): string
    {
        return 'Earlier versions stored the whole conversation of an agent task as a JSON array in '
            . 'tx_agent_task.messages. This wizard converts that column (also found as zzz_deleted_messages '
            . 'after a schema cleanup) into individual tx_agent_message records with sys_file_reference '
            . 'attachments, fills the new chat_messages counter and empties the legacy column so it can be '
            . 'removed afterwards.';
    }

    public function getPrerequisites(): array
    {
        return [
            DatabaseUpdatedPrerequisite::class,
        ];
    }

    public function updateNecessary(): bool
    {
        $column = $this->findLegacyColumn();
        return $column !== null && $this->countPendingTasks($column) > 0;
    }

    public function executeUpdate(): bool
    {
        $column = $this->findLegacyColumn();
        if ($column === null) {
            return true;
        }
        if (!$this->tablesShareOneConnection()) {
            $this->say(sprintf(
                'Nothing migrated: %s, %s and %s are mapped to different database connections (DB.TableMapping).'
                . ' The migration of a task must run in one transaction, so map these tables to the same connection'
                . ' while the wizard runs.',
                self::TASK_TABLE,
                self::MESSAGE_TABLE,
                self::REFERENCE_TABLE,
            ));
            return false;
        }

        // Only the UIDs are fetched up front: legacy JSON values can be
        // several megabytes each (base64 images in old tool results), so
        // loading them all at once would exhaust the memory limit on real
        // installations. Each task is loaded on its own right before it is
        // migrated. The UID list is closed before the first write, which
        // must not happen on the same connection while a result set is open.
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TASK_TABLE);
        $qb->getRestrictions()->removeAll();
        $taskUids = array_map(intval(...), $qb
            ->select('uid')
            ->from(self::TASK_TABLE)
            ->where(...$this->legacyValueNotEmpty($qb, $column))
            ->orderBy('uid', 'ASC')
            ->executeQuery()
            ->fetchFirstColumn());

        $migrated = 0;
        $skipped = 0;
        foreach ($taskUids as $taskUid) {
            $row = $this->loadLegacyRow($taskUid, $column);
            if ($row === null) {
                continue;
            }
            $result = $this->migrateTask($row, $column);
            if ($result === true) {
                $migrated++;
            } elseif ($result === false) {
                $skipped++;
            }
            unset($row);
        }

        $this->say(sprintf('Migrated %d task(s), skipped %d.', $migrated, $skipped));
        return true;
    }

    /**
     * All writes for one task (messages, file references, emptying the
     * legacy value) belong to one transaction. That only holds when the
     * three tables share a connection: on separate connections the legacy
     * value would be emptied for good while the messages could still be
     * rolled back. ConnectionPool hands out one object per connection name.
     */
    private function tablesShareOneConnection(): bool
    {
        $messageConnection = $this->connectionPool->getConnectionForTable(self::MESSAGE_TABLE);
        return $this->connectionPool->getConnectionForTable(self::TASK_TABLE) === $messageConnection
            && $this->connectionPool->getConnectionForTable(self::REFERENCE_TABLE) === $messageConnection;
    }

    /**
     * @param array<string, mixed> $row
     * @return bool|null true when migrated, false when left for manual
     *                   inspection, null when another run migrated the task
     *                   in the meantime
     */
    private function migrateTask(array $row, string $column): ?bool
    {
        $taskUid = (int)$row['uid'];
        $messages = json_decode((string)$row[$column], true);
        if (!is_array($messages) || $messages === []) {
            $this->say(sprintf(
                'Task #%d: legacy messages value is not a JSON array — left untouched for manual inspection.',
                $taskUid,
            ));
            return false;
        }

        // A task that was continued after the code update but before this
        // wizard ran already has tx_agent_message records: the follow-up
        // user message and the agent's answers to it. Those belong *after*
        // the legacy conversation, so the legacy messages are inserted in
        // front of them. Not covered: a follow-up sent to this very task while
        // it is being migrated reads its sorting before the shift and can
        // land in the middle. The window is a few milliseconds per task, so
        // this is accepted instead of locking every append; the upgrade
        // notes say to run the wizard right after the schema update.

        $pid = (int)$row['pid'];
        $deleted = (int)$row['deleted'];
        $toolNameByCallId = $this->buildToolNameMap($messages);

        $connection = $this->connectionPool->getConnectionForTable(self::MESSAGE_TABLE);
        $connection->beginTransaction();
        try {
            // Claim the task first: emptying the legacy value locks the task
            // row until the commit. A second wizard run that loaded the same
            // value meanwhile waits here and then finds nothing to claim, so
            // the history cannot be inserted twice. A rollback restores the
            // value. The existing messages are counted under that lock.
            if (!$this->claimLegacyValue($taskUid, $column)) {
                $connection->rollBack();
                return null;
            }
            $existingCount = $this->countExistingMessages($taskUid);
            if ($existingCount > 0) {
                $this->shiftExistingMessages($taskUid, count($messages) * 256);
            }

            $now = time();
            $sorting = 0;
            $count = 0;
            foreach ($messages as $message) {
                if (!is_array($message)) {
                    continue;
                }
                $sorting += 256;
                $role = (string)($message['role'] ?? '');
                $toolCallId = (string)($message['tool_call_id'] ?? '');
                $toolCalls = $message['tool_calls'] ?? null;
                $toolName = (string)($message['tool_name'] ?? '');
                if ($toolName === '' && $role === 'tool' && $toolCallId !== '') {
                    $toolName = $toolNameByCallId[$toolCallId] ?? '';
                }

                $connection->insert(
                    self::MESSAGE_TABLE,
                    [
                        'pid' => $pid,
                        'tstamp' => $now,
                        'crdate' => $now,
                        'deleted' => $deleted,
                        'sorting' => $sorting,
                        'task' => $taskUid,
                        'role' => $role,
                        'content' => $this->flattenContent($message['content'] ?? null),
                        'reasoning' => (string)($message['reasoning'] ?? ''),
                        'tool_calls' => is_array($toolCalls) && $toolCalls !== [] ? $toolCalls : null,
                        'tool_call_id' => $toolCallId,
                        'tool_name' => $toolName,
                        'attachments' => 0,
                    ],
                    ['tool_calls' => Types::JSON],
                );
                $messageUid = (int)$connection->lastInsertId();
                $count++;

                $fileUids = $this->extractAttachmentFileUids($message['attachments'] ?? null);
                if ($fileUids !== []) {
                    $referenceCount = $this->createFileReferences($messageUid, $pid, $deleted, $fileUids);
                    if ($referenceCount > 0) {
                        $connection->update(
                            self::MESSAGE_TABLE,
                            ['attachments' => $referenceCount],
                            ['uid' => $messageUid],
                        );
                    }
                }
            }

            if ($count === 0) {
                // Non-empty JSON, but not a single entry was a message
                // object (e.g. a corrupted flat structure). Never trade the
                // legacy value for nothing — keep it for manual inspection.
                $connection->rollBack();
                $this->say(sprintf(
                    'Task #%d: legacy messages value contained no valid message objects — left untouched for manual inspection.',
                    $taskUid,
                ));
                return false;
            }

            $this->connectionPool->getConnectionForTable(self::TASK_TABLE)->update(
                self::TASK_TABLE,
                [self::COUNTER_COLUMN => $count + $existingCount],
                ['uid' => $taskUid],
            );

            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        if ($existingCount > 0) {
            $this->say(sprintf(
                'Task #%d: the chat was continued before this wizard ran — inserted %d legacy message(s) in front of %d existing one(s).',
                $taskUid,
                $count,
                $existingCount,
            ));
        }

        return true;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function loadLegacyRow(int $taskUid, string $column): ?array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TASK_TABLE);
        $qb->getRestrictions()->removeAll();
        $row = $qb
            ->select('uid', 'pid', 'deleted', $column)
            ->from(self::TASK_TABLE)
            ->where($qb->expr()->eq('uid', $qb->createNamedParameter($taskUid, ParameterType::INTEGER)))
            ->executeQuery()
            ->fetchAssociative();
        return $row === false ? null : $row;
    }

    private function claimLegacyValue(int $taskUid, string $column): bool
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TASK_TABLE);
        $qb->getRestrictions()->removeAll();
        return $qb
            ->update(self::TASK_TABLE)
            ->set($column, 'NULL', false)
            ->where(
                $qb->expr()->eq('uid', $qb->createNamedParameter($taskUid, ParameterType::INTEGER)),
                $qb->expr()->isNotNull($column),
            )
            ->executeStatement() > 0;
    }

    /**
     * Move the task's existing messages behind the slots the legacy
     * messages will take (sorting 256 … $offset). Existing sorting values
     * start at 256, so after the shift they are all above $offset.
     */
    private function shiftExistingMessages(int $taskUid, int $offset): void
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::MESSAGE_TABLE);
        $qb->getRestrictions()->removeAll();
        $qb
            ->update(self::MESSAGE_TABLE)
            ->set('sorting', 'sorting + ' . $offset, false)
            ->where($qb->expr()->eq('task', $qb->createNamedParameter($taskUid, ParameterType::INTEGER)))
            ->executeStatement();
    }

    /**
     * Old assistant messages carry tool_calls [{id, function: {name}}];
     * old tool messages only carry tool_call_id. Rebuild the id → name map
     * so migrated tool messages get a proper tool_name.
     *
     * @param list<mixed> $messages
     * @return array<string, string>
     */
    private function buildToolNameMap(array $messages): array
    {
        $map = [];
        foreach ($messages as $message) {
            if (!is_array($message) || !is_array($message['tool_calls'] ?? null)) {
                continue;
            }
            foreach ($message['tool_calls'] as $toolCall) {
                $id = (string)($toolCall['id'] ?? '');
                $name = (string)($toolCall['function']['name'] ?? '');
                if ($id !== '' && $name !== '') {
                    $map[$id] = $name;
                }
            }
        }
        return $map;
    }

    /**
     * Old tool results with media were stored as OpenAI-style block arrays
     * ([{type: text, text}, {type: image_url, image_url: {url: data:…}}]).
     * The new schema stores plain text — keep the text blocks, replace
     * embedded base64 images with a marker.
     */
    private function flattenContent(mixed $content): string
    {
        if (is_string($content)) {
            return $content;
        }
        if ($content === null) {
            return '';
        }
        if (!is_array($content)) {
            return (string)json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $parts = [];
        foreach ($content as $block) {
            if (is_string($block)) {
                $parts[] = $block;
                continue;
            }
            if (!is_array($block)) {
                continue;
            }
            if (isset($block['text'])) {
                $parts[] = (string)$block['text'];
                continue;
            }
            $type = (string)($block['type'] ?? 'unknown');
            $parts[] = '[' . ($type === 'image_url' ? 'inline image' : $type . ' block') . ' omitted during migration]';
        }
        return trim(implode("\n\n", array_filter($parts, static fn(string $part): bool => trim($part) !== '')));
    }

    /**
     * Old attachments were ref objects; only refs with a `uid` whose
     * sys_file row still exists survive the migration.
     *
     * @return list<int>
     */
    private function extractAttachmentFileUids(mixed $attachments): array
    {
        if (!is_array($attachments) || $attachments === []) {
            return [];
        }
        $uids = [];
        foreach ($attachments as $ref) {
            if (is_array($ref) && isset($ref['uid']) && empty($ref['unresolvable']) && (int)$ref['uid'] > 0) {
                $uids[] = (int)$ref['uid'];
            }
        }
        if ($uids === []) {
            return [];
        }

        $qb = $this->connectionPool->getQueryBuilderForTable('sys_file');
        $qb->getRestrictions()->removeAll();
        $existing = $qb
            ->select('uid')
            ->from('sys_file')
            ->where($qb->expr()->in('uid', $qb->createNamedParameter(array_values(array_unique($uids)), ArrayParameterType::INTEGER)))
            ->executeQuery()
            ->fetchFirstColumn();
        $existing = array_map(intval(...), $existing);

        return array_values(array_intersect(array_unique($uids), $existing));
    }

    /**
     * @param list<int> $fileUids
     */
    private function createFileReferences(int $messageUid, int $pid, int $deleted, array $fileUids): int
    {
        $connection = $this->connectionPool->getConnectionForTable(self::REFERENCE_TABLE);
        $now = time();
        $sorting = 0;
        foreach ($fileUids as $fileUid) {
            $sorting += 256;
            $connection->insert(
                self::REFERENCE_TABLE,
                [
                    'pid' => $pid,
                    'tstamp' => $now,
                    'crdate' => $now,
                    'deleted' => $deleted,
                    'uid_local' => $fileUid,
                    'uid_foreign' => $messageUid,
                    'tablenames' => self::MESSAGE_TABLE,
                    'fieldname' => 'attachments',
                    'sorting_foreign' => $sorting,
                ],
            );
        }
        return count($fileUids);
    }

    private function countExistingMessages(int $taskUid): int
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::MESSAGE_TABLE);
        $qb->getRestrictions()->removeAll();
        return (int)$qb
            ->count('uid')
            ->from(self::MESSAGE_TABLE)
            ->where($qb->expr()->eq('task', $qb->createNamedParameter($taskUid, ParameterType::INTEGER)))
            ->executeQuery()
            ->fetchOne();
    }

    private function countPendingTasks(string $column): int
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TASK_TABLE);
        $qb->getRestrictions()->removeAll();
        return (int)$qb
            ->count('uid')
            ->from(self::TASK_TABLE)
            ->where(...$this->legacyValueNotEmpty($qb, $column))
            ->executeQuery()
            ->fetchOne();
    }

    /**
     * @return list<string>
     */
    private function legacyValueNotEmpty(\TYPO3\CMS\Core\Database\Query\QueryBuilder $qb, string $column): array
    {
        // v0.0.3 declared the column as `json`. On MySQL that is a native
        // JSON column, and comparing it with a string compares against a
        // JSON *string*: a stored `null` or `[]` would never equal 'null' or
        // '[]', so empty tasks would count as pending forever. Casting to
        // text first makes the comparison work on every platform.
        $quoted = $qb->quoteIdentifier($column);
        $platform = $this->connectionPool->getConnectionForTable(self::TASK_TABLE)->getDatabasePlatform();
        $asText = match (true) {
            $platform instanceof AbstractMySQLPlatform => 'CAST(' . $quoted . ' AS CHAR)',
            $platform instanceof PostgreSQLPlatform => 'CAST(' . $quoted . ' AS TEXT)',
            default => $quoted,
        };
        return [
            $qb->expr()->isNotNull($column),
            // built by hand: expr()->notIn() would quote the CAST as a column name
            $asText . ' NOT IN (' . implode(', ', [
                $qb->createNamedParameter(''),
                $qb->createNamedParameter('null'),
                $qb->createNamedParameter('[]'),
            ]) . ')',
        ];
    }

    /**
     * Locate the legacy JSON column. The type check guards against the
     * (theoretical) case of a column named `messages` that already is the
     * integer counter — that one must not be treated as legacy data.
     */
    private function findLegacyColumn(): ?string
    {
        $connection = $this->connectionPool->getConnectionForTable(self::TASK_TABLE);
        $schemaManager = $connection->createSchemaManager();
        if (!$schemaManager->tablesExist([self::TASK_TABLE])) {
            return null;
        }

        $columns = $schemaManager->listTableColumns(self::TASK_TABLE);
        foreach (self::LEGACY_COLUMNS as $candidate) {
            foreach ($columns as $column) {
                if (strtolower(trim($column->getName(), '`"[]')) !== $candidate) {
                    continue;
                }
                $type = $column->getType();
                if ($type instanceof IntegerType || $type instanceof BigIntType || $type instanceof SmallIntType) {
                    continue 2;
                }
                return $candidate;
            }
        }
        return null;
    }

    private function say(string $message): void
    {
        $this->output?->writeln($message);
    }
}
