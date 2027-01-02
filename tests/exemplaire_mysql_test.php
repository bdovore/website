<?php
// Utiliser une base locale BDovore migrée, avec le catalogue. Écriture dans une table temporaire uniquement.
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
class User { public static function minAccesslevel($level) {return $level === 2 && !empty($_SESSION["userConnect"]->user_id);} }
define('BDO_TD_WIDTH', 100);
define('BDO_DB_SID', getenv('BDO_TEST_DATABASE') ?: 'bdovore_db');
define('BDO_CACHE_ENABLED', false);
define('DEBUG', false);
define('BDO_DIR', dirname(__DIR__).'/');
define('DS', DIRECTORY_SEPARATOR);
$db = new mysqli('localhost', getenv('ADMIN_TEST_USER') ?: 'root', getenv('ADMIN_TEST_PASSWORD') ?: 'root',
    BDO_DB_SID, 3306, getenv('ADMIN_TEST_SOCKET') ?: ini_get('mysqli.default_socket'));
$db->set_charset('utf8');
require BDO_DIR.'inc/mysql.inc.php';
require BDO_DIR.'inc/account_security.php';
foreach (['Cfg','Input','Date','Security','Db/Schema','Db/Line','Db/Select'] as $name) {
    require_once BDO_DIR."library/Bdo/$name.php";
}
require_once BDO_DIR.'inc/util.inc.php';
require BDO_DIR.'mvc/models/Useralbum.php';
require BDO_DIR.'mvc/controllers/Macollection.php';
require BDO_DIR.'mvc/controllers/Export.php';
require BDO_DIR.'mvc/controllers/Albumcomment.php';
require BDO_DIR.'mvc/models/Comment.php';
require BDO_DIR.'mvc/models/Notetome.php';
require BDO_DIR.'mvc/controllers/Getjson.php';
require BDO_DIR.'mvc/models/Edition.php';
require BDO_DIR.'mvc/models/Users_exclusions.php';
class Bdo_Cache { public function load() { return false; } public function save($data) {} }
class Bdo_Controller {
    public $view, $Comment, $Notetome, $Useralbum, $User, $Edition, $Users_exclusions, $json, $layout;
    public function loadModel($name) {
        $this->$name = $name !== 'User' ? new $name() : new class {
            public static $date = '2026-12-01 10:00:00';
            public $LAST_UPDATE;
            public function __construct() { $this->LAST_UPDATE = self::$date; }
            public function set_dataPaste($data) { self::$date = $data['LAST_UPDATE'] ?? self::$date; }
            public function load() {}
            public function update() {}
        };
    }
    public function set_var($key, $value) { $this->$key = $value; }
    public function render() {}
}
function checkCopy($ok, $message) {
    if (!$ok) throw new RuntimeException($message);
}
$_SESSION = ['ID_LANG'=>'_FR','userConnect'=>(object)['user_id'=>1]];
Bdo_Cfg::setVar('user', new class {
    public function minAccesslevel($level) { return !empty($_SESSION['userConnect']->user_id); }
});
Bdo_Cfg::setVar('connexion', $db);
Bdo_Cfg::setVar('schema', new Bdo_Db_Schema());
// Ces tables masquent les tables permanentes pendant cette connexion uniquement.
function tableDefinition($db, $table) {
    $ddl = $db->query("SHOW CREATE TABLE $table")->fetch_row()[1];
    return strstr($ddl, '(');
}
$db->query("CREATE TEMPORARY TABLE users_album " . tableDefinition($db, 'users_album'));
$db->query("CREATE TEMPORARY TABLE users_comment " . tableDefinition($db, 'users_comment'));
$db->query("CREATE TEMPORARY TABLE note_tome " . tableDefinition($db, 'note_tome'));
$id = $db->query('SELECT e.id_edition FROM bd_edition e JOIN bd_tome t USING(id_tome)
    JOIN bd_serie s ON s.id_serie=t.id_serie JOIN bd_genre g ON g.id_genre=s.id_genre LIMIT 1')->fetch_row()[0];
function saveCopy($values, $valid = true) {
    global $id;
    $_GET = ['id_edition'=>$id,'api_version'=>'2'];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = $values + ['csrf_token'=>adminCsrfToken('collection')];
    $c = new Macollection();
    $c->view = $c;
    $c->majCollection();
    $result = json_decode($c->json, true);
    checkCopy(($result['error'] === '') === $valid, $c->json);
}
function copyRow() {
    $album = new Useralbum();
    checkCopy(!str_contains($album->select(), 'ua.etagere'), 'Projection publique');
    $album->setWithCopyDetails();
    return $album->load('c', 'WHERE ua.user_id=1')->a_dataQuery[0];
}
saveCopy(['flg_achat'=>'O','comment'=>'Mémo']);
saveCopy(['flg_achat'=>'N']);
checkCopy(copyRow()->comment === 'Mémo', 'Conversion du futur achat');
saveCopy(['etagere'=>"  Étagère & B+3  ", 'vendeur'=>"L'ami", 'flg_a_vendre'=>'O', 'etat'=>'4',
    'flg_tirage_limite'=>'O', 'num_exemplaire'=>'042', 'nb_tirage'=>'500','date_achat'=>'2025-06-12']);
saveCopy(['flg_lu'=>'O']);
foreach ([['etat'=>'7'],['nb_tirage'=>'0'],['nb_tirage'=>'2.1'],['flg_a_vendre'=>'Y'],['vendeur'=>[]],
    ['etagere'=>str_repeat('é',101)]] as $bad) saveCopy($bad + ['num_exemplaire'=>'NON'], false);
$row = copyRow();
checkCopy($row->ETAGERE === 'Étagère & B+3' && $row->VENDEUR === "L'ami" &&
    $row->NUM_EXEMPLAIRE === '042' && $row->NB_TIRAGE == 500 && $row->ETAT == 4 &&
    $row->FLG_LU === 'O' && $row->FLG_A_VENDRE === 'O' && $row->FLG_TIRAGE_LIMITE === 'O' &&
    str_starts_with($row->DATE_ACHAT,'2025-06-12'), 'Sauvegarde partielle');
function mesAlbums(array $params) {
    $_COOKIE['view_mode'] = 'table';
    $_GET = $params + ['length' => 12];
    $controller = new Macollection();
    $controller->view = new class {
        public $data = [];
        public function set_var($key, $value = null) {
            $this->data = (is_array($key) ? $key : [$key => $value]) + $this->data;
        }
        public function render() {}
    };
    $controller->mesEtageres();
    return (object)$controller->view->data;
}
foreach (range(20, 26) as $column) {
    $list = mesAlbums(['sort'=>(string)$column]);
    $copy = current($list->dbs_tome->a_dataQuery);
    checkCopy($list->sort === $column && $copy->NUM_EXEMPLAIRE === '042' && $copy->VENDEUR === "L'ami", "Colonne $column");
}
$options = mesAlbums([])->optionsExemplaire;
$filters = ['etat'=>'4', 'flg_tirage_limite'=>'O', 'flg_a_vendre'=>'O'];
foreach (['etagere'=>'Étagère & B+3', 'vendeur'=>"L'ami", 'num_exemplaire'=>'042', 'nb_tirage'=>'500'] as $field => $value) {
    $filters[$field] = array_search($value, $options[$field], true);
    checkCopy($filters[$field] !== false, "Option $field");
}
foreach (['table', 'grid'] as $mode) {
    $list = mesAlbums(['view'=>$mode] + $filters);
    checkCopy($list->nbr == 1 && count($list->dbs_tome->a_dataQuery) === 1 && count($list->filtresExemplaire) === 7, "Filtres $mode");
    checkCopy(mesAlbums(['view'=>$mode, 'cb_lu'=>'O'] + $filters)->nbr == 0, 'Cumul avec les filtres existants');
}
checkCopy(mesAlbums(['etat'=>'absent'])->nbr == 0, 'État renseigné');
checkCopy(mesAlbums(['etat'=>['4'], 'vendeur'=>'inconnu'])->filtresExemplaire === [], 'Filtres invalides');
$db->query("UPDATE users_album SET flg_num='O' WHERE user_id=1");
checkCopy(mesAlbums(['etagere'=>'absent'])->nbr == 0 && mesAlbums(['flg_a_vendre'=>'O'])->nbr == 0, 'Numérique');
checkCopy(mesAlbums(['vendeur'=>$filters['vendeur']])->nbr == 1, 'Vendeur numérique');
$db->query("UPDATE users_album SET flg_num='N' WHERE user_id=1");
$export = new ReflectionMethod(Export::class, 'getRowsFromData');
checkCopy($export->invoke(new Export(), [21,22,26], [$row], 0)[0] === ['Étagère & B+3','Très bon état','042'], 'Export');
foreach ([0, 1] as $mode) {
    $_GET = ['data'=>'Useralbum', 'compress'=>0, 'id_edition'=>$id, 'mode'=>$mode, 'user_id'=>1];
    foreach ([1, 2] as $user) {
        $_SESSION['userConnect']->user_id = $user;
        $api = new GetJSON();
        $api->view = $api;
        $api->Index();
        $records = json_decode($api->json, true, 512, JSON_THROW_ON_ERROR)['data'];
        checkCopy($user === 1 ? $records[0]['ETAGERE'] === $row->ETAGERE : $records === [], 'Confidentialité API');
    }
}
$_SESSION['userConnect']->user_id = 1;
saveCopy(['etat'=>'','nb_tirage'=>'','etagere'=>'','flg_a_vendre'=>'N']);
$row = copyRow();
checkCopy($row->ETAT === null && $row->NB_TIRAGE === null && $row->ETAGERE === null &&
    $row->FLG_A_VENDRE === 'N' && $row->NUM_EXEMPLAIRE === '042', 'Effacement explicite');
// Deux collections sur les mêmes éditions, dont une valeur répétée et un futur achat.
$db->query("INSERT INTO users_album (user_id,id_edition,flg_achat,etagere,vendeur) VALUES
    (1, 15000001, 'N', 'Salon', 'Librairie du centre'),
    (1, 15000002, 'N', 'Salon', 'Librairie du centre'),
    (1, 15000003, 'N', '  A2  ', '   '),
    (1, 15000004, 'O', 'Wishlist', 'Futur vendeur'),
    (2, 15000001, 'N', 'Bureau', 'Autre vendeur')");
$list = mesAlbums(['etagere'=>'absent', 'etat'=>'absent', 'user_id'=>2]);
checkCopy($list->nbr == 1 && array_values($list->optionsExemplaire['etagere']) === ['A2', 'Salon', 'Sans étagère'],
    'Sans étagère et options limitées aux albums du membre connecté');
checkCopy(!in_array('Autre vendeur', $list->optionsExemplaire['vendeur'], true), 'Vendeur privé');
function suggestions($user, $field) {
    $_SESSION['userConnect']->user_id = $user;
    $_GET = ['data'=>'SuggestionsExemplaire', 'compress'=>0, 'champ'=>$field, 'user_id'=>$user === 1 ? 2 : 1];
    $api = new GetJSON();
    $api->view = $api;
    $api->Index();
    return json_decode($api->json, true, 512, JSON_THROW_ON_ERROR);
}
checkCopy(suggestions(1, 'etagere') === ['Salon', 'A2'], 'Étagères du premier membre');
checkCopy(suggestions(1, 'vendeur') === ['Librairie du centre', "L'ami"], 'Vendeurs du premier membre');
checkCopy(suggestions(2, 'etagere') === ['Bureau'], 'Étagères du second membre');
checkCopy(suggestions(2, 'vendeur') === ['Autre vendeur'], 'Vendeurs du second membre');
checkCopy(suggestions(1, 'comment') === [] && suggestions(1, ['etagere']) === [], 'Champs non autorisés');
checkCopy(suggestions(0, 'etagere') === [] && suggestions(0, 'vendeur') === [], 'Hors connexion');
$_SESSION['userConnect']->user_id = 3;
// Le tableau et la grille doivent présenter les mêmes exemplaires, sans étagère en dernier.
$otherIds = array_column($db->query("SELECT e.id_edition FROM bd_edition e JOIN bd_tome t USING(id_tome)
    JOIN bd_serie s ON s.id_serie=t.id_serie JOIN bd_genre g ON g.id_genre=s.id_genre
    WHERE e.id_edition <> $id AND e.id_edition < 15000001 LIMIT 3")->fetch_all(MYSQLI_ASSOC), 'id_edition');
$db->query("INSERT INTO users_album (user_id,id_edition,flg_achat,etagere,flg_num) VALUES
    (3, $otherIds[0], 'N', 'A', 'N'), (3, $otherIds[1], 'N', NULL, 'N'),
    (3, $otherIds[2], 'N', '0', 'O'), (3, $id, 'N', 'Étagère', 'N')");
foreach (['ASC', 'DESC'] as $direction) {
    $table = mesAlbums(['sort'=>'20', 'order'=>$direction])->dbs_tome->a_dataQuery;
    $grid = mesAlbums(['view'=>'grid', 'grid_sort'=>'etagere_'.strtolower($direction)])->dbs_tome->a_dataQuery;
    $ids = array_column($table, 'ID_EDITION');
    checkCopy(count($ids) === 4 && $ids === array_column($grid, 'ID_EDITION'), "Tri commun $direction");
    checkCopy(array_slice($ids, 0, 2) === ($direction === 'ASC' ? [$otherIds[0], $id] : [$id, $otherIds[0]]),
        "Étagères renseignées en premier $direction");
}
// Deux exemplaires physiques, un numérique, un futur achat et une autre série.
$sample = $db->query("SELECT t.id_serie, GROUP_CONCAT(e.id_edition) AS editions
    FROM bd_tome t JOIN bd_edition e USING(id_tome)
    GROUP BY t.id_serie HAVING COUNT(*) >= 4 AND t.id_serie > 0 LIMIT 1")->fetch_object();
$serie = (int)$sample->id_serie;
$editions = explode(',', $sample->editions);
$other = (int)$db->query("SELECT e.id_edition FROM bd_tome t JOIN bd_edition e USING(id_tome)
    WHERE t.id_serie <> $serie LIMIT 1")->fetch_row()[0];
$db->query("INSERT INTO users_album (user_id,id_edition,flg_achat,etagere,flg_num) VALUES
    (4, $editions[0], 'N', 'Avant', 'N'), (4, $editions[1], 'N', NULL, 'N'),
    (4, $editions[2], 'N', 'Numérique', 'O'), (4, $editions[3], 'O', 'Futur', 'N'),
    (4, $other, 'N', 'Autre série', 'N'), (5, $editions[0], 'N', 'Privé', 'N')");
$model = new Useralbum();
$summary = $model->rangementSeries(4, [$serie])[$serie];
checkCopy($summary->total == 2 && $summary->ranges == 1, 'Bilan de rangement');
$_SESSION['userConnect']->user_id = 4;
$_SESSION['rangement_csrf'][4] = 'test';
function moveSeries($serie, $shelf, $token = 'test', $method = 'POST') {
    $_SERVER['REQUEST_METHOD'] = $method;
    $_POST = ['user_id'=>'5', 'csrf_token'=>$token, 'id_serie'=>(string)$serie, 'etagere'=>$shelf];
    $controller = new Macollection();
    $controller->view = $controller;
    $controller->rangerSerie();
    return json_decode($controller->json, true, 512, JSON_THROW_ON_ERROR);
}
checkCopy(moveSeries(2147483647, 'A')['error'] !== '', 'Série absente');
checkCopy(moveSeries($serie, 'A', 'test', 'GET')['error'] !== '', 'POST obligatoire');
checkCopy(moveSeries($serie, 'A', 'invalide')['error'] !== '', 'Jeton obligatoire');
foreach (['  ', str_repeat('é', 101), []] as $bad) {
    checkCopy(moveSeries($serie, $bad)['error'] !== '', 'Étagère invalide');
}
$shelf = "L'étagère & B+3";
checkCopy(moveSeries($serie, " $shelf ")['changed'] === 2, 'Rangement en une opération');
checkCopy(moveSeries($serie, $shelf)['changed'] === 0, 'Rangement identique');
checkCopy($model->rangementSeries(4, [$serie])[$serie]->etagere === $shelf, 'Étagère commune');
$rows = $db->query("SELECT id_edition,etagere FROM users_album WHERE user_id=4")->fetch_all(MYSQLI_ASSOC);
$actual = array_column($rows, 'etagere', 'id_edition');
checkCopy($actual[$editions[2]] === 'Numérique' && $actual[$editions[3]] === 'Futur'
    && $actual[$other] === 'Autre série' && suggestions(5, 'etagere') === ['Privé'], 'Isolation du rangement');
// L'app mobile s'authentifie par Bearer, sans session web ni jeton CSRF.
function moveFromApp($serie, $shelf, $authorization, $method = 'POST') {
    $_SESSION['rangement_csrf'] = [];
    $_GET = ['api_version'=>'2'];
    $_SERVER['HTTP_AUTHORIZATION'] = $authorization;
    try {
        return moveSeries($serie, $shelf, null, $method);
    } finally {
        unset($_SERVER['HTTP_AUTHORIZATION']);
        $_GET = [];
    }
}
$_SESSION['userConnect']->user_id = 4;
$bearer = 'Bearer bdo2_' . str_repeat('a', 64);
checkCopy(moveFromApp($serie, 'App', 'Bearer invalide')['error'] !== '', 'Bearer malformé');
checkCopy(moveFromApp($serie, 'App', $bearer, 'GET')['error'] !== '', 'POST obligatoire pour l’app');
checkCopy(moveSeries($serie, 'App', null)['error'] !== '', 'Jeton obligatoire sans Bearer');
$moved = moveFromApp($serie, 'App', $bearer);
checkCopy($moved['error'] === '' && $moved['changed'] === 2, 'Rangement depuis l’app');
checkCopy(!empty($moved['timestamp']) && !empty($moved['previous_timestamp']), 'Dates de synchronisation');
// Contrat de l'app : sans ces dates, elle efface son état de synchronisation.
$same = moveFromApp($serie, 'App', $bearer);
checkCopy($same === ['changed'=>0, 'error'=>'', 'timestamp'=>$moved['timestamp'],
    'previous_timestamp'=>$moved['timestamp']], 'Rangement identique depuis l’app : date courante inchangée');
$_SESSION['rangement_csrf'][4] = 'test';
checkCopy(!isset(moveSeries($serie, 'Site')['timestamp']), 'Réponse du site inchangée');
echo "Exemplaire OK\n";

// Les avis publics portent sur le tome et ne modifient jamais le mémo privé.
function saveReview($tome, $user, $score, $text) {
    $_SESSION['userConnect']->user_id = $user;
    $_GET = [];
    $_POST = ['id_tome'=>$tome, 'user_id'=>123, 'note'=>$score, 'comment'=>$text];
    $controller = new AlbumComment();
    $controller->view = $controller;
    $controller->writeComment();
    checkCopy($controller->json === '[]', 'Enregistrement avis : ' . $controller->json);
}
$tome = (int)$row->ID_TOME;
saveReview($tome, 1, 0, 'Un premier avis');
saveReview($tome, 2, 8, '');
saveReview($tome, 1, 9, "L’avis modifié & sa suite");
$stats = $db->query("SELECT * FROM note_tome WHERE ID_TOME=$tome")->fetch_object();
checkCopy($stats->MOYENNE_NOTE_TOME == 8.5 && $stats->NB_NOTE_TOME == 2, 'Deux membres, deux notes');
saveReview($tome, 1, 0, 'Texte sans note');
$stats = $db->query("SELECT * FROM note_tome WHERE ID_TOME=$tome")->fetch_object();
checkCopy($stats->MOYENNE_NOTE_TOME == 8 && $stats->NB_NOTE_TOME == 1, 'Retrait de la note');
checkCopy(copyRow()->comment === 'Mémo', 'Séparation du mémo et de l’avis');
echo "Avis OK\n";
