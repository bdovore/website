<?php
/** Saisies des membres et recherches : affichées comme du texte, sans base. */
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__);
require_once $root . '/inc/util.inc.php';
require_once $root . '/inc/function.inc.php';
define('BDO_URL', 'http://localhost/'); define('BDO_URL_IMAGE', '/images/'); define('BDO_URL_COUV', '/couv/');
$_SESSION = array();
$checks = 0; $failures = 0;
function xssAssert($condition, $message) {
    global $checks, $failures; $checks++;
    if (!$condition) { $failures++; fwrite(STDERR, "ECHEC : $message\n"); }
}
const ATTAQUE = '"\'></textarea><script>alert(1)</script>';

class AideFactice { public function __call($nom, $arguments) { return $nom === 'paginateTopAndBottom' ? array('top' => '', 'bottom' => '') : ''; } }
class VueFactice {
    private $valeurs;
    public function __construct($valeurs) { $this->valeurs = $valeurs; }
    public function __isset($nom) { return true; }
    public function __get($nom) { return array_key_exists($nom, $this->valeurs) ? $this->valeurs[$nom] : ATTAQUE; }
    public function getHelper($nom) { return new AideFactice(); }
}
function rendre($fichier, $valeurs) {
    global $root;
    $view = new VueFactice($valeurs);
    ob_start();
    include $root . '/mvc/views/views_controllers/' . $fichier . '.phtml';
    return ob_get_clean();
}
function sansAttaque($html) { return strpos($html, '<script>alert(1)') === false && strpos($html, '"\'>') === false; }

// Fonctions d'échappement
xssAssert(echapper(null) === '', 'valeur absente acceptée');
xssAssert(echapper('Astérix & Obélix &eacute; <3') === 'Astérix &amp; Obélix &eacute; &lt;3', 'texte et anciennes entités conservés');
xssAssert(echapperTexte("un<br />\r\ndeux\ntrois") === "un<br />\ndeux<br />\ntrois", 'retours à la ligne conservés');
xssAssert(echapperSaisie('a &lt; b') === 'a &amp;lt; b', 'recherche restituée à l\'identique');

// Avis d'un membre
$avis = (object) array('ID_TOME' => 1, 'user_id' => 2, 'username' => ATTAQUE, 'DTE_POST' => '2026-01-01', 'COMMENT' => "Très bon\n" . ATTAQUE, 'NOTE' => 8);
$html = rendre('guest/avis', array('IDUSER' => 1, 'NUM_PAGE' => 1, 'dbs_comment' => (object) array('a_dataQuery' => array($avis))));
xssAssert(strpos($html, "Très bon<br />") !== false && strpos($html, '&lt;script&gt;alert(1)') !== false, 'l\'avis reste lisible');
xssAssert(sansAttaque($html), 'aucun script dans les avis');

// Validation des propositions : seuls les fragments HTML construits par le contrôleur sont bruts
$fragments = array('BOUTONPRECEDENT', 'BOUTONSUIVANT', 'LIENEDITNEWSERIE', 'LIENEDITSERIE', 'OPTSTATUS', 'OPTTYPE', 'OPTIONSTATUS', 'DATEBEFOREVALID',
    'ACTIONUTIL', 'USERHASEDITION', 'USEROWN', 'MODIFONDEFAULT', 'DIMIMAGE', 'ORIDIMIMAGE', 'EXPLICIT_CHECKED', 'COLOR_STATUS', 'ACTIONNAME', 'ISEAN', 'ISISBN',
    'ISINT', 'ISTT', 'NEW_FLG_FINI', 'NEW_FLG_INT', 'NEW_FLG_TYPE', 'CHKFLAG_SANS_ISBN_EAN', 'CHKFLAG_EAN_ISBN_IDENTIQUE');
$fixes = array_fill_keys($fragments, '') + array('PROPID' => 1, 'IDCOLLEC' => 3, 'CURRENTSTATUS' => '', 'dbs_tome' => (object) array('a_dataQuery' => array()));
foreach (array('editpropositionajout', 'editpropositioncorrection') as $page) {
    preg_match_all('/\$view->(CL[A-Z_]+)/', file_get_contents("$root/mvc/views/views_controllers/adminproposition/$page.phtml"), $classes);
    $html = rendre("adminproposition/$page", $fixes + array_fill_keys($classes[1], 'flat'));
    xssAssert(strpos($html, '&lt;script&gt;alert(1)') !== false, "$page : saisies affichées");
    xssAssert(sansAttaque($html), "$page : aucun script");
}

// Champs de recherche
$_SERVER['REQUEST_URI'] = '/guest/collection?user=1'; $_SERVER['SCRIPT_NAME'] = '/index.php';
foreach (array('guest/collection', 'guest/wishlist') as $page) {
    $html = rendre($page, array('IDUSER' => 1, 'page' => 1, 'length' => 10, 'nbr' => 0, 'sort' => 9, 'order' => 'DESC', 'dbs_tome' => (object) array('a_dataQuery' => array()),
        'cb_tete' => 'N', 'cb_dedicace' => 'N', 'searchvalue' => "l'été" . ATTAQUE));
    xssAssert(strpos($html, 'name="l_search" value="l&#039;été&quot;') !== false, "$page : recherche restituée");
    xssAssert(sansAttaque($html), "$page : aucun script");
}
foreach (glob($root . '/mvc/views/views_controllers/*/*.phtml') as $fichier) {
    xssAssert(!preg_match('/echo \$view->searchvalue/', file_get_contents($fichier)), basename(dirname($fichier)) . '/' . basename($fichier) . ' : recherche échappée');
}

echo "$checks contrôles d'affichage, $failures échec(s).\n";
exit($failures ? 1 : 0);
