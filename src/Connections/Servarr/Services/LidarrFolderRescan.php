<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Services;

use App\Config\Model\PathMapper;
use App\Connections\Registry\ConnectionNotAsked;
use App\Connections\Registry\ConnectionRunWatch;
use App\Connections\Servarr\Models\ServarrFolderRef;
use App\Connections\Servarr\Updates\ServarrCommandProcessor;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\MediaManager\MediaManagerTitleRescan;
use App\MediaManager\Models\MediaManagerTitle;

/**
 * Rescans the title folder Lidarr holds, the only granularity its rescan command offers.
 *
 * {@see ServarrTitleCommands} leaves Lidarr unserved, because it works by item id and Lidarr's
 * `RescanFolders` command takes paths instead. This maps the title's local path to Lidarr's own
 * path vocabulary, the way {@see \App\Connections\Servarr\Updates\LidarrUpdateProcessor} does for
 * a moved artist, and waits on the same command endpoint {@see ServarrCommandProcessor} uses for
 * Sonarr and Radarr.
 */
final readonly class LidarrFolderRescan implements MediaManagerTitleRescan
{
    public function __construct(
        private ServarrContextProcessor $contextProcessor,
        private ServarrCommandProcessor $commandProcessor,
        /**
         * The open run over files, which asks a Lidarr that did not answer, or that the connection
         * monitor holds unavailable, nothing more. Optional for the tests, and the container names it.
         */
        private ?ConnectionRunWatch $runWatch = null,
    ) {}

    public function types(): array
    {
        return ['lidarr'];
    }

    public function resolveTitle(string $titlePath): Result
    {
        $context = $this->contextProcessor->create($titlePath);
        if ($context === null || !$context->isLidarr()) {
            return Result::noOp('No Lidarr connection covers "' . LogText::path($titlePath) . '".');
        }
        // The run's closing line names the connection and why, once.
        if ($this->runWatch?->mayAsk($context->getConnectionKey()) === false) {
            $sentence = $this->runWatch->briefly($context->getConnectionKey());

            return Result::commandFailure($sentence !== '' ? $sentence : LogText::name($context->label()) . ' could not be asked.', LogLevel::Debug)->withFailureReason(ConnectionNotAsked::NotAsked);
        }

        return Result::successWithObject(new ServarrFolderRef($context, $titlePath));
    }

    public function rescanAndWait(MediaManagerTitle $title, bool $mayAddTitles): Result
    {
        if (!$title instanceof ServarrFolderRef) {
            return self::notResolvedHere($title);
        }

        $mapper = new PathMapper($title->context->getPathMappings());
        $folders = array_values(array_unique(array_filter(array_map(
            PathNormalizer::normalize(...),
            $mapper->toRemoteCandidates($title->titlePath),
        ), static fn(string $folder): bool => $folder !== '')));
        if ($folders === []) {
            return Result::invalidArgumentFailure('No remote folder maps to "' . LogText::path($title->titlePath) . '".', LogLevel::Error);
        }

        return $this->commandProcessor->rescanFoldersAndWait($title->context, $folders, $mayAddTitles);
    }

    /** @return Result<never> */
    private static function notResolvedHere(MediaManagerTitle $title): Result
    {
        return Result::invalidArgumentFailure('A ' . $title->type() . ' title was not resolved by Lidarr.', LogLevel::Error);
    }
}
