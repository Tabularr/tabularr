<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Models;

use App\MediaInfo\Models\MediaInfoGeneral;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MediaInfoGeneralTruncationTest extends TestCase
{
    /** @param array<string, mixed> $extra */
    #[DataProvider('truncationMarkers')]
    public function testOnlyAnAffirmativeTruncationMarkerRejectsTheSource(array $extra, bool $expected): void
    {
        self::assertSame($expected, (new MediaInfoGeneral(extra: $extra))->isTruncated());
    }

    /** @return iterable<string, array{array<string, mixed>, bool}> */
    public static function truncationMarkers(): iterable
    {
        yield 'reported truncation' => [['IsTruncated' => 'Yes'], true];
        yield 'absent marker' => [[], false];
        yield 'negative marker' => [['IsTruncated' => 'No'], false];
        yield 'empty marker' => [['IsTruncated' => ''], false];
        yield 'null marker' => [['IsTruncated' => null], false];
        yield 'malformed marker' => [['IsTruncated' => ['Yes']], false];
        yield 'unrelated conformance diagnostic' => [['ConformanceErrors' => ['Other issue']], false];
    }
}
