<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Core\Files\FileTransfer;
use App\Core\Files\FileTypeService;
use App\Core\Files\FolderCase;
use App\Core\Files\FolderListing;
use App\Core\Files\LongNameMode;
use App\Core\Files\LongNamePolicy;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Extensions\ExtensionGroupDefaults;

/**
 * Finds a video's sidecars and renames them to follow the video.
 *
 * A sidecar is a regular file in the video's folder whose name is the video's stem, then a
 * separator from {@see SEPARATORS}, then more text. It is never a video itself. A disc image,
 * an ISO or IMG file, counts as a video here, because it is an episode or movie file too. A name that
 * also starts with a longer or equal stem of another video in the folder belongs to that
 * video or to neither, so `Movie.mkv` never takes `Movie 2.mkv` or `Movie 2.en.srt` along. The
 * names are compared as the folder compares them, which {@see FolderCase} reads from the folder, so
 * on NTFS, a default APFS volume, or an ext4 folder with casefold `zodiac alone (2007).nfo` is a
 * sidecar of `ZODIAC ALONE (2007).MKV`, while a folder that tells case apart compares bytes.
 * A file moves through {@see FileTransfer::rename()} and a folder through
 * {@see FileTransfer::renameFolder()}.
 *
 * A task writes the sidecar moves down before the video moves, with {@see writeDown()} or
 * {@see renameVideoWith()}, because the run can end after the video moved and before its
 * sidecars followed. The video then has its new name and the sidecars keep the old one, which
 * no video has any more, so no later run would find them. Finish Stopped Renames, or the next run of
 * a task that writes files, makes the moves a stopped run wrote down, see
 * {@see \App\Tasks\Batch\Processors\StoppedSidecarMoves}.
 */
class SidecarFiles
{
    /** What a media server adds to a video's name for the folder of its seek pictures. */
    public const string TRICKPLAY = '.trickplay';
    /** The folder beside a video that may hold a folder of subtitles for it, in any case. */
    public const string SUBS = 'subs';
    /** How many folders below a sidecar folder are read. */
    private const int FOLDER_LEVELS = 4;

    /** The characters that may follow a video's stem in its sidecar's name. */
    public const array SEPARATORS = ['.', '-', '_', ' '];

    /**
     * The rows this process wrote down that no step has settled, followed, or handed over yet,
     * which {@see release()} settles or hands over.
     *
     * @var array<int, true>
     */
    private array $open = [];

    /** @var array<int, list<SidecarMove>> The moves each row this process wrote down holds, by its id, until the row is done with. */
    private array $written = [];

    public function __construct(
        private readonly FileTransfer              $fileTransfer,
        private readonly ResultHandler             $resultHandler,
        private readonly LongNamePolicy            $longNamePolicy,
        private readonly OwedSidecarMoveRepository $owedMoves,
    ) {}

    /** Whether the file name's extension is a video extension in {@see FileTypeService}. */
    public static function isVideo(string $name): bool
    {
        $dot = strrpos($name, '.');

        return $dot !== false && $dot > 0
            && FileTypeService::getCategory(substr($name, $dot + 1)) === FileTypeService::CATEGORY_VIDEO;
    }

    /**
     * Whether the file owns sidecars rather than being one: a video, or a disc image of the
     * built-in `disc` extension group, which the media managers and Jellyfin and Emby hold as an
     * episode or movie file. A `.bdmv` file is no such file, because it is part of a disc folder.
     */
    private static function isMainFile(string $name): bool
    {
        $dot = strrpos($name, '.');

        return self::isVideo($name)
            || ($dot !== false && $dot > 0 && in_array(strtolower(substr($name, $dot + 1)), ExtensionGroupDefaults::getBuiltInGroup('disc'), true));
    }

    /** The name without its last extension, or the whole name when it has none. */
    public static function stem(string $name): string
    {
        $dot = strrpos($name, '.');

        return $dot !== false && $dot > 0 ? substr($name, 0, $dot) : $name;
    }

    /**
     * The names among `$folderNames` that are sidecars of `$videoName`, in folder order.
     *
     * `$videoName` counts as a video of the folder whether or not the list holds it, because
     * a video already renamed on disk still owns the sidecars under its old stem. In a folder that
     * ignores letter case, which {@see ignoresCase()} reads, `$ignoreCase` compares the names as
     * the folder does, so `zodiac alone (2007).nfo` is a sidecar of `ZODIAC ALONE (2007).MKV`.
     *
     * @param list<string> $folderNames
     * @return list<string>
     */
    public static function sidecarNames(string $videoName, array $folderNames, bool $ignoreCase = false): array
    {
        if (!self::isMainFile($videoName)) {
            return [];
        }
        $videoKey = FolderCase::key($videoName, $ignoreCase);
        $stem = self::stem($videoKey);
        $rivals = [];
        foreach ($folderNames as $name) {
            $key = FolderCase::key($name, $ignoreCase);
            if ($key !== $videoKey && self::isMainFile($name) && strlen(self::stem($key)) >= strlen($stem)) {
                $rivals[] = self::stem($key);
            }
        }

        $sidecars = [];
        foreach ($folderNames as $name) {
            $key = FolderCase::key($name, $ignoreCase);
            if ($key === $videoKey || self::isMainFile($name) || !self::startsWithStem($key, $stem)) {
                continue;
            }
            foreach ($rivals as $rival) {
                if (self::startsWithStem($key, $rival)) {
                    continue 2;
                }
            }
            $sidecars[] = $name;
        }

        return $sidecars;
    }

    /**
     * Whether the folder that holds `$names` ignores letter case, as {@see FolderCase} reads it from
     * the folder, which every caller of {@see sidecarNames()} that lists a folder passes on.
     *
     * @param list<string> $names
     */
    public static function ignoresCase(string $directory, array $names): bool
    {
        return FolderCase::ignoresCase($directory, $names);
    }

    /**
     * The paths of `$paths` that are not a sidecar of a video in their folder, in their order.
     *
     * A task that renames or moves a video takes its sidecars along, so a run of that task never
     * takes a sidecar as a file of its own: reached after its video, it would be gone. The video
     * counts whether or not `$paths` holds it, because a run that leaves the video out, by a
     * filter or by the choice of one file, must not rename the sidecar away from it either. Which
     * video owns a sidecar is read from the folder on disk, as {@see sidecarNames()} reads it, so
     * each folder that holds a path that is not a video is listed once. A folder that cannot be
     * listed keeps its paths, because nothing is left out on a guess. The files in a video's
     * `.trickplay` folder and in its folder in `Subs` are left out too, because the folder follows
     * the video whole.
     *
     * A run that asks a buffer of its paths at a time passes `$stemsByFolder` from one buffer to
     * the next, so a folder whose files two buffers hold is listed once, and keeps only the folders
     * its listing is still inside, through {@see keepFoldersAbove()}.
     *
     * @param list<string> $paths
     * @param array<string, array{stems: array<string, int>, ignoreCase: bool}|null> $stemsByFolder the folders listed so far, which this adds to
     * @return list<string>
     */
    public static function withoutSidecars(array $paths, array &$stemsByFolder = []): array
    {
        $kept = [];
        foreach ($paths as $path) {
            $normalized = PathNormalizer::normalize($path);
            $name = basename($normalized);
            if (self::isMainFile($name)) {
                $kept[] = $path;
                continue;
            }
            $directory = dirname($normalized);
            if (!array_key_exists($directory, $stemsByFolder)) {
                $stemsByFolder[$directory] = self::videoStems($directory);
            }
            $stems = $stemsByFolder[$directory];
            if (($stems === null || !self::hasOwner(FolderCase::key($name, $stems['ignoreCase']), $stems['stems'])) && !self::inOwnFolder($normalized, $stemsByFolder)) {
                $kept[] = $path;
            }
        }

        return $kept;
    }

    /**
     * The folders of `$stemsByFolder` that hold `$path` or lie above it, the only ones a listing in
     * the run's sorted order can read again once it reached `$path`.
     *
     * @param array<string, array{stems: array<string, int>, ignoreCase: bool}|null> $stemsByFolder
     * @return array<string, array{stems: array<string, int>, ignoreCase: bool}|null>
     */
    public static function keepFoldersAbove(array $stemsByFolder, string $path): array
    {
        $normalized = PathNormalizer::normalize($path);

        return array_filter(
            $stemsByFolder,
            static fn(string $folder): bool => str_starts_with($normalized, rtrim($folder, '/') . '/'),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * Whether `$path` lies in a video's `.trickplay` folder or in its folder in `Subs`, which follow
     * the video whole, as {@see folderMoves()} names them. A folder that two videos of its name
     * share follows neither, as there, so its files stay a run's own.
     *
     * @param array<string, array{stems: array<string, int>, ignoreCase: bool}|null> $stemsByFolder the folders listed so far, which this adds to
     */
    private static function inOwnFolder(string $path, array &$stemsByFolder): bool
    {
        $folder = dirname($path);
        for ($level = 0; $level <= self::FOLDER_LEVELS && $folder !== dirname($folder); $level++, $folder = dirname($folder)) {
            $name = basename($folder);
            $isTrickplay = strlen($name) > strlen(self::TRICKPLAY) && str_ends_with($name, self::TRICKPLAY);
            $isInSubs = strtolower(basename(dirname($folder))) === self::SUBS;
            if (!$isTrickplay && !$isInSubs) {
                continue;
            }
            $videoFolder = $isTrickplay ? dirname($folder) : dirname($folder, 2);
            if (!array_key_exists($videoFolder, $stemsByFolder)) {
                $stemsByFolder[$videoFolder] = self::videoStems($videoFolder);
            }
            $stem = $isTrickplay ? substr($name, 0, -strlen(self::TRICKPLAY)) : $name;
            $stems = $stemsByFolder[$videoFolder];
            if ($stems !== null && ($stems['stems'][FolderCase::key($stem, $stems['ignoreCase'])] ?? 0) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * How many videos of the folder have each stem, by the stem's {@see FolderCase::key()}, and
     * whether the folder ignores letter case, or null when the folder cannot be listed.
     *
     * @return array{stems: array<string, int>, ignoreCase: bool}|null
     */
    private static function videoStems(string $directory): ?array
    {
        $entries = @FolderListing::scan(WindowsLongPath::forPhp($directory));
        if ($entries === false) {
            return null;
        }
        $videos = [];
        foreach ($entries as $entry) {
            if (self::isMainFile($entry) && is_file(WindowsLongPath::forPhp(PathNormalizer::join($directory, $entry)))) {
                $videos[] = $entry;
            }
        }
        $ignoreCase = self::ignoresCase($directory, $videos);
        $stems = [];
        foreach ($videos as $video) {
            $stem = self::stem(FolderCase::key($video, $ignoreCase));
            $stems[$stem] = ($stems[$stem] ?? 0) + 1;
        }

        return ['stems' => $stems, 'ignoreCase' => $ignoreCase];
    }

    /**
     * Whether one video of `$stems` owns `$name`, a name's key, as {@see sidecarNames()} decides it: the longest
     * stem that the name starts with, followed by a separator and more text, owns it when only
     * one video has that stem. Two videos of one stem rival each other, so neither owns it, and a
     * longer stem rivals every shorter one.
     *
     * @param array<string, int> $stems
     */
    private static function hasOwner(string $name, array $stems): bool
    {
        for ($length = strlen($name) - 2; $length > 0; $length--) {
            if (in_array($name[$length], self::SEPARATORS, true) && isset($stems[substr($name, 0, $length)])) {
                return $stems[substr($name, 0, $length)] === 1;
            }
        }

        return false;
    }

    /**
     * What a sidecar's name holds after its video's stem, such as `.en.srt`.
     *
     * A folder that ignores letter case can pair two spellings of one name whose lengths in bytes
     * differ, such as an accented letter written as one character or as a letter and a mark, so the
     * ending is cut where the sidecar's own spelling of the stem ends.
     */
    public static function remainder(string $sidecarName, string $videoName): string
    {
        $stem = self::stem($videoName);
        if (str_starts_with($sidecarName, $stem)) {
            return substr($sidecarName, strlen($stem));
        }
        $key = PathNormalizer::remoteMatchKey($stem);
        $spelled = '';
        foreach (preg_split('//u', $sidecarName, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $character) {
            $spelled .= $character;
            if (PathNormalizer::remoteMatchKey($spelled) === $key) {
                return substr($sidecarName, strlen($spelled));
            }
        }

        return substr($sidecarName, strlen($stem));
    }

    /**
     * The sidecar's name once its video is renamed: the video's new stem, then the sidecar's own
     * remainder, such as `.en.srt`. A task that cleans names passes `$ownEnding`, which gives the
     * remainder it should have, and a remainder it would leave without its first character, the
     * separator that pairs the sidecar with its video, stays as it was.
     *
     * @param (\Closure(string): string)|null $ownEnding
     */
    public static function targetName(string $sidecarName, string $videoName, string $newVideoName, ?\Closure $ownEnding = null): string
    {
        $remainder = self::remainder($sidecarName, $videoName);
        if ($ownEnding !== null && $remainder !== '') {
            $cleaned = $ownEnding($remainder);
            if ($cleaned !== '' && $cleaned[0] === $remainder[0] && strlen($cleaned) > 1) {
                $remainder = $cleaned;
            }
        }

        return self::stem($newVideoName) . $remainder;
    }

    /**
     * The suffixes beyond the video's stem of its sidecars on disk now, such as
     * `.en.forced.srt`, or null for a file that is not a video. A folder that cannot be listed
     * has none.
     *
     * @return list<string>|null
     */
    public static function sidecarSuffixes(string $videoPath): ?array
    {
        $videoName = basename($videoPath);
        if (!self::isMainFile($videoName)) {
            return null;
        }
        $directory = dirname($videoPath);
        $names = [];
        foreach (@FolderListing::scan(WindowsLongPath::forPhp($directory)) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..' && is_file(WindowsLongPath::forPhp(PathNormalizer::join($directory, $entry)))) {
                $names[] = $entry;
            }
        }

        return array_map(static fn(string $name): string => self::remainder($name, $videoName), self::sidecarNames($videoName, $names, self::ignoresCase($directory, [$videoName, ...$names])));
    }

    /**
     * Path keys for {@see plan()}'s held files, keyed by {@see PathNormalizer::onDiskKey()}.
     *
     * @param list<string> $paths
     * @return array<string, true>
     */
    public static function heldKeys(array $paths): array
    {
        $keys = [];
        foreach ($paths as $path) {
            $keys[PathNormalizer::onDiskKey($path)] = true;
        }

        return $keys;
    }

    /**
     * The names of the regular files in a folder, sorted by byte value.
     *
     * @return Result<list<string>>
     */
    public function folderNames(string $directory): Result
    {
        $entries = @FolderListing::scan(WindowsLongPath::forPhp($directory));
        if ($entries === false) {
            return Result::fileSystemFailure('The folder ' . LogText::path($directory) . ' could not be listed for sidecars.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $names = [];
        foreach ($entries as $entry) {
            if ($entry !== '.' && $entry !== '..' && is_file(WindowsLongPath::forPhp(PathNormalizer::join($directory, $entry)))) {
                $names[] = $entry;
            }
        }

        return Result::successWithArray($names, count($names) . ' files listed in ' . LogText::path($directory) . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The sidecar moves that follow the video at `$videoPath` to `$newVideoName`, read from
     * the folder now. A sidecar whose name would not change, and one `$heldKeys` names, stay.
     * A file that is not a video has none, and its folder is not listed. A `$listing` lists
     * each folder once and answers later calls from what it holds. `$ownEnding` cleans each
     * sidecar's own ending, as {@see targetName()} says.
     *
     * @param array<string, true> $heldKeys from {@see heldKeys()}
     * @param (\Closure(string): string)|null $ownEnding
     * @return Result<list<SidecarMove>>
     */
    public function plan(string $videoPath, string $newVideoName, array $heldKeys = [], ?SidecarFolderListing $listing = null, ?\Closure $ownEnding = null): Result
    {
        if (!self::isMainFile(basename($videoPath))) {
            return Result::successWithArray([], LogText::name(basename($videoPath)) . ' is not a video, so no sidecars follow it.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $videoPath = PathNormalizer::normalize($videoPath);
        $directory = dirname($videoPath);
        $folderNames = $listing?->names($directory);
        if ($folderNames === null) {
            $listed = $this->folderNames($directory);
            if ($listed->isFailure()) {
                return $listed;
            }
            $folderNames = $listed->getValue();
            $listing?->remember($directory, $folderNames);
        }

        $videoName = basename($videoPath);
        $moves = [];
        foreach (self::sidecarNames($videoName, $folderNames, self::ignoresCase($directory, $folderNames)) as $name) {
            $oldPath = PathNormalizer::join($directory, $name);
            $newName = self::targetName($name, $videoName, $newVideoName, $ownEnding);
            if ($newName === $name || isset($heldKeys[PathNormalizer::onDiskKey($oldPath)])) {
                continue;
            }
            $moves[] = new SidecarMove($oldPath, PathNormalizer::join($directory, $newName));
        }

        return Result::successWithArray($moves, count($moves) . ' sidecars follow ' . LogText::name($videoName) . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The sidecars that follow the video at `$videoPath` to `$newVideoPath`, which may be in
     * another folder. Each takes the video's new stem in the video's new folder. One that
     * `$heldKeys` names stays, as a file a plan moves or copies on its own does. A `$listing` that holds
     * the folder answers in place of the disk.
     *
     * @param array<string, true> $heldKeys from {@see heldKeys()}
     * @return Result<list<SidecarMove>>
     */
    public function planTo(string $videoPath, string $newVideoPath, array $heldKeys = [], ?SidecarFolderListing $listing = null): Result
    {
        if (!self::isMainFile(basename($videoPath))) {
            return Result::successWithArray([], LogText::name(basename($videoPath)) . ' is not a video, so no sidecars follow it.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $videoPath = PathNormalizer::normalize($videoPath);
        $directory = dirname($videoPath);
        $folderNames = $listing?->names($directory);
        if ($folderNames === null) {
            $listed = $this->folderNames($directory);
            if ($listed->isFailure()) {
                return $listed;
            }
            $folderNames = $listed->getValue();
        }

        $videoName = basename($videoPath);
        $newDirectory = dirname(PathNormalizer::normalize($newVideoPath));
        $moves = [];
        foreach (self::sidecarNames($videoName, $folderNames, self::ignoresCase($directory, $folderNames)) as $name) {
            $oldPath = PathNormalizer::join($directory, $name);
            if (isset($heldKeys[PathNormalizer::onDiskKey($oldPath)])) {
                continue;
            }
            $moves[] = new SidecarMove($oldPath, PathNormalizer::join($newDirectory, self::targetName($name, $videoName, basename($newVideoPath))));
        }

        return Result::successWithArray($moves, count($moves) . ' sidecars follow ' . LogText::name($videoName) . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The folders of a video's own that follow it to `$newVideoPath`: one named as the video with
     * `.trickplay` after it, and one named as the video in `Subs`. A folder that another video of this
     * name shares stays, and so does a link and a folder whose path would not change, as for a video
     * that keeps its stem.
     *
     * @param bool $isShared Whether another video had this name when the run began.
     * @param SidecarFolderListing|null $listing The files of the video's folder, where the run knows them.
     * @return list<SidecarMove>
     */
    public function folderMoves(string $videoPath, string $newVideoPath, bool $isShared = false, ?SidecarFolderListing $listing = null): array
    {
        $videoPath = PathNormalizer::normalize($videoPath);
        $newVideoPath = PathNormalizer::normalize($newVideoPath);
        if ($isShared || !self::isMainFile(basename($videoPath))) {
            return [];
        }
        $moves = [];
        foreach (self::ownFolders($videoPath) as $folder => $subs) {
            $stem = self::stem(basename($newVideoPath));
            $newFolder = $subs === '' ? dirname($newVideoPath) : PathNormalizer::join(dirname($newVideoPath), self::subsFolder(dirname($newVideoPath)) ?? $subs);
            $newPath = PathNormalizer::join($newFolder, $subs === '' ? $stem . self::TRICKPLAY : $stem);
            // Windows keeps no folder name that ends in a dot or a space, as a stem a cut ends in
            // `...` would give the folder in Subs, so there that folder stays rather than lose its
            // name. Linux and macOS keep such a name, so the folder follows the video there.
            if ($newPath !== (string) $folder && (!HostPlatform::current()->isWindows() || rtrim(basename($newPath), '. ') === basename($newPath))) {
                $moves[] = new SidecarMove((string) $folder, $newPath, true);
            }
        }
        $known = $listing?->names(dirname($videoPath));
        $listed = match (true) {
            $moves === []   => null,
            $known !== null => Result::successWithArray($known, 'The run knows the files of the folder.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class)),
            default         => $this->folderNames(dirname($videoPath))->log($this->resultHandler, __METHOD__),
        };
        $ignoreCase = $listed !== null && !$listed->isFailure() && self::ignoresCase(dirname($videoPath), $listed->getValue());
        $videoKey = FolderCase::key(basename($videoPath), $ignoreCase);
        $shared = $listed !== null && ($listed->isFailure() || array_any(
            $listed->getValue(),
            static fn(string $name): bool => FolderCase::key($name, $ignoreCase) !== $videoKey && self::isMainFile($name) && self::stem(FolderCase::key($name, $ignoreCase)) === self::stem($videoKey),
        ));

        return $shared ? [] : $moves;
    }

    /**
     * The files in the folder named exactly as the video with `.trickplay` after it, which Jellyfin
     * writes beside a video for the pictures it shows while a person seeks, in name order and down
     * to the folder depth a sidecar folder is read to. A link to a folder is not followed.
     *
     * @return list<string>
     */
    public static function trickplayFiles(string $videoPath): array
    {
        $videoPath = PathNormalizer::normalize($videoPath);
        $folder = PathNormalizer::join(dirname($videoPath), self::stem(basename($videoPath)) . self::TRICKPLAY);
        if (!self::isMainFile(basename($videoPath)) || !is_dir(WindowsLongPath::forPhp($folder)) || is_link(WindowsLongPath::forPhp($folder))) {
            return [];
        }

        return self::filesBelow($folder, self::FOLDER_LEVELS);
    }

    /** Whether a folder on disk is one of the video's own, shared or not. */
    public static function isOwnFolder(string $videoPath, string $folder): bool
    {
        return isset(self::ownFolders(PathNormalizer::normalize($videoPath))[PathNormalizer::normalize($folder)]);
    }

    /** A folder that is there for a video of this path, or null. A video that takes the name would take the folder over. */
    public static function leftFolder(string $videoPath): ?string
    {
        $folder = array_key_first(self::ownFolders(PathNormalizer::normalize($videoPath)));

        return $folder === null ? null : (string) $folder;
    }

    /**
     * The files in a folder that followed its video, by the path each had before.
     *
     * @return array<string, string>
     */
    public static function filesOf(SidecarMove $move): array
    {
        $files = [];
        foreach (self::filesBelow($move->newPath, self::FOLDER_LEVELS) as $path) {
            $files[$move->oldPath . substr($path, strlen($move->newPath))] = $path;
        }

        return $files;
    }

    /**
     * @return list<string>
     */
    private static function filesBelow(string $folder, int $levels): array
    {
        $files = [];
        foreach (@FolderListing::scan(WindowsLongPath::forPhp($folder)) ?: [] as $entry) {
            $path = PathNormalizer::join($folder, $entry);
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (is_file(WindowsLongPath::forPhp($path))) {
                $files[] = $path;
            } elseif ($levels > 0 && is_dir(WindowsLongPath::forPhp($path))) {
                $files = [...$files, ...self::filesBelow($path, $levels - 1)];
            }
        }

        return $files;
    }

    /**
     * The folders that are a video's by its name, with the name of the `Subs` folder each is in.
     *
     * @return array<string, string> '' for one beside the video.
     */
    private static function ownFolders(string $videoPath): array
    {
        $stem = self::stem(basename($videoPath));
        $subs = self::subsFolder(dirname($videoPath));
        $folders = [];
        foreach ([[PathNormalizer::join(dirname($videoPath), $stem . self::TRICKPLAY), ''], ...($subs === null ? [] : [[PathNormalizer::join(dirname($videoPath), $subs . '/' . $stem), $subs]])] as [$folder, $in]) {
            if (is_dir(WindowsLongPath::forPhp($folder)) && !is_link(WindowsLongPath::forPhp($folder))) {
                $folders[$folder] = $in;
            }
        }

        return $folders;
    }

    /** What the folder calls its `Subs` folder, null where it has none. */
    public static function subsFolder(string $directory): ?string
    {
        return array_find(
            @FolderListing::scan(WindowsLongPath::forPhp($directory)) ?: [],
            static fn(string $name): bool => strtolower($name) === self::SUBS && is_dir(WindowsLongPath::forPhp(PathNormalizer::join($directory, $name))) && !is_link(WindowsLongPath::forPhp(PathNormalizer::join($directory, $name))),
        );
    }

    /**
     * The name a report shows for the sidecar of `$move`, at its new path or with `$old` at its old
     * one: its file name, or for a folder in `Subs` that folder's name with `Subs/` before it,
     * because a folder in `Subs` has exactly the video's name and would read as the video.
     */
    public static function shownName(SidecarMove $move, bool $old = false): string
    {
        $path = $old ? $move->oldPath : $move->newPath;
        $parent = basename(dirname($path));

        return $move->isFolder && strtolower($parent) === self::SUBS ? $parent . '/' . basename($path) : basename($path);
    }

    /** The `Subs` folder a sidecar folder left, or null where it was beside its video. */
    public static function subsFolderOf(SidecarMove $move): ?string
    {
        return $move->isFolder && strtolower(basename(dirname($move->oldPath))) === self::SUBS ? dirname($move->oldPath) : null;
    }

    /** Whether another file already holds the move's new name, a case-only rename of the sidecar itself aside. */
    public function isTaken(SidecarMove $move): bool
    {
        $target = WindowsLongPath::forPhp($move->newPath);

        return (file_exists($target) || is_link($target))
            && !$this->fileTransfer->sameFileUnderAnotherCase($move->oldPath, $move->newPath);
    }

    /**
     * Renames each sidecar and returns the moves that landed. A move that fails is logged
     * with its cause and the rest continue.
     *
     * @param list<SidecarMove> $moves
     * @return list<SidecarMove>
     */
    public function move(array $moves): array
    {
        $landed = [];
        foreach ($moves as $move) {
            // A sidecar is renamed inside its own folder, so this rename must never become a copy.
            $renamed = ($move->isFolder ? $this->fileTransfer->renameFolder($move->oldPath, $move->newPath) : $this->fileTransfer->rename($move->oldPath, $move->newPath))->log($this->resultHandler, __METHOD__);
            if ($renamed->isSuccess()) {
                $landed[] = $move;
            }
        }

        return $landed;
    }

    /**
     * Renames the sidecars of the video that moved from `$oldVideoPath` to `$newVideoPath`
     * and returns the moves that landed. A sidecar whose new name is taken stays, and so does
     * one whose new name {@see LongNamePolicy} refuses, because a sidecar is never cut apart
     * from its video. A task whose own option chose the mode passes it as `$override`. An
     * old folder that no longer exists has no sidecars, because whatever moved the video
     * removed it, as Sonarr does with a season folder it empties. A task that cleans names passes
     * `$ownEnding`, so each sidecar's own ending is cleaned too, even when the video keeps its name.
     *
     * @param list<string> $held Sidecars that stay, because the caller archives them.
     * @param (\Closure(string): string)|null $ownEnding
     * @return Result<list<SidecarMove>>
     */
    public function renameWith(string $oldVideoPath, string $newVideoPath, ?LongNameMode $override = null, array $held = [], ?\Closure $ownEnding = null): Result
    {
        $free = $this->freeMoves($oldVideoPath, $newVideoPath, $override, $held, LogLevel::Warning, $ownEnding);
        // With nothing to move, the answer that says why, such as a folder that is gone, stands.
        if ($free->isFailure() || $free->getValue() === []) {
            return $free;
        }
        $landed = $this->move($free->getValue());

        return Result::successWithArray($landed, count($landed) . ' sidecars renamed with ' . LogText::name(basename($newVideoPath)) . '.', LogLevel::Verbose)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Writes down the sidecar moves {@see renameWith()} would make now for the video at
     * `$oldVideoPath`, before the caller moves the video to `$newVideoPath`, and gives the row's
     * id for {@see settle()}, or 0 when no sidecar would move. A run that ends after the video
     * moved leaves the row, and Finish Stopped Renames makes the moves. A
     * failure means nothing was written down, and the caller leaves the video where it is,
     * because a stop after its move would leave its sidecars behind for good.
     *
     * The moves made are read again after the video moved, by {@see renameWith()}, because a
     * media manager that renames the video renames the sidecars it knows of itself. One that
     * already moved is not at its old name any more, so the next run leaves it be.
     *
     * @param list<string> $held Sidecars that stay, because the caller archives them.
     * @param (\Closure(string): string)|null $ownEnding
     * @param bool $byMediaManager Whether Sonarr or Radarr renames the video, which it may still do after the run ended.
     * @return Result<int>
     */
    public function writeDown(string $oldVideoPath, string $newVideoPath, ?LongNameMode $override = null, array $held = [], ?\Closure $ownEnding = null, bool $byMediaManager = false): Result
    {
        if (PathNormalizer::normalize($oldVideoPath) === PathNormalizer::normalize($newVideoPath)) {
            return Result::successWithInt(0, 'The video keeps its path, so no sidecar is left behind.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }
        // The rename that follows logs each sidecar that stays at the level a person reads.
        $planned = $this->freeMoves($oldVideoPath, $newVideoPath, $override, $held, LogLevel::Debug, $ownEnding)->log($this->resultHandler, __METHOD__);

        return $this->writeDownMoves($oldVideoPath, $newVideoPath, $planned->isSuccess() ? $planned->getValue() : [], $byMediaManager);
    }

    /**
     * Writes down `$moves`, which follow the video from `$oldVideoPath` to `$newVideoPath`,
     * before the caller moves the video, as {@see writeDown()} does for the moves it plans
     * itself, and gives the row's id, or 0 when `$moves` is empty.
     *
     * @param list<SidecarMove> $moves
     * @return Result<int>
     */
    public function writeDownMoves(string $oldVideoPath, string $newVideoPath, array $moves, bool $byMediaManager = false): Result
    {
        if ($moves === []) {
            return Result::successWithInt(0, 'No sidecar follows ' . LogText::name(basename($newVideoPath)) . ', so none is written down.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $written = $this->owedMoves->write($oldVideoPath, $newVideoPath, $moves, ProcessIdentity::current(), time(), $byMediaManager);
        if ($written->isFailure()) {
            return Result::databaseFailure('The sidecars of ' . LogText::name(basename($oldVideoPath)) . ' could not be written down before the rename')
                ->withCause($written)->withCategory(LogCategory::forClass(self::class));
        }
        $this->open[$written->getValue()] = true;
        $this->written[$written->getValue()] = $moves;

        return $written;
    }

    /**
     * The moves the row `$owed` that this process wrote down holds, so the run writes them into its list
     * for Undo with the video's move, before the video moves. None for 0 or a row it is done with.
     *
     * @return list<SidecarMove>
     */
    public function movesWrittenDown(int $owed): array
    {
        return $this->written[$owed] ?? [];
    }

    /**
     * Deletes what {@see writeDown()} or {@see writeDownMoves()} wrote once the video moved and
     * its sidecars were moved after it, unless a sidecar is still at its old name with its new
     * name free, as one that another program holds open on Windows is, because its rename
     * failed. The row then goes to Finish Stopped Renames, which moves that
     * sidecar beside the video, see {@see \App\Tasks\Batch\Processors\StoppedSidecarMoves}. 0
     * names nothing.
     */
    public function followed(int $owed): void
    {
        if ($owed < 1) {
            return;
        }
        unset($this->open[$owed], $this->written[$owed]);
        // A row the database did not give back stays, and the run after this process moves what it still owes.
        $found = $this->owedMoves->find($owed)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return;
        }
        $row = $found->getValue();
        if ($row === null) {
            return;
        }
        $left = [];
        $listed = [];
        foreach ($row->moves as $move) {
            if ($move->isFolder) {
                if (self::isFolderAt($move->oldPath) && !$this->isTaken($move)) {
                    $left[] = $move->oldPath;
                }
                continue;
            }
            $folder = dirname($move->oldPath);
            $listed[$folder] ??= $this->folderNames($folder)->log($this->resultHandler, __METHOD__);
            if ($listed[$folder]->isSuccess() && in_array(basename($move->oldPath), $listed[$folder]->getValue(), true) && !$this->isTaken($move)) {
                $left[] = $move->oldPath;
            }
        }
        if ($left === []) {
            $this->settle($owed);

            return;
        }
        $this->handOver($owed);
        $this->resultHandler->log(Result::success(
            'These sidecars of ' . LogText::name(basename($row->newVideoPath)) . ' could not follow it now, and Tabularr moves them beside it by itself: ' . implode(', ', $left) . '.',
            LogLevel::Info,
        )->withCategory(LogCategory::forClass(self::class)), __METHOD__);
    }

    /**
     * The moves of the row `$owed` that are made already, read before the task renames any sidecar
     * itself: the sidecar is gone from its old name and is at its new one. Sonarr and Radarr rename
     * the files they know of with the video, so after a media manager's rename these are the
     * sidecars it moved, whose library rows the task then has follow them. A sidecar that the media
     * manager gave a file name of its own is one of them too, found in its folder by what
     * {@see filesBefore()} read of it, with the path it has now. 0 names nothing, and a row the
     * database did not give back has none.
     *
     * @param array{files: array<string, array{size: int, mtime: int, inode: int}>, names: array<string, list<string>>} $before
     * @return list<SidecarMove>
     */
    public function madeElsewhere(int $owed, array $before = ['files' => [], 'names' => []]): array
    {
        $row = $this->owedRow($owed);
        if ($row === null) {
            return [];
        }
        $listed = [];
        $made = [];
        $unmatched = [];
        foreach ($row->moves as $move) {
            if ($move->isFolder) {
                if (!self::isFolderAt($move->oldPath) && self::isFolderAt($move->newPath)) {
                    $made[] = $move;
                }
                continue;
            }
            foreach ([dirname($move->oldPath), dirname($move->newPath)] as $folder) {
                $listed[$folder] ??= $this->folderNames($folder)->log($this->resultHandler, __METHOD__);
            }
            $old = $listed[dirname($move->oldPath)];
            $new = $listed[dirname($move->newPath)];
            if (!$old->isSuccess() || !$new->isSuccess() || in_array(basename($move->oldPath), $old->getValue(), true)) {
                continue;
            }
            // A name another case of it answers for does not count, so only the folder's own listing decides.
            if (in_array(basename($move->newPath), $new->getValue(), true)) {
                $made[] = $move;
            } elseif (isset($before['files'][$move->oldPath])) {
                $unmatched[] = $move;
            }
        }
        $taken = array_fill_keys(array_map(static fn(SidecarMove $move): string => $move->newPath, $made), true);
        foreach ($unmatched as $move) {
            $folder = dirname($move->newPath);
            $found = self::fileNamedAnew($folder, $listed[$folder]->getValue(), $before['names'][$folder] ?? [], $before['files'][$move->oldPath], $taken);
            if ($found !== null) {
                $made[] = new SidecarMove($move->oldPath, $found);
                $taken[$found] = true;
            }
        }

        return $made;
    }

    /**
     * What each file that the row moves is, by its size, its modified time, and its number in the file
     * system, and the file names the folder each goes to holds, read before a media manager renames the
     * video. Sonarr and Radarr rename the subtitles they know of to file names of their own format, such as
     * `.2.en.srt` for the file Tabularr names `.en.2.srt`, so {@see madeElsewhere()} finds such a file by
     * the file itself in its folder afterwards.
     *
     * @return array{files: array<string, array{size: int, mtime: int, inode: int}>, names: array<string, list<string>>}
     */
    public function filesBefore(int $owed): array
    {
        $row = $this->owedRow($owed);
        $before = ['files' => [], 'names' => []];
        foreach ($row === null ? [] : $row->moves as $move) {
            $file = $move->isFolder ? null : self::fileAt($move->oldPath);
            if ($file === null) {
                continue;
            }
            $before['files'][$move->oldPath] = $file;
            $folder = dirname($move->newPath);
            if (!isset($before['names'][$folder])) {
                $names = $this->folderNames($folder)->log($this->resultHandler, __METHOD__);
                $before['names'][$folder] = $names->isSuccess() ? $names->getValue() : [];
            }
        }

        return $before;
    }

    private function owedRow(int $owed): ?OwedSidecarMoves
    {
        $found = $owed > 0 ? $this->owedMoves->find($owed)->log($this->resultHandler, __METHOD__) : null;

        return $found !== null && $found->isSuccess() ? $found->getValue() : null;
    }

    /**
     * The path of the one file that came into the folder since `$names` were read and is the file
     * `$file` describes, or null when there is none or more than one. Its number in the file system
     * decides where both have one, and its size and modified time where one has none.
     *
     * @param list<string> $now
     * @param list<string> $names
     * @param array{size: int, mtime: int, inode: int} $file
     * @param array<string, true> $taken
     */
    private static function fileNamedAnew(string $folder, array $now, array $names, array $file, array $taken): ?string
    {
        $found = [];
        foreach (array_diff($now, $names) as $name) {
            $path = $folder . '/' . $name;
            $there = isset($taken[$path]) || self::isVideo($name) ? null : self::fileAt($path);
            if ($there === null || $there['size'] !== $file['size']) {
                continue;
            }
            $isSame = $there['inode'] > 0 && $file['inode'] > 0 ? $there['inode'] === $file['inode'] : $there['mtime'] === $file['mtime'];
            if ($isSame) {
                $found[] = $path;
            }
        }

        return count($found) === 1 ? $found[0] : null;
    }

    /** @return array{size: int, mtime: int, inode: int}|null */
    private static function fileAt(string $path): ?array
    {
        $native = WindowsLongPath::forPhp($path);
        clearstatcache(true, $native);
        $stat = is_file($native) ? @stat($native) : false;

        return $stat === false ? null : ['size' => (int) $stat['size'], 'mtime' => (int) $stat['mtime'], 'inode' => (int) $stat['ino']];
    }

    /** Whether a real folder, not a link to one, is at the path. */
    private static function isFolderAt(string $path): bool
    {
        return is_dir(WindowsLongPath::forPhp($path)) && !is_link(WindowsLongPath::forPhp($path));
    }

    /**
     * Deletes what {@see writeDown()} or {@see writeDownMoves()} wrote, once the video kept its
     * name, or once its sidecars followed it as {@see followed()} checks. 0 names nothing. A row
     * that cannot be deleted is logged and stays, and the next run finds each of its sidecars
     * already moved.
     */
    public function settle(int $owed): void
    {
        unset($this->open[$owed], $this->written[$owed]);
        if ($owed > 0) {
            $this->owedMoves->rows->delete($owed)->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * Leaves what {@see writeDown()} wrote to Finish Stopped Renames, for a
     * video whose rename may still finish after the caller stopped waiting for it, as a media
     * manager's can. That run moves the sidecars once the video has its new name.
     */
    public function handOver(int $owed): void
    {
        unset($this->open[$owed]);
        if ($owed > 0) {
            $this->owedMoves->handOver($owed)->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * Settles or hands over the row `$owed` in the `finally` of a task that wrote it, when no step
     * of the task settled, followed, or handed it over, as when the task threw between writing the
     * moves down and settling them. A video that is still at its old name and not at its new one
     * never moved, so its row goes, unless `$mayStillMove` says a media manager may still move it.
     * Any other row goes to Finish Stopped Renames, which moves the sidecars once
     * the video has its new name, because the worker that threw may go on to other jobs for a long
     * time, and a row it still held would wait for it to end. A row a step already decided on is
     * left as that step left it, and 0 names nothing.
     */
    public function release(int $owed, bool $mayStillMove = false): void
    {
        unset($this->written[$owed]);
        if (!isset($this->open[$owed])) {
            return;
        }
        $found = $this->owedMoves->find($owed)->log($this->resultHandler, __METHOD__);
        $row = $found->isSuccess() ? $found->getValue() : null;
        if ($row === null) {
            unset($this->open[$owed]);

            return;
        }
        $this->resultHandler->log(Result::success(
            'The rename of ' . LogText::name(basename($row->videoPath)) . ' ended before its sidecars were settled, so Tabularr finishes them by itself.',
            LogLevel::Verbose,
        )->withCategory(LogCategory::forClass(self::class)), __METHOD__);
        $neverMoved = !$mayStillMove && is_file(WindowsLongPath::forPhp($row->videoPath)) && !is_file(WindowsLongPath::forPhp($row->newVideoPath));
        $neverMoved ? $this->settle($owed) : $this->handOver($owed);
    }

    /**
     * The sidecar moves {@see renameWith()} would make now, for a dry run, which names them in
     * its report and moves nothing. A sidecar that would stay, because its new name is taken or
     * too long, is left out as the rename leaves it, and only the log file says why, because a
     * dry run changes nothing a person needs to be warned of.
     *
     * @param list<string> $held Sidecars that stay, because the caller archives them.
     * @param (\Closure(string): string)|null $ownEnding
     * @return Result<list<SidecarMove>>
     */
    public function wouldRenameWith(string $oldVideoPath, string $newVideoPath, ?LongNameMode $override = null, array $held = [], ?\Closure $ownEnding = null): Result
    {
        return $this->freeMoves($oldVideoPath, $newVideoPath, $override, $held, LogLevel::Notice, $ownEnding);
    }

    /**
     * The planned sidecar moves whose new name is free and fits, each one left out logged at
     * `$stayLevel` with its reason.
     *
     * @param list<string> $held
     * @param (\Closure(string): string)|null $ownEnding
     * @return Result<list<SidecarMove>>
     */
    private function freeMoves(string $oldVideoPath, string $newVideoPath, ?LongNameMode $override, array $held, LogLevel $stayLevel, ?\Closure $ownEnding = null): Result
    {
        $oldDirectory = dirname(PathNormalizer::normalize($oldVideoPath));
        $oldTarget = WindowsLongPath::forPhp($oldDirectory);
        if (!file_exists($oldTarget) && !is_link($oldTarget)) {
            return Result::successWithArray([], 'No sidecars follow ' . LogText::name(basename($newVideoPath)) . ', because ' . LogText::path($oldDirectory) . ' no longer exists.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $planned = $this->plan($oldVideoPath, basename($newVideoPath), self::heldKeys($held), ownEnding: $ownEnding);
        if ($planned->isFailure()) {
            return $planned;
        }

        $free = [];
        // The video's own folders follow it too, as Rename Files to Episode Order takes them along.
        foreach ([...$planned->getValue(), ...$this->folderMoves($oldVideoPath, $newVideoPath)] as $move) {
            if ($this->isTaken($move)) {
                $this->resultHandler->log(
                    Result::fileSystemFailure('The sidecar ' . LogText::path($move->oldPath) . ' stays, because ' . LogText::name(basename($move->newPath)) . ' is taken.', $stayLevel)
                        ->withCategory(LogCategory::forClass(self::class)),
                    __METHOD__,
                );
                continue;
            }
            $fits = $this->longNamePolicy->fit($move->newPath, pairedSidecar: true, override: $override);
            if ($fits->isFailure()) {
                $this->resultHandler->log(
                    Result::fileSystemFailure('The sidecar ' . LogText::path($move->oldPath) . ' stays. ' . $fits->getMessage(), $stayLevel)
                        ->withCategory(LogCategory::forClass(self::class)),
                    __METHOD__,
                );
                continue;
            }
            $free[] = $move;
        }

        return Result::successWithArray($free, count($free) . ' sidecars follow ' . LogText::name(basename($newVideoPath)) . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** Whether `$name` is `$stem`, a separator and at least one more character. */
    private static function startsWithStem(string $name, string $stem): bool
    {
        $length = strlen($stem);

        return strlen($name) > $length + 1
            && str_starts_with($name, $stem)
            && in_array($name[$length], self::SEPARATORS, true);
    }
}
