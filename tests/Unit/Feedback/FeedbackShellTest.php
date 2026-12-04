<?php

declare(strict_types=1);

namespace Tests\Unit\Feedback;

use FeedbackSite\Dev\FolderMessageStore;
use FeedbackSite\Form\Kind;
use FeedbackSite\Form\Refusal;
use FeedbackSite\Form\Submission;
use FeedbackSite\Http\FormRequest;
use FeedbackSite\Limits\Ledger;
use FeedbackSite\Release\FeedbackTree;
use FeedbackSite\Store\MessageStore;
use Site\Data\SiteData;
use Site\Http\Request;
use Site\Release\ShellPrint;
use Site\SiteApp;
use Site\View\SiteUrls;

/**
 * Keeps feedback.tabularr.com one website with tabularr.com, and its tree to what the host needs.
 */
final class FeedbackShellTest extends FeedbackSiteTestCase
{
    public function testTheHeaderAndTheFooterAreTabularrComs(): void
    {
        $site = new SiteApp(self::ROOT . '/site', SiteData::load(self::ROOT . '/site'));
        $main = $site->handle(new Request('GET', '/about'))->body;
        $here = $this->app()->handle(new FormRequest('GET', '/'))->body;

        self::assertNotNull(ShellPrint::of($here));
        self::assertStringContainsString('<a href="https://tabularr.com/feedback">Feedback</a>', $here);
        self::assertStringContainsString('<a href="/feedback">Feedback</a>', $main);
        self::assertSame(ShellPrint::of($main), ShellPrint::of($here));
    }

    public function testTheWebsitesOwnAddressLeadsToTheFormOnceItIsUp(): void
    {
        $open   = SiteData::build(self::ROOT . '/site');
        $closed = $this->main(['feedback' => false] + $open)->handle(new Request('GET', '/feedback'));
        self::assertSame(200, $closed->status);
        self::assertStringContainsString('The form is not open yet', $closed->body);

        $leads = $this->main(['feedback' => true] + $open)->handle(new Request('GET', '/feedback'));
        self::assertSame(302, $leads->status);
        self::assertSame('https://feedback.tabularr.com/', $leads->headers['Location'], 'A part behind the # here would replace the link\'s own.');
    }

    public function testTheFormStylesNothingOfTheShell(): void
    {
        $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(self::ROOT . '/feedback/public/assets/feedback.css'));
        preg_match_all('/([^{}]+)\{/', $css, $blocks);
        $outside = [];
        foreach ($blocks[1] as $prelude) {
            foreach (str_starts_with(trim($prelude), '@') ? [] : explode(',', $prelude) as $selector) {
                if (preg_match('~^(?:textarea)?\.fb(?:-|\s|$)~', trim($selector)) !== 1) {
                    $outside[] = trim($selector);
                }
            }
        }

        self::assertGreaterThan(25, count($blocks[1]), 'Too few rules were read.');
        self::assertSame([], $outside);
    }

    /** A class beside `wrap` sets no side padding, which would take the page's gutter away at a narrow width. */
    public function testAPageThatIsAlsoAWrapKeepsTheSideGutter(): void
    {
        $css    = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(self::ROOT . '/feedback/public/assets/feedback.css'));
        $beside = [];
        foreach (glob(self::ROOT . '/feedback/templates/*.php') ?: [] as $template) {
            preg_match_all('~class="wrap ([^"]+)"~', (string) file_get_contents($template), $found);
            array_push($beside, ...explode(' ', implode(' ', $found[1])));
        }
        self::assertContains('fb-inbox', $beside);
        foreach (array_unique($beside) as $class) {
            preg_match_all('~(?:^|[},])\s*\.' . preg_quote($class, '~') . '\s*\{([^}]*)\}~', $css, $rules);
            foreach ($rules[1] as $rule) {
                self::assertDoesNotMatchRegularExpression('~(?:^|;)\s*(?:padding|padding-left|padding-right|padding-inline)\s*:~', $rule, ".{$class} sets the side padding of the page's wrap.");
            }
        }
    }

    /** The Inbox's columns of one word or one time never break inside it, as a stranger's long text may. */
    public function testTheInboxBreaksOnlyTheTextAStrangerWrote(): void
    {
        $css = (string) file_get_contents(self::ROOT . '/feedback/public/assets/feedback.css');

        self::assertMatchesRegularExpression('~\.fb-inbox-table td \{[^}]*overflow-wrap: anywhere~', $css);
        self::assertMatchesRegularExpression('~td\.fb-inbox-when, \.fb-inbox-table td\.fb-inbox-kind \{ overflow-wrap: normal; \}~', $css);
        self::assertDoesNotMatchRegularExpression('~\.fb-inbox-kind \{ width: (?:[0-7]\d|\d)px~', $css, 'The Kind column is narrower than Problem.');
    }

    public function testATreeHoldsTheFormAndNothingThatDrawsOrBuilds(): void
    {
        $files = (new FeedbackTree(self::ROOT))->files();
        foreach (['public/index.php', 'public/.htaccess', 'public/.user.ini', 'public/assets/site.css', 'public/assets/feedback.js', 'src/FeedbackApp.php', 'src/Limits/Ledger.php', 'src/Store/MariaDbMessageStore.php', 'site/templates/layout.php', 'templates/form.php', 'bin/check-host.php', 'bin/hourly.php', 'bin/nightly.php', 'database/001-messages.sql', 'src/Mail/SmtpMailSender.php', 'site/src/Mail/Mailbox.php'] as $path) {
            self::assertArrayHasKey($path, $files);
        }
        foreach ($files as $path => $source) {
            self::assertFileExists($source);
            self::assertDoesNotMatchRegularExpression('~^(?:src/(?:Dev|Release|Catalog|Preview)|bin/(?:build|dev-router)|presets|state|private)/?|presets\.|updates\.json~', $path);
            self::assertDoesNotMatchRegularExpression('~/presets/|\.eml$|ledger~', str_replace('\\', '/', substr($source, strlen(self::ROOT))), $path);
        }
        // Apache's copy of the policy is the pages' own.
        self::assertStringContainsString("form-action 'self'", (string) file_get_contents($files['public/.htaccess']));
    }

    /**
     * The form signs the maintainer in to the Inbox, so a browser that was here once over HTTPS asks over HTTPS
     * alone for a year, as on the preset website, and Apache sends the same header with the files it serves itself.
     */
    public function testEveryAnswerAndEveryStaticFileAsksForHttpsAloneForAYear(): void
    {
        foreach ([new FormRequest('GET', '/'), new FormRequest('GET', '/nothing'), new FormRequest('PUT', '/'), new FormRequest('GET', '/inbox')] as $request) {
            self::assertSame('max-age=31536000', self::page($this->app()->handle($request))->headers['Strict-Transport-Security'] ?? null, $request->method . ' ' . $request->path);
        }
        self::assertStringContainsString('Header always set Strict-Transport-Security "max-age=31536000"', (string) file_get_contents(self::ROOT . '/feedback/public/.htaccess'));
    }

    /** The host's certificate check reads this folder, and everything else hidden stays hidden. */
    public function testOnlyTheCertificateFolderIsServedOfHiddenPaths(): void
    {
        $rules = (string) file_get_contents(self::ROOT . '/feedback/public/.htaccess');
        self::assertSame(1, preg_match('~^\s*RewriteRule (\S+) - \[F\]$~m', $rules, $m));
        $hidden = '~' . ($m[1] ?? '') . '~';

        foreach (['.user.ini', '.htaccess', 'a/.git/config', '.well-known-not/x'] as $path) {
            self::assertMatchesRegularExpression($hidden, $path);
        }
        foreach (['.well-known/acme-challenge/x', 'index.php', 'assets/site.css'] as $path) {
            self::assertDoesNotMatchRegularExpression($hidden, $path);
        }
    }

    public function testNoCodeOfTheFormKnowsAPassword(): void
    {
        foreach ((new FeedbackTree(self::ROOT))->files() as $path => $source) {
            if (str_starts_with($path, 'src/') || str_starts_with($path, 'public/index')) {
                self::assertDoesNotMatchRegularExpression('/\b(?:smtp|fsockopen|getenv|error_log|X-Forwarded|HTTP_X_|setcookie|session_start)\b/i', (string) file_get_contents($source), $path);
            }
        }
        self::assertStringContainsString('SiteUrls::FEEDBACK', (string) file_get_contents(self::ROOT . '/feedback/public/index.php'));
        self::assertSame('https://feedback.tabularr.com', SiteUrls::FEEDBACK);
    }

    /** This machine's router keeps a message in a file, so a preview needs no MariaDB. */
    public function testTheDevelopmentRouterKeepsMessagesInAFolderWithoutMariaDb(): void
    {
        $folder = $this->state . '-messages';
        $store  = new FolderMessageStore($folder);
        $form   = str_repeat('ab', 12);
        try {
            self::assertNull($store->keep(new Submission(Kind::Idea, 'A column for the moon.', 'sam@example.com'), $form, self::NOW));
            self::assertSame(Refusal::SentBefore, $store->keep(new Submission(), $form, self::NOW + 5));
            self::assertSame(Refusal::NotKept, $store->keep(new Submission(), '../x', self::NOW));
            $files = glob($folder . '/*.json') ?: [];
            self::assertCount(1, $files);
            $kept = (array) json_decode((string) file_get_contents($files[0]), true);
            self::assertSame(['kind' => 'idea', 'message' => 'A column for the moon.', 'reply' => 'sam@example.com', 'app' => '', 'received_at' => '2026-12-01 19:00:00'], $kept);
        } finally {
            array_map(unlink(...), glob($folder . '/*') ?: []);
            is_dir($folder) && rmdir($folder);
        }
        $router = (string) file_get_contents(self::ROOT . '/feedback/bin/dev-router.php');
        self::assertStringContainsString('new FolderMessageStore(', $router);
        self::assertStringNotContainsString('Database', $router);
    }

    /** The two numbers that hold a flood back are in the README, each with why. */
    public function testTheReadmeNamesTheMinutesTotalAndTheCeiling(): void
    {
        $readme = (string) file_get_contents(self::ROOT . '/feedback/README.md');

        self::assertGreaterThanOrEqual(30, Ledger::MESSAGES_A_MINUTE, 'A busy release day brings many messages in one minute.');
        self::assertStringContainsString('| ' . Ledger::MESSAGES_A_MINUTE . ' messages in any 60 seconds |', $readme);
        self::assertStringContainsString('| ' . number_format(MessageStore::MOST) . ' messages kept |', $readme);
        self::assertStringNotContainsString('in any 24 hours', $readme);
        self::assertStringContainsString('deleted 12 months after it arrived', $readme);
    }

    /**
     * One sender may send 10 messages a day, and an IPv6 /48 keeps the room of two senders. The minute's 30 and the store's 20,000 stay. The README and the privacy page name
     * the same numbers as the ledger counts.
     */
    public function testASenderMaySendTenADayAndEveryTextSaysSo(): void
    {
        self::assertSame([10, 20, 30, 20_000], [Ledger::MESSAGES_A_SENDER, Ledger::MESSAGES_A_BLOCK, Ledger::MESSAGES_A_MINUTE, MessageStore::MOST]);
        $readme = (string) file_get_contents(self::ROOT . '/feedback/README.md');
        self::assertStringContainsString('| ' . Ledger::MESSAGES_A_SENDER . ' messages from one sender in a UTC day, and ' . Ledger::MESSAGES_A_BLOCK . ' from one IPv6 /48 |', $readme);
        $privacy = (string) file_get_contents(self::ROOT . '/site/content/manual/reference/website-privacy.md');
        self::assertStringContainsString('To hold each address to ' . Ledger::MESSAGES_A_SENDER . ' messages a day', $privacy);
    }

    /** @param array<mixed> $prepared */
    private function main(array $prepared): SiteApp
    {
        $data = (new \ReflectionClass(SiteData::class))->newInstanceWithoutConstructor();
        (new \ReflectionMethod(SiteData::class, '__construct'))->invoke($data, self::ROOT . '/site', $prepared);

        return new SiteApp(self::ROOT . '/site', $data);
    }
}
