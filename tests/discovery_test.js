// Page Découverte : fresque en spirale d'albums similaires.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const lire = (f) => fs.readFileSync(path.join(__dirname, '../public/script', f), 'utf8');

function createEl(id = '') {
    const props = {};
    const classes = new Set();
    const el = {
        id,
        className: '',
        innerHTML: '',
        textContent: '',
        disabled: false,
        dataset: {},
        children: [],
        attributes: {},
        listeners: {},
        offsetLeft: 200,
        offsetTop: 200,
        offsetWidth: 120,
        offsetHeight: 173,
        clientWidth: 600,
        clientHeight: 500,
        scrollLeft: 0,
        scrollTop: 0,
        classList: {
            toggle(name, force) {
                const add = typeof force === 'boolean' ? force : !classes.has(name);
                if (add) classes.add(name);
                else classes.delete(name);
                return add;
            },
            contains(name) { return classes.has(name); }
        },
        style: {
            props,
            setProperty(k, v) { props[k] = v; }
        },
        appendChild(child) { this.children.push(child); return child; },
        setAttribute(k, v) { this.attributes[k] = v; },
        addEventListener(evt, fn) { this.listeners[evt] = fn; },
        querySelector() { return null; },
        scrollIntoView(opts) { this.lastScrollIntoView = opts; },
        scrollTo(opts) {
            this.scrollLeft = opts.left;
            this.scrollTop = opts.top;
        }
    };
    return el;
}

function runDiscovery(similById, startId = 1, mobile = false) {
    const page = createEl('discovery-page');
    page.dataset = { tome: String(startId), couvertures: '/couv/' };
    const grid = createEl('disco_couv');
    const stage = createEl('disco-stage');
    const centerTile = createEl('disco-center-tile');
    const expandBtn = createEl('disco-expand');
    const centerBtn = createEl('disco-center');
    const fullscreenBtn = createEl('disco-fullscreen');
    const fullscreenIcon = createEl();
    const fullscreenLabel = createEl();
    fullscreenBtn.querySelector = (sel) => (sel === 'i' ? fullscreenIcon : (sel === 'span' ? fullscreenLabel : null));
    const statusEl = createEl('disco-status');
    const body = createEl('body');
    const docListeners = {};
    let fancyboxOverlay = null;

    const byId = {
        'discovery-page': page,
        'disco_couv': grid,
        'disco-stage': stage,
        'disco-center-tile': centerTile,
        'disco-expand': expandBtn,
        'disco-center': centerBtn,
        'disco-fullscreen': fullscreenBtn,
        'disco-status': statusEl
    };

    const calls = [];
    const $ = () => ({});
    $.bdovore = { URL: '/' };
    $.browser = { mobile };
    $.param = (p) => new URLSearchParams(p).toString();
    $.getJSON = (url, params, cb) => {
        calls.push(String(params.ID_TOME));
        const response = similById[String(params.ID_TOME)];
        if (response !== 'FAIL') {
            cb(response);
        }
        return {
            always(fn) {
                fn();
                return this;
            }
        };
    };

    const windowObj = {};
    const contexte = vm.createContext({
        $,
        jQuery: $,
        window: windowObj,
        document: {
            body,
            getElementById: (id) => byId[id] || null,
            createElement: () => createEl(),
            addEventListener: (evt, fn) => { docListeners[evt] = fn; },
            querySelector: (sel) => (sel === '.fancybox-overlay' ? fancyboxOverlay : null)
        }
    });

    vm.runInContext(lire('comment.js'), contexte);
    vm.runInContext(lire('discovery.js'), contexte);

    return {
        api: windowObj.BdoDiscovery,
        addCircle: windowObj.addCircle,
        page,
        body,
        grid,
        stage,
        centerTile,
        expandBtn,
        centerBtn,
        fullscreenBtn,
        fullscreenIcon,
        fullscreenLabel,
        statusEl,
        docListeners,
        setFancyboxOpen: (open) => { fancyboxOverlay = open ? {} : null; },
        calls
    };
}

// 1. Coordonnées spirale : 8 cases distinctes sur l'anneau 1, 16 sur l'anneau 2, 24 sur l'anneau 3.
const check = runDiscovery({});
const coords = new Set(['0,0']);
for (let n = 1; n <= 48; n++) {
    const [r, c] = check.api.spiralPos(n);
    const key = r + ',' + c;
    assert.ok(!coords.has(key), 'position unique en spirale pour n=' + n + ' (' + key + ')');
    coords.add(key);
    const k = check.api.spiralRing(n);
    assert.equal(Math.max(Math.abs(r), Math.abs(c)), k, 'rayon exact pour n=' + n);
}

// 2. Aucun album similaire : bouton désactivé, message clair, aucune erreur.
assert.equal(check.grid.children.length, 0);
assert.equal(check.expandBtn.disabled, true);
assert.ok(check.statusEl.textContent.includes('Aucune suggestion'));

// 3. Déduplication, échappement XSS, couverture par défaut, extension d'anneau (5x5 -> 7x7).
const graph = {};
let nextId = 2;
for (let src = 1; src <= 50; src++) {
    const list = [];
    // Inclut volontairement l'album central (id=1) pour vérifier qu'il n'est jamais dupliqué.
    list.push({ ID_TOME: 1, TITRE_TOME: 'Centre', NOM_SERIE: 'Centre', IMG_COUV: '1.jpg' });
    for (let j = 0; j < 4; j++) {
        const id = nextId++;
        list.push({
            ID_TOME: id,
            TITRE_TOME: id === 2 ? '"><img src=x onerror=alert(1)>' : 'Album ' + id,
            NOM_SERIE: id === 3 ? 'Album 3' : 'Série ' + id,
            IMG_COUV: id === 2 ? null : id + '.jpg'
        });
    }
    graph[String(src)] = list;
}

const env = runDiscovery(graph, 1, false);
assert.equal(env.grid.style.props['--disco-size'], '5', 'grille initiale 5x5');
assert.equal(env.grid.children.length, 24, '24 voisins remplissent les 2 premiers anneaux');
assert.equal(env.centerTile.style.gridRow, '3');
assert.equal(env.centerTile.style.gridColumn, '3');
assert.equal(env.expandBtn.disabled, false, 'extension possible tant que la file n’est pas vide');

const firstTileHtml = env.grid.children[0].innerHTML;
assert.ok(!firstTileHtml.includes('<img src=x'), 'XSS neutralisé dans le titre');
assert.ok(firstTileHtml.includes('/couv/default.png'), 'couverture par défaut utilisée');
assert.ok(firstTileHtml.includes('/Album?id_tome=2'), 'pas de double slash dans le lien Album');
assert.ok(firstTileHtml.includes('/discovery?ID_TOME=2'), 'lien de recentrage présent');
assert.ok(!env.grid.children[1].innerHTML.includes('Album 3 ('), 'série identique au titre non répétée');

// Extension d'un anneau : 5x5 -> 7x7 (48 voisins), centre déplacé en (4,4), aucune explosion DOM.
env.expandBtn.listeners.click();
assert.equal(env.grid.style.props['--disco-size'], '7', 'grille élargie en 7x7');
assert.equal(env.centerTile.style.gridRow, '4');
assert.equal(env.centerTile.style.gridColumn, '4');
assert.equal(env.grid.children.length, 48, '48 voisins remplissent les 3 anneaux');

// Limite haute à 5 cercles (11x11 = 120 voisins max) : le bouton se désactive ensuite.
env.expandBtn.listeners.click(); // 4 cercles (9x9)
assert.equal(env.grid.style.props['--disco-size'], '9');
assert.equal(env.expandBtn.disabled, false);
env.expandBtn.listeners.click(); // 5 cercles (11x11)
assert.equal(env.grid.style.props['--disco-size'], '11', 'plafond à 5 cercles (11x11)');
assert.equal(env.grid.children.length, 120, '120 voisins maximum');
assert.equal(env.expandBtn.disabled, true, 'bouton désactivé au plafond');
assert.ok(env.statusEl.textContent.includes('taille maximale atteinte'));
env.addCircle();
assert.equal(env.grid.style.props['--disco-size'], '11', 'aucune extension au-delà de 5 cercles');

// 4. Échec réseau : ne bloque pas indéfiniment le bouton ni l'état.
const failed = runDiscovery({ '1': 'FAIL' }, 1);
assert.equal(failed.expandBtn.disabled, true);
assert.equal(failed.grid.children.length, 0);

// 5. Mode mobile : lien direct avec mobile=T sans classe fancybox.
const mobileEnv = runDiscovery({ '1': [{ ID_TOME: 42, TITRE_TOME: 'Mob', NOM_SERIE: 'Mob', IMG_COUV: '42.jpg' }] }, 1, true);
assert.ok(mobileEnv.grid.children[0].innerHTML.includes('mobile=T'));
assert.ok(!mobileEnv.grid.children[0].innerHTML.includes('fancybox'));

// 6. Recentrage hors plein écran : scroll horizontal dans la zone + centrage vertical dans la page.
env.centerBtn.listeners.click();
assert.deepEqual({ ...env.centerTile.lastScrollIntoView }, {
    block: 'center',
    inline: 'nearest',
    behavior: 'smooth'
});

// 7. Mode plein écran : bascule CSS + Escape (sans interférer avec Fancybox ouverte).
env.fullscreenBtn.listeners.click();
assert.equal(env.page.classList.contains('is-fullscreen'), true);
assert.equal(env.body.classList.contains('disco-fullscreen-open'), true);
assert.equal(env.fullscreenBtn.attributes['aria-pressed'], 'true');
assert.equal(env.fullscreenLabel.textContent, 'Quitter le plein écran');
assert.equal(env.fullscreenIcon.className, 'fas fa-compress');

env.setFancyboxOpen(true);
env.docListeners.keydown({ key: 'Escape' });
assert.equal(env.page.classList.contains('is-fullscreen'), true, 'Escape ferme Fancybox avant le plein écran');

env.setFancyboxOpen(false);
env.docListeners.keydown({ key: 'Escape' });
assert.equal(env.page.classList.contains('is-fullscreen'), false, 'Escape quitte le plein écran');
assert.equal(env.body.classList.contains('disco-fullscreen-open'), false);
assert.equal(env.fullscreenBtn.attributes['aria-pressed'], 'false');
assert.equal(env.fullscreenLabel.textContent, 'Plein écran');

console.log('Découverte (fresque) : contrôles réussis.');
