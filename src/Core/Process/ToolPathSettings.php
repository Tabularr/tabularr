<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Config\Config;

/**
 * What the user said about where a tool lives, from config.json and nowhere else.
 *
 * It is the narrow half of {@see ToolPathResolver}, split out so the resolver can answer
 * which program goes in a command without a dependency cycle. The resolver consults
 * {@see ToolAvailability}, which consults {@see ToolLocator}, and the locator needs the
 * configured value. Both read it from here, so one place knows a `tools.*_path` key exists.
 *
 * Reads go through `fileSetting*()` rather than `setting*()`, because the latter returns the
 * registry default for a `store => file` key, which here would ignore every configured path
 * while the app kept working off `PATH`.
 */
final class ToolPathSettings
{
    public function __construct(private readonly Config $config) {}

    /** The configured path for this tool, or `''` when the user named none. */
    public function configured(ExternalTool $tool): string
    {
        return self::normalize($this->config->fileSettingString($tool->settingKey()));
    }

    /** Whether an explicit path is configured, rather than a search. */
    public function isConfigured(ExternalTool $tool): bool
    {
        return $this->configured($tool) !== '';
    }

    /**
     * The folders a person at the server listed by hand, so any program in them may run.
     *
     * @return list<string>
     */
    public function trustedFolders(): array
    {
        return self::trustedFoldersIn($this->config);
    }

    /**
     * The same list for {@see \App\Core\Files\AppFileBoundary}, which is static because it runs
     * in layers below the container's wiring.
     *
     * @return list<string>
     */
    public static function trustedFoldersIn(Config $config): array
    {
        return $config->fileSettingStringList('tools.trusted_folders');
    }

    /**
     * Trims a configured value and unwraps one surrounding quote pair.
     *
     * Windows Explorer's "Copy as path" yields `"C:\Program Files\ffmpeg\ffmpeg.exe"` with
     * the quotes, and that is what a user pastes into the settings field. Kept verbatim, the
     * quotes become part of the filename or get double-wrapped by `escapeshellarg()`, and
     * either way the tool is not found at a path that is correct on screen. A quote is not
     * legal in a Windows filename, and a POSIX path wrapped in quotes means the same path,
     * so unwrapping is the right reading.
     *
     * {@see ToolLocator::locateCandidate()} uses it too, so the validate-as-you-type probe
     * reads a candidate the way the runtime will.
     */
    public static function normalize(string $value): string
    {
        $value = trim($value);
        if (strlen($value) >= 2) {
            $first = $value[0];
            if (($first === '"' || $first === "'") && str_ends_with($value, $first)) {
                $value = trim(substr($value, 1, -1));
            }
        }

        return $value;
    }
}
