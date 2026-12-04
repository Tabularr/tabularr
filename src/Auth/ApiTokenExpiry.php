<?php

declare(strict_types=1);

namespace App\Auth;

use App\Core\Utils\DbClock;

/**
 * How long a newly minted API token is good for.
 *
 * The four choices the mint form offers, in one place, so the form, the controller and
 * {@see ApiTokenService} agree on the vocabulary rather than each carrying its own copy.
 * The case value is what a request sends and what a test names.
 *
 * The stored column is a date and not one of these names, because a token's expiry is a
 * moment and not a duration: a token minted on a 30-day choice a year ago expired eleven
 * months ago, and re-deriving that from the name and the creation date would be reading the
 * same fact twice. {@see Never} stores NULL, which is what every token minted before this
 * existed holds.
 */
enum ApiTokenExpiry: string
{
    case Never = 'never';
    case Days30 = '30d';
    case Days90 = '90d';
    case Year = '1y';

    /** The default, and what an absent or unreadable choice falls back to. */
    public const self DEFAULT = self::Never;

    public static function fromRequest(string $raw): self
    {
        return self::tryFrom(trim($raw)) ?? self::DEFAULT;
    }

    /** Days from the mint, or null for a token that does not expire. */
    public function days(): ?int
    {
        return match ($this) {
            self::Never => null,
            self::Days30 => 30,
            self::Days90 => 90,
            self::Year => 365,
        };
    }

    /**
     * The label the user picks. It names the span rather than the resulting date, because
     * the date is shown on the token afterwards and a menu of dates cannot be read at a
     * glance.
     */
    public function label(): string
    {
        return match ($this) {
            self::Never => 'Never',
            self::Days30 => '30 Days',
            self::Days90 => '90 Days',
            self::Year => '1 Year',
        };
    }

    /**
     * The moment a token minted now stops being accepted, in the database's own datetime
     * spelling, or null for {@see Never}.
     */
    public function expiresAt(): ?string
    {
        $days = $this->days();
        if ($days === null) {
            return null;
        }

        return DbClock::fromTimestamp(time() + ($days * 86400));
    }

    /**
     * The choices in the order the form lists them. The default sits first where a reader
     * starts, and the spans follow from shortest to longest.
     *
     * @return list<self>
     */
    public static function all(): array
    {
        return [self::Never, self::Days30, self::Days90, self::Year];
    }
}
