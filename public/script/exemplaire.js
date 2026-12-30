// La fiche et les boutons de collection partagent la même lecture de l'édition.
(function ($) {
    var form = document.getElementById('info_collection');
    var fields = form.elements;
    var memo = form.querySelector('[aria-controls="copy-memo"]');
    var status = form.querySelector('output');
    var submit = form.querySelector('[type=submit]');
    var future = false;
    var revision = 0;

    var activeHelp = null;

    function closeHelp() {
        if (!activeHelp) return;
        document.getElementById(activeHelp.getAttribute('aria-controls')).hidden = true;
        activeHelp.setAttribute('aria-expanded', 'false');
        activeHelp = null;
    }

    $(form).on('click', '.copy-help', function (event) {
        // Le « i » du tirage ne doit pas déplier le panneau.
        event.preventDefault();
        var wasOpen = activeHelp === this;
        closeHelp();
        if (wasOpen) return;

        activeHelp = this;
        this.setAttribute('aria-expanded', 'true');
        var tip = document.getElementById(this.getAttribute('aria-controls'));
        tip.hidden = false;
        tip.style.left = Math.max(6, Math.min(this.offsetLeft - 12,
            form.clientWidth - tip.offsetWidth - 6)) + 'px';
        tip.style.top = (this.offsetTop + this.offsetHeight + 4) + 'px';
    });
    $(document).on('click focusin', function (event) {
        if (activeHelp && event.target !== activeHelp) closeHelp();
    }).on('keydown', function (event) {
        if (event.which === 27 && activeHelp) {
            event.preventDefault();
            closeHelp();
        }
    });
    $(window).on('resize', closeHelp);
    $(form).on('editionChargee', closeHelp);

    function searchKey(value) {
        return value.trim().toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    }

    // Une lecture par prise de focus. La saisie reste locale et les suggestions
    // ne sont partagées ni entre champs, ni entre deux ouvertures de la fiche.
    $(fields.etagere).add(fields.vendeur).each(function () {
        var input = this;
        var request;
        var $input = $(input).autocomplete({
            minLength: 0,
            delay: 100,
            position: { collision: 'flipfit' },
            source: function (query, respond) {
                if (document.activeElement !== input) return respond([]);
                if (!request) {
                    request = $.getJSON($.bdovore.URL + 'getjson', {
                        data: 'SuggestionsExemplaire',
                        champ: input.name,
                    });
                }
                var key = searchKey(query.term);
                request.done(function (values) {
                    if (!Array.isArray(values)) return respond([]);
                    respond(values.filter(function (value) {
                        return searchKey(value).indexOf(key) !== -1;
                    }).slice(0, 8));
                }).fail(function () { respond([]); });
            },
            focus: function () { return false; },
            select: function (event, ui) {
                $input.val(ui.item.value).trigger('change');
                return false;
            },
        });
        $input.autocomplete('widget').addClass('copy-suggestions');
        $input.on('focus', function () {
            if (!input.value) $input.autocomplete('search', '');
        }).on('blur', function () {
            if (request) request.abort();
            request = null;
        });
    });

    function visible(selector, show) {
        var group = $(form).find(selector).prop('hidden', !show);
        group.find('input,select').prop('disabled', !show);
    }

    function refresh() {
        var paper = !future && !fields.flg_num.checked;
        visible('section,details', !future);
        visible('.physical', paper);
        visible('.borrower', paper && fields.flg_pret.checked);
        visible(
            '.edition label:not(.mark)',
            paper && fields.flg_tirage_limite.checked
        );
        ['flg_tete', 'flg_dedicace', 'flg_a_vendre', 'flg_pret'].forEach(
            function (key) {
                fields[key].disabled = !paper;
                fields[key].parentNode.hidden = !paper;
            }
        );
        $(form)
            .find('.mark input')
            .each(function () {
                $(this).parent().toggleClass('active', this.checked);
            });
        var price = fields.cote.value;
        var purchase = [
            fields.date_achat.value.split('-').reverse().join('/'),
            price && price + ' €',
            fields.vendeur.value,
            fields.flg_cadeau.checked && 'Cadeau',
        ];
        var number = fields.num_exemplaire.value;
        var total = fields.nb_tirage.value;
        var print = fields.flg_tirage_limite.checked
            ? ['Limité', number && 'n° ' + number, total && total + ' ex.']
            : ['Non limité'];
        var summaries = form.querySelectorAll('summary span');
        summaries[0].textContent = purchase.filter(Boolean).join(' · ');
        summaries[1].textContent = print.filter(Boolean).join(' · ');
        memo.setAttribute('aria-expanded', String(!fields.comment.hidden));
        memo.querySelector('span').textContent = !fields.comment.hidden
            ? 'Masquer le mémo privé'
            : fields.comment.value
            ? 'Voir le mémo privé'
            : 'Ajouter un mémo privé';
    }

    $(form).on('editionChargee', function (event, edition, album, added) {
        if (Number(form.dataset.edition) !== Number(edition)) return;
        revision++;
        form.hidden = !album;
        if (!album) return;
        future = album.FLG_ACHAT === 'O';
        $(form)
            .find('[name]')
            .each(function () {
                var value =
                    album[this.name.toUpperCase()] ?? album[this.name] ?? '';
                if (this.type === 'checkbox') this.checked = value === 'O';
                else if (this.type === 'date') this.value = value.slice(0, 10);
                else this.value = value;
            });
        fields.comment.hidden = true;
        $(form).find('details').prop('open', !!added);
        status.textContent = '';
        refresh();
    });
    $(form).on('input change', function () {
        revision++;
        status.textContent = '';
        refresh();
    });
    memo.onclick = function () {
        fields.comment.hidden = !fields.comment.hidden;
        refresh();
        if (!fields.comment.hidden) fields.comment.focus();
    };
    form.addEventListener(
        'invalid',
        function (event) {
            $(event.target).closest('details').prop('open', true);
        },
        true
    );
    form.onsubmit = function (event) {
        event.preventDefault();
        if (submit.disabled) return;
        var data = { id_edition: form.dataset.edition, api_version: 2 };
        $(form)
            .find('[name]:enabled')
            .each(function () {
                data[this.name] =
                    this.type === 'checkbox'
                        ? this.checked
                            ? 'O'
                            : 'N'
                        : this.value;
            });
        var savedRevision = revision;
        submit.disabled = true;
        status.textContent = 'Enregistrement…';
        $.post($.bdovore.URL + 'macollection/majcollection', data, null, 'json')
            .done(function (result) {
                if (savedRevision !== revision) return;
                status.textContent =
                    result.error === ''
                        ? 'Modifications enregistrées.'
                        : result.error || 'Enregistrement impossible.';
            })
            .fail(function () {
                if (savedRevision !== revision) return;
                status.textContent = 'Enregistrement impossible. Réessayez.';
            })
            .always(function () {
                submit.disabled = false;
            });
    };
})(jQuery);
