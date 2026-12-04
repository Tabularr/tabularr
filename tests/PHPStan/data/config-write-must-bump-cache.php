<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

// GOOD: has both executeWrite and bump in the same method.
class GoodCacheWriter
{
    public function saveSomething(): void
    {
        $this->executeWrite($stmt);
        $this->bump();
    }

    private function executeWrite($stmt): void {}
    private function bump(): void {}
}

// BAD: has executeWrite but no bump.
class BadCacheWriter
{
    public function saveSomething(): void
    {
        $this->executeWrite($stmt);
    }

    private function executeWrite($stmt): void {}
}

// GOOD: config.json is a persistence store too. File_put_contents paired with a
// bump is the ConfigJsonStore::mutate() shape. The write sits inside an `if`
// condition, so the rule must find it by recursing, not only at statement level.
class GoodFileCacheWriter
{
    public function mutate(string $path): bool
    {
        if (file_put_contents($path, 'contents') === false) {
            return false;
        }

        $this->bump();

        return true;
    }

    private function bump(): void {}
}

// BAD: writes config.json but never invalidates the namespace. Every other
// FrankenPHP worker would keep serving boot-frozen config until restart.
class BadFileCacheWriter
{
    public function mutate(string $path): bool
    {
        return file_put_contents($path, 'contents') !== false;
    }
}
