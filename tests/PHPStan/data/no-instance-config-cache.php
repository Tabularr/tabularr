<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

// GOOD: no cache property.
class GoodService
{
    public function doWork(): void {}
}

// BAD: has a nullable cache property in a Service class.
class BadCachedService
{
    private ?array $cachedRules = null;

    public function getRules(): array
    {
        if ($this->cachedRules !== null) {
            return $this->cachedRules;
        }
        return [];
    }
}

// BAD: has a cache property named *Cache.
class BadNameMapRepository
{
    private ?array $nameMapCache = null;
}
