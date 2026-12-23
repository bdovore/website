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
    'id_serie' => '12', 'cote' => '3.5', 'propid' => 'abc', 'alb_id' => array('4', '5'), 'text' => "l'été"
), array('id_serie', 'cote', 'propid', 'alb_id'));
legacyInputAssert($_SESSION['social_identity'] === 'origine', 'la session ne vient jamais de l\'URL');
legacyInputAssert($libre === 'origine', 'aucune variable globale créée');
legacyInputAssert($_GET['id_serie'] === 12 && $_GET['cote'] === 3.5, 'identifiants convertis en nombres');
legacyInputAssert($_GET['propid'] === 0, 'identifiant non numérique neutralisé sans erreur');
legacyInputAssert($_GET['alb_id'] === array('4', '5') && $_GET['text'] === "l'été", 'autres valeurs inchangées');
legacyInputAssert(!preg_match('/\$\$|\$\{\s*\$|\bextract\s*\(/', file_get_contents($root . '/inc/conf.inc.php')), 'conf.inc.php ne crée plus de variables dynamiques');

// Liste des séries : la lettre est échappée
class Bdo_Db_Line {}
$requetes = array();
function Db_Escape_String($value) { return addslashes($value); }
function Db_query($sql) { global $requetes; $requetes[] = $sql; return false; }
function Db_fetch_object($result) { return false; }
require_once $root . '/mvc/models/Serie.php';
$serie = (new ReflectionClass('Serie'))->newInstanceWithoutConstructor();
$serie->getListSerie("A' UNION SELECT 1 -- ");
legacyInputAssert(strpos($requetes[0], "like 'A\\' UNION") !== false, 'apostrophe échappée dans la liste des séries');
$serie->getListSerie(array('A'));
legacyInputAssert(strpos($requetes[1], "like 'A%'") !== false, 'tableau remplacé par la lettre par défaut');

echo "$checks contrôles des anciens paramètres, $failures échec(s).\n";
exit($failures ? 1 : 0);
