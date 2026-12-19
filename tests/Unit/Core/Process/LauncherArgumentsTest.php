<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Config\Cli\ArgvTokenizer;
use App\Config\Cli\OptionSpecRegistry;
use App\Core\Background\BackgroundLauncher;
use App\Core\Database\Migration\MigrationRunnerLauncher;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextExtractionLauncher;
use App\Notifications\NotificationSenderLauncher;
use App\Tasks\Execution\TaskWorkerLauncher;
use App\Tasks\Scripts\ScriptTaskProbeLauncher;
use App\MediaProcessing\Subtitles\Waveform\WaveformReadLauncher;
use App\Web\Setup\SetupWebhookJobKind;
use App\Web\Setup\SetupWebhookJobLauncher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every detached launcher's arguments pass the option check `cli_boot()` runs in its child.
 * That check exits 1 on an option `OptionSpecRegistry` does not hold, and the launcher still
 * reports a start, so a wrong flag leaves its button dead with a green suite.
 */
final class LauncherArgumentsTest extends TestCase
{
    private const string BIN = __DIR__ . '/../../../../bin';

    /** @return iterable<string, array{string, list<string>}> */
    public static function launchers(): iterable
    {
        yield 'TaskWorkerLauncher' => ['task-worker.php', TaskWorkerLauncher::arguments(26011)];
        yield 'ScriptTaskProbeLauncher, the files without an answer' => ['script-task-probe.php', ScriptTaskProbeLauncher::arguments(false)];
        yield 'ScriptTaskProbeLauncher, every file' => ['script-task-probe.php', ScriptTaskProbeLauncher::arguments(true)];
        yield 'SetupWebhookJobLauncher' => ['setup-webhook-job.php', SetupWebhookJobLauncher::arguments(SetupWebhookJobKind::Move, 'a1b2c3d4e5f60718', 2)];
        yield 'NotificationSenderLauncher' => ['notification-worker.php', NotificationSenderLauncher::arguments()];
        yield 'EmbeddedTextExtractionLauncher' => ['embedded-text-extract.php', EmbeddedTextExtractionLauncher::arguments(2)];
        yield 'WaveformReadLauncher' => ['waveform-read.php', WaveformReadLauncher::arguments(9, 1)];
        yield 'BackgroundLauncher' => [BackgroundLauncher::SCRIPT_NAME, BackgroundLauncher::arguments()];
        yield 'MigrationRunnerLauncher' => ['migrate.php', MigrationRunnerLauncher::arguments()];
    }

    /** @param list<string> $arguments */
    #[DataProvider('launchers')]
    public function testTheLaunchersArgumentsPassTheOptionCheck(string $script, array $arguments): void
    {
        self::assertStringContainsString('cli_boot(', (string) file_get_contents(self::BIN . '/' . $script), $script . ' boots through cli_boot(), whose option check this holds.');

        self::assertSame([], self::unknownOptions($script, $arguments));
    }

    /** The check this test runs catches the flag that once left Check Again dead. */
    public function testAnOptionTheRegistryDoesNotHoldIsCaught(): void
    {
        self::assertSame(['again'], self::unknownOptions('script-task-probe.php', ['unanswered', '--again']));
    }

    /**
     * The options among $arguments that the registry does not hold, read as `cli_boot()` reads
     * them.
     *
     * @param list<string> $arguments
     * @return list<string>
     */
    private static function unknownOptions(string $script, array $arguments): array
    {
        $known = [];
        foreach ((new OptionSpecRegistry())->all() as $spec) {
            $known[$spec->cliKey] = true;
        }
        $unknown = [];
        foreach (ArgvTokenizer::tokenize([$script, ...$arguments]) as ['key' => $key]) {
            if (!isset($known[$key]) && $key !== 'help' && $key !== 'h') {
                $unknown[] = $key;
            }
        }

        return $unknown;
    }
}
