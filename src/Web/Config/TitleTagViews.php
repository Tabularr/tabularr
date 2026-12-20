<?php

declare(strict_types=1);

namespace App\Web\Config;

use App\Core\Utils\NameMark;

/**
 * The views of the Title Tags page that the settings search lands on, with the words the nav and
 * the pane show for each. The nav, the pane, and the search read them here, so they say the same.
 */
final class TitleTagViews
{
    /** @var array<string, array{key: string, label: string, description: string}> each by the view it opens */
    public const array SEARCHED = [
        'rules' => [
            'key' => 'tags.view.rules',
            'label' => 'Auto Tagging',
            'description' => 'A rule assigns its tags to every title that matches its conditions.',
        ],
        'sets' => [
            'key' => 'tags.view.sets',
            'label' => 'Tag Sets',
            'description' => 'Tags with their groups and looks, and the ' . NameMark::OPEN . 'Auto Tagging' . NameMark::CLOSE . ' rules that fill them. A set adds its rules turned off and sends nothing to an app.',
        ],
    ];

    private function __construct() {}

    /** The view a settings search key opens, or null for a key of no view. */
    public static function viewOfKey(string $key): ?string
    {
        foreach (self::SEARCHED as $view => $entry) {
            if ($entry['key'] === $key) {
                return $view;
            }
        }

        return null;
    }
}
