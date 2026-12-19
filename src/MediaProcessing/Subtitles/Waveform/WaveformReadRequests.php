<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Waveform;

use App\Config\AppDataRoot;
use App\Core\Files\PrivateDataFile;
use App\Core\Utils\Json;

/**
 * The pages that wait for the waveform of a video's audio track, and how far its read has got,
 * so one read serves every page that shows the same video and ends when none of them waits.
 *
 * A page waits from the moment it asks for a waveform that is not kept until the read ends, and
 * stops waiting when the person presses Stop or Hide Waveform, closes the dialog, or leaves the
 * page. The read asks {@see isWanted()} while FFmpeg runs, so a Stop in one tab ends the read
 * only when no other tab still waits for it. Each video has one small JSON file in the runtime
 * folder, `{"<audio track>": {"pages": [...], "read_minutes": 12, "total_minutes": 43}}`, read
 * and written under one lock of the folder, because the pages and the read are separate requests.
 */
class WaveformReadRequests
{
    /** The folder of the files inside the runtime directory. */
    public const string FOLDER = 'waveform-reads';

    /** @param string|null $runtimeDir the runtime directory, or null for the data root's own */
    public function __construct(private readonly ?string $runtimeDir = null) {}

    /** Notes that this page waits for the waveform of this audio track of the media file. */
    public function wait(int $mediaFileId, int $audioStream, string $page): void
    {
        $this->change($mediaFileId, static function (array $reads) use ($audioStream, $page): array {
            $read = $reads[$audioStream] ?? ['pages' => [], 'read_minutes' => 0, 'total_minutes' => null];
            if (!in_array($page, $read['pages'], true)) {
                $read['pages'][] = $page;
            }
            $reads[$audioStream] = $read;

            return $reads;
        });
    }

    /** Notes that this page no longer waits for any waveform of the media file. */
    public function release(int $mediaFileId, string $page): void
    {
        $this->change($mediaFileId, static function (array $reads) use ($page): array {
            foreach ($reads as $stream => $read) {
                $read['pages'] = array_values(array_filter($read['pages'], static fn(string $waiting): bool => $waiting !== $page));
                $reads[$stream] = $read;
            }

            return $reads;
        });
    }

    /** Whether a page still waits for the waveform of this audio track. */
    public function isWanted(int $mediaFileId, int $audioStream): bool
    {
        return ($this->reads($mediaFileId)[$audioStream]['pages'] ?? []) !== [];
    }

    /** Notes how far the read of this audio track has got, for a page that joins it later. */
    public function progress(int $mediaFileId, int $audioStream, int $readMinutes, ?int $totalMinutes): void
    {
        $this->change($mediaFileId, static function (array $reads) use ($audioStream, $readMinutes, $totalMinutes): array {
            if (isset($reads[$audioStream])) {
                $reads[$audioStream]['read_minutes'] = $readMinutes;
                $reads[$audioStream]['total_minutes'] = $totalMinutes;
            }

            return $reads;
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
        $read = $this->reads($mediaFileId)[$audioStream] ?? null;

        return ['read_minutes' => $read['read_minutes'] ?? 0, 'total_minutes' => $read['total_minutes'] ?? null];
    }

    /** Forgets the read of this audio track and the pages that waited for it, once it ended. */
    public function forget(int $mediaFileId, int $audioStream): void
    {
        $this->change($mediaFileId, static function (array $reads) use ($audioStream): array {
            unset($reads[$audioStream]);

            return $reads;
        });
    }

    /**
     * @param \Closure(array<int, array{pages: list<string>, read_minutes: int, total_minutes: int|null}>): array<int, array{pages: list<string>, read_minutes: int, total_minutes: int|null}> $change
     */
    private function change(int $mediaFileId, \Closure $change): void
    {
        $this->underLock(true, function () use ($mediaFileId, $change): void {
            $path = $this->path($mediaFileId);
            $before = @file_get_contents($path);
            $reads = array_filter(
                $change(self::parse($before === false ? '' : $before)),
                static fn(array $read): bool => $read['pages'] !== [],
            );
            if ($reads === []) {
                // A video no page waits for keeps no file, so the folder holds only reads that run.
                @unlink($path);

                return;
            }
            @file_put_contents($path, (string) Json::encodeValue($reads));
            (new PrivateDataFile())->restrict($path);
        });
    }

    /** @return array<int, array{pages: list<string>, read_minutes: int, total_minutes: int|null}> */
    private function reads(int $mediaFileId): array
    {
        $reads = [];
        $this->underLock(false, function () use ($mediaFileId, &$reads): void {
            $json = @file_get_contents($this->path($mediaFileId));
            $reads = self::parse($json === false ? '' : $json);
        });

        return $reads;
    }

    /**
     * Runs `$work` under the folder's lock, which is never deleted, so a file deleted under it
     * can never take a page another request writes at the same time. A lock that cannot be opened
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
        $handle = @fopen($lock, 'c');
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

    /** @return array<int, array{pages: list<string>, read_minutes: int, total_minutes: int|null}> */
    private static function parse(string $json): array
    {
        $decoded = $json === '' ? null : Json::decodeValue($json, $error);
        if (!is_array($decoded)) {
            return [];
        }
        $reads = [];
        foreach ($decoded as $stream => $read) {
            if (!is_int($stream) && !ctype_digit((string) $stream) || !is_array($read)) {
                continue;
            }
            $pages = is_array($read['pages'] ?? null) ? array_values(array_filter($read['pages'], 'is_string')) : [];
            $total = $read['total_minutes'] ?? null;
            $reads[(int) $stream] = [
                'pages' => $pages,
                'read_minutes' => is_int($read['read_minutes'] ?? null) ? $read['read_minutes'] : 0,
                'total_minutes' => is_int($total) ? $total : null,
            ];
        }

        return $reads;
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
