-- Script pour vérifier et créer la table archives si elle n'existe pas
-- Exécutez ce script dans votre base de données gestion_ecole

-- Créer la table archives si elle n'existe pas
CREATE TABLE IF NOT EXISTS archives (
    id_archive INT(11) NOT NULL AUTO_INCREMENT,
    id_evaluation INT(11) NOT NULL,
    id_annee_scolaire INT(11) DEFAULT NULL,
    id_enseignant INT(11) NOT NULL,
    type_archive ENUM('EVALUATION', 'NOTES', 'BULLETIN') NOT NULL,
    raison VARCHAR(255) DEFAULT NULL,
    archive_par INT(11) NOT NULL,
    type_archiveur ENUM('ENSEIGNANT', 'DIRECTEUR', 'ADMIN', 'PROMOTEUR') NOT NULL,
    date_archive DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    data_json TEXT DEFAULT NULL,
    PRIMARY KEY (id_archive),
    KEY id_evaluation (id_evaluation),
    KEY id_annee_scolaire (id_annee_scolaire),
    KEY id_enseignant (id_enseignant),
    KEY archive_par (archive_par),
    KEY date_archive (date_archive)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Ajouter PROMOTEUR à l'enum type_archiveur si nécessaire
ALTER TABLE archives MODIFY COLUMN type_archiveur ENUM('ENSEIGNANT', 'DIRECTEUR', 'ADMIN', 'PROMOTEUR') NOT NULL;

-- Afficher la structure de la table
SHOW COLUMNS FROM archives;