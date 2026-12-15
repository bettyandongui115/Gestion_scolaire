<?php
// details_evaluation.php - Détails d'une évaluation pour le Directeur des études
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

// ===== RÉCUPÉRER LES DÉTAILS DE L'ÉVALUATION =====
$id_evaluation = (int)($_GET['id'] ?? 0);

if($id_evaluation <= 0) {
    header('Location: admin_directeur_etudes_notes.php');
    exit;
}

// Informations de l'évaluation
$stmt = $pdo->prepare("
    SELECT ev.*, c.libelle as classe, m.libelle as matiere, nv.libelle as niveau,
           e.nom as enseignant_nom, e.prenom as enseignant_prenom,
           m.coefficient
    FROM evaluations ev
    JOIN classes c ON ev.id_classe = c.id_classe
    JOIN niveaux nv ON c.id_niveau = nv.id_niveau
    JOIN matieres m ON ev.id_matiere = m.id_matiere
    JOIN matieres_classes mc ON ev.id_classe = mc.id_classe AND ev.id_matiere = mc.id_matiere
    JOIN enseignants e ON mc.id_enseignant = e.id_enseignant
    WHERE ev.id_evaluation = ?
");
$stmt->execute([$id_evaluation]);
$evaluation = $stmt->fetch();

if(!$evaluation) {
    header('Location: admin_directeur_etudes_notes.php');
    exit;
}

// Notes des élèves
$stmt = $pdo->prepare("
    SELECT n.*, ele.nom, ele.prenom, ele.matricule
    FROM notes n
    JOIN eleves ele ON n.id_eleve = ele.id_eleve
    WHERE n.id_evaluation = ?
    ORDER BY ele.nom, ele.prenom
");
$stmt->execute([$id_evaluation]);
$notes = $stmt->fetchAll();

// Statistiques
$stats = [
    'total' => count($notes),
    'moyenne' => 0,
    'max' => 0,
    'min' => 20,
    'superieur_10' => 0,
    'inferieur_10' => 0
];

if(count($notes) > 0) {
    $total_notes = 0;
    foreach($notes as $note) {
        $note_sur = max(1, (float)($evaluation['note_sur'] ?? 20));
        $note_sur_20 = (float)$note['note'] / $note_sur * 20;
        $total_notes += $note_sur_20;
        if($note_sur_20 > $stats['max']) $stats['max'] = $note_sur_20;
        if($note_sur_20 < $stats['min']) $stats['min'] = $note_sur_20;
        if($note_sur_20 >= 10) $stats['superieur_10']++;
        else $stats['inferieur_10']++;
    }
    $stats['moyenne'] = round($total_notes / count($notes), 2);
}

// Année scolaire active
$stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1");
$annee_active = $stmt->fetch();

// Déterminer le statut de l'évaluation
$statut = $evaluation['statut'] ?? 'BROUILLON';
$is_valide = ($statut == 'VALIDE');
$is_rejete = ($statut == 'REJETE');
$is_envoye = ($statut == 'ENVOYE');

// Récupérer le nom du validateur depuis la table personnel_administratif
$valide_par_nom = '';
if($is_valide && !empty($evaluation['valide_par'])) {
    $stmt = $pdo->prepare("
        SELECT nom, prenom 
        FROM personnel_administratif 
        WHERE id_personnel = ?
    ");
    $stmt->execute([$evaluation['valide_par']]);
    $validateur = $stmt->fetch();
    if($validateur) {
        $valide_par_nom = $validateur['prenom'] . ' ' . $validateur['nom'];
    }
}

// Récupérer le nom de l'envoyeur depuis la table personnel_administratif
$envoye_par_nom = '';
if(!empty($evaluation['envoye_par'])) {
    $stmt = $pdo->prepare("
        SELECT nom, prenom 
        FROM personnel_administratif 
        WHERE id_personnel = ?
    ");
    $stmt->execute([$evaluation['envoye_par']]);
    $envoyeur = $stmt->fetch();
    if($envoyeur) {
        $envoye_par_nom = $envoyeur['prenom'] . ' ' . $envoyeur['nom'];
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Détails de l'évaluation - Directeur des Études</title>
    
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
        
        .note-badge {
            padding: 4px 10px;
            border-radius: 12px;
            font-size: 0.85rem;
            font-weight: 600;
        }
        
        .note-badge.success {
            background: #E6F7E6;
            color: var(--success);
        }
        
        .note-badge.danger {
            background: #FDE8E8;
            color: var(--danger);
        }
        
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(120px, 1fr));
            gap: 16px;
        }
        
        .stat-box {
            background: var(--gray-light);
            padding: 16px;
            border-radius: 12px;
            text-align: center;
        }
        
        .stat-box .value {
            font-size: 1.5rem;
            font-weight: 700;
            color: var(--navy);
        }
        
        .stat-box .label {
            font-size: 0.75rem;
            color: var(--gray);
            text-transform: uppercase;
        }
        
        .btn-action {
            padding: 10px 20px;
            border-radius: 8px;
            font-size: 0.9rem;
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
        
        .info-row {
            display: flex;
            padding: 8px 0;
            border-bottom: 1px solid #f1f3f5;
        }
        
        .info-row:last-child {
            border-bottom: none;
        }
        
        .info-label {
            width: 150px;
            color: var(--gray);
            font-size: 0.9rem;
            flex-shrink: 0;
        }
        
        .info-value {
            color: var(--text-dark);
            font-weight: 500;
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
        <a href="admin_directeur_etudes_notes.php" class="back-link">
            <i class="fas fa-arrow-left"></i> Retour à la gestion des notes
        </a>
        
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h4 style="color: var(--navy); font-weight: 700;">
                    <i class="fas fa-clipboard-list" style="color: var(--primary);"></i> Détails de l'évaluation
                </h4>
                <p style="color: var(--gray); margin: 4px 0 0;">
                    <?= htmlspecialchars($evaluation['libelle']) ?>
                </p>
            </div>
            <div>
                <?php
                $status_class = strtolower($statut);
                $status_text = $statut;
                ?>
                <span class="status-badge <?= $status_class ?>">
                    <?= $status_text ?>
                </span>
            </div>
        </div>
    </div>

    <!-- Informations de l'évaluation -->
    <div class="card-custom">
        <h6 style="color: var(--navy); font-weight: 700; margin-bottom: 16px;">
            <i class="fas fa-info-circle" style="color: var(--primary);"></i> Informations
        </h6>
        
        <div class="row">
            <div class="col-md-6">
                <div class="info-row">
                    <div class="info-label">Classe :</div>
                    <div class="info-value"><?= htmlspecialchars($evaluation['classe']) ?> (<?= htmlspecialchars($evaluation['niveau']) ?>)</div>
                </div>
                <div class="info-row">
                    <div class="info-label">Matière :</div>
                    <div class="info-value"><?= htmlspecialchars($evaluation['matiere']) ?></div>
                </div>
                <div class="info-row">
                    <div class="info-label">Enseignant :</div>
                    <div class="info-value"><?= htmlspecialchars($evaluation['enseignant_prenom'] . ' ' . $evaluation['enseignant_nom']) ?></div>
                </div>
            </div>
            <div class="col-md-6">
                <div class="info-row">
                    <div class="info-label">Date :</div>
                    <div class="info-value"><?= date('d/m/Y', strtotime($evaluation['date_evaluation'])) ?></div>
                </div>
                <div class="info-row">
                    <div class="info-label">Coefficient :</div>
                    <div class="info-value"><?= number_format($evaluation['coefficient'] ?? 1, 1) ?></div>
                </div>
                <?php if($is_valide && !empty($evaluation['date_validation'])): ?>
                <div class="info-row">
                    <div class="info-label">Validée le :</div>
                    <div class="info-value"><?= date('d/m/Y H:i', strtotime($evaluation['date_validation'])) ?></div>
                </div>
                <div class="info-row">
                    <div class="info-label">Validée par :</div>
                    <div class="info-value">
                        <?php if($valide_par_nom): ?>
                            <span class="text-success">
                                <i class="fas fa-check-circle"></i> <?= htmlspecialchars($valide_par_nom) ?>
                            </span>
                        <?php else: ?>
                            <span class="text-muted">Non spécifié</span>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>
                <?php if($is_rejete && !empty($evaluation['commentaire_validation'])): ?>
                <div class="info-row">
                    <div class="info-label">Motif du rejet :</div>
                    <div class="info-value" style="color: var(--danger);">
                        <i class="fas fa-exclamation-triangle"></i> 
                        <?= htmlspecialchars($evaluation['commentaire_validation']) ?>
                    </div>
                </div>
                <?php endif; ?>
                <?php if($is_envoye && !empty($evaluation['date_envoi'])): ?>
                <div class="info-row">
                    <div class="info-label">Envoyée le :</div>
                    <div class="info-value"><?= date('d/m/Y H:i', strtotime($evaluation['date_envoi'])) ?></div>
                </div>
                <?php if($envoye_par_nom): ?>
                <div class="info-row">
                    <div class="info-label">Envoyée par :</div>
                    <div class="info-value">
                        <span class="text-primary">
                            <i class="fas fa-user"></i> <?= htmlspecialchars($envoye_par_nom) ?>
                        </span>
                    </div>
                </div>
                <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Statistiques -->
    <div class="card-custom">
        <h6 style="color: var(--navy); font-weight: 700; margin-bottom: 16px;">
            <i class="fas fa-chart-bar" style="color: var(--primary);"></i> Statistiques
        </h6>
        
        <div class="stats-grid">
            <div class="stat-box">
                <div class="value"><?= $stats['total'] ?></div>
                <div class="label">Total notes</div>
            </div>
            <div class="stat-box">
                <div class="value"><?= $stats['moyenne'] ?>/20</div>
                <div class="label">Moyenne</div>
            </div>
            <div class="stat-box">
                <div class="value"><?= $stats['max'] ?>/20</div>
                <div class="label">Note max</div>
            </div>
            <div class="stat-box">
                <div class="value"><?= $stats['min'] ?>/20</div>
                <div class="label">Note min</div>
            </div>
            <div class="stat-box">
                <div class="value" style="color: var(--success);"><?= $stats['superieur_10'] ?></div>
                <div class="label">≥ 10</div>
            </div>
            <div class="stat-box">
                <div class="value" style="color: var(--danger);"><?= $stats['inferieur_10'] ?></div>
                <div class="label">< 10</div>
            </div>
        </div>
    </div>

    <!-- Liste des notes -->
    <div class="card-custom">
        <h6 style="color: var(--navy); font-weight: 700; margin-bottom: 16px;">
            <i class="fas fa-users" style="color: var(--primary);"></i> Notes des élèves
            <span class="badge bg-secondary ms-2"><?= count($notes) ?></span>
        </h6>
        
        <?php if(count($notes) > 0): ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle">
                    <thead>
                        <tr>
                            <th>Élève</th>
                            <th>Matricule</th>
                            <th>Note</th>
                            <th>Commentaire</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach($notes as $note): ?>
                        <tr>
                            <td><strong><?= htmlspecialchars($note['prenom'] . ' ' . $note['nom']) ?></strong></td>
                            <td><?= htmlspecialchars($note['matricule']) ?></td>
                            <td>
                                <span class="note-badge <?= $note['note'] >= 10 ? 'success' : 'danger' ?>">
                                    <?= number_format($note['note'], 2) ?>/20
                                </span>
                            </td>
                            <td><?= htmlspecialchars($note['commentaire'] ?? '-') ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <div class="text-center py-4 text-muted">
                <i class="fas fa-users" style="font-size: 2rem; color: var(--gray);"></i>
                <p class="mt-2 mb-0">Aucune note enregistrée</p>
            </div>
        <?php endif; ?>
    </div>

    <!-- Actions -->
    <?php if($is_envoye): ?>
    <div class="card-custom">
        <h6 style="color: var(--navy); font-weight: 700; margin-bottom: 16px;">
            <i class="fas fa-tasks" style="color: var(--primary);"></i> Actions
        </h6>
        
        <div class="d-flex gap-3 flex-wrap">
            <form method="POST" action="admin_directeur_etudes_notes.php">
                <input type="hidden" name="action" value="valider_notes">
                <input type="hidden" name="id_evaluation" value="<?= $id_evaluation ?>">
                <button type="submit" class="btn btn-action btn-success-custom" onclick="return confirm('Valider ces notes ? Cette action rendra les notes officielles.')">
                    <i class="fas fa-check"></i> Valider les notes
                </button>
            </form>
            
            <button type="button" class="btn btn-action btn-danger-custom" data-bs-toggle="modal" data-bs-target="#rejetModal">
                <i class="fas fa-times"></i> Rejeter les notes
            </button>
        </div>
    </div>
    <?php elseif($is_valide): ?>
    <div class="card-custom">
        <div class="alert alert-success alert-custom">
            <i class="fas fa-check-circle"></i> 
            <strong>Notes validées</strong> - Ces notes ont été officiellement validées le <?= date('d/m/Y à H:i', strtotime($evaluation['date_validation'])) ?>
            <?php if($valide_par_nom): ?>
                par <strong><?= htmlspecialchars($valide_par_nom) ?></strong>
            <?php endif; ?>.
        </div>
    </div>
    <?php elseif($is_rejete): ?>
    <div class="card-custom">
        <div class="alert alert-danger alert-custom">
            <i class="fas fa-times-circle"></i> 
            <strong>Notes rejetées</strong> - Ces notes ont été rejetées pour le motif suivant :<br>
            <em>"<?= htmlspecialchars($evaluation['commentaire_validation']) ?>"</em>
        </div>
    </div>
    <?php elseif($statut == 'BROUILLON'): ?>
    <div class="card-custom">
        <div class="alert alert-warning alert-custom">
            <i class="fas fa-pen"></i> 
            <strong>Brouillon</strong> - Cette évaluation est encore en cours d'édition. Elle n'a pas encore été soumise pour validation.
        </div>
    </div>
    <?php endif; ?>

    <!-- Modal de rejet -->
    <div class="modal fade" id="rejetModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Rejeter les notes</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST" action="admin_directeur_etudes_notes.php">
                    <div class="modal-body">
                        <input type="hidden" name="action" value="rejeter_notes">
                        <input type="hidden" name="id_evaluation" value="<?= $id_evaluation ?>">
                        
                        <div class="mb-3">
                            <label class="form-label">Motif du rejet *</label>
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
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.0/js/bootstrap.bundle.min.js"></script>
</body>
</html>