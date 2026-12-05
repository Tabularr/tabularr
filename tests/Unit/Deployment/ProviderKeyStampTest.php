<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The metadata provider project keys reach a shipped build and never the repository.
 *
 * `ProviderProjectKeys` holds empty constants in the repository, and every packaging shape
 * stamps its staged copy through `deploy/stamp-provider-keys.php` from the file
 * `TABULARR_PROVIDER_KEYS` names. A committed key is in every clone for good, so this test
 * fails on a stamped constant, on a TMDB read token anywhere in a tracked file, and, where the
 * key file is present, on either key's value anywhere in a tracked file. No message names a
 * key, only the file that holds one.
 */
final class ProviderKeyStampTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string KEYS_FILE = 'src/Connections/Registry/ProviderProjectKeys.php';

    private const string STAMPER = 'deploy/stamp-provider-keys.php';

    /** A JSON Web Token: header, payload and signature, each base64url. */
    private const string JWT_PATTERN = '/eyJ[A-Za-z0-9_-]{8,}\.(eyJ[A-Za-z0-9_-]{8,})\.[A-Za-z0-9_-]{8,}/';

    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private static function read(string $relative): string
    {
        $path = self::root() . '/' . $relative;
        self::assertFileExists($path, $relative . ' has moved, so this gate checks nothing.');

        return (string) file_get_contents($path);
    }

    /**
     * Both constants are empty, and spelled the way the stamper looks for them. One count
     * proves both, because the stamp anchors on the empty spelling.
     */
    public function testTheCommittedKeysAreEmpty(): void
    {
        $source = self::read(self::KEYS_FILE);

        foreach (['THEMOVIEDB', 'THETVDB'] as $constant) {
            self::assertSame(
                1,
                substr_count($source, "const string {$constant} = '';"),
                self::KEYS_FILE . " must hold exactly one `const string {$constant} = '';`. Either a key "
                . 'was committed, which puts it in every clone, or the constant was reshaped and no build '
                . 'can stamp it.',
            );
        }
    }

    /**
     * No tracked file holds a TMDB read access token. A token's payload names its `api_read`
     * scope, which tells it apart from the Mercure tokens the tests sign.
     */
    public function testNoTrackedFileHoldsATmdbReadToken(): void
    {
        $offenders = [];
        foreach (self::trackedTexts() as $relative => $contents) {
            if (self::holdsTmdbReadToken($contents)) {
                $offenders[] = $relative;
            }
        }

        self::assertSame([], $offenders, 'These tracked files hold a TMDB read access token. Remove it, and revoke it at TMDB.');
    }

    /** The scan above finds a token of TMDB's shape and passes the tokens the Mercure tests sign. */
    public function testTheTokenScanTellsATmdbTokenFromAnother(): void
    {
        $encode = static fn(array $part): string => rtrim(strtr(base64_encode((string) json_encode($part)), '+/', '-_'), '=');
        $tmdb = $encode(['alg' => 'HS256']) . '.' . $encode(['aud' => 'x', 'scopes' => ['api_read'], 'version' => 1]) . '.c2lnbmF0dXJlLXRlc3Q';
        $mercure = $encode(['alg' => 'HS256']) . '.' . $encode(['mercure' => ['publish' => ['*']]]) . '.c2lnbmF0dXJlLXRlc3Q';

        self::assertTrue(self::holdsTmdbReadToken('Authorization: Bearer ' . $tmdb));
        self::assertFalse(self::holdsTmdbReadToken('Authorization: Bearer ' . $mercure));
    }

    /** Whether the text holds a JSON Web Token whose payload names TMDB's `api_read` scope. */
    private static function holdsTmdbReadToken(string $contents): bool
    {
        if (!str_contains($contents, 'eyJ') || preg_match_all(self::JWT_PATTERN, $contents, $matches) === 0) {
            return false;
        }
        foreach ($matches[1] as $payload) {
            $claims = json_decode((string) base64_decode(strtr($payload, '-_', '+/'), true), true);
            if (is_array($claims) && in_array('api_read', (array) ($claims['scopes'] ?? []), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * No tracked file holds either project key, nor the v3 key a TMDB token names as its
     * audience. It reads the key file outside the repository, so it runs where one exists.
     */
    public function testNoTrackedFileHoldsAProviderKey(): void
    {
        $keys = self::providerKeyValues();
        if ($keys === []) {
            self::markTestSkipped('TABULARR_PROVIDER_KEYS names no readable key file here, so only the shape checks run.');
        }

        $offenders = [];
        foreach (self::trackedTexts() as $relative => $contents) {
            foreach ($keys as $name => $value) {
                if (str_contains($contents, $value)) {
                    $offenders[] = $relative . ' (' . $name . ')';
                }
            }
        }

        self::assertSame([], $offenders, 'These tracked files hold a provider key. Remove it, and revoke it at the provider.');
    }

    /** Each shape stamps its staged copy and never the repository's. */
    public function testEveryShapeStampsItsStagedCopy(): void
    {
        self::assertStringContainsString(
            "if [ \"\$WITHOUT_PROVIDER_KEYS\" -eq 0 ]; then\n"
            . '    "$FRANKENPHP" php-cli "$APP_ROOT/deploy/stamp-provider-keys.php" "--keys=$TABULARR_PROVIDER_KEYS" \\' . "\n"
            . '        "--target=$APP_STAGE/src/Connections/Registry/ProviderProjectKeys.php"',
            self::read('deploy/linux/stage-payload.sh'),
            'The Linux stager, which the .deb, the .rpm, the Arch package and the macOS tarball share, no longer stamps its stage.',
        );
        self::assertStringContainsString(
            "\"--target=\$(Join-Path \$stageDir 'src\\Connections\\Registry\\ProviderProjectKeys.php')\"",
            self::read('deploy/windows/installer/build-installer.ps1'),
            'The Windows installer build no longer stamps its stage.',
        );
        self::assertStringContainsString(
            "RUN --mount=type=secret,id=provider_keys \\\n"
            . "    if [ -z \"\$WITHOUT_PROVIDER_KEYS\" ]; then \\\n"
            . "        frankenphp php-cli deploy/stamp-provider-keys.php --keys=/run/secrets/provider_keys \\\n"
            . '            --target=src/Connections/Registry/ProviderProjectKeys.php',
            self::read('deploy/docker/Dockerfile'),
            'The image no longer stamps its copy from a build secret.',
        );
    }

    /**
     * Each shape checks the key file before it stages anything, and deploy/build.ps1 hands the
     * file to each one: a variable to the shapes built inside the distro, a parameter to the
     * installer and a secret to the image, never a build argument the image's history would keep.
     */
    public function testEveryShapeChecksTheKeyFileBeforeItStagesAnything(): void
    {
        $stager = self::read('deploy/linux/stage-payload.sh');
        self::assertSame(1, substr_count($stager, '--check "--keys=${TABULARR_PROVIDER_KEYS:-}" >&2'));
        self::assertLessThan(strpos($stager, 'mkdir -p "$APP_STAGE"'), strpos($stager, '--check "--keys='));

        $installer = self::read('deploy/windows/installer/build-installer.ps1');
        self::assertStringContainsString('[string] $ProviderKeys = $env:TABULARR_PROVIDER_KEYS', $installer);
        self::assertSame(1, substr_count($installer, "'--check',\n        \"--keys=\$ProviderKeys\""));
        self::assertLessThan(strpos($installer, "if (Test-Path \$stageDir) {"), strpos($installer, "'--check',"));
        self::assertStringContainsString('if ($keysCheck.Status -ne 0) { throw', $installer);

        // Both stages that build a part of the image start from the stage that waits for the check.
        $image = self::read('deploy/docker/Dockerfile');
        self::assertStringContainsString('--check --keys=/run/secrets/provider_keys', $image);
        self::assertStringContainsString("FROM runtime-\${TARGETARCH} AS base\nRUN --mount=from=provider-keys,source=/checked,", $image);
        self::assertStringContainsString("FROM base AS vendor\n", $image);
        self::assertStringContainsString("FROM vendor AS help\n", $image);

        $build = self::read('deploy/build.ps1');
        self::assertStringContainsString('$problems += Test-ProviderKeysPrerequisites', $build);
        self::assertStringContainsString("export TABULARR_PROVIDER_KEYS='\$(Get-ProviderKeysLinuxPath)' && ", $build);
        self::assertSame(2, substr_count($build, '"$($keys.Export)cd \'$repoLinux\' && '), 'The Linux packages and the macOS tarball no longer receive the key file.');
        self::assertStringContainsString("\$arguments['ProviderKeys'] = Get-ProviderKeysFile", $build);
        self::assertStringContainsString("--secret id=provider_keys,src=", $build);
        self::assertStringNotContainsString('--build-arg PROVIDER', $build);
    }

    /** Every builder names the option alike, hands it on, and then neither checks nor stamps. */
    public function testEveryBuilderTakesTheOptionForAPackageWithoutTheKeys(): void
    {
        foreach (['deploy/debian/build-deb.sh', 'deploy/rpm/build-rpm.sh', 'deploy/arch/build-arch.sh'] as $builder) {
            $script = self::read($builder);
            self::assertStringContainsString("    --without-provider-keys)\n        WITHOUT_PROVIDER_KEYS=1\n", $script, $builder);
            self::assertStringContainsString('[ "$WITHOUT_PROVIDER_KEYS" -eq 1 ] && STAGE_ARGS+=(--without-provider-keys)', $script, $builder);
        }
        self::assertStringContainsString("    --skip-composer | --without-provider-keys)\n        PASS+=(\"\$1\")\n", self::read('deploy/macos/stage-payload.sh'));

        $stager = self::read('deploy/linux/stage-payload.sh');
        self::assertStringContainsString("    --without-provider-keys)\n        WITHOUT_PROVIDER_KEYS=1\n", $stager);
        self::assertSame(1, preg_match('/if \[ "\$WITHOUT_PROVIDER_KEYS" -eq 1 \]; then\n[^\n]+\nelse\n[^\n]+--check /', $stager));

        $installer = self::read('deploy/windows/installer/build-installer.ps1');
        self::assertStringContainsString('[switch] $WithoutProviderKeys', $installer);
        self::assertStringContainsString("'--without-option=-WithoutProviderKeys'", $installer);
        self::assertSame(1, preg_match('/if \(\$WithoutProviderKeys\) \{\n[^\n]+\n\} else \{\n    \$keysCheck = /', $installer));
        self::assertSame(1, preg_match('/if \(-not \$WithoutProviderKeys\) \{\n    \$stampRun = /', $installer));

        $image = self::read('deploy/docker/Dockerfile');
        self::assertSame(2, substr_count($image, "ARG WITHOUT_PROVIDER_KEYS=\n"));
        self::assertSame(2, substr_count($image, "ARG SECRET_READ=\n"), 'A cached step would keep an earlier build\'s keys.');
        self::assertSame(2, substr_count($image, 'if [ -z "$WITHOUT_PROVIDER_KEYS" ]; then'));
        self::assertStringContainsString('"--without-option=--build-arg WITHOUT_PROVIDER_KEYS=1"', $image);

        $build = self::read('deploy/build.ps1');
        self::assertStringContainsString('[switch] $WithoutProviderKeys', $build);
        self::assertStringContainsString("Option = ' --without-provider-keys'", $build);
        self::assertSame(2, substr_count($build, '$($keys.Option)'));
        self::assertStringContainsString("\$arguments['WithoutProviderKeys'] = \$true", $build);
        self::assertStringContainsString("' --build-arg WITHOUT_PROVIDER_KEYS=1'", $build);
        self::assertStringContainsString("--build-arg SECRET_READ='\$([guid]::NewGuid())'", $build);
    }

    /**
     * A package says whether it has the keys, in its build record and, for an image, in a label.
     * tools/prepare-release.php refuses one without them, and -Target release, which builds a
     * release's files, never makes one.
     */
    public function testAPackageSaysWhetherItHasTheKeys(): void
    {
        $build = self::read('deploy/build.ps1');
        self::assertStringContainsString('provider_keys = -not $WithoutProviderKeys', $build);
        self::assertSame(1, preg_match("/if \\(\\\$WithoutProviderKeys\\) \\{\\n        if \\(\\\$Target -eq 'release'\\) \\{\\n            return @\\('-Target release builds/", $build));
        self::assertStringContainsString('com.tabularr.without-provider-keys="${WITHOUT_PROVIDER_KEYS}"', self::read('deploy/docker/Dockerfile'));
    }

    /** deploy/build.ps1 asks for the same shape of key the stamper does. */
    public function testBuildPs1HoldsTheStampersRule(): void
    {
        self::assertSame(1, preg_match("/const KEY_PATTERN = '\\/(.+)\\/D';/", self::read(self::STAMPER), $pattern));
        self::assertStringContainsString("-notmatch '" . ($pattern[1] ?? '') . "'", self::read('deploy/build.ps1'));
        self::assertStringContainsString("@('themoviedb', 'thetvdb')", self::read('deploy/build.ps1'));
    }

    /** No shape ships the stamper, because the keys are stamped by the time it would. */
    public function testNoShapeShipsTheStamper(): void
    {
        self::assertStringContainsString('"$APP_STAGE/deploy/stamp-provider-keys.php"', self::read('deploy/linux/stage-payload.sh'));
        self::assertStringContainsString("'stamp-provider-keys.php'", self::read('deploy/windows/installer/build-installer.ps1'));
        self::assertStringContainsString('./deploy/stamp-provider-keys.php', self::read('deploy/docker/Dockerfile'));
    }

    public function testTheStamperFillsBothKeys(): void
    {
        [$target, $keys] = $this->stage(['themoviedb' => 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiJ0ZXN0In0.c2lnbmF0dXJlLXRlc3Q', 'thetvdb' => '00000000-1111-2222-3333-444444444444']);

        $run = self::stamp($keys, $target);

        self::assertSame(0, $run['status'], $run['text']);
        $stamped = (string) file_get_contents($target);
        self::assertStringContainsString("const string THEMOVIEDB = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiJ0ZXN0In0.c2lnbmF0dXJlLXRlc3Q';", $stamped);
        self::assertStringContainsString("const string THETVDB = '00000000-1111-2222-3333-444444444444';", $stamped);
        self::assertStringNotContainsString('00000000-1111', $run['text'], 'The stamper printed a key.');
        self::assertStringNotContainsString('eyJhbGci', $run['text'], 'The stamper printed a key.');
    }

    /** @return iterable<string, array{array<array-key, mixed>|null, string}> */
    public static function refusedKeyFiles(): iterable
    {
        yield 'no key file' => [null, 'no readable provider key file'];
        yield 'no TheTVDB key' => [['themoviedb' => 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiJ0ZXN0In0.c2lnbmF0dXJlLXRlc3Q'], 'holds no "thetvdb" key'];
        yield 'an empty TMDB key' => [['themoviedb' => ' ', 'thetvdb' => '00000000-1111-2222-3333-444444444444'], 'holds no "themoviedb" key'];
        yield 'a list' => [['x', 'y'], 'holds no "themoviedb" key'];
        yield 'a short key' => [['themoviedb' => 'short', 'thetvdb' => '00000000-1111-2222-3333-444444444444'], 'is too short'];
        yield 'a quote in a key' => [['themoviedb' => "eyJhbGciOiJIUzI1NiJ9'.x", 'thetvdb' => '00000000-1111-2222-3333-444444444444'], 'holds a character no TMDB key has'];
    }

    /** @param array<array-key, mixed>|null $keys */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusedKeyFiles')]
    public function testTheStamperRefusesAMissingOrMalformedKeyAndLeavesTheTargetAlone(?array $keys, string $said): void
    {
        [$target, $keysFile] = $this->stage($keys);
        $before = (string) file_get_contents($target);

        $run = self::stamp($keysFile, $target);

        self::assertSame(1, $run['status']);
        self::assertStringContainsString($said, $run['text']);
        self::assertSame($before, (string) file_get_contents($target));
    }

    /**
     * The check refuses what the stamp would, and says what to do instead.
     *
     * @param array<array-key, mixed>|null $keys
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusedKeyFiles')]
    public function testTheCheckSaysHowToBuildWithoutTheKeys(?array $keys, string $said): void
    {
        [, $keysFile] = $this->stage($keys);

        $run = self::runStamper(['--check', '--keys=' . $keysFile]);
        $image = self::runStamper(['--check', '--keys=' . $keysFile, '--keys-option=Pass it.', '--without-option=--other']);

        self::assertSame([1, 1], [$run['status'], $image['status']]);
        self::assertStringContainsString($said, $run['text']);
        self::assertStringContainsString('Set TABULARR_PROVIDER_KEYS to its path.', $run['text']);
        self::assertStringContainsString('To build a package without the keys, pass --without-provider-keys. Its TMDB and TheTVDB connections need the user\'s own keys', $run['text']);
        self::assertStringContainsString('Pass it.', $image['text']);
        self::assertStringContainsString('pass --other. ', $image['text']);
        foreach ($keys ?? [] as $key) {
            self::assertTrue(!is_string($key) || strlen($key) < 16 || !str_contains($run['text'], $key), 'The check printed a key.');
        }
    }

    public function testTheCheckNamesAnUnsetVariable(): void
    {
        self::assertStringContainsString('no provider key file is named.', self::runStamper(['--check', '--keys='])['text']);
    }

    public function testTheCheckRefusesAFileThatIsNoJsonObject(): void
    {
        [, $keys] = $this->stage(null);
        file_put_contents($keys, 'not json, made-up-key-000000000');

        $run = self::runStamper(['--check', '--keys=' . $keys]);

        self::assertSame(1, $run['status']);
        self::assertStringContainsString('is not a JSON object.', $run['text']);
        self::assertStringNotContainsString('made-up-key', $run['text'], 'The check printed the file.');
    }

    /** Windows tools write a byte order mark at the start of a file. */
    public function testTheCheckReadsAFileWithAByteOrderMark(): void
    {
        [, $keys] = $this->stage(['themoviedb' => 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiJ0ZXN0In0.c2lnbmF0dXJlLXRlc3Q', 'thetvdb' => '00000000-1111-2222-3333-444444444444']);
        file_put_contents($keys, "\xEF\xBB\xBF" . file_get_contents($keys));

        self::assertSame(0, self::runStamper(['--check', '--keys=' . $keys])['status']);
    }

    /** Composer runs inside the stage, where README's relative paths would name nothing. */
    public function testTheStagerTakesRelativePaths(): void
    {
        $stager = self::read('deploy/linux/stage-payload.sh');
        $inStage = strpos($stager, '(cd "$APP_STAGE" && run_composer');
        foreach (['FRANKENPHP', 'COMPOSER_PHAR'] as $variable) {
            $absolute = strpos($stager, $variable . '="$(realpath "$' . $variable . '")"');
            self::assertNotFalse($absolute, $variable);
            self::assertLessThan($inStage, $absolute, $variable);
        }
    }

    /** README's commands fetch the composer the runtime's recipe pins, and ask for no key. */
    public function testReadmeBuildsWithoutTheKeysOnThePinnedComposer(): void
    {
        $recipe = json_decode(self::read('deploy/linux/frankenphp-build.json'), true);
        self::assertIsArray($recipe);
        $composer = $recipe['composer'] ?? null;
        self::assertIsArray($composer);
        $url = $composer['url'] ?? null;
        $sha256 = $composer['sha256'] ?? null;
        self::assertIsString($url);
        self::assertIsString($sha256);
        $readme = self::read('docs/PACKAGING.md');

        self::assertStringContainsString('curl -fsSLo composer.phar ' . $url . "\n", $readme);
        self::assertStringContainsString('echo "' . $sha256 . '  composer.phar" | sha256sum -c', $readme);
        self::assertStringContainsString('--desktop-binary deploy/linux/dist/tabularr-desktop --composer ./composer.phar --without-provider-keys', $readme);
        self::assertStringContainsString('--build-arg WITHOUT_PROVIDER_KEYS=1 .', $readme);
    }

    /** A config.json left in src/Config holds credentials, and no package takes it. */
    public function testNoShapeShipsASeedConfig(): void
    {
        self::assertStringContainsString("src/Config/config.json export-ignore\n", self::read('.gitattributes'));
        self::assertStringContainsString("\nsrc/Config/config.json\n", self::read('.dockerignore'));
        self::assertStringContainsString("Remove-Item -LiteralPath \$seedConfig -Force", self::read('deploy/windows/installer/build-installer.ps1'));
    }

    public function testTheCheckPassesAWholeKeyFileAndWritesNothing(): void
    {
        [$target, $keys] = $this->stage(['themoviedb' => 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiJ0ZXN0In0.c2lnbmF0dXJlLXRlc3Q', 'thetvdb' => '00000000-1111-2222-3333-444444444444']);
        $before = (string) file_get_contents($target);

        self::assertSame(['status' => 0, 'text' => ''], self::runStamper(['--check', '--keys=' . $keys, '--target=' . $target]));
        self::assertSame($before, (string) file_get_contents($target));
    }

    public function testTheStamperRefusesAStampedTarget(): void
    {
        [$target, $keys] = $this->stage(['themoviedb' => 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiJ0ZXN0In0.c2lnbmF0dXJlLXRlc3Q', 'thetvdb' => '00000000-1111-2222-3333-444444444444']);
        self::assertSame(0, self::stamp($keys, $target)['status']);

        $again = self::stamp($keys, $target);

        self::assertStringContainsString("must hold exactly one `const string THEMOVIEDB = '';`", $again['text']);
        self::assertSame(1, $again['status']);
    }

    /** It reads named options wherever they sit, because FrankenPHP 1.13.0's php-cli shifts argv. */
    public function testTheStamperReadsNamedOptionsWherePhpCliShiftsArgv(): void
    {
        [$target, $keys] = $this->stage(['themoviedb' => 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiJ0ZXN0In0.c2lnbmF0dXJlLXRlc3Q', 'thetvdb' => '00000000-1111-2222-3333-444444444444']);

        $process = new Process([PHP_BINARY, self::root() . '/' . self::STAMPER, 'frankenphp', '--keys=' . $keys, '--target=' . $target]);
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
    }

    /**
     * A copy of the committed key class and, unless null, a key file holding these fields.
     *
     * @param array<array-key, mixed>|null $keys
     * @return array{string, string}
     */
    private function stage(?array $keys): array
    {
        $dir = $this->createTemporaryDirectory('provider-key-stamp');
        $target = $dir . '/ProviderProjectKeys.php';
        copy(self::root() . '/' . self::KEYS_FILE, $target);
        $keysFile = $dir . '/provider-keys.json';
        if ($keys !== null) {
            file_put_contents($keysFile, (string) json_encode($keys));
        }

        return [$target, $keysFile];
    }

    /** @return array{status: int, text: string} */
    private static function stamp(string $keys, string $target): array
    {
        return self::runStamper(['--keys=' . $keys, '--target=' . $target]);
    }

    /**
     * @param list<string> $arguments
     * @return array{status: int, text: string}
     */
    private static function runStamper(array $arguments): array
    {
        $process = new Process([PHP_BINARY, self::root() . '/' . self::STAMPER, ...$arguments]);
        $process->run();

        return ['status' => (int) $process->getExitCode(), 'text' => $process->getOutput() . $process->getErrorOutput()];
    }

    /**
     * The key values from the file TABULARR_PROVIDER_KEYS names, with the v3 key a TMDB token
     * names as its audience, or none where no such file is readable.
     *
     * @return array<string, string>
     */
    private static function providerKeyValues(): array
    {
        $path = getenv('TABULARR_PROVIDER_KEYS');
        if (!is_string($path) || $path === '' || !is_file($path)) {
            return [];
        }
        $file = json_decode((string) file_get_contents($path), true);
        if (!is_array($file)) {
            return [];
        }

        $keys = [];
        foreach (['themoviedb' => 'TMDB key', 'thetvdb' => 'TheTVDB key'] as $field => $name) {
            $value = $file[$field] ?? null;
            if (is_string($value) && strlen(trim($value)) >= 16) {
                $keys[$name] = trim($value);
            }
        }
        $parts = explode('.', $keys['TMDB key'] ?? '');
        $claims = count($parts) === 3 ? json_decode((string) base64_decode(strtr($parts[1], '-_', '+/'), true), true) : null;
        if (is_array($claims) && is_string($claims['aud'] ?? null) && strlen($claims['aud']) >= 16) {
            $keys['TMDB v3 key'] = $claims['aud'];
        }

        return $keys;
    }

    /**
     * Every tracked file under 2 MB, by its path from the repository root.
     *
     * @return iterable<string, string>
     */
    private static function trackedTexts(): iterable
    {
        $output = [];
        $status = 0;
        exec('git -C ' . escapeshellarg(self::root()) . ' ls-files 2>&1', $output, $status);
        if ($status !== 0 || count($output) < 500) {
            self::markTestSkipped('git ls-files is unavailable here, so no tracked file can be read.');
        }

        foreach ($output as $relative) {
            $path = self::root() . '/' . $relative;
            if (!is_file($path) || filesize($path) > 2_000_000) {
                continue;
            }
            $contents = file_get_contents($path);
            if ($contents !== false) {
                yield $relative => $contents;
            }
        }
    }
}
