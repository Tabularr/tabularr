<?php

declare(strict_types=1);

namespace Tests\Support\Feedback;

use FeedbackSite\Inbox\HttpReply;
use FeedbackSite\Inbox\HttpTransport;
use Tests\Support\Presets\GitHubStub;

/**
 * Hands the Inbox's calls to the stub of GitHub the preset website's tests use, at a time the test
 * chooses. Nothing leaves this machine.
 */
final class GitHubStubTransport implements HttpTransport
{
    /** Whether GitHub gives no answer at all. */
    public bool $isSilent = false;

    public function __construct(
        private readonly GitHubStub $github,
        public int $now,
    ) {}

    public function send(string $method, string $url, array $headers, string $body): ?HttpReply
    {
        if ($this->isSilent) {
            return null;
        }
        $named = [];
        foreach ($headers as $header) {
            [$name, $value]           = explode(': ', $header, 2) + [1 => ''];
            $named[strtolower($name)] = $value;
        }
        [$status, $answer] = $this->github->answer($method, $url, $named, $body, $this->now);

        return new HttpReply($status, $answer);
    }
}
