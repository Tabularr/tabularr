<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Lifecycle;

use App\Core\Lifecycle\PowerAction;
use App\Core\Lifecycle\PowerIntentFile;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The intent file is a cross-process contract with a shell script, so these tests pin
 * the *bytes*, not just "a file appeared". A supervisor reads line 1 and compares it to
 * a fixed word; anything that changes that word. A BOM, a stray space, CRLF, a
 * timestamp that migrated to the front. Turns "restart" into "unrecognized intent" and
 * the app stays down.
 */
final class PowerIntentFileTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $directory = '';
    private ResultHandler $resultHandler;

    protected function setUp(): void
    {
        $this->directory = $this->createTemporaryDirectory('power-intent') . '/power-intent';
        $this->resultHandler = new ResultHandler(self::createStub(LoggerInterface::class));
    }

    protected function tearDown(): void
    {
        if ($this->directory === '' || !is_dir($this->directory)) {
            return;
        }

    }

    private function intentFile(): PowerIntentFile
    {
        return new PowerIntentFile($this->directory . '/' . PowerIntentFile::FILE_NAME);
    }

    public function testRestartWritesTheExactWordTheSupervisorMatchesOn(): void
    {
        $file = $this->intentFile();

        self::assertTrue($file->declareIntent(PowerAction::Restart)->isSuccess());

        $lines = explode("\n", (string) file_get_contents($file->path()));
        self::assertSame('restart', $lines[0], 'Line 1 is what deploy/run-app.sh compares.');
    }

    public function testShutdownWritesTheExactWordTheSupervisorMatchesOn(): void
    {
        $file = $this->intentFile();

        self::assertTrue($file->declareIntent(PowerAction::Shutdown)->isSuccess());

        $lines = explode("\n", (string) file_get_contents($file->path()));
        self::assertSame('shutdown', $lines[0]);
    }

    /**
     * The enum's values ARE the file format. A rename that looked like a harmless
     * tidy-up would silently stop every supervisor from recognizing the intent, so the
     * vocabulary is asserted here as well as at the write.
     */
    public function testTheActionVocabularyIsFixed(): void
    {
        self::assertSame('restart', PowerAction::Restart->value);
        self::assertSame('shutdown', PowerAction::Shutdown->value);
        self::assertSame(PowerAction::Restart, PowerAction::fromName('Restart '));
        self::assertNull(PowerAction::fromName('reboot'));
    }

    public function testTheSecondLineCarriesADiagnosticTimestamp(): void
    {
        $file = $this->intentFile();
        $file->declareIntent(PowerAction::Restart)->log($this->resultHandler, __METHOD__);

        $lines = explode("\n", (string) file_get_contents($file->path()));
        self::assertArrayHasKey(1, $lines);
        self::assertNotFalse(
            strtotime($lines[1]),
            'Line 2 exists for an operator reading the file by hand; it must be a real date.',
        );
    }

    public function testTheRuntimeDirectoryIsCreatedWhenMissing(): void
    {
        self::assertDirectoryDoesNotExist($this->directory);

        self::assertTrue($this->intentFile()->declareIntent(PowerAction::Restart)->isSuccess());

        self::assertFileExists($this->directory . '/' . PowerIntentFile::FILE_NAME);
    }

    /**
     * The supervisor polls for this file, so it must never observe a partial one. The
     * write goes to a temp name and is renamed into place; this pins that no temp file
     * is left behind to be mistaken for the real thing (both live in the watched
     * directory).
     */
    public function testNoTemporaryFileSurvivesTheWrite(): void
    {
        $file = $this->intentFile();
        $file->declareIntent(PowerAction::Restart)->log($this->resultHandler, __METHOD__);

        $leftovers = array_filter(
            (array) glob($this->directory . '/*'),
            static fn(mixed $path): bool => is_string($path) && str_ends_with($path, '.tmp'),
        );

        self::assertSame([], array_values($leftovers));
    }

    public function testASecondDeclarationReplacesTheFirst(): void
    {
        $file = $this->intentFile();
        $file->declareIntent(PowerAction::Restart)->log($this->resultHandler, __METHOD__);
        $file->declareIntent(PowerAction::Shutdown)->log($this->resultHandler, __METHOD__);

        $lines = explode("\n", (string) file_get_contents($file->path()));
        self::assertSame('shutdown', $lines[0]);
    }

    /**
     * A failure has to be reported as one: the controller turns it into a 500 and does
     * NOT tell the browser a restart is coming. A lost restart intent reads to the
     * supervisor as a shutdown, so "wrote nothing, said fine" is the dangerous case.
     */
    public function testAnUnwritablePathIsAFailureResultRatherThanASilentNoOp(): void
    {
        // A path whose parent is a *file* cannot be created as a directory on any
        // platform, which makes this the portable way to force the failure branch.
        $blocker = $this->directory;
        @mkdir(dirname($blocker), 0775, true);
        file_put_contents($blocker, 'not a directory');

        $file = new PowerIntentFile($blocker . '/nested/' . PowerIntentFile::FILE_NAME);

        $result = $file->declareIntent(PowerAction::Restart)->log($this->resultHandler, __METHOD__);

        self::assertTrue($result->isFailure());
    }
}
