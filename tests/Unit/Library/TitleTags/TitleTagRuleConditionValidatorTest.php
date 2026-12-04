<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Library\TitleTags\TitleTagRuleConditionValidator;
use App\MediaTable\Presets\FilterValueChoices;
use PHPUnit\Framework\TestCase;

final class TitleTagRuleConditionValidatorTest extends TestCase
{
    private TitleTagRuleConditionValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new TitleTagRuleConditionValidator();
    }

    public function testRejectsInvalidFieldAndNamesOffendingRowFieldAndOperator(): void
    {
        $result = $this->validator->validate([
            ['source' => '', 'field' => '', 'operator' => 'eq'],
            ['source' => 'title', 'field' => 'not_a_field', 'operator' => 'eq'],
        ]);

        self::assertTrue($result->isFailure());
        self::assertSame(
            'Condition row 2 has invalid field "title.not_a_field" for operator "eq".',
            $result->getMessage(),
        );
    }

    public function testRejectsOperatorNotDeclaredForValidField(): void
    {
        $result = $this->validator->validate([
            ['source' => 'file', 'field' => 'file_size', 'operator' => 'contains'],
        ]);

        self::assertTrue($result->isFailure());
        self::assertSame(
            'Condition row 1 field "file.file_size" does not allow operator "contains".',
            $result->getMessage(),
        );
    }

    public function testValidConditionsPassThroughUntouched(): void
    {
        $conditions = [
            'draft' => ['source' => '', 'field' => '', 'operator' => 'eq'],
            7 => [
                'id' => 'rule_7',
                'source' => 'title',
                'field' => 'kind',
                'operator' => 'eq',
                'values' => ['movie'],
                'connector' => 'or',
                'enabled' => false,
            ],
        ];

        $result = $this->validator->validate($conditions);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($conditions, $result->getValue());
    }

    /**
     * Each worked example of the manual's Auto Tagging section is a rule the dialog saves, with
     * the column, operator, and value the manual shows.
     *
     * @return iterable<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function manualExamples(): iterable
    {
        yield 'Remux by file name' => ['file', 'filename', 'contains', 'remux'];
        yield 'Dolby Vision from the video track' => ['video', 'hdr_format', 'contains', 'Dolby Vision'];
        yield 'No English subtitles' => ['text', 'language', 'eq', 'en'];
        yield 'A wrong Plex episode match' => ['plex_entry', 'shown_episode', 'eq', 'another'];
        yield 'A season with missing episodes' => ['calc_volume', 'missing_entry_count', 'gt', '0'];
        yield 'A tag that follows a Sonarr tag' => ['mediamanager_title', 'tags', 'eq', 'anime'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('manualExamples')]
    public function testEachManualExampleSaves(string $source, string $field, string $operator, string $value): void
    {
        $here = new FilterValueChoices(static fn(): array => [], []);
        $condition = ['source' => $source, 'field' => $field, 'operator' => $operator, 'values' => [$value], 'connector' => 'and', 'enabled' => true];

        $saved = $this->validator->validateForSave([$condition], $here);

        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        self::assertTrue($this->validator->validateStored([$condition])->isSuccess());
    }

    /** A save takes complete conditions with values their fields read, and leaves out its blank rows. */
    public function testASaveRefusesAConditionWithNoValueOrOneItsFieldCannotRead(): void
    {
        $here = new FilterValueChoices(static fn(): array => ['video' => ['mkv']], ['movies' => 1]);
        $good = ['source' => 'title', 'field' => 'kind', 'operator' => 'eq', 'values' => ['movie']];
        $blank = ['source' => '', 'field' => '', 'operator' => 'eq', 'values' => [], 'connector' => 'or'];
        $message = fn(mixed ...$conditions): string => $this->validator->validateForSave($conditions, $here)->getMessage();
        self::assertSame([$blank, $good], $this->validator->validateForSave([$blank, $good], $here)->getValue());
        self::assertTrue($this->validator->validateForSave([['operator' => 'is_not_null', 'values' => []] + $good, ['source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => [' ']]], $here)->isSuccess());

        self::assertSame('Condition row 2 field "title.kind" has no value.', $message($blank, ['values' => []] + $good));
        self::assertSame('Condition row 1 field "title.kind" has no value.', $message(['values' => [], 'enabled' => false] + $good));
        self::assertSame('Condition row 1 field "file.file_size" cannot read its value, because “garbage” is not a size.', $message(['source' => ' file ', 'field' => 'file_size', 'values' => ['garbage']] + $good));
        self::assertSame('Condition row 1 field "file.file_mtime" cannot read its value, because “1080p” is not a date.', $message(['source' => 'file', 'field' => 'file_mtime', 'operator' => 'gt', 'values' => ['1080p']] + $good));
        self::assertSame('Condition row 1 field "file.file_extension" cannot read its value, because “@nope” is not an extension group.', $message(['source' => 'file', 'field' => 'file_extension', 'values' => ['@nope']] + $good));
        self::assertSame('Condition row 1 field "file.library_id" cannot read its value, because “Gone” is not a library.', $message(['source' => 'file', 'field' => 'library_id', 'values' => ['Gone']] + $good));
        self::assertSame('Condition row 2 is not complete.', $message($good, ['field' => ''] + $good));
        self::assertSame('Condition row 1 is not complete.', $message('junk', $good));
        self::assertSame('Condition row 1 compares two fields, which only a filter can do.', $message(['compare_to' => ['source' => 'title', 'field' => 'kind'], 'values' => []] + $good));

        // A file's names can be of what is not here yet. Its values are checked as a save's.
        self::assertTrue($this->validator->validateStored([['source' => 'file', 'field' => 'file_extension', 'values' => ['@nope']] + $good])->isSuccess());
        self::assertSame('Condition row 1 field "title.kind" has no value.', $this->validator->validateStored([['values' => []] + $good])->getMessage());
        // A condition somebody is still building can be previewed.
        self::assertTrue($this->validator->validate([['values' => []] + $good])->isSuccess());
    }

    public function testAStoredRuleNeedsAtLeastOneConditionAndEveryOneComplete(): void
    {
        $good = ['source' => 'title', 'field' => 'kind', 'operator' => 'eq', 'values' => ['movie']];

        self::assertTrue($this->validator->validateStored([$good])->isSuccess());
        self::assertTrue($this->validator->validateStored([[...$good, 'enabled' => false]])->isSuccess(), 'a disabled condition is readable');
        foreach ([null, 'text', [], [null], [$good, []], [[...$good, 'operator' => ' ']], [[...$good, 'values' => [[]]]]] as $conditions) {
            self::assertTrue($this->validator->validateStored($conditions)->isInvalidArgumentFailure());
        }
    }

    public function testWhitespaceIsAcceptedAndIncompleteDraftsArePreserved(): void
    {
        $conditions = [null, ['source' => 'file', 'field' => ''], ['source' => '', 'field' => 'file_size'],
            ['source' => ' file ', 'field' => ' file_size ', 'operator' => ' gt ', 'values' => ['1']]];
        $result = $this->validator->validate($conditions);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($conditions, $result->getValue());
    }
}
