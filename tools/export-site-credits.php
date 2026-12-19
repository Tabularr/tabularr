<?php

declare(strict_types=1);

/**
 * Writes the open source projects Tabularr thanks, from the app's `App\Web\About\ProjectCredits`,
 * into site/content/credits.json, which the website's home page and About page read, and into
 * the Thank you section of README.md, between its two marker comments.
 *
 * Run this after changing a credit, and commit both files. `SiteCreditsTest` builds each in
 * memory and compares it, so a stale copy fails the build.
 *
 *     php tools/export-site-credits.php
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Core\Utils\NameMark;
use App\Web\About\ProjectCredit;
use App\Web\About\ProjectCredits;

/** The comment that opens the credits in README.md. */
const SITE_CREDITS_README_START = '<!-- credits:start. tools/export-site-credits.php writes the lists below from the app. -->';

/** The comment that closes the credits in README.md. */
const SITE_CREDITS_README_END = '<!-- credits:end -->';

/** The sentence the About page puts before the projects Tabularr is built on. */
const SITE_CREDITS_THANKS_LEAD = 'Tabularr is built on these open source projects. Every package carries THIRD-PARTY-NOTICES.txt with each license in full, and Settings → About in Tabularr opens it.';

/** The sentence the About page puts before the projects that shaped Tabularr. */
const SITE_CREDITS_INSPIRED_LEAD = 'These projects shaped how Tabularr works, through their ideas or their code.';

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
        // The site and the README read a credit as plain text, so a name the app marks in a role
        // is written as its words alone.
        $rows[] = array_replace($credit->toArray(), ['role' => NameMark::plain($credit->role)]);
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

/**
 * The credits as a Markdown table, one row a project, with its link, what it does for
 * Tabularr, and its license, which GitHub renders as the About page lists them.
 *
 * @param list<ProjectCredit> $credits
 */
function site_credits_readme_table(array $credits): string
{
    $cell = static fn(string $text): string => str_replace('|', '\|', $text);
    $table = "| Project | What it does for Tabularr | License |\n|---|---|---|\n";
    foreach ($credits as $credit) {
        $table .= '| [' . $cell($credit->name) . '](' . $credit->url . ') | ' . $cell(NameMark::plain($credit->role)) . ' | ' . $cell($credit->license) . " |\n";
    }

    return $table;
}

/**
 * What README.md holds between its two credit markers: the projects Tabularr is built on, then
 * under Inspired by the projects that shaped it, each list after the About page's sentence.
 */
function site_credits_readme_lists(): string
{
    return SITE_CREDITS_THANKS_LEAD . "\n\n"
        . site_credits_readme_table(ProjectCredits::thanks()) . "\n"
        . "### Inspired by\n\n"
        . SITE_CREDITS_INSPIRED_LEAD . "\n\n"
        . site_credits_readme_table(ProjectCredits::inspiredBy());
}

/**
 * README.md with the current credits between its two markers. A README without exactly one of
 * each marker, in order, comes back unchanged, which `SiteCreditsTest` reports.
 */
function site_credits_readme_with_lists(string $readme): string
{
    $start = strpos($readme, SITE_CREDITS_README_START);
    $end = strpos($readme, SITE_CREDITS_README_END);
    if ($start === false || $end === false || $end < $start
        || substr_count($readme, SITE_CREDITS_README_START) !== 1 || substr_count($readme, SITE_CREDITS_README_END) !== 1) {
        return $readme;
    }
    $from = $start + strlen(SITE_CREDITS_README_START);

    return substr($readme, 0, $from) . "\n\n" . site_credits_readme_lists() . "\n" . substr($readme, $end);
}

$invokedAs = $_SERVER['argv'] ?? [];
$isDirectRun = PHP_SAPI === 'cli'
    && is_array($invokedAs)
    && isset($invokedAs[0])
    && is_string($invokedAs[0])
    && realpath($invokedAs[0]) === realpath(__FILE__);

if ($isDirectRun) {
    $root = dirname(__DIR__);
    $target = $root . '/site/content/credits.json';
    file_put_contents($target, site_credits_json());
    fwrite(STDOUT, 'Wrote ' . $target . PHP_EOL);

    $readmePath = $root . '/README.md';
    $readme = (string) file_get_contents($readmePath);
    $written = site_credits_readme_with_lists($readme);
    if ($written === $readme && (substr_count($readme, SITE_CREDITS_README_START) !== 1 || substr_count($readme, SITE_CREDITS_README_END) !== 1)) {
        fwrite(STDERR, 'README.md needs one ' . SITE_CREDITS_README_START . ' and one ' . SITE_CREDITS_README_END . ', in that order, in its Thank you section.' . PHP_EOL);
        exit(1);
    }
    file_put_contents($readmePath, $written);
    fwrite(STDOUT, 'Wrote the credits in ' . $readmePath . PHP_EOL);
}
