<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Setup;

use App\Core\Utils\Cast;
use App\Web\Controllers\SetupController;
use App\Web\Http\Request;
use App\Web\Setup\SetupStep;
use Tests\Support\Web\SettingsControllerFixture;

/**
 * With only TMDB and TheTVDB connected, every step of Setup reads as a finished app that has no
 * other app, so no line speaks as if the person runs Plex, Sonarr, or another app. A line that
 * names apps is allowed only where it offers to find or add one, or says what Tabularr does for
 * a title no app names, which holds with or without apps.
 */
final class SetupWithoutAppsTest extends SettingsControllerFixture
{
    /**
     * Each line of a step that may name apps with none connected, because it names the step that
     * offers to find or add one, holds with or without apps, or means Tabularr's own app.
     */
    private const array LINES_THAT_MAY_NAME_APPS = [
        'Seven short steps connect your apps, find your libraries, choose the features you want, and run the first scan. Each step saves on its own, any step can be skipped, and',
        'Connect your apps',
        'Tabularr can read titles, folders, and artwork from apps such as Plex and Sonarr, and it looks for them on this computer.',
        'Compare with the Settings of Other Apps',
        '. The setting closest to the title wins. The guide Names and episode numbers in each app in',
        'This Computer Only is a choice in the Mac app, and on Windows where Setup installed Tabularr in your Windows account. Here Tabularr runs as a service, which answers on every network address.',
        'Tabularr finds the TVDB and TMDB record of each movie and series that no app names an ID for, and asks you on the Metadata Matches page about each one it is not sure of',
        'Each app looks titles up for itself, so a choice in one does not reach the others. Each question below names the setting in each app that answers it, and where to find that setting.',
        'Tabularr finds the TVDB and TMDB record of each movie and series that no app names an ID for, and asks you on the',
        'Searches TVDB and TMDB by the folder name and year of each movie and series that no app names an ID for. When it is off, such a title gets no plot, artwork, or cast from them.',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->changeConfig(static function (array $document): array {
            $document['connections'] = [
                ['id' => 'tmdb', 'name' => 'TMDB', 'type' => 'themoviedb', 'enabled' => true, 'address' => '', 'port' => 443, 'ssl' => false, 'base_url' => '', 'api_key' => 'key'],
                ['id' => 'tvdb', 'name' => 'TVDB', 'type' => 'thetvdb', 'enabled' => true, 'address' => '', 'port' => 443, 'ssl' => false, 'base_url' => '', 'api_key' => 'key'],
            ];

            return $document;
        });
    }

    public function testNoStepSpeaksAsIfThePersonHasApps(): void
    {
        $found = [];
        foreach (SetupStep::cases() as $step) {
            foreach ($this->lines($step) as $line) {
                if (preg_match('/\bapps?\b/i', $line) === 1 && !in_array($line, self::LINES_THAT_MAY_NAME_APPS, true)) {
                    $found[] = $step->value . ': ' . $line;
                }
            }
        }

        self::assertSame([], $found, 'A step speaks of apps the person does not have.');
    }

    /** The leads of the steps that would speak of apps say what the step does without them. */
    public function testTheLeadsSayWhatEachStepDoesWithoutApps(): void
    {
        self::assertContains('A library is a set of folders that Tabularr scans.', $this->lines(SetupStep::Libraries));
        self::assertContains('Scans and folder watching keep the library current.', $this->lines(SetupStep::Automation));
        self::assertContains('Tabularr can read titles, folders, and artwork from apps such as Plex and Sonarr, and it looks for them on this computer.', $this->lines(SetupStep::Connections));
    }

    /** @return list<string> The step's visible text, one line for each text node, the rail left out. */
    private function lines(SetupStep $step): array
    {
        $response = $this->service(SetupController::class)->show(new Request('GET', '/setup/' . $step->value, [], [], [], ['step' => $step->value]));
        self::assertSame(200, $response->getStatusCode());
        $page = $this->realRenderer->render('pages/setup/page.php', Cast::toStringKeyedArray($this->rendered['pages/setup/page.php']));
        $page = (string) preg_replace(['~<(script|style|template)\b.*?</\1>~s', '~<nav\b.*?</nav>~s', '~<!--.*?-->~s'], '', $page);
        $lines = [];
        foreach (preg_split('~<[^>]+>~', $page) ?: [] as $text) {
            $text = trim((string) preg_replace('/\s+/', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5)));
            if ($text !== '') {
                $lines[] = $text;
            }
        }

        return $lines;
    }
}
