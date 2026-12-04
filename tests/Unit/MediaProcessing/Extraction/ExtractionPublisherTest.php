<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Extraction;

use App\Core\Files\FileTransfer;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Files\TrashCopyRole;
use App\MediaProcessing\Extraction\ExtractionPublisher;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Extraction\AbstractTrackExtractionTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\FlatTrashPathProvider;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Tests restoration after a later output fails using real filesystem moves. */
final class ExtractionPublisherTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $trashDir = '';

    public function testFailedSecondMoveRestoresPreviousOutputsAndUnpublishesNewFiles(): void
    {
        $folder = $this->createTemporaryDirectory('extraction-publish');
        $first = $folder . '/first.mka';
        $second = $folder . '/second.mka';
        $temp1 = $folder . '/new-first.mka';
        $temp2 = $folder . '/new-second.mka';
        file_put_contents($first, 'previous first');
        file_put_contents($second, 'previous second');
        file_put_contents($temp1, 'new first');
        file_put_contents($temp2, 'new second');
        $this->trashDir = $this->createTemporaryDirectory('extraction-publish-trash');
        $publisher = new ExtractionPublisher(FileTransferFactory::refusingToMoveFrom($temp2), self::createStub(ResultHandler::class), namePolicy: FixedLongNameConfig::policy(), trashPaths: $this->trash());
        $result = $publisher->publish(new TaskRunFile('/media/Movie.mkv'), [['temp' => $temp1, 'path' => $first], ['temp' => $temp2, 'path' => $second]], true);
        self::assertTrue($result->isFailure());
        self::assertSame('previous first', file_get_contents($first));
        self::assertSame('previous second', file_get_contents($second));
        self::assertSame('new first', file_get_contents($temp1));
        self::assertSame('new second', file_get_contents($temp2));
        self::assertSame([], array_values(array_diff(scandir($this->trashDir) ?: [], ['.', '..'])), 'both came back from the trash');
    }

    /**
     * A replaced file goes to the trash, and the item records where it was. The publisher asks no
     * library, because TrashLocations gives a file outside every library its own folder's trash.
     */
    public function testAReplacedFileGoesToTheTrashAsTheOptionSays(): void
    {
        [$folder, $temp, $output] = $this->replaced();
        $item = new TaskRunFile('/media/Movie.mkv');

        $result = $this->publisher(FileTransferFactory::sameDevice())->publish($item, [['temp' => $temp, 'path' => $output]], true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['Movie.en.mka'], array_values(array_diff(scandir($folder) ?: [], ['.', '..'])));
        self::assertSame(['new', 'previous'], [file_get_contents($output), file_get_contents($this->trashDir . '/Movie.en.mka')]);
        self::assertSame(
            [['role' => TrashCopyRole::REPLACED, 'filename' => 'Movie.en.mka', 'track' => null, 'original_path' => $output, 'track_info' => null]],
            $item->getItemDataValue('__trash_files'),
        );
        self::assertStringStartsWith("A file that holds an extracted file's name moves to the trash. When the option is off", AbstractTrackExtractionTask::OVERWRITE_FIELD['description']);
    }

    /** A later failure takes the replaced file back out of the trash, so no record is left. */
    public function testAFailedMoveBringsAReplacedFileBackFromTheTrash(): void
    {
        [, $temp, $output] = $this->replaced();
        $item = new TaskRunFile('/media/Movie.mkv');

        $result = $this->publisher(FileTransferFactory::refusingToMoveFrom($temp))->publish($item, [['temp' => $temp, 'path' => $output]], true);

        self::assertTrue($result->isFailure());
        self::assertSame(['previous', 'new'], [file_get_contents($output), file_get_contents($temp)]);
        self::assertFileDoesNotExist($this->trashDir . '/Movie.en.mka');
        self::assertNull($item->getItemDataValue('__trash_files'));
    }

    /** A copy that cannot come back stays in the trash, recorded so it can be restored and expires. */
    public function testACopyThatCannotComeBackIsRecorded(): void
    {
        [, $temp, $output] = $this->replaced();
        $item = new TaskRunFile('/media/Movie.mkv');

        $result = $this->publisher(FileTransferFactory::refusingToMoveFrom($temp, $this->trashDir . '/Movie.en.mka'))->publish($item, [['temp' => $temp, 'path' => $output]], true);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('The previous output remains in the trash at ' . $this->trashDir . '/Movie.en.mka', $result->getMessage());
        self::assertSame('previous', file_get_contents($this->trashDir . '/Movie.en.mka'));
        self::assertIsArray($item->getItemDataValue('__trash_files'));
    }

    /** An unavailable trash refuses the replacement wherever the file is. */
    public function testAnUnavailableTrashRefusesEveryReplacement(): void
    {
        $this->trashDir = '';
        $publisher = $this->publisher(FileTransferFactory::sameDevice());
        self::assertSame('Trash is unavailable.', $publisher->replacementRefusal('/out/Movie.en.mka'));
        self::assertSame('Trash is unavailable.', $publisher->replacementRefusal('/media/Movie.en.mka'));
    }

    /** @return array{string, string, string} The folder, the new output's temp, and the file it replaces. */
    private function replaced(): array
    {
        $folder = $this->createTemporaryDirectory('extraction-replace');
        $this->trashDir = $this->createTemporaryDirectory('extraction-trash');
        file_put_contents($folder . '/Movie.en.mka', 'previous');
        file_put_contents($folder . '/new.mka', 'new');

        return [$folder, $folder . '/new.mka', $folder . '/Movie.en.mka'];
    }

    private function publisher(FileTransfer $transfer): ExtractionPublisher
    {
        return new ExtractionPublisher($transfer, self::createStub(ResultHandler::class), FixedLongNameConfig::policy(), $this->trash());
    }

    private function trash(): TrashPathProvider
    {
        return new FlatTrashPathProvider(fn(): string => $this->trashDir);
    }


    public function testThePublisherFitsAllNamesBeforeMovingAnyOutput(): void
    {
        $folder = $this->createTemporaryDirectory('publish-policy');
        $temp = $folder . '/temp.mka';
        file_put_contents($temp, 'audio');
        $publisher = new ExtractionPublisher(FileTransferFactory::sameDevice(), self::createStub(ResultHandler::class), FixedLongNameConfig::policy(), $this->trash());
        $result = $publisher->publish(new TaskRunFile('/media/Movie.mkv'), [['temp' => $temp, 'path' => $folder . '/' . str_repeat('a', 260) . '.track1.en.mka']], false);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $path = $result->getValue()[0];
        self::assertLessThanOrEqual(255, strlen(basename($path)));
        self::assertStringEndsWith('.track1.en.mka', $path);
        self::assertSame('audio', file_get_contents($path));
        self::assertFileDoesNotExist($temp);
    }

    public function testARefusedLaterNameLeavesEveryTempAndDestinationUntouched(): void
    {
        $folder = $this->createTemporaryDirectory('publish-refusal');
        $first = $folder . '/first.mka';
        $temp = $folder . '/temp.mka';
        file_put_contents($first, 'old');
        file_put_contents($temp, 'new');
        $publisher = new ExtractionPublisher(FileTransferFactory::sameDevice(), self::createStub(ResultHandler::class), FixedLongNameConfig::policy('refuse'), $this->trash());
        $result = $publisher->publish(new TaskRunFile('/media/Movie.mkv'), [['temp' => $temp, 'path' => $first], ['temp' => $folder . '/other-temp', 'path' => $folder . '/' . str_repeat('a', 256) . '.mka']], true);
        self::assertTrue($result->isFailure());
        self::assertSame('old', file_get_contents($first));
        self::assertSame('new', file_get_contents($temp));
    }

}
