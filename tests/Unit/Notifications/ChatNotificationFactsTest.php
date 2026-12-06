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

    private function errorFact(string $errorMessage): string
    {
        $data = ['job' => ['id' => 1, 'taskName' => 'Shorten Long Paths for Windows', 'counts' => ['total' => 1, 'failed' => 1], 'errorMessage' => $errorMessage]];
        $facts = ChatNotificationFacts::facts(NotificationEventType::TaskFailed, $data, 'Shorten Long Paths for Windows finished with errors.');
        $error = array_values(array_filter($facts, static fn(ChatFact $fact): bool => $fact->label === 'Error'));
        self::assertCount(1, $error);

        return $error[0]->value;
    }
}
