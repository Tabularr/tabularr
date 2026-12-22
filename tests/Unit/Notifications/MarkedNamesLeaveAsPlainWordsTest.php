<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\References\ReferenceDirectory;
use App\Notifications\NotificationEnvelope;
use App\Notifications\NotificationEvent;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Web\Api\V1\Http\V1Responder;
use App\Web\Api\V1\Resources\JobResource;
use App\Web\Api\V1\Resources\OptionKeys;
use App\Web\Http\Request;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * A text Tabularr stores with a name in its {@see NameMark}, such as the sentence of a run that
 * stopped at its start or a health issue's message, leaves Tabularr as plain words, because the
 * webhook, the script, the chat target, and the reader of the API draw the text as it is, and the
 * two invisible characters of a mark would sit in it, split a search for the words, and show as
 * boxes in a terminal or a log that cannot draw them. A path or a file name keeps every character
 * it is stored with, those two included, so a script that sends it back names the same file.
 */
final class MarkedNamesLeaveAsPlainWordsTest extends TestCase
{
    private const string STEP = 'Tesseract\'s English model is not installed. Press *Install* beside *English* on *Settings → Media Tools*.';

    /** A file name may hold the characters a mark is made of. */
    private const string ODD_PATH = "/media/a\u{2061}b\u{2062}.mkv";

    public function testANotificationCarriesTheSentencesAsPlainWordsAndThePathsAsStored(): void
    {
        $sentence = NameMark::fromStars(self::STEP);
        self::assertStringContainsString(NameMark::OPEN, $sentence, 'The sentence carries its marks while it is stored.');

        $envelope = NotificationEnvelope::toArray(
            NotificationEvent::taskFailed(7, 'Add SRT Tracks from Image-Based Subtitles', $sentence, '2cb5ac23'),
            ['job' => $this->jobResource()->toArray(self::job($sentence)), 'targetPathsAfterRun' => [self::ODD_PATH]],
        );
        $body = (string) json_encode($envelope, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $sent = json_decode($body, true);
        self::assertIsArray($sent);
        $data = $sent['data'] ?? null;
        self::assertIsArray($data);
        $job = $data['job'] ?? null;
        self::assertIsArray($job);

        self::assertSame(NameMark::plain($sentence), $sent['message'] ?? null);
        self::assertSame(
            [NameMark::plain($sentence), NameMark::plain($sentence), [self::ODD_PATH], [self::ODD_PATH]],
            [$job['errorMessage'] ?? null, $job['latestLogLine'] ?? null, $job['targetPaths'] ?? null, $data['targetPathsAfterRun'] ?? null],
        );
        self::assertStringContainsString('Press Install beside English on Settings → Media Tools.', $body);
        self::assertSame(2, substr_count($body, NameMark::OPEN), 'Only the two stored paths hold U+2061.');
    }

    public function testTheApiAnswersWithPlainWordsAndThePathAsStored(): void
    {
        $response = V1Responder::data(new Request('GET', '/api/v1/jobs/7'), $this->jobResource()->toArray(self::job(NameMark::fromStars(self::STEP))));
        $body = json_decode($response->getBody(), true);

        self::assertIsArray($body);
        $data = $body['data'] ?? null;
        self::assertIsArray($data);
        self::assertSame('Tesseract\'s English model is not installed. Press Install beside English on Settings → Media Tools.', $data['errorMessage'] ?? null);
        self::assertSame([self::ODD_PATH], $data['targetPaths'] ?? null);
    }

    private static function job(string $sentence): TaskJob
    {
        $job = TaskJob::fromRow([
            'id' => 7, 'task_key' => '2cb5ac23', 'status' => 'failed', 'error_message' => $sentence, 'latest_log_line' => $sentence,
            'target_paths_json' => (string) json_encode([self::ODD_PATH], JSON_UNESCAPED_UNICODE), 'updated_at' => '2026-12-19 10:00:00',
        ]);
        self::assertTrue($job->isSuccess(), $job->getMessage());

        return $job->getValue();
    }

    private function jobResource(): JobResource
    {
        $registry = new TaskRegistry();

        return new JobResource($registry, new OptionKeys(self::createStub(ReferenceDirectory::class), $registry, new ResultHandler(new SpyLogger())));
    }
}
