<?php
// check_notifications.php - Script de diagnostic pour les notifications
require_once 'database.php';

echo "<h2>Diagnostic du système de notifications</h2>";
echo "<hr>";

// 1. Vérifier si la table notifications_validation_bulletin existe
echo "<h3>1. Vérification de la table notifications_validation_bulletin</h3>";
try {
    $stmt = $pdo->query("SHOW TABLES LIKE 'notifications_validation_bulletin'");
    if ($stmt->fetch()) {
        echo "<p style='color: green;'>✓ La table notifications_validation_bulletin existe</p>";
        
        // Compter les notifications
        $stmt = $pdo->query("SELECT COUNT(*) as total FROM notifications_validation_bulletin");
        $total = $stmt->fetch()['total'];
        echo "<p>Total de notifications : $total</p>";
        
        // Compter les non lues
        $stmt = $pdo->query("SELECT COUNT(*) as total FROM notifications_validation_bulletin WHERE lu_par_directeur_etudes = 0");
        $non_lues = $stmt->fetch()['total'];
        echo "<p>Notifications non lues : $non_lues</p>";
        
        // Afficher les notifications si elles existent
        if ($total > 0) {
            echo "<h4>Dernières notifications :</h4>";
            $stmt = $pdo->query("SELECT * FROM notifications_validation_bulletin ORDER BY date_validation DESC LIMIT 5");
            $notifications = $stmt->fetchAll();
            echo "<table border='1' cellpadding='5'>";
            echo "<tr><th>ID</th><th>Élève</th><th>Classe</th><th>Type</th><th>Action</th><th>Date</th><th>Lu</th></tr>";
            foreach ($notifications as $n) {
                echo "<tr>";
                echo "<td>{$n['id_notification']}</td>";
                echo "<td>{$n['eleve_prenom']} {$n['eleve_nom']}</td>";
                echo "<td>{$n['classe_libelle']}</td>";
                echo "<td>{$n['type_bulletin']}</td>";
                echo "<td>{$n['action_validation']}</td>";
                echo "<td>{$n['date_validation']}</td>";
                echo "<td>" . ($n['lu_par_directeur_etudes'] ? 'Oui' : 'Non') . "</td>";
                echo "</tr>";
            }
            echo "</table>";
        }
    } else {
        echo "<p style='color: red;'>✗ La table notifications_validation_bulletin N'EXISTE PAS</p>";
        echo "<p><strong>Solution :</strong> Exécutez la migration : <a href='migration_validation_bulletins.php'>migration_validation_bulletins.php</a></p>";
    }
} catch (PDOException $e) {
    echo "<p style='color: red;'>Erreur : " . $e->getMessage() . "</p>";
}

echo "<hr>";

// 2. Vérifier la table bulletin_validation
echo "<h3>2. Vérification de la table bulletin_validation</h3>";
try {
    $stmt = $pdo->query("SHOW TABLES LIKE 'bulletin_validation'");
    if ($stmt->fetch()) {
        echo "<p style='color: green;'>✓ La table bulletin_validation existe</p>";
        
        // Compter les bulletins par statut
        $stmt = $pdo->query("SELECT statut_validation, COUNT(*) as total FROM bulletin_validation GROUP BY statut_validation");
        echo "<h4>Répartition par statut :</h4>";
        echo "<ul>";
        while ($row = $stmt->fetch()) {
            echo "<li>{$row['statut_validation']} : {$row['total']}</li>";
        }
        echo "</ul>";
    } else {
        echo "<p style='color: red;'>✗ La table bulletin_validation N'EXISTE PAS</p>";
    }
} catch (PDOException $e) {
    echo "<p style='color: red;'>Erreur : " . $e->getMessage() . "</p>";
}

echo "<hr>";

// 3. Vérifier la table bulletins
echo "<h3>3. Vérification de la table bulletins</h3>";
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM bulletins LIKE 'statut_workflow'");
    if ($stmt->fetch()) {
        echo "<p style='color: green;'>✓ Le champ statut_workflow existe dans la table bulletins</p>";
        
        // Compter les bulletins par statut
        $stmt = $pdo->query("SELECT statut_workflow, COUNT(*) as total FROM bulletins GROUP BY statut_workflow");
        echo "<h4>Répartition par statut :</h4>";
        echo "<ul>";
        while ($row = $stmt->fetch()) {
            echo "<li>{$row['statut_workflow']} : {$row['total']}</li>";
        }
        echo "</ul>";
    } else {
        echo "<p style='color: red;'>✗ Le champ statut_workflow N'EXISTE PAS dans la table bulletins</p>";
    }
} catch (PDOException $e) {
    echo "<p style='color: red;'>Erreur : " . $e->getMessage() . "</p>";
}

echo "<hr>";
echo "<p><a href='admin_directeur_etudes.php'>Retour au tableau de bord du Directeur des Études</a></p>";
