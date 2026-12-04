<?php

declare(strict_types=1);

namespace PresetSite\Database;

use Closure;
use PDO;
use PDOException;
use PDOStatement;
use PresetSite\Host\HostConfig;

/**
 * The site's connection to MariaDB. It opens at the first statement, so a page that needs none
 * opens none.
 *
 * Every value is bound. A connection that is read only is told so to the server, which then refuses
 * every change. Times are UTC, and a value that does not fit its column is refused, not cut.
 */
final class Database
{
    /**
     * Another request was in the way: it held a row too long, waited for this one, or changed what this one had
     * read, which MariaDB answers with 1020 only where the connection could not turn that refusal off.
     */
    private const array TRY_AGAIN = [1020, 1205, 1213];

    private const int TRIES = 3;

    private ?PDO $pdo = null;

    /** Why no connection opened. It is not tried again, because each try can wait for seconds. */
    private ?DatabaseFailure $down = null;

    private bool $isWithin = false;

    public function __construct(
        private readonly HostConfig $config,
        private readonly bool $readOnly = false,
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
     * Runs a change and answers how many rows it found.
     *
     * @param list<string|int|null> $values
     */
    public function change(string $sql, array $values = []): int
    {
        return $this->statement($sql, $values, static fn(PDOStatement $statement): int => $statement->rowCount());
    }

    /** Takes a lock by its name, which the connection holds until it frees it or ends. Answers whether nobody else had it. */
    public function takeLock(string $name): bool
    {
        return (int) ($this->row("SELECT GET_LOCK(CONCAT(DATABASE(), '.', ?), 0) AS taken", [$name])['taken'] ?? 0) === 1;
    }

    public function freeLock(string $name): void
    {
        $this->row("SELECT RELEASE_LOCK(CONCAT(DATABASE(), '.', ?)) AS freed", [$name]);
    }

    /**
     * Runs several statements as one, again when another request was in their way.
     *
     * @template T
     * @param Closure(): T $work Work that changes nothing but the database.
     * @return T
     */
    public function together(Closure $work): mixed
    {
        if ($this->isWithin) {
            return $work();
        }
        for ($try = 1; ; $try++) {
            $pdo = $this->pdo();
            try {
                $this->isWithin = true;
                $pdo->beginTransaction();
                $answer = $work();
                $pdo->commit();

                return $answer;
            } catch (DatabaseFailure $failure) {
                $this->undo($pdo);
                if ($try === self::TRIES || !in_array($failure->getCode(), self::TRY_AGAIN, true)) {
                    throw $failure;
                }
            } catch (PDOException $failure) {
                $this->undo($pdo);

                throw self::failure($failure);
            } finally {
                $this->isWithin = false;
            }
        }
    }

    /**
     * Runs several reads over one moment of the database, whatever changes meanwhile.
     *
     * MariaDB keeps a consistent snapshot only at REPEATABLE READ and ignores it at any other level, which a host's
     * config can make the default of every connection, so this one transaction asks for REPEATABLE READ itself and
     * the connection keeps its own level for the rest. Reads asked for inside work that already runs as one join it,
     * because a new transaction would end that work's transaction first.
     *
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    public function snapshot(Closure $work): mixed
    {
        if ($this->isWithin) {
            return $work();
        }
        $pdo = $this->pdo();
        try {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
            $this->isWithin = true;

            return $work();
        } catch (PDOException $failure) {
            throw self::failure($failure);
        } finally {
            $this->isWithin = false;
            $this->undo($pdo);
        }
    }

    /**
     * Reads a large answer row by row, so that no more than one is in memory.
     *
     * @param Closure(array<string, string|int|null>): void $take Work that asks the database nothing.
     */
    public function each(string $sql, Closure $take): void
    {
        $pdo = $this->pdo();
        try {
            $pdo->setAttribute(\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY, false);
            $statement = $pdo->prepare($sql);
            $statement->execute();
            for (;;) {
                /** @var array<string, string|int|null>|false $row */
                $row = $statement->fetch(PDO::FETCH_ASSOC);
                if ($row === false) {
                    break;
                }
                $take($row);
            }
            $statement->closeCursor();
        } catch (PDOException $failure) {
            throw self::failure($failure);
        } finally {
            $pdo->setAttribute(\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY, true);
        }
    }

    /** A text as SQL writes it, on one line. */
    public function quote(string $text): string
    {
        return (string) $this->pdo()->quote($text);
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
                // A statement of its own was undone whole. One of several is tried again with the others.
                if ($this->isWithin || $try === self::TRIES || !in_array($failure->getCode(), self::TRY_AGAIN, true)) {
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
            throw new DatabaseFailure('PHP has no pdo_mysql.');
        }
        try {
            $pdo = new PDO(
                'mysql:host=' . $this->config->databaseHost . ';dbname=' . $this->config->databaseName . ';charset=utf8mb4',
                $this->config->databaseUser,
                $this->config->databasePassword,
                [
                    PDO::ATTR_ERRMODE                 => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_EMULATE_PREPARES        => false,
                    PDO::ATTR_TIMEOUT                 => 5,
                    \Pdo\Mysql::ATTR_FOUND_ROWS       => true,
                    \Pdo\Mysql::ATTR_MULTI_STATEMENTS => false,
                    \Pdo\Mysql::ATTR_LOCAL_INFILE     => false,
                ],
            );
            // A server may start a connection without autocommit, and then a change made alone is gone when the
            // request ends, so autocommit is turned on.
            // From 11.6.2 MariaDB refuses a locking read or a change of a row that another request changed after
            // this transaction's first read, with error 1020, so a busy preset's count would lose downloads once
            // three tries were refused. The work here takes its locks first and reads the newest row under them,
            // as on MySQL, so that refusal is turned off. The part in `/*M!110602 … */` is run by MariaDB 11.6.2
            // and later alone, so MySQL and an older MariaDB still connect and the host check can name them.
            $pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION', time_zone = '+00:00', autocommit = 1 /*M!110602 , innodb_snapshot_isolation = OFF */");
            if ($this->readOnly) {
                $pdo->exec('SET SESSION TRANSACTION READ ONLY');
            }
        } catch (PDOException $failure) {
            throw $this->down = self::failure($failure);
        }

        return $this->pdo = $pdo;
    }

    private function undo(PDO $pdo): void
    {
        try {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        } catch (PDOException) {
            // A connection that is gone has already ended its transaction.
            $this->pdo = null;
        }
    }

    private static function failure(PDOException $failure): DatabaseFailure
    {
        $number = $failure->errorInfo[1] ?? $failure->getCode();
        $number = is_numeric($number) ? (int) $number : 0;

        return new DatabaseFailure("The database answered error {$number}.", $number);
    }
}
