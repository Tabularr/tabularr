<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionHealthLedger;
use App\Connections\Registry\ConnectionMonitoringDuty;
use App\Connections\Registry\ConnectionOutage;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\DetailsKept;
use App\Connections\Registry\Detection\ConnectionDetection;
use App\Connections\Registry\Detection\DetectedService;
use App\Connections\Registry\Detection\DiscoveryHosts;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Services\LibrariesAndConnectionsSave;
use App\MetadataProvider\RequiredProviderChoices;
use App\MetadataProvider\RequiredProviders;
use App\Web\Presenters\NewPathNfoChoice;
use App\Web\Services\ConnectionFirstFill;
use App\Web\Services\ProviderDetailsChange;
use App\Web\ValueCatalogs\ProviderLocaleCatalog;

/**
 * What the Connections step shows and saves: the apps already connected, the apps that
 * answered on this computer, and the metadata providers with Provider Language.
 *
 * It stores nothing of its own. A connection the step adds goes through the same
 * {@see LibrariesAndConnectionsSave::saveConnections()} the Connections page saves through, and the
 * language is the setting Settings → Metadata shows.
 */
final readonly class SetupConnections
{
    /** The setting the providers answer in, which the first scan stores titles in. */
    public const string LANGUAGE = 'metadata.provider_language';

    /** Whether a library path added from now on reads its NFO files, which the step's Metadata section sets. */
    public const string READ_NFO = NewPathNfoChoice::KEY;

    /** The providers Metadata Matches asks about for a series and for a movie, as Settings → Metadata sets them. */
    public const array REQUIRED_PROVIDERS = [RequiredProviders::KEYS['series'], RequiredProviders::KEYS['movie']];

    /** The field each provider row posts its {@see DetailsKept::SETTING} in, as `details_kept[<type>]`. */
    public const string DETAILS = 'details_kept';

    /** The addresses that name this computer, each compared as the first. */
    private const array THIS_COMPUTER = ['127.0.0.1', 'localhost', '::1', '[::1]'];

    public function __construct(
        private ConnectionRegistry $connections,
        private ConnectionDetection $detection,
        private DiscoveryHosts $hosts,
        private ConnectionHealthLedger $healthLedger,
        private ConnectionMonitoringDuty $monitor,
        private LibrariesAndConnectionsSave $configSync,
        private ConnectionFirstFill $firstFill,
        private AppSettingsRepository $settings,
        private Config $config,
        private ProviderLocaleCatalog $locales,
        private RequiredProviderChoices $requiredChoices,
        private ResultHandler $resultHandler,
        private LoggerInterface $logger,
        private ProviderDetailsChange $detailsChange,
    ) {}

    /** @return list<Connection> every connection that is not a metadata provider, in the stored order */
    public function apps(): array
    {
        return array_values(array_filter(
            $this->connections->getConnections(),
            static fn(Connection $connection): bool => ConnectionRole::forType($connection->type) !== ConnectionRole::MetadataProvider,
        ));
    }

    /**
     * How each enabled app stands on the step: the outages the monitor holds, the apps that
     * answered it, and the apps that did not answer when the step asked. The step asks an app
     * the monitor has not asked yet, such as one just saved, so every row shows its state. A
     * failed read shows no state rather than failing the step.
     *
     * @return array{outages: array<string, ConnectionOutage>, answering: list<string>, silent: list<string>}
     */
    public function states(): array
    {
        $enabled = array_values(array_filter(
            $this->connections->getEnabledConnections(),
            static fn(Connection $connection): bool => ConnectionRole::forType($connection->type) !== ConnectionRole::MetadataProvider,
        ));
        $outagesRead = $this->healthLedger->outages($enabled)->log($this->resultHandler, __METHOD__);
        $answeringRead = $this->healthLedger->answering($enabled)->log($this->resultHandler, __METHOD__);
        if ($outagesRead->isFailure() || $answeringRead->isFailure()) {
            return ['outages' => [], 'answering' => [], 'silent' => []];
        }
        $outages = $outagesRead->getValue();
        $answering = $answeringRead->getValue();
        $silent = [];
        foreach ($enabled as $connection) {
            if (isset($outages[$connection->id]) || in_array($connection->id, $answering, true) || !$this->monitor->watches($connection)) {
                continue;
            }
            $checked = $this->monitor->check($connection)->log($this->resultHandler, __METHOD__);
            if ($checked->isSuccess() && $checked->getValue() === true) {
                $answering[] = $connection->id;
            } else {
                $silent[] = $connection->id;
            }
        }

        return ['outages' => $outages, 'answering' => $answering, 'silent' => $silent];
    }

    /**
     * The services that answered on this computer or on the container's host, without the
     * ones a connection already holds, which a Plex, Jellyfin, or Emby server's own id shows
     * when its address does not. A failed search finds nothing rather than failing. They come
     * by kind in the order of {@see ConnectionRole}'s cases, which Add Connection lists, and in
     * the order they answered within a kind.
     *
     * @return list<DetectedService>
     */
    public function found(): array
    {
        $result = $this->detection->detectOn($this->hosts->hosts(), $this->connections->getEnabledConnections())->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return [];
        }
        $found = array_values(array_filter($result->getValue(), fn(DetectedService $service): bool => !$this->isAdded($service)));
        $rank = array_flip(array_map(static fn(ConnectionRole $role): string => $role->name, ConnectionRole::cases()));
        $order = static fn(DetectedService $service): int => $rank[ConnectionRole::forType($service->type)->name ?? ''] ?? count($rank);
        usort($found, static fn(DetectedService $a, DetectedService $b): int => $order($a) <=> $order($b));

        return $found;
    }

    /**
     * Each metadata provider as the step's row shows it: whether a connection of it exists,
     * whether the row is on, whether it needs a key of the user's own because this build
     * carries none, and whether a connection holds one. On a first run a provider with no
     * connection starts on, so it is ready by default, and a setup opened again shows what is
     * stored.
     *
     * A provider that offers {@see DetailsKept::SETTING} also names its choice, read from its
     * connection added first, which is the one a title is read from, and the sentence the step
     * asks with before a save to Standard deletes the details its connections keep, or ''.
     *
     * @return list<array{type: string, label: string, exists: bool, on: bool, needsOwnKey: bool, holdsKey: bool, keepsDetails: bool, detailsKept: DetailsKept, detailsDrop: string}>
     */
    public function providers(bool $firstRun): array
    {
        $fixed = ConnectionTypeCatalog::fixedBaseUrlTypes();
        $rows = [];
        foreach (ConnectionRole::MetadataProvider->types() as $type) {
            $ofType = $this->ofType($type);
            $needsOwnKey = $fixed[$type]['needs_own_key'] ?? true;
            $enabled = array_filter($ofType, static fn(Connection $connection): bool => $connection->enabled);
            $rows[] = [
                'type'        => $type,
                'label'       => ConnectionTypeCatalog::label($type),
                'exists'      => $ofType !== [],
                'on'          => $ofType === [] ? $firstRun && !$needsOwnKey : $enabled !== [],
                'needsOwnKey' => $needsOwnKey,
                'holdsKey'    => array_any($ofType, static fn(Connection $connection): bool => $connection->hasUsableApiKey()),
                'keepsDetails' => ConnectionTypeCatalog::keepsDetails($type),
                'detailsKept' => isset($ofType[0]) ? $ofType[0]->detailsKept : DetailsKept::Standard,
                'detailsDrop' => ConnectionTypeCatalog::keepsDetails($type) ? $this->detailsDrop($ofType) : '',
            ];
        }

        return $rows;
    }

    /**
     * Series Matching and Movie Matching with their choices, and Read NFO Files, as the
     * settings hold them now.
     *
     * @return array{required: array<string, string>, options: array<string, string>, readNfo: bool}
     */
    public function metadataChoices(): array
    {
        $required = [];
        foreach (self::REQUIRED_PROVIDERS as $key) {
            $required[$key] = $this->config->settingString($key);
        }

        return ['required' => $required, 'options' => $this->requiredChoices->options(), 'readNfo' => $this->config->settingBool(self::READ_NFO)];
    }

    /** @return array{options: list<array{value: string, label: string, group: string}>, value: string} */
    public function languageChoice(): array
    {
        return $this->locales->languageChoice($this->config->settingString(self::LANGUAGE));
    }

    /**
     * Turns each metadata provider on or off, then stores Provider Language, so a refused
     * provider leaves the language as it was.
     *
     * A provider turned on with no connection gets one, which needs no key when this build
     * carries one. A provider turned off keeps its connection, disabled, so turning it on again
     * keeps its settings. The save bracket, {@see ConnectionFirstFill}, queues Get Latest from each
     * provider the save added or turned back on, and owes it every title it holds no answer for.
     *
     * Series Matching, Movie Matching, and Read NFO Files are stored with the language, and a
     * value off a list refuses the save before anything is written. The step posts each of them
     * only when the person changed it, so one that is not given, and a blank language, keep what
     * the settings hold now, which may be a change made on a settings page while the step was open.
     *
     * Details to Keep is stored on every connection of a provider that posts it, and on a
     * provider the save adds, and a change of it on a connection that existed fetches the
     * details over the spread or queues their deletion, as a save in the connection dialog does.
     * A value off its choices refuses the save before anything is written.
     *
     * @param string $language the chosen Provider Language, or blank to keep the stored one
     * @param array<string, bool> $providers on or off, keyed by type
     * @param array<string, string> $settings the posted {@see REQUIRED_PROVIDERS} and {@see READ_NFO}, by key
     * @param array<string, string> $details the posted Details to Keep, keyed by type
     * @return Result<array{added: list<string>, turnedOn: list<string>, queued: list<string>}> the labels of the added providers and of those turned back on, and the queued tasks' names
     */
    public function save(string $language, array $providers, array $settings = [], array $details = []): Result
    {
        if ($language === '') {
            $language = $this->languageChoice()['value'];
        }
        if (!in_array($language, array_column($this->languageChoice()['options'], 'value'), true)) {
            return Result::invalidArgumentFailure(NameMark::fromStars('Choose a *Provider Language* from the list.'), LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $options = $this->requiredChoices->options();
        foreach (self::REQUIRED_PROVIDERS as $key) {
            if (isset($settings[$key]) && !isset($options[$settings[$key]])) {
                return Result::invalidArgumentFailure(NameMark::fromStars('Choose *Series Matching* and *Movie Matching* from their choices.'), LogLevel::Notice)
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }
        $kept = [];
        foreach ($details as $type => $value) {
            $choice = DetailsKept::tryFrom($value);
            if ($choice === null || !ConnectionTypeCatalog::keepsDetails($type)) {
                return Result::invalidArgumentFailure('Choose ' . DetailsKept::SETTING . ' from its choices.', LogLevel::Notice)
                    ->withCategory(LogCategory::forClass(self::class));
            }
            $kept[$type] = $choice;
        }
        $arrays = array_map(static fn(Connection $connection): array => $connection->toArray(), $this->connections->getConnections());
        // Each connection whose Details to Keep the save changes, which is acted on once it is stored.
        $detailsChanges = [];
        foreach ($this->connections->getConnections() as $index => $connection) {
            $choice = $kept[$connection->type] ?? null;
            if ($choice !== null && $choice !== $connection->detailsKept) {
                $arrays[$index]['details_kept'] = $choice->value;
                $detailsChanges[] = [$connection->detailsKept, $choice, $connection->id, $connection->name];
            }
        }
        $added = [];
        $changed = [];
        foreach ($this->providers(false) as $row) {
            $type = $row['type'];
            if (!array_key_exists($type, $providers) || $providers[$type] === $row['on']) {
                continue;
            }
            if ($row['exists']) {
                foreach ($arrays as $index => $connection) {
                    if ($connection['type'] === $type) {
                        $arrays[$index]['enabled'] = $providers[$type];
                    }
                }
                $changed[$type] = $providers[$type];
                continue;
            }
            if ($row['needsOwnKey']) {
                continue;
            }
            $arrays[] = [...self::newProvider($type, $arrays), ...(isset($kept[$type]) ? [self::DETAILS => $kept[$type]->value] : [])];
            $added[] = $type;
            $changed[$type] = true;
        }

        $servingBefore = $changed === [] ? null : $this->firstFill->beforeSave();
        if ($changed !== [] || $detailsChanges !== []) {
            $saved = $this->configSync->saveConnections($arrays)->asAnswer()->log($this->resultHandler, __METHOD__);
            if ($saved->isFailure()) {
                return $saved;
            }
        }
        foreach ($detailsChanges as [$before, $after, $id, $name]) {
            foreach ($this->detailsChange->afterSave($before, $after, $id, $name) as $said) {
                $this->logger->info($said, LogCategory::forClass(self::class));
            }
        }

        $queued = [];
        // The first fetches below answer in this language, so it is stored before they are queued.
        $stored = $this->settings->upsertRaw(self::LANGUAGE, $language)->log($this->resultHandler, __METHOD__);
        foreach ([...self::REQUIRED_PROVIDERS, self::READ_NFO] as $key) {
            if ($stored->isSuccess() && isset($settings[$key])) {
                $stored = $this->settings->upsertRaw($key, $key === self::READ_NFO ? ($settings[$key] === '1' ? '1' : '0') : $settings[$key])->log($this->resultHandler, __METHOD__);
            }
        }
        if ($changed !== []) {
            // The bracket queues Get Latest from each provider the save added or turned back on.
            $queued = $this->firstFill->afterSave($servingBefore);
            $this->logger->info('Setup turned the metadata providers ' . self::summary($changed) . '.', LogCategory::forClass(self::class));
        }
        if ($stored->isFailure()) {
            return $stored;
        }

        $turnedOn = array_keys(array_filter($changed, static fn(bool $on, string $type): bool => $on && !in_array($type, $added, true), ARRAY_FILTER_USE_BOTH));

        return Result::successWithArray([
            'added'    => array_map(ConnectionTypeCatalog::label(...), $added),
            'turnedOn' => array_map(ConnectionTypeCatalog::label(...), $turnedOn),
            'queued'   => $queued,
        ], '', LogLevel::Debug);
    }

    /**
     * The sentence the step asks with before a save to Standard deletes the details that the
     * connections of one provider keep, or '' when none keeps any.
     *
     * @param list<Connection> $ofType
     */
    private function detailsDrop(array $ofType): string
    {
        $rows = 0;
        $first = null;
        foreach ($ofType as $connection) {
            if (!$connection->detailsKept->keepsDetails()) {
                continue;
            }
            $kept = $this->detailsChange->keptRows($connection->id)->log($this->resultHandler, __METHOD__);
            $rows += $kept->isSuccess() ? $kept->getValue() : 0;
            $first ??= $connection;
        }

        return $first === null || $rows === 0 ? '' : ProviderDetailsChange::deletionSentence($first, $rows);
    }

    /** @return list<Connection> */
    private function ofType(string $type): array
    {
        return array_values(array_filter($this->connections->getConnections(), static fn(Connection $connection): bool => $connection->type === $type));
    }

    /** Whether a connection already holds the service, at an address that names the same host. */
    private function isAdded(DetectedService $service): bool
    {
        $host = self::host($service->address);
        foreach ($this->connections->getConnections() as $connection) {
            if ($connection->type === $service->type && $connection->port === $service->port && self::host($connection->address) === $host) {
                return true;
            }
        }

        return false;
    }

    private static function host(string $address): string
    {
        $address = strtolower(trim($address));

        return in_array($address, self::THIS_COMPUTER, true) ? self::THIS_COMPUTER[0] : $address;
    }

    /**
     * The name a new connection of `$type` takes: the product's name, or with a number after
     * it when another connection already holds that name or its id.
     */
    public function nameFor(string $type): string
    {
        return self::freeName(ConnectionTypeCatalog::label($type), array_map(static fn(Connection $connection): array => $connection->toArray(), $this->connections->getConnections()));
    }

    /**
     * A new keyless connection of a metadata provider, named after the provider.
     *
     * @param list<array<string, mixed>> $existing
     * @return array<string, mixed>
     */
    private static function newProvider(string $type, array $existing): array
    {
        $name = self::freeName(ConnectionTypeCatalog::label($type), $existing);

        return [
            'id'       => self::fold($name),
            'name'     => $name,
            'type'     => $type,
            'enabled'  => true,
            'address'  => '',
            'port'     => ConnectionTypeCatalog::defaultPort($type) ?? 443,
            'ssl'      => false,
            'base_url' => '',
            'web_url'  => '',
            'api_key'  => '',
        ];
    }

    /**
     * `$label`, or `$label 2`, `$label 3` and on, whichever no connection's name or id folds to.
     *
     * @param list<array<string, mixed>> $existing
     */
    private static function freeName(string $label, array $existing): string
    {
        $taken = [];
        foreach ($existing as $connection) {
            $taken[self::fold(Cast::toString($connection['id'] ?? ''))] = true;
            $taken[self::fold(Cast::toString($connection['name'] ?? ''))] = true;
        }
        $name = $label;
        for ($n = 2; isset($taken[self::fold($name)]); $n++) {
            $name = $label . ' ' . $n;
        }

        return $name;
    }

    /** The id a name folds to, as the Connections page folds a new connection's name. */
    private static function fold(string $name): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', '_', strtolower(trim($name))) ?? '', '_');
    }

    /** @param array<string, bool> $providers */
    private static function summary(array $providers): string
    {
        $parts = [];
        foreach ($providers as $type => $on) {
            $parts[] = ConnectionTypeCatalog::label($type) . ($on ? ' on' : ' off');
        }

        return implode(', ', $parts);
    }
}
