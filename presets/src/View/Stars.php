<?php

declare(strict_types=1);

namespace PresetSite\View;

use PresetSite\Ratings\Score;
use Site\View\Html;

/**
 * A rating as gold stars, the app's own color for them, with its average and its count. Under five ratings
 * nothing of them shows, and the stars say so.
 */
final class Stars
{
    public static function starsHtml(Score $score): string
    {
        if (!$score->isShown()) {
            return '<span class="ps-few">' . ($score->ratings === 0 ? 'No ratings yet' : 'Under ' . Score::LEAST . ' ratings') . '</span>';
        }
        $average = $score->stars / $score->ratings;
        $html    = '<span class="ps-stars" role="img" aria-label="' . Html::e($score->average() . ' of 5, from ' . number_format($score->ratings) . ' ratings') . '">';
        for ($star = 1; $star <= 5; $star++) {
            $html .= '<span class="' . ($average >= $star - 0.25 ? 'on' : ($average >= $star - 0.75 ? 'half' : 'off')) . '" aria-hidden="true">★</span>';
        }

        return $html . '<b aria-hidden="true">' . Html::e($score->average()) . '</b><span aria-hidden="true">(' . Html::e(number_format($score->ratings)) . ')</span></span>';
    }

    /** When a preset was updated, as a card says it: "Updated 4 days ago" within two weeks, else its version. */
    public static function when(string $updated, int $number, int $now): string
    {
        $days = $updated === '' ? PHP_INT_MAX : intdiv(max(0, $now - (int) strtotime($updated . ' UTC')), 86_400);

        return match (true) {
            $days === 0  => 'Updated today',
            $days === 1  => 'Updated yesterday',
            $days <= 14  => 'Updated ' . $days . ' days ago',
            default      => 'Version ' . $number,
        };
    }
}
