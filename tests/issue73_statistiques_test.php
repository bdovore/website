<?php
/**
 * Tests d'acceptation et de non-régression pour l'issue #73 (Statistiques) :
 * - Modèle CollectionStats::getDetaillees() (lus/non lus, rayons, attributs, notes, Para-BD ON/OFF, cas vides)
 * - Vue statistiques.phtml (KPIs enrichis, répartition rayons, attributs, lien L'Addition, Top 10/20, aide ?, cas limites)
 * - Hygiène V2 : public/style/statistiques.css et statistiques.phtml sans #007bff, sans <style> inline ni lightsteelblue
 * Exécution : php -d xdebug.mode=off tests/issue73_statistiques_test.php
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

$checks = 0;
$failures = 0;
$phpErrors = array();

set_error_handler(function ($severity, $message, $file, $line) use (&$phpErrors) {
    $phpErrors[] = "PHP($severity): $message ($file:$line)";
    return true;
});

function assert73($condition, $message)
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
require_once BDO_DIR . 'library/Bdo/Input.php';
require_once BDO_DIR . 'mvc/models/CollectionStats.php';

$statsQueries = array();
$statsQueue = array();

function Db_query($query)
{
    global $statsQueries;
    $statsQueries[] = $query;
    return count($statsQueries);
}

function Db_fetch_object($res)
{
    global $statsQueue;
    return $statsQueue ? array_shift($statsQueue) : null;
}

function Db_free_result($res) {}

class User
{
    public static function minAccesslevel($level)
    {
        return !empty($_SESSION['userConnect']->user_id);
    }
}

class Useralbum
{
    public function getStatistiques($userId)
    {
        return array('nbtomes' => 80, 'nbeditions' => 85, 'nbintegrales' => 4, 'nbseries' => 14, 'nbcoffrets' => 2, 'nbfuturs_achats' => 6);
    }
}

class Issue73View extends stdClass
{
    public $fichier = 'macollection/statistiques';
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
    public $CollectionStats;
    public function loadModel($name)
    {
        $this->$name = new $name();
    }
}

require_once BDO_DIR . 'mvc/controllers/Macollection.php';

function renderStatsView(array $vars)
{
    global $phpErrors;
    $phpErrors = array();
    $_SERVER['REQUEST_URI'] = '/macollection/statistiques';
    $view = new Issue73View();
    foreach ($vars as $k => $v) {
        $view->$k = $v;
    }
    ob_start();
    require BDO_DIR . 'mvc/views/views_controllers/macollection/statistiques.phtml';
    return array('html' => ob_get_clean(), 'errors' => $phpErrors);
}

// -----------------------------------------------------------------------------
// 1. Hygiène CSS & Vue V2
// -----------------------------------------------------------------------------
$cssPath = $root . '/public/style/statistiques.css';
$viewPath = $root . '/mvc/views/views_controllers/macollection/statistiques.phtml';
assert73(is_file($cssPath), 'public/style/statistiques.css existe');
assert73(is_file($viewPath), 'statistiques.phtml existe');

$css = file_get_contents($cssPath);
assert73(stripos($css, '#007bff') === false, 'statistiques.css sans #007bff');
assert73(strpos($css, '#292420') !== false, 'statistiques.css utilise le tooltip sombre #292420');
assert73(strpos($css, 'stats-charts-grid') !== false && strpos($css, 'repeat(2') !== false, 'statistiques.css définit la grille 2 colonnes');

$phtml = file_get_contents($viewPath);
assert73(stripos($phtml, '#007bff') === false, 'statistiques.phtml sans #007bff');
assert73(preg_match('/<style\b/i', $phtml) === 0, 'statistiques.phtml sans <style> inline');
assert73(stripos($phtml, 'lightsteelblue') === false, 'statistiques.phtml a supprimé le style legacy lightsteelblue');

// -----------------------------------------------------------------------------
// 2. CollectionStats::getDetaillees() : calculs, Para-BD ON/OFF et cas limites
// -----------------------------------------------------------------------------
$model = new CollectionStats();

// Utilisateur invalide -> zéro requête, structure complète
$statsQueries = array();
$zeroUser = $model->getDetaillees(0, true);
assert73(empty($statsQueries) && $zeroUser['nb_albums'] === 0 && $zeroUser['moyenne_note'] === null, 'getDetaillees(0) n\'interroge pas la base et retourne des valeurs nulles/0');

// Collection peuplée avec Para-BD actif
$statsQueries = array();
$statsQueue = array(
    (object) array(
        'nb_albums' => 80,
        'nb_lus' => 60,
        'nb_non_lus' => 20,
        'nb_bd' => 50,
        'nb_mangas' => 20,
        'nb_comics' => 10,
        'nb_eo' => 15,
        'nb_dedicace' => 4,
        'nb_num' => 3,
        'nb_pret' => 2,
        'nb_cadeau' => 7,
    ),
    (object) array(
        'nb_notes' => 25,
        'moyenne_note' => '8.44',
    ),
    (object) array(
        'nb_parabd' => 9,
    ),
);
$full = $model->getDetaillees(12, true);
assert73(count($statsQueries) === 3, 'getDetaillees avec Para-BD actif exécute 3 requêtes agrégées');
assert73(strpos($statsQueries[0], "ua.flg_achat = 'N'") !== false, 'getDetaillees exclut les futurs achats des stats possédées');
assert73(strpos($statsQueries[2], "i.STATUS = 'ACTIVE'") !== false && strpos($statsQueries[2], "c.STATE = 'OWNED'") !== false, 'getDetaillees filtre les objets Para-BD actifs possédés');
assert73($full['nb_albums'] === 80 && $full['nb_lus'] === 60 && $full['nb_non_lus'] === 20, 'getDetaillees : totaux lus/non lus exacts');
assert73($full['pct_lus'] === 75.0, 'getDetaillees : pct_lus = 75.0');
assert73($full['pct_bd'] === 62.5 && $full['pct_mangas'] === 25.0 && $full['pct_comics'] === 12.5, 'getDetaillees : pourcentages rayons exacts');
assert73($full['nb_eo'] === 15 && $full['nb_dedicace'] === 4 && $full['nb_num'] === 3 && $full['nb_pret'] === 2 && $full['nb_cadeau'] === 7, 'getDetaillees : compteurs attributs exacts');
assert73($full['nb_notes'] === 25 && $full['moyenne_note'] === 8.44, 'getDetaillees : note moyenne exacte');
assert73($full['nb_parabd'] === 9, 'getDetaillees : nb_parabd exact');

// Para-BD désactivé -> 2 requêtes seulement, nb_parabd = 0
$statsQueries = array();
$statsQueue = array(
    (object) array('nb_albums' => 10, 'nb_lus' => 5, 'nb_non_lus' => 5, 'nb_bd' => 10, 'nb_mangas' => 0, 'nb_comics' => 0, 'nb_eo' => 0, 'nb_dedicace' => 0, 'nb_num' => 0, 'nb_pret' => 0, 'nb_cadeau' => 0),
    (object) array('nb_notes' => 0, 'moyenne_note' => null),
);
$noParabd = $model->getDetaillees(12, false);
assert73(count($statsQueries) === 2 && $noParabd['nb_parabd'] === 0, 'getDetaillees(parabdEnabled=false) n\'interroge pas users_parabd');
assert73($noParabd['moyenne_note'] === null, 'getDetaillees sans note retourne moyenne_note=null');

// Collection vide -> pas de division par zéro
$statsQueries = array();
$statsQueue = array(
    (object) array('nb_albums' => 0, 'nb_lus' => 0, 'nb_non_lus' => 0, 'nb_bd' => 0, 'nb_mangas' => 0, 'nb_comics' => 0, 'nb_eo' => 0, 'nb_dedicace' => 0, 'nb_num' => 0, 'nb_pret' => 0, 'nb_cadeau' => 0),
    (object) array('nb_notes' => 0, 'moyenne_note' => null),
);
$empty = $model->getDetaillees(12, false);
assert73($empty['pct_lus'] === 0.0 && $empty['pct_bd'] === 0.0 && $empty['pct_mangas'] === 0.0 && $empty['pct_comics'] === 0.0, 'getDetaillees collection vide : 0% sans division par zéro');

// -----------------------------------------------------------------------------
// 3. Rendu statistiques.phtml : nominal + cas limites
// -----------------------------------------------------------------------------
$resFull = renderStatsView(array(
    'stat' => array('nbtomes' => 80, 'nbeditions' => 85, 'nbintegrales' => 4, 'nbseries' => 14, 'nbcoffrets' => 2, 'nbfuturs_achats' => 6),
    'statsDetaillees' => $full,
    'parabdEnabled' => true,
    'nb_series_a_completer' => 5,
));
assert73($resFull['errors'] === array(), 'statistiques.phtml nominal : aucun warning PHP (' . implode('; ', $resFull['errors']) . ')');
assert73(strpos($resFull['html'], 'macollection/addition') !== false, 'statistiques.phtml contient un lien vers L\'Addition');
assert73(strpos($resFull['html'], '75,0 %') !== false && strpos($resFull['html'], '60 lus') !== false && strpos($resFull['html'], '20 à lire') !== false, 'statistiques.phtml affiche progression de lecture');
assert73(strpos($resFull['html'], '8,44 / 10') !== false && strpos($resFull['html'], '25 avis') !== false, 'statistiques.phtml affiche note moyenne et nombre d\'avis');
assert73(strpos($resFull['html'], '9') !== false && strpos($resFull['html'], 'objets possédés') !== false, 'statistiques.phtml affiche le KPI Para-BD quand actif et > 0');
assert73(strpos($resFull['html'], '62,5 %') !== false && strpos($resFull['html'], '25,0 %') !== false && strpos($resFull['html'], '12,5 %') !== false, 'statistiques.phtml affiche la répartition BD/Mangas/Comics');
assert73(strpos($resFull['html'], 'Éditions originales') !== false && strpos($resFull['html'], 'Dédicacés') !== false && strpos($resFull['html'], 'Numériques') !== false && strpos($resFull['html'], 'Prêtés') !== false && strpos($resFull['html'], 'Cadeaux') !== false, 'statistiques.phtml affiche les 5 attributs d\'exemplaires');
assert73(strpos($resFull['html'], 'chart-genre') !== false && strpos($resFull['html'], 'chart-editeur') !== false && strpos($resFull['html'], 'chart-auteur') !== false && strpos($resFull['html'], 'chart-notes') !== false, 'statistiques.phtml rend les 4 conteneurs graphiques');
assert73(substr_count($resFull['html'], '>Top 10<') === 3 && substr_count($resFull['html'], '>Top 20<') === 3, 'statistiques.phtml propose Top 10 | Top 20 sur les 3 classements');
assert73(strpos($resFull['html'], '1,5 pt') !== false && strpos($resFull['html'], '1 pt') !== false, 'statistiques.phtml explique le score auteur (1,5 / 1)');
assert73(strpos($resFull['html'], '5') !== false && strpos($resFull['html'], 'macollection/seriecomplete') !== false, 'statistiques.phtml affiche le lien Séries à compléter');

// Cas limite : collection vide, 0 note, Para-BD désactivé
$resEmpty = renderStatsView(array(
    'stat' => array('nbtomes' => 0, 'nbeditions' => 0, 'nbintegrales' => 0, 'nbseries' => 0, 'nbcoffrets' => 0, 'nbfuturs_achats' => 0),
    'statsDetaillees' => $empty,
    'parabdEnabled' => false,
    'nb_series_a_completer' => 0,
));
assert73($resEmpty['errors'] === array(), 'statistiques.phtml collection vide : aucun warning PHP');
assert73(strpos($resEmpty['html'], 'Aucune note enregistrée') !== false, 'statistiques.phtml 0 note : message propre');
assert73(strpos($resEmpty['html'], 'objets possédés') === false && strpos($resEmpty['html'], 'objet possédé') === false, 'statistiques.phtml masque KPI Para-BD quand désactivé/0');
assert73(strpos($resEmpty['html'], 'Toutes vos séries suivies sont complètes') !== false, 'statistiques.phtml 0 série à compléter : message propre');

// -----------------------------------------------------------------------------
// 4. Intégration contrôleur Macollection::statistiques()
// -----------------------------------------------------------------------------
$statsQueries = array();
$statsQueue = array(
    (object) array('nb_albums' => 80, 'nb_lus' => 60, 'nb_non_lus' => 20, 'nb_bd' => 50, 'nb_mangas' => 20, 'nb_comics' => 10, 'nb_eo' => 15, 'nb_dedicace' => 4, 'nb_num' => 3, 'nb_pret' => 2, 'nb_cadeau' => 7),
    (object) array('nb_notes' => 25, 'moyenne_note' => '8.44'),
    (object) array('nb_parabd' => 9),
);
$phpErrors = array();
$_SESSION = array('userConnect' => (object) array('user_id' => 12));
$_SERVER = array('REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/macollection/statistiques');
$ctrlStats = new Macollection();
$ctrlStats->view = new Issue73View();
$ctrlStats->statistiques();
assert73($phpErrors === array(), 'Macollection::statistiques() sans warning PHP');
assert73($ctrlStats->view->parabdEnabled === true && $ctrlStats->view->statsDetaillees['nb_parabd'] === 9, 'Macollection::statistiques() câble CollectionStats et parabdEnabled');
assert73(strpos($ctrlStats->view->corps, '8,44 / 10') !== false && strpos($ctrlStats->view->corps, '75,0 %') !== false, 'Macollection::statistiques() rend la vue statistiques.phtml enrichie');

echo "$checks contrôles, $failures échec(s).\n";
exit($failures ? 1 : 0);
