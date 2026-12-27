// Exercise the real change handlers with just the controls touched during file selection.
const assert = require('node:assert/strict');
const elements = new Map();
function field(id) {
    if (!elements.has(id)) elements.set(id, Object.assign(new EventTarget(), {
        dataset: {}, options: [], files: [], content: {firstElementChild: {options: []}},
        querySelector: () => ({}), querySelectorAll: () => []
    }));
    return elements.get(id);
}
global.document = Object.assign(new EventTarget(), {getElementById: field});
const input = field('import-file');
const mode = field('import-mode');
const header = field('import-header');
const change = control => control.dispatchEvent(new Event('change'));
function select(name) {
    input.value = name;
    input.files = [{name}];
    change(input);
}
mode.value = 'prices';
require('../ocn_exchange.ocmod/admin/view/javascript/import.js');
for (const name of ['items.XML', 'items.yml']) {
    select('first.csv');
    assert.equal(header.readOnly, false);
    header.value = '2';
    select(name);
    assert.equal(header.readOnly, true);
    assert.equal(header.value, '1');
    mode.value = 'products';
    change(mode);
    assert.equal(input.value, name);
    mode.value = 'categories';
    change(mode);
    assert.equal(input.value, '');
    select('tree.xml');
    mode.value = 'prices';
    change(mode);
    assert.equal(input.value, '');
    select('last.xlsx');
    assert.equal(header.readOnly, false);
}
console.log('CSV row 2 to XML/YML, price/product modes, categories and XLSX reset OK');
