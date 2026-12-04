<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Logging\LoggerInterface;
use App\Core\Notices\NoticeKind;
use App\Core\Utils\ResultHandler;
use App\Web\Help\HelpTip;
use App\Web\Help\HelpTopics;
use App\Web\Presenters\HelpTipCallout;
use App\Web\Presenters\OptionLines;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryNoticeRepository;

/**
 * A help tip renders until the user dismisses the version they saw.
 *
 * A dismissal stored at an older version is a tip rewritten since, so it renders again.
 */
final class HelpTipCalloutTest extends TestCase
{
    private const string TOPIC = 'subject:scan-kinds';

    private InMemoryNoticeRepository $notices;

    protected function setUp(): void
    {
        $this->notices = new InMemoryNoticeRepository();
    }

    public function testATipNobodyDismissedRendersAsAnInfoCalloutWithTheXOfEveryTip(): void
    {
        $html = $this->callout()->tipHtml(HelpTip::LibraryScanKinds, self::TOPIC, 'Which scan to run', ['First <line>.', 'Second line.']);

        self::assertStringContainsString('class="callout callout--info callout--tip" aria-label="Which scan to run" data-help-tip="libraries.scan-kinds"', $html);
        self::assertStringContainsString('<p><strong>Which scan to run</strong></p><p>First &lt;line&gt;.</p><p>Second line.</p>', $html);
        self::assertStringContainsString('data-action="tip.hide" data-notice-key="help.libraries.scan-kinds"', $html);
        self::assertStringNotContainsString('Learn More', $html, 'No page claims the topic, so the tip links nowhere.');
        self::assertStringNotContainsString('>Dismiss</button>', $html, 'A tip hides with the X every tip has.');
    }

    public function testShowsSaysWhetherAViewDrawsATipItWritesItself(): void
    {
        $this->notices->seed(NoticeKind::Help, HelpTip::EditTracksSelector->value, HelpTip::EditTracksSelector->version());
        $this->notices->seed(NoticeKind::Help, HelpTip::SubtitlesSelect->value, 'an older version');

        self::assertFalse($this->callout()->shows(HelpTip::EditTracksSelector));
        self::assertTrue($this->callout()->shows(HelpTip::SubtitlesSelect), 'A tip rewritten since its dismissal shows again.');
        self::assertTrue($this->callout()->shows(HelpTip::LibraryScanKinds));
        self::assertTrue(HelpTipCallout::of(null)->shows(HelpTip::EditTracksSelector), 'A view rendered without the global shows every tip.');
    }

    public function testNamedLinesRenderAsOptionLinesAfterTheBody(): void
    {
        $html = $this->callout()->tipHtml(HelpTip::LibraryScanKinds, self::TOPIC, 'Which scan to run', '', [
            'Scan' => 'reads <changed> files.',
            'Scan & Update' => 'reads every title.',
        ]);

        self::assertStringContainsString(
            '<p><strong>Which scan to run</strong></p><p>' . OptionLines::html('', ['Scan' => 'reads <changed> files.', 'Scan & Update' => 'reads every title.']) . '</p>',
            $html,
        );
        self::assertStringContainsString('<span class="option-name">Scan &amp; Update</span>', $html);
        self::assertStringContainsString('reads &lt;changed&gt; files.', $html);
        self::assertStringNotContainsString('<p></p>', $html, 'An empty body draws no paragraph.');
    }

    public function testATipDismissedAtItsVersionRendersNothing(): void
    {
        $this->notices->seed(NoticeKind::Help, HelpTip::LibraryScanKinds->value, HelpTip::LibraryScanKinds->version());

        self::assertSame('', $this->callout()->tipHtml(HelpTip::LibraryScanKinds, self::TOPIC, 'Which scan to run', 'Body.'));
    }

    public function testATipDismissedAtAnOlderVersionRendersAgain(): void
    {
        $this->notices->seed(NoticeKind::Help, HelpTip::LibraryScanKinds->value, 'an older version');

        self::assertStringContainsString(
            'data-help-tip="libraries.scan-kinds"',
            $this->callout()->tipHtml(HelpTip::LibraryScanKinds, self::TOPIC, 'Which scan to run', 'Body.'),
        );
    }

    public function testADismissalOfAnotherKindHidesNoTip(): void
    {
        $this->notices->seed(NoticeKind::Health, HelpTip::LibraryScanKinds->value, HelpTip::LibraryScanKinds->version());

        self::assertNotSame('', $this->callout()->tipHtml(HelpTip::LibraryScanKinds, self::TOPIC, 'Which scan to run', 'Body.'));
    }

    public function testTheDismissalsAreReadOnTheFirstRenderAndOnlyThen(): void
    {
        $reads = 0;
        $callout = new HelpTipCallout(static function () use (&$reads): array {
            $reads++;

            return [];
        }, HelpTopics::none());
        self::assertSame(0, $reads, 'A request that renders no tip reads nothing.');

        $callout->tipHtml(HelpTip::LibraryScanKinds, self::TOPIC, 'Which scan to run', 'Body.');
        $callout->tipHtml(HelpTip::LibraryScanKinds, self::TOPIC, 'Which scan to run', 'Body.');

        self::assertSame(1, $reads);
    }

    public function testLearnMoreOpensTheTopicOnceAPageClaimsIt(): void
    {
        $html = $this->callout(new HelpTopics([self::TOPIC]))->tipHtml(HelpTip::LibraryScanKinds, self::TOPIC, 'Which scan to run', 'Body.');

        self::assertStringContainsString(
            '<p>Body.</p><p><button type="button" class="btn btn--link" data-action="help.open" data-help-topic="subject:scan-kinds">Learn More</button></p></div>',
            $html,
        );
    }

    private function callout(?HelpTopics $topics = null): HelpTipCallout
    {
        return HelpTipCallout::fromNotices($this->notices, new ResultHandler(self::createStub(LoggerInterface::class)), $topics ?? HelpTopics::none());
    }
}
