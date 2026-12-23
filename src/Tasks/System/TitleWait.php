<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\SettingsRegistry;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\EpisodeCode;
use App\Core\Utils\ListWords;
use App\Core\Utils\PathNormalizer;
use App\Library\FileUse\FileUseCause;
use App\Library\FileUse\FileUseVerdict;

/**
 * What holds one title back from its rescan: each file or folder below it that a file use
 * check found in use, with the verdict that says why.
 *
 * A title waits for the few paths in use, and its other files are free. The sentence therefore
 * names the title and the paths that hold it, grouped by what holds them, as in "The Voice (2011)
 * waits for S26E07, which is still being copied into its folder, and for 23 files Tdarr has
 * staged to replace.", and it never counts the free files as in use.
 *
 * A folder is busy while a file below it is written, so the sentence names a busy folder only
 * when no file or folder below it is in use too, which is when the folder alone says why the
 * title waits, as after a file was removed from it.
 */
final readonly class TitleWait
{
    /**
     * @param list<array{path: string, folder: bool, verdict: FileUseVerdict}> $holds The paths
     *        in use, the title folder or a folder below it among them, in the order the walk
     *        found them.
     * @param HostPlatform|null $platform The system the paths are read as, and null is this computer's.
     */
    public function __construct(
        public string $titlePath,
        public array $holds,
        private ?HostPlatform $platform = null,
    ) {}

    /** The title as its folder names it, as "The Voice (2011)". */
    public function titleName(): string
    {
        $name = $this->nameOf($this->titlePath);

        return $name === '' ? $this->titlePath : $name;
    }

    /** @return list<string> The paths in use. */
    public function paths(): array
    {
        return array_column($this->holds, 'path');
    }

    /** The first path the sentence names, which the log names too. */
    public function firstPath(): string
    {
        return $this->named()[0]['path'] ?? $this->titlePath;
    }

    /**
     * The verdict of the first path the sentence names, so a run counts its cause and its
     * connection rather than a use it cannot name, or the busy folder above it.
     */
    public function firstVerdict(): ?FileUseVerdict
    {
        return $this->named()[0]['verdict'] ?? null;
    }

    /** How many of the paths in use are files rather than folders. */
    public function fileCount(): int
    {
        return count(array_filter($this->holds, static fn(array $hold): bool => !$hold['folder']));
    }

    /**
     * The sentence that says what holds the title and what follows. `$askNames` are the
     * connections the rescan goes to once it is free, such as "Sonarr". With none, the sentence
     * says only that Tabularr asks for the rescan.
     *
     * @param list<string> $askNames
     */
    public function sentence(array $askNames): string
    {
        $parts = $this->parts();
        if ($parts === []) {
            $parts = ['a file in use'];
        }
        $last = count($parts) - 1;
        foreach ($parts as $i => $part) {
            $parts[$i] = match (true) {
                $i === 0 => $part,
                $i === $last => 'and for ' . $part,
                default => 'for ' . $part,
            };
        }
        $done = count($this->named()) === 1 ? 'it is done' : 'they are done';
        $asks = $askNames === []
            ? 'Tabularr asks for its rescan once ' . $done
            : 'Tabularr asks ' . ListWords::joined($askNames) . ' to rescan it once ' . $done;

        return sprintf('%s waits for %s. %s.', $this->titleName(), implode(', ', $parts), $asks);
    }

    /**
     * One phrase per kind of use, in the order the walk first found each kind. A kind with one
     * path names it, and a kind with more counts them.
     *
     * @return list<string>
     */
    private function parts(): array
    {
        $groups = [];
        foreach ($this->named() as $hold) {
            $folder = $hold['folder'];
            $verdict = $hold['verdict'];
            $key = ($folder ? 'folder' : 'file') . '|' . $verdict->cause->value . '|' . ($verdict->cause->carriesConnectionType() ? $verdict->source : '') . '|' . $verdict->action;
            $groups[$key] ??= ['folder' => $folder, 'verdict' => $verdict, 'paths' => []];
            $groups[$key]['paths'][] = $hold['path'];
        }

        $parts = [];
        foreach ($groups as $group) {
            $count = count($group['paths']);
            $parts[] = $group['folder']
                ? $this->folderPhrase($group['paths'][0], $count)
                : ($count === 1
                    ? $this->fileLabel($group['paths'][0]) . ', ' . self::singularUse($group['verdict'])
                    : CountFormatter::format($count) . ' files ' . self::pluralUse($group['verdict']));
        }

        return $parts;
    }

    /**
     * The holds the sentence names: every file in use, and each busy folder with no other path
     * in use below it.
     *
     * @return list<array{path: string, folder: bool, verdict: FileUseVerdict}>
     */
    private function named(): array
    {
        $keys = array_map(static fn(array $hold): string => rtrim(PathNormalizer::onDiskKey($hold['path']), '/') . '/', $this->holds);

        return array_values(array_filter($this->holds, static function (array $hold, int $i) use ($keys): bool {
            if (!$hold['folder']) {
                return true;
            }
            foreach ($keys as $j => $key) {
                if ($j !== $i && $key !== $keys[$i] && str_starts_with($key, $keys[$i])) {
                    return false;
                }
            }

            return true;
        }, ARRAY_FILTER_USE_BOTH));
    }

    private function folderPhrase(string $path, int $count): string
    {
        $when = 'in the last ' . DurationFormatter::words(SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS);
        if ($count > 1) {
            return CountFormatter::format($count) . ' of its folders, where files were added or removed ' . $when;
        }
        $name = $this->sameAsTitle($path) ? '' : ' ' . $this->nameOf($path);

        return 'its folder' . $name . ', where files were added or removed ' . $when;
    }

    /** The clause that follows one file's name, as in "which Tdarr has staged to replace". */
    private static function singularUse(FileUseVerdict $verdict): string
    {
        return match ($verdict->cause) {
            FileUseCause::IncompleteTail => 'which is still being copied into its folder',
            FileUseCause::RecentModification => 'which is still being written',
            FileUseCause::ProcessingQueue => 'which ' . self::encoderUse($verdict),
            FileUseCause::Playback => 'which is playing in ' . $verdict->source,
            FileUseCause::EncoderSibling => 'which an encoder is writing a new copy of',
            default => 'which another program is using',
        };
    }

    /** The clause that follows a count of files, as in "Tdarr has staged to replace". */
    private static function pluralUse(FileUseVerdict $verdict): string
    {
        return match ($verdict->cause) {
            FileUseCause::IncompleteTail => 'that are still being copied into its folder',
            FileUseCause::RecentModification => 'that are still being written',
            FileUseCause::ProcessingQueue => self::encoderUse($verdict),
            FileUseCause::Playback => 'that are playing in ' . $verdict->source,
            FileUseCause::EncoderSibling => 'that an encoder is writing new copies of',
            default => 'that another program is using',
        };
    }

    /** What an encoder does with a file it holds, as its probe says it, such as "Tdarr has queued". */
    private static function encoderUse(FileUseVerdict $verdict): string
    {
        return $verdict->source . ' ' . ($verdict->action === '' ? 'is processing' : $verdict->action);
    }

    private function nameOf(string $path): string
    {
        return PathNormalizer::baseName($path, $this->platform);
    }

    /**
     * The name a person knows a file by: the season and episode numbers its name holds, as
     * "S26E07" or "S26E07-E08", and its file name otherwise.
     */
    private function fileLabel(string $path): string
    {
        $name = $this->nameOf($path);
        $code = EpisodeCode::ofFile(self::episodesIn($name));

        return $code === '' ? $name : $code;
    }

    /**
     * Each episode a file name numbers, as its season and its number. A dash between two numbers is
     * a run from the one to the other, and two numbers side by side are the two alone. A number with
     * no E before it is an episode only after a dash, where it is higher than the one before.
     *
     * @return list<array{int, int}>
     */
    private static function episodesIn(string $name): array
    {
        $episodes = [];
        preg_match_all('/(?<![A-Za-z0-9])S(\d{1,4})E(\d{1,4})((?:-?E\d{1,4}|-\d{2,3}(?![A-Za-z0-9]))*)(?![0-9])/i', $name, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $season = (int) $match[1];
            $last = (int) $match[2];
            $episodes[] = [$season, $last];
            preg_match_all('/(-?)(E?)(\d+)/i', $match[3], $further, PREG_SET_ORDER);
            foreach ($further as [, $dash, $letter, $digits]) {
                $number = (int) $digits;
                if ($number <= $last && $letter === '') {
                    break;
                }
                foreach ($dash !== '' && $number > $last ? range($last + 1, $number) : [$number] as $episode) {
                    $episodes[] = [$season, $episode];
                }
                $last = $number;
            }
        }

        return $episodes;
    }

    private function sameAsTitle(string $path): bool
    {
        return PathNormalizer::onDiskKey($path) === PathNormalizer::onDiskKey($this->titlePath);
    }
}
