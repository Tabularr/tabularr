<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Http;

use App\Config\Config;
use App\Connections\Plex\Cover\PlexCastPhotoSource;
use App\Connections\Tmdb\TmdbArtwork;
use App\Connections\Tvdb\TvdbArtwork;
use App\Core\Http\TlsVerificationPolicy;
use App\Core\Utils\Cast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Outbound certificate-validation strictness (Settings → Security).
 *
 * Every ambiguous case must land on "verify": this setting decides whether a forged
 * certificate is accepted, so the safe direction is the default for anything the
 * policy cannot positively identify as relaxable.
 */
final class TlsVerificationPolicyTest extends TestCase
{
    private function policyFor(string $setting): TlsVerificationPolicy
    {
        $config = self::createStub(Config::class);
        $config->method('getSecurityCertificateValidation')->willReturn($setting);

        return new TlsVerificationPolicy($config);
    }

    public function testEnabledVerifiesEverything(): void
    {
        $policy = $this->policyFor('enabled');

        self::assertTrue($policy->shouldVerify('https://plex.example.com'));
        self::assertTrue($policy->shouldVerify('https://192.168.1.4:32400'));
        self::assertTrue($policy->shouldVerify('https://127.0.0.1'));
    }

    public function testDisabledVerifiesNoAddressAUserTypes(): void
    {
        $policy = $this->policyFor('disabled');

        self::assertFalse($policy->shouldVerify('https://plex.example.com'));
        self::assertFalse($policy->shouldVerify('https://192.168.1.4:32400'));
        self::assertFalse($policy->shouldVerify('https://ntfy.home.example/alerts'));
    }

    /** @return iterable<string, array{string}> */
    public static function fixedServiceUrls(): iterable
    {
        yield 'TMDB API' => ['https://api.themoviedb.org/3/movie/550'];
        yield 'TMDB images' => ['https://image.tmdb.org/t/p/w500/poster.jpg'];
        yield 'TheTVDB API' => ['https://api4.thetvdb.com/v4/login'];
        yield 'TheTVDB images' => ['https://artworks.thetvdb.com/banners/poster.jpg'];
        yield 'Plex images' => ['https://metadata-static.plex.tv/people/photo.jpg'];
        yield 'plex.tv' => ['https://plex.tv/api/v2/user'];
        yield 'Discord webhook' => ['https://discord.com/api/webhooks/1/sentinel'];
        yield 'Discord canary webhook' => ['https://canary.discord.com/api/webhooks/1/sentinel'];
        yield 'Discord older webhook' => ['https://discordapp.com/api/webhooks/1/sentinel'];
        yield 'ntfy.sh' => ['https://ntfy.sh/sentinel-topic'];
        yield 'capitals' => ['HTTPS://NTFY.SH/sentinel-topic'];
        yield 'a trailing dot' => ['https://ntfy.sh./sentinel-topic'];
        yield 'a port' => ['https://discord.com:443/api/webhooks/1/sentinel'];
        yield 'a percent-encoded dot' => ['https://discord%2Ecom/api/webhooks/1/sentinel'];
        yield 'a percent-encoded letter' => ['https://ntf%79.sh/sentinel-topic'];
        yield 'fullwidth letters' => ["https://\u{FF44}\u{FF49}scord.com/api/webhooks/1/sentinel"];
        yield 'an ideographic full stop' => ["https://ntfy\u{3002}sh/sentinel-topic"];
    }

    #[DataProvider('fixedServiceUrls')]
    public function testAFixedInternetServiceIsVerifiedAtEveryLevel(string $url): void
    {
        foreach (['enabled', 'disabled_for_local_addresses', 'disabled'] as $setting) {
            self::assertTrue($this->policyFor($setting)->shouldVerify($url), $setting);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function lookalikeUrls(): iterable
    {
        yield 'a longer name' => ['https://myntfy.sh/topic'];
        yield 'the name as a subdomain' => ['https://discord.com.attacker.example/api/webhooks/1/x'];
        yield 'the name in the user part' => ['https://ntfy.sh@192.168.1.4/topic'];
        yield 'the name in the path' => ['https://192.168.1.4/ntfy.sh/topic'];
        yield 'an encoded longer name' => ['https://myntfy%2Esh/topic'];
        yield 'an encoded user part' => ['https://ntfy.sh%40192.168.1.4/topic'];
        yield 'a Cyrillic letter in the name' => ["https://ntfy.\u{0455}h/topic"];
    }

    #[DataProvider('lookalikeUrls')]
    public function testANameThatOnlyLooksLikeAFixedServiceFollowsTheSetting(string $url): void
    {
        self::assertFalse($this->policyFor('disabled')->shouldVerify($url));
    }

    public function testEveryFixedArtworkHostInTheCodeIsAlwaysVerified(): void
    {
        $plexHost = new \ReflectionClassConstant(PlexCastPhotoSource::class, 'IMAGE_HOST');
        $hosts = [
            (string) parse_url(TmdbArtwork::IMAGE_BASE_URL, PHP_URL_HOST),
            (string) parse_url(TvdbArtwork::IMAGE_BASE_URL, PHP_URL_HOST),
            Cast::toString($plexHost->getValue()),
        ];

        foreach ($hosts as $host) {
            self::assertNotSame('', $host);
            self::assertTrue(TlsVerificationPolicy::isAlwaysVerified($host), $host);
        }
    }

    public function testDisabledForLocalRelaxesOnlyPrivateLiteralIps(): void
    {
        $policy = $this->policyFor('disabled_for_local_addresses');

        self::assertFalse($policy->shouldVerify('https://192.168.1.4:32400'));
        self::assertFalse($policy->shouldVerify('https://10.0.0.5/api'));
        self::assertFalse($policy->shouldVerify('https://127.0.0.1:8686'));
        self::assertTrue($policy->shouldVerify('https://8.8.8.8'));
        self::assertTrue($policy->shouldVerify('https://api.themoviedb.org/3/movie'));
    }

    /**
     * A hostname is never treated as local, even one that would resolve to a private
     * address. Resolving it would add a DNS lookup per request and. Worse. Let a
     * name that points inside today point anywhere tomorrow, which is DNS rebinding
     * with the certificate check switched off.
     */
    public function testHostnamesAreNeverTreatedAsLocal(): void
    {
        $policy = $this->policyFor('disabled_for_local_addresses');

        self::assertTrue($policy->shouldVerify('https://localhost:32400'));
        self::assertTrue($policy->shouldVerify('https://media-server.example.com'));
        self::assertTrue($policy->shouldVerify('https://nas.local'));
    }

    /** An unrecognized setting value must not quietly disable verification. */
    public function testAnUnknownSettingFallsBackToVerifying(): void
    {
        foreach (['', 'off', 'no', 'true', 'typo'] as $value) {
            self::assertTrue(
                $this->policyFor($value)->shouldVerify('https://192.168.1.4'),
                sprintf('Setting "%s" must fall back to verifying.', $value),
            );
        }
    }

    public function testAnUnparseableUrlIsVerified(): void
    {
        $policy = $this->policyFor('disabled_for_local_addresses');

        self::assertTrue($policy->shouldVerify(''));
        self::assertTrue($policy->shouldVerify('not a url'));
        self::assertTrue($policy->shouldVerify('https://'));
    }

    public function testTheSettingIsCaseAndWhitespaceInsensitive(): void
    {
        self::assertFalse($this->policyFor('  DISABLED  ')->shouldVerify('https://example.com'));
        self::assertFalse($this->policyFor('Disabled_For_Local_Addresses')->shouldVerify('https://10.0.0.1'));
    }
}
