<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaProcessing\Subtitles\Inventory\EmbeddedSidecar;
use App\MediaProcessing\Subtitles\Inventory\EmbeddedTrackCarry;
use App\MediaProcessing\Subtitles\Inventory\EmbeddedTrackFacts;
use App\MediaProcessing\Subtitles\Inventory\TrackCarry;
use App\MediaProcessing\Subtitles\Inventory\TrackCarryDecision;
use App\MediaProcessing\Subtitles\Inventory\VideoChange;

/**
 * Puts the subtitle tracks inside videos on the New Subtitles page through {@see SubtitleChecks},
 * from the tracks MediaInfo read in each video.
 *
 * A track's row names its video and its number, which is the track's stream order as Edit
 * Subtitles opens it. Its key is `track:` with the id of the video it was first listed in and
 * the track's UID, or its stream order when it has none, so the key stays while the track's
 * content does and the check of a track belongs to the track and its video as a file's check
 * does. When a video is replaced, {@see EmbeddedTrackCarry} decides each track's carry.
 *
 * While List Embedded Subtitles is off, which is its default, a track that arrives inside a
 * video counts as checked and gets no row, so only a track whose timing a task changed, a track
 * of a video Tabularr cut, and a file Tabularr embedded are listed. While List New Subtitles is
 * off, nothing joins the page, and the rows it holds still follow their tracks. See
 * docs/SUBTITLE_MANAGER.md "Checked subtitle tracks".
 */
class EmbeddedTrackChecks
{
    public function __construct(
        private readonly SubtitleChecks $checks,
        private readonly OwedTrackListingRepository $owedListings,
    ) {}

    /**
     * Owes the listing of the tracks of each of these videos, which a scan noted and could not
     * list, because MediaInfo has not read them, so a later scan that reads them lists them.
     * Nothing is owed while arriving tracks are not listed.
     *
     * @param list<int> $videoFileIds
     * @return Result<null>
     */
    public function oweListing(array $videoFileIds): Result
    {
        if ($videoFileIds === [] || !$this->listsArrivingTracks()) {
            return Result::success('No listing of subtitle tracks is owed.', LogLevel::Debug)->withCategory(self::category());
        }

        return $this->owedListings->owe($videoFileIds);
    }

    /**
     * Takes the videos among these, or every video when none are given, whose listing an earlier
     * scan owed, so the caller lists their tracks now that MediaInfo has read them. A video that
     * is gone is dropped.
     *
     * @param list<int>|null $videoFileIds
     * @return Result<list<int>>
     */
    public function takeOwedListings(?array $videoFileIds = null): Result
    {
        if ($videoFileIds === []) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }

        return $this->owedListings->take($videoFileIds);
    }

    /**
     * Whether a subtitle track that arrives inside a video is listed, which is while List New
     * Subtitles and List Embedded Subtitles are both on, so a scan reads a video's tracks only then.
     */
    public function listsArrivingTracks(): bool
    {
        return $this->checks->isListing() && $this->checks->listsEmbedded();
    }

    /**
     * Lists the subtitle tracks of a video a scan found. A track the page held on the video this
     * one replaced keeps its row, and a checked one waits again because the video changed.
     *
     * @param array<int, MediaInfoText> $tracks
     * @return Result<int> How many tracks the page lists now.
     */
    public function videoFound(int $videoFileId, array $tracks): Result
    {
        if (!$this->listsArrivingTracks()) {
            return Result::successWithInt(0, 'Subtitle tracks inside videos are not listed.', LogLevel::Debug)->withCategory(self::category());
        }
        $listed = 0;
        foreach ($tracks as $index => $track) {
            $found = $this->checks->trackFound($videoFileId, self::number($track, $index), self::key($videoFileId, $track), NewSubtitleSource::Embedded, $track->languageNormalized);
            if ($found->isFailure()) {
                return $found;
            }
            $listed += self::lists($found->getValue()) ? 1 : 0;
        }

        return Result::successWithInt($listed, sprintf('Listed %d subtitle track(s) of a video.', $listed), LogLevel::Debug)->withCategory(self::category());
    }

    /**
     * Moves the rows of a video's tracks to the `media_files` row a rename or a move gave it.
     *
     * @return Result<int>
     */
    public function videoMoved(int $oldVideoFileId, int $newVideoFileId): Result
    {
        return $this->checks->tracksFollowed($oldVideoFileId, $newVideoFileId);
    }

    /**
     * Moves the rows of a video's tracks to the row a scan gave the file at the same path when
     * the bytes are the same, whatever the two switches say, because the tracks did not change.
     *
     * @return Result<bool> Whether the bytes are the same, so nothing is left to list.
     */
    public function videoUnchanged(int $oldVideoFileId, int $newVideoFileId): Result
    {
        return $this->checks->tracksFollowedUnchanged($oldVideoFileId, $newVideoFileId);
    }

    /**
     * Carries the rows of a video's tracks to the video a Tabularr task made from it, from the
     * tracks of both versions and what the task recorded it did. The old tracks are unknown
     * when nothing kept them, which is after every split and while MediaInfo history keeps
     * nothing, and {@see withoutOldTracks()} then decides from the rows the page holds.
     *
     * @param array<int, MediaInfoText>|null $before
     * @param array<int, MediaInfoText> $after
     * @return Result<int> How many tracks the page lists in the new video.
     */
    public function videoRewritten(
        int $oldVideoFileId,
        int $newVideoFileId,
        VideoChange $change,
        ?array $before,
        array $after,
        EmbeddedTrackFacts $facts,
    ): Result {
        $listing = $this->checks->isListing();
        $tracksCountAsChecked = !$this->checks->listsEmbedded();
        if ($before === null) {
            $held = $this->checks->trackKeysOf($oldVideoFileId);
            if ($held->isFailure()) {
                return $held;
            }
            [$before, $decisions] = self::withoutOldTracks($held->getValue(), $after, $change, $facts);
        } else {
            $decisions = EmbeddedTrackCarry::decide(
                $before,
                $after,
                $change,
                EmbeddedTrackFacts::indexesOf($facts->retimed, $before),
                EmbeddedTrackFacts::indexesOf($facts->planned, $before),
                $facts->sidecars,
            );
        }

        $listed = 0;
        foreach ($decisions as $decision) {
            $track = $after[$decision->after];
            $carried = $this->carry(
                $oldVideoFileId,
                $decision->before === null ? null : self::number($before[$decision->before], $decision->before),
                $newVideoFileId,
                self::number($track, $decision->after),
                self::key($newVideoFileId, $track),
                $decision,
                self::sidecar($facts->sidecars, $decision->sidecarPath),
                $listing,
                $tracksCountAsChecked,
                $track->languageNormalized,
            );
            if ($carried->isFailure()) {
                return $carried;
            }
            $kind = $carried->getValue()->kind;
            $listed += $kind === SubtitleArrivalKind::Ignored || $kind === SubtitleArrivalKind::Earlier || $kind === SubtitleArrivalKind::LeftOut ? 0 : 1;
        }

        return Result::successWithInt($listed, sprintf('Carried the rows of %d subtitle track(s) to a new video.', $listed), LogLevel::Debug)->withCategory(self::category());
    }

    /**
     * The carry of each new track when the old video's tracks are unknown, decided from the
     * keys of the rows the page holds on the old video, and those rows as stand-ins for the old
     * tracks, each at its number.
     *
     * A row follows the new track that has the UID its key names, because mkvmerge keeps a
     * track's UID, so the check of a removed track never passes to the track that took its
     * number. A row whose key names no UID, as in an MP4, follows the track at its number, and
     * so does any row after a cut, where every track waits again whichever row it takes. A cut
     * puts every track back, a track the task recorded as retimed waits again or is checked as
     * {@see EmbeddedTrackCarry} decides, and any other track keeps its state. A new track with
     * no row is left alone unless the task cut or retimed it, because without the old tracks a
     * track the task added and one the page never listed look the same.
     *
     * @param array<int, string> $held The key of each row the page holds, by track number.
     * @param array<int, MediaInfoText> $after
     * @return array{0: array<int, MediaInfoText>, 1: list<TrackCarryDecision>}
     */
    private static function withoutOldTracks(array $held, array $after, VideoChange $change, EmbeddedTrackFacts $facts): array
    {
        $before = [];
        foreach ($held as $number => $key) {
            $before[$number] = new MediaInfoText(streamOrder: $number, uniqueId: preg_match('/:uid:(.+)$/', $key, $match) === 1 ? $match[1] : null);
        }
        $pairs = [];
        $taken = [];
        foreach ($after as $index => $track) {
            $uid = trim((string) $track->uniqueId);
            foreach ($before as $number => $old) {
                if ($uid !== '' && !isset($taken[$number]) && trim((string) $old->uniqueId) === $uid) {
                    $pairs[$index] = $number;
                    $taken[$number] = true;
                    break;
                }
            }
        }
        foreach ($after as $index => $track) {
            $number = self::number($track, $index);
            if (isset($before[$number]) && !isset($pairs[$index]) && !isset($taken[$number])
                && ($change === VideoChange::Cut || trim((string) $before[$number]->uniqueId) === '')) {
                $pairs[$index] = $number;
                $taken[$number] = true;
            }
        }
        $retimed = array_fill_keys(EmbeddedTrackFacts::indexesOf($facts->retimed, $after), true);
        $planned = array_fill_keys(EmbeddedTrackFacts::indexesOf($facts->planned, $after), true);
        $decisions = [];
        foreach (array_keys($after) as $index) {
            $carry = match (true) {
                $change === VideoChange::Cut => TrackCarry::VideoCut,
                isset($retimed[$index], $planned[$index]) => TrackCarry::Checked,
                isset($retimed[$index]) => TrackCarry::TimingChanged,
                default => TrackCarry::Keep,
            };
            $decisions[] = new TrackCarryDecision($pairs[$index] ?? null, $index, $carry);
        }

        return [$before, $decisions];
    }

    /**
     * One new track's row. A track the page held moves with the state its carry gives. A track it
     * did not hold joins the page when a task changed its timing or cut its video, because
     * Tabularr changed its timing, when a person saved its timing, when it holds a file the page
     * listed, and when it is a new track of Tabularr's while List Embedded Subtitles is on. A
     * retimed track waits because its timing changed while tracks count as checked, and as a new
     * subtitle otherwise, as a subtitle file does.
     *
     * @return Result<SubtitleArrival>
     */
    private function carry(
        int $oldVideoFileId,
        ?int $oldNumber,
        int $newVideoFileId,
        int $number,
        string $key,
        TrackCarryDecision $decision,
        ?EmbeddedSidecar $sidecar,
        bool $listing,
        bool $tracksCountAsChecked,
        ?string $language,
    ): Result {
        $how = match ($decision->carry) {
            TrackCarry::Keep => TrackRewrite::Kept,
            TrackCarry::Checked => TrackRewrite::TimingSaved,
            TrackCarry::TimingChanged => TrackRewrite::TimingChanged,
            TrackCarry::VideoCut => TrackRewrite::VideoCut,
            TrackCarry::VideoChanged => TrackRewrite::VideoChanged,
            TrackCarry::FromSidecar, TrackCarry::New => null,
        };
        if ($how !== null && $oldNumber !== null) {
            $moved = $this->checks->trackRewritten($oldVideoFileId, $oldNumber, $newVideoFileId, $number, $key, $how);
            if ($moved->isFailure() || $moved->getValue()->kind !== SubtitleArrivalKind::Ignored) {
                return $moved;
            }
        }
        $joins = $decision->carry === TrackCarry::FromSidecar || $decision->carry === TrackCarry::Checked;
        if (!$listing && !$joins) {
            return self::ignored('New subtitles are not listed while List New Subtitles is off.');
        }

        return match ($decision->carry) {
            TrackCarry::TimingChanged => $this->checks->trackArrived($newVideoFileId, $number, $key, NewSubtitleSource::Task, $tracksCountAsChecked ? NewSubtitleReason::TimingChanged : NewSubtitleReason::New, $language),
            TrackCarry::Checked => $this->arriveChecked($newVideoFileId, $number, $key, $language),
            TrackCarry::VideoCut => $this->checks->trackArrived($newVideoFileId, $number, $key, NewSubtitleSource::Task, NewSubtitleReason::VideoCut, $language),
            TrackCarry::FromSidecar => $sidecar === null
                ? self::ignored('The task recorded no content for the embedded file.')
                : $this->checks->contentEmbedded($sidecar->contentHash, $newVideoFileId, $number, $key),
            TrackCarry::New => $tracksCountAsChecked
                ? self::ignored('A new track counts as checked.')
                : $this->checks->trackArrived($newVideoFileId, $number, $key, NewSubtitleSource::Task, NewSubtitleReason::New, $language),
            TrackCarry::Keep, TrackCarry::VideoChanged => self::ignored('The page did not hold the track.'),
        };
    }

    /**
     * A track whose new timing a person saved in Edit Subtitles, which joins the page as checked.
     *
     * @return Result<SubtitleArrival>
     */
    private function arriveChecked(int $videoFileId, int $number, string $key, ?string $language): Result
    {
        $arrived = $this->checks->trackArrived($videoFileId, $number, $key, NewSubtitleSource::Checked, NewSubtitleReason::New, $language);
        if ($arrived->isFailure()) {
            return $arrived;
        }
        $arrival = $arrived->getValue();
        if ($arrival->newSubtitleId === null || $arrival->kind !== SubtitleArrivalKind::Waiting) {
            return $arrived;
        }
        $marked = $this->checks->markChecked([$arrival->newSubtitleId], SubtitleCheckKind::TimingSaved);
        if ($marked->isFailure()) {
            return $marked;
        }

        return Result::successWithObject(new SubtitleArrival(SubtitleArrivalKind::Checked, $arrival->newSubtitleId), 'A track whose timing a person saved is checked.', LogLevel::Debug)->withCategory(self::category());
    }

    /**
     * The track's number on the page, which is its stream order, as Edit Subtitles opens a track.
     */
    private static function number(MediaInfoText $track, int $index): int
    {
        return $track->streamOrder ?? $track->trackId ?? $index;
    }

    private static function key(int $videoFileId, MediaInfoText $track): string
    {
        return 'track:' . $videoFileId . ':' . EmbeddedTrackFacts::keyOf($track);
    }

    /** @param list<EmbeddedSidecar> $sidecars */
    private static function sidecar(array $sidecars, string $path): ?EmbeddedSidecar
    {
        if ($path === '') {
            return null;
        }
        foreach ($sidecars as $sidecar) {
            if ($sidecar->path === $path) {
                return $sidecar;
            }
        }

        return null;
    }

    private static function lists(SubtitleArrival $arrival): bool
    {
        return $arrival->kind === SubtitleArrivalKind::Waiting || $arrival->kind === SubtitleArrivalKind::Checked;
    }

    /** @return Result<SubtitleArrival> */
    private static function ignored(string $message): Result
    {
        return Result::successWithObject(new SubtitleArrival(SubtitleArrivalKind::Ignored), $message, LogLevel::Debug)->withCategory(self::category());
    }

    private static function category(): string
    {
        return LogCategory::forClass(self::class);
    }
}
