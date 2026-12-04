/**
 * The fixture server's port, derived from the checkout it belongs to.
 *
 * A fixed 8833 was fine while one tree at a time ran the suite, and it is not: this repository
 * is worked in a dozen git worktrees at once, and two of them running `npm run test:visual`
 * together shared a port. That was survivable when the collision only produced Playwright's
 * `is already used`. It stopped being survivable when the suite gained a reaper that FREES the
 * port. The second run's `pretest:visual` would find a listening `php -S`, and kill the first
 * run's server out from under it, mid-run.
 *
 * The reaper cannot tell the two apart from the process table: `php -S` records no working
 * directory in its command line and `Win32_Process` has no cwd field. (It is now started with an
 * ABSOLUTE document root, which does put the tree in the command line. Belt to this braces. Both
 * are kept: the path check fails safe if a port ever does collide, and distinct ports mean it
 * almost never has to.) So the port is a property OF THE TREE, and two trees only collide by
 * hash accident. For which `VISUAL_PORT` remains the escape hatch.
 *
 * This module is pure and side-effect free on purpose: `fixture-paths.mjs` cannot be imported by
 * a unit test without creating directories and rewriting `TEMP`, and the derivation is the part
 * worth testing.
 */

/**
 * Above every port the development host is already known to use. 8321 and 8811 are the launch.json dev
 * servers, 8812/8822/8877 are taken by other things, and 8833 was this suite's own fixed port.
 * Starting at 8900 means the derived range cannot land on any of them.
 */
export const PORT_BASE = 8900;

/**
 * Wide enough that the worktrees this repository actually has do not collide.
 *
 * Measured, not guessed: 1000 buckets put two of the eleven live worktrees on the same port on
 * the first try. A birthday collision at ~5%, which is exactly the sort of odds that reads as
 * "impossible" until the afternoon it happens. 5000 keeps the whole range below the Windows
 * ephemeral floor (49152) while making a collision rare enough to be a curiosity.
 *
 * It is not a safety property. A collision costs a loud `is already used` and one `VISUAL_PORT=`;
 * what stops a reaper killing the WRONG server is the document-root check in
 * `release-fixture-processes.php`, which holds however the ports fall.
 */
export const PORT_SPAN = 5000;

/**
 * Same path, same port, on every run and from any process. So `npm run test:visual` twice in a
 * row in one tree reuses one port, and the reaper knows which port is its own.
 *
 * Lower-cased and forward-slashed first, because Windows hands the same directory out in more
 * than one spelling and a run started from a differently-cased path must not become a different
 * tree. FNV-1a over the UTF-8 bytes: small, exact in 32 bits, and reproducible by hand, which
 * matters, because a stale port would silently point the reaper at somebody else's server.
 *
 * @param {string} rootDir Absolute path of the checkout.
 * @returns {number}
 */
export function visualPortFor(rootDir) {
    const normalized = rootDir.replaceAll("\\", "/").toLowerCase();
    const bytes = new TextEncoder().encode(normalized);

    let hash = 0x811c9dc5;
    for (const byte of bytes) {
        hash ^= byte;
        hash = Math.imul(hash, 0x01000193) >>> 0;
    }

    return PORT_BASE + (hash % PORT_SPAN);
}
