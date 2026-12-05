<?php

declare(strict_types=1);

namespace App\Web\Security;

/**
 * The address a page served to the desktop shell calls the shell on, which the page's
 * `connect-src` grants that page alone.
 *
 * Tauri sends each call a page makes to the shell as a fetch to the shell's own address,
 * `http://ipc.localhost` in the Windows window and `ipc://localhost` in WebKit's windows on macOS
 * and Linux. Under `connect-src 'self'` the page's policy refuses each such fetch, and Tauri then
 * falls back to posting a message, so the window works while its console logs every refusal.
 *
 * The shell adds {@see self::USER_AGENT_TOKEN} to its webview's user agent, and a request that
 * carries it from this computer, by the rule {@see LoopbackRelay::isOnThisComputer()} holds, is the
 * shell's. In a plain browser `http://ipc.localhost` is a web server on this computer like any
 * other, so a browser, here or on another computer, keeps the strict policy, and so does a request
 * that carries the word from another computer or through a relay on this one that LoopbackRelay
 * spots. A browser that sends the word on purpose widens only its own page's policy, which it could
 * change anyway.
 */
final class DesktopShellIpc
{
    /** The word the shell adds to its webview's user agent. `desktop/src/user_agent.rs` adds it. */
    public const string USER_AGENT_TOKEN = 'TabularrDesktop';

    /** The shell's address in the Windows window, where WebView2 reaches a custom protocol over HTTP. */
    public const string WINDOWS_SOURCE = 'http://ipc.localhost';

    /** The shell's address in WebKit's windows, on macOS and Linux, as a scheme source. */
    public const string WEBKIT_SOURCE = 'ipc:';

    /**
     * The source `connect-src` adds for this request, or '' for every client but the shell.
     *
     * @param string $userAgent The request's `User-Agent`.
     * @param bool $onThisComputer Whether the request comes from this computer, as
     *                             {@see LoopbackRelay::isOnThisComputer()} decides it, so a
     *                             visitor a relay on this computer brings in is not the shell.
     */
    public static function connectSource(string $userAgent, bool $onThisComputer): string
    {
        if (!$onThisComputer || !in_array(self::USER_AGENT_TOKEN, preg_split('/\s+/', trim($userAgent)) ?: [], true)) {
            return '';
        }

        return str_contains($userAgent, 'Windows NT') ? self::WINDOWS_SOURCE : self::WEBKIT_SOURCE;
    }
}
