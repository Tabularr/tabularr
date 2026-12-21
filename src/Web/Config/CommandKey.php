<?php

declare(strict_types=1);

namespace App\Web\Config;

use App\Core\Utils\Cast;

/**
 * The key a person holds for a command, which is Cmd on a Mac and Ctrl everywhere else.
 *
 * The computer the browser runs on decides it, and not the one Tabularr runs on, because most
 * people open a Linux or Windows server from another computer. This is the one place that decides
 * it. The layout writes the answer on the page's root element, where `commandKey()` in
 * `app/key-caps` reads it, so a page names the same key in what the server draws and in what the
 * browser draws later, from its first paint on.
 *
 * A chord keeps the one spelling {@see KeyboardChord} gives it, with `Ctrl` for both keys, and
 * only what a person reads changes.
 */
enum CommandKey: string
{
    case Ctrl = 'Ctrl';
    case Cmd = 'Cmd';

    /** @var list<string> The keys a Mac or its browsers keep when Cmd is held, so Ctrl is the key that works with them there. */
    public const array KEPT_BY_A_MAC = ['Space', '`', 'Q', 'H', 'M', 'PageUp', 'PageDown'];

    /** The key of the computer whose browser sent this request, or Ctrl outside a request. */
    public static function current(): self
    {
        return self::ofUserAgent(Cast::toString($_SERVER['HTTP_USER_AGENT'] ?? ''));
    }

    /** The key of the computer a `User-Agent` names. An iPad's keyboard has the Mac's Cmd key. */
    public static function ofUserAgent(string $userAgent): self
    {
        return preg_match('/\b(?:Macintosh|iPhone|iPad|iPod)\b/', $userAgent) === 1 ? self::Cmd : self::Ctrl;
    }

    /** The key as a person reads it on a key cap and in a sentence. */
    public function label(): string
    {
        return $this->value;
    }

    /** The key as `aria-keyshortcuts` spells it. */
    public function aria(): string
    {
        return $this === self::Cmd ? 'Meta' : 'Control';
    }

    /** The key to hold with another one, which stays Ctrl for a key a Mac keeps for itself. */
    public function with(string $key): self
    {
        return in_array($key, self::KEPT_BY_A_MAC, true) ? self::Ctrl : $this;
    }
}
