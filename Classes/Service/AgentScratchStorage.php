<?php

declare(strict_types=1);

namespace Hn\Agent\Service;

use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Resource\Enum\DuplicationBehavior;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\Folder;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\ResourceStorage;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Utility\PathUtility;

/**
 * Non-public FAL storage for chat uploads and agent-generated binary tool
 * outputs (ReadFile-style ImageContent, screenshots, etc.), in
 * var/agent-scratch/ below the project path.
 *
 * In Composer installations that folder is outside public/ and cannot be
 * reached over HTTP. In classic installations the project path is the web
 * root, so the folder is inside it, and `is_public = 0` only stops FAL from
 * generating URLs; it does not block direct requests. The base folder
 * therefore gets a deny-all .htaccess (Apache). Other web servers need an
 * equivalent rule for var/agent-scratch/ (see README).
 *
 * Files are content-addressed (sha256) per task subfolder — repeated
 * tool outputs with identical bytes reuse the existing sys_file via a
 * new sys_file_reference rather than duplicating storage.
 *
 * The FAL storage record is self-provisioned on first use, so the
 * extension needs no separate setup step.
 */
class AgentScratchStorage
{
    private const STORAGE_NAME = 'Agent Scratch';
    private const BASE_PATH = 'var/agent-scratch/';

    /**
     * Written into the base folder. Matters in classic installations, where
     * var/agent-scratch/ lies inside the web root (see class comment).
     */
    private const DENY_ALL_HTACCESS = <<<'HTACCESS'
        # Written by EXT:agent. Chat uploads and tool output must never be
        # served directly; the backend reads them through FAL.
        <IfModule mod_authz_core.c>
            Require all denied
        </IfModule>
        <IfModule !mod_authz_core.c>
            Order allow,deny
            Deny from all
        </IfModule>

        HTACCESS;

    private ?ResourceStorage $storage = null;
    private ?int $cachedStorageUid = null;

    public function __construct(
        private readonly StorageRepository $storageRepository,
        private readonly ResourceFactory $resourceFactory,
        private readonly ConnectionPool $connectionPool,
    ) {}

    /**
     * Persist binary tool output into the scratch storage and return the
     * sys_file. Content-addressed: identical bytes for the same task
     * return the existing file instead of writing a duplicate.
     */
    public function store(int $taskUid, string $binary, string $mimeType): File
    {
        $storage = $this->getStorage();
        $folder = $this->ensureTaskFolder($storage, $taskUid);

        $hash = hash('sha256', $binary);
        $extension = $this->extensionFor($mimeType);
        $filename = $hash . ($extension !== '' ? '.' . $extension : '');

        if ($storage->hasFileInFolder($filename, $folder)) {
            $existing = $storage->getFileInFolder($filename, $folder);
            if ($existing instanceof File) {
                return $existing;
            }
        }

        $tmp = GeneralUtility::tempnam('agent-scratch-');
        file_put_contents($tmp, $binary);
        try {
            return $storage->addFile($tmp, $folder, $filename, DuplicationBehavior::REPLACE, false);
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    /**
     * True if the file lives in the agent scratch storage. Cheap identity
     * check on the storage UID — no permission touch, no file read.
     */
    public function isScratchFile(File $file): bool
    {
        return $this->isScratchStorageUid($file->getStorage()->getUid());
    }

    /**
     * Cheap identity check on a storage UID. Used both internally and by the
     * AfterResourceStorageInitializationEvent listener that unlocks permissions
     * on this storage for every consumer (incl. Core's /typo3/file_upload).
     */
    public function isScratchStorageUid(int $storageUid): bool
    {
        // Called from AgentScratchStorageInitializer on every storage init —
        // cache the lookup so we don't hit sys_file_storage per query. Only a
        // found record is cached: createStorageRecord() initializes the other
        // storages before the record exists, so a cached miss would hide the
        // new storage for the rest of the request.
        if ($this->cachedStorageUid === null) {
            $uid = $this->findStorageUid();
            if ($uid === null) {
                return false;
            }
            $this->cachedStorageUid = $uid;
        }
        return $this->cachedStorageUid === $storageUid;
    }

    /**
     * Combined identifier of a per-BE-user landing folder for chat-composer
     * uploads (e.g. "3:/user_42/"). The DragUploader in the composer receives
     * this via `data-target-folder` and posts uploads straight into the
     * scratch storage instead of fileadmin/user_upload/.
     *
     * We use a user-scoped folder rather than a task-scoped one because the
     * composer is rendered in contexts (chat list, embedded new-task widget)
     * where no task UID exists yet. Content-addressing in store() keeps
     * duplicate uploads from consuming extra space.
     */
    public function ensureUploadIdentifierForUser(int $beUserUid): string
    {
        $storage = $this->getStorage();
        $folder = $this->ensureUserFolder($storage, $beUserUid);
        return $folder->getCombinedIdentifier();
    }

    private function getStorage(): ResourceStorage
    {
        if ($this->storage instanceof ResourceStorage) {
            return $this->storage;
        }
        $storageUid = $this->findStorageUid();
        if ($storageUid === null) {
            $storageUid = $this->createStorageRecord();
            // Fresh record — invalidate the per-instance cache used by
            // isScratchStorageUid() so the event listener recognises it.
            $this->cachedStorageUid = $storageUid;
        }
        $storage = $this->storageRepository->findByUid($storageUid);
        if (!$storage instanceof ResourceStorage) {
            throw new \RuntimeException('Agent scratch storage #' . $storageUid . ' could not be loaded.');
        }
        // Belt-and-suspenders: AgentScratchStorageInitializer applies these
        // overrides globally via AfterResourceStorageInitializationEvent so
        // that Core's /typo3/file_upload endpoint sees the same permissionless
        // storage. Setting them here as well guards against a stale DI cache
        // (right after deployment, before `cache:flush`) where the listener
        // isn't registered yet — the extension's own scratch-storage users
        // (ExtractImages, ReadFile tool outputs) still work.
        $storage->setEvaluatePermissions(false);
        $storage->setUserPermissions(['r' => true, 'w' => true]);
        $this->ensureBasePathExists();
        return $this->storage = $storage;
    }

    private function findStorageUid(): ?int
    {
        $qb = $this->connectionPool->getQueryBuilderForTable('sys_file_storage');
        $qb->getRestrictions()->removeAll();
        $row = $qb
            ->select('uid')
            ->from('sys_file_storage')
            ->where(
                $qb->expr()->eq('name', $qb->createNamedParameter(self::STORAGE_NAME)),
                $qb->expr()->eq('deleted', 0),
            )
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchAssociative();
        return $row ? (int)$row['uid'] : null;
    }

    private function createStorageRecord(): int
    {
        $this->ensureBasePathExists();
        // Let Core create its default fileadmin/ storage first. Core only does
        // that while sys_file_storage is empty, so a fresh installation whose
        // first storage lookup comes from us would otherwise never get one,
        // and the scratch storage would end up as the only (and therefore the
        // upload) storage.
        $this->storageRepository->findAll();

        // Use `pathType=relative` so the storage survives release-based
        // deployments where the project root changes on every deploy — an
        // absolute path would keep pointing at the old release directory and
        // take the storage (and everything touching it) offline. LocalDriver
        // resolves relative paths against Environment::getPublicPath(), so a
        // `../`-prefixed path reaches var/agent-scratch/ outside public/;
        // after canonicalization it is still within the project root, which
        // satisfies LocalDriver's isAllowedAbsolutePath check.
        $basePath = $this->getRelativeBasePath();
        $pathType = 'relative';
        if ($basePath === null) {
            // Public path is not inside the project path (exotic setup) — a
            // relative path cannot be computed; fall back to absolute.
            $basePath = $this->getAbsoluteBasePath();
            $pathType = 'absolute';
        }

        // createLocalStorage() creates a public storage with metadata
        // extraction, and the update below restricts it. Both run in one
        // transaction: other requests find the record by name and never
        // correct its flags, so they must not see it before it is restricted,
        // and a failed update must not leave a public record behind.
        $connection = $this->connectionPool->getConnectionForTable('sys_file_storage');
        $connection->beginTransaction();
        try {
            // createLocalStorage() also flushes the repository's storage cache,
            // which findAll() above has just filled; without that, findByUid()
            // would not see the new record in this request.
            $uid = $this->storageRepository->createLocalStorage(
                self::STORAGE_NAME,
                $basePath,
                $pathType,
                'Non-public storage for agent tool outputs (var/agent-scratch/).',
            );
            // is_browsable stays 1: ResourceStorage::checkFolderActionPermission()
            // treats it as a storage capability and blocks *all* folder reads
            // (hasFolderInFolder, getFolderInFolder, addFile) when it's 0,
            // regardless of setEvaluatePermissions(). is_public=0 only stops FAL
            // from generating public URLs; it does not block direct HTTP requests.
            // Web access is denied by the folder's location (Composer) or its
            // .htaccess (see class comment).
            $connection->update(
                'sys_file_storage',
                ['is_public' => 0, 'auto_extract_metadata' => 0],
                ['uid' => $uid],
            );
            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }
        return $uid;
    }

    private function getAbsoluteBasePath(): string
    {
        return Environment::getProjectPath() . '/' . rtrim(self::BASE_PATH, '/') . '/';
    }

    /**
     * Base path relative to Environment::getPublicPath(), e.g.
     * "../var/agent-scratch/" in composer mode. Null when public path and
     * project path share no usable common prefix.
     */
    private function getRelativeBasePath(): ?string
    {
        return PathUtility::getRelativePath(Environment::getPublicPath() . '/', $this->getAbsoluteBasePath());
    }

    private function ensureBasePathExists(): void
    {
        $absolute = $this->getAbsoluteBasePath();
        if (!is_dir($absolute)) {
            GeneralUtility::mkdir_deep($absolute);
        }
        // Checked on every use, so installations whose folder predates the
        // file get it as well (the upgrade wizard agent_protectScratchStorage
        // writes it right at the update).
        $this->ensureWebAccessDenied();
    }

    /**
     * Whether the base folder holds the deny file with the expected content.
     */
    public function isWebAccessDenied(): bool
    {
        $file = $this->getAbsoluteBasePath() . '.htaccess';
        return is_file($file) && file_get_contents($file) === self::DENY_ALL_HTACCESS;
    }

    /**
     * Write the deny file into the base folder (created if missing), and
     * replace it when its content differs, e.g. after a partial write.
     *
     * The new content goes to a temporary file first and is only renamed
     * over .htaccess once it is verified, so a failed write never leaves
     * the folder with a broken rule.
     *
     * Where the folder lies inside the web root (classic installations), the
     * file is mandatory: the storage must not be used without it. Outside
     * the web root (Composer) it is a second line of defence only, and a
     * failure to write it is ignored.
     *
     * @throws \RuntimeException when the folder is web-reachable and the file
     *         cannot be written
     */
    public function ensureWebAccessDenied(): void
    {
        if ($this->isWebAccessDenied()) {
            return;
        }
        if (!$this->writeDenyFile() && $this->isInsideWebRoot()) {
            throw new \RuntimeException('Could not write the deny rule to ' . $this->getAbsoluteBasePath() . '.htaccess.');
        }
    }

    private function writeDenyFile(): bool
    {
        $absolute = $this->getAbsoluteBasePath();
        if (!is_dir($absolute)) {
            GeneralUtility::mkdir_deep($absolute);
        }
        $temporary = $absolute . '.htaccess.' . bin2hex(random_bytes(4)) . '.tmp';
        $written = @file_put_contents($temporary, self::DENY_ALL_HTACCESS) === strlen(self::DENY_ALL_HTACCESS)
            && @file_get_contents($temporary) === self::DENY_ALL_HTACCESS
            && @rename($temporary, $absolute . '.htaccess');
        if (!$written) {
            @unlink($temporary);
            return false;
        }
        GeneralUtility::fixPermissions($absolute . '.htaccess');
        return $this->isWebAccessDenied();
    }

    /**
     * True when the base folder sits below the public path, i.e. the web
     * server could serve it (classic installations).
     */
    private function isInsideWebRoot(): bool
    {
        $public = rtrim(Environment::getPublicPath(), '/') . '/';
        return str_starts_with($this->getAbsoluteBasePath(), $public);
    }

    private function ensureTaskFolder(ResourceStorage $storage, int $taskUid): Folder
    {
        return $this->ensureFolder($storage, 'task_' . $taskUid);
    }

    private function ensureUserFolder(ResourceStorage $storage, int $beUserUid): Folder
    {
        return $this->ensureFolder($storage, 'user_' . $beUserUid);
    }

    private function ensureFolder(ResourceStorage $storage, string $name): Folder
    {
        // respectFileMounts=false — the agent-scratch storage is intentionally
        // outside any file mount, and the synthesized BE user has none set anyway.
        $rootFolder = $storage->getRootLevelFolder(false);
        if ($storage->hasFolderInFolder($name, $rootFolder)) {
            return $storage->getFolderInFolder($name, $rootFolder);
        }
        return $storage->createFolder($name, $rootFolder);
    }

    private function extensionFor(string $mimeType): string
    {
        $mime = strtolower(trim($mimeType));
        return match ($mime) {
            'image/png' => 'png',
            'image/jpeg', 'image/jpg' => 'jpg',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            'image/svg+xml' => 'svg',
            'application/pdf' => 'pdf',
            'text/plain' => 'txt',
            'text/csv' => 'csv',
            'text/html' => 'html',
            'application/json' => 'json',
            default => 'bin',
        };
    }
}
