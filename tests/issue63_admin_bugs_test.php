<?php

if (PHP_SAPI !== 'cli') exit;

$root = dirname(__DIR__);
$checks = 0;
$failures = 0;

function issue63Assert($condition, $message)
{
    global $checks, $failures;
    $checks++;
    if (!$condition) {
        $failures++;
        fwrite(STDERR, "ECHEC: $message\n");
    }
}

if (!defined('BDO_URL')) define('BDO_URL', '/');
if (!defined('BDO_URL_COUV')) define('BDO_URL_COUV', '/images/couv/');
if (!defined('BDO_DIR_COUV')) define('BDO_DIR_COUV', sys_get_temp_dir() . '/');
if (!defined('BDO_PROTOCOL')) define('BDO_PROTOCOL', 'http');

function GetOptionValue($options, $selected)
{
    return 'opt:' . $selected;
}

function echapper($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function is_url_valid($url)
{
    return false;
}

require_once $root . '/mvc/models/AdminEditionService.php';
require_once $root . '/mvc/models/AdminSerieService.php';
require_once $root . '/mvc/models/AdminAuteurService.php';

class Issue63FakeEdition
{
    public $ID_EDITION = 10;
    public $ID_EDITION_DEFAULT = 10;
    public $ID_TOME = 42;
    public $TITRE_TOME = 'Album Test';
    public $ID_EDITEUR = 1;
    public $NOM_EDITEUR = 'Editeur';
    public $ID_COLLECTION = 2;
    public $NOM_COLLECTION = 'Collection';
    public $DATE_PARUTION_EDITION = '2026-04-15';
    public $FLAG_DTE_PARUTION = 0;
    public $FLAG_SANS_ISBN_EAN = 0;
    public $FLAG_EAN_ISBN_IDENTIQUE = 0;
    public $COMMENT_EDITION = 'Commentaire';
    public $FLG_TT = 'O';
    public $EAN_EDITION = '9782000000026';
    public $ISBN_EDITION = '2000000029';
    public $IMG_COUV = '';
    public $PROP_STATUS = 1;
    public $ID_USER = 0;
    public $EXPLICIT = 0;
    public $FLG_EXPLICIT = 0;
    public $a_dataQuery = array();

    public function set_dataPaste($data) {}
    public function load($mode = '', $where = '') { return $this; }
    public function nbUsers($id) { return 0; }
}

class Issue63FakeTome
{
    public $ID_TOME = 42;
    public $TITRE_TOME = 'Album Test';
    public $ID_SERIE = 7;
    public $NOM_SERIE = 'Serie Test';
    public $TRI = 'Ser';
    public $ID_GENRE = 3;
    public $NOM_GENRE = 'Genre';
    public $FLG_FINI = 1;
    public $NB_TOME = 1;
    public $HISTOIRE_SERIE = '';
    public $NUM_TOME = 1;
    public $PRIX_BDNET = 15.0;
    public $ID_SCENAR = 5;
    public $scpseudo = 'Scen';
    public $ID_SCENAR_ALT = 0;
    public $scapseudo = '';
    public $ID_DESSIN = 5;
    public $depseudo = 'Dess';
    public $ID_DESSIN_ALT = 0;
    public $deapseudo = '';
    public $ID_COLOR = 0;
    public $copseudo = '';
    public $ID_COLOR_ALT = 0;
    public $coapseudo = '';
    public $ID_EDITEUR = 1;
    public $NOM_EDITEUR = 'Editeur';
    public $ID_COLLECTION = 2;
    public $NOM_COLLECTION = 'Collection';
    public $HISTOIRE_TOME = '';
    public $ID_EDITION = 10;
    public $FLG_INT_TOME = 'N';
    public $FLG_TYPE_TOME = 0;
    public $NBR_USER_ID_TOME = null;
    public $NB_NOTE_TOME = null;
    public $a_dataQuery = array();
    public $dbSelect;

    public function __construct()
    {
        $this->dbSelect = (object) array('nbLineResult' => 0);
    }

    public function set_dataPaste($data) {}
    public function load($mode = '', $where = '') { return $this; }
}

class Issue63FakeSerie
{
    public $ID_SERIE = 7;
    public $NOM_SERIE = 'Serie Neuve';
    public $TRI_SERIE = 'Ser';
    public $ID_GENRE = 3;
    public $NOM_GENRE = 'Genre';
    public $NB_NOTE_SERIE = null;
    public $HISTOIRE_SERIE = '';
    public $FLG_FINI_SERIE = 1;
    public $NB_TOME_FINAL = '';
    public $NB_ALBUM = 0;
    public $FLAG_SANS_ISBN_EAN = 0;

    public function set_dataPaste($data) {}
    public function load() {}
    public function getSansIsbnEan($id) { return false; }
    public function isSansIsbnEan($id) { return false; }
}

class Issue63FakeAuteur
{
    public function set_dataPaste($data) {}
    public function load() {}
    public function getNbAlbumForAuteur($id) { return 0; }
    public function getAuteurForSerie($id) { return array(); }
}

class Issue63FakeGroupeSerie
{
    public function getSerieLiee($id) { return array(); }
}

$fakeEdition = new Issue63FakeEdition();
$fakeTome = new Issue63FakeTome();
$editionService = new AdminEditionService($fakeEdition, $fakeTome, new Issue63FakeSerie());

// 1. ISTT checked when FLG_TT === 'O', unchecked when 'N' or null
$fakeEdition->FLG_TT = 'O';
$edData = $editionService->getEditionViewData(10, '');
issue63Assert($edData['vars']['ISTT'] === 'checked', 'ISTT vaut checked quand FLG_TT vaut O');

$fakeEdition->FLG_TT = 'N';
$edData = $editionService->getEditionViewData(10, '');
issue63Assert($edData['vars']['ISTT'] === '', 'ISTT vaut chaine vide quand FLG_TT vaut N');

$fakeEdition->FLG_TT = null;
$edData = $editionService->getEditionViewData(10, '');
issue63Assert($edData['vars']['ISTT'] === '', 'ISTT vaut chaine vide quand FLG_TT vaut null');

// 2. getNewAlbumViewData et getNewAlbumFromSerieViewData initialisent URLFUSIONDELETE et URLSPLIT
$newVars = $editionService->getNewAlbumViewData();
issue63Assert(array_key_exists('URLFUSIONDELETE', $newVars) && $newVars['URLFUSIONDELETE'] !== '', 'getNewAlbumViewData initialise URLFUSIONDELETE');
issue63Assert(array_key_exists('URLSPLIT', $newVars) && $newVars['URLSPLIT'] !== '', 'getNewAlbumViewData initialise URLSPLIT');
issue63Assert(array_key_exists('URLEDITSCENALT', $newVars) && $newVars['URLEDITSCENALT'] !== '', 'getNewAlbumViewData initialise URLEDITSCENALT');

$newFromSerieVars = $editionService->getNewAlbumFromSerieViewData(7);
issue63Assert(array_key_exists('URLFUSIONDELETE', $newFromSerieVars) && $newFromSerieVars['URLFUSIONDELETE'] !== '', 'getNewAlbumFromSerieViewData initialise URLFUSIONDELETE');
issue63Assert(array_key_exists('URLSPLIT', $newFromSerieVars) && $newFromSerieVars['URLSPLIT'] !== '', 'getNewAlbumFromSerieViewData initialise URLSPLIT');

// 3. getAlbumViewData convertit NB_NOTE_TOME / NBR_USER_ID_TOME null en 0
$albumData = $editionService->getAlbumViewData(42);
issue63Assert($albumData['vars']['NBUSERS'] === 0, 'NBUSERS vaut 0 quand NBR_USER_ID_TOME est null');
issue63Assert($albumData['vars']['NBUSERS2'] === 0, 'NBUSERS2 vaut 0 quand NB_NOTE_TOME est null');

// 4. AdminSerieService::getEditSerieViewData traite NB_NOTE_SERIE null comme 0
$fakeSerie = new Issue63FakeSerie();
$serieService = new AdminSerieService($fakeSerie, $fakeTome, new Issue63FakeGroupeSerie(), new Issue63FakeAuteur());

$fakeSerie->NB_NOTE_SERIE = null;
$serieVars = $serieService->getEditSerieViewData(7);
issue63Assert(strpos($serieVars['WARNING_NOTE'], 'Aucun membre') !== false, 'WARNING_NOTE indique aucun membre quand NB_NOTE_SERIE est null');

$fakeSerie->NB_NOTE_SERIE = '0';
$serieVars = $serieService->getEditSerieViewData(7);
issue63Assert(strpos($serieVars['WARNING_NOTE'], 'Aucun membre') !== false, 'WARNING_NOTE indique aucun membre quand NB_NOTE_SERIE est 0');

$fakeSerie->NB_NOTE_SERIE = '3';
$serieVars = $serieService->getEditSerieViewData(7);
issue63Assert(strpos($serieVars['WARNING_NOTE'], 'Des membres') !== false, 'WARNING_NOTE indique des membres quand NB_NOTE_SERIE > 0');

// 5. AdminAuteurService::getEditData retourne null sans erreur quand l'auteur est introuvable
$auteurService = new AdminAuteurService(new Issue63FakeAuteur());
issue63Assert($auteurService->getEditData(999999) === null, 'getEditData retourne null pour un auteur inexistant');

echo $checks . " contrôles, " . $failures . " échec(s).\n";
exit($failures ? 1 : 0);
