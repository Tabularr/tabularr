<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * Where a processor's output is written while it is being produced.
 *
 * `Beside` is the default because a temp file in the source's own folder is on the
 * source's own filesystem, which makes the install a rename by construction rather than by
 * configuration. On the `.deb`, the Docker image and the Windows service the data root and
 * the media mount are different filesystems, so a temp directory under the data root
 * copies every finished file across devices.
 */
enum TempPlacement: string
{
    /** `<the source file's folder>/.tmp/`, the same filesystem, so the install is a rename. */
    case Beside = 'beside';

    /** The configured `temp_dir`. A rename when it shares the device, a verified copy otherwise. */
    case Custom = 'custom';

    /**
     * The stored value, or the default when it is blank or unrecognized.
     *
     * An unrecognized value resolves to `Beside` rather than failing. The value comes from
     * config.json, which a person can edit, and the safe answer to a typo there is the
     * placement that works everywhere rather than a task that refuses to run.
     */
    public static function fromSetting(string $value): self
    {
        return self::tryFrom(strtolower(trim($value))) ?? self::Beside;
    }

    /** @return list<self> */
    public static function casesInUiOrder(): array
    {
        return [self::Beside, self::Custom];
    }

    public function label(): string
    {
        return match ($this) {
            self::Beside => 'Beside the File',
            self::Custom => 'A Custom Directory',
        };
    }
}
