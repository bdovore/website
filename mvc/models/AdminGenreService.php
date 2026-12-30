<?php

if (!class_exists('Bdo_Db_Line')) require_once dirname(__DIR__, 2) . '/library/Bdo/Db/Line.php';
require_once __DIR__ . '/Genre.php';

/**
 * Référentiel des genres (lot 4 du découpage de Admin.php, issue #54).
 *
 * Regroupe les accès base de données et les règles métier des actions
 * editGenre du contrôleur Admin : création, modification, suppression et
 * consultation d'un genre. Le contrôleur conserve le contrôle d'accès, la
 * réception des paramètres, la garde de mutation (guardAdminMutation), les
 * echo/redirections et le rendu ; le service ne lit aucune superglobale et
 * ne produit aucune sortie.
 *
 * Les dépendances sont injectables par le constructeur (doublures de test) :
 * le vrai modèle est créé quand le paramètre est null. Une seule action du
 * contrôleur appelle le service par requête, comme le modèle unique que
 * loadModel() instanciait dans l'action d'origine.
 */
class AdminGenreService
{
    private $genre;

    public function __construct($genre = null)
    {
        $this->genre = $genre ?: new Genre();
    }

    /**
     * Met à jour un genre existant (act=update) : recharge la ligne puis
     * applique le nouveau libellé et la nouvelle origine.
     * Retourne l'état d'erreur du modèle pour que le contrôleur conserve
     * sa décision de sortie.
     */
    public function update($idGenre, $libelle, $origine)
    {
        $this->genre->set_dataPaste(array('ID_GENRE' => $idGenre));
        $this->genre->load();
        $this->genre->set_dataPaste(array('LIBELLE' => $libelle, 'ORIGINE' => $origine));
        $this->genre->update();
        return array('error' => $this->genre->error);
    }

    /**
     * Supprime un genre (act=delete confirmé) : recharge la ligne puis
     * la supprime.
     */
    public function delete($idGenre)
    {
        $this->genre->set_dataPaste(array('ID_GENRE' => $idGenre));
        $this->genre->load();
        $this->genre->delete();
    }

    /**
     * Insère un nouveau genre (act=append) et retourne son identifiant.
     */
    public function append($libelle, $origine)
    {
        $this->genre->set_dataPaste(array('LIBELLE' => $libelle, 'ORIGINE' => $origine));
        $this->genre->update();
        return $this->genre->ID_GENRE;
    }

    /**
     * Données d'affichage d'un genre (act vide) : ligne du référentiel et
     * nombre de séries rattachées, prêts pour le tableau de variables de vue.
     */
    public function getDisplayData($idGenre)
    {
        $nbSerie = $this->genre->getNbSerieForGenre($idGenre);
        $this->genre->set_dataPaste(array('ID_GENRE' => $idGenre));
        $this->genre->load();
        return array(
            'IDGENRE' => $this->genre->ID_GENRE,
            'GENRE' => stripslashes($this->genre->LIBELLE),
            'ORIGINE' => $this->genre->ORIGINE,
            'NBSERIES' => $nbSerie,
        );
    }

    /**
     * Variables de la vue « nouveau genre » (editGenre, act=new) :
     * formulaire vide, suppression et fusion désactivées.
     */
    public function getNewViewData()
    {
        return array(
            "NBSERIES" => "0",
            "URLDELETE" => "javascript:alert('D&eacute;sactiv&eacute;');",
            "URLFUSION" => "javascript:alert('D&eacute;sactiv&eacute;');",
            "ACTIONNAME" => "Enregistrer",
            "URLACTION" => BDO_URL . "admin/editgenre?act=append",
            "IDGENRE" => "",
            "GENRE" => "",
            "ORIGINE" => ""
        );
    }

    /**
     * Variables complètes de la vue d'édition d'un genre (editGenre, act
     * vide) : données du référentiel puis URL d'action construites sur
     * l'identifiant demandé. Prêt pour set_var().
     */
    public function getEditViewData($idGenre)
    {
        $data = $this->getDisplayData($idGenre);
        return array(
            "IDGENRE" => $data['IDGENRE'],
            "GENRE" => $data['GENRE'],
            "ORIGINE" => $data['ORIGINE'],
            "NBSERIES" => $data['NBSERIES'],
            "URLDELETE" => BDO_URL . "admin/editgenre?act=delete&genre_id=" . $idGenre,
            "URLFUSION" => BDO_URL . "admin/mergegenre?source_id=" . $idGenre,
            "ACTIONNAME" => "Valider les Modifications",
            "URLACTION" => BDO_URL . "admin/editgenre?act=update"
        );
    }

    /**
     * Payload de la confirmation de suppression (editGenre, act=delete non
     * confirmée), passé tel quel à renderAdminConfirmation par le contrôleur.
     */
    public function buildDeleteConfirmation($genreId)
    {
        return array(
            'title' => "Suppression d'un genre",
            'question' => 'Etes-vous s&ucirc;r de vouloir effacer le genre n. ' . $genreId . ' ?',
            'warning' => 'Le genre sera d&eacute;finitivement supprim&eacute; de la base.',
            'fields' => array(
                'conf' => 'ok',
                'genre_id' => $genreId
            ),
            'action' => BDO_URL . "admin/editgenre?act=delete",
            'cancel' => BDO_URL . "admin/editgenre?genre_id=" . $genreId,
            'button' => 'Supprimer'
        );
    }
}
