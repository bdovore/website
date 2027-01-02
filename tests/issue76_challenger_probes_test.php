<?php
/**
 * Gate 2 Challenger Probes (#71-#76) :
 * - Polarité booléenne & cohérence des filtres (#75)
 * - Compatibilité différentielle API mobile (Getjson / Useralbum / Tome)
 * - Frontières XSS / CSRF / Auth (401, 403, 405) sur toutes les vues & mutations
 * - Cas limites, collections vides, dates nulles/malformées, PHP 8.3+ TypeErrors, hygiène V2
 *
 * Exécution : php -d xdebug.mode=off tests/issue76_challenger_probes_test.php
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
$findings = array();
$phpErrors = array();

set_error_handler(function ($severity, $message, $file, $line) use (&$phpErrors) {
    $phpErrors[] = "PHP($severity): $message ($file:$line)";
    return true;
});

function probe($condition, $message, $findingTag = null)
{
    global $checks, $failures, $findings;
    $checks++;
    if (!$condition) {
        $failures++;
        fwrite(STDERR, "ECHEC PROBE: $message\n");
        if ($findingTag !== null) {
            $findings[] = $findingTag . ': ' . $message;
        }
    }
}

require_once BDO_DIR . 'inc/account_security.php';
require_once BDO_DIR . 'inc/util.inc.php';
require_once BDO_DIR . 'inc/function.inc.php';
require_once BDO_DIR . 'library/Bdo/Input.php';
require_once BDO_DIR . 'library/Bdo/Date.php';

// -----------------------------------------------------------------------------
// Infrastructure DB factice + SQLite in-memory pour probes différentielles
// -----------------------------------------------------------------------------
$capturedQueries = array();
$sqlite = null;
$mockDbMode = 'capture'; // 'capture' | 'sqlite_notes' | 'sqlite_collection'

function Db_Escape_String($v)
{
    if (!is_string($v) && !is_numeric($v) && $v !== null) {
        throw new TypeError('Db_Escape_String() expects string, ' . gettype($v) . ' given');
    }
    return addslashes((string) $v);
}

class FakeMysqlResult
{
    public $rows = array();
    public $idx = 0;
    public $num_rows = 0;
    public function __construct(array $rows)
    {
        $this->rows = array_values($rows);
        $this->num_rows = count($this->rows);
    }
}

function Db_query($q)
{
    global $capturedQueries, $sqlite, $mockDbMode;
    $capturedQueries[] = $q;
    if ($sqlite !== null && ($mockDbMode === 'sqlite_notes' || $mockDbMode === 'sqlite_collection')) {
        $stmt = $sqlite->query($q);
        if ($stmt === false) {
            if (stripos($q, 'countofalb') !== false) {
        return new FakeMysqlResult(array((object) array('countofedition' => 0, 'countofserie' => 0, 'countofalb' => 0)));
    }
    return new FakeMysqlResult(array());
        }
        $rows = $stmt->fetchAll(PDO::FETCH_OBJ);
        return new FakeMysqlResult($rows);
    }
    if (stripos($q, 'countofalb') !== false) {
        return new FakeMysqlResult(array((object) array('countofedition' => 0, 'countofserie' => 0, 'countofalb' => 0)));
    }
    return new FakeMysqlResult(array());
}

function Db_fetch_object($res)
{
    if ($res instanceof FakeMysqlResult) {
        if ($res->idx < count($res->rows)) {
            return $res->rows[$res->idx++];
        }
        return false;
    }
    return false;
}

function Db_fetch_array($res, $type = 1)
{
    $obj = Db_fetch_object($res);
    return $obj ? (array) $obj : false;
}

function Db_fetch_all_obj($res, $key = '')
{
    $out = array();
    while ($obj = Db_fetch_object($res)) {
        if ($key !== '') {
            $out[$obj->$key] = $obj;
        } else {
            $out[] = $obj;
        }
    }
    return $out;
}

function Db_free_result($res) {}

function Db_affected_rows()
{
    return 1;
}

function Db_CountRow($q)
{
    global $capturedQueries;
    $capturedQueries[] = '[COUNT] ' . $q;
    return MockStore::$countRowValue;
}

class MockStore
{
    public static $countRowValue = 0;
    public static $tomeRows = array();
    public static $tomeQueries = array();
    public static $useralbumRows = array();
    public static $useralbumDeleted = 0;
    public static $exclusionsSeries = array();
    public static $exclusionsWrites = 0;
    public static $listAutRows = array();
    public static $listAutCount = 0;
    public static $auteurFavoris = array();
    public static $statByGenre = array();
    public static $statByEditeur = array();
    public static $statByNotes = array();
}

class Bdo_Db_Line
{
    public $dbSelect;
    public $error = '';
    public static $nextDeleteError = '';
    public static $nextDeleteResult = true;
    public function __construct($table = null, $data = array()) {}
    public function set_dataPaste($data) {}
    public function update() {}
    public function delete()
    {
        if ($this instanceof Useralbum) {
            MockStore::$useralbumDeleted++;
            $this->error = self::$nextDeleteError;
            return self::$nextDeleteResult;
        }
    }
    public function load($mode = 'c', $where = '')
    {
        if (static::class === 'Tome') {
            MockStore::$tomeQueries[] = $where;
            $res = (object) array('a_dataQuery' => MockStore::$tomeRows, 'nbLineResult' => count(MockStore::$tomeRows));
            $this->dbSelect = $res;
            return $res;
        }
        $res = (object) array('a_dataQuery' => MockStore::$useralbumRows, 'nbLineResult' => count(MockStore::$useralbumRows));
        $this->dbSelect = $res;
        return $res;
    }
}

class User
{
    public $LAST_UPDATE = '2027-01-01 10:00:00';
    public $OPEN_COLLEC = 'Y';
    public $EXPLICIT_CONTENT = '0';
    public static function minAccesslevel($level)
    {
        return !empty($_SESSION['userConnect']->user_id);
    }
    public function set_dataPaste($data) {}
    public function load() {}
    public function update() {}
}

Bdo_Cfg::setVar('user', new User());
Bdo_Cfg::setVar('explicit', true);

require_once BDO_DIR . 'mvc/models/Users_exclusions.php';
require_once BDO_DIR . 'mvc/models/Tome.php';
require_once BDO_DIR . 'mvc/models/Useralbum.php';
require_once BDO_DIR . 'mvc/models/Users_list_aut.php';
require_once BDO_DIR . 'mvc/models/CollectionStats.php';

class ProbeView extends stdClass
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
    public function addCssFile($file) {}
    public function addJavascriptFile($file) {}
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
        if (strtolower($name) === 'ficheauteur') {
            require_once BDO_DIR . 'mvc/views/helpers/ficheauteur.php';
            return new FicheAuteur();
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
    public $Useralbum;
    public $Users_exclusions;
    public $Users_list_aut;
    public $CollectionStats;
    public $Tome;
    public $User;
    public $Edition;

    public function loadModel($name)
    {
        if ($name === 'Useralbum') {
            $this->$name = new class extends Useralbum {
                public function optionsExemplaire(int $userId): array { return array(); }
                public function conditionsExemplaire(array $filters, array $options): string { return ''; }
                public function load($mode = 'c', $where = '') {
                    return (object) array('a_dataQuery' => MockStore::$useralbumRows);
                }
                public function isSerieInCollection($id_serie, $user_id) { return 2; }
                public function getStatByGenre($user_id) { return MockStore::$statByGenre; }
                public function getStatByEditeur($user_id) { return MockStore::$statByEditeur; }
                public function getAuteurFavoris($user_id) { return MockStore::$auteurFavoris; }
                public function getStatByNotes($user_id) { return MockStore::$statByNotes; }
            };
            return;
        }
        $this->$name = new $name();
    }
}

require_once BDO_DIR . 'mvc/controllers/Macollection.php';
require_once BDO_DIR . 'mvc/controllers/Getjson.php';
require_once BDO_DIR . 'mvc/controllers/Auteurfavoris.php';

$persistedAdminCsrf = null;

function runMacollection($methodName, $httpMethod = 'GET', array $get = array(), array $post = array(), $userId = 7, $requestUri = null)
{
    global $phpErrors, $persistedAdminCsrf;
    $phpErrors = array();
    http_response_code(200);
    if (isset($_SESSION['admin_csrf'])) {
        $persistedAdminCsrf = $_SESSION['admin_csrf'];
    }
    $_SESSION = $userId ? array('userConnect' => (object) array('user_id' => $userId)) : array();
    if ($userId && $persistedAdminCsrf !== null) {
        $_SESSION['admin_csrf'] = $persistedAdminCsrf;
    }
    $_SERVER = array(
        'REQUEST_METHOD' => $httpMethod,
        'REQUEST_URI' => $requestUri ?? ('/macollection/' . strtolower($methodName) . ($get ? '?' . http_build_query($get) : '')),
    );
    $_GET = $get;
    $_POST = $post;
    $_COOKIE = array();

    $c = new Macollection();
    $c->view = new ProbeView();
    $c->view->fichier = 'macollection/' . strtolower($methodName);

    ob_start();
    $c->$methodName();
    $echoed = ob_get_clean();

    return array(
        'status' => http_response_code(),
        'body' => $c->view->corps !== '' ? $c->view->corps : $echoed,
        'json' => json_decode($c->view->corps, true),
        'view' => $c->view,
        'errors' => $phpErrors,
    );
}

function runGetjson(array $get = array(), $userId = 7)
{
    global $phpErrors;
    $phpErrors = array();
    http_response_code(200);
    $_SESSION = $userId ? array('userConnect' => (object) array('user_id' => $userId)) : array();
    $_SERVER = array('REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/getjson');
    $_GET = $get + array('compress' => 0);
    $_POST = array();

    $c = new GetJSON();
    $c->view = new ProbeView();
    $c->view->fichier = 'getjson/index';
    $c->Index();

    return array(
        'status' => http_response_code(),
        'body' => $c->view->corps,
        'json' => json_decode($c->view->corps, true),
        'errors' => $phpErrors,
    );
}

function runAuteurfavoris($methodName, $httpMethod = 'GET', array $post = array(), $userId = 7)
{
    global $phpErrors;
    $phpErrors = array();
    http_response_code(200);
    if ($userId && empty($_SESSION['userConnect'])) {
        $_SESSION['userConnect'] = (object) array('user_id' => $userId);
    } elseif (!$userId) {
        $_SESSION = array();
    }
    $_SERVER = array('REQUEST_METHOD' => $httpMethod, 'REQUEST_URI' => '/Auteurfavoris/' . strtolower($methodName));
    $_GET = array();
    $_POST = $post;

    $c = new Auteurfavoris();
    $c->view = new ProbeView();
    $c->view->fichier = 'auteurfavoris/' . strtolower($methodName);
    $c->$methodName();

    return array(
        'status' => http_response_code(),
        'body' => $c->view->corps,
        'json' => json_decode($c->view->corps, true),
        'errors' => $phpErrors,
    );
}

// =============================================================================
// 1. Polarité booléenne & cohérence des filtres (#75)
// =============================================================================
$exModel = new Users_exclusions();
$tomeModel = new Tome();

// 1a. Comparaison directe des prédicats SQL pour hide_wishlist=1 vs 0 vs flg_achat legacy
// Règle attendue :
//   - Quand la wishlist est MASQUÉE (hide_wishlist=1 / includeAchat=0 / flg_achat=0) :
//       les albums en wishlist (flg_achat='O') comptent comme possédés => PAS de restriction `ua.flg_achat = 'N'` dans le NOT EXISTS.
//   - Quand la wishlist est INCLUSE dans les manquants (hide_wishlist=0 / includeAchat=1 / flg_achat=1) :
//       seuls les achats effectifs (flg_achat='N') comptent => `ua.flg_achat = 'N'` DOIT être présent dans le NOT EXISTS.
$capturedQueries = array();
$exModel->getListSerieToComplete(7, true);  // include wishlist in missing
$sqlSeriesInclude = end($capturedQueries);
$exModel->getListSerieToComplete(7, false); // hide wishlist from missing
$sqlSeriesHide = end($capturedQueries);

MockStore::$tomeQueries = array();
$tomeModel->getListAlbumToComplete(7, 10, false); // include wishlist in missing
$sqlAlbumsInclude = end(MockStore::$tomeQueries);
$tomeModel->getListAlbumToComplete(7, 10, true);  // hide wishlist from missing
$sqlAlbumsHide = end(MockStore::$tomeQueries);

$capturedQueries = array();
$tomeModel->getNbAlbumToComplete(7, 0, false);
$sqlNbInclude = end($capturedQueries);
$tomeModel->getNbAlbumToComplete(7, 0, true);
$sqlNbHide = end($capturedQueries);

// Helper : extrait la clause NOT EXISTS (users_album) finale (celle qui décide si un tome en wishlist est considéré manquant)
function extractAlbumNotExistsSql($sql)
{
    if (preg_match('/NOT EXISTS\s*\(\s*SELECT NULL\s+FROM users_album ua\s+INNER JOIN bd_edition en ON ua\.id_edition=en\.id_edition\s+WHERE\s+ua\.user_id = 7\s+AND (?:bd_tome|t)\.id_tome=en\.id_tome[^)]*\)/is', $sql, $m)) {
        return $m[0];
    }
    return '';
}

probe(strpos(extractAlbumNotExistsSql($sqlSeriesInclude), "ua.flg_achat = 'N'") !== false, 'Users_exclusions::getListSerieToComplete(true) restreint NOT EXISTS à ua.flg_achat = N');
probe(extractAlbumNotExistsSql($sqlSeriesHide) !== '' && strpos(extractAlbumNotExistsSql($sqlSeriesHide), "ua.flg_achat = 'N'") === false, 'Users_exclusions::getListSerieToComplete(false) exclut wishlist du NOT EXISTS');
probe(strpos(extractAlbumNotExistsSql($sqlAlbumsInclude), "ua.flg_achat = 'N'") !== false && strpos(extractAlbumNotExistsSql($sqlNbInclude), "ua.flg_achat = 'N'") !== false, 'Tome::getListAlbumToComplete/getNbAlbumToComplete(false) restreint NOT EXISTS à ua.flg_achat = N');
probe(extractAlbumNotExistsSql($sqlAlbumsHide) !== '' && strpos(extractAlbumNotExistsSql($sqlAlbumsHide), "ua.flg_achat = 'N'") === false && extractAlbumNotExistsSql($sqlNbHide) !== '' && strpos(extractAlbumNotExistsSql($sqlNbHide), "ua.flg_achat = 'N'") === false, 'Tome::getListAlbumToComplete/getNbAlbumToComplete(true) exclut wishlist du NOT EXISTS');

// 1b. Getjson::Albummanquant (liste séries vs id_serie vs mode=all) pour includeAchat=1 vs 0
$capturedQueries = array();
MockStore::$tomeQueries = array();
runGetjson(array('data' => 'Albummanquant', 'includeAchat' => '1'));
$gjSeriesInc = end($capturedQueries);
runGetjson(array('data' => 'Albummanquant', 'id_serie' => '10', 'includeAchat' => '1'));
$gjAlbumsInc = end(MockStore::$tomeQueries);
runGetjson(array('data' => 'Albummanquant', 'mode' => 'all', 'includeAchat' => '1'));
$gjAllInc = end(MockStore::$tomeQueries);
$gjAllCountInc = end($capturedQueries);

probe(
    strpos(extractAlbumNotExistsSql($gjSeriesInc), "ua.flg_achat = 'N'") !== false
    && strpos(extractAlbumNotExistsSql($gjAlbumsInc), "ua.flg_achat = 'N'") !== false
    && strpos(extractAlbumNotExistsSql($gjAllInc), "ua.flg_achat = 'N'") !== false
    && strpos(extractAlbumNotExistsSql($gjAllCountInc), "ua.flg_achat = 'N'") !== false,
    'Getjson::Albummanquant includeAchat=1 cohérent entre liste séries, détail série, mode=all et nbmanquant'
);

$capturedQueries = array();
MockStore::$tomeQueries = array();
runGetjson(array('data' => 'Albummanquant', 'includeAchat' => '0'));
$gjSeriesHide = end($capturedQueries);
runGetjson(array('data' => 'Albummanquant', 'id_serie' => '10', 'includeAchat' => '0'));
$gjAlbumsHide = end(MockStore::$tomeQueries);
runGetjson(array('data' => 'Albummanquant', 'mode' => 'all', 'includeAchat' => '0'));
$gjAllHide = end(MockStore::$tomeQueries);
$gjAllCountHide = end($capturedQueries);

probe(
    extractAlbumNotExistsSql($gjSeriesHide) !== '' && strpos(extractAlbumNotExistsSql($gjSeriesHide), "ua.flg_achat = 'N'") === false
    && extractAlbumNotExistsSql($gjAlbumsHide) !== '' && strpos(extractAlbumNotExistsSql($gjAlbumsHide), "ua.flg_achat = 'N'") === false
    && extractAlbumNotExistsSql($gjAllHide) !== '' && strpos(extractAlbumNotExistsSql($gjAllHide), "ua.flg_achat = 'N'") === false
    && extractAlbumNotExistsSql($gjAllCountHide) !== '' && strpos(extractAlbumNotExistsSql($gjAllCountHide), "ua.flg_achat = 'N'") === false,
    'Getjson::Albummanquant includeAchat=0 cohérent entre liste séries, détail série, mode=all et nbmanquant'
);

// 1c. Macollection::serieComplete avec hide_wishlist=1, hide_wishlist=0, flg_achat=0, flg_achat=1
foreach (array(
    array('get' => array('hide_wishlist' => '1'), 'expectHide' => true, 'label' => 'hide_wishlist=1'),
    array('get' => array('hide_wishlist' => '0'), 'expectHide' => false, 'label' => 'hide_wishlist=0'),
    array('get' => array('flg_achat' => '0'), 'expectHide' => true, 'label' => 'legacy flg_achat=0'),
    array('get' => array('flg_achat' => '1'), 'expectHide' => false, 'label' => 'legacy flg_achat=1'),
) as $case) {
    $capturedQueries = array();
    $res = runMacollection('serieComplete', 'GET', $case['get']);
    $seriesSql = '';
    foreach ($capturedQueries as $q) {
        if (strpos($q, 'user_serie') !== false) {
            $seriesSql = $q;
            break;
        }
    }
    $hasSeriesRestriction = preg_match('/NOT EXISTS\s*\(\s*SELECT NULL\s+FROM users_album ua.*?ua\.flg_achat\s*=\s*\'N\'/is', $seriesSql) === 1;
    probe(
        $hasSeriesRestriction === !$case['expectHide'] && (int) $res['view']->hide_wishlist === ($case['expectHide'] ? 1 : 0),
        "Macollection::serieComplete ({$case['label']}) : liste séries cohérente avec hide_wishlist"
    );
}

// =============================================================================
// 2. Compatibilité différentielle API Mobile (Getjson / Useralbum / Tome)
// =============================================================================
// 2a. Getjson::Useractu ($perPage = null) vs Macollection::monActu ($perPage = 24, $extra = 1)
MockStore::$tomeQueries = array();
runGetjson(array('data' => 'Useractu', 'nb_mois' => '0', 'page' => '1'));
$actuMobile0 = end(MockStore::$tomeQueries);
runGetjson(array('data' => 'Useractu', 'nb_mois' => '1', 'page' => '2'));
$actuMobile1 = end(MockStore::$tomeQueries);
probe(strpos($actuMobile0, 'LIMIT 0, 100') !== false, 'Getjson::Useractu nb_mois=0 conserve LIMIT 0, 100');
probe(strpos($actuMobile1, 'LIMIT 20, 20') !== false, 'Getjson::Useractu nb_mois=1 page=2 conserve LIMIT 20, 20');

MockStore::$tomeQueries = array();
runMacollection('monActu', 'GET', array('page' => '1'));
$actuWeb1 = end(MockStore::$tomeQueries);
runMacollection('monActu', 'GET', array('page' => '2'));
$actuWeb2 = end(MockStore::$tomeQueries);
probe(strpos($actuWeb1, 'LIMIT 0, 25') !== false, 'Macollection::monActu page=1 utilise LIMIT 0, 25 (extra=1)');
probe(strpos($actuWeb2, 'LIMIT 24, 25') !== false, 'Macollection::monActu page=2 utilise LIMIT 24, 25 sans saut ni doublon');

// 2b. Getjson::listTomesExclus rétrocompatibilité (sans vs avec with_details=1)
$capturedQueries = array();
runGetjson(array('data' => 'ListTomesExclus', 'id_serie' => '42'));
$qExcluLegacy = end($capturedQueries);
runGetjson(array('data' => 'ListTomesExclus', 'id_serie' => '42', 'with_details' => '1'));
$qExcluDetails = end($capturedQueries);
probe(strpos($qExcluLegacy, 'select id_tome') !== false, 'Getjson::ListTomesExclus sans with_details garde la requête plate legacy');
probe(strpos($qExcluDetails, 't.TITRE') !== false && strpos($qExcluDetails, 'ue.id_tome > 0') !== false, 'Getjson::ListTomesExclus with_details=1 renvoie les détails tomes');

// 2c. Getjson::CollectionStat & Useralbum::getStatByNotes vs CollectionStats quand note = 0 existe en base
MockStore::$statByGenre = array((object) array('ID_GENRE' => 1, 'libelle' => 'SF', 'nbtome' => 5));
MockStore::$statByEditeur = array((object) array('id_editeur' => 2, 'nom' => 'Dargaud', 'nbtome' => 4));
MockStore::$auteurFavoris = array((object) array('id_auteur' => 3, 'pseudo' => 'Moebius', 'score' => 6.5));
MockStore::$statByNotes = array(array('note' => 1, 'nbnotes' => 0), (object) array('note' => 8, 'nbnotes' => 2));
foreach (array('genre', 'editeur', 'auteur', 'note') as $byKind) {
    $rStat = runGetjson(array('data' => 'CollectionStat', 'by' => $byKind));
    probe($rStat['status'] === 200 && is_array($rStat['json']) && !empty($rStat['json']), "Getjson::CollectionStat by=$byKind retourne JSON valide");
}
$rStatUnauth = runGetjson(array('data' => 'CollectionStat', 'by' => 'genre'), 0);
probe($rStatUnauth['body'] === '', 'Getjson::CollectionStat non authentifié ne divulgue rien');

$sqlite = new PDO('sqlite::memory:');
$sqlite->exec('CREATE TABLE users_album (user_id INT, id_edition INT, flg_achat TEXT, FLG_LU TEXT, flg_tete TEXT, flg_dedicace TEXT, FLG_NUM TEXT, flg_pret TEXT, flg_cadeau TEXT)');
$sqlite->exec('CREATE TABLE bd_edition (ID_EDITION INT, ID_TOME INT)');
$sqlite->exec('CREATE TABLE bd_tome (ID_TOME INT, ID_SERIE INT)');
$sqlite->exec('CREATE TABLE bd_serie (ID_SERIE INT, ID_GENRE INT)');
$sqlite->exec('CREATE TABLE bd_genre (ID_GENRE INT, ORIGINE TEXT)');
$sqlite->exec('CREATE TABLE users_comment (user_id INT, id_tome INT, note INT)');
$sqlite->exec('INSERT INTO users_comment (user_id, id_tome, note) VALUES (7, 1, 0), (7, 2, 8), (7, 3, 8)');

$mockDbMode = 'sqlite_notes';
$statsModel = new CollectionStats();
$uaReal = new Useralbum();
$detailWithZero = $statsModel->getDetaillees(7, false);
$notesChartWithZero = $uaReal->getStatByNotes(7);
$mockDbMode = 'capture';

$countNote8 = 0;
foreach ($notesChartWithZero as $entry) {
    $entryArr = (array) $entry;
    if ((int) $entryArr['note'] === 8) {
        $countNote8 = (int) $entryArr['nbnotes'];
    }
}
probe(
    $detailWithZero['nb_notes'] === 2 && $detailWithZero['moyenne_note'] === 8.0 && $countNote8 === 2,
    "Cohérence notes CollectionStats (nb_notes={$detailWithZero['nb_notes']}, avg={$detailWithZero['moyenne_note']}) vs Useralbum::getStatByNotes (note 8 count={$countNote8}) quand une ligne NOTE=0 existe",
    'BUG #73 / Useralbum::getStatByNotes'
);

// 2d. Useralbum::getUserAuteur & getStatistiques('auteur') : Para-BD on/off, travail=[], rôle contradictoire, parité compteurs
$uaProbe = new Useralbum();
$noParabdScript = '
define("BDO_DIR", "' . addslashes(BDO_DIR) . '");
define("DS", DIRECTORY_SEPARATOR);
define("BDO_PARABD_ENABLED", false);
require_once BDO_DIR . "inc/util.inc.php";
class Bdo_Db_Line { public function __construct($t = null, $d = array()) {} }
$captured = array();
function Db_query($q) { global $captured; $captured[] = $q; return false; }
function Db_fetch_all_obj($r, $k = "") { return array(); }
function Db_CountRow($q) { global $captured; $captured[] = $q; return 0; }
function Db_Escape_String($v) { return addslashes((string) $v); }
require_once BDO_DIR . "mvc/models/Useralbum.php";
$ua = new Useralbum();
$ua->getUserAuteur(7, 1, 24, "", "Tous", array("Scénariste", "Dessinateur", "Coloriste", "Sculpteur"));
$qAut = end($captured);
$ua->getStatistiques(7, "auteur", "", "Tous", array("Scénariste", "Dessinateur", "Coloriste", "Sculpteur"));
$qStat = end($captured);
$parabdOnly = $ua->getUserAuteur(7, 1, 24, "", "Para-BD", array("Sculpteur"));
echo json_encode(array(
    "autNoParabd" => strpos($qAut, "users_parabd") === false,
    "statNoParabd" => strpos($qStat, "users_parabd") === false,
    "parabdOnlyEmpty" => $parabdOnly === array(),
));
';
$noParabdOut = shell_exec(escapeshellarg(PHP_BINARY) . ' -d xdebug.mode=off -r ' . escapeshellarg($noParabdScript));
$noParabdRes = json_decode((string) $noParabdOut, true);
probe(!empty($noParabdRes['autNoParabd']) && !empty($noParabdRes['statNoParabd']), 'Para-BD désactivé : getUserAuteur et getStatistiques n\'interrogent pas users_parabd');
probe(!empty($noParabdRes['parabdOnlyEmpty']), 'Para-BD désactivé + rayon Para-BD retourne []');

$parabdVisibleFlag = true;
probe($uaProbe->getUserAuteur(7, 1, 24, '', 'Tous', array()) === array(), 'travail=[] retourne [] sans requête SQL');
probe($uaProbe->getStatistiques(7, 'auteur', '', 'Tous', array())['nbauteurs'] === 0, 'travail=[] retourne nbauteurs=0');
probe($uaProbe->getUserAuteur(7, 1, 24, '', 'Para-BD', array('Scénariste')) === array(), 'rayon=Para-BD + rôle BD-only (Scénariste) retourne []');
probe($uaProbe->getStatistiques(7, 'auteur', '', 'Para-BD', array('Scénariste'))['nbauteurs'] === 0, 'rayon=Para-BD + rôle BD-only retourne nbauteurs=0');

$capturedQueries = array();
$uaProbe->getUserAuteur(7, 1, 24, 'Dupuis', 'Tous', array('Scénariste', 'Sculpteur'), 'works_desc');
$qAutParabd = end($capturedQueries);
$uaProbe->getStatistiques(7, 'auteur', '', 'Tous', array('Scénariste', 'Sculpteur'), 'Dupuis');
$qStatParabd = end($capturedQueries);
probe(strpos($qAutParabd, 'users_parabd') !== false && strpos($qAutParabd, "pia.ROLE IN ('SCULPTOR')") !== false, 'Para-BD activé inclut users_parabd + rôle SCULPTOR');
// Vérifier que les deux requêtes utilisent la même sous-requête et le même WHERE auteur/recherche
$subStartA = strpos($qAutParabd, 'FROM (');
$subEndA = strpos($qAutParabd, 'GROUP BY auteur');
$subStartS = strpos($qStatParabd, 'FROM (');
probe(
    $subStartA !== false && $subStartS !== false
    && substr($qAutParabd, $subStartA, $subEndA - $subStartA) !== ''
    && strpos($qStatParabd, "pseudo NOT IN ('<n&b>','<indéterminé>','Collectif')") !== false
    && strpos($qStatParabd, "pseudo LIKE '%Dupuis%'") !== false,
    'Parité de filtrage entre getUserAuteur et getStatistiques("auteur")'
);

// =============================================================================
// 3. XSS, CSRF & Frontières d'authentification
// =============================================================================
$xss = '"><script>alert(1)</script><"';
$xssJs = '\';alert(1);//';

// 3a. XSS dans les vues #71-#75
MockStore::$useralbumRows = array((object) array(
    'ID_TOME' => 1, 'ID_EDITION' => 10, 'ID_SERIE' => 5,
    'TITRE_TOME' => $xss, 'NOM_SERIE' => $xss, 'NUM_TOME' => '1',
    'IMG_COUV' => '10.jpg', 'NOM_EDITION' => $xss, 'NOM_COLLECTION' => $xss,
    'scpseudo' => $xss, 'depseudo' => $xss, 'ID_SCENAR' => 1, 'ID_DESSIN' => 2,
    'DATE_AJOUT' => '2026-01-01 00:00:00', 'DATE_ACHAT' => '0000-00-00',
    'DTE_PARUTION' => '2099-05-01', 'cote' => '12', 'comment' => $xss,
    'NOM_PRET' => $xss, 'EMAIL_PRET' => $xss, 'FLG_ACHAT' => 'O',
    'FLG_PRET' => 'N', 'FLG_CADEAU' => 'N', 'FLG_LU' => 'N', 'FLG_TETE' => 'N',
    'FLG_DEDICACE' => 'N', 'FLG_NUM' => 'N', 'FLG_INT_TOME' => 'O', 'FLG_TYPE_TOME' => 1,
    'ETAGERE' => $xss, 'VENDEUR' => $xss, 'ETAT' => 5, 'FLG_A_VENDRE' => 'N',
    'FLG_TIRAGE_LIMITE' => 'N', 'NUM_EXEMPLAIRE' => '', 'NB_TIRAGE' => '', 'ORIGINE' => 'BD',
));
MockStore::$countRowValue = 1;

$resEtageresGrid = runMacollection('mesEtageres', 'GET', array('view' => 'grid', 'l_search' => $xss));
probe(strpos($resEtageresGrid['body'], '<script>alert(1)</script>') === false, 'mesEtageres (grille) échappe TITRE/NOM_SERIE/l_search XSS');

$resWishlistGrid = runMacollection('futursAchats', 'GET', array('view' => 'grid', 'l_search' => $xss));
probe(strpos($resWishlistGrid['body'], '<script>alert(1)</script>') === false, 'futursAchats (grille) échappe TITRE/NOM_SERIE/l_search XSS');

// Probe XSS sur URL de pagination quand nbpage > 1 et REQUEST_URI contient des guillemets/balises non encodés
MockStore::$countRowValue = 48; // 2 pages à length=24
$rawXssUri = '/macollection/mesauteurs?l_search=' . $xss;
$resAuteursPagXss = runMacollection('mesAuteurs', 'GET', array('l_search' => $xss), array(), 7, $rawXssUri);
probe(
    strpos($resAuteursPagXss['body'], '<script>alert(1)</script>') === false,
    'mesauteurs.phtml pagination échappe REQUEST_URI contenant un payload XSS brut',
    'BUG XSS pagination REQUEST_URI (mesauteurs.phtml / mesetageres.phtml / futursachats.phtml)'
);

$resWishlistPagXss = runMacollection('futursAchats', 'GET', array('view' => 'grid', 'l_search' => $xss), array(), 7, '/macollection/futursachats?view=grid&l_search=' . $xss);
probe(
    strpos($resWishlistPagXss['body'], '<script>alert(1)</script>') === false,
    'futursachats.phtml pagination échappe REQUEST_URI contenant un payload XSS brut',
    'BUG XSS pagination REQUEST_URI (futursachats.phtml)'
);

$resAlbumsPagXss = runMacollection('mesEtageres', 'GET', array('view' => 'grid', 'l_search' => $xss), array(), 7, '/macollection/mesetageres?view=grid&l_search=' . $xss);
probe(
    strpos($resAlbumsPagXss['body'], '<script>alert(1)</script>') === false,
    'mesalbumsgrille.phtml pagination échappe REQUEST_URI contenant un payload XSS brut',
    'BUG XSS pagination REQUEST_URI (mesalbumsgrille.phtml)'
);

// FicheAuteur::card XSS
require_once BDO_DIR . 'mvc/views/helpers/ficheauteur.php';
$faHelper = new FicheAuteur();
$cardHtml = $faHelper->card((object) array(
    'auteur' => 99, 'pseudo' => $xss, 'nom' => $xss, 'prenom' => $xss,
    'img_aut' => '"><script>alert(1)</script>', 'scenar' => 1, 'dessin' => 0, 'color' => 0,
    'sculpt' => 1, 'nbtomes' => 3, 'nbparabd' => 2,
), true);
probe(strpos($cardHtml, '<script>alert(1)</script>') === false, 'FicheAuteur::card échappe pseudo/nom/prenom/img_aut XSS');

// Mon actualité XSS
MockStore::$tomeRows = MockStore::$useralbumRows;
$resActuXss = runMacollection('monActu', 'GET', array('mode' => '1', 'nb_mois' => '0'));
probe(strpos($resActuXss['body'], '<script>alert(1)</script>') === false, 'monactu.phtml échappe TITRE/NOM_SERIE/scpseudo/depseudo XSS');

// Séries à compléter XSS
$resScXss = runMacollection('serieComplete', 'GET', array('q' => $xss));
probe(strpos($resScXss['body'], '<script>alert(1)</script>') === false, 'seriecomplete.phtml échappe TITRE/NOM_SERIE/q XSS');

// 3b. Frontières Auth (401) / GET-for-POST (403/405) / Bad CSRF (403)
MockStore::$useralbumDeleted = 0;
$_SESSION = array('userConnect' => (object) array('user_id' => 7));
$validCsrf = adminCsrfToken('collection');

// deleteAlbum & exclude*/include*
foreach (array('deleteAlbum', 'excludeSerie', 'includeSerie', 'excludeAlbum', 'includeAlbum') as $mutAction) {
    $r = runMacollection($mutAction, 'POST', array('id_edition' => '10', 'id_serie' => '10', 'id_tome' => '20'), array('csrf_token' => $validCsrf), 0);
    probe($r['status'] === 401 && !empty($r['json']['error']) && MockStore::$useralbumDeleted === 0, "$mutAction non authentifié => 401 JSON");
    $r = runMacollection($mutAction, 'GET', array('id_edition' => '10', 'id_serie' => '10', 'id_tome' => '20', 'csrf_token' => $validCsrf), array(), 7);
    probe($r['status'] === 403 && MockStore::$useralbumDeleted === 0, "$mutAction GET => 403");
    $r = runMacollection($mutAction, 'POST', array('id_edition' => '10', 'id_serie' => '10', 'id_tome' => '20'), array('csrf_token' => 'wrong'), 7);
    probe($r['status'] === 403 && MockStore::$useralbumDeleted === 0, "$mutAction mauvais CSRF => 403");
}

// deleteAlbum cas particuliers (#71/#76) : erreur tableau ['No data to delete'], id_edition <= 0
MockStore::$useralbumDeleted = 0;
Bdo_Db_Line::$nextDeleteError = array('No data to delete');
Bdo_Db_Line::$nextDeleteResult = false;
$rDelArr = runMacollection('deleteAlbum', 'POST', array('id_edition' => '10', 'api_version' => '2'), array('csrf_token' => $validCsrf), 7);
probe(
    $rDelArr['status'] === 200
    && is_array($rDelArr['json'])
    && is_string($rDelArr['json']['error'] ?? null)
    && $rDelArr['json']['error'] === 'No data to delete'
    && array_key_exists('timestamp', $rDelArr['json'])
    && $rDelArr['json']['timestamp'] === null,
    'deleteAlbum api_version=2 convertit $Useralbum->error tableau en chaîne non vide et timestamp=null'
);
$rDelArrV1 = runMacollection('deleteAlbum', 'POST', array('id_edition' => '10', 'api_version' => '1'), array('csrf_token' => $validCsrf), 7);
probe($rDelArrV1['json'] === array('No data to delete'), 'deleteAlbum api_version=1 conserve $rawError legacy');
Bdo_Db_Line::$nextDeleteError = '';
Bdo_Db_Line::$nextDeleteResult = true;

MockStore::$useralbumDeleted = 0;
$rDelBadId = runMacollection('deleteAlbum', 'POST', array('id_edition' => '0', 'api_version' => '2'), array('csrf_token' => $validCsrf), 7);
probe(
    MockStore::$useralbumDeleted === 0 && is_string($rDelBadId['json']['error'] ?? null) && $rDelBadId['json']['error'] !== '',
    'deleteAlbum id_edition <= 0 refuse sans appeler delete()'
);
$rDelNegId = runMacollection('deleteAlbum', 'POST', array('id_edition' => '-5', 'api_version' => '2'), array('csrf_token' => $validCsrf), 7);
probe(
    MockStore::$useralbumDeleted === 0 && is_string($rDelNegId['json']['error'] ?? null) && $rDelNegId['json']['error'] !== '',
    'deleteAlbum id_edition négatif refuse sans appeler delete()'
);

// deleteAlbum sans session (401 JSON v2 et v1)
$rDelUnauthV2 = runMacollection('deleteAlbum', 'POST', array('id_edition' => '10', 'api_version' => '2'), array('csrf_token' => $validCsrf), 0);
probe($rDelUnauthV2['status'] === 401 && is_string($rDelUnauthV2['json']['error'] ?? null) && $rDelUnauthV2['json']['error'] !== '', 'deleteAlbum non authentifié api_version=2 => 401 JSON');
$rDelUnauthV1 = runMacollection('deleteAlbum', 'POST', array('id_edition' => '10', 'api_version' => '1'), array('csrf_token' => $validCsrf), 0);
probe($rDelUnauthV1['status'] === 401 && is_string($rDelUnauthV1['json']['error'] ?? null) && $rDelUnauthV1['json']['error'] !== '', 'deleteAlbum non authentifié api_version=1 => 401 JSON');

// serieComplete POST mauvais CSRF => 403
$rScBadCsrf = runMacollection('serieComplete', 'POST', array(), array('action' => 'exclude', 'lstSerie' => '10', 'csrf_token' => 'bad'), 7);
probe($rScBadCsrf['status'] === 403 && strpos($rScBadCsrf['body'], 'Session expirée') !== false, 'serieComplete POST mauvais CSRF => 403');

// Auteurfavoris::{Liste,Save,majListAuteur,Index}
$r = runAuteurfavoris('Liste', 'GET', array(), 0);
probe($r['status'] === 401, 'Auteurfavoris::Liste non authentifié => 401');
foreach (array('Save', 'majListAuteur') as $ep) {
    $r = runAuteurfavoris($ep, 'POST', array('csrf_token' => $validCsrf), 0);
    probe($r['status'] === 401, "Auteurfavoris::$ep non authentifié => 401");
    $r = runAuteurfavoris($ep, 'GET', array(), 7);
    probe($r['status'] === 405, "Auteurfavoris::$ep GET => 405");
    $r = runAuteurfavoris($ep, 'POST', array('csrf_token' => 'bad'), 7);
    probe($r['status'] === 403, "Auteurfavoris::$ep mauvais CSRF => 403");
}
// Auteurfavoris::Index POST bad CSRF
$_SESSION['userConnect'] = (object) array('user_id' => 7);
$_SESSION['admin_csrf'] = array('collection' => $validCsrf);
$r = runAuteurfavoris('Index', 'POST', array('csrf_token' => 'bad', 'txtAuteurId' => array('1')), 7);
probe($r['status'] === 403 && strpos($r['body'], 'Session expirée') !== false, 'Auteurfavoris::Index POST mauvais CSRF => 403');

// =============================================================================
// 4. Cas limites, dates malformées, PHP 8.3 TypeErrors, hygiène V2
// =============================================================================
// 4a. Collections vides sur les 5 écrans (#71-#75)
MockStore::$useralbumRows = array();
MockStore::$tomeRows = array();
MockStore::$countRowValue = 0;

foreach (array(
    array('mesEtageres', array('view' => 'grid')),
    array('futursAchats', array('view' => 'grid')),
    array('mesAuteurs', array()),
    array('statistiques', array()),
    array('monActu', array('mode' => '2')),
    array('serieComplete', array()),
) as $emptyCase) {
    [$act, $params] = $emptyCase;
    $res = runMacollection($act, 'GET', $params);
    probe($res['status'] === 200 && empty($res['errors']) && $res['body'] !== '', "Collection vide sur $act s'exécute sans erreur PHP");
}

// 4b. Dates DTE_PARUTION nulles / 0000-00-00 / malformées + groupement même mois (#71 & #74)
$today = date('Y-m-d');
$thisYear = (int) date('Y');
$thisMonth = date('m');
$futureSameMonth = $thisYear . '-' . $thisMonth . '-28';
if ($futureSameMonth <= $today) {
    $nextMonthTs = strtotime('+1 month');
    $thisYear = (int) date('Y', $nextMonthTs);
    $thisMonth = date('m', $nextMonthTs);
    $futureSameMonth = $thisYear . '-' . $thisMonth . '-28';
}
$pastSameMonth = $thisYear . '-' . $thisMonth . '-01';
if ($pastSameMonth > $today) {
    $pastSameMonth = $today;
}

$makeActuRow = function ($id, $dte, $titre) {
    return (object) array(
        'ID_TOME' => $id, 'ID_EDITION' => $id * 10, 'ID_SERIE' => 1,
        'TITRE_TOME' => $titre, 'NOM_SERIE' => 'Série', 'NUM_TOME' => (string) $id,
        'IMG_COUV' => 'c.jpg', 'DTE_PARUTION' => $dte,
        'FLG_INT_TOME' => 'N', 'FLG_TYPE_TOME' => 0, 'scpseudo' => 'Aut', 'depseudo' => 'Aut',
        'ID_SCENAR' => 1, 'ID_DESSIN' => 1,
    );
};

MockStore::$tomeRows = array(
    $makeActuRow(1, $futureSameMonth, 'FuturMemeMois'),
    $makeActuRow(2, $pastSameMonth, 'PasseMemeMois'),
    $makeActuRow(3, null, 'DateNull'),
    $makeActuRow(4, '0000-00-00 00:00:00', 'DateZero'),
    $makeActuRow(5, '2027-02-30', 'DateInvalide'),
    $makeActuRow(6, 'non-date', 'DateTexte'),
);
$resActuDates = runMacollection('monActu', 'GET', array('nb_mois' => '0'));
probe(empty($resActuDates['errors']), 'monActu supporte DTE_PARUTION null / 0000-00-00 / invalide sans notice PHP 8.3');
probe(
    strpos($resActuDates['body'], 'À paraître') !== false
    && strpos($resActuDates['body'], 'Parus récemment') !== false
    && strpos($resActuDates['body'], 'Date à confirmer') !== false,
    'monActu sépare À paraître / Parus récemment dans le même mois et regroupe les dates invalides dans Date à confirmer'
);

MockStore::$useralbumRows = MockStore::$tomeRows;
MockStore::$countRowValue = count(MockStore::$tomeRows);
$resWishDates = runMacollection('futursAchats', 'GET', array('view' => 'grid'));
probe(
    empty($resWishDates['errors']) && substr_count($resWishDates['body'], 'collec-badge--upcoming') === 1,
    'Wishlist grille badge uniquement les parutions futures valides (pas null/0000-00-00/2027-02-30)',
    'BUG #71/#75 validation DTE_PARUTION (strtotime("2027-02-30") déborde au 2027-03-02 au lieu d\'utiliser checkdate)'
);

// 4c. Probes PHP 8.3 TypeError sur paramètres tableau malveillants (?page[]=2, ?l_search[]=foo, ?order[]=ASC)
$arrayParamCrashes = array();
foreach (array(
    array('fn' => 'macollection', 'action' => 'mesEtageres', 'get' => array('page' => array('2'))),
    array('fn' => 'macollection', 'action' => 'mesEtageres', 'get' => array('l_search' => array('foo'))),
    array('fn' => 'macollection', 'action' => 'futursAchats', 'get' => array('page' => array('2'))),
    array('fn' => 'macollection', 'action' => 'futursAchats', 'get' => array('l_search' => array('foo'))),
    array('fn' => 'macollection', 'action' => 'futursAchats', 'get' => array('order' => array('ASC'))),
    array('fn' => 'getjson', 'action' => 'Albummanquant', 'get' => array('data' => 'Albummanquant', 'mode' => 'all', 'length' => '24', 'page' => array('2'))),
    array('fn' => 'getjson', 'action' => 'Albummanquant', 'get' => array('data' => 'Albummanquant', 'mode' => 'all', 'length' => '24', 'from' => array('2'))),
) as $arrCase) {
    $crashed = false;
    $errMsg = '';
    try {
        if ($arrCase['fn'] === 'macollection') {
            runMacollection($arrCase['action'], 'GET', $arrCase['get']);
        } else {
            runGetjson($arrCase['get']);
        }
    } catch (Throwable $e) {
        $crashed = true;
        $errMsg = get_class($e) . ': ' . $e->getMessage();
    }
    $arrKeys = array_keys(array_filter($arrCase['get'], 'is_array'));
    $paramDesc = ($arrKeys ? $arrKeys[0] : key($arrCase['get'])) . '[]';
    probe(
        !$crashed,
        "{$arrCase['action']} résiste à ?{$paramDesc} sans crash PHP 8.3" . ($crashed ? " ($errMsg)" : ''),
        "BUG PHP 8.3 TypeError sur {$arrCase['action']} (?{$paramDesc})"
    );
}

// 4d. Users_list_aut::majListAuteur edge cases
$ula = new Users_list_aut();
$capturedQueries = array();
probe($ula->majListAuteur(0, array(1, 2)) === 0 && empty($capturedQueries), 'majListAuteur(0, ...) refuse user_id <= 0');
$capturedQueries = array();
$cnt = $ula->majListAuteur(7, array(-5, 0, 'abc', 12, 12, '15', ...range(1, 30)));
probe($cnt === 20, 'majListAuteur filtre négatifs/non-numériques, déduplique et plafonne à 20');

// 4e. Audit CSS V2 & PHP 8.4/8.5 sur tous les fichiers #71-#76
$v2Files = array(
    'mvc/views/views_controllers/_partials/collection-album-grid.phtml',
    'mvc/views/views_controllers/_partials/collection-display-bar.phtml',
    'mvc/views/views_controllers/auteurfavoris/index.phtml',
    'mvc/views/views_controllers/macollection/filtres-exemplaire.phtml',
    'mvc/views/views_controllers/macollection/futursachats.phtml',
    'mvc/views/views_controllers/macollection/mesalbumsgrille.phtml',
    'mvc/views/views_controllers/macollection/mesauteurs.phtml',
    'mvc/views/views_controllers/macollection/mesetageres.phtml',
    'mvc/views/views_controllers/macollection/monactu.phtml',
    'mvc/views/views_controllers/macollection/seriecomplete.phtml',
    'mvc/views/views_controllers/macollection/statistiques.phtml',
    'mvc/views/helpers/ficheauteur.php',
    'public/style/collection-ui.css',
    'public/style/mesauteurs.css',
    'public/style/monactu.css',
    'public/style/seriecomplete.css',
    'public/style/statistiques.css',
);
foreach ($v2Files as $relPath) {
    $src = file_get_contents($root . '/' . $relPath);
    probe(stripos($src, '#007bff') === false, "$relPath sans #007bff");
    probe(stripos($src, '#f8f9fa') === false, "$relPath sans #f8f9fa");
    probe(stripos($src, 'strftime(') === false, "$relPath sans strftime()");
    probe(stripos($src, 'addCssFile(') === false, "$relPath sans addCssFile()");
    if (str_ends_with($relPath, '.phtml')) {
        probe(preg_match('/<style\b/i', $src) === 0, "$relPath sans <style> inline");
    }
}

echo "\n=== RÉSUMÉ PROBES PHP ===\n";
echo "$checks probes exécutées, $failures échec(s).\n";
if (!empty($findings)) {
    echo "Findings reproduits :\n";
    foreach ($findings as $f) {
        echo " - $f\n";
    }
}
exit($failures > 0 ? 1 : 0);
