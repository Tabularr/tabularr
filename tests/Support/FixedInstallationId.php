<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Config\InstallationId;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/** An {@see InstallationId} with a name of its own and no database, for the tests of what reads and writes NFO files. */
final class FixedInstallationId extends InstallationId
{
    /** The name of the installation a test runs as. */
    public const string ID = '0123456789abcdef';

    /** The name of another installation on the same share. */
    public const string OTHER = 'fedcba9876543210';

    /** The host and data folder a test runs in. */
    public const string PLACE = '1111222233334444';

    /** Another host's, or another data folder's. */
    public const string OTHER_PLACE = '5555666677778888';

    /**
     * @param string $id The name, or '' for an installation whose database does not answer.
     * @param string $place Where it runs, see {@see InstallationId::place()}.
     */
    public function __construct(private readonly string $id = self::ID, private readonly string $place = self::PLACE) {}

    #[\Override]
    public function place(): string
    {
        return $this->place;
    }

    #[\Override]
    public function value(): Result
    {
        return $this->id === ''
            ? Result::databaseFailure('The library database did not answer.')
            : Result::successWithString($this->id, '', LogLevel::Debug);
    }
}
