<?php
// admin_directeur_etudes_notes.php - Gestion des notes par le Directeur des études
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

$acces_autorise = false;
$roles_autorises = ['DIRECTEUR_ETUDES', 'PROMOTEUR', 'DG', 'DGA'];

// Vérifier les autorisations
if($type_utilisateur == 'utilisateur') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role 
        FROM utilisateurs u 
        JOIN roles r ON u.id_role = r.id_role 
        WHERE u.id_utilisateur = ?
    ");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch();
    
    if($role && in_array($role['nom_role'], $roles_autorises)) {
        $acces_autorise = true;
        $role_nom = $role['nom_role'];
    }
} elseif($type_utilisateur == 'personnel') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role 
        FROM personnel_administratif p
        LEFT JOIN roles r ON p.id_role = r.id_role
        WHERE p.id_personnel = ? AND p.actif = 1
    ");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch();
    
    if($role && in_array($role['nom_role'], $roles_autorises)) {
        $acces_autorise = true;
        $role_nom = $role['nom_role'];
    }
}

if(!$acces_autorise) {
    header('Location: acces_refuse.php');
    exit;
}

// ===== TRAITEMENT DES FORMULAIRES =====
$message = '';
$erreur = '';

if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action'])) {
    if($_POST['action'] == 'valider_notes') {
        $id_evaluation = (int)$_POST['id_evaluation'];
        
        try {
            // Marquer l'évaluation comme validée avec le statut approprié
            $stmt = $pdo->prepare("
                UPDATE evaluations 
                SET statut = 'VALIDE', date_validation = NOW(), valide_par = ?
                WHERE id_evaluation = ?
            ");
            $stmt->execute([$user_id, $id_evaluation]);
            
            $message = 'Notes validées avec succès !';
        } catch(PDOException $e) {
            $erreur = 'Erreur lors de la validation : ' . $e->getMessage();
        }
    }
    
    if($_POST['action'] == 'rejeter_notes') {
        $id_evaluation = (int)$_POST['id_evaluation'];
        $motif_rejet = trim($_POST['motif_rejet']);
        
        if(empty($motif_rejet)) {
            $erreur = 'Veuillez indiquer le motif du rejet.';
        } else {
            try {
                // Marquer l'évaluation comme rejetée
                $stmt = $pdo->prepare("
                    UPDATE evaluations 
                    SET statut = 'REJETE', commentaire_validation = ?
                    WHERE id_evaluation = ?
                ");
                $stmt->execute([$motif_rejet, $id_evaluation]);
                
                $message = 'Notes rejetées avec succès !';
            } catch(PDOException $e) {
                $erreur = 'Erreur lors du rejet : ' . $e->getMessage();
            }
        }
    }
}

// ===== FILTRES =====
$cycle_filter = $_GET['cycle'] ?? '';
$niveau_filter = $_GET['niveau'] ?? '';
$statut_filter = $_GET['statut'] ?? ''; // BROUILLON, ENVOYE, VALIDE, REJETE

// ===== RÉCUPÉRER LES DONNÉES =====
// Cycles disponibles (niveaux)
$stmt = $pdo->query("SELECT DISTINCT libelle FROM niveaux ORDER BY libelle");
$niveaux = $stmt->fetchAll();

// Évaluations en attente de validation
$query = "
    SELECT ev.*, c.libelle as classe, m.libelle as matiere, nv.libelle as niveau,
           e.nom as enseignant_nom, e.prenom as enseignant_prenom,
           COUNT(DISTINCT nt.id_note) as nb_notes,
           ROUND(AVG(nt.note), 2) as moyenne_classe
    FROM evaluations ev
    JOIN classes c ON ev.id_classe = c.id_classe
    JOIN niveaux nv ON c.id_niveau = nv.id_niveau
    JOIN matieres m ON ev.id_matiere = m.id_matiere
    JOIN matieres_classes mc ON ev.id_classe = mc.id_classe AND ev.id_matiere = mc.id_matiere
    JOIN enseignants e ON mc.id_enseignant = e.id_enseignant
    LEFT JOIN notes nt ON ev.id_evaluation = nt.id_evaluation
    WHERE 1=1
";

$params = [];

if(!empty($cycle_filter)) {
    $query .= " AND nv.libelle LIKE ?";
    $params[] = "%$cycle_filter%";
}

if(!empty($niveau_filter)) {
    $query .= " AND nv.id_niveau = ?";
    $params[] = $niveau_filter;
}

if(!empty($statut_filter)) {
    $query .= " AND ev.statut = ?";
    $params[] = $statut_filter;
} else {
    // Par défaut, afficher les évaluations en attente et envoyées
    $query .= " AND ev.statut IN ('ENVOYE', 'BROUILLON')";
}

$query .= " GROUP BY ev.id_evaluation ORDER BY ev.date_evaluation DESC";

$stmt = $pdo->prepare($query);
$stmt->execute($params);
$evaluations = $stmt->fetchAll();

// Année scolaire active
$stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1");
$annee_active = $stmt->fetch();

// Statistiques
$stats = [
    'total' => count($evaluations),
    'brouillon' => 0,
    'envoye' => 0,
    'valide' => 0,
    'rejete' => 0
];

foreach($evaluations as $ev) {
    if($ev['statut'] == 'VALIDE') {
        $stats['valide']++;
    } elseif($ev['statut'] == 'REJETE') {
        $stats['rejete']++;
    } elseif($ev['statut'] == 'ENVOYE') {
        $stats['envoye']++;
    } elseif($ev['statut'] == 'BROUILLON') {
        $stats['brouillon']++;
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestion des Notes - Directeur des Études</title>
    
    <link href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.0/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    
    <style>
        :root {
            --primary: #4A6CF7;
            --primary-light: #EBF4FF;
            --navy: #1A2A3A;
            --white: #FFFFFF;
            --gray-light: #F8F9FA;
            --gray: #A0AEC0;
            --text-dark: #2D3748;
            --success: #48BB78;
            --danger: #FC8181;
            --warning: #F6AD55;
            --info: #63B3ED;
        }
        
        * { margin: 0; padding: 0; box-sizing: border-box; }
        
        body {
            font-family: 'Inter', sans-serif;
            background: var(--gray-light);
            min-height: 100vh;
        }
        
        .container-custom {
            max-width: 1400px;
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
        
        .status-badge {
            padding: 6px 12px;
            border-radius: 20px;
            font-size: 0.75rem;
            font-weight: 600;
            text-transform: uppercase;
        }
        
        .status-badge.brouillon {
            background: #FEF3E2;
            color: #B7791F;
        }
        
        .status-badge.envoye {
            background: #EBF4FF;
            color: var(--primary);
        }
        
        .status-badge.valide {
            background: #E6F7E6;
            color: var(--success);
        }
        
        .status-badge.rejete {
            background: #FDE8E8;
            color: var(--danger);
        }
        
        .evaluation-card {
            border: 1px solid #e9ecef;
            border-radius: 12px;
            padding: 20px;
            margin-bottom: 16px;
            transition: all 0.3s ease;
        }
        
        .evaluation-card:hover {
            box-shadow: 0 4px 12px rgba(0,0,0,0.08);
            transform: translateY(-2px);
        }
        
        .btn-action {
            padding: 8px 16px;
            border-radius: 8px;
            font-size: 0.85rem;
            font-weight: 600;
            transition: all 0.3s ease;
            border: none;
        }
        
        .btn-success-custom {
            background: var(--success);
            color: white;
        }
        
        .btn-success-custom:hover {
            background: #38A169;
            color: white;
        }
        
        .btn-danger-custom {
            background: var(--danger);
            color: white;
        }
        
        .btn-danger-custom:hover {
            background: #E53E3E;
            color: white;
        }
        
        .btn-primary-custom {
            background: var(--primary);
            color: white;
        }
        
        .btn-primary-custom:hover {
            background: #3B5998;
            color: white;
        }
        
        .btn-info-custom {
            background: var(--info);
            color: white;
        }
        
        .btn-info-custom:hover {
            background: #4299E1;
            color: white;
        }
        
        .alert-custom {
            border-radius: 12px;
            border: none;
        }
        
        .stats-row {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
            gap: 16px;
            margin-bottom: 24px;
        }
        
        .stat-box {
            background: white;
            border-radius: 12px;
            padding: 20px;
            text-align: center;
            box-shadow: 0 2px 10px rgba(0,0,0,0.04);
            transition: all 0.3s ease;
        }
        
        .stat-box:hover {
            transform: translateY(-4px);
            box-shadow: 0 4px 20px rgba(0,0,0,0.08);
        }
        
        .stat-box .value {
            font-size: 2rem;
            font-weight: 800;
            color: var(--navy);
        }
        
        .stat-box .label {
            font-size: 0.8rem;
            color: var(--gray);
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        
        .stat-box .icon {
            font-size: 1.5rem;
            margin-bottom: 8px;
        }
        
        .info-box {
            background: var(--primary-light);
            border-left: 4px solid var(--primary);
            padding: 16px;
            border-radius: 8px;
            margin-bottom: 24px;
        }
    </style>
</head>
<body>

<div class="container-custom">
    <!-- Header -->
    <div class="header">
        <a href="admin_directeur_etudes.php" class="back-link">
            <i class="fas fa-arrow-left"></i> Retour au tableau de bord
        </a>
        
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h4 style="color: var(--navy); font-weight: 700;">
                    <i class="fas fa-clipboard-check" style="color: var(--primary);"></i> Gestion des Notes
                </h4>
                <p style="color: var(--gray); margin: 4px 0 0;">
                    Validation et gestion des notes soumises par les enseignants
                </p>
            </div>
            <div>
                <span class="status-badge envoye">
                    <i class="fas fa-calendar-alt"></i> <?= $annee_active['libelle'] ?? 'Aucune année active' ?>
                </span>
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

    <!-- Information -->
    <div class="info-box">
        <div style="font-weight: 600; color: var(--navy); margin-bottom: 4px;">
            <i class="fas fa-info-circle"></i> Validation des notes
        </div>
        <div style="font-size: 0.9rem; color: var(--text-dark);">
            Les notes soumises par les enseignants doivent être validées par le Directeur des études avant d'être officielles. 
            Vous pouvez les valider ou les rejeter avec un motif.
        </div>
    </div>

    <!-- Statistiques -->
    <div class="stats-row">
        <div class="stat-box">
            <div class="icon"><i class="fas fa-clipboard-list" style="color: var(--navy);"></i></div>
            <div class="value"><?= $stats['total'] ?></div>
            <div class="label">Total évaluations</div>
        </div>
        <div class="stat-box">
            <div class="icon"><i class="fas fa-pen" style="color: #B7791F;"></i></div>
            <div class="value" style="color: #B7791F;"><?= $stats['brouillon'] ?></div>
            <div class="label">Brouillons</div>
        </div>
        <div class="stat-box">
            <div class="icon"><i class="fas fa-paper-plane" style="color: var(--primary);"></i></div>
            <div class="value" style="color: var(--primary);"><?= $stats['envoye'] ?></div>
            <div class="label">En attente</div>
        </div>
        <div class="stat-box">
            <div class="icon"><i class="fas fa-check-circle" style="color: var(--success);"></i></div>
            <div class="value" style="color: var(--success);"><?= $stats['valide'] ?></div>
            <div class="label">Validées</div>
        </div>
        <div class="stat-box">
            <div class="icon"><i class="fas fa-times-circle" style="color: var(--danger);"></i></div>
            <div class="value" style="color: var(--danger);"><?= $stats['rejete'] ?></div>
            <div class="label">Rejetées</div>
        </div>
    </div>

    <!-- Filtres -->
    <div class="card-custom">
        <h6 style="color: var(--navy); font-weight: 700; margin-bottom: 16px;">
            <i class="fas fa-filter" style="color: var(--primary);"></i> Filtres
        </h6>
        
        <form method="GET" class="row g-3">
            <div class="col-md-3">
                <label class="form-label">Cycle</label>
                <select name="cycle" class="form-select">
                    <option value="">Tous les cycles</option>
                    <option value="CRÈCHE" <?= $cycle_filter == 'CRÈCHE' ? 'selected' : '' ?>>Crèche</option>
                    <option value="PRÉSCOLAIRE" <?= $cycle_filter == 'PRÉSCOLAIRE' ? 'selected' : '' ?>>Préscolaire</option>
                    <option value="PRIMAIRE" <?= $cycle_filter == 'PRIMAIRE' ? 'selected' : '' ?>>Primaire</option>
                    <option value="COLLÈGE" <?= $cycle_filter == 'COLLÈGE' ? 'selected' : '' ?>>Collège</option>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label">Niveau</label>
                <select name="niveau" class="form-select">
                    <option value="">Tous les niveaux</option>
                    <?php foreach($niveaux as $niveau): ?>
                    <option value="<?= $niveau['id_niveau'] ?? $niveau['libelle'] ?>" <?= $niveau_filter == ($niveau['id_niveau'] ?? $niveau['libelle']) ? 'selected' : '' ?>>
                        <?= htmlspecialchars($niveau['libelle']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label">Statut</label>
                <select name="statut" class="form-select">
                    <option value="">Tous les statuts</option>
                    <option value="BROUILLON" <?= $statut_filter == 'BROUILLON' ? 'selected' : '' ?>>Brouillon</option>
                    <option value="ENVOYE" <?= $statut_filter == 'ENVOYE' ? 'selected' : '' ?>>En attente</option>
                    <option value="VALIDE" <?= $statut_filter == 'VALIDE' ? 'selected' : '' ?>>Validées</option>
                    <option value="REJETE" <?= $statut_filter == 'REJETE' ? 'selected' : '' ?>>Rejetées</option>
                </select>
            </div>
            <div class="col-md-3 d-flex align-items-end">
                <button type="submit" class="btn btn-primary-custom w-100">
                    <i class="fas fa-search"></i> Filtrer
                </button>
            </div>
        </form>
    </div>

    <!-- Liste des évaluations -->
    <div class="card-custom">
        <h6 style="color: var(--navy); font-weight: 700; margin-bottom: 16px;">
            <i class="fas fa-list" style="color: var(--primary);"></i> Évaluations
            <span class="badge bg-secondary ms-2"><?= count($evaluations) ?></span>
        </h6>
        
        <?php if(count($evaluations) > 0): ?>
            <?php foreach($evaluations as $evaluation): ?>
            <div class="evaluation-card">
                <div class="row align-items-center">
                    <div class="col-md-8">
                        <div class="d-flex align-items-center gap-3 mb-2 flex-wrap">
                            <h6 style="color: var(--navy); font-weight: 700; margin: 0;">
                                <?= htmlspecialchars($evaluation['libelle']) ?>
                            </h6>
                            <?php
                            $status_class = strtolower($evaluation['statut'] ?? 'brouillon');
                            $status_text = $evaluation['statut'] ?? 'Brouillon';
                            ?>
                            <span class="status-badge <?= $status_class ?>">
                                <?= $status_text ?>
                            </span>
                        </div>
                        
                        <div class="row g-2">
                            <div class="col-md-6">
                                <small style="color: var(--gray);">
                                    <i class="fas fa-graduation-cap"></i> 
                                    <?= htmlspecialchars($evaluation['classe']) ?> (<?= htmlspecialchars($evaluation['niveau']) ?>)
                                </small>
                            </div>
                            <div class="col-md-6">
                                <small style="color: var(--gray);">
                                    <i class="fas fa-book"></i> 
                                    <?= htmlspecialchars($evaluation['matiere']) ?>
                                </small>
                            </div>
                            <div class="col-md-6">
                                <small style="color: var(--gray);">
                                    <i class="fas fa-user"></i> 
                                    <?= htmlspecialchars($evaluation['enseignant_prenom'] . ' ' . $evaluation['enseignant_nom']) ?>
                                </small>
                            </div>
                            <div class="col-md-6">
                                <small style="color: var(--gray);">
                                    <i class="fas fa-calendar"></i> 
                                    <?= date('d/m/Y', strtotime($evaluation['date_evaluation'])) ?>
                                </small>
                            </div>
                        </div>
                        
                        <?php if($evaluation['statut'] == 'REJETE' && !empty($evaluation['commentaire_validation'])): ?>
                        <div class="mt-2">
                            <small style="color: var(--danger);">
                                <i class="fas fa-exclamation-triangle"></i> 
                                Motif: <?= htmlspecialchars($evaluation['commentaire_validation']) ?>
                            </small>
                        </div>
                        <?php endif; ?>
                        
                        <?php if($evaluation['statut'] == 'VALIDE' && !empty($evaluation['date_validation'])): ?>
                        <div class="mt-2">
                            <small style="color: var(--success);">
                                <i class="fas fa-check-circle"></i> 
                                Validé le <?= date('d/m/Y à H:i', strtotime($evaluation['date_validation'])) ?>
                            </small>
                        </div>
                        <?php endif; ?>
                    </div>
                    
                    <div class="col-md-4 text-end">
                        <div class="mb-2">
                            <small style="color: var(--gray);">
                                <?= $evaluation['nb_notes'] ?> note(s) · 
                                Moyenne: <?= $evaluation['moyenne_classe'] ?? '--' ?>/20
                            </small>
                        </div>
                        
                        <div class="d-flex gap-2 justify-content-end flex-wrap">
                            <a href="details_evaluation.php?id=<?= $evaluation['id_evaluation'] ?>" class="btn btn-action btn-info-custom">
                                <i class="fas fa-eye"></i> Détails
                            </a>
                            
                            <?php if($evaluation['statut'] == 'ENVOYE'): ?>
                            <form method="POST" style="display: inline;">
                                <input type="hidden" name="action" value="valider_notes">
                                <input type="hidden" name="id_evaluation" value="<?= $evaluation['id_evaluation'] ?>">
                                <button type="submit" class="btn btn-action btn-success-custom" onclick="return confirm('Valider ces notes ?')">
                                    <i class="fas fa-check"></i> Valider
                                </button>
                            </form>
                            
                            <button type="button" class="btn btn-action btn-danger-custom" data-bs-toggle="modal" data-bs-target="#rejetModal<?= $evaluation['id_evaluation'] ?>">
                                <i class="fas fa-times"></i> Rejeter
                            </button>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
            
            <!-- Modal de rejet -->
            <div class="modal fade" id="rejetModal<?= $evaluation['id_evaluation'] ?>" tabindex="-1">
                <div class="modal-dialog">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h5 class="modal-title">Rejeter les notes</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                        </div>
                        <form method="POST">
                            <div class="modal-body">
                                <input type="hidden" name="action" value="rejeter_notes">
                                <input type="hidden" name="id_evaluation" value="<?= $evaluation['id_evaluation'] ?>">
                                
                                <div class="mb-3">
                                    <label class="form-label">Motif du rejet</label>
                                    <textarea name="motif_rejet" class="form-control" rows="3" required placeholder="Expliquez pourquoi ces notes sont rejetées..."></textarea>
                                </div>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annuler</button>
                                <button type="submit" class="btn btn-danger-custom">Confirmer le rejet</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="text-center py-4 text-muted">
                <i class="fas fa-clipboard-list" style="font-size: 3rem; color: var(--gray);"></i>
                <p class="mt-3 mb-0">Aucune évaluation trouvée</p>
                <small>Aucune note n'a été soumise pour validation.</small>
            </div>
        <?php endif; ?>
    </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.0/js/bootstrap.bundle.min.js"></script>
</body>
</html>