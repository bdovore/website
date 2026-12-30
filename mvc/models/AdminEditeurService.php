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
 */
class AdminEditeurService
{
    /**
     * Met à jour un éditeur existant (act=update).
     * Retourne l'état d'erreur du modèle pour que le contrôleur conserve
     * sa décision de sortie.
     */
    public function update($idEditeur, $nom, $urlSite)
    {
        $editeur = new Editeur();
        $editeur->set_dataPaste(array(
            'ID_EDITEUR' => $idEditeur,
            'NOM' => $nom,
            'URL_SITE' => $urlSite
        ));
        $editeur->update();
        return array('error' => $editeur->error);
    }

    /**
     * Supprime un éditeur (act=delete confirmé) : recharge la ligne puis
     * la supprime.
     */
    public function delete($idEditeur)
    {
        $editeur = new Editeur();
        $editeur->set_dataPaste(array('ID_EDITEUR' => $idEditeur));
        $editeur->load();
        $editeur->delete();
    }

    /**
     * Insère un nouvel éditeur (act=append) avec sa collection <N/A> par
     * défaut, et retourne son identifiant.
     */
    public function append($nom, $urlSite)
    {
        $editeur = new Editeur();
        $editeur->set_dataPaste(array(
            'NOM' => $nom,
            'URL_SITE' => $urlSite
        ));
        $editeur->update();
        $idEditeur = $editeur->ID_EDITEUR;

        // Insère une collection <N/A> pour ce nouvel éditeur
        $collection = new Collection();
        $collection->set_dataPaste(array(
            'ID_EDITEUR' => $idEditeur,
            'NOM' => '<N/A>'
        ));
        $collection->update();

        return $idEditeur;
    }

    /**
     * Données d'affichage d'un éditeur (act vide) : ligne du référentiel,
     * liste de ses collections et nombre de collections.
     */
    public function getDisplayData($idEditeur)
    {
        $collection = new Collection();
        $dbsCollection = $collection->load('c', ' WHERE bd_editeur.id_editeur=' . $idEditeur);
        $nbCollec = $collection->dbSelect->nbLineResult;

        $editeur = new Editeur();
        $editeur->set_dataPaste(array('ID_EDITEUR' => $idEditeur));
        $editeur->load();

        return array(
            'IDEDITEUR' => $editeur->ID_EDITEUR,
            'NOM' => $editeur->NOM,
            'URLWEBSITE' => $editeur->URL_SITE,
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
        $edition = new Edition();
        $nbEditions = $edition->replaceIdEditeur($sourceId, $destId);

        $collection = new Collection();
        $nbCollections = $collection->replaceIdEditeur($sourceId, $destId);

        // Supprime l'ancien éditeur
        $editeur = new Editeur();
        $editeur->add_dataPaste('ID_EDITEUR', $sourceId);
        $editeur->delete();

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
            $user = new User();
            $summary['nb_users'] = $user->countUserBy('editeur', $idEditeur);

            $editeur = new Editeur();
            $editeur->add_dataPaste('ID_EDITEUR', intval($idEditeur));
            $editeur->load();
            $summary['loaded'] = (1 == $editeur->dbSelect->nbLineResult);
            if ($summary['loaded']) {
                $summary['id'] = $editeur->ID_EDITEUR;
                $summary['nom'] = $editeur->NOM;
                $summary['url_site'] = $editeur->URL_SITE;
            }
        }
        return $summary;
    }
}
