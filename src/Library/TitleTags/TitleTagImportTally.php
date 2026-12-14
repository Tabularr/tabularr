<?php

declare(strict_types=1);

namespace App\Library\TitleTags;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;

/**
 * What one title tag configuration import added and left out, and the message that says so.
 *
 * A row is left out when its connection key names no connection of the same type here. The
 * message names those keys, so the user can see which connection the file expected.
 */
final class TitleTagImportTally
{
    public const string TAGS = 'tags';
    public const string GROUPS = 'groups';
    public const string DEFINITIONS = 'definitions';
    public const string LINKS = 'links';
    public const string FORMER_LINKS = 'former_links';
    public const string SETTINGS = 'settings';
    public const string SKIPS = 'skips';

    /** Each section's count phrase for one row and for many, in message order. */
    private const array PHRASES = [
        self::TAGS => ['%s tag', '%s tags'],
        self::GROUPS => ['%s group', '%s groups'],
        self::DEFINITIONS => ['%s rule or policy', '%s rules and policies'],
        self::LINKS => ['%s link', '%s links'],
        self::FORMER_LINKS => ['the earlier tag of %s connection tag', 'the earlier tags of %s connection tags'],
        self::SETTINGS => ['the sync settings of %s connection', 'the sync settings of %s connections'],
        self::SKIPS => ['%s skipped connection tag', '%s skipped connection tags'],
    ];

    /** How a refusal names one row of a section that belongs to a connection. */
    private const array ROW_NOUNS = [
        self::LINKS => 'a link',
        self::FORMER_LINKS => 'an earlier tag',
        self::SETTINGS => 'sync settings',
        self::SKIPS => 'a skipped connection tag',
    ];

    /** @var array<string, int> */
    private array $added = [];

    /** @var array<string, int> */
    private array $leftOut = [];

    /** @var array<string, true> */
    private array $missingKeys = [];

    /** @var list<string> */
    private array $refusals = [];

    public static function rowNoun(string $section): string
    {
        return self::ROW_NOUNS[$section] ?? $section;
    }

    public function added(string $section): void
    {
        $this->added[$section] = ($this->added[$section] ?? 0) + 1;
    }

    public function leftOut(string $section, string $connectionKey): void
    {
        $this->leftOut[$section] = ($this->leftOut[$section] ?? 0) + 1;
        $this->missingKeys[$connectionKey] = true;
    }

    /** Records a rule or policy the import leaves out, with the sentence that names it. */
    public function refused(string $sentence): void
    {
        $this->refusals[] = $sentence;
    }

    public function total(): int
    {
        return array_sum($this->added);
    }

    /** One sentence for what was added, and one for each thing left out. */
    public function describe(): string
    {
        return implode(' ', [$this->describeRows(), ...$this->refusals]);
    }

    private function describeRows(): string
    {
        $added = self::phrases($this->added);
        if ($added !== '') {
            $message = 'Imported ' . $added . '. Anything already here was left as it is.';
        } elseif ($this->leftOut === [] && $this->refusals === []) {
            $message = 'Everything in the file is already here.';
        } else {
            $message = 'Nothing was imported.';
        }
        if ($this->leftOut === []) {
            return $message;
        }

        $keys = array_map(static fn(int|string $key): string => (string) $key, array_keys($this->missingKeys));
        sort($keys);

        return $message . sprintf(
            ' Left out %s for %s, because no connection here of the same kind has the same ID.',
            self::phrases($this->leftOut),
            ListWords::joined($keys),
        );
    }

    /** @param array<string, int> $counts */
    private static function phrases(array $counts): string
    {
        $parts = [];
        foreach (self::PHRASES as $section => [$one, $many]) {
            $count = $counts[$section] ?? 0;
            if ($count > 0) {
                $parts[] = sprintf(CountFormatter::noun($count, $one, $many), CountFormatter::format($count));
            }
        }

        return ListWords::joined($parts);
    }
}
