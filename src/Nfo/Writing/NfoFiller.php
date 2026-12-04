<?php

declare(strict_types=1);

namespace App\Nfo\Writing;

use App\Core\Utils\Json;
use App\Nfo\Reading\NfoDecoder;
use App\Nfo\Reading\NfoRoot;

/**
 * Adds to somebody else's NFO file the tags it lacks, and keeps every byte that is there: its encoding,
 * its mark, its line ends, its comments, the tags Tabularr does not know, their order, and what follows
 * the last block. See docs/NFO_FILES.md "Fill Missing Tags".
 *
 * A tag it added is recorded as the exact text it wrote, so a later run finds it, changes or removes it
 * with its source, and takes one that somebody edited for theirs. It writes no id and no person, because
 * Plex keeps watched state by the ids, and the file's own say who is in it.
 */
final class NfoFiller
{
    /** The tags a fill may add to a movie's or a series' block. */
    public const array TITLE_TAGS = ['title', 'originaltitle', 'plot', 'tagline', 'runtime', 'mpaa', 'genre', 'country', 'set', 'premiered', 'year', 'status', 'studio', 'thumb'];

    /** The tags a fill may add to an episode's block. */
    public const array ENTRY_TAGS = ['title', 'plot', 'runtime', 'aired', 'thumb'];

    /** The tags a fill may add to an album's block. No artist, because a credit names a person and an ID. */
    public const array ALBUM_TAGS = ['title', 'genre', 'type', 'review', 'releasedate', 'year', 'label', 'studio'];

    /**
     * The tags of an album's block that hold one value under two names, each with its other. Readers take one
     * or the other, so a fill adds either only where the block holds neither of its own.
     */
    private const array ALBUM_PAIRS = ['label' => 'studio', 'studio' => 'label', 'review' => 'plot'];

    /** The encodings whose bytes below 128 are ASCII, so a tag is found and written as it is. */
    private const array WRITABLE = ['UTF-8', 'ASCII', 'Windows-1252', 'ISO-8859-2', 'Windows-1254', 'ISO-8859-15', 'Windows-1251', 'KOI8-R'];

    /**
     * The file with the tags its blocks lack, or why it stays as it is.
     *
     * @param list<string> $keys The key of each block, in the file's order.
     * @param array<string, array<string, NfoField>> $wanted The fields each block may hold now, by block key.
     * @param array<string, array<string, array{source: string, text: string}>> $filled What earlier fills added, by block key and tag.
     * @param bool $adds Whether a tag no earlier fill added may be added, else only those are kept current.
     */
    public static function fill(string $bytes, NfoRoot $root, array $keys, array $wanted, array $filled, bool $adds = true): NfoFill
    {
        $encoding = NfoDecoder::encodingOf($bytes);
        if ($encoding === null || !in_array($encoding['encoding'], self::WRITABLE, true)) {
            return NfoFill::refused(NfoFillRefusal::Encoding);
        }
        $closings = self::closings($bytes, $root);
        if (count($closings) !== count($keys)) {
            return NfoFill::refused(NfoFillRefusal::NotWhole);
        }
        $eol = str_contains($bytes, "\r\n") ? "\r\n" : "\n";
        $tags = match ($root) {
            NfoRoot::Episode => self::ENTRY_TAGS,
            NfoRoot::Album   => self::ALBUM_TAGS,
            default          => self::TITLE_TAGS,
        };
        $records = [];
        $changes = ['added' => [], 'changed' => [], 'removed' => []];
        // From the last block back, so a change leaves the places of the blocks before it.
        for ($i = count($keys) - 1; $i >= 0; $i--) {
            $key = $keys[$i];
            $start = $i === 0 ? 0 : $closings[$i - 1];
            $end = $closings[$i];
            $block = substr($bytes, $start, $end - $start);
            $style = self::style($block, $eol);
            $standing = [];
            $before = self::present($block, $encoding['encoding']);
            foreach ($filled[$key] ?? [] as $tag => $record) {
                if ($record['text'] === '') {
                    // A tag it took out. A server keeps such a value, so it stays an echo until the tag comes
                    // back or somebody writes their own.
                    if (!isset($before[(string) $tag])) {
                        $standing[(string) $tag] = $record;
                    }
                    continue;
                }
                $old = self::encoded($record['text'], $encoding['encoding']);
                $at = $old === null || $old === '' ? false : strrpos($block, $old);
                if ($at === false) {
                    // Somebody edited or removed it, so it is theirs from then on.
                    continue;
                }
                $field = $wanted[$key][$tag] ?? null;
                $text = $field === null ? '' : self::snippet($field, $style, $eol);
                $new = self::encoded($text, $encoding['encoding']);
                if ($new === null) {
                    return NfoFill::refused(NfoFillRefusal::Characters);
                }
                if ($new !== $old) {
                    $block = substr_replace($block, $new, $at, strlen($old));
                    $changes[$text === '' ? 'removed' : 'changed'][] = (string) $tag;
                }
                $standing[(string) $tag] = $text === '' ? ['source' => $record['source'], 'text' => ''] : ['source' => $field->source ?? '', 'text' => $text];
            }
            $present = self::present($block, $encoding['encoding']);
            $insert = '';
            foreach ($adds ? $wanted[$key] ?? [] : [] as $tag => $field) {
                $tag = (string) $tag;
                if (!in_array($tag, $tags, true) || ($standing[$tag]['text'] ?? '') !== '' || isset($present[$tag]) || $field->elements === []
                    || self::othersHoldItsPair($root, $tag, $present, $standing)) {
                    continue;
                }
                $text = self::snippet($field, $style, $eol);
                $standing[$tag] = ['source' => $field->source, 'text' => $text];
                $insert .= $text;
                $changes['added'][] = $tag;
            }
            if ($insert !== '') {
                $encoded = self::encoded($insert, $encoding['encoding']);
                if ($encoded === null) {
                    return NfoFill::refused(NfoFillRefusal::Characters);
                }
                $at = self::insertAt($block, $root);
                $block = substr_replace($block, $encoded, $at, 0);
            }
            $bytes = substr_replace($bytes, $block, $start, $end - $start);
            if ($standing !== []) {
                $records[$key] = $standing;
            }
        }

        return new NfoFill($bytes, null, $records, array_map(static fn(array $names): array => array_values(array_unique($names)), $changes));
    }

    /**
     * The tags an earlier fill added that the file still holds as written, by block key, or null where
     * the file cannot be judged. A tag the fill took out stands while the block holds none of its own.
     * An edited or removed tag is somebody's, so it is left out, as {@see fill()} leaves it out.
     *
     * @param array<string, array<string, array{source: string, text: string}>> $filled
     * @return array<string, array<string, array{source: string, text: string}>>|null
     */
    public static function standing(string $bytes, NfoRoot $root, array $filled): ?array
    {
        $encoding = NfoDecoder::encodingOf($bytes);
        $blocks = NfoFieldReader::blocks($bytes);
        if ($encoding === null || !in_array($encoding['encoding'], self::WRITABLE, true) || $blocks === null) {
            return null;
        }
        $closings = self::closings($bytes, $root);
        if (count($closings) !== count($blocks)) {
            return null;
        }
        $standing = [];
        foreach ($blocks as $i => $fields) {
            $key = $root === NfoRoot::Episode ? NfoTarget::keyOf((int) ($fields['season'] ?? null)?->shown(), (int) ($fields['episode'] ?? null)?->shown()) : '';
            $start = $i === 0 ? 0 : $closings[$i - 1];
            $block = substr($bytes, $start, $closings[$i] - $start);
            $present = self::present($block, $encoding['encoding']);
            foreach ($filled[$key] ?? [] as $tag => $record) {
                $text = $record['text'] === '' ? null : self::encoded($record['text'], $encoding['encoding']);
                if ($record['text'] === '' ? !isset($present[(string) $tag]) : $text !== null && $text !== '' && str_contains($block, $text)) {
                    $standing[$key][(string) $tag] = $record;
                }
            }
        }

        return $standing;
    }

    /**
     * What a record of filled tags holds, as {@see NfoWrittenRepository::recordFilled()} stores it.
     *
     * @return array<string, array<string, array{source: string, text: string}>>
     */
    public static function records(string $json): array
    {
        $decoded = $json === '' ? null : Json::decodeStored($json, $problem);
        $filled = [];
        foreach (is_array($decoded) ? $decoded : [] as $key => $tags) {
            foreach (is_array($tags) ? $tags : [] as $tag => $record) {
                if (is_array($record) && is_string($record['source'] ?? null) && is_string($record['text'] ?? null)) {
                    $filled[(string) $key][(string) $tag] = ['source' => $record['source'], 'text' => $record['text']];
                }
            }
        }

        return $filled;
    }

    /**
     * Whether the block holds, as somebody else's, the other tag of an album's two that hold one value.
     *
     * @param array<string, true> $present
     * @param array<string, array{source: string, text: string}> $standing
     */
    private static function othersHoldItsPair(NfoRoot $root, string $tag, array $present, array $standing): bool
    {
        $other = $root === NfoRoot::Album ? self::ALBUM_PAIRS[$tag] ?? null : null;

        return $other !== null && isset($present[$other]) && ($standing[$other]['text'] ?? '') === '';
    }

    /**
     * The place just past each block's closing root tag, outside comments, CDATA, and instructions.
     *
     * @return list<int>
     */
    private static function closings(string $bytes, NfoRoot $root): array
    {
        $masked = preg_replace_callback('/<!--.*?-->|<!\[CDATA\[.*?\]\]>|<\?.*?\?>/s', static fn(array $m): string => str_repeat(' ', strlen($m[0])), $bytes) ?? '';
        if (preg_match_all('~</\s*' . preg_quote($root->value, '~') . '\s*>~', $masked, $matches, PREG_OFFSET_CAPTURE) === false) {
            return [];
        }

        return array_map(static fn(array $match): int => $match[1] + strlen($match[0]), $matches[0]);
    }

    /**
     * How the block indents its tags, or null where it holds them on one line.
     *
     * @return array{indent: string, unit: string}|null
     */
    private static function style(string $block, string $eol): ?array
    {
        if (preg_match('/\r?\n([ \t]+)</', $block, $first) !== 1) {
            return str_contains($block, "\n") ? ['indent' => '', 'unit' => '  '] : null;
        }
        $unit = preg_match('/\r?\n' . preg_quote($first[1], '/') . '([ \t]+)</', $block, $deeper) === 1 ? $deeper[1] : (str_contains($first[1], "\t") ? "\t" : '  ');

        return ['indent' => $first[1], 'unit' => $unit];
    }

    /**
     * The field as the block writes its tags.
     *
     * @param array{indent: string, unit: string}|null $style
     */
    private static function snippet(NfoField $field, ?array $style, string $eol): string
    {
        $text = '';
        foreach ($field->elements as $element) {
            $written = NfoXml::write($element, 0);
            if ($style === null) {
                $text .= preg_replace('/\n\s*/', '', $written) ?? '';
                continue;
            }
            $lines = explode("\n", rtrim($written, "\n"));
            foreach ($lines as $line) {
                $depth = intdiv(strlen($line) - strlen(ltrim($line, ' ')), 2);
                $text .= $style['indent'] . str_repeat($style['unit'], $depth) . ltrim($line, ' ') . $eol;
            }
        }

        return $text;
    }

    /**
     * The tag names the block holds, as the field reader names them, beside the root's own.
     *
     * @return array<string, true>
     */
    private static function present(string $block, string $encoding): array
    {
        $masked = preg_replace('/<!--.*?-->|<!\[CDATA\[.*?\]\]>/s', '', $block) ?? '';
        preg_match_all('/<([A-Za-z_][A-Za-z0-9_.:-]*)[\s>\/]/', $masked, $tags);

        return array_fill_keys(array_map(strtolower(...), $tags[1]), true);
    }

    /** Where new tags go: before the root's closing tag, on a line of their own where it has one. */
    private static function insertAt(string $block, NfoRoot $root): int
    {
        preg_match('~</\s*' . preg_quote($root->value, '~') . '\s*>$~', $block, $close, PREG_OFFSET_CAPTURE);
        $at = $close[0][1] ?? strlen($block);
        $line = strrpos(substr($block, 0, $at), "\n");
        if ($line !== false && trim(substr($block, $line + 1, $at - $line - 1)) === '') {
            return $line + 1;
        }

        return $at;
    }

    /** The text in the file's encoding, or null where it holds a character the encoding cannot. */
    private static function encoded(string $text, string $encoding): ?string
    {
        if ($encoding === 'UTF-8' || $text === '') {
            return $text;
        }
        $encoded = mb_convert_encoding($text, $encoding, 'UTF-8');

        return mb_convert_encoding($encoded, 'UTF-8', $encoding) === $text ? $encoded : null;
    }
}
