/**
 * Gate 2 Challenger Probes JS (#71-#76) :
 * - bdochart.js : notes à 0, resize répétés (pas de fuite SVG/tooltip), valeurs négatives & énormes, labels longs, XSS
 * - collection-grid.js : cookie/localStorage invalides, double-clic rapide, décrémentation compteur
 * - monactu.js : XSS sur pseudo/label (Liste, autocomplete, suggestions), sauvegarde liste vide, plafond 20
 * - seriecomplete.js : XSS DOM sur cartes/exclusions/toasts, polarité hideWishlist->includeAchat,
 *   J'ai / Je veux / Ignorer ce tome + Annuler, dérive compteur Exclusions (N) sur tomes multiples d'une même série
 *
 * Exécution : node tests/issue76_challenger_probes_test.js
 */
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const bdochartJs = fs.readFileSync(path.join(__dirname, '../public/script/bdochart.js'), 'utf8');
const collectionGridJs = fs.readFileSync(path.join(__dirname, '../public/script/collection-grid.js'), 'utf8');
const monactuJs = fs.readFileSync(path.join(__dirname, '../public/script/monactu.js'), 'utf8');
const seriecompleteJs = fs.readFileSync(path.join(__dirname, '../public/script/seriecomplete.js'), 'utf8');

let checks = 0;
let failures = 0;
const findings = [];

function probe(cond, message, findingTag = null) {
    checks++;
    if (!cond) {
        failures++;
        console.error('ECHEC PROBE JS:', message);
        if (findingTag) findings.push(`${findingTag}: ${message}`);
    }
}

// =============================================================================
// 1. Mini-DOM + mini-jQuery générique pour exécuter les 4 scripts en sandbox VM
// =============================================================================
function makeClassList(initial = []) {
    const set = new Set(initial);
    return {
        add: (...names) => names.forEach((n) => n && set.add(n)),
        remove: (...names) => names.forEach((n) => n && set.delete(n)),
        contains: (n) => set.has(n),
        toggle: (n, f) => {
            const add = typeof f === 'boolean' ? f : !set.has(n);
            if (add) set.add(n);
            else set.delete(n);
            return add;
        },
        toString: () => Array.from(set).join(' '),
    };
}

function makeEl(tag, opts = {}) {
    const el = {
        nodeType: 1,
        tagName: tag.toUpperCase(),
        id: opts.id || '',
        attrs: Object.assign({}, opts.attrs || {}),
        styles: {},
        textContent: opts.textContent || '',
        value: opts.value !== undefined ? String(opts.value) : '',
        hidden: Boolean(opts.hidden),
        disabled: Boolean(opts.disabled),
        checked: Boolean(opts.checked),
        open: false,
        clientWidth: opts.clientWidth || 440,
        offsetWidth: opts.offsetWidth || 140,
        offsetHeight: opts.offsetHeight || 44,
        children: [],
        parentNode: null,
        listeners: {},
        __data__: null,
        classList: makeClassList((opts.className || (opts.attrs && opts.attrs.class) || '').split(/\s+/).filter(Boolean)),
        setAttribute(k, v) {
            this.attrs[k] = String(v);
            if (k === 'id') this.id = String(v);
            if (k === 'class') this.classList = makeClassList(String(v).split(/\s+/).filter(Boolean));
            if (k === 'open') this.open = true;
            if (k === 'hidden') this.hidden = true;
            if (k === 'disabled') this.disabled = true;
        },
        getAttribute(k) {
            if (k === 'class') return this.classList.toString();
            if (k === 'id' && this.id) return this.id;
            return k in this.attrs ? this.attrs[k] : null;
        },
        removeAttribute(k) {
            delete this.attrs[k];
            if (k === 'open') this.open = false;
            if (k === 'hidden') this.hidden = false;
            if (k === 'disabled') this.disabled = false;
        },
        addEventListener(evt, fn) { (this.listeners[evt] ||= []).push(fn); },
        appendChild(c) { c.parentNode = this; this.children.push(c); return c; },
        remove() {
            if (this.parentNode) {
                this.parentNode.children = this.parentNode.children.filter((x) => x !== this);
            }
        },
        replaceWith(n) {
            if (!this.parentNode) return;
            const i = this.parentNode.children.indexOf(this);
            if (i !== -1) {
                n.parentNode = this.parentNode;
                this.parentNode.children.splice(i, 1, n);
            }
        },
        focus() {},
        showModal() { this.open = true; },
        close() {
            this.open = false;
            (this.listeners.close || []).forEach((fn) => fn.call(this));
        },
        getBoundingClientRect() { return { left: 100, right: 500, top: 0, bottom: 600 }; },
        closest(sel) {
            let cur = this;
            while (cur) {
                if (matches(cur, sel)) return cur;
                cur = cur.parentNode;
            }
            return null;
        },
        querySelector(sel) { return this.querySelectorAll(sel)[0] || null; },
        getElementById(id) { return this.querySelector('#' + id); },
        activeElement: null,
        querySelectorAll(sel) {
            const out = [];
            const walk = (n) => {
                for (const c of n.children) {
                    if (c.nodeType === 1 && matches(c, sel)) out.push(c);
                    if (c.children) walk(c);
                }
            };
            walk(this);
            return out;
        },
        trigger(evt, extra = {}) {
            const event = Object.assign({
                target: this,
                preventDefault() { this._defaultPrevented = true; },
                stopPropagation() { this._stopped = true; },
            }, extra);
            let cur = this;
            while (cur) {
                for (const fn of (cur.listeners[evt] || [])) {
                    fn.call(cur, event);
                }
                if (event._stopped) break;
                cur = cur.parentNode;
            }
            return event;
        },
    };
    return el;
}

function makeTextNode(txt) {
    return { nodeType: 3, textContent: String(txt), parentNode: null, children: [] };
}

function matchSingle(el, rawSel) {
    const s = rawSel.trim();
    if (!s) return false;
    if (s === '*') return true;
    // Handle :not([hidden]) suffix
    let base = s;
    let mustNotHidden = false;
    if (base.endsWith(':not([hidden])')) {
        mustNotHidden = true;
        base = base.slice(0, -':not([hidden])'.length);
    }
    if (mustNotHidden && el.hidden) return false;

    // Split compound simple selectors like .sc-series-item[data-id-serie="1"] or input[name="sc_rayon"]:checked
    let checkedReq = false;
    if (base.endsWith(':checked')) {
        checkedReq = true;
        base = base.slice(0, -':checked'.length);
    }
    if (checkedReq && !el.checked) return false;

    const parts = base.match(/(?:^[a-zA-Z0-9_-]+)|(?:\.[a-zA-Z0-9_-]+)|(?:#[a-zA-Z0-9_-]+)|(?:\[[^\]]+\])/g);
    if (!parts || parts.join('') !== base) return false;

    for (const part of parts) {
        if (part.startsWith('#')) {
            if (el.id !== part.slice(1)) return false;
        } else if (part.startsWith('.')) {
            if (!el.classList.contains(part.slice(1))) return false;
        } else if (part.startsWith('[')) {
            const m = part.match(/^\[([a-zA-Z0-9_-]+)(?:="([^"]*)")?\]$/);
            if (!m) return false;
            const val = el.getAttribute(m[1]);
            if (m[2] === undefined ? val === null : String(val) !== m[2]) return false;
        } else {
            if (el.tagName.toLowerCase() !== part.toLowerCase()) return false;
        }
    }
    return true;
}

function matches(el, selector) {
    return selector.split(',').some((part) => {
        const trimmed = part.trim();
        if (trimmed.includes(' ')) {
            // Simple descendant/child fallback: check last segment
            const segs = trimmed.replace(/\s*>\s*/g, ' ').split(/\s+/);
            return matchSingle(el, segs[segs.length - 1]);
        }
        return matchSingle(el, trimmed);
    });
}

function escHtml(s) {
    return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
}

function serializeTree(node) {
    if (!node) return '';
    if (node.nodeType === 3) return escHtml(node.textContent);
    const attrs = Object.entries(node.attrs || {})
        .map(([k, v]) => ` ${k}="${String(v).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;')}"`)
        .join('');
    const inner = (node.children || []).map(serializeTree).join('');
    return `<${node.tagName.toLowerCase()}${attrs}>${inner || escHtml(node.textContent)}</${node.tagName.toLowerCase()}>`;
}

function makeJQuery(doc, body, win, ajaxHandlers) {
    const readyFns = [];

    function parseTag(html) {
        const mTag = html.match(/^<([a-zA-Z0-9]+)/);
        const tag = mTag ? mTag[1] : 'div';
        const mClass = html.match(/class="([^"]*)"/);
        const el = makeEl(tag, { className: mClass ? mClass[1] : '' });
        const mText = html.match(/^<[^>]+>([^<]+)<\/[^>]+>$/);
        if (mText) el.textContent = mText[1];
        return el;
    }

    function wrap(nodes) {
        const list = (Array.isArray(nodes) ? nodes : [nodes]).filter(Boolean);
        const api = {
            length: list.length,
            0: list[0],
            get: () => list.slice(),
            first: () => wrap(list[0] ? [list[0]] : []),
            each(fn) { list.forEach((n, i) => fn.call(n, i, n)); return api; },
            map(fn) { return list.map((n, i) => fn.call(n, i, n)); },
            attr(k, v) {
                if (v === undefined) return list[0] ? list[0].getAttribute(k) : undefined;
                list.forEach((n) => n.setAttribute(k, v));
                return api;
            },
            prop(k, v) {
                if (v === undefined) return list[0] ? list[0][k] : undefined;
                list.forEach((n) => {
                    n[k] = Boolean(v);
                    if (k === 'hidden') {
                        if (v) n.setAttribute('hidden', '');
                        else n.removeAttribute('hidden');
                    }
                });
                return api;
            },
            val(v) {
                if (v === undefined) return list[0] ? list[0].value : '';
                list.forEach((n) => { n.value = String(v); });
                return api;
            },
            text(v) {
                if (v === undefined) return list[0] ? list[0].textContent : '';
                list.forEach((n) => {
                    n.textContent = String(v);
                    n.children = [];
                });
                return api;
            },
            html(v) {
                if (v === undefined) return list[0] ? serializeTree(list[0]) : '';
                list.forEach((n) => {
                    n._rawHtml = String(v);
                    n.children = [];
                });
                return api;
            },
            empty() { list.forEach((n) => { n.children = []; n.textContent = ''; }); return api; },
            remove() { list.forEach((n) => n.remove()); return api; },
            replaceWith(x) {
                const target = x && x[0] ? x[0] : x;
                if (list[0] && target) list[0].replaceWith(target);
                return api;
            },
            append(child) {
                const c = typeof child === 'string' ? parseTag(child) : (child && child[0] ? child[0] : child);
                if (list[0] && c) list[0].appendChild(c);
                return api;
            },
            appendTo(target) {
                const t = typeof target === 'string' ? doc.querySelector(target) : (target && target[0] ? target[0] : target);
                if (t && list[0]) t.appendChild(list[0]);
                return api;
            },
            addClass(c) { list.forEach((n) => c.split(/\s+/).forEach((x) => n.classList.add(x))); return api; },
            removeClass(c) { list.forEach((n) => c.split(/\s+/).forEach((x) => n.classList.remove(x))); return api; },
            toggleClass(c, f) { list.forEach((n) => n.classList.toggle(c, f)); return api; },
            hasClass(c) { return list[0] ? list[0].classList.contains(c) : false; },
            is(sel) {
                if (sel === ':checked') return Boolean(list[0] && list[0].checked);
                return list[0] ? matches(list[0], sel) : false;
            },
            find(sel) {
                const out = [];
                list.forEach((n) => out.push(...n.querySelectorAll(sel)));
                return wrap(out);
            },
            children(sel) {
                const out = [];
                list.forEach((n) => {
                    for (const c of n.children) {
                        if (c.nodeType === 1 && (!sel || matches(c, sel))) out.push(c);
                    }
                });
                return wrap(out);
            },
            closest(sel) {
                const c = list[0] ? list[0].closest(sel) : null;
                return wrap(c ? [c] : []);
            },
            siblings(sel) {
                if (!list[0] || !list[0].parentNode) return wrap([]);
                const out = list[0].parentNode.children.filter((c) => c !== list[0] && (!sel || matches(c, sel)));
                return wrap(out);
            },
            offset() { return { top: 100, left: 0 }; },
            focus() { if (list[0] && list[0].focus) list[0].focus(); return api; },
            fadeOut(_ms, cb) { if (cb) cb(); return api; },
            on(evt, selOrFn, maybeFn) {
                const delegated = typeof selOrFn === 'string';
                const selector = delegated ? selOrFn : null;
                const fn = delegated ? maybeFn : selOrFn;
                list.forEach((n) => {
                    evt.split(/\s+/).forEach((eName) => {
                        n.addEventListener(eName, function (event) {
                            if (!delegated) {
                                return fn.call(this, event);
                            }
                            const matched = event.target.closest ? event.target.closest(selector) : null;
                            if (matched) return fn.call(matched, event);
                        });
                    });
                });
                return api;
            },
        };
        return api;
    }

    const $ = (arg) => {
        if (typeof arg === 'function') { readyFns.push(arg); return; }
        if (typeof arg === 'string') {
            if (arg.trim().startsWith('<')) return wrap([parseTag(arg.trim())]);
            return wrap(doc.querySelectorAll(arg));
        }
        if (arg === doc || arg === win) return wrap([arg]);
        return wrap(arg);
    };
    $.trim = (s) => String(s || '').trim();
    $.isArray = Array.isArray;
    $.extend = Object.assign;
    $.Deferred = () => {
        let onDone = [];
        let onFail = [];
        let onAlways = [];
        const p = {
            done(fn) { onDone.push(fn); return p; },
            fail(fn) { onFail.push(fn); return p; },
            always(fn) { onAlways.push(fn); return p; },
            promise() { return p; },
            resolve(v) { onDone.forEach((f) => f(v)); onAlways.forEach((f) => f()); },
            reject(v) { onFail.forEach((f) => f(v)); onAlways.forEach((f) => f()); },
        };
        return p;
    };
    $.getJSON = (url, params) => {
        if (typeof params === 'function') {
            return ajaxHandlers.getJSON(url, {}, params);
        }
        return ajaxHandlers.getJSON(url, params || {});
    };
    $.ajax = (opts) => ajaxHandlers.ajax(opts);
    $.post = (url, data, cb) => ajaxHandlers.post(url, data, cb);
    $.bdovore = { URL: 'https://www.bdovore.test/', CSRF: 'csrf-tok-76' };

    return { $, runReady: () => readyFns.forEach((f) => f($)) };
}

function makePromise(okVal, failVal = null) {
    const d = {
        done(fn) { if (okVal !== undefined) fn(okVal); return d; },
        fail(fn) { if (failVal !== null) fn(failVal); return d; },
        always(fn) { fn(); return d; },
        abort() {},
    };
    return d;
}

// =============================================================================
// 2. PROBES bdochart.js : 0-notes, resize répétés, négatifs, énormes, labels longs, XSS
// =============================================================================
{
    function makeLinearScale() {
        let range = [0, 100];
        let domain = [0, 1];
        const fn = (v) => {
            const span = domain[1] - domain[0] || 1;
            return range[0] + ((Number(v) - domain[0]) / span) * (range[1] - range[0]);
        };
        fn.range = (r) => { range = r; return fn; };
        fn.domain = (d) => { if (!d) return domain.slice(); domain = d; return fn; };
        fn.nice = () => fn;
        return fn;
    }
    function makeBandScale() {
        let range = [0, 100];
        let domain = [];
        let padding = 0;
        const step = () => (domain.length ? (range[1] - range[0]) / domain.length : 0);
        const fn = (v) => range[0] + Math.max(0, domain.indexOf(v)) * step();
        fn.range = (r) => { range = r; return fn; };
        fn.domain = (d) => { domain = d; return fn; };
        fn.padding = (p) => { padding = p; return fn; };
        fn.bandwidth = () => Math.max(4, step() * (1 - padding));
        return fn;
    }
    function makeAxis() {
        const a = () => {};
        a.ticks = () => a; a.tickSize = () => a; a.tickSizeOuter = () => a;
        a.tickPadding = () => a; a.tickFormat = () => a;
        return a;
    }
    function makeSelection(nodes, parent = null) {
        const list = nodes.filter(Boolean);
        const sel = {
            node: () => list[0] || null,
            append(tag) {
                const created = list.map((p) => p.appendChild(makeEl(tag)));
                return makeSelection(created, list[0] || parent);
            },
            attr(k, v) {
                if (v === undefined) return list[0] ? list[0].getAttribute(k) : undefined;
                list.forEach((n) => n.setAttribute(k, typeof v === 'function' ? v(n.__data__) : v));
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
            select: (s) => makeSelection(list.flatMap((n) => n.querySelectorAll(s).slice(0, 1)), list[0] || parent),
            selectAll: (s) => s === '*'
                ? makeSelection(list.flatMap((n) => n.children), list[0] || parent)
                : makeSelection(list.flatMap((n) => n.querySelectorAll(s)), list[0] || parent),
            remove() { list.forEach((n) => n.remove()); return sel; },
            data(arrOrFn) {
                const p = list[0] || parent;
                const items = typeof arrOrFn === 'function' ? arrOrFn(p ? p.__data__ : null) : arrOrFn;
                return {
                    enter: () => ({
                        append: (tag) => makeSelection((items || []).map((d) => {
                            const c = makeEl(tag);
                            c.__data__ = d;
                            if (p) p.appendChild(c);
                            return c;
                        }), p),
                    }),
                };
            },
            filter: (fn) => makeSelection(list.filter((n) => fn(n.__data__)), parent),
            on: (evt, fn) => { list.forEach((n) => n.addEventListener(evt, fn)); return sel; },
            call: (fn) => { fn(sel); return sel; },
            transition: () => sel,
            duration: () => sel,
        };
        return sel;
    }

    const body = makeEl('body');
    const containers = {
        'c-zero': makeEl('div', { id: 'c-zero', clientWidth: 460 }),
        'c-resize': makeEl('div', { id: 'c-resize', clientWidth: 460 }),
        'c-neg-all': makeEl('div', { id: 'c-neg-all', clientWidth: 460 }),
        'c-neg-mix': makeEl('div', { id: 'c-neg-mix', clientWidth: 460 }),
        'c-huge': makeEl('div', { id: 'c-huge', clientWidth: 460 }),
    };
    const d3 = {
        select: (t) => t === 'body' ? makeSelection([body]) : makeSelection(typeof t === 'string' ? (containers[t] ? [containers[t]] : []) : [t]),
        max: (arr, acc) => (!arr || !arr.length) ? undefined : Math.max(...arr.map((x) => acc ? acc(x) : x)),
        scaleBand: makeBandScale,
        scaleLinear: makeLinearScale,
        axisBottom: makeAxis,
        axisLeft: makeAxis,
    };
    const ctx = vm.createContext({
        d3,
        document: { getElementById: (id) => containers[id] || null, documentElement: { clientWidth: 900, clientHeight: 700 } },
        window: { scrollX: 0, scrollY: 0 },
        Intl,
        console,
    });
    vm.runInContext(bdochartJs, ctx);

    // 2a. 0-count notes array
    const zeroNotes = Array.from({ length: 10 }, (_, i) => ({ note: i + 1, nbnotes: 0 }));
    ctx.vbarchart('c-zero', {}, zeroNotes, (d) => d.note + '/10', (d) => d.nbnotes, 'Notes', { emptyMessage: 'Aucune note' });
    probe(containers['c-zero'].querySelectorAll('svg').length === 0, 'bdochart vbarchart notes toutes à 0 => aucun SVG');
    probe(containers['c-zero'].querySelectorAll('.bdo-chart-empty').length === 1, 'bdochart vbarchart notes toutes à 0 => message vide');

    // 2b. 25 resize redraws répétés + XSS label
    const xssLabel = '"><script>alert(1)</script> ' + 'A'.repeat(120);
    for (let i = 0; i < 25; i++) {
        containers['c-resize'].clientWidth = 300 + (i % 5) * 60;
        ctx.hbarchart('c-resize', {}, [{ l: xssLabel, v: 12 }], (d) => d.l, (d) => d.v, 'Top');
    }
    probe(containers['c-resize'].querySelectorAll('svg').length === 1, 'bdochart 25 resize redraws laissent exactement 1 SVG');
    probe(body.querySelectorAll('.tooltip').length === 1, 'bdochart 25 resize redraws ne dupliquent pas .tooltip sur body');
    const bar = containers['c-resize'].querySelectorAll('.bdo-chart-bar')[0];
    bar.listeners.mouseover[0].call(bar, { pageX: 100, pageY: 100 }, bar.__data__);
    const tip = body.querySelectorAll('.tooltip')[0];
    probe(tip.children[0].textContent === xssLabel, 'bdochart tooltip stocke le label XSS via textContent sans HTML');

    // 2c. Valeurs énormes (1e9)
    ctx.hbarchart('c-huge', {}, [{ l: 'Mega', v: 1000000000 }], (d) => d.l, (d) => d.v, 'Huge');
    probe(containers['c-huge'].querySelectorAll('.bdo-chart-bar').length === 1, 'bdochart gère valeurs énormes (1e9)');

    // 2d. Valeurs toutes négatives -> ne doit pas dessiner d'axe inversé [0, -2.3]
    ctx.hbarchart('c-neg-all', {}, [{ l: 'Neg1', v: -5 }, { l: 'Neg2', v: -2 }], (d) => d.l, (d) => d.v, 'Neg');
    probe(
        containers['c-neg-all'].querySelectorAll('svg').length === 0,
        'bdochart hbarchart valeurs toutes négatives ([-5, -2]) ne doit pas rendre un axe inversé négatif',
        'BUG bdochart.js valeurs négatives'
    );

    // 2e. Valeurs mixtes négative + positive -> barre négative ne doit pas avoir de label texte dans la marge gauche
    ctx.hbarchart('c-neg-mix', {}, [{ l: 'Neg', v: -5 }, { l: 'Pos', v: 10 }], (d) => d.l, (d) => d.v, 'Mix');
    const negBarValues = containers['c-neg-mix'].querySelectorAll('.bar-value').map((n) => parseFloat(n.getAttribute('x')));
    probe(
        negBarValues.every((xPos) => xPos >= 0),
        'bdochart hbarchart valeur négative mixte ne place pas .bar-value à x < 0 sur l\'axe Y',
        'BUG bdochart.js label négatif hors zone'
    );
}

// =============================================================================
// 3. PROBES collection-grid.js : cookies/storage corrompus, double-clic rapide
// =============================================================================
{
    const doc = makeEl('document');
    const body = makeEl('body');
    const grid = makeEl('div', { className: 'collec-album-grid is-grid-medium', attrs: { 'data-grid-context': 'collection' } });
    const card = makeEl('article', { className: 'collec-album-card', attrs: { 'data-id-edition': '101', 'data-id-tome': '55', 'data-flg-lu': 'N' } });
    const toggleBtn = makeEl('button', { className: 'collec-card-action js-grid-toggle-read' });
    const removeBtn = makeEl('button', { className: 'collec-card-action js-grid-remove' });
    const icon = makeEl('i', { className: 'fas fa-check' });
    const lbl = makeEl('span', { className: 'collec-action-label', textContent: 'Marquer lu' });
    toggleBtn.appendChild(icon);
    toggleBtn.appendChild(lbl);
    card.appendChild(toggleBtn);
    card.appendChild(removeBtn);
    grid.appendChild(card);
    body.appendChild(grid);
    doc.appendChild(body);

    const win = { location: { search: '' }, localStorage: { getItem: () => 'invalid_huge', setItem() {} } };
    let postCount = 0;
    let nextPostResponse = null;
    const alertMessages = [];
    const { $, runReady } = makeJQuery(doc, body, win, {
        post() {
            postCount++;
            return {
                done(fn) { if (nextPostResponse !== null) fn(nextPostResponse); return this; },
                fail() { return this; },
                always(fn) { if (nextPostResponse !== null) fn(); return this; },
            };
        },
    });
    const ctx = vm.createContext({
        window: win, document: Object.assign(doc, { cookie: 'grid_size=bogus' }),
        jQuery: $, $: $, URLSearchParams,
        modifierCollection: (url, _s, data) => $.post(url, data),
        erreurCollection: () => {},
        bdovoreModal: {
            defaultErrorMessage: 'Erreur générique',
            alert(msg) { alertMessages.push(msg); },
            confirm: () => makePromise({}),
        },
        console,
    });
    vm.runInContext(collectionGridJs, ctx);
    runReady();

    probe(grid.classList.contains('is-grid-medium'), 'collection-grid.js retombe sur is-grid-medium si cookie/localStorage invalides');
    toggleBtn.trigger('click');
    toggleBtn.trigger('click');
    probe(postCount === 1, 'collection-grid.js bloque le double-clic rapide sur js-grid-toggle-read pendant la requête en cours');

    // deleteAlbum renvoyant data.error sous forme de tableau ['No data to delete']
    nextPostResponse = { error: ['No data to delete'] };
    removeBtn.trigger('click');
    probe(
        alertMessages.length === 1 && alertMessages[0] === 'No data to delete',
        'collection-grid.js affiche le texte de data.error tableau sans dialogue vide'
    );
}

// =============================================================================
// 4. PROBES monactu.js : XSS pseudo/label dans Liste, suggestions, autocomplete
// =============================================================================
{
    const xssPseudo = '<img src=x onerror=alert(1)>';
    const doc = makeEl('document');
    const body = makeEl('body');
    const page = makeEl('div', { attrs: { 'data-actu-page': '', 'data-mode': '2', 'data-nb-mois': '0' } });
    const openBtn = makeEl('button', { attrs: { 'data-open-authors-modal': '' } });
    const dialog = makeEl('dialog', { id: 'actuAuthorsDialog' });
    const status = makeEl('div', { id: 'actuAuthorsStatus', hidden: true });
    const countBadge = makeEl('span', { attrs: { 'data-authors-modal-count': '' } });
    const search = makeEl('input', { id: 'actuAuthorSearch' });
    const results = makeEl('ul', { id: 'actuAuthorResults', hidden: true });
    const selected = makeEl('ul', { id: 'actuAuthorsSelected' });
    const selectedEmpty = makeEl('p', { id: 'actuAuthorsSelectedEmpty' });
    const sugWrap = makeEl('div', { id: 'actuSuggestionsWrap', hidden: true });
    const sugList = makeEl('div', { id: 'actuAuthorsSuggestions' });
    const saveBtn = makeEl('button', { id: 'actuAuthorsSaveBtn' });

    [status, countBadge, search, results, selected, selectedEmpty, sugWrap, sugList, saveBtn].forEach((n) => dialog.appendChild(n));
    page.appendChild(openBtn);
    page.appendChild(dialog);
    body.appendChild(page);
    doc.appendChild(body);

    const win = {
        location: { href: 'https://www.bdovore.test/macollection/monactu' },
        setTimeout: (fn) => { fn(); return 1; },
        clearTimeout() {},
    };
    let listeShouldFail = false;
    const { $, runReady } = makeJQuery(doc, body, win, {
        getJSON(url) {
            if (url.includes('Auteurfavoris/liste')) {
                if (listeShouldFail) {
                    return makePromise(undefined, { responseJSON: { error: 'Erreur réseau' } });
                }
                return makePromise({
                    auteurs: [{ id: 1, pseudo: xssPseudo }],
                    suggestions: [{ id: 2, pseudo: xssPseudo, score: 5 }],
                    max: 20,
                });
            }
            return makePromise([{ id: 3, label: xssPseudo }]);
        },
        ajax() { return makePromise({ ok: true, count: 1 }); },
    });
    const ctx = vm.createContext({ window: win, document: Object.assign(doc, { cookie: '' }), jQuery: $, $: $, URL, console });
    vm.runInContext(monactuJs, ctx);
    runReady();

    openBtn.trigger('click');
    probe(saveBtn.disabled === false, 'monactu.js réactive #actuAuthorsSaveBtn après succès Auteurfavoris/liste');
    search.value = 'xx';
    search.trigger('input');

    const selectedHtml = serializeTree(selected);
    const sugHtml = serializeTree(sugList);
    const acHtml = serializeTree(results);
    probe(!selectedHtml.includes('<img src=x'), 'monactu.js échappe pseudo XSS dans les auteurs sélectionnés');
    probe(!sugHtml.includes('<img src=x'), 'monactu.js échappe pseudo XSS dans les suggestions');
    probe(!acHtml.includes('<img src=x'), 'monactu.js échappe label XSS dans l\'autocomplete');

    // Quand Auteurfavoris/liste échoue, $saveBtn doit rester désactivé
    listeShouldFail = true;
    openBtn.trigger('click');
    probe(saveBtn.disabled === true, 'monactu.js garde #actuAuthorsSaveBtn désactivé si Auteurfavoris/liste échoue');
}

// =============================================================================
// 5. PROBES seriecomplete.js : XSS DOM, polarité wishlist, dérive compteur Exclusions
// =============================================================================
{
    const xss = '"><img src=x onerror=alert(1)>';
    const doc = makeEl('document');
    const body = makeEl('body');
    const app = makeEl('div', {
        id: 'scApp',
        attrs: {
            'data-base-url': 'https://www.bdovore.test/',
            'data-couv-url': '/couv/',
            'data-active-tab': 'series',
            'data-active-serie': '10',
            'data-hide-wishlist': '0',
            'data-exclusions-count': '0',
        },
    });
    const csrfInput = makeEl('input', { attrs: { name: 'csrf_token', value: 'csrf76' } });
    const excluCountSpan = makeEl('span', { attrs: { 'data-sc-exclusions-count': '' }, textContent: '(0)' });
    const tabSeries = makeEl('button', { id: 'scTabSeries', attrs: { role: 'tab', 'aria-selected': 'true' } });
    const tabAll = makeEl('button', { id: 'scTabAll', attrs: { role: 'tab', 'aria-selected': 'false' } });
    const panelSeries = makeEl('section', { id: 'scPanelSeries' });
    const panelAll = makeEl('section', { id: 'scPanelAll', hidden: true });
    const sortSeries = makeEl('select', { id: 'scSortSeries', value: 'nom_asc' });
    const sortAll = makeEl('select', { id: 'scSortAll', value: 'parution_desc' });
    const searchInput = makeEl('input', { id: 'scSearchInput', value: '' });
    const searchClear = makeEl('button', { id: 'scSearchClear', hidden: true });
    const hideWishlist = makeEl('input', { id: 'scHideWishlist', attrs: { type: 'checkbox' }, checked: false });
    const rayonTous = makeEl('input', { attrs: { type: 'radio', name: 'sc_rayon', value: 'Tous' }, checked: true });
    const masterDetail = makeEl('div', { id: 'scMasterDetail' });
    const seriesList = makeEl('div', { id: 'scSeriesList' });
    const serieItem10 = makeEl('button', {
        className: 'sc-series-item is-active',
        attrs: { 'data-id-serie': '10', 'data-nom': 'Série A', 'data-origine': 'BD', 'data-genre': 'Aventure', 'data-nb-album': '2', 'data-couv': 's.jpg' },
    });
    serieItem10.appendChild(makeEl('span', { attrs: { 'data-serie-badge': '10' }, textContent: '2' }));
    seriesList.appendChild(serieItem10);
    const detailList = makeEl('div', { id: 'scDetailList' });
    // Deux tomes manquants initiaux dans la même série 10
    for (const tid of [1001, 1002]) {
        const card = makeEl('article', {
            className: 'sc-album-card',
            attrs: { 'data-id-tome': String(tid), 'data-id-edition': String(tid * 10), 'data-id-serie': '10' },
        });
        card.appendChild(makeEl('button', { className: 'js-sc-ignore-tome' }));
        detailList.appendChild(card);
    }
    const detailContent = makeEl('div', { id: 'scDetailContent' });
    const detailLink = makeEl('a', { id: 'scDetailLink', textContent: 'Série A' });
    const detailMissingBadge = makeEl('span', { id: 'scDetailMissingBadge' });
    const detailGenre = makeEl('span', { id: 'scDetailGenre' });
    const detailCover = makeEl('img', { id: 'scDetailCover' });
    const detailStatus = makeEl('div', { id: 'scDetailStatus', hidden: true });
    const detailEmpty = makeEl('div', { id: 'scDetailEmpty', hidden: true });
    const allList = makeEl('div', { id: 'scAllList' });
    const allEmpty = makeEl('div', { id: 'scAllEmpty', hidden: true });
    const allSummaryText = makeEl('span', { id: 'scAllSummaryText' });
    const allPagination = makeEl('nav', { id: 'scAllPagination', hidden: true });
    const allPrevBtn = makeEl('button', { id: 'scAllPrevBtn' });
    const allNextBtn = makeEl('button', { id: 'scAllNextBtn' });
    const allPageInd = makeEl('span', { id: 'scAllPageIndicator' });
    const excluBtn = makeEl('button', { id: 'scExclusionsBtn' });
    const excluDialog = makeEl('dialog', { id: 'scExclusionsDialog' });
    const excluList = makeEl('div', { id: 'scExclusionsList' });
    const excluEmpty = makeEl('p', { id: 'scExclusionsEmpty', hidden: true });
    const excluStatus = makeEl('div', { id: 'scExclusionsStatus', hidden: true });

    [
        csrfInput, excluCountSpan, tabSeries, tabAll, panelSeries, panelAll,
        sortSeries, sortAll, searchInput, searchClear, hideWishlist, rayonTous,
        masterDetail, seriesList, detailList, detailContent, detailLink,
        detailMissingBadge, detailGenre, detailCover, detailStatus, detailEmpty,
        allList, allEmpty, allSummaryText, allPagination, allPrevBtn, allNextBtn, allPageInd,
        excluBtn, excluDialog, excluList, excluEmpty, excluStatus,
        makeEl('div', { id: 'scDetailPlaceholder', hidden: true }),
        makeEl('div', { id: 'scSeriesEmpty', hidden: true }),
        makeEl('p', { id: 'scSeriesEmptyText' }),
        makeEl('span', { id: 'scVisibleSeriesCount' }),
        makeEl('div', { id: 'scSortSeriesWrap' }),
        makeEl('div', { id: 'scSortAllWrap', hidden: true }),
        makeEl('input', { id: 'scExcludeSerieIdInput', value: '10' }),
        makeEl('input', { id: 'scExcludeTomeSerieInput', value: '10' }),
    ].forEach((n) => app.appendChild(n));
    body.appendChild(app);
    doc.appendChild(body);

    const getCalls = [];
    const postCalls = [];
    const win = {
        innerWidth: 1200,
        history: { replaceState() {} },
        location: { href: 'https://www.bdovore.test/macollection/seriecomplete' },
        setTimeout: (fn) => { fn(); return 1; },
        clearTimeout() {},
    };
    const { $, runReady } = makeJQuery(doc, body, win, {
        getJSON(url, params) {
            getCalls.push({ url, params });
            if (params.data === 'Albummanquant' && params.mode === 'all') {
                return makePromise({
                    nbmanquant: 1,
                    data: [{
                        ID_TOME: 55, ID_EDITION: 550, ID_SERIE: 10,
                        TITRE_TOME: xss, NUM_TOME: '1', NOM_SERIE: xss,
                        IMG_COUV: xss, DTE_PARUTION: '2099-01-01',
                    }],
                });
            }
            if (params.data === 'ListExclusion') {
                // La base ne compte qu'UNE série (ID 10) avec des tomes ignorés
                return makePromise([{ ID_SERIE: 10, NOM_SERIE: xss, SOURCE: 'album' }]);
            }
            return makePromise({ data: [] });
        },
        ajax(opts) {
            postCalls.push(opts);
            return makePromise({ result: 'ok', error: '' });
        },
    });
    const ctx = vm.createContext({
        window: win, document: Object.assign(doc, { createTextNode: makeTextNode, createDocumentFragment: () => makeEl('frag') }),
        jQuery: $, $: $, URL, HTMLDialogElement: function () {}, console,
    });
    vm.runInContext(seriecompleteJs, ctx);
    runReady();

    // 5a. Polarité hideWishlist + XSS dans mode=all + activeSerieDirty
    tabAll.trigger('click');
    const callAllShow = getCalls.find((c) => c.params.mode === 'all');
    probe(callAllShow && callAllShow.params.includeAchat === 1, 'seriecomplete.js envoie includeAchat=1 quand Masquer ma wishlist est décoché');
    const allHtml = serializeTree(allList);
    probe(!allHtml.includes('<img src=x'), 'seriecomplete.js échappe TITRE_TOME/NOM_SERIE/IMG_COUV XSS dans Tous les manquants');

    // Ignorer un album de la série active (10) depuis l'onglet Tous les manquants -> activeSerieDirty rafraîchit au retour
    const allIgnoreBtn = allList.querySelector('.js-sc-ignore-tome');
    probe(Boolean(allIgnoreBtn), 'seriecomplete.js rend .js-sc-ignore-tome dans Tous les manquants');
    const detailCallsBeforeSwitch = getCalls.filter((c) => c.params.data === 'Albummanquant' && c.params.id_serie === 10).length;
    if (allIgnoreBtn) allIgnoreBtn.trigger('click');
    tabSeries.trigger('click');
    const detailCallsAfterSwitch = getCalls.filter((c) => c.params.data === 'Albummanquant' && c.params.id_serie === 10).length;
    probe(
        detailCallsAfterSwitch > detailCallsBeforeSwitch,
        'seriecomplete.js activeSerieDirty recharge le détail de la série 10 au retour depuis Tous les manquants'
    );

    tabAll.trigger('click');
    hideWishlist.checked = true;
    hideWishlist.trigger('change');
    const callSeriesHide = getCalls.find((c) => c.params.data === 'Albummanquant' && !c.params.mode && !c.params.id_serie);
    const callAllHide = getCalls.filter((c) => c.params.mode === 'all').pop();
    probe(
        callSeriesHide && callSeriesHide.params.includeAchat === 0 && callAllHide && callAllHide.params.includeAchat === 0,
        'seriecomplete.js envoie includeAchat=0 sur liste séries ET mode=all quand Masquer ma wishlist est coché'
    );

    // 5b. syncExclusionsCount() garde Exclusions (N) synchronisé après 2 tomes ignorés dans la même série
    tabSeries.trigger('click');
    // Recharger deux cartes dans detailList (loadSeriesDetail ci-dessus les a vidées car mock renvoie [])
    for (const tid of [2001, 2002]) {
        const card = makeEl('article', {
            className: 'sc-album-card',
            attrs: { 'data-id-tome': String(tid), 'data-id-edition': String(tid * 10), 'data-id-serie': '10' },
        });
        card.appendChild(makeEl('button', { className: 'js-sc-ignore-tome' }));
        detailList.appendChild(card);
    }
    const ignoreBtns = detailList.querySelectorAll('.js-sc-ignore-tome');
    ignoreBtns[0].trigger('click');
    ignoreBtns[1].trigger('click');
    const countAfterTwoTomes = excluCountSpan.textContent;
    excluBtn.trigger('click'); // ListExclusion renvoie 1 série exclue
    const countAfterModalSync = excluCountSpan.textContent;
    probe(
        countAfterTwoTomes === '(1)' && countAfterTwoTomes === countAfterModalSync,
        `seriecomplete.js syncExclusionsCount() maintient Exclusions (1) après 2 tomes ignorés (${countAfterTwoTomes} avant modale vs ${countAfterModalSync} après)`,
        'BUG #75 seriecomplete.js compteur Exclusions'
    );
    probe(!serializeTree(excluList).includes('<img src=x'), 'seriecomplete.js échappe NOM_SERIE XSS dans la modale Exclusions');
}

console.log(`\n=== RÉSUMÉ PROBES JS ===\n${checks} probes exécutées, ${failures} échec(s).`);
if (findings.length) {
    console.log('Findings reproduits :');
    findings.forEach((f) => console.log(' -', f));
}
process.exit(failures > 0 ? 1 : 0);
