<?php

/**
 * Statistiques détaillées de la collection d'un membre (#73).
 */
class CollectionStats
{
    /**
     * Retourne les indicateurs détaillés de la collection d'un membre.
     *
     * @param int  $userId
     * @param bool $parabdEnabled
     * @return array<string, int|float|null>
     */
    public function getDetaillees(int $userId, bool $parabdEnabled = false): array
    {
        $stats = array(
            'nb_albums' => 0,
            'nb_lus' => 0,
            'nb_non_lus' => 0,
            'pct_lus' => 0.0,
            'nb_bd' => 0,
            'nb_mangas' => 0,
            'nb_comics' => 0,
            'pct_bd' => 0.0,
            'pct_mangas' => 0.0,
            'pct_comics' => 0.0,
            'nb_eo' => 0,
            'nb_dedicace' => 0,
            'nb_num' => 0,
            'nb_pret' => 0,
            'nb_cadeau' => 0,
            'nb_notes' => 0,
            'moyenne_note' => null,
            'nb_parabd' => 0,
        );

        if ($userId <= 0) {
            return $stats;
        }

        // 1. Agrégation unique sur la collection possédée (hors futurs achats)
        $queryCollection = "
            SELECT
                COUNT(*) AS nb_albums,
                COALESCE(SUM(CASE WHEN ua.FLG_LU = 'O' THEN 1 ELSE 0 END), 0) AS nb_lus,
                COALESCE(SUM(CASE WHEN COALESCE(ua.FLG_LU, 'N') <> 'O' THEN 1 ELSE 0 END), 0) AS nb_non_lus,
                COALESCE(SUM(CASE WHEN g.ORIGINE = 'BD' THEN 1 ELSE 0 END), 0) AS nb_bd,
                COALESCE(SUM(CASE WHEN g.ORIGINE = 'Mangas' THEN 1 ELSE 0 END), 0) AS nb_mangas,
                COALESCE(SUM(CASE WHEN g.ORIGINE = 'Comics' THEN 1 ELSE 0 END), 0) AS nb_comics,
                COALESCE(SUM(CASE WHEN ua.flg_tete = 'O' THEN 1 ELSE 0 END), 0) AS nb_eo,
                COALESCE(SUM(CASE WHEN ua.flg_dedicace = 'O' THEN 1 ELSE 0 END), 0) AS nb_dedicace,
                COALESCE(SUM(CASE WHEN ua.FLG_NUM = 'O' THEN 1 ELSE 0 END), 0) AS nb_num,
                COALESCE(SUM(CASE WHEN ua.flg_pret = 'O' THEN 1 ELSE 0 END), 0) AS nb_pret,
                COALESCE(SUM(CASE WHEN ua.flg_cadeau = 'O' THEN 1 ELSE 0 END), 0) AS nb_cadeau
            FROM users_album ua
            INNER JOIN bd_edition en ON en.ID_EDITION = ua.id_edition
            INNER JOIN bd_tome t ON t.ID_TOME = en.ID_TOME
            INNER JOIN bd_serie s ON s.ID_SERIE = t.ID_SERIE
            INNER JOIN bd_genre g ON g.ID_GENRE = s.ID_GENRE
            WHERE ua.user_id = " . $userId . "
              AND ua.flg_achat = 'N'
        ";

        $resCollection = Db_query($queryCollection);
        if ($resCollection) {
            $row = Db_fetch_object($resCollection);
            if ($row) {
                $stats['nb_albums'] = (int) ($row->nb_albums ?? 0);
                $stats['nb_lus'] = (int) ($row->nb_lus ?? 0);
                $stats['nb_non_lus'] = (int) ($row->nb_non_lus ?? 0);
                $stats['nb_bd'] = (int) ($row->nb_bd ?? 0);
                $stats['nb_mangas'] = (int) ($row->nb_mangas ?? 0);
                $stats['nb_comics'] = (int) ($row->nb_comics ?? 0);
                $stats['nb_eo'] = (int) ($row->nb_eo ?? 0);
                $stats['nb_dedicace'] = (int) ($row->nb_dedicace ?? 0);
                $stats['nb_num'] = (int) ($row->nb_num ?? 0);
                $stats['nb_pret'] = (int) ($row->nb_pret ?? 0);
                $stats['nb_cadeau'] = (int) ($row->nb_cadeau ?? 0);
            }
            Db_free_result($resCollection);
        }

        if ($stats['nb_albums'] > 0) {
            $stats['pct_lus'] = round(($stats['nb_lus'] * 100) / $stats['nb_albums'], 1);
        }

        $totalRayon = $stats['nb_bd'] + $stats['nb_mangas'] + $stats['nb_comics'];
        if ($totalRayon > 0) {
            $stats['pct_bd'] = round(($stats['nb_bd'] * 100) / $totalRayon, 1);
            $stats['pct_mangas'] = round(($stats['nb_mangas'] * 100) / $totalRayon, 1);
            $stats['pct_comics'] = round(($stats['nb_comics'] * 100) / $totalRayon, 1);
        }

        // 2. Notes sur les albums
        $queryNotes = "
            SELECT
                COUNT(*) AS nb_notes,
                ROUND(AVG(NOTE), 2) AS moyenne_note
            FROM users_comment
            WHERE USER_ID = " . $userId . "
              AND NOTE IS NOT NULL
              AND NOTE > 0
        ";

        $resNotes = Db_query($queryNotes);
        if ($resNotes) {
            $rowNotes = Db_fetch_object($resNotes);
            if ($rowNotes) {
                $stats['nb_notes'] = (int) ($rowNotes->nb_notes ?? 0);
                $stats['moyenne_note'] = ($stats['nb_notes'] > 0 && $rowNotes->moyenne_note !== null)
                    ? (float) $rowNotes->moyenne_note
                    : null;
            }
            Db_free_result($resNotes);
        }

        // 3. Objets Para-BD possédés (conditionnel)
        if ($parabdEnabled) {
            $queryParabd = "
                SELECT COALESCE(SUM(c.QUANTITY), 0) AS nb_parabd
                FROM users_parabd c
                INNER JOIN parabd_item i ON i.ID_ITEM = c.ITEM_ID AND i.STATUS = 'ACTIVE'
                WHERE c.USER_ID = " . $userId . "
                  AND c.STATE = 'OWNED'
            ";

            $resParabd = Db_query($queryParabd);
            if ($resParabd) {
                $rowParabd = Db_fetch_object($resParabd);
                if ($rowParabd) {
                    $stats['nb_parabd'] = (int) ($rowParabd->nb_parabd ?? 0);
                }
                Db_free_result($resParabd);
            }
        }

        return $stats;
    }
}
