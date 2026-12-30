-- #36 : prévoir une fenêtre de maintenance (reconstruction MyISAM).
-- Invalider le cache *_schema.serial après la migration.
ALTER TABLE users_album
    ADD etagere VARCHAR(100) CHARACTER SET utf8mb4 NULL,
    ADD vendeur VARCHAR(150) CHARACTER SET utf8mb4 NULL,
    ADD etat TINYINT UNSIGNED NULL,
    ADD flg_tirage_limite CHAR(1) NOT NULL DEFAULT 'N',
    ADD nb_tirage INT UNSIGNED NULL,
    ADD num_exemplaire VARCHAR(30) CHARACTER SET utf8mb4 NULL,
    ADD flg_a_vendre CHAR(1) NOT NULL DEFAULT 'N';

-- 28 positions pour les cases de l'export personnel.
ALTER TABLE users MODIFY PREF_EXPORT VARCHAR(32) DEFAULT '1111111111111111111';
