<?php
/** Paramètres des anciennes pages .php et liste des séries : aucune injection, sans base. */
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__);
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
class Bdo_Db_Line {}
require_once $root . '/mvc/models/Serie.php';
foreach (range('A', 'Z') as $letter) {
    legacyInputAssert(Serie::lettreIndex($letter) === $letter &&
        Serie::lettreIndex(strtolower($letter)) === $letter, "lettre $letter");
}
foreach (str_split('0123456789') as $digit) {
    legacyInputAssert(Serie::lettreIndex($digit) === $digit, "chiffre $digit");
}
foreach (array('.', "'", '(', '[', '’', '…', 'É', 'à', '+', '@', '%', '_', '!', '龍') as $initiale) {
    legacyInputAssert(Serie::lettreIndex($initiale) === $initiale, "initiale $initiale");
}
foreach (array('', 'AB', ' ', "\t", "\xFF", "Z\n", "l'été", '12', array('B'), null) as $invalid) {
    legacyInputAssert(Serie::lettreIndex($invalid) === 'A', 'lettre invalide remplacée par A');
}

// Liste des auteurs : même initiale que les séries
function Db_Escape_String($value) { return addslashes($value); }
class Bdo_Controller {
    public $Serie, $Auteur, $view, $layout, $vars = array(), $where;
    public function loadModel($name) { $this->$name = $this; }
    public function load($mode, $where) { $this->where = $where; }
    public function set_var($vars) { $this->vars = $vars; }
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
        legacyInputAssert(strpos($page->vars['PAGETITLE'] ?? '', '<') === false, "titre des auteurs $action $lettre");
    }
}

// Titre de page : échappé par toutes les mises en page, sans altérer les entités existantes
foreach (glob($root . '/mvc/views/layout/*.phtml') as $fichier) {
    foreach (preg_grep('/echo.*PAGETITLE/', file($fichier)) as $ligne) {
        legacyInputAssert(substr_count($ligne, 'htmlspecialchars(') === 1, basename($fichier) . ' : titre échappé');
    }
}
$view = (object) array('PAGETITLE' => 'Op&eacute;ration "</title><svg onload=1>');
foreach (array('fiche', 'admin') as $layout) {
    preg_match('/<title>.*<\/title>/', file_get_contents("$root/mvc/views/layout/$layout.phtml"), $titre);
    ob_start();
    eval('?>' . $titre[0]);
    legacyInputAssert(ob_get_clean() === '<title>Op&eacute;ration &quot;&lt;/title&gt;&lt;svg onload=1&gt;</title>', "titre rendu par $layout");
}

echo "$checks contrôles des anciens paramètres, $failures échec(s).\n";
exit($failures ? 1 : 0);
