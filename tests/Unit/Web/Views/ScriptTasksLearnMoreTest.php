<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Help\HelpSubject;
use App\Web\Help\HelpTopics;
use App\Web\Presenters\ScriptTaskInstall;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Each state of Settings → Script Tasks ends the text that asks something of a person in a
 * Learn More link to the page that answers it.
 *
 * While script tasks are off, the Turn on Script Tasks section opens the manual where it says
 * why they are off and what turning them on allows. With them on, the list of scripts opens the
 * manual's table of states, and an empty list opens the guide that writes a script task. The
 * pages claim the subjects in their `help` headers, and SitePagesTest holds each anchor to a
 * heading.
 */
final class ScriptTasksLearnMoreTest extends TestCase
{
    public function testTurnOnScriptTasksEndsItsDescriptionInLearnMore(): void
    {
        $html = $this->render('partials/settings/script-tasks/off.php', [
            'install' => ScriptTaskInstall::LinuxPackage,
            'configJsonPath' => '/var/lib/tabularr/config.json',
            'dataRoot' => '/var/lib/tabularr',
            'canRestart' => true,
        ]);

        self::assertStringContainsString(
            '<p>Script tasks are off, and only someone who can edit config.json on the server can turn them on. ' . $this->link(HelpSubject::ScriptTasksOff) . '</p>',
            $html,
        );
    }

    public function testTheListOfScriptsEndsItsDescriptionInLearnMore(): void
    {
        $html = $this->render('partials/settings/script-tasks/script-task-list.php', ['rows' => [$this->row()]]);

        self::assertStringContainsString(
            '<p>Each PHP file in the tasks folder, with what its check found. ' . $this->link(HelpSubject::ScriptTaskStates) . '</p>',
            $html,
        );
        self::assertStringNotContainsString(HelpSubject::WritingAScriptTask->topic(), $html);
    }

    public function testAnEmptyListOpensTheGuideThatWritesAScriptTask(): void
    {
        $html = $this->render('partials/settings/script-tasks/script-task-list.php', ['rows' => []]);

        self::assertStringContainsString(
            'and it appears here within a minute. ' . $this->link(HelpSubject::WritingAScriptTask) . '</p>',
            $html,
        );
        self::assertStringContainsString('<p>Each PHP file in the tasks folder, with what its check found.</p>', $html, 'An empty list has no states to explain.');
    }

    public function testNoLinkDrawsWhileNoPageClaimsTheSubject(): void
    {
        $html = $this->render('partials/settings/script-tasks/script-task-list.php', ['rows' => []], HelpTopics::none());

        self::assertStringNotContainsString('data-action="help.open"', $html);
    }

    private function link(HelpSubject $subject): string
    {
        return '<button type="button" class="btn btn--link" data-action="help.open" data-help-topic="' . $subject->topic() . '">Learn More</button>';
    }

    /** @param array<string, mixed> $data */
    private function render(string $view, array $data, ?HelpTopics $topics = null): string
    {
        $topics ??= new HelpTopics(array_map(
            static fn(HelpSubject $subject): string => $subject->topic(),
            [HelpSubject::ScriptTasksOff, HelpSubject::ScriptTaskStates, HelpSubject::WritingAScriptTask],
        ));

        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render($view, $data + ['helpTopics' => $topics]);
    }

    /** @return array<string, mixed> One script that passed its check and waits to be switched on. */
    private function row(): array
    {
        return [
            'fileName' => 'FindSampleFiles.php', 'label' => 'Find Sample Files', 'key' => 'ab12cd34', 'description' => '',
            'state' => 'New', 'tone' => \App\Web\Presenters\StateDotTone::Info, 'error' => '', 'note' => '', 'quiet' => false,
            'checking' => false, 'on' => false, 'canSwitch' => true, 'needsConfirm' => true, 'sha256' => str_repeat('a', 64),
            'changes' => [], 'changedArguments' => '', 'removable' => false,
        ];
    }
}
