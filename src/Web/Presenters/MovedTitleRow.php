<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Utils\CountFormatter;
use App\Library\Identity\MediaTitleMovePair;

/**
 * One pair on Metadata Matches' Moved view: the title whose files went missing, the
 * folder that holds them now, and what Keep as One Title keeps.
 */
final readonly class MovedTitleRow
{
    public function __construct(
        public MediaTitleMovePair $pair,
        public string $poster,
    ) {}

    /** `Movie`, `Series` or `Album`. */
    public function kindLabel(): string
    {
        return match ($this->pair->kind) {
            MediaKind::Movie  => 'Movie',
            MediaKind::Series => 'Series',
            MediaKind::Music  => 'Album',
            null              => 'Title',
        };
    }

    /**
     * What the kept title holds and what the new folder holds, as short facts.
     *
     * @return list<string>
     */
    public function facts(): array
    {
        $facts = [
            CountFormatter::withNoun($this->pair->missingFiles, 'file missing', 'files missing'),
            CountFormatter::withNoun($this->pair->newFiles, 'file at the new folder', 'files at the new folder'),
        ];
        if ($this->pair->tags !== []) {
            $facts[] = CountFormatter::noun(count($this->pair->tags), 'Tag ', 'Tags ') . implode(', ', $this->pair->tags);
        }
        foreach ($this->pair->managers as $service) {
            $facts[] = ConnectionTypeCatalog::label($service);
        }

        return $facts;
    }

    /** The confirmation Keep as One Title asks, with the consequence in one sentence each. */
    public function keepOneConfirmation(): string
    {
        return sprintf(
            'The title moves to %s with its tags, matches, and file history, and the %s there join it. The second title is removed.',
            $this->pair->newTitlePath,
            CountFormatter::withNoun($this->pair->newFiles, 'file', 'files'),
        );
    }
}
