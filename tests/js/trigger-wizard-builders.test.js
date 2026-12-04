/**
 * The trigger wizard's URL, header and command builders, and the source mapping it saves.
 *
 * Mirrors: web/assets/js/app/trigger-wizard.js
 */

import { describe, it, expect } from 'vitest';
import {
    buildShellCommand,
    buildTriggerUrl,
    buildWebhookHeaderValue,
    DEFAULT_PATH_VARIABLE,
    isPathVariable,
    isSourceCommandFormat,
    sourceChoice,
    storedSource,
    suggestTriggerName,
    triggerUrlName,
} from 'app/trigger-wizard';

/** The id of a saved trigger. */
const TRIGGER_UID = '4f9c2e1a0b7d4c3e8a6f5b2d1c0e9a87';

describe('buildTriggerUrl()', () => {
    it('builds a token-less URL, because the hooks read the token only from the header', () => {
        const url = buildTriggerUrl('https://media.example.com', '/hooks', TRIGGER_UID);
        expect(url).toBe('https://media.example.com/hooks/triggers/4f9c2e1a0b7d4c3e8a6f5b2d1c0e9a87');
        expect(url).not.toContain('token=');
    });

    it('accepts a string id', () => {
        expect(buildTriggerUrl('http://host:7677', '/hooks', 'a/b')).toBe('http://host:7677/hooks/triggers/a%2Fb');
    });

    it('returns empty until the trigger is saved', () => {
                expect(buildTriggerUrl('https://h', '/hooks', '')).toBe('');
        expect(buildTriggerUrl('https://h', '/hooks', null)).toBe('');
        expect(buildTriggerUrl('https://h', '/hooks', { uid: '', name: 'Imports' })).toBe('');
    });

    it('ends with the name when the trigger is passed with one', () => {
        expect(buildTriggerUrl('https://h', '/hooks', { uid: TRIGGER_UID, name: 'Radarr: Clean Subtitle Files' }))
            .toBe('https://h/hooks/triggers/4f9c2e1a0b7d4c3e8a6f5b2d1c0e9a87/radarr-clean-subtitle-files');
        expect(buildTriggerUrl('https://h', '/hooks', { uid: TRIGGER_UID, name: 'Imports' }))
            .toBe('https://h/hooks/triggers/4f9c2e1a0b7d4c3e8a6f5b2d1c0e9a87/imports');
    });

    it('leaves the name out when nothing of it fits a URL', () => {
        expect(buildTriggerUrl('https://h', '/hooks', { uid: TRIGGER_UID, name: '字幕' })).toBe('https://h/hooks/triggers/4f9c2e1a0b7d4c3e8a6f5b2d1c0e9a87');
        expect(buildTriggerUrl('https://h', '/hooks', { uid: TRIGGER_UID, name: '' })).toBe('https://h/hooks/triggers/4f9c2e1a0b7d4c3e8a6f5b2d1c0e9a87');
    });

    it('carries the name into a command too', () => {
        expect(buildShellCommand('https://h', '/hooks', { uid: TRIGGER_UID, name: 'Bazarr subs' }, 'tbr_x'))
            .toContain('"https://h/hooks/triggers/4f9c2e1a0b7d4c3e8a6f5b2d1c0e9a87/bazarr-subs"');
    });
});

describe('triggerUrlName()', () => {
    it.each([
        ['Radarr: Clean Subtitle Files', 'radarr-clean-subtitle-files'],
        ['  Édition spéciale ', 'edition-speciale'],
        ['4K -> 1080p (HDR)', '4k-1080p-hdr'],
        ['--', ''],
    ])('turns %j into %j', (name, slug) => {
        expect(triggerUrlName(name)).toBe(slug);
    });

    it('cuts a long name back to a whole word within 60 characters', () => {
        const slug = triggerUrlName('Radarr: Clean Subtitle Files then Edit Tracks with the English preset for the cinema');

        expect(slug.length).toBeLessThanOrEqual(60);
        expect(slug).toBe('radarr-clean-subtitle-files-then-edit-tracks-with-the');
    });

    it('keeps a word that ends exactly at the limit', () => {
        const name = 'a'.repeat(55) + ' bbbb cc';

        expect(triggerUrlName(name)).toBe('a'.repeat(55) + '-bbbb');
    });
});

describe('suggestTriggerName()', () => {
    it('joins the source and the task', () => {
        expect(suggestTriggerName('Radarr', 'Clean Subtitle Files', new Set())).toBe('Radarr: Clean Subtitle Files');
    });

    it('offers nothing until a task is chosen', () => {
        expect(suggestTriggerName('Radarr', '', new Set())).toBe('');
    });

    it('numbers from 2 past every taken name', () => {
        const taken = new Set(['radarr: clean subtitle files', 'radarr: clean subtitle files 2']);

        expect(suggestTriggerName('Radarr', 'Clean Subtitle Files', taken)).toBe('Radarr: Clean Subtitle Files 3');
    });
});

describe('buildWebhookHeaderValue()', () => {
    it('prefixes the token with "Bearer "', () => {
        expect(buildWebhookHeaderValue('tbr_abc123')).toBe('Bearer tbr_abc123');
        expect(buildWebhookHeaderValue('  tbr_x  ')).toBe('Bearer tbr_x');
    });

    it('returns empty when no token is given', () => {
        expect(buildWebhookHeaderValue('')).toBe('');
        expect(buildWebhookHeaderValue('   ')).toBe('');
    });
});

describe('storedSource() and sourceChoice()', () => {
    it.each([
        ['sonarr', 'sonarr'],
        ['radarr', 'radarr'],
        ['bazarr', 'bazarr'],
        ['custom-webhook', 'script'],
        ['custom-command', 'script'],
    ])('stores %s as %s', (choice, stored) => {
        expect(storedSource(choice)).toBe(stored);
    });

    it('opens a stored script as Custom Webhook and every other source as itself', () => {
        expect(sourceChoice('script')).toBe('custom-webhook');
        expect(sourceChoice('sonarr')).toBe('sonarr');
        expect(sourceChoice('bazarr')).toBe('bazarr');
        expect(sourceChoice('')).toBe('');
    });
});

describe('isPathVariable()', () => {
    it.each(['TABULARR_PATH', 'sonarr_episodefile_path', '_x', 'A1'])('accepts %j', (name) => {
        expect(isPathVariable(name)).toBe(true);
    });

    it.each(['', '1A', 'A B', 'A-B', 'A.B', '$A', '%A%', '{{path}}', "A'", 'A"', 'A\nB', 'É', undefined])('refuses %j', (name) => {
        expect(isPathVariable(name)).toBe(false);
    });
});

describe('buildShellCommand()', () => {
    const FORMATS = /** @type {Array<"unix"|"windows"|"powershell">} */ (['unix', 'windows', 'powershell']);

    it('builds the Linux and macOS command', () => {
        expect(buildShellCommand('http://host:7676', '/hooks', TRIGGER_UID, 'tbr_x', 'SAB_FILE')).toBe(
            "sh -c 'curl -fsS -X POST \"http://host:7676/hooks/triggers/4f9c2e1a0b7d4c3e8a6f5b2d1c0e9a87\" -H \"Authorization: Bearer tbr_x\""
            + " --data-urlencode \"targetPaths[]=$SAB_FILE\"'",
        );
    });

    it('builds the Windows command', () => {
        expect(buildShellCommand('http://host:7676', '/hooks', TRIGGER_UID, 'tbr_x', 'SAB_FILE', 'windows')).toBe(
            "powershell.exe -NoProfile -NonInteractive -Command \"Invoke-RestMethod -Method Post -Uri 'http://host:7676/hooks/triggers/4f9c2e1a0b7d4c3e8a6f5b2d1c0e9a87'"
            + " -Headers @{ Authorization = 'Bearer tbr_x' }"
            + " -Body @{ 'targetPaths[]' = [Environment]::GetEnvironmentVariable('SAB_FILE') } -ErrorAction Stop\"",
        );
    });

    it('builds a prompt command that asks for the path and reads no variable', () => {
        const cmd = buildShellCommand('http://host:7676', '/hooks', TRIGGER_UID, 'tbr_x', 'SAB_FILE', 'powershell');

        expect(cmd).toBe(
            "Invoke-RestMethod -Method Post -Uri 'http://host:7676/hooks/triggers/4f9c2e1a0b7d4c3e8a6f5b2d1c0e9a87'"
            + " -Headers @{ Authorization = 'Bearer tbr_x' } -Body @{ 'targetPaths[]' = (Read-Host 'Path') } -ErrorAction Stop",
        );
    });

    it('reads the default variable when none is named', () => {
        expect(DEFAULT_PATH_VARIABLE).toBe('TABULARR_PATH');
        expect(buildShellCommand('https://h', '/hooks', TRIGGER_UID, 'tbr_x')).toContain('$TABULARR_PATH"');
    });

    it.each(FORMATS)('carries no placeholder in the %s format', (format) => {
        expect(buildShellCommand('https://h', '/hooks', TRIGGER_UID, 'tbr_x', 'SAB_FILE', format)).not.toMatch(/\{\{|\}\}|%/);
    });

    it.each(FORMATS)('builds nothing in the %s format for a name that is no variable', (format) => {
        expect(buildShellCommand('https://h', '/hooks', TRIGGER_UID, 'tbr_x', '{{path}}', format)).toBe('');
        expect(buildShellCommand('https://h', '/hooks', TRIGGER_UID, 'tbr_x', '', format)).toBe('');
    });

    it.each(FORMATS)('posts to the trigger in the %s format, with nothing in the query string', (format) => {
        const cmd = buildShellCommand('https://h', '/hooks', TRIGGER_UID, 'tbr_x', 'SAB_FILE', format);

        expect(cmd).toContain('https://h/hooks/triggers/' + TRIGGER_UID);
        expect(cmd).toContain('targetPaths[]');
        expect(cmd).not.toContain('/tasks');
        expect(cmd).not.toContain('?');
    });

    it('shows a placeholder instead of an empty Bearer when no token is picked', () => {
        const cmd = buildShellCommand('https://h', '/hooks', TRIGGER_UID, '');
        expect(cmd).toContain('Authorization: Bearer <your token>');
    });

    it('returns empty until the trigger is saved', () => {
                expect(buildShellCommand('https://h', '/hooks', '', 'tbr_x')).toBe('');
    });

    it('names the formats a source runs, and says PowerShell Prompt is not one of them', () => {
        expect(isSourceCommandFormat('unix')).toBe(true);
        expect(isSourceCommandFormat('windows')).toBe(true);
        expect(isSourceCommandFormat('powershell')).toBe(false);
        expect(isSourceCommandFormat('')).toBe(false);
        expect(isSourceCommandFormat('constructor')).toBe(false);
    });
});
