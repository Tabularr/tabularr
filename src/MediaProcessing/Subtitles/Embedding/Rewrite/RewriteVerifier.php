<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Embedding\Rewrite;

use App\Core\Logging\LogCategory;
use App\Core\Models\Result;

/**
 * Proves a rewritten file carries the planned tracks and nothing else changed.
 *
 * Every track keeps its position, kind and properties. A copied track keeps its codec, and
 * on Matroska every track keeps its UID and a subtitle keeps its compression. Attachments,
 * chapters and the segment UID are unchanged. An MP4 chapter track is left out of the
 * comparison, because ffmpeg writes it again from the chapter list.
 */
final class RewriteVerifier
{
    /**
     * @param list<PlannedTrack> $plan Every source track, in file order.
     * @return Result<null>
     */
    public function verify(ContainerLayout $source, array $plan, ContainerLayout $output): Result
    {
        $planned = array_values(array_filter($plan, static fn(PlannedTrack $track): bool => $track->source->kind !== TrackKind::Chapters));
        $written = array_values(array_filter($output->tracks, static fn(ContainerTrack $track): bool => $track->kind !== TrackKind::Chapters));

        $problems = [];
        if (count($planned) !== count($written)) {
            $problems[] = 'it has ' . count($written) . ' tracks where the source has ' . count($planned);
        } else {
            foreach ($planned as $position => $track) {
                $problems = [...$problems, ...$this->trackProblems($position, $track, $written[$position], $output->format)];
            }
        }

        if ($output->attachmentCount !== $source->attachmentCount) {
            $problems[] = 'it has ' . $output->attachmentCount . ' attachments where the source has ' . $source->attachmentCount;
        }
        if ($output->chapterCount !== $source->chapterCount) {
            $problems[] = 'it has ' . $output->chapterCount . ' chapters where the source has ' . $source->chapterCount;
        }
        if ($source->segmentUid !== '' && $output->segmentUid !== $source->segmentUid) {
            $problems[] = 'its segment UID is ' . $output->segmentUid . ' where the source has ' . $source->segmentUid;
        }

        if ($problems !== []) {
            return Result::unexpectedValueFailure('The rewritten file does not match the plan: ' . implode('; ', $problems) . '.')
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success();
    }

    /** @return list<string> */
    private function trackProblems(int $position, PlannedTrack $planned, ContainerTrack $written, ContainerFormat $format): array
    {
        $source = $planned->source;
        $label = 'track ' . $position;
        if ($written->kind !== $source->kind) {
            return [$label . ' is ' . $written->kind->value . ' where the source has ' . $source->describe()];
        }

        $problems = [];
        if (!$planned->replacesContent() && $written->codecId !== $source->codecId) {
            $problems[] = $label . ' has codec ' . $written->codecId . ' where the source has ' . $source->codecId;
        }
        if ($format === ContainerFormat::Matroska && $source->uid !== '' && $written->uid !== $source->uid) {
            $problems[] = $label . ' has UID ' . $written->uid . ' where the source has ' . $source->uid;
        }
        if ($format === ContainerFormat::Matroska && $source->isSubtitle() && $written->zlibCompressed !== $source->zlibCompressed) {
            $problems[] = $label . ($source->zlibCompressed ? ' lost' : ' gained') . ' its zlib compression';
        }
        if (!$this->languageMatches($planned, $written)) {
            $problems[] = $label . ' has language ' . $written->isoLanguage . ' where the plan has ' . $planned->properties->language;
        }

        foreach ($planned->properties->differencesFrom($written->properties) as $field) {
            if ($field !== 'language') {
                $problems[] = $label . ' has a different ' . str_replace('_', ' ', $field) . ' property';
            }
        }

        return $problems;
    }

    /**
     * An unchanged language compares the ISO codes both files report. A changed one matches
     * either the IETF tag or the ISO code, because the muxer stores whichever it was given.
     */
    private function languageMatches(PlannedTrack $planned, ContainerTrack $written): bool
    {
        if ($planned->properties->language === $planned->source->properties->language) {
            return $written->isoLanguage === $planned->source->isoLanguage;
        }

        return in_array($planned->properties->language, [$written->properties->language, $written->isoLanguage], true);
    }
}
