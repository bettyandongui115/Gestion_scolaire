<?php
// saisie_notes.php - Saisie de notes dynamique selon le cycle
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

// ===== DÉTERMINER LE CYCLE DE L'ENSEIGNANT =====
$cycle_enseignant = null;
$cycle_libelle = '';
$cycle_couleur = '';
$cycle_icone = '';

// Récupérer les classes de l'enseignant pour déterminer son cycle
$stmt = $pdo->prepare("
    SELECT DISTINCT n.libelle as niveau_libelle
    FROM matieres_classes mc
    JOIN classes c ON mc.id_classe = c.id_classe
    JOIN niveaux n ON c.id_niveau = n.id_niveau
    WHERE mc.id_enseignant = ?
    LIMIT 1
");
$stmt->execute([$enseignant_data['id_enseignant'] ?? 0]);
$niveau_enseignant = $stmt->fetch();

if($niveau_enseignant) {
    $libelle = strtolower($niveau_enseignant['niveau_libelle']);
    
    if(strpos($libelle, 'crèche') !== false || strpos($libelle, 'creche') !== false || strpos($libelle, 'bébé') !== false || strpos($libelle, 'bebe') !== false) {
        $cycle_enseignant = 'creche';
        $cycle_libelle = 'Crèche';
        $cycle_couleur = '#9C27B0';
        $cycle_icone = 'fa-baby';
    } elseif(strpos($libelle, 'préscolaire') !== false || strpos($libelle, 'prescolaire') !== false || strpos($libelle, 'maternelle') !== false) {
        $cycle_enseignant = 'prescolaire';
        $cycle_libelle = 'Préscolaire';
        $cycle_couleur = '#FF6B6B';
        $cycle_icone = 'fa-child';
    } elseif(strpos($libelle, 'collège') !== false || strpos($libelle, 'college') !== false || preg_match('/^(6e|5e|4e|3e|6ème|5ème|4ème|3ème)\b/iu', $niveau_enseignant['niveau_libelle'])) {
        $cycle_enseignant = 'college';
        $cycle_libelle = 'Collège';
        $cycle_couleur = '#2196F3';
        $cycle_icone = 'fa-university';
    } else {
        $cycle_enseignant = 'primaire';
        $cycle_libelle = 'Primaire';
        $cycle_couleur = '#4CAF50';
        $cycle_icone = 'fa-book-reader';
    }
}

// Si aucun cycle détecté, utiliser primaire par défaut
if(!$cycle_enseignant) {
    $cycle_enseignant = 'primaire';
    $cycle_libelle = 'Primaire';
    $cycle_couleur = '#4CAF50';
    $cycle_icone = 'fa-book-reader';
}

// ===== TRAITEMENT DU FORMULAIRE =====
$message = '';
$erreur = '';

if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action'])) {
    if($_POST['action'] == 'saisir') {
        $id_classe = (int)$_POST['id_classe'];
        $id_matiere = (int)$_POST['id_matiere'];
        $date_evaluation = $_POST['date_evaluation'];
        
        if($cycle_enseignant == 'creche' || $cycle_enseignant == 'prescolaire') {
            // Système d'observations
            $observations = $_POST['observations'] ?? [];
            
            if(empty($id_classe) || empty($id_matiere) || empty($date_evaluation)) {
                $erreur = 'Veuillez remplir tous les champs obligatoires.';
            } else {
                try {
                    // Créer l'évaluation
                    $stmt = $pdo->prepare("
                        INSERT INTO evaluations (id_classe, id_matiere, libelle, date_evaluation, coefficient)
                        VALUES (?, ?, 'Observation', ?, 1)
                    ");
                    $stmt->execute([$id_classe, $id_matiere, $date_evaluation]);
                    $id_evaluation = $pdo->lastInsertId();
                    
                    // Insérer les observations
                    foreach($observations as $id_eleve => $observation) {
                        if($cycle_enseignant == 'creche') {
                            $note_numeric = match($observation) {
                                'eveille' => 15,
                                'developpement' => 10,
                                'observer' => 5,
                                default => 10
                            };
                        } else {
                            // Préscolaire
                            $note_numeric = match($observation) {
                                'acquis' => 15,
                                'en_cours' => 10,
                                'non_acquis' => 5,
                                default => 10
                            };
                        }
                        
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
        } else {
            // Système de notes chiffrées
            $libelle_evaluation = trim($_POST['libelle_evaluation']);
            $coefficient = (float)$_POST['coefficient'];
            $notes = $_POST['notes'] ?? [];
            $commentaires = $_POST['commentaires'] ?? [];
            
            if(empty($id_classe) || empty($id_matiere) || empty($date_evaluation) || empty($libelle_evaluation)) {
                $erreur = 'Veuillez remplir tous les champs obligatoires.';
            } elseif($coefficient <= 0) {
                $erreur = 'Le coefficient doit être supérieur à 0.';
            } else {
                try {
                    // Créer l'évaluation
                    $stmt = $pdo->prepare("
                        INSERT INTO evaluations (id_classe, id_matiere, libelle, date_evaluation, coefficient)
                        VALUES (?, ?, ?, ?, ?)
                    ");
                    $stmt->execute([$id_classe, $id_matiere, $libelle_evaluation, $date_evaluation, $coefficient]);
                    $id_evaluation = $pdo->lastInsertId();
                    
                    // Insérer les notes
                    foreach($notes as $id_eleve => $note) {
                        $note = (float)$note;
                        $commentaire = trim($commentaires[$id_eleve] ?? '');
                        
                        if($note >= 0 && $note <= 20) {
                            $stmt = $pdo->prepare("
                                INSERT INTO notes (id_eleve, id_evaluation, note, commentaire)
                                VALUES (?, ?, ?, ?)
                            ");
                            $stmt->execute([$id_eleve, $id_evaluation, $note, $commentaire ?: null]);
                        }
                    }
                    
                    $message = 'Notes enregistrées avec succès !';
                } catch(PDOException $e) {
                    $erreur = 'Erreur lors de l\'enregistrement : ' . $e->getMessage();
                }
            }
        }
    }
}

// ===== RÉCUPÉRER LES DONNÉES =====
// Construction de la condition WHERE selon le cycle
$cycle_condition = "";
$params = [$enseignant_data['id_enseignant'] ?? 0];

if($cycle_enseignant == 'creche') {
    $cycle_condition = "AND (n.libelle LIKE '%CRÈCHE%' OR n.libelle LIKE '%CRECHE%' OR n.libelle LIKE '%BÉBÉ%' OR n.libelle LIKE '%BEBE%')";
} elseif($cycle_enseignant == 'prescolaire') {
    $cycle_condition = "AND (n.libelle LIKE '%PETITE%' OR n.libelle LIKE '%MOYENNE%' OR n.libelle LIKE '%GRANDE%' OR n.libelle LIKE '%PRÉSCOLAIRE%')";
} elseif($cycle_enseignant == 'college') {
    $cycle_condition = "AND (n.libelle LIKE '%6EME%' OR n.libelle LIKE '%5EME%' OR n.libelle LIKE '%4EME%' OR n.libelle LIKE '%3EME%' OR n.libelle LIKE '%COLLÈGE%' OR n.libelle LIKE '%COLLEGE%')";
} else {
    // Primaire
    $cycle_condition = "AND (n.libelle LIKE '%CP%' OR n.libelle LIKE '%CE1%' OR n.libelle LIKE '%CE2%' OR n.libelle LIKE '%CM1%' OR n.libelle LIKE '%CM2%' OR n.libelle LIKE '%PRIMAIRE%')";
}

// Classes de l'enseignant
$stmt = $pdo->prepare("
    SELECT DISTINCT c.id_classe, c.libelle, n.libelle as niveau
    FROM matieres_classes mc
    JOIN classes c ON mc.id_classe = c.id_classe
    JOIN niveaux n ON c.id_niveau = n.id_niveau
    WHERE mc.id_enseignant = ? $cycle_condition
    ORDER BY n.libelle, c.libelle
");
$stmt->execute($params);
$classes_cycle = $stmt->fetchAll();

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

// Élèves de la classe sélectionnée
$eleves = [];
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
    $eleves = $stmt->fetchAll();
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
    <title>Saisie <?= $cycle_enseignant == 'creche' || $cycle_enseignant == 'prescolaire' ? 'd\'observations' : 'de notes' ?> - <?= $cycle_libelle ?></title>
    
    <link href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.0/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    
    <style>
        :root {
            --primary: <?= $cycle_couleur ?>;
            --primary-light: <?= adjustColor($cycle_couleur, 0.9) ?>;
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
            display: inline-flex;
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
            background: <?= adjustColor($cycle_couleur, 0.8) ?>;
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(<?= hexToRgb($cycle_couleur) ?>, 0.3);
        }
        
        .alert-custom {
            border-radius: 12px;
            border: none;
        }
        
        <?php if($cycle_enseignant == 'creche' || $cycle_enseignant == 'prescolaire'): ?>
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
        
        <?php if($cycle_enseignant == 'creche'): ?>
        .observation-badge.eveille { background: #E6F7E6; color: var(--success); }
        .observation-badge.developpement { background: #FEF3E2; color: var(--warning); }
        .observation-badge.observer { background: #FDE8E8; color: var(--danger); }
        <?php else: ?>
        .observation-badge.acquis { background: #E6F7E6; color: var(--success); }
        .observation-badge.en_cours { background: #FEF3E2; color: var(--warning); }
        .observation-badge.non_acquis { background: #FDE8E8; color: var(--danger); }
        <?php endif; ?>
        
        .observation-badge.selected {
            border-color: var(--navy);
            box-shadow: 0 2px 8px rgba(0,0,0,0.1);
        }
        <?php else: ?>
        .note-input {
            width: 80px;
            padding: 8px 12px;
            border: 2px solid #e9ecef;
            border-radius: 8px;
            font-weight: 600;
            text-align: center;
            transition: all 0.3s ease;
        }
        
        .note-input:focus {
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(<?= hexToRgb($cycle_couleur) ?>, 0.1);
            outline: none;
        }
        
        .note-input.success {
            border-color: var(--success);
            background: #E6F7E6;
        }
        
        .note-input.danger {
            border-color: var(--danger);
            background: #FDE8E8;
        }
        
        <?php if($cycle_enseignant == 'college'): ?>
        .note-input.warning {
            border-color: var(--warning);
            background: #FEF3E2;
        }
        <?php endif; ?>
        <?php endif; ?>
    </style>
</head>
<body>

<div class="container-custom">
    <!-- Header -->
    <div class="header">
        <a href="admin_enseignant_dashboard.php" class="back-link">
            <i class="fas fa-arrow-left"></i> Retour au tableau de bord
        </a>
        
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h4 style="color: var(--navy); font-weight: 700;">
                    <i class="fas <?= $cycle_icone ?>" style="color: var(--primary);"></i> 
                    Saisie <?= $cycle_enseignant == 'creche' || $cycle_enseignant == 'prescolaire' ? 'd\'observations' : 'de notes' ?> <?= $cycle_libelle ?>
                </h4>
                <p style="color: var(--gray); margin: 4px 0 0;">
                    <?= $cycle_enseignant == 'creche' ? 'Enregistrer les observations et le développement des enfants' : ($cycle_enseignant == 'prescolaire' ? 'Enregistrer les observations et compétences des élèves' : 'Enregistrer les notes sur 20 des élèves') ?>
                </p>
            </div>
            <div class="cycle-badge">
                <i class="fas <?= $cycle_icone ?>"></i> Cycle <?= $cycle_libelle ?>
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
                <label class="form-label">Classe <?= $cycle_libelle ?></label>
                <select name="id_classe" class="form-select" required onchange="this.form.submit()">
                    <option value="">-- Sélectionner une classe --</option>
                    <?php foreach($classes_cycle as $classe): ?>
                    <option value="<?= $classe['id_classe'] ?>" <?= (isset($_GET['id_classe']) && $_GET['id_classe'] == $classe['id_classe']) ? 'selected' : '' ?>>
                        <?= htmlspecialchars($classe['libelle']) ?> (<?= htmlspecialchars($classe['niveau']) ?>)
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
        </form>
    </div>

    <!-- Formulaire de saisie -->
    <?php if(count($eleves) > 0): ?>
    <div class="card-custom">
        <h6 style="color: var(--navy); font-weight: 700; margin-bottom: 16px;">
            <i class="fas fa-<?= $cycle_enseignant == 'creche' || $cycle_enseignant == 'prescolaire' ? 'star' : 'clipboard-list' ?>" style="color: var(--primary);"></i> 
            <?= $cycle_enseignant == 'creche' || $cycle_enseignant == 'prescolaire' ? 'Saisie des observations' : 'Saisie des notes' ?>
        </h6>
        
        <form method="POST">
            <input type="hidden" name="action" value="saisir">
            <input type="hidden" name="id_classe" value="<?= $_GET['id_classe'] ?>">
            
            <div class="row g-3 mb-4">
                <div class="col-md-6">
                    <label class="form-label"><?= $cycle_enseignant == 'creche' || $cycle_enseignant == 'prescolaire' ? 'Activité / Domaine' : 'Matière' ?></label>
                    <select name="id_matiere" class="form-select" required>
                        <option value="">-- Sélectionner --</option>
                        <?php foreach($matieres as $matiere): ?>
                        <option value="<?= $matiere['id_matiere'] ?>"><?= htmlspecialchars($matiere['libelle']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-6">
                    <label class="form-label">Date</label>
                    <input type="date" name="date_evaluation" class="form-control" required value="<?= date('Y-m-d') ?>">
                </div>
            </div>

            <?php if($cycle_enseignant == 'primaire' || $cycle_enseignant == 'college'): ?>
            <div class="row g-3 mb-4">
                <div class="col-md-6">
                    <label class="form-label">Libellé de l'évaluation</label>
                    <input type="text" name="libelle_evaluation" class="form-control" required placeholder="Ex: Devoir surveillé n°1">
                </div>
                <div class="col-md-6">
                    <label class="form-label">Coefficient</label>
                    <input type="number" name="coefficient" class="form-control" required value="1" min="0.1" step="0.1">
                </div>
            </div>
            <?php endif; ?>

            <!-- Liste des élèves -->
            <div class="mb-4">
                <h6 style="color: var(--navy); font-weight: 600; margin-bottom: 12px;">
                    <?= $cycle_enseignant == 'creche' ? 'Enfants' : 'Élèves' ?>
                </h6>
                
                <?php foreach($eleves as $eleve): ?>
                <div class="eleve-row">
                    <div class="eleve-info">
                        <div class="eleve-avatar">
                            <?= strtoupper(substr($eleve['prenom'], 0, 1) . substr($eleve['nom'], 0, 1)) ?>
                        </div>
                        <div>
                            <strong><?= htmlspecialchars($eleve['prenom'] . ' ' . $eleve['nom']) ?></strong>
                            <div style="font-size: 0.85rem; color: var(--gray);">
                                <?= htmlspecialchars($eleve['matricule']) ?>
                            </div>
                        </div>
                    </div>
                    
                    <?php if($cycle_enseignant == 'creche' || $cycle_enseignant == 'prescolaire'): ?>
                    <div class="mt-3">
                        <label class="form-label" style="font-size: 0.85rem; color: var(--gray);">Observation</label>
                        <div class="d-flex gap-2 flex-wrap">
                            <?php if($cycle_enseignant == 'creche'): ?>
                            <input type="radio" name="observations[<?= $eleve['id_eleve'] ?>]" value="eveille" id="obs_<?= $eleve['id_eleve'] ?>_eveille" class="d-none" required>
                            <label for="obs_<?= $eleve['id_eleve'] ?>_eveille" class="observation-badge eveille" onclick="selectObservation(this)">
                                <i class="fas fa-star"></i> Éveillé
                            </label>
                            
                            <input type="radio" name="observations[<?= $eleve['id_eleve'] ?>]" value="developpement" id="obs_<?= $eleve['id_eleve'] ?>_developpement" class="d-none">
                            <label for="obs_<?= $eleve['id_eleve'] ?>_developpement" class="observation-badge developpement" onclick="selectObservation(this)">
                                <i class="fas fa-chart-line"></i> En développement
                            </label>
                            
                            <input type="radio" name="observations[<?= $eleve['id_eleve'] ?>]" value="observer" id="obs_<?= $eleve['id_eleve'] ?>_observer" class="d-none">
                            <label for="obs_<?= $eleve['id_eleve'] ?>_observer" class="observation-badge observer" onclick="selectObservation(this)">
                                <i class="fas fa-eye"></i> À observer
                            </label>
                            <?php else: ?>
                            <input type="radio" name="observations[<?= $eleve['id_eleve'] ?>]" value="acquis" id="obs_<?= $eleve['id_eleve'] ?>_acquis" class="d-none" required>
                            <label for="obs_<?= $eleve['id_eleve'] ?>_acquis" class="observation-badge acquis" onclick="selectObservation(this)">
                                <i class="fas fa-check-circle"></i> Acquis
                            </label>
                            
                            <input type="radio" name="observations[<?= $eleve['id_eleve'] ?>]" value="en_cours" id="obs_<?= $eleve['id_eleve'] ?>_en_cours" class="d-none">
                            <label for="obs_<?= $eleve['id_eleve'] ?>_en_cours" class="observation-badge en_cours" onclick="selectObservation(this)">
                                <i class="fas fa-spinner"></i> En cours
                            </label>
                            
                            <input type="radio" name="observations[<?= $eleve['id_eleve'] ?>]" value="non_acquis" id="obs_<?= $eleve['id_eleve'] ?>_non_acquis" class="d-none">
                            <label for="obs_<?= $eleve['id_eleve'] ?>_non_acquis" class="observation-badge non_acquis" onclick="selectObservation(this)">
                                <i class="fas fa-times-circle"></i> Non acquis
                            </label>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php else: ?>
                    <div class="row g-3 mt-2">
                        <div class="col-md-3">
                            <label class="form-label" style="font-size: 0.85rem; color: var(--gray);">Note /20</label>
                            <input type="number" name="notes[<?= $eleve['id_eleve'] ?>]" 
                                   class="note-input" 
                                   min="0" max="20" step="<?= $cycle_enseignant == 'college' ? '0.25' : '0.5' ?>" 
                                   placeholder="--"
                                   onchange="updateNoteStyle(this)">
                        </div>
                        <div class="col-md-9">
                            <label class="form-label" style="font-size: 0.85rem; color: var(--gray);">Commentaire (optionnel)</label>
                            <input type="text" name="commentaires[<?= $eleve['id_eleve'] ?>]" 
                                   class="form-control" 
                                   placeholder="Remarques...">
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>

            <div class="text-end">
                <button type="submit" class="btn btn-primary-custom">
                    <i class="fas fa-save"></i> Enregistrer
                </button>
            </div>
        </form>
    </div>
    <?php elseif(isset($_GET['id_classe'])): ?>
    <div class="card-custom text-center py-4">
        <i class="fas fa-<?= $cycle_enseignant == 'creche' ? 'baby' : 'users' ?>" style="font-size: 2rem; color: var(--gray);"></i>
        <p class="mt-2 mb-0 text-muted">Aucun <?= $cycle_enseignant == 'creche' ? 'enfant' : 'élève' ?> dans cette classe</p>
    </div>
    <?php endif; ?>
</div>

<?php if($cycle_enseignant == 'creche' || $cycle_enseignant == 'prescolaire'): ?>
<script>
function selectObservation(label) {
    const groupName = label.getAttribute('for').split('_')[1];
    const badges = document.querySelectorAll(`[for^="obs_${groupName}_"]`);
    badges.forEach(badge => badge.classList.remove('selected'));
    label.classList.add('selected');
}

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
<?php else: ?>
<script>
function updateNoteStyle(input) {
    const value = parseFloat(input.value);
    input.classList.remove('success', 'danger'<?php if($cycle_enseignant == 'college'): ?>, 'warning'<?php endif; ?>);
    
    if(!isNaN(value)) {
        <?php if($cycle_enseignant == 'college'): ?>
        if(value >= 16) {
            input.classList.add('success');
        } else if(value >= 10) {
            input.classList.add('warning');
        } else {
            input.classList.add('danger');
        }
        <?php else: ?>
        if(value >= 10) {
            input.classList.add('success');
        } else {
            input.classList.add('danger');
        }
        <?php endif; ?>
    }
}
</script>
<?php endif; ?>

</body>
</html>

<?php
// Fonctions utilitaires pour les couleurs
function adjustColor($hex, $percent) {
    $hex = str_replace('#', '', $hex);
    $r = hexdec(substr($hex, 0, 2));
    $g = hexdec(substr($hex, 2, 2));
    $b = hexdec(substr($hex, 4, 2));
    
    $r = (int)($r + (255 - $r) * $percent);
    $g = (int)($g + (255 - $g) * $percent);
    $b = (int)($b + (255 - $b) * $percent);
    
    return '#' . str_pad(dechex($r), 2, '0', STR_PAD_LEFT) . 
                   str_pad(dechex($g), 2, '0', STR_PAD_LEFT) . 
                   str_pad(dechex($b), 2, '0', STR_PAD_LEFT);
}

function hexToRgb($hex) {
    $hex = str_replace('#', '', $hex);
    $r = hexdec(substr($hex, 0, 2));
    $g = hexdec(substr($hex, 2, 2));
    $b = hexdec(substr($hex, 4, 2));
    
    return "$r, $g, $b";
}
?>