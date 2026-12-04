<?php

declare(strict_types=1);

namespace App\Fixture\HostPlatform;

final class ReadsTheHost
{
    public function family(): string
    {
        return PHP_OS_FAMILY;
    }

    public function isWindowsByName(): bool
    {
        return stripos(\PHP_OS, 'WIN') === 0;
    }

    public function isWindowsBySeparator(): bool
    {
        return DIRECTORY_SEPARATOR === '\\';
    }

    public function isPosixBySeparator(): bool
    {
        return '/' == DIRECTORY_SEPARATOR;
    }

    public function isNotWindowsBySeparator(): bool
    {
        return DIRECTORY_SEPARATOR !== '\\' && DIRECTORY_SEPARATOR != '\\';
    }

    public function joins(string $directory, string $name): string
    {
        return $directory . DIRECTORY_SEPARATOR . $name;
    }

    public function isTheSeparator(string $character): bool
    {
        return $character === DIRECTORY_SEPARATOR;
    }
}

final class Authority
{
    public static function family(): string
    {
        return PHP_OS_FAMILY . PHP_OS . (DIRECTORY_SEPARATOR === '\\' ? 'w' : 'p');
    }
}

function entryPointCode(): bool
{
    return PHP_OS_FAMILY === 'Linux';
}
