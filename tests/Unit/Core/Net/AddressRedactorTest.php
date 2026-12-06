<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Net;

use App\Core\Net\AddressRedactor;
use App\Core\Net\AddressStandIns;
use App\Core\Net\HostLabels;
use App\Core\Net\HostLabelSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AddressRedactorTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function redactionProvider(): array
    {
        return [
            'public ipv4 is masked'            => ['Sign-in succeeded for "owner" from 203.0.113.9.', 'Sign-in succeeded for "owner" from 203.*.*.9.'],
            'public ipv4 with a port'          => ['dial 8.8.8.8:53 failed', 'dial 8.*.*.8:53 failed'],
            'private ipv4 stays'               => ['GET http://192.168.1.4:8686/api', 'GET http://192.168.1.4:8686/api'],
            'loopback ipv4 stays'              => ['bound 127.0.0.1:8811', 'bound 127.0.0.1:8811'],
            'cgnat ipv4 is masked'             => ['peer 100.64.12.7', 'peer 100.*.*.7'],
            'public ipv6 is masked'            => ['Signed in from 2a02:1810:4d02:8f00:1c3:5ff:fe12:9a1.', 'Signed in from 2a02:*:*:9a1.'],
            'local ipv6 stays'                 => ['peers ::1 fe80::1 fd12:3456::7', 'peers ::1 fe80::1 fd12:3456::7'],
            'a time is not ipv6'               => ['at 11:35:17.882 -07:00', 'at 11:35:17.882 -07:00'],
            'a static call is not ipv6'        => ['in App\\Foo::bar()', 'in App\\Foo::bar()'],
            'a mac address is not ipv6'        => ['mac aa:bb:cc:dd:ee:ff', 'mac aa:bb:cc:dd:ee:ff'],
            'a version is not an address'      => ['app 0.1.0.1845-beta, Sonarr 4.0.15.2941', 'app 0.1.0.1845-beta, Sonarr 4.0.15.2941'],
            'a file name is not an address'    => ['file 1.2.3.4.mkv', 'file 1.2.3.4.mkv'],
            'public host in a url'             => ['GET http://nas.owner-family.net:9000/x', 'GET http://[host]:9000/x'],
            'user info stays before the host'  => ['https://operator:[redacted]@media.owner-family.net/api', 'https://operator:[redacted]@[host]/api'],
            'json escaped url'                 => ['{"url":"http:\\/\\/media.owner-family.net:7878\\/api"}', '{"url":"http:\\/\\/[host]:7878\\/api"}'],
            'service domain stays'             => ['GET https://api.github.com/repos and https://image.tmdb.org/t/p', 'GET https://api.github.com/repos and https://image.tmdb.org/t/p'],
            "tabularr's own site stays"        => ['See https://tabularr.com/guides/x and https://presets.tabularr.com/p/1', 'See https://tabularr.com/guides/x and https://presets.tabularr.com/p/1'],
            'local suffix stays'               => ['GET http://nas.local:9000/ and http://box.home.arpa/', 'GET http://nas.local:9000/ and http://box.home.arpa/'],
            'single label host stays'          => ['GET http://media-server:32400/', 'GET http://media-server:32400/'],
            'public plex.direct'               => ['https://203-0-113-9.0123456789abcdef0123456789abcdef.plex.direct:32400/library', 'https://203-*-*-9.[id].plex.direct:32400/library'],
            'private plex.direct keeps the ip' => ['https://192-168-1-4.0123456789abcdef0123456789abcdef.plex.direct:32400/', 'https://192-168-1-4.[id].plex.direct:32400/'],
            'unc server'                       => ['open \\\\files.owner-family.net\\media\\Movies', 'open \\\\[host]\\media\\Movies'],
            'json escaped unc server'          => ['"\\\\\\\\files.owner-family.net\\\\media"', '"\\\\\\\\[host]\\\\media"'],
            'long path unc server'             => ['//./UNC/files.owner-family.net/media/x', '//./UNC/[host]/media/x'],
            'single label unc server stays'    => ['open \\\\nas\\media', 'open \\\\nas\\media'],
            'windows home folder'              => ['C:\\Users\\John Smith\\Videos\\a.mkv', 'C:\\Users\\[user]\\Videos\\a.mkv'],
            'windows home folder, json'        => ['"C:\\\\Users\\\\owner\\\\x"', '"C:\\\\Users\\\\[user]\\\\x"'],
            'windows home, forward slashes'    => ['C:/Users/owner/AppData', 'C:/Users/[user]/AppData'],
            'windows public folder stays'      => ['C:\\Users\\Public\\x and C:/Users/Public/x', 'C:\\Users\\Public\\x and C:/Users/Public/x'],
            'unix home folder'                 => ['Opened /home/media/scripts', 'Opened /home/[user]/scripts'],
            'mac home folder at the end'       => ['cwd /Users/owner', 'cwd /Users/[user]'],
            'mac shared folder stays'          => ['cwd /Users/Shared/x', 'cwd /Users/Shared/x'],
            'a failed sign-in keeps the ip'    => [AddressRedactor::FAILED_SIGN_IN_FROM . '203.0.113.9 for "owner".', 'Sign-in failed from 203.0.113.9 for "owner".'],
            'a lockout keeps the ip'           => [AddressRedactor::SIGN_IN_LOCKED_FOR . '2a02:1810:4d02:8f00::9 after 5 failed sign-in attempts', 'Sign-in locked for 2a02:1810:4d02:8f00::9 after 5 failed sign-in attempts'],
            'a refused token keeps the ip'     => [AddressRedactor::API_TOKEN_REFUSED_FROM . '203.0.113.9: 401 unauthorized', 'API token refused from 203.0.113.9: 401 unauthorized'],
            'a refusal reason keeps the ip' => [AddressRedactor::API_TOKEN_REFUSED_FROM . '203.0.113.9: 401 unauthorized for GET /hooks/stats: the API token is invalid, revoked or expired.', 'API token refused from 203.0.113.9: 401 unauthorized for GET /hooks/stats: the API token is invalid, revoked or expired.'],
            'a Bazarr hint keeps IPv6' => [AddressRedactor::API_TOKEN_REFUSED_FROM . "2a02:1810:4d02:8f00::9: 401 unauthorized for GET /hooks/stats: no API token was sent. Save Bazarr's webhook settings before pressing Test.", "API token refused from 2a02:1810:4d02:8f00::9: 401 unauthorized for GET /hooks/stats: no API token was sent. Save Bazarr's webhook settings before pressing Test."],
            'only the phrase address is kept'  => ['Sign-in failed from 203.0.113.9 via 8.8.4.4', 'Sign-in failed from 203.0.113.9 via 8.*.*.4'],
            'a host cURL could not resolve'    => ['Could not resolve host: media.owner-family.net', 'Could not resolve host: [host]'],
            'a host cURL could not reach'      => ['Failed to connect to media.owner-family.net port 8989 after 2 ms', 'Failed to connect to [host] port 8989 after 2 ms'],
            'a host a certificate lacks'       => ["no alternative certificate subject name matches target host name 'media.owner-family.net'", "no alternative certificate subject name matches target host name '[host]'"],
            'a refused visit names no host'    => ['Refused a visit under the host name media.owner-family.net, which', 'Refused a visit under the host name [host], which'],
            'a local host name stays'          => ['Could not resolve host: nas.local', 'Could not resolve host: nas.local'],
            'a service host stays'             => ['Failed to connect to api.github.com port 443', 'Failed to connect to api.github.com port 443'],
            'a private address stays after it' => ['Failed to connect to 192.168.1.4 port 8989', 'Failed to connect to 192.168.1.4 port 8989'],
            'a file name is not a host'        => ['Could not read the.movie.2019.mkv', 'Could not read the.movie.2019.mkv'],
            'a Synology home folder'           => ['/volume1/homes/jsmith/Movies and /var/services/homes/jsmith/x', '/volume1/homes/[user]/Movies and /var/services/homes/[user]/x'],
            'a QNAP home folder'               => ['/share/homes/jsmith/x', '/share/homes/[user]/x'],
            'other Unix home folders'          => ['/export/home/jsmith/x and /usr/home/jsmith/x', '/export/home/[user]/x and /usr/home/[user]/x'],
            'a Windows home seen from WSL'     => ['/mnt/c/Users/jsmith/x', '/mnt/c/Users/[user]/x'],
            'an old Windows home folder'       => ['C:\\Documents and Settings\\jsmith\\x', 'C:\\Documents and Settings\\[user]\\x'],
            'a homes share'                    => ['\\\\nas\\homes\\jsmith\\x and //nas/homes/jsmith/x', '\\\\nas\\homes\\[user]\\x and //nas/homes/[user]/x'],
            'a share in a long path prefix'    => ['//./UNC/nas/homes/jsmith/x and smb://nas/homes/jsmith/x', '//./UNC/nas/homes/[user]/x and smb://nas/homes/[user]/x'],
            'an immutable system home folder'  => ['/var/home/jsmith/x and /mnt/user/homes/jsmith/x', '/var/home/[user]/x and /mnt/user/homes/[user]/x'],
            'a host in other client errors'    => ['in connection to media.owner-family.net:443, getaddrinfo for media.owner-family.net failed', 'in connection to [host]:443, getaddrinfo for [host] failed'],
            'a folder named home stays'        => ['/media/home/Movies/a.mkv', '/media/home/Movies/a.mkv'],
            'empty text'                       => ['', ''],
        ];
    }

    #[DataProvider('redactionProvider')]
    public function testRedaction(string $text, string $expected): void
    {
        self::assertSame($expected, AddressRedactor::redactWith($text));
    }

    /** Exports redact lines the logger already redacted, so a second pass must change nothing. */
    #[DataProvider('redactionProvider')]
    public function testRedactingTwiceChangesNothing(string $text, string $expected): void
    {
        self::assertSame($expected, AddressRedactor::redactWith($expected));

        $once = AddressRedactor::redactWith($text, $this->homeLabels());

        self::assertSame($once, AddressRedactor::redactWith($once, $this->homeLabels()));
    }

    /** Three services on one public host each read as their own name when the port says which. */
    public function testAConnectionHostReadsAsTheConnectionThatOwnsThePort(): void
    {
        $redactor = new AddressRedactor($this->source($this->homeLabels()));

        self::assertSame(
            'GET http://[Sonarr]:8989/api/v3/system/status',
            $redactor->redact('GET http://media-server.owner-family.net:8989/api/v3/system/status'),
        );
        self::assertSame(
            'GET https://[Plex]:32400/library/metadata/1688474/banner',
            $redactor->redact('GET https://media-server.owner-family.net:32400/library/metadata/1688474/banner'),
        );
    }

    public function testAConnectionHostWithoutAPortNamesEveryConnectionOnIt(): void
    {
        $redactor = new AddressRedactor($this->source($this->homeLabels()));

        self::assertSame(
            'Could not resolve host: [Sonarr/Radarr/Plex]',
            $redactor->redact('Could not resolve host: Media-Server.owner-family.net'),
        );
        self::assertSame(
            'Failed to connect to [Sonarr/Radarr/Plex]:9999',
            $redactor->redact('Failed to connect to media-server.owner-family.net:9999'),
        );
    }

    public function testAPublicIpConnectionReadsAsItsName(): void
    {
        $labels = HostLabels::fromEntries([['host' => '203.0.113.45', 'port' => 7878, 'name' => 'Radarr']]);

        self::assertSame('GET http://[Radarr]:7878/api', AddressRedactor::redactWith('GET http://203.0.113.45:7878/api', $labels));
    }

    /** A private connection host is readable already and identifies nobody, so it is not renamed. */
    public function testAPrivateConnectionHostIsNotRenamed(): void
    {
        $labels = HostLabels::fromEntries([
            ['host' => '192.168.1.4', 'port' => 8686, 'name' => 'Lidarr'],
            ['host' => 'nas.local', 'port' => 8989, 'name' => 'Sonarr'],
        ]);

        self::assertSame('', $labels->pattern());
        self::assertSame('http://192.168.1.4:8686/ http://nas.local:8989/', AddressRedactor::redactWith('http://192.168.1.4:8686/ http://nas.local:8989/', $labels));
    }

    /** A name holding brackets or a slash would read as two labels or break idempotence. */
    public function testAConnectionNameIsReducedToPlainText(): void
    {
        $labels = HostLabels::fromEntries([['host' => 'media.owner-family.net', 'port' => 0, 'name' => " [4K]/Sonarr\n"]]);

        self::assertSame('at [4K Sonarr]', AddressRedactor::redactWith('at media.owner-family.net', $labels));
    }

    /** A longer host that merely ends with a listed one is not part of it. */
    public function testAHostThatContainsAListedHostIsNotRenamedAsIt(): void
    {
        $labels = HostLabels::fromEntries([['host' => 'owner-family.net', 'port' => 0, 'name' => 'Sonarr']]);

        self::assertSame(
            'http://[host]/ and [Sonarr]',
            AddressRedactor::redactWith('http://cdn.owner-family.net/ and owner-family.net', $labels),
        );
    }

    /** @return HostLabels Sonarr, Radarr and Plex on one public host, the shape of a typical install. */
    private function homeLabels(): HostLabels
    {
        return HostLabels::fromEntries([
            ['host' => 'media-server.owner-family.net', 'port' => 8989, 'name' => 'Sonarr'],
            ['host' => 'media-server.owner-family.net', 'port' => 7878, 'name' => 'Radarr'],
            ['host' => 'media-server.owner-family.net', 'port' => 32400, 'name' => 'Plex'],
        ]);
    }

    private function source(HostLabels $labels): HostLabelSource
    {
        $source = self::createStub(HostLabelSource::class);
        $source->method('hostLabels')->willReturn($labels);

        return $source;
    }


    /** A file that leaves the machine holds no refused caller's address, and the same one reads the same. */
    public function testASharedFileShowsAStandInForEachRefusedCaller(): void
    {
        $redactor = new AddressRedactor();
        $standIns = new AddressStandIns();
        $shared = static fn(string $text): string => $redactor->redactForSharing($text, $standIns);

        self::assertSame('Sign-in failed from [address 1] for "admin".', $shared('Sign-in failed from 198.51.100.77 for "admin".'));
        self::assertSame('API token refused from [address 2]: 401', $shared('API token refused from 2a02:1234::9a1: 401'));
        self::assertSame('Sign-in locked for [address 1] after 5', $shared('Sign-in locked for 198.51.100.77 after 5'));
        self::assertSame('{"message":"Sign-in failed from [address 1]."}', $shared('{"message":"Sign-in failed from 198.51.100.77."}'));
        self::assertSame('Sign-in failed from 192.168.1.10. Sign-in failed from ::1.', $shared('Sign-in failed from 192.168.1.10. Sign-in failed from ::1.'));
        self::assertSame('Signed in from 203.*.*.9', $shared('Signed in from 203.0.113.9'));
        self::assertSame('Sign-in failed from [address 1].', $shared($shared('Sign-in failed from 198.51.100.77.')), 'A second pass changes nothing.');
        self::assertSame('Sign-in failed from 198.51.100.77.', $redactor->redact('Sign-in failed from 198.51.100.77.'), 'The log keeps it for fail2ban.');
    }

    /** @return iterable<string, array{string, string}> */
    public static function hosts(): iterable
    {
        yield 'a public name' => ['media.owner-family.net', '[host]'];
        yield 'a public name and a port' => ['media.owner-family.net:8443', '[host]:8443'];
        yield 'a public address and a port' => ['198.51.100.77:8443', '198.*.*.77:8443'];
        yield 'an NFS server' => ['nas.owner-family.net:/export/media', '[host]:/export/media'];
        yield 'a Windows share' => ['//nas.owner-family.net/media', '//[host]/media'];
        yield 'an SSH server' => ['owner@nas.owner-family.net:/media', 'owner@[host]:/media'];
        yield 'a local name' => ['nas.local:/export', 'nas.local:/export'];
        yield 'a single label' => ['media-server', 'media-server'];
        yield 'a private address' => ['192.168.1.4:/export', '192.168.1.4:/export'];
        yield 'a disk' => ['/dev/sda1', '/dev/sda1'];
        yield 'a dataset' => ['tank/media', 'tank/media'];
    }

    #[DataProvider('hosts')]
    public function testAValueThatIsAHostReadsAsOne(string $value, string $shown): void
    {
        self::assertSame($shown, AddressRedactor::redactHost($value));
        self::assertSame($shown, AddressRedactor::redactHost($shown));
    }

    /** A sentence's colon after an IPv6 address is not part of it, and neither is a double one before a port. */
    public function testAnIpv6AddressBeforeAColonIsMasked(): void
    {
        self::assertSame('Timed out at 2a02:*:*:9a1: no answer', AddressRedactor::redactWith('Timed out at 2a02:1234::9a1: no answer'));
        self::assertSame('Timed out at 2a02:*:*:: no answer', AddressRedactor::redactWith('Timed out at 2a02:1234::: no answer'));
        self::assertSame('http://[2a02:*:*:9a1]:8443/', AddressRedactor::redactWith('http://[2a02:1234::9a1]:8443/'));
        self::assertSame('at 12:30:45: started', AddressRedactor::redactWith('at 12:30:45: started'));
    }

    /** The relay warning names the host a visit asked for, which a notification keeps. */
    public function testTheRelayWarningsHostIsRedacted(): void
    {
        self::assertSame(
            'A visit from this computer itself asked for [host]:8443, which is not',
            AddressRedactor::redactWith('A visit from this computer itself asked for media.owner-family.net:8443, which is not'),
        );
    }
}
