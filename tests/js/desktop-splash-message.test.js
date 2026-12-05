// @vitest-environment jsdom
import {readFileSync} from 'node:fs';
import {describe, expect, it} from 'vitest';
import {blocksOf, render} from '../../desktop/assets/splash-message.js';

// The start screen's message is plain text, because the same text is a notification, a line in a
// log, and the startup issue file. An empty line parts two paragraphs, a line that starts with
// "- " is a way out, and a line indented by four spaces is a path or a command. The start screen
// shows each paragraph as text that wraps at the width of the block, the ways out as a bulleted
// list, and a path or a command on a line of its own in a monospace font.
const report = [
    'Another program is using port 7676, so Tabularr cannot start:',
    '    C:\\Windows\\System32\\WindowsPowerShell\\v1.0\\powershell.exe (pid 12256)',
    '',
    'To start Tabularr, do one of these:',
    '- Close that program.',
    '- Give Tabularr another port. Set "server.port" to a free one, such as 7677, in this file, and then start Tabularr again:',
    '    C:\\ProgramData\\Tabularr\\config.json',
    '',
    'If other devices on your network use Tabularr, an administrator runs this command in PowerShell:',
    '    Set-NetFirewallRule -DisplayName Tabularr -LocalPort 7677',
    '',
    'Tabularr Server is waiting, and starts by itself once the port is free.',
].join('\r\n');

describe('the start screen message', () => {
    it('reads paragraphs, a list whose item holds its path, and a command', () => {
        expect(blocksOf(report)).toEqual([
            {kind: 'text', lines: ['Another program is using port 7676, so Tabularr cannot start:']},
            {kind: 'code', lines: ['C:\\Windows\\System32\\WindowsPowerShell\\v1.0\\powershell.exe (pid 12256)']},
            {kind: 'text', lines: ['To start Tabularr, do one of these:']},
            {
                kind: 'list',
                items: [
                    {text: 'Close that program.', code: []},
                    {
                        text: 'Give Tabularr another port. Set "server.port" to a free one, such as 7677, in this file, and then start Tabularr again:',
                        code: ['C:\\ProgramData\\Tabularr\\config.json'],
                    },
                ],
            },
            {kind: 'text', lines: ['If other devices on your network use Tabularr, an administrator runs this command in PowerShell:']},
            {kind: 'code', lines: ['Set-NetFirewallRule -DisplayName Tabularr -LocalPort 7677']},
            {kind: 'text', lines: ['Tabularr Server is waiting, and starts by itself once the port is free.']},
        ]);
    });

    it('draws paragraphs, a bulleted list, and monospace lines, with the text as it was', () => {
        const box = document.createElement('div');
        render(box, report);

        expect(box.querySelectorAll(':scope > p')).toHaveLength(4);
        expect([...box.querySelectorAll('ul > li')].map((item) => item.firstChild.textContent)).toEqual([
            'Close that program.',
            'Give Tabularr another port. Set "server.port" to a free one, such as 7677, in this file, and then start Tabularr again:',
        ]);
        expect([...box.querySelectorAll('code')].map((code) => code.textContent)).toEqual([
            'C:\\Windows\\System32\\WindowsPowerShell\\v1.0\\powershell.exe (pid 12256)',
            'C:\\ProgramData\\Tabularr\\config.json',
            'Set-NetFirewallRule -DisplayName Tabularr -LocalPort 7677',
        ]);
        expect(box.querySelector('ul > li code').closest('li')).not.toBeNull();
        expect(box.dataset.text).toBe(report);
    });

    it('keeps a message without the layout as the lines it has, and writes no markup from the text', () => {
        const box = document.createElement('div');
        render(box, 'Tabularr did not start.\n\nWindows said:\n<b>refused</b>');

        expect([...box.querySelectorAll('p')].map((p) => p.textContent)).toEqual(['Tabularr did not start.', 'Windows said:\n<b>refused</b>']);
        expect(box.querySelector('b')).toBeNull();
    });

    it('writes nothing again for the same text, so a status region is not read out twice', () => {
        const box = document.createElement('div');
        render(box, report);
        const first = box.firstChild;
        render(box, report);

        expect(box.firstChild).toBe(first);
    });

    // A failure message is wide enough that a typical program path in the monospace font stands on
    // one line, as the report puts it on a line of its own. C:\Windows\System32\WindowsPowerShell's
    // powershell.exe with its pid wrapped its "(pid" at 64 characters.
    it('is wide enough for a program path on one line when it reports a failure', () => {
        const page = readFileSync('desktop/assets/index.html', 'utf8');
        const rule = /#message\.is-failure \{([^}]*)\}/.exec(page);

        expect(rule?.[1]).toContain('max-width: 72ch;');
    });
});
