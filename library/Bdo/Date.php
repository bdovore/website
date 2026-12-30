<?php

/**
 * Helpers de manipulation et de validation de dates.
 *
 * Extrait de inc/util.inc.php et inc/function.inc.php (issue #57) : la logique
 * des fonctions globales fr_date, Verif_Time, Verif_Date, Verif_DateHeure,
 * explodeDate, PrepaDate, PrepaTime, TimestampDate, translate_date,
 * completeDate, validateDate, zeroFill, cv_date, month_to_text, is_dateFr et
 * dateParution vit ici. Les fonctions globales restent en alias de transition
 * et délèguent à cette classe (dateParution globale, morte, a été supprimée :
 * seul le helper de vue fichealbum l'utilisait, via sa propre copie).
 */
class Bdo_Date {

    /**
     * Complète un nombre avec des zéros à gauche (str_pad).
     */
    public static function zeroFill ($Num, $lentgh = 2)
    {
        return str_pad($Num, $lentgh, '0', STR_PAD_LEFT);
    }

    /**
     * Valide et normalise une heure "H:M[:S]" en "HH:MM[:SS]", sinon false.
     */
    public static function verifTime ($Time)
    {
        $Tableau = array();
        $timeOk = '';

        $Tableau = explode(':', $Time);
        if (1 > count($Tableau)) {
            $Tableau = explode('-', $Date);
            if (1 > count($Tableau)) {
                return false;
            }
        }

        if (is_numeric($Tableau[0]) and ($Tableau[0] < 24)) {
            $Heure = self::zeroFill($Tableau[0]);
        }
        else {
            return false;
        }

        if (is_numeric($Tableau[1]) and ($Tableau[1] < 60)) {
            $Minute = self::zeroFill($Tableau[1]);
        }
        else {
            return false;
        }

        if (3 == count($Tableau)) {
            if (is_numeric($Tableau[2]) and ($Tableau[2] < 60)) {
                $Seconde = self::zeroFill($Tableau[2]);
            }
            else {
                $Seconde = '00';
            }
        }

        $timeOk = $Heure . ':' . $Minute;

        if (isset($Seconde)) $timeOk .= ':' . $Seconde;

        return $timeOk;
    }

    /**
     * Explose une date en fonction du séparateur et retourne un tableau avec
     * les éléments dans l'ordre array(aaaa,mm,dd), sinon false.
     *
     * @param string $s_date
     * @return array|false
     */
    public static function explodeDate ($s_date)
    {
        $a_date = explode('-', $s_date);

        if (2 > count($a_date)) {
            $a_date = explode('/', $s_date);
            if (2 > count($a_date)) {
                return false;
            }
            $a_temp[2] = $a_date[0];
            $a_temp[1] = $a_date[1];
            $a_temp[0] = $a_date[2];
            $a_date = $a_temp;
        }

        return $a_date;
    }

    /**
     * Valide et normalise une date en "JJ/MM/AAAA", sinon false.
     */
    public static function verifDate ($Date)
    {
        $Tableau = self::explodeDate($Date);

        if (is_numeric($Tableau[2]) ) {
            $Jour = self::zeroFill($Tableau[2]);

        }
        else {
            return false;
        }

        if (is_numeric($Tableau[1]) ) {
            $Mois = self::zeroFill($Tableau[1]);
        }
        else {
            return false;
        }

        if (2 == count($Tableau)) {
            if (($Mois + 0) <= date('n')) $Tableau[0] = date('Y') + 1;
            else
                $Tableau[0] = date('Y');
        }

        if (is_numeric($Tableau[0])) {
            if (strlen($Tableau[0]) <= 2) {
                $Tableau[0] = self::zeroFill($Tableau[0]);

                if (49 > $Tableau[0]) $Annee = '20' . $Tableau[0];
                else
                    $Annee = '19' . $Tableau[0];
            }
            elseif (strlen($Tableau[0]) == 4) {
                $Annee = $Tableau[0];
            }
            else {
                return false;
            }
        }
        else {
            return false;
        }

        $Date_SQL = $Jour . '/' . $Mois . '/' . $Annee;

        if (checkdate($Mois, $Jour, $Annee) || ($Mois==0 and $Jour==0)) {
            return $Date_SQL;
        }
        else {
            return false;
        }
    }

    /**
     * Valide une date, une heure ou un couple date heure et retourne la
     * valeur normalisée, sinon false.
     */
    public static function verifDateHeure ($val)
    {
        if (stristr($val, ' '))     // cas date heure
        {
            $tab = explode(' ', $val);
            $dateVal = self::verifDate($tab[0]);
            $timeVal = self::verifTime($tab[1]);

            if ($dateVal and $timeVal) {
                return $dateVal . ' ' . $timeVal;
            }
        }
        else if (stristr($val, ':') === true)     // cas heure seule
        {
            return self::verifTime($val);
        }
        else     // cas date seule
        {
            return self::verifDate($val);
        }

        return false;
    }

    /**
     * Prépare une date validée en fragment SQL STR_TO_DATE(), sinon false.
     */
    public static function prepaDate ($val)
    {
        if ($val = self::verifDateHeure($val)) {
            switch (strlen($val)) {
                case 8:
                    $to_date = "STR_TO_DATE('" . $val . "', '%d/%m/%y')";
                    break;
                case 10:
                    $to_date = "STR_TO_DATE('" . $val . "', '%d/%m/%Y')";
                    break;
                case 16:
                    $to_date = "STR_TO_DATE('" . $val . "', '%d/%m/%Y %H:%i')";
                    break;
                case 19:
                    $to_date = "STR_TO_DATE('" . $val . "', '%d/%m/%Y %H:%i:%s')";
                    break;
                default:
                    {
                        return false;
                    }
            }
            return $to_date;
        }
        else {
            return false;
        }
    }

    /**
     * Prépare une heure validée en fragment SQL TIME_FORMAT(), sinon false.
     */
    public static function prepaTime ($val)
    {
        if ($val = self::verifTime($val)) {
            return "TIME_FORMAT('" . $val . "', '%H:%i:%s')";
        }
        else {
            return false;
        }
    }

    /**
     * Timestamp Unix d'une date validée, sinon false.
     */
    public static function timestampDate ($date)
    {
        if (self::verifDateHeure($date)) {
            $a_date = self::explodeDate($date);
        }
        else {
            return false;
        }

        return mktime((isset($a_date[3]) ? $a_date[3] : 0), (isset($a_date[4]) ? $a_date[4] : 0), (isset($a_date[5]) ? $a_date[5] : 0),
                (isset($a_date[1]) ? $a_date[1] : 0), (isset($a_date[2]) ? $a_date[2] : 0), (isset($a_date[0]) ? $a_date[0] : 0));
    }

    /**
     * Traduit une date selon la langue de session (fr : JJ/MM/AAAA, sinon
     * AAAA-MM-JJ), en conservant l'heure éventuelle. False si inexploitable.
     */
    public static function translateDate ($val, $type = false)
    {
        if ($a_date = self::explodeDate($val)) {
            switch ($_SESSION['ID_LANG']) {
                case 'fr':
                    {
                        $s_date = (isset($a_date[2]) ? $a_date[2] : '') . ((isset($a_date[1]) and isset($a_date[2])) ? '/' : '') .
                                 (isset($a_date[1]) ? $a_date[1] : '') . ((isset($a_date[0]) and isset($a_date[1])) ? '/' : '') .
                                 (isset($a_date[0]) ? $a_date[0] : '') .
                                 (((isset($a_date[0]) or isset($a_date[1]) or isset($a_date[2])) and
                                 (isset($a_date[3]) or isset($a_date[4]) or isset($a_date[5]))) ? ' ' : '') .
                                 (isset($a_date[3]) ? $a_date[3] : '') . ((isset($a_date[3]) and isset($a_date[4])) ? ':' : '') .
                                 (isset($a_date[4]) ? $a_date[4] : '') . ((isset($a_date[4]) and isset($a_date[5])) ? ':' : '') .
                                 (isset($a_date[5]) ? $a_date[5] : '');
                        break;
                    }

                default:
                    {
                        $s_date = (isset($a_date[0]) ? $a_date[0] : '') . ((isset($a_date[1]) and isset($a_date[0])) ? '-' : '') .
                                 (isset($a_date[1]) ? $a_date[1] : '') . ((isset($a_date[2]) and isset($a_date[1])) ? '-' : '') .
                                 (isset($a_date[2]) ? $a_date[2] : '') .
                                 (((isset($a_date[0]) or isset($a_date[1]) or isset($a_date[2])) and
                                 (isset($a_date[3]) or isset($a_date[4]) or isset($a_date[5]))) ? ' ' : '') .
                                 (isset($a_date[3]) ? $a_date[3] : '') . ((isset($a_date[3]) and isset($a_date[4])) ? ':' : '') .
                                 (isset($a_date[4]) ? $a_date[4] : '') . ((isset($a_date[4]) and isset($a_date[5])) ? ':' : '') .
                                 (isset($a_date[5]) ? $a_date[5] : '');
                    }
            }
            return $s_date;
        }
        return false;
    }

    /**
     * Complète une date partielle (AAAA-MM, MM/AAAA, JJ/MM/AAAA) en date
     * complète, en remplaçant les jours/mois "00" par "01".
     */
    public static function completeDate ($date)
    {
        if(substr($date,-2) === "-0" ) {
            $date = substr($date,0,strlen($date)-2)."-00";
        }
        if (stristr($date, '-00')) {
            $date = str_replace('-00', '-01', $date);
        }
        if (stristr($date, '00/')) {
            $date = str_replace('00/', '01/', $date);
        }

        if (preg_match('#^[0-9]{4}\-[0-9]{2}$#', $date)) {
            $date .= '-01';
        }
        if (preg_match('#^[0-9]{2}\/[0-9]{4}$#', $date)) {
            $date = '01/' . $date;
        }
        if (preg_match('#^[0-9]{2}\/[0-9]{2}\/[0-9]{4}$#', $date)) {
            $date = date("Y-m-d", self::timestampDate($date));
        }

        return $date;
    }

    /**
     * Vérifie qu'une date "AAAA-MM-JJ" est valide (calendairement).
     */
    public static function validateDate ($date)
    {
        $d = DateTime::createFromFormat('Y-m-d', $date);
        return $d && $d->format('Y-m-d') === $date;
    }

    /**
     * Formate une date SQL (AAAA-MM-JJ ou datetime) selon la langue de
     * session : JJ/MM/AAAA en français, tronquée à la date sinon.
     */
    public static function frDate ($val, $type = false)
    {
        if ($type == false)
        {
            switch(strlen($val))
            {
                case 8 :
                case 10 : // cas sans heure
                    $type = 'date';
                    break;
                case 19 : // cas avec l'heure
                    $type = 'datetime';
                    break;
                default  :
                    {
                        return $val;
                    }
            }
        }
        switch ($_SESSION['ID_LANG'])
        {
            case '_FR';
            switch($type)
            {
                case 'date'  : // cas sans heure
                    $val = substr($val,0,10);
                    $tab_j = explode('-', $val);
                    if (3 != count($tab_j)) return $val;
                    $date = $tab_j[2].'/'.$tab_j[1].'/'.$tab_j[0];
                    break;
                case 'datetime'  : // cas avec l'heure
                case 'timestamp'     : // cas avec l'heure
                    $tab_j_h = explode(" ", $val);
                    if (2 != count($tab_j_h)) return $val;
                    $tab_j = explode('-', $tab_j_h[0]);
                    if (3 != count($tab_j)) return $val;
                    $date = $tab_j[2].'/'.$tab_j[1].'/'.$tab_j[0].' '.$tab_j_h[1];
                    break;
                default  :
                    {
                        $date = $val;
                    }
            }
            break;
            default  :
                switch($type)
                {
                    case 'date'  : // cas sans heure
                        $date = substr($val,0,10);
                        break;
                    case 'timestamp'     : // cas avec l'heure
                    case 'datetime'  : // cas avec l'heure
                    default  :
                        {
                            $date = $val;
                        }
                }

        }

        return $date;
    }

    /**
     * Convertit une date en toutes lettres ("janvier 2024") en date SQL
     * (AAAA-MM-01). Retourne null si le mois n'est pas reconnu.
     */
    public static function cvDate ($text)
    {
        $date = explode(" ", $text);
        switch ($date[0]) {
            case 'janvier':
                return $date[1] . "-01-01";
            case 'février':
                return $date[1] . "-02-01";
            case 'mars':
                return $date[1] . "-03-01";
            case 'avril':
                return $date[1] . "-04-01";
            case 'mai':
                return $date[1] . "-05-01";
            case 'juin':
                return $date[1] . "-06-01";
            case 'juillet':
                return $date[1] . "-07-01";
            case 'août':
                return $date[1] . "-08-01";
            case 'septembre':
                return $date[1] . "-09-01";
            case 'octobre':
                return $date[1] . "-10-01";
            case 'novembre':
                return $date[1] . "-11-01";
            case 'décembre':
                return $date[1] . "-12-01";
        }
    }

    /**
     * Convertit un numéro de mois (1-12) en nom de mois français.
     */
    public static function monthToText ($month)
    {
        $months = array(
                "Janvier",
                "Février",
                "Mars",
                "Avril",
                "Mai",
                "Juin",
                "Juillet",
                "Août",
                "Septembre",
                "Octobre",
                "Novembre",
                "Décembre"
        );
        return $months[$month - 1];
    }

    /**
     * Vérifie qu'une chaîne est une date française JJ/MM/AAAA.
     */
    public static function isDateFr ($value)
    {
        return preg_match('`^(((0[1-9])|(1\d)|(2\d)|(3[0-1]))\/((0[1-9])|(1[0-2]))\/(\d{4}))$`',$value);
    }

    /**
     * Libellé de date de parution : date traduite si elle est récente
     * (moins d'un mois), "Mois AAAA" sinon, message si absente.
     */
    public static function dateParution ($date, $flag = 0)
    {
        if (! empty($date)) {
            // date de parution superieur a date du jour moins 1 mois
            if (self::timestampDate($date) > (time() - 2592000)) {
                $dte_parution = self::translateDate($date);
            }
            else {
                $dte_parution = self::monthToText(substr($date, 5, 2)) . " " . substr($date, 0, 4);
            }
        }
        else {
            if ($flag == 1) $dte_parution = "Date introuvable";
            else
                $dte_parution = "Champ 'date' non-rempli";
        }
        return $dte_parution;
    }
}
