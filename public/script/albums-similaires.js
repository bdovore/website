// Fiche album : suggestions d'albums proches. La section reste masquée s'il n'y en a pas.
(function ($) {
    var section = document.getElementById('simil');
    if (!section) return;
    var donnees = section.dataset;

    $.getJSON($.bdovore.URL + 'simil/getTopSimil', { ID_TOME: donnees.tome }, function (albums) {
        if (!Array.isArray(albums) || !albums.length) return;

        var html = albums.slice(0, 5).map(function (album) {
            var titre = album.TITRE_TOME || album.NOM_SERIE || '';
            var serie = album.NOM_SERIE && album.NOM_SERIE !== titre ? album.NOM_SERIE : '';
            var lien = $.bdovore.URL + 'Album?' + $.param({
                id_tome: album.ID_TOME, mobile: donnees.mobile, frame: donnees.frame
            });
            var libelle = echapper(titre + (serie ? ' (' + serie + ')' : ''));
            return '<li><a href="' + echapper(lien) + '" title="' + libelle + '">'
                + '<img src="' + echapper(donnees.couvertures + (album.IMG_COUV || 'default.png')) + '" alt="' + libelle + '" loading="lazy">'
                + '</a></li>';
        }).join('');

        $(section).find('ul').html(html);
        section.hidden = false;
    });
})(jQuery);
