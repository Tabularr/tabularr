<?php

declare(strict_types=1);

namespace App\Tasks\Housekeeping;

use App\Auth\SessionDataDecoder;
use App\Auth\SessionLifetime;
use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Connections\Registry\SignIn\HeldSignIns;
use App\Core\Files\FileRead;
use App\Core\Files\PhpErrorMessage;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use Closure;

/**
 * Expires abandoned PHP session files from the app's own session directory.
 *
 * Every file is kept for {@see SettingsRegistry::SESSION_FILE_TTL_SECONDS} after its last
 * request. A file that holds a sign-in is kept past that until the deadline
 * {@see SessionLifetime} gives it, which is the deadline the sign-in pages promise. A sign-in
 * with no deadline, and a file this cannot read, is kept for `security.remember_me_days`
 * after its last request, because closing the browser drops its cookie and leaves the file.
 *
 * It is the only collector of session files. {@see \App\Web\WebKernel::applySessionCookiePolicy()}
 * sets `session.gc_probability` to 0, because PHP's collector judges by
 * `session.gc_maxlifetime`, whose default of 24 minutes ends the session of an open tab that
 * is only listening to Mercure. Which php.ini a runtime loads varies by platform, and the
 * bundled FrankenPHP loads none, so the setting is made in code.
 *
 * {@see \App\Web\WebKernel::resolveWritableSessionSavePath()} points `session.save_path` at
 * `runtime/sessions`, so the app does not depend on a writable system location. That also
 * takes the files out of reach of the cron job Debian runs against its own session
 * directory.
 *
 * It is scoped to `sess_*`, PHP's own naming, and to the app's runtime directory alone. The
 * other two candidates {@see \App\Web\WebKernel} may fall back to are deliberately left
 * alone: a system temp directory belongs to the operating system, which cleans it, and a
 * path an administrator configured in php.ini belongs to them.
 *
 * A file may hold sign-ins of the connection dialog, each a session on a media server. Those
 * whose time is up leave a file that stays, and all of them end with a file that goes, through
 * {@see HeldSignIns}. A page load does the same for a browser that comes back, so this reaches
 * the one that never did.
 *
 * It owns no cadence. The Clean Up Tabularr Data schedule triggers {@see run()}.
 */
class SessionFileSweeper
{
    /** The session variables that hold the connection dialog's sign-ins. */
    private const array SIGN_IN_LISTS = [HeldSignIns::SIGN_INS, HeldSignIns::GRANTS];

    /** @var Closure(): int */
    private readonly Closure $now;

    /**
     * The clock is optional so a test can hold "now" still across the file it ages and the
     * sweep that judges it. PHP-DI leaves an optional parameter at its default.
     *
     * @param (callable(): int)|null $now Wall-clock seconds since the epoch.
     */
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly Config $config,
        private readonly ResultHandler $resultHandler,
        private readonly HeldSignIns $heldSignIns,
        ?callable $now = null,
    ) {
        $this->now = $now !== null ? Closure::fromCallable($now) : static fn(): int => time();
    }

    /**
     * @return Result<int> session files deleted
     */
    public function run(): Result
    {
        $directory = AppDataRoot::runtimeDir() . DIRECTORY_SEPARATOR . AppDataRoot::SESSIONS_FOLDER;
        if (!is_dir($directory)) {
            return Result::successWithInt(0, 'No session folder to sweep.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $now = ($this->now)();
        $cutoff = $now - SettingsRegistry::SESSION_FILE_TTL_SECONDS;
        $lifetime = new SessionLifetime(
            $this->config->settingInt('security.session_idle_minutes'),
            $this->config->settingInt('security.session_max_age_days'),
        );
        $signedInTtl = max(
            SettingsRegistry::SESSION_FILE_TTL_SECONDS,
            $this->config->settingInt('security.remember_me_days') * 86400,
        );
        $deleted = 0;
        $kept = 0;

        foreach ((array) glob($directory . DIRECTORY_SEPARATOR . 'sess_*') as $path) {
            if (!is_string($path) || !is_file($path)) {
                continue;
            }

            $mtime = @filemtime($path);
            if ($mtime === false) {
                $kept++;
                continue;
            }

            $session = $this->sessionIn($path);
            $signedInUntil = $mtime >= $cutoff ? $now : self::keptUntil($session, $mtime, $lifetime, $signedInTtl);
            if ($signedInUntil !== null && $signedInUntil >= $now) {
                $kept++;
                if ($session !== null) {
                    $this->endExpiredSignIns($path, $mtime, $session, $now);
                }
                continue;
            }

            if (@unlink($path)) {
                $deleted++;
                foreach (self::SIGN_IN_LISTS as $list) {
                    $this->heldSignIns->end($list, HeldSignIns::entries($session ?? [], $list));
                }
                continue;
            }

            $this->logger->debug('Could not delete session file: ' . LogText::path($path), LogCategory::forClass(self::class));
        }

        return Result::successWithInt($deleted, sprintf(
            'Deleted %s; %d still active.',
            CountFormatter::withNoun($deleted, 'expired session file', 'expired session files'),
            $kept,
        ), $deleted > 0 ? LogLevel::Info : LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The session's variables, or null when the file cannot be read or decoded.
     *
     * @return array<string, mixed>|null
     */
    private function sessionIn(string $path): ?array
    {
        $data = @file_get_contents($path);
        if ($data === false) {
            $this->logger->debug('Could not read session file: ' . LogText::path($path), LogCategory::forClass(self::class));
            return null;
        }

        $decoded = SessionDataDecoder::decode($data)->log($this->resultHandler, __METHOD__);

        return $decoded->isFailure() ? null : $decoded->getValue();
    }

    /**
     * When a signed-in session's file may go, or null when the file holds no sign-in.
     *
     * A file that cannot be read or decoded counts as a sign-in without a deadline, so a
     * fault here keeps a session rather than signing someone out.
     *
     * @param array<string, mixed>|null $session
     */
    private static function keptUntil(#[\SensitiveParameter] ?array $session, int $mtime, SessionLifetime $lifetime, int $signedInTtl): ?int
    {
        if ($session === null) {
            return $mtime + $signedInTtl;
        }
        if (!SessionLifetime::isSignedIn($session)) {
            return null;
        }

        return $lifetime->deadline($session) ?? $mtime + $signedInTtl;
    }

    /**
     * Takes the connection sign-ins whose time is up out of a file that stays, and ends each.
     *
     * The file is rewritten under the lock PHP's session handler takes, from what it holds once
     * locked, and keeps its time, which is the session's last request. A session in use is left
     * to its own next page load.
     *
     * @param array<string, mixed> $session the file's variables as read before the lock
     */
    private function endExpiredSignIns(string $path, int $mtime, #[\SensitiveParameter] array $session, int $now): void
    {
        if (array_filter(self::SIGN_IN_LISTS, static fn(string $list): bool => HeldSignIns::expired($session, $list, $now) !== []) === []) {
            return;
        }

        $handle = @fopen($path, 'r+b');
        if ($handle === false || !flock($handle, LOCK_EX | LOCK_NB)) {
            $this->logger->debug('Session file is in use, so its expired sign-ins wait for its next page load: ' . LogText::path($path), LogCategory::forClass(self::class));
            if ($handle !== false) {
                fclose($handle);
            }
            return;
        }

        $ended = [];
        try {
            $bytes = FileRead::bytes($handle, SettingsRegistry::TOOL_OUTPUT_MAX_BYTES);
            if ($bytes === null || strlen($bytes) !== (fstat($handle)['size'] ?? null)) {
                $this->logger->warning('Could not read session file: ' . LogText::path($path) . ': ' . PhpErrorMessage::last('it changed or is too large'), LogCategory::forClass(self::class));

                return;
            }
            $decoded = SessionDataDecoder::decode($bytes)->log($this->resultHandler, __METHOD__);
            if ($decoded->isFailure()) {
                return;
            }
            $locked = $decoded->getValue();
            foreach (self::SIGN_IN_LISTS as $list) {
                $ended[$list] = HeldSignIns::expired($locked, $list, $now);
                if ($ended[$list] !== []) {
                    $locked[$list] = array_diff_key(HeldSignIns::entries($locked, $list), $ended[$list]);
                }
            }
            $encoded = '';
            foreach ($locked as $name => $value) {
                $encoded .= $name . '|' . serialize($value);
            }
            rewind($handle);
            if (!@ftruncate($handle, 0) || @fwrite($handle, $encoded) !== strlen($encoded)) {
                $this->logger->warning('Could not rewrite session file: ' . LogText::path($path), LogCategory::forClass(self::class));
            }
        } finally {
            fclose($handle);
            @touch($path, $mtime);
        }
        foreach ($ended as $list => $entries) {
            $this->heldSignIns->end($list, $entries);
        }
    }
}
