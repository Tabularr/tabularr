<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Core\Utils\RunSentence;
use App\Notifications\ChatFact;
use App\Notifications\ChatNotificationFacts;
use App\Notifications\NotificationEventType;
use PHPUnit\Framework\TestCase;

/**
 * A finished run's sentence shows in a notification's Error fact within the bound the Task
 * Dashboard row keeps, because Run Info shows the whole sentence.
 */
final class ChatNotificationFactsTest extends TestCase
{
    public function testARunsLongSentenceIsCutInItsErrorFact(): void
    {
        $sentence = trim(str_repeat('The title folder "A Title of an Ordinary Length (2019)" keeps its name. ', 100));

        $error = $this->errorFact($sentence);

        self::assertLessThanOrEqual(RunSentence::SHOWN + 1, mb_strlen($error));
        self::assertStringEndsWith('…', $error);
        self::assertStringStartsWith('The title folder "A Title of an Ordinary Length (2019)" keeps its name.', $error);
    }

    public function testARunsShortSentenceIsWhole(): void
    {
        self::assertSame('1 of 1 file failed.', $this->errorFact('1 of 1 file failed.'));
    }

    /**
     * A run of Edit Subtitle Tracks in Staged Files takes a copy that waits under a name of a dot and eight
     * hex characters, which a person does not know, so its Target names the video the copy belongs to.
     */
    public function testATargetThatIsACopyInStagedFilesIsNamedByItsVideo(): void
    {
        $copy = '/media/Shows/Show (2020)/Season 01/.tmp/.Show - S01E08.101188f8.mkv';
        $data = [
            'job' => ['id' => 1, 'taskName' => 'Edit Subtitle Tracks in Staged Files', 'targetPaths' => [$copy, '/media/Movies/Film (2011)/Film (2011).mkv'], 'counts' => ['total' => 2, 'changed' => 2]],
            'targetPathsAfterRun' => ['/media/Shows/Show (2020)/Season 01/.tmp/.Show - S01E08.a1b2c3d4.mkv', '/media/Movies/Film (2011)/Film (2011).mkv'],
            'stagedCopyVideos' => [$copy => '/media/Shows/Show (2020)/Season 01/Show - S01E08.mkv'],
        ];

        $facts = ChatNotificationFacts::facts(NotificationEventType::TaskFinished, $data, 'Edit Subtitle Tracks in Staged Files finished.');
        $target = array_values(array_filter($facts, static fn(ChatFact $fact): bool => $fact->label === 'Target'));

        self::assertCount(1, $target);
        self::assertSame('Show - S01E08.mkv in Staged Files and 1 more', $target[0]->value);
    }

    private function errorFact(string $errorMessage): string
    {
        $data = ['job' => ['id' => 1, 'taskName' => 'Shorten Long Paths for Windows', 'counts' => ['total' => 1, 'failed' => 1], 'errorMessage' => $errorMessage]];
        $facts = ChatNotificationFacts::facts(NotificationEventType::TaskFailed, $data, 'Shorten Long Paths for Windows finished with errors.');
        $error = array_values(array_filter($facts, static fn(ChatFact $fact): bool => $fact->label === 'Error'));
        self::assertCount(1, $error);

        return $error[0]->value;
    }
}
