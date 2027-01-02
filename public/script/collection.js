/*
 * @author  Tom
 * Fonctions pour ajout, suppression, modifications des albums dans la collection
 * Principe : appel par ajax pour toutes les infos persos
 * Retours : code erreur si pb, vide sinon
 *
 * Seul le user connecté peut modifier les infos dans la collection
 *
 * Avis aux hackers en herbe ou chevronnés : suis preneur d'un coup de main pour la partie sécurité, j'y connais rien...
 */

var bdovoreModal = (function($) {
  var defaultErrorMessage = "Une erreur est survenue. Veuillez contacter l'administrateur du site.";

  function normalizeOptions(options, defaultTitle) {
    if (typeof options === "string") {
      options = { message: options };
    }
    options = options || {};
    return {
      title: options.title || defaultTitle,
      message: options.message || "",
      confirmText: options.confirmText || "Valider",
      cancelText: options.cancelText || "Annuler",
      buttonText: options.buttonText || "OK"
    };
  }

  function hasDialog() {
    return $ && $.fn && $.fn.dialog;
  }

  function closeDialog($dialog) {
    $dialog.dialog("close");
  }

  function openDialog(options, buttons, closeCallback) {
    var $dialog = $("<div class=\"bdovore-modal-message\"></div>")
      .append($("<p></p>").text(options.message))
      .appendTo("body");

    $dialog.dialog({
      modal: true,
      resizable: false,
      draggable: false,
      title: options.title,
      width: Math.min($(window).width() - 30, 430),
      dialogClass: "bdovore-modal",
      buttons: buttons,
      close: function() {
        if (closeCallback) {
          closeCallback();
        }
        $dialog.dialog("destroy").remove();
      }
    });
  }

  function confirm(options) {
    var def = $.Deferred();
    var settings = normalizeOptions(options, "Confirmation");

    if (!hasDialog()) {
      if (window.confirm(settings.message)) {
        def.resolve();
      } else {
        def.reject();
      }
      return def.promise();
    }

    var answered = false;
    var buttons = {};
    buttons[settings.cancelText] = function() {
      answered = true;
      def.reject();
      closeDialog($(this));
    };
    buttons[settings.confirmText] = function() {
      answered = true;
      def.resolve();
      closeDialog($(this));
    };

    openDialog(settings, buttons, function() {
      if (!answered) {
        def.reject();
      }
    });

    return def.promise();
  }

  function alert(options) {
    var def = $.Deferred();
    var settings = normalizeOptions(options, "Erreur");

    if (!hasDialog()) {
      window.alert(settings.message);
      def.resolve();
      return def.promise();
    }

    var resolved = false;
    var buttons = {};
    buttons[settings.buttonText] = function() {
      resolved = true;
      def.resolve();
      closeDialog($(this));
    };

    openDialog(settings, buttons, function() {
      if (!resolved) {
        def.resolve();
      }
    });

    return def.promise();
  }

  return {
    alert: alert,
    confirm: confirm,
    defaultErrorMessage: defaultErrorMessage
  };
})(jQuery);

// Modification de la collection : envoyée en POST, avec le jeton de la page
function modifierCollection(url, succes, donnees) {
  return $.post(url, $.extend({ csrf_token: $.bdovore.CSRF }, donnees), succes, "json");
}

function messageErreurCollection(xhr) {
  return (xhr.responseJSON && xhr.responseJSON.error) || bdovoreModal.defaultErrorMessage;
}

function erreurCollection(xhr) {
  bdovoreModal.alert(messageErreurCollection(xhr));
}

// Enregistre plusieurs albums. Une fois toutes les réponses reçues, appelle
// fini(éditions refusées, première erreur). Les erreurs métier arrivent en HTTP 200.
function modifierAlbums(albums, fini) {
  var attendues = albums.length, refuses = [], erreur = "";
  function refuser(album, message) {
    refuses.push(album.id_edition);
    erreur = erreur || message;
  }
  if (!attendues) {
    fini(refuses, erreur);
  }
  albums.forEach(function(album) {
    modifierCollection($.bdovore.URL + "macollection/majcollection", null, $.extend({ api_version: 2 }, album))
      .done(function(data) {
        if (!data || data.error !== "") {
          refuser(album, (data && data.error) || bdovoreModal.defaultErrorMessage);
        }
      })
      .fail(function(xhr) {
        refuser(album, messageErreurCollection(xhr));
      })
      .always(function() {
        attendues--;
        if (!attendues) {
          fini(refuses, erreur);
        }
      });
  });
}

function addSerie(id_serie, flg_achat) {
  bdovoreModal.confirm({
    message: "Toutes les éditions par défaut de la série seront ajoutées à votre collection. Etes vous sûr ?"
  }).done(function() {
      $("#addSerie" + id_serie).html("<img src='" + $.bdovore.URL + "script/ajax-loader.gif'>");
       var url = $.bdovore.URL + "macollection/addserie?api_version=2&id_serie=" + id_serie  + "&flg_achat=" + flg_achat;
       modifierCollection(url, function(data) {
         if (data.error == "") {
             bdovoreModal.alert({
               title: "Collection mise à jour",
               message: "Tous les albums de la série ont été ajoutés :)"
             }).done(function() {
               window.location.reload();
             });
         }
         else {
             bdovoreModal.alert(bdovoreModal.defaultErrorMessage);
         }
       }).fail(erreurCollection);
  });
}

function excludeSerie(id_serie) {
  bdovoreModal.confirm({
    message: "Cette série sera considérée comme complète."
  }).done(function() {
    $("#inExSerie" + id_serie).html("<img src='" + $.bdovore.URL + "script/ajax-loader.gif'>");
    var url = $.bdovore.URL + "macollection/excludeserie?id_serie=" + id_serie;
    modifierCollection(url)
      .done(function(data) {
          href   = 'javascript:includeSerie(' + id_serie + ')';
          tittle = 'Annuler l\'exclusion de cette série';
          html   = 'Annuler l\'exclusion de la série';
          $("#inExSerie" + id_serie).attr('href',href);
          $("#inExSerie" + id_serie).attr('tittle',tittle);
          $("#inExSerie" + id_serie).html(html);
      })
      .fail(erreurCollection);
  });
}

function includeSerie(id_serie) {
  bdovoreModal.confirm({
    message: "Cette série ne sera plus exclue des séries incomplètes."
  }).done(function() {
    $("#inExSerie" + id_serie).html("<img src='" + $.bdovore.URL + "script/ajax-loader.gif'>");
    var url = $.bdovore.URL + "macollection/includeserie?id_serie=" + id_serie;
    modifierCollection(url)
      .done(function(data) {
          href   = 'javascript:excludeSerie(' + id_serie + ')'; 
          tittle = 'Exclure la série des séries à compléter';
          html   = 'Exclure des albums à compléter';
          $("#inExSerie" + id_serie).attr('href',href);
          $("#inExSerie" + id_serie).attr('tittle',tittle);
          $("#inExSerie" + id_serie).html(html);
      })
      .fail(erreurCollection);
  });
}

// Boutons "Acheter" et "Futur achat" sur un album
function addAlbum(id_serie, id_tome, id_edition, exclu, flg_achat) {
  $("#addAlbum" + id_edition).add(collectionNodesForTome(id_tome)).html("<img src='" + $.bdovore.URL + "script/ajax-loader.gif'>");
  var url = $.bdovore.URL + "macollection/majcollection?api_version=2&id_edition=" + id_edition + "&id_tome=" + id_tome + "&flg_achat=" + flg_achat;

  modifierCollection(url, function(data) {

      if (data.error == "") {
          getInfoCollectionFromTome(id_serie, id_tome, id_edition, exclu, flg_achat === "N");
      }
      else {
          bdovoreModal.alert(bdovoreModal.defaultErrorMessage);
      }

  }

  ).fail(erreurCollection);
}

// Bouton "Retirer" sur un album
function deleteEdition(id_serie, id_tome, id_edition, exclu) {
  bdovoreModal.confirm({
    message: "Retirer l'édition de votre collection ?"
  }).done(function() {
      $("#addAlbum" + id_edition).add(collectionNodesForTome(id_tome)).html("<img src='" + $.bdovore.URL + "script/ajax-loader.gif'>");
      var url = $.bdovore.URL + "macollection/deleteAlbum?api_version=2&id_edition=" + id_edition;

      modifierCollection(url, function(data) {
          if (data.error == "") {
              $("#addAlbum" + id_edition).add(collectionNodesForTome(id_tome)).html("Album supprimé de votre collection !");
              $("#info_collection").prop("hidden", true);
              getInfoCollectionFromTome(id_serie, id_tome, id_edition, exclu);
          }
          else {
              bdovoreModal.alert(data);
          }
      }).fail(erreurCollection);
  });
}

// Bouton Ignorer sur un album
function excludeAlbum(id_serie, id_tome, id_edition, exclu) {
  bdovoreModal.confirm({
    message: "Cet album sera retiré des albums manquants."
  }).done(function() {
    $("#inExAlbum" + id_tome).html("<img src='" + $.bdovore.URL + "script/ajax-loader.gif'>");
    var url = $.bdovore.URL + "macollection/excludealbum?id_serie=" + id_serie + "&id_tome=" + id_tome;
    modifierCollection(url)
      .done(function(data) {
          getInfoCollectionFromTome(id_serie, id_tome, id_edition, !exclu);
      })
      .fail(erreurCollection);
  });
}

// Bouton "Ne plus ignorer" sur un album
function includeAlbum(id_serie, id_tome, id_edition, exclu) {
  bdovoreModal.confirm({
    message: "Cet album ne sera plus exclus des albums manquants."
  }).done(function() {
    $("#inExAlbum" + id_tome).html("<img src='" + $.bdovore.URL + "script/ajax-loader.gif'>");
    var url = $.bdovore.URL + "macollection/includealbum?id_serie=" + id_serie + "&id_tome=" + id_tome;
    modifierCollection(url)
      .done(function(data) {
          getInfoCollectionFromTome(id_serie, id_tome, id_edition, !exclu);
      })
      .fail(erreurCollection);
  });
}

function collectionNodesForTome(id_tome) {
  return $(".info-collection-lazy[data-id-tome='" + id_tome + "']");
}

function getInfoCollectionFromTome(id_serie, id_tome, id_edition, exclu, nouvelAjout) {
  var $fiches = collectionNodesForTome(id_tome);
  var $cibles = $fiches.length ? $fiches : $("#infoCollection" + id_tome);
  $fiches.addClass("info-collection-loaded");
  $cibles.html("<img src='" + $.bdovore.URL + "script/ajax-loader.gif'>");

  // Une seule lecture par tome pour toutes ses occurrences dans les listes.
  var url = $.bdovore.URL + "getjson?data=Useralbum&" + ($fiches.length
    ? "id_tome=" + id_tome
    : "id_edition=" + id_edition);
  $.getJSON(url, function(data) {
    $cibles.each(function() {
      var $fiche = $(this);
      var edition = $fiches.length ? $fiche.data("id-edition") : id_edition;
      var entree = data.data.filter(function(item) {
        return Number(item.ID_EDITION) === Number(edition);
      })[0] || data.data[0];
      if (entree && entree.ID_EDITION) {
        edition = Number(entree.ID_EDITION);
      }
      if (!$fiches.length) {
        $("#info_collection").trigger("editionChargee", [edition, entree, nouvelAjout]);
      }
      $fiche.html(collectionMarkup(id_serie, id_tome, edition, !!exclu, data.nbAlbumSerie, entree, !$fiches.length));
    });
  });
}

function collectionMarkup(id_serie, id_tome, id_edition, exclu, nbAlbumSerie, entree, ficheDetail) {
  var html;
  var attributId = ficheDetail ? ' id="addAlbum' + id_edition + '"' : '';
  if (!entree) {
    // l'album n'est pas dans la collection
    html = '<div' + attributId + ' style="font-size:0.9em;">'
    if (!exclu) {
      html = html
             +   '<div class="button-simple"><a   '
             +       'href="javascript:addAlbum(' + id_serie + ',' + id_tome + ',' + id_edition + ',' + exclu + ',\'N\')" '
             +       'title="Ajouter cet album dans votre collection">'
             +        '<span class="fas fa-check fa-border button-collection"></span>'
             +        '<span class="for-big-screen">J\'ai</span></a></div>'
             + ' '
             +   '<div class="button-simple"><a   '
             +        'href="javascript:addAlbum(' + id_serie + ',' + id_tome + ',' + id_edition + ',' + exclu + ',\'O\')" '
             +        'title="A acheter prochainement"><span class="far fa-heart fa-border button-collection"></span>'
             +         '<span class="for-big-screen">Je veux</span></a></div>';
      if (nbAlbumSerie > 0) {
        html += ' '
             + '<div class="button-simple"><a '
             + 'href="javascript:excludeAlbum(' + id_serie + ',' + id_tome + ',' + id_edition + ',' + exclu + ')" '
             + 'title="Ignorer cet album"><span class="fas fa-ban fa-border button-collection"></span>'
             + '<span class="for-big-screen">Ignorer</span></a></div>';
      }
    } else {
      html += '<a class="fas fa-ban fa-border button-collection collection-select" '
           + 'href="javascript:includeAlbum(' + id_serie + ',' + id_tome + ',' + id_edition + ',' + exclu + ')" '
           + 'title="Ne plus ignorer cet album"></a>';
    }
    html += '</div>';
  } else {
    // l'album est dans la collection
    // on récupère sa date d'ajout dans la collection
    var dateAjout = entree.DATE_AJOUT.substring(8,10) + "/" +   entree.DATE_AJOUT.substring(5,7) + "/" +  entree.DATE_AJOUT.substring(0,4);
    if (entree.FLG_ACHAT === "O") {
      // C'est un achat futur
      html = '<div' + attributId + ' class="collection-status collection-status-wishlist">'
              + '<span class="collection-status-badge"><span class="far fa-heart" aria-hidden="true"></span>Dans ma wishlist</span>'
              + '<span class="collection-status-date">Depuis le ' + dateAjout + '</span>'
             + ' <div class="button-simple"> <a   '
             + '     onclick="addAlbum(' + id_serie + ',' + id_tome + ',' + id_edition + ',' + exclu + ',\'N\')"'
             + '     title="Ajouter cet album dans votre collection">'
             + '  <span class="fas fa-check fa-border button-collection"></span><span class="for-big-screen">J\'ai</span></a></div>'
              + ' <div class="button-simple">'
             + '  <a title="Retirer cet album de votre wishlist" onclick="deleteEdition(' + id_serie + ',' + id_tome + ',' + id_edition + ',' + exclu + ')">'
             + '   <span class="far fa-trash-alt fa-border button-collection"></span><span class="for-big-screen">Retirer</span></a></div>'
             + '</div>';
    } else {
      // on l'a réellement
      html = '<div' + attributId + ' class="collection-status collection-status-owned">'
              + '<span class="collection-status-badge"><span class="fas fa-check" aria-hidden="true"></span>Dans ma collection</span>'
              + '<span class="collection-status-date">Ajouté le ' + dateAjout + '</span>'
             + '  <a class="far fa-trash-alt fa-border button-collection" '
             + '     title="Retirer l\'édition de ma collection ?"'
             + '     onclick="deleteEdition(' + id_serie + ',' + id_tome + ',' + id_edition + ',' + exclu + ')">'
             + '  </a>'
             + '</div>';
    }
  }
  return html;
}

function getInfoCollectionFromEdition(id_tome, id_edition) {
    /*
     * Appel à getJson pour récupérer les infos de la collection d'un album et crée les infos si besoin
     */
    $("#infoCollection" + id_tome).html("<img src='" + $.bdovore.URL + "script/ajax-loader.gif'>");
    var url = $.bdovore.URL + "getjson?data=Useralbum&id_edition=" + id_edition;
    $.getJSON(url, function(data) {
        if (typeof data.data[0] == 'undefined') {
            // l'album n'est pas dans la collection : on ajoute les boutons
            var madiv = '<div id="addAlbum' + id_edition + '" style="font-size:0.9em;"><a class="ui-button ui-widget ui-state-default ui-corner-all ui-button-text-only" href="javascript:addAlbum(' + id_tome + ', ' + id_edition + ',\'N\')" title="Ajouter cet album dans votre collection">Dans ma collection</a> - <a class="ui-button ui-widget ui-state-default ui-corner-all ui-button-text-only" href="javascript:addAlbum(' + id_tome + ', ' + id_edition + ',\'O\')" title="A acheter prochainement">Futur Achat</a></div>';
            $("#infoCollection" + id_tome).html(madiv);

        }
        else {
            // on récupère la date d'ajout de l'album dans la collection
           var dte = data.data[0].DATE_AJOUT.substring(8,10) + "/" +   data.data[0].DATE_AJOUT.substring(5,7) + "/" +  data.data[0].DATE_AJOUT.substring(0,4);
            if (data.data[0].FLG_ACHAT === "O") {
                $("#infoCollection" + id_tome).html('<div id="addAlbum' + id_edition + '" style="font-size:0.9em;">ajouté à vos futurs achats le ' +dte + '<br><a class="ui-button ui-widget ui-state-default ui-corner-all ui-button-text-only" href="javascript:addAlbum(' + id_tome + ', ' + id_edition + ',\'N\')" title="Ajouter cet album dans votre collection">Dans ma collection</a> - <a class="ui-button ui-widget ui-state-default ui-corner-all ui-button-text-only" title="Retirer l\'édition de ma collection" onclick="deleteEdition(' + id_edition + ')">Retirer</a></div>');
            } else {
                $("#infoCollection" + id_tome).html('<div id="addAlbum' + id_edition + '" style="font-size:0.9em;">ajouté à votre collection le ' + dte + ' - <a class="ui-button ui-widget ui-state-default ui-corner-all ui-button-text-only" title="Retirer l\'édition de ma collection" onclick="deleteEdition(' + id_edition + ')">Retirer</a></div>');
            }
        }

    }

    );
}
function isValidEmailAddress(emailAddress) {
    var pattern = new RegExp(/^((([a-z]|\d|[!#\$%&'\*\+\-\/=\?\^_`{\|}~]|[\u00A0-\uD7FF\uF900-\uFDCF\uFDF0-\uFFEF])+(\.([a-z]|\d|[!#\$%&'\*\+\-\/=\?\^_`{\|}~]|[\u00A0-\uD7FF\uF900-\uFDCF\uFDF0-\uFFEF])+)*)|((\x22)((((\x20|\x09)*(\x0d\x0a))?(\x20|\x09)+)?(([\x01-\x08\x0b\x0c\x0e-\x1f\x7f]|\x21|[\x23-\x5b]|[\x5d-\x7e]|[\u00A0-\uD7FF\uF900-\uFDCF\uFDF0-\uFFEF])|(\\([\x01-\x09\x0b\x0c\x0d-\x7f]|[\u00A0-\uD7FF\uF900-\uFDCF\uFDF0-\uFFEF]))))*(((\x20|\x09)*(\x0d\x0a))?(\x20|\x09)+)?(\x22)))@((([a-z]|\d|[\u00A0-\uD7FF\uF900-\uFDCF\uFDF0-\uFFEF])|(([a-z]|\d|[\u00A0-\uD7FF\uF900-\uFDCF\uFDF0-\uFFEF])([a-z]|\d|-|\.|_|~|[\u00A0-\uD7FF\uF900-\uFDCF\uFDF0-\uFFEF])*([a-z]|\d|[\u00A0-\uD7FF\uF900-\uFDCF\uFDF0-\uFFEF])))\.)+(([a-z]|[\u00A0-\uD7FF\uF900-\uFDCF\uFDF0-\uFFEF])|(([a-z]|[\u00A0-\uD7FF\uF900-\uFDCF\uFDF0-\uFFEF])([a-z]|\d|-|\.|_|~|[\u00A0-\uD7FF\uF900-\uFDCF\uFDF0-\uFFEF])*([a-z]|[\u00A0-\uD7FF\uF900-\uFDCF\uFDF0-\uFFEF])))\.?$/i);
    return pattern.test(emailAddress);
}
;

/* TODO :
 * - fonction getInfoCollection pour générer le formulaire de saisie ;
 * - fonction setInfoCollection pour envoyer mise à jour des infos d'un album de la collection
 *
 */

/*
 * Lazy loading des infos de collection.
 * Les divs .info-collection-lazy portent les paramètres en data-* et ne
 * déclenchent getInfoCollectionFromTome que lorsqu'elles entrent dans le
 * viewport, ce qui évite une salve d'appels AJAX pour tous les albums d'une
 * page de liste.
 */
var lazyInfoCollection = (function($) {
  var SELECTOR = ".info-collection-lazy";
  var observer = null;

  function loadNode(el) {
    var $el = $(el);
    if ($el.hasClass("info-collection-loaded")) return;
    getInfoCollectionFromTome(
      $el.data("id-serie"),
      $el.data("id-tome"),
      $el.data("id-edition"),
      $el.data("exclu") == 1
    );
  }

  function init() {
    var $nodes = $(SELECTOR).not(".info-collection-loaded");
    if (!$nodes.length) return;

    if (!("IntersectionObserver" in window)) {
      // Navigateurs legacy : on charge tout, comme avant.
      $nodes.each(function() { loadNode(this); });
      return;
    }

    if (!observer) {
      observer = new IntersectionObserver(function(entries) {
        for (var i = 0; i < entries.length; i++) {
          if (entries[i].isIntersecting) {
            observer.unobserve(entries[i].target);
            loadNode(entries[i].target);
          }
        }
      }, { rootMargin: "200px 0px" });
    }

    $nodes.each(function() { observer.observe(this); });
  }

  $(init);
  return { init: init };
})(jQuery);
