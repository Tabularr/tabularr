// Fixture for UiCapitalizationTest: one JavaScript name shape per walk, each in sentence case.
const fixture = [
    `<button type="button" class="btn">${iconHtml("save")} Save as format</button>`,
    "<button type=\"button\" class=\"btn btn--icon\">" + iconHtml("remove-item") + "</button>",
    ctxItem("release-info", `<i class="${iconClasses("release-info")}"></i> Release info`),
    modalTitleHtml("Choose a directory", {extra: "modal-title--sm"}),
    `<h3 class="dialog-heading">Not converting video</h3>`,
    `<div class="menu"><div class="menu-heading">Select similar tracks</div></div>`,
    "<summary class=\"btn btn--sm\">" + `<i class="${iconClasses("add-item")}"></i>Add filter</summary>`,
    {heading: "In the library", items: []},
    panelHeadHtml("Run options", ""),
    `<label class="field-label" for="name">Preset name</label>`,
    {value: "fit", label: "Fit to row"},
    "<details><summary>Show the paths</summary></details>",
    groupedFieldsHtml(/** @type {unknown[]} */ (fields), values, "More " + taskLabel + " options", {}),
    confirmAsk({
        title: "Remove work folder",
        message: "The folder stays on disk.",
        okLabel: "Remove folder",
        altOk: {label: "Trash all", variant: "danger"},
    }),
];
