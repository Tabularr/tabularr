<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\AppSettingsRepository;
use App\Core\Models\Result;
use App\Tasks\System\FetchOtherOrdersOwed;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/**
 * m496a: an update from a version whose scans did not fetch every episode order owes the library
 * one run of Fetch Other Orders, and a new install or an update from a later version owes none.
 */
final class FetchOtherOrdersOwedTest extends TestCase
{
    use AssertsResults;

    /** @return iterable<string, array{string, bool}> */
    public static function versions(): iterable
    {
        yield 'a new install records no version' => ['', false];
        yield 'the 0.1.0-beta release as its package names it' => ['0.1.0.20491-beta', true];
        yield 'the 0.1.0-beta release without a build number' => ['0.1.0-beta', true];
        yield 'the last build before every scan fetched every order' => ['0.1.0.22227-beta', true];
        yield 'the first build whose scans fetch every order' => [FetchOtherOrdersOwed::FIRST_FULL_SCAN_VERSION, false];
        yield 'a later release' => ['0.2.0-beta', false];
    }

    #[DataProvider('versions')]
    public function testOnlyAnUpdateFromAVersionWhoseScansLeftOrdersOutOwesTheRun(string $lastSeen, bool $owed): void
    {
        $written = [];
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('upsertRaw')->willReturnCallback(static function (string $key, string $value) use (&$written): Result {
            $written[] = [$key, $value];

            return Result::successWithBool(true);
        });

        self::assertSame($owed, self::assertSucceeded((new FetchOtherOrdersOwed($settings))->markAfterUpdate($lastSeen)));
        self::assertSame($owed ? [[FetchOtherOrdersOwed::KEY, '1']] : [], $written);
    }

    public function testTheMarkIsReadAndSettled(): void
    {
        $value = true;
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturnCallback(static function () use (&$value): Result {
            return Result::successWithArray(['value' => $value]);
        });
        $settings->method('upsertRaw')->willReturnCallback(static function (string $key, string $written) use (&$value): Result {
            $value = $written === '1';

            return Result::successWithBool(true);
        });
        $owed = new FetchOtherOrdersOwed($settings);

        self::assertTrue(self::assertSucceeded($owed->owed()));
        self::assertSucceeded($owed->settle());
        self::assertFalse(self::assertSucceeded($owed->owed()));
    }
}
