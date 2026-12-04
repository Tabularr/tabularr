<?php

declare(strict_types=1);

namespace Site\Changelog;

use League\CommonMark\Extension\FrontMatter\Data\SymfonyYamlFrontMatterParser;
use League\CommonMark\Extension\FrontMatter\Exception\InvalidFrontMatterException;
use League\CommonMark\Extension\FrontMatter\FrontMatterParser;
use League\CommonMark\Normalizer\SlugNormalizer;

/**
 * Parses `CHANGELOG.md` into versions, kinds and entries, and joins each version's highlights.
 *
 * A bullet whose bold lead reads `**Category — Short title.**` keeps its category and title.
 * A bullet with no bold lead joins the entry before it in its kind as a further list item,
 * or stands alone with its first sentence as its title when no entry comes before it.
 * Entries in the Internal and Docs categories are left out, and so is an Unreleased block that
 * shows no entry, as it stands right after a release.
 *
 * @phpstan-import-type ChangelogArray from Changelog
 * @phpstan-import-type EntryArray from ChangelogEntry
 */
final readonly class ChangelogReader
{
    /** The categories whose entries tell an app user nothing. */
    public const array HIDDEN_CATEGORIES = ['Internal', 'Docs'];

    /** The header keys of a highlights file, each with whether it is required. */
    public const array HIGHLIGHT_KEYS = ['version' => true, 'summary' => true, 'highlights' => true];

    private const string VERSION_HEADING = '/^## \[([^\]]+)\](?: - (\d{4}-\d{2}-\d{2}))?\s*$/';

    /** The lead may end mid-sentence, as in `**UI — the menu is gone**, and so is …`. */
    private const string BOLD_LEAD = '/^\*\*([A-Za-z][A-Za-z\/ ]{0,23}) — (.+?),?\*\*(?=[\s,;:.]|$)[,;]?\s*(.*)$/su';

    private const string FIRST_SENTENCE = '/^(.+?[.!?])(?:\s+(?=[A-Z`*"])(.*))?$/su';

    private ChangelogMarkdown $markdown;

    /**
     * @param string $highlightDir The folder of `<version>.md` highlights files.
     */
    public function __construct(
        private string $changelogFile,
        private string $highlightDir,
    ) {
        $this->markdown = new ChangelogMarkdown();
    }

    /**
     * @return array{versions: ChangelogArray, problems: list<string>}
     */
    public function read(): array
    {
        $source = is_file($this->changelogFile) ? file_get_contents($this->changelogFile) : false;
        if ($source === false) {
            return ['versions' => [], 'problems' => ['CHANGELOG.md cannot be read']];
        }

        $versions = $this->parse($source);
        $problems = [];
        foreach ($this->highlightFiles() as $slug) {
            $index = array_search($slug, array_column($versions, 'slug'), true);
            if ($index === false) {
                $problems[] = 'changelog/' . $slug . '.md names no version in CHANGELOG.md';
                continue;
            }
            $versions[$index] = $this->withHighlights($versions[$index], $problems);
        }

        return ['versions' => $versions, 'problems' => $problems];
    }

    /**
     * Parses the text of a changelog into its versions, with no summary and no highlights.
     *
     * @return ChangelogArray
     */
    public function parse(string $source): array
    {
        $versions = [];
        $entries  = [];
        $current  = -1;
        $kind     = null;
        $bullet   = null;
        foreach (explode("\n", str_replace("\r\n", "\n", $source)) as $line) {
            $heading = preg_match(self::VERSION_HEADING, $line, $m) === 1;
            if ($bullet !== null && $kind !== null && ($heading || str_starts_with($line, '#') || str_starts_with($line, '- ')
                || ($line !== '' && !str_starts_with($line, ' ')))) {
                $entries[$current] = self::addBullet($entries[$current], $kind, $bullet);
                $bullet = null;
            }

            if ($heading) {
                $versions[] = [
                    'slug'       => $m[1] === 'Unreleased' ? 'next' : $m[1],
                    'label'      => $m[1] === 'Unreleased' ? 'Next version' : str_replace('-', ' ', $m[1]),
                    'date'       => ($m[2] ?? '') === '' ? null : $m[2],
                    'summary'    => '',
                    'highlights' => [],
                    'entries'    => [],
                ];
                $current           = count($versions) - 1;
                $entries[$current] = [];
                $kind              = null;
            } elseif (str_starts_with($line, '## ')) {
                $kind = null;
            } elseif (str_starts_with($line, '### ')) {
                $kind = $versions === [] ? null : trim(substr($line, 4));
            } elseif (str_starts_with($line, '- ') && $kind !== null) {
                $bullet = [substr($line, 2)];
            } elseif ($bullet !== null) {
                $bullet[] = str_starts_with($line, '  ') ? substr($line, 2) : $line;
            }
        }
        if ($bullet !== null && $kind !== null) {
            $entries[$current] = self::addBullet($entries[$current], $kind, $bullet);
        }

        foreach ($versions as $i => $version) {
            $shown = array_filter($entries[$i], static fn(array $entry): bool => !in_array($entry['category'], self::HIDDEN_CATEGORIES, true));
            $versions[$i]['entries'] = self::withAnchors(array_values(array_map($this->render(...), $shown)));
        }

        return array_values(array_filter($versions, static fn(array $version): bool => $version['slug'] !== 'next' || $version['entries'] !== []));
    }

    /**
     * The key a highlight and an entry title are compared by: plain text, any case, no final stop.
     */
    public static function matchKey(string $title): string
    {
        $plain = preg_replace(['/[`*]/', '/\s+/u'], ['', ' '], $title) ?? $title;

        return mb_strtolower(rtrim(trim($plain), '.'));
    }

    /**
     * Adds one bullet to the entries of its version.
     *
     * @param list<array{kind: string, category: ?string, title: string, body: string}> $entries
     * @param list<string> $bullet The bullet's lines, without the marker and the indent.
     * @return list<array{kind: string, category: ?string, title: string, body: string}>
     */
    private static function addBullet(array $entries, string $kind, array $bullet): array
    {
        $text = trim(implode("\n", $bullet));
        if (preg_match(self::BOLD_LEAD, $text, $m) === 1) {
            $entries[] = ['kind' => $kind, 'category' => $m[1], 'title' => $m[2], 'body' => $m[3]];

            return $entries;
        }

        $last = array_key_last($entries);
        if ($last !== null && $entries[$last]['kind'] === $kind && $entries[$last]['category'] !== null) {
            $indented = str_replace("\n", "\n  ", $text);
            $entries[$last]['body'] = rtrim($entries[$last]['body']) . "\n- " . $indented;

            return $entries;
        }

        preg_match(self::FIRST_SENTENCE, $text, $s);
        $entries[] = ['kind' => $kind, 'category' => null, 'title' => $s[1] ?? $text, 'body' => $s[2] ?? ''];

        return $entries;
    }

    /**
     * @param array{kind: string, category: ?string, title: string, body: string} $entry
     * @return array{kind: string, category: ?string, title: string, titleHtml: string, bodyHtml: string}
     */
    private function render(array $entry): array
    {
        $title = preg_replace('/\s+/u', ' ', trim($entry['title'])) ?? $entry['title'];
        $title = preg_replace_callback('/^\p{Ll}/u', static fn(array $c): string => mb_strtoupper($c[0]), $title) ?? $title;
        $titleHtml = $this->markdown->inline($title);

        return [
            'kind'      => $entry['kind'],
            'category'  => $entry['category'],
            'title'     => html_entity_decode(strip_tags($titleHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'titleHtml' => $titleHtml,
            'bodyHtml'  => trim($entry['body']) === '' ? '' : $this->markdown->block($entry['body']),
        ];
    }

    /**
     * Gives each entry of a version an id from its title, numbered from 1 when a title repeats.
     *
     * @param list<array{kind: string, category: ?string, title: string, titleHtml: string, bodyHtml: string}> $entries
     * @return list<EntryArray>
     */
    private static function withAnchors(array $entries): array
    {
        $slugs = new SlugNormalizer();
        $used  = [];
        $out   = [];
        foreach ($entries as $entry) {
            $base = $slugs->normalize($entry['title']);
            $base = $base === '' ? 'change' : $base;
            $id   = $base;
            for ($n = 1; isset($used[$id]); $n++) {
                $id = $base . '-' . $n;
            }
            $used[$id] = true;
            $out[]     = [...$entry, 'anchor' => $id];
        }

        return $out;
    }

    /**
     * @param array{slug: string, label: string, date: ?string, summary: string, highlights: list<int>, entries: list<EntryArray>} $version
     * @param list<string> $problems
     * @return array{slug: string, label: string, date: ?string, summary: string, highlights: list<int>, entries: list<EntryArray>}
     */
    private function withHighlights(array $version, array &$problems): array
    {
        $file   = 'changelog/' . $version['slug'] . '.md';
        $header = $this->highlightHeader($file, $problems);
        if ($header === null) {
            return $version;
        }

        if ($header['version'] !== $version['slug']) {
            $problems[] = sprintf('%s has version "%s", and its file name says "%s"', $file, $header['version'], $version['slug']);
        }

        $keys = array_map(static fn(array $entry): string => self::matchKey($entry['title']), $version['entries']);
        $highlights = [];
        foreach ($header['highlights'] as $highlight) {
            $found = array_keys($keys, self::matchKey($highlight), true);
            if (count($found) !== 1) {
                $problems[] = sprintf('%s highlights "%s", which matches %d entries of %s', $file, $highlight, count($found), $version['label']);
                continue;
            }
            if (in_array($found[0], $highlights, true)) {
                $problems[] = sprintf('%s highlights "%s" twice', $file, $highlight);
                continue;
            }
            $highlights[] = $found[0];
        }

        $version['summary']    = $header['summary'];
        $version['highlights'] = $highlights;

        return $version;
    }

    /**
     * @param list<string> $problems
     * @return ?array{version: string, summary: string, highlights: list<string>}
     */
    private function highlightHeader(string $file, array &$problems): ?array
    {
        $source = file_get_contents($this->highlightDir . '/' . basename($file));
        try {
            $data = (new FrontMatterParser(new SymfonyYamlFrontMatterParser()))->parse($source === false ? '' : $source)->getFrontMatter();
        } catch (InvalidFrontMatterException $e) {
            $problems[] = $file . ' has a header that is not valid YAML: ' . $e->getMessage();

            return null;
        }

        if (!is_array($data)) {
            $problems[] = $file . ' has no front matter header';

            return null;
        }

        $before = count($problems);
        foreach (array_keys($data) as $key) {
            if (!isset(self::HIGHLIGHT_KEYS[$key])) {
                $problems[] = sprintf('%s has the unknown header key "%s"', $file, $key);
            }
        }
        foreach (array_keys(self::HIGHLIGHT_KEYS) as $key) {
            if (!array_key_exists($key, $data)) {
                $problems[] = sprintf('%s is missing the header key "%s"', $file, $key);
            }
        }

        $version    = $data['version'] ?? null;
        $summary    = $data['summary'] ?? null;
        $highlights = $data['highlights'] ?? null;
        if (!is_string($version) || !is_string($summary) || trim($summary) === '') {
            $problems[] = $file . ' has a version or a summary that is not text';
        }
        if (!is_array($highlights) || !array_is_list($highlights) || array_filter($highlights, is_string(...)) !== $highlights) {
            $problems[] = $file . ' has highlights that are not a list of titles';
        }

        if (count($problems) > $before || !is_string($version) || !is_string($summary) || !is_array($highlights)) {
            return null;
        }

        /** @var list<string> $highlights */
        return ['version' => $version, 'summary' => trim($summary), 'highlights' => $highlights];
    }

    /**
     * The version slugs that have a highlights file.
     *
     * @return list<string>
     */
    private function highlightFiles(): array
    {
        $names = is_dir($this->highlightDir) ? scandir($this->highlightDir) : false;
        if ($names === false) {
            return [];
        }

        $slugs = [];
        foreach ($names as $name) {
            if (str_ends_with($name, '.md')) {
                $slugs[] = substr($name, 0, -3);
            }
        }

        return $slugs;
    }
}
