<?php

declare(strict_types=1);

namespace App\Core\Utils;

use App\Core\ScriptTaskApi;

#[ScriptTaskApi('Colors a task log line as the built-in tasks do.')]
class DisplayUtils
{
    /**
     * @param string $txt_color
     * @param string $bg_color
     * @return string
     */
    public function color(string $txt_color = '', string $bg_color = ''): string
    {
        // Text color codes
        $text_colors = [
            'black'         => "\e[0;30",
            'dark gray'     => "\e[1;30",
            'red'           => "\e[0;31",
            'light red'     => "\e[1;31",
            'green'         => "\e[0;32",
            'light green'   => "\e[1;32",
            'brown'         => "\e[0;33",
            'yellow'        => "\e[1;33",
            'blue'          => "\e[0;34",
            'light blue'    => "\e[1;34",
            'magenta'       => "\e[0;35",
            'light magenta' => "\e[1;35",
            'cyan'          => "\e[0;36",
            'light cyan'    => "\e[1;36",
            'light gray'    => "\e[0;37",
            'white'         => "\e[1;37",
        ];

        // Background color codes
        $bg_colors = [
            'black'       => ';40',
            'red'         => ';41',
            'green'       => ';42',
            'yellow'      => ';43',
            'blue'        => ';44',
            'magenta'     => ';45',
            'cyan'        => ';46',
            'light gray'  => ';47',
            'transparent' => '',
        ];

        // Reset code
        $reset = "\e[0m";

        if (empty($txt_color)) {
            return $reset;
        }

        $txt_color = strtolower($txt_color);
        $bg_color = strtolower($bg_color);

        // The text color code, defaulting to reset when the name is unknown.
        $textCode = $text_colors[$txt_color] ?? $reset;

        // The background code when one was given and is known, and otherwise nothing.
        $bgCode = !empty($bg_color) && isset($bg_colors[$bg_color])
            ? $bg_colors[$bg_color]
            : '';

        // The trailing 'm' completes the ANSI sequence.
        return $textCode . $bgCode . 'm';
    }

    public function colorReset(): string
    {
        return $this->color();
    }

    /**
     * Strips the SGR color sequences {@see color()} emits.
     *
     * Color is a stdout affordance and nothing else. It is meaningless in a log file and
     * breaks `grep`, because the escape bytes sit between "File: " and the path, so a
     * path-anchored search misses the line. It is also unreadable in the task-log modal,
     * which renders stored text verbatim. This is the single owner of the escape pattern,
     * so every persisting sink strips through here instead of inventing its own regex.
     *
     * The pattern covers SGR only, meaning `ESC[…m`. {@see color()} emits nothing else, and
     * a broader CSI pattern would start eating byte sequences that are legitimate log
     * content.
     *
     * It is static because the callers are sinks and repositories that must not take a
     * DisplayUtils dependency to drop eleven bytes.
     */
    public static function stripColor(string $text): string
    {
        // ESC is absent from almost every line, and this runs once per line per sink for
        // every line of a scan, so the regex stays off the hot path.
        if (!str_contains($text, "\e")) {
            return $text;
        }

        return (string) preg_replace('/\x1b\[[0-9;]*m/', '', $text);
    }
}
