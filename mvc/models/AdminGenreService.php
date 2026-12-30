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
}
