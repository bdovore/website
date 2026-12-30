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
 * @author Tom
 *
 */
class Admin extends Bdo_Controller {

    /**
     */
    function __construct() {
       parent::__construct();
       if (User::minAccesslevel(1)) {

            Bdo_Cfg::setVar('explicit', 1);

       }
    }

    /**
     * Garde commune des mutations du catalogue :
     * POST obligatoire (405 sinon) et jeton CSRF valide (403 sinon).
     * A appeler au debut de toute branche de mutation, avant la moindre ecriture.
     */
    private function guardAdminMutation() {
        $status = adminMutationHttpStatus($_SERVER['REQUEST_METHOD'], Bdo_Input::post('csrf_token', ''));
        if ($status !== null) {
            http_response_code($status);
            if ($status == 405) {
                die('Cette op&eacute;ration doit &ecirc;tre confirm&eacute;e via le formulaire d&eacute;di&eacute;.');
            }
            die('Jeton de s&eacute;curit&eacute; invalide. Rechargez la page puis r&eacute;essayez.');
        }
    }

    /**
     * Refuse une mutation pour cause d'incoherence metier (422 par defaut).
     */
    private function refuseAdminMutation($message, $status = 422) {
        http_response_code($status);
        die($message);
    }

    /**
     * Ecran de confirmation commun aux operations destructrices :
     * formulaire POST avec jeton CSRF et champs caches, bouton explicite, lien Annuler.
     * Appelle en GET, rend la page puis interrompt.
     */
    private function renderAdminConfirmation($a_params) {
        $this->view->addPhtmlFile('admin/confirm', 'BODY');
        $this->view->set_var(array(
            "CONFIRM_TITLE" => $a_params['title'],
            "CONFIRM_QUESTION" => $a_params['question'],
            "CONFIRM_WARNING" => isset($a_params['warning']) ? $a_params['warning'] : '',
            "CONFIRM_DETAILS" => isset($a_params['details']) ? $a_params['details'] : array(),
            "CONFIRM_FIELDS" => isset($a_params['fields']) ? $a_params['fields'] : array(),
            "CONFIRM_ACTION" => $a_params['action'],
            "CONFIRM_CANCEL" => $a_params['cancel'],
            "CONFIRM_BUTTON" => $a_params['button']
        ));
        $this->view->render();
        exit();
    }

    public function Index() {

        if (User::minAccesslevel(1)) {
            $this->loadModel("User_album_prop");

            $this->view->set_var($this->User_album_prop->getAllStat());

            $this->loadModel("Edition");
            $dbs_tome = $this->Edition->load("c", " WHERE bd_edition.VALID_DTE > DATE_ADD(CURRENT_DATE(), INTERVAL -1 YEAR) ORDER BY bd_edition.VALID_DTE desc limit 0,100");
            $this->view->set_var("dbs_tome", $dbs_tome);
            $this->view->set_var("PAGETITLE", "Administration Bdovore - Accueil");
            $this->view->render();
        } else {
            adminDenyAccess();
        }
    }

    public function Ajout() {
        if (User::minAccesslevel(1)) {
            $list = Bdo_Input::get("list", "");
            if ($list == "genre") {
                /*
                 * On charge la liste des genres pour permettre leur édition
                 */
                $this->loadModel("Genre");
                $this->view->set_var(array(
                    "listGenreBD" => $this->Genre->BD(),
                    "listGenreMangas" => $this->Genre->Mangas(),
                    "listGenreComics" => $this->Genre->Comics()));
            }


            $this->view->set_var("PAGETITLE", "Administration Bdovore - Ajout");
            $this->view->render();
        } else {
            adminDenyAccess();
        }
    }

    protected function adminUserService() {
        require_once dirname(__DIR__) . '/models/AdminUserService.php';
        return new AdminUserService();
    }

    private function adminUserUrl($params = array()) {
        $filtered = array();
        foreach ($params as $key => $value) {
            if ($value !== '' && $value !== null && $value !== 'all') {
                $filtered[$key] = $value;
            }
        }
        return BDO_URL . 'admin/user' . ($filtered ? '?' . http_build_query($filtered) : '');
    }

    public function User() {
        if (!User::minAccesslevel(1)) {
            adminDenyAccess();
        }

        $service = $this->adminUserService();
        $actor = $_SESSION['userConnect'];
        $rawQuery = Bdo_Input::get('q', Bdo_Input::get('username', ''));
        $searchQuery = is_string($rawQuery) ? trim($rawQuery) : '';
        $statusFilter = Bdo_Input::get('status', 'all');
        if (!in_array($statusFilter, array('all', 'pending', 'disabled', 'staff'), true)) {
            $statusFilter = 'all';
        }

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            $csrfStatus = adminMutationHttpStatus($_SERVER['REQUEST_METHOD'], Bdo_Input::post('csrf_token', ''), 'admin-users');
            if ($csrfStatus !== null) {
                http_response_code($csrfStatus);
                die('Jeton de s&eacute;curit&eacute; invalide. Rechargez la page puis r&eacute;essayez.');
            }
            $act = Bdo_Input::post('act', '');
            $targetId = intval(Bdo_Input::post('user_id', 0));
            $returnQuery = is_string(Bdo_Input::post('return_q', '')) ? trim(Bdo_Input::post('return_q', '')) : '';
            $returnStatus = Bdo_Input::post('return_status', 'all');
            if (!in_array($returnStatus, array('all', 'pending', 'disabled', 'staff'), true)) {
                $returnStatus = 'all';
            }
            $redirectParams = array('id' => $targetId > 0 ? $targetId : '', 'q' => $returnQuery, 'status' => $returnStatus);

            try {
                if ($act === 'activate') {
                    $updated = $service->activatePending($actor, $targetId);
                    $_SESSION['admin_user_flash'] = array('type' => 'success', 'message' => 'Le compte « ' . $updated->username . ' » est activé et son adresse e-mail est vérifiée.');
                } elseif ($act === 'resend_code') {
                    $service->resendValidationCode($actor, $targetId);
                    $_SESSION['admin_user_flash'] = array('type' => 'success', 'message' => 'Un nouveau code et lien de validation ont été envoyés par e-mail.');
                } elseif ($act === 'verify_email') {
                    $updated = $service->verifyEmail($actor, $targetId);
                    $_SESSION['admin_user_flash'] = array('type' => 'success', 'message' => 'L’adresse e-mail de « ' . $updated->username . ' » est marquée comme vérifiée.');
                } elseif ($act === 'disable') {
                    $updated = $service->disableAccount($actor, $targetId);
                    $_SESSION['admin_user_flash'] = array('type' => 'success', 'message' => 'Le compte « ' . $updated->username . ' » a été désactivé et ses sessions ont été révoquées.');
                } elseif ($act === 'reactivate') {
                    $updated = $service->reactivateAccount($actor, $targetId);
                    $_SESSION['admin_user_flash'] = array('type' => 'success', 'message' => 'Le compte « ' . $updated->username . ' » a été réactivé (Membre).');
                } elseif ($act === 'set_role') {
                    $updated = $service->setRole($actor, $targetId, Bdo_Input::post('new_level', ''));
                    $_SESSION['admin_user_flash'] = array('type' => 'success', 'message' => 'Le rôle de « ' . $updated->username . ' » est maintenant : ' . AdminUserService::levelLabel($updated->level) . '.');
                } elseif ($act === 'update_prefs') {
                    $service->updatePreferences($actor, $targetId, array(
                        'location' => is_string(Bdo_Input::post('txtlocation', '')) ? Bdo_Input::post('txtlocation', '') : '',
                        'birthday' => is_string(Bdo_Input::post('txtanniv', '')) ? Bdo_Input::post('txtanniv', '') : '',
                        'open_collection' => Bdo_Input::post('lstOpenCollec') === 'Y',
                        'explicit_content' => Bdo_Input::post('lstAdultContent') === '1',
                        'square_type' => intval(Bdo_Input::post('lstCarre', 0)),
                    ));
                    $_SESSION['admin_user_flash'] = array('type' => 'success', 'message' => 'Les préférences du compte ont été mises à jour.');
                } elseif ($act === 'set_forum') {
                    $service->createForumAccount($actor, $targetId);
                    $_SESSION['admin_user_flash'] = array('type' => 'success', 'message' => 'Le compte forum a été créé.');
                } elseif ($act === 'delete') {
                    $deleted = $service->deleteAccount($actor, $targetId, is_string(Bdo_Input::post('admin_password', '')) ? Bdo_Input::post('admin_password', '') : '');
                    $_SESSION['admin_user_flash'] = array('type' => 'success', 'message' => 'Le compte « ' . $deleted['username'] . ' » (#' . $deleted['user_id'] . ') a été supprimé définitivement.');
                    unset($redirectParams['id']);
                } else {
                    throw new MobileAccountException('Action inconnue.');
                }
            } catch (MobileAccountException $e) {
                $_SESSION['admin_user_flash'] = array('type' => 'error', 'message' => $e->getMessage());
            }

            header('Location: ' . $this->adminUserUrl($redirectParams), true, 303);
            return;
        }

        $flash = $_SESSION['admin_user_flash'] ?? null;
        unset($_SESSION['admin_user_flash']);

        $selectedId = intval(Bdo_Input::get('id', 0));
        $selectedUser = null;
        $canManage = false;
        $canChangeRole = false;
        $canDelete = false;
        $publicCollecUrl = '';

        if ($selectedId > 0) {
            $selectedUser = $service->getDetail($selectedId);
            if ($selectedUser) {
                $canManage = $service->canManage($actor, $selectedUser);
                $canChangeRole = $service->canChangeRole($actor, $selectedUser);
                $canDelete = $service->canDelete($actor, $selectedUser);
                $publicCollecUrl = BDO_URL . 'guest?user=' . encodeUserId($selectedUser->user_id);
            } else {
                $flash = array('type' => 'error', 'message' => 'Utilisateur #' . $selectedId . ' introuvable.');
            }
        }

        $counts = $service->statusCounts();
        $users = $selectedUser ? array() : $service->search($searchQuery, $statusFilter, 50);

        $this->view->set_var(array(
            'PAGETITLE' => 'Administration Bdovore - Utilisateurs',
            'searchvalue' => $searchQuery,
            'status_filter' => $statusFilter,
            'status_counts' => $counts,
            'users' => $users,
            'selected_user' => $selectedUser,
            'actor_user_id' => intval($actor->user_id),
            'actor_level' => intval($actor->level),
            'can_manage' => $canManage,
            'can_change_role' => $canChangeRole,
            'can_delete' => $canDelete,
            'public_collec_url' => $publicCollecUrl,
            'flash' => $flash,
            'back_url' => $this->adminUserUrl(array('q' => $searchQuery, 'status' => $statusFilter)),
        ));
        $this->view->render();
    }

    public function addSerie() {
        /*
         * Ajout rapide d'une série
         */
        $this->view->set_var(array("PAGETITLE" => "Ajout rapide : serie"));
        if (User::minAccesslevel(1)) {
            $act = Bdo_Input::post("act", Bdo_Input::get("act"));
            // Mettre à jour les informations
            if ($act == "insert") {
                $this->guardAdminMutation();
                $tri = substr(trim(clean_article(Bdo_Input::post('txtNomSerie'))), 0, 3);
                $this->loadModel("Serie");
                $this->Serie->set_dataPaste(array(
                    "NOM" => Bdo_Input::post('txtNomSerie'),
                    "ID_GENRE" => Bdo_Input::postInteger("txtGenreId"),
                    "NOTE" => "0",
                    "FLG_FINI" => "1",
                    "TRI" => $tri
                ));
                $this->Serie->update();

                // fichier à utiliser
                $this->view->set_var(array(
                    "script" => "parent.$.fancybox.close();"
                ));
            }

            // Afficher le formulaire pré - remplis
            elseif ($act == "") {

                $this->view->set_var(array(
                    "URLACTION" => BDO_URL . "admin/addserie?act=insert"
                ));
            }
            $this->view->layout = "iframe";
            $this->view->render();
        }
    }

    public function addAuteur() {
        $this->view->set_var(array("PAGETITLE" => "Ajout rapide : auteur"));
        if (User::minAccesslevel(1)) {
            $act = Bdo_Input::post("act", Bdo_Input::get("act", ""));
            if ($act == "insert") {
                $this->guardAdminMutation();
                if (Bdo_Input::post('txtPrenom') != '')
                    $long_name = Bdo_Input::post('txtNom') . ", " . Bdo_Input::post('txtPrenom');
                else
                    $long_name = Bdo_Input::post('txtNom');
                $pseudo = Bdo_Input::post('txtPseudo');
                $pseudo = notIssetOrEmpty($pseudo) ? $long_name : $pseudo;
                $this->loadModel("Auteur");
                $this->Auteur->set_dataPaste(array(
                    "PSEUDO" => $pseudo,
                    "NOM" => Bdo_Input::post('txtNom'),
                    "PRENOM" => Bdo_Input::post('txtPrenom')
                ));
                $this->Auteur->update();
                $this->view->set_var(array
                    (
                    "BODYONLOAD" => "parent.$.fancybox.close();"
                ));
            }

            // Afficher le formulaire pré-remplis
            elseif ($act == "") {
                $this->view->set_var(array
                    (
                    "URLACTION" => BDO_URL . "admin/addauteur?act=insert"
                ));
            }
            $this->view->layout = "iframe";
            $this->view->render();
        }
    }

    public function editEdition() {
        /*
         * Gestion de éditions
         */
        $this->view->set_var(array("PAGETITLE" => "Admin : Edition"));
        if (User::minAccesslevel(1)) {
            $act = Bdo_Input::post("act", Bdo_Input::get("act"));
            $edition_id = Bdo_Input::getInteger("edition_id");
            $conf = Bdo_Input::post("conf", Bdo_Input::get("conf", ""));
            $this->loadModel("Edition");
            $this->loadModel("Tome");
            $this->view->set_var(array("PAGETITLE" => "Administration des Editions"));
            $explicit = Bdo_Input::post("chkExplicite") == "checked" ? 1 : 0 ;
            // Mettre à jour les informations
            if ($act == "update") {
                $this->guardAdminMutation();
                $tome_id = Bdo_Input::postInteger("txtTomeId");
                $edition_id = Bdo_Input::postInteger("txtEditionId");
                $isbnEanFormData = $this->getIsbnEanFormData();
                if (is_file($_FILES["txtFileLoc"]["tmp_name"])) {// un fichier à uploader
                    $img_couv = imgCouvFromForm($tome_id, $edition_id);
                } else if (preg_match('/^(https?:\/\/)?([\w\-\.]+)\:?([0-9]*)\/(.*)$/', Bdo_Input::post('txtFileURL'), $url_ary)) { // un fichier à télécharger
                    $img_couv = imgCouvFromUrl2($url_ary[0], $tome_id, $edition_id);
                } else {
                    $img_couv = '';
                }
                // vérifie si l'image et temporaire et que la proposition est validée => on copie l'image
                if (Bdo_Input::post('FLAG_DTE_PARUTION') != "1")
                    $txtDateParution = Bdo_Date::completeDate(Bdo_Input::post('txtDateParution'));
                else
                    $txtDateParution = '';
               
                $this->Edition->set_dataPaste(array(
                    "ID_EDITION" => $edition_id,
                    'DTE_PARUTION' => $txtDateParution,
                    'FLAG_DTE_PARUTION' => ((Bdo_Input::post('FLAG_DTE_PARUTION') == "1") ? "1" : ""),
                    'FLAG_SANS_ISBN_EAN' => $isbnEanFormData['FLAG_SANS_ISBN_EAN'],
                    'FLAG_EAN_ISBN_IDENTIQUE' => $isbnEanFormData['FLAG_EAN_ISBN_IDENTIQUE'],
                    'ID_EDITEUR' => Bdo_Input::postInteger('txtEditeurId'),
                    'ID_COLLECTION' => Bdo_Input::postInteger('txtCollecId'),
                    'EAN' => $isbnEanFormData['EAN'],
                    'ISBN' => $isbnEanFormData['ISBN'],
                    'COMMENT' => Bdo_Input::post("txtComment"),
                    "FLG_TT" => ((Bdo_Input::post('chkTT') == "checkbox") ? "O" : "N"),
                    "VALIDATOR" => $_SESSION["userConnect"]->user_id,
                    "VALID_DTE" => date('d/m/Y H:i:s'),
                    "FLG_EXPLICIT" => $explicit
                ));


                // vérifie si la couverture a été changée
                if ($img_couv != '') {
                    $this->Edition->set_dataPaste(array("IMG_COUV" => $img_couv));
                }
                $this->Edition->update();
                if (issetNotEmpty($this->Edition->error)) {
                    exit();
                }

                echo 'Mise &agrave; jour effectu&eacute;e dans la table bd_edition<br />';


                // On rajoute un redimensionnement si le correcteur l'a voulu
                if (Bdo_Input::post("chkResize") == "checked") {
                    $id_edition = intval(Bdo_Input::post("txtEditionId"));
                    $img_couv = $this->resize_edition_image($id_edition, BDO_DIR_COUV);
                    
                }

                $redirection = BDO_URL . "admin/editalbum?alb_id=" . Bdo_Input::post("txtTomeId");
                echo GetMetaTag(1, "L'&eacute;dition a &eacute;t&eacute; mise &agrave; jour", $redirection);
                exit();
            } elseif ($act == "delete") {// EFFACEMENT D'UNE EDITION
                if ($conf == "ok") {
                    $this->guardAdminMutation();
                    $edition_id = Bdo_Input::postInteger("edition_id", 0);
                    if ($edition_id <= 0) {
                        $this->refuseAdminMutation('Identifiant d\'&eacute;dition invalide.');
                    }

                    // Determine s'il y a lieu d'effacer l'image
                    $this->Edition->set_dataPaste(array("ID_EDITION" => $edition_id));
                    $this->Edition->load();
                    $url_img = $this->Edition->IMG_COUV;
                    $id_tome = $this->Edition->ID_TOME;
                    if ($url_img != '') {
                        $filename = $url_img;
                        if (file_exists(BDO_DIR_COUV . "$filename")) {
                            unlink(BDO_DIR_COUV . "$filename");
                            echo "Couverture effac&eactue;e<br />";
                        }
                    }

                    // Efface l'édition de la base
                    $this->Edition->delete();
                    $redirection = BDO_URL . "admin/editalbum?alb_id=" . $id_tome;
                    echo GetMetaTag(1, "L'&eacute;dition a &eacute;t&eacute; &eacute;ffac&eacute;e de la base", $redirection);
                    exit();
                } else {// Affiche la demande de confirmation
                    $this->renderAdminConfirmation(array(
                        'title' => "Suppression d'une &eacute;dition",
                        'question' => 'Etes-vous s&ucirc;r de vouloir effacer l\'&eacute;dition n. ' . $edition_id . ' ?',
                        'warning' => 'Cette &eacute;dition sera d&eacute;finitivement supprim&eacute;e, ainsi que sa couverture.',
                        'fields' => array(
                            'conf' => 'ok',
                            'edition_id' => $edition_id
                        ),
                        'action' => BDO_URL . "admin/editedition?act=delete",
                        'cancel' => BDO_URL . "admin/editedition?edition_id=" . $edition_id,
                        'button' => 'Supprimer'
                    ));
                }
            } elseif ($act == "autorize") {// ACTIVATION D'UNE EDITION
                $this->guardAdminMutation();
                $edition_id = Bdo_Input::postInteger("edition_id", 0);
                if ($edition_id <= 0) {
                    $this->refuseAdminMutation('Identifiant d\'&eacute;dition invalide.');
                }
                // Commence par activer l'édition dans la base
                $this->Edition->set_dataPaste(array(
                    "ID_EDITION" => $edition_id));
                $this->Edition->load();
                $prop_img = $this->Edition->IMG_COUV;
                $this->Edition->set_dataPaste(array(
                    "PROP_STATUS" => "1",
                    "VALIDATOR" => $_SESSION["userConnect"]->user_id,
                    "VALID_DTE" => date('d/m/Y H:i:s')
                ));
                $this->Edition->update();
                // vérifit l'image
                if (substr($prop_img, 0, 3) == "tmp") {
                    $newfilename = "CV-" . sprintf("%06d", $this->Edition->ID_TOME) . "-" . sprintf("%06d", $this->Edition->ID_EDITION);
                    $strLen = strlen($prop_img);
                    $newfilename .= substr($prop_img, $strLen - 4, $strLen);
                    @copy(BDO_DIR_UPLOAD . $prop_img, BDO_DIR_COUV . $newfilename);
                    @unlink(BDO_DIR_UPLOAD . $prop_img);

                    // met à jour la référence au fichier dans la table bd_edition
                    $this->Edition->set_dataPaste(array("IMG_COUV" => $newfilename));
                    $this->Edition->update();
                }
                echo GetMetaTag(1, "L'&eacute;dition a &eacute;t&eacute; activ&eacute;e", BDO_URL . "admin/editalbum?alb_id=" . $this->Edition->ID_TOME);
                exit();
            }
// AFFICHE UN FORMULAIRE VIDE
            elseif ($act == "new") {
                // determine si une référence d'album a été passée
                 
                if (Bdo_Input::get("alb_id", "") <> "") {
                    $alb_id = Bdo_Input::getInteger("alb_id");
                    $this->Tome->set_dataPaste(array("ID_TOME" => $alb_id));
                    $this->Tome->load();
                    $alb_titre = $this->Tome->TITRE_TOME;
                } else {
                    $alb_titre = '';
                    $alb_id = '';
                }

                $this->loadModel('Serie');
                $sansIsbnEan = $this->Serie->isAlbumSansIsbnEan($alb_id);
                $url_image = BDO_URL_COUV . "default.png";
                // Creation d'un nouveau Template
                $this->view->set_var(array(
                    "URLIMAGE" => $url_image,
                    "NBUSERS" => "0",
                    "IDTOME" => $alb_id,
                    "TITRE" => $alb_titre,
                    "CHKFLAG_SANS_ISBN_EAN" => ($sansIsbnEan ? 'checked' : ''),
                    "CHKFLAG_EAN_ISBN_IDENTIQUE" => "",
                    "URLDELETE" => "javascript:alert('D&eactue;sactiv&eacute;');",
                    "ACTIONNAME" => "Enregistrer",
                    "URLACTION" => BDO_URL . "admin/editedition?act=append"
                ));
                // assigne la barre de login
                $this->view->render();
            }

// INSERE UNE NOUVELLE EDITION DANS LA BASE
            elseif ($act == "append") {
                $this->guardAdminMutation();
                $id_tome = Bdo_Input::postInteger('txtTomeId');
                $isbnEanFormData = $this->getIsbnEanFormData();

                $txtDateParution = Bdo_Date::completeDate(Bdo_Input::post('txtDateParution'));
                if (Bdo_Input::post('txtDateParution') == "")
                    $flag_dte_par = 1;
                else
                    $flag_dte_par = ((Bdo_Input::post('FLAG_DTE_PARUTION') == "1") ? "1" : "");

                $this->Edition->set_dataPaste(array(
                    "ID_TOME" => $id_tome,
                    "ID_EDITEUR" => Bdo_Input::postInteger('txtEditeurId'),
                    "ID_COLLECTION" => Bdo_Input::postInteger('txtCollecId'),
                    "DTE_PARUTION" => $txtDateParution,
                    "FLAG_DTE_PARUTION" => $flag_dte_par,
                    "FLAG_SANS_ISBN_EAN" => $isbnEanFormData['FLAG_SANS_ISBN_EAN'],
                    "FLAG_EAN_ISBN_IDENTIQUE" => $isbnEanFormData['FLAG_EAN_ISBN_IDENTIQUE'],
                    "EAN" => $isbnEanFormData['EAN'],
                    'ISBN' => $isbnEanFormData['ISBN'],
                    'COMMENT' => Bdo_Input::post("txtComment"),
                    "FLG_TT" => ((Bdo_Input::post('chkTT') == "checkbox") ? "O" : "N"),
                    "VALIDATOR" => $_SESSION["userConnect"]->user_id,
                    "VALID_DTE" => date('d/m/Y H:i:s'),
                    "FLG_EXPLICIT" => $explicit
                ));
                $this->Edition->update();
                if (issetNotEmpty($this->Edition->error)) {
                    exit();
                }
                // récupère la valeur de la dernière insertion
                $lid = $this->Edition->ID_EDITION;

                // Verifie la présence d'une image à télécharger
                if (is_file($_FILES["txtFileLoc"]["tmp_name"])) { // un fichier à uploader
                    $img_couv = imgCouvFromForm($id_tome, $lid);
                } else if (preg_match('/^(https?:\/\/)?([\w\-\.]+)\:?([0-9]*)\/(.*)$/', Bdo_Input::post('txtFileURL'), $url_ary)) { // un fichier à télécharger
                    $img_couv = imgCouvFromUrl2($url_ary[0], $id_tome, $lid);
                } else {
                    $img_couv = '';
                }

                if ($img_couv != '') {
                    // met à jour la référence au fichier dans la table bd_edition
                    $this->Edition->set_dataPaste(array("IMG_COUV" => $img_couv));
                    $this->Edition->update();
                }

                // On rajoute un redimensionnement si le correcteur l'a voulu
                if (Bdo_Input::post("chkResize") == "checked") {
                    $img_couv = $this->resize_edition_image($lid, BDO_DIR_COUV);
                    
                }
                
                echo GetMetaTag(2, "L'&eacute;dition a &eacute;t&eacute; ajout&eacute;e", (BDO_URL . "admin/editalbum?alb_id=" . $id_tome));
            }

// AFFICHER UNE EDITION
            elseif ($act == "") {

                // récupérer le nombres dutilisateurs avec cette edition dans leur collection
                $this->Edition->set_dataPaste(array("ID_EDITION" => $edition_id));

                $this->Edition->load();
                $id_edition = $this->Edition->ID_EDITION ?? -1;
                if ($id_edition == -1) {
                    // on sort : impossible de charger l'édition
                    $this->view->set_var(array(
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
                    ));
                    $this->view->addAlertPage("Edition fantôme : vous pouvez la <a href='".BDO_URL . "admin/editedition?act=delete&edition_id=" . $edition_id."'>supprimer</a>");
                } else {
                     $nbusers = intval($this->Edition->NBR_USER_ID ?? 0);

                    // Récupère l'adresse mail de l'utilisateur

                    $mail_adress = $this->Edition->EMAIL ?? Null;
                    $mailsubject = "Votre proposition de nouvelle &eacute;dition pour l'album : " . $this->Edition->TITRE_TOME ?? "";
                    $pseudo = $this->Edition->USERNAME ?? "";




                    // Determine l'URL image
                    $img = $this->Edition->IMG_COUV ?? Null;
                    if (is_null($img) | ($img == "")) {
                        $url_image = BDO_URL_COUV . "default.png";
                        $dim_image = "";
                    } else {
                        if (substr($this->Edition->IMG_COUV, 0, 3) == "tmp") { // image temporaire dans le repertoire upload
                            $url_image = BDO_URL_IMAGE . "tmp/" . $this->Edition->IMG_COUV;
                            $dim_image = imgdim(BDO_DIR_UPLOAD . $this->Edition->IMG_COUV);
                        } else {
                            $url_image = BDO_URL_COUV . $this->Edition->IMG_COUV;
                            $dim_image = imgdim(BDO_DIR_COUV . $this->Edition->IMG_COUV);
                        }
                    }

                    // détermine s'il est possible d'effacer cet album
                    if (($this->Edition->ID_EDITION == $this->Edition->ID_EDITION_DEFAULT) | ($nbusers > 0)) {
                        $url_delete = "javascript:alert('Impossible d\'effacer cette &eacute;dition');";
                    } else {
                        $url_delete = BDO_URL . "admin/editedition?act=delete&edition_id=" . $edition_id;
                    }
                    // Activation de l'edition
                    if ($this->Edition->PROP_STATUS == 0) {
                        $actionautorise = "<form method=\"post\" action=\"" . BDO_URL . "admin/editedition?act=autorize\" class=\"admin-activation-form\">"
                                . adminCsrfField()
                                . "<input type=\"hidden\" name=\"edition_id\" value=\"" . $edition_id . "\">"
                                . "<button type=\"submit\" class=\"admin-button admin-button-primary\"><span class=\"fa fa-check\" aria-hidden=\"true\"></span> Activer cette &eacute;dition</button></form>";
                        $contactuser = "propos&eacute;e par <a href=\"mailto:" . echapper($mail_adress) . "?subject=" . echapper($mailsubject) . "\" style=\"font-weight: bold;\">" . echapper($pseudo) . "</a> (" . echapper($mail_adress) . ")<br />";
                    } else {
                        $actionautorise = "";
                        $contactuser = "";

                    }

                    $this->view->set_var(array(
                        "IDTOME" => $this->Edition->ID_TOME,
                        "IDEDITION" => $edition_id,
                        "TITRE" => stripslashes($this->Edition->TITRE_TOME),
                        "IDEDIT" => $this->Edition->ID_EDITEUR,
                        "EDITEUR" => $this->Edition->NOM_EDITEUR,
                        "IDCOLLEC" => $this->Edition->ID_COLLECTION,
                        "COLLECTION" => $this->Edition->NOM_COLLECTION,
                        "DTPAR" => $this->Edition->DATE_PARUTION_EDITION,
                        "CHKFLAG_DTE_PARUTION" => (($this->Edition->FLAG_DTE_PARUTION == 1) ? 'CHECKED' : ''),
                        "CHKFLAG_SANS_ISBN_EAN" => (($this->Edition->FLAG_SANS_ISBN_EAN == 1) ? 'CHECKED' : ''),
                        "CHKFLAG_EAN_ISBN_IDENTIQUE" => (($this->Edition->FLAG_EAN_ISBN_IDENTIQUE == 1) ? 'CHECKED' : ''),
                        "COMMENT" => stripslashes($this->Edition->COMMENT_EDITION),
                        "ISTT" => isset($this->Edition->FLG_TT) ? "" : (($this->Edition->FLG_TT == 'O') ? 'checked' : ''),
                        "FLGDEF" => (($this->Edition->ID_EDITION == $this->Edition->ID_EDITION_DEFAULT ? 'O' : '')),
                        "EAN" => $this->Edition->EAN_EDITION,
                        "URLEAN" => "http://www.bdnet.com/" . $this->Edition->EAN_EDITION . "/alb.htm",
                        "ISBN" => $this->Edition->ISBN_EDITION,
                        "URLISBN" => BDO_PROTOCOL . "://www.amazon.fr/exec/obidos/ASIN/" . $this->Edition->ISBN_EDITION,
                        "URLIMAGE" => $url_image,
                        "DIMIMAGE" => $dim_image,
                        "NBUSERS" => $nbusers,
                        "VIEWUSEREDITION" => "<a href='" . BDO_URL . "admin/viewuseredition?id_edition=" . $edition_id . "'>(voir les utilisateurs)</a>",
                        "ACTIONAUTORIZE" => $actionautorise,
                        "CONTACTUSER" => $contactuser,
                        "URLDELETE" => $url_delete,
                        "URLFUSION" => BDO_URL . "admin/mergealbums?source_id=" . $this->Edition->ID_TOME,
                        "URLFUSIONEDITION" => BDO_URL . "admin/mergeeditions?source_id=" . $edition_id,
                        "URLEDITEDIT" => BDO_URL . "admin/editediteur?editeur_id=" . $this->Edition->ID_EDITEUR,
                        "URLEDITCOLL" => BDO_URL . "admin/editcollection?collec_id=" . $this->Edition->ID_COLLECTION,
                        "ACTIONNAME" => "Valider les Modifications",
                        "URLACTION" => BDO_URL . "admin/editedition?act=update",
                        "EXPLICIT_CHECKED" => $this->Edition->FLG_EXPLICIT ? "checked" : ""
                    ));
                    if ($this->Edition->DATE_PARUTION_EDITION == "0000-00-00") {
                        $this->view->set_var("PARUTION_0", "to_be_corrected");
                    }

                }
               
                $this->view->render();
            }
        } else {
            adminDenyAccess();
        }
    }

    public function editAlbum() {
        /*
         * Methode d'édition / modification / suppression d'un album
         *
         */
        $this->view->set_var(array("PAGETITLE" => "Admin : Album"));
        if (User::minAccesslevel(1)) {
            $this->loadModel("Tome");
            $this->loadModel("Serie");
            // Tableau pour les choix d'options du status des series
            $opt_status[0][0] = 0;
            $opt_status[0][1] = 'Finie';
            $opt_status[1][0] = 1;
            $opt_status[1][1] = 'En cours';
            $opt_status[2][0] = 2;
            $opt_status[2][1] = 'One Shot';
            $opt_status[3][0] = 3;
            $opt_status[3][1] = 'Interrompue/Abandonn&eacute;e';

// Tableau pour les choix d'options
            $opt_type[0][0] = 0;
            $opt_type[0][1] = 'Album';
            $opt_type[1][0] = 1;
            $opt_type[1][1] = 'Coffret';


            $act = Bdo_Input::post("act", Bdo_Input::get("act"));
            $conf = Bdo_Input::post("conf", Bdo_Input::get("conf"));
            $idtome = Bdo_Input::getInteger("idtome");
// Mettre à jour les informations
            if ($act == "update") {
                $this->guardAdminMutation();
                $this->Serie->set_dataPaste(array("ID_SERIE" => Bdo_Input::postInteger("txtSerieId")));
                $this->Serie->load(); // chargement de la série pour récupérer le genre de l'album

                $this->Tome->set_dataPaste(array(
                    "ID_TOME" => Bdo_Input::postInteger("txtTomeId"),
                    "TITRE" => Bdo_Input::post("txtTitre"),
                    "NUM_TOME" => Bdo_Input::post("txtNumTome", ""),
                    "ID_SERIE" => Bdo_Input::postInteger("txtSerieId"),
                    "PRIX_BDNET" => floatval(Bdo_Input::post("txtPrixVente")),
                    "ID_SCENAR" => Bdo_Input::postInteger("txtScenarId"),
                    "ID_DESSIN" => Bdo_Input::postInteger("txtDessiId"),
                    "ID_DESSIN_ALT" => Bdo_Input::postInteger('txtDessiAltId') ? Bdo_Input::postInteger('txtDessiAltId') : '0',
                    "ID_SCENAR_ALT" => Bdo_Input::postInteger('txtScenarAltId') ? Bdo_Input::postInteger('txtScenarAltId') : '0',
                    "ID_COLOR" => Bdo_Input::postInteger("txtColorId", "0"),
                    "ID_COLOR_ALT" => Bdo_Input::postInteger("txtColorAltId") ? Bdo_Input::postInteger("txtColorAltId") : "0",
                    "FLG_INT" => (Bdo_Input::post("chkIntegrale") == "checkbox") ? "O" : "N",
                    "FLG_TYPE" => Bdo_Input::post("lstType"),
                    "HISTOIRE" => Bdo_Input::post("txtHistoire"),
                    "ID_GENRE" => $this->Serie->ID_GENRE,
                    "ID_EDITION" => Bdo_Input::post("btnDefEdit")
                ));

                $this->Tome->update();
                if (issetNotEmpty($this->Tome->error)) {
                    exit();
                }
                echo GetMetaTag(2, "Mise &agrave; jour effectu&eacute;e", (BDO_URL . "admin/editalbum?alb_id=" . Bdo_Input::postInteger("txtTomeId")));
            }


// EFFACEMENT D'UN ALBUM
            elseif ($act == "delete") {
                if ($conf == "ok") {
                    $this->guardAdminMutation();
                    $idtome = Bdo_Input::postInteger("idtome", 0);
                    if ($idtome <= 0) {
                        $this->refuseAdminMutation('Identifiant d\'album invalide.');
                    }
                    // Efface les éditions et les couvertures correspondantes
                    $this->loadModel("Edition");
                    $dbs_edition = $this->Edition->load("c", "where bd_tome.id_tome =" . $idtome);
                    foreach ($dbs_edition->a_dataQuery as $edition) {
                        if ($edition->IMG_COUV != '') {
                            $filename = $edition->IMG_COUV;
                            if (file_exists(BDO_DIR_COUV . "$filename")) {
                                @unlink(BDO_DIR_COUV . "$filename");
                                echo "Couverture effac&eacute;e pour l'eacute;dition N" . $edition->ID_EDITION . "<br />";
                            }
                        }
                    }
                    // vide la table bd_edition
                    $this->Tome->deleteEditionForAlbum($idtome);
                    echo 'R&eacute;f&eacute;rence(s) &agrave; l\'album supprim&eacute;e(s) dans la table bd_edition<br />';

                    $this->Tome->set_dataPaste(array("ID_TOME" => $idtome));
                    $this->Tome->delete();

                    $redirection = BDO_URL . "admin";
                    echo '<META http-equiv="refresh" content="1; URL=' . $redirection . '">L\'album a &eacute;t&eacute; effac&eacute; de la table bd_tome.';
                    exit();
                } else {
                    // Affiche la demande de confirmation
                    $this->renderAdminConfirmation(array(
                        'title' => "Suppression d'un album",
                        'question' => 'Etes-vous sur de vouloir effacer l\'album n. ' . $idtome . ' ?',
                        'warning' => 'L\'album sera d&eacute;finitivement supprim&eacute;, ainsi que toutes ses &eacute;ditions et leurs couvertures.',
                        'fields' => array(
                            'conf' => 'ok',
                            'idtome' => $idtome
                        ),
                        'action' => BDO_URL . "admin/editalbum?act=delete",
                        'cancel' => BDO_URL . "admin/editalbum?alb_id=" . $idtome,
                        'button' => 'Supprimer'
                    ));
                }
            } elseif ($act == "new") {
                // AFFICHE UN FORMULAIRE VIDE
                $url_image = BDO_URL_COUV . "default.png";
                $champ_form_style = 'champ_form_desactive';



                $this->view->set_var(array(
                    "CHAMPFORMSTYLE" => $champ_form_style,
                    "URLIMAGE" => $url_image,
                    "OPTTYPE" => GetOptionValue($opt_type, 0),
                    "NBUSERS" => "0",
                    "NBUSERS2" => "0",
                    "URLSERIE" => "javascript:alert('D&eacute;sactiv&eacute;');",
                    "URLDELETE" => "javascript:alert('D&eacute;sactiv&eacute;');",
                    "URLFUSION" => "javascript:alert('D&eacute;sactiv&eacute;');",
                    "ACTIONNAME" => "Enregistrer",
                    "URLEDITSERIE" => "javascript:alert('Veuillez d\'abord enregistrer vos modifications');",
                    "URLEDITGENRE" => "javascript:alert('Veuillez d\'abord enregistrer vos modifications');",
                    "URLEDITSCEN" => "javascript:alert('Veuillez d\'abord enregistrer vos modifications');",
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
                    "OPTSTATUS" => GetOptionValue($opt_status, 0),
                   
                    
                ));
                $this->view->render();
            }


// AFFICHE UN FORMULAIRE prérempli
            elseif ($act == "newfserie") {
                $url_image = BDO_URL . "images/couv/default.png";
                $champ_form_style = 'champ_form_desactive';
                $champ_form_style_newfserie = 'champ_form_desactive_newfserie';
                // Creation d'un nouveau Template


                $id_serie = Bdo_Input::getInteger("id_serie");
                $this->loadModel('Serie');
                $this->Tome->load("c", " WHERE bd_tome.id_serie =" . $id_serie . " ORDER BY bd_tome.num_tome DESC LIMIT 1");
                
                // on met me flag explicit automaitquement si la série est dnas un genre erotique
                $listExplicit = array(17, 79, 55);
                if (in_array ($this->Tome->ID_GENRE , $listExplicit)) {
                    $explicit = "checked";
                } else {
                    $explicit = "";
                }

                $this->view->set_var(array(
                    "CHAMPFORMSTYLE" => $champ_form_style,
                    "CHAMPFORMSTYLE_NEWFSERIE" => $champ_form_style_newfserie,
                    "URLIMAGE" => $url_image,
                    "OPTTYPE" => GetOptionValue($opt_type, 0),
                    "NBUSERS" => "0",
                    "NBUSERS2" => "0",
                    "TOME" => $this->Tome->NUM_TOME + 1,
                    "IDSERIE" => $id_serie,
                    "SERIE" => $this->Tome->NOM_SERIE,
                    "IDSCEN" => $this->Tome->ID_SCENAR,
                    "SCENARISTE" => $this->Tome->scpseudo,
                    "IDSCENALT" => $this->Tome->ID_SCENAR_ALT,
                    "SCENARISTEALT" => ($this->Tome->ID_SCENAR_ALT == 0 ) ? "" : $this->Tome->scapseudo,
                    "IDDESS" => $this->Tome->ID_DESSIN,
                    "DESSINATEUR" => $this->Tome->depseudo,
                    "IDDESSALT" => $this->Tome->ID_DESSIN_ALT,
                    "DESSINATEURALT" => ($this->Tome->ID_DESSIN_ALT == 0 ) ? "" : $this->Tome->deapseudo,
                    "IDCOLOR" => $this->Tome->ID_COLOR,
                    "COLORISTE" => $this->Tome->copseudo,
                    "IDCOLORALT" => $this->Tome->ID_COLOR_ALT,
                    "COLORISTEALT" => ($this->Tome->ID_COLOR_ALT == 0 ) ? "" : $this->Tome->coapseudo,
                    "IDEDIT" => $this->Tome->ID_EDITEUR,
                    "EDITEUR" => $this->Tome->NOM_EDITEUR,
                    "IDCOLLEC" => $this->Tome->ID_COLLECTION,
                    "COLLECTION" => $this->Tome->NOM_COLLECTION,
                    "URLSERIE" => "javascript:alert('D&eacute;sactiv&eacute;');",
                    "URLDELETE" => "javascript:alert('D&eacute;sactiv&eacute;');",
                    "URLFUSION" => "javascript:alert('D&eacute;sactiv&eacute;');",
                    "ACTIONNAME" => "Enregistrer",
                    "URLEDITSERIE" => BDO_URL . "admin/editserie?serie_id=" . $this->Tome->ID_SERIE,
                    "URLEDITGENRE" => BDO_URL . "admin/editgenre?genre_id=" . $this->Tome->ID_GENRE,
                    "URLEDITSCEN" => BDO_URL . "admin/editauteur?auteur_id=" . $this->Tome->ID_SCENAR,
                    "URLEDITDESS" => BDO_URL . "admin/editauteur?auteur_id=" . $this->Tome->ID_DESSIN,
                    "URLEDITCOLOR" => BDO_URL . "admin/editauteur?auteur_id=" . $this->Tome->ID_COLOR,
                    "URLEDITSCENALT" => BDO_URL . "admin/editauteur?auteur_id=" . $this->Tome->ID_SCENAR_ALT,
                    "URLEDITDESSALT" => BDO_URL . "admin/editauteur?auteur_id=" . $this->Tome->ID_DESSIN_ALT,
                    "URLEDITCOLORALT" => BDO_URL . "admin/editauteur?auteur_id=" . $this->Tome->ID_COLOR_ALT,
                    "URLEDITEDIT" => BDO_URL . "admin/editediteur?editeur_id=" . $this->Tome->ID_EDITEUR,
                    "URLEDITCOLL" => BDO_URL . "admin/editcollection?collec_id=" . $this->Tome->ID_COLLECTION,
                    "URLEDITCOLLALT" => "javascript:alert('Veuillez d\'abord enregistrer vos modifications');",
                    "URLACTION" => BDO_URL . "admin/editalbum?act=append",
                    "EXPLICIT_CHECKED" => $explicit,
                    "CHKFLAG_SANS_ISBN_EAN" => ($this->Serie->isSansIsbnEan($id_serie) ? 'checked' : ''),
                    "CHKFLAG_EAN_ISBN_IDENTIQUE" => ""
                ));

                $this->view->render();
            }


// INSERE UN NOUVEL ALBUM DANS LA BASE
            elseif ($act == "append") {

                $this->guardAdminMutation();
                // on vérifie d'abord la date
                $isbnEanFormData = $this->getIsbnEanFormData();
                $txtDateParution = Bdo_Date::completeDate(Bdo_Input::post('txtDateParution'));
                $flgDteParution = Bdo_Input::post('FLAG_DTE_PARUTION');
                $explicit = Bdo_Input::post("chkExplicite") == "checked" ? 1 : 0 ;
                if (!Bdo_Input::post("txtTitre")) {
                    echo "Erreur : il semble que vous ayez oublié le titre :D";
                    exit();
                }
                if (!Bdo_Date::validateDate($txtDateParution) AND $flgDteParution <> "1") {
                    echo "Erreur : la date fournie est invalide et risque de générer un album fantôme :D";
                    exit();
                }
                $this->Serie->set_dataPaste(array("ID_SERIE" => Bdo_Input::postInteger("txtSerieId")));
                $this->Serie->load(); // chargement de la série pour récupérer le genre de l'album

                $this->Tome->set_dataPaste(array(
                    "TITRE" => Bdo_Input::post("txtTitre"),
                    "NUM_TOME" => Bdo_Input::post("txtNumTome", ""),
                    "ID_SERIE" => Bdo_Input::postInteger("txtSerieId"),
                    "PRIX_BDNET" => floatval(Bdo_Input::post("txtPrixVente")),
                    "ID_SCENAR" => Bdo_Input::postInteger("txtScenarId"),
                    "ID_DESSIN" => Bdo_Input::postInteger("txtDessiId"),
                    "ID_DESSIN_ALT" => Bdo_Input::postInteger('txtDessiAltId') ? Bdo_Input::postInteger('txtDessiAltId') : '0',
                    "ID_SCENAR_ALT" => Bdo_Input::postInteger('txtScenarAltId') ? Bdo_Input::postInteger('txtScenarAltId') : '0',
                    "ID_COLOR" => Bdo_Input::postInteger("txtColorId", "0"),
                    "ID_COLOR_ALT" => Bdo_Input::postInteger("txtColorAltId") ? Bdo_Input::postInteger("txtColorAltId") : "0",
                    "FLG_INT" => (Bdo_Input::post("chkIntegrale") == "checkbox") ? "O" : "N",
                    "FLG_TYPE" => Bdo_Input::post("lstType"),
                    "HISTOIRE" => Bdo_Input::post("txtHistoire"),
                    "ID_GENRE" => $this->Serie->ID_GENRE
                ));
                $this->Tome->update();
                if (issetNotEmpty($this->Tome->error)) {
                    exit();
                }
                // récupère la valeur de la dernière insertion
                $lid_tome = $this->Tome->ID_TOME;


                // insère un champ dans la table id_edition
                $this->loadModel("Edition");


                $this->Edition->set_dataPaste(array(
                    'DTE_PARUTION' => $txtDateParution,
                    'FLAG_DTE_PARUTION' => ((Bdo_Input::post('FLAG_DTE_PARUTION') == "1") ? "1" : ""),
                    'FLAG_SANS_ISBN_EAN' => $isbnEanFormData['FLAG_SANS_ISBN_EAN'],
                    'FLAG_EAN_ISBN_IDENTIQUE' => $isbnEanFormData['FLAG_EAN_ISBN_IDENTIQUE'],
                    'ID_EDITEUR' => Bdo_Input::postInteger('txtEditeurId'),
                    'ID_COLLECTION' => Bdo_Input::postInteger('txtCollecId'),
                    'EAN' => $isbnEanFormData['EAN'],
                    'ISBN' => $isbnEanFormData['ISBN'],
                    'COMMENT' => Bdo_Input::post("txtComment"),
                    "FLG_TT" => ((Bdo_Input::post('chkTT') == "checkbox") ? "O" : "N"),
                    "VALIDATOR" => $_SESSION["userConnect"]->user_id,
                    "ID_TOME" => $lid_tome,
                    "VALID_DTE" => date('d/m/Y H:i:s'),
                    "PROP_DTE" => date('d/m/Y H:i:s'),
                    "FLG_EXPLICIT" => $explicit
                ));
                $this->Edition->update();
                if (issetNotEmpty($this->Edition->error)) {
                    echo "Erreur lors de la création de l'édition !";
                    exit();
                }

                // récupère la valeur de la dernière insertion
                $lid_edition = $this->Edition->ID_EDITION;

                // renseigne cette edition comme defaut pour bd_tome
                $this->Tome->set_dataPaste(array("ID_EDITION" => $lid_edition));
                $this->Tome->update();
                if (issetNotEmpty($this->Tome->error)) {
                    exit();
                }



                // Verifie la présence d'une image à télécharger
                if (is_file($_FILES["txtFileLoc"]["tmp_name"]) | (preg_match('/^(http:\/\/)?([\w\-\.]+)\:?([0-9]*)\/(.*)$/', Bdo_Input::post('txtFileURL'), $url_ary))) {
                    if (is_file($_FILES["txtFileLoc"]["tmp_name"])) { // un fichier à uploader
                        $img_couv = imgCouvFromForm($lid_tome, $lid_edition);
                    } else if (preg_match('/^(https?:\/\/)?([\w\-\.]+)\:?([0-9]*)\/(.*)$/', $_POST['txtFileURL'], $url_ary)) { // un fichier à télécharger
                        if (empty($url_ary[4])) {
                            echo '<META http-equiv="refresh" content="5; URL=javascript:history.go(-1)">URL image incomplete. Vous allez etre redirige.';
                            exit();
                        }
                       
                        $img_couv = imgCouvFromUrl2($url_ary[0], $lid_tome, $lid_edition);
                        
                    } else {
                        $img_couv = '';
                    }
                    
                    // met à jours la référence au fichier dans la table bd_edition
                    $this->Edition->set_dataPaste(array("IMG_COUV" => $img_couv));
                    $this->Edition->update();
                    
                    if (Bdo_Input::post("chkResize") == "checked" && $img_couv != '') {
                       $img_couv = $this->resize_edition_image($lid_edition, BDO_DIR_COUV);
                       
                    }
                    
                }
                echo GetMetaTag(2, "L'album a &eacute;t&eacute; ajout&eacute;", (BDO_URL . "admin/editalbum?alb_id=" . $lid_tome));
            }


// AFFICHER UN ALBUM
            elseif ($act == "") {
                $alb_id = Bdo_Input::getInteger("alb_id");
                $this->Tome->set_dataPaste(array("ID_TOME" => $alb_id));
                $this->Tome->load();
                // récupère le nombre d'utilisateurs
                if (!isset($this->Tome->ID_TOME)) {
                    echo GetMetaTag(2, "L'album n'existe pas", (BDO_URL . "admin"));
                } else {
                    
               
                    $nb_users = $this->Tome->NBR_USER_ID_TOME;


                    $nb_comments = $this->Tome->NB_NOTE_TOME;

                    $id_edition_default = $this->Tome->ID_EDITION;

                    $champ_form_style = 'champ_form_desactive';

                    // détermine s'il est possible d'effacer cet album
                    if (($nb_users == 0) & ($nb_comments == 0)) {
                        $url_delete = BDO_URL . "admin/editalbum?act=delete&idtome=" . $this->Tome->ID_TOME;
                    } else {
                        $url_delete = "javascript:alert('Impossible');";
                    }

                    $this->view->set_var(array(
                        "CHAMPFORMSTYLE" => $champ_form_style,
                        "IDTOME" => $this->Tome->ID_TOME,
                        "TITRE" => $this->Tome->TITRE_TOME,
                        "IDSERIE" => $this->Tome->ID_SERIE,
                        "SERIE" => $this->Tome->NOM_SERIE,
                        "TRI" => $this->Tome->TRI,
                        "IDGENRE" => $this->Tome->ID_GENRE,
                        "GENRE" => $this->Tome->NOM_GENRE,
                        "OPTSTATUS" => GetOptionValue($opt_status, $this->Tome->FLG_FINI),
                        "NBTOME" => $this->Tome->NB_TOME,
                        "HISTOIRE_SERIE" => $this->Tome->HISTOIRE_SERIE,
                        "TOME" => $this->Tome->NUM_TOME,
                        "PRIX_VENTE" => $this->Tome->PRIX_BDNET,
                        "IDSCEN" => $this->Tome->ID_SCENAR,
                        "SCENARISTE" => $this->Tome->scpseudo,
                        "IDSCENALT" => $this->Tome->ID_SCENAR_ALT,
                        "SCENARISTEALT" => ($this->Tome->ID_SCENAR_ALT == 0 ) ? "" : $this->Tome->scapseudo,
                        "IDDESS" => $this->Tome->ID_DESSIN,
                        "DESSINATEUR" => $this->Tome->depseudo,
                        "IDDESSALT" => $this->Tome->ID_DESSIN_ALT,
                        "DESSINATEURALT" => ($this->Tome->ID_DESSIN_ALT == 0 ) ? "" : $this->Tome->deapseudo,
                        "IDCOLOR" => $this->Tome->ID_COLOR,
                        "COLORISTE" => $this->Tome->copseudo,
                        "IDCOLORALT" => $this->Tome->ID_COLOR_ALT,
                        "COLORISTEALT" => ($this->Tome->ID_COLOR_ALT == 0 ) ? "" : $this->Tome->coapseudo,
                        "IDEDIT" => $this->Tome->ID_EDITEUR,
                        "EDITEUR" => $this->Tome->NOM_EDITEUR,
                        "IDCOLLEC" => $this->Tome->ID_COLLECTION,
                        "COLLECTION" => $this->Tome->NOM_COLLECTION,
                        "HISTOIRE" => $this->Tome->HISTOIRE_TOME,
                        "ID_EDITION" => $this->Tome->ID_EDITION,
                        "ISINT" => (($this->Tome->FLG_INT_TOME == 'O') ? 'checked' : ''),
                        "OPTTYPE" => GetOptionValue($opt_type, $this->Tome->FLG_TYPE_TOME),
                        "NBUSERS" => $nb_users,
                        "NBUSERS2" => $nb_comments,
                        "URLDELETE" => $url_delete,
                        "URLFUSION" => BDO_URL . "admin/mergealbums?source_id=" . $this->Tome->ID_TOME,
                        "URLSPLIT" => BDO_URL . "admin/splitedition?alb_id=" . $this->Tome->ID_TOME,
                        "URLFUSIONDELETE" => BDO_URL . "admin/fusiondelete?alb_id=" . $this->Tome->ID_TOME,
                        "URLEDITSERIE" => BDO_URL . "admin/editserie?serie_id=" . $this->Tome->ID_SERIE,
                        "URLEDITGENRE" => BDO_URL . "admin/editgenre?genre_id=" . $this->Tome->ID_GENRE,
                        "URLEDITSCEN" => BDO_URL . "admin/editauteur?auteur_id=" . $this->Tome->ID_SCENAR,
                        "URLEDITDESS" => BDO_URL . "admin/editauteur?auteur_id=" . $this->Tome->ID_DESSIN,
                        "URLEDITCOLOR" => BDO_URL . "admin/editauteur?auteur_id=" . $this->Tome->ID_COLOR,
                        "URLEDITSCENALT" => BDO_URL . "admin/editauteur?auteur_id=" . $this->Tome->ID_SCENAR_ALT,
                        "URLEDITDESSALT" => BDO_URL . "admin/editauteur?auteur_id=" . $this->Tome->ID_DESSIN_ALT,
                        "URLEDITCOLORALT" => BDO_URL . "admin/editauteur?auteur_id=" . $this->Tome->ID_COLOR_ALT,
                        "URLEDITEDIT" => BDO_URL . "admin/editediteur?editeur_id=" . $this->Tome->ID_EDITEUR,
                        "URLEDITCOLL" => BDO_URL . "admin/editcollection?collec_id=" . $this->Tome->ID_COLLECTION,
                        "ACTIONNAME" => "Valider les Modifications",
                        "URLACTION" => BDO_URL . "admin/editalbum?act=update"
                    ));

                    // Affiche les informations relatives aux différentes éditions
                    $this->loadModel("Edition");
                    $dbs_edition = $this->Edition->load("c", "where PROP_STATUS not in ('98','99') and bd_tome.id_tome =" . $this->Tome->ID_TOME ." ORDER BY DATE_PARUTION_EDITION");



                    $this->view->set_var(array(
                        "NBEDITIONS" => count($dbs_edition->a_dataQuery),
                        "dbs_edition" => $dbs_edition,
                        "URLAJOUTEDITION" => BDO_URL . "admin/editedition?act=new&alb_id=" . $alb_id
                    ));

                    $this->view->render();
                 }
            }
        } else {
            adminDenyAccess();
        }
    }

    public function fusionDelete() {
        /*
         * Fusion d'album en conservant certaines éditions
         */
        // Fusionne les albums et transfère les éditions cochées
        if (!User::minAccesslevel(1)) {
            adminDenyAccess();
        }

        $act = Bdo_Input::post("act", Bdo_Input::get("act", ""));
        if ($act == "update") {
            $this->guardAdminMutation();
            $old_idtome = Bdo_Input::postInteger("txtTomeId");
            $new_idtome = Bdo_Input::postInteger("txtTome2Id");
            if (Bdo_Input::postInteger("txtTome2Id") == "") {
                echo GetMetaTag(2, "L'ID de l'album &agrave; conserver n'a pas &eacute;t&eacute; pr&eacute;cis&eacute;.", (BDO_URL . "admin/editalbum?alb_id=" . $old_idtome));
                exit();
            }

            $this->loadModel("Tome");
            $this->Tome->add_dataPaste("ID_TOME", $new_idtome);
            $this->Tome->load();
            // on récupère l'id edition à remplacer pour les utilisateurs qui auraient encore l'ancien id_tome dans leur collection
            $new_idedition = $this->Tome->ID_EDITION;
            $this->loadModel("Edition");

            $chkEdition = Bdo_Input::post("chkEdition");
            $txtCouv = Bdo_Input::post("txtCouv");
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
                        echo htmlentities($text, ENT_COMPAT, 'UTF-8') . "<br/>";
                        $text = "Le fichier " . BDO_DIR_COUV . $new_filename . " n'a donc pas été être créé.";
                        echo htmlentities($text, ENT_COMPAT, 'UTF-8') . "<br/>";
                    }
                }
                // on met à jour l'édition
                //$nb =  $this->Edition->updateTome($idedition,$new_idtome,$new_filename);
                $this->Edition->set_dataPaste(array(
                    "ID_EDITION" => $idedition,
                    "ID_TOME" => $new_idtome,
                    "IMG_COUV" => $new_filename
                ));
                $this->Edition->update();
                echo "Nombre de records modifi&eacute;es dans la table bd_edition : " . $this->Edition->affected_rows . " <br />";
            }

            // Met à jour les commentaires
            $this->loadModel("Comment");
            $nb = $this->Comment->replaceIdTome($old_idtome, $new_idtome);

            echo "Nombre de records modifi&eacute;es dans la table users_comment : " . $nb . "<br />";

            // Met à jour les carres
            $this->loadModel("Users_list_carre");
            $nb = $this->Users_list_carre->replaceIdTome($old_idtome, $new_idtome);
            echo "Nombre de records modifi&eacute;es dans la table users_list_carre : " . $nb . "<br />";

            // Met à jour les exclusions
            $this->loadModel("Users_exclusions");
            $nb = $this->Users_exclusions->replaceIdTome($old_idtome, $new_idtome);
            echo "Nombre de records modifi&eacute;es dans la table users_exclusions : " . $nb . "<br />";

            $this->loadModel("Useralbum");
            $nb = $this->Useralbum->replaceEditionFromTome($old_idtome, $new_idedition);
            echo "Nombre de records modifi&eacute;es dans la table users_album : " . $nb . "<br />";
            // Efface les éditions et les couvertures correspondantes qui peuvent rester
            // on charge les éditions retantes de l'ancien tome
            $this->Edition->load("c", " WHERE bd_tome.id_tome = " . intval($old_idtome));
            if (issetNotEmpty($this->Edition->a_dataQuery)) {
                foreach ($this->Edition->a_dataQuery as $edition) {

                    if ($edition->IMG_COUV != '') {
                        $filename = $edition->IMG_COUV;
                        if (file_exists(BDO_DIR_COUV . $filename)) {
                            @unlink(BDO_DIR_COUV . $filename);
                            echo "Couverture effac&eacute;e pour l'&eacute;dition N°" . $edition->ID_EDITION . "<br />";
                        }
                    }
                }
            }

            // vide la table bd_edition
            $this->Edition->deleteTome($old_idtome);
            echo 'R&eacute;f&eacute;rence(s) &agrave; l\'album supprim&eacute;e(s) dans la table bd_edition<br />';

            $this->Tome->add_dataPaste("ID_TOME", $old_idtome);
            $this->Tome->delete();

            echo 'R&eacute;f&eacute;rence(s) &eagrave; l\'album supprim&eacute;e(s) dans la table bd_tome<br />';



            $nb = $this->Useralbum->deleteTome($old_idtome);
            echo "Nombre de records supprim&eacute;s dans la table users_album : " . $nb . "<br />";

            echo GetMetaTag(2, "Fusion effectu&eacute;e.", (BDO_URL . "admin/editalbum?alb_id=" . intval($new_idtome)));
        }

// AFFICHER UN ALBUM
        elseif ($act == "") {

            // récupère les données principales
            $alb_id = Bdo_Input::getInteger("alb_id");
            $report_id = Bdo_Input::getInteger("report_id");
            $this->loadModel("Tome");
            $this->Tome->add_dataPaste("ID_TOME", $alb_id);
            $this->Tome->load();

            // Détermine l'affichage des infos
            $scenaristes1 = ($this->Tome->ID_SCENAR_ALT == 0) ? $this->Tome->scpseudo : $this->Tome->scpseudo . " / " . $this->Tome->scapseudo;
            $dessinateurs1 = ($this->Tome->ID_DESSIN_ALT == 0) ? $this->Tome->depseudo : $this->Tome->scdeeudo . " / " . $this->Tome->deapseudo;
            $coloristes1 = ($this->Tome->ID_COLOR_ALT == 0) ? $this->Tome->copseudo : $this->Tome->codeeudo . " / " . $this->Tome->coapseudo;
            $edcollec1 = ($this->Tome->NOM_COLLECTION == "<N/A>") ? $this->Tome->NOM_EDITEUR : $this->Tome->NOM_EDITEUR . " / " . $this->Tome->NOM_COLLECTION;

            $this->view->set_var(array(
                "IDTOME" => $this->Tome->ID_TOME,
                "TITRE" => $this->Tome->TITRE_TOME,
                "TOME" => $this->Tome->NUM_TOME,
                "SERIE" => $this->Tome->NOM_SERIE,
                "SCENARISTES" => $scenaristes1,
                "DESSINATEURS" => $dessinateurs1,
                "COLORISTES" => $coloristes1,
                "EDCOLLEC" => $edcollec1,
            ));

            if ($report_id != "") {
                // récupère les données sur le nouveau tome
                $this->Tome->add_dataPaste("ID_TOME", $report_id);
                $this->Tome->load();

                // Détermine l'affichage des infos
                $scenaristes2 = ($this->Tome->ID_SCENAR_ALT == 0) ? $this->Tome->scpseudo : $this->Tome->scpseudo . " / " . $this->Tome->scapseudo;
                $dessinateurs2 = ($this->Tome->ID_DESSIN_ALT == 0) ? $this->Tome->depseudo : $this->Tome->scdeeudo . " / " . $this->Tome->deapseudo;
                $coloristes2 = ($this->Tome->ID_COLOR_ALT == 0) ? $this->Tome->copseudo : $this->Tome->codeeudo . " / " . $this->Tome->coapseudo;
                $edcollec2 = ($this->Tome->NOM_COLLECTION == "<N/A>") ? $this->Tome->NOM_EDITEUR : $this->Tome->NOM_EDITEUR . " / " . $this->Tome->NOM_COLLECTION;

                $this->view->set_var(array(
                    "IDTOME2" => $this->Tome->ID_TOME,
                    "TITRE2" => $this->Tome->TITRE_TOME,
                    "TOME2" => $this->Tome->NUM_TOME,
                    "SERIE2" => $this->Tome->NOM_SERIE,
                    "SCENARISTES2" => $scenaristes2,
                    "DESSINATEURS2" => $dessinateurs2,
                    "COLORISTES2" => $coloristes2,
                    "EDCOLLEC2" => $edcollec2,
                ));

                // Affiche les informations relatives aux différentes éditions
                $this->loadModel("Edition");
                $dbs_edition2 = $this->Edition->load("c", " WHERE bd_tome.id_tome = " . intval($report_id));

                $nb_editions2 = count($dbs_edition2->a_dataQuery);
            }

            // Affiche les informations relatives aux différentes éditions
            $this->loadModel("Edition");
            $dbs_edition = $this->Edition->load("c", " WHERE bd_tome.id_tome = " . intval($alb_id));

            // on déclare le block à utiliser

            $this->view->set_var(array(
                "dbs_edition" => $dbs_edition,
                "dbs_edition2" => $dbs_edition2,
                "NBEDITIONS" => count($dbs_edition->a_dataQuery),
                "NBEDITIONS2" => $nb_editions2,
                "REFRESHPAGE" => "fusiondelete?alb_id=" . $alb_id,
                "URLRETOURFICHE" => BDO_URL . "admin/editalbum?alb_id=" . $alb_id,
                "ACTIONNAME" => "Transf&eacute;rer les &eacute;ditions et effacer l'album",
                "URLACTION" => BDO_URL . "admin/fusiondelete?act=update",
                "PAGETITLE" => "Admin : delete / fusion"
            ));

            $this->view->render();
        }
    }

    public function mergeAlbums() {
        if (!User::minAccesslevel(1)) {
            adminDenyAccess();
        }
        $error_msg[0] = "Album &agrave; supprimer non d&eacute;fini";
        $error_msg[1] = "Album &agrave; garder non d&eacute;fini";
        $error_msg[2] = "Album &agrave; garder et album &agrave; supprimer identiques";
        $act = Bdo_Input::post("act", Bdo_Input::get("act"));
        $conf = Bdo_Input::post("conf", Bdo_Input::get("conf"));
        $dest_id = Bdo_Input::getInteger("dest_id", 0);
        $source_id = Bdo_Input::getInteger("source_id", 0);
// Fusionne les albums
        if ($act == "merge" && $conf == "ok") {
            // EXECUTION : verrou applicatif, preflight rejoue, etapes journalisees,
            // puis redirection vers la page de l'operation (POST-Redirect-GET)
            $this->guardAdminMutation();
            $source_id = Bdo_Input::postInteger("source_id", 0);
            $dest_id = Bdo_Input::postInteger("dest_id", 0);
            $this->runMergeAlbums($source_id, $dest_id);
        }
        elseif ($act == "merge") {
            // Demande de confirmation : preflight et impacts annonces
            if ($dest_id == 0) {
                header("Location:" . BDO_URL . "admin/mergealbums?source_id=$source_id&error=1");
                exit();
            }
            if ($source_id == 0) {
                header("Location:" . BDO_URL . "admin/mergealbums?dest_id=$dest_id&error=0");
                exit();
            }
            if ($source_id == $dest_id) {
                header("Location:" . BDO_URL . "admin/mergealbums?source_id=$source_id&dest_id=$dest_id&error=2");
                exit();
            }
            $this->loadModel('AdminMergeAlbumsService');
            $service = $this->AdminMergeAlbumsService;
            try {
                $preflight = $service->preflight($source_id, $dest_id);
            }
            catch (AdminOperationException $e) {
                http_response_code($e->httpStatus());
                die($e->getMessage());
            }
            $this->renderAdminConfirmation(array(
                'title' => 'Fusion d\'albums',
                'question' => 'Fusionner l\'album n&deg;' . $source_id . ' (supprim&eacute;) dans l\'album n&deg;' . $dest_id . ' (conserv&eacute;) ?',
                'warning' => 'L\'album n&deg;' . $source_id . ' sera supprim&eacute; et ses donn&eacute;es rattach&eacute;es &agrave; l\'album n&deg;' . $dest_id . '. Cette op&eacute;ration est irr&eacute;versible.',
                'details' => $this->mergeAlbumsImpactLines($preflight),
                'fields' => array(
                    'conf' => 'ok',
                    'source_id' => $source_id,
                    'dest_id' => $dest_id
                ),
                'action' => BDO_URL . "admin/mergealbums?act=merge",
                'cancel' => BDO_URL . "admin/mergealbums?source_id=$source_id&dest_id=$dest_id",
                'button' => 'Fusionner'
            ));
        }
        elseif ($act == "resume") {
            // Reprise explicite d'une operation en echec, journalisee
            $this->guardAdminMutation();
            $this->loadModel('AdminMergeAlbumsService');
            $service = $this->AdminMergeAlbumsService;
            $op_id = Bdo_Input::postInteger("op_id", 0);
            if (!$service->acquireLock()) {
                http_response_code(409);
                die('Une autre op&eacute;ration administrative est en cours.');
            }
            $userId = isset($_SESSION['userConnect']->user_id) ? intval($_SESSION['userConnect']->user_id) : 0;
            try {
                $op = $service->resume($op_id, $userId);
                header("Location: " . BDO_URL . "admin/operation?op_id=" . intval($op->ID_ADMIN_OPERATION));
                exit();
            }
            catch (AdminOperationException $e) {
                if ($e->operationId()) {
                    header("Location: " . BDO_URL . "admin/operation?op_id=" . $e->operationId());
                    exit();
                }
                http_response_code($e->httpStatus());
                die($e->getMessage());
            }
            finally {
                $service->releaseLock();
            }
        }

// AFFICHER UN ALBUM
        elseif ($act == "") {

            // valeurs par défaut, utilisées quand un album n'est pas renseigné ou introuvable
            $this->view->set_var(array(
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
                "URLIMAGE1" => BDO_URL_COUV . "default.png",
                "URLIMAGE2" => BDO_URL_COUV . "default.png",
                "HISTOIRE1" => "", "HISTOIRE2" => "",
                "SOURCEID" => "", "DESTID" => "",
                "NBUSERS1" => "0", "NBCOMMENT1" => "0",
                "NBUSERS2" => "0", "NBCOMMENT2" => "0",
                "ERRORMESSAGE" => ""
            ));

            // REMPLISSAGE PARTIE GAUCHE
            $tome1_loaded = false;
            if ($source_id > 0) {
                $this->loadModel("Tome");
                $this->Tome->add_dataPaste("ID_TOME", $source_id);
                $this->Tome->load();
                $tome1_loaded = (1 == $this->Tome->dbSelect->nbLineResult);
            }

            if ($tome1_loaded) {
                // récupère le nombre d'utilisateurs
                $nb_comments1 = $this->Tome->NB_NOTE_TOME;

                // Determine l'URL image
                if (empty($this->Tome->IMG_COUV)) {
                    $url_image1 = BDO_URL_COUV . "default.png";
                } else {
                    $url_image1 = BDO_URL_COUV . $this->Tome->IMG_COUV;
                }
                $this->view->set_var(array(
                    "TOMEID1" => $this->Tome->ID_TOME,
                    "TITRE1" => $this->Tome->TITRE_TOME,
                    "IDSERIE1" => $this->Tome->ID_SERIE,
                    "SERIE1" => $this->Tome->NOM_SERIE,
                    "TOME1" => $this->Tome->NUM_TOME,
                    "IDGENRE1" => $this->Tome->ID_GENRE,
                    "GENRE1" => $this->Tome->NOM_GENRE,
                    "IDSCENAR1" => $this->Tome->ID_SCENAR,
                    "SCENAR1" => $this->Tome->scpseudo,
                    "IDSCENARALT1" => $this->Tome->ID_SCENAR_ALT,
                    "SCENARALT1" => $this->Tome->scapseudo,
                    "IDEDIT1" => $this->Tome->ID_EDITEUR,
                    "EDIT1" => $this->Tome->NOM_EDITEUR,
                    "IDDESS1" => $this->Tome->ID_DESSIN,
                    "DESS1" => $this->Tome->depseudo,
                    "IDDESSALT1" => $this->Tome->ID_DESSIN_ALT,
                    "DESSALT1" => $this->Tome->deapseudo,
                    "IDCOLOR1" => $this->Tome->ID_COLOR,
                    "COLOR1" => $this->Tome->copseudo,
                    "IDCOLORALT1" => $this->Tome->ID_COLOR_ALT,
                    "COLORALT1" => $this->Tome->coapseudo,
                    "IDCOLL1" => $this->Tome->ID_COLLECTION,
                    "COLL1" => $this->Tome->NOM_COLLECTION,
                    "DTEPAR1" => $this->Tome->DTE_PARUTION,
                    "URLIMAGE1" => $url_image1,
                    "HISTOIRE1" => $this->Tome->HISTOIRE_TOME,
                    "SOURCEID" => $this->Tome->ID_TOME,
                    "NBUSERS1" => $this->Tome->NBR_USER_ID_TOME,
                    "NBCOMMENT1" => $nb_comments1
                ));
            }

            //REMPLISSAGE DE LA PARTIE DROITE
            $tome2_loaded = false;
            if ($dest_id > 0) {
                $this->loadModel("Tome");
                $this->Tome->add_dataPaste("ID_TOME", $dest_id);
                $this->Tome->load();
                $tome2_loaded = (1 == $this->Tome->dbSelect->nbLineResult);
            }

            if ($tome2_loaded) {
                // Determine l'URL image
                if (empty($this->Tome->IMG_COUV)) {
                    $url_image2 = BDO_URL_COUV . "default.png";
                } else {
                    $url_image2 = BDO_URL_COUV . $this->Tome->IMG_COUV;
                }
                $this->view->set_var(array(
                    "TOMEID2" => $this->Tome->ID_TOME,
                    "TITRE2" => $this->Tome->TITRE_TOME,
                    "IDSERIE2" => $this->Tome->ID_SERIE,
                    "SERIE2" => $this->Tome->NOM_SERIE,
                    "TOME2" => $this->Tome->NUM_TOME,
                    "IDGENRE2" => $this->Tome->ID_GENRE,
                    "GENRE2" => $this->Tome->NOM_GENRE,
                    "IDSCENAR2" => $this->Tome->ID_SCENAR,
                    "SCENAR2" => $this->Tome->scpseudo,
                    "IDSCENARALT2" => $this->Tome->ID_SCENAR_ALT,
                    "SCENARALT2" => $this->Tome->scapseudo,
                    "IDEDIT2" => $this->Tome->ID_EDITEUR,
                    "EDIT2" => $this->Tome->NOM_EDITEUR,
                    "IDDESS2" => $this->Tome->ID_DESSIN,
                    "DESS2" => $this->Tome->depseudo,
                    "IDDESSALT2" => $this->Tome->ID_DESSIN_ALT,
                    "DESSALT2" => $this->Tome->deapseudo,
                    "IDCOLOR2" => $this->Tome->ID_COLOR,
                    "COLOR2" => $this->Tome->copseudo,
                    "IDCOLORALT2" => $this->Tome->ID_COLOR_ALT,
                    "COLORALT2" => $this->Tome->coapseudo,
                    "IDCOLL2" => $this->Tome->ID_COLLECTION,
                    "COLL2" => $this->Tome->NOM_COLLECTION,
                    "DTEPAR2" => $this->Tome->DTE_PARUTION,
                    "URLIMAGE2" => $url_image2,
                    "HISTOIRE2" => $this->Tome->HISTOIRE_TOME,
                    "DESTID" => $this->Tome->ID_TOME,
                    "NBUSERS2" => $this->Tome->NBR_USER_ID_TOME,
                    "NBCOMMENT2" => $this->Tome->NB_NOTE_TOME
                ));
            }
            $error = Bdo_Input::get("error", "");
            // Message d'erreur
            if (isset($error_msg[$error])) {
                $this->view->set_var("ERRORMESSAGE", $error_msg[$error]);
            }
            // Impacts annonces sur l'ecran de comparaison : informatifs,
            // recalcules a la confirmation puis rejoues a l'execution
            $a_impacts = array();
            $merge_refusal = '';
            if ($tome1_loaded && $tome2_loaded) {
                $this->loadModel('AdminMergeAlbumsService');
                $service = $this->AdminMergeAlbumsService;
                try {
                    $preflight = $service->preflight($source_id, $dest_id);
                    $a_impacts = $this->mergeAlbumsImpactLines($preflight);
                }
                catch (AdminOperationException $e) {
                    $merge_refusal = $e->getMessage();
                }
            }
            $this->view->set_var(array(
                "MERGE_IMPACT" => $a_impacts,
                "MERGE_REFUSAL" => $merge_refusal
            ));
            // variables mises à jour dans tous les cas
            $this->view->set_var(array(
                "URLREFRESH" => BDO_URL . "admin/mergealbums",
                "URLECHANGE" => BDO_URL . "admin/mergealbums?source_id=$dest_id&dest_id=$source_id",
                "URLFUSION" => BDO_URL . "admin/mergealbums?act=merge&source_id=$source_id&dest_id=$dest_id"
            ));
            $this->view->render();
        }
    }

    /**
     * Execute la fusion d'albums sous verrou applicatif puis redirige vers la
     * page de l'operation (POST-Redirect-GET). Les erreurs metier renvoient
     * vers l'operation journalisee, sans detail technique.
     */
    private function runMergeAlbums($source_id, $dest_id) {
        if (($dest_id <= 0) or ($source_id <= 0)) {
            $this->refuseAdminMutation('Album &agrave; supprimer ou album &agrave; garder non d&eacute;fini.');
        }
        if ($source_id == $dest_id) {
            $this->refuseAdminMutation('Album &agrave; garder et album &agrave; supprimer identiques.');
        }
        $this->loadModel('AdminMergeAlbumsService');
        $service = $this->AdminMergeAlbumsService;
        if (!$service->acquireLock()) {
            http_response_code(409);
            die('Une autre op&eacute;ration administrative est en cours.');
        }
        $userId = isset($_SESSION['userConnect']->user_id) ? intval($_SESSION['userConnect']->user_id) : 0;
        try {
            $op = $service->execute($source_id, $dest_id, $userId);
            header("Location: " . BDO_URL . "admin/operation?op_id=" . intval($op->ID_ADMIN_OPERATION));
            exit();
        }
        catch (AdminOperationException $e) {
            if ($e->operationId()) {
                header("Location: " . BDO_URL . "admin/operation?op_id=" . $e->operationId());
                exit();
            }
            http_response_code($e->httpStatus());
            die($e->getMessage());
        }
        finally {
            $service->releaseLock();
        }
    }

    /**
     * Lignes d'impacts affichees avant confirmation, calculees par le preflight.
     */
    private function mergeAlbumsImpactLines($preflight) {
        $impacts = $preflight['impacts'];
        $conflicts = $preflight['conflicts'];
        $a_lines = array(
            '&Eacute;ditions &agrave; d&eacute;placer : ' . intval($impacts['editions']),
            'Commentaires &agrave; d&eacute;placer : ' . intval($impacts['comments'])
            . ' (dont ' . intval($conflicts['comments']) . ' en doublon, l\'album conserv&eacute; prime)',
            'S&eacute;lections &agrave; d&eacute;placer : ' . intval($impacts['selections'])
            . ' (dont ' . intval($conflicts['selections']) . ' en doublon)',
            'Exclusions &agrave; d&eacute;placer : ' . intval($impacts['exclusions'])
            . ' (dont ' . intval($conflicts['exclusions']) . ' en doublon)',
            'R&eacute;f&eacute;rences dans les collections : ' . intval($impacts['collection_refs'])
            . ' (les &eacute;ditions conserv&eacute;es gardent leur identifiant)',
            '&Eacute;dition par d&eacute;faut de l\'album conserv&eacute; : n&deg;' . intval($preflight['default_edition'])
        );
        return $a_lines;
    }

    /**
     * Page protegee de consultation d'une operation sensible a partir de son
     * identifiant : statut, impacts appliques, reprise explicite si FAILED,
     * message de succes avec lien vers l'album conserve.
     */
    public function Operation() {
        if (!User::minAccesslevel(1)) {
            adminDenyAccess();
        }
        $op_id = Bdo_Input::getInteger("op_id", 0);
        if ($op_id <= 0) {
            http_response_code(404);
            die('Op&eacute;ration introuvable.');
        }
        $this->loadModel('AdminMergeAlbumsService');
        $service = $this->AdminMergeAlbumsService;
        $op = $service->getOperation($op_id);
        if (!$op) {
            http_response_code(404);
            die('Op&eacute;ration introuvable.');
        }

        $snapshot = json_decode((string) $op->SNAPSHOT, true);
        if (!is_array($snapshot)) $snapshot = array();
        $progression = json_decode((string) $op->PROGRESSION, true);
        if (!is_array($progression)) $progression = array();

        $sourceTitre = isset($snapshot['source']['titre']) ? $snapshot['source']['titre'] : '';
        $destTitre = isset($snapshot['target']['titre']) ? $snapshot['target']['titre'] : '';

        $a_stepLines = array();
        if (isset($progression['steps']) && is_array($progression['steps'])) {
            foreach ($progression['steps'] as $step => $result) {
                $line = $step;
                if (isset($result['moved'])) $line .= ' : ' . intval($result['moved']) . ' d&eacute;plac&eacute;(s)';
                if (isset($result['deduplicated'])) $line .= ', ' . intval($result['deduplicated']) . ' d&eacute;dupliqu&eacute;(s)';
                if (!empty($result['skipped'])) $line .= ' (d&eacute;j&agrave; appliqu&eacute;e)';
                $a_stepLines[] = $line;
            }
        }

        $statusMessages = array(
            'PREPARED' => 'Op&eacute;ration pr&eacute;par&eacute;e, aucune donn&eacute;e modifi&eacute;e &agrave; ce stade.',
            'APPLIED' => 'Mutations appliqu&eacute;es, finalisation en cours.',
            'VERIFIED' => 'Fusion termin&eacute;e avec succ&egrave;s : l\'album source a &eacute;t&eacute; supprim&eacute; et ses donn&eacute;es rattach&eacute;es &agrave; l\'album conserv&eacute;.',
            'FAILED' => 'La fusion a &eacute;chou&eacute;. Aucune &eacute;tape destructive ult&eacute;rieure n\'a &eacute;t&eacute; ex&eacute;cut&eacute;e ; la reprise est possible apr&egrave;s contr&ocirc;le.'
        );

        $this->view->set_var(array(
            "PAGETITLE" => "Administration Bdovore - Op&eacute;ration n&deg;" . intval($op->ID_ADMIN_OPERATION),
            "OP_ID" => intval($op->ID_ADMIN_OPERATION),
            "OP_TYPE" => strval($op->OP_TYPE),
            "OP_STATUS" => strval($op->STATUS),
            "OP_STATUS_MESSAGE" => isset($statusMessages[$op->STATUS]) ? $statusMessages[$op->STATUS] : '',
            "OP_SOURCE_LABEL" => 'Album n&deg;' . intval($op->SOURCE_ID) . ($sourceTitre !== '' ? ' - ' . htmlspecialchars($sourceTitre) : '') . ' (supprim&eacute;)',
            "OP_TARGET_ID" => intval($op->TARGET_ID),
            "OP_TARGET_LABEL" => 'Album n&deg;' . intval($op->TARGET_ID) . ($destTitre !== '' ? ' - ' . htmlspecialchars($destTitre) : '') . ' (conserv&eacute;)',
            "OP_STEP_LINES" => $a_stepLines,
            "OP_CAN_RESUME" => ($op->STATUS === 'FAILED' && $op->OP_TYPE === AdminMergeAlbumsService::OP_TYPE),
            "OP_TARGET_URL" => BDO_URL . "admin/editalbum?alb_id=" . intval($op->TARGET_ID),
            "OP_CANCEL_URL" => BDO_URL . "admin/mergealbums",
            "OP_RESUME_URL" => BDO_URL . "admin/mergealbums?act=resume",
            "OP_CREATED" => strval($op->CREATED_DTE),
            "OP_FINISHED" => (string) $op->FINISHED_DTE,
            "OP_ID_USER" => intval($op->ID_USER)
        ));
        $this->view->render();
    }

    public function mergeEditions() {
        if (!User::minAccesslevel(1)) {
            adminDenyAccess();
        }
        $this->view->set_var("PAGETITLE", "Fusion Edition");
        $error_msg[0] = "Edition &agrave; supprimer non d&eacute;finie";
        $error_msg[1] = "Edition &agrave; garder non d&eacute;finie";
        $error_msg[2] = "Edition &agrave; garder et &agrave; supprimer identiques";
        $act = Bdo_Input::post("act", Bdo_Input::get("act", ""));
        $dest_id = Bdo_Input::getInteger("dest_id");
        $source_id = Bdo_Input::getInteger("source_id");
        $conf = Bdo_Input::post("conf", Bdo_Input::get("conf"));
        $this->loadModel("Edition");
// Fusionne les editions
        if ($act == "merge") {
            if ($conf == "ok") {
                $this->guardAdminMutation();
                $source_id = Bdo_Input::postInteger("source_id", 0);
                $dest_id = Bdo_Input::postInteger("dest_id", 0);
                if (($dest_id <= 0) or ($source_id <= 0)) {
                    $this->refuseAdminMutation('Edition &agrave; supprimer ou edition &agrave; garder non d&eacute;finie.');
                }
                if ($source_id == $dest_id) {
                    $this->refuseAdminMutation('Edition &agrave; garder et edition &agrave; supprimer identiques.');
                }

                // Récupère les données de l'edition à mettre à jour (de destination)
                $this->Edition->add_dataPaste("ID_EDITION", $source_id);
                $this->Edition->load();
                // Efface les éditions et les couvertures correspondantes
                if ($this->Edition->IMG_COUV != '') {
                    $filename = $this->Edition->IMG_COUV;
                    if (file_exists(BDO_DIR_COUV . $filename)) {
                        @unlink(BDO_DIR_COUV . $filename);
                        echo "Couverture effac&eacute;e pour l'&eacute;dition N" . $this->Edition->ID_EDITION . "<br />";
                    }
                }

                $this->loadModel("Useralbum");
                $this->Useralbum->replaceEditionFromEdition($source_id, $dest_id);
                echo 'R&eacute;f&eacute;rence(s) &agrave; l\'&eacute;dition modifi&eacute;e(s) dans la table users_album<br />';


                // vide la table bd_edition
                $this->Edition->delete();
                echo 'R&eacute;f&eacute;rence(s) &agrave; l\'album supprim&eacute;e(s) dans la table bd_edition<br />';


                $redirection = BDO_URL . "admin/editedition?edition_id=" . $dest_id;
                echo '<META http-equiv="refresh" content="4; URL=' . $redirection . '">Les &eacute;ditions ont &eacute;t&eacute; fusionn&eacute;es.';
            } else {
                // Demande de confirmation : vérifie que source_id et dest_id ont été definis
                if ($dest_id == 0) {
                    header("Location:" . BDO_URL . "admin/mergeeditions?source_id=$source_id&error=1");
                    exit();
                }
                if ($source_id == 0) {
                    header("Location:" . BDO_URL . "admin/mergeeditions?dest_id=$dest_id&error=0");
                    exit();
                }
                if ($source_id == $dest_id) {
                    header("Location:" . BDO_URL . "admin/mergeeditions?source_id=$source_id&dest_id=$dest_id&error=2");
                    exit();
                }
                $this->renderAdminConfirmation(array(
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
                ));
            }
        }

// AFFICHER L'INTERFACE DE FUSION DES EDITIONS
        elseif ($act == "") {

            // valeurs par défaut, utilisées quand une édition n'est pas renseignée ou introuvable
            $this->view->set_var(array(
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
            ));

            // REMPLISSAGE PARTIE GAUCHE
            $edition1_loaded = false;
            if ($source_id > 0) {
                $this->Edition->add_dataPaste("ID_EDITION", $source_id);
                $this->Edition->load();
                $edition1_loaded = (1 == $this->Edition->dbSelect->nbLineResult);
            }

            if ($edition1_loaded) {
                // r�cup�re le nombre d'utilisateurs
                $nb_users1 = $this->Edition->NBR_USER_ID;

                // Determine l'URL image
                if (!$this->Edition->IMG_COUV) {
                    $url_image1 = BDO_URL_IMAGE . "couv/default.png";
                } else {
                    $url_image1 = BDO_URL_IMAGE . "couv/" . $this->Edition->IMG_COUV;
                }
                $this->view->set_var(array(
                    "EDITIONID1" => $this->Edition->ID_EDITION,
                    "EAN1" => $this->Edition->EAN_EDITION,
                    "ISBN1" => $this->Edition->ISBN_EDITION,
                    "TOMEID1" => $this->Edition->ID_TOME,
                    "TITRE1" => $this->Edition->TITRE_TOME,
                    "IDSERIE1" => $this->Edition->ID_SERIE,
                    "SERIE1" => $this->Edition->NOM_SERIE,
                    "TOME1" => $this->Edition->NUM_TOME,
                    "IDGENRE1" => $this->Edition->ID_GENRE,
                    "GENRE1" => $this->Edition->NOM_GENRE,
                    "IDSCENAR1" => $this->Edition->ID_SCENAR,
                    "SCENAR1" => $this->Edition->scpseudo,
                    "IDSCENARALT1" => $this->Edition->ID_SCENAR_ALT,
                    "SCENARALT1" => $this->Edition->scapseudo,
                    "IDEDIT1" => $this->Edition->ID_EDITEUR,
                    "EDIT1" => $this->Edition->NOM_EDITEUR,
                    "IDDESS1" => $this->Edition->ID_DESSIN,
                    "DESS1" => $this->Edition->depseudo,
                    "IDDESSALT1" => $this->Edition->ID_DESSIN_ALT,
                    "DESSALT1" => $this->Edition->deapseudo,
                    "IDCOLOR1" => $this->Edition->ID_COLOR,
                    "COLOR1" => $this->Edition->copseudo,
                    "IDCOLORALT1" => $this->Edition->ID_COLOR_ALT,
                    "COLORALT1" => $this->Edition->coapseudo,
                    "IDCOLL1" => $this->Edition->ID_COLLECTION,
                    "COLL1" => $this->Edition->NOM_COLLECTION,
                    "DTEPAR1" => $this->Edition->DATE_PARUTION_EDITION,
                    "URLIMAGE1" => $url_image1,
                    "HISTOIRE1" => $this->Edition->HISTOIRE ?? "",
                    "DESCRIPTED1" => $this->Edition->COMMENT_EDITION,
                    "SOURCEID" => $this->Edition->ID_EDITION,
                    "NBUSERS1" => $nb_users1,
                ));
            }

            //REMPLISSAGE DE LA PARTIE DROITE
            $edition2_loaded = false;
            if ($dest_id > 0) {
                // r�cup�re le nombre d'utilisateurs

                $this->Edition->add_dataPaste("ID_EDITION", $dest_id);
                $this->Edition->load();
                $edition2_loaded = (1 == $this->Edition->dbSelect->nbLineResult);
            }

            if ($edition2_loaded) {
                $nb_users2 = $this->Edition->NBR_USER_ID;


                // Determine l'URL image
                if (!$this->Edition->IMG_COUV) {
                    $url_image2 = BDO_URL_IMAGE . "couv/default.png";
                } else {
                    $url_image2 = BDO_URL_IMAGE . "couv/" . $this->Edition->IMG_COUV;
                }
                $this->view->set_var(array(
                    "EDITIONID2" => $this->Edition->ID_EDITION,
                    "EAN2" => $this->Edition->EAN_EDITION,
                    "ISBN2" => $this->Edition->ISBN_EDITION,
                    "TOMEID2" => $this->Edition->ID_TOME,
                    "TITRE2" => $this->Edition->TITRE_TOME,
                    "IDSERIE2" => $this->Edition->ID_SERIE,
                    "SERIE2" => $this->Edition->NOM_SERIE,
                    "TOME2" => $this->Edition->NUM_TOME,
                    "IDGENRE2" => $this->Edition->ID_GENRE,
                    "GENRE2" => $this->Edition->NOM_GENRE,
                    "IDSCENAR2" => $this->Edition->ID_SCENAR,
                    "SCENAR2" => $this->Edition->scpseudo,
                    "IDSCENARALT2" => $this->Edition->ID_SCENAR_ALT,
                    "SCENARALT2" => $this->Edition->scapseudo,
                    "IDEDIT2" => $this->Edition->ID_EDITEUR,
                    "EDIT2" => $this->Edition->NOM_EDITEUR,
                    "IDDESS2" => $this->Edition->ID_DESSIN,
                    "DESS2" => $this->Edition->depseudo,
                    "IDDESSALT2" => $this->Edition->ID_DESSIN_ALT,
                    "DESSALT2" => $this->Edition->deapseudo,
                    "IDCOLOR2" => $this->Edition->ID_COLOR,
                    "COLOR2" => $this->Edition->copseudo,
                    "IDCOLORALT2" => $this->Edition->ID_COLOR_ALT,
                    "COLORALT2" => $this->Edition->coapseudo,
                    "IDCOLL2" => $this->Edition->ID_COLLECTION,
                    "COLL2" => $this->Edition->NOM_COLLECTION,
                    "DTEPAR2" => $this->Edition->DATE_PARUTION_EDITION,
                    "URLIMAGE2" => $url_image2,
                    "HISTOIRE2" => $this->Edition->HISTOIRE ?? "",
                    "DESCRIPTED2" => $this->Edition->COMMENT_EDITION,
                    "DESTID" => $this->Edition->ID_EDITION,
                    "NBUSERS2" => $nb_users2,
                ));
            }
            $error = Bdo_Input::get("error", "");
            // Message d'erreur
            if (isset($error_msg[$error])) {
                $this->view->set_var("ERRORMESSAGE", $error_msg[$error]);
            }
            // variables mises� jour dans tous les cas
            $this->view->set_var(array(
                "URLEDITION1" => BDO_URL . "admin/editedition?edition_id=" . $source_id,
                "URLEDITION2" => BDO_URL . "admin/editedition?edition_id=" . $dest_id,
                "URLREFRESH" => BDO_URL . "admin/mergeeditions",
                "URLECHANGE" => BDO_URL . "admin/mergeeditions?source_id=$dest_id&dest_id=$source_id",
                "URLFUSION" => BDO_URL . "admin/mergeeditions?act=merge&source_id=$source_id&dest_id=$dest_id"
            ));
            // assigne la barre de login
            $this->view->render();
        }
    }

    public function editAuteur() {
        if (User::minAccesslevel(1)) {
            $act = Bdo_Input::post("act", Bdo_Input::get("act"));
            $conf = Bdo_Input::post("conf", Bdo_Input::get("conf"));
            $auteur_id = Bdo_Input::get("auteur_id");
            $this->view->layout = "iframe";
            $this->loadModel("Auteur");
            // Mettre à jour les informations
            if ($act == "update") {
                $this->guardAdminMutation();
                $nom = Bdo_Input::post('txtNomAuteur');
                $prenom = Bdo_Input::post('txtPrenomAuteur');
                $pseudo = (Bdo_Input::post('txtPseudoAuteur') == '' ? Bdo_Input::post('txtNomAuteur') . ", " .
                                Bdo_Input::post('txtPrenomAuteur') : Bdo_Input::post('txtPseudoAuteur') );
                $auteur_id = Bdo_Input::post("txtIdAuteur");
                $this->Auteur->set_dataPaste(array("ID_AUTEUR" => $auteur_id));
                $this->Auteur->load();
                if ($_FILES['txtFileLoc']['size'] > 0) {// un fichier à uploader
                    $img_aut = imgAutFromForm($auteur_id);
                } else if (preg_match('/^(http:\/\/)?([\w\-\.]+)\:?([0-9]*)\/(.*)$/', Bdo_Input::post('txtFileURL'), $url_ary)) { // un fichier à télécharger
                    $img_aut = imgAutFromUrl($url_ary, $auteur_id);
                } else {
                    $img_aut = '';
                }
                if (issetNotEmpty($this->Auteur->IMG_AUT) and $img_aut == "")
                    $img_aut = $this->Auteur->IMG_AUT;
                $this->Auteur->set_dataPaste(array(
                    "ID_AUTEUR" => Bdo_Input::post("txtIdAuteur"),
                    "PRENOM" => $prenom,
                    "NOM" => $nom,
                    "PSEUDO" => $pseudo,
                    "FLG_SCENAR" => Bdo_Input::post('chkScen') == 'checked' ? 1 : 0,
                    "FLG_DESSIN" => Bdo_Input::post('chkDess') == 'checked' ? 1 : 0,
                    "FLG_COLOR" => (Bdo_Input::post('chkColor') == 'checked' ? 1 : 0),
                    "FLG_SCULPT" => Bdo_Input::post('chkSculpt') == 'checked' ? 1 : 0,
                    "FLG_DESIGN" => Bdo_Input::post('chkDesign') == 'checked' ? 1 : 0,
                    "FLG_PEINT" => Bdo_Input::post('chkPeint') == 'checked' ? 1 : 0,
                    "COMMENT" => Bdo_Input::post('txtCommentaire'),
                    "DTE_NAIS" => Bdo_Input::post('txtDateNaiss'),
                    "DTE_DECES" => Bdo_Input::post('txtDateDeces'),
                    "NATIONALITE" => Bdo_Input::post('txtNation'),
                    "VALIDATOR" => $_SESSION["userConnect"]->user_id,
                    "VALID_DTE" => date('d/m/Y H:i:s'),
                    "IMG_AUT" => $img_aut
                ));
                $this->Auteur->update();
                if (issetNotEmpty($this->Auteur->error)) {
                    exit();
                }
                echo GetMetaTag(2, "Mise &agrave; jour effectu&eacute;e", (BDO_URL . "admin/editauteur?auteur_id=" . Bdo_Input::post("txtIdAuteur")));
            }

// effacement d'un auteur
            elseif ($act == "delete") {
                if ($conf == "ok") {
                    $this->guardAdminMutation();
                    $auteur_id = Bdo_Input::postInteger("auteur_id", 0);
                    if ($auteur_id <= 0) {
                        $this->refuseAdminMutation('Identifiant d\'auteur invalide.');
                    }
                    $this->Auteur->set_dataPaste(array("ID_AUTEUR" => $auteur_id));
                    $this->Auteur->delete();
                    echo 'L\'auteur a &eacute;t&eacute; effac&eacute;e de la base.';
                    exit();
                } else {// Affiche la demande de confirmation
                    $this->renderAdminConfirmation(array(
                        'title' => "Suppression d'un auteur",
                        'question' => 'Etes-vous s&ucirc;r de vouloir effacer l\'auteur n. ' . $auteur_id . ' ?',
                        'warning' => 'L\'auteur sera d&eacute;finitivement supprim&eacute; de la base.',
                        'fields' => array(
                            'conf' => 'ok',
                            'auteur_id' => $auteur_id
                        ),
                        'action' => BDO_URL . "admin/editauteur?act=delete",
                        'cancel' => BDO_URL . "admin/editauteur?auteur_id=" . $auteur_id,
                        'button' => 'Supprimer'
                    ));
                }
            }
// AFFICHE UN FORMULAIRE VIDE
            elseif ($act == "new") {

                $this->view->set_var(array
                    ("NBALBUMS" => "0",
                    "URLDELETE" => "javascript:alert('D&eacute;sactiv&eacute;');",
                    "URLFUSION" => "javascript:alert('D&eacute;sactiv&eacute;');",
                    "ACTIONNAME" => "Enregistrer",
                    "URLACTION" => BDO_URL . "admin/editauteur?act=append"
                ));

                $this->view->render();
            }

// INSERE UN NOUVEL ALBUM DANS LA BASE
            elseif ($act == "append") {
                $this->guardAdminMutation();
                $nom = Bdo_Input::post('txtNomAuteur');
                $prenom = Bdo_Input::post('txtPrenomAuteur');
                $pseudo = (Bdo_Input::post('txtPseudoAuteur') == '' ? Bdo_Input::post('txtNomAuteur') . ", " .
                                Bdo_Input::post('txtPrenomAuteur') . "'" : "'" . Bdo_Input::post('txtPseudoAuteur') );

                $this->Auteur->set_dataPaste(array(
                    "PRENOM" => $prenom,
                    "NOM" => $nom,
                    "FLG_SCENAR" => Bdo_Input::post('chkScen') == 'checked' ? 1 : 0,
                    "FLG_DESSIN" => Bdo_Input::post('chkDess') == 'checked' ? 1 : 0,
                    "FLG_COLOR" => (Bdo_Input::post('chkColor') == 'checked' ? 1 : 0),
                    "FLG_SCULPT" => Bdo_Input::post('chkSculpt') == 'checked' ? 1 : 0,
                    "FLG_DESIGN" => Bdo_Input::post('chkDesign') == 'checked' ? 1 : 0,
                    "FLG_PEINT" => Bdo_Input::post('chkPeint') == 'checked' ? 1 : 0,
                    "COMMENT" => Bdo_Input::post('txtCommentaire'),
                    "DTE_NAIS" => Bdo_Input::post('txtDateNaiss'),
                    "DTE_DECES" => Bdo_Input::post('txtDateDeces'),
                    "NATIONALITE" => Bdo_Input::post('txtNation'),
                    "VALIDATOR" => $_SESSION["userConnect"]->user_id,
                    "VALID_DTE" => date('d/m/Y H:i:s')
                ));
                $this->Auteur->update();
                $lid = $this->Auteur->ID_AUTEUR;
                //echo GetMetaTag(2, "L'auteur a &eacute;t&eacute; ajout&eacute;", (BDO_URL . "admin/editauteur?auteur_id=" . $lid));
            }

// AFFICHER UN AUTEUR
            elseif ($act == "") {

                // Compte les albums pour lesquels les auteurs ont travaillé
                $this->Auteur->set_dataPaste(array("ID_AUTEUR" => $auteur_id));
                $this->Auteur->load();
                $nb_auteur = intval($this->Auteur->getNbAlbumForAuteur($auteur_id));
                
                $wikidata = new Wikidata();
                $wikidata->user_agent = "Bdovore/1.0 (tomlameche@bdovore.com)";
                if ($this->Auteur->PSEUDO == $this->Auteur->NOM.", ".$this->Auteur->PRENOM) {
                    $search_wiki = $this->Auteur->PRENOM." ".$this->Auteur->NOM;
                } else {
                    $search_wiki = $this->Auteur->PSEUDO;
                }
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
                if(!$result->isEmpty()) {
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
                    $wikiimage =  null;
                    $wikiwebsite = null;
                    $wikibirth = null;
                    $wikideath = null;
                    $wikinationality =  null;
                    $entityId = null;
                }
                $this->view->set_var(array
                    ("IDAUTEUR" => $this->Auteur->ID_AUTEUR,
                    "PSEUDO" => stripslashes($this->Auteur->PSEUDO),
                    "NOM" => (stripslashes($this->Auteur->NOM)),
                    "PRENOM" => (stripslashes($this->Auteur->PRENOM)),
                    "ISSCENAR" => $this->Auteur->FLG_SCENAR == 1 ? "checked" : '',
                    "ISDESSIN" => $this->Auteur->FLG_DESSIN == 1 ? "checked" : '',
                    "ISCOLOR" => $this->Auteur->FLG_COLOR == 1 ? "checked" : '',
                    "ISSCULPT" => $this->Auteur->FLG_SCULPT == 1 ? "checked" : '',
                    "ISDESIGN" => $this->Auteur->FLG_DESIGN == 1 ? "checked" : '',
                    "ISPEINT" => $this->Auteur->FLG_PEINT == 1 ? "checked" : '',
                    "COMMENT" => (stripslashes(if_null_quote($this->Auteur->COMMENT))),
                    "DTNAIS" => $this->Auteur->DTE_NAIS,
                    "DTDECES" => $this->Auteur->DTE_DECES,
                    "DTNATION" => $this->Auteur->NATIONALITE,
                    "NBALBUMS" => $nb_auteur,
                    "URLDELETE" => BDO_URL . "admin/editauteur?act=delete&auteur_id=" . $this->Auteur->ID_AUTEUR,
                    "URLFUSION" => BDO_URL . "admin/mergeauteurs?source_id=" . $this->Auteur->ID_AUTEUR,
                    "ACTIONNAME" => "Valider les Modifications",
                    "URLACTION" => BDO_URL . "admin/editauteur?act=update",
                    "IMG_AUT" => ($this->Auteur->IMG_AUT ? $this->Auteur->IMG_AUT : "default_auteur.png"),
                    "WIKISEARCH" => $search_wiki,
                    "WIKILABEL" => $wikilabel,
                    "WIKIDESCRIPTION" => $wikidescription,
                    "WIKIIMAGE" => $wikiimage,
                    "WIKIBIRTH" => $wikibirth,
                    "WIKIWEBSITE" => $wikiwebsite,
                    "WIKIDEATH" => $wikideath,
                    "WIKINATIONALITY" => $wikinationality,
                    "WIKIENTITY" => $entityId));
                $this->view->render();
            }
        } else {
            adminDenyAccess();
        }
    }

    private function confirmSerieSansIsbnEan($act, $serie_id, $impact = null) {
        if (Bdo_Input::post('confirm_sans_isbn_ean') === 'ok') return;
        $fields = array('confirm_sans_isbn_ean' => 'ok', 'FLAG_SANS_ISBN_EAN' => '1');
        foreach (array('txtSerieId', 'txtSerie', 'txtGenreId', 'chkFini', 'txtNbTome', 'txtTri', 'txtSerieHist') as $name) {
            $value = Bdo_Input::post($name);
            if (!is_scalar($value)) $this->refuseAdminMutation('Données de série invalides.');
            $fields[$name] = $value;
        }
        $linkedSeries = Bdo_Input::post('idSerie', array());
        if (!is_array($linkedSeries)) $this->refuseAdminMutation('Liens de série invalides.');
        foreach (array_values($linkedSeries) as $index => $id) {
            if (!is_scalar($id)) $this->refuseAdminMutation('Lien de série invalide.');
            $fields['idSerie[' . $index . ']'] = intval($id);
        }
        $this->view->layout = 'iframe';
        $this->renderAdminConfirmation(array(
            'title' => 'Série sans EAN / ISBN',
            'question' => 'Confirmer le réglage « Sans ean / isbn » pour cette série ?',
            'warning' => 'Attention, tous les albums de cette série seront tagués « sans ean / isbn ».',
            'details' => array(
                ($impact ? intval($impact->NB_ALBUMS) : 0) . ' album(s), soit ' . ($impact ? intval($impact->NB_EDITIONS) : 0) . ' édition(s) concernée(s).',
                'Toutes les éditions seront marquées, y compris les éditions en attente. Les ISBN/EAN déjà saisis seront conservés.',
                'La case sera précochée pour les prochaines éditions ajoutées dans cette série.'
            ),
            'fields' => $fields,
            'action' => BDO_URL . 'admin/editserie?act=' . $act,
            'cancel' => BDO_URL . 'admin/editserie?' . ($serie_id ? 'serie_id=' . $serie_id : 'act=new'),
            'button' => 'Confirmer et enregistrer'
        ));
    }

    public function editSerie() {
        if (User::minAccesslevel(1)) {

// Tableau pour les choix d'options du status des series
            $opt_status[0][0] = 0;
            $opt_status[0][1] = 'Finie';
            $opt_status[1][0] = 1;
            $opt_status[1][1] = 'En cours';
            $opt_status[2][0] = 2;
            $opt_status[2][1] = 'One Shot';
            $opt_status[3][0] = 3;
            $opt_status[3][1] = 'Interrompue/Abandonn&eacute;e';

            $act = Bdo_Input::post("act", Bdo_Input::get("act"));
            $conf = Bdo_Input::post("conf", Bdo_Input::get("conf"));
            $idserie = Bdo_Input::get("idserie");
            $this->loadModel("Serie");
            $this->loadModel("Tome");
// Mettre à jour les informations
            if ($act == "update") {
                $this->guardAdminMutation();
                $serie_id = Bdo_Input::postInteger('txtSerieId');
                if ($serie_id <= 0 || !($impact = $this->Serie->getSansIsbnEanImpact($serie_id))) {
                    $this->refuseAdminMutation('Identifiant de série invalide.');
                }
                $sansIsbnEan = Bdo_Input::post('FLAG_SANS_ISBN_EAN') === '1';
                $applyToEditions = $sansIsbnEan && intval($impact->FLAG_SANS_ISBN_EAN) !== 1;
                if ($applyToEditions) $this->confirmSerieSansIsbnEan('update', $serie_id, $impact);
                $this->Serie->set_dataPaste(array(
                    "ID_SERIE" => Bdo_Input::post("txtSerieId"),
                    "NOM" => Bdo_Input::post("txtSerie"),
                    "ID_GENRE" => Bdo_Input::post('txtGenreId'),
                    "FLG_FINI" => Bdo_Input::post('chkFini'),
                    "NB_TOME" => Bdo_Input::post('txtNbTome'),
                    "TRI" => Bdo_Input::post('txtTri'),
                    "HISTOIRE" => Bdo_Input::post("txtSerieHist")
                ));
                $this->Serie->update();
                if (issetNotEmpty($this->Serie->error)) {
                    exit();
                }
                $this->Serie->setSansIsbnEan($serie_id, $sansIsbnEan, $applyToEditions);
                $this->Tome->updateGenreForSerie(Bdo_Input::postInteger("txtSerieId"), Bdo_Input::postInteger('txtGenreId'));
                
                // mise à jour des liens entre séries
                $this->loadModel("Groupeserie");
                $this->Groupeserie->deleteLiens(Bdo_Input::post("txtSerieId"));
                $listSerieLiee = Bdo_Input::post("idSerie",[]);
                if (count($listSerieLiee) > 0 ) {
                    $this->Groupeserie->addLiens(Bdo_Input::post("txtSerieId"),$listSerieLiee);
                }

                echo '<META http-equiv="refresh" content="1; URL=editserie?serie_id=' . Bdo_Input::post("txtSerieId") . '">' . "Mise &agrave; jour effectu&eacute;e";
            }

// EFFACEMENT D'UN ALBUM
            elseif ($act == "delete") {
                if ($conf == "ok") {
                    $this->guardAdminMutation();
                    $idserie = Bdo_Input::postInteger("idserie", 0);
                    if ($idserie <= 0) {
                        $this->refuseAdminMutation('Identifiant de s&eacute;rie invalide.');
                    }
                    // echo "Recherche d'album pour série ". $idserie;
                    $this->Tome->load("c", " WHERE bd_tome.id_serie = " . $idserie);
                    // echo "Load tome : vérification avant suppression pour série ".$idserie;
                    $nb_tome = $this->Tome->dbSelect->nbLineResult;
                    if ($nb_tome > 0)
                        exit('La s&eacute;rie contient encore ' . $nb_tome . ' album(s). Suppression interdite.');
                    //echo "Tentatative de suppression";
                    $this->Serie->set_dataPaste(array("ID_SERIE" => $idserie));
                    $this->Serie->delete();
                    if (issetNotEmpty($this->Serie->error)) {
                        exit();
                    }
                    echo 'La serie a &eacute;t&eacute; effac&eacute;e de la base.';
                    exit();
                } else {// Affiche la demande de confirmation
                    $this->view->layout = "iframe";
                    $this->renderAdminConfirmation(array(
                        'title' => "Suppression d'une s&eacute;rie",
                        'question' => 'Etes-vous sur de vouloir effacer la s&eacute;rie n. ' . $idserie . ' ?',
                        'warning' => 'La s&eacute;rie sera d&eacute;finitivement supprim&eacute;e de la base. La suppression est refus&eacute;e si la s&eacute;rie contient encore des albums.',
                        'fields' => array(
                            'conf' => 'ok',
                            'idserie' => $idserie
                        ),
                        'action' => BDO_URL . "admin/editserie?act=delete",
                        'cancel' => BDO_URL . "admin/editserie?serie_id=" . $idserie,
                        'button' => 'Supprimer'
                    ));
                }
            }
// AFFICHE UN FORMULAIRE VIDE
            elseif ($act == "new") {

                $this->view->set_var(array(
                    "NBALBUMS" => "0",
                    "NBAUTEURS" => "0",
                    "NBNOTES" => "0",
                    "NBCOMMENTS" => "0",
                    "STYLE_NOTATION" => "",
                    "OPTSTATUS" => GetOptionValue($opt_status, 1),
                    "URLDELETE" => "javascript:alert('Déeactue;sactiv&eactue;');",
                    "ACTIONNAME" => "Enregistrer",
                    "CHKFLAG_SANS_ISBN_EAN" => "",
                    "URLEDITGENRE" => "javascript:alert('Veuillez d\'abord enregistrer vos modifications');",
                    "URLACTION" => BDO_URL . "admin/editserie?act=append",
                    "IDSERIE" => "",
                    "SERIE" => "",
                    "TRI" => "",
                    "IDGENRE" => "",
                    "GENRE" => "",
                    "NOTE" => "",
                    "WARNING_NOTE" => "",
                    "HISTOIRE_SERIE" => "",
                    
                    "NBTOME" => "",
                    
                    
                    "URLMASSDETAIL" => "javascript:alert('Déeactue;sactiv&eactue;');",
                    "URLMASSUPDATE" => "javascript:alert('Déeactue;sactiv&eactue;');",
                    "URLMASSRENAME" => "javascript:alert('Déeactue;sactiv&eactue;');",
                    "URLMASSCOUV" => "javascript:alert('Déeactue;sactiv&eactue;');",
                    "URLAJOUTALB" => "javascript:alert('Veuillez d\'abord enregistrer vos modifications');",
                    "dbs_serie_liee" => array()
                ));
                // assigne la barre de login
                $this->view->layout = "iframe";
                $this->view->render();
            }

// INSERE UNE NOUVELLE SERIE DANS LA BASE
            elseif ($act == "append") {
                $this->guardAdminMutation();
                $sansIsbnEan = Bdo_Input::post('FLAG_SANS_ISBN_EAN') === '1';
                if ($sansIsbnEan) $this->confirmSerieSansIsbnEan('append', 0);
                if (Bdo_Input::post('txtTri') == '') {
                    $tri = substr(trim(clean_article(stripslashes(Bdo_Input::post('txtSerie')))), 0, 3);
                } else {
                    $tri = Bdo_Input::post('txtTri');
                }
                $this->Serie->set_dataPaste(array(
                    "NOM" => Bdo_Input::post("txtSerie"),
                    "ID_GENRE" => Bdo_Input::post('txtGenreId'),
                    "FLG_FINI" => Bdo_Input::post('chkFini'),
                    "NB_TOME" => Bdo_Input::post('txtNbTome'),
                    "TRI" => $tri,
                    "HISTOIRE" => Bdo_Input::post("txtSerieHist")
                ));
                $this->Serie->update();
                $lid = $this->Serie->ID_SERIE;
                $this->Serie->setSansIsbnEan($lid, $sansIsbnEan);
                echo GetMetaTag(2, "La s&eacute;rie a &eacute;t&eacute; ajout&eacute;e", (BDO_URL . "admin/editserie?serie_id=" . $lid));
            }

// AFFICHER UNE SERIE
            elseif ($act == "") {
                $champ_form_style = 'champ_form_desactive';
                $serie_id = Bdo_Input::get("serie_id");
                // Selectionne les albums présents dans la série
                $dbs_tome = $this->Tome->load("c", " WHERE bd_tome.ID_SERIE=" . $serie_id);

                $nb_tome = $this->Tome->dbSelect->nbLineResult;


                // Selectionne les auteurs ayant travaillé pour la série
                $this->loadModel("Auteur");
                $dbs_auteur = $this->Auteur->getAuteurForSerie($serie_id);
                $nb_auteur = count($dbs_auteur);


                //récupère les données dans la base
                $this->Serie->set_dataPaste(array("ID_SERIE" => $serie_id));
                $this->Serie->load();

                //affichage du message de notification de note/commentaire de membre sur la serie
                $warning_note = "";
                if ($this->Serie->NB_NOTE_SERIE == '0') {
                    $warning_note = '<div>Aucun membre n\'a not&eacute;/comment&eacute; la s&eacute;rie.</div>';
                } else {
                    $warning_note = '<div class="b">Des membres ont not&eacute;/comment&eacute; la s&eacute;rie.</div>';
                }
                $this->loadModel("Groupeserie");
                $listSerieLiee = $this->Groupeserie->getSerieLiee( $this->Serie->ID_SERIE);
                
                $this->view->set_var(array(
                    "IDSERIE" => $this->Serie->ID_SERIE,
                    "SERIE" => stripslashes($this->Serie->NOM_SERIE),
                    "TRI" => $this->Serie->TRI_SERIE,
                    "IDGENRE" => $this->Serie->ID_GENRE,
                    "GENRE" => $this->Serie->NOM_GENRE,
                    "NOTE" => $this->Serie->NB_NOTE_SERIE,
                    "WARNING_NOTE" => $warning_note,
                    "HISTOIRE_SERIE" => $this->Serie->HISTOIRE_SERIE,
                    "OPTSTATUS" => GetOptionValue($opt_status, $this->Serie->FLG_FINI_SERIE),
                    "NBTOME" => $this->Serie->NB_TOME_FINAL,
                    "NBALBUMS" => $this->Serie->NB_ALBUM,
                    "NBAUTEURS" => $nb_auteur,
                    "URLDELETE" => BDO_URL . "admin/editserie?act=delete&idserie=" . $this->Serie->ID_SERIE,
                    "ACTIONNAME" => "Valider les Modifications",
                    "CHKFLAG_SANS_ISBN_EAN" => ($this->Serie->FLAG_SANS_ISBN_EAN == 1 ? 'checked' : ''),
                    "URLEDITGENRE" => BDO_URL . "admin/editgenre?genre_id=" . $this->Serie->ID_GENRE,
                    "URLMASSDETAIL" => BDO_URL . "admin/mudetail?serie=" . $this->Serie->ID_SERIE,
                    "URLMASSUPDATE" => BDO_URL . "admin/muserie?serie=" . $this->Serie->ID_SERIE,
                    "URLMASSRENAME" => BDO_URL . "admin/murenameserie?serie=" . $this->Serie->ID_SERIE,
                    "URLMASSCOUV" => BDO_URL . "admin/mucouvserie?serie=" . $this->Serie->ID_SERIE,
                    "URLAJOUTALB" => BDO_URL . "admin/editalbum?act=newfserie&id_serie=" . $this->Serie->ID_SERIE,
                    "URLACTION" => BDO_URL . "admin/editserie?act=update",
                    "dbs_tome" => $dbs_tome,
                    "dbs_auteur" => $dbs_auteur,
                    "dbs_serie_liee" => $listSerieLiee
                ));

                $this->view->layout = "iframe";
                $this->view->render();
            }
        } else {
            adminDenyAccess();
        }
    }

    public function editGenre() {
        if (User::minAccesslevel(1)) {
            $this->loadModel("Genre");
            $act = Bdo_Input::post("act", Bdo_Input::get("act", ""));
            $genre_id = Bdo_Input::getInteger("genre_id");
            if ($act == "update") {
                $this->guardAdminMutation();
                $this->Genre->set_dataPaste(array("ID_GENRE" => Bdo_Input::postInteger("txtIdGenre")));
                $this->Genre->load();
                $this->Genre->set_dataPaste(array("LIBELLE" => Bdo_Input::post('txtGenre'), "ORIGINE" => Bdo_Input::post('origine')));
                $this->Genre->update();
                if (issetNotEmpty($this->Genre->error)) {
                    /*
                     * Erreur : on envoit les infos
                     */
                    exit;
                }

                $this->view->addAlertPage("Mise &agrave; jour effectu&eacute;e");
                $this->view->addPhtmlFile('alert', 'BODY');
                $this->view->set_var("BODYONLOAD", "history.go(-1);");
                $this->view->layout = "iframe";
                $this->view->render();
            }
            // EFFACEMENT D'UN GENRE
            elseif ($act == "delete") {
                $conf = Bdo_Input::post("conf", Bdo_Input::get("conf"));
                if ($conf == "ok") {
                    $this->guardAdminMutation();
                    $genre_id = Bdo_Input::postInteger("genre_id", 0);
                    if ($genre_id <= 0) {
                        $this->refuseAdminMutation('Identifiant de genre invalide.');
                    }


                    $this->Genre->set_dataPaste(array("ID_GENRE" => $genre_id));
                    $this->Genre->load();
                    $this->Genre->delete();
                    $redirection = BDO_URL . "admin";
                    echo 'Le genre a &eacute;t&eacute; effac&eacute; de la base.<script>window.close();</script>';
                    exit();
                } else {// Affiche la demande de confirmation
                    $this->view->layout = "iframe";
                    $this->renderAdminConfirmation(array(
                        'title' => "Suppression d'un genre",
                        'question' => 'Etes-vous s&ucirc;r de vouloir effacer le genre n. ' . $genre_id . ' ?',
                        'warning' => 'Le genre sera d&eacute;finitivement supprim&eacute; de la base.',
                        'fields' => array(
                            'conf' => 'ok',
                            'genre_id' => $genre_id
                        ),
                        'action' => BDO_URL . "admin/editgenre?act=delete",
                        'cancel' => BDO_URL . "admin/editgenre?genre_id=" . $genre_id,
                        'button' => 'Supprimer'
                    ));
                }
            }
            // AFFICHE UN FORMULAIRE VIDE
            elseif ($act == "new") {
                // Creation d'un nouveau Template

                $this->view->set_var(array(
                    "NBSERIES" => "0",
                    "URLDELETE" => "javascript:alert('D&eacute;sactiv&eacute;');",
                    "URLFUSION" => "javascript:alert('D&eacute;sactiv&eacute;');",
                    "ACTIONNAME" => "Enregistrer",
                    "URLACTION" => BDO_URL . "admin/editgenre?act=append",
                    "IDGENRE" => "",
                    "GENRE" => "",
                    "ORIGINE" => ""
                ));
                $this->view->layout = "iframe";
                $this->view->render();
            }

// INSERE UN NOUVEAU GENRE DANS LA BASE
            elseif ($act == "append") {
                $this->guardAdminMutation();
                $this->Genre->set_dataPaste(array("LIBELLE" => Bdo_Input::post('txtGenre'), "ORIGINE" => Bdo_Input::post('origine')));
                $this->Genre->update();
                $lid = $this->Genre->ID_GENRE;
                echo GetMetaTag(2, "Le nouveau genre a &eacute;t&eacute; ajout&eacute;", (BDO_URL . "admin/editgenre?genre_id=" . $lid));
            }

// AFFICHER UN GENRE
            elseif ($act == "") {

                // Compte les albums pour lesquels les auteurs ont travaillé
                $genre_id = Bdo_Input::getInteger("genre_id");
                $nb_serie = $this->Genre->getNbSerieForGenre($genre_id);

                //récupère les données utilisateur dans la base de données
                $this->Genre->set_dataPaste(array("ID_GENRE" => $genre_id));
                $this->Genre->load();
                $this->view->set_var(array(
                    "IDGENRE" => $this->Genre->ID_GENRE,
                    "GENRE" => stripslashes($this->Genre->LIBELLE),
                    "ORIGINE" => $this->Genre->ORIGINE,
                    "NBSERIES" => $nb_serie,
                    "URLDELETE" => BDO_URL . "admin/editgenre?act=delete&genre_id=" . $genre_id,
                    "URLFUSION" => BDO_URL . "admin/mergegenre?source_id=" . $genre_id,
                    "ACTIONNAME" => "Valider les Modifications",
                    "URLACTION" => BDO_URL . "admin/editgenre?act=update"
                ));
                $this->view->layout = "iframe";
                $this->view->render();
            }
        } else {
            adminDenyAccess();
        }
    }

    public function editEditeur() {
        if (User::minAccesslevel(1)) {
            $this->loadModel("Editeur");
            $act = Bdo_Input::post("act", Bdo_Input::get("act", ""));
            $editeur_id = Bdo_Input::getInteger("editeur_id");
            // Mettre à jour les informations
            if ($act == "update") {
                $this->guardAdminMutation();
                $this->Editeur->set_dataPaste(array(
                    "ID_EDITEUR" => Bdo_Input::postInteger("txtIdEditeur"),
                    "NOM" => Bdo_Input::post('txtNomEditeur'),
                    "URL_SITE" => Bdo_Input::post('txtUrlSite')
                ));
                $this->Editeur->update();
                if (notIssetOrEmpty($this->Editeur->error)) {
                    exit;
                }
                $this->view->addAlertPage("Mise &agrave; jour effectu&eacute;e");
                $this->view->addPhtmlFile('alert', 'BODY');
                //$this->view->set_var("BODYONLOAD", "history.go(-1);");
                $this->view->layout = "iframe";
                $this->view->render();
            }

// EFFACEMENT D'UN ALBUM
            elseif ($act == "delete") {
                $conf = Bdo_Input::post("conf", Bdo_Input::get("conf", ""));
                if ($conf == "ok") {
                    $this->guardAdminMutation();
                    $editeur_id = Bdo_Input::postInteger("editeur_id", 0);
                    if ($editeur_id <= 0) {
                        $this->refuseAdminMutation('Identifiant d\'&eacute;diteur invalide.');
                    }
                    $this->Editeur->set_dataPaste(array("ID_EDITEUR" => $editeur_id));
                    $this->Editeur->load();
                    $this->Editeur->delete();

                    echo 'L\'&eacutediteur a &eacutet&eacute effac&eacute de la base.';
                    exit();
                } else {// Affiche la demande de confirmation
                    $this->view->layout = "iframe";
                    $this->renderAdminConfirmation(array(
                        'title' => "Suppression d'un &eacute;diteur",
                        'question' => 'Etes-vous sur de vouloir effacer l\'&eacutediteur n. ' . $editeur_id . ' ?',
                        'warning' => 'L\'&eacute;diteur sera d&eacute;finitivement supprim&eacute; de la base.',
                        'fields' => array(
                            'conf' => 'ok',
                            'editeur_id' => $editeur_id
                        ),
                        'action' => BDO_URL . "admin/editediteur?act=delete",
                        'cancel' => BDO_URL . "admin/editediteur?editeur_id=" . $editeur_id,
                        'button' => 'Supprimer'
                    ));
                }
            }
// AFFICHE UN FORMULAIRE VIDE
            elseif ($act == "new") {

                $this->view->set_var(array
                    ("NBCOLLEC" => "0",
                    "URLDELETE" => "javascript:alert('D&eacutesactiv&eacute');",
                    "URLADDCOLLEC" => "javascript:alert('D&eacutesactiv&eacute');",
                    "URLFUSION" => "javascript:alert('D&eacutesactiv&eacute');",
                    "ACTIONNAME" => "Enregistrer",
                    "URLACTION" => BDO_URL . "admin/editediteur?act=append",
                     "ID_EDITEUR" => "",
                    "NOM" => "",
                    "URLWEBSITE" => ""
                ));
                $this->view->layout = "iframe";
                $this->view->render();
            }
// INSERE UN NOUVEL EDITEUR DANS LA BASE
            elseif ($act == "append") {
                $this->guardAdminMutation();
                $this->Editeur->set_dataPaste(array(
                    "NOM" => Bdo_Input::post("txtNomEditeur"),
                    "URL_SITE" => Bdo_Input::post("txtUrlSite")
                ));
                $this->Editeur->update();
                $lid = $this->Editeur->ID_EDITEUR;

                // on ajpute la collection par défaut
                // Insère un collection <N/A> pour cet éditeur
                $this->loadModel("Collection");
                $this->Collection->set_dataPaste(array(
                    "ID_EDITEUR" => $lid,
                    "NOM" => "<N/A>"
                ));
                $this->Collection->update();

                echo GetMetaTag(2, "L'&eacute;diteur a &eacute;t&eacute; ajout&eacute;", (BDO_URL . "admin/editediteur?editeur_id=" . $lid));
            }

// AFFICHER UN EDITEUR
            elseif ($act == "") {

                $this->loadModel("Collection");
                $dbs_collection = $this->Collection->load("c", " WHERE bd_editeur.id_editeur=" . $editeur_id);


                $nb_collec = $this->Collection->dbSelect->nbLineResult;

                //récupère les données editeur dans la base de données
                $this->Editeur->set_dataPaste(array("ID_EDITEUR" => $editeur_id));
                $this->Editeur->load();
                $this->view->set_var(array
                    ("IDEDITEUR" => $this->Editeur->ID_EDITEUR,
                    "NOM" => $this->Editeur->NOM,
                    "URLWEBSITE" => $this->Editeur->URL_SITE,
                    "NBCOLLEC" => $nb_collec,
                    "URLDELETE" => BDO_URL . "admin/editediteur?act=delete&editeur_id=" . $editeur_id,
                    "URLFUSION" => BDO_URL . "admin/mergeediteurs?source_id=" . $editeur_id,
                    "URLADDCOLLEC" => BDO_URL . "admin/editcollection?act=new&editeur_id=" . $editeur_id,
                    "ACTIONNAME" => "Valider les Modifications",
                    "dbs_collection" => $dbs_collection,
                    "URLACTION" => BDO_URL . "admin/editediteur?act=update"));
                $this->view->layout = "iframe";
                $this->view->render();
            }
        } else {
            adminDenyAccess();
        }
    }

    public function mergeEditeurs() {
        if (!User::minAccesslevel(1))
            adminDenyAccess();


        $error_msg[0] = "Editeur à supprimer non défini";
        $error_msg[1] = "Editeur à garder non défini";
        $error_msg[2] = "Editeur à garder et album à supprimer identiques";
        $act = Bdo_Input::post("act", Bdo_Input::get("act"));
        $conf = Bdo_Input::post("conf", Bdo_Input::get("conf"));
        $dest_id = Bdo_Input::getInteger("dest_id", 0);
        $source_id = Bdo_Input::getInteger("source_id", 0);
        $this->loadModel("Editeur");
        if ($act == "merge") {
            if ($conf == "ok") {
                $this->guardAdminMutation();
                $source_id = Bdo_Input::postInteger("source_id", 0);
                $dest_id = Bdo_Input::postInteger("dest_id", 0);
                if (($dest_id <= 0) or ($source_id <= 0)) {
                    $this->refuseAdminMutation('Editeur &agrave; supprimer ou editeur &agrave; garder non d&eacute;fini.');
                }
                if ($source_id == $dest_id) {
                    $this->refuseAdminMutation('Editeur &agrave; garder et editeur &agrave; supprimer identiques.');
                }

                $this->loadModel("Edition");
                $this->loadModel("Collection");
                // Met � jour l'information contenue dans la base de donn�es
                $nb = $this->Edition->replaceIdEditeur($source_id, $dest_id);
                echo "Nombre de records modifi&eacute;es dans la table bd_edition : " . $nb . "<br />";

                // Met � jour la table collection
                $nb = $this->Collection->replaceIdEditeur($source_id, $dest_id);
                echo "Nombre de records modifi&eacute;es dans la table bd_collection : " . $nb . "<br />";

                // Supprime l'ancien editeur
                $this->Editeur->add_dataPaste("ID_EDITEUR", $source_id);
                $this->Editeur->delete();
                echo "Nombre de records modifi&eacute;es dans la table bd_editeur : " . 1 . "<br />";

                $redirection = BDO_URL . "admin";
                echo '<META http-equiv="refresh" content="4; URL=' . $redirection . '">Les &eacute;diteurs ont &eacute;t&eacute; fusionn&eacute;s.';
            } else {
                // Demande de confirmation : vérifie que source_id et dest_id ont été defini
                if ($dest_id == 0) {
                    header("Location:" . BDO_URL . "admin/mergeediteurs?source_id=$source_id&error=1");
                    exit();
                }
                if ($source_id == 0) {
                    header("Location:" . BDO_URL . "admin/mergeediteurs?dest_id=$dest_id&error=0");
                    exit();
                }

                if ($source_id == $dest_id) {
                    header("Location:" . BDO_URL . "admin/mergeediteurs?source_id=$source_id&dest_id=$dest_id&error=2");
                    exit();
                }

                $this->renderAdminConfirmation(array(
                    'title' => 'Fusion d\'&eacute;diteurs',
                    'question' => 'Fusionner l\'&eacute;diteur n&deg;' . $source_id . ' (supprim&eacute;) dans l\'&eacute;diteur n&deg;' . $dest_id . ' (conserv&eacute;) ?',
                    'warning' => 'L\'&eacute;diteur n&deg;' . $source_id . ' sera supprim&eacute; et ses collections et &eacute;ditions rattach&eacute;es &agrave; l\'&eacute;diteur n&deg;' . $dest_id . '. Cette op&eacute;ration est irr&eacute;versible.',
                    'fields' => array(
                        'conf' => 'ok',
                        'source_id' => $source_id,
                        'dest_id' => $dest_id
                    ),
                    'action' => BDO_URL . "admin/mergeediteurs?act=merge",
                    'cancel' => BDO_URL . "admin/mergeediteurs?source_id=$source_id&dest_id=$dest_id",
                    'button' => 'Fusionner'
                ));
            }
        }



// AFFICHER
        elseif ($act == "") {
            $this->loadModel("User");

            // valeurs par défaut, utilisées quand un éditeur n'est pas renseigné ou introuvable
            $this->view->set_var(array(
                "EDITEURID1" => "", "EDITEURID2" => "",
                "EDITEUR1" => "", "EDITEUR2" => "",
                "URLEDITEDIT1" => "javascript:alert('D&eacute;sactiv&eacute;')",
                "URLEDITEDIT2" => "javascript:alert('D&eacute;sactiv&eacute;')",
                "URLSITE1" => "", "URLSITE2" => "",
                "SOURCEID" => "", "DESTID" => "",
                "NBUSERS1" => "0", "NBUSERS2" => "0",
                "ERRORMESSAGE" => ""
            ));

            // REMPLISSAGE PARTIE GAUCHE
            $editeur1_loaded = false;
            if ($source_id > 0) {
                // r�cup�re le nombre d'utilisateurs
                $nb_users1 = $this->User->countUserBy("editeur", $source_id);

                // r�cup�re les donn�es principales
                $this->Editeur->add_dataPaste("ID_EDITEUR", intval($source_id));
                $this->Editeur->load();
                $editeur1_loaded = (1 == $this->Editeur->dbSelect->nbLineResult);
            }

            if ($editeur1_loaded) {
                $this->view->set_var(array
                    ("EDITEURID1" => $this->Editeur->ID_EDITEUR,
                    "URLEDITEDIT1" => BDO_URL . "admin/adminediteurs?editeur_id=" . $this->Editeur->ID_EDITEUR,
                    "EDITEUR1" => $this->Editeur->NOM,
                    "URLSITE1" => $this->Editeur->URL_SITE,
                    "SOURCEID" => $this->Editeur->ID_EDITEUR,
                    "NBUSERS1" => $nb_users1
                ));
            }

            //REMPLISSAGE DE LA PARTIE DROITE
            $editeur2_loaded = false;
            if ($dest_id > 0) {
                // r�cup�re le nombre d'utilisateurs
                $nb_users2 = $this->User->countUserBy("editeur", $dest_id);

                // r�cup�re les donn�es principales
                $this->Editeur->add_dataPaste("ID_EDITEUR", intval($dest_id));
                $this->Editeur->load();
                $editeur2_loaded = (1 == $this->Editeur->dbSelect->nbLineResult);
            }

            if ($editeur2_loaded) {
                $this->view->set_var(array
                    ("EDITEURID2" => $this->Editeur->ID_EDITEUR,
                    "URLEDITEDIT2" => BDO_URL . "admin/adminediteurs?editeur_id=" . $this->Editeur->ID_EDITEUR,
                    "EDITEUR2" => $this->Editeur->NOM,
                    "URLSITE2" => $this->Editeur->URL_SITE,
                    "DESTID" => $this->Editeur->ID_EDITEUR,
                    "NBUSERS2" => $nb_users2
                ));
            }
            $error = Bdo_Input::get("error", "");
            // Message d'erreur
            if (isset($error_msg[$error])) {
                $this->view->set_var("ERRORMESSAGE", $error_msg[$error]);
            }


            // variables mises� jour dans tous les cas
            $this->view->set_var(array
                ("URLREFRESH" => BDO_URL . "admin/mergeediteurs",
                "URLECHANGE" => BDO_URL . "admin/mergeediteurs?source_id=$dest_id&dest_id=$source_id",
                "URLFUSION" => BDO_URL . "admin/mergeediteurs?act=merge&source_id=$source_id&dest_id=$dest_id"
            ));

            $this->view->render();
        }
    }

    public function mergeAuteurs() {
        $error_msg[0] = "Auteur à supprimer non défini";
        $error_msg[1] = "Auteur à garder non défini";
        $error_msg[2] = "Auteur à garder et auteur à fusionner identiques";
        if (!User::minAccesslevel(1))
            adminDenyAccess();

        $source_id = Bdo_Input::getInteger("source_id");
        $dest_id = Bdo_Input::getInteger("dest_id");
        $act = Bdo_Input::post("act", Bdo_Input::get("act",""));
        $conf = Bdo_Input::post("conf", Bdo_Input::get("conf"));
        $this->loadModel("Auteur");

        if ($act == "merge") {
            if ($conf == "ok") {
                $this->guardAdminMutation();
                $source_id = Bdo_Input::postInteger("source_id", 0);
                $dest_id = Bdo_Input::postInteger("dest_id", 0);
                if (($dest_id <= 0) or ($source_id <= 0)) {
                    $this->refuseAdminMutation('Auteur &agrave; supprimer ou auteur &agrave; garder non d&eacute;fini.');
                }
                if ($source_id == $dest_id) {
                    $this->refuseAdminMutation('Auteur &agrave; garder et auteur &agrave; supprimer identiques.');
                }

                $modif = $this->Auteur->replaceAuteur($source_id, $dest_id);

                echo "Nombre de records modifiées dans la table bd_tome : " . $modif . "<br>";

                // Supprime l'ancien auteur
                $this->Auteur->set_dataPaste(array("ID_AUTEUR" => $source_id));
                 $this->Auteur->delete();

                echo "Auteur supprim&eacute; <br>";

                $redirection = BDO_URL . "admin";
                echo '<META http-equiv="refresh" content="4; URL=' . $redirection . '">Les auteurs ont été fusionnés.';
            } else {
                // Demande de confirmation : vérifie que source_id et dest_id ont été defini
                if ($dest_id == 0) {
                    header("Location:" . BDO_URL . "admin/mergeauteurs?source_id=$source_id&error=1");
                    exit();
                }
                if ($source_id == 0) {
                    header("Location:" . BDO_URL . "admin/mergeauteurs?dest_id=$dest_id&error=0");
                    exit();
                }

                if ($source_id == $dest_id) {
                    header("Location:" . BDO_URL . "admin/mergeauteurs?source_id=$source_id&dest_id=$dest_id&error=2");
                    exit();
                }

                $this->renderAdminConfirmation(array(
                    'title' => 'Fusion d\'auteurs',
                    'question' => 'Fusionner l\'auteur n&deg;' . $source_id . ' (supprim&eacute;) dans l\'auteur n&deg;' . $dest_id . ' (conserv&eacute;) ?',
                    'warning' => 'L\'auteur n&deg;' . $source_id . ' sera supprim&eacute; et ses albums rattach&eacute;s &agrave; l\'auteur n&deg;' . $dest_id . '. Cette op&eacute;ration est irr&eacute;versible.',
                    'fields' => array(
                        'conf' => 'ok',
                        'source_id' => $source_id,
                        'dest_id' => $dest_id
                    ),
                    'action' => BDO_URL . "admin/mergeauteurs?act=merge",
                    'cancel' => BDO_URL . "admin/mergeauteurs?source_id=$source_id&dest_id=$dest_id",
                    'button' => 'Fusionner'
                ));
            }
        }

        // AFFICHER
        elseif ($act == "") {

            // valeurs par défaut, utilisées quand un auteur n'est pas renseigné ou introuvable
            $this->view->set_var(array(
                "AUTEUR1" => null,
                "AUTEUR2" => null,
                "NBALBUM1" => "0",
                "NBALBUM2" => "0",
                "URLEDIT1" => "javascript:alert('Désactivé')",
                "URLEDIT2" => "javascript:alert('Désactivé')",
                "ERRORMESSAGE" => ""
            ));

            // REMPLISSAGE PARTIE GAUCHE
            $auteur1_loaded = false;
            if ($source_id > 0) {
                // récupère le nombre d'utilisateurs
                $nb_album = $this->Auteur->getNbAlbumForAuteur($source_id);

                // récupère les données principales
                $this->Auteur->set_dataPaste(array(
                    "ID_AUTEUR" => $source_id
                ));
                $auteur1 = $this->Auteur->load();
                $auteur1_loaded = (1 == $auteur1->nbLineResult);
            }

            if ($auteur1_loaded) {
                $this->view->set_var(array
                    (
                    "AUTEUR1" => $auteur1->a_dataQuery[0],
                    "NBALBUM1" => $nb_album,
                    "URLEDIT1" => BDO_URL."admin/editauteur?auteur_id=".$source_id
                ));
            }

            //REMPLISSAGE DE LA PARTIE DROITE
            $auteur2_loaded = false;
            if ($dest_id > 0) {
                // récupère le nombre d'utilisateurs
                $nb_album2 = $this->Auteur->getNbAlbumForAuteur($dest_id);

                // récupère les données principales
                $this->Auteur->set_dataPaste(array(
                    "ID_AUTEUR" => $dest_id
                ));
                $auteur2 = $this->Auteur->load();
                $auteur2_loaded = (1 == $auteur2->nbLineResult);
            }

            if ($auteur2_loaded) {
                $this->view->set_var(array
                    (
                    "AUTEUR2" => $auteur2->a_dataQuery[0],
                    "NBALBUM2" => $nb_album2,
                    "URLEDIT2" => BDO_URL."admin/editauteur?auteur_id=".$dest_id
                ));
            }
            $error = Bdo_Input::get("error", "");
            // Message d'erreur
            if (isset($error_msg[$error])) {
                $this->view->set_var("ERRORMESSAGE", $error_msg[$error]);
            }


            // variables misesà jour dans tous les cas
            $this->view->set_var(array
                ("URLREFRESH" => BDO_URL . "admin/mergeauteurs",
                "URLECHANGE" => BDO_URL . "admin/mergeauteurs?source_id=$dest_id&dest_id=$source_id",
                "URLFUSION" => BDO_URL . "admin/mergeauteurs?act=merge&source_id=$source_id&dest_id=$dest_id"
            ));

            // assigne la barre de login

        }
        $this->view->render();
    }

    public function editCollection() {
        /*
         * Methode d'ajout / suppression / modification d'une collection
         */
        if (User::minAccesslevel(1)) {
            $act = Bdo_Input::post("act", Bdo_Input::get("act", ""));
            $conf = Bdo_Input::post("conf", Bdo_Input::get("conf", ""));
            $collec_id = Bdo_Input::getInteger("collec_id");
            $this->loadModel("Collection");
            // Mettre à jour les informations
            if ($act == "update") {
                $this->guardAdminMutation();
                $this->Collection->set_dataPaste(array(
                    "NOM" => Bdo_Input::post('txtNomColl'),
                    "ID_EDITEUR" => Bdo_Input::post('txtEditeurId'),
                    "ID_COLLECTION" => Bdo_Input::postInteger("txtIdColl")
                ));
                $this->Collection->update();
                echo '<META http-equiv="refresh" content="2; URL=javascript:history.go(-1)">' . "Mise &agrave; jour effectu&eacute;e";
            }

// EFFACEMENT D'UNE COLLECTION
            elseif ($act == "delete") {
                if ($conf == "ok") {
                    $this->guardAdminMutation();
                    $collec_id = Bdo_Input::postInteger("collec_id", 0);
                    if ($collec_id <= 0) {
                        $this->refuseAdminMutation('Identifiant de collection invalide.');
                    }
                    $this->Collection->set_dataPaste(array("ID_COLLECTION" => $collec_id));
                    $this->Collection->delete();

                    echo 'La collection a &eacute;t&eacute; effac&eacute;e de la base.';
                    exit();
                } else {
                    // Affiche la demande de confirmation
                    $this->view->layout = "iframe";
                    $this->renderAdminConfirmation(array(
                        'title' => "Suppression d'une collection",
                        'question' => 'Etes-vous s&ucirc;r de vouloir effacer la collection  n. ' . $collec_id . ' ?',
                        'warning' => 'La collection sera d&eacute;finitivement supprim&eacute;e de la base.',
                        'fields' => array(
                            'conf' => 'ok',
                            'collec_id' => $collec_id
                        ),
                        'action' => BDO_URL . "admin/editcollection?act=delete",
                        'cancel' => BDO_URL . "admin/editcollection?collec_id=" . $collec_id,
                        'button' => 'Supprimer'
                    ));
                }
            }
// AFFICHE UN FORMULAIRE VIDE
            elseif ($act == "new") {
                $editeur_id = Bdo_Input::getInteger("editeur_id", 0);
                if ($editeur_id) {// Un éditeur a été passé dans l'URL
                    $this->loadModel("Editeur");
                    $this->Editeur->set_dataPaste(array("ID_EDITEUR" => $editeur_id));
                    $this->Editeur->load();

                    $this->view->set_var(array(
                        "IDEDITEUR" => $this->Editeur->ID_EDITEUR,
                        "EDITEUR" => htmlentities(stripslashes($this->Editeur->NOM)),
                    ));
                }

                $this->view->set_var(array(
                    "NBCOLALB" => "0",
                    "URLDELETE" => "javascript:alert('D&eacute;sactiv&eacute;');",
                    "ACTIONNAME" => "Enregistrer",
                    "URLEDITEDIT" => "javascript:alert('Veuillez d\'abord enregistrer vos modifications');",
                    "URLACTION" => BDO_URL . "admin/editcollection?act=append",
                    "NOM" => "",
                    "EDITEUR" => ""
                ));
                $this->view->layout = "iframe";
                $this->view->render();
            }

// INSERE UNE NOUVELLE COLLECTION DANS LA BASE
            elseif ($act == "append") {
                $this->guardAdminMutation();
                $this->Collection->set_dataPaste(array(
                    'NOM' => Bdo_Input::post('txtNomColl'),
                    'ID_EDITEUR' => Bdo_Input::postInteger("txtEditeurId")
                ));
                $this->Collection->update();
                $lid = $this->Collection->ID_COLLECTION;
                echo GetMetaTag(2, "La collection a &eacute;t&eacute; ajout&eacute", (BDO_URL . "admin/editcollection?collec_id=" . $lid));
                exit();
            }

// AFFICHER UNE COLLECTION
            elseif ($act == "") {
                // on compte le nombre d'albums dans la collection
                $nb_albums = $this->Collection->getNbAlbumForCollection($collec_id);
                $this->Collection->set_dataPaste(array("ID_COLLECTION" => $collec_id));
                $this->Collection->load();
                //récupère les données



                $this->view->set_var(array(
                    "IDCOLL" => $this->Collection->ID_COLLECTION,
                    "NOM" => htmlentities(stripslashes($this->Collection->NOM)),
                    "IDEDITEUR" => $this->Collection->ID_EDITEUR,
                    "EDITEUR" => htmlentities(stripslashes($this->Collection->NOM_EDITEUR)),
                    "NBCOLALB" => $nb_albums,
                    "URLDELETE" => BDO_URL . "admin/editcollection?act=delete&collec_id=" . $this->Collection->ID_COLLECTION,
                    "ACTIONNAME" => "Valider les Modifications",
                    "URLEDITEDIT" => BDO_URL . "admin/editediteur?editeur_id=" . $this->Collection->ID_EDITEUR,
                    "URLACTION" => BDO_URL . "admin/editcollection?act=update"
                ));
                $this->view->layout = "iframe";
                $this->view->render();
            }
        } else {
            adminDenyAccess();
        }
    }

    private function getIsbnEanFormData() {
        $ean = trim(Bdo_Input::post('txtEAN'));
        $isbn = trim(Bdo_Input::post('txtISBN'));
        $sansIsbnEan = Bdo_Input::post('FLAG_SANS_ISBN_EAN') == "1";

        if ($sansIsbnEan && ($ean !== '' || $isbn !== '')) {
            echo "Erreur : la case « Sans ISBN ou EAN » ne peut être cochée que si les champs ISBN et EAN sont vides.";
            exit();
        }

        return array(
            'FLAG_SANS_ISBN_EAN' => $sansIsbnEan ? "1" : "",
            'FLAG_EAN_ISBN_IDENTIQUE' => (Bdo_Input::post('FLAG_EAN_ISBN_IDENTIQUE') == "1") ? "1" : "",
            'EAN' => $ean,
            'ISBN' => $isbn
        );
    }

    private function resize_edition_image($id_edition, $imagedir) {
        //Redimensionnement : à revoir
        //*****************
        // cherche les infos de cette édition
        $this->loadModel("Edition");
        $this->Edition->set_dataPaste(array("ID_EDITION" => $id_edition));
        $this->Edition->load();


        $id_tome = $this->Edition->ID_TOME;
        $url_img = $this->Edition->IMG_COUV;


        if ($url_img == '') {
            echo "error : no image in database<br/>";
        } else {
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
                        $this->Edition->set_dataPaste(array("IMG_COUV" => $img_couv));
                        $this->Edition->update();
                }
                
            } else {
                echo "error : no image properties <br/>";
                return "";
            }

            echo "$new_w, $new_h, $imagelargeur, $imagehauteur<br />";
            echo "Image redimensionnée<br />";
            return $img_couv;
        }
    }

    public function Pickup() {
        if (!User::minAccesslevel(5)) {
            http_response_code(403);
            die('Accès refusé.');
        }
        $categories = array(
            'serie' => 'Serie',
            'genre' => 'Genre',
            'auteur' => 'Auteur',
            'editeur' => 'Editeur',
            'collection' => 'Collection',
            'album' => 'Album',
            'allcollec' => 'Collection'
        );
        $cat = Bdo_Input::get('cat', '');
        $text = Bdo_Input::get('text', '');
        $returnDoc = Bdo_Input::get('ReturnDoc', '');
        $returnElement = Bdo_Input::get('ReturnElement', '');
        if (!is_string($cat) || !isset($categories[$cat]) || !is_string($text)) {
            http_response_code(400);
            die('Paramètre invalide.');
        }
        foreach (array($returnDoc, $returnElement) as $fieldName) {
            if (!is_string($fieldName) || !preg_match('/^[A-Za-z0-9_\-\[\]]*$/D', $fieldName)) {
                http_response_code(400);
                die('Paramètre invalide.');
            }
        }
        $idEditeur = 0;
        if ($cat === 'collection') {
            $idEditeur = legacyPositiveId(Bdo_Input::get('IdEditeur', ''));
        }
        $jsonUrl = BDO_URL . 'getjson?data=' . $categories[$cat] . '&pickup=1';
        if ($cat === 'collection' && $idEditeur > 0) {
            $jsonUrl .= '&id_editeur=' . $idEditeur;
        }
        $allowEmpty = in_array($cat, array('genre', 'collection'), true);

        $this->view->set_var(array(
            'PICKUP_JSON_URL' => $jsonUrl,
            'PICKUP_TEXT' => $text,
            'PICKUP_ALLOW_EMPTY' => $allowEmpty,
            'RETURN_DOC' => $returnDoc,
            'RETURN_ELEMENT' => $returnElement,
            'PAGETITLE' => 'Rechercher dans le catalogue'
        ));
        $this->view->layout = 'iframe';
        $this->view->render();
    }

    private function normalizeMassDetailDate($rawDate) {
        if (preg_match('/^([0-9]{2})\/([0-9]{2})\/([0-9]{4})$/D', $rawDate)) {
            $dt = DateTime::createFromFormat('!d/m/Y', $rawDate);
            return ($dt && $dt->format('d/m/Y') === $rawDate) ? $dt->format('Y-m-d') : false;
        }
        if (preg_match('/^([0-9]{2})\/([0-9]{4})$/D', $rawDate)) {
            $dt = DateTime::createFromFormat('!d/m/Y', '01/' . $rawDate);
            return ($dt && $dt->format('m/Y') === $rawDate) ? $dt->format('Y-m-d') : false;
        }
        if (preg_match('/^([0-9]{4})-([0-9]{2})$/D', $rawDate)) {
            $dt = DateTime::createFromFormat('!Y-m-d', $rawDate . '-01');
            return ($dt && $dt->format('Y-m') === $rawDate) ? $dt->format('Y-m-d') : false;
        }
        if (preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $rawDate) && Bdo_Date::validateDate($rawDate)) {
            return $rawDate;
        }
        return false;
    }

    private function massDetailUpdates($albums) {
        $ids = legacyIdList(Bdo_Input::post('id_tome', array()));
        if (!$ids) {
            $this->refuseAdminMutation('Aucun album à traiter.');
        }
        if (count(array_unique($ids)) !== count($ids)) {
            $this->refuseAdminMutation('La liste des albums contient des doublons.');
        }

        $allowed = array();
        foreach ($albums as $album) {
            $allowed[intval($album->ID_TOME)] = true;
        }

        $fields = array('txtNumTome', 'txtTitre', 'lstType', 'txtISBN', 'txtEAN', 'txtDateParution', 'txtPrix');
        $input = array();
        foreach ($fields as $field) {
            $input[$field] = Bdo_Input::post($field, null);
            if (!is_array($input[$field])) {
                $this->refuseAdminMutation('Le formulaire massif est incomplet.');
            }
        }
        $integrale = Bdo_Input::post('chkIntegrale', array());
        if (!is_array($integrale)) {
            $this->refuseAdminMutation('Le formulaire massif est incomplet.');
        }

        $updates = array();
        foreach ($ids as $id) {
            if (!isset($allowed[$id])) {
                $this->refuseAdminMutation('Un album n’appartient pas à la série sélectionnée.');
            }
            $row = array();
            foreach ($fields as $field) {
                if (!array_key_exists($id, $input[$field]) || !is_scalar($input[$field][$id])) {
                    $this->refuseAdminMutation('Une valeur est manquante pour un album.');
                }
                $row[$field] = trim((string) $input[$field][$id]);
            }
            if (isset($integrale[$id]) && !is_scalar($integrale[$id])) {
                $this->refuseAdminMutation('Une case intégrale est invalide.');
            }

            if ($row['txtNumTome'] !== '' && !preg_match('/^-?[0-9]+$/D', $row['txtNumTome'])) {
                $this->refuseAdminMutation('Le numéro de tome est invalide.');
            }
            if ($row['txtTitre'] === '' || mb_strlen($row['txtTitre']) > 150) {
                $this->refuseAdminMutation('Le titre d’un album est vide ou trop long.');
            }
            if (!in_array($row['lstType'], array('0', '1'), true)) {
                $this->refuseAdminMutation('Le type d’un album est invalide.');
            }
            if ($row['txtPrix'] !== '' && !preg_match('/^[0-9]{1,5}(?:\.[0-9]{1,2})?$/D', $row['txtPrix'])) {
                $this->refuseAdminMutation('Le prix d’un album est invalide.');
            }

            $isbn = strtoupper($row['txtISBN']);
            $ean = $row['txtEAN'];
            if ($isbn !== '' && !preg_match('/^[0-9]{9}[0-9X]$/D', $isbn)) {
                $this->refuseAdminMutation('Un ISBN est invalide.');
            }
            if ($ean !== '' && !preg_match('/^[0-9]{13}$/D', $ean)) {
                $this->refuseAdminMutation('Un EAN est invalide.');
            }
            if ($isbn !== '' && $ean === '') {
                $ean = ISBN_to_EAN($isbn);
            } elseif ($ean !== '' && $isbn === '') {
                $isbn = EAN_to_ISBN($ean);
            }

            $date = $row['txtDateParution'];
            if ($date !== '') {
                $date = $this->normalizeMassDetailDate($date);
                if ($date === false) {
                    $this->refuseAdminMutation('Une date de parution est invalide.');
                }
            }

            $updates[$id] = array(
                'NUM_TOME' => $row['txtNumTome'] === '' ? null : intval($row['txtNumTome']),
                'TITRE' => $row['txtTitre'],
                'FLG_TYPE' => intval($row['lstType']),
                'FLG_INT' => isset($integrale[$id]) && $integrale[$id] === 'checkbox' ? 'O' : 'N',
                'PRIX_BDNET' => $row['txtPrix'] === '' ? null : $row['txtPrix'],
                'ISBN' => $isbn === '' ? null : $isbn,
                'EAN' => $ean === '' ? null : $ean,
                'DTE_PARUTION' => $date === '' ? null : $date
            );
        }

        return $updates;
    }

    public function muDetail() {
        if (!User::minAccesslevel(1)) {
            adminDenyAccess();
            return;
        }
        $this->loadModel('AdminMassUpdate');
        $act = Bdo_Input::post('act', Bdo_Input::get('act', ''));
        $serieValue = Bdo_Input::request('serie', '');
        $serie = $serieValue === '' ? 0 : legacyPositiveId($serieValue);

        if ($act === 'update') {
            $this->guardAdminMutation();
            if ($serie <= 0) {
                $this->refuseAdminMutation('Identifiant de série invalide.');
            }
            $albums = $this->AdminMassUpdate->getDetailBySerie($serie);
            $updates = $this->massDetailUpdates($albums);
            foreach ($updates as $id => $data) {
                $this->AdminMassUpdate->updateDetail($serie, $id, $data);
            }
            echo GetMetaTag(2, count($updates) . ' albums ont été traités.', BDO_URL . 'admin/mudetail?serie=' . $serie);
            return;
        }
        if ($act !== '') {
            http_response_code(400);
            die('Action invalide.');
        }

        $albums = array();
        $serieName = '';
        if ($serie > 0) {
            $this->loadModel('Serie');
            $this->Serie->set_dataPaste(array('ID_SERIE' => $serie));
            $this->Serie->load();
            if (intval($this->Serie->ID_SERIE ?? 0) !== $serie) {
                http_response_code(404);
                die('Série introuvable.');
            }
            $serieName = stripslashes($this->Serie->NOM_SERIE);
            $albums = $this->AdminMassUpdate->getDetailBySerie($serie);
        }

        $this->view->set_var(array(
            'SERIE' => $serieName,
            'IDSERIE' => $serie,
            'albums' => $albums,
            'ACTIONNAME' => 'Mettre à jour',
            'URLACTION' => BDO_URL . 'admin/mudetail?act=update&serie=' . $serie,
            'URLREFRESH' => BDO_URL . 'admin/mudetail',
            'URLEDITSERIE' => BDO_URL . 'admin/editserie?serie_id=' . $serie,
            'PAGETITLE' => 'Administration - Édition rapide des albums'
        ));
        $this->view->layout = 'iframe';
        $this->view->render();
    }

    public function muSerie() {
        if (!User::minAccesslevel(1)) {
            adminDenyAccess();
            return;
        }
        $this->loadModel('AdminMassUpdate');
        $act = Bdo_Input::post('act', Bdo_Input::get('act', ''));
        $serieValue = Bdo_Input::request('serie', '');
        $serie = $serieValue === '' ? 0 : legacyPositiveId($serieValue);

        if ($serie > 0) {
            $this->loadModel('Serie');
            $this->Serie->set_dataPaste(array('ID_SERIE' => $serie));
            $this->Serie->load();
            if (intval($this->Serie->ID_SERIE ?? 0) !== $serie) {
                http_response_code(404);
                die('Série introuvable.');
            }
        }

        if ($act === 'update') {
            $this->guardAdminMutation();
            if ($serie <= 0) {
                $this->refuseAdminMutation('Identifiant de série invalide.');
            }
            $fields = array(
                'txtScenarId' => array('ID_SCENAR', 'auteur', 'tome'),
                'txtScenarAltId' => array('ID_SCENAR_ALT', 'auteur', 'tome'),
                'txtDessiId' => array('ID_DESSIN', 'auteur', 'tome'),
                'txtDessiAltId' => array('ID_DESSIN_ALT', 'auteur', 'tome'),
                'txtColorId' => array('ID_COLOR', 'auteur', 'tome'),
                'txtColorAltId' => array('ID_COLOR_ALT', 'auteur', 'tome'),
                'txtEditeurId' => array('ID_EDITEUR', 'editeur', 'edition'),
                'txtCollecId' => array('ID_COLLECTION', 'collection', 'edition')
            );
            $changes = array('tome' => array(), 'edition' => array());
            foreach ($fields as $field => $definition) {
                $value = Bdo_Input::post($field, '');
                if (!is_string($value)) {
                    $this->refuseAdminMutation('Un identifiant est invalide.');
                }
                $value = trim($value);
                if ($value === '') {
                    continue;
                }
                if (!preg_match('/^[0-9]+$/D', $value)) {
                    $this->refuseAdminMutation('Un identifiant est invalide.');
                }
                $id = legacyPositiveId($value);
                if (!$this->AdminMassUpdate->exists($definition[1], $id)) {
                    $this->refuseAdminMutation('Un identifiant référencé est introuvable.');
                }
                $changes[$definition[2]][$definition[0]] = $id;
            }
            if (!$changes['tome'] && !$changes['edition']) {
                $this->refuseAdminMutation('Aucun changement à appliquer.');
            }
            $counts = $this->AdminMassUpdate->updateAssignments($serie, $changes['tome'], $changes['edition']);
            echo GetMetaTag(2, 'Mise à jour terminée : ' . $counts['tomes'] . ' albums et ' . $counts['editions'] . ' éditions modifiés.', BDO_URL . 'admin/muserie?serie=' . $serie);
            return;
        }
        if ($act !== '') {
            http_response_code(400);
            die('Action invalide.');
        }

        $assignments = array('authors' => array(), 'editeurs' => array(), 'collections' => array());
        $serieName = '';
        if ($serie > 0) {
            $serieName = stripslashes($this->Serie->NOM_SERIE);
            $assignments = $this->AdminMassUpdate->getAssignmentsBySerie($serie);
        }
        $this->view->set_var(array(
            'SERIE' => $serieName,
            'IDSERIE' => $serie,
            'assignments' => $assignments,
            'ACTIONNAME' => 'Mettre à jour',
            'URLACTION' => BDO_URL . 'admin/muserie?act=update&serie=' . $serie,
            'URLREFRESH' => BDO_URL . 'admin/muserie',
            'URLEDITSERIE' => BDO_URL . 'admin/editserie?serie_id=' . $serie,
            'PAGETITLE' => 'Administration - Mise à jour multiple de la série'
        ));
        $this->view->layout = 'iframe';
        $this->view->render();
    }

    public function viewUserEdition() {
        if (!User::minAccesslevel(1)) {
            adminDenyAccess();
            return;
        }
        $this->loadModel('Useralbum');
        $editionValue = Bdo_Input::request('id_edition', Bdo_Input::request('valeur', ''));
        $editionId = $editionValue === '' ? 0 : legacyPositiveId($editionValue);
        $result = $editionId > 0
            ? $this->Useralbum->getUsersForEdition($editionId)
            : array('users' => array(), 'total' => 0, 'limit' => 50);

        $this->view->set_var(array(
            'IDEDITION' => $editionId,
            'users' => $result['users'],
            'total' => $result['total'],
            'limit' => $result['limit'],
            'URLEDITION' => BDO_URL . 'admin/editedition?edition_id=' . $editionId,
            'PAGETITLE' => 'Utilisateurs possédant l’édition'
        ));
        $this->view->render();
    }

    public function muRenameSerie() {
        if (!User::minAccesslevel(1)) {
            adminDenyAccess();
            return;
        }
        $this->loadModel('Serie');
        $this->loadModel('Tome');
        $act = Bdo_Input::post('act', Bdo_Input::get('act', ''));
        $serieValue = Bdo_Input::request('serie', '');
        $serie = $serieValue === '' ? 0 : legacyPositiveId($serieValue);

        if ($serie > 0) {
            $this->Serie->set_dataPaste(array('ID_SERIE' => $serie));
            $this->Serie->load();
            if (intval($this->Serie->ID_SERIE ?? 0) !== $serie) {
                http_response_code(404);
                die('Série introuvable.');
            }
        }

        if ($act === 'update') {
            $this->guardAdminMutation();
            if ($serie <= 0) {
                $this->refuseAdminMutation('Identifiant de série invalide.');
            }
            $ids = legacyIdList(Bdo_Input::post('alb_id', array()));
            if (!$ids || count(array_unique($ids)) !== count($ids)) {
                $this->refuseAdminMutation('La liste des albums est invalide.');
            }
            $numTome = Bdo_Input::post('num_tome', null);
            $newTitle = Bdo_Input::post('txtNouvTitre', '');
            if (!is_array($numTome) || !is_string($newTitle)) {
                $this->refuseAdminMutation('Le formulaire de renommage est invalide.');
            }
            $newTitle = trim($newTitle);
            if ($newTitle === '' || mb_strlen($newTitle) > 150) {
                $this->refuseAdminMutation('Le nouveau titre est vide ou trop long.');
            }

            $dbsTome = $this->Tome->load('c', " WHERE bd_tome.id_serie = " . $serie
                . " AND bd_tome.flg_type = 0 AND bd_tome.flg_int = 'N' ORDER BY bd_tome.id_tome");
            $allowed = array();
            foreach ($dbsTome->a_dataQuery as $tome) {
                $allowed[intval($tome->ID_TOME)] = true;
            }
            $updates = array();
            foreach ($ids as $id) {
                if (!isset($allowed[$id]) || !array_key_exists($id, $numTome) || !is_scalar($numTome[$id])) {
                    $this->refuseAdminMutation('Un album ne peut pas être renommé dans cette série.');
                }
                $number = trim((string) $numTome[$id]);
                if ($number !== '' && !preg_match('/^-?[0-9]+$/D', $number)) {
                    $this->refuseAdminMutation('Un numéro de tome est invalide.');
                }
                $title = str_replace('#tome#', $number, $newTitle);
                if ($title === '' || mb_strlen($title) > 150) {
                    $this->refuseAdminMutation('Un titre généré est vide ou trop long.');
                }
                $updates[$id] = $title;
            }
            foreach ($updates as $id => $title) {
                $this->Tome->renameAlbum($id, $title, $serie);
            }
            echo GetMetaTag(2, count($updates) . ' albums ont été traités.', BDO_URL . 'admin/murenameserie?serie=' . $serie);
            return;
        }
        if ($act !== '') {
            http_response_code(400);
            die('Action invalide.');
        }

        $dbsTome = null;
        if ($serie > 0) {
            $dbsTome = $this->Tome->load('c', " WHERE bd_tome.id_serie = " . $serie
                . " AND bd_tome.flg_type = 0 AND bd_tome.flg_int = 'N' ORDER BY bd_tome.id_tome");
        }
        $this->view->set_var(array(
            'SERIE' => $serie > 0 ? stripslashes($this->Serie->NOM_SERIE) : '',
            'IDSERIE' => $serie,
            'NOUVTITRE' => $serie > 0 ? stripslashes($this->Serie->NOM_SERIE) . ', Tome #tome#' : '',
            'dbs_tome' => $dbsTome,
            'ACTIONNAME' => 'Mettre à Jour',
            'URLACTION' => BDO_URL . 'admin/murenameserie?act=update&serie=' . $serie,
            'URLREFRESH' => BDO_URL . 'admin/murenameserie',
            'URLEDITSERIE' => BDO_URL . 'admin/editserie?serie_id=' . $serie,
            'PAGETITLE' => 'Administration - Renommer les albums'
        ));
        $this->view->layout = 'iframe';
        $this->view->render();
    }

    public function muCouvSerie() {
        if (!User::minAccesslevel(1)) {
            adminDenyAccess();
            return;
        }
        $this->loadModel('Serie');
        $this->loadModel('Tome');
        $this->loadModel('Edition');
        $act = Bdo_Input::post('act', Bdo_Input::get('act', ''));
        $serieValue = Bdo_Input::request('serie', '');
        $serie = $serieValue === '' ? 0 : legacyPositiveId($serieValue);

        if ($serie > 0) {
            $this->Serie->set_dataPaste(array('ID_SERIE' => $serie));
            $this->Serie->load();
            if (intval($this->Serie->ID_SERIE ?? 0) !== $serie) {
                http_response_code(404);
                die('Série introuvable.');
            }
        }

        if ($act === 'update') {
            $this->guardAdminMutation();
            if ($serie <= 0) {
                $this->refuseAdminMutation('Identifiant de série invalide.');
            }
            $ids = legacyIdList(Bdo_Input::post('alb_id', array()));
            $urlAmz = Bdo_Input::post('url_amz', null);
            if (!$ids || count(array_unique($ids)) !== count($ids) || !is_array($urlAmz)) {
                $this->refuseAdminMutation('Le formulaire des couvertures est invalide.');
            }

            $albums = array();
            foreach ($ids as $id) {
                $tome = new Tome($id);
                $tome->load();
                if (intval($tome->ID_TOME ?? 0) !== $id || intval($tome->ID_SERIE ?? 0) !== $serie
                    || intval($tome->ID_EDITION ?? 0) <= 0) {
                    $this->refuseAdminMutation('Un album ne peut pas être modifié dans cette série.');
                }
                if (!array_key_exists($id, $urlAmz) || !is_string($urlAmz[$id])) {
                    $this->refuseAdminMutation('Une URL de couverture est manquante.');
                }
                $url = trim($urlAmz[$id]);
                $parts = strlen($url) <= 2000 ? parse_url($url) : false;
                $host = is_array($parts) ? strtolower($parts['host'] ?? '') : '';
                $scheme = is_array($parts) ? strtolower($parts['scheme'] ?? '') : '';
                $port = is_array($parts) ? ($parts['port'] ?? null) : null;
                if (filter_var($url, FILTER_VALIDATE_URL) === false || $scheme !== 'http'
                    || !preg_match('/^(?:[a-z0-9-]+\.)*images-amazon\.com$/D', $host)
                    || ($port !== null && $port !== 80) || empty($parts['path'])
                    || isset($parts['user']) || isset($parts['pass'])) {
                    $this->refuseAdminMutation('Une URL de couverture est invalide.');
                }
                $albums[$id] = array('tome' => $tome, 'url' => $url);
            }

            $nb = 0;
            foreach ($albums as $id => $album) {
                $tome = $album['tome'];
                $idEdition = intval($tome->ID_EDITION);
                $newBase = 'CV-' . sprintf('%06d', $id) . '-' . sprintf('%06d', $idEdition);
                $newFilename = get_img_from_url($album['url'], BDO_DIR_UPLOAD, $newBase);
                if (!is_string($newFilename) || $newFilename === '' || basename($newFilename) !== $newFilename) {
                    $this->refuseAdminMutation('Le téléchargement de la couverture a échoué.', 500);
                }
                $source = BDO_DIR_UPLOAD . $newFilename;
                $destination = BDO_DIR_COUV . $newFilename;
                if (!is_file($source) || !@rename($source, $destination)) {
                    @unlink($source);
                    $this->refuseAdminMutation('La couverture ne peut pas être installée.', 500);
                }

                $edition = new Edition($idEdition);
                $edition->set_dataPaste(array('IMG_COUV' => $newFilename));
                $edition->update();
                if (issetNotEmpty($edition->error)) {
                    $this->refuseAdminMutation('La couverture ne peut pas être enregistrée.', 500);
                }
                $oldFile = basename((string) ($tome->IMG_COUV ?? ''));
                if ($oldFile !== '' && $oldFile !== 'default.png' && $oldFile !== $newFilename) {
                    @unlink(BDO_DIR_COUV . $oldFile);
                }
                $nb++;
            }
            echo GetMetaTag(2, $nb . ' albums ont été traités.', BDO_URL . 'admin/mucouvserie?serie=' . $serie);
            return;
        }
        if ($act !== '') {
            http_response_code(400);
            die('Action invalide.');
        }

        $dbsTome = null;
        if ($serie > 0) {
            $dbsTome = $this->Tome->load('c', ' WHERE bd_tome.id_serie = ' . $serie
                . ' ORDER BY bd_tome.num_tome, bd_tome.id_tome');
        }
        $this->view->set_var(array(
            'SERIE' => $serie > 0 ? stripslashes($this->Serie->NOM_SERIE) : '',
            'IDSERIE' => $serie,
            'NOUVTITRE' => $serie > 0 ? stripslashes($this->Serie->NOM_SERIE) . ', Tome #tome#' : '',
            'dbs_tome' => $dbsTome,
            'ACTIONNAME' => 'Mettre à Jour',
            'URLACTION' => BDO_URL . 'admin/mucouvserie?act=update&serie=' . $serie,
            'URLREFRESH' => BDO_URL . 'admin/mucouvserie',
            'URLEDITSERIE' => BDO_URL . 'admin/editserie?serie_id=' . $serie,
            'PAGETITLE' => 'Administration - Contrôler les couvertures'
        ));
        $this->view->layout = 'iframe';
        $this->view->render();
    }

    public function splitEdition() {

        if (!User::minAccesslevel(1)) {
            adminDenyAccess();
        }
        $act = Bdo_Input::post("act", Bdo_Input::get("act"));
        $alb_id= Bdo_Input::getInteger("alb_id");
        // Split les éditions dans un nouvel album
        if($act=="update")
        {
                $this->guardAdminMutation();
                // vérifie si une série a été passé
                $new_serie_id = Bdo_Input::postInteger("txtNewSerieId");
                $old_tome_id = Bdo_Input::postInteger("txtTomeId");
                $chkEdition = Bdo_Input::post("chkEdition");
                $txtCouv = Bdo_Input::post("txtCouv");
                // teste si des editions ont été cochée
                if (count($chkEdition) == 0) {
                        echo GetMetaTag(2,"Aucune édition à transférer.",(BDO_URL."admin/splitedition?alb_id=".$old_tome_id));
                        exit();
                }

                // Récupère le genre de la nouvelle série
                $this->loadModel("Serie");
                $this->Serie->set_dataPaste(array("ID_SERIE" =>$new_serie_id ));
                $this->Serie->load();

                $id_genre = $this->Serie->ID_GENRE;

                // création du nouvel album dans la base bd_tome
                $this->loadModel("Tome");
                $this->Tome->set_dataPaste(array("ID_TOME" => $old_tome_id));
                $this->Tome->load();
                $newTome = new Tome();
                $newTome->set_dataPaste(array(
                    "TITRE" => $this->Tome->TITRE_TOME,
                    "NUM_TOME" => $this->Tome->NUM_TOME,
                    "ID_GENRE" => $id_genre,
                    "ID_SERIE" =>  $new_serie_id,
                    "ID_SCENAR" => $this->Tome->ID_SCENAR,
                    "ID_SCENAR_ALT"  => $this->Tome->ID_SCENAR_ALT,
                    "ID_DESSIN"  => $this->Tome->ID_DESSIN,
                    "ID_DESSIN_ALT"  => $this->Tome->ID_DESSIN_ALT,
                    "ID_COLOR"  => $this->Tome->ID_COLOR,
                    "ID_COLOR_ALT"=> $this->Tome->ID_COLOR_ALT,
                    "FLG_INT" => $this->Tome->FLG_INT_TOME,
                    "FLG_TYPE" => $this->Tome->FLG_TYPE_TOME,
                    "PRIX_BDNET" => $this->Tome->PRIX_BDNET,
                    "HISTOIRE" => $this->Tome->HISTOIRE_TOME
                ));


                $newTome->update();


                // récupère la valeur du dernier album inséré
                $new_tome_id = $newTome->ID_TOME;

                echo "new tome:".$new_tome_id."<br>";

                // transfère les éditions à transférer sur le nouvel album
                // et prend la première édition comme édition par défaut
                $flg_edition = "O";
                $this->loadModel("Edition");
                foreach ($chkEdition as $idedition) {

                        // si une couverture existe, son nom est modifié
                        $old_filename = $txtCouv[$idedition];
                        if ($old_filename == "")
                        {
                                $new_filename = "";
                        }else{
                                $new_filename = "CV-".sprintf("%06d",$new_tome_id)."-".sprintf("%06d",$idedition).substr($old_filename,-4);
                                echo "renomme $old_filename en $new_filename<br>";
                                rename(BDO_DIR_COUV.$old_filename,BDO_DIR_COUV.$new_filename);
                        }

                        if ($flg_edition == "O") //première édition comme édition par défaut
                        {
                                // renseigne cette edition comme defaut pour bd_tome
                                $newTome->add_dataPaste("ID_EDITION" , $idedition);
                                $newTome->update();
                                $flg_edition = "N";

                        }
                        $this->Edition->set_dataPaste(array("ID_EDITION" => $idedition));
                        $this->Edition->load();
                        // Transfère les éditions sélectionnées sous le nouvel albums
                        $this->Edition->set_dataPaste(array(
                           "ID_TOME" => $new_tome_id,
                            "IMG_COUV" => $new_filename
                        ));

                        $this->Edition->update();
                        echo "Nombre de records modifi&eactue;es dans la table bd_edition : ".$this->Edition->affected_rows."<br>";
                }

                echo GetMetaTag(2,"Split effectu&eacute;.",(BDO_URL."admin/editalbum?alb_id=".$new_tome_id));
                exit();
        }

        // AFFICHER UN ALBUM
        elseif($act=="")
        {
                $this->loadModel("Tome");
                $this->Tome->set_dataPaste(array("ID_TOME" =>$alb_id ));
                $this->Tome->load();

                $id_edition = $this->Tome->ID_EDITION;

                // Détermine l'affichage des infos
                $scenaristes1 = ($this->Tome->ID_SCENAR_ALT == 0) ? stripslashes($this->Tome->scpseudoscpseudo) : stripslashes($this->Tome->scpseudo)." / ".stripslashes($this->Tome->scapseudo);
                $dessinateurs1 = ($this->Tome->ID_DESSIN_ALT  == 0) ? stripslashes($this->Tome->depseudo) : stripslashes($this->Tome->depseudo)." / ".stripslashes($this->Tome->deapseudo);
                $coloristes1 = ($this->Tome->ID_COLOR_ALT == 0) ? stripslashes($this->Tome->copseudo) : stripslashes($this->Tome->copseudo)." / ".stripslashes($this->Tome->coapseudo);
                $edcollec1 = ($this->Tome->NOM_COLLECTION == "<N/A>") ? stripslashes($this->Tome->NOM_EDITION) : stripslashes($this->Tome->NOM_EDITION)." / ".stripslashes($this->Tome->NOM_COLLECTION);
                // Creation d'un nouveau Template


                $this->view->set_var (array
                ("IDTOME" => $this->Tome->ID_TOME,
                "TITRE" => stripslashes($this->Tome->TITRE_TOME),
                "SERIEID" => $this->Tome->ID_SERIE,
                "SERIE" => stripslashes($this->Tome->NOM_SERIE),
                "TOME" => $this->Tome->NUM_TOME,
                "SCENARISTES" => $scenaristes1,
                "DESSINATEURS" => $dessinateurs1,
                "COLORISTES" => $coloristes1,
                "EDCOLLEC" => $edcollec1,
                ));

                // Affiche les informations relatives aux différentes éditions sauf celle par defaut
                $this->loadModel('Edition');
                $dbs_edition = $this->Edition->load("c", "where PROP_STATUS not in ('0','99','98') and bd_tome.id_tome =" . $alb_id);



                $this->view->set_var (array
                ("dbs_edition" => $dbs_edition,
                 "DEFAULT_EDITION" => $id_edition,
                "URLRETOURFICHE" => BDO_URL."admin/editalbum?alb_id=".$alb_id,
                "ACTIONNAME" => "Effectuer les modifications",
                "URLACTION" => BDO_URL."admin/splitedition?act=update"
                ));
                $this->view->render();


        }
    }

}
