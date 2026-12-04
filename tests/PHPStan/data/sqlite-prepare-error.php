<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

use App\Core\Database\SqliteConnection;
use App\Core\Models\Result;

final class SqlitePrepareErrorFixture
{
    private SqliteConnection $db;
    private object $logger;

    public function swallowedNoLog(): ?string
    {
        $stmt = $this->db->prepare('SELECT 1');
        if ($stmt === false) {
            return null;
        }

        return 'ok';
    }

    public function loggedWarning(): ?string
    {
        $stmt = $this->db->prepare('SELECT 1');
        if ($stmt === false) {
            $this->logger->warning('prepare failed: ' . $this->db->lastErrorMsg());
            return null;
        }

        return 'ok';
    }

    public function returnsResultFailure(): Result
    {
        $stmt = $this->db->prepare('SELECT 1');
        if ($stmt === false) {
            return Result::databaseFailure('prepare failed: ' . $this->db->lastErrorMsg());
        }

        return Result::success();
    }

    public function throwsOnFailure(): void
    {
        $stmt = $this->db->prepare('SELECT 1');
        if (!$stmt) {
            throw new \RuntimeException('prepare failed: ' . $this->db->lastErrorMsg());
        }

        $stmt->execute();
    }

    public function swallowedBangCheck(): void
    {
        $stmt = $this->db->prepare('SELECT 1');
        if (!$stmt) {
            return;
        }

        $stmt->execute();
    }
}

