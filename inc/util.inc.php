<?php

// charge automatiquement la classe 'Bdo_Name' à partir de 'library/Bdo/Name.php'
// (ou, plus généralement, 'Foo_Name' de 'library/Foo/Name.php')
// grâce à cette fonction, les classes sont chargées automatiquement lorsqu'elles sont appellées
// par exemple le premier appel à Bdo_Cfg déclenche un "require_once library/Bdo/Cfg.php"
function __autoload_classes ($class_name)
{
    //$a_className = explode('_', $class_name);
    //$classFile = implode(DS, $a_className);
    // "__Bdo_Name_" --> "Bdo/Name"
    $ds = defined('DS') ? DS : DIRECTORY_SEPARATOR;
    $bdoDir = defined('BDO_DIR') ? BDO_DIR : dirname(__DIR__) . $ds;
    $classFile = str_replace( '_', $ds, trim($class_name, '_') );
    $file = $bdoDir . 'library' . $ds . $classFile . '.php';

    if (is_file($file)) {
        require_once $file;
    } else {
        //echo "Erreur : classe manquante: <b>" . htmlentities($class_name) . "</b><br/>" ;
        return false;
    }
}

// __autoload est 'deprecated', il est recommandé d'utiliser spl_autoload_register() à la place
spl_autoload_register('__autoload_classes');

require_once dirname(__DIR__) . '/library/Bdo/Input.php';
require_once dirname(__DIR__) . '/library/Bdo/Date.php';

function htmlPrepaTexte($val)
{
    return htmlspecialchars($val, ENT_QUOTES, "UTF-8");
}

/**
 * Affiche une donnée saisie par un membre comme du texte, jamais comme du HTML.
 * Les entités déjà présentes en base (&eacute;, &nbsp;) restent interprétées.
 */
function echapper($val)
{
    return htmlspecialchars((string) $val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
}

/** Même protection, en conservant les retours à la ligne (y compris les anciens <br>). */
function echapperTexte($val)
{
    $texte = preg_replace('~<br\s*/?>(?:\r\n|\r|\n)?~i', "\n", (string) $val);
    return nl2br(echapper($texte));
}

/** Valeur exacte d'un champ de formulaire, par exemple une recherche. */
function echapperSaisie($val)
{
    return htmlspecialchars((string) $val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function NlToBrWordWrap($txt,$long=0,$hpt=true)
{
    if (0==$long)
    {
        $long=BDO_WORDWRAP_LENGTH;
    }
    if ($hpt)
        $txt = nl2br(htmlPrepaTexte(wordwrap($txt,$long,"\n",false)));
    else
        $txt = nl2br(wordwrap($txt,$long,"\n",false));
    return $txt;
}

/** @deprecated alias de transition vers Bdo_Date::frDate() (issue #57). */
function fr_date ($val,$type=false)
{
    return Bdo_Date::frDate($val, $type);
}
function affFormatByteDown($value, $limes = 6, $comma = 0)
{
    $dh           = PMA_pow(10, $comma);
    $li           = PMA_pow(10, $limes);
    $return_value = $value;


    // shortcuts for Byte, Kilo, Mega, Giga, Tera, Peta, Exa
    if ("_EN" == $_SESSION['ID_LANG'])
        $byteUnits = array('B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB', 'EiB');
    else
        $byteUnits = array('o', 'Ko', 'Mo', 'Go', 'To', 'Po', 'Eo');


    $unit         = $byteUnits[0];

    for ($d = 6, $ex = 15; $d >= 1; $d--, $ex-=3) {
        if (isset($byteUnits[$d]) && $value >= $li * PMA_pow(10, $ex)) {
            // use 1024.0 to avoid integer overflow on 64-bit machines
            $value = round($value / (PMA_pow(1024, $d) / $dh)) /$dh;
            $unit = $byteUnits[$d];
            break 1;
        } // end if
    } // end for

    if ($unit != $byteUnits[0]) {
        $return_value = number_format($value, $comma, '.', ' ');
    } else {
        $return_value = number_format($value, 0, '.', ' ');
    }

    return $return_value.' '.$unit;
}
/**
 * Exponential expression / raise number into power
 *
 * @uses    function_exists()
 * @uses    bcpow()
 * @uses    gmp_pow()
 * @uses    gmp_strval()
 * @uses    pow()
 * @param   number  $base
 * @param   number  $exp
 * @param   string  pow function use, or false for auto-detect
 * @return  mixed  string or float
 */
function PMA_pow($base, $exp, $use_function = false)
{
    static $pow_function = null;
    if (null == $pow_function) {
        if (function_exists('bcpow')) {
            // BCMath Arbitrary Precision Mathematics Function
            $pow_function = 'bcpow';
        } elseif (function_exists('gmp_pow')) {
            // GMP Function
            $pow_function = 'gmp_pow';
        } else {
            // PHP function
            $pow_function = 'pow';
        }
    }

    if (! $use_function) {
        $use_function = $pow_function;
    }

    switch ($use_function) {
        case 'bcpow' :
            $pow = bcpow($base, $exp);
            break;
        case 'gmp_pow' :
            $pow = gmp_strval(gmp_pow($base, $exp));
            break;
        case 'pow' :
            $base = (float) $base;
            $exp = (int) $exp;
            if ($exp < 0) {
                return false;
            }
            $pow = pow($base, $exp);
            break;
        default:
            $pow = $use_function($base, $exp);
    }

    return $pow;
}

function TransConstante($txt)
{
    $tab_const = array();
    $tab = explode('{{',$txt);
    foreach ($tab as $val)
    {
        if (mb_strpos($val,'}}') !== false)
        {
            $const = mb_substr($val,0,mb_strpos($val,'}}'));
            $tab_const[$const] = $const;
        }
    }
    foreach ($tab_const as $const)
    {
        if (defined($const) and (in_array($const,cfg::getVar('a_constVisible')) or (stristr($const,'LANG_'))))
        {
            if ($const != 'CFG_DATE')
            {
                $val_const = constant($const);
            }
            else
            {
                $val_const = Bdo_Date::frDate(constant($const),'date');
            }
            $txt = mb_ereg_replace('{{'.$const.'}}',$val_const,$txt);
        }
        elseif (strpos($const,'#') === 0)
        {
            $varName = mb_substr($const,1);
            $val_const =  $GLOBALS[$varName];
            $txt = mb_ereg_replace('{{'.$const.'}}',$val_const,$txt);

        }
        elseif (strpos($const,'url::') === 0)
        {
            $url = mb_substr($const,5);

            $val_const = '';
            $curl = new CURL();
            $opts = array(
                    CURLOPT_TIMEOUT         =>5,
                    CURLOPT_CONNECTTIMEOUT  =>5,
                    CURLOPT_RETURNTRANSFER  => true,
                    CURLOPT_FOLLOWLOCATION  => false
            );

            $curl->addSession( $url, $opts );
            $page = $curl->execSingle();

            if ($page = $curl->execSingle())
            {
                if (stripos($page, '<body') !== false) {
                    $content = preg_match('#<body([^>]*)>(.+)</body>#isU',$page,$matches);
                    $val_const = preg_replace(array('#<body([^>]*)>#isU','#</body>#isU'),'',$matches[0]);
                }
                else {
                    $val_const = $page;
                }
            }
            else {
                $val_const = 'erreur : page ['.url.'] non-trouvée !';
            }
            $curl->clear();

            $txt = mb_ereg_replace('{{'.$const.'}}',$val_const,$txt);
        }
    }
    return $txt;
}

// Une initiale Unicode, ponctuation et symboles compris, pour la page et le sitemap.
function lettreIndex($lettre) {
    return is_string($lettre) && preg_match('/^[\p{L}\p{N}\p{P}\p{S}]$/uD', $lettre) ? strtoupper($lettre) : "A";
}

// Motif SQL d'une initiale : seul le % final est un joker. À utiliser avec ESCAPE '!'.
function motifIndex($lettre) {
    $initiale = strtr(lettreIndex($lettre), array('!' => '!!', '%' => '!%', '_' => '!_'));
    return Db_Escape_String($initiale) . '%';
}

function legacyInvalidId ()
{
    http_response_code(400);
    exit('Identifiant invalide.');
}

// Entier positif, sans conversion partielle ni dépassement de capacité.
function legacyPositiveId ($value)
{
    if (is_int($value) && $value > 0) return $value;
    if (!is_string($value) || !preg_match('/^[0-9]+$/D', $value)) legacyInvalidId();
    $id = (int) $value;
    if ($id <= 0 || (string) $id !== ltrim($value, '0')) legacyInvalidId();
    return $id;
}

// Valider le lot entier avant la première écriture ou suppression de fichier.
function legacyIdList ($values)
{
    if (!is_array($values)) legacyInvalidId();
    return array_map('legacyPositiveId', $values);
}

function legacyNormalizeInput ($a_input, $a_numericKeys)
{
    foreach ($a_input as $key => $val) {
        if (!in_array($key, $a_numericKeys, true)) continue;
        if ($key === 'cote' || $key === 'prix') {
            $a_input[$key] = is_numeric($val) ? $val + 0 : 0;
        } elseif (is_array($val) && ($key === 'alb_id' || $key === 'id_tome')) {
            $a_input[$key] = legacyIdList($val);
        } else {
            $a_input[$key] = legacyPositiveId($val);
        }
    }
    return $a_input;
}

function issetNotEmpty ($var)
{
    if (isset($var) and ! empty($var)) {
        return true;
    }
    return false;
}

function notIssetOrEmpty ($var)
{
    if (! isset($var) or empty($var)) {
        return true;
    }
    return false;
}

/** @deprecated alias de transition vers Bdo_Input::get() (issue #57). */
function getVal ($nomvar, $default = '')
{
    return Bdo_Input::get($nomvar, $default);
}

/** @deprecated alias de transition vers Bdo_Input::getInteger() (issue #57). */
function getValInteger ($nomvar, $default = 0)
{
    return Bdo_Input::getInteger($nomvar, $default);
}

/**
 * Valeur d'un paramètre envoyé dans le corps d'un POST (formulaire), sinon
 * dans l'URL. Pour les données personnelles (commentaire, emprunteur) : dans
 * le corps du POST, elles n'apparaissent pas dans les logs d'accès du serveur.
 * @deprecated alias de transition vers Bdo_Input::request() (issue #57).
 */
function requestVal ($nomvar, $default = '')
{
    return Bdo_Input::request($nomvar, $default);
}

/** @deprecated alias de transition vers Bdo_Input::requestInteger() (issue #57). */
function requestValInteger ($nomvar, $default = 0)
{
    return Bdo_Input::requestInteger($nomvar, $default);
}

/** @deprecated alias de transition vers Bdo_Input::post() (issue #57). */
function postVal ($nomvar, $default = '')
{
    return Bdo_Input::post($nomvar, $default);
}

/** @deprecated alias de transition vers Bdo_Input::postInteger() (issue #57). */
function postValInteger ($nomvar, $default = 0)
{
    return Bdo_Input::postInteger($nomvar, $default);
}

/** Session-scoped CSRF token dedicated to a Para-BD mutation scope. */
function parabdCsrfToken ($scope = 'write')
{
    if (!isset($_SESSION['parabd_csrf']) || !is_array($_SESSION['parabd_csrf'])) {
        $_SESSION['parabd_csrf'] = array();
    }
    if (empty($_SESSION['parabd_csrf'][$scope])) {
        $_SESSION['parabd_csrf'][$scope] = bin2hex(random_bytes(32));
    }
    return $_SESSION['parabd_csrf'][$scope];
}

function parabdValidateCsrf ($scope, $token)
{
    $expected = isset($_SESSION['parabd_csrf'][$scope]) ? $_SESSION['parabd_csrf'][$scope] : '';
    return is_string($token) && $expected !== '' && hash_equals($expected, $token);
}

/**
 * Jeton CSRF lié à la session, dédié aux mutations de l'administration du catalogue.
 * Un périmètre (scope) distinct isole l'admin catalogue des autres domaines (Para-BD, etc.).
 */
function adminCsrfToken ($scope = 'admin-catalogue')
{
    if (!isset($_SESSION['admin_csrf']) || !is_array($_SESSION['admin_csrf'])) {
        $_SESSION['admin_csrf'] = array();
    }
    if (empty($_SESSION['admin_csrf'][$scope])) {
        $_SESSION['admin_csrf'][$scope] = bin2hex(random_bytes(32));
    }
    return $_SESSION['admin_csrf'][$scope];
}

function adminValidateCsrf ($scope, $token)
{
    $expected = isset($_SESSION['admin_csrf'][$scope]) ? $_SESSION['admin_csrf'][$scope] : '';
    return is_string($token) && $expected !== '' && hash_equals($expected, $token);
}

/** Champ caché à insérer dans chaque formulaire de mutation de l'admin. */
function adminCsrfField ($scope = 'admin-catalogue')
{
    return '<input type="hidden" name="csrf_token" value="' . adminCsrfToken($scope) . '">';
}

/**
 * Statut HTTP refusant une mutation de l'admin : 405 si la méthode n'est pas POST,
 * 403 si le jeton CSRF est absent ou invalide, null si la mutation est autorisée.
 */
function adminMutationHttpStatus ($method, $token, $scope = 'admin-catalogue')
{
    if (strcasecmp($method, 'POST') !== 0) {
        return 405;
    }
    if (!adminValidateCsrf($scope, $token)) {
        return 403;
    }
    return null;
}

/** Refus d'accès à l'admin : statut 403 et message français, sans autre sortie. */
function adminDenyAccess ()
{
    http_response_code(403);
    die('Accès refusé.');
}

/** Affiche les entrées de menu Para-BD (module public). */
function parabdMenuVisible ()
{
    return defined('BDO_PARABD_ENABLED') && BDO_PARABD_ENABLED;
}

function var_dump_pre ($var)
{
    echo "<pre>";
    var_dump($var);
    echo "</pre>";
}

function echo_pre ($var)
{
    echo "<pre>";
    echo $var;
    echo "</pre>";
}


function tabOfFetchObj ($resultat, $columnKey = '')
{
    $tab_obj = array();
    while ($obj = Db_fetch_object($resultat)) {
        if (empty($columnKey)) $tab_obj[] = $obj;
        else
            $tab_obj[$obj->$columnKey][] = $obj;
    }
    Db_free_result($resultat);
    return $tab_obj;
}

function firstObjectArray ($data)
{
    if (is_array($data)) {
        return firstObjectArray(current($data));
    }
    else if (is_object($data)) {
        return $data;
    }
    else {
        return false;
    }
}

function tableOfFetchObj ($data, $a_onlyCol = array(), $specialChar = false)
{
    if (is_array($data)) {
        if (0 == count($data)) return false;
        $tab_objVar = get_object_vars(firstObjectArray($data));
        $tab_col = array();
        foreach ($tab_objVar as $key => $val) {
            if (! stristr($key, 'bgcolor_')) {
                $obj = new stdClass();
                $obj->name = $key;
                $tab_col[] = $obj;
            }
        }
        $tab_obj = $data;
    }
    else {
        $tab_col = mysqli_fetch_fields($data);
        $tab_obj = array();
        while ($obj = Db_fetch_object($data)) {
            $tab_obj[] = $obj;
        }
        Db_free_result($data);
    }
    if (! empty($a_onlyCol)) {
        foreach ($tab_col as $key => $val) {
            if (! in_array($val->name, $a_onlyCol)) {
                unset($tab_col[$key]);
            }
        }
    }

    echo '<table border=1 cellpadding=2 cellspacing=1 class=scp>
    <tr>';
    foreach ($tab_col as $val) {
        echo "<td valign=top class='entete_admin'>" . $val->name . "</td>";
    }
    echo "</tr>";
    $l = 0;
    foreach ($tab_obj as $key => $obj) {
        if (is_array($obj)) {
            echo '<tr>';
            echo "<td  class='data_admin' colspan=" . count($tab_col) . " valign=top>" . $key;
            tableOfFetchObj($obj);
            echo "</td>";
        }
        else {
            echo '<tr>';

            foreach ($tab_col as $key => $val) {
                echo "<td  class='data_admin' valign=top>";
                if (isset($obj->{$val->name})) {
                    if ('voir' == $val->name) echo $obj->{$val->name};
                    else
                        echo ($specialChar ? htmlspecialchars($obj->{$val->name}) : $obj->{$val->name});
                }
                else {
                    echo '&nbsp;';
                }
                echo "</td>";
            }
        }
        echo "</tr>";
    }

    echo '</table>';
    return $tab_obj;
}

/** @deprecated alias de transition vers Bdo_Date::zeroFill() (issue #57). */
function zeroFill ($Num, $lentgh = 2)
{
    return Bdo_Date::zeroFill($Num, $lentgh);
}

/** @deprecated alias de transition vers Bdo_Date::verifTime() (issue #57). */
function Verif_Time ($Time)
{
    return Bdo_Date::verifTime($Time);
}

/** @deprecated alias de transition vers Bdo_Date::explodeDate() (issue #57). */
function explodeDate ($s_date)
{
    return Bdo_Date::explodeDate($s_date);
}

/** @deprecated alias de transition vers Bdo_Date::verifDate() (issue #57). */
function Verif_Date ($Date)
{
    return Bdo_Date::verifDate($Date);
}

/** @deprecated alias de transition vers Bdo_Date::verifDateHeure() (issue #57). */
function Verif_DateHeure ($val)
{
    return Bdo_Date::verifDateHeure($val);
}

/** @deprecated alias de transition vers Bdo_Date::prepaDate() (issue #57). */
function PrepaDate ($val)
{
    return Bdo_Date::prepaDate($val);
}

/** @deprecated alias de transition vers Bdo_Date::prepaTime() (issue #57). */
function PrepaTime ($val)
{
    return Bdo_Date::prepaTime($val);
}

/** @deprecated alias de transition vers Bdo_Date::timestampDate() (issue #57). */
function TimestampDate ($date)
{
    return Bdo_Date::timestampDate($date);
}

/** @deprecated alias de transition vers Bdo_Date::translateDate() (issue #57). */
function translate_date ($val, $type = false)
{
    return Bdo_Date::translateDate($val, $type);
}

/** @deprecated alias de transition vers Bdo_Date::completeDate() (issue #57). */
function completeDate ($date)
{
    return Bdo_Date::completeDate($date);
}
/** @deprecated alias de transition vers Bdo_Date::validateDate() (issue #57). */
function validateDate ($date)
{
    return Bdo_Date::validateDate($date);
}
