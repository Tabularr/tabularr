<?php

declare(strict_types=1);

namespace Tests\Integration\Presets;

use FilesystemIterator;
use PresetSite\Database\Database;
use PresetSite\GitHub\HttpReply;
use PresetSite\Host\Nightly;
use PresetSite\Host\Switches;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Site\Http\Response;
use SplFileInfo;
use Tests\Support\Presets\DrawingTree;
use Tests\Support\Presets\MariaDbTestCase;
use Tests\Support\Presets\SamplePresets;

/**
 * Holds submitting on the preset website over MariaDB: a draft, what is kept of it, sending it, who sees
 * it, the limits, and what ends it.
 */
final class SubmittingOverMariaDbTest extends MariaDbTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DrawingTree::write($this->tree);
        $this->host->open = true;
        $this->host->signIn('stranger');
    }

    protected function tearDown(): void
    {
        // Windows deletes no file that is open, and the library is open until its last holder is gone.
        gc_collect_cycles();
    }

    public function testAPresetIsCheckedDrawnAndSent(): void
    {
        self::assertSame('/submit', $this->check(SamplePresets::style())->headers['Location'] ?? '');
        $page = $this->host->get('/submit')->body;
        foreach (['A style preset. The file says it was made with Tabularr 0.1.0-beta', 'Import in Tabularr takes every part of it', 'src="/draft/table?theme=dark"', 'src="/draft/table?theme=light"', 'src="/draft/marks?theme=light"', 'value="Quiet Quality"', '<option>Video</option>', 'by <b>stranger</b>'] as $text) {
            self::assertStringContainsString($text, $page);
        }
        self::assertSame(1, $this->rowsIn('drafts'));
        self::assertSame(0, $this->rowsIn('presets'), 'A preset was sent without being sent.');

        $sent = $this->send(['description' => 'Outlines <each> source.', 'words' => 'calm', 'license' => 'CC-BY-4.0']);
        self::assertMatchesRegularExpression('~^/yours/[0-9a-f]{8}$~D', $sent->headers['Location'] ?? '');
        self::assertSame(0, $this->rowsIn('drafts') + $this->rowsIn('draft_drawings'));
        self::assertSame(['style waiting Quiet Quality Video Outlines <each> source. calm CC-BY-4.0 Tabularr 0.1.0-beta 2026-12-01 19:00:00'], $this->column("SELECT CONCAT_WS(' ', p.kind, v.state, v.name, v.category, v.description, v.words, v.license, v.made_with, v.sent_at) FROM presets p JOIN versions v ON v.preset = p.id WHERE p.author = 2002"));
        self::assertSame(['card', 'marks', 'table'], $this->column('SELECT name FROM drawings ORDER BY name'));

        $own = $this->host->get($sent->headers['Location'] ?? '')->body;
        self::assertStringContainsString('Outlines &lt;each&gt; source.', $own);
        self::assertStringContainsString('Waiting for approval', $own);
        self::assertStringContainsString('CC BY 4.0', $own);
        self::assertStringContainsString('Quiet Quality', $this->host->get('/yours')->body);
        self::assertStringNotContainsString('Quiet Quality', $this->host->get('/')->body, 'A preset that waits is public.');
    }

    public function testTheKeptFileIsWhatImportKeepsUnderItsNameHere(): void
    {
        $this->check('{"version":1,"preset_type":"column","name":"Old","config":[{"key":"file.filename","enabled":true}]}');
        $url  = $this->send(['name' => 'A New “Name”'])->headers['Location'] ?? '';
        $file = $this->host->get($url . '/column-preset-a-new-name.json');

        self::assertSame(200, $file->status);
        self::assertSame('attachment; filename="column-preset-a-new-name.json"', $file->headers['Content-Disposition']);
        $data = json_decode($file->body, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertSame(['version', 'preset_type', 'name', 'config'], array_keys($data), 'A file that named no maker names one.');
        self::assertSame('A New “Name”', $data['name']);
        self::assertSame(404, $this->host->get($url . '/other.json')->status);
    }

    public function testADrawingIsShownInItsThemeUnderThePreviewsPolicy(): void
    {
        $this->check(SamplePresets::style());
        $url = $this->send()->headers['Location'] ?? '';
        $this->check(SamplePresets::filter());

        foreach (['/draft/table', $url . '/table', $url . '/marks'] as $path) {
            $light = $this->host->get($path . '?theme=light');
            self::assertSame(200, $light->status, $path);
            self::assertStringContainsString('data-theme="light"', $light->body);
            self::assertStringContainsString('href="/preview-assets/0123456789/preview.css"', $light->body);
            self::assertDoesNotMatchRegularExpression('~\{(?:theme|assets)\}~', $light->body);
            self::assertStringStartsWith("default-src 'none'", $light->headers['Content-Security-Policy']);
            self::assertStringEndsWith('; sandbox', $light->headers['Content-Security-Policy']);
            self::assertSame('no-store', $light->headers['Cache-Control']);
            self::assertStringContainsString('data-theme="dark"', $this->host->get($path . '?theme="><script>')->body);
        }
        self::assertSame(404, $this->host->get('/draft/marks')->status, 'A filter marks nothing.');
        self::assertSame(404, $this->host->get('/draft/other')->status);
        preg_match_all('~<iframe\b[^>]*>~', $this->host->get('/submit')->body . $this->host->get($url)->body, $frames);
        self::assertGreaterThan(3, count($frames[0]));
        foreach ($frames[0] as $frame) {
            self::assertStringContainsString('sandbox=""', $frame);
        }
    }

    public function testAPresetThatIsNotTakenLeavesNothing(): void
    {
        $this->check(SamplePresets::filter());
        $before = $this->rowsIn('drafts');
        $bad    = $this->check(SamplePresets::style("</textarea><script>alert(1)</script>", icon: 'si-plex'));

        self::assertSame(1, $before);
        self::assertSame(422, $bad->status);
        self::assertStringContainsString('does not come with Tabularr.', $bad->body);
        self::assertStringContainsString('&lt;\/textarea&gt;&lt;script&gt;', $bad->body, 'What was pasted is not shown again.');
        self::assertStringNotContainsString('<script>alert', $bad->body);
        self::assertStringNotContainsString('<iframe', $bad->body);
        self::assertSame(0, $this->rowsIn('drafts'), 'The draft before is still there, and could be sent by mistake.');
        self::assertStringContainsString('Paste a preset first.', $this->check(" \n")->body);
        // A file that is small as it is sent, and not as it is kept.
        $rule = static fn(int $number): array => ['source' => 'release', 'field' => 'quality_name', 'operator' => 'contains', 'values' => array_map(static fn(int $value): string => 'a' . ($number * 200 + $value), range(1, 100))];
        self::assertStringContainsString('A preset takes at most 63 KB as Tabularr’s Export writes it. This one has ', $this->check(SamplePresets::file('filter', 'Long', ['rules' => array_map($rule, range(1, 40))]))->body);
        self::assertSame(0, $this->rowsIn('drafts'));
        self::assertStringContainsString('A preset takes at most 64 KB. This one has 65 KB.', $this->check(str_repeat(' ', 65_537) . '{')->body);
        self::assertSame(3, $this->host->draws->asked, 'A text that is too large was read.');
    }

    public function testEveryFieldThatIsWrongIsNamedAndTheRestIsKept(): void
    {
        $this->check(SamplePresets::filter());
        $page = $this->send(['name' => 'Official <b>', 'description' => 'See https://here.org', 'category' => 'Other', 'own' => '', 'license' => 'CC-BY-4.0']);

        self::assertSame(422, $page->status);
        foreach (['The name cannot say “Official”', 'The description has an address in it.', 'Choose a category.', 'Say that you made it', 'value="Official &lt;b&gt;"', 'value="CC-BY-4.0" checked'] as $text) {
            self::assertStringContainsString($text, $page->body);
        }
        self::assertSame(0, $this->rowsIn('presets'));
        file_put_contents($this->tree . '/private/words.txt', "badword\n");
        self::assertStringContainsString('has a word this website does not take', $this->send(['description' => 'A badword.'])->body);
        self::assertSame(303, $this->send()->status);
    }

    public function testNobodyElseSeesADraftOrAPreset(): void
    {
        $this->check(SamplePresets::style());
        $url = $this->send()->headers['Location'] ?? '';
        $this->check(SamplePresets::filter());
        $theirs = $this->host->cookies;

        $this->host->cookies = [];
        foreach (['/submit' => '/sign-in?to=%2Fsubmit', '/yours' => '/sign-in?to=%2Fyours', '/draft/table' => '/sign-in?to=%2Faccount', $url => '/sign-in?to=%2Faccount', $url . '/table' => '/sign-in?to=%2Faccount'] as $path => $leads) {
            self::assertSame($leads, $this->host->get($path)->headers['Location'] ?? '', $path);
        }
        $this->host->signIn('newcomer');
        foreach (['/draft/table', $url, $url . '/table', $url . '/style-preset-quiet-quality.json'] as $path) {
            self::assertSame(404, $this->host->get($path)->status, $path);
        }
        self::assertSame(404, $this->host->post($url . '/withdraw', ['form' => $this->host->formToken(), 'number' => '1'])->status);
        self::assertStringContainsString('You have sent none.', $this->host->get('/yours')->body);

        $this->host->cookies = $theirs;
        self::assertSame(200, $this->host->get($url)->status);
        self::assertSame(200, $this->host->get('/draft/table')->status);
    }

    public function testASignInLeadsBackToWhereItWasAskedFor(): void
    {
        $this->host->cookies = [];
        self::assertStringContainsString('name="to" value="/submit"', $this->host->get('/sign-in?to=/submit')->body);
        self::assertStringContainsString('name="to" value="/account"', $this->host->get('/sign-in?to=//evil.example')->body);
        foreach (['/submit' => '/submit', '/yours' => '/yours', 'https://evil.example' => '/account', '//evil.example' => '/account', "/submit\n" => '/account', '/submit/../x' => '/account'] as $asked => $leads) {
            $this->host->cookies = [];
            $callback = $this->host->allow($this->host->startSignIn($asked), 'stranger');
            self::assertSame($leads, $this->host->get($callback)->headers['Location'] ?? '', $asked);
            $this->admin->exec('DELETE FROM limits');
        }
        // A path that a row holds is checked again when the sign-in ends.
        $callback = $this->host->allow($this->host->startSignIn('/submit'), 'stranger');
        $this->admin->exec("UPDATE sign_ins SET leads_to = '//evil.example'");
        self::assertSame('/account', $this->host->get($callback)->headers['Location'] ?? '');
    }

    /**
     * The form says its limits before Send for approval, so nobody learns of them only from a refusal, and once a
     * preset was sent that day, it says how many more can go.
     */
    public function testTheFormSaysTheLimitsBeforeSendAndHowManyAreLeftToday(): void
    {
        $limits = 'You can send three presets a day, and five of yours can wait for approval at once.';
        $form   = $this->form('Filter 1');
        self::assertStringContainsString($limits, $form);
        self::assertLessThan(strpos($form, '>Send for approval</button>'), strpos($form, $limits), 'The limits come before the button.');
        self::assertStringNotContainsString('You have sent', $form);

        self::assertSame(303, $this->send(['name' => 'Filter 1'])->status);
        self::assertStringContainsString('You have sent one preset today, so two more can go before midnight UTC.', $this->form('Filter 2'));
        self::assertSame(303, $this->send(['name' => 'Filter 2'])->status);
        self::assertStringContainsString('You have sent two presets today, so one more can go before midnight UTC.', $this->form('Filter 3'));
        self::assertSame(303, $this->send(['name' => 'Filter 3'])->status);
        $full = $this->form('Filter 4');
        self::assertStringContainsString('You have sent three presets today, so the next one can go after midnight UTC.', $full);
        self::assertStringContainsString('You sent three presets today.', $this->send(['name' => 'Filter 4'])->body);
        self::assertStringContainsString('You have sent three presets today, so the next one can go after midnight UTC.', $this->form('Filter 4'), 'A refusal counts as no send.');

        $this->host->wait(86_400);
        $this->admin->exec("UPDATE sessions SET expires_at = '2027-01-01 00:00:00'");
        self::assertStringNotContainsString('You have sent', $this->form('Filter 5'));

        $this->host->cookies = [];
        $this->host->signIn('newcomer');
        self::assertStringContainsString('You can send three presets a day, and while your GitHub account is younger than 30 days, one of yours can wait for approval at a time.', $this->form('Filter 6'));
    }

    public function testThreeInADayAndFiveThatWait(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            self::assertSame(303, $this->submit("Filter {$i}")->status, "Number {$i}");
            if ($i === 3) {
                self::assertStringContainsString('You sent three presets today.', $this->submit('Filter more')->body);
                $this->host->wait(86_400);
            }
        }
        $this->host->wait(86_400);
        $this->admin->exec("UPDATE sessions SET expires_at = '2027-01-01 00:00:00'");
        self::assertStringContainsString('Five of your presets wait at the moment.', $this->submit('Filter 6')->body);

        $id = $this->column("SELECT preset FROM versions WHERE name = 'Filter 1'")[0] ?? '';
        self::assertSame('/yours', $this->host->post("/yours/{$id}/withdraw", ['form' => $this->host->formToken(), 'number' => '1'])->headers['Location'] ?? '');
        self::assertSame(0, (int) ($this->column("SELECT COUNT(*) FROM drawings WHERE preset = '{$id}'")[0] ?? 1), 'A preset that was withdrawn left its drawings.');
        self::assertSame(303, $this->submit('Filter 7')->status);
    }

    public function testAnAccountThatIsNewHasOneThatWaits(): void
    {
        $this->host->cookies = [];
        $this->host->signIn('newcomer');
        self::assertSame(303, $this->submit('Filter 1')->status);
        self::assertStringContainsString('younger than 30 days', $this->submit('Filter 2')->body);

        $this->host->wait(20 * 86_400);
        self::assertSame(303, $this->submit('Filter 2')->status, 'The account is 31 days old by now.');
    }

    public function testOnlyTheDraftThatWasSeenIsSent(): void
    {
        $this->check(SamplePresets::filter('The first'));
        preg_match('/name="draft" value="([0-9a-f]{64})"/', $this->host->get('/submit')->body, $mark);
        $this->check(SamplePresets::filter('The second', ['other']));
        $answer = $this->send(['draft' => $mark[1] ?? '']);

        self::assertSame(422, $answer->status);
        self::assertStringContainsString('You have prepared another preset since that page was opened.', $answer->body);
        self::assertSame(0, $this->rowsIn('presets'));
        self::assertSame(303, $this->send()->status);
    }

    public function testTheSamePresetIsTakenOnce(): void
    {
        self::assertSame(303, $this->submit('Filter 1', 'one')->status);
        self::assertStringContainsString('You have already sent this preset.', $this->submit('Another name', 'one')->body);
        self::assertSame(303, $this->submit('Filter 1', 'two')->status);
    }

    public function testThirtyChecksInAnHour(): void
    {
        $this->host->draws->reply = new HttpReply(200, '{"problems":["No."]}');
        for ($i = 0; $i < 30; $i++) {
            self::assertSame(422, $this->check('x')->status);
        }
        self::assertSame(429, $this->check('x')->status);
        self::assertSame(30, $this->host->draws->asked);
        $this->host->wait(3_600);
        self::assertSame(422, $this->check('x')->status);
    }

    public function testTwoAreDrawnAtOnce(): void
    {
        $one = new Database($this->host->config());
        $two = new Database($this->host->config());
        self::assertTrue($one->takeLock('draws 2002'));
        self::assertStringContainsString('Another preset of yours is being drawn at the moment.', $this->check(SamplePresets::filter())->body, 'One person has two presets drawn at once.');
        $one->freeLock('draws 2002');
        self::assertTrue($one->takeLock('draw1'));
        self::assertSame(303, $this->check(SamplePresets::filter())->status);
        self::assertTrue($two->takeLock('draw2'));
        self::assertStringContainsString('Too many presets are being drawn at the moment.', $this->check(SamplePresets::filter())->body);
        self::assertSame(1, $this->rowsIn('drafts'), 'A drawing that had to wait took the draft before it away.');
        $two->freeLock('draw2');
        self::assertSame(303, $this->check(SamplePresets::filter())->status);
        self::assertTrue($two->takeLock('draw2'), 'A drawing kept its place.');
    }

    public function testADrawingThatFailsIsSaidSoAndWrittenDown(): void
    {
        $this->host->draws->isSilent = true;
        self::assertStringContainsString('The preset could not be drawn.', $this->check('x')->body);
        self::assertStringContainsString('The drawing process gave no preset: no answer.', $this->host->log());
        $this->host->draws->isSilent = false;
        foreach ([new HttpReply(500, '{"problems":[]}'), new HttpReply(200, 'Fatal error'), new HttpReply(200, '{"preset":{"kind":"x"}}'), new HttpReply(302, '')] as $reply) {
            $this->host->draws->reply = $reply;
            self::assertStringContainsString('The preset could not be drawn.', $this->check('x')->body);
        }
        self::assertSame(0, $this->rowsIn('drafts'));
    }

    public function testADraftIsKeptForADay(): void
    {
        $this->check(SamplePresets::filter());
        $this->admin->exec("UPDATE sessions SET expires_at = '2027-01-01 00:00:00'");
        $this->host->wait(86_400);

        self::assertStringNotContainsString('/draft/', $this->host->get('/submit')->body);
        self::assertSame(404, $this->host->get('/draft/table')->status);
        self::assertStringContainsString('is older than a day', $this->send()->body);
        $this->writeHost();
        self::assertSame(0, Nightly::run($this->tree, $this->host->now));
        self::expectOutputRegex('/unused accounts/');
        self::assertSame(0, $this->rowsIn('drafts') + $this->rowsIn('draft_drawings'));
    }

    public function testADraftIsDeletedWhenAsked(): void
    {
        $this->check(SamplePresets::filter());
        self::assertSame('/submit', $this->host->post('/submit/discard', ['form' => $this->host->formToken('/submit')])->headers['Location'] ?? '');
        self::assertSame(0, $this->rowsIn('drafts'));
    }

    public function testTheExportHoldsTheDraftAndThePresets(): void
    {
        $this->submit('Filter 1');
        $this->check(SamplePresets::style());
        $data = json_decode($this->host->get('/account/export.json')->body, true, flags: JSON_THROW_ON_ERROR);

        self::assertIsArray($data);
        self::assertIsArray($data['presets']);
        self::assertIsArray($data['presets'][0]);
        self::assertIsArray($data['draft']);
        self::assertSame(['id', 'version', 'kind', 'state', 'name', 'category', 'description', 'search_words', 'what_changed', 'license', 'sent_at', 'decided_at', 'edited', 'reason', 'note', 'file'], array_keys($data['presets'][0]));
        self::assertSame('Filter 1', $data['presets'][0]['name']);
        self::assertSame('Quiet Quality', $data['draft']['name']);
        self::assertStringContainsString('<dt>Presets you sent</dt><dd>1</dd>', $this->host->get('/account')->body);
    }

    public function testDeletingTheAccountDeletesItsPresets(): void
    {
        $this->submit('Filter 1');
        $this->check(SamplePresets::style());
        $this->host->post('/account/delete', ['form' => $this->host->formToken('/account/delete'), 'sure' => '1']);

        foreach (['people', 'sessions', 'drafts', 'draft_drawings', 'presets', 'versions', 'drawings'] as $table) {
            self::assertSame(0, $this->rowsIn($table), $table);
        }
    }

    public function testAnUnusedAccountWithAPresetIsKept(): void
    {
        $this->submit('Filter 1');
        $this->admin->exec("UPDATE people SET last_day = '2024-01-01'");
        $this->writeHost();
        Nightly::run($this->tree, $this->host->now);
        self::expectOutputRegex('/^Deleted 0 ended sessions, 0 unused accounts, /');
        self::assertSame(1, $this->rowsIn('people'));
    }

    public function testReadOnlyTakesNothingAndStillShows(): void
    {
        $url = $this->submit('Filter 1')->headers['Location'] ?? '';
        $this->check(SamplePresets::style());
        $token  = $this->host->formToken('/submit');
        $before = $this->everything();
        $this->host->switches = new Switches(readOnly: true);

        foreach (['/submit', '/yours', $url, '/rules'] as $path) {
            self::assertSame(200, $this->host->get($path)->status, $path);
        }
        self::assertStringNotContainsString('Send for approval', $this->host->get('/submit')->body);
        self::assertStringNotContainsString('Withdraw', $this->host->get($url)->body);
        foreach (['/submit', '/submit/send', '/submit/discard', $url . '/withdraw'] as $path) {
            self::assertSame(503, $this->host->post($path, ['form' => $token, 'number' => '1', 'preset' => SamplePresets::filter()])->status, $path);
        }
        self::assertSame($before, $this->everything());
    }

    public function testAFormWithoutItsTokenChangesNothing(): void
    {
        $url = $this->submit('Filter 1')->headers['Location'] ?? '';
        $this->check(SamplePresets::style());
        foreach (['/submit', '/submit/send', '/submit/discard', $url . '/withdraw'] as $path) {
            self::assertSame(403, $this->host->post($path, ['number' => '1', 'preset' => SamplePresets::filter()])->status, $path);
            self::assertSame(405, $this->host->get($path === '/submit' ? '/submit/send' : $path)->status, $path);
        }
        self::assertSame([1, 1], [$this->rowsIn('drafts'), $this->rowsIn('presets')]);
    }

    public function testNothingAnyoneSendsIsAFile(): void
    {
        $this->check(SamplePresets::style());
        $this->send();
        $this->check('not a preset');
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->tree, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && !str_contains(str_replace('\\', '/', $file->getPathname()), '/drawer/')) {
                $files[] = $file->getFilename();
            }
        }
        self::assertSame(['draw.key'], $files);
    }

    private function check(string $json): Response
    {
        return $this->host->check($json);
    }

    /**
     * @param array<string, string> $fields The fields that differ from a form that is taken.
     */
    private function send(array $fields = []): Response
    {
        return $this->host->sendDraft($fields);
    }

    /** The Submit page with a filter checked and drawn, which shows the form that sends it. */
    private function form(string $name): string
    {
        $this->check(SamplePresets::filter($name, [$name]));

        return $this->host->get('/submit')->body;
    }

    private function submit(string $name, string $value = ''): Response
    {
        $this->check(SamplePresets::filter($name, [$value === '' ? $name : $value]));

        return $this->send(['name' => $name]);
    }
}
