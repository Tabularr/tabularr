<?php

declare(strict_types=1);

namespace Tests\Support\Presets;

use PresetSite\Drawer\DrawerDoor;
use PresetSite\GitHub\HttpReply;
use PresetSite\GitHub\HttpTransport;
use PresetSite\Http\WebRequest;
use Site\Http\Request;

/**
 * Hands the website's own request to draw to the drawing process's door, in this process.
 */
final class DoorTransport implements HttpTransport
{
    /** How often something was asked to be drawn. */
    public int $asked = 0;

    /** What is answered in place of the door, when a test sets it. */
    public ?HttpReply $reply = null;

    public bool $isSilent = false;

    /** What happens while the preset is drawn. */
    public ?\Closure $meanwhile = null;

    public function __construct(
        private readonly string $root,
        public int $now,
    ) {}

    public function send(string $method, string $url, array $headers, string $body): ?HttpReply
    {
        $this->asked++;
        if ($this->meanwhile !== null) {
            ($this->meanwhile)();
        }
        if ($this->isSilent || $this->reply !== null) {
            return $this->reply;
        }
        $named = [];
        foreach ($headers as $header) {
            [$name, $value]           = explode(': ', $header, 2) + [1 => ''];
            $named[strtolower($name)] = $value;
        }
        $answer = (new DrawerDoor($this->root, $this->now))->answer(new WebRequest(new Request($method, (string) parse_url($url, PHP_URL_PATH)), headers: $named, bytes: strlen($body), body: $body));

        return new HttpReply($answer->status, $answer->body);
    }
}
