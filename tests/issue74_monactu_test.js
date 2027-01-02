// Issue #74 — Tests JS de public/script/monactu.js :
// popover Réglages (cookie monactu_nb_mois + navigation), modale Auteurs favoris
// (chargement Liste, suggestions, autocomplete, ajout/retrait, plafond 20, POST Save + CSRF, erreurs).
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const monactuJs = fs.readFileSync(path.join(__dirname, '../public/script/monactu.js'), 'utf8');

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
    };
}

function makeEl(tag, opts = {}) {
    const el = {
        tagName: tag.toUpperCase(),
        id: opts.id || '',
        className: opts.className || '',
        classList: makeClassList((opts.className || '').split(/\s+/).filter(Boolean)),
        attrs: Object.assign({}, opts.attrs || {}),
        textContent: opts.textContent || '',
        value: opts.value || '',
        hidden: Boolean(opts.hidden),
        disabled: Boolean(opts.disabled),
        open: false,
        children: [],
        parentNode: null,
        listeners: {},
        focused: false,
        setAttribute(k, v) {
            this.attrs[k] = String(v);
            if (k === 'open') this.open = true;
        },
        getAttribute(k) { return k in this.attrs ? this.attrs[k] : null; },
        removeAttribute(k) {
            delete this.attrs[k];
            if (k === 'open') this.open = false;
        },
        addEventListener(evt, fn) { (this.listeners[evt] ||= []).push(fn); },
        appendChild(c) { c.parentNode = this; this.children.push(c); return c; },
        remove() {
            if (this.parentNode) {
                this.parentNode.children = this.parentNode.children.filter((x) => x !== this);
            }
        },
        focus() { this.focused = true; },
        showModal() { this.open = true; },
        close() {
            this.open = false;
            (this.listeners.close || []).forEach((fn) => fn.call(this));
        },
        closest(sel) {
            let cur = this;
            while (cur) {
                if (matches(cur, sel)) return cur;
                cur = cur.parentNode;
            }
            return null;
        },
        querySelector(sel) { return this.querySelectorAll(sel)[0] || null; },
        querySelectorAll(sel) {
            const out = [];
            const walk = (n) => {
                for (const c of n.children) {
                    if (matches(c, sel)) out.push(c);
                    walk(c);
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

function matches(el, selector) {
    return selector.split(',').some((part) => {
        const s = part.trim();
        if (!s) return false;
        if (s.startsWith('#')) return el.id === s.slice(1);
        if (s.startsWith('.')) return el.classList.contains(s.slice(1));
        const mAttr = s.match(/^\[([a-zA-Z0-9_-]+)(?:="([^"]*)")?\]$/);
        if (mAttr) {
            const val = el.getAttribute(mAttr[1]);
            return mAttr[2] === undefined ? val !== null : String(val) === mAttr[2];
        }
        return el.tagName.toLowerCase() === s.toLowerCase();
    });
}

function parseMiniTag(html) {
    const mTag = html.match(/^<([a-zA-Z0-9]+)/);
    const tag = mTag ? mTag[1] : 'div';
    const mClass = html.match(/class="([^"]*)"/);
    return makeEl(tag, { className: mClass ? mClass[1] : '' });
}

function buildMonactuEnv({ listeResponse, autocompleteResponses = {}, saveBehavior } = {}) {
    const doc = makeEl('document');
    const body = makeEl('body');
    const pageEl = makeEl('div', { className: 'actu-page', attrs: { 'data-actu-page': '', 'data-mode': '2', 'data-nb-mois': '0' } });
    const authorsBtn = makeEl('button', { id: 'actuAuthorsBtn', attrs: { 'data-open-authors-modal': '' } });
    const authorsCountSpan = makeEl('span', { attrs: { 'data-authors-count': '' }, textContent: '(1)' });
    authorsBtn.appendChild(authorsCountSpan);

    const settingsBtn = makeEl('button', { id: 'actuSettingsBtn', attrs: { 'aria-expanded': 'false' } });
    const settingsPanel = makeEl('div', { id: 'actuSettingsPanel', hidden: true });
    const optDefault = makeEl('button', { className: 'actu-settings-option is-active', attrs: { 'data-nb-mois': '0' } });
    const opt3m = makeEl('button', { className: 'actu-settings-option', attrs: { 'data-nb-mois': '3' } });
    settingsPanel.appendChild(optDefault);
    settingsPanel.appendChild(opt3m);

    const dialog = makeEl('dialog', { id: 'actuAuthorsDialog' });
    const closeBtn = makeEl('button', { attrs: { 'data-close-authors-modal': '' } });
    const statusEl = makeEl('div', { id: 'actuAuthorsStatus', hidden: true });
    const modalCount = makeEl('span', { attrs: { 'data-authors-modal-count': '' }, textContent: '0 / 20' });
    const acWrap = makeEl('div', { className: 'actu-autocomplete-wrap' });
    const searchInput = makeEl('input', { id: 'actuAuthorSearch' });
    const resultsList = makeEl('ul', { id: 'actuAuthorResults', hidden: true });
    acWrap.appendChild(searchInput);
    acWrap.appendChild(resultsList);
    const selectedList = makeEl('ul', { id: 'actuAuthorsSelected' });
    const selectedEmpty = makeEl('p', { id: 'actuAuthorsSelectedEmpty', hidden: true });
    const suggestionsWrap = makeEl('div', { id: 'actuSuggestionsWrap', hidden: true });
    const suggestionsList = makeEl('div', { id: 'actuAuthorsSuggestions' });
    suggestionsWrap.appendChild(suggestionsList);
    const saveBtn = makeEl('button', { id: 'actuAuthorsSaveBtn' });

    dialog.appendChild(closeBtn);
    dialog.appendChild(statusEl);
    dialog.appendChild(modalCount);
    dialog.appendChild(acWrap);
    dialog.appendChild(selectedList);
    dialog.appendChild(selectedEmpty);
    dialog.appendChild(suggestionsWrap);
    dialog.appendChild(saveBtn);

    pageEl.appendChild(authorsBtn);
    pageEl.appendChild(settingsBtn);
    pageEl.appendChild(settingsPanel);
    pageEl.appendChild(dialog);
    body.appendChild(pageEl);
    doc.appendChild(body);

    const readyFns = [];
    const timers = [];
    const cookies = {};
    const ajaxCalls = [];
    const getJsonCalls = [];
    const locationObj = { href: 'https://www.bdovore.test/macollection/monactu?mode=2&page=2' };

    const jqWrap = (nodes) => {
        const list = Array.isArray(nodes) ? nodes : (nodes ? [nodes] : []);
        const obj = {
            length: list.length,
            0: list[0],
            first() { return jqWrap(list[0] ? [list[0]] : []); },
            each(fn) { list.forEach((el, i) => fn.call(el, i, el)); return obj; },
            on(evt, selOrFn, fn) {
                const handler = typeof selOrFn === 'function' ? selOrFn : fn;
                const sel = typeof selOrFn === 'string' ? selOrFn : null;
                list.forEach((el) => el.addEventListener(evt, (e) => {
                    if (!sel) handler.call(el, e);
                    else {
                        const matched = e.target && e.target.closest ? e.target.closest(sel) : null;
                        if (matched) handler.call(matched, e);
                    }
                }));
                return obj;
            },
            addClass(c) { list.forEach((el) => String(c).split(/\s+/).forEach((x) => x && el.classList.add(x))); return obj; },
            removeClass(c) { list.forEach((el) => String(c).split(/\s+/).forEach((x) => x && el.classList.remove(x))); return obj; },
            toggleClass(c, f) { list.forEach((el) => el.classList.toggle(c, f)); return obj; },
            attr(k, v) {
                if (v === undefined) return list[0] ? list[0].getAttribute(k) : undefined;
                list.forEach((el) => el.setAttribute(k, v));
                return obj;
            },
            prop(k, v) {
                if (v === undefined) return list[0] ? list[0][k] : undefined;
                list.forEach((el) => { el[k] = v; });
                return obj;
            },
            val(v) {
                if (v === undefined) return list[0] ? list[0].value : '';
                list.forEach((el) => { el.value = String(v); });
                return obj;
            },
            text(t) {
                if (t === undefined) return list[0] ? list[0].textContent : '';
                list.forEach((el) => { el.textContent = String(t); });
                return obj;
            },
            empty() { list.forEach((el) => { el.children = []; }); return obj; },
            append(child) {
                const c = child && child._isJq ? child[0] : child;
                if (c) list.forEach((el) => el.appendChild(c));
                return obj;
            },
            appendTo(target) {
                const targets = typeof target === 'string' ? doc.querySelectorAll(target) : [target[0] || target];
                if (targets[0] && list[0]) targets[0].appendChild(list[0]);
                return obj;
            },
            closest(sel) { return jqWrap(list[0] ? list[0].closest(sel) : null); },
            find(sel) { return jqWrap(list[0] ? list[0].querySelectorAll(sel) : []); },
            children(sel) {
                if (!list[0]) return jqWrap([]);
                return jqWrap(sel ? list[0].children.filter((c) => matches(c, sel)) : list[0].children);
            },
            focus() { if (list[0]) list[0].focus(); return obj; },
            remove() { list.forEach((el) => el.remove()); return obj; },
            fadeOut(ms, fn) { if (fn) fn(); return obj; },
            _isJq: true,
        };
        return obj;
    };

    const document = {
        activeElement: authorsBtn,
        getElementById: (id) => doc.querySelector('#' + id),
        querySelector: (s) => doc.querySelector(s),
        querySelectorAll: (s) => doc.querySelectorAll(s),
        addEventListener: (evt, fn) => doc.addEventListener(evt, fn),
        get cookie() { return Object.entries(cookies).map(([k, v]) => `${k}=${encodeURIComponent(v)}`).join('; '); },
        set cookie(val) {
            const [pair] = String(val).split(';');
            const eq = pair.indexOf('=');
            if (eq !== -1) cookies[pair.slice(0, eq).trim()] = decodeURIComponent(pair.slice(eq + 1));
        },
    };

    const $ = (sel) => {
        if (typeof sel === 'function') { readyFns.push(sel); return; }
        if (sel === document || sel === doc) return jqWrap(doc);
        if (typeof sel === 'string') {
            if (sel.trim().startsWith('<')) return jqWrap(parseMiniTag(sel));
            return jqWrap(doc.querySelectorAll(sel));
        }
        return jqWrap(sel);
    };
    $.bdovore = { URL: '/', CSRF: 'csrf-monactu-74' };
    $.trim = (s) => String(s || '').trim();
    $.isArray = Array.isArray;
    $.getJSON = (url, params) => {
        getJsonCalls.push({ url, params });
        let ok = true;
        let payload = null;
        if (url.includes('Auteurfavoris/liste')) {
            payload = listeResponse || { auteurs: [], suggestions: [], max: 20 };
        } else if (url.includes('Getjson?data=Auteur')) {
            payload = autocompleteResponses[(params && params.term) || ''] || [];
        } else {
            ok = false;
        }
        const p = {
            done: (fn) => { if (ok) fn(payload); return p; },
            fail: (fn) => { if (!ok) fn({ responseJSON: { error: 'Erreur' } }, 'error'); return p; },
            always: (fn) => { fn(); return p; },
            abort: () => {},
        };
        return p;
    };
    $.ajax = (opts) => {
        ajaxCalls.push(opts);
        const res = saveBehavior ? saveBehavior(opts) : { ok: true, payload: { ok: true, count: (opts.data.author_ids || []).length } };
        const p = {
            done: (fn) => { if (res.ok) fn(res.payload); return p; },
            fail: (fn) => { if (!res.ok) fn(res.xhr || { responseJSON: { error: 'Session expirée.' } }); return p; },
            always: (fn) => { fn(); return p; },
        };
        return p;
    };

    const windowObj = {
        document,
        location: locationObj,
        setTimeout: (fn) => { const id = timers.push(fn); return id; },
        clearTimeout: () => {},
    };

    const ctx = vm.createContext({
        $,
        jQuery: $,
        document,
        window: windowObj,
        URL,
        console,
    });
    vm.runInContext(monactuJs, ctx);
    readyFns.forEach((fn) => fn($));

    return {
        doc, body, pageEl, authorsBtn, authorsCountSpan,
        settingsBtn, settingsPanel, opt3m,
        dialog, statusEl, modalCount, searchInput, resultsList,
        selectedList, selectedEmpty, suggestionsWrap, suggestionsList, saveBtn,
        cookies, locationObj, ajaxCalls, getJsonCalls,
        flushTimers: () => { while (timers.length) timers.shift()(); },
    };
}

// 1. Popover Réglages : ouverture, Escape, sélection nb_mois -> cookie + redirection sans page
{
    const env = buildMonactuEnv();
    assert.equal(env.settingsPanel.hidden, true);
    env.settingsBtn.trigger('click');
    assert.equal(env.settingsPanel.hidden, false);
    assert.equal(env.settingsBtn.getAttribute('aria-expanded'), 'true');

    env.doc.trigger('keydown', { key: 'Escape' });
    assert.equal(env.settingsPanel.hidden, true, 'Escape ferme le popover Réglages');
    assert.equal(env.settingsBtn.getAttribute('aria-expanded'), 'false');

    env.settingsBtn.trigger('click');
    env.opt3m.trigger('click');
    assert.equal(env.cookies.monactu_nb_mois, '3', 'cookie monactu_nb_mois écrit');
    assert.equal(env.locationObj.href, 'https://www.bdovore.test/macollection/monactu?mode=2&nb_mois=3', 'redirection avec nb_mois=3 et page réinitialisée');
}

// 2. Modale Auteurs favoris : chargement, suggestions, autocomplete, ajout, retrait, plafond 20, Save POST+CSRF
{
    const env = buildMonactuEnv({
        listeResponse: {
            auteurs: [{ id: 5, pseudo: 'Franquin' }],
            suggestions: [{ id: 8, pseudo: 'Uderzo' }],
            max: 20,
        },
        autocompleteResponses: {
            Mo: [{ id: 12, label: 'Moebius' }],
        },
        saveBehavior: (opts) => ({
            ok: true,
            payload: { ok: true, count: opts.data.author_ids.length },
        }),
    });

    env.authorsBtn.trigger('click');
    assert.equal(env.dialog.open, true, 'modale dialog ouverte');
    assert.equal(env.modalCount.textContent, '1 / 20');
    assert.equal(env.selectedList.children.length, 1);
    assert.equal(env.suggestionsList.children.length, 1);

    // Ajouter via suggestion
    env.suggestionsList.children[0].trigger('click');
    assert.equal(env.selectedList.children.length, 2, 'suggestion ajoutée');
    assert.equal(env.modalCount.textContent, '2 / 20');
    assert.equal(env.suggestionsWrap.hidden, true, 'suggestions masquées une fois toutes ajoutées');

    // Recherche autocomplete (>= 2 lettres, debounce, flèche bas + Entrée)
    env.searchInput.value = 'Mo';
    env.searchInput.trigger('input');
    env.flushTimers();
    assert.equal(env.resultsList.hidden, false);
    assert.equal(env.resultsList.children.length, 1);
    env.searchInput.trigger('keydown', { key: 'ArrowDown' });
    env.searchInput.trigger('keydown', { key: 'Enter' });
    assert.equal(env.selectedList.children.length, 3, 'auteur ajouté via autocomplete clavier');
    assert.equal(env.modalCount.textContent, '3 / 20');

    // Retirer un auteur
    env.selectedList.children[0].querySelector('[data-remove-author-id]').trigger('click');
    assert.equal(env.selectedList.children.length, 2);
    assert.equal(env.modalCount.textContent, '2 / 20');

    // Enregistrement POST + CSRF
    env.saveBtn.trigger('click');
    assert.equal(env.ajaxCalls.length, 1);
    assert.equal(env.ajaxCalls[0].url, '/Auteurfavoris/save');
    assert.equal(env.ajaxCalls[0].method, 'POST');
    assert.equal(env.ajaxCalls[0].data.csrf_token, 'csrf-monactu-74');
    assert.deepEqual(env.ajaxCalls[0].data.author_ids, [8, 12]);
    assert.equal(env.authorsCountSpan.textContent, '(2)');
    assert.equal(env.dialog.open, false, 'modale fermée après sauvegarde');
    assert.ok(env.body.querySelector('.actu-toast'), 'toast affiché');
}

// 3. Plafond 20 auteurs et erreur serveur sur sauvegarde
{
    const fullList = Array.from({ length: 20 }, (_, i) => ({ id: i + 1, pseudo: 'Auteur ' + (i + 1) }));
    const env = buildMonactuEnv({
        listeResponse: { auteurs: fullList, suggestions: [{ id: 99, pseudo: 'Extra' }], max: 20 },
        saveBehavior: () => ({ ok: false, xhr: { responseJSON: { error: 'Session expirée. Rechargez la page.' } } }),
    });
    env.authorsBtn.trigger('click');
    assert.equal(env.modalCount.textContent, '20 / 20');
    assert.equal(env.searchInput.disabled, true, 'champ recherche désactivé à 20/20');
    assert.equal(env.suggestionsList.children[0].disabled, true, 'suggestions désactivées à 20/20');

    env.saveBtn.trigger('click');
    assert.equal(env.dialog.open, true, 'modale reste ouverte en cas d\'erreur');
    assert.equal(env.statusEl.hidden, false);
    assert.equal(env.statusEl.textContent, 'Session expirée. Rechargez la page.');
}

console.log('Tests JS monactu.js OK');
