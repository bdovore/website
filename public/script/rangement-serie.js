(function ($) {
    var dialog = document.getElementById('series-shelf');
    if (!dialog) return;

    var tip = document.getElementById('shelf-tip');
    $('.shelf-help').on('mouseenter focus click', function () {
        var rect = this.getBoundingClientRect();
        tip.hidden = false;
        tip.style.left = Math.max(8, Math.min(rect.left - 15, window.innerWidth - tip.offsetWidth - 8)) + 'px';
        tip.style.top = (rect.bottom + tip.offsetHeight + 10 < window.innerHeight ?
            rect.bottom + 6 : rect.top - tip.offsetHeight - 6) + 'px';
    }).on('mouseleave blur', hideTip);
    function hideTip() { tip.hidden = true; }
    $(window).on('scroll resize', hideTip);
    $(document).on('keydown', function (event) {
        if (event.key === 'Escape') hideTip();
    });

    var form = dialog.querySelector('form');
    var input = form.elements.etagere;
    var status = form.querySelector('output');
    var confirmation = document.getElementById('shelf-confirmation');
    var timer;
    var trigger;
    // Le menu jQuery UI reste dans la fenêtre modale grâce à la classe ui-front.
    $(input).suggestionsExemplaire();

    $('.shelf-open').on('click', function () {
        trigger = this;
        var data = trigger.dataset;
        var total = Number(data.total);
        var assigned = Number(data.assigned);
        var count = total + (total === 1 ? ' album' : ' albums') + ' dans la collection.';
        if (data.shelf) count += ' Étagère actuelle : ' + data.shelf + '.';
        else if (assigned === 1) count += ' Un emplacement sera remplacé.';
        else if (assigned > 1) count += ' ' + assigned + ' emplacements seront remplacés.';
        dialog.querySelector('h3').textContent = data.name;
        dialog.querySelector('p').textContent = count;
        form.elements.id_serie.value = data.id;
        input.value = '';
        confirmation.textContent = status.textContent = '';
        hideTip();
        dialog.showModal();
    });

    // Ne pas fermer la liste au mousedown : le bouton se déplacerait avant le clic.
    $(form).find('button').on('mousedown', function (event) {
        if (document.activeElement === input) event.preventDefault();
    });
    form.querySelector('[type=button]').onclick = function () { dialog.close(); };
    dialog.addEventListener('cancel', function (event) {
        if (input.disabled) event.preventDefault();
    });
    dialog.addEventListener('close', function () {
        $(input).autocomplete('close');
    });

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
            trigger.dataset.shelf = shelf;
            trigger.dataset.assigned = trigger.dataset.total;
            dialog.close();
            confirmation.textContent = result.changed === 0 ? 'Déjà sur cette étagère.' :
                (result.changed === 1 ? '1 album déplacé' : result.changed + ' albums déplacés') + ' sur « ' + shelf + ' ».';
            clearTimeout(timer);
            timer = setTimeout(function () { confirmation.textContent = ''; }, 4500);
        }).fail(function () {
            status.textContent = 'Rangement impossible. Veuillez réessayer.';
        }).always(function () {
            $(form).find('input,button').prop('disabled', false);
        });
    });
})(jQuery);
