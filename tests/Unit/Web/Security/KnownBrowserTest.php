<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Auth\User;
use App\Web\Http\Request;
use App\Web\Security\AuthMethod;
use App\Web\Security\KnownBrowser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\KnownBrowsers;
use Tests\Support\UnusedTempPath;

/** A browser that signed in here before, recognized only by a cookie this install signed. */
final class KnownBrowserTest extends TestCase
{
    private string $keyPath;

    private ?User $account = null;

    protected function setUp(): void
    {
        $this->account = new User(1, 'owner', 'first hash', 1, null, '', '');
        $this->keyPath = UnusedTempPath::with('known-browser-', '.key');
    }

    protected function tearDown(): void
    {
        UnusedTempPath::sweep($this->keyPath);
    }

    /** A value this install signed names its browser, and keeps the id it was given. */
    public function testASignedValueNamesItsBrowser(): void
    {
        $browser = $this->browser();
        $value = $browser->value(null);
        self::assertNotNull($value);

        $id = $browser->idFrom($this->request($value));

        self::assertNotNull($id);
        self::assertSame($value, $browser->value($id));
        self::assertSame($id, $this->browser()->idFrom($this->request($value)), 'another worker reads the same key');
    }

    /** A changed id, a changed signature, another install's cookie and a missing key all read as unknown. */
    public function testAnythingElseIsAnUnknownBrowser(): void
    {
        $browser = $this->browser();
        $value = (string) $browser->value(null);
        [$id, $mac] = explode('.', $value);
        $other = UnusedTempPath::with('known-browser-other-', '.key');

        try {
            self::assertNull($browser->idFrom($this->request(str_repeat('0', 32) . '.' . $mac)));
            self::assertNull($browser->idFrom($this->request($id . '.' . str_repeat('0', 64))));
            self::assertNull($browser->idFrom($this->request('not a cookie')));
            self::assertNull($browser->idFrom(new Request('POST', '/login')));
            self::assertNull(KnownBrowsers::at($other)->idFrom($this->request($value)), 'an install without a key knows no browser');
            self::assertFileDoesNotExist($other, 'reading creates no key');
        } finally {
            UnusedTempPath::sweep($other);
        }
    }

    /**
     * The sign-in and the current password on the settings pages both read the cookie, so it
     * goes to every path under either method, Lax under Basic and Strict under Forms.
     */
    public function testTheCookieGoesToEveryPathUnderEitherMethod(): void
    {
        $basic = KnownBrowser::options(true, AuthMethod::Basic);
        $forms = KnownBrowser::options(false, AuthMethod::Forms);

        self::assertSame(['/', 'Lax', true, true], [$basic['path'], $basic['samesite'], $basic['secure'], $basic['httponly']]);
        self::assertSame(['/', 'Strict', false, true], [$forms['path'], $forms['samesite'], $forms['secure'], $forms['httponly']]);
        self::assertGreaterThan(time() + 399 * 86400, $basic['expires']);
    }

    /**
     * A change to the account's password or name voids each cookie signed before it, however it
     * reached the database, and the browser that made the change keeps its id.
     */
    #[DataProvider('changedAccounts')]
    public function testAChangedAccountVoidsEveryCookieSignedBefore(User $changed): void
    {
        $browser = $this->browser();
        $other = (string) $browser->value(null);
        $saver = (string) $browser->value(null);
        $saverId = $browser->idFrom($this->request($saver));
        self::assertNotNull($saverId);

        $this->account = $changed;

        self::assertNull($browser->idFrom($this->request($other)));
        self::assertNull($browser->idFrom($this->request($saver)));
        $reissued = (string) $browser->value($saverId);
        self::assertNotSame($saver, $reissued);
        self::assertSame($saverId, $this->browser()->idFrom($this->request($reissued)), 'another worker reads the same account');
    }

    /** @return array<string, array{User}> */
    public static function changedAccounts(): array
    {
        return [
            'a new password' => [new User(1, 'owner', 'second hash', 2, null, '', '')],
            'a new name' => [new User(1, 'renamed', 'first hash', 2, null, '', '')],
            'a restored backup, whose session generation is the same' => [new User(1, 'owner', 'restored hash', 1, null, '', '')],
        ];
    }

    /** Signing in and out again changes neither, so the browser stays known. */
    public function testASessionGenerationAloneKeepsTheBrowsersKnown(): void
    {
        $value = (string) $this->browser()->value(null);

        $this->account = new User(1, 'owner', 'first hash', 7, 'now', '', '');

        self::assertNotNull($this->browser()->idFrom($this->request($value)));
    }

    /** Without an account nobody signed in, so nobody is known and no cookie is made. */
    public function testNoAccountKnowsNobody(): void
    {
        $value = (string) $this->browser()->value(null);

        $this->account = null;

        self::assertNull($this->browser()->idFrom($this->request($value)));
        self::assertNull($this->browser()->value(null));
    }

    /**
     * A browser sends the cookie of the longer path first, so a stale one an older version
     * scoped to /login must not hide the current one at /.
     */
    public function testAStaleCookieSentFirstDoesNotHideTheCurrentOne(): void
    {
        $browser = $this->browser();
        $stale = (string) $browser->value(null);
        $this->account = new User(1, 'owner', 'second hash', 2, null, '', '');
        $current = (string) $browser->value(null);

        $request = new Request('POST', '/login', [], ['Cookie' => KnownBrowser::COOKIE . '=' . $stale . '; ' . KnownBrowser::COOKIE . '=' . $current]);

        self::assertSame(explode('.', $current)[0], $browser->idFrom($request));
    }

    private function browser(): KnownBrowser
    {
        return KnownBrowsers::at($this->keyPath, KnownBrowsers::users($this->account));
    }

    private function request(string $cookie): Request
    {
        return new Request('POST', '/login', [], ['Cookie' => KnownBrowser::COOKIE . '=' . $cookie]);
    }
}
