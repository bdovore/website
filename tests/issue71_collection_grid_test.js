// Issue #71 — Contrôles JS de la vue Grille (collection-grid.js) :
// densité Petite|Moyenne|Grande + persistance localStorage/cookie,
// bascule FLG_LU, J'ai acheté, Retirer (confirmation) et gestion d'erreurs.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const collectionJs = fs.readFileSync(path.join(__dirname, '../public/script/collection.js'), 'utf8');
const gridJs = fs.readFileSync(path.join(__dirname, '../public/script/collection-grid.js'), 'utf8');

function makeClassList(initial = []) {
    const set = new Set(initial);
    return {
        add: (...names) => names.forEach((n) => n && set.add(n)),
        remove: (...names) => names.forEach((n) => n && set.delete(n)),
        contains: (n) => set.has(n),
        toggle: (n, force) => {
            const add = typeof force === 'boolean' ? force : !set.has(n);
            if (add) set.add(n);
            else set.delete(n);
            return add;
        },
        toArray: () => Array.from(set),
    };
}

function makeElement(tag, opts = {}) {
    const el = {
        tagName: tag.toUpperCase(),
        id: opts.id || '',
        className: opts.className || '',
        classList: makeClassList((opts.className || '').split(/\s+/).filter(Boolean)),
        attributes: Object.assign({}, opts.attributes || {}),
        textContent: opts.textContent || '',
        innerHTML: opts.innerHTML || '',
        disabled: false,
        children: [],
        parentNode: null,
        removed: false,
        listeners: {},
        setAttribute(k, v) { this.attributes[k] = String(v); },
        getAttribute(k) { return k in this.attributes ? this.attributes[k] : null; },
        removeAttribute(k) { delete this.attributes[k]; },
        addEventListener(evt, fn) { (this.listeners[evt] ||= []).push(fn); },
        appendChild(child) { child.parentNode = this; this.children.push(child); return child; },
        remove() {
            this.removed = true;
            if (this.parentNode) {
                this.parentNode.children = this.parentNode.children.filter((c) => c !== this);
            }
        },
        replaceWith(newEl) {
            if (!this.parentNode) return;
            const idx = this.parentNode.children.indexOf(this);
            if (idx !== -1) {
                newEl.parentNode = this.parentNode;
                this.parentNode.children.splice(idx, 1, newEl);
            }
            this.removed = true;
        },
        closest(selector) {
            let cur = this;
            while (cur) {
                if (matches(cur, selector)) return cur;
                cur = cur.parentNode;
            }
            return null;
        },
        querySelector(selector) { return this.querySelectorAll(selector)[0] || null; },
        querySelectorAll(selector) {
            const out = [];
            const visit = (node) => {
                for (const c of node.children) {
                    if (matches(c, selector)) out.push(c);
                    visit(c);
                }
            };
            visit(this);
            return out;
        },
        click() {
            const event = { target: this, preventDefault() {}, stopPropagation() {} };
            let cur = this;
            while (cur) {
                for (const fn of (cur.listeners.click || [])) {
                    fn.call(cur, event);
                }
                cur = cur.parentNode;
            }
        },
    };
    return el;
}

function matches(el, selector) {
    return selector.split(',').some((part) => {
        const s = part.trim();
        if (!s) return false;
        const mClassAttr = s.match(/^\.([a-zA-Z0-9_-]+)\[([a-zA-Z0-9_-]+)(?:="([^"]*)")?\]$/);
        if (mClassAttr) {
            return el.classList.contains(mClassAttr[1]) && matches(el, `[${mClassAttr[2]}${mClassAttr[3] !== undefined ? `="${mClassAttr[3]}"` : ''}]`);
        }
        const mAttr = s.match(/^\[([a-zA-Z0-9_-]+)(?:="([^"]*)")?\]$/);
        if (mAttr) {
            const actual = el.getAttribute(mAttr[1]);
            return mAttr[2] === undefined ? actual !== null : String(actual) === mAttr[2];
        }
        if (s.startsWith('.')) return el.classList.contains(s.slice(1));
        if (s.startsWith('#')) return el.id === s.slice(1);
        return el.tagName.toLowerCase() === s.toLowerCase();
    });
}

function parseMiniHtml(html) {
    const root = makeElement('div');
    const mClass = html.match(/class="([^"]*)"/);
    if (mClass) root.className = mClass[1];
    root.classList = makeClassList((root.className || '').split(/\s+/).filter(Boolean));
    if (html.includes('collec-badge--unread')) {
        root.classList.add('collec-badge', 'collec-badge--unread');
    }
    const p = makeElement('p');
    root.appendChild(p);
    return root;
}

function buildScenario({
    contextMode = 'collection',
    initialStorage = {},
    initialCookie = '',
    search = '',
    confirmAnswer = true,
    postBehavior = null,
    cards = null,
} = {}) {
    const storage = Object.assign({}, initialStorage);
    const localStorage = {
        getItem: (k) => (k in storage ? storage[k] : null),
        setItem: (k, v) => { storage[k] = String(v); },
        removeItem: (k) => { delete storage[k]; },
    };
    const cookies = {};
    if (initialCookie) {
        initialCookie.split(';').forEach((p) => {
            const [k, ...v] = p.trim().split('=');
            if (k) cookies[k] = decodeURIComponent(v.join('='));
        });
    }
    const cookieWrites = [];
    const posts = [];
    const alerts = [];
    const confirms = [];
    let readyHandlers = [];

    const doc = makeElement('document');
    const subtitle = makeElement('p', { className: 'collec-subtitle' });
    const countValue = String(cards ? cards.length : 2);
    const countEl = makeElement('span', {
        attributes: { 'data-collection-count': countValue },
        textContent: countValue,
    });
    const countLabelEl = makeElement('span', {
        attributes: { 'data-collection-count-label': '', 'data-singular': 'album', 'data-plural': 'albums' },
        textContent: Number(countValue) > 1 ? 'albums' : 'album',
    });
    subtitle.appendChild(countEl);
    subtitle.appendChild(countLabelEl);
    doc.appendChild(subtitle);

    const btnSmall = makeElement('button', { className: 'collec-seg-item', attributes: { 'data-grid-density': 'small', 'aria-pressed': 'false' }, textContent: 'Petite' });
    const btnMedium = makeElement('button', { className: 'collec-seg-item is-active', attributes: { 'data-grid-density': 'medium', 'aria-pressed': 'true' }, textContent: 'Moyenne' });
    const btnLarge = makeElement('button', { className: 'collec-seg-item', attributes: { 'data-grid-density': 'large', 'aria-pressed': 'false' }, textContent: 'Grande' });
    doc.appendChild(btnSmall);
    doc.appendChild(btnMedium);
    doc.appendChild(btnLarge);

    const grid = makeElement('div', {
        className: 'collec-album-grid is-grid-medium',
        attributes: { 'data-grid-context': contextMode },
    });

    const cardFixtures = cards || [
        { idEdition: 501, idTome: 101, flgLu: 'N' },
        { idEdition: 502, idTome: 102, flgLu: 'O' },
    ];

    const builtCards = cardFixtures.map((spec) => {
        const card = makeElement('article', {
            className: 'collec-album-card',
            attributes: {
                'data-id-edition': String(spec.idEdition),
                'data-id-tome': String(spec.idTome),
                'data-flg-lu': spec.flgLu || 'N',
            },
        });
        const badges = makeElement('div', { className: 'collec-album-badges' });
        if (contextMode === 'collection' && (spec.flgLu || 'N') !== 'O') {
            badges.appendChild(makeElement('span', { className: 'collec-badge collec-badge--unread', textContent: 'Non lu' }));
        }
        card.appendChild(badges);

        if (contextMode === 'collection') {
            const isRead = spec.flgLu === 'O';
            const btnLu = makeElement('button', {
                className: 'collec-card-action js-grid-toggle-read',
                attributes: { title: isRead ? 'Marquer non lu' : 'Marquer lu' },
            });
            btnLu.appendChild(makeElement('i', { className: isRead ? 'fas fa-eye-slash' : 'fas fa-check' }));
            btnLu.appendChild(makeElement('span', { className: 'collec-action-label', textContent: isRead ? 'Marquer non lu' : 'Marquer lu' }));
            card.appendChild(btnLu);
        } else {
            const btnBuy = makeElement('button', { className: 'collec-card-action js-grid-mark-owned' });
            btnBuy.appendChild(makeElement('span', { className: 'collec-action-label', textContent: "J'ai" }));
            card.appendChild(btnBuy);
        }

        const btnRemove = makeElement('button', { className: 'collec-card-action js-grid-remove' });
        btnRemove.appendChild(makeElement('span', { className: 'collec-action-label', textContent: 'Retirer' }));
        card.appendChild(btnRemove);

        grid.appendChild(card);
        return {
            card,
            badges,
            btnLu: card.querySelector('.js-grid-toggle-read'),
            btnBuy: card.querySelector('.js-grid-mark-owned'),
            btnRemove,
        };
    });
    doc.appendChild(grid);

    const jqWrap = (nodes) => {
        const list = Array.isArray(nodes) ? nodes : (nodes ? [nodes] : []);
        const obj = {
            length: list.length,
            0: list[0],
            each(fn) { list.forEach((el, i) => fn.call(el, i, el)); return obj; },
            on(evt, selOrFn, fn) {
                const handler = typeof selOrFn === 'function' ? selOrFn : fn;
                const sel = typeof selOrFn === 'string' ? selOrFn : null;
                list.forEach((el) => el.addEventListener(evt, (e) => {
                    if (!sel) {
                        handler.call(el, e);
                    } else {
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
                list.forEach((el) => {
                    el.setAttribute(k, v);
                    if (k === 'class') el.classList = makeClassList(String(v).split(/\s+/).filter(Boolean));
                });
                return obj;
            },
            prop(k, v) {
                if (v === undefined) return list[0] ? list[0][k] : undefined;
                list.forEach((el) => { el[k] = v; });
                return obj;
            },
            text(t) {
                if (t === undefined) return list[0] ? list[0].textContent : '';
                list.forEach((el) => { el.textContent = String(t); });
                return obj;
            },
            append(htmlOrEl) {
                const child = typeof htmlOrEl === 'string' ? parseMiniHtml(htmlOrEl) : (htmlOrEl[0] || htmlOrEl);
                list.forEach((el) => el.appendChild(child));
                return obj;
            },
            closest(sel) { return jqWrap(list[0] ? list[0].closest(sel) : null); },
            find(sel) { return jqWrap(list[0] ? list[0].querySelectorAll(sel) : []); },
            siblings(sel) {
                if (!list[0] || !list[0].parentNode) return jqWrap([]);
                return jqWrap(list[0].parentNode.children.filter((c) => c !== list[0] && matches(c, sel)));
            },
            children(sel) {
                if (!list[0]) return jqWrap([]);
                return jqWrap(sel ? list[0].children.filter((c) => matches(c, sel)) : list[0].children);
            },
            end() { return jqWrap(list[0] ? (list[0].parentNode || list[0]) : null); },
            remove() { list.forEach((el) => el.remove()); return obj; },
            replaceWith(other) {
                const target = other[0] || other;
                list.forEach((el) => el.replaceWith(target));
                return obj;
            },
            fadeOut(ms, fn) { if (typeof ms === 'function') ms(); else if (fn) fn(); return obj; },
            add() { return obj; },
            not(sel) { return jqWrap(list.filter((el) => !matches(el, sel))); },
            html() { return obj; },
        };
        return obj;
    };

    const $ = (sel) => {
        if (typeof sel === 'function') { readyHandlers.push(sel); return; }
        if (sel === doc) return jqWrap(doc);
        if (typeof sel === 'string') {
            if (sel.trim().startsWith('<')) return jqWrap(parseMiniHtml(sel));
            return jqWrap(doc.querySelectorAll(sel));
        }
        return jqWrap(sel);
    };
    $.fn = {};
    $.bdovore = { URL: '/', CSRF: 'jeton-grid-71' };
    $.extend = Object.assign;
    $.Deferred = () => {
        let state = 'pending';
        const doneFns = [];
        const failFns = [];
        const p = {
            done: (fn) => { if (state === 'resolved') fn(); else doneFns.push(fn); return p; },
            fail: (fn) => { if (state === 'rejected') fn(); else failFns.push(fn); return p; },
        };
        return {
            resolve: () => { state = 'resolved'; doneFns.forEach((f) => f()); },
            reject: () => { state = 'rejected'; failFns.forEach((f) => f()); },
            promise: () => p,
        };
    };
    $.post = (url, data, cb, type) => {
        posts.push({ url, data, type });
        const res = postBehavior ? postBehavior(url, data) : { ok: true, payload: { error: '' } };
        const p = {
            done: (fn) => { if (res.ok) fn(res.payload); return p; },
            fail: (fn) => { if (!res.ok) fn(res.xhr || { responseJSON: { error: 'Erreur HTTP' } }); return p; },
            always: (fn) => { fn(); return p; },
        };
        if (res.ok && cb) cb(res.payload);
        return p;
    };

    const document = {
        querySelector: (s) => doc.querySelector(s),
        querySelectorAll: (s) => doc.querySelectorAll(s),
        getElementById: (id) => doc.querySelector('#' + id),
        addEventListener: (evt, fn) => doc.addEventListener(evt, fn),
        get cookie() {
            return Object.entries(cookies).map(([k, v]) => `${k}=${encodeURIComponent(v)}`).join('; ');
        },
        set cookie(val) {
            cookieWrites.push(val);
            const [pair] = String(val).split(';');
            const eq = pair.indexOf('=');
            if (eq !== -1) {
                cookies[pair.slice(0, eq).trim()] = decodeURIComponent(pair.slice(eq + 1));
            }
        },
    };
    // Make $(document) work identically to $(doc)
    const jqEntry = (sel) => (sel === document ? jqWrap(doc) : $(sel));
    Object.assign(jqEntry, $);

    const windowObj = {
        localStorage,
        document,
        location: { search },
        confirm: (msg) => { confirms.push(msg); return confirmAnswer; },
        alert: (msg) => { alerts.push(msg); },
    };

    const ctx = vm.createContext({
        $: jqEntry,
        jQuery: jqEntry,
        localStorage,
        document,
        window: windowObj,
        URLSearchParams,
        console,
    });
    vm.runInContext(collectionJs, ctx);
    vm.runInContext(gridJs, ctx);
    readyHandlers.forEach((fn) => fn(jqEntry));

    return {
        doc, grid, countEl, countLabelEl,
        btnSmall, btnMedium, btnLarge,
        cards: builtCards,
        storage, cookies, cookieWrites, posts, alerts, confirms,
    };
}

// 1. Densité par défaut = medium, clic Petite / Grande + persistance localStorage & cookie
{
    const env = buildScenario();
    assert.equal(env.grid.classList.contains('is-grid-medium'), true, 'densité par défaut medium');
    assert.equal(env.btnMedium.getAttribute('aria-pressed'), 'true');

    env.btnSmall.click();
    assert.equal(env.grid.classList.contains('is-grid-small'), true, 'passage en Petite');
    assert.equal(env.grid.classList.contains('is-grid-medium'), false);
    assert.equal(env.btnSmall.getAttribute('aria-pressed'), 'true');
    assert.equal(env.btnMedium.getAttribute('aria-pressed'), 'false');
    assert.equal(env.storage.bdo_collection_grid_size, 'small', 'persistance localStorage small');
    assert.equal(env.cookies.grid_size, 'small', 'persistance cookie small');

    env.btnLarge.click();
    assert.equal(env.grid.classList.contains('is-grid-large'), true, 'passage en Grande');
    assert.equal(env.storage.bdo_collection_grid_size, 'large', 'persistance localStorage large');
    assert.equal(env.cookies.grid_size, 'large', 'persistance cookie large');
}

// 2. Restauration depuis localStorage, puis cookie en secours, puis ?grid_size= dans l'URL
{
    const fromStorage = buildScenario({ initialStorage: { bdo_collection_grid_size: 'large' } });
    assert.equal(fromStorage.grid.classList.contains('is-grid-large'), true, 'restauration depuis localStorage');

    const fromCookie = buildScenario({ initialCookie: 'grid_size=small' });
    assert.equal(fromCookie.grid.classList.contains('is-grid-small'), true, 'restauration depuis cookie');

    const fromUrl = buildScenario({ initialStorage: { bdo_collection_grid_size: 'small' }, search: '?view=grid&grid_size=large' });
    assert.equal(fromUrl.grid.classList.contains('is-grid-large'), true, 'paramètre URL grid_size prioritaire');
    assert.equal(fromUrl.storage.bdo_collection_grid_size, 'large', 'paramètre URL enregistré dans localStorage');
}

// 3. Bascule FLG_LU sur Mes Albums : POST CSRF + mise à jour DOM (bouton + badge Non lu)
{
    const env = buildScenario({ contextMode: 'collection' });
    const first = env.cards[0]; // FLG_LU = 'N'
    first.btnLu.click();

    assert.equal(env.posts.length, 1);
    assert.equal(env.posts[0].url, '/macollection/majcollection');
    assert.equal(env.posts[0].data.id_edition, '501');
    assert.equal(env.posts[0].data.id_tome, '101');
    assert.equal(env.posts[0].data.flg_lu, 'O');
    assert.equal(env.posts[0].data.api_version, 2);
    assert.equal(env.posts[0].data.csrf_token, 'jeton-grid-71');

    assert.equal(first.card.getAttribute('data-flg-lu'), 'O', 'attribut data-flg-lu mis à jour');
    assert.equal(first.btnLu.querySelector('.collec-action-label').textContent, 'Marquer non lu');
    assert.equal(first.badges.querySelectorAll('.collec-badge--unread').length, 0, 'badge Non lu retiré');
    assert.equal(first.btnLu.disabled, false, 'bouton réactivé');

    // Re-bascule vers Non lu ('N')
    first.btnLu.click();
    assert.equal(env.posts[1].data.flg_lu, 'N');
    assert.equal(first.card.getAttribute('data-flg-lu'), 'N');
    assert.equal(first.btnLu.querySelector('.collec-action-label').textContent, 'Marquer lu');
    assert.equal(first.badges.querySelectorAll('.collec-badge--unread').length, 1, 'badge Non lu réaffiché');
}

// 4. Wishlist "J'ai acheté" : POST flg_achat=N + suppression carte + décrément compteur + état vide
{
    const env = buildScenario({
        contextMode: 'wishlist',
        cards: [
            { idEdition: 601, idTome: 201 },
            { idEdition: 602, idTome: 202 },
        ],
    });
    env.cards[0].btnBuy.click();

    assert.equal(env.posts.length, 1);
    assert.equal(env.posts[0].url, '/macollection/majcollection');
    assert.equal(env.posts[0].data.id_edition, '601');
    assert.equal(env.posts[0].data.flg_achat, 'N');
    assert.equal(env.posts[0].data.api_version, 2);
    assert.equal(env.posts[0].data.csrf_token, 'jeton-grid-71');

    assert.equal(env.cards[0].card.removed, true, 'carte retirée de la wishlist');
    assert.equal(env.countEl.getAttribute('data-collection-count'), '1', 'compteur décrémenté');
    assert.equal(env.countEl.textContent, '1');
    assert.equal(env.countLabelEl.textContent, 'album', 'accord singulier');

    // Dernière carte achetée -> message vide wishlist
    env.cards[1].btnBuy.click();
    assert.equal(env.countEl.getAttribute('data-collection-count'), '0');
    assert.equal(env.grid.removed, true, 'grille remplacée quand vide');
    assert.ok(env.doc.querySelector('.collec-empty'), 'état vide affiché');
}

// 5. Action "Retirer" : confirmation requise (annulation vs confirmation -> POST deleteAlbum + suppression)
{
    const cancelled = buildScenario({ contextMode: 'collection', confirmAnswer: false });
    cancelled.cards[0].btnRemove.click();
    assert.equal(cancelled.confirms.length, 1, 'confirmation demandée');
    assert.equal(cancelled.posts.length, 0, 'aucun POST si annulé');
    assert.equal(cancelled.cards[0].card.removed, false, 'carte conservée si annulé');

    const confirmed = buildScenario({ contextMode: 'wishlist', confirmAnswer: true });
    confirmed.cards[0].btnRemove.click();
    assert.equal(confirmed.confirms.length, 1);
    assert.equal(confirmed.posts.length, 1);
    assert.ok(confirmed.posts[0].url.startsWith('/macollection/deleteAlbum?api_version=2&id_edition=501'));
    assert.equal(confirmed.posts[0].data.csrf_token, 'jeton-grid-71');
    assert.equal(confirmed.cards[0].card.removed, true, 'carte supprimée après confirmation');
    assert.equal(confirmed.countEl.getAttribute('data-collection-count'), '1', 'compteur décrémenté après suppression');
}

// 6. Gestion des erreurs (erreur applicative + erreur HTTP .fail) : alerte, aucune mutation DOM
{
    const apiErr = buildScenario({
        contextMode: 'wishlist',
        postBehavior: () => ({ ok: true, payload: { error: 'Action refusée.' } }),
    });
    apiErr.cards[0].btnBuy.click();
    assert.deepEqual(apiErr.alerts, ['Action refusée.']);
    assert.equal(apiErr.cards[0].card.removed, false, 'carte conservée sur erreur métier');
    assert.equal(apiErr.cards[0].btnBuy.disabled, false, 'bouton réactivé sur erreur métier');
    assert.equal(apiErr.countEl.textContent, '2', 'compteur inchangé');

    const httpErr = buildScenario({
        contextMode: 'collection',
        postBehavior: () => ({ ok: false, xhr: { responseJSON: { error: 'Session expirée. Rechargez la page.' } } }),
    });
    httpErr.cards[0].btnLu.click();
    assert.deepEqual(httpErr.alerts, ['Session expirée. Rechargez la page.']);
    assert.equal(httpErr.cards[0].card.getAttribute('data-flg-lu'), 'N', 'état lu inchangé sur erreur HTTP');
    assert.equal(httpErr.cards[0].btnLu.disabled, false, 'bouton réactivé sur erreur HTTP');
}

console.log('Tests JS collection-grid.js OK');
