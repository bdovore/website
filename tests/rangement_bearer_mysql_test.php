<?php
/**
 * Rangement d'une série depuis l'app avec un vrai jeton : User::autoLogin(), puis le contrôleur et
 * sa vue. Chaque requête a son propre processus, un jeton refusé mettant fin au script.
 * Crée et supprime uniquement sa propre base aléatoire.
 */
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$requete = ($argv[1] ?? '') === '--requete' ? json_decode($argv[2], true) : null;
$database = $requete['base'] ?? 'bdovore_rangement_test_' . bin2hex(random_bytes(12));
if (!preg_match('/^bdovore_rangement_test_[a-f0-9]{24}$/D', $database)) exit(1);
define('DEBUG', false); define('DS', DIRECTORY_SEPARATOR); define('BDO_DIR', dirname(__DIR__) . '/');
define('BDO_URL', 'https://www.bdovore.test/'); define('BDO_MOBILE_API_ENABLED', true);
define('BDO_TD_WIDTH', 100); define('BDO_DB_SID', $database); define('BDO_CACHE_ENABLED', false);
class Bdo_Cache { public function load() { return false; } public function save($data) {} }
foreach (['config/mobile', 'inc/mysql.inc', 'inc/util.inc', 'inc/function.inc', 'library/Bdo/Cfg',
    'library/Bdo/Input', 'library/Bdo/Date', 'library/Bdo/Security', 'library/Bdo/Db/Schema',
    'library/Bdo/Db/Line', 'library/Bdo/Db/Select', 'library/Bdo/View', 'library/Bdo/Controller',
    'mvc/models/User', 'mvc/models/MobileAccount', 'mvc/controllers/Macollection'] as $fichier) {
    require_once BDO_DIR . $fichier . '.php';
}
$db = new mysqli(getenv('AUTH_TEST_HOST') ?: 'localhost', getenv('AUTH_TEST_USER') ?: 'root',
    getenv('AUTH_TEST_PASSWORD') === false ? 'root' : getenv('AUTH_TEST_PASSWORD'), '',
    intval(getenv('AUTH_TEST_PORT') ?: 3306), getenv('AUTH_TEST_SOCKET') ?: '/Applications/MAMP/tmp/mysql/mysql.sock');

if ($requete) {
    $_SESSION = ['ID_LANG' => '_FR'];
    $db->select_db($database); $db->set_charset('utf8mb4');
    Bdo_Cfg::setVar('connexion', $db); Bdo_Cfg::setVar('schema', new Bdo_Db_Schema());
    Bdo_Cfg::setVar('controller', 'Macollection'); Bdo_Cfg::setVar('action', 'rangerSerie');
    ob_start();
    register_shutdown_function(function () {
        $corps = ob_get_clean();
        echo json_encode(['statut' => http_response_code() ?: 200, 'corps' => json_decode($corps, true)]);
    });
    $_COOKIE = [];
    $_SERVER = ['REQUEST_METHOD' => 'POST', 'HTTP_AUTHORIZATION' => 'Bearer ' . $requete['jeton']];
    $_GET = ['api_version' => '2']; $_POST = ['id_serie' => '7', 'etagere' => $requete['etagere']];
    $user = new User();
    $user->autoLogin();
    Bdo_Cfg::setVar('user', $user);
    (new Macollection())->rangerSerie();
    exit;
}

$controles = 0; $echecs = 0;
function verifier($ok, $message) {
    global $controles, $echecs;
    $controles++;
    if (!$ok) { $echecs++; fwrite(STDERR, "ECHEC: $message\n"); }
}
function ranger($jeton, $etagere) {
    global $database;
    $requete = json_encode(['base' => $database, 'jeton' => $jeton, 'etagere' => $etagere]);
    $sortie = shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr ' . escapeshellarg(__FILE__) . ' --requete ' . escapeshellarg($requete));
    return json_decode($sortie, true) ?? ['statut' => 0, 'corps' => $sortie];
}
function etageres() {
    global $db;
    return array_column($db->query('SELECT user_id, etagere FROM users_album ORDER BY user_id')->fetch_all(MYSQLI_ASSOC), 'etagere', 'user_id');
}
function dateCollection() {
    global $db;
    return $db->query('SELECT LAST_UPDATE FROM users WHERE user_id = 1')->fetch_row()[0];
}

$creee = false;
try {
    $db->query("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $creee = true;
    $db->select_db($database); $db->set_charset('utf8mb4');
    $db->multi_query("CREATE TABLE users (
            user_id MEDIUMINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, username VARCHAR(25) NOT NULL UNIQUE, password VARCHAR(60) NOT NULL DEFAULT '', password_v2 VARCHAR(255) NULL,
            email VARCHAR(254) NOT NULL DEFAULT '', level TINYINT UNSIGNED NOT NULL DEFAULT 2, last_connect DATETIME NULL, nb_connect INT NOT NULL DEFAULT 0,
            birthday VARCHAR(10) NOT NULL DEFAULT '', location VARCHAR(20) NOT NULL DEFAULT '', image VARCHAR(15) NOT NULL DEFAULT '',
            OPEN_COLLEC CHAR(1) NOT NULL DEFAULT 'N', MSG_COLLEC TEXT NULL, CARRE_TYPE TINYINT NOT NULL DEFAULT 0, ROW_DISPLAY TINYINT NOT NULL DEFAULT 10, ABT_NEWS CHAR(1) NOT NULL DEFAULT '0',
            VAL_ALB DOUBLE NOT NULL DEFAULT 12, VAL_INT DOUBLE NOT NULL DEFAULT 30, VAL_COF DOUBLE NOT NULL DEFAULT 5, VAL_COF_TYPE CHAR(1) NOT NULL DEFAULT '0', ROWSERIE TINYINT NOT NULL DEFAULT 5,
            PREF_EXPORT VARCHAR(32) NOT NULL DEFAULT '', API_TOKEN VARCHAR(64) NULL, DATE_TOKEN DATE NULL,
            LAST_UPDATE TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, EXPLICIT_CONTENT TINYINT NOT NULL DEFAULT 0);
        CREATE TABLE lang_field (COLUMN_NAME VARCHAR(40), ID_LANG CHAR(3), TITRE_CHAMP VARCHAR(40), EXTRA_CHAMP VARCHAR(255), INFO_CHAMP TEXT, DESC_CHAMP TEXT);
        CREATE TABLE bd_tome (id_tome INT PRIMARY KEY, id_serie INT NOT NULL);
        CREATE TABLE bd_edition (id_edition INT PRIMARY KEY, id_tome INT NOT NULL);
        CREATE TABLE users_album (user_id INT, id_edition INT, flg_achat CHAR(1) DEFAULT 'N', flg_num CHAR(1) DEFAULT 'N',
            etagere VARCHAR(100) NULL, PRIMARY KEY (user_id, id_edition));
        INSERT INTO bd_tome VALUES (1, 7); INSERT INTO bd_edition VALUES (1, 1);
        INSERT INTO users_album (user_id, id_edition, etagere) VALUES (1, 1, 'Avant'), (2, 1, 'Autre membre');"
        . file_get_contents(BDO_DIR . 'sql/2026-11-12-mobile-account.sql')
        . file_get_contents(BDO_DIR . 'sql/2026-11-17-email-verification.sql'));
    do { if ($resultat = $db->store_result()) $resultat->free(); } while ($db->more_results() && $db->next_result());
    $db->query("INSERT INTO users (username, password, password_v2, LAST_UPDATE) VALUES
        ('membre', 'migrated', 'empreinte', '2026-12-01 10:00:00'), ('autre', 'migrated', 'empreinte', '2026-12-01 10:00:00')");
    $comptes = new MobileAccount($db, function () { return true; });
    $jeton = $comptes->rememberIssue($comptes->findUser('membre'));

    $reponse = ranger($jeton, 'Salon');
    verifier($reponse['statut'] === 200 && ($reponse['corps']['error'] ?? null) === '' && $reponse['corps']['changed'] === 1,
        'jeton valide : série rangée ' . json_encode($reponse));
    verifier(etageres() === [1 => 'Salon', 2 => 'Autre membre'], 'seule la collection du membre du jeton est rangée');
    verifier(($reponse['corps']['previous_timestamp'] ?? null) === '2026-12-01 10:00:00'
        && ($reponse['corps']['timestamp'] ?? null) === dateCollection(), 'dates avant et après le rangement');

    $db->query("UPDATE users SET LAST_UPDATE = '2026-12-02 10:00:00' WHERE user_id = 1");
    $reponse = ranger($jeton, 'Salon');
    verifier($reponse['corps'] === ['changed' => 0, 'error' => '', 'timestamp' => '2026-12-02 10:00:00',
        'previous_timestamp' => '2026-12-02 10:00:00'], 'rangement identique : date courante renvoyée ' . json_encode($reponse));
    verifier(dateCollection() === '2026-12-02 10:00:00', 'rangement identique : date courante non modifiée');

    $comptes->revokeToken($jeton);
    foreach (['révoqué' => $jeton, 'inconnu' => 'bdo2_' . str_repeat('a', 64), 'malformé' => 'x'] as $cas => $refuse) {
        $reponse = ranger($refuse, 'Refusé');
        verifier($reponse['statut'] === 401 && ($reponse['corps']['error']['code'] ?? null) === 'invalid_session',
            "jeton $cas : 401 attendu " . json_encode($reponse));
    }
    verifier(etageres() === [1 => 'Salon', 2 => 'Autre membre'], 'jeton refusé : aucune écriture');
} finally {
    if ($creee) $db->query("DROP DATABASE `$database`");
}
echo "$controles contrôles, $echecs échec(s).\n";
exit($echecs ? 1 : 0);
