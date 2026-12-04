<?php

declare(strict_types=1);

namespace Tests\Support\Connections;

use App\Connections\Registry\ConnectionModule;
use App\Connections\Registry\ConnectionTypeDescriptor;

/** A second {@see FakeConnectionModule}, for a catalog two modules contribute to. */
final class SecondFakeConnectionModule implements ConnectionModule
{
    /** @var list<ConnectionTypeDescriptor> */
    public static array $descriptors = [];

    public static function descriptors(): array
    {
        return self::$descriptors;
    }

    public static function services(): array
    {
        return [];
    }
}
