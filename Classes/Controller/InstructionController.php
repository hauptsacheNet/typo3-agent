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
 * Lists the active tx_agent_instruction records. Instructions are global, so
 * the module has no page tree. Users with modify rights on the table get
 * edit/delete/new actions that open FormEngine with a return URL back here.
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
        $instructions = $this->instructionRepository->findActive();
        $canEditInstructions = (bool)$GLOBALS['BE_USER']->check('tables_modify', 'tx_agent_instruction');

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

        $collapsedTables = (array)($GLOBALS['BE_USER']->uc['moduleData']['web_list']['collapsedTables'] ?? []);

        return $view->assignMultiple([
            'instructions' => $instructions,
            'canEditInstructions' => $canEditInstructions,
            'newInstructionUri' => $newInstructionUri,
            'collapsed' => (bool)($collapsedTables['agent-instructions'] ?? false),
        ])->renderResponse('Instruction/Index');
    }
}
