import {execFileSync} from 'node:child_process';
import {resolve} from 'node:path';
import {expect, it} from 'vitest';
import {renderOptionFields} from 'app/task-picker-fields';

it('checks the request to the connections from the registry when no settings row exists', () => {
    const fixture = resolve('tests/Support/Config/TaskPickerRegistryDefaults.php');
    const definition = JSON.parse(execFileSync('php', [fixture], {encoding: 'utf8'}));
    const host = document.createElement('div');
    host.innerHTML = renderOptionFields(definition);

    const checkbox = host.querySelector('input[data-option-key="ask_connections_to_rescan"]');
    expect(checkbox).toBeInstanceOf(HTMLInputElement);
    expect(checkbox.type).toBe('checkbox');
    expect(checkbox.checked).toBe(true);
});
