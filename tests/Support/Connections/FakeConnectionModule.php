<?php

declare(strict_types=1);

namespace Tests\Support\Connections;

use App\Connections\Registry\ConnectionModule;
use App\Connections\Registry\ConnectionTypeDescriptor;

/** A connection module whose descriptors a test sets, for installing a catalog of its own. */
final class FakeConnectionModule implements ConnectionModule
{
    /** @var list<ConnectionTypeDescriptor> */
    public static array $descriptors = [];

    /** @var list<class-string> */
    public static array $services = [];

    public static function descriptors(): array
    {
        return self::$descriptors;
    }

    public static function services(): array
    {
        return self::$services;
    }
}
