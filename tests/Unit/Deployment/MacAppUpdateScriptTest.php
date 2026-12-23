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

    /**
     * The window's process, as the stand-in for lsof answers it. The script really sends it SIGTERM, so
     * the number is one that no system gives a process, and not one that another program can have.
     */
    private const string WINDOW_PROCESS = '99999999';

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
        // The new app's program logs its start, as the stand-ins do.
        file_put_contents($this->root . '/image/Tabularr.app/Contents/MacOS/Tabularr', self::newProgram($this->root));
        chmod($this->root . '/image/Tabularr.app/Contents/MacOS/Tabularr', 0o755);
        file_put_contents($this->root . '/Tabularr.dmg', 'image');
        $this->answers = ['OLD_TEAM' => 'ABCDE12345', 'NEW_TEAM' => 'ABCDE12345', 'VERIFY' => '0', 'NOTARIZED' => '0', 'SHORT' => '0.3.0', 'BUILD' => '200', 'SWAPS' => '1', 'WHOLE' => '0', 'DITTO' => '', 'FREE_KB' => '9000000', 'WINDOW_PID' => ''];
        $this->standIns();
    }

    public function testItSwapsTheAppAndOpensTheNewOne(): void
    {
        [$code, $output] = $this->runScript();

        self::assertSame(0, $code, $output);
        self::assertSame(self::newProgram($this->root), file_get_contents($this->root . '/Applications/Tabularr.app/Contents/MacOS/Tabularr'));
        self::assertSame("checked\r\n0.3.0.200-beta", file_get_contents($this->root . '/outcome.txt'));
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

    /**
     * The new app comes back as the old one was, because an update can be started in a browser on
     * another computer. The app notes what it shows beside its process number, and a note of
     * another process, such as one a crash left, is not believed.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function whatWasOnTheScreen(): iterable
    {
        yield 'a window' => [self::WINDOW_PROCESS, self::WINDOW_PROCESS . ' window', 'open %s --args --after-update=window'];
        yield 'the menu bar icon alone' => [self::WINDOW_PROCESS, self::WINDOW_PROCESS . ' menu-bar', 'open -g %s --args --after-update=menu-bar'];
        yield 'nothing, because the app was quit' => ['', self::WINDOW_PROCESS . ' window', 'started %s --after-update=nothing'];
        yield 'an app that wrote no note' => [self::WINDOW_PROCESS, '', 'open %s --args --after-update=window'];
        yield 'a note of a process that ended' => [self::WINDOW_PROCESS, '812 menu-bar', 'open %s --args --after-update=window'];
    }

    #[DataProvider('whatWasOnTheScreen')]
    public function testTheNewAppComesBackTheWayTheOldOneWas(string $process, string $note, string $start): void
    {
        $this->answers['WINDOW_PID'] = $process;
        $this->standIns();
        $this->noteOnTheScreen($note);

        [$code, $output] = $this->runScript();

        self::assertSame(0, $code, $output);
        self::assertSame([sprintf($start, $this->root . '/Applications/Tabularr.app')], $this->starts());
    }

    /** An app that stays because the swap failed comes back the same way, and not at all when it was quit. */
    public function testTheOldAppComesBackTheSameWayWhenTheSwapFails(): void
    {
        foreach ([self::WINDOW_PROCESS . ' menu-bar' => ['open -g %s --args --after-update=menu-bar'], '' => []] as $note => $starts) {
            $this->answers['SWAPS'] = '0';
            $this->answers['WINDOW_PID'] = $note === '' ? '' : self::WINDOW_PROCESS;
            file_put_contents($this->root . '/Tabularr.dmg', 'image');
            $this->standIns();
            $this->noteOnTheScreen($note);
            file_put_contents($this->root . '/bin/mv', "#!/bin/bash\ncase \"\$*\" in *.Tabularr.app.*) exit 1 ;; esac\ncommand -p mv \"\$@\"\n");
            chmod($this->root . '/bin/mv', 0o755);

            [$code, $output] = $this->runScript();

            self::assertSame(1, $code, $output);
            self::assertStringStartsWith("refused\r\nThe new app could not take the place", (string) file_get_contents($this->root . '/outcome.txt'));
            self::assertSame(array_map(fn(string $start): string => sprintf($start, $this->root . '/Applications/Tabularr.app'), $starts), $this->starts());
        }
    }

    /**
     * Each cause that was found has a sentence of its own, with what the person can do. ditto said
     * nothing on a nearly full disk, so there the sizes say it.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function fullDisks(): iterable
    {
        yield 'ditto leaves files out and says nothing' => ['', '1', 'There is not enough free space in %s for the new version, so nothing was installed. It needs 640 MB, and 160 MB is free. Free up some space, and then install the update again.'];
        yield 'ditto says so' => ['No space left on device', '0', 'There is not enough free space in %s for the new version, so nothing was installed. It needs 640 MB, and 160 MB is free. Free up some space, and then install the update again.'];
    }

    #[DataProvider('fullDisks')]
    public function testAFullDiskSaysHowMuchIsNeededAndHowMuchIsFree(string $said, string $whole, string $reason): void
    {
        $this->answers['DITTO'] = $said;
        $this->answers['WHOLE'] = $whole;
        $this->answers['FREE_KB'] = '153600';
        $this->standIns();

        self::assertSame([3, "refused\r\n" . sprintf($reason, $this->root . '/Applications')], $this->refusal());
    }

    /** A full disk that the sizes do not show, such as a quota's, is named without figures that would contradict it. */
    public function testAFullDiskTheSizesDoNotShowIsNamedWithoutThem(): void
    {
        $this->answers['DITTO'] = 'No space left on device';
        $this->standIns();

        self::assertSame(
            [3, "refused\r\nThere is not enough free space in " . $this->root . '/Applications for the new version, so nothing was installed. Free up some space, and then install the update again.'],
            $this->refusal(),
        );
    }

    public function testAFolderThisAccountMayNotWriteToSaysWhatToDo(): void
    {
        foreach (['Permission denied', 'Operation not permitted'] as $complaint) {
            file_put_contents($this->root . '/bin/mkdir', "#!/bin/bash\necho \"mkdir: \$1: {$complaint}\" >&2\nexit 1\n");
            chmod($this->root . '/bin/mkdir', 0o755);
            file_put_contents($this->root . '/Tabularr.dmg', 'image');
            $parent = $this->root . '/Applications';

            self::assertSame(
                [3, "refused\r\nYour account on this Mac may not add apps to {$parent}, so nothing was installed. To install the update yourself, download the disk image of the new version and drag Tabularr from it into {$parent} in the Finder, which asks for the name and password of an administrator."],
                $this->refusal(),
            );
        }
    }

    /** A copy that fails for a third reason names no cause, because none was found. */
    public function testACopyThatFailsForAnotherReasonNamesNone(): void
    {
        $this->answers['DITTO'] = 'Input/output error';
        $this->standIns();

        self::assertSame([3, "refused\r\nThe new app could not be copied into " . $this->root . '/Applications, so nothing was installed.'], $this->refusal());
    }

    /** @return array{int, string} The script's exit code and the outcome it wrote. */
    private function refusal(): array
    {
        [$code] = $this->runScript();

        return [$code, (string) file_get_contents($this->root . '/outcome.txt')];
    }

    /** What the app wrote about its screen, in the home folder the script runs with. */
    private function noteOnTheScreen(string $note): void
    {
        $folder = $this->root . '/home/Library/Application Support/com.tabularr.tabularr.shell';
        @mkdir($folder, 0o777, true);
        file_put_contents($folder . '/on-screen', $note === '' ? '' : $note . "\n");
    }

    /** @return list<string> How the script started an app, through `open` or by its program. */
    private function starts(): array
    {
        $lines = explode("\n", (string) file_get_contents($this->root . '/calls.log'));
        unlink($this->root . '/calls.log');

        return array_values(array_filter($lines, static fn(string $line): bool => str_starts_with($line, 'open ') || str_starts_with($line, 'started ')));
    }

    /** A script that stops between two renames leaves no app in its place, so the app is never moved away. */
    public function testTheTwoAppsChangePlacesInOneStep(): void
    {
        [$code, $output] = $this->runScript();
        $calls = (string) file_get_contents($this->root . '/calls.log');

        self::assertSame(0, $code, $output);
        self::assertMatchesRegularExpression('~^osascript .*renamex_np.* \\S*/\\.Tabularr\\.app\\.update-\\d+ ' . preg_quote($this->root . '/Applications/Tabularr.app', '~') . '$~m', $calls);
        self::assertSame(self::newProgram($this->root), file_get_contents($this->root . '/Applications/Tabularr.app/Contents/MacOS/Tabularr'));
    }

    public function testAVolumeThatCannotSwapFoldersGetsTwoRenames(): void
    {
        $this->answers['SWAPS'] = '0';
        $this->standIns();

        [$code, $output] = $this->runScript();

        self::assertSame(0, $code, $output);
        self::assertStringContainsString('osascript ', (string) file_get_contents($this->root . '/calls.log'), 'The one step is asked for first.');
        self::assertSame(self::newProgram($this->root), file_get_contents($this->root . '/Applications/Tabularr.app/Contents/MacOS/Tabularr'));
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

    private static function newProgram(string $root): string
    {
        return "#!/bin/bash\necho \"started \${0%/Contents/*} \$*\" >> '{$root}/calls.log'\n";
    }

    /** @return array{int, string} */
    private function runScript(): array
    {
        $process = new Process(
            [$this->bash, dirname(__DIR__, 3) . '/' . self::SCRIPT, '--image', $this->root . '/Tabularr.dmg', '--app', $this->root . '/Applications/Tabularr.app',
                '--version', '0.3.0.200-beta', '--outcome', $this->root . '/outcome.txt'],
            null,
            ['PATH' => $this->root . '/bin' . PATH_SEPARATOR . (string) getenv('PATH'), 'TMPDIR' => $this->root . '/tmp', 'TABULARR_UPDATE_GRACE_SECONDS' => '0', 'MOUNTED_IMAGE' => $this->root . '/image', 'HOME' => $this->root . '/home', 'BASH_ENV' => $this->root . '/first.sh'],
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
            'ditto'    => 'cp -R "$1" "$2"' . ($this->answers['DITTO'] === '' ? '' : '; echo "ditto: $2/Contents/a: ' . $this->answers['DITTO'] . '" >&2; exit 1'),
            // The app takes 640 MB and the part of it that was copied 10 MB.
            'du'       => 'case "$2" in *.Tabularr.app.update-*) echo "10240	$2" ;; *) echo "655360	$2" ;; esac',
            'df'       => 'echo Filesystem; echo "/dev/disk3s5 900000000 1 ' . $this->answers['FREE_KB'] . ' 1% /"',
            'open'     => ':',
            'ps'       => ':',
            // The window's process, until it was asked to quit and looked for again.
            'lsof'     => 'if [ -n "' . $this->answers['WINDOW_PID'] . '" ]; then n=$(cat "$0.n" 2>/dev/null); echo x >> "$0.n"; [ "$(wc -l < "$0.n")" -gt 2 ] || echo "' . $this->answers['WINDOW_PID'] . '"; fi',            // The swap answers 0 where the volume has it, as APFS does, and -1 where it does not.
            'osascript' => 'if [ ' . $this->answers['SWAPS'] . ' = 1 ]; then for last; do :; done; one="${*: -2:1}"; command -p mv "$one" "$one.x" && command -p mv "$last" "$one" && command -p mv "$one.x" "$last"; echo 0; else echo -1; fi',
        ];
        @unlink($this->root . '/bin/lsof.n');
        // Git for Windows puts its own programs before the PATH it is given, so the stand-ins for
        // programs it has, such as df, are put first again as bash starts.
        file_put_contents($this->root . '/first.sh', 'PATH="$(cd ' . "'{$this->root}/bin'" . ' && pwd):$PATH"' . "\n");
        foreach ($scripts as $name => $body) {
            file_put_contents($this->root . '/bin/' . $name, "#!/bin/bash\necho \"{$name} \$*\" >> '{$log}'\n{$body}\n");
            chmod($this->root . '/bin/' . $name, 0o755);
        }
    }
}
