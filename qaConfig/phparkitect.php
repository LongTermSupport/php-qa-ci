<?php

declare(strict_types=1);

/*
 * php-qa-ci's own architecture check: every rule tier it ships, on its own
 * source. tests/Small/SelfCheckRunsBundledRulesTest.php guards the list.
 */

use Arkitect\CLI\Config;

return static function (Config $config): void {
    // The ancestry rules resolve each class's parents. PHPStan's live inside its
    // PHAR, loaded here as tests/bootstrap.php loads it, and composer-plugin-api
    // ships no classes: load the stubs the self-check's phpstan.neon scans.
    require_once 'phar://' . __DIR__ . '/../vendor-phar/phpstan.phar/vendor/autoload.php';
    if (!interface_exists('Composer\\Plugin\\PluginInterface')) {
        require __DIR__ . '/../tests/assets/ComposerPlugin/composer-stubs.php';
    }

    $read = static function (string $variable): string {
        $value = getenv($variable);
        if (false === $value || !is_file($value)) {
            throw new RuntimeException($variable . ' is not set to a file: run this through bin/qa -t arch.');
        }

        return $value;
    };

    $config->add(
        (require $read('PHPQACI_ARKITECT_CLASS_SET'))(__DIR__ . '/../src'),
        ...require $read('PHPQACI_ARKITECT_RULES_DEFAULT'),
        ...require $read('PHPQACI_ARKITECT_RULES_OPTIONAL'),
        ...require $read('PHPQACI_ARKITECT_RULES_OPTIONAL_SYMFONY'),
    );
};
