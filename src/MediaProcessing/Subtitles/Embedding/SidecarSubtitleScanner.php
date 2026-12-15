<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Embedding;

use App\Core\Files\FolderListing;
use App\Core\Files\PhpErrorMessage;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\PathNormalizer;
use App\Library\Rename\SidecarFiles;

/**
 * Discovers subtitle sidecar files adjacent to a video and parses their filename tags for
 * language, forced and SDH. It reads the filesystem and nothing else, with no process and
 * no database.
 *
 * A file `Movie.en.forced.srt` next to `Movie.mkv` is a sidecar with language `en`
 * and the forced flag. A regional tag such as `Movie.pt-BR.srt` keeps its region.
 * {@see SidecarFiles::sidecarNames()} decides which files belong to the video, so this
 * scan takes exactly the files a rename moves with it. Only the extension ignores case.
 */
final class SidecarSubtitleScanner
{
    /**
     * The video's sidecars, or a failure with the system's reason when its folder cannot be listed.
     *
     * @param list<string> $exts allowed sidecar extensions
     * @return Result<list<array{path: string, extension: string, language: string, forced: bool, hearing: bool}>>
     */
    public function scan(string $videoPath, array $exts): Result
    {
        $dir = dirname($videoPath);
        $extSet = [];
        foreach ($exts as $ext) {
            $normalized = strtolower(trim($ext));
            if ($normalized !== '') {
                $extSet[$normalized] = true;
            }
        }
        if ($extSet === []) {
            return Result::successWithArray([], 'No subtitle file type to look for.', LogLevel::Debug);
        }

        // A failed scandir() raises several messages, and only the first names the reason.
        $reason = '';
        set_error_handler(static function (int $level, string $message) use (&$reason): bool {
            $reason = $reason === '' ? $message : $reason;

            return true;
        });
        try {
            $entries = FolderListing::scan(WindowsLongPath::forPhp($dir));
        } finally {
            restore_error_handler();
        }
        if ($entries === false) {
            return Result::fileSystemFailure("The folder could not be listed\n" . LogText::path($dir) . ': ' . PhpErrorMessage::of($reason, 'the system gave no reason'))
                ->withCategory(LogCategory::forClass(self::class));
        }
        $names = array_values(array_filter(
            $entries,
            static fn(string $entry): bool => $entry !== '.' && $entry !== '..',
        ));
        $videoName = $this->onDiskName(basename($videoPath), $names);
        $stem = SidecarFiles::stem($videoName);

        $out = [];
        foreach (SidecarFiles::sidecarNames($videoName, $names) as $entry) {
            $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
            if (!isset($extSet[$ext])) {
                continue;
            }
            $entryNoExt = pathinfo($entry, PATHINFO_FILENAME);
            // The character after the stem is a separator from SidecarFiles::SEPARATORS.
            $tag = $entryNoExt === $stem ? '' : substr($entryNoExt, strlen($stem) + 1);
            [$language, $forced, $hearing] = $this->parseTag($tag);
            $out[] = [
                'path'      => PathNormalizer::join($dir, $entry),
                'extension' => $ext,
                'language'  => $language,
                'forced'    => $forced,
                'hearing'   => $hearing,
            ];
        }

        return Result::successWithArray($out, 'Subtitle files listed.', LogLevel::Debug);
    }

    /**
     * Order sidecars for the mkvmerge command line so `.srt` tracks come last, which puts
     * the srt first among the embedded subtitle tracks.
     *
     * @param list<array{path: string, extension: string, language: string, forced: bool, hearing: bool}> $sidecars
     * @return list<array{path: string, extension: string, language: string, forced: bool, hearing: bool}>
     */
    public function orderSrtLast(array $sidecars): array
    {
        $nonSrt = array_values(array_filter($sidecars, static fn(array $s): bool => $s['extension'] !== 'srt'));
        $srt = array_values(array_filter($sidecars, static fn(array $s): bool => $s['extension'] === 'srt'));
        return array_merge($nonSrt, $srt);
    }

    /**
     * The video's name as the folder spells it, so a path whose case differs from the disk
     * still finds its sidecars and the video never counts as its own rival.
     *
     * @param list<string> $names
     */
    private function onDiskName(string $videoName, array $names): string
    {
        if (in_array($videoName, $names, true)) {
            return $videoName;
        }
        foreach ($names as $name) {
            if (strcasecmp($name, $videoName) === 0) {
                return $name;
            }
        }

        return $videoName;
    }

    /**
     * @return array{0: string, 1: bool, 2: bool} [language, forced, hearing]
     */
    private function parseTag(string $tag): array
    {
        $language = '';
        $forced = false;
        $hearing = false;
        foreach (explode('.', $tag) as $part) {
            $p = strtolower(trim($part));
            if ($p === '') {
                continue;
            }
            if ($p === 'forced') {
                $forced = true;
                continue;
            }
            if (in_array($p, ['sdh', 'hi', 'cc', 'hearing'], true)) {
                $hearing = true;
                continue;
            }
            if ($language === '' && !LanguageUtils::isFileNameWord($p) && preg_match('/^[a-z]{2,3}(?:-[a-z0-9]{2,8})*$/', $p) === 1) {
                $language = $this->formatLanguageTag($p);
            }
        }
        return [$language, $forced, $hearing];
    }

    /** A two-letter region is written in upper case, as BCP 47 spells it: `pt-BR`. */
    private function formatLanguageTag(string $tag): string
    {
        $subtags = explode('-', $tag);
        foreach ($subtags as $index => $subtag) {
            if ($index > 0 && preg_match('/^[a-z]{2}$/', $subtag) === 1) {
                $subtags[$index] = strtoupper($subtag);
            }
        }

        return implode('-', $subtags);
    }
}
