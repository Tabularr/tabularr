<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\NameMark;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleListing;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadRecord;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerOffer;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerRequest;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerRequestAction;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerRequestState;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentCheck;
use App\MediaProcessing\Subtitles\Facts\SubtitleFixChecks;
use App\MediaProcessing\Subtitles\Speech\SpeechCheck;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckKind;
use App\Web\Services\SubtitleManager\SubtitleAction;

/**
 * Everything one row of New Subtitles draws: the listing, its status, the episode's title, the
 * subtitle's language and flags as Edit Subtitles reads them, a track's title, and the alerts.
 * `fileLanguages` names each language of a VobSub file that holds several, by its lowercase code,
 * and is empty for any other subtitle, so {@see languages()} answers what the row shows.
 *
 * The flags are drawn through {@see flags()}, in the order of {@see TrackFlag}, so the row reads
 * them as Edit Subtitles and a title's Tracks tab do.
 *
 * `trackKey` names a track's source as Edit Subtitles does, which Review opens the dialog on, and is
 * empty for a file. `videoId` is the video the subtitle belongs to, which Review opens on, or
 * null when no video of its media item is known. `factsWaitUrl` is the subscribe address of the
 * extraction a track's cues or a timing comparison wait for, on which the page hears that it can
 * read them, and is empty otherwise. `factsWaitVideo` is the video that extraction reads, whose
 * id the extraction's end names. `justMarked` is true for a row that a mark or Ignore answers with, which reads "Checked just
 * now" or "Ignored just now" in place of when it was listed. `download` is what the subtitle manager recorded of the subtitle's
 * download, and `downloadOwed` says that nothing is stored yet and a subtitle manager connection
 * can answer, so the row says that the history is not read yet, and the page asks for the row
 * once after it is drawn, which has the background read it. `request` is the newest request
 * the page sent a subtitle manager for the row, and `asksManager` says that the row is a subtitle
 * file that Bazarr's trigger listed or a subtitle manager's history holds, as
 * {@see SubtitleManagerOffer::offers()} says, and a subtitle manager connection is turned on, so
 * the row offers Ask Bazarr to Sync, and Delete and Blacklist unless someone uploaded the subtitle
 * in the subtitle manager. `refusal` is why Library Access turns both requests off, such as Read
 * Only, or empty. `downloadAgainAt` is when the background asks the subtitle manager again about
 * a row whose last read no subtitle manager answered, as a UTC datetime, or null. `speech` is what
 * the check of the subtitle against the speech of its video found, or null when none was asked
 * for. `offersSpeechCheck` says that Tabularr can check the subtitle against the audio and no
 * check is kept, so the row offers Check Against Audio beside Audio not checked, and `speechHint` says that the row also says that the
 * check can run by itself, because Check New Subtitles Against the Audio is not For Every New
 * Subtitle. `managerConnected` says that a subtitle manager connection is turned on, so every
 * waiting row shows Delete and Blacklist, on or off.
 */
final readonly class NewSubtitlePageRow
{
    /** @param array<string, string> $fileLanguages */
    public function __construct(
        public NewSubtitleListing $listing,
        public NewSubtitlesView $status,
        public string $episodeTitle,
        public string $languageCode,
        public string $languageName,
        public bool $forced,
        public bool $default,
        public bool $hearingImpaired,
        public string $trackTitle,
        public string $trackKey,
        public NewSubtitleAlerts $alerts,
        public ?string $ignoredAt = null,
        public bool $justMarked = false,
        public ?int $videoId = null,
        public bool $commentary = false,
        public string $factsWaitUrl = '',
        public ?int $factsWaitVideo = null,
        public ?SubtitleDownloadRecord $download = null,
        public bool $downloadOwed = false,
        public ?SubtitleManagerRequest $request = null,
        public bool $asksManager = false,
        public string $refusal = '',
        public ?string $downloadAgainAt = null,
        public string $videoFileName = '',
        public string $videoEdition = '',
        public string $videoRelease = '',
        public bool $videoNamedByFile = false,
        public string $labelWaitUrl = '',
        public ?SpeechCheck $speech = null,
        public bool $offersSpeechCheck = false,
        public bool $speechHint = false,
        public string $managerConnection = '',
        public bool $managerConnected = false,
        public array $fileLanguages = [],
    ) {}

    /** @return array<string, string> The name of each language the row shows, by its lowercase code, or none. */
    public function languages(): array
    {
        return $this->fileLanguages !== [] ? $this->fileLanguages : ($this->languageCode === '' ? [] : [$this->languageCode => $this->languageName]);
    }

    public function withJustMarked(): self
    {
        return clone($this, ['justMarked' => true]);
    }

    /**
     * The row that says the subtitle manager's history for its subtitle is not read yet, and when
     * Tabularr asks again after a read that failed, with every other field kept.
     */
    public function withDownloadOwed(?string $againAt): self
    {
        return clone($this, ['downloadOwed' => true, 'downloadAgainAt' => $againAt]);
    }

    /** The row of a page while a subtitle manager connection is turned on, so it shows Delete and Blacklist, on or off. */
    public function withManagerConnected(): self
    {
        return clone($this, ['managerConnected' => true]);
    }

    /**
     * Why the row's Delete and Blacklist is off, which its tooltip says, or empty while the button
     * is on: the refusal of Library Access, a subtitle inside the video, a request on its way, an
     * upload, a history not read yet, or a subtitle no subtitle manager downloaded.
     */
    public function rejectOff(): string
    {
        if ($this->offersReject()) {
            return $this->refusal;
        }
        if ($this->listing->isTrack()) {
            return NameMark::fromStars('No subtitle manager offers *Delete and Blacklist* for a subtitle inside the video.');
        }
        if ($this->waitsForManager()) {
            return 'Tabularr waits for ' . $this->managerName() . ' to answer the request it sent for this subtitle.';
        }
        if ($this->download?->isUpload() ?? false) {
            return SubtitleManagerOffer::UPLOAD_NOT_BLACKLISTED;
        }
        if ($this->downloadOwed) {
            return NameMark::fromStars('No subtitle manager offers *Delete and Blacklist* for this subtitle yet, because Tabularr has not read the subtitle manager\'s history of it.');
        }

        return NameMark::fromStars('No subtitle manager offers *Delete and Blacklist* for this subtitle, because no subtitle manager downloaded it.');
    }

    /** Why the row's Move to Trash is off, which its tooltip says, or empty while the button is on: a subtitle inside the video has no file of its own. */
    public function trashOff(): string
    {
        return $this->listing->isTrack() ? NameMark::fromStars('A subtitle inside the video is removed with *Edit Tracks*, because it has no file of its own to move to the trash.') : '';
    }

    /** The row whose request on its way names the connection the run that sends it asks. */
    public function withManagerConnection(string $name): self
    {
        return clone($this, ['managerConnection' => $name]);
    }

    /** Whether the row says that the check against the speech waits for Read Audio for Subtitle Checks. */
    public function speechWaits(): bool
    {
        return $this->speech?->kind() === SpeechCheckKind::Waiting;
    }

    /** Whether the row offers Sync to Audio: a waiting row whose check against the speech found a change. */
    public function offersSpeechSync(): bool
    {
        return $this->isWaiting() && $this->speech !== null && $this->speech->kind()->hasChange();
    }

    /**
     * The two lines of the Video cell, which says which of the group's videos the subtitle belongs
     * to, because the group's heading already names the title. An episode gives its number, such
     * as S02E01, over its title. A movie, and a series video Tabularr has not linked to an episode,
     * gives its edition, such as Extended Cut, over its release, such as Bluray-1080p, or the
     * release alone when it has no edition, so the cell tells two videos of a movie apart and is
     * never empty while anything holds either. The second line is empty when there is nothing for it.
     *
     * @return array{string, string}
     */
    public function videoLines(): array
    {
        $episode = NewSubtitleRowText::episode($this->listing);
        if ($episode !== '') {
            return [$episode, $this->episodeTitle];
        }
        if ($this->videoEdition !== '') {
            return [$this->videoEdition, $this->videoRelease];
        }

        return [$this->videoRelease, ''];
    }

    /**
     * The line under a subtitle file's language: the end of its name after its video's name, such
     * as `.en.sdh.srt`, or its whole name when it does not start with the video's name.
     */
    public function nameAfterVideo(): string
    {
        return NewSubtitleRowText::nameAfterVideo($this->listing->fileName, $this->videoFileName === '' ? null : $this->videoFileName);
    }

    /**
     * The name of the subtitle manager whose history holds the subtitle, such as Bazarr, whatever
     * listed the row, as {@see SubtitleManagerOffer::managerName()} says.
     */
    public function managerName(): string
    {
        return SubtitleManagerOffer::managerName($this->download);
    }

    /**
     * Whether the row offers Delete and Blacklist: a waiting file the subtitle manager holds, with
     * no request on its way, that nobody uploaded in the subtitle manager, as
     * {@see SubtitleManagerOffer::offersReject()} says.
     */
    public function offersReject(): bool
    {
        return $this->asksNow() && SubtitleManagerOffer::offersReject($this->listing, $this->download);
    }

    /**
     * Whether the row offers Ask Bazarr to Sync: a waiting file the subtitle manager holds, an
     * upload included, with no request on its way, except a forced subtitle, which holds a few
     * signs and lines of foreign speech that a sync with the whole sound of the video can pull out
     * of place.
     */
    public function offersResync(): bool
    {
        return $this->asksNow() && !$this->forced;
    }

    /** Whether the row may ask its subtitle manager now: it offers the requests, waits, and has no request on its way. */
    private function asksNow(): bool
    {
        return $this->asksManager && $this->isWaiting() && !($this->request?->waits() ?? false);
    }

    /** Whether a request to the subtitle manager is on its way for the row. */
    public function waitsForManager(): bool
    {
        return $this->request?->waits() ?? false;
    }

    /**
     * What the row says of its newest request to the subtitle manager: that it waits, or how it
     * ended, or '' when the row has no request or the request was a delete that ended, which takes
     * the row off the page.
     */
    public function requestLine(): string
    {
        $request = $this->request;
        if ($request === null) {
            return '';
        }
        $manager = $this->managerConnection !== '' ? $this->managerConnection : $this->managerName();

        return match (true) {
            $request->waits() && $request->action === SubtitleManagerRequestAction::Reject => 'Waiting for ' . $manager . ' to delete and blacklist this subtitle and to search for another.',
            $request->waits() => 'Waiting for ' . $manager . ' to sync this subtitle with the sound of its video.',
            default => $request->message,
        };
    }

    /** Whether the newest request ended without doing what it asked. */
    public function requestFailed(): bool
    {
        return $this->request?->state === SubtitleManagerRequestState::Failed;
    }

    /**
     * The short alert of a request that ended without doing what it asked. The row shows it in
     * the place of the sentence, which a toast said when the request ended and the alert's
     * tooltip keeps.
     */
    public function requestFailedLabel(): string
    {
        return $this->request?->action === SubtitleManagerRequestAction::Reject ? 'Not blacklisted' : 'Not synced';
    }

    /**
     * The address of the compare of the subtitle before and after the sync the newest request
     * asked for, or '' when the request is no sync that ended, or kept nothing to compare with.
     */
    public function syncCompareUrl(): string
    {
        $request = $this->request;

        return $request !== null && $request->action === SubtitleManagerRequestAction::Resync && $request->state === SubtitleManagerRequestState::Done && $request->keptBefore
            ? '/partials/new-subtitles/requests/' . $request->id . '/compare'
            : '';
    }

    /** What the row says of the subtitle's download, or null when it says nothing. */
    public function downloadText(): ?NewSubtitleDownload
    {
        if ($this->download === null) {
            return null;
        }
        $text = new NewSubtitleDownload($this->download, $this->managerName());

        return $text->line() === '' ? null : $text;
    }

    /**
     * What the row says while the background has not read the subtitle manager's history for its
     * subtitle yet, which is the manager's name after an hourglass, or '' once a read is stored. It
     * is that short because it sits on the line of when the subtitle was listed, which keeps the
     * row as high as it is after a read that found nothing, so the rows below it do not move when
     * the read lands, and its tooltip says the whole sentence.
     */
    public function downloadWaitLine(): string
    {
        return $this->downloadOwed ? $this->managerName() : '';
    }

    /**
     * Whether no subtitle manager answered the last read of this row's history, so the row's
     * short line leads with a warning sign in place of the hourglass, and its tooltip says that and
     * when Tabularr asks again, because the words do not fit beside the time.
     */
    public function downloadFailed(): bool
    {
        return $this->downloadOwed && $this->downloadAgainAt !== null;
    }

    /**
     * The whole sentence of {@see self::downloadWaitLine()} while {@see self::downloadFailed()},
     * which its tooltip says, with the time Tabularr asks again as the page shows a time.
     */
    public function downloadAgainSentence(string $time): string
    {
        return 'Tabularr could not read ' . $this->managerName() . "'s history for this subtitle the last time it asked, so it asks again at " . $time . NameMark::fromStars('. The *Events* page says why.');
    }

    /** The whole sentence of {@see self::downloadWaitLine()}, which its tooltip says. */
    public function downloadWaitSentence(): string
    {
        $manager = $this->managerName();

        return 'Tabularr has not read ' . $manager . "'s history for this subtitle yet. It reads it in the background, and this row then names the provider and the score if "
            . $manager . ' downloaded the subtitle.';
    }

    /** Whether the page asks for this row again after it is drawn, to read its subtitle or to have the background read its download. */
    public function readsAfterDrawing(): bool
    {
        return !$this->alerts->read || $this->downloadOwed;
    }

    /**
     * The flags the Flags column draws, each with whether it is on, in the order of
     * {@see TrackFlag}: Forced, Default, Hearing impaired, and Commentary. The other flags of
     * Edit Tracks say nothing a subtitle's name or MediaInfo reads for New Subtitles.
     *
     * @return list<array{flag: TrackFlag, on: bool}>
     */
    public function flags(): array
    {
        $flags = [];
        foreach (TrackFlag::cases() as $flag) {
            $on = match ($flag) {
                TrackFlag::Forced => $this->forced,
                TrackFlag::Default => $this->default,
                TrackFlag::HearingImpaired => $this->hearingImpaired,
                TrackFlag::Commentary => $this->commentary,
                default => null,
            };
            if ($on !== null) {
                $flags[] = ['flag' => $flag, 'on' => $on];
            }
        }

        return $flags;
    }

    public function isWaiting(): bool
    {
        return $this->status === NewSubtitlesView::Waiting;
    }

    /**
     * The address Review opens Edit Subtitles at: the subtitle's own video, with the subtitle
     * checked and the strip of this row, and with a Basic Sync speed and offset when they are
     * named, which open Basic Sync with them filled in, and with the step of an alert when one
     * is named, which opens the dialog on that step. The check of an alert that opens its step
     * with options of its own is named too, as Text errors opens Fix with only the options that
     * repair a text error and Long lines with Wrap Long Lines alone. The values Label's row of the subtitle opens with are named too, as a
     * detected language sets the row's language. A subtitle file whose video is not known opens on
     * its folder.
     *
     * @param array<string, string> $labelValues the values of Label's row, by field, which only Label opens with
     */
    public function reviewUrl(string $speed = '', ?int $offsetMs = null, ?SubtitleAction $step = null, ?SubtitleContentCheck $check = null, array $labelValues = []): string
    {
        $row = $this->listing;
        $pairs = match (true) {
            $row->isTrack() => [['file_ids[]', (string) $row->mediaFileId], ...($this->trackKey === '' ? [] : [['opened_keys[]', $this->trackKey]])],
            $this->videoId !== null => [['file_ids[]', (string) $this->videoId], ['opened_ids[]', (string) $row->mediaFileId]],
            default => [['folder_path', dirname($row->filePath)], ['opened_ids[]', (string) $row->mediaFileId]],
        };
        $pairs[] = ['new_subtitle', (string) $row->id];
        if ($step !== null) {
            $pairs[] = ['step', $step->value];
        }
        if ($step === SubtitleAction::Fix && SubtitleFixChecks::fixOptionsFor($check) !== []) {
            $pairs[] = ['check', $check->value ?? ''];
        }
        if ($step === SubtitleAction::Label) {
            foreach ($labelValues as $field => $value) {
                $pairs[] = ['label_' . $field, $value];
            }
        }
        if ($speed !== '' || $offsetMs !== null) {
            $pairs[] = ['speed', $speed !== '' ? $speed : 'none'];
        }
        if ($offsetMs !== null) {
            $pairs[] = ['offset', (string) $offsetMs];
        }

        return '/partials/subtitles?' . implode('&', array_map(static fn(array $pair): string => $pair[0] . '=' . rawurlencode($pair[1]), $pairs));
    }

    /**
     * The address of the Delete dialog for this row's subtitle, locked to Files, so the dialog
     * offers no Folders or Titles mode that would also move the video beside the subtitle.
     */
    public function trashUrl(): string
    {
        return '/partials/ctx-dialog/trash?' . http_build_query([
            'files' => [$this->listing->mediaFileId],
            'library_ids' => '__all__',
            'new_subtitle' => (string) $this->listing->id,
            'files_locked' => '1',
        ], '', '&', PHP_QUERY_RFC3986);
    }
}
