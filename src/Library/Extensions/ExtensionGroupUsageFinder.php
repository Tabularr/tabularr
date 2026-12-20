<?php

declare(strict_types=1);

namespace App\Library\Extensions;

use App\Config\Config;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Library\TitleTags\TitleTagFileScope;
use App\Library\TitleTags\TitleTagRuleRepository;

/**
 * What else references an extension group by its `@name`, for a surface that edits a group
 * someone else may depend on.
 *
 * Scoped to the Scanning settings page's four extension fields, the only settings that read
 * an `@name` token through {@see \App\Library\Exclusions\ExtensionListParser}. A task's own
 * options can carry the same token, but nothing today indexes every task instance's stored
 * options by group name, so a task use is not reported here.
 *
 * An Auto Tagging rule's File Extensions name groups as well, and {@see titleTagRulesNaming()}
 * names those rules, so the Scanning page can say which rules a change to a group reaches.
 */
class ExtensionGroupUsageFinder
{
    /** @var array<string, string> Setting key => the field's label on Settings, Scanning, and the section it is in. */
    private const array LABELED_KEYS = [
        'library.exclude.ignore_extensions'    => NameMark::OPEN . 'Exclude Extensions' . NameMark::CLOSE . ' under ' . NameMark::OPEN . 'Indexing Scope' . NameMark::CLOSE,
        'library.exclude.no_enrich_extensions' => NameMark::OPEN . 'Exclude Extensions' . NameMark::CLOSE . ' under ' . NameMark::OPEN . 'MediaInfo and Matching' . NameMark::CLOSE,
        'library.index.only_extensions'        => NameMark::OPEN . 'Only These Extensions' . NameMark::CLOSE . ' under ' . NameMark::OPEN . 'Indexing Scope' . NameMark::CLOSE,
        'library.enrich.only_extensions'       => NameMark::OPEN . 'Only These Extensions' . NameMark::CLOSE . ' under ' . NameMark::OPEN . 'MediaInfo and Matching' . NameMark::CLOSE,
    ];

    public function __construct(
        private readonly Config $config,
        private readonly TitleTagRuleRepository $titleTagRules,
    ) {}

    /** @return list<string> The label of every Scanning field that references "@$groupName". */
    public function describeUsage(string $groupName): array
    {
        $needle = '@' . strtolower(trim($groupName));
        if ($needle === '@') {
            return [];
        }

        $labels = [];
        foreach (self::LABELED_KEYS as $key => $label) {
            $tokens = preg_split('/[\s,;]+/', strtolower(trim($this->config->settingString($key))));
            if ($tokens !== false && in_array($needle, $tokens, true)) {
                $labels[] = $label;
            }
        }

        return $labels;
    }

    /**
     * The name of every Auto Tagging rule whose File Extensions name "@$groupName", in the order
     * the Auto Tagging view lists them.
     *
     * @return Result<list<string>>
     */
    public function titleTagRulesNaming(string $groupName): Result
    {
        $listed = $this->titleTagRules->listRules();
        if ($listed->isFailure()) {
            return $listed;
        }
        $needle = '@' . strtolower(trim($groupName));
        $names = [];
        foreach ($listed->getValue() as $rule) {
            if ($needle !== '@' && in_array($needle, explode(', ', TitleTagFileScope::normalize($rule->fileExtensions)), true)) {
                $names[] = $rule->name;
            }
        }

        return Result::successWithArray($names, NameMark::fromStars('*Auto Tagging* rules that name the group found.'), LogLevel::Debug);
    }
}
