<?php
/**
 * Tests d'acceptation et de non-régression pour l'issue #75 (Séries à compléter) :
 * - Users_exclusions (getListSerieToComplete ONLY_FULL_GROUP_BY + FLG_EXPLICIT + flg_achat,
 *   getListSerieExcluSource NOM_SERIE, getListTomesExclusDetails)
 * - Tome (getListAlbumToComplete & getNbAlbumToComplete avec $rayon, $search et échappement SQL)
 * - Getjson (Albummanquant contrat mobile + mode=all filtré/trié, listTomesExclus défaut vs with_details=1)
 * - Macollection::serieComplete() (cohérence hide_wishlist/flg_achat, garde $listSerie vide, CSRF 403/303,
 *   zéro <select> séries/exclusions, zéro <table>, zéro #007bff, zéro <style> inline, XSS)
 * Exécution : php -d xdebug.mode=off tests/issue75_seriecomplete_test.php
 */

if (PHP_SAPI !== 'cli') {
    exit;
}

error_reporting(E_ALL);

$root = dirname(__DIR__);
define('BDO_DIR', $root . '/');
define('DS', DIRECTORY_SEPARATOR);
define('BDO_TD_WIDTH', 100);
define('BDO_URL', 'https://www.bdovore.test/');
define('BDO_URL_IMAGE', '/images/');
define('BDO_URL_COUV', '/couv/');
define('BDO_PROTOCOL', 'https');
define('BDO_PARABD_ENABLED', true);

$checks = 0;
$failures = 0;
$phpErrors = array();

set_error_handler(function ($severity, $message, $file, $line) use (&$phpErrors) {
    $phpErrors[] = "PHP($severity): $message ($file:$line)";
    return true;
});

function assert75($condition, $message)
{
    global $checks, $failures;
    $checks++;
    if (!$condition) {
        $failures++;
        fwrite(STDERR, "ECHEC: $message\n");
    }
}

require_once BDO_DIR . 'inc/account_security.php';
require_once BDO_DIR . 'inc/util.inc.php';
require_once BDO_DIR . 'inc/function.inc.php';
require_once BDO_DIR . 'library/Bdo/Input.php';
require_once BDO_DIR . 'library/Bdo/Date.php';

$dbQueries = array();
$dbObjQueue = array();
$dbCountValue = 0;
$tomeLoads = array();
$tomeLoadReturn = array();

class Bdo_Db_Line
{
    public $dbSelect;
    public function __construct($table = null, $data = array()) {}
    public function load($mode = 'c', $where = '')
    {
        global $tomeLoads, $tomeLoadReturn;
        $tomeLoads[] = $where;
        return (object) array('a_dataQuery' => $tomeLoadReturn);
    }
}

function Db_Escape_String($v)
{
    return addslashes((string) $v);
}

function Db_query($q)
{
    global $dbQueries;
    $dbQueries[] = $q;
    return $q;
}

function Db_fetch_object($res)
{
    global $dbObjQueue;
    return $dbObjQueue ? array_shift($dbObjQueue) : null;
}

function Db_fetch_all_obj($res, $key = null)
{
    return array();
}

function Db_free_result($res) {}

function Db_CountRow($q)
{
    global $dbQueries, $dbCountValue;
    $dbQueries[] = $q;
    return $dbCountValue;
}

class User
{
    public static function minAccesslevel($level)
    {
        return !empty($_SESSION['userConnect']->user_id);
    }
}

Bdo_Cfg::setVar('user', new User());
Bdo_Cfg::setVar('explicit', false);

require_once BDO_DIR . 'mvc/models/Users_exclusions.php';
require_once BDO_DIR . 'mvc/models/Tome.php';

class Useralbum
{
    public function isSerieInCollection($idSerie, $userId)
    {
        return 4;
    }
}

class Issue75View extends stdClass
{
    public $json = '';
    public $layout = 'default';
    public $fichier = '';
    public $corps = '';

    public function set_var($keys, $value = null)
    {
        foreach (is_array($keys) ? $keys : array($keys => $value) as $k => $v) {
            $this->$k = $v;
        }
    }
    public function addPhtmlFile($file, $mask)
    {
        $this->fichier = $file;
    }
    public function render()
    {
        $view = $this;
        ob_start();
        require BDO_DIR . 'mvc/views/views_controllers/' . strtolower($this->fichier) . '.phtml';
        $this->corps = ob_get_clean();
    }
    public function getHelper($name)
    {
        if (strtolower($name) === 'fichealbum') {
            require_once BDO_DIR . 'mvc/views/helpers/ficheAlbum.php';
            return new FicheAlbum();
        }
        if (strtolower($name) === 'pagination') {
            require_once BDO_DIR . 'mvc/views/helpers/pagination.php';
            return new Pagination();
        }
        return new stdClass();
    }
}

class Bdo_Controller
{
    public $view;
    public $Tome;
    public $Users_exclusions;
    public $Useralbum;
    public function loadModel($name)
    {
        $this->$name = new $name();
    }
}

require_once BDO_DIR . 'mvc/controllers/Getjson.php';
require_once BDO_DIR . 'mvc/controllers/Macollection.php';

// -----------------------------------------------------------------------------
// 1. Hygiène CSS / Vues V2 (#75)
// -----------------------------------------------------------------------------
$cssPath = $root . '/public/style/seriecomplete.css';
$jsPath = $root . '/public/script/seriecomplete.js';
$viewPath = $root . '/mvc/views/views_controllers/macollection/seriecomplete.phtml';
foreach (array($cssPath, $jsPath, $viewPath) as $p) {
    assert75(is_file($p), str_replace($root . '/', '', $p) . ' existe');
}
$cssSrc = file_get_contents($cssPath);
$viewSrc = file_get_contents($viewPath);
assert75(stripos($cssSrc, '#007bff') === false && stripos($viewSrc, '#007bff') === false, 'zéro #007bff dans seriecomplete.css/.phtml');
assert75(preg_match('/<style\b/i', $viewSrc) === 0, 'seriecomplete.phtml sans <style> inline');
assert75(strpos($viewSrc, '<table') === false, 'seriecomplete.phtml sans mise en page <table>');
assert75(!preg_match('/<select[^>]*name="(?:lstSerie|idSerieExclu)"/i', $viewSrc), 'seriecomplete.phtml n\'utilise plus de <select> pour les séries ou exclusions');

// -----------------------------------------------------------------------------
// 2. Modèle Users_exclusions : ONLY_FULL_GROUP_BY, FLG_EXPLICIT, flg_achat, détails
// -----------------------------------------------------------------------------
$exModel = new Users_exclusions();

Bdo_Cfg::setVar('explicit', false);
$dbQueries = array();
$dbObjQueue = array((object) array('ID_SERIE' => 1, 'NOM_SERIE' => 'Série A', 'nb_album' => 2));
$resSeriesTrue = $exModel->getListSerieToComplete(5, true);
$qTrue = $dbQueries[0] ?? '';
assert75(count($resSeriesTrue) === 1, 'getListSerieToComplete retourne les séries');
assert75(strpos($qTrue, 'GROUP BY user_serie.id_serie, user_serie.nom, user_serie.ID_GENRE, user_serie.NOM_GENRE, user_serie.ORIGINE') !== false, 'getListSerieToComplete conforme ONLY_FULL_GROUP_BY');
assert75(strpos($qTrue, "IF(en.FLG_EXPLICIT, CONCAT('?source=', en.IMG_COUV), en.IMG_COUV)") !== false, 'getListSerieToComplete masque IMG_COUV explicite quand explicit=false');
assert75(strpos($qTrue, "AND t.id_tome=en.id_tome AND  ua.flg_achat = 'N'") !== false, 'getListSerieToComplete($flg_achat=true) ignore la wishlist (les albums en wishlist restent à compléter)');

Bdo_Cfg::setVar('explicit', true);
$dbQueries = array();
$exModel->getListSerieToComplete(5, false);
$qFalse = $dbQueries[0] ?? '';
assert75(strpos($qFalse, 'max(en.IMG_COUV) as IMG_COUV_SERIE') !== false, 'getListSerieToComplete n\'applique pas ?source= quand explicit=true');
assert75(strpos($qFalse, "AND t.id_tome=en.id_tome ") !== false && strpos($qFalse, "AND  ua.flg_achat = 'N'") === false, 'getListSerieToComplete($flg_achat=false) considère la wishlist comme couverte');
Bdo_Cfg::setVar('explicit', false);

$dbQueries = array();
$dbObjQueue = array((object) array('ID_SERIE' => 3, 'NOM_SERIE' => 'Série Exclue', 'SOURCE' => 'serie'));
$exSources = $exModel->getListSerieExcluSource(5, 0);
$qSrc = $dbQueries[0] ?? '';
assert75(count($exSources) === 1 && $exSources[0]->NOM_SERIE === 'Série Exclue', 'getListSerieExcluSource(5, 0) retourne NOM_SERIE');
assert75(strpos($qSrc, 'inner join bd_serie') !== false && strpos($qSrc, 'group by users_exclusions.id_serie, bd_serie.NOM') !== false, 'getListSerieExcluSource(5, 0) joint bd_serie conforme ONLY_FULL_GROUP_BY');

$dbQueries = array();
$dbObjQueue = array((object) array('ID_TOME' => 99, 'TITRE' => 'Tome exclu', 'NUM_TOME' => '2', 'IMG_COUV' => '99.jpg'));
$details = $exModel->getListTomesExclusDetails(5, 3);
assert75(count($details) === 1 && strpos($dbQueries[0], 'ue.id_tome > 0') !== false, 'getListTomesExclusDetails retourne les tomes (id_tome > 0)');
assert75($exModel->getListTomesExclusDetails(0, 3) === array() && $exModel->getListTomesExclusDetails(5, 0) === array(), 'getListTomesExclusDetails valide user_id et id_serie > 0');

// -----------------------------------------------------------------------------
// 3. Modèle Tome : getListAlbumToComplete & getNbAlbumToComplete ($rayon, $search)
// -----------------------------------------------------------------------------
$tomeModel = new Tome();
$tomeLoads = array();
$tomeModel->getListAlbumToComplete(5, 0, true, 1, 24, '', 0, 'Mangas', "O'Neill");
$whereAll = $tomeLoads[0] ?? '';
assert75(strpos($whereAll, "g.ORIGINE = 'Mangas'") !== false, 'getListAlbumToComplete filtre par rayon valide');
assert75(strpos($whereAll, "O\\'Neill") !== false, 'getListAlbumToComplete échappe le terme de recherche');
assert75(strpos($whereAll, 'LIMIT 0, 24') !== false || strpos($whereAll, 'limit 0, 24') !== false, 'getListAlbumToComplete applique la pagination');

$tomeLoads = array();
$tomeModel->getListAlbumToComplete(5, 0, false, 1, 24, '', 0, "BD' OR 1=1--", '');
assert75(strpos($tomeLoads[0], 'ORIGINE') === false, 'getListAlbumToComplete rejette un rayon invalide');
assert75(strpos($tomeLoads[0], "AND ua.flg_achat = 'N'") !== false, 'getListAlbumToComplete($flg_achat=false) exclut la wishlist de la couverture (donc affiche les albums en wishlist comme manquants)');

$dbQueries = array();
$dbCountValue = 17;
$nbFiltered = $tomeModel->getNbAlbumToComplete(5, 0, true, 'Comics', 'Batman');
assert75($nbFiltered === 17 && strpos($dbQueries[0], "g.ORIGINE = 'Comics'") !== false && strpos($dbQueries[0], '%Batman%') !== false, 'getNbAlbumToComplete applique rayon et recherche');

// -----------------------------------------------------------------------------
// 4. Contrôleur Getjson : Albummanquant (mobile + mode=all) & listTomesExclus
// -----------------------------------------------------------------------------
function callGetjson(array $get)
{
    global $phpErrors;
    $phpErrors = array();
    $_SESSION = array('userConnect' => (object) array('user_id' => 5));
    $_SERVER = array('REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/getjson');
    $_GET = $get + array('compress' => '0');
    $c = new GetJSON();
    $c->view = new Issue75View();
    $c->view->fichier = 'getjson/index';
    $c->Index();
    return array(
        'json' => json_decode($c->view->corps, true),
        'errors' => $phpErrors,
    );
}

$tomeLoadReturn = array((object) array('ID_TOME' => 11, 'TITRE_TOME' => 'T11'));
$gjSerie = callGetjson(array('data' => 'Albummanquant', 'id_serie' => '10'));
assert75($gjSerie['json']['nbalbum'] === 4 && $gjSerie['json']['nbmanquant'] === 1 && count($gjSerie['json']['data']) === 1, 'Getjson::Albummanquant(id_serie) préserve le contrat mobile {nbalbum, nbmanquant, data}');

$dbCountValue = 42;
$tomeLoads = array();
$dbQueries = array();
$gjAll = callGetjson(array('data' => 'Albummanquant', 'mode' => 'all', 'rayon' => 'BD', 'q' => 'Astérix', 'sort' => 'serie_asc', 'includeAchat' => '0', 'page' => '2', 'length' => '24'));
assert75($gjAll['json']['nbmanquant'] === 42, 'Getjson::Albummanquant(mode=all) utilise getNbAlbumToComplete filtré');
assert75(strpos($tomeLoads[0], 'ORDER BY NOM_SERIE ASC, bd_tome.NUM_TOME ASC, bd_tome.ID_TOME ASC') !== false, 'Getjson::Albummanquant(mode=all) applique sort=serie_asc');
assert75(strpos($tomeLoads[0], "g.ORIGINE = 'BD'") !== false && strpos($tomeLoads[0], '%Astérix%') !== false, 'Getjson::Albummanquant(mode=all) applique rayon et q');
assert75(strpos($tomeLoads[0], "AND ua.flg_achat = 'N'") === false, 'Getjson::Albummanquant(includeAchat=0) masque la wishlist (NOT EXISTS sans flg_achat=N)');

$dbObjQueue = array((object) array('id_tome' => 101), (object) array('id_tome' => 102));
$gjExFlat = callGetjson(array('data' => 'ListTomesExclus', 'id_serie' => '10'));
assert75($gjExFlat['json'] === array(101, 102), 'Getjson::listTomesExclus par défaut retourne un tableau plat d\'IDs');

$dbObjQueue = array((object) array('ID_TOME' => 101, 'TITRE' => 'T1', 'NUM_TOME' => '1', 'IMG_COUV' => '1.jpg'));
$gjExDetails = callGetjson(array('data' => 'ListTomesExclus', 'id_serie' => '10', 'with_details' => '1'));
assert75(count($gjExDetails['json']) === 1 && $gjExDetails['json'][0]['TITRE'] === 'T1', 'Getjson::listTomesExclus(with_details=1) retourne les détails');

// -----------------------------------------------------------------------------
// 5. Contrôleur Macollection::serieComplete() + rendu seriecomplete.phtml
// -----------------------------------------------------------------------------
$csrf = adminCsrfToken('collection');
$persistedCsrf = $_SESSION['admin_csrf'];

function callSerieComplete($method = 'GET', array $get = array(), array $post = array(), array $seriesQueue = array(), array $tomes = array(), array $excluSeries = array())
{
    global $phpErrors, $dbQueries, $dbObjQueue, $tomeLoads, $tomeLoadReturn, $persistedCsrf;
    $phpErrors = array();
    $dbQueries = array();
    $tomeLoads = array();
    $tomeLoadReturn = $tomes;
    $dbObjQueue = array_merge($seriesQueue, $excluSeries);
    http_response_code(200);
    $_SESSION = array('userConnect' => (object) array('user_id' => 5), 'admin_csrf' => $persistedCsrf);
    $_SERVER = array('REQUEST_METHOD' => $method, 'REQUEST_URI' => '/macollection/seriecomplete');
    $_GET = $get;
    $_POST = $post;

    $c = new Macollection();
    $c->view = new Issue75View();
    $c->view->fichier = 'macollection/seriecomplete';
    $c->serieComplete();
    return array(
        'status' => http_response_code(),
        'view' => $c->view,
        'html' => $c->view->corps,
        'queries' => $dbQueries,
        'tomeWhere' => $tomeLoads[0] ?? '',
        'errors' => $phpErrors,
    );
}

$seriesSample = array(
    (object) array('ID_SERIE' => 10, 'NOM_SERIE' => 'Série "<script>alert(1)</script>"', 'nb_album' => 2, 'IMG_COUV_SERIE' => '10.jpg', 'ID_GENRE' => 1, 'NOM_GENRE' => 'Aventure', 'ORIGINE' => 'BD'),
);
$tomesSample = array(
    (object) array('ID_TOME' => 101, 'ID_EDITION' => 201, 'ID_SERIE' => 10, 'TITRE_TOME' => 'Album "<img src=x>"', 'NUM_TOME' => '3', 'IMG_COUV' => '101.jpg', 'DTE_PARUTION' => date('Y-m-d', strtotime('+10 days')), 'FLG_INT_TOME' => 'N', 'FLG_TYPE_TOME' => 0),
);
$excluSample = array((object) array('ID_SERIE' => 99, 'NOM_SERIE' => 'Série Ignorée'));

// Cohérence hide_wishlist=0 (défaut) : wishlist considérée comme couverte dans les 2 requêtes
$scDefault = callSerieComplete('GET', array(), array(), $seriesSample, $tomesSample, $excluSample);
assert75($scDefault['errors'] === array(), 'serieComplete défaut sans warning PHP (' . implode('; ', $scDefault['errors']) . ')');
assert75($scDefault['view']->hide_wishlist === 0, 'serieComplete : hide_wishlist=0 par défaut');
assert75(strpos($scDefault['queries'][0], "AND  ua.flg_achat = 'N'") !== false && strpos($scDefault['tomeWhere'], "AND ua.flg_achat = 'N'") !== false, 'serieComplete(hide_wishlist=0) : cohérence wishlist visible comme manquante entre séries et tomes');
assert75(strpos($scDefault['html'], '<script>alert(1)</script>') === false && strpos($scDefault['html'], '<img src=x>') === false, 'seriecomplete.phtml échappe les XSS');
assert75(strpos($scDefault['html'], 'Par série') !== false && strpos($scDefault['html'], 'Tous les manquants') !== false, 'seriecomplete.phtml affiche les 2 onglets');
assert75(strpos($scDefault['html'], 'Masquer ma wishlist') !== false && strpos($scDefault['html'], 'scExclusionsDialog') !== false && strpos($scDefault['html'], '(1)') !== false, 'seriecomplete.phtml affiche le toggle Masquer ma wishlist et Exclusions (1)');
assert75(strpos($scDefault['html'], 'À paraître') !== false, 'seriecomplete.phtml affiche le badge À paraître');
assert75(strpos($scDefault['html'], $csrf) !== false, 'seriecomplete.phtml intègre le jeton CSRF');

// Cohérence hide_wishlist=1 : wishlist masquée des possessions (donc tomes wishlist restent manquants)
$scHide = callSerieComplete('GET', array('hide_wishlist' => '1', 'tab' => 'all', 'rayon' => 'Mangas', 'q' => 'naruto'), array(), $seriesSample, $tomesSample, array());
assert75($scHide['view']->hide_wishlist === 1 && $scHide['view']->active_tab === 'all' && $scHide['view']->initial_rayon === 'Mangas' && $scHide['view']->initial_search === 'naruto', 'serieComplete transmet hide_wishlist, tab, rayon et q');
assert75(strpos($scHide['queries'][0], "AND  ua.flg_achat = 'N'") === false && strpos($scHide['tomeWhere'], "AND ua.flg_achat = 'N'") === false, 'serieComplete(hide_wishlist=1) : cohérence wishlist masquée des manquants entre séries et tomes');

// Garde $listSerie vide (zéro warning PHP, id_serie=0)
$scEmpty = callSerieComplete('GET', array(), array(), array(), array(), array());
assert75($scEmpty['errors'] === array() && $scEmpty['view']->id_serie === 0, 'serieComplete liste vide : aucun warning PHP et id_serie=0');
assert75(strpos($scEmpty['html'], 'Félicitations ! Aucune série à compléter') !== false, 'seriecomplete.phtml liste vide : message félicitations');

// Sécurité POST CSRF 403
$scBadCsrf = callSerieComplete('POST', array(), array('action' => 'exclude', 'lstSerie' => '10', 'csrf_token' => 'faux'), $seriesSample, $tomesSample, array());
assert75($scBadCsrf['status'] === 403 && strpos($scBadCsrf['html'], 'Session expirée') !== false, 'serieComplete POST CSRF invalide -> 403');

echo "$checks contrôles, $failures échec(s).\n";
exit($failures ? 1 : 0);
