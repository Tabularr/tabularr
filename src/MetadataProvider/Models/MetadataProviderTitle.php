<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

use App\Config\Model\MediaKind;
use App\MetadataProvider\Details\MetadataProviderTitleDetails;

/**
 * A title as a metadata provider answers it, holding every field the canonical merge takes
 * from a provider.
 *
 * The plot, the tagline, and the collection's name are the asked language's, and '' when the provider
 * holds none in it.
 * Codes stay as the provider sent them, such as `tl` for a language, and the stored row adds
 * the canonical name beside the code. A date is `Y-m-d`, a duration is seconds and a rating is
 * the provider's own 0 to 10 scale.
 */
final readonly class MetadataProviderTitle
{
    /**
     * @param string $providerId The title's id in the provider's own scheme.
     * @param string $originalLanguageCode The language code the provider answers, or '' when it answers none.
     * @param list<string> $originCountries ISO 3166-1 codes, in the provider's order.
     * @param list<string> $spokenLanguages ISO 639 codes, in the provider's order.
     * @param list<string> $alternateTitles The other titles the provider lists, without duplicates.
     * @param array<value-of<ExternalIdScheme>, string> $externalIds The ids the provider holds in every scheme, its own included.
     * @param string $status The app's status vocabulary: `continuing`, `ended` or `upcoming` for a series, `released` or `announced` for a movie, or ''.
     * @param list<string> $genres The genre names, in the provider's order.
     * @param list<MetadataProviderEpisodeOrder> $episodeOrders The episode orders a series offers, its aired order first.
     * @param list<int> $seasonNumbers The season numbers of a series in the provider's aired order.
     * @param string $posterPath The provider's path of the poster, or ''.
     * @param string $backdropPath The provider's path of the backdrop, or ''.
     * @param list<MetadataProviderCredit>|null $credits The people in billing order, or null when the fetch did not ask for them.
     * @param array<int, int> $seasonEpisodeCounts The episodes the provider lists per season of a series in its aired order, keyed by season number.
     * @param string $bannerPath The provider's path of the wide banner, or ''.
     * @param string $collection The name of the one collection the provider puts a movie in, or ''.
     * @param bool $episodeOrdersWhole Whether the answer listed the series' orders, rather than leaving their part out.
     * @param string $slug The word the provider names the title by in its addresses, '' when it uses none.
     * @param MetadataProviderTitleFacts $facts The small facts the media table shows beside what the merge reads.
     * @param MetadataProviderTitleDetails|null $details The fields a connection keeps only while it keeps Detailed, or null when the provider reads none.
     * @param MetadataProviderTitleLinks|null $links The keywords, companies, ratings, and official lists a connection keeps only
     *        while it keeps Detailed, or null when the fetch did not ask for them
     */
    public function __construct(
        public string $providerId,
        public MediaKind $kind,
        public string $title,
        public string $originalTitle,
        public ?int $year,
        public string $originalLanguageCode,
        public array $originCountries = [],
        public array $spokenLanguages = [],
        public array $alternateTitles = [],
        public array $externalIds = [],
        public ?string $releaseDate = null,
        public string $status = '',
        public ?float $durationSeconds = null,
        public string $certification = '',
        public array $genres = [],
        public string $studio = '',
        public ?float $rating = null,
        public array $episodeOrders = [],
        public array $seasonNumbers = [],
        public string $posterPath = '',
        public string $backdropPath = '',
        public ?array $credits = null,
        public array $seasonEpisodeCounts = [],
        public string $bannerPath = '',
        public string $slug = '',
        public string $overview = '',
        public string $tagline = '',
        public string $collection = '',
        public bool $episodeOrdersWhole = true,
        public MetadataProviderTitleFacts $facts = new MetadataProviderTitleFacts(),
        public ?MetadataProviderTitleDetails $details = null,
        public ?MetadataProviderTitleLinks $links = null,
    ) {}
}
