<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Lifecycle;

use App\Core\Lifecycle\InstallShape;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Reading the install shape the launcher advertised.
 *
 * The whole class is one `getenv()`, and the only thing worth pinning is what it does with
 * an answer it did not expect. Because the caller that matters
 * ({@see \App\Updates\UpdateInstaller::launch()}) branches on it, and the wrong default
 * there breaks self-updates on every install that predates this variable.
 */
final class InstallShapeTest extends TestCase
{
    private string|false $original = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->original = getenv(InstallShape::ENV);
    }

    protected function tearDown(): void
    {
        if (is_string($this->original)) {
            putenv(InstallShape::ENV . '=' . $this->original);
        } else {
            putenv(InstallShape::ENV);
        }

        parent::tearDown();
    }

    public function testTheServiceManifestsValueReadsBackAsTheServiceShape(): void
    {
        putenv(InstallShape::ENV . '=service');

        self::assertSame(InstallShape::Service, InstallShape::current());
    }

    public function testTheTaskManifestsValueReadsBackAsTheDesktopShape(): void
    {
        putenv(InstallShape::ENV . '=desktop');

        self::assertSame(InstallShape::Desktop, InstallShape::current());
    }

    /**
     * Everything that is not one of the two words is "unknown", and unknown is not an
     * error.
     *
     * A development run and a Debian install export nothing; an install from before this
     * existed exports nothing; a future launcher might export a word this build has never
     * heard of. None of those is a reason to stop working, and each must be
     * distinguishable from `desktop`, which is the one answer that changes behavior.
     *
     *  `logon` and `app` are in here deliberately. They were real values until the
     * client/server split collapsed them into `desktop`, and the shape they now describe is
     * one this build must not guess at: a task still passing them is a half-finished
     * upgrade, where "unknown, carry on as before" is exactly right and "assume desktop"
     * would be a guess about a machine nobody has looked at.
     */
    #[DataProvider('unknownValues')]
    public function testAnythingElseIsUnknownRatherThanAGuess(?string $value): void
    {
        if ($value === null) {
            putenv(InstallShape::ENV);
        } else {
            putenv(InstallShape::ENV . '=' . $value);
        }

        self::assertNull(InstallShape::current());
    }

    /** @return array<string, array{string|null}> */
    public static function unknownValues(): array
    {
        return [
            'not set at all' => [null],
            'empty' => [''],
            'a shape from some later version' => ['kiosk'],
            'the human sentence rather than the token' => ['run when I log in'],
            'the retired logon mode' => ['logon'],
            'the retired app mode' => ['app'],
        ];
    }

    /**
     * Casing and stray whitespace come from a manifest that a person edits by hand, and
     * neither is a reason to answer "unknown", which here would silently re-enable an
     * update path that cannot work.
     */
    #[DataProvider('sloppySpellings')]
    public function testTheValueIsReadLeniently(string $value): void
    {
        putenv(InstallShape::ENV . '=' . $value);

        self::assertSame(InstallShape::Desktop, InstallShape::current());
    }

    /** @return array<string, array{string}> */
    public static function sloppySpellings(): array
    {
        return [
            'capitalised' => ['Desktop'],
            'shouted' => ['DESKTOP'],
            'padded' => ["  desktop\t"],
        ];
    }

    /**
     *  The property the update path actually branches on, asserted for every case.
     *
     * The Desktop shape runs unelevated because its task is registered from a
     * `LeastPrivilege` manifest, which it must be, or it stops seeing the mapped drives
     * that running inside the user's session exists to reach. Asking by property rather
     * than by comparing against a case is what keeps a third shape from silently
     * inheriting the service's behavior and trying to launch setup.exe, which Windows
     * refuses with ERROR_ELEVATION_REQUIRED at the end of a progress bar.
     */
    #[DataProvider('elevationExpectations')]
    public function testOnlyTheServiceRunsElevated(InstallShape $shape, bool $expectedUnelevated): void
    {
        self::assertSame($expectedUnelevated, $shape->runsUnelevated());
    }

    /** @return array<string, array{InstallShape, bool}> */
    public static function elevationExpectations(): array
    {
        return [
            'the service is LocalSystem'       => [InstallShape::Service, false],
            'the task is LeastPrivilege'       => [InstallShape::Desktop, true],
        ];
    }

    /**
     * Every shape can describe itself, because the update hand-off builds a sentence around
     * it. "This installation ___, which is deliberately not elevated". A missing or
     * duplicated phrase there is a message that reads as a bug in front of a user whose
     * update just stopped halfway on purpose.
     */
    public function testEveryShapeHasItsOwnWords(): void
    {
        $labels = [];
        $descriptions = [];

        foreach (InstallShape::cases() as $shape) {
            self::assertNotSame('', $shape->label(), $shape->value . ' has no label.');
            self::assertNotSame('', $shape->selfDescription(), $shape->value . ' cannot describe itself.');
            $labels[] = $shape->label();
            $descriptions[] = $shape->selfDescription();
        }

        self::assertSame($labels, array_unique($labels), 'Two shapes share a label.');
        self::assertSame($descriptions, array_unique($descriptions), 'Two shapes describe themselves identically.');
    }
}
