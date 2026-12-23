<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The macOS runtime this project builds: its recipe, and the check that refuses any other file.
 *
 * `deploy/macos/check-runtime.php` reads a Mach-O file and needs no Mac, so each test here gives it
 * one of a few load commands and a symbol table, which is one change away from a file it takes. The
 * build itself runs on a Mac alone.
 */
final class MacosRuntimeTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string RECIPE = 'deploy/macos/frankenphp-build.json';
    private const string BASE = 'deploy/linux/frankenphp-build.json';
    private const string CHECK = 'deploy/macos/check-runtime.php';
    private const string BUILD = 'deploy/macos/build-frankenphp.sh';
    private const string DRIVER = 'deploy/linux/frankenphp-build.php';

    /** Symbols that are there for the check to have a table to read. */
    private const int FILLER = 10_000;

    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = $this->createTemporaryDirectory('macos-runtime');
    }

    /** The macOS recipe builds from the Linux one's sources, and pins the same Go release. */
    public function testTheRecipeChangesTheLinuxOneAndNothingElse(): void
    {
        $recipe = $this->json(self::RECIPE);
        $base = $this->json(self::BASE);
        self::assertSame(self::BASE, $recipe['base']);
        $sources = $this->map($base, 'sources');
        self::assertArrayNotHasKey('left_out_sources', $recipe, 'The driver no longer takes sources out of the Linux recipe for the Mac.');
        self::assertSame([], array_diff($this->strings($recipe, 'libraries'), $this->strings($base, 'libraries')), 'The macOS runtime asks for a library the Linux one does not build.');

        // Every library it may hold is one of the sources, and every refused one is none of them.
        $kept = array_keys($sources);
        foreach ($this->map($recipe, 'archives') as $archive => $source) {
            self::assertStringStartsWith('lib', (string) $archive);
            self::assertContains($source, $kept, "{$archive} is of no pinned source.");
        }
        self::assertSame([], array_intersect(array_keys($this->map($recipe, 'refused_libraries')), $kept));
        self::assertArrayHasKey('jbig', $this->map($recipe, 'refused_libraries'));
        self::assertArrayHasKey('imagemagick', $this->map($recipe, 'refused_libraries'));

        $go = $this->map($recipe, 'go-xcaddy');
        $version = $this->map($sources, 'go-xcaddy')['version'];
        self::assertIsString($version);
        self::assertSame("https://go.dev/dl/go{$version}.darwin-arm64.tar.gz", $go['url']);
        self::assertIsString($go['sha256']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $go['sha256']);
        $spc = $this->map($go, 'spc');
        self::assertSame(['macos-aarch64', "go{$version}", "go{$version}.darwin-arm64.tar.gz"], [$spc['platform'], $spc['version'], $spc['filename']]);

        $app = $this->read('deploy/macos/build-app.sh');
        self::assertIsString($recipe['minimum_macos']);
        self::assertStringContainsString("MINIMUM_MACOS={$recipe['minimum_macos']}\n", $app, 'The runtime and the app state another macOS.');
    }

    /** What hashes into .inputs is what the pin compares, and the sources archive keeps all of it. */
    public function testTheBuildThePinAndTheSourcesArchiveReadTheSameFiles(): void
    {
        $build = $this->read(self::BUILD);
        self::assertSame(1, preg_match('/^INPUTS="\$\(cat (.+?) \| shasum/m', $build, $match));
        preg_match_all('/"\$(APP_ROOT|MACOS_DIR)\/([^"]+)"/', $match[1] ?? '', $files, PREG_SET_ORDER);
        $inputs = array_map(static fn(array $file): string => ($file[1] === 'MACOS_DIR' ? 'deploy/macos/' : '') . $file[2], $files);
        self::assertCount(7, $inputs);
        foreach ($inputs as $input) {
            self::assertFileExists(dirname(__DIR__, 3) . '/' . $input);
        }

        self::assertSame(1, preg_match('/^INPUTS = \((.*?)^\)/ms', $this->read('deploy/macos/pin-runtime.py'), $match));
        preg_match_all('/"([^"]+)"/', $match[1] ?? '', $pinned);
        self::assertSame($inputs, $pinned[1]);

        $driver = $this->read(self::DRIVER);
        self::assertSame(1, preg_match('/\? \[RECIPE, MACOS_RECIPE, (.+?)\]/', $driver, $match));
        // A file is named in quotes or by one of the driver's constants, such as PCNTL_PATCH.
        preg_match_all("/'([^']+)'|\\b([A-Z_]+)\\b/", $match[1] ?? '', $named, PREG_SET_ORDER);
        $kept = [];
        foreach ($named as $name) {
            if (($name[2] ?? '') === '') {
                $kept[] = $name[1] ?? '';
                continue;
            }
            self::assertSame(1, preg_match("/^const {$name[2]} = '([^']+)';/m", $driver, $constant), "The driver has no constant {$name[2]}.");
            $kept[] = $constant[1];
        }
        $archive = [self::BASE, self::RECIPE, ...$kept];
        sort($archive);
        $sorted = $inputs;
        sort($sorted);
        self::assertSame($sorted, $archive);
    }

    /** The build checks the file it made, and what only the build tree shows. */
    public function testTheBuildRunsEveryCheck(): void
    {
        $build = $this->read(self::BUILD);
        $check = strpos($build, 'php "$MACOS_DIR/check-runtime.php" "--binary=$OUTPUT"');
        self::assertIsInt($check);
        self::assertGreaterThan(strpos($build, 'frankenphp-build.php" build'), $check);
        self::assertLessThan(strpos($build, "printf '%s\\n' \"\$INPUTS\" > \"\$OUTPUT.inputs\""), $check, 'A refused runtime would be kept by the next run.');
        self::assertStringContainsString('"--binary=$FIRST" "--compare=$OUTPUT"', $build);
        // The path is compiled in, so two builds of one recipe need one path.
        self::assertStringContainsString('WORK_DIR="/private/var/tmp/tabularr-frankenphp-build"', $build);
        self::assertStringNotContainsString('--work)', $build);

        $driver = $this->read(self::DRIVER);
        $archives = strpos($driver, 'verifyArchives($recipe, $buildDir);');
        self::assertIsInt($archives);
        self::assertLessThan(strpos($driver, "    verify(\$binary, \$extensions, \$recipe);\n"), $archives);
        self::assertStringContainsString('verifyAvailability($buildDir);', $driver);
        self::assertStringContainsString("' -Werror=unguarded-availability-new'", $driver);
        self::assertStringContainsString("putenv('MACOSX_DEPLOYMENT_TARGET=' . \$recipe['minimum_macos']);", $driver);
        self::assertStringContainsString('putenv("PKG_CONFIG_LIBDIR={$work}/build/buildroot/lib/pkgconfig");', $driver, 'A Homebrew library could be linked.');
        // static-php-cli finds pkg-config only in its package root, which the build empties first.
        // Go's module cache in it is read-only, so a second build makes it writable first.
        $emptied = strpos($driver, 'run(sprintf(\'if [ -d %1$s ]; then chmod -R u+w %1$s; fi; rm -rf %1$s\', escapeshellarg("{$work}/build/pkgroot")));');
        $linked = strpos($driver, 'symlink(MACOS_PKG_CONFIG, "{$work}/build/pkgroot/bin/pkg-config")');
        self::assertIsInt($emptied);
        self::assertIsInt($linked, 'static-php-cli would find no pkg-config on a Mac.');
        self::assertGreaterThan($emptied, $linked);
        self::assertStringContainsString("const MACOS_PKG_CONFIG = '/opt/homebrew/bin/pkgconf';", $driver);
        self::assertStringContainsString(' pkgconf ', $build, 'build-frankenphp.sh would not require the pkgconf the driver links.');
        $writable = strpos($build, 'chmod -R u+w "$WORK_DIR/build/pkgroot"');
        self::assertIsInt($writable, '--twice could not remove the first build\'s Go module cache.');
        self::assertLessThan(strpos($build, 'rm -rf "$WORK_DIR/build/buildroot"'), $writable);
    }

    public function testTheCheckTakesTheRuntimeTheRecipeBuilds(): void
    {
        $run = $this->check($this->runtime());

        self::assertSame(0, $run['status'], $run['text']);
        self::assertStringContainsString('is the macOS runtime the recipe builds.', $run['text']);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function refusedRuntimes(): iterable
    {
        yield 'a GPL library' => [['defined' => ['_jbg_dec_init']], 'it links JBIG-KIT (GPL), by _jbg_dec_init'];
        yield 'GNU readline' => [['defined' => ['_rl_gnu_readline_p']], 'it links GNU readline (GPL)'];
        yield 'ImageMagick' => [['defined' => ['_MagickCoreGenesis']], 'it links ImageMagick'];
        yield 'an LGPL library the recipe leaves out' => [['defined' => ['_idn2_lookup_u8']], 'it links GNU libidn2'];
        yield 'a missing extension' => [['without' => ['_mbstring_module_entry']], 'it lacks the extension mbstring, which composer.json asks for'];
        yield 'no phar, which a package build runs composer on' => [['without' => ['_phar_module_entry']], 'it lacks the extension phar'];
        yield 'zlib under its own name' => [['without' => ['_php_zlib_module_entry']], 'it lacks the extension zlib'];
        yield 'an extension nobody asked for' => [['defined' => ['_imagick_module_entry']], 'it carries the extension imagick, which composer.json does not name'];
        yield 'an extension nobody asked for, linked private as the build links each one' => [['private' => ['_imagick_module_entry']], 'it carries the extension imagick, which composer.json does not name'];
        yield 'an older macOS' => [['minimum' => [12, 0]], 'it is built for macOS 12.0, and the recipe states 15.0'];
        yield 'a newer macOS' => [['minimum' => [15, 4]], 'it is built for macOS 15.4, and the recipe states 15.0'];
        yield 'an Intel program' => [['cpu' => 0x01000007], 'it is not a program for Apple silicon'];
        yield 'a Homebrew library' => [['dylibs' => ['/opt/homebrew/lib/libintl.8.dylib']], 'it loads /opt/homebrew/lib/libintl.8.dylib'];
        yield 'Apple\'s own iconv' => [['dylibs' => ['/usr/lib/libiconv.2.dylib']], 'it loads /usr/lib/libiconv.2.dylib'];
        yield 'a function macOS 15.0 lacks' => [['imports' => ['_strchrnul']], 'it asks for _strchrnul, which macOS 15.0 lacks'];
        yield 'a weak import nobody read' => [['weak' => ['_something_new']], 'it asks for _something_new only where macOS has it'];
        yield 'another PHP' => [['version' => 'FrankenPHP v1.13.6 PHP 8.5.12 Caddy'], 'it is not FrankenPHP v'];
        yield 'no build tag for Mercure' => [['tags' => 'nobadger,nomysql,nopgx'], 'its build tags are nobadger,nomysql,nopgx, and the recipe needs'];
        yield 'another Mercure' => [['modules' => ['github.com/dunglas/mercure/caddy' => 'v1.0.0']], 'it does not carry github.com/dunglas/mercure/caddy@'];
        yield 'a Go module the notices do not list' => [['modules' => ['example.com/unlisted' => 'v1.0.0']], 'it links the Go module example.com/unlisted@v1.0.0'];
        yield 'a stripped symbol table' => [['filler' => 10], 'too few to say what it links'];
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('refusedRuntimes')]
    public function testTheCheckRefusesEveryOtherRuntime(array $change, string $reason): void
    {
        $run = $this->check($this->runtime($change));

        self::assertSame(1, $run['status'], $run['text']);
        self::assertStringContainsString($reason, $run['text']);
    }

    /**
     * A module entry only its own file can see is no extension. PHP 8.6 declares the CLI server's
     * entry static in sapi/cli/php_cli_server.c, and the symbol table still names it.
     */
    public function testAModuleEntryOnlyItsOwnFileSeesIsNoExtension(): void
    {
        $run = $this->check($this->runtime(['local' => ['_cli_server_module_entry']]));

        self::assertSame(0, $run['status'], $run['text']);
    }

    public function testAFileThatIsNoProgramIsRefused(): void
    {
        self::assertStringContainsString('it is not a thin 64-bit Mach-O file', $this->check("\x7FELF" . str_repeat('x', 100))['text']);
        self::assertStringContainsString('it is not a thin 64-bit Mach-O file', $this->check('')['text']);
    }

    /**
     * The toolchain record names the SDK's version. On macOS 27.2 `xcrun --show-sdk-version` alone
     * answered "unable to lookup item 'SDKVersion'", so the version is asked of the macOS SDK by
     * name, and read from the SDK's SDKSettings.json when xcrun gives none, at the path xcrun names
     * or in the command line tools' folder.
     */
    public function testTheToolchainRecordReadsTheSdkVersion(): void
    {
        $bash = ContainerEntrypointRefusalTest::bash();
        if ($bash === null) {
            self::markTestSkipped('No bash on this host to run the build script\'s function with.');
        }
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/' . self::BUILD);
        if (preg_match('/^sdk_version\(\) \{\n.*?\n\}\n/ms', $script, $function) !== 1) {
            self::fail('build-frankenphp.sh has no sdk_version function');
        }
        self::assertStringContainsString('echo "SDK $(sdk_version)"', $script);

        $bin = $this->dir . '/bin';
        $tools = $this->dir . '/tools';
        $sdk = $this->dir . '/sdk';
        foreach ([$bin, $tools . '/SDKs/MacOSX.sdk', $sdk] as $folder) {
            mkdir($folder, 0o777, true);
        }
        file_put_contents($sdk . '/SDKSettings.json', '{"DisplayName": "macOS 27.2", "Version": "27.2"}');
        file_put_contents($tools . '/SDKs/MacOSX.sdk/SDKSettings.json', '{"Version": "26.1"}');
        $php = ContainerEntrypointRefusalTest::posixPath(PHP_BINARY);
        file_put_contents($bin . '/php', "#!/bin/bash\nexec '{$php}' \"\$@\"\n");
        file_put_contents($bin . '/xcode-select', "#!/bin/bash\n[ \"\$*\" = -p ] && echo \"\$TOOLS\"\n");
        file_put_contents($bin . '/xcrun', <<<'SH'
            #!/bin/bash
            case "$MODE $*" in
                "answers --sdk macosx --show-sdk-version") echo 15.2 ;;
                "path --sdk macosx --show-sdk-path") echo "$SDK" ;;
                *) echo "xcrun: error: unable to lookup item 'SDKVersion'" >&2; exit 1 ;;
            esac

            SH);
        // Linux and macOS run a script by its name only when it is marked as a program.
        foreach (['php', 'xcode-select', 'xcrun'] as $program) {
            chmod($bin . '/' . $program, 0o755);
        }
        $read = function (string $mode) use ($bash, $function, $bin, $tools, $sdk): string {
            $process = new Process(
                [$bash, '-c', 'PATH="$FAKE_BIN:$PATH"; ' . $function[0] . 'echo "SDK $(sdk_version)"'],
                null,
                [
                    'FAKE_BIN' => ContainerEntrypointRefusalTest::posixPath($bin),
                    'TOOLS' => ContainerEntrypointRefusalTest::posixPath($tools),
                    'SDK' => ContainerEntrypointRefusalTest::posixPath($sdk),
                    'MODE' => $mode,
                ],
            );
            $process->run();

            return trim($process->getOutput());
        };

        self::assertSame('SDK 15.2', $read('answers'), 'xcrun named the version');
        self::assertSame('SDK 27.2', $read('path'), 'the SDK at the path xcrun names');
        self::assertSame('SDK 26.1', $read('neither'), 'the SDK in the command line tools');
    }

    /** Two builds are the same bytes, or differ where a signature may, or differ. */
    public function testTwoBuildsAreCompared(): void
    {
        $first = $this->runtime();
        self::assertSame(0, $this->compare($first, $first)['status']);

        $uuid = $this->compare($first, $this->runtime(['uuid' => 'b', 'signature' => 'b signature']));
        self::assertSame(3, $uuid['status'], $uuid['text']);
        self::assertStringContainsString('differ in their UUID and signature alone', $uuid['text']);

        $code = $this->compare($first, $this->runtime(['tags' => 'other']));
        self::assertSame(1, $code['status'], $code['text']);
        self::assertStringContainsString('differs in __TEXT,__text', $code['text']);

        $symbols = $this->compare($first, $this->runtime(['defined' => ['_one_more']]));
        self::assertSame(1, $symbols['status'], $symbols['text']);
    }

    /**
     * A Mach-O file of the parts the check reads, as the recipe builds it but for `$change`.
     *
     * @param array<string, mixed> $change
     */
    private function runtime(array $change = []): string
    {
        $base = $this->json(self::BASE);
        $recipe = $this->json(self::RECIPE);
        $frankenphp = $this->map($base, 'frankenphp');
        self::assertIsString($frankenphp['version']);
        self::assertIsString($base['php']);
        $list = static fn(string $key): array => array_map(strval(...), array_filter((array) ($change[$key] ?? []), is_string(...)));

        $modules = [];
        foreach (file(dirname(__DIR__, 3) . '/deploy/notices/frankenphp-go-modules.txt', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if ($line !== '' && !str_starts_with($line, '#')) {
                [$module, $version] = explode('@', $line, 2);
                $modules[$module] = $version;
            }
        }
        foreach ((array) ($change['modules'] ?? []) as $module => $version) {
            self::assertIsString($version);
            $modules[(string) $module] = $version;
        }
        $text = (is_string($change['version'] ?? null) ? $change['version'] : "FrankenPHP v{$frankenphp['version']} PHP {$base['php']} Caddy") . "\0";
        foreach ($modules as $module => $version) {
            $text .= "dep\t{$module}\t{$version}\th1:x=\n";
        }
        $text .= "build\t-tags=" . (is_string($change['tags'] ?? null) ? $change['tags'] : 'nobadger,nomysql,nopgx,deprecated_topic,deprecated_claim') . "\n";

        $defined = array_map(static fn(int $number): string => "_filler{$number}", range(1, is_int($change['filler'] ?? null) ? $change['filler'] : self::FILLER));
        $composer = $this->json('composer.json');
        $entries = [...array_keys($this->map($base, 'build_only_extensions'))];
        foreach ([...array_keys($this->map($composer, 'require')), ...array_keys($this->map($composer, 'suggest'))] as $package) {
            if (str_starts_with((string) $package, 'ext-')) {
                $entries[] = substr((string) $package, 4);
            }
        }
        foreach ([...array_unique($entries), 'date', 'opcache'] as $extension) {
            $defined[] = $extension === 'zlib' ? '_php_zlib_module_entry' : "_{$extension}_module_entry";
        }
        $defined = [...array_diff($defined, $list('without')), ...$list('defined')];

        $strings = "\0";
        $symbols = '';
        $weak = [...$this->strings($recipe, 'weak_imports'), ...$list('weak')];
        $tables = [[$defined, 0x0f, 0], [$list('private'), 0x1e, 0], [$list('local'), 0x0e, 0], [$list('imports'), 0x01, 0], [$weak, 0x01, 0x40]];
        $count = 0;
        foreach ($tables as [$names, $type, $description]) {
            foreach ($names as $name) {
                $symbols .= pack('VCCvP', strlen($strings), $type, 0, $description, 0);
                $strings .= $name . "\0";
                $count++;
            }
        }

        $minimum = is_array($change['minimum'] ?? null) ? array_values($change['minimum']) : [15, 0];
        self::assertIsInt($minimum[0]);
        self::assertIsInt($minimum[1] ?? null);
        $commands = [pack('VVVVVV', 0x32, 24, 1, ($minimum[0] << 16) | ($minimum[1] << 8), 15 << 16, 0)];
        foreach ([...$this->strings($recipe, 'dylibs'), ...$list('dylibs')] as $dylib) {
            $name = $dylib . str_repeat("\0", 8 - strlen($dylib) % 8);
            $commands[] = pack('VVVVVV', 0x0c, 24 + strlen($name), 24, 2, 0, 0) . $name;
        }
        $commands[] = pack('VV', 0x1b, 24) . str_repeat(is_string($change['uuid'] ?? null) ? $change['uuid'] : 'a', 16);
        $head = 32 + array_sum(array_map(strlen(...), $commands)) + 152 + 24 + 16;
        $commands[] = pack('VV', 0x19, 152) . str_pad('__TEXT', 16, "\0") . pack('PPPPVVVV', 0, strlen($text), $head, strlen($text), 5, 5, 1, 0)
            . str_pad('__text', 16, "\0") . str_pad('__TEXT', 16, "\0") . pack('PPVVVVVVVV', 0, strlen($text), $head, 0, 0, 0, 0, 0, 0, 0);
        $commands[] = pack('VVVVVV', 0x02, 24, $head + strlen($text), $count, $head + strlen($text . $symbols), strlen($strings));
        $signature = is_string($change['signature'] ?? null) ? $change['signature'] : 'a signature';
        $commands[] = pack('VVVV', 0x1d, 16, $head + strlen($text . $symbols . $strings), strlen($signature));
        $cpu = is_int($change['cpu'] ?? null) ? $change['cpu'] : 0x0100000c;

        return pack('V8', 0xfeedfacf, $cpu, 0, 2, count($commands), array_sum(array_map(strlen(...), $commands)), 0, 0)
            . implode('', $commands) . $text . $symbols . $strings . $signature;
    }

    /** @return array{status: int, text: string} */
    private function check(string $bytes): array
    {
        file_put_contents($this->dir . '/runtime', $bytes);

        return $this->runCheck(['--binary=' . $this->dir . '/runtime']);
    }

    /** @return array{status: int, text: string} */
    private function compare(string $first, string $second): array
    {
        file_put_contents($this->dir . '/first', $first);
        file_put_contents($this->dir . '/second', $second);

        return $this->runCheck(['--binary=' . $this->dir . '/first', '--compare=' . $this->dir . '/second']);
    }

    /**
     * @param list<string> $arguments
     * @return array{status: int, text: string}
     */
    private function runCheck(array $arguments): array
    {
        $process = new Process([PHP_BINARY, dirname(__DIR__, 3) . '/' . self::CHECK, ...$arguments]);
        $process->run();

        return ['status' => (int) $process->getExitCode(), 'text' => $process->getOutput() . $process->getErrorOutput()];
    }

    /** @return array<mixed> */
    private function json(string $relative): array
    {
        $data = json_decode($this->read($relative), true);
        self::assertIsArray($data);

        return $data;
    }

    /**
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private function map(array $data, string $key): array
    {
        self::assertIsArray($data[$key] ?? null, $key);

        return $data[$key];
    }

    /**
     * @param array<mixed> $data
     * @return list<string>
     */
    private function strings(array $data, string $key): array
    {
        return array_values(array_filter($this->map($data, $key), is_string(...)));
    }

    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
