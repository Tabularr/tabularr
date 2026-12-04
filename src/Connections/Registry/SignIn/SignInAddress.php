<?php

declare(strict_types=1);

namespace App\Connections\Registry\SignIn;

/** One address a signed-in server answers at, in the fields of the connection dialog. */
final readonly class SignInAddress
{
    public function __construct(
        public string $address,
        public int $port,
        public bool $ssl,
        public bool $local,
    ) {}

    /** @return array{address: string, port: int, ssl: bool, local: bool} */
    public function toArray(): array
    {
        return ['address' => $this->address, 'port' => $this->port, 'ssl' => $this->ssl, 'local' => $this->local];
    }
}
