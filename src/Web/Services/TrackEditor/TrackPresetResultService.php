<?php

declare(strict_types=1);

namespace App\Web\Services\TrackEditor;

use App\Core\Files\FileExtension;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaProcessing\Formats\VideoContainers;
use App\Tasks\SubtitleApply\SubtitleApplyGates;
use App\Tasks\TrackEdit\Compiler\TrackRecipeV2Compiler;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Parser;
use App\Tasks\TrackEdit\TrackEditConversion;
use App\Tasks\TrackEdit\TrackFileSnapshot;
use App\Tasks\TrackEdit\TrackSnapshotService;

/**
 * Compiles an unsaved recipe on one file with the compiler the launch uses, for the Tracks
 * Preset Builder's result panel.
 *
 * A recipe the parser refuses, such as a template typed halfway, is a state the builder
 * passes through while someone types, so its failure is logged at debug.
 *
 * @phpstan-import-type ResultView from TrackPresetResultPresenter
 * @phpstan-import-type HandEdit from TrackHandEdits
 */
final class TrackPresetResultService
{
    private const array CONTAINERS = VideoContainers::EDIT_TRACKS;

    public function __construct(
        private readonly MediaFileRepository $mediaFileRepository,
        private readonly MediaInfoRepository $mediainfoRepository,
        private readonly TrackSnapshotService $trackSnapshotService,
        private readonly TrackRecipeV2Parser $trackRecipeParser,
        private readonly TrackRecipeV2Compiler $trackRecipeCompiler,
        private readonly TrackPresetResultPresenter $presenter,
        private readonly LanguageUtils $languageUtils,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * @param array<string, mixed> $recipe
     * @param array<int, HandEdit> $handEdits the hand edits Edit Tracks holds for the file, by stream order
     * @return Result<ResultView>
     */
    public function result(array $recipe, int $mediaFileId, array $handEdits = []): Result
    {
        $parsed = $this->trackRecipeParser->parse($recipe);
        if ($parsed->isFailure()) {
            return Result::invalidArgumentFailure('This preset cannot run yet. ' . ReaderMessage::of($parsed), LogLevel::Debug)->withCause($parsed)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $snapshot = $this->snapshot($mediaFileId);
        if ($snapshot->isFailure()) {
            return $snapshot;
        }
        $recipeObject = $parsed->getValue();
        $languageNames = $this->languageUtils->trackTitleNameMap();
        $preview = $this->trackRecipeCompiler->compile($snapshot->getValue(), [$recipeObject], $languageNames);

        return Result::successWithArray(
            $this->presenter->present($snapshot->getValue(), $preview, $recipeObject, $languageNames, $handEdits),
            'Compiled the result panel.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<TrackFileSnapshot> */
    private function snapshot(int $mediaFileId): Result
    {
        $read = $mediaFileId > 0 ? $this->mediaFileRepository->findFileById($mediaFileId) : null;
        if ($read?->isFailure() === true) {
            return $read;
        }
        $file = $read?->getValue();
        if ($file === null || $file->deletedAt !== null) {
            return Result::fileNotFoundFailure('This file is no longer in the library.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
        }
        $container = strtolower(FileExtension::of($file->filePath));
        if (!in_array($container, self::CONTAINERS, true) && !TrackEditConversion::isUnsupportedVideo($file->filePath)) {
            return Result::invalidFileExtensionFailure(SubtitleApplyGates::TRACK_EDIT_CONTAINER, LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
        }
        $record = $this->mediainfoRepository->findRecordByMediaFileId($mediaFileId)->log($this->resultHandler, __METHOD__);
        $mediainfo = $record->isSuccess() ? $record->getValue() : null;
        if (!$mediainfo instanceof MediaInfoRecord) {
            return Result::invalidMetadataFailure('This file has no track information yet. Scan it first.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
        }

        $snapshot = $this->trackSnapshotService
            ->fromMediaInfo($mediainfo, $mediaFileId, $file->filePath, $container, $file->originalLanguage)
            ->log($this->resultHandler, __METHOD__);

        return $snapshot->isFailure() ? $snapshot : Result::successWithObject($snapshot->getValue()->asEdited());
    }
}
