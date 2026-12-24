<?php

declare(strict_types=1);

namespace Tests\Unit\Streaming;

use App\Streaming\MatroskaEditCheck;
use App\Streaming\MatroskaEditTrace;
use App\Streaming\MatroskaLayout;
use App\Streaming\MatroskaSegment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MatroskaBytes as Mkv;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * What a stopped edit, a finished one, and another program's work leave of a header is told apart. The states are those
 * mkvpropedit 92 leaves when it is killed at each of its writes, as a lab guest showed.
 */
final class MatroskaEditCheckTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $file;

    protected function setUp(): void
    {
        $this->file = $this->createTemporaryDirectory('matroska-edit-check') . '/My Movie.mkv';
    }

    /** @return iterable<string, array{list<array{string, string}>, list<array{string, string}>, MatroskaEditTrace}> */
    public static function states(): iterable
    {
        $file = self::parts();
        yield 'nothing was written' => [$file, $file, MatroskaEditTrace::Whole];
        yield 'the edit finished where the part stood' => [$file, self::with($file, 'info', Mkv::element(Mkv::INFO, Mkv::element("\x7B\xA9", 'a longer title'))), MatroskaEditTrace::Whole];
        $moved = self::moved($file, 'tracks');
        yield 'the edit finished and wrote the tracks at the end' => [$file, $moved, MatroskaEditTrace::Whole];
        yield 'the tracks are taken out' => [$file, self::without($file, 'tracks', self::namesOf($file)), MatroskaEditTrace::Torn];
        yield 'the title is taken out' => [$file, self::without($file, 'info', self::namesOf($file)), MatroskaEditTrace::Torn];
        yield 'the tags are taken out, and the SeekHead still names them' => [$file, self::without($file, 'tags', self::namesOf($file)), MatroskaEditTrace::Torn];
        yield 'the tracks are written, and the SeekHead still names their old place' => [$file, self::named($moved, self::namesOf($file)), MatroskaEditTrace::Torn];
        yield 'the tracks are written, and the SeekHead names them no longer' => [$file, self::named($moved, array_diff_key(self::namesOf($moved), [Mkv::TRACKS => 0])), MatroskaEditTrace::Torn];
        yield 'the SeekHead is taken out' => [$file, self::with($file, 'seek', Mkv::empty(180)), MatroskaEditTrace::Torn];
        yield 'the shorter SeekHead left the end of the longer one' => [$file, self::with($file, 'seek', substr(Mkv::seekHead(array_slice(self::namesOf($file), 0, 5)), 0, 138) . substr(self::part($file, 'seek'), 138)), MatroskaEditTrace::Torn];
        yield 'only the head of the tags was written' => [$file, self::with($file, 'tags', Mkv::TAGS . pack('N', 0x10000000 | 23) . str_repeat("\0", 23)), MatroskaEditTrace::Torn];
        yield 'the new tracks stand beside the old ones' => [$file, [...$file, ['tracks', self::part($file, 'tracks')]], MatroskaEditTrace::Torn];

        foreach (['tags' => 'the tags', 'chapters' => 'the chapters', 'attachments' => 'the attachments'] as $part => $words) {
            yield "another program took $words out" => [$file, self::gone($file, $part), MatroskaEditTrace::Whole];
        }
        yield 'another program took the attachments out while the tracks were gone' => [$file, self::without(self::gone($file, 'attachments'), 'tracks', self::namesOf(self::gone($file, 'attachments')) + self::namesOf($file)), MatroskaEditTrace::TornAndChangedSince];
        yield 'another program wrote a title while the tracks were gone' => [$file, self::with(self::without($file, 'tracks', self::namesOf($file)), 'info', Mkv::element(Mkv::INFO, Mkv::element("\x7B\xA9", 'My title'))), MatroskaEditTrace::TornAndChangedSince];
        yield 'another program took the tags out while the tracks were gone' => [$file, self::without(self::gone($file, 'tags'), 'tracks', self::namesOf(self::gone($file, 'tags')) + [Mkv::TRACKS => self::namesOf($file)[Mkv::TRACKS]]), MatroskaEditTrace::TornAndChangedSince];

        $plain = self::with($file, 'seek', Mkv::empty(180));
        yield 'no SeekHead: the edit finished and wrote one that names the tracks alone' => [$plain, self::with($plain, 'seek', Mkv::seekHead([Mkv::TRACKS => self::namesOf($file)[Mkv::TRACKS]])), MatroskaEditTrace::Whole];
        yield 'no SeekHead: the tracks are taken out' => [$plain, self::with($plain, 'tracks', Mkv::empty(strlen(self::part($plain, 'tracks')))), MatroskaEditTrace::Torn];
        yield 'no SeekHead: the tracks are written behind the picture, where a player does not look' => [$plain, self::with(self::moved($plain, 'tracks'), 'seek', Mkv::empty(180)), MatroskaEditTrace::Torn];
        yield 'no SeekHead: the tags are gone' => [$plain, self::with($plain, 'tags', Mkv::empty(strlen(self::part($plain, 'tags')))), MatroskaEditTrace::TagsGone];
        yield 'no SeekHead: another program took the chapters out' => [$plain, self::with($plain, 'chapters', Mkv::empty(strlen(self::part($plain, 'chapters')))), MatroskaEditTrace::Whole];

        yield 'no SeekHead: a part that is half written hides every part behind it' => [$plain, self::with($plain, 'tracks', Mkv::TRACKS . pack('N', 0x10000000 | 7) . str_repeat("\0", strlen(self::part($plain, 'tracks')) - 8)), MatroskaEditTrace::Torn];

        $wrong = self::named($file, [Mkv::CUES => 7] + self::namesOf($file));
        yield 'the SeekHead named a wrong place before the edit as well' => [$wrong, self::with($wrong, 'info', Mkv::element(Mkv::INFO, Mkv::element("\x7B\xA9", 'another  title'))), MatroskaEditTrace::Whole];
    }

    /**
     * @param list<array{string, string}> $before
     * @param list<array{string, string}> $after
     */
    #[DataProvider('states')]
    public function testAStoppedEditIsToldFromAFinishedOneAndFromAnotherProgramsWork(array $before, array $after, MatroskaEditTrace $trace): void
    {
        self::assertSame($trace, $this->traceOf($before, $after, $trace));
    }

    /** A part an edit moved leaves its old bytes in the empty space, which is no part of the file any more. */
    public function testWhatStandsInEmptySpaceIsNoPart(): void
    {
        $file = self::parts();
        $info = self::part($file, 'info');
        $covered = self::with($file, 'info', substr(Mkv::empty(strlen($info)), 0, 5) . substr($info, 5));

        self::assertSame(MatroskaEditTrace::Torn, $this->traceOf($file, $covered));
    }

    /** mkvpropedit writes the size of the Segment again when the file grew, and a kill can leave it at nothing. */
    public function testASegmentThatSaysItIsEmptyIsTorn(): void
    {
        $file = self::parts();
        file_put_contents($this->file, self::bytes($file));
        $layout = MatroskaLayout::read($this->file);
        self::assertNotNull($layout);
        file_put_contents($this->file, str_replace("\x01\xFF\xFF\xFF\xFF\xFF\xFF\xFF", "\x01\0\0\0\0\0\0\0", self::bytes($file)));

        self::assertSame(MatroskaEditTrace::Torn, MatroskaEditCheck::of($this->file, $layout, [MatroskaSegment::ID_TRACKS]));
    }

    public function testALayoutReadFromTheDiskAgainAnswersTheSame(): void
    {
        file_put_contents($this->file, self::bytes(self::parts()));
        $layout = MatroskaLayout::read($this->file);
        self::assertNotNull($layout);
        $stored = json_decode((string) json_encode($layout->toStored()), true);
        self::assertIsArray($stored);

        self::assertEquals($layout, MatroskaLayout::fromStored($stored));
    }

    /**
     * @param list<array{string, string}> $before
     * @param list<array{string, string}> $after
     */
    private function traceOf(array $before, array $after, ?MatroskaEditTrace $trace = null): MatroskaEditTrace
    {
        file_put_contents($this->file, self::bytes($before));
        $layout = MatroskaLayout::read($this->file);
        self::assertNotNull($layout);
        file_put_contents($this->file, self::bytes($after));

        // A stopped edit of the tracks, or of the part that the state is about.
        $writes = $trace === MatroskaEditTrace::TornAndChangedSince ? [MatroskaSegment::ID_TRACKS] : [MatroskaSegment::ID_INFO, MatroskaSegment::ID_TRACKS, MatroskaSegment::ID_TAGS];

        return MatroskaEditCheck::of($this->file, $layout, $writes);
    }

    /** @return list<array{string, string}> Each part of an MKV as mkvmerge lays it out, by a name. */
    private static function parts(): array
    {
        $file = [
            ['seek', Mkv::empty(180)],
            ['info', Mkv::element(Mkv::INFO, Mkv::element("\x7B\xA9", 'My Movie title'))],
            ['tracks', Mkv::element(Mkv::TRACKS, Mkv::track(1, 1) . Mkv::track(2, 2))],
            ['room', Mkv::empty(60)],
            ['attachments', Mkv::element(Mkv::ATTACHMENTS, Mkv::element("\x61\xA7", 'a font'))],
            ['chapters', Mkv::element(Mkv::CHAPTERS, Mkv::element("\x45\xB9", 'chapters'))],
            ['cluster', Mkv::cluster(0, str_repeat('picture', 200))],
            ['cues', Mkv::element(Mkv::CUES, Mkv::element("\xBB", 'cue'))],
            ['tags', Mkv::element(Mkv::TAGS, Mkv::element("\x73\x73", 'My own words'))],
        ];

        return self::named($file, self::namesOf($file));
    }

    /** @param list<array{string, string}> $parts */
    private static function bytes(array $parts): string
    {
        // A Segment of unknown size, so a part can be written at the end without another write of the size.
        return Mkv::element(Mkv::EBML, Mkv::element("\x42\x82", 'matroska')) . Mkv::SEGMENT . "\x01\xFF\xFF\xFF\xFF\xFF\xFF\xFF" . implode('', array_column($parts, 1));
    }

    /**
     * @param list<array{string, string}> $parts
     * @return array<string, int> The place of each part a SeekHead names, by its ID's bytes.
     */
    private static function namesOf(array $parts): array
    {
        $ids = ['info' => Mkv::INFO, 'tracks' => Mkv::TRACKS, 'attachments' => Mkv::ATTACHMENTS, 'chapters' => Mkv::CHAPTERS, 'cues' => Mkv::CUES, 'tags' => Mkv::TAGS];
        $places = [];
        $at = 0;
        foreach ($parts as [$name, $bytes]) {
            if (isset($ids[$name])) {
                $places[$ids[$name]] = $at;
            }
            $at += strlen($bytes);
        }

        return $places;
    }

    /**
     * @param list<array{string, string}> $parts
     * @param array<string, int> $places
     * @return list<array{string, string}>
     */
    private static function named(array $parts, array $places): array
    {
        return self::with($parts, 'seek', Mkv::seekHead($places));
    }

    /**
     * @param list<array{string, string}> $parts
     * @return list<array{string, string}>
     */
    private static function with(array $parts, string $name, string $bytes): array
    {
        return array_map(static fn(array $part): array => $part[0] === $name ? [$name, $bytes] : $part, $parts);
    }

    /**
     * The file with empty space for one part and a SeekHead that names `$places`.
     *
     * @param list<array{string, string}> $parts
     * @param array<string, int> $places
     * @return list<array{string, string}>
     */
    private static function without(array $parts, string $name, array $places): array
    {
        return self::named(self::with($parts, $name, Mkv::empty(strlen(self::part($parts, $name)))), $places);
    }

    /**
     * @param list<array{string, string}> $parts
     * @return list<array{string, string}>
     */
    private static function gone(array $parts, string $name): array
    {
        $left = array_map(static fn(array $part): array => $part[0] === $name ? ['room', Mkv::empty(strlen($part[1]))] : $part, $parts);

        return self::named($left, self::namesOf($left));
    }

    /**
     * The file with one part taken out and written at the end, with room for it to have grown.
     *
     * @param list<array{string, string}> $parts
     * @return list<array{string, string}>
     */
    private static function moved(array $parts, string $name): array
    {
        $moved = [...self::gone($parts, $name), [$name, self::part($parts, $name)]];

        return self::named($moved, self::namesOf($moved));
    }

    /** @param list<array{string, string}> $parts */
    private static function part(array $parts, string $name): string
    {
        return implode('', array_column(array_filter($parts, static fn(array $part): bool => $part[0] === $name), 1));
    }
}
