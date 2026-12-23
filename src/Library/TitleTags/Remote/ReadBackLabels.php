<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Remote;

/**
 * Which of the labels asked for each item's satellite row held when a read-back of them began.
 *
 * A read-back hands its answers on a label or a page of items at a time, and most answers say
 * what the satellite holds already. This record names the rows an answer changes, so an answer
 * reads and writes those rows alone. It also tells a row that another writer changed while the
 * read-back ran, such as a person's change in the title editor, from one the answer corrects.
 *
 * It keeps one bit for each item and each label that any item held, because a library can have tens
 * of thousands of items and hundreds of labels.
 */
final class ReadBackLabels
{
    /** @var array<array-key, int> each item's remote id to its place in the bits */
    private array $places = [];

    /** @var array<array-key, string> each label key to a bit for each place, for the labels an item held */
    private array $held = [];

    /** @var array<array-key, list<string>> each spelling to the keys of the labels it spells */
    private readonly array $keysOfSpelling;

    /** @param array<array-key, array{spellings: array<array-key, true>, label: string}> $labels by label key */
    public function __construct(public readonly int $connectionId, private readonly array $labels)
    {
        $keys = [];
        foreach ($labels as $key => $label) {
            foreach (array_keys($label['spellings']) as $spelling) {
                $keys[$spelling][] = (string) $key;
            }
        }
        $this->keysOfSpelling = $keys;
    }

    /** @param list<string> $current the labels the item's row holds */
    public function add(string $remoteId, array $current): void
    {
        $place = $this->places[$remoteId] ??= count($this->places);
        foreach ($current as $spelling) {
            foreach ($this->keysOfSpelling[$spelling] ?? [] as $key) {
                $bits = str_pad($this->held[$key] ?? '', ($place >> 3) + 1, "\0");
                $bits[$place >> 3] = $bits[$place >> 3] | chr((1 << ($place & 7)) & 0xFF);
                $this->held[$key] = $bits;
            }
        }
    }

    /**
     * The items whose row an answer changes, each with the labels it changes. An item with no row
     * is left out.
     *
     * @param array<array-key, array<array-key, bool>> $holdsByLabel each label key, then each
     *        remote item id to whether the item holds the label
     * @return array<array-key, array<array-key, bool>> each remote item id, then each label key to
     *         whether the item holds the label
     */
    public function changes(array $holdsByLabel): array
    {
        $changes = [];
        foreach ($holdsByLabel as $key => $holds) {
            if (!isset($this->labels[$key])) {
                continue;
            }
            foreach ($holds as $remoteId => $answer) {
                if (isset($this->places[$remoteId]) && $this->held((string) $remoteId, (string) $key) !== $answer) {
                    $changes[$remoteId][$key] = $answer;
                }
            }
        }

        return $changes;
    }

    /**
     * An item's labels after an answer. For a label the item holds, the label is added as the
     * server's catalog spells it, and for one it lacks, every spelling of it goes. A label that was
     * put on or taken off the row since the read-back began stays as that change left it, because
     * the answer may be older than the change.
     *
     * @param list<string> $current the labels the row holds now
     * @param array<array-key, bool> $answers each label key to whether the item holds the label
     * @return list<string>
     */
    public function after(string $remoteId, array $current, array $answers): array
    {
        $next = $current;
        foreach ($answers as $key => $answer) {
            $spellings = $this->labels[$key]['spellings'];
            $carried = array_any($next, static fn(string $value): bool => isset($spellings[$value]));
            if ($carried === $answer || $carried !== $this->held($remoteId, (string) $key)) {
                continue;
            }
            if ($answer) {
                $next[] = $this->labels[$key]['label'];
                continue;
            }
            $next = array_values(array_filter($next, static fn(string $value): bool => !isset($spellings[$value])));
        }

        return $next;
    }

    private function held(string $remoteId, string $key): bool
    {
        $place = $this->places[$remoteId] ?? null;
        $bits = $this->held[$key] ?? '';

        return $place !== null && isset($bits[$place >> 3]) && (ord($bits[$place >> 3]) & (1 << ($place & 7))) !== 0;
    }
}
