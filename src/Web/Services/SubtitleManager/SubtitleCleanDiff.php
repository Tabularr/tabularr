<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\Web\Presenters\Diff\CueDiff;
use App\Web\Presenters\Diff\CueDiffBuilder;
use App\Web\Presenters\Diff\CueDiffChoice;
use App\Web\Presenters\Diff\CueDiffEdit;
use App\Web\Presenters\Diff\CueDiffTeach;
use App\Web\Presenters\Diff\CueDiffGroup;

/**
 * Pairs a Clean preview's cues for the shared diff: every source cue in file order, with what
 * the cleaner did to it and the cue it became.
 *
 * The cleaner removes cues and the formatter may sort the rest by start time, so a kept cue
 * is paired with the After cue that starts at the same millisecond, in order. A cue the
 * cleaner flagged carries its kind, its reason and the Keep or Remove choice it can take. A cue
 * a person edited is Edited, with Undo, which gives it back to the cleaner. Every cue whose
 * identity no other cue shares can be edited, a removed one too, from the text its After side
 * shows, or from its own when the cleaner removed it. A cue the cleaner removed, or one the
 * person kept, offers Always Keep, which adds its text to Strings to Keep, and a cue the person
 * removed offers Always Remove, which adds it to Strings to Remove, unless the list holds it.
 */
final class SubtitleCleanDiff
{
    /** How many milliseconds apart a cue and its formatted copy may start. */
    private const int START_TOLERANCE_MS = 1;

    /**
     * @param list<array{identity: string, originalIndex: int, kind: string, score: int, reason: string, corrected: string}> $changes
     * @param array<string, 'keep'|'remove'> $choices the Keep and Remove choices the preview ran with
     * @param array<string, string> $edits the text a person wrote for a cue, which the preview ran with
     * @param SubtitleCleaningOptions|null $strings the options whose Strings to Keep and Strings to Remove the preview ran with
     * @param string $extension the subtitle's extension, which says how the strings read a cue
     */
    public static function rows(CueList $before, CueList $after, array $changes, bool $wouldWrite, array $choices, int $purgeThreshold, array $edits = [], ?SubtitleCleaningOptions $strings = null, string $extension = 'srt'): CueDiff
    {
        $pending = [];
        foreach ($changes as $change) {
            $pending[$change['identity']][] = $change;
        }
        $identities = [];
        foreach ($before->cues as $cue) {
            $identity = self::identity($cue);
            $identities[$identity] = ($identities[$identity] ?? 0) + 1;
        }

        $kinds = [];
        $groups = [];
        foreach ($before->cues as $pos => $cue) {
            $identity = self::identity($cue);
            $change = isset($pending[$identity]) && $pending[$identity] !== [] ? array_shift($pending[$identity]) : null;
            $kind = $change['kind'] ?? '';
            $kinds[$pos] = $kind;
            $unique = $identities[$identity] === 1;
            if (isset($edits[$identity])) {
                $groups[$pos] = [
                    'kind' => SubtitleDiffKinds::EDITED,
                    'label' => '',
                    'reason' => '',
                    'choice' => new CueDiffChoice($identity, CueDiffChoice::UNDO, true, CueDiffChoice::EDIT),
                    'identity' => $identity,
                    'unique' => $unique,
                    'teach' => null,
                ];
                continue;
            }
            $choice = $choices[$identity] ?? '';
            $offer = self::offer($kind, $choice, $unique);
            $groups[$pos] = [
                'kind' => $kind,
                'label' => match ($choice) {
                    'keep' => 'Kept',
                    'remove' => 'Removed',
                    default => '',
                },
                'reason' => $change === null ? '' : self::reason($change, $purgeThreshold),
                'choice' => $offer === '' && $choice === '' ? null : new CueDiffChoice($identity, $offer, $choice !== ''),
                'identity' => $identity,
                'unique' => $unique,
                'teach' => $unique ? self::teach($cue, $kind, $choice, $strings, $extension) : null,
            ];
        }
        $paired = $wouldWrite ? self::pair($before, $after, $kinds) : [];

        $out = [];
        foreach ($groups as $pos => $group) {
            $afterOffset = $wouldWrite ? ($paired[$pos] ?? null) : ($group['kind'] === 'removed' ? null : $pos);
            $shown = $afterOffset === null ? $before->cues[$pos] : (($wouldWrite ? $after : $before)->cues[$afterOffset] ?? $before->cues[$pos]);
            $out[] = new CueDiffGroup(
                before: [$pos],
                after: $afterOffset === null ? [] : [$afterOffset],
                kinds: $group['kind'] === '' ? [] : [$group['kind']],
                label: $group['label'],
                reason: $group['reason'],
                choice: $group['choice'],
                teach: $group['teach'],
                edit: $group['unique'] ? new CueDiffEdit($group['identity'], $edits[$group['identity']] ?? self::editable($shown->markup), isset($edits[$group['identity']])) : null,
            );
        }

        return CueDiffBuilder::build($before, $wouldWrite ? $after : $before, $out, SubtitleDiffKinds::clean());
    }

    /**
     * The After cue each kept source cue became, by the source cue's position.
     *
     * @param array<int, string> $kinds
     * @return array<int, int>
     */
    private static function pair(CueList $before, CueList $after, array $kinds): array
    {
        $byStart = [];
        foreach ($before->cues as $pos => $cue) {
            if ($kinds[$pos] !== 'removed') {
                $byStart[$cue->startMs][] = $pos;
            }
        }
        $paired = [];
        foreach ($after->cues as $offset => $cue) {
            foreach ([0, -self::START_TOLERANCE_MS, self::START_TOLERANCE_MS] as $shift) {
                $start = $cue->startMs + $shift;
                if (($byStart[$start] ?? []) !== []) {
                    $paired[array_shift($byStart[$start])] = $offset;
                    break;
                }
            }
        }

        return $paired;
    }

    /**
     * The list a cue's text may go to: Strings to Keep for a cue the cleaner removed or the person
     * kept, and Strings to Remove for a cue the person removed, unless the list already holds it.
     */
    private static function teach(Cue $cue, string $kind, string $choice, ?SubtitleCleaningOptions $strings, string $extension): ?CueDiffTeach
    {
        $text = SubtitleCleaningOptions::textForStrings($cue->markup, $extension);
        if ($text === '') {
            return null;
        }
        $keep = $choice === 'keep' || ($choice === '' && $kind === 'removed');

        return match (true) {
            $keep && !($strings?->keeps($text) ?? false) => new CueDiffTeach(SubtitleCleaningOptions::STRINGS_TO_KEEP, $text),
            $choice === 'remove' && !($strings?->removes($text) ?? false) => new CueDiffTeach(SubtitleCleaningOptions::STRINGS_TO_REMOVE, $text),
            default => null,
        };
    }

    /** A cue's text as a person edits it, each line on a line of its own. */
    public static function editable(string $markup): string
    {
        return str_replace(['\\N', '\\n', "\r\n"], "\n", $markup);
    }

    /** The identity `CleanCueIdentity` gives the line this cue was read from. */
    public static function identity(Cue $cue): string
    {
        return $cue->startMs . ':' . hash('sha256', $cue->markup);
    }

    /**
     * The row's reason, with the score of a scored decision and the corrections of a flagged
     * cue that stays.
     *
     * @param array{kind: string, score: int, reason: string, corrected: string} $change
     */
    private static function reason(array $change, int $purgeThreshold): string
    {
        $scored = in_array($change['kind'], ['removed', 'trimmed', 'warning'], true)
            && !in_array($change['reason'], ['Kept by choice.', 'Removed by choice.', 'The cue is next to an ad.'], true);
        $reason = $scored
            ? $change['reason'] . ' Score ' . $change['score'] . ' against a threshold of ' . $purgeThreshold . '.'
            : $change['reason'];

        return $change['kind'] === 'corrected' || $change['corrected'] === '' ? $reason : $reason . ' ' . $change['corrected'];
    }

    /**
     * The choice a row offers: Keep on a removed cue, Remove on a flagged or trimmed one, which
     * removes the trimmed cue's line of dialogue too, Undo on a
     * choice already made. A cue whose identity another cue shares takes none, because the
     * cleaner refuses a choice that names two cues. A cue the keep list protects takes none.
     *
     * @return ''|'keep'|'remove'|'undo'
     */
    private static function offer(string $kind, string $choice, bool $unique): string
    {
        if (!$unique) {
            return '';
        }

        return match (true) {
            $choice !== '' => CueDiffChoice::UNDO,
            $kind === 'removed' => CueDiffChoice::KEEP,
            in_array($kind, ['trimmed', 'warning', 'always_warn'], true) => CueDiffChoice::REMOVE,
            default => '',
        };
    }
}
