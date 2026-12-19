<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Utils\NameMark;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Library\TitleTags\Models\TitleTagRule;
use App\Library\TitleTags\TitleTagFileScope;
use App\Library\TitleTags\TitleTagRuleService;
use App\Library\TitleTags\TitleTagStarterCopies;
use App\Web\Repositories\StarterRuleRepository;
use Override;

/**
 * Gives an Auto Tagging rule in an imported rules file that is still an unchanged copy of an earlier form
 * of a starter rule the starter's present conditions, modes, file extensions, and description, because a
 * file can come from an installation whose copies had not yet taken them.
 *
 * A rule is unchanged when its conditions, its Assignment Mode, and its file match mode equal an earlier
 * form's and its file extensions are that form's, empty for a form that looked at every file, with the
 * conditions compared as {@see TitleTagRuleService::normalizeConditions()} stores them and without the
 * ids the rule dialog gives each condition. Its description must be that form's too, or empty, because a
 * copy saved before Tabularr kept a rule's description has none, and then the rule must still carry the
 * starter's name, with or without the number a second copy takes. A rule is compared only with the forms
 * retired after the version the file names, because the copies of the forms retired by then had taken
 * the present form in the installation that wrote it.
 *
 * The saved copies of this installation follow their starter through {@see StarterRuleCopyFollow}, so
 * every copy here holds a form no earlier than {@see VERSION}, which a file this installation writes names.
 */
final readonly class StarterRuleCopyUpgrade implements TitleTagStarterCopies
{
    /** The version of {@see RetiredStarterRuleForms} whose forms the copies of this installation hold. */
    public const int VERSION = 4;

    public function __construct(
        private StarterRuleRepository $starters,
        private ResultHandler $resultHandler,
        private LoggerInterface $logger,
    ) {}

    #[Override]
    public function upgradedVersion(): Result
    {
        return Result::successWithInt(self::VERSION, 'The starter rule copies version was read.', LogLevel::Debug);
    }

    /**
     * The starter's present form for an imported rule that is an unchanged copy of one of its
     * forms retired after `$upgradedVersion`, as the class docblock says.
     */
    #[Override]
    public function presentFormOf(string $name, array $config, int $upgradedVersion): Result
    {
        $json = Json::encodeValue($config);
        if ($json === null) {
            return Result::success('The rule\'s settings are no starter copy.', LogLevel::Debug);
        }
        $rule = TitleTagRule::fromRow(['name' => $name, 'config_json' => $json])->log($this->resultHandler, __METHOD__);
        if ($rule->isFailure()) {
            return $rule;
        }
        $id = self::copiedStarterId($rule->getValue(), $upgradedVersion);
        if ($id === null) {
            return Result::success('The rule is no unchanged starter copy.', LogLevel::Debug);
        }
        $found = $this->starters->find($id)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return $found;
        }
        $starter = $found->getValue();
        if ($starter === null) {
            return Result::success('The starter rule is no longer shipped.', LogLevel::Debug);
        }
        $this->logger->info(sprintf(
            NameMark::fromStars('The *Auto Tagging* rule "%s" in the imported file was an unchanged copy of an earlier form of the starter rule "%s", so it arrives with the starter\'s present conditions, file extensions, and description.'),
            LogText::name($name),
            LogText::name($starter['name']),
        ), LogCategory::forClass(self::class));
        $description = $starter['description'];

        return Result::successWithArray([
            'assignment_mode' => $starter['assignment_mode'],
            'file_match_mode' => $starter['file_match_mode'],
            'file_extensions' => TitleTagFileScope::normalize($starter['file_extensions']),
            'conditions' => TitleTagRuleService::normalizeConditions($starter['conditions']),
        ] + ($description === '' ? [] : ['description' => $description]), 'The starter\'s present form was read.', LogLevel::Debug);
    }

    /**
     * The id of the starter the rule is still an unchanged copy of, counting only the forms
     * retired after `$installed`, or null.
     */
    private static function copiedStarterId(TitleTagRule $rule, int $installed): ?string
    {
        foreach (RetiredStarterRuleForms::forms() as $id => $forms) {
            foreach ($forms as $form) {
                if ($form['retired_in'] > $installed && self::isCopyOf($rule, $form)) {
                    return $id;
                }
            }
        }

        return null;
    }

    /**
     * Whether the rule is still exactly the form, as the class docblock says.
     *
     * @param array{name: string, description: string, assignment_mode: string, file_match_mode: string, file_extensions?: string, conditions: list<array<string, mixed>>} $form
     */
    private static function isCopyOf(TitleTagRule $rule, array $form): bool
    {
        if ($rule->assignmentMode !== $form['assignment_mode'] || $rule->fileMatchMode !== $form['file_match_mode']
            || $rule->fileExtensions !== TitleTagFileScope::normalize($form['file_extensions'] ?? TitleTagFileScope::EVERY_FILE)
            || self::comparable($rule->conditions) !== self::comparable($form['conditions'])) {
            return false;
        }
        $description = trim($rule->description);
        if ($description === $form['description']) {
            return true;
        }

        return $description === '' && preg_match('/^' . preg_quote($form['name'], '/') . '( \d+)?$/', trim($rule->name)) === 1;
    }

    /**
     * The conditions as they are stored, without the ids the rule dialog gives them.
     *
     * @param array<int|string, mixed> $conditions
     * @return list<array<string, mixed>>
     */
    private static function comparable(array $conditions): array
    {
        return array_map(static function (array $condition): array {
            unset($condition['id']);

            return $condition;
        }, TitleTagRuleService::normalizeConditions($conditions));
    }
}
