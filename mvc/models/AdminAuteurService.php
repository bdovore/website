<?php
spl_autoload_register(function ($class) {
    // Préfixe du namespace de ta lib
    $prefix = 'Wikidata\\';
    $base_dir = BDO_DIR . '/library/wikidata/src/';

    // Vérifie si la classe commence par le namespace de la lib
    if (strpos($class, $prefix) === 0) {
        $relative_class = substr($class, strlen($prefix));
        $file = $base_dir . str_replace('\\', '/', $relative_class) . '.php';
        if (file_exists($file)) {
            require $file;
        }
    }
});

use Wikidata\Wikidata;

/**
 * Logique métier des actions « auteurs » de l'administration (issue #54, lot 3) :
 * ajout rapide, édition (affichage enrichi Wikidata, création, mise à jour,
 * suppression) et fusion de deux auteurs.
 *
 * Le service ne lit aucune superglobale (Bdo_Input, $_GET, $_POST, $_FILES,
 * $_SESSION) et ne produit aucune sortie : le contrôleur transmet des scalaires
 * ou tableaux en paramètres et se charge des echo, redirections, codes HTTP et
 * du rendu. Les erreurs bloquantes héritées de l'ancien code (image invalide,
 * téléchargement impossible) sont retournées sous forme de messages prêts à
 * afficher, à l'identique ; le contrôleur les écho puis interrompt.
 *
 * Le modèle Auteur est injectable au constructeur (défaut : vrai modèle) pour
 * permettre aux tests de piloter le contrôleur avec des doublures.
 */
class AdminAuteurService
{
    private $auteur;

    public function __construct($auteur = null)
    {
        if ($auteur === null) {
            if (!class_exists('Bdo_Db_Line')) require_once dirname(__DIR__, 2) . '/library/Bdo/Db/Line.php';
            require_once __DIR__ . '/Auteur.php';
            $auteur = new Auteur();
        }
        $this->auteur = $auteur;
    }

    /**
     * Ajout rapide d'un auteur (iframe) : repli du pseudo sur « NOM, PRENOM »
     * quand le champ pseudo est vide.
     */
    public function quickAdd($nom, $prenom, $pseudo)
    {
        if ($prenom != '')
            $long_name = $nom . ", " . $prenom;
        else
            $long_name = $nom;
        $pseudo = notIssetOrEmpty($pseudo) ? $long_name : $pseudo;
        $auteur = $this->auteur;
        $auteur->set_dataPaste(array(
            "PSEUDO" => $pseudo,
            "NOM" => $nom,
            "PRENOM" => $prenom
        ));
        $auteur->update();
    }

    /**
     * Mise à jour d'un auteur (editAuteur, act=update).
     *
     * $input attend les scalaires du formulaire : auteur_id, nom, prenom,
     * pseudo, scenar, dessin, color, sculpt, design, peint (valeurs brutes des
     * cases à cocher), commentaire, date_naiss, date_deces, nation,
     * validator_id, file (tableau $_FILES['txtFileLoc'] ou null) et file_url.
     *
     * Retourne array('image_error' => message à afficher ou null,
     * 'save_error' => true si le modèle a signalé une erreur après update).
     */
    public function updateAuteur($input)
    {
        $auteur = $this->auteur;
        $auteur->set_dataPaste(array("ID_AUTEUR" => $input['auteur_id']));
        $auteur->load();

        $image = $this->resolveImage($input, $input['auteur_id']);
        if ($image['error'] !== null) {
            return array('image_error' => $image['error'], 'save_error' => false);
        }
        $img_aut = $image['filename'];
        if (issetNotEmpty($auteur->IMG_AUT) and $img_aut == "")
            $img_aut = $auteur->IMG_AUT;

        $pseudo = ($input['pseudo'] == '' ? $input['nom'] . ", " . $input['prenom'] : $input['pseudo']);

        $auteur->set_dataPaste(array(
            "ID_AUTEUR" => $input['auteur_id'],
            "PRENOM" => $input['prenom'],
            "NOM" => $input['nom'],
            "PSEUDO" => $pseudo,
            "FLG_SCENAR" => $input['scenar'] == 'checked' ? 1 : 0,
            "FLG_DESSIN" => $input['dessin'] == 'checked' ? 1 : 0,
            "FLG_COLOR" => ($input['color'] == 'checked' ? 1 : 0),
            "FLG_SCULPT" => $input['sculpt'] == 'checked' ? 1 : 0,
            "FLG_DESIGN" => $input['design'] == 'checked' ? 1 : 0,
            "FLG_PEINT" => $input['peint'] == 'checked' ? 1 : 0,
            "COMMENT" => $input['commentaire'],
            "DTE_NAIS" => $input['date_naiss'],
            "DTE_DECES" => $input['date_deces'],
            "NATIONALITE" => $input['nation'],
            "VALIDATOR" => $input['validator_id'],
            "VALID_DTE" => date('d/m/Y H:i:s'),
            "IMG_AUT" => $img_aut
        ));
        $auteur->update();

        return array(
            'image_error' => null,
            'save_error' => issetNotEmpty($auteur->error)
        );
    }

    /**
     * Création d'un auteur (editAuteur, act=append). Retourne le nouvel
     * identifiant. NB : le pseudo calculé n'est pas persisté, comme dans
     * l'implémentation d'origine (comportement conservé).
     */
    public function appendAuteur($input)
    {
        $pseudo = ($input['pseudo'] == '' ? $input['nom'] . ", " . $input['prenom'] . "'" : "'" . $input['pseudo']);

        $auteur = $this->auteur;
        $auteur->set_dataPaste(array(
            "PRENOM" => $input['prenom'],
            "NOM" => $input['nom'],
            "FLG_SCENAR" => $input['scenar'] == 'checked' ? 1 : 0,
            "FLG_DESSIN" => $input['dessin'] == 'checked' ? 1 : 0,
            "FLG_COLOR" => ($input['color'] == 'checked' ? 1 : 0),
            "FLG_SCULPT" => $input['sculpt'] == 'checked' ? 1 : 0,
            "FLG_DESIGN" => $input['design'] == 'checked' ? 1 : 0,
            "FLG_PEINT" => $input['peint'] == 'checked' ? 1 : 0,
            "COMMENT" => $input['commentaire'],
            "DTE_NAIS" => $input['date_naiss'],
            "DTE_DECES" => $input['date_deces'],
            "NATIONALITE" => $input['nation'],
            "VALIDATOR" => $input['validator_id'],
            "VALID_DTE" => date('d/m/Y H:i:s')
        ));
        $auteur->update();
        return $auteur->ID_AUTEUR;
    }

    /**
     * Suppression d'un auteur (editAuteur act=delete, et source d'une fusion).
     */
    public function deleteAuteur($auteurId)
    {
        $auteur = $this->auteur;
        $auteur->set_dataPaste(array("ID_AUTEUR" => $auteurId));
        $auteur->delete();
    }

    /**
     * Fusion de deux auteurs (mergeAuteurs, act=merge & conf=ok) : rattache
     * les albums de l'auteur source à l'auteur conservé puis supprime la
     * source. Retourne le nombre de records modifiés dans bd_tome.
     */
    public function merge($sourceId, $destId)
    {
        $auteur = $this->auteur;
        $modif = $auteur->replaceAuteur($sourceId, $destId);
        $auteur->set_dataPaste(array("ID_AUTEUR" => $sourceId));
        $auteur->delete();
        return $modif;
    }

    /**
     * Données de la vue d'édition d'un auteur (editAuteur, act vide) :
     * auteur chargé, nombre d'albums et enrichissement Wikidata. Retourne le
     * tableau de variables de vue, prêt pour set_var(), ou null si l'auteur
     * est introuvable.
     */
    public function getEditData($auteurId)
    {
        $auteur = $this->auteur;
        $auteur->set_dataPaste(array("ID_AUTEUR" => $auteurId));
        $auteur->load();

        if (!isset($auteur->ID_AUTEUR)) {
            return null;
        }

        // Compte les albums pour lesquels les auteurs ont travaillé
        $nb_auteur = intval($auteur->getNbAlbumForAuteur($auteurId));

        $wiki = $this->wikidataInfos($auteur);

        return array(
            "IDAUTEUR" => $auteur->ID_AUTEUR,
            "PSEUDO" => stripslashes($auteur->PSEUDO),
            "NOM" => (stripslashes($auteur->NOM)),
            "PRENOM" => (stripslashes($auteur->PRENOM)),
            "ISSCENAR" => $auteur->FLG_SCENAR == 1 ? "checked" : '',
            "ISDESSIN" => $auteur->FLG_DESSIN == 1 ? "checked" : '',
            "ISCOLOR" => $auteur->FLG_COLOR == 1 ? "checked" : '',
            "ISSCULPT" => $auteur->FLG_SCULPT == 1 ? "checked" : '',
            "ISDESIGN" => $auteur->FLG_DESIGN == 1 ? "checked" : '',
            "ISPEINT" => $auteur->FLG_PEINT == 1 ? "checked" : '',
            "COMMENT" => (stripslashes(if_null_quote($auteur->COMMENT))),
            "DTNAIS" => $auteur->DTE_NAIS,
            "DTDECES" => $auteur->DTE_DECES,
            "DTNATION" => $auteur->NATIONALITE,
            "NBALBUMS" => $nb_auteur,
            "URLDELETE" => BDO_URL . "admin/editauteur?act=delete&auteur_id=" . $auteur->ID_AUTEUR,
            "URLFUSION" => BDO_URL . "admin/mergeauteurs?source_id=" . $auteur->ID_AUTEUR,
            "ACTIONNAME" => "Valider les Modifications",
            "URLACTION" => BDO_URL . "admin/editauteur?act=update",
            "IMG_AUT" => ($auteur->IMG_AUT ? $auteur->IMG_AUT : "default_auteur.png"),
            "WIKISEARCH" => $wiki['search'],
            "WIKILABEL" => $wiki['label'],
            "WIKIDESCRIPTION" => $wiki['description'],
            "WIKIIMAGE" => $wiki['image'],
            "WIKIBIRTH" => $wiki['birth'],
            "WIKIWEBSITE" => $wiki['website'],
            "WIKIDEATH" => $wiki['death'],
            "WIKINATIONALITY" => $wiki['nationality'],
            "WIKIENTITY" => $wiki['entity_id']);
    }

    /**
     * Données de la vue de fusion (mergeAuteurs, act vide) : les deux auteurs
     * chargés avec leur nombre d'albums, les URL d'action et le message
     * d'erreur éventuel. Retourne le tableau de variables de vue.
     */
    public function getMergeData($sourceId, $destId, $error)
    {
        $error_msg = array(
            0 => "Auteur à supprimer non défini",
            1 => "Auteur à garder non défini",
            2 => "Auteur à garder et auteur à fusionner identiques"
        );

        // valeurs par défaut, utilisées quand un auteur n'est pas renseigné ou introuvable
        $vars = array(
            "AUTEUR1" => null,
            "AUTEUR2" => null,
            "NBALBUM1" => "0",
            "NBALBUM2" => "0",
            "URLEDIT1" => "javascript:alert('Désactivé')",
            "URLEDIT2" => "javascript:alert('Désactivé')",
            "ERRORMESSAGE" => ""
        );

        $auteur = $this->auteur;

        // REMPLISSAGE PARTIE GAUCHE
        $auteur1_loaded = false;
        if ($sourceId > 0) {
            // récupère le nombre d'utilisateurs
            $nb_album = $auteur->getNbAlbumForAuteur($sourceId);

            // récupère les données principales
            $auteur->set_dataPaste(array(
                "ID_AUTEUR" => $sourceId
            ));
            $auteur1 = $auteur->load();
            $auteur1_loaded = (1 == $auteur1->nbLineResult);
        }

        if ($auteur1_loaded) {
            $vars["AUTEUR1"] = $auteur1->a_dataQuery[0];
            $vars["NBALBUM1"] = $nb_album;
            $vars["URLEDIT1"] = BDO_URL . "admin/editauteur?auteur_id=" . $sourceId;
        }

        //REMPLISSAGE DE LA PARTIE DROITE
        $auteur2_loaded = false;
        if ($destId > 0) {
            // récupère le nombre d'utilisateurs
            $nb_album2 = $auteur->getNbAlbumForAuteur($destId);

            // récupère les données principales
            $auteur->set_dataPaste(array(
                "ID_AUTEUR" => $destId
            ));
            $auteur2 = $auteur->load();
            $auteur2_loaded = (1 == $auteur2->nbLineResult);
        }

        if ($auteur2_loaded) {
            $vars["AUTEUR2"] = $auteur2->a_dataQuery[0];
            $vars["NBALBUM2"] = $nb_album2;
            $vars["URLEDIT2"] = BDO_URL . "admin/editauteur?auteur_id=" . $destId;
        }

        // Message d'erreur
        if (isset($error_msg[$error])) {
            $vars["ERRORMESSAGE"] = $error_msg[$error];
        }

        // variables mises à jour dans tous les cas
        $vars["URLREFRESH"] = BDO_URL . "admin/mergeauteurs";
        $vars["URLECHANGE"] = BDO_URL . "admin/mergeauteurs?source_id=$destId&dest_id=$sourceId";
        $vars["URLFUSION"] = BDO_URL . "admin/mergeauteurs?act=merge&source_id=$sourceId&dest_id=$destId";

        return $vars;
    }

    /**
     * Variables de la vue « nouvel auteur » (editAuteur, act=new) :
     * formulaire vide, suppression et fusion désactivées.
     */
    public function getNewViewData()
    {
        return array(
            "NBALBUMS" => "0",
            "URLDELETE" => "javascript:alert('D&eacute;sactiv&eacute;');",
            "URLFUSION" => "javascript:alert('D&eacute;sactiv&eacute;');",
            "ACTIONNAME" => "Enregistrer",
            "URLACTION" => BDO_URL . "admin/editauteur?act=append"
        );
    }

    /**
     * Payload de la confirmation de suppression (editAuteur, act=delete non
     * confirmée), passé tel quel à renderAdminConfirmation par le contrôleur.
     */
    public function buildDeleteConfirmation($auteurId)
    {
        return array(
            'title' => "Suppression d'un auteur",
            'question' => 'Etes-vous s&ucirc;r de vouloir effacer l\'auteur n. ' . $auteurId . ' ?',
            'warning' => 'L\'auteur sera d&eacute;finitivement supprim&eacute; de la base.',
            'fields' => array(
                'conf' => 'ok',
                'auteur_id' => $auteurId
            ),
            'action' => BDO_URL . "admin/editauteur?act=delete",
            'cancel' => BDO_URL . "admin/editauteur?auteur_id=" . $auteurId,
            'button' => 'Supprimer'
        );
    }

    /**
     * Payload de la confirmation de fusion (mergeAuteurs, act=merge non
     * confirmée), passé tel quel à renderAdminConfirmation par le contrôleur.
     */
    public function buildMergeConfirmation($sourceId, $destId)
    {
        return array(
            'title' => 'Fusion d\'auteurs',
            'question' => 'Fusionner l\'auteur n&deg;' . $sourceId . ' (supprim&eacute;) dans l\'auteur n&deg;' . $destId . ' (conserv&eacute;) ?',
            'warning' => 'L\'auteur n&deg;' . $sourceId . ' sera supprim&eacute; et ses albums rattach&eacute;s &agrave; l\'auteur n&deg;' . $destId . '. Cette op&eacute;ration est irr&eacute;versible.',
            'fields' => array(
                'conf' => 'ok',
                'source_id' => $sourceId,
                'dest_id' => $destId
            ),
            'action' => BDO_URL . "admin/mergeauteurs?act=merge",
            'cancel' => BDO_URL . "admin/mergeauteurs?source_id=$sourceId&dest_id=$destId",
            'button' => 'Fusionner'
        );
    }

    // --------------------------------------------- image de l'auteur

    /**
     * Détermine le nom du fichier image de l'auteur : upload du fichier
     * envoyé, sinon téléchargement depuis l'URL saisie, sinon chaîne vide.
     * Retourne array('filename' => nom ou '', 'error' => message ou null).
     */
    private function resolveImage($input, $auteur_id)
    {
        $file = isset($input['file']) ? $input['file'] : null;
        if (is_array($file) && isset($file['size']) && $file['size'] > 0) {// un fichier à uploader
            return $this->imageFromForm($file, $auteur_id);
        } else if (preg_match('/^(http:\/\/)?([\w\-\.]+)\:?([0-9]*)\/(.*)$/', $input['file_url'], $url_ary)) { // un fichier à télécharger
            return $this->imageFromUrl($url_ary, $auteur_id);
        } else {
            return array('filename' => '', 'error' => null);
        }
    }

    /**
     * Copie de imgAutFromForm() (inc/function.inc.php) : le tableau $_FILES
     * est reçu en paramètre et les echo/exit sont remplacés par un message
     * d'erreur retourné.
     */
    private function imageFromForm($file, $lid_auteur)
    {
        $imageproperties = getimagesize($file['tmp_name']);
        $imagetype = $imageproperties[2];

        $newfilename = "AUT-" . sprintf("%06d", $lid_auteur);
        // vérifie le type d'image
        switch ($imagetype) {
            case IMAGETYPE_GIF:
                $newfilename .= ".gif";
                break;
            case IMAGETYPE_JPEG:
                $newfilename .= ".jpg";
                break;
            case IMAGETYPE_PNG:
                $newfilename .= ".png";
                break;
            default:
                return array('filename' => '', 'error' => '<META http-equiv="refresh" content="5; URL=javascript:history.go(-1)">Seul des fichiers PNG, JPEG ou GIF peuvent &ecirc;tre charg&eacute;s. Vous allez &ecirc;tre redirig&eacute;.');
        }

        //move_uploaded_file fait un copy(), mais en plus il vérifie que le fichier est bien un upload
        //et pas un fichier local (genre constante.php, au hasard)
        if (!move_uploaded_file($file['tmp_name'], BDO_DIR_IMAGE . "auteur/" . $newfilename)) {
            return array('filename' => '', 'error' => '<META http-equiv="refresh" content="5; URL=javascript:history.go(-1)">Erreur lors de l\'envoi de l\'image au serveur. Vous allez &ecirc;tre redirig&eacute;.');
        }
        return array('filename' => $newfilename, 'error' => null);
    }

    /**
     * Copie de imgAutFromUrl() (inc/function.inc.php) : mêmes remplacements
     * echo/exit par des messages d'erreur retournés.
     */
    private function imageFromUrl($url_ary, $lid_auteur)
    {
        if (empty($url_ary[4])) {
            return array('filename' => '', 'error' => '<META http-equiv="refresh" content="5; URL=javascript:history.go(-1)">URL image incompl&egrave;te. Vous allez &ecirc;tre redirig&eacute;.');
        }
        $base_get = '/' . $url_ary[4];
        $port = (!empty($url_ary[3])) ? $url_ary[3] : 80;
        // Connection au serveur hébergeant l'image
        if (!($fsock = @fsockopen($url_ary[2], $port, $errno, $errstr))) {
            return array('filename' => '', 'error' => '<META http-equiv="refresh" content="5; URL=javascript:history.go(-1)">URL image innacessible. Vous allez &ecirc;tre redirig&eacute;.');
        }

        // Récupère l'image
        @fputs($fsock, "GET $base_get HTTP/1.1\r\n");
        @fputs($fsock, "HOST: " . $url_ary[2] . "\r\n");
        @fputs($fsock, "Connection: close\r\n\r\n");

        unset($avatar_data);
        while (!@feof($fsock)) {
            $avatar_data .= @fread($fsock, 102400);
        }
        @fclose($fsock);

        // Check la validité de l'image
        if (!preg_match('#Content-Length\: ([0-9]+)[^ /][\s]+#i', $avatar_data, $file_data1) || !preg_match('#Content-Type\: image/[x\-]*([a-z]+)[\s]+#i', $avatar_data, $file_data2)) {
            return array('filename' => '', 'error' => '<META http-equiv="refresh" content="5; URL=javascript:history.go(-1)">Erreur lors du t&eacute;l&eacute;chargement de l\'image. Vous allez &ecirc;tre redirig&eacute;.');
        }
        $avatar_filesize = $file_data1[1];
        $avatar_filetype = $file_data2[1];
        $avatar_data = substr($avatar_data, strlen($avatar_data) - $avatar_filesize, $avatar_filesize);
        $tmp_path = BDO_DIR_UPLOAD;
        $tmp_filename = tempnam($tmp_path, uniqid(rand()) . '-');
        $fptr = @fopen($tmp_filename, 'wb');
        $bytes_written = @fwrite($fptr, $avatar_data, $avatar_filesize);
        @fclose($fptr);

        if ($bytes_written != $avatar_filesize) {
            @unlink($tmp_filename);
            return array('filename' => '', 'error' => '<META http-equiv="refresh" content="5; URL=javascript:history.go(-1)">Could not write avatar file to local storage. Please contact the board administrator with this message. Vous allez &ecirc;tre redirig&eacute;.');
        }

        // newfilemname
        $error = false;
        if (!($imgtype = check_image_type($avatar_filetype, $error))) {
            // sortie silencieuse, comme l'original
            return array('filename' => '', 'error' => '');
        }
        $newfilename = "AUT-" . sprintf("%06d", $lid_auteur) . $imgtype;

        // si le fichier existe, on l'efface
        if (file_exists(BDO_DIR_IMAGE . "auteur/$newfilename")) {
            @unlink(BDO_DIR_IMAGE . "auteur/$newfilename");
        }

        // copie le fichier temporaire dans le repertoire image
        @copy($tmp_filename, BDO_DIR_IMAGE . "auteur/$newfilename");
        unlink($tmp_filename);
        return array('filename' => $newfilename, 'error' => null);
    }

    // --------------------------------------------- Wikidata

    /**
     * Recherche Wikidata pour un auteur chargé : terme de recherche déduit du
     * pseudo, puis label, description et propriétés de l'entité trouvée.
     * Retourne un tableau de scalaires/valeurs brutes pour la vue.
     */
    private function wikidataInfos($auteur)
    {
        $pseudo = (string) ($auteur->PSEUDO ?? '');
        $nom = (string) ($auteur->NOM ?? '');
        $prenom = (string) ($auteur->PRENOM ?? '');
        if ($pseudo == $nom . ", " . $prenom) {
            $search_wiki = trim($prenom . " " . $nom);
        } else {
            $search_wiki = trim($pseudo);
        }
        if ($search_wiki === '') {
            return array(
                'search' => '',
                'label' => null,
                'description' => null,
                'image' => null,
                'website' => null,
                'birth' => null,
                'death' => null,
                'nationality' => null,
                'entity_id' => null
            );
        }
        $wikidata = new Wikidata();
        $wikidata->user_agent = "Bdovore/1.0 (tomlameche@bdovore.com)";
        try {
            $result = $wikidata->search($search_wiki);
        }
        catch (\Exception $e) {
            // En cas d'erreur, crée un objet anonyme avec isEmpty()
            $result = new class {
                public function isEmpty() {
                    return true;
                }
            };
        }
        if (!$result->isEmpty()) {
            $singleResult = $result->first();
            $entityId = $singleResult->getEntityId();
            $entities = $wikidata->entities($entityId, 'fr');
            $entity = $entities->first();
            $wikilabel = $entity->getLabel(); // Steve Jobs
            $wikidescription = $entity->getDescription('fr'); // US-amerikanischer Unternehmer, Mitbegründer von Apple Computer
            $wikiimage = $entity->getPropertyValues('P18');

            $wikiwebsite = $entity->getPropertyValues('P856');
            $wikibirth = $entity->getPropertyValues('P569');
            $wikideath = $entity->getPropertyValues('P570');
            $wikinationality = $entity->getPropertyValues('P27');
        } else {
            $wikilabel = null;
            $wikidescription = null;
            $wikiimage = null;
            $wikiwebsite = null;
            $wikibirth = null;
            $wikideath = null;
            $wikinationality = null;
            $entityId = null;
        }
        return array(
            'search' => $search_wiki,
            'label' => $wikilabel,
            'description' => $wikidescription,
            'image' => $wikiimage,
            'website' => $wikiwebsite,
            'birth' => $wikibirth,
            'death' => $wikideath,
            'nationality' => $wikinationality,
            'entity_id' => $entityId
        );
    }
}
