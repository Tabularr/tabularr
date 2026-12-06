<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\MetadataProvider\MetadataProviderFailure;

/**
 * Where the record a person confirmed on Metadata Matches or in a title's Metadata Matches dialog
 * and what Tabularr knows of the title disagree, which the box that says the match was confirmed
 * lists under its line. Every row holds the kind of data, what the title says, what the record
 * says, the score of its signal or '', and the provider's edit page for that kind of data. No row
 * means the two agree, unless `unread` holds the line that says why the record could not be
 * compared. A record that was read heads the box with its name and its poster, as the candidate
 * it was did, which {@see headsBox()} says.
 */
final readonly class ConfirmedMatchDifferences
{
    /**
     * @param string $service The provider type, such as `themoviedb`.
     * @param string $label The provider's name, such as TMDB.
     * @param list<array{what: string, title: string, candidate: string, match: string, fix: string, note: string, titleLinks: list<array{label: string, id: string, url: string, gone: bool}>, candidateLinks: list<array{label: string, id: string, url: string, gone: bool}>}> $rows
     * @param string $unread The line shown in place of the table when the record could not be compared, or ''.
     * @param string $record The confirmed record's name with its year, such as "Severance (2022)", which heads the box that says the match was confirmed, or '' when the record could not be read.
     * @param string $posterPath The record's poster on the provider's image host, or '' when it has none or the provider serves no posters.
     * @param array<string, int> $sources How many of the title's details each source gave in its last merge, the most first.
     */
    public function __construct(
        public string $service,
        public string $label,
        public array $rows,
        public string $unread = '',
        public string $record = '',
        public string $posterPath = '',
        public array $sources = [],
    ) {}

    /** The heading of the column of what Tabularr knows of the title, which names where it came from. */
    public function inTabularr(): InTabularrHeading
    {
        return InTabularrHeading::of($this->sources);
    }

    /** Whether the record was read, so its name and its poster head the box that says it was confirmed. */
    public function headsBox(): bool
    {
        return $this->unread === '' && $this->record !== '';
    }

    /**
     * A confirm whose record could not be compared, with the line that names the provider and
     * says why. A reason means the provider gave no record, and no reason means Tabularr could
     * not read its own side of the comparison, such as the title's row.
     */
    public static function unread(string $service, string $label, ?MetadataProviderFailure $reason): self
    {
        $line = match ($reason) {
            null => 'Tabularr could not compare ' . $label . '\'s record with what it knows of this title.',
            MetadataProviderFailure::Unreachable, MetadataProviderFailure::PassEnded => $label . ' did not answer, so its record could not be compared with this title.',
            default => ucfirst($reason->reason($label)) . ', so its record could not be compared with this title.',
        };

        return new self($service, $label, [], $line);
    }
}
