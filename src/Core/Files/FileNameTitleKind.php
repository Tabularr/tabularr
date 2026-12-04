<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * What the title span {@see FileNameTitle} found in a file name is the title of, so a report
 * can name it: the episode title after an `S01E01` marker, a movie's title before its year,
 * the show's title before an episode's marker, or the stem of a name with no structure.
 */
enum FileNameTitleKind: string
{
    case Episode = 'episode';
    case Movie = 'movie';
    case Show = 'show';
    case Other = 'other';

    /** The title as a sentence names it after a verb, such as "the episode title". */
    public function phrase(): string
    {
        return match ($this) {
            self::Episode => 'the episode title',
            self::Movie   => 'the movie\'s title',
            self::Show    => 'the show\'s title',
            self::Other   => 'the title',
        };
    }

    /** The whole title as a sentence names it after a verb, such as "the whole episode title". */
    public function wholePhrase(): string
    {
        return match ($this) {
            self::Episode => 'the whole episode title',
            self::Movie   => 'the movie\'s whole title',
            self::Show    => 'the show\'s whole title',
            self::Other   => 'the whole title',
        };
    }
}
