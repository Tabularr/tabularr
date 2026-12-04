import {execFileSync} from 'node:child_process';
import {runInNewContext} from 'node:vm';
import {resolve} from 'node:path';
import {describe, expect, it, vi} from 'vitest';

/**
 * Renders the migration page without booting the application or opening a database. The
 * server words the step line, "Step 1,234 of 2,345", and counts the backup as a step, so the
 * page and its live updates show the line as the server words it.
 */
function renderProgress() {
    return execFileSync('php', ['-r', `
        require 'vendor/autoload.php';
        $renderer = new App\\Web\\Templating\\ViewRenderer('src/Web/Views');
        echo $renderer->render('pages/migration.php', [
            'status' => 'running', 'stepLine' => 'Step 1,234 of 2,345',
            'percent' => 53, 'cspNonce' => 'test',
        ]);
    `], {cwd: resolve(import.meta.dirname, '../..'), encoding: 'utf8'});
}

describe('migration step line', () => {
    it('shows the step line the server words', () => {
        document.body.innerHTML = renderProgress();
        expect(document.querySelector('.gate-progress-label').textContent.trim()).toBe('Step 1,234 of 2,345');
        document.body.innerHTML = '';
    });

    it('shows each live step line with its name as text', async () => {
        document.body.innerHTML = renderProgress();
        const script = document.querySelector('script').textContent;
        const timers = [];
        const request = vi.fn().mockResolvedValue({ok: true, json: async () => ({
            status: 'running', stepLine: 'Step 2 of 10', percent: 10, stepLabel: '<Index step>',
        })});
        const location = {reload: vi.fn()};
        runInNewContext(script, {
            document, fetch: request,
            window: {setTimeout: (callback) => timers.push(callback), location},
        });
        expect(timers).toHaveLength(1);

        timers.shift()();
        await vi.waitFor(() => expect(timers).toHaveLength(1));

        expect(request).toHaveBeenCalledWith('/migration-status', expect.any(Object));
        expect(document.querySelector('.gate-progress-label').textContent).toBe('Step 2 of 10: <Index step>');
        expect(document.querySelector('.gate-progress-label').children).toHaveLength(0);
        expect(location.reload).not.toHaveBeenCalled();
        document.body.innerHTML = '';
    });
});
