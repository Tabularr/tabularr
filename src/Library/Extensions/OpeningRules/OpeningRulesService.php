<?php

declare(strict_types=1);

namespace App\Library\Extensions\OpeningRules;

use App\Config\AppSettingsRepository;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Extensions\ExtensionGroupService;

/**
 * Manages the Default Apps rule list: what opening a file does, by extension group, first
 * match wins.
 *
 * Stored as a JSON list under `opening_rules` in app_settings, the whole list rather
 * than an override on top of a built-in one, because an ordering has no sensible partial
 * merge. An empty stored value means "never configured", and {@see getRules()} returns
 * {@see seedRules()} rather than an empty list, so a fresh install still has somewhere for a
 * file to open to.
 */
class OpeningRulesService
{
    private const string SETTINGS_KEY = 'opening_rules';

    public function __construct(
        private readonly AppSettingsRepository $appSettingsRepository,
        private readonly ExtensionGroupService $extensionGroupService,
        private readonly VersionedCache        $cache,
        private readonly ResultHandler         $resultHandler,
        private readonly LoggerInterface       $logger,
    ) {}

    // -------------------------------------------------------------------------
    // Read
    // -------------------------------------------------------------------------

    /** @return list<OpeningRule> */
    public function getRules(): array
    {
        return $this->cache->get(CacheNamespace::OPENING_RULES, 'rules', $this->loadRulesFromDb(...));
    }

    /** @return list<OpeningRule> */
    private function loadRulesFromDb(): array
    {
        $result = $this->appSettingsRepository->getByKey(self::SETTINGS_KEY);
        $stored = [];
        if ($result->isSuccess()) {
            $value = $result->getValue()['value'] ?? null;
            $stored = is_array($value) ? $value : [];
        }

        if ($stored === []) {
            return self::seedRules();
        }

        $rules = [];
        foreach ($stored as $row) {
            $rule = OpeningRule::fromArray(is_array($row) ? $row : []);
            if ($rule !== null) {
                $rules[] = $rule;
            }
        }

        if ($this->malformedReason($rules) !== '') {
            $this->logger->warning(
                'Stored opening rules are missing or malformed; using the built-in seed until they are saved again.',
                LogCategory::forClass(self::class),
            );

            return self::seedRules();
        }

        return $rules;
    }

    /**
     * The built-in rules a fresh install, or a corrupt stored list, reads as. Subtitles go to
     * Edit Subtitles rather than the text preview; video and audio hand off to the
     * desktop's own player with the in-app preview as the browser's fallback; images and
     * everything else preview in the app, which for a type the preview modal does not
     * recognize is the same no-preview download link an unmatched extension already fell
     * back to before this feature existed.
     *
     * @return list<OpeningRule>
     */
    public static function seedRules(): array
    {
        return [
            new OpeningRule('seed-video', 'video', OpeningChoice::validated(OpeningChoiceKind::DefaultApp, browserFallback: OpeningChoiceKind::Preview)->getValue()),
            new OpeningRule('seed-audio', 'audio', OpeningChoice::validated(OpeningChoiceKind::DefaultApp, browserFallback: OpeningChoiceKind::Preview)->getValue()),
            new OpeningRule('seed-image', 'image', OpeningChoice::validated(OpeningChoiceKind::Preview)->getValue()),
            new OpeningRule('seed-subtitle', 'subtitle', OpeningChoice::validated(OpeningChoiceKind::SubtitleManager)->getValue()),
            new OpeningRule(
                OpeningRule::EVERYTHING_ELSE,
                OpeningRule::EVERYTHING_ELSE,
                OpeningChoice::validated(OpeningChoiceKind::Preview)->getValue(),
            ),
        ];
    }

    /**
     * Every rule's extensions, after every rule above it has claimed its own, for the settings
     * page to show. "Everything Else" carries no extension list: it matches whatever nothing
     * above it claimed, which cannot be enumerated. `taken` holds the extensions of this rule's
     * group that a rule above opens, each with that rule's group. `group_exists` is false once the
     * group has been deleted, and the rule then claims nothing.
     *
     * @return list<array{rule: OpeningRule, extensions: list<string>, taken: list<array{extension: string, group: string}>, group_exists: bool}>
     */
    public function resolvedRows(): array
    {
        $rules = $this->getRules();
        $merged = $this->extensionGroupService->getMergedGroups();

        $claimedBy = [];
        $rows = [];
        foreach ($rules as $rule) {
            if ($rule->isEverythingElse()) {
                continue;
            }

            $extensions = [];
            $taken = [];
            foreach ($merged[$rule->group] ?? [] as $extension) {
                // A digit-only extension would come back from an array key as an int.
                $key = '.' . $extension;
                if (isset($claimedBy[$key])) {
                    $taken[] = ['extension' => $extension, 'group' => $claimedBy[$key]];
                    continue;
                }
                $claimedBy[$key] = $rule->group;
                $extensions[] = $extension;
            }
            $rows[] = ['rule' => $rule, 'extensions' => $extensions, 'taken' => $taken, 'group_exists' => isset($merged[$rule->group])];
        }

        $everythingElse = $this->everythingElseRule($rules);
        $rows[] = ['rule' => $everythingElse, 'extensions' => [], 'taken' => [], 'group_exists' => true];

        return $rows;
    }

    /**
     * The rule that decides what opening a file with this extension does: the first rule
     * whose group still claims it after every rule above it, or "Everything Else".
     */
    public function resolveForExtension(string $extension): OpeningRule
    {
        $ext = strtolower(ltrim(trim($extension), '.'));
        $rules = $this->getRules();
        $merged = $this->extensionGroupService->getMergedGroups();

        $claimed = [];
        foreach ($rules as $rule) {
            if ($rule->isEverythingElse()) {
                continue;
            }

            $groupExtensions = $merged[$rule->group] ?? [];
            if (in_array($ext, $groupExtensions, true) && !in_array($ext, $claimed, true)) {
                return $rule;
            }
            $claimed = array_merge($claimed, $groupExtensions);
        }

        return $this->everythingElseRule($rules);
    }

    /** @param list<OpeningRule> $rules */
    private function everythingElseRule(array $rules): OpeningRule
    {
        foreach ($rules as $rule) {
            if ($rule->isEverythingElse()) {
                return $rule;
            }
        }

        // malformedReason() refuses a stored list with none, and the seed always carries one, so
        // this is reached only by a caller that skipped validation. Default App, with no
        // browser fallback, is the oldest behavior: the unknown-type download link.
        return new OpeningRule(
            OpeningRule::EVERYTHING_ELSE,
            OpeningRule::EVERYTHING_ELSE,
            OpeningChoice::validated(OpeningChoiceKind::DefaultApp)->getValue(),
        );
    }

    // -------------------------------------------------------------------------
    // Write
    // -------------------------------------------------------------------------

    /**
     * Replaces the whole rule list. Exactly one "Everything Else" rule must be present and
     * last, and every rule id must be unique, so the settings page can address a row by it. A
     * rule's group must be a real extension group, unless the stored rule of that id already
     * names it, so a rule whose group was deleted never blocks a change to another rule.
     *
     * @param list<OpeningRule> $rules
     * @return Result<null>
     */
    public function saveRules(array $rules): Result
    {
        $reason = $this->malformedReason($rules);
        if ($reason === '') {
            $reason = $this->unknownGroupReason($rules);
        }
        if ($reason !== '') {
            return Result::invalidArgumentFailure($reason);
        }

        $payload = array_map(static fn(OpeningRule $rule): array => $rule->toArray(), $rules);
        /** @var Result<null> $saveResult */
        $saveResult = $this->appSettingsRepository->upsertJson(self::SETTINGS_KEY, $payload);

        if ($saveResult->isSuccess()) {
            $bumpResult = $this->cache->bump(CacheNamespace::OPENING_RULES);
            $this->resultHandler->log($bumpResult, __METHOD__);
        }

        return $saveResult;
    }

    /**
     * The one reason the list has the wrong shape, or ''. The check that a stored list can be
     * read shares it with the check that a list can be saved. A group that does not exist is no
     * reason, because one deleted group would otherwise cost the reader every rule.
     *
     * @param list<OpeningRule> $rules
     */
    private function malformedReason(array $rules): string
    {
        if ($rules === []) {
            return 'At least one rule is required.';
        }

        $ids = [];
        $everythingElseCount = 0;
        $lastIndex = count($rules) - 1;

        foreach ($rules as $index => $rule) {
            if (in_array($rule->id, $ids, true)) {
                return 'Rule ID "' . $rule->id . '" is used twice.';
            }
            $ids[] = $rule->id;

            if ($rule->isEverythingElse()) {
                $everythingElseCount++;
                if ($index !== $lastIndex) {
                    return '"Everything Else" must be the last rule.';
                }
            }
        }

        if ($everythingElseCount !== 1) {
            return 'There must be exactly one "Everything Else" rule.';
        }

        return '';
    }

    /**
     * The first rule that names a group which does not exist, as a reason, or ''. A rule that
     * already named its group when it was stored keeps it.
     *
     * @param list<OpeningRule> $rules
     */
    private function unknownGroupReason(array $rules): string
    {
        $merged = $this->extensionGroupService->getMergedGroups();
        $unknown = array_filter(
            $rules,
            static fn(OpeningRule $rule): bool => !$rule->isEverythingElse() && !isset($merged[$rule->group]),
        );
        if ($unknown === []) {
            return '';
        }

        $stored = [];
        foreach ($this->getRules() as $rule) {
            $stored[$rule->id] = $rule->group;
        }
        foreach ($unknown as $rule) {
            if (($stored[$rule->id] ?? null) !== $rule->group) {
                return 'Group "' . $rule->group . '" does not exist.';
            }
        }

        return '';
    }
}
