<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;

/**
 * The Reset-button baseline for a settings page: each field's canonical default, plus
 * whether every field is already sitting on it.
 *
 * A settings view that builds this inline has to spell out its own copy of the page's key
 * list, which is a third copy of a list {@see \App\Web\Config\SettingsPage} already
 * owns. A copy that falls behind leaves Reset skipping controls rendered next to ones it
 * does reset.
 *
 * Taking the keys as a parameter removes the copy. A view handed the page's keys has no
 * reason to name them, and the only list left is the enum's.
 */
final class SettingsPageBaseline
{
    /**
     * Build the defaults map and the all-at-defaults flag for one page.
     *
     * A field counts as being at its default when it is unset, stored empty, or stored
     * equal to the default. Unset and empty are folded in, because a blank directory field
     * means the data-root default applies, so offering to reset it would promise a change
     * that does nothing.
     *
     * @param list<string>               $keys   The page's fields, from SettingsPage::keys().
     * @param array<string, string|null> $values Stored values, as loaded from each key's owning store.
     * @return array{defaults: array<string, string>, allAtDefaults: bool}
     */
    public static function build(array $keys, array $values): array
    {
        $defaults = [];
        $allAtDefaults = true;

        foreach ($keys as $key) {
            $default = SettingsRegistry::defaultFor($key);
            $defaults[$key] = $default;

            $current = $values[$key] ?? null;
            if ($current === null || $current === '') {
                continue;
            }
            if (Cast::toString($current) !== $default) {
                $allAtDefaults = false;
            }
        }

        return ['defaults' => $defaults, 'allAtDefaults' => $allAtDefaults];
    }
}
