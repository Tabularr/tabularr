<?php

declare(strict_types=1);

namespace PresetSite\Host;

/**
 * The two switches the operator turns by making an empty file beside the config, and back by deleting it.
 */
final readonly class Switches
{
    /** Nothing is written to the database, and everything can still be read. */
    public const string READ_ONLY_FILE = HostConfig::FOLDER . '/READ-ONLY';

    /** Nobody is signed in, and nobody can sign in. */
    public const string NO_SIGN_IN_FILE = HostConfig::FOLDER . '/NO-SIGN-IN';

    public function __construct(
        public bool $readOnly = false,
        public bool $noSignIn = false,
    ) {}

    public static function load(string $root): self
    {
        return new self(is_file($root . '/' . self::READ_ONLY_FILE), is_file($root . '/' . self::NO_SIGN_IN_FILE));
    }
}
