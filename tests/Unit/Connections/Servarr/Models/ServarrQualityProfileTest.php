<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Models;

use App\Connections\Servarr\Models\ServarrQualityProfile;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see ServarrQualityProfile::fromApiData()}. The single build path for the
 * *arr quality-profile DTO.
 *
 * The mapping sat in {@see \App\Connections\Servarr\Clients\ServarrQualityProfileClient}
 * as a chain of eleven setter calls, reachable only through an HTTP double; there is no
 * client test, so it had no direct coverage at all. It is asserted here.
 */
final class ServarrQualityProfileTest extends TestCase
{
    /**
     * A Radarr profile payload. The only one of the three products that carries
     * `language` (see ServarrTypeMeta's per-product qualityProfileKeys).
     *
     * @return array<string, mixed>
     */
    private function radarrPayload(): array
    {
        return [
            'name'                  => 'Bluray-1080p',
            'upgradeAllowed'        => true,
            'cutoff'                => 7,
            'items'                 => [
                ['quality' => ['id' => 1, 'name' => 'WEBDL-1080p'], 'allowed' => true],
            ],
            'minFormatScore'        => 100,
            'cutoffFormatScore'     => 200,
            'minUpgradeFormatScore' => 50,
            'formatItems'           => [
                ['format' => 87, 'name' => 'AAC', 'score' => 25],
            ],
            'language'              => ['id' => 1, 'name' => 'English'],
            'id'                    => 3,
        ];
    }

    public function testMapsEveryFieldFromARadarrPayload(): void
    {
        $profile = ServarrQualityProfile::fromApiData($this->radarrPayload());

        self::assertSame('Bluray-1080p', $profile->name);
        self::assertTrue($profile->upgradeAllowed);
        self::assertSame(7, $profile->cutoff);
        self::assertSame(
            [['quality' => ['id' => 1, 'name' => 'WEBDL-1080p'], 'allowed' => true]],
            $profile->items,
        );
        self::assertSame(100, $profile->minFormatScore);
        self::assertSame(200, $profile->cutoffFormatScore);
        self::assertSame(50, $profile->minUpgradeFormatScore);
        self::assertSame([['format' => 87, 'name' => 'AAC', 'score' => 25]], $profile->formatItems);
        self::assertSame(['id' => 1, 'name' => 'English'], $profile->language);
        self::assertSame(3, $profile->id);
    }

    /**
     * Sonarr and Lidarr do not send `language` at all. Their profile key lists omit it,
     * so its absence is the normal case for two of the three products and must not look
     * like a malformed response.
     */
    public function testLanguageIsEmptyForTheProductsThatDoNotSendIt(): void
    {
        $payload = $this->radarrPayload();
        unset($payload['language']);

        self::assertSame([], ServarrQualityProfile::fromApiData($payload)->language);
    }

    public function testAnEmptyPayloadYieldsZeroAndEmptyDefaults(): void
    {
        $profile = ServarrQualityProfile::fromApiData([]);

        self::assertSame('', $profile->name);
        self::assertFalse($profile->upgradeAllowed);
        self::assertSame(0, $profile->cutoff);
        self::assertSame([], $profile->items);
        self::assertSame(0, $profile->minFormatScore);
        self::assertSame(0, $profile->cutoffFormatScore);
        self::assertSame(0, $profile->minUpgradeFormatScore);
        self::assertSame([], $profile->formatItems);
        self::assertSame([], $profile->language);
        self::assertSame(0, $profile->id);
    }

    public function testNumericStringsAreCoercedToInt(): void
    {
        $profile = ServarrQualityProfile::fromApiData([
            'cutoff'                => '7',
            'minFormatScore'        => '100',
            'cutoffFormatScore'     => '200',
            'minUpgradeFormatScore' => '50',
            'id'                    => '3',
        ]);

        self::assertSame(7, $profile->cutoff);
        self::assertSame(100, $profile->minFormatScore);
        self::assertSame(200, $profile->cutoffFormatScore);
        self::assertSame(50, $profile->minUpgradeFormatScore);
        self::assertSame(3, $profile->id);
    }

    /**
     * The scalars go through Cast rather than a bare `(int)` / `(string)`, so a value of
     * the wrong type lands on the default instead of a nonsense coercion. An array cast
     * to string is the literal `"Array"`, and a non-numeric string cast to int is 0
     * whether or not it was ever a number.
     */
    public function testValuesOfTheWrongTypeFallBackToTheDefault(): void
    {
        $profile = ServarrQualityProfile::fromApiData([
            'name'   => ['unexpected' => 'shape'],
            'cutoff' => 'not a number',
            'id'     => null,
        ]);

        self::assertSame('', $profile->name);
        self::assertSame(0, $profile->cutoff);
        self::assertSame(0, $profile->id);
    }

    /**
     * `upgradeAllowed` gates whether FindUpgradableFormatScore does anything at all, and
     * a bare `(bool)` on the string `"false"` is `true`. The exact inversion of what the
     * payload said. Cast reads the word.
     */
    public function testUpgradeAllowedReadsStringBooleans(): void
    {
        foreach ([true, 1, 'true', 'yes', 'on', '1'] as $truthy) {
            $profile = ServarrQualityProfile::fromApiData(['upgradeAllowed' => $truthy]);
            self::assertTrue($profile->upgradeAllowed, var_export($truthy, true) . ' should be true');
        }

        foreach ([false, 0, 'false', 'no', 'off', '0', null] as $falsy) {
            $profile = ServarrQualityProfile::fromApiData(['upgradeAllowed' => $falsy]);
            self::assertFalse($profile->upgradeAllowed, var_export($falsy, true) . ' should be false');
        }
    }

    /**
     * A scalar where an array belongs yields `[]`. The previous `(array)` cast would have
     * wrapped it, `(array)'x'` is `['x']`, handing getFormatScores() a "format item"
     * that the API never sent.
     */
    public function testNonArrayValuesForArrayFieldsYieldAnEmptyArray(): void
    {
        $profile = ServarrQualityProfile::fromApiData([
            'items'       => 'not an array',
            'formatItems' => 42,
            'language'    => 'English',
        ]);

        self::assertSame([], $profile->items);
        self::assertSame([], $profile->formatItems);
        self::assertSame([], $profile->language);
    }

    /**
     * The client rejects an unknown key before it ever reaches the DTO, so a field added
     * by an *arr upgrade is reported there. Should one arrive anyway, it is inert.
     */
    public function testUnknownKeysAreIgnored(): void
    {
        $payload = $this->radarrPayload();
        $payload['someNewArrField'] = 'whatever';

        self::assertSame('Bluray-1080p', ServarrQualityProfile::fromApiData($payload)->name);
    }
}
