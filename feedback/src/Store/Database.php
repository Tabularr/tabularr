<?php

declare(strict_types=1);

namespace FeedbackSite\Store;

use Closure;
use FeedbackSite\Host\FeedbackConfig;
use PDO;
use PDOException;
use PDOStatement;

/**
 * The website's connection to MariaDB. It opens at the first statement, so a page that needs none
 * opens none.
 *
 * Every value is bound. Times are UTC, and a value that does not fit its column is refused, not cut.
 * Each statement commits on its own, and waits seconds at most for an answer or a lock.
 */
final class Database
{
    /** Another request was in the way: it held a row too long, or waited for this one. */
    private const array TRY_AGAIN = [1205, 1213];

    private const int TRIES = 3;

    /**
     * How long an answer may take to come, in seconds. A server that stops answering frees the request
     * then, so the form can say that the message was not sent.
     */
    public const int READ_SECONDS = 20;

    /** How long one statement waits for a table or a row another connection holds, in seconds. */
    private const int LOCK_SECONDS = 5;

    private ?PDO $pdo = null;

    /** Why no connection opened. It is not tried again, because each try can wait for seconds. */
    private ?DatabaseFailure $down = null;

    public function __construct(
        private readonly FeedbackConfig $config,
    ) {}

    /**
     * @param list<string|int|null> $values
     * @return list<array<string, string|int|null>>
     */
    public function rows(string $sql, array $values = []): array
    {
        return $this->statement($sql, $values, static function (PDOStatement $statement): array {
            /** @var list<array<string, string|int|null>> $rows */
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

            return $rows;
        });
    }

    /**
     * The first row, or null when there is none.
     *
     * @param list<string|int|null> $values
     * @return array<string, string|int|null>|null
     */
    public function row(string $sql, array $values = []): ?array
    {
        return $this->rows($sql, $values)[0] ?? null;
    }

    /**
     * Runs a change and answers how many rows it changed.
     *
     * @param list<string|int|null> $values
     */
    public function change(string $sql, array $values = []): int
    {
        return $this->statement($sql, $values, static fn(PDOStatement $statement): int => $statement->rowCount());
    }

    /**
     * The whole number in the first column of the first row.
     *
     * @param list<string|int|null> $values
     */
    public function number(string $sql, array $values = []): int
    {
        $row = $this->row($sql, $values);

        return (int) ($row === null ? 0 : array_values($row)[0]);
    }

    /**
     * Takes a lock by its name, which the connection holds until it frees it or ends. Answers whether it
     * was taken within the seconds given.
     */
    public function takeLock(string $name, int $seconds): bool
    {
        return $this->number("SELECT GET_LOCK(CONCAT(DATABASE(), '.', ?), ?)", [$name, $seconds]) === 1;
    }

    public function freeLock(string $name): void
    {
        $this->row("SELECT RELEASE_LOCK(CONCAT(DATABASE(), '.', ?))", [$name]);
    }

    /**
     * @template T
     * @param list<string|int|null> $values
     * @param Closure(PDOStatement): T $read
     * @return T
     */
    private function statement(string $sql, array $values, Closure $read): mixed
    {
        for ($try = 1; ; $try++) {
            $pdo = $this->pdo();
            try {
                $statement = $pdo->prepare($sql);
                foreach ($values as $index => $value) {
                    $statement->bindValue($index + 1, $value, match (true) {
                        $value === null => PDO::PARAM_NULL,
                        is_int($value)  => PDO::PARAM_INT,
                        default         => PDO::PARAM_STR,
                    });
                }
                $statement->execute();

                return $read($statement);
            } catch (PDOException $caught) {
                $failure = self::failure($caught);
                if ($try === self::TRIES || !in_array($failure->getCode(), self::TRY_AGAIN, true)) {
                    throw $failure;
                }
            }
        }
    }

    private function pdo(): PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }
        if ($this->down !== null) {
            throw $this->down;
        }
        if (!extension_loaded('pdo_mysql')) {
            throw $this->down = new DatabaseFailure('PHP has no pdo_mysql.');
        }
        // Left alone, PHP waits a day for an answer, and MariaDB a day for a held table.
        ini_set('mysqlnd.net_read_timeout', (string) self::READ_SECONDS);
        try {
            $pdo = new PDO(
                'mysql:host=' . $this->config->databaseHost . ';port=' . $this->config->databasePort . ';dbname=' . $this->config->databaseName . ';charset=utf8mb4',
                $this->config->databaseUser,
                $this->config->databasePassword,
                [
                    PDO::ATTR_ERRMODE                 => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_EMULATE_PREPARES        => false,
                    PDO::ATTR_TIMEOUT                 => 5,
                    \Pdo\Mysql::ATTR_MULTI_STATEMENTS => false,
                    \Pdo\Mysql::ATTR_LOCAL_INFILE     => false,
                ],
            );
            // A server may start a connection without autocommit, and then a change that answered is gone
            // when the request ends. Each statement here commits on its own.
            $pdo->exec(
                "SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION', time_zone = '+00:00', autocommit = 1, "
                . 'lock_wait_timeout = ' . self::LOCK_SECONDS . ', innodb_lock_wait_timeout = ' . self::LOCK_SECONDS,
            );
        } catch (PDOException $failure) {
            throw $this->down = self::failure($failure);
        }

        return $this->pdo = $pdo;
    }

    private static function failure(PDOException $failure): DatabaseFailure
    {
        $number = $failure->errorInfo[1] ?? $failure->getCode();
        $number = is_numeric($number) ? (int) $number : 0;

        return new DatabaseFailure("The database answered error {$number}.", $number);
    }
}
