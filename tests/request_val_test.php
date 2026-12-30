<?php
/** Paramètres lus via Bdo_Input (GET, POST, request) et alias historiques, sans base. */
require_once dirname(__DIR__) . '/inc/util.inc.php';
$checks = 0; $failures = 0;
function requestValAssert($condition, $message) {
    global $checks, $failures; $checks++;
    if (!$condition) { $failures++; fwrite(STDERR, "ECHEC : $message\n"); }
}

// GET et GET entier (scalaires, valeurs par défaut, tableaux)
$_GET = array('comment' => 'dans l\'URL', 'id_edition' => '12', 'zero' => '0', 'ids' => array('3', '4abc', '-5'));
$_POST = array();
requestValAssert(Bdo_Input::get('comment') === 'dans l\'URL', 'get() lit une chaîne GET');
requestValAssert(Bdo_Input::get('zero', 'défaut') === '0', 'get() conserve "0"');
requestValAssert(Bdo_Input::get('absent') === '', 'get() retourne "" par défaut');
requestValAssert(Bdo_Input::get('absent', 'défaut') === 'défaut', 'get() retourne le défaut fourni');
requestValAssert(Bdo_Input::getInteger('id_edition') === 12, 'getInteger() convertit un entier GET');
requestValAssert(Bdo_Input::getInteger('absent') === 0, 'getInteger() retourne 0 par défaut');
requestValAssert(Bdo_Input::getInteger('absent', 7) === 7, 'getInteger() retourne le défaut fourni');
requestValAssert(Bdo_Input::getInteger('ids') === array(3, 4, -5), 'getInteger() convertit un tableau GET en entiers');

// Appel actuel de l'app mobile et du site : tout dans l'URL
requestValAssert(Bdo_Input::request('comment') === 'dans l\'URL', 'lit l\'URL sans POST');
requestValAssert(Bdo_Input::requestInteger('id_edition') === 12, 'lit un entier de l\'URL sans POST');
requestValAssert(Bdo_Input::request('nom_pret', 'défaut') === 'défaut', 'valeur par défaut sans paramètre');
requestValAssert(Bdo_Input::requestInteger('ids') === array(3, 4, -5), 'requestInteger() convertit un tableau GET');

// Données personnelles dans le corps du POST, identifiants dans l'URL
$_POST = array('comment' => 'dans le POST', 'email_pret' => '', 'id_edition' => '34', 'ids' => array('8', '9'));
requestValAssert(Bdo_Input::post('comment') === 'dans le POST', 'post() lit une chaîne POST');
requestValAssert(Bdo_Input::post('absent', 'défaut') === 'défaut', 'post() retourne le défaut si absent');
requestValAssert(Bdo_Input::postInteger('id_edition') === 34, 'postInteger() convertit un entier POST');
requestValAssert(Bdo_Input::postInteger('absent', 9) === 9, 'postInteger() retourne le défaut si absent');
requestValAssert(Bdo_Input::postInteger('ids') === array(8, 9), 'postInteger() convertit un tableau POST en entiers');
requestValAssert(Bdo_Input::request('comment') === 'dans le POST', 'le POST l\'emporte sur l\'URL');
requestValAssert(Bdo_Input::requestInteger('id_edition') === 34, 'lit un entier du POST');
requestValAssert(Bdo_Input::requestInteger('ids') === array(8, 9), 'requestInteger() donne priorité au tableau POST');
// Champ vidé volontairement : la valeur vide du POST est gardée
requestValAssert(Bdo_Input::request('email_pret', 'défaut') === '', 'garde une valeur vide envoyée en POST');
// Champ absent du POST : celui de l'URL
$_GET['flg_lu'] = 'O';
requestValAssert(Bdo_Input::request('flg_lu', 'N') === 'O', 'lit l\'URL pour un champ absent du POST');

// Parité des 6 alias @deprecated de inc/util.inc.php
requestValAssert(getVal('comment') === Bdo_Input::get('comment'), 'alias getVal()');
requestValAssert(getValInteger('ids') === Bdo_Input::getInteger('ids'), 'alias getValInteger()');
requestValAssert(postVal('comment') === Bdo_Input::post('comment'), 'alias postVal()');
requestValAssert(postValInteger('ids') === Bdo_Input::postInteger('ids'), 'alias postValInteger()');
requestValAssert(requestVal('comment') === Bdo_Input::request('comment'), 'alias requestVal()');
requestValAssert(requestValInteger('id_edition') === Bdo_Input::requestInteger('id_edition'), 'alias requestValInteger()');

echo "$checks vérifications, $failures échec(s)\n";
exit($failures ? 1 : 0);
