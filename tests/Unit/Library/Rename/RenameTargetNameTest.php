<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use App\Library\Rename\RenameTargetName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A target that starts with a dot leaves a file with no name unless the file was a dotfile already. */
final class RenameTargetNameTest extends TestCase
{
    /** @return array<string, array{string, string, bool}> */
    public static function names(): array
    {
        return [
            'a bare extension'       => ['.mkv', 'Film.mkv', true],
            'the stem lost its head' => ['.Name.mkv', 'Film.Name.mkv', true],
            'a dotfile stays one'    => ['.hidden.mkv', '.Film.mkv', false],
            'a dotfile may lose it'  => ['Film.mkv', '.Film.mkv', false],
            'an ordinary rename'     => ['Show.Name.mkv', 'Film.Name.mkv', false],
            'a dot inside the name'  => ['Film..mkv', 'Film.mkv', false],
        ];
    }

    #[DataProvider('names')]
    public function testLeavesNoName(string $newName, string $currentName, bool $expected): void
    {
        self::assertSame($expected, RenameTargetName::leavesNoName($newName, $currentName));
    }

    public function testTheReasonsAreTheOnesThePreviewShows(): void
    {
        $js = (string) file_get_contents(__DIR__ . '/../../../../web/assets/js/app/rename-rules.js');

        self::assertStringContainsString('"' . RenameTargetName::NO_NAME_REASON . '"', $js);
        self::assertStringContainsString('"' . RenameTargetName::EMPTIED_REASON . '"', $js);
    }
}
