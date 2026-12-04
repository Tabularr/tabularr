<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

use App\Library\Release\ReleaseFacts;

/**
 * One selected file verified against the record its media manager holds for it.
 *
 * {@see \App\MediaManager\MediaManagerReleaseEditor::inspect()} returns it, and the editor's
 * other methods take it back. Only the adapter that verified it reads what else it carries.
 */
interface MediaManagerReleaseTarget
{
    /** The connection type whose media manager holds the file. */
    public function type(): string;

    /** The connection's name, empty when it was saved without one. */
    public function connectionName(): string;

    /** The release facts the media manager's record states. */
    public function facts(): ReleaseFacts;

    /** @return list<string> the release fields the media manager holds for the file */
    public function fields(): array;

    /** @return array<string, MediaManagerQualityChoice> the qualities the connection offers, by key */
    public function choices(): array;

    /** The key of {@see choices()} that a quality name stands for. */
    public function qualityKey(string $qualityName): string;
}
