<?php
/** Exécuter avec les mêmes variables ADMIN_TEST_* que browser_catalogue_mysql_test.php. */
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(getenv('ADMIN_TEST_HOST') ?: 'localhost', getenv('ADMIN_TEST_USER') ?: 'root',
    getenv('ADMIN_TEST_PASSWORD') === false ? 'root' : getenv('ADMIN_TEST_PASSWORD'), '',
    (int)(getenv('ADMIN_TEST_PORT') ?: 3306), getenv('ADMIN_TEST_SOCKET') ?: ini_get('mysqli.default_socket'));
define('DEBUG', false);
class Bdo_Cfg {
    public static function getVar($name) { global $db; return $name === 'connexion' ? $db : false; }
}
class Bdo_Db_Line {}
class Bdo_Controller {
    public $Serie, $view, $layout, $vars;
    public function loadModel($name) {
        $this->Serie = (new ReflectionClass($name))->newInstanceWithoutConstructor();
    }
    public function set_var($vars) { $this->vars = $vars; }
    public function render() {}
}
$root = dirname(__DIR__);
define('BDO_DIR', $root . '/');
define('DS', DIRECTORY_SEPARATOR);
require_once $root . '/inc/util.inc.php';
require_once $root . '/inc/mysql.inc.php';
require_once $root . '/mvc/models/Serie.php';
require_once $root . '/mvc/controllers/Liste_serie_bd.php';

$database = 'admin_test_index_' . getmypid();
$db->query("CREATE DATABASE `$database` CHARACTER SET utf8mb4");
try {
    $db->select_db($database);
    $db->set_charset('utf8mb4');
    $db->query('CREATE TABLE bd_serie (ID_SERIE INT PRIMARY KEY, NOM VARCHAR(100))');
    $db->query("INSERT INTO bd_serie VALUES (1,'Astérix'), (2,'Blake'), (3,'Achille Talon'), (4,'13 Rue de la Gare'), (5,'0 heure')");
    $checks = 0;
    $expected = array('A' => array('Achille Talon', 'Astérix'), 'B' => array('Blake'), 'Z' => array(),
        '0' => array('0 heure'), '1' => array('13 Rue de la Gare'));
    $cases = array(
        array(null, 'A'), array('A', 'A'), array('b', 'B'), array('Z', 'Z'),
        array('0', '0'), array('1', '1'), array('13', 'A'),
        array("B'", 'A'), array(array('B'), 'A')
    );
    $id = 5;
    foreach (array('.', "'", '(', '[', '+', '@', 'É', '…', '%', '_', '!', '"', '&', '\\') as $initiale) {
        $nom = $initiale.'Test';
        $id++;
        $db->query("INSERT INTO bd_serie VALUES ($id, '".$db->real_escape_string($nom)."')");
        $expected[$initiale] = array($nom);
        $cases[] = array($initiale, $initiale);
    }
    foreach (array('Index', 'SiteMap') as $action) {
        foreach ($cases as list($input, $letter)) {
            $_GET = array('lettre' => $input);
            $controller = new Liste_serie_bd();
            $controller->view = $controller;
            $controller->$action();
            if (array_column($controller->vars['dbs_serie'], 'NOM_SERIE') !== $expected[$letter] ||
                ($action === 'Index' && $controller->vars['PAGETITLE'] !== 'Toutes les séries : '.htmlspecialchars($letter, ENT_QUOTES, 'UTF-8')) ||
                ($action === 'SiteMap' && $controller->layout !== 'sitemap')) {
                throw new RuntimeException("Échec de $action pour ".json_encode($input));
            }
            $checks++;
        }
    }
    echo "$checks contrôles MySQL de l’index et du sitemap réussis.\n";
} finally {
    $db->query("DROP DATABASE `$database`");
}
