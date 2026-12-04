import {describe, expect, it} from "vitest";
import {PORT_BASE, PORT_SPAN, visualPortFor} from "../Visual/fixture-port.mjs";

/**
 * The fixture port is derived from the checkout path, and the visual suite's reaper KILLS a
 * `php -S` on it. That makes this arithmetic required in an unusual way: every property
 * below is the difference between freeing your own leftover server and killing a colleague's
 * live one, in another worktree, mid-run.
 *
 * Graded here rather than in the visual suite because the visual suite cannot run without
 * having already chosen a port, and because `npm run test:visual` is a command nobody types
 * while changing this file.
 */
describe("visual fixture port", () => {
    const tree = "C:/projects/tabularr";
    const worktree = `${tree}/.claude/worktrees/friendly-babbage-da7053`;

    it("gives the same tree the same port every time", () => {
        expect(visualPortFor(tree)).toBe(visualPortFor(tree));
    });

    it("gives two worktrees different ports", () => {
        // The whole point. A shared port is what let one run's pretest reap another run's server.
        expect(visualPortFor(tree)).not.toBe(visualPortFor(worktree));
    });

    it("does not care how Windows spelled the path", () => {
        // The same directory arrives with either separator and in either case depending on who
        // is asking; a run started from `c:\users\...` must not become a different tree.
        expect(visualPortFor("C:\\Users\\Admin\\scripts")).toBe(visualPortFor("c:/users/admin/scripts"));
    });

    it("stays inside the declared range", () => {
        const ports = [tree, worktree, "/home/someone/scripts", "D:/a/b/c", ""].map(visualPortFor);

        for (const port of ports) {
            expect(port).toBeGreaterThanOrEqual(PORT_BASE);
            expect(port).toBeLessThan(PORT_BASE + PORT_SPAN);
            expect(Number.isInteger(port)).toBe(true);
        }
    });

    it("spreads the worktrees this repository actually uses across distinct ports", () => {
        // Not a claim that collisions are impossible - 1000 buckets, so they are merely rare, and
        // VISUAL_PORT is the escape hatch when one bites. This checks the real population.
        const names = [
            "session-0f8620", "friendly-babbage-da7053", "dev-server-steady-state",
            "app-tasks-mutation-testing-296d32", "icon-picker-followup-09ac11",
            "mutate-integrations-contract-56830b", "puid-pgid-remapping-8164e5",
            "registered-settings-no-control-d5b56f", "retire-mercure-config-keys-d9e970",
            "settings-page-visual-baselines-802cd5", "wo5-rename-rule-engine-4165fa",
        ];
        const ports = new Set(names.map((name) => visualPortFor(`${tree}/.claude/worktrees/${name}`)));

        expect(ports.size).toBe(names.length);
    });
});
