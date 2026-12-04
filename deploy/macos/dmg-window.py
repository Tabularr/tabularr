#!/usr/bin/env python3
"""Writes dmg-window.DS_Store, the layout of the disk image's Finder window.

build-app.sh copies that file into the image's folder as .DS_Store, so Finder opens the image
in a window of WINDOW_SIZE points with no toolbar or sidebar, Tabularr on the left and the
Applications shortcut on the right, and a person drags from left to right. The file is kept in
the repository, so a build needs neither this script nor Finder. Run this script with any
Python 3 and commit what it writes when the layout changes:

    python3 deploy/macos/dmg-window.py

Finder keeps a folder's view in .DS_Store, a buddy-allocated file that holds one B-tree of
records, each a file name, a four-letter code, and a typed value. The file this script writes
has the shape Finder writes for a folder on macOS 27: a header, the allocator's table of
blocks, the B-tree's header block, and one leaf. The records are those Finder reads for an
icon view: `bwsp` holds the window's bounds and bars, `icvp` the icon view's options, `vstl`
the view style, `vSrn` the record version, and `Iloc` each icon's center. It writes the same
bytes on every run.
"""

import os
import plistlib
import struct

# The window's size in points, and where its bottom left corner opens, in points from the bottom
# left of the screen, because Finder counts a window's place from there. A window 360 points
# high whose corner is 360 points up has its top 360 points below the top of a 1080-point
# screen and 236 points below the top of a 956-point one.
WINDOW_ORIGIN = (200, 360)
WINDOW_SIZE = (600, 360)
ICON_SIZE = 128
TEXT_SIZE = 13
# The center of each icon, in points from the top left of the window's content.
ICONS = {
    'Tabularr.app': (150, 160),
    'Applications': (450, 160),
}

OUTPUT = os.path.join(os.path.dirname(os.path.abspath(__file__)), 'dmg-window.DS_Store')

# Where each block sits, as an offset from the end of the four-byte prefix. The allocator
# reserves the first 32 bytes for its header.
HEADER = (0x0, 5)
TABLE = (0x1000, 11)
TREE = (0x40, 5)
LEAF = (0x800, 11)
ADDRESS_SPACE_ORDER = 31


def plist(value):
    return plistlib.dumps(value, fmt=plistlib.FMT_BINARY, sort_keys=True)


def records():
    """Every record, sorted as Finder sorts them: by file name ignoring case, then by code."""
    x, y = WINDOW_ORIGIN
    w, h = WINDOW_SIZE
    window = {
        'ContainerShowSidebar': False,
        'ShowPathbar': False,
        'ShowSidebar': False,
        'ShowStatusBar': False,
        'ShowTabView': False,
        'ShowToolbar': False,
        'WindowBounds': '{{%d, %d}, {%d, %d}}' % (x, y, w, h),
    }
    view = {
        'arrangeBy': 'none',
        'backgroundColorBlue': 1.0,
        'backgroundColorGreen': 1.0,
        'backgroundColorRed': 1.0,
        'backgroundType': 0,
        'gridOffsetX': 0.0,
        'gridOffsetY': 0.0,
        'gridSpacing': 100.0,
        'iconSize': float(ICON_SIZE),
        'labelOnBottom': True,
        'scrollPositionX': 0.0,
        'scrollPositionY': 0.0,
        'showIconPreview': False,
        'showItemInfo': False,
        'textSize': float(TEXT_SIZE),
        'viewOptionsVersion': 1,
    }
    found = [
        ('.', 'bwsp', 'blob', plist(window)),
        ('.', 'icvp', 'blob', plist(view)),
        ('.', 'vSrn', 'long', 1),
        ('.', 'vstl', 'type', b'icnv'),
    ]
    for name, (ix, iy) in ICONS.items():
        found.append((name, 'Iloc', 'blob', struct.pack('>II', ix, iy) + b'\xff\xff\xff\xff\xff\xff\x00\x00'))

    return sorted(found, key=lambda r: (r[0].lower(), r[1]))


def record_bytes(name, code, kind, value):
    encoded = name.encode('utf-16-be')
    out = struct.pack('>I', len(encoded) // 2) + encoded + code.encode() + kind.encode()
    if kind == 'long':
        return out + struct.pack('>I', value)
    if kind == 'type':
        return out + value
    if kind == 'blob':
        return out + struct.pack('>I', len(value)) + value
    raise ValueError(kind)


def address(block):
    offset, order = block
    return offset | order


def free_lists(used):
    """The allocator's free blocks: every block of the address space that holds no used block."""
    lists = [[] for _ in range(32)]

    def walk(offset, order):
        size = 1 << order
        if (offset, order) in used:
            return
        if not any(offset <= o < offset + size for o, _ in used):
            lists[order].append(offset)
            return
        walk(offset, order - 1)
        walk(offset + size // 2, order - 1)

    walk(0, ADDRESS_SPACE_ORDER)

    return lists


def main():
    rows = records()
    leaf = struct.pack('>II', 0, len(rows)) + b''.join(record_bytes(*r) for r in rows)
    if len(leaf) > 1 << LEAF[1]:
        raise SystemExit('the records need a larger leaf block')
    # The B-tree's header: its root block's number, its levels below the root, its records,
    # its nodes, and its page size.
    tree = struct.pack('>IIIII', 2, 0, len(rows), 1, 0x1000)

    blocks = [TABLE, TREE, LEAF]
    table = struct.pack('>II', len(blocks), 0)
    table += b''.join(struct.pack('>I', address(b)) for b in blocks)
    table += b'\0' * 4 * (256 - len(blocks))
    table += struct.pack('>I', 1) + bytes([4]) + b'DSDB' + struct.pack('>I', 1)
    for offsets in free_lists({HEADER, TABLE, TREE, LEAF}):
        table += struct.pack('>I', len(offsets)) + b''.join(struct.pack('>I', o) for o in offsets)
    if len(table) > 1 << TABLE[1]:
        raise SystemExit('the table needs a larger block')

    size = max(o + (1 << order) for o, order in (TABLE, TREE, LEAF))
    body = bytearray(size)
    header = b'Bud1' + struct.pack('>III', TABLE[0], 1 << TABLE[1], TABLE[0]) + struct.pack('>I', address(LEAF)) + b'\0' * 12
    body[0:len(header)] = header
    for (offset, _), data in ((TABLE, table), (TREE, tree), (LEAF, leaf)):
        body[offset:offset + len(data)] = data

    with open(OUTPUT, 'wb') as f:
        f.write(struct.pack('>I', 1) + bytes(body))


if __name__ == '__main__':
    main()
