<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Config\AppDataRoot;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;

/**
 * Remembers, for every process of the app at once, that a program is the tool it was found for,
 * so the version banner {@see VersionBannerCheck} asks for runs once per program file rather than
 * once in each newly started web worker, task worker, and background runner.
 *
 * {@see ToolAvailability} keeps each verdict in its worker's own cache, so every new worker ran the
 * banners of all six media tools before its first page, about 300 ms of a 447 ms page with the disk
 * cache dropped, FFmpeg's alone 182 ms. The verdicts are kept here in one small file in the
 * runtime directory, beside the other values the app produces about itself and can lose.
 *
 * A verdict is keyed by the tool, the program's path, its size, and its modification time, so a
 * program that is replaced, as an update replaces it, is asked again, and one moved to another
 * path is asked under that path. Only a pass is kept. A refusal is asked again by each worker,
 * because it can come from something that passes, such as a cold disk that kept a program past
 * the time limit, and a program that is not the tool is rare and the task that needs it is refused
 * either way.
 *
 * It is best-effort throughout. A file that cannot be read reads as no verdict, which costs one
 * banner, and one that cannot be written leaves the next worker to ask again.
 */
final class SharedToolIdentityCheck implements ToolIdentityCheck
{
    /** The file name inside the runtime directory. */
    public const string FILE_NAME = AppDataRoot::TOOL_IDENTITY;

    public function __construct(
        private readonly ToolIdentityCheck $check,
        private readonly string $path,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** @phpstan-impure */
    public function mismatch(ExternalTool $tool, string $path): ?string
    {
        $key = self::key($tool, $path);
        if ($key === null) {
            return $this->check->mismatch($tool, $path);
        }

        $passed = $this->read();
        if (($passed[$key] ?? false) === true) {
            return null;
        }

        $mismatch = $this->check->mismatch($tool, $path);
        if ($mismatch === null) {
            $this->remember($passed, $tool, $path, $key)->log($this->resultHandler, __METHOD__);
        }

        return $mismatch;
    }

    /**
     * The key of a verdict about the program at `$path` as it is now, or null when the file cannot
     * be read, which is then asked every time as before.
     */
    public static function key(ExternalTool $tool, string $path): ?string
    {
        clearstatcache(true, $path);
        $size = @filesize($path);
        $modified = @filemtime($path);
        if ($size === false || $modified === false) {
            return null;
        }

        return $tool->value . '|' . $path . '|' . $size . '|' . $modified;
    }

    /** @return array<string, bool> */
    private function read(): array
    {
        $raw = @file_get_contents($this->path);
        if ($raw === false || $raw === '') {
            return [];
        }

        $decoded = Json::decodeStored($raw, $jsonError);
        if ($jsonError !== null || !is_array($decoded) || !is_array($decoded['passed'] ?? null)) {
            return [];
        }

        $passed = [];
        foreach ($decoded['passed'] as $key => $value) {
            if (is_string($key) && $value === true) {
                $passed[$key] = true;
            }
        }

        return $passed;
    }

    /**
     * Adds the pass and drops every earlier verdict about the same tool at the same path, which was
     * about a file that is no longer there, so the file holds at most one entry per tool and path.
     *
     * It writes a sibling temporary file and renames it over the target, as
     * {@see \App\Core\Diagnostics\AppProcessTableCache} does, with a name unique per write, because
     * the workers that write at once are threads of one process and share a pid. Two workers that
     * miss at the same moment both write, and the later rename wins with a file that holds its own
     * pass, which costs the other's pass one more banner at most.
     *
     * @param array<string, bool> $passed
     * @return Result<null>
     */
    private function remember(array $passed, ExternalTool $tool, string $path, string $key): Result
    {
        $prefix = $tool->value . '|' . $path . '|';
        foreach (array_keys($passed) as $earlier) {
            if (str_starts_with($earlier, $prefix)) {
                unset($passed[$earlier]);
            }
        }
        $passed[$key] = true;

        $payload = Json::encodeStored(['passed' => $passed], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($payload === null) {
            return Result::invalidJsonFailure('Could not encode the media tools that passed their version check.');
        }

        $directory = dirname($this->path);
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            return Result::fileSystemFailure('Could not write the media tools that passed their version check.');
        }

        $temporary = sprintf('%s.%d.%s.tmp', $this->path, Cast::toInt(getmypid()), bin2hex(random_bytes(4)));
        if (@file_put_contents($temporary, $payload, LOCK_EX) === false) {
            return Result::fileSystemFailure('Could not write the media tools that passed their version check.');
        }

        if (!@rename($temporary, $this->path)) {
            @unlink($temporary);

            return Result::fileSystemFailure('Could not write the media tools that passed their version check.');
        }

        return Result::success();
    }
}
