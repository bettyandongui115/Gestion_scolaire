<?php
// migration_validation_bulletins.php - Script de migration pour le workflow de validation des bulletins
require_once 'database.php';

try {
    // Ajouter un champ statut_workflow à la table bulletins si n'existe pas
    $stmt = $pdo->query("SHOW COLUMNS FROM bulletins LIKE 'statut_workflow'");
    if (!$stmt->fetch()) {
        $pdo->exec("
            ALTER TABLE bulletins 
            ADD COLUMN statut_workflow ENUM('GENERE', 'EN_ATTENTE_VALIDATION', 'VALIDE', 'ENVOYE', 'REFUSE') 
            DEFAULT 'GENERE' 
            AFTER date_generation
        ");
        echo "✓ Champ statut_workflow ajouté à la table bulletins\n";
    } else {
        echo "✓ Champ statut_workflow existe déjà dans la table bulletins\n";
    }

    // Créer la table bulletin_validation si n'existe pas
    $stmt = $pdo->query("SHOW TABLES LIKE 'bulletin_validation'");
    if (!$stmt->fetch()) {
        $pdo->exec("
            CREATE TABLE bulletin_validation (
                id_validation INT(11) NOT NULL AUTO_INCREMENT,
                id_bulletin INT(11) NOT NULL,
                statut_validation ENUM('EN_ATTENTE', 'VALIDE', 'REFUSE') NOT NULL DEFAULT 'EN_ATTENTE',
                date_envoi_validation DATETIME DEFAULT NULL,
                date_validation DATETIME DEFAULT NULL,
                id_validateur INT(11) DEFAULT NULL,
                commentaire_validation TEXT DEFAULT NULL,
                PRIMARY KEY (id_validation),
                UNIQUE KEY unique_bulletin_validation (id_bulletin),
                KEY fk_validation_bulletin (id_bulletin),
                KEY fk_validation_validateur (id_validateur),
                CONSTRAINT fk_validation_bulletin FOREIGN KEY (id_bulletin) REFERENCES bulletins(id_bulletin) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        echo "✓ Table bulletin_validation créée avec succès\n";
    } else {
        echo "✓ Table bulletin_validation existe déjà\n";

        // Vérifier si la contrainte fk_validation_validateur existe et la supprimer si nécessaire
        try {
            $stmt = $pdo->query("
                SELECT CONSTRAINT_NAME
                FROM information_schema.KEY_COLUMN_USAGE
                WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = 'bulletin_validation'
                AND CONSTRAINT_NAME = 'fk_validation_validateur'
            ");
            if ($stmt->fetch()) {
                $pdo->exec("ALTER TABLE bulletin_validation DROP FOREIGN KEY fk_validation_validateur");
                echo "✓ Contrainte fk_validation_validateur supprimée pour accepter les validateurs des deux tables\n";
            }
        } catch (PDOException $e) {
            // Ignorer si la contrainte n'existe pas
        }
    }

    // Créer la table notifications_parent_lecture si n'existe pas
    $stmt = $pdo->query("SHOW TABLES LIKE 'notifications_parent_lecture'");
    if (!$stmt->fetch()) {
        $pdo->exec("
            CREATE TABLE notifications_parent_lecture (
                id_notification INT(11) NOT NULL AUTO_INCREMENT,
                id_bulletin INT(11) NOT NULL,
                id_parent INT(11) NOT NULL,
                id_eleve INT(11) NOT NULL,
                date_lecture DATETIME NOT NULL,
                lu_par_direction TINYINT(1) DEFAULT 0,
                date_lecture_direction DATETIME DEFAULT NULL,
                PRIMARY KEY (id_notification),
                KEY fk_notification_bulletin (id_bulletin),
                KEY fk_notification_parent (id_parent),
                KEY fk_notification_eleve (id_eleve),
                CONSTRAINT fk_notification_bulletin FOREIGN KEY (id_bulletin) REFERENCES bulletins(id_bulletin) ON DELETE CASCADE,
                CONSTRAINT fk_notification_parent FOREIGN KEY (id_parent) REFERENCES parents_tuteurs(id_parent) ON DELETE CASCADE,
                CONSTRAINT fk_notification_eleve FOREIGN KEY (id_eleve) REFERENCES eleves(id_eleve) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        echo "✓ Table notifications_parent_lecture créée avec succès\n";
    } else {
        echo "✓ Table notifications_parent_lecture existe déjà\n";
    }

    // Créer la table notifications_validation_bulletin si n'existe pas
    $stmt = $pdo->query("SHOW TABLES LIKE 'notifications_validation_bulletin'");
    if (!$stmt->fetch()) {
        $pdo->exec("
            CREATE TABLE notifications_validation_bulletin (
                id_notification INT(11) NOT NULL AUTO_INCREMENT,
                id_bulletin INT(11) NOT NULL,
                id_eleve INT(11) NOT NULL,
                eleve_nom VARCHAR(100) NOT NULL,
                eleve_prenom VARCHAR(100) NOT NULL,
                classe_libelle VARCHAR(100) NOT NULL,
                type_bulletin VARCHAR(50) NOT NULL,
                date_validation DATETIME NOT NULL,
                id_validateur INT(11) DEFAULT NULL,
                type_validateur VARCHAR(20) NULL,
                action_validation ENUM('VALIDE', 'REFUSE') NOT NULL,
                commentaire_validation TEXT DEFAULT NULL,
                lu_par_directeur_etudes TINYINT(1) DEFAULT 0,
                date_lecture_directeur_etudes DATETIME DEFAULT NULL,
                PRIMARY KEY (id_notification),
                KEY fk_nv_bulletin (id_bulletin),
                KEY fk_nv_eleve (id_eleve),
                KEY fk_nv_validateur (id_validateur),
                CONSTRAINT fk_nv_bulletin FOREIGN KEY (id_bulletin) REFERENCES bulletins(id_bulletin) ON DELETE CASCADE,
                CONSTRAINT fk_nv_eleve FOREIGN KEY (id_eleve) REFERENCES eleves(id_eleve) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        echo "✓ Table notifications_validation_bulletin créée avec succès\n";
    } else {
        echo "✓ Table notifications_validation_bulletin existe déjà\n";

        // Vérifier si la contrainte fk_nv_validateur existe et la supprimer si nécessaire
        try {
            $stmt = $pdo->query("
                SELECT CONSTRAINT_NAME
                FROM information_schema.KEY_COLUMN_USAGE
                WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = 'notifications_validation_bulletin'
                AND CONSTRAINT_NAME = 'fk_nv_validateur'
            ");
            if ($stmt->fetch()) {
                $pdo->exec("ALTER TABLE notifications_validation_bulletin DROP FOREIGN KEY fk_nv_validateur");
                echo "✓ Contrainte fk_nv_validateur supprimée pour accepter les validateurs des deux tables\n";
            }
        } catch (PDOException $e) {
            // Ignorer si la contrainte n'existe pas
        }

        // Ajouter la colonne type_validateur si elle n'existe pas
        try {
            $stmt = $pdo->query("SHOW COLUMNS FROM notifications_validation_bulletin LIKE 'type_validateur'");
            if (!$stmt->fetch()) {
                $pdo->exec("ALTER TABLE notifications_validation_bulletin ADD COLUMN type_validateur VARCHAR(20) NULL AFTER id_validateur");
                echo "✓ Colonne type_validateur ajoutée à notifications_validation_bulletin\n";
            }
        } catch (PDOException $e) {
            error_log('[migration] Vérif colonne type_validateur dans notifications_validation_bulletin : ' . $e->getMessage());
        }

        // Ajouter la colonne lu_par_directeur_etudes si elle n'existe pas
        try {
            $stmt = $pdo->query("SHOW COLUMNS FROM notifications_validation_bulletin LIKE 'lu_par_directeur_etudes'");
            if (!$stmt->fetch()) {
                $pdo->exec("ALTER TABLE notifications_validation_bulletin ADD COLUMN lu_par_directeur_etudes TINYINT(1) DEFAULT 0 AFTER commentaire_validation");
                echo "✓ Colonne lu_par_directeur_etudes ajoutée à notifications_validation_bulletin\n";
            }
        } catch (PDOException $e) {
            error_log('[migration] Vérif colonne lu_par_directeur_etudes dans notifications_validation_bulletin : ' . $e->getMessage());
        }

        // Ajouter la colonne date_lecture_directeur_etudes si elle n'existe pas
        try {
            $stmt = $pdo->query("SHOW COLUMNS FROM notifications_validation_bulletin LIKE 'date_lecture_directeur_etudes'");
            if (!$stmt->fetch()) {
                $pdo->exec("ALTER TABLE notifications_validation_bulletin ADD COLUMN date_lecture_directeur_etudes DATETIME DEFAULT NULL AFTER lu_par_directeur_etudes");
                echo "✓ Colonne date_lecture_directeur_etudes ajoutée à notifications_validation_bulletin\n";
            }
        } catch (PDOException $e) {
            error_log('[migration] Vérif colonne date_lecture_directeur_etudes dans notifications_validation_bulletin : ' . $e->getMessage());
        }
    }

    echo "\n✅ Migration terminée avec succès !\n";

} catch (PDOException $e) {
    echo "❌ Erreur lors de la migration : " . $e->getMessage() . "\n";
}
