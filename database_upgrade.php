<?php
// ============================================================
// SCRIPT D'EXÉCUTION DES MISES À JOUR DE LA BASE DE DONNÉES
// ============================================================

session_start();

// Vérifier si l'utilisateur est connecté et autorisé
if(!isset($_SESSION['user_id'])) {
    die("❌ Accès refusé. Vous devez être connecté.");
}

require_once 'database.php';

// Vérifier si l'utilisateur a les droits administratifs
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';

// Seuls les rôles administratifs peuvent exécuter ce script
$roles_autorises = ['PROMOTEUR', 'DG', 'DGA', 'DAF', 'ADMIN'];
if(!in_array($role_nom, $roles_autorises)) {
    die("❌ Accès refusé. Droits insuffisants.");
}

// Lire le fichier SQL
$sql_file = __DIR__ . '/database_upgrade.sql';
if (!file_exists($sql_file)) {
    die("❌ Fichier SQL introuvable : $sql_file");
}

$sql_content = file_get_contents($sql_file);

// Diviser le SQL en instructions individuelles
$statements = explode(';', $sql_content);

$success_count = 0;
$error_count = 0;
$errors = [];

foreach ($statements as $statement) {
    $statement = trim($statement);
    
    // Ignorer les commentaires et les instructions vides
    if (empty($statement) || 
        strpos($statement, '--') === 0 || 
        strpos($statement, '/*') === 0 ||
        strpos($statement, 'DELIMITER') === 0) {
        continue;
    }
    
    try {
        $pdo->exec($statement);
        $success_count++;
    } catch (PDOException $e) {
        // Ignorer les erreurs de "already exists" ou de duplicate
        if (strpos($e->getMessage(), 'already exists') !== false || 
            strpos($e->getMessage(), 'Duplicate') !== false) {
            $success_count++;
        } else {
            $error_count++;
            $errors[] = $e->getMessage();
        }
    }
}

// Afficher le résultat
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mise à jour de la base de données - CSHA</title>
    <link href="unified_style.css" rel="stylesheet">
</head>
<body>
    <div class="main" style="margin-left: 0; padding: 40px;">
        <div class="table-container" style="max-width: 800px; margin: 0 auto; padding: 30px;">
            <h1 style="text-align: center; margin-bottom: 30px; color: var(--primary);">
                <i class="fas fa-database"></i> Mise à jour de la base de données
            </h1>
            
            <?php if ($error_count === 0): ?>
                <div class="alert alert-success">
                    <i class="fas fa-check-circle"></i>
                    <strong>✅ Succès !</strong> La mise à jour de la base de données a été effectuée avec succès.
                </div>
                
                <div class="info-box" style="margin-bottom: 20px;">
                    <strong>Statistiques :</strong>
                    <ul style="margin-top: 10px; margin-left: 20px;">
                        <li>Instructions exécutées : <?= $success_count ?></li>
                        <li>Erreurs : <?= $error_count ?></li>
                    </ul>
                </div>
                
                <div class="alert alert-info">
                    <i class="fas fa-info-circle"></i>
                    <strong>Nouvelles fonctionnalités ajoutées :</strong>
                    <ul style="margin-top: 10px; margin-left: 20px;">
                        <li>✅ Rubriques de frais (scolarité, cantine, transport, etc.)</li>
                        <li>✅ Système de reçus électroniques</li>
                        <li>✅ Gestion des dépenses</li>
                        <li>✅ Rubriques de dépenses</li>
                        <li>✅ Fournisseurs</li>
                        <li>✅ Notifications pour les parents</li>
                    </ul>
                </div>
                
                <div style="text-align: center; margin-top: 30px;">
                    <a href="admin.php" class="btn btn-add">
                        <i class="fas fa-arrow-left"></i> Retour au tableau de bord
                    </a>
                </div>
            <?php else: ?>
                <div class="alert alert-error">
                    <i class="fas fa-exclamation-triangle"></i>
                    <strong>⚠️ Erreurs détectées</strong>
                </div>
                
                <div class="info-box" style="margin-bottom: 20px;">
                    <strong>Statistiques :</strong>
                    <ul style="margin-top: 10px; margin-left: 20px;">
                        <li>Instructions exécutées : <?= $success_count ?></li>
                        <li>Erreurs : <?= $error_count ?></li>
                    </ul>
                </div>
                
                <div class="alert alert-warning">
                    <strong>Erreurs détaillées :</strong>
                    <ul style="margin-top: 10px; margin-left: 20px;">
                        <?php foreach ($errors as $error): ?>
                            <li><?= htmlspecialchars($error) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                
                <div style="text-align: center; margin-top: 30px;">
                    <a href="database_upgrade.php" class="btn btn-search">
                        <i class="fas fa-redo"></i> Réessayer
                    </a>
                    <a href="admin.php" class="btn btn-add">
                        <i class="fas fa-arrow-left"></i> Retour au tableau de bord
                    </a>
                </div>
            <?php endif; ?>
        </div>
    </div>
</body>
</html>