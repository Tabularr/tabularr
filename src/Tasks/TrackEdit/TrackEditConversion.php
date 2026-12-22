<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

use App\Core\Files\FileExtension;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Library\Exclusions\ExtensionListParser;
use App\Library\Extensions\ExtensionGroups;
use App\Library\Rename\SidecarFiles;
use App\Library\Scanner\FilmFileRoleParser;
use App\MediaProcessing\Formats\VideoContainers;
use App\Tasks\TrackEdit\Compiler\TrackCompilationNote;
use App\Tasks\TrackEdit\Compiler\TrackCompilationNoteCode;
use App\Tasks\TrackEdit\Compiler\TrackCompilationPreview;
use App\Tasks\TrackEdit\Compiler\TrackRecipeV2Compiler;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2;

/**
 * Which videos a run of Edit Tracks converts to MKV, so it can edit tracks their container cannot
 * hold. The option is off by default, and the check in the Edit Tracks dialog sends the same one.
 *
 * Only a video that mkvmerge reads is converted. An audio file, a subtitle file, and a disc image are no video to
 * {@see SidecarFiles::isVideo()}, and a video inside a disc folder such as `BDMV` is part of a disc
 * that plays only while its files stay as they are.
 */
final readonly class TrackEditConversion
{
    public const string OPTION = 'convert_to_mkv';

    public const bool DEFAULT = false;

    public const string LABEL = 'Convert Unsupported Videos to MKV';

    public function __construct(private ExtensionGroups $extensionGroups) {}

    /**
     * Whether a run's options turn the conversion on.
     *
     * @param array<array-key, mixed> $options
     */
    public static function isOn(array $options): bool
    {
        return Cast::toBool($options[self::OPTION] ?? self::DEFAULT);
    }

    /** Whether the file is a video in a container whose tracks Edit Tracks cannot write, which a run may convert. */
    public static function isUnsupportedVideo(string $path): bool
    {
        return self::isConvertible($path)
            && !VideoContainers::has(VideoContainers::EDIT_TRACKS, FileExtension::of($path));
    }

    /** Why a video whose format mkvmerge cannot read is not edited, with the format's name in the hole. */
    public const string CANNOT_CONVERT = NameMark::OPEN . 'Edit Tracks' . NameMark::CLOSE . ' cannot edit the tracks of a video in the {container} format, because it cannot be converted to MKV';

    /** Whether the file is a video in a format that no conversion to MKV reads, such as a WMV. */
    public static function isUnreadableVideo(string $path): bool
    {
        return SidecarFiles::isVideo(basename($path)) && VideoContainers::has(VideoContainers::NOT_CONVERTIBLE, FileExtension::of($path));
    }

    /** Whether the file is a video a run may convert, and neither a file of a disc folder nor in a format mkvmerge cannot read. */
    public static function isConvertible(string $path): bool
    {
        if (self::isUnreadableVideo($path)) {
            return false;
        }
        $folders = array_map(strtolower(...), explode('/', str_replace('\\', '/', dirname($path))));

        return SidecarFiles::isVideo(basename($path)) && array_intersect($folders, FilmFileRoleParser::DISC_FOLDERS) === [];
    }

    /**
     * Compiles the presets for a file as a run edits it: a video in a container Edit Tracks cannot
     * write as the MKV it becomes, and an MP4 or a MOV as an MKV only for an edit that does not fit it.
     * The file it was compiled for comes back with the preview, and whether its edit needs the
     * conversion. With `$converts` off an MP4 or a MOV that cannot hold the edit comes back skipped.
     *
     * @param list<TrackRecipeV2> $recipes
     * @param array<string, string> $languageNames
     * @return array{TrackFileSnapshot, TrackCompilationPreview, bool}
     */
    public static function compile(TrackRecipeV2Compiler $compiler, TrackFileSnapshot $snapshot, array $recipes, array $languageNames, bool $converts): array
    {
        $unsupported = $converts && self::isUnsupportedVideo($snapshot->path);
        $file = $unsupported ? $snapshot->asMkv() : $snapshot;
        $preview = $compiler->compile($file, $recipes, $languageNames);
        if ($converts && !$unsupported && array_any($preview->notes, static fn(TrackCompilationNote $note): bool => in_array($note->code, [TrackCompilationNoteCode::Mp4WithoutDefault, TrackCompilationNoteCode::MovCannotHold], true))) {
            $asMkv = $file->inContainer('mkv')->asMkv();
            $inMkv = $compiler->compile($asMkv, $recipes, $languageNames);
            if (TrackEditSecondRun::changesFile($inMkv)) {
                return [$asMkv, $inMkv, true];
            }
        }

        return [$file, $preview, $unsupported && TrackEditSecondRun::changesFile($preview)];
    }

    /**
     * The extensions a run takes with the conversion on: the list it was given, or, for the task's
     * own list in any order, that list and every video extension of Extension Groups, as Convert to
     * MKV takes them. A person who set another list keeps it.
     *
     * @param list<string> $listed extensions and `@group` tokens, in any case and with or without a dot
     * @return list<string>
     */
    public function extensions(array $listed): array
    {
        $tokens = [];
        foreach ($listed as $extension) {
            $token = ltrim(strtolower(trim($extension)), '.');
            if ($token !== '') {
                $tokens[$token] = true;
            }
        }
        $tokens = array_map(strval(...), array_keys($tokens));
        $own = VideoContainers::EDIT_TRACKS;
        $sorted = $tokens;
        sort($sorted);
        sort($own);
        $taken = $sorted === $own ? [...VideoContainers::EDIT_TRACKS, '@video'] : $tokens;

        return ExtensionListParser::parse(implode(',', $taken), $this->extensionGroups->getMergedGroups());
    }

    /**
     * Whether a run with these options converts the file when its tracks need an edit its container
     * cannot hold. An MP4 or an M4V counts here too, because some edits do not fit one.
     *
     * @param array<array-key, mixed> $options
     */
    public function takes(array $options, string $path): bool
    {
        if (!self::isOn($options) || !self::isConvertible($path)) {
            return false;
        }
        $listed = $options['include_extensions'] ?? VideoContainers::EDIT_TRACKS;
        $extensions = $this->extensions(array_values(array_map(Cast::toString(...), is_array($listed) ? $listed : [$listed])));

        // An empty list is one that was cleared, and it takes every extension.
        return $extensions === [] || VideoContainers::has($extensions, FileExtension::of($path));
    }
}
