<?php

declare(strict_types=1);

namespace LTS\PHPQA\VersionPins;

/**
 * Pure decision: a phpunit.xml's version pins must agree with the PHPUnit that
 * is actually installed. Two pins are checked, both by MAJOR version:
 *
 *  - the schema URL in xsi:noNamespaceSchemaLocation
 *    (https://schema.phpunit.de/<version>/phpunit.xsd), which IDEs and
 *    validators use to decide which attributes are legal; and
 *  - a SYMFONY_PHPUNIT_VERSION <server>/<env> pin, which symfony/phpunit-bridge
 *    uses to choose the PHPUnit it installs and runs.
 *
 * A stale pin never fails a test run, so nothing else notices when the
 * package's PHPUnit requirement moves on; the config quietly keeps describing
 * a release that is no longer the one running the tests.
 *
 * @internal
 */
final readonly class PhpUnitConfigDetector
{
    private const string COMMENT_PATTERN = '#<!--.*?-->#s';

    private const string SCHEMA_PATTERN = '#xsi:noNamespaceSchemaLocation\s*=\s*["\'][^"\']*?schema\.phpunit\.de/(\d+)(?:\.\d+)*/phpunit\.xsd["\']#';

    private const string SYMFONY_ELEMENT_PATTERN = '#<(?:server|env)\s[^>]*?\bname\s*=\s*(["\'])SYMFONY_PHPUNIT_VERSION\1[^>]*>#';

    private const string VALUE_PATTERN = '#\svalue\s*=\s*["\'](\d+)#';

    /**
     * @param string $phpunitXml       the phpunit.xml contents
     * @param string $installedVersion the installed PHPUnit version, e.g. "13.3.2"
     *
     * @return list<string> one message per pin that disagrees with the installed
     *                      major; empty when every pin present agrees (a config
     *                      with no pins at all has nothing to disagree)
     */
    public function check(string $phpunitXml, string $installedVersion): array
    {
        $installedMajor = $this->major($installedVersion);
        $problems       = [];
        // A commented-out element pins nothing.
        $xml = \Safe\preg_replace(self::COMMENT_PATTERN, '', $phpunitXml);

        if (1 === \Safe\preg_match(self::SCHEMA_PATTERN, $xml, $matches) && isset($matches[1])) {
            $schemaMajor = (int)$matches[1];
            if ($schemaMajor !== $installedMajor) {
                $problems[] = \sprintf(
                    'xsi:noNamespaceSchemaLocation points at the PHPUnit %d schema but PHPUnit %s is installed; '
                    . 'set it to https://schema.phpunit.de/%s/phpunit.xsd',
                    $schemaMajor,
                    $installedVersion,
                    $this->majorMinor($installedVersion),
                );
            }
        }

        $pinMajor = $this->symfonyPinMajor($xml);
        if (null !== $pinMajor) {
            if ($pinMajor !== $installedMajor) {
                $problems[] = \sprintf(
                    'SYMFONY_PHPUNIT_VERSION pins PHPUnit %d but PHPUnit %s is installed; '
                    . 'set the pin to %s or remove it',
                    $pinMajor,
                    $installedVersion,
                    $this->majorMinor($installedVersion),
                );
            }
        }

        return $problems;
    }

    /** The major a SYMFONY_PHPUNIT_VERSION element pins, its attributes in either order. */
    private function symfonyPinMajor(string $xml): ?int
    {
        if (1 !== \Safe\preg_match(self::SYMFONY_ELEMENT_PATTERN, $xml, $element) || !isset($element[0])) {
            return null;
        }

        if (1 !== \Safe\preg_match(self::VALUE_PATTERN, $element[0], $value) || !isset($value[1])) {
            return null;
        }

        return (int)$value[1];
    }

    private function major(string $version): int
    {
        return (int)explode('.', $version)[0];
    }

    private function majorMinor(string $version): string
    {
        $parts = explode('.', $version);

        return $parts[0] . '.' . ($parts[1] ?? '0');
    }
}
