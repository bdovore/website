// Verifies that validating a value via openPickup does not trigger jQuery UI autocomplete.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

function makeNode(tag, attrs = {}) {
    const listeners = {};
    const children = [];
    const node = {
        tagName: tag.toUpperCase(),
        className: '',
        id: '',
        value: '',
        textContent: '',
        type: '',
        open: false,
        options: [],
        children,
        attrs: { ...attrs },
        events: [],
        setAttribute(k, v) { this.attrs[k] = v; },
        appendChild(child) {
            if (child && child.tagName === '#FRAGMENT') {
                children.push(...child.children);
                child.children.length = 0;
            } else {
                children.push(child);
            }
            return child;
        },
        addEventListener(type, fn) { (listeners[type] ||= []).push(fn); },
        dispatchEvent(ev) {
            this.events.push(ev.type);
            (listeners[ev.type] || []).forEach(fn => fn.call(this, ev));
        },
        click() {
            (listeners.click || []).forEach(fn => fn.call(this, { preventDefault() {} }));
        },
        showModal() { this.open = true; },
        close() {
            this.open = false;
            (listeners.close || []).forEach(fn => fn.call(this));
        },
        focus() {},
        select() {},
        querySelector(sel) {
            const match = n => {
                if (sel.startsWith('.')) {
                    return n.className.split(/\s+/).includes(sel.slice(1));
                }
                return false;
            };
            const stack = [...children];
            while (stack.length) {
                const cur = stack.shift();
                if (match(cur)) return cur;
                stack.push(...cur.children);
            }
            return null;
        }
    };
    return node;
}

const labelInput = makeNode('input');
labelInput.id = 'txtSerie';
const idInput = makeNode('input');
idInput.id = 'txtSerieId';

const acState = {
    searching: 99,
    requestIndex: 4,
    term: 'old',
    closedCount: 0
};
let clearedTimers = [];

const $ = el => ({
    data(key) {
        if (el === labelInput && key === 'ui-autocomplete') return acState;
        return undefined;
    },
    autocomplete(cmd) {
        if (el === labelInput && cmd === 'close') acState.closedCount++;
    }
});
$.bdovore = { URL: '/' };

const body = makeNode('body');
body.contains = node => body.children.includes(node);

const document = {
    body,
    forms: { myform: { elements: { txtSerie: labelInput, txtSerieId: idInput } } },
    getElementById(id) {
        if (id === 'txtSerie') return labelInput;
        if (id === 'txtSerieId') return idInput;
        return null;
    },
    createElement: tag => makeNode(tag),
    createDocumentFragment: () => makeNode('#fragment')
};

class FakeEvent {
    constructor(type, opts) {
        this.type = type;
        this.bubbles = !!(opts && opts.bubbles);
    }
}

const context = {
    window: null,
    document,
    Event: FakeEvent,
    HTMLDialogElement: function HTMLDialogElement() {},
    setTimeout: fn => { fn(); return 1; },
    clearTimeout: id => clearedTimers.push(id),
    alert() {},
    fetch: () => Promise.resolve({
        ok: true,
        json: () => Promise.resolve([{ id: 62392, label: 'Les Chroniques de l’Horloger' }])
    })
};
context.window = context;
context.jQuery = $;

vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../public/script/script.js'), 'utf8'), context);

(async () => {
    context.openPickup('serie', 'Chron', 'myform', 'txtSerie', true);
    await new Promise(r => setImmediate(r));

    assert.ok(acState.closedCount >= 1, 'autocomplete closed on openPickup');
    assert.ok(clearedTimers.includes(99), 'pending autocomplete timer cleared');
    assert.equal(acState.requestIndex, 5, 'in-flight autocomplete request invalidated');

    const dialog = body.children.find(n => n.id === 'bdo-pickup-dialog');
    const itemBtn = dialog.querySelector('.bdo-pickup-item');
    assert.ok(itemBtn, 'pickup result button rendered');

    acState.searching = 123;
    const prevClosed = acState.closedCount;
    itemBtn.click();

    assert.equal(idInput.value, '62392', 'id field updated');
    assert.equal(labelInput.value, 'Les Chroniques de l’Horloger', 'label field updated');
    assert.deepEqual(idInput.events, ['input', 'change'], 'id field dispatches input and change');
    assert.deepEqual(labelInput.events, ['change'], 'label field dispatches change only (no input to trigger autocomplete)');
    assert.equal(acState.term, 'Les Chroniques de l’Horloger', 'autocomplete term synced with chosen value');
    assert.equal(acState.closedCount, prevClosed + 1, 'autocomplete closed on selection');
    assert.ok(clearedTimers.includes(123), 'pending autocomplete timer cleared on selection');
    assert.equal(dialog.open, false, 'pickup dialog closed');

    console.log('11 contrôles, 0 échec(s).');
})().catch(err => {
    console.error(err);
    process.exit(1);
});
