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
     */
    private function __construct(
        public string $kind,
        public string $label = '',
        public string $text = '',
        public array  $items = [],
        public FileReportTagTone $tone = FileReportTagTone::Fact,
    ) {}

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

    public static function output(string $text): self
    {
        $text = rtrim($text);
        if (mb_strlen($text) > self::OUTPUT_MAX_CHARACTERS) {
            $text = '…' . mb_substr($text, -self::OUTPUT_MAX_CHARACTERS);
        }

        return new self(self::OUTPUT, '', $text);
    }

    /** @return array{kind: string, label?: string, text?: string, items?: list<array{text: string, title: string}>, tone?: string} */
    public function toArray(): array
    {
        return match ($this->kind) {
            self::TAGS => ['kind' => self::TAGS, 'label' => $this->label, 'items' => $this->items, 'tone' => $this->tone->value],
            default    => ['kind' => $this->kind, 'text' => $this->text],
        };
    }

    /**
     * The detail a stored array describes, or null for one this version cannot read.
     *
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): ?self
    {
        $kind = is_string($data['kind'] ?? null) ? $data['kind'] : '';
        return match ($kind) {
            self::TAGS   => self::tags(
                is_string($data['label'] ?? null) ? $data['label'] : '',
                self::itemsFrom($data['items'] ?? null),
                FileReportTagTone::tryFrom(is_string($data['tone'] ?? null) ? $data['tone'] : '') ?? FileReportTagTone::Fact,
            ),
            self::TEXT   => self::text(is_string($data['text'] ?? null) ? $data['text'] : ''),
            self::OUTPUT => self::output(is_string($data['text'] ?? null) ? $data['text'] : ''),
            default      => null,
        };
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
