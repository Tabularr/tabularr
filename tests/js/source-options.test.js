import { describe, expect, it } from 'vitest';
import { buildSourceOptions, sourceGroupsForReferences, updateBuilderSourceWarning } from 'app/source-options';

describe('buildSourceOptions()', () => {
    it('reads a fourth media server lazily and keeps catalog family order', () => {
        const bootstrap = window.mediaUiBootstrap;
        try {
            window.mediaUiBootstrap = undefined;
            buildSourceOptions([{ group: 'file', label: 'File' }]);
            window.mediaUiBootstrap = {
                ...bootstrap,
                mediaServers: [
                    ...bootstrap.mediaServers,
                    { type: 'fakeserver', label: 'Fake Server', icon: null },
                ],
            };
            const options = buildSourceOptions([
                { group: 'fakeserver_entry', label: 'Fake Episode' },
                { group: 'emby_file', label: 'Emby File' },
                { group: 'mediamanager_file', label: 'Servarr File' },
                { group: 'jellyfin_file', label: 'Jellyfin File' },
                { group: 'calc_file', label: 'File' },
                { group: 'plex_file', label: 'Plex File' },
                { group: 'fakeserver_title', label: 'Fake Title' },
                { group: 'fakeserver_file', label: 'Fake File' },
                { group: 'music', label: 'Music Tags' },
            ]);

            expect(options.map((option) => option.value)).toEqual([
                'extra', 'calc', 'servarr', 'plex', 'jellyfin', 'emby', 'fakeserver',
            ]);
            const fake = options.at(-1);
            expect(fake).toMatchObject({
                value: 'fakeserver', label: 'Fake Server', icon: null, iconTitle: 'Fake Server metadata',
            });
            expect(fake.children.map((child) => child.value)).toEqual([
                'fakeserver_file', 'fakeserver_title', 'fakeserver_entry',
            ]);
            expect(fake.children.every((child) => child.icon === fake.icon && child.iconTitle === fake.iconTitle)).toBe(true);
            window.mediaUiBootstrap = bootstrap;
            expect(buildSourceOptions([{ group: 'fakeserver_file', label: 'Fake File' }])[0].children).toBeUndefined();
        } finally {
            window.mediaUiBootstrap = bootstrap;
        }
    });

    it('gives each metadata provider its own family after the media servers', () => {
        const bootstrap = window.mediaUiBootstrap;
        try {
            window.mediaUiBootstrap = {
                ...bootstrap,
                metadataProviders: [
                    { type: 'themoviedb', label: 'TMDB', logo: 'tmdb' },
                    { type: 'fakeprovider', label: 'Fake Provider', logo: null },
                ],
            };
            const options = buildSourceOptions([
                { group: 'fakeprovider_title', label: 'Fake Provider Title' },
                { group: 'themoviedb_entry', label: 'TMDB Episode' },
                { group: 'plex_title', label: 'Plex Title' },
                { group: 'themoviedb_title', label: 'TMDB Title' },
                { group: 'themoviedb_volume', label: 'TMDB Season' },
            ]);

            expect(options.map((option) => option.value)).toEqual(['plex', 'themoviedb', 'fakeprovider']);
            const tmdb = options[1];
            expect(tmdb).toMatchObject({ label: 'TMDB', iconTitle: 'TMDB metadata' });
            expect(tmdb.children.map((child) => child.value)).toEqual([
                'themoviedb_title', 'themoviedb_volume', 'themoviedb_entry',
            ]);
            expect(options[2].children.map((child) => child.value)).toEqual(['fakeprovider_title']);
        } finally {
            window.mediaUiBootstrap = bootstrap;
        }
    });

    it('uses supplied library vocabulary in source labels and tooltips', () => {
        const options = buildSourceOptions([
            { group: 'volume', label: 'Season' },
            { group: 'entry', label: 'Episode' },
            { group: 'calc_volume', label: 'Calc: Season' },
        ]);
        expect(options.find((o) => o.value === 'volume').iconTitle).toBe('Season metadata');
        expect(options.find((o) => o.value === 'entry').iconTitle).toBe('Episode metadata');
        expect(options.find((o) => o.value === 'calc').children[0].iconTitle).toBe('Season metadata');
    });
    it('keeps local sources at the top level and nests Servarr / Plex under submenu parents', () => {
        const options = buildSourceOptions([
            { group: 'plex_file', label: 'Plex File' },
            { group: 'video', label: 'Video' },
            { group: 'entry', label: 'Episode / Track' },
            { group: 'mediamanager_entry', label: 'Servarr Episode / Track' },
            { group: 'file', label: 'File' },
            { group: 'title', label: 'Title' },
            { group: 'plex_title', label: 'Plex Title' },
            { group: 'general', label: 'General' },
            { group: 'volume', label: 'Season / Disc' },
            { group: 'mediamanager_file', label: 'Servarr File' },
            { group: 'mediamanager_title', label: 'Servarr Title' },
            { group: 'plex_entry', label: 'Plex Episode / Track' },
            { group: 'plex_volume', label: 'Plex Season / Disc' },
            { group: 'mediamanager_volume', label: 'Servarr Season / Disc' },
        ]);

        // Top level: the primary/other groups, then a single Servarr and a single Plex parent.
        expect(options.map((option) => option.value)).toEqual([
            'file', 'title', 'volume', 'entry', 'video', 'general', 'servarr', 'plex',
        ]);

        // A separator divides the top-level groups from the service submenus, but
        // the two submenu parents sit adjacent with no separator between them.
        expect(options[5].separator).toBe(true);
        expect(Boolean(options[6].separator)).toBe(false);

        const servarr = options[6];
        expect(servarr.label).toBe('Media Manager');
        expect(servarr.icon).toEqual({ logo: 'servarr', title: 'Media manager metadata' });
        expect(servarr.children.map((c) => c.value)).toEqual([
            'mediamanager_file', 'mediamanager_title', 'mediamanager_volume', 'mediamanager_entry',
        ]);

        const plex = options[7];
        expect(plex.label).toBe('Plex');
        expect(plex.children.map((c) => c.value)).toEqual([
            'plex_file', 'plex_title', 'plex_volume', 'plex_entry',
        ]);
    });

    it('nests secondary groups (Music Tags) under an "Extra" submenu with its own icon', () => {
        const options = buildSourceOptions([
            { group: 'file', label: 'File' },
            { group: 'music', label: 'Music Tags' },
        ]);

        // Music Tags is no longer top level; it lives under the "Extra" parent.
        expect(options.map((o) => o.value)).toEqual(['file', 'extra']);
        expect(options.some((o) => o.value === 'music')).toBe(false);

        const extra = options[1];
        expect(extra.label).toBe('Extra');
        expect(extra.icon).toBe('fa-solid fa-ellipsis');
        expect(extra.iconTitle).toBe('Additional metadata sources');
        // The child keeps the music group's own music icon, not the Extra icon.
        expect(extra.children.map((c) => c.value)).toEqual(['music']);
        expect(extra.children[0].label).toBe('Music Tags');
        expect(extra.children[0].icon).toBe('fa-solid fa-music');

        // Extra belongs to the local-source group, so it needs no divider when no
        // Calculated or connected-service family follows it.
        expect(Boolean(options[0].separator)).toBe(false);
    });

    it('places Extra with local sources before the connected-service families', () => {
        const options = buildSourceOptions([
            { group: 'file', label: 'File' },
            { group: 'music', label: 'Music Tags' },
            { group: 'mediamanager_file', label: 'Servarr File' },
            { group: 'plex_file', label: 'Plex File' },
        ]);

        expect(options.map((o) => o.value)).toEqual(['file', 'extra', 'servarr', 'plex']);
        expect(options[1].separator).toBe(true);
    });

    it('gives the submenu parents and their children the family image icons', () => {
        const options = buildSourceOptions([
            { group: 'mediamanager_file', label: 'Servarr File' },
            { group: 'plex_file', label: 'Plex File' },
        ]);

        // With no primary/other groups, the top level is just the two parents.
        expect(options.map((o) => o.value)).toEqual(['servarr', 'plex']);

        expect(options[0].icon).toEqual({ logo: 'servarr', title: 'Media manager metadata' });
        expect(options[0].iconTitle).toBe('Media manager metadata');
        expect(options[0].children[0].icon).toEqual({ logo: 'servarr', title: 'Media manager metadata' });

        expect(options[1].icon).toEqual({ logo: 'plex', title: 'Plex metadata' });
        expect(options[1].children[0].icon).toEqual({ logo: 'plex', title: 'Plex metadata' });
    });

    it('omits a submenu parent for a family with no groups', () => {
        const options = buildSourceOptions([
            { group: 'file', label: 'File' },
            { group: 'mediamanager_file', label: 'Servarr File' },
        ]);

        expect(options.map((o) => o.value)).toEqual(['file', 'servarr']);
        expect(options.some((o) => o.value === 'plex')).toBe(false);
    });

    // Media-server families

    it('never leaves a media-server group at the top level', () => {
        const options = buildSourceOptions([
            { group: 'file', label: 'File' },
            { group: 'title', label: 'Title' },
            // MediaServerColumnGroups emits the grains title/volume/entry/file in that
            // order; the submenu must impose the file-first service order itself.
            { group: 'plex_title', label: 'Plex Title' },
            { group: 'plex_volume', label: 'Plex Season / Disc' },
            { group: 'plex_entry', label: 'Plex Episode / Track' },
            { group: 'plex_file', label: 'Plex File' },
        ]);

        // The whole point: "Plex File"/"Plex Title" must not sit beside the local
        // File/Title groups, where they read as duplicates of them.
        expect(options.map((o) => o.value)).toEqual(['file', 'title', 'plex']);
        expect(options[2].children.map((c) => c.value)).toEqual([
            'plex_file', 'plex_title', 'plex_volume', 'plex_entry',
        ]);
    });

    it('gives Jellyfin and Emby their own submenu parents, like Plex and Servarr', () => {
        const options = buildSourceOptions([
            { group: 'file', label: 'File' },
            { group: 'jellyfin_title', label: 'Jellyfin Title' },
            { group: 'jellyfin_file', label: 'Jellyfin File' },
            { group: 'emby_entry', label: 'Emby Episode / Track' },
            { group: 'emby_file', label: 'Emby File' },
        ]);

        expect(options.map((o) => o.value)).toEqual(['file', 'jellyfin', 'emby']);

        const jellyfin = options[1];
        expect(jellyfin.label).toBe('Jellyfin');
        expect(jellyfin.iconTitle).toBe('Jellyfin metadata');
        expect(jellyfin.icon).toEqual({ logo: 'jellyfin', title: 'Jellyfin metadata' });
        expect(jellyfin.children.map((c) => c.value)).toEqual(['jellyfin_file', 'jellyfin_title']);
        expect(jellyfin.children.every((c) => c.icon === jellyfin.icon)).toBe(true);

        const emby = options[2];
        expect(emby.label).toBe('Emby');
        expect(emby.iconTitle).toBe('Emby metadata');
        expect(emby.icon).toEqual({ logo: 'emby', title: 'Emby metadata' });
        expect(emby.children.map((c) => c.value)).toEqual(['emby_file', 'emby_entry']);
        expect(emby.children.every((c) => c.icon === emby.icon)).toBe(true);
    });

    it('leaves only the local groups at the top level for the full catalog', () => {
        /** @type {{group: string, label: string}[]} */
        const groups = [
            { group: 'file', label: 'File' },
            { group: 'title', label: 'Title' },
            { group: 'volume', label: 'Season / Disc' },
            { group: 'entry', label: 'Episode / Track' },
            { group: 'general', label: 'General' },
            { group: 'video', label: 'Video' },
            { group: 'audio', label: 'Audio' },
            { group: 'text', label: 'Text' },
            { group: 'people', label: 'People' },
            { group: 'music', label: 'Music Tags' },
            { group: 'release', label: 'Release' },
            { group: 'calc_file', label: 'File' },
            { group: 'mediamanager_file', label: 'Servarr File' },
        ];
        // The twelve media-server groups MediaServerColumnGroups generates. There is no
        // cross-service `mediaserver_*` family: a whole-row winner across services was
        // neither the merged truth (`title`) nor what one server says, so it was removed.
        for (const prefix of ['plex', 'jellyfin', 'emby']) {
            for (const grain of ['title', 'volume', 'entry', 'file']) {
                groups.push({ group: `${prefix}_${grain}`, label: `${prefix} ${grain}` });
            }
        }

        const options = buildSourceOptions(groups);

        expect(options.map((o) => o.value)).toEqual([
            'file', 'title', 'volume', 'entry', 'general', 'video', 'audio', 'text', 'extra',
            'calc', 'servarr', 'plex', 'jellyfin', 'emby',
        ]);
        expect(options.find((o) => o.value === 'text').label).toBe('Subtitle');
        const extra = options.find((o) => o.value === 'extra');
        expect(extra.children.map((child) => child.value)).toEqual(['music', 'release', 'people']);
        expect(extra.children.map((child) => child.label)).toEqual(['Music Tags', 'Release Info', 'People']);
        expect(extra.separator).toBe(true);
        expect(options.some((o) => o.value === 'mediaserver')).toBe(false);

        // Floor: every one of the non-local groups is reachable as a submenu child,
        // so this stays a real check even if a family is renamed out from under it.
        const nested = options.flatMap((o) => (o.children || []).map((c) => c.value));
        expect(nested).toHaveLength(groups.length - 8);
        for (const group of groups) {
            const top = options.some((o) => o.value === group.group);
            expect(top || nested.includes(group.group)).toBe(true);
        }
    });

    // Calculated submenu

    it('nests every calc_* group under one "Calculated" parent, in main-menu order', () => {
        const options = buildSourceOptions([
            { group: 'file', label: 'File' },
            { group: 'title', label: 'Title' },
            { group: 'volume', label: 'Season / Disc' },
            { group: 'entry', label: 'Episode / Track' },
            { group: 'people', label: 'People' },
            { group: 'general', label: 'General' },
            { group: 'audio', label: 'Audio' },
            // Deliberately out of order. The builder must impose the menu order itself.
            { group: 'calc_audio', label: 'Audio' },
            { group: 'calc_file', label: 'File' },
            { group: 'calc_people', label: 'People' },
            { group: 'calc_entry', label: 'Episode / Track' },
            { group: 'calc_title', label: 'Title' },
            { group: 'calc_general', label: 'General' },
            { group: 'calc_volume', label: 'Season / Disc' },
        ]);

        // No calc group leaks to the top level.
        expect(options.map((o) => o.value)).toEqual([
            'file', 'title', 'volume', 'entry', 'general', 'audio', 'extra', 'calc',
        ]);

        const calculated = options[options.length - 1];
        expect(calculated.label).toBe('Calculated');
        expect(calculated.icon).toBe('fa-solid fa-calculator');

        // The submenu repeats the top-level ordering: the four primary groups first,
        // then the remaining groups in catalog order.
        expect(calculated.children.map((c) => c.value)).toEqual([
            'calc_file', 'calc_title', 'calc_volume', 'calc_entry',
            'calc_general', 'calc_audio', 'calc_people',
        ]);
    });

    it('gives each Calculated child the icon of the physical group it mirrors', () => {
        const options = buildSourceOptions([
            { group: 'calc_audio', label: 'Calc: Audio' },
            { group: 'calc_file', label: 'Calc: File' },
        ]);

        const calculated = options[0];
        const byValue = Object.fromEntries(calculated.children.map((c) => [c.value, c]));

        expect(byValue.calc_audio.icon).toBe('fa-solid fa-volume-high');
        expect(byValue.calc_file.icon).toBe('fa-solid fa-file');
        // The label is the mirrored group's own name. "Calculated" is the parent.
        expect(byValue.calc_audio.label).toBe('Calc: Audio');
    });

    it('puts Extra above the divider and Calculated ahead of external sources', () => {
        const options = buildSourceOptions([
            { group: 'file', label: 'File' },
            { group: 'music', label: 'Music Tags' },
            { group: 'mediamanager_file', label: 'Servarr File' },
            { group: 'plex_file', label: 'Plex File' },
            { group: 'calc_file', label: 'File' },
        ]);

        expect(options.map((o) => o.value)).toEqual(['file', 'extra', 'calc', 'servarr', 'plex']);
        expect(options[1].separator).toBe(true);
    });
});

describe('sourceGroupsForReferences()', () => {
    const groups = [
        {group: 'file', label: 'File', available: true},
        {group: 'plex_title', label: 'Plex Title', available: false, required_connection: 'Plex'},
        {group: 'mediamanager_title', label: 'Servarr Title', available: false, required_connection: 'Servarr'},
    ];

    it('hides unrelated unavailable sources', () => {
        expect(sourceGroupsForReferences(groups, ['file']).map((group) => group.group)).toEqual(['file']);
    });

    it('keeps a referenced unavailable source as a disabled labeled option', () => {
        const visible = sourceGroupsForReferences(groups, ['plex_title']);
        const plex = visible.find((group) => group.group === 'plex_title');

        expect(plex).toMatchObject({disabled: true, badge: 'Unavailable'});
        expect(plex.title).toContain('Plex connection');
    });

    it('shows and clears the builder warning as availability changes', () => {
        document.body.innerHTML = '<div id="column-builder-source-warning" hidden></div>';

        updateBuilderSourceWarning('column', groups, ['plex_title']);
        const warning = document.getElementById('column-builder-source-warning');
        expect(warning.hidden).toBe(false);
        expect(warning.textContent).toBe('This preset uses fields from Plex, so the columns that show those fields stay empty until a Plex connection is added in Settings\u00A0→\u00A0Connections.');

        updateBuilderSourceWarning('column', groups, ['file']);
        expect(warning.hidden).toBe(true);
    });

    it('names every missing connection in a combined warning', () => {
        document.body.innerHTML = '<div id="filter-builder-source-warning" hidden></div>';

        updateBuilderSourceWarning('filter', groups, ['plex_title', 'mediamanager_title']);

        expect(document.getElementById('filter-builder-source-warning').textContent)
            .toBe('This preset uses fields from Plex and Servarr, so the filter rules that use those fields match nothing until those connections are added in Settings\u00A0→\u00A0Connections.');
    });

    it('says that a comparison with an unavailable source stops the whole filter', () => {
        document.body.innerHTML = '<div id="filter-builder-source-warning" hidden></div>';
        const text = () => document.getElementById('filter-builder-source-warning').textContent;

        updateBuilderSourceWarning('filter', groups, ['file', 'plex_title'], ['file', 'plex_title']);
        expect(text()).toContain('keeps the whole filter from being applied');

        updateBuilderSourceWarning('filter', groups, ['file', 'plex_title'], ['file']);
        expect(text()).toBe('This preset uses fields from Plex, so the filter rules that use those fields match nothing until a Plex connection is added in Settings\u00A0→\u00A0Connections.');
    });

    it('names the setting that brings a Details group, by the group name, for a preset that names it', () => {
        document.body.innerHTML = '<div id="style-builder-source-warning" hidden></div>';
        const details = {
            group: 'themoviedb_details', label: 'TMDB Details', available: false, required_connection: 'TMDB',
            unavailable_title: 'Set Details to Keep to Detailed in the settings of a TMDB connection to use this source.',
            unavailable_until: 'Details to Keep is set to Detailed in the settings of a TMDB connection',
        };
        const text = () => document.getElementById('style-builder-source-warning').textContent;

        expect(sourceGroupsForReferences([details], [])).toEqual([]);
        expect(sourceGroupsForReferences([details], ['themoviedb_details'])[0]).toMatchObject({
            disabled: true, badge: 'Unavailable', title: details.unavailable_title,
        });
        updateBuilderSourceWarning('style', [details], ['themoviedb_details']);
        expect(text()).toBe('This preset uses fields from TMDB Details, so the styles that use those fields stay inactive until Details to Keep is set to Detailed in the settings of a TMDB connection.');
        updateBuilderSourceWarning('style', [details, ...groups], ['themoviedb_details', 'plex_title']);
        expect(text()).toBe('This preset uses fields from TMDB Details and Plex, so the styles that use those fields stay inactive until Details to Keep is set to Detailed in the settings of a TMDB connection and a Plex connection is added in Settings\u00A0→\u00A0Connections.');
    });

    it('asks for a library path where NFO files are missing', () => {
        document.body.innerHTML = '<div id="filter-builder-source-warning" hidden></div>';
        const nfo = {group: 'nfo_file', label: 'NFO File', available: false, required_connection: 'NFO Files', needs_nfo_path: true};
        const text = () => document.getElementById('filter-builder-source-warning').textContent;

        updateBuilderSourceWarning('filter', [nfo], ['nfo_file']);
        expect(text()).toBe('This preset uses fields from NFO Files, so the filter rules that use those fields match nothing until Read NFO Files is turned on for a library path in Settings\u00A0→\u00A0Libraries.');
        updateBuilderSourceWarning('filter', [...groups, nfo], ['nfo_file', 'plex_title']);
        expect(text()).toBe('This preset uses fields from Plex and NFO Files, so the filter rules that use those fields match nothing until a Plex connection is added in Settings\u00A0→\u00A0Connections and Read NFO Files is turned on for a library path in Settings\u00A0→\u00A0Libraries.');
        expect(sourceGroupsForReferences([nfo], ['nfo_file'])[0].title).toBe('Check Read NFO Files on a library path to use this source.');
    });

    it('says how to set up each of three sources, connections together', () => {
        document.body.innerHTML = '<div id="column-builder-source-warning" hidden></div>';
        const nfo = {group: 'nfo_file', label: 'NFO File', available: false, required_connection: 'NFO Files', needs_nfo_path: true};

        updateBuilderSourceWarning('column', [...groups, nfo], ['plex_title', 'nfo_file', 'mediamanager_title']);

        expect(document.getElementById('column-builder-source-warning').textContent)
            .toBe('This preset uses fields from Plex, Servarr, and NFO Files, so the columns that show those fields stay empty until Plex and Servarr connections are added in Settings\u00A0→\u00A0Connections and Read NFO Files is turned on for a library path in Settings\u00A0→\u00A0Libraries.');
    });

    it('takes the article a connection name needs', () => {
        document.body.innerHTML = '<div id="style-builder-source-warning" hidden></div>';
        updateBuilderSourceWarning('style', [{group: 'emby_title', available: false, required_connection: 'Emby'}], ['emby_title']);

        expect(document.getElementById('style-builder-source-warning').textContent)
            .toBe('This preset uses fields from Emby, so the styles that use those fields stay inactive until an Emby connection is added in Settings\u00A0→\u00A0Connections.');
    });
});
