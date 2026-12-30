(function ($) {
    var section = document.getElementById('comment');
    var tome = Number(section.dataset.tome);
    var mine = section.querySelector('[data-mine]');

    function showRating(stars, note) {
        stars.hidden = !note;
        if (note) {
            $(stars).raty({ score: note / 2, readOnly: true });
            stars.setAttribute('aria-label', note / 2 + ' sur 5');
        }
    }

    $(section).find('.album-review').each(function () {
        var rating = this.querySelector('.review-stars');
        showRating(rating, Number(rating.dataset.note));
        if (!this.querySelector('.review-social').hidden) {
            getSocialInfo(Number(this.dataset.author), tome);
        }
    });
    if (!mine) return;

    var form = mine.querySelector('form');
    var edit = mine.querySelector('.review-edit');
    var text = mine.querySelector('.review-text');
    var stars = mine.querySelector('.review-stars');
    var social = mine.querySelector('.review-social');
    var field = form.elements.comment;
    var status = mine.querySelector('output');
    var slider = form.querySelector('#commentRaty');
    var saved = { note: Number(stars.dataset.note), text: field.value };
    var score;

    function setScore(value) {
        score = value;
        slider.setAttribute('aria-valuenow', value);
        form.querySelector('.review-score').textContent = value ?
            value.toLocaleString('fr-FR') + ' / 5' : 'Sans note';
    }

    slider.onkeydown = function (event) {
        var choices = {
            ArrowLeft: score - 0.5, ArrowDown: score - 0.5,
            ArrowRight: score + 0.5, ArrowUp: score + 0.5, Home: 0, End: 5
        };
        if (!(event.key in choices)) return;
        event.preventDefault();
        setScore(Math.min(5, Math.max(0, choices[event.key])));
        $(slider).raty('score', score);
    };

    function editing(open) {
        edit.setAttribute('aria-expanded', String(open));
        form.hidden = !open;
        edit.hidden = open;
        text.hidden = social.hidden = open || !saved.text;
        stars.hidden = open || !saved.note;
        status.textContent = '';
        if (open) {
            field.value = saved.text;
            setScore(saved.note / 2);
            $(slider).raty({
                half: true, score: score, cancel: true, cancelHint: 'Retirer ma note',
                cancelOff: $.bdovore.URL + 'jquery/raty/images/cancel-off.png',
                cancelOn: $.bdovore.URL + 'jquery/raty/images/cancel-on.png',
                click: function (value) { setScore(value || 0); }
            });
            field.focus();
        } else {
            edit.focus();
        }
    }

    edit.onclick = function () { editing(true); };
    form.querySelector('.review-cancel').onclick = function () { editing(false); };
    form.onsubmit = function (event) {
        event.preventDefault();
        if (form.inert) return;
        var next = { note: score * 2, text: field.value.trim() };
        if (!next.note && !next.text) {
            status.textContent = 'Choisissez une note ou écrivez un avis.';
            return;
        }
        form.inert = true;
        status.textContent = 'Enregistrement…';
        $.post($.bdovore.URL + 'AlbumComment/writeComment', {
            id_tome: tome, note: next.note, comment: next.text
        }, null, 'json').done(function (errors) {
            if (!Array.isArray(errors) || errors.length) {
                status.textContent = 'Enregistrement impossible. Vérifiez votre avis.';
                return;
            }
            saved = next;
            text.textContent = saved.text;
            showRating(stars, saved.note);
            var date = mine.querySelector('time');
            date.textContent = new Date().toLocaleDateString('fr-FR');
            date.removeAttribute('datetime');
            edit.querySelector('span').textContent = 'Modifier';
            form.querySelector('[type=submit]').textContent = 'Enregistrer les modifications';
            editing(false);
            $(section).find('.reviews-empty').prop('hidden', !!saved.text);
            if (saved.text) getSocialInfo(Number(mine.dataset.author), tome);
            status.textContent = 'Avis enregistré.';
        }).fail(function () {
            status.textContent = 'Enregistrement impossible. Réessayez.';
        }).always(function () {
            form.inert = false;
        });
    };
})(jQuery);
