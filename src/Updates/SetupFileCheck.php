<?php

declare(strict_types=1);

namespace App\Updates;

use App\Core\AppVersion;
use App\Core\Models\ReaderMessage;
use App\Core\ReleaseFile;

/**
 * Whether a downloaded Windows Setup is the one the signed update feed lists for a version.
 *
 * The tray of a Windows service whose account is not an administrator runs this, through
 * `deploy/windows/check-update-file.php`, before it starts the Setup the service downloaded, because the
 * person's Yes at Windows' prompt gives that file administrator rights and the service's account
 * could have written it. It trusts the keys in the program folder and nothing the service says:
 * the feed must be signed by one of them, list the version on the channel, list a Windows
 * installer with the file's SHA-256, and the version must be newer than the one installed.
 */
final readonly class SetupFileCheck
{
    public function __construct(private UpdateSigningKeys $signingKeys) {}

    /** Null when the file passes, else the reason it does not, as a sentence. */
    public function check(string $file, string $version, string $channel, string $feedDocument, string $installed): ?string
    {
        $opened = new UpdateFeedVerifier($this->signingKeys)->open($feedDocument, []);
        if ($opened->isFailure()) {
            return ReaderMessage::of($opened);
        }
        /** @var SignedFeed $signed */
        $signed = $opened->getValue();
        $parsed = new UpdateManifestParser()->parse($signed->payload);
        if ($parsed->isFailure()) {
            return ReaderMessage::of($parsed);
        }
        /** @var UpdateManifest $manifest */
        $manifest = $parsed->getValue();
        $release = $manifest->forChannel($channel);
        if ($release === null) {
            return "The update feed lists no release on the {$channel} channel, so the installer was not started.";
        }
        if ($release->version !== $version) {
            return "The update feed lists {$release->version} on the {$channel} channel, not {$version}, so the installer was not started.";
        }
        if (!AppVersion::isNewerThan($version, $installed)) {
            return "The update feed lists {$version} on the {$channel} channel, which is not newer than the installed {$installed}, so the installer was not started.";
        }
        $artifact = $release->file(ReleaseFile::Windows);
        if ($artifact === null) {
            return "The update feed lists no Windows installer for {$version}, so the installer was not started.";
        }
        $sha256 = @hash_file('sha256', $file);
        if (!is_string($sha256) || !hash_equals($artifact->sha256, $sha256)) {
            return "The installer is not the one the update feed lists for {$version}, so it was not started.";
        }

        return null;
    }
}
