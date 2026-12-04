<?php

declare(strict_types=1);

namespace PresetSite\Host;

use PresetSite\AccountPages;
use PresetSite\Accounts\AccountExport;
use PresetSite\Accounts\Limits;
use PresetSite\Accounts\People;
use PresetSite\Accounts\Sessions;
use PresetSite\Accounts\SignIn;
use PresetSite\Accounts\SignInAttempts;
use PresetSite\Accounts\Visitors;
use PresetSite\Api\PublicApi;
use PresetSite\CollectionPages;
use PresetSite\Collections\Collections;
use PresetSite\Community\PublicPresets;
use PresetSite\Community\Standings;
use PresetSite\CommunityPages;
use PresetSite\Database\Database;
use PresetSite\Drawings\DrawClient;
use PresetSite\GitHub\CurlTransport;
use PresetSite\GitHub\GitHub;
use PresetSite\GitHub\HttpTransport;
use PresetSite\GitHub\Webhook;
use PresetSite\PresetApp;
use PresetSite\Ratings\Bursts;
use PresetSite\Ratings\Downloads;
use PresetSite\Ratings\Ratings;
use PresetSite\Ratings\Scores;
use PresetSite\Ratings\Voids;
use PresetSite\Releases\Redrawing;
use PresetSite\Releases\ReleaseNotes;
use PresetSite\Releases\ShownRelease;
use PresetSite\Reports\Reports;
use PresetSite\ReviewPages;
use PresetSite\Reviews\Blocks;
use PresetSite\Reviews\Decisions;
use PresetSite\Reviews\ReviewQueue;
use PresetSite\Reviews\Reviews;
use PresetSite\Submissions\BannedWords;
use PresetSite\Submissions\Drafts;
use PresetSite\Submissions\Submissions;
use PresetSite\SubmitPages;
use PresetSite\View\Pages;

/**
 * Wires the site by hand, with the pages that need the operator's config when there is one.
 */
final readonly class AccountSite
{
    /**
     * The site of a tree. Without a config, or with one the site cannot use, it shows the app's own
     * templates, and the log says what is wrong.
     */
    public static function load(string $root, Pages $pages, int $now): PresetApp
    {
        $log    = new SiteLog($root, $now);
        $config = HostConfig::load($root);
        if (is_string($config)) {
            $log->write($config);
        }

        return $config instanceof HostConfig
            ? self::of($root, $config, Switches::load($root), new CurlTransport(), new CurlTransport(DrawClient::SECONDS, DrawClient::MAX_BYTES), $log, $pages, $now)
            : new PresetApp($pages, handlers: [new PublicApi($pages->catalog)]);
    }

    /**
     * @param HttpTransport $http  What asks GitHub.
     * @param HttpTransport $draws What asks the site's own drawing process.
     */
    public static function of(string $root, HostConfig $config, Switches $switches, HttpTransport $http, HttpTransport $draws, SiteLog $log, Pages $pages, int $now): PresetApp
    {
        $database    = new Database($config, $switches->readOnly);
        $scores      = new Scores($database);
        $people      = new People($database, $scores, $now);
        $sessions    = new Sessions($database, $config, $now);
        $limits      = new Limits($database, $now);
        $signIn      = new SignIn($config, $switches, $database, new GitHub($config, $http, $log), new SignInAttempts($database, $now), $people, $sessions, $limits);
        $release     = new ShownRelease($database, $pages->catalog);
        $reports     = new Reports($database, $pages->catalog, $now);
        $queue       = new ReviewQueue($database, $release, $reports);
        $visitors    = new Visitors($pages, $config, $switches, $signIn, $sessions, $queue, $limits, $log);
        $drafts      = new Drafts($database, $now);
        $blocks      = new Blocks($database, $now);
        $decisions   = new Decisions($database, $now);
        $submissions = new Submissions($database, $pages->catalog, $drafts, $limits, $blocks, $now);
        $redrawing   = new Redrawing($database, $release, $now);
        $notes       = new ReleaseNotes($database, $release);
        $voids       = new Voids($database, $scores, $now);
        $collections = new Collections($database, $pages->catalog, $limits, $blocks, $decisions, $now);
        $reviews     = new Reviews($database, $config, $blocks, $decisions, $release, $redrawing, $reports, $voids, $now, $collections);
        $ratings     = new Ratings($database, $pages->catalog, $scores, $voids, $blocks, $limits, $now);
        $downloads   = new Downloads($database, $pages->catalog, $limits, $scores, $switches, $log);
        $bursts      = new Bursts($database, $pages->catalog, $now);
        $community   = new PublicPresets($database, $release);
        $banned      = BannedWords::load($root);

        return new PresetApp($pages, $visitors, [
            $config->open ? new PublicApi($pages->catalog, $community, $downloads, $log, $scores, $collections, $database) : new PublicApi($pages->catalog),
            new AccountPages($pages, $config, $switches, $visitors, $signIn, $sessions, $people, new AccountExport($sessions, $drafts, $submissions, $decisions, $blocks, $ratings, $downloads, $voids, $bursts, $now, $collections), $submissions, $blocks, $ratings, $voids, new Webhook($config->webhookSecret)),
            new SubmitPages($pages, $switches, $visitors, $limits, new DrawClient($config, $root, $database, $draws, $log, $now), $drafts, $submissions, $blocks, $notes, $banned),
            new ReviewPages($pages, $switches, $visitors, $reviews, $queue, $decisions, $blocks, $submissions, $release, $redrawing, $notes, $reports, $ratings, $bursts, $banned, $now, $collections),
            new CommunityPages($pages, $switches, $visitors, $community, $ratings, $downloads, $reports, $blocks, $limits),
            new CollectionPages($pages, $switches, $visitors, $collections, $community, $scores, $config->url, $banned, $now),
        ], $community, new Standings($pages->catalog, $community, $scores, $ratings, $downloads, $signIn, $switches, $log, $collections), $now);
    }
}
