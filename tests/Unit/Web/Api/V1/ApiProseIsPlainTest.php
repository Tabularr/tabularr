<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Api\V1;

use App\Core\Events\EventEntry;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Utils\NameMark;
use App\Tasks\Execution\History\JobFileState;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Api\V1\Http\ErrorCode;
use App\Web\Api\V1\Http\FieldError;
use App\Web\Api\V1\Http\Problem;
use App\Web\Api\V1\Http\V1Responder;
use App\Web\Api\V1\Queries\JobFileRecord;
use App\Web\Api\V1\Resources\EventResource;
use App\Web\Api\V1\Resources\FileHistoryResource;
use App\Web\Api\V1\Resources\HealthResource;
use App\Web\Api\V1\Resources\JobFileResource;
use App\Web\Api\V1\Resources\TaskPresetResource;
use App\Web\Api\V1\Resources\TaskResource;
use App\Web\Http\Request;
use App\Web\Presenters\TaskDefinitionPresenter;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;

/**
 * The API writes the sentences Tabularr wrote, such as an event's message, a run's summary for a
 * file, and a problem's detail, as their words alone, because a caller reads plain text and a
 * mark of a name is a character it would show. Each resource writes its sentences plain itself and
 * keeps a path and a file name as they are stored, and the answer's encoding leaves every text as
 * the resource gives it, because a path that holds U+2061 or U+2062 must name the same file when a
 * caller sends it back.
 */
final class ApiProseIsPlainTest extends TestCase
{
    private const string MARKED = "Set it under \u{2061}Settings \u{2192} Media Tools\u{2062}.";

    private const string PLAIN = "Set it under Settings \u{2192} Media Tools.";

    /** A file name may hold the characters a mark is made of, and the API sends it as it is. */
    private const string ODD_PATH = "/media/a\u{2061}b\u{2062}.mkv";

    public function testAnEventsMessageIsPlain(): void
    {
        $event = new EventEntry('2026-12-19 10:00:00', '2026-12-19 10:00:00', 'warning', 'task', self::MARKED, null, '', 1, null);

        self::assertSame(self::PLAIN, EventResource::toArray($event)['message']);
    }

    public function testAHealthIssuesTitleAndMessageArePlain(): void
    {
        $issue = HealthResource::issue(new HealthIssue('tools', HealthSeverity::Warning, "\u{2061}Tesseract\u{2062} cannot run", self::MARKED));

        self::assertSame(['Tesseract cannot run', self::PLAIN], [$issue['title'], $issue['message']]);
    }

    public function testARunsSummaryOfAFileIsPlainAndItsPathKeepsEveryCharacter(): void
    {
        $file = JobFileResource::toArray(new JobFileRecord(1, JobFileState::Queued, 3, null, self::ODD_PATH, self::MARKED, null, false), static fn(string $path): string => $path);

        self::assertSame([self::PLAIN, self::ODD_PATH], [$file['summary'], $file['path']]);
    }

    public function testASummaryInFileHistoryIsPlain(): void
    {
        $history = FileHistoryResource::toArray([
            'selected_media_file_id' => 3, 'media_item_id' => 0,
            'files' => [['id' => 3, 'file_path' => self::ODD_PATH, 'filename' => "a\u{2061}b\u{2062}.mkv", 'file_extension' => 'mkv', 'file_size' => 1, 'file_mtime' => 0, 'created_at' => '2026-12-19 10:00:00', 'deleted_at' => null, 'deleted_reason' => null]],
            'task_rows' => [['task_job_id' => 9, 'task_key' => '007417ad', 'result_status' => 'success', 'media_file_id' => 3, 'new_media_file_id' => 0, 'report_summary' => self::MARKED, 'created_at' => '2026-12-19 10:00:00', 'effect' => null]],
        ], static fn(string $path): string => $path);

        self::assertSame(self::PLAIN, self::at($history, 'taskRuns', 0, 'summary'));
        self::assertSame([self::ODD_PATH, "a\u{2061}b\u{2062}.mkv"], [self::at($history, 'versions', 0, 'path'), self::at($history, 'versions', 0, 'name')]);
    }

    public function testAProblemsDetailAndItsFieldErrorsArePlain(): void
    {
        $body = (new Problem(ErrorCode::ValidationFailed, self::MARKED, [new FieldError('/options', 'required', self::MARKED)]))->toArray('r1');

        self::assertSame([self::PLAIN, self::PLAIN], [self::at($body, 'detail'), self::at($body, 'errors', 0, 'message')]);
    }

    /** The value at the keys, one level down for each, or null where a level is not an array. */
    private static function at(mixed $value, string|int ...$keys): mixed
    {
        foreach ($keys as $key) {
            $value = is_array($value) ? ($value[$key] ?? null) : null;
        }

        return $value;
    }

    public function testWarningsArePlain(): void
    {
        $response = V1Responder::dataWithWarnings(new Request('GET', '/api/v1/files'), ['path' => self::ODD_PATH], [self::MARKED]);
        $body = json_decode($response->getBody(), true);

        self::assertIsArray($body);
        self::assertSame([self::PLAIN], $body['warnings'] ?? null);
        self::assertSame(['path' => self::ODD_PATH], $body['data'] ?? null, 'The encoding of an answer keeps every character of a path.');
    }

    /** The catalog of every task, its description, its options, and their choices, holds no mark. */
    public function testEveryTasksCatalogIsPlain(): void
    {
        $resource = new TaskResource(new TaskDefinitionPresenter(RunOptionsFactory::with([])));
        $marked = [];
        foreach ((new TaskRegistry())->all() as $definition) {
            $json = (string) json_encode($resource->toArray($definition, []), JSON_UNESCAPED_UNICODE);
            if (str_contains($json, NameMark::OPEN) || str_contains($json, NameMark::CLOSE)) {
                $marked[] = $definition->getLabel();
            }
        }

        self::assertSame([], $marked, 'These tasks answer a mark in their catalog. Write the text with NameMark::plain() in TaskResource.');
    }

    public function testATaskPresetsDescriptionIsPlain(): void
    {
        $preset = TaskPresetResource::toArray(new TaskPreset(1, 'Strict', '007417ad', self::MARKED, [], '2026-12-19 10:00:00', '2026-12-19 10:00:00', null, null, uid: 'p1'), []);

        self::assertSame(self::PLAIN, $preset['description']);
    }
}
