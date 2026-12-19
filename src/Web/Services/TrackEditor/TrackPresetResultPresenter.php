<?php

declare(strict_types=1);

namespace App\Web\Services\TrackEditor;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Tasks\TrackEdit\Compiler\TrackCompilationNoteCode;
use App\Tasks\TrackEdit\Compiler\TrackCompilationPreview;
use App\Tasks\TrackEdit\Compiler\TrackCompiledStream;
use App\Tasks\TrackEdit\Compiler\TrackTitleTransformer;
use App\Tasks\TrackEdit\Issues\TrackMetadataIssueEvaluator;
use App\Tasks\TrackEdit\Issues\TrackOutputProjectionFactory;
use App\Tasks\TrackEdit\Issues\TrackPresetIssueMapper;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TitleFormat\TrackTitleDisplay;
use App\Tasks\TrackEdit\TrackFileSnapshot;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshot;
use App\Web\Presenters\BadgeTone;

/**
 * Turns one compiled file into what the result panel shows: the tracks after the preset and
 * before it, per type, with the notes and a tip naming what changed each track.
 *
 * The After rows read the same compiled tracks the launch turns into a plan, with the hand
 * edits Edit Tracks holds for the file laid over them as Edit Tracks lays them over its
 * preview, so the panel shows what Apply writes. A track kept by hand that the preset removes
 * follows the kept tracks of its type, and when the file's tracks were dragged into another
 * order by hand, the kept tracks of each type follow that order. `example` holds the title
 * token values of each type's first track after the preset, which the Track Names example
 * renders with.
 *
 * @phpstan-import-type HandEdit from TrackHandEdits
 * @phpstan-type ResultBadge array{label: string, tone: BadgeTone}
 * @phpstan-type ResultTrack array{position: string, sourceOrder: int, sourceKind: string, language: string, name: string, titled: bool, badges: list<ResultBadge>, changed: bool, removed: bool, tip: string}
 * @phpstan-type ResultGroup array{kind: string, label: string, summary: string, count: string, after: list<ResultTrack>, before: list<ResultTrack>}
 * @phpstan-type ResultView array{blank: bool, handEdited: bool, skipped: bool, issues: list<array<string,mixed>>, groups: list<ResultGroup>, changed: int, total: int, foot: list<string>, example: array<string, array<string, string>>}
 */
final class TrackPresetResultPresenter
{
    /** The label of each setting a provenance id names, without its track type. */
    private const array SETTING_NAMES = [
        'keep' => 'Tracks to Keep',
        'keep.remove_commentary' => 'Also Remove All Commentary Tracks',
        'keep.remove_sdh' => 'Also Remove All SDH Tracks',
        'keep.remove_no_language' => 'Also ' . NameMark::OPEN . 'Remove Tracks' . NameMark::CLOSE . ' with ' . NameMark::OPEN . 'No Language' . NameMark::CLOSE,
        'keep.one_per_language' => 'Also Remove Extra Tracks of One Language',
        'order' => 'Order',
        'default' => 'Default Track',
        'forced' => 'Forced Flag',
        'sdh' => 'SDH Flag',
        'missing_language' => 'Missing Languages',
        'names' => 'Track Names',
    ];

    private const array GROUP_LABELS = ['video' => 'Video', 'audio' => 'Audio', 'text' => 'Subtitles'];

    /** What a tip calls a hand edit. */
    private const string HAND_EDIT = 'a hand edit in ' . NameMark::OPEN . 'Edit Tracks' . NameMark::CLOSE;

    /** A track a hand order leaves at the place the preset gives it. */
    private const string PLACED_BY_PRESET = 'preset';

    /** A track a hand order puts at another place than both the preset and the file give it. */
    private const string MOVED_BY_HAND = 'moved';

    /** A track a hand order keeps at its place in the file, where the preset moves it. */
    private const string HELD_BY_HAND = 'held';

    public function __construct(
        private readonly TrackLanguageNormalizer $languageNormalizer,
        private readonly TrackRoleDetector $roleDetector,
        private readonly TrackTitleTransformer $titleTransformer,
        private readonly TrackMetadataIssueEvaluator $issueEvaluator,
    ) {}

    /**
     * @param array<string, string> $languageNames language names by uppercase ISO 639-1 code
     * @param array<int, HandEdit> $handEdits the hand edits of the file, by stream order
     * @return ResultView
     */
    public function present(TrackFileSnapshot $snapshot, TrackCompilationPreview $preview, TrackRecipeV2 $recipe, array $languageNames = [], array $handEdits = []): array
    {
        $sourceLabels = [];
        $kindCounts = [];
        foreach ($snapshot->tracks as $track) {
            $kindCounts[$track->streamKind->value] = ($kindCounts[$track->streamKind->value] ?? 0) + 1;
            $sourceLabels[$track->streamOrder] = self::label($track->streamKind, $kindCounts[$track->streamKind->value]);
        }
        $ruleNames = [];
        foreach ($recipe->customRules as $index => $rule) {
            $ruleNames['custom:' . $rule->id] = 'Rule ' . ($index + 1);
        }
        // A hand edit brings a file the preset skips back into the plan, so Apply writes it and
        // the rows are numbered as it writes them.
        $skipped = $preview->skipped && $handEdits === [];
        $groups = [];
        $changed = 0;
        $example = [];
        foreach ($preview->tracks as $track) {
            $kindKey = $track->source->streamKind->value;
            if (!$track->removed && !isset($example[$kindKey])) {
                $example[$kindKey] = $this->titleTransformer->tokenValues($track, $this->namesWithCode($track, $languageNames));
            }
        }
        foreach (StreamKind::ordered() as $kind) {
            $kindTracks = array_values(array_filter($preview->tracks, static fn(TrackCompiledStream $track): bool => $track->source->streamKind === $kind));
            $handPlaces = self::handPlaces($kindTracks, $handEdits);
            $after = [];
            $places = [];
            foreach ($kindTracks as $track) {
                $streamOrder = $track->source->streamOrder;
                $row = $this->afterRow($track, $skipped ? $sourceLabels[$streamOrder] ?? '' : self::label($kind, $track->outputKindOrder + 1), $ruleNames, $handEdits[$streamOrder] ?? [], $handPlaces[$streamOrder] ?? self::PLACED_BY_PRESET);
                $after[] = $row;
                $places[] = $row['removed'] ? null : ($track->removed ? PHP_INT_MAX : $track->outputKindOrder);
            }
            if ($handPlaces !== []) {
                $after = self::inHandOrder($after, $handEdits, $kind);
            } elseif (!$skipped && $this->keptByHandDiffers($preview, $kind, $handEdits)) {
                $after = self::renumbered($after, $places, $kind);
            }
            $before = [];
            foreach ($snapshot->tracks as $track) {
                if ($track->streamKind === $kind) {
                    $before[] = $this->beforeRow($track, $sourceLabels[$track->streamOrder] ?? '');
                }
            }
            if ($before === []) {
                continue;
            }
            $kindChanged = count(array_filter($after, static fn(array $row): bool => $row['changed']));
            $changed += $kindChanged;
            $groups[] = [
                'kind' => $kind->value,
                'label' => self::GROUP_LABELS[$kind->value],
                'summary' => $this->summary($after, $kindChanged),
                'count' => CountFormatter::withNoun(count($before), 'track', 'tracks'),
                'after' => $after,
                'before' => $before,
            ];
        }
        $blank = $this->isBlank($recipe);

        return [
            'blank' => $blank,
            // The Result of a blank preset says the tracks show the hand edits, which Apply writes, while the file holds any.
            'handEdited' => array_filter($handEdits) !== [],
            'skipped' => $skipped,
            'issues' => TrackIssuePresenter::payload([...TrackPresetIssueMapper::preview($preview), ...($preview->skipped ? [] : $this->issueEvaluator->evaluate(TrackOutputProjectionFactory::compiled($snapshot, $preview->tracks)))]),
            'groups' => $groups,
            'changed' => $changed,
            'total' => count($snapshot->tracks),
            'foot' => $this->foot($preview, $skipped, $blank, $changed, count($snapshot->tracks)),
            'example' => $example,
        ];
    }

    /**
     * The language names with one for the track's own tag, so a three-letter tag such as `jpn`
     * reads as its name, as the compiler's names do. A tag the names hold already, such as pt-BR,
     * keeps its own name rather than its language's.
     *
     * @param array<string, string> $languageNames
     * @return array<string, string>
     */
    private function namesWithCode(TrackCompiledStream $track, array $languageNames): array
    {
        if (isset($languageNames[$track->language]) || isset($languageNames[strtoupper($track->language)])) {
            return $languageNames;
        }
        $code = $this->languageNormalizer->normalize($track->language);
        if ($code !== null && isset($languageNames[strtoupper($code)])) {
            $languageNames[$track->language] = $languageNames[strtoupper($code)];
        }

        return $languageNames;
    }

    /** A track's name in the Edit Tracks rows: its type's letter and its place among that type, such as S2. */
    private static function label(StreamKind $kind, int $place): string
    {
        return match ($kind) {
            StreamKind::Video => 'V',
            StreamKind::Audio => 'A',
            StreamKind::Text => 'S',
        } . $place;
    }

    /**
     * Whether a hand edit keeps a track of the type that the preset removes, or removes one it
     * keeps, so the kept tracks are numbered again.
     *
     * @param array<int, HandEdit> $handEdits
     */
    private function keptByHandDiffers(TrackCompilationPreview $preview, StreamKind $kind, array $handEdits): bool
    {
        foreach ($preview->tracks as $track) {
            $keep = $handEdits[$track->source->streamOrder]['keep'] ?? null;
            if ($track->source->streamKind === $kind && $keep !== null && $keep === $track->removed) {
                return true;
            }
        }

        return false;
    }

    /**
     * Numbers a type's kept rows again in the order Apply writes them: the tracks the preset
     * keeps in its order, then the tracks kept by hand. A removed row keeps its dash.
     *
     * @param list<ResultTrack> $rows
     * @param list<int|null> $places each row's place in that order, or null for a removed row
     * @return list<ResultTrack>
     */
    private static function renumbered(array $rows, array $places, StreamKind $kind): array
    {
        $kept = array_filter($places, static fn(?int $place): bool => $place !== null);
        asort($kept, SORT_NUMERIC);
        $labels = [];
        foreach (array_keys($kept) as $number => $index) {
            $labels[$index] = self::label($kind, $number + 1);
        }

        return array_map(
            static fn(array $row, int $index): array => isset($labels[$index]) ? [...$row, 'position' => $labels[$index]] : $row,
            $rows,
            array_keys($rows),
        );
    }

    /**
     * How a hand order places each kept track of a type, by stream order, or nothing when the
     * file's tracks were not dragged by hand. A track's place is compared among the kept tracks
     * of its type in three orders: the hand order, the preset's order, which puts the tracks
     * kept by hand last, and the file's order.
     *
     * @param list<TrackCompiledStream> $tracks the type's tracks in the preset's order, kept first
     * @param array<int, HandEdit> $handEdits
     * @return array<int, string>
     */
    private static function handPlaces(array $tracks, array $handEdits): array
    {
        $presetOrder = [];
        foreach ($tracks as $track) {
            if (!self::removedWith($track, $handEdits[$track->source->streamOrder] ?? [])) {
                $presetOrder[] = $track->source->streamOrder;
            }
        }
        $handOrdered = array_filter($presetOrder, static fn(int $streamOrder): bool => isset($handEdits[$streamOrder]['order']));
        if ($handOrdered === []) {
            return [];
        }
        $fileOrder = $presetOrder;
        sort($fileOrder);
        $handOrder = $presetOrder;
        usort($handOrder, static fn(int $left, int $right): int => ($handEdits[$left]['order'] ?? PHP_INT_MAX) <=> ($handEdits[$right]['order'] ?? PHP_INT_MAX));
        $presetPlaces = array_flip($presetOrder);
        $filePlaces = array_flip($fileOrder);
        $places = [];
        foreach ($handOrder as $place => $streamOrder) {
            $places[$streamOrder] = match (true) {
                $place === $presetPlaces[$streamOrder] => self::PLACED_BY_PRESET,
                $place === $filePlaces[$streamOrder] => self::HELD_BY_HAND,
                default => self::MOVED_BY_HAND,
            };
        }

        return $places;
    }

    /**
     * A type's rows in the order Apply writes a file whose tracks were dragged by hand: the
     * kept rows in the hand order and numbered in it, then the removed rows with their dash.
     *
     * @param list<ResultTrack> $rows
     * @param array<int, HandEdit> $handEdits
     * @return list<ResultTrack>
     */
    private static function inHandOrder(array $rows, array $handEdits, StreamKind $kind): array
    {
        $kept = array_values(array_filter($rows, static fn(array $row): bool => !$row['removed']));
        usort($kept, static fn(array $left, array $right): int => ($handEdits[$left['sourceOrder']]['order'] ?? PHP_INT_MAX) <=> ($handEdits[$right['sourceOrder']]['order'] ?? PHP_INT_MAX));
        foreach ($kept as $index => $row) {
            $kept[$index]['position'] = self::label($kind, $index + 1);
        }

        return [...$kept, ...array_values(array_filter($rows, static fn(array $row): bool => $row['removed']))];
    }

    /**
     * Whether a track shows removed: the preset removes it and no hand edit keeps it, or a
     * hand edit removes it.
     *
     * @param HandEdit $hand
     */
    private static function removedWith(TrackCompiledStream $track, array $hand): bool
    {
        $keep = $hand['keep'] ?? null;

        return ($track->removed && $keep !== true) || $keep === false;
    }

    /**
     * @param array<string, string> $ruleNames The card label of each custom rule, by provenance id.
     * @param HandEdit $hand the hand edit of the track, if any
     * @param string $handPlace how a hand order places the track, one of the PLACED, MOVED, and HELD constants
     * @return ResultTrack
     */
    private function afterRow(TrackCompiledStream $track, string $position, array $ruleNames, array $hand = [], string $handPlace = self::PLACED_BY_PRESET): array
    {
        $source = $track->source;
        $removedByHand = ($hand['keep'] ?? null) === false;
        $keptByHand = $track->removed && ($hand['keep'] ?? null) === true;
        $removed = self::removedWith($track, $hand);
        $shown = !$removed && !$keptByHand;
        $title = $hand['title'] ?? ($shown ? $track->title : $source->title);
        $row = [
            'sourceOrder' => $source->streamOrder,
            'sourceKind' => $source->streamKind->value,
            'position' => $removed ? '–' : $position,
            // A language the preset leaves as it is shows the whole tag the file states, as Edit Tracks does.
            'language' => $this->languageCode($hand['language'] ?? ($shown && $track->language !== $source->language ? $track->language : $source->languageTag())),
            'name' => $title !== '' ? $title : $this->describe($source),
            'titled' => $title !== '',
            'badges' => [],
            'changed' => $removed,
            'removed' => $removed,
            'tip' => '',
        ];
        if ($removed) {
            $row['badges'][] = ['label' => 'Removed', 'tone' => BadgeTone::Danger];
            $row['tip'] = $removedByHand
                ? 'Removed by ' . self::HAND_EDIT . '.'
                : 'Removed by ' . $this->settingName($track->provenance['disposition'] ?? '', $ruleNames) . '.';

            return $row;
        }
        $row['badges'] = $this->badges($source, $this->shownFlag($track, 'default', $hand, $keptByHand), $this->shownFlag($track, 'forced', $hand, $keptByHand));
        $names = $this->changedBy($track, $ruleNames, $hand, $keptByHand, $handPlace);
        if ($names !== []) {
            $row['changed'] = true;
            $row['tip'] = 'Changed by ' . ListWords::joined($names) . '.';
        }
        if ($handPlace === self::HELD_BY_HAND && !$keptByHand && isset($track->provenance['order'])) {
            $row['tip'] = trim('Kept in its place by ' . self::HAND_EDIT . '. Without it, ' . $this->settingName($track->provenance['order'], $ruleNames)
                . ' moves this track. ' . $row['tip']);
        }
        if ($keptByHand) {
            $row['tip'] = trim('Kept by ' . self::HAND_EDIT . '. Without it, ' . $this->settingName($track->provenance['disposition'] ?? '', $ruleNames)
                . ' removes this track. ' . $row['tip']);
        }

        return $row;
    }

    /**
     * Whether a flag shows on: its hand decision, else what the preset gives it, else its
     * state in the file for a track the preset removes.
     *
     * @param HandEdit $hand
     */
    private function shownFlag(TrackCompiledStream $track, string $flag, array $hand, bool $keptByHand): bool
    {
        return match ($hand['flags'][$flag] ?? null) {
            'on' => true,
            'off' => false,
            'leave' => $track->source->flag($flag)->value() === true,
            default => ($keptByHand ? $track->source->flag($flag)->value() : $track->projectedFlag($flag)) === true,
        };
    }

    /** @return ResultTrack */
    private function beforeRow(TrackSnapshot $track, string $position): array
    {
        return [
            'sourceOrder' => $track->streamOrder,
            'sourceKind' => $track->streamKind->value,
            'position' => $position,
            'language' => $this->languageCode($track->languageTag()),
            'name' => $track->title !== '' ? $track->title : $this->describe($track),
            'titled' => $track->title !== '',
            'badges' => $this->badges($track, $track->flag('default')->value() === true, $track->flag('forced')->value() === true),
            'changed' => false,
            'removed' => false,
            'tip' => '',
        ];
    }

    /**
     * The settings and rules that changed a kept track, in the order the engine applies
     * them, and a hand edit where one sets the value or a hand order moves the track. A
     * property counts only where its value differs from the source. A track kept by hand has
     * nothing from the preset, and the preset's Order counts only where the track keeps the
     * place it gives.
     *
     * @param array<string, string> $ruleNames
     * @param HandEdit $hand
     * @return list<string>
     */
    private function changedBy(TrackCompiledStream $track, array $ruleNames, array $hand = [], bool $keptByHand = false, string $handPlace = self::PLACED_BY_PRESET): array
    {
        $source = $track->source;
        $provenance = $keptByHand ? [] : $track->provenance;
        $names = [];
        if (isset($hand['language'])) {
            if (!self::sameLanguage($hand['language'], $source->language)) {
                $names[] = self::HAND_EDIT;
            }
        } elseif (isset($provenance['language']) && $track->language !== $source->language) {
            $names[] = $this->settingName($provenance['language'], $ruleNames);
        }
        if ($handPlace === self::MOVED_BY_HAND) {
            $names[] = self::HAND_EDIT;
        } elseif ($handPlace === self::PLACED_BY_PRESET && isset($provenance['order'])) {
            $names[] = $this->settingName($provenance['order'], $ruleNames);
        }
        foreach (array_keys($track->flags) as $flag) {
            if (isset($hand['flags'][$flag])) {
                if ($this->shownFlag($track, $flag, $hand, $keptByHand) !== ($source->flag($flag)->value() === true)) {
                    $names[] = self::HAND_EDIT;
                }
            } elseif (!$keptByHand && $track->projectedFlag($flag) !== $source->flag($flag)->value()) {
                $names[] = $this->settingName($provenance['flag.' . $flag] ?? '', $ruleNames);
            }
        }
        if (isset($hand['title'])) {
            if ($hand['title'] !== $source->title) {
                $names[] = self::HAND_EDIT;
            }
        } elseif (!$keptByHand && $track->title !== $source->title) {
            $names[] = $this->settingName($provenance['base_title'] ?? '', $ruleNames);
        }

        return array_values(array_unique($names));
    }

    /**
     * Whether a hand language is the track's own: the same tag, or no language on both sides,
     * because Edit Tracks holds a track with no language as an empty language and the file
     * states it as und, and Apply writes no language then.
     */
    private static function sameLanguage(string $hand, string $source): bool
    {
        $none = static fn(string $language): bool => in_array(strtolower(trim($language)), ['', 'und'], true);

        return $hand === $source || ($none($hand) && $none($source));
    }

    /**
     * The label of the setting a provenance id such as `audio.keep.remove_sdh` names, or the
     * card label of a custom rule, as `Rule 2`. A title transform records no provenance, so a
     * title changed with none is a custom rule's.
     *
     * @param array<string, string> $ruleNames
     */
    private function settingName(string $provenanceId, array $ruleNames): string
    {
        if (isset($ruleNames[$provenanceId])) {
            return $ruleNames[$provenanceId];
        }
        $setting = substr($provenanceId, (int) strpos($provenanceId, '.') + 1);

        return self::SETTING_NAMES[$setting] ?? 'a custom rule';
    }

    /** @return list<ResultBadge> */
    private function badges(TrackSnapshot $track, bool $default, bool $forced): array
    {
        $badges = [];
        if ($default) {
            $badges[] = ['label' => 'Default', 'tone' => BadgeTone::Accent];
        }
        if ($forced) {
            $badges[] = ['label' => 'Forced', 'tone' => BadgeTone::Warning];
        }
        if ($track->streamKind === StreamKind::Text && $this->roleDetector->isSdh($track)) {
            $badges[] = ['label' => 'SDH', 'tone' => BadgeTone::Neutral];
        }
        if ($this->roleDetector->isCommentary($track)) {
            $badges[] = ['label' => 'Commentary', 'tone' => BadgeTone::Neutral];
        }

        return $badges;
    }

    /**
     * The two-letter code of a language tag, the whole tag when it states a region or a script,
     * such as pt-BR, the tag itself when it has no code, or `und`.
     */
    private function languageCode(string $language): string
    {
        $regional = $this->languageNormalizer->regionalTag($language);
        if ($regional !== null) {
            return self::bcp47Casing($regional);
        }
        $code = $this->languageNormalizer->normalize($language);
        if ($code !== null) {
            return $code;
        }

        return trim($language) === '' ? 'und' : strtolower(trim($language));
    }

    /**
     * A lowercase tag cased as BCP 47 writes it, the language lowercase, a script capitalized,
     * and a region of two letters uppercase, so `pt-br` reads pt-BR, `zh-hant` reads zh-Hant, and
     * `es-419` stays as it is.
     */
    private static function bcp47Casing(string $tag): string
    {
        $subtags = explode('-', $tag);
        foreach ($subtags as $index => $subtag) {
            if ($index > 0) {
                $subtags[$index] = match (strlen($subtag)) {
                    2       => strtoupper($subtag),
                    4       => ucfirst($subtag),
                    default => $subtag,
                };
            }
        }

        return implode('-', $subtags);
    }

    /** What an untitled track is, such as `HEVC 1080p` or `AAC 2.0`. */
    private function describe(TrackSnapshot $track): string
    {
        $parts = [TrackTitleDisplay::codec(
            $track->format,
            $track->formatProfile,
            $track->streamKind === StreamKind::Audio ? $track->formatCommercial : null,
            $track->streamKind === StreamKind::Audio ? $track->codecId : null,
        )];
        $parts[] = match ($track->streamKind) {
            StreamKind::Video => $track->height !== null && $track->height > 0 ? $track->height . 'p' : '',
            StreamKind::Audio => TrackTitleDisplay::channelSummary($track->channels),
            StreamKind::Text => '',
        };
        $description = trim(implode(' ', $parts));

        return $description === '' ? 'Untitled' : $description;
    }

    /** @param list<ResultTrack> $after */
    private function summary(array $after, int $changed): string
    {
        $removed = count(array_filter($after, static fn(array $row): bool => $row['removed']));
        $kept = count($after) - $removed;

        return match (true) {
            $changed === 0 => 'Unchanged',
            $removed === 0 => 'All kept',
            $kept === 0 => 'All removed',
            default => $kept . ' kept, ' . $removed . ' removed',
        };
    }

    /** @return list<string> */
    private function foot(TrackCompilationPreview $preview, bool $skipped, bool $blank, int $changed, int $total): array
    {
        if ($blank) {
            return [];
        }
        if ($skipped) {
            return ['Nothing in this file changes, and the run lists it as skipped.'];
        }
        $foot = [$changed === 0
            ? 'This preset changes nothing in this file.'
            : sprintf(
                'Changes %s of %s tracks. Hover or focus a track to see which settings changed it.',
                CountFormatter::format($changed),
                CountFormatter::format($total),
            )];
        foreach ($preview->notes as $note) {
            if ($note->code === TrackCompilationNoteCode::NoneMatchedKeptAll) {
                $foot[] = NameMark::fromStars('With *Skip the File*, this file would be left as it is and listed as skipped.');
                break;
            }
        }

        return $foot;
    }

    private function isBlank(TrackRecipeV2 $recipe): bool
    {
        return $recipe->customRules === []
            && $recipe->video->changedCount() + $recipe->audio->changedCount() + $recipe->text->changedCount() === 0;
    }
}
