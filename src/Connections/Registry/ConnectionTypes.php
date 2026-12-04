<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Core\Database\Migration\OwedRefresh;
use App\Core\Http\TlsVerificationPolicy;

/**
 * The connection types this install speaks, installed once per process from the modules.
 *
 * `Bootstrap` and the PHPUnit bootstrap call {@see install()} with
 * `ConnectionsDefinitions::MODULES` before anything reads a type. The descriptors come from
 * code and are identical on every boot, so the static state carries nothing between worker
 * requests. A read before the install throws, because an empty catalog would refuse every
 * connection in config.json as unknown.
 *
 * The catalog also keeps the installed module names, which the DI providers read to collect
 * each port's services. It holds names and never a service, so the container still builds
 * every service.
 */
final class ConnectionTypes
{
    /**
     * Lowercase ASCII, because {@see ConnectionRole::sqlLiteral()} inlines a type into SQL and
     * the media table builds its aliases from a media server's table alias.
     */
    private const string TYPE_PATTERN = '/^[a-z][a-z0-9]*$/';

    /** An https URL with a host and an optional path, without a query or a trailing slash. */
    private const string FIXED_BASE_URL_PATTERN = '#^https://[a-z0-9.-]+(?:/[A-Za-z0-9._~-]+)*$#';

    /**
     * Names a type may not take, because each already names something beside the connection
     * types in the same vocabulary. `reconcile`, `companions`, `nfo`, `mediainfo`, `unlisted` and
     * `merge` are the scan's fixed phases, whose values share the phase registry with the
     * connection phases. `servarr` and
     * `mediainfo` are the metadata sources that are no connection type. `all` is the word of the
     * `force-populate-all` preset, which a media server's `force-populate-<type>` would share.
     */
    public const array RESERVED_TYPES = ['reconcile', 'mediainfo', 'companions', 'nfo', 'unlisted', 'merge', 'servarr', 'all'];

    /** @var array<string, ConnectionTypeDescriptor>|null type => descriptor, in dialog order */
    private static ?array $byType = null;

    /** @var array<string, list<string>> role case name => that role's types, in dialog order */
    private static array $typesByRole = [];

    /** @var list<class-string<ConnectionModule>> the installed modules, in install order */
    private static array $modules = [];

    /**
     * Replaces the catalog with the descriptors of these modules, in module order.
     *
     * A malformed or reserved type, a type two modules declare, a port outside 1 to 65535, a
     * media server table alias that is malformed or another media server's, a version refresh
     * key two declarations share, a malformed fixed base URL, a fixed base URL on a host outside
     * {@see TlsVerificationPolicy::ALWAYS_VERIFIED_DOMAINS}, or a metadata provider without one
     * throws, because each is a defect in a module that no caller can recover from.
     *
     * @param list<class-string<ConnectionModule>> $modules
     */
    public static function install(array $modules): void
    {
        $byType = [];
        $typesByRole = [];
        $tableAliases = [];
        $refreshKeys = [];
        foreach (ConnectionRole::cases() as $role) {
            $typesByRole[$role->name] = [];
        }

        foreach ($modules as $module) {
            if (!is_subclass_of($module, ConnectionModule::class)) {
                throw new \LogicException($module . ' does not implement ' . ConnectionModule::class . '.');
            }
            foreach ($module::descriptors() as $descriptor) {
                $type = $descriptor->type;
                if (preg_match(self::TYPE_PATTERN, $type) !== 1) {
                    throw new \LogicException($module . ' declares the connection type "' . $type . '", which is not lowercase letters and digits.');
                }
                if (in_array($type, self::RESERVED_TYPES, true)) {
                    throw new \LogicException($module . ' declares the connection type "' . $type . '", which is a reserved name.');
                }
                if (isset($byType[$type])) {
                    throw new \LogicException('The connection type "' . $type . '" is declared twice, the second time by ' . $module . '.');
                }
                if ($descriptor->defaultPort < 1 || $descriptor->defaultPort > 65535) {
                    throw new \LogicException($module . ' declares port ' . $descriptor->defaultPort . ' for "' . $type . '", which is not a TCP port.');
                }
                if ($descriptor->fixedBaseUrl !== null && preg_match(self::FIXED_BASE_URL_PATTERN, $descriptor->fixedBaseUrl) !== 1) {
                    throw new \LogicException($module . ' gives "' . $type . '" the fixed base URL "' . $descriptor->fixedBaseUrl . '", which is not an https URL without a query or a trailing slash.');
                }
                if ($descriptor->fixedBaseUrl !== null && !TlsVerificationPolicy::isAlwaysVerified((string) parse_url($descriptor->fixedBaseUrl, PHP_URL_HOST))) {
                    throw new \LogicException($module . ' gives "' . $type . '" the fixed base URL "' . $descriptor->fixedBaseUrl . '", whose host is not a service whose certificate is always verified.');
                }
                if ($descriptor->apiKeyLocation !== null && !$descriptor->apiKeyLocation->isWellFormed()) {
                    throw new \LogicException($module . ' gives "' . $type . '" an API key location without steps or with a page that is neither a path nor an https address.');
                }
                if ($descriptor->role === ConnectionRole::MetadataProvider && $descriptor->fixedBaseUrl === null) {
                    throw new \LogicException($module . ' declares the metadata provider "' . $type . '" without a fixed base URL.');
                }
                if ($descriptor->role === ConnectionRole::MediaServer) {
                    $alias = $descriptor->tableAlias ?? $type;
                    if (preg_match(self::TYPE_PATTERN, $alias) !== 1 || in_array($alias, $tableAliases, true)) {
                        throw new \LogicException($module . ' gives "' . $type . '" the table alias "' . $alias . '", which is not lowercase letters and digits or is another media server\'s.');
                    }
                    $tableAliases[] = $alias;
                }
                foreach ($descriptor->versionRefreshes as $versionRefresh) {
                    if (in_array($versionRefresh->refresh->key, $refreshKeys, true) || ServiceVersionRefresh::numeric($versionRefresh->minimumVersion) !== $versionRefresh->minimumVersion) {
                        throw new \LogicException($module . ' declares the version refresh "' . $versionRefresh->refresh->key . '" for "' . $type . '", whose key is declared twice or whose minimum version is not dotted numbers.');
                    }
                    $refreshKeys[] = $versionRefresh->refresh->key;
                }
                $byType[$type] = $descriptor;
                $typesByRole[$descriptor->role->name][] = $type;
            }
        }

        self::$byType = $byType;
        self::$typesByRole = $typesByRole;
        self::$modules = array_values($modules);
    }

    /**
     * The modules the catalog was installed from, in install order.
     *
     * @return list<class-string<ConnectionModule>>
     */
    public static function modules(): array
    {
        self::installed();

        return self::$modules;
    }

    /**
     * Every descriptor, in the order the connection dialog lists the types.
     *
     * @return list<ConnectionTypeDescriptor>
     */
    public static function all(): array
    {
        return array_values(self::installed());
    }

    /**
     * The refresh of every version refresh any type declares, in dialog order.
     *
     * @return list<OwedRefresh>
     */
    public static function versionOwedRefreshes(): array
    {
        $refreshes = [];
        foreach (self::installed() as $descriptor) {
            foreach ($descriptor->versionRefreshes as $versionRefresh) {
                $refreshes[] = $versionRefresh->refresh;
            }
        }

        return $refreshes;
    }

    /** The descriptor of a type, or null for a type no module declares. */
    public static function find(string $type): ?ConnectionTypeDescriptor
    {
        return self::installed()[$type] ?? null;
    }

    /**
     * The types that play a role, in dialog order.
     *
     * @return list<string>
     */
    public static function typesOf(ConnectionRole $role): array
    {
        self::installed();

        return self::$typesByRole[$role->name];
    }

    /** @return array<string, ConnectionTypeDescriptor> */
    private static function installed(): array
    {
        return self::$byType ?? throw new \LogicException(
            'The connection types are read before ConnectionTypes::install() ran. Every entry point installs them through Bootstrap, and a script that boots no container calls install() itself.',
        );
    }
}
