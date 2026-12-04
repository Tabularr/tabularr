<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Model\MediaKind;
use App\MetadataProvider\Models\ExternalIdScheme;

/**
 * Which way Compare Providers looks: at what TheTVDB has and TMDB lacks, or at what TMDB has and
 * TheTVDB lacks. The site that has a thing is the one Tabularr found it on, and the site that
 * lacks it is the one a person who adds data to it would add it to.
 *
 * Each view of Compare Providers lists one kind of thing the lacking site lacks: a title it has
 * no record of, a record of its own that names no record of the other site or names another
 * one, or a series it splits in seasons in another way.
 */
enum CompareSide: string
{
    case Tvdb = 'tvdb';
    case Tmdb = 'tmdb';

    /** The side Compare Providers opens on. */
    public const self FIRST = self::Tvdb;

    /** The id scheme of the site that has the thing listed. */
    public function has(): ExternalIdScheme
    {
        return $this === self::Tvdb ? ExternalIdScheme::Tvdb : ExternalIdScheme::Tmdb;
    }

    /** The id scheme of the site that lacks the thing listed. */
    public function lacks(): ExternalIdScheme
    {
        return $this === self::Tvdb ? ExternalIdScheme::Tmdb : ExternalIdScheme::Tvdb;
    }

    /** The name of the site that has the thing listed. */
    public function hasLabel(): string
    {
        return $this === self::Tvdb ? 'TVDB' : 'TMDB';
    }

    /** The name of the site that lacks the thing listed. */
    public function lacksLabel(): string
    {
        return $this === self::Tvdb ? 'TMDB' : 'TVDB';
    }

    /** The name of the side on the switch at the top of Compare Providers. */
    public function label(): string
    {
        return 'What ' . $this->hasLabel() . ' Has and ' . $this->lacksLabel() . ' Lacks';
    }

    /**
     * The kinds of title whose record on the lacking site has a field for the other site's id,
     * which are the kinds Unlinked Records can list. TMDB's record of a movie has no field for a
     * TheTVDB id, so on this side only series are listed.
     *
     * @return list<MediaKind>
     */
    public function recordKinds(): array
    {
        return $this === self::Tvdb ? [MediaKind::Series] : [MediaKind::Movie, MediaKind::Series];
    }
}
