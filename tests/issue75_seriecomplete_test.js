// Issue #75 — Tests JS de public/script/seriecomplete.js :
// onglets Par série / Tous les manquants, maître-détail AJAX + history.replaceState + retour mobile,
// filtres (recherche, rayon, Masquer ma wishlist, tris), actions POST+CSRF (J'ai, Je veux,
// Ignorer ce tome + Annuler, Ignorer cette série), modale Exclusions + ListTomesExclus&with_details=1 + Rétablir.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const scJs = fs.readFileSync(path.join(__dirname, '../public/script/seriecomplete.js'), 'utf8');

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
        value: opts.value !== undefined ? opts.value : '',
        checked: Boolean(opts.checked),
        hidden: Boolean(opts.hidden),
        disabled: Boolean(opts.disabled),
        open: false,
        children: [],
        parentNode: null,
        removed: false,
        listeners: {},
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
        appendChild(c) {
            if (c.tagName === 'FRAGMENT') {
                c.children.slice().forEach((child) => el.appendChild(child));
                return c;
            }
            if (c.parentNode) {
                c.parentNode.children = c.parentNode.children.filter((x) => x !== c);
            }
            c.parentNode = this;
            this.children.push(c);
            return c;
        },
        remove() {
            this.removed = true;
            if (this.parentNode) {
                this.parentNode.children = this.parentNode.children.filter((x) => x !== this);
            }
        },
        focus() {},
        showModal() { this.open = true; },
        close() {
            this.open = false;
            (this.listeners.close || []).forEach((fn) => fn.call(this));
        },
        getBoundingClientRect() { return { left: 0, right: 400, top: 0, bottom: 400 }; },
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
        const mCompound = s.match(/^([a-zA-Z0-9_-]*)(?:\.([a-zA-Z0-9_-]+))?\[([a-zA-Z0-9_-]+)(?:="([^"]*)")?\](?::(not\(\[hidden\]\)))?$/);
        if (mCompound) {
            if (mCompound[1] && el.tagName.toLowerCase() !== mCompound[1].toLowerCase()) return false;
            if (mCompound[2] && !el.classList.contains(mCompound[2])) return false;
            const val = el.getAttribute(mCompound[3]);
            if (mCompound[4] === undefined ? val === null : String(val) !== mCompound[4]) return false;
            if (mCompound[5] && el.hidden) return false;
            return true;
        }
        const mClassNotHidden = s.match(/^\.([a-zA-Z0-9_-]+):not\(\[hidden\]\)$/);
        if (mClassNotHidden) {
            return el.classList.contains(mClassNotHidden[1]) && !el.hidden;
        }
        const mChecked = s.match(/^input\[name="([^"]+)"\]:checked$/);
        if (mChecked) {
            return el.tagName === 'INPUT' && el.getAttribute('name') === mChecked[1] && el.checked;
        }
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

function parseMini(html) {
    const mTag = html.match(/^<([a-zA-Z0-9]+)/);
    const tag = mTag ? mTag[1] : 'div';
    const mClass = html.match(/class="([^"]*)"/);
    const mText = html.match(/>([^<]*)<\/[a-zA-Z0-9]+>$/);
    return makeEl(tag, {
        className: mClass ? mClass[1] : '',
        textContent: mText ? mText[1] : '',
        hidden: /\bhidden\b/.test(html),
    });
}

function buildSerieCompleteEnv({ innerWidth = 1024, getJsonHandler, ajaxHandler } = {}) {
    const doc = makeEl('document');
    const body = makeEl('body');
    const app = makeEl('div', {
        id: 'scApp',
        attrs: {
            'data-sc-app': '',
            'data-base-url': '/',
            'data-couv-url': '/couv/',
            'data-active-tab': 'series',
            'data-active-serie': '10',
            'data-hide-wishlist': '0',
            'data-exclusions-count': '1',
        },
    });
    const csrfInput = makeEl('input', { attrs: { type: 'hidden', name: 'csrf_token' }, value: 'csrf-sc-75' });
    const seriesCountEl = makeEl('span', { attrs: { 'data-sc-series-count': '' }, textContent: '2' });
    const seriesLabelEl = makeEl('span', { attrs: { 'data-sc-series-label': '' }, textContent: 'séries' });
    const missingCountEl = makeEl('span', { attrs: { 'data-sc-missing-count': '' }, textContent: '4' });
    const missingLabelEl = makeEl('span', { attrs: { 'data-sc-missing-label': '' }, textContent: 'albums manquants' });
    const excluBtn = makeEl('button', { id: 'scExclusionsBtn' });
    const excluCountBadge = makeEl('span', { attrs: { 'data-sc-exclusions-count': '' }, textContent: '(1)' });
    excluBtn.appendChild(excluCountBadge);

    const tabsWrap = makeEl('div', { className: 'sc-tabs' });
    const tabSeries = makeEl('button', { id: 'scTabSeries', className: 'is-active', attrs: { role: 'tab', 'aria-selected': 'true', tabindex: '0', 'data-sc-tab': 'series' } });
    const tabAll = makeEl('button', { id: 'scTabAll', attrs: { role: 'tab', 'aria-selected': 'false', tabindex: '-1', 'data-sc-tab': 'all' } });
    tabsWrap.appendChild(tabSeries);
    tabsWrap.appendChild(tabAll);

    const rayonTous = makeEl('input', { attrs: { type: 'radio', name: 'sc_rayon' }, value: 'Tous', checked: true });
    const rayonMangas = makeEl('input', { attrs: { type: 'radio', name: 'sc_rayon' }, value: 'Mangas', checked: false });
    const hideWishlist = makeEl('input', { id: 'scHideWishlist', attrs: { type: 'checkbox' }, checked: false });
    const searchInput = makeEl('input', { id: 'scSearchInput', value: '' });
    const searchClear = makeEl('button', { id: 'scSearchClear', hidden: true });
    const sortSeriesWrap = makeEl('label', { id: 'scSortSeriesWrap' });
    const sortSeries = makeEl('select', { id: 'scSortSeries', value: 'nom_asc' });
    const sortAllWrap = makeEl('label', { id: 'scSortAllWrap', hidden: true });
    const sortAll = makeEl('select', { id: 'scSortAll', value: 'parution_desc' });

    const panelSeries = makeEl('section', { id: 'scPanelSeries' });
    const masterDetail = makeEl('div', { id: 'scMasterDetail' });
    const seriesList = makeEl('div', { id: 'scSeriesList' });
    const serie10 = makeEl('button', {
        className: 'sc-series-item is-active',
        attrs: { 'data-id-serie': '10', 'data-nom': 'Astérix', 'data-origine': 'BD', 'data-genre': 'Humour', 'data-nb-album': '1', 'data-couv': '10.jpg', 'data-serie-url': '/serie-10', 'aria-current': 'true' },
    });
    serie10.appendChild(makeEl('span', { attrs: { 'data-serie-badge': '10' }, textContent: '1' }));
    const serie20 = makeEl('button', {
        className: 'sc-series-item',
        attrs: { 'data-id-serie': '20', 'data-nom': 'Naruto', 'data-origine': 'Mangas', 'data-genre': 'Shonen', 'data-nb-album': '3', 'data-couv': '20.jpg', 'data-serie-url': '/serie-20', 'aria-current': 'false' },
    });
    serie20.appendChild(makeEl('span', { attrs: { 'data-serie-badge': '20' }, textContent: '3' }));
    seriesList.appendChild(serie10);
    seriesList.appendChild(serie20);

    const seriesEmpty = makeEl('div', { id: 'scSeriesEmpty', hidden: true });
    const seriesEmptyText = makeEl('p', { id: 'scSeriesEmptyText' });
    seriesEmpty.appendChild(seriesEmptyText);
    const visibleSeriesCount = makeEl('span', { id: 'scVisibleSeriesCount', textContent: '2' });

    const mobileBackBtn = makeEl('button', { id: 'scMobileBackBtn' });
    const detailContent = makeEl('div', { id: 'scDetailContent' });
    const detailPlaceholder = makeEl('div', { id: 'scDetailPlaceholder', hidden: true });
    const detailCover = makeEl('img', { id: 'scDetailCover' });
    const detailLink = makeEl('a', { id: 'scDetailLink', textContent: 'Astérix' });
    const detailMissingBadge = makeEl('span', { id: 'scDetailMissingBadge', textContent: '1 manquant' });
    const detailGenre = makeEl('span', { id: 'scDetailGenre', textContent: 'BD · Humour' });
    const detailStatus = makeEl('div', { id: 'scDetailStatus', hidden: true });
    const excludeSerieForm = makeEl('form', { id: 'scExcludeSerieForm' });
    const excludeSerieIdInput = makeEl('input', { id: 'scExcludeSerieIdInput', value: '10' });
    excludeSerieForm.appendChild(excludeSerieIdInput);
    const excludeTomeSerieInput = makeEl('input', { id: 'scExcludeTomeSerieInput', value: '10' });
    const detailList = makeEl('div', { id: 'scDetailList' });
    const card101 = makeEl('article', {
        className: 'collec-album-card sc-album-card',
        attrs: { 'data-id-tome': '101', 'data-id-edition': '201', 'data-id-serie': '10' },
    });
    const btnOwn = makeEl('button', { className: 'js-sc-own' });
    const btnWish = makeEl('button', { className: 'js-sc-wish' });
    const btnIgnoreTome = makeEl('button', { className: 'js-sc-ignore-tome' });
    card101.appendChild(btnOwn);
    card101.appendChild(btnWish);
    card101.appendChild(btnIgnoreTome);
    detailList.appendChild(card101);
    const detailEmpty = makeEl('div', { id: 'scDetailEmpty', hidden: true });

    detailContent.appendChild(detailCover);
    detailContent.appendChild(detailLink);
    detailContent.appendChild(detailMissingBadge);
    detailContent.appendChild(detailGenre);
    detailContent.appendChild(excludeSerieForm);
    detailContent.appendChild(excludeTomeSerieInput);
    detailContent.appendChild(detailStatus);
    detailContent.appendChild(detailList);
    detailContent.appendChild(detailEmpty);

    masterDetail.appendChild(seriesList);
    masterDetail.appendChild(seriesEmpty);
    masterDetail.appendChild(visibleSeriesCount);
    masterDetail.appendChild(mobileBackBtn);
    masterDetail.appendChild(detailContent);
    masterDetail.appendChild(detailPlaceholder);
    panelSeries.appendChild(masterDetail);

    const panelAll = makeEl('section', { id: 'scPanelAll', hidden: true });
    const allSummaryText = makeEl('span', { id: 'scAllSummaryText' });
    const allList = makeEl('div', { id: 'scAllList' });
    const allEmpty = makeEl('div', { id: 'scAllEmpty', hidden: true });
    const allPagination = makeEl('nav', { id: 'scAllPagination', hidden: true });
    const allPrevBtn = makeEl('button', { id: 'scAllPrevBtn' });
    const allNextBtn = makeEl('button', { id: 'scAllNextBtn' });
    const allPageIndicator = makeEl('span', { id: 'scAllPageIndicator' });
    allPagination.appendChild(allPrevBtn);
    allPagination.appendChild(allPageIndicator);
    allPagination.appendChild(allNextBtn);
    panelAll.appendChild(allSummaryText);
    panelAll.appendChild(allList);
    panelAll.appendChild(allEmpty);
    panelAll.appendChild(allPagination);

    const exclusionsDialog = makeEl('dialog', { id: 'scExclusionsDialog' });
    const closeExcluBtn = makeEl('button', { attrs: { 'data-sc-close-exclusions': '' } });
    const exclusionsStatus = makeEl('div', { id: 'scExclusionsStatus', hidden: true });
    const exclusionsList = makeEl('div', { id: 'scExclusionsList' });
    const exclusionsEmpty = makeEl('p', { id: 'scExclusionsEmpty', hidden: true });
    exclusionsDialog.appendChild(closeExcluBtn);
    exclusionsDialog.appendChild(exclusionsStatus);
    exclusionsDialog.appendChild(exclusionsList);
    exclusionsDialog.appendChild(exclusionsEmpty);

    [
        csrfInput, seriesCountEl, seriesLabelEl, missingCountEl, missingLabelEl,
        excluBtn, tabsWrap, rayonTous, rayonMangas, hideWishlist,
        searchInput, searchClear, sortSeriesWrap, sortSeries, sortAllWrap, sortAll,
        panelSeries, panelAll, exclusionsDialog,
    ].forEach((c) => app.appendChild(c));
    body.appendChild(app);
    doc.appendChild(body);

    const readyFns = [];
    const timers = [];
    const getJsonCalls = [];
    const ajaxCalls = [];
    const replaceStates = [];

    const jqWrap = (nodes) => {
        const list = Array.isArray(nodes) ? nodes : (nodes ? [nodes] : []);
        const obj = {
            length: list.length,
            0: list[0],
            get() { return list.slice(); },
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
            is(sel) { return sel === ':checked' ? Boolean(list[0] && list[0].checked) : false; },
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
            html(h) { if (list[0]) list[0].innerHTML = String(h); return obj; },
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
            first() { return jqWrap(list[0] ? [list[0]] : []); },
            hasClass(c) { return Boolean(list[0] && list[0].classList.contains(c)); },
            offset() { return { top: 100, left: 0 }; },
            remove() { list.forEach((el) => el.remove()); return obj; },
            fadeOut(ms, fn) { if (fn) fn(); return obj; },
            _isJq: true,
        };
        return obj;
    };

    const document = {
        activeElement: excluBtn,
        getElementById: (id) => doc.querySelector('#' + id),
        querySelector: (s) => doc.querySelector(s),
        querySelectorAll: (s) => doc.querySelectorAll(s),
        createDocumentFragment: () => makeEl('fragment'),
        createTextNode: (t) => makeEl('text', { textContent: String(t) }),
    };

    const $ = (sel) => {
        if (typeof sel === 'function') { readyFns.push(sel); return; }
        if (sel === document || sel === doc) return jqWrap(doc);
        if (typeof sel === 'string') {
            if (sel.trim().startsWith('<')) return jqWrap(parseMini(sel));
            return jqWrap(doc.querySelectorAll(sel));
        }
        return jqWrap(sel);
    };
    $.bdovore = { URL: '/', CSRF: 'csrf-sc-75' };
    $.trim = (s) => String(s || '').trim();
    $.isArray = Array.isArray;
    $.extend = Object.assign;
    $.Deferred = () => {
        let state = 'pending';
        const d = [];
        const p = { done: (fn) => { if (state === 'resolved') fn(); else d.push(fn); return p; } };
        return { resolve: () => { state = 'resolved'; d.forEach((f) => f()); }, reject: () => {}, promise: () => p };
    };
    $.getJSON = (url, params) => {
        getJsonCalls.push({ url, params });
        const payload = getJsonHandler ? getJsonHandler(url, params) : { data: [], nbmanquant: 0 };
        const p = {
            done: (fn) => { fn(payload); return p; },
            fail: () => p,
            always: (fn) => { fn(); return p; },
            abort: () => {},
        };
        return p;
    };
    $.ajax = (opts) => {
        ajaxCalls.push(opts);
        const res = ajaxHandler ? ajaxHandler(opts) : { ok: true, payload: { error: '' } };
        const p = {
            done: (fn) => { if (res.ok) fn(res.payload); return p; },
            fail: (fn) => { if (!res.ok) fn(res.xhr || { responseJSON: { error: 'Erreur' } }); return p; },
            always: (fn) => { fn(); return p; },
        };
        return p;
    };

    const windowObj = {
        innerWidth,
        location: { href: 'https://www.bdovore.test/macollection/seriecomplete' },
        history: { replaceState: (s, t, u) => replaceStates.push(u) },
        scrollTo: () => {},
        confirm: () => true,
        setTimeout: (fn, delay = 0) => { const id = timers.push({ fn, delay }); return id; },
        clearTimeout: () => {},
        bdovoreModal: { confirm: () => $.Deferred().resolve && { done: (fn) => { fn(); return { fail: () => {} }; } } },
    };
    // Provide clean bdovoreModal.confirm
    windowObj.bdovoreModal = {
        confirm: () => {
            const p = { done: (fn) => { fn(); return p; }, fail: () => p };
            return p;
        },
    };

    function HTMLDialogElement() {}
    HTMLDialogElement.prototype.closedBy = '';

    const ctx = vm.createContext({
        $,
        jQuery: $,
        document,
        window: windowObj,
        HTMLDialogElement,
        URL,
        console,
    });
    vm.runInContext(scJs, ctx);
    readyFns.forEach((fn) => fn($));

    return {
        doc, body, app, excluBtn, excluCountBadge,
        tabSeries, tabAll, panelSeries, panelAll,
        rayonTous, rayonMangas, hideWishlist, searchInput, searchClear, sortSeries, sortAll,
        masterDetail, seriesList, serie10, serie20, visibleSeriesCount, mobileBackBtn,
        detailList, detailLink, detailMissingBadge, excludeSerieForm, card101, btnOwn, btnWish, btnIgnoreTome,
        allSummaryText, allList, allPagination, allNextBtn,
        exclusionsDialog, exclusionsList, exclusionsEmpty,
        seriesCountEl, missingCountEl,
        getJsonCalls, ajaxCalls, replaceStates,
        flushTimers: (maxDelay = 500) => {
            const pending = timers.slice();
            timers.length = 0;
            for (const t of pending) {
                if (t.delay <= maxDelay) t.fn();
                else timers.push(t);
            }
        },
    };
}

// 1. Maître-détail Par série (mobile + history.replaceState + filtre Rayon + recherche + tri)
{
    const env = buildSerieCompleteEnv({
        innerWidth: 600,
        getJsonHandler: (url, params) => {
            if (params.data === 'Albummanquant' && params.id_serie === 20) {
                return {
                    nbalbum: 1,
                    nbmanquant: 2,
                    data: [
                        { ID_TOME: 201, ID_EDITION: 301, ID_SERIE: 20, TITRE_TOME: 'Tome 2', NUM_TOME: '2', DTE_PARUTION: '2026-01-01' },
                        { ID_TOME: 202, ID_EDITION: 302, ID_SERIE: 20, TITRE_TOME: 'Tome 3', NUM_TOME: '3', DTE_PARUTION: '2099-01-01' },
                    ],
                };
            }
            return { data: [] };
        },
    });

    // Clic sur série 20 -> AJAX Albummanquant&id_serie=20, replaceState, passage en vue détail mobile
    env.serie20.trigger('click');
    assert.equal(env.getJsonCalls[0].params.id_serie, 20);
    assert.ok(env.replaceStates.some((u) => u.includes('lstSerie=20')), 'history.replaceState synchronise lstSerie=20');
    assert.equal(env.masterDetail.classList.contains('is-mobile-detail'), true, 'vue détail mobile activée');
    assert.equal(env.detailList.querySelectorAll('.sc-album-card').length, 2);

    // Retour mobile
    env.mobileBackBtn.trigger('click');
    assert.equal(env.masterDetail.classList.contains('is-mobile-detail'), false, 'bouton retour mobile désactive is-mobile-detail');

    // Filtre Rayon = Mangas -> masque Astérix (BD), garde Naruto (Mangas)
    env.rayonTous.checked = false;
    env.rayonMangas.checked = true;
    env.rayonMangas.trigger('change');
    assert.equal(env.serie10.hidden, true, 'série BD masquée sous rayon Mangas');
    assert.equal(env.serie20.hidden, false);
    assert.equal(env.visibleSeriesCount.textContent, '1');
}

// 2. Onglet Tous les manquants + Masquer ma wishlist + tri
{
    const env = buildSerieCompleteEnv({
        getJsonHandler: (url, params) => {
            if (params.mode === 'all') {
                return {
                    nbmanquant: 30,
                    data: [{ ID_TOME: 501, ID_EDITION: 601, ID_SERIE: 20, NOM_SERIE: 'Naruto', TITRE_TOME: 'T72', NUM_TOME: '72' }],
                };
            }
            return { data: [{ ID_SERIE: 20, NOM_SERIE: 'Naruto', nb_album: 3, ORIGINE: 'Mangas', NOM_GENRE: 'Shonen' }] };
        },
    });

    env.tabAll.trigger('click');
    assert.equal(env.panelAll.hidden, false);
    assert.equal(env.panelSeries.hidden, true);
    assert.equal(env.getJsonCalls[0].params.mode, 'all');
    assert.equal(env.allList.querySelectorAll('.sc-album-card').length, 1);
    assert.equal(env.allPagination.hidden, false, 'pagination affichée quand nbmanquant > 24');

    env.sortAll.value = 'serie_asc';
    env.sortAll.trigger('change');
    assert.equal(env.getJsonCalls[1].params.sort, 'serie_asc');

    env.hideWishlist.checked = true;
    env.hideWishlist.trigger('change');
    assert.ok(env.getJsonCalls.some((c) => c.params.includeAchat === 0), 'Masquer ma wishlist envoie includeAchat=0');
}

// 3. Actions directes (J'ai, Ignorer ce tome + Annuler, Ignorer cette série) en POST + CSRF
{
    const env = buildSerieCompleteEnv({
        getJsonHandler: () => ({ data: [{ ID_SERIE: 10, NOM_SERIE: 'Astérix', nb_album: 1 }] }),
    });

    // J'ai sur tome 101
    env.btnOwn.trigger('click');
    assert.equal(env.ajaxCalls[0].url, '/macollection/majcollection?api_version=2');
    assert.equal(env.ajaxCalls[0].method, 'POST');
    assert.equal(env.ajaxCalls[0].data.csrf_token, 'csrf-sc-75');
    assert.equal(env.ajaxCalls[0].data.flg_achat, 'N');
    env.flushTimers();
    assert.equal(env.card101.removed, true, 'carte supprimée après J\'ai');
}

{
    const env = buildSerieCompleteEnv({
        getJsonHandler: () => ({ data: [{ ID_SERIE: 10, NOM_SERIE: 'Astérix', nb_album: 1 }] }),
    });

    // Ignorer ce tome -> POST excludealbum + bandeau Annuler -> POST includealbum
    env.btnIgnoreTome.trigger('click');
    assert.equal(env.ajaxCalls[0].url, '/macollection/excludealbum?id_serie=10&id_tome=101');
    assert.equal(env.ajaxCalls[0].data.csrf_token, 'csrf-sc-75');
    assert.equal(env.excluCountBadge.textContent, '(2)', 'compteur exclusions incrémenté');
    env.flushTimers();

    const undoBtn = env.body.querySelector('.sc-toast-undo');
    assert.ok(undoBtn, 'bandeau Annuler affiché');
    undoBtn.trigger('click');
    assert.equal(env.ajaxCalls[1].url, '/macollection/includealbum?id_serie=10&id_tome=101');
    assert.equal(env.ajaxCalls[1].data.csrf_token, 'csrf-sc-75');
    assert.equal(env.excluCountBadge.textContent, '(1)', 'compteur exclusions décrémenté après Annuler');

    // Ignorer cette série -> POST excludeserie
    env.excludeSerieForm.trigger('submit');
    assert.equal(env.ajaxCalls[2].url, '/macollection/excludeserie?id_serie=10');
    assert.equal(env.ajaxCalls[2].data.csrf_token, 'csrf-sc-75');
}

// 4. Modale Exclusions : ListExclusion, ListTomesExclus&with_details=1 et Rétablir en 1 clic
{
    const env = buildSerieCompleteEnv({
        getJsonHandler: (url, params) => {
            if (params.data === 'ListExclusion') {
                return [
                    { ID_SERIE: 30, NOM_SERIE: 'Série entière', SOURCE: 'serie' },
                    { ID_SERIE: 40, NOM_SERIE: 'Série partielle', SOURCE: 'album' },
                ];
            }
            if (params.data === 'ListTomesExclus') {
                return [{ ID_TOME: 401, NUM_TOME: '4', TITRE: 'Tome ignoré', IMG_COUV: '401.jpg' }];
            }
            return { data: [] };
        },
    });

    env.excluBtn.trigger('click');
    assert.equal(env.exclusionsDialog.open, true);
    assert.equal(env.exclusionsList.children.length, 2);
    assert.equal(env.excluCountBadge.textContent, '(2)');

    // Déplier les tomes ignorés de la série 40
    const partialItem = env.exclusionsList.children[1];
    partialItem.querySelector('.js-sc-toggle-exclu-tomes').trigger('click');
    assert.ok(env.getJsonCalls.some((c) => c.params.data === 'ListTomesExclus' && c.params.id_serie === 40 && c.params.with_details === 1), 'appel ListTomesExclus avec with_details=1');
    assert.equal(partialItem.querySelectorAll('.sc-exclu-tome-row').length, 1);

    // Rétablir le tome 401
    partialItem.querySelector('.js-sc-restore-tome').trigger('click');
    assert.equal(env.ajaxCalls[0].url, '/macollection/includealbum?id_serie=40&id_tome=401');
    assert.equal(env.ajaxCalls[0].data.csrf_token, 'csrf-sc-75');
    assert.equal(env.exclusionsList.children.length, 1, 'entrée série retirée une fois le dernier tome rétabli');

    // Rétablir la série complète 30
    env.exclusionsList.children[0].querySelector('.js-sc-restore-serie').trigger('click');
    assert.equal(env.ajaxCalls[1].url, '/macollection/includeserie?id_serie=30');
    assert.equal(env.ajaxCalls[1].data.csrf_token, 'csrf-sc-75');
    assert.equal(env.exclusionsList.children.length, 0);
    assert.equal(env.exclusionsEmpty.hidden, false);
    assert.equal(env.excluCountBadge.textContent, '(0)');
}

console.log('Tests JS seriecomplete.js OK');
