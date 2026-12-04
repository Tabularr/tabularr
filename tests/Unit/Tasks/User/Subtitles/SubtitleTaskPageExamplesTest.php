<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Utils\DisplayUtils;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\FixPreviewFactory;
use Tests\Support\Subtitles\SubtitleCleanerFactory;

/**
 * Holds the Examples of the Fix Subtitle Files and Clean Subtitle Files pages to the tasks:
 * each SRT block followed by "becomes" and a second SRT block is what the task's preview
 * gives for the first block at the task's defaults.
 *
 * The previews are the real ones, and they write what the tasks write.
 */
#[AllowMockObjectsWithoutExpectations]
final class SubtitleTaskPageExamplesTest extends TestCase
{
    private const string PAGES = __DIR__ . '/../../../../../site/content/manual/subtitle-tasks/';

    /** The name the examples give the subtitle, which makes it English. */
    private const string NAME = 'Show - S01E01.en.srt';

    /** @return iterable<string, array{string, string, string}> */
    public static function examples(): iterable
    {
        foreach (['fix-subtitle-files.md' => 2, 'clean-subtitle-files.md' => 2] as $page => $least) {
            $text = str_replace("\r\n", "\n", (string) file_get_contents(self::PAGES . $page));
            $examples = substr($text, (int) strpos($text, "\n## Examples\n"));
            preg_match_all('/```srt\n((?:(?!```).)*)```\n\nbecomes\n\n```srt\n((?:(?!```).)*)```/s', $examples, $matches, PREG_SET_ORDER);
            self::assertGreaterThanOrEqual($least, count($matches), $page . ' lost its examples.');
            foreach ($matches as $index => $match) {
                yield $page . ' example ' . ($index + 1) => [$page, $match[1], $match[2]];
            }
        }
    }

    #[DataProvider('examples')]
    public function testTheExampleIsWhatTheTaskWrites(string $page, string $before, string $after): void
    {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
        $config->method('runOptions')->willReturn(new RunOptions([]));
        $displayUtils = self::createStub(DisplayUtils::class);

        $result = $page === 'fix-subtitle-files.md'
            ? (new FixPreviewFactory($config, $displayUtils))->preview->fromText($before, self::NAME)
            : SubtitleCleanerFactory::pipeline($config, $displayUtils)[0]->fromText($before, self::NAME, SubtitleCleaningOptions::fromValues([]));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $written = $result->getValue()['afterText'];

        self::assertSame(trim($after), trim(str_replace("\r\n", "\n", $written)));
    }
}
