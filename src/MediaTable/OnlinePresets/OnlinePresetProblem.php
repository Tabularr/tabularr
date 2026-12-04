<?php

declare(strict_types=1);

namespace App\MediaTable\OnlinePresets;

/**
 * Why Online Presets has nothing to show, with the sentence a reader gets.
 *
 * It is the failure reason of a Result, so an answer can say which it is.
 */
enum OnlinePresetProblem: string
{
    /** The setting is off, so nothing was asked. */
    case Off = 'off';
    /** No answer came back. */
    case Unreached = 'unreached';
    /** No whole answer came back in time. */
    case Slow = 'slow';
    /** The server's certificate is not the website's. */
    case Unproved = 'unproved';
    /** The answer leads to another address. */
    case Elsewhere = 'elsewhere';
    /** Another request of this install waits for the website. */
    case Busy = 'busy';
    /** The website counts too many requests. */
    case TooMany = 'too_many';
    /** The website answers with a fault of its own. */
    case Unavailable = 'unavailable';
    /** The answer is larger than any the app reads. */
    case TooLarge = 'too_large';
    /** The answer is in a later shape than this version knows. */
    case Later = 'later';
    /** The answer is not what the website sends. */
    case Unreadable = 'unreadable';
    /** The website has no such preset, or none any more. */
    case Gone = 'gone';
    /** The list changed each time while its parts were read. */
    case Changed = 'changed';

    public function sentence(): string
    {
        $host = OnlinePresetClient::HOST;

        return match ($this) {
            self::Off => 'Online presets are off.',
            self::Unreached => "{$host} could not be reached from the machine Tabularr runs on.",
            self::Slow => "{$host} took too long to answer.",
            self::Unproved => "{$host} could not prove that it is the real website, so nothing was read.",
            self::Elsewhere => "{$host} sent the request to another address, and Tabularr does not follow it.",
            self::Busy => "Tabularr is still waiting for {$host}. Try again in a moment.",
            self::TooMany => "{$host} counts too many requests from this internet connection. Try again in a minute.",
            self::Unavailable => "{$host} is not available at the moment.",
            self::TooLarge => "{$host} answered with more than Tabularr reads.",
            self::Later => "{$host} answered in a format from a later version. Update Tabularr to read it.",
            self::Unreadable => "{$host} answered with something Tabularr cannot read.",
            self::Gone => "This preset is no longer on {$host}.",
            self::Changed => "{$host} changed its list while Tabularr read it. Try again in a moment.",
        };
    }

    /** Whether asking again can help. */
    public function isPassing(): bool
    {
        return !in_array($this, [self::Off, self::Later, self::Gone], true);
    }
}
