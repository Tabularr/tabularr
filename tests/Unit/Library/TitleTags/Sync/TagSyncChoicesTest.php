<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Sync;

use App\Config\SettingsRegistry;
use App\Library\TitleTags\Sync\TagSyncChoices;
use PHPUnit\Framework\TestCase;

/** The preview's staged choices as a form posts them. */
final class TagSyncChoicesTest extends TestCase
{
    public function testAPostedFormParsesIntoOneChoicePerRemoteKeyIgnoringCase(): void
    {
        $parsed = TagSyncChoices::fromArray([
            'a1' => ['key' => 'Kids', 'label' => '  Children  '],
            'b2' => ['key' => '7', 'link' => '42'],
            'c3' => ['key' => '8', 'import' => '1', 'label' => 'Mark'],
            'd4' => ['key' => '9', 'import' => '0', 'label' => '', 'link' => ''],
        ]);

        self::assertTrue($parsed->isSuccess(), $parsed->getMessage());
        $choices = $parsed->getValue();
        self::assertSame('Children', $choices->for('kids')?->label);
        self::assertSame('Kids', $choices->for('KIDS')?->remoteKey);
        $seven = $choices->for('7');
        self::assertNotNull($seven);
        self::assertSame(42, $seven->tagId);
        self::assertNull($seven->label);
        $eight = $choices->for('8');
        self::assertNotNull($eight);
        self::assertTrue($eight->import);
        self::assertSame('Mark', $eight->label);
        self::assertNull($choices->for('9'), 'a row with nothing chosen is dropped');
        self::assertCount(3, $choices->all());
        self::assertNull($choices->without('Kids')->for('kids'));
        self::assertCount(3, $choices->all(), 'without() leaves the original alone');
    }

    public function testNothingPostedIsNoChoice(): void
    {
        foreach ([null, '', []] as $input) {
            $parsed = TagSyncChoices::fromArray($input);
            self::assertTrue($parsed->isSuccess());
            self::assertTrue($parsed->getValue()->isEmpty());
        }
        self::assertTrue(TagSyncChoices::none()->isEmpty());
    }

    public function testAChoiceThatCannotApplyIsRefused(): void
    {
        $refused = [
            'not a list' => 'choices',
            'no key' => [['label' => 'Kids']],
            'both' => [['key' => '1', 'label' => 'Kids', 'link' => '3']],
            'control' => [['key' => '1', 'label' => "Kid\x07s"]],
            'long' => [['key' => '1', 'label' => str_repeat('k', SettingsRegistry::TITLE_TAG_LABEL_MAX_LENGTH + 1)]],
        ];
        foreach ($refused as $case => $input) {
            self::assertTrue(TagSyncChoices::fromArray($input)->isFailure(), $case);
        }
    }

    /** Unicode choices preserve valid labels and expose a numeric list to preview callers. */
    public function testUnicodeChoicesKeepBoundaryLabelsAndTrimKeys(): void
    {
        $label = str_repeat('é', 80);
        $parsed = TagSyncChoices::fromArray([
            ['key' => '  ÉTÉ  ', 'label' => $label],
            ['key' => 'ÉCOLE', 'import' => true],
        ]);
        self::assertTrue($parsed->isSuccess(), $parsed->getMessage());
        $choices = $parsed->getValue();
        self::assertSame($label, $choices->for('été')?->label);
        self::assertSame('ÉTÉ', $choices->for('Été')?->remoteKey);
        self::assertSame([0, 1], array_keys($choices->all()));
        self::assertSame('ÉCOLE', $choices->all()[1]->remoteKey);
        self::assertNull($choices->without('ÉCOLE')->for('ÉCOLE'));
        self::assertNotNull($choices->for('école'));
        self::assertSame(TagSyncChoices::formKey('été'), TagSyncChoices::formKey('ÉTÉ'));
    }

    /** Empty choices do not hide later choices and malformed link ids do not select a tag. */
    public function testDroppedRowsDoNotStopLaterChoicesAndInvalidIdsRemainUnselected(): void
    {
        $parsed = TagSyncChoices::fromArray([
            ['key' => 'empty'],
            ['key' => 'zero', 'link' => 0, 'import' => true],
            ['key' => 'negative', 'link' => -1, 'import' => true],
            ['key' => 'text', 'link' => 'invalid', 'import' => true],
            ['key' => 'fraction', 'link' => 1.5, 'import' => true],
        ]);
        self::assertTrue($parsed->isSuccess(), $parsed->getMessage());
        $choices = $parsed->getValue();
        self::assertNull($choices->for('empty'));
        self::assertCount(4, $choices->all());
        foreach (['zero', 'negative', 'text', 'fraction'] as $key) {
            $choice = $choices->for($key);
            self::assertNotNull($choice);
            self::assertNull($choice->tagId);
            self::assertTrue($choice->import);
        }
    }

    public function testTheFormKeyIsStableAcrossCaseAndSafeForAFieldName(): void
    {
        self::assertSame(TagSyncChoices::formKey('Kids [4K]'), TagSyncChoices::formKey('kids [4k]'));
        self::assertMatchesRegularExpression('/^[0-9a-f]{12}$/', TagSyncChoices::formKey('Kids [4K]'));
        self::assertNotSame(TagSyncChoices::formKey('1'), TagSyncChoices::formKey('2'));
    }
}
