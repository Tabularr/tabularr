<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Results;

use App\Core\ScriptTaskApi;

/**
 * One item of a {@see FileReport}'s detail, which the task monitor shows under a file with
 * Details on.
 *
 * Three kinds exist. `tags` is a label and a row of short values, each with an optional
 * hover title, as the languages a run removed, and a {@see FileReportTagTone} saying what
 * the row's values are. `text` is one sentence. `output` is command output, shown
 * monospaced and cut to its last {@see self::OUTPUT_MAX_CHARACTERS}.
 *
 * A detail that names a track by its format keeps MediaInfo's own format and lists it in
 * {@see withFormats()}, so the task monitor shows the media table's name for it when it draws the
 * row, such as TrueHD for MediaInfo's "MLP FBA", and a stored report reads right after any change
 * of those names or of the setting that turns them on.
 *
 * A sentence that states a file's sizes before and after, as a conversion's does, says so in
 * `sizes`, which a stored report keeps, so a page that shows the sizes beside the report, as Staged
 * Files does, leaves the sentence out, while the task monitor, which shows no sizes, keeps it.
 */
#[ScriptTaskApi('A report\'s detail lines.')]
final readonly class FileReportDetail
{
    public const string TAGS = 'tags';
    public const string TEXT = 'text';
    public const string OUTPUT = 'output';

    /**
     * Command output kept per file. The tail is what explains a failure, and a whole log
     * belongs in the per-file log, not in every row of the monitor.
     */
    public const int OUTPUT_MAX_CHARACTERS = 2000;

    /**
     * @param list<array{text: string, title: string}> $items
     * @param list<array{kind: string, format: string, profile: string}> $formats MediaInfo's formats the detail names, each with its stream kind and its format profile.
     */
    private function __construct(
        public string $kind,
        public string $label = '',
        public string $text = '',
        public array  $items = [],
        public FileReportTagTone $tone = FileReportTagTone::Fact,
        public array  $formats = [],
        public bool   $sizes = false,
    ) {}

    /**
     * The same detail, naming MediaInfo's formats of the tracks it lists, each as MediaInfo gave it:
     * the stream kind, `audio`, `video`, or `text`, the format, and the format profile.
     *
     * @param list<array{kind: string, format: string, profile?: string}> $formats
     */
    public function withFormats(array $formats): self
    {
        $kept = $this->formats;
        foreach ($formats as $format) {
            $one = ['kind' => trim($format['kind']), 'format' => trim($format['format']), 'profile' => trim($format['profile'] ?? '')];
            if ($one['kind'] !== '' && $one['format'] !== '' && !in_array($one, $kept, true)) {
                $kept[] = $one;
            }
        }

        return new self($this->kind, $this->label, $this->text, $this->items, $this->tone, $kept, $this->sizes);
    }

    /**
     * The same detail with its label, its sentence, and each tag's text and title passed through
     * the map, which the task monitor names formats by.
     *
     * @param \Closure(string): string $map
     */
    public function withWordsMapped(\Closure $map): self
    {
        $items = array_map(static fn(array $item): array => ['text' => $map($item['text']), 'title' => $map($item['title'])], $this->items);

        return new self($this->kind, $map($this->label), $map($this->text), $items, $this->tone, $this->formats, $this->sizes);
    }

    /**
     * A label and a row of tags, each naming one thing: a track the task changed, or one it
     * left under the reason the label gives. The tone is required, so every row states
     * whether its values were removed, added, changed, kept, found or are context.
     *
     * @param list<array{text: string, title?: string}> $items
     */
    public static function tags(string $label, array $items, FileReportTagTone $tone): self
    {
        $clean = [];
        foreach ($items as $item) {
            $text = trim($item['text']);
            if ($text !== '') {
                $clean[] = ['text' => $text, 'title' => trim($item['title'] ?? '')];
            }
        }

        return new self(self::TAGS, trim($label), '', $clean, $tone);
    }

    public static function text(string $text): self
    {
        return new self(self::TEXT, '', trim($text));
    }

    /** A sentence that states a file's sizes before and after, which a page showing those sizes leaves out. */
    public static function sizes(string $text): self
    {
        return new self(self::TEXT, '', trim($text), sizes: true);
    }

    public static function output(string $text): self
    {
        $text = rtrim($text);
        if (mb_strlen($text) > self::OUTPUT_MAX_CHARACTERS) {
            $text = '…' . mb_substr($text, -self::OUTPUT_MAX_CHARACTERS);
        }

        return new self(self::OUTPUT, '', $text);
    }

    /** @return array{kind: string, label?: string, text?: string, items?: list<array{text: string, title: string}>, tone?: string, formats?: list<array{kind: string, format: string, profile: string}>, sizes?: true} */
    public function toArray(): array
    {
        $data = match ($this->kind) {
            self::TAGS => ['kind' => self::TAGS, 'label' => $this->label, 'items' => $this->items, 'tone' => $this->tone->value],
            default    => ['kind' => $this->kind, 'text' => $this->text],
        };
        if ($this->sizes) {
            $data['sizes'] = true;
        }

        return $this->formats === [] ? $data : [...$data, 'formats' => $this->formats];
    }

    /**
     * The detail a stored array describes, or null for one this version cannot read.
     *
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): ?self
    {
        $kind = is_string($data['kind'] ?? null) ? $data['kind'] : '';
        $detail = match ($kind) {
            self::TAGS   => self::tags(
                is_string($data['label'] ?? null) ? $data['label'] : '',
                self::itemsFrom($data['items'] ?? null),
                FileReportTagTone::tryFrom(is_string($data['tone'] ?? null) ? $data['tone'] : '') ?? FileReportTagTone::Fact,
            ),
            self::TEXT   => ($data['sizes'] ?? false) === true
                ? self::sizes(is_string($data['text'] ?? null) ? $data['text'] : '')
                : self::text(is_string($data['text'] ?? null) ? $data['text'] : ''),
            self::OUTPUT => self::output(is_string($data['text'] ?? null) ? $data['text'] : ''),
            default      => null,
        };

        return $detail?->withFormats(self::formatsFrom($data['formats'] ?? null));
    }

    /**
     * The formats a stored list names, each with its stream kind, its format, and its format profile,
     * leaving out an entry that names no kind or no format.
     *
     * @return list<array{kind: string, format: string, profile: string}>
     */
    public static function formatsFrom(mixed $formats): array
    {
        $out = [];
        foreach (is_array($formats) ? $formats : [] as $format) {
            if (is_array($format) && is_string($format['kind'] ?? null) && is_string($format['format'] ?? null)) {
                $out[] = ['kind' => $format['kind'], 'format' => $format['format'], 'profile' => is_string($format['profile'] ?? null) ? $format['profile'] : ''];
            }
        }

        return $out;
    }

    /** @return list<array{text: string, title?: string}> */
    private static function itemsFrom(mixed $items): array
    {
        if (!is_array($items)) {
            return [];
        }
        $out = [];
        foreach ($items as $item) {
            if (is_array($item) && is_string($item['text'] ?? null)) {
                $out[] = ['text' => $item['text'], 'title' => is_string($item['title'] ?? null) ? $item['title'] : ''];
            }
        }

        return $out;
    }
}
