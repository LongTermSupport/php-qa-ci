<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\OneShotDownload;

final class Fixture
{
    /** @return resource */
    public function context()
    {
        return stream_context_create(['http' => ['timeout' => 1]]);
    }

    public function other(): string
    {
        return trim(' a ');
    }
}
