<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

use App\Web\Http\Response;

/**
 * Fixture for ErrorPayloadMustBeLoggedRule.
 *
 * Methods whose name starts with "swallowed" are expected to be flagged.
 * Methods whose name starts with "logged" are expected to pass.
 */

final class ErrorPayloadMustBeLoggedFixture
{
    private object $logger;

    //  Flagged: no log call at all 

    public function swallowedApiResponderError(): Response
    {
        return \App\Web\Http\ApiResponder::error('Something went wrong', 500);
    }

    public function swallowedResponseJsonError(): Response
    {
        return Response::json(['ok' => false, 'error' => 'Not found'], 404);
    }

    //  Flagged: log call exists but appears AFTER the error payload 

    public function swallowedLogAfterError(int $id): Response
    {
        if ($id < 1) {
            return \App\Web\Http\ApiResponder::error('Invalid id', 400);
        }

        $this->logger->info('Processing id=' . $id);
        return \App\Web\Http\ApiResponder::ok();
    }

    //  Accepted: log call before the error payload 

    public function loggedWithWarningBefore(): Response
    {
        $this->logger->warning('Something went wrong');
        return \App\Web\Http\ApiResponder::error('Something went wrong', 500);
    }

    public function loggedWithInfoBefore(int $id): Response
    {
        $this->logger->info('Processing id=' . $id);

        if ($id < 1) {
            return \App\Web\Http\ApiResponder::error('Invalid id', 400);
        }

        return \App\Web\Http\ApiResponder::ok();
    }

    public function loggedWithDebugBefore(): Response
    {
        $this->logger->debug('Entering method');

        return Response::json(['ok' => false, 'error' => 'Resource not found'], 404);
    }

    //  Accepted: ApiResponder::ok() has 'error' => null. NOT flagged 

    public function loggedOkIsNotError(): Response
    {
        $this->logger->info('ok path');
        return \App\Web\Http\ApiResponder::ok(['status' => 'done']);
    }

    //  Accepted: no error in payload 

    public function loggedPlainJson(): Response
    {
        return Response::json(['ok' => true, 'data' => ['x' => 1]]);
    }
}

/**
 * ENTRY POINT: a file-scope closure, no enclosing class. The shape of
 * web/index.php's catastrophic-failure branch. Not flagged: that branch runs when
 * the container could not be built, so the injected logger this rule looks for
 * cannot exist, and it reports through BootError before sending its 500.
 */
$entryPointErrorResponse = static function (): Response {
    return Response::json(['ok' => false, 'error' => 'Internal server error'], 500);
};
