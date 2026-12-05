/**
 * The PHP command line of the visual suite's fixture server, without the PHP program itself.
 *
 * It is a module of its own, free of side effects, so a unit test reads the arguments the server
 * starts with, which `fixture-server.mjs` cannot offer because importing it starts a server.
 *
 * FFI comes first and on. PHP's default `ffi.enable=preload` keeps FFI off under `php -S`, and on
 * Windows Tabularr then asks PowerShell for the machine's memory on every request, which made a
 * page take over a second and Setup's tests pass their time limit. With FFI on, kernel32 answers,
 * as it does under the preview server (`PreviewServer::withFfi()`) and FrankenPHP.
 *
 * The memory and the opcode cache are the app's own server's. Under a development php.ini the
 * built-in server has the 128 MB default and no opcode cache for the command line, so every request
 * compiled its classes again and peaked near 120 MB, and a page that needed a little more ended in
 * "Allowed memory size exhausted", which failed pictures that had nothing to do with the page.
 * `.claude/launch.json` gives the preview 1 GB, and production's php.ini turns the cache on.
 *
 * @param {number} port the slot's loopback port
 * @param {string} documentRoot the absolute path of the tree's web folder, which puts the tree in
 *     the process's command line, so the reaper can prove a `php -S` on this port is this tree's
 * @returns {string[]}
 */
export function fixturePhpArguments(port, documentRoot) {
    return [
        "-d", "ffi.enable=1",
        "-d", "memory_limit=1G",
        "-d", "opcache.enable_cli=1",
        "-S", `127.0.0.1:${port}`, "-t", documentRoot, `${documentRoot}/router.php`,
    ];
}
