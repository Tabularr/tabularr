<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\SqlFragment;
use App\Web\Query\TrackFilterConditions;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Web/Query/TrackFilterConditions.php
 *
 * Alternatives that are each one EXISTS over a kind of track join into one EXISTS per kind, in the
 * place of the first, and every alternative of another shape stays as it is. The files each finds
 * are asserted by TrackSameFilterExecutionTest.
 */
final class TrackFilterConditionsTest extends TestCase
{
    private const string AUDIO = 'EXISTS (SELECT 1 FROM mediainfo_audio_tracks _fma WHERE _fma.media_file_id = mf.id AND ';
    private const string VIDEO = 'EXISTS (SELECT 1 FROM mediainfo_video_tracks _fmv WHERE _fmv.media_file_id = mf.id AND ';

    public function testAlternativesJoinPerKindInThePlaceOfTheFirst(): void
    {
        $joined = TrackFilterConditions::joinAlternatives([
            new SqlFragment('(' . self::AUDIO . '_fma.format = :v1)' . ')', [':v1' => ['AAC', SQLITE3_TEXT]]),
            new SqlFragment('(mf.file_size > :v2)', [':v2' => [5, SQLITE3_INTEGER]]),
            new SqlFragment('(' . self::VIDEO . '_fmv.height >= :v3)' . ')', [':v3' => [2000, SQLITE3_INTEGER]]),
            new SqlFragment('(' . self::AUDIO . "_fma.title LIKE :v4 ESCAPE '\\')" . ')', [':v4' => ['%(%', SQLITE3_TEXT]]),
            new SqlFragment(self::AUDIO . '(_fma.channels > :v5))', [':v5' => [6, SQLITE3_INTEGER]]),
        ]);

        self::assertSame([
            self::AUDIO . "((_fma.format = :v1) OR (_fma.title LIKE :v4 ESCAPE '\\') OR ((_fma.channels > :v5))))",
            '(mf.file_size > :v2)',
            '(' . self::VIDEO . '_fmv.height >= :v3)' . ')',
        ], array_map(static fn(SqlFragment $fragment): string => $fragment->sql, $joined));
        self::assertSame([':v1', ':v4', ':v5'], array_keys($joined[0]->bindings));
        self::assertSame([':v3'], array_keys($joined[2]->bindings));
    }

    /** An EXISTS that closes before the end is part of a longer condition, which stays as it is. */
    public function testAConditionThatOnlyStartsWithAnExistsStaysAsItIs(): void
    {
        $alternatives = [
            new SqlFragment(self::AUDIO . '_fma.format = :v1) AND ' . self::AUDIO . '_fma.channels > :v2)'),
            new SqlFragment('(' . self::AUDIO . '_fma.format = :v3)' . ') AND (mf.id > 1)'),
            new SqlFragment('NOT ' . self::AUDIO . '_fma.format = :v4)'),
            new SqlFragment(self::AUDIO . '_fma.format = :v5)'),
        ];
        $joined = TrackFilterConditions::joinAlternatives($alternatives);

        self::assertSame(array_map(static fn(SqlFragment $fragment): string => $fragment->sql, $alternatives), array_map(static fn(SqlFragment $fragment): string => $fragment->sql, $joined));
    }

    /** A parenthesis in quoted text does not end the EXISTS. */
    public function testAParenthesisInQuotedTextIsNotCounted(): void
    {
        $joined = TrackFilterConditions::joinAlternatives([
            new SqlFragment(self::AUDIO . "_fma.title = ')(')"),
            new SqlFragment(self::AUDIO . '"_fma"."format" = :v1)'),
            new SqlFragment(self::AUDIO . "_fma.title = ')') OR (mf.id > 1)"),
        ]);

        self::assertSame([
            self::AUDIO . "((_fma.title = ')(') OR (\"_fma\".\"format\" = :v1))" . ')',
            self::AUDIO . "_fma.title = ')') OR (mf.id > 1)",
        ], array_map(static fn(SqlFragment $fragment): string => $fragment->sql, $joined));
    }

    public function testThreeAlternativesOfOtherShapesStayInTheirOrder(): void
    {
        $alternatives = [new SqlFragment('(a)'), new SqlFragment('(b)'), new SqlFragment('(c)')];

        self::assertSame($alternatives, TrackFilterConditions::joinAlternatives($alternatives));
    }
}
