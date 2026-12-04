<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Logging\BootError;
use App\Library\TitleTags\Models\TagGroup;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\DataRoot\PinsATemporaryDataRoot;
use Tests\Support\Web\CheckedViewRenderer;

/** Stored view data reports malformed JSON while retaining the page's empty display fallback. */
final class MalformedStoredViewJsonTest extends TestCase
{
    use PinsATemporaryDataRoot;

    /** @var list<string> */
    private array $lines = [];

    protected function setUp(): void
    {
        $this->pinTemporaryDataRoot();
        BootError::setStderrSink(function (string $line): void {
            $this->lines[] = $line;
        });
    }

    protected function tearDown(): void
    {
        BootError::setStderrSink(null);
        $this->unpinTemporaryDataRoot();
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function views(): iterable
    {
        yield 'task trash copies' => ['partials/task-monitor-row.php', ['row' => ['id' => 1, 'status' => 'evaluated', 'file_path' => '/media/a.mkv', 'filename' => 'a.mkv', 'trash_copies_json' => '{broken'], 'jobId' => 1, 'csrfToken' => 'token', 'definition' => []]];
        yield 'task output links' => ['partials/task-monitor-row.php', ['row' => ['id' => 1, 'status' => 'evaluated', 'file_path' => '/media/a.mkv', 'filename' => 'a.mkv', 'output_files_json' => '{broken'], 'jobId' => 1, 'csrfToken' => 'token', 'definition' => []]];
        yield 'detail genres' => ['partials/media-detail-panel.php', ['detail' => ['id' => 1, 'title' => 'Example', 'kind' => 'movie', 'media_manager_details' => ['genres' => '{broken']]]];
        yield 'group join filters' => ['partials/settings/tags/group-editor.php', ['group' => TagGroup::fromRow(['id' => 1, 'name' => 'Example', 'join_filters_json' => '{broken']), 'tagCount' => 0, 'posted' => [], 'error' => '', 'csrfToken' => 'token']];
    }

    /** @param array<string, mixed> $data */
    #[DataProvider('views')]
    public function testMalformedStoredValuesAreReportedWithoutLeakingThePayload(string $template, array $data): void
    {
        $logger = new \Tests\Support\Logging\SpyLogger();
        $handler = new \App\Core\Utils\ResultHandler($logger);
        if ($template === 'partials/task-monitor-row.php') {
            self::assertIsArray($data['row']);
            /** @var array<string, mixed> $row */
            $row = $data['row'];
            $result = \App\Web\Services\TaskMonitorRowData::fromRow($row)->log($handler, __METHOD__);
            self::assertTrue($result->isSuccess());
            $data['row'] = $result->getValue();
        } elseif ($template === 'partials/media-detail-panel.php') {
            self::assertIsArray($data['detail']);
            /** @var array<string, mixed> $detail */
            $detail = $data['detail'];
            $result = \App\Web\Services\MediaDetailTextLists::fromDetail($detail)->log($handler, __METHOD__);
            self::assertTrue($result->isSuccess());
            $data['detailTextLists'] = $result->getValue();
        } else {
            self::assertInstanceOf(TagGroup::class, $data['group']);
            $result = \App\Library\TitleTags\TagGroupService::joinFilters($data['group'])->log($handler, __METHOD__);
            self::assertTrue($result->isSuccess());
            $data['storedFilters'] = $result->getValue();
        }
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $html = $renderer->render($template, $data);
        self::assertNotSame('', $html);
        self::assertStringNotContainsString('{broken', $html);
        $warnings = $logger->messagesAt(\App\Core\Models\LogLevel::Warning);
        self::assertCount(1, $warnings);
        self::assertStringContainsString('Syntax error', $warnings[0]);
        self::assertSame([], $this->lines);
    }
}
