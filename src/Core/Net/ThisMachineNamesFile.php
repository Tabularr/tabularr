<?php

declare(strict_types=1);

namespace App\Core\Net;

use App\Config\AppDataRoot;
use App\Core\Utils\Json;

/**
 * The file under the runtime folder that holds the names of this computer that only the system's
 * resolver gives, which is its fully qualified name, so a request reads them there and never waits
 * for the resolver. {@see ThisMachineNamesDuty} in the background runner writes it, and every
 * process that asks {@see ThisMachineNames} reads it.
 *
 * Until the runner has written it, as on the first start of a new install, it holds nothing, and
 * this computer's other names, which need no lookup, are the only ones known.
 */
final readonly class ThisMachineNamesFile
{
    public const string FILE_NAME = AppDataRoot::THIS_MACHINE_NAMES;

    public function __construct(private string $path) {}

    /**
     * The names the runner wrote, or none when it wrote nothing yet or the file cannot be read.
     *
     * @return list<string>
     */
    public function names(): array
    {
        $handle = @fopen($this->path, 'rb');
        if ($handle === false) {
            return [];
        }
        // A shared lock, so a read never meets the runner's write half done.
        $text = flock($handle, LOCK_SH) ? (string) stream_get_contents($handle) : '';
        fclose($handle);

        return array_values(array_filter(Json::decodeArrayOrEmpty($text), is_string(...)));
    }

    /**
     * Writes the names, which replace what the file held.
     *
     * @param list<string> $names
     * @return bool whether the file was written
     */
    public function write(array $names): bool
    {
        if (!is_dir(dirname($this->path))) {
            @mkdir(dirname($this->path), 0700, true);
        }
        $text = Json::encodeValue(array_values($names));
        $handle = @fopen($this->path, 'c+b');
        if ($text === null || $handle === false) {
            return false;
        }
        $kept = flock($handle, LOCK_EX) && ftruncate($handle, 0) && rewind($handle) && @fwrite($handle, $text) === strlen($text) && @fflush($handle);
        fclose($handle);

        return $kept;
    }
}
