<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\SettingsRegistry;
use App\Core\Utils\CountFormatter;
use App\Library\Extensions\FileTypeService;
use App\Library\Rename\SidecarFiles;
use App\Web\Services\TrackEditor\TrackEditorPresenter;
use Closure;

/**
 * How many files an Edit dialog opens at once, which of the selected files count toward that
 * number, and which files a selected folder adds to the dialog.
 *
 * A dialog counts only the files it does real work on, because a show folder also holds
 * subtitles, artwork, and NFO files, and counting those refused a show whose episodes alone
 * were well within the limit. {@see MixedEditSelectionResolver} applies it.
 */
final readonly class EditFileLimit
{
    /**
     * @param string $counted What the dialog counts, as a plural noun phrase for the message
     *                        that names the limit, such as "MKV, MP4, and M4V files".
     * @param Closure(string): bool $counts Whether a file, by its path, counts toward the limit.
     * @param Closure(string): bool $folderKeeps Whether a file found in a selected folder is
     *                        listed in the dialog. A file selected by itself is always listed.
     * @param list<string>|null $countedExtensions The extensions `$counts` accepts, lower case and
     *                        without dots, or null when it accepts every file, so a selection's
     *                        counted files can be counted in the database before any path is read.
     */
    private function __construct(
        public int $max,
        public string $counted,
        private Closure $counts,
        private Closure $folderKeeps,
        public ?array $countedExtensions,
    ) {}

    /**
     * Edit Tracks counts the files whose tracks it shows, and a folder adds its video files
     * alone, because an image, an NFO file, or a subtitle file has no track to edit. A video in
     * another container, such as AVI, is still listed with the note that it needs Convert to MKV.
     */
    public static function trackFiles(int $max = SettingsRegistry::TRACK_EDITOR_DIALOG_MAX_FILES): self
    {
        return new self(
            $max,
            'MKV, MP4, and M4V files',
            static fn(string $path): bool => in_array(self::extension($path), TrackEditorPresenter::SUPPORTED_CONTAINERS, true),
            static fn(string $path): bool => SidecarFiles::isVideo(basename($path)),
            TrackEditorPresenter::SUPPORTED_CONTAINERS,
        );
    }

    /** Edit Subtitles counts the videos it lists subtitles for, and a folder adds all of its files. */
    public static function videoFiles(int $max): self
    {
        return new self(
            $max,
            'video files',
            static fn(string $path): bool => SidecarFiles::isVideo(basename($path)),
            static fn(string $path): bool => true,
            self::videoExtensions(),
        );
    }

    /** A dialog that works on every kind of file counts every file. */
    public static function anyFiles(int $max): self
    {
        return new self($max, 'files', static fn(string $path): bool => true, static fn(string $path): bool => true, null);
    }

    public function counts(string $path): bool
    {
        return ($this->counts)($path);
    }

    public function folderKeeps(string $path): bool
    {
        return ($this->folderKeeps)($path);
    }

    /** The message that refuses a selection holding more counted files than the limit. */
    public function refusal(string $action): string
    {
        $max = CountFormatter::format($this->max);

        return $action . ' opens at most ' . $max . ' ' . $this->counted . ' at once, and this selection holds more than '
            . $max . '. Select fewer files or folders, such as one season folder of a show.';
    }

    /**
     * The extensions {@see SidecarFiles::isVideo()} accepts, lower case and without dots.
     *
     * @return list<string>
     */
    public static function videoExtensions(): array
    {
        return array_values(array_map(strtolower(...), FileTypeService::extensionsIn(FileTypeService::CATEGORY_VIDEO)));
    }

    private static function extension(string $path): string
    {
        return strtolower(pathinfo($path, PATHINFO_EXTENSION));
    }
}
