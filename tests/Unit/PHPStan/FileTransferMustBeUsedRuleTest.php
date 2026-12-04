<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\FileTransferMustBeUsedRule;

/**
 * @extends RuleTestCase<FileTransferMustBeUsedRule>
 */
final class FileTransferMustBeUsedRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new FileTransferMustBeUsedRule(
            namespacePrefix: 'App\\',
            allowlistedClasses: [
                'App\\Core\\Database\\FakeSqliteFileSwap',
                'App\\Core\\Files\\FakeFileTransfer',
            ],
        );
    }

    public function testFlagsRenameAndCopyInATaskHoweverTheyAreSpelled(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/file-transfer-must-be-used.php'],
            [
                [$this->message('rename'), 17],
                [$this->message('copy'), 22],
                [$this->message('rename'), 28],
                [$this->message('copy'), 37],
            ],
        );
    }

    public function testDoesNotFlagAnAllowlistedCallerTheEngineItselfOrCodeOutsideTheApp(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/file-transfer-must-be-used-allowed.php'],
            [],
        );
    }

    private function message(string $function): string
    {
        return sprintf(
            '%s() moves bytes without the ladder: across filesystems PHP performs its own '
            . 'unverified copy and reports only true or false, so a failure can leave a partial '
            . 'file under a real name. Move media files through App\Core\Files\FileTransfer '
            . '(move/copy/rename), which detects the device first, verifies what it wrote and '
            . 'retries what is worth retrying. A caller that does not move media files is '
            . 'allowlisted in phpstan.neon with its reason.',
            $function,
        );
    }
}
