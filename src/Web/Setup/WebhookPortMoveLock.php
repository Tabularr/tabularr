<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Config\AppDataRoot;
use App\Core\Files\PrivateDataFile;

/**
 * The lock one move of the webhooks Setup added holds, so only one move runs at a time.
 *
 * Update Webhooks on Settings, Status waits for each app to test the new port before it saves, which
 * takes up to 40 seconds for each app. A second click, or a click on the page drawn again after a
 * reload, would otherwise ask the same apps while the first move still runs, write each webhook twice,
 * and leave the first move's new token valid with no app to send it. {@see SetupWebhookPortMove} holds
 * an exclusive `flock()` on a file in the runtime folder for the whole move and runs nothing when it
 * cannot take it at once, and {@see SetupWebhookPortHealthCheck} asks whether it is held, so the page
 * drawn meanwhile shows the move at work. The system releases the lock when its holder ends, by a
 * kill, a restart, or an upgrade, so a move cut short never holds it.
 */
final readonly class WebhookPortMoveLock
{
    /** The file name inside the runtime folder. */
    public const string FILE_NAME = AppDataRoot::WEBHOOK_PORT_MOVE_LOCK;

    public function __construct(private string $path) {}

    /** The lock of the active data root. */
    public static function atDataRoot(): self
    {
        return self::in(AppDataRoot::runtimeDir());
    }

    /** The lock in the runtime folder `$runtimeDir`. */
    public static function in(string $runtimeDir): self
    {
        return new self(rtrim($runtimeDir, '/\\') . '/' . self::FILE_NAME);
    }

    /**
     * Runs `$work` while holding the lock, or returns null without running it when another move holds
     * it. A lock file that cannot be opened runs the work unheld, because a permissions problem in the
     * runtime folder is no reason to leave the webhooks on the old port.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T|null
     */
    public function whileHeld(\Closure $work): mixed
    {
        $handle = $this->open();
        if ($handle === null) {
            return $work();
        }

        try {
            return flock($handle, LOCK_EX | LOCK_NB) ? $work() : null;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** Whether a move holds the lock now. A lock file that cannot be opened is held by nobody. */
    public function isHeld(): bool
    {
        $handle = $this->open();
        if ($handle === null) {
            return false;
        }

        try {
            return !flock($handle, LOCK_EX | LOCK_NB);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** @return resource|null */
    private function open()
    {
        $directory = dirname($this->path);
        if (!is_dir($directory)) {
            @mkdir($directory, 0750, true);
        }
        (new PrivateDataFile())->createEmpty($this->path);
        $handle = @fopen($this->path, 'ce');

        return $handle === false ? null : $handle;
    }
}
