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
 */
class AdminGenreService
{
    /**
     * Met à jour un genre existant (act=update) : recharge la ligne puis
     * applique le nouveau libellé et la nouvelle origine.
     * Retourne l'état d'erreur du modèle pour que le contrôleur conserve
     * sa décision de sortie.
     */
    public function update($idGenre, $libelle, $origine)
    {
        $genre = new Genre();
        $genre->set_dataPaste(array('ID_GENRE' => $idGenre));
        $genre->load();
        $genre->set_dataPaste(array('LIBELLE' => $libelle, 'ORIGINE' => $origine));
        $genre->update();
        return array('error' => $genre->error);
    }

    /**
     * Supprime un genre (act=delete confirmé) : recharge la ligne puis
     * la supprime.
     */
    public function delete($idGenre)
    {
        $genre = new Genre();
        $genre->set_dataPaste(array('ID_GENRE' => $idGenre));
        $genre->load();
        $genre->delete();
    }

    /**
     * Insère un nouveau genre (act=append) et retourne son identifiant.
     */
    public function append($libelle, $origine)
    {
        $genre = new Genre();
        $genre->set_dataPaste(array('LIBELLE' => $libelle, 'ORIGINE' => $origine));
        $genre->update();
        return $genre->ID_GENRE;
    }

    /**
     * Données d'affichage d'un genre (act vide) : ligne du référentiel et
     * nombre de séries rattachées, prêts pour le tableau de variables de vue.
     */
    public function getDisplayData($idGenre)
    {
        $genre = new Genre();
        $nbSerie = $genre->getNbSerieForGenre($idGenre);
        $genre->set_dataPaste(array('ID_GENRE' => $idGenre));
        $genre->load();
        return array(
            'IDGENRE' => $genre->ID_GENRE,
            'GENRE' => stripslashes($genre->LIBELLE),
            'ORIGINE' => $genre->ORIGINE,
            'NBSERIES' => $nbSerie,
        );
    }
}
