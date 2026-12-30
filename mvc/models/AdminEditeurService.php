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
