<?php

declare(strict_types=1);

namespace Tests\Integration\Presets;

use PresetSite\Accounts\Limit;
use PresetSite\Api\ListParts;
use PresetSite\Api\PublicApi;
use PresetSite\Community\PublicPresets;
use PresetSite\Database\Database;
use PresetSite\Host\Switches;
use PresetSite\Releases\ShownRelease;
use Site\Http\Response;
use Tests\Support\Presets\MariaDbTestCase;
use Tests\Support\Presets\OtherRequest;

/**
 * Holds what the preset website's API answers Tabularr over MariaDB: what is public and nothing else, the
 * switch, the limits, and a count that names nobody.
 */
final class ApiOverMariaDbTest extends MariaDbTestCase
{
    private const string ONE = 'aaaa0001';

    private const string TWO = 'aaaa0002';

    protected function setUp(): void
    {
        parent::setUp();
        $this->host->open  = true;
        $this->host->agent = 'Tabularr/0.1.0-beta';
        $this->host->from  = '';
        $this->admin->exec("INSERT INTO people VALUES (2002, 'person-2002', '2019-11-12', '2026-11-01', '2026-12-01')");
        $this->publish(self::ONE, 'Filter One', '2002', '2026-11-01 00:00:00');
        $this->publish(self::TWO, 'Filter Two', 'NULL', '2026-11-02 00:00:00');
    }

    /** Takes the gate away, which the next test's setup would not, because it drops tables alone. */
    protected function tearDown(): void
    {
        if (isset($this->admin) && $this->column("SHOW TABLES LIKE 'totals_behind_the_gate'") !== []) {
            $this->admin->exec('DROP VIEW totals');
            $this->admin->exec('DROP FUNCTION totals_gate');
            $this->admin->exec('RENAME TABLE totals_behind_the_gate TO totals');
        }
        parent::tearDown();
    }

    public function testOnePresetIsItsPublicVersion(): void
    {
        $this->version(self::ONE, 2, 'waiting', 'Filter One Waits');
        $data = $this->preset(self::ONE);
        self::assertSame('{"name": "Filter One"}', $data['file']);

        $this->version(self::ONE, 3, 'approved', 'Filter One Again');
        $this->admin->exec("UPDATE presets SET public_number = 3 WHERE id = '" . self::ONE . "'");
        $data = $this->preset(self::ONE);
        self::assertSame('{"name": "Filter One Again"}', $data['file']);
        self::assertSame(['Filter One Again', 3, 'person-2002 on GitHub'], [$data['name'], $data['number'], $data['author']]);
        $this->assertNothingOfAPerson((string) json_encode($data));
    }

    /**
     * Each part of the list counts a version by the length and brackets kept with it, and reads none of the files,
     * because the list holds up to 2,500 presets and every request for a part reads it whole.
     */
    public function testTheListCountsEachVersionByWhatIsKeptWithIt(): void
    {
        $database = new Database($this->host->config());
        $public   = new PublicPresets($database, new ShownRelease($database, $this->host->catalog()));
        // Kept numbers that no file has, which only a list that reads what is kept with a version can give.
        $this->admin->exec("UPDATE versions SET size = 7000, brackets = 12 WHERE preset = '" . self::TWO . "'");
        $this->admin->exec("UPDATE versions SET size = 22, brackets = " . (ListParts::MOST_BRACKETS + 1) . " WHERE preset = '" . self::ONE . "'");

        self::assertSame([['id' => self::TWO, 'number' => 1, 'size' => 7000, 'brackets' => 12], ['id' => self::ONE, 'number' => 1, 'size' => 22, 'brackets' => ListParts::MOST_BRACKETS + 1]], $public->listed(PublicApi::MOST));
        self::assertSame([self::TWO], array_column($this->listed()['presets'], 'id'), 'A preset whose brackets no app could read is left out.');
    }

    /**
     * A version approved by the code that wrote neither number holds a size of 0, so the list reads its length and
     * brackets from its file and texts, as `009-the-lists-counts.sql` counts them, and a part of the list counts it
     * whole rather than as an empty file.
     */
    public function testAVersionThatHoldsNoCountsIsCountedFromItsFile(): void
    {
        $database = new Database($this->host->config());
        $public   = new PublicPresets($database, new ShownRelease($database, $this->host->catalog()));
        $file     = '{"name": "Filter One", "rules": [[{}, {}], [{}]]}';
        $this->admin->exec("UPDATE versions SET json = '" . $file . "', size = 0, brackets = 0 WHERE preset = '" . self::ONE . "'");
        $this->admin->exec("UPDATE versions SET size = 7000, brackets = 12 WHERE preset = '" . self::TWO . "'");
        $texts = $this->column("SELECT CONCAT(json, name, category, description, words, made_with, changes) FROM versions WHERE preset = '" . self::ONE . "'")[0] ?? '';

        self::assertSame([
            ['id' => self::TWO, 'number' => 1, 'size' => 7000, 'brackets' => 12],
            ['id' => self::ONE, 'number' => 1, 'size' => strlen($file), 'brackets' => ListParts::brackets((string) $texts)],
        ], $public->listed(PublicApi::MOST));
        self::assertGreaterThan(5, ListParts::brackets((string) $texts));
    }

    public function testNothingThatIsNotPublicIsAnswered(): void
    {
        foreach ([
            'reports hide it'       => "UPDATE presets SET hidden_at = '2026-11-20' WHERE id = '" . self::ONE . "'",
            'it was removed'        => "UPDATE presets SET public_number = NULL, hidden_at = NULL WHERE id = '" . self::ONE . "'",
            'it is gone'            => "DELETE FROM presets WHERE id = '" . self::ONE . "'",
        ] as $case => $sql) {
            $this->admin->exec($sql);
            self::assertNotContains(self::ONE, array_column($this->listed()['presets'], 'id'), $case);
            self::assertSame(404, $this->get('/api/2/presets/' . self::ONE . '.json')->status, $case);
            self::assertSame(404, $this->saved(self::ONE)->status, $case);
        }
    }

    public function testAClosedSiteAnswersTabularrsOwnAloneToItsOperatorToo(): void
    {
        $this->host->from = 'same-origin';
        $this->host->be('operator-example');
        $this->host->open = false;

        self::assertSame([], $this->listed()['presets']);
        self::assertSame(404, $this->get('/api/2/presets/' . self::ONE . '.json')->status);
        self::assertSame(200, $this->get('/api/2/presets/00000002.json')->status);
        self::assertSame([404, 204], [$this->saved(self::ONE)->status, $this->saved('00000002')->status]);
        self::assertSame(0, $this->saves(self::ONE) + $this->saves('00000002') + $this->downloads(self::ONE), 'A closed site counts a save.');
    }

    public function testASavedPresetIsCountedOnceADayForAnAddressWithNoPersonInIt(): void
    {
        // Looking at it is none, however often.
        $this->get(PublicApi::LIST);
        $this->get('/api/2/presets/' . self::ONE . '.json');
        self::assertSame([0, 0], [$this->saves(self::ONE), $this->downloads(self::ONE)]);

        // A browser that is signed in counts as anyone.
        $this->host->from = 'same-origin';
        $this->host->be('stranger');
        self::assertSame(204, $this->saved(self::ONE)->status);
        self::assertSame(204, $this->saved(self::ONE)->status);
        self::assertSame(1, $this->saves(self::ONE));
        self::assertSame(0, $this->rowsIn('person_downloads'));

        $this->host->be('');
        $this->host->address = '203.0.113.8';
        $this->saved(self::ONE);
        $this->saved('00000002');
        self::assertSame([2, 0], [$this->saves(self::ONE), $this->saves('00000002')]);
        self::assertSame(0, $this->rowsIn('person_downloads'));
        self::assertStringNotContainsString('203.0.113', $this->everything());
        self::assertStringNotContainsString('Tabularr/', $this->everything());

        $this->host->wait(86_400);
        $this->saved(self::ONE);
        self::assertSame([3, 0], [$this->saves(self::ONE), $this->downloads(self::ONE)]);
    }

    public function testAnotherWebsitesPageCountsNothing(): void
    {
        $this->host->post('/api/2/presets/' . self::ONE . '/saved', headers: ['sec-fetch-site' => 'cross-site', 'origin' => 'https://example.com']);

        self::assertSame(0, $this->saves(self::ONE));
    }

    public function testNothingIsCountedWhileTheSiteIsReadOnly(): void
    {
        $this->host->switches = new Switches(readOnly: true);

        self::assertSame(204, $this->saved(self::ONE)->status);
        self::assertSame(0, $this->saves(self::ONE));
    }

    public function testARequestCountsAgainstThePagesOfAMinute(): void
    {
        for ($i = 0; $i < Limit::Page->most(); $i++) {
            self::assertSame(200, $this->get($i % 2 === 0 ? PublicApi::LIST : '/api/2/presets/00000002.json')->status);
        }
        $refused = $this->get(PublicApi::LIST);

        self::assertSame([429, '60'], [$refused->status, $refused->headers['Retry-After'] ?? '']);
        $this->host->wait(60);
        self::assertSame(200, $this->get(PublicApi::LIST)->status);
    }

    public function testADatabaseThatDoesNotAnswerIsSaidSoAndNoListIsHandedOut(): void
    {
        $this->admin->exec('DROP TABLE totals, release_results, drawings');
        $this->admin->exec('SET FOREIGN_KEY_CHECKS = 0');
        $this->admin->exec('DROP TABLE versions');

        foreach ([PublicApi::LIST, '/api/2/presets/' . self::ONE . '.json'] as $path) {
            $response = $this->get($path);
            self::assertSame([503, "{\"version\":2,\"error\":\"unavailable\"}\n"], [$response->status, $response->body], $path);
        }
        self::assertStringContainsString('Online Presets was not answered.', $this->host->log());
        self::assertSame(200, $this->get('/api/2/presets/00000002.json')->status, 'One of Tabularr’s own needs no database.');
    }

    public function testTheListForTheAppHoldsWhatPeopleMadeWithItsFileAndStanding(): void
    {
        $this->admin->exec("UPDATE versions SET changes = 'Finds remuxes too.' WHERE preset = '" . self::ONE . "'");
        $this->admin->exec("INSERT INTO totals (preset, community, downloads, saves, ratings, stars) VALUES ('" . self::ONE . "', '" . self::ONE . "', 12, 7, 4, 18), ('" . self::TWO . "', '" . self::TWO . "', 0, 0, 10, 50)");
        $data = $this->listed();

        self::assertSame([[], []], [$data['parts'], $data['collections']]);
        self::assertSame([self::TWO, self::ONE], array_column($data['presets'], 'id'), 'Tabularr’s own are in the app already.');
        self::assertSame([
            'id' => self::ONE, 'kind' => 'filter', 'name' => 'Filter One', 'category' => 'Video', 'description' => 'It finds.', 'words' => 'hdr, remux',
            'author' => 'person-2002 on GitHub', 'login' => 'person-2002', 'license' => 'CC BY 4.0', 'number' => 1, 'made_with' => 'Tabularr 0.1.0-beta',
            'published' => '2026-11-01', 'updated' => '2026-11-01', 'note' => 'Finds remuxes too.', 'rating' => ['count' => 4, 'order' => 4.8571],
            'saves' => 7, 'downloads' => 12, 'collections' => [], 'file' => '{"name": "Filter One"}',
        ], $data['presets'][1], 'Four ratings show no average, and it stands at the site’s mean.');
        self::assertSame(['count' => 10, 'average' => 5.0, 'order' => 4.9286], $data['presets'][0]['rating']);
        self::assertSame(['', 'a former user'], [$data['presets'][0]['login'], $data['presets'][0]['author']]);

        $this->admin->exec("UPDATE totals SET ratings = 5, stars = 19 WHERE preset = '" . self::ONE . "'");
        self::assertSame(['count' => 5, 'average' => 3.8, 'order' => 4.3333], $this->listed()['presets'][1]['rating'], 'Ten of the site’s mean of 4.6 weigh against its own.');
        $this->assertNothingOfAPerson($this->get(PublicApi::LIST)->body);
        self::assertSame($this->listed()['presets'][1], $this->data('/api/2/presets/' . self::ONE . '.json')['preset']);
    }

    public function testTheListForTheAppIsCutIntoPartsThatBelongTogether(): void
    {
        $big = str_repeat('x', 400_000);
        for ($i = 3; $i <= 12; $i++) {
            $id = sprintf('aaaa%04d', $i);
            $this->publish($id, 'Filter ' . $i, '2002', sprintf('2026-11-%02d 00:00:00', $i));
            $this->admin->exec("UPDATE versions SET json = '{$big}' WHERE preset = '{$id}'");
        }
        $this->admin->exec(self::countingTheApproved());
        $first = $this->listed();
        self::assertCount(1, $first['parts']);
        self::assertMatchesRegularExpression('~^/api/2/index/2\.json\?list=[0-9a-f]{16}$~D', $first['parts'][0]);
        $second = $this->listed($first['parts'][0]);
        self::assertSame(['version', 'presets'], array_keys($this->data($first['parts'][0])));
        $ids = [...array_column($first['presets'], 'id'), ...array_column($second['presets'], 'id')];
        self::assertSame(['aaaa0012', 'aaaa0011', 'aaaa0010', 'aaaa0009', 'aaaa0008', 'aaaa0007', 'aaaa0006', 'aaaa0005', 'aaaa0004', 'aaaa0003', self::TWO, self::ONE], $ids);
        foreach ([$this->get(PublicApi::LIST), $this->get($first['parts'][0])] as $answer) {
            self::assertLessThan(8_388_608, strlen($answer->body));
        }

        // A part of a list that changed since is refused, so that an app asks for the whole list again.
        $this->version('aaaa0003', 2, 'approved', 'Filter Three Again', '2026-11-25 00:00:00');
        $this->admin->exec("UPDATE presets SET public_number = 2 WHERE id = 'aaaa0003'");
        $changed = $this->get($first['parts'][0]);
        self::assertSame([409, "{\"version\":2,\"error\":\"changed\"}\n"], [$changed->status, $changed->body]);
        self::assertSame(409, $this->get('/api/2/index/2.json?list=0123456789abcdef')->status);
        self::assertSame(404, $this->get('/api/2/index/9.json')->status);
    }

    /** A later part of a list that has fewer parts now is refused as changed, so that the app asks again. */
    public function testAPartOfAListThatShrankIsRefusedAsChanged(): void
    {
        $this->bigPresets(3, 12);
        $first = $this->listed();
        self::assertCount(1, $first['parts']);

        $this->admin->exec("UPDATE presets SET public_number = NULL WHERE id IN ('aaaa0003', 'aaaa0004', 'aaaa0005')");
        self::assertSame([], $this->listed()['parts'], 'The list fits one part now.');
        $changed = $this->get($first['parts'][0]);
        self::assertSame([409, "{\"version\":2,\"error\":\"changed\"}
"], [$changed->status, $changed->body]);
    }

    /**
     * A version approved after the first part read the list's presets and before it read their rows is not in that
     * part, which holds the list its mark names, so a later part asked for under that mark is refused as changed and
     * the app reads the list again.
     */
    public function testAVersionApprovedWhileTheFirstPartIsReadIsLeftForTheNextList(): void
    {
        $this->bigPresets(3, 12);
        $this->putAGateBeforeTheTotals();

        $first = $this->readWhileApproving(PublicApi::LIST, 'aaaa0012');

        self::assertSame([1, 'Filter 12'], $this->numberAndName($first, 'aaaa0012'), 'The part holds the version its mark names.');
        self::assertSame(409, $this->get($first['parts'][0])->status);
        $again = $this->listed();
        self::assertSame([2, 'Filter 12 Again'], $this->numberAndName($again, 'aaaa0012'));
        self::assertNotSame($first['parts'], $again['parts'], 'The list has a new mark.');
        self::assertSame(200, $this->get($again['parts'][0])->status);
    }

    /**
     * A version approved after a later part checked its mark and before it read its rows is not in that part, which is
     * the part of the list its mark names, as it was before the approval.
     */
    public function testAVersionApprovedWhileALaterPartIsReadIsLeftForTheNextList(): void
    {
        $this->bigPresets(3, 12);
        $this->putAGateBeforeTheTotals();
        $later  = $this->listed()['parts'][0];
        $before = $this->listed($later);
        $last   = self::text(end($before['presets'])['id'] ?? null);

        $held = $this->readWhileApproving($later, $last);

        self::assertSame($before['presets'], $held['presets'], 'The part is the one its mark names.');
        self::assertSame(409, $this->get($later)->status);
        self::assertSame([2, 'Filter Again'], $this->numberAndName($this->listed(), $last));
    }

    /** A part held up between its reads with nothing approved meanwhile answers as it does at once. */
    public function testAPartHeldUpWithNothingApprovedAnswersAsAlways(): void
    {
        $this->bigPresets(3, 12);
        $this->putAGateBeforeTheTotals();
        $first = $this->listed();
        $later = $this->listed($first['parts'][0]);

        self::assertSame($first, $this->readWhileApproving(PublicApi::LIST, null));
        self::assertSame($later, $this->readWhileApproving($first['parts'][0], null));
    }

    /** A collection approved after the first part was read changes the list, whose presets name it. */
    public function testACollectionApprovedBetweenPartsIsAChange(): void
    {
        $this->bigPresets(3, 12);
        $first = $this->listed();
        $this->collect('c0000001', '2026-11-20 00:00:00', ['aaaa0003', self::ONE]);

        self::assertSame(409, $this->get($first['parts'][0])->status);
    }

    /** The first part names two hundred collections, and a preset names no collection beyond them. */
    public function testAPresetNamesOnlyTheCollectionsTheListNames(): void
    {
        for ($i = 0; $i <= 200; $i++) {
            $this->collect(sprintf('c%07d', $i), sprintf('2026-11-01 00:00:%02d', $i % 60) . '', [self::ONE, self::TWO], $i);
        }
        $data   = $this->listed();
        $listed = [];
        foreach ($data['collections'] as $collection) {
            self::assertIsArray($collection);
            $listed[] = self::text($collection['id'] ?? null);
        }
        $named = [];
        foreach ($data['presets'] as $preset) {
            self::assertIsArray($preset['collections']);
            array_push($named, ...array_map(self::text(...), $preset['collections']));
        }

        self::assertCount(200, $listed);
        self::assertSame([], array_values(array_diff($named, $listed)));
        self::assertCount(400, $named, 'Both presets are in each of the 200.');
    }

    /** A preset is the same entry in the list, alone, and in a collection: each names every collection it is in. */
    public function testAPresetIsTheSameEntryWhereverItIsAnswered(): void
    {
        $this->collect('c0000001', '2026-11-20 00:00:00', [self::ONE, self::TWO]);
        $this->collect('c0000002', '2026-11-21 00:00:00', [self::ONE, '00000001']);
        $listed = array_column($this->listed()['presets'], null, 'id');

        self::assertSame(['c0000002', 'c0000001'], $listed[self::ONE]['collections'], 'In the order of the list’s collections, the newest first.');
        self::assertSame($listed[self::ONE], $this->data('/api/2/presets/' . self::ONE . '.json')['preset']);
        $collection = $this->data('/api/2/collections/c0000001.json');
        self::assertIsArray($collection['presets']);
        self::assertSame([$listed[self::ONE], $listed[self::TWO]], $collection['presets']);
    }

    /** Files and texts full of brackets are cut into parts the app counts no more than 50,000 brackets of. */
    public function testBracketsInFilesAndTextsMakeMoreParts(): void
    {
        $file = '{"name": "' . str_repeat('[', 9_000) . '"}';
        for ($i = 3; $i <= 10; $i++) {
            $id = sprintf('aaaa%04d', $i);
            $this->publish($id, 'Filter ' . $i, '2002', sprintf('2026-11-%02d 00:00:00', $i));
            $this->admin->exec("UPDATE versions SET json = '{$file}', description = '" . str_repeat('{', 300) . "' WHERE preset = '{$id}'");
        }
        $this->admin->exec(self::countingTheApproved());
        $first = $this->listed();
        $ids   = array_column($first['presets'], 'id');
        self::assertNotSame([], $first['parts']);
        foreach ([PublicApi::LIST, ...$first['parts']] as $path) {
            $body = $this->get($path)->body;
            self::assertLessThan(50_000, substr_count($body, '[') + substr_count($body, '{'), $path);
            if ($path !== PublicApi::LIST) {
                $ids = [...$ids, ...array_column($this->listed($path)['presets'], 'id')];
            }
        }
        self::assertCount(10, $ids);
    }

    public function testNothingPeopleMadeIsInTheListForTheAppWhileTheSiteIsClosed(): void
    {
        $this->host->open = false;

        self::assertSame(['version' => 2, 'presets' => [], 'parts' => [], 'collections' => []], $this->data(PublicApi::LIST));
        self::assertSame(404, $this->get('/api/2/presets/' . self::ONE . '.json')->status);
        self::assertSame(200, $this->get('/api/2/presets/00000002.json')->status);
    }

    public function testASaveIsCountedApartFromDownloadsAndTabularrsOwnCountNone(): void
    {
        foreach ([1, 2] as $day) {
            $this->host->wait(86_400);
            self::assertSame(204, $this->saved(self::ONE)->status, 'Day ' . $day);
            self::assertSame(204, $this->saved('00000002')->status, 'Day ' . $day);
        }
        self::assertSame([2, 0], [$this->saves(self::ONE), $this->downloads(self::ONE)]);
        self::assertSame([0, 0], [$this->saves('00000002'), $this->downloads('00000002')]);
        self::assertSame(2, $this->listed()['presets'][1]['saves']);
    }

    /** The API answers its second version alone, so the first version's addresses answer not found and a save sent there counts nothing. */
    public function testTheFirstVersionIsNotFoundAndCountsNoSave(): void
    {
        foreach (['/api/1/index.json', '/api/1/presets/' . self::ONE . '.json', '/api/1/presets/00000002.json'] as $path) {
            $response = $this->get($path);
            self::assertSame([404, "{\"version\":2,\"error\":\"not-found\"}\n"], [$response->status, $response->body], $path);
        }
        foreach ([self::ONE, '00000002'] as $preset) {
            $response = $this->host->post('/api/1/presets/' . $preset . '/saved', headers: ['sec-fetch-site' => '', 'origin' => '']);
            self::assertSame(404, $response->status, $preset);
        }
        self::assertSame([0, 0], [$this->saves(self::ONE), $this->downloads(self::ONE)]);
    }

    private function assertNothingOfAPerson(string $body): void
    {
        self::assertStringNotContainsString('"2002"', $body);
        self::assertStringNotContainsString(':2002', $body);
        self::assertStringNotContainsString('2019-11-12', $body);
    }

    /**
     * @return array<string, mixed>
     */
    private function data(string $path): array
    {
        $response = $this->get($path);
        self::assertSame(200, $response->status, $path);

        /** @var array<string, mixed> */
        return json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * A part of the list for the app.
     *
     * @return array{presets: list<array<string, mixed>>, parts: list<string>, collections: list<mixed>}
     */
    private function listed(string $path = PublicApi::LIST): array
    {
        $data = $this->data($path);

        /** @var array{presets: list<array<string, mixed>>, parts: list<string>, collections: list<mixed>} */
        return $data + ['parts' => [], 'collections' => []];
    }

    /**
     * One preset as `/api/2/presets/<id>.json` answers it.
     *
     * @return array<string, mixed>
     */
    private function preset(string $id): array
    {
        $preset = $this->data('/api/2/presets/' . $id . '.json')['preset'];
        self::assertIsArray($preset);

        /** @var array<string, mixed> $preset */
        return $preset;
    }

    private static function text(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    private function get(string $path): Response
    {
        return $this->host->get($path);
    }

    /** @phpstan-impure */
    private function saved(string $preset): Response
    {
        return $this->host->post('/api/2/presets/' . $preset . '/saved', headers: ['sec-fetch-site' => '', 'origin' => '']);
    }

    private function saves(string $preset): int
    {
        return (int) ($this->column("SELECT saves FROM totals WHERE preset = '{$preset}'")[0] ?? 0);
    }

    private function downloads(string $preset): int
    {
        return (int) ($this->column("SELECT downloads FROM totals WHERE preset = '{$preset}'")[0] ?? 0);
    }

    /** Presets of 400,000 bytes, which take more than one part. */
    private function bigPresets(int $from, int $to): void
    {
        $big = str_repeat('x', 400_000);
        for ($i = $from; $i <= $to; $i++) {
            $id = sprintf('aaaa%04d', $i);
            $this->publish($id, 'Filter ' . $i, '2002', sprintf('2026-11-%02d 00:00:00', $i));
            $this->admin->exec("UPDATE versions SET json = '{$big}' WHERE preset = '{$id}'");
        }
        $this->admin->exec(self::countingTheApproved());
    }

    /**
     * An approved collection of the project. One of Tabularr's own has no `community`.
     *
     * @param list<string> $presets
     */
    private function collect(string $id, string $at, array $presets, int $second = 0): void
    {
        $this->admin->exec("INSERT INTO collections (id, author, name, description, state, made_at, decided_at) VALUES ('{$id}', NULL, 'A collection', 'For a test.', 'approved', '{$at}', DATE_ADD('{$at}', INTERVAL {$second} MINUTE))");
        foreach ($presets as $position => $preset) {
            $community = str_starts_with($preset, '0000000') ? 'NULL' : "'{$preset}'";
            $this->admin->exec("INSERT INTO collection_presets (collection, preset, community, position) VALUES ('{$id}', '{$preset}', {$community}, " . ($position + 1) . ')');
        }
    }

    /**
     * Puts the totals behind a view whose rows wait while the gate is shut, which a part of the list reads after it read
     * the list's presets and their mark. A preset's totals are a row of the view, so that a read of them opens it.
     * Rows that refer to the totals refer to the table behind it, so a change of them never waits at the gate.
     */
    private function putAGateBeforeTheTotals(): void
    {
        $this->admin->exec("INSERT INTO totals (preset, community) VALUES ('" . self::ONE . "', '" . self::ONE . "')");
        $this->admin->exec('DROP FUNCTION IF EXISTS totals_gate');
        $this->admin->exec('RENAME TABLE totals TO totals_behind_the_gate');
        $this->admin->exec("CREATE FUNCTION totals_gate() RETURNS INT NOT DETERMINISTIC NO SQL BEGIN DECLARE taken INT; SET taken = GET_LOCK(CONCAT(DATABASE(), '.totals'), 30); DO RELEASE_LOCK(CONCAT(DATABASE(), '.totals')); RETURN taken; END");
        $this->admin->exec('CREATE VIEW totals AS SELECT * FROM totals_behind_the_gate WHERE totals_gate() = 1');
    }

    /**
     * A part of the list, read while the gate before the totals is shut. A version of a preset is approved while the
     * part waits there, unless none is named.
     *
     * @return array{presets: list<array<string, mixed>>, parts: list<string>, collections: list<mixed>}
     */
    private function readWhileApproving(string $path, ?string $preset): array
    {
        $name    = $preset === 'aaaa0012' ? 'Filter 12 Again' : 'Filter Again';
        $other   = OtherRequest::changingWhileTheGateIsShut('totals', $preset === null ? [] : [
            $this->versionSql($preset, 2, 'approved', $name, '2026-11-26 00:00:00'),
            self::countingTheApproved(),
            "UPDATE presets SET public_number = 2 WHERE id = '{$preset}'",
        ]);
        $started = hrtime(true);
        $part    = $this->listed($path);
        $waited  = (hrtime(true) - $started) / 1e9;
        $other->end();
        self::assertGreaterThan(1.0, $waited, 'The part did not wait at the gate, so nothing came between its reads.');

        return $part;
    }

    /**
     * The version number and the name a part of the list gives a preset.
     *
     * @param array{presets: list<array<string, mixed>>, parts: list<string>, collections: list<mixed>} $part
     * @return array{mixed, mixed}
     */
    private function numberAndName(array $part, string $id): array
    {
        $entry = array_column($part['presets'], null, 'id')[$id] ?? [];

        return [$entry['number'] ?? null, $entry['name'] ?? null];
    }

    private function publish(string $id, string $name, string $author, string $since): void
    {
        $this->admin->exec("INSERT INTO presets (id, kind, author, made_at, public_number, public_since) VALUES ('{$id}', 'filter', {$author}, '2026-10-30', 1, '{$since}')");
        $this->version($id, 1, 'approved', $name, $since);
    }

    private function version(string $id, int $number, string $state, string $name, string $at = '2026-11-03 00:00:00'): void
    {
        $this->admin->exec($this->versionSql($id, $number, $state, $name, $at));
    }

    private function versionSql(string $id, int $number, string $state, string $name, string $at): string
    {
        return "INSERT INTO versions (preset, number, state, name, category, description, words, license, made_with, json, json_hash, facts, sent_at, search, drawn_with, decided_at) VALUES ('{$id}', {$number}, '{$state}', '{$name}', 'Video', 'It finds.', 'hdr, remux', 'CC-BY-4.0', 'Tabularr 0.1.0-beta', '{\"name\": \"{$name}\"}', '', '{}', '2026-10-30', '', '" . $this->host->version . "', '{$at}')";
    }
}
