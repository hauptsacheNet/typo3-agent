<?php

declare(strict_types=1);

// Load libraries bundled for the TER distribution when no composer autoloader
// has already provided them (e.g. non-composer TYPO3 installations).
// Not __DIR__: TYPO3 concatenates all ext_localconf.php files into one cache
// file, where __DIR__ points to the cache folder instead of this extension.
$bundledAutoload = \TYPO3\CMS\Core\Utility\ExtensionManagementUtility::extPath('agent')
    . 'Resources/Private/PHP/vendor/autoload.php';
if (!class_exists(\PhpOffice\PhpSpreadsheet\Spreadsheet::class) && is_file($bundledAutoload)) {
    require_once $bundledAutoload;
}

$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processCmdmapClass'][]
    = \Hn\Agent\Hook\DataHandlerHook::class;
$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processDatamapClass'][]
    = \Hn\Agent\Hook\DataHandlerHook::class;
