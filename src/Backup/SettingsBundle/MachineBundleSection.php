<?php

declare(strict_types=1);

namespace App\Backup\SettingsBundle;

use App\Auth\UserRepository;
use App\Config\Config;
use App\Config\Deployment\ListenScope;
use App\Config\SettingsRegistry;
use App\Config\SettingsStoreReader;
use App\Config\Writing\ConfigJsonStore;
use App\Core\Files\AppFileBoundary;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Lifecycle\DesktopServer;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolLocator;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Exclusions\AppFolder;
use App\Library\Exclusions\AppFolderPlaces;
use App\Library\Watch\WatchLimitAdvice;

/**
 * The sealed `machine` group: the config.json settings that describe one machine, carried to
 * the installation that replaces it.
 *
 * It holds folders, tool paths, server settings and the sign-in and network rules. It travels
 * only inside a file {@see SettingsBundleCipher} sealed, and {@see machineGlobalKeys()} is an
 * allowlist, so a key added to config.json later stays behind until someone classifies it.
 *
 * Invariant: a key in {@see NEVER_TRAVELS} is never read from or written to a bundle. Writing
 * `db_dir` would move the database the import itself is writing into.
 *
 * A folder or tool this machine lacks keeps its local value and is named in `$skipped`. A sign-in
 * rule that asks for a password keeps its local
 * value while this installation has no account, and the network rules stay local when they
 * would refuse the device importing the file, so an import cannot lock its reader out. On a
 * Desktop Server that serves the network, rules that would let a device on it in without
 * signing in stay local too, as the Security page refuses them. Network Access Anywhere from
 * a page served over plain HTTP stays local, as the Security page saves it only once accepted.
 * In a container the port stays local, because the container publishes the port it has.
 */
class MachineBundleSection
{
    /** @var list<string> */
    public const array FOLDER_KEYS = ['log_dir', 'db_backup_dir', 'library_list_dir', 'trash_dir', 'temp_dir', 'transcode_dir'];

    /**
     * The sign-in and network rules. A rule that asks for a password applies only once an
     * account exists.
     *
     * @var list<string>
     */
    public const array SECURITY_KEYS = [
        'security_authentication_method',
        'security_authentication_required',
        'security_trusted_proxies',
        'security_network_access',
        'security_allowed_networks',
        'security_api_allowed_origins',
        'security_certificate_validation',
        'library_read_only',
        'tasks_outside_libraries',
    ];

    /** @var list<string> */
    public const array SERVER_KEYS = [
        'server.worker_mode',
        'server.worker_count',
        'server.php_threads',
        'server.memory_limit_mb',
        'server.max_execution_time',
        'server.port',
        'server.app_address',
        'server.worker_watch',
    ];

    /** @var list<string> */
    public const array OTHER_KEYS = ['main_log_filename', 'temp_placement'];

    /**
     * The `global_config` keys that never travel. The hub's JWT secrets and subscribe address
     * are made by each installation, and {@see SettingsRegistry::HAND_EDITED_KEYS} change only by hand.
     * `server.listen` is decided by each Desktop install for its own computer, and
     * `security_allowed_host_names` names the computer, so a file never refuses the page importing it.
     * `plex_provider.enabled` opens an address that asks for no sign-in, so no file opens it, and
     * `plex_provider.host` is the address Plex reaches this installation at, which no other one shares.
     * `security_claim_code` is decided before an installation's first start, so a file arrives too late
     * to change it.
     *
     * @var list<string>
     */
    public const array NEVER_TRAVELS = [
        'db_dir',
        'data_dir',
        'mercure_jwt',
        'mercure_publisher_jwt_key',
        'mercure_subscribe_url',
        'mercure_subscriber_jwt_key',
        'script_tasks_enabled',
        'development_mode',
        'skip_update_backup',
        'development.tmdb_base_url',
        'updates.feed_url',
        'tools.trusted_folders',
        'server.listen',
        'security_allowed_host_names',
        'plex_provider.enabled',
        'plex_provider.host',
        'security_claim_code',
    ];

    /** The sign-in methods that ask for no password. */
    private const array PASSWORDLESS_METHODS = ['none'];

    /**
     * The sign-in methods and the requirement under which every visitor from the network signs
     * in, as {@see \App\Web\Security\AuthPolicy::networkVisitorsSignIn()} decides it.
     */
    private const array SIGN_IN_METHODS = ['forms', 'basic'];

    private const string EVERY_VISITOR_SIGNS_IN = 'enabled';

    /** The Network Access value that serves every network, as {@see \App\Web\Security\NetworkAccess} spells it. */
    private const string ANYWHERE = 'anywhere';

    /** The rules that decide whether a device reaches the app, which travel or stay together. */
    private const array ACCESS_KEYS = [
        'security_authentication_method',
        'security_network_access',
        'security_trusted_proxies',
        'security_allowed_networks',
    ];

    public function __construct(
        private readonly Config $config,
        private readonly SettingsStoreReader $settingsStoreReader,
        private readonly ConfigJsonStore $configJsonStore,
        private readonly UnreachableRootGuard $rootGuard,
        private readonly ToolLocator $toolLocator,
        private readonly UserRepository $users,
        private readonly ResultHandler $resultHandler,
        private readonly AppFolderPlaces $appFolderPlaces,
    ) {}

    /**
     * Every key this group carries, in the order the export writes them.
     *
     * @return list<string>
     */
    public static function machineGlobalKeys(): array
    {
        $tools = array_map(static fn(ExternalTool $tool): string => $tool->settingKey(), ExternalTool::cases());

        return [...self::FOLDER_KEYS, ...self::OTHER_KEYS, ...$tools, ...self::SERVER_KEYS, ...self::SECURITY_KEYS];
    }

    /** @return Result<array<string, mixed>> */
    public function export(): Result
    {
        $globalConfig = $this->settingsStoreReader->loadGlobalConfig();
        $global = [];
        foreach (self::machineGlobalKeys() as $key) {
            if (array_key_exists($key, $globalConfig)) {
                $global[$key] = $globalConfig[$key];
            }
        }

        /** @var Result<array<string, mixed>> $result */
        $result = Result::successWithArray(['global' => $global], 'Exported ' . CountFormatter::withNoun(count($global), 'machine setting', 'machine settings') . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * Writes the allowlisted keys this machine can use in one config.json mutation, and names
     * in `$skipped` each one kept as configured here. `$importerRefusal` says why sign-in and
     * network rules would refuse the device doing the import, and those rules stay local when
     * it gives a reason. `$overPlainHttp` says the import arrived unencrypted.
     *
     * @param array<string, mixed> $section
     * @param list<string> $skipped
     * @param (\Closure(string, string, string, string): ?string)|null $importerRefusal takes the
     *        sign-in method, network access, trusted proxies and allowed networks as config.json
     *        spells them
     * @return Result<int>
     */
    public function import(array $section, array &$skipped, ?\Closure $importerRefusal = null, bool $overPlainHttp = false): Result
    {
        $global = is_array($section['global'] ?? null) ? $section['global'] : [];
        $allowed = self::machineGlobalKeys();
        $accepted = [];
        $kept = [];
        $rejected = 0;
        foreach ($global as $key => $value) {
            $key = trim(Cast::toString($key));
            if (!in_array($key, $allowed, true)) {
                $rejected++;
                continue;
            }
            // This clamps a number into its declared range, as the shareable config group does.
            $value = ConfigBundleSection::coerceForConfig($key, $value);
            $refusal = $this->refusal($key, Cast::toString($value));
            if ($refusal !== null) {
                $kept[$key] = $refusal;
                continue;
            }
            $accepted[$key] = $value;
        }
        [$accepted, $kept] = self::keepPlacementWithItsFolder($accepted, $kept);

        $passwordless = $this->keepPasswordlessRules($accepted, $skipped);
        if ($passwordless->isFailure()) {
            return $passwordless;
        }
        $local = $this->settingsStoreReader->loadGlobalConfig();
        $accepted = self::keepSignInADesktopNetworkNeeds($passwordless->getValue(), $local, DesktopServer::runsHere(), $skipped);
        $accepted = self::keepNetworkAccessPlainHttpLeavesLocal($accepted, $local, $overPlainHttp, $skipped);
        $accepted = self::keepRulesThatServeTheImporter($accepted, $local, $importerRefusal, $skipped);
        $accepted = self::keepPortOutsideAContainer($accepted, WatchLimitAdvice::inContainer(), $skipped);

        if ($kept !== []) {
            $skipped[] = "These keep this installation's values, because this machine does not have the folder or tool: " . implode('; ', $kept) . '.';
        }
        if ($rejected > 0) {
            $skipped[] = CountFormatter::withNoun($rejected, 'setting keeps', 'settings keep') . " this installation's value, because every installation sets its own.";
        }
        if ($accepted === []) {
            return Result::successWithInt(0, 'No machine settings to write.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $mutated = $this->configJsonStore->mutate(
            $this->config->getConfigJsonPath(),
            static function (array $document) use ($accepted): array {
                $document['global_config'] = array_replace((array) ($document['global_config'] ?? []), $accepted);
                return $document;
            },
        )->log($this->resultHandler, __METHOD__);
        if ($mutated->isFailure()) {
            return Result::fileSystemFailure('config.json could not be written: ' . ReaderMessage::of($mutated))->withCause($mutated)->withCategory(LogCategory::forClass(self::class));
        }
        if (array_intersect(array_keys($accepted), self::SERVER_KEYS) !== []) {
            $localPort = self::effectiveInt('server.port', [], $local);
            $port = self::effectiveInt('server.port', $accepted, $local);
            $skipped[] = $port === $localPort
                ? 'Server settings take effect when Tabularr restarts.'
                : 'Server settings take effect when Tabularr restarts, and Tabularr then listens on port ' . $port . ' instead of ' . $localPort . '.';
        }

        return Result::successWithInt(count($accepted), 'Wrote ' . CountFormatter::withNoun(count($accepted), 'machine setting', 'machine settings') . '.', LogLevel::Info)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The accepted values without the sign-in and network rules when this Desktop Server
     * serves the network and they would let a device on it in without signing in.
     *
     * A Desktop Server serves other devices only while every one of them signs in, and the
     * Security page refuses the same save. docs/SECURITY.md "Who can connect" states the rule.
     *
     * @param array<string, bool|int|string> $accepted
     * @param array<string, mixed> $local this installation's `global_config`
     * @param bool $desktopServer {@see DesktopServer::runsHere()}
     * @param list<string> $skipped
     * @return array<string, bool|int|string>
     */
    public static function keepSignInADesktopNetworkNeeds(array $accepted, array $local, bool $desktopServer, array &$skipped): array
    {
        $signInKeys = [...self::ACCESS_KEYS, 'security_authentication_required'];
        if (!$desktopServer || array_intersect(array_keys($accepted), $signInKeys) === []) {
            return $accepted;
        }
        $listen = Cast::toString($local[ListenScope::SETTING] ?? SettingsRegistry::defaultFor(ListenScope::SETTING));
        if (ListenScope::fromSetting($listen) !== ListenScope::Network) {
            return $accepted;
        }
        $rule = static fn(string $key): string
            => strtolower(trim(Cast::toString($accepted[$key] ?? $local[$key] ?? SettingsRegistry::defaultFor($key))));
        if (in_array($rule('security_authentication_method'), self::SIGN_IN_METHODS, true)
            && $rule('security_authentication_required') === self::EVERY_VISITOR_SIGNS_IN) {
            return $accepted;
        }
        $skipped[] = "Sign-in and network rules stay as configured here, because other devices reach Tabularr and the file's rules would let them use it without signing in. "
            . 'Set Reachable From to This Computer Only under ' . NameMark::of(SettingsPath::Security->value) . ' first.';

        return array_diff_key($accepted, array_flip($signInKeys));
    }

    /**
     * The accepted values without `server.port` when Tabularr runs in a container.
     *
     * A container's port is published by `docker run` or Compose, which names the port inside it,
     * so a port from another install would make Tabularr listen where nothing is published, and
     * the page would be gone until someone edits config.json. Between two installs of another
     * shape the port travels, so a replacement keeps the address its browsers and apps know.
     *
     * @param array<string, bool|int|string> $accepted
     * @param bool $inContainer {@see WatchLimitAdvice::inContainer()}
     * @param list<string> $skipped
     * @return array<string, bool|int|string>
     */
    public static function keepPortOutsideAContainer(array $accepted, bool $inContainer, array &$skipped): array
    {
        if (!$inContainer || !array_key_exists('server.port', $accepted)) {
            return $accepted;
        }
        $skipped[] = 'The port stays as configured here, because Tabularr runs in a container, and a browser reaches it only through the port the container publishes. '
            . "To use another port, change the published port in the container's own settings, such as compose.yaml.";
        unset($accepted['server.port']);

        return $accepted;
    }

    /**
     * The accepted values without Network Access when an import over plain HTTP would turn it
     * from Local Network Only to Anywhere.
     *
     * The Security page saves that change over plain HTTP only once the saver confirms it, because
     * passwords from other networks would then travel unencrypted. The import asks no such question.
     *
     * @param array<string, bool|int|string> $accepted
     * @param array<string, mixed> $local this installation's `global_config`
     * @param list<string> $skipped
     * @return array<string, bool|int|string>
     */
    public static function keepNetworkAccessPlainHttpLeavesLocal(array $accepted, array $local, bool $overPlainHttp, array &$skipped): array
    {
        if (!$overPlainHttp || !array_key_exists('security_network_access', $accepted)) {
            return $accepted;
        }
        if (self::networkAccessOf($accepted['security_network_access']) !== self::ANYWHERE
            || self::networkAccessOf($local['security_network_access'] ?? '') === self::ANYWHERE) {
            return $accepted;
        }
        $skipped[] = NameMark::fromStars('*Network Access* stays as configured here, because Tabularr is served over plain HTTP, so passwords from other networks would travel unencrypted. ')
            . NameMark::fromStars('To open it anyway, choose *Anywhere* under ') . NameMark::of(SettingsPath::Security->value) . ', save, and confirm.';
        unset($accepted['security_network_access']);

        return $accepted;
    }

    /**
     * A Network Access value as {@see \App\Web\Security\NetworkAccess::fromSetting()} reads it,
     * so a hand-edited spelling counts and an unknown one falls back to the default.
     */
    private static function networkAccessOf(mixed $value): string
    {
        $value = strtolower(trim(Cast::toString($value)));

        return in_array($value, ['local_only', self::ANYWHERE], true) ? $value : SettingsRegistry::defaultFor('security_network_access');
    }

    /**
     * The accepted values without the sign-in and network rules when, read together with
     * this installation's own, they would refuse the device importing the file. The Security
     * page refuses the same save for the same reason.
     *
     * @param array<string, bool|int|string> $accepted
     * @param array<string, mixed> $local this installation's `global_config`
     * @param (\Closure(string, string, string, string): ?string)|null $importerRefusal
     * @param list<string> $skipped
     * @return array<string, bool|int|string>
     */
    public static function keepRulesThatServeTheImporter(array $accepted, array $local, ?\Closure $importerRefusal, array &$skipped): array
    {
        if ($importerRefusal === null || array_intersect(array_keys($accepted), self::ACCESS_KEYS) === []) {
            return $accepted;
        }
        $rule = static fn(string $key): string => Cast::toString($accepted[$key] ?? $local[$key] ?? SettingsRegistry::defaultFor($key));
        $refusal = $importerRefusal(
            $rule('security_authentication_method'),
            $rule('security_network_access'),
            $rule('security_trusted_proxies'),
            $rule('security_allowed_networks'),
        );
        if ($refusal === null) {
            return $accepted;
        }
        $skipped[] = "Sign-in and network rules stay as configured here, because the file's rules would refuse the device importing it. "
            . $refusal . ' Change them under ' . NameMark::of(SettingsPath::Security->value) . '.';

        return array_diff_key($accepted, array_flip(self::ACCESS_KEYS));
    }

    /**
     * An integer setting as it stands once the accepted values are written.
     *
     * @param array<string, bool|int|string> $accepted
     * @param array<string, mixed> $local
     */
    private static function effectiveInt(string $key, array $accepted, array $local): int
    {
        return Cast::toInt($accepted[$key] ?? $local[$key] ?? SettingsRegistry::defaultInt($key));
    }

    /**
     * The accepted values without `temp_placement` when `temp_dir` stays behind. A Custom
     * placement with this machine's own temp folder would leave a task nowhere to write.
     *
     * @param array<string, bool|int|string> $accepted
     * @param array<string, string> $kept the clause for each key kept as configured here
     * @return array{0: array<string, bool|int|string>, 1: array<string, string>}
     */
    public static function keepPlacementWithItsFolder(array $accepted, array $kept): array
    {
        if (isset($kept['temp_dir']) && isset($accepted['temp_placement'])) {
            $kept['temp_placement'] = NameMark::fromStars('*Working File Location*, which needs that *Temp Folder*');
            unset($accepted['temp_placement']);
        }

        return [$accepted, $kept];
    }

    /** The name a folder setting has on the settings pages. */
    private static function settingName(string $key): string
    {
        return match ($key) {
            'log_dir'       => 'Log Folder',
            'db_backup_dir' => 'Backup Folder',
            'library_list_dir' => 'Library List Folder',
            'trash_dir'     => 'Trash Folder',
            'temp_dir'      => 'Temp Folder',
            'transcode_dir' => 'Transcode Folder',
            default         => $key,
        };
    }

    /** Why this machine cannot use a value, as a clause naming it, or null when it can. */
    private function refusal(string $key, string $value): ?string
    {
        if ($value === '') {
            return null;
        }
        if (in_array($key, self::FOLDER_KEYS, true)) {
            $folder = AppFolder::tryFrom($key);
            $unusable = $this->rootGuard->directoryExists($value) !== true
                || AppFileBoundary::diskRefusal($value, $this->config) !== null
                || ($folder !== null && $this->appFolderPlaces->refusal($folder, $value) !== null);
            return $unusable ? self::settingName($key) . ' ' . $value : null;
        }
        foreach (ExternalTool::cases() as $tool) {
            if ($tool->settingKey() === $key) {
                return $this->toolLocator->refusal($tool, $value) === null ? null : $tool->label() . ' ' . $value;
            }
        }

        return null;
    }

    /**
     * The accepted values without a rule that asks for a password while this installation
     * has no account to sign in with.
     *
     * @param array<string, bool|int|string> $accepted
     * @param list<string> $skipped
     * @return Result<array<string, bool|int|string>>
     */
    private function keepPasswordlessRules(array $accepted, array &$skipped): Result
    {
        $method = $accepted['security_authentication_method'] ?? null;
        if ($method === null || in_array(Cast::toString($method), self::PASSWORDLESS_METHODS, true)) {
            /** @var Result<array<string, bool|int|string>> $result */
            $result = Result::successWithArray($accepted);
            return $result;
        }
        $accounts = $this->users->countAll()->log($this->resultHandler, __METHOD__);
        if ($accounts->isFailure()) {
            return $accounts;
        }
        if ($accounts->getValue() === 0) {
            unset($accepted['security_authentication_method'], $accepted['security_network_access']);
            $skipped[] = 'Sign-in stays as configured here, because this installation has no account. Import Secrets with it, or set a password under ' . NameMark::of(SettingsPath::Security->value) . '.';
        }

        /** @var Result<array<string, bool|int|string>> $result */
        $result = Result::successWithArray($accepted);
        return $result;
    }
}
