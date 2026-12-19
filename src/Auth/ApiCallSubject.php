<?php

declare(strict_types=1);

namespace App\Auth;

use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;

/**
 * What a call with a refused API token asked for, which `login_attempts` keeps in its
 * `username` column for each failed API token attempt.
 *
 * The lock warning of {@see \App\Web\Security\LoginRateLimiter} reads these back, so it can
 * say what the refused calls of an address asked for and what a person does about them. A
 * value names a kind of address and never the address itself, the trigger, or the token,
 * because a token that was refused here may still be a secret somewhere else.
 */
enum ApiCallSubject: string
{
    /** A trigger address whose uid names no trigger of this installation, not even an older address of one. */
    case UnknownTrigger = 'unknown_trigger';
    /** The address of a trigger this installation has. */
    case Trigger = 'trigger';
    /** The address that Bazarr's Test button calls. */
    case BazarrTest = 'bazarr_test';
    /** Any other address under `/hooks/`. */
    case Hook = 'hook';
    /** The versioned API under `/api/`, and any other address. */
    case Api = 'api';

    /** What the calls asked for, as the end of "The refused calls asked for …". */
    public function phrase(): string
    {
        return match ($this) {
            self::UnknownTrigger => 'a trigger address that no trigger of this Tabularr has',
            self::Trigger => 'the address of a trigger of this Tabularr',
            self::BazarrTest => "the address that Bazarr's Test button calls",
            self::Hook => "an address of Tabularr's webhooks",
            self::Api => "Tabularr's API",
        };
    }

    /** What a person does about such calls, as one or two whole sentences. */
    public function advice(): string
    {
        return match ($this) {
            self::UnknownTrigger => 'A program at that address, such as Sonarr, Radarr, or a script, still calls a trigger of an earlier installation '
                . 'with its old token, so remove that call where it is set up, such as in a webhook of Sonarr or Radarr or in a custom script.',
            self::Trigger, self::BazarrTest, self::Hook => 'A program at that address, such as Sonarr, Radarr, Bazarr, or a script, calls a trigger '
                . 'with a token that is invalid, revoked, or expired, so copy the trigger\'s address again from ' . NameMark::of(SettingsPath::Triggers->value) . ' into that program.',
            self::Api => 'A program at that address calls the API with a token that is invalid, revoked, or expired, '
                . NameMark::fromStars('so give it a token from the *API Tokens* section of ') . NameMark::of(SettingsPath::Security->value) . '.',
        };
    }
}
