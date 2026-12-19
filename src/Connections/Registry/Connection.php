<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Config\Loading\ConfigNormalizer;
use App\Config\Model\MediaKind;
use App\Core\Utils\Cast;

/**
 * A resolved Servarr or Tdarr connection's settings.
 *
 * {@see \App\Config\Loading\ConfigNormalizer::normalizeConnections()} builds it from the
 * stored connections, validating the type, defaulting the port per service and coercing the flags,
 * and {@see \App\Connections\Registry\ConnectionRegistry} hands it out, so a consumer reads
 * typed properties rather than re-casting loose array data at every call site.
 *
 * {@see toArray()} produces the snake_case shape the store, the settings view partials
 * and the JSON API expect. That is the one boundary where the flat array form is still
 * required.
 */
final readonly class Connection
{
    /**
     * The api_key older `.config.json.template` revisions shipped on their prefilled
     * placeholder connections. A fresh install carries none, because the template's
     * `connections` map is empty and the user adds their own, and a config seeded from
     * those revisions, or an imported settings bundle, still does. It is a prompt rather
     * than a credential, so anything deciding whether a connection has a key has to answer
     * no to it, or the connection comes up enabled and authenticates against nothing.
     */
    public const string PLACEHOLDER_API_KEY = 'replace-me';

    /**
     * What the connection dialog posts for a kind a subtitle manager follows no connection of,
     * which {@see $follows} stores as a blank. A blank post means the service's own settings
     * decide, so the two need different values, and no connection key is a lone hyphen.
     */
    public const string FOLLOWS_NONE = '-';

    /**
     * @param list<array{remote: string, local: string}> $pathMappings the prefix rules
     *        translating a path as this service reports it into the path this machine
     *        opens. See {@see \App\Config\Model\PathMapper}, which consumes this
     *        shape unchanged.
     * @param list<ConnectionChange> $allowedChanges what the app may change in the service
     * @param string $signedInKeySha256 the SHA-256 of the key a sign-in created on the service
     *        when a save stored it, or '' for a key that was pasted or saved before Tabularr
     *        kept this record. It names the key it was taken from, so a key changed in any other
     *        way no longer matches it, and only a key that matches is ever deleted on the service.
     * @param string $signedInDevice the client identifier of the device a sign-in on an account
     *        site created when a save stored its key, which is how plex.tv names the device
     *        Tabularr appears as under Authorized Devices, or '' when no such sign-in made the key.
     *        It holds only while {@see $signedInKeySha256} matches the key, because a key changed
     *        in any other way no longer belongs to that device.
     * @param DetailsKept $detailsKept how much of a metadata provider's answer the connection
     *        keeps, which only a type whose descriptor says {@see ConnectionTypeDescriptor::$keepsDetails}
     *        offers, so every other connection holds the default.
     * @param array<string, string> $follows the media manager connection a subtitle manager
     *        follows for each library kind its type declares in
     *        {@see ConnectionTypeDescriptor::$followsKinds}, keyed by the kind's value, such as
     *        `series` for the Sonarr connection Bazarr follows. A blank key follows no connection
     *        Tabularr holds, and a kind the map leaves out follows whichever connection the
     *        service's own settings name, which the subtitle manager's adapter reads. Every other
     *        role holds none.
     * @param bool $folderTimes whether Tabularr sets the modified time of a title folder it moved or
     *        renamed, or asked a media manager to rename, which only a type whose descriptor says
     *        {@see ConnectionTypeDescriptor::$setsFolderTimes} offers. It is on unless a person
     *        turns it off, see {@see ConnectionFolderTimes}.
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $type,
        public bool   $enabled,
        public string $address,
        public int    $port,
        public bool   $ssl,
        public string $baseUrl,
        #[\SensitiveParameter]
        public string $apiKey,
        public string $webUrl,
        public array  $pathMappings = [],
        public ScanRequests $scanRequests = ScanRequests::Off,
        public array $allowedChanges = [],
        public string $signedInKeySha256 = '',
        public string $signedInDevice = '',
        public DetailsKept $detailsKept = DetailsKept::Standard,
        public array $follows = [],
        public bool $folderTimes = true,
    ) {}

    /** The URL the connection's API answers at: its type's fixed base URL, else its own address. */
    public function apiUrl(): string
    {
        $fixedBaseUrl = ConnectionTypes::find(strtolower($this->type))?->fixedBaseUrl;
        if ($fixedBaseUrl !== null) {
            return $fixedBaseUrl;
        }

        $address = trim(Cast::toString(preg_replace('#^https?://#i', '', trim($this->address))), '/');
        if ($address === '') {
            return '';
        }

        // Normalized again, because config connections carry a normalized base_url but a
        // connection made from a database row may not.
        return ($this->ssl ? 'https' : 'http') . '://' . $address . ($this->port > 0 ? ':' . $this->port : '')
            . ConfigNormalizer::normalizeBaseUrlPath($this->baseUrl);
    }

    /**
     * The address a browser opens the service at, which the links to a title on it start with:
     * its Web URL, or its own address when the Web URL is blank, as the Web URL field in the
     * connection's settings says.
     */
    public function browserUrl(): string
    {
        $webUrl = trim($this->webUrl);

        return $webUrl !== '' ? rtrim($webUrl, '/') : $this->apiUrl();
    }

    /** Whether this connection keeps the rows of its provider's Details group. */
    public function keepsDetails(): bool
    {
        return ConnectionTypeCatalog::keepsDetails($this->type) && $this->detailsKept->keepsDetails();
    }

    /** Whether Tabularr created the stored key by a sign-in, as the record the save kept says. */
    public function keyIsFromSignIn(): bool
    {
        return self::isSignedInKey($this->apiKey, $this->signedInKeySha256);
    }

    /**
     * The ID a connection's name folds to, as `connectionIdFromName()` in app/settings-connections
     * folds it, so two names that fold to one ID clash on the Connections page.
     */
    public static function foldName(string $name): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', '_', strtolower(trim($name))) ?? '', '_');
    }

    /** Whether `$sha256` is the record of `$key`, which a sign-in created. */
    public static function isSignedInKey(#[\SensitiveParameter] string $key, string $sha256): bool
    {
        return $key !== '' && $sha256 !== '' && hash_equals($sha256, self::signedInKeyRecord($key));
    }

    /** The record a save keeps of a key a sign-in created. */
    public static function signedInKeyRecord(#[\SensitiveParameter] string $key): string
    {
        return hash('sha256', $key);
    }

    /** Whether Tabularr sets the modified time of a title folder it moved or renamed, for this server. */
    public function setsFolderTimes(): bool
    {
        return $this->folderTimes && ConnectionTypeCatalog::setsFolderTimes($this->type);
    }

    /** Whether the app may make this change in the service. A task asks before its first write. */
    public function allows(ConnectionChange $change): bool
    {
        return in_array($change, $this->allowedChanges, true);
    }

    /** Whether this connection carries a real credential rather than the template prompt. */
    public function hasUsableApiKey(): bool
    {
        return !in_array(trim($this->apiKey), ['', self::PLACEHOLDER_API_KEY], true);
    }

    /**
     * Whether reaching this connection's service needs an API key at all, as its descriptor
     * declares. An unknown type requires one.
     *
     * Three questions read this one answer: whether the connection is worth warning about,
     * through {@see \App\Connections\Registry\ConnectionKeyHealthCheck}, whether it is worth
     * offering in a menu, and whether it is worth planning a scan phase for, through
     * {@see \App\Config\Registry\ProviderAvailability}. They have to agree, or a keyless
     * connection is both healthy and missing at once.
     */
    public function requiresApiKey(): bool
    {
        return self::typeRequiresApiKey($this->type);
    }

    /** {@see requiresApiKey()} for a stored row whose connection is not built yet. */
    public static function typeRequiresApiKey(string $type): bool
    {
        return (ConnectionTypes::find(strtolower(trim($type)))->apiKeyUse ?? ApiKeyUse::Required) === ApiKeyUse::Required;
    }

    /** Whether this connection is enabled and needs an API key it does not hold. */
    public function lacksApiKey(): bool
    {
        return $this->enabled && $this->requiresApiKey() && !$this->hasUsableApiKey();
    }

    /** Whether the type reaches a fixed internet API, so the connection holds no address. */
    public function hasFixedBaseUrl(): bool
    {
        return ConnectionTypes::find(strtolower($this->type))?->fixedBaseUrl !== null;
    }

    /**
     * Whether this connection can be reached, meaning it is enabled, addressed or reaching a
     * fixed API, and holding whatever credential its service needs.
     *
     * It is the single definition of this install having a given service. Four competing
     * definitions disagree in both directions: menus asking `enabled` alone, the scan
     * planner asking `enabled && address && api_key !== ''`, the health check asking
     * {@see hasUsableApiKey()}, and two settings dropdowns asking nothing. A keyless but
     * enabled Plex then appears in every menu while the scan checklist drops its phase
     * without a word, and a `replace-me` placeholder does the reverse, so the app offers
     * actions it will not perform and performs work it did not offer.
     *
     * The address test is not redundant with the key test. A connection can be saved with a
     * credential and no host, and importing a settings bundle produces the opposite pair,
     * which is why both are checked.
     * {@see \App\Connections\Registry\ConnectionRegistry::buildConnectionBaseUrl()} answers an
     * empty string for such a connection, because there is no URL to call.
     */
    public function isUsable(): bool
    {
        return $this->enabled
            && ($this->hasFixedBaseUrl() || trim($this->address) !== '')
            && (!$this->requiresApiKey() || $this->hasUsableApiKey());
    }

    /**
     * The flat snake_case representation for persistence, the HTML partials and the JSON
     * responses. The key order and the names match the `connections` shape of the copy of
     * the libraries and the connections.
     *
     * @return array{
     *     id: string, name: string, type: string, enabled: bool,
     *     address: string, port: int, ssl: bool,
     *     base_url: string, api_key: string, web_url: string,
     *     path_mappings: list<array{remote: string, local: string}>, scan_requests?: string, allowed_changes?: list<string>,
     *     signed_in_key_sha256?: string, signed_in_device?: string, details_kept?: string, follows?: array<string, string>,
     *     folder_times?: bool
     * }
     */
    public function toArray(): array
    {
        $connection = [
            'id'            => $this->id,
            'name'          => $this->name,
            'type'          => $this->type,
            'enabled'       => $this->enabled,
            'address'       => $this->address,
            'port'          => $this->port,
            'ssl'           => $this->ssl,
            'base_url'      => $this->baseUrl,
            'api_key'       => $this->apiKey,
            'web_url'       => $this->webUrl,
            'path_mappings' => $this->pathMappings,
        ];
        if (ConnectionTypeCatalog::supportsScanRequests($this->type)) {
            $connection['scan_requests'] = $this->scanRequests->value;
        }
        if (ConnectionTypeCatalog::changesOf($this->type) !== []) {
            $connection['allowed_changes'] = $this->allowedChangeValues();
        }
        if (ConnectionTypeCatalog::keepsDetails($this->type)) {
            $connection['details_kept'] = $this->detailsKept->value;
        }
        if (ConnectionTypeCatalog::followsKinds($this->type) !== []) {
            $connection['follows'] = $this->follows;
        }
        if (ConnectionTypeCatalog::setsFolderTimes($this->type)) {
            $connection[ConnectionFolderTimes::FIELD] = $this->folderTimes;
        }
        if ($this->signedInKeySha256 !== '') {
            $connection['signed_in_key_sha256'] = $this->signedInKeySha256;
        }
        if ($this->signedInDevice !== '') {
            $connection['signed_in_device'] = $this->signedInDevice;
        }

        return $connection;
    }

    /**
     * The array a browser receives: {@see toArray()} with the key replaced by `has_api_key`.
     *
     * A page, a partial and a JSON answer all carry this shape. The reveal route is the only
     * answer that sends a stored key, and it sends one key a user asked for.
     *
     * @return array<string, mixed>
     */
    public function toBrowserArray(): array
    {
        return self::browserArrayOf($this->toArray());
    }

    /**
     * A stored connection array with its key replaced by `has_api_key`, for a list the
     * controllers hold in the stored shape and then render. `key_from_sign_in` says whether
     * a sign-in created the stored key, so the sign-in dialog can say before a new sign-in that
     * the new one deletes that key, and neither the key nor its record reaches the browser.
     *
     * @param array<string, mixed> $connection
     * @return array<string, mixed>
     */
    public static function browserArrayOf(array $connection): array
    {
        $connection['has_api_key'] = is_string($connection['api_key'] ?? null) && $connection['api_key'] !== '';
        $connection['key_from_sign_in'] = self::isSignedInKey(
            is_string($connection['api_key'] ?? null) ? $connection['api_key'] : '',
            is_string($connection['signed_in_key_sha256'] ?? null) ? $connection['signed_in_key_sha256'] : '',
        );
        unset($connection['api_key'], $connection['signed_in_key_sha256'], $connection['signed_in_device']);

        return $connection;
    }

    /**
     * Like {@see toArray()} but without the `id`. It is the shape used as the value in the
     * `connections` object of the copy of the libraries and the connections, which is keyed by
     * id, and the settings a connection's row keeps beside its columns are taken from it. The key
     * order matches the copy's, so a write produces a clean diff.
     *
     * `path_mappings` is written only when the connection has some. The common case is a
     * machine that sees the same paths the service does, and an empty array on every
     * connection is noise in a file people read and hand-edit.
     *
     * @return array{
     *     name: string, type: string, enabled: bool, address: string, port: int,
     *     ssl: bool, base_url: string, api_key: string, web_url: string,
     *     path_mappings?: list<array{remote: string, local: string}>, scan_requests?: string, allowed_changes?: list<string>, details_kept?: string,
     *     follows?: array<string, string>, folder_times?: false, signed_in_key_sha256?: string, signed_in_device?: string
     * }
     */
    public function toConfigArray(): array
    {
        $config = [
            'name'     => $this->name,
            'type'     => $this->type,
            'enabled'  => $this->enabled,
            'address'  => $this->address,
            'port'     => $this->port,
            'ssl'      => $this->ssl,
            'base_url' => $this->baseUrl,
            'api_key'  => $this->apiKey,
            'web_url'  => $this->webUrl,
        ];
        if ($this->pathMappings !== []) {
            $config['path_mappings'] = $this->pathMappings;
        }
        if (ConnectionTypeCatalog::supportsScanRequests($this->type) && $this->scanRequests !== ConnectionTypeCatalog::scanRequestsDefault($this->type)) {
            $config['scan_requests'] = $this->scanRequests->value;
        }
        if ($this->allowedChanges !== []) {
            $config['allowed_changes'] = $this->allowedChangeValues();
        }
        // Standard is what a connection holds when its settings name nothing, so only Detailed is written.
        if ($this->keepsDetails()) {
            $config['details_kept'] = $this->detailsKept->value;
        }
        // A kind that follows what the service's own settings name is written as nothing.
        if ($this->follows !== []) {
            $config['follows'] = $this->follows;
        }
        // On is what a connection holds when its settings name nothing, so only off is written.
        if (!$this->folderTimes && ConnectionTypeCatalog::setsFolderTimes($this->type)) {
            $config[ConnectionFolderTimes::FIELD] = false;
        }
        if ($this->signedInKeySha256 !== '') {
            $config['signed_in_key_sha256'] = $this->signedInKeySha256;
        }
        if ($this->signedInDevice !== '') {
            $config['signed_in_device'] = $this->signedInDevice;
        }

        return $config;
    }

    /**
     * The media manager connection this subtitle manager follows for a library kind, or '' when
     * it follows whichever one the service's own settings name.
     */
    public function followedKey(MediaKind $kind): string
    {
        return $this->follows[$kind->value] ?? '';
    }

    /**
     * The follows a connection of this type keeps from a stored map: a connection key, or a blank
     * for none, for each kind the type follows that the map names, and nothing for a kind it does
     * not follow.
     *
     * @return array<string, string>
     */
    public static function followsFrom(mixed $stored, string $type): array
    {
        $follows = [];
        $stored = is_array($stored) ? $stored : [];
        foreach (ConnectionTypeCatalog::followsKinds($type) as $kind) {
            $key = $stored[$kind->value] ?? null;
            if (is_string($key)) {
                $follows[$kind->value] = trim($key);
            }
        }

        return $follows;
    }

    /** @return list<string> */
    private function allowedChangeValues(): array
    {
        return array_map(static fn(ConnectionChange $change): string => $change->value, $this->allowedChanges);
    }
}
