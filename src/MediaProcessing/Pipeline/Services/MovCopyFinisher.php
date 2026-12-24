<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Services;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;

/**
 * Puts into a MOV that FFmpeg has written what its writers leave out, before the copy is checked and
 * takes the original's place.
 *
 * FFmpeg's MOV writer writes no Dolby Vision record and refuses the tag `dvh1`, which a profile 5 video
 * needs. It writes the samples of a track it knows no codec for, such as the sensors of a phone,
 * without the description that says what they mean. And with the option that keeps the tags of a
 * camera, it writes the title, the artist, and the movie's other texts as tags of FFmpeg's own, where
 * MediaInfo and QuickTime do not look for them. A lab guest measured each (the private
 * verify/mov-records-and-camera-tags-2026-12-23). It copies the number a timecode track starts at without the flags
 * that say how it counts, such as the one of a track that leaves numbers out, as 29.97 frames a second do, so an hour in the
 * copy read 3.6 seconds too early (the private verify/exact-cuts-small-leftovers-2026-12-23). The name of the reel in
 * the same description stays, unless the MP4 writer wrote the MOV.
 *
 * The record and the description are the source's own bytes. FFprobe reads the copy before and after,
 * and a copy whose record is not the source's then, or whose tracks changed, is made again what FFmpeg
 * wrote. Such a copy is used as it is, and {@see LostDolbyVisionRecords} has the file's row say that the
 * record was lost.
 */
class MovCopyFinisher
{
    /** The kinds of a Dolby Vision video's sample description, which FFmpeg's MOV writer replaces. */
    private const array DOLBY_VISION_TAGS = ['dvh1', 'dvhe', 'dva1', 'dvav', 'dav1'];

    /** The boxes FFmpeg's MOV writer puts the movie's texts in without the option for a camera's tags, by FFmpeg's name of each. */
    private const array TEXT_BOXES = [
        'artist' => ['ART'], 'title' => ['nam'], 'author' => ['aut'], 'album' => ['alb'], 'date' => ['day'],
        'comment' => ['des', 'cmt'], 'genre' => ['gen'], 'copyright' => ['cpy'], 'make' => ['mak'],
        'model' => ['mod'], 'location' => ['xyz'], 'keywords' => ['key'],
    ];

    /** No language, in the form a QuickTime text has, which also says that the text is UTF-8. */
    private const int NO_LANGUAGE = 0x55C4;

    /** What FFprobe says of a track that must be the same after the index was written again. */
    private const array SAME = ['codec_type', 'codec_name', 'nb_frames', 'start_time', 'duration', 'width', 'height', 'sample_rate', 'channels'];

    public function __construct(
        private readonly FfprobeClient $ffprobe,
        private readonly MovIndexFile $index,
        private readonly LostDolbyVisionRecords $lost,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Finishes the copy `$command` wrote. A copy that cannot be given everything is a success, because
     * it stays what FFmpeg made it. A failure means that the copy must not be used.
     *
     * @param CommandLine $command the command that wrote the copy, as it ran
     * @param array<int, array<array-key, mixed>> $records the record of a video the command took from another
     *                                                  input, as FFprobe reports it, by the number of its output stream
     * @param ?string $original the file whose row says what was lost, when it is not the source
     * @return Result<null>
     */
    public function finish(CommandLine $command, string $sourcePath, string $outputPath, string $outputContainer, array $records = [], ?string $original = null): Result
    {
        if (strtolower($outputContainer) !== 'mov') {
            return Result::success('', LogLevel::Debug);
        }
        $original ??= $sourcePath;
        $owes = $this->lost->owes($sourcePath) || $records !== [];
        $source = $this->ffprobe->container($sourcePath, true)->log($this->resultHandler, __METHOD__);
        if ($source->isFailure()) {
            return $this->leftAsItIs($outputPath, $original, $owes, 'the tracks of the original could not be read');
        }
        ['streams' => $streams, 'tags' => $tags] = $source->getValue();
        $copied = FfmpegStreamMap::outputs($command, $streams);
        $texts = Mp4DolbyVision::hasCameraTags($tags) ? self::texts([...$tags, ...Mp4DolbyVision::tagsOf($command)]) : [];
        $undescribed = array_filter($copied, static fn(?int $index): bool => $index !== null && self::hasNoCodec(array_column($streams, null, 'index')[$index] ?? []));
        $timecodes = array_column(array_filter($streams, Mp4Timecode::isTimecode(...)), 'index');
        if (!$owes && $texts === [] && $undescribed === [] && $timecodes === []) {
            return Result::success('', LogLevel::Debug);
        }

        $written = $this->index->tracks($outputPath)->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return $this->leftAsItIs($outputPath, $original, $owes, 'its index could not be read');
        }
        // A source that is not a MOV or an MP4, such as the MKV a conversion made, has no index, and
        // its record is then made from what FFprobe reads of it.
        $read = $this->index->tracks($sourcePath)->withLogLevel(LogLevel::Debug)->log($this->resultHandler, __METHOD__);
        $own = $read->isSuccess() ? self::byStream($read->getValue(), $streams) : [];
        $wanted = $owes ? self::wantedRecords($copied, $streams, $records) : [];
        $edits = self::edits($written->getValue(), $copied, $own, $wanted, array_column($streams, 'codec_tag_string', 'index'), count($timecodes) === 1 ? $own[Cast::toInt($timecodes[0])] ?? null : null);
        if ($edits === [] && $texts === []) {
            return $this->settled($original, $owes);
        }

        return $this->write($outputPath, $original, $edits, $texts, $owes, $wanted, $written->getValue());
    }

    /**
     * @param array<int, MovTrackEdit> $edits
     * @param list<string> $texts
     * @param array<int, array<array-key, mixed>> $wanted
     * @param list<MovTrack> $tracks
     * @return Result<null>
     */
    private function write(string $path, string $original, array $edits, array $texts, bool $owes, array $wanted, array $tracks): Result
    {
        $before = $this->ffprobe->container($path, true)->log($this->resultHandler, __METHOD__);
        if ($before->isFailure()) {
            return $this->leftAsItIs($path, $original, $owes, 'its tracks could not be read');
        }
        $change = $this->index->write($path, $edits, $texts)->log($this->resultHandler, __METHOD__);
        if ($change->isFailure()) {
            return Result::commandFailure('The copy could not be finished')->withCause($change);
        }
        $problem = $change->getValue()->problem;
        if ($problem !== null) {
            return $this->leftAsItIs($path, $original, $owes, $problem);
        }
        $after = $this->ffprobe->container($path, true)->log($this->resultHandler, __METHOD__);
        $problem = $after->isFailure() ? 'its tracks could not be read again' : self::difference($before->getValue()['streams'], $after->getValue()['streams'], $wanted, $tracks);
        if ($problem !== null) {
            $undone = $this->index->undo($path, $change->getValue())->log($this->resultHandler, __METHOD__);

            return $undone->isFailure() ? Result::commandFailure('The copy could not be finished')->withCause($undone) : $this->leftAsItIs($path, $original, $owes, $problem);
        }

        return $this->settled($original, $owes);
    }

    /** @return Result<null> */
    private function settled(string $original, bool $owes): Result
    {
        if ($owes) {
            $this->lost->settle($original);
        }

        return Result::success('', LogLevel::Debug);
    }

    /** @return Result<null> */
    private function leftAsItIs(string $path, string $original, bool $owes, string $reason): Result
    {
        if ($owes) {
            $this->lost->lose($original);
        }
        $this->logger->warning('The copy ' . LogText::path($path) . ' stays as FFmpeg wrote it, because ' . $reason . '.', LogCategory::forClass(self::class));

        return Result::success('', LogLevel::Debug);
    }

    /**
     * The record each output stream is to have, by its number.
     *
     * @param list<?int> $copied
     * @param list<array<string, mixed>> $streams
     * @param array<int, array<array-key, mixed>> $records
     * @return array<int, array<array-key, mixed>>
     */
    private static function wantedRecords(array $copied, array $streams, array $records): array
    {
        $byIndex = array_column($streams, null, 'index');
        foreach ($copied as $output => $index) {
            $record = $index === null ? null : Mp4DolbyVision::recordOf($byIndex[$index] ?? []);
            if ($record !== null) {
                $records[$output] = $record;
            }
        }

        return $records;
    }

    /**
     * What each track of the copy lacks, by the number of the track. FFmpeg numbers the tracks it
     * writes by their output streams, counted from 1, and leaves out one that got no sample.
     *
     * @param list<MovTrack> $tracks
     * @param list<?int> $copied
     * @param array<int, MovTrack> $own the tracks of the source, by the number of the stream
     * @param array<int, array<array-key, mixed>> $wanted
     * @param array<array-key, mixed> $tags the tag of each stream of the source
     * @param ?MovTrack $timecode the source's timecode track where it has one, which the MP4 writer makes again rather than copies
     * @return array<int, MovTrackEdit>
     */
    private static function edits(array $tracks, array $copied, array $own, array $wanted, array $tags, ?MovTrack $timecode): array
    {
        $numbers = array_map(static fn(MovTrack $track): int => $track->number, $tracks);
        $edits = [];
        foreach ($tracks as $track) {
            $output = $track->number - 1;
            $index = $copied[$output] ?? null;
            $source = $own[$index ?? -1] ?? null;
            if (isset($wanted[$output]) && $track->record === null) {
                $tag = $index === null ? '' : Cast::toString($tags[$index] ?? '');
                $edits[$track->number] = new MovTrackEdit(
                    record: $source->record ?? self::record($wanted[$output]),
                    entry: in_array($tag, self::DOLBY_VISION_TAGS, true) ? $tag : null,
                );
            } elseif ($track->entry === '' && $source !== null && $source->entry !== '') {
                $edits[$track->number] = new MovTrackEdit(description: $source, references: self::references($source, $own, $copied, $numbers));
            } elseif (Mp4Timecode::isTimecode(['codec_tag_string' => $track->entry])) {
                $counts = $source ?? $timecode;
                if ($counts !== null && $counts->entry === $track->entry && $counts->descriptions !== $track->descriptions) {
                    $edits[$track->number] = new MovTrackEdit(descriptions: $counts->descriptions);
                }
            }
        }

        return $edits;
    }

    /**
     * The references of a track of the source with the numbers its tracks have in the copy.
     *
     * @param array<int, MovTrack> $own
     * @param list<?int> $copied
     * @param list<int> $numbers the numbers of the tracks the copy holds
     * @return array<string, list<int>>
     */
    private static function references(MovTrack $source, array $own, array $copied, array $numbers): array
    {
        $references = [];
        foreach ($source->references as $kind => $named) {
            foreach ($named as $number) {
                $index = array_find_key($own, static fn(MovTrack $track): bool => $track->number === $number);
                $output = $index === null ? false : array_search($index, $copied, true);
                if ($output !== false && in_array((int) $output + 1, $numbers, true)) {
                    $references[$kind][] = (int) $output + 1;
                }
            }
        }

        return $references;
    }

    /**
     * The tracks of an index by the number FFprobe gives each. A cover is a stream to FFprobe and no
     * track of the index.
     *
     * @param list<MovTrack> $tracks
     * @param list<array<string, mixed>> $streams
     * @return array<int, MovTrack>
     */
    private static function byStream(array $tracks, array $streams): array
    {
        $indexes = array_column(array_filter($streams, static fn(array $stream): bool => !FfmpegStreamMap::isCover($stream)), 'index');
        $byStream = [];
        foreach (count($indexes) === count($tracks) ? $indexes : [] as $place => $index) {
            $byStream[Cast::toInt($index)] = $tracks[$place];
        }

        return $byStream;
    }

    /** @param array<string, mixed> $stream */
    private static function hasNoCodec(array $stream): bool
    {
        return ($stream['codec_type'] ?? null) === 'data' && in_array($stream['codec_name'] ?? 'unknown', ['unknown', 'none'], true) && ($stream['codec_tag_string'] ?? null) !== 'tmcd';
    }

    /**
     * What is wrong with the copy after it was written, or null: a track that is not what it was, or a
     * record that is not the source's.
     *
     * @param list<array<string, mixed>> $before
     * @param list<array<string, mixed>> $after
     * @param array<int, array<array-key, mixed>> $wanted
     * @param list<MovTrack> $tracks
     */
    private static function difference(array $before, array $after, array $wanted, array $tracks): ?string
    {
        $facts = static fn(array $stream): array => array_intersect_key($stream, array_flip(self::SAME));
        if (array_map($facts, $before) !== array_map($facts, $after)) {
            return 'its tracks were not the same once its index was written';
        }
        $streams = array_values(array_filter($after, static fn(array $stream): bool => !FfmpegStreamMap::isCover($stream)));
        foreach ($tracks as $place => $track) {
            $record = $wanted[$track->number - 1] ?? null;
            if ($record !== null && Mp4DolbyVision::recordOf($streams[$place] ?? []) != $record) {
                return 'its Dolby Vision record did not read as the original\'s';
            }
        }

        return null;
    }

    /**
     * A Dolby Vision box with what FFprobe reads of a record, for one that stands in no box of its own.
     *
     * @param array<array-key, mixed> $record
     */
    private static function record(array $record): string
    {
        $value = static fn(string $name): int => Cast::toInt($record[$name] ?? 0);
        $profile = $value('dv_profile');
        $facts = $profile << 25 | $value('dv_level') << 19 | $value('rpu_present_flag') << 18 | $value('el_present_flag') << 17
            | $value('bl_present_flag') << 16 | $value('dv_bl_signal_compatibility_id') << 12
            | (int) array_search($record['dv_md_compression'] ?? 'none', ['none', 'limited', 'reserved', 'extended'], true) << 10;

        return MovIndexBytes::box(
            match (true) {
                $profile > 10 => 'dvwC',
                $profile > 7 => 'dvvC',
                default => 'dvcC',
            },
            pack('CCNx18', $value('dv_version_major'), $value('dv_version_minor'), $facts),
        );
    }

    /**
     * The text boxes FFmpeg's MOV writer gives a movie with these tags. A text longer than its box can
     * hold keeps the tag alone.
     *
     * @param array<array-key, mixed> $tags
     * @return list<string>
     */
    private static function texts(array $tags): array
    {
        $boxes = [];
        foreach (self::TEXT_BOXES as $tag => $types) {
            $text = Cast::toString($tags[$tag] ?? '');
            foreach ($text === '' || strlen($text) > 0xFFFF ? [] : $types as $type) {
                $boxes[] = MovIndexBytes::box("\xA9" . $type, pack('nn', strlen($text), self::NO_LANGUAGE) . $text);
            }
        }

        return $boxes;
    }
}
