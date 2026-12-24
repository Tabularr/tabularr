<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\MediaManager\Models\MediaManagerTitle;

/**
 * Resolves a title folder to the title its media manager holds, and rescans it, through the
 * {@see MediaManagerTitleRescan} of the connection that covers the folder.
 *
 * A folder no media manager covers, and one whose media manager cannot rescan a whole title,
 * are no-ops, because the caller has nothing to ask.
 */
final readonly class MediaManagerTitles
{
    public function __construct(
        private MediaManagerPathContexts $pathContexts,
        private MediaManagerTitleRescans $rescans,
        private LoggerInterface          $logger,
    ) {}

    /**
     * The title a title folder belongs to. See {@see MediaManagerTitleRescan::resolveTitle()}.
     *
     * @return Result<MediaManagerTitle>
     */
    public function resolveTitle(string $titlePath): Result
    {
        $context = $this->pathContexts->contextFor($titlePath);
        if ($context === null) {
            $this->logger->debug('Skipping resolveTitle for unsupported media path: ' . LogText::path($titlePath), LogCategory::forClass(self::class));
            return Result::noOp('No media manager connection covers "' . LogText::path($titlePath) . '".');
        }

        $rescan = $this->rescans->forType($context->type);
        if ($rescan === null) {
            return Result::noOp(ConnectionTypeCatalog::label($context->type) . ' does not support title rescans, so "' . LogText::path($titlePath) . '" is left alone.');
        }

        return $rescan->resolveTitle($titlePath);
    }

    /**
     * Rescans the title and waits. See {@see MediaManagerTitleRescan::rescanAndWait()}.
     *
     * @return Result<mixed>
     */
    public function rescanAndWait(MediaManagerTitle $title, bool $mayAddTitles): Result
    {
        $rescan = $this->rescans->forType($title->type());
        if ($rescan === null) {
            return Result::invalidArgumentFailure(ConnectionTypeCatalog::label($title->type()) . ' cannot rescan a title.');
        }

        return $rescan->rescanAndWait($title, $mayAddTitles);
    }
}
