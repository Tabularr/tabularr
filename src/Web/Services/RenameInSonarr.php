<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\MediaManagerFileRenamer;
use App\MediaManager\MediaManagerFileRenamers;
use App\MediaManager\MediaManagerNoItemReason;
use App\MediaManager\MediaManagerTitles;
use App\MediaManager\Models\MediaManagerRenameAdjustments;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use App\MetadataProvider\EpisodeMap\FileNamedOtherwise;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Rename\MediaManagerPartEndings;
use App\Tasks\User\Rename\RenameFilesInMediaManager;
use App\Web\Presenters\RenameInSonarrPreview;
use App\Web\Presenters\RenameInSonarrRow;

/**
 * Rename in Sonarr, which the button beside an Episode Matching card's warning of the files named
 * for other episodes opens: the names Sonarr would give the files of a series named for other
 * episodes than the ones it has them under, read from Sonarr's own rename preview, and Rename Files
 * in Media Manager started on those files alone.
 *
 * Sonarr's placement of each file is the check, so every file whose name is out of date is listed
 * with the name Sonarr gives its episode, whatever a person answered about it. Opening the dialog
 * asks Sonarr for the names, and where it would rename none of the files also whether it renames files
 * at all, and a page asks it nothing.
 */
final readonly class RenameInSonarr
{
    public function __construct(
        private EpisodeMapRepository $map,
        private TitlePathResolver $titlePaths,
        private MediaManagerTitles $titles,
        private MediaManagerFileRenamers $renamers,
        private TaskHandler $taskHandler,
        private TaskRegistry $taskRegistry,
        private ResultHandler $resultHandler,
        private ?HostPlatform $platform = null,
    ) {}

    /**
     * What the dialog lists for the series, from Sonarr's rename preview.
     *
     * @return Result<RenameInSonarrPreview>
     */
    public function preview(int $titleId): Result
    {
        $files = $this->files($titleId);
        if ($files->isFailure()) {
            return $files;
        }
        if ($files->getValue() === []) {
            return Result::successWithObject(RenameInSonarrPreview::none(), 'No file to rename in Sonarr.', LogLevel::Debug);
        }
        $first = $files->getValue()[0];
        $resolved = $this->titles->resolveTitle($this->titlePaths->getTitlePath($first->path))->log($this->resultHandler, __METHOD__);
        if ($resolved->getFailureReason() === MediaManagerNoItemReason::NotMatched) {
            // Sonarr answered that it holds no such series, as after a person deleted it there since the last sync.
            return Result::successWithObject(RenameInSonarrPreview::notHeld(), 'Sonarr no longer holds the series.', LogLevel::Notice);
        }
        $renamer = $resolved->isSuccess() ? $this->renamers->forType($resolved->getValue()->type()) : null;
        if (!$renamer instanceof MediaManagerFileRenamer) {
            return Result::successWithObject(RenameInSonarrPreview::noAnswer(), 'Sonarr gave no title to rename in.', LogLevel::Notice);
        }
        $plan = $renamer->planRenames(
            $resolved->getValue(),
            array_map(static fn(FileNamedOtherwise $file): TaskRunFile => new TaskRunFile($file->path), $files->getValue()),
            new MediaManagerRenameAdjustments(),
            false,
        )->log($this->resultHandler, __METHOD__);
        if ($plan->isFailure()) {
            return Result::successWithObject(RenameInSonarrPreview::noAnswer(), 'Sonarr gave no rename preview.', LogLevel::Notice);
        }
        // The names Rename Files in Media Manager writes, which keep a part ending Sonarr leaves out.
        $planned = MediaManagerPartEndings::kept($plan->getValue(), array_map(static fn(FileNamedOtherwise $file): string => $file->path, $files->getValue()));
        $rows = [];
        foreach ($files->getValue() as $file) {
            $rename = $planned[$file->path] ?? null;
            $newName = $rename === null ? '' : ($rename->skipReason === null ? PathNormalizer::baseName($rename->newPath, $this->platform) : '');
            $rows[] = new RenameInSonarrRow($file->fileId, $file->fileName, $newName, $rename !== null ? $rename->skipReason ?? '' : '');
        }

        // Sonarr's preview is the same empty one where each name is right and where it renames no file at all, so only then is it asked which.
        $keepsNames = array_all($rows, static fn(RenameInSonarrRow $row): bool => $row->newName === '') && $renamer->renamesFiles($resolved->getValue()) === false;

        return Result::successWithObject(new RenameInSonarrPreview($rows, keepsNames: $keepsNames), NameMark::fromStars('*Rename in Sonarr* previewed.'), LogLevel::Debug);
    }

    /**
     * Starts Rename Files in Media Manager on these files of the series, among those the dialog
     * would list now, never on another file of it. It asks Sonarr again, because the list the
     * person saw can be older than a change made in Sonarr since. The answer holds the files queued
     * and its run, and how many of the files asked for were left out, so the dialog can say so, because it no
     * longer shows its list.
     *
     * @param list<int> $fileIds
     * @return Result<array{queued: list<int>, left: int, job: int}>
     */
    public function start(int $titleId, array $fileIds): Result
    {
        $preview = $this->preview($titleId);
        if ($preview->isFailure()) {
            return $preview;
        }
        $now = $preview->getValue();
        $ids = array_values(array_intersect($now->renamedIds(), $fileIds));
        if ($ids === []) {
            return Result::invalidArgumentFailure($now->emptyText() !== '' ? $now->emptyText() : 'No file of this series is left to rename in Sonarr.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $launched = $this->taskHandler->launch([
            'task_key'       => $this->taskRegistry->keyFor(RenameFilesInMediaManager::class),
            'media_file_ids' => $ids,
            'trigger_source' => 'manual',
        ]);

        if ($launched->isFailure()) {
            return $launched;
        }
        $launch = $launched->getValue();

        return Result::successWithArray(['queued' => $ids, 'left' => count(array_unique($fileIds)) - count($ids), 'job' => Cast::toInt(is_array($launch) ? $launch['job_id'] ?? 0 : 0)], NameMark::fromStars('*Rename in Sonarr* queued.'), LogLevel::Debug);
    }

    /** @return Result<list<FileNamedOtherwise>> */
    private function files(int $titleId): Result
    {
        $files = $this->map->namedOtherwiseFiles([$titleId]);

        return $files->isFailure()
            ? Result::databaseFailure('The files of the series could not be read.')->withCategory(LogCategory::forClass(self::class))
            : Result::successWithArray($files->getValue()[$titleId] ?? [], 'Files to rename in Sonarr read.', LogLevel::Debug);
    }
}
