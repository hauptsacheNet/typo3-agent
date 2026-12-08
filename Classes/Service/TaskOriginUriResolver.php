<?php

declare(strict_types=1);

namespace Hn\Agent\Service;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Routing\Exception\ResourceNotFoundException;
use TYPO3\CMS\Backend\Routing\Router;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Routing\BackendEntryPointResolver;

/**
 * Builds a link back to where a task was started: the page module of its
 * page, the record list, or the edit form of its context record.
 *
 * The task's return_url tells which module that was, but it is not reused
 * as is: it carries a route token of an old session. Instead the module is
 * looked up from its path and a fresh URL is built from the task's page and
 * context record (context_table/context_uid).
 */
class TaskOriginUriResolver
{
    private const RECORD_EDIT_ROUTE = 'record_edit';
    private const PAGE_MODULE_ROUTE = 'web_layout';

    public function __construct(
        private readonly UriBuilder $uriBuilder,
        private readonly Router $router,
        private readonly BackendEntryPointResolver $entryPointResolver,
    ) {}

    /**
     * @param array{pid: int|string, context_table?: string|null, context_uid?: int|string|null, return_url?: string|null} $task
     * @return string|null null when neither the context record nor the page exists anymore
     */
    public function resolve(array $task): ?string
    {
        $pageId = (int)$task['pid'];
        $table = (string)($task['context_table'] ?? '');
        $uid = (int)($task['context_uid'] ?? 0);
        $route = $this->routeOfUrl((string)($task['return_url'] ?? ''));

        // Started in a record's edit form (or, for tasks without a return_url,
        // with a record other than the page as context): back to that form.
        $isRecordContext = $table !== '' && $table !== 'pages' && $uid > 0;
        if ($route === self::RECORD_EDIT_ROUTE || ($route === null && $isRecordContext)) {
            if ($table !== '' && $uid > 0 && BackendUtility::getRecord($table, $uid) !== null) {
                return $this->build(self::RECORD_EDIT_ROUTE, [
                    'edit' => [$table => [$uid => 'edit']],
                    'returnUrl' => $this->build(self::PAGE_MODULE_ROUTE, ['id' => $pageId]),
                ]);
            }
            // The record is gone: fall back to its page.
            $route = null;
        }

        if ($pageId <= 0 || BackendUtility::getRecord('pages', $pageId) === null) {
            return null;
        }
        if ($route === null || $route === self::RECORD_EDIT_ROUTE) {
            $route = self::PAGE_MODULE_ROUTE;
        }
        $parameters = ['id' => $pageId];
        if ($table !== '' && $table !== 'pages' && $uid === 0) {
            // The record list, narrowed down to the table the task was about.
            $parameters['table'] = $table;
        }
        return $this->build($route, $parameters);
    }

    /**
     * Identifier of the backend module (or the record edit route) a URL points
     * to; null for anything else, e.g. an empty URL (tasks started on the
     * website or via CLI) or a route that is no module.
     */
    private function routeOfUrl(string $url): ?string
    {
        // Only the path is read, to tell the module; the URL itself is never output.
        $path = (string)parse_url($url, PHP_URL_PATH);
        $entryPath = $this->entryPointPath();
        if ($path === '' || !str_starts_with($path, $entryPath)) {
            return null;
        }
        try {
            $route = $this->router->match('/' . ltrim(substr($path, strlen($entryPath)), '/'));
        } catch (ResourceNotFoundException) {
            return null;
        }
        $identifier = (string)$route->getOption('_identifier');
        if ($identifier === self::RECORD_EDIT_ROUTE || $route->getOption('module') !== null) {
            return $identifier;
        }
        return null;
    }

    /** The backend's path prefix, e.g. "/typo3/". */
    private function entryPointPath(): string
    {
        $request = $GLOBALS['TYPO3_REQUEST'] ?? null;
        return $request instanceof ServerRequestInterface
            ? $this->entryPointResolver->getPathFromRequest($request)
            : '/typo3/';
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function build(string $route, array $parameters): string
    {
        return (string)$this->uriBuilder->buildUriFromRoute($route, $parameters);
    }
}
