<?php

declare(strict_types=1);

namespace Tests\PHPStan\data\MediaServerRequests;

/** Each form of a request that could reach beyond one title, and the requests that stay allowed. */
final class Requests
{
    public function forcedQueryString(string $key, string $path): string
    {
        return '/library/sections/' . $key . '/refresh?path=' . rawurlencode($path) . '&force=1';
    }

    /** @return array<string, string> */
    public function forcedQueryArray(): array
    {
        return ['force' => '1'];
    }

    public function forcedQueryBuilt(string $path): string
    {
        return http_build_query(['path' => $path, 'force' => 1]);
    }

    public function analyze(string $id): string
    {
        return '/library/metadata/' . $id . '/analyze';
    }

    public function everySection(): string
    {
        return '/library/sections/all/refresh';
    }

    public function forcedInAnotherSpelling(): string
    {
        return '?FORCE=true';
    }

    /** Allowed: the metadata refresh of one item by its rating key. */
    public function oneItem(string $ratingKey): string
    {
        return '/library/metadata/' . $ratingKey . '/refresh';
    }

    /** Allowed: a library scan of one folder, and of one section. */
    public function libraryScans(string $key, string $path): string
    {
        return '/library/sections/' . $key . '/refresh' . '?' . http_build_query(['path' => $path]);
    }
}
