/**
 * Executes the commands the trigger wizard hands out, against a loopback receiver.
 *
 * Mirrors: web/assets/js/app/trigger-wizard.js
 *
 * A path is data whatever it holds, which no substring check can tell. So these run the real
 * program with the path where a source or a person puts it, and read what arrived.
 *
 * Platform. The format under test is the one this platform can run: `windows` and
 * `powershell` on Windows, `unix` elsewhere. The others are skipped rather than emulated,
 * because an emulation of a shell is one more thing that can be wrong.
 */

import { describe, it, expect, beforeAll, afterAll, vi } from 'vitest';
import { createServer } from 'node:http';
import { spawn, spawnSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { buildShellCommand } from 'app/trigger-wizard';

const IS_WINDOWS = process.platform === 'win32';
const TOKEN = 'tbr_live_Abc123Token';
const TRIGGER_UID = '4f9c2e1a0b7d4c3e8a6f5b2d1c0e9a87';
const VARIABLE = 'SOURCE_FILE';

/** Every printable ASCII character but the slash, which no name holds. */
const EVERY_CHARACTER = Array.from({ length: 95 }, (_, i) => String.fromCharCode(32 + i)).filter((c) => c !== '/').join('');

/** The names a path may end with, one per character class. */
const NAMES = {
    'spaces and parentheses': 'Mother (2025).en.srt',
    'an apostrophe': "Marcy's Diner.en.srt",
    'an ampersand': 'Bell & Sebastian.en.srt',
    'a dollar sign': 'Cost $5.en.srt',
    'a percent sign': '50% off %PATH%.en.srt',
    'double braces': '{{path}} {{subtitles}}.en.srt',
    'typographic quotation marks': '‘One’ “Two”.en.srt',
    'non-ASCII letters': 'Amélie 東京.fr.srt',
    'no space at all': 'Mother.en.srt',
    'every character a keyboard types': EVERY_CHARACTER,
    'every character a keyboard types, in reverse': EVERY_CHARACTER.split('').reverse().join(''),
    'a backslash at the end': 'Mother\\',
    'a line break': 'Mother\nFather.srt',
};

const FOLDER = IS_WINDOWS ? 'C:\\Media\\Movies\\' : '/media/Movies/';
const PATHS = Object.fromEntries(Object.entries(NAMES).map(([label, name]) => [label, FOLDER + name]));

/**
 * The paths a starter runs. Windows takes a second to start PowerShell, so there only the
 * first starter runs every path.
 * @param {boolean} all
 */
function pathsFor(all) {
    const wide = ['every character a keyboard types', 'typographic quotation marks', 'a line break'];
    return Object.entries(PATHS).filter(([label]) => all || !IS_WINDOWS || wide.includes(label));
}

/** The format a source on this platform runs. */
const SOURCE_FORMAT = IS_WINDOWS ? 'windows' : 'unix';

/**
 * How a source on this platform may start a command, by program. One this machine lacks is
 * left out.
 * @type {Record<string, (command: string) => [string, string[], object]>}
 */
const STARTERS = IS_WINDOWS ? {
    'cmd': (command) => [process.env.ComSpec || 'cmd.exe', ['/d', '/s', '/c', '"' + command + '"'], { windowsVerbatimArguments: true }],
    'PowerShell': (command) => ['powershell.exe', ['-NoProfile', '-NonInteractive', '-EncodedCommand', Buffer.from(command, 'utf16le').toString('base64')], {}],
} : Object.fromEntries(['sh', 'bash', 'zsh', 'ksh', 'fish', 'tcsh', 'busybox']
    .filter((shell) => spawnSync('sh', ['-c', 'command -v ' + shell]).status === 0)
    .map((shell) => [shell, (command) => [shell, [...(shell === 'busybox' ? ['sh'] : []), '-c', command], {}]]));

/** @type {{requests: Array<{method: string, url: string, auth: string|undefined, body: string}>, origin: string, close: () => Promise<void>}} */
let receiver;

/**
 * A loopback receiver standing in for the app's own `/hooks/triggers/{id}`. A URL holding
 * `refuse` answers 500, which is how the failure case is asked for.
 */
function startReceiver() {
    const requests = [];
    const server = createServer((req, res) => {
        const chunks = [];
        req.on('data', (c) => chunks.push(c));
        req.on('end', () => {
            requests.push({
                method: req.method || '',
                url: req.url || '',
                auth: req.headers.authorization,
                body: Buffer.concat(chunks).toString('utf8'),
            });
            const refuse = (req.url || '').includes('refuse');
            res.writeHead(refuse ? 500 : 202, { 'Content-Type': 'application/json' });
            res.end(refuse ? '{"ok":false}' : '{"ok":true,"data":{"job_id":1}}');
        });
    });

    return new Promise((resolve) => {
        server.listen(0, '127.0.0.1', () => {
            const port = /** @type {{port: number}} */ (server.address()).port;
            resolve({
                requests,
                origin: 'http://127.0.0.1:' + port,
                close: () => new Promise((done) => server.close(() => done(undefined))),
            });
        });
    });
}

/**
 * @param {string} file
 * @param {string[]} args
 * @param {object} options
 * @returns {Promise<number>} the exit code
 */
function run(file, args, options) {
    const child = spawn(file, args, { stdio: ['ignore', 'pipe', 'pipe'], ...options });

    return new Promise((resolve) => {
        child.stdout.resume();
        child.stderr.resume();
        child.on('close', (code) => resolve(code === null ? -1 : code));
    });
}

/** @param {string} body @returns {string[]} the decoded targetPaths[] values */
function decodedTargetPaths(body) {
    return new URLSearchParams(body).getAll('targetPaths[]');
}

/**
 * A test's time limit, which only ends a test that never finishes. A test started by PowerShell
 * starts two PowerShells, its own and the one the command runs, and a refused request formats an
 * error in each, which costs about two and a half times what a delivered path costs. In a landing
 * beside other landings a delivered path took up to 22 s that way, so a refused one ran past 30 s.
 */
vi.setConfig({ testTimeout: 120_000 });

beforeAll(async () => {
    receiver = await startReceiver();
});

afterAll(async () => {
    await receiver.close();
});

describe.each(Object.entries(STARTERS))('the command a source runs, started by %s', (name, starter) => {
    /**
     * Runs the command with the path in the variable, or with the variable left out.
     * @param {string|null} path
     * @param {string} [pathSuffix]
     * @returns {Promise<{exitCode: number, request: {method: string, url: string, auth: string|undefined, body: string}|undefined}>}
     */
    async function fire(path, pathSuffix = '') {
        receiver.requests.length = 0;
        const command = buildShellCommand(receiver.origin + pathSuffix, '/hooks', TRIGGER_UID, TOKEN, VARIABLE, SOURCE_FORMAT);
        const [file, args, options] = starter(command);
        const env = { ...process.env };
        delete env[VARIABLE];
        if (path !== null) {
            env[VARIABLE] = path;
        }
        const exitCode = await run(file, args, { ...options, env });

        return { exitCode, request: receiver.requests[0] };
    }

    it('posts to the trigger with the bearer token', async () => {
        const { exitCode, request } = await fire(PATHS['no space at all']);

        expect(exitCode).toBe(0);
        expect(request?.method).toBe('POST');
        expect(request?.auth).toBe('Bearer ' + TOKEN);
        expect(request?.url).toBe('/hooks/triggers/' + TRIGGER_UID);
    });

    it.each(pathsFor(name === Object.keys(STARTERS)[0]))('delivers a path with %s unchanged', async (_label, path) => {
        const { exitCode, request } = await fire(path);

        expect(exitCode).toBe(0);
        expect(receiver.requests).toHaveLength(1);
        expect(decodedTargetPaths(request?.body ?? '')).toEqual([path]);
    });

    it('sends an empty path when the variable is not set', async () => {
        const { request } = await fire(null);

        expect(decodedTargetPaths(request?.body ?? '')).toEqual(['']);
    });

    it('keeps the path out of the query string, which access logs record', async () => {
        const { request } = await fire(PATHS['spaces and parentheses']);

        expect(request?.url).not.toContain('.srt');
    });

    it('exits non-zero when the app refuses the request', async () => {
        const { exitCode } = await fire(PATHS['no space at all'], '/refuse');

        expect(receiver.requests).toHaveLength(1);
        expect(exitCode).not.toBe(0);
    });
});

describe('the PowerShell command run at a prompt', () => {
    const maybe = IS_WINDOWS ? it : it.skip;

    /**
     * Answers the command's question for the path, which a person types.
     * @param {string} path
     * @param {string} [pathSuffix]
     * @returns {Promise<{exitCode: number, request: {method: string, url: string, auth: string|undefined, body: string}|undefined}>}
     */
    async function fire(path, pathSuffix = '') {
        receiver.requests.length = 0;
        const command = 'function Read-Host { $env:TYPED_PATH }; '
            + buildShellCommand(receiver.origin + pathSuffix, '/hooks', TRIGGER_UID, TOKEN, VARIABLE, 'powershell');
        const exitCode = await run('powershell.exe', ['-NoProfile', '-NonInteractive', '-Command', command], {
            env: { ...process.env, TYPED_PATH: path },
        });

        return { exitCode, request: receiver.requests[0] };
    }

    maybe('posts to the trigger with the bearer token', async () => {
        const { exitCode, request } = await fire(PATHS['no space at all']);

        expect(exitCode).toBe(0);
        expect(request?.method).toBe('POST');
        expect(request?.auth).toBe('Bearer ' + TOKEN);
        expect(request?.url).toBe('/hooks/triggers/' + TRIGGER_UID);
    });

    maybe.each(pathsFor(false))('delivers a path with %s unchanged', async (_label, path) => {
        const { exitCode, request } = await fire(path);

        expect(exitCode).toBe(0);
        expect(decodedTargetPaths(request?.body ?? '')).toEqual([path]);
    });

    maybe('exits non-zero when the app refuses the request', async () => {
        const { exitCode, request } = await fire(PATHS['no space at all'], '/refuse');

        expect(request).toBeDefined();
        expect(exitCode).not.toBe(0);
    });

    it('is no command for a source and takes no argument', () => {
        const command = buildShellCommand('https://h', '/hooks', TRIGGER_UID, TOKEN, VARIABLE, 'powershell');

        expect(command).not.toContain('$');
        expect(command).not.toContain('powershell.exe');
        expect(command).not.toContain(VARIABLE);
    });
});

describe('the script the guide has a Windows app run', () => {
    const guide = readFileSync('site/content/guides/connections/triggers-from-sonarr-and-radarr.md', 'utf8').replaceAll('\r\n', '\n');
    /** @param {string} title */
    const block = (title) => guide.match(new RegExp('```\\w+ title="' + title + '"\\n([^`]*)\\n```'))?.[1] ?? '';

    it.runIf(IS_WINDOWS).each(['C:\\Media\\$(Write-Output RAN).srt', "C:\\Media\\A; 'b' & %PATH%.srt"])('takes %s as data', (path) => {
        const folder = mkdtempSync(join(tmpdir(), 'tabularr-guide-'));
        const script = join(folder, 'tabularr.ps1');
        writeFileSync(script, block('tabularr.ps1') + '\n[Console]::Out.Write($env:TABULARR_PATH)\n');
        const [program, ...args] = block('What the Windows app runs').replace('C:\\Scripts\\tabularr.ps1', () => script).split(' ');
        const result = spawnSync(program, [...args, path], { encoding: 'utf8' });
        rmSync(folder, { recursive: true });

        expect([result.status, result.stdout]).toEqual([0, path]);
    });
});
