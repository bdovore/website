// Fiche album : section « Vous aimerez peut-être aussi ».
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const lire = (f) => fs.readFileSync(path.join(__dirname, '../public/script', f), 'utf8');

function afficher(albums) {
    const section = { hidden: true, dataset: { tome: '1', mobile: '', frame: 'iframe', couvertures: '/couv/' } };
    let html = '';
    const $ = () => ({ find: () => ({ html: (h) => { html = h; } }) });
    $.bdovore = { URL: '/' };
    $.param = (p) => new URLSearchParams(p).toString();
    $.getJSON = (url, p, fn) => fn(albums);
    const contexte = vm.createContext({ $, jQuery: $, document: { getElementById: () => section } });
    vm.runInContext(lire('comment.js'), contexte);
    vm.runInContext(lire('albums-similaires.js'), contexte);
    return { html, masque: section.hidden, nombre: html.split('<li>').length - 1 };
}

const album = (i) => ({ ID_TOME: i, TITRE_TOME: 'Titre ' + i, NOM_SERIE: 'Série', IMG_COUV: i + '.jpg' });

assert.equal(afficher([]).masque, true, 'masqué sans suggestion');
assert.equal(afficher(null).masque, true, 'masqué sans réponse exploitable');
assert.equal(afficher([album(1)]).nombre, 1, 'une seule suggestion');
assert.equal(afficher([1, 2, 3, 4, 5, 6, 7].map(album)).nombre, 3, 'trois suggestions au plus');

const piege = afficher([{ ID_TOME: 1, TITRE_TOME: '"><img src=x onerror=alert(1)>', NOM_SERIE: null, IMG_COUV: null }]);
assert.equal(piege.masque, false);
assert.ok(!piege.html.includes('<img src=x'), 'titre affiché comme du texte');
assert.ok(piege.html.includes('/couv/default.png'), 'couverture par défaut');
assert.ok(!afficher([{ ...album(1), NOM_SERIE: 'Titre 1' }]).html.includes('Titre 1 ('), 'série identique au titre non répétée');
console.log('Albums similaires : contrôles réussis.');
