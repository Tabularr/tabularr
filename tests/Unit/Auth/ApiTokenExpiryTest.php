<?php

declare(strict_types=1);

namespace Tests\Unit\Auth;

use App\Auth\ApiTokenExpiry;
use App\Core\Utils\DbClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Covers the token expiry choices and their stored UTC deadlines. */
final class ApiTokenExpiryTest extends TestCase
{
    /** @return iterable<string, array{ApiTokenExpiry, string, int|null, string}> */
    public static function choices(): iterable
    {
        yield 'never' => [ApiTokenExpiry::Never, 'never', null, 'Never'];
        yield '30 days' => [ApiTokenExpiry::Days30, '30d', 30, '30 Days'];
        yield '90 days' => [ApiTokenExpiry::Days90, '90d', 90, '90 Days'];
        yield 'year' => [ApiTokenExpiry::Year, '1y', 365, '1 Year'];
    }

    /** Each supported request resolves to its displayed duration and UTC deadline. */
    #[DataProvider('choices')]
    public function testEachChoiceResolvesItsRequestAndDeadline(
        ApiTokenExpiry $choice,
        string $request,
        ?int $days,
        string $label,
    ): void {
        self::assertSame($choice, ApiTokenExpiry::fromRequest($request));
        self::assertSame($choice, ApiTokenExpiry::fromRequest(" \t" . $request . "\n"));
        self::assertSame($days, $choice->days());
        self::assertSame($label, $choice->label());

        $before = time();
        $deadline = $choice->expiresAt();
        $after = time();
        if ($days === null) {
            self::assertNull($deadline);
            return;
        }

        self::assertNotNull($deadline);
        $timestamp = DbClock::parse($deadline);
        self::assertNotNull($timestamp);
        self::assertGreaterThanOrEqual($before + $days * 86400, $timestamp);
        self::assertLessThanOrEqual($after + $days * 86400, $timestamp);
        self::assertSame(DbClock::fromTimestamp($timestamp), $deadline);
    }

    public function testUnknownRequestsUseTheNonexpiringDefault(): void
    {
        foreach (['', '   ', '30D', 'unknown', '0'] as $request) {
            self::assertSame(ApiTokenExpiry::Never, ApiTokenExpiry::fromRequest($request));
        }
        self::assertSame(ApiTokenExpiry::Never, ApiTokenExpiry::DEFAULT);
    }

    public function testChoicesKeepTheirDisplayOrder(): void
    {
        self::assertSame([
            ApiTokenExpiry::Never,
            ApiTokenExpiry::Days30,
            ApiTokenExpiry::Days90,
            ApiTokenExpiry::Year,
        ], ApiTokenExpiry::all());
    }
}
