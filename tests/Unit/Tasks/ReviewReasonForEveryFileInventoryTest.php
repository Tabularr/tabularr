<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use App\Tasks\Execution\TaskClassScanner;
use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\TestCase;

/**
 * The tasks whose reason for holding a file for a look is the same for every file, which Staged
 * Files shows as the tooltip of the Needs a look chip rather than as a line under each row. Every
 * other task's reason is about its file, such as a split's cut times, and stays on the row.
 */
final class ReviewReasonForEveryFileInventoryTest extends TestCase
{
    private const string USER_TASK_DIR = __DIR__ . '/../../../src/Tasks/User';

    /** The tasks that read image-based subtitles, which every file waits for because Tesseract can misread a cue. */
    private const array SAME_FOR_EVERY_FILE = [
        'AddSrtFilesFromImageBasedSubtitles',
        'AddSrtTrackFromImageBasedSubtitles',
        'ConvertImageBasedSubtitlesToSrtFiles',
        'ConvertImageBasedSubtitlesToSrtTracks',
    ];

    public function testOnlyTheTasksThatGiveEveryFileTheSameReasonDeclareIt(): void
    {
        $scanner = new TaskClassScanner();
        $declared = [];
        foreach ($scanner->scan(self::USER_TASK_DIR, 'App\\Tasks\\User') as $class) {
            $attribute = $scanner->getAttribute($class);
            if ($attribute !== null && TaskRegistry::fromAttribute($class, $attribute)->reviewReasonIsTheSameForEveryFile()) {
                $declared[] = substr($class, (int) strrpos($class, '\\') + 1);
            }
        }
        sort($declared);

        self::assertSame(self::SAME_FOR_EVERY_FILE, $declared);
    }
}
