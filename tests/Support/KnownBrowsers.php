<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Auth\User;
use App\Auth\UserRepository;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Web\Security\KnownBrowser;
use Tests\Support\Logging\SpyLogger;

/** Builds a {@see KnownBrowser} over a key file and an account. */
final class KnownBrowsers
{
    /** One whose account is `$user`, or a fixed one. Pass a repository to change the account later. */
    public static function at(string $keyPath, ?UserRepository $users = null): KnownBrowser
    {
        $user = new User(1, 'owner', 'a stored hash', 1, null, '', '');

        return new KnownBrowser($keyPath, $users ?? self::users($user), new ResultHandler(new SpyLogger()));
    }

    /** A repository that answers the account `$user` holds when asked, which a test may change. */
    public static function users(?User &$user): UserRepository
    {
        return new class ($user) extends UserRepository {
            public function __construct(private ?User &$user) {}

            public function findFirst(): Result
            {
                return $this->user === null ? Result::success('', LogLevel::Debug) : Result::successWithObject($this->user, '', LogLevel::Debug);
            }
        };
    }
}
