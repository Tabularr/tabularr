<?php

declare(strict_types=1);

namespace App\Tasks\User\Find;

/** Compares season values against their unique most common value. */
final readonly class SeasonValueComparison
{
    public bool $isMixed;
    public ?string $majority;

    /**
     * Whether the comparison left a value out while it still compared others. A season whose
     * every value is the ignored one has nothing to compare, so it leaves nothing out.
     */
    public bool $leftOutAny;

    /** @param list<string> $values */
    public function __construct(array $values, private ?string $ignoredValue = null)
    {
        $included = array_filter($values, fn(string $value): bool => $value !== $this->ignoredValue);
        $counts = array_count_values($included);
        $this->isMixed = count($counts) > 1;
        $this->leftOutAny = $counts !== [] && count($included) < count($values);
        if ($counts === []) {
            $this->majority = null;
            return;
        }

        $highest = max($counts);
        $leaders = array_keys(array_filter($counts, static fn(int $count): bool => $count === $highest));
        $this->majority = count($leaders) === 1 ? (string) $leaders[0] : null;
    }

    /** A tied season matches every included value. */
    public function matches(string $value): bool
    {
        return $this->isMixed && $value !== $this->ignoredValue && $value !== $this->majority;
    }

    /**
     * Whether the run left this value out of the comparison, as an unknown under Ignore Unknown,
     * which it does only while the season has other values to compare.
     */
    public function ignores(string $value): bool
    {
        return $this->leftOutAny && $value === $this->ignoredValue;
    }
}
