<?php

declare(strict_types=1);

/*
 * This file is part of the "typo3_routing" TYPO3 CMS extension.
 *
 * (c) 2026-2027 Konrad Michalik <hej@konradmichalik.dev>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Composer\Autoload;
use ShipMonk\ComposerDependencyAnalyser;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

$rootPath = dirname(__DIR__, 2);

/** @var Autoload\ClassLoader $loader */
$loader = require $rootPath.'/vendor/autoload.php';
$loader->register();

$configuration = new ComposerDependencyAnalyser\Config\Configuration();
$configuration
    ->addPathsToScan([
        $rootPath.'/Classes',
        $rootPath.'/Configuration',
    ], false)
    ->addPathsToScan([
        $rootPath.'/Tests/Unit',
        $rootPath.'/Tests/Functional',
    ], true)
    ->addPathsToExclude([
        $rootPath.'/Tests/CGL',
        $rootPath.'/Tests/Functional/Fixtures',
    ])
    // Runtime-only requirement: the middleware is ordered after typo3/cms-frontend/site without referencing a symbol.
    ->ignoreErrorsOnPackage('typo3/cms-frontend', [ErrorType::UNUSED_DEPENDENCY])
    // #[Override] is native from PHP 8.3, so the polyfill only counts as used on PHP 8.2. The ignore applies
    // on 8.3 and never on 8.2, hence unmatched ignores must not be reported.
    ->ignoreErrorsOnPackage('symfony/polyfill-php83', [ErrorType::UNUSED_DEPENDENCY])
    ->disableReportingUnmatchedIgnores()
;

// A freshly generated extension has no classes yet, so nothing in production code uses the core.
$hasClasses = is_dir($rootPath.'/Classes') && [] !== array_filter(
    iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($rootPath.'/Classes', FilesystemIterator::SKIP_DOTS))),
    static fn (SplFileInfo $file): bool => 'php' === $file->getExtension(),
);
if (!$hasClasses) {
    $configuration
        ->ignoreErrorsOnPackage('typo3/cms-core', [ErrorType::UNUSED_DEPENDENCY, ErrorType::PROD_DEPENDENCY_ONLY_IN_DEV])
        ->disableReportingUnmatchedIgnores()
    ;
}

return $configuration;
