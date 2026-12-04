<?php

declare(strict_types=1);

namespace App\Core\Net;

/**
 * The stand-ins one export shows in place of addresses, such as `[address 1]`.
 *
 * One address has one stand-in for as long as the object lives, so a reader still sees which
 * lines are about the same caller. An export makes its own object, so a stand-in means nothing
 * beside another export.
 */
final class AddressStandIns
{
    /** @var array<string, int> The number of each address, keyed by its packed bytes. */
    private array $numbers = [];

    /** The stand-in of an address, the same for each way of writing it. */
    public function of(string $address): string
    {
        $packed = @inet_pton($address);
        // The prefix keeps a key of digits from becoming an integer.
        $key = 'a' . ($packed === false ? $address : $packed);
        $this->numbers[$key] ??= count($this->numbers) + 1;

        return '[address ' . $this->numbers[$key] . ']';
    }
}
