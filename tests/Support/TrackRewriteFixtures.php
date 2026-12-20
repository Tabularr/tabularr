<?php

declare(strict_types=1);

namespace Tests\Support;

use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerLayout;
use PHPUnit\Framework\Assert;

/**
 * Loads and edits the track listings in `tests/Fixtures/TrackRewrite/`.
 *
 * Each listing is real tool output, recorded on a Debian 13 lab guest with mkvmerge v92.0
 * and ffmpeg 7.1.5 before and after a rewrite of lab media copies. The file names are
 * anonymized, and nothing else is edited. The editors return a changed copy, so a test
 * states the one fact it breaks.
 */
final class TrackRewriteFixtures
{
    /** @return array<mixed> The decoded listing, with big integers as strings. */
    public static function json(string $name): array
    {
        $json = json_decode(self::text($name), true, 512, JSON_BIGINT_AS_STRING);
        Assert::assertIsArray($json, 'Unreadable fixture: ' . $name);

        return $json;
    }

    /** The raw listing text, as the tool printed it. */
    public static function text(string $name): string
    {
        return (string) file_get_contents(dirname(__DIR__) . '/Fixtures/TrackRewrite/' . $name . '.json');
    }

    public static function layout(string $name): ContainerLayout
    {
        if (str_starts_with($name, 'mkv-dvb-ffprobe')) {
            $result = ContainerLayout::fromFfprobeMatroskaJson(self::json($name));
            if (!$result->isSuccess()) {
                Assert::fail('The listing is not a layout: ' . $result->getMessage());
            }

            return $result->getValue();
        }

        return self::parse(self::json($name), str_starts_with($name, 'mp4'));
    }

    /** @param array<mixed> $json */
    public static function parse(array $json, bool $ffprobe = false): ContainerLayout
    {
        $result = $ffprobe ? ContainerLayout::fromFfprobeJson($json) : ContainerLayout::fromMkvMergeJson($json);
        if (!$result->isSuccess()) {
            Assert::fail('The listing is not a layout: ' . $result->getMessage());
        }

        return $result->getValue();
    }

    /**
     * An mkvmerge listing with one entry of a track's properties set, or removed when the
     * value is null.
     *
     * @param array<mixed> $json
     * @return array<mixed>
     */
    public static function withTrackProperty(array $json, int $track, string $key, mixed $value): array
    {
        $tracks = self::section($json, 'tracks');
        $entry = self::section($tracks, $track);
        $entry['properties'] = self::set(self::section($entry, 'properties'), $key, $value);
        $tracks[$track] = $entry;
        $json['tracks'] = $tracks;

        return $json;
    }

    /**
     * An mkvmerge listing with one container field or container property set.
     *
     * @param array<mixed> $json
     * @return array<mixed>
     */
    public static function withContainer(array $json, string $key, mixed $value, bool $property = false): array
    {
        $container = self::section($json, 'container');
        if ($property) {
            $container['properties'] = self::set(self::section($container, 'properties'), $key, $value);
        } else {
            $container[$key] = $value;
        }
        $json['container'] = $container;

        return $json;
    }

    /**
     * A listing with its tracks or streams in a new order, given as the old positions.
     *
     * @param array<mixed> $json
     * @param list<int> $order
     * @return array<mixed>
     */
    public static function withOrder(array $json, string $section, array $order): array
    {
        $entries = self::section($json, $section);
        $json[$section] = array_map(static fn(int $position): mixed => $entries[$position] ?? null, $order);

        return $json;
    }

    /**
     * An ffprobe listing with one entry of a stream's tags or disposition set.
     *
     * @param array<mixed> $json
     * @return array<mixed>
     */
    public static function withStream(array $json, int $stream, string $part, string $key, mixed $value): array
    {
        $streams = self::section($json, 'streams');
        $entry = self::section($streams, $stream);
        $entry[$part] = self::set(self::section($entry, $part), $key, $value);
        $streams[$stream] = $entry;
        $json['streams'] = $streams;

        return $json;
    }

    /**
     * @param array<mixed> $json
     * @return array<mixed>
     */
    private static function section(array $json, int|string $key): array
    {
        $section = $json[$key] ?? [];
        Assert::assertIsArray($section, 'The listing has no section ' . $key);

        return $section;
    }

    /**
     * @param array<mixed> $entries
     * @return array<mixed>
     */
    private static function set(array $entries, string $key, mixed $value): array
    {
        if ($value === null) {
            unset($entries[$key]);
        } else {
            $entries[$key] = $value;
        }

        return $entries;
    }
}
