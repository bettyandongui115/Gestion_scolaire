-- ============================================================
   MISE À JOUR DE LA BASE DE DONNÉES CSHA
   Ajout des fonctionnalités : Rubriques, Reçus, Dépenses
   ============================================================

-- ============================================================
-- 1. TABLE DES RUBRIQUES DE FRAIS
-- ============================================================
CREATE TABLE IF NOT EXISTS rubriques_frais (
    id_rubrique INT AUTO_INCREMENT PRIMARY KEY,
    nom_rubrique VARCHAR(100) NOT NULL,
    description TEXT,
    couleur VARCHAR(20) DEFAULT '#1E3A8A',
    icone VARCHAR(50) DEFAULT 'fa-tag',
    actif TINYINT(1) DEFAULT 1,
    ordre_affichage INT DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_actif (actif),
    INDEX idx_ordre (ordre_affichage)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Insérer les rubriques par défaut
INSERT INTO rubriques_frais (nom_rubrique, description, couleur, icone, ordre_affichage) VALUES
('Scolarité', 'Frais de scolarité et inscription', '#1E3A8A', 'fa-graduation-cap', 1),
('Cantine', 'Frais de cantine et restauration', '#F59E0B', 'fa-utensils', 2),
('Transport', 'Frais de transport scolaire', '#22C55E', 'fa-bus', 3),
('Matériel', 'Frais de matériel et fournitures', '#8B5CF6', 'fa-box', 4),
('Activités', 'Frais d''activités et sorties', '#EC4899', 'fa-running', 5),
('Assurance', 'Frais d''assurance scolaire', '#64748B', 'fa-shield-alt', 6),
('Autres', 'Autres types de frais', '#94A3B8', 'fa-ellipsis-h', 7)
ON DUPLICATE KEY UPDATE updated_at = CURRENT_TIMESTAMP;

-- ============================================================
-- 2. MODIFICATION DE LA TABLE TYPES_FRAIS
-- ============================================================
-- Ajouter la colonne rubrique
ALTER TABLE types_frais ADD COLUMN IF NOT EXISTS id_rubrique INT NULL AFTER id_niveau;
ALTER TABLE types_frais ADD CONSTRAINT fk_type_frais_rubrique 
    FOREIGN KEY (id_rubrique) REFERENCES rubriques_frais(id_rubrique) ON DELETE SET NULL;

-- Ajouter la colonne pour le tri
ALTER TABLE types_frais ADD COLUMN IF NOT EXISTS ordre_affichage INT DEFAULT 0 AFTER id_rubrique;

-- ============================================================
-- 3. TABLE DES REÇUS ÉLECTRONIQUES
-- ============================================================
CREATE TABLE IF NOT EXISTS recus (
    id_recu INT AUTO_INCREMENT PRIMARY KEY,
    numero_recu VARCHAR(50) NOT NULL UNIQUE,
    id_paiement INT NOT NULL,
    id_eleve INT NOT NULL,
    id_parent INT NULL,
    date_emission DATETIME DEFAULT CURRENT_TIMESTAMP,
    contenu_recu TEXT,
    contenu_recu_html TEXT,
    statut VARCHAR(20) DEFAULT 'envoye',
    envoye_par TINYINT(1) DEFAULT 0 COMMENT '0: auto, 1: parent, 2: admin',
    date_reception DATETIME NULL,
    ip_creation VARCHAR(45),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (id_paiement) REFERENCES paiements(id_paiement) ON DELETE CASCADE,
    FOREIGN KEY (id_eleve) REFERENCES eleves(id_eleve) ON DELETE CASCADE,
    FOREIGN KEY (id_parent) REFERENCES parents_tuteurs(id_parent) ON DELETE SET NULL,
    INDEX idx_numero_recu (numero_recu),
    INDEX idx_statut (statut),
    INDEX idx_id_eleve (id_eleve),
    INDEX idx_id_parent (id_parent),
    INDEX idx_date_emission (date_emission)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- 4. TABLE DES DÉPENSES
-- ============================================================
CREATE TABLE IF NOT EXISTS depenses (
    id_depense INT AUTO_INCREMENT PRIMARY KEY,
    numero_depense VARCHAR(50) NOT NULL UNIQUE,
    id_rubrique_depense INT NOT NULL,
    description TEXT NOT NULL,
    montant DECIMAL(10,2) NOT NULL,
    date_depense DATE NOT NULL,
    id_fournisseur INT NULL,
    mode_paiement VARCHAR(50) DEFAULT 'especes',
    reference_facture VARCHAR(100),
    justificatif VARCHAR(255),
    statut VARCHAR(20) DEFAULT 'en_attente',
    id_caisse INT NULL,
    id_utilisateur INT NOT NULL,
    note TEXT,
    date_creation DATETIME DEFAULT CURRENT_TIMESTAMP,
    date_validation DATETIME NULL,
    date_paiement DATETIME NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (id_utilisateur) REFERENCES utilisateurs(id_utilisateur),
    FOREIGN KEY (id_caisse) REFERENCES caisses(id_caisse) ON DELETE SET NULL,
    INDEX idx_numero_depense (numero_depense),
    INDEX idx_statut (statut),
    INDEX idx_date_depense (date_depense),
    INDEX idx_id_rubrique_depense (id_rubrique_depense),
    INDEX idx_id_utilisateur (id_utilisateur)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- 5. TABLE DES RUBRIQUES DE DÉPENSES
-- ============================================================
CREATE TABLE IF NOT EXISTS rubriques_depenses (
    id_rubrique_depense INT AUTO_INCREMENT PRIMARY KEY,
    nom_rubrique VARCHAR(100) NOT NULL,
    description TEXT,
    couleur VARCHAR(20) DEFAULT '#EF4444',
    icone VARCHAR(50) DEFAULT 'fa-file-invoice-dollar',
    actif TINYINT(1) DEFAULT 1,
    ordre_affichage INT DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_actif (actif),
    INDEX idx_ordre (ordre_affichage)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Insérer les rubriques de dépenses par défaut
INSERT INTO rubriques_depenses (nom_rubrique, description, couleur, icone, ordre_affichage) VALUES
('Salaires', 'Salaires du personnel enseignant et administratif', '#EF4444', 'fa-money-bill-wave', 1),
('Fournitures', 'Achat de fournitures et matériel', '#F59E0B', 'fa-boxes', 2),
('Maintenance', 'Maintenance et réparations', '#22C55E', 'fa-tools', 3),
('Services', 'Services publics (eau, électricité, internet)', '#3B82F6', 'fa-bolt', 4),
('Loyer', 'Loyer des locaux et équipements', '#8B5CF6', 'fa-home', 5),
('Assurance', 'Assurances de l''établissement', '#64748B', 'fa-shield-alt', 6),
('Transport', 'Frais de transport du personnel', '#EC4899', 'fa-car', 7),
('Formation', 'Formation et développement du personnel', '#14B8A6', 'fa-chalkboard-teacher', 8),
('Événements', 'Organisation d''événements et activités', '#F97316', 'fa-calendar-alt', 9),
('Autres', 'Autres types de dépenses', '#94A3B8', 'fa-ellipsis-h', 10)
ON DUPLICATE KEY UPDATE updated_at = CURRENT_TIMESTAMP;

-- ============================================================
-- 6. TABLE DES FOURNISSEURS
-- ============================================================
CREATE TABLE IF NOT EXISTS fournisseurs (
    id_fournisseur INT AUTO_INCREMENT PRIMARY KEY,
    nom VARCHAR(100) NOT NULL,
    contact VARCHAR(100),
    telephone VARCHAR(20),
    email VARCHAR(100),
    adresse TEXT,
    siret VARCHAR(14),
    actif TINYINT(1) DEFAULT 1,
    notes TEXT,
    date_creation DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_actif (actif),
    INDEX idx_nom (nom)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- 7. AJOUT DE LA CLÉ ÉTRANGÈRE POUR LES DÉPENSES
-- ============================================================
ALTER TABLE depenses ADD CONSTRAINT fk_depense_rubrique 
    FOREIGN KEY (id_rubrique_depense) REFERENCES rubriques_depenses(id_rubrique_depense) ON DELETE RESTRICT;

ALTER TABLE depenses ADD CONSTRAINT fk_depense_fournisseur 
    FOREIGN KEY (id_fournisseur) REFERENCES fournisseurs(id_fournisseur) ON DELETE SET NULL;

-- ============================================================
-- 8. TABLE DES NOTIFICATIONS PARENTS
-- ============================================================
CREATE TABLE IF NOT EXISTS notifications_parents (
    id_notification INT AUTO_INCREMENT PRIMARY KEY,
    id_parent INT NOT NULL,
    type_notification VARCHAR(50) NOT NULL,
    titre VARCHAR(200) NOT NULL,
    message TEXT NOT NULL,
    id_recu INT NULL,
    id_paiement INT NULL,
    statut VARCHAR(20) DEFAULT 'non_lu',
    date_creation DATETIME DEFAULT CURRENT_TIMESTAMP,
    date_lecture DATETIME NULL,
    FOREIGN KEY (id_parent) REFERENCES parents_tuteurs(id_parent) ON DELETE CASCADE,
    FOREIGN KEY (id_recu) REFERENCES recus(id_recu) ON DELETE SET NULL,
    FOREIGN KEY (id_paiement) REFERENCES paiements(id_paiement) ON DELETE SET NULL,
    INDEX idx_id_parent (id_parent),
    INDEX idx_statut (statut),
    INDEX idx_type (type_notification)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- 9. VÉRIFICATION DES COLONNES MANQUANTES
-- ============================================================

-- Vérifier si la colonne rubrique existe dans types_frais
SET @col_exists = 0;
SELECT COUNT(*) INTO @col_exists 
FROM information_schema.columns 
WHERE table_schema = DATABASE() 
AND table_name = 'types_frais' 
AND column_name = 'id_rubrique';

-- Si la colonne n'existe pas, l'ajouter
SET @sql = IF(@col_exists = 0, 
    'ALTER TABLE types_frais ADD COLUMN id_rubrique INT NULL AFTER id_niveau',
    'SELECT ''');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Vérifier si la colonne ordre_affichage existe dans types_frais
SET @col_exists = 0;
SELECT COUNT(*) INTO @col_exists 
FROM information_schema.columns 
WHERE table_schema = DATABASE() 
AND table_name = 'types_frais' 
AND column_name = 'ordre_affichage';

SET @sql = IF(@col_exists = 0, 
    'ALTER TABLE types_frais ADD COLUMN ordre_affichage INT DEFAULT 0 AFTER id_rubrique',
    'SELECT ''');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ============================================================
-- FIN DU SCRIPT DE MISE À JOUR
-- ============================================================