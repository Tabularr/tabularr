import {afterEach, describe, expect, it} from 'vitest';
import {LEVELS, levelAtLeast, parseLines, taskLogLine} from 'app/log-lines';

afterEach(() => {
    document.body.innerHTML = '';
});

describe('parseLines()', () => {
    it('joins partial chunks and keeps the final unfinished line', () => {
        const first = parseLines('[WARN', '', '');
        expect(first).toEqual({lines: [], carry: '[WARN', prevLevel: 'INFO'});
        const second = parseLines('ING] First\r\nTrace\n[ERROR] Last', first.carry, first.prevLevel);
        expect(second).toEqual({
            lines: [{text: '[WARNING] First', level: 'WARNING'}, {text: 'Trace', level: 'WARNING'}],
            carry: '[ERROR] Last', prevLevel: 'WARNING',
        });
        expect(parseLines('\nContinuation\n', second.carry, second.prevLevel)).toEqual({
            lines: [{text: '[ERROR] Last', level: 'ERROR'}, {text: 'Continuation', level: 'ERROR'}],
            carry: '', prevLevel: 'ERROR',
        });
    });

    it('uses INFO until a recognized severity prefix appears', () => {
        expect(parseLines('Plain\n[BOGUS] Text\n[DEBUG] Detail\n\n', '', '')).toEqual({
            lines: [
                {text: 'Plain', level: 'INFO'}, {text: '[BOGUS] Text', level: 'INFO'},
                {text: '[DEBUG] Detail', level: 'DEBUG'}, {text: '', level: 'DEBUG'},
            ],
            carry: '', prevLevel: 'DEBUG',
        });
    });

    it('preserves the previous level and carry when a chunk is empty', () => {
        expect(parseLines('', 'unfinished', 'NOTICE')).toEqual({lines: [], carry: 'unfinished', prevLevel: 'NOTICE'});
    });

    it.each(['DEBUG', 'VERBOSE', 'INFO', 'NOTICE', 'WARNING', 'ERROR'])('reads the %s prefix', (level) => {
        expect(parseLines(`[${level}] Message\n`, '', 'INFO').lines).toEqual([{text: `[${level}] Message`, level}]);
    });
});

describe('levelAtLeast()', () => {
    it('orders all supported severities', () => {
        expect(LEVELS).toEqual(['DEBUG', 'VERBOSE', 'INFO', 'NOTICE', 'WARNING', 'ERROR']);
        for (const [index, level] of LEVELS.entries()) {
            for (const [floor, minimum] of LEVELS.entries()) {
                expect(levelAtLeast(level, minimum), `${level} at ${minimum}`).toBe(index >= floor);
            }
        }
    });

    it('keeps lines visible when either severity is unknown', () => {
        expect(levelAtLeast('UNKNOWN', 'ERROR')).toBe(true);
        expect(levelAtLeast('DEBUG', 'UNKNOWN')).toBe(true);
    });
});

describe('taskLogLine()', () => {
    it('extracts record identity while keeping the timestamp and output', () => {
        const prefix = '[ERROR] 2026-10-05 12:34:56.789 -07:00: ';
        expect(taskLogLine(prefix + '[job=42 pid=123 seq=9] Conversion failed.')).toEqual({
            id: '42/123/9', job: '42', text: prefix + 'Conversion failed.',
        });
    });

    it.each([
        'Plain output',
        '[INFO] 2026-10-05 12:34:56 +00:00: [job=42 pid=123 seq=9] Missing milliseconds',
        '[INFO] 2026-10-05 12:34:56.789 +00:00: [job=x pid=123 seq=9] Invalid job',
        'Output mentioning [job=42 pid=123 seq=9]',
    ])('preserves output without a complete record identity: %s', (line) => {
        expect(taskLogLine(line)).toEqual({id: '', job: '', text: line});
    });
});
