/**
 * Holds that a toast which reports something that ended after a wait goes to the corner stack.
 *
 * Mirrors: web/assets/js/app/toast.js
 *
 * A toast finds its place from the element the reader last pressed or focused, which is right
 * for a toast that answers a click at once. A task's result or an event that Mercure pushes
 * arrives later, when the reader has moved on, so beside the last click it lands in a random
 * place, such as Set Episode Order's result over the season table of an Episode Matching card.
 * Such a toast passes `{placement: "stack"}`.
 *
 * The guard reads every module, follows each callback given to `followJob()` or
 * `followRestoreJob()`, each handler of an event app/mercure raises, and each callback given to
 * `onMercureEvent()`, into the functions of the same module they call, and requires every toast
 * shown there to pass the stack placement.
 */

import {describe, expect, it} from 'vitest';
import {readFileSync, readdirSync} from 'node:fs';
import path from 'node:path';

const JS_ROOT = path.resolve(__dirname, '../../web/assets/js/app');

/** The events app/mercure raises when the hub pushes something, read from the module itself. */
const PUSHED = [...readFileSync(path.join(JS_ROOT, 'mercure.js'), 'utf8').matchAll(/new CustomEvent\("([\w:-]+)"/g)].map((m) => m[1])
    .concat(['task-run-ended']);

/**
 * The index just past the bracket that closes the one at `open`, skipping strings, template
 * literals, and comments, or -1.
 *
 * @param {string} text @param {number} open
 */
function closing(text, open) {
    const pairs = {'(': ')', '{': '}', '[': ']'};
    const stack = [];
    for (let i = open; i < text.length; i++) {
        const c = text[i];
        if (c === '"' || c === "'" || c === '`') {
            for (i++; i < text.length && text[i] !== c; i++) {
                if (text[i] === '\\') {
                    i++;
                }
            }
            continue;
        }
        if (c === '/' && text[i + 1] === '/') {
            i = text.indexOf('\n', i);
            continue;
        }
        if (c === '/' && text[i + 1] === '*') {
            i = text.indexOf('*/', i) + 1;
            continue;
        }
        if (pairs[c]) {
            stack.push(pairs[c]);
        } else if (c === ')' || c === '}' || c === ']') {
            stack.pop();
            if (stack.length === 0) {
                return i + 1;
            }
        }
    }
    return -1;
}

/** The body of each function the module declares, by its name. @param {string} text */
function functions(text) {
    const found = new Map();
    for (const m of text.matchAll(/(?:async\s+)?function\s+(\w+)\s*\(/g)) {
        const params = text.indexOf('(', m.index);
        const open = text.indexOf('{', closing(text, params));
        found.set(m[1], text.slice(open, closing(text, open)));
    }
    return found;
}

/** The arguments of every call that waits on a job or on a pushed event. @param {string} text */
function waits(text) {
    const calls = [];
    const pushed = PUSHED.map((name) => name.replace(/[-:]/g, (c) => '\\' + c)).join('|');
    const pattern = new RegExp(`\\b(?:followJob|followRestoreJob|onMercureEvent)\\(|addEventListener\\("(?:${pushed})"`, 'g');
    for (const m of text.matchAll(pattern)) {
        if (/export\s+function\s*$/.test(text.slice(Math.max(0, m.index - 30), m.index))) {
            continue;
        }
        const open = text.indexOf('(', m.index);
        calls.push({at: text.slice(0, m.index).split('\n').length, args: text.slice(open, closing(text, open))});
    }
    return calls;
}

/** Each toast `code` shows itself, with whether it goes to the stack. @param {string} code */
function toastsIn(code) {
    return [...code.matchAll(/\btoast(?:\.(\w+)|\[\w+\])\(/g)].map((m) => {
        const open = m.index + m[0].length - 1;
        const args = code.slice(open, closing(code, open));
        return {call: ('toast' + (m[1] ? '.' + m[1] : '[…]') + args).replace(/\s+/g, ' ').slice(0, 120), stack: /placement:\s*"stack"/.test(args)};
    });
}

/**
 * Each toast a wait's callback shows, itself or through a function of the module it calls or
 * names as the handler. A function one step further is not followed, because it is as often a
 * dialog the end opens, whose own toasts answer a click in it.
 *
 * @param {string} code @param {Map<string, string>} declared
 */
function toastsReached(code, declared) {
    // A name inside a string, such as a task key, calls nothing.
    const bare = code.replace(/"(?:[^"\\]|\\.)*"|'(?:[^'\\]|\\.)*'/g, '""');
    const names = new Set([...bare.matchAll(/\b(\w+)\b/g)].map((m) => m[1]).filter((name) => declared.has(name)));
    return [...toastsIn(code), ...[...names].flatMap((name) => toastsIn(declared.get(name) ?? ''))];
}

describe('a toast that reports something ended after a wait', () => {
    it('goes to the corner stack, never beside what was last clicked', () => {
        const misplaced = [];
        let followed = 0;
        for (const file of readdirSync(JS_ROOT).filter((name) => name.endsWith('.js') && name !== 'mercure.js')) {
            const text = readFileSync(path.join(JS_ROOT, file), 'utf8');
            const declared = functions(text);
            for (const wait of waits(text)) {
                followed++;
                for (const shown of toastsReached(wait.args, declared)) {
                    if (!shown.stack) {
                        misplaced.push(`${file}:${wait.at} ${shown.call}`);
                    }
                }
            }
        }

        expect(followed).toBeGreaterThan(30);
        expect([...new Set(misplaced)]).toEqual([]);
    });
});
