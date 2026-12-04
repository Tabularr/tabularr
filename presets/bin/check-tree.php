<?php

declare(strict_types=1);

/**
 * Renders every page of a built tree with the tree's own classes alone, and reports what it found.
 *
 *   php presets/bin/check-tree.php TREE
 *
 * `build.php` runs it in a process of its own, so a class the tree lacks fails here and not on the
 * host. It prints the links of every page, the files they load, and the problems, as JSON.
 */

use PresetSite\Api\PublicApi;
use PresetSite\Catalog\Catalog;
use PresetSite\Catalog\Drawing;
use PresetSite\Catalog\GivenFile;
use PresetSite\Catalog\Kind;
use PresetSite\Catalog\Query;
use PresetSite\Http\WebRequest;
use PresetSite\PresetApp;
use PresetSite\View\Pages;
use Site\View\SiteUrls;

$root = rtrim($argv[1] ?? '', '/\\');
require $root . '/autoload.php';

$catalog  = Catalog::load($root);
$app      = new PresetApp(new Pages($root . '/site/templates', $root . '/templates', $catalog, new SiteUrls(SiteUrls::PRESETS)), handlers: [new PublicApi($catalog)]);
$problems = [];
$files    = [];
$main     = [];
$links    = [];
$pages    = 0;

$get = static function (string $url) use ($app): array {
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $response = $app->handle(WebRequest::get((string) parse_url($url, PHP_URL_PATH), array_filter(array_intersect_key($query, array_flip(Query::KEYS)), is_string(...))));

    return [$response->status, $response->body];
};

$sources = ['/', '/?sort=category', '/?q=zzzz', '/nothing-here'];
foreach (Kind::cases() as $kind) {
    $sources[] = '/?kind=' . $kind->value;
}
foreach ($catalog->presets as $preset) {
    $sources[] = $preset->url();
    foreach (Drawing::cases() as $drawing) {
        if ($drawing !== Drawing::Marks || $preset->kind === Kind::Style) {
            $sources[] = $preset->previewUrl($drawing) . '?theme=light';
        }
    }
    if ($get($preset->fileUrl()) !== [200, GivenFile::of($preset)]) {
        $problems[] = $preset->fileUrl() . ' does not answer the preset.';
    }
    [$status, $body] = $get('/api/2/presets/' . $preset->id . '.json');
    $answered        = json_decode($body, true);
    $answered        = is_array($answered) && is_array($answered['preset'] ?? null) ? $answered['preset'] : [];
    if ($status !== 200 || ($answered['file'] ?? null) !== $preset->json) {
        $problems[] = '/api/2/presets/' . $preset->id . '.json does not answer the preset with its file.';
    }
}
// The API answers its second version alone, so a tree that still answers the first was built from older code.
if ($get('/api/1/index.json')[0] !== 404) {
    $problems[] = '/api/1/index.json answers, which the API no longer does.';
}
for ($i = 0; isset($sources[$i]); $i++) {
    [$status, $body] = $get($sources[$i]);
    $pages++;
    if ($status !== ($sources[$i] === '/nothing-here' ? 404 : 200)) {
        $problems[] = "{$sources[$i]} answers {$status}.";
    }
    if (str_contains($body, '{theme}')) {
        $problems[] = "{$sources[$i]} has no theme.";
    }
    preg_match_all('~\s(?:href|src|data-src)="([^"#]+)(?:#[^"]*)?"~', $body, $found);
    foreach ($found[1] as $link) {
        $link = html_entity_decode($link, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        match (true) {
            str_starts_with($link, SiteUrls::MAIN . '/')                                                   => $main[substr($link, strlen(SiteUrls::MAIN))] = true,
            $link === SiteUrls::GITHUB                                                                     => null,
            preg_match('~^/(?:assets|preview-assets)/|^/favicon~', $link) === 1                            => $files[$link] = true,
            str_starts_with($link, '/') && !str_starts_with($link, '//') && !isset($links[$link])          => $links[$link] = $sources[$i],
            str_starts_with($link, '/') && !str_starts_with($link, '//')                                   => null,
            default                                                                                        => $problems[] = "{$sources[$i]} links to {$link}.",
        };
    }
    if ($i === count($sources) - 1) {
        // Every link is followed, and a list it opens is a source of more.
        foreach (array_diff(array_keys($links), $sources) as $link) {
            $sources[] = $link;
        }
    }
}

print json_encode(['pages' => $pages, 'files' => array_keys($files), 'main' => array_keys($main), 'problems' => array_values(array_unique($problems))], JSON_THROW_ON_ERROR);
