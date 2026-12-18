<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Held;

use App\Core\Database\Migration\SharedCopyGuard;
use App\Core\Database\Migration\SharedCopyHold;
use App\Library\Cleanup\HeldAnswer;
use App\Library\Services\LibraryConfigSyncService;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Keep and Remove on a held library removal write the database copy or the data root's
 * config.json, so on a held start whose data root names another root's shared copy both are
 * refused before anything is written, with the line every other save there shows. On the main
 * checkout's own root, which holds the marker as the copy's folder does, and on an install, which
 * holds none, both answers go on.
 *
 * The hold reads the markers at each question, so the removal is held first, on a root and a copy
 * folder with no marker, and the markers are written after, as a preview writes them while a
 * process runs. Every folder is under the system temp.
 */
final class HeldRemovalOnASharedCopyTest extends HeldLibrariesTestCase
{
    private string $holdRoot = '';

    private string $copies = '';

    private string $mainCheckout = '';

    #[\Override]
    protected function definitionOverrides(): array
    {
        $base = sys_get_temp_dir() . '/held-removal-shared-copy-' . bin2hex(random_bytes(4));
        $this->holdRoot = $base . '/root';
        $this->copies = $base . '/databases';
        $this->mainCheckout = $base . '/main';
        foreach ([$this->holdRoot, $this->copies, $this->mainCheckout] as $folder) {
            self::assertTrue(mkdir($folder, 0777, true));
        }

        return [
            ...parent::definitionOverrides(),
            SharedCopyHold::class => new SharedCopyHold($this->holdRoot, dirname(__DIR__, 4), $this->copies . '/tabularr.db'),
        ];
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ([$this->holdRoot, $this->copies] as $folder) {
            @unlink($folder . '/' . SharedCopyGuard::MARKER_FILE_NAME);
        }
        foreach ([$this->holdRoot, $this->copies, $this->mainCheckout, dirname($this->holdRoot)] as $folder) {
            @rmdir($folder);
        }
        parent::tearDown();
    }

    /** @return iterable<string, array{HeldAnswer}> */
    public static function answers(): iterable
    {
        yield 'Keep' => [HeldAnswer::Keep];
        yield 'Remove' => [HeldAnswer::Remove];
    }

    #[DataProvider('answers')]
    public function testAnAnswerOnARootThatNamesAnotherRootsCopyIsRefused(HeldAnswer $answer): void
    {
        $this->holdTheRemoval();
        $shown = $this->held()->record()->getValue();
        self::assertNotNull($shown);
        self::assertTrue(SharedCopyGuard::writeMarker($this->copies, $this->mainCheckout));
        $config = (string) file_get_contents($this->root . '/config.json');
        $libraries = $this->tables();

        $refused = $this->service(LibraryConfigSyncService::class)->settleHeldRemoval($this->fingerprint(), $answer);

        self::assertTrue($refused->isFailure());
        self::assertSame(LibraryConfigSyncService::SHARED_COPY_SAVE_REFUSAL, $refused->getMessage());
        self::assertSame($config, file_get_contents($this->root . '/config.json'), 'The root\'s config.json is unchanged.');
        self::assertSame($libraries, $this->tables(), 'The copy\'s tables are unchanged.');
        self::assertSame(2, $this->liveFiles());
        self::assertNotNull($this->held()->record()->getValue(), 'The removal is still held.');
    }

    /** A worktree's preview on the main checkout's own root, which holds the marker too, answers as before. */
    #[DataProvider('answers')]
    public function testAnAnswerOnTheMainRootFromAWorktreeGoesOn(HeldAnswer $answer): void
    {
        $this->holdTheRemoval();
        self::assertTrue(SharedCopyGuard::writeMarker($this->copies, $this->mainCheckout));
        self::assertTrue(SharedCopyGuard::writeMarker($this->holdRoot, $this->mainCheckout));
        self::assertTrue($this->service(SharedCopyHold::class)->holdsThisCode());

        $settled = $this->service(LibraryConfigSyncService::class)->settleHeldRemoval($this->fingerprint(), $answer);

        self::assertTrue($settled->isSuccess(), $settled->getMessage());
        self::assertNull($this->held()->record()->getValue());
    }

    /** An install holds no marker anywhere, so its answers are never refused. */
    #[DataProvider('answers')]
    public function testAnAnswerOnAnInstallGoesOn(HeldAnswer $answer): void
    {
        $this->holdTheRemoval();
        self::assertFalse($this->service(SharedCopyHold::class)->holdsThisCode());

        $settled = $this->service(LibraryConfigSyncService::class)->settleHeldRemoval($this->fingerprint(), $answer);

        self::assertTrue($settled->isSuccess(), $settled->getMessage());
        self::assertNull($this->held()->record()->getValue());
    }

    private function fingerprint(): string
    {
        $current = $this->service(\App\Library\Cleanup\HeldLibraries::class)->current();
        self::assertTrue($current->isSuccess(), $current->getMessage());
        $held = $current->getValue();
        self::assertNotNull($held);

        return $held->fingerprint;
    }

    /** @return list<array<string, mixed>> every row of the libraries and library paths tables */
    private function tables(): array
    {
        $rows = [];
        foreach (['libraries', 'library_paths'] as $table) {
            $result = $this->db->query('SELECT * FROM "' . $table . '" ORDER BY id');
            self::assertNotFalse($result);
            while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
                $rows[] = ['table' => $table] + $row;
            }
        }

        return $rows;
    }
}
