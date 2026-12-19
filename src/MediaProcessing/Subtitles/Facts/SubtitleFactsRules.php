<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Facts;

use App\Config\Config;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleRegexProfile;

/**
 * The key of the rules a subtitle's facts are worked out under: the facts' version and the
 * shipped cleaning patterns. Kept facts carry it, so an update that changes either reads every
 * subtitle again.
 *
 * It is its own class so that a process which only asks whether facts are owed, such as the
 * background runner's Read New Subtitles duty, reads the key without building
 * {@see SubtitleContentFactsReader}, whose cleaner, language detector, and checks it never runs
 * and would hold for its whole life.
 */
final readonly class SubtitleFactsRules
{
    /** Raise this when what the facts hold or how they are worked out changes, so every kept answer is read again. */
    public const int VERSION = 14;

    private string $key;

    public function __construct(Config $config)
    {
        $patterns = @sha1_file($config->getAppDir() . '/' . SubtitleRegexProfile::SHIPPED);
        $this->key = self::VERSION . ':' . substr($patterns === false ? 'none' : $patterns, 0, 16);
    }

    public function key(): string
    {
        return $this->key;
    }
}
