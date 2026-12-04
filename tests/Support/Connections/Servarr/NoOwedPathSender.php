<?php

declare(strict_types=1);

namespace Tests\Support\Connections\Servarr;

use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Updates\ServarrOwedPathSender;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * An owed folder sender for a test whose titles owe nothing. Each item comes back as given,
 * and each folder the code under test owes is recorded rather than stored.
 */
final class NoOwedPathSender extends ServarrOwedPathSender
{
    /** @var list<array{mediaTitleId: int, itemId: int, from: string, to: string, reason: string}> */
    public array $owed = [];

    /** @noinspection PhpMissingParentConstructorInspection deliberate: nothing is owed. */
    public function __construct() {}

    public function owe(ServarrContext $context, int $mediaTitleId, int $itemId, string $fromPath, string $toPath, string $reason): void
    {
        $this->owed[] = ['mediaTitleId' => $mediaTitleId, 'itemId' => $itemId, 'from' => $fromPath, 'to' => $toPath, 'reason' => $reason];
    }

    public function settle(ServarrContext $context, array $item, string $titlePath): Result
    {
        return Result::successWithArray($item, 'Nothing owed.', LogLevel::Debug);
    }

    public function sendOwed(ServarrContext $context): int
    {
        return 0;
    }
}
