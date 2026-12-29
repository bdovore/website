<?php


/**
 * Liste les séries de BD pour indexation google
 *
 * @author Tom
 */
class Liste_serie_bd extends Bdo_Controller {

    public function Index () {
        $this->loadModel("Serie");
        $let = lettreIndex(Bdo_Input::get("lettre","A"));

        $dbs_serie = $this->Serie->getListSerie($let);

        $this->view->set_var(array(
           "PAGETITLE" => "Toutes les séries : ".htmlPrepaTexte($let),
            "dbs_serie" => $dbs_serie
        ));
        $this->view->render();
    }

    public function SiteMap() {
        $this->loadModel("Serie");
        $let = lettreIndex(Bdo_Input::get("lettre","A"));

        $dbs_serie = $this->Serie->getListSerie($let);

        $this->view->set_var(array(
            "dbs_serie" => $dbs_serie
        ));
        $this->view->layout = "sitemap";
        $this->view->render();
    }
  }