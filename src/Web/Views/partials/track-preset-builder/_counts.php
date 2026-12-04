<?php

declare(strict_types=1);

/**
 * The menu badges, swapped out of band after every change to the form.
 *
 * @var array{audio: int, text: int, video: int, custom: int} $counts
 */

foreach ($counts as $countKey => $countValue) {
    $countOob = true;
    require __DIR__ . '/_count.php';
}
