<?php

declare(strict_types=1);

namespace App\MediaManager\TitleFolders;

/**
 * One way a title folder's name differs from the name its media manager suggests.
 *
 * The cases run from the most serious to the least, and {@see rank()} is that order, so a
 * report sorts by the most serious kind a folder shows.
 */
enum TitleFolderDifference: string
{
    case WrongTitleHeld = 'wrong_title_held';
    case IdChanged = 'id_changed';
    case IdMissing = 'id_missing';
    case IdGoneAtSource = 'id_gone';
    case TitleChanged = 'title_changed';
    case YearChanged = 'year_changed';
    case Shortened = 'shortened';
    case CaseOrPunctuation = 'case_or_punctuation';
    case NotManaged = 'not_managed';

    /** The kind's place from the most serious, starting at 1. */
    public function rank(): int
    {
        return array_search($this, self::cases(), true) + 1;
    }

    /** The kind's name as the report shows it, in sentence case. */
    public function label(): string
    {
        return match ($this) {
            self::WrongTitleHeld    => 'Wrong title held',
            self::IdChanged         => 'ID changed',
            self::IdMissing         => 'ID missing',
            self::IdGoneAtSource    => 'ID gone at the source',
            self::TitleChanged      => 'Title changed',
            self::YearChanged       => 'Year changed',
            self::Shortened         => 'Shortened',
            self::CaseOrPunctuation => 'Case or punctuation only',
            self::NotManaged        => 'Not managed',
        };
    }

    /** What the kind means, as a tooltip or a manual line reads it. */
    public function description(): string
    {
        return match ($this) {
            self::WrongTitleHeld    => 'The folder\'s ID names a live title other than the one the media manager holds, so no folder rename fixes it.',
            self::IdChanged         => 'The ID in the folder name differs from the one the media manager holds.',
            self::IdMissing         => 'The folder name has no ID, and the media manager\'s folder format writes one.',
            self::IdGoneAtSource    => 'The provider deleted or replaced the ID the media manager holds.',
            self::TitleChanged      => 'The title in the folder name differs from the media manager\'s title.',
            self::YearChanged       => 'The year in the folder name differs from the media manager\'s year.',
            self::Shortened         => 'The folder name holds a shorter form of the media manager\'s title.',
            self::CaseOrPunctuation => 'Only letter case, punctuation, or spacing differs.',
            self::NotManaged        => 'No Sonarr or Radarr connection holds the title.',
        };
    }

    /** Whether the kind is about the id rather than the name, which a kept name still reports. */
    public function isIdKind(): bool
    {
        return $this === self::WrongTitleHeld || $this === self::IdChanged || $this === self::IdGoneAtSource;
    }
}
