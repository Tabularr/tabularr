<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

/** Not allowlisted. Every call below must be reported. */
final class ShellStringBuilder
{
    public function probe(string $path): string
    {
        return 'ffprobe -i ' . escapeshellarg($path);
    }

    public function sanitize(string $command): string
    {
        return escapeshellcmd($command);
    }
}

/** Stands in for the allowlisted classes. A shell is genuinely unavoidable here. */
final class AllowedShellStringBuilder
{
    public function background(string $script, string $log): string
    {
        return 'nohup ' . escapeshellarg($script) . ' >> ' . escapeshellarg($log) . ' 2>&1 & echo $!';
    }
}

/** Argv, the way every command builder is meant to look. Nothing to report. */
final class ArgvBuilder
{
    /** @return list<string> */
    public function probe(string $path): array
    {
        return ['ffprobe', '-i', $path];
    }
}
