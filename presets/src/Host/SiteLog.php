<?php

declare(strict_types=1);

namespace PresetSite\Host;

/**
 * Writes what went wrong to a file above the web root, one file for each month.
 *
 * A line is a sentence of this site's own. It never holds a token, a session, an address, or
 * anything a person typed.
 */
final readonly class SiteLog
{
    public const string FOLDER = HostConfig::FOLDER . '/log';

    /** How many months of lines are kept, this one included. */
    private const int MONTHS = 3;

    private const int MAX_BYTES = 1_048_576;

    /**
     * @param string $root The tree. One without the operator's folder gets no log.
     */
    public function __construct(
        private string $root,
        private int $now,
    ) {}

    public function write(string $line): void
    {
        $folder = $this->root . '/' . self::FOLDER;
        if (!is_dir($folder) && (!is_dir(dirname($folder)) || !@mkdir($folder, 0o700))) {
            return;
        }
        $line = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $line);
        $file = $folder . '/' . gmdate('Y-m', $this->now) . '.log';
        // A month that went wrong this often needs no more lines.
        if (is_file($file) && filesize($file) > self::MAX_BYTES) {
            return;
        }
        @file_put_contents($file, gmdate('Y-m-d H:i:s', $this->now) . ' ' . $line . "\n", FILE_APPEND | LOCK_EX);
    }

    /** Deletes the months that are no longer kept. */
    public function trim(): void
    {
        $files = glob($this->root . '/' . self::FOLDER . '/*.log') ?: [];
        sort($files);
        foreach (array_slice($files, 0, -self::MONTHS) as $file) {
            @unlink($file);
        }
    }
}
