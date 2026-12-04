<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Core\Files\FolderListing;

/**
 * The ticket that lets a browser download one file it was allowed to download a moment ago.
 *
 * A backup holds the whole database, so asking for one checks the current password while sign-in
 * is on, as an encrypted settings file does. The answer to that request is not the file, because a
 * database can be gigabytes and a script that holds it in the page's memory before saving it fails
 * on a large one. The answer is the address of the file with this ticket, and the browser then saves
 * the file from that address as it saves any download, a piece at a time.
 *
 * The ticket names what it opens, such as one backup, and the session it was issued to, and it is
 * accepted for a minute and opens its file only once, though a HEAD request, which carries no file,
 * is answered without using it up. It is the expiry, a nonce, and an HMAC of both, the name, and
 * a hash of the session ID under a key in the runtime directory, so any worker checks it. A ticket
 * that opened its file leaves an empty file named by its expiry and nonce in {@see USED_DIRECTORY},
 * which an exclusive create makes, so a second use in any worker or process finds it and is
 * refused. The marks are swept once their tickets have expired, because a ticket past its expiry
 * opens nothing anyway. The address alone still needs a signed-in browser, as every page does.
 */
class DownloadTicket
{
    /** The file name of the signing key under the runtime directory. */
    public const string KEY_FILE = 'download-ticket.key';

    /** The folder under the runtime directory that holds a mark for each ticket that was used. */
    public const string USED_DIRECTORY = 'download-tickets-used';

    /** How long a ticket is accepted, in seconds. */
    public const int LIFETIME_SECONDS = 60;

    private readonly RuntimeKeyFile $keyFile;

    public function __construct(string $keyPath, private readonly string $usedDirectory)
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
     * Whether `$ticket` is one this install signed for `$subject` and the session `$sessionId`,
     * has not expired, and was not used before, and marks it used when it opens the file.
     *
     * A ticket that cannot be marked opens nothing, so a runtime folder that cannot be written
     * refuses every download rather than let one ticket open its file twice.
     */
    public function redeem(#[\SensitiveParameter] string $ticket, string $subject, #[\SensitiveParameter] string $sessionId, ?int $now = null): bool
    {
        $now ??= time();
        $parts = $this->signedParts($ticket, $subject, $sessionId, $now);

        return $parts !== null && $this->markUsed($parts[0], $parts[1], $now);
    }

    /**
     * Whether `$ticket` would open its file now, without using it up, for a request that carries
     * no file, such as the HEAD request a download manager sends before the download.
     */
    public function admits(#[\SensitiveParameter] string $ticket, string $subject, #[\SensitiveParameter] string $sessionId, ?int $now = null): bool
    {
        $parts = $this->signedParts($ticket, $subject, $sessionId, $now ?? time());

        return $parts !== null && !is_file($this->usedDirectory . '/' . $parts[0] . '.' . $parts[1]);
    }

    /**
     * The expiry and the nonce of `$ticket` when this install signed it for `$subject` and the
     * session `$sessionId` and it has not expired, or null.
     *
     * @return array{string, string}|null
     */
    private function signedParts(#[\SensitiveParameter] string $ticket, string $subject, #[\SensitiveParameter] string $sessionId, int $now): ?array
    {
        if (preg_match('/\A(\d{1,12})\.([a-f0-9]{32})\.([a-f0-9]{64})\z/', trim($ticket), $parts) !== 1 || (int) $parts[1] < $now) {
            return null;
        }
        $key = $this->keyFile->key(false);

        return $key !== null && hash_equals(self::sign($subject, $sessionId, $parts[1], $parts[2], $key), $parts[3]) ? [$parts[1], $parts[2]] : null;
    }

    /** Leaves the mark of a ticket, and says whether it is the first; it sweeps the expired marks first. */
    private function markUsed(string $expires, string $nonce, int $now): bool
    {
        if (!is_dir($this->usedDirectory) && !@mkdir($this->usedDirectory, 0700, true) && !is_dir($this->usedDirectory)) {
            return false;
        }
        foreach (FolderListing::scan($this->usedDirectory) ?: [] as $name) {
            if (preg_match('/\A(\d{1,12})\.[a-f0-9]{32}\z/', $name, $mark) === 1 && (int) $mark[1] < $now) {
                @unlink($this->usedDirectory . '/' . $name);
            }
        }
        $handle = @fopen($this->usedDirectory . '/' . $expires . '.' . $nonce, 'x');
        if ($handle === false) {
            return false;
        }
        fclose($handle);

        return true;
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
