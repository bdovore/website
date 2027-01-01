<?php
// Actions de modification de la collection : méthode et jeton attendus. Sans base de données.
define('BDO_DIR', dirname(__DIR__) . '/');
define('DS', DIRECTORY_SEPARATOR);
define('BDO_TD_WIDTH', 100);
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
        self::$ecritures++;
        return null;
    }
}
class Useralbum extends Modele { public static function copyChanges(array $params) { return []; } }
class Bdo_Controller {
    public $view, $json, $layout, $Useralbum, $Users_exclusions, $User, $Edition;
    public function loadModel($nom) { $this->$nom = $nom === 'Useralbum' ? new Useralbum() : new Modele(); }
    public function set_var($cle, $valeur) { $this->$cle = $valeur; }
    public function render() {}
}
require BDO_DIR . 'mvc/controllers/Macollection.php';

$controles = 0;
function verifier($ok, $message) {
    global $controles;
    $controles++;
    if (!$ok) { fwrite(STDERR, "ECHEC: $message\n"); exit(1); }
}
/** Renvoie [écritures effectuées, statut HTTP, réponse]. */
function appeler($action, $methode, array $post = [], array $server = [], array $get = [], $membre = 4) {
    Modele::$ecritures = 0;
    http_response_code(200);
    $_SESSION['userConnect'] = (object)['user_id' => $membre];
    $_SERVER = ['REQUEST_METHOD' => $methode] + $server;
    $_GET = $get + ['id_edition' => '1', 'id_serie' => '2', 'id_tome' => '3', 'api_version' => '2'];
    $_POST = $post;
    $c = new Macollection();
    $c->view = $c;
    $c->$action();
    return [Modele::$ecritures, http_response_code(), json_decode($c->json ?? 'null', true)];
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
        [$ecritures, $statut] = appeler($action, ...$arguments);
        verifier($ecritures > 0 && $statut === 200, "$action, $cas : modification attendue");
    }
    verifier(appeler($action, 'GET', [], [], [], 0)[0] === 0, "$action, visiteur : aucune écriture");
}
ob_end_clean();
echo "$controles contrôles, 0 échec(s).\n";
