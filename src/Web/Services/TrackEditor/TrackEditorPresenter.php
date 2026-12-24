<?php

declare(strict_types=1);

namespace App\Web\Services\TrackEditor;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Files\FileExtension;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Rename\ArrMediaInfoFormatter;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\DetailedMediaInfoField;
use App\MediaInfo\DetailedMediaInfoNeed;
use App\MediaInfo\Display\MediaInfoDisplayLabels;
use App\MediaInfo\FastReadFacts;
use App\MediaInfo\MediaInfoParseSpeed;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\VideoResolution;
use App\MediaProcessing\Formats\VideoContainers;
use App\MediaTable\Presets\UiPresetRepository;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Plans\TrackEditEntry;
use App\Tasks\SubtitleApply\SubtitleApplyGates;
use App\Tasks\TrackEdit\Issues\TrackIssue;
use App\Tasks\TrackEdit\Issues\TrackIssueCode;
use App\Tasks\TrackEdit\Issues\TrackOutputProjectionFactory;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TitleFormat\TrackTitleDisplay;
use App\Tasks\TrackEdit\TitleFormat\TrackTitleTokens;
use App\Tasks\TrackEdit\TrackEditConversion;
use App\Tasks\TrackEdit\TrackFileSnapshot;
use App\Tasks\TrackEdit\TrackSnapshot;
use App\Tasks\TrackEdit\TrackSnapshotService;
use App\Tasks\User\Convert\EditTracks;
use App\Web\Presenters\TaskPresetMenuOption;
use App\Web\Services\FileIconService;
use App\Web\Services\PathActionPlanBuilder;
use App\Web\ValueCatalogs\LanguageCatalog;

final class TrackEditorPresenter
{
    /** @var list<string> */
    public const array SUPPORTED_CONTAINERS = VideoContainers::EDIT_TRACKS;

    public function __construct(
        private readonly MediaFileRepository  $mediaFileRepository,
        private readonly MediaInfoRepository  $mediainfoRepository,
        private readonly TaskPresetRepository $taskPresetRepository,
        private readonly TrackSnapshotService $trackSnapshotService,
        private readonly LanguageUtils        $languageUtils,
        private readonly ResultHandler        $resultHandler,
        private readonly UiPresetRepository   $uiPresetRepository,
        private readonly Config               $config,
        private readonly FileIconService      $fileIconService,
        private readonly LanguageCatalog      $languageCatalog,
        private readonly TrackIssueEvaluationService $issueService,
        private readonly TaskRegistry $taskRegistry,
    ) {}

    /**
     * A read that fails is {@see PathActionPlanBuilder::DATABASE_SILENT} for the whole
     * selection, because a file the database did not answer about is not one the library lost.
     *
     * @param list<int> $fileIds
     * @return Result<list<array{mediaFileId:int,path:string,filename:string,container:string,iconHtml:string,supported:bool,converts:bool,reason:string,fastRead:bool,issues:list<array<string,mixed>>,analysis?:list<array<string,mixed>>,tracks:list<array<string,mixed>>}>>
     */
    public function fileViews(array $fileIds): Result
    {
        $views = [];
        $iconMap = $this->fileIconService->buildExtensionMap();
        foreach ($fileIds as $fileId) {
            $read = $this->mediaFileRepository->findFileById($fileId);
            if ($read->isFailure()) {
                return PathActionPlanBuilder::silentWhenFailed($read);
            }
            $file = $read->getValue();
            if ($file === null || $file->deletedAt !== null || $file->filePath === '') {
                continue;
            }
            $container = strtolower(FileExtension::of($file->filePath));
            $base = [
                'mediaFileId' => $fileId,
                'path'        => $file->filePath,
                'filename'    => basename($file->filePath),
                'container'   => $container,
                // The same per-extension icon the filename column draws, so a file
                // heading carries the color the user already reads that extension by.
                'iconHtml'    => $this->fileIconService->renderIconHtml(
                    $this->fileIconService->resolveIconSpec($container, $iconMap),
                ),
            ];
            $converts = TrackEditConversion::isUnsupportedVideo($file->filePath);
            if (!$converts && !in_array($container, self::SUPPORTED_CONTAINERS, true)) {
                $views[] = $base + ['supported' => false, 'converts' => false, 'reason' => self::unsupportedReason($file->filePath, $container), 'fastRead' => false, 'issues' => [], 'tracks' => []];
                continue;
            }
            $record = $this->loadRecord($fileId);
            if (!$record instanceof MediaInfoRecord) {
                $views[] = $base + ['supported' => false, 'converts' => false, 'reason' => NameMark::fromStars('The tracks of this file have not been read. Scan it, then open *Edit Tracks* again.'), 'fastRead' => false, 'issues' => [], 'tracks' => []];
                continue;
            }

            $tracks = $this->projectTracks($record);
            $issues = [];
            $analysis = [];
            $snapshot = $this->trackSnapshotService
                ->fromMediaInfo($record, $fileId, $file->filePath, $container, $file->originalLanguage)
                ->log($this->resultHandler, __METHOD__);
            if ($snapshot->isFailure()) {
                $issues[] = new TrackIssue(TrackIssueCode::ProjectionUnavailable, $fileId, [], 'The tracks could not be checked. They are listed as MediaInfo read them.');
            } else {
                $edited = $snapshot->getValue()->asEdited();
                $tracks = $this->projectSnapshot($edited, $record);
                $report = $this->issueService->evaluate(TrackOutputProjectionFactory::source($edited));
                $issues = $report->issues;
                $analysis = $report->analysis[$fileId] ?? [];
            }
            $views[] = $base + [
                'supported'        => true,
                // Whether an edit of the file is made in an MKV, because its own container holds none.
                'converts'         => $converts,
                'reason'           => '',
                'fastRead'         => $this->canShowAWrongFact($record, $fileId),
                'issues'           => TrackIssuePresenter::payload($issues),
                'analysis'         => $analysis,
                'tracks'           => $tracks,
            ];
        }
        return Result::successWithArray($views);
    }

    /**
     * Whether the row the tracks are listed from is a fast read that can hold a wrong codec, channel
     * layout, or HDR format for one of them, which the list then says. A row whose read fails counts as
     * one that cannot, because the list is only a page that shows what is stored.
     */
    private function canShowAWrongFact(MediaInfoRecord $record, int $mediaFileId): bool
    {
        if ($record->general?->parseSpeed !== MediaInfoParseSpeed::Fast) {
            return false;
        }
        $read = $this->mediainfoRepository->fastReadTracks($mediaFileId)->log($this->resultHandler, __METHOD__);
        $fast = $read->isSuccess() ? $read->getValue() : null;
        $shown = DetailedMediaInfoNeed::ofEveryTrack(DetailedMediaInfoField::AudioFormat, DetailedMediaInfoField::AudioChannelLayout, DetailedMediaInfoField::VideoHdrFormat);

        return is_array($fast) && FastReadFacts::canHideAny($shown, $fast['audio'], $fast['video']);
    }

    /** Why a file is listed with no tracks to edit. */
    private static function unsupportedReason(string $path, string $container): string
    {
        return TrackEditConversion::isUnreadableVideo($path)
            ? str_replace('{container}', strtoupper($container), TrackEditConversion::CANNOT_CONVERT) . '.'
            : SubtitleApplyGates::TRACK_EDIT_CONTAINER;
    }

    /**
     * The base languages and the common regional tags of the language catalog, as the Edit
     * Tracks picker draws them: each entry writes its code and then its name, as a track's
     * Language field shows them, such as `yi Yiddish`, `pt-BR Portuguese (Brazil)`, and
     * `en-US English (United States)`.
     *
     * @return list<array{value:string,label:string}>
     */
    public function languageOptions(): array
    {
        $options = [];
        foreach ($this->languageCatalog->baseLanguages() as $entry) {
            $options[] = ['value' => $entry->value, 'label' => LanguageCatalog::pickerLabel($entry->value, $entry->label)];
        }
        $names = $this->languageUtils->regionalTagNames();
        foreach ($this->languageCatalog->commonRegionalTags() as $entry) {
            $options[] = ['value' => $entry->value, 'label' => isset($names[$entry->value]) ? LanguageCatalog::pickerLabel($entry->value, $names[$entry->value]) : $entry->value];
        }
        return $options;
    }

    /** @return list<array{id:int,label:string,menu:array<string, string>}> */
    public function presetOptions(): array
    {
        $result = $this->taskPresetRepository->listAll()->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return [];
        }
        $options = [];
        foreach ($result->getValue() as $preset) {
            if ($preset->taskKey === $this->taskRegistry->keyFor(EditTracks::class)) {
                $options[] = ['id' => $preset->id, 'label' => $preset->presetName, 'menu' => TaskPresetMenuOption::of($preset)];
            }
        }
        return $options;
    }

    /** @return array<string, mixed> */
    public function entry(TrackEditEntry $entry): array
    {
        $tracks = [];
        foreach ($entry->tracks as $spec) {
            $flags = [];
            foreach ($spec->flags as $name => $edit) {
                $flags[$name] = $edit->value;
            }
            $tracks[] = [
                'source_stream_order' => $spec->sourceStreamOrder,
                'uid'                 => $spec->uid,
                'stream_kind'         => $spec->streamKind->value,
                'language_edit'       => $spec->languageEdit,
                'title_edit'          => [
                    'operation'   => $spec->titleEdit->operation,
                    'value'       => $spec->titleEdit->value,
                    'pattern'     => $spec->titleEdit->pattern,
                    'replacement' => $spec->titleEdit->replacement,
                    'flags'       => $spec->titleEdit->flags,
                ],
                'flags'               => $flags,
            ];
        }
        return [
            'media_file_id' => $entry->mediaFileId,
            'path'          => $entry->path,
            'container'     => $entry->container,
            'tracks'        => $tracks,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function projectTracks(MediaInfoRecord $record): array
    {
        $rows = [];
        foreach ($record->videoTracks as $track) {
            $rows[] = $this->baseTrack($track, 'video', $this->videoSpec($track));
        }
        foreach ($record->audioTracks as $track) {
            $rows[] = $this->baseTrack($track, 'audio', $this->audioSpec($track));
        }
        foreach ($record->textTracks as $track) {
            $rows[] = $this->baseTrack($track, 'text', $this->subtitleSpec($track));
        }
        usort($rows, static fn(array $left, array $right): int => Cast::toInt($left['id']) <=> Cast::toInt($right['id']));
        return $rows;
    }

    /**
     * @param list<string> $spec
     * @return array<string, mixed>
     */
    private function baseTrack(MediaInfoVideo|MediaInfoAudio|MediaInfoText $track, string $type, array $spec): array
    {
        return [
            'id'          => $track->streamOrder ?? $track->trackId ?? 0,
            'uid'         => (string) ($track->uniqueId ?? ''),
            'type'        => $type,
            'codec'       => $this->codecDisplay($type, $track->format, $track instanceof MediaInfoAudio ? $track->formatProfile : null),
            'codec_raw'   => (string) ($track->format ?? ''),
            'language'    => (string) ($track->language ?? $track->languageNormalized ?? ''),
            'title'       => (string) ($track->title ?? ''),
            'default'     => $track->default ?? false,
            'forced'      => $track->forced ?? false,
            'flag_states' => $this->flagStates($track->default, $track->forced),
            'spec'        => $spec,
            'spec_titles' => $this->specTitles($track),
            'title_tokens' => $this->titleTokensFromTrack($track),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function projectSnapshot(TrackFileSnapshot $snapshot, MediaInfoRecord $record): array
    {
        $rows = [];
        foreach ($snapshot->tracks as $track) {
            $flags = [];
            foreach ($track->flags as $name => $state) {
                $flags[$name] = $state->value() === null ? 'unknown' : ($state->value() ? 'on' : 'off');
            }
            $source = $this->sourceTrack($record, $track);
            $profile = $source instanceof MediaInfoAudio ? $source->formatProfile : null;
            $rows[] = [
                'id'          => $track->streamOrder,
                'uid'         => $track->uid ?? '',
                'type'        => $track->streamKind->value,
                'codec'       => $this->codecDisplay($track->streamKind->value, $track->format, $profile),
                'codec_raw'   => $track->format,
                'language'    => $track->rawLanguage,
                'title'       => $track->title,
                'default'     => $track->flag('default')->value() ?? false,
                'forced'      => $track->flag('forced')->value() ?? false,
                'flag_states' => $flags,
                'spec'        => $this->specForSnapshotTrack($record, $track),
                'spec_titles' => $this->specTitles($source),
                'title_tokens' => $this->titleTokensForSnapshotTrack($record, $track),
            ];
        }
        return $rows;
    }

    /**
     * Resolve the title-format token display values for a snapshot track from
     * its originating MediaInfo stream, mirroring {@see specForSnapshotTrack()}.
     *
     * @return array<string, string>
     */
    private function titleTokensForSnapshotTrack(MediaInfoRecord $record, TrackSnapshot $snapshot): array
    {
        $sourceTrack = $this->sourceTrack($record, $snapshot);
        return $sourceTrack === null ? $this->titleTokensFromTrack(null) : $this->titleTokensFromTrack($sourceTrack);
    }

    /**
     * The per-row title-format token display values, emitted as data-* attributes
     * the client resolver reads. Every key is always present; a value is
     * the empty string when it does not apply to the stream kind or is unknown.
     *
     * @return array<string, string>
     */
    private function titleTokensFromTrack(MediaInfoVideo|MediaInfoAudio|MediaInfoText|null $track): array
    {
        $data = [
            'codec_display' => '',
            'codec_full'    => '',
            'channels'      => '',
            'channel_mode'  => '',
            'channel_layout' => '',
            'bitrate'       => '',
            'sample_rate'   => '',
            'bit_depth'     => '',
            'resolution'    => '',
            'hdr'           => '',
        ];
        if ($track === null) {
            return $data;
        }
        $codec = TrackTitleDisplay::codec(
            (string) ($track->format ?? ''),
            $track instanceof MediaInfoAudio ? $track->formatProfile : null,
            $track instanceof MediaInfoAudio ? $track->formatCommercialIfAny : null,
            $track instanceof MediaInfoAudio ? $track->codecId : null,
        );
        $data['codec_display'] = $codec;
        if ($track instanceof MediaInfoAudio) {
            $data['codec_full'] = TrackTitleDisplay::codecFull($track->formatCommercialIfAny, $codec);
            // The {channels} token is the numeric summary ("2.0", "5.1").
            // The raw layout belongs to {channel_layout}.
            $data['channels'] = TrackTitleDisplay::channelSummary($track->channels);
            $data['channel_mode'] = TrackTitleDisplay::channelMode($track->channels);
            $data['channel_layout'] = trim((string) ($track->channelLayout ?? ''));
            $data['bitrate'] = $this->bitrateDisplay($track->bitRate);
            $data['sample_rate'] = $this->sampleRateDisplay($track->samplingRate);
            $data['bit_depth'] = $this->bitDepthDisplay($track->bitDepth);
        } elseif ($track instanceof MediaInfoVideo) {
            $data['resolution'] = $this->resolutionDisplay($track);
            $data['hdr'] = trim((string) ($track->hdrFormat ?? ''));
            $data['bit_depth'] = $this->bitDepthDisplay($track->bitDepth);
        }
        return $data;
    }

    private function bitrateDisplay(?int $bitRate): string
    {
        return $bitRate !== null && $bitRate > 0 ? (int) round($bitRate / 1000) . ' kbps' : '';
    }

    private function sampleRateDisplay(?int $samplingRate): string
    {
        if ($samplingRate === null || $samplingRate <= 0) {
            return '';
        }
        return round($samplingRate / 1000, $samplingRate % 1000 === 0 ? 0 : 1) . ' kHz';
    }

    private function bitDepthDisplay(?int $bitDepth): string
    {
        return $bitDepth !== null && $bitDepth > 0 ? $bitDepth . '-bit' : '';
    }

    /** The track's resolution as {@see VideoResolution} names it, or '' for a track with no size. */
    private function resolutionDisplay(MediaInfoVideo $track): string
    {
        return VideoResolution::ofTrack($track) ?? '';
    }

    /**
     * Modal-level title-format config: the token picker catalog, the premade
     * formats, the saved user formats, and the names `{language_name}` writes, so the
     * client can re-resolve the token as a user edits a language. Those names hold each
     * regional tag with its region, such as `English (United States)` for en-US, which
     * the Language field and the Select bar read as well.
     *
     * @return array{tokens: list<array{id:string,label:string,description:string,kinds:list<string>}>, premades: list<array{name:string,template:string}>, saved: list<array{id:string,name:string,template:string}>, languageNames: array<string,string>, regionalNames: array<string,string>}
     */
    public function titleFormatConfig(): array
    {
        return [
            'tokens'        => TrackTitleTokens::catalog(),
            'premades'      => SettingsRegistry::TRACK_TITLE_PREMADE_FORMATS,
            'saved'         => $this->savedTitleFormats(),
            'languageNames' => $this->languageUtils->trackTitleNameMap(),
            'regionalNames' => $this->languageUtils->regionalTagNames(),
        ];
    }

    /**
     * Saved user title formats from ui_presets.
     *
     * @return list<array{id:string,name:string,template:string}>
     */
    private function savedTitleFormats(): array
    {
        $result = $this->uiPresetRepository->getTrackTitleFormats()->log($this->resultHandler, __METHOD__);
        return $result->isFailure() ? [] : $result->getValue();
    }

    /**
     * Project display-only chips from the stored MediaInfo model that produced
     * the canonical snapshot. These values are not needed by task execution,
     * so the snapshot does not retain them.
     *
     * @return list<string>
     */
    private function specForSnapshotTrack(MediaInfoRecord $record, TrackSnapshot $snapshot): array
    {
        $sourceTrack = $this->sourceTrack($record, $snapshot);
        if ($sourceTrack instanceof MediaInfoVideo) {
            return $this->videoSpec($sourceTrack);
        }
        if ($sourceTrack instanceof MediaInfoAudio) {
            return $this->audioSpec($sourceTrack);
        }
        if ($sourceTrack instanceof MediaInfoText) {
            return $this->subtitleSpec($sourceTrack);
        }
        return [];
    }

    /**
     * Resolve the original MediaInfo stream for a snapshot by UID, then by
     * the normalized stream order used by TrackSnapshotService.
     */
    private function sourceTrack(MediaInfoRecord $record, TrackSnapshot $snapshot): MediaInfoVideo|MediaInfoAudio|MediaInfoText|null
    {
        $tracks = match ($snapshot->streamKind) {
            StreamKind::Video => $record->videoTracks,
            StreamKind::Audio => $record->audioTracks,
            StreamKind::Text => $record->textTracks,
        };
        foreach ($tracks as $index => $track) {
            if ($snapshot->uid !== null && $snapshot->uid !== '' && $track->uniqueId === $snapshot->uid) {
                return $track;
            }
            $order = $track->streamOrder ?? $track->trackId ?? $index;
            if ($order === $snapshot->streamOrder) {
                return $track;
            }
        }
        return null;
    }

    /** @return array<string, string> */
    private function flagStates(?bool $default, ?bool $forced): array
    {
        return [
            'default'          => $default === null ? 'unknown' : ($default ? 'on' : 'off'),
            'forced'           => $forced === null ? 'unknown' : ($forced ? 'on' : 'off'),
            'enabled'          => 'unknown',
            'hearing_impaired' => 'unknown',
            'visual_impaired'  => 'unknown',
            'commentary'       => 'unknown',
            'original'         => 'unknown',
        ];
    }

    /** @return list<string> */
    private function audioSpec(MediaInfoAudio $track): array
    {
        $parts = [];
        // The Info chip uses the same numeric summary as the {channels} token, so a
        // stereo track reads "2.0" rather than its raw layout ("L R").
        $label = TrackTitleDisplay::channelSummary($track->channels);
        if ($label !== '') {
            $parts[] = $label;
        }
        if ($track->samplingRate !== null && $track->samplingRate > 0) {
            $parts[] = round($track->samplingRate / 1000, $track->samplingRate % 1000 === 0 ? 0 : 1) . ' kHz';
        }
        if ($track->bitDepth !== null && $track->bitDepth > 0) {
            $parts[] = $track->bitDepth . '-bit';
        }
        $commercial = TrackTitleDisplay::codecFull($track->formatCommercialIfAny, '');
        if ($commercial !== '') {
            $parts[] = $commercial;
        }
        return $parts;
    }

    /** @return list<string> */
    private function videoSpec(MediaInfoVideo $track): array
    {
        $parts = [];
        $resolution = $this->resolutionDisplay($track);
        if ($resolution !== '') {
            $parts[] = $resolution;
        }
        if ($track->frameRate !== null && $track->frameRate > 0) {
            $parts[] = (rtrim(rtrim(number_format($track->frameRate, 3), '0'), '.') ?: (string) $track->frameRate) . ' fps';
        }
        if ($track->bitDepth !== null && $track->bitDepth > 0) {
            $parts[] = $track->bitDepth . '-bit';
        }
        $hdr = $this->dynamicRangeFact($track);
        if ($hdr !== null) {
            $parts[] = $hdr['text'];
        }
        return $parts;
    }

    /**
     * The tooltips of a row's facts, keyed by a fact's text, for the facts whose text is not
     * the whole of what MediaInfo says. The view gives every other fact its own text.
     *
     * @return array<string, string>
     */
    private function specTitles(MediaInfoVideo|MediaInfoAudio|MediaInfoText|null $track): array
    {
        $hdr = $track instanceof MediaInfoVideo ? $this->dynamicRangeFact($track) : null;
        if ($hdr === null || $hdr['text'] === $hdr['title']) {
            return [];
        }
        return [$hdr['text'] => $hdr['title']];
    }

    /**
     * A video's dynamic range as a fact: the short name the Media Table's detail panel and the
     * file names use, such as "DV HDR10" or "HDR10", with MediaInfo's whole text as its tooltip.
     * The short name is read from the HDR format and its compatibility together, because
     * MediaInfo names an HDR10 video "SMPTE ST 2086" and says HDR10 only in the compatibility.
     * A format with no short name shows MediaInfo's text, so the fact never disappears.
     *
     * @return array{text: string, title: string}|null
     */
    private function dynamicRangeFact(MediaInfoVideo $track): ?array
    {
        $format = trim((string) ($track->hdrFormat ?? ''));
        if ($format === '') {
            return null;
        }
        $compatibility = trim((string) ($track->hdrFormatCompatibility ?? ''));
        $short = ArrMediaInfoFormatter::videoDynamicRangeType(ArrMediaInfoFormatter::hdrFormatWithCompatibility($format, $compatibility));
        return [
            'text'  => $short === '' ? $format : $short,
            'title' => $compatibility === '' ? $format : $format . ', ' . $compatibility,
        ];
    }

    /** @return list<string> */
    private function subtitleSpec(MediaInfoText $track): array
    {
        $parts = [];
        if ($track->elementCount !== null && $track->elementCount > 0) {
            $parts[] = CountFormatter::format($track->elementCount) . ' cues';
        }
        return $parts;
    }

    /**
     * Codec column text for one track.
     *
     * Uses {@see MediaInfoDisplayLabels} when `ui.mediainfo_friendly_labels` is on.
     * The stored format is always emitted beside this as `codec_raw`.
     */
    private function codecDisplay(string $kind, ?string $format, ?string $formatProfile): string
    {
        if (!$this->config->settingBool('ui.mediainfo_friendly_labels')) {
            return (string) ($format ?? '');
        }

        return MediaInfoDisplayLabels::label($kind, $format, $formatProfile) ?? '';
    }

    private function loadRecord(int $fileId): ?MediaInfoRecord
    {
        $result = $this->mediainfoRepository->findRecordByMediaFileId($fileId)
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return null;
        }
        $record = $result->getValue();
        return $record instanceof MediaInfoRecord ? $record : null;
    }
}
