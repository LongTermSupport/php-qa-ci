<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\SensitiveParameter;

/**
 * Forms of a credential parameter. Line numbers are asserted in
 * RequireSensitiveParameterAttributeRuleTest.
 */
final class CredentialForms
{
    public function ignoreWordInsideAnotherWord(
        string $securityPassword,
        string $curlSecret,
    ): void {
    }

    public function nullableUnion(string|null $password): void
    {
    }

    public function apiTokens(
        string $apiToken,
        string $api_token,
    ): void {
    }

    // No `use SensitiveParameter;` here, so this names a class in this namespace.
    public function unimported(#[SensitiveParameter] string $secret): void
    {
    }

    public function ignoredByWholeWords(string $passwordHashes, string $secretURL, string $password_file_path): void
    {
    }

    public function ignoredPlurals(string $secretURLs, string $secretUris, string $secretPaths, string $passwordUrls): void
    {
    }

    public function keys(string $monkey, string $api_key): void
    {
    }
}
