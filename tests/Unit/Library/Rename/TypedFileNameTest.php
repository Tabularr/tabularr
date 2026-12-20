<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use App\Core\Utils\Cast;
use App\Library\Extensions\ExtensionGroups;
use App\Library\Rename\TypedFileName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** `tests/js/bulk-rename.test.js` draws the preview from the same cases, so the preview and the rename agree. */
final class TypedFileNameTest extends TestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function typedNames(): iterable
    {
        $cases = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/Fixtures/typed-file-names.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach (is_array($cases) ? $cases : [] as $case) {
            [$what, $typed, $original, $name] = array_map(Cast::toString(...), array_values(is_array($case) ? $case : [])) + ['', '', '', ''];
            yield $what => [$typed, $original, $name];
        }
    }

    #[DataProvider('typedNames')]
    public function testATypedNameGetsTheExtensionOfTheFileOnce(string $typed, string $original, string $name): void
    {
        self::assertSame($name, $this->typed()->withExtensionOf($typed, $original));
    }

    public function testTheListHoldsWhatTabularrKnowsAndWhatAPersonAdded(): void
    {
        $extensions = $this->typed()->extensions();

        self::assertContains('mkv', $extensions);
        self::assertContains('srt', $extensions);
        self::assertContains('custom', $extensions);
        self::assertSame(array_values(array_unique($extensions)), $extensions);
    }

    private function typed(): TypedFileName
    {
        $groups = self::createStub(ExtensionGroups::class);
        $groups->method('getMergedGroups')->willReturn(['video' => ['mkv', 'custom'], 'subtitle' => ['srt']]);

        return new TypedFileName($groups);
    }
}
