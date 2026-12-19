<?php

declare(strict_types=1);

namespace Tests\Unit\Tools\Provisioning;

use App\Tools\Provisioning\HostDistribution;
use App\Tools\Provisioning\HostPackage;
use App\Tools\Provisioning\HostPackageManager;
use App\Tools\Provisioning\PackageToolReport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The `.rpm` install report's media tools lines, pinned per distribution.
 *
 * The EL9 commands are the ones a lab sweep ran verbatim on a fresh Rocky 9.8, the EL8 commands
 * the ones a lab guest ran verbatim on a fresh Rocky 8.10, and the Fedora commands the ones a
 * sweep ran on Fedora 44.
 */
final class PackageToolReportTest extends TestCase
{
    private const string FEDORA_FFMPEG = <<<'TEXT'
          A media tool is missing. Tabularr runs without it, and this waits:

            ffmpeg       converting files, and playing them in the browser

          Fedora's own ffmpeg cannot convert every format, so the full one comes
          from RPM Fusion. These commands add RPM Fusion, then install it:

            sudo dnf install https://mirrors.rpmfusion.org/free/fedora/rpmfusion-free-release-$(rpm -E %fedora).noarch.rpm
            sudo dnf install --allowerasing ffmpeg

          dnf asks you to accept the signing key of RPM Fusion, the repository these
          commands add. This question is expected, so answer y. Accept the key only
          if it shows this fingerprint:
            E9A4 91A3 DE24 7814 E7E0 67EA E06F 8ECD D651 FF2E

          To use copies kept elsewhere, set their paths in Settings → Media Tools,
          under Custom Executable Paths.
        TEXT;

    private const string EL9_ALL = <<<'TEXT'
          Some media tools are missing. Tabularr runs without them, and these wait:

            ffmpeg       converting files, and playing them in the browser
            mediainfo    reading what is inside each file
            mkvmerge     editing and extracting tracks in MKV files
            inotifywait  noticing a changed file at once (scheduled scans still run)

          This system's own repositories do not hold them. ffmpeg comes from RPM
          Fusion, which needs EPEL and CRB. mediainfo comes from EPEL. mkvtoolnix
          comes from the MKVToolNix repository, which needs EPEL. inotify-tools
          comes from EPEL. These commands add the repositories, then install them:

            sudo dnf install epel-release
            sudo crb enable
            sudo dnf install https://mirrors.rpmfusion.org/free/el/rpmfusion-free-release-9.noarch.rpm
            sudo dnf install https://mkvtoolnix.download/almalinux/bunkus-org-repo-2-4.noarch.rpm
            sudo dnf install ffmpeg mediainfo mkvtoolnix inotify-tools

          dnf asks you to accept the signing key of each repository these commands
          add, which are those of EPEL, RPM Fusion, and MKVToolNix. These questions
          are expected, so answer y to each of them. Accept a key only if it shows
          the fingerprint beside its repository here:
            EPEL        FF8A D134 4597 106E CE81 3B91 8A38 72BF 3228 467C
            RPM Fusion  EDC0 0FE7 418C 9DF7 EF49 91A4 7403 EA33 2964 58F3
            MKVToolNix  EB24 BCA1 4BA6 A24F 1427 6FEE 16D2 F5DC 10C0 52A6

          To use copies kept elsewhere, set their paths in Settings → Media Tools,
          under Custom Executable Paths.
        TEXT;

    private const string EL8_ALL = <<<'TEXT'
          Some media tools are missing. Tabularr runs without them, and these wait:

            ffmpeg       converting files, and playing them in the browser
            mediainfo    reading what is inside each file
            mkvmerge     editing and extracting tracks in MKV files
            inotifywait  noticing a changed file at once (scheduled scans still run)

          This system's own repositories do not hold them. ffmpeg comes from RPM
          Fusion, which needs EPEL and CRB. mediainfo comes from EPEL, which needs
          CRB. mkvtoolnix comes from the MKVToolNix repository, which needs EPEL.
          inotify-tools comes from EPEL. These commands add the repositories, then
          install them:

            sudo dnf install epel-release
            sudo crb enable
            sudo dnf install https://mirrors.rpmfusion.org/free/el/rpmfusion-free-release-8.noarch.rpm
            sudo dnf install https://mkvtoolnix.download/almalinux/bunkus-org-repo-2-4.noarch.rpm
            sudo dnf install ffmpeg mediainfo mkvtoolnix inotify-tools

          dnf asks you to accept the signing key of each repository these commands
          add, which are those of EPEL, RPM Fusion, and MKVToolNix. These questions
          are expected, so answer y to each of them. Accept a key only if it shows
          the fingerprint beside its repository here:
            EPEL        94E2 79EB 8D8F 25B2 1810 ADF1 21EA 45AB 2F86 D6A1
            RPM Fusion  8379 35CD 19E1 23AA 7F8A 8E69 979F 0C69 158B 3811
            MKVToolNix  EB24 BCA1 4BA6 A24F 1427 6FEE 16D2 F5DC 10C0 52A6

          To use copies kept elsewhere, set their paths in Settings → Media Tools,
          under Custom Executable Paths.
        TEXT;

    /** No installer wraps a line, and dnf 5 puts four characters before each. A command is copied, so it may be longer. */
    #[DataProvider('everyDistributionProvider')]
    public function testEveryLineFitsATerminalOfEightyColumns(HostDistribution $distribution): void
    {
        $lines = new PackageToolReport(new HostPackageManager($distribution, 'Rocky Linux 10.0 (Red Quartz)'), PackageToolReport::BINARIES)->lines();

        foreach ($lines as $line) {
            if (!str_starts_with($line, '    sudo ') && !str_starts_with($line, '    brew ')) {
                self::assertLessThanOrEqual(76, mb_strlen($line), $line);
            }
        }
    }

    /** @param list<string> $missing */
    private static function text(HostDistribution $distribution, array $missing, string $hostName = 'the host'): string
    {
        return implode("\n", new PackageToolReport(new HostPackageManager($distribution, $hostName), $missing)->lines());
    }

    /** @return array<string, array{HostDistribution}> */
    public static function everyDistributionProvider(): array
    {
        $cases = [];
        foreach (HostDistribution::cases() as $distribution) {
            $cases[$distribution->name] = [$distribution];
        }

        return $cases;
    }

    #[DataProvider('everyDistributionProvider')]
    public function testNothingMissingPrintsNothing(HostDistribution $distribution): void
    {
        self::assertSame('', self::text($distribution, []));
        self::assertSame('', self::text($distribution, ['not-a-tool']));
    }

    /**
     * dnf asks to accept the signing key of each repository the commands add, so the report
     * names each of them, as the Fedora and Rocky guide does: EPEL for any tool on Rocky,
     * AlmaLinux, and RHEL, RPM Fusion for FFmpeg, and MKVToolNix for mkvmerge.
     */
    public function testTheReportNamesTheKeyOfEveryRepositoryItsCommandsAdd(): void
    {
        $said = static fn(HostDistribution $distribution, string ...$missing): string => (string) preg_replace('/\s+/', ' ', self::text($distribution, array_values($missing)));

        self::assertStringContainsString(
            'dnf asks you to accept the signing key of each repository these commands add, which are those of EPEL, RPM Fusion, and MKVToolNix. These questions are expected, so answer y to each of them. Accept a key only if it shows the fingerprint beside its repository here: EPEL FF8A D134',
            $said(HostDistribution::El9, ...PackageToolReport::BINARIES),
        );
        self::assertStringContainsString(
            'dnf asks you to accept the signing key of each repository these commands add, which are those of EPEL and MKVToolNix.',
            $said(HostDistribution::El9, 'mkvmerge'),
        );
        self::assertStringContainsString(
            'dnf asks you to accept the signing key of EPEL, the repository these commands add. This question is expected, so answer y. Accept the key only if it shows this fingerprint: 94E2 79EB',
            $said(HostDistribution::El8, 'mediainfo'),
        );
        self::assertStringContainsString(
            'dnf asks you to accept the signing key of RPM Fusion, the repository these commands add. This question is expected, so answer y. Accept the key only if it shows this fingerprint: E9A4 91A3',
            $said(HostDistribution::Fedora, 'ffmpeg'),
        );
        self::assertStringNotContainsString('signing key', $said(HostDistribution::Fedora, 'mkvmerge'));
    }

    /**
     * Every key question carries the fingerprint of the key dnf shows, so a person can compare
     * before answering y. The fingerprints were read from the Fedora Project's and RPM Fusion's
     * own sources and compared with the keys a lab clone imports. One key reads alone, and
     * several each stand beside the name of their repository.
     *
     * @param list<string> $missing
     */
    #[DataProvider('keyFingerprints')]
    public function testEveryKeyQuestionGivesTheFingerprintOfItsKey(HostDistribution $distribution, array $missing, string $expected): void
    {
        self::assertStringContainsString($expected, self::text($distribution, $missing));
    }

    /** @return array<string, array{HostDistribution, list<string>, string}> */
    public static function keyFingerprints(): array
    {
        $epel9 = 'FF8A D134 4597 106E CE81 3B91 8A38 72BF 3228 467C';
        $epel8 = '94E2 79EB 8D8F 25B2 1810 ADF1 21EA 45AB 2F86 D6A1';
        $fusion9 = 'EDC0 0FE7 418C 9DF7 EF49 91A4 7403 EA33 2964 58F3';
        $fusion8 = '8379 35CD 19E1 23AA 7F8A 8E69 979F 0C69 158B 3811';
        $fusionFedora = 'E9A4 91A3 DE24 7814 E7E0 67EA E06F 8ECD D651 FF2E';
        $mkv = HostPackageManager::MKVTOOLNIX_KEY_FINGERPRINT;

        return [
            'EL9, every key'      => [HostDistribution::El9, PackageToolReport::BINARIES, "beside its repository here:\n    EPEL        {$epel9}\n    RPM Fusion  {$fusion9}\n    MKVToolNix  {$mkv}\n"],
            'EL8, every key'      => [HostDistribution::El8, PackageToolReport::BINARIES, "beside its repository here:\n    EPEL        {$epel8}\n    RPM Fusion  {$fusion8}\n    MKVToolNix  {$mkv}\n"],
            'RHEL 9 takes EPEL 9' => [HostDistribution::Rhel9, ['ffmpeg'], "    EPEL        {$epel9}\n    RPM Fusion  {$fusion9}\n"],
            'EL8, EPEL alone'     => [HostDistribution::El8, ['mediainfo'], "this fingerprint:\n    {$epel8}\n"],
            'Fedora, RPM Fusion'  => [HostDistribution::Fedora, ['ffmpeg'], "this fingerprint:\n    {$fusionFedora}\n"],
        ];
    }

    /** The notes of a page's install instruction name each key and its fingerprint too. */
    public function testTheInstructionsNotesNameEachKeyAndItsFingerprint(): void
    {
        $notes = new HostPackageManager(HostDistribution::El9, 'Rocky Linux 9')->instruction([HostPackage::Ffmpeg, HostPackage::MkvToolNix])->notes;

        self::assertSame([
            'dnf asks you to accept the signing key of each repository these commands add, which are those of EPEL, RPM Fusion, and MKVToolNix. These questions are expected, so answer y to each of them.',
            'The EPEL repository is signed by the Fedora EPEL 9 key 0x3228467C, fingerprint FF8A D134 4597 106E CE81 3B91 8A38 72BF 3228 467C.',
            'The RPM Fusion repository is signed by the RPM Fusion free key for EL 9, 0x296458F3, fingerprint EDC0 0FE7 418C 9DF7 EF49 91A4 7403 EA33 2964 58F3.',
            'The MKVToolNix repository is signed by the bunkus.org RPM signing key 0x10C052A6, fingerprint EB24 BCA1 4BA6 A24F 1427 6FEE 16D2 F5DC 10C0 52A6.',
        ], $notes);
    }

    public function testFedoraMissingOnlyFfmpegNamesRpmFusionAndItsTwoCommands(): void
    {
        self::assertSame(self::FEDORA_FFMPEG, self::text(HostDistribution::Fedora, ['ffmpeg']));
    }

    public function testFedoraMissingEverythingInstallsEveryPackageInOneLineAfterRpmFusion(): void
    {
        $expected = <<<'TEXT'
              Some media tools are missing. Tabularr runs without them, and these wait:

                ffmpeg       converting files, and playing them in the browser
                mediainfo    reading what is inside each file
                mkvmerge     editing and extracting tracks in MKV files
                inotifywait  noticing a changed file at once (scheduled scans still run)

              Fedora's own ffmpeg cannot convert every format, so the full one comes
              from RPM Fusion. These commands add RPM Fusion, then install them:

                sudo dnf install https://mirrors.rpmfusion.org/free/fedora/rpmfusion-free-release-$(rpm -E %fedora).noarch.rpm
                sudo dnf install --allowerasing ffmpeg mediainfo mkvtoolnix inotify-tools

              dnf asks you to accept the signing key of RPM Fusion, the repository these
              commands add. This question is expected, so answer y. Accept the key only
              if it shows this fingerprint:
                E9A4 91A3 DE24 7814 E7E0 67EA E06F 8ECD D651 FF2E

              To use copies kept elsewhere, set their paths in Settings → Media Tools,
              under Custom Executable Paths.
            TEXT;

        self::assertSame(
            $expected,
            self::text(HostDistribution::Fedora, ['inotifywait', 'mkvmerge', 'ffmpeg', 'mediainfo']),
        );
    }

    public function testFedoraWithMediaInfoPresentDoesNotSayEnrichmentIsIdle(): void
    {
        $expected = <<<'TEXT'
              A media tool is missing. Tabularr runs without it, and this waits:

                mkvmerge     editing and extracting tracks in MKV files

              This command installs it:

                sudo dnf install mkvtoolnix

              To use copies kept elsewhere, set their paths in Settings → Media Tools,
              under Custom Executable Paths.
            TEXT;

        self::assertSame($expected, self::text(HostDistribution::Fedora, ['mkvmerge']));
    }

    /** EL10 and any other unmeasured host read that they are not covered, never Fedora's commands. */
    public function testAnUncoveredDistributionIsToldItIsNotCovered(): void
    {
        $expected = <<<'TEXT'
              Some media tools are missing. Tabularr runs without them, and these wait:

                mediainfo    reading what is inside each file
                inotifywait  noticing a changed file at once (scheduled scans still run)

              Install mediainfo and inotify-tools with your system's package manager.
              Tabularr has no commands for Rocky Linux 10.0 (Red Quartz).

              To use copies kept elsewhere, set their paths in Settings → Media Tools,
              under Custom Executable Paths.
            TEXT;

        $text = self::text(HostDistribution::Uncovered, ['mediainfo', 'inotifywait'], 'Rocky Linux 10.0 (Red Quartz)');

        self::assertSame($expected, $text);
        self::assertStringNotContainsString('dnf', $text);
    }

    public function testEl9MissingEverythingNamesEachRepositoryAndTheCommandsInOrder(): void
    {
        self::assertSame(self::EL9_ALL, self::text(HostDistribution::El9, ['inotifywait', 'mkvmerge', 'mediainfo', 'ffmpeg']));
    }

    public function testRhel9TakesEpelFromItsPublishedReleasePackage(): void
    {
        $expected = str_replace(
            'sudo dnf install epel-release',
            'sudo dnf install https://dl.fedoraproject.org/pub/epel/epel-release-latest-9.noarch.rpm',
            self::EL9_ALL,
        );

        self::assertSame($expected, self::text(HostDistribution::Rhel9, ['ffmpeg', 'mediainfo', 'mkvmerge', 'inotifywait']));
    }

    public function testEl9WithEpelToolsMissingNeedsNeitherCrbNorTheThirdPartyRepositories(): void
    {
        $expected = <<<'TEXT'
              Some media tools are missing. Tabularr runs without them, and these wait:

                mediainfo    reading what is inside each file
                inotifywait  noticing a changed file at once (scheduled scans still run)

              This system's own repositories do not hold them. mediainfo comes from
              EPEL. inotify-tools comes from EPEL. These commands add the repositories,
              then install them:

                sudo dnf install epel-release
                sudo dnf install mediainfo inotify-tools

              dnf asks you to accept the signing key of EPEL, the repository these
              commands add. This question is expected, so answer y. Accept the key only
              if it shows this fingerprint:
                FF8A D134 4597 106E CE81 3B91 8A38 72BF 3228 467C

              To use copies kept elsewhere, set their paths in Settings → Media Tools,
              under Custom Executable Paths.
            TEXT;

        self::assertSame($expected, self::text(HostDistribution::El9, ['mediainfo', 'inotifywait']));
    }

    public function testEl9MissingOnlyMkvmergeNamesItsRepositoryAndSigningKey(): void
    {
        $expected = <<<'TEXT'
              A media tool is missing. Tabularr runs without it, and this waits:

                mkvmerge     editing and extracting tracks in MKV files

              This system's own repositories do not hold it. mkvtoolnix comes from the
              MKVToolNix repository, which needs EPEL. These commands add the
              repositories, then install it:

                sudo dnf install epel-release
                sudo dnf install https://mkvtoolnix.download/almalinux/bunkus-org-repo-2-4.noarch.rpm
                sudo dnf install mkvtoolnix

              dnf asks you to accept the signing key of each repository these commands
              add, which are those of EPEL and MKVToolNix. These questions are expected,
              so answer y to each of them. Accept a key only if it shows the fingerprint
              beside its repository here:
                EPEL        FF8A D134 4597 106E CE81 3B91 8A38 72BF 3228 467C
                MKVToolNix  EB24 BCA1 4BA6 A24F 1427 6FEE 16D2 F5DC 10C0 52A6

              To use copies kept elsewhere, set their paths in Settings → Media Tools,
              under Custom Executable Paths.
            TEXT;

        self::assertSame($expected, self::text(HostDistribution::El9, ['mkvmerge']));
    }

    public function testEl9MissingOnlyFfmpegEnablesCrbAndRpmFusionBeforeTheInstall(): void
    {
        $expected = <<<'TEXT'
              A media tool is missing. Tabularr runs without it, and this waits:

                ffmpeg       converting files, and playing them in the browser

              This system's own repositories do not hold it. ffmpeg comes from RPM
              Fusion, which needs EPEL and CRB. These commands add the repositories,
              then install it:

                sudo dnf install epel-release
                sudo crb enable
                sudo dnf install https://mirrors.rpmfusion.org/free/el/rpmfusion-free-release-9.noarch.rpm
                sudo dnf install ffmpeg

              dnf asks you to accept the signing key of each repository these commands
              add, which are those of EPEL and RPM Fusion. These questions are expected,
              so answer y to each of them. Accept a key only if it shows the fingerprint
              beside its repository here:
                EPEL        FF8A D134 4597 106E CE81 3B91 8A38 72BF 3228 467C
                RPM Fusion  EDC0 0FE7 418C 9DF7 EF49 91A4 7403 EA33 2964 58F3

              To use copies kept elsewhere, set their paths in Settings → Media Tools,
              under Custom Executable Paths.
            TEXT;

        self::assertSame($expected, self::text(HostDistribution::El9, ['ffmpeg']));
    }

    public function testEl8MissingEverythingTakesRpmFusionsEl8PackageAndNamesCrbForMediaInfo(): void
    {
        self::assertSame(self::EL8_ALL, self::text(HostDistribution::El8, ['inotifywait', 'mkvmerge', 'mediainfo', 'ffmpeg']));
    }

    public function testRhel8TakesEpelFromItsPublishedReleasePackage(): void
    {
        $expected = str_replace(
            'sudo dnf install epel-release',
            'sudo dnf install https://dl.fedoraproject.org/pub/epel/epel-release-latest-8.noarch.rpm',
            self::EL8_ALL,
        );

        self::assertSame($expected, self::text(HostDistribution::Rhel8, ['ffmpeg', 'mediainfo', 'mkvmerge', 'inotifywait']));
    }

    /** EL8's libmediainfo needs tinyxml2 from PowerTools, so mediainfo alone enables CRB there and not on EL9. */
    public function testEl8MissingMediaInfoEnablesCrbWithoutTheThirdPartyRepositories(): void
    {
        $expected = <<<'TEXT'
              Some media tools are missing. Tabularr runs without them, and these wait:

                mediainfo    reading what is inside each file
                inotifywait  noticing a changed file at once (scheduled scans still run)

              This system's own repositories do not hold them. mediainfo comes from
              EPEL, which needs CRB. inotify-tools comes from EPEL. These commands add
              the repositories, then install them:

                sudo dnf install epel-release
                sudo crb enable
                sudo dnf install mediainfo inotify-tools

              dnf asks you to accept the signing key of EPEL, the repository these
              commands add. This question is expected, so answer y. Accept the key only
              if it shows this fingerprint:
                94E2 79EB 8D8F 25B2 1810 ADF1 21EA 45AB 2F86 D6A1

              To use copies kept elsewhere, set their paths in Settings → Media Tools,
              under Custom Executable Paths.
            TEXT;

        self::assertSame($expected, self::text(HostDistribution::El8, ['mediainfo', 'inotifywait']));
    }

    public function testEl8MissingOnlyInotifyToolsNeedsEpelAlone(): void
    {
        $expected = <<<'TEXT'
              A media tool is missing. Tabularr runs without it, and this waits:

                inotifywait  noticing a changed file at once (scheduled scans still run)

              This system's own repositories do not hold it. inotify-tools comes from
              EPEL. These commands add the repositories, then install it:

                sudo dnf install epel-release
                sudo dnf install inotify-tools

              dnf asks you to accept the signing key of EPEL, the repository these
              commands add. This question is expected, so answer y. Accept the key only
              if it shows this fingerprint:
                94E2 79EB 8D8F 25B2 1810 ADF1 21EA 45AB 2F86 D6A1

              To use copies kept elsewhere, set their paths in Settings → Media Tools,
              under Custom Executable Paths.
            TEXT;

        self::assertSame($expected, self::text(HostDistribution::El8, ['inotifywait']));
    }

    public function testEl8MissingOnlyMkvmergeNeedsNoCrb(): void
    {
        $expected = <<<'TEXT'
              A media tool is missing. Tabularr runs without it, and this waits:

                mkvmerge     editing and extracting tracks in MKV files

              This system's own repositories do not hold it. mkvtoolnix comes from the
              MKVToolNix repository, which needs EPEL. These commands add the
              repositories, then install it:

                sudo dnf install epel-release
                sudo dnf install https://mkvtoolnix.download/almalinux/bunkus-org-repo-2-4.noarch.rpm
                sudo dnf install mkvtoolnix

              dnf asks you to accept the signing key of each repository these commands
              add, which are those of EPEL and MKVToolNix. These questions are expected,
              so answer y to each of them. Accept a key only if it shows the fingerprint
              beside its repository here:
                EPEL        94E2 79EB 8D8F 25B2 1810 ADF1 21EA 45AB 2F86 D6A1
                MKVToolNix  EB24 BCA1 4BA6 A24F 1427 6FEE 16D2 F5DC 10C0 52A6

              To use copies kept elsewhere, set their paths in Settings → Media Tools,
              under Custom Executable Paths.
            TEXT;

        self::assertSame($expected, self::text(HostDistribution::El8, ['mkvmerge']));
    }

    /** The report prints the commands the authority gives Settings → Media Tools. */
    public function testTheReportsCommandsAreTheAuthoritysCommands(): void
    {
        $manager = new HostPackageManager(HostDistribution::El9, 'Rocky Linux 9.8 (Blue Onyx)');
        $lines = new PackageToolReport($manager, PackageToolReport::BINARIES)->lines();
        $instruction = $manager->instruction([HostPackage::Ffmpeg, HostPackage::MediaInfo, HostPackage::MkvToolNix, HostPackage::InotifyTools, HostPackage::Bzip2, HostPackage::Tesseract]);

        $printed = [];
        foreach ($lines as $line) {
            if (preg_match('/^    (sudo .*)$/', $line, $matches) === 1) {
                $printed[] = $matches[1];
            }
        }

        self::assertCount(5, $printed);
        self::assertSame($instruction->commands, $printed);
    }

    /** @return array<string, array{HostDistribution, string}> */
    public static function enterpriseLinuxProvider(): array
    {
        return [
            'EL8' => [HostDistribution::El8, 'Rocky Linux 8.10 (Green Obsidian)'],
            'RHEL 8' => [HostDistribution::Rhel8, 'Red Hat Enterprise Linux 8.10 (Ootpa)'],
            'EL9' => [HostDistribution::El9, 'Rocky Linux 9.8'],
            'RHEL 9' => [HostDistribution::Rhel9, 'Red Hat Enterprise Linux 9.6 (Plow)'],
        ];
    }

    /**
     * T17 finds a missing tool in the report by two line shapes. A report that stops printing
     * either shape fails every EL8 and EL9 install's T17, so the two are pinned against the
     * harness.
     */
    #[DataProvider('enterpriseLinuxProvider')]
    public function testT17MatchesTheLineShapesTheEnterpriseLinuxReportPrints(HostDistribution $distribution, string $hostName): void
    {
        $harness = (string) file_get_contents(dirname(__DIR__, 4) . '/deploy/linux/verify-install.sh');
        self::assertStringContainsString('grep -Eq "^    $2  +[a-z]"', $harness);
        self::assertStringContainsString('grep -Eq "^    sudo $3(.* | )$4( |\$)"', $harness);
        self::assertStringContainsString('report_names_tool "$2" "$tool" \'dnf install\' "$package"', $harness);
        self::assertStringContainsString('/^ *(A media tool is|Some media tools are) missing\. /', $harness);

        $lines = new PackageToolReport(new HostPackageManager($distribution, $hostName), PackageToolReport::BINARIES)->lines();
        self::assertMatchesRegularExpression('/^ *(A media tool is|Some media tools are) missing\. /', $lines[0]);
        self::assertSame([], preg_grep('/Tabularr has no commands/', $lines), 'An EL host read the Uncovered sentence.');
        $packages = ['ffmpeg' => 'ffmpeg', 'mediainfo' => 'mediainfo', 'mkvmerge' => 'mkvtoolnix', 'inotifywait' => 'inotify-tools'];
        foreach ($packages as $binary => $package) {
            self::assertNotEmpty(
                preg_grep('/^    ' . $binary . '  +[a-z]/', $lines),
                $binary . ' has no row of the shape T17 reads.',
            );
            self::assertNotEmpty(
                preg_grep('/^    sudo dnf install(.* | )' . preg_quote($package, '/') . '( |$)/', $lines),
                $package . ' is missing from every dnf install line T17 reads.',
            );
        }
    }

    public function testOpenSuseMissingEverythingAddsPackmanForFfmpegAndTakesTheRestFromTheBaseRepositories(): void
    {
        $expected = <<<'TEXT'
              Some media tools are missing. Tabularr runs without them, and these wait:

                ffmpeg       converting files, and playing them in the browser
                mediainfo    reading what is inside each file
                mkvmerge     editing and extracting tracks in MKV files
                inotifywait  noticing a changed file at once (scheduled scans still run)

              openSUSE's own ffmpeg cannot convert every format, so the full one comes
              from Packman. These commands add Packman, then install them:

                sudo zypper addrepo --refresh --priority 90 'https://ftp.gwdg.de/pub/linux/misc/packman/suse/openSUSE_Tumbleweed/' packman
                sudo zypper install --from packman --allow-vendor-change ffmpeg
                sudo zypper install mediainfo mkvtoolnix inotify-tools

              To use copies kept elsewhere, set their paths in Settings → Media Tools,
              under Custom Executable Paths.
            TEXT;

        self::assertSame(
            $expected,
            self::text(HostDistribution::OpenSuseTumbleweed, ['inotifywait', 'mkvmerge', 'ffmpeg', 'mediainfo']),
        );
    }

    /** The openSUSE branch of T17 reads the same report from zypper's history, and its line is `zypper install`. */
    public function testT17MatchesTheLineShapesTheOpenSuseReportPrints(): void
    {
        $harness = (string) file_get_contents(dirname(__DIR__, 4) . '/deploy/linux/verify-install.sh');
        self::assertStringContainsString('report_names_tool "$2" "$tool" \'zypper install\' "$package"', $harness);

        $lines = new PackageToolReport(new HostPackageManager(HostDistribution::OpenSuseLeap, 'openSUSE Leap 16.0'), PackageToolReport::BINARIES)->lines();
        $packages = ['ffmpeg' => 'ffmpeg', 'mediainfo' => 'mediainfo', 'mkvmerge' => 'mkvtoolnix', 'inotifywait' => 'inotify-tools'];
        foreach ($packages as $binary => $package) {
            self::assertNotEmpty(
                preg_grep('/^    sudo zypper install(.* | )' . preg_quote($package, '/') . '( |$)/', $lines),
                $package . ' is missing from every zypper install line T17 reads.',
            );
        }
    }

    /**
     * bzip2 unpacks the speech language model, which a minimal system may lack, so the report names
     * it beside the media tools with what waits for it.
     */
    public function testAMissingBzip2IsNamedWithTheSpeechLanguageModelItUnpacks(): void
    {
        $expected = <<<'TEXT'
              A media tool is missing. Tabularr runs without it, and this waits:

                bzip2        installing the speech language model

              This command installs it:

                sudo apt install bzip2

              To use copies kept elsewhere, set their paths in Settings → Media Tools,
              under Custom Executable Paths.
            TEXT;

        self::assertSame($expected, self::text(HostDistribution::Debian, ['bzip2']));
    }

    /** With every tool missing on Debian 13, the one command installs Tesseract too, as the Debian and Ubuntu guide quotes it. */
    public function testDebianMissingEverythingInstallsTesseractWithTheOtherTools(): void
    {
        $lines = self::text(HostDistribution::Debian, PackageToolReport::BINARIES);

        self::assertStringContainsString("    tesseract    reading image-based subtitles as text\n", $lines);
        self::assertStringContainsString("    sudo apt install ffmpeg mediainfo mkvtoolnix inotify-tools bzip2 tesseract-ocr\n", $lines);
    }

    /** Tesseract is in the AppStream repository of EL8 and EL9, so it alone adds no repository. */
    public function testEl9MissingOnlyTesseractAddsNoRepository(): void
    {
        $lines = self::text(HostDistribution::El9, ['tesseract']);

        self::assertStringContainsString("This command installs it:\n\n    sudo dnf install tesseract\n", $lines);
        self::assertStringNotContainsString('epel', $lines);
    }

    /** bzip2 is in the base repositories of EL8 and EL9, so it alone adds no repository. */
    public function testEl9MissingOnlyBzip2AddsNoRepository(): void
    {
        $expected = <<<'TEXT'
              A media tool is missing. Tabularr runs without it, and this waits:

                bzip2        installing the speech language model

              This command installs it:

                sudo dnf install bzip2

              To use copies kept elsewhere, set their paths in Settings → Media Tools,
              under Custom Executable Paths.
            TEXT;

        self::assertSame($expected, self::text(HostDistribution::El9, ['bzip2']));
    }

    /** With a tool from EPEL, the sentence says which of them the base repositories lack. */
    public function testEl9MissingMediaInfoAndBzip2SaysOnlySomeComeFromAnotherRepository(): void
    {
        $lines = self::text(HostDistribution::El9, ['mediainfo', 'bzip2']);

        self::assertStringContainsString("This system's own repositories do not hold some of them. mediainfo comes\n  from EPEL.", $lines);
        self::assertStringContainsString("    sudo dnf install epel-release\n    sudo dnf install mediainfo bzip2\n", $lines);
    }

    /** The `.deb` branch of T17 reads the same report, and its package line is `apt install`. */
    public function testT17MatchesTheLineShapesTheDebianReportPrints(): void
    {
        $harness = (string) file_get_contents(dirname(__DIR__, 4) . '/deploy/linux/verify-install.sh');
        self::assertStringContainsString('report_names_tool "$report" "$tool" \'apt install\' "$package"', $harness);
        self::assertStringNotContainsString('install what is missing with:', $harness);

        $lines = new PackageToolReport(new HostPackageManager(HostDistribution::Debian, 'Debian GNU/Linux 13 (trixie)'), ['ffmpeg', 'mediainfo', 'mkvmerge'])->lines();
        $expected = <<<'TEXT'
              Some media tools are missing. Tabularr runs without them, and these wait:

                ffmpeg       converting files, and playing them in the browser
                mediainfo    reading what is inside each file
                mkvmerge     editing and extracting tracks in MKV files

              This command installs them:

                sudo apt install ffmpeg mediainfo mkvtoolnix

              To use copies kept elsewhere, set their paths in Settings → Media Tools,
              under Custom Executable Paths.
            TEXT;

        self::assertSame($expected, implode("\n", $lines));
    }
}
