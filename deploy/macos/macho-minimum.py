#!/usr/bin/env python3
"""Prints the lowest macOS each Mach-O file starts on, as `otool -l` reads it on a Mac.

Usage:
    python3 deploy/macos/macho-minimum.py FILE...

For each file it prints `FILE: X.Y`, the `minos` of its LC_BUILD_VERSION or the version of the older
LC_VERSION_MIN_MACOSX, the highest across a universal file's slices. A file that is not Mach-O, or a
slice that names neither, is printed as `FILE: none`, and the exit code is then 1. It reads the
files with Python's standard library alone, so deploy/macos/assemble-app.sh checks the app on the
Linux build rig, where no otool runs.
"""

import struct
import sys

LC_VERSION_MIN_MACOSX = 0x24
LC_BUILD_VERSION = 0x32
PLATFORM_MACOS = 1
FAT_MAGICS = (0xCAFEBABE, 0xCAFEBABF)


def version(packed):
    """X.Y.Z packed as xxxx.yy.zz in one 32-bit word, as X.Y, or X.Y.Z when Z is not 0."""
    major, minor, patch = packed >> 16, (packed >> 8) & 0xFF, packed & 0xFF
    return f'{major}.{minor}.{patch}' if patch else f'{major}.{minor}'


def slice_minimum(data, offset):
    """The minimum macOS of the thin Mach-O slice at offset, or None."""
    magic = struct.unpack_from('<I', data, offset)[0]
    if magic not in (0xFEEDFACE, 0xFEEDFACF):
        return None
    header = 32 if magic == 0xFEEDFACF else 28
    ncmds = struct.unpack_from('<I', data, offset + 16)[0]
    cursor = offset + header
    for _ in range(ncmds):
        cmd, size = struct.unpack_from('<II', data, cursor)
        if cmd == LC_BUILD_VERSION:
            platform, minos = struct.unpack_from('<II', data, cursor + 8)
            if platform == PLATFORM_MACOS:
                return minos
        elif cmd == LC_VERSION_MIN_MACOSX:
            return struct.unpack_from('<I', data, cursor + 8)[0]
        if size == 0:
            break
        cursor += size
    return None


def minimum(path):
    """The highest minimum macOS across the file's slices, or None."""
    with open(path, 'rb') as handle:
        data = handle.read()
    if len(data) < 8:
        return None
    big = struct.unpack_from('>I', data, 0)[0]
    if big in FAT_MAGICS:
        count = struct.unpack_from('>I', data, 4)[0]
        wide = big == 0xCAFEBABF
        entry = 32 if wide else 20
        found = []
        for index in range(count):
            at = 8 + index * entry
            offset = struct.unpack_from('>Q' if wide else '>I', data, at + 8)[0]
            found.append(slice_minimum(data, offset))
        if not found or None in found:
            return None
        return max(found)
    return slice_minimum(data, 0)


def main(paths):
    # One line ends in LF on every system, as the shell that reads it expects.
    sys.stdout.reconfigure(newline='\n')
    status = 0
    for path in paths:
        try:
            found = minimum(path)
        except (OSError, struct.error):
            found = None
        print(f'{path}: {version(found) if found is not None else "none"}')
        if found is None:
            status = 1
    return status


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
