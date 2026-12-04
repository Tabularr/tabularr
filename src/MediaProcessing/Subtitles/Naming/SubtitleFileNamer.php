<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Naming;

use App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameTags;

/**
 * The naming rule for an external subtitle: a stem, then the language and the tags, then the
 * extension, as `Show - S01E04.en.sdh.srt`.
 *
 * Upload and Name and language both name files through it, so a file one of them writes
 * reads the same way to the other and to {@see SubtitleNameParser}. The tags follow in the
 * order forced, sdh, commentary, default, which Plex, Jellyfin and Emby all read.
 */
final readonly class SubtitleFileNamer
{
    public function __construct(
        private SubtitleNameParser $parser,
    ) {}

    /** The file name for a stem, a language code or tag, the four marks and an extension. */
    public static function compose(
        string $stem,
        string $language,
        bool   $forced,
        bool   $hearingImpaired,
        bool   $commentary,
        bool   $default,
        string $extension,
    ): string {
        $parts = [$stem];
        if ($language !== '') {
            $parts[] = $language;
        }
        foreach (['forced' => $forced, 'sdh' => $hearingImpaired, 'commentary' => $commentary, 'default' => $default] as $tag => $on) {
            if ($on) {
                $parts[] = $tag;
            }
        }
        $parts[] = $extension;

        return implode('.', $parts);
    }

    /**
     * The Keep Both name: a counter after the stem and before the tags, so
     * `Show.en.srt` becomes `Show.1.en.srt`. `$name` must start with `$stem`.
     */
    public static function numbered(string $name, string $stem, int $counter): string
    {
        return $stem . '.' . $counter . substr($name, strlen($stem));
    }

    /**
     * The name `$fileName` takes under `$change`, beside a video whose stem is
     * `$videoStem`. A change that keeps everything and keeps the name returns the name as it
     * is. A rebuilt name writes the language as its two-letter code, keeping a region, so
     * `.eng` becomes `.en` and `.pt-BR` stays.
     *
     * A name carries `forced` and `sdh` as the change sets them. It keeps a `default` or
     * `commentary` tag it already has unless the change turns that off, and never gains one:
     * Plex reads neither, and dropping a commentary tag would give the file the name of the
     * video's main subtitle.
     */
    public function rename(string $fileName, string $videoStem, SubtitleNameChange $change): string
    {
        if (self::keepsName($change)) {
            return $fileName;
        }

        $tags = $this->parser->parse($fileName, $videoStem);

        return self::compose(
            $this->stem($fileName, $videoStem, $change->fileName),
            $change->language !== '' ? $change->language : self::canonicalLanguage($tags),
            $change->role->forced($tags->forced),
            $change->sdh->applyTo($tags->hearingImpaired),
            $tags->commentary && $change->commentary->applyTo(true),
            $tags->default && $change->role->default(true),
            pathinfo($fileName, PATHINFO_EXTENSION),
        );
    }

    /**
     * The stem the renamed file keeps, which a Keep Both counter follows. A descriptor such
     * as `Signs & Songs`, or an earlier Keep Both counter, stays after the stem under either
     * choice, so two subtitles of one video keep two names.
     */
    public function stem(string $fileName, string $videoStem, SubtitleFileNameChoice $choice): string
    {
        $stem = $choice === SubtitleFileNameChoice::MatchVideo
            ? $videoStem
            : $this->parser->titlePart($fileName, $videoStem);
        $descriptor = $this->parser->descriptorPart($fileName, $videoStem);

        return $descriptor === '' ? $stem : $stem . '.' . $descriptor;
    }

    /** Whether the change touches nothing a file name carries. */
    private static function keepsName(SubtitleNameChange $change): bool
    {
        return $change->fileName === SubtitleFileNameChoice::Keep
            && $change->language === ''
            && $change->role === SubtitleRoleChoice::Keep
            && $change->sdh === SubtitleFlagChoice::Keep
            && $change->commentary === SubtitleFlagChoice::Keep;
    }

    /** The name's language as a two-letter code, with its region when it has one. */
    public static function canonicalLanguage(SubtitleNameTags $tags): string
    {
        if ($tags->languageCode === '') {
            return '';
        }
        $dash = strpos($tags->language, '-');

        return $dash === false ? $tags->languageCode : $tags->languageCode . substr($tags->language, $dash);
    }
}
