<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use App\Core\Utils\DateFormatter;
use App\Web\Presenters\BadgeTone;
use App\Web\Templating\ViewRenderer;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/** Covers the results strip's task, date, outcome, and actions. */
final class MediaTableJsonTextTest extends TestCase
{
    public function testStripNamesTheTaskWhenItRanAndItsOutcome(): void
    {
        $xpath = $this->header([
            'job_id' => 42, 'task_label' => 'Find Untracked <Files>', 'run_at' => '2026-10-24 20:00:00', 'can_retry' => true,
            'outcomes' => [
                ['text' => '12 untracked', 'tone' => BadgeTone::Accent, 'hint' => '12 untracked of 3,600 checked'],
                ['text' => '2 failed', 'tone' => BadgeTone::Danger, 'hint' => ''],
            ],
        ]);
        self::assertSame('Find Untracked <Files>', $xpath->evaluate('string(//aside/header/strong)'));
        self::assertSame('2026-10-24, 13:00', $xpath->evaluate('string(//aside//span[@class="task-result-context-when"])'));
        self::assertStringContainsString('Current values may have changed since this run.', self::text($xpath, 'string(//aside//span[@class="task-result-context-when"]/@data-tooltip)'));
        self::assertSame('12 untracked', $xpath->evaluate('string(//aside/header/span[@class="badge badge--accent"])'));
        self::assertSame('12 untracked of 3,600 checked', $xpath->evaluate('string(//aside/header/span[@class="badge badge--accent"]/@data-tooltip)'));
        self::assertSame('2 failed', $xpath->evaluate('string(//aside/header/span[@class="badge badge--danger"])'));
        self::assertSame('/partials/task-monitor/42', $xpath->evaluate('string(//nav[@aria-label="Run actions"]/button[normalize-space()="Open Task Monitor"]/@hx-get)'));
        self::assertSame('/ui/tasks/42/retry', $xpath->evaluate('string(//nav[@aria-label="Run actions"]/button/@hx-post)'));
        self::assertSame(0.0, $xpath->evaluate('count(//nav[@aria-label="Run actions"]/button/@hx-vals)'));
    }

    public function testStripIsFlushWithTheTableAndCarriesNeitherScopeNorOptions(): void
    {
        $xpath = $this->header([
            'scope_label' => 'TV Shows', 'scope_paths' => ['/media/tv'],
            'option_groups' => [['title' => 'Task options', 'rows' => [['label' => 'A', 'value' => 'B', 'tags' => [], 'hint' => '']]]],
        ]);
        self::assertSame('task-result-context', $xpath->evaluate('string(//aside/@class)'));
        self::assertSame(0.0, $xpath->evaluate('count(//aside//details)'));
        self::assertStringNotContainsString('TV Shows', self::text($xpath, 'string(//aside)'));
    }

    public function testStripLeavesTheResultsThroughTheChipsOwnAction(): void
    {
        $exit = '//nav[@aria-label="Run actions"]/button[last()]';
        $xpath = $this->header([]);
        self::assertSame('Exit Results', trim(self::text($xpath, "string($exit)")));
        self::assertSame('path-nav-clear-task-results', $xpath->evaluate("string($exit/@data-action)"));
    }

    public function testNewerRunNoticeLinksToItsResultsAndRetryRespectsLibraryAccess(): void
    {
        $xpath = $this->header(['job_id' => 42, 'newer_job_id' => 43, 'can_retry' => true, 'writes_files' => true], true);
        self::assertSame('/media?task_result_job_id=43', $xpath->evaluate('string(//aside/header/a/@href)'));
        self::assertSame(1.0, $xpath->evaluate('count(//nav[@aria-label="Run actions"]/button[@hx-post]/@disabled)'));
        $finder = $this->header(['can_retry' => true, 'writes_files' => false], true);
        self::assertSame(0.0, $finder->evaluate('count(//nav[@aria-label="Run actions"]/button[@hx-post]/@disabled)'));
        $active = $this->header(['can_retry' => false]);
        self::assertSame(0.0, $active->evaluate('count(//nav[@aria-label="Run actions"]/button[@hx-post])'));
        self::assertSame(0.0, $active->evaluate('count(//aside/header/a)'));
    }

    public function testOverlayReceivesStoredMatchCountsAndSentenceWords(): void
    {
        foreach ([0, 1, 12, 1234] as $count) {
            $xpath = $this->header(['is_finder' => true, 'match_count' => $count, 'result_words' => ['match' => 'Untracked']]);
            self::assertSame('1', $xpath->evaluate('string(//aside/@data-result-finder)'));
            self::assertSame((string) $count, $xpath->evaluate('string(//aside/@data-result-match-count)'));
            self::assertSame('untracked', $xpath->evaluate('string(//aside/@data-result-match-word)'));
        }
        $default = $this->header([]);
        self::assertSame('0', $default->evaluate('string(//aside/@data-result-finder)'));
        self::assertSame('found', $default->evaluate('string(//aside/@data-result-match-word)'));
        $acronym = $this->header(['result_words' => ['match' => 'AAC SBR audio']]);
        self::assertSame('AAC SBR audio', $acronym->evaluate('string(//aside/@data-result-match-word)'));
    }

    public function testOverlayWordsRemainEscapedAttributeText(): void
    {
        $word = 'AAC "\'&<> files';
        $xpath = $this->header(['result_words' => ['match' => $word]]);
        self::assertSame($word, $xpath->evaluate('string(//aside/@data-result-match-word)'));
        self::assertSame(1.0, $xpath->evaluate('count(//aside)'));
    }

    /** @param array<string, mixed> $context */
    private function header(array $context, bool $readOnly = false): DOMXPath
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 5) . '/src/Web/Views');
        $html = $renderer->render('partials/media-table.php', [
            'task_result_context' => $context,
            'libraryReadOnly' => $readOnly,
            'dateFormatter' => new DateFormatter('iso', 'America/Los_Angeles'),
        ]);
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">' . $html);
        return new DOMXPath($document);
    }

    private static function text(DOMXPath $xpath, string $expression): string
    {
        $value = $xpath->evaluate($expression);
        self::assertIsString($value);
        return $value;
    }
}
