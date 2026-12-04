import {SERVICE_ICONS} from "app/service-icon-catalog";

/**
 * Returns the canonical combobox icon metadata for a service: its logo key, which app/logo
 * draws, and its accessible title.
 *
 * @param {string} service
 * @returns {{logo: string, title: string} | null}
 */
export function serviceIcon(service) {
    return SERVICE_ICONS[String(service).toLowerCase()] || null;
}

/**
 * A media server type as the browser receives it.
 *
 * @typedef {{type: string, label: string, logo: string | null, incrementalWalk: boolean}} MediaServerType
 */

/**
 * Returns the media server types in catalog order, as layout.php renders them from
 * `App\Web\Presenters\MediaServerTypes::forBrowser()` on `window.mediaUiBootstrap.mediaServers`.
 *
 * @returns {MediaServerType[]}
 */
export function mediaServerTypes() {
    const servers = window.mediaUiBootstrap?.mediaServers;
    return Array.isArray(servers) ? servers : [];
}

/**
 * A metadata provider type as the browser receives it.
 *
 * @typedef {{type: string, label: string, logo: string | null}} MetadataProviderType
 */

/**
 * Returns the metadata provider types in catalog order, as layout.php renders them from
 * `App\Web\Presenters\MetadataProviderTypes::forBrowser()` on `window.mediaUiBootstrap.metadataProviders`.
 *
 * @returns {MetadataProviderType[]}
 */
export function metadataProviderTypes() {
    const providers = window.mediaUiBootstrap?.metadataProviders;
    return Array.isArray(providers) ? providers : [];
}

/**
 * Returns the media server whose action value is `prefix` followed by its type, such as
 * `force-plex` for the prefix `force-`, or null when no media server has that value.
 *
 * @param {unknown} value
 * @param {string} prefix
 * @returns {MediaServerType | null}
 */
export function mediaServerForAction(value, prefix) {
    return mediaServerTypes().find((server) => prefix + String(server.type) === String(value)) || null;
}

/**
 * Whether any media server type is among the available providers.
 *
 * @param {Set<string>} enabledServices
 * @returns {boolean}
 */
export function hasAvailableMediaServer(enabledServices) {
    return mediaServerTypes().some((server) => enabledServices.has(String(server.type)));
}

/**
 * Returns the provider families this install can reach, as a lookup set.
 *
 * It normalizes what the server said and works nothing out.
 * `App\Config\Registry\ProviderAvailability::sourceKeys()` is the answer, and it reaches the
 * browser on `window.mediaUiBootstrap.enabledProviders`, which the Media Table reads
 * through `appState.availableProviders`, and on `window.__settingsBootstrap.enabledProviders`
 * on a settings page.
 *
 * Deriving it here instead is a second opinion that goes wrong: reading the connection rows
 * asks `enabled === true`, which is laxer than the test the scan planner applies and offers
 * a force update for a provider no scan would touch, and reading the column builder groups
 * is a filtered view of the same fact that is empty until the catalog loads.
 *
 * @param {unknown} services the list the server sent
 * @returns {Set<string>}
 */
export function availableProviderServices(services) {
    return new Set(
        Array.isArray(services)
            ? services.map((service) => String(service).toLowerCase())
            : [],
    );
}

/**
 * Removes the provider-specific menu actions that cannot run.
 *
 * @template {{value: string}} T
 * @param {T[]} options
 * @param {Set<string>} enabledServices
 * @returns {T[]}
 */
export function filterProviderMenuOptions(options, enabledServices) {
    const sources = ["servarr", ...mediaServerTypes().map((server) => String(server.type))];

    return options.filter((option) => {
        const value = String(option.value);
        const source = sources.find((service) => value === "force-" + service);

        return source === undefined || enabledServices.has(source);
    });
}
