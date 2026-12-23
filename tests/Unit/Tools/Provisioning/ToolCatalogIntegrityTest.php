<?php

declare(strict_types=1);

namespace Tests\Unit\Tools\Provisioning;

use App\Core\Platform\HostPlatform;
use App\Core\Process\ExternalTool;
use App\Tools\Provisioning\ToolDownloadCatalog;
use App\Tools\Provisioning\ToolPackage;
use PHPUnit\Framework\TestCase;

/**
 * The catalog's invariants. The ones a bad edit would otherwise break silently.
 *
 * None of these touch the network. They are about internal consistency, because that is
 * where a version bump goes wrong: someone updates the URL and the hash but leaves the
 * strip prefix naming the previous version's directory, and the failure surfaces on a
 * user's machine as "the archive did not contain the expected directory" rather than here.
 */
final class ToolCatalogIntegrityTest extends TestCase
{
    /**
     * Every tool the app can shell out to is installable, and by exactly one package.
     *
     * This is the gate that makes adding a seventh {@see ExternalTool} fail the build
     * rather than quietly produce a tool with no install path, which would present to a
     * user as a button that never appears.
     */
    public function testEveryExternalToolBelongsToExactlyOnePackage(): void
    {
        foreach (ExternalTool::cases() as $tool) {
            $owners = array_values(array_filter(
                ToolPackage::cases(),
                static fn(ToolPackage $package): bool => in_array($tool, $package->tools(), true),
            ));

            self::assertCount(
                1,
                $owners,
                "{$tool->value} must be shipped by exactly one ToolPackage, found " . count($owners),
            );
            self::assertSame($owners[0] ?? null, ToolPackage::forTool($tool));
        }
    }

    /** The reverse mapping agrees with the forward one, in both directions. */
    public function testPackageToolsAndForToolAgree(): void
    {
        foreach (ToolPackage::cases() as $package) {
            self::assertNotEmpty($package->tools(), "{$package->value} ships no tools.");

            foreach ($package->tools() as $tool) {
                self::assertSame($package, ToolPackage::forTool($tool));
            }
        }
    }

    /**
     * Every executable the package promises has a path inside the download.
     *
     * Without this, a package could advertise mkvpropedit while the catalog only knew
     * where to find mkvmerge, and discovery would report the tool missing on a machine
     * that had just installed it.
     */
    public function testCatalogLocatesEveryExecutableItsPackageClaims(): void
    {
        $catalog = new ToolDownloadCatalog(HostPlatform::Windows);

        foreach (ToolPackage::cases() as $package) {
            $download = $catalog->find($package);
            // Tesseract's program comes from the system on every platform, so nothing downloads it.
            if ($package === ToolPackage::Tesseract) {
                self::assertNull($download);
                self::assertFalse($catalog->offersOnThisHost($package));
                continue;
            }
            self::assertNotNull($download);
            self::assertSame($package, $download->package);

            foreach ($package->tools() as $tool) {
                $relative = $download->executablePath($tool);
                self::assertIsString($relative, "No path for {$tool->value} in {$package->value}.");
                self::assertNotSame('', $relative);
                self::assertStringEndsWith('.exe', $relative, 'Windows catalog entries name .exe files.');
                // A leading slash or a traversal segment would escape the package
                // directory when joined. The archive decides these names, so assert it.
                self::assertStringNotContainsString('..', $relative);
                self::assertStringStartsNotWith('/', $relative);
            }

            self::assertSameSize(
                $package->tools(),
                $download->executables,
                "{$package->value} lists executables its package does not claim.",
            );
        }
    }

    /**
     * URLs are HTTPS and version-pinned; hashes are well-formed.
     *
     * The "latest" check is the important one: those aliases resolve to whatever upstream
     * published most recently, so pinning a hash against one guarantees a failed install
     * the day a new release lands. See the catalog's docblock.
     */
    public function testDownloadsArePinnedAndVerifiable(): void
    {
        $catalog = new ToolDownloadCatalog(HostPlatform::Windows);

        foreach ($catalog->all() as $key => $download) {
            self::assertSame($download->package->value, $key);
            self::assertStringStartsWith('https://', $download->url);
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $download->sha256, 'SHA-256 is lower-case hex.');
            self::assertGreaterThan(0, $download->bytes);
            self::assertNotSame('', $download->version);

            self::assertStringNotContainsStringIgnoringCase(
                'release-essentials',
                $download->url,
                'A "latest" alias changes content under a fixed hash — pin a versioned asset.',
            );
            self::assertStringContainsString(
                $download->version,
                $download->url,
                'The URL must name the pinned version, or the two can drift apart.',
            );

            // sherpa-onnx publishes its programs as a `.tar.bz2` only, which 7-Zip unpacks in two passes.
            self::assertContains($download->archiveExtension(), ['7z', 'zip', 'tar.bz2']);
            foreach ($download->files as $file) {
                self::assertStringStartsWith('https://', $file->url);
                self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $file->sha256, 'SHA-256 is lower-case hex.');
                self::assertGreaterThan(0, $file->bytes);
            }

            if ($download->stripPrefix !== '') {
                self::assertStringEndsWith('/', $download->stripPrefix, 'A strip prefix is a directory.');
            }
        }
    }

    /**
     * A strip prefix that carries a version must carry *this* version.
     *
     * FFmpeg's wrapper directory is version-named and MKVToolNix's is not, which is
     * exactly the asymmetry that makes a bump error easy: updating the version and URL
     * while leaving the old directory name behind produces an archive that extracts fine
     * and then appears to be missing everything.
     */
    public function testVersionedStripPrefixesMatchTheirVersion(): void
    {
        foreach ((new ToolDownloadCatalog())->all() as $download) {
            if ($download->stripPrefix === '' || !preg_match('/\d+\.\d+/', $download->stripPrefix)) {
                continue;
            }

            self::assertStringContainsString(
                $download->version,
                $download->stripPrefix,
                "{$download->package->value}'s wrapper directory names a different version than the download.",
            );
        }
    }
}
