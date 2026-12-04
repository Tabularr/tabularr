<?php

declare(strict_types=1);

namespace Tests\PHPStan\data\Refused;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Net\AddressRedactor;
use App\Web\Http\ApiResponder;
use App\Web\Http\Response;

/** Fixture for RefusedInputMustLogAtNoticeRule. A method whose name starts with "loud" is flagged. */
final class RefusedInputMustLogAtNoticeFixture
{
    public function __construct(private readonly LoggerInterface $logger) {}

    public function loudDefaultStatus(): Response
    {
        $this->logger->warning('no name');

        return ApiResponder::error('A name is required.');
    }

    public function loudInABranch(bool $taken): Response
    {
        if ($taken) {
            $this->logger->error('taken');

            return Response::json(['ok' => false, 'error' => 'Taken.'], 409);
        }

        return Response::json(['ok' => true]);
    }

    public function loudResult(): mixed
    {
        return Result::invalidArgumentFailure('Empty.', LogLevel::Warning);
    }

    public function quietNotice(): Response
    {
        $this->logger->notice('no name');

        return ApiResponder::error('A name is required.', 422);
    }

    public function quietServerFailure(): Response
    {
        $this->logger->error('the read failed');

        return ApiResponder::error('The list could not be read.', 500);
    }

    public function quietRefusedAccess(): Response
    {
        $this->logger->warning('outside every library');

        return Response::json(['ok' => false], 403);
    }

    public function quietSignInLine(string $ip): Response
    {
        $this->logger->warning(AddressRedactor::FAILED_SIGN_IN_FROM . $ip);

        return Response::json(['ok' => false], 400);
    }

    public function quietResult(): mixed
    {
        return Result::invalidArgumentFailure('Empty.');
    }
}

namespace Tests\PHPStan\data\Background;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;

final class NobodyWaits
{
    public function refusal(): mixed
    {
        return Result::invalidArgumentFailure('The schedule names no path.', LogLevel::Warning);
    }
}
