<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

use App\Core\Utils\Cast;
use App\Library\Exclusions\ExtensionListParser;
use App\Library\Extensions\ExtensionGroups;
use App\Library\Rename\SidecarFiles;
use App\MediaProcessing\Formats\VideoContainers;

/**
 * Which videos a run of Edit Tracks converts to MKV, so it can edit tracks their container cannot
 * hold. The option is off by default, and the check in the Edit Tracks dialog sends the same one.
 *
 * Only a video is converted. An audio file, a subtitle file, and a disc image are no video to
 * {@see SidecarFiles::isVideo()}, and the batch leaves a disc folder whole for every task that
 * rewrites files.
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

    /** Whether the file is a video in a container whose tracks Edit Tracks cannot write. */
    public static function isUnsupportedVideo(string $path): bool
    {
        return SidecarFiles::isVideo(basename($path))
            && !VideoContainers::has(VideoContainers::EDIT_TRACKS, pathinfo($path, PATHINFO_EXTENSION));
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
        if (!self::isOn($options) || !SidecarFiles::isVideo(basename($path))) {
            return false;
        }
        $listed = $options['include_extensions'] ?? VideoContainers::EDIT_TRACKS;
        $extensions = $this->extensions(array_values(array_map(Cast::toString(...), is_array($listed) ? $listed : [$listed])));

        // An empty list is one that was cleared, and it takes every extension.
        return $extensions === [] || VideoContainers::has($extensions, pathinfo($path, PATHINFO_EXTENSION));
    }
}
