<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Waveform;

use App\Config\AppDataRoot;
use App\Core\Files\PrivateDataFile;
use App\Core\Utils\Json;

/**
 * The pages that wait for the waveform of a video's audio track, the video the read reads, and how
 * far the read has got, so one read serves every page that shows the same video and ends when none
 * of them waits.
 *
 * A page waits from the moment it asks for a waveform that is not kept until the read ends, and
 * stops waiting when the person presses Stop or Hide Waveform, closes the dialog, or leaves the
 * page. The read asks {@see isWanted()} while FFmpeg runs, so a Stop in one tab ends the read only
 * when no other tab still waits for it. A page that stopped waiting is remembered for
 * {@see RELEASED_SECONDS}, so a request the page sent before it stopped, which the server may take
 * after the release, cannot make it wait again. Each wait of a page has its own name, so the
 * same page waits again under a new name when the person shows the waveform again.
 *
 * Each video has one small JSON file in the runtime folder, read and written under one lock of the
 * folder, because the pages and the read are separate processes:
 * `{"reads": {"<audio track>": {"pages": [...], "path": "...", "read_minutes": 12, "total_minutes": 43}}, "released": {"<page>": <time>}}`.
 */
class WaveformReadRequests
{
    /** The folder of the files inside the runtime directory. */
    public const string FOLDER = AppDataRoot::WAVEFORM_READS_FOLDER;

    /** How long a page that stopped waiting is remembered, which outlasts any request it sent before. */
    public const int RELEASED_SECONDS = 900;

    /** @param string|null $runtimeDir the runtime directory, or null for the data root's own */
    public function __construct(private readonly ?string $runtimeDir = null) {}

    /**
     * Notes that this page waits for the waveform of this audio track of the video at `$path`, and
     * answers whether it does, which it does not when the page stopped waiting before.
     */
    public function wait(int $mediaFileId, int $audioStream, string $page, string $path): bool
    {
        $waits = false;
        $this->change($mediaFileId, static function (array $state) use ($audioStream, $page, $path, &$waits): array {
            if (isset($state['released'][$page])) {
                return $state;
            }
            $read = $state['reads'][$audioStream] ?? ['pages' => [], 'path' => $path, 'read_minutes' => 0, 'total_minutes' => null];
            if (!in_array($page, $read['pages'], true)) {
                $read['pages'][] = $page;
            }
            $read['path'] = $path;
            $state['reads'][$audioStream] = $read;
            $waits = true;

            return $state;
        });

        return $waits;
    }

    /** Notes that this page no longer waits for any waveform of the media file, and never will again. */
    public function release(int $mediaFileId, string $page, int $now): void
    {
        $this->change($mediaFileId, static function (array $state) use ($page, $now): array {
            foreach ($state['reads'] as $stream => $read) {
                $read['pages'] = array_values(array_filter($read['pages'], static fn(string $waiting): bool => $waiting !== $page));
                $state['reads'][$stream] = $read;
            }
            $state['released'][$page] = $now;
            $state['released'] = array_filter($state['released'], static fn(int $at): bool => $at > $now - self::RELEASED_SECONDS);

            return $state;
        });
    }

    /** Whether a page still waits for the waveform of this audio track. */
    public function isWanted(int $mediaFileId, int $audioStream): bool
    {
        return ($this->state($mediaFileId)['reads'][$audioStream]['pages'] ?? []) !== [];
    }

    /** The video the pages that wait for this audio track asked about, or null when none waits. */
    public function pathOf(int $mediaFileId, int $audioStream): ?string
    {
        $read = $this->state($mediaFileId)['reads'][$audioStream] ?? null;

        return $read === null || $read['pages'] === [] ? null : $read['path'];
    }

    /** Notes how far the read of this audio track has got, for a page that joins it later. */
    public function progress(int $mediaFileId, int $audioStream, int $readMinutes, ?int $totalMinutes): void
    {
        $this->change($mediaFileId, static function (array $state) use ($audioStream, $readMinutes, $totalMinutes): array {
            if (isset($state['reads'][$audioStream])) {
                $state['reads'][$audioStream]['read_minutes'] = $readMinutes;
                $state['reads'][$audioStream]['total_minutes'] = $totalMinutes;
            }

            return $state;
        });
    }

    /**
     * How far the read of this audio track has got, in whole minutes, with the minutes the
     * track plays or null when the video does not say.
     *
     * @return array{read_minutes: int, total_minutes: int|null}
     */
    public function progressOf(int $mediaFileId, int $audioStream): array
    {
        $read = $this->state($mediaFileId)['reads'][$audioStream] ?? null;

        return ['read_minutes' => $read['read_minutes'] ?? 0, 'total_minutes' => $read['total_minutes'] ?? null];
    }

    /** Forgets the read of this audio track and the pages that waited for it, once it ended. */
    public function forget(int $mediaFileId, int $audioStream): void
    {
        $this->change($mediaFileId, static function (array $state) use ($audioStream): array {
            unset($state['reads'][$audioStream]);

            return $state;
        });
    }

    /**
     * @param \Closure(array{reads: array<int, array{pages: list<string>, path: string, read_minutes: int, total_minutes: int|null}>, released: array<string, int>}): array{reads: array<int, array{pages: list<string>, path: string, read_minutes: int, total_minutes: int|null}>, released: array<string, int>} $change
     */
    private function change(int $mediaFileId, \Closure $change): void
    {
        $this->underLock(true, function () use ($mediaFileId, $change): void {
            $path = $this->path($mediaFileId);
            $before = @file_get_contents($path);
            $state = $change(self::parse($before === false ? '' : $before));
            $state['reads'] = array_filter($state['reads'], static fn(array $read): bool => $read['pages'] !== []);
            if ($state['reads'] === [] && $state['released'] === []) {
                // A video no page waits for, and no page stopped waiting for lately, keeps no file.
                @unlink($path);

                return;
            }
            @file_put_contents($path, (string) Json::encodeValue(['reads' => (object) $state['reads'], 'released' => (object) $state['released']]));
            (new PrivateDataFile())->restrict($path);
        });
    }

    /** @return array{reads: array<int, array{pages: list<string>, path: string, read_minutes: int, total_minutes: int|null}>, released: array<string, int>} */
    private function state(int $mediaFileId): array
    {
        $state = self::parse('');
        $this->underLock(false, function () use ($mediaFileId, &$state): void {
            $json = @file_get_contents($this->path($mediaFileId));
            $state = self::parse($json === false ? '' : $json);
        });

        return $state;
    }

    /**
     * Runs `$work` under the folder's lock, which is never deleted, so a file deleted under it
     * can never take a page another process writes at the same time. A lock that cannot be opened
     * runs the work unheld, because a permissions problem in the runtime folder is no reason to
     * draw no waveform.
     *
     * @param bool $exclusive whether the work changes the files, which no other work may then read
     * @param \Closure(): void $work
     */
    private function underLock(bool $exclusive, \Closure $work): void
    {
        $directory = $this->directory();
        if (!is_dir($directory)) {
            @mkdir($directory, 0775, true);
        }
        $lock = $directory . '/.lock';
        if (!is_file($lock)) {
            (new PrivateDataFile())->createEmpty($lock);
        }
        $handle = @fopen($lock, 'ce');
        if ($handle === false) {
            $work();

            return;
        }
        try {
            flock($handle, $exclusive ? LOCK_EX : LOCK_SH);
            $work();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** @return array{reads: array<int, array{pages: list<string>, path: string, read_minutes: int, total_minutes: int|null}>, released: array<string, int>} */
    private static function parse(string $json): array
    {
        $decoded = $json === '' ? null : Json::decodeValue($json, $error);
        $reads = [];
        $released = [];
        if (!is_array($decoded)) {
            return ['reads' => $reads, 'released' => $released];
        }
        foreach (is_array($decoded['reads'] ?? null) ? $decoded['reads'] : [] as $stream => $read) {
            if (!ctype_digit((string) $stream) || !is_array($read) || !is_string($read['path'] ?? null)) {
                continue;
            }
            $pages = is_array($read['pages'] ?? null) ? array_values(array_filter($read['pages'], 'is_string')) : [];
            $total = $read['total_minutes'] ?? null;
            $reads[(int) $stream] = [
                'pages' => $pages,
                'path' => $read['path'],
                'read_minutes' => is_int($read['read_minutes'] ?? null) ? $read['read_minutes'] : 0,
                'total_minutes' => is_int($total) ? $total : null,
            ];
        }
        foreach (is_array($decoded['released'] ?? null) ? $decoded['released'] : [] as $page => $at) {
            if (is_int($at)) {
                $released[(string) $page] = $at;
            }
        }

        return ['reads' => $reads, 'released' => $released];
    }

    private function path(int $mediaFileId): string
    {
        return $this->directory() . '/' . $mediaFileId . '.json';
    }

    private function directory(): string
    {
        return rtrim($this->runtimeDir ?? AppDataRoot::runtimeDir(), '/\\') . '/' . self::FOLDER;
    }
}
