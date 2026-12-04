<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Platform\HostPlatform;
use App\Web\Presenters\RestartEffect;
use App\Web\Presenters\ScriptTaskInstall;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/** The Script Tasks page while script tasks are off: each install sees its own steps and no other's. */
final class ScriptTasksOffViewTest extends TestCase
{
    private const array OPENERS = ['sudoedit', 'nano data', 'podman unshare', 'docker cp', 'notepad', 'open -e'];

    /** @return iterable<string, array{ScriptTaskInstall, string, string, list<string>, bool}> The install, its config.json, its name, its openers and whether Restart is offered. */
    public static function installs(): iterable
    {
        yield 'a Linux package' => [ScriptTaskInstall::LinuxPackage, '/var/lib/tabularr/config.json', 'Linux package', ['sudoedit'], true];
        yield 'Docker' => [ScriptTaskInstall::Docker, '/data/config.json', 'Docker', ['nano data', 'docker cp'], true];
        yield 'Docker Desktop' => [ScriptTaskInstall::DockerDesktop, '/data/config.json', 'Docker Desktop', ['docker cp'], false];
        yield 'Podman' => [ScriptTaskInstall::Podman, '/data/config.json', 'Podman', ['podman unshare'], true];
        yield 'the Windows service' => [ScriptTaskInstall::WindowsService, 'C:\\ProgramData\\Tabularr\\config.json', 'Windows service', ['notepad'], true];
        yield 'Tabularr Desktop' => [ScriptTaskInstall::TabularrDesktop, 'C:\\ProgramData\\Tabularr\\config.json', 'Tabularr Desktop', ['notepad'], true];
        yield 'a Mac' => [ScriptTaskInstall::Mac, '/Users/sam/Library/Application Support/Tabularr/config.json', 'Mac', ['open -e'], true];
        yield 'a supervised checkout' => [ScriptTaskInstall::Other, '/srv/tabularr/data/config.json', '', [], true];
    }

    /** @param list<string> $openers */
    #[DataProvider('installs')]
    public function testEachInstallSeesItsOwnSteps(ScriptTaskInstall $install, string $configPath, string $name, array $openers, bool $restart): void
    {
        $html = self::render($install, $configPath);

        self::assertSame($openers, array_values(array_filter(self::OPENERS, static fn(string $opener): bool => str_contains($html, $opener))));
        self::assertStringContainsString('Script tasks are off, and only someone who can edit config.json on the server can turn them on.', $html);
        self::assertStringContainsString('<code>' . htmlspecialchars('"script_tasks_enabled": true,', ENT_QUOTES) . '</code>', $html);
        self::assertStringContainsString(htmlspecialchars($install->openCommand($configPath), ENT_QUOTES), $html);
        self::assertSame($restart ? 1 : 0, substr_count($html, 'data-action="system.restart"'));
        self::assertSame($name, preg_match('~<h2>Turn on Script Tasks(.*?)</h2>~', $html, $title) === 1 ? trim(strip_tags($title[1])) : null);
    }

    /** Every line a reader types has a button that copies it whole. */
    public function testEveryLineHasItsCopyButton(): void
    {
        foreach (self::installs() as $name => [$install, $configPath]) {
            $html = self::render($install, $configPath);
            preg_match_all('~<div class="script-tasks-command"><code>(.*?)</code>\s*<button[^>]*\sdata-action="clipboard\.copy" data-copy-text="(.*?)">~s', $html, $lines);

            self::assertCount(substr_count($html, 'class="script-tasks-command"'), $lines[1], $name);
            self::assertNotSame([], $lines[1], $name);
            self::assertSame($lines[1], $lines[2], $name);
        }
    }

    /** Docker asks which, shows the folder's steps first, and offers the app's restart for those alone. */
    public function testDockerHoldsTheStepsForAFolderAndForAVolume(): void
    {
        $html = self::render(ScriptTaskInstall::Docker, '/data/config.json');
        if (preg_match('~<ol class="script-tasks-steps" data-script-tasks-steps="folder">(.*?)</ol>.*?<ol class="script-tasks-steps" data-script-tasks-steps="volume" hidden>(.*?)</ol>~s', $html, $lists) !== 1) {
            self::fail('The page holds a list for a folder and a hidden one for a volume.');
        }
        [, $folder, $volume] = $lists;

        self::assertStringContainsString('nano data/config.json', $folder);
        self::assertStringContainsString('system.restart', $folder);
        self::assertStringNotContainsString('docker', $folder);
        self::assertStringContainsString('docker cp tabularr:/data/config.json config.json', $volume);
        self::assertStringContainsString('docker restart tabularr', $volume);
        self::assertStringNotContainsString('system.restart', $volume);
        self::assertSame(2, substr_count($html, 'data-action-change="script-tasks.show-steps"'));
    }

    /** Nothing would act on the request, so the step is words and the path alone. */
    public function testAnUnsupervisedInstallHasNoButton(): void
    {
        $html = self::render(ScriptTaskInstall::Other, '/srv/tabularr/data/config.json', canRestart: false);

        self::assertStringNotContainsString('system.restart', $html);
        self::assertStringContainsString('Stop Tabularr, and start it again the same way it was started.', $html);
        self::assertStringContainsString('data-copy-text="/srv/tabularr/data/config.json"', $html);
    }

    public function testTheRestartStepSaysWhatBecomesOfRunningTasks(): void
    {
        $html = self::render(ScriptTaskInstall::LinuxPackage, '/var/lib/tabularr/config.json');

        self::assertStringContainsString('The change applies once Tabularr restarts. ' . RestartEffect::onTasksFromButton(HostPlatform::current(), 'the Restart button on the right'), $html);
        self::assertStringNotContainsString(RestartEffect::onTasks(HostPlatform::current()), $html);
    }

    private static function render(ScriptTaskInstall $install, string $configPath, bool $canRestart = true): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/settings/script-tasks/off.php', [
            'install'        => $install,
            'configJsonPath' => $configPath,
            'dataRoot'       => str_replace(['/config.json', '\\config.json'], '', $configPath),
            'canRestart'     => $canRestart,
        ]);
    }
}
