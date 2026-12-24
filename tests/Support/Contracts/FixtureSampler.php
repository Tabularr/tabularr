<?php

declare(strict_types=1);

namespace Tests\Support\Contracts;

/**
 * Cuts a recorded payload down to a committable sample.
 *
 * A live `GET /api/v3/series` is thousands of records and a Plex section page is a megabyte. Neither
 * belongs in the repository, and neither says anything the first few records do not. Lists are
 * truncated to {@see $maxListItems} and long free text to {@see $maxStringLength} characters.
 *
 * Object keys are never trimmed. A recording carries every field the server sends, including the
 * ones this app does not read yet, which is how a parser change that drops a field, or a product
 * upgrade that stops sending one, becomes visible. Dropping unread keys would shrink the file
 * and delete the evidence.
 *
 * Every cut list is reported as `JSON pointer => original element count`, and the count is
 * committed with the fixture. Pagination needs it. A Plex page recorded with
 * `X-Plex-Container-Size=50` and trimmed to 3 items otherwise looks like a three-item page, and
 * a test asserting the walk's arithmetic would be asserting the sampler's arithmetic instead.
 * With the report, the test can say the page held 50 of `totalSize` 812.
 */
final class FixtureSampler
{
    /**
     * @param int      $maxListItems       how many elements of a top-level list survive
     * @param int      $maxStringLength    how long a string may be before it is cut
     * @param int|null $maxNestedListItems how many elements of a list inside a list survive,
     *                                     where null keeps them the same
     */
    public function __construct(
        private readonly int $maxListItems = 3,
        private readonly int $maxStringLength = 400,
        private readonly ?int $maxNestedListItems = null,
    ) {}

    /**
     * Samples a decoded payload, returning the trimmed value alongside the original
     * length of every list it cut.
     */
    public function sample(mixed $value): SampledBody
    {
        /** @var array<string, int> $trimmed */
        $trimmed = [];
        $sampled = $this->walk($value, '', $trimmed, false);

        return new SampledBody($sampled, $trimmed);
    }

    /**
     * @param array<string, int> $trimmed
     * @param bool               $insideList whether this node sits inside a list already
     */
    private function walk(mixed $value, string $pointer, array &$trimmed, bool $insideList): mixed
    {
        if (is_string($value)) {
            return mb_strlen($value) > $this->maxStringLength
                ? mb_substr($value, 0, $this->maxStringLength) . '…'
                : $value;
        }

        if (!is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            // A list inside a list gets its own, tighter cap. The pages the `Fields=` contract
            // is measured on need 25 items, so that the server delivering a field is measured
            // rather than drawn. An item's own `Chapters` and `MediaStreams` are not what is
            // being measured, and keeping 25 of each turns one recording into 481 KB of JSON
            // nobody will read.
            $cap = $insideList ? ($this->maxNestedListItems ?? $this->maxListItems) : $this->maxListItems;
            $total = count($value);
            $kept = array_slice($value, 0, $cap);
            if ($total > count($kept)) {
                $trimmed[$pointer === '' ? '/' : $pointer] = $total;
            }
            $out = [];
            foreach ($kept as $index => $entry) {
                $out[] = $this->walk($entry, $pointer . '/' . $index, $trimmed, true);
            }

            return $out;
        }

        $out = [];
        foreach ($value as $key => $entry) {
            $out[$key] = $this->walk($entry, $pointer . '/' . $key, $trimmed, $insideList);
        }

        return $out;
    }
}
