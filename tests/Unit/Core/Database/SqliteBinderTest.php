<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\SqliteBinder;
use App\Core\Database\SqliteStatement;
use PHPUnit\Framework\TestCase;

final class SqliteBinderTest extends TestCase
{
    // ---------------------------------------------------------------
    //  bindIntOrNull
    // ---------------------------------------------------------------

    public function testBindIntOrNullWithNonNullValue(): void
    {
        $stmt = $this->createMock(SqliteStatement::class);
        $stmt->expects(self::once())
            ->method('bindValue')
            ->with(':id', 42, SQLITE3_INTEGER);

        SqliteBinder::bindIntOrNull($stmt, ':id', 42);
    }

    public function testBindIntOrNullWithNull(): void
    {
        $stmt = $this->createMock(SqliteStatement::class);
        $stmt->expects(self::once())
            ->method('bindValue')
            ->with(':id', null, SQLITE3_NULL);

        SqliteBinder::bindIntOrNull($stmt, ':id', null);
    }

    public function testBindIntOrNullWithZero(): void
    {
        $stmt = $this->createMock(SqliteStatement::class);
        $stmt->expects(self::once())
            ->method('bindValue')
            ->with(':count', 0, SQLITE3_INTEGER);

        SqliteBinder::bindIntOrNull($stmt, ':count', 0);
    }

    public function testBindIntOrNullWithNegative(): void
    {
        $stmt = $this->createMock(SqliteStatement::class);
        $stmt->expects(self::once())
            ->method('bindValue')
            ->with(':delta', -5, SQLITE3_INTEGER);

        SqliteBinder::bindIntOrNull($stmt, ':delta', -5);
    }

    // ---------------------------------------------------------------
    //  bindTextOrNull
    // ---------------------------------------------------------------

    public function testBindTextOrNullWithNonNullValue(): void
    {
        $stmt = $this->createMock(SqliteStatement::class);
        $stmt->expects(self::once())
            ->method('bindValue')
            ->with(':name', 'hello', SQLITE3_TEXT);

        SqliteBinder::bindTextOrNull($stmt, ':name', 'hello');
    }

    public function testBindTextOrNullWithNull(): void
    {
        $stmt = $this->createMock(SqliteStatement::class);
        $stmt->expects(self::once())
            ->method('bindValue')
            ->with(':name', null, SQLITE3_NULL);

        SqliteBinder::bindTextOrNull($stmt, ':name', null);
    }

    public function testBindTextOrNullWithEmptyString(): void
    {
        $stmt = $this->createMock(SqliteStatement::class);
        $stmt->expects(self::once())
            ->method('bindValue')
            ->with(':name', '', SQLITE3_TEXT);

        SqliteBinder::bindTextOrNull($stmt, ':name', '');
    }

    // ---------------------------------------------------------------
    //  bindBoolAsIntOrNull
    // ---------------------------------------------------------------

    public function testBindBoolAsIntOrNullWithTrue(): void
    {
        $stmt = $this->createMock(SqliteStatement::class);
        $stmt->expects(self::once())
            ->method('bindValue')
            ->with(':active', 1, SQLITE3_INTEGER);

        SqliteBinder::bindBoolAsIntOrNull($stmt, ':active', true);
    }

    public function testBindBoolAsIntOrNullWithFalse(): void
    {
        $stmt = $this->createMock(SqliteStatement::class);
        $stmt->expects(self::once())
            ->method('bindValue')
            ->with(':active', 0, SQLITE3_INTEGER);

        SqliteBinder::bindBoolAsIntOrNull($stmt, ':active', false);
    }

    public function testBindBoolAsIntOrNullWithNull(): void
    {
        $stmt = $this->createMock(SqliteStatement::class);
        $stmt->expects(self::once())
            ->method('bindValue')
            ->with(':active', null, SQLITE3_NULL);

        SqliteBinder::bindBoolAsIntOrNull($stmt, ':active', null);
    }
}
