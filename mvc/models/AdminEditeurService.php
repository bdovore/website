<?php

if (!class_exists('Bdo_Db_Line')) require_once dirname(__DIR__, 2) . '/library/Bdo/Db/Line.php';
require_once __DIR__ . '/Editeur.php';
require_once __DIR__ . '/Collection.php';
require_once __DIR__ . '/Edition.php';
require_once __DIR__ . '/User.php';

/**
 * Référentiel des éditeurs (lot 4 du découpage de Admin.php, issue #54).
 *
 * Regroupe les accès base de données et les règles métier des actions
 * editEditeur et mergeEditeurs du contrôleur Admin : création (avec sa
 * collection <N/A> par défaut), modification, suppression, consultation et
 * fusion de deux éditeurs (rattachement des éditions et collections à
 * l'éditeur conservé puis suppression de l'éditeur source).
 *
 * Le contrôleur conserve le contrôle d'accès, la réception des paramètres,
 * la garde de mutation (guardAdminMutation), les echo/redirections et le
 * rendu ; le service ne lit aucune superglobale et ne produit aucune sortie.
 *
 * Les dépendances sont injectables par le constructeur (doublures de test) :
 * les vrais modèles sont créés quand les paramètres sont null. L'instance
 * Editeur est partagée entre les deux côtés de l'écran de fusion, comme
 * le modèle unique que loadModel() instanciait dans l'action d'origine.
 */
class AdminEditeurService
{
    private $editeur;
    private $collection;
    private $edition;
    private $user;

    public function __construct($editeur = null, $collection = null, $edition = null, $user = null)
    {
        $this->editeur = $editeur ?: new Editeur();
        $this->collection = $collection ?: new Collection();
        $this->edition = $edition ?: new Edition();
        $this->user = $user ?: new User();
    }

    /**
     * Met à jour un éditeur existant (act=update).
     * Retourne l'état d'erreur du modèle pour que le contrôleur conserve
     * sa décision de sortie.
     */
    public function update($idEditeur, $nom, $urlSite)
    {
        $this->editeur->set_dataPaste(array(
            'ID_EDITEUR' => $idEditeur,
            'NOM' => $nom,
            'URL_SITE' => $urlSite
        ));
        $this->editeur->update();
        return array('error' => $this->editeur->error);
    }

    /**
     * Supprime un éditeur (act=delete confirmé) : recharge la ligne puis
     * la supprime.
     */
    public function delete($idEditeur)
    {
        $this->editeur->set_dataPaste(array('ID_EDITEUR' => $idEditeur));
        $this->editeur->load();
        $this->editeur->delete();
    }

    /**
     * Insère un nouvel éditeur (act=append) avec sa collection <N/A> par
     * défaut, et retourne son identifiant.
     */
    public function append($nom, $urlSite)
    {
        $this->editeur->set_dataPaste(array(
            'NOM' => $nom,
            'URL_SITE' => $urlSite
        ));
        $this->editeur->update();
        $idEditeur = $this->editeur->ID_EDITEUR;

        // Insère une collection <N/A> pour ce nouvel éditeur
        $this->collection->set_dataPaste(array(
            'ID_EDITEUR' => $idEditeur,
            'NOM' => '<N/A>'
        ));
        $this->collection->update();

        return $idEditeur;
    }

    /**
     * Données d'affichage d'un éditeur (act vide) : ligne du référentiel,
     * liste de ses collections et nombre de collections.
     */
    public function getDisplayData($idEditeur)
    {
        $dbsCollection = $this->collection->load('c', ' WHERE bd_editeur.id_editeur=' . $idEditeur);
        $nbCollec = $this->collection->dbSelect->nbLineResult;

        $this->editeur->set_dataPaste(array('ID_EDITEUR' => $idEditeur));
        $this->editeur->load();

        return array(
            'IDEDITEUR' => $this->editeur->ID_EDITEUR,
            'NOM' => $this->editeur->NOM,
            'URLWEBSITE' => $this->editeur->URL_SITE,
            'NBCOLLEC' => $nbCollec,
            'dbs_collection' => $dbsCollection,
        );
    }

    /**
     * Fusionne l'éditeur source dans l'éditeur destination (act=merge
     * confirmé) : rattache les éditions puis les collections à l'éditeur
     * conservé, puis supprime l'éditeur source.
     * Retourne les nombres de lignes modifiées pour les messages du
     * contrôleur.
     */
    public function merge($sourceId, $destId)
    {
        $nbEditions = $this->edition->replaceIdEditeur($sourceId, $destId);

        $nbCollections = $this->collection->replaceIdEditeur($sourceId, $destId);

        // Supprime l'ancien éditeur
        $this->editeur->add_dataPaste('ID_EDITEUR', $sourceId);
        $this->editeur->delete();

        return array(
            'nb_editions' => $nbEditions,
            'nb_collections' => $nbCollections,
        );
    }

    /**
     * Données d'affichage de l'écran de fusion (act vide) : pour chacun des
     * deux éditeurs (source et destination), s'il est renseigné et trouvé,
     * ses données principales et le nombre d'utilisateurs qui le référencent.
     */
    public function getMergeDisplayData($sourceId, $destId)
    {
        return array(
            'source' => $this->getEditeurSummary($sourceId),
            'dest' => $this->getEditeurSummary($destId),
        );
    }

    /**
     * Variables de la vue « nouvel éditeur » (editEditeur, act=new) :
     * formulaire vide, suppression, ajout de collection et fusion
     * désactivés. Les coquilles d'entités HTML d'origine sont conservées.
     */
    public function getNewViewData()
    {
        return array(
            "NBCOLLEC" => "0",
            "URLDELETE" => "javascript:alert('D&eacutesactiv&eacute');",
            "URLADDCOLLEC" => "javascript:alert('D&eacutesactiv&eacute');",
            "URLFUSION" => "javascript:alert('D&eacutesactiv&eacute');",
            "ACTIONNAME" => "Enregistrer",
            "URLACTION" => BDO_URL . "admin/editediteur?act=append",
            "ID_EDITEUR" => "",
            "NOM" => "",
            "URLWEBSITE" => ""
        );
    }

    /**
     * Variables complètes de la vue d'édition d'un éditeur (editEditeur, act
     * vide) : données du référentiel et de ses collections puis URL d'action
     * construites sur l'identifiant demandé. Prêt pour set_var().
     */
    public function getEditViewData($idEditeur)
    {
        $data = $this->getDisplayData($idEditeur);
        return array(
            "IDEDITEUR" => $data['IDEDITEUR'],
            "NOM" => $data['NOM'],
            "URLWEBSITE" => $data['URLWEBSITE'],
            "NBCOLLEC" => $data['NBCOLLEC'],
            "URLDELETE" => BDO_URL . "admin/editediteur?act=delete&editeur_id=" . $idEditeur,
            "URLFUSION" => BDO_URL . "admin/mergeediteurs?source_id=" . $idEditeur,
            "URLADDCOLLEC" => BDO_URL . "admin/editcollection?act=new&editeur_id=" . $idEditeur,
            "ACTIONNAME" => "Valider les Modifications",
            "dbs_collection" => $data['dbs_collection'],
            "URLACTION" => BDO_URL . "admin/editediteur?act=update"
        );
    }

    /**
     * Variables complètes de l'écran de fusion (mergeEditeurs, act vide) :
     * valeurs par défaut puis, pour chaque éditeur renseigné et trouvé, ses
     * données ; message d'erreur éventuel et URL d'action dans tous les cas.
     * Reproduit le comportement final des set_var successifs d'origine.
     */
    public function getMergeViewData($sourceId, $destId, $error)
    {
        $error_msg = array(
            0 => "Editeur à supprimer non défini",
            1 => "Editeur à garder non défini",
            2 => "Editeur à garder et album à supprimer identiques"
        );

        $data = $this->getMergeDisplayData($sourceId, $destId);

        // valeurs par défaut, utilisées quand un éditeur n'est pas renseigné ou introuvable
        $vars = array(
            "EDITEURID1" => "", "EDITEURID2" => "",
            "EDITEUR1" => "", "EDITEUR2" => "",
            "URLEDITEDIT1" => "javascript:alert('D&eacute;sactiv&eacute;')",
            "URLEDITEDIT2" => "javascript:alert('D&eacute;sactiv&eacute;')",
            "URLSITE1" => "", "URLSITE2" => "",
            "SOURCEID" => "", "DESTID" => "",
            "NBUSERS1" => "0", "NBUSERS2" => "0",
            "ERRORMESSAGE" => ""
        );

        // REMPLISSAGE PARTIE GAUCHE
        if ($data['source']['loaded']) {
            $vars["EDITEURID1"] = $data['source']['id'];
            $vars["URLEDITEDIT1"] = BDO_URL . "admin/adminediteurs?editeur_id=" . $data['source']['id'];
            $vars["EDITEUR1"] = $data['source']['nom'];
            $vars["URLSITE1"] = $data['source']['url_site'];
            $vars["SOURCEID"] = $data['source']['id'];
            $vars["NBUSERS1"] = $data['source']['nb_users'];
        }

        //REMPLISSAGE DE LA PARTIE DROITE
        if ($data['dest']['loaded']) {
            $vars["EDITEURID2"] = $data['dest']['id'];
            $vars["URLEDITEDIT2"] = BDO_URL . "admin/adminediteurs?editeur_id=" . $data['dest']['id'];
            $vars["EDITEUR2"] = $data['dest']['nom'];
            $vars["URLSITE2"] = $data['dest']['url_site'];
            $vars["DESTID"] = $data['dest']['id'];
            $vars["NBUSERS2"] = $data['dest']['nb_users'];
        }

        // Message d'erreur
        if (isset($error_msg[$error])) {
            $vars["ERRORMESSAGE"] = $error_msg[$error];
        }

        // variables mises à jour dans tous les cas
        $vars["URLREFRESH"] = BDO_URL . "admin/mergeediteurs";
        $vars["URLECHANGE"] = BDO_URL . "admin/mergeediteurs?source_id=$destId&dest_id=$sourceId";
        $vars["URLFUSION"] = BDO_URL . "admin/mergeediteurs?act=merge&source_id=$sourceId&dest_id=$destId";

        return $vars;
    }

    /**
     * Payload de la confirmation de suppression (editEditeur, act=delete non
     * confirmée), passé tel quel à renderAdminConfirmation par le contrôleur.
     * Les coquilles d'entités HTML d'origine sont conservées.
     */
    public function buildDeleteConfirmation($editeurId)
    {
        return array(
            'title' => "Suppression d'un &eacute;diteur",
            'question' => 'Etes-vous sur de vouloir effacer l\'&eacutediteur n. ' . $editeurId . ' ?',
            'warning' => 'L\'&eacute;diteur sera d&eacute;finitivement supprim&eacute; de la base.',
            'fields' => array(
                'conf' => 'ok',
                'editeur_id' => $editeurId
            ),
            'action' => BDO_URL . "admin/editediteur?act=delete",
            'cancel' => BDO_URL . "admin/editediteur?editeur_id=" . $editeurId,
            'button' => 'Supprimer'
        );
    }

    /**
     * Payload de la confirmation de fusion (mergeEditeurs, act=merge non
     * confirmée), passé tel quel à renderAdminConfirmation par le contrôleur.
     */
    public function buildMergeConfirmation($sourceId, $destId)
    {
        return array(
            'title' => 'Fusion d\'&eacute;diteurs',
            'question' => 'Fusionner l\'&eacute;diteur n&deg;' . $sourceId . ' (supprim&eacute;) dans l\'&eacute;diteur n&deg;' . $destId . ' (conserv&eacute;) ?',
            'warning' => 'L\'&eacute;diteur n&deg;' . $sourceId . ' sera supprim&eacute; et ses collections et &eacute;ditions rattach&eacute;es &agrave; l\'&eacute;diteur n&deg;' . $destId . '. Cette op&eacute;ration est irr&eacute;versible.',
            'fields' => array(
                'conf' => 'ok',
                'source_id' => $sourceId,
                'dest_id' => $destId
            ),
            'action' => BDO_URL . "admin/mergeediteurs?act=merge",
            'cancel' => BDO_URL . "admin/mergeediteurs?source_id=$sourceId&dest_id=$destId",
            'button' => 'Fusionner'
        );
    }

    /**
     * Résumé d'un éditeur pour l'écran de fusion : loaded indique si
     * l'identifiant est renseigné et correspond à une ligne existante.
     */
    private function getEditeurSummary($idEditeur)
    {
        $summary = array(
            'loaded' => false,
            'id' => '',
            'nom' => '',
            'url_site' => '',
            'nb_users' => '0',
        );
        if ($idEditeur > 0) {
            $summary['nb_users'] = $this->user->countUserBy('editeur', $idEditeur);

            $this->editeur->add_dataPaste('ID_EDITEUR', intval($idEditeur));
            $this->editeur->load();
            $summary['loaded'] = (1 == $this->editeur->dbSelect->nbLineResult);
            if ($summary['loaded']) {
                $summary['id'] = $this->editeur->ID_EDITEUR;
                $summary['nom'] = $this->editeur->NOM;
                $summary['url_site'] = $this->editeur->URL_SITE;
            }
        }
        return $summary;
    }
}
