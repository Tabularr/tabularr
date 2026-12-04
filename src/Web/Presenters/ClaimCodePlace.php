<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Deployment\ClaimCodeCommand;
use App\Core\Platform\HostPlatform;

/**
 * Where a visitor of the claim page reads the claim code: a sentence, and the command that prints it.
 *
 * Every kind of install has one command, which {@see ClaimCodeCommand} builds, and the sentence
 * says on which computer to run it. A visitor on another computer gets the command only when it
 * names nothing private, because the page answers everyone until the install is claimed and on
 * some installs the file's path names an account.
 */
final readonly class ClaimCodePlace
{
    private function __construct(
        /** The sentence, which says where to run the command or names the file. */
        public string $sentence,
        /** The command that prints the code, or ''. */
        public string $command = '',
    ) {}

    /**
     * The place for an install that runs on the computer itself.
     *
     * @param string $file          The claim file.
     * @param bool   $visitorIsHere Whether the visitor's browser runs on this computer.
     * @param string $home          The home folder the server runs with, which a Mac's path is shortened by.
     * @param string $programData   Windows' folder for program data, or '' on every other system.
     */
    public static function for(string $file, bool $visitorIsHere, HostPlatform $platform, string $home, string $programData): self
    {
        if (!$visitorIsHere && !ClaimCodeCommand::namesNothingPrivate($file, $platform, $home, $programData)) {
            return new self(
                "The code is in the file claim-code.txt in Tabularr's data folder, on the computer Tabularr runs on."
                . ' Open this page in a browser on that computer, and it shows the command that prints the code.',
            );
        }

        return new self(
            match ($platform) {
                HostPlatform::Windows => 'On the computer Tabularr runs on, open PowerShell as an administrator and run this command, which prints the code:',
                HostPlatform::MacOs   => 'On the Mac Tabularr runs on, open Terminal and run this command, which prints the code:',
                default               => 'On the computer Tabularr runs on, open a terminal and run this command, which asks for your password and prints the code:',
            },
            ClaimCodeCommand::forFile($file, $platform, $home),
        );
    }

    /**
     * The command as HTML that keeps every byte a person copies from the page.
     *
     * An HTML parser reads a bare carriage return as a line break, so it is written as a character
     * reference. The page's `.auth-command` keeps line breaks and tabs, which a copy of ordinary
     * text gives as spaces, so a folder whose name holds one still gets a command that works.
     */
    public function commandHtml(): string
    {
        return str_replace("\r", '&#13;', ViewEscape::escape($this->command));
    }

    /**
     * The place for a container, whose file only the computer that runs the container reaches.
     * The command names the file's path inside the container, which is the same on every host.
     */
    public static function forContainer(string $file, bool $podman): self
    {
        return new self(
            'On the computer that runs the container, run this command, which prints the code.'
            . ' If you gave the container another name, put that name in place of ' . ClaimCodeCommand::CONTAINER_NAME . ':',
            ClaimCodeCommand::forContainer($file, $podman),
        );
    }
}
