<?php

declare(strict_types=1);

namespace App\MetadataProvider\Details;

/**
 * The credit roles a Detailed connection adds to `media_title_people`, beside the actors,
 * directors, writers, and producers every connection writes. The value is the stored
 * `role_kind`.
 *
 * TMDB names a series' creators in `created_by`, which every series answer carries. TheTVDB names
 * all four in its `characters`, which only a long record carries, so these come from TheTVDB only
 * for a title whose fetch asks the long record already, and that is a title that takes provider
 * credits.
 */
enum DetailRole: string
{
    case Creator = 'creator';
    case Showrunner = 'showrunner';
    case ExecutiveProducer = 'executive_producer';
    case Host = 'host';

    /** The role TheTVDB's `peopleType` names, or null for one that is no role of this list. */
    public static function fromTvdbPeopleType(string $peopleType): ?self
    {
        return match (trim($peopleType)) {
            'Creator'            => self::Creator,
            'Showrunner'         => self::Showrunner,
            'Executive Producer' => self::ExecutiveProducer,
            'Host'               => self::Host,
            default              => null,
        };
    }

    /** The column's name a person reads, in the plural, as the Directors column is named. */
    public function label(): string
    {
        return match ($this) {
            self::Creator           => 'Creators',
            self::Showrunner        => 'Showrunners',
            self::ExecutiveProducer => 'Executive Producers',
            self::Host              => 'Hosts',
        };
    }

    /**
     * Every stored role.
     *
     * @return non-empty-list<string>
     */
    public static function values(): array
    {
        return [self::Creator->value, self::Showrunner->value, self::ExecutiveProducer->value, self::Host->value];
    }
}
