<?php
/*
 * exit("Bdovore.com<br />En maintenance !<br /> Reprise de service dans 1 heure
 * (23h30 heure française)... Enfin j'espère. .<br />.<br />.<br />.<br />.<br
 * />.<br />Bon ! Finalement ce ne sera pas avant 00h30. J'ai pas les yeux en
 * face des trous.<br /> <br />Thanaos.");
 */

require_once ('..' . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'constante.php');
require_once BDO_DIR . 'config' . DIRECTORY_SEPARATOR . 'parabd.php';
require_once BDO_DIR . 'config' . DIRECTORY_SEPARATOR . 'mobile.php';
require_once BDO_DIR . 'config' . DIRECTORY_SEPARATOR . 'social.php';
require_once BDO_DIR . "vendor".DS."autoload.php";
// ----------------------------------------------------
// time Zone
date_default_timezone_set ( 'Europe/Paris' );

// fichiers de fonctions
include_once (BDO_DIR . 'inc' . DS . 'util.inc.php');
include_once (BDO_DIR . 'inc' . DS . 'mysql.inc.php');
include_once (BDO_DIR . 'inc' . DS . 'function.inc.php');
include_once (BDO_DIR . 'inc' . DS . 'function.cle.inc.php');
include_once (BDO_DIR . 'inc' . DS . 'function_design.inc.php');

// tableau des roles
$user_status = array(
        0 => "Aministrateur",
        1 => "Modérateur",
        2 => "Membre",
        5 => "Visiteur",
        98 => "En attente",
        99 => "Désactivé"
);

// str_replace utile uniquement en local
if (defined('BDO_URL_RELATIVE') && strlen(BDO_URL_RELATIVE) > 0)
    $_SERVER['REQUEST_URI'] = str_replace(BDO_URL_RELATIVE, '', $_SERVER['REQUEST_URI']);

//
$a_request_uri = explode('?',$_SERVER['REQUEST_URI']);
$request_uri = $a_request_uri[0];

// ltrim enlève le ou les '/' en début de $requete_uri
// nb: trim() enlèverait aussi à la fin, mais un '/' final *pourrait* être une partie importante de la requête
$request_uri = ltrim($request_uri,'/');

/*
 * Anciennes URLs en .php : le routeur legacy accesByExtension est supprimé (issue #51).
 * - /index.php redirige vers l'accueil, comme l'ancien accesByExtension/index.php ;
 * - /serie.php est portée par SerieBD::Legacy (redirection vers serie-bd-id-slug) ;
 * - les redirections simples (browser.php, guest.php, forum/, phone/...) sont dans .htaccess ;
 * - toute autre URL .php abandonnée répond 404.
 */
if (preg_match('#^index\.php$#i', $request_uri)) {
    header('Location: ' . BDO_URL, true, 301);
    exit;
}
if (preg_match('#^serie\.php$#i', $request_uri)) {
    $request_uri = 'seriebd/legacy';
}
elseif (stristr($request_uri, '.php')) {
    http_response_code(404);
    readfile(BDO_DIR . 'public' . DS . 'erreur404.html');
    exit;
}
/*
 * Réécriture spécifique pour les pages SerieBD : on veut du URL rewriting contenant le titre des séries pour meilleurs indexation google
 */
// regex pour URLs du type serie-bd-id-...
if (preg_match('/^serie-bd[-]*(\d+)/', $request_uri, $match)) {
    $request_uri = "seriebd";
    $_GET["id_serie"] = $match[1];
}
// regex pour URLs du type auteur-bd-id-...
if (preg_match('/^auteur-bd[-]*(\d+)/', $request_uri, $match)) {
    $request_uri = "auteurbd";
    $_GET["id_auteur"] = $match[1];
}
// regex pour URLs du type collection-edition-id-...
if (preg_match('/^collection-edition[-]*(\d+)/', $request_uri, $match)) {
    $request_uri = "collectionbd";
    $_GET["id_collection"] = $match[1];
}
if ($request_uri) {
    $params = explode('/', $request_uri);
}
else {
    $params = array();
}

$controller = isset($params[0]) ? ucfirst(strtolower($params[0])) : 'Accueil';

//TODO ça devrait vraiment être dans .htaccess un truc pareil ...
if ($controller === "Forum") {
    header("Location: " . BDO_URL_FORUM);
    die();
} elseif ($controller === "Phone") {
    header("Location: " . BDO_PROTOCOL . "://phone.bdovore.com/");
    die();
}
// nb une URL du type http://bdovore.com/admin/ donne $params[1] == ''
// --> erreur 404 si on ne vérifie pas la longueur de $params[1]
$action = ( isset($params[1]) && strlen($params[1]) ) ? ucfirst(strtolower($params[1])) : 'Index';

Bdo_Cfg::setVar('controller', $controller);
Bdo_Cfg::setVar('action', $action);
