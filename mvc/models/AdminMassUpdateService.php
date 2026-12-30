<?php

require_once __DIR__ . '/AdminOperationException.php';
if (!class_exists('Bdo_Db_Line')) require_once dirname(__DIR__, 2) . '/library/Bdo/Db/Line.php';
require_once __DIR__ . '/AdminMassUpdate.php';
require_once __DIR__ . '/Serie.php';
require_once __DIR__ . '/Tome.php';
require_once __DIR__ . '/Edition.php';

/**
 * Mises à jour de masse du catalogue (lot 6 de l'issue #54) : détail des
 * albums d'une série, affectations (auteurs, éditeur, collection), renommage
 * en masse et attribution des couvertures.
 *
 * Le service porte toute la logique métier et les accès base de données /
 * fichiers. Il ne lit jamais la requête (Bdo_Input, $_GET, $_POST, $_FILES,
 * $_SESSION) et ne produit aucune sortie (echo, die, exit) : le contrôleur
 * lui passe des scalaires ou tableaux, récupère des données structurées et
 * gère les réponses HTTP. Les refus métier sont signalés par une
 * AdminOperationException portant le message et le statut HTTP exacts que
 * le contrôleur retournerait historiquement via refuseAdminMutation().
 *
 * S'appuie sur le modèle existant AdminMassUpdate (requêtes préparées) et
 * sur les modèles Serie / Tome / Edition instanciés directement.
 */
class AdminMassUpdateService
{
    /** Champs du formulaire de mise à jour de masse du détail des albums. */
    private static $detailFields = array(
        'txtNumTome', 'txtTitre', 'lstType', 'txtISBN', 'txtEAN', 'txtDateParution', 'txtPrix'
    );

    /**
     * Champs du formulaire d'affectation de série :
     * nom du champ => array(colonne, type d'entité référencée, table cible).
     */
    private static $assignmentFields = array(
        'txtScenarId' => array('ID_SCENAR', 'auteur', 'tome'),
        'txtScenarAltId' => array('ID_SCENAR_ALT', 'auteur', 'tome'),
        'txtDessiId' => array('ID_DESSIN', 'auteur', 'tome'),
        'txtDessiAltId' => array('ID_DESSIN_ALT', 'auteur', 'tome'),
        'txtColorId' => array('ID_COLOR', 'auteur', 'tome'),
        'txtColorAltId' => array('ID_COLOR_ALT', 'auteur', 'tome'),
        'txtEditeurId' => array('ID_EDITEUR', 'editeur', 'edition'),
        'txtCollecId' => array('ID_COLLECTION', 'collection', 'edition')
    );

    private $massUpdate;
    private $serieFactory;
    private $tomeFactory;
    private $editionFactory;

    /**
     * Modèles injectables (couture de test) : $massUpdate remplace le modèle
     * AdminMassUpdate, $factories peut fournir des callables « serie »,
     * « tome » et « edition » qui seront utilisés à la place des instanciations
     * directes. Les défauts instancient les vrais modèles.
     */
    public function __construct($massUpdate = null, $factories = array())
    {
        $this->massUpdate = $massUpdate ?: new AdminMassUpdate();
        $this->serieFactory = isset($factories['serie'])
            ? $factories['serie']
            : function () { return new Serie(); };
        $this->tomeFactory = isset($factories['tome'])
            ? $factories['tome']
            : function ($id = null) { return new Tome($id); };
        $this->editionFactory = isset($factories['edition'])
            ? $factories['edition']
            : function ($id = null) { return new Edition($id); };
    }

    /** Noms des champs du formulaire de détail, pour la lecture contrôleur. */
    public static function detailFieldNames()
    {
        return self::$detailFields;
    }

    /** Noms des champs du formulaire d'affectation, pour la lecture contrôleur. */
    public static function assignmentFieldNames()
    {
        return array_keys(self::$assignmentFields);
    }

    // --------------------------------------------- identifiants

    /**
     * Miroir de legacyPositiveId() sans sortie HTTP : lève une
     * AdminOperationException (400, « Identifiant invalide. ») au lieu de
     * terminer le script, pour que le contrôleur réponde à l'identique.
     */
    private function positiveId($value)
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if (!is_string($value) || !preg_match('/^[0-9]+$/D', $value)) {
            throw new AdminOperationException('Identifiant invalide.', 400);
        }
        $id = (int) $value;
        if ($id <= 0 || (string) $id !== ltrim($value, '0')) {
            throw new AdminOperationException('Identifiant invalide.', 400);
        }
        return $id;
    }

    /** Miroir de legacyIdList() : valide tout le lot avant la moindre écriture. */
    private function idList($values)
    {
        if (!is_array($values)) {
            throw new AdminOperationException('Identifiant invalide.', 400);
        }
        return array_map(array($this, 'positiveId'), $values);
    }

    // --------------------------------------------- dates

    /**
     * Normalise une date de parution saisie en masse vers le format SQL
     * (Y-m-d), ou false si la date est invalide. Accepte JJ/MM/AAAA,
     * MM/AAAA, AAAA-MM et AAAA-MM-JJ.
     */
    public static function normalizeDetailDate($rawDate)
    {
        if (preg_match('/^([0-9]{2})\/([0-9]{2})\/([0-9]{4})$/D', $rawDate)) {
            $dt = DateTime::createFromFormat('!d/m/Y', $rawDate);
            return ($dt && $dt->format('d/m/Y') === $rawDate) ? $dt->format('Y-m-d') : false;
        }
        if (preg_match('/^([0-9]{2})\/([0-9]{4})$/D', $rawDate)) {
            $dt = DateTime::createFromFormat('!d/m/Y', '01/' . $rawDate);
            return ($dt && $dt->format('m/Y') === $rawDate) ? $dt->format('Y-m-d') : false;
        }
        if (preg_match('/^([0-9]{4})-([0-9]{2})$/D', $rawDate)) {
            $dt = DateTime::createFromFormat('!Y-m-d', $rawDate . '-01');
            return ($dt && $dt->format('Y-m') === $rawDate) ? $dt->format('Y-m-d') : false;
        }
        if (preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $rawDate) && Bdo_Date::validateDate($rawDate)) {
            return $rawDate;
        }
        return false;
    }

    // --------------------------------------------- série

    /**
     * Charge une série et retourne son nom (stripslashes). Lève une erreur
     * 404 « Série introuvable. » si l'identifiant ne correspond à aucune série.
     */
    public function getSerieName($serieId)
    {
        $serieId = intval($serieId);
        $serie = call_user_func($this->serieFactory);
        $serie->set_dataPaste(array('ID_SERIE' => $serieId));
        $serie->load();
        if (intval($serie->ID_SERIE ?? 0) !== $serieId) {
            throw new AdminOperationException('Série introuvable.', 404);
        }
        return stripslashes($serie->NOM_SERIE);
    }

    // --------------------------------------------- muDetail

    /** Albums (détail) d'une série pour l'écran d'édition rapide. */
    public function getDetailAlbums($serieId)
    {
        return $this->massUpdate->getDetailBySerie(intval($serieId));
    }

    /**
     * Valide le formulaire de mise à jour de masse du détail, construit les
     * updates puis les applique via AdminMassUpdate::updateDetail().
     *
     * $input porte les valeurs brutes lues par le contrôleur :
     * « id_tome », les champs de self::$detailFields et « chkIntegrale ».
     * Toute la validation est faite avant la première écriture.
     *
     * Retourne le nombre d'albums traités.
     */
    public function applyDetailUpdates($serieId, $input)
    {
        $serieId = intval($serieId);
        $ids = $this->idList(isset($input['id_tome']) ? $input['id_tome'] : null);
        if (!$ids) {
            throw new AdminOperationException('Aucun album à traiter.', 422);
        }
        if (count(array_unique($ids)) !== count($ids)) {
            throw new AdminOperationException('La liste des albums contient des doublons.', 422);
        }

        $allowed = array();
        foreach ($this->massUpdate->getDetailBySerie($serieId) as $album) {
            $allowed[intval($album->ID_TOME)] = true;
        }

        $fields = self::$detailFields;
        $values = array();
        foreach ($fields as $field) {
            $values[$field] = isset($input[$field]) ? $input[$field] : null;
            if (!is_array($values[$field])) {
                throw new AdminOperationException('Le formulaire massif est incomplet.', 422);
            }
        }
        $integrale = isset($input['chkIntegrale']) ? $input['chkIntegrale'] : null;
        if (!is_array($integrale)) {
            throw new AdminOperationException('Le formulaire massif est incomplet.', 422);
        }

        $updates = array();
        foreach ($ids as $id) {
            if (!isset($allowed[$id])) {
                throw new AdminOperationException('Un album n’appartient pas à la série sélectionnée.', 422);
            }
            $row = array();
            foreach ($fields as $field) {
                if (!array_key_exists($id, $values[$field]) || !is_scalar($values[$field][$id])) {
                    throw new AdminOperationException('Une valeur est manquante pour un album.', 422);
                }
                $row[$field] = trim((string) $values[$field][$id]);
            }
            if (isset($integrale[$id]) && !is_scalar($integrale[$id])) {
                throw new AdminOperationException('Une case intégrale est invalide.', 422);
            }

            if ($row['txtNumTome'] !== '' && !preg_match('/^-?[0-9]+$/D', $row['txtNumTome'])) {
                throw new AdminOperationException('Le numéro de tome est invalide.', 422);
            }
            if ($row['txtTitre'] === '' || mb_strlen($row['txtTitre']) > 150) {
                throw new AdminOperationException('Le titre d’un album est vide ou trop long.', 422);
            }
            if (!in_array($row['lstType'], array('0', '1'), true)) {
                throw new AdminOperationException('Le type d’un album est invalide.', 422);
            }
            if ($row['txtPrix'] !== '' && !preg_match('/^[0-9]{1,5}(?:\.[0-9]{1,2})?$/D', $row['txtPrix'])) {
                throw new AdminOperationException('Le prix d’un album est invalide.', 422);
            }

            $isbn = strtoupper($row['txtISBN']);
            $ean = $row['txtEAN'];
            if ($isbn !== '' && !preg_match('/^[0-9]{9}[0-9X]$/D', $isbn)) {
                throw new AdminOperationException('Un ISBN est invalide.', 422);
            }
            if ($ean !== '' && !preg_match('/^[0-9]{13}$/D', $ean)) {
                throw new AdminOperationException('Un EAN est invalide.', 422);
            }
            if ($isbn !== '' && $ean === '') {
                $ean = ISBN_to_EAN($isbn);
            } elseif ($ean !== '' && $isbn === '') {
                $isbn = EAN_to_ISBN($ean);
            }

            $date = $row['txtDateParution'];
            if ($date !== '') {
                $date = self::normalizeDetailDate($date);
                if ($date === false) {
                    throw new AdminOperationException('Une date de parution est invalide.', 422);
                }
            }

            $updates[$id] = array(
                'NUM_TOME' => $row['txtNumTome'] === '' ? null : intval($row['txtNumTome']),
                'TITRE' => $row['txtTitre'],
                'FLG_TYPE' => intval($row['lstType']),
                'FLG_INT' => isset($integrale[$id]) && $integrale[$id] === 'checkbox' ? 'O' : 'N',
                'PRIX_BDNET' => $row['txtPrix'] === '' ? null : $row['txtPrix'],
                'ISBN' => $isbn === '' ? null : $isbn,
                'EAN' => $ean === '' ? null : $ean,
                'DTE_PARUTION' => $date === '' ? null : $date
            );
        }

        foreach ($updates as $id => $data) {
            $this->massUpdate->updateDetail($serieId, $id, $data);
        }
        return count($updates);
    }

    // --------------------------------------------- muSerie

    /** Affectations courantes (auteurs, éditeurs, collections) d'une série. */
    public function getAssignments($serieId)
    {
        return $this->massUpdate->getAssignmentsBySerie(intval($serieId));
    }

    /**
     * Valide les identifiants d'affectation saisis en masse (existence des
     * entités référencées incluse) puis applique AdminMassUpdate::updateAssignments().
     *
     * $rawFields porte les valeurs brutes lues par le contrôleur, indexées
     * par les noms de champs de self::$assignmentFields.
     *
     * Retourne les compteurs array('tomes' => int, 'editions' => int).
     */
    public function applySerieAssignments($serieId, $rawFields)
    {
        $serieId = intval($serieId);
        $changes = array('tome' => array(), 'edition' => array());
        foreach (self::$assignmentFields as $field => $definition) {
            $value = isset($rawFields[$field]) ? $rawFields[$field] : '';
            if (!is_string($value)) {
                throw new AdminOperationException('Un identifiant est invalide.', 422);
            }
            $value = trim($value);
            if ($value === '') {
                continue;
            }
            if (!preg_match('/^[0-9]+$/D', $value)) {
                throw new AdminOperationException('Un identifiant est invalide.', 422);
            }
            $id = $this->positiveId($value);
            if (!$this->massUpdate->exists($definition[1], $id)) {
                throw new AdminOperationException('Un identifiant référencé est introuvable.', 422);
            }
            $changes[$definition[2]][$definition[0]] = $id;
        }
        if (!$changes['tome'] && !$changes['edition']) {
            throw new AdminOperationException('Aucun changement à appliquer.', 422);
        }
        return $this->massUpdate->updateAssignments($serieId, $changes['tome'], $changes['edition']);
    }

    // --------------------------------------------- muRenameSerie

    /** Albums renommables d'une série (hors intégrales) pour l'écran de renommage. */
    public function getRenameTomes($serieId)
    {
        $tome = call_user_func($this->tomeFactory);
        return $tome->load('c', " WHERE bd_tome.id_serie = " . intval($serieId)
            . " AND bd_tome.flg_type = 0 AND bd_tome.flg_int = 'N' ORDER BY bd_tome.id_tome");
    }

    /**
     * Valide le formulaire de renommage en masse puis renomme les albums via
     * Tome::renameAlbum(). Le gabarit « #tome# » du nouveau titre est remplacé
     * par le numéro de tome de chaque album.
     *
     * Retourne le nombre d'albums traités.
     */
    public function applyRenameSerie($serieId, $rawIds, $rawNumTome, $rawNewTitle)
    {
        $serieId = intval($serieId);
        $ids = $this->idList($rawIds);
        if (!$ids || count(array_unique($ids)) !== count($ids)) {
            throw new AdminOperationException('La liste des albums est invalide.', 422);
        }
        if (!is_array($rawNumTome) || !is_string($rawNewTitle)) {
            throw new AdminOperationException('Le formulaire de renommage est invalide.', 422);
        }
        $newTitle = trim($rawNewTitle);
        if ($newTitle === '' || mb_strlen($newTitle) > 150) {
            throw new AdminOperationException('Le nouveau titre est vide ou trop long.', 422);
        }

        $tome = call_user_func($this->tomeFactory);
        $dbsTome = $tome->load('c', " WHERE bd_tome.id_serie = " . $serieId
            . " AND bd_tome.flg_type = 0 AND bd_tome.flg_int = 'N' ORDER BY bd_tome.id_tome");
        $allowed = array();
        foreach ($dbsTome->a_dataQuery as $row) {
            $allowed[intval($row->ID_TOME)] = true;
        }
        $updates = array();
        foreach ($ids as $id) {
            if (!isset($allowed[$id]) || !array_key_exists($id, $rawNumTome) || !is_scalar($rawNumTome[$id])) {
                throw new AdminOperationException('Un album ne peut pas être renommé dans cette série.', 422);
            }
            $number = trim((string) $rawNumTome[$id]);
            if ($number !== '' && !preg_match('/^-?[0-9]+$/D', $number)) {
                throw new AdminOperationException('Un numéro de tome est invalide.', 422);
            }
            $title = str_replace('#tome#', $number, $newTitle);
            if ($title === '' || mb_strlen($title) > 150) {
                throw new AdminOperationException('Un titre généré est vide ou trop long.', 422);
            }
            $updates[$id] = $title;
        }
        foreach ($updates as $id => $title) {
            $tome->renameAlbum($id, $title, $serieId);
        }
        return count($updates);
    }

    // --------------------------------------------- muCouvSerie

    /** Albums d'une série pour l'écran de contrôle des couvertures. */
    public function getCoverTomes($serieId)
    {
        $tome = call_user_func($this->tomeFactory);
        return $tome->load('c', ' WHERE bd_tome.id_serie = ' . intval($serieId)
            . ' ORDER BY bd_tome.num_tome, bd_tome.id_tome');
    }

    /**
     * Valide les URL de couvertures (http, images-amazon.com uniquement) puis
     * télécharge chaque image, l'installe dans le répertoire des couvertures,
     * met à jour l'édition par défaut de l'album et supprime l'ancienne
     * couverture.
     *
     * Retourne le nombre d'albums traités.
     */
    public function applyCoverUpdates($serieId, $rawIds, $rawUrlAmz)
    {
        $serieId = intval($serieId);
        $ids = $this->idList($rawIds);
        if (!$ids || count(array_unique($ids)) !== count($ids) || !is_array($rawUrlAmz)) {
            throw new AdminOperationException('Le formulaire des couvertures est invalide.', 422);
        }

        $albums = array();
        foreach ($ids as $id) {
            $tome = call_user_func($this->tomeFactory, $id);
            $tome->load();
            if (intval($tome->ID_TOME ?? 0) !== $id || intval($tome->ID_SERIE ?? 0) !== $serieId
                || intval($tome->ID_EDITION ?? 0) <= 0) {
                throw new AdminOperationException('Un album ne peut pas être modifié dans cette série.', 422);
            }
            if (!array_key_exists($id, $rawUrlAmz) || !is_string($rawUrlAmz[$id])) {
                throw new AdminOperationException('Une URL de couverture est manquante.', 422);
            }
            $url = trim($rawUrlAmz[$id]);
            $parts = strlen($url) <= 2000 ? parse_url($url) : false;
            $host = is_array($parts) ? strtolower($parts['host'] ?? '') : '';
            $scheme = is_array($parts) ? strtolower($parts['scheme'] ?? '') : '';
            $port = is_array($parts) ? ($parts['port'] ?? null) : null;
            if (filter_var($url, FILTER_VALIDATE_URL) === false || $scheme !== 'http'
                || !preg_match('/^(?:[a-z0-9-]+\.)*images-amazon\.com$/D', $host)
                || ($port !== null && $port !== 80) || empty($parts['path'])
                || isset($parts['user']) || isset($parts['pass'])) {
                throw new AdminOperationException('Une URL de couverture est invalide.', 422);
            }
            $albums[$id] = array('tome' => $tome, 'url' => $url);
        }

        $nb = 0;
        foreach ($albums as $id => $album) {
            $tome = $album['tome'];
            $idEdition = intval($tome->ID_EDITION);
            $newBase = 'CV-' . sprintf('%06d', $id) . '-' . sprintf('%06d', $idEdition);
            $newFilename = get_img_from_url($album['url'], BDO_DIR_UPLOAD, $newBase);
            if (!is_string($newFilename) || $newFilename === '' || basename($newFilename) !== $newFilename) {
                throw new AdminOperationException('Le téléchargement de la couverture a échoué.', 500);
            }
            $source = BDO_DIR_UPLOAD . $newFilename;
            $destination = BDO_DIR_COUV . $newFilename;
            if (!is_file($source) || !@rename($source, $destination)) {
                @unlink($source);
                throw new AdminOperationException('La couverture ne peut pas être installée.', 500);
            }

            $edition = call_user_func($this->editionFactory, $idEdition);
            $edition->set_dataPaste(array('IMG_COUV' => $newFilename));
            $edition->update();
            if (issetNotEmpty($edition->error)) {
                throw new AdminOperationException('La couverture ne peut pas être enregistrée.', 500);
            }
            $oldFile = basename((string) ($tome->IMG_COUV ?? ''));
            if ($oldFile !== '' && $oldFile !== 'default.png' && $oldFile !== $newFilename) {
                @unlink(BDO_DIR_COUV . $oldFile);
            }
            $nb++;
        }
        return $nb;
    }

    // --------------------------------------------- ecrans (lot 7d)

    /**
     * Donnees de l'ecran d'edition rapide des albums (branche affichage de
     * muDetail) : nom de la serie, albums detailles puis URL et libelles de
     * presentation (autrefois assemblés par le controleur). Leve une
     * AdminOperationException si la serie est introuvable, que le controleur
     * traite a l'identique via refuseAdminMutation().
     */
    public function getDetailViewData($serieId)
    {
        $serieId = intval($serieId);
        $serieName = '';
        $albums = array();
        if ($serieId > 0) {
            $serieName = $this->getSerieName($serieId);
            $albums = $this->getDetailAlbums($serieId);
        }
        return array(
            'SERIE' => $serieName,
            'IDSERIE' => $serieId,
            'albums' => $albums,
            'ACTIONNAME' => 'Mettre à jour',
            'URLACTION' => BDO_URL . 'admin/mudetail?act=update&serie=' . $serieId,
            'URLREFRESH' => BDO_URL . 'admin/mudetail',
            'URLEDITSERIE' => BDO_URL . 'admin/editserie?serie_id=' . $serieId,
            'PAGETITLE' => 'Administration - Édition rapide des albums'
        );
    }

    /**
     * Donnees de l'ecran d'affectation de serie (branche affichage de muSerie) :
     * affectations courantes puis URL et libelles de presentation. $serieName
     * est le nom deja charge par le controleur en amont du branchement
     * (comportement historique conserve).
     */
    public function getAssignmentsViewData($serieId, $serieName)
    {
        $serieId = intval($serieId);
        $assignments = array('authors' => array(), 'editeurs' => array(), 'collections' => array());
        if ($serieId > 0) {
            $assignments = $this->getAssignments($serieId);
        }
        return array(
            'SERIE' => $serieName,
            'IDSERIE' => $serieId,
            'assignments' => $assignments,
            'ACTIONNAME' => 'Mettre à jour',
            'URLACTION' => BDO_URL . 'admin/muserie?act=update&serie=' . $serieId,
            'URLREFRESH' => BDO_URL . 'admin/muserie',
            'URLEDITSERIE' => BDO_URL . 'admin/editserie?serie_id=' . $serieId,
            'PAGETITLE' => 'Administration - Mise à jour multiple de la série'
        );
    }

    /**
     * Donnees de l'ecran de renommage en masse (branche affichage de
     * muRenameSerie) : albums renommables, gabarit de nouveau titre puis URL
     * et libelles de presentation. $serieName est le nom deja charge par le
     * controleur en amont du branchement.
     */
    public function getRenameViewData($serieId, $serieName)
    {
        $serieId = intval($serieId);
        $dbsTome = null;
        if ($serieId > 0) {
            $dbsTome = $this->getRenameTomes($serieId);
        }
        return array(
            'SERIE' => $serieName,
            'IDSERIE' => $serieId,
            'NOUVTITRE' => $serieId > 0 ? $serieName . ', Tome #tome#' : '',
            'dbs_tome' => $dbsTome,
            'ACTIONNAME' => 'Mettre à Jour',
            'URLACTION' => BDO_URL . 'admin/murenameserie?act=update&serie=' . $serieId,
            'URLREFRESH' => BDO_URL . 'admin/murenameserie',
            'URLEDITSERIE' => BDO_URL . 'admin/editserie?serie_id=' . $serieId,
            'PAGETITLE' => 'Administration - Renommer les albums'
        );
    }

    /**
     * Donnees de l'ecran de controle des couvertures (branche affichage de
     * muCouvSerie) : albums de la serie, gabarit de nouveau titre puis URL et
     * libelles de presentation. $serieName est le nom deja charge par le
     * controleur en amont du branchement.
     */
    public function getCoverViewData($serieId, $serieName)
    {
        $serieId = intval($serieId);
        $dbsTome = null;
        if ($serieId > 0) {
            $dbsTome = $this->getCoverTomes($serieId);
        }
        return array(
            'SERIE' => $serieName,
            'IDSERIE' => $serieId,
            'NOUVTITRE' => $serieId > 0 ? $serieName . ', Tome #tome#' : '',
            'dbs_tome' => $dbsTome,
            'ACTIONNAME' => 'Mettre à Jour',
            'URLACTION' => BDO_URL . 'admin/mucouvserie?act=update&serie=' . $serieId,
            'URLREFRESH' => BDO_URL . 'admin/mucouvserie',
            'URLEDITSERIE' => BDO_URL . 'admin/editserie?serie_id=' . $serieId,
            'PAGETITLE' => 'Administration - Contrôler les couvertures'
        );
    }
}
