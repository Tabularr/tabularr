<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Models;

use App\MediaProcessing\Pipeline\Models\FileReplacement;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use PHPUnit\Framework\TestCase;

final class TaskRunFileReplacementTest extends TestCase
{
    private function item(string $path = '/lib/a.mkv'): TaskRunFile
    {
        return new TaskRunFile($path);
    }

    public function testEffectivePathFallsBackToRealPathWithoutReplacement(): void
    {
        $item = $this->item('/lib/a.mkv');

        self::assertNull($item->getReplacement());
        self::assertSame('/lib/a.mkv', $item->getEffectivePath());
    }

    public function testFirstRecordIsStoredAndEffectivePathFollowsInstall(): void
    {
        $item = $this->item('/lib/a.mkv');
        $result = $item->recordReplacement(
            FileReplacement::make('/lib/a.mkv', '/lib/a [CMv1].mkv', '/trash/a.mkv'),
        );

        self::assertTrue($result->isSuccess());
        self::assertSame('/lib/a [CMv1].mkv', $item->getEffectivePath());
        // realPath stays the immutable input identity.
        self::assertSame('/lib/a.mkv', $item->getRealPath());
    }

    public function testLegalChainCollapsesOriginAndInstalled(): void
    {
        $item = $this->item('/lib/a.mkv');
        $seed = $item->recordReplacement(FileReplacement::make('/lib/a.mkv', '/lib/a [CMv1].mkv', '/trash/a1.mkv'));
        self::assertTrue($seed->isSuccess());

        $second = $item->recordReplacement(
            FileReplacement::make('/lib/a [CMv1].mkv', '/lib/a [CMv2].mkv', '/trash/a2.mkv'),
        );

        self::assertTrue($second->isSuccess());
        $replacement = $item->getReplacement();
        self::assertNotNull($replacement);
        self::assertSame('/lib/a.mkv', $replacement->originalPath);
        self::assertSame('/lib/a [CMv2].mkv', $replacement->installedPath);
        self::assertSame('/lib/a [CMv2].mkv', $item->getEffectivePath());
    }

    public function testConflictingSecondWriteFailsLoudlyAndKeepsFirst(): void
    {
        $item = $this->item('/lib/a.mkv');
        $seed = $item->recordReplacement(FileReplacement::make('/lib/a.mkv', '/lib/a [CMv1].mkv', '/trash/a1.mkv'));
        self::assertTrue($seed->isSuccess());

        // A second install claiming a DIFFERENT origin than the current installed
        // path is two uncoordinated mutations. Must fail, and leave the first intact.
        $conflict = $item->recordReplacement(
            FileReplacement::make('/lib/a.mkv', '/lib/a [CMv9].mkv', '/trash/a9.mkv'),
        );

        self::assertTrue($conflict->isFailure());
        self::assertTrue($conflict->isInvalidArgumentFailure());
        self::assertSame('/lib/a [CMv1].mkv', $item->getEffectivePath());
        // All three paths, in order. This message is the only record of WHICH two
        // mutations collided, and it is what an operator reads to find the second
        // writer; a message that names only one of them cannot be acted on.
        self::assertSame(
            'Conflicting replacement for /lib/a.mkv: already installed at /lib/a [CMv1].mkv '
            . 'but a new install claims origin /lib/a.mkv. Two uncoordinated mutations affect the same file.',
            $conflict->getMessage(),
        );
    }
}
