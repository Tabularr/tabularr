<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Library\Identity\PeopleRepository;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\MetadataProvider\Models\MetadataProviderCredit;

/**
 * Decides which titles a metadata provider pass asks credits for, and writes the credits a
 * fetch answered into `media_title_people`. See docs/METADATA_PROVIDERS.md "Provider artwork and
 * credits".
 *
 * A title holding a credit from another source, which today is Plex, takes no provider credits,
 * so the request for it leaves the credits out and costs no byte more. An answer without credits that
 * takes the connection's cast away owes the title a merge where its NFO file names people, because the
 * file's people fill a title nobody else credits.
 */
class MetadataProviderCredits
{
    public function __construct(
        private readonly PeopleRepository $people,
        private readonly MediaTitleOwedMergeRepository $owedMerges,
    ) {}

    /**
     * The titles among `$titleIds` that take provider credits, as a set.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, true>>
     */
    public function titlesWanting(array $titleIds): Result
    {
        $other = $this->people->titleIdsWithOtherCredits($titleIds);
        if ($other->isFailure()) {
            return $other;
        }
        $wanting = array_fill_keys(array_values(array_diff($titleIds, $other->getValue())), true);

        return Result::successWithArray($wanting, 'Titles wanting provider credits read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Replaces a title's provider credits with one connection's answer.
     *
     * @param list<MetadataProviderCredit> $credits
     * @return Result<int> credits written
     */
    public function write(int $mediaTitleId, int $connectionId, array $credits, string $now): Result
    {
        $held = $credits === [] ? $this->people->holdsProviderCredits($mediaTitleId, $connectionId) : Result::successWithBool(false, '', LogLevel::Debug);
        if ($held->isFailure()) {
            return $held;
        }
        $written = $this->people->replaceProviderTitlePeople(
            $mediaTitleId,
            $connectionId,
            array_map(static fn(MetadataProviderCredit $credit): array => [
                'name'                => $credit->name,
                'role_kind'           => $credit->role,
                'character_name'      => $credit->character,
                'provider_person_id'  => $credit->personId,
                'provider_photo_path' => $credit->photoPath,
            ], $credits),
            $now,
        );
        if ($written->isFailure() || !$held->getValue()) {
            return $written;
        }
        $owed = $this->owedMerges->oweWhereNfoFilesNamePeople([$mediaTitleId]);

        return $owed->isFailure() ? $owed : $written;
    }

    /**
     * Deletes the credits one connection wrote for a title.
     *
     * @return Result<array{credits: int, people: int}>
     */
    public function forget(int $mediaTitleId, int $connectionId): Result
    {
        return $this->people->deleteTitleProviderCredits($mediaTitleId, $connectionId);
    }
}
