<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Services;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\Connection;
use App\Connections\Servarr\Clients\ServarrNamingConfigClient;
use App\Connections\Servarr\Models\ServarrNamingConfig;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaManager\MediaManagerFilenameLayoutSource;

/**
 * Pulls Standard episode and movie naming formats from the first usable Sonarr/Radarr
 * connection into the layout settings.
 *
 * Usable, not merely enabled. Asking
 * {@see \App\Connections\Registry\ConnectionRegistry::getEnabledConnections()} and taking entry
 * zero fails every pull on an install whose first Sonarr is enabled but half-configured,
 * with no address, no key, or the `replace-me` placeholder, while a working Sonarr sits
 * second in the list. {@see ProviderAvailability} applies
 * {@see \App\Connections\Registry\Connection::isUsable()}, the same rule the File Naming settings
 * page uses to decide whether to offer the Pull button at all, so the button's state and
 * the connection behind it cannot disagree.
 */
class FilenameLayoutPuller implements MediaManagerFilenameLayoutSource
{
    public function __construct(
        private readonly ProviderAvailability             $providerAvailability,
        private readonly ServarrConnectionContextFactory  $contextFactory,
        private readonly ServarrNamingConfigClient        $namingConfigClient,
        private readonly AppSettingsRepository            $appSettingsRepository,
        private readonly Config                           $config,
        private readonly ResultHandler                    $resultHandler,
    ) {}

    /** Sonarr first, then Radarr, the order maintenance refreshes them in. */
    public function types(): array
    {
        return ['sonarr', 'radarr'];
    }

    /**
     * Read the Standard format from the first usable connection. Does not persist.
     *
     * @return Result<array{layout: string, connectionName: string, warning: string}>
     */
    public function fetch(string $type): Result
    {
        $type = strtolower($type);
        if ($type !== 'sonarr' && $type !== 'radarr') {
            return Result::invalidArgumentFailure('Type must be sonarr or radarr.')->withCategory(LogCategory::forClass(self::class));
        }

        $connections = $this->providerAvailability->usableConnections($type);
        if ($connections === []) {
            return Result::commandFailure('No usable ' . $type . ' connection.');
        }

        $connection = $connections[0];
        $context = $this->contextFactory->fromConnection($connection);
        if ($context === null) {
            return Result::commandFailure(LogText::name($connection->name) . ' has no address to read its naming from.');
        }

        $fetched = $this->namingConfigClient->fetch($context);
        if ($fetched->isFailure()) {
            return $fetched;
        }

        /** @var ServarrNamingConfig $naming */
        $naming = $fetched->getValue();

        return Result::successWithArray(
            [
                'layout'         => $naming->standardLayout(),
                'connectionName' => $naming->connectionName,
                'warning'        => $naming->episodeFormatDisagreement() ?? '',
            ],
            'Fetched ' . $type . ' layout from ' . LogText::name($naming->connectionName) . '.',
            LogLevel::Verbose,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Fetch and persist the Standard format. Used by Automatic maintenance, not by the
     * Libraries Pull button, which fills the form and waits for Save.
     *
     * @return Result<array{layout: string, connectionName: string, warning: string}>
     */
    public function pull(string $type): Result
    {
        $fetched = $this->fetch($type);
        if ($fetched->isFailure()) {
            return $fetched;
        }

        /** @var array{layout: string, connectionName: string, warning: string} $payload */
        $payload = $fetched->getValue();
        $layoutKey = strtolower($type) === 'radarr'
            ? 'library.radarr_movie_filename_layout'
            : 'library.sonarr_episode_filename_layout';

        $saved = $this->appSettingsRepository->upsertRaw($layoutKey, $payload['layout'])
            ->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            return $saved;
        }

        return $fetched;
    }

    public function automaticConnection(string $type): ?Connection
    {
        $type = strtolower($type);
        if (!in_array($type, $this->types(), true) || $this->config->settingString(self::sourceKey($type)) !== 'automatic') {
            return null;
        }

        return $this->providerAvailability->usableConnections($type)[0] ?? null;
    }

    /**
     * Maintenance and connection save. Overwrites only when that layout's source is still
     * Automatic.
     *
     * @return Result<array{layout: string, connectionName: string, warning: string}|null>
     */
    public function pullIfAutomatic(string $type): Result
    {
        $type = strtolower($type);
        if ($this->config->settingString(self::sourceKey($type)) !== 'automatic') {
            return Result::noOp($type . ' layout source is Manual; skipped.')->withCategory(LogCategory::forClass(self::class));
        }

        if (!$this->providerAvailability->hasConnectionType($type)) {
            return Result::noOp('No usable ' . $type . ' connection; skipped.')->withCategory(LogCategory::forClass(self::class));
        }

        return $this->pull($type);
    }

    /** The setting that says whether the type's layout follows the connection or a person. */
    private static function sourceKey(string $type): string
    {
        return $type === 'radarr' ? 'library.radarr_layout_source' : 'library.sonarr_layout_source';
    }
}
