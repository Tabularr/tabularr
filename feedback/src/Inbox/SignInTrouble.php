<?php

declare(strict_types=1);

namespace FeedbackSite\Inbox;

/** Why the operator is not signed in, with the answer's status and what the sign-in page says. */
enum SignInTrouble
{
    case Expired;
    case Denied;
    case NotTheOperator;
    case GitHubRefused;
    case GitHubDown;
    case Elsewhere;
    case Unavailable;

    public function status(): int
    {
        return match ($this) {
            self::Denied, self::NotTheOperator, self::Elsewhere => 403,
            self::Expired                                       => 400,
            self::GitHubRefused, self::GitHubDown               => 502,
            self::Unavailable                                   => 503,
        };
    }

    public function sentence(): string
    {
        return match ($this) {
            self::Expired        => 'This sign-in is too old, was already used, or was started in another browser. Start again.',
            self::Denied         => 'GitHub said that you did not allow it.',
            self::NotTheOperator => 'That GitHub account does not open the Inbox. Nothing was kept of it.',
            self::GitHubRefused  => 'GitHub refused the sign-in. The GitHub App in the config may not match the one on GitHub.',
            self::GitHubDown     => 'GitHub did not answer. Try again in a few minutes.',
            self::Elsewhere      => 'The sign-in did not start on this website. Start again here.',
            self::Unavailable    => 'The website cannot write its state folder, so nobody can sign in.',
        };
    }
}
