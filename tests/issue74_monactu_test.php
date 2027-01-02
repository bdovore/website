<?php
/**
 * Tests d'acceptation et de non-régression pour l'issue #74 (Mon Actualité & Auteurs favoris) :
 * - Modèle Users_list_aut (déduplication, filtre <=0, plafond 20, getListForUser, countForUser)
 * - Modèle Tome::getUserActualite (nb_mois=0 flux unifié 6 mois + à paraître, $perPage/$extra, tri)
 * - Contrôleur Auteurfavoris (Liste, Save, majListAuteur, Index POST+CSRF, 401/403/405, suggestions filtrées)
 * - Vues monactu.phtml & auteurfavoris/index.phtml (zéro strftime(), zéro #007bff, zéro <style> inline,
 *   zéro Fancybox iframe, zéro ID SQL brut, 3 onglets, Réglages, modale dialog, groupement FR, état vide guidé, XSS)
 * Exécution : php -d xdebug.mode=off tests/issue74_monactu_test.php
 */

if (PHP_SAPI !== 'cli') {
    exit;
}

error_reporting(E_ALL);

$root = dirname(__DIR__);
define('BDO_DIR', $root . '/');
define('DS', DIRECTORY_SEPARATOR);
define('BDO_URL', 'https://www.bdovore.test/');
define('BDO_URL_IMAGE', '/images/');
define('BDO_URL_COUV', '/couv/');
define('BDO_PROTOCOL', 'https');

$checks = 0;
$failures = 0;
$phpErrors = array();

set_error_handler(function ($severity, $message, $file, $line) use (&$phpErrors) {
    $phpErrors[] = "PHP($severity): $message ($file:$line)";
    return true;
});

function assert74($condition, $message)
{
    global $checks, $failures;
    $checks++;
    if (!$condition) {
        $failures++;
        fwrite(STDERR, "ECHEC: $message\n");
    }
}

define('BDO_PARABD_ENABLED', true);

require_once BDO_DIR . 'inc/account_security.php';
require_once BDO_DIR . 'inc/util.inc.php';
require_once BDO_DIR . 'inc/function.inc.php';
require_once BDO_DIR . 'library/Bdo/Input.php';
require_once BDO_DIR . 'library/Bdo/Date.php';

$capturedQueries = array();
$mockFetchAll = array();
$mockFetchObj = null;
$mockTomeLoads = array();

$mockTomeRows = array();

class Bdo_Db_Line
{
    public $dbSelect;
    public function __construct($table = null, $data = array()) {}
    public function load($mode = 'c', $where = '')
    {
        global $mockTomeLoads, $mockTomeRows;
        $mockTomeLoads[] = $where;
        return (object) array('a_dataQuery' => $mockTomeRows);
    }
}

function Db_Escape_String($v)
{
    return addslashes((string) $v);
}

function Db_query($q)
{
    global $capturedQueries;
    $capturedQueries[] = $q;
    return $q;
}

function Db_fetch_all_obj($res, $key = null)
{
    global $mockFetchAll;
    return $mockFetchAll;
}

function Db_fetch_object($res)
{
    global $mockFetchObj;
    return $mockFetchObj;
}

function Db_free_result($res) {}

class User
{
    public static function minAccesslevel($level)
    {
        return !empty($_SESSION['userConnect']->user_id);
    }
}

Bdo_Cfg::setVar('user', new User());

require_once BDO_DIR . 'mvc/models/Users_list_aut.php';
require_once BDO_DIR . 'mvc/models/Tome.php';

class Useralbum
{
    public static $suggestions = array();
    public function getAuteurFavoris($userId)
    {
        return self::$suggestions;
    }
}

class Issue74View extends stdClass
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
    public $Users_list_aut;
    public $Useralbum;
    public $Tome;
    public function loadModel($name)
    {
        $this->$name = new $name();
    }
}

require_once BDO_DIR . 'mvc/controllers/Auteurfavoris.php';
require_once BDO_DIR . 'mvc/controllers/Macollection.php';

$persistedCsrf = null;

function callAuteurFav($methodName, $httpMethod = 'GET', array $post = array(), $userId = 12)
{
    global $phpErrors, $persistedCsrf;
    $phpErrors = array();
    http_response_code(200);
    if (isset($_SESSION['admin_csrf'])) {
        $persistedCsrf = $_SESSION['admin_csrf'];
    }
    $_SESSION = $userId ? array('userConnect' => (object) array('user_id' => $userId)) : array();
    if ($userId && $persistedCsrf !== null) {
        $_SESSION['admin_csrf'] = $persistedCsrf;
    }
    $_SERVER = array('REQUEST_METHOD' => $httpMethod, 'REQUEST_URI' => '/Auteurfavoris/' . strtolower($methodName));
    $_GET = array();
    $_POST = $post;

    $c = new Auteurfavoris();
    $c->view = new Issue74View();
    $c->view->fichier = 'auteurfavoris/' . strtolower($methodName);
    $c->$methodName();
    return array(
        'status' => http_response_code(),
        'body' => $c->view->corps,
        'json' => json_decode($c->view->corps, true),
        'view' => $c->view,
        'errors' => $phpErrors,
    );
}

// -----------------------------------------------------------------------------
// 1. Hygiène PHP 8.4/8.5 & V2 sur monactu.phtml, auteurfavoris/index.phtml, monactu.css
// -----------------------------------------------------------------------------
$monactuViewPath = $root . '/mvc/views/views_controllers/macollection/monactu.phtml';
$favIndexPath = $root . '/mvc/views/views_controllers/auteurfavoris/index.phtml';
$cssPath = $root . '/public/style/monactu.css';
$jsPath = $root . '/public/script/monactu.js';

foreach (array($monactuViewPath, $favIndexPath, $cssPath, $jsPath) as $p) {
    assert74(is_file($p), str_replace($root . '/', '', $p) . ' existe');
}

$monactuSrc = file_get_contents($monactuViewPath);
$favIndexSrc = file_get_contents($favIndexPath);
$cssSrc = file_get_contents($cssPath);

assert74(strpos($monactuSrc, 'strftime') === false && strpos($favIndexSrc, 'strftime') === false, 'aucun appel à strftime() dans les vues #74');
assert74(stripos($monactuSrc, '#007bff') === false && stripos($favIndexSrc, '#007bff') === false && stripos($cssSrc, '#007bff') === false, 'zéro #007bff dans les fichiers #74');
assert74(preg_match('/<style\b/i', $monactuSrc) === 0 && preg_match('/<style\b/i', $favIndexSrc) === 0, 'zéro <style> inline dans les vues #74');
assert74(!preg_match('/fancybox[^"\']*Auteurfavoris|Auteurfavoris[^"\']*fancybox/i', $monactuSrc) && strpos($monactuSrc, 'href="' . "<?php echo BDO_URL; ?>Auteurfavoris") === false, 'monactu.phtml n\'utilise plus Fancybox iframe pour Auteurfavoris');
assert74(preg_match('/<select\b/i', $monactuSrc) === 0, 'monactu.phtml n\'expose plus aucun <select>');
assert74(strpos($favIndexSrc, 'spAuteurId') === false, 'auteurfavoris/index.phtml n\'affiche plus l\'ID SQL brut');

// -----------------------------------------------------------------------------
// 2. Users_list_aut : plafond 20, déduplication, filtres ID <= 0
// -----------------------------------------------------------------------------
$listModel = new Users_list_aut();
$capturedQueries = array();
$idsWithDupesAndBad = array_merge(array(0, -4, 'abc', 10, 10), range(1, 25));
$savedCount = $listModel->majListAuteur(12, $idsWithDupesAndBad);
assert74($savedCount === 20, 'majListAuteur plafonne à 20 auteurs uniques positifs');
assert74(count($capturedQueries) === 2 && strpos($capturedQueries[0], 'DELETE FROM users_list_aut WHERE user_id = 12') !== false, 'majListAuteur purge puis insère');
assert74(strpos($capturedQueries[1], '(12, 21)') === false && strpos($capturedQueries[1], '(12, 20)') !== false, 'majListAuteur tronque au 20e auteur unique (10,1..9,11..20 -> 21 exclu)');

$capturedQueries = array();
$savedEmpty = $listModel->majListAuteur(12, array());
assert74($savedEmpty === 0 && count($capturedQueries) === 1, 'majListAuteur liste vide supprime sans INSERT');

$mockFetchObj = (object) array('NBR' => 7);
assert74($listModel->countForUser(12) === 7 && $listModel->countForUser(0) === 0, 'countForUser retourne le total ou 0 si userId <= 0');

// -----------------------------------------------------------------------------
// 3. Tome::getUserActualite : flux unifié nb_mois=0, $perPage/$extra, modes 1..3
// -----------------------------------------------------------------------------
$_SESSION = array('userConnect' => (object) array('user_id' => 12));
$tomeModel = new Tome();
$mockTomeLoads = array();
$tomeModel->getUserActualite(1, 0, 1, 24, 1);
$whereUnified = $mockTomeLoads[0] ?? '';
assert74(strpos($whereUnified, 'DATE_SUB(NOW(), INTERVAL 6 MONTH)') !== false, 'getUserActualite(nb_mois=0) filtre 6 derniers mois + à paraître');
assert74(strpos($whereUnified, 'ORDER BY en.dte_parution DESC, bd_tome.ID_TOME DESC') !== false, 'getUserActualite(nb_mois=0) trie décroissant déterministe');
assert74(strpos($whereUnified, 'LIMIT 0, 25') !== false, 'getUserActualite applique $perPage + $extra (24 + 1 = 25)');

$mockTomeLoads = array();
$tomeModel->getUserActualite(99, -1, 2, 20, 0);
$whereUpcoming = $mockTomeLoads[0] ?? '';
assert74(strpos($whereUpcoming, 'list_serie') !== false && strpos($whereUpcoming, 'en.dte_parution >= NOW()') !== false && strpos($whereUpcoming, 'LIMIT 20, 20') !== false, 'getUserActualite repli mode invalide sur 1, gère nb_mois=-1 et page 2');

// -----------------------------------------------------------------------------
// 4. Contrôleur Auteurfavoris : Liste, Save, majListAuteur, Index (CSRF/auth/suggestions)
// -----------------------------------------------------------------------------
$_SESSION = array('userConnect' => (object) array('user_id' => 12));
$csrf = adminCsrfToken('collection');

// Liste hors connexion -> 401
$resAnonListe = callAuteurFav('Liste', 'GET', array(), 0);
assert74($resAnonListe['status'] === 401 && !empty($resAnonListe['json']['error']), 'Auteurfavoris::Liste hors connexion -> 401');

// Liste authentifiée avec suggestions filtrées
$mockFetchAll = array((object) array('ID_AUTEUR' => 5, 'PSEUDO' => 'Franquin', 'NOM' => 'Franquin', 'PRENOM' => 'André'));
Useralbum::$suggestions = array(
    (object) array('id_auteur' => 5, 'pseudo' => 'Franquin', 'score' => 12),
    (object) array('id_auteur' => 6, 'pseudo' => '<indéterminé>', 'score' => 9),
    (object) array('id_auteur' => 7, 'pseudo' => 'Collectif', 'score' => 8),
    (object) array('id_auteur' => 8, 'pseudo' => 'Uderzo', 'score' => 7.5),
);
$resListe = callAuteurFav('Liste', 'GET', array(), 12);
assert74($resListe['status'] === 200 && $resListe['json']['max'] === 20, 'Auteurfavoris::Liste -> 200 et max=20');
assert74(count($resListe['json']['auteurs']) === 1 && $resListe['json']['auteurs'][0]['pseudo'] === 'Franquin', 'Auteurfavoris::Liste retourne auteurs suivis');
assert74(count($resListe['json']['suggestions']) === 1 && $resListe['json']['suggestions'][0]['pseudo'] === 'Uderzo', 'Auteurfavoris::Liste exclut déjà suivis et placeholders');

// Save / majListAuteur sécurité (401, 405 GET, 403 sans CSRF, 200 avec CSRF)
assert74(callAuteurFav('Save', 'POST', array('csrf_token' => $csrf), 0)['status'] === 401, 'Auteurfavoris::Save déconnecté -> 401');
assert74(callAuteurFav('Save', 'GET', array(), 12)['status'] === 405, 'Auteurfavoris::Save en GET -> 405');
assert74(callAuteurFav('Save', 'POST', array('author_ids' => array(8)), 12)['status'] === 403, 'Auteurfavoris::Save sans CSRF -> 403');
assert74(callAuteurFav('majListAuteur', 'POST', array('csrf_token' => 'faux', 'author_ids' => array(8)), 12)['status'] === 403, 'Auteurfavoris::majListAuteur CSRF invalide -> 403');

$mockFetchAll = array((object) array('ID_AUTEUR' => 8, 'PSEUDO' => 'Uderzo', 'NOM' => '', 'PRENOM' => ''));
$resSaveOk = callAuteurFav('Save', 'POST', array('csrf_token' => $csrf, 'author_ids' => array('8', '9')), 12);
assert74($resSaveOk['status'] === 200 && !empty($resSaveOk['json']['ok']) && $resSaveOk['json']['count'] === 2, 'Auteurfavoris::Save POST + CSRF valide -> 200 {ok:true, count:2}');

$resSupp = callAuteurFav('suppAuteur', 'GET', array(), 12);
assert74($resSupp['status'] === 405, 'Auteurfavoris::suppAuteur -> 405');

// Index POST sans CSRF -> 403 + message erreur ; avec CSRF -> saved=true
$resIdxBad = callAuteurFav('Index', 'POST', array('txtAuteurId' => array(8)), 12);
assert74($resIdxBad['status'] === 403 && !empty($resIdxBad['view']->erreur), 'Auteurfavoris::Index POST sans CSRF -> 403');
$resIdxOk = callAuteurFav('Index', 'POST', array('csrf_token' => $csrf, 'txtAuteurId' => array(8)), 12);
assert74($resIdxOk['status'] === 200 && !empty($resIdxOk['view']->saved) && strpos($resIdxOk['body'], 'csrf_token') !== false, 'Auteurfavoris::Index POST + CSRF valide -> sauvegarde et formulaire CSRF');

// -----------------------------------------------------------------------------
// 5. Rendu monactu.phtml : onglets, Réglages, modale, groupement FR, état vide, XSS
// -----------------------------------------------------------------------------
function renderMonactu(array $vars)
{
    global $phpErrors;
    $phpErrors = array();
    $_SERVER['REQUEST_URI'] = '/macollection/monactu';
    $view = new Issue74View();
    foreach ($vars as $k => $v) {
        $view->$k = $v;
    }
    ob_start();
    require BDO_DIR . 'mvc/views/views_controllers/macollection/monactu.phtml';
    return array('html' => ob_get_clean(), 'errors' => $phpErrors);
}

$futureIso = date('Y-m-d', strtotime('+20 days'));
$pastIso = date('Y-m-d', strtotime('-10 days'));
$sampleTomes = array(
    (object) array(
        'ID_TOME' => 11, 'ID_EDITION' => 21, 'ID_SERIE' => 31,
        'TITRE_TOME' => 'Sortie "<script>alert(1)</script>"',
        'NOM_SERIE' => 'Série Actu', 'NUM_TOME' => '4', 'IMG_COUV' => '11.jpg',
        'DTE_PARUTION' => $futureIso, 'FLG_INT_TOME' => 'N', 'FLG_TYPE_TOME' => 0,
        'ID_SCENAR' => 1, 'scpseudo' => 'Scénar', 'ID_DESSIN' => 2, 'depseudo' => 'Dessin',
    ),
    (object) array(
        'ID_TOME' => 12, 'ID_EDITION' => 22, 'ID_SERIE' => 31,
        'TITRE_TOME' => 'Parution récente',
        'NOM_SERIE' => 'Série Actu', 'NUM_TOME' => '3', 'IMG_COUV' => '12.jpg',
        'DTE_PARUTION' => $pastIso, 'FLG_INT_TOME' => 'O', 'FLG_TYPE_TOME' => 0,
        'ID_SCENAR' => 1, 'scpseudo' => 'Scénar', 'ID_DESSIN' => 1, 'depseudo' => 'Scénar',
    ),
    (object) array(
        'ID_TOME' => 13, 'ID_EDITION' => 23, 'ID_SERIE' => 32,
        'TITRE_TOME' => 'Date nulle',
        'NOM_SERIE' => 'Série Sans Date', 'NUM_TOME' => '1', 'IMG_COUV' => '',
        'DTE_PARUTION' => '0000-00-00', 'FLG_INT_TOME' => 'N', 'FLG_TYPE_TOME' => 1,
        'ID_SCENAR' => 0, 'scpseudo' => '', 'ID_DESSIN' => 0, 'depseudo' => '',
    ),
);

$resActu = renderMonactu(array(
    'mode' => 1,
    'nb_mois' => 0,
    'page' => 1,
    'per_page' => 24,
    'has_next' => true,
    'nb_auteurs_favoris' => 3,
    'dbs_tome' => (object) array('a_dataQuery' => $sampleTomes),
));

assert74($resActu['errors'] === array(), 'monactu.phtml rendu nominal sans warning PHP (' . implode('; ', $resActu['errors']) . ')');
assert74(strpos($resActu['html'], '<script>alert(1)</script>') === false, 'monactu.phtml échappe les titres XSS');
assert74(strpos($resActu['html'], '01/01/1970') === false, 'monactu.phtml ne produit jamais 01/01/1970 sur 0000-00-00');
assert74(strpos($resActu['html'], 'Mes séries') !== false && strpos($resActu['html'], 'Mes auteurs favoris') !== false && strpos($resActu['html'], 'Intégrales &amp; Coffrets') !== false, 'monactu.phtml affiche les 3 onglets');
assert74(strpos($resActu['html'], 'actuSettingsBtn') !== false && strpos($resActu['html'], 'actuSettingsPanel') !== false, 'monactu.phtml affiche le bouton Réglages et son popover');
assert74(strpos($resActu['html'], 'actuAuthorsDialog') !== false && strpos($resActu['html'], '(3)') !== false, 'monactu.phtml affiche la modale dialog et le compteur (3)');
assert74(strpos($resActu['html'], 'À paraître') !== false && strpos($resActu['html'], 'Parus récemment') !== false && strpos($resActu['html'], 'Date à confirmer') !== false, 'monactu.phtml distingue À paraître, Parus récemment et Date à confirmer');
assert74(strpos($resActu['html'], 'Suivant →') !== false, 'monactu.phtml affiche la pagination Suivant quand has_next=true');

// État vide guidé sur Mes auteurs favoris (mode=2, nb_auteurs_favoris=0)
$resFavEmpty = renderMonactu(array(
    'mode' => 2,
    'nb_mois' => 0,
    'page' => 1,
    'per_page' => 24,
    'has_next' => false,
    'nb_auteurs_favoris' => 0,
    'dbs_tome' => (object) array('a_dataQuery' => array()),
));
assert74(strpos($resFavEmpty['html'], 'Aucun auteur favori suivi') !== false && strpos($resFavEmpty['html'], 'Choisir mes auteurs favoris') !== false, 'monactu.phtml affiche l\'état vide guidé sur Mes auteurs favoris');

// -----------------------------------------------------------------------------
// 6. Intégration contrôleur Macollection::monActu() (défaut, cookies, whitelists, pagination has_next)
// -----------------------------------------------------------------------------
function callMonActu(array $get = array(), array $cookie = array(), array $tomeRows = array(), int $favCount = 3)
{
    global $phpErrors, $mockTomeLoads, $mockTomeRows, $mockFetchObj;
    $phpErrors = array();
    $mockTomeLoads = array();
    $mockTomeRows = $tomeRows;
    $mockFetchObj = (object) array('NBR' => $favCount);
    $_SESSION = array('userConnect' => (object) array('user_id' => 12));
    $_SERVER = array('REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/macollection/monactu');
    $_GET = $get;
    $_COOKIE = $cookie;
    $c = new Macollection();
    $c->view = new Issue74View();
    $c->view->fichier = 'macollection/monactu';
    $c->monActu();
    return array(
        'view' => $c->view,
        'where' => $mockTomeLoads[0] ?? '',
        'errors' => $phpErrors,
    );
}

$actuDefault = callMonActu();
assert74($actuDefault['errors'] === array(), 'Macollection::monActu() défaut sans warning PHP (' . implode('; ', $actuDefault['errors']) . ')');
assert74($actuDefault['view']->mode === 1 && $actuDefault['view']->nb_mois === 0 && $actuDefault['view']->per_page === 24, 'Macollection::monActu() défaut mode=1, nb_mois=0, per_page=24');
assert74($actuDefault['view']->nb_auteurs_favoris === 3, 'Macollection::monActu() transmet nb_auteurs_favoris');
assert74(strpos($actuDefault['where'], 'LIMIT 0, 25') !== false, 'Macollection::monActu() charge perPage + 1 (25) pour détecter has_next');

$actuCookieNew = callMonActu(array(), array('monactu_nb_mois' => '6'));
assert74($actuCookieNew['view']->nb_mois === 6, 'Macollection::monActu() lit le cookie monactu_nb_mois');

$actuCookieLegacy = callMonActu(array(), array('actu_nb_mois' => '3'));
assert74($actuCookieLegacy['view']->nb_mois === 3, 'Macollection::monActu() lit le cookie de secours actu_nb_mois');

$actuInvalid = callMonActu(array('mode' => '99', 'nb_mois' => '99', 'page' => '2'));
assert74($actuInvalid['view']->mode === 1 && $actuInvalid['view']->nb_mois === 0, 'Macollection::monActu() rejette mode/nb_mois hors liste blanche');
assert74(strpos($actuInvalid['where'], 'LIMIT 24, 25') !== false, 'Macollection::monActu() page 2 utilise offset=24 (sans décalage)');

$twentyFiveRows = array_fill(0, 25, $sampleTomes[0]);
$actuNext = callMonActu(array(), array(), $twentyFiveRows);
assert74($actuNext['view']->has_next === true && count($actuNext['view']->dbs_tome->a_dataQuery) === 24, 'Macollection::monActu() découpe à 24 et met has_next=true si 25 résultats');

$twentyFourRows = array_fill(0, 24, $sampleTomes[0]);
$actuLast = callMonActu(array(), array(), $twentyFourRows);
assert74($actuLast['view']->has_next === false && count($actuLast['view']->dbs_tome->a_dataQuery) === 24, 'Macollection::monActu() met has_next=false si <= 24 résultats');

echo "$checks contrôles, $failures échec(s).\n";
exit($failures ? 1 : 0);
