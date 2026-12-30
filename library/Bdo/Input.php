<?php

/**
 * Helpers de lecture des paramètres de requête (GET / POST).
 *
 * Extrait de inc/util.inc.php (issue #57) : la logique des fonctions
 * globales getVal / postVal / requestVal et de leurs variantes integer
 * vit ici. Les fonctions globales restent en alias de transition et
 * délèguent à cette classe.
 */
class Bdo_Input {

    /**
     * Valeur d'un paramètre de l'URL (GET), sinon $default.
     */
    public static function get ($nomvar, $default = '')
    {
        $val = isset($_GET[$nomvar]) ? $_GET[$nomvar] : $default;

        return $val;
    }

    /**
     * Version entier de get() : intval() sur la valeur, ou sur chaque
     * élément si le paramètre est un tableau simple.
     */
    public static function getInteger ($nomvar, $default = 0)
    {
        $val = isset($_GET[$nomvar]) ? $_GET[$nomvar] : $default;

        if (is_array($val))
            return array_map('intval',$val); //NB: non recursif --> suppose que $_GET['nom'] est un array simple
        else
            return intval($val);
    }

    /**
     * Valeur d'un paramètre du corps d'un POST (formulaire), sinon $default.
     */
    public static function post ($nomvar, $default = '')
    {
        $val = isset($_POST[$nomvar]) ? $_POST[$nomvar] : $default;

        return $val;
    }

    /**
     * Version entier de post().
     */
    public static function postInteger ($nomvar, $default = 0)
    {
        $val = isset($_POST[$nomvar]) ? $_POST[$nomvar] : $default;

        if (is_array($val))
            return array_map('intval',$val); //NB: non recursif --> suppose que $_POST['nom'] est un array simple
        else
            return intval($val);
    }

    /**
     * Valeur d'un paramètre envoyé dans le corps d'un POST (formulaire), sinon
     * dans l'URL. Pour les données personnelles (commentaire, emprunteur) : dans
     * le corps du POST, elles n'apparaissent pas dans les logs d'accès du serveur.
     */
    public static function request ($nomvar, $default = '')
    {
        return isset($_POST[$nomvar]) ? $_POST[$nomvar] : self::get($nomvar, $default);
    }

    /**
     * Version entier de request().
     */
    public static function requestInteger ($nomvar, $default = 0)
    {
        return isset($_POST[$nomvar]) ? self::postInteger($nomvar, $default) : self::getInteger($nomvar, $default);
    }
}
