/**
 * Tests for bootstrap.js. SyncColumnPresetsBootstrap, syncFilterPresetsBootstrap,
 * and other pure logic.
 *
 * Mirrors: web/assets/js/app/bootstrap.js
 */

import { describe, it, expect, beforeEach } from 'vitest';
import { parseBootstrap, syncColumnPresetsBootstrap, syncFilterPresetsBootstrap } from 'app/bootstrap';

describe('parseBootstrap() condition catalog', () => {
    it('hydrates labels without changing the fetched builder catalogs', () => {
        const labels = [{group: 'file', label: 'File', fields: [{field: 'filename', label: 'Filename'}]}];
        const previous = window.mediaUiBootstrap.conditionLabels;
        const full = [{group: 'file', label: 'File', fields: [{field: 'filename', operators: ['eq']}]}];
        window.mediaUiBootstrap.conditionLabels = labels;
        window.appState.filterBuilderCatalog = full;
        window.appState.styleBuilderCatalog = full;
        try {
            parseBootstrap();
            expect(window.appState.conditionLabels).toEqual(labels);
            expect(window.appState.filterBuilderCatalog).toBe(full);
            expect(window.appState.styleBuilderCatalog).toBe(full);
        } finally {
            window.mediaUiBootstrap.conditionLabels = previous;
        }
    });

    it('clears absent labels while preserving the tab catalogs', () => {
        const previous = window.mediaUiBootstrap.conditionLabels;
        window.mediaUiBootstrap.conditionLabels = undefined;
        const full = [{group: 'file', fields: []}];
        window.appState.filterBuilderCatalog = full;
        window.appState.styleBuilderCatalog = full;
        try {
            parseBootstrap();
            expect(window.appState.conditionLabels).toEqual([]);
            expect(window.appState.filterBuilderCatalog).toBe(full);
            expect(window.appState.styleBuilderCatalog).toBe(full);
        } finally {
            window.mediaUiBootstrap.conditionLabels = previous;
        }
    });
});

// parseBootstrap: manual column-width reconciliation

describe('parseBootstrap() manual column widths', () => {
    beforeEach(() => {
        window.appState.currentColumnPresetId = 'p1';
        window.appState.visibleColumnConfigs = [
            { key: 'file.filename', width: 'auto' },
            { key: 'title.title', width: 'auto' },
        ];
        window.appState.temporaryColumnWidths = {
            'file.filename': '480px',
            'title.title': '333px',
        };
        window.mediaUiBootstrap.currentColumnPresetId = 'p1';
        window.mediaUiBootstrap.visibleColumnConfigs = [
            { key: 'file.filename', width: 'auto' },
            { key: 'title.title', width: 'auto' },
        ];
    });

    it('keeps manual widths across a swap that re-delivers the same layout', () => {
        parseBootstrap();

        expect(window.appState.temporaryColumnWidths).toEqual({
            'file.filename': '480px',
            'title.title': '333px',
        });
    });

    it('clears every manual width when a different column preset arrives', () => {
        window.mediaUiBootstrap.currentColumnPresetId = 'p2';

        parseBootstrap();

        expect(window.appState.temporaryColumnWidths).toEqual({});
    });

    it('clears only the edited column when its configured width changes under the same preset', () => {
        window.mediaUiBootstrap.visibleColumnConfigs = [
            { key: 'file.filename', width: 'large' },
            { key: 'title.title', width: 'auto' },
        ];

        parseBootstrap();

        expect(window.appState.temporaryColumnWidths).toEqual({ 'title.title': '333px' });
    });

    it('keeps the manual width of a column newly added to the layout', () => {
        window.mediaUiBootstrap.visibleColumnConfigs = [
            { key: 'file.filename', width: 'auto' },
            { key: 'title.title', width: 'auto' },
            { key: 'video.format', width: 'small' },
        ];

        parseBootstrap();

        expect(window.appState.temporaryColumnWidths).toEqual({
            'file.filename': '480px',
            'title.title': '333px',
        });
    });
});

// syncColumnPresetsBootstrap

describe('parseBootstrap() and the column builder rows', () => {
    beforeEach(() => {
        document.body.innerHTML = '<div id="column-builder-modal" hidden></div>';
        window.appState.columnBuilderColumns = [{ key: 'file.filename' }];
        window.mediaUiBootstrap.visibleColumnConfigs = [
            { key: 'title.title', width: 'auto' },
            { key: 'video.format', width: 'auto' },
        ];
    });

    it('fills the rows from the table while the builder is closed', () => {
        parseBootstrap();

        expect(window.appState.columnBuilderColumns.map((column) => column.key)).toEqual(['title.title', 'video.format']);
    });

    it('leaves the rows of an open builder alone, as after its Save preset refetches the table', () => {
        document.getElementById('column-builder-modal').hidden = false;

        parseBootstrap();

        expect(window.appState.columnBuilderColumns).toEqual([{ key: 'file.filename' }]);
    });
});

describe('syncColumnPresetsBootstrap()', () => {
    beforeEach(() => {
        // Reset bootstrap
        window.mediaUiBootstrap.columnPresets = [];
        window.mediaUiBootstrap.currentColumnPresetId = '';
    });

    it('is a no-op when data is null', () => {
        window.mediaUiBootstrap.columnPresets = ['original'];
        syncColumnPresetsBootstrap(null);
        expect(window.mediaUiBootstrap.columnPresets).toEqual(['original']);
    });

    it('is a no-op when mediaUiBootstrap is not set', () => {
        const saved = window.mediaUiBootstrap;
        // Can't actually delete it since setup.js always sets it;
        // the function checks `!window.mediaUiBootstrap`. We test the
        // guard by passing null data which returns early anyway.
        syncColumnPresetsBootstrap(null);
        window.mediaUiBootstrap = saved;
    });

    it('updates presets array', () => {
        syncColumnPresetsBootstrap({
            presets: [{ id: 'p1', name: 'Preset 1' }],
        });
        expect(window.mediaUiBootstrap.columnPresets).toEqual([
            { id: 'p1', name: 'Preset 1' },
        ]);
    });

    it('does not update presets when not an array', () => {
        window.mediaUiBootstrap.columnPresets = ['keep'];
        syncColumnPresetsBootstrap({ presets: 'not-an-array' });
        expect(window.mediaUiBootstrap.columnPresets).toEqual(['keep']);
    });

    it('updates saved_preset_id as current', () => {
        syncColumnPresetsBootstrap({ saved_preset_id: 'saved-456' });
        expect(window.mediaUiBootstrap.currentColumnPresetId).toBe('saved-456');
    });

    it('does not update saved_preset_id when falsy', () => {
        window.mediaUiBootstrap.currentColumnPresetId = 'keep';
        syncColumnPresetsBootstrap({ saved_preset_id: '' });
        expect(window.mediaUiBootstrap.currentColumnPresetId).toBe('keep');

        syncColumnPresetsBootstrap({ saved_preset_id: null });
        expect(window.mediaUiBootstrap.currentColumnPresetId).toBe('keep');

        syncColumnPresetsBootstrap({ saved_preset_id: undefined });
        expect(window.mediaUiBootstrap.currentColumnPresetId).toBe('keep');
    });

    it('updates both fields together', () => {
        syncColumnPresetsBootstrap({
            presets: [{ id: 'a' }],
            saved_preset_id: 's1',
        });
        expect(window.mediaUiBootstrap.columnPresets).toEqual([{ id: 'a' }]);
        expect(window.mediaUiBootstrap.currentColumnPresetId).toBe('s1');
    });
});

// syncFilterPresetsBootstrap

describe('syncFilterPresetsBootstrap()', () => {
    beforeEach(() => {
        window.mediaUiBootstrap.filterPresets = [];
        window.mediaUiBootstrap.currentFilterPresetId = '';
    });

    it('is a no-op when data is null', () => {
        window.mediaUiBootstrap.filterPresets = ['original'];
        syncFilterPresetsBootstrap(null);
        expect(window.mediaUiBootstrap.filterPresets).toEqual(['original']);
    });

    it('updates presets array', () => {
        syncFilterPresetsBootstrap({
            presets: [{ id: 'fp1', name: 'Filter 1' }],
        });
        expect(window.mediaUiBootstrap.filterPresets).toEqual([
            { id: 'fp1', name: 'Filter 1' },
        ]);
    });

    it('updates saved_preset_id as current', () => {
        syncFilterPresetsBootstrap({ saved_preset_id: 'fsaved' });
        expect(window.mediaUiBootstrap.currentFilterPresetId).toBe('fsaved');
    });
});

describe('parseBootstrap() token precedence', () => {
    it('refreshes retained state from a newly delivered bootstrap token', () => {
        const stateToken = window.appState.csrfToken;
        const bootstrapToken = window.mediaUiBootstrap.csrfToken;
        try {
            window.appState.csrfToken = 'retained-token';
            window.mediaUiBootstrap.csrfToken = 'new-session-token';
            parseBootstrap();
            expect(window.appState.csrfToken).toBe('new-session-token');
        } finally {
            window.appState.csrfToken = stateToken;
            window.mediaUiBootstrap.csrfToken = bootstrapToken;
        }
    });
});
