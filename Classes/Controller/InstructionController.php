<?php

declare(strict_types=1);

namespace Hn\Agent\Controller;

use Hn\Agent\Domain\AgentInstructionRepository;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Core\Page\PageRenderer;

/**
 * Backend module "AI Agent › Instructions" (agent_instructions).
 *
 * Lists all tx_agent_instruction records (hidden and time-restricted ones
 * included, marked as inactive). Instructions are global, so the module has
 * no page tree. Users with modify rights on the table get new/edit/hide/
 * delete and bulk-delete actions; the record icon opens the core context
 * menu for everyone.
 */
#[AsController]
class InstructionController
{
    private const ROUTE = 'agent_instructions';

    public function __construct(
        private readonly ModuleTemplateFactory      $moduleTemplateFactory,
        private readonly UriBuilder                 $uriBuilder,
        private readonly PageRenderer               $pageRenderer,
        private readonly AgentInstructionRepository $instructionRepository,
    ) {}

    public function indexAction(ServerRequestInterface $request): ResponseInterface
    {
        $view = $this->moduleTemplateFactory->create($request);
        $view->setTitle($GLOBALS['LANG']->sL('LLL:EXT:agent/Resources/Private/Language/locallang.xlf:instructions.heading'));

        $returnUrl = (string)$this->uriBuilder->buildUriFromRoute(self::ROUTE);
        $instructions = $this->instructionRepository->findAllForBackendList();
        $backendUser = $GLOBALS['BE_USER'];
        $canEditInstructions = (bool)$backendUser->check('tables_modify', 'tx_agent_instruction');
        $canToggleVisibility = $canEditInstructions
            && (bool)$backendUser->check('non_exclude_fields', 'tx_agent_instruction:hidden');

        $newInstructionUri = '';
        if ($canEditInstructions) {
            foreach ($instructions as &$instruction) {
                $instruction['editUri'] = (string)$this->uriBuilder->buildUriFromRoute('record_edit', [
                    'edit' => ['tx_agent_instruction' => [$instruction['uid'] => 'edit']],
                    'returnUrl' => $returnUrl,
                ]);
                $instruction['deleteUri'] = (string)$this->uriBuilder->buildUriFromRoute('tce_db', [
                    'cmd' => ['tx_agent_instruction' => [(int)$instruction['uid'] => ['delete' => 1]]],
                    'redirect' => $returnUrl,
                ]);
                if ($canToggleVisibility) {
                    $instruction['toggleVisibilityUri'] = (string)$this->uriBuilder->buildUriFromRoute('tce_db', [
                        'data' => ['tx_agent_instruction' => [(int)$instruction['uid'] => ['hidden' => $instruction['hidden'] ? 0 : 1]]],
                        'redirect' => $returnUrl,
                    ]);
                }
            }
            unset($instruction);
            // Place new records next to existing ones; the table allows the
            // root level (pid 0) as fallback when there are none yet.
            $newPid = (int)($instructions[0]['pid'] ?? 0);
            $newInstructionUri = (string)$this->uriBuilder->buildUriFromRoute('record_edit', [
                'edit' => ['tx_agent_instruction' => [$newPid => 'new']],
                'returnUrl' => $returnUrl,
            ]);
        }

        $this->pageRenderer->loadJavaScriptModule('@hn/agent/delete-confirm.js');
        $this->pageRenderer->loadJavaScriptModule('@hn/agent/record-list.js');

        $collapsedTables = (array)($GLOBALS['BE_USER']->uc['moduleData']['web_list']['collapsedTables'] ?? []);

        return $view->assignMultiple([
            'instructions' => $instructions,
            'canEditInstructions' => $canEditInstructions,
            'newInstructionUri' => $newInstructionUri,
            'returnUrl' => $returnUrl,
            'bulkDeleteConfig' => $this->buildBulkDeleteConfig('tx_agent_instruction', $returnUrl),
            'collapsed' => (bool)($collapsedTables['agent-instructions'] ?? false),
        ])->renderResponse('Instruction/Index');
    }

    /**
     * JSON config for the "hn-delete" multi-record-selection action, read by
     * @hn/agent/record-list.js.
     */
    private function buildBulkDeleteConfig(string $table, string $returnUrl): string
    {
        $languageService = $GLOBALS['LANG'];
        $prefix = 'LLL:EXT:agent/Resources/Private/Language/locallang.xlf:';
        return (string)json_encode([
            'idField' => 'uid',
            'tableName' => $table,
            'returnUrl' => $returnUrl,
            'title' => $languageService->sL($prefix . 'list.bulkDelete.title'),
            'content' => $languageService->sL($prefix . 'list.bulkDelete.confirm'),
            'error' => $languageService->sL($prefix . 'list.bulkDelete.error'),
            'ok' => $languageService->sL('LLL:EXT:core/Resources/Private/Language/locallang_core.xlf:cm.delete'),
            'cancel' => $languageService->sL('LLL:EXT:core/Resources/Private/Language/locallang_common.xlf:cancel'),
        ]);
    }
}
