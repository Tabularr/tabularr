<?php

declare(strict_types=1);

namespace App\Tasks\TrackRemoval;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\LanguageUtils;
use App\MediaInfo\Display\MediaInfoDisplayLabels;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoText;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;

/** Builds the removal summary and language tags shared by the cleanup tasks. */
final class TrackRemovalReport
{
    /**
     * What the run removed, or a dry run would remove, for the task monitor: one tag per
     * track, named by its language, with its track number, format and title on hover. The
     * tracks it kept are the silent default and are not listed.
     *
     * @param list<MediaInfoAudio|MediaInfoText> $removedTracks
     * @param list<string> $reasons
     */
    public static function build(LanguageUtils $languageUtils, array $removedTracks, bool $dryRun, string $kind, array $reasons = []): FileReport
    {
        $count = count($removedTracks);
        $verb = $dryRun ? 'Would remove' : 'Removed';

        return FileReport::summary(sprintf('%s %s', $verb, CountFormatter::withNoun($count, $kind . ' track', $kind . ' tracks')))
            ->withDetail(FileReportDetail::tags($verb, self::tagItems($languageUtils, $removedTracks, $reasons), FileReportTagTone::Removed)->withFormats(self::formats($removedTracks)));
    }

    /**
     * The tracks a file keeps because the options would have removed every one of them, as a
     * Kept row, with the rule that would have removed each on hover, so the result never names
     * a track as removed when the task leaves the file as it is.
     *
     * @param list<MediaInfoAudio|MediaInfoText> $tracks
     * @param list<string> $reasons
     */
    public static function keptAll(LanguageUtils $languageUtils, array $tracks, array $reasons): FileReportDetail
    {
        return FileReportDetail::tags('Kept', self::tagItems($languageUtils, $tracks, $reasons), FileReportTagTone::Kept)->withFormats(self::formats($tracks));
    }

    /**
     * The tracks a person chose to keep in Keep Tracks on the staged output of an earlier run,
     * which the run's options would remove, as a row of their own.
     *
     * @param list<MediaInfoAudio|MediaInfoText> $tracks
     */
    public static function keptByPerson(LanguageUtils $languageUtils, array $tracks): FileReportDetail
    {
        return FileReportDetail::tags('Kept as you chose', self::tagItems($languageUtils, $tracks, []), FileReportTagTone::Kept)->withFormats(self::formats($tracks));
    }

    /**
     * MediaInfo's formats of the tracks, which the task monitor, the Staged Files page, and Keep
     * Tracks name as the media table does.
     *
     * @param list<MediaInfoAudio|MediaInfoText> $tracks
     * @return list<array{kind: string, format: string, profile: string}>
     */
    public static function formats(array $tracks): array
    {
        return array_map(static fn(MediaInfoAudio|MediaInfoText $track): array => [
            'kind'    => $track instanceof MediaInfoAudio ? MediaInfoDisplayLabels::KIND_AUDIO : MediaInfoDisplayLabels::KIND_TEXT,
            'format'  => trim((string) $track->format),
            'profile' => $track instanceof MediaInfoAudio ? trim((string) $track->formatProfile) : '',
        ], $tracks);
    }

    /**
     * The name Keep Tracks lists a track by: its language, then its track number, format, and
     * title.
     */
    public static function trackName(LanguageUtils $languageUtils, MediaInfoAudio|MediaInfoText $track): string
    {
        $item = self::tagItems($languageUtils, [$track], [])[0];

        return $item['title'] === '' ? $item['text'] : $item['text'] . ', ' . $item['title'];
    }

    /**
     * One tag per track, named by its language, with its track number, format, title and the
     * reason that matched it on hover.
     *
     * @param list<MediaInfoAudio|MediaInfoText> $tracks
     * @param list<string> $reasons
     * @return list<array{text: string, title: string}>
     */
    private static function tagItems(LanguageUtils $languageUtils, array $tracks, array $reasons): array
    {
        $items = [];
        foreach ($tracks as $index => $track) {
            // The raw tag first, so a regional name such as "Portuguese (Brazil)" survives,
            // and the normalized code for a three-letter tag like "por".
            $code = trim((string) $track->language);
            $name = $languageUtils->displayName($code);
            if ($name === '' || strcasecmp($name, $code) === 0) {
                $iso2 = $languageUtils->normalizeToIso2($code);
                $name = $iso2 !== null ? $languageUtils->displayName($iso2) : $name;
            }
            $title = array_filter([
                $track->trackId !== null ? 'Track ' . $track->trackId : '',
                trim((string) $track->format),
                trim((string) $track->title),
                $reasons[$index] ?? '',
            ], static fn(string $part): bool => $part !== '');
            $items[] = [
                'text'  => in_array(strtolower($code), ['', 'null', 'und'], true) ? 'Undetermined' : ($name !== '' ? $name : strtoupper($code)),
                'title' => implode(', ', $title),
            ];
        }

        return $items;
    }
}
