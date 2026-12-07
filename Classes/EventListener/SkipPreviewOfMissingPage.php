<?php

declare(strict_types=1);

namespace Hn\Agent\EventListener;

use TYPO3\CMS\Backend\Routing\Event\BeforePagePreviewUriGeneratedEvent;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Routing\UnableToLinkToPageException;

/**
 * Keeps workspace record lists working when a versioned record sits on a page
 * that no longer exists (deleted or removed after the change was made).
 *
 * For such a page the workspaces listener "typo3-workspaces/link-modifier"
 * throws an \InvalidArgumentException ("uid is supposed to point to an existing
 * page"), which the backend PreviewUriBuilder does not catch. Because preview
 * links are built for every row, one stale record makes the whole
 * getWorkspaceInfos request fail. The agent's workspace drawer lists the
 * entire workspace (id -1), so any stale record breaks it for every task.
 * Throwing UnableToLinkToPageException before
 * that listener runs is the exception PreviewUriBuilder::buildUri() expects
 * for "no link possible": the row is listed without a preview link.
 */
#[AsEventListener('agent/skip-preview-of-missing-page', before: 'typo3-workspaces/link-modifier')]
final class SkipPreviewOfMissingPage
{
    public function __invoke(BeforePagePreviewUriGeneratedEvent $event): void
    {
        // Same scope as the workspaces listener: it does nothing in the live workspace.
        if ((int)$event->getContext()->getPropertyFromAspect('workspace', 'id', 0) === 0) {
            return;
        }

        $pageId = $event->getPageId();
        if ($pageId <= 0) {
            return;
        }

        // Same lookup the workspaces listener uses (deleted pages count as missing).
        if (BackendUtility::getRecord('pages', $pageId, 'uid') !== null) {
            return;
        }

        throw new UnableToLinkToPageException(
            sprintf('No preview link for page %d: the page does not exist (anymore).', $pageId),
            1765100000
        );
    }
}
