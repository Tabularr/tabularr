<?php

declare(strict_types=1);

namespace App\Updates;

/**
 * A parsed `updates.json`, holding every channel the publisher advertises.
 *
 * The document format is versioned by `schema`, and this class only holds a document whose
 * schema {@see UpdateManifestParser} understood. That field is the escape hatch for the one
 * thing that cannot be fixed after the fact: an install in the field runs whatever parser
 * shipped with it, so a future format change publishes `schema: 2` and an older install
 * reports that the feed is newer than it understands rather than guessing.
 */
final readonly class UpdateManifest
{
    /**
     * @param int                    $schema   the document version this was parsed as
     * @param array<string, Release> $releases keyed by channel name
     */
    public function __construct(
        public int $schema,
        public array $releases,
    ) {}

    /**
     * The release on one channel, or null when the feed does not publish that channel.
     *
     * Null is a real answer rather than an error. A user pinned to `stable` before 1.0
     * exists is asking a reasonable question about a channel that has nothing in it yet.
     */
    public function forChannel(string $channel): ?Release
    {
        return $this->releases[$channel] ?? null;
    }

    /** @return list<string> */
    public function channels(): array
    {
        return array_keys($this->releases);
    }
}
