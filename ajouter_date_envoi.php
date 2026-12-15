<?php
require_once 'database.php';

try {
    $pdo->exec("ALTER TABLE bulletin_lecture ADD COLUMN date_envoi DATETIME NULL AFTER date_renvoi");
    echo "Colonne date_envoi ajoutée avec succès à la table bulletin_lecture";
} catch (PDOException $e) {
    if (strpos($e->getMessage(), 'Duplicate column name') !== false) {
        echo "La colonne date_envoi existe déjà dans la table bulletin_lecture";
    } else {
        echo "Erreur lors de l'ajout de la colonne : " . $e->getMessage();
    }
}
?>