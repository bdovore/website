// Avis chargés en JavaScript : affichés comme du texte.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const ajouts = [];
const attaque = '"\'><img src=x onerror=alert(1)>';
const element = { html: (h) => { if (h !== undefined) ajouts.push(h); return element; }, append: (h) => { ajouts.push(h); return element; }, toggle: () => element, raty: () => element };
const $ = () => element;
$.bdovore = { URL: '/' };
$.each = (liste, fn) => liste.forEach((item, i) => fn(i, item));
$.getJSON = (url, fn) => fn([{ ID_TOME: 1, user_id: 2, USER_ID: 2, NOTE: 8, DTE_POST: '', username: attaque, USERNAME: attaque, COMMENT: 'Bien\n' + attaque, comment: 'Bien\n' + attaque }]);

const contexte = vm.createContext({ $ });
vm.runInContext(fs.readFileSync(path.join(__dirname, '../public/script/comment.js'), 'utf8'), contexte);
contexte.getComment(1, 1);
contexte.getCommentToReview(2, 1);

const html = ajouts.join('');
assert.ok(!html.includes('<img src=x'), 'aucune balise de membre');
assert.equal(html.split('&lt;img src=x').length - 1, 4, 'pseudos et textes affichés');
assert.equal(html.split('Bien<br />').length - 1, 2, 'retours à la ligne conservés');
assert.equal(contexte.echapper('a & b &eacute;'), 'a &amp; b &eacute;');
console.log('Avis en JavaScript : contrôles réussis.');
