<?php

declare(strict_types=1);

namespace App\MediaProcessing\Metadata\Analyzers;

use App\Core\Utils\Cast;

/**
 * The tracks of a file whose statistics tags exist only in a language-tagged form.
 *
 * mkvmerge 21 to 55 wrote `DURATION` and its siblings with a tag language, which ffprobe
 * reports as `DURATION-eng`. Some players refuse the ASS subtitles of such a file, and a
 * remux with a current mkvmerge writes the tags without a language.
 */
final readonly class LanguageTaggedStatistics
{
    /** The ffprobe codec names of an ASS or SSA subtitle stream. */
    private const array ASS_CODECS = ['ass', 'ssa'];

    /**
     * @param list<array{text: string, title: string}> $tracks one entry per language-tagged track
     * @param list<string> $layout every stream's type and codec, or an attachment's file name, in stream order
     */
    private function __construct(
        public bool $hasAssSubtitle,
        public array $tracks,
        public ?string $writingApplication,
        public array $layout,
    ) {}

    /**
     * Reads the streams `FfprobeClient::streamData()` returns.
     *
     * @param list<array<string, mixed>> $streams
     */
    public static function fromFfprobeStreams(array $streams): self
    {
        $hasAssSubtitle = false;
        $tracks = [];
        $writingApplication = null;
        $layout = [];

        foreach ($streams as $stream) {
            $type = Cast::toString($stream['codec_type'] ?? '');
            $codec = Cast::toString($stream['codec_name'] ?? '');
            $tags = is_array($stream['tags'] ?? null) ? $stream['tags'] : [];
            $layout[] = $type . ':' . self::layoutName($type, $codec, $tags);
            if ($type === 'subtitle' && in_array(strtolower($codec), self::ASS_CODECS, true)) {
                $hasAssSubtitle = true;
            }

            $language = self::statisticsLanguage($tags);
            if ($language === null) {
                continue;
            }

            $tracks[] = [
                'text'  => 'Track ' . Cast::toInt($stream['index'] ?? 0) . ' ' . strtoupper($codec),
                'title' => 'Statistics tagged ' . $language,
            ];
            $writingApplication ??= self::writingApplication($tags);
        }

        return new self($hasAssSubtitle, $tracks, $writingApplication, $layout);
    }

    /** True when the file has an ASS subtitle and at least one language-tagged track. */
    public function isAffected(): bool
    {
        return $this->hasAssSubtitle && $this->tracks !== [];
    }

    /**
     * The tag language of a track whose `DURATION` exists only as `DURATION-<language>`, or
     * null when the track has a plain `DURATION` or none at all.
     *
     * @param array<array-key, mixed> $tags
     */
    private static function statisticsLanguage(array $tags): ?string
    {
        $language = null;
        foreach (array_keys($tags) as $key) {
            $key = (string) $key;
            if (strcasecmp($key, 'DURATION') === 0) {
                return null;
            }
            if ($language === null && preg_match('/^DURATION-(.+)$/i', $key, $match) === 1) {
                $language = $match[1];
            }
        }

        return $language;
    }

    /**
     * The codec, or an attachment's file name. A current mkvmerge rewrites a font's MIME type
     * to `font/ttf`, which some ffprobe builds report with no codec, so the codec of an
     * attachment does not survive the remux.
     *
     * @param array<array-key, mixed> $tags
     */
    private static function layoutName(string $type, string $codec, array $tags): string
    {
        $fileName = Cast::toString($tags['filename'] ?? '');

        return $type === 'attachment' && $fileName !== '' ? $fileName : $codec;
    }

    /** @param array<array-key, mixed> $tags */
    private static function writingApplication(array $tags): ?string
    {
        foreach ($tags as $key => $value) {
            if (preg_match('/^_STATISTICS_WRITING_APP(-.+)?$/i', (string) $key) === 1) {
                $application = trim(Cast::toString($value));

                return $application === '' ? null : $application;
            }
        }

        return null;
    }
}
