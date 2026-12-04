<?php

declare(strict_types=1);

namespace App\Kernel\Definitions;

use App\Updates\UpdateAvailableHealthCheck;
use App\Updates\UpdateFeed;
use App\Updates\UpdateFeedHealthCheck;
use App\Updates\UpdateFeedVerifier;
use App\Updates\UpdateInstaller;
use App\Updates\UpdateManifestParser;
use App\Updates\UpdateService;
use App\Updates\UpdateSettings;
use App\Updates\UpdateSigningKeys;
use App\Updates\UpdateStateRepository;

use function DI\autowire;
use function DI\factory;

/**
 * The DI definitions for the {@see \App\Updates} domain, which checks the release feed and,
 * on Windows, applies what it finds.
 *
 * It is composition-root data, and only {@see \App\Kernel\Bootstrap} references it. Entries
 * are grouped by the defined class's namespace, like every other provider. See
 * docs/CODING_STANDARDS.md "Dependency Injection".
 *
 * Every entry but the signing keys is a plain `autowire()`, because each collaborator takes only
 * container-resolved dependencies: {@see \App\Config\Config},
 * {@see \App\Core\Http\HttpClient} and
 * {@see \App\Config\AppSettingsRepository}. Nothing is a singleton, because
 * none of these hold state between calls, and under FrankenPHP worker mode a memoized answer
 * that an update is available would outlive the update.
 */
final class UpdatesDefinitions
{
    /** @return array<string, mixed> */
    public static function definitions(): array
    {
        return [
            UpdateManifestParser::class  => autowire(),
            UpdateSettings::class        => autowire(),
            UpdateStateRepository::class => autowire(),
            UpdateSigningKeys::class     => factory(static fn(): UpdateSigningKeys => UpdateSigningKeys::fromFile()),
            UpdateFeedVerifier::class    => autowire(),
            UpdateFeed::class            => autowire(),
            UpdateFeedHealthCheck::class => autowire(),
            UpdateInstaller::class       => autowire(),
            UpdateService::class         => autowire(),
            UpdateAvailableHealthCheck::class => autowire(),
        ];
    }
}
