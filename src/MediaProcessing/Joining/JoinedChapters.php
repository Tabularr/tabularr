<?php

declare(strict_types=1);

namespace App\MediaProcessing\Joining;

/**
 * Builds the joined file's chapters from each part's own, as Matroska chapter XML.
 *
 * Each part's chapters move to where the part's own file starts, and a part with no chapter at its start
 * gets `Part N` on its first picture, which comes later in a part whose video starts after its sound. mkvmerge's own append is not used for this, because it writes `Part N`
 * beside a chapter at the same moment and drops a chapter whose UID an earlier part has.
 */
final class JoinedChapters
{
    /** A chapter this close to a part's start marks the start, in nanoseconds. */
    private const int AT_START = 1_000_000_000;

    private const int NANOSECONDS = 1_000_000_000;

    /**
     * The chapters of a Matroska chapter XML, from its default edition, or its first.
     *
     * @return list<PartChapter>
     */
    public static function fromXml(string $xml): array
    {
        if (preg_match_all('~<EditionEntry>(.*?)</EditionEntry>~s', $xml, $editions) < 1) {
            return [];
        }
        $edition = $editions[1][0];
        foreach ($editions[1] as $candidate) {
            if (preg_match('~<EditionFlagDefault>1</EditionFlagDefault>~', $candidate) === 1) {
                $edition = $candidate;
                break;
            }
        }

        $chapters = [];
        foreach (self::topLevelAtoms($edition) as $atom) {
            if (preg_match('~<ChapterTimeStart>([^<]*)</ChapterTimeStart>~', $atom, $start) !== 1) {
                continue;
            }
            $chapters[] = new PartChapter(self::nanoseconds($start[1]), $atom);
        }

        return $chapters;
    }

    /**
     * The chapters a container other than Matroska names by start and title alone.
     *
     * @param list<array{start: float, title: string}> $named
     * @return list<PartChapter>
     */
    public static function fromNames(array $named): array
    {
        $chapters = [];
        foreach ($named as $chapter) {
            $start = (int) round($chapter['start'] * self::NANOSECONDS);
            $chapters[] = new PartChapter($start, self::atom($start, $chapter['title'], 'und'));
        }

        return $chapters;
    }

    /**
     * The starts an appended file's generated chapters give, in seconds and ascending.
     *
     * @return list<float>
     */
    public static function startsIn(string $xml): array
    {
        $starts = array_map(static fn(PartChapter $chapter): float => $chapter->start / self::NANOSECONDS, self::fromXml($xml));
        sort($starts);

        return $starts;
    }

    /**
     * The joined file's chapter XML.
     *
     * @param list<list<PartChapter>> $chaptersByPart In part order.
     * @param list<float> $starts Where each part's own file starts in the joined file, in seconds.
     * @param list<float>|null $pictures Where the first picture of each part is, in seconds, or null where that is `$starts`.
     */
    public static function xml(array $chaptersByPart, array $starts, ?array $pictures = null): string
    {
        $atoms = '';
        foreach ($starts as $index => $startSeconds) {
            $start = $index === 0 ? 0 : (int) round($startSeconds * self::NANOSECONDS);
            $end = isset($starts[$index + 1]) ? (int) round($starts[$index + 1] * self::NANOSECONDS) : PHP_INT_MAX;
            $own = array_values(array_filter(
                $chaptersByPart[$index] ?? [],
                static fn(PartChapter $chapter): bool => $start + $chapter->start < $end,
            ));
            usort($own, static fn(PartChapter $a, PartChapter $b): int => $a->start <=> $b->start);
            $picture = $index === 0 ? 0 : max($start, (int) round(($pictures[$index] ?? $startSeconds) * self::NANOSECONDS));
            if ($own === [] || $own[0]->start > max(self::AT_START, $picture - $start)) {
                $atoms .= self::atom($picture, 'Part ' . ($index + 1), 'eng');
            }
            foreach ($own as $chapter) {
                $atoms .= self::shifted($chapter->atom, $start);
            }
        }

        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<Chapters>\n<EditionEntry>\n" . $atoms . "</EditionEntry>\n</Chapters>\n";
    }

    /**
     * The chapter XML `$xml` of a joined file with every chapter time moved by `$moved`, which takes
     * a time in seconds from the start of the file before a trim and gives where it is after, as
     * {@see JoinedParts::outputTime()} does. Every edition and nested chapter moves.
     *
     * @param \Closure(float): float $moved
     */
    public static function moved(string $xml, \Closure $moved): string
    {
        return (string) preg_replace_callback(
            '~<(ChapterTimeStart|ChapterTimeEnd)>([^<]*)</\1>~',
            static fn(array $match): string => '<' . $match[1] . '>'
                . self::time((int) round($moved(self::nanoseconds($match[2]) / self::NANOSECONDS) * self::NANOSECONDS)) . '</' . $match[1] . '>',
            $xml,
        );
    }

    private static function atom(int $start, string $title, string $language): string
    {
        return '<ChapterAtom><ChapterTimeStart>' . self::time($start) . '</ChapterTimeStart><ChapterDisplay><ChapterString>'
            . htmlspecialchars($title, ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8') . '</ChapterString><ChapterLanguage>' . $language
            . "</ChapterLanguage></ChapterDisplay></ChapterAtom>\n";
    }

    /**
     * The chapters `$seconds` earlier, which counts them from the start of a part whose own times start
     * that late. One before the start stands at it.
     *
     * @param list<PartChapter> $chapters
     * @return list<PartChapter>
     */
    public static function earlier(array $chapters, float $seconds): array
    {
        $by = (int) round($seconds * self::NANOSECONDS);

        return $by === 0 ? $chapters : array_map(
            static fn(PartChapter $chapter): PartChapter => new PartChapter(max(0, $chapter->start - $by), self::shifted($chapter->atom, -$by)),
            $chapters,
        );
    }

    /** The atom moved later by `$by`, nested atoms too, without the UIDs that could repeat across parts. */
    private static function shifted(string $atom, int $by): string
    {
        $atom = (string) preg_replace('~\s*<(ChapterUID|ChapterSegmentUID|ChapterSegmentEditionUID)\b[^>]*>[^<]*</\1>~', '', $atom);

        return preg_replace_callback(
            '~<(ChapterTimeStart|ChapterTimeEnd)>([^<]*)</\1>~',
            static fn(array $match): string => '<' . $match[1] . '>' . self::time(max(0, self::nanoseconds($match[2]) + $by)) . '</' . $match[1] . '>',
            $atom,
        ) . "\n";
    }

    /**
     * The atoms directly under an edition, each with the atoms nested in it.
     *
     * @return list<string>
     */
    private static function topLevelAtoms(string $edition): array
    {
        $atoms = [];
        $open = '';
        $depth = 0;
        foreach (preg_split('~(</?ChapterAtom>)~', $edition, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $token) {
            if ($token === '<ChapterAtom>') {
                $depth++;
            }
            if ($depth > 0) {
                $open .= $token;
            }
            if ($token === '</ChapterAtom>' && $depth > 0) {
                $depth--;
                if ($depth === 0) {
                    $atoms[] = $open;
                    $open = '';
                }
            }
        }

        return $atoms;
    }

    /** A Matroska time, `HH:MM:SS.nnnnnnnnn`, in nanoseconds. */
    private static function nanoseconds(string $time): int
    {
        if (preg_match('/^\s*(\d+):(\d{1,2}):(\d{1,2})(?:\.(\d{1,9}))?\s*$/', $time, $match) !== 1) {
            return 0;
        }
        $seconds = ((int) $match[1] * 60 + (int) $match[2]) * 60 + (int) $match[3];

        return $seconds * self::NANOSECONDS + (int) str_pad($match[4] ?? '', 9, '0');
    }

    private static function time(int $nanoseconds): string
    {
        $seconds = intdiv($nanoseconds, self::NANOSECONDS);

        return sprintf(
            '%02d:%02d:%02d.%09d',
            intdiv($seconds, 3600),
            intdiv($seconds, 60) % 60,
            $seconds % 60,
            $nanoseconds % self::NANOSECONDS,
        );
    }
}
