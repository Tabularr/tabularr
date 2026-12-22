<?php

declare(strict_types=1);

namespace Site\Markdown;

use Site\Content\TaskCatalog;

/**
 * Expands the blocks a task page places, such as `<!-- task:options dca621c0 -->`, into the
 * Markdown they stand for, from the task catalog.
 *
 * The expansion runs before the page is parsed, so a generated table, link, `{setting:…}`
 * reference and `*UI Name*` render and are checked as written ones are, on the website and
 * in the app's help alike. GitHub's preview hides the comment. A block inside a fenced code
 * block is left as written.
 */
final readonly class TaskBlocks
{
    /** The blocks a page may place, each with what it renders. */
    public const array NAMES = [
        'summary'   => 'What kind of change the task makes and where it starts',
        'needs'     => 'The tools every file needs, the files it reads, and the access it needs',
        'options'   => 'Every option of its own with its default and range',
        'skips'     => "The task engine's reasons for passing over a file, and the task's own",
        'overrides' => 'Where each run option takes its default, and the built-in presets',
    ];

    /**
     * What Run Task's effect labels mean, said as a person explains them, by the label's text.
     * The Connected apps sentence takes the services the task works through.
     */
    private const array EFFECTS = [
        'Irreversible'   => 'It changes each file where it stands. It keeps no copy of the original, and a run cannot be undone.',
        'Renames'        => 'It renames files or folders and leaves what is in them alone.',
        'Modifies'       => 'It changes the files you give it and keeps a way back: the original goes to the trash, the run can be undone, or Restore in File History writes its edits back.',
        'Adds files'     => 'It adds new files and never changes the ones it reads.',
        'Removes files'  => 'It deletes files that Tabularr wrote and leaves your videos as they are.',
        'Connected apps' => 'It works on %s and changes none of your files.',
        'Library data'   => 'It updates what Tabularr knows of your library and changes none of your files.',
        "Tabularr's files" => "It works on Tabularr's own files, such as its backups, and changes none of your media files.",
        'Report only'    => 'It only reads your files and reports what it finds.',
    ];

    /** The label of a task that works on Tabularr's own files, which a system task's page says too. */
    private const string TABULARRS_FILES = "Tabularr's files";

    /** The Run Task button, linked to its page, as every generated sentence names it. */
    private const string RUN_TASK = '[*Run Task*](/manual/tasks/run-task)';

    /** A placed block: the whole line, its name and the task's key. */
    public const string PATTERN = '/^<!--\s*task:([a-z-]+)(?:\s+(\S+))?\s*-->$/';

    public function __construct(
        private ?TaskCatalog $catalog,
    ) {}

    /**
     * The page's Markdown with every block expanded, and a problem for each block that names
     * no block or no task.
     *
     * @return array{markdown: string, problems: list<string>, keys: list<string>}
     */
    public function expand(string $markdown): array
    {
        $lines    = explode("\n", $markdown);
        $fence    = null;
        $problems = [];
        $keys     = [];
        foreach ($lines as $index => $line) {
            $trimmed = trim($line);
            if (preg_match('/^(`{3,}|~{3,})/', $trimmed, $open) === 1) {
                if ($fence === null) {
                    $fence = $open[1][0];
                } elseif ($trimmed[0] === $fence) {
                    $fence = null;
                }
                continue;
            }
            if ($fence !== null || preg_match(self::PATTERN, $trimmed, $m) !== 1) {
                continue;
            }

            $name = $m[1];
            $key  = $m[2] ?? '';
            $task = $this->catalog?->task($key);
            if (!isset(self::NAMES[$name])) {
                $problems[] = 'places the block task:' . $name . ', and the site has ' . implode(', ', array_keys(self::NAMES));
                $lines[$index] = '';
                continue;
            }
            if ($task === null) {
                $problems[] = 'places task:' . $name . ' for "' . $key . '", which no built-in task has';
                $lines[$index] = '';
                continue;
            }
            $keys[]        = $key;
            $lines[$index] = "\n" . $this->render($name, $task) . "\n";
        }

        return ['markdown' => implode("\n", $lines), 'problems' => $problems, 'keys' => array_values(array_unique($keys))];
    }

    /**
     * @param array<string, mixed> $task
     */
    private function render(string $name, array $task): string
    {
        return match ($name) {
            'summary'   => $this->summary($task),
            'needs'     => $this->needs($task),
            'options'   => $this->options($task),
            'skips'     => $this->skips($task),
            default     => $this->overrides($task),
        };
    }

    /**
     * @param array<string, mixed> $task
     */
    private function summary(array $task): string
    {
        $changes = self::map($task['changes'] ?? []);
        $launch  = self::map($task['launch'] ?? []);
        $system  = ($task['scope'] ?? '') === 'system';

        $labels    = self::rows($task['labels'] ?? []);
        $sentences = match (true) {
            $labels !== [] && !$system                    => self::labelSentences($labels, self::connections($task)),
            $system && self::hasLabel($task, self::TABULARRS_FILES) => [self::EFFECTS[self::TABULARRS_FILES]],
            ($changes['writes_files'] ?? false) !== true => ['It leaves the files in your libraries alone.'],
            $system                                       => ['It changes files in your libraries.'],
            ($changes['mutates_files'] ?? false) !== true => [self::EFFECTS['Adds files']],
            default                                       => ['It changes each file where it stands.'],
        };
        if (!$system && ($changes['stages_output'] ?? false) === true) {
            $sentences[] = 'With *Finished Output* set to Always Wait, the new version waits in [Staged Files](/manual/tasks/staged-files) until you accept it.';
        }

        $sentences[] = match (true) {
            ($launch['picker'] ?? false) === true        => 'Start it from ' . self::RUN_TASK . '.',
            ($launch['requires_plan'] ?? false) === true => 'You start it from its own dialog, which sets the files and the choices for the run.',
            $system                                      => 'Tabularr starts it itself, on a schedule or when another part of Tabularr needs it.',
            ($task['category'] ?? '') === 'find'         => self::RUN_TASK . " leaves it out, because the Media Table's filters find the same files, and it runs from the command line.",
            default                                      => 'You start it from the part of Tabularr it serves.',
        };

        // The page opens on the task's name, so the first sentence says what this task does.
        $label = self::string($task['label'] ?? '');
        if ($label !== '' && str_starts_with($sentences[0], 'It ')) {
            $sentences[0] = $label . substr($sentences[0], 2);
        }

        return implode(' ', $sentences);
    }

    /**
     * What each of the task's Run Task labels means, in plain words, so a page explains the
     * label without naming it as a field. A label with no sentence of its own is said by its
     * tooltip.
     *
     * @param list<array<string, mixed>> $labels
     * @param string $connections The services the task works through, such as "Radarr or Sonarr".
     * @return list<string>
     */
    private static function labelSentences(array $labels, string $connections): array
    {
        $sentences = [];
        foreach ($labels as $label) {
            $text  = self::string($label['text'] ?? '');
            $title = self::string($label['title'] ?? '');
            $sentences[] = match (true) {
                isset(self::EFFECTS[$text]) => sprintf(self::EFFECTS[$text], $connections === '' ? 'your connected apps' : $connections),
                $text === 'Lossy'           => 'It encodes audio or video again, which can lower the quality.',
                $text === 'Experimental'    => 'It is experimental. ' . $title,
                $text === 'Deprecated'      => 'It is deprecated, which means that it still runs but that you should not start using it. ' . $title,
                default                     => $title,
            };
        }

        return array_values(array_filter($sentences, static fn(string $sentence): bool => $sentence !== ''));
    }

    /**
     * The services a task works through, joined with "or", or empty for a task that needs none.
     *
     * @param array<string, mixed> $task
     */
    private static function connections(array $task): string
    {
        $services = [];
        foreach (self::rowsOfStrings(self::map($task['needs'] ?? [])['required_connections'] ?? []) as $role) {
            $services = [...$services, ...$role];
        }

        return self::andList(array_values(array_unique($services)), 'or');
    }

    /**
     * @param array<string, mixed> $task
     */
    private function needs(array $task): string
    {
        $needs   = self::map($task['needs'] ?? []);
        $changes = self::map($task['changes'] ?? []);
        $launch  = self::map($task['launch'] ?? []);
        $system  = ($task['scope'] ?? '') === 'system';
        $items   = [];

        $required = self::toolNames($needs['required_tools'] ?? []);
        if ($required !== []) {
            $items[] = 'Every file needs ' . self::andList($required) . '.';
        }
        foreach (self::rows($needs['tools_for'] ?? []) as $use) {
            $tools = self::toolNames($use['tools'] ?? []);
            if ($tools !== []) {
                $files   = self::string($use['files'] ?? '');
                // A clause set off by one comma, as in "A file with no stored media information,
                // or one changed since it was read", closes with a comma before the verb, while
                // a list of three, as in "An MP4, M4V, or MOV", has two commas and takes none.
                $items[] = self::text($files) . (substr_count($files, ',') === 1 ? ',' : '') . ' needs ' . self::andList($tools) . '.';
            }
        }
        $reread = !$system && ($changes['writes_files'] ?? false) === true && !self::hasLabel($task, 'Renames');
        if ($items !== []) {
            $items[] = 'Set up each tool on {page:Settings.Tools}.';
        } elseif (!$reread) {
            $items[] = 'It needs no external tool.';
        }
        if ($reread) {
            $items[] = 'Afterward Tabularr reads each file the run wrote or changed with {setting:tools.mediainfo_path}, so the library shows it as it is now. Without MediaInfo the change still lands.';
        }

        foreach (self::rowsOfStrings($needs['required_connections'] ?? []) as $services) {
            $items[] = 'It needs a ' . self::andList($services, 'or') . ' connection on {page:Settings.Connections}.'
                . (($launch['picker'] ?? false) === true ? ' Without one, ' . self::RUN_TASK . ' shows it as unavailable.' : '');
        }

        if (!$system) {
            $items[] = self::fileTypes(
                self::strings($needs['file_types'] ?? []),
                in_array('include_extensions', self::strings($task['run_options'] ?? []), true),
            );
        }
        if (($changes['resolves_sidecars'] ?? false) === true) {
            $items[] = 'Pick a video it does not read itself, and it works on the files beside the video that share its name.';
        }
        if (($changes['accepts_outside_library_paths'] ?? false) === true) {
            $items[] = 'It also takes files from outside your libraries.';
        }
        if (($changes['writes_files'] ?? false) === true) {
            $items[] = 'With {setting:library_read_only} set to Read Only, it changes nothing.';
        }

        return self::bullets($items);
    }

    /**
     * The tools of a needs list, each as the reference that names its setting.
     *
     * @return list<string>
     */
    private static function toolNames(mixed $tools): array
    {
        $names = [];
        foreach (self::rows($tools) as $tool) {
            $setting = self::string($tool['setting'] ?? '');
            if ($setting !== '') {
                $names[] = '{setting:' . $setting . '}';
            }
        }

        return $names;
    }

    /**
     * Whether Run Task shows the task with a label of this text.
     *
     * @param array<string, mixed> $task
     */
    private static function hasLabel(array $task, string $text): bool
    {
        foreach (self::rows($task['labels'] ?? []) as $label) {
            if (($label['text'] ?? null) === $text) {
                return true;
            }
        }

        return false;
    }

    /**
     * A list of lists of text, such as a task's required connections, with anything else dropped.
     *
     * @return list<list<string>>
     */
    private static function rowsOfStrings(mixed $value): array
    {
        return is_array($value) ? array_values(array_map(self::strings(...), array_filter($value, is_array(...)))) : [];
    }

    /**
     * @param array<string, mixed> $task
     */
    private function options(array $task): string
    {
        $options = self::rows($task['options'] ?? []);
        if ($options === []) {
            return 'It has no options of its own.';
        }

        $open   = array_values(array_filter($options, static fn(array $o): bool => ($o['folded'] ?? false) !== true));
        $folded = array_values(array_filter($options, static fn(array $o): bool => ($o['folded'] ?? false) === true));
        $parts  = [];
        if ($open !== []) {
            $parts[] = self::optionTable($open);
        }
        if ($folded !== []) {
            $parts[] = (self::map($task['launch'] ?? [])['picker'] ?? false) === true
                ? self::RUN_TASK . ' folds these away, because most runs leave them alone.'
                : 'Most runs leave these alone.';
            $parts[] = self::optionTable($folded);
        }

        $hidden = array_filter($options, static fn(array $o): bool => ($o['in_picker'] ?? true) === false);
        if ($hidden !== []) {
            $parts[] = self::RUN_TASK . ' does not show ' . self::andList(array_values(array_map(static fn(array $o): string => self::uiName(self::string($o['label'] ?? '')), $hidden)))
                . ', and a preset, a schedule, or the API can still set it.';
        }
        $oneOf = self::strings($task['requires_one_of'] ?? []);
        if ($oneOf !== []) {
            $labels  = array_map(static fn(string $key): string => self::uiName(self::labelOf($options, $key)), $oneOf);
            $parts[] = 'A run needs at least one of ' . self::andList($labels, 'or') . ' set.';
        }

        return implode("\n\n", $parts);
    }

    /**
     * @param list<array<string, mixed>> $options
     */
    private static function optionTable(array $options): string
    {
        $grouped = array_filter($options, static fn(array $o): bool => is_string($o['heading'] ?? null)) !== [];
        $rows    = [$grouped ? '| Option | Group | Default | Does |' : '| Option | Default | Does |', $grouped ? '|---|---|---|---|' : '|---|---|---|'];
        foreach ($options as $option) {
            $cells = [self::uiName(self::string($option['label'] ?? ''))];
            if ($grouped) {
                $cells[] = self::text(self::string($option['heading'] ?? ''));
            }
            $cells[] = self::defaultOf($option);
            $warning = self::string($option['warning'] ?? '');
            $names   = self::strings($option['names'] ?? []);
            $cells[] = trim(self::marked(self::string($option['description'] ?? ''), $names) . ' ' . self::range($option))
                . ($warning === '' ? '' : ' {warning}' . self::marked($warning, $names));
            $rows[]  = '| ' . implode(' | ', $cells) . ' |';
        }

        return implode("\n", $rows);
    }

    /**
     * @param array<string, mixed> $task
     */
    private function skips(array $task): string
    {
        $ids = self::strings($task['skips'] ?? []);
        $own = self::ownSkips($task['own_skips'] ?? []);
        if ($ids === [] && $own === []) {
            return 'It does not work through files one at a time, so it passes over none.';
        }

        $parts = [];
        if ($ids !== []) {
            $rows = ['| Reason | When |', '|---|---|'];
            foreach ($ids as $id) {
                $skip = $this->catalog?->skip($id);
                if ($skip !== null) {
                    $rows[] = '| ' . self::text($skip['reason']) . ' | ' . self::cell($skip['when']) . ' |';
                }
            }
            $parts[] = "A run passes over a file for these reasons before the task reads it, and the task monitor shows the reason beside the file.\n\n"
                . implode("\n", $rows);
        }
        if ($own !== []) {
            $rows = ['| Reason | When |', '|---|---|'];
            foreach ($own as $skip) {
                $rows[] = '| ' . self::placeholders(self::text($skip['reason'])) . ' | ' . self::cell($skip['when']) . ' |';
            }
            $parts[] = "The task itself leaves a file as it was for these reasons. A word in parentheses stands for the value the task monitor shows in its place.\n\n"
                . implode("\n", $rows);
        }

        return implode("\n\n", $parts);
    }

    /**
     * The task's own reasons, each a `reason` and a `when`.
     *
     * @return list<array{reason: string, when: string}>
     */
    private static function ownSkips(mixed $value): array
    {
        $skips = [];
        foreach (is_array($value) ? $value : [] as $skip) {
            if (is_array($skip) && is_string($skip['reason'] ?? null) && is_string($skip['when'] ?? null)) {
                $skips[] = ['reason' => $skip['reason'], 'when' => $skip['when']];
            }
        }

        return $skips;
    }

    /**
     * An escaped reason with each `{name}` placeholder shown as its name in words, in
     * parentheses, so `{episodeCount}` reads "(episode count)".
     */
    private static function placeholders(string $escaped): string
    {
        return (string) preg_replace_callback(
            '/\\\\\{([a-z][a-zA-Z0-9]*)\\\\\}/',
            static fn(array $match): string => '(' . strtolower((string) preg_replace('/(?<!^)[A-Z]/', ' $0', $match[1])) . ')',
            $escaped,
        );
    }

    /**
     * @param array<string, mixed> $task
     */
    private function overrides(array $task): string
    {
        $system = ($task['scope'] ?? '') === 'system';
        $parts  = [$system
            ? 'Each option takes its value from the run when the run sets it, then from the [preset](/guides/tasks/task-presets) the run uses, then from this task\'s own default.'
            : 'Each option takes its value from the first of these that sets it: the run, the [preset](/guides/tasks/task-presets) the run uses, this task\'s own default, {page:Settings.Tasks}, and the value Tabularr is built with.'];

        $defaults = self::map($task['run_defaults'] ?? []);
        $rows     = [];
        $filters  = false;
        foreach (self::strings($task['run_options'] ?? []) as $key) {
            $option = $this->catalog?->runOption($key);
            if ($option === null || in_array($option['section'] ?? '', ['mode', 'filters'], true)) {
                $filters = $filters || ($option['section'] ?? '') === 'filters';
                continue;
            }
            $default = match (true) {
                array_key_exists($key, $defaults) => self::valueOf($option, $defaults[$key]) . ', for this task',
                ($option['setting'] ?? '') !== '' => 'The {setting:' . self::string($option['setting']) . '} setting',
                default                           => 'Built in',
            };
            $rows[] = '| ' . self::uiName(self::string($option['label'] ?? $key)) . ' | ' . $default . ' |';
        }
        if ($rows !== []) {
            $parts[] = "Its run options start from these values.\n\n| Run option | Default |\n|---|---|\n" . implode("\n", $rows);
        }
        if ($filters) {
            $parts[] = 'The [file filters](/manual/tasks/run-task#set-the-options) in ' . self::RUN_TASK . ' apply too.';
        }

        $presets = self::rows($task['presets'] ?? []);
        if ($presets !== []) {
            $options = self::rows($task['options'] ?? []);
            $table   = ['| Preset | Does | Changes |', '|---|---|---|'];
            foreach ($presets as $preset) {
                $changes = [];
                foreach (self::map($preset['changes'] ?? []) as $key => $value) {
                    $option    = self::optionOf($options, (string) $key) ?? ['type' => 'text', 'label' => self::string($this->catalog?->runOption((string) $key)['label'] ?? $key)];
                    $changes[] = self::uiName(self::string($option['label'] ?? $key)) . ' ' . self::valueOf($option, $value);
                }
                $table[] = '| ' . self::uiName(self::string($preset['name'] ?? '')) . ' | ' . self::text(self::string($preset['description'] ?? ''))
                    . ' | ' . ($changes === [] ? 'Nothing' : implode(', ', $changes)) . ' |';
            }
            $parts[] = "It comes with these presets. You cannot change them, and they come first in every preset menu.\n\n" . implode("\n", $table);
        }

        return implode("\n\n", $parts);
    }

    /**
     * An option's default as the panel would show it, with its unit, or that the page filling the
     * option in sets it, for an option whose own default the option refuses.
     *
     * @param array<string, mixed> $option
     */
    private static function defaultOf(array $option): string
    {
        if (($option['filled_by_page'] ?? false) === true) {
            return 'Filled in by the page';
        }

        return self::valueOf($option, $option['default'] ?? null);
    }

    /**
     * A value of an option, written for a reader: On and Off, a list as code, a choice by its
     * label, and a number with its unit, or a 0 by the name the option gives it, such as No Limit.
     *
     * @param array<string, mixed> $option
     */
    private static function valueOf(array $option, mixed $value): string
    {
        $type = self::string($option['type'] ?? 'text');
        if ($type === 'checkbox' || is_bool($value)) {
            return $value === true ? 'On' : 'Off';
        }
        if (is_array($value)) {
            $values = self::strings($value);

            return $values === [] ? 'None' : self::codes($values);
        }
        if ($type === 'select') {
            foreach (is_array($option['choices'] ?? null) ? $option['choices'] : [] as $choice) {
                if (is_array($choice) && self::string($choice['value'] ?? '') === self::string($value)) {
                    return self::text(self::string($choice['label'] ?? ''));
                }
            }
        }
        if (is_int($value) || is_float($value)) {
            $zero = self::string($option['zero_label'] ?? '');

            return (float) $value === 0.0 && $zero !== '' ? self::text($zero) : self::withUnit($value, self::string($option['unit'] ?? ''));
        }
        $text = is_scalar($value) ? (string) $value : '';

        return $text === '' ? 'Blank' : '`' . str_replace('`', '', $text) . '`';
    }

    /**
     * The sentence that states an option's range, or nothing.
     *
     * @param array<string, mixed> $option
     */
    private static function range(array $option): string
    {
        $unit = self::string($option['unit'] ?? '');
        $min  = $option['min'] ?? null;
        $max  = $option['max'] ?? null;
        $min  = is_int($min) || is_float($min) ? self::withUnit($min, $unit) : null;
        $max  = is_int($max) || is_float($max) ? self::withUnit($max, $unit) : null;

        return match (true) {
            $min !== null && $max !== null => 'From ' . $min . ' to ' . $max . '.',
            $min !== null                  => 'At least ' . $min . '.',
            $max !== null                  => 'At most ' . $max . '.',
            default                        => '',
        };
    }

    private static function withUnit(int|float $value, string $unit): string
    {
        $number = is_int($value) || floor($value) === $value && abs($value) < 1e15
            ? number_format($value)
            : rtrim(rtrim(number_format($value, 4, '.', ','), '0'), '.');
        if ($unit === '') {
            return $number;
        }
        if ($unit === '%') {
            return $number . '%';
        }
        if (in_array($unit, ['seconds', 'minutes', 'characters', 'episodes', 'tracks', 'lines', 'points', 'skips'], true) && $number === '1') {
            $unit = substr($unit, 0, -1);
        }

        return $number . ' ' . self::text($unit);
    }

    /**
     * @param list<array<string, mixed>> $options
     * @return array<string, mixed>|null
     */
    private static function optionOf(array $options, string $key): ?array
    {
        foreach ($options as $option) {
            if (($option['key'] ?? null) === $key) {
                return $option;
            }
        }

        return null;
    }

    /**
     * @param list<array<string, mixed>> $options
     */
    private static function labelOf(array $options, string $key): string
    {
        return self::string(self::optionOf($options, $key)['label'] ?? $key);
    }

    /**
     * @param list<string> $items
     */
    private static function bullets(array $items): string
    {
        return implode("\n", array_map(static fn(string $item): string => '- ' . $item, $items));
    }

    /**
     * @param list<string> $items
     */
    private static function andList(array $items, string $last = 'and'): string
    {
        $items = array_values($items);
        if (count($items) < 2) {
            return $items[0] ?? '';
        }

        return implode(', ', array_slice($items, 0, -1)) . (count($items) > 2 ? ', ' : ' ') . $last . ' ' . $items[count($items) - 1];
    }

    /**
     * The sentence naming the extensions and the extension groups a task reads by default, and
     * the option that changes them when the task shows it.
     *
     * @param list<string> $types
     */
    private static function fileTypes(array $types, bool $changeable): string
    {
        if ($types === []) {
            return 'It looks at every file you give it.';
        }
        $groups     = array_values(array_filter($types, static fn(string $type): bool => str_starts_with($type, '@')));
        $extensions = array_values(array_diff($types, $groups));
        $parts      = [];
        if ($extensions !== []) {
            $parts[] = 'the ' . (count($extensions) === 1 ? 'extension ' : 'extensions ') . self::codes($extensions, 'or');
        }
        if ($groups !== []) {
            $parts[] = 'an extension of the ' . (count($groups) === 1 ? 'group ' : 'groups ') . self::codes($groups, 'or');
        }
        $sentence = 'It reads files with ' . implode(' or ', $parts)
            . ($changeable ? ', unless *Required Extensions* names others for a run.' : '.');

        return $groups === []
            ? $sentence
            : $sentence . ' *Extension Groups* on {page:Settings.Scanning} lists the extensions each group holds.';
    }

    /**
     * @param list<string> $values
     */
    private static function codes(array $values, string $last = 'and'): string
    {
        return self::andList(array_map(static fn(string $value): string => '`' . str_replace('`', '', $value) . '`', $values), $last);
    }

    /** A UI name, as a page writes one. */
    private static function uiName(string $label): string
    {
        return '*' . self::text($label) . '*';
    }

    /**
     * Plain text with each of the names set as a UI name, as Run Task marks an option's description.
     * A name counts only as whole words in its own capitals, and the longest is tried first, so a
     * name inside a longer one is marked once, as the longer one.
     *
     * @param list<string> $names
     */
    private static function marked(string $text, array $names): string
    {
        if ($names === []) {
            return self::text($text);
        }
        usort($names, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        $pattern = '/(?<![\p{L}\p{N}])(' . implode('|', array_map(static fn(string $name): string => preg_quote($name, '/'), $names)) . ')(?![\p{L}\p{N}])/u';
        $pieces  = preg_split($pattern, $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($pieces === false) {
            return self::text($text);
        }
        $markdown = '';
        foreach ($pieces as $index => $piece) {
            $markdown .= $index % 2 === 1 ? self::uiName($piece) : self::text($piece);
        }

        return $markdown;
    }

    /** Plain text, with every character Markdown would read as syntax escaped. */
    private static function text(string $text): string
    {
        return (string) preg_replace('/([\\\\`*_\[\]<>|{}#])/', '\\\\$1', $text);
    }

    /** Markdown written for a table cell, whose only special character is the bar. */
    private static function cell(string $markdown): string
    {
        return str_replace('|', '\\|', $markdown);
    }

    /**
     * @return array<string, mixed>
     */
    private static function map(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $map = [];
        foreach ($value as $key => $item) {
            $map[(string) $key] = $item;
        }

        return $map;
    }

    /**
     * A list of maps, such as a task's options, with anything else in it dropped.
     *
     * @return list<array<string, mixed>>
     */
    private static function rows(mixed $value): array
    {
        return is_array($value) ? array_values(array_map(self::map(...), array_filter($value, is_array(...)))) : [];
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $value): array
    {
        return is_array($value) ? array_values(array_map(static fn(mixed $item): string => is_scalar($item) ? (string) $item : '', $value)) : [];
    }

    private static function string(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
