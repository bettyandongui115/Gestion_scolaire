-- Script pour vérifier et ajouter les colonnes nécessaires à la table chapitres
-- Exécutez ce script dans votre base de données gestion_ecole

-- Vérifier si la colonne envoye_responsable existe, sinon l'ajouter
ALTER TABLE chapitres 
ADD COLUMN IF NOT EXISTS envoye_responsable TINYINT(1) DEFAULT 0 
COMMENT 'Indique si le chapitre a été envoyé au responsable';

-- Vérifier si la colonne date_envoi_responsable existe, sinon l'ajouter
ALTER TABLE chapitres 
ADD COLUMN IF NOT EXISTS date_envoi_responsable DATETIME NULL 
COMMENT 'Date d''envoi au responsable pédagogique';

-- Afficher les colonnes actuelles de la table chapitres
SHOW COLUMNS FROM chapitres;