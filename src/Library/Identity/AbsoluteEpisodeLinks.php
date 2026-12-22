<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Files\FileTypeService;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\RowCast;
use App\Library\Scanner\AbsoluteEpisodeName;

/**
 * Joins the videos of a series named in absolute numbers, such as `Show - 076 - Title.mkv`, to the
 * episodes Sonarr gave those numbers.
 *
 * A scan gives such a video an item of its own where no episode holds its number yet, as on the scan
 * that finds a show before Sonarr's episodes are read. Sonarr's sync calls this once it has written a
 * series' episodes, so each of those videos joins its episodes from then on, as a video the scan found
 * later does at once through {@see MediaItemIdentityResolver}. A video whose number no episode holds,
 * or two do, keeps its own item, and nothing is created, which is also why a name in four digits, such
 * as `Show - 2019 - Title.mkv`, joins an episode only where Sonarr gave one that absolute number.
 */
class AbsoluteEpisodeLinks
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        private readonly LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly MediaIdentityRepository $mediaIdentityRepository,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Joins the title's videos that hold no episode and are named in absolute numbers that its episodes hold.
     *
     * @return Result<list<int>> The episodes that gained a video.
     */
    public function linkTitle(int $titleId, string $now): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT mi.id, mf.filename, mf.file_extension
               FROM media_items mi
              CROSS JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
              WHERE mi.media_title_id = :title AND mi.kind = :media
                AND NOT EXISTS (SELECT 1 FROM media_entry_items mei WHERE mei.media_item_id = mi.id)
              ORDER BY mi.id, mf.id',
            [':title' => [$titleId, SQLITE3_INTEGER], ':media' => [MediaItemKind::MEDIA, SQLITE3_TEXT]],
            'videos named in absolute numbers',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        // An item's videos are its versions and parts, so they have to name the same numbers.
        $numbers = [];
        foreach ($rows->getValue() as $row) {
            if (!FileTypeService::isPrimaryMediaExtension(RowCast::string($row['file_extension'] ?? null))) {
                continue;
            }
            $itemId = RowCast::int($row['id'] ?? null);
            $named = AbsoluteEpisodeName::heldOf(RowCast::string($row['filename'] ?? null));
            $numbers[$itemId] = !array_key_exists($itemId, $numbers) || $numbers[$itemId] === $named ? $named : [];
        }
        $linked = [];
        foreach (array_filter($numbers) as $itemId => $absolute) {
            $entries = $this->mediaIdentityRepository->findEntriesByAbsoluteNumbers($titleId, $absolute);
            if ($entries->isFailure()) {
                return $entries;
            }
            if ($entries->getValue() === []) {
                continue;
            }
            $written = $this->mediaIdentityRepository->replaceItemEntryLinks($itemId, $titleId, $entries->getValue(), $now);
            if ($written->isFailure()) {
                return Result::databaseFailure($written->getMessage())->withCategory(LogCategory::forClass(self::class));
            }
            array_push($linked, ...$entries->getValue());
        }
        if ($linked !== []) {
            $this->logger->debug(self::joinedLine(count($linked), $titleId), LogCategory::forClass(self::class));
        }

        return Result::successWithArray($linked, 'Videos named in absolute numbers joined.', LogLevel::Debug);
    }

    /** The line of the videos named in absolute numbers that were joined to their episodes. */
    private static function joinedLine(int $videos, int $titleId): string
    {
        return sprintf('Joined %s named in absolute numbers of title %d to %s episodes.', CountFormatter::withNoun($videos, 'video', 'videos'), $titleId, CountFormatter::noun($videos, 'its', 'their'));
    }
}
