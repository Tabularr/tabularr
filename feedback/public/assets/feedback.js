// Fills Tabularr Details from the part of the link behind the #, which no server receives, then takes
// that part out of the address, so a page that loads again fills nothing a person cleared. The form
// works without this script, with the field empty.
(() => {
    const field = document.getElementById("app");
    const clear = document.getElementById("app-clear");
    if (field === null || clear === null) {
        return;
    }

    const show = () => { clear.hidden = field.value === ""; };
    const given = new URLSearchParams(window.location.hash.slice(1));
    const part = (key) => {
        const text = given.get(key) ?? "";
        return /^[\w .()+/-]{1,60}$/.test(text) ? text.trim() : "";
    };
    const version = part("version");
    const details = [version === "" ? "" : "Tabularr " + version, part("system"), part("install")].filter((text) => text !== "");
    if (details.length > 0 && field.value === "") {
        field.value = details.join(", ");
    }
    if (window.location.hash.includes("=")) {
        window.history.replaceState(null, "", window.location.pathname + window.location.search);
    }

    show();
    field.addEventListener("input", show);
    clear.addEventListener("click", () => {
        field.value = "";
        show();
        field.focus();
    });

    // A second press of the button while the first is on its way sends nothing.
    let sending = false;
    field.form?.addEventListener("submit", (event) => {
        if (sending) {
            event.preventDefault();
        }
        sending = true;
    });
    window.addEventListener("pageshow", () => { sending = false; });

    // A refused form opens at the reason. A browser may put back the place the page was scrolled to.
    const reason = document.getElementById("reason");
    if (reason !== null) {
        window.history.scrollRestoration = "manual";
        reason.scrollIntoView();
        reason.focus({preventScroll: true});
    }
})();
