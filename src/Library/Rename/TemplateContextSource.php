<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Core\Models\Result;

/**
 * Loads a TemplateContext for each media_file_id.
 *
 * {@see TemplateContextLoader} is the SQL implementation.
 */
interface TemplateContextSource
{
    /**
     * @param list<int> $mediaFileIds
     * @param list<string>|null $fieldKeys the catalog fields to read beside the core ones, such
     *     as those {@see FilenameTemplate::fieldKeys()} names, or null for every one
     * @return Result<array<int, TemplateContext>>
     */
    public function load(array $mediaFileIds, ?array $fieldKeys = null): Result;
}
