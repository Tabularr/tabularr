<?php

declare(strict_types=1);

namespace JsonDecodeShadow;

function json_decode(string $value): string
{
    return $value;
}

$value = json_decode('{}');
$object = new class {
    public function json_decode(): void {}
};
$object->json_decode();
