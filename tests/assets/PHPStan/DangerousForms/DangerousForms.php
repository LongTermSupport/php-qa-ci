<?php

declare(strict_types=1);

// Analysed by ForbidDangerousFunctionsRuleAnalysisTest, never loaded or run.

namespace LTS\PHPQA\Tests\Assets\PHPStan\DangerousForms;

use function Safe\exec;

function dangerousForms(string $input): void
{
    eval($input);
    $listing = `ls`;
    exec($input);
}
