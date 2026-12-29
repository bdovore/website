<?php
/** Paramètres des anciennes pages .php et liste des séries : aucune injection, sans base. */
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__);
define('BDO_DIR', $root . '/');
define('DS', DIRECTORY_SEPARATOR);
require_once $root . '/inc/util.inc.php';
$checks = 0; $failures = 0;
function legacyInputAssert($condition, $message) {
    global $checks, $failures; $checks++;
    if (!$condition) { $failures++; fwrite(STDERR, "ECHEC : $message\n"); }
}

// Un paramètre d'URL ne peut plus créer ni écraser de variable, dont la session
$_SESSION = array('social_identity' => 'origine');
$libre = 'origine';
$_GET = legacyNormalizeInput(array(
    '_SESSION' => array('social_identity' => array('id' => '1')), 'libre' => 'forgé',
    'id_serie' => '12', 'cote' => '3.5', 'propid' => '0042', 'alb_id' => array('4', '5'), 'text' => "l'été"
), array('id_serie', 'cote', 'propid', 'alb_id'));
legacyInputAssert($_SESSION['social_identity'] === 'origine', 'la session ne vient jamais de l\'URL');
legacyInputAssert($libre === 'origine', 'aucune variable globale créée');
legacyInputAssert($_GET['id_serie'] === 12 && $_GET['cote'] === 3.5, 'identifiants convertis en nombres');
legacyInputAssert($_GET['propid'] === 42, 'identifiant avec zéros initiaux');
legacyInputAssert($_GET['alb_id'] === array(4, 5) && $_GET['text'] === "l'été", 'lot entier et texte inchangé');

// Le titre et la requête utilisent la même lettre que le sitemap.
foreach (range('A', 'Z') as $letter) {
    legacyInputAssert(lettreIndex($letter) === $letter &&
        lettreIndex(strtolower($letter)) === $letter, "lettre $letter");
}
foreach (str_split('0123456789') as $digit) {
    legacyInputAssert(lettreIndex($digit) === $digit, "chiffre $digit");
}
foreach (array('.', "'", '(', '[', '’', '…', 'É', 'à', '+', '@', '%', '_', '!', '龍') as $initiale) {
    legacyInputAssert(lettreIndex($initiale) === $initiale, "initiale $initiale");
}
foreach (array('', 'AB', ' ', "\t", "\xFF", "Z\n", "l'été", '12', array('B'), null) as $invalid) {
    legacyInputAssert(lettreIndex($invalid) === 'A', 'lettre invalide remplacée par A');
}

// Liste des auteurs : même initiale que les séries
function Db_Escape_String($value) { return addslashes($value); }
class Bdo_Controller {
    public $Auteur, $Edition, $User_album_prop, $Statistique, $view, $layout, $vars = array(), $where;
    public $nbEditionAttente = 0, $nbajout = 0, $nbcorrect = 0;
    public function editionAttente() {}
    public function ajoutCorrection() {}
    public function loadModel($name) {
        if (!property_exists($this, $name)) throw new RuntimeException("Modèle inattendu : $name");
        $this->$name = $this;
    }
    public function load($mode, $where) { $this->where = $where; }
    public function set_var($name, $value = null) {
        if (is_array($name)) $this->vars = array_merge($this->vars, $name);
        else $this->vars[$name] = $value;
    }
    public function render() {}
}
require_once $root . '/mvc/controllers/Liste_auteur_bd.php';
foreach (array('Index', 'SiteMap') as $action) {
    foreach (array('b' => "'B%'", '%' => "'!%%'", "'" => "'\\'%'", '</title><svg onload=1>' => "'A%'") as $lettre => $motif) {
        $_GET = array('lettre' => $lettre);
        $page = new Liste_auteur_bd();
        $page->view = $page;
        $page->$action();
        legacyInputAssert(trim($page->where) === "WHERE PSEUDO like $motif ESCAPE '!'", "auteurs $action $lettre");
        legacyInputAssert($action === 'SiteMap' ? $page->layout === 'sitemap'
            : $page->vars['PAGETITLE'] === 'Tous les auteurs : '.lettreIndex($lettre), "vue des auteurs $action $lettre");
    }
}

// Le filtre de la liste, son titre et les résultats doivent désigner le même type.
require_once $root . '/mvc/controllers/Proposition.php';
foreach (array(
    array('AJOUT', 'AJOUT'), array('EDITION', 'EDITION'), array('CORRECTION', 'CORRECTION'),
    array(null, 'AJOUT'), array('', 'AJOUT'), array('AUTRE', 'AJOUT'), array(array('EDITION'), 'AJOUT')
) as list($input, $expected)) {
    $_GET = $input === null ? array() : array('type' => $input);
    $page = new Proposition();
    $page->view = $page;
    $page->Listpropal();
    legacyInputAssert($page->vars['type'] === $expected &&
        $page->vars['PAGETITLE'] === 'Liste des propositions : '.$expected, 'titre pour '.json_encode($input));
    legacyInputAssert($expected === 'EDITION'
        ? isset($page->Edition) && array_key_exists('dbs_edition', $page->vars)
        : isset($page->User_album_prop) && strpos($page->where, "PROP_TYPE = '$expected'") !== false,
        'filtre pour '.json_encode($input));
}

// Rendu intégral des mises en page dans le contexte d'un visiteur.
define('BDO_DIR', $root.'/');
define('BDO_URL', '/');
define('BDO_URL_IMAGE', '/images/');
define('BDO_URL_FORUM', '/forum/');
define('GOOGLE_ID', '');
$_SERVER['REQUEST_URI'] = '/';
class Bdo_Cfg { public static function getVar($name) { return 'Accueil'; } }
class User { public static function minAccesslevel($level) { return false; } }
class Bdo_Error { public static function notEmpty() { return false; } }
class LegacyLayoutView {
    public $DESCRIPTION = '', $PAGEKEYWORD = '', $KEYWORD = '', $BODYONLOAD = '', $LOGINBARRE = '', $BODY = '';
    public $a_cssFile = array(), $a_alertPage = array(), $a_infoPage = array();
    public $opengraph = array('type' => 'website', 'image' => '/test.png');
    public $PAGETITLE;
    public function getHelper($name) { return null; }
}
function legacyRenderLayout($layout, $view) {
    ob_start();
    require BDO_DIR."mvc/views/layout/$layout.phtml";
    return ob_get_clean();
}
$view = new LegacyLayoutView();
foreach (array('fiche', 'admin', 'default', 'iframe', 'account') as $layout) {
    $view->PAGETITLE = ($layout === 'account' ? 'Opération' : 'Op&eacute;ration').' "</title><svg onload=1>';
    $expected = ($layout === 'account' ? 'Opération' : 'Op&eacute;ration').' &quot;&lt;/title&gt;&lt;svg onload=1&gt;';
    $html = legacyRenderLayout($layout, $view);
    legacyInputAssert(strpos($html, "<title>$expected</title>") !== false, "titre rendu par $layout");
    if ($layout === 'default' || $layout === 'iframe') {
        legacyInputAssert(strpos($html, '<meta property="og:title" content="'.$expected.'"') !== false,
            "titre Open Graph rendu par $layout");
    }
}

echo "$checks contrôles des anciens paramètres, $failures échec(s).\n";
exit($failures ? 1 : 0);
