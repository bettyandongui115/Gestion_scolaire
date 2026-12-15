<?php
// mise_a_jour_base_evaluations.php - Script de mise à jour de la base de données pour les évaluations
session_start();

// Vérifier si l'utilisateur est connecté et a les droits d'administration
if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// Vérifier si l'utilisateur a les droits d'administration
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';
$user_id = $_SESSION['user_id'];

$acces_autorise = false;
$roles_autorises = ['DIRECTEUR_ETUDES', 'PROMOTEUR', 'DG', 'DGA'];

if($type_utilisateur == 'utilisateur') {
    $stmt = $pdo->prepare("SELECT r.nom_role FROM utilisateurs u JOIN roles r ON u.id_role = r.id_role WHERE u.id_utilisateur = ?");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch();
    if($role && in_array($role['nom_role'], $roles_autorises)) {
        $acces_autorise = true;
    }
} elseif($type_utilisateur == 'personnel') {
    $stmt = $pdo->prepare("SELECT r.nom_role FROM personnel_administratif p LEFT JOIN roles r ON p.id_role = r.id_role WHERE p.id_personnel = ? AND p.actif = 1");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch();
    if($role && in_array($role['nom_role'], $roles_autorises)) {
        $acces_autorise = true;
    }
}

if(!$acces_autorise) {
    die("Accès refusé. Vous n'avez pas les droits nécessaires pour effectuer cette mise à jour.");
}

$message = '';
$erreur = '';

if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action'])) {
    if($_POST['action'] == 'mettre_a_jour') {
        try {
            // Début de la transaction
            $pdo->beginTransaction();
            
            // 1. Ajouter les champs de validation à la table evaluations
            $sql = "ALTER TABLE evaluations 
                    ADD COLUMN IF NOT EXISTS validee TINYINT(1) DEFAULT 0,
                    ADD COLUMN IF NOT EXISTS date_validation DATETIME,
                    ADD COLUMN IF NOT EXISTS rejetee TINYINT(1) DEFAULT 0,
                    ADD COLUMN IF NOT EXISTS motif_rejet TEXT,
                    ADD COLUMN IF NOT EXISTS date_rejet DATETIME,
                    ADD COLUMN IF NOT EXISTS type_periode ENUM('mensuel', 'trimestriel', 'annuel') DEFAULT 'mensuel',
                    ADD COLUMN IF NOT EXISTS periode_specifique VARCHAR(50)";
            
            // Pour MySQL, on doit utiliser une syntaxe différente
            $checks = [
                "validee" => "SHOW COLUMNS FROM evaluations LIKE 'validee'",
                "date_validation" => "SHOW COLUMNS FROM evaluations LIKE 'date_validation'",
                "rejetee" => "SHOW COLUMNS FROM evaluations LIKE 'rejetee'",
                "motif_rejet" => "SHOW COLUMNS FROM evaluations LIKE 'motif_rejet'",
                "date_rejet" => "SHOW COLUMNS FROM evaluations LIKE 'date_rejet'",
                "type_periode" => "SHOW COLUMNS FROM evaluations LIKE 'type_periode'",
                "periode_specifique" => "SHOW COLUMNS FROM evaluations LIKE 'periode_specifique'"
            ];
            
            foreach($checks as $column => $check_sql) {
                $stmt = $pdo->query($check_sql);
                if($stmt->rowCount() == 0) {
                    // Le champ n'existe pas, on l'ajoute
                    if($column == 'validee') {
                        $pdo->exec("ALTER TABLE evaluations ADD COLUMN validee TINYINT(1) DEFAULT 0");
                    } elseif($column == 'date_validation') {
                        $pdo->exec("ALTER TABLE evaluations ADD COLUMN date_validation DATETIME");
                    } elseif($column == 'rejetee') {
                        $pdo->exec("ALTER TABLE evaluations ADD COLUMN rejetee TINYINT(1) DEFAULT 0");
                    } elseif($column == 'motif_rejet') {
                        $pdo->exec("ALTER TABLE evaluations ADD COLUMN motif_rejet TEXT");
                    } elseif($column == 'date_rejet') {
                        $pdo->exec("ALTER TABLE evaluations ADD COLUMN date_rejet DATETIME");
                    } elseif($column == 'type_periode') {
                        $pdo->exec("ALTER TABLE evaluations ADD COLUMN type_periode ENUM('mensuel', 'trimestriel', 'annuel') DEFAULT 'mensuel'");
                    } elseif($column == 'periode_specifique') {
                        $pdo->exec("ALTER TABLE evaluations ADD COLUMN periode_specifique VARCHAR(50)");
                    }
                }
            }
            
            // 2. Créer une table pour les responsables pédagogiques par cycle si elle n'existe pas
            $stmt = $pdo->query("SHOW TABLES LIKE 'responsables_cycles'");
            if($stmt->rowCount() == 0) {
                $pdo->exec("
                    CREATE TABLE responsables_cycles (
                        id_responsable INT AUTO_INCREMENT PRIMARY KEY,
                        id_personnel INT,
                        cycle VARCHAR(50) NOT NULL,
                        date_affectation DATE DEFAULT CURRENT_DATE,
                        actif TINYINT(1) DEFAULT 1,
                        FOREIGN KEY (id_personnel) REFERENCES personnel_administratif(id_personnel)
                    )
                ");
            }
            
            // 3. Mettre à jour la table enseignants pour inclure le cycle si nécessaire
            $stmt = $pdo->query("SHOW COLUMNS FROM enseignants LIKE 'cycle'");
            if($stmt->rowCount() == 0) {
                $pdo->exec("ALTER TABLE enseignants ADD COLUMN cycle VARCHAR(50)");
            }
            
            // Valider la transaction
            $pdo->commit();
            
            $message = "Mise à jour de la base de données effectuée avec succès !";
            
        } catch(PDOException $e) {
            $pdo->rollBack();
            $erreur = "Erreur lors de la mise à jour : " . $e->getMessage();
        }
    }
}

// Vérifier l'état actuel de la base de données
$column_checks = [];
$columns_to_check = ['validee', 'date_validation', 'rejetee', 'motif_rejet', 'date_rejet', 'type_periode', 'periode_specifique'];

foreach($columns_to_check as $column) {
    $stmt = $pdo->query("SHOW COLUMNS FROM evaluations LIKE '$column'");
    $column_checks[$column] = $stmt->rowCount() > 0;
}

$table_exists = false;
$stmt = $pdo->query("SHOW TABLES LIKE 'responsables_cycles'");
$table_exists = $stmt->rowCount() > 0;
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mise à jour Base de Données - Évaluations</title>
    
    <link href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.0/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    
    <style>
        :root {
            --primary: #4A6CF7;
            --navy: #1A2A3A;
            --white: #FFFFFF;
            --gray-light: #F8F9FA;
            --gray: #A0AEC0;
            --text-dark: #2D3748;
            --success: #48BB78;
            --danger: #FC8181;
        }
        
        * { margin: 0; padding: 0; box-sizing: border-box; }
        
        body {
            font-family: 'Inter', sans-serif;
            background: var(--gray-light);
            min-height: 100vh;
        }
        
        .container-custom {
            max-width: 1000px;
            margin: 0 auto;
            padding: 24px;
        }
        
        .header {
            background: white;
            border-radius: 16px;
            padding: 24px;
            margin-bottom: 24px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.04);
        }
        
        .card-custom {
            background: white;
            border-radius: 16px;
            padding: 24px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.04);
            margin-bottom: 24px;
        }
        
        .status-item {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 12px 0;
            border-bottom: 1px solid #f1f3f5;
        }
        
        .status-item:last-child {
            border-bottom: none;
        }
        
        .status-badge {
            padding: 6px 12px;
            border-radius: 20px;
            font-size: 0.8rem;
            font-weight: 600;
        }
        
        .status-badge.ok {
            background: #E6F7E6;
            color: var(--success);
        }
        
        .status-badge.ko {
            background: #FDE8E8;
            color: var(--danger);
        }
        
        .btn-primary-custom {
            background: var(--primary);
            border: none;
            padding: 12px 24px;
            border-radius: 10px;
            font-weight: 600;
            transition: all 0.3s ease;
        }
        
        .btn-primary-custom:hover {
            background: #3B5998;
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(74, 108, 247, 0.3);
        }
        
        .alert-custom {
            border-radius: 12px;
            border: none;
        }
    </style>
</head>
<body>

<div class="container-custom">
    <!-- Header -->
    <div class="header">
        <h4 style="color: var(--navy); font-weight: 700;">
            <i class="fas fa-database" style="color: var(--primary);"></i> Mise à jour de la Base de Données
        </h4>
        <p style="color: var(--gray); margin: 4px 0 0;">
            Ajout des fonctionnalités de gestion des évaluations et de validation des notes
        </p>
    </div>

    <!-- Messages -->
    <?php if($message): ?>
    <div class="alert alert-success alert-custom">
        <i class="fas fa-check-circle"></i> <?= $message ?>
    </div>
    <?php endif; ?>
    
    <?php if($erreur): ?>
    <div class="alert alert-danger alert-custom">
        <i class="fas fa-exclamation-circle"></i> <?= $erreur ?>
    </div>
    <?php endif; ?>

    <!-- État actuel -->
    <div class="card-custom">
        <h6 style="color: var(--navy); font-weight: 700; margin-bottom: 16px;">
            <i class="fas fa-info-circle" style="color: var(--primary);"></i> État actuel de la base de données
        </h6>
        
        <div class="status-item">
            <span>Champ 'validee' dans evaluations</span>
            <span class="status-badge <?= $column_checks['validee'] ? 'ok' : 'ko' ?>">
                <?= $column_checks['validee'] ? 'Présent' : 'Absent' ?>
            </span>
        </div>
        <div class="status-item">
            <span>Champ 'date_validation' dans evaluations</span>
            <span class="status-badge <?= $column_checks['date_validation'] ? 'ok' : 'ko' ?>">
                <?= $column_checks['date_validation'] ? 'Présent' : 'Absent' ?>
            </span>
        </div>
        <div class="status-item">
            <span>Champ 'rejetee' dans evaluations</span>
            <span class="status-badge <?= $column_checks['rejetee'] ? 'ok' : 'ko' ?>">
                <?= $column_checks['rejetee'] ? 'Présent' : 'Absent' ?>
            </span>
        </div>
        <div class="status-item">
            <span>Champ 'motif_rejet' dans evaluations</span>
            <span class="status-badge <?= $column_checks['motif_rejet'] ? 'ok' : 'ko' ?>">
                <?= $column_checks['motif_rejet'] ? 'Présent' : 'Absent' ?>
            </span>
        </div>
        <div class="status-item">
            <span>Champ 'date_rejet' dans evaluations</span>
            <span class="status-badge <?= $column_checks['date_rejet'] ? 'ok' : 'ko' ?>">
                <?= $column_checks['date_rejet'] ? 'Présent' : 'Absent' ?>
            </span>
        </div>
        <div class="status-item">
            <span>Champ 'type_periode' dans evaluations</span>
            <span class="status-badge <?= $column_checks['type_periode'] ? 'ok' : 'ko' ?>">
                <?= $column_checks['type_periode'] ? 'Présent' : 'Absent' ?>
            </span>
        </div>
        <div class="status-item">
            <span>Champ 'periode_specifique' dans evaluations</span>
            <span class="status-badge <?= $column_checks['periode_specifique'] ? 'ok' : 'ko' ?>">
                <?= $column_checks['periode_specifique'] ? 'Présent' : 'Absent' ?>
            </span>
        </div>
        <div class="status-item">
            <span>Table 'responsables_cycles'</span>
            <span class="status-badge <?= $table_exists ? 'ok' : 'ko' ?>">
                <?= $table_exists ? 'Présente' : 'Absente' ?>
            </span>
        </div>
    </div>

    <!-- Actions -->
    <div class="card-custom">
        <h6 style="color: var(--navy); font-weight: 700; margin-bottom: 16px;">
            <i class="fas fa-cogs" style="color: var(--primary);"></i> Actions
        </h6>
        
        <form method="POST">
            <input type="hidden" name="action" value="mettre_a_jour">
            
            <div class="alert alert-info">
                <i class="fas fa-info-circle"></i> 
                Cette mise à jour va ajouter les champs nécessaires à la gestion des évaluations par période (mensuel, trimestriel, annuel) 
                ainsi que le système de validation des notes par le Directeur des études.
            </div>
            
            <button type="submit" class="btn btn-primary-custom" onclick="return confirm('Êtes-vous sûr de vouloir effectuer cette mise à jour ?')">
                <i class="fas fa-database"></i> Effectuer la mise à jour
            </button>
        </form>
    </div>

    <!-- Informations -->
    <div class="card-custom">
        <h6 style="color: var(--navy); font-weight: 700; margin-bottom: 16px;">
            <i class="fas fa-list" style="color: var(--primary);"></i> Modifications prévues
        </h6>
        
        <ul style="color: var(--text-dark); padding-left: 20px;">
            <li style="margin-bottom: 8px;">Ajout du champ <code>validee</code> pour marquer les évaluations comme validées</li>
            <li style="margin-bottom: 8px;">Ajout du champ <code>date_validation</code> pour enregistrer la date de validation</li>
            <li style="margin-bottom: 8px;">Ajout du champ <code>rejetee</code> pour marquer les évaluations comme rejetées</li>
            <li style="margin-bottom: 8px;">Ajout du champ <code>motif_rejet</code> pour expliquer le motif du rejet</li>
            <li style="margin-bottom: 8px;">Ajout du champ <code>date_rejet</code> pour enregistrer la date de rejet</li>
            <li style="margin-bottom: 8px;">Ajout du champ <code>type_periode</code> pour spécifier le type (mensuel, trimestriel, annuel)</li>
            <li style="margin-bottom: 8px;">Ajout du champ <code>periode_specifique</code> pour préciser la période (mois, trimestre, etc.)</li>
            <li style="margin-bottom: 8px;">Création de la table <code>responsables_cycles</code> pour gérer les responsables pédagogiques par cycle</li>
            <li style="margin-bottom: 8px;">Ajout du champ <code>cycle</code> dans la table enseignants si nécessaire</li>
        </ul>
    </div>
</div>

</body>
</html>