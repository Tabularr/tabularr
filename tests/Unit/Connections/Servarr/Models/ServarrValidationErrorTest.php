<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Models;

use App\Connections\Servarr\Models\ServarrValidationError;
use PHPUnit\Framework\TestCase;

/** The two `400` shapes Sonarr and Radarr answered in the lab. */
final class ServarrValidationErrorTest extends TestCase
{
    public function testARuleFailureListNamesTheFieldInCamelCaseWithTheAppsMessage(): void
    {
        $errors = ServarrValidationError::listFromBody((string) json_encode([[
            'propertyName' => 'QualityProfileId',
            'errorMessage' => 'Quality Profile does not exist',
            'attemptedValue' => 99999,
            'severity' => 'error',
            'errorCode' => 'QualityProfileExistsValidator',
        ]]));

        self::assertEquals([new ServarrValidationError('qualityProfileId', 'Quality Profile does not exist')], $errors);
    }

    public function testAProblemDetailsBodyNamesEachPathWithoutTheDotNetMessage(): void
    {
        $errors = ServarrValidationError::listFromBody((string) json_encode([
            'type' => 'https://tools.ietf.org/html/rfc9110#section-15.5.1',
            'title' => 'One or more validation errors occurred.',
            'status' => 400,
            'errors' => ['$.minimumAvailability' => ['The JSON value could not be converted to NzbDrone.Core.Movies.MovieStatusType.']],
        ]));

        self::assertEquals([new ServarrValidationError('minimumAvailability', ServarrValidationError::UNCONVERTIBLE_MESSAGE)], $errors);
    }

    public function testABodyOfNeitherShapeNamesNothing(): void
    {
        self::assertSame([], ServarrValidationError::listFromBody('Bad Request'));
        self::assertSame([], ServarrValidationError::listFromBody('{"message":"Invalid"}'));
        self::assertSame([], ServarrValidationError::listFromBody('[{"propertyName":"Path"}]'));
    }
}
