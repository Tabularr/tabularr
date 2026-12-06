<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use App\Core\Utils\DateFormatter;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/** Pins the Task Results menu's match count to the task's words and the standard count format. */
final class TaskResultsListCountsTest extends TestCase
{
    public function testTheCountReadsInTheTasksWordWithThousandsSeparators(): void
    {
        $html = $this->render([
            self::job(1, 1234, 'untracked'),
            self::job(2, 0, 'flagged'),
            self::job(3, 5, ''),
        ]);

        self::assertStringContainsString('<span class="task-results-item-finding">1,234 untracked</span>', $html);
        self::assertStringNotContainsString('found', $html);
        self::assertStringContainsString('None flagged', $html);
        self::assertStringNotContainsString('<span class="task-results-item-finding">5', $html);
    }

    public function testEarlierRunsStayFoldedAndRetainNativeResultLinksAndEscapedScope(): void
    {
        $latest = self::job(12, 0, 'untracked');
        $latest['scope'] = 'TV Shows <HQ>';
        $latest['older_runs'] = [self::job(10, 5, 'untracked')];
        $html = $this->render([$latest, self::job(11, 0, 'found')]);
        self::assertStringContainsString('None untracked', $html);
        self::assertStringContainsString('Nothing found', $html);
        self::assertStringContainsString('TV Shows &lt;HQ&gt;', $html);
        self::assertStringContainsString('<summary class="task-results-history-summary">1 earlier run</summary>', $html);
        self::assertStringNotContainsString('<details open', $html);
        self::assertStringNotContainsString('target="_blank"', $html);
        self::assertStringContainsString('href="/media?task_result_job_id=10"', $html);
        self::assertLessThan(strpos($html, '<details'), strpos($html, 'data-job-id="12"'));
        self::assertLessThan(strpos($html, '</details>'), strpos($html, 'data-job-id="10"'));
        self::assertGreaterThan(strpos($html, '</details>'), strpos($html, 'data-job-id="11"'));
    }

    public function testARunShowsItsScopeInShortWithTheFullListOnHoverAndItsDateAndTime(): void
    {
        $job = self::job(1, 568, 'untracked');
        $job['scope'] = 'TV Shows and 2 more libraries';
        $job['scope_labels'] = ['TV Shows', 'Anime', 'Movies'];
        $job['finished_at'] = '2026-11-21 22:32:00';
        $html = (new CheckedViewRenderer(dirname(__DIR__, 5) . '/src/Web/Views'))->render('partials/task-results-list.php', [
            'jobs' => [$job],
            'dateFormatter' => new DateFormatter(DateFormatter::FORMAT_ISO, 'America/Los_Angeles'),
        ]);

        self::assertStringContainsString("<span class=\"task-results-item-scope\" data-tooltip=\"TV Shows\nAnime\nMovies\">TV Shows and 2 more libraries</span>", $html);
        self::assertStringContainsString('<span class="task-results-item-date">2026-11-21</span>14:32</span>', $html);
        self::assertStringContainsString('run #1"', $html);
    }

    public function testAFinderWhoseWordIsANounSaysItFoundNoneInItsOwnWords(): void
    {
        $job = self::job(1, 0, 'skips');
        $job['none_word'] = 'no skips';
        $html = $this->render([$job]);
        self::assertStringContainsString('No skips', $html);
        self::assertStringNotContainsString('None skips', $html);
    }

    public function testAnEmptyNonFinderDoesNotClaimNothingWasFound(): void
    {
        $job = self::job(1, 0, 'modified');
        $job['is_finder'] = false;
        self::assertStringNotContainsString('None modified', $this->render([$job]));
    }

    /** @return array<string, mixed> */
    private static function job(int $id, int $found, string $word): array
    {
        return [
            'job_id' => $id, 'task_key' => '15b5854f', 'label' => 'Find Untracked Episode Files', 'icon' => 'fa-file',
            'found' => $found, 'found_word' => $word, 'total' => 3600, 'finished_at' => '', 'is_finder' => true,
        ];
    }

    /** @param list<array<string, mixed>> $jobs */
    private function render(array $jobs): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 5) . '/src/Web/Views'))->render('partials/task-results-list.php', ['jobs' => $jobs]);
    }
}
