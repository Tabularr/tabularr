<?php

declare(strict_types=1);

namespace PresetSite\Submissions;

use PresetSite\Http\WebRequest;
use PresetSite\Text\TextRules;

/**
 * What a person says about the preset they send: its name, its category, and what a visitor reads.
 */
final readonly class About
{
    public const string NAME = 'name';
    public const string CATEGORY = 'category';
    public const string DESCRIPTION = 'description';
    public const string WORDS = 'words';
    public const string LICENSE = 'license';
    public const string OWN = 'own';

    /** What a new version changes, which an app shows before it updates. */
    public const string CHANGES = 'changes';

    /** How many characters each text takes. */
    public const array LENGTHS = [self::NAME => 60, self::DESCRIPTION => 400, self::WORDS => 120, self::CHANGES => 300];

    /** What a name cannot say, because it reads as from or approved by someone. */
    private const array CLAIMS = ['Official', 'Officially', 'Tabularr', 'Approved by', 'Endorsed'];

    /** Names that are a company's or a project's, which a preset's name cannot be alone. */
    private const array COMPANIES = [
        'plex', 'jellyfin', 'emby', 'sonarr', 'radarr', 'lidarr', 'bazarr', 'prowlarr', 'kodi', 'tmdb', 'imdb', 'tvdb', 'thetvdb', 'netflix', 'disney', 'disney+', 'hulu', 'hbo', 'max', 'amazon',
        'prime video', 'apple', 'apple tv', 'apple tv+', 'paramount', 'paramount+', 'peacock', 'spotify', 'youtube', 'google', 'microsoft', 'sony', 'dolby', 'dolby vision', 'dolby atmos', 'dts', 'github',
    ];

    public function __construct(
        public string $name,
        public string $category,
        public string $description,
        public string $words,
        public License $license = License::Zero,
        public bool $isOwn = false,
        public string $changes = '',
    ) {}

    public static function fromRequest(WebRequest $request): self
    {
        return new self(
            self::line($request->field(self::NAME)),
            $request->field(self::CATEGORY),
            self::line($request->field(self::DESCRIPTION)),
            self::line($request->field(self::WORDS)),
            License::tryFrom($request->field(self::LICENSE)) ?? License::Zero,
            $request->field(self::OWN) === '1',
            self::line($request->field(self::CHANGES)),
        );
    }

    /** What is said of a version now. */
    public static function of(Submission $version): self
    {
        return new self($version->name, $version->category, $version->description, $version->words, $version->license, true, $version->changes);
    }

    /** What a reviewer's form makes of a version. The license is its author's word and stays. */
    public static function ofReviewer(WebRequest $request, Submission $version): self
    {
        $said = self::fromRequest($request);

        return new self($said->name, $said->category, $said->description, $said->words, $version->license, true, $version->changes);
    }

    /**
     * The fields a reviewer changed of a version.
     *
     * @return list<string>
     */
    public function differs(Submission $version): array
    {
        return array_keys(array_filter([
            self::NAME        => $this->name !== $version->name,
            self::CATEGORY    => $this->category !== $version->category,
            self::DESCRIPTION => $this->description !== $version->description,
            self::WORDS       => $this->words !== $version->words,
        ]));
    }

    /**
     * What is wrong, as a sentence for each field.
     *
     * @param list<string> $categories The categories the kind has.
     * @param list<string> $banned     The operator's own list of words no text may hold.
     * @return array<string, string>
     */
    public function problems(array $categories, array $banned = []): array
    {
        $problems = [];
        foreach ([self::NAME => [$this->name, 'The name'], self::DESCRIPTION => [$this->description, 'The description'], self::WORDS => [$this->words, 'The search words'], self::CHANGES => [$this->changes, 'What changed']] as $field => [$text, $label]) {
            $problem = match (true) {
                $text === ''                                           => in_array($field, [self::WORDS, self::CHANGES], true) ? null : 'is missing',
                mb_strlen($text, 'UTF-8') > self::LENGTHS[$field]      => 'takes at most ' . self::LENGTHS[$field] . ' characters',
                default                                                => TextRules::problem($text) ?? self::bannedWord($text, $banned),
            };
            if ($problem !== null) {
                $problems[$field] = "{$label} {$problem}.";
            }
        }
        if (!isset($problems[self::NAME])) {
            $said  = array_find(self::CLAIMS, fn(string $claim): bool => self::has($this->name, $claim));
            $claim = match (true) {
                $said !== null                            => 'The name cannot say “' . $said . '”, because it reads as from or approved by someone.',
                self::isCompany($this->name)              => 'The name is a company’s or a project’s alone. Say what the preset does.',
                preg_match('/\p{L}/u', $this->name) !== 1 => 'The name has no letter.',
                default                                   => null,
            };
            if ($claim !== null) {
                $problems[self::NAME] = $claim;
            }
        }
        if (!isset($problems[self::DESCRIPTION]) && preg_match('/\p{L}/u', $this->description) !== 1) {
            $problems[self::DESCRIPTION] = 'The description has no letter.';
        }
        if (!in_array($this->category, $categories, true)) {
            $problems[self::CATEGORY] = 'Choose a category.';
        }
        if (!$this->isOwn) {
            $problems[self::OWN] = 'Say that you made it, or that its license lets you send it.';
        }

        return $problems;
    }

    /**
     * @param list<string> $banned
     */
    private static function bannedWord(string $text, array $banned): ?string
    {
        return array_any($banned, static fn(string $word): bool => self::has($text, $word)) ? 'has a word this website does not take' : null;
    }

    /** Whether a name is a company's or a project's alone, however it is written. */
    private static function isCompany(string $name): bool
    {
        $skeleton = self::letters(TextRules::skeleton($name));

        return in_array(self::letters(TextRules::folded($name)), self::COMPANIES, true)
            || array_any(self::COMPANIES, static fn(string $company): bool => self::letters(TextRules::skeleton($company)) === $skeleton);
    }

    /** Whether a text has a word, as it is written or as it looks. A pattern that could not be run counts as found. */
    private static function has(string $text, string $word): bool
    {
        return array_any(
            [[TextRules::folded($text), TextRules::folded($word)], [TextRules::skeleton($text), TextRules::skeleton($word)]],
            static fn(array $pair): bool => $pair[1] !== '' && preg_match('/(?<![\p{L}\p{N}])' . preg_quote($pair[1], '/') . '(?![\p{L}\p{N}])/iu', $pair[0]) !== 0,
        );
    }

    /** A name's letters, digits, and plus signs in lowercase, so that a sign around a company's name changes nothing. */
    private static function letters(string $name): string
    {
        return trim((string) preg_replace('/[^\p{L}\p{N}+]+/u', ' ', mb_strtolower($name, 'UTF-8')));
    }

    /** One line of text. A line break becomes a space, and nothing else is changed. */
    private static function line(string $text): string
    {
        return trim((string) preg_replace('/\s*[\r\n]+\s*/', ' ', mb_scrub($text, 'UTF-8')));
    }
}
