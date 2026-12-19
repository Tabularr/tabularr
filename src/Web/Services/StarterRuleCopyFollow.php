<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Utils\NameMark;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\TitleTagFileScope;
use App\Library\TitleTags\TitleTagRuleRepository;
use App\Library\TitleTags\TitleTagRuleService;
use App\MediaTable\Presets\TemplateRecord;
use App\Web\Repositories\StarterRuleRepository;

/**
 * Gives each Auto Tagging rule that is an unchanged copy of a starter rule the starter's present
 * conditions, modes, file extensions, and description, when a newer Tabularr ships a different starter, so
 * that a fix of a starter is a change of its file and nothing else.
 *
 * A copy keeps a {@see TemplateRecord} in its `template_json` column: a starter a person adds, or saves
 * unchanged from Start From in the rule dialog, gets it from {@see noteCopy()}, and a copy an earlier
 * version saved from the schema step that recognized it. The first web boot of each worker compares the
 * record with the starter. A copy whose name and settings are still what was saved follows its starter,
 * and keeps its On switch and its output tags, and a copy that is on reconciles again so that its tags
 * follow the new conditions. It takes the starter's present name while it has the name the starter had, as
 * a copy of a column template does, unless another rule has the present one. The record names the starter by
 * the ID its file gives it, which stays when a later version renames the starter, so a copy follows its
 * starter through a rename. A copy a person changed in any way, its name included, is their own
 * for good, because the save of a change clears its record, and so is one whose starter this version no
 * longer ships. Turning a copy on or off is no change of the copy.
 *
 * @phpstan-import-type StarterRule from StarterRuleRepository
 */
final readonly class StarterRuleCopyFollow
{
    public function __construct(
        private TitleTagRuleRepository $rules,
        private StarterRuleRepository $starters,
        private MediaWriteTransaction $transaction,
        private ResultHandler $resultHandler,
        private LoggerInterface $logger,
    ) {}

    /**
     * Gives a rule saved just now from a starter its record when the save left it as the starter is, with
     * the starter's name or that name with the number a second copy takes. A rule saved with a change is
     * the person's own from the start and keeps none.
     *
     * @return Result<bool> Whether the rule keeps a record.
     */
    public function noteCopy(string $starterId, int $ruleId): Result
    {
        $found = $this->starters->find($starterId)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return $found;
        }
        $starter = $found->getValue();
        $stored = $this->rules->storedCopy($ruleId)->log($this->resultHandler, __METHOD__);
        if ($stored->isFailure()) {
            return $stored;
        }
        $copy = $stored->getValue();
        $config = $copy['config'];
        if ($starter === null || !self::holds($config, $starter) || preg_match('/^' . preg_quote($starter['name'], '/') . '( \d+)?$/Du', $copy['name']) !== 1) {
            return Result::successWithBool(false, 'The rule ' . $ruleId . ' is no unchanged copy of the starter ' . $starterId . '.', LogLevel::Debug);
        }
        $record = new TemplateRecord($starterId, self::fingerprintOf($starter), self::savedFingerprint($copy), $starter['name']);
        $noted = $this->rules->noteTemplateRecord($ruleId, $record->json())->log($this->resultHandler, __METHOD__);

        return $noted->isFailure()
            ? $noted
            : Result::successWithBool(true, 'The rule ' . $ruleId . ' follows the starter ' . $starterId . '.', LogLevel::Debug);
    }

    /**
     * Brings every unchanged copy of a starter rule up to its starter.
     *
     * @return Result<int> How many copies followed their starter.
     */
    public function follow(): Result
    {
        $listed = $this->rules->templateCopies()->log($this->resultHandler, __METHOD__);
        if ($listed->isFailure()) {
            return $listed;
        }
        $followed = 0;
        foreach ($listed->getValue() as $ruleId => $templateJson) {
            $record = TemplateRecord::fromJson($templateJson);
            if ($record === null || !$this->starterChanged($record)) {
                continue;
            }
            $one = $this->transaction->run(fn(): Result => $this->followOne($ruleId));
            if ($one instanceof Result && $one->log($this->resultHandler, __METHOD__)->isSuccess() && $one->getValue() === true) {
                $followed++;
            }
        }

        return Result::successWithInt($followed, CountFormatter::withNoun($followed, 'copy', 'copies') . ' of starter rules followed their starter.', $followed === 0 ? LogLevel::Debug : LogLevel::Info)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The fingerprint of a starter as a copy records it: its modes, file extensions, conditions, and
     * description as the rule dialog stores them, without the IDs the dialog gives each condition, and its
     * name.
     *
     * @param StarterRule $starter
     */
    public static function fingerprintOf(array $starter): string
    {
        return TemplateRecord::fingerprintOf([
            'assignment_mode' => $starter['assignment_mode'],
            'file_match_mode' => $starter['file_match_mode'],
            'file_extensions' => TitleTagFileScope::normalize($starter['file_extensions']),
            'conditions'      => self::withoutIds(TitleTagRuleService::normalizeConditions($starter['conditions'])),
        ], $starter['description'], $starter['name']);
    }

    /**
     * Whether the starter of a copy holds a form other than the one the copy's record names, so that only
     * such a copy is read again in a write transaction, and a start at which no starter changed writes
     * nothing. A starter that is no longer shipped, or that cannot be read, has no other form.
     */
    private function starterChanged(TemplateRecord $record): bool
    {
        $found = $this->starters->find($record->template)->log($this->resultHandler, __METHOD__);
        $starter = $found->isSuccess() ? $found->getValue() : null;

        return $starter !== null && self::fingerprintOf($starter) !== $record->templateFingerprint;
    }

    /**
     * Whether the copy took its starter's present form, read and written inside one write transaction as
     * {@see \App\Web\Services\TrackEditor\TrackTemplateCopyFollow} does.
     *
     * @return Result<bool>
     */
    private function followOne(int $ruleId): Result
    {
        $stored = $this->rules->storedCopy($ruleId);
        if ($stored->isFailure()) {
            return $stored;
        }
        $copy = $stored->getValue();
        $record = TemplateRecord::fromJson($copy['template_json']);
        if ($record === null) {
            return Result::successWithBool(false, 'The rule ' . $ruleId . ' keeps no record of a starter.', LogLevel::Debug);
        }
        $found = $this->starters->find($record->template);
        if ($found->isFailure()) {
            return $found;
        }
        $starter = $found->getValue();
        if ($starter === null || self::fingerprintOf($starter) === $record->templateFingerprint) {
            return Result::successWithBool(false, 'The starter of rule ' . $ruleId . ' is as it was saved, or no longer shipped.', LogLevel::Debug);
        }
        if (self::savedFingerprint($copy) !== $record->savedFingerprint) {
            return Result::successWithBool(false, 'Rule ' . $ruleId . ' was changed, so it is the person\'s own.', LogLevel::Debug);
        }
        $name = $this->nameOf($ruleId, $copy['name'], $starter['name'], $record);
        if ($name->isFailure()) {
            return $name;
        }
        $saved = $this->rules->saveRow(
            $ruleId,
            $name->getValue(),
            TitleTagRuleService::normalizedName($name->getValue()),
            $copy['enabled'],
            $starter['assignment_mode'],
            $starter['file_match_mode'],
            TitleTagFileScope::normalize($starter['file_extensions']),
            TitleTagRuleService::normalizeConditions($starter['conditions']),
            $starter['description'],
        );
        if ($saved->isFailure()) {
            return $saved;
        }
        if ($copy['enabled']) {
            $queued = $this->rules->queueFullReconcile($ruleId);
            if ($queued->isFailure()) {
                return $queued;
            }
        }
        $now = $this->rules->storedCopy($ruleId);
        if ($now->isFailure()) {
            return $now;
        }
        // A rule that kept the starter's earlier name, because another rule has the present one, still has the
        // name the starter had, so it takes the present name at a later change once it is free.
        $templateName = $name->getValue() === $starter['name'] ? $starter['name'] : $record->templateName;
        $noted = $this->rules->noteTemplateRecord($ruleId, new TemplateRecord($record->template, self::fingerprintOf($starter), self::savedFingerprint($now->getValue()), $templateName)->json());
        if ($noted->isFailure()) {
            return $noted;
        }
        $this->logger->info(sprintf(
            NameMark::fromStars('The *Auto Tagging* rule "%s" was an unchanged copy of the starter rule "%s", so it now has the starter\'s present conditions, file extensions, and description%s.'),
            LogText::name($copy['name']),
            LogText::name($starter['name']),
            $name->getValue() === $copy['name'] ? '' : ', and its present name',
        ), LogCategory::forClass(self::class));

        return Result::successWithBool(true, 'Rule ' . $ruleId . ' follows its starter ' . $record->template . '.', LogLevel::Debug);
    }

    /**
     * The name a following rule takes: the starter's present name while the rule has the name the starter had
     * and no other rule has the present one, and else the name it has, as a copy of a column template does.
     *
     * @return Result<string>
     */
    private function nameOf(int $ruleId, string $current, string $starterName, TemplateRecord $record): Result
    {
        if ($starterName === '' || $starterName === $current || $current !== $record->templateName) {
            return Result::successWithString($current, 'The rule keeps its name.', LogLevel::Debug);
        }
        $taken = $this->rules->isNameTakenByAnother(TitleTagRuleService::normalizedName($starterName), $ruleId);
        if ($taken->isFailure()) {
            return $taken;
        }

        return Result::successWithString($taken->getValue() ? $current : $starterName, 'The name of the rule was chosen.', LogLevel::Debug);
    }

    /**
     * Whether a rule's settings are the starter's, its description that of the starter or none.
     *
     * @param array<array-key, mixed> $config
     * @param StarterRule $starter
     */
    private static function holds(array $config, array $starter): bool
    {
        $conditions = is_array($config['conditions'] ?? null) ? self::withoutIds($config['conditions']) : null;
        $description = trim(is_string($config['description'] ?? null) ? $config['description'] : '');

        return ($config['assignment_mode'] ?? null) === $starter['assignment_mode']
            && ($config['file_match_mode'] ?? null) === $starter['file_match_mode']
            && ($config['file_extensions'] ?? TitleTagFileScope::EVERY_FILE) === TitleTagFileScope::normalize($starter['file_extensions'])
            && $conditions === self::withoutIds(TitleTagRuleService::normalizeConditions($starter['conditions']))
            && ($description === '' || $description === $starter['description']);
    }

    /** @param array{template_json: string, name: string, enabled: bool, config: array<array-key, mixed>} $copy */
    private static function savedFingerprint(array $copy): string
    {
        return TemplateRecord::fingerprintOf($copy['config'], '', $copy['name']);
    }

    /**
     * Settings with their keys in order and every `id` left out, which the rule dialog gives each condition.
     *
     * @param array<array-key, mixed> $value
     * @return array<array-key, mixed>
     */
    private static function withoutIds(array $value): array
    {
        unset($value['id']);
        if (!array_is_list($value)) {
            ksort($value);
        }

        return array_map(static fn(mixed $part): mixed => is_array($part) ? self::withoutIds($part) : $part, $value);
    }
}
