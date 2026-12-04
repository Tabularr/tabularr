<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Files;

use App\Library\Files\SearchQueryValidator;
use PHPUnit\Framework\TestCase;

final class SearchQueryValidatorTest extends TestCase
{
    public function testValidQueryPasses(): void
    {
        $result = SearchQueryValidator::validate(
            'SELECT file_path FROM media_files WHERE deleted_at IS NULL',
        );
        self::assertTrue($result->isSuccess());
    }

    public function testValidQueryWithExtraColumnsPasses(): void
    {
        $result = SearchQueryValidator::validate(
            'SELECT file_path, file_size, title FROM media_files WHERE file_path LIKE "%test%" AND deleted_at IS NULL',
        );
        self::assertTrue($result->isSuccess());
    }

    public function testEmptyQueryFails(): void
    {
        $result = SearchQueryValidator::validate('');
        self::assertTrue($result->isFailure());
        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('cannot be empty', $result->getMessage());
    }

    public function testWhitespaceOnlyQueryFails(): void
    {
        $result = SearchQueryValidator::validate('   ');
        self::assertTrue($result->isFailure());
    }

    public function testNonSelectQueryFails(): void
    {
        $result = SearchQueryValidator::validate('DELETE FROM media_files');
        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Only SELECT', $result->getMessage());
    }

    public function testMissingFilePathColumnFails(): void
    {
        $result = SearchQueryValidator::validate(
            'SELECT id, title FROM media_files WHERE deleted_at IS NULL',
        );
        self::assertTrue($result->isFailure());
        self::assertStringContainsString('file_path', $result->getMessage());
    }

    public function testMissingDeletedAtIsNullFails(): void
    {
        $result = SearchQueryValidator::validate(
            'SELECT file_path FROM media_files',
        );
        self::assertTrue($result->isFailure());
        self::assertStringContainsString('deleted_at IS NULL', $result->getMessage());
    }

    // Blocked keywords
    // Every mutating keyword must be rejected by the keyword gate ON ITS OWN. I.e.
    // WITHOUT a semicolon. An earlier revision blocked DELETE only via a query that
    // also contained ';', so the keyword could be dropped from the blocklist and the
    // test stayed green (the semicolon gate caught it). Each case below isolates the
    // keyword gate: no ';', so removing the keyword from the blocklist is the only way
    // the query can slip through, which is exactly what the test must catch.

    public function testInsertKeywordBlocked(): void
    {
        $result = SearchQueryValidator::validate(
            'SELECT file_path FROM media_files WHERE deleted_at IS NULL INSERT INTO',
        );
        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('not allowed', $result->getMessage());
    }

    public function testUpdateKeywordBlocked(): void
    {
        $result = SearchQueryValidator::validate(
            'SELECT file_path FROM media_files WHERE deleted_at IS NULL UPDATE',
        );
        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('not allowed', $result->getMessage());
    }

    public function testDropKeywordBlocked(): void
    {
        $result = SearchQueryValidator::validate(
            'SELECT file_path FROM media_files WHERE deleted_at IS NULL DROP TABLE x',
        );
        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('not allowed', $result->getMessage());
    }

    public function testAlterKeywordBlocked(): void
    {
        $result = SearchQueryValidator::validate(
            'SELECT file_path FROM media_files WHERE deleted_at IS NULL ALTER TABLE',
        );
        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('not allowed', $result->getMessage());
    }

    public function testDeleteKeywordBlockedWithoutSemicolon(): void
    {
        // No ';' here: the query is a single statement, so ONLY the keyword gate can
        // reject it. This is the case the old '; DELETE FROM x' query silently failed
        // to cover. The semicolon gate caught that one regardless of the blocklist.
        $result = SearchQueryValidator::validate(
            'SELECT file_path FROM media_files WHERE deleted_at IS NULL DELETE FROM x',
        );
        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('not allowed', $result->getMessage());
    }

    public function testCreateKeywordBlocked(): void
    {
        $result = SearchQueryValidator::validate(
            'SELECT file_path CREATE TABLE x FROM media_files WHERE deleted_at IS NULL',
        );
        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('not allowed', $result->getMessage());
    }

    public function testReplaceKeywordBlocked(): void
    {
        $result = SearchQueryValidator::validate(
            'SELECT file_path FROM media_files WHERE deleted_at IS NULL REPLACE INTO x',
        );
        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('not allowed', $result->getMessage());
    }

    /** The replace() function a regional language condition uses passes, as LanguageMatcher writes it. */
    public function testReplaceFunctionPasses(): void
    {
        $result = SearchQueryValidator::validate(
            "SELECT file_path FROM media_files mf WHERE mf.deleted_at IS NULL AND REPLACE(LOWER(TRIM(mt.language)), '_', '-') = :v1",
        );
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    public function testReplaceStatementAfterAFunctionCallBlocked(): void
    {
        $result = SearchQueryValidator::validate(
            "SELECT file_path FROM media_files WHERE deleted_at IS NULL AND REPLACE(x, 'a', 'b') = 1 REPLACE INTO x",
        );
        self::assertTrue($result->isInvalidArgumentFailure());
    }

    public function testAttachKeywordBlocked(): void
    {
        // ATTACH DATABASE would let a "read-only" query open an arbitrary file. The
        // blocklist entry is a security boundary, so it needs its own regression test.
        $result = SearchQueryValidator::validate(
            'SELECT file_path FROM media_files WHERE deleted_at IS NULL ATTACH DATABASE \'/etc/passwd\' AS x',
        );
        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('not allowed', $result->getMessage());
    }

    public function testDetachKeywordBlocked(): void
    {
        $result = SearchQueryValidator::validate(
            'SELECT file_path FROM media_files WHERE deleted_at IS NULL DETACH DATABASE x',
        );
        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('not allowed', $result->getMessage());
    }

    public function testPragmaKeywordBlocked(): void
    {
        $result = SearchQueryValidator::validate(
            'SELECT file_path FROM media_files WHERE deleted_at IS NULL PRAGMA writable_schema = 1',
        );
        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('not allowed', $result->getMessage());
    }

    public function testMultipleStatementsWithSemicolonBlocked(): void
    {
        $result = SearchQueryValidator::validate(
            'SELECT file_path FROM media_files WHERE deleted_at IS NULL; SELECT 1',
        );
        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Multiple SQL statements', $result->getMessage());
    }

    public function testValidComplexQueryPasses(): void
    {
        $sql = <<<'SQL'
        SELECT mf.file_path, mg.format, mv.width, mv.height
        FROM media_files mf
        JOIN mediainfo_general_tracks mg ON mg.media_file_id = mf.id
        JOIN mediainfo_video_tracks mv ON mv.media_file_id = mf.id
        WHERE mf.deleted_at IS NULL
          AND mg.format = 'Matroska'
        ORDER BY mf.file_path
        SQL;

        $result = SearchQueryValidator::validate($sql);
        self::assertTrue($result->isSuccess());
    }

    public function testCaseInsensitiveSelectCheck(): void
    {
        $result = SearchQueryValidator::validate(
            'select file_path from media_files where deleted_at is null',
        );
        self::assertTrue($result->isSuccess());
    }

    public function testCaseInsensitiveKeywordBlocked(): void
    {
        // Lowercase 'drop', and NO ';'. So the keyword gate (not the semicolon gate)
        // is what must reject it, proving the blocklist match is case-insensitive.
        $result = SearchQueryValidator::validate(
            'SELECT file_path FROM media_files WHERE deleted_at IS NULL drop table x',
        );
        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('not allowed', $result->getMessage());
    }
}
