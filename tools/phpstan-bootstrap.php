<?php

declare(strict_types=1);

/**
 * Runs PHPStan and its workers below normal CPU priority inside a landing, and idle elsewhere, and
 * keeps a run over some files from changing what a later run says of the others.
 *
 * `phpstan.neon` lists it under `bootstrapFiles`, which PHPStan loads in every process.
 */

require_once __DIR__ . '/cpu-priority.php';

lower_cpu_priority(true);

/*
 * PHPStan caches which names the doc comments of a file can use, one entry for each file. It reads a
 * file it does not analyze without its function bodies, so that entry knows no class and no function
 * inside one. A later run that analyzes the file then loses their doc comments, and reports types as
 * missing that they name. So the entry of a file that is not analyzed has a place of its own.
 *
 * PHPStan 2.2 has no setting for it, and `$container` is what it gives a bootstrap file.
 */
if (isset($container) && $container instanceof PHPStan\DependencyInjection\Container) {
    $cache = $container->getByType(PHPStan\Cache\Cache::class);
    $storage = new ReflectionProperty($cache, 'storage');
    $kept = $storage->getValue($cache);
    $analyzed = array_map(
        static fn(string $path): string => rtrim(strtr((string) (realpath($path) ?: $path), '\\', '/'), '/'),
        array_values(array_filter((array) $container->getParameter('analysedPaths'), is_string(...))),
    );
    if ($kept instanceof PHPStan\Cache\CacheStorage) {
        $storage->setValue($cache, new class ($kept, $analyzed) implements PHPStan\Cache\CacheStorage {
            private const string PREFIX = 'ftm-';

            /** @param list<string> $analyzed */
            public function __construct(private readonly PHPStan\Cache\CacheStorage $kept, private readonly array $analyzed) {}

            public function load(string $key, string $variableKey): mixed
            {
                return $this->kept->load(...$this->place($key, $variableKey));
            }

            public function save(string $key, string $variableKey, mixed $data): void
            {
                $this->kept->save(...[...$this->place($key, $variableKey), $data]);
            }

            /** @return array{non-empty-string, string} */
            private function place(string $key, string $variableKey): array
            {
                if (!str_starts_with($key, self::PREFIX)) {
                    return [$key, $variableKey];
                }
                $path = strtr(substr($key, strlen(self::PREFIX)), '\\', '/');
                $isAnalyzed = array_any(
                    $this->analyzed,
                    static fn(string $folder): bool => strcasecmp($path, $folder) === 0 || strncasecmp($path, $folder . '/', strlen($folder) + 1) === 0,
                );

                // An entry without this word may be of a run that did not analyze the file.
                return $isAnalyzed ? [$key, $variableKey . '-whole'] : [$key . '-without-bodies', $variableKey];
            }
        });
    }
}
