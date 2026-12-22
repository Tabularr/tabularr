<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The Linux runtime is built from a recipe that pins every input, with the extensions composer.json declares.
 *
 * deploy/linux/build-frankenphp.sh runs deploy/linux/frankenphp-build.php in the builder image,
 * and every Linux package bundles what it builds. These hold the recipe's pins, the build's
 * extension list, the stager's gates and the Windows installer's trim to the one list.
 */
final class FrankenPhpBuildRecipeTest extends TestCase
{
    private const string RECIPE = 'deploy/linux/frankenphp-build.json';
    private const string DRIVER = 'deploy/linux/frankenphp-build.php';
    private const string CHECK = 'deploy/check-runtime-extensions.php';

    /** The platforms the recipe builds a runtime for, as static-php-cli and the pin name them. */
    private const array PLATFORMS = ['linux-x86_64', 'linux-aarch64'];

    /**
     * Each library the Linux runtime links, by its source in the recipe, with the name its entry in the notices carries.
     *
     * The runtime is stripped, so the list is read from its strings: each library leaves text of
     * its own in the binary, such as libedit's editrc or ncurses' TERMINFO, which Debian's builds
     * of the same libraries carry too. A library static-php-cli builds and nothing calls leaves
     * no object in the binary, so it is neither pinned nor credited.
     */
    private const array NOTICE_NAMES = [
        'libavif' => 'libavif', 'libaom' => 'libaom', 'freetype' => 'FreeType', 'libjpeg' => 'libjpeg-turbo',
        'libpng' => 'libpng', 'libwebp' => 'libwebp and libsharpyuv', 'libxml2' => 'libxml2', 'sqlite' => 'SQLite',
        'zstd' => 'Zstandard', 'xz' => 'XZ Utils liblzma', 'bzip2' => 'bzip2',
        'zlib' => 'zlib', 'brotli' => 'Brotli', 'icu' => 'ICU', 'curl' => 'curl and libcurl',
        'nghttp2' => 'nghttp2', 'nghttp3' => 'nghttp3', 'ngtcp2' => 'ngtcp2', 'libcares' => 'c-ares',
        'openssl' => 'OpenSSL',
        'libiconv' => 'GNU libiconv and libcharset', 'libffi' => 'libffi',
    ];

    /**
     * The libraries curl's IDN, LDAP, SSH, and Kerberos brought in, with the name each one's notice carried.
     *
     * Five of them are LGPL or only there for one that was, and a release publishes the source of
     * every LGPL library it links, so each one that comes back costs that duty again. libssh2 gave
     * curl scp:// and sftp://, which no request of the app uses, and no release of it carries the
     * fixes of its open advisories. MIT Kerberos gave curl Negotiate sign-in, which no request of the
     * app uses, and the Mac runtime is built without it too.
     */
    private const array REFUSED_NOTICE_NAMES = [
        'idn2' => 'GNU libidn2', 'ldap' => 'OpenLDAP libldap and liblber', 'gettext' => 'GNU gettext libintl',
        'libunistring' => 'GNU libunistring', 'gmp' => 'GNU MP (GMP)', 'libsodium' => 'libsodium',
        'libssh2' => 'libssh2', 'krb5' => 'MIT Kerberos (krb5)',
    ];

    public function testTheRecipePinsEveryInputByChecksumCommitOrVersion(): void
    {
        $recipe = $this->json(self::RECIPE);
        $pin = $this->json('deploy/frankenphp.json');

        self::assertSame($this->text($pin, 'version'), $this->text($recipe, 'frankenphp', 'version'), 'The recipe builds another FrankenPHP than the pin names.');
        self::assertSame('v' . $this->text($pin, 'version'), $this->text($recipe, 'frankenphp', 'tag'));
        foreach (self::PLATFORMS as $platform) {
            self::assertSame($this->text($pin, $platform, 'php'), $this->text($recipe, 'php'), "The recipe builds another PHP than the pin names for {$platform}.");
        }
        self::assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $this->text($recipe, 'frankenphp', 'commit'));
        self::assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $this->text($recipe, 'static_php_cli', 'commit'));
        self::assertMatchesRegularExpression('/@sha256:[0-9a-f]{64}$/', $this->text($recipe, 'builder_image'));
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $this->text($recipe, 'composer', 'sha256'));
        self::assertMatchesRegularExpression('/^v\d+\.\d+\.\d+$/', $this->text($recipe, 'caddy'));
        foreach (array_keys($this->map($recipe, 'caddy_modules')) as $index) {
            self::assertMatchesRegularExpression(
                '/^[a-z0-9.\/-]+@v\d+\.\d+\.\d+$/',
                $this->text($recipe, 'caddy_modules', (string) $index),
                'A Caddy module without a version resolves to the newest one.',
            );
        }

        $sources = $this->map($recipe, 'sources');
        self::assertGreaterThan(20, count($sources), 'The recipe pins too few sources to build a runtime.');
        foreach (array_keys($sources) as $name) {
            $name = (string) $name;
            $source = $this->map($recipe, 'sources', $name);
            if (isset($source['platforms'])) {
                self::assertMatchesRegularExpression('/^\d+(?:\.\d+)+$/', $this->text($source, 'version'), $name);
                foreach (array_keys($this->map($source, 'platforms')) as $platform) {
                    self::assertStringStartsWith('https://', $this->text($source, 'platforms', (string) $platform, 'url'), "{$name} for {$platform}");
                    self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $this->text($source, 'platforms', (string) $platform, 'sha256'), "{$name} for {$platform}");
                }
                continue;
            }
            self::assertStringStartsWith('https://', $this->text($recipe, 'sources', $name, 'url'), $name);
            foreach (array_keys(isset($source['mirrors']) ? $this->map($source, 'mirrors') : []) as $index) {
                self::assertStringStartsWith('https://', $this->text($source, 'mirrors', (string) $index), $name);
            }
            if (isset($source['commit'])) {
                self::assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $this->text($source, 'commit'), $name);
            } else {
                self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $this->text($source, 'sha256'), $name);
                self::assertMatchesRegularExpression(
                    '/^\d+(?:[.-]\d+)+$/',
                    $this->text($source, 'version'),
                    "{$name} names no version, which a release's notices and a rebuilt library need.",
                );
            }
        }
    }

    /**
     * The notices name the version the recipe builds, for every library the Linux runtime links.
     */
    public function testTheNoticesNameTheVersionOfEveryLibraryTheRecipeBuilds(): void
    {
        $versions = $this->linuxNoticeVersions();
        $recipe = $this->json(self::RECIPE);
        foreach (self::NOTICE_NAMES as $key => $name) {
            self::assertArrayHasKey($name, $versions, "The notices leave out {$name}, which the runtime links.");
            $expected = isset($this->map($recipe, 'sources', $key)['commit'])
                ? 'main at ' . substr($this->text($recipe, 'sources', $key, 'commit'), 0, 8)
                : $this->text($recipe, 'sources', $key, 'version');
            self::assertSame($expected, $versions[$name], "The notices name another {$name} than the recipe builds.");
        }
    }

    /**
     * The Linux runtime's notices credit only the libraries it links, and the recipe builds no other.
     *
     * PHP, Go's toolchain, and Watcher are sources the notices credit in sections of their own, and
     * libstdc++ comes from the builder image's compiler rather than from a source the recipe pins.
     * Everything else the recipe pins is a library the runtime links, so a library that nothing
     * links any more leaves the recipe, its pin, and the notices together.
     */
    public function testTheNoticesCreditOnlyTheLibrariesTheRuntimeLinks(): void
    {
        $sources = array_map('strval', array_keys($this->map($this->json(self::RECIPE), 'sources')));
        $libraries = array_values(array_diff($sources, ['php-src', 'go-xcaddy', 'watcher']));
        sort($libraries);
        $linked = array_keys(self::NOTICE_NAMES);
        sort($linked);
        self::assertSame($linked, $libraries, 'The recipe builds a library the runtime does not link, or no longer builds one it links.');

        $credited = array_keys($this->linuxNoticeVersions());
        sort($credited);
        $expected = [...array_values(self::NOTICE_NAMES), 'GNU C++ library (libstdc++) from GCC'];
        sort($expected);
        self::assertSame($expected, $credited, "The Linux runtime's notices credit a library it does not link, or leave out one it links.");
    }

    /**
     * curl is built without IDN, LDAP, and SSH, and no library only they needed comes back.
     *
     * static-php-cli's suggested libraries are what brought them in, so the build names every
     * library itself, refuses the seven by name before it fetches a source, and asks the
     * finished binary's curl whether it has IDN, an LDAP protocol, or an SSH one.
     */
    public function testCurlsIdnLdapSshAndKerberosLibrariesStayOutOfTheRuntime(): void
    {
        $recipe = $this->json(self::RECIPE);
        $refused = $this->map($recipe, 'refused_libraries');
        $libraries = $this->map($recipe, 'libraries');
        $sources = $this->map($recipe, 'sources');
        $versions = $this->linuxNoticeVersions();

        foreach (self::REFUSED_NOTICE_NAMES as $library => $noticeName) {
            self::assertArrayHasKey($library, $refused, "The recipe no longer refuses {$library}.");
            self::assertNotSame('', trim($this->text($recipe, 'refused_libraries', $library)), "{$library} is refused without a reason.");
            self::assertNotContains($library, $libraries, "The recipe asks for {$library}, which it refuses.");
            self::assertArrayNotHasKey($library, $sources, "The recipe pins the source of {$library}, which it refuses.");
            self::assertArrayNotHasKey($noticeName, $versions, "The Linux runtime's notices credit {$noticeName}, which it no longer links.");
        }

        $driver = $this->read(self::DRIVER);
        self::assertStringContainsString('with-suggests: false', $driver, 'Suggested libraries would bring IDN and LDAP back.');
        self::assertStringNotContainsString('with-suggests: true', $driver);
        self::assertSame(2, substr_count($driver, 'refuseLibraries($recipe, array_map'), 'The lock run no longer refuses the libraries before and after static-php-cli resolves them.');
        self::assertStringContainsString("refuseLibraries(\$recipe, [...array_map('strval', array_keys(\$sources))", $driver, 'The build no longer refuses the libraries before it fetches.');
        self::assertStringContainsString('CURL_VERSION_IDN', $driver, 'The build no longer asks the binary whether curl has IDN.');
        self::assertStringContainsString("array_intersect(['ldap', 'ldaps', 'scp', 'sftp'], \$curl['protocols'])", $driver, 'The build no longer asks the binary whether curl speaks LDAP or SSH.');
        foreach (['CURL_VERSION_GSSAPI', 'CURL_VERSION_KERBEROS5', 'CURL_VERSION_SPNEGO'] as $feature) {
            self::assertStringContainsString($feature, $driver, "The build no longer asks the binary whether curl has {$feature}.");
        }
    }

    /**
     * The runtime links LGPL libraries statically, so a release publishes every source it is
     * built from. The build writes them into one tar beside the binary, and keeps the binary
     * only while that tar is there.
     */
    public function testEveryBuildKeepsTheSourcesItWasBuiltFrom(): void
    {
        $driver = $this->read(self::DRIVER);
        $script = $this->read('deploy/linux/build-frankenphp.sh');

        self::assertMatchesRegularExpression('/if \(!\$test\) \{\s+keepSources\(/', $driver);
        foreach (['RECIPE', "'composer.json'", "'deploy/linux/build-frankenphp.sh'", "'deploy/linux/frankenphp-build.php'", 'SOURCES.json', '--sort=name', '--mtime=@'] as $part) {
            self::assertStringContainsString($part, $driver);
        }
        self::assertStringContainsString('SOURCES_TAR="$OUTPUT_DIR/frankenphp-linux-$ARCH-sources.tar"', $script);
        self::assertStringContainsString('[ -s "$SOURCES_TAR" ]', $script);
        self::assertStringContainsString('keepSources($recipe, $sources, $src, $work, $out, outputName());', $driver, 'The sources tar no longer takes this platform\'s sources.');
    }

    /**
     * The recipe builds an x86_64 and an aarch64 runtime, and they differ only in Go's toolchain.
     *
     * Every library source is one archive for both. A source that is a binary per machine pins
     * an entry for each platform under one version, so both runtimes build with the same Go.
     */
    public function testEachPlatformBuildsFromTheSameSourcesAndOneGo(): void
    {
        $recipe = $this->json(self::RECIPE);
        $perPlatform = [];
        foreach ($this->map($recipe, 'sources') as $name => $source) {
            self::assertIsArray($source);
            if (!isset($source['platforms'])) {
                $spc = $this->map($source, 'spc');
                self::assertArrayHasKey('source', $spc, "{$name} is neither a source nor pinned per platform.");
                self::assertIsArray($spc['source'], "{$name} is a binary pinned for one platform only.");
                continue;
            }
            $perPlatform[] = (string) $name;
            $platforms = $this->map($source, 'platforms');
            self::assertSame(self::PLATFORMS, array_keys($platforms), "{$name} is not pinned for each platform the recipe builds.");
            foreach (self::PLATFORMS as $platform) {
                $spc = $this->map($source, 'platforms', $platform, 'spc');
                self::assertSame($platform, $this->text($spc, 'platform'), "{$name}'s {$platform} entry names another platform.");
                self::assertSame('go' . $this->text($source, 'version'), $this->text($spc, 'version'), "{$name} pins another version for {$platform}.");
                self::assertStringEndsWith('/' . $this->text($spc, 'filename'), $this->text($source, 'platforms', $platform, 'url'));
            }
        }
        self::assertSame(['go-xcaddy'], $perPlatform, 'Only Go\'s toolchain is a binary per platform.');

        $script = $this->read('deploy/linux/build-frankenphp.sh');
        $driver = $this->read(self::DRIVER);
        self::assertStringContainsString('ARCH="$(uname -m)"', $script);
        self::assertStringContainsString('OUTPUT="$OUTPUT_DIR/frankenphp-linux-$ARCH"', $script);
        self::assertStringContainsString('aarch64) LOADER="ld-linux-aarch64.so.1" ;;', $script);
        self::assertStringContainsString("const PLATFORMS = ['" . implode("', '", self::PLATFORMS) . "', MACOS];", $driver);
        self::assertStringContainsString("\$sources = pinnedSources(\$recipe, platform());", $driver, 'The build no longer takes the pins for the machine it runs on.');
    }

    /**
     * The recipe pins xcaddy, and the build uses the recipe's Go and xcaddy, not the image's.
     *
     * static-php-cli installs xcaddy from its master branch, and keeps the builder image's own Go
     * and xcaddy when the Go archive's checksum matches. The build patches master to the
     * recipe's version, removes the image's copy and refuses a binary built otherwise.
     */
    public function testTheBuildUsesTheRecipesXcaddyAndGo(): void
    {
        $recipe = $this->json(self::RECIPE);
        $driver = $this->read(self::DRIVER);

        self::assertMatchesRegularExpression('/^v\d+\.\d+\.\d+$/', $this->text($recipe, 'xcaddy', 'version'), 'xcaddy without a version resolves to master.');
        self::assertMatchesRegularExpression('/^h1:[A-Za-z0-9+\/]{43}=$/', $this->text($recipe, 'xcaddy', 'sum'), 'The recipe names no Go module sum for xcaddy.');
        self::assertStringContainsString("str_replace(XCADDY_MODULE . '@master', XCADDY_MODULE . '@' . \$recipe['xcaddy']['version'], \$source, \$count);", $driver);
        self::assertStringContainsString("run(sprintf('rm -rf %s', escapeshellarg(goRoot())));", $driver, 'The build keeps the builder image\'s Go and xcaddy.');
        self::assertStringContainsString('verifyToolchain($binary, $recipe, $download);', $driver, 'The build no longer checks the xcaddy and Go it used.');
        self::assertStringContainsString("\$pinned = 'go' . \$recipe['sources']['go-xcaddy']['version'];", $driver);
    }

    /**
     * PHP's proc_open() starts children with posix_spawn() on the builder image's glibc 2.28.
     *
     * Unpatched, configure finds no posix_spawn_file_actions_addchdir_np() there and proc_open()
     * forks, which costs every child a copy of the runtime's page tables. The patch is a build
     * input, travels in the sources tar, and a binary that still forks is refused.
     */
    public function testProcOpenSpawnsChildrenWithPosixSpawn(): void
    {
        $patch = $this->read('deploy/linux/php-proc-open-posix-spawn.patch');
        $driver = $this->read(self::DRIVER);
        $script = $this->read('deploy/linux/build-frankenphp.sh');

        self::assertStringStartsWith("--- a/ext/standard/proc_open.c\n+++ b/ext/standard/proc_open.c\n", $patch);
        self::assertStringContainsString('|| defined(__GLIBC__)', $patch, 'The patch no longer takes posix_spawn() on glibc.');
        self::assertStringContainsString('dlsym(RTLD_DEFAULT, "posix_spawn_file_actions_addchdir_np")', $patch, 'The chdir action is no longer looked up when the process runs.');
        self::assertStringContainsString("+\t\t\tgoto exit_fail;", $patch, 'A spawn that cannot change directory would start the child in the wrong one.');
        self::assertStringContainsString("const PROC_OPEN_PATCH = 'deploy/linux/php-proc-open-posix-spawn.patch';", $driver);
        self::assertStringContainsString('$phpPatches = platform() === MACOS ? [PCNTL_PATCH] : [PROC_OPEN_PATCH, PCNTL_PATCH];', $driver, 'static-php-cli no longer applies the patch on Linux.');
        self::assertStringContainsString('SourcePatcher::patchFile(" . var_export("{$src}/{$phpPatch}", true)', $driver, 'static-php-cli no longer applies the patch.');
        self::assertStringContainsString("'deploy/linux/frankenphp-build.php', PROC_OPEN_PATCH, PCNTL_PATCH];", $driver, 'The sources tar leaves the patch out.');
        self::assertStringContainsString('"$LINUX_DIR/php-proc-open-posix-spawn.patch" "$LINUX_DIR/php-pcntl-signal-thread.patch" | sha256sum', $script, 'A changed patch would keep the old binary.');
        self::assertStringContainsString("starts children with fork()", $driver, 'The build no longer refuses a binary that forks.');
    }

    /**
     * A php-cli with a PHP signal handler set survives SIGINT and SIGTERM, on Linux and macOS.
     *
     * FrankenPHP runs PHP on a thread of its own beside Go's threads, which take SIGINT and
     * SIGTERM. Unpatched, PHP's pcntl handler ran on such a thread, read the PHP thread's globals
     * where that thread has none, and the process ended with a segmentation fault, so Ctrl+C on a
     * run never canceled it. The patch passes such a signal to the thread that set the handler. It
     * is a build input of both systems, travels in the sources tar, and the payload refuses a
     * runtime whose php-cli does not survive the signals.
     */
    public function testAPhpCliSignalHandlerRunsOnThePhpThread(): void
    {
        $patch = $this->read('deploy/linux/php-pcntl-signal-thread.patch');
        $driver = $this->read(self::DRIVER);

        self::assertStringStartsWith("--- a/ext/pcntl/pcntl.c\n+++ b/ext/pcntl/pcntl.c\n", $patch);
        self::assertStringContainsString("+\tif (!tsrm_is_managed_thread()) {", $patch, 'The handler no longer looks for a thread with no PHP.');
        self::assertStringContainsString("+\t\t\tpthread_kill(pcntl_handler_thread, signo);", $patch, 'The signal is no longer passed to the PHP thread.');
        self::assertStringContainsString("const PCNTL_PATCH = 'deploy/linux/php-pcntl-signal-thread.patch';", $driver);
        self::assertStringContainsString("'deploy/macos/check-runtime.php', 'deploy/linux/frankenphp-build.php', PCNTL_PATCH]", $driver, 'The macOS sources tar leaves the patch out.');
        foreach (['deploy/linux/build-frankenphp.sh', 'deploy/macos/build-frankenphp.sh'] as $script) {
            self::assertStringContainsString('php-pcntl-signal-thread.patch', $this->read($script), "A changed patch would keep the old binary of {$script}.");
        }
        self::assertStringContainsString('check-php-cli-signals.php', $this->read('deploy/linux/stage-payload.sh'), 'The payload no longer refuses a runtime whose php-cli dies of a signal.');
        self::assertStringContainsString('check-php-cli-signals.php', $this->read('.github/ci/runtime-checks.sh'));

        // The Mac's build leaves prepare() for prepareMacos(), so the patches are hooked in before it does.
        $prepare = substr($driver, (int) strpos($driver, 'function prepare(array $recipe'), (int) strpos($driver, 'function prepareMacos(') - (int) strpos($driver, 'function prepare(array $recipe'));
        $hook = strpos($prepare, 'SourcePatcher::patchPhpSrc();\n" . $hook');
        self::assertIsInt($hook, 'prepare() no longer hooks the PHP patches into static-php-cli.');
        self::assertLessThan((int) strpos($prepare, 'prepareMacos($recipe, $work);'), $hook, 'The Mac build leaves prepare() before the pcntl patch is hooked in.');
    }

    /** Every script the runtime checks run is in the checkout, so a check never fails for a file that went missing. */
    public function testEveryScriptTheRuntimeChecksRunIsThere(): void
    {
        preg_match_all('~"\$ROOT/([A-Za-z0-9_./-]+\.php)"~', $this->read('.github/ci/runtime-checks.sh'), $scripts);

        self::assertContains('deploy/linux/check-php-cli-signals.php', $scripts[1]);
        foreach ($scripts[1] as $script) {
            self::assertFileExists(dirname(__DIR__, 3) . '/' . $script);
        }
    }

    /**
     * The Linux runtime's SQLite is the release the Windows installer's DLL is built from.
     *
     * A query plan the suite pins is then the plan both packaged runtimes run. static-php-cli's
     * own SQLite is 3.45.2, so the build hands it the recipe's archive, patches the configure
     * step 3.48's autosetup changed, and refuses a binary with another SQLite, without FTS5, or
     * whose SQLite3 or PDO cannot make the trigram FTS5 table that schema step V299 makes.
     */
    public function testTheLinuxRuntimeBuildsTheSqliteTheWindowsInstallerShips(): void
    {
        $recipe = $this->json(self::RECIPE);
        $windows = $this->json('deploy/windows/sqlite/libsqlite3.json');
        $version = $this->text($recipe, 'sources', 'sqlite', 'version');

        self::assertSame($this->text($windows, 'version'), $version, 'The Linux and Windows runtimes would plan queries on different SQLite releases.');
        [$major, $minor, $patch] = array_map('intval', explode('.', $version));
        $archive = sprintf('sqlite-autoconf-%d%02d%02d00.tar.gz', $major, $minor, $patch);
        self::assertStringEndsWith('/' . $archive, $this->text($recipe, 'sources', 'sqlite', 'url'));
        self::assertSame($archive, $this->text($recipe, 'sources', 'sqlite', 'spc', 'source', 'filename'));

        $driver = $this->read(self::DRIVER);
        self::assertStringContainsString('"sqlite:{$sqlite}"', $driver, 'A lock run would resolve static-php-cli\'s own SQLite.');
        self::assertStringContainsString("->removeConfigureArgs('--with-pic', '--enable-pic')", $driver, 'SQLite\'s autosetup configure refuses these two flags.');
        self::assertStringContainsString("->make('libsqlite3.a', 'install-lib install-headers install-pc');", $driver, 'SQLite\'s shell does not link under static-php-cli, and the runtime needs only the library.');
        self::assertStringContainsString("const SQLITE_CONFIGURE = ['--fts4', '--fts5', '--rtree', '--geopoly'];", $driver);
        self::assertMatchesRegularExpression("/const SQLITE_OPTIONS = \\[[^\\]]*'ENABLE_FTS5'/", $driver, 'The build no longer refuses a SQLite without the FTS5 the search index needs.');
        self::assertStringContainsString("verifySqlite(\$binary, (string) \$recipe['sources']['sqlite']['version'], SQLITE_OPTIONS);", $driver, 'The build no longer checks the binary\'s SQLite.');
        self::assertStringContainsString("\$sqlite['sqlite3'] !== \$version || \$sqlite['pdo'] !== \$version", $driver, 'The build no longer refuses a binary with another SQLite.');

        // The probe makes the table of schema step V299 through each driver, as the Windows probe does.
        $step = $this->read('src/Core/Database/Migration/Steps/V299FileNameSearchIndex.php');
        self::assertStringContainsString("tokenize='trigram'", $step, 'The search of file names no longer reads a trigram FTS5 table, so the probe can go.');
        self::assertStringContainsString("USING fts5(name, tokenize='trigram', detail=full)", $driver, 'The build no longer makes a trigram FTS5 table in the binary.');
        self::assertStringContainsString('"trigram" => ["SQLite3" => made(function () use ($db, $trigram)', $driver, 'The build no longer makes the trigram table through SQLite3.');
        self::assertStringContainsString('"PDO" => made(function () use ($pdo, $trigram)', $driver, 'The build no longer makes the trigram table through PDO.');
        self::assertStringContainsString("cannot make a trigram FTS5 table", $driver, 'The build no longer refuses a binary whose SQLite has no trigram tokenizer.');
    }

    public function testThePinNamesTheRecipeAndTheFileItBuilds(): void
    {
        $pin = $this->json('deploy/frankenphp.json');

        foreach (self::PLATFORMS as $platform) {
            self::assertSame(self::RECIPE, $this->text($pin, $platform, 'build'));
            self::assertSame('frankenphp-' . $platform, $this->text($pin, $platform, 'asset'));
        }
        self::assertStringContainsString("'frankenphp-' . platform();", $this->read(self::DRIVER));
    }

    public function testTheBuildTakesItsExtensionsFromComposerJsonAndNamesWhyEachExtraIsThere(): void
    {
        $driver = $this->read(self::DRIVER);
        $recipe = $this->json(self::RECIPE);
        $declared = $this->declared();

        self::assertStringContainsString("foreach (['require', 'suggest'] as \$section)", $driver);
        self::assertStringContainsString("'build_only_extensions'", $driver);
        self::assertStringContainsString('the binary carries extensions the list does not name', $driver, 'The build no longer refuses an extension nobody declared.');
        foreach (array_keys($this->map($recipe, 'build_only_extensions')) as $extension) {
            $extension = (string) $extension;
            self::assertNotContains($extension, $declared, "{$extension} is declared in composer.json and listed as build-only too.");
            self::assertNotSame('', trim($this->text($recipe, 'build_only_extensions', $extension)), "{$extension} is built in without a reason.");
        }
    }

    public function testTheStagerChecksEveryDeclaredExtensionAndTheBuiltInFfi(): void
    {
        $stager = $this->read('deploy/linux/stage-payload.sh');

        self::assertStringContainsString('deploy/check-runtime-extensions.php" --with-suggested=all', $stager);
        self::assertStringContainsString('"$FRANKENPHP" php-cli "$LINUX_DIR/check-ffi.php"', $stager);
        self::assertStringNotContainsString('ffi.so', $stager);
    }

    public function testNoBuildPassesASeparateFfiExtension(): void
    {
        foreach (['deploy/debian/build-deb.sh', 'deploy/rpm/build-rpm.sh', 'deploy/arch/build-arch.sh', 'deploy/macos/stage-payload.sh', 'deploy/build.ps1'] as $script) {
            self::assertStringNotContainsString('ffi-extension', $this->read($script), $script);
        }
        self::assertStringContainsString('deploy/linux/build-frankenphp.sh', $this->read('deploy/build.ps1'));
    }

    public function testTheExtensionCheckAddsOnlySuggestedExtensionsItIsAskedFor(): void
    {
        $missing = array_values(array_filter(['ffi', 'gd', 'pcntl', 'posix', 'sockets'], static fn(string $name): bool => !extension_loaded($name)));

        $all = $this->runCheck(['--with-suggested=all']);
        self::assertSame($missing === [] ? 0 : 1, $all['status'], $all['text']);
        foreach ($missing as $name) {
            self::assertStringContainsString($name, $all['text']);
        }

        $unknown = $this->runCheck(['--with-suggested=apcu']);
        self::assertSame(1, $unknown['status']);
        self::assertStringContainsString('names apcu, which composer.json does not suggest', $unknown['text']);
    }

    public function testTheWindowsInstallerShipsAndChecksOnlyTheExtensionsItsIniLoads(): void
    {
        preg_match_all('/^extension=php_([a-z0-9_]+)\.dll$/m', $this->read('deploy/php.windows.ini'), $matches);
        $loaded = $matches[1];
        $composer = $this->json('composer.json');
        $required = $this->extensionNames($this->map($composer, 'require'));
        $suggested = $this->extensionNames($this->map($composer, 'suggest'));

        self::assertNotContains('fileinfo', $loaded, 'fileinfo is loaded and nothing uses it.');
        foreach ($loaded as $extension) {
            self::assertContains($extension, [...$required, ...$suggested], "php.windows.ini loads {$extension}, which composer.json does not declare.");
        }
        $windowsSuggested = array_values(array_intersect($suggested, $loaded));
        $installer = $this->read('deploy/windows/installer/build-installer.ps1');
        self::assertStringContainsString("'--with-suggested=" . implode(',', $windowsSuggested) . "'", $installer);
        self::assertStringContainsString("Where-Object { \$iniExtensions -notcontains \$_.Name.ToLowerInvariant() }", $installer);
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

    /**
     * The version each entry of the notices' Linux runtime section names, by entry name.
     *
     * @return array<string, string>
     */
    private function linuxNoticeVersions(): array
    {
        $notices = $this->json('deploy/notices/components.json');
        $section = null;
        foreach (array_keys($this->map($notices, 'sections')) as $index) {
            if ($this->text($notices, 'sections', (string) $index, 'title') === 'C libraries inside the Linux runtime') {
                $section = $this->map($notices, 'sections', (string) $index);
            }
        }
        self::assertIsArray($section, 'The notices have no section for the Linux runtime.');

        $versions = [];
        foreach (array_keys($this->map($section, 'components')) as $index) {
            $versions[$this->text($section, 'components', (string) $index, 'name')] = $this->text($section, 'components', (string) $index, 'version');
        }

        return $versions;
    }

    /** @return list<string> */
    private function declared(): array
    {
        $composer = $this->json('composer.json');

        return [...$this->extensionNames($this->map($composer, 'require')), ...$this->extensionNames($this->map($composer, 'suggest'))];
    }

    /**
     * @param array<array-key, mixed> $section
     * @return list<string>
     */
    private function extensionNames(array $section): array
    {
        $names = [];
        foreach (array_keys($section) as $package) {
            if (is_string($package) && str_starts_with($package, 'ext-')) {
                $names[] = substr($package, 4);
            }
        }

        return $names;
    }

    /**
     * The value at $path, which must be an array.
     *
     * @param array<array-key, mixed> $document
     * @return array<array-key, mixed>
     */
    private function map(array $document, string ...$path): array
    {
        $value = $this->at($document, array_values($path));
        self::assertIsArray($value, implode('.', $path) . ' is not a JSON object or list.');

        return $value;
    }

    /**
     * The value at $path, which must be a string.
     *
     * @param array<array-key, mixed> $document
     */
    private function text(array $document, string ...$path): string
    {
        $value = $this->at($document, array_values($path));
        self::assertIsString($value, implode('.', $path) . ' is not a string.');

        return $value;
    }

    /**
     * @param array<array-key, mixed> $document
     * @param list<string> $path
     */
    private function at(array $document, array $path): mixed
    {
        $value = $document;
        foreach ($path as $key) {
            self::assertIsArray($value, implode('.', $path));
            self::assertArrayHasKey($key, $value, implode('.', $path));
            $value = $value[$key];
        }

        return $value;
    }

    /** @return array<array-key, mixed> */
    private function json(string $path): array
    {
        $data = json_decode($this->read($path), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }

    private function read(string $path): string
    {
        $content = file_get_contents(dirname(__DIR__, 3) . '/' . $path);
        self::assertIsString($content, $path);

        return $content;
    }
}
