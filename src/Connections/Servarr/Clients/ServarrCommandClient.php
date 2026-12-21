<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Clients;

use App\Connections\Servarr\Models\ServarrCommand;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrScheduledRefreshes;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;

/**
 * Sends Sonarr and Radarr commands and reads them back by id.
 *
 * Endpoints: POST /command, which answers with the queued command, GET /command/{id}, and
 * GET /command, which lists the queued, running and recently finished commands.
 */
class ServarrCommandClient extends AbstractServarrClient
{
    /**
     * Posts a command and returns it with the id Sonarr or Radarr gave it.
     *
     * @param array<string, mixed> $payload The command body, `name` included.
     * @return Result<ServarrCommand>
     */
    public function send(ServarrContext $context, array $payload): Result
    {
        $this->logger->debug('send: ' . Json::encodeDisplayValue($payload), LogCategory::forClass(self::class));

        $posted = $this->writeJson($context, 'POST', $context->getApiPrefix() . '/command', $payload);
        if ($posted->isFailure()) {
            return $posted;
        }

        return $this->toCommand($posted->getValue(), 'POST /command');
    }

    /**
     * Reads a command by id. A transport failure logs at notice, because
     * {@see ServarrCommandWaiter} retries the read and its one warning says why a wait ended.
     *
     * @return Result<ServarrCommand>
     */
    public function get(ServarrContext $context, int $commandId): Result
    {
        $body = $this->getJsonArray(
            $context,
            $context->getApiPrefix() . '/command/' . $commandId,
            'Could not read command ' . $commandId,
            LogLevel::Notice,
        );
        if ($body === null) {
            return Result::commandFailure('Could not read command ' . $commandId . ' from ' . LogText::name($context->getConnectionName()) . '.');
        }

        return $this->toCommand($body, 'GET /command/' . $commandId);
    }

    /**
     * The unfinished commands of one name that target one item, from `GET /command`.
     *
     * A command targets the item when its body's `{idField}s` lists the id, as `seriesIds`
     * does on `RefreshSeries`, or its `{idField}` names it. A command for every item lists none.
     *
     * @return Result<list<ServarrCommand>>
     */
    public function unfinishedFor(ServarrContext $context, string $name, int $itemId): Result
    {
        $rows = $this->getJsonList($context, $context->getApiPrefix() . '/command', 'Could not read the command queue', LogLevel::Notice);
        if ($rows === null) {
            return Result::commandFailure('Could not read the command queue of ' . LogText::name($context->getConnectionName()) . '.', LogLevel::Notice);
        }

        $idField = $context->getIdField();
        $commands = [];
        foreach ($rows as $row) {
            if (!is_array($row) || Cast::toString($row['name'] ?? '') !== $name) {
                continue;
            }
            $body = is_array($row['body'] ?? null) ? $row['body'] : [];
            $targets = Cast::toUniquePositiveIntList($body[$idField . 's'] ?? null);
            if (!in_array($itemId, $targets, true) && Cast::toInt($body[$idField] ?? 0) !== $itemId) {
                continue;
            }
            $command = ServarrCommand::fromResponse($row);
            if ($command !== null && !$command->status->isFinished()) {
                $commands[] = $command;
            }
        }

        return Result::successWithArray($commands, sprintf(
            '%s has %s unfinished %s %s for %s %d.',
            LogText::name($context->getConnectionName()),
            CountFormatter::format(count($commands)),
            LogText::name($name),
            CountFormatter::noun(count($commands), 'command', 'commands'),
            LogText::name($context->getEntityLabel()),
            $itemId,
        ), LogLevel::Debug);
    }

    /**
     * Whether `GET /command` lists an unfinished command that Tabularr sends to change the files of one
     * item: a `RenameFiles` whose body names the item, or a `ManualImport` with a file of the item, whose
     * body names the item beside each file.
     *
     * @return Result<bool>
     */
    public function hasUnfinishedRename(ServarrContext $context, int $itemId): Result
    {
        $rows = $this->getJsonList($context, $context->getApiPrefix() . '/command', 'Could not read the command queue', LogLevel::Notice);
        if ($rows === null) {
            return Result::commandFailure('Could not read the command queue of ' . LogText::name($context->getConnectionName()) . '.', LogLevel::Notice);
        }
        $idField = $context->getIdField();
        $isOfItem = static fn(mixed $one): bool => is_array($one) && Cast::toInt($one[$idField] ?? 0) === $itemId;
        $isLeft = array_any($rows, static function (mixed $row) use ($isOfItem): bool {
            if (!is_array($row)) {
                return false;
            }
            $body = is_array($row['body'] ?? null) ? $row['body'] : [];
            $changesTheItem = match (Cast::toString($row['name'] ?? '')) {
                'RenameFiles'  => $isOfItem($body),
                'ManualImport' => array_any(is_array($body['files'] ?? null) ? $body['files'] : [], $isOfItem),
                default        => false,
            };

            return $changesTheItem && ServarrCommand::fromResponse($row)?->status->isFinished() === false;
        });

        return Result::successWithBool($isLeft, sprintf(
            '%s has %s unfinished rename for %s %d.',
            LogText::name($context->getConnectionName()),
            $isLeft ? 'an' : 'no',
            LogText::name($context->getEntityLabel()),
            $itemId,
        ), LogLevel::Debug);
    }

    /**
     * The names of the unfinished commands in `GET /command` that move titles, such as
     * `MoveSeries`, `MoveMovie`, `MoveArtist` and their `BulkMove` forms. A move to another
     * filesystem copies each file, so a rescan beside it records the files still arriving.
     *
     * @return Result<list<string>>
     */
    public function unfinishedMoves(ServarrContext $context): Result
    {
        $rows = $this->getJsonList($context, $context->getApiPrefix() . '/command', 'Could not read the command queue', LogLevel::Notice);
        if ($rows === null) {
            return Result::commandFailure('Could not read the command queue of ' . LogText::name($context->getConnectionName()) . '.', LogLevel::Notice);
        }

        $moves = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $name = Cast::toString($row['name'] ?? '');
            if (!str_starts_with($name, 'Move') && !str_starts_with($name, 'BulkMove')) {
                continue;
            }
            $command = ServarrCommand::fromResponse($row);
            if ($command !== null && !$command->status->isFinished()) {
                $moves[] = $name;
            }
        }

        return Result::successWithArray($moves, sprintf(
            '%s has %s.',
            LogText::name($context->getConnectionName()),
            CountFormatter::withNoun(count($moves), 'unfinished move command', 'unfinished move commands'),
        ), LogLevel::Debug);
    }

    /**
     * The newest command in `GET /command` that moves the series or movie, finished or not. A
     * path update sent with `moveFiles` queues one before it answers.
     *
     * @return Result<ServarrCommand>
     */
    public function newestMove(ServarrContext $context, int $itemId): Result
    {
        $rows = $this->getJsonList($context, $context->getApiPrefix() . '/command', 'Could not read the command queue', LogLevel::Notice);
        if ($rows === null) {
            return Result::commandFailure('Could not read the command queue of ' . LogText::name($context->getConnectionName()) . '.', LogLevel::Notice);
        }

        $newest = null;
        foreach ($rows as $row) {
            if (!is_array($row) || !str_starts_with(Cast::toString($row['name'] ?? ''), 'Move')) {
                continue;
            }
            $body = is_array($row['body'] ?? null) ? $row['body'] : [];
            $command = Cast::toInt($body[$context->getIdField()] ?? 0) === $itemId ? ServarrCommand::fromResponse($row) : null;
            if ($command !== null && $command->id > ($newest->id ?? 0)) {
                $newest = $command;
            }
        }

        return $newest === null
            ? Result::commandFailure(sprintf('%s lists no move of %s ID %d.', LogText::name($context->getConnectionName()), LogText::name($context->getEntityLabel()), $itemId), LogLevel::Notice)
            : Result::successWithObject($newest, 'Found the move.', LogLevel::Debug);
    }

    /**
     * The scheduled whole-library RefreshSeries or RefreshMovie commands in `GET /command`,
     * finished ones included, and the newest command id the list holds.
     *
     * A pass is scheduled when its `trigger` says so and its body targets no item. A manual
     * pass reloads each title before it rescans it, so only a scheduled one rescans a stale path.
     *
     * @return Result<ServarrScheduledRefreshes>
     */
    public function scheduledRefreshes(ServarrContext $context): Result
    {
        $rows = $this->getJsonList($context, $context->getApiPrefix() . '/command', 'Could not read the command queue', LogLevel::Notice);
        if ($rows === null) {
            return Result::commandFailure('Could not read the command queue of ' . LogText::name($context->getConnectionName()) . '.', LogLevel::Notice);
        }

        $name = $context->getMeta()->refreshCommand;
        $idField = $context->getIdField();
        $newest = 0;
        $passes = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $newest = max($newest, Cast::toInt($row['id'] ?? 0));
            if (Cast::toString($row['name'] ?? '') !== $name || strtolower(Cast::toString($row['trigger'] ?? '')) !== 'scheduled') {
                continue;
            }
            $body = is_array($row['body'] ?? null) ? $row['body'] : [];
            if (Cast::toUniquePositiveIntList($body[$idField . 's'] ?? null) !== [] || Cast::toInt($body[$idField] ?? 0) > 0) {
                continue;
            }
            $command = ServarrCommand::fromResponse($row);
            if ($command !== null) {
                $passes[] = $command;
            }
        }

        return Result::successWithObject(new ServarrScheduledRefreshes($newest, $passes), sprintf(
            '%s lists %s scheduled %s %s, the newest command being %d.',
            LogText::name($context->getConnectionName()),
            CountFormatter::format(count($passes)),
            LogText::name($name),
            CountFormatter::noun(count($passes), 'pass', 'passes'),
            $newest,
        ), LogLevel::Debug);
    }

    /**
     * @param array<mixed> $body
     * @return Result<ServarrCommand>
     */
    private function toCommand(array $body, string $request): Result
    {
        $command = ServarrCommand::fromResponse($body);
        if ($command === null) {
            return Result::unexpectedValueFailure($request . ' answered without a command ID and a known status.');
        }

        return Result::successWithObject($command);
    }
}
