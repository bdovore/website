<?php

/*
 * Gestion des auteurs favoris pour les actualités
 *
 */

class Auteurfavoris extends Bdo_Controller {

    private const MAX_FAVORITE_AUTHORS = 20;
    private const MAX_SUGGESTIONS = 10;

    private function jsonResponse(array $payload, int $status = 200): void {
        http_response_code($status);
        $this->view->layout = 'json';
        $this->view->addPhtmlFile('auteurfavoris/json', 'BODY');
        $this->view->set_var('json', json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE));
        $this->view->render();
    }

    private function formatAuthors(array $rows): array {
        $auteurs = array();
        foreach ($rows as $row) {
            $id = intval($row->ID_AUTEUR ?? 0);
            if ($id <= 0) {
                continue;
            }
            $auteurs[] = array(
                'id' => $id,
                'pseudo' => (string) ($row->PSEUDO ?? ''),
                'nom' => (string) ($row->NOM ?? ''),
                'prenom' => (string) ($row->PRENOM ?? ''),
            );
        }
        return $auteurs;
    }

    private function handleSave(): void {
        if (!User::minAccesslevel(2)) {
            $this->jsonResponse(array('error' => 'Authentification requise.'), 401);
            return;
        }

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->jsonResponse(array('error' => 'Méthode POST requise.'), 405);
            return;
        }

        if (!adminValidateCsrf('collection', Bdo_Input::post('csrf_token', ''))) {
            $this->jsonResponse(array('error' => 'Session expirée. Rechargez la page.'), 403);
            return;
        }

        $user_id = intval($_SESSION['userConnect']->user_id ?? 0);
        if ($user_id <= 0) {
            $this->jsonResponse(array('error' => 'Authentification requise.'), 401);
            return;
        }

        $rawIds = Bdo_Input::post('author_ids', array());
        if (!is_array($rawIds)) {
            $rawIds = $rawIds === '' ? array() : array($rawIds);
        }

        $this->loadModel('Users_list_aut');
        $count = $this->Users_list_aut->majListAuteur($user_id, $rawIds);
        $auteurs = $this->formatAuthors($this->Users_list_aut->getListForUser($user_id));

        $this->jsonResponse(array(
            'ok' => true,
            'count' => $count,
            'auteurs' => $auteurs,
        ), 200);
    }

    public function Index() {
        if (!User::minAccesslevel(2)) {
            http_response_code(401);
            die('Vous devez vous authentifier pour accéder à cette page.');
        }

        $user_id = intval($_SESSION['userConnect']->user_id ?? 0);
        $this->loadModel('Users_list_aut');

        $saved = false;
        $erreur = '';

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            if (!adminValidateCsrf('collection', Bdo_Input::post('csrf_token', ''))) {
                http_response_code(403);
                $erreur = 'Session expirée. Rechargez la page puis réessayez.';
            } else {
                $listmaj = Bdo_Input::post('txtAuteurId', array());
                $this->Users_list_aut->majListAuteur($user_id, is_array($listmaj) ? $listmaj : array($listmaj));
                $saved = true;
            }
        }

        $a_listauteur = $this->Users_list_aut->getListForUser($user_id);

        $this->view->set_var(array(
            'a_listauteur' => $a_listauteur,
            'saved' => $saved,
            'erreur' => $erreur,
            'max_auteurs' => self::MAX_FAVORITE_AUTHORS,
            'PAGETITLE' => 'Mes auteurs favoris',
        ));
        $this->view->layout = 'iframe';
        $this->view->render();
    }

    public function Liste() {
        if (!User::minAccesslevel(2)) {
            $this->jsonResponse(array('error' => 'Authentification requise.'), 401);
            return;
        }

        $user_id = intval($_SESSION['userConnect']->user_id ?? 0);
        if ($user_id <= 0) {
            $this->jsonResponse(array('error' => 'Authentification requise.'), 401);
            return;
        }

        $this->loadModel('Users_list_aut');
        $this->loadModel('Useralbum');

        $auteurs = $this->formatAuthors($this->Users_list_aut->getListForUser($user_id));
        $selectedIds = array();
        foreach ($auteurs as $auteur) {
            $selectedIds[$auteur['id']] = true;
        }

        $suggestions = array();
        $rawSuggestions = $this->Useralbum->getAuteurFavoris($user_id);
        if (is_array($rawSuggestions)) {
            foreach ($rawSuggestions as $row) {
                $id = intval($row->id_auteur ?? $row->ID_AUTEUR ?? 0);
                $pseudo = trim((string) ($row->pseudo ?? $row->PSEUDO ?? ''));
                if ($id <= 0 || $pseudo === '') {
                    continue;
                }
                if (strpos($pseudo, '<') === 0 || strcasecmp($pseudo, 'Collectif') === 0) {
                    continue;
                }
                if (isset($selectedIds[$id])) {
                    continue;
                }
                $suggestions[] = array(
                    'id' => $id,
                    'pseudo' => $pseudo,
                    'score' => round((float) ($row->score ?? 0), 1),
                );
                if (count($suggestions) >= self::MAX_SUGGESTIONS) {
                    break;
                }
            }
        }

        $this->jsonResponse(array(
            'auteurs' => $auteurs,
            'suggestions' => $suggestions,
            'max' => self::MAX_FAVORITE_AUTHORS,
        ), 200);
    }

    public function Save() {
        $this->handleSave();
    }

    public function majListAuteur() {
        $this->handleSave();
    }

    public function suppAuteur() {
        $this->jsonResponse(array('error' => 'Utilisez /Auteurfavoris/save en POST.'), 405);
    }

}

?>
