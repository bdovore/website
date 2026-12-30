<?php
require_once dirname(__DIR__) . '/inc/util.inc.php';
define('BDO_URL', '/');
$_SESSION['ID_LANG'] = '_FR';

function renderReviews($id, $mine, $others) {
    $view = (object) [
        'tome' => (object)['ID_TOME' => 42],
        'reviewerId' => $id,
        'myReview' => $mine,
        'reviews' => $others,
    ];
    ob_start();
    include dirname(__DIR__) . '/mvc/views/views_controllers/album/avis.phtml';
    return ob_get_clean();
}

function checkReview($ok, $message) {
    if (!$ok) throw new RuntimeException($message);
}

$other = (object)['user_id'=>3369, 'username'=>'Camille', 'NOTE'=>7, 'COMMENT'=>'Avis de Camille'];
$mine = (object)['user_id'=>2160, 'NOTE'=>9, 'COMMENT'=>"Mon texte<br>Suite & fin </textarea>"];
$html = renderReviews(2160, $mine, [$other]);
checkReview(strpos($html, 'Mon texte') < strpos($html, 'Avis de Camille'), 'Ordre des avis');
checkReview(str_contains($html, '<span>Modifier</span>') &&
    str_contains($html, 'id="review-editor" method="post" hidden'), 'Lecture par défaut');
checkReview(str_contains($html, "Mon texte\nSuite &amp; fin &lt;/textarea&gt;"), 'Texte et retours à la ligne');
checkReview(substr_count($html, 'id="social-2160-42"') === 1, 'Réactions de mon avis');

$mine->COMMENT = null;
$html = renderReviews(2160, $mine, []);
checkReview(str_contains($html, 'data-note="9"') && str_contains($html, '<span>Modifier</span>'), 'Note seule');
$html = renderReviews(2160, null, []);
checkReview(str_contains($html, 'Donner mon avis') && str_contains($html, 'Aucun avis publié'), 'Premier avis');
$html = renderReviews(false, null, [$other]);
checkReview(!str_contains($html, 'review-editor') && str_contains($html, 'Avis de Camille'), 'Visiteur');
echo "Affichage des avis OK\n";
