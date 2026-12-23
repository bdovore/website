<?php
/** Paramètres des anciennes pages .php et liste des séries : aucune injection, sans base. */
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__);
require_once $root . '/inc/util.inc.php';
$checks = 0; $failures = 0;
function legacyInputAssert($condition, $message) {
    global $checks, $failures; $checks++;
    if (!$condition) { $failures++; fwrite(STDERR, "ECHEC : $message\n"); }
}

// Un paramètre d'URL ne peut plus créer ni écraser de variable, dont la session
$_SESSION = array('social_identity' => 'origine');
$libre = 'origine';
$_GET = legacyNormalizeInput(array(
    '_SESSION' => array('social_identity' => array('id' => '1')), 'libre' => 'forgé',
    'id_serie' => '12', 'cote' => '3.5', 'propid' => '0042', 'alb_id' => array('4', '5'), 'text' => "l'été"
), array('id_serie', 'cote', 'propid', 'alb_id'));
legacyInputAssert($_SESSION['social_identity'] === 'origine', 'la session ne vient jamais de l\'URL');
legacyInputAssert($libre === 'origine', 'aucune variable globale créée');
legacyInputAssert($_GET['id_serie'] === 12 && $_GET['cote'] === 3.5, 'identifiants convertis en nombres');
legacyInputAssert($_GET['propid'] === 42, 'identifiant avec zéros initiaux');
legacyInputAssert($_GET['alb_id'] === array(4, 5) && $_GET['text'] === "l'été", 'lot entier et texte inchangé');

// Le titre et la requête utilisent la même lettre que le sitemap.
class Bdo_Db_Line {}
require_once $root . '/mvc/models/Serie.php';
foreach (range('A', 'Z') as $letter) {
    legacyInputAssert(Serie::lettreIndex($letter) === $letter &&
        Serie::lettreIndex(strtolower($letter)) === $letter, "lettre $letter");
}
foreach (str_split('0123456789') as $digit) {
    legacyInputAssert(Serie::lettreIndex($digit) === $digit, "chiffre $digit");
}
foreach (array('.', "'", '(', '[', '’', '…', 'É', 'à', '+', '@', '%', '_', '!', '龍') as $initiale) {
    legacyInputAssert(Serie::lettreIndex($initiale) === $initiale, "initiale $initiale");
}
foreach (array('', 'AB', ' ', "\t", "\xFF", "Z\n", "l'été", '12', array('B'), null) as $invalid) {
    legacyInputAssert(Serie::lettreIndex($invalid) === 'A', 'lettre invalide remplacée par A');
}

echo "$checks contrôles des anciens paramètres, $failures échec(s).\n";
exit($failures ? 1 : 0);
