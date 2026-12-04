<?php

declare(strict_types=1);

namespace App\Config\Deployment;

/**
 * Whether the web server's PHP has FFI.
 *
 * {@see CaddyfileRenderer} emits `php_ini ffi.enable 1` only when this says FFI is there. A
 * runtime without it gets no line, because a setting for an extension that is not there
 * changes nothing.
 */
final readonly class FfiSupply
{
    private function __construct(
        public bool $available,
    ) {}

    public static function builtIn(): self
    {
        return new self(true);
    }

    public static function none(): self
    {
        return new self(false);
    }

    /**
     * FFI as the server gets it.
     *
     * The render runs on the same binary and php.ini as the server, so FFI loaded here is FFI
     * loaded there.
     */
    public static function detect(bool $loadedHere): self
    {
        return $loadedHere ? self::builtIn() : self::none();
    }
}
