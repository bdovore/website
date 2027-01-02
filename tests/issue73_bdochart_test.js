// Issue #73 — Tests JS de public/script/bdochart.js :
// hbarchart, vbarchart et groupedVbarchart (responsivité, états vides, palette #8F1204, tooltips bornés).
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const bdochartJs = fs.readFileSync(path.join(__dirname, '../public/script/bdochart.js'), 'utf8');

function makeNode(tag, id = '') {
    const node = {
        tagName: tag.toUpperCase(),
        id,
        clientWidth: 420,
        offsetWidth: 140,
        offsetHeight: 44,
        children: [],
        attrs: {},
        styles: {},
        textContent: '',
        listeners: {},
        __data__: null,
        setAttribute(k, v) { this.attrs[k] = String(v); },
        getAttribute(k) { return this.attrs[k]; },
        appendChild(c) { c.parentNode = this; this.children.push(c); return c; },
        remove() {
            if (this.parentNode) {
                this.parentNode.children = this.parentNode.children.filter((x) => x !== this);
            }
        },
        querySelectorAll(sel) {
            const cls = sel.startsWith('.') ? sel.slice(1) : null;
            const out = [];
            const walk = (n) => {
                for (const c of n.children) {
                    if ((cls && (c.attrs.class || '').split(/\s+/).includes(cls)) || (!cls && c.tagName.toLowerCase() === sel.toLowerCase())) {
                        out.push(c);
                    }
                    walk(c);
                }
            };
            walk(this);
            return out;
        },
    };
    return node;
}

function makeSelection(nodes, parentNode = null) {
    const list = nodes.filter(Boolean);
    const sel = {
        _nodes: list,
        _parent: parentNode,
        node() { return list[0] || null; },
        append(tag) {
            const created = list.map((p) => p.appendChild(makeNode(tag)));
            return makeSelection(created, list[0] || parentNode);
        },
        attr(k, v) {
            if (v === undefined) return list[0] ? list[0].attrs[k] : undefined;
            list.forEach((n) => { n.attrs[k] = typeof v === 'function' ? String(v(n.__data__)) : String(v); });
            return sel;
        },
        style(k, v) {
            if (v === undefined) return list[0] ? list[0].styles[k] : undefined;
            list.forEach((n) => { n.styles[k] = typeof v === 'function' ? String(v(n.__data__)) : String(v); });
            return sel;
        },
        text(v) {
            if (v === undefined) return list[0] ? list[0].textContent : '';
            list.forEach((n) => { n.textContent = typeof v === 'function' ? String(v(n.__data__)) : String(v); });
            return sel;
        },
        select(s) {
            const found = [];
            list.forEach((n) => { found.push(...n.querySelectorAll(s).slice(0, 1)); });
            return makeSelection(found, list[0] || parentNode);
        },
        selectAll(s) {
            if (s === '*') {
                const all = [];
                list.forEach((n) => all.push(...n.children));
                return makeSelection(all, list[0] || parentNode);
            }
            const found = [];
            list.forEach((n) => found.push(...n.querySelectorAll(s)));
            return makeSelection(found, list[0] || parentNode);
        },
        remove() { list.forEach((n) => n.remove()); return sel; },
        data(arrOrFn) {
            const parent = list[0] || parentNode;
            const items = typeof arrOrFn === 'function' ? arrOrFn(parent ? parent.__data__ : null) : arrOrFn;
            return {
                enter() {
                    return {
                        append(tag) {
                            const created = (items || []).map((d) => {
                                const child = makeNode(tag);
                                child.__data__ = d;
                                if (parent) parent.appendChild(child);
                                return child;
                            });
                            return makeSelection(created, parent);
                        },
                    };
                },
            };
        },
        filter(fn) { return makeSelection(list.filter((n) => fn(n.__data__)), parentNode); },
        on(evt, fn) { list.forEach((n) => { (n.listeners[evt] ||= []).push(fn); }); return sel; },
        call(fn) { fn(sel); return sel; },
        transition() { return sel; },
        duration() { return sel; },
    };
    return sel;
}

function makeLinearScale() {
    let range = [0, 100];
    let domain = [0, 1];
    const fn = (v) => {
        const span = domain[1] - domain[0] || 1;
        return range[0] + ((Number(v) - domain[0]) / span) * (range[1] - range[0]);
    };
    fn.range = (r) => { range = r; return fn; };
    fn.domain = (d) => { domain = d; return fn; };
    fn.nice = () => fn;
    return fn;
}

function makeBandScale() {
    let range = [0, 100];
    let domain = [];
    let padding = 0;
    const step = () => (domain.length ? (range[1] - range[0]) / domain.length : 0);
    const fn = (v) => {
        const idx = domain.indexOf(v);
        return range[0] + Math.max(0, idx) * step();
    };
    fn.range = (r) => { range = r; return fn; };
    fn.domain = (d) => { domain = d; return fn; };
    fn.padding = (p) => { padding = p; return fn; };
    fn.bandwidth = () => Math.max(4, step() * (1 - padding));
    return fn;
}

function makeAxis() {
    const axis = () => {};
    axis.ticks = () => axis;
    axis.tickSize = () => axis;
    axis.tickSizeOuter = () => axis;
    axis.tickPadding = () => axis;
    axis.tickFormat = () => axis;
    return axis;
}

function createChartEnv({ containers = {}, viewportWidth = 800, viewportHeight = 600 } = {}) {
    const body = makeNode('body');
    const byId = {};
    for (const [id, clientWidth] of Object.entries(containers)) {
        const el = makeNode('div', id);
        el.clientWidth = clientWidth;
        byId[id] = el;
    }
    const d3 = {
        select: (target) => {
            if (target === 'body') return makeSelection([body]);
            if (typeof target === 'string') return makeSelection(byId[target] ? [byId[target]] : []);
            return makeSelection([target]);
        },
        max: (arr, acc) => {
            if (!arr || !arr.length) return undefined;
            return Math.max(...arr.map((x) => (acc ? acc(x) : x)));
        },
        scaleBand: makeBandScale,
        scaleLinear: makeLinearScale,
        axisBottom: makeAxis,
        axisLeft: makeAxis,
    };
    const ctx = vm.createContext({
        d3,
        document: {
            getElementById: (id) => byId[id] || null,
            documentElement: { clientWidth: viewportWidth, clientHeight: viewportHeight },
        },
        window: { scrollX: 0, scrollY: 0 },
        Intl,
        console,
    });
    vm.runInContext(bdochartJs, ctx);
    return { ctx, body, byId };
}

// 1. hbarchart : largeur dynamique depuis clientWidth, palette #8F1204, tooltip avec % et bornage viewport
{
    const env = createChartEnv({ containers: { 'chart-genre': 390 }, viewportWidth: 400, viewportHeight: 500 });
    env.ctx.hbarchart(
        'chart-genre',
        { top: 14, right: 48, bottom: 28 },
        [
            { libelle: 'Un genre au titre particulièrement long pour tester troncature', nbtome: 30 },
            { libelle: 'Polar', nbtome: 10 },
        ],
        (d) => d.libelle,
        (d) => d.nbtome,
        'Top Genres',
        { showTitle: false, totalForPercent: 100 }
    );

    const container = env.byId['chart-genre'];
    const svg = container.querySelectorAll('svg')[0];
    assert.ok(svg, 'hbarchart crée un SVG');
    assert.equal(svg.attrs.width, '390', 'largeur adaptée à clientWidth (390px)');

    const bars = container.querySelectorAll('.bdo-chart-bar');
    assert.equal(bars.length, 2, '2 barres dessinées');
    assert.equal(bars[0].attrs.fill, '#8F1204', 'couleur V2 #8F1204');

    // Déclencher mouseover près du bord droit -> tooltip borné dans le viewport
    bars[0].listeners.mouseover[0].call(bars[0], { pageX: 395, pageY: 495 }, bars[0].__data__);
    const tooltip = env.body.querySelectorAll('.tooltip')[0];
    assert.ok(parseFloat(tooltip.styles.left) <= 400 - tooltip.offsetWidth - 12, 'tooltip borné horizontalement');
    assert.ok(tooltip.children[0].textContent.includes('Un genre au titre'), 'label complet dans le tooltip');
    assert.ok(tooltip.children[2].textContent.includes('30 %'), 'pourcentage calculé dans le tooltip');
}

// 2. États vides (tableau vide ou valeurs à 0) sur hbarchart, vbarchart et groupedVbarchart
{
    const env = createChartEnv({
        containers: { 'chart-empty-h': 400, 'chart-empty-v': 400, 'chart-empty-g': 400 },
    });
    env.ctx.hbarchart('chart-empty-h', {}, [], (d) => d.l, (d) => d.v, 'Vide', { emptyMessage: 'Aucun genre' });
    env.ctx.vbarchart('chart-empty-v', {}, [{ note: 1, nbnotes: 0 }], (d) => d.note, (d) => d.nbnotes, 'Notes', { emptyMessage: 'Aucune note' });
    env.ctx.groupedVbarchart('chart-empty-g', {}, [], (d) => d.l, [{ key: 'k', label: 'K', color: '#8F1204' }], 'Groupé');

    assert.equal(env.byId['chart-empty-h'].querySelectorAll('svg').length, 0, 'hbarchart vide sans SVG');
    assert.equal(env.byId['chart-empty-h'].querySelectorAll('.bdo-chart-empty')[0].textContent, 'Aucun genre');
    assert.equal(env.byId['chart-empty-v'].querySelectorAll('svg').length, 0, 'vbarchart tout à 0 sans SVG');
    assert.equal(env.byId['chart-empty-v'].querySelectorAll('.bdo-chart-empty')[0].textContent, 'Aucune note');
    assert.equal(env.byId['chart-empty-g'].querySelectorAll('.bdo-chart-empty').length, 1, 'groupedVbarchart vide géré');
}

// 3. vbarchart (notes 1..10) + groupedVbarchart préservé (L'Addition)
{
    const env = createChartEnv({ containers: { 'chart-notes': 480, 'chart-add': 520 } });
    const notesData = Array.from({ length: 10 }, (_, i) => ({ note: i + 1, nbnotes: i === 7 ? 5 : 1 }));
    env.ctx.vbarchart('chart-notes', {}, notesData, (d) => d.note + '/10', (d) => d.nbnotes, 'Notes', { showTitle: false, height: 290 });
    const notesSvg = env.byId['chart-notes'].querySelectorAll('svg')[0];
    assert.equal(notesSvg.attrs.width, '480', 'vbarchart adapte la largeur au conteneur');
    assert.equal(notesSvg.attrs.height, '290', 'vbarchart respecte options.height');
    assert.equal(env.byId['chart-notes'].querySelectorAll('.bdo-chart-bar').length, 10, '10 barres pour les notes 1..10');

    let clicked = null;
    env.ctx.groupedVbarchart(
        'chart-add',
        {},
        [{ label: '2025', purchases: 3, gifts: 1 }],
        (d) => d.label,
        [{ key: 'purchases', label: 'Achats', color: '#8F1204' }, { key: 'gifts', label: 'Cadeaux', color: '#4682B4' }],
        'Addition',
        { onBarClick: (d) => { clicked = d.label; } }
    );
    const addBars = env.byId['chart-add'].querySelectorAll('.bdo-chart-bar');
    assert.equal(addBars.length, 2, 'groupedVbarchart conserve les barres multi-séries');
    addBars[0].listeners.click[0].call(addBars[0], {}, addBars[0].__data__);
    assert.equal(clicked, '2025', 'groupedVbarchart conserve onBarClick');
}

console.log('Tests JS bdochart.js OK');
