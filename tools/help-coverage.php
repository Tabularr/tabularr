<?php

declare(strict_types=1);

/**
 * Lists the dialogs, pages, subjects and tasks no help page claims, the content sections' to-do list.
 *
 * A guide or a manual page claims a dialog, a page, a subject or a task in its `help` header, and
 * only a claimed one shows a help button or a Learn More link. This reads the headers under
 * `site/content/` and names every `HelpDialog` case, every page with a help button, every
 * `HelpSubject` case and every built-in task that none of them claims. A dialog that says why it
 * needs no page is left out, as `HelpDialog` holds.
 *
 *     php tools/help-coverage.php
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Connections\Registry\ConnectionTypes;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Help\HelpDialog;
use App\Web\Help\HelpSubject;
use App\Web\Help\HelpTopic;
use Site\Content\ContentScanner;

/**
 * Every topic that draws a help button or a Learn More link once a page claims it, with the name
 * a reader knows it by.
 *
 * @return array{dialogs: array<string, string>, pages: array<string, string>, subjects: array<string, string>, tasks: array<string, string>}
 */
function help_coverage_topics(): array
{
    $dialogs = [];
    foreach (HelpDialog::cases() as $dialog) {
        if ($dialog->noPageReason() === null) {
            $dialogs[$dialog->topic()] = $dialog->title();
        }
    }

    $pages = [];
    foreach (HelpTopic::buttonPages() as $id => $label) {
        $pages[HelpTopic::PAGE_KIND . ':' . $id] = $label;
    }

    $subjects = [];
    foreach (HelpSubject::cases() as $subject) {
        $subjects[$subject->topic()] = $subject->title();
    }

    $tasks = [];
    foreach ((new TaskRegistry())->builtIn() as $key => $definition) {
        $tasks[HelpTopic::task($key)] = $definition->getLabel();
    }
    ksort($tasks);

    return ['dialogs' => $dialogs, 'pages' => $pages, 'subjects' => $subjects, 'tasks' => $tasks];
}

/**
 * The topics no page under `$contentDir` claims, by kind, each with its name.
 *
 * @return array{dialogs: array<string, string>, pages: array<string, string>, subjects: array<string, string>, tasks: array<string, string>}
 */
function help_coverage_missing(string $contentDir): array
{
    $claimed = [];
    foreach ((new ContentScanner($contentDir))->scan()['help'] as $entries) {
        foreach ($entries as $entry) {
            $parsed = HelpTopic::parse($entry);
            if ($parsed !== null) {
                $claimed[$parsed['topic']] = true;
            }
        }
    }

    $missing = [];
    foreach (help_coverage_topics() as $kind => $topics) {
        $missing[$kind] = array_diff_key($topics, $claimed);
    }

    return $missing;
}

$invokedAs = $_SERVER['argv'] ?? [];
$isDirectRun = PHP_SAPI === 'cli'
    && is_array($invokedAs)
    && isset($invokedAs[0])
    && is_string($invokedAs[0])
    && realpath($invokedAs[0]) === realpath(__FILE__);

if ($isDirectRun) {
    // This script boots no container, so it installs the connection types Bootstrap would.
    ConnectionTypes::install(ConnectionsDefinitions::MODULES);
    $all     = help_coverage_topics();
    $missing = help_coverage_missing(dirname(__DIR__) . '/site/content');
    foreach (['dialogs' => 'Dialogs', 'pages' => 'Pages', 'subjects' => 'Subjects', 'tasks' => 'Tasks'] as $kind => $heading) {
        printf("%s with no help page: %d of %d\n", $heading, count($missing[$kind]), count($all[$kind]));
        foreach ($missing[$kind] as $topic => $name) {
            printf("  %-36s %s\n", $topic, $name);
        }
        echo "\n";
    }
}
