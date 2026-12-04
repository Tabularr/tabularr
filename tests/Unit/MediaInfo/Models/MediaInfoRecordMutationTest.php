<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Models;

use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoMusic;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoRecordBuilder;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Verifies content hashing and preservation of aggregate tracks. */
final class MediaInfoRecordMutationTest extends TestCase
{
    /** @return iterable<string, array{MediaInfoRecord}> */
    public static function contentRecords(): iterable
    {
        yield 'general' => [new MediaInfoRecord(general: new MediaInfoGeneral(title: 'A'))];
        yield 'video' => [new MediaInfoRecord(videoTracks: [new MediaInfoVideo(width: 1920)])];
        yield 'audio' => [new MediaInfoRecord(audioTracks: [new MediaInfoAudio(channels: 2)])];
        yield 'text' => [new MediaInfoRecord(textTracks: [new MediaInfoText(language: 'en')])];
        yield 'music' => [new MediaInfoRecord(music: new MediaInfoMusic(album: 'A'))];
    }

    #[DataProvider('contentRecords')]
    public function testEachTrackKindContributesToTheContentHash(MediaInfoRecord $record): void
    {
        $hash = $record->computeHash();
        self::assertSame(8, strlen($hash));
        self::assertSame($hash, $record->computeHash());
        self::assertNotSame((new MediaInfoRecord())->computeHash(), $hash);
    }

    /** A row stored before a count of none was 0 hashes as it did, so a file that did not change is not written again. */
    public function testACountOfNoneHashesAsAnEmptyOne(): void
    {
        $empty = new MediaInfoRecord(general: new MediaInfoGeneral(videoCount: 1, format: 'Matroska'));
        $zero = new MediaInfoRecord(general: new MediaInfoGeneral(videoCount: 1, audioCount: 0, textCount: 0, imageCount: 0, menuCount: 0, otherCount: 0, format: 'Matroska'));

        self::assertSame($empty->computeHash(), $zero->computeHash());
        self::assertNotSame($empty->computeHash(), (new MediaInfoRecord(general: new MediaInfoGeneral(videoCount: 1, audioCount: 1, format: 'Matroska')))->computeHash());
    }

    public function testDatabaseRowIdsDoNotChangeTheHash(): void
    {
        $first = new MediaInfoRecord(
            general: new MediaInfoGeneral(id: 1, format: 'Matroska'),
            videoTracks: [new MediaInfoVideo(id: 2, format: 'AVC')],
            audioTracks: [new MediaInfoAudio(id: 3, format: 'AAC')],
            textTracks: [new MediaInfoText(id: 4, format: 'UTF-8')],
            music: new MediaInfoMusic(id: 5, album: 'A'),
        );
        $second = new MediaInfoRecord(
            general: new MediaInfoGeneral(id: 11, format: 'Matroska'),
            videoTracks: [new MediaInfoVideo(id: 12, format: 'AVC')],
            audioTracks: [new MediaInfoAudio(id: 13, format: 'AAC')],
            textTracks: [new MediaInfoText(id: 14, format: 'UTF-8')],
            music: new MediaInfoMusic(id: 15, album: 'A'),
        );
        self::assertSame($first->computeHash(), $second->computeHash());
    }

    /** @return iterable<string, array{MediaInfoRecord, MediaInfoRecord}> */
    public static function storageMetadataRecords(): iterable
    {
        $general = new MediaInfoRecord(general: new MediaInfoGeneral(format: 'Matroska'));
        yield 'general media identity' => [$general, new MediaInfoRecord(general: new MediaInfoGeneral(format: 'Matroska', mediaFileId: 99))];
        yield 'source time' => [$general, new MediaInfoRecord(general: new MediaInfoGeneral(format: 'Matroska', sourceMtime: 999))];
        yield 'source size' => [$general, new MediaInfoRecord(general: new MediaInfoGeneral(format: 'Matroska', sourceSize: 999))];
        yield 'stored hash' => [$general, new MediaInfoRecord(general: new MediaInfoGeneral(format: 'Matroska', mediainfoHash: 'stored'))];
        yield 'general creation time' => [$general, new MediaInfoRecord(general: new MediaInfoGeneral(format: 'Matroska', createdAt: '2026-10-10'))];
        yield 'general update time' => [$general, new MediaInfoRecord(general: new MediaInfoGeneral(format: 'Matroska', updatedAt: '2026-10-10'))];

        $music = new MediaInfoRecord(music: new MediaInfoMusic(album: 'A'));
        yield 'music media identity' => [$music, new MediaInfoRecord(music: new MediaInfoMusic(album: 'A', mediaFileId: 99))];
        yield 'music creation time' => [$music, new MediaInfoRecord(music: new MediaInfoMusic(album: 'A', createdAt: '2026-10-10'))];
        yield 'music update time' => [$music, new MediaInfoRecord(music: new MediaInfoMusic(album: 'A', updatedAt: '2026-10-10'))];

        yield 'video media identity' => [
            new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'AVC')]),
            new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'AVC', mediaFileId: 99)]),
        ];
        yield 'audio media identity' => [
            new MediaInfoRecord(audioTracks: [new MediaInfoAudio(format: 'AAC')]),
            new MediaInfoRecord(audioTracks: [new MediaInfoAudio(format: 'AAC', mediaFileId: 99)]),
        ];
        yield 'text media identity' => [
            new MediaInfoRecord(textTracks: [new MediaInfoText(format: 'UTF-8')]),
            new MediaInfoRecord(textTracks: [new MediaInfoText(format: 'UTF-8', mediaFileId: 99)]),
        ];
    }

    #[DataProvider('storageMetadataRecords')]
    public function testStorageMetadataDoesNotChangeTheContentHash(MediaInfoRecord $first, MediaInfoRecord $second): void
    {
        self::assertSame($first->computeHash(), $second->computeHash());
    }

    public function testUnencodableContentStillHasADistinguishingHash(): void
    {
        $first = new MediaInfoRecord(general: new MediaInfoGeneral(title: "\xFF"));
        $second = new MediaInfoRecord(general: new MediaInfoGeneral(title: "\xFE"));
        self::assertSame(8, strlen($first->computeHash()));
        self::assertSame($first->computeHash(), $first->computeHash());
        self::assertNotSame($first->computeHash(), $second->computeHash());
    }

    public function testMarkingPreservesEveryTrackAndTheOriginalRecord(): void
    {
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(format: 'Matroska'),
            videoTracks: [new MediaInfoVideo(width: 1920)],
            audioTracks: [new MediaInfoAudio(channels: 2)],
            textTracks: [new MediaInfoText(language: 'en')],
            music: new MediaInfoMusic(album: 'A'),
        );
        $marked = $record->withUnreadableMarker();
        self::assertSame($record->videoTracks, $marked->videoTracks);
        self::assertSame($record->audioTracks, $marked->audioTracks);
        self::assertSame($record->textTracks, $marked->textTracks);
        self::assertSame($record->music, $marked->music);
        self::assertFalse($record->general?->hasUnreadableMarker());
        self::assertTrue($marked->general?->hasUnreadableMarker());
    }

    public function testBuilderReplacesTrackListsAndKeepsPriorSnapshots(): void
    {
        $builder = new MediaInfoRecordBuilder();
        $video = new MediaInfoVideo(format: 'HEVC');
        $audio = new MediaInfoAudio(format: 'AAC');
        $text = new MediaInfoText(format: 'ASS');
        $music = new MediaInfoMusic(album: 'A');
        self::assertSame($builder, $builder->setVideoTracks([$video]));
        self::assertSame($builder, $builder->setAudioTracks([$audio]));
        self::assertSame($builder, $builder->setTextTracks([$text]));
        self::assertSame($builder, $builder->setMusic($music));
        $snapshot = $builder->build();
        $builder->setVideoTracks([])->setAudioTracks([])->setTextTracks([])->setMusic(null);
        self::assertSame([[$video], [$audio], [$text], $music], [
            $snapshot->videoTracks, $snapshot->audioTracks, $snapshot->textTracks, $snapshot->music,
        ]);
        self::assertSame([[], [], [], null], [
            $builder->build()->videoTracks, $builder->build()->audioTracks,
            $builder->build()->textTracks, $builder->build()->music,
        ]);
    }
}
