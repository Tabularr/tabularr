<?php

declare(strict_types=1);

namespace PresetSite\Drawings;

use PresetSite\Database\Database;
use PresetSite\GitHub\HttpTransport;
use PresetSite\Host\HostConfig;
use PresetSite\Host\SiteLog;

/**
 * Asks the site's own drawing process what a preset is and how it looks, one or two at a time.
 */
final readonly class DrawClient
{
    /** The script of the drawing process. */
    public const string PATH = '/draw.php';

    /** More than the answer with a preset's drawings takes. */
    public const int MAX_BYTES = 8_388_608;

    /** How long the answer may take, which is longer than the drawing process has. */
    public const int SECONDS = 8;

    /** How many presets are drawn at once. */
    private const int SLOTS = 2;

    /** A kept file holds no more than a later release can draw again, with some room for a longer name. */
    private const int MAX_KEPT_BYTES = DrawSeal::MAX_BYTES - 1_024;

    private const string BUSY = 'Too many presets are being drawn at the moment. Try again in a few seconds.';

    private const string YOURS = 'Another preset of yours is being drawn at the moment. Wait until it is done.';

    private const string BROKEN = 'The preset could not be drawn. It was written down, and it may be a problem of this website. Try again later.';

    /**
     * @param string $root The tree, which holds the key of the seal.
     */
    public function __construct(
        private HostConfig $config,
        private string $root,
        private Database $database,
        private HttpTransport $http,
        private SiteLog $log,
        private int $now,
    ) {}

    /**
     * The preset of a file's text that a person sent, or why there is none. A person has one drawn at a time, so
     * that nobody alone keeps the others waiting.
     */
    public function drawFor(int $person, string $text): DrawnPreset|DrawRefusal
    {
        $lock = 'draws ' . $person;
        if (!$this->database->takeLock($lock)) {
            return new DrawRefusal([self::YOURS], DrawFault::Busy);
        }
        try {
            $drawn = $this->draw($text);
        } finally {
            $this->database->freeLock($lock);
        }

        return $drawn instanceof DrawnPreset && strlen($drawn->json) > self::MAX_KEPT_BYTES
            ? new DrawRefusal([sprintf('A preset takes at most %d KB as Tabularr’s Export writes it. This one has %d KB.', self::MAX_KEPT_BYTES / 1024, (int) ceil(strlen($drawn->json) / 1024))])
            : $drawn;
    }

    /**
     * The preset of a file's text, or why there is none.
     */
    public function draw(string $text, DrawMode $mode = DrawMode::Whole): DrawnPreset|DrawRefusal
    {
        if (strlen($text) > DrawSeal::MAX_BYTES) {
            return new DrawRefusal([sprintf('A preset takes at most %d KB. This one has %d KB.', DrawSeal::MAX_BYTES / 1024, (int) ceil(strlen($text) / 1024))]);
        }
        $seal = DrawSeal::make($this->root);
        if ($seal === null) {
            $this->log->write('The key for drawing could not be made.');

            return new DrawRefusal([self::BROKEN], DrawFault::Broken);
        }
        for ($slot = 1; $slot <= self::SLOTS; $slot++) {
            if ($this->database->takeLock('draw' . $slot)) {
                try {
                    return $this->ask($seal, $text, $mode);
                } finally {
                    $this->database->freeLock('draw' . $slot);
                }
            }
        }

        return new DrawRefusal([self::BUSY], DrawFault::Busy);
    }

    private function ask(DrawSeal $seal, string $text, DrawMode $mode): DrawnPreset|DrawRefusal
    {
        $reply    = $this->http->send('POST', $this->config->url . self::PATH, ['Content-Type: application/json', 'User-Agent: presets.tabularr.com', ...$seal->headers($text, $this->now, $mode)], $text);
        $answer   = $reply === null || $reply->status !== 200 ? [] : $reply->object();
        $problems = $answer['problems'] ?? null;
        if (is_array($problems) && $problems !== []) {
            return new DrawRefusal(array_values(array_filter($problems, is_string(...))));
        }
        $preset = is_array($answer['preset'] ?? null) ? DrawnPreset::fromAnswer($answer['preset']) : null;
        if ($preset === null) {
            $this->log->write('The drawing process gave no preset: ' . ($reply === null ? 'no answer' : $reply->status) . '.');

            return new DrawRefusal([self::BROKEN], DrawFault::Broken);
        }

        return is_string($preset) ? new DrawRefusal([$preset]) : $preset;
    }
}
