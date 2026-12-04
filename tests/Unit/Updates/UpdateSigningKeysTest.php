<?php

declare(strict_types=1);

namespace Tests\Unit\Updates;

use App\Updates\UpdateSignature;
use App\Updates\UpdateSigningKey;
use App\Updates\UpdateSigningKeys;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Updates\ThrowawaySigningKey;

/**
 * The public keys a build trusts, and the OpenSSH signatures made with them.
 */
final class UpdateSigningKeysTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string ROOT = __DIR__ . '/../../..';

    /** What `ssh-keygen -Y sign` of OpenSSH 10.0 wrote for this message with a throwaway key. */
    private const string MESSAGE = "{\"schema\":1,\"issued\":\"2026-11-23T00:00:00Z\"}\n";
    private const string KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAILOds0pa9HRznE0gRwtARDacuTNLHmM8JmMohD/PB8tr throwaway lab key';
    private const string FINGERPRINT = 'SHA256:jQfjVtW806j6sk37kJ1M5LwsqTS3MJO0NalMqa5GQlc';
    private const string SIGNATURE = <<<'SIG'
        -----BEGIN SSH SIGNATURE-----
        U1NIU0lHAAAAAQAAADMAAAALc3NoLWVkMjU1MTkAAAAgs52zSlr0dHOcTSBHC0BENpy5M0
        seYzwmYyiEP88Hy2sAAAAUdGFidWxhcnItdXBkYXRlLWZlZWQAAAAAAAAABnNoYTUxMgAA
        AFMAAAALc3NoLWVkMjU1MTkAAABAfIV2LV7uoXTmHklRuhX5i2q/GOYWoKdFIk6s4kxpWI
        qUtSA/J6wMLDxPRvAPzF4Q+xj6pR6D7Lk/BxOFOgvcAQ==
        -----END SSH SIGNATURE-----
        SIG;

    /** The app reads what ssh-keygen writes. */
    public function testAnOpenSshSignatureVerifies(): void
    {
        $key = UpdateSigningKey::parse(self::KEY);
        $signature = UpdateSignature::fromArmor(self::SIGNATURE . "\n");
        self::assertInstanceOf(UpdateSigningKey::class, $key);
        self::assertInstanceOf(UpdateSignature::class, $signature);

        self::assertSame([self::FINGERPRINT, 'throwaway lab key'], [$key->fingerprint(), $key->comment]);
        self::assertTrue($signature->verifies(self::MESSAGE, UpdateSignature::FEED, $key));
        self::assertFalse($signature->verifies(self::MESSAGE . ' ', UpdateSignature::FEED, $key));
        self::assertFalse($signature->verifies(self::MESSAGE, UpdateSignature::RELEASE, $key));
        self::assertFalse($signature->verifies(self::MESSAGE, UpdateSignature::FEED, new ThrowawaySigningKey()->public));
        self::assertNull(UpdateSignature::fromArmor(str_replace('SSH', 'PGP', self::SIGNATURE)));
    }

    public function testBothHashesOpenSshSignsWithVerify(): void
    {
        $key = new ThrowawaySigningKey();
        foreach (['sha256', 'sha512'] as $hash) {
            self::assertTrue(UpdateSignature::parse($key->sign('text', UpdateSignature::FEED, $hash))?->verifies('text', UpdateSignature::FEED, $key->public), $hash);
        }
        self::assertNull(UpdateSignature::parse($key->sign('text', UpdateSignature::FEED, 'md5')));
    }

    /** @return iterable<string, array{string}> */
    public static function malformed(): iterable
    {
        $bytes = (string) base64_decode(new ThrowawaySigningKey()->sign('text'), true);
        yield 'nothing' => [''];
        yield 'no base64' => ['***'];
        yield 'another magic' => [base64_encode('XXXSIG' . substr($bytes, 6))];
        yield 'another version' => [base64_encode('SSHSIG' . pack('N', 2) . substr($bytes, 10))];
        yield 'cut short' => [base64_encode(substr($bytes, 0, -1))];
        yield 'more after it' => [base64_encode($bytes . pack('N', 0))];
        yield 'a length past the end' => [base64_encode(substr($bytes, 0, 10) . pack('N', 0xFFFFFFFF) . substr($bytes, 14))];
        yield 'very long' => [base64_encode($bytes . str_repeat("\0", 4096))];
        yield 'another kind of key' => [base64_encode(str_replace(pack('N', 83) . pack('N', 11) . 'ssh-ed25519', pack('N', 83) . pack('N', 11) . 'ssh-ed25518', $bytes))];
    }

    #[DataProvider('malformed')]
    public function testAMalformedSignatureIsNone(string $text): void
    {
        self::assertNull(UpdateSignature::parse($text));
    }

    /** @return iterable<string, array{string}> */
    public static function noKeys(): iterable
    {
        yield 'nothing' => [''];
        yield 'another type' => ['ssh-rsa ' . explode(' ', self::KEY)[1]];
        yield 'a truncated key' => ['ssh-ed25519 ' . base64_encode('short')];
        yield 'a longer key' => ['ssh-ed25519 ' . base64_encode(base64_decode(explode(' ', self::KEY)[1], true) . 'x')];
        yield 'another type inside' => ['ssh-ed25519 ' . base64_encode(str_replace('25519', '25518', (string) base64_decode(explode(' ', self::KEY)[1], true)))];
    }

    #[DataProvider('noKeys')]
    public function testAMalformedKeyIsNone(string $line): void
    {
        self::assertNull(UpdateSigningKey::parse($line));
    }

    public function testAFileListsItsKeysInOrder(): void
    {
        $file = $this->createTemporaryDirectory('keys') . '/keys.txt';
        [$first, $second] = [new ThrowawaySigningKey(), new ThrowawaySigningKey()];
        file_put_contents($file, "# Two keys\r\n\r\n" . $first->line() . "\r\n" . $second->line() . "\n# " . $first->line() . "\n");

        self::assertSame(
            [$first->public->fingerprint(), $second->public->fingerprint()],
            array_map(static fn(UpdateSigningKey $key): string => $key->fingerprint(), UpdateSigningKeys::fromFile($file)->keys),
        );
        self::assertSame([], UpdateSigningKeys::fromFile($file . '.missing')->keys);
    }

    /** The repository never carries an empty list, a throwaway key, or one key twice. */
    public function testThisBuildCarriesTheActiveKeyAndTheSpare(): void
    {
        $keys = UpdateSigningKeys::fromFile()->keys;

        self::assertCount(2, $keys, 'docs/PACKAGING.md "The release signing key" says how the maintainer makes them.');
        self::assertNotSame($keys[0]->fingerprint(), $keys[1]->fingerprint());
        foreach ($keys as $key) {
            self::assertSame('releases@tabularr.com', $key->comment);
        }
    }

    /** A person checks a download with the same keys the app trusts. */
    public function testTheWebsiteListsTheKeysThisBuildTrusts(): void
    {
        $listed = (string) file_get_contents(self::ROOT . '/site/public/release-keys.txt');
        $keys = UpdateSigningKeys::fromFile()->keys;
        self::assertNotSame([], $keys);

        foreach ($keys as $key) {
            self::assertStringContainsString('releases@tabularr.com namespaces="tabularr-release" ssh-ed25519 ' . base64_encode($key->blob) . "\n", $listed);
        }
    }

    /** @return iterable<string, array{int, int, string}> */
    public static function keyCounts(): iterable
    {
        yield 'none' => [0, 1, 'holds 0 keys'];
        yield 'no spare' => [1, 1, 'holds 1 keys'];
        yield 'both' => [2, 0, 'check-update-keys: OK'];
        yield 'one too many' => [3, 1, 'holds 3 keys'];
    }

    /** No package is built without both keys. */
    #[DataProvider('keyCounts')]
    public function testTheBuildGateNeedsBothKeys(int $count, int $exit, string $said): void
    {
        $lines = [];
        for ($i = 0; $i < $count; $i++) {
            $lines[] = new ThrowawaySigningKey()->line();
        }
        $process = $this->gate($lines);

        self::assertSame($exit, $process->getExitCode(), $process->getErrorOutput());
        self::assertStringContainsString($said, $process->getOutput() . $process->getErrorOutput());
    }

    public function testTheBuildGateRefusesOneKeyTwiceAndALineThatIsNoKey(): void
    {
        $key = new ThrowawaySigningKey()->line();

        self::assertSame(1, $this->gate([$key, $key])->getExitCode());
        self::assertSame(1, $this->gate([$key, new ThrowawaySigningKey()->line(), 'ssh-rsa AAAA'])->getExitCode());
    }

    /** A runtime that cannot tell a good signature from an altered one builds nothing. */
    public function testTheBuildGateRefusesARuntimeThatCannotCheck(): void
    {
        $keys = [new ThrowawaySigningKey()->line(), new ThrowawaySigningKey()->line()];

        $refusing = $this->gate($keys, 'return openssl_verify(', 'return 0 === 1 && openssl_verify(');
        self::assertSame(1, $refusing->getExitCode());
        self::assertStringContainsString('does not verify an Ed25519 signature', $refusing->getErrorOutput());
        $accepting = $this->gate($keys, 'return openssl_verify(', 'return 1 === 1 || openssl_verify(');
        self::assertSame(1, $accepting->getExitCode());
        self::assertStringContainsString('accepts an altered message', $accepting->getErrorOutput());
    }

    /** Each shape runs the gate on the runtime it bundles, and ships none of the signing scripts. */
    public function testEveryShapeRunsTheGate(): void
    {
        $read = static fn(string $file): string => (string) file_get_contents(self::ROOT . '/' . $file);
        $stager = $read('deploy/linux/stage-payload.sh');
        self::assertMatchesRegularExpression('~"\$FRANKENPHP" php-cli "\$APP_ROOT/deploy/check-update-keys\.php" >&2 \\\\\n\s+\|\| die ~', $stager);
        $installer = $read('deploy/windows/installer/build-installer.ps1');
        self::assertStringContainsString("Invoke-BundledPhpCli \$stagedExe \$trimCheckIni \$trimCheckRoot @((Join-Path \$appRoot 'deploy\\check-update-keys.php'), \"--app=\$stageDir\")", $installer);
        self::assertStringContainsString('if ($keyCheck.Status -ne 0) { throw', $installer);
        $image = $read('deploy/docker/Dockerfile');
        $gate = strpos($image, "\nRUN frankenphp php-cli deploy/check-update-keys.php\n");
        self::assertIsInt($gate);
        self::assertLessThan(strpos($image, './deploy/check-update-keys.php ./deploy/stamp-provider-keys.php'), $gate, 'The image removes the gate before it runs.');
        self::assertMatchesRegularExpression('~"\$SERVER/runtime/frankenphp/frankenphp" php-cli "\$MACOS_DIR/\.\./check-update-keys\.php" "--app=\$SERVER" >&2 \|\|\n\s+die ~', $read('deploy/macos/build-app.sh'));
        self::assertStringContainsString('$problems += Test-UpdateKeysPrerequisites', $read('deploy/build.ps1'));

        foreach (['check-update-keys.php', 'release-signing'] as $removed) {
            self::assertStringContainsString('"$APP_STAGE/deploy/' . $removed . '"', $stager);
            self::assertStringContainsString("'{$removed}',", $installer);
            self::assertStringContainsString('./deploy/' . $removed, $image);
        }
    }

    /** @param list<string> $lines */
    private function gate(array $lines, string $replace = '', string $with = ''): Process
    {
        $app = $this->createTemporaryDirectory('update-keys');
        mkdir($app . '/src/Updates', recursive: true);
        foreach (['UpdateSigningKey', 'UpdateSigningKeys', 'UpdateSignature'] as $class) {
            $source = (string) file_get_contents(self::ROOT . '/src/Updates/' . $class . '.php');
            file_put_contents($app . '/src/Updates/' . $class . '.php', $replace === '' ? $source : str_replace($replace, $with, $source));
        }
        file_put_contents($app . '/src/Updates/release-signing-keys.txt', implode("\n", $lines) . "\n");
        $process = new Process([PHP_BINARY, self::ROOT . '/deploy/check-update-keys.php', '--app=' . $app]);
        $process->run();

        return $process;
    }
}
