<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Utils\NameMark;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\ExcludedFileCountRepository;
use App\Library\Exclusions\ScanExclusionPolicy;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Extensions\ExtensionGroupDefaults;
use App\Library\Extensions\ExtensionGroupService;
use App\Library\Extensions\ExtensionGroupUsageFinder;
use App\Web\Confirm\ConfirmLines;
use App\Web\Confirm\RetiredFiles;
use App\Web\Http\ApiResponder;
use App\Web\Http\Request;
use App\Web\Http\Response;

/**
 * Says how many indexed files the Indexing Scope fields, or an extension group they name, take
 * out of the library, before the Scanning page saves, deletes, or resets it.
 *
 * The Bulk Delete Guard does not judge an exclusion, so this count is what stops one typed
 * extension from hiding a whole library unseen.
 *
 * An Auto Tagging rule's File Extensions name groups too, so a change to a group that drops an
 * extension, or deletes the group, also names the rules that name it: a rule then looks at fewer
 * files, or, without its group, leaves every title it looks at undecided. A group that only grows
 * asks nothing of the rules.
 *
 * @phpstan-type RulesReached array{group: string, names: list<string>, deleted: bool, sentence: string, lead: string}
 */
final class ExclusionPreviewController
{
    public function __construct(
        private readonly ScanExclusionPolicyFactory  $policyFactory,
        private readonly ExcludedFileCountRepository $excludedFiles,
        private readonly ExtensionGroupService       $extensionGroups,
        private readonly ExtensionGroupUsageFinder   $usageFinder,
        private readonly ResultHandler               $resultHandler,
    ) {}

    /**
     * POST /ui/settings/scanning/exclusion-preview
     *
     * A field the request does not carry keeps its stored value. `confirm` holds the question
     * as `app/confirm` draws it, or null when the save adds no file to those the rules cover.
     * It warns rather than reads as a deletion, because removing the rule brings the files back.
     */
    public function preview(Request $request): Response
    {
        $posted = [];
        foreach (ScanExclusionPolicyFactory::INDEX_RULE_KEYS as $key) {
            if ($request->getInputParam($key) !== null) {
                $posted[$key] = $request->getStringInput($key);
            }
        }

        return $this->answer($this->policyFactory->withIndexRules($posted), 'Save Indexing Scope', 'These rules take ', null);
    }

    /**
     * POST /ui/settings/scanning/extension-group-preview
     *
     * The same answer for an extension group's new list, because the rules name groups.
     */
    public function previewGroup(Request $request): Response
    {
        $name = $request->getStringInput('name');
        $extensions = $request->getStringInput('extensions');
        $rules = $this->rulesReached($this->extensionGroups->mergedGroupsWith($name, $extensions), 'With this list');
        if ($rules instanceof Response) {
            return $rules;
        }

        return $this->answer(
            $this->policyFactory->withExtensionGroup($name, $extensions),
            'Save Extension Group',
            NameMark::fromStars('With this list, the rules under *Indexing Scope* take '),
            $rules,
        );
    }

    /**
     * POST /ui/settings/scanning/extension-group-removal-preview
     *
     * The same answer for Delete and Reset of a group, which ask a question of their own that
     * this one joins.
     */
    public function previewGroupRemoval(Request $request): Response
    {
        $name = $request->getStringInput('name');
        $rules = $this->rulesReached($this->extensionGroups->mergedGroupsWithout($name), 'With the built-in list');
        if ($rules instanceof Response) {
            return $rules;
        }

        return $this->answer(
            $this->policyFactory->withoutExtensionGroup($name),
            '',
            array_key_exists($name, ExtensionGroupDefaults::BUILT_IN_GROUPS)
                ? NameMark::fromStars('With the built-in list, the rules under *Indexing Scope* take ')
                : NameMark::fromStars('Without the group, the rules under *Indexing Scope* take '),
            $rules,
        );
    }

    /** @param RulesReached|null $rules */
    private function answer(ScanExclusionPolicy $proposed, string $title, string $lead, ?array $rules): Response
    {
        $counted = $this->excludedFiles->counts($proposed, $this->policyFactory->current())
            ->log($this->resultHandler, __METHOD__);
        if ($counted->isFailure()) {
            return ApiResponder::error('The files these rules take out of the library could not be counted.', 500, 'exclusion_preview_failed');
        }
        ['excluded' => $excluded, 'added' => $added, 'total' => $total] = $counted->getValue();
        // A question about the files says what the rules lose after it, and a change that takes no
        // file out of the library asks about the rules alone.
        $confirm = match (true) {
            $added >= 1      => self::confirm($excluded, $total, $title, $lead, $rules === null ? '' : ' ' . ucfirst($rules['sentence'])),
            $rules !== null  => self::rulesConfirm($rules, $title),
            default          => null,
        };

        return ApiResponder::ok([
            'excluded' => $excluded,
            'added'    => $added,
            'total'    => $total,
            'confirm'  => $confirm,
        ]);
    }

    /**
     * The Auto Tagging rules a change of groups reaches, with the sentence that says how, or
     * null when the change drops no extension of a group a rule names. Only one group changes,
     * so the first group that loses extensions, or is gone, is the one.
     *
     * @param array<string, list<string>> $after the merged groups once the change is saved
     * @return RulesReached|Response|null
     */
    private function rulesReached(array $after, string $lead): array|Response|null
    {
        foreach ($this->extensionGroups->getMergedGroups() as $group => $extensions) {
            $deleted = !array_key_exists($group, $after);
            $dropped = $deleted ? [] : array_values(array_diff($extensions, $after[$group]));
            if (!$deleted && $dropped === []) {
                continue;
            }
            $named = $this->usageFinder->titleTagRulesNaming($group)->log($this->resultHandler, __METHOD__);
            if ($named->isFailure()) {
                return ApiResponder::error(NameMark::fromStars('The *Auto Tagging* rules that name the group could not be read.'), 500, 'exclusion_preview_failed');
            }
            $names = $named->getValue();
            if ($names === []) {
                return null;
            }

            return [
                'group'    => '@' . $group,
                'names'    => $names,
                'deleted'  => $deleted,
                'sentence' => $deleted
                    ? self::rulesWords($names, '@' . $group) . ' ' . (count($names) === 1
                        ? 'leaves every title it looks at undecided until you change the extensions in its sentence'
                        : 'leave every title they look at undecided until you change the extensions in their sentences')
                        . NameMark::fromStars(' on the *Title Tags* page in *Settings*.')
                    : self::rulesWords($names, '@' . $group) . ' ' . (count($names) === 1 ? 'no longer looks' : 'no longer look')
                        . ' at files with the ' . CountFormatter::noun(count($dropped), 'extension ', 'extensions ') . self::listed($dropped) . '.',
                'lead'     => $deleted ? 'Without the group' : $lead,
            ];
        }

        return null;
    }

    /**
     * "the Auto Tagging rule “A”, which names @video," or the rules, named in full up to three.
     *
     * @param list<string> $names
     */
    private static function rulesWords(array $names, string $group): string
    {
        $quoted = array_map(static fn(string $name): string => '“' . $name . '”', $names);

        return count($names) === 1
            ? NameMark::fromStars('the *Auto Tagging* rule ') . $quoted[0] . ', which names ' . $group . ','
            : NameMark::fromStars('the *Auto Tagging* rules ') . self::listed($quoted) . ', which name ' . $group . ',';
    }

    /** @param list<string> $items */
    private static function listed(array $items): string
    {
        return count($items) <= ListWords::LISTED ? ListWords::joined($items) : ListWords::firstAndMore($items);
    }

    /**
     * The question when no indexed file leaves the library and only the rules are reached.
     *
     * @param RulesReached $rules
     * @return array<string, mixed>
     */
    private static function rulesConfirm(array $rules, string $title): array
    {
        $one = count($rules['names']) === 1;

        return [
            'title'     => $title,
            'message'   => $rules['lead'] . ', ' . $rules['sentence'],
            'detail'    => $rules['deleted']
                ? 'The tags ' . ($one ? 'this rule' : 'these rules') . ' gave stay on their titles while the titles are undecided.'
                : NameMark::fromStars('A rule set to Maintain takes its tag off a title whose files it no longer looks at, at the next *Sync Title Tags* run.'),
            'listLabel' => ($one ? NameMark::fromStars('The *Auto Tagging* rule that names ') : NameMark::fromStars('The *Auto Tagging* rules that name ')) . $rules['group'] . ':',
            'list'      => $rules['names'],
            'variant'   => 'warning',
            'okLabel'   => 'Save',
        ];
    }

    /** @return array<string, mixed> */
    private static function confirm(int $excluded, int $total, string $title, string $lead, string $after): array
    {
        return [
            'title'     => $title,
            'message'   => $lead . ($excluded === $total
                ? ($total === 1 ? 'the only indexed file' : 'all ' . CountFormatter::format($total) . ' indexed files')
                : CountFormatter::format($excluded) . ' of ' . CountFormatter::withNoun($total, 'indexed file', 'indexed files'))
                . ' out of the library at the next scan. The files on disk stay.' . $after,
            'detail'    => 'Titles, file history, and tags stay. Remove the rule and scan the library, and the files come back.',
            'listLabel' => 'What goes away until then:',
            'list'      => ConfirmLines::of(RetiredFiles::cases()),
            'variant'   => 'warning',
            'okLabel'   => 'Save',
        ];
    }
}
