<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;

/**
 * Reads and changes the tags a media manager keeps on the title a path belongs to.
 *
 * {@see MediaManagerTitleTaggers} holds one service per type. The path is a title folder or a
 * file inside one, and the service finds the title from it.
 */
interface MediaManagerTitleTagger extends ConnectionPort
{
    /**
     * The labels of the title's tags, in the media manager's order, none when the media manager
     * holds no such title, or null when it did not answer.
     *
     * @return list<string>|null
     */
    public function tagLabels(string $path): ?array;

    /**
     * Adds the tag to the title, creating it in the media manager when it does not exist.
     *
     * @return Result<bool> True when the media manager accepts a change.
     */
    public function addTag(string $path, string $tag): Result;

    /**
     * Removes the tag from the title.
     *
     * @return Result<bool> True when the media manager accepts a change.
     */
    public function removeTag(string $path, string $tag): Result;
}
