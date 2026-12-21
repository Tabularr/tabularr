<?php

declare(strict_types=1);

/**
 * Uploads one of the three websites to its host over SSH, and switches the live website to it.
 *
 *   php tools/upload-website.php site|presets|feedback [--stage] [--preview] [--tree=DIR] [--no-pictures]
 *   php tools/upload-website.php WEBSITE switch [--to=ID [--allow-preview]]
 *   php tools/upload-website.php WEBSITE rollback|status|check
 *   php tools/upload-website.php WEBSITE probe [--link-test]
 *   php tools/upload-website.php site runtimes
 *
 * Every form takes `--dry-run`, which prints each step and remote command without connecting,
 * `--config=FILE`, the maintainer's file of hosts and folders, by default `~/.tabularr/website-upload.json`,
 * and `--ca-file=FILE`, the certificate authorities that the requests to the live website trust. The
 * setting `ca` in the file does the same for every run. Without either, the requests trust the file PHP's
 * `curl.cainfo` names, or else a bundle found on this computer, such as Git for Windows' own, and the
 * run's first line says which.
 * A `--preview` upload waits on the host, and `switch --to=ID --allow-preview` puts that preview build live,
 * for a closed test before the release's tag exists. An upload of tabularr.com also carries each pinned
 * runtime file that a build downloads, and `site runtimes` carries them alone, for a pin that moved between
 * two uploads. The website's README "Uploading the websites" describes each step.
 */

$repository = dirname(__DIR__);
if (!is_file($repository . '/vendor/autoload.php')) {
    fwrite(STDERR, "Run composer install in {$repository} and then this command again, because the checkout has no vendor/.\n");
    exit(1);
}
require_once $repository . '/vendor/autoload.php';
require_once __DIR__ . '/prepare-release-core.php';
require_once __DIR__ . '/upload-website-core.php';
$setup = UploadSite::setupProblem($repository, static fn(string $class): bool => class_exists($class));
if ($setup !== null) {
    fwrite(STDERR, $setup . "\n");
    exit(1);
}

$usage = "Usage: php tools/upload-website.php site|presets|feedback [upload|switch|rollback|status|check|probe|runtimes] [--stage] [--preview] [--tree=DIR] [--to=ID] [--allow-preview] [--no-pictures] [--link-test] [--dry-run] [--config=FILE] [--ca-file=FILE]\n";
$site  = UploadSite::tryFrom($argv[1] ?? '');
$words = array_slice($argv, 2);
$action = isset($words[0]) && !str_starts_with($words[0], '--') ? array_shift($words) : 'upload';
$options = [];
foreach ($words as $word) {
    if (preg_match('/^--(tree|to|config|ca-file)=(.+)$/sD', $word, $match) === 1) {
        $options[$match[1]] = $match[2];
    } elseif (preg_match('/^--(stage|preview|allow-preview|no-pictures|link-test|dry-run)$/D', $word, $match) === 1) {
        $options[$match[1]] = true;
    } else {
        fwrite(STDERR, "Unknown argument: {$word}\n" . $usage);
        exit(2);
    }
}
if ($site === null || !in_array($action, ['upload', 'switch', 'rollback', 'status', 'check', 'probe', 'runtimes'], true)) {
    fwrite(STDERR, $usage);
    exit(2);
}

$file   = is_string($options['config'] ?? null) ? $options['config'] : UploadConfig::defaultFile();
$config = UploadConfig::load($file, $site, is_string($options['ca-file'] ?? null) ? $options['ca-file'] : '');
if (is_string($config)) {
    fwrite(STDERR, $config . "\n");
    exit(1);
}
// The file the run or the settings name, else PHP's own, else one found here, and the run says which.
$caBundle = ReleaseCaBundle::find($config->ca, ReleaseCaBundle::phpSettings(), ReleaseCaBundle::here());
if (is_string($caBundle)) {
    fwrite(STDERR, $caBundle . "\n");
    exit(1);
}
print $caBundle->said . "\n";
$run = new UploadRun($config->withCa($caBundle->path), $repository, $options, time());
if ($run->dryRun()) {
    print "Dry run of {$action} for {$site->title()}. Nothing connects, builds, or changes.\n";
}

exit(match ($action) {
    'upload'   => $run->upload(),
    'switch'   => $run->switch(),
    'rollback' => $run->rollback(),
    'status'   => is_string($run->status()) ? 1 : 0,
    'check'    => $run->check(),
    'probe'    => $run->probe(),
    'runtimes' => $run->runtimes(),
});
