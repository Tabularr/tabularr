<?php

declare(strict_types=1);

namespace App\Library\Extensions;

/**
 * The extension groups an `@group` value expands through.
 *
 * {@see ExtensionGroupService} answers with the install's own changes merged in.
 */
interface ExtensionGroups
{
    /**
     * @return array<string, list<string>> The extensions of each group, lowercase with no dots.
     */
    public function getMergedGroups(): array;
}
