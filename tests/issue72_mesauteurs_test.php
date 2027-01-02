<?php
/**
 * Tests d'acceptation et de non-régression pour l'issue #72 (Mes Auteurs) :
 * - Filtre Rayon exclusif (Tous | BD | Mangas | Comics + Para-BD si actif)
 * - Rôles BD + Para-BD (Sculpteur, Designer, Peintre, Artiste, Dessinateur/ILLUSTRATOR)
 * - Pagination 12/24/48/96 cohérente, tri (alpha / works_desc), recherche
 * - Absence de persistance piège par cookies sur les filtres
 * - Grille responsive de cartes (FicheAuteur::card), compatibilité Para-BD ON/OFF, XSS, hygiène CSS V2
 * Exécution : php -d xdebug.mode=off tests/issue72_mesauteurs_test.php
 */

if (PHP_SAPI !== 'cli') {
    exit;
}

error_reporting(E_ALL);

$root = dirname(__DIR__);
$parabdFlag = ($argv[1] ?? 'parabd-on') !== 'parabd-off';

if (!isset($argv[1])) {
    $checks = 0;
    $failures = 0;
    foreach (array('parabd-on', 'parabd-off') as $modeArg) {
        $pipes = array();
        $proc = proc_open(
            array(PHP_BINARY, '-d', 'xdebug.mode=off', __FILE__, $modeArg),
            array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
            $pipes
        );
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);
        if ($err !== '') {
            fwrite(STDERR, $err);
        }
        $data = json_decode($out, true);
        if ($exit !== 0 || !is_array($data)) {
            fwrite(STDERR, "ECHEC sous-processus $modeArg : $out\n");
            exit(1);
        }
        $checks += (int) $data['checks'];
        $failures += (int) $data['failures'];
    }
    echo "$checks contrôles, $failures échec(s).\n";
    exit($failures ? 1 : 0);
}

define('BDO_DIR', $root . '/');
define('DS', DIRECTORY_SEPARATOR);
define('BDO_TD_WIDTH', 100);
define('BDO_URL', 'https://www.bdovore.test/');
define('BDO_URL_IMAGE', '/images/');
define('BDO_URL_COUV', '/couv/');
define('BDO_PROTOCOL', 'https');
define('BDO_PARABD_ENABLED', $parabdFlag);

$checks = 0;
$failures = 0;
$phpErrors = array();

set_error_handler(function ($severity, $message, $file, $line) use (&$phpErrors) {
    $phpErrors[] = "PHP($severity): $message ($file:$line)";
    return true;
});

function assert72($condition, $message)
{
    global $checks, $failures;
    $checks++;
    if (!$condition) {
        $failures++;
        fwrite(STDERR, "ECHEC (" . (BDO_PARABD_ENABLED ? 'parabd-on' : 'parabd-off') . "): $message\n");
    }
}

require_once BDO_DIR . 'inc/account_security.php';
require_once BDO_DIR . 'inc/util.inc.php';
require_once BDO_DIR . 'inc/function.inc.php';
require_once BDO_DIR . 'library/Bdo/Input.php';

$capturedQueries = array();
$mockAuthorRows = array();
$mockCountRows = 0;

class Bdo_Db_Line
{
    public function __construct($table = null, $data = array()) {}
}

function Db_Escape_String($value)
{
    return addslashes((string) $value);
}

function Db_query($query)
{
    global $capturedQueries;
    $capturedQueries[] = $query;
    return $query;
}

function Db_fetch_all_obj($result, $key = null)
{
    global $mockAuthorRows;
    return $mockAuthorRows;
}

function Db_fetch_object($result)
{
    return (object) array('countofalb' => 0, 'countofedition' => 0, 'countofserie' => 0);
}

function Db_free_result($result) {}

function Db_CountRow($query)
{
    global $capturedQueries, $mockCountRows;
    $capturedQueries[] = $query;
    return $mockCountRows;
}

class User
{
    public static function minAccesslevel($level)
    {
        return !empty($_SESSION['userConnect']->user_id);
    }
}

Bdo_Cfg::setVar('user', new User());

require_once BDO_DIR . 'mvc/models/Useralbum.php';
require_once BDO_DIR . 'mvc/views/helpers/ficheauteur.php';

class Issue72View extends stdClass
{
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
        if (strtolower($name) === 'ficheauteur') {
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
    public function loadModel($name)
    {
        $this->$name = new $name();
    }
}

require_once BDO_DIR . 'mvc/controllers/Macollection.php';

function callMesAuteurs(array $get = array(), array $cookie = array())
{
    global $capturedQueries, $phpErrors;
    $capturedQueries = array();
    $phpErrors = array();
    $_SESSION = array('userConnect' => (object) array('user_id' => 9));
    $_SERVER = array('REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/macollection/mesauteurs');
    $_GET = $get;
    $_COOKIE = $cookie;
    $c = new Macollection();
    $c->view = new Issue72View();
    $c->view->fichier = 'macollection/mesauteurs';
    $c->mesAuteurs();
    return array(
        'view' => $c->view,
        'html' => $c->view->corps,
        'queries' => $capturedQueries,
        'errors' => $phpErrors,
    );
}

// 1. Hygiène CSS & Vue (exécuté une seule fois en parabd-on)
if ($parabdFlag) {
    $cssPath = $root . '/public/style/mesauteurs.css';
    $phtmlPath = $root . '/mvc/views/views_controllers/macollection/mesauteurs.phtml';
    assert72(is_file($cssPath), 'public/style/mesauteurs.css existe');
    if (is_file($cssPath)) {
        $css = file_get_contents($cssPath);
        assert72(stripos($css, '#007bff') === false, 'mesauteurs.css sans #007bff');
        assert72(strpos($css, 'object-fit: cover') !== false, 'mesauteurs.css cadre les portraits avec object-fit: cover');
    }
    $phtml = file_get_contents($phtmlPath);
    assert72(stripos($phtml, '#007bff') === false, 'mesauteurs.phtml sans #007bff');
    assert72(preg_match('/<style\b/i', $phtml) === 0, 'mesauteurs.phtml sans <style> inline');
    assert72(strpos($phtml, 'list_album') === false, 'mesauteurs.phtml n\'utilise plus <table class="list_album">');
    assert72(strpos($phtml, 'newButton') === false, 'mesauteurs.phtml n\'utilise plus <fieldset class="newButton">');
    assert72(strpos($phtml, 'mesauteurs-clear-search') !== false, 'mesauteurs.phtml possède un bouton effacer la recherche');
}

// 2. Modèle Useralbum : requêtes SQL auteurs BD + Para-BD conditionnel
$ua = new Useralbum();
$capturedQueries = array();
$ua->getUserAuteur(9, 1, 24, '', 'Tous', array('Scénariste', 'Dessinateur', 'Coloriste', 'Sculpteur', 'Designer', 'Peintre', 'Artiste'), 'works_desc');
$sqlList = $capturedQueries[0] ?? '';
assert72(strpos($sqlList, "u.flg_achat = 'N'") !== false, 'getUserAuteur exclut les futurs achats');
assert72(strpos($sqlList, 'COUNT(DISTINCT CASE WHEN id_tome > 0 THEN id_tome END) + COUNT(DISTINCT CASE WHEN id_parabd > 0 THEN id_parabd END)') !== false, 'getUserAuteur trie par nombre d\'oeuvres décroissant avec works_desc');

if ($parabdFlag) {
    assert72(strpos($sqlList, 'users_parabd') !== false && strpos($sqlList, "pi.STATUS = 'ACTIVE'") !== false && strpos($sqlList, 'parabd_item_author') !== false, 'getUserAuteur inclut les auteurs Para-BD actifs quand Para-BD actif');
    foreach (array('ILLUSTRATOR', 'SCULPTOR', 'DESIGNER', 'PAINTER', 'ARTIST') as $dbRole) {
        assert72(strpos($sqlList, $dbRole) !== false, "getUserAuteur inclut le rôle Para-BD $dbRole");
    }
    $capturedQueries = array();
    $ua->getUserAuteur(9, 1, 24, '', 'Para-BD', array('Sculpteur'), 'alpha');
    $sqlParabdOnly = $capturedQueries[0] ?? '';
    assert72(strpos($sqlParabdOnly, 'users_parabd') !== false && strpos($sqlParabdOnly, 'users_album') === false, 'rayon=Para-BD n\'interroge que les auteurs Para-BD');
    assert72(strpos($sqlParabdOnly, "pia.ROLE IN ('SCULPTOR')") !== false && strpos($sqlParabdOnly, "pia.ROLE IN ('SCULPTOR','PAINTER')") === false, 'filtre rôle Sculpteur limite aux SCULPTOR');
} else {
    assert72(strpos($sqlList, 'users_parabd') === false && strpos($sqlList, 'parabd_item') === false, 'getUserAuteur n\'interroge aucune table Para-BD quand Para-BD désactivé');
    $capturedQueries = array();
    $resOff = $ua->getUserAuteur(9, 1, 24, '', 'Para-BD', array('Scénariste'), 'alpha');
    assert72($resOff === array() && empty($capturedQueries), 'rayon=Para-BD retourne tableau vide sans requête quand Para-BD désactivé');
}

// Aucun rôle sélectionné -> retour vide sain sans SQL invalide
$capturedQueries = array();
$resEmptyRoles = $ua->getUserAuteur(9, 1, 24, '', 'Tous', array(), 'alpha');
$statEmptyRoles = $ua->getStatistiques(9, 'auteur', '', 'Tous', array(), '');
assert72($resEmptyRoles === array() && $statEmptyRoles['nbauteurs'] === 0 && empty($capturedQueries), 'aucun rôle sélectionné retourne 0 sans erreur SQL');

// 3. FicheAuteur::card() : portrait, badges, liens et échappement XSS
$helper = new FicheAuteur();
$auteurSample = (object) array(
    'auteur' => 42,
    'pseudo' => 'Moebius "<script>alert(1)</script>"',
    'nom' => 'Giraud',
    'prenom' => 'Jean',
    'img_aut' => '42.jpg',
    'nbtomes' => 12,
    'nbparabd' => 3,
    'scenar' => 1,
    'dessin' => 1,
    'color' => 0,
    'sculpt' => 1,
    'design' => 0,
    'paint' => 1,
    'artist' => 0,
);
$cardHtml = $helper->card($auteurSample, $parabdFlag);
assert72(strpos($cardHtml, '<script>alert(1)</script>') === false, 'FicheAuteur::card échappe le XSS dans le pseudo');
assert72(strpos($cardHtml, 'Giraud, Jean') !== false, 'FicheAuteur::card affiche nom et prénom');
assert72(strpos($cardHtml, 'Scénariste') !== false && strpos($cardHtml, 'Dessinateur') !== false && strpos($cardHtml, 'Coloriste') === false, 'FicheAuteur::card affiche les badges de rôles BD présents');
assert72(strpos($cardHtml, '12 albums') !== false && strpos($cardHtml, 'Voir ses séries') !== false, 'FicheAuteur::card affiche les compteurs cliquables albums & séries');
if ($parabdFlag) {
    assert72(strpos($cardHtml, 'Sculpteur') !== false && strpos($cardHtml, 'Peintre') !== false, 'FicheAuteur::card affiche les rôles Para-BD quand actif');
    assert72(strpos($cardHtml, '3 objets Para-BD') !== false && strpos($cardHtml, 'macollection/parabd?q=') !== false, 'FicheAuteur::card affiche le lien Para-BD quand actif');
} else {
    assert72(strpos($cardHtml, 'Sculpteur') === false && strpos($cardHtml, 'objets Para-BD') === false, 'FicheAuteur::card masque rôles et compteur Para-BD quand désactivé');
}

// 4. Contrôleur Macollection::mesAuteurs() + rendu mesauteurs.phtml
$mockAuthorRows = array($auteurSample);
$mockCountRows = 1;

$resDefault = callMesAuteurs(array(), array('o_etageres_auteur' => 'BD', 't_etageres_auteur' => 'Coloriste'));
assert72($resDefault['errors'] === array(), 'mesAuteurs défaut : aucun warning PHP (' . implode('; ', $resDefault['errors']) . ')');
assert72($resDefault['view']->rayon === 'Tous', 'mesAuteurs : pas de piège cookie sur rayon');
assert72(in_array('Scénariste', $resDefault['view']->travail, true) && in_array('Dessinateur', $resDefault['view']->travail, true), 'mesAuteurs : pas de piège cookie sur travail');
assert72((int) $resDefault['view']->length === 24, 'mesAuteurs : pagination 24 par défaut');
assert72(preg_match('~<option value="12"[^>]*>\s*12</option>~', $resDefault['html']) === 1, 'mesauteurs.phtml : libellé pagination 12 exact (pas 10)');
assert72(preg_match('~<option value="24"[^>]*>\s*24</option>~', $resDefault['html']) === 1, 'mesauteurs.phtml : libellé pagination 24 exact (pas 20)');
assert72(strpos($resDefault['html'], 'guide-rayon-bd.png') !== false && strpos($resDefault['html'], 'guide-rayon-mangas.png') !== false && strpos($resDefault['html'], 'guide-rayon-comics.png') !== false, 'mesauteurs.phtml : icônes Rayon alignées sur Browser/Actu BD');

if ($parabdFlag) {
    assert72(strpos($resDefault['html'], 'value="Para-BD"') !== false && strpos($resDefault['html'], 'value="Sculpteur"') !== false, 'mesauteurs.phtml affiche le rayon et les rôles Para-BD quand actif');
    $resParabdRayon = callMesAuteurs(array('rayon' => 'Para-BD', 'tri' => 'works_desc', 'length' => '48', 'l_search' => 'Moebius'));
    assert72($resParabdRayon['view']->rayon === 'Para-BD' && $resParabdRayon['view']->tri === 'works_desc' && (int) $resParabdRayon['view']->length === 48, 'mesAuteurs accepte rayon=Para-BD, tri=works_desc, length=48');
} else {
    assert72(strpos($resDefault['html'], 'value="Para-BD"') === false && strpos($resDefault['html'], 'value="Sculpteur"') === false, 'mesauteurs.phtml masque rayon et rôles Para-BD quand désactivé');
    $resParabdBlocked = callMesAuteurs(array('rayon' => 'Para-BD'));
    assert72($resParabdBlocked['view']->rayon === 'Tous', 'mesAuteurs rejette rayon=Para-BD vers Tous quand Para-BD désactivé');
}

// Soumission avec aucun rôle coché -> travail vide et état vide propre
$mockAuthorRows = array();
$mockCountRows = 0;
$resNoRole = callMesAuteurs(array('travail_submitted' => '1', 'rayon' => 'Mangas'));
assert72($resNoRole['view']->travail === array() && (int) $resNoRole['view']->nbr === 0, 'mesAuteurs : travail_submitted=1 sans rôle donne 0 auteur');
assert72(strpos($resNoRole['html'], 'Réinitialiser les filtres') !== false, 'mesauteurs.phtml propose de réinitialiser les filtres quand vide avec filtres actifs');

echo json_encode(array('checks' => $checks, 'failures' => $failures));
exit($failures ? 1 : 0);
