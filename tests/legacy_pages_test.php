<?php
/** Anciennes pages en CLI, avec le vrai démarrage non MVC et sans base ni rendu JpGraph. */
if (PHP_SAPI !== 'cli') exit;
$root = dirname(__DIR__);
require_once $root.'/inc/util.inc.php';
require_once $root.'/inc/function.inc.php';

class DB_Sql {
    public function connect() {}
    public function escape($value) { return (string) $value; }
    public function query($sql) {
        global $queries;
        if (strpos($sql, 'SET NAMES') === 0) return;
        $queries[] = $sql;
        // Arrêt avant la lecture des résultats et le dessin du graphique.
        if (stripos(trim($sql), 'SELECT') === 0) exit;
    }
}
function authentification() {}
function minAccessLevel($level) {}
function Db_Escape_String($text) { return $text; }

// Chaque requête est isolée car les pages peuvent appeler exit().
if (isset($argv[1])) {
    define('BDO_DIR', dirname(getcwd()).'/');
    define('BDO_URL', '/');
    define('DS', DIRECTORY_SEPARATOR);
    define('DEBUG', false);
    list($page, $_GET, $_POST) = json_decode($argv[1], true);
    if (!preg_match('~^graphs/[a-zA-Z_]+\.php$~D', $page)) exit(1);
    $_SERVER['REQUEST_URI'] = '/'.$page;
    session_save_path(getcwd());
    session_start();
    $_SESSION = array('userConnect' => (object) array('user_id' => 17));
    session_write_close();
    $libre = 'origine';
    $queries = array();
    ob_start();
    register_shutdown_function(function () {
        global $queries, $libre;
        ob_end_clean();
        echo json_encode(array(http_response_code() ?: 200, $queries, $libre, $_SESSION['userConnect']->user_id ?? null));
    });
    require $root.'/inc/conf.inc.php';
    require $root.'/accesByExtension/'.$page;
    exit;
}

$checks = 0;
function checkPage($page, $get, $post, $status, $patterns = array()) {
    global $checks, $tmp;
    $command = array(PHP_BINARY, __FILE__, json_encode(array($page, $get, $post)));
    $process = proc_open($command, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, $tmp.'/public');
    $result = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0 || $errors !== '') throw new RuntimeException("$page $errors");
    list($code, $queries, $libre, $user) = json_decode($result, true, 512, JSON_THROW_ON_ERROR);
    if ($status !== $code || count($patterns) !== count($queries) || $libre !== 'origine' || $user !== 17) {
        throw new RuntimeException("$page : réponse inattendue $result");
    }
    foreach ($patterns as $i => $pattern) {
        if (!preg_match($pattern, $queries[$i])) throw new RuntimeException("$page : requête inattendue $result");
    }
    $checks++;
}

// Seuls les services externes et les inclusions inutiles à ces parcours sont neutralisés.
$tmp = sys_get_temp_dir().'/bdo-pages-'.bin2hex(random_bytes(8));
mkdir($tmp, 0700);
try {
    mkdir($tmp.'/public');
    $graph = 'vendor/jpgraph/jpgraph/lib/jpgraph/src/';
    foreach (array('config/constante.php', 'config/parabd.php', 'config/mobile.php', 'config/social.php',
        'vendor/autoload.php', 'inc/util.inc.php', 'inc/function.inc.php', 'inc/mysql.inc.php',
        'inc/function.cle.inc.php', 'inc/function_design.inc.php', 'inc/db_mysql.php', 'inc/auth.inc.php',
        'inc/user.inc.php', 'inc/query.inc.php', 'inc/function.amazon.inc.php', $graph.'jpgraph.php', $graph.'jpgraph_bar.php') as $file) {
        $path = $tmp.'/'.$file;
        if (!is_dir(dirname($path))) mkdir(dirname($path), 0700, true);
        touch($path);
    }

    $foreign = array('_SESSION' => array('userConnect' => 'autre'), 'libre' => 'autre');
    foreach (array('series','achats_mois','achats_annee') as $graph) {
        $page = "graphs/rep_$graph.php";
        checkPage($page, $foreign, array(), 200, array('/user_id\s*=\s*17\b/i'));
        checkPage($page, array(), $foreign, 200, array('/user_id\s*=\s*17\b/i'));
        checkPage($page, array('user' => (string) encodeUserId(42)), array(), 200, array('/user_id\s*=\s*42\b/i'));
        checkPage($page, array('user' => (string) (encodeUserId(42) + 1)), array(), 400);
    }
    echo "$checks contrôles des pages historiques réussis.\n";
} finally {
    $files = new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS);
    foreach (new RecursiveIteratorIterator($files, RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($tmp);
}
