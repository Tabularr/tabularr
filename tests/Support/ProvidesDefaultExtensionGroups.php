<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Config\AppSettingsRepository;
use App\Core\Cache\VersionedCache;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Extensions\ExtensionGroupService;

/**
 * A real {@see ExtensionGroupService} over stubbed collaborators, answering from the built-in
 * defaults because the settings row it would read holds no overrides.
 *
 * Building the service for real removes a double altogether. `getMergedGroups()` and
 * `panelCategoryOf()` both run their own code over the same map a mock would return. A partial
 * mock of the service made thirteen test classes each carry "no expectations were configured for
 * the mock object", and a partial mock cannot be restated as a stub, because a stub has no way
 * to leave the other methods real.
 */
trait ProvidesDefaultExtensionGroups
{
    private function extensionGroups(): ExtensionGroupService
    {
        $repository = self::createStub(AppSettingsRepository::class);
        $repository->method('getByKey')->willReturn(Result::successWithArray(['value' => []]));

        // The service reads its overrides through the cache, so the double has to run the
        // loader rather than answer for it.
        $cache = self::createStub(VersionedCache::class);
        $cache->method('get')->willReturnCallback(
            static fn(string $namespace, string $key, callable $loader): mixed => $loader(),
        );

        return new ExtensionGroupService($repository, $cache, self::createStub(ResultHandler::class));
    }
}
