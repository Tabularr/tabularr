<?php

declare(strict_types=1);

/**
 * Builds the Linux FrankenPHP runtime from deploy/linux/frankenphp-build.json, inside the builder image,
 * and the macOS one from that recipe with what deploy/macos/frankenphp-build.json changes, on a Mac.
 *
 *   php frankenphp-build.php build --src=/src --work=/work --out=/out
 *   php frankenphp-build.php test --src=/src --work=/work --out=/out
 *   php frankenphp-build.php lock --src=/src --work=/work --out=/out
 *   php frankenphp-build.php plan --src=/src --work=/work --out=/out --platform=macos-aarch64
 *
 * deploy/linux/build-frankenphp.sh runs it in the pinned image, and
 * deploy/macos/build-frankenphp.sh on a Mac. `plan` prepares static-php-cli as a build of that
 * platform does and writes the craft.yml and the cache it would use, and builds nothing, so the
 * macOS half is tried without a Mac. `build` fetches every input by
 * the checksum or commit the recipe pins, refuses one that differs, runs static-php-cli's
 * `craft` offline and checks the binary it made. `lock` resolves the sources afresh, as
 * static-php-cli would, and writes the `sources` block for a reviewed recipe change.
 *
 * The runtime is built for the machine it is built on and is named for it, as
 * frankenphp-linux-x86_64, frankenphp-linux-aarch64, or frankenphp-mac-arm64. The library sources
 * are the same archives on all. Go's toolchain is a binary per machine, so the recipe pins it per
 * platform.
 *
 * The extension list is composer.json's `require` and `suggest`, plus the recipe's
 * build-only extensions, so the runtime carries what the app declares and nothing else. The
 * libraries are the recipe's `libraries` and what the extensions depend on. static-php-cli's
 * suggested libraries stay out, because they brought in curl's IDN and LDAP and their LGPL
 * libraries, which the recipe's `refused_libraries` names.
 */

const RECIPE = 'deploy/linux/frankenphp-build.json';

/** What a macOS build changes in the recipe. */
const MACOS_RECIPE = 'deploy/macos/frankenphp-build.json';

/** The macOS build's platform, as static-php-cli names it. */
const MACOS = 'macos-aarch64';

/** Homebrew's pkgconf, which a macOS build gives static-php-cli as its pkg-config. */
const MACOS_PKG_CONFIG = '/opt/homebrew/bin/pkgconf';

/** The patch that makes PHP's proc_open() use posix_spawn() on glibc 2.28, applied before buildconf. */
const PROC_OPEN_PATCH = 'deploy/linux/php-proc-open-posix-spawn.patch';

/** The patch that has PHP's pcntl pass a signal that lands on a thread running no PHP to the thread whose handler it is. */
const PCNTL_PATCH = 'deploy/linux/php-pcntl-signal-thread.patch';

/** The machines the recipe builds for, as static-php-cli names a platform. */
const PLATFORMS = ['linux-x86_64', 'linux-aarch64', MACOS];

/** Extensions every PHP 8.5 build carries, which composer.json never names. */
const ALWAYS_ON = ['core', 'date', 'hash', 'json', 'lexbor', 'pcre', 'random', 'reflection', 'spl', 'standard', 'uri', 'zend opcache'];

/** The features SQLite's configure builds on request, which 3.45's built by default. */
const SQLITE_CONFIGURE = ['--fts4', '--fts5', '--rtree', '--geopoly'];

/** The compile options the runtime's SQLite must report, the search index's FTS5 among them. */
const SQLITE_OPTIONS = ['ENABLE_COLUMN_METADATA', 'ENABLE_FTS3', 'ENABLE_FTS4', 'ENABLE_FTS5', 'ENABLE_GEOPOLY', 'ENABLE_MATH_FUNCTIONS', 'ENABLE_RTREE', 'THREADSAFE=1'];

function say(string $message): void
{
    fwrite(STDERR, "[frankenphp-build] {$message}\n");
}

function fail(string $message): never
{
    fwrite(STDERR, "[frankenphp-build] error: {$message}\n");
    exit(1);
}

/** The module static-php-cli installs xcaddy from, which the recipe pins by version. */
const XCADDY_MODULE = 'github.com/caddyserver/xcaddy/cmd/xcaddy';

/** The platform this build runs on and builds for, or the one `--platform` plans for. */
function platform(?string $planned = null): string
{
    static $chosen = null;
    $chosen = $planned ?? $chosen;
    $platform = $chosen ?? (PHP_OS_FAMILY === 'Darwin' ? 'macos-' . strtr(php_uname('m'), ['arm64' => 'aarch64']) : 'linux-' . php_uname('m'));
    if (!in_array($platform, PLATFORMS, true)) {
        fail("the recipe builds for " . implode(' and ', PLATFORMS) . ", and this machine is {$platform}");
    }
    return $platform;
}

/** The file the build writes, such as frankenphp-linux-x86_64. */
function outputName(): string
{
    return platform() === MACOS ? 'frankenphp-mac-arm64' : 'frankenphp-' . platform();
}

/**
 * The recipe of one platform, with macOS's changes applied to the one the Linux runtimes use.
 *
 * @return array<string, mixed>
 */
function recipeFor(string $src, string $platform): array
{
    $recipe = readJson("{$src}/" . RECIPE);
    if ($platform !== MACOS) {
        return $recipe;
    }
    $macos = readJson("{$src}/" . MACOS_RECIPE);
    if ($macos['base'] !== RECIPE) {
        fail(MACOS_RECIPE . ' changes another recipe than ' . RECIPE);
    }
    if (!str_contains((string) $macos['go-xcaddy']['url'], "/go{$recipe['sources']['go-xcaddy']['version']}.")) {
        fail(MACOS_RECIPE . ' pins another Go than ' . RECIPE);
    }
    $recipe['sources']['go-xcaddy']['platforms'][MACOS] = $macos['go-xcaddy'];
    $recipe['libraries'] = $macos['libraries'];
    $recipe['refused_libraries'] = [...(array) $recipe['refused_libraries'], ...(array) $macos['refused_libraries']];
    unset($recipe['builder_image']);

    return [...$recipe, 'minimum_macos' => $macos['minimum_macos'], 'archives' => $macos['archives']];
}

/** The files a build of one platform is made from, which its sources archive keeps. */
function recipeFiles(string $platform): array
{
    return $platform === MACOS
        ? [RECIPE, MACOS_RECIPE, 'composer.json', 'deploy/macos/build-frankenphp.sh', 'deploy/macos/check-runtime.php', 'deploy/linux/frankenphp-build.php', PCNTL_PATCH]
        : [RECIPE, 'composer.json', 'deploy/linux/build-frankenphp.sh', 'deploy/linux/frankenphp-build.php', PROC_OPEN_PATCH, PCNTL_PATCH];
}

/** The folder static-php-cli extracts Go into and installs xcaddy in, under the image's package root. */
function goRoot(): string
{
    $root = (string) getenv('PKG_ROOT_PATH');
    if ($root === '') {
        fail('the builder image sets no PKG_ROOT_PATH, so the build cannot tell where static-php-cli puts Go');
    }
    return "{$root}/go-xcaddy";
}

/**
 * The recipe's sources for one platform, each in the shape the build fetches and static-php-cli caches.
 *
 * A source that is a binary per platform, as Go's toolchain is, carries its version once and an
 * entry per platform under `platforms`. The build takes the entry for the machine it runs on.
 *
 * @param array<string, mixed> $recipe
 * @return array<string, array<string, mixed>>
 */
function pinnedSources(array $recipe, string $platform): array
{
    $sources = [];
    foreach ((array) ($recipe['sources'] ?? []) as $name => $pin) {
        if (!isset($pin['platforms'])) {
            $sources[(string) $name] = $pin;
            continue;
        }
        $entry = $pin['platforms'][$platform]
            ?? fail("the recipe pins no {$name} for {$platform}. Run build-frankenphp.sh --lock on a {$platform} machine and add the entry it writes to {$name}'s platforms");
        $sources[(string) $name] = [
            'url' => $entry['url'],
            'version' => $pin['version'],
            'sha256' => $entry['sha256'],
            'spc' => ['source' => null, 'binary' => [$platform => $entry['spc']]],
        ];
    }
    return $sources;
}

/** Runs a command and stops the build when it fails. */
function run(string $command, ?string $cwd = null): void
{
    say('$ ' . $command);
    $process = proc_open($command, [STDIN, STDERR, STDERR], $pipes, $cwd);
    if (!is_resource($process)) {
        fail("could not start: {$command}");
    }
    $status = proc_close($process);
    if ($status !== 0) {
        fail("exit {$status}: {$command}");
    }
}

/** Runs a command and returns what it printed, trimmed. */
function capture(string $command, ?string $cwd = null): string
{
    $process = proc_open($command, [STDIN, ['pipe', 'w'], STDERR], $pipes, $cwd);
    if (!is_resource($process)) {
        fail("could not start: {$command}");
    }
    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $status = proc_close($process);
    if ($status !== 0) {
        fail("exit {$status}: {$command}");
    }
    return trim($output);
}

/** @return array<string, mixed> */
function readJson(string $path): array
{
    $raw = @file_get_contents($path);
    $data = $raw === false ? null : json_decode($raw, true);
    if (!is_array($data)) {
        fail("cannot read {$path} as JSON");
    }
    return $data;
}

function writeJson(string $path, mixed $data): void
{
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    if (file_put_contents($path, $json) === false) {
        fail("cannot write {$path}");
    }
}

/**
 * Downloads the file to $path unless one with $sha256 is already there, and refuses any other bytes.
 *
 * Each mirror is tried in turn when a download fails, because the checksum pins the bytes
 * wherever they come from. GNU's own server drops connections for minutes at a time.
 *
 * @param list<string> $mirrors
 */
function fetch(string $url, string $path, string $sha256, array $mirrors = []): void
{
    if (is_file($path) && hash_file('sha256', $path) === $sha256) {
        return;
    }
    foreach ([$url, ...$mirrors] as $candidate) {
        $status = 0;
        $output = [];
        exec(sprintf('curl -fsSL --retry 3 --connect-timeout 30 -o %s %s 2>&1', escapeshellarg($path . '.part'), escapeshellarg($candidate)), $output, $status);
        if ($status !== 0) {
            say("{$candidate} failed: " . implode(' ', $output));
            continue;
        }
        $actual = hash_file('sha256', $path . '.part');
        if ($actual !== $sha256) {
            @unlink($path . '.part');
            fail("{$candidate} has sha256 {$actual}, and the recipe pins {$sha256}");
        }
        rename($path . '.part', $path);
        return;
    }
    @unlink($path . '.part');
    fail("no address served {$path}: " . implode(', ', [$url, ...$mirrors]));
}

/**
 * Other addresses that serve the same file, for a source on GNU's own server.
 *
 * @return list<string>
 */
function mirrorsOf(string $url): array
{
    return str_starts_with($url, 'https://ftp.gnu.org/gnu/')
        ? ['https://ftpmirror.gnu.org/' . substr($url, strlen('https://ftp.gnu.org/gnu/'))]
        : [];
}

/** Clones $repository into $dir, or reuses it, and checks out $commit. */
function checkout(string $repository, string $commit, string $dir): void
{
    if (!is_dir($dir . '/.git')) {
        run(sprintf('git clone --quiet %s %s', escapeshellarg($repository), escapeshellarg($dir)));
    }
    $have = trim((string) shell_exec(sprintf('git -C %s rev-parse --verify --quiet %s^{commit}', escapeshellarg($dir), escapeshellarg($commit))));
    if ($have !== $commit) {
        run(sprintf('git -C %s fetch --quiet origin', escapeshellarg($dir)));
    }
    run(sprintf('git -C %s checkout --quiet --force %s', escapeshellarg($dir), escapeshellarg($commit)));
    run(sprintf('git -C %s clean --quiet -fdx', escapeshellarg($dir)));
    $head = capture(sprintf('git -C %s rev-parse HEAD', escapeshellarg($dir)));
    if ($head !== $commit) {
        fail("{$dir} is at {$head}, and the recipe pins {$commit}");
    }
}

/**
 * The extensions the runtime is built with, as static-php-cli names them.
 *
 * @param array<string, mixed> $composer
 * @param array<string, mixed> $recipe
 * @return list<string>
 */
function extensionList(array $composer, array $recipe): array
{
    $names = [];
    foreach (['require', 'suggest'] as $section) {
        foreach (array_keys((array) ($composer[$section] ?? [])) as $package) {
            if (is_string($package) && str_starts_with($package, 'ext-')) {
                $names[] = strtolower(substr($package, 4));
            }
        }
    }
    foreach (array_keys((array) ($recipe['build_only_extensions'] ?? [])) as $name) {
        $names[] = (string) $name;
    }
    $names = array_values(array_unique($names));
    sort($names);
    if (count($names) < 15) {
        fail('composer.json declares fewer than 15 extensions, which is fewer than the app is known to use');
    }
    return $names;
}

/**
 * Stops the build when a library the recipe refuses is named as a library or a source.
 *
 * @param array<string, mixed> $recipe
 * @param list<string> $resolved the libraries a build would use, by static-php-cli's names
 */
function refuseLibraries(array $recipe, array $resolved): void
{
    $refused = array_keys((array) ($recipe['refused_libraries'] ?? []));
    $named = array_values(array_intersect($refused, $resolved));
    if ($named !== []) {
        fail('the build would link ' . implode(', ', $named) . ', which the recipe refuses: ' . implode(' ', array_map(
            static fn(string $name): string => "{$name}: {$recipe['refused_libraries'][$name]}",
            $named,
        )));
    }
}

/** @param array<string, mixed> $recipe */
function craftYaml(array $recipe, string $extensions, string $frankenphpDir, bool $download): string
{
    $modules = implode(' ', array_map(static fn(string $module): string => "--with {$module}", (array) $recipe['caddy_modules']));
    $libraries = implode(',', (array) $recipe['libraries']);
    $phpMinor = implode('.', array_slice(explode('.', (string) $recipe['php']), 0, 2));
    // static-php-cli's own SQLite is 3.45.2 from 2024, so a lock run resolves the recipe's instead.
    $sqlite = (string) ($recipe['sources']['sqlite']['url'] ?? fail('the recipe pins no SQLite source'));
    $downloadFlag = $download ? 'true' : 'false';
    return <<<YAML
        php-version: "{$phpMinor}"
        extensions: "{$extensions}"
        packages: "{$libraries}"
        sapi: "frankenphp"
        clean-build: true
        build-options:
          enable-zts: true
          with-config-file-path: "/etc/frankenphp"
          with-config-file-scan-dir: "/etc/frankenphp/php.d"
          no-strip: false
          with-upx-pack: false
          with-frankenphp-app: ""
          with-suggests: false
        download-options:
          parallel: 10
          retry: 5
          custom-local: ["frankenphp:{$frankenphpDir}"]
          custom-url: ["php-src:https://www.php.net/distributions/php-{$recipe['php']}.tar.xz", "sqlite:{$sqlite}"]
        extra-env:
          SPC_CMD_VAR_FRANKENPHP_XCADDY_MODULES: "{$modules}"
          SPC_CMD_VAR_FRANKENPHP_GO_BUILD_FLAGS: "-trimpath"
          EXTENSION_DIR: "/usr/lib/frankenphp/modules"
          OPENSSLDIR: "/etc/ssl"
        craft-options:
          doctor: false
          download: {$downloadFlag}

        YAML;
}

/**
 * Prepares static-php-cli, FrankenPHP's source and the environment craft runs in.
 *
 * @param array<string, mixed> $recipe
 */
function prepare(array $recipe, string $src, string $work): void
{
    checkout((string) $recipe['frankenphp']['repository'], (string) $recipe['frankenphp']['commit'], "{$work}/frankenphp");
    checkout((string) $recipe['static_php_cli']['repository'], (string) $recipe['static_php_cli']['commit'], "{$work}/static-php-cli");
    fetch((string) $recipe['composer']['url'], "{$work}/composer.phar", (string) $recipe['composer']['sha256']);
    run(sprintf('php %s install --no-dev --no-interaction --quiet --working-dir=%s', escapeshellarg("{$work}/composer.phar"), escapeshellarg("{$work}/static-php-cli")));

    // static-php-cli hands FrankenPHP's checkout to xcaddy without a version, and xcaddy then
    // labels the module with the newest release on the Go proxy, which changes the binary on
    // the day a new release appears. Naming the pinned version keeps the label, and the bytes.
    $target = "{$work}/static-php-cli/src/Package/Target/php/frankenphp.php";
    $version = (string) $recipe['frankenphp']['version'];
    $source = (string) file_get_contents($target);
    $patched = str_replace(
        ['"--with github.com/dunglas/frankenphp={$source_dir} "', '"--with github.com/dunglas/frankenphp/caddy={$source_dir}/caddy {$xcaddy_modules}"'],
        ["\"--with github.com/dunglas/frankenphp@v{$version}={\$source_dir} \"", "\"--with github.com/dunglas/frankenphp/caddy@v{$version}={\$source_dir}/caddy {\$xcaddy_modules}\""],
        $source,
        $count,
    );
    if ($count !== 2 || file_put_contents($target, $patched) === false) {
        fail("{$target} no longer names FrankenPHP's module the way this build patches. Read how it calls xcaddy and update the patch");
    }

    // SQLite's configure is autosetup since 3.48. It refuses static-php-cli's --with-pic and
    // --enable-pic, and compiles the library with -fPIC without them. It also leaves FTS4,
    // FTS5, R*Tree and Geopoly out unless asked, which 3.45's configure built by default and
    // the search index needs, so the build asks for them. Its sqlite3 shell links without the
    // pthread, dl and math libraries static-php-cli passes in LIBS, so only the library is built.
    $target = "{$work}/static-php-cli/src/Package/Library/sqlite.php";
    $source = (string) file_get_contents($target);
    $patched = str_replace(
        ['->configure()', '->make();'],
        [
            "->removeConfigureArgs('--with-pic', '--enable-pic')->configure('" . implode("', '", SQLITE_CONFIGURE) . "')",
            "->make('libsqlite3.a', 'install-lib install-headers install-pc');",
        ],
        $source,
        $count,
    );
    if ($count !== 2 || file_put_contents($target, $patched) === false) {
        fail("{$target} no longer runs SQLite's configure the way this build patches. Read how it builds the library and update the patch");
    }

    // static-php-cli installs xcaddy from its master branch once it has extracted Go, so a build
    // on another day could use another xcaddy. The recipe's version replaces master, and the Go
    // checksum database holds that version to one content.
    $target = "{$work}/static-php-cli/src/Package/Artifact/go_xcaddy.php";
    $source = (string) file_get_contents($target);
    $patched = str_replace(XCADDY_MODULE . '@master', XCADDY_MODULE . '@' . $recipe['xcaddy']['version'], $source, $count);
    if ($count !== 1 || file_put_contents($target, $patched) === false) {
        fail("{$target} no longer installs xcaddy from master. Read how it installs xcaddy and update the patch");
    }

    // static-php-cli applies these patches to php-src before buildconf. PHP's pcntl reads the
    // globals of the PHP thread in its signal handler, and a FrankenPHP runtime has Go threads
    // that take SIGINT and SIGTERM, where the handler crashed the process, so the pcntl patch has
    // it pass such a signal to the PHP thread, on Linux and macOS. On Linux, PHP's proc_open()
    // also starts a child with posix_spawn() only where configure finds
    // posix_spawn_file_actions_addchdir_np(), which glibc has from 2.29. Against the image's 2.28
    // it falls back to fork(), which copies the runtime's page tables for every child and costs
    // about 2.4 ms more per start on the arm64 server. It also hands a script with no #! line to
    // /bin/sh, where posix_spawn() refuses it. The proc_open() patch takes posix_spawn() on glibc
    // and looks the chdir action up when the process runs.
    $phpPatches = platform() === MACOS ? [PCNTL_PATCH] : [PROC_OPEN_PATCH, PCNTL_PATCH];
    $target = "{$work}/static-php-cli/src/Package/Target/php/unix.php";
    $source = (string) file_get_contents($target);
    $hook = '';
    foreach ($phpPatches as $phpPatch) {
        $hook .= "        SourcePatcher::patchFile(" . var_export("{$src}/{$phpPatch}", true) . ", \$package->getSourceDir());\n";
    }
    $patched = str_replace("SourcePatcher::patchPhpSrc();\n", "SourcePatcher::patchPhpSrc();\n" . $hook, $source, $count);
    if ($count !== 1 || file_put_contents($target, $patched) === false) {
        fail("{$target} no longer patches php-src before buildconf the way this build hooks in. Read patchBeforeBuildconf and update the hook");
    }

    if (platform() === MACOS) {
        prepareMacos($recipe, $work);

        return;
    }

    // The builder image carries a Go and an xcaddy where static-php-cli extracts the recipe's Go,
    // and static-php-cli keeps them when its checksum of the Go archive matches. They go, so the
    // runtime builds with the recipe's Go archive and the recipe's xcaddy, whatever the image holds.
    run(sprintf('rm -rf %s', escapeshellarg(goRoot())));
    setCommonEnvironment($recipe, $work);

    // The values build-static.sh sets for its glibc flavor.
    putenv('SPC_TARGET=');
    putenv('SPC_TOOLCHAIN=StaticPHP\\Toolchain\\GccNativeToolchain');
    // The image's GCC keeps its libstdc++ here, newer than the system's, and ICU runs a tool it
    // has just compiled while it builds.
    putenv('LD_LIBRARY_PATH=/opt/gcc/lib64');
    // ICU is C++, and the linker takes the shared libstdc++ over the archive when it finds the
    // shared one's selector. That binary needs a libstdc++ from GCC 16, which no distribution
    // ships, so the selector goes and the runtime links the archive, as upstream's release does.
    // The container is thrown away after the build.
    $selector = capture('g++ -print-file-name=libstdc++.so');
    if (str_starts_with($selector, '/') && (is_link($selector) || is_file($selector))) {
        unlink($selector);
    }
    // PHP records the build host's uname, which differs between rigs.
    putenv('PHP_UNAME=Linux');
    // RHEL keeps its CA bundle elsewhere, and the runtime is built with OPENSSLDIR=/etc/ssl.
    if (!file_exists('/etc/ssl/cert.pem')) {
        @symlink('../pki/tls/cert.pem', '/etc/ssl/cert.pem');
    }
}

/**
 * The versions xcaddy resolves, and the time compilers stamp `__DATE__` and `__TIME__` from, so two
 * builds of one recipe agree.
 *
 * @param array<string, mixed> $recipe
 */
function setCommonEnvironment(array $recipe, string $work): void
{
    putenv('FRANKENPHP_VERSION=' . $recipe['frankenphp']['version']);
    putenv('CADDY_VERSION=' . $recipe['caddy']);
    putenv('GOTOOLCHAIN=local');
    putenv('SOURCE_DATE_EPOCH=' . capture(sprintf('git -C %s log -1 --format=%%ct', escapeshellarg("{$work}/frankenphp"))));
}

/**
 * The environment of a macOS build.
 *
 * macOS has `posix_spawn_file_actions_addchdir_np()` since 10.15, and PHP picks it by the deployment
 * target, so the Linux patch of `proc_open()` has nothing to do here.
 *
 * @param array<string, mixed> $recipe
 */
function prepareMacos(array $recipe, string $work): void
{
    putenv("PKG_ROOT_PATH={$work}/build/pkgroot");
    // Go leaves its module cache under the package root read-only, so a second build makes it
    // writable before it can remove it.
    run(sprintf('if [ -d %1$s ]; then chmod -R u+w %1$s; fi; rm -rf %1$s', escapeshellarg("{$work}/build/pkgroot")));
    // static-php-cli looks for pkg-config only in its own package root, where the builder image keeps
    // one on Linux, and its tool package would download a prebuilt one by no pin. Homebrew's pkgconf,
    // which build-frankenphp.sh requires, takes its place, and PKG_CONFIG_LIBDIR below keeps it to the
    // libraries this build made.
    if (!is_executable(MACOS_PKG_CONFIG)) {
        fail('Homebrew\'s pkgconf is not at ' . MACOS_PKG_CONFIG . ', so static-php-cli finds no pkg-config');
    }
    if (!mkdir("{$work}/build/pkgroot/bin", 0o755, true) || !symlink(MACOS_PKG_CONFIG, "{$work}/build/pkgroot/bin/pkg-config")) {
        fail("cannot link pkgconf into {$work}/build/pkgroot/bin");
    }
    setCommonEnvironment($recipe, $work);
    // static-php-cli's own default is macOS 12.
    putenv('MACOSX_DEPLOYMENT_TARGET=' . $recipe['minimum_macos']);
    // Only what this build made is found, so no Homebrew library is linked.
    putenv("PKG_CONFIG_LIBDIR={$work}/build/buildroot/lib/pkgconfig");
    // ar and ranlib stamp no time into an archive.
    putenv('ZERO_AR_DATE=1');
    putenv('PHP_UNAME=Darwin');
    // A call of a function newer than the stated minimum stops the compiler, so a CMake check that
    // asks for one finds none. The flags are static-php-cli's own for macOS, with that one added.
    $ini = parse_ini_file("{$work}/static-php-cli/config/env.ini", true, INI_SCANNER_RAW);
    $flags = is_array($ini) ? (string) ($ini['macos']['SPC_DEFAULT_CFLAGS'] ?? '') : '';
    if (!str_contains($flags, '--target=${MAC_ARCH}-apple-darwin')) {
        fail('static-php-cli\'s config/env.ini no longer gives macOS its compiler flags the way this build reads them');
    }
    putenv('SPC_DEFAULT_CFLAGS=' . str_replace('${MAC_ARCH}', 'arm64', $flags) . ' -Werror=unguarded-availability-new');
    // configure only asks whether the SDK links a function, with a declaration of its own, and the
    // SDK of macOS 15.4 and later links these.
    foreach (['strchrnul', 'secure_getenv', 'memset_explicit', 'posix_spawn_file_actions_addchdir'] as $function) {
        putenv("ac_cv_func_{$function}=no");
    }
}

/**
 * Stops a macOS build that made a library the recipe does not name, before it is delivered.
 *
 * @param array<string, mixed> $recipe
 */
function verifyArchives(array $recipe, string $buildDir): void
{
    $made = array_map('basename', glob("{$buildDir}/buildroot/lib/*.a") ?: []);
    $unknown = array_values(array_diff($made, array_keys((array) $recipe['archives'])));
    if (count($made) < 20 || $unknown !== []) {
        fail('the build made ' . count($made) . ' libraries, and ' . MACOS_RECIPE . ' does not name ' . ($unknown === [] ? 'so few' : implode(', ', $unknown)) . '. Read the license of each before it joins `archives`');
    }
    say('the libraries are ' . implode(', ', $made));
}

/** Stops a macOS build that calls a function the stated minimum lacks with no check in front of it. */
function verifyAvailability(string $buildDir): void
{
    // The compiler's own output, about 5 MB. A log that is not there says nothing about the calls.
    if ((int) @filesize("{$buildDir}/log/spc.shell.log") < 1_000_000) {
        fail("{$buildDir}/log/spc.shell.log holds no build, so the calls of newer functions cannot be read");
    }
    $log = (string) shell_exec(sprintf('grep -rhoE %s %s | sort -u', escapeshellarg("'[a-zA-Z0-9_]+' is only available on macOS [0-9.]+ or newer"), escapeshellarg("{$buildDir}/log")));
    if (trim($log) !== '') {
        fail("code in the runtime calls functions the stated minimum lacks:\n{$log}Switch each off in prepareMacos(), or build with the Xcode of that macOS");
    }
    say('no call of a function newer than the stated minimum');
}

/**
 * Runs static-php-cli's craft in the work folder and returns the binary it made.
 *
 * @param array<string, mixed> $recipe
 * @param list<string> $extensions
 */
function craft(array $recipe, array $extensions, string $work, bool $download): string
{
    $buildDir = "{$work}/build";
    foreach (['buildroot', 'source', 'log'] as $stale) {
        run(sprintf('rm -rf %s', escapeshellarg("{$buildDir}/{$stale}")));
    }
    @mkdir($buildDir, 0o755, true);
    if (file_put_contents("{$buildDir}/craft.yml", craftYaml($recipe, implode(',', $extensions), "{$work}/frankenphp", $download)) === false) {
        fail("could not write {$buildDir}/craft.yml");
    }
    run(sprintf('%s craft craft.yml', escapeshellarg("{$work}/static-php-cli/bin/spc")), $buildDir);

    $binary = "{$buildDir}/buildroot/bin/frankenphp";
    if (!is_file($binary)) {
        fail("static-php-cli reported success, and {$binary} is not there");
    }
    if (platform() === MACOS) {
        verifyArchives($recipe, $buildDir);
        verifyAvailability($buildDir);
    }
    verify($binary, $extensions, $recipe);
    verifyToolchain($binary, $recipe, $download);
    return $binary;
}

/**
 * Refuses a build whose xcaddy is not the recipe's, or whose binary another Go compiled.
 *
 * A lock run takes the newest Go, so only a build holds the binary to the recipe's Go.
 *
 * @param array<string, mixed> $recipe
 */
function verifyToolchain(string $binary, array $recipe, bool $lock): void
{
    $go = goRoot() . '/bin/go';
    $version = (string) $recipe['xcaddy']['version'];
    $xcaddy = capture(sprintf('%s version -m %s', escapeshellarg($go), escapeshellarg(goRoot() . '/bin/xcaddy')));
    if (!in_array("\tmod\tgithub.com/caddyserver/xcaddy\t{$version}\t{$recipe['xcaddy']['sum']}", explode("\n", $xcaddy), true)) {
        fail("the build's xcaddy is not the recipe's {$version} with {$recipe['xcaddy']['sum']}: {$xcaddy}");
    }
    $compiled = capture(sprintf('%s version %s', escapeshellarg($go), escapeshellarg($binary)));
    $pinned = 'go' . $recipe['sources']['go-xcaddy']['version'];
    if (!$lock && !str_ends_with($compiled, ": {$pinned}")) {
        fail("the binary reports \"{$compiled}\", and the recipe pins {$pinned}");
    }
    say("xcaddy {$version}, and the binary compiled by " . substr($compiled, strrpos($compiled, ' ') + 1));
}

/**
 * Copies the binary to the output folder with a record of what it is.
 *
 * @param list<string> $extensions
 */
function deliver(string $binary, array $extensions, string $out, string $recipeSha256, string $name): void
{
    @mkdir($out, 0o755, true);
    $target = "{$out}/{$name}";
    copy($binary, $target);
    chmod($target, 0o755);
    writeJson("{$target}.build.json", [
        'sha256' => hash_file('sha256', $target),
        'size' => filesize($target),
        'recipe_sha256' => $recipeSha256,
        'extensions' => $extensions,
        'version' => capture(sprintf('%s version', escapeshellarg($target))),
    ]);
    say("built {$target} (" . filesize($target) . ' bytes)');
}

/**
 * Builds offline from the sources the recipe pins.
 *
 * A test build adds the recipe's `test_extensions`, which PHPUnit needs and the app does not,
 * and is named with a `-test` suffix. It runs the test suite on the runtime and never ships.
 *
 * @param array<string, mixed> $recipe
 * @param array<string, mixed> $composer
 */
function build(array $recipe, array $composer, string $src, string $work, string $out, string $recipeSha256, bool $test = false): void
{
    $extensions = extensionList($composer, $recipe);
    if ($test) {
        $extensions = array_values(array_unique([...$extensions, ...array_map('strval', (array) ($recipe['test_extensions'] ?? []))]));
        sort($extensions);
    }
    say('extensions: ' . implode(',', $extensions));
    $sources = pinnedSources($recipe, platform());
    prepare($recipe, $src, $work);

    fetchSources($recipe, $sources, $work);

    deliver(craft($recipe, $extensions, $work, false), $extensions, $out, $recipeSha256, outputName() . ($test ? '-test' : ''));
    if (!$test) {
        keepSources($recipe, $sources, $src, $work, $out, outputName());
    }
}

/**
 * Fetches every source by its pin and writes the cache static-php-cli then builds offline from.
 *
 * @param array<string, mixed> $recipe
 * @param array<string, array<string, mixed>> $sources
 */
function fetchSources(array $recipe, array $sources, string $work): void
{
    if ($sources === []) {
        fail('the recipe pins no sources. Run `build-frankenphp.sh --lock` and commit the block it writes');
    }
    refuseLibraries($recipe, [...array_map('strval', array_keys($sources)), ...array_map('strval', (array) $recipe['libraries'])]);
    $downloads = "{$work}/build/downloads";
    @mkdir($downloads, 0o755, true);
    $cache = [];
    foreach ($sources as $name => $source) {
        $entry = $source['spc'];
        $lock = $entry['source'] ?? reset($entry['binary']);
        if (($lock['cache_type'] ?? '') === 'git') {
            checkout((string) $source['url'], (string) $source['commit'], "{$downloads}/{$lock['dirname']}");
        } elseif (($lock['cache_type'] ?? '') === 'archive') {
            fetch((string) $source['url'], "{$downloads}/{$lock['filename']}", (string) $source['sha256'], array_map('strval', (array) ($source['mirrors'] ?? [])));
        }
        $cache[$name] = $entry;
    }
    $cache['frankenphp'] = localSource($work);
    writeJson("{$downloads}/.cache.json", $cache);
}

/**
 * Does everything a build does before static-php-cli runs, and writes the craft.yml it would run.
 *
 * @param array<string, mixed> $recipe
 * @param array<string, mixed> $composer
 */
function plan(array $recipe, array $composer, string $src, string $work, string $out): void
{
    $extensions = extensionList($composer, $recipe);
    $sources = pinnedSources($recipe, platform());
    prepare($recipe, $src, $work);
    fetchSources($recipe, $sources, $work);
    file_put_contents("{$out}/craft.yml", craftYaml($recipe, implode(',', $extensions), "{$work}/frankenphp", false));
    writeJson("{$out}/plan.json", [
        'platform' => platform(),
        'output' => outputName(),
        'extensions' => $extensions,
        'sources' => array_keys($sources),
        'environment' => array_filter(getenv(), static fn(string $name): bool => preg_match('/^(MACOSX_|ZERO_AR|PKG_|SPC_|PHP_UNAME|ac_cv_|GOTOOLCHAIN|FRANKENPHP_|CADDY_|SOURCE_DATE)/', $name) === 1, ARRAY_FILTER_USE_KEY),
    ]);
    keepSources($recipe, $sources, $src, $work, $out, outputName());
    say("planned a build for " . platform() . " in {$out}");
}

/**
 * Builds with static-php-cli resolving the sources, and writes the `sources` block it used.
 *
 * static-php-cli keeps what it already downloaded in the work folder's build/downloads, so
 * emptying that folder first resolves every source anew. The block names each source by a URL
 * proved to serve the same bytes, and its checksum, or by a git commit. It goes into the recipe
 * in a reviewed change, and `build` then fetches exactly these. A binary such as Go's toolchain
 * is written for this machine's platform alone, and its entry joins the other platform's in the
 * recipe. static-php-cli takes the newest Go, so both platforms' entries name one version only
 * when the two lock runs see the same newest release.
 *
 * @param array<string, mixed> $recipe
 * @param array<string, mixed> $composer
 */
function lock(array $recipe, array $composer, string $src, string $work, string $out, string $recipeSha256): void
{
    $extensions = extensionList($composer, $recipe);
    refuseLibraries($recipe, array_map('strval', (array) $recipe['libraries']));
    prepare($recipe, $src, $work);
    $binary = craft($recipe, $extensions, $work, true);

    $downloads = "{$work}/build/downloads";
    $cache = readJson("{$downloads}/.cache.json");
    ksort($cache);
    refuseLibraries($recipe, array_map('strval', array_keys($cache)));
    $sources = [];
    foreach ($cache as $name => $entry) {
        $lockEntry = $entry['source'] ?? (is_array($entry['binary'] ?? null) ? reset($entry['binary']) : null);
        if ($name === 'frankenphp' || !is_array($lockEntry)) {
            continue;
        }
        $lockEntry['time'] = 0;
        if ($entry['source'] === null) {
            $sha256 = (string) hash_file('sha256', "{$downloads}/{$lockEntry['filename']}");
            $sources[$name] = [
                'version' => archiveVersion($name, (string) $lockEntry['filename'], (string) ($lockEntry['version'] ?? '')),
                'platforms' => [(string) $lockEntry['platform'] => [
                    'url' => provenUrl($name, $lockEntry, $sha256, "{$work}/url-check"),
                    'sha256' => $sha256,
                    'spc' => $lockEntry,
                ]],
            ];
            continue;
        }
        $entry['source'] = $lockEntry;
        if ($lockEntry['cache_type'] === 'git') {
            $sources[$name] = [
                'url' => $lockEntry['config']['url'],
                'commit' => capture(sprintf('git -C %s rev-parse HEAD', escapeshellarg("{$downloads}/{$lockEntry['dirname']}"))),
                'spc' => $entry,
            ];
            continue;
        }
        $sha256 = (string) hash_file('sha256', "{$downloads}/{$lockEntry['filename']}");
        $url = provenUrl($name, $lockEntry, $sha256, "{$work}/url-check");
        $sources[$name] = [
            'url' => $url,
            'version' => archiveVersion($name, (string) $lockEntry['filename'], (string) ($lockEntry['version'] ?? '')),
            ...(mirrorsOf($url) === [] ? [] : ['mirrors' => mirrorsOf($url)]),
            'sha256' => $sha256,
            'spc' => $entry,
        ];
    }
    writeJson("{$out}/sources.lock.json", $sources);
    say("wrote {$out}/sources.lock.json with " . count($sources) . ' sources. Put it in the recipe as `sources`.');
    deliver($binary, $extensions, $out, $recipeSha256, outputName());
}

/**
 * The upstream version an archive carries, as dotted numbers, for the reviewer to check.
 *
 * The file name answers for most archives. Its source's own name comes off first, so the 2 of
 * bzip2-1.0.8 is not read as part of the version. SQLite spells 3.53.4 as 3530400, and a GitHub
 * tag tarball such as freetype's falls back to static-php-cli's tag, VER-2-15-0.
 */
function archiveVersion(string $name, string $filename, string $tag): string
{
    if (preg_match('/^sqlite-autoconf-(\d)(\d{2})(\d{2})\d{2}\./', $filename, $matches) === 1) {
        return sprintf('%d.%d.%d', $matches[1], $matches[2], $matches[3]);
    }
    if (str_starts_with($filename, "{$name}-")) {
        $filename = substr($filename, strlen($name) + 1);
    }
    if (preg_match('/(\d+(?:[._-]\d+)*[._]\d+)/', $filename, $matches) === 1) {
        return str_replace('_', '.', $matches[1]);
    }
    $version = strtr((string) preg_replace('/^\D+/', '', $tag), '-_', '..');
    if ($version === '') {
        fail("no version in {$name}'s file name {$filename} or its tag {$tag}");
    }

    return $version;
}

/**
 * Writes every source the runtime is built from into one tar beside it.
 *
 * The runtime links LGPL libraries statically, so whoever receives it must be able to build it
 * again with a changed library. The tar holds each archive as fetched, each git source as
 * `git archive` of its pinned commit, static-php-cli and FrankenPHP the same way, the recipe,
 * composer.json and both build scripts, and `SOURCES.json`, which names each source's version,
 * URL and SHA-256. Go's toolchain is the one for this platform. A release publishes the tar
 * beside the binary. Two builds give the same bytes.
 *
 * @param array<string, mixed> $recipe
 * @param array<string, array<string, mixed>> $sources the recipe's sources for this platform
 */
function keepSources(array $recipe, array $sources, string $src, string $work, string $out, string $name): void
{
    $folder = "{$name}-sources";
    $staging = "{$work}/sources-tar";
    run(sprintf('rm -rf %s', escapeshellarg($staging)));
    @mkdir("{$staging}/{$folder}/archives", 0o755, true);
    @mkdir("{$staging}/{$folder}/recipe/deploy/linux", 0o755, true);
    if (platform() === MACOS) {
        @mkdir("{$staging}/{$folder}/recipe/deploy/macos", 0o755, true);
    }
    $downloads = "{$work}/build/downloads";
    $time = (string) getenv('SOURCE_DATE_EPOCH');
    $listing = [];
    $gitArchive = static function (string $label, string $dir, string $commit) use ($staging, $folder): string {
        $file = "{$label}-" . substr($commit, 0, 12) . '.tar.gz';
        run(sprintf(
            'git -C %s archive --format=tar.gz --prefix=%s %s -o %s',
            escapeshellarg($dir),
            escapeshellarg("{$label}/"),
            escapeshellarg($commit),
            escapeshellarg("{$staging}/{$folder}/archives/{$file}"),
        ));

        return $file;
    };

    foreach ($sources as $source => $pin) {
        $entry = $pin['spc']['source'] ?? reset($pin['spc']['binary']);
        if (($entry['cache_type'] ?? '') === 'git') {
            $file = $gitArchive((string) $source, "{$downloads}/{$entry['dirname']}", (string) $pin['commit']);
            $listing[$source] = ['commit' => $pin['commit'], 'url' => $pin['url'], 'file' => "archives/{$file}"];
            continue;
        }
        $file = (string) $entry['filename'];
        copy("{$downloads}/{$file}", "{$staging}/{$folder}/archives/{$file}");
        $listing[$source] = ['version' => $pin['version'], 'url' => $pin['url'], 'sha256' => $pin['sha256'], 'file' => "archives/{$file}"];
    }
    foreach (['frankenphp' => "{$work}/frankenphp", 'static-php-cli' => "{$work}/static-php-cli"] as $source => $dir) {
        $key = $source === 'frankenphp' ? 'frankenphp' : 'static_php_cli';
        $commit = (string) $recipe[$key]['commit'];
        $listing[$source] = ['commit' => $commit, 'url' => $recipe[$key]['repository'], 'file' => 'archives/' . $gitArchive($source, $dir, $commit)];
    }
    foreach ($listing as $source => $item) {
        $listing[$source]['file_sha256'] = hash_file('sha256', "{$staging}/{$folder}/{$item['file']}");
    }
    ksort($listing);
    writeJson("{$staging}/{$folder}/SOURCES.json", [...(isset($recipe['builder_image']) ? ['builder_image' => $recipe['builder_image']] : []), 'sources' => $listing]);
    foreach (recipeFiles(platform()) as $file) {
        copy("{$src}/{$file}", "{$staging}/{$folder}/recipe/{$file}");
    }

    $tar = "{$out}/{$folder}.tar";
    // macOS's own tar sorts nothing, so a Mac uses Homebrew's GNU tar.
    run((PHP_OS_FAMILY === 'Darwin' ? 'gtar' : 'tar') . sprintf(
        ' --sort=name --mtime=@%s --owner=0 --group=0 --numeric-owner --mode=u+rw,go+r,go-w -cf %s -C %s %s',
        escapeshellarg($time),
        escapeshellarg($tar),
        escapeshellarg($staging),
        escapeshellarg($folder),
    ));
    run(sprintf('rm -rf %s', escapeshellarg($staging)));
    say("kept the sources in {$tar} (" . filesize($tar) . ' bytes)');
}

/** @return array<string, mixed> the cache entry for FrankenPHP's own checked-out source */
function localSource(string $work): array
{
    return ['source' => [
        'lock_type' => 'source', 'cache_type' => 'local', 'dirname' => "{$work}/frankenphp", 'extract' => null,
        'hash' => null, 'time' => 0, 'version' => null, 'config' => ['dirname' => "{$work}/frankenphp"],
        'downloader' => 'StaticPHP\\Artifact\\Downloader\\Type\\LocalDir',
    ], 'binary' => []];
}

/**
 * Refuses a binary of another PHP, FrankenPHP or SQLite version, or with an extension the list does not name.
 *
 * @param list<string> $extensions
 * @param array<string, mixed> $recipe
 */
function verify(string $binary, array $extensions, array $recipe): void
{
    $version = capture(sprintf('%s version', escapeshellarg($binary)));
    $expected = "FrankenPHP v{$recipe['frankenphp']['version']} PHP {$recipe['php']} ";
    if (!str_starts_with($version, $expected)) {
        fail("the binary reports \"{$version}\", and the recipe asks for \"{$expected}...\"");
    }
    $probe = tempnam(sys_get_temp_dir(), 'probe') . '.php';
    file_put_contents($probe, '<?php echo json_encode(array_map("strtolower", get_loaded_extensions()));');
    $loaded = json_decode(capture(sprintf('%s php-cli %s', escapeshellarg($binary), escapeshellarg($probe))), true);
    unlink($probe);
    if (!is_array($loaded)) {
        fail('the binary did not list its extensions');
    }
    $allowed = [...ALWAYS_ON, ...$extensions, 'frankenphp-cli'];
    $extra = array_values(array_diff($loaded, $allowed));
    $missing = array_values(array_diff($extensions, $loaded));
    if ($missing !== []) {
        fail('the binary lacks ' . implode(', ', $missing));
    }
    if ($extra !== []) {
        fail('the binary carries extensions the list does not name: ' . implode(', ', $extra));
    }
    say('the binary carries exactly: ' . implode(', ', $loaded));

    // curl reports IDN, Kerberos, LDAP, and SSH from the libraries it was built with, so a library
    // that came back through another route still shows here.
    $probe = tempnam(sys_get_temp_dir(), 'probe') . '.php';
    file_put_contents($probe, '<?php $v = curl_version(); echo json_encode(["idn" => ($v["features"] & CURL_VERSION_IDN) !== 0, "gssapi" => ($v["features"] & CURL_VERSION_GSSAPI) !== 0, "kerberos" => ($v["features"] & CURL_VERSION_KERBEROS5) !== 0, "spnego" => ($v["features"] & CURL_VERSION_SPNEGO) !== 0, "protocols" => $v["protocols"]]);');
    $curl = json_decode(capture(sprintf('%s php-cli %s', escapeshellarg($binary), escapeshellarg($probe))), true);
    unlink($probe);
    if (!is_array($curl) || !is_array($curl['protocols'] ?? null)) {
        fail('the binary did not report its curl features');
    }
    $refusedProtocols = array_values(array_intersect(['ldap', 'ldaps', 'scp', 'sftp'], $curl['protocols']));
    $refusedFeatures = array_keys(array_filter(['IDN' => $curl['idn'] ?? null, 'GSS-API' => $curl['gssapi'] ?? null, 'Kerberos' => $curl['kerberos'] ?? null, 'SPNEGO' => $curl['spnego'] ?? null], static fn($on): bool => $on !== false));
    if ($refusedFeatures !== [] || $refusedProtocols !== []) {
        fail('the curl inside the binary has ' . implode(' and ', [...$refusedFeatures, ...$refusedProtocols]) . ', which the recipe refuses');
    }
    say('curl speaks ' . implode(', ', $curl['protocols']) . ', without IDN, GSS-API, Kerberos, and SPNEGO');

    verifySqlite($binary, (string) $recipe['sources']['sqlite']['version'], SQLITE_OPTIONS);

    // posix_spawn() reports a program that is not there to proc_open() itself, and fork() starts
    // a child that exits 127, so the answer tells which one the binary uses.
    $probe = tempnam(sys_get_temp_dir(), 'probe') . '.php';
    file_put_contents($probe, '<?php echo json_encode(@proc_open(["/nonexistent/tabularr-spawn-probe"], [], $pipes) === false);');
    $spawned = json_decode(capture(sprintf('%s php-cli %s', escapeshellarg($binary), escapeshellarg($probe))), true);
    unlink($probe);
    if ($spawned !== true) {
        fail("the binary's proc_open() starts children with fork()" . (platform() === MACOS ? '' : ', so ' . PROC_OPEN_PATCH . ' did not take'));
    }
    say('proc_open() starts children with posix_spawn()');

    // The two callers that pass a working directory (LaneSupervisor, ScriptProcess) need
    // posix_spawn_file_actions_addchdir_np(), which this builder's glibc 2.28 lacks. The patch falls back to fork() for that one spawn rather than failing it, so
    // this proves the fallback runs the child in the requested directory rather than skipping
    // it or landing in the wrong one.
    // macOS keeps its temporary folder behind a link, which pwd reads through.
    $cwdTarget = realpath(sys_get_temp_dir()) . '/tabularr-spawn-cwd-probe';
    if (!is_dir($cwdTarget) && !mkdir($cwdTarget) && !is_dir($cwdTarget)) {
        fail("could not create {$cwdTarget} to probe a spawn's working directory");
    }
    $probe = tempnam(sys_get_temp_dir(), 'probe') . '.php';
    file_put_contents($probe, '<?php '
        . '$p = proc_open(["pwd"], [1 => ["pipe", "w"]], $pipes, ' . var_export($cwdTarget, true) . ', null, ["bypass_shell" => true]);'
        . ' $out = stream_get_contents($pipes[1]); fclose($pipes[1]); $status = proc_close($p);'
        . ' echo json_encode(["cwd" => trim($out), "status" => $status]);');
    $cwdResult = json_decode(capture(sprintf('%s php-cli %s', escapeshellarg($binary), escapeshellarg($probe))), true);
    unlink($probe);
    rmdir($cwdTarget);
    if (!is_array($cwdResult) || $cwdResult['status'] !== 0 || $cwdResult['cwd'] !== $cwdTarget) {
        fail('a spawn asking for a working directory did not run in it: ' . json_encode($cwdResult));
    }
    say("a spawn asking for a working directory runs in it ({$cwdTarget})");
}

/**
 * Refuses a binary whose SQLite3 and PDO SQLite are not SQLite `$version` with every compile option
 * in `$options`, or cannot make the trigram FTS5 table the Media table's search reads.
 *
 * static-php-cli's own SQLite is older, so a build that lost the recipe's source shows here, as
 * does one whose configure left out a feature the app's schema uses. SQLite added the trigram
 * tokenizer to FTS5 in 3.34, and no compile option names it, so the probe makes such a table with
 * each driver, as the schema step V299FileNameSearchIndex does, and a runtime without it never
 * ships to fail at that step of its first start.
 *
 * @param list<string> $options
 */
function verifySqlite(string $binary, string $version, array $options): void
{
    $probe = tempnam(sys_get_temp_dir(), 'probe') . '.php';
    file_put_contents($probe, <<<'PHP'
        <?php
        function made(callable $make) { try { $make(); return null; } catch (Throwable $e) { return $e->getMessage(); } }
        $trigram = "CREATE VIRTUAL TABLE probe_names USING fts5(name, tokenize='trigram', detail=full)";
        $db = new SQLite3(":memory:");
        $db->enableExceptions(true);
        $rows = $db->query("PRAGMA compile_options");
        $options = [];
        while (($row = $rows->fetchArray(SQLITE3_NUM)) !== false) { $options[] = $row[0]; }
        $pdo = new PDO("sqlite::memory:", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        echo json_encode([
            "sqlite3" => SQLite3::version()["versionString"],
            "pdo" => $pdo->query("SELECT sqlite_version()")->fetchColumn(),
            "options" => $options,
            "trigram" => ["SQLite3" => made(function () use ($db, $trigram) { $db->exec($trigram); }), "PDO" => made(function () use ($pdo, $trigram) { $pdo->exec($trigram); })],
        ]);
        PHP);
    $sqlite = json_decode(capture(sprintf('%s php-cli %s', escapeshellarg($binary), escapeshellarg($probe))), true);
    unlink($probe);
    if (!is_array($sqlite) || !is_array($sqlite['options'] ?? null) || !is_array($sqlite['trigram'] ?? null)) {
        fail('the binary did not report its SQLite');
    }
    if ($sqlite['sqlite3'] !== $version || $sqlite['pdo'] !== $version) {
        fail("the binary's SQLite3 reports SQLite {$sqlite['sqlite3']} and its PDO {$sqlite['pdo']}, and the recipe pins {$version}");
    }
    $lacking = array_values(array_diff($options, $sqlite['options']));
    if ($lacking !== []) {
        fail('the binary\'s SQLite is built without ' . implode(', ', $lacking));
    }
    $refused = array_filter($sqlite['trigram'], static fn($error): bool => $error !== null);
    if ($refused !== []) {
        fail('the binary\'s SQLite cannot make a trigram FTS5 table, which the search of file names needs: '
            . implode('; ', array_map(static fn(string $driver, $error): string => "{$driver} says {$error}", array_keys($refused), $refused)));
    }
    say("SQLite {$version} with " . implode(', ', $sqlite['options']) . ', and a trigram FTS5 table made through SQLite3 and PDO');
}

/**
 * The URL a cached archive came from, proved by downloading it again and comparing checksums.
 *
 * static-php-cli records how it found a source rather than the URL it fetched, so each way it
 * downloads one names its candidates here, and the first that serves the same bytes is kept.
 *
 * @param array<string, mixed> $entry
 */
function provenUrl(string $name, array $entry, string $sha256, string $checkDir): string
{
    $config = (array) $entry['config'];
    $filename = (string) $entry['filename'];
    $version = (string) ($entry['version'] ?? '');
    $type = $config['type'] ?? null;
    $candidates = match (true) {
        isset($config['url']) && $type === null, $type === 'url' => [(string) $config['url']],
        $type === 'filelist' => [rtrim((string) $config['url'], '/') . '/' . $filename],
        $type === 'ghrel' => ["https://github.com/{$config['repo']}/releases/download/{$version}/{$filename}"],
        $type === 'ghtar', $type === 'ghtagtar' => array_values(array_filter([
            "https://codeload.github.com/{$config['repo']}/legacy.tar.gz/refs/tags/{$version}",
            preg_match('/-g([0-9a-f]{7,40})\.tar\.gz$/', $filename, $matches) === 1
                ? "https://codeload.github.com/{$config['repo']}/legacy.tar.gz/{$matches[1]}" : null,
            "https://api.github.com/repos/{$config['repo']}/tarball/refs/tags/{$version}",
        ])),
        default => fail("no URL rule for a {$type} download of {$name} ({$filename})"),
    };
    @mkdir($checkDir, 0o755, true);
    $check = "{$checkDir}/{$filename}";
    foreach ($candidates as $url) {
        @unlink($check);
        $status = 0;
        $output = [];
        exec(sprintf('curl -fsSL --retry 5 -o %s %s 2>&1', escapeshellarg($check), escapeshellarg($url)), $output, $status);
        if ($status === 0 && hash_file('sha256', $check) === $sha256) {
            unlink($check);
            return $url;
        }
    }
    fail("no URL serves the file static-php-cli downloaded for {$name}: " . implode(', ', $candidates));
}

$options = [];
foreach (array_slice($argv, 2) as $argument) {
    if (preg_match('/^--(src|work|out|platform)=(.+)$/', $argument, $matches) === 1) {
        $options[$matches[1]] = rtrim($matches[2], '/');
    }
}
$command = $argv[1] ?? '';
$planned = $command === 'plan' ? $options['platform'] ?? null : null;
if (!in_array($command, ['build', 'test', 'lock', 'plan'], true) || !isset($options['src'], $options['work'], $options['out']) || isset($options['platform']) !== ($command === 'plan')) {
    fail('usage: frankenphp-build.php build|test|lock|plan --src=<repository> --work=<dir> --out=<dir>, and --platform=<platform> with plan');
}
$recipe = recipeFor($options['src'], platform($planned));
$composer = readJson("{$options['src']}/composer.json");
$recipeSha256 = (string) hash_file('sha256', "{$options['src']}/" . (platform() === MACOS ? MACOS_RECIPE : RECIPE));
if ($command === 'lock' && platform() === MACOS) {
    fail('a macOS build takes its sources from ' . RECIPE . ', so a lock runs on Linux');
}
match ($command) {
    'lock' => lock($recipe, $composer, $options['src'], $options['work'], $options['out'], $recipeSha256),
    'plan' => plan($recipe, $composer, $options['src'], $options['work'], $options['out']),
    default => build($recipe, $composer, $options['src'], $options['work'], $options['out'], $recipeSha256, $command === 'test'),
};
