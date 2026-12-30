<?php

/*
 * To change this template, choose Tools | Templates
 * and open the template in the editor.
 */

/**
 * Description of Serie
 *
 * @author Tom
 */
class SerieBD extends Bdo_Controller {

    public function Index () {
        $this->view->addCssFile('style/album-lists.css?v=20261120b');

        $ID_SERIE = Bdo_Input::getInteger('id_serie',1);
        $page = Bdo_Input::getInteger('page',1);
        $auteur = Bdo_Input::get('auteur','');
        $pseudo = Bdo_Input::get('pseudo');

        $this->loadModel('Serie');

        $this->Serie->set_dataPaste(array(
            "ID_SERIE" => $ID_SERIE
        ));
        $this->Serie->load();

        $this->view->set_var(array(
            'serie' => $this->Serie,
            'PAGETITLE' => "Série BD : " . $this->Serie->NOM_SERIE,
            "DESCRIPTION" => "Tout sur la série ".$this->Serie->NOM_SERIE . " ".$this->Serie->HISTOIRE_SERIE, 
            "KEYWORD" => $this->Serie->NOM_SERIE,
            'NUM_PAGE' => $page,
            "opengraph" => array ("type" => "website",
                     "image" => BDO_URL_COUV.$this->Serie->IMG_COUV_SERIE),
            'CANONICAL_URL' => BDO_URL . 'serie-bd-' . $this->Serie->ID_SERIE . '-' . clean_url($this->Serie->NOM_SERIE) . ($page > 1 ? '?page=' . $page : '')
        ));


        // liste d'albums
        $this->loadModel("Tome");

        $where =            "WHERE bd_tome.id_serie=".$ID_SERIE;
        if ($auteur) {
          $where = $where . "  and (   bd_tome.id_scenar = " . $auteur . " OR bd_tome.id_scenar_alt = " . $auteur .
                            "       OR bd_tome.id_dessin = " . $auteur . " OR bd_tome.id_dessin_alt = " . $auteur .
                            "       OR bd_tome.id_color  = " . $auteur . " OR bd_tome.id_color_alt  = " . $auteur .
                            "      )";
        }          
        $where = $where .   " ORDER BY bd_tome.FLG_INT DESC, bd_tome.FLG_TYPE, bd_tome.NUM_TOME, bd_tome.TITRE limit ".(($page-1)*20).",20";
        $dbs_tome = $this->Tome->load('c', $where);
        // selection des albums
        $this->view->set_var('dbs_tome', $dbs_tome);

        // liste de série mêmes auteurs
        $this->loadModel("Serie");
        $this->view->set_var(array(
                'SERIESIMI' => $this->Serie->getSerieSameAuthor($ID_SERIE),
                'LASTAJOUT' => ""
        ));
        
        // liste des séries liées
        $this->loadModel("Groupeserie");
        $listSerieLiee = $this->Groupeserie->getSerieLiee( $ID_SERIE);
        $this->view->set_var(array(
                'dbs_SerieLie' =>  $listSerieLiee
        ));
        
        // l'utiliateur possède t-il des albums de la série ?
        if (Bdo_Cfg::user()->minAccesslevel(2)) {
             $this->loadModel("Useralbum");
             $this->loadModel("Users_exclusions");
             $nbalbum = $this->Useralbum->isSerieInCollection($ID_SERIE,$_SESSION['userConnect']->user_id);
             $serieExclu = $this->Users_exclusions->getListSerieExcluSource($_SESSION['userConnect']->user_id,$ID_SERIE);
             $tomesExclus = $this->Users_exclusions->getListTomesExclus($_SESSION['userConnect']->user_id,$ID_SERIE);
             if ($nbalbum > 0) {
                  $nbmanquant  = $this->Tome->getNbAlbumToComplete($_SESSION['userConnect']->user_id,$ID_SERIE , false);
                   
             } else {
                 $nbmanquant = 0;
             }
            
             
        } else {
             $nbalbum = 0;
             $serieExclu = false;
             $tomesExclus = null;
             $nbmanquant = null;
             
        }

        $this->view->set_var(array(
          "nbAlbumCollec" =>  $nbalbum,
          "serieExclue" => $serieExclu,
          "tomesExclus" => $tomesExclus,
          "nbManquant" => $nbmanquant,
          "auteur" => $auteur,
          "pseudo" => $pseudo
        ));
        $this->view->render();
    }

    /*
     * Ancienne URL /serie.php?id_serie=X (issue #51) : redirection 301 vers l'URL
     * canonique serie-bd-id-slug, comme le faisait accesByExtension/serie.php.
     */
    public function Legacy () {
        $ID_SERIE = Bdo_Input::getInteger('id_serie', 0);
        $titre = '';
        if ($ID_SERIE > 0) {
            $resultat = Db_query('SELECT NOM FROM bd_serie WHERE ID_SERIE = ' . $ID_SERIE);
            $row = Db_fetch_object($resultat);
            if ($row) {
                $titre = $row->NOM;
            }
        }
        if ($titre === '') {
            http_response_code(404);
            die('S&eacute;rie introuvable.');
        }
        header('Location: ' . BDO_URL . 'serie-bd-' . $ID_SERIE . '-' . clean_url($titre), true, 301);
    }

}

?>
