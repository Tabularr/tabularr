<?php

declare(strict_types=1);

namespace JsonDecodeFixture;

use function json_decode as nativeDecode;

function decode(string $value): void
{
    json_decode($value);
    \json_decode($value, true);
    nativeDecode($value);
    JSON_DECODE($value);
}

$value = json_decode('{}', true);
