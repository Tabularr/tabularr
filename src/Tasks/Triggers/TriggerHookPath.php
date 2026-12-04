<?php

declare(strict_types=1);

namespace App\Tasks\Triggers;

/**
 * The path of a trigger's hook, `/hooks/triggers/{uid}`, with the trigger's name after it when
 * a person reads it. The route reads only the uid, so a renamed trigger's old URL still fires.
 * The name segment follows `triggerUrlName()` in trigger-wizard.js, so both show one URL.
 */
final class TriggerHookPath
{
    /** Where every trigger's hook path starts. */
    public const string PREFIX = '/hooks/triggers/';

    /** The longest name segment a trigger URL carries, as `URL_NAME_MAX_LENGTH` in trigger-wizard.js. */
    private const int URL_NAME_MAX_LENGTH = 60;

    /** The path without the name segment. */
    public static function of(string $segment): string
    {
        return self::PREFIX . $segment;
    }

    /** The path ending with the trigger's name, as the trigger wizard builds it. */
    public static function named(string $segment, string $name): string
    {
        $slug = self::urlName($name);

        return self::of($segment) . ($slug === '' ? '' : '/' . $slug);
    }

    /**
     * The segment after `triggers/` in a hook URL, a uid or a row number from before trigger URLs
     * named a uid, or '' when the URL calls no trigger.
     */
    public static function segmentIn(string $url): string
    {
        return preg_match('~' . preg_quote(self::PREFIX, '~') . '([0-9a-f]{32}|\d+)(?:/|$)~', $url, $parts) === 1 ? $parts[1] : '';
    }

    /** Lowercase letters and digits joined by hyphens, accents dropped, cut to a whole word. */
    public static function urlName(string $name): string
    {
        $decomposed = \Normalizer::normalize($name, \Normalizer::FORM_KD);
        $bare = preg_replace('/[\x{0300}-\x{036F}]/u', '', is_string($decomposed) ? $decomposed : $name) ?? '';
        $slug = trim(preg_replace('/[^a-z0-9]+/', '-', mb_strtolower($bare)) ?? '', '-');
        if (strlen($slug) <= self::URL_NAME_MAX_LENGTH) {
            return $slug;
        }
        $wordEnd = strrpos(substr($slug, 0, self::URL_NAME_MAX_LENGTH + 1), '-');

        return rtrim($wordEnd !== false && $wordEnd > 0 ? substr($slug, 0, $wordEnd) : substr($slug, 0, self::URL_NAME_MAX_LENGTH), '-');
    }
}
