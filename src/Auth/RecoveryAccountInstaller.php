<?php

declare(strict_types=1);

namespace App\Auth;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;

/**
 * Creates the account the database recovery page saved, once the new database is open.
 *
 * It writes only into a database that has no account, so a saved file can never replace an
 * account a restored backup brought back. The file is removed either way.
 */
final readonly class RecoveryAccountInstaller
{
    public function __construct(
        private RecoveryAccount $account,
        private UserRepository  $users,
    ) {}

    /** @return Result<bool> True when this call created the account. */
    public function install(): Result
    {
        if (!$this->account->exists()) {
            return Result::successWithBool(false, 'No recovery account is waiting.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $saved = $this->account->read();
        if ($saved === null) {
            $this->account->clear();

            return Result::invalidArgumentFailure(
                'The sign-in account saved on the database recovery page could not be read, so it was removed. Set a password on ' . NameMark::of(SettingsPath::Security->value) . '.',
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $count = $this->users->countAll();
        if ($count->isFailure()) {
            return $count;
        }
        if ($count->getValue() > 0) {
            $this->account->clear();

            return Result::successWithBool(false, 'The database already has a sign-in account, so the one saved on the database recovery page was discarded.', LogLevel::Info)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $created = $this->users->upsertCredential($saved['username'], $saved['passwordHash']);
        if ($created->isFailure()) {
            return $created;
        }
        $this->account->clear();

        return Result::successWithBool(
            true,
            sprintf('Created the sign-in account %s chosen on the database recovery page.', LogText::name($saved['username'])),
            LogLevel::Notice,
        )->withCategory(LogCategory::forClass(self::class));
    }
}
