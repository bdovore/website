<?php
/**
 * Tests d'acceptation et de non-régression pour l'issue #71 :
 * vue Grille généralisée (Mes Albums & Wishlist), 3 tailles, actions rapides,
 * pagination 12/24/48/96, filtre Rayon, tri grille, badge "À paraître",
 * CSRF, deleteAlbum api_version=2 en POST et charte V2 sans #007bff ni <style>.
 * Exécution sans base de données : php -d xdebug.mode=off tests/issue71_collection_grid_test.php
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

$checks = 0;
$failures = 0;
$phpErrors = array();

set_error_handler(function ($severity, $message, $file, $line) use (&$phpErrors) {
    if ($severity === E_DEPRECATED || $severity === E_USER_DEPRECATED) {
        $phpErrors[] = "DEPRECATED: $message ($file:$line)";
        return true;
    }
    $phpErrors[] = "PHP($severity): $message ($file:$line)";
    return true;
});

function assert71($condition, $message)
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

if (!function_exists('parabdMenuVisible')) {
    function parabdMenuVisible()
    {
        return true;
    }
}

function Db_Escape_String($value)
{
    return addslashes((string) $value);
}

function Db_CountRow($query)
{
    return count(Useralbum::$rows);
}

class User
{
    public $LAST_UPDATE = '2027-01-01 10:00:00';
    public static function minAccesslevel($level)
    {
        return !empty($_SESSION['userConnect']->user_id);
    }
    public function set_dataPaste($data) {}
    public function load() {}
    public function update() {}
}

class Useralbum
{
    const ETATS = array(
        5 => 'Comme neuf',
        4 => 'Très bon état',
        3 => 'Bon état',
        2 => 'État moyen',
        1 => 'Mauvais état',
    );
    public $error = '';
    public $a_column = array('id_edition' => 1, 'user_id' => 1, 'flg_achat' => 1, 'FLG_LU' => 1);
    public $FLG_ACHAT = 'N';
    public $ID_EDITION = 1;
    public static $rows = array();
    public static $lastWhere = '';
    public static $deletedData = array();
    private $pasteData = array();

    public function setWithCopyDetails() {}
    public function optionsExemplaire($userId)
    {
        return array(
            'etat' => self::ETATS + array('absent' => 'Non renseigné'),
            'etagere' => array('absent' => 'Sans étagère'),
            'vendeur' => array('absent' => 'Non renseigné'),
            'num_exemplaire' => array(),
            'nb_tirage' => array(),
            'flg_a_vendre' => array('O' => 'Oui'),
            'flg_tirage_limite' => array('O' => 'Oui'),
        );
    }
    public function conditionsExemplaire($selected, $options)
    {
        return '';
    }
    public function select()
    {
        return 'SELECT * FROM users_album ua JOIN bd_genre g ON 1=1';
    }
    public function load($mode = 'c', $where = '')
    {
        self::$lastWhere = $where;
        return (object) array('a_dataQuery' => self::$rows);
    }
    public function set_dataPaste($data)
    {
        $this->pasteData = $data;
    }
    public function delete()
    {
        self::$deletedData[] = $this->pasteData;
    }
    public static function copyChanges(array $params)
    {
        return array();
    }
}

Bdo_Cfg::setVar('user', new User());
Bdo_Cfg::setVar('explicit', true);

class Issue71View extends stdClass
{
    public $json;
    public $layout = 'default';
    public $fichier = '';
    public $corps = '';
    public $a_cssFile = array();
    public $a_jsFile = array();

    public function set_var($keys, $value = null)
    {
        foreach (is_array($keys) ? $keys : array($keys => $value) as $k => $v) {
            $this->$k = $v;
        }
    }
    public function addCssFile($file)
    {
        $this->a_cssFile[] = $file;
    }
    public function addJavascriptFile($file)
    {
        $this->a_jsFile[] = $file;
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
    public $Useralbum;
    public $User;
    public function loadModel($name)
    {
        $this->$name = new $name();
    }
}

require_once BDO_DIR . 'mvc/controllers/Macollection.php';

function sampleAlbum(array $overrides = array())
{
    return (object) ($overrides + array(
        'ID_TOME' => 101,
        'ID_EDITION' => 501,
        'ID_SERIE' => 11,
        'TITRE_TOME' => 'Le Mystère <Sable>',
        'NOM_SERIE' => 'Série Test',
        'NUM_TOME' => '1',
        'IMG_COUV' => '501.jpg',
        'NOM_EDITION' => 'Editeur 2025',
        'NOM_EDITEUR' => 'Editeur',
        'NOM_COLLECTION' => 'Collec',
        'scpseudo' => 'Scénariste',
        'depseudo' => 'Dessinateur',
        'ID_SCENAR' => 1,
        'ID_DESSIN' => 2,
        'DATE_AJOUT' => '2026-05-10 12:00:00',
        'DATE_ACHAT' => '2026-05-10 12:00:00',
        'DTE_PARUTION' => '2025-01-15',
        'cote' => '14.50',
        'comment' => 'RAS',
        'NOM_PRET' => '',
        'EMAIL_PRET' => '',
        'FLG_ACHAT' => 'N',
        'FLG_PRET' => 'N',
        'FLG_CADEAU' => 'N',
        'FLG_LU' => 'N',
        'FLG_TETE' => 'O',
        'FLG_DEDICACE' => 'N',
        'FLG_NUM' => 'N',
        'FLG_TYPE_TOME' => 0,
        'ETAGERE' => 'Salon',
        'VENDEUR' => 'Librairie',
        'ETAT' => 5,
        'FLG_A_VENDRE' => 'N',
        'FLG_TIRAGE_LIMITE' => 'N',
        'NUM_EXEMPLAIRE' => '',
        'NB_TIRAGE' => '',
        'ORIGINE' => 'BD',
    ));
}

function callCollectionAction($action, $method = 'GET', array $get = array(), array $post = array(), array $cookie = array(), $userId = 7)
{
    global $phpErrors;
    $phpErrors = array();
    http_response_code(200);
    $csrfSession = $_SESSION['admin_csrf'] ?? null;
    $_SESSION = $userId ? array('userConnect' => (object) array('user_id' => $userId)) : array();
    if ($userId && $csrfSession !== null) {
        $_SESSION['admin_csrf'] = $csrfSession;
    }
    $_SERVER = array('REQUEST_METHOD' => $method, 'REQUEST_URI' => '/macollection/' . strtolower($action));
    $_GET = $get;
    $_POST = $post;
    $_COOKIE = $cookie;
    Useralbum::$lastWhere = '';
    Useralbum::$deletedData = array();

    $c = new Macollection();
    $c->view = new Issue71View();
    $c->view->fichier = 'macollection/' . strtolower($action);
    ob_start();
    $c->$action();
    $stdout = ob_get_clean();
    return array(
        'view' => $c->view,
        'html' => $c->view->corps !== '' ? $c->view->corps : $stdout,
        'status' => http_response_code(),
        'where' => Useralbum::$lastWhere,
        'deleted' => Useralbum::$deletedData,
        'errors' => $phpErrors,
    );
}

// -----------------------------------------------------------------------------
// 1. Hygiène CSS / vues V2 (zéro #007bff, zéro <style> inline, socle V2 présent)
// -----------------------------------------------------------------------------
$cssPath = $root . '/public/style/collection-ui.css';
$jsGridPath = $root . '/public/script/collection-grid.js';
assert71(is_file($cssPath), 'public/style/collection-ui.css existe');
assert71(is_file($jsGridPath), 'public/script/collection-grid.js existe');

if (is_file($cssPath)) {
    $css = file_get_contents($cssPath);
    assert71(stripos($css, '#007bff') === false, 'collection-ui.css ne contient pas #007bff');
    assert71(stripos($css, '#8f1204') !== false, 'collection-ui.css utilise la couleur bordeaux V2 #8f1204');
    assert71(preg_match('/aspect-ratio\s*:\s*3\s*\/\s*4/', $css) === 1, 'collection-ui.css impose aspect-ratio: 3/4 sur les couvertures');
    assert71(preg_match('/small|petite/i', $css) === 1 && preg_match('/medium|moyenne/i', $css) === 1 && preg_match('/large|grande/i', $css) === 1, 'collection-ui.css définit les 3 tailles de grille');
}

$checkedViews = array(
    'mvc/views/views_controllers/macollection/mesetageres.phtml',
    'mvc/views/views_controllers/macollection/mesalbumsgrille.phtml',
    'mvc/views/views_controllers/macollection/futursachats.phtml',
    'mvc/views/views_controllers/macollection/filtres-exemplaire.phtml',
    'mvc/views/views_controllers/_partials/collection-display-bar.phtml',
    'mvc/views/views_controllers/_partials/collection-album-grid.phtml',
);
foreach (glob($root . '/mvc/views/views_controllers/macollection/*grille*.phtml') ?: array() as $extra) {
    $rel = str_replace($root . '/', '', $extra);
    if (!in_array($rel, $checkedViews, true)) {
        $checkedViews[] = $rel;
    }
}
foreach ($checkedViews as $relPath) {
    $full = $root . '/' . $relPath;
    assert71(is_file($full), "$relPath existe");
    if (is_file($full)) {
        $src = file_get_contents($full);
        assert71(stripos($src, '#007bff') === false, "$relPath sans #007bff");
        assert71(preg_match('/<style\b/i', $src) === 0, "$relPath sans <style> inline");
    }
}

$mesEtageresSrc = file_get_contents($root . '/mvc/views/views_controllers/macollection/mesetageres.phtml');
assert71(strpos($mesEtageresSrc, 'function addChange') !== false, 'mesetageres.phtml préserve le hook JS addChange');

// -----------------------------------------------------------------------------
// 2. Mes Albums (mesEtageres) : mode table/grid, densité, filtre Rayon, tri, actions
// -----------------------------------------------------------------------------
Useralbum::$rows = array(
    sampleAlbum(array('ID_EDITION' => 501, 'FLG_LU' => 'N', 'TITRE_TOME' => 'Album "<script>alert(1)</script>"')),
    sampleAlbum(array('ID_EDITION' => 502, 'ID_TOME' => 102, 'FLG_LU' => 'O', 'TITRE_TOME' => 'Album Lu', 'FLG_NUM' => 'O')),
);

$resTable = callCollectionAction('mesEtageres', 'GET');
assert71($resTable['errors'] === array(), 'mesEtageres sans paramètre : aucun warning PHP (' . implode('; ', $resTable['errors']) . ')');
assert71($resTable['view']->view_mode === 'table', 'mesEtageres : view_mode=table par défaut');
assert71((int) $resTable['view']->length === 24, 'mesEtageres : length=24 par défaut');
assert71(strpos($resTable['html'], 'id="t_collection"') !== false, 'mesEtageres mode table : affiche le tableau #t_collection');
assert71(strpos($resTable['html'], 'class="browser-rayon-seg"') !== false && strpos($resTable['html'], '<select id=\'sel_type\'') === false, 'mesEtageres mode table : boutons segmentés Rayon identiques à la vue Grille');
assert71(strpos($resTable['html'], 'collec-search-icon') === false, 'mesEtageres mode table : sans icône loupe superposée');

$resCookieGrid = callCollectionAction('mesEtageres', 'GET', array(), array(), array('view_mode' => 'grid'));
assert71($resCookieGrid['errors'] === array(), 'mesEtageres cookie view_mode=grid : aucun warning PHP');
assert71($resCookieGrid['view']->view_mode === 'grid', 'mesEtageres : cookie view_mode=grid respecté');

$resOverride = callCollectionAction('mesEtageres', 'GET', array('view' => 'table'), array(), array('view_mode' => 'grid'));
assert71($resOverride['view']->view_mode === 'table', 'mesEtageres : GET view=table prime sur cookie grid');

$resInvalidView = callCollectionAction('mesEtageres', 'GET', array('view' => 'pirate'));
assert71($resInvalidView['view']->view_mode === 'table', 'mesEtageres : view_mode invalide replié sur table');

$resGrid = callCollectionAction('mesEtageres', 'GET', array('view' => 'grid', 'sel_type' => 'Mangas', 'grid_sort' => 'serie_asc'));
assert71($resGrid['errors'] === array(), 'mesEtageres mode grille : aucun warning PHP (' . implode('; ', $resGrid['errors']) . ')');
assert71($resGrid['view']->view_mode === 'grid', 'mesEtageres : GET view=grid actif');
assert71(strpos($resGrid['where'], "g.ORIGINE = 'Mangas'") !== false, 'mesEtageres : filtre Rayon Mangas appliqué en SQL');
assert71(strpos($resGrid['where'], 'ORDER BY NOM_SERIE ASC, NUM_TOME ASC') !== false, 'mesEtageres : tri grille serie_asc appliqué');
assert71(strpos($resGrid['html'], '<script>alert(1)</script>') === false, 'mesEtageres grille : échappe le HTML malveillant');
assert71(strpos($resGrid['html'], 'Petite') !== false && strpos($resGrid['html'], 'Moyenne') !== false && strpos($resGrid['html'], 'Grande') !== false, 'mesEtageres grille : sélecteur Petite | Moyenne | Grande présent');
assert71(strpos($resGrid['html'], 'Tableau') !== false && strpos($resGrid['html'], 'Grille') !== false, 'mesEtageres : bascule Tableau | Grille présente');
assert71(strpos($resGrid['html'], 'collec-search-icon') === false, 'mesEtageres mode grille : sans icône loupe superposée');
if (isset($resGrid['view']->grid_size)) {
    assert71($resGrid['view']->grid_size === 'medium', 'mesEtageres : grid_size=medium par défaut');
}
$resGridLarge = callCollectionAction('mesEtageres', 'GET', array('view' => 'grid', 'grid_size' => 'large'));
if (isset($resGridLarge['view']->grid_size)) {
    assert71($resGridLarge['view']->grid_size === 'large', 'mesEtageres : grid_size=large accepté');
}
$resGridInvalidSize = callCollectionAction('mesEtageres', 'GET', array('view' => 'grid', 'grid_size' => 'invalid'));
if (isset($resGridInvalidSize['view']->grid_size)) {
    assert71($resGridInvalidSize['view']->grid_size === 'medium', 'mesEtageres : grid_size invalide replié sur medium');
}

// -----------------------------------------------------------------------------
// 3. Wishlist (futursAchats) : vue Grille, 12/24/48/96 (24 défaut), Rayon, tri, badge À paraître
// -----------------------------------------------------------------------------
$futureDate = date('Y-m-d', strtotime('+15 days'));
$pastDate = '2020-03-10';
Useralbum::$rows = array(
    sampleAlbum(array('ID_EDITION' => 601, 'ID_TOME' => 201, 'FLG_ACHAT' => 'O', 'TITRE_TOME' => 'Tome Futur', 'DTE_PARUTION' => $futureDate)),
    sampleAlbum(array('ID_EDITION' => 602, 'ID_TOME' => 202, 'FLG_ACHAT' => 'O', 'TITRE_TOME' => 'Tome Passé', 'DTE_PARUTION' => $pastDate)),
    sampleAlbum(array('ID_EDITION' => 603, 'ID_TOME' => 203, 'FLG_ACHAT' => 'O', 'TITRE_TOME' => 'Tome Null', 'DTE_PARUTION' => null)),
    sampleAlbum(array('ID_EDITION' => 604, 'ID_TOME' => 204, 'FLG_ACHAT' => 'O', 'TITRE_TOME' => 'Tome Zéro', 'DTE_PARUTION' => '0000-00-00')),
);

$wishDefault = callCollectionAction('futursAchats', 'GET');
assert71($wishDefault['errors'] === array(), 'futursAchats défaut : aucun warning PHP (' . implode('; ', $wishDefault['errors']) . ')');
assert71((int) $wishDefault['view']->length === 24, 'futursAchats : pagination par défaut = 24');
assert71($wishDefault['view']->view_mode === 'table', 'futursAchats : view_mode=table par défaut');
assert71(strpos($wishDefault['html'], '01/01/1970') === false, 'futursAchats table : aucune date 01/01/1970 sur null/0000-00-00');

$wishInvalidLen = callCollectionAction('futursAchats', 'GET', array('length' => '10'));
assert71((int) $wishInvalidLen['view']->length === 24, 'futursAchats : longueur legacy 10 rejetée vers 24');
$wishValidLen = callCollectionAction('futursAchats', 'GET', array('length' => '48'));
assert71((int) $wishValidLen['view']->length === 48, 'futursAchats : longueur 48 acceptée');

$wishRayonBad = callCollectionAction('futursAchats', 'GET', array('sel_type' => "BD' OR 1=1--"));
assert71(strpos($wishRayonBad['where'], 'ORIGINE') === false, 'futursAchats : sel_type invalide ignoré (repli Tous)');

$wishGrid = callCollectionAction('futursAchats', 'GET', array('view' => 'grid', 'sel_type' => 'Comics', 'grid_sort' => 'parution_desc'));
assert71($wishGrid['errors'] === array(), 'futursAchats grille : aucun warning PHP (' . implode('; ', $wishGrid['errors']) . ')');
assert71($wishGrid['view']->view_mode === 'grid', 'futursAchats : view=grid actif');
assert71(strpos($wishGrid['where'], "g.ORIGINE = 'Comics'") !== false, 'futursAchats : filtre Rayon Comics appliqué en SQL');
assert71(strpos($wishGrid['html'], 'value="12"') !== false && strpos($wishGrid['html'], 'value="24"') !== false && strpos($wishGrid['html'], 'value="48"') !== false && strpos($wishGrid['html'], 'value="96"') !== false, 'futursAchats : options 12/24/48/96 présentes');
assert71(strpos($wishGrid['html'], 'value="10"') === false && strpos($wishGrid['html'], 'value="25"') === false, 'futursAchats : anciennes options 10/25 supprimées');
assert71(strpos($wishGrid['html'], 'Tableau') !== false && strpos($wishGrid['html'], 'Grille') !== false, 'futursAchats : bascule Tableau | Grille présente');
assert71(strpos($wishGrid['html'], 'Petite') !== false && strpos($wishGrid['html'], 'Moyenne') !== false && strpos($wishGrid['html'], 'Grande') !== false, 'futursAchats grille : sélecteur Petite | Moyenne | Grande présent');
assert71(substr_count($wishGrid['html'], 'À paraître') === 1, 'futursAchats grille : badge "À paraître" affiché uniquement pour la date future (ni passée, ni null, ni 0000-00-00)');
assert71(strpos($wishGrid['html'], '01/01/1970') === false, 'futursAchats grille : aucune date 01/01/1970 sur null/0000-00-00');
assert71(strpos($wishGrid['html'], ">J'ai<") !== false || strpos($wishGrid['html'], '>J&#039;ai<') !== false, 'futursAchats grille : action rapide "J\'ai" présente');
assert71(strpos($wishGrid['html'], "J'ai acheté") === false, 'futursAchats grille : ancien libellé "J\'ai acheté" remplacé par "J\'ai"');
assert71(strpos($wishGrid['html'], 'collec-search-icon') === false, 'futursAchats grille : sans icône loupe superposée');
assert71(strpos($wishGrid['html'], 'Retirer') !== false, 'futursAchats grille : action rapide "Retirer" présente');

// Vérifier aussi que l'on ne compte "À paraître" que sur une date future (pas avec Tome Passé seul)
Useralbum::$rows = array(
    sampleAlbum(array('ID_EDITION' => 602, 'ID_TOME' => 202, 'FLG_ACHAT' => 'O', 'DTE_PARUTION' => $pastDate)),
    sampleAlbum(array('ID_EDITION' => 603, 'ID_TOME' => 203, 'FLG_ACHAT' => 'O', 'DTE_PARUTION' => null)),
    sampleAlbum(array('ID_EDITION' => 604, 'ID_TOME' => 204, 'FLG_ACHAT' => 'O', 'DTE_PARUTION' => '0000-00-00')),
);
$wishNoFuture = callCollectionAction('futursAchats', 'GET', array('view' => 'grid'));
assert71(strpos($wishNoFuture['html'], 'À paraître') === false, 'futursAchats grille : aucun badge "À paraître" sans date future');

// -----------------------------------------------------------------------------
// 4. Sécurité deleteAlbum : POST api_version=2 + CSRF vs refus sans jeton / GET
// -----------------------------------------------------------------------------
$_SESSION = array('userConnect' => (object) array('user_id' => 7));
$csrf = adminCsrfToken('collection');

$delPostOk = callCollectionAction('deleteAlbum', 'POST', array(), array(
    'csrf_token' => $csrf,
    'id_edition' => '777',
    'api_version' => '2',
));
$delPostJson = json_decode($delPostOk['html'], true);
assert71($delPostOk['status'] === 200 && count($delPostOk['deleted']) === 1 && ($delPostOk['deleted'][0]['id_edition'] ?? 0) === 777, 'deleteAlbum POST body id_edition : supprime l\'édition');
assert71(is_array($delPostJson) && array_key_exists('error', $delPostJson) && $delPostJson['error'] === '' && array_key_exists('timestamp', $delPostJson), 'deleteAlbum POST api_version=2 : renvoie le format JSON v2');

$delNoCsrf = callCollectionAction('deleteAlbum', 'POST', array(), array(
    'id_edition' => '777',
    'api_version' => '2',
));
assert71($delNoCsrf['status'] === 403 && $delNoCsrf['deleted'] === array(), 'deleteAlbum POST sans CSRF : refus 403 sans suppression');

$delGetNoToken = callCollectionAction('deleteAlbum', 'GET', array('id_edition' => '777', 'api_version' => '2', 'csrf_token' => $csrf));
assert71($delGetNoToken['status'] === 403 && $delGetNoToken['deleted'] === array(), 'deleteAlbum GET sans jeton API : refus 403 sans suppression');

$delAnon = callCollectionAction('deleteAlbum', 'POST', array(), array('csrf_token' => $csrf, 'id_edition' => '777', 'api_version' => '2'), array(), 0);
assert71($delAnon['status'] === 401 && $delAnon['deleted'] === array(), 'deleteAlbum session expirée : refus 401 sans suppression');

echo "$checks contrôles, $failures échec(s).\n";
exit($failures ? 1 : 0);
