<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

/**
 * The lists of a provider's answer that a connection keeps only while its Details to Keep is
 * Detailed, which {@see \App\Connections\Registry\DetailsKept} names: the title's keywords, its
 * companies with their roles, its ratings in every country, and the official lists it is on.
 *
 * A mapper fills it from the answer it already holds, so it costs no request of its own except
 * TMDB's keywords, which one more `append_to_response` entry brings. Each item carries the
 * provider's own id where the provider sends one, so the repository keeps a value that many
 * titles share once, in a lookup table.
 */
final readonly class MetadataProviderTitleLinks
{
    /**
     * @param list<array{id: string, name: string, category: string}> $keywords in the provider's order;
     *        `category` is TheTVDB's `tagName`, such as Plot Characteristics, or '' for TMDB
     * @param list<array{id: string, name: string, country: string, role: MetadataProviderCompanyRole}> $companies in the provider's order;
     *        `country` is an ISO 3166-1 alpha-2 code in capitals, or '' when none is sent
     * @param list<array{country: string, rating: string, description: string}> $ratings one per country and rating;
     *        `country` is an ISO 3166-1 alpha-2 code in capitals
     * @param list<array{id: string, name: string}> $lists the official lists, such as a franchise
     */
    public function __construct(
        public array $keywords = [],
        public array $companies = [],
        public array $ratings = [],
        public array $lists = [],
    ) {}

    /** How many rows the details take in the link tables, which the off dialog counts. */
    public function rowCount(): int
    {
        return count($this->keywords) + count($this->companies) + count($this->ratings) + count($this->lists);
    }
}
