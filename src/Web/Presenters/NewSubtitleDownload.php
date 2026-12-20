<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\DurationFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadAction;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadOutcome;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadRecord;
use App\MediaProcessing\Subtitles\Downloads\SubtitleSyncShift;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;

/**
 * What a New Subtitles row says of the download a subtitle manager recorded for its subtitle:
 * a short line under where the subtitle came from, with the provider and the score, and the
 * sentence its tooltip reads, with what the subtitle matched.
 *
 * A subtitle the history lists for a video whose IDs differ from those of the Sonarr or the
 * Radarr the connection follows says that the subtitle manager follows another one, and a
 * subtitle the history does not list says nothing.
 *
 * When the subtitle manager synced the subtitle with the sound of its video after the download,
 * as Bazarr does with ffsubsync when that is turned on, a second line says what the sync moved,
 * from the sync's own row of the history, such as "Bazarr moved it 1.3 seconds later".
 */
final readonly class NewSubtitleDownload
{
    public function __construct(
        private SubtitleDownloadRecord $record,
        private string $service,
    ) {}

    /** The short line, or '' when the row says nothing of the download. */
    public function line(): string
    {
        return match (true) {
            $this->record->outcome === SubtitleDownloadOutcome::OtherIds => $this->service . ' follows another Sonarr or Radarr',
            $this->record->outcome !== SubtitleDownloadOutcome::Found => '',
            $this->record->action === SubtitleDownloadAction::Uploaded => 'Uploaded in ' . $this->service,
            default => implode(', ', array_filter([$this->record->provider, $this->score()], static fn(string $part): bool => $part !== '')),
        };
    }

    /** The sentences the tooltip reads, or '' when the row says nothing of the download. */
    public function sentence(): string
    {
        $record = $this->record;
        if ($record->outcome === SubtitleDownloadOutcome::OtherIds) {
            return $this->service . ' lists this subtitle for a video whose IDs differ from those of the Sonarr or the Radarr connection that ' . $this->service
                . NameMark::fromStars(' follows on the *Connections* page, so ') . $this->service . ' follows another Sonarr or Radarr, and Tabularr shows no provider or score for the subtitle.';
        }
        if ($record->outcome !== SubtitleDownloadOutcome::Found) {
            return '';
        }
        if ($record->action === SubtitleDownloadAction::Uploaded) {
            return 'Someone uploaded this subtitle in ' . $this->service . ', so it has no provider and no score.';
        }
        $from = $record->provider !== '' ? ' from ' . $record->provider : '';
        $score = $this->score() !== '' ? ' with a score of ' . $this->score() : '';
        $how = match ($record->action) {
            SubtitleDownloadAction::Upgraded => $this->service . ' downloaded this subtitle' . $from . $score . ' as an upgrade of the one before it.',
            SubtitleDownloadAction::ChosenByHand => 'Someone chose this subtitle' . $from . $score . ' in a manual search in ' . $this->service . '.',
            default => $this->service . ' downloaded this subtitle' . $from . $score . '.',
        };
        $matched = ListWords::joined(array_map(self::word(...), $record->matches));
        $missed = ListWords::joined(array_map(self::word(...), $record->missedMatches), 'or');
        $matches = match (true) {
            $matched !== '' && $missed !== '' => ' It matched the ' . $matched . ', and not the ' . $missed . '.',
            $matched !== '' => ' It matched the ' . $matched . '.',
            $missed !== '' => ' It did not match the ' . $missed . '.',
            default => '',
        };

        return $how . $matches;
    }

    /**
     * The label of a sync the subtitle manager ran after the download, "Synced by Bazarr", which
     * stays on one line in the Source column as the line of where the subtitle came from does, or
     * '' when no sync is recorded or it moved nothing a viewer could notice. Its tooltip is
     * {@see syncSentence()}.
     */
    public function syncLine(): string
    {
        return $this->syncWords() === '' ? '' : 'Synced by ' . $this->service;
    }

    /**
     * What the sync did, such as "Bazarr moved it 1.3 seconds later when it synced the subtitle
     * with the sound of the video after the download.", or '' when the row has no sync line.
     */
    public function syncSentence(): string
    {
        $words = $this->syncWords();

        return $words === '' ? '' : $words . ' when it synced the subtitle with the sound of the video after the download.';
    }

    /** What the sync did, such as "Bazarr moved it 1.3 seconds later", or '' when it did nothing a viewer could notice. */
    private function syncWords(): string
    {
        $sync = $this->record->sync;
        if ($sync === null || !$sync->moved() || $this->record->outcome !== SubtitleDownloadOutcome::Found) {
            return '';
        }
        $moved = abs($sync->offsetMs) >= SubtitleSyncShift::UNNOTICED_MS
            ? 'moved it ' . DurationFormatter::offsetWords($sync->offsetMs) . ($sync->offsetMs > 0 ? ' later' : ' earlier')
            : '';
        $sped = $sync->stretched() ? 'changed its speed ' . self::speedWords($sync->scale) : '';

        return $this->service . ' ' . ListWords::joined(array_values(array_filter([$sped, $moved], static fn(string $part): bool => $part !== '')));
    }

    /**
     * A sync's speed change in words: from one frame rate to another when the factor is one of
     * Basic Sync's speeds, such as "from 25 to 23.976 frames a second", and by the factor itself
     * otherwise.
     */
    private static function speedWords(float $scale): string
    {
        foreach (SubtitleSpeed::cases() as $speed) {
            if ($speed !== SubtitleSpeed::None && $speed !== SubtitleSpeed::Custom && abs($speed->factor(1.0) - $scale) < SubtitleSyncShift::UNNOTICED_SCALE) {
                return 'from ' . $speed->label() . ' frames a second';
            }
        }

        return 'by a factor of ' . rtrim(rtrim(number_format($scale, 4, '.', ''), '0'), '.');
    }

    /** The score as Bazarr shows it, such as 91.67%, or '' when it gave none. */
    private function score(): string
    {
        $score = $this->record->score;

        return $score === null ? '' : rtrim(rtrim(number_format($score, 2, '.', ''), '0'), '.') . '%';
    }

    /** A match as Bazarr names it, such as `release_group`, in words. */
    private static function word(string $match): string
    {
        return match ($match) {
            'imdb_id' => 'IMDb ID',
            'tvdb_id' => 'TVDB ID',
            'tmdb_id' => 'TMDB ID',
            'fps' => 'frame rate',
            'hash' => 'file hash',
            default => str_replace('_', ' ', $match),
        };
    }
}
