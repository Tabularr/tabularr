<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionDataCount;
use App\Connections\Registry\ConnectionDataKind;
use App\Connections\Registry\MissingConnection;
use App\Connections\Registry\MissingConnections;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Web\Services\MissingConnectionsHealthCheck;
use PHPUnit\Framework\TestCase;
use Tests\Support\Health\AssertsNotChecked;

/** The issue names each connection config.json lost and what the app holds of it, and clears with the last one. */
final class MissingConnectionsHealthCheckTest extends TestCase
{
    use AssertsNotChecked;

    public function testNothingIsReportedWhileNoneIsMissing(): void
    {
        self::assertSame([], $this->check(Result::successWithArray([]))->issues());
    }

    public function testOneConnectionIsNamedWithWhatItHolds(): void
    {
        $issue = $this->issue([$this->missing('Plex A', 'plex', [[ConnectionDataKind::Titles, 2], [ConnectionDataKind::Credits, 1]])]);

        self::assertSame('connections.missing_from_config', $issue->key);
        self::assertSame(HealthSeverity::Warning, $issue->severity);
        self::assertSame('A connection is missing from config.json', $issue->title);
        self::assertSame(
            'Tabularr does not use it and keeps its data: Plex A (Plex) with 2 titles.'
            . ' Add it again to use that data, or choose Clear Data on the Connections page.',
            $issue->message,
        );
        self::assertSame(['/settings/connections', 'Open Connections'], [$issue->actionUrl, $issue->actionLabel]);
        self::assertFalse($issue->dismissable, 'Adding it again or Clear Data is the answer.');
    }

    /** One that holds no title names what it holds instead, and a service it is named after stands once. */
    public function testSeveralConnectionsAreEachNamed(): void
    {
        $issue = $this->issue([
            $this->missing('Plex', 'plex', [[ConnectionDataKind::Labels, 2]]),
            $this->missing('Plex A', 'plex', [[ConnectionDataKind::Titles, 1]]),
            $this->missing('Anime', 'sonarr', []),
        ]);

        self::assertSame('3 connections are missing from config.json', $issue->title);
        self::assertSame(
            'Tabularr does not use them and keeps their data: Plex with 2 labels; Plex A (Plex) with 1 title; Anime (Sonarr).'
            . ' Add each again to use that data, or choose Clear Data on the Connections page.',
            $issue->message,
        );
    }

    /** A read that fails gives the muted row that says what could not be checked, so Status never says No problems detected. */
    public function testAnUnreadableTableSaysTheConnectionsWereNotChecked(): void
    {
        self::assertNotChecked($this->check(Result::databaseFailure('unreadable'))->issues(), MissingConnectionsHealthCheck::KEY);
    }

    /** @param list<MissingConnection> $missing */
    private function issue(array $missing): HealthIssue
    {
        $issues = $this->check(Result::successWithArray($missing))->issues();
        self::assertCount(1, $issues);

        return $issues[0];
    }

    /** @param Result<list<MissingConnection>> $listed */
    private function check(Result $listed): MissingConnectionsHealthCheck
    {
        $missing = self::createStub(MissingConnections::class);
        $missing->method('list')->willReturn($listed);

        return new MissingConnectionsHealthCheck($missing, self::createStub(ResultHandler::class));
    }

    /** @param list<array{ConnectionDataKind, int}> $counts */
    private function missing(string $name, string $type, array $counts): MissingConnection
    {
        return new MissingConnection(
            1,
            'one',
            new Connection('one', $name, $type, true, 'fixture.invalid', 1234, false, '', '', ''),
            array_map(static fn(array $count): ConnectionDataCount => new ConnectionDataCount($count[0], $count[1]), $counts),
        );
    }
}
