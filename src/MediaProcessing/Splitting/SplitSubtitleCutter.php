<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

use App\Core\Files\FileExtension;
use App\Core\Files\FileTransfer;
use App\Core\Files\FileTypeService;
use App\Core\Files\FolderListing;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\SidecarFiles;
use App\MediaProcessing\Subtitles\SubtitleBytes;
use App\MediaProcessing\Subtitles\Timing\PgsCutter;
use App\MediaProcessing\Subtitles\Timing\SubtitleRetimer;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncChange;
use App\MediaProcessing\Subtitles\Timing\VobSubCutter;

/**
 * Cuts the subtitle of a multi-episode video at the cuts of its parts, so each part gets the
 * cues of its own stretch, moved to start where the part starts.
 *
 * A part runs from the picture ffmpeg started it on to the one the next part starts on, so the
 * subtitle follows the keyframe each cut moved to rather than the time the cut was asked for, and it
 * is moved by as long as the part takes to show that picture. A cue across a cut is kept in both parts and ends or
 * starts at the cut, so no line goes missing at either side. Every byte but the cue times is
 * kept, as {@see SubtitleRetimer} keeps it. A PGS file and a VobSub pair hold pictures, which
 * {@see PgsCutter} and {@see VobSubCutter} cut the same way, with every byte of a kept picture.
 */
class SplitSubtitleCutter
{
    public function __construct(
        private readonly SubtitleRetimer        $retimer,
        private readonly PgsCutter              $pgsCutter,
        private readonly VobSubCutter           $vobSubCutter,
        private readonly SidecarFiles           $sidecarFiles,
        private readonly FileTransfer           $fileTransfer,
        private readonly OutputTempPathProvider $outputTemps,
        private readonly ResultHandler          $resultHandler,
        private readonly LoggerInterface        $logger,
    ) {}

    /**
     * The subtitle files of the video now, beside it and in its `Subs` folder, each with whether
     * it can be cut, or a failure when the video's folder cannot be listed.
     *
     * @return Result<list<SplitSubtitleFile>>
     */
    public function filesOf(string $videoPath): Result
    {
        $names = $this->sidecarFiles->folderNames(dirname($videoPath))->log($this->resultHandler, __METHOD__);
        if ($names->isFailure()) {
            return $names;
        }

        return Result::successWithArray(
            [...self::filesBeside($videoPath, $names->getValue()), ...self::filesInSubs($videoPath, $names->getValue())],
            '',
            LogLevel::Debug,
        );
    }

    /**
     * The subtitle files among the folder's names that belong to the video, in folder order,
     * each with whether it can be cut: the ones whose names start with the video's, and, when the
     * folder holds no other video, the ones whose names name no episode, such as `English.srt`.
     * A name such as `Show S01E03.en.srt` is another episode's, whose video is not there.
     *
     * @param list<string> $folderNames The names of the files in the video's folder.
     * @return list<SplitSubtitleFile>
     */
    public static function filesBeside(string $videoPath, array $folderNames): array
    {
        $video = basename($videoPath);
        $stem = SidecarFiles::stem($video);
        $named = SidecarFiles::sidecarNames($video, $folderNames);
        $soleVideo = self::isTheOnlyVideo($video, $folderNames);
        $files = [];
        foreach ($folderNames as $name) {
            if (!self::isSubtitle($name)) {
                continue;
            }
            if (in_array($name, $named, true)) {
                $suffix = substr($name, strlen($stem));
            } elseif ($soleVideo && !self::namesAnEpisode($name)) {
                $suffix = '.' . $name;
            } else {
                continue;
            }
            $files[] = self::file(dirname($videoPath), $name, $folderNames, $suffix, null);
        }

        return $files;
    }

    /**
     * The subtitle files of the video in its folder's `Subs` folder: every one in the folder
     * named as the video there, and, when the video's folder holds no other video, every one
     * directly in `Subs` whose name names no episode. A folder that cannot be listed has none.
     *
     * @param list<string> $folderNames The names of the files in the video's folder.
     * @return list<SplitSubtitleFile>
     */
    public static function filesInSubs(string $videoPath, array $folderNames): array
    {
        $directory = dirname($videoPath);
        $subs = SidecarFiles::subsFolder($directory);
        if ($subs === null) {
            return [];
        }
        $video = basename($videoPath);
        $files = [];
        $places = [$subs . '/' . SidecarFiles::stem($video)];
        if (self::isTheOnlyVideo($video, $folderNames)) {
            $places[] = $subs;
        }
        foreach ($places as $place) {
            $folder = PathNormalizer::join($directory, $place);
            $names = self::fileNames($folder);
            foreach ($names as $name) {
                if (self::isSubtitle($name) && ($place !== $subs || !self::namesAnEpisode($name))) {
                    $files[] = self::file($folder, $name, $names, '', $subs);
                }
            }
        }

        return $files;
    }

    /** Whether the name is a subtitle's, by its extension. */
    private static function isSubtitle(string $name): bool
    {
        return FileTypeService::getCategory(strtolower(FileExtension::of($name))) === FileTypeService::CATEGORY_SUBTITLE;
    }

    /** Whether the name carries an episode number, such as `S01E03` or `1x03`. */
    private static function namesAnEpisode(string $name): bool
    {
        return preg_match('/(?:^|[^a-z0-9])(?:s\d{1,4}[ ._-]?e\d{1,4}|\d{1,2}x\d{2,3})(?:[^a-z0-9]|$)/i', $name) === 1;
    }

    /** @param list<string> $folderNames */
    private static function isTheOnlyVideo(string $video, array $folderNames): bool
    {
        return array_all($folderNames, static fn(string $name): bool => $name === $video || !SidecarFiles::isVideo($name));
    }

    /**
     * The subtitle file with this name in the folder, with its VobSub partner when the folder holds
     * the other file of the pair.
     *
     * @param list<string> $folderNames
     */
    private static function file(string $folder, string $name, array $folderNames, string $suffix, ?string $subsFolder): SplitSubtitleFile
    {
        $extension = strtolower(FileExtension::of($name));
        $partnerName = match ($extension) {
            'idx' => self::sibling($name, 'sub', $folderNames),
            'sub' => self::sibling($name, 'idx', $folderNames),
            default => null,
        };
        $partner = $partnerName === null ? null : PathNormalizer::join($folder, $partnerName);

        return new SplitSubtitleFile(
            PathNormalizer::join($folder, $name),
            $suffix,
            SubtitleRetimer::canRetime($extension) || $extension === 'sup' || $partner !== null,
            $partner,
            $subsFolder,
        );
    }

    /**
     * The name of the file with the same name and this other extension, in any case, or null.
     *
     * @param list<string> $folderNames
     */
    private static function sibling(string $name, string $extension, array $folderNames): ?string
    {
        $stem = strtolower(pathinfo($name, PATHINFO_FILENAME));

        return array_find($folderNames, static fn(string $other): bool => strtolower(pathinfo($other, PATHINFO_FILENAME)) === $stem
            && strtolower(pathinfo($other, PATHINFO_EXTENSION)) === $extension) ?? null;
    }

    /**
     * The names of the regular files in a folder, or none when it cannot be listed.
     *
     * @return list<string>
     */
    public static function fileNames(string $folder): array
    {
        $names = [];
        foreach (@FolderListing::scan(WindowsLongPath::forPhp($folder)) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..' && is_file(WindowsLongPath::forPhp(PathNormalizer::join($folder, $entry)))) {
                $names[] = $entry;
            }
        }

        return $names;
    }

    /**
     * The stretch of each part as the times it starts and ends in the file, in milliseconds, from the
     * start of the file for the first part to the end of the file for the last, because the times of a
     * subtitle count from the start of the file, which is before the video's where the sound starts first.
     *
     * @param list<SplitSegment> $segments
     * @return list<array{int, int|null}>
     */
    private static function stretches(array $segments): array
    {
        $stretches = [];
        foreach ($segments as $index => $segment) {
            $next = $segments[$index + 1] ?? null;
            $stretches[] = [$index === 0 ? 0 : (int) round($segment->startInFile() * 1000), $next === null ? null : (int) round($next->startInFile() * 1000)];
        }

        return $stretches;
    }

    /** What moves the cut subtitle of a part to where the part shows its first picture, or null when that is its start. */
    private static function toThePicture(?SplitSegment $segment): ?SubtitleSyncChange
    {
        $late = (int) round(($segment->pictureAt ?? 0.0) * 1000);

        return $late > 0 ? SubtitleSyncChange::window(-$late, null) : null;
    }

    /**
     * The text of each part's subtitle, in part order, with null for a part whose stretch holds
     * no cue, or a failure for a format whose cue times cannot be moved and for a text with none.
     *
     * @param list<SplitSegment> $segments The parts, in order, as the split wrote them.
     * @return Result<list<string|null>>
     */
    public function cut(string $text, string $extension, array $segments): Result
    {
        $parts = [];
        foreach (self::stretches($segments) as $index => [$from, $until]) {
            $retimed = $this->retimer->retime($text, $extension, SubtitleSyncChange::window($from, $until));
            $late = self::toThePicture($segments[$index] ?? null);
            if ($late !== null && $retimed->isSuccess() && $retimed->getValue()->kept() > 0) {
                $retimed = $this->retimer->retime($retimed->getValue()->text, $extension, $late);
            }
            if ($retimed->isFailure()) {
                return Result::parsingFailure('The subtitle cannot be cut at the parts.', LogLevel::Notice)
                    ->withCause($retimed)
                    ->withCategory(LogCategory::forClass(self::class));
            }
            $parts[] = $retimed->getValue()->kept() > 0 ? $retimed->getValue()->text : null;
        }

        return Result::successWithArray($parts, 'Cut a subtitle into ' . count($parts) . ' parts.', LogLevel::Debug);
    }

    /**
     * Cuts one subtitle file at the parts and writes each part's subtitle to a temp file, named
     * for the install after the part, as {@see SplitSubtitleFile::partPath()} says. A part whose
     * stretch holds no cue or picture gets no subtitle. The `.idx` file of a VobSub pair writes
     * the part's `.sub` file too, so the `.sub` file writes nothing of its own. A file that cannot
     * be read or cut is a failure, and nothing it wrote is left behind.
     *
     * @param list<SplitSegment> $segments The parts, in order, as the split wrote them.
     * @return Result<list<SplitSubtitlePart>>
     */
    public function writeParts(SplitSubtitleFile $file, array $segments): Result
    {
        if ($file->isCutWithItsIndex()) {
            return Result::successWithArray([], 'Cut with its index.', LogLevel::Debug);
        }
        $cut = $this->cutFile($file, $segments);
        if ($cut->isFailure()) {
            return $cut;
        }
        $written = [];
        foreach ($cut->getValue() as $index => $pieces) {
            $segment = $segments[$index] ?? null;
            if ($segment === null) {
                continue;
            }
            foreach ($pieces as $source => $bytes) {
                $piece = $source === $file->path ? $file : new SplitSubtitleFile($source, self::partnerSuffix($file), true, $file->path, $file->subsFolder);
                $saved = $this->writePiece($piece, $bytes, $segment);
                if ($saved->isFailure()) {
                    $this->discard($written);
                    return $saved;
                }
                $written[] = $saved->getValue();
            }
        }

        return Result::successWithArray($written, 'Wrote ' . count($written) . ' part subtitles.', LogLevel::Debug);
    }

    /**
     * Each part's pieces of the file in part order, by the path of the file each is cut from: the
     * text or the pictures, and for a VobSub pair the `.sub` file's pictures too. A part whose
     * stretch holds nothing has no piece.
     *
     * @param list<SplitSegment> $segments
     * @return Result<list<array<string, string>>>
     */
    private function cutFile(SplitSubtitleFile $file, array $segments): Result
    {
        $extension = strtolower(FileExtension::of($file->path));
        $bytes = SubtitleBytes::read($file->path);
        $partnerBytes = $file->partner === null ? '' : SubtitleBytes::read($file->partner);
        if ($bytes === false || $partnerBytes === false) {
            return Result::fileSystemFailure('The subtitle ' . LogText::name(basename($file->path)) . ' could not be read.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }
        if ($extension !== 'sup' && $extension !== 'idx') {
            $cut = $this->cut($bytes, $extension, $segments);

            return $cut->isFailure() ? $cut : Result::successWithArray(array_map(
                static fn(?string $text): array => $text === null ? [] : [$file->path => $text],
                $cut->getValue(),
            ), '', LogLevel::Debug);
        }
        $parts = [];
        foreach (self::stretches($segments) as $index => [$from, $until]) {
            $piece = $extension === 'sup' ? $this->pgsCutter->cut($bytes, $from, $until) : $this->vobSubCutter->cut($bytes, $partnerBytes, $from, $until);
            $late = self::toThePicture($segments[$index] ?? null);
            $cut = $piece->isSuccess() ? $piece->getValue() : null;
            if ($late !== null && is_string($cut) && $cut !== '') {
                $piece = $this->pgsCutter->retime($cut, $late);
            } elseif ($late !== null && is_array($cut) && count($cut) === 2) {
                $piece = $this->vobSubCutter->retime($cut[0], $cut[1], $late);
            }
            if ($piece->isFailure()) {
                return Result::parsingFailure('The subtitle cannot be cut at the parts.', LogLevel::Notice)
                    ->withCause($piece)->withCategory(LogCategory::forClass(self::class));
            }
            $value = $piece->getValue();
            $parts[] = match (true) {
                $value === '', $value === [] => [],
                is_string($value) => [$file->path => $value],
                default => [$file->path => $value[0], (string) $file->partner => $value[1]],
            };
        }

        return Result::successWithArray($parts, '', LogLevel::Debug);
    }

    /** The suffix of the `.sub` file of a VobSub pair whose `.idx` file has this suffix. */
    private static function partnerSuffix(SplitSubtitleFile $index): string
    {
        return $index->partner === null ? '' : substr($index->suffix, 0, -strlen(pathinfo($index->path, PATHINFO_EXTENSION))) . pathinfo($index->partner, PATHINFO_EXTENSION);
    }

    /**
     * Writes one piece of a part's subtitle to a temp file.
     *
     * @return Result<SplitSubtitlePart>
     */
    private function writePiece(SplitSubtitleFile $file, string $bytes, SplitSegment $segment): Result
    {
        $temp = $this->outputTemps->forSource($file->path, strtolower(FileExtension::of($file->path)), outputBytes: strlen($bytes))->log($this->resultHandler, __METHOD__);
        if ($temp->isFailure()) {
            return $temp;
        }
        $saved = $this->fileTransfer->writeFile($temp->getValue(), $bytes, TransferOptions::labeled('split-subtitle'))
            ->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            $this->outputTemps->release($temp->getValue());
            return Result::fileSystemFailure('Could not write a part\'s subtitle.')->withCause($saved);
        }

        return Result::successWithObject(new SplitSubtitlePart($temp->getValue(), $file->partPath($segment->finalPath), $file->path), '', LogLevel::Debug);
    }

    /**
     * Deletes the temp files of part subtitles that will not be installed.
     *
     * @param list<SplitSubtitlePart> $parts
     */
    public function discard(array $parts): void
    {
        foreach ($parts as $part) {
            if (is_file(WindowsLongPath::forPhp($part->tempPath)) && !@unlink(WindowsLongPath::forPhp($part->tempPath))) {
                $this->logger->warning('Could not remove a part\'s subtitle: ' . LogText::path($part->tempPath), LogCategory::forClass(self::class));
            }
            $this->outputTemps->release($part->tempPath);
        }
    }
}
