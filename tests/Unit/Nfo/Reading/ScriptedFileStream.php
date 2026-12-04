<?php

declare(strict_types=1);

namespace Tests\Unit\Nfo\Reading;

/** An open file whose bytes and stats a test writes down, so a file that changes is repeatable. */
final class ScriptedFileStream
{
    public const string SCHEME = 'scripted-nfo';

    public static string $bytes = '';

    /** @var list<array{size: int, mtime: int}> what each stat answers, the last for every later one */
    public static array $stats = [];

    public static int $mode = 0o100000;

    public static int $bytesRead = 0;

    /** @var resource|null set by PHP */
    public $context;

    private int $position = 0;

    private int $statsAnswered = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_read(int $count): string
    {
        $chunk = substr(self::$bytes, $this->position, $count);
        $this->position += strlen($chunk);
        self::$bytesRead += strlen($chunk);

        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen(self::$bytes);
    }

    /** @return array<string, int> */
    public function stream_stat(): array
    {
        $stat = self::$stats[min($this->statsAnswered, count(self::$stats) - 1)];
        $this->statsAnswered++;

        return ['mode' => self::$mode, ...$stat];
    }
}
