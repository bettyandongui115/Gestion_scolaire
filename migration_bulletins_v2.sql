-- ============================================================

-- Colonne utilisée par l'écran de visualisation pour la conduite.
ALTER TABLE bulletins ADD COLUMN IF NOT EXISTS conduite VARCHAR(255) NULL;

-- Migration bulletins v2 — CSHA (ges_ecole)
-- 1. Passage de l'échelle de compétences à V/J/R (crèche + préscolaire)
-- 2. Table bulletin_competence (instantané figé au moment du bulletin,
--    au singulier pour matcher la convention de bulletin_matiere)
-- 3. Table bulletin_lecture (accusé de lecture + renvoi document)
-- ============================================================

-- --------------------------------------------------------------
-- 1. Migration de evaluations_competences.niveau_acquisition
-- --------------------------------------------------------------
UPDATE evaluations_competences
SET niveau_acquisition = CASE niveau_acquisition
    WHEN 'non_acquis' THEN 'R'
    WHEN 'en_cours'   THEN 'J'
    WHEN 'acquis'     THEN 'V'
    ELSE niveau_acquisition
END;

ALTER TABLE evaluations_competences
MODIFY niveau_acquisition ENUM('R','J','V') NOT NULL;

-- --------------------------------------------------------------
-- 2. Table bulletin_competence
-- --------------------------------------------------------------
CREATE TABLE IF NOT EXISTS bulletin_competence (
    id_bulletin_competence INT AUTO_INCREMENT PRIMARY KEY,
    id_bulletin      INT NOT NULL,
    id_competence    INT NOT NULL,
    niveau_final     ENUM('R','J','V') NOT NULL,
    commentaire      VARCHAR(150) NULL,
    FOREIGN KEY (id_bulletin)   REFERENCES bulletins(id_bulletin)     ON DELETE CASCADE,
    FOREIGN KEY (id_competence) REFERENCES competences(id_competence) ON DELETE RESTRICT
);

-- --------------------------------------------------------------
-- 3. Table bulletin_lecture (accusé de lecture)
-- --------------------------------------------------------------
CREATE TABLE IF NOT EXISTS bulletin_lecture (
    id_lecture         INT AUTO_INCREMENT PRIMARY KEY,
    id_bulletin        INT NOT NULL,
    id_parent          INT NOT NULL,
    renvoi_requis      TINYINT(1) NOT NULL DEFAULT 0,
    confirme           TINYINT(1) NOT NULL DEFAULT 0,
    date_confirmation  DATETIME NULL,
    renvoi_effectue    TINYINT(1) NOT NULL DEFAULT 0,
    date_renvoi        DATETIME NULL,
    FOREIGN KEY (id_bulletin) REFERENCES bulletins(id_bulletin)         ON DELETE CASCADE,
    FOREIGN KEY (id_parent)   REFERENCES parents_tuteurs(id_parent)     ON DELETE CASCADE,
    UNIQUE KEY uniq_bulletin_parent (id_bulletin, id_parent)
);
