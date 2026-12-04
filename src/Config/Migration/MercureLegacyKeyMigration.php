<?php

declare(strict_types=1);

namespace App\Config\Migration;

use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Writing\ConfigJsonStore;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;

/**
 * Retires the legacy `mercure_publisher_key` and `mercure_subscriber_key` config.json keys.
 *
 * The pair predates `mercure_publisher_jwt_key` and `mercure_subscriber_jwt_key` and was
 * kept alive only as a fallback read inside
 * {@see \App\Realtime\Mercure\MercureSettingsFactory}, where whichever jwt key was empty
 * fell through to its legacy twin. Once {@see \App\Config\Deployment\SecretProvisioner}
 * began minting the jwt keys at install time, that fallback could never fire again, which
 * left two copies of a live secret in the file with one of them unread. That is dead weight
 * a future reader could mistake for live config. This class is the second half of the house
 * rule: migrate, then delete the alias.
 *
 * It promotes before dropping. On every install this has been observed on, the legacy key
 * and its jwt twin hold the same value, so the drop is a plain deletion. An install
 * provisioned before the jwt keys existed, with keys minted by hand and a `Caddyfile`
 * written to match, can carry a populated legacy key beside an empty jwt one, and deleting
 * the only copy there would take the hub down without a word, because the app would sign
 * with nothing while Caddy still expects that key. An empty jwt key therefore inherits its
 * legacy twin's value first. That is a one-shot move of the value to its new owner rather
 * than a fallback read, and nothing reads the old key afterwards.
 *
 * The key's own presence is the marker. There is no `migration.*` marker row. Asking whether
 * the key is still in the file answers the question a marker would, with nothing to remember
 * and nothing that could travel in a settings bundle and suppress the migration on a machine
 * where it has not run. It also means a config.json restored from an older backup is
 * cleaned on the next boot, which a marker row would skip.
 *
 * This is not a line in ConfigJsonStore::stripLegacyGlobalConfigKeys(). That is where a key
 * nothing reads any more normally goes to die, and it would be the shorter change, but it
 * strips on every write, unconditionally, with nowhere to put a promotion.
 * Any config.json write earlier in the same boot runs that strip, so on the one install shape
 * that matters, a hand-minted key living only in the retired spelling, the strip would delete
 * the sole copy before this class looked at the document.
 * Retiring a key that still holds a live secret needs a step that can read it first, and
 * the strip list is for keys whose value was already dead.
 *
 * It runs from {@see \App\Kernel\Bootstrap::initialize()}. The ordering is free, because
 * nothing reads these keys any more, so it sits with the other config.json migrations. A
 * failure is logged and never fatal, because the worst case is two unread keys surviving
 * one boot.
 */
final class MercureLegacyKeyMigration
{
    /**
     * Maps a retired key onto the key that owns its value now.
     *
     * The entries are frozen as literals. A migration records what was true at the moment
     * it ran, so this map must not drift when the surviving key set is edited again.
     *
     * @var array<string, string>
     */
    private const array RETIRED_KEYS = [
        'mercure_publisher_key'  => 'mercure_publisher_jwt_key',
        'mercure_subscriber_key' => 'mercure_subscriber_jwt_key',
    ];

    public function __construct(
        private readonly ConfigJsonStore      $configJsonStore,
        private readonly ConfigDocumentLoader $configDocumentLoader,
        private readonly Config               $config,
        private readonly ResultHandler        $resultHandler,
        private readonly LoggerInterface      $logger,
    ) {}

    /** @return Result<int> the number of retired keys removed from config.json */
    public function run(): Result
    {
        $documentResult = $this->configDocumentLoader->load($this->config->getConfigJsonPath());
        if ($documentResult->isFailure()) {
            // The loader's own Result is returned unwrapped. Re-wrapping it would flatten malformed
            // JSON and an unreadable file into one invalid-argument failure.
            return $documentResult;
        }

        if (!$this->hasRetiredKey($documentResult->getValue())) {
            // The common case on every boot past the first: nothing in the file, nothing
            // written and no line in the log. It is Debug rather than Info, because an Info
            // line here would be a permanent per-boot report that nothing happened.
            return Result::successWithInt(0, 'No retired Mercure keys in config.json.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        // Everything below is decided against the document `mutate()` re-reads under its own
        // lock rather than against the one loaded above. Another writer between the two
        // reads would otherwise have its jwt key overwritten by a stale legacy value.
        $promoted = [];
        $removed = [];
        $mutateResult = $this->configJsonStore->mutate(
            $this->config->getConfigJsonPath(),
            static function (array $document) use (&$promoted, &$removed): array {
                /** @var array<string, mixed> $globalConfig */
                $globalConfig = is_array($document['global_config'] ?? null) ? $document['global_config'] : [];

                foreach (self::RETIRED_KEYS as $retiredKey => $survivingKey) {
                    if (!array_key_exists($retiredKey, $globalConfig)) {
                        continue;
                    }

                    $retiredValue = trim(Cast::toString($globalConfig[$retiredKey]));
                    $survivingValue = trim(Cast::toString($globalConfig[$survivingKey] ?? ''));
                    if ($retiredValue !== '' && $survivingValue === '') {
                        $globalConfig[$survivingKey] = $retiredValue;
                        $promoted[] = $survivingKey;
                    }

                    unset($globalConfig[$retiredKey]);
                    $removed[] = $retiredKey;
                }

                $document['global_config'] = $globalConfig;

                return $document;
            },
        )->log($this->resultHandler, __METHOD__);
        if ($mutateResult->isFailure()) {
            return Result::runtimeFailure(
                'Could not prune the retired Mercure keys: ' . $mutateResult->getMessage(),
            )->withCategory(LogCategory::forClass(self::class));
        }

        if ($removed === []) {
            // The keys were there on the read above and gone by the time the lock was
            // taken, because another worker in this same boot got there first. That is not
            // an error.
            return Result::successWithInt(0, 'Already retired by a concurrent writer.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        // This is logged at notice, because it is the one step an operator may need to
        // correlate with the hub: the app is now signing with a key that arrived from
        // somewhere else in the file. The value itself is never logged.
        foreach ($promoted as $survivingKey) {
            $this->logger->notice(
                'Moved the legacy Mercure key value into ' . $survivingKey
                . '; the Caddyfile key it must match is unchanged.',
                LogCategory::forClass(self::class),
            );
        }

        return Result::successWithInt(
            count($removed),
            'Retired ' . implode(', ', $removed) . ' from config.json.',
            LogLevel::Info,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether the document still carries either retired key.
     *
     * It uses `array_key_exists` rather than a truthiness test. The empty string the shipped
     * template seeded is the value that has to go, and `isset()` would call it absent and
     * leave it in the file forever.
     *
     * @param array<string, mixed> $document
     */
    private function hasRetiredKey(array $document): bool
    {
        if (!is_array($document['global_config'] ?? null)) {
            return false;
        }

        foreach (array_keys(self::RETIRED_KEYS) as $retiredKey) {
            if (array_key_exists($retiredKey, $document['global_config'])) {
                return true;
            }
        }

        return false;
    }
}
