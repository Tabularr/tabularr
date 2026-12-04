<?php

declare(strict_types=1);

namespace PresetSite\Accounts;

use PresetSite\Database\Database;
use PresetSite\GitHub\GitHub;
use PresetSite\Host\HostConfig;
use PresetSite\Host\Switches;
use PresetSite\Http\Cookies;
use PresetSite\Http\WebRequest;

/**
 * Signs a person in: sends them to GitHub, and starts a session with what GitHub answers.
 */
final readonly class SignIn
{
    /** The field, and the query string key, of the path a sign-in leads to. */
    public const string TO = 'to';

    /** The paths a sign-in can lead to. */
    private const string PATHS = '~^/(?:account|submit|yours|review(?:/[a-z0-9]{1,15}){0,3}|p/[0-9a-f]{8})$~D';

    /** As long as a path can be that is kept until a sign-in ends. */
    private const int PATH_LENGTH = 40;

    public function __construct(
        private HostConfig $config,
        private Switches $switches,
        private Database $database,
        private GitHub $github,
        private SignInAttempts $attempts,
        private People $people,
        private Sessions $sessions,
        private Limits $limits,
    ) {}

    /** Why nobody can sign in at the moment, or null. */
    public function closed(): ?SignInTrouble
    {
        return match (true) {
            $this->switches->noSignIn => SignInTrouble::Off,
            $this->switches->readOnly => SignInTrouble::ReadOnly,
            default                   => null,
        };
    }

    /** Whether the pages offer the sign-in to everyone. */
    public function isOffered(): bool
    {
        return $this->config->open && $this->closed() === null;
    }

    /** A path of this site a sign-in can lead to: the one asked for, or the account. */
    public static function leadsTo(string $path): string
    {
        return strlen($path) <= self::PATH_LENGTH && preg_match(self::PATHS, $path) === 1 ? $path : '/account';
    }

    /** Starts a sign-in, and answers GitHub's address with the cookie that ties it to this browser. */
    public function start(WebRequest $request): SignInStart|SignInTrouble
    {
        $closed = $this->closed();
        if ($closed !== null) {
            return $closed;
        }
        if (!$request->isForm() || !$request->isFrom($this->config->url)) {
            return SignInTrouble::Elsewhere;
        }
        if (!$this->limits->allowsAddress(Limit::SignIn, $request->address)) {
            return SignInTrouble::TooMany;
        }
        $kept    = Cookies::secret($request, Cookies::SIGN_IN);
        $browser = $kept === '' ? bin2hex(random_bytes(32)) : $kept;
        $state   = $this->attempts->start($browser, self::leadsTo($request->field(self::TO)));

        return new SignInStart(
            $this->github->authorizeUrl($state, SignInAttempts::challenge(SignInAttempts::verifier($browser, $state))),
            Cookies::set(Cookies::SIGN_IN, $browser, SignInAttempts::SECONDS),
        );
    }

    /** Ends a sign-in with GitHub's answer, and answers where the person goes with the cookie of the new session. */
    public function finish(WebRequest $request): SignInEnd|SignInTrouble
    {
        $closed = $this->closed();
        if ($closed !== null) {
            return $closed;
        }
        $browser = Cookies::secret($request, Cookies::SIGN_IN);
        $state   = $request->query('state');
        $leadsTo = $this->attempts->finish($browser, $state);
        if ($leadsTo === null) {
            return SignInTrouble::Expired;
        }
        if ($request->query('error') !== '') {
            return $request->query('error') === 'access_denied' ? SignInTrouble::Denied : SignInTrouble::GitHubRefused;
        }
        $code = $request->query('code');
        if (preg_match('/^[A-Za-z0-9_-]{1,255}$/D', $code) !== 1) {
            return SignInTrouble::Expired;
        }
        $user = $this->github->identify($code, SignInAttempts::verifier($browser, $state));
        if ($user instanceof SignInTrouble) {
            return $user;
        }
        if (!$this->config->open && $user->id !== $this->config->operator) {
            return SignInTrouble::Closed;
        }
        if (!$this->limits->allowsPerson(Limit::SignIn, $user->id)) {
            return SignInTrouble::TooMany;
        }
        $token = $this->database->together(function () use ($user, $request): string {
            $this->people->signedIn($user);
            $this->sessions->end(Cookies::secret($request, Cookies::SESSION));

            return $this->sessions->start($user->id);
        });

        return new SignInEnd(self::leadsTo($leadsTo), Cookies::set(Cookies::SESSION, $token, $this->sessions->secondsFor($user->id)));
    }
}
