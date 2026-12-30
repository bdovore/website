<?php

if (PHP_SAPI !== 'cli') exit;

$root = dirname(__DIR__);
$checks = 0;
$failures = 0;

function issue51Assert($condition, $message)
{
    global $checks, $failures;
    $checks++;
    if (!$condition) {
        $failures++;
        fwrite(STDERR, "ECHEC: $message\n");
    }
}

$deleted = array(
    'accesByExtension/admin/index.php',
    'accesByExtension/admin/mu_rename.php',
    'accesByExtension/admin/mu_couv.php',
    'accesByExtension/listpropal.php',
    'accesByExtension/graphs/rep_genres.php',
    'accesByExtension/graphs/rep_editeurs.php',
    'accesByExtension/graphs/rep_auteurs.php',
    'accesByExtension/graphs/rep_notes.php',
    'public/templates/admin.mu.rename.tpl',
    'public/templates/admin.mu.couv.tpl',
    'public/templates/listpropal.tpl',
    'public/templates/guest_stats.tpl',
    'public/templates/userstat.tpl',
    'public/templates/guest_notes.tpl',
    'accesByExtension/browser.php',
    'accesByExtension/guest.php',
    'accesByExtension/index.php',
    'accesByExtension/listlast.php',
    'accesByExtension/listop.php',
    'accesByExtension/serie.php',
    'accesByExtension/phone/index.php',
    'accesByExtension/forum/index.php',
    'accesByExtension/forum/viewtopic.php',
    'accesByExtension/graphs/rep_cout_annee.php',
    'accesByExtension/graphs/rep_cout_mois.php',
    'accesByExtension/graphs/rep_achats_annee.php',
    'accesByExtension/graphs/rep_achats_mois.php',
    'accesByExtension/graphs/rep_series.php',
    'accesByExtension/graphs/rep_notes_all.php',
    'public/erreur.php'
);
foreach ($deleted as $file) {
    issue51Assert(!file_exists($root . '/' . $file), "$file est supprimé");
}
issue51Assert(!is_dir($root . '/accesByExtension'), 'le répertoire accesByExtension est supprimé');

$htaccess = file_get_contents($root . '/public/.htaccess.sample');
$redirects = array(
    'RewriteRule ^admin/index\.php$ /admin [R=301,L]',
    'RewriteRule ^admin/mu_rename\.php$ /admin/murenameserie [R=301,L]',
    'RewriteRule ^admin/mu_couv\.php$ /admin/mucouvserie [R=301,L]',
    'RewriteRule ^listpropal\.php$ /proposition/listpropal [R=301,L]',
    'RewriteRule ^graphs/rep_(genres|editeurs|auteurs|notes)\.php$ /macollection/statistiques [R=301,L]',
    'RewriteRule ^graphs/rep_cout_(annee|mois)\.php$ /macollection/addition [R=301,L]',
    'RewriteRule ^browser\.php$ /browser [R=301,L]',
    'RewriteRule ^guest\.php$ /guest [R=301,L]',
    'RewriteRule ^listlast\.php$ /leguide? [R=301,L]',
    'RewriteRule ^listop\.php$ /leguide?origine=1&rb_mode=1&rb_list=album [R=301,L]',
    'RewriteRule ^phone/index\.php$ https://phone.bdovore.com/index.php [R=301,L]',
    'RewriteRule ^forum/index\.php$ https://forum.bdovore.com/index.php [R=301,L]',
    'RewriteRule ^forum/viewtopic\.php$ https://forum.bdovore.com/viewtopic.php [R=301,L]'
);
foreach ($redirects as $rule) {
    issue51Assert(strpos($htaccess, $rule) !== false, "redirection présente dans public/.htaccess.sample: $rule");
}
issue51Assert(strpos($htaccess, 'QSD') === false, 'les query strings sont conservées par les redirections');
issue51Assert(strpos($htaccess, 'ErrorDocument 403 /erreur403.html') !== false, 'ErrorDocument 403 pointe vers la page statique');
issue51Assert(strpos($htaccess, 'ErrorDocument 404 /erreur404.html') !== false, 'ErrorDocument 404 pointe vers la page statique');
issue51Assert(strpos($htaccess, 'erreur.php') === false, 'htaccess.sample ne référence plus erreur.php');
issue51Assert(file_exists($root . '/public/erreur403.html') && file_exists($root . '/public/erreur404.html'), "pages d'erreur statiques présentes");

$conf = file_get_contents($root . '/inc/conf.inc.php');
issue51Assert(strpos($conf, 'BDO_DIR_REDIRECT') === false, 'conf.inc.php ne définit plus BDO_DIR_REDIRECT');
issue51Assert(strpos($conf, 'legacyNormalizeInput($_GET') === false, 'conf.inc.php ne normalise plus les entrées legacy');
$frontController = file_get_contents($root . '/public/index.php');
issue51Assert(strpos($frontController, 'BDO_DIR_REDIRECT') === false, "index.php n'inclut plus le routeur legacy");
issue51Assert(strpos($frontController, 'bootstrap.php') !== false, 'index.php charge toujours le bootstrap MVC');
$seriebd = file_get_contents($root . '/mvc/controllers/Seriebd.php');
issue51Assert(preg_match('/public function Legacy\s*\(/', $seriebd) === 1, 'SerieBD::Legacy porte la redirection serie.php');
issue51Assert(strpos($seriebd, 'serie-bd-') !== false, "SerieBD::Legacy redirige vers l'URL canonique");
$functions = file_get_contents($root . '/inc/function.inc.php');
issue51Assert(strpos($functions, 'guest.php') === false, 'function.inc.php ne lie plus guest.php');

$views = array('mudetail', 'muserie', 'pickup', 'viewuseredition');
foreach ($views as $view) {
    issue51Assert(file_exists($root . "/mvc/views/views_controllers/admin/$view.phtml"), "vue admin/$view présente");
}
foreach (array('mudetail', 'muserie') as $view) {
    $content = file_get_contents($root . "/mvc/views/views_controllers/admin/$view.phtml");
    issue51Assert(strpos($content, 'adminCsrfField()') !== false, "CSRF présent dans $view");
}

$admin = file_get_contents($root . '/mvc/controllers/Admin.php');
foreach (array('Pickup', 'muDetail', 'muSerie', 'viewUserEdition', 'muRenameSerie', 'muCouvSerie') as $method) {
    issue51Assert(preg_match('/public function ' . preg_quote($method, '/') . '\s*\(/', $admin) === 1, "action Admin::$method présente");
}
issue51Assert(strpos($admin, 'admin/mu_detail.php') === false, 'Admin ne lie plus mu_detail.php');
issue51Assert(strpos($admin, 'admin/mu_serie.php') === false, 'Admin ne lie plus mu_serie.php');
issue51Assert(strpos($admin, 'admin/viewUserEdition.php') === false, 'Admin ne lie plus viewUserEdition.php');
issue51Assert(strpos($admin, 'mysqli_connect') === false, 'Admin ne crée plus de connexion mysqli dédiée');
$massUpdateServiceSource = file_get_contents($root . '/mvc/models/AdminMassUpdateService.php');
issue51Assert(strpos($massUpdateServiceSource, "\$oldFile !== 'default.png'") !== false, 'muCouvSerie protège default.png contre la suppression (garde portée par AdminMassUpdateService)');

$editSerie = file_get_contents($root . '/mvc/views/views_controllers/admin/editserie.phtml');
issue51Assert(strpos($editSerie, 'serieIdWarningRow') !== false, 'editserie affiche un indice visuel si txtSerieId change');
issue51Assert(preg_match('/<!--\s*<a href="<\?php echo \$view->URLMASSDETAIL; \?>">.*URLMASSUPDATE.*-->/s', $editSerie) === 1, 'editserie laisse les liens massUpdate commentés');

$muRenameView = file_get_contents($root . '/mvc/views/views_controllers/admin/murenameserie.phtml');
issue51Assert(strpos($muRenameView, 'echapper($view->SERIE)') !== false, 'murenameserie échappe le nom de série');
issue51Assert(strpos($muRenameView, 'echapper($tome->TITRE_TOME') !== false, 'murenameserie échappe les titres de tomes');

$muCouvView = file_get_contents($root . '/mvc/views/views_controllers/admin/mucouvserie.phtml');
issue51Assert(strpos($muCouvView, 'echapper($view->SERIE)') !== false, 'mucouvserie échappe le nom de série');
issue51Assert(strpos($muCouvView, 'echapper($tome->TITRE_TOME') !== false, 'mucouvserie échappe les titres de tomes');
issue51Assert(strpos($muCouvView, "\$imagename = ''") !== false, 'mucouvserie initialise imagename');

$scriptJs = file_get_contents($root . '/public/script/script.js');
issue51Assert(strpos($scriptJs, 'bdo-pickup-dialog') !== false && strpos($scriptJs, 'showModal()') !== false, 'la loupe ouvre une modale native dialog');
issue51Assert(strpos($scriptJs, "closedby', 'any'") !== false, 'la modale loupe supporte le light-dismiss');
$editAlbumView = file_get_contents($root . '/mvc/views/views_controllers/admin/editalbum.phtml');
issue51Assert(strpos($editAlbumView, "openPickup('collection'") !== false, 'editalbum dispose de la loupe pour les collections');
$editPropAjoutView = file_get_contents($root . '/mvc/views/views_controllers/adminproposition/editpropositionajout.phtml');
issue51Assert(strpos($editPropAjoutView, "openPickup('collection'") !== false, 'editpropositionajout dispose de la loupe pour les collections');

$addition = file_get_contents($root . '/mvc/views/views_controllers/macollection/addition.phtml');
issue51Assert(strpos($addition, 'chart-cout-annee') !== false && strpos($addition, 'chart-cout-mois') !== false, 'les deux graphiques D3 sont présents');
issue51Assert(strpos($addition, 'rep_cout_annee.php') === false && strpos($addition, 'rep_cout_mois.php') === false, 'Addition ne référence plus JpGraph');
issue51Assert(substr_count($addition, 'groupedVbarchart(') === 2, 'les deux graphiques utilisent le rendu groupé');

$listpropal = file_get_contents($root . '/mvc/views/views_controllers/proposition/listpropal.phtml');
issue51Assert(strpos($listpropal, '"pageLength": 30') !== false, 'listpropal conserve des pages de 30 lignes');
issue51Assert(strpos($listpropal, 'displayStart') !== false && strpos($listpropal, 'orderColumn') !== false, 'listpropal conserve first et cle');

$sourceFiles = array();
foreach (array($root . '/mvc', $root . '/public') as $directory) {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->isFile() && in_array($file->getExtension(), array('php', 'phtml', 'js', 'tpl'), true)) {
            $sourceFiles[] = $file->getPathname();
        }
    }
}
foreach ($sourceFiles as $file) {
    $content = file_get_contents($file);
    issue51Assert(strpos($content, 'newWindow(') === false, 'newWindow absent de ' . str_replace($root . '/', '', $file));
    issue51Assert(strpos($content, 'pickup.php') === false, 'pickup.php absent de ' . str_replace($root . '/', '', $file));
}

class Bdo_Db_Line
{
    public function __construct($table = null, $data = array())
    {
    }
}

$issue51Queries = array();
function Db_Escape_String($value)
{
    return addslashes($value);
}
function Db_query($query)
{
    global $issue51Queries;
    $issue51Queries[] = $query;
    return $query;
}
function Db_fetch_all_obj($result)
{
    return array((object) array('username' => 'lecteur', 'email' => 'lecteur@example.test', 'date_ajout' => '01/01/2026 10:00'));
}
$issue51Objects = array();
function Db_fetch_object($result)
{
    global $issue51Objects;
    if ($issue51Objects) {
        return array_shift($issue51Objects);
    }
    return (object) array('total' => 1);
}

require_once $root . '/mvc/models/Tome.php';
require_once $root . '/mvc/models/Useralbum.php';

$tome = new Tome();
$tome->renameAlbum(7, 'Titre', 12);
$query = end($issue51Queries);
issue51Assert(strpos($query, 'id_tome = 7 AND id_serie = 12') !== false, 'renameAlbum contraint la mutation à la série');
$tome->renameAlbum(7, 'Titre');
$query = end($issue51Queries);
issue51Assert(strpos($query, 'id_serie') === false, 'renameAlbum reste compatible sans série');

$queryCount = count($issue51Queries);
$useralbum = new Useralbum();
$result = $useralbum->getUsersForEdition(42);
issue51Assert(count($issue51Queries) === $queryCount + 2, 'getUsersForEdition utilise deux requêtes MVC');
issue51Assert(strpos($issue51Queries[$queryCount], 'users_album.id_edition = 42') !== false, 'getUsersForEdition filtre les utilisateurs par édition');
issue51Assert(strpos($issue51Queries[$queryCount], 'LIMIT 0, 50') !== false, 'getUsersForEdition limite la liste à 50');
issue51Assert($result['total'] === 1 && count($result['users']) === 1, 'getUsersForEdition retourne total et utilisateurs');

$issue51Objects = array(
    (object) array('note' => 2, 'nbnotes' => 3),
    (object) array('note' => 4, 'nbnotes' => 5)
);
$notes = $useralbum->getStatByNotes(42);
issue51Assert(count($notes) === 10, 'getStatByNotes conserve les dix notes');
issue51Assert($notes[0]['nbnotes'] === 0 && $notes[1]->nbnotes === 3, 'getStatByNotes replace les notes absentes par zéro');
issue51Assert($notes[2]['nbnotes'] === 0 && $notes[3]->nbnotes === 5, 'getStatByNotes conserve le bon alignement des notes');
$useralbum->getAuteurFavoris(42);
$query = end($issue51Queries);
issue51Assert(strpos($query, 'UNION ALL') !== false, 'getAuteurFavoris additionne les scores sans déduplication');

class Issue51FakeResult
{
    private $row;

    public function __construct($row = null)
    {
        $this->row = $row;
    }

    public function fetch_object()
    {
        $row = $this->row;
        $this->row = null;
        return $row;
    }
}

class Issue51FakeStatement
{
    public $sql;
    public $params = array();
    public $affected_rows = 1;
    public $row;

    public function bind_param($types, &...$params)
    {
        $this->params = $params;
    }

    public function execute()
    {
    }

    public function get_result()
    {
        return new Issue51FakeResult($this->row);
    }

    public function close()
    {
    }
}

class Issue51FakeDb
{
    public $statements = array();
    public $rows = array();

    public function prepare($sql)
    {
        $statement = new Issue51FakeStatement();
        $statement->sql = $sql;
        $statement->row = $this->rows ? array_shift($this->rows) : null;
        $this->statements[] = $statement;
        return $statement;
    }
}

require_once $root . '/mvc/models/AdminMassUpdate.php';

$db = new Issue51FakeDb();
$model = new AdminMassUpdate($db);
$counts = $model->updateAssignments(12, array('ID_COLOR_ALT' => 34), array('ID_EDITEUR' => 56));
issue51Assert($counts['tomes'] === 1 && $counts['editions'] === 1, 'updateAssignments retourne les deux compteurs');
issue51Assert(strpos($db->statements[0]->sql, '`ID_COLOR_ALT` = ?') !== false, 'le second coloriste utilise ID_COLOR_ALT');
issue51Assert(strpos($db->statements[0]->sql, 'WHERE ID_SERIE = ?') !== false, 'updateAssignments limite les albums à la série');
issue51Assert($db->statements[0]->params === array(34, 12), 'updateAssignments lie valeur et série pour les albums');
issue51Assert(strpos($db->statements[1]->sql, 'e.`ID_EDITEUR` = ?') !== false, 'updateAssignments modifie bd_edition pour éditeur');
issue51Assert(strpos($db->statements[1]->sql, 't.ID_TOME = e.ID_TOME') !== false, 'updateAssignments joint les éditions aux albums');
issue51Assert($db->statements[1]->params === array(56, 12), 'updateAssignments lie valeur et série pour les éditions');

$statementCount = count($db->statements);
$rejected = false;
try {
    $model->updateAssignments(12, array('ID_SERIE' => 99), array());
} catch (InvalidArgumentException $e) {
    $rejected = true;
}
issue51Assert($rejected && count($db->statements) === $statementCount, 'une colonne inconnue est refusée avant écriture');

$model->updateDetail(12, 7, array(
    'NUM_TOME' => null,
    'TITRE' => 'Titre',
    'FLG_TYPE' => 0,
    'FLG_INT' => 'N',
    'PRIX_BDNET' => null,
    'ISBN' => null,
    'EAN' => null,
    'DTE_PARUTION' => null
));
$detailStatement = $db->statements[$statementCount];
$editionStatement = $db->statements[$statementCount + 1];
issue51Assert(strpos($detailStatement->sql, 'WHERE ID_TOME = ? AND ID_SERIE = ?') !== false, 'updateDetail contraint album et série');
issue51Assert($detailStatement->params[5] === 7 && $detailStatement->params[6] === 12, 'updateDetail lie album et série');
issue51Assert(strpos($editionStatement->sql, 't.ID_EDITION = e.ID_EDITION') !== false, 'updateDetail cible édition par défaut');
issue51Assert($editionStatement->params[3] === 7 && $editionStatement->params[4] === 12, 'updateDetail lie album et série pour édition');

$db->rows[] = (object) array('id' => 7);
issue51Assert($model->exists('auteur', 7), 'exists valide un auteur existant');
issue51Assert(!$model->exists('inconnu', 7), 'exists refuse un type inconnu');

$detailCountBefore = count($db->statements);
$model->getDetailBySerie(12);
$detailQuery = $db->statements[$detailCountBefore]->sql;
issue51Assert(strpos($detailQuery, 'GROUP BY ID_TOME') === false, 'getDetailBySerie évite le scan complet de bd_edition');
issue51Assert(strpos($detailQuery, 'WHERE e2.ID_TOME = t.ID_TOME') !== false, 'getDetailBySerie compte les éditions par tome indexé');

require_once $root . '/inc/util.inc.php';
if (!class_exists('Bdo_Controller', false)) {
    class Bdo_Controller {}
}
require_once $root . '/mvc/controllers/Admin.php';
require_once $root . '/mvc/models/AdminMassUpdateService.php';
issue51Assert(AdminMassUpdateService::normalizeDetailDate('15/03/2020') === '2020-03-15', 'date jj/mm/aaaa valide convertie');
issue51Assert(AdminMassUpdateService::normalizeDetailDate('03/2020') === '2020-03-01', 'date mm/aaaa valide convertie');
issue51Assert(AdminMassUpdateService::normalizeDetailDate('2020-03-15') === '2020-03-15', 'date ISO valide acceptée');
issue51Assert(AdminMassUpdateService::normalizeDetailDate('2020-03') === '2020-03-01', 'date aaaa-mm valide convertie');
issue51Assert(AdminMassUpdateService::normalizeDetailDate('31/02/2020') === false, 'date impossible 31/02/2020 refusée');
issue51Assert(AdminMassUpdateService::normalizeDetailDate('00/00/0000') === false, 'date 00/00/0000 refusée');
issue51Assert(AdminMassUpdateService::normalizeDetailDate('99/99/2020') === false, 'date 99/99/2020 refusée');
issue51Assert(AdminMassUpdateService::normalizeDetailDate('abc') === false, 'date non numérique refusée');

echo $checks . " contrôles, " . $failures . " échec(s).\n";
exit($failures ? 1 : 0);
