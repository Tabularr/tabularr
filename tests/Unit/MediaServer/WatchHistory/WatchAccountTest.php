<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\WatchHistory;

use App\MediaServer\WatchHistory\WatchAccount;
use App\MediaServer\WatchHistory\WatchAccountKind;
use App\MediaServer\WatchHistory\WatchAccounts;
use PHPUnit\Framework\TestCase;

/** A person's access is held by the account alone, and nothing that writes an account out holds it. */
final class WatchAccountTest extends TestCase
{
    public function testNoDumpHoldsTheAccess(): void
    {
        $account = new WatchAccount('7', 'Sam', WatchAccountKind::HomeUser, 'token-of-sam');

        self::assertSame('token-of-sam', $account->access());
        foreach ([print_r($account, true), serialize($account), (string) json_encode($account)] as $text) {
            self::assertStringNotContainsString('token-of-sam', $text);
        }
        self::assertStringContainsString('Sam', print_r($account, true));
    }

    public function testOnlyTheAccountsAskedForAreRead(): void
    {
        $accounts = new WatchAccounts([
            new WatchAccount('1', 'Robin', WatchAccountKind::Owner, 'a'),
            new WatchAccount('7', 'Sam', WatchAccountKind::HomeUser, 'b'),
        ]);

        self::assertCount(2, $accounts->only([])->accounts);
        self::assertSame(['Sam'], array_map(static fn(WatchAccount $account): string => $account->name, $accounts->only(['7'])->accounts));
    }
}
