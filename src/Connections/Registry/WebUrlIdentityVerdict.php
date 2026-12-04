<?php

declare(strict_types=1);

namespace App\Connections\Registry;

/**
 * What a {@see ConnectionWebIdentity} check was able to establish about a Web URL.
 *
 * There are three cases rather than two, and the third matters. A URL this server could
 * not reach is Unknown and never a failure. The Web URL is the address the user opens in
 * their own browser, and it may resolve only on their LAN, only through a VPN, or only from
 * the machine in front of them. Collapsing Unknown into a failure turns every one of those
 * good configurations into a red error.
 */
enum WebUrlIdentityVerdict: string
{
    /** It answered, and it answered as the service the connection claims to be. */
    case Confirmed = 'confirmed';

    /**
     * It answered, and it is something else. This is the one verdict worth interrupting
     * for. A Sonarr and a Radarr sit on the same host a port apart, so pointing a
     * connection at its neighbor is easy and produces links that open the wrong app.
     */
    case Mismatch = 'mismatch';

    /** No answer, or an answer that names nothing. Reported as a note, never a fault. */
    case Unknown = 'unknown';
}
