<?php
/** Paramètres lus dans le corps du POST, sinon dans l'URL (Bdo_Input::request), sans base. */
define('BDO_DIR', dirname(__DIR__) . '/');
define('DS', DIRECTORY_SEPARATOR);
require_once dirname(__DIR__) . '/inc/util.inc.php';
$checks = 0; $failures = 0;
function requestValAssert($condition, $message) {
    global $checks, $failures; $checks++;
    if (!$condition) { $failures++; fwrite(STDERR, "ECHEC : $message\n"); }
}

// Appel actuel de l'app mobile et du site : tout dans l'URL
$_GET = array('comment' => 'dans l\'URL', 'id_edition' => '12');
$_POST = array();
requestValAssert(Bdo_Input::request('comment') === 'dans l\'URL', 'lit l\'URL sans POST');
requestValAssert(Bdo_Input::requestInteger('id_edition') === 12, 'lit un entier de l\'URL sans POST');
requestValAssert(Bdo_Input::request('nom_pret', 'défaut') === 'défaut', 'valeur par défaut sans paramètre');

// Données personnelles dans le corps du POST, identifiants dans l'URL
$_POST = array('comment' => 'dans le POST', 'email_pret' => '', 'id_edition' => '34');
requestValAssert(Bdo_Input::request('comment') === 'dans le POST', 'le POST l\'emporte sur l\'URL');
requestValAssert(Bdo_Input::requestInteger('id_edition') === 34, 'lit un entier du POST');
// Champ vidé volontairement : la valeur vide du POST est gardée
requestValAssert(Bdo_Input::request('email_pret', 'défaut') === '', 'garde une valeur vide envoyée en POST');
// Champ absent du POST : celui de l'URL
$_GET['flg_lu'] = 'O';
requestValAssert(Bdo_Input::request('flg_lu', 'N') === 'O', 'lit l\'URL pour un champ absent du POST');

echo "$checks vérifications, $failures échec(s)\n";
exit($failures ? 1 : 0);
