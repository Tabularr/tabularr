<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Config\AppSettingsRepository;
use App\Core\Models\Result;
use App\MediaTable\OnlinePresets\OnlinePresets;
use Override;

/**
 * The row of the Online Presets setting. `$answers` are what it says one read after another, and the last
 * stays.
 */
final class OnlinePresetSwitch extends AppSettingsRepository
{
    /** Whether the row cannot be read. */
    public bool $isBroken = false;

    /** @var (\Closure(int): void)|null What happens at each read, with how many there were. */
    public ?\Closure $onRead = null;

    private int $reads = 0;

    /** @param list<bool> $answers An empty list is a row nobody saved. */
    public function __construct(public array $answers = [])
    {
        // No parent constructor: nothing is read from a database.
    }

    /** @return Result<array<mixed>> */
    #[Override]
    public function getByKey(string $key): Result
    {
        if ($this->onRead !== null) {
            ($this->onRead)(++$this->reads);
        }
        if ($this->isBroken) {
            return Result::databaseFailure('The row could not be read.');
        }
        if ($key !== OnlinePresets::SETTING || $this->answers === []) {
            return Result::successWithArray([]);
        }
        $answer = count($this->answers) > 1 ? array_shift($this->answers) : $this->answers[0];

        return Result::successWithArray(['key' => $key, 'value' => $answer, 'value_type' => 'bool']);
    }
}
