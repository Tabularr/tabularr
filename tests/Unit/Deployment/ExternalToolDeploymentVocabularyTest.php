<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use App\Core\Process\ExecutableSearch;
use App\Tools\Provisioning\ManagedToolPaths;
use App\Tools\Provisioning\ToolDownloadCatalog;
use App\Tools\Provisioning\ToolPackage;
use PHPUnit\Framework\TestCase;

/**
 * The installer's hand-written tool vocabulary must match the catalog it stands in for.
 *
 * Three files describe the same three downloads in three languages: the enum and catalog
 * in PHP, the checkbox names in Inno Pascal, and the executable paths in PowerShell.
 * Nothing in any toolchain connects them. A package renamed, a version bumped, or an
 * upstream that moved a binary produces no error anywhere. It produces a checkbox that
 * installs nothing, or a verification pass that reports success without having run the
 * file that moved.
 *
 * That is a bug class this repo has been bitten by before, which is why the rule is
 * always the same: gate the copies against the AUTHORITY. The authority here is
 * {@see ToolPackage} and {@see ToolDownloadCatalog}; the copies are the two deployment
 * scripts. This test is what makes a version bump in the catalog fail loudly at the
 * places that have to move with it.
 *
 * The installer covers the three media tools, {@see ToolPackage::mediaTools()}. dovi_tool is
 * installed from Settings, Media Tools when a Dolby Vision task needs it, so neither script
 * names it.
 *
 * It deliberately does NOT check post-install.ps1, which takes the package names as an
 * opaque comma-separated parameter and passes them through. Nothing there is spelled,
 * so nothing there can drift.
 */
final class ExternalToolDeploymentVocabularyTest extends TestCase
{
    private function repositoryRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    private function read(string $relative): string
    {
        $path = $this->repositoryRoot() . '/' . $relative;
        self::assertFileExists($path, "The deployment script {$relative} has moved; this gate is now checking nothing.");

        return (string) file_get_contents($path);
    }

    /**
 * Every package is offered as a checkbox, and the checkbox hands on the enum's own
 * spelling.
 *
 * Both halves are needed. A `[Tasks]` entry with no matching branch in
 * `SelectedToolPackages()` is a checkbox that does nothing at all; a branch that emits
 * a name the enum does not have makes `install-tool.php` exit 1 on a package the user
 * explicitly asked for.
 */
    public function testTheInstallerOffersEveryPackageUnderItsCatalogName(): void
    {
        $iss = $this->read('deploy/windows/installer/tabularr.iss');

        foreach (ToolPackage::mediaTools() as $package) {
            self::assertStringContainsString(
                'Name: "tools\\' . $package->value . '"',
                $iss,
                "tabularr.iss has no checkbox for the {$package->label()} package. Every "
                . 'ToolPackage case needs one, or it can never be installed from setup.exe.',
            );

            self::assertStringContainsString(
                "WizardIsTaskSelected('tools\\" . $package->value . "')",
                $iss,
                "tabularr.iss never reads the {$package->label()} checkbox, so checking it "
                . 'does nothing. Add the branch to SelectedToolPackages().',
            );

            self::assertMatchesRegularExpression(
                "/Result := Result \\+ '" . preg_quote($package->value, '/') . ",';/",
                $iss,
                "SelectedToolPackages() does not emit '{$package->value}' — the name it passes to "
                . 'post-install.ps1 must be the ToolPackage case value, which is also the '
                . 'directory name under <data root>\\tools.',
            );
        }
    }

    /**
 * The checkbox sizes are the catalog's, rounded.
 *
 * The user is about to wait for these downloads, so the number is the one thing in the
 * description that has to stay true. And it is the detail most likely to be forgotten
 * in a version bump, because nothing breaks when it is wrong.
 *
 * Decimal MB, not binary: this is the figure upstream's own download pages quote, and
 * the wizard is where a user compares the two. {@see \App\Core\Utils\ByteFormatter}
 * (what the settings card uses) is 1024-based and will read a little lower for the same
 * file. Deliberate, and not a drift between them.
 */
    public function testTheCheckboxSizesComeFromTheCatalog(): void
    {
        $iss = $this->read('deploy/windows/installer/tabularr.iss');
        $catalog = new ToolDownloadCatalog();

        foreach (ToolPackage::mediaTools() as $package) {
            $megabytes = (int) round($catalog->for($package)->bytes / 1_000_000);

            $line = '';
            foreach (explode("\n", $iss) as $candidate) {
                if (str_contains($candidate, 'Name: "tools\\' . $package->value . '"')) {
                    $line = $candidate;
                    break;
                }
            }

            self::assertStringContainsString(
                "({$megabytes} MB)",
                $line,
                "The {$package->label()} checkbox does not advertise the catalog's size of "
                . "{$megabytes} MB. Update the description in tabularr.iss to match the "
                . 'pinned artifact.',
            );
        }
    }

    /**
 * setup.exe's tool step must not shadow tools the machine already has.
 *
 * The checkboxes are checked by default, so the passive path on a box that already has
 * all three would download 68 MB and then take over three working installs. Discovery
 * prefers a managed copy over anything on `PATH`. `--skip-system-provided` is what
 * stops that, and it is one word in one line of PowerShell: nothing else fails if it is
 * dropped, the tools simply get re-downloaded and quietly shadowed on every install.
 *
 * Deliberately asserted only for post-install.ps1. The in-app per-row Install button
 * must keep installing on request. "mine is broken, give me yours" is exactly what
 * that button is for. So the flag belongs to the installer alone.
 */
    public function testTheInstallerAsksToSkipToolsTheSystemAlreadyProvides(): void
    {
        $postInstall = $this->read('deploy/windows/installer/post-install.ps1');

        self::assertStringContainsString(
            '--skip-system-provided',
            $postInstall,
            'post-install.ps1 no longer passes --skip-system-provided to install-tool.php, so a '
            . 'default-checked checkbox will download and shadow tools the user already has.',
        );

        $cli = $this->read('bin/install-tool.php');
        self::assertStringContainsString(
            "'--skip-system-provided'",
            $cli,
            'bin/install-tool.php no longer recognizes --skip-system-provided. The installer passes '
            . 'it, and an unrecognized argument there is a usage error (exit 1) — i.e. every tool '
            . 'checkbox would silently install nothing at all.',
        );
    }

    /**
 * The wizard's own detection asks about every executable in every package.
 *
 * It runs on the tasks page, BEFORE any file is laid down, so on a fresh install there
 * is no PHP on the machine to ask. The detection has to be hand-written Pascal, and a
 * hand-written copy of a package's contents is exactly the thing this file exists to
 * gate. A missing name here is a package reported "already installed" on the strength
 * of two binaries out of three, which unchecks a checkbox over a half-present install.
 */
    public function testTheWizardDetectionNamesEveryExecutableInEveryPackage(): void
    {
        $iss = $this->read('deploy/windows/installer/tabularr.iss');

        foreach (ToolPackage::mediaTools() as $package) {
            foreach ($package->tools() as $tool) {
                self::assertStringContainsString(
                    $tool->value . '.exe',
                    $iss,
                    "tabularr.iss never looks for {$tool->value}.exe, so the {$package->label()} "
                    . 'checkbox can be unchecked on a machine that does not have the whole package. '
                    . 'All-or-nothing is the rule SystemToolProbe::providesEntirePackage() follows.',
                );
            }
        }
    }

    /**
 * ...and it searches the same places outside PATH that the app does.
 *
 * The point is not that any particular installer skips `PATH`. That varies by machine,
 * and on the development box MKVToolNix is on it while MediaInfo is found through a
 * user-curated `bin` directory. The point is that the wizard and the installed app must
 * reach the SAME verdict. `ExecutableSearch` looks in these four places beyond `PATH`,
 * so a wizard that did not would uncheck nothing on a machine where the app will happily
 * find all three, and offer a download that `install-tool.php` then declines.
 */
    public function testTheWizardSearchesTheSameWellKnownDirectoriesAsTheApp(): void
    {
        $iss = $this->read('deploy/windows/installer/tabularr.iss');

        foreach (ExecutableSearch::WINDOWS_WELL_KNOWN_DIRS as $directory) {
            // The Inno spelling of the same place: {commonpf} for %ProgramFiles%,
            // {commonappdata} for %ProgramData% - both resolved by Setup rather than by an
            // environment block this process may not share.
            $expected = str_replace(
                ['%ProgramFiles%', '%ProgramData%'],
                ['{commonpf}', '{commonappdata}'],
                $directory,
            );
            [$constant, $tail] = explode('}', $expected, 2);

            self::assertStringContainsString(
                "ExpandConstant('" . $constant . "}') + '" . $tail . "'",
                $iss,
                "tabularr.iss does not search {$directory}, which ExecutableSearch does. The "
                . 'wizard would report a tool missing that the installed app then finds - or, '
                . 'worse, download and shadow one the user already has.',
            );
        }
    }

    /**
 * The managed-copy check uses the marker filename the installer actually writes.
 *
 * `.installed.json` is written LAST, after the tree is in place, which is what makes its
 * presence mean "activated install" rather than "half-extracted directory". A wizard
 * looking for the directory instead would uncheck a checkbox over an interrupted
 * download.
 */
    public function testTheWizardLooksForTheRealInstallMarker(): void
    {
        self::assertStringContainsString(
            "'" . ManagedToolPaths::MARKER_FILE . "'",
            $this->read('deploy/windows/installer/tabularr.iss'),
            'tabularr.iss no longer looks for ' . ManagedToolPaths::MARKER_FILE . ', so it '
            . 'cannot tell an upgrade that a package this app installed is already there.',
        );
    }

    /**
 * An explicitly re-checked box must survive `--skip-system-provided`.
 *
 * The flag exists to protect the PASSIVE default. Once the wizard has detected what the
 * machine already has and unchecked it, a box that is checked afterwards was checked on
 * purpose. "mine is broken, use yours". And passing that through the same flag would
 * discard the request in silence, which is worse than either alternative. So it goes to
 * a second parameter that installs without the flag.
 */
    public function testAnExplicitlyRetickedToolIsInstalledDespiteTheSystemCopy(): void
    {
        $iss = $this->read('deploy/windows/installer/tabularr.iss');
        $postInstall = $this->read('deploy/windows/installer/post-install.ps1');

        self::assertStringContainsString(
            'ForcedToolPackages()',
            $iss,
            'tabularr.iss no longer separates the packages the user re-checked from the ones '
            . 'it left checked, so a deliberate "install yours anyway" is thrown away.',
        );
        self::assertStringContainsString(
            " -ForceTools \"' + Forced + '\"",
            $iss,
            'The re-checked packages are computed but never passed to post-install.ps1.',
        );
        self::assertStringContainsString(
            '[string] $ForceTools',
            $postInstall,
            'post-install.ps1 does not accept -ForceTools, so the installer passes a parameter '
            . 'that does not exist - which is a terminating parameter-binding error, i.e. no '
            . 'tools install at all.',
        );
    }

    /**
 * Every executable the catalog promises is exercised by the install verification.
 *
 * A package is one download and several files: MKVToolNix ships three binaries, and an
 * archive that lost one would sail past a verification that only ran `mkvmerge`. Then
 * fail on the first track edit, weeks later, on a machine nobody can reach.
 *
 * The path asserted is the one discovery will use: `<package>\<relative>`, which is
 * exactly what {@see \App\Tools\Provisioning\ManagedToolPaths::executablePath()} builds
 * under the tools root.
 */
    public function testVerifyInstallRunsEveryExecutableTheCatalogPromises(): void
    {
        $verify = $this->read('deploy/windows/installer/verify-install.ps1');
        $catalog = new ToolDownloadCatalog();

        foreach (ToolPackage::mediaTools() as $package) {
            foreach ($catalog->for($package)->executables as $tool => $relative) {
                $expected = $package->value . '\\' . str_replace('/', '\\', $relative);

                self::assertStringContainsString(
                    $expected,
                    $verify,
                    "verify-install.ps1 never runs {$tool} at {$expected}. A binary the catalog "
                    . 'promises but nothing verifies is one an upstream layout change can drop '
                    . 'silently.',
                );
            }
        }
    }
}
