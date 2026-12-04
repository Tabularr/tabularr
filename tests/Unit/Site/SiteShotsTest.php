<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;
use Site\Content\ShotChecker;
use Tests\Support\Site\WritesSiteContent;

/**
 * Holds the screenshots, the pages that show them and the scenarios that take them to each other.
 */
final class SiteShotsTest extends TestCase
{
    use WritesSiteContent;

    private const string SITE = __DIR__ . '/../../../site';

    public function testTheSiteShotsHaveNoProblem(): void
    {
        $checker = new ShotChecker(self::SITE);
        self::assertArrayHasKey(
            'add-path',
            $checker->pageShots(),
            'The check found no page showing add-path, so it is reading the wrong folder.',
        );
        self::assertArrayHasKey('hero', $checker->scenarioShots(), 'The check found no scenario taking hero.');

        self::assertSame([], $checker->check());
    }

    public function testATemplateNamesItsShotsThroughTheShotsHelper(): void
    {
        $pages = (new ShotChecker(self::SITE))->pageShots();

        self::assertSame(['templates/desktop.php', 'templates/home.php'], $pages['hero'] ?? null);
        self::assertSame(['templates/home.php'], $pages['library-access'] ?? null);
        self::assertSame(['templates/home.php'], $pages['style-builder'] ?? null);
    }

    public function testEveryServiceShotHasItsFileInBothThemes(): void
    {
        $checker = new ShotChecker(self::SITE);
        self::assertNotSame([], $checker->serviceShots(), 'The check found no service shot, so it is reading the wrong list.');

        self::assertSame([], $checker->missing(array_keys($checker->serviceShots())));
    }

    public function testEveryShotAPageShowsHasItsFileInBothThemes(): void
    {
        $checker = new ShotChecker(self::SITE);
        $taken = array_filter(
            array_keys($checker->scenarioShots()),
            static fn(string $name): bool => is_file(self::SITE . '/public/shots/dark/' . $name . '.jpg'),
        );
        if ($taken === []) {
            self::markTestSkipped('No scenario shot is committed yet. The scenarios wait for the showcase library.');
        }

        self::assertSame([], $checker->missing());
    }

    public function testEachFaultIsFound(): void
    {
        $root = $this->writeSite([
            'guides/g/_group.md' => self::group('G', 1),
            'guides/g/a.md'      => self::page('A', 1, "![One](shot:shown \"Caption\")\n\n![Two](shot:untaken)\n"),
        ], ['shown', 'unused', 'dark-only']);
        $this->write($root, 'public/shots/light/shown.jpg', 'jpeg');
        $this->write($root, 'public/shots/light/unused.jpg', 'jpeg');
        $this->write($root, 'public/shots/notes.txt', 'stray');
        $this->write($root, 'templates/home.php', '<img data-shot src="/shots/dark/hero.jpg" alt="">');
        $this->write($root, 'shots/home.spec.mjs', "shot(\"hero\", {}, async () => null);\nshot('shown', {}, async () => null);\n");
        $this->write($root, 'shots/other.spec.mjs', "shot(\"hero\", {}, async () => null);\n");
        $this->write($root, 'shots/shot.mjs', 'export function shot(name, options, arrange) {}');

        $checker = new ShotChecker($root);

        self::assertSame([
            'public/shots/notes.txt is not a shot, which is dark/ or light/ and name.jpg',
            'public/shots/dark/dark-only.jpg is a shot no page shows',
            'public/shots/dark/dark-only.jpg has no twin in public/shots/light/',
            'public/shots/dark/unused.jpg is a shot no page shows',
            'public/shots/light/unused.jpg is a shot no page shows',
            'content/guides/g/a.md shows the shot untaken, and no scenario in shots/ takes it nor shots/service-shots.json lists it',
            'the shot hero is taken by more than one scenario: shots/home.spec.mjs, shots/other.spec.mjs',
        ], $checker->check());
        self::assertSame([
            'templates/home.php shows the shot hero, which has no file in public/shots/dark/',
            'templates/home.php shows the shot hero, which has no file in public/shots/light/',
            'content/guides/g/a.md shows the shot untaken, which has no file in public/shots/dark/',
            'content/guides/g/a.md shows the shot untaken, which has no file in public/shots/light/',
        ], $checker->missing());
    }

    /** A listed shot needs no scenario, and each fault of the list is found. */
    public function testEachFaultOfTheServiceShotListIsFound(): void
    {
        $root = $this->writeSite([
            'guides/g/_group.md' => self::group('G', 1),
            'guides/g/a.md'      => self::page('A', 1, "![One](shot:chat-card \"Caption\")\n\n![Two](shot:both)\n"),
        ], ['chat-card']);
        $this->write($root, 'public/shots/light/chat-card.jpg', 'jpeg');
        $this->write($root, 'shots/home.spec.mjs', "shot(\"both\", {}, async () => null);\n");
        $entry = static fn(string $name): array => ['name' => $name, 'service' => 'ntfy', 'shows' => 'A card', 'taken' => '2026-11-04', 'text' => 'Title'];
        $this->write($root, 'shots/service-shots.json', (string) json_encode([
            $entry('chat-card'),
            $entry('both'),
            $entry('unshown'),
            $entry('chat-card'),
            ['name' => 'no-text'] + array_diff_key($entry('x'), ['text' => true, 'name' => true]),
            $entry('Bad Name'),
        ]));

        $checker = new ShotChecker($root);

        self::assertSame(['both', 'chat-card', 'unshown'], array_keys($checker->serviceShots()));
        self::assertSame([
            'shots/service-shots.json lists the shot chat-card more than once',
            'entry 5 of shots/service-shots.json has no text',
            'entry 6 of shots/service-shots.json names "Bad Name", which is not a shot name',
            'the shot both is taken by shots/home.spec.mjs and listed in shots/service-shots.json',
            'shots/service-shots.json lists the shot unshown, which no page shows',
        ], $checker->check());
        self::assertSame([], $checker->missing(['chat-card']));

        $this->write($root, 'shots/service-shots.json', '{"name": "chat-card"}');
        self::assertContains('shots/service-shots.json is not a JSON list', (new ShotChecker($root))->check());
    }

    private function write(string $root, string $path, string $contents): void
    {
        $file = $root . '/' . $path;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0o777, true);
        }
        file_put_contents($file, $contents);
    }
}
