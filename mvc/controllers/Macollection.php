<?php

/*
 * @author : Tom
 * Contrôleur pour l'ajout, la consultation, l'édition des infos persos de la colleciton
 * Il alimente la plupart des pages perso de la collection
 *
 */

class Macollection extends Bdo_Controller {

    // Timestamp de la collection avant la dernière modification (majLastUpdate).
    // Renvoyé à l'app (previous_timestamp) : s'il diffère du timestamp qu'elle
    // connaît, la collection a été modifiée ailleurs (site, autre appareil) et
    // l'app doit la resynchroniser.
    private $previousLastUpdate = null;

    public function Index () {
        // page d'accueil de la collection
        // liste les albums

        if (User::minAccesslevel(2)) {
            $user_id = intval($_SESSION["userConnect"]->user_id);
            $this->loadModel('Useralbum');
            $user = $this->getUserInfo();

            $open_collec = Bdo_Input::post("open_collec","");

            if ($open_collec <> "") {
                if ($open_collec <> 'Y')
                    $open_collec = 'N';

                // mise à jour des paramètres de la collection
                $user->set_dataPaste(array("OPEN_COLLEC" => $open_collec));
                $user->update();
            }

            $this->view->set_var('a_lastAchat',$this->Useralbum->lastAchat($user_id));
            $this->view->set_var('a_lastFuturAchat',$this->Useralbum->lastFuturAchat($user_id));

            // Récupère les contributions
            $this->loadModel("User_album_prop");
            $prop_stat = $this->User_album_prop->getUserStat($user_id);

            $user_prop_alb =  $prop_stat["user_prop_alb"];
            $user_prop_corr = $prop_stat["user_prop_corr"];

            $parabd_available = parabdMenuVisible();
            $parabd_charter = null;
            $parabd_charter_message = '';
            $parabd_charter_error = '';
            if ($parabd_available) {
                $this->loadModel('ParabdService');
                if ($_SERVER['REQUEST_METHOD'] === 'POST' && Bdo_Input::post('parabd_charter_form', '') === '1') {
                    if (!parabdValidateCsrf('parabd-profile', Bdo_Input::post('csrf_token', ''))) {
                        $parabd_charter_error = 'Le formulaire a expiré. Rechargez la page puis réessayez.';
                    } else {
                        $accepted = Bdo_Input::postInteger('parabd_charter_accepted', 0) === 1;
                        $this->ParabdService->setCharterAcceptance($user_id, $accepted);
                        $parabd_charter_message = $accepted ? 'Acceptation de la charte Para-BD enregistrée.' : 'Acceptation de la charte Para-BD retirée.';
                    }
                }
                $parabd_charter = $this->ParabdService->getCharterAcceptance($user_id);
            }

           
        }
        else {
            die("Vous devez vous authentifier pour accéder à cette page.");
        }
        
        $content = isset($_SERVER["CONTENT_TYPE"]) ? $_SERVER["CONTENT_TYPE"] : "";
        if ($content == "application/json") {
            $this->view->layout = "ajax";
             $this->view->set_var( 'json', json_encode(array (
                "stat" => $this->Useralbum->getStatistiques($user_id),
                "user_prop_alb" => $user_prop_alb ,
                "user_prop_corr" => $user_prop_corr,
                "a_carre" => $this->Useralbum->carre($this->getUserInfo()),
                "user_id" => $user_id,
                "carre_type" => $user->CARRE_TYPE,
                "open_collec" => $user->OPEN_COLLEC,
                "parabd_available" => $parabd_available,
                "parabd_charter" => $parabd_charter
                )));
            $this->view->render();
        } else {
             $this->view->set_var( array (
                "stat" => $this->Useralbum->getStatistiques($user_id),
                "user_prop_alb" => $user_prop_alb ,
                "user_prop_corr" => $user_prop_corr,
                "a_carre" => $this->Useralbum->carre($this->getUserInfo()),
                "user_id" => $user_id,
                "carre_type" => $user->CARRE_TYPE,
                "open_collec" => $user->OPEN_COLLEC,
                "parabd_available" => $parabd_available,
                "parabd_charter" => $parabd_charter,
                "parabd_charter_csrf" => $parabd_available ? parabdCsrfToken('parabd-profile') : '',
                "parabd_charter_message" => $parabd_charter_message,
                "parabd_charter_error" => $parabd_charter_error
                ));
            $this->view->set_var("PAGETITLE","Ma Collection de sur Bdovore");
            $this->view->render();
        }
    }

    private function getUserInfo() {
        /*
         * Récupère les infos du user connecté
         */
        $user = new User(intval($_SESSION["userConnect"]->user_id));
        $user->load();

        return $user;
    }

    /**
     * Contrôle commun aux modifications de la collection. Depuis le site : POST et jeton de
     * session. L'app s'authentifie à chaque requête (Bearer ou API_TOKEN, déjà vérifiés par
     * User::autoLogin()) et garde ses appels actuels, GET compris.
     */
    private function modificationAutorisee() {
        $connecte = !empty($_SESSION['userConnect']->user_id);
        if ($connecte && (is_string(AccountSecurity::bearer($_SERVER)) || isset($_GET['API_TOKEN'])
            || $this->formulaireValide())) {
            return true;
        }
        // Visiteur ou session expirée : 401, comme pour un jeton d'API refusé.
        http_response_code($connecte ? 403 : 401);
        $this->view->layout = 'ajax';
        // Vue commune : celles des exclusions répondent toujours "ok", ce que l'app attend.
        $this->view->addPhtmlFile('macollection/refus', 'BODY');
        $this->view->set_var('json', json_encode(['error' => 'Session expirée. Rechargez la page.']));
        $this->view->render();
        return false;
    }

    private function formulaireValide() {
        return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
            && adminValidateCsrf('collection', Bdo_Input::post('csrf_token'));
    }

    public function majCollection () {
        if (!$this->modificationAutorisee()) return;
        $this->view->layout = 'ajax';
        $userId = (int)($_SESSION['userConnect']->user_id ?? 0);
        $edition = Bdo_Input::requestInteger('id_edition', 0);
        $v2 = Bdo_Input::request('api_version', 1) == 2;
        $last = null;
        $errors = [];
        if (!$userId || !is_int($edition) || $edition <= 0) {
            $errors = [
                'CODE' => $userId ? 'ERR_EDITION' : 'ERR_AUTH',
                'MSG' => $userId ? 'Id edition nécessaire' : 'Connexion nécessaire',
            ];
        } else {
            $this->loadModel('Useralbum');
            try {
                // Les anciens clients utilisent GET, le site transmet les données privées en POST.
                $changes = Useralbum::copyChanges($_POST + $_GET);
                if (array_diff_key($changes, $this->Useralbum->a_column)) {
                    throw new InvalidArgumentException("Schéma de collection à actualiser.");
                }
                $this->Useralbum->load('c', " WHERE ua.user_id = $userId AND ua.id_edition = $edition");
                $exists = isset($this->Useralbum->ID_EDITION);
                foreach (['achat', 'pret', 'dedicace', 'tete', 'cadeau', 'lu', 'num'] as $name) {
                    $key = 'flg_' . $name;
                    $value = Bdo_Input::request($key, $exists ? null : 'N');
                    if ($value === null) continue;
                    if (!in_array($value, ['O', 'N'], true)) {
                        throw new InvalidArgumentException("Valeur incorrecte pour $key.");
                    }
                    $changes[in_array($name, ['lu', 'num']) ? strtoupper($key) : $key] = $value;
                }
                foreach (['nom_pret', 'email_pret', 'comment', 'date_achat', 'cote'] as $key) {
                    $value = Bdo_Input::request($key, null);
                    if ($value === null) continue;
                    if (!is_string($value)) {
                        throw new InvalidArgumentException("Valeur incorrecte pour $key.");
                    }
                    $changes[$key] = $value;
                }
                if (isset($changes['cote']) && $changes['cote'] !== '' &&
                    !is_numeric(str_replace(',', '.', $changes['cote']))) {
                    throw new InvalidArgumentException('Prix incorrect.');
                }
                $acquired = ($changes['flg_achat'] ?? null) === 'N' &&
                    (!$exists || $this->Useralbum->FLG_ACHAT === 'O');
                if (!$exists || $acquired) {
                    $changes['date_ajout'] = date('d/m/Y H:i:s');
                    if ($acquired && !isset($changes['date_achat'])) {
                        $changes['date_achat'] = $changes['date_ajout'];
                    }
                }
                $this->Useralbum->set_dataPaste(['id_edition' => $edition, 'user_id' => $userId] + $changes);
                $this->Useralbum->update();
                if (empty($this->Useralbum->error)) {
                    $last = $this->majLastUpdate($userId);
                } else {
                    $errors = (array)$this->Useralbum->error;
                }
            } catch (InvalidArgumentException $e) {
                $errors[] = $e->getMessage();
            }
        }
        $this->view->set_var('json', json_encode($v2 ? [
            'error' => $errors['MSG'] ?? implode(' ', $errors), 'timestamp' => $last,
            'previous_timestamp' => $this->previousLastUpdate,
        ] : $errors));
        $this->view->render();
    }

    public function addSerie () {
        if (!$this->modificationAutorisee()) return;
        /*
         * Ajut d'une série complète dans sa collection pour aller plus vite
         * On met l'édition par défaut pour tous les albums de la série
         * Possible de passer toute ue série en futur achat via flg_achat
         */
         $apiversion = Bdo_Input::get("api_version",1);
         if (! empty($_SESSION['userConnect']->user_id)) {
            $user_id = intval($_SESSION['userConnect']->user_id);
            $id_serie = Bdo_Input::getInteger("id_serie",0);
            $flg_achat = Bdo_Input::get('flg_achat','N');
            
            $this->loadModel('Useralbum');
            if ($id_serie <> 0) {
                $this->Useralbum->addSerieForUser($id_serie, $user_id, $flg_achat);
                 $last = $this->majLastUpdate($user_id);
                 
                if ($apiversion == 2 ) {
                    $this->view->set_var('json', json_encode(array("error" => $this->Useralbum->error, "timestamp" => $last, "previous_timestamp" => $this->previousLastUpdate) ));
                } else {
                    $this->view->set_var('json', json_encode( $this->Useralbum->error));
                }
            } else {
                $this->view->set_var('json', json_encode(array('CODE'=> 'ERR_SERIE', 'MSG' => "Id serie nécessaire")));

            }
            
         }
        
         $this->view->layout = "ajax";
         $this->view->render();

    }

    public function wishlistSerie () {
        if (!$this->modificationAutorisee()) return;
        /*
         * Bouton "je veux tout" : met en wishlist (futur achat) tous les albums
         * "standard" d'une série (hors coffrets, intégrales, éditions spéciales),
         * sur l'édition par défaut de chaque tome, en écartant les tomes ignorés.
         * Même contrat que addSerie, avec en plus la liste des albums ajoutés :
         * api_version=2 -> {error, timestamp, items}, items au même format
         * que l'endpoint Album (Getjson)
         */
         $apiversion = Bdo_Input::get("api_version",1);
         if (! empty($_SESSION['userConnect']->user_id)) {
            $user_id = intval($_SESSION['userConnect']->user_id);
            $id_serie = Bdo_Input::getInteger("id_serie",0);

            $this->loadModel('Useralbum');
            if ($id_serie <> 0) {
                // éditions qui vont être ajoutées, récupérées avant l'insertion
                $a_id_edition = $this->Useralbum->getIdEditionsSerieForUser($id_serie, $user_id, true);

                $this->Useralbum->addSerieForUser($id_serie, $user_id, 'O', true);
                 $last = $this->majLastUpdate($user_id);

                $a_items = array();
                if (! empty($a_id_edition)) {
                    $this->loadModel('Edition');
                    $dbs_album = $this->Edition->load("c", "WHERE bd_edition.id_edition IN (".implode(",", $a_id_edition).") ORDER BY bd_tome.NUM_TOME");
                    $a_items = $dbs_album->a_dataQuery;
                }

                if ($apiversion == 2 ) {
                    $this->view->set_var('json', json_encode(array("error" => $this->Useralbum->error, "timestamp" => $last, "previous_timestamp" => $this->previousLastUpdate, "items" => $a_items) ));
                } else {
                    $this->view->set_var('json', json_encode( $this->Useralbum->error));
                }
            } else {
                $this->view->set_var('json', json_encode(array('CODE'=> 'ERR_SERIE', 'MSG' => "Id serie nécessaire")));

            }

         }

         $this->view->layout = "ajax";
         $this->view->render();

    }

    /** Date de dernière modification de la collection. */
    private function lastUpdate ($user_id) {
        $this->loadModel("User");
        $this->User->set_dataPaste(array("user_id" => $user_id ));
        $this->User->load();
        return $this->User->LAST_UPDATE ?? null;
    }

    private function majLastUpdate ($user_id) {
         // Mise à jour du timestamp
        $last =  date("Y-m-d H:i:s");;
        $this->previousLastUpdate = $this->lastUpdate($user_id);
        $this->User->set_dataPaste(array("user_id" =>$user_id,
               "LAST_UPDATE" => $last ));
         $this->User->update();
         
         return($last);
    }

    public function mesEtageres () {
      if (User::minAccesslevel(2)) {
          $user_id = intval($_SESSION["userConnect"]->user_id);
          $this->loadModel('Useralbum');

          $this->Useralbum->setWithCopyDetails();

          $rawPage = Bdo_Input::getInteger("page", 1);
          $page = max(1, is_scalar($rawPage) ? (int) $rawPage : 1);
          $rawLength = Bdo_Input::getInteger("length", 0);
          $length = is_scalar($rawLength) ? (int) $rawLength : 0;
          $rawSelType = Bdo_Input::get("sel_type", "Tous");
          $sel_type = is_string($rawSelType) ? $rawSelType : "Tous";
          if (!in_array($sel_type, array("Tous", "BD", "Mangas", "Comics"), true)) {
              $sel_type = "Tous";
          }

          $rawViewMode = Bdo_Input::get("view", "");
          $view_mode = is_string($rawViewMode) ? $rawViewMode : "";
          if ($view_mode === "" && isset($_COOKIE["view_mode"]) && is_string($_COOKIE["view_mode"])) {
              $view_mode = $_COOKIE["view_mode"];
          }
          if (!in_array($view_mode, array("table", "grid"), true)) {
              $view_mode = "table";
          }
          setcookie("view_mode", $view_mode, time() + 2592000, "/");

          $rawGridSize = Bdo_Input::get("grid_size", "");
          $grid_size = is_string($rawGridSize) ? $rawGridSize : "";
          if ($grid_size === "" && isset($_COOKIE["grid_size"]) && is_string($_COOKIE["grid_size"])) {
              $grid_size = $_COOKIE["grid_size"];
          }
          if (!in_array($grid_size, array("small", "medium", "large"), true)) {
              $grid_size = "medium";
          }

          // Options de pagination uniformisées : 12, 24, 48, 96
          if ($length <= 0) {
              if (isset($_COOKIE["l_etageres"])) {
                  $length = intval($_COOKIE["l_etageres"]);
              } else {
                  $length = 24;
              }
          }
          $valid_lengths = array(12, 24, 48, 96);
          if (!in_array($length, $valid_lengths, true)) {
              $length = 24;
          }
          setcookie("l_etageres", $length, time() + 2592000);

          $rawSearch = Bdo_Input::get("l_search", "");
          $l_search = is_string($rawSearch) ? $rawSearch : "";


          $rawSort = Bdo_Input::getInteger("sort", 9);
          $sort = is_scalar($rawSort) ? (int) $rawSort : 9;
          $order = Bdo_Input::get("order") === "ASC" ? "ASC" : "DESC";

          // tableau pour gérer les order by
          $a_order[0]= "IMG_COUV";
          $a_order[1]= "TITRE_TOME $order, NUM_TOME"; // MySQL: "ORDER BY column1 TRI1, column2 TRI2". TRI1, TRI2 dans [ASC, DESC]
          $a_order[2]= "NOM_SERIE $order, NUM_TOME";
          $a_order[3]= "NUM_TOME";
          $a_order[4]= "NOM_EDITION";
          $a_order[5]= "NOM_COLLECTION";
          $a_order[6]= "scpseudo";
          $a_order[7]= "depseudo";
          $a_order[8]= "DATE_ACHAT";
          $a_order[9]= "cote";
          $a_order[10]= "FLG_PRET";
          $a_order[11]= "FLG_CADEAU";
          $a_order[12]= "FLG_LU";
          $a_order[13]= "FLG_TETE";
          $a_order[14]= "FLG_DEDICACE";
          $a_order[15]= "comment";
          $a_order[16]= "NOM_PRET";
          $a_order[17]= "EMAIL_PRET";
          $a_order[18]= "FLG_NUM";

          // Les exemplaires sans étagère restent en fin de liste dans les deux sens.
          $shelf = "IF(ua.flg_num = 'O', NULL, NULLIF(TRIM(ua.etagere), ''))";
          $a_order[19] = "($shelf IS NULL), $shelf";
          $a_order[20] = "ua.vendeur";
          $a_order[21] = "IF(ua.flg_num = 'O', NULL, ua.etat)";
          $a_order[22] = "IF(ua.flg_num = 'O', NULL, ua.flg_a_vendre)";
          $a_order[23] = "IF(ua.flg_num = 'O', NULL, ua.flg_tirage_limite)";
          $a_order[24] = "IF(ua.flg_num = 'O' OR ua.flg_tirage_limite <> 'O', NULL, ua.num_exemplaire)";
          $a_order[25] = "IF(ua.flg_num = 'O' OR ua.flg_tirage_limite <> 'O', NULL, ua.nb_tirage)";
          if (!is_int($sort) || $sort < 1 || $sort > count($a_order)) {
              $sort = 9;
          }

          $pret = Bdo_Input::get("cb_pret","N");

          $cadeau = Bdo_Input::get("cb_cadeau","N");
          $eo = Bdo_Input::get("cb_tete","N");
          $dedicace = Bdo_Input::get("cb_dedicace","N");
          $non_lu = Bdo_Input::get("cb_lu","N");
          $num = Bdo_Input::get("cb_num","N");
          $coffret = Bdo_Input::get("cb_coffret","N");

          $grid_sort = Bdo_Input::get("grid_sort", "date_desc");
          $gridOrders = [
              'date_desc' => 'DATE_ACHAT DESC', 'date_asc' => 'DATE_ACHAT ASC',
              'serie_asc' => 'NOM_SERIE ASC, NUM_TOME ASC', 'serie_desc' => 'NOM_SERIE DESC, NUM_TOME ASC',
              'titre_asc' => 'TITRE_TOME ASC', 'titre_desc' => 'TITRE_TOME DESC',
              'etagere_asc' => $a_order[19] . ' ASC', 'etagere_desc' => $a_order[19] . ' DESC',
          ];
          if (!is_string($grid_sort) || !isset($gridOrders[$grid_sort])) {
              $grid_sort = 'date_desc';
          }

          // Pour la vue grille, on utilise des options de tri simplifiées
          if ($view_mode == "grid") {
              $orderby = " ORDER BY " . $gridOrders[$grid_sort];
              $byShelf = str_starts_with($grid_sort, 'etagere_');
          } else {
              $orderby = " ORDER BY " . $a_order[$sort-1] . " " . $order;
              $byShelf = $sort === 20;
          }
          if ($byShelf) {
              $orderby .= ", NOM_SERIE ASC, NUM_TOME ASC, ua.id_edition ASC";
          }

          $limit = " limit ".(($page - 1)*$length).", ".$length;

          $where = " where ua.user_id = ".$user_id ." and flg_achat = 'N' ";

          if ($pret == "O") $where .= " and flg_pret='O' ";
          if ($cadeau == "O") $where .= " and flg_cadeau = 'O' ";
          if ($eo == "O") $where .= " and flg_tete = 'O' ";
          if ($dedicace== "O") $where .= " and flg_dedicace = 'O' ";
          if ($non_lu== "O") $where .= " and FLG_LU <> 'O' ";
          if ($num== "O") $where .= " and FLG_NUM = 'O' ";
          if ($coffret == "O") $where .= " and FLG_TYPE = 1";

          $options = $this->Useralbum->optionsExemplaire($user_id);
          $selected = [];
          foreach ($options as $field => $choices) {
              $key = Bdo_Input::get($field);
              if (is_string($key) && isset($choices[$key])) {
                  $selected[$field] = $key;
              }
          }
          $where .= $this->Useralbum->conditionsExemplaire($selected, $options);

          if ($sel_type <> "Tous") {
              $where .= " and g.ORIGINE = '".Db_Escape_String($sel_type) ."'";
          }
          if($l_search <> "") {
              $searchvalue = Db_Escape_String($l_search);
              $testvalue = explode(":",$searchvalue);
              if ($testvalue[0] == "Auteur") {
                   $searchvalue = $testvalue[1] ;
                   $where .= " and (  sc.pseudo like  '". $searchvalue ."%' OR de.pseudo like  '". $searchvalue ."%'  OR dea.pseudo like  '". $searchvalue ."%' OR sca.pseudo like  '". $searchvalue ."%' OR co.pseudo like  '". $searchvalue ."%'  OR coa.pseudo like  '". $searchvalue ."%' ) ";
             
              } else if ($testvalue[0]  == "Série") {
                  $searchvalue = $testvalue[1] ;
                  $where .= " and (  s.nom like '". $searchvalue ."%' ) ";
                  
              } else {
                $where .= " and ( bd_tome.titre like '%". $searchvalue ."%' OR s.nom like '%". $searchvalue ."%' OR er.nom like  '%". $searchvalue ."%' OR sc.pseudo like  '%". $searchvalue ."%' OR de.pseudo like  '%". $searchvalue ."%'  ) ";
             
              }
               }

          // echo  $this->Useralbum->select()." where ua.user_id = ".$user_id ." and flg_achat = 'N' ".$orderby. $limit;
          $dbs_tome = $this->Useralbum->load("c",$where.$orderby. $limit);

          $nbr = Db_CountRow($this->Useralbum->select().$where);

          $this->view->set_var( array (
              "optionsExemplaire" => $options,
              "filtresExemplaire" => $selected,
              "dbs_tome" => $dbs_tome,
              "page" => $page,
              "length" => $length,
              "nbr" => $nbr,
              "sort" => $sort,
              "order" => $order,
              "pret" => $pret,
              "cadeau" => $cadeau,
              "eo" => $eo,
              "non_lu" => $non_lu,
              "dedicace" => $dedicace,
              "searchvalue" => $l_search,
               "sel_type" => $sel_type,
              "num" => $num,
              "coffret" => $coffret,
              "view_mode" => $view_mode,
              "grid_size" => $grid_size,
              "grid_sort" => $grid_sort
              ));
      }
      else {
          die("Vous devez vous authentifier pour accéder à cette page.");
      }
      
      $this->view->set_var("PAGETITLE","Ma Collection sur Bdovore");
      $this->view->render();
    }



    public function mesAuteurs () {
      if (User::minAccesslevel(2)) {
          $user_id = intval($_SESSION["userConnect"]->user_id);
          $this->loadModel('Useralbum');

          $rawPage = Bdo_Input::getInteger("page", 1);
          $page = max(1, is_scalar($rawPage) ? (int) $rawPage : 1);

          $rawLength = Bdo_Input::getInteger("length", 0);
          $length = is_scalar($rawLength) ? (int) $rawLength : 0;
          if ($length <= 0) {
              if (isset($_COOKIE["l_etageres_auteur"])) {
                  $length = intval($_COOKIE["l_etageres_auteur"]);
              } else {
                  $length = 24;
              }
          }
          $valid_lengths = array(12, 24, 48, 96);
          if (!in_array($length, $valid_lengths, true)) {
              $length = 24;
          }
          setcookie("l_etageres_auteur", $length, time() + 2592000);

          $parabdEnabled = function_exists('parabdMenuVisible') && parabdMenuVisible();
          $validRayons = array("Tous", "BD", "Mangas", "Comics");
          if ($parabdEnabled) {
              $validRayons[] = "Para-BD";
          }

          $rayon = Bdo_Input::get("rayon", "");
          if (!is_string($rayon) || $rayon === "") {
              $legacyOrigin = Bdo_Input::get("origin", "");
              if (is_array($legacyOrigin)) {
                  $filteredOrigin = array_values(array_intersect($validRayons, $legacyOrigin));
                  $rayon = count($filteredOrigin) === 1 ? $filteredOrigin[0] : "Tous";
              } elseif (is_string($legacyOrigin) && $legacyOrigin !== "") {
                  $rayon = $legacyOrigin;
              } else {
                  $rayon = "Tous";
              }
          }
          if (!in_array($rayon, $validRayons, true)) {
              $rayon = "Tous";
          }

          $activeRoles = array("Scénariste", "Dessinateur", "Coloriste");
          if ($parabdEnabled) {
              $activeRoles = array_merge($activeRoles, array("Sculpteur", "Designer", "Peintre", "Artiste"));
          }

          if (Bdo_Input::get("travail_submitted", "") === "1") {
              $rawTravail = array_filter((array) Bdo_Input::get("travail", array()), 'is_string');
              $travail = array_values(array_intersect($activeRoles, $rawTravail));
          } elseif (isset($_GET["travail"])) {
              $rawTravail = Bdo_Input::get("travail", array());
              if (is_array($rawTravail)) {
                  $travail = array_values(array_intersect($activeRoles, array_filter($rawTravail, 'is_string')));
              } elseif (is_string($rawTravail) && in_array($rawTravail, $activeRoles, true)) {
                  $travail = array($rawTravail);
              } else {
                  $travail = array();
              }
          } else {
              $travail = $activeRoles;
          }

          $tri = Bdo_Input::get("tri", "alpha");
          if (!is_string($tri) || !in_array($tri, array("alpha", "works_desc"), true)) {
              $tri = "alpha";
          }

          $rawSearch = Bdo_Input::get("l_search", "");
          $l_search = is_string($rawSearch) ? trim($rawSearch) : "";
          $searchvalue = ($l_search !== "") ? Db_Escape_String($l_search) : "";

          // Récupération des auteurs
          $dbs_auteur = $this->Useralbum->getUserAuteur($user_id, $page, $length, $searchvalue, $rayon, $travail, $tri);
          $stat = $this->Useralbum->getStatistiques($user_id, "auteur", "", $rayon, $travail, $searchvalue);
          $nbr = intval($stat["nbauteurs"] ?? 0);

          $this->view->set_var( array (
              "dbs_auteur" => $dbs_auteur,
              "page" => $page,
              "length" => $length,
              "nbr" => $nbr,
              "searchvalue" => $l_search,
              "rayon" => $rayon,
              "origin" => $rayon,
              "travail" => $travail,
              "activeRoles" => $activeRoles,
              "tri" => $tri,
              "parabdEnabled" => $parabdEnabled
              ));
      }
      else {
          die("Vous devez vous authentifier pour accéder à cette page.");
      }

      $this->view->set_var("PAGETITLE","Mes Auteurs sur Bdovore");
      $this->view->render();
    }

    public function rangerSerie() {
        $this->view->layout = 'ajax';
        $userId = (int)($_SESSION['userConnect']->user_id ?? 0);
        $token = Bdo_Input::post('csrf_token');
        $expected = $_SESSION['rangement_csrf'][$userId] ?? '';
        // L'app mobile n'a pas de session web. Son Bearer, déjà vérifié par User::autoLogin(), vaut
        // jeton CSRF : un autre site ne peut pas faire envoyer cet en-tête au navigateur du membre.
        $authorized = is_string(AccountSecurity::bearer($_SERVER))
            || ($expected !== '' && is_string($token) && hash_equals($expected, $token));
        $response = ['error' => 'Session expirée. Rechargez la page.'];
        if (User::minAccesslevel(2) && $userId > 0 && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $authorized) {
            try {
                $serie = Bdo_Input::post('id_serie');
                $shelf = Bdo_Input::post('etagere');
                if (!is_string($serie) || !ctype_digit($serie) || !is_string($shelf)) {
                    throw new InvalidArgumentException('Série ou étagère incorrecte.');
                }
                $this->loadModel('Useralbum');
                $changed = $this->Useralbum->rangerSerie($userId, (int)$serie, $shelf);
                if ($changed) {
                    $last = $this->majLastUpdate($userId);
                } elseif (!$this->Useralbum->rangementSeries($userId, [(int)$serie])) {
                    throw new InvalidArgumentException('Aucun exemplaire physique en collection pour cette série.');
                } else {
                    // Rien n'a changé : la date courante est lue, sans être modifiée.
                    $last = $this->previousLastUpdate = $this->lastUpdate($userId);
                }
                // Dates de synchronisation, toujours présentes : sans elles, l'app efface les siennes.
                $dates = Bdo_Input::request('api_version', 1) == 2
                    ? ['timestamp' => $last, 'previous_timestamp' => $this->previousLastUpdate] : [];
                $response = ['changed' => $changed, 'error' => ''] + $dates;
            } catch (InvalidArgumentException $e) {
                $response = ['error' => $e->getMessage()];
            } catch (RuntimeException $e) {
                $response = ['error' => 'Rangement impossible. Veuillez réessayer.'];
            }
        }
        $this->view->set_var('json', json_encode($response));
        $this->view->render();
    }

    public function mesSeries () {
      if (User::minAccesslevel(2)) {
          $user_id = intval($_SESSION["userConnect"]->user_id);
          $this->loadModel('Useralbum');
          $this->loadModel("Users_exclusions");

          // variable d'action pour l'annulation de la suppression de série à compléter
          $action = Bdo_Input::get("action","none"); 
          if ($action == "raz") {
              $idSerieExclu = Bdo_Input::getInteger("idSerieExclu",0);
              $this->Users_exclusions->delSerieExclude($user_id,$idSerieExclu);
          }

          // Filtres
          $flg_incomplete = Bdo_Input::getInteger("flg_incomplete",0); // On filtre sur les séries incomplètes ?
          $flg_achat = Bdo_Input::getInteger("flg_achat",0);           // On considère les futurs achats comme achetés (pour considérer une série comme complète) ? 
          $sel_status = Bdo_Input::get("sel_status","Tous");        // Filtre par statut d'avancement
          $auteur = Bdo_Input::get("auteur","");
          if ($auteur <> "") {
            $this->loadModel("Auteur");
            
          }
          $pseudo = Bdo_Input::get("pseudo", "");

          // Tri des séries (liste blanche). Défaut : titre_asc, l'ordre alphabétique
          // nettoyé (clé TRI + nom sans article initial). Persisté par cookie comme
          // les autres options de la page (l_etageres_serie) : le paramètre GET prime,
          // sinon on relit le cookie.
          if (isset($_GET["tri"])) {
              $tri = Bdo_Input::get("tri", "");
          } elseif (isset($_COOKIE["tri_etageres_serie"])) {
              $tri = $_COOKIE["tri_etageres_serie"];
          } else {
              $tri = "titre_asc";
          }
          if (!in_array($tri, Useralbum::TRIS_SERIE)) {
              $tri = "titre_asc";
          }
          setcookie("tri_etageres_serie",$tri,time()+2592000);

          // Récupération des séries comprenant des albums à compléter
          $listSerie = $this->Users_exclusions->getListSerieToComplete($user_id,!$flg_achat);
          $ll = count($listSerie);
          // Pour simplifier les traitements plus loin, on mets le résultat dans un tableau d'ID_SERIE
          $incomplets = array();
          for ($i = 0; $i < $ll; $i++) $incomplets[] = $listSerie[$i]->ID_SERIE;

          // Résupération des séries avec des exclusions
          $listExclu = $this->Users_exclusions->getListSerieExcluSource($user_id);

          $page = Bdo_Input::getInteger("page",1);
          $length = Bdo_Input::getInteger("length",0);
          $sel_type = Bdo_Input::get("sel_type","Tous");

          //TODO mettre une longueur max. pour la recherche ?
          if (!$length) {
              if (isset($_COOKIE["l_etageres_serie"]) ) {
                  // récupére la valeur dans un coockie
                  $length = $_COOKIE["l_etageres_serie"];
              } else {
                  $length = 12;
              }
          }
          setcookie("l_etageres_serie",$length,time()+2592000);

          $l_search = Bdo_Input::get("l_search","" );

          if ($sel_type <> "Tous") {
            $origin = Db_Escape_String($sel_type);
          } else {
              $origin = "";
          }

          if($l_search <> "") {
              $searchvalue = Db_Escape_String($l_search);
          } else {
              $searchvalue = "";
          }

          // Récupération des séries avec filtre sur les incomplètes ou non
          $dbs_serie = $flg_incomplete ? $this->Useralbum->getUserSerie($user_id, $page, $length,$searchvalue,$origin,$auteur,implode(',',$incomplets),"",0, $sel_status, $tri)
                                       : $this->Useralbum->getUserSerie($user_id, $page, $length,$searchvalue,$origin,$auteur,"","",0, $sel_status, $tri);
          $stat = $this->Useralbum->getStatistiques($user_id,"album",$auteur,$origin,"",$searchvalue);
          $nbr = $stat["nbseries"];

          $_SESSION['rangement_csrf'][$user_id] ??= bin2hex(random_bytes(32));
          $this->view->set_var( array (
              "rangement_csrf" => $_SESSION['rangement_csrf'][$user_id],
              "rangements" => $this->Useralbum->rangementSeries($user_id, array_keys($dbs_serie)),
              "dbs_serie" => $dbs_serie,
              "incomplets" => $incomplets,
              "listExclu" => $listExclu,
              "page" => $page,
              "length" => $length,
              "nbr" => $nbr,
              "searchvalue" => $l_search,
              "sel_type" => $sel_type,
              "flg_incomplete" => $flg_incomplete,
              "flg_achat" => $flg_achat,
              "sel_status" => $sel_status,
              "auteur" => $auteur,
              "pseudo" => $pseudo,
              "tri" => $tri
              ));
      }
      else {
          die("Vous devez vous authentifier pour accéder à cette page.");
      }

      $this->view->set_var("PAGETITLE","Mes Séries sur Bdovore");
      $this->view->render();
    }

    public function futursAchats () {
      if (User::minAccesslevel(2)) {
          $user_id = intval($_SESSION["userConnect"]->user_id);
          $this->loadModel('Useralbum');

          $rawPage = Bdo_Input::getInteger("page", 1);
          $page = max(1, is_scalar($rawPage) ? (int) $rawPage : 1);
          $rawLength = Bdo_Input::getInteger("length", 0);
          $length = is_scalar($rawLength) ? (int) $rawLength : 0;
          $rawSearch = Bdo_Input::get("l_search", "");
          $l_search = is_string($rawSearch) ? $rawSearch : "";

          $rawSelType = Bdo_Input::get("sel_type", "Tous");
          $sel_type = is_string($rawSelType) ? $rawSelType : "Tous";
          if (!in_array($sel_type, array("Tous", "BD", "Mangas", "Comics"), true)) {
              $sel_type = "Tous";
          }

          $rawViewMode = Bdo_Input::get("view", "");
          $view_mode = is_string($rawViewMode) ? $rawViewMode : "";
          if ($view_mode === "" && isset($_COOKIE["view_mode"]) && is_string($_COOKIE["view_mode"])) {
              $view_mode = $_COOKIE["view_mode"];
          }
          if (!in_array($view_mode, array("table", "grid"), true)) {
              $view_mode = "table";
          }
          setcookie("view_mode", $view_mode, time() + 2592000, "/");

          $rawGridSize = Bdo_Input::get("grid_size", "");
          $grid_size = is_string($rawGridSize) ? $rawGridSize : "";
          if ($grid_size === "" && isset($_COOKIE["grid_size"]) && is_string($_COOKIE["grid_size"])) {
              $grid_size = $_COOKIE["grid_size"];
          }
          if (!in_array($grid_size, array("small", "medium", "large"), true)) {
              $grid_size = "medium";
          }

          if ($length <= 0) {
              if (isset($_COOKIE["l_etageres_achat"])) {
                  $length = intval($_COOKIE["l_etageres_achat"]);
              } else {
                  $length = 24;
              }
          }
          $valid_lengths = array(12, 24, 48, 96);
          if (!in_array($length, $valid_lengths, true)) {
              $length = 24;
          }
          setcookie("l_etageres_achat", $length, time() + 2592000);

          $rawOrder = Bdo_Input::get("order", "DESC");
          $order = (is_string($rawOrder) && strcmp($rawOrder, "ASC") === 0) ? "ASC" : "DESC";

          // tableau pour gérer les order by
          $a_order[0]= "IMG_COUV";
          $a_order[1]= "TITRE_TOME $order, NUM_TOME";
          $a_order[2]= "NOM_SERIE $order, NUM_TOME";
          $a_order[3]= "NOM_EDITION";
          $a_order[4]= "NOM_COLLECTION";
          $a_order[5]= "scpseudo";
          $a_order[6]= "depseudo";
          $a_order[7]= "DATE_AJOUT";
          $a_order[8]= "DTE_PARUTION";

          // variable $sort donne la colonne pour le tri
          // on s'assure que la variable est dans le bon intervale de valeur
          $rawSort = Bdo_Input::getInteger("sort", 9);
          $sort = is_scalar($rawSort) ? (int) $rawSort : 9;
          $sort = max(min($sort, 9), 1);

          $grid_sort = Bdo_Input::get("grid_sort", "parution_desc");
          $gridOrders = array(
              'parution_desc' => 'DTE_PARUTION DESC, NOM_SERIE ASC, NUM_TOME ASC',
              'parution_asc' => 'DTE_PARUTION ASC, NOM_SERIE ASC, NUM_TOME ASC',
              'date_desc' => 'DATE_AJOUT DESC',
              'date_asc' => 'DATE_AJOUT ASC',
              'serie_asc' => 'NOM_SERIE ASC, NUM_TOME ASC',
              'serie_desc' => 'NOM_SERIE DESC, NUM_TOME ASC',
              'titre_asc' => 'TITRE_TOME ASC',
              'titre_desc' => 'TITRE_TOME DESC',
          );
          if (!is_string($grid_sort) || !isset($gridOrders[$grid_sort])) {
              $grid_sort = 'parution_desc';
          }

          $limit = " limit ".(($page - 1)*$length).", ".$length;
          $orderby = $view_mode === "grid"
              ? " order by " . $gridOrders[$grid_sort]
              : " order by ".$a_order[$sort-1]." ".$order;

          $where = " where ua.user_id = ".$user_id ." and flg_achat = 'O' ";

          if ($sel_type !== "Tous") {
              $where .= " AND g.ORIGINE = '" . Db_Escape_String($sel_type) . "'";
          }

          if($l_search <> "") {
              $searchvalue = Db_Escape_String($l_search);
              $where .= " and ( bd_tome.titre like '%". $searchvalue ."%' OR s.nom like '%". $searchvalue ."%' OR er.nom like  '%". $searchvalue ."%' OR sc.pseudo like  '%". $searchvalue ."%' OR de.pseudo like  '%". $searchvalue ."%'  ) ";
          }
          $dbs_tome = $this->Useralbum->load("c",$where.$orderby. $limit);

          $nbr = Db_CountRow($this->Useralbum->select().$where);

          $this->view->set_var( array (
              "dbs_tome" => $dbs_tome,
              "page" => $page,
              "length" => $length,
              "nbr" => $nbr,
              "sort" => $sort,
              "order" => $order,
              "searchvalue" => $l_search,
              "view_mode" => $view_mode,
              "grid_size" => $grid_size,
              "grid_sort" => $grid_sort,
              "sel_type" => $sel_type
              ));
      }
      else {
          die("Vous devez vous authentifier pour accéder à cette page.");
      }

      $this->view->set_var("PAGETITLE","Mes Futurs Achats");
      $this->view->render();
    }

    public function deleteAlbum() {
        if (!$this->modificationAutorisee()) return;
        /*
         * fonction pour supprimer un album de sa collection
         * s'execute en mode ajax
         *
         */
        $this->view->layout = "ajax";
        $rawApiVersion = Bdo_Input::requestInteger("api_version", 1);
        $apiversion = is_scalar($rawApiVersion) ? (int) $rawApiVersion : 1;

        if (!User::minAccesslevel(2) || empty($_SESSION["userConnect"]->user_id)) {
            http_response_code(401);
            $errorMsg = "Authentification requise.";
            $this->view->set_var('json', json_encode($apiversion >= 2
                ? array("error" => $errorMsg, "timestamp" => null, "previous_timestamp" => null)
                : array("error" => $errorMsg)));
            $this->view->render();
            return;
        }

        $user_id = intval($_SESSION["userConnect"]->user_id);
        $rawEdition = Bdo_Input::requestInteger("id_edition", 0);
        $id_edition = is_scalar($rawEdition) ? (int) $rawEdition : 0;

        if ($id_edition <= 0) {
            $errorMsg = "Édition invalide.";
            $this->view->set_var('json', json_encode($apiversion >= 2
                ? array("error" => $errorMsg, "timestamp" => null, "previous_timestamp" => null)
                : array("error" => $errorMsg)));
            $this->view->render();
            return;
        }

        $this->loadModel("Useralbum");
        $this->Useralbum->error = '';
        $this->Useralbum->set_dataPaste(array(
            "id_edition" => $id_edition,
            "user_id" => $user_id
        ));
        $deleted = $this->Useralbum->delete();

        $rawError = $this->Useralbum->error ?? '';
        if (is_array($rawError)) {
            $errorMsg = $rawError['MSG'] ?? implode(' ', array_filter(array_map('strval', $rawError)));
        } else {
            $errorMsg = (string) $rawError;
        }

        $last = null;
        if ($deleted !== false && $errorMsg === '') {
            $last = $this->majLastUpdate($user_id);
        }

        if ($apiversion >= 2) {
            $this->view->set_var('json', json_encode(array(
                "error" => $errorMsg,
                "timestamp" => $last,
                "previous_timestamp" => $this->previousLastUpdate
            )));
        } else {
            $this->view->set_var('json', json_encode($rawError));
        }
        $this->view->render();
    }

    public function monActu() {
        /*
         * Onglet mon actualité
         */
        if (User::minAccesslevel(2)) {
            $user_id = intval($_SESSION["userConnect"]->user_id);
            $this->loadModel("Tome");
            $this->loadModel("Users_list_aut");

            $rawMode = Bdo_Input::getInteger("mode", 1);
            $mode = is_scalar($rawMode) ? (int) $rawMode : 1;
            if (!in_array($mode, array(1, 2, 3), true)) {
                $mode = 1;
            }

            $validNbMois = array(-1, 0, 1, 3, 6, 12);
            if (isset($_GET["nb_mois"])) {
                $rawNbMois = Bdo_Input::getInteger("nb_mois", 0);
                $nb_moisVal = is_scalar($rawNbMois) ? (int) $rawNbMois : 0;
                $nb_mois = in_array($nb_moisVal, $validNbMois, true) ? $nb_moisVal : 0;
                if (!headers_sent()) {
                    setcookie("monactu_nb_mois", (string) $nb_mois, time() + 2592000, "/");
                }
            } elseif (isset($_COOKIE["monactu_nb_mois"]) && is_scalar($_COOKIE["monactu_nb_mois"])) {
                $rawNbMois = intval($_COOKIE["monactu_nb_mois"]);
                $nb_mois = in_array($rawNbMois, $validNbMois, true) ? $rawNbMois : 0;
            } elseif (isset($_COOKIE["actu_nb_mois"]) && is_scalar($_COOKIE["actu_nb_mois"])) {
                $rawNbMois = intval($_COOKIE["actu_nb_mois"]);
                $nb_mois = in_array($rawNbMois, $validNbMois, true) ? $rawNbMois : 0;
            } else {
                $nb_mois = 0;
            }

            $rawPage = Bdo_Input::getInteger("page", 1);
            $page = max(1, is_scalar($rawPage) ? (int) $rawPage : 1);
            $perPage = 24;

            $dbs_tome = $this->Tome->getUserActualite($mode, $nb_mois, $page, $perPage, 1);
            $rows = is_array($dbs_tome->a_dataQuery ?? null) ? $dbs_tome->a_dataQuery : array();
            $has_next = count($rows) > $perPage;
            $dbs_tome->a_dataQuery = array_slice($rows, 0, $perPage);

            $nb_auteurs_favoris = $this->Users_list_aut->countForUser($user_id);

            $this->view->set_var(array(
                "dbs_tome" => $dbs_tome,
                "page" => $page,
                "per_page" => $perPage,
                "has_next" => $has_next,
                "nb_mois" => $nb_mois,
                "mode" => $mode,
                "nb_auteurs_favoris" => $nb_auteurs_favoris,
            ));
            $this->view->set_var("PAGETITLE","Mon actualité BD");
            $this->view->render();
        }
        else {
            die("Vous devez vous authentifier pour accéder à cette page.");
        }
    }

    public function excludeSerie() {
        if (!$this->modificationAutorisee()) return;
      if (! empty($_SESSION['userConnect']->user_id)) {
        $user_id = intval($_SESSION['userConnect']->user_id);
        $id_serie = Bdo_Input::getInteger("id_serie",0);
        
        $this->loadModel("Users_exclusions");

        if ($id_serie <> 0) {
          $this->Users_exclusions->addSerieExclude($user_id,$id_serie);
          $this->view->set_var('json', json_encode($this->Users_exclusions->error));
        } else {
          $this->view->set_var('json', json_encode(array('CODE'=> 'ERR_SERIE', 'MSG' => "Id serie nécessaire")));
        }
     }
     $this->view->layout = "ajax";
     $this->view->render();
    }

    public function includeSerie() {
        if (!$this->modificationAutorisee()) return;
      if (! empty($_SESSION['userConnect']->user_id)) {
        $user_id = intval($_SESSION['userConnect']->user_id);
        $id_serie = Bdo_Input::getInteger("id_serie",0);
        
        $this->loadModel("Users_exclusions");

        if ($id_serie <> 0) {
          $this->Users_exclusions->delSerieExclude($user_id,$id_serie);
          
          $this->view->set_var('json', json_encode($this->Users_exclusions->error));
        } else {
          $this->view->set_var('json', json_encode(array('CODE'=> 'ERR_SERIE', 'MSG' => "Id serie nécessaire")));
        }
      }
      $this->view->layout = "ajax";
      $this->view->render();
    }

    public function excludeAlbum() {
        if (!$this->modificationAutorisee()) return;
      if (! empty($_SESSION['userConnect']->user_id)) {
        $user_id = intval($_SESSION['userConnect']->user_id);
        $id_serie = Bdo_Input::getInteger("id_serie",0);
        $id_tome = Bdo_Input::getInteger("id_tome",0);
        
        $this->loadModel("Users_exclusions");

        if ($id_serie <> 0 and $id_tome <> 0) {
          $this->Users_exclusions->addAlbumExclude($user_id,$id_serie,$id_tome);
          $this->view->set_var('json', json_encode($this->Users_exclusions->error));
        } else {
          $this->view->set_var('json', json_encode(array('CODE'=> 'ERR_SERIE', 'MSG' => "Id serie et tome nécessaires")));
        }
     }
     $this->view->layout = "ajax";
     $this->view->render();
    }

    public function includeAlbum() {
        if (!$this->modificationAutorisee()) return;
      if (! empty($_SESSION['userConnect']->user_id)) {
        $user_id = intval($_SESSION['userConnect']->user_id);
        $id_serie = Bdo_Input::getInteger("id_serie",0);
        $id_tome = Bdo_Input::getInteger("id_tome",0);
        
        $this->loadModel("Users_exclusions");

        if ($id_serie <> 0 and $id_tome <> 0) {
          $this->Users_exclusions->delAlbumExclude($user_id,$id_serie,$id_tome);
          $this->view->set_var('json', json_encode($this->Users_exclusions->error));
        } else {
          $this->view->set_var('json', json_encode(array('CODE'=> 'ERR_SERIE', 'MSG' => "Id serie et tome nécessaires")));
        }
     }
     $this->view->layout = "ajax";
     $this->view->render();
    }

    /** Actions de la page "Séries à compléter", envoyées en POST. */
    private function modifierExclusions ($user_id, $action) {
        $rawPostSerie = Bdo_Input::postInteger("lstSerie", 0);
        $id_serie = is_scalar($rawPostSerie) ? (int) $rawPostSerie : 0;
        if ($action === "exclude") {
            $this->Users_exclusions->addSerieExclude($user_id, $id_serie);
        } elseif ($action === "raz") {
            $rawPostExclu = Bdo_Input::postInteger("idSerieExclu", 0);
            $idExclu = is_scalar($rawPostExclu) ? (int) $rawPostExclu : 0;
            $this->Users_exclusions->delSerieExclude($user_id, $idExclu);
        } elseif ($action === "exclude_tome") {
            foreach ((array) Bdo_Input::post("sel_tome", array()) as $id_tome) {
                if (is_scalar($id_tome)) {
                    $this->Users_exclusions->addAlbumExclude($user_id, $id_serie, intval($id_tome));
                }
            }
        }
    }

    public function serieComplete () {
        /*
         * Séries à compléter !
         *
         */
        if (User::minAccesslevel(2)) {
             $user_id = intval($_SESSION["userConnect"]->user_id);
             $rawSerie = Bdo_Input::getInteger("lstSerie", 0);
             $id_serie = is_scalar($rawSerie) ? (int) $rawSerie : 0;
             if ($id_serie <= 0) {
                 $rawAltSerie = Bdo_Input::getInteger("id_serie", 0);
                 $id_serie = is_scalar($rawAltSerie) ? (int) $rawAltSerie : 0;
             }
             $rawAction = Bdo_Input::post("action", "none");
             $action = is_string($rawAction) ? $rawAction : "none";

             if (isset($_GET["hide_wishlist"])) {
                 $rawHideWishlist = Bdo_Input::getInteger("hide_wishlist", 0);
                 $hideWishlist = is_scalar($rawHideWishlist) && (int) $rawHideWishlist === 1;
             } elseif (isset($_GET["flg_achat"])) {
                 $rawFlgAchat = Bdo_Input::getInteger("flg_achat", 0);
                 $hideWishlist = !is_scalar($rawFlgAchat) || (int) $rawFlgAchat !== 1;
             } else {
                 $hideWishlist = false;
             }

             $this->loadModel("Tome");
             $this->loadModel("Users_exclusions");

             if ($action !== "none") {
                 if ($this->formulaireValide()) {
                     $this->modifierExclusions($user_id, $action);
                     // Recharger la page ne doit pas renvoyer le formulaire.
                     $rawPostSerie = Bdo_Input::postInteger("lstSerie", 0);
                     $postSerieId = is_scalar($rawPostSerie) ? (int) $rawPostSerie : 0;
                     $retour = $action === "exclude_tome" ? "?lstSerie=" . $postSerieId : "";
                     header('Location: ' . BDO_URL . 'macollection/seriecomplete' . $retour, true, 303);
                     return;
                 }
                 http_response_code(403);
                 $this->view->set_var("erreur", "Session expirée. Aucune modification n'a été enregistrée : recommencez.");
             }

             $listSerie = $this->Users_exclusions->getListSerieToComplete($user_id, !$hideWishlist);
             if (!is_array($listSerie)) {
                 $listSerie = array();
             }

             $listExclu = $this->Users_exclusions->getListSerieExclu($user_id);
             if (!is_array($listExclu)) {
                 $listExclu = array();
             }

             $checkserie = false;
             if (count($listSerie) > 0) {
                 if ($id_serie === 0) {
                     $id_serie = intval($listSerie[0]->ID_SERIE);
                     $checkserie = true;
                 } else {
                     foreach ($listSerie as $serie) {
                         if ($id_serie == $serie->ID_SERIE) {
                             $checkserie = true;
                             break;
                         }
                     }
                 }
                 if (!$checkserie) {
                     $id_serie = intval($listSerie[0]->ID_SERIE);
                 }
                 $dbs_tome = $this->Tome->getListAlbumToComplete($user_id, $id_serie, $hideWishlist);
             } else {
                 $id_serie = 0;
                 $dbs_tome = (object) array("a_dataQuery" => array());
             }

             $rawTab = Bdo_Input::get("tab", "series");
             $activeTab = ($rawTab === "all") ? "all" : "series";

             $rawRayon = Bdo_Input::get("rayon", "Tous");
             $initialRayon = in_array($rawRayon, array("Tous", "BD", "Mangas", "Comics"), true) ? $rawRayon : "Tous";

             $rawSearch = Bdo_Input::get("q", "");
             if (!is_string($rawSearch) || $rawSearch === "") {
                 $rawSearch = Bdo_Input::get("term", "");
             }
             $initialSearch = is_string($rawSearch) ? trim($rawSearch) : "";

             $this->view->set_var(array(
                 "listSerie" => $listSerie,
                 "id_serie" => $id_serie,
                 "dbs_tome" => $dbs_tome,
                 "listExclu" => $listExclu,
                 "flg_achat" => $hideWishlist ? 1 : 0,
                 "hide_wishlist" => $hideWishlist ? 1 : 0,
                 "active_tab" => $activeTab,
                 "initial_rayon" => $initialRayon,
                 "initial_search" => $initialSearch,
             ));

             $this->view->set_var("PAGETITLE","Séries à compléter");
             $this->view->render();
        }
        else {
            die("Vous devez vous authentifier pour accéder à cette page.");
        }
    }

    public function Addition() {
        /*
         * L'addition : reprise quasi tel quel du code de Latruffe...
         * Un peu compliqué à refaire en 5 mn !
         */
        // Variables générales

        if (User::minAccesslevel(2)) {

            $user_id = intval($_SESSION["userConnect"]->user_id);
            $anneeValue = Bdo_Input::get("annee", '');
            $moisValue = Bdo_Input::get("mois", '');
            $infoValue = Bdo_Input::get("info", '');
            $annee = is_scalar($anneeValue) && $anneeValue !== '' ? intval($anneeValue) : 0;
            $mois = is_scalar($moisValue) && $moisValue !== '' ? intval($moisValue) : 0;
            $info = $infoValue === '' ? 1 : (is_scalar($infoValue) ? intval($infoValue) : 1);

            if ($annee <= 0) {
                $annee = intval(date("Y"));
            }
            if ($mois < 1 || $mois > 12) {
                $mois = intval(date("n"));
            }
            if (!in_array($info, array(0, 1), true)) {
                $info = 1;
            }


            // Valeurs d'option
            //$tb_mois=array("Janvier","Février","Mars","Avril","Mai","Juin","Juillet","Août","Septembre","Octobre","Novembre","Décembre");
            //for ($i=0; $i<12; $i++)
            //{
            //        $opt_mois[$i][0] = $i+1;
            //        $opt_mois[$i][1] = $tb_mois[$i];
            //}

            // initialise les compteurs
            $count = 0;

            // Récupère les valeurs par défaut
            $this->loadModel("User");
            $this->User->load("c"," WHERE user_id = ".$user_id);

            $defval[0] = $this->User->VAL_ALB;
            $defval[1] = $this->User->VAL_INT;
            $defval[2] = $this->User->VAL_COF;
           
            $defcoffret = $this->User->VAL_COF_TYPE;

            // Récupère la collection
            $this->loadModel("Useralbum");
            $dbs_album = $this->Useralbum->load("c"," WHERE flg_achat = 'N' and ua.user_id = ".$user_id . " ORDER BY IFNULL(ua.date_achat, ua.date_ajout) DESC");


            $a_album = array();
            $tot_prix = array( 0 => 0,
                               1 => 0,
                                2 => 0 );
            $tot_count = array(0 => 0,
                               1 => 0,
                                2 => 0 );
            $prixretenu = array();
            $depense = array();
            $nbalbums = array();
            $achats = array();
            $cadeaux = array();
            $years = array();
            $depenseMois = array();
            $achatsMois = array();
            $cadeauxMois = array();
            foreach ($dbs_album->a_dataQuery as $album)
            {
                /*
                 * On parcours la liste des albums de la colleciton pour faire l'addition
                 * Probablement jouable en une requête SQL mais pas si évident : il faut tenir compte des règles de valorisation
                 *
                 */
                    if ($album->FLG_INT_TOME == 'O') {
                        $type = 1;
                        
                    }
                    else
                    { $type = 0;}

                    if ($album->FLG_TYPE_TOME == 1) {$type = 2;}

                    // Vérifie si l'album est coté par l'utilisateur
                    if (($album->cote != '') & (($album->FLG_TYPE_TOME == 0) | ($defcoffret == 1)))
                    {
                            $tot_prix[$type] += $album->cote;
                            $tot_count[$type]++;
                            $prix_retenu = $album->cote;
                    }
                    // Verifie si l'album est noté par bdovore
                    elseif (($album->PRIX_BDNET != '') & ($album->FLG_TYPE_TOME == 0 | ($defcoffret == 1)))
                    {
                            $tot_prix[$type] += $album->PRIX_BDNET;
                            $tot_count[$type]++;
                            $prix_retenu = $album->PRIX_BDNET;
                    }
                    // Non valorisé
                    elseif (($album->FLG_TYPE_TOME == 0) | ($defcoffret == 1))
                    {
                            if ($defval[$type] == '')
                            {
                                    $tot_count[$type]++;
                                    $prix_retenu = 0;
                            }else{
                                    $tot_prix[$type] += $defval[$type];
                                    $tot_count[$type]++;
                                    $prix_retenu = $defval[$type];
                            }
                    }
                    // Coffret valorisé album par album
                    elseif (($album->FLG_TYPE_TOME == 1) & ($defcoffret == 0))
                    {
                            $tot_prix[$type] += $defval[2];
                            $tot_count[$type]++;
                            $prix_retenu = $defval[2];
                    }

                    $year = intval($album->annee_achat);
                    $month = intval($album->mois_achat);
                    if (isset($depense[$year])) {
                        $depense[$year] += $prix_retenu;
                    } else {
                        $depense[$year] = $prix_retenu;
                    }

                    if (isset($nbalbums[$year])) {
                        $nbalbums[$year]++;
                    } else {
                         $nbalbums[$year] =  1;
                    }

                    if ($year > 0) {
                        $years[$year] = true;
                        if (!isset($achats[$year])) {
                            $achats[$year] = 0;
                            $cadeaux[$year] = 0;
                        }
                        if ($album->FLG_CADEAU === 'O') {
                            $cadeaux[$year]++;
                        } else {
                            $achats[$year]++;
                        }

                        if ($year === $annee && $month >= 1 && $month <= 12) {
                            if (!isset($depenseMois[$month])) {
                                $depenseMois[$month] = 0;
                                $achatsMois[$month] = 0;
                                $cadeauxMois[$month] = 0;
                            }
                            $depenseMois[$month] += $prix_retenu;
                            if ($album->FLG_CADEAU === 'O') {
                                $cadeauxMois[$month]++;
                            } else {
                                $achatsMois[$month]++;
                            }
                        }
                    }

                    if ($year === $annee && $month === $mois)
                    {
                            $a_album [] = $album;
                            $prixretenu[$count] = $prix_retenu;
                            $count++;
                    }
            }

            $chartAnnees = array();
            if ($years) {
                $minYear = min(array_keys($years));
                $maxYear = max(array_keys($years));
                for ($year = $minYear; $year <= $maxYear; $year++) {
                    $chartAnnees[] = array(
                        'label' => (string) $year,
                        'cost' => round(floatval($depense[$year] ?? 0), 2),
                        'purchases' => intval($achats[$year] ?? 0),
                        'gifts' => intval($cadeaux[$year] ?? 0)
                    );
                }
            }
            $monthLabels = array('Jan', 'Fév', 'Mar', 'Avr', 'Mai', 'Juin', 'Juil', 'Août', 'Sep', 'Oct', 'Nov', 'Déc');
            $chartMois = array();
            foreach ($monthLabels as $index => $label) {
                $month = $index + 1;
                $chartMois[] = array(
                    'label' => $label,
                    'cost' => round(floatval($depenseMois[$month] ?? 0), 2),
                    'purchases' => intval($achatsMois[$month] ?? 0),
                    'gifts' => intval($cadeauxMois[$month] ?? 0)
                );
            }

            $this->view->set_var(array(
                "a_depense" => $depense,
                "a_nbalbum" => $nbalbums,
                "a_album" => $a_album,
                "info" => $info,
                "annee" => $annee,
                "mois" => $mois,
                "prixretenu" => $prixretenu,
                "chartAnnees" => $chartAnnees,
                "chartMois" => $chartMois,
                "PAGETITLE" => "L'addition"
            ));

            // on remplit le block detail par annee
        }
        else {
            $this->view->addAlertPage("Vous devez vous authentifier pour accéder à cette page !");
            $this->view->addPhtmlFile('alert', 'BODY');
        }

        $this->view->render();
    }

    public function Detailvalorisation() {
        /*
         * Affiche le détail de la valorisation et les options
         * Pour le moment, on ne reprend pas la saisies des cout par album... à refaire plus tard
         */
        if (User::minAccesslevel(2)) {
            /*
             * On commence par mettre à jour les valeurs dans User si nécessaire
             */
            $user_id = intval($_SESSION["userConnect"]->user_id);
            $user = new User($user_id);
            $user->load();
            if (Bdo_Input::get("action","") == "Recalculer") {
                $txtPrixAlbum = Bdo_Input::get("txtPrixAlbum","12");
                $txtPrixIntegrale = Bdo_Input::get("txtPrixIntegrale","30");
                $txtPrixCoffret = Bdo_Input::get("txtPrixCoffret","5.0");
                $lstCoffret = Bdo_Input::get("lstCoffret",0);


                // on met à jour le user

                $user->set_dataPaste(array(
                    "VAL_ALB" => floatval($txtPrixAlbum),
                    "VAL_INT" => floatval($txtPrixIntegrale) ,
                    "VAL_COF" => floatval($txtPrixCoffret),
                    "VAL_COF_TYPE" => intval($lstCoffret)
                ));

                $user->update();
            }

            $txtPrixAlbum = $user->VAL_ALB;
            $txtPrixIntegrale = $user->VAL_INT;
            $txtPrixCoffret = $user->VAL_COF;
            $lstCoffret = $user->VAL_COF_TYPE;

            $this->loadModel("Useralbum");

            $o_val = $this->Useralbum->getValorisation($user_id);

            $this->view->set_var(array(
                "o_val" => $o_val,
                "lstCoffret" => $lstCoffret,
                "txtPrixAlbum" => $txtPrixAlbum,
                "txtPrixIntegrale" => $txtPrixIntegrale,
                "txtPrixCoffret" => $txtPrixCoffret
            ));
        }
        else {
             $this->view->addAlertPage("Vous devez vous authentifier pour accéder à cette page !");

            $this->view->addPhtmlFile('alert', 'BODY');
        }
        $this->view->set_var("PAGETITLE","Détail de la valorisation");
        $this->view->layout = "iframe";
        $this->view->render();
    }

    public function Proposition () {
        if (User::minAccesslevel(2)) {
            $this->loadModel("User_album_prop");

            $user_id = intval($_SESSION["userConnect"]->user_id);

            // Tableau pour les choix d'options

            $opt_source[0][0] = 0;
            $opt_source[0][1] = 'Albums';
            $opt_source[1][0] = 1;
            $opt_source[1][1] = 'Editions';
            $opt_source[2][0] = 2;
            $opt_source[2][1] = 'Corrections';

            $opt_filtre[0][0] = -1;
            $opt_filtre[0][1] = 'Tous';
            $opt_filtre[1][0] = 0;
            $opt_filtre[1][1] = 'En attente';
            $opt_filtre[2][0] = 1;
            $opt_filtre[2][1] = 'Valid&eacute';
            $opt_filtre[3][0] = 99;
            $opt_filtre[3][1] = 'Refus&eacute;';
            $opt_filtre[4][0] = 98;
            $opt_filtre[4][1] = 'Effac&eacute; par l\'utilisateur';

            $act = Bdo_Input::get("act","");
            $propid = Bdo_Input::getInteger("propid",0);

            $lstSource = Bdo_Input::get("lstSource",0);
            $lstFiltre= Bdo_Input::get("lstFiltre",0);

            if ($lstSource == 2){
                $criteria = "CORRECTION";
                $choix_source = 2;
            }else if ($lstSource == 1){
                $criteria = "EDITION";
                $choix_source = 1;
            }else{
                $criteria = "AJOUT";
                $choix_source = 0;
            }

            if ($act == "suppr") {
                // annulation de la proposition courante : on passe le statut à 98
                if ($lstSource == 1) {
                    $this->loadModel("Edition");
                    $this->Edition->set_dataPaste(array("ID_EDITION" => $propid));
                    $this->Edition->load();
                     if ($this->Edition->USER_ID == $user_id ) {
                        $this->Edition->set_dataPaste(array("PROP_STATUS"=>98));
                        $this->Edition->update();
                    }
                    else {
                        die("Vous ne pouvez pas supprimer une proposition d'un autre utilisateur !");
                    }
                }
                else {
                    $this->User_album_prop->set_dataPaste(array("ID_PROPOSAL" => $propid));
                    $this->User_album_prop->load();
                    if ($this->User_album_prop->USER_ID == $user_id ) {
                        $this->User_album_prop->set_dataPaste(array("STATUS"=>98));
                        $this->User_album_prop->update();
                    }
                    else {
                        die("Vous ne pouvez pas supprimer une proposition d'un autre utilisateur !");
                    }
                }

            }
            if ($lstFiltre == 0) {
                if ($lstSource == 1){
                    $filtre = " AND (prop_status = 0 OR prop_status = 2 OR prop_status = 3 OR prop_status = 4)";
                }
                else{
                    $filtre = " AND (status = 0 OR status = 2 OR status = 3 OR status = 4)";
                }
                $choix_filtre = $lstFiltre;
            }
            elseif ($lstFiltre != -1 && $lstFiltre != ""){
                if ($lstSource == 1){
                    $filtre = " AND prop_status = ".  Db_Escape_String($lstFiltre);
                }else{
                    $filtre = " AND status = ".Db_Escape_String($lstFiltre);
                }
                $choix_filtre = $lstFiltre;
            }
            else{
                $filtre = "";
                $choix_filtre = -1;
            }

            $status[0] = "En attente";
            $status[1] = "Valid&eacute;";
            $status[2] = "En attente";
            $status[3] = "En attente";
            $status[4] = "En attente";
            $status[99] = "Refus&eacute;";
            $status[98] = "Effac&eacute; par l'utilisateur";

            // Requete sur les données à afficher
            if ($lstSource == 1){
                // requête sur les éditions
                $this->loadModel("Edition");

                $dbs_edition = $this->Edition->load("c"," WHERE bd_edition.user_id = ".$user_id." ".$filtre);
                $this->view->set_var("dbs_edition",$dbs_edition);
            }
            else{

                $dbs_prop= $this->User_album_prop->load("c"," WHERE user_id = ".$user_id. "
                    AND prop_type = '".  Db_Escape_String($criteria)."' $filtre ");
                $this->view->set_var("dbs_prop",$dbs_prop);
            }

            $this->view->set_var($this->User_album_prop->getAllStat());
            $this->view->set_var (array(
                "OPTIONSOURCE" => GetOptionValue($opt_source,$choix_source),
                "OPTIONFILTRE" => GetOptionValue($opt_filtre,$choix_filtre),
                "lstSource" => $lstSource
                ));
        }
        else {
            $this->view->addAlertPage("Vous devez vous authentifier pour accéder à cette page !");
            $this->view->addPhtmlFile('alert', 'BODY');
        }

        $this->view->set_var("PAGETITLE","Suivi des mes propositions");
        $this->view->render();
    }

    public function statistiques () {
        if (User::minAccesslevel(2)) {
            $user_id = intval($_SESSION["userConnect"]->user_id);
            $this->loadModel('Useralbum');
            $this->loadModel('CollectionStats');

            $parabdEnabled = function_exists('parabdMenuVisible') && parabdMenuVisible();

            $this->view->set_var(array(
                "stat" => $this->Useralbum->getStatistiques($user_id),
                "statsDetaillees" => $this->CollectionStats->getDetaillees($user_id, $parabdEnabled),
                "parabdEnabled" => $parabdEnabled,
                "nb_series_a_completer" => null,
            ));

            $this->view->set_var("PAGETITLE","Statistiques de ma collection");
            $this->view->render();
        }
        else {
            die("Vous devez vous authentifier pour accéder à cette page.");
        }
    }

    public function Parabd () {
        if (!defined('BDO_PARABD_ENABLED') || !BDO_PARABD_ENABLED) {
            http_response_code(404);
            die('Fonctionnalité Para-BD indisponible.');
        }
        if (!isset($_SESSION['userConnect']->user_id) || empty($_SESSION['userConnect']->user_id)) {
            http_response_code(401);
            die('Vous devez vous authentifier pour accéder à cette page.');
        }
        $this->loadModel('ParabdService');
        $state = strtoupper(Bdo_Input::get('list', 'OWNED')) === 'WISHLIST' ? 'WISHLIST' : 'OWNED';
        $typeId = Bdo_Input::getInteger('type_id', 0);
        $typeLabel = Bdo_Input::get('type_label', '');
        $search = trim(Bdo_Input::get('q', ''));
        $perPage = 20;
        $page = Bdo_Input::getInteger('page', 1);
        $userId = intval($_SESSION['userConnect']->user_id);

        $preserved = array('list' => strtolower($state));
        if ($typeId) { $preserved['type_id'] = $typeId; $preserved['type_label'] = $typeLabel; }
        if ($search !== '') $preserved['q'] = $search;

        $parentTypes = $this->ParabdService->getParentTypes();
        $tabExtra = $search !== '' ? '&q=' . urlencode($search) : '';
        $tabs = array(array('id' => 0, 'label' => 'Tous', 'url' => BDO_URL . 'macollection/parabd?list=' . strtolower($state) . $tabExtra, 'active' => $typeId === 0));
        foreach ($parentTypes as $type) {
            $tid = intval($type['ID_TYPE']);
            $tabUrl = BDO_URL . 'macollection/parabd?list=' . strtolower($state) . '&type_id=' . $tid . '&type_label=' . urlencode($type['LABEL']) . $tabExtra;
            $tabs[] = array('id' => $tid, 'label' => $type['LABEL'], 'url' => $tabUrl, 'active' => $typeId === $tid);
        }

        $total = $this->ParabdService->countUserCopies($userId, $state, $typeId, $search);
        $maxPage = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $maxPage);
        $copies = $this->ParabdService->getUserCopies($userId, $state, false, $typeId, $search, $page, $perPage);

        $paginateBase = $preserved; unset($paginateBase['page']);
        $paginateQs = http_build_query($paginateBase, '', '&');
        $paginateUrl = BDO_URL . 'macollection/parabd' . ($paginateQs !== '' ? '?' . $paginateQs : '');
        $paginateLink = ($paginateQs !== '' ? '&page=' : '?page=');

        $this->view->addCssFile('style/parabd.css?v=20260909b');
        $this->view->set_var(array(
            'PAGETITLE' => 'Ma collection Para-BD',
            'ROBOTS' => 'noindex,nofollow',
            'copies' => $copies,
            'state' => $state,
            'tabs' => $tabs,
            'search' => $search,
            'preserved_params' => $preserved,
            'created_item_id' => Bdo_Input::getInteger('created', 0),
            'csrf_token' => parabdCsrfToken('parabd-write'),
            'explicit_allowed' => (bool) Bdo_Cfg::getVar('explicit'),
            'can_admin' => User::minAccesslevel(1),
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'max_page' => $maxPage,
            'paginate_url' => $paginateUrl,
            'paginate_link' => $paginateLink
        ));
        $this->view->render();
    }


}
