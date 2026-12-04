<?php

declare(strict_types=1);

namespace App\Connections\Registry;

/**
 * The one class of an adapter that the composition root names.
 *
 * `ConnectionsDefinitions::MODULES` lists every module. {@see ConnectionTypes} installs the
 * descriptors at boot, before the container exists, so both methods are static and read no
 * configuration, filesystem or request state.
 */
interface ConnectionModule
{
    /** @return list<ConnectionTypeDescriptor> one per connection type this adapter speaks, in dialog order */
    public static function descriptors(): array;

    /** @return list<class-string> the services that implement a connection port */
    public static function services(): array;
}
