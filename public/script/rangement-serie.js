(function ($) {
    $('.series-shelf').each(function () {
        var details = this.querySelector('details');
        var form = this.querySelector('form');
        var input = form.elements.etagere;
        var status = this.querySelector('output');
        var ready = false;
        details.addEventListener('toggle', function () {
            if (!details.open || input.disabled) return;
            if (!ready) {
                $(input).suggestionsExemplaire();
                ready = true;
            }
            status.textContent = '';
            input.focus();
        });

        form.querySelector('[type=button]').onclick = function () {
            form.reset();
            status.textContent = '';
            details.open = false;
            details.querySelector('summary').focus();
        };

        $(form).on('submit', function (event) {
            event.preventDefault();
            if (input.disabled) return;
            var shelf = input.value.trim();
            if (!shelf) {
                status.textContent = 'Indiquez une étagère.';
                input.focus();
                return;
            }
            var data = $(form).serialize();
            $(form).find('input,button').prop('disabled', true);
            status.textContent = 'Rangement en cours…';
            $.post(form.action, data, null, 'json').done(function (result) {
                if (result.error) {
                    status.textContent = result.error;
                    return;
                }
                details.querySelector('summary span').textContent = shelf;
                var warning = details.querySelector('.replaced');
                warning.textContent = warning.dataset.all;
                status.textContent = result.changed === 0 ? 'Déjà sur cette étagère.' :
                    (result.changed === 1 ? '1 exemplaire déplacé.' : result.changed + ' exemplaires déplacés.');
                form.reset();
                details.open = false;
                details.querySelector('summary').focus();
            }).fail(function () {
                status.textContent = 'Rangement impossible. Veuillez réessayer.';
            }).always(function () {
                $(form).find('input,button').prop('disabled', false);
            });
        });
    });
})(jQuery);
