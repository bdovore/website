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
 *
 * Les dépendances sont injectables par le constructeur (doublures de test) :
 * les vrais modèles sont créés quand les paramètres sont null. Une seule
 * action du contrôleur appelle le service par requête, comme les modèles
 * uniques que loadModel() instanciait dans l'action d'origine.
 */
class AdminCollectionService
{
    private $collection;
    private $editeur;

    public function __construct($collection = null, $editeur = null)
    {
        $this->collection = $collection ?: new Collection();
        $this->editeur = $editeur ?: new Editeur();
    }

    /**
     * Met à jour une collection existante (act=update).
     * Retourne l'état d'erreur du modèle.
     */
    public function update($idCollection, $nom, $idEditeur)
    {
        $this->collection->set_dataPaste(array(
            'NOM' => $nom,
            'ID_EDITEUR' => $idEditeur,
            'ID_COLLECTION' => $idCollection
        ));
        $this->collection->update();
        return array('error' => $this->collection->error);
    }

    /**
     * Supprime une collection (act=delete confirmé).
     */
    public function delete($idCollection)
    {
        $this->collection->set_dataPaste(array('ID_COLLECTION' => $idCollection));
        $this->collection->delete();
    }

    /**
     * Insère une nouvelle collection (act=append) et retourne son
     * identifiant.
     */
    public function append($nom, $idEditeur)
    {
        $this->collection->set_dataPaste(array(
            'NOM' => $nom,
            'ID_EDITEUR' => $idEditeur
        ));
        $this->collection->update();
        return $this->collection->ID_COLLECTION;
    }

    /**
     * Données d'affichage d'une collection (act vide) : ligne du référentiel
     * (avec le nom de l'éditeur joint) et nombre d'albums rattachés, prêts
     * pour le tableau de variables de vue.
     */
    public function getDisplayData($idCollection)
    {
        $nbAlbums = $this->collection->getNbAlbumForCollection($idCollection);
        $this->collection->set_dataPaste(array('ID_COLLECTION' => $idCollection));
        $this->collection->load();
        return array(
            'IDCOLL' => $this->collection->ID_COLLECTION,
            'NOM' => htmlentities(stripslashes($this->collection->NOM)),
            'IDEDITEUR' => $this->collection->ID_EDITEUR,
            'EDITEUR' => htmlentities(stripslashes($this->collection->NOM_EDITEUR)),
            'NBCOLALB' => $nbAlbums,
        );
    }

    /**
     * Données de l'éditeur pour le formulaire de nouvelle collection
     * (act=new avec editeur_id dans l'URL).
     */
    public function getEditeurDisplayData($idEditeur)
    {
        $this->editeur->set_dataPaste(array('ID_EDITEUR' => $idEditeur));
        $this->editeur->load();
        return array(
            'IDEDITEUR' => $this->editeur->ID_EDITEUR,
            'EDITEUR' => htmlentities(stripslashes($this->editeur->NOM)),
        );
    }

    /**
     * Variables de la vue « nouvelle collection » (editCollection, act=new).
     * Quand un éditeur est passé dans l'URL, seul IDEDITEUR est renseigné :
     * le double set_var d'origine écrasait EDITEUR par "", comportement
     * final reproduit ici.
     */
    public function getNewViewData($editeurId)
    {
        $vars = array(
            "NBCOLALB" => "0",
            "URLDELETE" => "javascript:alert('D&eacute;sactiv&eacute;');",
            "ACTIONNAME" => "Enregistrer",
            "URLEDITEDIT" => "javascript:alert('Veuillez d\'abord enregistrer vos modifications');",
            "URLACTION" => BDO_URL . "admin/editcollection?act=append",
            "NOM" => "",
            "EDITEUR" => ""
        );
        if ($editeurId) {// Un éditeur a été passé dans l'URL
            $data = $this->getEditeurDisplayData($editeurId);
            $vars["IDEDITEUR"] = $data['IDEDITEUR'];
        }
        return $vars;
    }

    /**
     * Variables complètes de la vue d'édition d'une collection
     * (editCollection, act vide) : données du référentiel puis URL d'action
     * construites sur les identifiants chargés. Prêt pour set_var().
     */
    public function getEditViewData($idCollection)
    {
        $data = $this->getDisplayData($idCollection);
        return array(
            "IDCOLL" => $data['IDCOLL'],
            "NOM" => $data['NOM'],
            "IDEDITEUR" => $data['IDEDITEUR'],
            "EDITEUR" => $data['EDITEUR'],
            "NBCOLALB" => $data['NBCOLALB'],
            "URLDELETE" => BDO_URL . "admin/editcollection?act=delete&collec_id=" . $data['IDCOLL'],
            "ACTIONNAME" => "Valider les Modifications",
            "URLEDITEDIT" => BDO_URL . "admin/editediteur?editeur_id=" . $data['IDEDITEUR'],
            "URLACTION" => BDO_URL . "admin/editcollection?act=update"
        );
    }

    /**
     * Payload de la confirmation de suppression (editCollection, act=delete
     * non confirmée), passé tel quel à renderAdminConfirmation par le
     * contrôleur.
     */
    public function buildDeleteConfirmation($collecId)
    {
        return array(
            'title' => "Suppression d'une collection",
            'question' => 'Etes-vous s&ucirc;r de vouloir effacer la collection  n. ' . $collecId . ' ?',
            'warning' => 'La collection sera d&eacute;finitivement supprim&eacute;e de la base.',
            'fields' => array(
                'conf' => 'ok',
                'collec_id' => $collecId
            ),
            'action' => BDO_URL . "admin/editcollection?act=delete",
            'cancel' => BDO_URL . "admin/editcollection?collec_id=" . $collecId,
            'button' => 'Supprimer'
        );
    }
}
