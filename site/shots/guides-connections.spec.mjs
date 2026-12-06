/**
 * The shots of the Connections guides, in site/content/guides/connections/.
 *
 * These pages take no shot of the Settings, Connections table. The showcase holds a Sonarr trigger, whose wizard step
 * shows the trigger's URL, so that field is redacted.
 *
 * The four shots of the Tabularr Metadata Provider guide turn on what they show, Show Advanced and the Tabularr Metadata Provider on
 * Settings, Metadata, and turn it off again in their `after` step. The address Plex reaches Tabularr at is the one
 * the page was opened at, so it shows as tabularr.example, and the Plex connection's address as plex.example. The
 * fifth step's shot, the Add to Plex dialog, belongs to home.spec.mjs, because the home page shows it too.
 */

import {providerSwitch, dialog, flip, open, openPlexConnection, plexProviderOff, settle, shot, showAdvancedSettings} from "./shot.mjs";

// The Set up step of the showcase's first Sonarr trigger: the steps to follow in Sonarr, the
// Webhook URL and the masked password, each with its copy button. Reaching the step saves the
// trigger again with the values it already holds, as its wizard always does.
shot("trigger-setup", {
    redact: {
        "#wizard-url": "http://tabularr.example:7676/hooks/triggers/1/sonarr-clean-subtitle-files",
    },
}, async (page) => {
    await open(page, "/settings/triggers");
    const row = page.locator('tr.triggers-row[data-trigger-source="sonarr"]').first();
    if (await row.count() === 0) {
        throw new Error("The showcase holds no Sonarr trigger, and this shot shows one.");
    }
    await row.getByRole("textbox", {name: /^Actions for /}).click();
    await row.getByRole("option", {name: "Edit", exact: true}).click();
    const modal = dialog(page);
    await modal.waitFor();
    await modal.locator('.step-progress-step[data-step="3"]').click();
    await modal.locator('.wizard-step[data-step="3"]:not([hidden])').waitFor();
    await page.waitForFunction(() => {
        const url = document.getElementById("wizard-url");

        return url instanceof HTMLTextAreaElement && url.value !== "…";
    }, null, {polling: 100});
    await settle(page);

    return modal;
});

/** The Plex section's address fields, as the website shows them. */
const PROVIDER_ADDRESS = {
    "#plex-provider-base": "http://tabularr.example:7676",
    // The example in the description of Address for Plex, which is an address on a home network.
    "#plex-provider-rows code:text-is('http://192.168.1.10:7676')": "http://tabularr.example:7676",
    "#plex-provider-address": "http://tabularr.example:7676/plex-provider/••••••••",
};

// The top of Settings, Metadata with Show Advanced on in the page header, and the first advanced
// section under it with its Advanced mark.
shot("plex-provider-advanced", {after: (page) => showAdvancedSettings(page, false)}, async (page) => {
    await showAdvancedSettings(page, true);
    await page.mouse.move(0, 0);
    const header = await page.locator("header.settings-action-bar").boundingBox();
    const section = await page.locator("#metadata-priority").boundingBox();
    if (header === null || section === null) {
        throw new Error("The page header or Metadata Priority is not on screen.");
    }
    const left = Math.min(header.x, section.x) - 16;
    const right = Math.max(header.x + header.width, section.x + section.width) + 16;

    return {clip: {x: left, y: header.y, width: right - left, height: Math.min(section.y + 150, section.y + section.height) - header.y}};
});

// The Custom Metadata Provider for Plex section at the end of Settings, Metadata, with the Tabularr Metadata Provider off, as a
// person finds it once Show Advanced is on.
shot("plex-provider-answer", {after: (page) => showAdvancedSettings(page, false)}, async (page) => {
    await showAdvancedSettings(page, true);
    await providerSwitch(page, false);
    const section = page.locator("#plex-provider");
    await section.scrollIntoViewIfNeeded();
    await page.mouse.move(0, 0);
    await settle(page);

    return section;
});

// The same section with the Tabularr Metadata Provider on: Host and Port, the Address, Add to Plex, and Last Asked,
// which says that Plex has not asked yet. The window is narrow, so each setting's text and its control sit close
// together and the text reads at the picture's own size, and tall enough for the whole section.
shot("plex-provider-host", {redact: PROVIDER_ADDRESS, after: plexProviderOff, viewport: {width: 1200, height: 1500}}, async (page) => {
    await showAdvancedSettings(page, true);
    await providerSwitch(page, true);
    const section = page.locator("#plex-provider");
    await page.locator("#plex-provider-status").getByText("Last Asked").waitFor();
    await section.scrollIntoViewIfNeeded();
    await page.mouse.move(0, 0);
    await settle(page);

    return section;
});

// The showcase's Plex connection, scrolled to its Plex Permissions, with Allow Changing Library
// Agents turned on, from that heading down to the dialog's buttons. The rest of the dialog names
// the showcase's services by their host names, so it stays out of the shot. The table of
// connections lies under the dialog, where the privacy gate reads its addresses too, so they are
// redacted though the dialog hides them. Nothing is saved.
shot("plex-provider-permission", {
    redact: {
        ".connection-address": "http://service.example",
        ".connection-address-web": "http://service.example",
    },
    after: (page) => open(page, "/settings/connections"),
}, async (page) => {
    const modal = await openPlexConnection(page);
    const row = modal.locator('[data-connection-change="library_agents"]');
    await flip(row.locator('input[type="checkbox"]'));
    await modal.locator(".modal-body").evaluate((body) => {
        body.scrollTop = body.scrollHeight;
    });
    await page.mouse.move(0, 0);
    await settle(page);
    const heading = await modal.locator("#connection-changes-row").boundingBox();
    const box = await modal.boundingBox();
    if (heading === null || box === null) {
        throw new Error("The Plex Permissions heading is not on screen.");
    }

    return {clip: {x: box.x, y: heading.y - 12, width: box.width, height: box.y + box.height - heading.y + 12}};
});
