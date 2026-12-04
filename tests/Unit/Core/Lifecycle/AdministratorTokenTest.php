<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Lifecycle;

use App\Core\Lifecycle\AdministratorToken;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;

/** Whether the token holds Administrators is read once per process, and a POSIX host has no token. */
final class AdministratorTokenTest extends TestCase
{
    public function testTheAnswerIsReadOnce(): void
    {
        $reads = 0;
        $token = new AdministratorToken(static function () use (&$reads): bool {
            $reads++;

            return false;
        });

        self::assertFalse($token->isAdministrator());
        self::assertFalse($token->isAdministrator());
        self::assertSame(1, $reads);
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testAPosixHostHasNoTokenToRead(): void
    {
        self::assertNull((new AdministratorToken())->isAdministrator());
    }
}
