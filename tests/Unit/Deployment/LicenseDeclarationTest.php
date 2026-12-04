<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use App\Core\AppVersion;
use PHPUnit\Framework\TestCase;
use Site\View\LicenseText;

/**
 * One license, declared in six vocabularies that cannot see each other.
 *
 * A packaging manifest states its license as a string nothing validates against the file
 * next to it. The failure mode is a package that ships GPL code while telling apt, dnf or a
 * software center something else, and nothing reports it: the build succeeds, the package
 * installs, and the declaration is only ever read by a person or a license scanner. So the
 * agreement is asserted here instead.
 *
 * The SPDX identifier is {@see AppVersion::LICENSE_SPDX} everywhere except
 * `deploy/debian/copyright`, whose format predates SPDX and spells the same license
 * `AGPL-3.0+`, and the RPM spec, whose License tag names it first and then every other
 * license of the files the package ships.
 */
final class LicenseDeclarationTest extends TestCase
{
    private const string SPDX = AppVersion::LICENSE_SPDX;

    /** The first line of the verbatim license text, and the reason a stub cannot pass. */
    private const string AGPL_TITLE = 'GNU AFFERO GENERAL PUBLIC LICENSE';

    private const string COPYRIGHT_LINE = 'Copyright (C) ' . AppVersion::COPYRIGHT_YEARS . ' ' . AppVersion::AUTHOR;

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private function read(string $relative): string
    {
        $path = $this->root() . '/' . $relative;
        self::assertFileExists($path, "$relative has moved; this gate is now checking nothing.");

        return (string) file_get_contents($path);
    }

    /**
 * The license text itself, not a pointer to one. A `LICENSE` naming the license without
 * carrying it is what AGPL section 4 requires a distributor not to do.
 */
    public function testTheRepositoryCarriesTheVerbatimAgplText(): void
    {
        $license = $this->read('LICENSE');

        self::assertStringContainsString(self::AGPL_TITLE, strtok($license, "\n") ?: '');
        self::assertStringContainsString('Version 3, 19 November 2007', $license);
        // The full text is 661 lines. A summary or a pointer would be far shorter.
        self::assertGreaterThan(30000, strlen($license), 'LICENSE is too short to be the full AGPL-3.0 text.');
        self::assertStringContainsString('13. Remote Network Interaction; Use with the GNU General Public License.', $license);
        self::assertStringContainsString('15. Disclaimer of Warranty.', $license);
    }

    /**
     * NOTICE carries the copyright line, the grant and the three section 7 terms. A fork is
     * bound to keep what this file says, so a term that drops out stops binding anyone.
     */
    public function testTheNoticeCarriesTheCopyrightAndTheSectionSevenTerms(): void
    {
        $notice = $this->read('NOTICE');

        self::assertStringContainsString(self::COPYRIGHT_LINE, $notice);
        self::assertStringContainsString('GNU Affero General Public License as published by the Free', $notice);
        self::assertStringContainsString('either version 3 of the License, or (at your option) any', $notice);
        foreach (['section 7(b)', 'section 7(c)', 'section 7(e)'] as $term) {
            self::assertStringContainsString($term, $notice, "NOTICE no longer states the $term term.");
        }
        self::assertStringContainsString('Settings → Status', $notice);
        self::assertStringContainsString(AppVersion::WEBSITE . '/brand', $notice);
    }

    /**
     * README, the download page, and the release post's template say the same of the license, the
     * warranty, and backups.
     */
    public function testTheNoWarrantyTextIsTheSameEverywhere(): void
    {
        foreach (['README.md', 'docs/VERSIONING.md'] as $file) {
            $text = (string) preg_replace('/\s+/', ' ', $this->read($file));
            foreach (LicenseText::PARAGRAPHS as $paragraph) {
                self::assertStringContainsString($paragraph, $text, "$file no longer says what the download page says.");
            }
        }
        self::assertStringContainsString('foreach (LicenseText::PARAGRAPHS as', $this->read('site/templates/download.php'));
        self::assertStringContainsString('main(\'/download#license\')', $this->read('site/templates/layout.php'));
        self::assertStringContainsString('no warranty', LicenseText::PARAGRAPHS[0]);
        self::assertStringContainsString('Keep backups', LicenseText::PARAGRAPHS[1]);
    }

    /** README and the Debian copyright name the same author and years as NOTICE. */
    public function testEveryCopyrightLineNamesTheSameAuthor(): void
    {
        self::assertStringContainsString(self::COPYRIGHT_LINE, $this->read('README.md'));
        self::assertStringContainsString('Copyright: ' . self::COPYRIGHT_LINE . ' <', $this->read('deploy/debian/copyright'));
    }

    /**
 * @return array<string, array{0: string, 1: string}>
 */
    public static function declarationProvider(): array
    {
        return [
            'composer.json' => ['composer.json', '"license": "' . self::SPDX . '"'],
            'package.json' => ['package.json', '"license": "' . self::SPDX . '"'],
            'desktop/Cargo.toml' => ['desktop/Cargo.toml', 'license = "' . self::SPDX . '"'],
            'rpm spec' => ['deploy/rpm/tabularr.spec', 'License:        ' . self::SPDX . ' AND '],
            'arch PKGBUILD' => ['deploy/arch/PKGBUILD', "license=('" . self::SPDX . "')"],
            'appstream metainfo' => [
                'deploy/linux/com.tabularr.tabularr.metainfo.xml',
                '<project_license>' . self::SPDX . '</project_license>',
            ],
            'debian copyright' => ['deploy/debian/copyright', 'License: AGPL-3.0+ with additional terms'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('declarationProvider')]
    public function testEveryPackagingManifestDeclaresTheSameLicense(string $file, string $declaration): void
    {
        self::assertStringContainsString(
            $declaration,
            $this->read($file),
            "$file no longer declares the project license as $declaration.",
        );
    }

    /**
     * The Debian copyright carries the grant and the full AGPL text. Debian systems ship no
     * copy under /usr/share/common-licenses, so policy wants the text in the file itself.
     */
    public function testTheDebianCopyrightCarriesTheFullAgplText(): void
    {
        $copyright = $this->read('deploy/debian/copyright');

        self::assertStringContainsString('GNU Affero General Public License as published by the Free', $copyright);
        self::assertStringNotContainsString('/usr/share/common-licenses/GPL-3', $copyright);
        self::assertStringNotContainsString('proprietary', $copyright);
        self::assertStringNotContainsString('All rights reserved', $copyright);

        $marker = "\nLicense: AGPL-3.0+\n";
        $start = strpos($copyright, $marker);
        self::assertNotFalse($start, 'deploy/debian/copyright has no stand-alone AGPL-3.0+ paragraph.');
        $paragraph = substr($copyright, $start + strlen($marker));
        $lines = array_map(
            static fn(string $line): string => $line === ' .' ? '' : substr($line, 1),
            explode("\n", rtrim($paragraph, "\n")),
        );
        self::assertSame(rtrim($this->read('LICENSE'), "\n"), implode("\n", $lines), 'The AGPL text in deploy/debian/copyright differs from LICENSE.');
    }

    /**
     * Each file the notices list as data the app reads carries its own license in the Debian
     * copyright, so `Files: *` does not declare it AGPL.
     */
    public function testEveryDataFileHasItsOwnDebianCopyrightStanza(): void
    {
        $notices = json_decode($this->read('deploy/notices/components.json'), true);
        self::assertIsArray($notices);
        $sections = array_values(array_filter(
            is_array($notices['sections'] ?? null) ? $notices['sections'] : [],
            static fn(mixed $section): bool => is_array($section) && ($section['title'] ?? '') === 'Data Tabularr reads',
        ));
        self::assertCount(1, $sections, 'components.json has no "Data Tabularr reads" section.');
        $components = is_array($sections[0]['components'] ?? null) ? $sections[0]['components'] : [];
        self::assertNotSame([], $components);

        $copyright = $this->read('deploy/debian/copyright');
        foreach ($components as $component) {
            self::assertIsArray($component);
            $where = $component['where'] ?? null;
            $license = $component['license'] ?? null;
            self::assertIsString($where);
            self::assertIsString($license);
            $stanza = sprintf("Files: opt/tabularr/%s/*\nCopyright: ", dirname($where));
            $start = strpos($copyright, $stanza);
            self::assertNotFalse($start, "deploy/debian/copyright has no stanza for $where.");
            self::assertMatchesRegularExpression(
                '/\A[^\n]*\n[^\n]*\nLicense: ' . preg_quote($license, '/') . '\n/',
                substr($copyright, $start),
                "The stanza for $where names another license.",
            );
        }
    }

    /**
     * The RPM's License tag is Tabularr's license and then every license the notices give for
     * the sections the RPM carries, sorted, so a new license in a shipped file reaches the tag.
     */
    public function testTheRpmLicenseTagNamesEveryLicenseOfTheShippedFiles(): void
    {
        if (preg_match('/^License:[ \t]+(.+)$/m', $this->read('deploy/rpm/tabularr.spec'), $tag) !== 1) {
            self::fail('deploy/rpm/tabularr.spec has no License tag.');
        }
        $terms = explode(' AND ', $tag[1]);
        self::assertSame(self::SPDX, array_shift($terms), 'The RPM License tag no longer names Tabularr\'s license first.');

        self::assertSame($this->rpmLicenses(), $terms, 'The RPM License tag differs from the notices. Rebuild it with: python deploy/notices/build.py build');
    }

    /**
     * The code PHP 8.6.0 bundles under licenses of its own, keyed by its heading in
     * README.REDIST.BINS or by its path, with the extension that compiles it and its licenses.
     * `core` is PHP's own engine, which every build compiles.
     */
    private const array PHP_PARTS = [
        'libmagic (ext/fileinfo)' => ['fileinfo', ['BSD-2-Clause']],
        'libmbfl (ext/mbstring)' => ['mbstring', ['LGPL-2.1-or-later']],
        'pcre2lib (ext/pcre)' => ['pcre', ['BSD-3-Clause WITH PCRE2-exception']],
        'ext/standard crypt' => ['standard', ['BSD-3-Clause']],
        "ext/standard crypt's blowfish implementation" => ['standard', ['LicenseRef-Fedora-Public-Domain']],
        'ext/standard/rand' => ['standard', ['BSD-3-Clause']],
        'ext/standard/scanf' => ['standard', ['TCL']],
        'ext/standard/strnatcmp.c' => ['standard', ['Zlib']],
        'ext/standard/uuencode' => ['standard', ['BSD-4-Clause-UC']],
        'main/snprintf.c' => ['core', ['ISC', 'Apache-1.0']],
        'main/strlcat' => ['core', ['BSD-3-Clause']],
        'main/strlcpy' => ['core', ['BSD-3-Clause']],
        'libgd (ext/gd)' => ['gd', ['GD']],
        'ext/phar portions of tar implementations' => ['phar', ['BSD-2-Clause']],
        'ext/phar/zip.c portion extracted from libzip' => ['phar', ['BSD-3-Clause']],
        'libbcmath (ext/bcmath)' => ['bcmath', ['LGPL-2.1-or-later']],
        'ext/mbstring/ucgendat portions' => ['mbstring', ['OLDAP-2.8']],
        'avifinfo (ext/standard/libavifinfo)' => ['standard', ['BSD-2-Clause']],
        'xxHash (ext/hash/xxhash)' => ['hash', ['BSD-2-Clause']],
        'Lexbor (ext/lexbor/lexbor)' => ['lexbor', ['Apache-2.0']],
        'Portions of libcperciva' => ['hash', ['BSD-2-Clause']],
        'uriparser (ext/uri/uriparser)' => ['uri', ['BSD-3-Clause']],
        'Zend/' => ['core', ['BSD-3-Clause']],
        'Zend/asm' => ['core', ['BSL-1.0']],
        'Zend/zend_strtod.c' => ['core', ['dtoa']],
        'Zend/zend_sort.c' => ['core', ['MIT']],
        'ext/date/lib' => ['date', ['MIT']],
        'ext/hash/sha3' => ['hash', ['CC0-1.0', 'Brian-Gladman-3-Clause']],
        'ext/opcache/jit/ir' => ['opcache', ['MIT']],
        'ext/opcache/jit/ir/dynasm' => ['opcache', ['MIT']],
        'ext/opcache, its Adler-32' => ['opcache', ['Zlib']],
        'ext/standard/base64.c' => ['standard', ['BSD-2-Clause']],
        'ext/gd/libgd/ftraster' => ['gd', ['FTL']],
        'ext/gd/libgd/gd_path_arc.c' => ['gd', ['MPL-1.1']],
        'ext/gd/libgd/gd_nnquant.c' => ['gd', ['LicenseRef-NeuQuant']],
        'ext/gd/libgd/gd_qoi.h' => ['gd', ['MIT']],
    ];

    /**
     * The extensions of the Linux runtime whose PHP 8.6.0 source was read for bundled code, each
     * part of which {@see PHP_PARTS} lists. The rest of each is PHP's own.
     */
    private const array PHP_EXTENSIONS_READ = [
        'core', 'ctype', 'curl', 'date', 'ffi', 'filter', 'gd', 'hash', 'iconv', 'intl', 'json', 'lexbor', 'mbstring', 'opcache', 'openssl',
        'pcntl', 'pcre', 'pdo', 'pdo_sqlite', 'phar', 'posix', 'random', 'reflection', 'session', 'sockets', 'spl', 'sqlite3', 'standard', 'tokenizer', 'uri', 'zlib',
    ];

    /**
     * An extension that joins or leaves the runtime fails here until its source is read, whatever
     * its license, because a license the tag already names still owes its own notice.
     */
    public function testEveryExtensionOfTheLinuxRuntimeWasReadForLicenses(): void
    {
        $built = $this->linuxRuntimeExtensions();
        sort($built);

        self::assertSame(self::PHP_EXTENSIONS_READ, $built, 'Read the bundled code of each extension that joined, list its parts in PHP_PARTS, components.json and PHP\'s spdx, and then list the extension in PHP_EXTENSIONS_READ. deploy/notices/README.md has the steps.');
        $record = json_decode($this->read('deploy/linux/frankenphp-build.json'), true);
        self::assertIsArray($record);
        self::assertSame('8.6.0', $record['php'] ?? null, 'PHP_EXTENSIONS_READ was read from another PHP. Read its source again.');
    }

    /** Each bundled part README.REDIST.BINS leaves out carries its own entry in the notices. */
    public function testThePhpPartsReadmeRedistBinsLeavesOutHaveNotices(): void
    {
        $notices = $this->read('THIRD-PARTY-NOTICES.txt');
        foreach (['Dmitry Stogov', 'Mike Pall', 'Alfred Klomp', 'Nick Galbreath', 'Michael Rushton'] as $holder) {
            self::assertTrue(str_contains($notices, $holder), "The notices no longer name $holder.");
        }
    }

    /**
     * The .rpm's runtime is built with the extensions composer.json declares and the build-only
     * ones its recipe adds, so every part of PHP those extensions compile reaches the tag.
     */
    public function testTheRpmLicenseTagNamesEveryPhpPartTheLinuxRuntimeCompiles(): void
    {
        $readme = $this->read('deploy/notices/texts/php.README.REDIST.BINS');
        preg_match_all('/^ ?\d+\. (.+)$/m', strstr($readme, "\n\n", true) ?: '', $headings);
        self::assertNotSame([], $headings[1]);
        foreach ($headings[1] as $heading) {
            $known = array_filter(array_keys(self::PHP_PARTS), static fn(string $part): bool => str_starts_with($heading, $part));
            self::assertNotSame([], $known, "README.REDIST.BINS lists \"$heading\", which this test does not map to an extension and a license.");
        }

        if (preg_match('/^License:[ \t]+(.+)$/m', $this->read('deploy/rpm/tabularr.spec'), $tag) !== 1) {
            self::fail('deploy/rpm/tabularr.spec has no License tag.');
        }
        $terms = explode(' AND ', $tag[1]);
        $built = $this->linuxRuntimeExtensions();
        foreach (self::PHP_PARTS as $part => [$extension, $licenses]) {
            if (!in_array($extension, $built, true)) {
                continue;
            }
            foreach ($licenses as $license) {
                self::assertContains($license, $terms, "The Linux runtime compiles $part through $extension, and the RPM License tag leaves out its $license.");
            }
        }
    }

    /**
     * SPDX has no id for crypt_blowfish's dedication, so the tag names it as Fedora names
     * public-domain code, and the notices print the notice that id stands for.
     */
    public function testThePublicDomainLicenseRefCarriesCryptBlowfishsNotice(): void
    {
        $notice = $this->read('deploy/notices/texts/php-crypt_blowfish.NOTICE');
        self::assertStringContainsString('Solar Designer', $notice);
        self::assertStringContainsString('placed in the public', $notice);
        $notices = $this->read('THIRD-PARTY-NOTICES.txt');
        if (preg_match("/^crypt_blowfish, inside PHP's standard library[^\\n]*\\n-{80}\\nLicense: LicenseRef-Fedora-Public-Domain,/m", $notices, $entry, PREG_OFFSET_CAPTURE) !== 1) {
            self::fail('The notices have no crypt_blowfish entry under LicenseRef-Fedora-Public-Domain.');
        }
        self::assertStringContainsString(rtrim($notice, "\n"), substr($notices, $entry[0][1]), 'The crypt_blowfish entry no longer prints its notice.');
        self::assertStringContainsString(' AND LicenseRef-Fedora-Public-Domain AND ', $this->read('deploy/rpm/tabularr.spec'));
    }

    /**
     * The PHP extensions in the Linux runtime: composer.json's required and suggested ones,
     * the recipe's build-only ones and those its build script says PHP always compiles.
     *
     * @return list<string>
     */
    private function linuxRuntimeExtensions(): array
    {
        $composer = json_decode($this->read('composer.json'), true);
        $recipe = json_decode($this->read('deploy/linux/frankenphp-build.json'), true);
        self::assertIsArray($composer);
        self::assertIsArray($recipe);
        $declared = [
            ...array_keys(is_array($composer['require'] ?? null) ? $composer['require'] : []),
            ...array_keys(is_array($composer['suggest'] ?? null) ? $composer['suggest'] : []),
        ];
        if (preg_match("/^const ALWAYS_ON = \\[([^\\]]+)\\];$/m", $this->read('deploy/linux/frankenphp-build.php'), $always) !== 1) {
            self::fail('deploy/linux/frankenphp-build.php no longer lists ALWAYS_ON.');
        }
        preg_match_all("/'([^']+)'/", $always[1], $names);
        // The build script names each as php-cli lists it, and OPcache is the one listed by another name.
        $extensions = array_map(static fn(string $name): string => $name === 'zend opcache' ? 'opcache' : $name, $names[1]);
        foreach ($declared as $package) {
            if (is_string($package) && str_starts_with($package, 'ext-')) {
                $extensions[] = strtolower(substr($package, 4));
            }
        }
        foreach (array_keys(is_array($recipe['build_only_extensions'] ?? null) ? $recipe['build_only_extensions'] : []) as $extension) {
            $extensions[] = strtolower((string) $extension);
        }

        return array_values(array_unique($extensions));
    }

    /**
     * The licenses of the notice sections whose `rpm` is true, without Tabularr's, sorted.
     *
     * @return list<string>
     */
    private function rpmLicenses(): array
    {
        $notices = json_decode($this->read('deploy/notices/components.json'), true);
        self::assertIsArray($notices);
        $sections = is_array($notices['sections'] ?? null) ? $notices['sections'] : [];
        $text = $this->read('THIRD-PARTY-NOTICES.txt');
        $ids = [];
        foreach ($sections as $section) {
            self::assertIsArray($section);
            if (($section['rpm'] ?? false) !== true) {
                continue;
            }
            $generated = $section['generated'] ?? null;
            if ($generated === 'composer') {
                $lock = json_decode($this->read('composer.lock'), true);
                self::assertIsArray($lock);
                foreach (is_array($lock['packages'] ?? null) ? $lock['packages'] : [] as $package) {
                    self::assertIsArray($package);
                    $licenses = is_array($package['license'] ?? null) ? $package['license'] : [];
                    $ids[] = self::preferred(array_values(array_filter($licenses, is_string(...))));
                }
            } elseif ($generated !== null) {
                // A Go module or a crate group prints its licenses under its names. A Go group
                // counts only when the Linux runtime the .rpm carries links one of its modules.
                self::assertIsString($section['title'] ?? null);
                $linked = $generated === 'go' ? $this->moduleList('deploy/notices/frankenphp-go-modules-linux.txt') : null;
                preg_match_all('/under this text:\n((?:  [^\n]+\n)+)License: ([^\n]+)$/m', $this->noticeSection($text, $section['title']), $groups, PREG_SET_ORDER);
                self::assertNotSame([], $groups, "The notices print no license for the groups of {$section['title']}.");
                foreach ($groups as $group) {
                    $names = array_map(trim(...), explode("\n", trim($group[1], "\n")));
                    if ($linked === null || array_intersect($names, $linked) !== []) {
                        array_push($ids, ...explode(' AND ', $group[2]));
                    }
                }
            }
            foreach (is_array($section['components'] ?? null) ? $section['components'] : [] as $component) {
                self::assertIsArray($component);
                if (($component['rpm'] ?? true) === false) {
                    continue;
                }
                $license = $component['license'] ?? '';
                self::assertIsString($license);
                $spdx = $component['spdx'] ?? explode(',', $license)[0];
                self::assertIsString($spdx);
                array_push($ids, ...array_filter(explode(' AND ', $spdx), static fn(string $id): bool => trim($id) !== ''));
            }
        }

        foreach ($ids as $id) {
            self::assertMatchesRegularExpression('/\A[A-Za-z0-9.+-]+( WITH [A-Za-z0-9.+-]+)?\z/', $id, "\"$id\" is not an SPDX license id.");
        }
        $ids = array_values(array_diff(array_unique($ids), [self::SPDX]));
        usort($ids, strcasecmp(...));

        return $ids;
    }

    /**
     * The license a package offered under a choice is taken under, as the notices choose it.
     *
     * @param list<string> $licenses
     */
    private static function preferred(array $licenses): string
    {
        // The order of PREFERRED in deploy/notices/build.py.
        foreach (['MIT', 'Apache-2.0', 'BSD-3-Clause', 'BSD-2-Clause', 'ISC', 'Zlib', 'Unlicense', '0BSD', 'MIT-0', 'CC0-1.0', 'BSL-1.0', 'Unicode-3.0', 'MPL-2.0'] as $preferred) {
            if (in_array($preferred, $licenses, true)) {
                return $preferred;
            }
        }
        self::assertNotSame([], $licenses, 'A composer package names no license.');

        return $licenses[0];
    }

    /**
     * The text of one numbered section of THIRD-PARTY-NOTICES.txt, up to the next heading.
     *
     * A license text can hold a rule line of its own, so the end is the next heading's rule,
     * title and rule, not the next rule.
     */
    /**
     * The `module@version` lines of a Go module list under deploy/notices/.
     *
     * @return list<string>
     */
    private function moduleList(string $relative): array
    {
        $modules = [];
        foreach (explode("\n", $this->read($relative)) as $line) {
            if (trim($line) !== '' && !str_starts_with($line, '#')) {
                $modules[] = trim($line);
            }
        }

        return $modules;
    }

    /**
     * The .rpm carries the Linux runtime alone, so its list of Go modules is one the notices
     * print, for the FrankenPHP deploy/frankenphp.json pins.
     */
    public function testTheRpmGoModulesAreTheLinuxRuntimesAndAmongTheNoticed(): void
    {
        $pin = json_decode($this->read('deploy/frankenphp.json'), true);
        self::assertIsArray($pin);
        self::assertIsString($pin['version'] ?? null);
        self::assertStringContainsString(
            'FrankenPHP ' . $pin['version'] . ',',
            strtok($this->read('deploy/notices/frankenphp-go-modules-linux.txt'), "\n") ?: '',
            'deploy/notices/frankenphp-go-modules-linux.txt lists the Go modules of another FrankenPHP. Read deploy/notices/README.md.',
        );
        $linux = $this->moduleList('deploy/notices/frankenphp-go-modules-linux.txt');
        self::assertNotSame([], $linux);
        self::assertSame([], array_values(array_diff($linux, $this->moduleList('deploy/notices/frankenphp-go-modules.txt'))), 'The Linux runtime links a Go module the notices do not list.');
    }

    private function noticeSection(string $notices, string $title): string
    {
        $rule = str_repeat('=', 80);
        if (preg_match('/^' . $rule . '\n\d+\. ' . preg_quote($title, '/') . '\n' . $rule . '$/m', $notices, $match, PREG_OFFSET_CAPTURE) !== 1) {
            self::fail("THIRD-PARTY-NOTICES.txt has no section $title.");
        }
        $start = $match[0][1] + strlen($match[0][0]);
        if (preg_match('/^' . $rule . '\n(?:\d+|Appendix)\. [^\n]+\n' . $rule . '$/m', $notices, $after, PREG_OFFSET_CAPTURE, $start) !== 1) {
            return substr($notices, $start);
        }

        return substr($notices, $start, $after[0][1] - $start);
    }

    /**
 * `LicenseRef-Proprietary` was the declaration until the project adopted the GPL. It
 * cannot come back by a copy that was missed, because each of these files states the
 * license independently of the others.
 */
    public function testNoPackagingFileStillClaimsTheProprietaryLicense(): void
    {
        foreach (self::declarationProvider() as $case) {
            self::assertStringNotContainsString(
                'LicenseRef-Proprietary',
                $this->read($case[0]),
                "$case[0] still declares the pre-GPL license.",
            );
        }
    }

    /**
     * Every install shape carries the license text, NOTICE and THIRD-PARTY-NOTICES.txt with
     * the code. The Debian package gets them through the Linux payload, and its copyright file
     * repeats the license text.
     */
    public function testEveryPackagedShapeShipsTheLicenseFile(): void
    {
        self::assertStringContainsString(
            'CHANGELOG.md LICENSE NOTICE THIRD-PARTY-NOTICES.txt;',
            $this->read('deploy/linux/stage-payload.sh'),
            'The Linux payload no longer carries LICENSE, NOTICE and THIRD-PARTY-NOTICES.txt.',
        );
        self::assertStringContainsString(
            "'README.md', 'LICENSE', 'NOTICE', 'THIRD-PARTY-NOTICES.txt'",
            $this->read('deploy/windows/installer/build-installer.ps1'),
            'The Windows installer payload no longer carries LICENSE, NOTICE and THIRD-PARTY-NOTICES.txt.',
        );
        self::assertStringContainsString(
            'CHANGELOG.md LICENSE NOTICE THIRD-PARTY-NOTICES.txt ./',
            $this->read('deploy/docker/Dockerfile'),
            'The container image no longer carries LICENSE, NOTICE and THIRD-PARTY-NOTICES.txt.',
        );
        self::assertStringContainsString(
            '%license /usr/share/licenses/tabularr/LICENSE',
            $this->read('deploy/rpm/tabularr.spec'),
            'The RPM no longer marks the license text with %license.',
        );
        self::assertStringContainsString(
            '%license /usr/share/licenses/tabularr/NOTICE',
            $this->read('deploy/rpm/tabularr.spec'),
            'The RPM no longer marks NOTICE with %license.',
        );
        self::assertStringContainsString(
            '"$STAGE/usr/share/licenses/tabularr/LICENSE"',
            $this->read('deploy/rpm/build-rpm.sh'),
            'build-rpm.sh no longer installs LICENSE into the RPM stage.',
        );
        self::assertStringContainsString(
            '"$STAGE/usr/share/licenses/tabularr/NOTICE"',
            $this->read('deploy/rpm/build-rpm.sh'),
            'build-rpm.sh no longer installs NOTICE into the RPM stage.',
        );
        self::assertStringContainsString(
            '"$STAGE/usr/share/licenses/tabularr/LICENSE"',
            $this->read('deploy/arch/build-arch.sh'),
            'build-arch.sh no longer installs LICENSE into the Arch stage.',
        );
        self::assertStringContainsString(
            '"$STAGE/usr/share/licenses/tabularr/NOTICE"',
            $this->read('deploy/arch/build-arch.sh'),
            'build-arch.sh no longer installs NOTICE into the Arch stage.',
        );
        self::assertStringContainsString(
            '%license /usr/share/licenses/tabularr/THIRD-PARTY-NOTICES.txt',
            $this->read('deploy/rpm/tabularr.spec'),
            'The RPM no longer marks THIRD-PARTY-NOTICES.txt with %license.',
        );
        foreach (['deploy/rpm/build-rpm.sh', 'deploy/arch/build-arch.sh'] as $script) {
            self::assertStringContainsString(
                '"$STAGE/usr/share/licenses/tabularr/THIRD-PARTY-NOTICES.txt"',
                $this->read($script),
                "$script no longer installs THIRD-PARTY-NOTICES.txt beside the license.",
            );
        }
    }

    /**
 * The Windows wizard shows the license before it copies anything. The file it shows is
 * the staged copy, so the page and the installed tree cannot disagree.
 */
    public function testTheWindowsInstallerShowsTheLicense(): void
    {
        self::assertStringContainsString(
            'LicenseFile={#StageDir}\LICENSE',
            $this->read('deploy/windows/installer/tabularr.iss'),
            'The installer no longer shows a license page.',
        );
    }
}
