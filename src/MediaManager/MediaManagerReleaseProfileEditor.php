<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;
use App\MediaManager\Models\MediaManagerReleaseProfile;

/**
 * Reads the release profiles of a media manager and adds one that holds for the titles of one tag.
 *
 * {@see MediaManagerReleaseProfileEditors} holds one service per type. The path is a title folder
 * or a file inside one, and it only says which media manager is meant.
 */
interface MediaManagerReleaseProfileEditor extends ConnectionPort
{
    /** @return Result<list<MediaManagerReleaseProfile>> Every release profile, the ones that are off included. */
    public function releaseProfiles(string $path): Result;

    /**
     * Adds a release profile that requires `$term` of every title that carries `$tag`, and answers
     * it as the media manager kept it.
     *
     * A profile without a tag holds for every title, so the tag is read from the media manager
     * by its ID right before, and the profile is read back right after. One that was kept without
     * the tag is deleted at once, and the failure carries a {@see Models\ReleaseProfileFailure}.
     *
     * @return Result<MediaManagerReleaseProfile>
     */
    public function addReleaseProfile(string $path, string $name, string $term, string $tag): Result;
}
