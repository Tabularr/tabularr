<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionDataClearReason;
use App\Connections\Registry\ConnectionDataClearRepository;
use App\Connections\Registry\ConnectionDataClears;
use App\Connections\Registry\ConnectionProperty;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\MissingConnections;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\EarlierServers\EarlierServer;
use App\MediaServer\EarlierServers\EarlierServers;
use App\Tasks\System\ConnectionDataClearLauncher;
use App\Tasks\System\ConnectionReadCheck;
use App\Web\Confirm\ConfirmLines;
use App\Web\Confirm\ForgottenServer;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\ConnectionDataText;

/** What a connection has stored in the app: the texts of the dialogs that delete it, and Clear Data. */
final readonly class ConnectionDataController
{
    public function __construct(
        private ConnectionRegistry $connections,
        private ConnectionRepository $repository,
        private ConnectionDataClears $clears,
        private ConnectionDataClearRepository $clearRepository,
        private ConnectionDataClearLauncher $launcher,
        private ConnectionReadCheck $readCheck,
        private MissingConnections $missingConnections,
        private ResultHandler $resultHandler,
        private LoggerInterface $logger,
        private EarlierServers $earlierServers,
    ) {}

    /**
     * What deleting the connection and clearing its data delete, with counts, and what stays.
     *
     * GET /settings/connections/data
     */
    public function data(Request $request): Response
    {
        $named = $this->named($request->getStringQuery('id'));
        if ($named instanceof Response) {
            return $named;
        }
        [$connection, $connectionId, $missing] = $named;
        $counts = $this->clears->countData($connectionId)->log($this->resultHandler, __METHOD__);
        if ($counts->isFailure()) {
            return Response::json(['ok' => false, 'error' => 'The connection\'s data could not be counted. See the log.'], 500);
        }
        $text = new ConnectionDataText($connection, $counts->getValue());

        return Response::json([
            'ok'      => true,
            'service' => ConnectionTypeCatalog::label($connection->type),
            'deleted' => $text->deleted(),
            'stays_after_deletion' => $text->staysAfterDeletion(),
            'cleared' => $text->cleared(),
            'stays_after_clear' => $missing ? $text->staysAfterDeletion() : $text->staysAfterClear(),
            'details' => $text->details(),
            'missing' => $missing,
        ]);
    }

    /**
     * Clears what the connection stored, in a task, and keeps the connection. One missing from
     * config.json ends as a deleted connection does. It is refused while a scan reads the
     * connection.
     *
     * POST /settings/connections/clear-data
     */
    public function clear(Request $request): Response
    {
        $named = $this->named($request->getStringInput('id'));
        if ($named instanceof Response) {
            return $named;
        }
        [$connection, $connectionId, $missing] = $named;
        $reader = $this->readCheck->runningTask($connection);
        if ($reader !== null) {
            return $this->refused(sprintf('%s is reading %s. Cancel it or wait until it ends, then clear the data.', $reader, $connection->name));
        }
        $owed = $this->clearRepository->owe($connectionId, $missing ? ConnectionDataClearReason::Deleted : ConnectionDataClearReason::Cleared)->log($this->resultHandler, __METHOD__);
        if ($owed->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($owed)], 500);
        }
        // A launch that fails is made again by ConnectionDataClearDuty.
        $this->launcher->launchIfOwed('manual')->log($this->resultHandler, __METHOD__);

        return Response::json(['ok' => true, 'message' => sprintf('Clear Connection Data is queued for %s.', $connection->name)]);
    }

    /**
     * Keeps the data of a connection that answers as another server than the data came from.
     *
     * POST /settings/connections/keep-data
     */
    public function keep(Request $request): Response
    {
        $named = $this->named($request->getStringInput('id'));
        if ($named instanceof Response) {
            return $named;
        }
        $kept = $this->repository->mergeProperties($named[1], [ConnectionProperty::ServerChangedFrom->value => null])->log($this->resultHandler, __METHOD__);

        return $kept->isFailure()
            ? Response::json(['ok' => false, 'error' => ReaderMessage::of($kept)], 500)
            : Response::json(['ok' => true]);
    }

    /**
     * The servers a media server connection reached before the one it answers as now, with what
     * the app keeps about each, and the lines Forget Earlier Server's dialog prints.
     *
     * GET /settings/connections/earlier-servers
     */
    public function earlierServers(Request $request): Response
    {
        $named = $this->named($request->getStringQuery('id'));
        if ($named instanceof Response) {
            return $named;
        }
        $servers = $this->earlierServers->of($named[0]->id)->log($this->resultHandler, __METHOD__);
        if ($servers->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($servers)], 500);
        }

        return Response::json([
            'ok'      => true,
            'servers' => array_map(static fn(EarlierServer $server): array => $server->toArray(), $servers->getValue()),
            'lines'   => ConfirmLines::of(ForgottenServer::cases()),
        ]);
    }

    /**
     * Forgets what the app keeps about one earlier server of a connection. Nothing on any server changes.
     *
     * POST /settings/connections/forget-server
     */
    public function forgetServer(Request $request): Response
    {
        $named = $this->named($request->getStringInput('id'));
        if ($named instanceof Response) {
            return $named;
        }
        $forgotten = $this->earlierServers->forget($named[0]->id, $named[0]->name, trim($request->getStringInput('server')))->log($this->resultHandler, __METHOD__);
        if ($forgotten->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($forgotten)], $forgotten->isInvalidArgumentFailure() ? 422 : 500);
        }

        return Response::json(['ok' => true, 'message' => ReaderMessage::of($forgotten)]);
    }

    /** @return array{Connection, int, bool}|Response the connection, its database id, and whether it is missing from config.json, or the refusal */
    private function named(string $id): array|Response
    {
        $missing = $this->missingConnections->find($id)->log($this->resultHandler, __METHOD__);
        if ($missing->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($missing)], 500);
        }
        $found = $missing->getValue();
        if ($found !== null) {
            return [$found->connection, $found->connectionId, true];
        }
        $connection = $this->connections->getConnection($id);
        $connectionId = $connection === null
            ? Result::successWithInt(0, 'No connection has the ID.', LogLevel::Debug)
            : $this->repository->getIdByConfigKey($id)->log($this->resultHandler, __METHOD__);
        if ($connectionId->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($connectionId)], 500);
        }
        if ($connection === null || $connectionId->getValue() < 1) {
            $this->logger->notice('connection data names no connection id=' . $id, LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'This connection no longer exists. Reload the page.'], 404);
        }

        return [$connection, $connectionId->getValue(), false];
    }

    private function refused(string $error): Response
    {
        $this->logger->notice('clear data refused: ' . $error, LogCategory::forClass(self::class));

        return Response::json(['ok' => false, 'error' => $error], 409);
    }
}
