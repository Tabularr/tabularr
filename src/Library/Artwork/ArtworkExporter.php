<?php

declare(strict_types=1);

namespace App\Library\Artwork;

use App\Config\Model\MediaKind;
use App\Config\Model\MetadataSource;
use App\Core\Files\FileExtension;
use App\Core\Files\FileTransfer;
use App\Core\Files\FileTypeService;
use App\Core\Files\FolderListing;
use App\Core\Files\LongNamePolicy;
use App\Core\Files\TempDirectoryNames;
use App\Core\Files\TransferOptions;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\ImageCache\ArtworkFetchDiagnostics;
use App\ImageCache\ImageBytes;
use App\Library\Cleanup\TrashFolder;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\TrashCopyRole;
use App\Library\Files\TrashRecordHint;
use App\Library\Models\ArtworkKind;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\FilmFileRole;
use App\Library\Scanner\FilmFileRoleParser;
use App\Library\TitleTags\TitleTagPolicyService;

/** Saves one title's original artwork through the library file-transfer boundary. */
final readonly class ArtworkExporter
{
    public function __construct(
        private TitleArtworkResolver $resolver,
        private ArtworkSourceRepository $sources,
        private MediaFileRepository $files,
        private TitlePathResolver $titlePaths,
        private FileTransfer $transfer,
        private TrashPathProvider $trashPaths,
        private ResultHandler $resultHandler,
        private ByteFormatter $bytes,
        private LongNamePolicy $longNamePolicy,
        private FilmFileRoleParser $filmFileRoles,
        private TitleTagPolicyService $titleTagPolicies,
    ) {}

    /** The id of the library title whose folder or file is `$titlePath`, or 0 when no title has it. */
    public function titleIdOf(string $titlePath): int
    {
        return $this->sources->resolveTitle($titlePath)['id'] ?? 0;
    }

    /** @param array<int, string> $files File paths keyed by media file id. */
    public function export(string $titlePath, array $files, ArtworkExportOptions $options, bool $dryRun): ArtworkExportResult
    {
        $title = $this->sources->resolveTitle($titlePath);
        if ($title === null) {
            return new ArtworkExportResult(details: [['text' => 'No title of the library has this folder, so no artwork was saved', 'action' => 'kept']]);
        }
        $progress = new ArtworkExportProgress();
        $kind = $title['kind'];
        $looseFile = is_file(WindowsLongPath::forPhp($titlePath));
        if ($looseFile && $kind !== MediaKind::Movie) {
            return new ArtworkExportResult(details: [['text' => 'The title has no folder of its own, so no artwork was saved', 'action' => 'kept']]);
        }
        $beside = $kind === MediaKind::Movie && ($options->location === 'beside_file' || $looseFile);
        if ($looseFile && $options->location !== 'beside_file') {
            $progress->details[] = ['text' => 'The movie has no title folder of its own, so its artwork is named after the video file', 'action' => 'fact'];
        }
        foreach ($options->kinds as $art) {
            if ($kind === MediaKind::Music && $art !== ArtworkKind::Poster) {
                continue;
            }
            $name = $kind === MediaKind::Music ? $options->albumCoverName : $options->names[$art->value];
            $targets = [];
            if (!$beside) {
                $targets[] = PathNormalizer::join($titlePath, $name);
            } else {
                foreach ($files as $path) {
                    if (FileTypeService::getCategory(FileExtension::of($path)) !== FileTypeService::CATEGORY_VIDEO) {
                        continue;
                    }
                    // Only the film takes an artwork set. An extra and a disc's own clips do not.
                    if ($this->filmFileRoles->parse($path, $titlePath) !== FilmFileRole::Feature) {
                        continue;
                    }
                    $base = pathinfo($path, PATHINFO_FILENAME);
                    $targets[] = PathNormalizer::join(dirname($path), $base . ($art === ArtworkKind::Poster ? '' : '-' . $name));
                }
            }
            $this->exportKind($title['id'], $art, $targets, $options, $dryRun, '', null, $progress, $kind === MediaKind::Music);
        }
        if ($kind === MediaKind::Series && $options->seasonPosters) {
            $seasons = $this->files->findPrimarySeasonsByIds(array_keys($files))->log($this->resultHandler, __METHOD__);
            if ($seasons->isFailure()) {
                $progress->details[] = ['text' => 'No season poster was saved, because the seasons of the files could not be read', 'action' => 'kept'];
            } else {
                if ($seasons->getValue() === []) {
                    $progress->details[] = ['text' => 'No season poster was saved, because no file belongs to a season', 'action' => 'kept'];
                }
                /** @var array<int, array{number: int, folders: array<string, string>}> $groups */
                $groups = [];
                foreach ($seasons->getValue() as $fileId => $season) {
                    $volumeId = $season['volume_id'];
                    $groups[$volumeId] ??= ['number' => $season['season'], 'folders' => []];
                    $folder = $this->seasonDirectory($files[$fileId], $titlePath);
                    if ($folder !== null) {
                        $groups[$volumeId]['folders'][PathNormalizer::onDiskKey($folder)] = $folder;
                    }
                }
                foreach ($groups as $volumeId => $season) {
                    $prefix = 'Season ' . $season['number'] . ': ';
                    if ($season['folders'] === []) {
                        $progress->details[] = ['text' => $prefix . 'The season has no folder of its own, so no poster was saved, because Plex reads season posters only inside a season folder', 'action' => 'kept'];
                        continue;
                    }
                    $targets = array_map(static fn(string $folder): string => PathNormalizer::join($folder, $options->seasonName($season['number'])), array_values($season['folders']));
                    $this->exportKind($title['id'], ArtworkKind::Poster, $targets, $options, $dryRun, $prefix, ['volume' => $volumeId, 'number' => $season['number']], $progress);
                }
            }
        }
        return $progress->build();
    }

    /** The deepest recognized season directory below this title. */
    private function seasonDirectory(string $path, string $titlePath): ?string
    {
        $token = $this->titlePaths->extractSeasonFolder($path);
        if ($token === null) {
            return null;
        }
        $parent = dirname($path);
        while (PathNormalizer::isAncestorOrEqualOnDisk($titlePath, $parent) && !PathNormalizer::equalsOnDisk($titlePath, $parent)) {
            if (basename($parent) === $token) {
                return $parent;
            }
            $parent = dirname($parent);
        }
        return null;
    }

    /**
     * Fetches one kind once and installs it at every requested basename.
     *
     * @param list<string> $targets
     * @param array{volume: int, number: int}|null $season The season whose poster this is, or null for the title's image.
     */
    private function exportKind(int $titleId, ArtworkKind $kind, array $targets, ArtworkExportOptions $options, bool $dryRun, string $prefix, ?array $season, ArtworkExportProgress $progress, bool $album = false): void
    {
        $volumeId = $season['volume'] ?? null;
        if ($targets === []) {
            return;
        }
        $label = match ($kind) {
            ArtworkKind::Poster => $album ? 'album cover' : ($volumeId === null ? 'poster' : 'season poster'), ArtworkKind::Fanart => 'background', ArtworkKind::Banner => 'banner', ArtworkKind::ClearLogo => 'clear logo', ArtworkKind::SquareArt => 'square art',
        };
        $pending = [];
        foreach ($targets as $target) {
            $existing = $this->existingFiles($target, $album);
            if ($existing === null) {
                $progress->details[] = ['text' => $prefix . 'The ' . $label . ' was not written, because the folder ' . basename(dirname($target)) . ' could not be read', 'action' => 'kept'];
                continue;
            }
            if ($existing !== [] && $options->existingFiles === 'skip') {
                $progress->details[] = ['text' => $prefix . 'Kept the existing ' . ListWords::joined(array_map(basename(...), $existing)), 'action' => 'kept'];
                continue;
            }
            $protection = $this->protectionOf($existing);
            if ($protection !== null) {
                $progress->details[] = ['text' => $prefix . 'Kept the existing ' . ListWords::joined(array_map(basename(...), $existing)) . ', ' . $protection, 'action' => 'kept'];
                continue;
            }
            $pending[$target] = $existing;
        }
        if ($pending === []) {
            return;
        }
        if ($volumeId !== null && $options->source === MetadataSource::SERVARR) {
            $progress->details[] = ['text' => $prefix . 'Media managers have no season posters', 'action' => 'kept'];
            return;
        }
        $diagnostics = new ArtworkFetchDiagnostics();
        $source = $options->source === ArtworkExportOptions::AUTOMATIC ? null : $options->source;
        $resolved = $this->resolve($titleId, $kind, $source, $season, $diagnostics);
        foreach ($diagnostics->errors as $error) {
            $progress->details[] = ['text' => $prefix . $error, 'action' => 'fact'];
        }
        // A source that did not answer may hold the image, so nothing lower stands in for it.
        if ($resolved === null && $album && $source === null && $diagnostics->errors === []) {
            // An image in the album folder is already its cover, so neither it nor the copy embedded
            // in the music is written over it. The folder is asked first, because a cover that came
            // after the last scan is in no row yet.
            $inFolder = array_merge(...array_values($pending));
            $folderCover = $inFolder === [] ? $this->resolver->folderCover($titleId) : null;
            if ($folderCover !== null && !$folderCover['embedded']) {
                $inFolder = [$folderCover['path']];
            }
            if ($inFolder !== []) {
                $progress->details[] = ['text' => $prefix . 'Kept the existing ' . ListWords::joined(array_map(basename(...), $inFolder)) . ', because no other source has an album cover', 'action' => 'kept'];
                return;
            }
            $folderDiagnostics = new ArtworkFetchDiagnostics();
            $resolved = $folderCover === null ? null : $this->resolver->resolveFromFolder($titleId, $folderDiagnostics);
            $unread = [...$folderDiagnostics->errors, ...$folderDiagnostics->unreadable];
            foreach ($unread as $reason) {
                $progress->details[] = ['text' => $prefix . $reason, 'action' => 'kept'];
            }
            if ($unread !== []) {
                return;
            }
        }
        if ($resolved === null) {
            // A source that did not answer may hold the image, so the report does not say that none has it.
            $message = match (true) {
                $diagnostics->errors !== [] => 'The ' . $label . ' was not written, because ' . ListWords::joined($diagnostics->sources) . ', which may have it, did not answer',
                $source === null => 'No ' . $label . ' on any source',
                default => ArtworkExportOptions::sourceLabel($source) . ' has no ' . $label,
            };
            $progress->details[] = ['text' => $prefix . $message, 'action' => 'kept'];
            return;
        }
        $image = ImageBytes::inspect($resolved->image->body);
        if ($image->extension === null) {
            $progress->details[] = ['text' => $prefix . $image->format . ' from ' . $resolved->sourceName . ' was not written, because Plex cannot read it', 'action' => 'kept'];
            return;
        }
        foreach ($pending as $base => $existing) {
            $path = $base . '.' . $image->extension;
            if ($options->existingFiles === 'different' && count($existing) === 1 && @file_get_contents(WindowsLongPath::forPhp($existing[0])) === $resolved->image->body) {
                $progress->details[] = ['text' => $prefix . 'Kept the existing ' . basename($existing[0]) . ', because it is the same image', 'action' => 'kept'];
                continue;
            }
            // Artwork names must retain their server convention or their pairing with the video.
            $fits = $this->longNamePolicy->fit($path, pairedSidecar: true)->log($this->resultHandler, __METHOD__);
            if ($fits->isFailure()) {
                $progress->failed = true;
                $progress->details[] = ['text' => $prefix . 'Could not write ' . basename($path) . ': ' . $fits->getMessage(), 'action' => 'fact'];
                continue;
            }
            // A file of the same name is replaced by the new one, and any other name is traded for it.
            $traded = $existing === [] || $existing === [$path] ? '' : ListWords::joined(array_map(basename(...), $existing)) . ' with ';
            if ($dryRun) {
                $progress->wouldWrite = true;
                $progress->details[] = ['text' => $prefix . ($existing === [] ? 'Would write ' : 'Would replace ' . $traded) . basename($path) . ' from ' . $resolved->sourceName, 'action' => 'fact'];
                continue;
            }
            if (!$this->install($path, $existing, $resolved->image->body, $prefix, $progress)) {
                $progress->failed = true;
                continue;
            }
            $progress->written[] = $path;
            $progress->details[] = ['text' => $prefix . ($existing === [] ? 'Wrote ' : 'Replaced ' . $traded) . basename($path) . ' from ' . $resolved->sourceName . ', ' . $image->width . ' × ' . $image->height . ', ' . $this->bytes->format(strlen($resolved->image->body)), 'action' => $existing === [] ? 'added' : 'changed'];
        }
    }

    /**
     * The image of one kind from the source the export names, or with Automatic from the first source
     * that has it: the media managers and media servers in the title's order, then the metadata
     * providers in theirs, as the pages show it. An album's cover from its own folder comes after
     * them, and {@see exportKind()} asks for it. When a media manager or media server did not answer,
     * no provider is asked, because the image it may hold would be the title's, and a provider's
     * image written in its place stays in the folder.
     *
     * @param array{volume: int, number: int}|null $season
     */
    private function resolve(int $titleId, ArtworkKind $kind, ?string $source, ?array $season, ArtworkFetchDiagnostics $diagnostics): ?ResolvedArtwork
    {
        $provider = $source !== null && ArtworkExportOptions::isProvider($source);
        $fromSources = $provider ? null : match ($season) {
            null    => $this->resolver->resolve($titleId, $kind, true, $source, $diagnostics),
            default => $this->resolver->resolveSeason($season['volume'], $source, $diagnostics, $titleId, true),
        };
        if ($fromSources !== null || ($source !== null && !$provider) || $diagnostics->errors !== []) {
            return $fromSources;
        }

        return $season === null
            ? $this->resolver->resolveFromProvidersForFiles($titleId, $kind, $diagnostics, true, $source)
            : $this->resolver->resolveSeasonFromProvidersForFiles($titleId, $season['number'], $diagnostics, true, $source);
    }

    /**
     * Why a safety policy keeps these images from being replaced, or null. Policies that cannot
     * be read keep them too.
     *
     * @param list<string> $existing
     */
    private function protectionOf(array $existing): ?string
    {
        foreach ($existing as $path) {
            $protection = $this->titleTagPolicies->protectionFromReplacement($path)->log($this->resultHandler, __METHOD__);
            if ($protection->isFailure()) {
                return 'because the safety policies could not be read';
            }
            $named = $protection->getValue();
            if ($named !== null) {
                return 'protected by the safety policy "' . $named->policyName . '"';
            }
        }

        return null;
    }

    /**
     * Writes the new image beside the folder's images, then trashes the ones it replaces and
     * moves it into place. A failed write leaves every old image where it was, and a failed
     * move puts the trashed ones back. The report names an image that could not be put back.
     *
     * @param list<string> $existing
     */
    private function install(string $path, array $existing, string $body, string $prefix, ArtworkExportProgress $progress): bool
    {
        $tempDir = TempDirectoryNames::outputTempDirectoryFor(dirname($path));
        $tempImage = $tempDir . '/' . TempDirectoryNames::waitingNameOf($path);
        $failed = static function (string $text) use ($progress, $prefix): bool {
            $progress->details[] = ['text' => $prefix . $text, 'action' => 'fact'];

            return false;
        };
        $workFolder = $this->transfer->createDirectory($tempDir, 'work folder')->log($this->resultHandler, __METHOD__);
        if ($workFolder->isFailure()) {
            return $failed('Could not write ' . basename($path) . ': ' . $workFolder->getMessage());
        }
        try {
            $saved = $this->transfer->writeFile($tempImage, $body, TransferOptions::labeled('write-artwork-files'))->log($this->resultHandler, __METHOD__);
            if ($saved->isFailure()) {
                return $failed('Could not write ' . basename($path) . ': ' . $saved->getMessage());
            }
            // Every image the new one replaces goes to the trash, the one of the same name
            // included, so Restore in the trash brings any of them back.
            $trashed = [];
            foreach ($existing as $old) {
                $moved = $this->trash($old, $path)->log($this->resultHandler, __METHOD__);
                if ($moved->isFailure()) {
                    $this->putBack($trashed, $failed);
                    return $failed('Could not move ' . basename($old) . ' to the trash: ' . $moved->getMessage());
                }
                $trashed[$old] = $moved->getValue();
            }
            $installed = $this->transfer->rename($tempImage, $path)->log($this->resultHandler, __METHOD__);
            if ($installed->isFailure()) {
                $this->putBack($trashed, $failed);
                return $failed('Could not write ' . basename($path) . ': ' . $installed->getMessage());
            }
            $progress->trashed = [...$progress->trashed, ...$trashed];

            return true;
        } finally {
            if (is_file(WindowsLongPath::forPhp($tempImage))) {
                @unlink(WindowsLongPath::forPhp($tempImage));
            }
            $this->transfer->removeEmptyWaitingFolder($tempDir);
        }
    }

    /**
     * Moves one image to its trash path, set aside for the image that takes `$takenBy`.
     *
     * @return Result<string> The trash path it now lies at.
     */
    private function trash(string $old, string $takenBy): Result
    {
        $setAside = new TrashRecordHint(role: TrashCopyRole::REPLACED, originalPath: $old, takenBy: $takenBy);
        $target = $this->trashPaths->getTrashFile($old, TrashFolder::ofTheRun(), $setAside)->log($this->resultHandler, __METHOD__);
        if ($target->isFailure()) {
            return $target;
        }
        $folder = $this->transfer->createDirectory(dirname($target->getValue()))->log($this->resultHandler, __METHOD__);
        if ($folder->isFailure()) {
            return Result::fileSystemFailure('the artwork trash folder could not be created')->withCause($folder);
        }
        $moved = $this->transfer->move($old, $target->getValue(), TransferOptions::labeled('trash-artwork'))->log($this->resultHandler, __METHOD__);

        return $moved->isFailure() ? $moved : Result::successWithString($target->getValue());
    }

    /**
     * @param array<string, string> $trashed Trash paths keyed by the place each image came from.
     * @param \Closure(string): bool $failed Adds a line to the report.
     */
    private function putBack(array $trashed, \Closure $failed): void
    {
        foreach ($trashed as $old => $trashPath) {
            $back = $this->transfer->move($trashPath, $old, TransferOptions::labeled('restore-artwork'))->log($this->resultHandler, __METHOD__);
            if ($back->isFailure()) {
                $failed(basename($old) . ' could not be put back, so it is still in the trash: ' . $back->getMessage());
            }
        }
    }

    /**
     * All accepted image extensions matching this basename under filesystem equality. For an album,
     * every image in the folder named in {@see ArtworkSourceRepository::FOLDER_COVER_NAMES} counts
     * too, whatever name the export writes, because a media server reads each of them as the album's
     * cover and a second one beside it could show another picture. It is null for a folder that could
     * not be listed, which may hold an image nobody saw.
     *
     * @return list<string>|null
     */
    private function existingFiles(string $base, bool $album): ?array
    {
        $directory = dirname($base);
        $entries = @FolderListing::scan(WindowsLongPath::forPhp($directory));
        if ($entries === false) {
            return null;
        }
        $found = [];
        foreach ($entries as $entry) {
            $extension = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
            if (!in_array($extension, ['jpg', 'jpeg', 'png', 'tbn'], true)) {
                continue;
            }
            $path = PathNormalizer::join($directory, $entry);
            $isTarget = PathNormalizer::equalsOnDisk(PathNormalizer::join($directory, pathinfo($entry, PATHINFO_FILENAME)), $base);
            $isCover = $album && in_array(strtolower($entry), ArtworkSourceRepository::FOLDER_COVER_NAMES, true);
            if (($isTarget || $isCover) && is_file(WindowsLongPath::forPhp($path))) {
                $found[] = $path;
            }
        }
        sort($found);
        return $found;
    }
}
