<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Core\Models\Result;

/**
 * Loads column-catalog values for filename templates.
 */
interface TemplateFieldValueSource
{
    /**
     * @param list<int> $mediaFileIds
     * @param list<string>|null $fieldKeys the fields to read, such as those a template names, or
     *     null for every field a template may name
     * @return Result<array<int, array<string, bool|float|int|string|null>>>
     */
    public function load(array $mediaFileIds, ?array $fieldKeys = null): Result;
}
