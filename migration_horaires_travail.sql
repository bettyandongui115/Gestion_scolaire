CREATE TABLE IF NOT EXISTS horaires_travail (
    id_horaire INT AUTO_INCREMENT PRIMARY KEY,
    type_cible ENUM('personnel', 'enseignant') NOT NULL,
    id_personnel INT NULL,
    id_enseignant INT NULL,
    id_niveau INT NULL,
    heure_arrivee TIME NOT NULL,
    heure_depart TIME NOT NULL,
    actif TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_type_cible (type_cible),
    KEY idx_id_personnel (id_personnel),
    KEY idx_id_enseignant (id_enseignant),
    KEY idx_id_niveau (id_niveau),
    CONSTRAINT fk_horaire_personnel FOREIGN KEY (id_personnel) REFERENCES personnel_administratif(id_personnel) ON DELETE CASCADE,
    CONSTRAINT fk_horaire_enseignant FOREIGN KEY (id_enseignant) REFERENCES enseignants(id_enseignant) ON DELETE CASCADE,
    CONSTRAINT fk_horaire_niveau FOREIGN KEY (id_niveau) REFERENCES niveaux(id_niveau) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
