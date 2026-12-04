<?php

declare(strict_types=1);

namespace App\MetadataProvider\Details;

use App\Connections\Registry\Connection;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Library\Identity\PeopleRepository;
use App\Library\TitleNames\TitleName;
use App\MetadataProvider\Models\MetadataProviderCredit;
use App\MetadataProvider\Models\MetadataProviderTitle;
use App\MetadataProvider\Repositories\MetadataProviderDetailRepository;

/**
 * What a TMDB or TheTVDB fetch keeps of a title's Detailed fields, which the title sync asks for
 * each title it writes. See docs/METADATA_PROVIDERS.md "Detailed rows".
 *
 * A connection that keeps Detailed writes the title's releases, trailers, awards, the works it is
 * based on, and its links, gives its other names their language, country, and type, and adds the
 * Creator, Showrunner, Executive Producer, and Host credits to the credits the title takes. A
 * connection that keeps Standard writes the plain names and the credits as before, and its fetch
 * empties any Detailed rows the title still holds, so a title never shows rows the connection no
 * longer keeps.
 */
final readonly class MetadataProviderDetailRows
{
    public function __construct(
        private MetadataProviderDetailRepository $rows,
        private PeopleRepository $people,
    ) {}

    /**
     * Whether the connection keeps the Detailed rows of the titles it fetches, which its Details to
     * Keep decides.
     */
    public function keepsDetailed(Connection $connection): bool
    {
        return $connection->keepsDetails();
    }

    /**
     * The names the fetch writes for the title: its Detailed names on a Detailed connection, else
     * the plain names the sync built.
     *
     * @param list<TitleName> $plain
     * @return list<TitleName>
     */
    public function names(MetadataProviderTitle $title, bool $detailed, array $plain): array
    {
        return $detailed && $title->details !== null ? $title->details->otherNames : $plain;
    }

    /**
     * The credits the fetch writes for the title, which a Detailed connection extends by the four
     * roles, or null when the fetch asked for none.
     *
     * @return list<MetadataProviderCredit>|null
     */
    public function credits(MetadataProviderTitle $title, bool $detailed): ?array
    {
        if ($title->credits === null || !$detailed || $title->details === null) {
            return $title->credits;
        }

        return [...$title->credits, ...$title->details->people];
    }

    /**
     * Replaces the title's Detailed rows with the answer's on a Detailed connection, and deletes
     * them on any other.
     *
     * @return Result<int> The rows written.
     */
    public function write(int $mediaTitleId, int $connectionId, MetadataProviderTitle $title, bool $detailed): Result
    {
        return $this->rows->replace(
            $mediaTitleId,
            $connectionId,
            $detailed && $title->details !== null ? $title->details : new MetadataProviderTitleDetails(),
        );
    }

    /**
     * Deletes a bounded part of the Detailed rows and the four roles' credits one connection
     * wrote. A caller repeats it until it answers 0.
     *
     * @return Result<int> The rows deleted or emptied.
     */
    public function forgetConnection(int $connectionId, int $limit): Result
    {
        $rows = $this->rows->forgetConnection($connectionId, $limit);
        if ($rows->isFailure()) {
            return $rows;
        }
        $credits = $this->people->deleteConnectionProviderRoles($connectionId, DetailRole::values(), $limit);
        if ($credits->isFailure()) {
            return $credits;
        }

        return Result::successWithInt($rows->getValue() + $credits->getValue()['credits'], 'Detailed rows forgotten.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
