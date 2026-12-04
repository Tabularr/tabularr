<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The text the app produces outside `App\Web` and the browser then renders.
 *
 * A task's label and description, a health issue's title and message, and a progress line
 * are written where the work happens rather than in a view, so the view guard never saw
 * them. The same people read them under the same rules, which is why they meet the
 * standard in CODING_STANDARDS "Prose — text the user reads".
 *
 * Three walks, because the three producers expose their text three different ways. Tasks
 * are read from the registry itself, so what is checked is the value the picker renders
 * rather than a literal that might not reach it. Health issues and progress lines are read
 * from source at their construction and call sites, because building one needs its
 * collaborators and a health check may not run inside a test.
 *
 * The walks are deliberately narrow. Log lines outnumber screen copy several times over in
 * these same files, and a walk over every quoted string in `App\` would drown in them and
 * be turned off within a week. Adding a producer is adding its call shape to one of the
 * three lists.
 */
final class AppProducedTextIsUserFacingTest extends TestCase
{
    private const string APP_DIR = __DIR__ . '/../../../src';
    private const string FIXTURE = __DIR__ . '/data/app-produced-text/banned-producer-text.php';

    /**
     * The floor under the health walk. Eleven issues are constructed today, so a run that
     * finds fewer than eight is a walk that lost a directory rather than a tree that lost
     * its health checks.
     */
    private const int MIN_HEALTH_TEXTS = 8;

    /**
     * The floor under the progress walk. Many call sites pass a variable rather than a
     * literal, so the floor sits at the literal share rather than at the call count.
     */
    private const int MIN_PROGRESS_TEXTS = 20;

    private const int MIN_TASK_TEXTS = 40;

    private const array BANNED_WORDS = [
        'simply',
        'just',
        'actually',
        'genuinely',
        'please',
        'note that',
        'basically',
        'easily',
        'powerful',
        'seamless',
    ];

    /**
     * Calls whose first string argument is a progress line the task monitor shows.
     */
    private const array PROGRESS_CALLS = [
        'note',
        'noteLane',
    ];

    public function testTaskLabelsAndDescriptionsMeetTheStandard(): void
    {
        $violations = [];
        foreach ($this->taskTexts() as $hit) {
            $reason = $this->violation($hit['text']);
            if ($reason === null) {
                continue;
            }
            $violations[] = $hit['where'] . ': ' . $reason . ': ' . $hit['text'];
        }

        self::assertSame([], $violations, implode("\n", $violations));
    }

    public function testHealthIssueTitlesAndMessagesMeetTheStandard(): void
    {
        $violations = [];
        foreach ($this->healthTexts() as $hit) {
            $reason = $this->violation($hit['text']);
            if ($reason === null) {
                continue;
            }
            $violations[] = $hit['where'] . ': ' . $reason . ': ' . $hit['text'];
        }

        self::assertSame([], $violations, implode("\n", $violations));
    }

    public function testProgressLinesMeetTheStandard(): void
    {
        $violations = [];
        foreach ($this->progressTexts() as $hit) {
            $reason = $this->violation($hit['text']);
            if ($reason === null) {
                continue;
            }
            $violations[] = $hit['where'] . ': ' . $reason . ': ' . $hit['text'];
        }

        self::assertSame([], $violations, implode("\n", $violations));
    }

    public function testEachWalkReadsItsWholeTree(): void
    {
        self::assertGreaterThanOrEqual(
            self::MIN_TASK_TEXTS,
            count($this->taskTexts()),
            'The task walk found almost nothing. The registry no longer answers with definitions.',
        );
        self::assertGreaterThanOrEqual(
            self::MIN_HEALTH_TEXTS,
            count($this->healthTexts()),
            'The health walk found almost nothing. HealthIssue is constructed some other way now.',
        );
        self::assertGreaterThanOrEqual(
            self::MIN_PROGRESS_TEXTS,
            count($this->progressTexts()),
            'The progress walk found almost nothing. The reporter methods have been renamed.',
        );
    }

    /**
     * The two source walks, proved against one fixture.
     *
     * One entry per shape, so a renamed method or a changed constructor shows up as a
     * missing key here rather than as a producer that quietly stops being checked.
     */
    public function testTheWalksFailForEachBannedShape(): void
    {
        self::assertFileExists(self::FIXTURE);
        $source = (string) file_get_contents(self::FIXTURE);

        $health = array_column($this->healthTextsFrom($source, 'fixture'), 'text');
        $progress = array_column($this->progressTextsFrom($source, 'fixture'), 'text');

        $reasons = [];
        foreach (array_merge($health, $progress) as $text) {
            $reason = $this->violation($text);
            if ($reason !== null) {
                $reasons[$reason][] = $text;
            }
        }

        foreach (['emdash', 'exclamation', 'are you sure', 'job', 'simply'] as $shape) {
            self::assertArrayHasKey(
                $shape,
                $reasons,
                'The fixture no longer contains producer text banned for ' . $shape . '.',
            );
        }

        self::assertNotSame([], $health, 'The health walk stopped reading the fixture.');
        self::assertNotSame([], $progress, 'The progress walk stopped reading the fixture.');

        foreach (array_merge($health, $progress) as $text) {
            self::assertStringNotContainsString(
                'fixture-log',
                $text,
                'A walk read a log line. Logging is not screen copy.',
            );
        }
    }

    /**
     * Every label and description the task picker renders, read from the registry.
     *
     * @return list<array{where: string, text: string}>
     */
    private function taskTexts(): array
    {
        $hits = [];
        foreach ((new TaskRegistry())->all() as $id => $definition) {
            $hits[] = ['where' => $id . ' label', 'text' => $definition->getLabel()];
            $hits[] = ['where' => $id . ' description', 'text' => $definition->getDescription()];
            foreach ($definition->getOptionsSchema() as $option) {
                if (!is_array($option)) {
                    continue;
                }
                $key = is_string($option['key'] ?? null) ? $option['key'] : '?';
                foreach (['label', 'description'] as $field) {
                    $text = $option[$field] ?? null;
                    if (is_string($text) && $text !== '') {
                        $hits[] = [
                            'where' => $id . ' option ' . $key . ' ' . $field,
                            'text'  => $text,
                        ];
                    }
                }
            }
        }

        return $hits;
    }

    /**
     * @return list<array{where: string, text: string}>
     */
    private function healthTexts(): array
    {
        $hits = [];
        foreach ($this->phpFiles(self::APP_DIR) as $relative => $source) {
            $hits = array_merge($hits, $this->healthTextsFrom($source, $relative));
        }

        return $hits;
    }

    /**
     * The literal arguments of each `new HealthIssue(...)`, which are its title and message.
     *
     * @return list<array{where: string, text: string}>
     */
    private function healthTextsFrom(string $source, string $file): array
    {
        $hits = [];
        $pattern = '/new\s+HealthIssue\s*\((.{0,900}?)\)\s*[;,]/s';
        if (preg_match_all($pattern, $source, $matches, PREG_SET_ORDER) === 0) {
            return $hits;
        }
        foreach ($matches as $match) {
            foreach ($this->stringLiteralsOf($match[1]) as $text) {
                if (!str_contains($text, ' ')) {
                    continue;
                }
                $hits[] = ['where' => $file . ' HealthIssue', 'text' => $text];
            }
        }

        return $hits;
    }

    /**
     * @return list<array{where: string, text: string}>
     */
    private function progressTexts(): array
    {
        $hits = [];
        foreach ($this->phpFiles(self::APP_DIR) as $relative => $source) {
            $hits = array_merge($hits, $this->progressTextsFrom($source, $relative));
        }

        return $hits;
    }

    /**
     * The literal first argument of each progress call.
     *
     * @return list<array{where: string, text: string}>
     */
    private function progressTextsFrom(string $source, string $file): array
    {
        $hits = [];
        foreach (self::PROGRESS_CALLS as $call) {
            $pattern = '/->' . preg_quote($call, '/') . '\s*\(\s*(?:sprintf\s*\(\s*)?(.{0,400}?)\)/s';
            if (preg_match_all($pattern, $source, $matches, PREG_SET_ORDER) === 0) {
                continue;
            }
            foreach ($matches as $match) {
                $literals = $this->stringLiteralsOf($match[1]);
                if ($literals === []) {
                    continue;
                }
                $text = $literals[0];
                if (!str_contains($text, ' ')) {
                    continue;
                }
                $hits[] = ['where' => $file . ' ' . $call . '()', 'text' => $text];
            }
        }

        return $hits;
    }

    /**
     * @return list<string>
     */
    private function stringLiteralsOf(string $fragment): array
    {
        $out = [];
        $pattern = "/'((?:\\\\.|[^'\\\\])*)'|\"((?:\\\\.|[^\"\\\\])*)\"/s";
        if (preg_match_all($pattern, $fragment, $matches, PREG_SET_ORDER) === 0) {
            return $out;
        }
        foreach ($matches as $match) {
            $text = ($match[1] ?? '') !== '' ? $match[1] : ($match[2] ?? '');
            if ($text === '' || preg_match('/\p{L}/u', $text) !== 1) {
                continue;
            }
            $out[] = stripcslashes($text);
        }

        return $out;
    }

    private function violation(string $text): ?string
    {
        if (str_contains($text, '!')) {
            return 'exclamation';
        }
        if (str_contains(mb_strtolower($text), 'are you sure')) {
            return 'are you sure';
        }
        if (preg_match('/\w[ \t]*\x{2014}|\x{2014}[ \t]*\w/u', $text) === 1) {
            return 'emdash';
        }
        $lower = mb_strtolower($text);
        if (preg_match('/(?<![\w-])jobs?(?![\w-])/', $lower) === 1) {
            return 'job';
        }
        foreach (self::BANNED_WORDS as $word) {
            if (preg_match('/(?<![\w-])' . preg_quote($word, '/') . '(?![\w-])/', $lower) === 1) {
                return $word;
            }
        }

        return null;
    }

    /**
     * @return array<string, string> relative path => source
     */
    private function phpFiles(string $root): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
        );
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $path = str_replace('\\', '/', $file->getPathname());
            $marker = strpos($path, '/src/');
            $relative = $marker === false ? $path : substr($path, $marker + 1);
            $files[$relative] = (string) file_get_contents($file->getPathname());
        }

        ksort($files);

        return $files;
    }
}
