<?php

declare(strict_types=1);

namespace PresetSite\Accounts;

/**
 * An internet address as the limits count it: an IPv4 address whole, and of an IPv6 address its network,
 * because one connection has every address of its network.
 */
final class Address
{
    /** The bits of the network one connection has. */
    public const int NETWORK = 64;

    /** The bits of the widest network one customer is given. */
    public const int CUSTOMER = 48;

    /** What an IPv4 address written as an IPv6 one starts with. */
    private const string MAPPED = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

    /**
     * @param int $prefix How many bits of an IPv6 address count, a multiple of eight.
     */
    public static function counted(string $address, int $prefix = self::NETWORK): string
    {
        // A zone, such as `%eth0`, names an interface and no visitor.
        $bytes = @inet_pton(explode('%', $address)[0]);
        if ($bytes === false) {
            return $address;
        }
        if (strlen($bytes) === 16 && str_starts_with($bytes, self::MAPPED)) {
            $bytes = substr($bytes, strlen(self::MAPPED));
        }
        if (strlen($bytes) === 16) {
            $bytes = str_pad(substr($bytes, 0, intdiv($prefix, 8)), 16, "\0");
        }

        return (string) inet_ntop($bytes);
    }
}
