<?php

declare(strict_types=1);

namespace App\Tasks\Scripts;

/** What the probe found in one accepted script task file: its fingerprint and declaration. */
final readonly class ScriptTaskInspection
{
    public function __construct(
        public string $fileName,
        public string $sha256,
        public ScriptTaskDeclaration $declaration,
    ) {}
}
