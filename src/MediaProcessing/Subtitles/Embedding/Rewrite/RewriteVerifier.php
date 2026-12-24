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
 * comparison, because ffmpeg writes it again from the chapter list, and so is a timecode, which must only be there.
 *
 * A Matroska file mkvmerge cannot read whole is written with ffmpeg, which keeps no mkvmerge
 * property by itself, so its proof also compares each attachment by its file name and MIME type,
 * each chapter by its start and title, each file tag, and each track's tags, and the refusal says
 * that the file would lose what differs.
 */
final class RewriteVerifier
{
    /** The first line of the refusal of a Matroska file ffmpeg wrote that lost something. */
    public const string FFMPEG_WOULD_LOSE = 'The MKV would lose what ffmpeg could not copy, so nothing was changed';

    /**
     * @param list<PlannedTrack> $plan Every source track, in file order.
     * @return Result<null>
     */
    public function verify(ContainerLayout $source, array $plan, ContainerLayout $output): Result
    {
        $planned = array_values(array_filter($plan, static fn(PlannedTrack $track): bool => !$track->source->kind->isMadeAgain()));
        $written = array_values(array_filter($output->tracks, static fn(ContainerTrack $track): bool => !$track->kind->isMadeAgain()));

        $problems = [];
        if (count($planned) !== count($written)) {
            $problems[] = 'it has ' . count($written) . ' tracks where the source has ' . count($planned);
        } else {
            foreach ($planned as $position => $track) {
                $problems = [...$problems, ...$this->trackProblems($position, $track, $written[$position], $output->format)];
            }
        }

        $hasTimecode = static fn(ContainerLayout $layout): bool => array_any($layout->tracks, static fn(ContainerTrack $track): bool => $track->kind === TrackKind::Timecode);
        if ($hasTimecode($source) && !$hasTimecode($output)) {
            $problems[] = 'it has no timecode where the source has one';
        }

        // A layout ffprobe read names each attachment and chapter, which {@see ffprobeProblems()} compares one by one.
        if (!$source->readWithFfprobe && $output->attachmentCount !== $source->attachmentCount) {
            $problems[] = 'it has ' . $output->attachmentCount . ' attachments where the source has ' . $source->attachmentCount;
        }
        if (!$source->readWithFfprobe && $output->chapterCount !== $source->chapterCount) {
            $problems[] = 'it has ' . $output->chapterCount . ' chapters where the source has ' . $source->chapterCount;
        }
        if ($source->segmentUid !== '' && $output->segmentUid !== $source->segmentUid) {
            $problems[] = 'its segment UID is ' . $output->segmentUid . ' where the source has ' . $source->segmentUid;
        }
        if ($source->readWithFfprobe) {
            $problems = [...$problems, ...$this->ffprobeProblems($source, $planned, $written, $output)];
            if ($problems !== []) {
                return Result::unexpectedValueFailure(self::FFMPEG_WOULD_LOSE . "\n" . ucfirst(implode('; ', $problems)) . '.')
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        if ($problems !== []) {
            return Result::unexpectedValueFailure('The rewritten file does not match the plan: ' . implode('; ', $problems) . '.')
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success();
    }

    /**
     * What a file ffmpeg wrote lost or gained beyond the tracks' properties.
     *
     * @param list<PlannedTrack> $planned
     * @param list<ContainerTrack> $written
     * @return list<string>
     */
    private function ffprobeProblems(ContainerLayout $source, array $planned, array $written, ContainerLayout $output): array
    {
        $problems = [];
        foreach ([['attachment', $source->attachments, $output->attachments], ['chapter', $source->chapters, $output->chapters]] as [$noun, $before, $after]) {
            foreach (array_diff($before, $after) as $lost) {
                $problems[] = 'it would lose the ' . $noun . ' ' . $lost;
            }
            foreach (array_diff($after, $before) as $gained) {
                $problems[] = 'it would gain the ' . $noun . ' ' . $gained;
            }
        }
        $problems = [...$problems, ...$this->tagProblems('the file', self::byName($source->tags), self::byName($output->tags))];
        if (count($planned) === count($written)) {
            foreach ($planned as $position => $track) {
                $problems = [...$problems, ...$this->tagProblems('track ' . $position, self::byName($track->source->tags, ['TITLE', 'LANGUAGE', 'HANDLER_NAME']), self::byName($written[$position]->tags, ['TITLE', 'LANGUAGE', 'HANDLER_NAME']))];
            }
        }

        return $problems;
    }

    /**
     * @param array<string, string> $before
     * @param array<string, string> $after
     * @return list<string>
     */
    private function tagProblems(string $owner, array $before, array $after): array
    {
        $problems = [];
        foreach ($before as $name => $value) {
            if (!array_key_exists($name, $after)) {
                $problems[] = $owner . ' would lose its tag ' . $name;
            } elseif ($after[$name] !== $value) {
                $problems[] = $owner . ' would have its tag ' . $name . ' changed from ' . $value . ' to ' . $after[$name];
            }
        }
        foreach (array_diff_key($after, $before) as $name => $value) {
            $problems[] = $owner . ' would gain the tag ' . $name;
        }

        return $problems;
    }

    /**
     * Tags by their names in capitals, because ffmpeg writes a Matroska tag name in capitals, without
     * the names left out. A track leaves out its title and language, which its properties compare.
     *
     * @param array<string, string> $tags
     * @param list<string> $without
     * @return array<string, string>
     */
    private static function byName(array $tags, array $without = []): array
    {
        $named = [];
        foreach ($tags as $name => $value) {
            $key = strtoupper($name);
            if (!in_array($key, $without, true)) {
                $named[$key] = $value;
            }
        }
        ksort($named);

        return $named;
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
        if (!$this->languageMatches($planned, $written, $format)) {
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
     * either the IETF tag or the ISO code, because the muxer stores whichever it was given. In an
     * MP4 or a MOV a track with no language is `und`, because FFmpeg's MOV muxer writes `und` as no
     * language, so a MOV whose video track says `und` reads back with none. Matroska is left as it
     * is, because a Matroska track with no language is English.
     */
    private function languageMatches(PlannedTrack $planned, ContainerTrack $written, ContainerFormat $format): bool
    {
        $code = static fn(string $language): string => $format !== ContainerFormat::Matroska && $language === '' ? 'und' : $language;
        if ($planned->properties->language === $planned->source->properties->language) {
            return $code($written->isoLanguage) === $code($planned->source->isoLanguage);
        }

        return in_array($code($planned->properties->language ?? ''), [$code($written->properties->language ?? ''), $code($written->isoLanguage)], true);
    }
}
