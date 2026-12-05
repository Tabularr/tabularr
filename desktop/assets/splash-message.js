// The start screen's message, drawn from the plain text the shell sends.
//
// The text is plain because the same words are also a notification, a line in a log, and the
// startup issue file. An empty line parts two paragraphs, a line that starts with "- " is one way
// out of a list, and a line indented by four spaces is a path or a command, which belongs to the
// list item above it when one is there. PortConflictReport.php and the Linux window's
// held_port_report write that layout. Every other line stays a line of its own, as it was before,
// so a message written without the layout reads as it did.

const CODE = /^ {4}\S/;
const ITEM = /^- /;

/**
 * The message as blocks: a paragraph of lines, a list of items that each hold their own code lines,
 * or code lines that stand alone.
 */
export function blocksOf(text) {
    const blocks = [];
    const paragraphs = String(text).replace(/\r\n?/g, '\n').split(/\n[ \t]*\n/);
    for (const paragraph of paragraphs) {
        let current = null;
        for (const line of paragraph.split('\n')) {
            if (line.trim() === '') {
                continue;
            }
            if (ITEM.test(line)) {
                if (current?.kind !== 'list') {
                    current = {kind: 'list', items: []};
                    blocks.push(current);
                }
                current.items.push({text: line.slice(2).trim(), code: []});
            } else if (CODE.test(line)) {
                if (current?.kind === 'list') {
                    current.items[current.items.length - 1].code.push(line.trim());
                } else {
                    if (current?.kind !== 'code') {
                        current = {kind: 'code', lines: []};
                        blocks.push(current);
                    }
                    current.lines.push(line.trim());
                }
            } else {
                if (current?.kind !== 'text') {
                    current = {kind: 'text', lines: []};
                    blocks.push(current);
                }
                current.lines.push(line.trim());
            }
        }
    }

    return blocks;
}

function codeLine(document, text) {
    const code = document.createElement('code');
    code.textContent = text;

    return code;
}

/**
 * Draws `text` into `box`, each word through textContent, and nothing when the box shows that text
 * already, because a status region is read out at every write.
 */
export function render(box, text) {
    const whole = String(text);
    if (box.dataset.text === whole && box.childNodes.length > 0) {
        return;
    }
    const document = box.ownerDocument;
    const drawn = blocksOf(whole).map((block) => {
        if (block.kind === 'list') {
            const list = document.createElement('ul');
            for (const item of block.items) {
                const entry = document.createElement('li');
                entry.append(document.createTextNode(item.text), ...item.code.map((line) => codeLine(document, line)));
                list.append(entry);
            }

            return list;
        }
        if (block.kind === 'code') {
            const lines = document.createElement('div');
            lines.className = 'code';
            lines.append(...block.lines.map((line) => codeLine(document, line)));

            return lines;
        }
        const paragraph = document.createElement('p');
        paragraph.textContent = block.lines.join('\n');

        return paragraph;
    });
    box.replaceChildren(...drawn);
    box.dataset.text = whole;
}
