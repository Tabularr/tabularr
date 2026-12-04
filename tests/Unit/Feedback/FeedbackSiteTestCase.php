<?php

declare(strict_types=1);

namespace Tests\Unit\Feedback;

use FeedbackSite\FeedbackApp;
use FeedbackSite\Form\FormToken;
use FeedbackSite\Form\Submission;
use FeedbackSite\Http\FormRequest;
use FeedbackSite\Inbox\Download;
use FeedbackSite\Limits\Ledger;
use FeedbackSite\Shell;
use FeedbackSite\Store\MessageStore;
use PHPUnit\Framework\TestCase;
use Site\Http\Response;
use Site\Releases\Releases;
use Site\View\SiteUrls;

/** The feedback website over a state folder of its own and a store that keeps what it is given in a list. */
abstract class FeedbackSiteTestCase extends TestCase
{
    protected const string ROOT = __DIR__ . '/../../..';

    /** 2026-12-01 19:00 UTC. */
    protected const int NOW = 1_796_151_600;

    protected const string ADDRESS = '203.0.113.7';

    protected string $state = '';

    protected KeptMessages $messages;

    protected function setUp(): void
    {
        parent::setUp();
        $this->state = sys_get_temp_dir() . '/tabularr-feedback-' . bin2hex(random_bytes(6));
        $this->messages = new KeptMessages();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->state . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->state)) {
            rmdir($this->state);
        }
        parent::tearDown();
    }

    /** The website, without a store where `$hasStore` is false, as on a host with no config. */
    protected function app(int $now = self::NOW, bool $hasStore = true): FeedbackApp
    {
        return new FeedbackApp(
            new Shell(self::ROOT . '/site/templates', self::ROOT . '/feedback/templates', ['sections' => ['guides', 'manual', 'api'], 'presets' => Releases::presetsAreLive(self::ROOT . '/site/content')], new SiteUrls(SiteUrls::FEEDBACK)),
            new Ledger($this->state),
            $hasStore ? $this->store() : null,
            $now,
        );
    }

    /** Where the website keeps a message. */
    protected function store(): MessageStore
    {
        return $this->messages;
    }

    /** A form drawn a minute before. */
    protected function token(int $now = self::NOW, int $age = 60): string
    {
        return FormToken::issue((string) (new Ledger($this->state))->secret($now), $now - $age)->text;
    }

    /**
     * @param array<string, string> $fields The fields that differ from a message that is sent.
     */
    protected function post(array $fields = [], int $now = self::NOW, string $address = self::ADDRESS, string $origin = 'https://feedback.tabularr.com', string $fetchSite = 'same-origin'): Response
    {
        $fields += ['kind' => 'idea', 'message' => 'A column for the moon.', 'reply' => '', 'app' => '', Submission::TRAP => '', Submission::TOKEN => $this->token($now)];

        return self::page($this->app($now)->handle(new FormRequest('POST', '/', $fields, $address, 'application/x-www-form-urlencoded; charset=UTF-8', strlen(http_build_query($fields)), $origin, 'feedback.tabularr.com', '', $fetchSite)));
    }

    /** The form's answer, which is always a page, because a download is the Inbox's alone. */
    protected static function page(Response|Download $answer): Response
    {
        self::assertInstanceOf(Response::class, $answer);

        return $answer;
    }

    protected static function assertSent(Response $response): void
    {
        self::assertSame(303, $response->status, strip_tags($response->body));
        self::assertSame('/sent', $response->headers['Location'] ?? '');
    }

    /** Asserts the form came back with a reason, and with what was typed still in it. */
    protected static function assertKept(int $status, string $reason, Response $response, string $message = 'A column for the moon.'): void
    {
        self::assertSame($status, $response->status);
        self::assertStringContainsString('<strong>The message was not sent</strong>', $response->body);
        self::assertStringContainsString($reason, $response->body);
        self::assertSame(1, preg_match('~value="(\w+)" checked~', $response->body, $kind));
        self::assertSame('idea', $kind[1] ?? '', 'The kind is not the one chosen.');
        self::assertStringContainsString(">\n" . htmlspecialchars($message, ENT_QUOTES | ENT_HTML5) . '</textarea>', $response->body);
    }
}
