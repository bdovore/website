<?php

if (!class_exists('Bdo_Db_Line')) require_once dirname(__DIR__, 2) . '/library/Bdo/Db/Line.php';
require_once __DIR__ . '/Tome.php';
require_once __DIR__ . '/Edition.php';
require_once __DIR__ . '/Serie.php';
require_once __DIR__ . '/Comment.php';
require_once __DIR__ . '/Users_list_carre.php';
require_once __DIR__ . '/Users_exclusions.php';
require_once __DIR__ . '/Useralbum.php';

/**
 * Logique metier des operations de fusion et de split du catalogue
 * (issue #54, lot 5 « fusions ») : fusion d'album en conservant certaines
 * editions (fusionDelete), fusion de deux editions (mergeEditions) et split
 * des editions d'un album vers un nouvel album (splitEdition), ainsi que le
 * chargement des donnees des ecrans associes.
 *
 * Le service ne lit jamais la requete (Bdo_Input, $_GET, $_POST, $_FILES) ni
 * la session, ne produit aucune sortie (echo, die, exit) et ne touche pas a
 * la vue : il recoit des scalaires et tableaux en parametres et retourne des
 * donnees structurees. Le controleur conserve le controle d'acces, la
 * reception des parametres, la garde CSRF, les echo, les redirections et le
 * rendu.
 *
 * Les messages retournes sont les lignes HTML autrefois affichees par le
 * controleur, dans le meme ordre, pour un affichage strictement identique.
 * Les appels aux modèles reproduisent la meme sequence que le controleur
 * (memes instances reutilisees) afin de garantir un comportement iso-fonctionnel.
 */
class AdminFusionService
{
    /** Fabrique de modèles, surchargeable par les tests. */
    private $modelFactory;

    /**
     * Dépendances injectables à défauts raisonnables (pattern AdminUserService).
     *
     * @param array $hooks surcharges de test : 'model' => callable recevant le
     *        nom de la classe modèle ('Tome', 'Edition', ...) et retournant une
     *        instance, à la place de new $class().
     */
    public function __construct($hooks = array())
    {
        $this->modelFactory = isset($hooks['model']) && is_callable($hooks['model'])
            ? $hooks['model']
            : function ($class) { return new $class(); };
    }

    /**
     * Instancie un modèle via la fabrique injectée (new $class() par défaut).
     */
    private function model($class)
    {
        return call_user_func($this->modelFactory, $class);
    }
    /**
     * Fusion d'album en conservant certaines editions (branche « update » de
     * fusionDelete) : renomme les couvertures des editions cochees, rattache
     * ces editions a l'album conserve, reporte commentaires, selections,
     * exclusions et references de collections, puis supprime l'album source.
     *
     * @return array 'messages' => lignes HTML a afficher dans l'ordre,
     *               'new_idtome' => identifiant de l'album conserve
     */
    public function fusionDelete ($old_idtome, $new_idtome, $chkEdition, $txtCouv)
    {
        $messages = array();

        $tome = $this->model('Tome');
        $tome->add_dataPaste("ID_TOME", $new_idtome);
        $tome->load();
        // on récupère l'id edition à remplacer pour les utilisateurs qui auraient encore l'ancien id_tome dans leur collection
        $new_idedition = $tome->ID_EDITION;
        $edition = $this->model('Edition');

        foreach ($chkEdition as $idedition) {
            // Modifie les couvertures
            $old_filename = $txtCouv[$idedition];
            if ($old_filename == "") {
                $new_filename = "";
            } else {
                $new_filename = "CV-" . sprintf("%06d", $new_idtome) . "-" . sprintf("%06d", $idedition) . substr($old_filename, -4);
                if (rename(BDO_DIR_COUV . $old_filename, BDO_DIR_COUV . $new_filename) === false) {
                    //TODO une fonction echo_utf8() qui fait tout ça :
                    $text = "Le fichier " . BDO_DIR_COUV . $old_filename . " ne peut pas être renommé.";
                    $messages[] = htmlentities($text, ENT_COMPAT, 'UTF-8') . "<br/>";
                    $text = "Le fichier " . BDO_DIR_COUV . $new_filename . " n'a donc pas été être créé.";
                    $messages[] = htmlentities($text, ENT_COMPAT, 'UTF-8') . "<br/>";
                }
            }
            // on met à jour l'édition
            //$nb =  $this->Edition->updateTome($idedition,$new_idtome,$new_filename);
            $edition->set_dataPaste(array(
                "ID_EDITION" => $idedition,
                "ID_TOME" => $new_idtome,
                "IMG_COUV" => $new_filename
            ));
            $edition->update();
            $messages[] = "Nombre de records modifi&eacute;es dans la table bd_edition : " . $edition->affected_rows . " <br />";
        }

        // Met à jour les commentaires
        $comment = $this->model('Comment');
        $nb = $comment->replaceIdTome($old_idtome, $new_idtome);

        $messages[] = "Nombre de records modifi&eacute;es dans la table users_comment : " . $nb . "<br />";

        // Met à jour les carres
        $usersListCarre = $this->model('Users_list_carre');
        $nb = $usersListCarre->replaceIdTome($old_idtome, $new_idtome);
        $messages[] = "Nombre de records modifi&eacute;es dans la table users_list_carre : " . $nb . "<br />";

        // Met à jour les exclusions
        $usersExclusions = $this->model('Users_exclusions');
        $nb = $usersExclusions->replaceIdTome($old_idtome, $new_idtome);
        $messages[] = "Nombre de records modifi&eacute;es dans la table users_exclusions : " . $nb . "<br />";

        $useralbum = $this->model('Useralbum');
        $nb = $useralbum->replaceEditionFromTome($old_idtome, $new_idedition);
        $messages[] = "Nombre de records modifi&eacute;es dans la table users_album : " . $nb . "<br />";
        // Efface les éditions et les couvertures correspondantes qui peuvent rester
        // on charge les éditions retantes de l'ancien tome
        $edition->load("c", " WHERE bd_tome.id_tome = " . intval($old_idtome));
        if (issetNotEmpty($edition->a_dataQuery)) {
            foreach ($edition->a_dataQuery as $editionRemaining) {

                if ($editionRemaining->IMG_COUV != '') {
                    $filename = $editionRemaining->IMG_COUV;
                    if (file_exists(BDO_DIR_COUV . $filename)) {
                        @unlink(BDO_DIR_COUV . $filename);
                        $messages[] = "Couverture effac&eacute;e pour l'&eacute;dition N°" . $editionRemaining->ID_EDITION . "<br />";
                    }
                }
            }
        }

        // vide la table bd_edition
        $edition->deleteTome($old_idtome);
        $messages[] = 'R&eacute;f&eacute;rence(s) &agrave; l\'album supprim&eacute;e(s) dans la table bd_edition<br />';

        $tome->add_dataPaste("ID_TOME", $old_idtome);
        $tome->delete();

        $messages[] = 'R&eacute;f&eacute;rence(s) &eagrave; l\'album supprim&eacute;e(s) dans la table bd_tome<br />';



        $nb = $useralbum->deleteTome($old_idtome);
        $messages[] = "Nombre de records supprim&eacute;s dans la table users_album : " . $nb . "<br />";

        return array('messages' => $messages, 'new_idtome' => $new_idtome);
    }

    /**
     * Donnees de l'ecran de fusion d'album (branche affichage de fusionDelete) :
     * informations de l'album a supprimer, de l'album de report eventuel,
     * listes d'éditions, puis URL et libelles de presentation de l'ecran
     * (autrefois assemblés par le controleur). Les cles sont celles attendues
     * par la vue.
     */
    public function getFusionDeleteViewData ($alb_id, $report_id)
    {
        // récupère les données principales
        $tome = $this->model('Tome');
        $tome->add_dataPaste("ID_TOME", $alb_id);
        $tome->load();

        // Détermine l'affichage des infos
        $scenaristes1 = ($tome->ID_SCENAR_ALT == 0) ? $tome->scpseudo : $tome->scpseudo . " / " . $tome->scapseudo;
        $dessinateurs1 = ($tome->ID_DESSIN_ALT == 0) ? $tome->depseudo : $tome->scdeeudo . " / " . $tome->deapseudo;
        $coloristes1 = ($tome->ID_COLOR_ALT == 0) ? $tome->copseudo : $tome->codeeudo . " / " . $tome->coapseudo;
        $edcollec1 = ($tome->NOM_COLLECTION == "<N/A>") ? $tome->NOM_EDITEUR : $tome->NOM_EDITEUR . " / " . $tome->NOM_COLLECTION;

        $data = array(
            "IDTOME" => $tome->ID_TOME,
            "TITRE" => $tome->TITRE_TOME,
            "TOME" => $tome->NUM_TOME,
            "SERIE" => $tome->NOM_SERIE,
            "SCENARISTES" => $scenaristes1,
            "DESSINATEURS" => $dessinateurs1,
            "COLORISTES" => $coloristes1,
            "EDCOLLEC" => $edcollec1,
        );

        $dbs_edition2 = null;
        $nb_editions2 = null;
        if ($report_id != "") {
            // récupère les données sur le nouveau tome
            $tome->add_dataPaste("ID_TOME", $report_id);
            $tome->load();

            // Détermine l'affichage des infos
            $scenaristes2 = ($tome->ID_SCENAR_ALT == 0) ? $tome->scpseudo : $tome->scpseudo . " / " . $tome->scapseudo;
            $dessinateurs2 = ($tome->ID_DESSIN_ALT == 0) ? $tome->depseudo : $tome->scdeeudo . " / " . $tome->deapseudo;
            $coloristes2 = ($tome->ID_COLOR_ALT == 0) ? $tome->copseudo : $tome->codeeudo . " / " . $tome->coapseudo;
            $edcollec2 = ($tome->NOM_COLLECTION == "<N/A>") ? $tome->NOM_EDITEUR : $tome->NOM_EDITEUR . " / " . $tome->NOM_COLLECTION;

            $data = array_merge($data, array(
                "IDTOME2" => $tome->ID_TOME,
                "TITRE2" => $tome->TITRE_TOME,
                "TOME2" => $tome->NUM_TOME,
                "SERIE2" => $tome->NOM_SERIE,
                "SCENARISTES2" => $scenaristes2,
                "DESSINATEURS2" => $dessinateurs2,
                "COLORISTES2" => $coloristes2,
                "EDCOLLEC2" => $edcollec2,
            ));

            // Affiche les informations relatives aux différentes éditions
            $edition2 = $this->model('Edition');
            $dbs_edition2 = $edition2->load("c", " WHERE bd_tome.id_tome = " . intval($report_id));

            $nb_editions2 = count($dbs_edition2->a_dataQuery);
        }

        // Affiche les informations relatives aux différentes éditions
        $edition = $this->model('Edition');
        $dbs_edition = $edition->load("c", " WHERE bd_tome.id_tome = " . intval($alb_id));

        $data["dbs_edition"] = $dbs_edition;
        $data["dbs_edition2"] = $dbs_edition2;
        $data["NBEDITIONS"] = count($dbs_edition->a_dataQuery);
        $data["NBEDITIONS2"] = $nb_editions2;

        // URL et libellés de présentation de l'écran
        $data["REFRESHPAGE"] = "fusiondelete?alb_id=" . $alb_id;
        $data["URLRETOURFICHE"] = BDO_URL . "admin/editalbum?alb_id=" . $alb_id;
        $data["ACTIONNAME"] = "Transf&eacute;rer les &eacute;ditions et effacer l'album";
        $data["URLACTION"] = BDO_URL . "admin/fusiondelete?act=update";
        $data["PAGETITLE"] = "Admin : delete / fusion";

        return $data;
    }

    /**
     * Fusion de deux editions (branche « merge » confirmee de mergeEditions) :
     * supprime la couverture de l'edition source, reporte les references de
     * collections vers l'edition conservee puis supprime l'edition source.
     *
     * @return array 'messages' => lignes HTML a afficher dans l'ordre
     */
    public function mergeEditions ($source_id, $dest_id)
    {
        $messages = array();

        $edition = $this->model('Edition');
        // Récupère les données de l'edition à mettre à jour (de destination)
        $edition->add_dataPaste("ID_EDITION", $source_id);
        $edition->load();
        // Efface les éditions et les couvertures correspondantes
        if ($edition->IMG_COUV != '') {
            $filename = $edition->IMG_COUV;
            if (file_exists(BDO_DIR_COUV . $filename)) {
                @unlink(BDO_DIR_COUV . $filename);
                $messages[] = "Couverture effac&eacute;e pour l'&eacute;dition N" . $edition->ID_EDITION . "<br />";
            }
        }

        $useralbum = $this->model('Useralbum');
        $useralbum->replaceEditionFromEdition($source_id, $dest_id);
        $messages[] = 'R&eacute;f&eacute;rence(s) &agrave; l\'&eacute;dition modifi&eacute;e(s) dans la table users_album<br />';


        // vide la table bd_edition
        $edition->delete();
        $messages[] = 'R&eacute;f&eacute;rence(s) &agrave; l\'album supprim&eacute;e(s) dans la table bd_edition<br />';

        return array('messages' => $messages);
    }

    /**
     * Donnees de l'ecran de comparaison de deux editions (branche affichage de
     * mergeEditions) : valeurs par defaut puis remplissage des deux cotes, message
     * d'erreur et URL de navigation de l'ecran (autrefois assemblés par le
     * controleur). Les cles sont celles attendues par la vue.
     *
     * @param string|array $error valeur brute du parametre « error » lue par le
     *        controleur, utilisee pour le message d'erreur le cas echeant
     */
    public function getMergeEditionsViewData ($source_id, $dest_id, $error = '')
    {
        $edition = $this->model('Edition');

        // valeurs par défaut, utilisées quand une édition n'est pas renseignée ou introuvable
        $data = array(
            "EDITIONID1" => "", "EDITIONID2" => "",
            "EAN1" => "", "EAN2" => "",
            "ISBN1" => "", "ISBN2" => "",
            "TOMEID1" => "", "TOMEID2" => "",
            "TITRE1" => "", "TITRE2" => "",
            "IDSERIE1" => "", "IDSERIE2" => "",
            "SERIE1" => "", "SERIE2" => "",
            "TOME1" => "", "TOME2" => "",
            "IDGENRE1" => "", "IDGENRE2" => "",
            "GENRE1" => "", "GENRE2" => "",
            "IDSCENAR1" => "", "IDSCENAR2" => "",
            "SCENAR1" => "", "SCENAR2" => "",
            "IDSCENARALT1" => "", "IDSCENARALT2" => "",
            "SCENARALT1" => "", "SCENARALT2" => "",
            "IDEDIT1" => "", "IDEDIT2" => "",
            "EDIT1" => "", "EDIT2" => "",
            "IDDESS1" => "", "IDDESS2" => "",
            "DESS1" => "", "DESS2" => "",
            "IDDESSALT1" => "", "IDDESSALT2" => "",
            "DESSALT1" => "", "DESSALT2" => "",
            "IDCOLOR1" => "", "IDCOLOR2" => "",
            "COLOR1" => "", "COLOR2" => "",
            "IDCOLORALT1" => "", "IDCOLORALT2" => "",
            "COLORALT1" => "", "COLORALT2" => "",
            "IDCOLL1" => "", "IDCOLL2" => "",
            "COLL1" => "", "COLL2" => "",
            "DTEPAR1" => "", "DTEPAR2" => "",
            "URLIMAGE1" => BDO_URL_IMAGE . "couv/default.png",
            "URLIMAGE2" => BDO_URL_IMAGE . "couv/default.png",
            "HISTOIRE1" => "", "HISTOIRE2" => "",
            "DESCRIPTED1" => "", "DESCRIPTED2" => "",
            "SOURCEID" => "", "DESTID" => "",
            "NBUSERS1" => "0", "NBUSERS2" => "0",
            "ERRORMESSAGE" => ""
        );

        // REMPLISSAGE PARTIE GAUCHE
        $edition1_loaded = false;
        if ($source_id > 0) {
            $edition->add_dataPaste("ID_EDITION", $source_id);
            $edition->load();
            $edition1_loaded = (1 == $edition->dbSelect->nbLineResult);
        }

        if ($edition1_loaded) {
            // récupère le nombre d'utilisateurs
            $nb_users1 = $edition->NBR_USER_ID;

            // Determine l'URL image
            if (!$edition->IMG_COUV) {
                $url_image1 = BDO_URL_IMAGE . "couv/default.png";
            } else {
                $url_image1 = BDO_URL_IMAGE . "couv/" . $edition->IMG_COUV;
            }
            $data = array_merge($data, array(
                "EDITIONID1" => $edition->ID_EDITION,
                "EAN1" => $edition->EAN_EDITION,
                "ISBN1" => $edition->ISBN_EDITION,
                "TOMEID1" => $edition->ID_TOME,
                "TITRE1" => $edition->TITRE_TOME,
                "IDSERIE1" => $edition->ID_SERIE,
                "SERIE1" => $edition->NOM_SERIE,
                "TOME1" => $edition->NUM_TOME,
                "IDGENRE1" => $edition->ID_GENRE,
                "GENRE1" => $edition->NOM_GENRE,
                "IDSCENAR1" => $edition->ID_SCENAR,
                "SCENAR1" => $edition->scpseudo,
                "IDSCENARALT1" => $edition->ID_SCENAR_ALT,
                "SCENARALT1" => $edition->scapseudo,
                "IDEDIT1" => $edition->ID_EDITEUR,
                "EDIT1" => $edition->NOM_EDITEUR,
                "IDDESS1" => $edition->ID_DESSIN,
                "DESS1" => $edition->depseudo,
                "IDDESSALT1" => $edition->ID_DESSIN_ALT,
                "DESSALT1" => $edition->deapseudo,
                "IDCOLOR1" => $edition->ID_COLOR,
                "COLOR1" => $edition->copseudo,
                "IDCOLORALT1" => $edition->ID_COLOR_ALT,
                "COLORALT1" => $edition->coapseudo,
                "IDCOLL1" => $edition->ID_COLLECTION,
                "COLL1" => $edition->NOM_COLLECTION,
                "DTEPAR1" => $edition->DATE_PARUTION_EDITION,
                "URLIMAGE1" => $url_image1,
                "HISTOIRE1" => $edition->HISTOIRE ?? "",
                "DESCRIPTED1" => $edition->COMMENT_EDITION,
                "SOURCEID" => $edition->ID_EDITION,
                "NBUSERS1" => $nb_users1,
            ));
        }

        //REMPLISSAGE DE LA PARTIE DROITE
        $edition2_loaded = false;
        if ($dest_id > 0) {
            // récupère le nombre d'utilisateurs

            $edition->add_dataPaste("ID_EDITION", $dest_id);
            $edition->load();
            $edition2_loaded = (1 == $edition->dbSelect->nbLineResult);
        }

        if ($edition2_loaded) {
            $nb_users2 = $edition->NBR_USER_ID;


            // Determine l'URL image
            if (!$edition->IMG_COUV) {
                $url_image2 = BDO_URL_IMAGE . "couv/default.png";
            } else {
                $url_image2 = BDO_URL_IMAGE . "couv/" . $edition->IMG_COUV;
            }
            $data = array_merge($data, array(
                "EDITIONID2" => $edition->ID_EDITION,
                "EAN2" => $edition->EAN_EDITION,
                "ISBN2" => $edition->ISBN_EDITION,
                "TOMEID2" => $edition->ID_TOME,
                "TITRE2" => $edition->TITRE_TOME,
                "IDSERIE2" => $edition->ID_SERIE,
                "SERIE2" => $edition->NOM_SERIE,
                "TOME2" => $edition->NUM_TOME,
                "IDGENRE2" => $edition->ID_GENRE,
                "GENRE2" => $edition->NOM_GENRE,
                "IDSCENAR2" => $edition->ID_SCENAR,
                "SCENAR2" => $edition->scpseudo,
                "IDSCENARALT2" => $edition->ID_SCENAR_ALT,
                "SCENARALT2" => $edition->scapseudo,
                "IDEDIT2" => $edition->ID_EDITEUR,
                "EDIT2" => $edition->NOM_EDITEUR,
                "IDDESS2" => $edition->ID_DESSIN,
                "DESS2" => $edition->depseudo,
                "IDDESSALT2" => $edition->ID_DESSIN_ALT,
                "DESSALT2" => $edition->deapseudo,
                "IDCOLOR2" => $edition->ID_COLOR,
                "COLOR2" => $edition->copseudo,
                "IDCOLORALT2" => $edition->ID_COLOR_ALT,
                "COLORALT2" => $edition->coapseudo,
                "IDCOLL2" => $edition->ID_COLLECTION,
                "COLL2" => $edition->NOM_COLLECTION,
                "DTEPAR2" => $edition->DATE_PARUTION_EDITION,
                "URLIMAGE2" => $url_image2,
                "HISTOIRE2" => $edition->HISTOIRE ?? "",
                "DESCRIPTED2" => $edition->COMMENT_EDITION,
                "DESTID" => $edition->ID_EDITION,
                "NBUSERS2" => $nb_users2,
            ));
        }

        // Message d'erreur et URL de navigation de l'écran
        $error_msg = array(
            0 => "Edition &agrave; supprimer non d&eacute;finie",
            1 => "Edition &agrave; garder non d&eacute;finie",
            2 => "Edition &agrave; garder et &agrave; supprimer identiques"
        );
        if (isset($error_msg[$error])) {
            $data["ERRORMESSAGE"] = $error_msg[$error];
        }
        $data["URLEDITION1"] = BDO_URL . "admin/editedition?edition_id=" . $source_id;
        $data["URLEDITION2"] = BDO_URL . "admin/editedition?edition_id=" . $dest_id;
        $data["URLREFRESH"] = BDO_URL . "admin/mergeeditions";
        $data["URLECHANGE"] = BDO_URL . "admin/mergeeditions?source_id=$dest_id&dest_id=$source_id";
        $data["URLFUSION"] = BDO_URL . "admin/mergeeditions?act=merge&source_id=$source_id&dest_id=$dest_id";

        return $data;
    }

    /**
     * Parametres de la page de confirmation de fusion d'editions (branche
     * « merge » non confirmee de mergeEditions) : titre, question,
     * avertissement, champs caches et URL d'action/annulation. Le controleur
     * passe ce tableau a renderAdminConfirmation(), qui reste dans le
     * controleur.
     */
    public function getMergeEditionsConfirmationParams ($source_id, $dest_id)
    {
        return array(
            'title' => 'Fusion d\'&eacute;ditions',
            'question' => 'Fusionner l\'&eacute;dition n&deg;' . $source_id . ' (supprim&eacute;e) dans l\'&eacute;dition n&deg;' . $dest_id . ' (conserv&eacute;e) ?',
            'warning' => 'L\'&eacute;dition n&deg;' . $source_id . ' sera d&eacute;finitivement supprim&eacute;e. Si elle est l\'&eacute;dition par d&eacute;faut, n\'oubliez pas de red&eacute;finir une &eacute;dition par d&eacute;faut pour l\'album concern&eacute;.',
            'fields' => array(
                'conf' => 'ok',
                'source_id' => $source_id,
                'dest_id' => $dest_id
            ),
            'action' => BDO_URL . "admin/mergeeditions?act=merge",
            'cancel' => BDO_URL . "admin/mergeeditions?source_id=$source_id&dest_id=$dest_id",
            'button' => 'Fusionner'
        );
    }

    /**
     * Split des editions d'un album vers un nouvel album (branche « update » de
     * splitEdition) : cree le nouvel album dans la serie cible en copiant les
     * informations de l'album source, renomme les couvertures des editions
     * cochees, les rattache au nouvel album en designant la premiere comme
     * edition par defaut.
     *
     * @return array 'messages' => lignes HTML a afficher dans l'ordre,
     *               'new_tome_id' => identifiant du nouvel album cree
     */
    public function splitEdition ($old_tome_id, $new_serie_id, $chkEdition, $txtCouv)
    {
        $messages = array();

        // Récupère le genre de la nouvelle série
        $serie = $this->model('Serie');
        $serie->set_dataPaste(array("ID_SERIE" => $new_serie_id));
        $serie->load();

        $id_genre = $serie->ID_GENRE;

        // création du nouvel album dans la base bd_tome
        $tome = $this->model('Tome');
        $tome->set_dataPaste(array("ID_TOME" => $old_tome_id));
        $tome->load();
        $newTome = $this->model('Tome');
        $newTome->set_dataPaste(array(
            "TITRE" => $tome->TITRE_TOME,
            "NUM_TOME" => $tome->NUM_TOME,
            "ID_GENRE" => $id_genre,
            "ID_SERIE" =>  $new_serie_id,
            "ID_SCENAR" => $tome->ID_SCENAR,
            "ID_SCENAR_ALT"  => $tome->ID_SCENAR_ALT,
            "ID_DESSIN"  => $tome->ID_DESSIN,
            "ID_DESSIN_ALT"  => $tome->ID_DESSIN_ALT,
            "ID_COLOR"  => $tome->ID_COLOR,
            "ID_COLOR_ALT"=> $tome->ID_COLOR_ALT,
            "FLG_INT" => $tome->FLG_INT_TOME,
            "FLG_TYPE" => $tome->FLG_TYPE_TOME,
            "PRIX_BDNET" => $tome->PRIX_BDNET,
            "HISTOIRE" => $tome->HISTOIRE_TOME
        ));


        $newTome->update();


        // récupère la valeur du dernier album inséré
        $new_tome_id = $newTome->ID_TOME;

        $messages[] = "new tome:" . $new_tome_id . "<br>";

        // transfère les éditions à transférer sur le nouvel album
        // et prend la première édition comme édition par défaut
        $flg_edition = "O";
        $edition = $this->model('Edition');
        foreach ($chkEdition as $idedition) {

            // si une couverture existe, son nom est modifié
            $old_filename = $txtCouv[$idedition];
            if ($old_filename == "")
            {
                $new_filename = "";
            }else{
                $new_filename = "CV-" . sprintf("%06d", $new_tome_id) . "-" . sprintf("%06d", $idedition) . substr($old_filename, -4);
                $messages[] = "renomme $old_filename en $new_filename<br>";
                rename(BDO_DIR_COUV . $old_filename, BDO_DIR_COUV . $new_filename);
            }

            if ($flg_edition == "O") //première édition comme édition par défaut
            {
                // renseigne cette edition comme defaut pour bd_tome
                $newTome->add_dataPaste("ID_EDITION" , $idedition);
                $newTome->update();
                $flg_edition = "N";

            }
            $edition->set_dataPaste(array("ID_EDITION" => $idedition));
            $edition->load();
            // Transfère les éditions sélectionnées sous le nouvel albums
            $edition->set_dataPaste(array(
               "ID_TOME" => $new_tome_id,
                "IMG_COUV" => $new_filename
            ));

            $edition->update();
            $messages[] = "Nombre de records modifi&eactue;es dans la table bd_edition : " . $edition->affected_rows . "<br>";
        }

        return array('messages' => $messages, 'new_tome_id' => $new_tome_id);
    }

    /**
     * Donnees de l'ecran de split d'un album (branche affichage de
     * splitEdition) : informations de l'album, liste de ses editions puis URL
     * et libelles de presentation de l'ecran (autrefois assemblés par le
     * controleur). Les cles sont celles attendues par la vue.
     */
    public function getSplitEditionViewData ($alb_id)
    {
        $tome = $this->model('Tome');
        $tome->set_dataPaste(array("ID_TOME" => $alb_id));
        $tome->load();

        $id_edition = $tome->ID_EDITION;

        // Détermine l'affichage des infos
        $scenaristes1 = ($tome->ID_SCENAR_ALT == 0) ? stripslashes($tome->scpseudoscpseudo) : stripslashes($tome->scpseudo) . " / " . stripslashes($tome->scapseudo);
        $dessinateurs1 = ($tome->ID_DESSIN_ALT  == 0) ? stripslashes($tome->depseudo) : stripslashes($tome->depseudo) . " / " . stripslashes($tome->deapseudo);
        $coloristes1 = ($tome->ID_COLOR_ALT == 0) ? stripslashes($tome->copseudo) : stripslashes($tome->copseudo) . " / " . stripslashes($tome->coapseudo);
        $edcollec1 = ($tome->NOM_COLLECTION == "<N/A>") ? stripslashes($tome->NOM_EDITION) : stripslashes($tome->NOM_EDITION) . " / " . stripslashes($tome->NOM_COLLECTION);

        $data = array(
            "IDTOME" => $tome->ID_TOME,
            "TITRE" => stripslashes($tome->TITRE_TOME),
            "SERIEID" => $tome->ID_SERIE,
            "SERIE" => stripslashes($tome->NOM_SERIE),
            "TOME" => $tome->NUM_TOME,
            "SCENARISTES" => $scenaristes1,
            "DESSINATEURS" => $dessinateurs1,
            "COLORISTES" => $coloristes1,
            "EDCOLLEC" => $edcollec1,
        );

        // Affiche les informations relatives aux différentes éditions sauf celle par defaut
        $edition = $this->model('Edition');
        $dbs_edition = $edition->load("c", "where PROP_STATUS not in ('0','99','98') and bd_tome.id_tome =" . $alb_id);

        $data["dbs_edition"] = $dbs_edition;
        $data["DEFAULT_EDITION"] = $id_edition;

        // URL et libellés de présentation de l'écran
        $data["URLRETOURFICHE"] = BDO_URL . "admin/editalbum?alb_id=" . $alb_id;
        $data["ACTIONNAME"] = "Effectuer les modifications";
        $data["URLACTION"] = BDO_URL . "admin/splitedition?act=update";

        return $data;
    }
}
