<?php

declare(strict_types=1);

namespace Hn\Agent\Tests\Functional\Updates;

use Doctrine\DBAL\ParameterType;
use Hn\Agent\Domain\AgentMessageRepository;
use Hn\Agent\Updates\MigrateTaskMessagesUpdateWizard;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

class MigrateTaskMessagesUpdateWizardTest extends FunctionalTestCase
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
        $this->dropLegacyColumns();
    }

    /**
     * The testing framework keeps the schema between the tests of a class —
     * remove leftover legacy columns so every test starts from the clean
     * post-upgrade schema.
     */
    private function dropLegacyColumns(): void
    {
        $connection = $this->connectionPool->getConnectionForTable('tx_agent_task');
        $existing = array_keys($connection->createSchemaManager()->listTableColumns('tx_agent_task'));
        foreach (['messages', 'zzz_deleted_messages'] as $column) {
            if (in_array($column, $existing, true)) {
                $connection->executeStatement('ALTER TABLE tx_agent_task DROP COLUMN ' . $column);
            }
        }
    }

    private function createWizard(): MigrateTaskMessagesUpdateWizard
    {
        return new MigrateTaskMessagesUpdateWizard($this->connectionPool);
    }

    /**
     * Simulate the pre-upgrade schema: the JSON column still exists because
     * the schema migrator never converts it (the new counter has a fresh
     * name). `zzz_deleted_messages` covers the state after the admin ran the
     * "remove unused fields" rename in the database analyzer.
     */
    private function addLegacyColumn(string $name = 'messages'): void
    {
        // v0.0.3 declared `messages json`: a native JSON column on MySQL and
        // MariaDB, a text column on SQLite.
        $this->connectionPool
            ->getConnectionForTable('tx_agent_task')
            ->executeStatement('ALTER TABLE tx_agent_task ADD ' . $name . ($this->isMysql() ? ' JSON' : ' TEXT'));
    }

    private function isMysql(): bool
    {
        return $this->connectionPool->getConnectionForTable('tx_agent_task')->getDatabasePlatform()
            instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
    }

    /**
     * Stores the conversation the way v0.0.3 did: its AgentTaskRepository
     * wrote the array through Doctrine's JSON type, which encodes with these
     * flags.
     */
    private function insertLegacyTask(array $messages, string $column = 'messages', int $deleted = 0): int
    {
        return $this->insertLegacyRow(
            json_encode($messages, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR),
            $column,
            $deleted,
        );
    }

    private function insertRawLegacyValue(string $value, string $column = 'messages'): int
    {
        return $this->insertLegacyRow($value, $column);
    }

    /**
     * Writes the legacy value verbatim through the QueryBuilder.
     * Connection::insert() would convert it based on the cached table schema,
     * which does not know the column this test added at runtime: TYPO3 13
     * then binds a PHP array as "Array", TYPO3 14 encodes a string twice.
     */
    private function insertLegacyRow(string $value, string $column, int $deleted = 0): int
    {
        $qb = $this->connectionPool->getQueryBuilderForTable('tx_agent_task');
        $qb->insert('tx_agent_task')
            ->values([
                'pid' => $qb->createNamedParameter(0, ParameterType::INTEGER),
                'title' => $qb->createNamedParameter('Legacy task'),
                'prompt' => $qb->createNamedParameter('prompt'),
                'status' => $qb->createNamedParameter(2, ParameterType::INTEGER),
                'deleted' => $qb->createNamedParameter($deleted, ParameterType::INTEGER),
                $column => $qb->createNamedParameter($value),
            ], false)
            ->executeStatement();
        return (int)$this->connectionPool->getConnectionForTable('tx_agent_task')->lastInsertId();
    }

    private function insertSysFile(string $name): int
    {
        $connection = $this->connectionPool->getConnectionForTable('sys_file');
        $connection->insert('sys_file', [
            'pid' => 0,
            'storage' => 1,
            'identifier' => '/' . $name,
            'name' => $name,
        ]);
        return (int)$connection->lastInsertId();
    }

    private function getTaskRow(int $uid): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable('tx_agent_task');
        $qb->getRestrictions()->removeAll();
        return $qb->select('*')->from('tx_agent_task')
            ->where($qb->expr()->eq('uid', $uid))
            ->executeQuery()->fetchAssociative() ?: [];
    }

    private function getMessageRows(int $taskUid): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable('tx_agent_message');
        $qb->getRestrictions()->removeAll();
        return $qb->select('*')->from('tx_agent_message')
            ->where($qb->expr()->eq('task', $taskUid))
            ->orderBy('sorting', 'ASC')
            ->executeQuery()->fetchAllAssociative();
    }

    public function testUpdateNotNecessaryWithoutLegacyColumn(): void
    {
        self::assertFalse($this->createWizard()->updateNecessary());
    }

    public function testUpdateNotNecessaryWhenLegacyColumnIsEmpty(): void
    {
        $this->addLegacyColumn();
        if (!$this->isMysql()) {
            // a JSON column cannot hold an empty string
            $this->insertRawLegacyValue('');
        }
        $this->insertRawLegacyValue('null');
        $this->insertRawLegacyValue('[]');
        self::assertFalse($this->createWizard()->updateNecessary());
    }

    public function testMigratesConversationIntoMessageRecords(): void
    {
        $this->addLegacyColumn();
        $fileUid = $this->insertSysFile('screenshot.png');
        $taskUid = $this->insertLegacyTask([
            ['role' => 'system', 'content' => 'You are a helpful TYPO3 CMS assistant.'],
            [
                'role' => 'user',
                'content' => 'Describe this page',
                'attachments' => [
                    ['uid' => $fileUid, 'identifier' => '1:/screenshot.png', 'name' => 'screenshot.png', 'mime_type' => 'image/png'],
                    ['name' => 'gone.pdf', 'unresolvable' => true],
                    ['uid' => 99999, 'identifier' => '1:/missing.png', 'name' => 'missing.png'],
                ],
            ],
            [
                'role' => 'assistant',
                'content' => 'Ich lade die Seite.',
                'tool_calls' => [
                    ['id' => 'call_001', 'type' => 'function', 'function' => ['name' => 'GetPage', 'arguments' => '{"uid":1}']],
                ],
            ],
            [
                'role' => 'tool',
                'tool_call_id' => 'call_001',
                'content' => [
                    ['type' => 'text', 'text' => 'Page loaded.'],
                    ['type' => 'image_url', 'image_url' => ['url' => 'data:image/png;base64,AAAA']],
                ],
            ],
            ['role' => 'assistant', 'content' => 'Fertig.'],
        ]);

        $wizard = $this->createWizard();
        self::assertTrue($wizard->updateNecessary());
        self::assertTrue($wizard->executeUpdate());

        $messages = $this->getMessageRows($taskUid);
        self::assertCount(5, $messages);
        self::assertSame(
            ['system', 'user', 'assistant', 'tool', 'assistant'],
            array_column($messages, 'role'),
        );

        // user attachments: resolvable ref became a sys_file_reference, the rest was dropped
        self::assertSame(1, (int)$messages[1]['attachments']);
        $qb = $this->connectionPool->getQueryBuilderForTable('sys_file_reference');
        $qb->getRestrictions()->removeAll();
        $reference = $qb->select('*')->from('sys_file_reference')
            ->where(
                $qb->expr()->eq('tablenames', $qb->createNamedParameter('tx_agent_message')),
                $qb->expr()->eq('uid_foreign', (int)$messages[1]['uid']),
            )
            ->executeQuery()->fetchAllAssociative();
        self::assertCount(1, $reference);
        self::assertSame($fileUid, (int)$reference[0]['uid_local']);
        self::assertSame('attachments', $reference[0]['fieldname']);

        // assistant tool_calls survive as JSON
        $toolCalls = json_decode((string)$messages[2]['tool_calls'], true);
        self::assertSame('GetPage', $toolCalls[0]['function']['name']);

        // tool message: tool_name derived from the assistant's tool_calls,
        // block content flattened, base64 image replaced by a marker
        self::assertSame('call_001', $messages[3]['tool_call_id']);
        self::assertSame('GetPage', $messages[3]['tool_name']);
        self::assertStringContainsString('Page loaded.', (string)$messages[3]['content']);
        self::assertStringContainsString('[inline image omitted during migration]', (string)$messages[3]['content']);
        self::assertStringNotContainsString('base64', (string)$messages[3]['content']);

        // task row: counter filled, legacy column emptied → wizard done
        $task = $this->getTaskRow($taskUid);
        self::assertSame(5, (int)$task['chat_messages']);
        self::assertNull($task['messages']);
        self::assertFalse($wizard->updateNecessary());

        // migrated history is readable through the regular repository
        $repository = new AgentMessageRepository($this->connectionPool);
        $hydrated = $repository->findByTask($taskUid);
        self::assertCount(5, $hydrated);
        self::assertSame([$fileUid], $hydrated[1]['attachments']);
    }

    public function testMigratesFromRenamedZzzDeletedColumn(): void
    {
        $this->addLegacyColumn('zzz_deleted_messages');
        $taskUid = $this->insertLegacyTask([
            ['role' => 'system', 'content' => 'sys'],
            ['role' => 'user', 'content' => 'hello'],
        ], 'zzz_deleted_messages');

        $wizard = $this->createWizard();
        self::assertTrue($wizard->updateNecessary());
        self::assertTrue($wizard->executeUpdate());

        self::assertCount(2, $this->getMessageRows($taskUid));
        $task = $this->getTaskRow($taskUid);
        self::assertSame(2, (int)$task['chat_messages']);
        self::assertNull($task['zzz_deleted_messages']);
    }

    public function testDeletedTaskGetsDeletedMessages(): void
    {
        $this->addLegacyColumn();
        $taskUid = $this->insertLegacyTask([
            ['role' => 'user', 'content' => 'hello'],
        ], deleted: 1);

        self::assertTrue($this->createWizard()->executeUpdate());

        $messages = $this->getMessageRows($taskUid);
        self::assertCount(1, $messages);
        self::assertSame(1, (int)$messages[0]['deleted']);
    }

    public function testInvalidJsonIsKeptForManualInspection(): void
    {
        if ($this->isMysql()) {
            self::markTestSkipped('A native JSON column cannot hold invalid JSON.');
        }
        $this->addLegacyColumn();
        $taskUid = $this->insertRawLegacyValue('{broken');

        self::assertTrue($this->createWizard()->executeUpdate());

        self::assertCount(0, $this->getMessageRows($taskUid));
        self::assertSame('{broken', $this->getTaskRow($taskUid)['messages']);
    }

    public function testJsonWithoutMessageObjectsIsKeptForManualInspection(): void
    {
        $this->addLegacyColumn();
        // decodes to a non-empty array, but none of its entries are message objects
        $taskUid = $this->insertRawLegacyValue('{"role":"user","content":"hi"}');

        self::assertTrue($this->createWizard()->executeUpdate());

        self::assertCount(0, $this->getMessageRows($taskUid));
        $task = $this->getTaskRow($taskUid);
        // compared decoded: MySQL normalizes the whitespace of JSON values
        self::assertSame(['role' => 'user', 'content' => 'hi'], json_decode((string)$task['messages'], true));
        self::assertSame(0, (int)$task['chat_messages']);
    }

    /**
     * A chat continued after the code update but before the wizard ran
     * already has the follow-up messages as records. The legacy history must
     * end up in front of them instead of being skipped.
     */
    public function testChatContinuedBeforeWizardGetsLegacyHistoryInFront(): void
    {
        $this->addLegacyColumn();
        $taskUid = $this->insertLegacyTask([
            ['role' => 'system', 'content' => 'sys'],
            ['role' => 'user', 'content' => 'first question'],
            ['role' => 'assistant', 'content' => 'first answer'],
        ]);
        $repository = new AgentMessageRepository($this->connectionPool);
        $repository->append($taskUid, 0, ['role' => 'user', 'content' => 'follow-up after update']);
        $repository->append($taskUid, 0, ['role' => 'assistant', 'content' => 'answer without history']);

        $wizard = $this->createWizard();
        self::assertTrue($wizard->updateNecessary());
        self::assertTrue($wizard->executeUpdate());

        self::assertSame(
            ['sys', 'first question', 'first answer', 'follow-up after update', 'answer without history'],
            array_column($this->getMessageRows($taskUid), 'content'),
        );
        $task = $this->getTaskRow($taskUid);
        self::assertNull($task['messages']);
        self::assertSame(5, (int)$task['chat_messages']);
        self::assertFalse($wizard->updateNecessary());

        // the next follow-up lands at the end, behind the merged history
        $repository->append($taskUid, 0, ['role' => 'user', 'content' => 'next follow-up']);
        $contents = array_column($repository->findByTask($taskUid), 'content');
        self::assertSame('next follow-up', end($contents));

        // running the wizard again changes nothing
        self::assertTrue($wizard->executeUpdate());
        self::assertCount(6, $this->getMessageRows($taskUid));
    }

    public function testMigratesEveryTaskOneByOne(): void
    {
        $this->addLegacyColumn();
        $first = $this->insertLegacyTask([['role' => 'user', 'content' => 'task one']]);
        $broken = $this->insertRawLegacyValue('"not a message list"');
        $second = $this->insertLegacyTask([
            ['role' => 'user', 'content' => 'task two'],
            ['role' => 'assistant', 'content' => str_repeat('x', 200000)],
        ]);

        self::assertTrue($this->createWizard()->executeUpdate());

        self::assertSame(['task one'], array_column($this->getMessageRows($first), 'content'));
        self::assertCount(2, $this->getMessageRows($second));
        self::assertSame(200000, strlen((string)$this->getMessageRows($second)[1]['content']));
        self::assertNull($this->getTaskRow($first)['messages']);
        self::assertNull($this->getTaskRow($second)['messages']);
        self::assertSame('"not a message list"', $this->getTaskRow($broken)['messages']);
    }

    /**
     * On separate connections the legacy value would be emptied outside the
     * message transaction, so a failure could lose the conversation. The
     * wizard must refuse before it writes anything.
     */
    public function testRefusesWhenTablesUseDifferentConnections(): void
    {
        $this->addLegacyColumn();
        $messages = [['role' => 'user', 'content' => 'keep me']];
        $taskUid = $this->insertLegacyTask($messages);

        $dbConfiguration = $GLOBALS['TYPO3_CONF_VARS']['DB'];
        $GLOBALS['TYPO3_CONF_VARS']['DB']['Connections']['Second'] = $dbConfiguration['Connections']['Default'];
        $GLOBALS['TYPO3_CONF_VARS']['DB']['TableMapping']['sys_file_reference'] = 'Second';
        try {
            self::assertFalse($this->createWizard()->executeUpdate());
        } finally {
            $GLOBALS['TYPO3_CONF_VARS']['DB'] = $dbConfiguration;
        }

        self::assertSame([], $this->getMessageRows($taskUid));
        self::assertSame($messages, json_decode((string)$this->getTaskRow($taskUid)['messages'], true));
    }

    /**
     * Two overlapping wizard runs: run B loaded the legacy value before run A
     * committed. When B gets to migrate it, the value is already claimed, so
     * B must neither insert the history a second time nor touch the task.
     */
    public function testRunWithStaleLegacyValueDoesNotDuplicateHistory(): void
    {
        $this->addLegacyColumn();
        $taskUid = $this->insertLegacyTask([
            ['role' => 'user', 'content' => 'legacy question'],
            ['role' => 'assistant', 'content' => 'legacy answer'],
        ]);
        $repository = new AgentMessageRepository($this->connectionPool);
        $repository->append($taskUid, 0, ['role' => 'user', 'content' => 'follow-up']);
        $staleRow = $this->getTaskRow($taskUid);

        $runB = $this->createWizard();
        self::assertTrue($this->createWizard()->executeUpdate());
        $result = (new \ReflectionMethod($runB, 'migrateTask'))->invoke($runB, $staleRow, 'messages');

        self::assertNull($result);
        self::assertSame(
            ['legacy question', 'legacy answer', 'follow-up'],
            array_column($this->getMessageRows($taskUid), 'content'),
        );
        self::assertSame(3, (int)$this->getTaskRow($taskUid)['chat_messages']);
    }
}
