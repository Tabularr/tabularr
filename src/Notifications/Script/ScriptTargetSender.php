<?php

declare(strict_types=1);

namespace App\Notifications\Script;

use App\Config\SettingsRegistry;
use App\Core\DataFolder\HandFilledFolder;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Notifications\NotificationDelivery;
use App\Notifications\NotificationProcessRun;
use App\Notifications\NotificationTarget;
use App\Notifications\NotificationTargetRepository;
use App\Notifications\ProcessNotificationTargetSender;

/**
 * Runs the file a Script target names from the data folder's scripts, once per delivery.
 *
 * The file is resolved through {@see HandFilledFolder}, which refuses a subfolder, `..` and a
 * link out of the folder, and runs only while it matches the fingerprint stored when the
 * target was switched on. A file that changed switches its target off and is not run. A run
 * takes no arguments, starts in the folder, reads the envelope on standard input and the
 * variables of {@see ScriptEnvironment}, and delivers on exit code 0.
 */
final class ScriptTargetSender implements ProcessNotificationTargetSender
{
    /** The target setting holding its time limit in seconds. */
    public const string SETTING_TIME_LIMIT = 'timeLimitSeconds';

    private readonly HostPlatform $platform;

    public function __construct(
        private readonly HandFilledFolder $folder,
        private readonly ScriptProcess $process,
        private readonly NotificationTargetRepository $targets,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        ?HostPlatform $platform = null,
    ) {
        $this->platform = $platform ?? HostPlatform::current();
    }

    /** The folder a Script target picks its file from, which the Notifications page lists. */
    public function folder(): HandFilledFolder
    {
        return $this->folder;
    }

    public function timeLimitSeconds(NotificationTarget $target): int
    {
        return self::clampTimeLimit($target->settings[self::SETTING_TIME_LIMIT] ?? null);
    }

    /**
     * A time limit as a target stores it, inside 1 s and
     * {@see SettingsRegistry::NOTIFICATIONS_SCRIPT_TIMEOUT_MAX_SECONDS}, with the default for
     * a value that is not a number.
     */
    public static function clampTimeLimit(mixed $value): int
    {
        $seconds = Cast::toIntOrNull($value) ?? SettingsRegistry::NOTIFICATIONS_SCRIPT_TIMEOUT_SECONDS;

        return max(1, min(SettingsRegistry::NOTIFICATIONS_SCRIPT_TIMEOUT_MAX_SECONDS, $seconds));
    }

    public function refusal(NotificationTarget $target): ?string
    {
        $command = $this->command($target);

        return $command->isFailure() ? $command->getMessage() : null;
    }

    /**
     * The fingerprint of the file the target names as it is on disk now, which switching the
     * target on approves.
     *
     * @return Result<string>
     */
    public function fingerprint(NotificationTarget $target): Result
    {
        if ($target->scriptName === null || $target->scriptName === '') {
            return $this->noScript($target);
        }

        return $this->folder->fingerprint($target->scriptName);
    }

    /** Whether the target is on and its file no longer matches the fingerprint it was switched on with. */
    public function hasChanged(NotificationTarget $target): bool
    {
        if (!$target->isEnabled || $target->scriptSha256 === null) {
            return false;
        }
        $now = $this->fingerprint($target);

        return $now->isSuccess() && !hash_equals($target->scriptSha256, $now->getValue());
    }

    /** @return Result<NotificationProcessRun> */
    public function run(NotificationTarget $target, NotificationDelivery $delivery): Result
    {
        $command = $this->command($target);
        if ($command->isFailure()) {
            return $command;
        }
        $name = (string) $target->scriptName;
        $now = $this->folder->fingerprint($name);
        if ($now->isFailure()) {
            return $now;
        }
        if ($target->scriptSha256 === null || !hash_equals($target->scriptSha256, $now->getValue())) {
            return $this->switchOff($target, $name);
        }

        return $this->process->run(
            $command->getValue(),
            $name,
            $this->folder->path(),
            $delivery->body,
            ScriptEnvironment::forEnvelope($delivery->body),
            $this->timeLimitSeconds($target),
        );
    }

    /** The sentence that says a target was switched off because its file changed. */
    public static function changedSentence(NotificationTarget $target): string
    {
        return $target->name . ' was switched off because its script, ' . $target->scriptName . ', changed.';
    }

    /** @return Result<\App\Core\Process\CommandLine> */
    private function command(NotificationTarget $target): Result
    {
        if ($target->scriptName === null || $target->scriptName === '') {
            return $this->noScript($target);
        }
        $path = $this->folder->resolve($target->scriptName);
        if ($path->isFailure()) {
            return $path;
        }

        return ScriptCommand::forFile($target->scriptName, $path->getValue(), $this->platform);
    }

    /**
     * Switches off a target whose file changed, and answers why the delivery was not run.
     *
     * @return Result<never>
     */
    private function switchOff(NotificationTarget $target, string $name): Result
    {
        $message = self::changedSentence($target) . ' Switch it on again to run the new version.';
        if ($target->scriptSha256 !== null) {
            $this->targets->switchOffChangedScript($target->id, $target->scriptSha256)->log($this->resultHandler, __METHOD__);
            $this->logger->warning($message, LogCategory::forClass(self::class));
        }

        return Result::invalidArgumentFailure($message, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<never> */
    private function noScript(NotificationTarget $target): Result
    {
        return Result::invalidArgumentFailure('The script target "' . LogText::name($target->name) . '" names no script.', LogLevel::Notice)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
