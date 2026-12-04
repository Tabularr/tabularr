<?php

declare(strict_types=1);

namespace App\Web\PlexProvider;

use App\Web\Http\Request;

/** The Plex server a request names itself as. Anyone who has the address can claim any name. */
final readonly class PlexProviderAsker
{
    public function __construct(
        public string $machineId,
        public string $name,
    ) {}

    public static function of(Request $request): self
    {
        return new self(
            self::cleaned((string) $request->getHeader('X-Plex-Client-Identifier', ''), '/[^A-Za-z0-9_-]/', 64),
            self::cleaned((string) $request->getHeader('X-Plex-Device-Name', ''), '/[^\p{L}\p{N} ._-]/u', 40),
        );
    }

    private static function cleaned(string $text, string $strip, int $length): string
    {
        return trim(mb_substr(preg_replace($strip, '', $text) ?? '', 0, $length));
    }
}
