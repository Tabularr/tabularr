<?php

declare(strict_types=1);

namespace App\MediaTable\Presets;

use App\Core\AppVersion;
use App\Core\Http\RequestJson;
use App\Core\Utils\Json;
use App\Core\Utils\VisibleText;

/**
 * Where a preset came from: its author, its license, its id on presets.tabularr.com, its version there,
 * whether it differs from the one it came from, because a license can ask for that, and the description,
 * category, and search words it came with, so that Export gives back what came in.
 *
 * It is a note. Nothing is asked with it, and the preset never updates itself, except a copy of a shipped
 * template, whose {@see TemplateRecord} lets it follow its template while nobody changes it. What a file says
 * is {@see PresetOrigin::File} whatever the file holds.
 *
 * @phpstan-type SourceWords array{description?: string, category?: string, words?: string}
 * @phpstan-type SourceArray array{id: string, author: string, license: string, number: int, changed: bool, description: string, category: string, words: string}
 */
final readonly class PresetSource
{
    /** The key of a preset's file, of its row in a settings file, and of the builders' answers. */
    public const string KEY = 'source';

    /** The license of the presets that come with the app. */
    public const string INCLUDED_LICENSE = 'AGPL-3.0-or-later';

    private const string ORIGIN = 'origin';
    private const string CHANGED = 'changed';

    /** The most characters of the author and of the license. */
    private const int AUTHOR_LENGTH = 60;
    private const int LICENSE_LENGTH = 40;

    /** The most characters of each word, which is what the website takes or more. */
    private const array WORD_LENGTHS = ['description' => PresetLimits::DESCRIPTION_LENGTH, 'category' => 100, 'words' => 200];

    private const int MOST_VERSIONS = 99_999;

    /** The most bytes of a source as text, which is above what one takes. */
    private const int MOST_BYTES = 8_192;

    /** @param string $id The preset's id on the website, or empty for a text that is none. A link is built of it alone. */
    private function __construct(
        public string $id,
        public string $author,
        public string $license,
        public int $number,
        public bool $isChanged,
        public PresetOrigin $origin,
        public string $description = '',
        public string $categoryName = '',
        public string $words = '',
        public ?TemplateRecord $templateRecord = null,
    ) {}

    /** The source a file or a form says a preset has, or null for data that names no author. */
    public static function claimed(mixed $data): ?self
    {
        if (!is_array($data)) {
            return null;
        }
        $author = self::text($data['author'] ?? null, self::AUTHOR_LENGTH);
        if ($author === '') {
            return null;
        }
        $id = $data['id'] ?? null;
        $number = $data['number'] ?? null;

        return new self(
            is_string($id) && preg_match('/^[0-9a-f]{8}$/D', $id) === 1 ? $id : '',
            $author,
            self::text($data['license'] ?? null, self::LICENSE_LENGTH),
            is_int($number) && $number >= 1 && $number <= self::MOST_VERSIONS ? $number : 1,
            ($data[self::CHANGED] ?? false) === true,
            PresetOrigin::File,
            self::text($data['description'] ?? null, self::WORD_LENGTHS['description']),
            self::text($data['category'] ?? null, self::WORD_LENGTHS['category']),
            self::text($data['words'] ?? null, self::WORD_LENGTHS['words']),
        );
    }

    /** {@see claimed()} of a text, which can be empty or no JSON. */
    public static function claimedJson(string $json): ?self
    {
        return $json === '' || strlen($json) > self::MOST_BYTES ? null : self::claimed(RequestJson::decodeValue($json, $jsonError));
    }

    /** The source this install stored, with who said it. */
    public static function stored(string $json): ?self
    {
        $data = $json === '' ? null : RequestJson::decodeValue($json, $jsonError);
        $origin = is_array($data) && is_string($data[self::ORIGIN] ?? null) ? PresetOrigin::tryFrom($data[self::ORIGIN]) : null;
        $source = self::claimed($data)?->saidBy($origin ?? PresetOrigin::File);

        // Only a preset this install saved from a template follows it, so a source of another origin keeps no record.
        return $source?->origin === PresetOrigin::Included && is_array($data)
            ? $source->withTemplateRecord(TemplateRecord::fromStored($data[TemplateRecord::KEY] ?? null))
            : $source;
    }

    /** The source of a preset that comes with the app, as the website's file of it has. */
    public static function included(string $id): self
    {
        return new self($id, AppVersion::NAME, self::INCLUDED_LICENSE, 1, false, PresetOrigin::Included);
    }

    /** The same source with another who said it. A source without an id stays a file's. */
    public function saidBy(PresetOrigin $origin): self
    {
        return clone($this, ['origin' => $this->id === '' ? PresetOrigin::File : $origin]);
    }

    /**
     * The same source with each word a file gives beside it. A word the file leaves empty stays as it was.
     *
     * @param array<array-key, mixed> $file
     */
    public function withWords(array $file): self
    {
        $given = self::claimed(['author' => $this->author] + $file);
        if ($given === null) {
            return $this;
        }

        return clone($this, [
            'description' => $given->description === '' ? $this->description : $given->description,
            'categoryName' => $given->categoryName === '' ? $this->categoryName : $given->categoryName,
            'words'       => $given->words === '' ? $this->words : $given->words,
        ]);
    }

    /** The same source with what a copy of a template was saved with, or without it for null. */
    public function withTemplateRecord(?TemplateRecord $record): self
    {
        return clone($this, ['templateRecord' => $record]);
    }

    /** The same source, of a preset that was changed. */
    public function changed(): self
    {
        return clone($this, ['isChanged' => true]);
    }

    /**
     * The source of a preset whose config becomes another.
     *
     * @param string $fingerprint Of the config before.
     * @param array<array-key, mixed> $after
     */
    public function after(string $fingerprint, array $after): self
    {
        return $this->isChanged || $fingerprint === self::fingerprint($after) ? $this : $this->changed();
    }

    /**
     * What tells two configs apart. The ids of rules and styles do not, because a save makes them, and a
     * whole number is the same with and without a fraction, because a browser writes it without.
     *
     * @param array<array-key, mixed> $config
     */
    public static function fingerprint(array $config): string
    {
        return hash('sha256', Json::encodeDisplayValue(self::comparable($config)) ?? '');
    }

    /** The stored text, with what a copy of a template was saved with, which only the stored text holds. */
    public function json(): string
    {
        return Json::encodeValue($this->toArray() + ($this->templateRecord === null ? [] : [TemplateRecord::KEY => $this->templateRecord->toArray()])) ?? '';
    }

    /** @return array{id: string, author: string, license: string, number: int, changed: bool, description: string, category: string, words: string, origin: string} */
    public function toArray(): array
    {
        return $this->said() + [self::ORIGIN => $this->origin->value];
    }

    /**
     * All of it but who said it, as a builder carries it to a save.
     *
     * @return SourceArray
     */
    public function said(): array
    {
        return $this->head() + ['description' => $this->description, 'category' => $this->categoryName, 'words' => $this->words];
    }

    /**
     * What a file holds as its source, which is not who said it, with the link to the preset's page.
     *
     * @return array{id: string, author: string, license: string, number: int, changed: bool, link?: string}
     */
    public function forFile(): array
    {
        return $this->id === '' ? $this->head() : $this->head() + ['link' => 'https://presets.tabularr.com/p/' . $this->id];
    }

    /**
     * The words a file holds beside its source, without the empty ones.
     *
     * @return SourceWords
     */
    public function wordsForFile(): array
    {
        return array_filter(['description' => $this->description, 'category' => $this->categoryName, 'words' => $this->words], static fn(string $word): bool => $word !== '');
    }

    /** @return array{id: string, author: string, license: string, number: int, changed: bool} */
    private function head(): array
    {
        return ['id' => $this->id, 'author' => $this->author, 'license' => $this->license, 'number' => $this->number, self::CHANGED => $this->isChanged];
    }

    /**
     * @param array<array-key, mixed> $config
     * @return array<array-key, mixed>
     */
    private static function comparable(array $config): array
    {
        unset($config['id']);
        if (!array_is_list($config)) {
            ksort($config);
        }

        return array_map(static fn(mixed $part): mixed => match (true) {
            is_array($part)                                                        => self::comparable($part),
            is_float($part) && floor($part) === $part && abs($part) < PHP_INT_MAX => (int) $part,
            default                                                                => $part,
        }, $config);
    }

    private static function text(mixed $text, int $length): string
    {
        if (!is_string($text)) {
            return '';
        }

        return VisibleText::withoutStackedMarks(VisibleText::clean(mb_substr(mb_scrub(mb_strcut($text, 0, $length * 16, '8bit'), 'UTF-8'), 0, $length, 'UTF-8')));
    }
}
