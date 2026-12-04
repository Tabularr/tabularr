<?php

declare(strict_types=1);

namespace PresetSite\Reviews;

/**
 * Why a preset is refused or removed, or an account is blocked.
 */
enum Reason: string
{
    case Copy = 'copy';
    case Text = 'text';
    case Logo = 'logo';
    case Broken = 'broken';
    case Spam = 'spam';
    case Other = 'other';

    /** The account was blocked while the preset waited. Nobody chooses it. */
    case Blocked = 'blocked';

    /** Reports of three of the account's presets were upheld. Nobody chooses it. */
    case Reports = 'reports';

    public function sentence(): string
    {
        return match ($this) {
            self::Copy    => 'It copies another preset.',
            self::Text    => 'Its name or its text breaks a rule.',
            self::Logo    => 'It uses a company’s name or logo.',
            self::Broken  => 'It does not work.',
            self::Spam    => 'It is spam.',
            self::Other   => 'Another reason, which the note gives.',
            self::Blocked => 'The account was blocked.',
            self::Reports => 'Reports of three of its presets were upheld.',
        };
    }

    /**
     * The reasons a reviewer chooses from.
     *
     * @return list<self>
     */
    public static function choices(): array
    {
        return array_values(array_filter(self::cases(), static fn(self $reason): bool => !in_array($reason, [self::Blocked, self::Reports], true)));
    }
}
