<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Models;

use App\Connections\Servarr\Models\ServarrCommand;
use App\Connections\Servarr\Models\ServarrCommandStatus;
use PHPUnit\Framework\TestCase;

/** Verifies command identifiers, wire statuses, and unsuccessful results. */
final class ServarrCommandTest extends TestCase
{
    public function testConstructedCommandsDefaultToASuccessfulResult(): void
    {
        $command = new ServarrCommand(1, 'RescanSeries', ServarrCommandStatus::Completed);
        self::assertFalse($command->unsuccessful);
    }

    public function testEveryWireStatusParsesWithoutChangingItsMeaning(): void
    {
        foreach (ServarrCommandStatus::cases() as $status) {
            $command = ServarrCommand::fromResponse(['id' => '1', 'name' => 'RescanSeries', 'status' => strtoupper($status->value)]);
            self::assertNotNull($command);
            self::assertSame(1, $command->id);
            self::assertSame('RescanSeries', $command->name);
            self::assertSame($status, $command->status);
            self::assertFalse($command->unsuccessful);
        }
    }

    public function testInvalidIdentifiersAndStatusesAreRejectedIndependently(): void
    {
        foreach ([0, -1, null, [], true, 'invalid'] as $id) {
            self::assertNull(ServarrCommand::fromResponse(['id' => $id, 'status' => 'completed']));
        }
        foreach (['', 'unknown', null, []] as $status) {
            self::assertNull(ServarrCommand::fromResponse(['id' => 1, 'status' => $status]));
        }
        self::assertNull(ServarrCommand::fromResponse([]));
    }

    public function testUnsuccessfulResultIsCaseInsensitiveAndNameIsOptional(): void
    {
        foreach (['unsuccessful', 'UNSUCCESSFUL', 'Unsuccessful'] as $result) {
            $command = ServarrCommand::fromResponse(['id' => 2, 'status' => 'completed', 'result' => $result]);
            self::assertNotNull($command);
            self::assertSame('', $command->name);
            self::assertTrue($command->unsuccessful);
        }
        $command = ServarrCommand::fromResponse(['id' => 2, 'status' => 'completed', 'result' => 'successful']);
        self::assertNotNull($command);
        self::assertFalse($command->unsuccessful);
    }
}
