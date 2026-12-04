/**
 * The shots of the Getting started guides in site/content/guides/getting-started/. "Your first
 * hour" shows none.
 */

import {open, shot} from "./shot.mjs";

// The Authentication and Access Policy sections of Settings, Security, with Forms chosen and
// Network Access at Local Network Only. The showcase signs in with Forms, which the saved
// sign-in state needs anyway. Its username is invented, and shows as admin all the same.
shot("security-sign-in", {
    viewport: {width: 1200, height: 1500},
    redact: {
        "#security_username": "admin",
    },
}, async (page) => {
    await open(page, "/settings/security");
    const method = await page.locator('input[name="authentication_method"]').inputValue();
    const network = await page.locator('input[name="network_access"]').inputValue();
    if (method !== "forms" || network !== "local_only") {
        throw new Error(`The showcase's Authentication is "${method}" and its Network Access "${network}", `
            + "and this shot shows Forms and Local Network Only.");
    }
    await page.locator("#authentication").evaluate((section) => section.scrollIntoView({block: "start"}));
    const box = await page.locator("#authentication, #security-access-policy").evaluateAll((sections) => {
        const rects = sections.map((section) => section.getBoundingClientRect());
        const top = Math.min(...rects.map((rect) => rect.top));
        const left = Math.min(...rects.map((rect) => rect.left));

        return {
            x: Math.max(0, left),
            y: Math.max(0, top),
            width: Math.max(...rects.map((rect) => rect.right)) - left,
            height: Math.max(...rects.map((rect) => rect.bottom)) - top,
        };
    });

    return {clip: box};
});
