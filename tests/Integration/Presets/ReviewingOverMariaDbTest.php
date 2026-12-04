<?php

declare(strict_types=1);

namespace Tests\Integration\Presets;

use PHPUnit\Framework\Attributes\DataProvider;
use PresetSite\Accounts\Limits;
use PresetSite\Api\ListParts;
use PresetSite\Catalog\Drawing;
use PresetSite\Catalog\Query;
use PresetSite\Community\PublicPresets;
use PresetSite\Database\Database;
use PresetSite\Drawings\DrawClient;
use PresetSite\Host\Hourly;
use PresetSite\Host\Nightly;
use PresetSite\Host\SiteLog;
use PresetSite\Host\Switches;
use PresetSite\Releases\ShownRelease;
use PresetSite\Reviews\Blocks;
use PresetSite\Submissions\Drafts;
use PresetSite\Submissions\Submissions;
use Site\Http\Request;
use Site\Http\Response;
use Tests\Support\Presets\CollectingMailSender;
use Tests\Support\Presets\DrawingTree;
use Tests\Support\Presets\MariaDbTestCase;
use Tests\Support\Presets\SamplePresets;

/**
 * Holds the review of the preset website over MariaDB: who reviews, each decision and what its author and
 * a visitor then see, versions, the mail, and the job of a new release.
 */
final class ReviewingOverMariaDbTest extends MariaDbTestCase
{
    private CollectingMailSender $mails;

    protected function setUp(): void
    {
        parent::setUp();
        DrawingTree::write($this->tree);
        $this->mails      = new CollectingMailSender();
        $this->host->open = true;
        $this->host->be('stranger');
    }

    protected function tearDown(): void
    {
        // Windows deletes no file that is open, and the library is open until its last holder is gone.
        gc_collect_cycles();
    }

    public function testTheOperatorAloneReviews(): void
    {
        $id    = $this->submit('Filter 1');
        $paths = ['/review', '/review/public', '/review/refused', '/review/removed', '/review/people', '/review/people/2002', '/review/people/2002/block', '/review/log', '/review/release', "/review/{$id}/1", "/review/{$id}/1/table", "/review/{$id}/remove", '/review/other', '/review/ffffffff/1'];
        foreach ($paths as $path) {
            self::assertSame(404, $this->host->get($path)->status, "{$path} answers a person who does not review.");
        }
        foreach (["/review/{$id}/1/approve", "/review/{$id}/1/refuse", "/review/{$id}/remove", '/review/people/2002/block', '/review/people/2002/unblock', '/review/release'] as $path) {
            self::assertSame(404, $this->host->post($path, ['form' => $this->host->formToken()])->status, $path);
        }
        self::assertStringNotContainsString('href="/review"', $this->host->get('/yours')->body);
        $this->host->be('');
        self::assertSame('/sign-in?to=%2Freview%2Flog', $this->host->get('/review/log')->headers['Location'] ?? '');

        $this->host->be('operator-example');
        foreach ($paths as $path) {
            self::assertSame(in_array($path, ['/review/other', '/review/ffffffff/1', "/review/{$id}/remove"], true) ? 404 : 200, $this->host->get($path)->status, $path);
        }
        self::assertStringContainsString('>Review <span class="ps-count">1</span></a>', $this->host->get('/')->body);

        // Nothing the database holds makes a reviewer.
        $this->admin->exec('UPDATE sessions SET person = 2002');
        self::assertSame(404, $this->host->get('/review')->status);
    }

    public function testAnApprovedPresetIsPublic(): void
    {
        $this->host->check(SamplePresets::style());
        $id = $this->idOf($this->host->sendDraft(['description' => 'Outlines <each> source.', 'words' => 'calm', 'license' => 'CC-BY-4.0']));
        $this->host->be('operator-example');
        $page = $this->host->get("/review/{$id}/1")->body;
        foreach (['Outlines &lt;each&gt; source.', "data-src=\"/review/{$id}/1/table\"", "data-src=\"/review/{$id}/1/marks\"", 'Tabularr 0.1.0-beta took every part of it', 'GitHub account from 2019-11-12', '<code>remux</code>', '<code>fa-gem</code>', 'CC BY 4.0'] as $text) {
            self::assertStringContainsString($text, $page);
        }
        self::assertStringContainsString('data-theme="light"', $this->host->get("/review/{$id}/1/marks?theme=light")->body);
        self::assertSame(404, $this->page($id)->status, 'A preset is public before it is approved.');

        self::assertSame('/review', $this->approve($id)->headers['Location'] ?? '');
        self::assertStringContainsString('Nothing waits.', $this->host->get('/review')->body);
        self::assertSame(["approve 2002 {$id} 1 Quiet Quality"], $this->column("SELECT CONCAT_WS(' ', what, person, preset, number, name) FROM decisions"));

        $this->host->be('');
        $list = $this->host->get('/?q=calm')->body;
        foreach (['1 preset<', 'and 1 that people made', "href=\"/p/{$id}/quiet-quality\"", '>stranger</a>', 'Outlines &lt;each&gt; source.', "data-src=\"/preview/{$id}/card\""] as $text) {
            self::assertStringContainsString($text, $list);
        }
        self::assertStringContainsString('>From people <span>1</span>', $this->host->get('/')->body);
        self::assertStringContainsString('1 preset<', $this->host->get('/?from=people')->body);
        self::assertStringContainsString('3 presets that come with Tabularr', $this->host->get('/?from=tabularr')->body);
        self::assertStringContainsString('1 preset<', $this->host->get('/?q=quality+name')->body, 'No column’s name finds it.');

        $page = $this->page($id);
        self::assertSame([200, 'no-cache'], [$page->status, $page->headers['Cache-Control'] ?? '']);
        foreach (['by <b><a class="ps-author" href="/by/stranger">stranger</a></b> on GitHub', 'CC BY 4.0', 'if they name its author', 'It was looked at by hand before it was published.', 'Outlines &lt;each&gt; source.', 'Tabularr 0.1.0-beta and later', "data-src=\"/preview/{$id}/marks\""] as $text) {
            self::assertStringContainsString($text, $page->body);
        }
        self::assertStringNotContainsString('It is already in Tabularr', $page->body);
        // Tabularr's own license, which only its own presets carry. The site's footer names the GNU AGPL on every page.
        self::assertStringNotContainsString('AGPL-3.0-or-later', $page->body);

        $drawing = $this->host->get("/preview/{$id}/table?theme=light");
        self::assertSame([200, 'no-cache'], [$drawing->status, $drawing->headers['Cache-Control'] ?? '']);
        self::assertStringContainsString('data-theme="light"', $drawing->body);
        self::assertStringEndsWith('; sandbox', $drawing->headers['Content-Security-Policy']);
        $file = $this->host->get("/p/{$id}/style-preset-quiet-quality.json");
        self::assertSame('attachment; filename="style-preset-quiet-quality.json"', $file->headers['Content-Disposition']);
        self::assertStringContainsString('"preset_type": "style"', $file->body);
        self::assertSame(302, $this->host->get("/p/{$id}/older-name")->status);

        $this->host->be('stranger');
        self::assertStringContainsString('>Public</span>', $this->host->get('/yours')->body);
    }

    public function testAReviewersEditsAreWhatVisitorsReadAndItsAuthorIsTold(): void
    {
        $id = $this->submit('Filter 1');
        $this->host->be('operator-example');
        $bad = $this->approve($id, ['name' => 'Official Filter', 'description' => 'See https://here.org', 'category' => 'Other']);
        self::assertSame(422, $bad->status);
        foreach (['The name cannot say', 'has an address in it', 'Choose a category.', 'value="Official Filter"'] as $text) {
            self::assertStringContainsString($text, $bad->body);
        }
        self::assertSame(404, $this->page($id)->status);

        self::assertSame(303, $this->approve($id, ['name' => 'A Better Name', 'license' => 'CC-BY-4.0'])->status);
        self::assertStringContainsString('<h1>A Better Name</h1>', $this->host->get("/p/{$id}/a-better-name")->body);
        self::assertStringContainsString('"name": "A Better Name"', $this->host->get("/p/{$id}/filter-preset-a-better-name.json")->body);
        self::assertSame(['edit'], $this->column('SELECT what FROM decisions'));
        self::assertSame(['CC0-1.0'], $this->column('SELECT license FROM versions'), 'A reviewer changed the license.');
        $this->host->be('stranger');
        self::assertStringContainsString('It was approved with edits: name.', $this->host->get("/yours/{$id}")->body);
    }

    /**
     * The list for the app counts each version by the length of its file and the brackets of its file and texts,
     * which the approval keeps with the version, after it gave the file its new name and the texts their edits.
     */
    public function testTheApprovalKeepsWhatTheListCountsOfTheVersionAsItIsApproved(): void
    {
        $id = $this->submit('Filter [1]');
        $this->host->be('operator-example');
        self::assertSame(303, $this->approve($id, ['name' => 'A {Better} Name', 'description' => 'Finds [the] {files}.'])->status);

        self::assertStringContainsString('A {Better} Name', $this->column("SELECT json FROM versions WHERE preset = '{$id}'")[0] ?? '', 'The approval gave the file its new name, so the counts below follow an edit.');
        $this->assertCountsFollowTheVersion($id, 'A version that was approved with edits');
    }

    public function testOnlyWhatWasSeenIsDecided(): void
    {
        $this->publish('Filter 1', 'one');
        $id = $this->newVersion($this->onlyId(), 'Filter 1', 'two');
        $this->host->be('operator-example');
        $mark = $this->mark($id, 2);
        $this->host->be('stranger');
        $this->host->post("/yours/{$id}/withdraw", ['form' => $this->host->formToken(), 'number' => '2']);
        $this->newVersion($id, 'Filter 1', 'three');
        self::assertSame(['1', '2'], $this->column('SELECT number FROM versions ORDER BY number'), 'The number was not used again, so this test shows nothing.');

        $this->host->be('operator-example');
        foreach (['approve', 'refuse'] as $what) {
            $answer = $this->host->post("/review/{$id}/2/{$what}", ['form' => $this->host->formToken(), 'mark' => $mark, 'name' => 'Filter 1', 'category' => 'Video', 'description' => 'Outlines each source.', 'words' => '', 'reason' => 'spam']);
            self::assertSame(422, $answer->status);
            self::assertStringContainsString('It is not what that page showed any more.', $answer->body);
        }
        self::assertSame(['waiting'], $this->column('SELECT state FROM versions WHERE number = 2'));
        self::assertSame(303, $this->approve($id, number: 2)->status);
        self::assertSame(422, $this->approve($id, number: 2, mark: $mark)->status, 'A decision was taken twice.');
        self::assertSame(422, $this->refuse($id, number: 1)->status, 'A public version was refused.');
        self::assertSame(404, $this->approve($id, number: 9, mark: $mark)->status);
    }

    public function testARefusedPresetSaysWhyAndCanBeSentAgain(): void
    {
        $id = $this->submit('Filter 1', 'one');
        $this->host->be('operator-example');
        foreach ([['reason' => ''], ['reason' => 'nothing'], ['reason' => 'blocked'], ['reason' => 'other', 'note' => ' '], ['reason' => 'spam', 'note' => str_repeat('ä', 501)]] as $fields) {
            self::assertSame(422, $this->refuse($id, $fields)->status, json_encode($fields, JSON_THROW_ON_ERROR));
        }
        self::assertSame(['waiting'], $this->column('SELECT state FROM versions'));
        self::assertSame('/review', $this->refuse($id, ['reason' => 'logo', 'note' => 'Name <what> it does.'])->headers['Location'] ?? '');
        self::assertStringContainsString('Name &lt;what&gt; it does.', $this->host->get('/review/refused')->body);
        self::assertSame(0, $this->rowsIn('drawings'));
        self::assertSame(404, $this->page($id)->status);

        $this->host->be('stranger');
        $page = $this->host->get("/yours/{$id}");
        foreach (['It was refused. It uses a company’s name or logo.', 'Name &lt;what&gt; it does.', 'Delete it'] as $text) {
            self::assertStringContainsString($text, $page->body);
        }
        self::assertStringNotContainsString('<iframe', $page->body);
        self::assertStringContainsString('>Refused</span>', $this->host->get('/yours')->body);
        self::assertSame(303, $this->submitAnswer('Another name', 'one')->status, 'A refused preset cannot be sent again under another name.');
        $this->host->post("/yours/{$id}/withdraw", ['form' => $this->host->formToken(), 'number' => '1']);
        self::assertSame(404, $this->host->get("/yours/{$id}")->status);
        self::assertSame(1, $this->rowsIn('presets'));
        self::assertStringContainsString('Name <what> it does.', $this->host->get('/account/export.json')->body, 'The copy misses a decision.');
    }

    public function testRemovingTakesEveryVersionDownAndNeedsANewSignIn(): void
    {
        $id = $this->publish('Filter 1', 'one');
        $this->newVersion($id, 'Filter 1', 'two');
        $this->host->be('operator-example');
        $this->approve($id, number: 2);
        $this->host->be('stranger');
        $this->newVersion($id, 'Filter 1', 'three');
        $this->host->be('');
        self::assertSame(200, $this->host->get("/p/{$id}/1.json")->status);

        $this->host->be('operator-example');
        $token = $this->host->formToken();
        $this->host->wait(901);
        $ask = $this->host->get("/review/{$id}/remove");
        self::assertStringContainsString('at most 15 minutes old', $ask->body);
        self::assertStringContainsString("name=\"to\" value=\"/review/{$id}/remove\"", $ask->body);
        self::assertStringContainsString('form-action \'self\' https://github.com', $ask->headers['Content-Security-Policy']);
        self::assertSame(422, $this->host->post("/review/{$id}/remove", ['form' => $token, 'reason' => 'copy'])->status, 'An old sign-in removed a preset.');
        self::assertSame(200, $this->page($id)->status);

        $back = $this->host->get($this->host->allow($this->host->startSignIn("/review/{$id}/remove"), 'operator-example'));
        self::assertSame("/review/{$id}/remove", $back->headers['Location'] ?? '');
        self::assertSame(422, $this->host->post("/review/{$id}/remove", ['form' => $this->host->formToken()])->status, 'A preset was removed without a reason.');
        self::assertSame('/review/removed', $this->host->post("/review/{$id}/remove", ['form' => $this->host->formToken(), 'reason' => 'copy', 'note' => 'Of mine.'])->headers['Location'] ?? '');
        self::assertSame(['removed', 'removed', 'removed'], $this->column('SELECT state FROM versions'));
        self::assertSame(0, $this->rowsIn('drawings'));
        self::assertSame(404, $this->host->get("/review/{$id}/remove")->status);

        $this->host->be('');
        foreach (["/p/{$id}/filter-1", "/p/{$id}", "/p/{$id}/1.json", "/p/{$id}/2.json", "/p/{$id}/filter-preset-filter-1.json", "/preview/{$id}/table"] as $path) {
            self::assertSame(404, $this->host->get($path)->status, $path);
        }
        self::assertStringNotContainsString('Filter 1', $this->host->get('/')->body);
        $this->host->be('stranger');
        self::assertStringContainsString('It was removed. It copies another preset.', $this->host->get("/yours/{$id}")->body);
        self::assertStringContainsString('is not public any more', $this->newVersionAnswer($id, 'Filter 1', 'four')->body);
    }

    public function testABlockedAccountSendsNothingMore(): void
    {
        $public  = $this->publish('Filter 1', 'one');
        $waiting = $this->submit('Filter 2', 'two');
        $this->host->check(SamplePresets::filter('Filter 3'));
        $this->host->be('operator-example');
        self::assertStringContainsString('1 public, 1 waiting, 0 refused, and 0 removed', $this->host->get('/review/people')->body);
        self::assertSame(422, $this->host->post('/review/people/2002/block', ['form' => $this->host->formToken()])->status);
        self::assertSame('/review/people/2002', $this->host->post('/review/people/2002/block', ['form' => $this->host->formToken(), 'reason' => 'spam', 'note' => 'Again.'])->headers['Location'] ?? '');
        self::assertSame(['refused blocked'], $this->column("SELECT CONCAT_WS(' ', state, reason) FROM versions WHERE preset = '{$waiting}'"));
        self::assertSame(200, $this->page($public)->status, 'A public preset was removed, although nobody asked.');
        self::assertStringContainsString('Unblock this account', $this->host->get('/review/people/2002')->body);

        $this->host->be('stranger');
        $asked = $this->host->draws->asked;
        self::assertSame(403, $this->host->check(SamplePresets::filter())->status);
        self::assertSame($asked, $this->host->draws->asked, 'A blocked account had something drawn.');
        self::assertStringContainsString('This account cannot send presets.', $this->host->sendDraft(['name' => 'Filter 3'])->body);
        self::assertStringContainsString('It is spam. Again.', $this->host->get('/account')->body);
        $copy = json_decode($this->host->get('/account/export.json')->body, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($copy);
        self::assertSame(['made_at' => '2026-12-01 19:00:00', 'reason' => 'It is spam.', 'note' => 'Again.'], $copy['block']);

        // The block outlives the account.
        self::assertStringContainsString('This account is blocked.', $this->host->get('/account/delete')->body);
        $decisions = $this->rowsIn('decisions');
        $this->host->post('/account/delete', ['form' => $this->host->formToken('/account/delete'), 'sure' => '1']);
        self::assertSame(0, (int) ($this->column('SELECT COUNT(*) FROM people WHERE github_id = 2002')[0] ?? 1));
        self::assertSame(0, (int) ($this->column('SELECT COUNT(*) FROM decisions WHERE person IS NOT NULL')[0] ?? 1), 'A decision still names the account.');
        self::assertSame($decisions, $this->rowsIn('decisions'), 'The log lost a decision with the account.');
        $this->host->signIn('stranger');
        self::assertSame(403, $this->host->check(SamplePresets::filter())->status);

        $this->host->be('operator-example');
        $this->host->post('/review/people/2002/unblock', ['form' => $this->host->formToken()]);
        self::assertSame(0, $this->rowsIn('blocks'));
        $this->host->be('stranger');
        self::assertSame(303, $this->host->check(SamplePresets::filter())->status);
    }

    public function testBlockingCanRemoveWhatIsPublicAndNobodyBlocksThemselves(): void
    {
        $id = $this->publish('Filter 1', 'one');
        $this->host->be('operator-example');
        $this->host->post('/review/people/2002/block', ['form' => $this->host->formToken(), 'reason' => 'spam', 'removes' => '1']);
        self::assertSame(404, $this->page($id)->status);
        self::assertSame(['approve', 'block', 'remove'], $this->column('SELECT what FROM decisions ORDER BY id'));
        self::assertStringContainsString('This is your own account.', $this->host->post('/review/people/1001/block', ['form' => $this->host->formToken(), 'reason' => 'spam'])->body);
        self::assertStringNotContainsString('people/1001/block', $this->host->get('/review/people/1001')->body);
        self::assertSame(404, $this->host->get('/review/people/99')->status);
        self::assertSame(1, $this->rowsIn('blocks'));
    }

    public function testANewVersionReplacesThePublicOneOnceApproved(): void
    {
        $id = $this->publish('Filter 1', 'one');
        self::assertStringContainsString("href=\"/submit?replaces={$id}\"", $this->host->get("/yours/{$id}")->body);
        self::assertSame("/submit?replaces={$id}", $this->host->post('/submit', ['form' => $this->host->formToken(), 'preset' => SamplePresets::filter('Filter 1', ['two']), 'replaces' => $id])->headers['Location'] ?? '');
        $form = $this->host->get("/submit?replaces={$id}")->body;
        self::assertStringContainsString("<option value=\"{$id}\" selected>Filter 1, version 1</option>", $form);
        self::assertStringContainsString('>Outlines each source.</textarea>', $form, 'The form does not hold what the public version says.');
        self::assertStringContainsString('What changed takes at most 300 characters.', $this->host->sendDraft(['name' => 'Filter One', 'replaces' => $id, 'changes' => str_repeat('a', 301)])->body);
        self::assertSame("/yours/{$id}", $this->host->sendDraft(['name' => 'Filter One', 'replaces' => $id, 'changes' => "Finds
two."])->headers['Location'] ?? '');
        self::assertSame(['', 'Finds two.'], $this->column('SELECT changes FROM versions ORDER BY number'), 'The first version changed nothing, and a line break is a space.');
        self::assertSame(1, $this->rowsIn('presets'));
        self::assertStringContainsString('Version 1 is public, version 2: waiting for approval', $this->host->get('/yours')->body);
        self::assertStringContainsString('<h1>Filter 1</h1>', $this->page($id)->body);
        self::assertStringContainsString('A new version of that preset waits already.', $this->newVersionAnswer($id, 'Filter 1', 'three')->body);
        $this->admin->exec("UPDATE drawings SET html = 'it waits' WHERE number = 2");
        $this->admin->exec("UPDATE drawings SET drawn_with = 'zz' WHERE number = 1");
        foreach (['table', 'card'] as $drawing) {
            self::assertStringNotContainsString('it waits', $this->host->get("/preview/{$id}/{$drawing}")->body, 'A version that waits is drawn for everyone.');
        }

        $this->host->be('operator-example');
        $page = $this->host->get("/review/{$id}/2")->body;
        foreach (['replaces version 1', 'Public, version 1', 'Waiting, version 2', '<dt>What changed</dt><dd>Finds two.</dd>', '<del>Filter 1</del> <ins>Filter One</ins>', '<span class="ps-gone">-', '<span class="ps-new">+', "/review/{$id}/1/table"] as $text) {
            self::assertStringContainsString($text, $page);
        }
        self::assertStringContainsString('Version 2 of a public preset', $this->host->get('/review')->body);
        self::assertSame(303, $this->approve($id, number: 2)->status);

        $this->host->be('');
        $page = $this->page($id)->body;
        self::assertStringContainsString('<h1>Filter One</h1>', $this->host->get("/p/{$id}/filter-one")->body);
        self::assertStringContainsString("href=\"/p/{$id}/1.json\"", $this->host->get("/p/{$id}/filter-one")->body);
        self::assertStringContainsString('"one"', $this->host->get("/p/{$id}/1.json")->body);
        self::assertStringContainsString('"two"', $this->host->get("/p/{$id}/2.json")->body);
        self::assertSame(404, $this->host->get("/p/{$id}/3.json")->status);
        self::assertSame('', $page, 'The older name does not lead on.');
        self::assertSame(['2'], $this->column('SELECT DISTINCT number FROM drawings'));
        self::assertStringContainsString('"number":2,"made_with":"Tabularr 0.1.0-beta","published":', $this->host->get('/api/2/index.json')->body);
        self::assertStringContainsString('"note":"Finds two."', $this->host->get('/api/2/index.json')->body, 'The app reads what the version changed.');
        self::assertStringNotContainsString('1 preset<', $this->host->get('/?from=people&q=nothing')->body);
        self::assertStringContainsString('1 preset<', $this->host->get('/?from=people')->body, 'Both versions are listed.');
        $this->host->be('stranger');
        self::assertStringContainsString('Replaced, sent', $this->host->get("/yours/{$id}")->body);
        self::assertStringContainsString('"one"', $this->host->get("/yours/{$id}/1/filter-preset-filter-1.json")->body);
    }

    public function testATagSetIsSentReviewedAndListedAsAKindOfItsOwn(): void
    {
        $id = $this->publishFile(SamplePresets::tagSet('Quality Marks'), 'Quality Marks');

        $this->host->be('');
        $page = $this->host->get("/p/{$id}/quality-marks");
        self::assertSame(200, $page->status);
        self::assertStringContainsString('ps-type--tag-set', $page->body);
        self::assertStringContainsString('Quality Marks', $this->host->get('/?from=people&kind=tag_set')->body);
        self::assertStringNotContainsString('Quality Marks', $this->host->get('/?from=people&kind=filter')->body);
        $file = $this->host->get("/p/{$id}/tag-set-quality-marks.json");
        self::assertSame([200, 'attachment; filename="tag-set-quality-marks.json"'], [$file->status, $file->headers['Content-Disposition'] ?? '']);
        self::assertStringContainsString('"preset_type": "tag_set"', $file->body);
        self::assertStringContainsString('"id":"' . $id . '","kind":"tag_set","name":"Quality Marks"', $this->host->get('/api/2/index.json')->body);
        foreach (['table', 'card'] as $drawing) {
            self::assertSame(200, $this->host->get("/preview/{$id}/{$drawing}")->status, $drawing);
        }
    }

    public function testARefusedVersionLeavesThePublicOne(): void
    {
        $id = $this->publish('Filter 1', 'one');
        $this->newVersion($id, 'Filter 1', 'two');
        $this->host->be('operator-example');
        self::assertSame(303, $this->refuse($id, number: 2)->status);
        self::assertSame(200, $this->page($id)->status);
        self::assertSame(200, $this->host->get("/preview/{$id}/table")->status);
        self::assertSame(404, $this->host->get("/p/{$id}/2.json")->status, 'A refused version can be downloaded.');
        $this->host->be('stranger');
        self::assertStringContainsString('Version 1 is public, version 2: refused', $this->host->get('/yours')->body);
        self::assertSame(303, $this->newVersionAnswer($id, 'Filter 1', 'three')->status);
        self::assertSame(['1 approved', '2 refused', '3 waiting'], $this->column("SELECT CONCAT_WS(' ', number, state) FROM versions ORDER BY number"));
    }

    public function testOnlyOnesOwnPublicPresetOfTheKindIsReplaced(): void
    {
        $id = $this->publish('Filter 1', 'one');
        self::assertStringContainsString('A new version must be of the same kind', $this->versionOf($id, SamplePresets::style())->body);
        self::assertStringContainsString('You have already sent this preset.', $this->newVersionAnswer($id, 'Filter 1', 'one')->body, 'A version that changes nothing was taken.');
        self::assertSame(303, $this->versionOf($id, SamplePresets::filter('Filter 1', ['one']), ['description' => 'Says it better.', 'name' => 'Filter 1'])->status, 'What a preset says of itself cannot be changed.');

        $this->host->be('newcomer');
        self::assertStringContainsString('is not public any more', $this->newVersionAnswer($id, 'Mine', 'two')->body, 'Another person’s preset was replaced.');
        self::assertStringNotContainsString('name="replaces">', $this->host->get('/submit')->body);
        foreach (["/yours/{$id}", "/yours/{$id}/1", "/yours/{$id}/1/table", "/yours/{$id}/delete"] as $path) {
            self::assertSame(404, $this->host->get($path)->status, $path);
        }
        foreach (['withdraw' => ['number' => '2'], 'delete' => ['sure' => '1']] as $what => $fields) {
            self::assertSame(404, $this->host->post("/yours/{$id}/{$what}", $fields + ['form' => $this->host->formToken()])->status);
        }
        self::assertSame(2, $this->rowsIn('versions'));
    }

    /** What each reads and changes is its own, whatever the page before it found. */
    public function testEachQueryKeepsToItsPersonAndToWhatIsPublic(): void
    {
        $id          = $this->publish('Filter 1', 'one');
        $database    = new Database($this->host->config());
        $drafts      = new Drafts($database, $this->host->now);
        $submissions = new Submissions($database, $this->host->catalog(), $drafts, new Limits($database, $this->host->now), new Blocks($database, $this->host->now), $this->host->now);
        self::assertFalse($submissions->delete(3003, $id));
        self::assertFalse($submissions->withdraw(3003, $id, 1));
        self::assertNull($submissions->drawing(3003, $id, 1, Drawing::Table));
        self::assertNotNull($submissions->drawing(2002, $id, 1, Drawing::Table));
        self::assertSame([], $submissions->versions(3003, $id));
        self::assertSame(1, $this->rowsIn('presets'));

        $public = new PublicPresets($database, new ShownRelease($database, $this->host->catalog()));
        self::assertNotNull($public->version($id, 1));
        $this->admin->exec('UPDATE presets SET public_number = NULL');
        self::assertNull($public->version($id, 1), 'An approved version is there, although nothing of its preset is public.');
        self::assertNull($public->find($id));
        self::assertNull($public->drawing($id, Drawing::Table));
        self::assertSame([], $public->entries(Query::parse(new Request('GET', '/'))));
        self::assertSame([], $public->cards([$id]));
        self::assertSame([], iterator_to_array($public->all()));
        self::assertSame(0, $public->count());
    }

    public function testAnAuthorDeletesTheirPresetAndWithdrawsNothingPublic(): void
    {
        $id = $this->publish('Filter 1', 'one');
        $this->host->post("/yours/{$id}/withdraw", ['form' => $this->host->formToken(), 'number' => '1']);
        self::assertSame(200, $this->page($id)->status, 'A public version was withdrawn.');
        self::assertSame(200, $this->host->post("/yours/{$id}/delete", ['form' => $this->host->formToken()])->status, 'Without the box checked, it only asks.');
        self::assertSame(200, $this->page($id)->status);
        self::assertSame('/yours', $this->host->post("/yours/{$id}/delete", ['form' => $this->host->formToken(), 'sure' => '1'])->headers['Location'] ?? '');
        self::assertSame(404, $this->page($id)->status);
        self::assertSame([0, 0, 0], [$this->rowsIn('presets'), $this->rowsIn('versions'), $this->rowsIn('drawings')]);
        self::assertSame(1, $this->rowsIn('decisions'), 'The log lost a decision.');
    }

    public function testADeletedAccountLeavesItsPublicPresetsBehindWhenAsked(): void
    {
        $id = $this->publish('Filter 1', 'one');
        $this->newVersion($id, 'Filter 1', 'two');
        $this->submit('Filter 2', 'other');
        self::assertStringContainsString('Leave them behind', $this->host->get('/account/delete')->body);
        $this->host->post('/account/delete', ['form' => $this->host->formToken('/account/delete'), 'sure' => '1', 'presets' => 'leave']);
        self::assertSame([0, 1, 1], [(int) ($this->column('SELECT COUNT(*) FROM people WHERE github_id = 2002')[0] ?? 1), $this->rowsIn('presets'), $this->rowsIn('versions')], 'What was not public stayed.');
        $page = $this->page($id);
        self::assertSame(200, $page->status);
        self::assertStringContainsString('by a former user', $page->body);
        self::assertStringNotContainsString('stranger', $this->everything());

        $this->host->signIn('stranger');
        self::assertStringContainsString('You have sent none.', $this->host->get('/yours')->body);
        $this->host->be('operator-example');
        self::assertSame(200, $this->host->get("/review/{$id}/1")->status);
        self::assertSame(303, $this->host->post("/review/{$id}/remove", ['form' => $this->host->formToken(), 'reason' => 'copy'])->status);
    }

    public function testADeletedAccountTakesItsPublicPresetsWithItOtherwise(): void
    {
        $id = $this->publish('Filter 1', 'one');
        $this->host->post('/account/delete', ['form' => $this->host->formToken('/account/delete'), 'sure' => '1', 'presets' => 'x']);
        self::assertSame(404, $this->page($id)->status);
        self::assertSame(0, $this->rowsIn('versions'));
    }

    public function testTheMailComesOnceForWhatIsNewAndHoldsNoWordOfAStranger(): void
    {
        self::assertStringStartsWith('No mail was due.', $this->hour());
        $this->submit('Filter 1', 'one');
        $this->submit('Filter 2', 'two');
        self::assertStringStartsWith('A mail was sent.', $this->hour());
        self::assertCount(1, $this->mails->mails);
        $mail = $this->mails->mails[0];
        $text = (string) base64_decode($mail->body(), true);
        self::assertSame('2 presets wait for approval', $mail->subject);
        self::assertStringContainsString("All are new.\r\n", $text);
        self::assertStringContainsString("https://presets.tabularr.com/review\r\n", $text);
        self::assertStringContainsString('2026-12-01 19:00 UTC', $text);
        self::assertStringNotContainsString('Filter', $mail->subject . $text);
        self::assertStringNotContainsString('stranger', $mail->subject . $text);
        self::assertSame('Tabularr presets <presets@presets.tabularr.com>', $mail->headers()['From'] ?? '');

        $this->host->wait(3_600);
        self::assertStringStartsWith('No mail was due.', $this->hour(), 'The same presets were mailed twice.');
        $this->submit('Filter 3', 'three');
        $this->host->wait(1_000);
        $this->mails->isBroken = true;
        self::assertStringStartsWith('No mail was due.', $this->hour());
        self::assertStringContainsString('was not taken by the host', $this->host->log());
        $this->mails->isBroken = false;
        self::assertStringStartsWith('A mail was sent.', $this->hour(), 'A mail that was not taken was not tried again.');
        $this->host->wait(1_000);
        $this->admin->exec('UPDATE versions SET is_told = 0');
        self::assertStringStartsWith('No mail was due.', $this->hour(), 'Two mails came in an hour.');
        $this->admin->exec('UPDATE versions SET is_told = 1');
        $this->host->wait(6 * 86_400);
        self::assertStringStartsWith('No mail was due.', $this->hour());
        $this->host->wait(86_400);
        self::assertStringStartsWith('A mail was sent.', $this->hour());
        self::assertStringContainsString('None is new.', (string) base64_decode($this->mails->mails[2]->body(), true));
    }

    public function testAPresetRemovedWhileItIsDrawnKeepsNoDrawing(): void
    {
        $id                  = $this->publish('Gone', 'one');
        $this->host->version = '0.2.0';
        $this->host->draws->meanwhile = function () use ($id): void {
            $this->admin->exec("UPDATE versions SET state = 'removed' WHERE preset = '{$id}'");
            $this->admin->exec("UPDATE presets SET public_number = NULL WHERE id = '{$id}'");
            $this->admin->exec("DELETE FROM drawings WHERE preset = '{$id}'");
        };
        $this->hour();
        self::assertSame(0, $this->rowsIn('drawings') + $this->rowsIn('release_results'));
    }

    public function testANewReleaseIsSeenBeforeVisitorsSeeIt(): void
    {
        $same    = $this->publish('Same', 'one');
        $loses   = $this->publishFile(SamplePresets::column('Loses'), 'Loses');
        $refused = $this->publish('Refused', 'three');
        $waiting = $this->submitAs('newcomer', 'Waiting');
        $this->admin->exec("UPDATE versions SET json = REPLACE(json, '\"config\": [', '\"config\": [{\"key\": \"nothing.here\", \"enabled\": true},') WHERE preset = '{$loses}'");
        $this->admin->exec("UPDATE versions SET json = '{\"version\":99,\"preset_type\":\"filter\",\"name\":\"a\",\"config\":{}}' WHERE preset = '{$refused}'");
        self::assertStringContainsString('Left: 0.', $this->hour());
        self::assertSame(['0.1.0-beta'], $this->column("SELECT value FROM site_values WHERE name = 'release'"));

        $this->host->version = '0.2.0';
        $this->host->be('operator-example');
        self::assertStringContainsString('<dt>Not seen yet</dt><dd>4</dd>', $this->host->get('/review/release')->body);
        self::assertStringContainsString('has not seen every preset yet', $this->host->post('/review/release', ['form' => $this->host->formToken()])->body);
        self::assertStringContainsString('Tabularr 0.2.0 has not seen it yet', $this->host->get("/review/{$waiting}/1")->body);

        self::assertStringContainsString('Drawn with 0.2.0: 4. Left: 0.', $this->hour());
        self::assertSame(["{$loses} loses", "{$refused} refused"], array_values(array_filter([$this->resultOf($loses), $this->resultOf($refused)])));
        self::assertSame([$same . ' same', $waiting . ' same'], [$this->resultOf($same), $this->resultOf($waiting)]);
        $page = $this->host->get('/review/release')->body;
        foreach (['<dt>The same</dt><dd>2</dd>', '<dt>Loses something</dt><dd>1</dd>', '<dt>Refused</dt><dd>1</dd>', 'reads up to format 1.', 'Switch to 0.2.0'] as $text) {
            self::assertStringContainsString($text, $page);
        }
        self::assertStringContainsString('New release <span class="ps-count">2</span>', $page);

        // Until the switch, a visitor sees each as it was.
        $this->host->be('');
        self::assertStringNotContainsString('ps-note--gold', $this->pageOf($loses, 'loses')->body);
        self::assertStringContainsString('Tabularr 0.1.0-beta, invented library', $this->pageOf($same, 'same')->body);
        self::assertSame(['0.1.0-beta', '0.2.0'], $this->column("SELECT DISTINCT drawn_with FROM drawings WHERE preset = '{$same}' ORDER BY drawn_with"));

        $this->host->be('operator-example');
        self::assertSame('/review/release', $this->host->post('/review/release', ['form' => $this->host->formToken()])->headers['Location'] ?? '');
        self::assertSame(['release 0.2.0'], $this->column("SELECT CONCAT_WS(' ', what, name) FROM decisions WHERE what = 'release'"));
        $this->host->be('');
        self::assertStringContainsString('Tabularr 0.2.0, invented library', $this->pageOf($same, 'same')->body);
        self::assertStringContainsString('Tabularr 0.2.0 takes it without a part it had', $this->pageOf($loses, 'loses')->body);
        self::assertStringContainsString('Tabularr 0.2.0 does not take it any more.', $this->pageOf($refused, 'refused')->body);
        self::assertStringContainsString('Tabularr 0.1.0-beta, invented library', $this->pageOf($refused, 'refused')->body, 'The last drawing of one that is refused is gone.');
        self::assertSame(200, $this->host->get("/preview/{$refused}/table")->status);
        self::assertSame(['0.2.0'], $this->column("SELECT DISTINCT drawn_with FROM drawings WHERE preset = '{$same}'"), 'The drawings of the release before stayed.');
        self::assertStringContainsString('nothing.here', $this->host->get("/p/{$loses}/column-preset-loses.json")->body, 'A download is not the author’s file.');
        $this->host->be('stranger');
        self::assertStringContainsString('The present release does not take it', $this->host->get('/yours')->body);
        self::assertStringContainsString('reads up to format 1.', $this->host->get("/yours/{$refused}")->body);
    }

    public function testADrawingThatFailsIsTriedAgainAndABusyOneWaits(): void
    {
        $this->publish('One', 'one');
        $this->hour();
        $this->host->version = '0.2.0';
        $this->host->draws->isSilent = true;
        self::assertStringContainsString('Drawn with 0.2.0: 1. Left: 0.', $this->hour());
        self::assertSame(['broken'], $this->column('SELECT result FROM release_results'));
        $this->host->wait(1_000);
        self::assertStringContainsString('Drawn with 0.2.0: 0.', $this->hour());
        $this->host->draws->isSilent = false;
        $this->host->wait(2_600);
        self::assertStringContainsString('Drawn with 0.2.0: 1.', $this->hour());
        self::assertSame(['same'], $this->column('SELECT result FROM release_results'));

        $this->host->version = '0.3.0';
        $one = new Database($this->host->config());
        $one->takeLock('draw1');
        $one->takeLock('draw2');
        self::assertStringContainsString('Drawn with 0.3.0: 0. Left: 1.', $this->hour());
    }

    public function testWithoutItsDatabaseTheSiteShowsTabularrsOwn(): void
    {
        $id = $this->publish('Filter 1', 'one');
        $this->host->be('');
        $this->admin->exec('RENAME TABLE presets TO presets_gone');
        $list = $this->host->get('/');
        self::assertSame(200, $list->status);
        self::assertStringContainsString('3 presets that come with Tabularr', $list->body);
        self::assertStringNotContainsString('No one has shared', $list->body, 'An empty list for no reason.');
        self::assertStringContainsString('The presets people made are not listed. The database answered error 1146.', $this->host->log());
        self::assertSame(503, $this->host->get("/p/{$id}/filter-1")->status);
        self::assertSame(200, $this->host->get('/p/00000001/a-template')->status);
    }

    public function testReadOnlyDecidesNothingAndMailsNothing(): void
    {
        $public  = $this->publish('Filter 1', 'one');
        $waiting = $this->submit('Filter 2', 'two');
        $this->host->be('operator-example');
        $token  = $this->host->formToken();
        $mark   = $this->mark($waiting, 1);
        $before = $this->everything();
        $this->host->switches = new Switches(readOnly: true);
        foreach (['/review', "/review/{$waiting}/1", '/review/release', '/review/people/2002'] as $path) {
            self::assertSame(200, $this->host->get($path)->status, $path);
        }
        self::assertStringNotContainsString('method="post"', $this->host->get("/review/{$waiting}/1")->body . $this->host->get('/review/people/2002')->body . $this->host->get('/review/release')->body);
        foreach (["/review/{$waiting}/1/approve", "/review/{$waiting}/1/refuse", "/review/{$public}/remove", '/review/people/2002/block', '/review/people/2002/unblock', '/review/release'] as $path) {
            self::assertSame(503, $this->host->post($path, ['form' => $token, 'mark' => $mark, 'reason' => 'spam', 'name' => 'Filter 2', 'category' => 'Video', 'description' => 'a'])->status, $path);
        }
        self::assertSame($before, $this->everything());
        self::assertSame(200, $this->page($public)->status);

        $this->writeHost();
        touch($this->tree . '/private/READ-ONLY');
        self::assertSame(0, Hourly::run($this->tree, $this->host->now));
        self::expectOutputString("The website is read only, so nothing was done.\n");
        self::assertSame($before, $this->everything());
    }

    /** @return iterable<string, array{string}> */
    public static function forms(): iterable
    {
        yield 'approve' => ['/review/{id}/1/approve'];
        yield 'refuse' => ['/review/{id}/1/refuse'];
        yield 'remove' => ['/review/{public}/remove'];
        yield 'block' => ['/review/people/2002/block'];
        yield 'unblock' => ['/review/people/2002/unblock'];
        yield 'release' => ['/review/release'];
    }

    #[DataProvider('forms')]
    public function testAFormWithoutItsTokenOrFromElsewhereDecidesNothing(string $path): void
    {
        $public = $this->publish('Filter 1', 'one');
        $id     = $this->submit('Filter 2', 'two');
        $this->host->be('operator-example');
        $fields = ['mark' => $this->mark($id, 1), 'name' => 'Filter 2', 'category' => 'Video', 'description' => 'Outlines each source.', 'words' => '', 'reason' => 'spam'];
        $token  = $this->host->formToken();
        $path   = strtr($path, ['{id}' => $id, '{public}' => $public]);
        $before = $this->everything();
        self::assertSame(403, $this->host->post($path, $fields)->status);
        self::assertSame(403, $this->host->post($path, $fields + ['form' => str_repeat('0', 64)])->status);
        self::assertSame(403, $this->host->post($path, $fields + ['form' => $token], ['origin' => 'https://evil.example'])->status);
        self::assertSame($before, $this->everything());
    }

    public function testTheNightDeletesWhatIsKeptNoLonger(): void
    {
        $id = $this->publish('Filter 1', 'one');
        $this->host->be('operator-example');
        $this->host->post("/review/{$id}/remove", ['form' => $this->host->formToken(), 'reason' => 'copy']);
        $this->admin->exec('UPDATE presets SET author = NULL');
        $this->writeHost();
        Nightly::run($this->tree, $this->host->now);
        self::assertSame([1, 2], [$this->rowsIn('presets'), $this->rowsIn('decisions')]);
        $this->admin->exec("UPDATE decisions SET made_at = '2024-11-30 00:00:00' WHERE what = 'approve'");
        $this->admin->exec("UPDATE versions SET decided_at = '2024-11-30 00:00:00'");
        Nightly::run($this->tree, $this->host->now);
        self::assertSame(['remove'], $this->column('SELECT what FROM decisions'));
        self::assertSame(0, $this->rowsIn('presets'));
        self::expectOutputRegex('/unused accounts/');
    }

    public function testAStrangersTextIsShownAsTextAndItsHiddenPartsAsNumbers(): void
    {
        $id = $this->submit('Filter 1', '<b>one</b>');
        $this->admin->exec("UPDATE versions SET name = CONCAT('Pl', _utf8mb4 X'D0B5', 'x', _utf8mb4 X'E2808B', '<script>alert(1)</script>')");
        $this->host->be('operator-example');
        foreach (['/review', "/review/{$id}/1", '/review/people/2002'] as $path) {
            $body = $this->host->get($path)->body;
            self::assertStringNotContainsString('<script>alert', $body, $path);
            self::assertStringContainsString('<span class="ps-code">U+200B</span>', $body, $path);
            self::assertStringContainsString('е<span class="ps-code ps-code--letter">U+0435</span>', $body, $path);
        }
        self::assertStringContainsString('<code>&lt;b&gt;one&lt;/b&gt;</code>', $this->host->get("/review/{$id}/1")->body);
        preg_match_all('~<iframe\b[^>]*>~', $this->host->get("/review/{$id}/1")->body, $frames);
        self::assertCount(2, $frames[0]);
        foreach ($frames[0] as $frame) {
            self::assertStringContainsString('sandbox=""', $frame);
        }
    }

    /** Sends a preset as its author and answers its id. */
    private function submit(string $name, string $value = ''): string
    {
        return $this->idOf($this->submitAnswer($name, $value === '' ? $name : $value));
    }

    private function submitAnswer(string $name, string $value): Response
    {
        self::assertSame(303, $this->host->check(SamplePresets::filter($name, [$value]))->status, $this->host->log());
        // Each test is about something else than how many a day takes.
        $this->admin->exec("DELETE FROM limits WHERE what = 'submission'");

        return $this->host->sendDraft(['name' => $name]);
    }

    private function submitAs(string $login, string $name): string
    {
        $this->host->be($login);
        $id = $this->submit($name);
        $this->host->be('stranger');

        return $id;
    }

    /** Sends a preset, approves it, and answers its id. */
    private function publish(string $name, string $value): string
    {
        $id = $this->submit($name, $value);
        $this->host->be('operator-example');
        self::assertSame(303, $this->approve($id)->status);
        $this->host->be('stranger');

        return $id;
    }

    private function publishFile(string $json, string $name): string
    {
        $this->host->check($json);
        $this->admin->exec("DELETE FROM limits WHERE what = 'submission'");
        $id = $this->idOf($this->host->sendDraft(['name' => $name]));
        $this->host->be('operator-example');
        self::assertSame(303, $this->approve($id)->status);
        $this->host->be('stranger');

        return $id;
    }

    private function newVersion(string $id, string $name, string $value): string
    {
        return $this->idOf($this->newVersionAnswer($id, $name, $value));
    }

    private function newVersionAnswer(string $id, string $name, string $value): Response
    {
        return $this->versionOf($id, SamplePresets::filter($name, [$value]), ['name' => $name]);
    }

    /**
     * @param array<string, string> $fields
     */
    private function versionOf(string $id, string $json, array $fields = []): Response
    {
        $this->host->check($json);
        $this->admin->exec("DELETE FROM limits WHERE what = 'submission'");

        return $this->host->sendDraft($fields + ['replaces' => $id]);
    }

    private function assertCountsFollowTheVersion(string $id, string $case): void
    {
        $value = fn(string $column): string => $this->column("SELECT {$column} FROM versions WHERE preset = '{$id}' AND number = 1")[0] ?? '';
        $texts = implode('', array_map($value, ['json', 'name', 'category', 'description', 'words', 'made_with', 'changes']));
        self::assertSame([(string) strlen($value('json')), (string) ListParts::brackets($texts)], [$value('size'), $value('brackets')], $case);
        self::assertGreaterThan(4, (int) $value('brackets'), $case . ': its texts hold brackets, so this shows something.');
    }

    private function idOf(Response $sent): string
    {
        return preg_match('~^/yours/([0-9a-f]{8})$~D', $sent->headers['Location'] ?? '', $m) === 1 ? $m[1] : self::fail('The preset was not sent: ' . strip_tags($sent->body));
    }

    private function onlyId(): string
    {
        return $this->column('SELECT id FROM presets')[0] ?? '';
    }

    /**
     * Approves a version as its page offers it.
     *
     * @param array<string, string> $fields The fields the reviewer changed.
     */
    private function approve(string $id, array $fields = [], int $number = 1, ?string $mark = null): Response
    {
        $page  = html_entity_decode($this->host->get("/review/{$id}/{$number}")->body, ENT_QUOTES | ENT_HTML5);
        $value = static fn(string $pattern): string => preg_match($pattern, $page, $m) === 1 ? $m[1] : '';

        return $this->host->post("/review/{$id}/{$number}/approve", $fields + [
            'form'        => $this->host->formToken(),
            'mark'        => $mark ?? $this->mark($id, $number),
            'name'        => $value('/name="name" value="([^"]*)"/'),
            'category'    => $value('/<option selected>([^<]*)</'),
            'description' => $value('/name="description"[^>]*>([^\x00]*?)<\/textarea>/'),
            'words'       => $value('/name="words" value="([^"]*)"/'),
        ]);
    }

    /**
     * @param array<string, string> $fields
     */
    private function refuse(string $id, array $fields = ['reason' => 'spam'], int $number = 1): Response
    {
        return $this->host->post("/review/{$id}/{$number}/refuse", $fields + ['form' => $this->host->formToken(), 'mark' => $this->mark($id, $number)]);
    }

    private function mark(string $id, int $number): string
    {
        return preg_match('/name="mark" value="([0-9a-f]{64})"/', $this->host->get("/review/{$id}/{$number}")->body, $m) === 1 ? $m[1] : '';
    }

    /** The public page of a preset of the tests, which a visitor without a session opens. */
    private function page(string $id): Response
    {
        return $this->pageOf($id, $this->column("SELECT name FROM versions WHERE preset = '{$id}' ORDER BY number LIMIT 1")[0] ?? 'x');
    }

    private function pageOf(string $id, string $name): Response
    {
        $cookies             = $this->host->cookies;
        $this->host->cookies = [];
        $page                = $this->host->get("/p/{$id}/" . strtolower(str_replace(' ', '-', $name)));
        $this->host->cookies = $cookies;

        return $page;
    }

    private function resultOf(string $id): string
    {
        return $this->column("SELECT CONCAT_WS(' ', preset, result) FROM release_results WHERE preset = '{$id}'")[0] ?? '';
    }

    /** Does the work of an hour and answers what it says. */
    private function hour(): string
    {
        $database = new Database($this->host->config());
        $log      = new SiteLog($this->tree, $this->host->now);

        return Hourly::work($database, $this->host->config(), $this->mails, new DrawClient($this->host->config(), $this->tree, $database, $this->host->draws, $log, $this->host->now), $this->host->catalog(), $log, $this->host->now);
    }
}
