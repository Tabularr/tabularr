<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Config\AppDataRoot;

/**
 * The ticket that lets a browser download one file it was allowed to download a moment ago.
 *
 * A backup holds the whole database, so asking for one checks the current password while sign-in
 * is on, as an encrypted settings file does. The answer to that request is not the file, because a
 * database can be gigabytes and a script that holds it in the page's memory before saving it fails
 * on a large one. The answer is the address of the file with this ticket, and the browser then saves
 * the file from that address as it saves any download, a piece at a time.
 *
 * The ticket names what it opens, such as one backup, and the session it was issued to, and it
 * opens that file for every request of that session for a minute. A download manager asks for the
 * file again a moment after the browser, often in several requests at once that each ask for a
 * range of bytes, and a download that broke off asks for the rest, so a ticket that opened its file
 * once would refuse them. The ticket is the expiry, a nonce, and an HMAC of both, the name, and a
 * hash of the session ID under a key in the runtime directory, so any worker checks it and nothing
 * is written when it is used. The address alone still needs the signed-in browser it was issued
 * to, and it opens nothing after its minute.
 */
class DownloadTicket
{
    /** The file name of the signing key under the runtime directory. */
    public const string KEY_FILE = AppDataRoot::DOWNLOAD_TICKET_KEY;

    /**
     * The folder under the runtime directory where a version that opened a file once for each
     * ticket left a mark for each ticket used. Nothing writes it now, and the Windows data
     * deletion still removes the folder an install of such a version has.
     */
    public const string USED_DIRECTORY = AppDataRoot::DOWNLOAD_TICKETS_USED_FOLDER;

    /** How long a ticket is accepted, in seconds. */
    public const int LIFETIME_SECONDS = 60;

    private readonly RuntimeKeyFile $keyFile;

    public function __construct(string $keyPath)
    {
        $this->keyFile = new RuntimeKeyFile($keyPath);
    }

    /**
     * A fresh ticket for `$subject`, such as `backup:12`, that opens it only for the session
     * `$sessionId`, or '' when no key can be had.
     */
    public function issue(string $subject, #[\SensitiveParameter] string $sessionId, ?int $now = null): string
    {
        $key = $this->keyFile->key(true);
        if ($key === null) {
            return '';
        }
        $expires = (string) (($now ?? time()) + self::LIFETIME_SECONDS);
        $nonce = bin2hex(random_bytes(16));

        return $expires . '.' . $nonce . '.' . self::sign($subject, $sessionId, $expires, $nonce, $key);
    }

    /**
     * Whether `$ticket` is one this install signed for `$subject` and the session `$sessionId`
     * and has not expired, so it opens its file for this request.
     */
    public function opens(#[\SensitiveParameter] string $ticket, string $subject, #[\SensitiveParameter] string $sessionId, ?int $now = null): bool
    {
        if (preg_match('/\A(\d{1,12})\.([a-f0-9]{32})\.([a-f0-9]{64})\z/', trim($ticket), $parts) !== 1 || (int) $parts[1] < ($now ?? time())) {
            return false;
        }
        $key = $this->keyFile->key(false);

        return $key !== null && hash_equals(self::sign($subject, $sessionId, $parts[1], $parts[2], $key), $parts[3]);
    }

    /**
     * The signature, under a label of its own so no other signature under the key matches. The
     * session ID goes in as a hash, so no part of it is kept or compared in the clear.
     */
    private static function sign(string $subject, #[\SensitiveParameter] string $sessionId, string $expires, string $nonce, #[\SensitiveParameter] string $key): string
    {
        return hash_hmac('sha256', 'download|' . $subject . '|' . hash('sha256', $sessionId) . '|' . $expires . '|' . $nonce, $key);
    }
}
