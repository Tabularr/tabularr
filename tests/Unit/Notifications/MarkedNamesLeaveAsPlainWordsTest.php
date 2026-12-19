<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Core\Utils\NameMark;
use App\Notifications\NotificationEnvelope;
use App\Notifications\NotificationEvent;
use App\Web\Api\V1\Http\V1Responder;
use App\Web\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * A text Tabularr stores with a name in its {@see NameMark}, such as the sentence of a run that
 * stopped at its start or a health issue's message, leaves Tabularr as plain words, because the
 * webhook, the script, the chat target, and the reader of the API draw the text as it is, and the
 * two invisible characters of a mark would sit in it, split a search for the words, and show as
 * boxes in a terminal or a log that cannot draw them.
 */
final class MarkedNamesLeaveAsPlainWordsTest extends TestCase
{
    private const string STEP = 'Tesseract\'s English model is not installed. Press *Install* beside *English* on *Settings → Media Tools*.';

    public function testANotificationCarriesTheSentenceAndItsDataAsPlainWords(): void
    {
        $sentence = NameMark::fromStars(self::STEP);
        self::assertStringContainsString(NameMark::OPEN, $sentence, 'The sentence carries its marks while it is stored.');

        $envelope = NotificationEnvelope::toArray(
            NotificationEvent::taskFailed(7, 'Add SRT Track from Image-Based Subtitles', $sentence, '2cb5ac23'),
            ['job' => ['errorMessage' => $sentence, 'files' => [['reason' => $sentence]]], 'issue' => ['message' => $sentence]],
        );
        $body = (string) json_encode($envelope, JSON_UNESCAPED_UNICODE);

        self::assertStringNotContainsString(NameMark::OPEN, $body);
        self::assertStringNotContainsString(NameMark::CLOSE, $body);
        self::assertSame(NameMark::plain($sentence), $envelope['message']);
        self::assertStringContainsString('Press Install beside English on Settings → Media Tools.', $body);
    }

    public function testTheApiAnswersWithPlainWords(): void
    {
        $sentence = NameMark::fromStars(self::STEP);
        $response = V1Responder::data(new Request('GET', '/api/v1/jobs/7'), ['errorMessage' => $sentence, 'latestLogLine' => $sentence, 'files' => [['reason' => $sentence]]]);

        self::assertStringNotContainsString(NameMark::OPEN, $response->getBody());
        self::assertStringNotContainsString(NameMark::CLOSE, $response->getBody());
        self::assertStringContainsString('Press Install beside English', $response->getBody());
    }
}
