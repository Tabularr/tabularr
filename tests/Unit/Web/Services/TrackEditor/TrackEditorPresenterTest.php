<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\TrackEditor;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Models\MediaFile;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\MediaInfoParseSpeed;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaTable\Presets\UiPresetRepository;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackSnapshotService;
use App\Web\Services\FileIconService;
use App\Web\Services\TrackEditor\TrackEditorPresenter;
use App\Web\ValueCatalogs\LanguageCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileLookup;

final class TrackEditorPresenterTest extends TestCase
{
    public function testMp4WithDefaultsIntactHasNoBlanketWarning(): void
    {
        $handler = new ResultHandler(self::createStub(LoggerInterface::class));
        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findFileById')->willReturn(FileLookup::found(new MediaFile(
            1,
            10,
            1,
            'C:/library/movie.mp4',
            'movie.mp4',
            'mp4',
            1,
            null,
            1,
            null,
            null,
            '2026-01-01 00:00:00',
            'en',
        )));
        $mediainfo = self::createStub(MediaInfoRepository::class);
        $mediainfo->method('findRecordByMediaFileId')->willReturn(Result::successWithObject(new MediaInfoRecord(
            audioTracks: [new MediaInfoAudio(streamOrder: 0, format: 'AAC', default: true)],
        )));
        $presenter = new TrackEditorPresenter(
            $mediaFiles,
            $mediainfo,
            self::createStub(TaskPresetRepository::class),
            new TrackSnapshotService(new TrackLanguageNormalizer(new LanguageUtils())),
            new LanguageUtils(),
            $handler,
            self::createStub(UiPresetRepository::class),
            $this->configStub(true),
            new FileIconService(),
            new LanguageCatalog(new LanguageUtils()),
            \Tests\Support\TrackIssueTestFactory::checks(),
            new TaskRegistry(),
        );
        $view = $presenter->fileViews([1])->getValue()[0];
        self::assertTrue($view['supported']);
        self::assertNotContains('mp4_defaults_cleared', array_column($view['issues'], 'code'));
    }

    /** An audio file, a subtitle, a disc image, and a file of a disc folder are never converted, so none is offered. */
    #[\PHPUnit\Framework\Attributes\TestWith(['iso', NameMark::OPEN . 'Edit Tracks' . NameMark::CLOSE . ' changes MKV, MP4, M4V, and MOV files only.'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['m2ts', NameMark::OPEN . 'Edit Tracks' . NameMark::CLOSE . ' changes MKV, MP4, M4V, and MOV files only.', 'BDMV/STREAM/'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['wmv', NameMark::OPEN . 'Edit Tracks' . NameMark::CLOSE . ' cannot edit the tracks of a video in the WMV format, because it cannot be converted to MKV.'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['flac', NameMark::OPEN . 'Edit Tracks' . NameMark::CLOSE . ' changes MKV, MP4, M4V, and MOV files only.'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['srt', NameMark::OPEN . 'Edit Tracks' . NameMark::CLOSE . ' changes MKV, MP4, M4V, and MOV files only.'])]
    public function testAFileOfAnotherKindSaysWhatCanBeEdited(string $extension, string $reason, string $folder = ''): void
    {
        $handler = new ResultHandler(self::createStub(LoggerInterface::class));
        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findFileById')->willReturn(FileLookup::found(new MediaFile(
            1,
            10,
            1,
            'C:/library/' . $folder . 'item.' . $extension,
            'item.' . $extension,
            $extension,
            1,
            null,
            1,
            null,
            null,
            '2026-01-01 00:00:00',
            'en',
        )));
        $presenter = new TrackEditorPresenter(
            $mediaFiles,
            self::createStub(MediaInfoRepository::class),
            self::createStub(TaskPresetRepository::class),
            new TrackSnapshotService(new TrackLanguageNormalizer(new LanguageUtils())),
            new LanguageUtils(),
            $handler,
            self::createStub(UiPresetRepository::class),
            $this->configStub(true),
            new FileIconService(),
            new LanguageCatalog(new LanguageUtils()),
            \Tests\Support\TrackIssueTestFactory::checks(),
            new TaskRegistry(),
        );

        $view = $presenter->fileViews([1])->getValue()[0];

        self::assertFalse($view['supported']);
        self::assertFalse($view['converts']);
        self::assertSame($reason, $view['reason']);
    }

    /** An AVI lists its tracks like any file, with the flags its MKV gets, because the AVI states none. */
    public function testAnUnsupportedVideoListsItsTracksAsTheMkvItBecomes(): void
    {
        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findFileById')->willReturn(FileLookup::found(new MediaFile(1, 10, 1, 'C:/library/item.avi', 'item.avi', 'avi', 1, null, 1, null, null, '2026-01-01 00:00:00', 'en')));
        $mediainfo = self::createStub(MediaInfoRepository::class);
        $mediainfo->method('findRecordByMediaFileId')->willReturn(Result::successWithObject(new MediaInfoRecord(
            audioTracks: [new MediaInfoAudio(streamOrder: 1, format: 'MPEG Audio')],
        )));
        $presenter = new TrackEditorPresenter(
            $mediaFiles,
            $mediainfo,
            self::createStub(TaskPresetRepository::class),
            new TrackSnapshotService(new TrackLanguageNormalizer(new LanguageUtils())),
            new LanguageUtils(),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(UiPresetRepository::class),
            $this->configStub(true),
            new FileIconService(),
            new LanguageCatalog(new LanguageUtils()),
            \Tests\Support\TrackIssueTestFactory::checks(),
            new TaskRegistry(),
        );

        $view = $presenter->fileViews([1])->getValue()[0];

        self::assertSame([true, true, ''], [$view['supported'], $view['converts'], $view['reason']]);
        $flags = $view['tracks'][0]['flag_states'] ?? null;
        self::assertIsArray($flags);
        self::assertSame(['on', 'off'], [$flags['default'], $flags['forced']]);
    }

    /** @return iterable<string, array{?MediaInfoParseSpeed, array<string, string>, bool}> The speed of the stored read, its audio track, and whether the list says that a value can be wrong. */
    public static function storedReads(): iterable
    {
        yield 'a fast read of a DTS track, which can be DTS-HD Master Audio' => [MediaInfoParseSpeed::Fast, ['format' => 'DTS'], true];
        yield 'a fast read of an AAC track, which a detailed read never changes' => [MediaInfoParseSpeed::Fast, ['format' => 'AAC'], false];
        yield 'a detailed read' => [MediaInfoParseSpeed::Standard, ['format' => 'DTS'], false];
        yield 'a read whose speed is not known' => [null, ['format' => 'DTS'], false];
    }

    /** @param array<string, string> $audio */
    #[DataProvider('storedReads')]
    public function testAFileSaysWhereAFastReadCanShowAWrongValue(?MediaInfoParseSpeed $speed, array $audio, bool $says): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findFileById')->willReturn(FileLookup::found(new MediaFile(1, 10, 1, 'C:/library/movie.mkv', 'movie.mkv', 'mkv', 1, null, 1, null, null, '2026-01-01 00:00:00', 'en')));
        $mediainfo = self::createStub(MediaInfoRepository::class);
        $mediainfo->method('findRecordByMediaFileId')->willReturn(Result::successWithObject(new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: 1, format: 'Matroska', parseSpeed: $speed),
            audioTracks: [new MediaInfoAudio(streamOrder: 1, uniqueId: 'audio-1', format: $audio['format'])],
        )));
        $mediainfo->method('fastReadTracks')->willReturn(Result::successWithArray(['audio' => [$audio], 'video' => [], 'unreadable' => false]));
        $presenter = new TrackEditorPresenter(
            $mediaFiles,
            $mediainfo,
            self::createStub(TaskPresetRepository::class),
            new TrackSnapshotService(new TrackLanguageNormalizer(new LanguageUtils())),
            new LanguageUtils(),
            new ResultHandler($logger),
            self::createStub(UiPresetRepository::class),
            $this->configStub(),
            new FileIconService(),
            new LanguageCatalog(new LanguageUtils()),
            \Tests\Support\TrackIssueTestFactory::checks(),
            new TaskRegistry(),
        );

        self::assertSame($says, $presenter->fileViews([1])->getValue()[0]['fastRead']);
    }

    public function testSnapshotProjectionKeepsMediaInfoSpecs(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $resultHandler = new ResultHandler($logger);
        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findFileById')->willReturn(FileLookup::found(new MediaFile(
            1,
            10,
            1,
            'C:/library/movie.mkv',
            'movie.mkv',
            'mkv',
            1,
            null,
            1,
            null,
            null,
            '2026-01-01 00:00:00',
            'en',
        )));
        $record = new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(
                streamOrder: 0,
                uniqueId: 'video-1',
                format: 'HEVC',
                width: 1920,
                height: 1080,
                frameRate: 23.976,
                bitDepth: 10,
                hdrFormat: 'HDR10',
            )],
            audioTracks: [new MediaInfoAudio(
                streamOrder: 1,
                uniqueId: 'audio-1',
                format: 'E-AC-3',
                channels: 6,
                channelLayout: '5.1(side)',
                samplingRate: 48000,
                bitDepth: 24,
            )],
            textTracks: [new MediaInfoText(
                streamOrder: 2,
                uniqueId: 'text-1',
                format: 'ASS',
                elementCount: 1200,
            )],
        );
        $mediainfo = self::createStub(MediaInfoRepository::class);
        $mediainfo->method('findRecordByMediaFileId')
            ->willReturn(Result::successWithObject($record));
        $snapshotService = new TrackSnapshotService(new TrackLanguageNormalizer(new LanguageUtils()));
        $presenter = new TrackEditorPresenter(
            $mediaFiles,
            $mediainfo,
            self::createStub(TaskPresetRepository::class),
            $snapshotService,
            new LanguageUtils(),
            $resultHandler,
            self::createStub(UiPresetRepository::class),
            $this->configStub(),
            new FileIconService(),
            new LanguageCatalog(new LanguageUtils()),
            \Tests\Support\TrackIssueTestFactory::checks(),
            new TaskRegistry(),
        );

        $views = $presenter->fileViews([1])->getValue();

        self::assertSame(['1080p', '23.976 fps', '10-bit', 'HDR10'], $views[0]['tracks'][0]['spec']);
        self::assertSame(['5.1', '48 kHz', '24-bit'], $views[0]['tracks'][1]['spec']);
        self::assertSame(['1,200 cues'], $views[0]['tracks'][2]['spec']);

        // Title-format token data travels on each row.
        self::assertSame([
            'codec_display' => 'HEVC', 'codec_full' => '', 'channels' => '', 'channel_mode' => '',
            'channel_layout' => '', 'bitrate' => '', 'sample_rate' => '', 'bit_depth' => '10-bit',
            'resolution' => '1080p', 'hdr' => 'HDR10',
        ], $views[0]['tracks'][0]['title_tokens']);
        self::assertSame([
            'codec_display' => 'E-AC-3', 'codec_full' => 'E-AC-3', 'channels' => '5.1', 'channel_mode' => 'Surround',
            'channel_layout' => '5.1(side)', 'bitrate' => '', 'sample_rate' => '48 kHz', 'bit_depth' => '24-bit',
            'resolution' => '', 'hdr' => '',
        ], $views[0]['tracks'][1]['title_tokens']);
        self::assertSame([
            'codec_display' => 'ASS', 'codec_full' => '', 'channels' => '', 'channel_mode' => '',
            'channel_layout' => '', 'bitrate' => '', 'sample_rate' => '', 'bit_depth' => '',
            'resolution' => '', 'hdr' => '',
        ], $views[0]['tracks'][2]['title_tokens']);
    }

    public function testTitleTokensApplyTheOwnerAppendableCodecDisplayMaps(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $resultHandler = new ResultHandler($logger);
        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findFileById')->willReturn(FileLookup::found(new MediaFile(
            1,
            10,
            1,
            'C:/library/movie.mkv',
            'movie.mkv',
            'mkv',
            1,
            null,
            1,
            null,
            null,
            '2026-01-01 00:00:00',
            'en',
        )));
        $record = new MediaInfoRecord(
            audioTracks: [new MediaInfoAudio(
                streamOrder: 0,
                uniqueId: 'audio-1',
                format: 'MLP FBA',
                formatCommercialIfAny: 'Dolby TrueHD with Dolby Atmos',
                bitRate: 640000,
                channels: 8,
                channelLayout: 'L R C LFE Lb Rb Ls Rs',
                samplingRate: 48000,
                bitDepth: 24,
            )],
            textTracks: [new MediaInfoText(
                streamOrder: 1,
                uniqueId: 'text-1',
                format: 'UTF-8',
            )],
        );
        $mediainfo = self::createStub(MediaInfoRepository::class);
        $mediainfo->method('findRecordByMediaFileId')->willReturn(Result::successWithObject($record));
        $presenter = new TrackEditorPresenter(
            $mediaFiles,
            $mediainfo,
            self::createStub(TaskPresetRepository::class),
            new TrackSnapshotService(new TrackLanguageNormalizer(new LanguageUtils())),
            new LanguageUtils(),
            $resultHandler,
            self::createStub(UiPresetRepository::class),
            $this->configStub(),
            new FileIconService(),
            new LanguageCatalog(new LanguageUtils()),
            \Tests\Support\TrackIssueTestFactory::checks(),
            new TaskRegistry(),
        );

        $tracks = $presenter->fileViews([1])->getValue()[0]['tracks'];
        self::assertSame([
            'codec_display' => 'TrueHD', 'codec_full' => 'TrueHD Atmos', 'channels' => '7.1',
            'channel_mode' => 'Surround', 'channel_layout' => 'L R C LFE Lb Rb Ls Rs', 'bitrate' => '640 kbps',
            'sample_rate' => '48 kHz', 'bit_depth' => '24-bit', 'resolution' => '', 'hdr' => '',
        ], $tracks[0]['title_tokens']);
        self::assertSame([
            'codec_display' => 'SRT', 'codec_full' => '', 'channels' => '', 'channel_mode' => '',
            'channel_layout' => '', 'bitrate' => '', 'sample_rate' => '', 'bit_depth' => '',
            'resolution' => '', 'hdr' => '',
        ], $tracks[1]['title_tokens']);
    }

    public function testTitleFormatConfigCarriesCatalogPremadesAndLanguageNames(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $resultHandler = new ResultHandler($logger);
        $uiPresets = self::createStub(UiPresetRepository::class);
        $uiPresets->method('getTrackTitleFormats')->willReturn(Result::successWithArray([
            ['id' => '7', 'name' => 'My Format', 'template' => '{language_name} {codec}'],
        ]));
        $presenter = new TrackEditorPresenter(
            self::createStub(MediaFileRepository::class),
            self::createStub(MediaInfoRepository::class),
            self::createStub(TaskPresetRepository::class),
            new TrackSnapshotService(new TrackLanguageNormalizer(new LanguageUtils())),
            new LanguageUtils(),
            $resultHandler,
            $uiPresets,
            $this->configStub(),
            new FileIconService(),
            new LanguageCatalog(new LanguageUtils()),
            \Tests\Support\TrackIssueTestFactory::checks(),
            new TaskRegistry(),
        );

        $config = $presenter->titleFormatConfig();

        self::assertContains('language_name', array_column($config['tokens'], 'id'));
        self::assertNotSame([], $config['premades']);
        self::assertContains('Properties or language', array_column($config['premades'], 'name'));
        self::assertContains('{properties|language_name}', array_column($config['premades'], 'template'));
        self::assertSame([['id' => '7', 'name' => 'My Format', 'template' => '{language_name} {codec}']], $config['saved']);
        self::assertSame('English', $config['languageNames']['EN']);
        self::assertSame('Spanish (Latin America)', $config['languageNames']['ES-419']);
        self::assertSame('English (United States)', $config['languageNames']['EN-US'], 'The title token names a regional tag as the Language field does.');
        // 510 item 3: the Language field names every regional tag the picker offers.
        self::assertSame('English (United States)', $config['regionalNames']['en-US']);
        self::assertSame('Spanish (Latin America)', $config['regionalNames']['es-419']);
        self::assertSame('Chinese (Traditional)', $config['regionalNames']['zh-Hant']);
    }

    public function testSnapshotFailureAddsVisibleMediaInfoFallbackWarning(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $resultHandler = new ResultHandler($logger);
        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findFileById')->willReturn(FileLookup::found(new MediaFile(
            1,
            10,
            1,
            'C:/library/missing.mkv',
            'missing.mkv',
            'mkv',
            1,
            null,
            1,
            null,
            null,
            '2026-01-01 00:00:00',
            'en',
        )));
        $mediainfo = self::createStub(MediaInfoRepository::class);
        $mediainfo->method('findRecordByMediaFileId')
            ->willReturn(Result::successWithObject(new MediaInfoRecord()));
        $snapshotService = new TrackSnapshotService(new TrackLanguageNormalizer(new LanguageUtils()));
        $presenter = new TrackEditorPresenter(
            $mediaFiles,
            $mediainfo,
            self::createStub(TaskPresetRepository::class),
            $snapshotService,
            new LanguageUtils(),
            $resultHandler,
            self::createStub(UiPresetRepository::class),
            $this->configStub(),
            new FileIconService(),
            new LanguageCatalog(new LanguageUtils()),
            \Tests\Support\TrackIssueTestFactory::checks(),
            new TaskRegistry(),
        );

        $views = $presenter->fileViews([1])->getValue();

        self::assertCount(1, $views);
        self::assertSame(['projection_unavailable'], array_column($views[0]['issues'], 'code'));
    }

    public function testCodecColumnUsesFriendlyLabelsAndDropsTheSubtitleFormatChip(): void
    {
        $tracks = $this->fileTracks(
            new MediaInfoRecord(
                audioTracks: [
                    new MediaInfoAudio(
                        streamOrder: 0,
                        uniqueId: 'audio-1',
                        format: 'MPEG Audio',
                        formatProfile: 'Layer 2',
                    ),
                    new MediaInfoAudio(
                        streamOrder: 1,
                        uniqueId: 'audio-2',
                        format: 'E-AC-3',
                        formatCommercialIfAny: 'Dolby Digital Plus',
                    ),
                ],
                textTracks: [new MediaInfoText(
                    streamOrder: 2,
                    uniqueId: 'text-1',
                    format: 'UTF-8',
                    elementCount: 40,
                )],
            ),
        );

        self::assertSame('MP2', $tracks[0]['codec']);
        self::assertSame('MPEG Audio', $tracks[0]['codec_raw']);
        $tokens = $tracks[0]['title_tokens'];
        self::assertIsArray($tokens);
        self::assertSame('MP2', $tokens['codec_display']);
        self::assertSame('E-AC-3', $tracks[1]['codec']);
        self::assertSame(['DD+'], $tracks[1]['spec']);
        self::assertSame('SRT', $tracks[2]['codec']);
        self::assertSame('UTF-8', $tracks[2]['codec_raw']);
        self::assertSame(['40 cues'], $tracks[2]['spec']);
    }

    public function testCodecColumnKeepsRawValuesWhenFriendlyLabelsAreOff(): void
    {
        $tracks = $this->fileTracks(
            new MediaInfoRecord(
                audioTracks: [new MediaInfoAudio(
                    streamOrder: 0,
                    uniqueId: 'audio-1',
                    format: 'MPEG Audio',
                    formatProfile: 'Layer 2',
                )],
                textTracks: [new MediaInfoText(
                    streamOrder: 1,
                    uniqueId: 'text-1',
                    format: 'UTF-8',
                )],
            ),
            friendlyLabels: false,
        );

        self::assertSame('MPEG Audio', $tracks[0]['codec']);
        self::assertSame('MPEG Audio', $tracks[0]['codec_raw']);
        self::assertSame('UTF-8', $tracks[1]['codec']);
        self::assertSame('UTF-8', $tracks[1]['codec_raw']);
    }

    public function testTheLanguagePickerOffersTheBaseLanguagesThenTheCommonRegionalTags(): void
    {
        $languageUtils = new LanguageUtils();
        $expected = [];
        foreach ($languageUtils->getIso2ToNameMap() as $iso2 => $name) {
            $expected[] = ['value' => strtolower($iso2), 'label' => strtolower($iso2) . ' ' . $name];
        }
        // Every entry writes its code and then its name, as a track's Language field shows it,
        // such as "yi Yiddish", "pt-BR Portuguese (Brazil)", and "en-US English (United States)".
        $expected = [...$expected, ...[
            ['value' => 'en-US', 'label' => 'en-US English (United States)'],
            ['value' => 'en-GB', 'label' => 'en-GB English (United Kingdom)'],
            ['value' => 'es-ES', 'label' => 'es-ES Spanish (Spain)'],
            ['value' => 'es-MX', 'label' => 'es-MX Spanish (Mexico)'],
            ['value' => 'es-419', 'label' => 'es-419 Spanish (Latin America)'],
            ['value' => 'pt-BR', 'label' => 'pt-BR Portuguese (Brazil)'],
            ['value' => 'pt-PT', 'label' => 'pt-PT Portuguese (Portugal)'],
            ['value' => 'fr-FR', 'label' => 'fr-FR French (France)'],
            ['value' => 'fr-CA', 'label' => 'fr-CA French (Canada)'],
            ['value' => 'de-DE', 'label' => 'de-DE German (Germany)'],
            ['value' => 'it-IT', 'label' => 'it-IT Italian (Italy)'],
            ['value' => 'nl-NL', 'label' => 'nl-NL Dutch (Netherlands)'],
            ['value' => 'nl-BE', 'label' => 'nl-BE Dutch (Belgium)'],
            ['value' => 'ru-RU', 'label' => 'ru-RU Russian (Russia)'],
            ['value' => 'ja-JP', 'label' => 'ja-JP Japanese (Japan)'],
            ['value' => 'ko-KR', 'label' => 'ko-KR Korean (South Korea)'],
            ['value' => 'zh-CN', 'label' => 'zh-CN Chinese (China)'],
            ['value' => 'zh-TW', 'label' => 'zh-TW Chinese (Taiwan)'],
            ['value' => 'zh-HK', 'label' => 'zh-HK Chinese (Hong Kong)'],
            ['value' => 'sv-SE', 'label' => 'sv-SE Swedish (Sweden)'],
            ['value' => 'nb-NO', 'label' => 'nb-NO Norwegian Bokmål (Norway)'],
        ]];
        $presenter = new TrackEditorPresenter(
            self::createStub(MediaFileRepository::class),
            self::createStub(MediaInfoRepository::class),
            self::createStub(TaskPresetRepository::class),
            new TrackSnapshotService(new TrackLanguageNormalizer($languageUtils)),
            $languageUtils,
            self::createStub(ResultHandler::class),
            self::createStub(UiPresetRepository::class),
            $this->configStub(),
            new FileIconService(),
            new LanguageCatalog($languageUtils),
            \Tests\Support\TrackIssueTestFactory::checks(),
            new TaskRegistry(),
        );

        self::assertContains(['value' => 'yi', 'label' => 'yi Yiddish'], $presenter->languageOptions());
        self::assertSame($expected, $presenter->languageOptions());
    }

    private function configStub(bool $friendlyLabels = true): Config
    {
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturn($friendlyLabels);

        return $config;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fileTracks(MediaInfoRecord $record, bool $friendlyLabels = true): array
    {
        $logger = self::createStub(LoggerInterface::class);
        $resultHandler = new ResultHandler($logger);
        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findFileById')->willReturn(FileLookup::found(new MediaFile(
            1,
            10,
            1,
            'C:/library/movie.mkv',
            'movie.mkv',
            'mkv',
            1,
            null,
            1,
            null,
            null,
            '2026-01-01 00:00:00',
            'en',
        )));
        $mediainfo = self::createStub(MediaInfoRepository::class);
        $mediainfo->method('findRecordByMediaFileId')->willReturn(Result::successWithObject($record));
        $presenter = new TrackEditorPresenter(
            $mediaFiles,
            $mediainfo,
            self::createStub(TaskPresetRepository::class),
            new TrackSnapshotService(new TrackLanguageNormalizer(new LanguageUtils())),
            new LanguageUtils(),
            $resultHandler,
            self::createStub(UiPresetRepository::class),
            $this->configStub($friendlyLabels),
            new FileIconService(),
            new LanguageCatalog(new LanguageUtils()),
            \Tests\Support\TrackIssueTestFactory::checks(),
            new TaskRegistry(),
        );

        return $presenter->fileViews([1])->getValue()[0]['tracks'];
    }
}
