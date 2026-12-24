<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Updates;

use App\Connections\Registry\ConnectionFailure;
use App\Connections\Servarr\Clients\ServarrCommandClient;
use App\Connections\Servarr\Clients\ServarrCommandWaiter;
use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\ServarrRenamePreviewClient;
use App\Connections\Servarr\Models\ServarrCommand;
use App\Connections\Servarr\Models\ServarrCommandStatus;
use App\Connections\Servarr\Models\ServarrContext;
use App\Core\Http\HttpClient;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;

/**
 * Sends Sonarr, Radarr and Lidarr commands.
 *
 * The `send*` methods fire and forget and return whether the command was accepted. The
 * `*AndWait` methods wait for Sonarr or Radarr to finish the command, then drop the item's
 * cached rename preview and file records, which the command made stale.
 */
class ServarrCommandProcessor
{
    /**
     * Has Lidarr's folder rescan leave out an artist it does not hold. Lidarr adds one whose files it finds
     * unless the command says otherwise, so a rescan Tabularr sends by itself would bring back an artist a
     * person deleted there with the files kept.
     */
    private const array ADDS_NO_ARTIST = ['addNewArtists' => false];

    public function __construct(
        private readonly LoggerInterface            $logger,
        private readonly HttpClient                 $httpClient,
        private readonly ResultHandler              $resultHandler,
        private readonly ServarrCommandClient       $commandClient,
        private readonly ServarrCommandWaiter       $commandWaiter,
        private readonly ServarrRenamePreviewClient $renamePreviewClient,
        private readonly ServarrFilesClient         $filesClient,
    ) {}

    /**
     * Rescans one series or movie and waits for the rescan to finish.
     *
     * @return Result<ServarrCommandStatus>
     */
    public function rescanAndWait(ServarrContext $context, int $itemId): Result
    {
        return $this->sendAndWait($context, $itemId, [
            'name'                 => $context->getRescanCommand(),
            $context->getIdField() => $itemId,
        ]);
    }

    /**
     * Rescans every series or movie the connection holds, without waiting, because a
     * whole library takes Sonarr or Radarr far longer than anyone waits on a page.
     *
     * @return Result<ServarrCommand>
     */
    public function rescanEverything(ServarrContext $context): Result
    {
        return $this->commandClient->send($context, ['name' => $context->getRescanCommand()]);
    }

    /**
     * The names of the connection's unfinished move commands, read from its command queue.
     *
     * @return Result<list<string>>
     */
    public function unfinishedMoves(ServarrContext $context): Result
    {
        return $this->commandClient->unfinishedMoves($context);
    }

    /**
     * Waits for the newest move of one series or movie to finish. An unlisted move is a
     * failure, because an accepted path update with files to move always queues one. A move that
     * could not touch the files completes too and puts the old path back, so the caller looks at
     * the disk.
     *
     * @return Result<mixed>
     */
    public function awaitMove(ServarrContext $context, int $itemId): Result
    {
        $move = $this->commandClient->newestMove($context, $itemId);

        return $move->isSuccess() ? $this->commandWaiter->wait($context, $move->getValue()) : $move;
    }

    /**
     * Renames the given files of one series or movie to the names Sonarr or Radarr suggests,
     * and waits for the rename to finish.
     *
     * @param array<int> $fileIds
     * @return Result<ServarrCommandStatus>
     */
    public function renameFilesAndWait(ServarrContext $context, int $itemId, array $fileIds): Result
    {
        return $this->sendAndWait($context, $itemId, [
            'name'                 => 'RenameFiles',
            $context->getIdField() => $itemId,
            'files'                => array_values($fileIds),
        ]);
    }

    /**
     * Whether an unfinished command may still rename or move files of one series or movie, see
     * {@see ServarrCommandClient::hasUnfinishedRename()}.
     *
     * @return Result<bool>
     */
    public function hasUnfinishedRename(ServarrContext $context, int $itemId): Result
    {
        return $this->commandClient->hasUnfinishedRename($context, $itemId);
    }

    /**
     * Moves files already in the series' folder to other episodes, as Sonarr's Manage Episodes
     * does: one Manual Import command of every file, with the import mode `auto`, which Sonarr
     * reads for a file in the series' folder as keeping the file where it is with its name. One
     * command for every file means no file is ever on another's episode between two commands.
     *
     * @param list<array<string, mixed>> $files Each file as the command takes it.
     * @return Result<ServarrCommandStatus>
     */
    public function manualImportAndWait(ServarrContext $context, int $itemId, array $files): Result
    {
        return $this->sendAndWait($context, $itemId, [
            'name'       => 'ManualImport',
            'files'      => $files,
            'importMode' => 'auto',
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     * @return Result<ServarrCommandStatus>
     */
    private function sendAndWait(ServarrContext $context, int $itemId, array $payload): Result
    {
        $sent = $this->commandClient->send($context, $payload)->log($this->resultHandler, __METHOD__);
        if ($sent->isFailure()) {
            return $sent;
        }

        $command = $sent->getValue();
        $this->logger->verbose(sprintf(
            'Waiting for %s command %d (%s) for %s ID %d.',
            LogText::name($context->getConnectionName()),
            $command->id,
            LogText::name($command->name),
            LogText::name($context->getEntityLabel()),
            $itemId,
        ));

        $waited = $this->commandWaiter->wait($context, $command);
        if ($waited->isSuccess()) {
            $this->renamePreviewClient->invalidate($context, $itemId);
            $this->filesClient->invalidate($context, $itemId);
        }

        return $waited;
    }

    /**
     * Rescans Lidarr folders and waits for the rescan to finish.
     *
     * @param non-empty-list<string> $folders Paths in Lidarr's server-side vocabulary.
     * @param bool $mayAddArtists Whether Lidarr adds an artist it does not hold whose files it finds, as it does by itself.
     * @return Result<ServarrCommandStatus>
     */
    public function rescanFoldersAndWait(ServarrContext $context, array $folders, bool $mayAddArtists): Result
    {
        $sent = $this->commandClient->send($context, [
            'name'    => $context->getRescanCommand(),
            'folders' => array_values($folders),
            ...($mayAddArtists ? [] : self::ADDS_NO_ARTIST),
        ])->log($this->resultHandler, __METHOD__);
        if ($sent->isFailure()) {
            return $sent;
        }

        $command = $sent->getValue();
        $this->logger->verbose(sprintf(
            'Waiting for %s command %d (%s) over %s.',
            LogText::name($context->getConnectionName()),
            $command->id,
            LogText::name($command->name),
            CountFormatter::withNoun(count($folders), 'folder', 'folders'),
        ));

        return $this->commandWaiter->wait($context, $command);
    }

    public function sendRescanCommand(ServarrContext $context, int $itemId, string $commandName): bool
    {
        $this->logger->debug('sendRescanCommand: itemId=' . $itemId . ' command=' . LogText::name($commandName), LogCategory::forClass(self::class));

        $url = $context->getApiPrefix() . '/command';
        $payload = [
            'name'                 => $commandName,
            $context->getIdField() => $itemId,
        ];

        $response = $this->httpClient->post(
            $url,
            ['X-Api-Key: ' . $context->getApiKey(), 'Content-Type: application/json'],
            $payload,
            ['log_failure' => false],
        );

        if (!$response['ok']) {
            // The line redacts the address and the key, as ConnectionFailure::lineFor() does.
            $line = ConnectionFailure::lineFor($response, $context->label(), 'POST', $url, ['X-Api-Key: ' . $context->getApiKey()]);
            $this->logger->error($line, LogCategory::forClass(self::class));
            return false;
        }

        return true;
    }

    /**
     * Sends Lidarr's verified folder-scoped rescan command, which Tabularr sends after a change of its own, so
     * it adds no artist, see {@see ADDS_NO_ARTIST}.
     *
     * @param non-empty-list<string> $folders Paths in Lidarr's server-side vocabulary.
     */
    public function sendFolderRescanCommand(ServarrContext $context, array $folders): bool
    {
        $this->logger->debug(
            'sendFolderRescanCommand: folderCount=' . count($folders)
            . ' command=' . $context->getRescanCommand(),
            LogCategory::forClass(self::class),
        );

        $url = $context->getApiPrefix() . '/command';
        $response = $this->httpClient->post(
            $url,
            ['X-Api-Key: ' . $context->getApiKey(), 'Content-Type: application/json'],
            [
                'name'    => $context->getRescanCommand(),
                'folders' => array_values($folders),
                ...self::ADDS_NO_ARTIST,
            ],
            ['log_failure' => false],
        );

        if (!$response['ok']) {
            // The line redacts the address and the key, as ConnectionFailure::lineFor() does.
            $line = ConnectionFailure::lineFor($response, $context->label(), 'POST', $url, ['X-Api-Key: ' . $context->getApiKey()]);
            $this->logger->error($line, LogCategory::forClass(self::class));
            return false;
        }

        return true;
    }
}
