<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Services;

use App\Core\Utils\NameMark;
use App\Config\Config;
use App\Core\Files\HardLinkCount;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\FileUse\FileUseCause;
use App\MediaProcessing\Pipeline\Models\HardLinkPolicy;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;

/**
 * Runs just before a tool edits a file where it stands, which writes wherever the file's
 * links lead.
 *
 * It first refuses a file whose real path {@see WritePolicy::inPlaceVerdictFor()} refuses,
 * such as a link in a library to a file outside every library. It then applies
 * `tasks.hard_link_policy`. A file with one name takes the plain path. Edit a copy gives a
 * linked file a name of its own through {@see FileInstaller::breakHardLink()}, Skip defers it
 * with {@see FileUseCause::HardLink}, and Edit in Place lets the edit reach every name. It
 * runs whether or not the run checks file use, because a link never finishes the way a
 * writer does.
 */
class HardLinkGuard
{
    public const string SETTING = 'tasks.hard_link_policy';

    public function __construct(
        private readonly Config          $config,
        private readonly FileInstaller   $fileInstaller,
        private readonly WritePolicy     $writePolicy,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler   $resultHandler,
    ) {}

    /**
     * Success lets the edit run on the item's real path. A refusal fails with its
     * {@see \App\Core\Files\WriteRefusal} as the reason, in a dry run too, so the dry run
     * reports what a real run does. An in-use no-op carrying {@see FileUseCause::HardLink}
     * as its reason defers the item, and a dry run copies nothing.
     *
     * @return Result<null>
     */
    public function beforeInPlaceEdit(TaskRunFile $taskRunFile, bool $dryRun): Result
    {
        $path = $taskRunFile->getRealPath();
        $verdict = $this->writePolicy->inPlaceVerdictFor($path);
        if ($verdict->isRefused()) {
            return Result::invalidArgumentFailure($verdict->message, LogLevel::Warning, $verdict->refusal)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $links = HardLinkCount::of($path);
        if ($links < 2) {
            return Result::success();
        }

        $policy = HardLinkPolicy::fromStored($this->config->settingString(self::SETTING));
        if ($policy === HardLinkPolicy::Skip) {
            return Result::fileInUseNoOp(sprintf(
                NameMark::fromStars('Skipping "%s": it has %d hard links, and *Hard-Linked Files* is set to *Skip*.'),
                LogText::path($path),
                $links,
            ))->withFailureReason(FileUseCause::HardLink)->withCategory(LogCategory::forClass(self::class));
        }
        if ($policy === HardLinkPolicy::InPlace) {
            $this->logger->verbose(sprintf('Editing "%s" in place, so all %d of its names change.', LogText::name(basename($path)), $links), LogCategory::forClass(self::class));
            return Result::success();
        }
        if ($dryRun) {
            return Result::success();
        }

        return $this->fileInstaller->breakHardLink($taskRunFile)->log($this->resultHandler, __METHOD__);
    }

    /**
     * The deferral a caller returns for the no-op {@see beforeInPlaceEdit()} gave, with that
     * no-op as its cause.
     *
     * @param Result<mixed> $skipped
     * @return Result<never>
     */
    public static function deferral(Result $skipped): Result
    {
        return Result::fileInUseNoOp(NameMark::fromStars('The hard-linked file was skipped, because *Hard-Linked Files* is set to *Skip*.'))
            ->withFailureReason(FileUseCause::HardLink)
            ->withCause($skipped)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The failure a caller returns for a refusal {@see beforeInPlaceEdit()} gave, with the same
     * sentence and reason and that refusal as its cause.
     *
     * @param Result<mixed> $refused
     * @return Result<never>
     */
    public static function refusal(Result $refused): Result
    {
        return Result::invalidArgumentFailure($refused->getMessage(), $refused->getLogLevel(), $refused->getFailureReason())
            ->withCause($refused)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
