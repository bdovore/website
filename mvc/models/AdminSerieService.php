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
 * gardes de mutation et set_var/render.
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
}
