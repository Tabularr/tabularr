<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\CommandLine;
use App\Core\Process\CommandRedactor;
use App\Core\Utils\ProcessUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CommandRedactorTest extends TestCase
{
    /**
     * A secret carrying the shell metacharacters a publisher key really contains.
     *
     * No `'`, deliberately: a quote-bearing value does not appear literally in the
     * composed line (the wrapper re-escapes it), so `assertStringNotContainsString($secret)`
     * would pass on it for the wrong reason. That case gets
     * {@see testAQuoteBearingSecretSurvivesNeitherHalfOfTheWrapper}, which looks for the
     * halves instead.
     */
    private const string SECRET = 'Fake=)not!a#Real*key$just%Odd^chars&(Test0000';

    /**
     * POSIX single-quoting, explicitly. Never `escapeshellarg()`.
     *
     * `escapeshellarg()` quotes for the HOST, so on a Windows development host it returns
     * `"…"` and silently deletes `!` and `%` from the value. Every test written with it
     * here asserts a shape a server never produces, which is one half of how the
     * leak below survived a green suite. {@see CommandLine::quoteFor()} with `false` is
     * what `escapeshellarg()` does on Linux, and it does it from anywhere.
     */
    private static function posix(string $value): string
    {
        return CommandLine::quoteFor($value, false);
    }

    /**
     * A POSIX env prefix with `$secret` in both publisher-key variables. No launcher puts one
     * on a command line now, and the redactor still masks one wherever a command carries it.
     */
    /** `$command` under `$prefix`, wrapped the way a detached POSIX spawn wraps a command. */
    private static function wrapped(string $prefix, string $command, string $logFile, string $bashPath): string
    {
        return ProcessUtils::shellWithFdCleanupUnder($prefix . 'exec ' . $command, $bashPath)
            . ' < /dev/null >> ' . self::posix($logFile) . ' 2>&1 & echo $!';
    }

    private static function envPrefix(string $secret): string
    {
        return 'TASK_SCRIPT_NAME=' . self::posix('task-worker') . ' '
            . 'TABULARR_DATA_DIR=' . self::posix('/home/media/scripts/data') . ' '
            . 'TABULARR_DB_PATH=' . self::posix('/mnt/db/tabularr.db') . ' '
            . 'MERCURE_HUB_URL=' . self::posix('http://127.0.0.1:7676/.well-known/mercure') . ' '
            . 'MERCURE_PUBLISHER_JWT_KEY=' . self::posix($secret) . ' ';
    }

    /**
     * @return array<string, array{string}> The bash path {@see ProcessUtils} composes under.
     */
    public static function shellProvider(): array
    {
        return [
            // What every deployment takes: Debian, the Docker image, Fedora, Rocky.
            'bash'        => ['/usr/bin/bash'],
            // The host that has no bash. A different prologue, and the only branch this
            // Windows box would compose if it ever ran the POSIX path.
            'sh fallback' => [''],
        ];
    }

    /**
     *  The regression this class was rewritten for, fed by the REAL composer.
     *
     * Since 2026-08-24 every POSIX spawn is wrapped in `bash -c '<prologue>… <prefix>
     * exec <command>'`, so the credential is no longer at the start of the string and
     * the leading-assignment scan walked straight past it. `redact()` returned its
     * argument unchanged and the publisher key went back into `app.log` in
     * plaintext on every worker spawn.
     *
     * The command is composed here rather than transcribed, because a transcription is
     * exactly what stayed green through the wrapper change: the old version of this test
     * pinned a hand-typed pre-wrapper line, and pinned it correctly, and proved nothing
     * about what the launcher actually logs.
     */
    #[DataProvider('shellProvider')]
    public function testTheComposedSpawnCommandCarriesNoCredential(string $bashPath): void
    {
        $full = self::wrapped(
            self::envPrefix(self::SECRET),
            self::posix('/usr/bin/php8.5') . ' ' . self::posix('/opt/scripts/bin/task-worker.php') . ' 24843',
            '/opt/scripts/data/runtime/worker-bootstrap.log',
            $bashPath,
        );

        // The composer really did hide the secret inside a wrapper. Otherwise this test
        // would be asserting redaction of a shape that no longer exists.
        self::assertStringContainsString($bashPath === '' ? 'sh -c ' : $bashPath . ' -c ', $full);
        self::assertStringContainsString(self::SECRET, $full);

        $redacted = CommandRedactor::redact($full);

        self::assertStringNotContainsString(self::SECRET, $redacted);
        self::assertStringContainsString('MERCURE_PUBLISHER_JWT_KEY=[redacted] ', $redacted);
    }

    /**
     * The diagnostic half of the same composed line, through the same wrapper: a
     * misrouted data root and a wrong database path are both investigated from it, and a
     * redactor that fixed the leak by dropping the whole prefix would take them with it.
     */
    #[DataProvider('shellProvider')]
    public function testTheNonSecretEnvironmentSurvivesTheWrapper(string $bashPath): void
    {
        $full = self::wrapped(
            self::envPrefix(self::SECRET),
            self::posix('/usr/bin/php8.5') . ' ' . self::posix('/opt/scripts/bin/task-worker.php') . ' 24843',
            '/opt/scripts/data/runtime/worker-bootstrap.log',
            $bashPath,
        );

        $redacted = CommandRedactor::redact($full);

        self::assertStringContainsString('TABULARR_DATA_DIR=/home/media/scripts/data ', $redacted);
        self::assertStringContainsString('TABULARR_DB_PATH=/mnt/db/tabularr.db ', $redacted);
        self::assertStringContainsString('MERCURE_HUB_URL=http://127.0.0.1:7676/.well-known/mercure ', $redacted);
    }

    /**
     * Everything the wrapper carries that is not an assignment comes back byte for byte:
     * the descriptor-cleanup prologue, the `exec`, the arguments, and the redirections.
     *
     * The prologue is the reason this matters beyond tidiness. It is the fix for the
     * 2026-08-24 outage, and it differs between the two shells; a logged line that
     * paraphrases it cannot answer "which prologue did this host actually run".
     */
    #[DataProvider('shellProvider')]
    public function testOnlyTheAssignmentValuesChange(string $bashPath): void
    {
        $command = self::posix('/usr/bin/php8.5') . ' -f '
            . self::posix('/media/Who Framed Roger Rabbit? (1988)/fix.php') . ' 24843';
        $full = self::wrapped(
            self::envPrefix(self::SECRET),
            $command,
            '/opt/scripts/data/runtime/worker-bootstrap.log',
            $bashPath,
        );

        $redacted = CommandRedactor::redact($full);

        // The only difference between the two strings is the two masked values. The
        // prefix's `'value'` was re-escaped by the wrapper's own quoting on the way in,
        // so what to look for is that second form.
        $wrapped = str_replace("'", "'\\''", self::posix(self::SECRET));
        self::assertStringContainsString($wrapped, $full);
        $expected = str_replace($wrapped, '[redacted]', $full);
        self::assertSame($expected, $redacted);
        // Said again from the other side, because the line above would also hold if both
        // strings were empty: the prologue and the redirections are still in there.
        self::assertStringContainsString('/proc/self/fd/', $redacted);
        self::assertStringContainsString(' < /dev/null >> /opt/scripts/data/runtime/worker-bootstrap.log 2>&1 & echo $!', $redacted);
        self::assertStringContainsString('Who Framed Roger Rabbit? (1988)', $redacted);
    }

    /**
     * A secret with a `'` in it, composed the same way.
     *
     * The wrapper turns one quote into `'\''` and then the outer quoting turns each of
     * those into `'\''` again, so the value arrives split across four quoted runs. The
     * secret never appears literally in the line, which is why this asserts on both
     * halves: a scan that lost phase anywhere in that run would leave one of them behind,
     * and half a JWT signing key is still a signing key's worth of information about the
     * other half.
     */
    #[DataProvider('shellProvider')]
    public function testAQuoteBearingSecretSurvivesNeitherHalfOfTheWrapper(string $bashPath): void
    {
        $head = 'ahead-of-the-quote';
        $tail = 'behind-the-quote';
        $full = self::wrapped(
            self::envPrefix($head . "'" . $tail),
            self::posix('/usr/bin/php8.5') . ' worker.php 7',
            '/opt/scripts/data/runtime/worker-bootstrap.log',
            $bashPath,
        );

        self::assertStringContainsString($head, $full);
        self::assertStringContainsString($tail, $full);

        $redacted = CommandRedactor::redact($full);

        self::assertStringNotContainsString($head, $redacted);
        self::assertStringNotContainsString($tail, $redacted);
        self::assertStringContainsString('MERCURE_PUBLISHER_JWT_KEY=[redacted] exec ', $redacted);
    }

    /**
     * The shape of the line that leaked from `scheduler.log`, with a made-up key:
     * TaskWorkerLauncher's POSIX branch logs the command it hands to shell_exec(),
     * and the env prefix on that command carries the Mercure publisher JWT key.
     *
     * Kept as-is now that the composed cases above exist: this is the bare prefix the
     * pre-wrapper releases produced, and the rule that handles it is still the rule the
     * wrapped case runs. One level in.
     */
    public function testTheMercurePublisherKeyIsRemovedFromTheLoggedSpawnCommand(): void
    {
        $secret = 'Fake=)not!a#Real*key$just%Odd^chars&(Test0000';
        $leaked = "TASK_SCRIPT_NAME='task-worker' "
            . "MERCURE_HUB_URL='http://127.0.0.1:7676/.well-known/mercure' "
            . "MERCURE_PUBLISHER_JWT_KEY='" . $secret . "' "
            . '"/usr/bin/php8.5" -f "/home/media/scripts/bin/task-worker.php" 24843'
            . " < /dev/null >> '/home/media/scripts/data/runtime/worker-bootstrap.log' 2>&1 & echo $!";

        $redacted = CommandRedactor::redact($leaked);

        self::assertStringNotContainsString($secret, $redacted);
        self::assertSame(
            "TASK_SCRIPT_NAME='task-worker' "
            . "MERCURE_HUB_URL='http://127.0.0.1:7676/.well-known/mercure' "
            . 'MERCURE_PUBLISHER_JWT_KEY=[redacted] '
            . '"/usr/bin/php8.5" -f "/home/media/scripts/bin/task-worker.php" 24843'
            . " < /dev/null >> '/home/media/scripts/data/runtime/worker-bootstrap.log' 2>&1 & echo $!",
            $redacted,
        );
    }

    /**
     * The diagnostic half of the same prefix has to survive: a misrouted data root and
     * a relative DB path are both investigated from exactly this line.
     */
    public function testNonSecretEnvironmentValuesAreLeftIntact(): void
    {
        $command = "TABULARR_DATA_DIR='/home/media/scripts/data' "
            . "TABULARR_DB_PATH='/mnt/db/tabularr.db' "
            . "MERCURE_JWT='eyJhbGciOiJIUzI1NiJ9.payload.signature' "
            . '/usr/bin/php8.5 worker.php 7';

        self::assertSame(
            "TABULARR_DATA_DIR='/home/media/scripts/data' "
            . "TABULARR_DB_PATH='/mnt/db/tabularr.db' "
            . 'MERCURE_JWT=[redacted] '
            . '/usr/bin/php8.5 worker.php 7',
            CommandRedactor::redact($command),
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function secretNameProvider(): array
    {
        return [
            'mercure publisher key' => ["MERCURE_PUBLISHER_JWT_KEY='s' p", 'MERCURE_PUBLISHER_JWT_KEY=[redacted] p'],
            'pre-generated jwt'     => ["MERCURE_JWT='s' p", 'MERCURE_JWT=[redacted] p'],
            'servarr api key'       => ["SONARR_API_KEY='s' p", 'SONARR_API_KEY=[redacted] p'],
            'apikey, no separator'  => ["PLEX_APIKEY='s' p", 'PLEX_APIKEY=[redacted] p'],
            'token'                 => ["API_TOKEN='s' p", 'API_TOKEN=[redacted] p'],
            'secret'                => ["CLIENT_SECRET='s' p", 'CLIENT_SECRET=[redacted] p'],
            'password'              => ["DB_PASSWORD='s' p", 'DB_PASSWORD=[redacted] p'],
            'lowercase name'        => ["mercure_jwt='s' p", 'mercure_jwt=[redacted] p'],
            'unquoted value'        => ['API_TOKEN=abc123 p', 'API_TOKEN=[redacted] p'],
            'empty value'           => ["API_TOKEN='' p", 'API_TOKEN=[redacted] p'],
        ];
    }

    #[DataProvider('secretNameProvider')]
    public function testCredentialBearingVariableNamesAreMasked(string $command, string $expected): void
    {
        self::assertSame($expected, CommandRedactor::redact($command));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function untouchedCommandProvider(): array
    {
        return [
            'no env prefix at all'  => ['/usr/bin/php8.5 worker.php 7'],
            'ffmpeg with paths'     => ['ffmpeg -i \'/media/Movies/A Movie (2019)/a.mkv\' -c copy \'/tmp/out.mkv\''],
            'no assignments'        => ['mkvpropedit --edit track:2 --set name=English file.mkv'],
        ];
    }

    #[DataProvider('untouchedCommandProvider')]
    public function testACommandWithoutACredentialIsUnchanged(string $command): void
    {
        self::assertSame($command, CommandRedactor::redact($command));
    }

    /**
     * `KEY=value` after the program name is an ARGUMENT, not an environment
     * assignment. Rewriting it would corrupt the command the reader is comparing
     * against what actually ran. And `--set name=English` is a real one this app issues.
     */
    public function testAnAssignmentShapedArgumentAfterTheProgramIsNotTouched(): void
    {
        $command = "TABULARR_DATA_DIR='/data' /usr/bin/php8.5 worker.php --option TOKEN=notanenvvar";

        self::assertSame($command, CommandRedactor::redact($command));
    }

    /**
     * escapeshellarg() renders an embedded single quote as `'\''`, which closes and
     * reopens the quoting. Stopping at the first closing quote would leave the tail of
     * the secret. The half after the quote. Sitting in the log line.
     */
    public function testAValueContainingAnEscapedQuoteIsMaskedWholesale(): void
    {
        $secret = "abc'def";
        $command = 'MERCURE_JWT=' . self::posix($secret) . ' /usr/bin/php8.5 worker.php';

        self::assertStringContainsString("'\\''", $command, 'The fixture must carry the escape being tested.');

        $redacted = CommandRedactor::redact($command);

        self::assertStringNotContainsString('def', $redacted);
        self::assertSame('MERCURE_JWT=[redacted] /usr/bin/php8.5 worker.php', $redacted);
    }

    /**
     *  The same escape one wrapping level out, where getting it wrong LEAKS rather than
     * merely truncating.
     *
     * A value that is already single-quoted comes back from the wrapper as
     * `'\''value'\''`. Lexing that a character at a time puts the scan out of phase. The
     * leading `'` opens a run the `'` two characters later closes. So the trailing `'`
     * opens a run that runs on to the next quote in the LINE. Here that means the
     * non-secret `TABULARR_DATA_DIR` swallows the whole `MERCURE_JWT` assignment into its own
     * value, where the only thing that runs is `UrlRedactor`, which finds no query string
     * and hands the credential straight back. Measured: without the four-character escape
     * unit in `valueEnd()`, this line comes out of `redact()` untouched.
     *
     * The redactor unwraps before it scans, so this shape should not reach `valueEnd()` in
     * production. But "should not reach" is what the leak above was made of, and the
     * failure mode of being wrong here is a credential inside a value marked safe.
     */
    public function testADoubleWrappedValueDoesNotSwallowTheAssignmentAfterIt(): void
    {
        $secret = 'sup3r-s3cret-jwt';
        $wrap = static fn(string $v): string => "'\\''" . $v . "'\\''";
        $command = 'TABULARR_DATA_DIR=' . $wrap('/srv/data') . ' '
            . 'MERCURE_JWT=' . $wrap($secret) . ' exec /usr/bin/php w.php';

        $redacted = CommandRedactor::redact($command);

        self::assertStringNotContainsString($secret, $redacted);
        self::assertSame(
            "TABULARR_DATA_DIR='\\''/srv/data'\\'' MERCURE_JWT=[redacted] exec /usr/bin/php w.php",
            $redacted,
        );
    }

    /**
     * A `-c '…'` that is not a shell wrapper must not be rewritten. `ffmpeg -c 'copy'` is
     * the real one: unwrap-and-requote would return `copy` bare, which changes a line
     * whose whole value is matching what ran. Nothing is spliced back unless the
     * redaction inside actually changed something.
     */
    public function testAnOrdinaryCommandWithADashCArgumentIsUnchanged(): void
    {
        $command = "ffmpeg -i '/media/A Movie (2019)/a.mkv' -c 'copy' '/media/A Movie (2019)/b.mkv'";

        self::assertSame($command, CommandRedactor::redact($command));
    }

    /**
     * An env value can be an address, and an address in this app carries credentials.
     * so the non-secret half of the prefix still goes through UrlRedactor.
     */
    public function testAUrlInsideANonSecretEnvValueIsRedacted(): void
    {
        $command = "MERCURE_HUB_URL='http://h/.well-known/mercure?apikey=0123456789abcdef0123456789abcdef' php w.php";

        $redacted = CommandRedactor::redact($command);

        self::assertStringNotContainsString('0123456789abcdef0123456789abcdef', $redacted);
        self::assertSame(
            "MERCURE_HUB_URL='http://h/.well-known/mercure?apikey=[redacted]' php w.php",
            $redacted,
        );
    }

    /**
     *  The arguments are FILE PATHS, and `?` is legal in a filename on Linux. Running
     * a URL redactor across the whole line would read `Movie? (2019)` as a query string
     * and rewrite the path. Destroying the one property that makes logging the command
     * worth doing, namely that it matches what actually ran. Redaction stops at the
     * program name.
     */
    public function testAPathContainingAQuestionMarkIsNotMistakenForAQueryString(): void
    {
        $command = "TABULARR_DATA_DIR='/data' ffmpeg -i '/media/Who Framed Roger Rabbit? (1988)/a.mkv' "
            . "-metadata key=value '/media/Who Framed Roger Rabbit? (1988)/b.mkv'";

        self::assertSame($command, CommandRedactor::redact($command));
    }
}
