<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaProcessing\Subtitles\Inventory\EmbeddedSidecar;
use App\MediaProcessing\Subtitles\Inventory\EmbeddedTrackCarry;
use App\MediaProcessing\Subtitles\Inventory\EmbeddedTrackFacts;
use App\MediaProcessing\Subtitles\Inventory\TrackCarry;
use App\MediaProcessing\Subtitles\Inventory\TrackCarryDecision;
use App\MediaProcessing\Subtitles\Inventory\TracksATaskAdded;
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
 * video counts as checked and gets no row. While List New Subtitles is off, nothing joins the page,
 * and the rows it holds still follow their tracks. Whatever the two switches say, a track that
 * Tabularr's own work put into a video never joins the page, and a track or an embedded file the
 * page holds keeps its state through that work. See docs/SUBTITLE_MANAGER.md "Checked subtitle
 * tracks".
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
     * @param array<int, TracksATaskAdded> $added the tracks a task added to a video among these, by its id
     * @return Result<null>
     */
    public function oweListing(array $videoFileIds, array $added = []): Result
    {
        if ($videoFileIds === [] || !$this->listsArrivingTracks()) {
            return Result::success('No listing of subtitle tracks is owed.', LogLevel::Debug)->withCategory(self::category());
        }

        foreach ($videoFileIds as $videoFileId) {
            $owed = isset($added[$videoFileId]) ? $this->owedListings->owe([$videoFileId], $added[$videoFileId]) : null;
            if ($owed !== null && $owed->isFailure()) {
                return $owed;
            }
        }

        return $this->owedListings->owe(array_values(array_filter($videoFileIds, static fn(int $id): bool => !isset($added[$id]))));
    }

    /**
     * Owes the listing a scan owed for `$oldVideoFileId` for the videos made from it instead, which are
     * the parts of a split or the one file any other task, a rename, or a restore gave it. The tracks
     * `$facts` says the task added stay out of the listing, because they did not arrive with the video.
     *
     * @param list<int> $newVideoFileIds
     * @param EmbeddedTrackFacts|null $facts null for a restored original, which holds no track a task added
     * @return Result<bool> Whether a listing was owed.
     */
    public function owedListingFollows(int $oldVideoFileId, array $newVideoFileIds, ?EmbeddedTrackFacts $facts): Result
    {
        return $this->owedListings->follow($oldVideoFileId, $newVideoFileIds, $facts);
    }

    /**
     * Lists the tracks of a video whose listing is owed and whose MediaInfo has just been read. While
     * arriving tracks are not listed, the video stays owed.
     *
     * @param array<int, MediaInfoText> $tracks
     * @return Result<int> How many tracks the page lists now.
     */
    public function listOwed(int $videoFileId, array $tracks): Result
    {
        if (!$this->listsArrivingTracks()) {
            return Result::successWithInt(0, 'Subtitle tracks inside videos are not listed.', LogLevel::Debug)->withCategory(self::category());
        }
        $taken = $this->owedListings->take([$videoFileId]);
        if ($taken->isFailure()) {
            return $taken;
        }
        $added = $taken->getValue()[$videoFileId] ?? null;

        return $added === null
            ? Result::successWithInt(0, 'No listing of the video\'s subtitle tracks is owed.', LogLevel::Debug)->withCategory(self::category())
            : $this->videoFound($videoFileId, $tracks, $added);
    }

    /**
     * Takes the videos among these, or every video when none are given, whose listing an earlier
     * scan owed, so the caller lists their tracks now that MediaInfo has read them. A video that
     * is gone is dropped, and one in the trash stays owed for its restore.
     *
     * @param list<int>|null $videoFileIds
     * @return Result<array<int, TracksATaskAdded>> The tracks a task added to each, by its id, for {@see videoFound()}.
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
     * one replaced keeps its row, and a checked one waits again because the video changed. A track a
     * task added since the scan found the video is left out.
     *
     * @param array<int, MediaInfoText> $tracks
     * @return Result<int> How many tracks the page lists now.
     */
    public function videoFound(int $videoFileId, array $tracks, TracksATaskAdded $added = new TracksATaskAdded()): Result
    {
        if (!$this->listsArrivingTracks()) {
            return Result::successWithInt(0, 'Subtitle tracks inside videos are not listed.', LogLevel::Debug)->withCategory(self::category());
        }
        $listed = 0;
        foreach ($added->arrivedAmong($tracks) as $index => $track) {
            $found = $this->checks->trackFound($videoFileId, self::number($track, $index), self::key($videoFileId, $track), NewSubtitleSource::Embedded, $track->languageNormalized);
            if ($found->isFailure()) {
                return $found;
            }
            $listed += self::lists($found->getValue()) ? 1 : 0;
        }

        return Result::successWithInt($listed, sprintf('Listed %s of a video.', CountFormatter::withNoun($listed, 'subtitle track', 'subtitle tracks')), LogLevel::Debug)->withCategory(self::category());
    }

    /**
     * Moves the rows of a video's tracks, and a listing owed for it, to the `media_files` row a
     * rename or a move gave it.
     *
     * @return Result<int>
     */
    public function videoMoved(int $oldVideoFileId, int $newVideoFileId): Result
    {
        $owed = $this->owedListingFollows($oldVideoFileId, [$newVideoFileId], new EmbeddedTrackFacts());
        if ($owed->isFailure()) {
            return $owed;
        }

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
        $unchanged = $this->checks->tracksFollowedUnchanged($oldVideoFileId, $newVideoFileId);
        if ($unchanged->isFailure() || !$unchanged->getValue()) {
            return $unchanged;
        }
        $owed = $this->owedListingFollows($oldVideoFileId, [$newVideoFileId], new EmbeddedTrackFacts());

        return $owed->isFailure() ? $owed : $unchanged;
    }

    /**
     * Carries the rows of a video's tracks to the video a task made from it, from the tracks of
     * both versions and what the task recorded it did. The old tracks are unknown when nothing
     * kept them, which is after every split and while MediaInfo history keeps nothing, and
     * {@see withoutOldTracks()} then decides from the rows the page holds.
     *
     * With `$isPart`, the new video is one of the parts a split made, and each part takes the rows
     * of the original. `VideoChange::Outside` is a video a person's script task made, whose tracks
     * arrive as those of a video a scan finds do.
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
        bool $isPart = false,
    ): Result {
        $arrives = $change === VideoChange::Outside && $this->listsArrivingTracks();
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
                $arrives,
                $isPart,
                $track->languageNormalized,
            );
            if ($carried->isFailure()) {
                return $carried;
            }
            $kind = $carried->getValue()->kind;
            $listed += $kind === SubtitleArrivalKind::Ignored || $kind === SubtitleArrivalKind::Earlier || $kind === SubtitleArrivalKind::LeftOut ? 0 : 1;
        }

        return Result::successWithInt($listed, sprintf('Carried the rows of %s to a new video.', CountFormatter::withNoun($listed, 'subtitle track', 'subtitle tracks')), LogLevel::Debug)->withCategory(self::category());
    }

    /**
     * Gives the tracks of a video a person restored the rows the page holds of the video that had
     * taken its place, each checked only where a check stands on that track in the restored video, as
     * {@see SubtitleChecks::trackRestored()} says. A row whose key names the restored video is of the
     * track with that key, and {@see withoutOldTracks()} pairs every other row.
     *
     * @param array<int, MediaInfoText> $tracks the restored video's tracks
     * @return Result<int> How many tracks the page holds in the restored video.
     */
    public function videoRestored(int $supersededVideoId, int $restoredVideoId, array $tracks): Result
    {
        $keys = $this->checks->trackKeysOf($supersededVideoId);
        if ($keys->isFailure()) {
            return $keys;
        }
        $held = $keys->getValue();
        $pairs = [];
        foreach ($tracks as $index => $track) {
            $number = array_search(self::key($restoredVideoId, $track), $held, true);
            if ($number !== false) {
                $pairs[$index] = $number;
                unset($held[$number]);
            }
        }
        $left = array_diff_key($tracks, $pairs);
        $held = array_filter($held, static fn(string $key): bool => !str_starts_with($key, 'track:' . $restoredVideoId . ':'));
        [$before, $decisions] = self::withoutOldTracks($held, $left, VideoChange::KeptTiming, new EmbeddedTrackFacts());
        foreach ($decisions as $decision) {
            if ($decision->before !== null) {
                $pairs[$decision->after] = self::number($before[$decision->before], $decision->before);
            }
        }
        foreach ($pairs as $index => $number) {
            $restored = $this->checks->trackRestored($supersededVideoId, $number, $restoredVideoId, self::number($tracks[$index], $index), self::key($restoredVideoId, $tracks[$index]));
            if ($restored->isFailure()) {
                return $restored;
            }
        }

        return Result::successWithInt(count($pairs), sprintf('Gave %s of a restored video its row back.', CountFormatter::withNoun(count($pairs), 'subtitle track', 'subtitle tracks')), LogLevel::Debug)->withCategory(self::category());
    }

    /**
     * Carries the rows of the tracks of a later part Join Video Parts joined into the video that
     * took the first part's place, whose own rows {@see videoRewritten()} carried before.
     *
     * @param array<int, MediaInfoText> $after the joined video's tracks
     * @return Result<int> How many of the part's tracks the page holds.
     */
    public function partJoined(int $partVideoFileId, int $joinedVideoFileId, array $after): Result
    {
        $held = $this->checks->trackKeysOf($partVideoFileId);
        if ($held->isFailure()) {
            return $held;
        }
        if ($held->getValue() === []) {
            return Result::successWithInt(0, 'The page holds no track of the part.', LogLevel::Debug)->withCategory(self::category());
        }
        [$before, $decisions] = self::withoutOldTracks($held->getValue(), $after, VideoChange::Cut, new EmbeddedTrackFacts());
        foreach ($decisions as $decision) {
            if ($decision->before === null) {
                continue;
            }
            $track = $after[$decision->after];
            $joined = $this->checks->trackJoined($partVideoFileId, self::number($before[$decision->before], $decision->before), $joinedVideoFileId, self::number($track, $decision->after), self::key($joinedVideoFileId, $track));
            if ($joined->isFailure()) {
                return $joined;
            }
        }

        return Result::successWithInt(count($held->getValue()), 'Carried the rows of a joined part.', LogLevel::Debug)->withCategory(self::category());
    }

    /**
     * The carry of each new track when the old video's tracks are unknown, decided from the
     * keys of the rows the page holds on the old video, and those rows as stand-ins for the old
     * tracks, each at its number.
     *
     * A row follows the new track that has the UID its key names, because mkvmerge keeps a
     * track's UID, so the check of a removed track never passes to the track that took its
     * number. A row whose key names no UID, as in an MP4, follows the track at its number, and
     * so does any row after a cut and in a video a script made, because both write new UIDs. A
     * file the task embedded is one of the last tracks, because the tools add the embedded tracks
     * after the tracks the video keeps, so {@see EmbeddedTrackCarry::embeddedLast()} finds it
     * there. Any other new track with no row is left alone, because without the old tracks a track
     * the task added and one the page never listed look the same.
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
                && ($change !== VideoChange::KeptTiming || trim((string) $before[$number]->uniqueId) === '')) {
                $pairs[$index] = $number;
                $taken[$number] = true;
            }
        }
        $retimed = array_fill_keys(EmbeddedTrackFacts::indexesOf($facts->retimed, $after), true);
        $embedded = $change === VideoChange::KeptTiming ? EmbeddedTrackCarry::embeddedLast($after, $pairs, $facts->sidecars) : [];
        $decisions = [];
        foreach (array_keys($after) as $index) {
            if (isset($embedded[$index])) {
                $decisions[] = new TrackCarryDecision(null, $index, TrackCarry::FromSidecar, $embedded[$index]);
                continue;
            }
            $carry = match (true) {
                $change === VideoChange::Cut => TrackCarry::VideoCut,
                $change === VideoChange::Outside => TrackCarry::VideoChanged,
                isset($retimed[$index]) => TrackCarry::TimingChanged,
                default => TrackCarry::Keep,
            };
            $decisions[] = new TrackCarryDecision($pairs[$index] ?? null, $index, $carry);
        }

        return [$before, $decisions];
    }

    /**
     * One new track's row. A track the page held moves with the state its carry gives, and a file
     * the page held takes its row into the track it was embedded as. A track the page did not hold
     * stays off it after Tabularr's own work, whatever that work did. Only a track of a video a
     * person's script task made joins the page, which `$arrives` says, as a track of a video a scan
     * finds does.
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
        bool $arrives,
        bool $isPart,
        ?string $language,
    ): Result {
        $how = match ($decision->carry) {
            TrackCarry::Keep => TrackRewrite::Kept,
            TrackCarry::TimingChanged, TrackCarry::VideoCut => TrackRewrite::Changed,
            TrackCarry::VideoChanged => TrackRewrite::VideoChanged,
            TrackCarry::FromSidecar, TrackCarry::New => null,
        };
        if ($how !== null && $oldNumber !== null) {
            $moved = $this->checks->trackRewritten($oldVideoFileId, $oldNumber, $newVideoFileId, $number, $key, $how, $isPart);
            if ($moved->isFailure() || $moved->getValue()->kind !== SubtitleArrivalKind::Ignored) {
                return $moved;
            }
        }
        if ($decision->carry === TrackCarry::FromSidecar) {
            return $sidecar === null
                ? self::ignored('The task recorded no content for the embedded file.')
                : $this->checks->contentEmbedded($sidecar->contentHash, $newVideoFileId, $number, $key, $sidecar->ofSeveral ? $language : null, $sidecar->path);
        }

        return $arrives
            ? $this->checks->trackArrived($newVideoFileId, $number, $key, NewSubtitleSource::Embedded, $language)
            : self::ignored('The page did not hold the track, and Tabularr\'s own work never joins the page.');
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
