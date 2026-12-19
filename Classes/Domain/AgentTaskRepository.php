<?php

declare(strict_types=1);

namespace Hn\Agent\Domain;

use Doctrine\DBAL\ParameterType;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Database\ConnectionPool;

class AgentTaskRepository
{
    private const TABLE = 'tx_agent_task';
    private const CHANGE_TABLE = 'tx_agent_task_change';

    public function __construct(
        private readonly ConnectionPool $connectionPool,
    ) {}

    /**
     * Find a task by UID (no restriction enforcement — caller decides access).
     */
    public function findByUid(int $uid): array|false
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $queryBuilder->getRestrictions()->removeAll();

        return $queryBuilder
            ->select('*')
            ->from(self::TABLE)
            ->where($queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter($uid)))
            ->executeQuery()
            ->fetchAssociative();
    }

    /**
     * Find a task by UID, restricted to a specific backend user (admins see all).
     */
    public function findByUidForUser(int $uid, int $userId, bool $isAdmin): ?array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $qb->select('*')
            ->from(self::TABLE)
            ->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid, ParameterType::INTEGER)));

        if (!$isAdmin) {
            $qb->andWhere($qb->expr()->eq('cruser_id', $qb->createNamedParameter($userId, ParameterType::INTEGER)));
        }

        $row = $qb->executeQuery()->fetchAssociative();
        return $row !== false ? $row : null;
    }

    /**
     * Load tasks restricted to one or more page UIDs.
     * Empty $pageIds yields an empty result (no query is dispatched).
     *
     * `$userId` filters by creator; pass null to load tasks of all users
     * (only intended for admin views).
     *
     * @param int[] $pageIds
     * @return array<int, array{uid:int,pid:int,title:string,status:int,tstamp:int,crdate:int,cruser_id:int,pageTitle:string}>
     */
    public function findTasksForUser(?int $userId, array $pageIds, int $limit = 500): array
    {
        if ($pageIds === []) {
            return [];
        }
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $qb
            ->select('uid', 'pid', 'title', 'status', 'tstamp', 'crdate', 'cruser_id')
            ->from(self::TABLE)
            ->where(
                $qb->expr()->in('pid', $qb->createNamedParameter($pageIds, \Doctrine\DBAL\ArrayParameterType::INTEGER)),
            )
            ->orderBy('tstamp', 'DESC')
            // Tasks touched in the same second: newest first, deterministically.
            ->addOrderBy('uid', 'DESC')
            ->setMaxResults($limit);
        if ($userId !== null) {
            $qb->andWhere($qb->expr()->eq('cruser_id', $qb->createNamedParameter($userId, ParameterType::INTEGER)));
        }
        return $this->addPageTitles($qb->executeQuery()->fetchAllAssociative());
    }

    /**
     * The most recently active tasks of one backend user, on any page,
     * including where each was started (context record and return_url).
     *
     * @return array<int, array{uid:int,pid:int,title:string,status:int,tstamp:int,crdate:int,cruser_id:int,context_table:string,context_uid:int,return_url:string,pageTitle:string}>
     */
    public function findRecentTasksOfUser(int $userId, int $limit): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $tasks = $qb
            ->select('uid', 'pid', 'title', 'status', 'tstamp', 'crdate', 'cruser_id', 'context_table', 'context_uid', 'return_url')
            ->from(self::TABLE)
            ->where($qb->expr()->eq('cruser_id', $qb->createNamedParameter($userId, ParameterType::INTEGER)))
            ->orderBy('tstamp', 'DESC')
            ->addOrderBy('uid', 'DESC')
            ->setMaxResults($limit)
            ->executeQuery()
            ->fetchAllAssociative();
        return $this->addPageTitles($tasks);
    }

    /**
     * @param array<int, array<string, mixed>> $tasks
     * @return array<int, array<string, mixed>>
     */
    private function addPageTitles(array $tasks): array
    {
        $titleCache = [];
        foreach ($tasks as &$task) {
            $pid = (int)$task['pid'];
            if (!array_key_exists($pid, $titleCache)) {
                $pageRecord = BackendUtility::getRecord('pages', $pid);
                $titleCache[$pid] = $pageRecord !== null
                    ? BackendUtility::getRecordTitle('pages', $pageRecord)
                    : 'Seite #' . $pid;
            }
            $task['pageTitle'] = $titleCache[$pid];
        }
        unset($task);
        return $tasks;
    }

    /**
     * Distinct list of backend users that created at least one task on the
     * given pages. Used to populate the admin's user-filter dropdown.
     *
     * @param int[] $pageIds
     * @return array<int, array{uid:int,username:string,realName:string}>
     */
    public function findTaskCreatorsOnPages(array $pageIds): array
    {
        if ($pageIds === []) {
            return [];
        }
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $qb->getRestrictions()->removeAll();
        return $qb
            ->select('u.uid', 'u.username', 'u.realName')
            ->from(self::TABLE, 't')
            ->join('t', 'be_users', 'u', $qb->expr()->eq('u.uid', $qb->quoteIdentifier('t.cruser_id')))
            ->where(
                $qb->expr()->in('t.pid', $qb->createNamedParameter($pageIds, \Doctrine\DBAL\ArrayParameterType::INTEGER)),
                $qb->expr()->eq('u.deleted', 0),
            )
            ->groupBy('u.uid', 'u.username', 'u.realName')
            ->orderBy('u.realName', 'ASC')
            ->addOrderBy('u.username', 'ASC')
            ->executeQuery()
            ->fetchAllAssociative();
    }

    /**
     * Find pending tasks for batch processing.
     *
     * @return array<int, array{uid: int, title: string}>
     */
    public function findPendingTasks(int $limit = 10): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        return $qb
            ->select('uid', 'title')
            ->from(self::TABLE)
            ->where(
                $qb->expr()->eq('status', $qb->createNamedParameter(TaskStatus::Pending->value)),
                $qb->expr()->eq('deleted', 0),
                $qb->expr()->eq('hidden', 0),
            )
            ->orderBy('crdate', 'ASC')
            ->setMaxResults($limit)
            ->executeQuery()
            ->fetchAllAssociative();
    }

    /**
     * Bulk-Reset für PHP-Timeout-Recovery: setzt alle InProgress-Tasks, deren
     * `tstamp` länger als `$staleAfterSeconds` zurückliegt, atomar auf Pending
     * zurück. Der reguläre Pending-Scan greift sie danach wieder auf, und
     * `AgentService::run()` setzt aus den persistierten `messages` fort.
     *
     * Parallele Aufrufe sind unkritisch: nach dem ersten UPDATE greift die
     * WHERE-Bedingung `status = InProgress` nicht mehr, doppelter Reclaim
     * ist ausgeschlossen.
     *
     * @return int Anzahl reclaimter Tasks
     */
    public function reclaimStaleInProgressTasks(int $staleAfterSeconds): int
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        return $qb
            ->update(self::TABLE)
            ->set('status', TaskStatus::Pending->value, true, ParameterType::INTEGER)
            ->set('tstamp', time(), true, ParameterType::INTEGER)
            ->set('lease_token', '')
            ->where(
                $qb->expr()->eq('status', $qb->createNamedParameter(TaskStatus::InProgress->value, ParameterType::INTEGER)),
                $qb->expr()->lt('tstamp', $qb->createNamedParameter(time() - $staleAfterSeconds, ParameterType::INTEGER)),
                $qb->expr()->eq('deleted', 0),
                $qb->expr()->eq('hidden', 0),
            )
            ->executeStatement();
    }

    /**
     * Lease heartbeat: bumps `tstamp` of a running task so that
     * reclaimStaleInProgressTasks() does not mistake an active run for one
     * whose PHP process died. CAS on `status = InProgress`: a task that was
     * cancelled, ended or failed in the meantime is left untouched, so a
     * heartbeat can never revive it.
     *
     * The update is also bound to the token that claim() handed out to this
     * run. After a reclaim, a run that missed its deadline and comes back
     * holds a stale token, so it cannot keep the lease of the run that
     * claimed the task after it alive.
     *
     * Returns nothing on purpose: MySQL reports 0 affected rows when the
     * value did not change (two heartbeats within the same second), so the
     * row count says nothing about whether the task is still InProgress.
     * Callers that need the status must read it.
     */
    public function refreshLease(int $taskUid, string $leaseToken): void
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $qb
            ->update(self::TABLE)
            ->set('tstamp', time(), true, ParameterType::INTEGER)
            ->where(
                $qb->expr()->eq('uid', $qb->createNamedParameter($taskUid, ParameterType::INTEGER)),
                $qb->expr()->eq('status', $qb->createNamedParameter(TaskStatus::InProgress->value, ParameterType::INTEGER)),
                $qb->expr()->eq('lease_token', $qb->createNamedParameter($leaseToken)),
            )
            ->executeStatement();
    }

    /**
     * Renew the lease and confirm that this claim still holds the task. Inside
     * a transaction, the update keeps the task row locked until the commit,
     * so the claim cannot be taken over before the caller's writes are
     * committed. (The affected-row count is not used: MySQL reports 0 when
     * the timestamp did not change.)
     */
    public function confirmLease(int $taskUid, string $leaseToken): bool
    {
        $this->refreshLease($taskUid, $leaseToken);
        $task = $this->findByUid($taskUid);
        return $task !== false
            && (int)$task['status'] === TaskStatus::InProgress->value
            && (string)$task['lease_token'] === $leaseToken;
    }

    /**
     * Lease-Akquise: atomar von jedem inaktiven Status nach InProgress.
     * CAS-Prädikat `status != InProgress` verhindert, dass zwei Prozesse
     * denselben Task gleichzeitig bearbeiten.
     *
     * Returns the lease token of this claim, or null when another process
     * holds the lease. The run passes the token to refreshLease(), which
     * binds its heartbeat to this claim.
     */
    public function claim(int $taskUid): ?string
    {
        $leaseToken = bin2hex(random_bytes(16));
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $affected = $qb
            ->update(self::TABLE)
            ->set('status', TaskStatus::InProgress->value, true, ParameterType::INTEGER)
            ->set('tstamp', time(), true, ParameterType::INTEGER)
            ->set('lease_token', $leaseToken)
            ->where(
                $qb->expr()->eq('uid', $qb->createNamedParameter($taskUid, ParameterType::INTEGER)),
                $qb->expr()->neq('status', $qb->createNamedParameter(TaskStatus::InProgress->value, ParameterType::INTEGER)),
            )
            ->executeStatement();
        return $affected > 0 ? $leaseToken : null;
    }

    /**
     * Insert a new task and return its UID. Messages are persisted separately
     * via AgentMessageRepository (see AgentService::persistInitialMessages).
     */
    public function insert(int $pid, int $cruserId, string $title, string $prompt, string $contextTable = '', int $contextUid = 0, string $returnUrl = '', int $workspaceId = 0): int
    {
        $now = time();
        $connection = $this->connectionPool->getConnectionForTable(self::TABLE);
        $connection->insert(
            self::TABLE,
            [
                'pid' => $pid,
                'cruser_id' => $cruserId,
                'tstamp' => $now,
                'crdate' => $now,
                'title' => $title,
                'prompt' => $prompt,
                'status' => TaskStatus::Pending->value,
                'result' => '',
                'context_table' => $contextTable,
                'context_uid' => $contextUid,
                'return_url' => $returnUrl,
                'workspace_id' => $workspaceId,
            ],
        );
        return (int)$connection->lastInsertId();
    }

    /**
     * Persistiert das Terminal-Result als Denormalisierung der letzten
     * Assistant-Nachricht (bzw. eines Fehlertexts). Peer zu saveMessages,
     * keine Statusänderung — Aufrufer schreibt vor dem State-Machine-Trigger.
     */
    /**
     * With a lease token, the result is only written while that claim still
     * holds the task and the task is still In Progress: a run that was
     * reclaimed cannot overwrite the result of the run that claimed the task
     * after it, and a run that the user cancelled does not write over it.
     */
    public function saveResult(int $taskUid, string $result, ?string $leaseToken = null): void
    {
        $criteria = ['uid' => $taskUid];
        if ($leaseToken !== null) {
            $criteria['lease_token'] = $leaseToken;
            $criteria['status'] = TaskStatus::InProgress->value;
        }
        $this->connectionPool
            ->getConnectionForTable(self::TABLE)
            ->update(
                self::TABLE,
                ['result' => $result, 'tstamp' => time()],
                $criteria,
            );
    }

    /**
     * Atomarer Terminal-Statuswechsel: CAS von `status = InProgress` auf
     * `$to`, optional mit zusätzlichen WHERE-Kriterien (etwa `cruser_id`
     * für die Cancel-ACL). Wird ausschließlich von TaskStateMachine
     * aufgerufen. Kein Overwrite bei zwischenzeitlich extern gesetztem
     * Cancel/Ended/Failed — genau das war die Rolle des alten finalize().
     *
     * @param array<string, int|string> $extraCriteria zusätzliche WHERE-Klauseln
     */
    public function casFromInProgress(int $taskUid, TaskStatus $to, array $extraCriteria = []): bool
    {
        $criteria = [
            'uid' => $taskUid,
            'status' => TaskStatus::InProgress->value,
        ] + $extraCriteria;

        $affected = $this->connectionPool
            ->getConnectionForTable(self::TABLE)
            ->update(
                self::TABLE,
                ['status' => $to->value, 'tstamp' => time()],
                $criteria,
            );
        return $affected > 0;
    }

    /**
     * Record a workspace change associated with a task.
     */
    public function addChange(int $taskUid, string $tablename, int $recordUid, int $workspaceRecordUid, int $pageId, int $workspacePageId): void
    {
        $this->connectionPool
            ->getConnectionForTable(self::CHANGE_TABLE)
            ->insert(self::CHANGE_TABLE, [
                'task_uid' => $taskUid,
                'tablename' => $tablename,
                'record_uid' => $recordUid,
                'workspace_record_uid' => $workspaceRecordUid,
                'page_id' => $pageId,
                'workspace_page_id' => $workspacePageId,
            ]);
    }

    /**
     * Get all tracked changes for a task.
     *
     * @return array<int, array{task_uid: int, tablename: string, record_uid: int, workspace_record_uid: int}>
     */
    public function getChanges(int $taskUid): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::CHANGE_TABLE);
        return $qb
            ->select('*')
            ->from(self::CHANGE_TABLE)
            ->where($qb->expr()->eq('task_uid', $qb->createNamedParameter($taskUid, ParameterType::INTEGER)))
            ->executeQuery()
            ->fetchAllAssociative();
    }

    /**
     * Remove tracked changes matching a table and record UID.
     * Matches against both record_uid and workspace_record_uid since the
     * provided UID may refer to either the live or the workspace version.
     */
    public function removeChangeByRecord(string $tablename, int $uid): void
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::CHANGE_TABLE);
        $qb->delete(self::CHANGE_TABLE)
            ->where(
                $qb->expr()->eq('tablename', $qb->createNamedParameter($tablename)),
                $qb->expr()->or(
                    $qb->expr()->eq('record_uid', $qb->createNamedParameter($uid, ParameterType::INTEGER)),
                    $qb->expr()->eq('workspace_record_uid', $qb->createNamedParameter($uid, ParameterType::INTEGER)),
                ),
            )
            ->executeStatement();
    }
}
