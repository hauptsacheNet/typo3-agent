<?php

declare(strict_types=1);

namespace Hn\Agent\Updates;

use Hn\Agent\Service\AgentScratchStorage;
use TYPO3\CMS\Install\Attribute\UpgradeWizard;
use TYPO3\CMS\Install\Updates\UpgradeWizardInterface;

/**
 * Writes the deny-all .htaccess into var/agent-scratch/ right at the update.
 *
 * In classic installations that folder lies inside the web root. The
 * storage writes the file itself on its next use, but until then the files
 * that earlier versions stored there would stay reachable over HTTP.
 */
#[UpgradeWizard('agent_protectScratchStorage')]
final class ProtectScratchStorageUpdateWizard implements UpgradeWizardInterface
{
    public function __construct(
        private readonly AgentScratchStorage $scratchStorage,
    ) {}

    public function getTitle(): string
    {
        return 'Deny web access to the agent scratch storage (var/agent-scratch/)';
    }

    public function getDescription(): string
    {
        return 'Writes a .htaccess that denies all access into var/agent-scratch/, where chat uploads and tool '
            . 'output are stored. In classic installations this folder lies inside the web root. Web servers '
            . 'that ignore .htaccess files (nginx, Apache with AllowOverride None) need an equivalent rule in '
            . 'their configuration.';
    }

    public function getPrerequisites(): array
    {
        return [];
    }

    public function updateNecessary(): bool
    {
        return !$this->scratchStorage->isWebAccessDenied();
    }

    public function executeUpdate(): bool
    {
        $this->scratchStorage->ensureWebAccessDenied();
        return true;
    }
}
