<?php

declare(strict_types=1);

namespace Site\Content;

/**
 * Reads the entries of a `covers` header and checks that each one names something real.
 *
 * An entry is a path under the repository, a file or a folder, or an id: `setting:`,
 * `task:` and `page:` from `AppNames`, and `route:` for a path of the API description.
 * `tools/docs-affected.php` lists a page when a branch changes what an entry names.
 */
final readonly class Covers
{
    public const string ROUTE = 'route';

    /**
     * @param list<string> $routes The API description's paths, such as `/api/v1/jobs`.
     */
    public function __construct(
        private string $repository,
        private AppNames $names,
        private array $routes,
    ) {}

    /**
     * The repository's covers targets, with the routes read from `api/openapi.json`.
     */
    public static function forRepository(string $repository, AppNames $names): self
    {
        $json = is_file($repository . '/api/openapi.json') ? file_get_contents($repository . '/api/openapi.json') : false;

        return new self($repository, $names, self::routesOf($json === false ? '' : $json));
    }

    /**
     * The paths of an API description.
     *
     * @return list<string>
     */
    public static function routesOf(string $json): array
    {
        $spec = json_decode($json, true);

        return is_array($spec) && is_array($spec['paths'] ?? null) ? array_map(strval(...), array_keys($spec['paths'])) : [];
    }

    /**
     * Whether an entry is an id rather than a path.
     */
    public static function isId(string $entry): bool
    {
        return preg_match('/^(?:setting|task|page|' . self::ROUTE . '):/', $entry) === 1;
    }

    /**
     * Whether an entry matches a changed path or a changed id.
     *
     * A path entry matches the file it names and everything under the folder it names.
     *
     * @param list<string> $changedPaths
     * @param list<string> $changedIds
     */
    public static function matches(string $entry, array $changedPaths, array $changedIds): bool
    {
        if (self::isId($entry)) {
            return in_array($entry, $changedIds, true);
        }

        $folder = rtrim($entry, '/') . '/';
        foreach ($changedPaths as $path) {
            if ($path === $entry || str_starts_with($path, $folder)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Why an entry names nothing, or null when it names something real.
     */
    public function problem(string $entry): ?string
    {
        if (self::isId($entry)) {
            [$kind, $key] = explode(':', $entry, 2);
            $known = $kind === self::ROUTE ? in_array($key, $this->routes, true) : $this->names->has($entry);

            return $known ? null : 'which Tabularr does not have';
        }

        if ($entry === '' || str_starts_with($entry, '/') || str_contains($entry, '\\')
            || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $entry) === 1) {
            return 'which is not a path under the repository';
        }

        // Windows finds a path in any case, so the real path's spelling is compared too.
        $real = realpath($this->repository . '/' . $entry);

        return $real !== false && str_ends_with(str_replace('\\', '/', $real), '/' . rtrim($entry, '/'))
            ? null
            : 'which does not exist';
    }
}
