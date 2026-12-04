<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Services;

use App\Connections\Servarr\Models\ServarrApiFile;
use App\Connections\Servarr\Models\ServarrLanguageMapper;
use App\Connections\Servarr\Services\ServarrTitleRecords;
use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Core\Utils\LanguageUtils;
use App\MediaManager\Models\MediaManagerLanguageVocabulary;
use PHPUnit\Framework\TestCase;

final class ServarrTitleRecordsTest extends TestCase
{
    private const string TITLE = '/media/Videos/Movies/Film (2020) {tmdb-1}';

    /** Part of Radarr 6.3's language list, which has no Irish. */
    private const array RADARR_6 = [
        0 => 'Unknown', 1 => 'English', 15 => 'Norwegian', 18 => 'Portuguese', 26 => 'Hindi',
        30 => 'Portuguese (Brazil)', 31 => 'Arabic', 34 => 'Bengali',
    ];

    public function testARequestedRenamesMoveIsAwaitedAtItsNewFolder(): void
    {
        $processor = $this->createMock(ServarrProcessor::class);
        $processor->expects(self::once())->method('awaitTitleFolderMove')->with('/media/New', 7)->willReturn(\App\Core\Models\Result::success());

        self::assertTrue($this->records($processor)->awaitTitleFolderMove(new \App\MediaManager\Models\MediaManagerFolderRename(
            'New',
            \App\MediaManager\Models\MediaManagerFolderRenameState::Requested,
            newTitlePath: '/media/New',
            itemId: 7,
        ))->isSuccess());
    }

    public function testFileLanguagesAreReadByName(): void
    {
        $processor = self::createStub(ServarrProcessor::class);
        $processor->method('getFilesByTitlePath')->willReturn([
            self::file(9, [['id' => 26, 'name' => 'Hindi'], ['id' => 31, 'name' => 'Arabic']]),
        ]);

        $files = $this->records($processor)->languageFiles(self::TITLE);

        self::assertNotNull($files);
        self::assertSame(['HI', 'AR'], $files[0]->languages);
    }

    public function testTheVocabularyIsWhatTheInstanceLists(): void
    {
        $processor = self::createStub(ServarrProcessor::class);
        $processor->method('languageIds')->willReturn(self::RADARR_6);

        $vocabulary = $this->records($processor)->languageVocabulary(self::TITLE);

        self::assertNotNull($vocabulary);
        self::assertSame(['EN' => 'EN', 'NO' => 'NO', 'PT' => 'PT', 'HI' => 'HI', 'AR' => 'AR', 'BN' => 'BN', 'NB' => 'NO', 'NN' => 'NO'], $vocabulary->recordedAs);
        self::assertSame(self::RADARR_6, $vocabulary->languageNames);
    }

    public function testAnEditSendsOnlyTheIdsTheVocabularyListsWithoutAskingAgain(): void
    {
        $processor = $this->createMock(ServarrProcessor::class);
        $processor->expects($this->never())->method('languageIds');
        $processor->method('getFilesByTitlePath')->willReturn([self::file(9, [])]);
        $processor->expects($this->once())->method('editFiles')->with(self::TITLE, [[
            'id'     => 9,
            'fields' => ['languages' => [['id' => 31, 'name' => 'Arabic']]],
        ]])->willReturn([['fileIds' => [9], 'fields' => [], 'success' => true]]);

        $updated = $this->records($processor)->updateLanguages(self::TITLE, $this->vocabulary(), [['fileId' => 9, 'languages' => ['GA', 'AR']]]);

        self::assertSame([['fileIds' => [9], 'success' => true]], $updated);
    }

    public function testAnEditKeepsTheRegionalVariantEachFileHolds(): void
    {
        $processor = $this->createMock(ServarrProcessor::class);
        $processor->method('getFilesByTitlePath')->willReturn([
            self::file(9, [['id' => 30, 'name' => 'Portuguese (Brazil)']]),
            self::file(10, [['id' => 18, 'name' => 'Portuguese']]),
            self::file(11, []),
        ]);
        $processor->expects($this->once())->method('editFiles')->with(self::TITLE, [
            ['id' => 9, 'fields' => ['languages' => [['id' => 1, 'name' => 'English'], ['id' => 30, 'name' => 'Portuguese (Brazil)']]]],
            ['id' => 10, 'fields' => ['languages' => [['id' => 1, 'name' => 'English'], ['id' => 18, 'name' => 'Portuguese']]]],
            ['id' => 11, 'fields' => ['languages' => [['id' => 15, 'name' => 'Norwegian'], ['id' => 18, 'name' => 'Portuguese']]]],
        ])->willReturn([['fileIds' => [9, 10, 11], 'fields' => [], 'success' => true]]);

        $this->records($processor)->updateLanguages(self::TITLE, $this->vocabulary(), [
            ['fileId' => 9, 'languages' => ['PT', 'EN']],
            ['fileId' => 10, 'languages' => ['PT', 'EN']],
            ['fileId' => 11, 'languages' => ['PT', 'NB']],
        ]);
    }

    public function testAFileLeftWithNoLanguageIsNotSentAndDoesNotHold(): void
    {
        $processor = $this->createMock(ServarrProcessor::class);
        $processor->method('getFilesByTitlePath')->willReturn([self::file(9, []), self::file(10, [])]);
        $processor->expects($this->once())->method('editFiles')->with(self::TITLE, [
            ['id' => 10, 'fields' => ['languages' => [['id' => 1, 'name' => 'English']]]],
        ])->willReturn([['fileIds' => [10], 'fields' => [], 'success' => true]]);

        $updated = $this->records($processor)->updateLanguages(self::TITLE, $this->vocabulary(), [
            ['fileId' => 9, 'languages' => ['GA']],
            ['fileId' => 10, 'languages' => ['EN']],
        ]);

        self::assertSame([['fileIds' => [10], 'success' => true], ['fileIds' => [9], 'success' => false]], $updated);
    }

    public function testAnEditWithNothingToSendSendsNothing(): void
    {
        $processor = $this->createMock(ServarrProcessor::class);
        $processor->method('getFilesByTitlePath')->willReturn([self::file(9, [])]);
        $processor->expects($this->never())->method('editFiles');

        self::assertSame(
            [['fileIds' => [9], 'success' => false]],
            $this->records($processor)->updateLanguages(self::TITLE, $this->vocabulary(), [['fileId' => 9, 'languages' => ['GA']]]),
        );
    }

    public function testAnInstanceThatDoesNotAnswerIsNotEdited(): void
    {
        $processor = $this->createMock(ServarrProcessor::class);
        $processor->method('languageIds')->willReturn(null);
        $processor->method('getFilesByTitlePath')->willReturn(null);
        $processor->expects($this->never())->method('editFiles');
        $records = $this->records($processor);

        self::assertNull($records->languageVocabulary(self::TITLE));
        self::assertNull($records->updateLanguages(self::TITLE, $this->vocabulary(), [['fileId' => 9, 'languages' => ['EN']]]));
    }

    private function vocabulary(): MediaManagerLanguageVocabulary
    {
        $mapper = new ServarrLanguageMapper(new LanguageUtils());

        return new MediaManagerLanguageVocabulary($mapper->recordedIso2(self::RADARR_6), self::RADARR_6);
    }

    /** @param list<array{id: int, name: string}> $languages */
    private static function file(int $id, array $languages): ServarrApiFile
    {
        return ServarrApiFile::fromApiData(['id' => $id, 'path' => self::TITLE . "/Film $id.mkv", 'languages' => $languages], 'movieId');
    }

    private function records(ServarrProcessor $processor): ServarrTitleRecords
    {
        return new ServarrTitleRecords($processor, new ServarrLanguageMapper(new LanguageUtils()));
    }
}
