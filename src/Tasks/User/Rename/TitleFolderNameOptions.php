<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Core\Files\TitleCutRules;
use App\Core\Files\TitleFolderCut;
use App\Core\Utils\Cast;
use App\Core\Utils\StringUtils;
use App\Library\Rename\FilenameTemplateEngine;
use App\MediaManager\TitleFolders\MediaTitleFolderChoice;
use App\Tasks\Execution\TaskRunOptions;

/**
 * The options of Rename Title Folders to Match Media Manager and Rename Title Folders from
 * Template that change the name a folder gets, and the name they make of it.
 *
 * Replace Special Characters cleans the name as {@see SpecialCharacterOptions} cleans a file name,
 * and Shorten Long Titles then cuts the title in it through {@see TitleFolderCut}. The cleaning
 * works on the title and on what stands around it apart from each other, so a replaced bracket
 * never moves the place where the cut ends, and it leaves every ID tag as it is, because a media
 * server matches the title by the tag. With neither option on, the name is the one the media
 * manager or the folder format gives.
 *
 * A name an option changed is kept on purpose with the reason {@see reasonFor()} gives, so a later
 * run that has the option off does not give the old name back.
 */
final readonly class TitleFolderNameOptions
{
    public const string REPLACE_CHARACTERS = 'replace_special_characters';

    public const string SHORTEN_TITLES = 'shorten_long_titles';

    public const string MOST_CHARACTERS = 'most_title_characters';

    public const bool DEFAULT_REPLACE_CHARACTERS = false;

    public const bool DEFAULT_SHORTEN_TITLES = false;

    public const int DEFAULT_MOST_CHARACTERS = 50;

    /** The fewest characters a person can cut a title to, which leaves room for a word and the three dots. */
    public const int MOST_CHARACTERS_MIN = 10;

    /** @var array<string, bool|int|string|list<string>> */
    public const array DEFAULTS = [
        self::REPLACE_CHARACTERS             => self::DEFAULT_REPLACE_CHARACTERS,
        SpecialCharacterOptions::REPLACEMENT => StringUtils::DEFAULT_REPLACEMENT_CHARACTER,
        SpecialCharacterOptions::ACCENTS     => SpecialCharacterOptions::DEFAULT_ACCENTS,
        SpecialCharacterOptions::EXTRA       => SpecialCharacterOptions::DEFAULT_EXTRA,
        self::SHORTEN_TITLES                 => self::DEFAULT_SHORTEN_TITLES,
        self::MOST_CHARACTERS                => self::DEFAULT_MOST_CHARACTERS,
    ];

    /** @var list<array<string, mixed>> */
    public const array FIELDS = [
        [
            'key'         => self::REPLACE_CHARACTERS,
            'type'        => 'checkbox',
            'label'       => 'Replace Special Characters',
            'description' => 'Symbols in the new folder name are replaced and invisible characters are removed, as Replace Special Characters in Filenames does in a file name. An ID tag, such as {tvdb-442839}, never changes. The folder keeps this name in later runs that have the option off.',
        ],
        [
            'key'         => SpecialCharacterOptions::REPLACEMENT,
            'type'        => 'text',
            'label'       => SpecialCharacterOptions::REPLACEMENT_LABEL,
            'description' => 'Each symbol such as ★ or ♪ becomes this. Blank deletes symbols, and a value no folder name can hold becomes an underscore.',
            'depends_on'  => self::REPLACE_CHARACTERS,
        ],
        [
            'key'         => SpecialCharacterOptions::ACCENTS,
            'type'        => 'checkbox',
            'label'       => SpecialCharacterOptions::ACCENTS_LABEL,
            'description' => SpecialCharacterOptions::ACCENTS_DESCRIPTION,
            'depends_on'  => self::REPLACE_CHARACTERS,
        ],
        [
            'key'         => SpecialCharacterOptions::EXTRA,
            'type'        => 'tag-input',
            'label'       => SpecialCharacterOptions::EXTRA_LABEL,
            'description' => 'These characters are replaced too, on top of the built-in set. A path separator is ignored.',
            'depends_on'  => self::REPLACE_CHARACTERS,
        ],
        [
            'key'         => self::SHORTEN_TITLES,
            'type'        => 'checkbox',
            'label'       => 'Shorten Long Titles',
            'description' => 'A long title in the new folder name is cut after a whole word and ends with three dots. The year and the tags in brackets or braces, such as {tvdb-442839}, are never cut. When a folder name holds no ID, a media server could match the shorter name to another series or movie. The folder keeps this name in later runs that have the option off.',
        ],
        [
            'key'         => self::MOST_CHARACTERS,
            'type'        => 'number',
            'label'       => 'Most Characters in the Title',
            'description' => 'A title with more characters than this is cut to at most this many, its three dots included. The year and the tags in brackets or braces do not count.',
            'min'         => self::MOST_CHARACTERS_MIN,
            'max'         => TitleCutRules::FEWEST_CHARACTERS_MAX,
            'unit'        => 'characters',
            'depends_on'  => self::SHORTEN_TITLES,
        ],
    ];

    /** A tag that holds an ID, in brackets, braces, or parentheses, in any spelling a media server or a media manager reads. */
    private const string ID_TAG = '/([\[{](?:tvdb|tmdb|imdb|tvmaze|anidb|anilist|mal)(?:id)?[-=][^\[\]{}]*[\]}]|' . TitleFolderCut::ID_TAG_IN_PARENTHESES . ')/i';

    public function __construct(
        private TaskRunOptions $taskRunOptions,
        private SpecialCharacterOptions $characters,
    ) {}

    /** Whether the run has either option on. */
    public function any(): bool
    {
        return $this->replacesCharacters() || $this->shortensTitles();
    }

    /**
     * Each way a folder's name can write the media manager's title: as it is, and with its colon
     * written in each of the ways Sonarr and Radarr offer under Colon Replacement, which are to
     * delete it, to write a dash, a space and a dash, or a space, a dash, and a space, and the
     * smart way, which writes ` - ` for a colon before a space and `-` for any other, each with the
     * other characters a file name cannot hold replaced as {@see FilenameTemplateEngine::cleanFileName()} replaces them.
     *
     * @return list<string>
     */
    private static function writtenTitles(string $title): array
    {
        $written = [$title, FilenameTemplateEngine::cleanFileName($title)];
        foreach (['', '-', ' -', ' - '] as $colon) {
            $written[] = FilenameTemplateEngine::cleanFileName(str_replace([': ', ':'], [$colon === '' ? ' ' : $colon . ' ', $colon], $title));
        }

        return array_values(array_unique(array_map(static fn(string $text): string => (string) preg_replace('/ {2,}/', ' ', $text), $written)));
    }

    /**
     * The folder name the run gives in place of `$given`, the one the media manager or the folder
     * format gives. `$managerTitle` is the title the media manager holds, which says where a title
     * that holds braces ends, and is empty for a title no media manager holds.
     */
    public function nameFor(string $given, string $managerTitle = ''): string
    {
        return $this->shortened($this->cleaned($given, $managerTitle))['name'];
    }

    /**
     * The {@see MediaTitleFolderChoice} reason of the name {@see nameFor()} gives in place of
     * `$given`, which names each option that changed it, or '' when none did.
     */
    public function reasonFor(string $given, string $managerTitle = ''): string
    {
        $cleaned = $this->cleaned($given, $managerTitle);
        $characters = $cleaned['name'] !== $given;
        $length = $this->shortened($cleaned)['name'] !== $cleaned['name'];

        return match (true) {
            $characters && $length => MediaTitleFolderChoice::REASON_CHARACTERS_AND_LENGTH,
            $characters            => MediaTitleFolderChoice::REASON_CHARACTERS,
            $length                => MediaTitleFolderChoice::REASON_TITLE_LENGTH,
            default                => '',
        };
    }

    /**
     * Whether the run works out the name of a folder again whose name an option gave, which it
     * does when every option that gave the name is on, because a run with one of them off would
     * take back what that option did.
     */
    public function workOutAgain(MediaTitleFolderChoice $kept): bool
    {
        return match ($kept->reason) {
            MediaTitleFolderChoice::REASON_CHARACTERS            => $this->replacesCharacters(),
            MediaTitleFolderChoice::REASON_TITLE_LENGTH          => $this->shortensTitles(),
            MediaTitleFolderChoice::REASON_CHARACTERS_AND_LENGTH => $this->replacesCharacters() && $this->shortensTitles(),
            default                                              => false,
        };
    }

    /**
     * The name with its special characters replaced, in its parts, or `$given` in its parts when
     * the option is off. A title the cleaning would leave with nothing but dots and spaces, such as
     * one that is a single symbol replaced with a blank or a dot, stays as it is, because a folder
     * needs a name.
     *
     * @return array{name: string, before: string, title: string, after: string}
     */
    private function cleaned(string $given, string $managerTitle): array
    {
        $written = $managerTitle === '' ? [] : self::writtenTitles($managerTitle);
        [$before, $title, $after] = TitleFolderCut::parts($given, $written);
        if (!$this->replacesCharacters()) {
            return ['name' => $given, 'before' => $before, 'title' => $title, 'after' => $after];
        }
        $clean = $this->characters->cleaner();
        $cleanTitle = trim(self::outsideIdTags($title, $clean));
        // A title of dots alone would name the folder it stands in, or the one above that.
        $cleanTitle = trim($cleanTitle, ' .') === '' ? $title : $cleanTitle;
        $cleanBefore = ltrim(self::outsideIdTags($before, $clean));
        $cleanAfter = rtrim(self::outsideIdTags($after, $clean));
        $name = $cleanBefore . $cleanTitle . $cleanAfter;
        if ($name !== $given) {
            // Windows keeps no folder name that ends in a dot or a space.
            $cleanAfter = rtrim($cleanAfter, ' .');
            $cleanTitle = $cleanAfter === '' ? rtrim($cleanTitle, ' .') : $cleanTitle;
            $cleanBefore = $cleanAfter === '' && $cleanTitle === '' ? rtrim($cleanBefore, ' .') : $cleanBefore;
            $name = $cleanBefore . $cleanTitle . $cleanAfter;
        }
        if ($name === '') {
            return ['name' => $given, 'before' => $before, 'title' => $title, 'after' => $after];
        }

        return ['name' => $name, 'before' => $cleanBefore, 'title' => $cleanTitle, 'after' => $cleanAfter];
    }

    /**
     * @param array{name: string, before: string, title: string, after: string} $cleaned
     * @return array{name: string}
     */
    private function shortened(array $cleaned): array
    {
        if (!$this->shortensTitles()) {
            return ['name' => $cleaned['name']];
        }
        $title = TitleFolderCut::toMostCharacters($cleaned['title'], $this->mostCharacters(), trim($cleaned['after']) === '');

        return ['name' => $cleaned['before'] . $title . $cleaned['after']];
    }

    /**
     * The text with each piece outside its ID tags cleaned.
     *
     * @param \Closure(string, ?string=): string $clean
     */
    private static function outsideIdTags(string $text, \Closure $clean): string
    {
        $pieces = preg_split(self::ID_TAG, $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($pieces === false) {
            return $text;
        }
        // The tags are the pieces at the odd places, between the texts around them.
        foreach ($pieces as $place => $piece) {
            $pieces[$place] = $place % 2 === 0 && $piece !== '' ? $clean($piece) : $piece;
        }

        return implode('', $pieces);
    }

    private function replacesCharacters(): bool
    {
        return Cast::toBool($this->taskRunOptions->get(self::REPLACE_CHARACTERS, self::DEFAULT_REPLACE_CHARACTERS), self::DEFAULT_REPLACE_CHARACTERS);
    }

    private function shortensTitles(): bool
    {
        return Cast::toBool($this->taskRunOptions->get(self::SHORTEN_TITLES, self::DEFAULT_SHORTEN_TITLES), self::DEFAULT_SHORTEN_TITLES);
    }

    private function mostCharacters(): int
    {
        $most = Cast::toInt($this->taskRunOptions->get(self::MOST_CHARACTERS, self::DEFAULT_MOST_CHARACTERS), self::DEFAULT_MOST_CHARACTERS);

        return max(self::MOST_CHARACTERS_MIN, min(TitleCutRules::FEWEST_CHARACTERS_MAX, $most));
    }
}
