<?php

/*
 * To change this template, choose Tools | Templates
 * and open the template in the editor.
 *//**
 * Description of Album
 *
 * @author Tom
 *
 * Controller de la fiche album
 */

class Album extends Bdo_Controller {

    public function Index() {

        $ID_TOME = Bdo_Input::getInteger('id_tome', 1);
        $id_edition = Bdo_Input::getInteger('id_edition', 0);
        $ean = Bdo_Input::get("ean","");
        $isbn = Bdo_Input::get("isbn","");
        $frame = Bdo_Input::get("frame","iframe");
        $mobile = Bdo_Input::get("mobile",""); // check if mobile device detected
        if ($id_edition > 0 || $ean || $isbn) {
            // ajout du filtre edition
            $this->loadModel('Edition');
            if ($ean) { // filtre par ean
                $this->Edition->load("c"," WHERE bd_edition.ean = '".Db_Escape_String($ean)."'");
            } else if ($isbn) {
                 $this->Edition->load("c"," WHERE bd_edition.isbn = '".Db_Escape_String($isbn)."'");
            } else {
                $this->Edition->set_dataPaste(array(
                    "ID_EDITION" => $id_edition
                ));

                $this->Edition->load();
            }
        } else {
            /*
             * Ouverture d'une fiche sans préciser l'édition
             * On vérififie si l'album est dans la collection de l'utilisateur, dans ce cas on affichera son édition plutot que l'édition par défaut
             */
            if (Bdo_Cfg::user()->minAccesslevel(2)) {
                $this->loadModel('Useralbum');
                $this->Useralbum->load("c", " WHERE ua.user_id = " . intval($_SESSION['userConnect']->user_id) . " AND bd_tome.id_tome = " . $ID_TOME . " GROUP BY bd_tome.id_tome");
                if (issetNotEmpty($this->Useralbum->ID_EDITION ?? Null)) {
                    // ajout du filtre edition

                    $this->loadModel('Edition');
                    $this->Edition->set_dataPaste(array(
                        "ID_EDITION" => $this->Useralbum->ID_EDITION
                    ));

                    $this->Edition->load();
                } else {
                    $this->loadModel('Tome');
                    $this->Tome->set_dataPaste(array(
                        "ID_TOME" => $ID_TOME
                    ));
                    $this->Tome->load();
                }
            } else {
                $this->loadModel('Tome');
                $this->Tome->set_dataPaste(array(
                    "ID_TOME" => $ID_TOME
                ));
                $this->Tome->load();
            }
        }

        // Récupération de la liste des éditions d'un album
        $o_tome = notIssetOrEmpty($this->Tome ?? Null) ? $this->Edition : $this->Tome;
        $this->view->set_var(array(
            'tome' => $o_tome,
            //TODO rendre ça plus 'clean'. Pourquoi avoir deux noms différents ?
            //(pour les cas où on présente album *et* éditions sur une même vue ?
            'dateparution' => notIssetOrEmpty($this->Tome ?? Null) ? $this->Edition->DATE_PARUTION_EDITION : $this->Tome->DTE_PARUTION,
            'PAGETITLE' => "Album BD : " . $o_tome->TITRE_TOME,
            "KEYWORD" => $o_tome->TITRE_TOME,
            'CANONICAL_URL' => BDO_URL . "Album?id_tome=" .$ID_TOME,
            'connected' => (!empty($_SESSION['userConnect']->user_id)),
            "DESCRIPTION" => "Tout sur l'album BD " .$o_tome->TITRE_TOME . " "  . strip_tags( if_null_quote(notIssetOrEmpty($this->Tome ?? Null) ? $this->Edition->HISTOIRE_TOME :  $this->Tome->HISTOIRE_TOME)),
            "mobile" => $mobile
        ));


        $this->loadModel('Edition');

        $dbs_edition = $this->Edition->load("c", "where PROP_STATUS not in ('0','99','98') and bd_tome.id_tome =" . $ID_TOME ." ORDER BY DATE_PARUTION_EDITION");

        $this->view->set_var(array("dbs_edition" => $dbs_edition));
        // opengraph info
        $opengraph = array (
          "type" => "book",
          "image" => BDO_URL_COUV.$this->view->a_var["tome"]->IMG_COUV,
        "author" => $this->view->a_var['tome']->scpseudo,
         "isbn" => $this->view->a_var['tome']->EAN_EDITION,
         "release_date" => $this->view->a_var['dateparution'],
         "tag"=> $this->view->a_var['tome']->NOM_GENRE
        );
        $this->view->set_var("opengraph",$opengraph);
        // set frame
        $domaine = null;
        if (isset($_SERVER["HTTP_REFERER"]) && !empty($_SERVER["HTTP_REFERER"])) {
            $url_referer = parse_url($_SERVER["HTTP_REFERER"]);
            if ($url_referer !== false && isset($url_referer['host'])) {
                $domaine = $url_referer['host'];
            }
        }
        $url_host = parse_url(BDO_URL);
        if (!is_null($domaine) && $domaine != $url_host['host']) {
            $frame = "default";
        } else if (is_null($domaine)) {
            $frame = "default";
        }
        if ($mobile == "T") $frame = "default";
        if ($frame == "iframe") {
            $this->view->layout = "iframe";
        }
        // ajout des commentaires : remplacement du mode précédent en ajax
        $this->loadModel('Comment');         
        // Inclure aussi la note sans texte du membre, sans la publier dans la liste.
        $member = User::minAccesslevel(2) ? (int)$_SESSION['userConnect']->user_id : 0;
        $own = $member ? " OR c.user_id = $member" : '';
        $where = "WHERE c.id_tome = " . (int)$o_tome->ID_TOME .
            " AND (c.comment <> ''$own) ORDER BY c.DTE_POST DESC";
        $reviews = $this->Comment->load("c", $where)->a_dataQuery;
        $publicId = encodeUserId($member);
        $myReview = null;
        foreach ($reviews as $key => $review) {
            if ($member && (int)$review->user_id === $publicId) {
                $myReview = $review;
                unset($reviews[$key]);
                break;
            }
        }
        $this->view->set_var(['reviews' => $reviews, 'myReview' => $myReview, 'reviewerId' => $publicId]);
        // est ce un tome exclu ?
        $exclu = "false";
        if (Bdo_Cfg::user()->minAccesslevel(2)) {
            $this->loadModel("Users_exclusions");
            $this->Users_exclusions->load("c", "WHERE id_tome = ".$o_tome->ID_TOME . " AND user_id = ".intval($_SESSION['userConnect']->user_id));
            if ($this->Users_exclusions->dbSelect->nbLineResult > 0) {
                $exclu = "true";
            } 
         }
         $this->view->set_var("tomeexclu",$exclu);
        // rendering
        $this->view->set_var("frame",$frame);
        $this->view->render();
    }

    public function Fiche() {
        $ID_TOME = Bdo_Input::getInteger('id_tome', 1);
        $this->loadModel('Tome');
        $this->Tome->set_dataPaste(array(
            "ID_TOME" => $ID_TOME
        ));
        $this->Tome->load();
        $this->view->set_var(array(
            'tome' => $this->Tome,
            'PAGETITLE' => "Fiche Album : " . $this->Tome->TITRE_TOME));
        $this->view->layout = "fiche";
        $this->view->render();
    }

    public function getJSON() {
        $ID_TOME = Bdo_Input::getInteger('id_tome', 0);
        $id_edition = Bdo_Input::getInteger('id_edition', 0);
        $isbn = Db_Escape_String(Bdo_Input::get('ISBN', ''));
        $ean = Db_Escape_String(Bdo_Input::get('EAN', ''));

        if ($ID_TOME == 0) {
            //selection par isbn ou ean
            if ($ean <> '') {
                // selection par ean
                $filter = "en.ean  ='" . $ean . "'";
            } else if ($isbn <> '') {
                // selection par isbn
                $filter = "en.isbn = '" . $isbn . "'";
            }

            if ($filter) {
                $this->loadModel('Edition');

                $this->Edition->load("c", "WHERE  " . $filter);


                $this->view->set_var('json', json_encode($this->Edition->dbSelect->a_dataQuery));
            } else {
                $arr = array();
                $arr[] = array("ERROR" => "WRONG ISBN or EAN Code");
                $this->view->set_var('json', json_encode($arr));
            }
        } else {
            // selection par id_tome
            $this->loadModel('Tome');
            $this->Tome->set_dataPaste(array(
                "ID_TOME" => $ID_TOME
            ));
            $this->Tome->load();

            $this->view->set_var('json', json_encode($this->Tome->dbSelect->a_dataQuery));
        }

        $this->view->layout = "ajax";

        $this->view->render();
    }

}

?>
