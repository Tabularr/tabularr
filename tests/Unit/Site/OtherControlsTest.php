<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;
use Site\Content\AppNames;
use Site\Content\OtherControls;
use Site\Content\UiNames;

/**
 * Holds `OtherControls` to the controls it names, so a help page can mark another app's control
 * or a control of Tabularr that the code builds from parts, and a renamed control of Tabularr
 * fails here before a page names it by its old name.
 */
final class OtherControlsTest extends TestCase
{
    private const string REPOSITORY = __DIR__ . '/../../..';

    public function testAHelpPageCanMarkEachOtherControl(): void
    {
        $names = AppNames::fromFile(self::REPOSITORY . '/site/' . AppNames::FILE);
        $ui = UiNames::fromRepository(self::REPOSITORY, $names);

        foreach (['Refresh Metadata', 'Upgrade Matching', 'Show Legacy Agent during library set up', 'Start Server', 'Stop Server', 'Remove from Sonarr', 'Subs'] as $name) {
            self::assertTrue($ui->has($name), $name . ' is a name a help page cannot mark.');
        }
    }

    public function testEachControlOfTabularrIsStillInTheFileThatShowsIt(): void
    {
        foreach (OtherControls::NAMES as $name => $where) {
            if (isset($where['file'])) {
                self::assertFileExists(self::REPOSITORY . '/' . $where['file'], $name);
                self::assertStringContainsString($where['text'], (string) file_get_contents(self::REPOSITORY . '/' . $where['file']), $name . ' is no longer shown by ' . $where['file'] . ', so a help page names a control that is gone.');
            } else {
                self::assertNotSame('', $where['app'], $name . ' names no app.');
                self::assertMatchesRegularExpression('/^the \S.*\S$/', $where['where'], $name . ' says where it is in a phrase such as "the menu of a show".');
            }
        }
    }

    public function testEachNameIsOneTheCodeDoesNotHoldAlready(): void
    {
        $code = UiNames::fromRepository(self::REPOSITORY, new AppNames([]));

        foreach (array_keys(OtherControls::NAMES) as $name) {
            self::assertFalse($code->has($name), $name . ' is a whole string of the code already, so it needs no entry.');
        }
    }
}
