<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Clients;

use App\Connections\Registry\ConnectionFailure;
use App\Connections\Servarr\Models\ServarrContext;
use App\Core\Http\TransferFailure;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Net\UrlRedactor;
use App\Core\Utils\JsonArrayStream;

/**
 * Reads a media manager's history since a moment, `GET /history/since`, or one page of it,
 * newest first, `GET /history`.
 *
 * Sonarr and Radarr serve it at `/api/v3/history/since` and Lidarr at `/api/v1/history/since`.
 * It answers every record whose date is at or after `date`, unpaged, oldest first, each with
 * an id that rises with every record the service writes. Measured on Sonarr 4 and 5, Radarr 6
 * and 7 and Lidarr 2 in the lab on 2026-11-21. Sonarr 4 builds that answer whole before it
 * sends a byte, which took about 75 seconds for a day of 100,349 imports, while a page of its
 * 5,000 newest records arrived in about 5 seconds.
 *
 * The paged read, `GET /history?page=&pageSize=&sortKey=date&sortDirection=descending`, answers
 * an object that names its page, size, sort, and total before the list of its records.
 *
 * Neither answer has an upper size, because a manager that imports a whole library writes a
 * record for every file, so the records are decoded from the response stream one at a time and
 * handed to the caller, which keeps of each only what it needs. Decoded whole, 40,000 records of
 * Sonarr 4 held 187 MB above their 34 MB answer.
 */
class ServarrHistoryClient extends AbstractServarrClient
{
    /**
     * How much of a page's answer is searched for the start of its list of records. The fields
     * before the list are a few numbers and two short words, so the list starts within the
     * first hundred bytes of every answer the lab's managers sent.
     */
    private const int RECORDS_START_SEARCH_BYTES = 65536;

    /**
     * Hands `$each` every record since `$since`, oldest first, and answers how many there were.
     *
     * A read that fails after some records arrived, as an answer cut short does, has already
     * handed those records over, so a caller acts on what it heard only when the result is a
     * success. A read of a manager that was connected to and whose answer did not arrive whole
     * within `$timeoutSeconds` fails with the reason {@see TransferFailure::TimeLimit}.
     *
     * @param \Closure(array<array-key, mixed>): void $each
     * @param int|null $maxBytes The largest answer to read, or null for the limit of any streamed answer.
     * @param int|null $timeoutSeconds How long the whole read may take, or null for the limit of any request.
     * @return Result<int>
     */
    public function eachSince(ServarrContext $context, int $since, \Closure $each, ?int $maxBytes = null, ?int $timeoutSeconds = null): Result
    {
        $url = $context->getApiPrefix() . '/history/since?' . http_build_query(['date' => gmdate('Y-m-d\TH:i:s\Z', $since)]);
        $errorContext = 'Error fetching history from ' . $context->getConnectionName();
        $timedOut = false;
        $failure = null;
        $handle = $this->getJsonBodyStream($context, $url, $errorContext, $maxBytes, $timeoutSeconds, static function () use (&$timedOut): void {
            $timedOut = true;
        }, static function (ConnectionFailure $kind) use (&$failure): void {
            $failure = $kind;
        });
        if ($handle === null) {
            return $timedOut ? $this->unread($context, $url)->withFailureReason(TransferFailure::TimeLimit) : $this->unread($context, $url, $failure);
        }

        return $this->eachRecord($handle, $each, $errorContext, $context, $url);
    }

    /**
     * Hands `$each` every record on one page of the history, newest first, and answers how many
     * there were, so a page with fewer records than `$pageSize` is the last.
     *
     * A read that fails after some records arrived has already handed those records over, so a
     * caller acts on what it heard only when the result is a success.
     *
     * @param int $page The page to read, counted from 1.
     * @param \Closure(array<array-key, mixed>): void $each
     * @param int|null $maxBytes The largest answer to read, or null for the limit of any streamed answer.
     * @return Result<int>
     */
    public function eachOnPage(ServarrContext $context, int $page, int $pageSize, \Closure $each, ?int $maxBytes = null): Result
    {
        $url = $context->getApiPrefix() . '/history?' . http_build_query([
            'page' => $page,
            'pageSize' => $pageSize,
            'sortKey' => 'date',
            'sortDirection' => 'descending',
        ]);
        $errorContext = 'Error fetching page ' . $page . ' of the history of ' . $context->getConnectionName();
        $failure = null;
        $handle = $this->getJsonBodyStream($context, $url, $errorContext, $maxBytes, onFailure: static function (ConnectionFailure $kind) use (&$failure): void {
            $failure = $kind;
        });
        if ($handle === null) {
            return $this->unread($context, $url, $failure);
        }
        if (!self::seekRecords($handle)) {
            fclose($handle);
            $this->logger->error($errorContext . ': the answer holds no list of records.', LogCategory::forClass(self::class));
            $this->fetchFailures->recordFailure();

            return $this->unread($context, $url, ConnectionFailure::Unreadable);
        }

        return $this->eachRecord($handle, $each, $errorContext, $context, $url);
    }

    /**
     * Decodes the list the stream is positioned at one record at a time, hands each to `$each`,
     * closes the stream, and answers how many records there were.
     *
     * @param resource $handle
     * @param \Closure(array<array-key, mixed>): void $each
     * @return Result<int>
     */
    private function eachRecord($handle, \Closure $each, string $errorContext, ServarrContext $context, string $url): Result
    {
        $records = 0;
        $stream = new JsonArrayStream();
        foreach ($stream->elements($handle) as $record) {
            if (is_array($record)) {
                $each($record);
                $records++;
            }
        }
        fclose($handle);

        if ($stream->getError() !== null) {
            $this->logger->error($errorContext . ': ' . $stream->getError(), LogCategory::forClass(self::class));
            $this->fetchFailures->recordFailure();

            return $this->unread($context, $url, ConnectionFailure::Unreadable);
        }

        return Result::successWithInt($records);
    }

    /**
     * Moves the stream to the bracket that opens the answer's list of records, so the list is
     * decoded one record at a time like an answer that is a list, and answers whether the list
     * was found.
     *
     * @param resource $handle
     */
    private static function seekRecords($handle): bool
    {
        $head = stream_get_contents($handle, self::RECORDS_START_SEARCH_BYTES);
        if (!is_string($head) || preg_match('/"records"\s*:\s*\[/', $head, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return false;
        }

        return fseek($handle, $match[0][1] + strlen($match[0][0]) - 1) === 0;
    }

    /**
     * The failure of a history read, carrying the kind of failure when one is known.
     *
     * @return Result<int>
     */
    private function unread(ServarrContext $context, string $url, ?ConnectionFailure $failure = null): Result
    {
        $unread = Result::commandFailure(
            'Could not read the history of ' . LogText::name($context->getConnectionName()) . ' (' . UrlRedactor::redact($url) . ').',
        )->withCategory(LogCategory::forClass(self::class));

        if ($failure !== null) {
            $unread = $unread->withFailureReason($failure);
        }

        return $unread;
    }
}
