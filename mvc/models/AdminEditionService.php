<?php

/**
 * Fiches d'édition et d'album de l'administration (issue #54, lot 1 « éditions »).
 *
 * Porte la logique métier précédemment située dans Admin::editEdition() et
 * Admin::editAlbum() : mise à jour / création / suppression / activation
 * d'éditions et d'albums, upload et téléchargement de couvertures,
 * redimensionnement d'image, règles ISBN/EAN.
 *
 * Le service ne lit jamais la requête (Bdo_Input, $_GET, $_POST, $_FILES,
 * $_SESSION) : le contrôleur lui passe des scalaires ou tableaux en paramètres,
 * dont l'identifiant de l'utilisateur validateur. Il ne fait ni echo ni die ni
 * exit et ne touche pas à la vue : il retourne des données structurées et le
 * contrôleur effectue les echo, redirections et rendus.
 *
 * Format de retour des méthodes de mutation :
 *   'error'       => chaîne à echo puis exit() (règle métier ou import de couverture)
 *   'silent_exit' => true si le contrôleur doit exit() sans message (erreur modèle)
 *   'messages'    => liste de chaînes à echo dans l'ordre (GetMetaTag inclus)
 *   'exit'        => true si le contrôleur doit exit() après les echo
 */
class AdminEditionService
{
    private $edition;
    private $tome;
    private $serie;

    /**
     * Dépendances injectables (doublures de test possibles) ; par défaut les
     * vrais modèles Edition / Tome / Serie sont instanciés.
     */
    public function __construct ($edition = null, $tome = null, $serie = null)
    {
        if ($edition === null) {
            require_once __DIR__ . '/Edition.php';
            $edition = new Edition();
        }
        if ($tome === null) {
            require_once __DIR__ . '/Tome.php';
            $tome = new Tome();
        }
        if ($serie === null) {
            require_once __DIR__ . '/Serie.php';
            $serie = new Serie();
        }
        $this->edition = $edition;
        $this->tome = $tome;
        $this->serie = $serie;
    }

    // --------------------------------------------- règles ISBN / EAN

    /**
     * Règles ISBN/EAN du formulaire (ex Admin::getIsbnEanFormData()).
     * Reçoit les valeurs brutes des champs en paramètres. Retourne toujours les
     * quatre clés de données plus 'error' (null, ou le message à echo puis
     * exit() lorsque « Sans ISBN ou EAN » est coché avec ISBN/EAN renseigné).
     */
    public function getIsbnEanFormData ($ean, $isbn, $flagSansIsbnEan, $flagEanIsbnIdentique)
    {
        $ean = trim($ean);
        $isbn = trim($isbn);
        $sansIsbnEan = $flagSansIsbnEan == "1";

        $error = null;
        if ($sansIsbnEan && ($ean !== '' || $isbn !== '')) {
            $error = "Erreur : la case « Sans ISBN ou EAN » ne peut être cochée que si les champs ISBN et EAN sont vides.";
        }

        return array(
            'error' => $error,
            'FLAG_SANS_ISBN_EAN' => $sansIsbnEan ? "1" : "",
            'FLAG_EAN_ISBN_IDENTIQUE' => ($flagEanIsbnIdentique == "1") ? "1" : "",
            'EAN' => $ean,
            'ISBN' => $isbn
        );
    }

    // --------------------------------------------- couvertures

    /**
     * Miroir de imgCouvFromForm() (inc/function.inc.php) : upload de la
     * couverture depuis le formulaire. Reçoit le chemin temporaire du fichier
     * en paramètre (le service ne lit pas $_FILES) et retourne un tableau
     * structuré au lieu de echo/exit : 'img_couv' en succès, 'error' (HTML à
     * echo puis exit) ou 'silent_exit' sinon.
     */
    private function importCoverFromForm ($tmpName, $lid_tome, $lid_edition)
    {
        $imageproperties = getimagesize($tmpName);
        $imagetype = $imageproperties[2];

        $newfilename = "CV-" . sprintf("%06d", $lid_tome) . "-" . sprintf("%06d", $lid_edition);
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
            case IMAGETYPE_WEBP:
                $newfilename .= ".webp";
                break;
            default:
                return array('error' => '<META http-equiv="refresh" content="5; URL=javascript:history.go(-1)">Seul des fichiers PNG, JPEG ou GIF peuvent &ecirc;tre charg&eacute;s. Vous allez &ecirc;tre redirig&eacute;.');
        }

        //move_uploaded_file fait un copy(), mais en plus il vérifie que le fichier est bien un upload
        //et pas un fichier local (genre constante.php, au hasard)
        if (!move_uploaded_file($tmpName, BDO_DIR_COUV . $newfilename)) {
            return array('error' => '<META http-equiv="refresh" content="5; URL=javascript:history.go(-1)">Erreur lors de l\'envoi de l\'image au serveur. Vous allez &ecirc;tre redirig&eacute;.');
        }
        return array('img_couv' => $newfilename);
    }

    /**
     * Miroir de imgCouvFromUrl2() (inc/function.inc.php) : téléchargement de
     * la couverture depuis une URL. Mêmes conventions de retour que
     * importCoverFromForm().
     */
    private function importCoverFromUrl ($url, $lid_tome, $lid_edition)
    {
        if (empty($url)) {
            return array('error' => '<META http-equiv="refresh" content="5; URL=javascript:history.go(-1)">URL image incompl&egrave;te. Vous allez &ecirc;tre redirig&eacute;.');
        }
        // Récupère l'image
        $avatar_data = file_get_contents($url);

        $tmp_filename = tempnam(BDO_DIR_UPLOAD, uniqid(rand()) . '-');
        $save = file_put_contents($tmp_filename,$avatar_data);
        $mime_type = mime_content_type($tmp_filename);

        // Check la validité de l'image
        if (!preg_match('#image.([a-z]+)#i', $mime_type, $file_data2)) {
            $error = true;
            return array('error' => '<META http-equiv="refresh" content="5; URL=javascript:history.go(-1)">Erreur lors du t&eacute;l&eacute;chargement de l\'image. Vous allez &ecirc;tre redirig&eacute;.');
        }
        $avatar_filetype = $file_data2[1];
         // newfilemname
        if (!($imgtype = check_image_type($avatar_filetype, $error))) {
            return array('silent_exit' => true);
        }
        $newfilename = "CV-" . sprintf("%06d", $lid_tome) . "-" . sprintf("%06d", $lid_edition) . $imgtype;

        // si le fichier existe, on l'efface
        if (file_exists(BDO_DIR_COUV . "$newfilename")) {
            unlink(BDO_DIR_COUV . "$newfilename");
        }

        // copie le fichier temporaire dans le repertoire image
        $send = copy($tmp_filename, BDO_DIR_COUV . "$newfilename");
        unlink($tmp_filename);
        return array('img_couv' => $newfilename);
    }

    /**
     * Résolution de la couverture pour les branches update/append d'une
     * édition : fichier uploadé, sinon URL, sinon chaîne vide.
     */
    private function resolveCoverImage ($uploadTmpName, $fileUrl, $lid_tome, $lid_edition)
    {
        if (is_file($uploadTmpName)) {// un fichier à uploader
            return $this->importCoverFromForm($uploadTmpName, $lid_tome, $lid_edition);
        } else if (preg_match('/^(https?:\/\/)?([\w\-\.]+)\:?([0-9]*)\/(.*)$/', $fileUrl, $url_ary)) { // un fichier à télécharger
            return $this->importCoverFromUrl($url_ary[0], $lid_tome, $lid_edition);
        }
        return array('img_couv' => '');
    }

    /**
     * Redimensionnement de la couverture d'une édition (ex
     * Admin::resize_edition_image()). Instance Edition fraîche, comme le
     * loadModel() de l'original. Retourne 'messages' (chaînes à echo dans
     * l'ordre) et 'img_couv'.
     */
    public function resizeEditionImage ($id_edition, $imagedir)
    {
        $messages = array();
        $img_couv = null;

        //Redimensionnement : à revoir
        //*****************
        // cherche les infos de cette édition
        require_once __DIR__ . '/Edition.php';
        $edition = new Edition();
        $edition->set_dataPaste(array("ID_EDITION" => $id_edition));
        $edition->load();


        $id_tome = $edition->ID_TOME;
        $url_img = $edition->IMG_COUV;


        if ($url_img == '') {
            $messages[] = "error : no image in database<br/>";
            return array('messages' => $messages, 'img_couv' => $img_couv);
        }

        $newfilename = $url_img;

        $max_size = 720;

        //if ($_SERVER["SERVER_NAME"] != 'localhost')
        $imageproperties = getimagesize($imagedir . $newfilename);
        //else $imageproperties = false;

        if ($imageproperties != false) {
            $imagetype = $imageproperties[2];
            $imagelargeur = $imageproperties[0];
            $imagehauteur = $imageproperties[1];

            //Détermine s'il y a lieu de redimensionner l'image
            if ((($imagelargeur > $imagehauteur) && ($imagehauteur > $max_size)) || (($imagelargeur <= $imagehauteur) & ($imagelargeur > $max_size))) {

                if ($imagelargeur < $imagehauteur) {
                    // image de type panorama : on limite la largeur à 128
                    $new_w = $max_size;
                    $new_h = round($imagehauteur * $max_size / $imagelargeur);
                } else {
                    // imahe de type portrait : on limite la hauteur au maxi
                    $new_h = $max_size;
                    $new_w = round($imagelargeur * $max_size / $imagehauteur);
                }
            } else {
                $new_h = $imagehauteur;
                $new_w = $imagelargeur;
            }

            $new_image = imagecreatetruecolor($new_w, $new_h);

            switch ($imagetype) {
                case "1":
                    $source = imagecreatefromgif($imagedir . $newfilename);
                    break;

                case "2":
                    $source = imagecreatefromjpeg($imagedir . $newfilename);
                    break;

                case "3":
                    $source = imagecreatefrompng($imagedir . $newfilename);
                    break;

                case "6":
                    $source = imagecreatefrombmp($imagedir . $newfilename);
                    break;

                case IMAGETYPE_WEBP:
                    $source = imagecreatefromwebp($imagedir . $newfilename);
                    break;

            }

            imagecopyresampled($new_image, $source, 0, 0, 0, 0, $new_w, $new_h, $imagelargeur, $imagehauteur);

            switch ($imagetype) {
                case "2":
                    unlink($imagedir . $newfilename);
                    imagejpeg($new_image, $imagedir . $newfilename, 100);
                    break;

                case "1":
                case "3":
                case "6":
                case IMAGETYPE_WEBP:
                    unlink($imagedir . $newfilename);
                    $extension = $imagetype == 18 ? 4 : 3;
                    $img_couv = substr($newfilename, 0, strlen($newfilename) - $extension) . "jpg";
                    imagejpeg($new_image, $imagedir . $img_couv, 100);
                    $edition->set_dataPaste(array("IMG_COUV" => $img_couv));
                    $edition->update();
            }

            $messages[] = "$new_w, $new_h, $imagelargeur, $imagehauteur<br />";
            $messages[] = "Image redimensionnée<br />";
            return array('messages' => $messages, 'img_couv' => $img_couv);
        }

        $messages[] = "error : no image properties <br/>";
        return array('messages' => $messages, 'img_couv' => "");
    }

    // --------------------------------------------- éditions (Admin::editEdition)

    /**
     * Branche « update » de editEdition : mise à jour d'une édition, couverture
     * éventuelle puis redimensionnement à la demande.
     */
    public function updateEdition ($input)
    {
        $tome_id = $input['tome_id'];
        $edition_id = $input['edition_id'];

        $isbnEanFormData = $this->getIsbnEanFormData($input['ean'], $input['isbn'], $input['flag_sans_isbn_ean'], $input['flag_ean_isbn_identique']);
        if ($isbnEanFormData['error'] !== null) {
            return array('error' => $isbnEanFormData['error']);
        }

        $cover = $this->resolveCoverImage($input['upload_tmp_name'], $input['file_url'], $tome_id, $edition_id);
        if (isset($cover['error'])) {
            return array('error' => $cover['error']);
        }
        if (!empty($cover['silent_exit'])) {
            return array('silent_exit' => true);
        }
        $img_couv = $cover['img_couv'];

        // vérifie si l'image et temporaire et que la proposition est validée => on copie l'image
        if ($input['flag_dte_parution'] != "1")
            $txtDateParution = Bdo_Date::completeDate($input['date_parution']);
        else
            $txtDateParution = '';

        $this->edition->set_dataPaste(array(
            "ID_EDITION" => $edition_id,
            'DTE_PARUTION' => $txtDateParution,
            'FLAG_DTE_PARUTION' => (($input['flag_dte_parution'] == "1") ? "1" : ""),
            'FLAG_SANS_ISBN_EAN' => $isbnEanFormData['FLAG_SANS_ISBN_EAN'],
            'FLAG_EAN_ISBN_IDENTIQUE' => $isbnEanFormData['FLAG_EAN_ISBN_IDENTIQUE'],
            'ID_EDITEUR' => $input['editeur_id'],
            'ID_COLLECTION' => $input['collec_id'],
            'EAN' => $isbnEanFormData['EAN'],
            'ISBN' => $isbnEanFormData['ISBN'],
            'COMMENT' => $input['comment'],
            "FLG_TT" => (($input['chk_tt'] == "checkbox") ? "O" : "N"),
            "VALIDATOR" => $input['validator_id'],
            "VALID_DTE" => date('d/m/Y H:i:s'),
            "FLG_EXPLICIT" => $input['explicit']
        ));


        // vérifie si la couverture a été changée
        if ($img_couv != '') {
            $this->edition->set_dataPaste(array("IMG_COUV" => $img_couv));
        }
        $this->edition->update();
        if (issetNotEmpty($this->edition->error)) {
            return array('silent_exit' => true);
        }

        $messages = array('Mise &agrave; jour effectu&eacute;e dans la table bd_edition<br />');

        // On rajoute un redimensionnement si le correcteur l'a voulu
        if ($input['chk_resize'] == "checked") {
            $resize = $this->resizeEditionImage(intval($edition_id), BDO_DIR_COUV);
            $messages = array_merge($messages, $resize['messages']);
        }

        $redirection = BDO_URL . "admin/editalbum?alb_id=" . $input['tome_id_raw'];
        $messages[] = GetMetaTag(1, "L'&eacute;dition a &eacute;t&eacute; mise &agrave; jour", $redirection);

        return array('messages' => $messages, 'exit' => true);
    }

    /**
     * Branche « delete » confirmée de editEdition : effacement de la couverture
     * puis de l'édition.
     */
    public function deleteEdition ($edition_id)
    {
        $messages = array();

        // Determine s'il y a lieu d'effacer l'image
        $this->edition->set_dataPaste(array("ID_EDITION" => $edition_id));
        $this->edition->load();
        $url_img = $this->edition->IMG_COUV;
        $id_tome = $this->edition->ID_TOME;
        if ($url_img != '') {
            $filename = $url_img;
            if (file_exists(BDO_DIR_COUV . "$filename")) {
                unlink(BDO_DIR_COUV . "$filename");
                $messages[] = "Couverture effac&eactue;e<br />";
            }
        }

        // Efface l'édition de la base
        $this->edition->delete();

        $redirection = BDO_URL . "admin/editalbum?alb_id=" . $id_tome;
        $messages[] = GetMetaTag(1, "L'&eacute;dition a &eacute;t&eacute; &eacute;ffac&eacute;e de la base", $redirection);

        return array('messages' => $messages, 'exit' => true);
    }

    /**
     * Branche « autorize » de editEdition : activation d'une édition proposée,
     * avec copie de l'image temporaire dans le répertoire des couvertures.
     */
    public function autorizeEdition ($edition_id, $validator_id)
    {
        // Commence par activer l'édition dans la base
        $this->edition->set_dataPaste(array(
            "ID_EDITION" => $edition_id));
        $this->edition->load();
        $prop_img = $this->edition->IMG_COUV;
        $this->edition->set_dataPaste(array(
            "PROP_STATUS" => "1",
            "VALIDATOR" => $validator_id,
            "VALID_DTE" => date('d/m/Y H:i:s')
        ));
        $this->edition->update();

        // vérifit l'image
        if (substr($prop_img, 0, 3) == "tmp") {
            $newfilename = "CV-" . sprintf("%06d", $this->edition->ID_TOME) . "-" . sprintf("%06d", $this->edition->ID_EDITION);
            $strLen = strlen($prop_img);
            $newfilename .= substr($prop_img, $strLen - 4, $strLen);
            @copy(BDO_DIR_UPLOAD . $prop_img, BDO_DIR_COUV . $newfilename);
            @unlink(BDO_DIR_UPLOAD . $prop_img);

            // met à jour la référence au fichier dans la table bd_edition
            $this->edition->set_dataPaste(array("IMG_COUV" => $newfilename));
            $this->edition->update();
        }

        $messages = array(GetMetaTag(1, "L'&eacute;dition a &eacute;t&eacute; activ&eacute;e", BDO_URL . "admin/editalbum?alb_id=" . $this->edition->ID_TOME));
        return array('messages' => $messages, 'exit' => true);
    }

    /**
     * Branche « new » de editEdition : titre de l'album parent et réglage
     * « sans ISBN/EAN » de la série pour le formulaire de nouvelle édition.
     * $alb_id_raw est la valeur GET brute (test <> ""), $alb_id sa version
     * entière (Bdo_Input::getInteger).
     */
    public function getNewEditionData ($alb_id_raw, $alb_id)
    {
        // determine si une référence d'album a été passée
        if ($alb_id_raw <> "") {
            $this->tome->set_dataPaste(array("ID_TOME" => $alb_id));
            $this->tome->load();
            $alb_titre = $this->tome->TITRE_TOME;
        } else {
            $alb_titre = '';
            $alb_id = '';
        }

        $sansIsbnEan = $this->serie->isAlbumSansIsbnEan($alb_id);

        return array(
            'alb_id' => $alb_id,
            'alb_titre' => $alb_titre,
            'sans_isbn_ean' => $sansIsbnEan
        );
    }

    /**
     * Branche « append » de editEdition : insertion d'une nouvelle édition,
     * couverture éventuelle puis redimensionnement à la demande.
     */
    public function appendEdition ($input)
    {
        $id_tome = $input['tome_id'];

        $isbnEanFormData = $this->getIsbnEanFormData($input['ean'], $input['isbn'], $input['flag_sans_isbn_ean'], $input['flag_ean_isbn_identique']);
        if ($isbnEanFormData['error'] !== null) {
            return array('error' => $isbnEanFormData['error']);
        }

        $txtDateParution = Bdo_Date::completeDate($input['date_parution']);
        if ($input['date_parution'] == "")
            $flag_dte_par = 1;
        else
            $flag_dte_par = (($input['flag_dte_parution'] == "1") ? "1" : "");

        $this->edition->set_dataPaste(array(
            "ID_TOME" => $id_tome,
            "ID_EDITEUR" => $input['editeur_id'],
            "ID_COLLECTION" => $input['collec_id'],
            "DTE_PARUTION" => $txtDateParution,
            "FLAG_DTE_PARUTION" => $flag_dte_par,
            "FLAG_SANS_ISBN_EAN" => $isbnEanFormData['FLAG_SANS_ISBN_EAN'],
            "FLAG_EAN_ISBN_IDENTIQUE" => $isbnEanFormData['FLAG_EAN_ISBN_IDENTIQUE'],
            "EAN" => $isbnEanFormData['EAN'],
            'ISBN' => $isbnEanFormData['ISBN'],
            'COMMENT' => $input['comment'],
            "FLG_TT" => (($input['chk_tt'] == "checkbox") ? "O" : "N"),
            "VALIDATOR" => $input['validator_id'],
            "VALID_DTE" => date('d/m/Y H:i:s'),
            "FLG_EXPLICIT" => $input['explicit']
        ));
        $this->edition->update();
        if (issetNotEmpty($this->edition->error)) {
            return array('silent_exit' => true);
        }
        // récupère la valeur de la dernière insertion
        $lid = $this->edition->ID_EDITION;

        // Verifie la présence d'une image à télécharger
        $cover = $this->resolveCoverImage($input['upload_tmp_name'], $input['file_url'], $id_tome, $lid);
        if (isset($cover['error'])) {
            return array('error' => $cover['error']);
        }
        if (!empty($cover['silent_exit'])) {
            return array('silent_exit' => true);
        }
        $img_couv = $cover['img_couv'];

        if ($img_couv != '') {
            // met à jour la référence au fichier dans la table bd_edition
            $this->edition->set_dataPaste(array("IMG_COUV" => $img_couv));
            $this->edition->update();
        }

        $messages = array();

        // On rajoute un redimensionnement si le correcteur l'a voulu
        if ($input['chk_resize'] == "checked") {
            $resize = $this->resizeEditionImage($lid, BDO_DIR_COUV);
            $messages = array_merge($messages, $resize['messages']);
        }

        $messages[] = GetMetaTag(2, "L'&eacute;dition a &eacute;t&eacute; ajout&eacute;e", (BDO_URL . "admin/editalbum?alb_id=" . $id_tome));

        return array('messages' => $messages);
    }

    /**
     * Branche d'affichage de editEdition : charge l'édition (modèle rempli,
     * propriétés issues des jointures de Edition::select()).
     */
    public function loadEditionForView ($edition_id)
    {
        // récupérer le nombres dutilisateurs avec cette edition dans leur collection
        $this->edition->set_dataPaste(array("ID_EDITION" => $edition_id));
        $this->edition->load();
        return $this->edition;
    }

    /**
     * Branche « new » de editEdition : variables de vue du formulaire de
     * nouvelle édition (éventuellement prérempli depuis un album).
     * $alb_id_raw est la valeur GET brute (test <> ""), $alb_id sa version
     * entière. Retourne le tableau prêt pour set_var().
     */
    public function getNewEditionViewData ($alb_id_raw, $alb_id)
    {
        $data = $this->getNewEditionData($alb_id_raw, $alb_id);

        return array(
            "URLIMAGE" => BDO_URL_COUV . "default.png",
            "NBUSERS" => "0",
            "IDTOME" => $data['alb_id'],
            "TITRE" => $data['alb_titre'],
            "CHKFLAG_SANS_ISBN_EAN" => ($data['sans_isbn_ean'] ? 'checked' : ''),
            "CHKFLAG_EAN_ISBN_IDENTIQUE" => "",
            "URLDELETE" => "javascript:alert('D&eactue;sactiv&eacute;');",
            "ACTIONNAME" => "Enregistrer",
            "URLACTION" => BDO_URL . "admin/editedition?act=append"
        );
    }

    /**
     * Branche d'affichage de editEdition (act vide) : variables de vue de la
     * fiche édition. Le contrôleur passe le HTML du champ CSRF en paramètre
     * (le service ne lit pas la session) pour le formulaire d'activation.
     * Retourne un tableau structuré :
     *   'vars'  => variables de vue prêtes pour set_var()
     *   'ghost' => true si l'édition est introuvable (« édition fantôme ») :
     *              le contrôleur appelle alors addAlertPage()
     */
    public function getEditionViewData ($edition_id, $csrfFieldHtml)
    {
        $edition = $this->loadEditionForView($edition_id);
        $id_edition = $edition->ID_EDITION ?? -1;
        if ($id_edition == -1) {
            // on sort : impossible de charger l'édition
            return array(
                'ghost' => true,
                'vars' => array(
                    "IDTOME" => 0,
                    "IDEDITION" => $edition_id,
                    "TITRE" => "",
                    "IDEDIT" => 0,
                    "EDITEUR" => "",
                    "IDCOLLEC" => 0,
                    "COLLECTION" => "",
                    "DTPAR" => "",
                    "CHKFLAG_DTE_PARUTION" => "",
                    "CHKFLAG_SANS_ISBN_EAN" => "",
                    "CHKFLAG_EAN_ISBN_IDENTIQUE" => "",
                    "COMMENT" => "",
                    "ISTT" => "",
                    "FLGDEF" => "",
                    "EAN" => "",
                    "URLEAN" => "",
                    "ISBN" => "",
                    "URLISBN" => "",
                    "URLIMAGE" => "",
                    "DIMIMAGE" => "",
                    "NBUSERS" => 0,
                    "VIEWUSEREDITION" => "<a href='" . BDO_URL . "admin/viewuseredition?id_edition=" . $edition_id . "'>(voir les utilisateurs)</a>",
                    "ACTIONAUTORIZE" => "",
                    "CONTACTUSER" => "",
                    "URLDELETE" => BDO_URL . "admin/editedition?act=delete&edition_id=" . $edition_id,
                    "URLFUSION" => "",
                    "URLFUSIONEDITION" => BDO_URL . "admin/mergeeditions?source_id=" . $edition_id,
                    "URLEDITEDIT" => "",
                    "URLEDITCOLL" => "",
                    "ACTIONNAME" => "Valider les Modifications",
                    "URLACTION" => BDO_URL . "admin/editedition?act=update",
                    "EXPLICIT_CHECKED" => ""
                )
            );
        }

        $nbusers = intval($edition->NBR_USER_ID ?? 0);

        // Récupère l'adresse mail de l'utilisateur
        $mail_adress = $edition->EMAIL ?? Null;
        $mailsubject = "Votre proposition de nouvelle &eacute;dition pour l'album : " . $edition->TITRE_TOME ?? "";
        $pseudo = $edition->USERNAME ?? "";

        // Determine l'URL image
        $img = $edition->IMG_COUV ?? Null;
        if (is_null($img) | ($img == "")) {
            $url_image = BDO_URL_COUV . "default.png";
            $dim_image = "";
        } else {
            if (substr($edition->IMG_COUV, 0, 3) == "tmp") { // image temporaire dans le repertoire upload
                $url_image = BDO_URL_IMAGE . "tmp/" . $edition->IMG_COUV;
                $dim_image = imgdim(BDO_DIR_UPLOAD . $edition->IMG_COUV);
            } else {
                $url_image = BDO_URL_COUV . $edition->IMG_COUV;
                $dim_image = imgdim(BDO_DIR_COUV . $edition->IMG_COUV);
            }
        }

        // détermine s'il est possible d'effacer cet album
        if (($edition->ID_EDITION == $edition->ID_EDITION_DEFAULT) | ($nbusers > 0)) {
            $url_delete = "javascript:alert('Impossible d\'effacer cette &eacute;dition');";
        } else {
            $url_delete = BDO_URL . "admin/editedition?act=delete&edition_id=" . $edition_id;
        }
        // Activation de l'edition
        if ($edition->PROP_STATUS == 0) {
            $actionautorise = "<form method=\"post\" action=\"" . BDO_URL . "admin/editedition?act=autorize\" class=\"admin-activation-form\">"
                    . $csrfFieldHtml
                    . "<input type=\"hidden\" name=\"edition_id\" value=\"" . $edition_id . "\">"
                    . "<button type=\"submit\" class=\"admin-button admin-button-primary\"><span class=\"fa fa-check\" aria-hidden=\"true\"></span> Activer cette &eacute;dition</button></form>";
            $contactuser = "propos&eacute;e par <a href=\"mailto:" . echapper($mail_adress) . "?subject=" . echapper($mailsubject) . "\" style=\"font-weight: bold;\">" . echapper($pseudo) . "</a> (" . echapper($mail_adress) . ")<br />";
        } else {
            $actionautorise = "";
            $contactuser = "";
        }

        $vars = array(
            "IDTOME" => $edition->ID_TOME,
            "IDEDITION" => $edition_id,
            "TITRE" => stripslashes($edition->TITRE_TOME),
            "IDEDIT" => $edition->ID_EDITEUR,
            "EDITEUR" => $edition->NOM_EDITEUR,
            "IDCOLLEC" => $edition->ID_COLLECTION,
            "COLLECTION" => $edition->NOM_COLLECTION,
            "DTPAR" => $edition->DATE_PARUTION_EDITION,
            "CHKFLAG_DTE_PARUTION" => (($edition->FLAG_DTE_PARUTION == 1) ? 'CHECKED' : ''),
            "CHKFLAG_SANS_ISBN_EAN" => (($edition->FLAG_SANS_ISBN_EAN == 1) ? 'CHECKED' : ''),
            "CHKFLAG_EAN_ISBN_IDENTIQUE" => (($edition->FLAG_EAN_ISBN_IDENTIQUE == 1) ? 'CHECKED' : ''),
            "COMMENT" => stripslashes($edition->COMMENT_EDITION),
            "ISTT" => (isset($edition->FLG_TT) && $edition->FLG_TT == 'O') ? 'checked' : '',
            "FLGDEF" => (($edition->ID_EDITION == $edition->ID_EDITION_DEFAULT ? 'O' : '')),
            "EAN" => $edition->EAN_EDITION,
            "URLEAN" => "http://www.bdnet.com/" . $edition->EAN_EDITION . "/alb.htm",
            "ISBN" => $edition->ISBN_EDITION,
            "URLISBN" => BDO_PROTOCOL . "://www.amazon.fr/exec/obidos/ASIN/" . $edition->ISBN_EDITION,
            "URLIMAGE" => $url_image,
            "DIMIMAGE" => $dim_image,
            "NBUSERS" => $nbusers,
            "VIEWUSEREDITION" => "<a href='" . BDO_URL . "admin/viewuseredition?id_edition=" . $edition_id . "'>(voir les utilisateurs)</a>",
            "ACTIONAUTORIZE" => $actionautorise,
            "CONTACTUSER" => $contactuser,
            "URLDELETE" => $url_delete,
            "URLFUSION" => BDO_URL . "admin/mergealbums?source_id=" . $edition->ID_TOME,
            "URLFUSIONEDITION" => BDO_URL . "admin/mergeeditions?source_id=" . $edition_id,
            "URLEDITEDIT" => BDO_URL . "admin/editediteur?editeur_id=" . $edition->ID_EDITEUR,
            "URLEDITCOLL" => BDO_URL . "admin/editcollection?collec_id=" . $edition->ID_COLLECTION,
            "ACTIONNAME" => "Valider les Modifications",
            "URLACTION" => BDO_URL . "admin/editedition?act=update",
            "EXPLICIT_CHECKED" => $edition->FLG_EXPLICIT ? "checked" : ""
        );
        if ($edition->DATE_PARUTION_EDITION == "0000-00-00") {
            $vars["PARUTION_0"] = "to_be_corrected";
        }

        return array('ghost' => false, 'vars' => $vars);
    }

    // --------------------------------------------- albums (Admin::editAlbum)

    /**
     * Branche « update » de editAlbum : mise à jour de l'album (le genre est
     * repris de la série).
     */
    public function updateAlbum ($input)
    {
        $this->serie->set_dataPaste(array("ID_SERIE" => $input['serie_id']));
        $this->serie->load(); // chargement de la série pour récupérer le genre de l'album

        $this->tome->set_dataPaste(array(
            "ID_TOME" => $input['tome_id'],
            "TITRE" => $input['titre'],
            "NUM_TOME" => $input['num_tome'],
            "ID_SERIE" => $input['serie_id'],
            "PRIX_BDNET" => $input['prix_vente'],
            "ID_SCENAR" => $input['scenar_id'],
            "ID_DESSIN" => $input['dessin_id'],
            "ID_DESSIN_ALT" => $input['dessin_alt_id'],
            "ID_SCENAR_ALT" => $input['scenar_alt_id'],
            "ID_COLOR" => $input['color_id'],
            "ID_COLOR_ALT" => $input['color_alt_id'],
            "FLG_INT" => $input['flg_int'],
            "FLG_TYPE" => $input['flg_type'],
            "HISTOIRE" => $input['histoire'],
            "ID_GENRE" => $this->serie->ID_GENRE,
            "ID_EDITION" => $input['id_edition']
        ));

        $this->tome->update();
        if (issetNotEmpty($this->tome->error)) {
            return array('silent_exit' => true);
        }

        $messages = array(GetMetaTag(2, "Mise &agrave; jour effectu&eacute;e", (BDO_URL . "admin/editalbum?alb_id=" . $input['tome_id'])));
        return array('messages' => $messages);
    }

    /**
     * Branche « delete » confirmée de editAlbum : effacement des couvertures
     * des éditions, des éditions puis de l'album.
     */
    public function deleteAlbum ($idtome)
    {
        $messages = array();

        // Efface les éditions et les couvertures correspondantes
        $dbs_edition = $this->edition->load("c", "where bd_tome.id_tome =" . $idtome);
        foreach ($dbs_edition->a_dataQuery as $edition) {
            if ($edition->IMG_COUV != '') {
                $filename = $edition->IMG_COUV;
                if (file_exists(BDO_DIR_COUV . "$filename")) {
                    @unlink(BDO_DIR_COUV . "$filename");
                    $messages[] = "Couverture effac&eacute;e pour l'eacute;dition N" . $edition->ID_EDITION . "<br />";
                }
            }
        }
        // vide la table bd_edition
        $this->tome->deleteEditionForAlbum($idtome);
        $messages[] = 'R&eacute;f&eacute;rence(s) &agrave; l\'album supprim&eacute;e(s) dans la table bd_edition<br />';

        $this->tome->set_dataPaste(array("ID_TOME" => $idtome));
        $this->tome->delete();

        $redirection = BDO_URL . "admin";
        $messages[] = '<META http-equiv="refresh" content="1; URL=' . $redirection . '">L\'album a &eacute;t&eacute; effac&eacute; de la table bd_tome.';

        return array('messages' => $messages, 'exit' => true);
    }

    /**
     * Branche « newfserie » de editAlbum : dernier tome de la série pour
     * préremplir le formulaire, drapeau « explicite » selon le genre et
     * réglage « sans ISBN/EAN » de la série.
     */
    public function getNewAlbumFromSerieData ($id_serie)
    {
        $this->tome->load("c", " WHERE bd_tome.id_serie =" . $id_serie . " ORDER BY bd_tome.num_tome DESC LIMIT 1");

        // on met me flag explicit automaitquement si la série est dnas un genre erotique
        $listExplicit = array(17, 79, 55);
        if (in_array ($this->tome->ID_GENRE , $listExplicit)) {
            $explicit = "checked";
        } else {
            $explicit = "";
        }

        return array(
            'tome' => $this->tome,
            'explicit' => $explicit,
            'sans_isbn_ean' => $this->serie->isSansIsbnEan($id_serie)
        );
    }

    /**
     * Branche « append » de editAlbum : insertion de l'album, de son édition
     * par défaut puis couverture éventuelle et redimensionnement.
     */
    public function appendAlbum ($input)
    {
        $isbnEanFormData = $this->getIsbnEanFormData($input['ean'], $input['isbn'], $input['flag_sans_isbn_ean'], $input['flag_ean_isbn_identique']);
        if ($isbnEanFormData['error'] !== null) {
            return array('error' => $isbnEanFormData['error']);
        }

        // on vérifie d'abord la date
        $txtDateParution = Bdo_Date::completeDate($input['date_parution']);
        $flgDteParution = $input['flag_dte_parution'];
        if (!$input['titre']) {
            return array('error' => "Erreur : il semble que vous ayez oublié le titre :D");
        }
        if (!Bdo_Date::validateDate($txtDateParution) AND $flgDteParution <> "1") {
            return array('error' => "Erreur : la date fournie est invalide et risque de générer un album fantôme :D");
        }

        $this->serie->set_dataPaste(array("ID_SERIE" => $input['serie_id']));
        $this->serie->load(); // chargement de la série pour récupérer le genre de l'album

        $this->tome->set_dataPaste(array(
            "TITRE" => $input['titre'],
            "NUM_TOME" => $input['num_tome'],
            "ID_SERIE" => $input['serie_id'],
            "PRIX_BDNET" => $input['prix_vente'],
            "ID_SCENAR" => $input['scenar_id'],
            "ID_DESSIN" => $input['dessin_id'],
            "ID_DESSIN_ALT" => $input['dessin_alt_id'],
            "ID_SCENAR_ALT" => $input['scenar_alt_id'],
            "ID_COLOR" => $input['color_id'],
            "ID_COLOR_ALT" => $input['color_alt_id'],
            "FLG_INT" => $input['flg_int'],
            "FLG_TYPE" => $input['flg_type'],
            "HISTOIRE" => $input['histoire'],
            "ID_GENRE" => $this->serie->ID_GENRE
        ));
        $this->tome->update();
        if (issetNotEmpty($this->tome->error)) {
            return array('silent_exit' => true);
        }
        // récupère la valeur de la dernière insertion
        $lid_tome = $this->tome->ID_TOME;


        // insère un champ dans la table id_edition
        $this->edition->set_dataPaste(array(
            'DTE_PARUTION' => $txtDateParution,
            'FLAG_DTE_PARUTION' => (($input['flag_dte_parution'] == "1") ? "1" : ""),
            'FLAG_SANS_ISBN_EAN' => $isbnEanFormData['FLAG_SANS_ISBN_EAN'],
            'FLAG_EAN_ISBN_IDENTIQUE' => $isbnEanFormData['FLAG_EAN_ISBN_IDENTIQUE'],
            'ID_EDITEUR' => $input['editeur_id'],
            'ID_COLLECTION' => $input['collec_id'],
            'EAN' => $isbnEanFormData['EAN'],
            'ISBN' => $isbnEanFormData['ISBN'],
            'COMMENT' => $input['comment'],
            "FLG_TT" => (($input['chk_tt'] == "checkbox") ? "O" : "N"),
            "VALIDATOR" => $input['validator_id'],
            "ID_TOME" => $lid_tome,
            "VALID_DTE" => date('d/m/Y H:i:s'),
            "PROP_DTE" => date('d/m/Y H:i:s'),
            "FLG_EXPLICIT" => $input['explicit']
        ));
        $this->edition->update();
        if (issetNotEmpty($this->edition->error)) {
            return array('error' => "Erreur lors de la création de l'édition !");
        }

        // récupère la valeur de la dernière insertion
        $lid_edition = $this->edition->ID_EDITION;

        // renseigne cette edition comme defaut pour bd_tome
        $this->tome->set_dataPaste(array("ID_EDITION" => $lid_edition));
        $this->tome->update();
        if (issetNotEmpty($this->tome->error)) {
            return array('silent_exit' => true);
        }



        $messages = array();

        // Verifie la présence d'une image à télécharger
        if (is_file($input['upload_tmp_name']) | (preg_match('/^(http:\/\/)?([\w\-\.]+)\:?([0-9]*)\/(.*)$/', $input['file_url'], $url_ary))) {
            if (is_file($input['upload_tmp_name'])) { // un fichier à uploader
                $cover = $this->importCoverFromForm($input['upload_tmp_name'], $lid_tome, $lid_edition);
            } else if (preg_match('/^(https?:\/\/)?([\w\-\.]+)\:?([0-9]*)\/(.*)$/', $input['file_url'], $url_ary)) { // un fichier à télécharger
                if (empty($url_ary[4])) {
                    return array('error' => '<META http-equiv="refresh" content="5; URL=javascript:history.go(-1)">URL image incomplete. Vous allez etre redirige.');
                }

                $cover = $this->importCoverFromUrl($url_ary[0], $lid_tome, $lid_edition);

            } else {
                $cover = array('img_couv' => '');
            }
            if (isset($cover['error'])) {
                return array('error' => $cover['error']);
            }
            if (!empty($cover['silent_exit'])) {
                return array('silent_exit' => true);
            }
            $img_couv = $cover['img_couv'];

            // met à jours la référence au fichier dans la table bd_edition
            $this->edition->set_dataPaste(array("IMG_COUV" => $img_couv));
            $this->edition->update();

            if ($input['chk_resize'] == "checked" && $img_couv != '') {
                $resize = $this->resizeEditionImage($lid_edition, BDO_DIR_COUV);
                $messages = array_merge($messages, $resize['messages']);
            }

        }

        $messages[] = GetMetaTag(2, "L'album a &eacute;t&eacute; ajout&eacute;", (BDO_URL . "admin/editalbum?alb_id=" . $lid_tome));

        return array('messages' => $messages);
    }

    /**
     * Branche d'affichage de editAlbum : charge l'album (modèle rempli).
     */
    public function loadAlbumForView ($alb_id)
    {
        $this->tome->set_dataPaste(array("ID_TOME" => $alb_id));
        $this->tome->load();
        return $this->tome;
    }

    /**
     * Éditions actives d'un album pour la fiche album (résultat de load(),
     * avec a_dataQuery).
     */
    public function loadAlbumEditions ($id_tome)
    {
        return $this->edition->load("c", "where PROP_STATUS not in ('98','99') and bd_tome.id_tome =" . $id_tome ." ORDER BY DATE_PARUTION_EDITION");
    }

    /**
     * Choix du statut de série pour les formulaires d'album (tableau
     * historique construit en tête d'Admin::editAlbum()).
     */
    private function getStatusOptions ()
    {
        return array(
            array(0, 'Finie'),
            array(1, 'En cours'),
            array(2, 'One Shot'),
            array(3, 'Interrompue/Abandonn&eacute;e')
        );
    }

    /**
     * Choix du type d'album pour les formulaires d'album (tableau historique
     * construit en tête d'Admin::editAlbum()).
     */
    private function getTypeOptions ()
    {
        return array(
            array(0, 'Album'),
            array(1, 'Coffret')
        );
    }

    /**
     * Branche « new » de editAlbum : variables de vue du formulaire vide.
     * Retourne le tableau prêt pour set_var().
     */
    public function getNewAlbumViewData ()
    {
        return array(
            "CHAMPFORMSTYLE" => 'champ_form_desactive',
            "URLIMAGE" => BDO_URL_COUV . "default.png",
            "OPTTYPE" => GetOptionValue($this->getTypeOptions(), 0),
            "NBUSERS" => "0",
            "NBUSERS2" => "0",
            "URLSERIE" => "javascript:alert('D&eacute;sactiv&eacute;');",
            "URLDELETE" => "javascript:alert('D&eacute;sactiv&eacute;');",
            "URLFUSION" => "javascript:alert('D&eacute;sactiv&eacute;');",
            "URLFUSIONDELETE" => "javascript:alert('D&eacute;sactiv&eacute;');",
            "URLSPLIT" => "javascript:alert('D&eacute;sactiv&eacute;');",
            "ACTIONNAME" => "Enregistrer",
            "URLEDITSERIE" => "javascript:alert('Veuillez d\'abord enregistrer vos modifications');",
            "URLEDITGENRE" => "javascript:alert('Veuillez d\'abord enregistrer vos modifications');",
            "URLEDITSCEN" => "javascript:alert('Veuillez d\'abord enregistrer vos modifications');",
            "URLEDITSCENALT" => "javascript:alert('Veuillez d\'abord enregistrer vos modifications');",
            "URLEDITDESS" => "javascript:alert('Veuillez d\'abord enregistrer vos modifications');",
            "URLEDITDESSALT" => "javascript:alert('Veuillez d\'abord enregistrer vos modifications');",
            "URLEDITCOLOR" => "javascript:alert('Veuillez d\'abord enregistrer vos modifications');",
            "URLEDITCOLORALT" => "javascript:alert('Veuillez d\'abord enregistrer vos modifications');",
            "URLEDITEDIT" => "javascript:alert('Veuillez d\'abord enregistrer vos modifications');",
            "URLEDITCOLL" => "javascript:alert('Veuillez d\'abord enregistrer vos modifications');",
            "URLEDITCOLLALT" => "javascript:alert('Veuillez d\'abord enregistrer vos modifications');",
            "URLACTION" => BDO_URL . "admin/editalbum?act=append",
            "IDTOME" => "",
            "TITRE" => "",
            "IDSERIE" => "",
            "SERIE" => "",
            "TRI" => "",
            "IDGENRE" => "",
            "GENRE" => "",
            "NBTOME" => "",
            "HISTOIRE_SERIE" => "",
            "TOME" => "",
            "PRIX_VENTE" => "",
            "IDSCEN" => "",
            "SCENARISTE" => "",
            "IDSCENALT" => "",
            "SCENARISTEALT" => "",
            "IDDESS" => "",
            "DESSINATEUR" => "",
            "IDDESSALT" => "",
            "DESSINATEURALT" => "",
            "IDCOLOR" => "",
            "COLORISTE" => "",
            "IDCOLORALT" => "",
            "COLORISTEALT" => "",
            "IDEDIT" => "",
            "EDITEUR" => "",
            "ISINT" => "",
            "HISTOIRE" => "",
            "DIMIMAGE" => "",
            "EXPLICIT_CHECKED" => "",
            "COLLECTION" => "",
            "IDCOLLEC" => NULL,
            "CHKFLAG_DTE_PARUTION" => NULL,
            "CHKFLAG_SANS_ISBN_EAN" => NULL,
            "CHKFLAG_EAN_ISBN_IDENTIQUE" => NULL,
            "ISTT" => "",
            "EAN" => "",
            "ISBN" => "",
            "COMMENT" => "",
            "OPTSTATUS" => GetOptionValue($this->getStatusOptions(), 0)
        );
    }

    /**
     * Branche « newfserie » de editAlbum : variables de vue du formulaire
     * prérempli depuis la dernière tome de la série. Retourne le tableau
     * prêt pour set_var().
     */
    public function getNewAlbumFromSerieViewData ($id_serie)
    {
        $data = $this->getNewAlbumFromSerieData($id_serie);
        $tome = $data['tome'];
        $explicit = $data['explicit'];

        return array(
            "CHAMPFORMSTYLE" => 'champ_form_desactive',
            "CHAMPFORMSTYLE_NEWFSERIE" => 'champ_form_desactive_newfserie',
            "URLIMAGE" => BDO_URL . "images/couv/default.png",
            "OPTTYPE" => GetOptionValue($this->getTypeOptions(), 0),
            "NBUSERS" => "0",
            "NBUSERS2" => "0",
            "TOME" => $tome->NUM_TOME + 1,
            "IDSERIE" => $id_serie,
            "SERIE" => $tome->NOM_SERIE,
            "IDSCEN" => $tome->ID_SCENAR,
            "SCENARISTE" => $tome->scpseudo,
            "IDSCENALT" => $tome->ID_SCENAR_ALT,
            "SCENARISTEALT" => ($tome->ID_SCENAR_ALT == 0 ) ? "" : $tome->scapseudo,
            "IDDESS" => $tome->ID_DESSIN,
            "DESSINATEUR" => $tome->depseudo,
            "IDDESSALT" => $tome->ID_DESSIN_ALT,
            "DESSINATEURALT" => ($tome->ID_DESSIN_ALT == 0 ) ? "" : $tome->deapseudo,
            "IDCOLOR" => $tome->ID_COLOR,
            "COLORISTE" => $tome->copseudo,
            "IDCOLORALT" => $tome->ID_COLOR_ALT,
            "COLORISTEALT" => ($tome->ID_COLOR_ALT == 0 ) ? "" : $tome->coapseudo,
            "IDEDIT" => $tome->ID_EDITEUR,
            "EDITEUR" => $tome->NOM_EDITEUR,
            "IDCOLLEC" => $tome->ID_COLLECTION,
            "COLLECTION" => $tome->NOM_COLLECTION,
            "URLSERIE" => "javascript:alert('D&eacute;sactiv&eacute;');",
            "URLDELETE" => "javascript:alert('D&eacute;sactiv&eacute;');",
            "URLFUSION" => "javascript:alert('D&eacute;sactiv&eacute;');",
            "URLFUSIONDELETE" => "javascript:alert('D&eacute;sactiv&eacute;');",
            "URLSPLIT" => "javascript:alert('D&eacute;sactiv&eacute;');",
            "ACTIONNAME" => "Enregistrer",
            "URLEDITSERIE" => BDO_URL . "admin/editserie?serie_id=" . $tome->ID_SERIE,
            "URLEDITGENRE" => BDO_URL . "admin/editgenre?genre_id=" . $tome->ID_GENRE,
            "URLEDITSCEN" => BDO_URL . "admin/editauteur?auteur_id=" . $tome->ID_SCENAR,
            "URLEDITDESS" => BDO_URL . "admin/editauteur?auteur_id=" . $tome->ID_DESSIN,
            "URLEDITCOLOR" => BDO_URL . "admin/editauteur?auteur_id=" . $tome->ID_COLOR,
            "URLEDITSCENALT" => BDO_URL . "admin/editauteur?auteur_id=" . $tome->ID_SCENAR_ALT,
            "URLEDITDESSALT" => BDO_URL . "admin/editauteur?auteur_id=" . $tome->ID_DESSIN_ALT,
            "URLEDITCOLORALT" => BDO_URL . "admin/editauteur?auteur_id=" . $tome->ID_COLOR_ALT,
            "URLEDITEDIT" => BDO_URL . "admin/editediteur?editeur_id=" . $tome->ID_EDITEUR,
            "URLEDITCOLL" => BDO_URL . "admin/editcollection?collec_id=" . $tome->ID_COLLECTION,
            "URLEDITCOLLALT" => "javascript:alert('Veuillez d\'abord enregistrer vos modifications');",
            "URLACTION" => BDO_URL . "admin/editalbum?act=append",
            "EXPLICIT_CHECKED" => $explicit,
            "CHKFLAG_SANS_ISBN_EAN" => ($data['sans_isbn_ean'] ? 'checked' : ''),
            "CHKFLAG_EAN_ISBN_IDENTIQUE" => ""
        );
    }

    /**
     * Branche d'affichage de editAlbum (act vide) : variables de vue de la
     * fiche album, éditions incluses. Retourne un tableau structuré :
     *   'found' => false si l'album est introuvable : le contrôleur echo
     *              GetMetaTag(2, "L'album n'existe pas", ...) sans rendre ;
     *   'vars'  => variables de vue prêtes pour set_var() si 'found' est true.
     */
    public function getAlbumViewData ($alb_id)
    {
        $tome = $this->loadAlbumForView($alb_id);
        // récupère le nombre d'utilisateurs
        if (!isset($tome->ID_TOME)) {
            return array('found' => false, 'vars' => array());
        }

        $nb_users = intval($tome->NBR_USER_ID_TOME);
        $nb_comments = intval($tome->NB_NOTE_TOME);

        $champ_form_style = 'champ_form_desactive';

        // détermine s'il est possible d'effacer cet album
        if (($nb_users == 0) && ($nb_comments == 0)) {
            $url_delete = BDO_URL . "admin/editalbum?act=delete&idtome=" . $tome->ID_TOME;
        } else {
            $url_delete = "javascript:alert('Impossible');";
        }

        $vars = array(
            "CHAMPFORMSTYLE" => $champ_form_style,
            "IDTOME" => $tome->ID_TOME,
            "TITRE" => $tome->TITRE_TOME,
            "IDSERIE" => $tome->ID_SERIE,
            "SERIE" => $tome->NOM_SERIE,
            "TRI" => $tome->TRI,
            "IDGENRE" => $tome->ID_GENRE,
            "GENRE" => $tome->NOM_GENRE,
            "OPTSTATUS" => GetOptionValue($this->getStatusOptions(), $tome->FLG_FINI),
            "NBTOME" => $tome->NB_TOME,
            "HISTOIRE_SERIE" => $tome->HISTOIRE_SERIE,
            "TOME" => $tome->NUM_TOME,
            "PRIX_VENTE" => $tome->PRIX_BDNET,
            "IDSCEN" => $tome->ID_SCENAR,
            "SCENARISTE" => $tome->scpseudo,
            "IDSCENALT" => $tome->ID_SCENAR_ALT,
            "SCENARISTEALT" => ($tome->ID_SCENAR_ALT == 0 ) ? "" : $tome->scapseudo,
            "IDDESS" => $tome->ID_DESSIN,
            "DESSINATEUR" => $tome->depseudo,
            "IDDESSALT" => $tome->ID_DESSIN_ALT,
            "DESSINATEURALT" => ($tome->ID_DESSIN_ALT == 0 ) ? "" : $tome->deapseudo,
            "IDCOLOR" => $tome->ID_COLOR,
            "COLORISTE" => $tome->copseudo,
            "IDCOLORALT" => $tome->ID_COLOR_ALT,
            "COLORISTEALT" => ($tome->ID_COLOR_ALT == 0 ) ? "" : $tome->coapseudo,
            "IDEDIT" => $tome->ID_EDITEUR,
            "EDITEUR" => $tome->NOM_EDITEUR,
            "IDCOLLEC" => $tome->ID_COLLECTION,
            "COLLECTION" => $tome->NOM_COLLECTION,
            "HISTOIRE" => $tome->HISTOIRE_TOME,
            "ID_EDITION" => $tome->ID_EDITION,
            "ISINT" => (($tome->FLG_INT_TOME == 'O') ? 'checked' : ''),
            "OPTTYPE" => GetOptionValue($this->getTypeOptions(), $tome->FLG_TYPE_TOME),
            "NBUSERS" => $nb_users,
            "NBUSERS2" => $nb_comments,
            "URLDELETE" => $url_delete,
            "URLFUSION" => BDO_URL . "admin/mergealbums?source_id=" . $tome->ID_TOME,
            "URLSPLIT" => BDO_URL . "admin/splitedition?alb_id=" . $tome->ID_TOME,
            "URLFUSIONDELETE" => BDO_URL . "admin/fusiondelete?alb_id=" . $tome->ID_TOME,
            "URLEDITSERIE" => BDO_URL . "admin/editserie?serie_id=" . $tome->ID_SERIE,
            "URLEDITGENRE" => BDO_URL . "admin/editgenre?genre_id=" . $tome->ID_GENRE,
            "URLEDITSCEN" => BDO_URL . "admin/editauteur?auteur_id=" . $tome->ID_SCENAR,
            "URLEDITDESS" => BDO_URL . "admin/editauteur?auteur_id=" . $tome->ID_DESSIN,
            "URLEDITCOLOR" => BDO_URL . "admin/editauteur?auteur_id=" . $tome->ID_COLOR,
            "URLEDITSCENALT" => BDO_URL . "admin/editauteur?auteur_id=" . $tome->ID_SCENAR_ALT,
            "URLEDITDESSALT" => BDO_URL . "admin/editauteur?auteur_id=" . $tome->ID_DESSIN_ALT,
            "URLEDITCOLORALT" => BDO_URL . "admin/editauteur?auteur_id=" . $tome->ID_COLOR_ALT,
            "URLEDITEDIT" => BDO_URL . "admin/editediteur?editeur_id=" . $tome->ID_EDITEUR,
            "URLEDITCOLL" => BDO_URL . "admin/editcollection?collec_id=" . $tome->ID_COLLECTION,
            "ACTIONNAME" => "Valider les Modifications",
            "URLACTION" => BDO_URL . "admin/editalbum?act=update"
        );

        // Affiche les informations relatives aux différentes éditions
        $dbs_edition = $this->loadAlbumEditions($tome->ID_TOME);
        $vars["NBEDITIONS"] = count($dbs_edition->a_dataQuery);
        $vars["dbs_edition"] = $dbs_edition;
        $vars["URLAJOUTEDITION"] = BDO_URL . "admin/editedition?act=new&alb_id=" . $alb_id;

        return array('found' => true, 'vars' => $vars);
    }
}
