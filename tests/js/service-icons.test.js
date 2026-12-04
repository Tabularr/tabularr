import {afterEach, describe, expect, it} from "vitest";
import {availableProviderServices, filterProviderMenuOptions, hasAvailableMediaServer, mediaServerTypes, serviceIcon} from "app/service-icons";

describe("serviceIcon", () => {
    it.each([
        ["mediainfo", "mediainfo", "MediaInfo metadata"],
        ["servarr", "servarr", "Media manager metadata"],
        ["sonarr", "sonarr", "Sonarr"],
        ["radarr", "radarr", "Radarr"],
        ["lidarr", "lidarr", "Lidarr"],
        ["plex", "plex", "Plex metadata"],
        ["jellyfin", "jellyfin", "Jellyfin metadata"],
        ["emby", "emby", "Emby metadata"],
        ["tdarr", "tdarr", "Tdarr"],
        ["bazarr", "bazarr", "Bazarr"],
        ["mkvtoolnix", "mkvtoolnix", "MKVToolNix"],
        ["ffprobe", "ffmpeg", "FFprobe"],
    ])("owns the %s logo", (service, logo, title) => {
        expect(serviceIcon(service)).toEqual({logo, title});
    });

    it("returns null for an unknown service", () => {
        expect(serviceIcon("unknown")).toBeNull();
    });
});

describe("provider-aware menus", () => {
    it("takes the server's list as given, lowercased", () => {
        expect([...availableProviderServices(["servarr", "Plex", "mediainfo"])])
            .toEqual(["servarr", "plex", "mediainfo"]);
    });

    /**
     * The menus are built at import time on pages whose bootstrap may not carry the key
     * (and, on a page that carries none at all, not at all). Hiding every provider action
     * is the safe reading of "the server did not say": offering a Force Update for a
     * provider that turns out to be absent queues work that cannot run.
     */
    it("treats a missing or non-array list as nothing available", () => {
        expect([...availableProviderServices(undefined)]).toEqual([]);
        expect([...availableProviderServices(null)]).toEqual([]);
        expect([...availableProviderServices("servarr")]).toEqual([]);
    });

    it("removes the actions of unavailable providers", () => {
        const options = filterProviderMenuOptions([
            {value: "scan-and-update"},
            {value: "deep-scan-and-update"},
            {value: "force-mediainfo"},
            {value: "force-servarr"},
            {value: "force-plex"},
            {value: "force-jellyfin"},
            {value: "force-emby"},
            {value: "purge"},
        ], new Set(["servarr", "plex"]));

        expect(options.map((option) => option.value)).toEqual([
            "scan-and-update", "deep-scan-and-update", "force-mediainfo", "force-servarr", "force-plex", "purge",
        ]);
    });

    /**
     * Deep Scan & Update rechecks the metadata providers and the NFO files as well, so a
     * library with no media server still offers it.
     */
    it("keeps Deep Scan & Update when no media server is available", () => {
        expect(filterProviderMenuOptions([{value: "deep-scan-and-update"}], new Set(["servarr"]))).toEqual([{value: "deep-scan-and-update"}]);
    });
});

/**
 * The media server menu rows follow `window.mediaUiBootstrap.mediaServers`, which layout.php
 * renders from the connection catalog, so a fourth media server type needs no edit here.
 */
describe("media server types from the bootstrap", () => {
    const todaysServers = window.mediaUiBootstrap.mediaServers;
    const fakeServer = {type: "fakeserver", label: "FakeServer", icon: null};

    afterEach(() => {
        window.mediaUiBootstrap.mediaServers = todaysServers;
    });

    it("reads the list the server rendered, and nothing when it rendered none", () => {
        expect(mediaServerTypes().map((server) => server.type)).toEqual(["plex", "jellyfin", "emby"]);

        window.mediaUiBootstrap.mediaServers = undefined;
        expect(mediaServerTypes()).toEqual([]);
        expect(hasAvailableMediaServer(new Set(["plex"]))).toBe(false);
    });

    it("offers the read of a fourth media server", () => {
        window.mediaUiBootstrap.mediaServers = [...todaysServers, fakeServer];
        const menu = [
            {value: "scan-and-update"},
            {value: "deep-scan-and-update"},
            {value: "force-fakeserver"},
            {value: "force-mediainfo"},
        ];

        expect(filterProviderMenuOptions(menu, new Set(["fakeserver"])).map((option) => option.value)).toEqual([
            "scan-and-update", "deep-scan-and-update", "force-fakeserver", "force-mediainfo",
        ]);
        expect(filterProviderMenuOptions(menu, new Set(["servarr"])).map((option) => option.value)).toEqual([
            "scan-and-update", "deep-scan-and-update", "force-mediainfo",
        ]);
    });

    it("treats a provider the list does not name as no media server", () => {
        expect(hasAvailableMediaServer(new Set(["fakeserver"]))).toBe(false);

        window.mediaUiBootstrap.mediaServers = [...todaysServers, fakeServer];
        expect(hasAvailableMediaServer(new Set(["fakeserver"]))).toBe(true);
    });
});
