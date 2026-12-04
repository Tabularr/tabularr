<?php

declare(strict_types=1);

namespace App\Library\TitleTags;

use App\Core\Models\Result;

/**
 * Port for durable configuration that refers to a title tag by stable key.
 *
 * Implementations participate in the media write transaction used for merges and deletes,
 * so assignments and saved configuration change as one atomic operation.
 */
interface TitleTagReferenceStore
{
    /** @return Result<int> Number of saved records that reference the tag. */
    public function countTitleTagReferences(string $tagKey): Result;

    /** @return Result<int> Number of saved records rewritten. */
    public function replaceTitleTagReferences(string $sourceTagKey, string $targetTagKey): Result;

    /**
     * The saved filters and styles whose conditions match on the tag key.
     *
     * @return Result<list<array{kind: 'filter'|'style', name: string}>>
     */
    public function presetsMatchingTitleTag(string $tagKey): Result;

    /** @return Result<int> Number of workspaces deleted for the tag. */
    public function deleteTitleTagWorkspaces(string $tagKey): Result;
}
