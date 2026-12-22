<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\FileExtensionMustBeReadThroughItsOwnerRule;

/**
 * @extends RuleTestCase<FileExtensionMustBeReadThroughItsOwnerRule>
 */
final class FileExtensionMustBeReadThroughItsOwnerRuleTest extends RuleTestCase
{
    private const string MESSAGE = 'pathinfo() reads the last extension of a name, which is tabularr-part for a file that waits '
        . 'for its place, a staged output among them, and trashed for a trash copy. Read what a file '
        . 'is with App\Core\Files\FileExtension::of(), which reads the extension before either ending. '
        . 'A reader that must see the ending itself, or that reads a path that can be neither, is '
        . 'allowlisted in phpstan.neon with its reason.';

    protected function getRule(): Rule
    {
        return new FileExtensionMustBeReadThroughItsOwnerRule(
            namespacePrefix: 'App\\',
            allowlist: [
                'App\\Library\\Exclusions\\FakeScanFilter',
                'App\\Library\\Rename\\FakeNameBuilder::freeName',
                'App\\Core\\Database\\Migration\\',
            ],
        );
    }

    public function testFlagsAnExtensionReadByHandHoweverItIsSpelled(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/file-extension-must-be-read-through-its-owner.php'],
            [
                [self::MESSAGE, 12],
                [self::MESSAGE, 18],
                [self::MESSAGE, 24],
                [self::MESSAGE, 47],
            ],
        );
    }

    public function testDoesNotFlagAnAllowlistedClassMethodOrNamespaceOrCodeOutsideTheApp(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/file-extension-must-be-read-through-its-owner-allowed.php'],
            [],
        );
    }
}
