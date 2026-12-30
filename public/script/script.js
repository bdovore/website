(function() {
    var PICKUP_CATEGORIES = {
        serie: { data: 'Serie', title: 'Rechercher une série', placeholder: 'Nom de la série ou identifiant…', allowEmpty: false },
        genre: { data: 'Genre', title: 'Choisir un genre', placeholder: 'Filtrer les genres par nom ou ID…', allowEmpty: true },
        auteur: { data: 'Auteur', title: 'Rechercher un auteur', placeholder: 'Pseudo de l’auteur ou identifiant…', allowEmpty: false },
        editeur: { data: 'Editeur', title: 'Rechercher un éditeur', placeholder: 'Nom de l’éditeur ou identifiant…', allowEmpty: false },
        collection: { data: 'Collection', title: 'Collections de l’éditeur', placeholder: 'Filtrer les collections par nom ou ID…', allowEmpty: true },
        allcollec: { data: 'Collection', title: 'Rechercher une collection', placeholder: 'Nom de la collection ou identifiant…', allowEmpty: false },
        album: { data: 'Album', title: 'Rechercher un album', placeholder: 'Titre de l’album ou identifiant…', allowEmpty: false }
    };

    var pickupState = null;
    var pickupDialog = null;
    var pickupDebounce = null;
    var pickupSeq = 0;

    function getBaseUrl() {
        if (window.jQuery && window.jQuery.bdovore && window.jQuery.bdovore.URL) {
            return window.jQuery.bdovore.URL;
        }
        return '/';
    }

    function closeAutocomplete(el) {
        if (!el || !window.jQuery) return;
        var $el = window.jQuery(el);
        var ac = $el.data('ui-autocomplete') || $el.data('autocomplete');
        if (!ac) return;
        if (ac.searching) {
            clearTimeout(ac.searching);
            ac.searching = null;
        }
        if (typeof ac.requestIndex === 'number') {
            ac.requestIndex++;
        }
        ac.term = el.value;
        try {
            $el.autocomplete('close');
        } catch (err) {
            // Ignore if widget is not initialized
        }
    }

    function dispatchFieldEvents(el, includeInput) {
        if (!el) return;
        var fireInput = includeInput !== false;
        try {
            if (fireInput) {
                el.dispatchEvent(new Event('input', { bubbles: true }));
            }
            el.dispatchEvent(new Event('change', { bubbles: true }));
        } catch (err) {
            if (window.jQuery) {
                var $el = window.jQuery(el);
                if (fireInput) {
                    $el.trigger('input');
                }
                $el.trigger('change');
            }
        }
    }

    function resolveTargets(formName, elementName) {
        var form = (formName && document.forms && document.forms[formName]) ? document.forms[formName] : null;
        var labelEl = (form && form.elements && form.elements[elementName])
            ? form.elements[elementName]
            : document.getElementById(elementName);
        var idEl = null;
        if (form && form.elements) {
            idEl = form.elements[elementName + 'Id'] || form.elements[elementName + 'ID'] || null;
        }
        if (!idEl) {
            idEl = document.getElementById(elementName + 'Id') || document.getElementById(elementName + 'ID') || null;
        }
        return { labelEl: labelEl, idEl: idEl };
    }

    function applySelection(item) {
        if (!pickupState) return;
        var targets = resolveTargets(pickupState.formName, pickupState.elementName);
        var idValue = String(item.id);
        var labelValue = String(item.label || '');

        if (targets.idEl) {
            targets.idEl.value = idValue;
            dispatchFieldEvents(targets.idEl, true);
        }
        if (targets.labelEl) {
            if (targets.labelEl.tagName === 'SELECT') {
                var found = false;
                for (var i = 0; i < targets.labelEl.options.length; i++) {
                    if (targets.labelEl.options[i].value === idValue) {
                        found = true;
                        break;
                    }
                }
                if (!found) {
                    var opt = document.createElement('option');
                    opt.value = idValue;
                    opt.textContent = labelValue;
                    targets.labelEl.appendChild(opt);
                }
                targets.labelEl.value = idValue;
                dispatchFieldEvents(targets.labelEl, true);
            } else {
                targets.labelEl.value = labelValue;
                closeAutocomplete(targets.labelEl);
                dispatchFieldEvents(targets.labelEl, false);
            }
        }
        if (pickupDialog && pickupDialog.open) {
            pickupDialog.close();
        }
    }

    function renderItems(items, filterText) {
        var list = pickupDialog.querySelector('.bdo-pickup-list');
        var status = pickupDialog.querySelector('.bdo-pickup-status');
        list.textContent = '';

        var filtered = items;
        if (filterText) {
            var needle = filterText.toLowerCase();
            filtered = items.filter(function(item) {
                return String(item.id).toLowerCase().indexOf(needle) !== -1
                    || String(item.label || '').toLowerCase().indexOf(needle) !== -1;
            });
        }

        if (!filtered.length) {
            status.textContent = items.length
                ? 'Aucun élément ne correspond au filtre.'
                : 'Aucun résultat trouvé.';
            return;
        }

        status.textContent = filtered.length + (filtered.length > 1 ? ' résultats' : ' résultat')
            + (filtered.length >= 100 ? ' (limité aux 100 premiers)' : '');

        var frag = document.createDocumentFragment();
        filtered.forEach(function(item) {
            var li = document.createElement('li');
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'bdo-pickup-item';

            var badge = document.createElement('span');
            badge.className = 'bdo-pickup-id';
            badge.textContent = '#' + item.id;

            var label = document.createElement('span');
            label.className = 'bdo-pickup-label';
            label.textContent = item.label || '';

            btn.appendChild(badge);
            btn.appendChild(label);
            btn.addEventListener('click', function() {
                applySelection(item);
            });
            li.appendChild(btn);
            frag.appendChild(li);
        });
        list.appendChild(frag);
    }

    function runPickupQuery(term) {
        if (!pickupState || !pickupDialog) return;
        var cfg = pickupState.config;
        var cleanTerm = String(term || '').trim();
        var list = pickupDialog.querySelector('.bdo-pickup-list');
        var status = pickupDialog.querySelector('.bdo-pickup-status');

        if (cfg.allowEmpty && pickupState.cachedItems !== null) {
            renderItems(pickupState.cachedItems, cleanTerm);
            return;
        }

        if (!cfg.allowEmpty && cleanTerm.length < 2 && !/^\d+$/.test(cleanTerm)) {
            list.textContent = '';
            status.textContent = 'Saisissez au moins 2 caractères (ou un identifiant) pour lancer la recherche.';
            return;
        }

        var url = getBaseUrl() + 'getjson?data=' + encodeURIComponent(cfg.data) + '&pickup=1';
        if (pickupState.category === 'collection' && pickupState.editeurId) {
            url += '&id_editeur=' + encodeURIComponent(pickupState.editeurId);
        }
        if (!cfg.allowEmpty) {
            url += '&term=' + encodeURIComponent(cleanTerm);
        }

        var reqId = ++pickupSeq;
        status.textContent = 'Recherche en cours…';

        fetch(url, { credentials: 'same-origin' })
            .then(function(response) {
                if (!response.ok) {
                    throw new Error('HTTP ' + response.status);
                }
                return response.json();
            })
            .then(function(data) {
                if (reqId !== pickupSeq) return;
                var items = Array.isArray(data) ? data : [];
                if (cfg.allowEmpty) {
                    pickupState.cachedItems = items;
                    renderItems(items, cleanTerm);
                } else {
                    renderItems(items, '');
                }
            })
            .catch(function() {
                if (reqId !== pickupSeq) return;
                list.textContent = '';
                status.textContent = 'Impossible de charger la liste. Réessayez.';
            });
    }

    function ensureDialog() {
        if (pickupDialog && document.body.contains(pickupDialog)) {
            return pickupDialog;
        }

        var dialog = document.createElement('dialog');
        dialog.id = 'bdo-pickup-dialog';
        dialog.className = 'bdo-pickup-dialog';
        dialog.setAttribute('closedby', 'any');
        dialog.setAttribute('aria-labelledby', 'bdo-pickup-title');

        var header = document.createElement('div');
        header.className = 'bdo-pickup-header';

        var title = document.createElement('h1');
        title.id = 'bdo-pickup-title';
        title.className = 'bdo-pickup-title';

        var closeBtn = document.createElement('button');
        closeBtn.type = 'button';
        closeBtn.className = 'bdo-pickup-close';
        closeBtn.setAttribute('aria-label', 'Fermer');
        closeBtn.textContent = '×';
        closeBtn.addEventListener('click', function() {
            dialog.close();
        });

        header.appendChild(title);
        header.appendChild(closeBtn);

        var form = document.createElement('form');
        form.className = 'bdo-pickup-search';

        var input = document.createElement('input');
        input.type = 'search';
        input.className = 'bdo-pickup-input';
        input.autocomplete = 'off';
        input.autofocus = true;

        var submitBtn = document.createElement('button');
        submitBtn.type = 'submit';
        submitBtn.className = 'bdo-pickup-submit';
        submitBtn.textContent = 'Rechercher';

        form.appendChild(input);
        form.appendChild(submitBtn);

        form.addEventListener('submit', function(event) {
            event.preventDefault();
            clearTimeout(pickupDebounce);
            runPickupQuery(input.value);
        });

        input.addEventListener('input', function() {
            clearTimeout(pickupDebounce);
            if (pickupState && pickupState.config.allowEmpty && pickupState.cachedItems !== null) {
                renderItems(pickupState.cachedItems, input.value.trim());
                return;
            }
            pickupDebounce = setTimeout(function() {
                runPickupQuery(input.value);
            }, 220);
        });

        var status = document.createElement('div');
        status.className = 'bdo-pickup-status';
        status.setAttribute('aria-live', 'polite');

        var resultsWrap = document.createElement('div');
        resultsWrap.className = 'bdo-pickup-results';
        var list = document.createElement('ul');
        list.className = 'bdo-pickup-list';
        resultsWrap.appendChild(list);

        dialog.appendChild(header);
        dialog.appendChild(form);
        dialog.appendChild(status);
        dialog.appendChild(resultsWrap);

        // Fallback light-dismiss pour les navigateurs sans support natif de closedby="any" (ex. Safari)
        if (!('closedBy' in HTMLDialogElement.prototype)) {
            var isOutside = function(e) {
                var r = dialog.getBoundingClientRect();
                return e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom;
            };
            var pressedOutside = false;
            dialog.addEventListener('pointerdown', function(e) {
                pressedOutside = isOutside(e);
            });
            dialog.addEventListener('pointerup', function(e) {
                if (pressedOutside && isOutside(e)) {
                    dialog.close();
                }
                pressedOutside = false;
            });
        }

        dialog.addEventListener('close', function() {
            clearTimeout(pickupDebounce);
            dialog.returnValue = '';
        });

        document.body.appendChild(dialog);
        pickupDialog = dialog;
        return dialog;
    }

    window.openPickup = function(myCategory, myText, myForm, myElement, isMandatory, myEditeur) {
        var cfg = PICKUP_CATEGORIES[myCategory];
        if (!cfg) {
            return;
        }
        var editeurId = String(myEditeur == null ? '' : myEditeur).trim();
        if (myCategory === 'collection' && (editeurId === '' || editeurId === '0')) {
            alert("Veuillez saisir l'éditeur en premier");
            return;
        }

        var initialTargets = resolveTargets(myForm, myElement);
        closeAutocomplete(initialTargets.labelEl);

        var dialog = ensureDialog();
        pickupState = {
            category: myCategory,
            config: cfg,
            formName: myForm,
            elementName: myElement,
            editeurId: editeurId,
            cachedItems: null
        };

        var title = dialog.querySelector('.bdo-pickup-title');
        var input = dialog.querySelector('.bdo-pickup-input');
        var list = dialog.querySelector('.bdo-pickup-list');
        var status = dialog.querySelector('.bdo-pickup-status');

        title.textContent = cfg.title;
        input.placeholder = cfg.placeholder;
        // Pour genre et collection (liste complète), on part d'un filtre vide afin d'afficher toute la liste
        var initialText = cfg.allowEmpty ? '' : String(myText == null ? '' : myText).trim();
        input.value = initialText;
        list.textContent = '';
        status.textContent = '';

        if (!dialog.open) {
            dialog.showModal();
        }
        input.focus();
        input.select();
        runPickupQuery(initialText);
    };
})();

function isValidDate(date) {
    return /^(\d{4}\-\d{2}\-\d{2})$/.test(date);
}
