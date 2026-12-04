<?php

declare(strict_types=1);

namespace App\MediaTable\Presets;

use App\Core\AppVersion;

/**
 * The version of the app a preset file says it was made with.
 *
 * Anyone can write one, so it decides words alone and never whether a part is taken or refused.
 * A development build has no version of its own and writes {@see AppVersion::UNSTAMPED}.
 */
final readonly class PresetMaker
{
    /** The file's key, beside its `version`. */
    public const string KEY = 'made_with';

    private function __construct(public string $version) {}

    /**
     * What a file made by this app carries: the release without its build number, or
     * {@see AppVersion::UNSTAMPED} for a build no packaging script stamped.
     *
     * @param bool|null $packaged Null reads {@see AppVersion::isPackaged()}, which no test run is.
     */
    public static function ofThisApp(?bool $packaged = null): string
    {
        return $packaged ?? AppVersion::isPackaged()
            ? AppVersion::composeFull(AppVersion::VERSION, '', AppVersion::CHANNEL)
            : AppVersion::UNSTAMPED;
    }

    /** The maker a file names, or null for a file that names none or whose text is no version. */
    public static function fromFile(mixed $value): ?self
    {
        $isVersion = is_string($value)
            && ($value === AppVersion::UNSTAMPED || preg_match('/^\d{1,4}(?:\.\d{1,4}){2}(?:\.\d{1,8})?(?:-[a-z0-9]{1,12}(?:\.\d{1,4})?)?$/D', $value) === 1);

        return $isVersion ? new self($value) : null;
    }

    /** The maker as a page names it, such as `Tabularr 0.1.0-beta`. */
    public function label(): string
    {
        return $this->version === AppVersion::UNSTAMPED ? 'a development build of ' . AppVersion::NAME : AppVersion::NAME . ' ' . $this->version;
    }

    /**
     * Whether the file names a later version than the running one, which reads its build number
     * too, as {@see AppVersion::compare()} does. A development build has no place in that order.
     *
     * @param string|null $running Null is this build's {@see AppVersion::full()}.
     */
    public function isLater(?string $running = null): bool
    {
        return AppVersion::isNewerThan($this->version, $running);
    }

    /** @param string|null $running Null is this build's {@see AppVersion::full()}. */
    public function sentence(?string $running = null): string
    {
        return 'The preset was made with ' . ($this->isLater($running) ? 'a later version, ' : '') . $this->label() . '.';
    }
}
