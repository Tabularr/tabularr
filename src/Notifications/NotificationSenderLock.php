<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Config\AppDataRoot;

/**
 * Keeps a second sender process from starting while one runs.
 *
 * It is an advisory `flock()` on a file under the runtime directory, which the OS releases
 * when the holder dies, so a crashed sender never holds back the next one. It is an economy
 * rather than the guarantee. A data root where `flock()` does not lock, such as some NFS
 * mounts, lets two senders run, and the claim each takes on a delivery in
 * {@see NotificationDeliveryRepository::claim()} still sends each delivery once.
 */
class NotificationSenderLock
{
    public const string FILE_NAME = AppDataRoot::NOTIFICATIONS_LOCK;

    /** @var resource|null Held while this process is the sender. */
    private $handle = null;

    public function __construct(private readonly string $path) {}

    public static function atDefaultPath(): self
    {
        return new self(AppDataRoot::runtimeDir() . '/' . self::FILE_NAME);
    }

    /**
     * Takes the lock without waiting, and returns whether this process now holds it.
     *
     * A lock file that cannot be opened answers true, because refusing to send when the
     * runtime directory is unwritable turns a permissions problem into lost notifications,
     * and the claims still keep two senders apart.
     */
    public function tryAcquire(): bool
    {
        if ($this->handle !== null) {
            return true;
        }
        $handle = $this->open();
        if ($handle === null) {
            return true;
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return false;
        }
        $this->handle = $handle;

        return true;
    }

    public function release(): void
    {
        if ($this->handle === null) {
            return;
        }
        flock($this->handle, LOCK_UN);
        fclose($this->handle);
        $this->handle = null;
    }

    /**
     * Whether another process holds the lock now.
     *
     * It tries the lock without waiting and gives it straight back, so the answer is a
     * snapshot. A start that races anyway is harmless, because the new sender takes the same
     * lock and exits when it loses.
     */
    public function isHeldByAnother(): bool
    {
        if ($this->handle !== null) {
            return false;
        }
        $handle = $this->open();
        if ($handle === null) {
            return false;
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return true;
        }
        flock($handle, LOCK_UN);
        fclose($handle);

        return false;
    }

    /** @return resource|null */
    private function open()
    {
        $dir = dirname($this->path);
        if (!is_dir($dir) && !@mkdir($dir, 0o777, true) && !is_dir($dir)) {
            return null;
        }
        $handle = @fopen($this->path, 'c');

        return is_resource($handle) ? $handle : null;
    }
}
