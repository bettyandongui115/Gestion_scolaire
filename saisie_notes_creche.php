<?php
// saisie_notes_creche.php - Saisie d'observations Crèche
session_start();

// Vérifier si l'utilisateur est connecté
if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// ===== DÉTERMINER LE TYPE D'UTILISATEUR =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';
$user_id = $_SESSION['user_id'];

// Si c'est un enseignant connecté via la table enseignants
if($type_utilisateur == 'enseignant') {
    $stmt = $pdo->prepare("SELECT * FROM enseignants WHERE id_enseignant = ?");
    $stmt->execute([$user_id]);
    $enseignant = $stmt->fetch();
    
    if(!$enseignant || $enseignant['actif'] != 1) {
        header('Location: logout.php');
        exit;
    }
    
    $enseignant_data = $enseignant;
} else {
    // Utilisateur standard
    $stmt = $pdo->prepare("SELECT * FROM enseignants WHERE id_utilisateur = ?");
    $stmt->execute([$user_id]);
    $enseignant_data = $stmt->fetch();
}

// ===== TRAITEMENT DU FORMULAIRE =====
$message = '';
$erreur = '';

if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action'])) {
    if($_POST['action'] == 'saisir_observations') {
        $id_classe = (int)$_POST['id_classe'];
        $id_matiere = (int)$_POST['id_matiere'];
        $date_evaluation = $_POST['date_evaluation'];
        $observations = $_POST['observations'] ?? [];
        
        if(empty($id_classe) || empty($id_matiere) || empty($date_evaluation)) {
            $erreur = 'Veuillez remplir tous les champs obligatoires.';
        } else {
            try {
                // Créer l'évaluation
                $stmt = $pdo->prepare("
                    INSERT INTO evaluations (id_classe, id_matiere, libelle, date_evaluation, coefficient)
                    VALUES (?, ?, 'Observation Crèche', ?, 1)
                ");
                $stmt->execute([$id_classe, $id_matiere, $date_evaluation]);
                $id_evaluation = $pdo->lastInsertId();
                
                // Insérer les observations pour chaque enfant
                foreach($observations as $id_eleve => $observation) {
                    // Convertir l'observation en note numérique pour la base de données
                    // Éveillé = 15, En développement = 10, À observer = 5
                    $note_numeric = match($observation) {
                        'eveille' => 15,
                        'developpement' => 10,
                        'observer' => 5,
                        default => 10
                    };
                    
                    $stmt = $pdo->prepare("
                        INSERT INTO notes (id_eleve, id_evaluation, note, commentaire)
                        VALUES (?, ?, ?, ?)
                    ");
                    $stmt->execute([$id_eleve, $id_evaluation, $note_numeric, $observation]);
                }
                
                $message = 'Observations enregistrées avec succès !';
            } catch(PDOException $e) {
                $erreur = 'Erreur lors de l\'enregistrement : ' . $e->getMessage();
            }
        }
    }
}

// ===== RÉCUPÉRER LES DONNÉES =====
// Classes crèche de l'enseignant
$stmt = $pdo->prepare("
    SELECT DISTINCT c.id_classe, c.libelle, n.libelle as niveau
    FROM matieres_classes mc
    JOIN classes c ON mc.id_classe = c.id_classe
    JOIN niveaux n ON c.id_niveau = n.id_niveau
    WHERE mc.id_enseignant = ? 
    AND (n.libelle LIKE '%CRÈCHE%' OR n.libelle LIKE '%CRECHE%' OR n.libelle LIKE '%BÉBÉ%' OR n.libelle LIKE '%BEBE%')
    ORDER BY n.libelle, c.libelle
");
$stmt->execute([$enseignant_data['id_enseignant'] ?? 0]);
$classes_creche = $stmt->fetchAll();

// Matières disponibles
$stmt = $pdo->prepare("
    SELECT DISTINCT m.id_matiere, m.libelle
    FROM matieres_classes mc
    JOIN matieres m ON mc.id_matiere = m.id_matiere
    WHERE mc.id_enseignant = ?
    ORDER BY m.libelle
");
$stmt->execute([$enseignant_data['id_enseignant'] ?? 0]);
$matieres = $stmt->fetchAll();

// Enfants de la classe sélectionnée
$enfants = [];
if(isset($_GET['id_classe']) && !empty($_GET['id_classe'])) {
    $id_classe = (int)$_GET['id_classe'];
    $stmt = $pdo->prepare("
        SELECT e.id_eleve, e.nom, e.prenom, e.matricule
        FROM eleves e
        JOIN inscriptions i ON e.id_eleve = i.id_eleve
        WHERE i.id_classe = ? AND e.statut = 'ACTIF'
        ORDER BY e.nom, e.prenom
    ");
    $stmt->execute([$id_classe]);
    $enfants = $stmt->fetchAll();
}

// Année scolaire active
$stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1");
$annee_active = $stmt->fetch();
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Saisie d'observations Crèche - Centre Scolaire Henri Asnath</title>
    
    <link href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.0/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    
    <style>
        :root {
            --primary: #9C27B0;
            --primary-light: #F3E5F5;
            --navy: #1A2A3A;
            --white: #FFFFFF;
            --gray-light: #F8F9FA;
            --gray: #A0AEC0;
            --text-dark: #2D3748;
            --success: #48BB78;
            --danger: #FC8181;
            --warning: #F6AD55;
        }
        
        * { margin: 0; padding: 0; box-sizing: border-box; }
        
        body {
            font-family: 'Inter', sans-serif;
            background: var(--gray-light);
            min-height: 100vh;
        }
        
        .container-custom {
            max-width: 1200px;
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
        
        .cycle-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 8px 16px;
            background: var(--primary-light);
            color: var(--primary);
            border-radius: 20px;
            font-size: 0.85rem;
            font-weight: 600;
        }
        
        .observation-badge {
            padding: 8px 16px;
            border-radius: 20px;
            font-size: 0.85rem;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s ease;
            border: 2px solid transparent;
        }
        
        .observation-badge:hover {
            transform: scale(1.05);
        }
        
        .observation-badge.eveille {
            background: #E6F7E6;
            color: var(--success);
        }
        
        .observation-badge.developpement {
            background: #FEF3E2;
            color: var(--warning);
        }
        
        .observation-badge.observer {
            background: #FDE8E8;
            color: var(--danger);
        }
        
        .observation-badge.selected {
            border-color: var(--navy);
            box-shadow: 0 2px 8px rgba(0,0,0,0.1);
        }
        
        .eleve-row {
            border-bottom: 1px solid #f1f3f5;
            padding: 16px 0;
        }
        
        .eleve-row:last-child {
            border-bottom: none;
        }
        
        .eleve-info {
            display: flex;
            align-items: center;
            gap: 12px;
        }
        
        .eleve-avatar {
            width: 40px;
            height: 40px;
            border-radius: 50%;
            background: var(--primary);
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 700;
            color: white;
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
            background: #7B1FA2;
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(156, 39, 176, 0.3);
        }
        
        .alert-custom {
            border-radius: 12px;
            border: none;
        }
        
        .back-link {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            color: var(--gray);
            text-decoration: none;
            font-weight: 500;
            margin-bottom: 16px;
        }
        
        .back-link:hover {
            color: var(--primary);
        }
    </style>
</head>
<body>

<div class="container-custom">
    <!-- Header -->
    <div class="header">
        <a href="admin_enseignant_dashboard_creche.php" class="back-link">
            <i class="fas fa-arrow-left"></i> Retour au tableau de bord
        </a>
        
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h4 style="color: var(--navy); font-weight: 700;">
                    <i class="fas fa-baby" style="color: var(--primary);"></i> Saisie d'observations Crèche
                </h4>
                <p style="color: var(--gray); margin: 4px 0 0;">
                    Enregistrer les observations et le développement des enfants
                </p>
            </div>
            <div class="cycle-badge">
                <i class="fas fa-baby"></i> Cycle Crèche
            </div>
        </div>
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

    <!-- Formulaire de sélection -->
    <div class="card-custom">
        <h6 style="color: var(--navy); font-weight: 700; margin-bottom: 16px;">
            <i class="fas fa-filter" style="color: var(--primary);"></i> Sélection de la classe
        </h6>
        
        <form method="GET" class="row g-3">
            <div class="col-md-6">
                <label class="form-label">Classe crèche</label>
                <select name="id_classe" class="form-select" required onchange="this.form.submit()">
                    <option value="">-- Sélectionner une classe --</option>
                    <?php foreach($classes_creche as $classe): ?>
                    <option value="<?= $classe['id_classe'] ?>" <?= (isset($_GET['id_classe']) && $_GET['id_classe'] == $classe['id_classe']) ? 'selected' : '' ?>>
                        <?= htmlspecialchars($classe['libelle']) ?> (<?= htmlspecialchars($classe['niveau']) ?>)
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
        </form>
    </div>

    <!-- Formulaire de saisie des observations -->
    <?php if(count($enfants) > 0): ?>
    <div class="card-custom">
        <h6 style="color: var(--navy); font-weight: 700; margin-bottom: 16px;">
            <i class="fas fa-star" style="color: var(--primary);"></i> Saisie des observations
        </h6>
        
        <form method="POST">
            <input type="hidden" name="action" value="saisir_observations">
            <input type="hidden" name="id_classe" value="<?= $_GET['id_classe'] ?>">
            
            <div class="row g-3 mb-4">
                <div class="col-md-6">
                    <label class="form-label">Activité / Domaine</label>
                    <select name="id_matiere" class="form-select" required>
                        <option value="">-- Sélectionner une activité --</option>
                        <?php foreach($matieres as $matiere): ?>
                        <option value="<?= $matiere['id_matiere'] ?>"><?= htmlspecialchars($matiere['libelle']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-6">
                    <label class="form-label">Date de l'observation</label>
                    <input type="date" name="date_evaluation" class="form-control" required value="<?= date('Y-m-d') ?>">
                </div>
            </div>

            <!-- Liste des enfants -->
            <div class="mb-4">
                <h6 style="color: var(--navy); font-weight: 600; margin-bottom: 12px;">Enfants</h6>
                
                <?php foreach($enfants as $enfant): ?>
                <div class="eleve-row">
                    <div class="eleve-info">
                        <div class="eleve-avatar">
                            <?= strtoupper(substr($enfant['prenom'], 0, 1) . substr($enfant['nom'], 0, 1)) ?>
                        </div>
                        <div>
                            <strong><?= htmlspecialchars($enfant['prenom'] . ' ' . $enfant['nom']) ?></strong>
                            <div style="font-size: 0.85rem; color: var(--gray);">
                                <?= htmlspecialchars($enfant['matricule']) ?>
                            </div>
                        </div>
                    </div>
                    
                    <div class="mt-3">
                        <label class="form-label" style="font-size: 0.85rem; color: var(--gray);">Observation</label>
                        <div class="d-flex gap-2 flex-wrap">
                            <input type="radio" name="observations[<?= $enfant['id_eleve'] ?>]" value="eveille" id="obs_<?= $enfant['id_eleve'] ?>_eveille" class="d-none" required>
                            <label for="obs_<?= $enfant['id_eleve'] ?>_eveille" class="observation-badge eveille" onclick="selectObservation(this)">
                                <i class="fas fa-star"></i> Éveillé
                            </label>
                            
                            <input type="radio" name="observations[<?= $enfant['id_eleve'] ?>]" value="developpement" id="obs_<?= $enfant['id_eleve'] ?>_developpement" class="d-none">
                            <label for="obs_<?= $enfant['id_eleve'] ?>_developpement" class="observation-badge developpement" onclick="selectObservation(this)">
                                <i class="fas fa-chart-line"></i> En développement
                            </label>
                            
                            <input type="radio" name="observations[<?= $enfant['id_eleve'] ?>]" value="observer" id="obs_<?= $enfant['id_eleve'] ?>_observer" class="d-none">
                            <label for="obs_<?= $enfant['id_eleve'] ?>_observer" class="observation-badge observer" onclick="selectObservation(this)">
                                <i class="fas fa-eye"></i> À observer
                            </label>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>

            <div class="text-end">
                <button type="submit" class="btn btn-primary-custom">
                    <i class="fas fa-save"></i> Enregistrer les observations
                </button>
            </div>
        </form>
    </div>
    <?php elseif(isset($_GET['id_classe'])): ?>
    <div class="card-custom text-center py-4">
        <i class="fas fa-baby" style="font-size: 2rem; color: var(--gray);"></i>
        <p class="mt-2 mb-0 text-muted">Aucun enfant dans cette classe</p>
    </div>
    <?php endif; ?>
</div>

<script>
function selectObservation(label) {
    // Désélectionner tous les badges du même groupe
    const groupName = label.getAttribute('for').split('_')[1];
    const badges = document.querySelectorAll(`[for^="obs_${groupName}_"]`);
    badges.forEach(badge => badge.classList.remove('selected'));
    
    // Sélectionner le badge cliqué
    label.classList.add('selected');
}

// Sélectionner automatiquement les badges déjà cochés au chargement
document.addEventListener('DOMContentLoaded', function() {
    const checkedRadios = document.querySelectorAll('input[type="radio"]:checked');
    checkedRadios.forEach(radio => {
        const label = document.querySelector(`[for="${radio.id}"]`);
        if(label) {
            label.classList.add('selected');
        }
    });
});
</script>

</body>
</html>