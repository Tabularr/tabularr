---
title: Check a download
description: Two commands show that a file you downloaded is the one its maker published. Most people need neither, and they take a minute.
order: 18
facts:
  Needs: The file you downloaded and three small text files
  Works on: Windows, macOS, and Linux
covers:
  - src/Core/ReleaseFile.php
  - src/Updates/UpdateSignature.php
  - deploy/release-signing
  - site/public/release-keys.txt
---

Every release comes with a list of its files' checksums, and the list is signed. Checking both shows that the file you have is the published one, even when it reached you through another site or a friend's drive.

You need this only for a file you downloaded yourself, because the other ways to install check their files already:

- Tabularr checks an update it installs with *Install Update* by itself.
- `apt`, `dnf`, and `zypper` check what they install from the package repository.
- macOS checks the Mac app.

<!-- fold What are a checksum and a signature? -->

A checksum is a short code worked out from a file's contents. Change one letter of the file and the code is another one, so two files with the same code are the same file. A signature shows who wrote a text: only the maker's private key can make it, and anyone can check it with the public key.

<!-- /fold -->

## Save four files in one folder

Put these in your Downloads folder, beside each other.

| File | From |
|---|---|
| The package you want | The download page |
| `SHA256SUMS` | The bottom of the download page |
| `SHA256SUMS.sig` | The bottom of the download page |
| `release-keys.txt` | `https://tabularr.com/release-keys.txt`. Save the page under that name |

<!-- fold Why do the files come from two places? -->

The package and its checksums come from GitHub, and the keys come from this website. Someone who changes the files at one of them cannot change the other, so the check fails. Download `release-keys.txt` again for the next release, because the keys in it change now and then.

<!-- /fold -->

## Check the list

<!-- tabs -->
<!-- tab Linux -->

```console title="Terminal"
$ cd ~/Downloads
$ ssh-keygen -Y verify -f release-keys.txt -I releases@tabularr.com -n tabularr-release -s SHA256SUMS.sig < SHA256SUMS
```

<!-- tab Mac -->

Open Terminal, the Mac's window for typing commands.

```console title="Terminal"
$ cd ~/Downloads
$ ssh-keygen -Y verify -f release-keys.txt -I releases@tabularr.com -n tabularr-release -s SHA256SUMS.sig < SHA256SUMS
```

<!-- tab Windows -->

Open Command Prompt from the Start menu. PowerShell does not know the `<` sign.

```console title="Command Prompt"
$ cd %USERPROFILE%\Downloads
$ ssh-keygen -Y verify -f release-keys.txt -I releases@tabularr.com -n tabularr-release -s SHA256SUMS.sig < SHA256SUMS
```

<!-- /tabs -->

The answer starts with `Good "tabularr-release" signature for releases@tabularr.com`. `Could not verify signature` means that the list is not the published one, so do not use it. Another answer names what went wrong, such as a file that is not in the folder, and [Pitfalls](#pitfalls) has the one about `-Y`.

## Check the file

This compares your file with its line in the list. The name in the list carries the version, so the list of one release never vouches for a file of another.

<!-- tabs -->
<!-- tab Linux -->

```console title="Terminal"
$ sha256sum --check --ignore-missing SHA256SUMS
```

The answer names your file, and then `OK`.

<!-- tab Mac -->

```console title="Terminal"
$ shasum --algorithm 256 --check --ignore-missing SHA256SUMS
```

The answer names your file, and then `OK`.

<!-- tab Windows -->

The first line shows your file's checksum and the second the list's. They must be the same, and capital letters make no difference.

```console title="Command Prompt"
$ certutil -hashfile {file:windows} SHA256
$ findstr {file:windows} SHA256SUMS
```

<!-- /tabs -->

## Check the container image

The release page on GitHub also holds `IMAGE-DIGEST` and `IMAGE-DIGEST.sig`. The first names the image, the release, the version, and the digest, which is the image's own checksum. Save both and check the signature the same way.

<!-- tabs -->
<!-- tab Linux -->

```console title="Terminal"
$ ssh-keygen -Y verify -f release-keys.txt -I releases@tabularr.com -n tabularr-release -s IMAGE-DIGEST.sig < IMAGE-DIGEST
$ cat IMAGE-DIGEST
```

<!-- tab Mac -->

```console title="Terminal"
$ ssh-keygen -Y verify -f release-keys.txt -I releases@tabularr.com -n tabularr-release -s IMAGE-DIGEST.sig < IMAGE-DIGEST
$ cat IMAGE-DIGEST
```

<!-- tab Windows -->

```console title="Command Prompt"
$ ssh-keygen -Y verify -f release-keys.txt -I releases@tabularr.com -n tabularr-release -s IMAGE-DIGEST.sig < IMAGE-DIGEST
$ type IMAGE-DIGEST
```

<!-- /tabs -->

Check that the version is the one you want, then pull the image by its digest. Docker refuses an image whose contents do not match.

```console title="Terminal"
$ docker pull ghcr.io/tabularr/tabularr@[[sha256:the-digest]]
```

## Pitfalls

### ssh-keygen does not know -Y

Its version is too old, as on Rocky Linux 8, which has OpenSSH 8.0. `-Y verify` arrived in OpenSSH 8.1. Compare the checksum with the one the download page shows beside the file instead:

```console title="Terminal"
$ sha256sum {file:rpm}
```

This shows that the file arrived whole and is the one the website names. It does not check the signature, which another computer can do with the same three files. Installing from the package repository does, because `dnf` checks it.

### No file was verified

`sha256sum` says so when the list names none of the files in the folder. The list is of another release, or the file was renamed. Download the list from the same release as the file.
