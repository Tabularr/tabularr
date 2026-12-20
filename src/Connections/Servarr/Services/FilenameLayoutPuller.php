<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Services;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Config\Model\NamingFormat;
use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Servarr\Clients\ServarrNamingConfigClient;
use App\Connections\Servarr\Models\ServarrNamingConfig;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaManager\MediaManagerFilenameLayoutSource;

/**
 * Pulls the naming formats of the first usable Sonarr or Radarr connection into the Naming
 * Formats settings, one {@see NamingFormat} each: the episode or movie formats and the folder
 * formats.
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
     * Read every naming format of the first usable connection, with its Standard format as the
     * layout. Does not persist.
     *
     * @return Result<array{layout: string, connectionName: string, formats: array<string, string>}>
     */
    public function fetch(string $type): Result
    {
        $type = strtolower($type);
        if ($type !== 'sonarr' && $type !== 'radarr') {
            return Result::invalidArgumentFailure('Type must be sonarr or radarr.')->withCategory(LogCategory::forClass(self::class));
        }

        $connections = $this->providerAvailability->usableConnections($type);
        if ($connections === []) {
            return Result::commandFailure('No usable ' . ucfirst($type) . ' connection.');
        }

        $connection = $connections[0];
        $context = $this->contextFactory->fromConnection($connection);
        if ($context === null) {
            return Result::commandFailure(LogText::name($connection->name) . ' has no address to read its naming from.');
        }

        $fetched = $this->namingConfigClient->fetch($context);
        if ($fetched->isFailure()) {
            return self::unreadFormats($connection, $fetched);
        }

        /** @var ServarrNamingConfig $naming */
        $naming = $fetched->getValue();

        return Result::successWithArray(
            [
                'layout'         => $naming->standardLayout(),
                'connectionName' => $naming->connectionName,
                'formats'        => $naming->formats(),
            ],
            'Fetched ' . $type . ' layout from ' . LogText::name($naming->connectionName) . '.',
            LogLevel::Verbose,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The failed read in the words the Test button uses, because the File Naming page shows them:
     * the connection, its address, and why. The client logged the request already, so this is a
     * debug line, and the read is its cause, which keeps the kind of the failure.
     *
     * @param Result<ServarrNamingConfig> $fetched
     * @return Result<never>
     */
    private static function unreadFormats(Connection $connection, Result $fetched): Result
    {
        $sentence = (ConnectionFailure::of($fetched) ?? ConnectionFailure::NoAnswer)->sentence(
            LogText::name($connection->name),
            ConnectionFailure::addressOf($connection),
            ConnectionFailure::credentialOf($connection->type),
        );

        return Result::dependencyFailure($sentence, LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class))
            ->withCause($fetched);
    }

    public function automaticConnection(string $type): ?Connection
    {
        $type = strtolower($type);
        if (!in_array($type, $this->types(), true) || self::automaticFormats($type, $this->config) === []) {
            return null;
        }

        return $this->providerAvailability->usableConnections($type)[0] ?? null;
    }

    /**
     * Maintenance and connection save. Overwrites each format of the type whose source is still
     * Automatic, and leaves a format a person typed alone.
     *
     * @return Result<array{layout: string, connectionName: string, formats: array<string, string>}|null>
     */
    public function pullIfAutomatic(string $type): Result
    {
        $type = strtolower($type);
        $automatic = self::automaticFormats($type, $this->config);
        if ($automatic === []) {
            return Result::noOp('Every ' . $type . ' naming format is Manual; skipped.')->withCategory(LogCategory::forClass(self::class));
        }

        if (!$this->providerAvailability->hasConnectionType($type)) {
            return Result::noOp('No usable ' . $type . ' connection; skipped.')->withCategory(LogCategory::forClass(self::class));
        }

        $fetched = $this->fetch($type);
        if ($fetched->isFailure()) {
            return $fetched;
        }

        /** @var array{layout: string, connectionName: string, formats: array<string, string>} $payload */
        $payload = $fetched->getValue();
        foreach ($automatic as $format) {
            $saved = $this->appSettingsRepository->upsertRaw($format->key(), $payload['formats'][$format->apiField()] ?? '')
                ->log($this->resultHandler, __METHOD__);
            if ($saved->isFailure()) {
                return $saved;
            }
        }

        return $fetched;
    }

    /**
     * The formats of the type whose source setting says they follow the media manager.
     *
     * @return list<NamingFormat>
     */
    private static function automaticFormats(string $type, Config $config): array
    {
        return array_values(array_filter(
            NamingFormat::ofKind($type === 'radarr' ? MediaKind::Movie : MediaKind::Series),
            static fn(NamingFormat $format): bool => $config->settingString($format->sourceKey()) === 'automatic',
        ));
    }
}
