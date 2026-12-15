-- Ajouter la colonne date_envoi à la table bulletin_lecture
-- Cette colonne permet de suivre quand un bulletin a été envoyé aux parents

ALTER TABLE bulletin_lecture 
ADD COLUMN date_envoi DATETIME NULL 
AFTER date_renvoi;