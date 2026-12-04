<?php

declare(strict_types=1);

namespace App\Core\Utils;

/**
 * What a Windows drive letter actually stands for, as the registry records it.
 *
 * {@see DriveLetterResolver} produces it and {@see PathReachability} reads it, to turn a
 * drive letter this process cannot see into the share it stands for, spelled a way the app
 * can open.
 *
 * Only a real network mapping is represented here. A drive letter created by a user-mode
 * filesystem driver, such as RaiDrive on CBFS, an rclone `mount` or the Google Drive
 * client, is not in the registry's `Network` key at all, measured in
 * {@see DriveLetterResolver}, so it never reaches this class. Holding a `MappedDrive`
 * therefore means the target is an SMB share that exists independently of anyone's login
 * session, and rewriting the path to name it is a fix rather than the same problem spelled
 * differently.
 */
final class MappedDrive
{
    /**
     * @param string $letter The drive, uppercased and colon-suffixed: `Z:`.
     * @param string $remotePath The share, verbatim from the registry's `RemotePath`, as
     *        `\\192.168.1.4\downloads`. It is not normalized, because it is what Windows
     *        recorded and what the user will recognize.
     * @param string $provider The registry's `ProviderName`, such as `Microsoft Windows
     *        Network`. It is carried for the message and never branched on, because the
     *        providers worth distinguishing are absent from the registry entirely.
     */
    public function __construct(
        public readonly string $letter,
        public readonly string $remotePath,
        public readonly string $provider,
    ) {}

    /**
     * `$path` with its drive letter replaced by the share that letter stands for:
     * `Z:\Videos\Anime` → `\\192.168.1.4\downloads\Videos\Anime`.
     *
     * The answer uses the backslash spelling, because this value is offered to a user as
     * the thing to put in the path box and `\\server\share\folder` is the form Windows
     * shows them everywhere else. The canonical `//server/share/folder` that gets stored is
     * {@see PathNormalizer::normalize()}'s job, applied by the save pipeline as it is for a
     * hand-typed path. Nothing here decides storage spelling, and
     * {@see \App\Config\LibraryPathSpelling} is what does.
     *
     * The conversion runs through {@see PathNormalizer::forDisplay()} rather than a local
     * `str_replace()`. The joined string is UNC-rooted, which is the input that helper
     * defines as Windows-form, so the one-way rewrite is already owned and already tested.
     */
    public function rewrite(string $path): string
    {
        // The tail below the drive, from the canonical form so that a `Z:/x` and a `Z:\x`
        // spelling produce one answer. `Z:` is two characters, and what follows is either
        // empty, meaning the drive itself, or slash-prefixed.
        $tail = PathNormalizer::stripTrailingSlash(substr(PathNormalizer::normalize($path), 2));

        // Both separators are trimmed. The registry has not been observed to store a
        // trailing one, and a provider that did would otherwise double it.
        return PathNormalizer::forDisplay(rtrim($this->remotePath, '/\\') . $tail);
    }
}
