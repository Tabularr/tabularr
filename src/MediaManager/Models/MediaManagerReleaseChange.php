<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

use App\Library\Release\ReleaseFacts;

/**
 * The write a release edit sends to one file's media manager.
 *
 * `fields` is in the media manager's own shape, and an empty list sends nothing. `pushed` names
 * the local fields whose values the write carries. `facts` are the edited facts with the
 * fields the write implies made consistent.
 */
final readonly class MediaManagerReleaseChange
{
    /**
     * @param array<string, mixed> $fields
     * @param list<string> $pushed
     */
    public function __construct(public array $fields, public array $pushed, public ReleaseFacts $facts) {}
}
