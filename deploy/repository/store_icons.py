"""Scale the app icon for a software store.

KDE's Discover guesses whether an icon is a one-color mask from how many shades of gray it holds,
and paints a mask black. The icon theme's own 64 and 128 px files are drawn to whole pixels, so
they hold few shades and lose their colors in Discover's list. A 512 px icon scaled down keeps
soft edges, and passes at each size the store takes.

Only Python's own library is used, because the build rig has no image tools.
"""
import functools
import math
import struct
import zlib

SIGNATURE = b"\x89PNG\r\n\x1a\n"


def read_png(data):
    """An 8-bit RGBA PNG as (width, height, rows of bytes)."""
    if data[:8] != SIGNATURE:
        raise ValueError("not a PNG")
    position, packed, header = 8, b"", None
    while position < len(data):
        size, kind = struct.unpack(">L4s", data[position:position + 8])
        body = data[position + 8:position + 8 + size]
        if kind == b"IHDR":
            header = struct.unpack(">IIBBBBB", body)
        elif kind == b"IDAT":
            packed += body
        position += size + 12
    width, height, depth, color, _, _, interlace = header
    if (depth, color, interlace) != (8, 6, 0):
        raise ValueError("not an 8-bit RGBA PNG without interlacing")
    raw, stride = zlib.decompress(packed), width * 4
    rows, previous = [], bytearray(stride)
    for line in range(height):
        start = line * (stride + 1)
        kind, row = raw[start], bytearray(raw[start + 1:start + 1 + stride])
        for i in range(stride):
            left = row[i - 4] if i >= 4 else 0
            up = previous[i]
            corner = previous[i - 4] if i >= 4 else 0
            if kind == 1:
                row[i] = (row[i] + left) & 255
            elif kind == 2:
                row[i] = (row[i] + up) & 255
            elif kind == 3:
                row[i] = (row[i] + (left + up) // 2) & 255
            elif kind == 4:
                guess = left + up - corner
                nearest = min((abs(guess - left), 0, left), (abs(guess - up), 1, up), (abs(guess - corner), 2, corner))[2]
                row[i] = (row[i] + nearest) & 255
        rows.append(row)
        previous = row
    return width, height, rows


def write_png(width, height, rows):
    def chunk(kind, body):
        return struct.pack(">I", len(body)) + kind + body + struct.pack(">I", zlib.crc32(kind + body))

    raw = b"".join(b"\0" + bytes(row) for row in rows)
    return SIGNATURE + chunk(b"IHDR", struct.pack(">IIBBBBB", width, height, 8, 6, 0, 0, 0)) + chunk(b"IDAT", zlib.compress(raw, 9)) + chunk(b"IEND", b"")


@functools.lru_cache(maxsize=None)
def weights(source, target):
    """Each target pixel's bicubic share of the source pixels, as (first, shares)."""
    scale = source / target
    reach = 2.0 * scale
    found = []
    for place in range(target):
        center = (place + 0.5) * scale
        first, last = max(0, math.floor(center - reach)), min(source, math.ceil(center + reach))
        shares = []
        for pixel in range(first, last):
            x = abs((pixel + 0.5 - center) / scale)
            shares.append(1.5 * x**3 - 2.5 * x**2 + 1 if x < 1 else -0.5 * x**3 + 2.5 * x**2 - 4 * x + 2 if x < 2 else 0.0)
        total = sum(shares)
        found.append((first, [share / total for share in shares]))
    return found


def scaled(data, target):
    """A square PNG icon scaled down to `target` pixels a side."""
    width, height, rows = read_png(data)
    # The channels are weighted by their own transparency, or a clear pixel's color would bleed
    # into the edge.
    planes = [
        [[row[x * 4 + channel] * (row[x * 4 + 3] / 255 if channel < 3 else 1) for x in range(width)] for row in rows]
        for channel in range(4)
    ]
    across, down = weights(width, target), weights(height, target)
    small = []
    for plane in planes:
        narrow = [[sum(share * line[first + i] for i, share in enumerate(shares)) for first, shares in across] for line in plane]
        small.append([
            [sum(share * narrow[first + i][x] for i, share in enumerate(shares)) for x in range(target)] for first, shares in down
        ])
    result = []
    for y in range(target):
        row = bytearray()
        for x in range(target):
            alpha = small[3][y][x]
            for channel in range(3):
                # Divided by the alpha before it is cut to 255, which overshoots as the color does.
                value = small[channel][y][x] * 255 / alpha if alpha > 0 else 0.0
                row.append(min(255, max(0, round(value))))
            row.append(min(255, max(0, round(alpha))))
        result.append(row)
    return write_png(target, target, result)
