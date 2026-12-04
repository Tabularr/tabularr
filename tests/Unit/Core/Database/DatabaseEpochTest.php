<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\DatabaseEpoch;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Verifies epoch tokens and refused writes in disposable runtime directories. */
final class DatabaseEpochTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use AssertsResults;

    public function testBumpsCreateTheParentAndReplaceTheToken(): void
    {
        $path = $this->createTemporaryDirectory('epoch') . '/nested/epoch';
        $epoch = new DatabaseEpoch($path);
        self::assertSame($path, $epoch->path());
        self::assertSame('', $epoch->current());
        self::assertSucceeded($epoch->bump());
        $first = $epoch->current();
        self::assertMatchesRegularExpression('/^[a-f0-9]{16}$/', $first);
        self::assertSucceeded($epoch->bump());
        self::assertNotSame($first, $epoch->current());
        self::assertSame([], glob($path . '.*.tmp'));
    }

    public function testCurrentTrimsWhitespaceAroundTheStoredToken(): void
    {
        $path = $this->createTemporaryFile('epoch-trim', 'epoch');
        file_put_contents($path, "  token \n");
        self::assertSame('token', (new DatabaseEpoch($path))->current());
    }

    public function testAFileBlockingTheParentReportsAFileSystemFailure(): void
    {
        $blocker = $this->createTemporaryFile('epoch-parent', 'blocker');
        $result = (new DatabaseEpoch($blocker . '/nested/epoch'))->bump();
        self::assertTrue($result->isFileSystemFailure());
        self::assertSame('', file_get_contents($blocker));
    }

    public function testARefusedRenameRemovesItsTemporaryToken(): void
    {
        $path = $this->createTemporaryDirectory('epoch-rename') . '/epoch';
        mkdir($path);
        $result = (new DatabaseEpoch($path))->bump();
        self::assertTrue($result->isFileSystemFailure());
        self::assertDirectoryExists($path);
        self::assertSame([], glob($path . '.*.tmp'));
    }
}
