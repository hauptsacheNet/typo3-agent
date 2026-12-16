<?php

use Hn\Agent\Controller\ChatController;
use Hn\Agent\Controller\ChatStreamController;
use Hn\Agent\Controller\InstructionController;

/**
 * "AI Agent" is a main module of its own with two submodules, so the agent
 * instructions are not hidden inside the task list and can be granted to
 * backend groups separately via Module Permissions.
 *
 * The task module keeps its historic identifier `web_typo3_agent_tasks`:
 * existing be_groups permissions and all route names stay valid.
 */
return [
    'agent' => [
        'position' => ['after' => 'content'],
        'iconIdentifier' => 'module-typo3-agent-tasks',
        'labels' => [
            'title' => 'LLL:EXT:agent/Resources/Private/Language/locallang.xlf:module.agent.title',
            'description' => 'LLL:EXT:agent/Resources/Private/Language/locallang.xlf:module.agent.description',
        ],
        'appearance' => [
            'dependsOnSubmodules' => true,
        ],
    ],
    'web_typo3_agent_tasks' => [
        'parent' => 'agent',
        'position' => ['before' => '*'],
        'access' => 'user',
        'path' => '/module/agent/tasks',
        'iconIdentifier' => 'module-typo3-agent-task-list',
        'navigationComponent' => '@typo3/backend/tree/page-tree-element',
        'labels' => [
            'title' => 'LLL:EXT:agent/Resources/Private/Language/locallang.xlf:module.title',
            'description' => 'LLL:EXT:agent/Resources/Private/Language/locallang.xlf:module.description',
        ],
        'routes' => [
            '_default' => [
                'target' => ChatController::class . '::indexAction',
            ],
            'show' => [
                'target' => ChatController::class . '::showAction',
            ],
            'new' => [
                'target' => ChatController::class . '::newAction',
                'methods' => ['POST'],
            ],
            'streamMessage' => [
                'target' => ChatStreamController::class . '::streamMessageAction',
                'methods' => ['POST'],
            ],
            'cancelMessage' => [
                'target' => ChatStreamController::class . '::cancelMessageAction',
                'methods' => ['POST'],
            ],
        ],
    ],
    'agent_instructions' => [
        'parent' => 'agent',
        'position' => ['after' => 'web_typo3_agent_tasks'],
        'access' => 'user',
        'path' => '/module/agent/instructions',
        'iconIdentifier' => 'module-typo3-agent-instructions',
        'labels' => [
            'title' => 'LLL:EXT:agent/Resources/Private/Language/locallang.xlf:module.instructions.title',
            'description' => 'LLL:EXT:agent/Resources/Private/Language/locallang.xlf:module.instructions.description',
        ],
        'routes' => [
            '_default' => [
                'target' => InstructionController::class . '::indexAction',
            ],
        ],
    ],
];
