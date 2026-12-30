<?php


/**
 * Liste les auteurs de BD pour indexation google
 *
 * @author Tom
 */
class Liste_auteur_bd extends Bdo_Controller {

    public function Index () {
        $let = lettreIndex(Bdo_Input::get("lettre","A"));
        $this->loadModel("Auteur");

        $dbs_auteur = $this->Auteur->load("c", " WHERE PSEUDO like '".motifIndex($let)."' ESCAPE '!'");

        $this->view->set_var(array(
           "PAGETITLE" => "Tous les auteurs : ".$let,
            "dbs_auteur" => $dbs_auteur
        ));
        $this->view->render();
    }

    public function SiteMap () {
        $let = lettreIndex(Bdo_Input::get("lettre","A"));
        $this->loadModel("Auteur");

        $dbs_auteur = $this->Auteur->load("c", " WHERE PSEUDO like '".motifIndex($let)."' ESCAPE '!'");

        $this->view->set_var(array(
            "dbs_auteur" => $dbs_auteur
        ));
        $this->view->layout = "sitemap";
        $this->view->render();
    }
  }