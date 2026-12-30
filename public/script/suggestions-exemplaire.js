(function ($) {
    function searchKey(value) {
        return value.trim().toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    }

    // Une lecture par prise de focus. La saisie reste locale et les suggestions
    // ne sont partagées ni entre champs, ni entre deux ouvertures de la fiche.
    $.fn.suggestionsExemplaire = function () {
        return this.each(function () {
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
    };
})(jQuery);
