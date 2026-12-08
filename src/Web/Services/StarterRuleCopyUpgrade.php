<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\AppSettingsRepository;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Models\TitleTagRule;
use App\Library\TitleTags\TitleTagFileScope;
use App\Library\TitleTags\TitleTagRuleRepository;
use App\Library\TitleTags\TitleTagRuleService;
use App\Library\TitleTags\TitleTagStarterCopies;
use App\Web\Repositories\StarterRuleRepository;
use Override;

/**
 * Gives an Auto Tagging rule that is still an unchanged copy of an earlier form of a starter rule
 * the starter's present conditions, modes, file extensions, and description, once for each
 * {@see VERSION}.
 *
 * A copy is unchanged when its conditions, its Assignment Mode, and its file match mode equal an
 * earlier form's and its file extensions are that form's, empty for a form that looked at every
 * file, with the conditions compared as {@see TitleTagRuleService::normalizeConditions()} stores
 * them and without the ids the rule dialog gives each condition. Its description must be that form's too,
 * which a person cannot edit, or empty, because a copy saved before Tabularr kept a rule's
 * description has none, and then the copy must still carry the starter's name, with or without
 * the number a second copy takes, so that a person's own rule that happens to read the same is
 * left alone. Any other rule is one a person made or changed, and it stays as they made it. The
 * name, the On switch, and the output tags are never changed, and a rule that is on reconciles
 * again so that its tags follow the new conditions.
 *
 * The web worker's first boot runs it. The setting {@see SETTING_KEY} holds the version an install
 * has upgraded to, and the first worker to raise it does the work, so a later boot, a second
 * worker, and a copy a person sets back to an earlier form by hand are left alone. When a read or
 * a write of the upgrade fails, the worker sets the version back to the one the install had, 0
 * for an install that had none, so the next boot tries again, and a copy written before the
 * failure is then the present form, which no later boot changes. A rule is
 * compared only with the forms retired after the version the install had reached, because the
 * copies of the forms retired by then were upgraded when the install reached it, so a rule that
 * reads as one of them is one a person changed, such as a version 2 copy whose File Extensions a
 * person emptied so that it looks at every file.
 */
final readonly class StarterRuleCopyUpgrade implements TitleTagStarterCopies
{
    /** The version of {@see RetiredStarterRuleForms} an install upgrades its copies to. */
    public const int VERSION = 4;

    /** The version an install has upgraded its copies to, 0 before the first. */
    public const string SETTING_KEY = 'title_tags.starter_copies_version';

    public function __construct(
        private AppSettingsRepository $appSettings,
        private TitleTagRuleRepository $rules,
        private StarterRuleRepository $starters,
        private MediaWriteTransaction $transaction,
        private ResultHandler $resultHandler,
        private LoggerInterface $logger,
    ) {}

    /**
     * Upgrades the unchanged copies when this install has not reached {@see VERSION}, and does
     * nothing otherwise.
     *
     * @return Result<int> The number of rules upgraded.
     */
    public function upgradeIfPending(): Result
    {
        $stored = $this->appSettings->getByKey(self::SETTING_KEY)->log($this->resultHandler, __METHOD__);
        if ($stored->isFailure()) {
            return $stored;
        }
        $row = $stored->getValue();
        $version = array_key_exists('value', $row) ? Cast::toInt($row['value']) : 0;
        if ($version >= self::VERSION) {
            return Result::successWithInt(0, 'The starter rule copies are up to date.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // Several workers boot together, and only the one whose write raises the version
        // upgrades, so no copy is written twice.
        $claim = $this->appSettings->compareAndSetString(self::SETTING_KEY, array_key_exists('value', $row) ? (string) $version : '', (string) self::VERSION)
            ->log($this->resultHandler, __METHOD__);
        if ($claim->isFailure() || $claim->getValue() !== true) {
            return Result::successWithInt(0, 'Another process upgrades the starter rule copies.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $upgraded = $this->upgrade($version);
        if ($upgraded->isFailure()) {
            // The version goes back only from the one this worker wrote, so a version another
            // process raised since stays.
            $this->appSettings->compareAndSetString(self::SETTING_KEY, (string) self::VERSION, (string) $version)->log($this->resultHandler, __METHOD__);
        }

        return $upgraded;
    }

    /**
     * Upgrades the unchanged copies of the forms retired after the version the install had
     * reached. A copy whose write fails does not stop the others, and the answer is then a
     * failure, so the version goes back and the next boot writes that copy.
     *
     * @return Result<int>
     */
    private function upgrade(int $installed): Result
    {
        $listed = $this->rules->listRules()->log($this->resultHandler, __METHOD__);
        if ($listed->isFailure()) {
            return $listed;
        }
        $upgraded = 0;
        $failed = 0;
        foreach ($listed->getValue() as $rule) {
            $id = self::copiedStarterId($rule, $installed);
            if ($id === null) {
                continue;
            }
            $found = $this->starters->find($id)->log($this->resultHandler, __METHOD__);
            if ($found->isFailure()) {
                return $found;
            }
            $starter = $found->getValue();
            if ($starter !== null) {
                $this->write($rule, $starter) ? $upgraded++ : $failed++;
            }
        }
        if ($failed > 0) {
            return Result::databaseFailure(sprintf(
                '%d of the starter rule copies could not be upgraded, so the next start of Tabularr tries again.',
                $failed,
            ))->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt($upgraded, 'Starter rule copies upgraded.', $upgraded > 0 ? LogLevel::Info : LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    #[Override]
    public function upgradedVersion(): Result
    {
        $stored = $this->appSettings->getByKey(self::SETTING_KEY)->log($this->resultHandler, __METHOD__);
        if ($stored->isFailure()) {
            return $stored;
        }
        $row = $stored->getValue();

        return Result::successWithInt(
            array_key_exists('value', $row) ? Cast::toInt($row['value']) : 0,
            'The starter rule copies version was read.',
            LogLevel::Debug,
        );
    }

    /**
     * The starter's present form for an imported rule that is an unchanged copy of one of its
     * forms retired after `$upgradedVersion`, compared as {@see upgrade()} compares a rule here,
     * because a file can come from an installation that had not reached this one's version yet.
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
            'The Auto Tagging rule "%s" in the imported file was an unchanged copy of an earlier form of the starter rule "%s", so it arrives with the starter\'s present conditions, file extensions, and description.',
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

    /**
     * Writes the starter's present form over a copy of an earlier one, and queues a reconcile of
     * a rule that is on, in one transaction.
     *
     * @param array{name: string, description: string, assignment_mode: string, file_match_mode: string, file_extensions: string, conditions: list<array<string, mixed>>} $starter
     */
    private function write(TitleTagRule $rule, array $starter): bool
    {
        $outcome = $this->transaction->run(function () use ($rule, $starter): Result {
            $saved = $this->rules->saveRow(
                $rule->id,
                $rule->name,
                TitleTagRuleService::normalizedName($rule->name),
                $rule->enabled,
                $starter['assignment_mode'],
                $starter['file_match_mode'],
                TitleTagFileScope::normalize($starter['file_extensions']),
                TitleTagRuleService::normalizeConditions($starter['conditions']),
                $starter['description'],
            );
            if ($saved->isFailure() || !$rule->enabled) {
                return $saved;
            }

            return $this->rules->queueFullReconcile($rule->id);
        });
        if (!$outcome instanceof Result || $outcome->log($this->resultHandler, __METHOD__)->isFailure()) {
            return false;
        }
        $this->logger->info(sprintf(
            'The Auto Tagging rule "%s" was an unchanged copy of the starter rule "%s", so it now has the starter\'s present conditions, file extensions, and description.',
            LogText::name($rule->name),
            LogText::name($starter['name']),
        ), LogCategory::forClass(self::class));

        return true;
    }
}
