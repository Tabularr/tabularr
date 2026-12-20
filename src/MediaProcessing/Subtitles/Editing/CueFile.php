<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Editing;

use App\MediaProcessing\Subtitles\Cleaning\CleanCueIdentity;
use App\MediaProcessing\Subtitles\Cues\EditedCue;

/**
 * An SRT, WebVTT, ASS, or SSA file as its cues and what stands between them, so a person's cue list is
 * written back with every line they did not change as it was.
 *
 * A cue the person changed keeps its own lines with only its times and its text new, in its place.
 * A cue they inserted, and the second half of a cue they split, start from the lines of the cue
 * they come from, which gives them its settings or its style, without its identifier. They go after
 * the last cue that starts before them, and so does a cue moved past another one in a format that
 * keeps its cues in the order they start. A file whose cues carry numbers is numbered again from 1
 * when it no longer holds the same cues in the same order.
 */
final readonly class CueFile
{
    /**
     * @param list<CueFilePiece> $pieces
     * @param array<string, int> $keys The place of each cue's piece, by the cue's key.
     */
    private function __construct(
        private array $pieces,
        private array $keys,
        private string $lineEnding,
    ) {}

    /**
     * The file read from its UTF-8 text with the line endings it has, the most common of which is
     * `$lineEnding`, or null when the text cannot be read to its end.
     */
    public static function of(string $text, CueFileFormat $format, string $lineEnding): ?self
    {
        $pieces = [];
        $keys = [];
        $seen = [];
        foreach ($format->pieces($text, $lineEnding) as $place => $piece) {
            if ($piece === null) {
                return null;
            }
            $pieces[] = $piece;
            if ($piece->cue !== null) {
                $keys[self::key($piece->cue, $seen)] = $place;
            }
        }

        return new self($pieces, $keys, $lineEnding);
    }

    /**
     * The cues of a file's UTF-8 text by their keys, in the file's order, without the parts of their
     * lines, or null when the text cannot be read to its end.
     *
     * @return array<string, CueFileCue>|null
     */
    public static function cues(string $text, CueFileFormat $format): ?array
    {
        $cues = $seen = [];
        foreach ($format->pieces($text, "\n") as $piece) {
            if ($piece === null) {
                return null;
            }
            if ($piece->cue !== null) {
                $cues[self::key($piece->cue, $seen)] = $piece->cue->withoutParts();
            }
        }

        return $cues;
    }

    /**
     * The key of a file's next cue, which tells two cues with one start and one text apart by their count.
     *
     * @param array<string, int> $seen How many cues of each identity came before.
     */
    private static function key(CueFileCue $cue, array &$seen): string
    {
        $identity = CleanCueIdentity::of($cue->startMs, $cue->text);
        $seen[$identity] = ($seen[$identity] ?? 0) + 1;

        return $seen[$identity] === 1 ? $identity : $identity . '#' . $seen[$identity];
    }

    /**
     * The file's text with the person's cues, which come from its own cues or from none, in the
     * format it was read in.
     *
     * @param list<EditedCue> $edited
     */
    public function with(array $edited, CueFileFormat $format): string
    {
        usort($edited, static fn(EditedCue $a, EditedCue $b): int => $a->startMs <=> $b->startMs);
        $previous = $this->firstShown();
        /** @var array<int, array{CueFilePiece, int, bool}> $placed Each kept cue's piece, start, and whether the person moved it. */
        $placed = [];
        /** @var list<array{CueFilePiece, int}> $pending */
        $pending = [];
        foreach ($edited as $cue) {
            $place = $cue->from === '' ? $previous : ($this->keys[$cue->from] ?? null);
            $source = $place === null ? null : $this->pieces[$place]->cue;
            if ($place === null || $source === null) {
                continue;
            }
            if ($cue->from === '' || isset($placed[$place])) {
                $pending[] = [$this->written($format, $source, $cue, $cue->from === ''), $cue->startMs];
            } else {
                $isSame = $cue->startMs === $source->startMs && $cue->endMs === $source->endMs && $cue->text === $source->text;
                $placed[$place] = [$isSame ? $this->pieces[$place] : $this->written($format, $source, $cue, false, true), $cue->startMs, $cue->startMs !== $source->startMs];
            }
            if ($source->isShown) {
                $previous = $place;
            }
        }
        if ($format->keepsStartOrder()) {
            [$placed, $moved] = self::inStartOrder($placed);
            array_push($pending, ...$moved);
        }

        return $this->joined($format, $placed, $pending);
    }

    /** The place of the first cue a player shows, which a cue inserted above every other starts from. */
    private function firstShown(): ?int
    {
        foreach ($this->keys as $place) {
            if ($this->pieces[$place]->cue?->isShown === true) {
                return $place;
            }
        }

        return array_first($this->keys);
    }

    /** The lines of `$source` with the person's times and text, and without its identifier unless they stand in its place. */
    private function written(CueFileFormat $format, CueFileCue $source, EditedCue $cue, bool $inserted, bool $inPlace = false): CueFilePiece
    {
        $parts = $source->parts;
        if ($cue->startMs !== $source->startMs) {
            $parts[$source->startAt] = $format->time($cue->startMs, $parts[$source->startAt]);
        }
        if ($cue->endMs !== $source->endMs) {
            $parts[$source->endAt] = $format->time($cue->endMs, $parts[$source->endAt]);
        }
        if ($inserted || $cue->text !== $source->text) {
            $parts[$source->textAt] = $format->text($cue->text, $inserted ? null : $source, $this->lineEnding);
            if ($source->parts[$source->textAt] === '' && $parts[$source->textAt] !== '' && $format->gap($this->lineEnding) !== '') {
                // The text gets a line of its own, so the empty line after a cue without one still parts it from the next.
                $hasLine = self::endsLine(implode('', array_slice($parts, 0, $source->textAt)));
                $parts[$source->textAt] = $hasLine ? $parts[$source->textAt] . $this->lineEnding : $this->lineEnding . $parts[$source->textAt];
            }
        }
        if (!$inPlace && $source->nameAt !== null) {
            $parts[$source->nameAt] = '';
        }

        return new CueFilePiece(implode('', $parts), '', new CueFileCue(
            $cue->startMs,
            $cue->endMs,
            $cue->text,
            array_values($parts),
            $source->startAt,
            $source->endAt,
            $source->textAt,
            $source->nameAt,
            $source->isShown,
        ));
    }

    /**
     * The cues that stay in their place, and those the person moved past another cue, which go to
     * the place their start gives them.
     *
     * @param array<int, array{CueFilePiece, int, bool}> $placed
     * @return array{array<int, array{CueFilePiece, int, bool}>, list<array{CueFilePiece, int}>}
     */
    private static function inStartOrder(array $placed): array
    {
        ksort($placed);
        $soonestAfter = [];
        $soonest = PHP_INT_MAX;
        foreach (array_reverse($placed, true) as $place => [, $startMs]) {
            $soonestAfter[$place] = $soonest;
            $soonest = min($soonest, $startMs);
        }
        $latest = PHP_INT_MIN;
        $moved = [];
        foreach ($placed as $place => [$piece, $startMs, $isMoved]) {
            if ($isMoved && ($startMs < $latest || $startMs > $soonestAfter[$place])) {
                $moved[] = [$piece, $startMs];
                unset($placed[$place]);
                continue;
            }
            $latest = max($latest, $startMs);
        }

        return [$placed, $moved];
    }

    /**
     * The text of the file: what stands between the cues, the cues that kept their place, and the
     * others, each after the last kept cue that starts no later than it, or before the first.
     *
     * @param array<int, array{CueFilePiece, int, bool}> $placed
     * @param list<array{CueFilePiece, int}> $pending
     */
    private function joined(CueFileFormat $format, array $placed, array $pending): string
    {
        ksort($placed);
        usort($pending, static fn(array $a, array $b): int => $a[1] <=> $b[1]);
        $kept = array_keys($placed);
        $before = $kept[0] ?? array_first($this->keys) ?? count($this->pieces);
        $after = $beforeFirst = [];
        $at = count($kept) - 1;
        foreach (array_reverse($pending) as [$piece, $startMs]) {
            while ($at >= 0 && $placed[$kept[$at]][1] > $startMs) {
                $at--;
            }
            if ($at < 0) {
                array_unshift($beforeFirst, $piece);
            } else {
                $after[$kept[$at]] = [$piece, ...($after[$kept[$at]] ?? [])];
            }
        }

        /** @var list<array{CueFilePiece, ?int}> $order */
        $order = [];
        foreach ([...$this->pieces, null] as $place => $piece) {
            if ($place === $before) {
                foreach ($beforeFirst as $new) {
                    $order[] = [$new, null];
                }
            }
            if ($piece === null) {
                break;
            }
            $own = $piece->cue === null ? $piece : ($placed[$place][0] ?? null);
            if ($own !== null) {
                $order[] = [new CueFilePiece($own->text, $piece->gap, $own->cue), $place];
            }
            foreach ($after[$place] ?? [] as $new) {
                $order[] = [$new, null];
            }
        }

        return $this->text($format, $this->numbered($format, $order));
    }

    /**
     * The same pieces with each cue numbered from 1, where the file numbers its cues and no longer
     * holds the same ones in the same order, or where it numbers none and a cue ends with a line of
     * digits, which a reader would take for the number of the next cue.
     *
     * @param list<array{CueFilePiece, ?int}> $order
     * @return list<array{CueFilePiece, ?int}>
     */
    private function numbered(CueFileFormat $format, array $order): array
    {
        $cues = array_filter($order, static fn(array $entry): bool => $entry[0]->cue !== null);
        $isNumbered = array_any($this->pieces, static fn(CueFilePiece $piece): bool => $piece->cue?->nameAt !== null && $piece->cue->parts[$piece->cue->nameAt] !== '');
        $needsNumbers = $isNumbered
            ? array_column($cues, 1) !== array_values($this->keys)
            : array_any($cues, static fn(array $entry): bool => preg_match('/(?:\A|\n)\s*\d+\s*\z/', $entry[0]->cue->text ?? '') === 1);
        if (!$needsNumbers || $format->number(1, $this->lineEnding) === null) {
            return $order;
        }
        $number = 0;
        foreach ($cues as $index => [$piece, $place]) {
            $cue = $piece->cue;
            if ($cue === null || $cue->nameAt === null) {
                continue;
            }
            $parts = $cue->parts;
            $parts[$cue->nameAt] = (string) $format->number(++$number, $this->lineEnding);
            $order[$index] = [new CueFilePiece(implode('', $parts), $piece->gap, $cue), $place];
        }

        return $order;
    }

    /**
     * The pieces' text with a line ending and a gap wherever two pieces meet that did not meet in
     * the file, and with the end the file had.
     *
     * @param list<array{CueFilePiece, ?int}> $order
     */
    private function text(CueFileFormat $format, array $order): string
    {
        $text = '';
        $last = count($order) - 1;
        foreach ($order as $index => [$piece, $place]) {
            $text .= $piece->text;
            if ($index === $last) {
                break;
            }
            $next = $order[$index + 1][1];
            if ($place !== null && $next === $place + 1) {
                $text .= $piece->gap;
                continue;
            }
            $text .= self::endsLine($piece->text) ? '' : $this->lineEnding;
            $text .= $piece->gap === '' ? $format->gap($this->lineEnding) : $piece->gap;
        }
        $end = array_last($this->pieces);
        if ($end === null || $last < 0 || $order[$last][1] === count($this->pieces) - 1) {
            return $text . ($end->gap ?? '');
        }
        $text = preg_replace('/(?:\r\n|\r|\n)\z/', '', $text) ?? $text;

        return $text . (self::endsLine($end->text) ? $this->lineEnding : '') . $end->gap;
    }

    private static function endsLine(string $text): bool
    {
        return $text === '' || str_ends_with($text, "\n") || str_ends_with($text, "\r");
    }
}
