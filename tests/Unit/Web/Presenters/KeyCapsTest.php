<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\KeyCaps;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Web/Presenters/KeyCaps.php
 *
 * Settings → Keyboard and the shortcuts dialog draw keys through it, and `app/key-caps` builds
 * the same markup in a script, so the markup is pinned whole.
 */
final class KeyCapsTest extends TestCase
{
    public function testAChordIsOneCapPerKeyWithPlusBetween(): void
    {
        self::assertSame(
            '<span class="key-caps"><span class="key-caps-chord"><kbd class="key-caps-key">Ctrl</kbd>'
            . '<span class="key-caps-plus" aria-hidden="true">+</span><kbd class="key-caps-key">Page Down</kbd></span></span>',
            KeyCaps::html(['Ctrl+PageDown']),
        );
    }

    public function testAPersonOnAMacReadsCmd(): void
    {
        $before = $_SERVER['HTTP_USER_AGENT'] ?? null;
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)';
        try {
            self::assertStringContainsString('<kbd class="key-caps-key">Cmd</kbd>', KeyCaps::html(['Ctrl+A']));
            self::assertStringContainsString('<kbd class="key-caps-key">Ctrl</kbd>', KeyCaps::html(['Ctrl+Space']));
        } finally {
            unset($_SERVER['HTTP_USER_AGENT']);
            if ($before !== null) {
                $_SERVER['HTTP_USER_AGENT'] = $before;
            }
        }
    }

    public function testTwoChordsHaveOrBetween(): void
    {
        self::assertSame(
            '<span class="key-caps"><span class="key-caps-chord"><kbd class="key-caps-key">Backspace</kbd></span>'
            . '<span class="key-caps-or">or</span><span class="key-caps-chord"><kbd class="key-caps-key">Alt</kbd>'
            . '<span class="key-caps-plus" aria-hidden="true">+</span><kbd class="key-caps-key">Up</kbd></span></span>',
            KeyCaps::html(['Backspace', 'Alt+ArrowUp']),
        );
    }

    public function testNoChordShowsTheNoneText(): void
    {
        self::assertSame('<span class="key-caps"><span class="key-caps-none">No Key</span></span>', KeyCaps::html([]));
        self::assertSame('<span class="key-caps"><span class="key-caps-none">Waiting for a Key</span></span>', KeyCaps::html([], 'Waiting for a Key'));
    }

    public function testAPunctuationKeyIsEscaped(): void
    {
        self::assertStringContainsString('<kbd class="key-caps-key">&lt;</kbd>', KeyCaps::html(['Ctrl+<']));
    }
}
