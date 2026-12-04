<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeMap;

use App\Core\Utils\TitleNormalizer;

/**
 * An episode's name folded for comparison: its key of letters and digits, its words, the number of
 * the part it names, and whether it says nothing, as "Episode 12" does.
 */
final readonly class EpisodeName
{
    /** Words that carry no meaning in a comparison. */
    private const array STOP_WORDS = ['the' => 1, 'a' => 1, 'an' => 1, 'and' => 1];

    /** Words left out of a word comparison alone. */
    private const array LIGHT_WORDS = ['of' => 1, 'to' => 1, 'in' => 1, 'on' => 1, 'is' => 1, 'at' => 1, 'for' => 1];

    /** Words that name an episode, a season, a date, or nothing yet, in the providers' languages. */
    private const array GENERIC_WORDS = [
        'episode' => 1, 'episodes' => 1, 'ep' => 1, 'eps' => 1, 'folge' => 1, 'aflevering' => 1, 'avsnitt' => 1, 'afsnit' => 1,
        'episodio' => 1, 'odcinek' => 1, 'jakso' => 1, 'bolum' => 1, 'seriia' => 1, 'seria' => 1, 'epizod' => 1, 'tap' => 1,
        'kapitel' => 1, 'chapter' => 1, 'capitulo' => 1, 'day' => 1, 'week' => 1, 'part' => 1, 'season' => 1, 'series' => 1,
        'staffel' => 1, 'tba' => 1, 'tbd' => 1, 'tbc' => 1, 'announced' => 1, 'untitled' => 1, 'stage' => 1, 'round' => 1,
        'show' => 1, 'special' => 1, 'lesson' => 1, 'number' => 1, 'no' => 1, 'teil' => 1, 'partie' => 1, 'kabanata' => 1,
        'of' => 1, 'to' => 1, 'be' => 1, 'the' => 1, 'hua' => 1, 'di' => 1, 'ji' => 1, 'hoe' => 1, 'je' => 1, 'dai' => 1,
        'january' => 1, 'february' => 1, 'march' => 1, 'april' => 1, 'may' => 1, 'june' => 1, 'july' => 1, 'august' => 1,
        'september' => 1, 'october' => 1, 'november' => 1, 'december' => 1,
    ];

    private const array NUMBER_WORDS = [
        'one' => '1', 'two' => '2', 'three' => '3', 'four' => '4', 'five' => '5', 'six' => '6', 'seven' => '7', 'eight' => '8',
        'nine' => '9', 'ten' => '10', 'i' => '1', 'ii' => '2', 'iii' => '3', 'iv' => '4', 'v' => '5', 'vi' => '6', 'vii' => '7',
        'viii' => '8', 'ix' => '9', 'x' => '10',
    ];

    private const string PART_PATTERN = '/(?:^|[\s,:;(\[-])(?:part|pt)\.?\s*#?\s*(\d{1,2}|one|two|three|four|five|six|seven|eight|nine|ten|i{1,3}|iv|vi{0,3}|ix|x)(?:\s+of\s+\d+)?\)?(?=$|[\s,:;.)\]-])/';

    private const string CJK_NUMBER_PATTERN = '/^\s*第?\s*[\d０-９〇一二三四五六七八九十百千]+\s*(?:話|话|集|回|期|章|夜|화|회|부|편)\s*$/u';

    /**
     * @param list<string> $words The words a comparison reads, light words left out.
     * @param list<string> $numbers The numbers the name holds, sorted.
     */
    private function __construct(
        public string $key,
        public string $baseKey,
        public ?int $part,
        public array $words,
        public array $numbers,
        public bool $generic,
        public string $skeleton,
        public bool $numbered = false,
        public string $bareKey = '',
    ) {}

    public static function read(string $name): self
    {
        $name = trim($name);
        if ($name === '' || preg_match(self::CJK_NUMBER_PATTERN, $name) === 1) {
            return new self('', '', null, [], [], true, '');
        }
        $folded = str_replace('&', ' and ', TitleNormalizer::normalize($name));
        $folded = preg_replace("/['\u{2019}`\"]/u", '', $folded) ?? $folded;
        $part = null;
        if (preg_match(self::PART_PATTERN, $folded, $found, PREG_OFFSET_CAPTURE) === 1) {
            $word = $found[1][0];
            $part = (int) (self::NUMBER_WORDS[$word] ?? $word);
            $folded = substr($folded, 0, $found[0][1]) . ' ' . substr($folded, $found[0][1] + strlen($found[0][0]));
        } elseif (preg_match('/\(\s*(\d{1,2}|i{1,3}|iv|v)\s*\)\s*$/', $folded, $found) === 1) {
            $part = (int) (self::NUMBER_WORDS[$found[1]] ?? $found[1]);
            $folded = substr(rtrim($folded), 0, -strlen(rtrim($found[0])));
        }
        $text = trim(preg_replace('/[^a-z0-9]+/', ' ', $folded) ?? '');
        $all = $text === '' ? [] : explode(' ', $text);
        $kept = array_values(array_filter($all, static fn(string $word): bool => !isset(self::STOP_WORDS[$word])));
        // A name of stop words alone, such as "The And", keeps them.
        $kept = $kept === [] ? $all : $kept;
        $base = implode('', $kept);
        $numbers = [];
        $generic = true;
        foreach ($kept as $word) {
            if (preg_match('/^\d+(?:st|nd|rd|th)?$/', $word) === 1) {
                $numbers[] = ltrim(preg_replace('/\D/', '', $word) ?? '', '0');
                continue;
            }
            $generic = $generic && (isset(self::GENERIC_WORDS[$word]) || preg_match('/^(?:s\d+e\d+|e\d+|ep\d+|di\d+hua|\d+hua|je\d+hwa)$/', $word) === 1);
        }
        sort($numbers);

        return new self(
            $base === '' && $part === null ? '' : $base . ($part === null ? '' : '#' . $part),
            $base,
            $part,
            array_values(array_filter($kept, static fn(string $word): bool => !isset(self::LIGHT_WORDS[$word]))),
            $numbers,
            $generic,
            $numbers === [] && $part === null ? '' : (preg_replace('/\d+/', '#', implode(' ', $kept)) ?? ''),
            bareKey: self::bareKey($folded, $part),
        );
    }

    /**
     * The words of a text in comparison form, stop words left out.
     *
     * @return list<string>
     */
    public static function words(string $text): array
    {
        $folded = str_replace('&', ' and ', TitleNormalizer::normalize($text));
        $folded = preg_replace("/['\u{2019}`\"]/u", '', $folded) ?? $folded;
        $words = preg_split('/[^a-z0-9]+/', $folded, -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_filter($words === false ? [] : $words, static fn(string $word): bool => !isset(self::STOP_WORDS[$word])));
    }

    /** The same name, one of several that differ by a number alone. */
    public function asNumbered(): self
    {
        return new self($this->key, $this->baseKey, $this->part, $this->words, $this->numbers, $this->generic, $this->skeleton, true, $this->bareKey);
    }

    /** Whether the name alone tells its episode from the others. */
    public function tells(): bool
    {
        return !$this->generic && !$this->numbered;
    }

    /**
     * Whether the two names are one form with other numbers in it, as "Notes - 01" and "Notes - 02"
     * are, so each names another episode. A name that says nothing compares with nothing.
     */
    public function otherNumberThan(self $other): bool
    {
        return !$this->generic && !$other->generic && $this->skeleton !== '' && $this->skeleton === $other->skeleton
            && $this->part === $other->part && $this->numbers !== $other->numbers;
    }

    /** The same name, taken to say nothing. */
    public function asGeneric(): self
    {
        return new self($this->key, $this->baseKey, $this->part, $this->words, $this->numbers, true, $this->skeleton, $this->numbered, $this->bareKey);
    }

    /**
     * The names a joined name is made of, such as "Boating School / Pizza Delivery", or an empty
     * list for a name of one part.
     *
     * @return list<self>
     */
    public static function segments(string $name): array
    {
        $pieces = preg_split('~\s*(?:\s/\s?|\s?/\s|;|\s\+\s|\s&\s|(?<=[a-z!?])/(?=[A-Z]))\s*~u', $name);
        $pieces = array_values(array_filter($pieces === false ? [] : $pieces, static fn(string $piece): bool => trim($piece) !== ''));
        if (count($pieces) < 2) {
            return [];
        }
        $segments = array_map(self::read(...), $pieces);
        foreach ($segments as $segment) {
            if ($segment->generic || $segment->baseKey === '') {
                return [];
            }
        }

        return $segments;
    }

    /** The key of a name without what it holds in brackets, as "Vertigo (Flash Airlines Flight 604)". */
    private static function bareKey(string $folded, ?int $part): string
    {
        $bare = preg_replace('/\s*[(\[][^)\]]*[)\]]/', ' ', $folded) ?? $folded;
        $key = implode('', self::words($bare));

        return strlen($key) < 4 ? '' : $key . ($part === null ? '' : '#' . $part);
    }

    /**
     * How alike two names are, from 0 to 1. Names that hold different numbers or parts are not alike.
     * A name one side alone adds words in brackets to is the same name.
     */
    public function similarity(self $other): float
    {
        if ($this->bareKey !== '' && $this->bareKey === $other->bareKey && ($this->bareKey === $this->key || $other->bareKey === $other->key)) {
            return 0.95;
        }
        if ($this->numbers !== $other->numbers || $this->part !== $other->part || $this->words === [] || $other->words === []) {
            return 0.0;
        }
        $shared = 0;
        $counts = array_count_values($this->words);
        foreach ($other->words as $word) {
            if (($counts[$word] ?? 0) > 0) {
                $counts[$word]--;
                $shared++;
            }
        }
        $words = 2 * $shared / (count($this->words) + count($other->words));

        return max($words, 0.9 * self::pairs($this->baseKey, $other->baseKey));
    }

    /** The Dice coefficient of two keys' letter pairs. */
    private static function pairs(string $a, string $b): float
    {
        $la = strlen($a);
        $lb = strlen($b);
        if ($la < 4 || $lb < 4 || $la > 3 * $lb || $lb > 3 * $la) {
            return 0.0;
        }
        $pairs = [];
        for ($i = 0; $i < $la - 1; $i++) {
            $pair = $a[$i] . $a[$i + 1];
            $pairs[$pair] = ($pairs[$pair] ?? 0) + 1;
        }
        $shared = 0;
        for ($i = 0; $i < $lb - 1; $i++) {
            $pair = $b[$i] . $b[$i + 1];
            if (($pairs[$pair] ?? 0) > 0) {
                $pairs[$pair]--;
                $shared++;
            }
        }

        return 2 * $shared / ($la + $lb - 2);
    }
}
