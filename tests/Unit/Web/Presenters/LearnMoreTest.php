<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Help\HelpTopics;
use App\Web\Presenters\LearnMore;
use PHPUnit\Framework\TestCase;

/** The link that opens a help topic in the help panel. */
final class LearnMoreTest extends TestCase
{
    public function testALinkThatAnswersAQuestionTakesTheQuestionAsItsText(): void
    {
        $topics = new HelpTopics(['subject:episode-order-watch-history']);

        self::assertSame(
            '<button type="button" class="btn btn--link" data-action="help.open" data-help-topic="subject:episode-order-watch-history">Why do I need to save watch history?</button>',
            LearnMore::html('subject:episode-order-watch-history', $topics, 'Why do I need to save watch history?'),
        );
        self::assertStringEndsWith('>Learn More</button>', LearnMore::html('subject:episode-order-watch-history', $topics));
        self::assertSame('', LearnMore::html('subject:nothing', $topics), 'A topic no page claims draws no link.');
    }
}
