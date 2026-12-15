<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Services;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;

/**
 * Keeps a source's title and its tracks' titles, languages, and flags through mkvmerge.
 *
 * mkvmerge copies all of them from Matroska alone. From MP4 and QuickTime files it reads no flag,
 * so every track becomes a default one, before version 103 no title, and from QuickTime no
 * language. What FFmpeg and MediaInfo read is set with options. A container that has no flag, such
 * as AVI, leaves the flag as mkvmerge sets it.
 *
 * @phpstan-type SourceTrack array{id: int, kind: string, number: ?int, name: string, language: string}
 * @phpstan-type SourceStream array{index: int, kind: string, id: ?int, title: string, language: string, flags: list<string>}
 */
class MkvSourceTracks
{
    /** The ffprobe `codec_type` of each track type mkvmerge names. */
    private const array KINDS = ['video' => 'video', 'audio' => 'audio', 'subtitles' => 'subtitle'];

    /** The option of each ffprobe disposition that is set where the source has it. */
    private const array ROLES = [
        'comment' => '--commentary-flag',
        'hearing_impaired' => '--hearing-impaired-flag',
        'visual_impaired' => '--visual-impaired-flag',
        'original' => '--original-flag',
    ];

    public function __construct(
        private readonly MkvMergeProvider $mkvMerge,
        private readonly FfprobeClient $ffprobe,
        private readonly Mp4TrackTitles $mp4Tracks,
        private readonly LanguageUtils $languages,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * The options that stand before the source on an mkvmerge command line. Empty for a Matroska
     * file, and for a file mkvmerge cannot read, which its own run then reports.
     *
     * @return Result<list<string>>
     */
    public function options(string $path): Result
    {
        $identified = $this->mkvMerge->readFresh($path)->log($this->resultHandler, __METHOD__);
        if ($identified->isFailure()) {
            return Result::commandFailure('The tracks could not be read')->withCause($identified);
        }
        $read = $this->read($path, $identified->getValue());
        if ($read->isFailure()) {
            return $read;
        }
        $source = $read->getValue();

        // mkvmerge takes any argument that starts with @ as the name of a file of arguments.
        $title = str_starts_with($source['title'], '@') ? '' : $source['title'];
        $options = $title === '' ? [] : ['--title', $title];
        foreach ($source['tracks'] as [$track, $stream, $described]) {
            $options = [...$options, ...$this->trackOptions($track, $stream, $source['isMp4'], $described)];
        }

        return Result::successWithArray($options, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The id mkvmerge gives each track a caller knows from MediaInfo, by the caller's own key. A
     * track mkvmerge does not read has no id, because a conversion leaves it out. The container's
     * own track number pairs them where both tools report it for every track, and their order
     * within a kind does where mkvmerge reads as many of that kind, or none. Any other count is a
     * failure, because an edit could then land on the wrong track.
     *
     * @param list<array{key: int, kind: string, number: ?int}> $wanted in file order, with the kind as ffprobe names it
     * @return Result<array<int, int>>
     */
    public function trackIds(string $path, array $wanted): Result
    {
        $identified = $this->mkvMerge->readFresh($path)->log($this->resultHandler, __METHOD__);
        if ($identified->isFailure()) {
            return Result::commandFailure('The tracks could not be read')->withCause($identified);
        }
        $tracks = self::knownTracks($identified->getValue()['tracks'] ?? null);
        $byNumber = [];
        $byKind = [];
        foreach ($wanted as $track) {
            if ($track['number'] !== null) {
                $byNumber[$track['kind'] . $track['number']] = $track['key'];
            }
            $byKind[$track['kind']][] = $track['key'];
        }
        if ($tracks !== [] && array_all($tracks, static fn(array $track): bool => $track['number'] !== null && isset($byNumber[$track['kind'] . $track['number']]))) {
            $ids = [];
            foreach ($tracks as $track) {
                $ids[$byNumber[$track['kind'] . $track['number']]] = $track['id'];
            }

            return Result::successWithArray($ids);
        }
        $ids = [];
        foreach ($byKind as $kind => $keys) {
            $read = array_values(array_filter($tracks, static fn(array $track): bool => $track['kind'] === $kind));
            if ($read !== [] && count($read) !== count($keys)) {
                return Result::invalidMetadataFailure(
                    'MediaInfo and mkvmerge read a different number of ' . $kind . ' tracks in the video, so an edit could land on the wrong one.',
                )->withCategory(LogCategory::forClass(self::class));
            }
            foreach ($read as $place => $track) {
                $ids[$keys[$place]] = $track['id'];
            }
        }

        return Result::successWithArray($ids);
    }

    /**
     * mkvmerge's identification of the source, with each track's title, language, default flag, and
     * forced flag as {@see options()} sets them. A Matroska file's is unchanged.
     *
     * @param array<array-key, mixed> $identified
     * @return Result<array<array-key, mixed>>
     */
    public function labeled(string $path, array $identified): Result
    {
        $read = $this->read($path, $identified);
        if ($read->isFailure()) {
            return $read;
        }
        $source = $read->getValue();
        $labels = [];
        foreach ($source['tracks'] as [$track, $stream, $described]) {
            $labels[$track['id']] = [
                'track_name' => self::title($track, $stream, $described),
                'language'   => $this->newLanguage($track, $stream) ?? $track['language'],
            ] + ($source['isMp4'] ? [
                'default_track' => in_array('default', $stream['flags'], true),
                'forced_track'  => ($described['forced'] ?? false) || in_array('forced', $stream['flags'], true),
            ] : []);
        }
        $tracks = [];
        foreach (is_array($identified['tracks'] ?? null) ? $identified['tracks'] : [] as $track) {
            $id = is_array($track) ? Cast::toIntOrNull($track['id'] ?? null) : null;
            if (is_array($track) && $id !== null && isset($labels[$id])) {
                $track['properties'] = [...is_array($track['properties'] ?? null) ? $track['properties'] : [], ...$labels[$id]];
            }
            $tracks[] = $track;
        }
        $identified['tracks'] = $tracks;

        return Result::successWithArray($identified, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What the source holds that mkvmerge does not read, or no tracks for a file whose properties
     * mkvmerge copies itself.
     *
     * @param array<array-key, mixed> $identified
     * @return Result<array{title: string, isMp4: bool, tracks: list<array{SourceTrack, SourceStream, array{title: string, forced: bool}|null}>}>
     */
    private function read(string $path, array $identified): Result
    {
        $container = $identified['container'] ?? null;
        $container = is_array($container) ? $container : [];
        $type = Cast::toString($container['type'] ?? '');
        $tracks = self::knownTracks($identified['tracks'] ?? null);
        if ($type === 'Matroska' || !Cast::toBool($container['supported'] ?? false) || $tracks === []) {
            return Result::successWithArray(['title' => '', 'isMp4' => false, 'tracks' => []], '', LogLevel::Debug);
        }

        $probed = $this->ffprobe->container($path, true)->log($this->resultHandler, __METHOD__);
        if ($probed->isFailure()) {
            return Result::commandFailure('The tracks could not be read')->withCause($probed);
        }
        $isMp4 = str_contains($type, 'MP4');
        $described = [];
        if ($isMp4) {
            $read = $this->mp4Tracks->describe($path)->log($this->resultHandler, __METHOD__);
            if ($read->isFailure()) {
                return Result::invalidMetadataFailure('The track titles could not be read')->withCause($read);
            }
            $described = $read->getValue();
        }

        // mkvmerge reads the title of the file itself from some containers, such as MP4.
        $properties = is_array($container['properties'] ?? null) ? $container['properties'] : [];
        $source = [
            'title'  => trim(Cast::toString($properties['title'] ?? '')) === '' ? trim($probed->getValue()['title']) : '',
            'isMp4'  => $isMp4,
            'tracks' => [],
        ];
        $orders = FfmpegStreamMap::ordersByIndex($probed->getValue()['streams']);
        foreach (self::pairs($tracks, self::knownStreams($probed->getValue()['streams'])) as [$track, $stream]) {
            $source['tracks'][] = [$track, $stream, $described[$orders[$stream['index']] ?? -1] ?? null];
        }

        return Result::successWithArray($source, '', LogLevel::Debug);
    }

    /**
     * @param SourceTrack $track
     * @param SourceStream $stream
     * @param array{title: string, forced: bool}|null $described as MediaInfo reads the track of an MP4
     * @return list<string>
     */
    private function trackOptions(array $track, array $stream, bool $isMp4, ?array $described): array
    {
        $id = $track['id'] . ':';
        $has = static fn(string $flag): string => in_array($flag, $stream['flags'], true) ? '1' : '0';
        $options = [];

        // mkvmerge 103 writes a track of an MP4 that has no title with the title of the track
        // before it, and lists it with none, so an empty title is set as well.
        $title = self::title($track, $stream, $described);
        if ($isMp4 || ($title !== '' && $title !== $track['name'])) {
            array_push($options, '--track-name', $id . $title);
        }
        $language = $this->newLanguage($track, $stream);
        if ($language !== null) {
            array_push($options, '--language', $id . $language);
        }
        if ($isMp4) {
            array_push($options, '--default-track-flag', $id . $has('default'));
            array_push($options, '--forced-display-flag', $id . (($described['forced'] ?? false) ? '1' : $has('forced')));
        }
        foreach (self::ROLES as $flag => $option) {
            if ($has($flag) === '1') {
                array_push($options, $option, $id . '1');
            }
        }
        // FFmpeg marks an audio description with it as well, which Matroska's flag is not for.
        if ($track['kind'] === 'subtitle' && $has('descriptions') === '1') {
            array_push($options, '--text-descriptions-flag', $id . '1');
        }

        return $options;
    }

    /**
     * The title a track is written with. MediaInfo is the authority for an MP4.
     *
     * @param SourceTrack $track
     * @param SourceStream $stream
     * @param array{title: string, forced: bool}|null $described
     */
    private static function title(array $track, array $stream, ?array $described): string
    {
        $title = $described['title'] ?? (trim($stream['title']) === '' ? $track['name'] : $stream['title']);

        return trim($title) === '' ? '' : $title;
    }

    /**
     * The language of a track mkvmerge reads none of.
     *
     * @param SourceTrack $track
     * @param SourceStream $stream
     */
    private function newLanguage(array $track, array $stream): ?string
    {
        $language = in_array($track['language'], ['', 'und'], true) ? $this->languages->normalizeToIso2($stream['language']) : null;

        return $language === null ? null : strtolower($language);
    }

    /**
     * Each track with its stream. The container's own track number pairs them where both tools
     * report it, and their order within a kind where they find as many of that kind.
     *
     * @param list<SourceTrack> $tracks
     * @param list<SourceStream> $streams
     * @return list<array{SourceTrack, SourceStream}>
     */
    private static function pairs(array $tracks, array $streams): array
    {
        $byNumber = [];
        $byKind = [];
        foreach ($streams as $stream) {
            if ($stream['id'] !== null) {
                $byNumber[$stream['kind'] . $stream['id']] = $stream;
            }
            $byKind[$stream['kind']][] = $stream;
        }
        $numbered = array_all($tracks, static fn(array $track): bool => $track['number'] !== null && isset($byNumber[$track['kind'] . $track['number']]));

        $pairs = [];
        $position = [];
        $count = array_count_values(array_column($tracks, 'kind'));
        foreach ($tracks as $track) {
            $kind = $track['kind'];
            $place = $position[$kind] ?? 0;
            $position[$kind] = $place + 1;
            $stream = match (true) {
                $numbered => $byNumber[$kind . $track['number']] ?? null,
                ($count[$kind] ?? 0) === count($byKind[$kind] ?? []) => $byKind[$kind][$place] ?? null,
                default => null,
            };
            if ($stream !== null) {
                $pairs[] = [$track, $stream];
            }
        }

        return $pairs;
    }

    /** @return list<SourceTrack> */
    private static function knownTracks(mixed $raw): array
    {
        $tracks = [];
        foreach (is_array($raw) ? $raw : [] as $track) {
            $kind = is_array($track) ? self::KINDS[Cast::toString($track['type'] ?? '')] ?? null : null;
            $id = is_array($track) ? Cast::toIntOrNull($track['id'] ?? null) : null;
            if ($kind === null || $id === null) {
                continue;
            }
            $properties = is_array($track['properties'] ?? null) ? $track['properties'] : [];
            $tracks[] = [
                'id' => $id,
                'kind' => $kind,
                'number' => Cast::toIntOrNull($properties['number'] ?? null),
                'name' => Cast::toString($properties['track_name'] ?? ''),
                'language' => Cast::toString($properties['language_ietf'] ?? $properties['language'] ?? ''),
            ];
        }

        return $tracks;
    }

    /**
     * The streams that become tracks. A cover picture becomes an attachment.
     *
     * @param list<array<string, mixed>> $raw
     * @return list<SourceStream>
     */
    private static function knownStreams(array $raw): array
    {
        $streams = [];
        foreach ($raw as $stream) {
            $kind = Cast::toString($stream['codec_type'] ?? '');
            $index = Cast::toIntOrNull($stream['index'] ?? null);
            $flags = [];
            foreach (is_array($stream['disposition'] ?? null) ? $stream['disposition'] : [] as $flag => $value) {
                if (Cast::toBool($value)) {
                    $flags[] = (string) $flag;
                }
            }
            if ($index === null || !in_array($kind, self::KINDS, true) || in_array('attached_pic', $flags, true)) {
                continue;
            }
            $id = Cast::toString($stream['id'] ?? '');
            $tags = is_array($stream['tags'] ?? null) ? $stream['tags'] : [];
            $streams[] = [
                'index' => $index,
                'kind' => $kind,
                'id' => preg_match('/^0x[0-9a-f]+$/i', $id) === 1 ? (int) hexdec($id) : null,
                'title' => Cast::toString($tags['title'] ?? ''),
                'language' => Cast::toString($tags['language'] ?? ''),
                'flags' => $flags,
            ];
        }

        return $streams;
    }
}
