<?php
define('BDO_DIR', dirname(__DIR__) . '/'); define('BDO_URL', 'https://www.bdovore.test/'); define('BDO_MOBILE_API_ENABLED', false); define('BDO_SOCIAL_ENABLED', false);
require_once BDO_DIR . 'inc/util.inc.php'; require_once BDO_DIR . 'vendor/autoload.php';
$_SESSION = array(); $checks = 0; $failures = 0;
function pageAssert($condition, $message) { global $checks, $failures; $checks++; if (!$condition) { $failures++; fwrite(STDERR, "ECHEC: $message\n"); } }
function accountPage($path, $values) { $view = (object) $values; ob_start(); require BDO_DIR . 'mvc/views/views_controllers/' . $path . '.phtml'; return ob_get_clean(); }
$input = '<script>alert(1)</script>"';
$login = accountPage('compte/connexion', array('login_form_action' => BDO_URL . 'compte/connexion', 'login_error' => $input, 'login_identifier' => $input, 'login_pseudo' => '', 'login_needs_pseudo' => false));
pageAssert(strpos($login, '<script>') === false && strpos($login, '&lt;script&gt;') !== false, 'identifiant et message de connexion échappés');
pageAssert(strpos($login, 'name="csrf_token"') !== false && strpos($login, 'method="post"') !== false, 'connexion protégée par formulaire POST et CSRF');
pageAssert(strpos($login, 'Continuer avec Google') === false, 'boutons sociaux masqués avant configuration');
pageAssert(strpos($login, 'compte/forgotlogin') !== false, 'pseudo oublié accessible directement à la connexion');
$recovery = accountPage('compte/forgotlogin', array('recovery_sent' => '', 'recovery_error' => $input, 'recovery_email' => $input));
pageAssert(strpos($recovery, '<script>') === false && strpos($recovery, '&lt;script&gt;') !== false, 'récupération échappe les erreurs et l’adresse saisie');
pageAssert(strpos($recovery, 'name="csrf_token"') !== false && strpos($recovery, 'type="email"') !== false && strpos($recovery, 'method="post"') !== false, 'récupération demande uniquement un e-mail avec POST et CSRF');
$sent = accountPage('compte/forgotlogin', array('recovery_sent' => 'Si cette adresse est associée à un compte actif, un e-mail a été envoyé.'));
pageAssert(strpos($sent, 'role="status"') !== false && strpos($sent, '<form') === false && strpos($sent, 'compte/connexion') !== false && strpos($sent, 'compte/forgotpass') !== false, 'confirmation du rappel permet la connexion et la récupération du mot de passe');
$shared = accountPage('compte/connexion', array('login_form_action' => BDO_URL . 'compte/connexion?retour=compte&mobile=T', 'login_error' => '', 'login_identifier' => 'shared@example.test', 'login_pseudo' => $input, 'login_needs_pseudo' => true));
pageAssert(strpos($shared, 'Pseudo de la collection') !== false && strpos($shared, '<script>') === false, 'précision du pseudo rendue et échappée');
pageAssert(strpos($shared, 'action="' . BDO_URL . 'compte/connexion?retour=compte&amp;mobile=T"') !== false, 'le formulaire encode les paramètres du retour au profil');
$pendingLogin = accountPage('compte/connexion', array('login_form_action' => BDO_URL . 'compte/connexion', 'login_error' => 'Votre compte n’est pas encore activé.', 'login_identifier' => 'nouveau', 'login_pseudo' => '', 'login_needs_pseudo' => false, 'login_pending_validation' => true));
pageAssert(strpos($pendingLogin, 'name="resend_pending_login" value="1"') !== false && strpos($pendingLogin, 'Renvoyer le lien de validation') !== false, 'connexion sur compte en attente propose le renvoi du lien de validation en POST');
$signup = accountPage('compte/inscription', array('validInscription' => false, 'ERRORTEXT' => $input, 'USERNAME' => $input, 'EMAIL' => $input));
pageAssert(strpos($signup, '<script>') === false, 'inscription échappe les valeurs utilisateur');
pageAssert(strpos($signup, 'name="NewUser"') !== false && strpos($signup, 'autocomplete="new-password"') !== false && strpos($signup, 'name="csrf_token"') !== false, 'inscription moderne conserve pseudo, autocomplétion et CSRF');
pageAssert(strpos($signup, 'activé après sa confirmation') !== false, 'inscription annonce la confirmation obligatoire');
pageAssert(strpos($signup, 'compte/confirmation') === false, 'inscription sans confirmation en cours ne montre pas de lien de reprise');
$signupPending = accountPage('compte/inscription', array('validInscription' => false, 'ERRORTEXT' => '', 'USERNAME' => '', 'EMAIL' => '', 'has_pending_confirmation' => true));
pageAssert(strpos($signupPending, 'compte/confirmation') !== false && strpos($signupPending, 'role="status"') !== false, 'inscription avec confirmation en cours affiche un lien vers la saisie du code');
$forgot = accountPage('compte/forgotpass', array('has_pending_confirmation' => false));
pageAssert(strpos($forgot, 'compte/confirmation') === false, 'mot de passe oublié sans confirmation en cours ne montre pas de lien de reprise');
$forgotPending = accountPage('compte/forgotpass', array('has_pending_confirmation' => true));
pageAssert(strpos($forgotPending, 'compte/confirmation') !== false && strpos($forgotPending, 'role="status"') !== false, 'mot de passe oublié avec confirmation en cours affiche un lien vers la saisie du code');
$confirmation = accountPage('compte/confirmation', array('purpose' => 'email', 'confirmation_error' => $input));
pageAssert(strpos($confirmation, '<script>') === false && strpos($confirmation, 'L’adresse actuelle reste utilisée') !== false && strpos($confirmation, 'name="csrf_token"') !== false, 'confirmation explique le changement différé et échappe l’erreur');
$prefilledConfirmation = accountPage('compte/confirmation', array('purpose' => 'register', 'confirmation_error' => '', 'prefill_code' => '12345678'));
pageAssert(strpos($prefilledConfirmation, 'value="12345678"') !== false && strpos($prefilledConfirmation, 'Confirmer mon compte') !== false, 'confirmation d’inscription préremplie depuis le lien e-mail affiche le bouton dédié');
$resetConfirmation = accountPage('compte/confirmation', array('purpose' => 'reset', 'confirmation_error' => ''));
pageAssert(strpos($resetConfirmation, 'compte/forgotpass') !== false, 'confirmation de réinitialisation propose un lien pour recommencer');
define('BDO_URL_IMAGE', 'https://www.bdovore.test/images/');
$bdtheque = accountPage('bdtheque/index', array());
pageAssert(strpos($bdtheque, 'compte/inscription?act=post') !== false && strpos($bdtheque, 'name="csrf_token"') !== false, 'formulaire d’inscription de la page bdtheque protégé par CSRF');
$adminList = accountPage('admin/user', array(
    'searchvalue' => $input,
    'status_filter' => 'pending',
    'status_counts' => array('all' => 10, 'pending' => 2, 'disabled' => 1, 'staff' => 2),
    'users' => array((object) array('user_id' => 42, 'username' => $input, 'email' => 'u@example.test', 'email_verified' => false, 'level' => 98, 'level_label' => 'En attente', 'last_connect' => null, 'nb_connect' => 0, 'album_count' => 0)),
    'selected_user' => null,
    'flash' => array('type' => 'success', 'message' => $input),
));
pageAssert(strpos($adminList, '<script>') === false && strpos($adminList, 'fancybox') === false && strpos($adminList, 'admin/user?id=42') !== false, 'liste admin utilisateurs échappée, sans iframe fancybox et liée à la fiche dédiée');
$adminDetail = accountPage('admin/user', array(
    'searchvalue' => '',
    'status_filter' => 'all',
    'status_counts' => array('all' => 10, 'pending' => 1, 'disabled' => 0, 'staff' => 2),
    'users' => array(),
    'selected_user' => (object) array('user_id' => 42, 'username' => $input, 'email' => 'u@example.test', 'email_verified' => false, 'email_verified_at' => null, 'level' => 98, 'level_label' => 'En attente', 'auth_type_label' => 'Mot de passe sécurisé (bcrypt)', 'last_connect' => null, 'nb_connect' => 0, 'album_count' => 0, 'OPEN_COLLEC' => 'N', 'EXPLICIT_CONTENT' => 0, 'CARRE_TYPE' => 0, 'location' => '', 'birthday' => '', 'has_forum_account' => false, 'pending_challenge' => null),
    'actor_user_id' => 1,
    'actor_level' => 0,
    'can_manage' => true,
    'can_change_role' => false,
    'can_delete' => true,
    'public_collec_url' => '',
    'flash' => null,
    'back_url' => BDO_URL . 'admin/user',
));
pageAssert(strpos($adminDetail, '<script>') === false && strpos($adminDetail, 'name="act" value="activate"') !== false && strpos($adminDetail, 'name="act" value="resend_code"') !== false && strpos($adminDetail, 'name="csrf_token"') !== false, 'fiche admin d’un compte en attente échappée avec activation, renvoi de code et CSRF');
$result = accountPage('compte/resultat', array('account_error' => false, 'account_message' => $input, 'account_result_target' => 'compte', 'account_result_link' => 'Revenir au profil'));
pageAssert(strpos($result, '<script>') === false && strpos($result, 'role="status"') !== false && strpos($result, 'Revenir au profil') !== false, 'résultat de confirmation visible et échappé');
$expiredResult = accountPage('compte/resultat', array('account_error' => true, 'account_message' => 'Ce lien de validation a expiré.', 'account_resend_expired' => true, 'account_result_target' => 'compte/connexion', 'account_result_link' => 'Me connecter'));
pageAssert(strpos($expiredResult, 'name="resend_expired" value="1"') !== false && strpos($expiredResult, 'name="csrf_token"') !== false, 'lien de validation expiré propose un bouton POST protégé par CSRF pour renvoyer un nouveau lien');
$choices = accountPage('authsocial/continue', array('social_error' => '', 'social_identity' => (object) array('provider' => 'google', 'email' => 'user@example.test'), 'social_accounts' => array(array('user_id' => 7, 'username' => $input, 'level' => 2)), 'social_pending_registration' => null));
pageAssert(strpos($choices, '<script>') === false && strpos($choices, 'name="user_id" value="7"') !== false, 'choix de collection échappé et lié à un identifiant');
pageAssert(strpos($choices, 'Associer un compte BDovore existant') !== false && strpos($choices, 'Créer un nouveau compte BDovore') !== false, 'association et nouvelle inscription distinguées');
echo "$checks contrôles des pages de compte, $failures échec(s).\n"; exit($failures ? 1 : 0);
