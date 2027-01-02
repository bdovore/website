<?php

require_once dirname(__DIR__) . '/models/ParabdRules.php';

/*
 * @author : Tom
 *
 * Contrôleur pour l'échange de fichier JSON sur les différentes tables de base
 * auteur, Collection, Série, Album etc... pour remplir les listes en mode AJAX
 *
 * Peut servir de base d'une API pour mobile ?
 *
 */

class GetJSON extends Bdo_Controller {

    private const LIMITED_GENRES = [6, 8, 9, 10, 28, 51];

    public function Index() {
        Bdo_Cfg::setVar('debug',false);

        $data = Bdo_Input::get("data", "");
        $compress = Bdo_Input::get("compress", 1);
        if ($compress )  {
            ob_start("ob_gzhandler");
        }
        switch ($data) {
            case "Catalogue":
                $this->catalogue();
                break;
            case "Auteur" :
                $this->Auteur();
                break;
            case "Genre" :
                $this->Genre();
                break;
            case "Edition" :
                $this->Edition();
                break;

            case "Editeur" :
                $this->Editeur();
                break;
            case "Collection":
                $this->Collection();
                break;
            case "Album" :
                $this->Album();
                break;
            case "SansIsbnEan" :
                $this->loadModel('Serie');
                $tome_id = Bdo_Input::getInteger('id_tome');
                $default = $tome_id > 0 ? $this->Serie->isAlbumSansIsbnEan($tome_id) : $this->Serie->isSansIsbnEan(Bdo_Input::getInteger('id_serie'));
                $this->view->set_var('json', json_encode(array('sans_isbn_ean' => $default)));
                $this->view->layout = 'ajax';
                $this->view->render();
                break;
            case "Serie" :
                $this->Serie();
                break;
            case "SuggestionsExemplaire":
                $this->suggestionsExemplaire();
                break;
            case "Useralbum" :
                $this->Useralbum();
                break;
            case 'Userserie': 
                $this->Userserie();
                break;
            case 'Useractu' :
                $this->Useractu();
                break;
            case "Albummanquant" : 
                $this->Albummanquant();
                break;
            case "Actu":
                $this->Actu();
                break;
            case "Userstat":
                $this->Userstat();
                break;
            case "isExclu":
                $this->isExclu();
                break;
            case "ListExclusion":
                $this->listExclusion();
                break;
            case "ListTomesExclus": 
                $this->listTomesExclus();
                break;
            case "Userpref": 
                $this->Userpref();
                break;
            case "CollectionStat":
                $this->CollectionStat();
                break;
            default :
                break;
        }
    }

    private function catalogue() {
        $this->loadModel('BrowserCatalogue');
        $types = ['ser', 'alb', 'aut'];
        $query = is_string($_GET['q'] ?? '') ? mb_substr(trim($_GET['q'] ?? ''), 0, 120) : '';
        $scope = $_GET['scope'] ?? 'ser';
        $series = max(0, (int)Bdo_Input::getInteger('serie'));
        $offset = max(0, (int)Bdo_Input::getInteger('offset'));
        if ((!in_array($scope, $types, true) && !($scope === 'all' && $query !== '')) ||
            ($series && ($scope !== 'alb' || $query !== ''))) {
            http_response_code(400);
            return;
        }

        $rayon = is_string($_GET['rayon'] ?? '') ? trim($_GET['rayon']) : '';
        $genre = (int)Bdo_Input::getInteger('genre');
        $ids = [];
        $result = [];
        if (!$series && ($rayon || $genre || isset($_GET['facets']))) {
            $this->loadModel('Genre');
            $choices = [];
            foreach ($this->Genre->all()->a_dataQuery as $item) {
                $id = (int)$item->ID_GENRE;
                $choices[] = ['id'=>$id, 'label'=>$item->LIBELLE, 'rayon'=>$item->ORIGINE];
                if ((!$rayon || $item->ORIGINE === $rayon) && (!$genre || $id === $genre)) {
                    $ids[] = $id;
                }
            }
            if (isset($_GET['facets'])) $result['genres'] = $choices;
            if (!$rayon && !$genre) $ids = [];
            elseif (!$ids) $ids = [-1];
        }
        $restricted = ($_SESSION['userConnect']->user_id ?? 0) == 28039;
        if ($restricted) {
            $ids = $ids ? array_values(array_intersect($ids, self::LIMITED_GENRES)) : self::LIMITED_GENRES;
            if (!$ids) $ids = [-1];
            if (isset($result['genres'])) {
                $result['genres'] = array_values(array_filter($result['genres'],
                    static fn($genre) => in_array($genre['id'], self::LIMITED_GENRES, true)));
            }
        }
        $groups = [];
        $size = $query === '' ? 24 : 8;
        foreach ($scope === 'all' ? $types : [$scope] as $type) {
            if ($restricted && $query !== '' && $this->filterTerms($query) === '') {
                $groups[$type] = ['rows'=>[], 'more'=>false];
                continue;
            }
            if ($type === 'ser' && $query !== '') {
                $groups[$type] = $this->BrowserCatalogue->searchSeriesPage($query, $ids, $offset, $size);
                continue;
            }
            if ($type === 'ser' && $query === '' && !$rayon && !$genre && !$restricted &&
                ($_GET['sort'] ?? '') !== 'alpha') {
                $trending = $this->BrowserCatalogue->trendingSeries();
                if ($trending) {
                    $groups[$type] = ['rows'=>array_slice($trending, $offset), 'more'=>false];
                    $result['sort'] = 'trending';
                    continue;
                }
            }
            $groups[$type] = $this->BrowserCatalogue->page($type, $query, $ids,
                $series ? 'ser' : '', $series, 0, $offset, $size);
        }
        $approximate = false;
        $hasUnfilteredMatches = false;
        if (!$restricted && $query !== '' && !$offset && !array_filter(array_column($groups, 'rows'))) {
            if ($ids) {
                foreach (array_keys($groups) as $type) {
                    $unfiltered = $type === 'ser'
                        ? $this->BrowserCatalogue->searchSeriesPage($query, [], 0, 1)
                        : $this->BrowserCatalogue->page($type, $query, [], '', 0, 0, 0, 1);
                    if ($unfiltered['rows']) {
                        $hasUnfilteredMatches = true;
                        break;
                    }
                }
            }
            if (!$hasUnfilteredMatches) {
                foreach (array_keys($groups) as $type) {
                    $groups[$type]['rows'] = $this->BrowserCatalogue->suggestions($type, $query, $size, $ids);
                    if ($groups[$type]['rows']) $approximate = true;
                }
            }
        }
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode($result + ['groups'=>$groups, 'approximate'=>$approximate, 'hasUnfilteredMatches'=>$hasUnfilteredMatches], JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function Auteur() {
        $id_auteur = Bdo_Input::getInteger("id_auteur", 0);
        $term = Bdo_Input::get("term", "");
        $mode = Bdo_Input::getInteger("mode", 0);
        $pickup = Bdo_Input::getInteger("pickup", 0) === 1;
        $limit = $pickup ? 100 : 10;
        /*
         * Mode : 0 pour autocomplete, 1 pour l'ensemble des données
         */

        $this->loadModel("Auteur");
        if ($id_auteur <> 0) {
            $this->Auteur->set_dataPaste(array("ID_AUTEUR" => $id_auteur));
            $this->Auteur->load();
        } else if ($term <> "") {

            $idSearch = $this->idSearchTerm($term);
            //$where = " WHERE PSEUDO like '%" . Db_Escape_String($term) . "%' ORDER BY PSEUDO";
            $where = " WHERE MATCH(search_field) AGAINST( '" . Db_Escape_String($term) . "' IN NATURAL LANGUAGE MODE) "
                    . " OR PSEUDO like '%" . Db_Escape_String($term) . "%' "
                    . ($idSearch ? " OR ID_AUTEUR = " . $idSearch . " " : "")
                    . "ORDER BY " . ($idSearch ? "CASE WHEN ID_AUTEUR = " . $idSearch . " THEN 1 ELSE 0 END DESC, " : "")
                    . "CASE WHEN pseudo = '" . Db_Escape_String($term) . "' THEN 1 ELSE 0 END DESC, "
                    . "MATCH(search_field) AGAINST( '" . Db_Escape_String($term) . "') DESC, pseudo LIMIT 0, " . $limit;
            $this->Auteur->load("c", $where);
        } else {
            $this->view->set_var('json', $pickup ? "[]" : "{}");
        }
        if ($mode == 0 AND isset($this->Auteur->dbSelect->a_dataQuery)) {
            $arr = array();
            foreach ($this->Auteur->dbSelect->a_dataQuery as $obj) {

                $arr[] = (object) array(
                            'label' => $obj->PSEUDO,
                            'id' => $obj->ID_AUTEUR,
                            'default_role' => ParabdRules::defaultAuthorRole($obj)
                );
            }
            $this->view->set_var('json', json_encode($arr));
        } else if (isset($this->Auteur->dbSelect->a_dataQuery)) {
            $this->view->set_var('json', json_encode($this->Auteur->dbSelect->a_dataQuery));
        }

        $this->view->layout = "ajax";
        $this->view->render();
    }
    
    private function filterTerms ($term) {
        if (strpos($term, 'hentai')) {
            $term = "";
        }
        if (strpos($term, 'sex')) {
            $term = "";
        }
        if (strpos($term, 'porn')) {
            $term = "";
        }
        if (strpos($term, 'ero')) {
            $term = "";
        }
        if (strpos($term, 'gore')) {
            $term = "";
        }
        if (strpos($term, 'xxx')) {
            $term = "";
        }
        if (strpos($term, 'violence')) {
            $term = "";
        }
        if (strpos($term, 'hardcore')) {
            $term = "";
        }
        if (strpos($term, 'bitch')) {
            $term = "";
        }
        if (strpos($term, 'hardcore')) {
            $term = "";
        }
        if (strpos($term, 'slut')) {
            $term = "";
        }
        if (strpos($term, 'yaoi')) {
            $term = "";
        }
        if (strpos($term, 'ecchi')) {
            $term = "";
        }
        
        return $term;
    }

    private function idSearchTerm($term)
    {
        /*
         * Quand le terme saisi est un nombre entier, on recherche aussi par identifiant,
         * pour retrouver un auteur, une série ou un album malgré les titres homonymes.
         */
        $term = trim((string) $term);
        if ($term === '' || !ctype_digit($term)) return 0;
        return intval($term);
    }

    private function Album() {
        $ID_TOME = Bdo_Input::getInteger('id_tome', 0);
        $id_edition = Bdo_Input::getInteger('id_edition', 0);
        $isbn = Bdo_Input::get('ISBN', '');
        $id_serie = Bdo_Input::getInteger("id_serie",0);
        $ean = Bdo_Input::get('EAN', '');
        $mode = Bdo_Input::getInteger("mode", 0);
        $pickup = Bdo_Input::getInteger("pickup", 0) === 1;
        $term = Bdo_Input::get("term", "");
        $addfilter = "";
            if (($_SESSION['userConnect']->user_id ?? 0) == 28039) {
                $addfilter .= " AND g.ID_GENRE in (" . implode(',', self::LIMITED_GENRES) . ") ";
                $term = $this->filterTerms($term);
                    
            }
        if ($id_edition or $isbn <> '' or $ean <> '' ) {
            //selection par isbn ou ean

            if ($ean <> '') {
                // selection par ean
                $filter = "bd_edition.ean  ='" . Db_Escape_String($ean) . "'";
            } else if ($isbn <> '') {
                // selection par isbn
                $filter = "bd_edition.isbn = '" . Db_Escape_String($isbn) . "'";
            } else if ($id_edition){
                 $filter = "bd_edition.id_edition = ". $id_edition;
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
        } elseif ($ID_TOME <> 0) {
            // selection par id_tome
            $this->loadModel('Tome');
            $this->Tome->set_dataPaste(array(
                "ID_TOME" => $ID_TOME
            ));
            $this->Tome->load();

            $this->view->set_var('json', json_encode($this->Tome->dbSelect->a_dataQuery));
        } else {
            $term = Bdo_Input::get("term", "");
            $id_serie = Bdo_Input::get("id_serie",0);
            $id_auteur = Bdo_Input::getInteger("id_auteur", 0);
            $id_collection = Bdo_Input::getInteger("id_collection", 0);
            $where = "";
            
            if ($id_serie) {
                $where = " WHERE s.id_serie = $id_serie "; 
            } else  if ($id_auteur) {
                $where = " WHERE (bd_tome.ID_SCENAR = $id_auteur OR bd_tome.ID_COLOR = $id_auteur OR bd_tome.ID_DESSIN = $id_auteur OR "
                        . " bd_tome.ID_SCENAR_ALT = $id_auteur OR bd_tome.ID_COLOR_ALT = $id_auteur OR bd_tome.ID_DESSIN_ALT = $id_auteur )";
            } else if ($id_collection) {
                $where = " WHERE (c.id_collection = $id_collection) " ;
            } 
            else {
                $idSearch = $this->idSearchTerm($term);
                $escapedTerm = Db_Escape_String($term);
                if ($pickup) {
                    $where = " WHERE (bd_tome.TITRE like '%" . $escapedTerm . "%'" . ($idSearch ? " OR bd_tome.ID_TOME = " . $idSearch : "") . ") " . $addfilter
                            . " ORDER BY " . ($idSearch ? "CASE WHEN bd_tome.ID_TOME = " . $idSearch . " THEN 1 ELSE 0 END DESC, " : "")
                            . "CASE WHEN bd_tome.TITRE like '" . $escapedTerm . "%' THEN 1 ELSE 0 END DESC, bd_tome.TITRE limit 0, 100";
                } else {
                    $where = " WHERE (bd_tome.TITRE like '" . $escapedTerm . "%'" . ($idSearch ? " OR bd_tome.ID_TOME = " . $idSearch : "") . ") " . $addfilter
                            . ($idSearch ? " ORDER BY CASE WHEN bd_tome.ID_TOME = " . $idSearch . " THEN 1 ELSE 0 END DESC" : "")
                            . " limit 0,10";
                }
            }
            
            
           
            $this->loadModel('Tome');
            $this->Tome->load("c", $where);

            if ($mode == 0) {
                $arr = array();
                foreach ($this->Tome->dbSelect->a_dataQuery as $obj) {

                    $arr[] = (object) array(
                                'label' => $obj->TITRE_TOME,
                                'id' => $obj->ID_TOME
                    );
                }
                $this->view->set_var('json', json_encode($arr));
            } else {
                $this->view->set_var('json', json_encode($this->Tome->dbSelect->a_dataQuery));
            }
        }

        $this->view->layout = "ajax";

        $this->view->render();
    }

    private function Genre() {
        $id_genre = Bdo_Input::getInteger("id_genre", 0);
        $term = Bdo_Input::get("term", "");
        $mode = Bdo_Input::getInteger("mode", 0);
        /*
         * Mode : 0 pour autocomplete, 1 pour l'ensemble des données
         */
        $this->loadModel("Genre");
        if ($id_genre <> 0) {
            $this->Genre->set_dataPaste(array("ID_GENRE" => $id_genre));
            $this->Genre->load();
        } else {
            $idSearch = $this->idSearchTerm($term);
            $where = " WHERE LIBELLE like '%" . Db_Escape_String($term) . "%'"
                . ($idSearch ? " OR ID_GENRE = " . $idSearch : "")
                . " ORDER BY LIBELLE";
            $this->Genre->load("c", $where);
        }
        if ($mode == 0) {
            foreach ($this->Genre->dbSelect->a_dataQuery as $obj) {

                $arr[] = (object) array(
                            'label' => $obj->LIBELLE,
                            'id' => $obj->ID_GENRE
                );
            }
            $this->view->set_var('json', json_encode($arr ?? []));
        } else {
            $this->view->set_var('json', json_encode($this->Genre->dbSelect->a_dataQuery));
        }

        $this->view->layout = "ajax";
        $this->view->render();
    }

    private function Editeur() {
        $id_editeur = Bdo_Input::getInteger("id_editeur", 0);
        $term = Bdo_Input::get("term", "");
        $mode = Bdo_Input::getInteger("mode", 0);
        $pickup = Bdo_Input::getInteger("pickup", 0) === 1;
        /*
         * Mode : 0 pour autocomplete, 1 pour l'ensemble des données
         */
        $this->loadModel("Editeur");
        if ($id_editeur <> 0) {
            $this->Editeur->set_dataPaste(array("ID_EDITEUR" => $id_editeur));
            $this->Editeur->load();
        } else if ($term <> "") {
            $idSearch = $this->idSearchTerm($term);
            $escapedTerm = Db_Escape_String($term);
            $where = " WHERE MATCH (NOM) AGAINST ( '" . $escapedTerm . "'  IN NATURAL LANGUAGE MODE) OR "
                    . " NOM like '%" . $escapedTerm . "%' "
                    . ($idSearch ? " OR ID_EDITEUR = " . $idSearch . " " : "")
                    . " ORDER BY " . ($idSearch ? "CASE WHEN ID_EDITEUR = " . $idSearch . " THEN 1 ELSE 0 END DESC, " : "")
                    . "MATCH (NOM) AGAINST ( '" . $escapedTerm . "' ) DESC, NOM"
                    . ($pickup ? " LIMIT 0, 100" : "");
            
            $this->Editeur->load("c", $where);
        }
        if ($mode == 0) {
            $arr = array();
            foreach (($this->Editeur->dbSelect->a_dataQuery ?? array()) as $obj) {

                $arr[] = (object) array(
                            'label' => $obj->NOM,
                            'id' => $obj->ID_EDITEUR
                );
            }
            $this->view->set_var('json', json_encode($arr));
        } else {
            $this->view->set_var('json', json_encode($this->Editeur->dbSelect->a_dataQuery));
        }

        $this->view->layout = "ajax";
        $this->view->render();
    }

    private function Collection() {
        $id_editeur = Bdo_Input::getInteger("id_editeur", 0);
        $id_collection = Bdo_Input::getInteger("id_collection", 0);
        $term = Bdo_Input::get("term", "");
        $mode = Bdo_Input::getInteger("mode", 0);
        /*
         * Mode : 0 pour autocomplete, 1 pour l'ensemble des données
         */
        $this->loadModel("Collection");
        if ($id_collection <> 0) {
            $this->Collection->set_dataPaste(array("ID_COLLECTION" => $id_collection));
            $this->Collection->load();
        } else if ($id_editeur <> 0) {
            /*
             * Sélection de la liste des collection disponible pour cet éditeur
             */
            $where = " WHERE bd_collection.ID_EDITEUR =" . $id_editeur . " ";
            if ($term <> "" AND $term <> "<defaut>") {
                $idSearch = $this->idSearchTerm($term);
                $where .= " AND (bd_collection.NOM like '%" . Db_Escape_String($term) . "%'"
                    . ($idSearch ? " OR bd_collection.ID_COLLECTION = " . $idSearch : "") . ") ";
            }
            $where .= " ORDER BY bd_collection.NOM ";

            $this->Collection->load("c", $where);
        } else if ($term <> "") {
            $idSearch = $this->idSearchTerm($term);
            $where = " WHERE bd_collection.NOM like '%" . Db_Escape_String($term) . "%'"
                . ($idSearch ? " OR bd_collection.ID_COLLECTION = " . $idSearch : "")
                . " ORDER BY bd_collection.NOM LIMIT 0, 100";
            $this->Collection->load("c", $where);
        }
        if ($mode == 0) {
            $arr = array();
            foreach (($this->Collection->dbSelect->a_dataQuery ?? array()) as $obj) {

                $arr[] = (object) array(
                            'label' => $obj->NOM,
                            'id' => $obj->ID_COLLECTION
                );
            }
            $this->view->set_var('json', json_encode($arr));
        } else {
            $this->view->set_var('json', json_encode($this->Collection->dbSelect->a_dataQuery));
        }

        $this->view->layout = "ajax";
        $this->view->render();
    }

    private function Serie() {
        $id_serie = Bdo_Input::getInteger("id_serie", 0);
        $term = Bdo_Input::get("term", "");
        $mode = Bdo_Input::getInteger("mode", 0);
        $pickup = Bdo_Input::getInteger("pickup", 0) === 1;

        $this->loadModel("Serie");

        if ($id_serie <> 0) {
            $this->Serie->set_dataPaste(array("ID_SERIE" => $id_serie));
            $this->Serie->load();
        } else if ($term <> "") {
            $addfilter = "";
            if (($_SESSION['userConnect']->user_id ?? 0) == 28039) {
                $addfilter .= " AND bd_genre.ID_GENRE in (" . implode(',', self::LIMITED_GENRES) . ") ";
                 $term = $this->filterTerms($term);
                
                
            }
            $idSearch = $this->idSearchTerm($term);
            if ($pickup) {
                $escapedTerm = Db_Escape_String($term);
                $this->Serie->load("c", " WHERE (bd_serie.nom like '%" . $escapedTerm . "%'"
                    . ($idSearch ? " OR bd_serie.ID_SERIE = " . $idSearch : "") . ") " . $addfilter
                    . " GROUP BY bd_serie.ID_SERIE ORDER BY "
                    . ($idSearch ? "CASE WHEN bd_serie.ID_SERIE = " . $idSearch . " THEN 1 ELSE 0 END DESC, " : "")
                    . "CASE WHEN bd_serie.nom like '" . $escapedTerm . "%' THEN 1 ELSE 0 END DESC, bd_serie.NOM LIMIT 0, 100");
            } else {
                if ($mode == 2) {
                    $termc = str_replace("'", " ", $term);
                    $this->Serie->load('c'," WHERE (MATCH (NOM) AGAINST ( '".$termc."' IN NATURAL LANGUAGE MODE) ".($idSearch ? " OR bd_serie.ID_SERIE = " . $idSearch : "").") ".$addfilter ." GROUP BY ID_SERIE ORDER BY ".($idSearch ? "CASE WHEN bd_serie.ID_SERIE = " . $idSearch . " THEN 1 ELSE 0 END DESC, " : "")."(LOG(NBR_USER_ID_SERIE +2) + IF('".$termc."' = NOM, 1000, MATCH (NOM) AGAINST ( '".$termc."' IN NATURAL LANGUAGE MODE))) desc, NOM LIMIT 0,30");
                }
                if ($mode != 2 || count($this->Serie->dbSelect->a_dataQuery) == 0)
                {
                    $this->Serie->load("c", " WHERE (bd_serie.nom like '" . Db_Escape_String($term) . "%'".($idSearch ? " OR bd_serie.ID_SERIE = " . $idSearch : "").") ".$addfilter ." group by id_serie".($idSearch ? " ORDER BY CASE WHEN bd_serie.ID_SERIE = " . $idSearch . " THEN 1 ELSE 0 END DESC, bd_serie.NOM" : ""));

                }
            }
        }

        if ($mode == 0) {
            $arr = array();
            foreach (($this->Serie->dbSelect->a_dataQuery ?? array()) as $obj) {

                $arr[] = (object) array(
                            'label' => $obj->NOM_SERIE,
                            'id' => $obj->ID_SERIE
                );
            }
            $this->view->set_var('json', json_encode($arr));
        } else {
            $this->view->set_var('json', json_encode($this->Serie->dbSelect->a_dataQuery));
        }

        $this->view->layout = "ajax";
        $this->view->render();
    }

    private function suggestionsExemplaire() {
        header('Cache-Control: private, no-store');
        $suggestions = [];
        $userId = (int)($_SESSION['userConnect']->user_id ?? 0);
        if ($userId > 0 && Bdo_Cfg::user()->minAccesslevel(2)) {
            $this->loadModel('Useralbum');
            $suggestions = $this->Useralbum->suggestionsExemplaire($userId, Bdo_Input::get('champ'));
        }
        $this->view->layout = 'json';
        $this->view->set_var('json', json_encode($suggestions));
        $this->view->render();
    }

    private function Useralbum(){
        $id_tome = Bdo_Input::getInteger("id_tome",0);
        $id_edition = Bdo_Input::getInteger("id_edition",0);
        $mode = Bdo_Input::getInteger("mode",0);
        $flg_achat = Bdo_Input::get("flg_achat","N");
        $length = Bdo_Input::getInteger("length",10);
        $page = Bdo_Input::getInteger("page",1);
        $id_serie = Bdo_Input::getInteger("id_serie",0);
        $flg_pret = Bdo_Input::get("flg_pret","");
        $flg_exclu  = Bdo_Input::get("flg_exclu","N");
        $flg_num = Bdo_Input::get("flg_num", "");
        $flg_lu = Bdo_Input::get("flg_lu", "");
        $flg_cadeau = Bdo_Input::get("flg_cadeau", "");
        $term = Bdo_Input::get("term", "");
        $sort = Bdo_Input::get("sort","default");
        $origin = Bdo_Input::get("origin",""); // manga / comics / BD
        $from = Bdo_Input::getInteger("from",0);
        $withComment = Bdo_Input::get("withComment", "N");

        $this->loadModel("Useralbum");
        if ($withComment == "O") {
            $this->Useralbum->setWithUserComment(TRUE);
        }
        if ($length > 30000) $length = 30000;
        if (Bdo_Cfg::user()->minAccesslevel(2)) {
            $this->Useralbum->setWithCopyDetails();
            if ($mode ) {
                $limit = " limit ".($from+($page - 1)*$length).", ".$length;
                $where = " where ua.user_id = ".intval($_SESSION['userConnect']->user_id)." and flg_achat = '". Db_Escape_String($flg_achat)."' ";
                if ($id_serie)  $where.= " AND s.id_serie = ".$id_serie;
                
                if ($origin != "") {
                    $where.= " AND g.ORIGINE = '".Db_Escape_String($origin)."'";
                }
                if ($flg_pret) {
                    $where.= " AND flg_pret = '".Db_Escape_String($flg_pret)."'";
                }
                if ($flg_num) {
                    $where.= " AND FLG_NUM = '".Db_Escape_String($flg_num)."'";
                }
                if ($flg_lu) {
                    $where.= " AND FLG_LU = '".Db_Escape_String($flg_lu)."'";
                }
                if ($flg_cadeau) {
                    $where.= " AND flg_cadeau = '".Db_Escape_String($flg_cadeau)."'";
                }
                if ($term) {
                    $where .= " AND s.NOM like '%".Db_Escape_String($term)."%'";
                }
                // Les pages (limit) doivent suivre un ordre total : avec un tri sur
                // NOM_SERIE ou DATE_AJOUT seul, les albums ex aequo peuvent changer
                // d'ordre d'une requête à l'autre, et un album paraître sur deux
                // pages ou sur aucune. id_edition départage (unique pour un user).
                if ($sort == "date") {
                    $orderby = " ORDER BY DATE_AJOUT DESC, ua.id_edition";
                } else {
                    $orderby = " ORDER BY NOM_SERIE, ua.id_edition";
                }
                
                $dbs_album = $this->Useralbum->load("c",$where.$orderby. $limit);
                $infoalbum["data"] = $dbs_album->a_dataQuery;
                $nbr = Db_CountRow($this->Useralbum->select().$where);
                if ($flg_exclu == "O") {
                    $this->loadModel("Users_exclusions");
                    $where = " where users_exclusions.user_id = ".intval($_SESSION['userConnect']->user_id);
                    if ($id_serie) { 
                        $where.= " AND bd_serie.id_serie = ".$id_serie;
                        
                    }
                    $orderby = " ORDER BY NOM_SERIE";
                    $dbs_exclu = $this->Users_exclusions->load("c",$where.$orderby);
                    $infoalbum["exclu"] = $dbs_exclu->a_dataQuery;
                
                }
                $infoalbum["nbTotal"] = $nbr;
            }
            else {
                

                if ($id_edition) {
                    // selection par edition
                    $this->Useralbum->load("c"," WHERE ua.user_id = ".intval($_SESSION['userConnect']->user_id). " AND ua.id_edition = ".$id_edition);
                    $this->loadModel("Edition");
                    $this->Edition->set_dataPaste(array(
                        "ID_EDITION" => $id_edition
                    ));
                    $dbs_album = $this->Edition->load();
                    $id_serie = $this->Edition->ID_SERIE;
                    $id_tome = $this->Edition->ID_TOME;
                 } 
                 else {
                    // selection par id_tome
                    $this->Useralbum->load("c"," WHERE ua.user_id = ".intval($_SESSION['userConnect']->user_id). " AND bd_tome.id_tome = ".$id_tome);
                    $this->loadModel("Tome");
                    $this->Tome->set_dataPaste(array(
                            "ID_TOME" => $id_tome
                        ));
                    $dbs_album = $this->Tome->load();
                    $id_serie = $this->Tome->ID_SERIE ?? 0;
                 }
                $this->loadModel("Users_exclusions");
                // on check si l'album ou la série est exclue
                $exclu = $this->Users_exclusions->isExclu(intval($_SESSION['userConnect']->user_id), $id_tome, $id_serie);
                $nbserie = $this->Useralbum->isSerieInCollection($id_serie,intval($_SESSION['userConnect']->user_id));
                $infoalbum["data"] = $this->Useralbum->dbSelect->a_dataQuery;
                $infoalbum["nbAlbumSerie"] = $nbserie;
                $infoalbum["exclu"] = (count($this->Useralbum->dbSelect->a_dataQuery) > 0 ? 0 : $exclu);
            }
            $this->view->set_var('json', json_encode($infoalbum));
              

        }

        $this->view->layout = "ajax";
        $this->view->render();


    }
    
    private function Userserie () {
        $length = Bdo_Input::getInteger("length",10);
        $page = Bdo_Input::getInteger("page",1);
        $from = Bdo_Input::getInteger("from",0);
        $term = Bdo_Input::get("term",""); // filtre de recherche 
        $origin = Bdo_Input::get("origin",""); // manga / comics / BD
        $complet = Bdo_Input::get("complet","");
        
        if (Bdo_Cfg::user()->minAccesslevel(2)) {
            $this->loadModel("Useralbum");
            $this->loadModel("Users_exclusions");
            $user_id = intval($_SESSION['userConnect']->user_id);
            // Tri des séries (même liste blanche et même défaut que le contrôleur web Macollection)
            $tri = Bdo_Input::get("tri", "titre_asc");
            if (!in_array($tri, Useralbum::TRIS_SERIE)) {
                $tri = "titre_asc";
            }
            $dbs_serie = $this->Useralbum->getUserSerie($user_id, $page, $length,$term,$origin,$auteur="", $liste="", $complet, $from, "Tous", $tri);
            $a_obj = array();
            foreach ($dbs_serie as $serie) {
                $a_obj[] = $serie;
            }
           // $listSerie = $this->Users_exclusions->getListSerieToComplete($user_id,!$flg_achat);
            $stat = $this->Useralbum->getStatistiques($user_id,"album","",$origin,"",$term);
             $nbr = $stat["nbseries"];
            $this->view->set_var('json', json_encode(array (
                "nbserie" => $nbr,
                "tri" => $tri,
                "data" => $a_obj
            )));
        }
        $this->view->layout = "ajax";
        $this->view->render();
    }
    
    private function Useractu() {
        if (User::minAccesslevel(2)) {
            $this->loadModel("Tome");
            $nb_mois = Bdo_Input::getInteger("nb_mois",1);
            $page = Bdo_Input::getInteger("page",1);
            $mode = Bdo_Input::getInteger("mode",1);
            // creation du filtre par défaut sur les série
            // mode : 1 => serie, 2 => auteur favoris, 3 => coffrets
            $dbs_tome = $this->Tome->getUserActualite($mode, $nb_mois,$page);

            $this->view->set_var('json', json_encode(array(
                "data" => $dbs_tome->a_dataQuery,
                "page" => $page,
                "nb_mois" => $nb_mois,
                "mode" => $mode
                )));
        }
         $this->view->layout = "ajax";
        $this->view->render();
    }
    
    private function Albummanquant () {
        // liste les albums manquants pour une série si id_serie renseigné, renvoie les séries à compléter sinon
         if (User::minAccesslevel(2)) {
             $rawSerie = Bdo_Input::getInteger("id_serie", 0);
             $id_serie = max(0, is_scalar($rawSerie) ? (int) $rawSerie : 0);
             $user_id = intval($_SESSION['userConnect']->user_id);
             $rawIncludeAchat = Bdo_Input::getInteger("includeAchat", 1);
             $flg_achat = is_scalar($rawIncludeAchat) ? (int) $rawIncludeAchat : 1;
             $rawLength = Bdo_Input::getInteger("length", 0);
             $length = max(0, is_scalar($rawLength) ? (int) $rawLength : 0);
             $rawPage = Bdo_Input::getInteger("page", 1);
             $page = max(1, is_scalar($rawPage) ? (int) $rawPage : 1);
             $rawFrom = Bdo_Input::getInteger("from", 0);
             $from = max(0, is_scalar($rawFrom) ? (int) $rawFrom : 0);
             $rawMode = Bdo_Input::get("mode", "");
             $mode = is_string($rawMode) ? $rawMode : "";
             $rawRayon = Bdo_Input::get("rayon", "");
             $rayon = (is_string($rawRayon) && in_array($rawRayon, array("BD", "Mangas", "Comics"), true)) ? $rawRayon : "";
             $rawTerm = Bdo_Input::get("term", "");
             if (!is_string($rawTerm) || $rawTerm === "") {
                 $rawTerm = Bdo_Input::get("q", "");
             }
             $term = is_string($rawTerm) ? trim($rawTerm) : "";
             $rawSort = Bdo_Input::get("sort", "");
             $sort = is_string($rawSort) ? $rawSort : "";
             if ($id_serie > 0 || $mode === "all") {
                  $this->loadModel("Useralbum");
                  $this->loadModel("Tome");
                  if ($id_serie == 0) {
                      // Ordre total (ID_TOME départage) : les pages (limit) ne
                      // doivent ni répéter ni sauter un album
                      $allOrders = array(
                          "parution_desc" => "ORDER BY en.DTE_PARUTION DESC, bd_tome.ID_TOME DESC",
                          "parution_asc" => "ORDER BY en.DTE_PARUTION ASC, bd_tome.ID_TOME ASC",
                          "serie_asc" => "ORDER BY NOM_SERIE ASC, bd_tome.NUM_TOME ASC, bd_tome.ID_TOME ASC",
                      );
                      $order = (is_string($sort) && isset($allOrders[$sort]))
                          ? $allOrders[$sort]
                          : $allOrders["parution_desc"];
                  } else {
                      $serieOrders = array(
                          "tome_desc" => "ORDER BY bd_tome.NUM_TOME DESC, en.DTE_PARUTION DESC, bd_tome.ID_TOME DESC",
                          "tome_asc" => "ORDER BY bd_tome.NUM_TOME ASC, en.DTE_PARUTION ASC, bd_tome.ID_TOME ASC",
                      );
                      $order = (is_string($sort) && isset($serieOrders[$sort]))
                          ? $serieOrders[$sort]
                          : "";
                  }
                  $nbalbum = $this->Useralbum->isSerieInCollection($id_serie, $user_id);
                  $dbs_tomeComplete  = $this->Tome->getListAlbumToComplete($user_id, $id_serie, !$flg_achat, $page, $length, $order, $from, $rayon, $term);
                  if ($id_serie) {
                      $nbmanquant = count($dbs_tomeComplete->a_dataQuery);
                  } else {
                      $nbmanquant = $this->Tome->getNbAlbumToComplete($user_id, 0, !$flg_achat, $rayon, $term);
                  }
                  
                  $this->view->set_var('json', json_encode(array(
                     "nbalbum" => $nbalbum,
                     "nbmanquant"=> $nbmanquant,
                     "data" => $dbs_tomeComplete->a_dataQuery
                      
                  )));
             } else  {
                 // récupérer la liste des séries à compléter
                 $this->loadModel("Users_exclusions"); 
                 $listSerie = $this->Users_exclusions->getListSerieToComplete($user_id, $flg_achat);
                 $this->view->set_var('json', json_encode(array(
                     "data" => $listSerie)));
             } 
             
         }
          $this->view->layout = "ajax";
        $this->view->render();
    }
    
    private function Actu() {
         $this->loadModel('Actus');
         $filter_origine = Bdo_Input::get("origine","BD");
         $mode = Bdo_Input::getInteger("mode", 1);
         $nbmois = Bdo_Input::getInteger("period", 2);
         $page = Bdo_Input::getInteger("page", 1);
         $length = Bdo_Input::getInteger("length", 10);
         $limit = " limit ".(($page - 1)*$length).", ".$length; 
        
          $this->loadModel('Edition');
         if ($mode == 1) {
             
         
            // tendances
           $dbs_tome = $this->Edition->load('c', "
               WHERE bd_edition.`DTE_PARUTION`> date_add(now(),INTERVAL - 6 MONTH)
                        and g.origine = '".$filter_origine ."' and bd_edition.PROP_STATUS=1
                   ORDER BY (15.0*bd_edition_stat.NBR_USER_ID_EDITION /(DATEDIFF(now(),DTE_PARUTION) +1))  DESC ".$limit);

        
        } else {
            // parutions 
           if ($nbmois > 0) {
               $filterdate = "bd_edition.`DTE_PARUTION`> date_add(now(),INTERVAL - ". $nbmois ." MONTH) AND bd_edition.`DTE_PARUTION` < now() ";
           } else {
               $filterdate = "bd_edition.`DTE_PARUTION`< date_add(now(),INTERVAL  ". abs($nbmois) ." MONTH) AND bd_edition.`DTE_PARUTION` > now() ";
           }
           $dbs_tome = $this->Edition->load('c', "
               WHERE ". $filterdate ."
                        and g.origine = '".$filter_origine ."' and bd_edition.PROP_STATUS=1
                   ORDER BY DTE_PARUTION  ". (($nbmois > 0 ) ? " DESC " : " ASC ").$limit);

        }
        
        $this->view->set_var('json', json_encode($dbs_tome->a_dataQuery));
        $this->view->layout = "ajax";
        $this->view->render();
         
    }
    
    private function Edition () {
        $id_tome = Bdo_Input::getInteger("id_tome",0);
        $this->loadModel('Edition');

        $dbs_edition = $this->Edition->load("c", "where PROP_STATUS not in ('0','99','98') and bd_tome.id_tome =" . $id_tome ." ORDER BY DATE_PARUTION_EDITION");
          $this->view->set_var('json', json_encode($dbs_edition->a_dataQuery));
         $this->view->layout = "ajax";
           $this->view->render();
         
    }
    
    private function Userstat () {
        
        $orig= Bdo_Input::get("origine","");
        if (User::minAccesslevel(2)) {
            $user_id = intval($_SESSION['userConnect']->user_id);
        
            $this->loadModel("Useralbum");
        
            $stat = $this->Useralbum->getStatistiques($user_id, $stat="all", $auteur="",$origin=$orig);
            $this->view->set_var('json',json_encode($stat));
        }
       
        $this->view->layout = "ajax";
        $this->view->render();
    }
    
    public function isExclu () {
        $id_tome = Bdo_Input::getInteger("id_tome");
        $id_serie = Bdo_Input::getInteger("id_serie");
        if (User::minAccesslevel(2)) {
            $user_id = intval($_SESSION['userConnect']->user_id);
        
            $this->loadModel("Users_exclusions");
        
            $stat = $this->Users_exclusions->isExclu($user_id, $id_tome, $id_serie);
            $this->view->set_var('json',json_encode($stat));
        }
         $this->view->layout = "ajax";
        $this->view->render();
    }
    
    public function listExclusion () {
         if (User::minAccesslevel(2)) {
            $user_id = intval($_SESSION['userConnect']->user_id);
        
            $this->loadModel("Users_exclusions");
        
            $stat = $this->Users_exclusions->getListSerieExcluSource($user_id);
            $this->view->set_var('json',json_encode($stat));
        }
        $this->view->layout = "ajax";
        $this->view->render();
    }
    
    public function listTomesExclus () {
        $id_serie = Bdo_Input::getInteger("id_serie");
        if (User::minAccesslevel(2)) {
            $user_id = intval($_SESSION['userConnect']->user_id);
        
            $this->loadModel("Users_exclusions");
        
            if (Bdo_Input::getInteger("with_details", 0) === 1) {
                $stat = $this->Users_exclusions->getListTomesExclusDetails($user_id, $id_serie);
            } else {
                $stat = $this->Users_exclusions->getListTomesExclus($user_id, $id_serie);
            }
            $this->view->set_var('json',json_encode($stat));
        }
        $this->view->layout = "ajax";
        $this->view->render();
    }
    
    private function Userpref() {
        if (User::minAccesslevel(2)) {
            $user_id = intval($_SESSION['userConnect']->user_id);
            $this->loadModel("User");
            $this->User->set_dataPaste(array("user_id" =>$user_id ));
            $user = $this->User->load();
            
            $a_result = array(
            "OpenCollec" => $this->User->OPEN_COLLEC == 'Y',
            "ExplicitContent" => $this->User->EXPLICIT_CONTENT == "1"

            );
          
             $this->view->set_var('json',json_encode($a_result));
        }
        $this->view->layout = "ajax";
        $this->view->render();
    }
    
    private function CollectionStat () {
        // by  = type de comptage genre, auteur, éditeur...
        $by = Bdo_Input::get("by","genre");
         if (User::minAccesslevel(2)) {
            $user_id = intval($_SESSION['userConnect']->user_id);
            $this->loadModel("Useralbum");
            
            switch ($by) {
                case "editeur" :
                     $stat = $this->Useralbum->getStatByEditeur($user_id);
                    break;
                case "auteur": 
                     $stat = $this->Useralbum->getAuteurFavoris($user_id);
                    break;
                case "note":
                    $stat = $this->Useralbum->getStatByNotes($user_id);
                    break;
                case "genre":
                default: 
                     $stat = $this->Useralbum->getStatByGenre($user_id);
                    
            }
           
            
            $this->view->set_var('json',json_encode($stat));
         }
        $this->view->layout = "ajax";
        $this->view->render();
    }
}

?>
