<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;

/*
 * Rector config for Safe-function conversion: applies thecodingmachine/safe's
 * (or shish/safe's) rector-migrate.php rule set, which rewrites false-returning
 * native calls to their throwing \Safe\* equivalents. Runs at half the CPU
 * threads, and preflights that safe is declared as a PRODUCTION dependency,
 * because the converted code depends on it at runtime.
 */
return static function (RectorConfig $rectorConfig): void {
    // Rector's cache lives in the project, never in the system temp directory, which every project
    // and every concurrent run on the host would share. The pipeline exports the directory in
    // rectorCacheDir (var/qa/cache/rector); standalone, the same path under the working directory.
    // Rector chooses the cache storage itself (RectorConfig has no cacheClass()): this is the cache setting.
    $cacheDir = (string) ($_SERVER['rectorCacheDir'] ?? (getcwd() . '/var/qa/cache/rector'));
    // Rector requires the container cache directory to exist; --clear-cache empties only the files directory.
    foreach ([$cacheDir . '/files', $cacheDir . '/container'] as $directory) {
        if (!is_dir($directory) && !mkdir($directory, 0o777, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create the Rector cache directory ' . $directory);
        }
    }
    $rectorConfig->cacheDirectory($cacheDir . '/files');
    $rectorConfig->containerCacheDirectory($cacheDir . '/container');

    // Limit parallel processing to use only half of available CPU threads
    // to avoid overwhelming the system
    // Shared "50% of cores" parallelism default. Prefer the value the QA pipeline computes
    // once and exports (qaHalfCpuThreads, from the pipeline's environment);
    // fall back to reading /proc/cpuinfo here when Rector runs standalone (env var absent).
    $maxProcesses = (int) getenv('qaHalfCpuThreads');
    if ($maxProcesses < 1) {
        $cpuThreads = is_readable('/proc/cpuinfo')
            ? substr_count((string) file_get_contents('/proc/cpuinfo'), 'processor')
            : 4;
        $maxProcesses = max(1, (int) floor($cpuThreads / 2));  // Use half the threads, minimum 1
    }

    // Parameters: timeout (seconds), max processes, job size (files per job)
    $rectorConfig->parallel(
        120,  // Default timeout
        $maxProcesses,  // Use only half of available CPU threads
        16    // Default job size
    );

    // Preflight check: Ensure thecodingmachine/safe is in production dependencies
    // Read composer.json directly — cannot use Helper class here because Rector
    // loads config before --autoload-file is processed
    $composerJsonPath = ($_SERVER['PWD'] ?? getcwd()) . '/composer.json';
    if (!file_exists($composerJsonPath)) {
        throw new \RuntimeException('Cannot find composer.json at ' . $composerJsonPath);
    }
    $composerData = json_decode(file_get_contents($composerJsonPath), true, 512, JSON_THROW_ON_ERROR);
    $require = $composerData['require'] ?? [];
    $requireDev = $composerData['require-dev'] ?? [];
    
    $safePackages = ['thecodingmachine/safe', 'shish/safe'];
    $hasProductionSafe = false;
    $hasDevSafe = false;
    
    foreach ($safePackages as $package) {
        if (isset($require[$package])) {
            $hasProductionSafe = true;
            break;
        }
        if (isset($requireDev[$package])) {
            $hasDevSafe = true;
        }
    }
    
    if (!$hasProductionSafe) {
        $errorMessage = "Safe function conversion requires thecodingmachine/safe to be declared as a production dependency.\n\n";
        
        if ($hasDevSafe) {
            $errorMessage .= "Found thecodingmachine/safe in require-dev, but Safe functions create a runtime dependency.\n";
            $errorMessage .= "Move it to production dependencies with:\n";
            $errorMessage .= "  composer remove --dev thecodingmachine/safe\n";
            $errorMessage .= "  composer require thecodingmachine/safe\n\n";
        } else {
            $errorMessage .= "Install thecodingmachine/safe as a production dependency with:\n";
            $errorMessage .= "  composer require thecodingmachine/safe\n\n";
        }
        
        $errorMessage .= "Why this is required:\n";
        $errorMessage .= "- Safe functions (e.g., Safe\\json_decode) throw exceptions instead of returning false\n";
        $errorMessage .= "- This creates a hard runtime dependency on thecodingmachine/safe\n";
        $errorMessage .= "- The package must be available in production, not just during development\n";
        $errorMessage .= "- Rector Safe conversion will modify your production code to use Safe functions\n";
        
        throw new \RuntimeException($errorMessage);
    }
    $paths = [
        // When php-qa-ci is installed as a dependency: vendor/lts/php-qa-ci/configDefaults/generic/ -> up 4 -> vendor/
        __DIR__ . '/../../../../thecodingmachine/safe/rector-migrate.php',
        __DIR__ . '/../../../../shish/safe/rector-migrate.php',
        // When php-qa-ci IS the root project: configDefaults/generic/ -> up 2 -> vendor/
        __DIR__ . '/../../vendor/thecodingmachine/safe/rector-migrate.php',
        __DIR__ . '/../../vendor/shish/safe/rector-migrate.php',
    ];
    foreach ($paths as $path) {
        if (file_exists($path)) {
            $safeFunction = require $path;
            // Safe's dispatch file has no branch for PHP 8.6 and returns nothing there, though
            // it ships the generated list for it.
            $generated = \dirname($path) . '/generated/' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '/rector-migrate.php';
            if (!is_callable($safeFunction) && file_exists($generated)) {
                $safeFunction = require $generated;
            }
            break;
        }
    }
    if (!isset($safeFunction) || !is_callable($safeFunction)) {
        throw new \RuntimeException('Could not load a rector-migrate.php for PHP ' . PHP_VERSION . '. Ensure thecodingmachine/safe or shish/safe is installed via composer.');
    }
    $safeFunction($rectorConfig);
    if (isset($_SERVER['rectorIgnorePaths'])) {
        $ignorePaths = array_filter(array_map('trim', explode("\n", $_SERVER['rectorIgnorePaths'])));
        $rectorConfig->skip($ignorePaths);
    }
};
