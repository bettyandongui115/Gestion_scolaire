<?php
// Script pour vérifier et ajouter les colonnes nécessaires à la table chapitres
require_once 'database.php';

echo "Vérification de la table chapitres...\n";

try {
    // Vérifier les colonnes existantes
    $stmt = $pdo->query("SHOW COLUMNS FROM chapitres");
    $colonnes_existantes = $stmt->fetchAll(PDO::FETCH_COLUMN);
    
    echo "Colonnes existantes: " . implode(', ', $colonnes_existantes) . "\n\n";
    
    // Colonnes à ajouter si elles n'existent pas
    $colonnes_ajouter = [
        "envoye_responsable TINYINT(1) DEFAULT 0 COMMENT 'Indique si le chapitre a été envoyé au responsable'",
        "date_envoi_responsable DATETIME NULL COMMENT 'Date d\'envoi au responsable pédagogique'"
    ];
    
    foreach($colonnes_ajouter as $colonne_def) {
        $nom_colonne = explode(' ', $colonne_def)[0];
        
        if(!in_array($nom_colonne, $colonnes_existantes)) {
            try {
                $pdo->exec("ALTER TABLE chapitres ADD COLUMN $colonne_def");
                echo "✅ Colonne '$nom_colonne' ajoutée avec succès\n";
            } catch(PDOException $e) {
                echo "❌ Erreur lors de l'ajout de '$nom_colonne': " . $e->getMessage() . "\n";
            }
        } else {
            echo "ℹ️  La colonne '$nom_colonne' existe déjà\n";
        }
    }
    
    echo "\nVérification terminée avec succès !";
    
} catch(PDOException $e) {
    echo "❌ Erreur: " . $e->getMessage() . "\n";
}
?>