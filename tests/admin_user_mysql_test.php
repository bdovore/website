<?php
/**
 * Tests d'intégration CLI de l'administration des utilisateurs (AdminUserService + Admin::User).
 * Crée et supprime sa propre base jetable ; ne touche jamais la configuration de production.
 */
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$database = 'bdovore_admin_user_test_' . bin2hex(random_bytes(12));
$createdDatabase = false;
$db = new mysqli(
    getenv('AUTH_TEST_HOST') ?: 'localhost',
    getenv('AUTH_TEST_USER') ?: 'root',
    getenv('AUTH_TEST_PASSWORD') === false ? 'root' : getenv('AUTH_TEST_PASSWORD'),
    '',
    intval(getenv('AUTH_TEST_PORT') ?: 3306),
    getenv('AUTH_TEST_SOCKET') ?: '/Applications/MAMP/tmp/mysql/mysql.sock'
);

$checks = 0;
$failures = 0;
function check($condition, $message)
{
    global $checks, $failures;
    $checks++;
    if (!$condition) {
        $failures++;
        fwrite(STDERR, "ECHEC: $message\n");
    }
}
function rejects($callback, $status, $message)
{
    try {
        $callback();
        check(false, $message);
    } catch (MobileAccountException $e) {
        check($e->status === $status, $message . ' (HTTP ' . $e->status . ')');
    }
}

define('DEBUG', false);
define('DS', DIRECTORY_SEPARATOR);
define('BDO_DIR', dirname(__DIR__) . '/');
define('BDO_URL', 'https://www.bdovore.test/');
define('BDO_MOBILE_API_ENABLED', true);
define('BDO_TD_WIDTH', 100);
require_once BDO_DIR . 'config/mobile.php';

class Bdo_Cfg
{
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
require_once BDO_DIR . 'mvc/models/AdminUserService.php';
require_once BDO_DIR . 'library/Bdo/View.php';
require_once BDO_DIR . 'library/Bdo/Controller.php';
require_once BDO_DIR . 'mvc/controllers/Admin.php';
require_once BDO_DIR . 'mvc/controllers/Compte.php';

try {
    $db->query("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $createdDatabase = true;
    $db->select_db($database);
    $db->set_charset('utf8mb4');

    $db->query("CREATE TABLE users (
        user_id MEDIUMINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, username VARCHAR(25) NOT NULL UNIQUE, password VARCHAR(60) NOT NULL DEFAULT '', password_v2 VARCHAR(255) NULL,
        email VARCHAR(100) NOT NULL DEFAULT '', level TINYINT UNSIGNED NOT NULL DEFAULT 2,
        last_connect DATETIME NULL, nb_connect INT NOT NULL DEFAULT 0, birthday VARCHAR(10) NOT NULL DEFAULT '', location VARCHAR(20) NOT NULL DEFAULT '', image VARCHAR(15) NOT NULL DEFAULT '',
        OPEN_COLLEC CHAR(1) NOT NULL DEFAULT 'N', MSG_COLLEC TEXT NULL, CARRE_TYPE TINYINT NOT NULL DEFAULT 0, ROW_DISPLAY TINYINT NOT NULL DEFAULT 10, ABT_NEWS ENUM('0','1') NOT NULL DEFAULT '0',
        VAL_ALB DOUBLE NOT NULL DEFAULT 12, VAL_INT DOUBLE NOT NULL DEFAULT 30, VAL_COF DOUBLE NOT NULL DEFAULT 5, VAL_COF_TYPE CHAR(1) NOT NULL DEFAULT '0', ROWSERIE TINYINT NOT NULL DEFAULT 5,
        PREF_EXPORT VARCHAR(30) NOT NULL DEFAULT '', API_TOKEN VARCHAR(64) NULL, DATE_TOKEN DATE NULL, LAST_UPDATE TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, EXPLICIT_CONTENT TINYINT NOT NULL DEFAULT 0
    ) ENGINE=MyISAM");
    $db->query("CREATE TABLE users_album (user_id MEDIUMINT UNSIGNED NOT NULL, id_edition INT NOT NULL) ENGINE=MyISAM");

    foreach (array('sql/2026-11-12-mobile-account.sql', 'sql/2026-11-17-email-verification.sql') as $sqlFile) {
        $db->multi_query(file_get_contents(BDO_DIR . $sqlFile));
        do {
            if ($result = $db->store_result()) $result->free();
        } while ($db->more_results() && $db->next_result());
    }
    Bdo_Cfg::setVar('connexion', $db);

    $adminPassHash = AccountSecurity::hashPassword('admin-secret-pass');
    $modPassHash = AccountSecurity::hashPassword('mod-secret-pass');
    $db->query("INSERT INTO users (username, password, password_v2, email, level, last_connect, nb_connect) VALUES
        ('boss', 'migrated', '$adminPassHash', 'boss@bdovore.test', 0, '2026-12-01 10:00:00', 120),
        ('boss2', 'migrated', '$adminPassHash', 'boss2@bdovore.test', 0, '2026-12-01 09:00:00', 50),
        ('modo', 'migrated', '$modPassHash', 'modo@bdovore.test', 1, '2026-12-02 10:00:00', 40),
        ('lecteur', '" . md5('oldpass') . "', NULL, 'lecteur@example.test', 2, '2026-12-02 12:00:00', 15),
        ('banni', 'migrated', '$modPassHash', 'banni@example.test', 99, NULL, 0)");
    $db->query("INSERT INTO users_album (user_id, id_edition) VALUES (4, 101), (4, 102), (4, 103)");

    $clock = strtotime('2026-12-03 12:00:00');
    $messages = array();
    $forumAccounts = array('boss' => true, 'modo' => true);
    $deletedIds = array();

    $accounts = new MobileAccount(
        $db,
        function ($email, $subject, $body) use (&$messages) {
            $messages[] = compact('email', 'subject', 'body');
            return true;
        },
        function () use (&$clock) { return $clock; }
    );
    $service = new AdminUserService($db, $accounts, array(
        'clock' => function () use (&$clock) { return $clock; },
        'sendMail' => function ($email, $subject, $body) use (&$messages) {
            $messages[] = compact('email', 'subject', 'body');
            return true;
        },
        'hasForum' => function ($username) use (&$forumAccounts) {
            return !empty($forumAccounts[$username]);
        },
        'createForum' => function ($username, $email) use (&$forumAccounts) {
            $forumAccounts[$username] = true;
            return true;
        },
        'deleteUser' => function ($userId) use ($db, &$deletedIds) {
            $deletedIds[] = $userId;
            $db->query('DELETE FROM users_album WHERE user_id=' . intval($userId));
            $db->query('DELETE FROM users WHERE user_id=' . intval($userId));
        },
    ));

    // Crée un compte en attente (level = 98) comme dans le cas réel
    $accounts->register(array('username' => 'bubble_user', 'email' => 'bubble@example.test', 'password' => 'bubble-pass'), 'ip-reg');
    $pendingUser = $accounts->findUser('bubble_user');
    $boss = $accounts->findUser('boss');
    $boss2 = $accounts->findUser('boss2');
    $modo = $accounts->findUser('modo');
    $lecteur = $accounts->findUser('lecteur');
    $banni = $accounts->findUser('banni');

    // Compteurs et recherche
    $counts = $service->statusCounts();
    check($counts['all'] === 6 && $counts['pending'] === 1 && $counts['disabled'] === 1 && $counts['staff'] === 3, 'compteurs par statut exacts');
    $pendingList = $service->search('', 'pending');
    check(count($pendingList) === 1 && $pendingList[0]->username === 'bubble_user', 'filtre En attente remonte uniquement level 98');
    $byEmail = $service->search('lecteur@example', 'all');
    check(count($byEmail) === 1 && intval($byEmail[0]->album_count) === 3 && !$byEmail[0]->email_verified, 'recherche par e-mail avec compteur d’albums et statut de vérification');
    $byId = $service->search((string) $pendingUser->user_id, 'all');
    check(count($byId) === 1 && $byId[0]->username === 'bubble_user', 'recherche par user_id numérique');

    // Hiérarchie des rôles
    check(!$service->canManage($boss, $boss) && !$service->canManage($boss, $boss2), 'un admin ne gère ni lui-même ni un autre admin');
    check($service->canManage($boss, $modo) && $service->canChangeRole($boss, $modo), 'un admin peut gérer et changer le rôle d’un modérateur');
    check(!$service->canManage($modo, $boss) && !$service->canManage($modo, $modo), 'un modérateur ne gère ni admin ni lui-même');
    check($service->canManage($modo, $lecteur) && !$service->canChangeRole($modo, $lecteur), 'un modérateur gère un membre sans pouvoir changer son rôle');
    check(!$service->canDelete($boss, $modo) && $service->canDelete($boss, $lecteur), 'suppression refusée sur modérateur et autorisée sur membre');

    // Renvoi de code + activation d'un compte en attente
    $beforeMails = count($messages);
    $resent = $service->resendValidationCode($modo, $pendingUser->user_id);
    check(count($messages) === $beforeMails + 1 && strpos(end($messages)['body'], '/compte/confirmation?c=' . $resent['challenge_id'] . '&code=') !== false, 'renvoi de code admin envoie un nouveau code avec lien direct');

    $activated = $service->activatePending($modo, $pendingUser->user_id);
    check(intval($activated->level) === 2 && AccountSecurity::emailVerified($activated) && !empty($forumAccounts['bubble_user']), 'activation manuelle passe à level 2, valide l’e-mail et crée le compte forum');
    $openPendingChallenges = intval($db->query("SELECT COUNT(*) AS total FROM mobile_challenges WHERE user_id=" . intval($pendingUser->user_id) . " AND purpose='register' AND consumed_at IS NULL")->fetch_object()->total);
    check($openPendingChallenges === 0, 'activation consomme les codes d’inscription en attente');
    $resetAfterActivate = $accounts->forgotPassword(array('username' => 'bubble_user', 'email' => 'bubble@example.test'), 'ip-reset-after');
    check(strpos(end($messages)['body'], '/compte/confirmation?c=' . $resetAfterActivate['challenge_id']) !== false, 'mot de passe oublié fonctionne immédiatement après activation admin');

    // Vérification e-mail manuelle sur ancien compte + préférences + rôle
    $verifiedLecteur = $service->verifyEmail($modo, $lecteur->user_id);
    check(AccountSecurity::emailVerified($verifiedLecteur), 'vérification e-mail manuelle enregistrée');
    $tsBefore = $accounts->user($lecteur->user_id)->LAST_UPDATE;
    $service->updatePreferences($modo, $lecteur->user_id, array('open_collection' => true, 'explicit_content' => true, 'square_type' => 1, 'location' => 'Nantes', 'birthday' => '1985-05-12'));
    $lecteurAfter = $accounts->user($lecteur->user_id);
    check($lecteurAfter->OPEN_COLLEC === 'Y' && intval($lecteurAfter->EXPLICIT_CONTENT) === 1 && $lecteurAfter->location === 'Nantes' && $lecteurAfter->LAST_UPDATE === $tsBefore, 'préférences mises à jour sans altérer LAST_UPDATE');

    rejects(function () use ($service, $modo, $lecteur) { $service->setRole($modo, $lecteur->user_id, 1); }, 403, 'un modérateur ne peut pas promouvoir');
    rejects(function () use ($service, $boss, $lecteur) { $service->setRole($boss, $lecteur->user_id, 0); }, 403, 'promotion en administrateur (0) bloquée depuis l’interface');
    $promoted = $service->setRole($boss, $lecteur->user_id, 1);
    check(intval($promoted->level) === 1, 'admin peut promouvoir Membre -> Modérateur');
    $demoted = $service->setRole($boss, $lecteur->user_id, 2);
    check(intval($demoted->level) === 2, 'admin peut rétrograder Modérateur -> Membre');

    // Désactivation + révocation de sessions + réactivation
    $session = $accounts->login(array('username' => 'lecteur', 'password' => 'oldpass'), 'ip-lecteur');
    $db->query("UPDATE users SET API_TOKEN='legacy-tok', DATE_TOKEN='2026-12-03', LAST_UPDATE=LAST_UPDATE WHERE user_id=" . intval($lecteur->user_id));
    $disabled = $service->disableAccount($modo, $lecteur->user_id);
    check(intval($disabled->level) === 99 && $disabled->API_TOKEN === null, 'désactivation passe à level 99 et efface API_TOKEN');
    rejects(function () use ($accounts, $session) { $accounts->session($session['token']); }, 401, 'désactivation révoque les sessions mobiles');
    $reactivated = $service->reactivateAccount($modo, $lecteur->user_id);
    check(intval($reactivated->level) === 2, 'réactivation repasse à level 2');

    // Compte forum manuel
    check($service->getDetail($lecteur->user_id)->has_forum_account === false, 'détail indique l’absence de compte forum');
    $service->createForumAccount($modo, $lecteur->user_id);
    check($service->getDetail($lecteur->user_id)->has_forum_account === true, 'création manuelle du compte forum réussit');

    // Suppression sécurisée
    rejects(function () use ($service, $boss, $modo) { $service->deleteAccount($boss, $modo->user_id, 'admin-secret-pass'); }, 403, 'impossible de supprimer un modérateur sans le rétrograder');
    rejects(function () use ($service, $boss, $banni) { $service->deleteAccount($boss, $banni->user_id, 'wrong-pass'); }, 401, 'suppression refusée si mot de passe admin invalide');
    $beforeDelMails = count($messages);
    $service->deleteAccount($boss, $banni->user_id, 'admin-secret-pass');
    check($accounts->user($banni->user_id) === null && count($messages) === $beforeDelMails, 'suppression d’un compte désactivé ne renvoie pas d’e-mail de suppression');

    // Contrôleur Admin::User() en POST (PRG + session admin conservée après suppression)
    class TestAdminController extends Admin
    {
        public static $injectedService;
        protected function adminUserService() { return self::$injectedService; }
    }
    TestAdminController::$injectedService = $service;
    Bdo_Cfg::setVar('controller', 'Admin');
    Bdo_Cfg::setVar('action', 'User');

    $accounts->register(array('username' => 'to_delete', 'email' => 'del@example.test', 'password' => 'delete-pass'), 'ip-del');
    $toDelete = $accounts->findUser('to_delete');

    $_SESSION = array('userConnect' => $boss);
    $_SERVER = array('REQUEST_METHOD' => 'POST');
    $_GET = array();
    $_POST = array('act' => 'activate', 'user_id' => (string) $toDelete->user_id, 'csrf_token' => adminCsrfToken('admin-users'));
    http_response_code(200);
    ob_start();
    (new TestAdminController())->User();
    ob_end_clean();
    check(http_response_code() === 303 && intval($accounts->user($toDelete->user_id)->level) === 2 && ($_SESSION['admin_user_flash']['type'] ?? '') === 'success', 'POST Admin::User activate valide le compte avec PRG et flash');

    $_POST = array('act' => 'delete', 'user_id' => (string) $toDelete->user_id, 'admin_password' => 'admin-secret-pass', 'csrf_token' => adminCsrfToken('admin-users'));
    http_response_code(200);
    ob_start();
    (new TestAdminController())->User();
    ob_end_clean();
    check(http_response_code() === 303 && $accounts->user($toDelete->user_id) === null && intval($_SESSION['userConnect']->user_id) === intval($boss->user_id), 'POST Admin::User delete supprime le compte sans déconnecter l’administrateur');

    // Ancien lien /compte?user_id=X redirige un admin vers /admin/user?id=X
    Bdo_Cfg::setVar('controller', 'Compte');
    Bdo_Cfg::setVar('action', 'Index');
    $_SERVER = array('REQUEST_METHOD' => 'GET');
    $_GET = array('user_id' => (string) $lecteur->user_id);
    $_POST = array();
    http_response_code(200);
    ob_start();
    (new Compte())->Index();
    $redirectBody = ob_get_clean();
    check(http_response_code() === 303 && $redirectBody === '', 'ancien lien compte?user_id=X redirige l’admin vers admin/user?id=X');
} catch (Throwable $e) {
    $failures++;
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
} finally {
    if ($createdDatabase) {
        $db->query("DROP DATABASE `$database`");
    }
}

echo "$checks contrôles admin utilisateurs, $failures échec(s).\n";
exit($failures ? 1 : 0);
