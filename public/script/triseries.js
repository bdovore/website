/* Composant de tri des séries (Mes Séries) : bouton + popover à deux sélecteurs.
 * Le champ caché #tri porte la valeur combinée (critère_sens) soumise avec le formulaire.
 * Sans JS, le champ caché conserve la valeur rendue par PHP (tri inchangé). */
$(document).ready(function() {
    // Options de sens par critère : [valeur, libellé]
    var SENS = {
        'titre':   [['asc', 'A-Z'], ['desc', 'Z-A']],
        'scenar':  [['asc', 'A-Z'], ['desc', 'Z-A']],
        'dessin':  [['asc', 'A-Z'], ['desc', 'Z-A']],
        'editeur': [['asc', 'A-Z'], ['desc', 'Z-A']],
        'date':    [['desc', "Récent d'abord"], ['asc', "Ancien d'abord"]]
    };

    var $btn = $('#btn_tri'), $pop = $('#pop_tri'),
        $critere = $('#tri_critere'), $sens = $('#tri_sens'), $tri = $('#tri');

    function critereCourant() {
        var v = $tri.val(), i = v.lastIndexOf('_');
        return i < 0 ? '' : v.substring(0, i);
    }
    function sensCourant() {
        var v = $tri.val(), i = v.lastIndexOf('_');
        return i < 0 ? '' : v.substring(i + 1);
    }
    // Reconstruit les options de sens pour le critère choisi, en conservant
    // la direction courante si elle existe (asc/desc existent pour tous).
    function majSens(sensSelectionne) {
        var c = $critere.val();
        $sens.empty();
        if (c === '') {
            $sens.prop('disabled', true);
            return;
        }
        $sens.prop('disabled', false);
        $.each(SENS[c] || [], function(i, couple) {
            $sens.append($('<option>').val(couple[0]).text(couple[1]));
        });
        if (sensSelectionne) {
            $sens.val(sensSelectionne);
        }
    }
    function syncHidden() {
        var c = $critere.val();
        $tri.val(c === '' ? '' : c + '_' + $sens.val());
    }

    // Initialisation depuis la valeur courante rendue par PHP
    $critere.val(critereCourant());
    majSens(sensCourant());

    $btn.on('click', function(e) {
        e.stopPropagation();
        $pop.toggle();
    });
    $(document).on('click', function(e) {
        if (!$.contains($('#composant_tri')[0], e.target)) {
            $pop.hide();
        }
    });
    $critere.on('change', function() {
        majSens(sensCourant());
        syncHidden();
        $('#f_collection').submit();
    });
    $sens.on('change', function() {
        syncHidden();
        $('#f_collection').submit();
    });
});
