<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use App\Core\Utils\LanguageUtils;
use App\Library\Rename\RenameEdit;
use App\Library\Rename\RenameEditEngine;
use App\Library\Rename\RenameEditList;
use App\Library\Rename\RenameRuleEngine;
use App\Library\Rename\SubtitleRenamePolicy;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The direct edit replay, pinned by the vectors `tests/js/rename-edits.test.js` also runs.
 */
final class RenameEditEngineTest extends TestCase
{
    private function engine(): RenameEditEngine
    {
        return new RenameEditEngine(new SubtitleRenamePolicy(new SubtitleNameParser(new LanguageUtils()), new RenameRuleEngine()), new RenameRuleEngine());
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function vectors(): array
    {
        $json = file_get_contents(dirname(__DIR__, 3) . '/Fixtures/rename-edit-vectors.json');
        self::assertIsString($json);
        $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['cases']);
        self::assertGreaterThanOrEqual(20, count($decoded['cases']));
        $out = [];
        foreach ($decoded['cases'] as $case) {
            self::assertIsArray($case);
            $label = $case['label'];
            self::assertIsString($label);
            /** @var array<string, mixed> $case */
            $out[$label] = [$case];
        }

        return $out;
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('vectors')]
    public function testSharedVector(array $case): void
    {
        self::assertIsArray($case['edits']);
        self::assertIsString($case['name']);
        self::assertIsBool($case['preserve']);
        $list = RenameEditList::fromArray($case['edits']);
        self::assertTrue($list->isSuccess(), $list->getMessage());

        $result = $this->engine()->apply($case['name'], $list->getValue(), $case['preserve']);

        self::assertSame($case['expected'], $result['name']);
        self::assertSame($case['skipped'], $result['skipped']);
        self::assertSame($case['empty'], $result['empty']);
    }

    public function testAnEditThatDoesNotFitIsSkippedRatherThanClamped(): void
    {
        $edit = RenameEdit::fromArray(['anchor' => 'end', 'offset' => 0, 'remove' => 4, 'insert' => ''], 1)->getValue();

        self::assertNull($this->engine()->splice('abc', $edit));
        self::assertSame('', $this->engine()->splice('abcd', $edit));
    }

    public function testAHugeOffsetIsSkippedOnEitherAnchor(): void
    {
        foreach (['start', 'end'] as $anchor) {
            $edit = RenameEdit::fromArray(['anchor' => $anchor, 'offset' => RenameEdit::MAX_COUNT, 'remove' => RenameEdit::MAX_COUNT, 'insert' => ''], 1)->getValue();
            self::assertNull($this->engine()->splice('abc', $edit), $anchor);
        }
    }

    public function testAnEmptyListReturnsTheNameUntouched(): void
    {
        self::assertSame(
            ['name' => 'old.en.srt', 'skipped' => [], 'empty' => false],
            $this->engine()->apply('old.en.srt', RenameEditList::empty(), true),
        );
    }

    /** The dialog shows one character for such a byte, so the edit's offset counts it as one. */
    public function testAByteThatIsNotUtf8IsOneCharacterAndIsKept(): void
    {
        $list = RenameEditList::fromJson('{"items":[{"anchor":"start","offset":6,"remove":0,"insert":"X"}],"include_extension":false}');
        self::assertTrue($list->isSuccess(), $list->getMessage());

        self::assertSame("Film \xE9X.mkv", $this->engine()->apply("Film \xE9.mkv", $list->getValue(), false)['name']);
    }
}
