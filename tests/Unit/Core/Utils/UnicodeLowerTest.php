<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\UnicodeLower;
use PHPUnit\Framework\TestCase;

/** Unicode lowercase uses UTF-8 regardless of the process encoding. */
final class UnicodeLowerTest extends TestCase
{
    public function testTheUtf8RuleIgnoresTheProcessEncoding(): void
    {
        $encoding = mb_internal_encoding();
        try {
            mb_internal_encoding('ISO-8859-1');
            self::assertSame('été', UnicodeLower::lower('ÉTÉ'));
            self::assertSame('ärger', UnicodeLower::lower('Ärger'));
            self::assertSame('ωmega', UnicodeLower::lower('Ωmega'));
            self::assertSame('keep', UnicodeLower::lower('KEEP'));
            self::assertSame('', UnicodeLower::lower(null));
        } finally {
            mb_internal_encoding($encoding);
        }
    }

    /** Two file names that differ in a byte alone are two files, so the fold keeps each byte. */
    public function testTextThatIsNotUtf8KeepsItsBytes(): void
    {
        self::assertSame("film \xE9.mkv", UnicodeLower::lower("Film \xE9.MKV"));
        self::assertNotSame(UnicodeLower::lower("Film \xE8.mkv"), UnicodeLower::lower("Film \xE9.mkv"));
    }
}
