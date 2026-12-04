// Fixture for HoverOverlapTest. Each line marked `overlap` must be reported at that line.
const a = '<label title="' + why + '"><button data-tooltip="Help"></button></label>'; // overlap
const b = `<span title="${why}">${'<i data-tooltip="Help"></i>'}</span>`; // overlap
const c = '<th title="Name">'
    + '<span data-tooltip="Help"></span>' // overlap
    + '</th>';
const d = `<button data-tooltip="Help">${items.map((item) => `<span title="${item}"></span>`).join("")}</button>`; // overlap
const e = `<button data-tooltip="Help"><span${valueTitleHtml(name)}></span></button>`; // overlap
el.title = why; // overlap
el.dataset.tooltip = "Help";

const fine = '<span title="Value"></span>' + '<b data-tooltip="Help"></b>';
const alsoFine = `<span title="${why}"></span><b data-tooltip="Help"></b>`;
const valueFine = `<span${valueTitleHtml(name)}></span><b data-tooltip="Help"></b>`;
const pattern = /<span title="x"><b data-tooltip="y">/;
other.title = why;
