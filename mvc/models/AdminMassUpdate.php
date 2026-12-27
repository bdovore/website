<?php

class AdminMassUpdate
{
    private $db;

    public function __construct($db = null)
    {
        $this->db = $db ?: Bdo_Cfg::getVar('connexion');
    }

    private function execute($sql, $params = array())
    {
        $statement = $this->db->prepare($sql);
        if ($params) {
            $statement->bind_param(str_repeat('s', count($params)), ...$params);
        }
        $statement->execute();
        return $statement;
    }

    private function rows($sql, $params = array())
    {
        $statement = $this->execute($sql, $params);
        $result = $statement->get_result();
        $rows = array();
        while ($row = $result->fetch_object()) {
            $rows[] = $row;
        }
        $statement->close();
        return $rows;
    }

    private function row($sql, $params = array())
    {
        $statement = $this->execute($sql, $params);
        $row = $statement->get_result()->fetch_object();
        $statement->close();
        return $row;
    }

    private function change($sql, $params = array())
    {
        $statement = $this->execute($sql, $params);
        $affected = $statement->affected_rows;
        $statement->close();
        return $affected;
    }

    public function getDetailBySerie($serieId)
    {
        return $this->rows(
            "SELECT t.ID_TOME, t.NUM_TOME, t.TITRE, t.FLG_INT, t.FLG_TYPE,
                    e.ID_EDITION, e.ISBN, e.EAN,
                    DATE_FORMAT(e.DTE_PARUTION, '%d/%m/%Y') AS DTPAR,
                    t.PRIX_BDNET, COALESCE(edition_count.NBED, 0) AS NBED
             FROM bd_tome t
             INNER JOIN bd_edition e ON e.ID_EDITION = t.ID_EDITION
             LEFT JOIN (
                 SELECT ID_TOME, COUNT(*) AS NBED
                 FROM bd_edition
                 GROUP BY ID_TOME
             ) edition_count ON edition_count.ID_TOME = t.ID_TOME
             WHERE t.ID_SERIE = ?
             ORDER BY t.FLG_INT DESC, t.FLG_TYPE, t.NUM_TOME, t.ID_TOME",
            array(intval($serieId))
        );
    }

    public function updateDetail($serieId, $tomeId, $data)
    {
        $this->change(
            "UPDATE bd_tome
             SET NUM_TOME = ?, TITRE = ?, FLG_TYPE = ?, FLG_INT = ?, PRIX_BDNET = ?
             WHERE ID_TOME = ? AND ID_SERIE = ?",
            array(
                $data['NUM_TOME'],
                $data['TITRE'],
                $data['FLG_TYPE'],
                $data['FLG_INT'],
                $data['PRIX_BDNET'],
                intval($tomeId),
                intval($serieId)
            )
        );
        $this->change(
            "UPDATE bd_edition e
             INNER JOIN bd_tome t ON t.ID_EDITION = e.ID_EDITION
             SET e.ISBN = ?, e.EAN = ?, e.DTE_PARUTION = ?
             WHERE t.ID_TOME = ? AND t.ID_SERIE = ?",
            array(
                $data['ISBN'],
                $data['EAN'],
                $data['DTE_PARUTION'],
                intval($tomeId),
                intval($serieId)
            )
        );
    }

    public function getAssignmentsBySerie($serieId)
    {
        $serieId = intval($serieId);
        $authors = array(
            'scenar' => array(),
            'scenar_alt' => array(),
            'dessin' => array(),
            'dessin_alt' => array(),
            'color' => array(),
            'color_alt' => array()
        );
        $rows = $this->rows(
            "SELECT a.ID_AUTEUR AS id, a.pseudo AS name,
                    MAX(t.ID_SCENAR = a.ID_AUTEUR) AS scenar,
                    MAX(t.ID_SCENAR_ALT = a.ID_AUTEUR) AS scenar_alt,
                    MAX(t.ID_DESSIN = a.ID_AUTEUR) AS dessin,
                    MAX(t.ID_DESSIN_ALT = a.ID_AUTEUR) AS dessin_alt,
                    MAX(t.ID_COLOR = a.ID_AUTEUR) AS color,
                    MAX(t.ID_COLOR_ALT = a.ID_AUTEUR) AS color_alt
             FROM bd_tome t
             INNER JOIN bd_auteur a ON a.ID_AUTEUR IN (
                 t.ID_SCENAR, t.ID_SCENAR_ALT, t.ID_DESSIN,
                 t.ID_DESSIN_ALT, t.ID_COLOR, t.ID_COLOR_ALT
             )
             WHERE t.ID_SERIE = ?
             GROUP BY a.ID_AUTEUR, a.pseudo
             ORDER BY a.pseudo",
            array($serieId)
        );
        foreach ($rows as $row) {
            foreach (array_keys($authors) as $role) {
                if (!empty($row->$role)) {
                    $authors[$role][] = (object) array('id' => $row->id, 'name' => $row->name);
                }
            }
        }

        $editeurs = $this->rows(
            "SELECT DISTINCT er.ID_EDITEUR AS id, er.nom AS name
             FROM bd_tome t
             INNER JOIN bd_edition e ON e.ID_TOME = t.ID_TOME
             INNER JOIN bd_editeur er ON er.ID_EDITEUR = e.ID_EDITEUR
             WHERE t.ID_SERIE = ?
             ORDER BY er.nom",
            array($serieId)
        );
        $collections = $this->rows(
            "SELECT DISTINCT c.ID_COLLECTION AS id, c.nom AS name
             FROM bd_tome t
             INNER JOIN bd_edition e ON e.ID_TOME = t.ID_TOME
             INNER JOIN bd_collection c ON c.ID_COLLECTION = e.ID_COLLECTION
             WHERE t.ID_SERIE = ?
             ORDER BY c.nom",
            array($serieId)
        );

        return array(
            'authors' => $authors,
            'editeurs' => $editeurs,
            'collections' => $collections
        );
    }

    public function exists($type, $id)
    {
        $targets = array(
            'auteur' => array('bd_auteur', 'ID_AUTEUR'),
            'editeur' => array('bd_editeur', 'ID_EDITEUR'),
            'collection' => array('bd_collection', 'ID_COLLECTION')
        );
        if (!isset($targets[$type])) {
            return false;
        }
        list($table, $column) = $targets[$type];
        $row = $this->row(
            "SELECT `$column` AS id FROM `$table` WHERE `$column` = ? LIMIT 1",
            array(intval($id))
        );
        return $row && intval($row->id) === intval($id);
    }

    public function updateAssignments($serieId, $tomeFields, $editionFields)
    {
        $tomeColumns = array(
            'ID_SCENAR' => true,
            'ID_SCENAR_ALT' => true,
            'ID_DESSIN' => true,
            'ID_DESSIN_ALT' => true,
            'ID_COLOR' => true,
            'ID_COLOR_ALT' => true
        );
        $editionColumns = array('ID_EDITEUR' => true, 'ID_COLLECTION' => true);
        $counts = array('tomes' => 0, 'editions' => 0);

        $sets = array();
        $params = array();
        foreach ($tomeFields as $column => $value) {
            if (!isset($tomeColumns[$column])) {
                throw new InvalidArgumentException('Colonne album invalide.');
            }
            $sets[] = "`$column` = ?";
            $params[] = intval($value);
        }
        if ($sets) {
            $params[] = intval($serieId);
            $counts['tomes'] = $this->change(
                'UPDATE bd_tome SET ' . implode(', ', $sets) . ' WHERE ID_SERIE = ?',
                $params
            );
        }

        $sets = array();
        $params = array();
        foreach ($editionFields as $column => $value) {
            if (!isset($editionColumns[$column])) {
                throw new InvalidArgumentException('Colonne édition invalide.');
            }
            $sets[] = "e.`$column` = ?";
            $params[] = intval($value);
        }
        if ($sets) {
            $params[] = intval($serieId);
            $counts['editions'] = $this->change(
                'UPDATE bd_edition e INNER JOIN bd_tome t ON t.ID_TOME = e.ID_TOME SET '
                . implode(', ', $sets) . ' WHERE t.ID_SERIE = ?',
                $params
            );
        }

        return $counts;
    }
}
