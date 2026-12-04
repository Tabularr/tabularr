<?php

declare(strict_types=1);

namespace Tests\Fixture\ProcessEnvironment;

final class TestSetup
{
    public function pin(): void
    {
        putenv('TABULARR_DATA_DIR=/tmp/data');
    }
}
