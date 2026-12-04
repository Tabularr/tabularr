<?php

declare(strict_types=1);

namespace App\Updates;

/**
 * The public keys this build trusts for the update feed, from the oldest to the newest.
 *
 * The file beside this class holds one key a line. The first is the active key, and the last is
 * the spare, whose private half is in the backup alone. `deploy/release-signing` writes the file.
 */
final readonly class UpdateSigningKeys
{
    public const string FILE = __DIR__ . '/release-signing-keys.txt';

    /** @param list<UpdateSigningKey> $keys */
    public function __construct(public array $keys) {}

    /** The keys a file lists, where a line that starts with `#` is a comment. */
    public static function fromFile(string $file = self::FILE): self
    {
        $keys = [];
        foreach (is_file($file) ? file($file, FILE_IGNORE_NEW_LINES) ?: [] : [] as $line) {
            $key = str_starts_with(trim($line), '#') ? null : UpdateSigningKey::parse($line);
            if ($key !== null) {
                $keys[] = $key;
            }
        }

        return new self($keys);
    }
}
