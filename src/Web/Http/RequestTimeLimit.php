<?php

declare(strict_types=1);

namespace App\Web\Http;

/**
 * Runs one step of a web request that waits on an outside app under a fresh execution time limit.
 *
 * A request that waits on several outside apps in turn, such as Setup's save or the webhook move
 * after a port change, runs each app as a step, so every app gets the whole limit and the request
 * is not ended partway with some apps changed and the rest not. A step starts with the configured
 * limit, or with `$stepSeconds` when the configured limit is shorter, because `$stepSeconds` is the
 * longest the step's own waits can take, each of which has a timeout of its own, and a limit shorter
 * than that would end the request inside an app, with its trigger on a token the app does not hold.
 * The configured limit is put back after the step, whatever happens in it, so the rest of the
 * request runs under it again. A limit of 0, which means none, stays 0.
 *
 * The class is not final so a test can count the steps.
 */
class RequestTimeLimit
{
    /**
     * @template T
     * @param \Closure(): T $step
     * @return T
     */
    public function step(int $stepSeconds, \Closure $step): mixed
    {
        $timeLimit = (int) ini_get('max_execution_time');
        if ($timeLimit <= 0) {
            return $step();
        }
        set_time_limit(max($timeLimit, $stepSeconds));
        try {
            return $step();
        } finally {
            set_time_limit($timeLimit);
        }
    }
}
