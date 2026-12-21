<?php

declare(strict_types=1);

namespace App\Library\Exclusions;

use App\Config\Config;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\CountFormatter;
use App\Library\Extensions\ExtensionGroupService;

/**
 * Builds the {@see ScanExclusionPolicy} from the six library-filter settings, the four
 * `library.exclude.*` keys plus `library.index.only_extensions` and
 * `library.enrich.only_extensions`, and hands out the same compiled instance for the life of a
 * request or worker-loop iteration.
 *
 * The policy is asked per file, once in the disk walk for Tier A and once per satellite write
 * for Tier B, so compiling four settings strings and a handful of globs on every call would be
 * the wrong shape. It is memoized through {@see VersionedCache} under
 * {@see CacheNamespace::APP_SETTINGS}, the namespace
 * {@see \App\Config\AppSettingsRepository} bumps on every write, so saving
 * the settings page refreshes every FrankenPHP worker on its next request with no
 * invalidation code here. An instance property would violate `NoInstanceConfigCacheRule` and
 * would pin a stale policy on a long-lived worker for the life of the process.
 *
 * A malformed glob is dropped and logged at warning. The settings page validates on save
 * through {@see GlobPattern::validate()}, and a hand-edited `app_settings` row or a restored
 * settings bundle can still carry one, where the cost of being wrong is a scan that dies
 * mid-library.
 *
 * The same backstop covers an unknown `@group`, also refused on save, and it degrades in one
 * direction. An only-list that resolves to nothing stays empty, which means every extension,
 * so a typo costs the user an unapplied rule rather than a library that disappears.
 */
class ScanExclusionPolicyFactory
{
    private const string KEY_IGNORE_EXTENSIONS = 'library.exclude.ignore_extensions';
    private const string KEY_IGNORE_PATTERNS = 'library.exclude.ignore_patterns';
    private const string KEY_NO_ENRICH_EXTENSIONS = 'library.exclude.no_enrich_extensions';
    private const string KEY_NO_ENRICH_PATTERNS = 'library.exclude.no_enrich_patterns';
    private const string KEY_INDEX_ONLY_EXTENSIONS = 'library.index.only_extensions';
    private const string KEY_ENRICH_ONLY_EXTENSIONS = 'library.enrich.only_extensions';

    /** The three Tier-B keys, whose change moves what counts as missing mediainfo. */
    public const array ENRICHMENT_RULE_KEYS = [
        self::KEY_ENRICH_ONLY_EXTENSIONS,
        self::KEY_NO_ENRICH_EXTENSIONS,
        self::KEY_NO_ENRICH_PATTERNS,
    ];

    /** The three Tier-A keys, which decide which files enter the library. */
    public const array INDEX_RULE_KEYS = [
        self::KEY_INDEX_ONLY_EXTENSIONS,
        self::KEY_IGNORE_EXTENSIONS,
        self::KEY_IGNORE_PATTERNS,
    ];

    public function __construct(
        private readonly Config                $config,
        private readonly ExtensionGroupService $extensionGroupService,
        private readonly VersionedCache        $cache,
        private readonly LoggerInterface       $logger,
        private readonly AppFolderPlaces       $appFolderPlaces,
    ) {}

    /** The policy as currently configured. */
    public function current(): ScanExclusionPolicy
    {
        $policy = $this->cache->get(
            CacheNamespace::APP_SETTINGS,
            'scan_exclusion_policy',
            $this->build(...),
        );

        return $policy->withAppFolders(AppFolderRule::of($this->appFolderPlaces->configured(), $this->appFolderPlaces->roots()));
    }

    /**
     * The Tier-A rules a save would store, with no Tier-B rule. A key that is absent keeps its
     * stored value. An unusable pattern and an unknown group are dropped, because the save
     * refuses them.
     *
     * @param array<string, string> $values by key of {@see INDEX_RULE_KEYS}
     */
    public function withIndexRules(array $values): ScanExclusionPolicy
    {
        return $this->indexPolicy($values, $this->extensionGroupService->getMergedGroups());
    }

    /**
     * The stored Tier-A rules as they read once an extension group holds `$extensions`, with no
     * Tier-B rule.
     */
    public function withExtensionGroup(string $name, string $extensions): ScanExclusionPolicy
    {
        return $this->indexPolicy([], $this->extensionGroupService->mergedGroupsWith($name, $extensions));
    }

    /**
     * The stored Tier-A rules as they read once an extension group is deleted, or is back at its
     * built-in list, with no Tier-B rule.
     */
    public function withoutExtensionGroup(string $name): ScanExclusionPolicy
    {
        return $this->indexPolicy([], $this->extensionGroupService->mergedGroupsWithout($name));
    }

    /**
     * @param array<string, string> $values by key of {@see INDEX_RULE_KEYS}
     * @param array<string, list<string>> $groups
     */
    private function indexPolicy(array $values, array $groups): ScanExclusionPolicy
    {
        $value = fn(string $key): string => $values[$key] ?? $this->config->settingString($key);

        return ScanExclusionPolicy::fromLists(
            ExtensionListParser::parse($value(self::KEY_IGNORE_EXTENSIONS), $groups),
            array_values(array_filter(
                ExtensionListParser::parsePatterns($value(self::KEY_IGNORE_PATTERNS)),
                static fn(string $pattern): bool => GlobPattern::validate($pattern) === null,
            )),
            [],
            [],
            ExtensionListParser::parse($value(self::KEY_INDEX_ONLY_EXTENSIONS), $groups),
        );
    }

    private function build(): ScanExclusionPolicy
    {
        $ignoreExtensionsRaw = $this->config->settingString(self::KEY_IGNORE_EXTENSIONS);
        $ignorePatternsRaw = $this->config->settingString(self::KEY_IGNORE_PATTERNS);
        $noEnrichExtensionsRaw = $this->config->settingString(self::KEY_NO_ENRICH_EXTENSIONS);
        $noEnrichPatternsRaw = $this->config->settingString(self::KEY_NO_ENRICH_PATTERNS);
        $indexOnlyExtensionsRaw = $this->config->settingString(self::KEY_INDEX_ONLY_EXTENSIONS);
        $enrichOnlyExtensionsRaw = $this->config->settingString(self::KEY_ENRICH_ONLY_EXTENSIONS);

        // The common case is nothing configured. It skips the group lookup, which is a
        // settings read of its own, and hands back the policy that answers false to everything
        // without touching a string.
        if (
            trim($ignoreExtensionsRaw) === '' && trim($ignorePatternsRaw) === ''
            && trim($noEnrichExtensionsRaw) === '' && trim($noEnrichPatternsRaw) === ''
            && trim($indexOnlyExtensionsRaw) === '' && trim($enrichOnlyExtensionsRaw) === ''
        ) {
            return ScanExclusionPolicy::none();
        }

        $groups = $this->extensionGroupService->getMergedGroups();

        $unknownIgnoreGroups = [];
        $ignoreExtensions = ExtensionListParser::parse($ignoreExtensionsRaw, $groups, $unknownIgnoreGroups);
        $this->warnUnknownGroups($unknownIgnoreGroups, self::KEY_IGNORE_EXTENSIONS);

        $unknownNoEnrichGroups = [];
        $noEnrichExtensions = ExtensionListParser::parse($noEnrichExtensionsRaw, $groups, $unknownNoEnrichGroups);
        $this->warnUnknownGroups($unknownNoEnrichGroups, self::KEY_NO_ENRICH_EXTENSIONS);

        // The only-lists go through the same parser and the same warning. They hold
        // extensions and never go through usablePatterns(), and they fail open: a field that
        // resolves to nothing, from a mistyped `@group`, leaves the only-list empty, which
        // means every extension. The settings page refuses an unknown group on save, and when
        // one reaches here indexing everything is the harmless verdict where hiding a whole
        // library is not.
        $unknownIndexOnlyGroups = [];
        $indexOnlyExtensions = ExtensionListParser::parse($indexOnlyExtensionsRaw, $groups, $unknownIndexOnlyGroups);
        $this->warnUnknownGroups($unknownIndexOnlyGroups, self::KEY_INDEX_ONLY_EXTENSIONS);

        $unknownEnrichOnlyGroups = [];
        $enrichOnlyExtensions = ExtensionListParser::parse($enrichOnlyExtensionsRaw, $groups, $unknownEnrichOnlyGroups);
        $this->warnUnknownGroups($unknownEnrichOnlyGroups, self::KEY_ENRICH_ONLY_EXTENSIONS);

        $ignorePatterns = $this->usablePatterns(
            ExtensionListParser::parsePatterns($ignorePatternsRaw),
            self::KEY_IGNORE_PATTERNS,
        );
        $noEnrichPatterns = $this->usablePatterns(
            ExtensionListParser::parsePatterns($noEnrichPatternsRaw),
            self::KEY_NO_ENRICH_PATTERNS,
        );

        $policy = ScanExclusionPolicy::fromLists(
            $ignoreExtensions,
            $ignorePatterns,
            $noEnrichExtensions,
            $noEnrichPatterns,
            $indexOnlyExtensions,
            $enrichOnlyExtensions,
        );

        $this->logger->debug(sprintf(
            'Policy compiled: index only-ext=%s, ignore ext=%s glob=%s, enrich only-ext=%s, no-enrich ext=%s glob=%s',
            CountFormatter::format(count($indexOnlyExtensions)),
            CountFormatter::format(count($ignoreExtensions)),
            CountFormatter::format(count($ignorePatterns)),
            CountFormatter::format(count($enrichOnlyExtensions)),
            CountFormatter::format(count($noEnrichExtensions)),
            CountFormatter::format(count($noEnrichPatterns)),
        ), LogCategory::forClass(self::class));

        return $policy;
    }

    /**
     * @param list<string> $patterns
     * @return list<string>
     */
    private function usablePatterns(array $patterns, string $key): array
    {
        $usable = [];
        foreach ($patterns as $pattern) {
            $problem = GlobPattern::validate($pattern);
            if ($problem !== null) {
                $this->logger->warning(sprintf(
                    'Ignoring unusable pattern in %s: "%s". %s',
                    $key,
                    $pattern,
                    $problem,
                ), LogCategory::forClass(self::class));
                continue;
            }
            $usable[] = $pattern;
        }

        return $usable;
    }

    /**
     * The consequence differs by direction, and naming the wrong one sends a reader looking
     * for the opposite symptom. An unknown group in an exclude field excludes nothing, and one
     * in an only-list leaves the list empty, which admits everything.
     *
     * @param list<string> $unknownGroups
     */
    private function warnUnknownGroups(array $unknownGroups, string $key): void
    {
        if ($unknownGroups === []) {
            return;
        }

        $isOnlyList = $key === self::KEY_INDEX_ONLY_EXTENSIONS || $key === self::KEY_ENRICH_ONLY_EXTENSIONS;

        $this->logger->warning(sprintf(
            '%s references unknown %s: %s. %s',
            $key,
            CountFormatter::noun(count(array_unique($unknownGroups)), 'extension group', 'extension groups'),
            implode(', ', array_unique($unknownGroups)),
            $isOnlyList
                ? 'They add no extensions, so this only-list does not narrow anything.'
                : 'Nothing is excluded for them.',
        ), LogCategory::forClass(self::class));
    }
}
