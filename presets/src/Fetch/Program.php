<?php

declare(strict_types=1);

namespace PresetSite\Fetch;

/**
 * Runs a program of this machine whose answer another machine writes, and takes no more of it than asked for.
 */
final class Program
{
    private const int STEP = 65_536;

    /** How much of what a program says of its errors is shown. */
    private const int SAID_BYTES = 2_000;

    /**
     * Runs a program, and keeps its answer or writes it to a file. One that answers more is ended, and its
     * exit code is 1.
     *
     * @param list<string> $command
     * @param int          $most How many bytes it may answer.
     * @param string       $file Where the answer goes, or empty to have it back.
     * @return array{code: int, output: string}
     */
    public static function run(array $command, int $most, string $file = ''): array
    {
        $bad     = ['code' => 1, 'output' => ''];
        $errors  = tmpfile();
        $target  = $file === '' ? null : @fopen($file, 'wb');
        if ($errors === false || $target === false) {
            return $bad;
        }
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => $errors], $pipes);
        if ($process === false) {
            return $bad;
        }
        fclose($pipes[0]);
        $output = '';
        $bytes  = 0;
        $isGood = true;
        while ($isGood && !feof($pipes[1])) {
            $part   = (string) fread($pipes[1], self::STEP);
            $bytes += strlen($part);
            $isGood = $bytes <= $most && ($target === null || fwrite($target, $part) === strlen($part));
            $output = $target === null && $isGood ? $output . $part : $output;
        }
        fclose($pipes[1]);
        if (!$isGood) {
            proc_terminate($process);
        }
        $code   = proc_close($process);
        $isKept = $target === null || fclose($target);
        rewind($errors);
        $said = trim((string) stream_get_contents($errors, self::SAID_BYTES));
        if ($said !== '') {
            fwrite(STDERR, self::plain($said, self::SAID_BYTES) . "\n");
        }

        return $isGood && $isKept ? ['code' => $code, 'output' => $output] : $bad;
    }

    /** A text of another machine as a terminal shows it: its letters alone, which command nothing. */
    public static function plain(string $text, int $most = 80): string
    {
        return (string) preg_replace('/[^\x20-\x7E\n]/', '?', substr($text, 0, $most));
    }
}
