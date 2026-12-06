<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Services;

use App\Connections\Registry\Connection;
use App\Connections\Servarr\Updates\ServarrCommandProcessor;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\MediaManager\MediaManagerLibraryRescan;

/**
 * Asks a Sonarr, Radarr or Lidarr connection to rescan every title it holds.
 *
 * Lidarr's `RescanFolders` with no folders rescans every root folder it has. A move shows in
 * the command queue as `MoveSeries`, `MoveMovie` or `MoveArtist`, or their `BulkMove` forms.
 */
final readonly class ServarrLibraryRescan implements MediaManagerLibraryRescan
{
    public function __construct(
        private ServarrConnectionContextFactory $contextFactory,
        private ServarrCommandProcessor         $commandProcessor,
    ) {}

    public function types(): array
    {
        return ['sonarr', 'radarr', 'lidarr'];
    }

    public function rescanLibrary(Connection $connection): Result
    {
        $context = $this->contextFactory->fromConnection($connection);
        if ($context === null) {
            return Result::noOp(LogText::name($connection->name) . ' has no address to send to.', LogLevel::Debug);
        }

        $sent = $this->commandProcessor->rescanEverything($context);
        if ($sent->isFailure()) {
            return $sent;
        }

        return Result::successWithString($context->getEntityLabel(), ReaderMessage::of($sent), $sent->getLogLevel());
    }

    public function runningMove(Connection $connection): Result
    {
        $context = $this->contextFactory->fromConnection($connection);
        if ($context === null) {
            return Result::noOp(LogText::name($connection->name) . ' has no address to ask.', LogLevel::Debug);
        }

        $moves = $this->commandProcessor->unfinishedMoves($context);
        if ($moves->isFailure()) {
            return $moves;
        }

        return Result::successWithString($moves->getValue()[0] ?? '', ReaderMessage::of($moves), LogLevel::Debug);
    }
}
