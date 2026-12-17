<?php

declare(strict_types=1);

namespace App\Library\Files;

use App\Config\Model\MediaKind;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Library\Extensions\FileTypeService;

/**
 * The audio files of the title a file belongs to, which for an album are its songs, for the music
 * tag tasks that treat an album as a whole: Write ReplayGain Tags measures the album's loudness over
 * all of them, whichever of them a run was given.
 *
 * An audio file is one whose extension the audio category of {@see FileTypeService} holds, so a
 * series' theme song is the only audio file of its title, and the videos are not.
 */
class TitleAudioFiles
{
    /** The most songs one title gives, past the largest box set a library holds. */
    private const int MOST_FILES = 5000;

    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, SqliteRunnerFactory $runnerFactory, LoggerInterface $logger)
    {
        /** @var SqliteConnection $db */
        $db = $mainDatabase->getDb();
        $this->runner = $runnerFactory->createStatementRunner($db, $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * The title of a file, its kind and folder, and the paths of its title's live audio files in path
     * order, the file's own path included, or title 0 and no files when the file belongs to no title.
     *
     * @return Result<array{titleId: int, kind: ?MediaKind, titlePath: string, files: list<string>}>
     */
    public function ofFile(int $mediaFileId): Result
    {
        $audio = FileTypeService::extensionsIn(FileTypeService::CATEGORY_AUDIO);
        if ($audio === []) {
            return Result::successWithArray(['titleId' => 0, 'kind' => null, 'titlePath' => '', 'files' => []], '', LogLevel::Debug);
        }
        $extensions = SqlFragment::placeholders($audio, new SqlPlaceholderAllocator('e'), SQLITE3_TEXT);
        $fetch = $this->runner->fetchAll(
            'SELECT mi.media_title_id AS title_id, mt.kind, mt.title_path, songs.file_path
               FROM media_files mf
               JOIN media_items mi ON mi.id = mf.media_item_id
               JOIN media_titles mt ON mt.id = mi.media_title_id
               JOIN media_items siblings ON siblings.media_title_id = mi.media_title_id
               JOIN media_files songs ON songs.media_item_id = siblings.id AND songs.deleted_at IS NULL
              WHERE mf.id = :id AND LOWER(songs.file_extension) IN (' . $extensions->sql . ')
              ORDER BY songs.file_path
              LIMIT ' . self::MOST_FILES,
            [':id' => [$mediaFileId, SQLITE3_INTEGER]] + $extensions->bindings,
            __FUNCTION__,
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }
        $rows = $fetch->getValue();
        return Result::successWithArray([
            'titleId' => $rows === [] ? 0 : RowCast::int($rows[0]['title_id'] ?? null),
            'kind' => $rows === [] ? null : MediaKind::fromTitleKind(RowCast::string($rows[0]['kind'] ?? null)),
            'titlePath' => $rows === [] ? '' : RowCast::string($rows[0]['title_path'] ?? null),
            'files' => array_map(static fn(array $row): string => RowCast::string($row['file_path'] ?? null), $rows),
        ], '', LogLevel::Debug);
    }
}
