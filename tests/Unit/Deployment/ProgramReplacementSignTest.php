<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use App\Core\Process\ProgramReplacement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The scripts of the three Linux packages and the app agree on the sign that says a package
 * replaces the program: where it stands, what it holds, and who takes it back. A script that wrote
 * another file, or never took it back, would leave the server starting runs from half of each
 * version, or none until the time limit.
 */
final class ProgramReplacementSignTest extends TestCase
{
    /** @return iterable<string, array{string, string}> the script and the process it names */
    public static function writers(): iterable
    {
        yield '.deb' => ['deploy/debian/preinst', '0'];
        yield '.rpm' => ['deploy/rpm/tabularr.spec', '$PPID'];
        yield 'Arch' => ['deploy/arch/tabularr.install', '$PPID'];
    }

    /**
     * The sign is written beside its place and renamed into it, so a half-written one is never
     * read, and it is written only for a server that runs, because nothing else starts a run.
     */
    #[DataProvider('writers')]
    public function testEachPackageWritesTheSignTheAppReads(string $script, string $process): void
    {
        $text = self::code($script);
        $sign = preg_quote(ProgramReplacement::SIGN, '/');

        self::assertMatchesRegularExpression(
            '/systemctl is-active --quiet tabularr\.service.*?\n\s*echo "\$\(date \+%s\) ' . preg_quote($process, '/') . '" >' . $sign . '\.new(?: &&)?\n\s*chmod 0644 ' . $sign . '\.new(?: &&)?\n\s*mv -f ' . $sign . '\.new ' . $sign . '\n/s',
            $text,
        );
        self::assertStringNotContainsString('/var/lib/tabularr/', self::writerOf($text), 'Root writes nothing below the data root.');
    }

    /** @return iterable<string, array{string, string}> the script and the step that restarts the service */
    public static function removers(): iterable
    {
        yield '.deb' => ['deploy/debian/postinst', 'service_action try-restart'];
        yield '.rpm' => ['deploy/rpm/tabularr.spec', 'systemctl try-restart tabularr.service'];
        yield 'Arch' => ['deploy/arch/tabularr.install', 'systemctl try-restart tabularr.service'];
    }

    /** The script that runs last takes the sign back however it ends, and so after the restart. */
    #[DataProvider('removers')]
    public function testEachPackageTakesTheSignBackHoweverItsLastScriptEnds(string $script, string $restart): void
    {
        $text = self::code($script);
        // Arch's trap takes it back itself, and the other two run a function that does so last.
        $takesItBack = 'rm -f ' . preg_quote(ProgramReplacement::SIGN, '/');
        self::assertSame(1, preg_match('/^\s*(?:trap \'' . $takesItBack . '\' EXIT|at_the_end\(\) \{.*?\n    ' . $takesItBack . '\n    exit "\$STATUS"\n\}\n.*?trap (?:at_the_end|"at_the_end \$1") EXIT)/ms', $text, $found, PREG_OFFSET_CAPTURE));
        $trap = $found[0][1];

        self::assertGreaterThan($trap, strpos($text, $restart), 'The trap is set before anything can fail.');
    }

    /** dpkg calls the old package's scripts when an update fails, and they take the sign back too. */
    public function testAFailedUnpackOfTheDebTakesTheSignBack(): void
    {
        self::assertStringContainsString('configure | abort-upgrade) trap "at_the_end $1" EXIT ;;', self::code('deploy/debian/postinst'));
        self::assertMatchesRegularExpression('/^abort-upgrade\)\n(?:\s+rm -f [^\n]+\n)*\s+rm -f ' . preg_quote(ProgramReplacement::SIGN, '/') . '$/m', self::code('deploy/debian/preinst'));
        self::assertStringContainsString('for script in preinst postinst prerm postrm; do', self::code('deploy/debian/build-deb.sh'));
    }

    /** A server is told of the sign it started under, before it starts, so it never holds its own queue. */
    public function testTheServerStartsKnowingTheSignItFound(): void
    {
        $text = self::code('deploy/run-app.sh');

        self::assertStringContainsString(ProgramReplacement::SEEN_ENV . '="$(cat ' . ProgramReplacement::SIGN . ' 2>/dev/null || true)"' . "\n" . 'export ' . ProgramReplacement::SEEN_ENV, $text);
    }

    /** Homebrew's server is told the link it was started through and the folder that link named. */
    public function testTheServerStartsKnowingTheLinkItWasStartedThrough(): void
    {
        $text = self::code('deploy/run-app.sh');

        self::assertStringContainsString('unset ' . ProgramReplacement::LINK_ENV . ' ' . ProgramReplacement::FOLDER_ENV . "\n"
            . 'if [ "$APP_ROOT" != "$PROGRAM_DIR" ]; then' . "\n"
            . '    export ' . ProgramReplacement::LINK_ENV . '="$APP_ROOT" ' . ProgramReplacement::FOLDER_ENV . '="$PROGRAM_DIR"', $text);
    }

    /** The lines from the test for a running service to the sign's rename. */
    private static function writerOf(string $text): string
    {
        return preg_match('/systemctl is-active[^\n]*\n[^\n]*tabularr-replacing\.new.*?mv -f [^\n]+/s', $text, $found) === 1 ? $found[0] : '';
    }

    private static function code(string $relative): string
    {
        return (string) preg_replace('/^\s*#.*\n/m', '', (string) file_get_contents(dirname(__DIR__, 3) . '/' . $relative));
    }
}
