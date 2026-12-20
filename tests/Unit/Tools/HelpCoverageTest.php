<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use App\Core\Utils\SettingsPath;
use App\Web\Config\SettingsDestination;
use App\Web\Help\HelpDialog;
use App\Web\Help\HelpSubject;
use App\Web\Help\HelpTopic;
use PHPUnit\Framework\TestCase;
use Tests\Support\Site\WritesSiteContent;

require_once __DIR__ . '/../../../tools/help-coverage.php';

/**
 * `tools/help-coverage.php` names every dialog, page, subject and task no help page claims.
 */
final class HelpCoverageTest extends TestCase
{
    use WritesSiteContent;

    public function testEveryButtonTopicIsListedOnce(): void
    {
        $topics = help_coverage_topics();

        $ownPage = array_filter(HelpDialog::cases(), static fn(HelpDialog $dialog): bool => $dialog->noPageReason() === null);
        self::assertCount(count($ownPage), $topics['dialogs']);
        self::assertArrayNotHasKey(HelpDialog::ImportReport->topic(), $topics['dialogs'], 'A dialog with a reason needs no page.');
        self::assertSame('Add Library Path', $topics['dialogs'][HelpDialog::LibraryPath->topic()]);
        self::assertSame('Media Table', $topics['pages'][HelpTopic::mediaTable()]);
        self::assertSame(SettingsPath::Libraries->value, $topics['pages'][HelpTopic::page(SettingsDestination::Libraries)]);
        self::assertArrayNotHasKey(HelpTopic::page(SettingsDestination::Index), $topics['pages'], 'The settings index has no help of its own.');
        self::assertSame('Which scan to run', $topics['subjects'][HelpSubject::ScanKinds->topic()]);
        self::assertCount(181, $topics['tasks']);
        self::assertSame('Find Mixed Resolution', $topics['tasks'][HelpTopic::task('5b39c7e4')]);
    }

    public function testAClaimedTopicLeavesTheListWithOrWithoutItsAnchor(): void
    {
        $root = $this->writeSite([
            'guides/g/_group.md' => self::group('G', 1),
            'guides/g/a.md'      => self::page('A', 1, "## Folders\n", "help:\n  - dialog:library-path#folders\n  - page:Settings.Libraries\n  - subject:scan-kinds#folders\n  - task:5b39c7e4#folders\n"),
        ]);

        $missing = help_coverage_missing($root . '/content');

        self::assertArrayNotHasKey(HelpDialog::LibraryPath->topic(), $missing['dialogs']);
        self::assertArrayHasKey(HelpDialog::Library->topic(), $missing['dialogs']);
        self::assertArrayNotHasKey(HelpTopic::page(SettingsDestination::Libraries), $missing['pages']);
        self::assertArrayHasKey(HelpTopic::mediaTable(), $missing['pages']);
        self::assertCount(count(help_coverage_topics()['dialogs']) - 1, $missing['dialogs']);
        self::assertArrayNotHasKey(HelpSubject::ScanKinds->topic(), $missing['subjects']);
        self::assertArrayNotHasKey(HelpTopic::task('5b39c7e4'), $missing['tasks']);
        self::assertArrayHasKey(HelpTopic::task('dca621c0'), $missing['tasks']);
    }
}
