<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\MediaFilesVersionColumnsAreWriteOnceRule;

/**
 * @extends RuleTestCase<MediaFilesVersionColumnsAreWriteOnceRule>
 */
final class MediaFilesVersionColumnsAreWriteOnceRuleTest extends RuleTestCase
{
    private const string MESSAGE = 'UPDATE media_files sets %s, which rewrites a recorded file version. media_files is '
        . 'append-only: a changed file gets a new row and the old row is soft-deleted with a DeleteReason, '
        . 'as ScannedFilePipeline::applyChange() does. An UPDATE may write only deleted_at, '
        . 'deleted_reason, media_item_id and library_id, and fill an edge_hash that is NULL.';

    private bool $allowlisted = false;

    protected function getRule(): Rule
    {
        return new MediaFilesVersionColumnsAreWriteOnceRule(
            'media_files',
            ['file_path', 'filename', 'file_extension', 'file_size', 'file_mtime', 'edge_hash', 'created_at'],
            $this->allowlisted ? ['Tests\PHPStan\data\MediaFilesVersionColumns\RepositoryRewritingAVersion'] : [],
            [],
            ['edge_hash' => [
                'Tests\PHPStan\data\MediaFilesVersionColumns\RepositoryFillingAnEmptyHash',
                'Tests\PHPStan\data\MediaFilesVersionColumns\RepositoryRewritingAFilledHash',
            ]],
        );
    }

    public function testFlagsAnUpdateThatRewritesAVersionColumnOnceAtItsSmallestPart(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/media-files-version-columns-are-write-once.php'],
            [
                [\sprintf(self::MESSAGE, 'file_size'), 16],
                [\sprintf(self::MESSAGE, 'edge_hash'), 17],
                [\sprintf(self::MESSAGE, 'file_path'), 18],
                [\sprintf(self::MESSAGE, 'created_at'), 20],
                ...self::fillErrors(),
            ],
        );
    }

    public function testAnAllowlistedClassMayRewriteAVersionColumn(): void
    {
        $this->allowlisted = true;
        $this->analyse([__DIR__ . '/../../PHPStan/data/media-files-version-columns-are-write-once.php'], self::fillErrors());
    }

    /**
     * A filling class may set an empty hash, and nothing else about it.
     *
     * @return list<array{string, int}>
     */
    private static function fillErrors(): array
    {
        return [
            [\sprintf(self::MESSAGE, 'edge_hash'), 61],
            [\sprintf(self::MESSAGE, 'edge_hash'), 62],
            [\sprintf(self::MESSAGE, 'edge_hash'), 63],
            [\sprintf(self::MESSAGE, 'edge_hash'), 64],
            [\sprintf(self::MESSAGE, 'edge_hash'), 65],
            [\sprintf(self::MESSAGE, 'file_size'), 66],
            [\sprintf(self::MESSAGE, 'file_mtime'), 67],
            [\sprintf(self::MESSAGE, 'edge_hash'), 68],
            [\sprintf(self::MESSAGE, 'edge_hash'), 69],
            [\sprintf(self::MESSAGE, 'edge_hash'), 70],
            [\sprintf(self::MESSAGE, 'edge_hash'), 71],
            [\sprintf(self::MESSAGE, 'edge_hash'), 72],
            [\sprintf(self::MESSAGE, 'edge_hash'), 73],
            [\sprintf(self::MESSAGE, 'edge_hash'), 74],
            [\sprintf(self::MESSAGE, 'edge_hash'), 75],
            [\sprintf(self::MESSAGE, 'edge_hash'), 84],
        ];
    }
}
