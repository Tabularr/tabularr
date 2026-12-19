<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Auth\UserRepository;
use App\Core\AppVersion;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;

/**
 * The state where sign-in is on and no account exists, and the steps that leave it.
 *
 * Nobody can sign in then, because there is no account to sign in to, so {@see AuthGuard}
 * refuses every request rather than letting everyone in. It happens when a config.json that
 * turns sign-in on meets a database that holds no account, such as a config.json copied onto a
 * new install, and the Security page never creates it. The steps are written here once, so the
 * page every browser gets and the line the start writes to the system's log say the same thing.
 */
final class SignInWithoutAccount
{
    /** The guide section that gives the place of config.json and the restart for each install. */
    public const string GUIDE_URL = AppVersion::WEBSITE . '/guides/getting-started/sign-in-and-secure-it#if-you-are-locked-out';

    /**
     * The mark in a step that stands for the Security page of Settings, which the page turns into
     * a link after escaping the step and the log writes as the page's navigation path.
     */
    public const string SECURITY_PAGE = '{security-page}';

    /** The setting the first step changes, and the value it sets, as config.json spells them. */
    public const string SETTING = 'security_authentication_method';
    public const string VALUE = 'none';

    /** The name of the launch latch that keeps the start's log line to one per launch. */
    public const string LAUNCH_LATCH_KEY = 'sign-in-without-account';

    public function __construct(
        private readonly AuthPolicyFactory $authPolicyFactory,
        private readonly UserRepository $userRepository,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * Whether sign-in is on and no account exists.
     *
     * A database that cannot be counted counts as one with no account, as in {@see AuthGuard},
     * because the guard refuses every request in that case too.
     */
    public function holds(): bool
    {
        if (!$this->authPolicyFactory->current()->isEnabled()) {
            return false;
        }
        $count = $this->userRepository->countAll()->log($this->resultHandler, __METHOD__);

        return $count->isFailure() || $count->getValue() < 1;
    }

    /** What is wrong, in one sentence, for the page's lead and for an answer to a script. */
    public static function problem(): string
    {
        return 'Sign-in is turned on in ' . AppVersion::NAME . ', but no account exists, so nobody can sign in.';
    }

    /**
     * The steps that let a person in again, one sentence each, with the setting's name and value
     * as they are written in the file, and {@see SECURITY_PAGE} where the Security page is named.
     *
     * @return list<string>
     */
    public static function steps(): array
    {
        return [
            'On the computer ' . AppVersion::NAME . ' runs on, open ' . AppVersion::NAME . "'s config.json and set " . self::SETTING . ' to ' . self::VALUE . '.',
            'Restart ' . AppVersion::NAME . ', because the change does nothing until the restart.',
            'Open ' . self::SECURITY_PAGE . NameMark::fromStars(', choose how visitors sign in under *Authentication*, set a username and a password, and save.'),
        ];
    }

    /**
     * The problem and its steps as one text, which a script or an HTMX request gets in place of
     * the page.
     */
    public static function instructions(): string
    {
        $text = self::problem();
        foreach (self::steps() as $step) {
            $text .= ' ' . self::plain($step);
        }

        return $text . ' The guide gives the place of config.json for each install: ' . self::GUIDE_URL;
    }

    /**
     * The lines the start writes once per launch, which reach the system journal, the
     * container's log, and the Windows supervisor's log.
     *
     * @param string $configPath The config.json this start read, which only the log names.
     * @return list<string>
     */
    public static function logLines(string $configPath): array
    {
        $lines = [self::problem() . ' Every page says so until these steps are done.'];
        foreach (self::steps() as $index => $step) {
            $lines[] = ($index + 1) . '. ' . self::plain($step);
        }
        $lines[] = 'This start read config.json at ' . $configPath . '. The guide gives the restart for each install: ' . self::GUIDE_URL;

        return $lines;
    }

    /** A step with the Security page written as its navigation path. */
    private static function plain(string $step): string
    {
        return str_replace(self::SECURITY_PAGE, SettingsPath::Security->value, $step);
    }
}
