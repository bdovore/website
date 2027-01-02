<?php
/** Creates and drops only its own per-process database. Never loads production config. */
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$legacyOnly = in_array('--legacy-only', $argv, true);
$database = 'bdovore_auth_test_' . bin2hex(random_bytes(12));
$createdDatabase = false;
$db = new mysqli(getenv('AUTH_TEST_HOST') ?: 'localhost', getenv('AUTH_TEST_USER') ?: 'root', getenv('AUTH_TEST_PASSWORD') === false ? 'root' : getenv('AUTH_TEST_PASSWORD'), '',
    intval(getenv('AUTH_TEST_PORT') ?: 3306), getenv('AUTH_TEST_SOCKET') ?: '/Applications/MAMP/tmp/mysql/mysql.sock');
$checks = 0; $failures = 0;
function check($condition, $message) { global $checks, $failures; $checks++; if (!$condition) { $failures++; fwrite(STDERR, "ECHEC: $message\n"); } }
function rejects($callback, $status, $message) { try { $callback(); check(false, $message); } catch (MobileAccountException $e) { check($e->status === $status, $message . ' (HTTP ' . $e->status . ')'); } }
define('DEBUG', false); define('DS', DIRECTORY_SEPARATOR); define('BDO_DIR', dirname(__DIR__) . '/'); define('BDO_URL', 'https://www.bdovore.test/'); define('BDO_MOBILE_API_ENABLED', !$legacyOnly);
define('BDO_TD_WIDTH', 100);
require_once BDO_DIR . 'config/mobile.php';
class Bdo_Cfg {
    private static $values = array();
    public static function getVar($key) { return self::$values[$key] ?? null; }
    public static function setVar($key, $value) { self::$values[$key] = $value; }
    public static function schema() { return self::getVar('schema'); }
    public static function user() { return self::getVar('user'); }
}
require_once BDO_DIR . 'inc/mysql.inc.php';
require_once BDO_DIR . 'inc/util.inc.php';
require_once BDO_DIR . 'inc/function.inc.php';
require_once BDO_DIR . 'library/Bdo/Db/Line.php';
require_once BDO_DIR . 'library/Bdo/Db/Select.php';
require_once BDO_DIR . 'mvc/models/User.php';
require_once BDO_DIR . 'mvc/models/MobileAccount.php';
require_once BDO_DIR . 'library/Bdo/View.php';
require_once BDO_DIR . 'library/Bdo/Controller.php';
require_once BDO_DIR . 'mvc/controllers/Auth.php';
require_once BDO_DIR . 'mvc/controllers/Apicompte.php';

// A separate connection competes with the parent while its replacement is paused.
if (in_array('--challenge-worker', $argv, true)) {
    if (!preg_match('/^bdovore_auth_test_[a-f0-9]{24}$/D', $argv[2] ?? '')) exit(1);
    $db->select_db($argv[2]); $db->set_charset('utf8mb4');
    try {
        (new MobileAccount($db, function () { return true; }))->forgotPassword(array('username' => 'challenge-race', 'email' => 'race@example.test'), 'race-worker');
        echo json_encode(array('status' => 200));
    } catch (MobileAccountException $e) { echo json_encode(array('status' => $e->status, 'code' => $e->errorCode)); }
    exit;
}

try {
    $db->query("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $createdDatabase = true;
    $db->select_db($database); $db->set_charset('utf8mb4');
    $db->query("CREATE TABLE users (
        user_id MEDIUMINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, username VARCHAR(25) NOT NULL UNIQUE, password VARCHAR(60) NOT NULL DEFAULT '', password_v2 VARCHAR(255) NULL,
        email VARCHAR(100) NOT NULL DEFAULT '', level TINYINT UNSIGNED NOT NULL DEFAULT 2,
        last_connect DATETIME NULL, nb_connect INT NOT NULL DEFAULT 0, birthday VARCHAR(10) NOT NULL DEFAULT '', location VARCHAR(20) NOT NULL DEFAULT '', image VARCHAR(15) NOT NULL DEFAULT '',
        OPEN_COLLEC CHAR(1) NOT NULL DEFAULT 'N', MSG_COLLEC TEXT NULL, CARRE_TYPE TINYINT NOT NULL DEFAULT 0, ROW_DISPLAY TINYINT NOT NULL DEFAULT 10, ABT_NEWS ENUM('0','1') NOT NULL DEFAULT '0',
        VAL_ALB DOUBLE NOT NULL DEFAULT 12, VAL_INT DOUBLE NOT NULL DEFAULT 30, VAL_COF DOUBLE NOT NULL DEFAULT 5, VAL_COF_TYPE CHAR(1) NOT NULL DEFAULT '0', ROWSERIE TINYINT NOT NULL DEFAULT 5,
        PREF_EXPORT VARCHAR(30) NOT NULL DEFAULT '', API_TOKEN VARCHAR(64) NULL, DATE_TOKEN DATE NULL, LAST_UPDATE TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, EXPLICIT_CONTENT TINYINT NOT NULL DEFAULT 0
    ) ENGINE=MyISAM");
    $migration = file_get_contents(BDO_DIR . 'sql/2026-11-12-mobile-account.sql');
    // Applying twice must not invalidate any previous data.
    foreach ($legacyOnly ? array() : array(1, 2) as $run) {
        $db->multi_query($migration);
        do { if ($result = $db->store_result()) $result->free(); } while ($db->more_results() && $db->next_result());
    }
    foreach (array(1, 2) as $run) {
        $db->multi_query(file_get_contents(BDO_DIR . 'sql/2026-11-17-email-verification.sql'));
        do { if ($result = $db->store_result()) $result->free(); } while ($db->more_results() && $db->next_result());
    }
    Bdo_Cfg::setVar('connexion', $db);
    // Real legacy model writer and reader, with a fresh schema instead of the website cache.
    $schema = new class($db, $database) {
        public $schema; public $dbColumn = array(); public $dbConstraint = array();
        public function __construct($db, $database) {
            $this->schema = $database;
            $columns = $db->query("SELECT * FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='$database'");
            while ($column = $columns->fetch_object()) {
                $column->TITRE_CHAMP = $column->COLUMN_NAME; $column->EXTRA_CHAMP = '';
                if ($column->DATA_TYPE === 'enum') $column->TAB_CHECK_VALUE = array('0', '1');
                $this->dbColumn[$column->TABLE_NAME][$column->COLUMN_NAME] = $column;
            }
            $keys = $db->query("SELECT k.TABLE_NAME,k.COLUMN_NAME,k.CONSTRAINT_NAME,c.CONSTRAINT_TYPE FROM information_schema.TABLE_CONSTRAINTS c JOIN information_schema.KEY_COLUMN_USAGE k USING (TABLE_NAME,CONSTRAINT_NAME,CONSTRAINT_SCHEMA) WHERE c.CONSTRAINT_SCHEMA='$database'");
            while ($key = $keys->fetch_object()) $this->dbConstraint[$key->TABLE_NAME][$key->CONSTRAINT_NAME][$key->COLUMN_NAME] = $key;
        }
        public function is_table($name) { return isset($this->dbColumn[$name]); }
    };
    Bdo_Cfg::setVar('schema', $schema);
    if ($legacyOnly) {
        $db->query("INSERT INTO users (username,password,email) VALUES ('historique','" . md5('ancien') . "','same@example.test')");
        $token = (new User())->getToken('historique', 'ancien');
        check($token['Error'] === '' && preg_match('/^1-[a-f0-9]+$/D', $token['Token']), 'connexion historique avec API mobile désactivée');
        $_SERVER = array(); $_POST = array(); $_COOKIE = array(); $_SESSION = array(); $_GET = array('API_TOKEN' => $token['Token']);
        $legacyUser = new User(); $legacyUser->autoLogin(); Bdo_Cfg::setVar('user', $legacyUser);
        check($_SESSION['userConnect']->user_id == 1, 'authentification historique dans le bootstrap avec API mobile désactivée');
        $legacyTimestamp = $db->query('SELECT LAST_UPDATE FROM users WHERE user_id=1')->fetch_object()->LAST_UPDATE;
        $legacyUser->addNbConnect();
        $counted = $db->query('SELECT nb_connect, last_connect, LAST_UPDATE FROM users WHERE user_id=1')->fetch_object();
        check(intval($counted->nb_connect) === 1 && !empty($counted->last_connect), 'comptage de connexion web avec API mobile désactivée');
        check($counted->LAST_UPDATE === $legacyTimestamp && (new User())->verifyToken($token['Token']) == 1, 'comptage web conserve le jeton et le timestamp collection');
        require_once BDO_DIR . 'mvc/controllers/Getjson.php';
        Bdo_Cfg::setVar('controller', 'Getjson'); Bdo_Cfg::setVar('action', 'Index');
        $_GET['data'] = 'Userpref'; $_GET['compress'] = 0;
        ob_start(); (new GetJSON())->Index(); $preferences = json_decode(ob_get_clean(), true);
        check($preferences === array('OpenCollec' => false, 'ExplicitContent' => false), 'API historique Userpref avec API mobile désactivée');
        check((new User())->getToken('historique', 'incorrect')['Error'] !== '', 'mauvais mot de passe historique refusé avec API mobile désactivée');
        check((new User())->getToken('absent', 'incorrect')['Token'] === null, 'utilisateur inconnu sans avertissement ni jeton');
        session_save_path(sys_get_temp_dir()); session_id('bdovoretest' . bin2hex(random_bytes(12))); session_start();
        $_GET = array(); $_COOKIE = array('PHPSESSID' => session_id()); $_SESSION = array();
        $_POST = array('submitLoginConnect' => '1', 'user_login' => 'same@example.test', 'user_password' => 'ancien', 'csrf_token' => adminCsrfToken('account-auth'));
        (new User())->autoLogin();
        check(empty($_SESSION['userConnect']->user_id), 'e-mail historique non vérifié refusé même avec API désactivée');
        $db->query('UPDATE users SET email_verified_at=NOW(), email_verified_address=email, LAST_UPDATE=LAST_UPDATE WHERE user_id=1');
        $_POST['csrf_token'] = adminCsrfToken('account-auth');
        (new User())->autoLogin();
        check($_SESSION['userConnect']->user_id == 1, 'connexion web par e-mail vérifié avec API désactivée');
        $db->query("INSERT INTO users (username,password,email) VALUES ('second-account','" . md5('second') . "','same@example.test')");
        $db->query('UPDATE users SET email_verified_at=NOW(), email_verified_address=email, LAST_UPDATE=LAST_UPDATE WHERE user_id=2');
        $_SESSION = array(); $_POST['csrf_token'] = adminCsrfToken('account-auth');
        $web = new User(); $web->autoLogin();
        check(!empty($web->loginNeedsPseudo) && empty($_SESSION['userConnect']->user_id), 'connexion web partagée demande le pseudo sans choisir le premier compte');
        $_POST['user_pseudo'] = 'second-account'; $_POST['user_password'] = 'second'; $_POST['csrf_token'] = adminCsrfToken('account-auth');
        (new User())->autoLogin();
        check($_SESSION['userConnect']->user_id == 2, 'précision du pseudo ouvre la bonne collection web');
        $_POST['csrf_token'] = 'invalid';
        (new User())->autoLogin();
        check($_SESSION['userConnect']->user_id == 2, 'CSRF invalide ne déconnecte pas une session existante');
        // Le panneau passe par le vrai bootstrap User puis le vrai contrôleur web.
        require_once BDO_DIR . 'mvc/controllers/Compte.php';
        Bdo_Cfg::setVar('controller', 'Compte'); Bdo_Cfg::setVar('action', 'Connexion');
        $_SESSION = array();
        $_SERVER['REQUEST_METHOD'] = 'POST'; $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
        $_POST['account_login_form'] = 'floating'; $_POST['csrf_token'] = adminCsrfToken('account-auth');
        $web = new User(); $web->autoLogin(); Bdo_Cfg::setVar('user', $web);
        ob_start(); (new Compte())->Connexion(); $inline = json_decode(ob_get_clean(), true);
        check($inline['authenticated'] === true && $_SESSION['userConnect']->user_id == 2, 'login flottant ouvre la bonne collection via la session web avec API mobile désactivée');
        $_SESSION = array(); $_POST['csrf_token'] = 'invalid';
        $web = new User(); $web->autoLogin(); Bdo_Cfg::setVar('user', $web);
        ob_start(); (new Compte())->Connexion(); $inline = json_decode(ob_get_clean(), true);
        check($inline['authenticated'] === false && empty($_SESSION['userConnect']->user_id) && http_response_code() === 401, 'login flottant avec CSRF invalide ne crée aucune session');
        unset($_SERVER['HTTP_X_REQUESTED_WITH']);
        $_POST = array(); $_SESSION = array('userConnect' => (object) array('email' => 'same@example.test', 'level' => 2));
        (new User())->autoLogin();
        check(empty($_SESSION['userConnect']->user_id) && $_SESSION['userConnect']->level === 5, 'ancien profil OpenID seul ne suffit jamais à authentifier');

        // Real website flows with the native API disabled and mail captured locally.
        class EmailTestCompte extends Compte {
            public static $service;
            protected function accountService() { return self::$service; }
            public function loadModel($model) {
                parent::loadModel($model);
                // Keep the real User reader, without connecting to the separate forum DB.
                if ($model === 'User') $this->User = new class extends User {
                    public function hasForumAccount($username) { return false; }
                };
            }
        }
        $renderProfile = function () {
            $request = array($_GET, $_POST, $_SERVER);
            $_GET = array('mobile' => 'T'); $_POST = array(); $_SERVER['REQUEST_METHOD'] = 'GET';
            Bdo_Cfg::setVar('action', 'Index');
            Bdo_Cfg::setVar('user', $_SESSION['userConnect']);
            $controller = new EmailTestCompte();
            $controller->view->layout = 'account';
            $controller->view->a_phtmlFile = array('BODY' => 'compte/index');
            ob_start(); $controller->Index(); $html = ob_get_clean();
            list($_GET, $_POST, $_SERVER) = $request;
            return $html;
        };
        $clock = time(); $messages = array();
        $service = new MobileAccount($db, function ($email, $subject, $body) use (&$messages) { $messages[] = compact('email', 'subject', 'body'); return true; }, function () use (&$clock) { return $clock; });
        EmailTestCompte::$service = $service;
        $_SESSION = array(); $_GET = array('act' => 'post');
        $_SERVER = array('REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => 'web-registration');
        $_POST = array('NewUser' => 'web-pending', 'NewEmail' => 'same@example.test', 'NewPass1' => 'web-password', 'Newpass2' => 'web-password', 'csrf_token' => adminCsrfToken('account'));
        Bdo_Cfg::setVar('controller', 'Compte'); Bdo_Cfg::setVar('action', 'Inscription');
        ob_start(); (new EmailTestCompte())->Inscription(); $html = ob_get_clean();
        $pending = $service->findUser('web-pending');
        check(intval($pending->level) === 98 && !AccountSecurity::emailVerified($pending) && $_SESSION['account_confirmation']['purpose'] === 'register' && !empty($_SESSION['account_confirmation']['expires_at']) && $html === '' && http_response_code() === 303, 'inscription web redirige en PRG vers la confirmation même API désactivée');
        $_GET = array(); $_POST = array(); $_SERVER['REQUEST_METHOD'] = 'GET';
        Bdo_Cfg::setVar('action', 'Confirmation'); http_response_code(200);
        ob_start(); (new EmailTestCompte())->Confirmation(); $confirmHtml = ob_get_clean();
        check(strpos($confirmHtml, 'Code reçu') !== false, 'GET compte/confirmation affiche la saisie du code après redirection PRG');
        Bdo_Cfg::setVar('action', 'Inscription');
        ob_start(); (new EmailTestCompte())->Inscription(); $signupWithPendingHtml = ob_get_clean();
        check(strpos($signupWithPendingHtml, 'compte/confirmation') !== false, 'GET compte/inscription propose de revenir saisir le code en cours');
        $savedPending = $_SESSION['account_confirmation'];
        $_SESSION['account_confirmation']['expires_at'] = time() - 1;
        Bdo_Cfg::setVar('action', 'Confirmation');
        ob_start(); (new EmailTestCompte())->Confirmation(); $expiredConfirmHtml = ob_get_clean();
        check(empty($_SESSION['account_confirmation']) && strpos($expiredConfirmHtml, 'compte/inscription') !== false, 'confirmation d’inscription expirée renvoie vers le formulaire d’inscription');
        $_SESSION['account_confirmation'] = $savedPending;
        preg_match('/[0-9]{8}/', end($messages)['body'], $match);
        $expectedLink = rtrim(BDO_URL, '/') . '/compte/confirmation?c=' . $savedPending['challenge_id'] . '&code=' . $match[0];
        check(strpos(end($messages)['body'], $expectedLink) !== false, 'e-mail d’inscription contient le lien direct avec code prérempli');
        // Ouverture du lien depuis un autre navigateur (session vide) : le GET ne consomme pas le code.
        $_SESSION = array(); $_GET = array('c' => $savedPending['challenge_id'], 'code' => $match[0]); $_POST = array(); $_SERVER['REQUEST_METHOD'] = 'GET';
        Bdo_Cfg::setVar('action', 'Confirmation'); http_response_code(200);
        ob_start(); (new EmailTestCompte())->Confirmation(); $linkRedirectHtml = ob_get_clean();
        check($linkRedirectHtml === '' && http_response_code() === 303 && intval($service->findUser('web-pending')->level) === 98 && ($_SESSION['account_confirmation']['prefill_code'] ?? '') === $match[0], 'clic GET sur le lien d’inscription restaure la session sans activer prématurément');
        $_GET = array(); http_response_code(200);
        ob_start(); (new EmailTestCompte())->Confirmation(); $prefilledHtml = ob_get_clean();
        check(strpos($prefilledHtml, 'value="' . $match[0] . '"') !== false && strpos($prefilledHtml, 'Confirmer mon compte') !== false, 'page après clic sur le lien préremplit le code et propose la confirmation en un clic');
        $_GET = array('c' => str_repeat('0', 32)); http_response_code(200);
        ob_start(); (new EmailTestCompte())->Confirmation(); $invalidLinkHtml = ob_get_clean();
        check(http_response_code() === 422 && strpos($invalidLinkHtml, 'compte/connexion') !== false, 'lien de confirmation inconnu ou expiré renvoie un message clair vers la connexion');
        $_GET = array(); $_SERVER['REQUEST_METHOD'] = 'POST';
        check((new User())->getToken('web-pending', 'web-password')['Token'] === null, 'aucun jeton historique avant validation');
        $registration = $_SESSION['account_confirmation'];
        $confirmed = $service->verifyRegistration(array('challenge_id' => $registration['challenge_id'], 'code' => $match[0]));
        check(AccountSecurity::emailVerified($confirmed) && AccountLogin::resolve($db, 'same@example.test', 'web-pending') === intval($confirmed->user_id), 'validation de création enregistre la preuve et autorise l’e-mail');
        rejects(function () use ($service, $registration, $match) { $service->verifyRegistration(array('challenge_id' => $registration['challenge_id'], 'code' => $match[0])); }, 422, 'code de création à usage unique avec API désactivée');

        $db->query('UPDATE users SET email_verified_at=NULL, email_verified_address=NULL, LAST_UPDATE=LAST_UPDATE WHERE user_id=1');
        check(AccountLogin::resolve($db, 'same@example.test', 'historique') === null, 'préciser le pseudo ne contourne pas une adresse non vérifiée');
        $_SESSION = array('userConnect' => $service->user(1)); $_GET = array('act' => 'update');
        $_POST = array('txtemail' => 'same@example.test', 'verify_email' => '1', 'current_password' => 'ancien', 'csrf_token' => adminCsrfToken('account'));
        Bdo_Cfg::setVar('action', 'Index');
        ob_start(); (new EmailTestCompte())->Index(); ob_end_clean();
        check(!AccountSecurity::emailVerified($service->user(1)) && $_SESSION['account_confirmation']['purpose'] === 'email', 'ancien compte vérifie son adresse actuelle depuis le profil sans l’activer prématurément');
        preg_match('/[0-9]{8}/', end($messages)['body'], $match);
        $_POST = array('code' => $match[0], 'csrf_token' => adminCsrfToken('account')); $_GET = array();
        Bdo_Cfg::setVar('action', 'Confirmation');
        ob_start(); (new EmailTestCompte())->Confirmation(); $html = ob_get_clean();
        check(AccountSecurity::emailVerified($service->user(1)) && empty($_SESSION['account_confirmation']) && strpos($html, 'Confirmation effectuée') !== false, 'confirmation web fonctionne API désactivée et valide un ancien compte');
        $html = $renderProfile();
        check(strpos($html, 'Adresse e-mail vérifiée.') !== false && strpos($html, 'name="verify_email"') === false, 'retour au profil affiche l’adresse vérifiée depuis le vrai modèle User');

        $_GET = array('act' => 'update'); $_POST = array('txtemail' => 'new-web@example.test', 'current_password' => 'ancien', 'csrf_token' => adminCsrfToken('account'));
        Bdo_Cfg::setVar('action', 'Index');
        ob_start(); (new EmailTestCompte())->Index(); ob_end_clean();
        check($service->user(1)->email === 'same@example.test' && AccountSecurity::emailVerified($service->user(1)) && end($messages)['email'] === 'new-web@example.test', 'changement web envoie le code à la nouvelle adresse et conserve l’ancienne vérification');
        $emailChange = $_SESSION['account_confirmation'];
        preg_match('/[0-9]{8}/', end($messages)['body'], $match); $emailCode = $match[0];
        check(strpos(end($messages)['body'], '/compte/confirmation?c=' . $emailChange['challenge_id']) !== false && strpos(end($messages)['body'], '&code=') === false, 'e-mail de changement d’adresse contient le lien sans exposer le code dans l’URL');
        // Un lien de changement d’adresse ouvert sans session est refusé.
        $savedSession = $_SESSION; $_SESSION = array(); $_GET = array('c' => $emailChange['challenge_id']); $_SERVER['REQUEST_METHOD'] = 'GET';
        Bdo_Cfg::setVar('action', 'Confirmation'); http_response_code(200);
        ob_start(); (new EmailTestCompte())->Confirmation(); $unauthEmailLink = ob_get_clean();
        check(http_response_code() === 422 && strpos($unauthEmailLink, 'Connectez-vous') !== false && empty($_SESSION['account_confirmation']), 'lien de confirmation d’e-mail exige la session du compte concerné');
        $_SESSION = $savedSession; $_SERVER['REQUEST_METHOD'] = 'POST';
        $_GET = array(); $_POST = array('code' => '00000000', 'csrf_token' => adminCsrfToken('account'));
        Bdo_Cfg::setVar('action', 'Confirmation');
        ob_start(); (new EmailTestCompte())->Confirmation(); $html = ob_get_clean();
        check($service->user(1)->email === 'same@example.test' && strpos($html, 'Code invalide') !== false, 'mauvais code web ne change pas l’adresse');
        $_POST['code'] = $emailCode;
        ob_start(); (new EmailTestCompte())->Confirmation(); ob_end_clean();
        check($service->user(1)->email === 'new-web@example.test' && AccountSecurity::emailVerified($service->user(1)) && AccountLogin::resolve($db, 'new-web@example.test') === 1, 'code correct applique et vérifie la nouvelle adresse');
        $html = $renderProfile();
        check(strpos($html, 'value="new-web@example.test"') !== false && strpos($html, 'Adresse e-mail vérifiée.') !== false, 'retour au profil après changement affiche la nouvelle adresse et sa vérification');
        check(end($messages)['email'] === 'same@example.test', 'notification de sécurité envoyée à l’ancienne adresse');
        rejects(function () use ($service, $emailChange, $emailCode) { $service->confirmEmail($service->user(1), array('challenge_id' => $emailChange['challenge_id'], 'code' => $emailCode)); }, 422, 'code de changement non réutilisable');
        $db->query("UPDATE users SET email='external-change@example.test', LAST_UPDATE=LAST_UPDATE WHERE user_id=1");
        check(!$service->profile($service->user(1))['email_verified'], 'écriture extérieure ne transfère pas la vérification à une autre adresse');
        $html = $renderProfile();
        check(strpos($html, 'name="verify_email"') !== false && strpos($html, 'Adresse e-mail vérifiée.') === false, 'profil indique non vérifiée après une modification extérieure de l’adresse');
        try { AccountLogin::resolve($db, 'external-change@example.test'); check(false, 'adresse changée hors vérification refusée'); }
        catch (AccountLoginAmbiguous $e) { check(true, 'adresse changée hors vérification refusée'); }

        $failedMail = new MobileAccount($db, function () { return false; });
        rejects(function () use ($failedMail) { $failedMail->register(array('username' => 'mail-failure', 'email' => 'failure@example.test', 'password' => 'web-password'), 'mail-failure-ip'); }, 503, 'échec SMTP signalé à la création');
        check(intval($failedMail->findUser('mail-failure')->level) === 98 && !AccountSecurity::emailVerified($failedMail->findUser('mail-failure')), 'échec SMTP laisse le compte inactif et non vérifié');

        // Reprise depuis un lien expiré + connexion web sur un compte en attente (level 98).
        $expiredReg = $service->register(array('username' => 'expired-web', 'email' => 'expired-web@example.test', 'password' => 'expired-pass'), 'expired-web-ip');
        $clock += 601;
        $_SESSION = array(); $_GET = array('c' => $expiredReg['challenge_id']); $_POST = array(); $_SERVER = array('REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => 'expired-web-ip');
        Bdo_Cfg::setVar('action', 'Confirmation'); http_response_code(200);
        ob_start(); (new EmailTestCompte())->Confirmation(); $expiredLinkHtml = ob_get_clean();
        check(http_response_code() === 422 && strpos($expiredLinkHtml, 'name="resend_expired"') !== false && strpos($expiredLinkHtml, 'expired-web@example.test') === false && ($_SESSION['account_resend_challenge'] ?? '') === $expiredReg['challenge_id'], 'lien d’inscription expiré propose le renvoi sans exposer l’e-mail');
        $_GET = array(); $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = array('resend_expired' => '1', 'csrf_token' => adminCsrfToken('account')); http_response_code(200);
        ob_start(); (new EmailTestCompte())->Confirmation(); ob_end_clean();
        check(http_response_code() === 303 && ($_SESSION['account_confirmation']['purpose'] ?? '') === 'register' && ($_SESSION['account_confirmation']['challenge_id'] ?? '') !== $expiredReg['challenge_id'], 'renvoi depuis un lien expiré émet un nouveau code et redirige vers la confirmation');

        $_SESSION = array(); $_COOKIE = array('PHPSESSID' => session_id()); $_GET = array(); $_SERVER = array('REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => 'pending-login-ip');
        $_POST = array('submitLoginConnect' => '1', 'user_login' => 'expired-web', 'user_password' => 'wrong-pass', 'csrf_token' => adminCsrfToken('account-auth'));
        $wrongPendingLogin = new User(); $wrongPendingLogin->autoLogin();
        check(empty($wrongPendingLogin->loginPendingValidation) && empty($_SESSION['account_pending_login_user_id']), 'mauvais mot de passe sur compte en attente ne révèle pas le statut en attente');
        $_POST['user_password'] = 'expired-pass'; $_POST['csrf_token'] = adminCsrfToken('account-auth');
        $rightPendingLogin = new User(); $rightPendingLogin->autoLogin();
        check(!empty($rightPendingLogin->loginPendingValidation) && empty($_SESSION['userConnect']->user_id) && !empty($_SESSION['account_pending_login_user_id']), 'bon mot de passe sur compte en attente signale la validation requise sans ouvrir de session');
        $clock += 61;
        $_POST = array('resend_pending_login' => '1', 'csrf_token' => adminCsrfToken('account')); http_response_code(200);
        ob_start(); (new EmailTestCompte())->Confirmation(); ob_end_clean();
        check(http_response_code() === 303 && ($_SESSION['account_confirmation']['purpose'] ?? '') === 'register' && empty($_SESSION['account_pending_login_user_id']), 'bouton de renvoi après connexion sur compte en attente envoie un nouveau code');

        $challenge = $service->requestEmail($service->user(1), array('email' => 'expired@example.test', 'current_password' => 'ancien'));
        preg_match('/[0-9]{8}/', end($messages)['body'], $match); $clock += 601;
        rejects(function () use ($service, $challenge, $match) { $service->confirmEmail($service->user(1), array('challenge_id' => $challenge['challenge_id'], 'code' => $match[0])); }, 422, 'expiration du code de changement après dix minutes');
        check($service->user(1)->email === 'external-change@example.test', 'code expiré conserve l’adresse courante');
        session_destroy();
    } else {
    $oldToken = '1-abcdef0123456'; $oldHash = md5($oldToken);
    $db->query("INSERT INTO users (username,password,email,API_TOKEN,DATE_TOKEN,LAST_UPDATE) VALUES ('historique','" . md5('ancien') . "','same@example.test','$oldHash','2020-01-01','2026-01-01 12:00:00')");
    // Real-clock code paths (User::autoLogin(), Apicompte) validate the sessions created here,
    // so the fake clock must stay on real time instead of a fixed date.
    $clock = time(); $messages = array();
    $service = new MobileAccount($db, function ($email, $subject, $body) use (&$messages) { $messages[] = compact('email', 'subject', 'body'); return true; }, function () use (&$clock) { return $clock; });
    $login = $service->login(array('username' => 'historique', 'password' => 'ancien', 'device_name' => 'test'), 'ip1');
    check(preg_match('/^bdo2_[a-f0-9]{64}$/D', $login['token']) === 1, 'jeton moderne cryptographique');
    check($login['collection_timestamp'] === '2026-01-01 12:00:00', 'timestamp collection conservé');
    check($service->user(1)->password === 'migrated' && password_verify('ancien', $service->user(1)->password_v2), 'migration MD5 sans nouveau mot de passe imposé');
    $legacy = new User();
    check($legacy->verifyToken($oldToken) == 1, 'jeton historique antérieur au backend toujours valide');
    $legacyLogin = (new User())->getToken('historique', 'ancien');
    check(array_keys($legacyLogin) === array('Token', 'Timestamp', 'Error') && $legacyLogin['Error'] === '', 'contrat historique conservé');
    check(preg_match('/^1-[a-f0-9]+$/D', $legacyLogin['Token']) === 1, 'format compatible avec le regex mobile actuel');
    check((new User())->verifyToken($legacyLogin['Token']) == 1, 'jeton historique nouvellement émis accepté');
    $countedBefore = $service->user(1);
    $websiteUser = new User(); $websiteUser->load('c', 'WHERE user_id=1'); $websiteUser->addNbConnect();
    $countedAfter = $service->user(1);
    check(intval($countedAfter->nb_connect) === intval($countedBefore->nb_connect) + 1 && !empty($countedAfter->last_connect), 'comptage de connexion web après migration');
    check($countedBefore->API_TOKEN === $countedAfter->API_TOKEN && $countedBefore->LAST_UPDATE === $countedAfter->LAST_UPDATE, 'connexion web ne modifie ni jeton ni timestamp collection');
    check($service->session($login['token'])['user']->user_id == 1, 'connexion historique ne révoque pas la session moderne');
    $second = $service->login(array('username' => 'historique', 'password' => 'ancien'), 'ip2');
    check((new User())->verifyToken($legacyLogin['Token']) == 1, 'connexion moderne ne remplace pas API_TOKEN');
    $context = $service->session($login['token']);
    $service->logout($context['session']);
    rejects(function () use ($service, $login) { $service->session($login['token']); }, 401, 'déconnexion révoque la session concernée');
    check($service->session($second['token'])['user']->user_id == 1, 'autre appareil conservé');
    $context = $service->session($second['token']);
    $profileTimestamp = $service->user(1)->LAST_UPDATE;
    $_SERVER = array('REQUEST_METHOD' => 'GET', 'HTTP_AUTHORIZATION' => 'Bearer ' . $second['token']); $_GET = array(); $_SESSION = array();
    $requestUser = new User(); $requestUser->autoLogin(); Bdo_Cfg::setVar('user', $requestUser);
    Bdo_Cfg::setVar('controller', 'Apicompte'); Bdo_Cfg::setVar('action', 'Me');
    ob_start(); (new Apicompte())->Me(); $payload = json_decode(ob_get_clean(), true);
    check(http_response_code() === 200 && $payload['data']['user_id'] === 1 && !isset($payload['data']['password_v2']), 'contrôleur profil et template JSON réels sous Bearer');
    check(($payload['data']['collection_timestamp'] ?? null) === $profileTimestamp, 'profil renvoie le timestamp collection courant');
    $db->query("UPDATE users SET LAST_UPDATE='2026-11-12 18:30:00' WHERE user_id=1");
    ob_start(); (new Apicompte())->Me(); $payload = json_decode(ob_get_clean(), true);
    check(($payload['data']['collection_timestamp'] ?? null) === '2026-11-12 18:30:00', 'modification de collection faite sur le site visible sans reconnexion');
    $db->query("UPDATE users SET LAST_UPDATE='$profileTimestamp' WHERE user_id=1");
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer invalid';
    ob_start(); (new Apicompte())->Me(); $payload = json_decode(ob_get_clean(), true);
    check(http_response_code() === 401 && $payload['error']['code'] === 'invalid_session', 'Bearer invalide refusé malgré session web valide');
    $_SERVER = array('REQUEST_METHOD' => 'POST'); $_POST = array('user_login' => 'historique', 'user_password' => 'ancien');
    Bdo_Cfg::setVar('controller', 'Auth'); Bdo_Cfg::setVar('action', 'Gettoken'); http_response_code(200);
    ob_start(); (new Auth())->Gettoken(); $payload = json_decode(ob_get_clean(), true);
    check(http_response_code() === 200 && $payload['Error'] === '' && array_keys($payload) === array('Token', 'Timestamp', 'Error'), 'ancien contrôleur Gettoken et vue existante restent compatibles');
    $legacyLogin = $payload;
    $profileTimestamp = $service->user(1)->LAST_UPDATE;
    $updated = $service->updateProfile($context['user'], array('open_collection' => true, 'newsletter' => true, 'location' => 'Paris', 'birthday' => '1980-02-29', 'square_type' => 1));
    check($updated['location'] === 'Paris' && $service->user(1)->OPEN_COLLEC === 'Y', 'profil écrit dans les données du site');
    check($service->user(1)->LAST_UPDATE === $profileTimestamp, 'profil ne désynchronise pas la collection');
    $db->query("UPDATE users SET location='Lyon', OPEN_COLLEC='N', LAST_UPDATE=LAST_UPDATE WHERE user_id=1");
    check($service->profile($service->session($second['token'])['user'])['location'] === 'Lyon', 'modification site relue côté API');
    rejects(function () use ($service) { $service->updateProfile($service->user(1), array('user_id' => 2)); }, 422, 'identité non modifiable');
    rejects(function () use ($service) { $service->updateProfile($service->user(1), array('birthday' => '2025-02-29')); }, 422, 'date impossible refusée');
    rejects(function () use ($service) { $service->updateProfile($service->user(1), array('open_collection' => 'false')); }, 422, 'booléens stricts');
    $ticket = $service->ticket($context['session'], array('type' => 'correction', 'id_edition' => 42));
    parse_str(parse_url($ticket['url'], PHP_URL_QUERY), $ticketQuery);
    check(strpos($ticket['url'], $second['token']) === false, 'aucun jeton de session dans URL web');
    check($service->consumeTicket($ticketQuery['ticket'])['destination'] === 'proposition?id_edition=42', 'ticket ouvre la destination autorisée');
    rejects(function () use ($service, $ticketQuery) { $service->consumeTicket($ticketQuery['ticket']); }, 401, 'ticket à usage unique');
    $expiredTicket = $service->ticket($context['session'], array()); parse_str(parse_url($expiredTicket['url'], PHP_URL_QUERY), $expiredQuery); $clock += 61;
    rejects(function () use ($service, $expiredQuery) { $service->consumeTicket($expiredQuery['ticket']); }, 401, 'ticket expiré après une minute');
    $password = 'une nouvelle phrase de passe';
    $beforeBotMails = count($messages);
    rejects(function () use ($service, $password) { $service->register(array('username' => 'bot_scanner', 'password' => $password, 'email' => 'testing@example.com'), 'ip-bot'); }, 422, 'inscription avec domaine réservé example.com refusée');
    check($service->findUser('bot_scanner') === null && count($messages) === $beforeBotMails, 'domaine réservé ne crée aucun compte et n’envoie aucun e-mail');
    $registration = $service->register(array('username' => 'nouveau', 'password' => $password, 'email' => 'Same@Example.TEST'), 'ip3');
    $newUser = $service->findUser('nouveau');
    check(intval($newUser->level) === 98 && $newUser->password === 'migrated', 'compte en attente et bcrypt dès inscription');
    try { $service->login(array('username' => 'nouveau', 'password' => $password), 'ip3'); check(false, 'connexion impossible avant confirmation'); }
    catch (MobileAccountException $e) { check($e->status === 401 && $e->errorCode === 'account_pending', 'connexion avant confirmation refusée avec code account_pending si mot de passe correct'); }
    try { $service->login(array('username' => 'nouveau', 'password' => 'mauvais-mdp'), 'ip3'); check(false, 'mauvais mot de passe sur compte en attente refusé'); }
    catch (MobileAccountException $e) { check($e->status === 401 && $e->errorCode === 'invalid_credentials', 'mauvais mot de passe sur compte en attente garde invalid_credentials'); }
    // Récupération de mot de passe sur un compte en attente (level 98) : active le compte et valide l'e-mail.
    $pendingResetUser = $service->register(array('username' => 'attente-reset', 'password' => 'premier-mdp', 'email' => 'attente-reset@example.test'), 'ip-pending-reset');
    $resetPending = $service->forgotPassword(array('username' => 'attente-reset', 'email' => 'attente-reset@example.test'), 'ip-pending-reset');
    preg_match('/[0-9]{8}/', end($messages)['body'], $matchPendingReset);
    $resetOutcome = $service->resetPassword(array('challenge_id' => $resetPending['challenge_id'], 'code' => $matchPendingReset[0], 'password' => 'nouveau-mdp-actif'));
    $activatedByReset = $service->findUser('attente-reset');
    check(!empty($resetOutcome['activated']) && intval($activatedByReset->level) === 2 && AccountSecurity::emailVerified($activatedByReset), 'mot de passe oublié sur compte en attente (98) l’active et vérifie son e-mail');
    check(!empty($service->login(array('username' => 'attente-reset', 'password' => 'nouveau-mdp-actif'), 'ip-pending-reset')['token']), 'compte activé via mot de passe oublié peut se connecter immédiatement');
    // Un compte désactivé (level 99) reste bloqué pour mot de passe oublié.
    $db->query("INSERT INTO users (username, password, email, level) VALUES ('compte-bloque', 'migrated', 'bloque@example.test', 99)");
    $beforeBlockedReset = count($messages);
    $service->forgotPassword(array('username' => 'compte-bloque', 'email' => 'bloque@example.test'), 'ip-blocked-reset');
    check(count($messages) === $beforeBlockedReset, 'mot de passe oublié reste sans envoi pour un compte désactivé (99)');
    $resumed = $service->register(array('username' => 'nouveau', 'password' => $password, 'email' => 'same@example.test'), 'ip3');
    check($resumed['challenge_id'] !== $registration['challenge_id'], 'reprise d’inscription en attente tolère une casse d’e-mail différente');
    $registration = $resumed;
    preg_match('/[0-9]{8}/', end($messages)['body'], $match); $code = $match[0];
    $stored = $db->query("SELECT code_hash FROM mobile_challenges WHERE id='" . $registration['challenge_id'] . "'")->fetch_object();
    check($stored->code_hash !== $code, 'code stocké sous forme empreinte');
    $confirmed = $service->verifyRegistration(array('challenge_id' => $registration['challenge_id'], 'code' => $code));
    check(intval($confirmed->level) === 2, 'confirmation active le compte');
    rejects(function () use ($service, $registration, $code) { $service->verifyRegistration(array('challenge_id' => $registration['challenge_id'], 'code' => $code)); }, 422, 'code non réutilisable');
    check((new User())->getToken('nouveau', $password)['Error'] === '', 'nouveau compte utilisable dans ancienne app');
    $oldAddressReset = $service->forgotPassword(array('username' => 'historique', 'email' => 'same@example.test'), 'old-address-ip');
    preg_match('/[0-9]{8}/', end($messages)['body'], $match); $oldAddressCode = $match[0];
    $db->query("INSERT INTO password_reset_tokens (user_id, token, expires_at) VALUES (1, 'old-address-link', '2099-01-01')");
    $emailChange = $service->requestEmail($service->user(1), array('email' => 'new@example.test', 'current_password' => 'ancien'));
    preg_match('/[0-9]{8}/', end($messages)['body'], $match);
    check($service->user(1)->email === 'same@example.test', 'ancienne adresse conservée avant confirmation');
    rejects(function () use ($service, $confirmed, $emailChange, $match) { $service->confirmEmail($confirmed, array('challenge_id' => $emailChange['challenge_id'], 'code' => $match[0])); }, 422, 'code e-mail lié à son compte');
    $emailProfile = $service->confirmEmail($service->user(1), array('challenge_id' => $emailChange['challenge_id'], 'code' => $match[0]));
    check($emailProfile['email'] === 'new@example.test', 'nouvelle adresse confirmée');
    rejects(function () use ($service, $oldAddressReset, $oldAddressCode) { $service->resetPassword(array('challenge_id' => $oldAddressReset['challenge_id'], 'code' => $oldAddressCode, 'password' => 'mot de passe refusé')); }, 422, 'changement d’adresse invalide le code envoyé à l’ancienne adresse');
    check(intval($db->query('SELECT COUNT(*) AS total FROM password_reset_tokens WHERE user_id=1')->fetch_object()->total) === 0, 'changement d’adresse invalide les anciens liens de récupération');
    // A recovery created from an old snapshot after the purge must also be refused.
    $db->query("UPDATE mobile_challenges SET consumed_at=NULL WHERE id='" . $oldAddressReset['challenge_id'] . "'");
    rejects(function () use ($service, $oldAddressReset, $oldAddressCode) { $service->resetPassword(array('challenge_id' => $oldAddressReset['challenge_id'], 'code' => $oldAddressCode, 'password' => 'mot de passe refusé')); }, 422, 'récupération refusée si son adresse ne correspond plus au compte');
    $db->query("INSERT INTO password_reset_tokens (user_id, token, expires_at) VALUES (1, 'older-reset-link', '2099-01-01')");
    $reset = $service->forgotPassword(array('username' => 'historique', 'email' => 'new@example.test'), 'ip4');
    preg_match('/[0-9]{8}/', end($messages)['body'], $match);
    check(strpos(end($messages)['body'], '/compte/confirmation?c=' . $reset['challenge_id']) !== false && strpos(end($messages)['body'], '&code=') === false, 'e-mail de réinitialisation contient le lien sans exposer le code dans l’URL');
    $oldWebUser = $service->user(1);
    $service->resetPassword(array('challenge_id' => $reset['challenge_id'], 'code' => $match[0], 'password' => $password));
    rejects(function () use ($service, $second) { $service->session($second['token']); }, 401, 'reset révoque tous les appareils modernes');
    check(!(new User())->verifyToken($legacyLogin['Token']), 'reset révoque jeton historique');
    check(intval($db->query('SELECT COUNT(*) AS total FROM password_reset_tokens WHERE user_id=1')->fetch_object()->total) === 0, 'anciens liens de récupération également invalidés');
    $_SERVER = array(); $_GET = array(); $_POST = array(); $_COOKIE = array(); $_SESSION = array('userConnect' => $oldWebUser);
    (new User())->autoLogin();
    check(empty($_SESSION['userConnect']->user_id), 'session web antérieure au reset refusée');
    $_COOKIE = array('username' => 'historique', 'pass' => 'migrated'); $_SESSION = array();
    (new User())->autoLogin();
    check(empty($_SESSION['userConnect']->user_id), 'cookie sentinelle ne permet pas de connexion');
    $fresh = $service->login(array('username' => 'historique', 'password' => $password), 'ip5');
    $db->query('UPDATE users SET level=99, LAST_UPDATE=LAST_UPDATE WHERE user_id=1');
    rejects(function () use ($service, $fresh) { $service->session($fresh['token']); }, 401, 'blocage vérifié à chaque requête');
    $db->query('UPDATE users SET level=2, LAST_UPDATE=LAST_UPDATE WHERE user_id=1');
    $clock += BDO_MOBILE_IDLE_SECONDS + 1;
    rejects(function () use ($service, $fresh) { $service->session($fresh['token']); }, 401, 'expiration pour inactivité');
    $fresh = $service->login(array('username' => 'historique', 'password' => $password), 'ip6');
    $clock += BDO_MOBILE_ABSOLUTE_SECONDS + 1;
    $db->query("UPDATE mobile_sessions SET last_used_at='" . date('Y-m-d H:i:s', $clock) . "'");
    rejects(function () use ($service, $fresh) { $service->session($fresh['token']); }, 401, 'expiration absolue malgré activité');
    $fake = $service->forgotPassword(array('username' => 'inconnu', 'email' => 'unknown@example.test'), 'ip7');
    check(strlen($fake['challenge_id']) === 32 && $fake['message'] === $reset['message'], 'récupération ne révèle pas existence du compte');
    $service->throttle('test', 'bucket', 1, 60);
    rejects(function () use ($service) { $service->throttle('test', 'bucket', 1, 60); }, 429, 'limitation effective en base');
    $clock += 61; $service->throttle('test', 'bucket', 1, 60); check(true, 'limite réinitialisée après délai');
    $challenge = $service->forgotPassword(array('username' => 'nouveau', 'email' => 'same@example.test'), 'ip8');
    preg_match('/[0-9]{8}/', end($messages)['body'], $match);
    foreach (range(1, 5) as $attempt) rejects(function () use ($service, $challenge) { $service->resetPassword(array('challenge_id' => $challenge['challenge_id'], 'code' => '00000000', 'password' => 'une phrase de passe longue')); }, 422, 'mauvais code refusé');
    rejects(function () use ($service, $challenge, $match) { $service->resetPassword(array('challenge_id' => $challenge['challenge_id'], 'code' => $match[0], 'password' => 'une phrase de passe longue')); }, 422, 'code bloqué après cinq erreurs');
    $clock += 3601;
    $challenge = $service->forgotPassword(array('username' => 'nouveau', 'email' => 'same@example.test'), 'ip9');
    preg_match('/[0-9]{8}/', end($messages)['body'], $match); $clock += 601;
    rejects(function () use ($service, $challenge, $match) { $service->resetPassword(array('challenge_id' => $challenge['challenge_id'], 'code' => $match[0], 'password' => 'une phrase de passe longue')); }, 422, 'code expiré après dix minutes');
    $fresh = $service->login(array('username' => 'nouveau', 'password' => $password), 'ip10');
    $context = $service->session($fresh['token']); $ticket = $service->ticket($context['session'], array()); parse_str(parse_url($ticket['url'], PHP_URL_QUERY), $query);
    $service->logout($context['session']);
    rejects(function () use ($service, $query) { $service->consumeTicket($query['ticket']); }, 401, 'révocation de session invalide les tickets restants');
    $fresh = $service->login(array('username' => 'nouveau', 'password' => $password), 'ip11');
    $db->query('DELETE FROM users WHERE user_id=' . intval($confirmed->user_id));
    rejects(function () use ($service, $fresh) { $service->session($fresh['token']); }, 401, 'suppression du compte invalide ses sessions');

    $db->query("INSERT INTO users (username,email,password) VALUES ('challenge-race','race@example.test','" . md5('race-password') . "')");
    $raceUserId = intval($db->insert_id);
    $raceMessages = array();
    $raceDb = new class($db) {
        private $db;
        public $beforeInsert;
        public $beforePasswordUpdate;
        public $beforeEmailUpdate;
        public function __construct($db) { $this->db = $db; }
        public function prepare($sql) {
            foreach (array('INSERT INTO mobile_challenges ' => 'beforeInsert', 'UPDATE users SET password_v2' => 'beforePasswordUpdate', 'UPDATE users SET email = ?' => 'beforeEmailUpdate') as $prefix => $hook) {
                if (strpos($sql, $prefix) === 0 && $this->$hook) {
                    $callback = $this->$hook; $this->$hook = null; $callback();
                }
            }
            return $this->db->prepare($sql);
        }
        public function __call($method, $args) { return $this->db->$method(...$args); }
    };
    $raceService = new MobileAccount($raceDb, function ($email, $subject, $body) use (&$raceMessages) { $raceMessages[] = $body; return true; });
    $raceDb->beforeInsert = function () use ($database) {
        $worker = proc_open(array(PHP_BINARY, '-d', 'xdebug.mode=off', __FILE__, '--challenge-worker', $database), array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
        if (!is_resource($worker)) throw new RuntimeException('Impossible de lancer la requête concurrente.');
        fclose($pipes[0]);
        $response = stream_get_contents($pipes[1]); fclose($pipes[1]);
        $stderr = stream_get_contents($pipes[2]); fclose($pipes[2]);
        $status = proc_close($worker);
        check($status === 0 && $stderr === '' && json_decode($response, true) === array('status' => 503, 'code' => 'challenge_busy'), 'deux créations concurrentes du premier code ne peuvent pas s’intercaler');
    };
    $firstRace = $raceService->forgotPassword(array('username' => 'challenge-race', 'email' => 'race@example.test'), 'race-parent');
    preg_match('/[0-9]{8}/', end($raceMessages), $match); $firstRaceCode = $match[0];
    check(intval($db->query("SELECT COUNT(*) AS total FROM mobile_challenges WHERE user_id=$raceUserId AND purpose='reset' AND consumed_at IS NULL")->fetch_object()->total) === 1, 'un seul code actif après deux demandes concurrentes');
    $latestRace = $raceService->forgotPassword(array('username' => 'challenge-race', 'email' => 'race@example.test'), 'race-parent');
    preg_match('/[0-9]{8}/', end($raceMessages), $match); $latestRaceCode = $match[0];
    rejects(function () use ($raceService, $firstRace, $firstRaceCode) { $raceService->resetPassword(array('challenge_id' => $firstRace['challenge_id'], 'code' => $firstRaceCode, 'password' => 'race-new-password')); }, 422, 'un nouveau code remplace le précédent après libération du verrou');
    $previousEmail = $raceService->requestEmail($raceService->user($raceUserId), array('email' => 'race-new@example.test', 'current_password' => 'race-password'));
    $raceDb->beforeInsert = function () { throw new RuntimeException('insertion interrompue'); };
    try { $raceService->requestEmail($raceService->user($raceUserId), array('email' => 'race-new@example.test', 'current_password' => 'race-password')); check(false, 'échec d’insertion propagé'); }
    catch (RuntimeException $e) { check($e->getMessage() === 'insertion interrompue', 'échec d’insertion propagé'); }
    check($db->query("SELECT consumed_at FROM mobile_challenges WHERE id='" . $previousEmail['challenge_id'] . "'")->fetch_object()->consumed_at === null, 'échec du remplacement conserve le code précédent');
    // Rollback and lock release must let a retry succeed.
    $emailRetry = $raceService->requestEmail($raceService->user($raceUserId), array('email' => 'race-new@example.test', 'current_password' => 'race-password'));
    check(!empty($emailRetry['challenge_id']), 'verrou libéré et transaction annulée après un échec');
    $raceDb->beforePasswordUpdate = function () use ($db, $raceUserId) { $db->query("UPDATE users SET email='changed-during-reset@example.test', LAST_UPDATE=LAST_UPDATE WHERE user_id=$raceUserId"); };
    rejects(function () use ($raceService, $latestRace, $latestRaceCode) { $raceService->resetPassword(array('challenge_id' => $latestRace['challenge_id'], 'code' => $latestRaceCode, 'password' => 'race-new-password')); }, 409, 'changement d’adresse entre validation du code et écriture du mot de passe détecté');
    check(AccountSecurity::verifyPassword('race-password', $raceService->user($raceUserId)), 'récupération concurrente refusée conserve le mot de passe');
    preg_match('/[0-9]{8}/', end($raceMessages), $match); $emailRetryCode = $match[0];
    $raceDb->beforeEmailUpdate = function () use ($db, $raceUserId) { $db->query("UPDATE users SET password='changed-credentials', password_v2=NULL, LAST_UPDATE=LAST_UPDATE WHERE user_id=$raceUserId"); };
    rejects(function () use ($raceService, $raceUserId, $emailRetry, $emailRetryCode) { $raceService->confirmEmail($raceService->user($raceUserId), array('challenge_id' => $emailRetry['challenge_id'], 'code' => $emailRetryCode)); }, 409, 'identifiants modifiés entre validation du code et changement d’adresse détectés');
    check($raceService->user($raceUserId)->email === 'changed-during-reset@example.test' && !AccountSecurity::emailVerified($raceService->user($raceUserId)), 'modification concurrente des identifiants empêche la validation de l’adresse');
    }
    // Same reminder service with and without the mobile schema; never sends real mail.
    $db->query("INSERT INTO users (username,email,level,password) VALUES
        ('rappel-admin','reminder@example.test',0,'admin-secret'),
        ('rappel-actif','reminder@example.test',2,'member-secret'),
        ('rappel-attente','reminder@example.test',98,'pending-secret'),
        ('rappel-bloque','reminder@example.test',99,'blocked-secret'),
        ('rappel-inactif','inactive@example.test',99,'inactive-secret'),
        ('rappel-seul','single@example.test',2,'single-secret')");
    $beforeReminder = $db->query("SELECT * FROM users WHERE username LIKE 'rappel-%' ORDER BY user_id")->fetch_all(MYSQLI_ASSOC);
    $reminderMessages = array();
    $reminders = new MobileAccount($db, function ($email, $subject, $body) use (&$reminderMessages) { $reminderMessages[] = compact('email', 'subject', 'body'); return true; });
    $reminder = $reminders->forgotLogin(array('email' => ' REMINDER@example.test '), 'reminder-ip');
    check(count($reminderMessages) === 1 && $reminderMessages[0]['email'] === 'REMINDER@example.test', 'un seul e-mail envoyé pour une adresse partagée, espaces retirés et casse ignorée');
    $body = $reminderMessages[0]['body'];
    check(strpos($body, '<li>rappel-actif</li>') !== false && strpos($body, '<li>rappel-admin</li>') !== false, 'tous les pseudos actifs de l’adresse sont rappelés, y compris administrateur');
    check(strpos($body, 'rappel-attente') === false && strpos($body, 'rappel-bloque') === false && strpos($body, 'rappel-seul') === false, 'comptes en attente, bloqués et autres adresses exclus');
    check(strpos($body, 'compte/connexion') !== false && strpos($body, 'compte/forgotpass') !== false && strpos($body, '-secret') === false, 'e-mail contient les suites utiles sans secret de compte');
    $unknownReminder = $reminders->forgotLogin(array('email' => 'unknown@example.test'), 'reminder-unknown-ip');
    $inactiveReminder = $reminders->forgotLogin(array('email' => 'inactive@example.test'), 'reminder-inactive-ip');
    check($reminder === $unknownReminder && $reminder === $inactiveReminder && count($reminderMessages) === 1 && array_keys($reminder) === array('message'), 'même réponse sans pseudos pour une adresse inconnue ou sans compte actif, sans envoi');
    $reminders->forgotLogin(array('email' => 'single@example.test'), 'reminder-single-ip');
    check(count($reminderMessages) === 2 && strpos(end($reminderMessages)['body'], '<li>rappel-seul</li>') !== false, 'un compte unique reçoit aussi son pseudo');
    foreach (array('incorrect', array('invalid'), "user@example.test\r\nBcc: other@example.test") as $email) {
        rejects(function () use ($reminders, $email) { $reminders->forgotLogin(array('email' => $email), 'reminder-invalid-ip'); }, 422, 'adresse invalide refusée');
    }
    $failedReminder = new MobileAccount($db, function () { return false; });
    rejects(function () use ($failedReminder) { $failedReminder->forgotLogin(array('email' => 'single@example.test'), 'reminder-failure-ip'); }, 503, 'échec d’envoi signalé pour permettre une nouvelle tentative');
    check($beforeReminder === $db->query("SELECT * FROM users WHERE username LIKE 'rappel-%' ORDER BY user_id")->fetch_all(MYSQLI_ASSOC), 'rappel ne modifie aucun compte ni mot de passe');
    if (!$legacyOnly) {
        $reminders->forgotLogin(array('email' => 'reminder@example.test'), 'reminder-ip-2');
        $reminders->forgotLogin(array('email' => 'reminder@example.test'), 'reminder-ip-3');
        rejects(function () use ($reminders) { $reminders->forgotLogin(array('email' => 'REMINDER@example.test'), 'reminder-ip-4'); }, 429, 'limite par adresse partagée entre IP et casses différentes');
        for ($i = 0; $i < 10; $i++) $reminders->forgotLogin(array('email' => "unknown$i@example.test"), 'reminder-throttled-ip');
        rejects(function () use ($reminders) { $reminders->forgotLogin(array('email' => 'other@example.test'), 'reminder-throttled-ip'); }, 429, 'limite par IP même avec des adresses différentes');
    }
} catch (Throwable $e) { $failures++; fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n"); }
finally { if ($createdDatabase) $db->query("DROP DATABASE `$database`"); }
echo "$checks contrôles, $failures échec(s).\n";
exit($failures ? 1 : 0);
