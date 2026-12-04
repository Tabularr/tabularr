<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\FileMutationMustUseInstallerRule;

/**
 * @extends RuleTestCase<FileMutationMustUseInstallerRule>
 */
final class FileMutationMustUseInstallerRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new FileMutationMustUseInstallerRule(
            installerClass: 'Tests\\PHPStan\\data\\FakeFileInstaller',
            fileUtilsClass: 'Tests\\PHPStan\\data\\FakeFileUtils',
            bracketEditorClass: 'Tests\\PHPStan\\data\\FakeFilenameBracketEditor',
        );
    }

    public function testFlagsDirectPrimitiveCallsOutsideInstaller(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/file-mutation-must-use-installer.php'],
            [
                [
                    'Direct call to Tests\\PHPStan\\data\\FakeFilenameBracketEditor::getNewVersionPath() is not allowed. '
                    . 'Install/rename library files through FileInstaller so the install→installed transition '
                    . 'is recorded on the TaskRunFile and the reconciler can follow a rename into old→new lineage.',
                    79,
                ],
                [
                    'Direct call to Tests\\PHPStan\\data\\FakeFileUtils::installNewVersion() is not allowed. '
                    . 'Install/rename library files through FileInstaller so the install→installed transition '
                    . 'is recorded on the TaskRunFile and the reconciler can follow a rename into old→new lineage.',
                    80,
                ],
                [
                    'Direct call to Tests\PHPStan\data\FakeFileUtils::placeNewVersion() is not allowed. '
                    . 'Install/rename library files through FileInstaller so the install→installed transition '
                    . 'is recorded on the TaskRunFile and the reconciler can follow a rename into old→new lineage.',
                    81,
                ],
            ],
        );
    }
}
