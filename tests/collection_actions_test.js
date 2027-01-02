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
$.extend = Object.assign;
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

// Enregistrement groupé de « Mes albums » : vraie fonction de la page, réponses pilotées par le test.
const page = fs.readFileSync(path.join(__dirname, '../mvc/views/views_controllers/macollection/mesetageres.phtml'), 'utf8');
vm.runInContext('var changeEdition = [];\n' + page.slice(page.indexOf('    function addChange'), page.indexOf('    $(document).ready')), contexte);
let affichage = '';
contexte.$ = Object.assign((selecteur) => ({
    is: () => selecteur === '#cb_pret_1',
    val: () => 'A&B + ' + selecteur,
    html: (texte) => { affichage = texte; },
    button: () => {},
}), $, { extend: Object.assign });
const requetes = [];
contexte.$.post = (url, data) => {
    const suites = { done: [], fail: [], always: [] };
    const requete = {};
    for (const nom of Object.keys(suites)) requete[nom] = (f) => { suites[nom].push(f); return requete; };
    requetes.push({ url, data, repondre: (nom, valeur) => [...suites[nom], ...suites.always].forEach((f) => f(valeur)) });
    return requete;
};
function enregistrer(...editions) {
    requetes.length = 0;
    alertes.length = 0;
    contexte.changeEdition = editions;
    contexte.saveCollection();
}
const enAttente = () => Array.from(contexte.changeEdition);

enregistrer(1, 2);
assert.equal(requetes.length, 2);
assert.equal(requetes[0].url, '/macollection/majcollection', 'aucune donnée dans l’adresse');
assert.equal(requetes[0].data.csrf_token, 'jeton');
assert.equal(requetes[0].data.api_version, 2);
assert.equal(requetes[0].data.id_edition, 1);
assert.equal(requetes[0].data.flg_pret, 'O');
assert.equal(requetes[0].data.flg_lu, 'N');
for (const [champ, id] of Object.entries({ nom_pret: 'nom_pret', email_pret: 'email_pret', cote: 'prix', date_achat: 'date_achat', comment: 'remarque' })) {
    assert.equal(requetes[0].data[champ], `A&B + #${id}_1`, champ);
}
requetes[0].repondre('done', { error: '' });
assert.ok(!affichage.includes('mises à jour'), 'pas de succès avant la dernière réponse');
requetes[1].repondre('done', { error: '' });
assert.ok(affichage.includes('Données mises à jour !'));
assert.deepEqual([alertes.length, enAttente()], [0, []]);

enregistrer(1, 2, 3);
requetes[0].repondre('done', { error: 'Prix incorrect.' });
requetes[1].repondre('done', { error: '' });
contexte.addChange(4);
requetes[2].repondre('fail', { responseJSON: { error: 'Session expirée. Rechargez la page.' } });
assert.ok(!affichage.includes('mises à jour') && affichage.includes('2 album(s) non enregistré(s)'));
assert.deepEqual(alertes, ['Prix incorrect.'], 'une seule alerte');
assert.deepEqual(enAttente(), [4, 1, 3], 'les albums refusés ou modifiés entre-temps restent à enregistrer');
console.log('Actions de collection OK');
