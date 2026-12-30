<?php

if (!class_exists('Bdo_Db_Line')) require_once dirname(__DIR__, 2) . '/library/Bdo/Db/Line.php';
require_once __DIR__ . '/Serie.php';
require_once __DIR__ . '/Tome.php';
require_once __DIR__ . '/Auteur.php';
require_once __DIR__ . '/Groupeserie.php';

/**
 * Logique métier des écrans d'administration des séries (issue #54, lot 2) :
 * ajout rapide en iframe, édition d'une série (update / append / delete) et
 * propagation du drapeau « sans ISBN/EAN » aux éditions de la série.
 *
 * Le service ne lit jamais les entrées HTTP (Bdo_Input, $_GET, $_POST,
 * $_FILES, $_SESSION) : le contrôleur lui passe des scalaires ou tableaux.
 * Il ne fait ni echo, ni die/exit, ni rendu de vue : il retourne des données
 * structurées et le contrôleur se charge des echo, redirections, codes HTTP,
 * gardes de mutation et set_var/render. Les méthodes getXxxViewData()
 * assemblent les tableaux de variables de vue que le contrôleur passe à
 * set_var(), à clés strictement identiques à celles d'avant extraction.
 */
class AdminSerieService
{
    private $serie;
    private $tome;
    private $auteur;
    private $groupeserie;

    /**
     * Modèles injectables (couture de test, pattern AdminUserService) : un
     * modèle non fourni (null) est remplacé par le vrai modèle à sa première
     * utilisation, jamais avant — un chemin de code qui ne touche pas à un
     * modèle ne l'instancie pas.
     */
    public function __construct ($serie = null, $tome = null, $groupeserie = null, $auteur = null)
    {
        $this->serie = $serie;
        $this->tome = $tome;
        $this->groupeserie = $groupeserie;
        $this->auteur = $auteur;
    }

    private function serieModel ()
    {
        if (!$this->serie) $this->serie = new Serie();
        return $this->serie;
    }

    private function tomeModel ()
    {
        if (!$this->tome) $this->tome = new Tome();
        return $this->tome;
    }

    private function groupeserieModel ()
    {
        if (!$this->groupeserie) $this->groupeserie = new Groupeserie();
        return $this->groupeserie;
    }

    private function auteurModel ()
    {
        if (!$this->auteur) $this->auteur = new Auteur();
        return $this->auteur;
    }

    /**
     * Ajout rapide d'une série (iframe) : TRI calculé sur le nom nettoyé de
     * son article, insertion en base. Retourne l'identifiant créé et le TRI.
     */
    public function quickAddSerie ($nom, $genreId)
    {
        $tri = substr(trim(clean_article($nom)), 0, 3);
        $serie = $this->serieModel();
        $serie->set_dataPaste(array(
            "NOM" => $nom,
            "ID_GENRE" => $genreId,
            "NOTE" => "0",
            "FLG_FINI" => "1",
            "TRI" => $tri
        ));
        $serie->update();
        return array('id_serie' => $serie->ID_SERIE, 'tri' => $tri);
    }

    /**
     * Impact du réglage « sans ISBN/EAN » sur une série : drapeau actuel,
     * nombre d'albums et d'éditions concernés. False si la série est absente.
     */
    public function getSansIsbnEanImpact ($serieId)
    {
        return $this->serieModel()->getSansIsbnEanImpact($serieId);
    }

    /**
     * Règle métier : la propagation aux éditions (et donc l'écran de
     * confirmation) n'a lieu que si l'on active le drapeau alors qu'il ne
     * l'était pas déjà sur la série.
     */
    public function shouldApplySansIsbnEanToEditions ($sansIsbnEan, $impact)
    {
        return $sansIsbnEan && intval($impact->FLAG_SANS_ISBN_EAN) !== 1;
    }

    /**
     * Données de l'écran de confirmation « série sans EAN / ISBN » :
     * textes, lignes d'impact calculées et URLs d'action/annulation.
     * Les champs cachés ($fields) sont fournis par le contrôleur, qui a lu
     * et validé les paramètres POST.
     */
    public function buildSansIsbnEanConfirmation ($act, $serieId, $impact, $fields)
    {
        return array(
            'title' => 'Série sans EAN / ISBN',
            'question' => 'Confirmer le réglage « Sans ean / isbn » pour cette série ?',
            'warning' => 'Attention, tous les albums de cette série seront tagués « sans ean / isbn ».',
            'details' => array(
                ($impact ? intval($impact->NB_ALBUMS) : 0) . ' album(s), soit ' . ($impact ? intval($impact->NB_EDITIONS) : 0) . ' édition(s) concernée(s).',
                'Toutes les éditions seront marquées, y compris les éditions en attente. Les ISBN/EAN déjà saisis seront conservés.',
                'La case sera précochée pour les prochaines éditions ajoutées dans cette série.'
            ),
            'fields' => $fields,
            'action' => BDO_URL . 'admin/editserie?act=' . $act,
            'cancel' => BDO_URL . 'admin/editserie?' . ($serieId ? 'serie_id=' . $serieId : 'act=new'),
            'button' => 'Confirmer et enregistrer'
        );
    }

    /**
     * Mise à jour d'une série existante : enregistrement de la fiche, puis
     * réglage « sans ISBN/EAN » (propagé aux éditions si confirmé), genre
     * reporté sur les albums et liens entre séries recréés.
     *
     * $input attend les valeurs brutes lues par le contrôleur :
     * id_serie (entier), id_serie_raw, nom, id_genre (brut), id_genre_int
     * (entier), flg_fini, nb_tome, tri, histoire, sans_isbn_ean (bool),
     * apply_to_editions (bool), series_liees (tableau brut).
     *
     * Retourne array('error' => ...) : tant que l'erreur de la fiche est
     * renseignée, aucune des opérations suivantes n'est exécutée.
     */
    public function updateSerie ($input)
    {
        $serie = $this->serieModel();
        $serie->set_dataPaste(array(
            "ID_SERIE" => $input['id_serie_raw'],
            "NOM" => $input['nom'],
            "ID_GENRE" => $input['id_genre'],
            "FLG_FINI" => $input['flg_fini'],
            "NB_TOME" => $input['nb_tome'],
            "TRI" => $input['tri'],
            "HISTOIRE" => $input['histoire']
        ));
        $serie->update();
        if (issetNotEmpty($serie->error)) {
            return array('error' => $serie->error);
        }
        $serie->setSansIsbnEan($input['id_serie'], $input['sans_isbn_ean'], $input['apply_to_editions']);
        $this->tomeModel()->updateGenreForSerie($input['id_serie'], $input['id_genre_int']);

        // mise à jour des liens entre séries
        $groupeserie = $this->groupeserieModel();
        $groupeserie->deleteLiens($input['id_serie_raw']);
        $listSerieLiee = $input['series_liees'];
        if (count($listSerieLiee) > 0) {
            $groupeserie->addLiens($input['id_serie_raw'], $listSerieLiee);
        }
        return array('error' => $serie->error);
    }

    /**
     * Insertion d'une nouvelle série : TRI calculé sur le nom nettoyé de son
     * article si aucun TRI n'est saisi, puis réglage « sans ISBN/EAN » sur la
     * série créée (sans propagation aux éditions, qui n'existent pas encore).
     * Retourne l'identifiant de la série créée.
     */
    public function appendSerie ($input)
    {
        if ($input['tri'] == '') {
            $tri = substr(trim(clean_article(stripslashes($input['nom']))), 0, 3);
        } else {
            $tri = $input['tri'];
        }
        $serie = $this->serieModel();
        $serie->set_dataPaste(array(
            "NOM" => $input['nom'],
            "ID_GENRE" => $input['id_genre'],
            "FLG_FINI" => $input['flg_fini'],
            "NB_TOME" => $input['nb_tome'],
            "TRI" => $tri,
            "HISTOIRE" => $input['histoire']
        ));
        $serie->update();
        $lid = $serie->ID_SERIE;
        $serie->setSansIsbnEan($lid, $input['sans_isbn_ean']);
        return array('id_serie' => $lid);
    }

    /**
     * Suppression d'une série : refusée tant qu'elle contient des albums.
     * Retourne le nombre d'albums bloquants, si la suppression a eu lieu et
     * l'erreur éventuelle du modèle.
     */
    public function deleteSerie ($idserie)
    {
        $idserie = intval($idserie);
        $tome = $this->tomeModel();
        $tome->load("c", " WHERE bd_tome.id_serie = " . $idserie);
        $nb_tome = $tome->dbSelect->nbLineResult;
        if ($nb_tome > 0) {
            return array('nb_albums' => $nb_tome, 'deleted' => false, 'error' => '');
        }
        $serie = $this->serieModel();
        $serie->set_dataPaste(array("ID_SERIE" => $idserie));
        $serie->delete();
        return array('nb_albums' => 0, 'deleted' => true, 'error' => $serie->error);
    }

    /**
     * Données d'affichage de la fiche série : albums de la série, auteurs
     * contributeurs, fiche série chargée et séries liées.
     */
    public function getSeriePageData ($serie_id)
    {
        // Selectionne les albums présents dans la série
        $tome = $this->tomeModel();
        $dbs_tome = $tome->load("c", " WHERE bd_tome.ID_SERIE=" . $serie_id);
        $nb_tome = $tome->dbSelect->nbLineResult;

        // Selectionne les auteurs ayant travaillé pour la série
        $dbs_auteur = $this->auteurModel()->getAuteurForSerie($serie_id);
        $nb_auteur = count($dbs_auteur);

        //récupère les données dans la base
        $serie = $this->serieModel();
        $serie->set_dataPaste(array("ID_SERIE" => $serie_id));
        $serie->load();

        $listSerieLiee = $this->groupeserieModel()->getSerieLiee($serie->ID_SERIE);

        return array(
            'dbs_tome' => $dbs_tome,
            'nb_tome' => $nb_tome,
            'dbs_auteur' => $dbs_auteur,
            'nb_auteur' => $nb_auteur,
            'serie' => $serie,
            'series_liees' => $listSerieLiee
        );
    }

    /**
     * Choix du statut d'une série (FLG_FINI_SERIE) pour les listes
     * déroulantes des vues « nouvelle série » et « fiche série »
     * (anciennement $opt_status assemblé dans le contrôleur).
     */
    private function statusOptions ()
    {
        return array(
            array(0, 'Finie'),
            array(1, 'En cours'),
            array(2, 'One Shot'),
            array(3, 'Interrompue/Abandonn&eacute;e')
        );
    }

    /**
     * Variables de vue de l'ajout rapide d'une série (addSerie) : script de
     * fermeture de la fancybox après une insertion, URL du formulaire pour
     * l'affichage, tableau vide pour toute autre action.
     */
    public function getAddSerieViewData ($act)
    {
        if ($act == "insert") {
            return array(
                "script" => "parent.$.fancybox.close();"
            );
        }
        if ($act == "") {
            return array(
                "URLACTION" => BDO_URL . "admin/addserie?act=insert"
            );
        }
        return array();
    }

    /**
     * Variables de vue du formulaire de création d'une série (editSerie,
     * act=new) : fiche vide, statut « En cours » présélectionné et liens
     * factices tant que la série n'est pas enregistrée.
     */
    public function getNewSerieViewData ()
    {
        return array(
            "NBALBUMS" => "0",
            "NBAUTEURS" => "0",
            "NBNOTES" => "0",
            "NBCOMMENTS" => "0",
            "STYLE_NOTATION" => "",
            "OPTSTATUS" => GetOptionValue($this->statusOptions(), 1),
            "URLDELETE" => "javascript:alert('Déeactue;sactiv&eactue;');",
            "ACTIONNAME" => "Enregistrer",
            "CHKFLAG_SANS_ISBN_EAN" => "",
            "URLEDITGENRE" => "javascript:alert('Veuillez d\'abord enregistrer vos modifications');",
            "URLACTION" => BDO_URL . "admin/editserie?act=append",
            "IDSERIE" => "",
            "SERIE" => "",
            "TRI" => "",
            "IDGENRE" => "",
            "GENRE" => "",
            "NOTE" => "",
            "WARNING_NOTE" => "",
            "HISTOIRE_SERIE" => "",
            "NBTOME" => "",
            "URLMASSDETAIL" => "javascript:alert('Déeactue;sactiv&eactue;');",
            "URLMASSUPDATE" => "javascript:alert('Déeactue;sactiv&eactue;');",
            "URLMASSRENAME" => "javascript:alert('Déeactue;sactiv&eactue;');",
            "URLMASSCOUV" => "javascript:alert('Déeactue;sactiv&eactue;');",
            "URLAJOUTALB" => "javascript:alert('Veuillez d\'abord enregistrer vos modifications');",
            "dbs_serie_liee" => array()
        );
    }

    /**
     * Variables de vue de la fiche série (editSerie, act vide) : données de
     * getSeriePageData() mises en forme pour le template (message de
     * notification des notes/commentaires, URLs d'action, statut courant).
     */
    public function getEditSerieViewData ($serie_id)
    {
        $data = $this->getSeriePageData($serie_id);
        $serie = $data['serie'];
        $dbs_tome = $data['dbs_tome'];
        $dbs_auteur = $data['dbs_auteur'];
        $nb_auteur = $data['nb_auteur'];
        $listSerieLiee = $data['series_liees'];

        //affichage du message de notification de note/commentaire de membre sur la serie
        $warning_note = "";
        if (intval($serie->NB_NOTE_SERIE) === 0) {
            $warning_note = '<div>Aucun membre n\'a not&eacute;/comment&eacute; la s&eacute;rie.</div>';
        } else {
            $warning_note = '<div class="b">Des membres ont not&eacute;/comment&eacute; la s&eacute;rie.</div>';
        }
        return array(
            "IDSERIE" => $serie->ID_SERIE,
            "SERIE" => stripslashes($serie->NOM_SERIE),
            "TRI" => $serie->TRI_SERIE,
            "IDGENRE" => $serie->ID_GENRE,
            "GENRE" => $serie->NOM_GENRE,
            "NOTE" => $serie->NB_NOTE_SERIE,
            "WARNING_NOTE" => $warning_note,
            "HISTOIRE_SERIE" => $serie->HISTOIRE_SERIE,
            "OPTSTATUS" => GetOptionValue($this->statusOptions(), $serie->FLG_FINI_SERIE),
            "NBTOME" => $serie->NB_TOME_FINAL,
            "NBALBUMS" => $serie->NB_ALBUM,
            "NBAUTEURS" => $nb_auteur,
            "URLDELETE" => BDO_URL . "admin/editserie?act=delete&idserie=" . $serie->ID_SERIE,
            "ACTIONNAME" => "Valider les Modifications",
            "CHKFLAG_SANS_ISBN_EAN" => ($serie->FLAG_SANS_ISBN_EAN == 1 ? 'checked' : ''),
            "URLEDITGENRE" => BDO_URL . "admin/editgenre?genre_id=" . $serie->ID_GENRE,
            "URLMASSDETAIL" => BDO_URL . "admin/mudetail?serie=" . $serie->ID_SERIE,
            "URLMASSUPDATE" => BDO_URL . "admin/muserie?serie=" . $serie->ID_SERIE,
            "URLMASSRENAME" => BDO_URL . "admin/murenameserie?serie=" . $serie->ID_SERIE,
            "URLMASSCOUV" => BDO_URL . "admin/mucouvserie?serie=" . $serie->ID_SERIE,
            "URLAJOUTALB" => BDO_URL . "admin/editalbum?act=newfserie&id_serie=" . $serie->ID_SERIE,
            "URLACTION" => BDO_URL . "admin/editserie?act=update",
            "dbs_tome" => $dbs_tome,
            "dbs_auteur" => $dbs_auteur,
            "dbs_serie_liee" => $listSerieLiee
        );
    }

    /**
     * Payload de l'écran de confirmation de suppression d'une série
     * (editSerie, act=delete sans confirmation), prêt pour
     * renderAdminConfirmation().
     */
    public function getDeleteSerieConfirmationViewData ($idserie)
    {
        return array(
            'title' => "Suppression d'une s&eacute;rie",
            'question' => 'Etes-vous sur de vouloir effacer la s&eacute;rie n. ' . $idserie . ' ?',
            'warning' => 'La s&eacute;rie sera d&eacute;finitivement supprim&eacute;e de la base. La suppression est refus&eacute;e si la s&eacute;rie contient encore des albums.',
            'fields' => array(
                'conf' => 'ok',
                'idserie' => $idserie
            ),
            'action' => BDO_URL . "admin/editserie?act=delete",
            'cancel' => BDO_URL . "admin/editserie?serie_id=" . $idserie,
            'button' => 'Supprimer'
        );
    }

    /**
     * Champs cachés de l'écran de confirmation « série sans EAN / ISBN » :
     * jeton de confirmation et drapeau, puis les valeurs de la fiche dans
     * l'ordre où le contrôleur les a lues et validées ($post), puis les
     * liens entre séries aplatis en idSerie[index] (entiers).
     */
    public function buildSansIsbnEanFields ($post, $linkedSeries)
    {
        $fields = array('confirm_sans_isbn_ean' => 'ok', 'FLAG_SANS_ISBN_EAN' => '1');
        foreach ($post as $name => $value) {
            $fields[$name] = $value;
        }
        foreach (array_values($linkedSeries) as $index => $id) {
            $fields['idSerie[' . $index . ']'] = intval($id);
        }
        return $fields;
    }
}
