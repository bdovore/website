// Boutons de collection : chaque modification part en POST avec le jeton de la page.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const envois = [];
const alertes = [];
let echec = null;
const noeud = new Proxy(function () {}, { get: (t, k) => (k === Symbol.toPrimitive ? () => '' : () => noeud) });
const $ = () => noeud;
$.fn = {};
$.bdovore = { URL: '/', CSRF: 'jeton' };
$.Deferred = () => {
    const d = { ok: false, resolve: () => { d.ok = true; }, reject: () => {}, promise: () => ({ done: (f) => d.ok && f() }) };
    return d;
};
$.getJSON = (url) => assert.fail('GET inattendu : ' + url);
$.post = (url, data, succes, type) => {
    envois.push({ url, data, type });
    const requete = { done: () => requete, fail: (f) => { if (echec) f(echec, 'error', ''); return requete; } };
    return requete;
};
const contexte = vm.createContext({ $, jQuery: $, document: {}, window: { confirm: () => true, alert: (m) => alertes.push(m) } });
vm.runInContext(fs.readFileSync(path.join(__dirname, '../public/script/collection.js'), 'utf8'), contexte);

const appels = {
    "addSerie(1, 'N')": 'addserie', 'excludeSerie(1)': 'excludeserie', 'includeSerie(1)': 'includeserie',
    "addAlbum(1, 2, 3, false, 'N')": 'majcollection', 'deleteEdition(1, 2, 3, false)': 'deleteAlbum',
    'excludeAlbum(1, 2, 3, false)': 'excludealbum', 'includeAlbum(1, 2, 3, false)': 'includealbum',
};
for (const [appel, action] of Object.entries(appels)) {
    envois.length = 0;
    vm.runInContext(appel, contexte);
    assert.equal(envois.length, 1, appel);
    assert.ok(envois[0].url.startsWith('/macollection/' + action + '?'), appel);
    assert.equal(envois[0].data.csrf_token, 'jeton', appel);
    assert.equal(envois[0].type, 'json', appel);
}
echec = { responseJSON: { error: 'Session expirée. Rechargez la page.' } };
for (const appel of ["addSerie(1, 'N')", "addAlbum(1, 2, 3, false, 'N')", 'deleteEdition(1, 2, 3, false)']) {
    alertes.length = 0;
    vm.runInContext(appel, contexte);
    assert.deepEqual(alertes, [echec.responseJSON.error], appel);
}
console.log('Actions de collection OK');
