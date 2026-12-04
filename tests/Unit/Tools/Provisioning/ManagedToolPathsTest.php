<?php

declare(strict_types=1);

namespace Tests\Unit\Tools\Provisioning;

use App\Config\AppDataRoot;
use App\Tools\Provisioning\ManagedToolPaths;
use App\Tools\Provisioning\ToolPackage;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The managed-tool layout, asserted as the literal strings it produces.
 *
 * {@see ManagedToolPaths} calls itself "the single authority on that layout", and every
 * other part of the feature agrees with it by construction rather than by assertion: the
 * installer writes where this class says, the settings page reads where this class says,
 * and {@see \App\Core\Process\ToolLocator} executes where this class says. Nothing was
 * checking that what it says is a path under the data root at all.
 *
 * That gap is not theoretical, and it is the reason this file exists. Mutating the four
 * builders below produced paths like `\.staging` and `\tools`. Rooted at the DRIVE, not
 * at the data root. And the whole suite stayed green while a mutant created `C:\.staging`
 * and `C:\ffmpeg` on the machine running it. The installer's cleanup is a recursive
 * delete, so the same slip in production is a recursive delete aimed at the drive root.
 * A test that pins the composed string catches every one of those before it runs.
 *
 * So: the assertions are deliberately literal. Re-deriving the expected value from the
 * same concatenation the subject uses would restate the bug rather than catch it.
 */
final class ManagedToolPathsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dataRoot = '';
    private string|false $originalDataDir = false;

    protected function setUp(): void
    {
        $this->dataRoot = $this->createTemporaryDirectory('managed-tool-paths') . '/managed-tool-paths';

        $this->originalDataDir = getenv('TABULARR_DATA_DIR');
        putenv('TABULARR_DATA_DIR=' . $this->dataRoot);
        AppDataRoot::resetForTests();
    }

    protected function tearDown(): void
    {
        if (is_string($this->originalDataDir)) {
            putenv('TABULARR_DATA_DIR=' . $this->originalDataDir);
        } else {
            putenv('TABULARR_DATA_DIR');
        }

        AppDataRoot::resetForTests();
    }

    /**
     * The root is `<data root>/tools`. Separated, in that order, and with no trailing
     * separator of its own.
     *
     * Called as `ManagedToolPaths::root()` from a test on purpose: it is public API, and
     * until something outside the class exercised it, narrowing its visibility changed
     * nothing that any test could see.
     */
    public function testTheRootIsTheToolsDirectoryDirectlyUnderTheDataRoot(): void
    {
        self::assertSame(
            $this->dataRoot . DIRECTORY_SEPARATOR . 'tools',
            ManagedToolPaths::root(),
        );
    }

    /**
     * Every builder stays *inside* the data root.
     *
     * The single assertion that would have caught the drive-root mutants outright, kept
     * separate from the exact-string cases because it is the property that matters even
     * if the layout below it is ever reorganized.
     */
    public function testEveryPathStaysUnderTheDataRoot(): void
    {
        $prefix = $this->dataRoot . DIRECTORY_SEPARATOR;

        $paths = [
            'root'        => ManagedToolPaths::root(),
            'packageDir'  => ManagedToolPaths::packageDir(ToolPackage::Ffmpeg),
            'markerPath'  => ManagedToolPaths::markerPath(ToolPackage::Ffmpeg),
            'stagingRoot' => ManagedToolPaths::stagingRoot(),
        ];

        foreach ($paths as $name => $path) {
            self::assertStringStartsWith($prefix, $path, "{$name}() escaped the data root.");
        }
    }

    /** A package lives in a directory named for its own case value, one level under the root. */
    public function testThePackageDirectoryIsNamedForThePackageUnderTheRoot(): void
    {
        self::assertSame(
            $this->dataRoot . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'ffmpeg',
            ManagedToolPaths::packageDir(ToolPackage::Ffmpeg),
        );

        self::assertSame(
            $this->dataRoot . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'mkvtoolnix',
            ManagedToolPaths::packageDir(ToolPackage::MkvToolNix),
        );
    }

    /**
     * The marker sits *inside* the package directory, not beside it.
     *
     * Losing the separator here would name a sibling file (`…/tools/ffmpeg.installed.json`)
     * that the activation `rename()` never replaces. So the marker would outlive the
     * install it describes and every subsequent run would read as a no-op.
     */
    public function testTheMarkerSitsInsideThePackageDirectory(): void
    {
        self::assertSame(
            ManagedToolPaths::packageDir(ToolPackage::MediaInfo)
                . DIRECTORY_SEPARATOR . ManagedToolPaths::MARKER_FILE,
            ManagedToolPaths::markerPath(ToolPackage::MediaInfo),
        );

        self::assertSame(
            $this->dataRoot . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR
                . 'mediainfo' . DIRECTORY_SEPARATOR . '.installed.json',
            ManagedToolPaths::markerPath(ToolPackage::MediaInfo),
        );
    }

    /**
     * Staging is a sibling of the activated directories, under the same root.
     *
     * Both halves are load-bearing and the class's own docblock says why: a sibling can
     * never be mistaken for an install, and sharing the root guarantees staging and target
     * are on one volume, which is what makes activation an atomic `rename()`.
     */
    public function testStagingIsASiblingOfTheActivatedDirectories(): void
    {
        self::assertSame(
            $this->dataRoot . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . '.staging',
            ManagedToolPaths::stagingRoot(),
        );

        self::assertSame(
            ManagedToolPaths::root(),
            dirname(ManagedToolPaths::stagingRoot()),
            'Staging must share a parent — and therefore a volume — with the activated tree.',
        );
    }
}
