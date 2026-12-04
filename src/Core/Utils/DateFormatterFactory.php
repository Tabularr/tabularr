<?php

declare(strict_types=1);

namespace App\Core\Utils;

use App\Config\Automatic\AutomaticSettings;
use App\Config\Config;
use App\Config\SettingsRegistry;

/**
 * Builds a DateFormatter from the `general.date_format` and `general.timezone` settings.
 *
 * The factory is stateless and never caches what it returns. It reads the settings from Config
 * on each call, and WebKernel re-hydrates Config's database-backed settings from VersionedCache
 * on every request, so a DateFormatter built here reflects a Settings save made in any worker.
 * The `$dateFormatter` template global is rebuilt per request in
 * WebRuntimeBootstrapper::beginRequest(), which is the one caller of {@see forBrowser()}.
 */
final class DateFormatterFactory
{
    public function __construct(
        private readonly Config $config,
        private readonly AutomaticSettings $automatic,
    ) {}

    /**
     * A formatter that carries no browser's language. Its callers use the fixed forms, such as
     * `absolute()` and `periodLabel()`, which read the same in every language.
     */
    public function create(): DateFormatter
    {
        return $this->build(null);
    }

    /**
     * A formatter for one response to a browser. Local Format writes in the language the
     * request's `Accept-Language` header prefers, or the server's when the header is blank or
     * names none this PHP knows. The language lives only on the returned instance.
     */
    public function forBrowser(string $acceptLanguage): DateFormatter
    {
        // Only Local Format reads the language, and the lookup costs about 0.4 ms.
        if ($this->config->settingString('general.date_format') !== DateFormatter::FORMAT_LOCALE) {
            return $this->build(null);
        }
        $language = class_exists(\Locale::class) ? \Locale::acceptFromHttp($acceptLanguage) : false;

        return $this->build($language === false ? null : $language);
    }

    private function build(?string $language): DateFormatter
    {
        return new DateFormatter(
            $this->config->settingString('general.date_format'),
            $this->resolveTimezone(),
            $language,
        );
    }

    /**
     * The configured zone, or the host's own when the setting is "Automatic".
     *
     * It is resolved to a concrete identifier here rather than passed through as the
     * sentinel. `DateFormatter` takes a timezone name and would read "auto" as an unknown
     * zone, and fall back to a different zone without saying so.
     */
    private function resolveTimezone(): string
    {
        $configured = $this->config->settingString('general.timezone');

        return SettingsRegistry::isAutoValue('general.timezone', $configured)
            ? $this->automatic->timezone()->value
            : $configured;
    }
}
