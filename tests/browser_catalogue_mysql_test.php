<?php
// Integration against the same MyISAM full-text parser as the legacy catalogue.
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(getenv('ADMIN_TEST_HOST') ?: 'localhost', getenv('ADMIN_TEST_USER') ?: 'root',
    getenv('ADMIN_TEST_PASSWORD') === false ? 'root' : getenv('ADMIN_TEST_PASSWORD'), '',
    (int)(getenv('ADMIN_TEST_PORT') ?: 3306), getenv('ADMIN_TEST_SOCKET') ?: ini_get('mysqli.default_socket'));
$database = 'admin_test_catalogue_' . getmypid();
$created = false;
$checks = 0;
function catalogueAssert($condition, $message) {
    global $checks;
    $checks++;
    if (!$condition) throw new RuntimeException($message);
}
class Bdo_Cfg {
    public static function getVar($name) { global $db; return $name === 'connexion' ? $db : false; }
}
class User { public static function minAccesslevel($level) { return false; } }
require_once dirname(__DIR__) . '/mvc/models/BrowserCatalogue.php';

try {
    // CREATE refuses an existing database; only this disposable database is removed.
    $db->query("CREATE DATABASE `$database` CHARACTER SET utf8 COLLATE utf8_unicode_ci");
    $created = true;
    $db->select_db($database);
    $db->set_charset('utf8');
    $db->query('CREATE TABLE bd_serie (ID_SERIE INT PRIMARY KEY, NOM VARCHAR(150), ID_GENRE INT,
        KEY (NOM), FULLTEXT (NOM)) ENGINE=MyISAM');
    $db->query('CREATE TABLE bd_tome (ID_TOME INT PRIMARY KEY, TITRE VARCHAR(255), ID_SERIE INT,
        NUM_TOME INT, ID_EDITION INT, KEY (TITRE), FULLTEXT (TITRE)) ENGINE=MyISAM');
    $db->query('CREATE TABLE bd_genre (ID_GENRE INT PRIMARY KEY, LIBELLE VARCHAR(100)) ENGINE=MyISAM');
    $db->query('CREATE TABLE bd_edition (ID_EDITION INT PRIMARY KEY, IMG_COUV VARCHAR(255),
        FLG_EXPLICIT TINYINT) ENGINE=MyISAM');
    $db->query('CREATE TABLE bd_edition_stat (ID_EDITION INT PRIMARY KEY, ID_SERIE INT,
        NBR_USER_ID_SERIE INT, NBR_USER_ID_TOME INT) ENGINE=MyISAM');
    $db->query("INSERT INTO bd_genre VALUES (1,'Humour &amp; aventures'), (2,'Comics')");
    $series = [1=>'Les 4 as', 2=>"Les 4 as (L'intégrale)", 3=>'Astérix (En coréen)',
        4=>'Les 14 astres', 5=>'Les X-Men', 6=>'Le chat', 7=>'Blake et Mortimer',
        8=>'École &amp; aventures', 9=>'Test &lt;script&gt;alert(1)&lt;/script&gt;'];
    $albums = [1=>"Les 4 as et l'aéroglisseur", 2=>'Les 4 as et le dragon',
        3=>'&#44264;&#51313;&#51032; &#50500;&#49828; / Asteriks', 4=>'Les 14 astres',
        5=>'Les X-Men', 6=>'Le chat', 7=>'Blake et Mortimer',
        8=>'École &amp; aventures', 9=>'Test &lt;script&gt;alert(1)&lt;/script&gt;'];
    foreach ($series as $id => $title) {
        $stmt = $db->prepare('INSERT INTO bd_serie VALUES (?, ?, ?)');
        $stmt->execute([$id, $title, $id === 5 ? 2 : 1]);
        $stmt = $db->prepare('INSERT INTO bd_tome VALUES (?, ?, ?, 1, ?)');
        $stmt->execute([$id, $albums[$id], $id, $id]);
        $db->query("INSERT INTO bd_edition VALUES ($id, 'cover.jpg', 0)");
        $db->query("INSERT INTO bd_edition_stat VALUES ($id, $id, 10, 10)");
    }
    $catalogue = new BrowserCatalogue();
    foreach (['ser', 'alb'] as $type) {
        $page = $catalogue->page($type, '4 as', [], '', 0, 0, 0, 8);
        $ids = array_map('intval', array_column($page['rows'], 'id'));
        sort($ids);
        catalogueAssert($ids === [1, 2, 4], "BD Browser : recherche littérale %4 as% ($type)");
        catalogueAssert(!$page['more'], "BD Browser : pas de faux résultats supplémentaires ($type)");
        $hits = $catalogue->autocompleteTitles($type, '4 as', '4 as%');
        $ids = array_map('intval', array_column($hits, $type === 'ser' ? 'ID_SERIE' : 'ID_TOME'));
        sort($ids);
        catalogueAssert($ids === [1, 2, 4], "Autocomplétion : recherche littérale %4 as% ($type)");
    }
    $page = $catalogue->searchSeriesPage('4 as', [], 0, 2);
    catalogueAssert(count($page['rows']) === 2 && $page['more'], 'App : première page de séries');
    $next = $catalogue->searchSeriesPage('4 as', [], 2, 2);
    catalogueAssert(count($next['rows']) === 1 && !$next['more'] &&
        !in_array($next['rows'][0]['id'], array_column($page['rows'], 'id')), 'App : deuxième page sans doublon');
    catalogueAssert(!$catalogue->searchSeriesPage('4 as', [2], 0, 8)['rows'], 'App : filtre de genre conservé');
    catalogueAssert(count($catalogue->page('ser', '4 as', [1], '', 0, 0, 0, 8)['rows']) === 3,
        'BD Browser : recherche filtrée conserve les correspondances du genre');
    catalogueAssert(!$catalogue->page('ser', '4 as', [2], '', 0, 0, 0, 8)['rows'],
        'BD Browser : recherche filtrée exclut les séries hors genre');
    catalogueAssert(!$catalogue->page('alb', '4 as', [2], '', 0, 0, 0, 8)['rows'],
        'BD Browser : recherche albums filtrée exclut les albums hors genre');
    catalogueAssert(count($catalogue->suggestions('ser', 'Blak', 8, [1])) >= 1,
        'BD Browser : suggestions proches respectent le genre actif');
    catalogueAssert(!$catalogue->suggestions('ser', 'Blak', 8, [2]),
        'BD Browser : suggestions proches excluent les titres hors genre');
    catalogueAssert(count($catalogue->page('ser', 'x-men', [], '', 0, 0, 0, 8)['rows']) === 1,
        'Autre expression courte : X-Men après l’article');
    catalogueAssert(!$catalogue->page('ser', 'x men', [], '', 0, 0, 0, 8)['rows'],
        'La chaîne est recherchée avec ses séparateurs littéraux');
    catalogueAssert(count($catalogue->autocompleteTitles('ser', 'cha', 'cha%')) === 1,
        'Trois caractères : autocomplétion habituelle par préfixe de mot');
    $db->query("INSERT INTO bd_serie VALUES (10,'Les 4 %_!',1)");
    $page = $catalogue->page('ser', '4 %_!', [], '', 0, 0, 0, 8);
    catalogueAssert(array_map('intval', array_column($page['rows'], 'id')) === [10],
        'Le LIKE contenant échappe les jokers et le caractère d’échappement');
    catalogueAssert(count($catalogue->page('ser', 'le chat', [], '', 0, 0, 0, 8)['rows']) === 1,
        'Recherche habituelle avec article conservée');
    catalogueAssert(count($catalogue->autocompleteTitles('ser', 'Mortimer', 'Mortimer%')) === 1,
        'Recherche habituelle à l’intérieur du titre conservée');
    catalogueAssert(!$catalogue->page('alb', '%_!', [], '', 0, 0, 0, 8)['rows'],
        'Les jokers SQL saisis restent littéraux');
    $page = $catalogue->page('alb', 'Asteriks', [], '', 0, 0, 0, 8);
    catalogueAssert($page['rows'][0]['label'] === '골족의 아스 / Asteriks',
        'Les entités numériques coréennes deviennent du texte Unicode');
    $page = $catalogue->page('alb', 'École', [], '', 0, 0, 0, 8);
    catalogueAssert($page['rows'][0]['label'] === 'École & aventures' &&
        $page['rows'][0]['subtitle'] === 'École & aventures', 'Titres et sous-titres décodés');
    $page = $catalogue->searchSeriesPage('4 as', [], 0, 8);
    catalogueAssert($page['rows'][0]['subtitle'] === 'Humour & aventures', 'Genre décodé');

    // Render the actual browser template: decoding must not turn a title into HTML.
    define('BDO_URL', 'http://localhost/');
    define('BDO_URL_COUV', 'http://localhost/couv/');
    $view = (object)['groups'=>['alb'=>$catalogue->page('alb', 'Test', [], '', 0, 0, 0, 8)],
        'approximate'=>false, 'canEdit'=>false, 'mobile'=>false, 'type'=>'alb', 'parent'=>''];
    ob_start();
    require dirname(__DIR__) . '/mvc/views/views_controllers/browser/results.phtml';
    $html = ob_get_clean();
    catalogueAssert(str_contains($html, '&lt;script&gt;alert(1)&lt;/script&gt;') &&
        !str_contains($html, '<script>') && !str_contains($html, '&amp;lt;script'),
        'Le navigateur échappe le texte décodé une seule fois');

    // Filtered empty search offers a direct escape hatch to all rayons.
    $view = (object)['groups'=>['ser'=>['rows'=>[], 'more'=>false]], 'approximate'=>false,
        'canEdit'=>false, 'mobile'=>false, 'type'=>'ser', 'parent'=>'', 'query'=>'Astérix',
        'offset'=>0, 'size'=>8, 'activeFilter'=>['rayon'=>'Mangas', 'genreCount'=>0],
        'hasUnfilteredMatches'=>true];
    ob_start();
    require dirname(__DIR__) . '/mvc/views/views_controllers/browser/results.phtml';
    $emptyHtml = ob_get_clean();
    catalogueAssert(str_contains($emptyHtml, 'browser-clear-filters') &&
        str_contains($emptyHtml, 'Rechercher dans tous les rayons') &&
        str_contains($emptyHtml, 'Mangas'),
        'Le rendu vide filtré propose de relancer dans tous les rayons');
    echo "$checks contrôles catalogue MySQL, 0 échec.\n";
} finally {
    if ($created) $db->query("DROP DATABASE `$database`");
}
