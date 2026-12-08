<?php

use TYPO3\CMS\Core\Imaging\IconProvider\SvgIconProvider;

return [
    // "AI" logo: main module "AI Agent" and the prompt card header.
    'module-typo3-agent-tasks' => [
        'provider' => SvgIconProvider::class,
        'source' => 'EXT:agent/Resources/Public/Icons/Extension.svg',
    ],
    'module-typo3-agent-task-list' => [
        'provider' => SvgIconProvider::class,
        'source' => 'EXT:agent/Resources/Public/Icons/module-tasks.svg',
    ],
    'module-typo3-agent-instructions' => [
        'provider' => SvgIconProvider::class,
        'source' => 'EXT:agent/Resources/Public/Icons/module-instructions.svg',
    ],
];
