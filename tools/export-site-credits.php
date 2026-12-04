<?php

declare(strict_types=1);

/**
 * Writes site/content/credits.json, the open source projects the website's home page and
 * About page thank, from the app's `App\Web\About\ProjectCredits`.
 *
 * Run this after changing a credit, and commit the result. `SiteCreditsTest` builds the file in
 * memory and compares it, so a stale copy fails the build.
 *
 *     php tools/export-site-credits.php
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Web\About\ProjectCredit;
use App\Web\About\ProjectCredits;

/**
 * The credits as rows of the file.
 *
 * @param list<ProjectCredit> $credits
 * @return list<array{name: string, url: string, license: string, role: string, homepage: bool}>
 */
function site_credit_rows(array $credits): array
{
    $rows = [];
    foreach ($credits as $credit) {
        $rows[] = $credit->toArray();
    }

    return $rows;
}

/** The credits file's contents, as the site's `Site\Content\Credits` reads them. */
function site_credits_json(): string
{
    return json_encode(
        ['thanks' => site_credit_rows(ProjectCredits::thanks()), 'inspired_by' => site_credit_rows(ProjectCredits::inspiredBy())],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
    ) . "\n";
}

$invokedAs = $_SERVER['argv'] ?? [];
$isDirectRun = PHP_SAPI === 'cli'
    && is_array($invokedAs)
    && isset($invokedAs[0])
    && is_string($invokedAs[0])
    && realpath($invokedAs[0]) === realpath(__FILE__);

if ($isDirectRun) {
    $target = dirname(__DIR__) . '/site/content/credits.json';
    file_put_contents($target, site_credits_json());
    fwrite(STDOUT, 'Wrote ' . $target . PHP_EOL);
}
