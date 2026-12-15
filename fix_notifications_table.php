<?php
// fix_notifications_table.php - Script de réparation pour la table notifications_validation_bulletin
require_once 'database.php';

echo "<h2>Réparation de la table notifications_validation_bulletin</h2>";
echo "<hr>";

try {
    // Vérifier si la table existe
    $stmt = $pdo->query("SHOW TABLES LIKE 'notifications_validation_bulletin'");
    if (!$stmt->fetch()) {
        echo "<p style='color: red;'>✗ La table notifications_validation_bulletin n'existe pas</p>";
        echo "<p>Création de la table...</p>";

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
        echo "<p style='color: green;'>✓ Table créée avec succès</p>";
    } else {
        echo "<p style='color: green;'>✓ La table notifications_validation_bulletin existe</p>";

        // Vérifier et ajouter chaque colonne manquante
        $colonnes_necessaires = [
            'type_validateur' => "VARCHAR(20) NULL AFTER id_validateur",
            'lu_par_directeur_etudes' => "TINYINT(1) DEFAULT 0 AFTER commentaire_validation",
            'date_lecture_directeur_etudes' => "DATETIME DEFAULT NULL AFTER lu_par_directeur_etudes"
        ];

        foreach ($colonnes_necessaires as $colonne => $definition) {
            $stmt = $pdo->query("SHOW COLUMNS FROM notifications_validation_bulletin LIKE '$colonne'");
            if (!$stmt->fetch()) {
                echo "<p>Ajout de la colonne $colonne...</p>";
                $pdo->exec("ALTER TABLE notifications_validation_bulletin ADD COLUMN $colonne $definition");
                echo "<p style='color: green;'>✓ Colonne $colonne ajoutée</p>";
            } else {
                echo "<p style='color: green;'>✓ Colonne $colonne existe déjà</p>";
            }
        }

        // Supprimer la contrainte fk_nv_validateur si elle existe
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
                echo "<p style='color: green;'>✓ Contrainte fk_nv_validateur supprimée</p>";
            }
        } catch (PDOException $e) {
            echo "<p style='color: orange;'>⚠ Contrainte fk_nv_validateur non trouvée ou erreur : " . $e->getMessage() . "</p>";
        }
    }

    // Afficher la structure finale
    echo "<hr><h3>Structure actuelle de la table :</h3>";
    $stmt = $pdo->query("DESCRIBE notifications_validation_bulletin");
    echo "<table border='1' cellpadding='5'>";
    echo "<tr><th>Champ</th><th>Type</th><th>Null</th><th>Clé</th><th>Défaut</th></tr>";
    while ($row = $stmt->fetch()) {
        echo "<tr>";
        echo "<td>{$row['Field']}</td>";
        echo "<td>{$row['Type']}</td>";
        echo "<td>{$row['Null']}</td>";
        echo "<td>{$row['Key']}</td>";
        echo "<td>{$row['Default']}</td>";
        echo "</tr>";
    }
    echo "</table>";

    echo "<hr><p style='color: green; font-weight: bold;'>✅ Réparation terminée avec succès !</p>";
    echo "<p><a href='admin_notifications_validation.php'>Aller à la page des notifications</a></p>";

} catch (PDOException $e) {
    echo "<p style='color: red;'>Erreur : " . $e->getMessage() . "</p>";
}
