<?php

declare(strict_types=1);

namespace PresetSite\Accounts;

/**
 * What the site counts, with how many are allowed in how long.
 */
enum Limit: string
{
    case SignIn = 'sign-in';
    case Preview = 'preview';
    case Submission = 'submission';

    /** A collection sent for the review. */
    case Collection = 'collection';
    case Rating = 'rating';

    /** I Use This in Tabularr, which a person says of as many presets in a day as they may rate. */
    case Used = 'used';
    case Report = 'report';
    case Page = 'page';

    /** The first of a day counts as a download, and the others do not. */
    case Download = 'download';

    /** The first of a day counts as an app's save, and the others do not. */
    case Save = 'save';

    public function most(): int
    {
        return match ($this) {
            self::SignIn     => 10,
            self::Preview    => 30,
            self::Submission => 3,
            self::Collection => 3,
            self::Rating     => 60,
            self::Used       => 60,
            self::Report     => 5,
            self::Page       => 120,
            self::Download   => 1,
            self::Save       => 1,
        };
    }

    /** The length of the time counted in, which a day holds a whole number of. */
    public function seconds(): int
    {
        return match ($this) {
            self::Page                                                   => 60,
            self::SignIn, self::Preview                                  => 3_600,
            self::Submission, self::Collection, self::Rating, self::Used, self::Report, self::Download, self::Save => 86_400,
        };
    }

    /**
     * How many bits of an IPv6 address count as one visitor. Reports, counted downloads, and counted saves are to come from
     * different people, so they count the widest network one customer is given.
     */
    public function prefix(): int
    {
        return match ($this) {
            self::Report, self::Download, self::Save => Address::CUSTOMER,
            default                      => Address::NETWORK,
        };
    }
}
