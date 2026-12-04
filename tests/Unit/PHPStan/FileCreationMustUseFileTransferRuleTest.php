<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\FileCreationMustUseFileTransferRule;

/**
 * @extends RuleTestCase<FileCreationMustUseFileTransferRule>
 */
final class FileCreationMustUseFileTransferRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new FileCreationMustUseFileTransferRule(
            namespacePrefix: 'App\\',
            allowlistedClasses: ['App\\Core\\Logging\\FakeLogSink'],
        );
    }

    public function testFlagsEveryCallThatCreatesAFileOrFolderInAWriter(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/file-creation-must-use-file-transfer.php'],
            [
                [$this->message('file_put_contents()'), 15],
                [$this->message('mkdir()'), 20],
                [$this->message('touch()'), 25],
                [$this->message('fopen()'), 31],
                [$this->message('fopen()'), 32],
                [$this->message('fopen()'), 33],
                [$this->message('fopen()'), 39],
                [$this->message('tempnam()'), 44],
                [$this->message('symlink()'), 45],
                [$this->message('link()'), 46],
                [$this->message('new SplFileObject()'), 51],
            ],
        );
    }

    public function testDoesNotFlagAnAllowlistedCallerAReadAPhpStreamOrCodeOutsideTheApp(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/file-creation-must-use-file-transfer-allowed.php'],
            [],
        );
    }

    private function message(string $call): string
    {
        return sprintf(
            '%s creates a file or folder at the service umask. Outside the data root that is '
            . 'a 0640 file or a 0750 folder, which the other members of a library\'s group '
            . 'cannot change. Create it through App\Core\Files\FileTransfer (writeFile, '
            . 'createDirectory, move or copy), which gives it the permissions its folder '
            . 'implies. A caller that never writes into a library is allowlisted in '
            . 'phpstan.neon with its reason.',
            $call,
        );
    }
}
