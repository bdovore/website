<?php
/** Helpers de date via Bdo_Date et alias historiques, sans base. */
error_reporting(E_ALL);
$checks = 0; $failures = 0;
set_error_handler(function ($severity, $message, $file, $line) {
    global $failures;
    $failures++;
    fwrite(STDERR, "WARNING/ERREUR PHP ($severity) : $message ($file:$line)\n");
    return true;
});
require_once dirname(__DIR__) . '/inc/util.inc.php';
require_once dirname(__DIR__) . '/inc/function.inc.php';
function bdoDateAssert($condition, $message) {
    global $checks, $failures; $checks++;
    if (!$condition) { $failures++; fwrite(STDERR, "ECHEC : $message\n"); }
}

// zeroFill
bdoDateAssert(Bdo_Date::zeroFill('7') === '07', 'zeroFill() complète à 2 chiffres');
bdoDateAssert(Bdo_Date::zeroFill('7', 3) === '007', 'zeroFill() avec longueur fournie');

// verifTime
bdoDateAssert(Bdo_Date::verifTime('14:30') === '14:30', 'verifTime() accepte HH:MM');
bdoDateAssert(Bdo_Date::verifTime('7:05:09') === '07:05:09', 'verifTime() normalise H:M:S');
bdoDateAssert(Bdo_Date::verifTime('7:5') === '07:05', 'verifTime() complète heures et minutes');
bdoDateAssert(Bdo_Date::verifTime('25:00') === false, 'verifTime() refuse 25h');
bdoDateAssert(Bdo_Date::verifTime('14:75') === false, 'verifTime() refuse 75 minutes');
bdoDateAssert(Bdo_Date::verifTime('12') === false, 'verifTime() refuse une valeur sans séparateur sans warning');
bdoDateAssert(Bdo_Date::verifTime('abc') === false, 'verifTime() refuse une chaîne non numérique sans warning');
bdoDateAssert(Bdo_Date::verifTime('') === false, 'verifTime() refuse une chaîne vide');
bdoDateAssert(Bdo_Date::verifTime('-1:30') === false, 'verifTime() refuse une heure négative');
bdoDateAssert(Bdo_Date::verifTime('12:30:45:00') === false, 'verifTime() refuse plus de 3 segments');

// explodeDate
bdoDateAssert(Bdo_Date::explodeDate('2024-12-25') === array('2024', '12', '25'), 'explodeDate() sur date SQL');
// explodeDate (le tableau reconstruit pour les dates françaises a ses clés dans
// l'ordre 2,1,0 : on compare les valeurs par index, comme le fait le code appelant)
$bdoDateExplose = Bdo_Date::explodeDate('25/12/2024');
bdoDateAssert($bdoDateExplose[0] === '2024' && $bdoDateExplose[1] === '12' && $bdoDateExplose[2] === '25', 'explodeDate() sur date française');
$bdoDatePartielle = Bdo_Date::explodeDate('25/12');
bdoDateAssert($bdoDatePartielle[2] === '25' && $bdoDatePartielle[1] === '12' && !isset($bdoDatePartielle[0]), 'explodeDate() sur JJ/MM sans warning');
bdoDateAssert(Bdo_Date::explodeDate('abc') === false, 'explodeDate() retourne false si inexploitable');
bdoDateAssert(Bdo_Date::explodeDate('') === false, 'explodeDate() retourne false sur chaîne vide');

// verifDate
bdoDateAssert(Bdo_Date::verifDate('25/12/2024') === '25/12/2024', 'verifDate() accepte une date française');
bdoDateAssert(Bdo_Date::verifDate('2024-12-25') === '25/12/2024', 'verifDate() normalise une date SQL');
bdoDateAssert(Bdo_Date::verifDate('25/12/24') === '25/12/2024', 'verifDate() étend une année à 2 chiffres');
bdoDateAssert(Bdo_Date::verifDate('31/02/2024') === false, 'verifDate() refuse le 31 février');
bdoDateAssert(Bdo_Date::verifDate('abc') === false, 'verifDate() refuse une chaîne non découpable sans warning');
bdoDateAssert(Bdo_Date::verifDate('') === false, 'verifDate() refuse une chaîne vide sans warning');
bdoDateAssert(Bdo_Date::verifDate('2024-12') === false, 'verifDate() refuse AAAA-MM sans warning');

// verifDateHeure
bdoDateAssert(Bdo_Date::verifDateHeure('25/12/2024') === '25/12/2024', 'verifDateHeure() sur date seule');
bdoDateAssert(Bdo_Date::verifDateHeure('25/12/2024 14:30') === '25/12/2024 14:30', 'verifDateHeure() sur date heure');
bdoDateAssert(Bdo_Date::verifDateHeure('14:30') === false, 'verifDateHeure() refuse une heure seule');
bdoDateAssert(Bdo_Date::verifDateHeure('14:30:05') === false, 'verifDateHeure() refuse une heure seule HH:MM:SS');
bdoDateAssert(Bdo_Date::verifDateHeure('25/12/2024 14:30 extra') === false, 'verifDateHeure() refuse un segment excédentaire');
bdoDateAssert(Bdo_Date::verifDateHeure('') === false, 'verifDateHeure() refuse une chaîne vide');

// prepaDate / prepaTime (fragments SQL)
bdoDateAssert(Bdo_Date::prepaDate('25/12/2024') === "STR_TO_DATE('25/12/2024', '%d/%m/%Y')", 'prepaDate() date seule');
bdoDateAssert(Bdo_Date::prepaDate('25/12/2024 14:30') === "STR_TO_DATE('25/12/2024 14:30', '%d/%m/%Y %H:%i')", 'prepaDate() date heure courte');
bdoDateAssert(Bdo_Date::prepaDate('25/12/2024 14:30:05') === "STR_TO_DATE('25/12/2024 14:30:05', '%d/%m/%Y %H:%i:%s')", 'prepaDate() date heure complète');
bdoDateAssert(Bdo_Date::prepaDate('32/13/2024') === false, 'prepaDate() refuse une date invalide');
bdoDateAssert(Bdo_Date::prepaDate('14:30:05') === false, 'prepaDate() refuse une heure seule');
bdoDateAssert(Bdo_Date::prepaTime('14:30') === "TIME_FORMAT('14:30', '%H:%i:%s')", 'prepaTime() heure valide');
bdoDateAssert(Bdo_Date::prepaTime('25:00') === false, 'prepaTime() refuse une heure invalide');

// timestampDate
bdoDateAssert(Bdo_Date::timestampDate('25/12/2024') === mktime(0, 0, 0, 12, 25, 2024), 'timestampDate() convertit en timestamp');
bdoDateAssert(Bdo_Date::timestampDate('2024-12-25 14:30:05') === mktime(14, 30, 5, 12, 25, 2024), 'timestampDate() gère un datetime SQL');
bdoDateAssert(Bdo_Date::timestampDate('25/12/2024 14:30') === mktime(14, 30, 0, 12, 25, 2024), 'timestampDate() gère un datetime français');
bdoDateAssert(Bdo_Date::timestampDate('32/13/2024') === false, 'timestampDate() retourne false si date invalide');
bdoDateAssert(Bdo_Date::timestampDate('14:30') === false, 'timestampDate() refuse une heure seule');
bdoDateAssert(Bdo_Date::timestampDate('abc') === false, 'timestampDate() refuse une chaîne invalide sans warning');

// translateDate (dépend de $_SESSION['ID_LANG'])
unset($_SESSION);
bdoDateAssert(Bdo_Date::translateDate('2024-12-25') === '2024-12-25', 'translateDate() sans session ni warning');
$_SESSION['ID_LANG'] = '_FR';
bdoDateAssert(Bdo_Date::translateDate('2024-12-25') === '25/12/2024', 'translateDate() en français (_FR)');
$_SESSION['ID_LANG'] = 'fr';
bdoDateAssert(Bdo_Date::translateDate('2024-12-25') === '25/12/2024', 'translateDate() en français (fr)');
$_SESSION['ID_LANG'] = '_EN';
bdoDateAssert(Bdo_Date::translateDate('2024-12-25') === '2024-12-25', 'translateDate() dans une autre langue');

// completeDate
bdoDateAssert(Bdo_Date::completeDate('2024-12') === '2024-12-01', 'completeDate() complète AAAA-MM');
bdoDateAssert(Bdo_Date::completeDate('12/2024') === '2024-12-01', 'completeDate() complète MM/AAAA');
bdoDateAssert(Bdo_Date::completeDate('2024-12-00') === '2024-12-01', 'completeDate() remplace le jour 00');
bdoDateAssert(Bdo_Date::completeDate('00/12/2024') === '2024-12-01', 'completeDate() remplace le jour 00 français');
bdoDateAssert(Bdo_Date::completeDate('01/01/1970') === '1970-01-01', 'completeDate() conserve le 01/01/1970 valide');
bdoDateAssert(Bdo_Date::completeDate('32/13/2024') === '32/13/2024', 'completeDate() ne transforme pas une date invalide en 1970-01-01');
bdoDateAssert(Bdo_Date::validateDate(Bdo_Date::completeDate('32/13/2024')) === false, 'validateDate() rejette une date française invalide après completeDate()');
bdoDateAssert(Bdo_Date::validateDate(Bdo_Date::completeDate('31/02/2024')) === false, 'validateDate() rejette le 31/02 après completeDate()');
bdoDateAssert(Bdo_Date::validateDate(Bdo_Date::completeDate('13/2024')) === false, 'validateDate() rejette 13/2024 après completeDate()');

// validateDate
bdoDateAssert(Bdo_Date::validateDate('2024-02-29') === true, 'validateDate() accepte le 29 février 2024');
bdoDateAssert(Bdo_Date::validateDate('2023-02-29') === false, 'validateDate() refuse le 29 février 2023');
bdoDateAssert(Bdo_Date::validateDate('25/12/2024') === false, 'validateDate() refuse un format non SQL');

// frDate (dépend de $_SESSION['ID_LANG'])
unset($_SESSION);
bdoDateAssert(Bdo_Date::frDate('2024-12-25') === '2024-12-25', 'frDate() sans session ni warning');
$_SESSION['ID_LANG'] = '_FR';
bdoDateAssert(Bdo_Date::frDate('2024-12-25') === '25/12/2024', 'frDate() date SQL en français');
bdoDateAssert(Bdo_Date::frDate('2024-12-25 14:30:00') === '25/12/2024 14:30:00', 'frDate() datetime en français');
$_SESSION['ID_LANG'] = '_EN';
bdoDateAssert(Bdo_Date::frDate('2024-12-25 14:30:00', 'date') === '2024-12-25', 'frDate() tronque à la date hors français');

// monthToText / isDateFr
bdoDateAssert(Bdo_Date::monthToText(1) === 'Janvier', 'monthToText() janvier');
bdoDateAssert(Bdo_Date::monthToText(12) === 'Décembre', 'monthToText() décembre');
bdoDateAssert(Bdo_Date::isDateFr('25/12/2024') === 1, 'isDateFr() accepte JJ/MM/AAAA');
bdoDateAssert(Bdo_Date::isDateFr('2024-12-25') === 0, 'isDateFr() refuse la date SQL');
bdoDateAssert(Bdo_Date::isDateFr('32/12/2024') === 0, 'isDateFr() refuse un jour invalide');

// dateParution
bdoDateAssert(Bdo_Date::dateParution('') === "Champ 'date' non-rempli", 'dateParution() sans date');
bdoDateAssert(Bdo_Date::dateParution('', 1) === 'Date introuvable', 'dateParution() sans date, flag 1');
bdoDateAssert(Bdo_Date::dateParution('2020-05-15') === 'Mai 2020', 'dateParution() ancienne date en toutes lettres');
$_SESSION['ID_LANG'] = '_FR';
bdoDateAssert(Bdo_Date::dateParution(date('Y-m-d')) === date('d/m/Y'), 'dateParution() date récente traduite en _FR');
$_SESSION['ID_LANG'] = 'fr';
bdoDateAssert(Bdo_Date::dateParution(date('Y-m-d')) === date('d/m/Y'), 'dateParution() date récente traduite en fr');

// Parité des alias @deprecated de inc/util.inc.php et inc/function.inc.php
$_SESSION['ID_LANG'] = '_FR';
bdoDateAssert(fr_date('2024-12-25') === Bdo_Date::frDate('2024-12-25'), 'alias fr_date()');
bdoDateAssert(zeroFill('7') === Bdo_Date::zeroFill('7'), 'alias zeroFill()');
bdoDateAssert(Verif_Time('7:05') === Bdo_Date::verifTime('7:05'), 'alias Verif_Time()');
bdoDateAssert(explodeDate('25/12/2024') === Bdo_Date::explodeDate('25/12/2024'), 'alias explodeDate()');
bdoDateAssert(Verif_Date('25/12/2024') === Bdo_Date::verifDate('25/12/2024'), 'alias Verif_Date()');
bdoDateAssert(Verif_DateHeure('25/12/2024 14:30') === Bdo_Date::verifDateHeure('25/12/2024 14:30'), 'alias Verif_DateHeure()');
bdoDateAssert(PrepaDate('25/12/2024') === Bdo_Date::prepaDate('25/12/2024'), 'alias PrepaDate()');
bdoDateAssert(PrepaTime('14:30') === Bdo_Date::prepaTime('14:30'), 'alias PrepaTime()');
bdoDateAssert(TimestampDate('25/12/2024') === Bdo_Date::timestampDate('25/12/2024'), 'alias TimestampDate()');
bdoDateAssert(completeDate('2024-12') === Bdo_Date::completeDate('2024-12'), 'alias completeDate()');
bdoDateAssert(validateDate('2024-02-29') === Bdo_Date::validateDate('2024-02-29'), 'alias validateDate()');
bdoDateAssert(month_to_text(3) === Bdo_Date::monthToText(3), 'alias month_to_text()');
bdoDateAssert(is_dateFr('25/12/2024') === Bdo_Date::isDateFr('25/12/2024'), 'alias is_dateFr()');
bdoDateAssert(translate_date('2024-12-25') === Bdo_Date::translateDate('2024-12-25'), 'alias translate_date()');

echo "$checks vérifications, $failures échec(s)\n";
exit($failures ? 1 : 0);
