<?php
// Actions de modification de la collection : méthode et jeton attendus. Sans base de données.
define('BDO_DIR', dirname(__DIR__) . '/');
define('DS', DIRECTORY_SEPARATOR);
define('BDO_TD_WIDTH', 100);
define('BDO_URL', 'https://www.bdovore.test/');
require BDO_DIR . 'inc/account_security.php';
require BDO_DIR . 'inc/util.inc.php';
require_once BDO_DIR . 'library/Bdo/Input.php';
class User { public static function minAccesslevel($level) { return !empty($_SESSION['userConnect']->user_id); } }
// Modèle factice : compte les écritures.
class Modele {
    public static $ecritures = 0;
    public $error = '', $a_column = [], $LAST_UPDATE = null, $FLG_ACHAT = 'N', $ID_EDITION = 1;
    public function __call($nom, $arguments) {
        if (in_array($nom, ['set_dataPaste', 'load', 'getIdEditionsSerieForUser'], true)) return null;
        if ($nom === 'getListSerieToComplete') return [(object)['ID_SERIE' => 2, 'NOM_SERIE' => 'Série']];
        if ($nom === 'getListSerieExclu') return [];
        if ($nom === 'getListAlbumToComplete') return (object)['a_dataQuery' => []];
        self::$ecritures++;
        return null;
    }
}
class Useralbum extends Modele { public static function copyChanges(array $params) { return []; } }
// Rend les vraies vues, sans la mise en page.
class Vue extends stdClass {
    public $json, $layout, $fichier, $corps = '';
    public function set_var($cles, $valeur = null) {
        foreach (is_array($cles) ? $cles : [$cles => $valeur] as $cle => $v) $this->$cle = $v;
    }
    public function addPhtmlFile($fichier, $cle) { $this->fichier = $fichier; }
    public function render() {
        $view = $this;
        ob_start();
        require BDO_DIR . 'mvc/views/views_controllers/' . strtolower($this->fichier) . '.phtml';
        $this->corps = ob_get_clean();
    }
    public function getHelper($nom) { return new class { public function menuCollection() {} public function big($tome) {} }; }
}
class Bdo_Controller {
    public $view, $Useralbum, $Users_exclusions, $User, $Edition, $Tome;
    public function loadModel($nom) { $this->$nom = $nom === 'Useralbum' ? new Useralbum() : new Modele(); }
}
require BDO_DIR . 'mvc/controllers/Macollection.php';

$controles = 0;
function verifier($ok, $message) {
    global $controles;
    $controles++;
    if (!$ok) { fwrite(STDERR, "ECHEC: $message\n"); exit(1); }
}
/** Renvoie [écritures effectuées, statut HTTP, réponse JSON, réponse brute]. */
function appeler($action, $methode, array $post = [], array $server = [], array $get = [], $membre = 4) {
    Modele::$ecritures = 0;
    http_response_code(200);
    $_SESSION['userConnect'] = (object)['user_id' => $membre];
    $_SERVER = ['REQUEST_METHOD' => $methode] + $server;
    $_GET = $get + ['id_edition' => '1', 'id_serie' => '2', 'id_tome' => '3', 'api_version' => '2'];
    $_POST = $post;
    $c = new Macollection();
    $c->view = new Vue();
    $c->view->fichier = 'macollection/' . $action;
    $c->$action();
    return [Modele::$ecritures, http_response_code(), json_decode($c->view->corps, true), $c->view->corps];
}
ob_start();
$jeton = adminCsrfToken('collection');
$bearer = ['HTTP_AUTHORIZATION' => 'Bearer bdo2_' . str_repeat('a', 64)];
foreach (['majCollection', 'addSerie', 'wishlistSerie', 'deleteAlbum', 'excludeSerie', 'includeSerie',
          'excludeAlbum', 'includeAlbum'] as $action) {
    foreach ([
        'GET' => ['GET'], 'GET avec jeton' => ['GET', [], [], ['csrf_token' => $jeton]],
        'POST sans jeton' => ['POST'], 'POST jeton incorrect' => ['POST', ['csrf_token' => 'x']],
        'POST jeton tableau' => ['POST', ['csrf_token' => [$jeton]]],
        'Bearer malformé' => ['GET', [], ['HTTP_AUTHORIZATION' => 'Bearer x']],
    ] as $cas => $arguments) {
        [$ecritures, $statut, $reponse] = appeler($action, ...$arguments);
        verifier($ecritures === 0 && $statut === 403 && !empty($reponse['error']), "$action, $cas : refus attendu");
    }
    foreach ([
        'site' => ['POST', ['csrf_token' => $jeton]], 'app, GET' => ['GET', [], $bearer],
        'app, POST' => ['POST', ['comment' => 'Mémo'], $bearer],
        'ancienne app' => ['GET', [], [], ['API_TOKEN' => '4-abc']],
    ] as $cas => $arguments) {
        [$ecritures, $statut, $reponse] = appeler($action, ...$arguments);
        verifier($ecritures > 0 && $statut === 200, "$action, $cas : modification attendue");
        // L'app lit cette réponse : un champ "error" vide sans dates effacerait sa synchronisation.
        if (preg_match('/^(ex|in)clude/', $action)) {
            verifier($reponse === ['result' => 'ok'], "$action, $cas : réponse inchangée");
        }
    }
    foreach (['GET' => ['GET'], 'POST' => ['POST', ['csrf_token' => $jeton]]] as $cas => $arguments) {
        [$ecritures, $statut, $reponse] = appeler($action, $arguments[0], $arguments[1] ?? [], [], [], 0);
        verifier($ecritures === 0 && $statut === 401 && !empty($reponse['error']), "$action, session expirée, $cas : refus attendu");
    }
}
// Page "Séries à compléter" : ses actions suivent la même règle.
foreach (['exclude' => 1, 'raz' => 1, 'exclude_tome' => 2] as $action => $attendues) {
    $donnees = ['action' => $action, 'lstSerie' => '2', 'idSerieExclu' => '2', 'sel_tome' => ['3', '4']];
    verifier(appeler('serieComplete', 'GET', [], [], $donnees + ['csrf_token' => $jeton])[0] === 0, "serieComplete, $action en GET : aucune écriture");
    foreach ([[], ['csrf_token' => 'x']] as $refuse) {
        [$ecritures, $statut, , $page] = appeler('serieComplete', 'POST', $donnees + $refuse);
        verifier($ecritures === 0 && $statut === 403 && str_contains($page, 'Session expirée'), "serieComplete, $action sans jeton valide : refus affiché");
    }
    [$ecritures, $statut, , $page] = appeler('serieComplete', 'POST', $donnees + ['csrf_token' => $jeton]);
    verifier($ecritures === $attendues && $statut === 303 && $page === '', "serieComplete, $action : modification puis redirection");
}
$page = appeler('serieComplete', 'GET')[3];
verifier(substr_count($page, 'method="post"') === 3 && substr_count($page, $jeton) === 3, 'serieComplete : jeton dans chaque formulaire de modification');
verifier(!str_contains($page, 'action=exclude') && !str_contains($page, 'action=raz'), 'serieComplete : aucun lien de modification');
ob_end_clean();
echo "$controles contrôles, 0 échec(s).\n";
