<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use App\Web\About\ProjectCredits;
use App\Web\Presenters\Logo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Holds `THIRD-PARTY-NOTICES.txt` to what the packages bundle.
 *
 * `deploy/notices/build.py` writes the file from composer.lock, Cargo.lock, the FrankenPHP pin
 * and `deploy/notices/components.json`. Most tests here read the inputs and fail when one of them
 * moved without a rebuild: a composer package, a desktop crate, the pinned FrankenPHP or PHP, or a
 * vendored front-end library at a new version. One runs the build's own check, which renders the
 * file from its inputs and compares it with the committed one, so a hand edit of the file fails
 * too. That check needs the Go license cache `collect-go` fetches and cargo, and it is skipped,
 * with the reason, on a machine that lacks either.
 */
final class ThirdPartyNoticesTest extends TestCase
{
    private const string REBUILD = ' Rebuild it with: python deploy/notices/build.py build (deploy/notices/README.md).';

    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private static function read(string $relative): string
    {
        $path = self::root() . '/' . $relative;
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }

    private static function notices(): string
    {
        return self::read(ProjectCredits::NOTICES_FILE);
    }

    /** A heading line of the notices file: a component's name and version alone on a line. */
    private static function assertListed(string $line, string $why): void
    {
        self::assertMatchesRegularExpression('/^\s*' . preg_quote($line, '/') . '$/m', self::notices(), $why . self::REBUILD);
    }

    /**
     * The file and the spec's License tag are what the build writes from its inputs. The Dolby Vision
     * landing wrote dovi_tool's notices into the file by hand, the next build dropped them, and no
     * test had failed, because the others read only the inputs.
     */
    public function testTheFileIsWhatTheBuildWritesFromItsInputs(): void
    {
        $python = new ExecutableFinder()->find('python3') ?? new ExecutableFinder()->find('python');
        if ($python === null || new ExecutableFinder()->find('cargo') === null) {
            self::markTestSkipped('The notices build needs Python and cargo, and this machine lacks one of them.');
        }
        $temp = new Process([$python, '-c', 'import tempfile; print(tempfile.gettempdir())']);
        $temp->run();
        $cache = trim($temp->getOutput()) . DIRECTORY_SEPARATOR . 'tabularr-notices-go.json';
        if (!is_file($cache)) {
            self::markTestSkipped("The notices build reads the Go license texts from {$cache}, which python deploy/notices/build.py collect-go fetches.");
        }

        $check = new Process([$python, self::root() . '/deploy/notices/build.py', 'check'], self::root());
        $check->setTimeout(300);
        $check->run();

        self::assertSame(0, $check->getExitCode(), $check->getOutput() . $check->getErrorOutput());
    }

    /**
     * Mercure's and Vulcain's COPYRIGHT files hold a statement under section 7(b) of the AGPL that
     * asks to be kept in every copy, and Mercure's adds its library exception, so the notices print
     * each file whole, beside the license text the Go modules carry.
     */
    public function testMercureAndVulcainCarryTheirCopyrightFiles(): void
    {
        $modules = self::read('deploy/notices/frankenphp-go-modules.txt');
        foreach (['mercure' => 'Mercure', 'vulcain' => 'Vulcain'] as $project => $name) {
            // The file is the one of the version FrankenPHP links, so a new pin reads it again.
            self::assertSame(1, preg_match('~^github\.com/dunglas/' . $project . '@v(\S+)$~m', $modules, $linked));
            self::assertListed($name . ' ' . ($linked[1] ?? ''), "The notices print {$name}'s COPYRIGHT file of another version than FrankenPHP links. Read it again from proxy.golang.org into deploy/notices/texts/{$project}.COPYRIGHT and set the version in components.json.");
            $file = self::read('deploy/notices/texts/' . $project . '.COPYRIGHT');
            self::assertStringContainsString('must accordingly be preserved in any redistribution of the Program', $file);
            self::assertStringContainsString(rtrim($file, "\n"), self::notices(), "The notices leave out {$project}'s COPYRIGHT file." . self::REBUILD);
        }
    }

    public function testTheFileIsPlainTextWithUnixLineEndings(): void
    {
        $notices = self::notices();

        self::assertStringNotContainsString("\r", $notices);
        self::assertStringEndsWith("\n", $notices);
        self::assertStringStartsWith("Third-party notices for Tabularr\n", $notices);
        self::assertTrue(mb_check_encoding($notices, 'UTF-8'));
    }

    /** Every PHP package the app runs on, at the version composer.lock pins. */
    public function testEveryComposerRuntimePackageIsListedAtItsLockedVersion(): void
    {
        $lock = json_decode(self::read('composer.lock'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($lock);
        self::assertIsArray($lock['packages']);
        self::assertNotEmpty($lock['packages']);
        foreach ($lock['packages'] as $package) {
            self::assertIsArray($package);
            self::assertIsString($package['name']);
            self::assertIsString($package['version']);
            $line = $package['name'] . ' ' . ltrim($package['version'], 'v');
            self::assertListed($line, "$line is in composer.lock and missing from the notices.");
        }
    }

    /** Every crate the desktop window names in Cargo.toml, at the version Cargo.lock resolves. */
    public function testEveryDirectDesktopDependencyIsListedAtItsLockedVersion(): void
    {
        preg_match('/^\[dependencies\]\n(.*?)(?=^\[)/ms', self::read('desktop/Cargo.toml'), $section);
        preg_match_all('/^([a-z0-9_-]+)\s*=/m', $section[1] ?? '', $names);
        self::assertNotEmpty($names[1]);

        preg_match_all('/^\[\[package\]\]\nname = "([^"]+)"\nversion = "([^"]+)"/m', self::read('desktop/Cargo.lock'), $locked, PREG_SET_ORDER);
        $versions = [];
        foreach ($locked as $entry) {
            $versions[$entry[1]][] = $entry[2];
        }
        foreach ($names[1] as $name) {
            self::assertArrayHasKey($name, $versions, "$name is a desktop dependency with no Cargo.lock entry.");
            self::assertListed($name . ' ' . end($versions[$name]), "$name is a desktop dependency missing from the notices.");
        }
    }

    /**
     * Every crate the notices list for the desktop window, at the version Cargo.lock resolves,
     * so a lockfile update that leaves the notices behind fails here and not on release day.
     */
    public function testEveryListedDesktopCrateHasTheVersionCargoLockHolds(): void
    {
        preg_match('/^10\. Rust crates in the desktop window\n=+\n(.*?)^=+\n11\. /ms', self::read('THIRD-PARTY-NOTICES.txt'), $section);
        self::assertArrayHasKey(1, $section, 'The notices have no section 10 for the desktop crates.');
        preg_match_all('/^  ([A-Za-z0-9_.-]+) ([0-9][0-9A-Za-z.+-]*)$/m', $section[1] ?? '', $listed, PREG_SET_ORDER);
        self::assertGreaterThan(100, count($listed), 'The crate lines of section 10 were not read.');

        preg_match_all('/^\[\[package\]\]\nname = "([^"]+)"\nversion = "([^"]+)"/m', self::read('desktop/Cargo.lock'), $locked, PREG_SET_ORDER);
        $versions = [];
        foreach ($locked as $entry) {
            $versions[$entry[1]][] = $entry[2];
        }
        $wrong = [];
        foreach ($listed as [, $name, $version]) {
            if (!in_array($version, $versions[$name] ?? [], true)) {
                $wrong[] = "$name $version (Cargo.lock: " . (implode(', ', $versions[$name] ?? []) ?: 'none') . ')';
            }
        }
        self::assertSame([], $wrong, 'The notices list these crates at a version desktop/Cargo.lock does not hold. Run deploy/notices/build.py.');
    }

    /** The Go module list and the notices both name the FrankenPHP and PHP the packages bundle. */
    public function testTheRuntimeEntriesNameThePinnedFrankenPhpAndPhp(): void
    {
        $pin = json_decode(self::read('deploy/frankenphp.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($pin);
        self::assertIsArray($pin['linux-x86_64']);
        self::assertIsString($pin['version']);
        self::assertIsString($pin['linux-x86_64']['php']);
        $version = $pin['version'];
        $php = $pin['linux-x86_64']['php'];

        self::assertStringContainsString(
            'FrankenPHP ' . $version . ',',
            strtok(self::read('deploy/notices/frankenphp-go-modules.txt'), "\n") ?: '',
            'deploy/notices/frankenphp-go-modules.txt lists the Go modules of another FrankenPHP. Read deploy/notices/README.md.',
        );
        self::assertListed('FrankenPHP ' . $version, 'The notices name another FrankenPHP than deploy/frankenphp.json pins.');
        self::assertListed('PHP ' . $php, 'The notices name another PHP than deploy/frankenphp.json pins.');
        foreach (explode("\n", self::read('deploy/notices/frankenphp-go-modules.txt')) as $module) {
            if ($module !== '' && !str_starts_with($module, '#')) {
                self::assertListed($module, "$module is linked into FrankenPHP and missing from the notices.");
            }
        }
    }

    /**
     * The versions the notices give the vendored front-end libraries, against the version each
     * file states about itself.
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function vendoredLibraryProvider(): array
    {
        return [
            'htmx' => ['web/assets/htmx/htmx.min.js', '/version:"([0-9.]+)"/', 'htmx'],
            'Shaka Player' => ['web/assets/shaka/shaka-player.ui.min.js', '/shaka-player@([0-9.]+)/', 'Shaka Player'],
            'libbitsub' => ['web/assets/js/libbitsub.js', '/libbitsub\.version = "([0-9.]+)"/', 'libbitsub'],
            'Font Awesome' => ['web/assets/fontawesome/css/all.min.css', '/Font Awesome Free ([0-9.]+)/', 'Font Awesome Free'],
        ];
    }

    #[DataProvider('vendoredLibraryProvider')]
    public function testEachVendoredLibraryIsListedAtTheVersionItsFileStates(string $file, string $pattern, string $name): void
    {
        self::assertSame(1, preg_match($pattern, self::read($file), $match), "$file no longer states its version this way.");
        self::assertListed($name . ' ' . $match[1], "$file is $name {$match[1]}, and the notices list another version.");
    }

    /**
     * Every project Settings → About thanks is in the notices, except the media tools, which
     * the notices list as installed rather than shipped.
     */
    public function testEveryThankedProjectHasAnEntry(): void
    {
        $notices = self::notices();
        foreach (ProjectCredits::thanks() as $credit) {
            foreach (preg_split('/,? and |, /', (string) preg_replace('/ fonts$/', '', $credit->name)) ?: [] as $name) {
                self::assertStringContainsString($name, $notices, "Settings → About thanks $name, and the notices do not name it.");
            }
        }
    }

    /** ffmpeg-black-split's MIT notice travels with the port, and the port names its origin. */
    public function testTheBlackSplitPortCarriesItsNoticeAndNamesItsOrigin(): void
    {
        $notices = self::notices();
        self::assertStringContainsString('Copyright (c) 2022-2024 Werner Robitza', $notices);
        self::assertStringContainsString('The above copyright notice and this permission notice shall be included in all copies or substantial portions of the Software.', (string) preg_replace('/\s+/', ' ', $notices));

        foreach (['src/MediaProcessing/Splitting/BlackScreenDetector.php', 'src/MediaProcessing/Splitting/SplitCutFinder.php'] as $port) {
            $source = self::read($port);
            self::assertStringContainsString('ffmpeg-black-split', $source, "$port no longer names the project it ports.");
            self::assertStringContainsString('Werner Robitza', $source, "$port no longer names the author of the code it ports.");
        }
    }

    /** subcleaner's MIT notice travels with the port, and each ported file names its origin. */
    public function testTheSubcleanerPortCarriesItsNoticeAndNamesItsOrigin(): void
    {
        $notices = (string) preg_replace('/\s+/', ' ', self::notices());
        self::assertStringContainsString('Copyright (c) KBlixt, the author of subcleaner', $notices);
        self::assertStringContainsString('https://github.com/KBlixt/subcleaner/discussions/73', $notices);

        foreach (['src/MediaProcessing/Subtitles/Cleaning/SubtitleCleanerRegex.php', 'src/MediaProcessing/Subtitles/Cleaning/SubtitleAdDetector.php', 'src/MediaProcessing/Subtitles/Cleaning/SubtitleRegexCleaner.php', 'src/MediaProcessing/Subtitles/Cleaning/SubtitleCleaner.php'] as $port) {
            $source = self::read($port);
            self::assertStringContainsString('subcleaner', $source, "$port no longer names the project it ports.");
            self::assertStringContainsString('KBlixt', $source, "$port no longer names the author of the code it ports.");
        }
    }

    /** The builder's inputs stay in the repository, and every package leaves them out. */
    public function testThePackagesLeaveTheBuilderBehind(): void
    {
        self::assertStringContainsString('"$APP_STAGE/deploy/notices"', self::read('deploy/linux/stage-payload.sh'));
        self::assertStringContainsString("'notices',", self::read('deploy/windows/installer/build-installer.ps1'));
        self::assertStringContainsString('./deploy/notices \\', self::read('deploy/docker/Dockerfile'));
    }

    /**
     * The sections of `deploy/notices/components.json`, by title.
     *
     * @return array<string, array<mixed>>
     */
    private static function sections(): array
    {
        $data = json_decode(self::read('deploy/notices/components.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertIsArray($data['sections']);
        $sections = [];
        foreach ($data['sections'] as $section) {
            self::assertIsArray($section);
            self::assertIsString($section['title']);
            $sections[$section['title']] = $section;
        }

        return $sections;
    }

    /**
     * The components of one section of `components.json`.
     *
     * @return list<array<mixed>>
     */
    private static function components(string $title): array
    {
        $sections = self::sections();
        self::assertArrayHasKey($title, $sections, "components.json has no section \"$title\".");
        self::assertIsArray($sections[$title]['components']);

        return array_values(array_filter($sections[$title]['components'], 'is_array'));
    }

    /**
     * Every library linked into the static FrankenPHP names the version it ships at and carries
     * its own copyright lines, as a license file of its own or as lines from its source. The macOS
     * runtime is built from the same recipe and links the same libraries, so its section lists none.
     */
    public function testEveryStaticLibraryNamesItsVersionAndItsCopyright(): void
    {
        $libraries = self::components('C libraries inside the Linux runtime');
        self::assertArrayNotHasKey('components', self::sections()['C libraries inside the macOS runtime'] ?? [], 'The macOS runtime\'s section lists libraries of its own, which this test does not read.');
        foreach ($libraries as $library) {
            self::assertIsString($library['name']);
            $name = $library['name'];
            if ($name === 'PHP extensions from PECL') {
                continue;
            }
            self::assertNotEmpty($library['version'] ?? '', "$name gives no version.");
            self::assertIsArray($library['texts']);
            $ownFile = array_filter($library['texts'], static fn(mixed $text): bool => is_array($text) && is_string($text['file'] ?? null) && str_starts_with($text['file'], 'texts/'));
            $exempt = in_array($name, ['SQLite'], true);
            self::assertTrue($ownFile !== [] || !empty($library['copyright']) || $exempt, "$name carries neither its own license file nor its copyright lines.");
        }
    }

    /** README.REDIST.BINS points at license files without printing them, so each has an entry. */
    public function testEveryFileReadmeRedistBinsPointsAtHasAnEntry(): void
    {
        preg_match_all('~ see (ext/\S+)/(?:LICENSE|COPYING)\b~', self::read('deploy/notices/texts/php.README.REDIST.BINS'), $paths);
        self::assertNotEmpty($paths[1]);
        $components = self::read('deploy/notices/components.json');
        foreach ($paths[1] as $directory) {
            self::assertStringContainsString('/tree/php-', $components);
            self::assertMatchesRegularExpression('~/tree/php-[0-9.]+/' . preg_quote($directory, '~') . '"~', $components, "README.REDIST.BINS points at $directory, and no entry prints its license.");
        }
    }

    /**
     * From PHP 8.6 on, PHP and its core, the Zend Engine, are under one BSD 3-Clause license whose
     * copyright lines name both The PHP Group and Zend, so the Zend Engine License of earlier PHPs
     * is gone. The second clause asks a binary to carry the text with those lines.
     */
    public function testThePhpRuntimeCarriesPhpsLicenseForTheZendEngineToo(): void
    {
        $license = self::read('deploy/notices/texts/php.LICENSE');
        self::assertStringContainsString('Zend Technologies Ltd.', $license);
        self::assertStringContainsString('Redistributions in binary form must reproduce the above copyright notice', $license);
        self::assertStringContainsString($license, self::read('THIRD-PARTY-NOTICES.txt'), 'The notices leave out the license of PHP.');
        self::assertFileDoesNotExist(self::root() . '/deploy/notices/texts/php-zend.LICENSE');
        self::assertStringNotContainsString('The Zend Engine License, Version 2.00', self::read('THIRD-PARTY-NOTICES.txt'));
        self::assertDoesNotMatchRegularExpression('/^License:.*\b(?:Zend-2\.0|PHP-3\.01)\b/m', self::read('deploy/rpm/tabularr.spec'), 'The RPM License tag names a license PHP 8.6 no longer carries.');
    }

    /** Every service and site logo names its product and home page in the notices. */
    public function testEveryLogoHasItsOwnerRecorded(): void
    {
        $logos = array_values(array_filter(
            self::components('Tabularr\'s front end'),
            static fn(array $component): bool => ($component['name'] ?? '') === 'Service and site logos',
        ));
        self::assertCount(1, $logos);
        self::assertIsArray($logos[0]['notes']);
        $notes = implode("\n", array_filter($logos[0]['notes'], 'is_string'));
        foreach (Logo::keys() as $key) {
            self::assertMatchesRegularExpression('~(^|\s)' . preg_quote($key, '~') . '\.svg[: ].*https://~m', $notes, "$key.svg has no product and home page in the notices' logo entry.");
            self::assertFileExists(self::root() . "/web/assets/img/logos/$key.svg");
        }
    }

    /** The container image installs the media tools, so the notices carry their licenses. */
    public function testTheImagesMediaToolsAreListed(): void
    {
        self::assertMatchesRegularExpression('/apt-get install[^\n]*\bffmpeg mediainfo mkvtoolnix\b[^\n]*\btesseract-ocr\b/', self::read('deploy/docker/Dockerfile'));
        $names = array_map(static fn(array $tool): mixed => $tool['name'] ?? null, self::components('Media tools in the container image'));
        // dovi_tool is no Debian package, so the image adds its release's static build.
        self::assertMatchesRegularExpression('~github\.com/quietvoid/dovi_tool/releases/download/~', self::read('deploy/docker/Dockerfile'));
        self::assertSame(['FFmpeg', 'MKVToolNix', 'MediaInfo', 'Tesseract', 'dovi_tool'], $names);
    }
}
