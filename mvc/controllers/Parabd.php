<?php

class Parabd extends Bdo_Controller
{
    private function service()
    {
        if (!isset($this->ParabdService)) $this->loadModel('ParabdService');
        return $this->ParabdService;
    }

    private function enabled()
    {
        if (!defined('BDO_PARABD_ENABLED') || !BDO_PARABD_ENABLED) {
            http_response_code(404);
            die('Fonctionnalité Para-BD indisponible.');
        }
        return true;
    }

    private function requireLogin()
    {
        if (!$this->userId()) {
            $this->jsonError('AUTH_REQUIRED', 'Vous devez être authentifié pour effectuer cette action.', array(), 401);
            return false;
        }
        return true;
    }

    private function userId()
    {
        return isset($_SESSION['userConnect']->user_id) ? intval($_SESSION['userConnect']->user_id) : 0;
    }

    private function requireMutation($scope)
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->jsonError('VALIDATION_ERROR', 'Cette opération doit utiliser POST.', array(), 405);
            return false;
        }
        if (!$this->userId()) {
            $this->jsonError('AUTH_REQUIRED', 'Authentification requise.', array(), 401);
            return false;
        }
        $token = isset($_POST['csrf_token']) ? $_POST['csrf_token'] : (isset($_SERVER['HTTP_X_CSRF_TOKEN']) ? $_SERVER['HTTP_X_CSRF_TOKEN'] : '');
        if (!parabdValidateCsrf($scope, $token)) {
            $this->jsonError('CSRF_INVALID', 'Le formulaire a expiré. Rechargez la page.', array(), 403);
            return false;
        }
        return true;
    }

    private function renderJson($payload, $status = 200)
    {
        http_response_code($status);
        $this->view->layout = 'ajax';
        $this->view->addPhtmlFile('parabd/json', 'BODY');
        $this->view->set_var('json', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $this->view->render();
    }

    private function jsonOk($data = array(), $status = 200)
    {
        $this->renderJson(array('ok' => true, 'data' => $data), $status);
    }

    private function jsonError($code, $message, $fields = array(), $status = 400)
    {
        $this->renderJson(array('ok' => false, 'error' => array('code' => $code, 'message' => $message, 'fields' => (object) $fields)), $status);
    }

    private function handle(callable $callback)
    {
        try {
            $this->jsonOk($callback());
        } catch (ParabdException $error) {
            $statuses = array('AUTH_REQUIRED' => 401, 'CSRF_INVALID' => 403, 'NOT_FOUND' => 404, 'DUPLICATE_EXACT' => 409, 'REVISION_CONFLICT' => 409, 'RATE_LIMITED' => 429);
            $this->jsonError($error->errorCode, $error->getMessage(), $error->fields, isset($statuses[$error->errorCode]) ? $statuses[$error->errorCode] : 422);
        } catch (Throwable $error) {
            if (defined('DEBUG') && DEBUG) $this->jsonError('INTERNAL_ERROR', $error->getMessage(), array(), 500);
            else $this->jsonError('INTERNAL_ERROR', 'Une erreur technique est survenue.', array(), 500);
        }
    }

    private function filterRemoveUrl($params, $unsetKeys)
    {
        $p = $params;
        foreach ($unsetKeys as $k) unset($p[$k]);
        unset($p['page']);
        $qs = http_build_query($p, '', '&');
        return BDO_URL . 'parabd' . ($qs !== '' ? '?' . $qs : '');
    }

    private function tabUrl($params, $typeId, $typeLabel)
    {
        $p = $params;
        unset($p['type_id'], $p['type_label'], $p['page']);
        if ($typeId) {
            $p['type_id'] = $typeId;
            $p['type_label'] = $typeLabel;
        }
        $qs = http_build_query($p, '', '&');
        return BDO_URL . 'parabd' . ($qs !== '' ? '?' . $qs : '');
    }

    public function Index()
    {
        if (!$this->enabled()) return;
        $this->view->addCssFile('style/parabd.css?v=20261120b');
        $this->view->addJavascriptFile('script/parabd.js');
        $search = Bdo_Input::get('q', '');

        $filters = array(
            'type_id' => Bdo_Input::getInteger('type_id', 0),
            'author_id' => Bdo_Input::getInteger('author_id', 0),
            'series_id' => Bdo_Input::getInteger('series_id', 0),
            'tome_id' => Bdo_Input::getInteger('tome_id', 0),
            'manufacturer' => trim(Bdo_Input::get('manufacturer', '')),
            'publisher' => trim(Bdo_Input::get('publisher', '')),
        );
        $labels = array(
            'type' => Bdo_Input::get('type_label', ''),
            'author' => Bdo_Input::get('author_label', ''),
            'series' => Bdo_Input::get('series_label', ''),
            'tome' => Bdo_Input::get('tome_label', ''),
        );

        // Legacy single-filter compat (filter_type / filter_id / filter_value)
        $legacyType = strtolower(Bdo_Input::get('filter_type', ''));
        $legacyId = Bdo_Input::getInteger('filter_id', 0);
        $legacyValue = Bdo_Input::get('filter_value', '');
        if ($legacyType !== '') {
            $idMap = array('type' => 'type_id', 'author' => 'author_id', 'series' => 'series_id', 'tome' => 'tome_id');
            if (isset($idMap[$legacyType]) && $legacyId && !$filters[$idMap[$legacyType]]) {
                $filters[$idMap[$legacyType]] = $legacyId;
                if ($labels[$legacyType] === '' && $legacyValue !== '') $labels[$legacyType] = $legacyValue;
            } elseif ($legacyType === 'manufacturer' && $legacyValue !== '' && $filters['manufacturer'] === '') {
                $filters['manufacturer'] = $legacyValue;
            } elseif ($legacyType === 'publisher' && $legacyValue !== '' && $filters['publisher'] === '') {
                $filters['publisher'] = $legacyValue;
            }
        }

        // Preserved params (hidden fields + chip remove URLs)
        $preserved = array();
        if (trim($search) !== '') $preserved['q'] = $search;
        $idDims = array(
            'type' => array('type_id', 'type_label'),
            'author' => array('author_id', 'author_label'),
            'series' => array('series_id', 'series_label'),
            'tome' => array('tome_id', 'tome_label'),
        );
        foreach ($idDims as $dim => $keys) {
            if (!empty($filters[$keys[0]])) {
                $preserved[$keys[0]] = $filters[$keys[0]];
                $preserved[$keys[1]] = $labels[$dim] !== '' ? $labels[$dim] : ('#' . $filters[$keys[0]]);
            }
        }
        foreach (array('manufacturer', 'publisher') as $dim) {
            if ($filters[$dim] !== '') $preserved[$dim] = $filters[$dim];
        }

        // Active filter chips (le type est géré par les onglets, pas par un chip)
        $dimNames = array('type' => 'Type', 'author' => 'Auteur', 'series' => 'Série', 'tome' => 'Album', 'manufacturer' => 'Fabricant', 'publisher' => 'Éditeur');
        $activeFilters = array();
        foreach ($idDims as $dim => $keys) {
            if ($dim === 'type') continue;
            if (!empty($filters[$keys[0]])) {
                $label = $labels[$dim] !== '' ? $labels[$dim] : ('#' . $filters[$keys[0]]);
                $activeFilters[] = array('name' => $dimNames[$dim], 'label' => $label, 'remove_url' => $this->filterRemoveUrl($preserved, $keys));
            }
        }
        foreach (array('manufacturer', 'publisher') as $dim) {
            if ($filters[$dim] !== '') {
                $activeFilters[] = array('name' => $dimNames[$dim], 'label' => $filters[$dim], 'remove_url' => $this->filterRemoveUrl($preserved, array($dim)));
            }
        }

        // Onglets de résultats par type (Tous + types parents)
        $parentTypes = $this->service()->getParentTypes();
        $currentTypeId = intval($filters['type_id']);
        $tabs = array(array('id' => 0, 'label' => 'Tous', 'url' => $this->tabUrl($preserved, 0, ''), 'active' => $currentTypeId === 0));
        foreach ($parentTypes as $type) {
            $tid = intval($type['ID_TYPE']);
            $tabs[] = array('id' => $tid, 'label' => $type['LABEL'], 'url' => $this->tabUrl($preserved, $tid, $type['LABEL']), 'active' => $currentTypeId === $tid);
        }

        $isSearching = (trim($search) !== '' || !empty($activeFilters) || $currentTypeId > 0);
        $perPage = 20;
        $page = Bdo_Input::getInteger('page', 1);
        $total = 0; $maxPage = 1; $items = array();
        if ($isSearching) {
            $total = $this->service()->countCatalogue($search, $filters);
            $maxPage = max(1, (int) ceil($total / $perPage));
            $page = min(max(1, $page), $maxPage);
            $items = $this->service()->getCatalogue($search, $filters, $page, $perPage);
        }
        $paginateBase = $preserved;
        unset($paginateBase['page']);
        $paginateQs = http_build_query($paginateBase, '', '&');
        $paginateUrl = BDO_URL . 'parabd' . ($paginateQs !== '' ? '?' . $paginateQs : '');
        $paginateLink = ($paginateQs !== '' ? '&page=' : '?page=');
        $recentSections = array();
        if (!$isSearching) {
            foreach ($parentTypes as $type) {
                $items = $this->service()->getRecentByType(intval($type['ID_TYPE']), 8);
                if (!$items) continue;
                $recentSections[] = array(
                    'id' => intval($type['ID_TYPE']),
                    'label' => $type['LABEL'],
                    'items' => $items,
                    'filter_url' => $this->tabUrl($preserved, intval($type['ID_TYPE']), $type['LABEL']),
                );
            }
        }
        $userId = $this->userId();
        $canContribute = (bool) $userId;
        $this->view->set_var(array(
            'PAGETITLE' => 'Catalogue Para-BD', 'ROBOTS' => 'noindex,nofollow',
            'items' => $items, 'search' => $search,
            'filters' => $filters, 'preserved_params' => $preserved, 'active_filters' => $activeFilters,
            'tabs' => $tabs,
            'page' => $page, 'per_page' => $perPage, 'total' => $total, 'max_page' => $maxPage,
            'paginate_url' => $paginateUrl, 'paginate_link' => $paginateLink,
            'explicit_allowed' => (bool) Bdo_Cfg::getVar('explicit'),
            'can_admin' => User::minAccesslevel(1),
            'is_searching' => $isSearching,
            'recent_sections' => $recentSections,
            'can_contribute' => $canContribute,
            'csrf_token' => $canContribute ? parabdCsrfToken('parabd-write') : ''
        ));
        $this->view->render();
    }

    public function Fiche()
    {
        if (!$this->enabled()) return;
        if (Bdo_Input::get('mini') === '1') {
            $this->renderMiniFiche();
            return;
        }
        $this->view->addCssFile('style/parabd.css?v=20260831d');
        $this->view->addJavascriptFile('script/parabd.js');
        $item = $this->service()->getItem(Bdo_Input::getInteger('id', 0));
        if (!$item) { http_response_code(404); die('Objet Para-BD introuvable.'); }
        if (!empty($item['REDIRECT_ID'])) { header('Location: ' . BDO_URL . 'parabd/fiche?id=' . intval($item['REDIRECT_ID']), true, 301); return; }
        $userId = $this->userId();
        $canContribute = (bool) $userId;
        $revisionsToVote = array();
        $ownRevisions = array();
        foreach ($this->service()->getRevisionsForItem(intval($item['ID_ITEM'])) as $revision) {
            if ($userId && intval($revision['AUTHOR_ID']) === $userId) $ownRevisions[] = $revision;
            else $revisionsToVote[] = $revision;
        }
        $from = Bdo_Input::get('from', '');
        if ($from === 'collection') {
            $backUrl = BDO_URL . 'macollection/parabd';
            $backLabel = '← Ma collection Para-BD';
        } else {
            $backUrl = BDO_URL . 'parabd';
            $backLabel = '← Catalogue Para-BD';
        }
        $discussion = $canContribute ? $this->service()->getDiscussion(intval($item['ID_ITEM'])) : array('entries' => array(), 'comment_count' => 0);
        $this->view->set_var(array('PAGETITLE' => $item['TITLE'] . ' - Para-BD', 'ROBOTS' => 'noindex,nofollow', 'item' => $item,
            'copies' => $canContribute ? $this->service()->getUserCopies($userId) : array(), 'revisions_to_vote' => $revisionsToVote, 'own_revisions' => $ownRevisions,
            'discussion' => $discussion,
            'user_id' => $userId,
            'csrf_token' => $canContribute ? parabdCsrfToken('parabd-write') : '', 'can_contribute' => $canContribute,
            'trusted' => $canContribute ? $this->service()->isTrusted($userId) : false, 'charter_version' => BDO_PARABD_CHARTER_VERSION,
            'charter_accepted' => $canContribute ? $this->service()->hasAcceptedCharter($userId) : false,
            'explicit_allowed' => (bool) Bdo_Cfg::getVar('explicit'), 'can_admin' => $userId && User::minAccesslevel(1),
            'back_url' => $backUrl, 'back_label' => $backLabel));
        $this->view->render();
    }

    private function renderMiniFiche()
    {
        $id = Bdo_Input::get('id', '');
        $item = null;
        if (is_string($id) && ctype_digit($id) && (int) $id > 0 && (int) $id <= 4294967295) {
            $item = $this->service()->getItem((int) $id);
        }
        if (!$item) {
            http_response_code(404);
        } elseif (!empty($item['REDIRECT_ID'])) {
            header('Location: ' . BDO_URL . 'parabd/fiche?id=' . intval($item['REDIRECT_ID']) . '&mini=1', true, 301);
            return;
        }

        header('Content-Type: text/html; charset=UTF-8');
        $this->view->layout = false;
        $this->view->a_phtmlFile = array('BODY' => 'parabd/minifiche');
        $this->view->set_var('item', $item);
        $this->view->render();
    }

    public function Autocomplete()
    {
        if (!$this->enabled()) return;
        $this->handle(function () { return array('suggestions' => $this->service()->autocompleteCatalogue(Bdo_Input::get('term', ''))); });
    }

    /**
     * AJAX (GET) : état de collection par lot pour les cartes du catalogue.
     * Paramètre item_ids : liste d'ID séparés par des virgules.
     * Retourne une map itemId => {state, wishlist_copy_id}.
     */
    public function Copystatus()
    {
        if (!$this->enabled()) return;
        $this->handle(function () {
            $ids = array();
            foreach (explode(',', Bdo_Input::get('item_ids', '')) as $raw) {
                $id = intval(trim($raw));
                if ($id) $ids[$id] = $id;
            }
            $userId = $this->userId();
            $states = $userId && $ids ? $this->service()->copyStatesForItems($userId, array_values($ids)) : array();
            return array('items' => $states);
        });
    }

    public function Fieldautocomplete()
    {
        if (!$this->enabled()) return;
        $this->handle(function () { return array('suggestions' => $this->service()->autocompleteField(Bdo_Input::get('field', ''), Bdo_Input::get('term', ''))); });
    }

    public function Charte()
    {
        if (!$this->enabled()) return;
        $this->view->addCssFile('style/parabd.css?v=20260813b');
        $this->view->set_var(array('PAGETITLE' => 'Charte de contribution Para-BD', 'ROBOTS' => 'noindex,nofollow', 'charter_version' => BDO_PARABD_CHARTER_VERSION));
        $this->view->render();
    }

    public function Search()
    {
        if (!$this->enabled()) return;
        $input = array(
            'TITLE' => Bdo_Input::get('title', Bdo_Input::get('q', '')), 'TYPE_ID' => Bdo_Input::getInteger('type_id', 0), 'MANUFACTURER' => Bdo_Input::get('manufacturer', ''),
            'PUBLISHER' => Bdo_Input::get('publisher', ''),
            'RELEASE_DATE' => Bdo_Input::get('release_date', ''), 'WIDTH_MM' => Bdo_Input::get('width_mm', ''), 'HEIGHT_MM' => Bdo_Input::get('height_mm', ''), 'DEPTH_MM' => Bdo_Input::get('depth_mm', ''),
            'AUTHOR_ID' => Bdo_Input::getInteger('author_id', 0), 'SERIES_ID' => Bdo_Input::getInteger('series_id', 0), 'TOME_ID' => Bdo_Input::getInteger('tome_id', 0)
        );
        $identifiers = json_decode(Bdo_Input::get('identifiers', '[]'), true);
        $input['identifiers'] = is_array($identifiers) ? $identifiers : array();
        $this->handle(function () use ($input) { return array('candidates' => $this->service()->searchDuplicates($input)); });
    }

    public function Create()
    {
        if (!$this->enabled()) return;
        if (!$this->requireLogin()) return;
        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            $this->view->addCssFile('style/parabd.css?v=20260831c');
            $this->view->addJavascriptFile('script/parabd.js?v=20260831c');
            $this->view->set_var(array('PAGETITLE' => 'Créer un objet Para-BD', 'ROBOTS' => 'noindex,nofollow', 'types' => $this->service()->getTypes(),
                'csrf_token' => parabdCsrfToken('parabd-write'), 'charter_version' => BDO_PARABD_CHARTER_VERSION,
                'charter_accepted' => $this->service()->hasAcceptedCharter($this->userId())));
            $this->view->render();
            return;
        }
        if (!$this->requireMutation('parabd-write')) return;
        $this->handle(function () {
            if (!empty($_POST['accept_charter'])) $this->service()->acceptCharter($this->userId(), true);
            $result = $this->service()->createItem($this->userId(), $_POST, isset($_FILES['visual']) ? $_FILES['visual'] : null);
            $action = isset($_POST['collection_action']) ? $_POST['collection_action'] : 'none';
            $result['redirect_url'] = in_array($action, array('OWNED','WISHLIST'), true)
                ? BDO_URL . 'macollection/parabd?list=' . ($action === 'WISHLIST' ? 'wishlist' : 'owned') . '&created=' . intval($result['item_id'])
                : BDO_URL . 'parabd/fiche?id=' . intval($result['item_id']);
            return $result;
        });
    }

    public function Savecopy()
    {
        if (!$this->enabled() || !$this->requireMutation('parabd-write')) return;
        $this->handle(function () { return array('copy_id' => $this->service()->saveCopy($this->userId(), $_POST)); });
    }

    public function Removecopy()
    {
        if (!$this->enabled() || !$this->requireMutation('parabd-write')) return;
        $this->handle(function () { $this->service()->removeCopy($this->userId(), Bdo_Input::postInteger('copy_id', 0)); return array(); });
    }

    public function Contribute()
    {
        if (!$this->enabled() || !$this->requireMutation('parabd-write')) return;
        $this->handle(function () {
            if (!empty($_POST['accept_charter'])) $this->service()->acceptCharter($this->userId(), true);
            return $this->service()->contribute($this->userId(), Bdo_Input::postInteger('item_id', 0), Bdo_Input::postInteger('base_revision_no', 0), strtoupper(Bdo_Input::post('field', '')), Bdo_Input::post('value', ''));
        });
    }

    public function Vote()
    {
        if (!$this->enabled() || !$this->requireMutation('parabd-write')) return;
        $this->handle(function () { return $this->service()->vote($this->userId(), Bdo_Input::postInteger('revision_id', 0), Bdo_Input::post('vote', ''), Bdo_Input::post('reason', '')); });
    }

    public function Comment()
    {
        if (!$this->enabled() || !$this->requireMutation('parabd-write')) return;
        $this->handle(function () { return array('discussion_id' => $this->service()->addDiscussionComment($this->userId(), Bdo_Input::postInteger('item_id', 0), Bdo_Input::postInteger('revision_id', 0), Bdo_Input::post('body', ''))); });
    }

    public function Report()
    {
        if (!$this->enabled() || !$this->requireMutation('parabd-write')) return;
        $this->handle(function () { return array('report_id' => $this->service()->report($this->userId(), Bdo_Input::post('target_type', ''), Bdo_Input::postInteger('target_id', 0), Bdo_Input::post('reason', ''), Bdo_Input::post('details', ''))); });
    }

    public function Media()
    {
        if (!$this->enabled() || !$this->requireMutation('parabd-write')) return;
        $this->handle(function () {
            if (!empty($_POST['accept_charter'])) $this->service()->acceptCharter($this->userId(), true);
            return array('media_id' => $this->service()->addMedia($this->userId(), Bdo_Input::postInteger('item_id', 0), isset($_FILES['visual']) ? $_FILES['visual'] : null, Bdo_Input::post('media_type', 'GALLERY'), Bdo_Input::post('visual_url', ''), Bdo_Input::postInteger('is_explicit', 0) === 1));
        });
    }
}
