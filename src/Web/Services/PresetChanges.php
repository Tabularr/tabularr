<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\MediaTable\Presets\UiPreset;
use App\Web\Presenters\LibraryVocabulary;

/**
 * What a newer version of a preset adds, changes, and removes, in the builders' words, for the update review.
 *
 * A style has no lasting id, so it is matched by its columns, its track, its condition, and its Only When,
 * and what changes is its look. A filter's rule is matched by all of it, so another value reads as one rule
 * removed and one added. A column is matched by its key. Two alike are matched one to one, in order.
 *
 * @phpstan-type Change array{change: 'added'|'changed'|'removed', text: string, before: string, after: string}
 */
final class PresetChanges
{
    /** What ends the part of a line two versions share, before the part that differs. */
    private const array BOUNDARIES = [': ', ', '];

    private function __construct() {}

    /**
     * @param array<array-key, mixed> $before The saved config.
     * @param array<array-key, mixed> $after The newer version's config.
     * @return list<Change>
     */
    public static function between(string $kind, array $before, array $after, LibraryVocabulary $vocabulary): array
    {
        $was = self::items($kind, $before, $vocabulary);
        $now = self::items($kind, $after, $vocabulary);
        $added = [];
        $changed = [];
        foreach ($now as $item) {
            $match = array_find_key($was, static fn(array $old): bool => $old['key'] === $item['key']);
            if ($match === null) {
                $added[] = ['change' => 'added', 'text' => $item['line'], 'before' => '', 'after' => ''];
                continue;
            }
            $old = $was[$match];
            unset($was[$match]);
            if ($old['line'] !== $item['line']) {
                $changed[] = ['change' => 'changed', ...self::split($old['line'], $item['line'])];
            }
        }
        $removed = array_map(static fn(array $old): array => ['change' => 'removed', 'text' => $old['line'], 'before' => '', 'after' => ''], array_values($was));

        return [...$added, ...$changed, ...$removed];
    }

    /**
     * Each style, rule, or column that is on, with what matches it to its counterpart and its line in words.
     *
     * @param array<array-key, mixed> $config
     * @return list<array{key: string, line: string}>
     */
    private static function items(string $kind, array $config, LibraryVocabulary $vocabulary): array
    {
        $parts = match ($kind) {
            'column' => Cast::toList($config),
            'filter' => Cast::toList($config[UiPreset::FILTER_RULES_KEY] ?? []),
            default  => Cast::toList($config['styles'] ?? []),
        };
        $items = [];
        foreach ($parts as $part) {
            $part = Cast::toStringKeyedArray($part);
            if (!Cast::toBool($part['enabled'] ?? true)) {
                continue;
            }
            $key = match ($kind) {
                'column' => Cast::toString($part['key'] ?? ''),
                'filter' => self::key(array_diff_key($part, ['id' => 0, 'connector' => 0])),
                default  => self::key(array_diff_key($part, ['id' => 0, 'decoration' => 0])),
            };
            $one = match ($kind) {
                'column' => [$part],
                'filter' => [UiPreset::FILTER_RULES_KEY => [['connector' => ''] + $part]],
                default  => ['styles' => [$part]],
            };
            $items[] = ['key' => $key, 'line' => PresetWords::of($kind, $one, $vocabulary)['lines'][0]['text'] ?? ''];
        }
        if ($kind === 'filter') {
            $also = Cast::toString($config[UiPreset::ADDITIONAL_FILES_KEY] ?? '');
            $words = PresetWords::of('filter', [UiPreset::FILTER_RULES_KEY => [], UiPreset::ADDITIONAL_FILES_KEY => $also], $vocabulary)['lines'];
            foreach ($words as $line) {
                $items[] = ['key' => 'additional_files', 'line' => $line['text']];
            }
        }

        return $items;
    }

    /** @param array<array-key, mixed> $part */
    private static function key(array $part): string
    {
        ksort($part);

        return Json::encodeDisplayValue($part) ?? '';
    }

    /**
     * The part two lines share, and what each says after it.
     *
     * @return array{text: string, before: string, after: string}
     */
    private static function split(string $before, string $after): array
    {
        $length = min(strlen($before), strlen($after));
        $shared = 0;
        while ($shared < $length && $before[$shared] === $after[$shared]) {
            $shared++;
        }
        if ($shared < strlen($before) && $shared < strlen($after)) {
            $head = substr($before, 0, $shared);
            $cut = max(array_map(static fn(string $boundary): int => (int) strrpos($head, $boundary), self::BOUNDARIES));
            $shared = $cut;
        }
        $trim = static fn(string $text): string => trim($text, " :,");

        return ['text' => $trim(substr($before, 0, $shared)), 'before' => $trim(substr($before, $shared)), 'after' => $trim(substr($after, $shared))];
    }
}
