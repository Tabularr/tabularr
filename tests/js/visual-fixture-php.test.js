import {readFileSync} from "node:fs";
import {describe, expect, it} from "vitest";
import {fixturePhpArguments} from "../Visual/fixture-php.mjs";

/**
 * The PHP command line of the visual suite's fixture server.
 *
 * PHP's default `ffi.enable=preload` keeps FFI off under `php -S`, and on Windows Tabularr then
 * asks PowerShell for the machine's memory on every request, twice for a page, which took 1.3
 * to 1.7 seconds a page here and made each of Setup's nine-page tests pass its 30 seconds. With
 * FFI on, kernel32 answers in microseconds, as it does under the preview server and FrankenPHP.
 *
 * Mirrors: tests/Visual/fixture-php.mjs
 */
describe("the fixture server's PHP", () => {
    const args = fixturePhpArguments(9106, "C:/tree/web");

    it("turns FFI on, so Windows reads its memory from kernel32 rather than PowerShell", () => {
        expect(args.slice(0, 2)).toEqual(["-d", "ffi.enable=1"]);
    });

    it("keeps the memory and the opcode cache the app's own server has", () => {
        expect(args).toContain("memory_limit=1G");
        expect(args).toContain("opcache.enable_cli=1");
    });

    it("serves the tree's web folder through its router on the slot's loopback port", () => {
        expect(args.slice(-5)).toEqual(["-S", "127.0.0.1:9106", "-t", "C:/tree/web", "C:/tree/web/router.php"]);
    });

    it("is what the fixture server starts", () => {
        const server = readFileSync("tests/Visual/fixture-server.mjs", "utf8");

        expect(server).toMatch(/import\s*\{[^}]*fixturePhpArguments[^}]*\}\s*from\s*"\.\/fixture-php\.mjs"/);
        expect(server).toContain("fixturePhpArguments(port, documentRoot)");
    });
});
