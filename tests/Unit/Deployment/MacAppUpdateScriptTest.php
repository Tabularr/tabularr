<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Runs `deploy/macos/update-app.sh`, which replaces Tabularr.app with the release in a checked disk
 * image, under bash with stand-ins for the macOS programs it calls.
 *
 * The stand-ins answer as macOS does for an image that holds a signed, notarized app of the
 * expected version, and each refusal case changes one answer. No Mac runs these: what only a Mac
 * shows, that hdiutil, codesign, spctl, and Gatekeeper answer so, is checked on a Mac.
 */
final class MacAppUpdateScriptTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SCRIPT = 'deploy/macos/update-app.sh';

    private string $bash;

    private string $root;

    /** @var array<string, string> What the stand-ins answer, by the variable each reads. */
    private array $answers = [];

    protected function setUp(): void
    {
        $bash = ContainerEntrypointRefusalTest::bash();
        if ($bash === null) {
            self::markTestSkipped('No bash on this host to run deploy/macos/update-app.sh with.');
        }
        $this->bash = $bash;
        $this->root = $this->createTemporaryDirectory('mac-app-update');
        foreach (['Applications/Tabularr.app/Contents/MacOS', 'image/Tabularr.app/Contents/MacOS', 'bin', 'tmp'] as $folder) {
            mkdir($this->root . '/' . $folder, 0o777, true);
        }
        file_put_contents($this->root . '/Applications/Tabularr.app/Contents/MacOS/Tabularr', 'old');
        file_put_contents($this->root . '/image/Tabularr.app/Contents/MacOS/Tabularr', 'new');
        file_put_contents($this->root . '/Tabularr.dmg', 'image');
        $this->answers = ['OLD_TEAM' => 'ABCDE12345', 'NEW_TEAM' => 'ABCDE12345', 'VERIFY' => '0', 'NOTARIZED' => '0', 'SHORT' => '0.3.0', 'BUILD' => '200', 'SWAPS' => '1', 'WHOLE' => '0'];
        $this->standIns();
    }

    public function testItSwapsTheAppAndOpensTheNewOne(): void
    {
        [$code, $output] = $this->runScript();

        self::assertSame(0, $code, $output);
        self::assertSame('new', file_get_contents($this->root . '/Applications/Tabularr.app/Contents/MacOS/Tabularr'));
        self::assertSame("checked\r\n0.3.0.200-beta", file_get_contents($this->root . '/outcome.txt'));
        self::assertStringContainsString('open ' . $this->root . '/Applications/Tabularr.app', (string) file_get_contents($this->root . '/calls.log'));
        self::assertFileDoesNotExist($this->root . '/Tabularr.dmg', 'The disk image is deleted once it was used.');
        self::assertSame(['Tabularr.app'], array_values(array_diff(scandir($this->root . '/Applications') ?: [], ['.', '..'])));
    }

    /**
     * On a nearly full disk ditto leaves out the files that do not fit and still answers 0, as it
     * did on macOS 27 with the server's runtime, so the copy itself is checked.
     */
    public function testACopyThatIsNotWholeNeverTakesTheAppsPlace(): void
    {
        $this->answers['WHOLE'] = '1';
        $this->standIns();

        [$code] = $this->runScript();

        self::assertSame(3, $code);
        self::assertSame(
            "refused\r\nThe new app could not be copied into " . $this->root . '/Applications, so nothing was installed.',
            file_get_contents($this->root . '/outcome.txt'),
        );
        self::assertSame('old', file_get_contents($this->root . '/Applications/Tabularr.app/Contents/MacOS/Tabularr'));
        self::assertSame(['Tabularr.app'], array_values(array_diff(scandir($this->root . '/Applications') ?: [], ['.', '..'])));
    }

    /** A script that stops between two renames leaves no app in its place, so the app is never moved away. */
    public function testTheTwoAppsChangePlacesInOneStep(): void
    {
        [$code, $output] = $this->runScript();
        $calls = (string) file_get_contents($this->root . '/calls.log');

        self::assertSame(0, $code, $output);
        self::assertMatchesRegularExpression('~^osascript .*renamex_np.* \\S*/\\.Tabularr\\.app\\.update-\\d+ ' . preg_quote($this->root . '/Applications/Tabularr.app', '~') . '$~m', $calls);
        self::assertSame('new', file_get_contents($this->root . '/Applications/Tabularr.app/Contents/MacOS/Tabularr'));
    }

    public function testAVolumeThatCannotSwapFoldersGetsTwoRenames(): void
    {
        $this->answers['SWAPS'] = '0';
        $this->standIns();

        [$code, $output] = $this->runScript();

        self::assertSame(0, $code, $output);
        self::assertStringContainsString('osascript ', (string) file_get_contents($this->root . '/calls.log'), 'The one step is asked for first.');
        self::assertSame('new', file_get_contents($this->root . '/Applications/Tabularr.app/Contents/MacOS/Tabularr'));
        self::assertSame(['Tabularr.app'], array_values(array_diff(scandir($this->root . '/Applications') ?: [], ['.', '..'])));
    }

    /** An update that was killed could not delete its copy of the app or let go of its disk image. */
    public function testWhatAStoppedUpdateLeftIsCleanedUp(): void
    {
        mkdir($this->root . '/Applications/.Tabularr.app.update-999999/Contents', 0o777, true);
        mkdir($this->root . '/Applications/.Tabularr.app.old-999998/Contents', 0o777, true);
        mkdir($this->root . '/tmp/tabularr-update.AbCdEf');

        [$code, $output] = $this->runScript();

        self::assertSame(0, $code, $output);
        self::assertSame(['Tabularr.app'], array_values(array_diff(scandir($this->root . '/Applications') ?: [], ['.', '..'])));
        self::assertDirectoryDoesNotExist($this->root . '/tmp/tabularr-update.AbCdEf');
        self::assertMatchesRegularExpression('/^hdiutil detach \S*tabularr-update\.AbCdEf /m', (string) file_get_contents($this->root . '/calls.log'));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function refusals(): iterable
    {
        yield 'an app with no Developer ID' => ['OLD_TEAM', 'not set', 'This Tabularr app has no Developer ID signature to compare the update with, so nothing was installed. Install the update from its disk image yourself.'];
        yield 'another team' => ['NEW_TEAM', 'ZZZZZ99999', 'The app in the disk image is not signed by the developer who signed this one, so nothing was installed.'];
        yield 'a broken signature' => ['VERIFY', '1', 'The app in the disk image does not pass its signature check, so nothing was installed.'];
        yield 'not notarized' => ['NOTARIZED', '3', 'macOS does not accept the app in the disk image as notarized, so nothing was installed.'];
        yield 'another version' => ['BUILD', '199', 'The app in the disk image is version 0.3.0 (199) rather than 0.3.0.200-beta, so nothing was installed.'];
    }

    #[DataProvider('refusals')]
    public function testItRefusesAndLeavesTheAppAsItWas(string $answer, string $value, string $reason): void
    {
        $this->answers[$answer] = $value;
        $this->standIns();

        [$code] = $this->runScript();

        self::assertSame(3, $code);
        self::assertSame("refused\r\n" . $reason, file_get_contents($this->root . '/outcome.txt'));
        self::assertSame('old', file_get_contents($this->root . '/Applications/Tabularr.app/Contents/MacOS/Tabularr'));
        self::assertDoesNotMatchRegularExpression('/^open /m', (string) @file_get_contents($this->root . '/calls.log'), 'The app is not opened again.');
        self::assertSame(['Tabularr.app'], array_values(array_diff(scandir($this->root . '/Applications') ?: [], ['.', '..'])));
    }

    /** @return array{int, string} */
    private function runScript(): array
    {
        $process = new Process(
            [$this->bash, dirname(__DIR__, 3) . '/' . self::SCRIPT, '--image', $this->root . '/Tabularr.dmg', '--app', $this->root . '/Applications/Tabularr.app',
                '--version', '0.3.0.200-beta', '--outcome', $this->root . '/outcome.txt'],
            null,
            ['PATH' => $this->root . '/bin' . PATH_SEPARATOR . (string) getenv('PATH'), 'TMPDIR' => $this->root . '/tmp', 'TABULARR_UPDATE_GRACE_SECONDS' => '0', 'MOUNTED_IMAGE' => $this->root . '/image'],
        );
        $process->run();

        return [(int) $process->getExitCode(), $process->getOutput() . $process->getErrorOutput()];
    }

    /** Writes each stand-in, which logs its call and answers what {@see $answers} says. */
    private function standIns(): void
    {
        $log = $this->root . '/calls.log';
        $scripts = [
            // `attach` mounts the image by copying its folder to the mount point.
            'hdiutil'  => 'if [ "$1" = attach ]; then cp -R "$MOUNTED_IMAGE/." "$7"; fi',
            'codesign' => 'case "$1" in -dv) case "$2" in *image*|*tabularr-update*) echo "TeamIdentifier=' . $this->answers['NEW_TEAM'] . '" >&2 ;; *) echo "TeamIdentifier=' . $this->answers['OLD_TEAM'] . '" >&2 ;; esac ;; --verify) case "${*: -1}" in *.Tabularr.app.update-*) exit ' . $this->answers['WHOLE'] . ' ;; *) exit ' . $this->answers['VERIFY'] . ' ;; esac ;; esac',
            'spctl'    => 'exit ' . $this->answers['NOTARIZED'],
            'defaults' => 'case "$3" in CFBundleShortVersionString) echo ' . $this->answers['SHORT'] . ' ;; CFBundleVersion) echo ' . $this->answers['BUILD'] . ' ;; esac',
            'ditto'    => 'cp -R "$1" "$2"',
            'open'     => ':',
            'ps'       => ':',
            'lsof'     => ':',
            // The swap answers 0 where the volume has it, as APFS does, and -1 where it does not.
            'osascript' => 'if [ ' . $this->answers['SWAPS'] . ' = 1 ]; then for last; do :; done; one="${*: -2:1}"; command -p mv "$one" "$one.x" && command -p mv "$last" "$one" && command -p mv "$one.x" "$last"; echo 0; else echo -1; fi',
        ];
        foreach ($scripts as $name => $body) {
            file_put_contents($this->root . '/bin/' . $name, "#!/bin/bash\necho \"{$name} \$*\" >> '{$log}'\n{$body}\n");
            chmod($this->root . '/bin/' . $name, 0o755);
        }
    }
}
