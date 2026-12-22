<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Files\FileExtension;
use App\Core\Models\MessageAudience;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Paths\TitlePathResolver;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\Web\Http\Request;

/** Resolves the files covered by selected file rows and title folders. */
final readonly class MixedEditSelectionResolver
{
    public function __construct(
        private MediaFileScopeRepository $files,
        private TitlePathResolver $titles,
    ) {}

    /**
     * Expands title folders and optional subtitle file folders into unique file ids, and refuses
     * a selection that holds more files than the limit counts. A file selected by itself is
     * always listed, while a selected folder adds only the files the limit keeps. A request that
     * names no file and no folder gives an empty list, which the dialog answers as nothing
     * selected, and a selection that resolves to no file is refused with the reason, so no
     * dialog opens on zero files.
     *
     * @return Result<list<int>>
     */
    public function resolve(Request $request, string $action, EditFileLimit $limit, bool $includeSubtitleFolders = false): Result
    {
        $ids = [];
        foreach ((array) $request->getQueryParam('file_ids', []) as $rawId) {
            $id = Cast::toInt($rawId, 0);
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        $folders = [];
        foreach ((array) $request->getQueryParam('folder_paths', []) as $rawPath) {
            $path = trim(Cast::toString($rawPath));
            if ($path === '') {
                continue;
            }
            $folders[$path] = $path;
        }

        if ($ids === [] && $folders === []) {
            return Result::successWithArray([]);
        }

        // A selection that holds more counted files than the dialog opens is refused before any
        // path is read, because a selection of the whole Media table took over 2 seconds to read.
        // A selection of no more ids than the limit cannot hold more counted files.
        if (count($ids) > $limit->max) {
            $first = $this->files->firstIdsWithExtension(array_values($ids), $limit->countedExtensions, $limit->max + 1);
            if ($first === null) {
                return Result::databaseFailure('The selected files could not be read.')->withFailureReason(MessageAudience::Reader);
            }
            if (count($first) > $limit->max) {
                return Result::invalidArgumentFailure($limit->refusal($action));
            }
        }

        /** @var array<int, true> $counted */
        $counted = [];
        if ($ids !== []) {
            $read = $this->files->streamLiveFilesByIds(
                array_values($ids),
                static function (int $id, string $path) use (&$ids, &$folders, &$counted, $limit, $includeSubtitleFolders): bool {
                    if ($includeSubtitleFolders && in_array(strtolower(FileExtension::of($path)), SubtitleFormat::EXTENSIONS, true)) {
                        unset($ids[$id]);
                        $folder = dirname($path);
                        $folders[$folder] = $folder;

                        return true;
                    }
                    if ($limit->counts($path)) {
                        $counted[$id] = true;
                    }

                    return true;
                },
            );
            if (!$read) {
                return Result::databaseFailure('The selected files could not be read.')->withFailureReason(MessageAudience::Reader);
            }
        }

        foreach ($folders as $path) {
            if (!$this->titles->isTitleOrBelowPath($path)) {
                return Result::invalidArgumentFailure($action . ' is only available for title folders or folders within them.');
            }
        }

        if (count($counted) > $limit->max) {
            return Result::invalidArgumentFailure($limit->refusal($action));
        }

        if ($folders !== []) {
            $read = $this->files->streamLiveFilesByFolderPaths(
                array_values($folders),
                static function (int $id, string $path) use (&$ids, &$counted, $limit): bool {
                    if (isset($ids[$id]) || !$limit->folderKeeps($path)) {
                        return true;
                    }
                    $ids[$id] = $id;
                    if ($limit->counts($path)) {
                        $counted[$id] = true;
                    }

                    return count($counted) <= $limit->max;
                },
            );
            if (!$read) {
                return Result::databaseFailure('The selected folders could not be read.')->withFailureReason(MessageAudience::Reader);
            }
        }
        if (count($counted) > $limit->max) {
            return Result::invalidArgumentFailure($limit->refusal($action));
        }
        if ($ids === []) {
            return Result::invalidArgumentFailure('No file in this selection is in the library, so ' . $action . ' has nothing to edit.');
        }

        return Result::successWithArray(array_values($ids));
    }
}
