<?php

declare(strict_types=1);

namespace PresetSite\Accounts;

/**
 * Why a person is not signed in, with the answer's status and the words the page says.
 */
enum SignInTrouble
{
    case Closed;
    case Off;
    case ReadOnly;
    case TooMany;
    case Expired;
    case Denied;
    case NoEmail;
    case NotAPerson;
    case GitHubRefused;
    case GitHubDown;
    case Elsewhere;

    public function status(): int
    {
        return match ($this) {
            self::Closed, self::Denied, self::NoEmail, self::NotAPerson, self::Elsewhere => 403,
            self::TooMany                                                                => 429,
            self::Expired                                                                => 400,
            self::GitHubRefused, self::GitHubDown                                        => 502,
            self::Off, self::ReadOnly                                                    => 503,
        };
    }

    public function title(): string
    {
        return match ($this) {
            self::Closed             => 'Accounts are not open yet',
            self::Off, self::ReadOnly => 'Sign-in is off for now',
            default                  => 'You are not signed in',
        };
    }

    public function sentence(): string
    {
        return match ($this) {
            self::Closed        => 'You can browse and download every preset without an account. No account was made.',
            self::Off           => 'You can browse and download every preset without an account.',
            self::ReadOnly      => 'The website is read only at the moment. You can browse and download every preset.',
            self::TooMany       => 'There were too many sign-ins in the last hour. Try again in an hour.',
            self::Expired       => 'This sign-in is too old, was already used, or was started in another browser. Start again.',
            self::Denied        => 'GitHub said that you did not allow it. No account was made.',
            self::NoEmail       => 'GitHub asks you to verify your email address there first. No account was made.',
            self::NotAPerson    => 'Only a personal GitHub account can sign in. No account was made.',
            self::GitHubRefused => 'GitHub refused the sign-in. It is a problem of this website, and it was written down. Try again later.',
            self::GitHubDown    => 'GitHub did not answer. Try again in a few minutes.',
            self::Elsewhere     => 'The form did not come from this website. Start again on the sign-in page.',
        };
    }

    /** Whether starting again can help. */
    public function canTryAgain(): bool
    {
        return match ($this) {
            self::Closed, self::Off, self::ReadOnly, self::TooMany, self::NotAPerson => false,
            default                                                                  => true,
        };
    }
}
