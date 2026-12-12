<?php

declare(strict_types=1);

namespace App\Core\Utils;

use App\Core\Logging\EventChain;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\ScriptTaskApi;

#[ScriptTaskApi('The base constructor takes it, and Result::log() needs it.')]
class ResultHandler
{
    /**
     * Joins each cause's message to the line of the result it caused. A log keeps the join, and
     * {@see \App\Core\Events\EventSentences} makes each cause its own sentence in an Events row.
     */
    public const string CAUSE_JOIN = ' | cause: ';

    public function __construct(
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Log the Result message at the level the Result carries.
     *
     * `$origin` is the `__METHOD__` (or equivalent) of the logging boundary. It is
     * stored on the log record and never concatenated into the message string.
     *
     * @param Result<mixed> $result
     */
    public function log(Result $result, ?string $origin = null): void
    {
        if ($result->isHandled()) {
            return;
        }

        $message = trim($result->getMessage());
        if ($message === '') {
            if ($result->getStatus() !== ResultStatus::Failure) {
                // A Success or NoOp with an empty message is silence, so nothing is logged.
                $result->markHandled();
                return;
            }
            // An empty-message Failure must still leave a trace; synthesize one.
            $subtype = $result->getSubtype();
            $message = ($subtype !== null ? $subtype->value : 'failure') . ' with no message';
        }

        // Fold any attached cause chain into this one correlated log line (depth-capped
        // as a cycle guard), marking each cause handled so a later log() of it is a no-op.
        // A cause logged earlier as a warning or an error made an Events row, whose key this
        // line names, so its own row takes that row's place and one chain is one row.
        $cause = $result->getCause();
        $depth = 0;
        $folds = [];
        while ($cause !== null && $depth < 5) {
            $causeMessage = trim($cause->getMessage());
            if ($causeMessage !== '' && !str_contains($message, $causeMessage)) {
                $message .= self::CAUSE_JOIN . $causeMessage;
            }
            $causeKey = $cause->eventKey();
            if ($causeKey !== null) {
                $folds[] = $causeKey;
            }
            $cause->markHandled();
            $cause = $cause->getCause();
            $depth++;
        }

        $level = $result->getLogLevel();
        $chain = self::makesAnEventsRow($level) ? new EventChain(bin2hex(random_bytes(8)), $folds) : null;
        $subtype = $result->isFailure() ? $result->getSubtype()?->name : null;
        $origin = ($origin !== null && $origin !== '') ? $origin : null;
        $this->write($level, $message, $result->getCategory(), $origin, $subtype, $chain);
        $result->markHandled($chain?->key);
    }

    /** Whether a line at `$level` makes an Events row, which only a warning and an error do. */
    private static function makesAnEventsRow(LogLevel $level): bool
    {
        return $level === LogLevel::Warning || $level === LogLevel::Error;
    }

    private function write(
        LogLevel $level,
        string $message,
        ?string $category,
        ?string $origin,
        ?string $subtype,
        ?EventChain $chain,
    ): void {
        if ($level === LogLevel::Echo) {
            $this->logger->echo($message);
            return;
        }

        $this->logger->log($level, $message, $category, $origin, $subtype, $chain);
    }
}
