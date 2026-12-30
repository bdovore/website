<?php

if (!class_exists('Bdo_Db_Line')) require_once dirname(__DIR__, 2) . '/library/Bdo/Db/Line.php';
require_once __DIR__ . '/Collection.php';
require_once __DIR__ . '/Editeur.php';

/**
 * Référentiel des collections (lot 4 du découpage de Admin.php, issue #54).
 *
 * Regroupe les accès base de données et les règles métier de l'action
 * editCollection du contrôleur Admin : création, modification, suppression
 * et consultation d'une collection.
 *
 * Le contrôleur conserve le contrôle d'accès, la réception des paramètres,
 * la garde de mutation (guardAdminMutation), les echo/redirections et le
 * rendu ; le service ne lit aucune superglobale et ne produit aucune sortie.
 */
class AdminCollectionService
{
    /**
     * Met à jour une collection existante (act=update).
     * Retourne l'état d'erreur du modèle.
     */
    public function update($idCollection, $nom, $idEditeur)
    {
        $collection = new Collection();
        $collection->set_dataPaste(array(
            'NOM' => $nom,
            'ID_EDITEUR' => $idEditeur,
            'ID_COLLECTION' => $idCollection
        ));
        $collection->update();
        return array('error' => $collection->error);
    }

    /**
     * Supprime une collection (act=delete confirmé).
     */
    public function delete($idCollection)
    {
        $collection = new Collection();
        $collection->set_dataPaste(array('ID_COLLECTION' => $idCollection));
        $collection->delete();
    }

    /**
     * Insère une nouvelle collection (act=append) et retourne son
     * identifiant.
     */
    public function append($nom, $idEditeur)
    {
        $collection = new Collection();
        $collection->set_dataPaste(array(
            'NOM' => $nom,
            'ID_EDITEUR' => $idEditeur
        ));
        $collection->update();
        return $collection->ID_COLLECTION;
    }

    /**
     * Données d'affichage d'une collection (act vide) : ligne du référentiel
     * (avec le nom de l'éditeur joint) et nombre d'albums rattachés, prêts
     * pour le tableau de variables de vue.
     */
    public function getDisplayData($idCollection)
    {
        $collection = new Collection();
        $nbAlbums = $collection->getNbAlbumForCollection($idCollection);
        $collection->set_dataPaste(array('ID_COLLECTION' => $idCollection));
        $collection->load();
        return array(
            'IDCOLL' => $collection->ID_COLLECTION,
            'NOM' => htmlentities(stripslashes($collection->NOM)),
            'IDEDITEUR' => $collection->ID_EDITEUR,
            'EDITEUR' => htmlentities(stripslashes($collection->NOM_EDITEUR)),
            'NBCOLALB' => $nbAlbums,
        );
    }

    /**
     * Données de l'éditeur pour le formulaire de nouvelle collection
     * (act=new avec editeur_id dans l'URL).
     */
    public function getEditeurDisplayData($idEditeur)
    {
        $editeur = new Editeur();
        $editeur->set_dataPaste(array('ID_EDITEUR' => $idEditeur));
        $editeur->load();
        return array(
            'IDEDITEUR' => $editeur->ID_EDITEUR,
            'EDITEUR' => htmlentities(stripslashes($editeur->NOM)),
        );
    }
}
