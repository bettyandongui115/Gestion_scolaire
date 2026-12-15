<?php
// valider_notes_prescolaire.php - Validation des évaluations du Préscolaire / Crèche
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

$user_id = $_SESSION['user_id'];
$id_classe = isset($_GET['id_classe']) ? (int)$_GET['id_classe'] : 0;
$id_periode = isset($_GET['id_periode']) ? (int)$_GET['id_periode'] : 0;

if (!$id_classe || !$id_periode) {
    header('Location: admin_directeur_etudes_notes.php');
    exit;
}

$message = '';
$erreur = '';

// ===== TRAITEMENT DE LA VALIDATION OU DU REJET =====
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_prescolaire'])) {
    $action = $_POST['action_prescolaire'];
    $nouveau_statut = ($action === 'valider') ? 'valide' : 'rejete';
    $motif_rejet = trim($_POST['motif_rejet'] ?? '');

    if ($action === 'rejeter' && empty($motif_rejet)) {
        $erreur = "Veuillez préciser le motif du rejet.";
    } else {
        try {
            $stmt = $pdo->prepare("
                UPDATE evaluations_competences ec
                JOIN inscriptions i ON ec.id_eleve = i.id_eleve
                SET ec.statut_validation = ?,
                    ec.date_validation = NOW(),
                    ec.motif_rejet = ?
                WHERE i.id_classe = ? AND ec.id_periode = ?
            ");
            $stmt->execute([
                $nouveau_statut,
                ($nouveau_statut === 'rejete' ? $motif_rejet : null),
                $id_classe,
                $id_periode
            ]);
            
            $message = ($nouveau_statut === 'valide') 
                ? "L'évaluation du préscolaire a été validée avec succès !" 
                : "L'évaluation a été rejetée.";
        } catch (PDOException $e) {
            $erreur = "Erreur lors de la mise à jour : " . $e->getMessage();
        }
    }
}

// ===== INFORMATIONS CLASSE ET PÉRIODE =====
$stmt = $pdo->prepare("
    SELECT c.libelle AS classe_nom, n.libelle AS niveau_nom 
    FROM classes c 
    JOIN niveaux n ON c.id_niveau = n.id_niveau 
    WHERE c.id_classe = ?
");
$stmt->execute([$id_classe]);
$infos_classe = $stmt->fetch();

$stmt = $pdo->prepare("SELECT libelle FROM periodes WHERE id_periode = ?");
$stmt->execute([$id_periode]);
$infos_periode = $stmt->fetch();

// ===== RÉCUPÉRATION DE LA GRILLE DE COMPÉTENCES =====
$stmt = $pdo->prepare("
    SELECT 
        e.id_eleve, e.nom, e.prenom,
        comp.id_competence, comp.libelle AS competence_nom,
        ec.niveau_acquisition,
        ec.statut_validation,
        ec.motif_rejet
    FROM inscriptions i
    JOIN eleves e ON i.id_eleve = e.id_eleve
    JOIN evaluations_competences ec ON e.id_eleve = ec.id_eleve
    JOIN competences comp ON ec.id_competence = comp.id_competence
    WHERE i.id_classe = ? AND ec.id_periode = ?
    ORDER BY e.nom, e.prenom, comp.libelle
");
$stmt->execute([$id_classe, $id_periode]);
$evaluations = $stmt->fetchAll();

// Structurer les données par élève
$eleves_evals = [];
$statut_actuel = 'soumis';
$motif_actuel = '';

foreach ($evaluations as $row) {
    $statut_actuel = $row['statut_validation'];
    $motif_actuel = $row['motif_rejet'];
    $eleves_evals[$row['id_eleve']]['nom'] = $row['nom'] . ' ' . $row['prenom'];
    $eleves_evals[$row['id_eleve']]['competences'][] = [
        'nom' => $row['competence_nom'],
        'valeur' => $row['niveau_acquisition']
    ];
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Validation Préscolaire - Directeur des Études</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.0/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <style>
        body { background: #F8F9FA; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; padding: 24px; }
        .card-custom { background: white; border-radius: 16px; padding: 24px; box-shadow: 0 2px 10px rgba(0,0,0,0.04); margin-bottom: 24px; }
        .badge-valeur { font-weight: 700; padding: 6px 12px; border-radius: 8px; font-size: 0.9rem; }
        .val-v { background-color: #D4EDDA; color: #155724; }
        .val-j { background-color: #FFF3CD; color: #856404; }
        .val-r { background-color: #F8D7DA; color: #721C24; }
    </style>
</head>
<body>

<div class="container my-4">
    <a href="admin_directeur_etudes_notes.php" class="btn btn-outline-secondary mb-3">
        <i class="fas fa-arrow-left"></i> Retour aux évaluations
    </a>

    <div class="card-custom">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h4 class="fw-bold text-dark mb-1">
                    <i class="fas fa-child text-warning"></i> Évaluation Préscolaire : <?= htmlspecialchars($infos_classe['classe_nom'] ?? '') ?>
                </h4>
                <p class="text-muted mb-0">Période : <strong><?= htmlspecialchars($infos_periode['libelle'] ?? '') ?></strong></p>
            </div>
            <div>
                <span class="badge bg-info text-dark p-2 fs-6">Statut : <?= strtoupper(htmlspecialchars($statut_actuel ?? 'soumis')) ?></span>
            </div>
        </div>
    </div>

    <?php if ($message): ?>
        <div class="alert alert-success rounded-3"><i class="fas fa-check-circle"></i> <?= htmlspecialchars($message) ?></div>
    <?php endif; ?>
    <?php if ($erreur): ?>
        <div class="alert alert-danger rounded-3"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($erreur) ?></div>
    <?php endif; ?>

    <?php if ($statut_actuel === 'rejete' && !empty($motif_actuel)): ?>
        <div class="alert alert-warning rounded-3">
            <i class="fas fa-exclamation-triangle"></i> <strong>Motif du rejet :</strong> <?= htmlspecialchars($motif_actuel) ?>
        </div>
    <?php endif; ?>

    <!-- Table d'affichage des évaluations -->
    <div class="card-custom">
        <h5 class="fw-bold mb-3"><i class="fas fa-list"></i> Grille des compétences acquises</h5>
        
        <?php if (!empty($eleves_evals)): ?>
            <div class="table-responsive">
                <table class="table table-bordered align-middle">
                    <thead class="table-light">
                        <tr>
                            <th>Élève</th>
                            <th>Compétence</th>
                            <th class="text-center" style="width: 150px;">Niveau d'acquisition</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($eleves_evals as $eleve_id => $data): ?>
                            <?php foreach ($data['competences'] as $index => $comp): ?>
                                <tr>
                                    <?php if ($index === 0): ?>
                                        <td rowspan="<?= count($data['competences']) ?>" class="fw-bold bg-light">
                                            <?= htmlspecialchars($data['nom']) ?>
                                        </td>
                                    <?php endif; ?>
                                    <td><?= htmlspecialchars($comp['nom']) ?></td>
                                    <td class="text-center">
                                        <?php 
                                            $val = strtoupper($comp['valeur']);
                                            $class = ($val === 'V') ? 'val-v' : (($val === 'J') ? 'val-j' : 'val-r');
                                            $label = ($val === 'V') ? 'V (Acquis)' : (($val === 'J') ? 'J (En cours)' : 'R (Non acquis)');
                                        ?>
                                        <span class="badge-valeur <?= $class ?>"><?= htmlspecialchars($label) ?></span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <!-- Formulaire de validation -->
            <form method="POST" class="mt-4">
                <div class="mb-3" id="motifContainer" style="display: none;">
                    <label class="form-label fw-bold">Motif du rejet (obligatoire si rejeté)</label>
                    <textarea name="motif_rejet" class="form-control" rows="2" placeholder="Saisissez la raison du rejet..."></textarea>
                </div>

                <div class="d-flex justify-content-end gap-2">
                    <button type="button" class="btn btn-outline-danger" onclick="toggleRejet()">
                        <i class="fas fa-times"></i> Rejeter la grille
                    </button>
                    <button type="submit" name="action_prescolaire" value="rejeter" id="btnRejeterSubmit" class="btn btn-danger" style="display: none;">
                        Confirmer le Rejet
                    </button>
                    <button type="submit" name="action_prescolaire" value="valider" class="btn btn-success" onclick="return confirm('Valider cette grille de compétences ?');">
                        <i class="fas fa-check"></i> Valider la grille
                    </button>
                </div>
            </form>

        <?php else: ?>
            <div class="text-center py-4 text-muted">Aucune évaluation enregistrée pour cette classe et cette période.</div>
        <?php endif; ?>
    </div>
</div>

<script>
function toggleRejet() {
    const container = document.getElementById('motifContainer');
    const btnSubmit = document.getElementById('btnRejeterSubmit');
    if (container.style.display === 'none') {
        container.style.display = 'block';
        btnSubmit.style.display = 'inline-block';
    } else {
        container.style.display = 'none';
        btnSubmit.style.display = 'none';
    }
}
</script>

</body>
</html>