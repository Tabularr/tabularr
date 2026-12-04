<?php

declare(strict_types=1);

namespace Tests\Support\Web;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Web\Setup\SetupTriggers;

/**
 * A save of Setup's triggers with each app's step run at once in the test's own process, where the
 * app writes it in a background job of its own, so a test reads the save as the step shows it once
 * every job ended.
 */
trait SavesSetupTriggersNow
{
    /**
     * The lines of the save and of each app, or the first app's failure.
     *
     * @param array<string, string> $addresses
     * @param list<string> $checked
     * @param list<string> $set
     * @param list<string> $replace
     * @return Result<list<string>>
     */
    private function saveNow(string $appAddress, array $addresses, array $checked, array $set = [], array $replace = []): Result
    {
        $triggers = $this->service(SetupTriggers::class);
        $saved = $triggers->save($appAddress, $addresses, $checked, $set, $replace);
        if ($saved->isFailure()) {
            return $saved;
        }
        ['lines' => $lines, 'jobs' => $jobs] = $saved->getValue();
        foreach ($jobs as $job) {
            $one = $triggers->setUpApp($job->connectionId, $job->address, $job->replace);
            if ($one->isFailure()) {
                return $one;
            }
            if ($one->getValue() !== '') {
                $lines[] = $one->getValue();
            }
        }

        return Result::successWithArray($lines, implode(' ', $lines), LogLevel::Info);
    }
}
