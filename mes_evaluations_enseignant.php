<?php
// mes_evaluations_enseignant.php - Suivi des évaluations de l'enseignant
// (brouillons modifiables, envoi pour validation, statut de validation)
session_start();

if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// ===== DÉTERMINER L'ENSEIGNANT =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$user_id = $_SESSION['user_id'];

if($type_utilisateur == 'enseignant') {
    $stmt = $pdo->prepare("SELECT * FROM enseignants WHERE id_enseignant = ?");
    $stmt->execute([$user_id]);
    $enseignant_data = $stmt->fetch();

    if(!$enseignant_data || $enseignant_data['actif'] != 1) {
        header('Location: logout.php');
        exit;
    }
} else {
    $stmt = $pdo->prepare("SELECT * FROM enseignants WHERE id_utilisateur = ?");
    $stmt->execute([$user_id]);
    $enseignant_data = $stmt->fetch();
}
$id_enseignant = (int)($enseignant_data['id_enseignant'] ?? 0);

// ===== VÉRIFICATION DE PROPRIÉTÉ =====
// Pas de colonne "créé par" sur evaluations : on considère qu'une évaluation appartient
// à cet enseignant si elle porte sur une matière/classe qui lui est affectée
// (même logique de filtrage que les pages de saisie).
function evaluationAppartientEnseignant(PDO $pdo, int $id_evaluation, int $id_enseignant): bool
{
    $stmt = $pdo->prepare("
        SELECT 1 FROM evaluations ev
        JOIN matieres_classes mc ON mc.id_matiere = ev.id_matiere AND mc.id_classe = ev.id_classe
        WHERE ev.id_evaluation = ? AND mc.id_enseignant = ?
    ");
    $stmt->execute([$id_evaluation, $id_enseignant]);
    return (bool) $stmt->fetchColumn();
}

// ===== ACTIONS =====
$message = '';
$erreur = '';

if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action'])) {

    // --- Envoi pour validation ---
    if($_POST['action'] == 'envoyer_validation') {
        $id_evaluation = (int)$_POST['id_evaluation'];
        if (!evaluationAppartientEnseignant($pdo, $id_evaluation, $id_enseignant)) {
            $erreur = "Évaluation introuvable ou non autorisée.";
        } else {
            $stmt = $pdo->prepare("
                UPDATE evaluations
                SET statut = 'ENVOYE', date_envoi = NOW(), envoye_par = ?
                WHERE id_evaluation = ? AND statut IN ('BROUILLON', 'REJETE')
            ");
            $stmt->execute([$id_enseignant, $id_evaluation]);
            $message = "Évaluation envoyée pour validation.";
        }
    }

    // --- Modification d'un brouillon (ou d'une évaluation rejetée) ---
    if($_POST['action'] == 'modifier_evaluation') {
        $id_evaluation = (int)$_POST['id_evaluation'];
        $libelle = trim($_POST['libelle_evaluation'] ?? '');
        $date_evaluation = $_POST['date_evaluation'] ?? '';
        $notes = $_POST['notes'] ?? [];

        if (!evaluationAppartientEnseignant($pdo, $id_evaluation, $id_enseignant)) {
            $erreur = "Évaluation introuvable ou non autorisée.";
        } elseif (empty($libelle) || empty($date_evaluation)) {
            $erreur = "Veuillez remplir tous les champs obligatoires.";
        } else {
            // On ne peut modifier qu'un brouillon ou une évaluation rejetée
            $stmt = $pdo->prepare("SELECT statut FROM evaluations WHERE id_evaluation = ?");
            $stmt->execute([$id_evaluation]);
            $statutActuel = $stmt->fetchColumn();

            if (!in_array($statutActuel, ['BROUILLON', 'REJETE'], true)) {
                $erreur = "Cette évaluation n'est plus modifiable (statut : $statutActuel).";
            } else {
                try {
                    $pdo->beginTransaction();

                    $stmt = $pdo->prepare("
                        UPDATE evaluations SET libelle = ?, date_evaluation = ?
                        WHERE id_evaluation = ?
                    ");
                    $stmt->execute([$libelle, $date_evaluation, $id_evaluation]);

                    $stmtCheck = $pdo->prepare("SELECT id_note FROM notes WHERE id_eleve = ? AND id_evaluation = ?");
                    $stmtInsert = $pdo->prepare("INSERT INTO notes (id_eleve, id_evaluation, note) VALUES (?, ?, ?)");
                    $stmtUpdate = $pdo->prepare("UPDATE notes SET note = ? WHERE id_note = ?");
                    $stmtDelete = $pdo->prepare("DELETE FROM notes WHERE id_note = ?");

                    foreach ($notes as $id_eleve => $valeur) {
                        $stmtCheck->execute([(int)$id_eleve, $id_evaluation]);
                        $id_note = $stmtCheck->fetchColumn();

                        if ($valeur === '' || $valeur === null) {
                            if ($id_note) {
                                $stmtDelete->execute([$id_note]); // note retirée par l'enseignant
                            }
                            continue;
                        }

                        $valeur = (float)$valeur;
                        if ($valeur < 0 || $valeur > 20) {
                            continue;
                        }

                        if ($id_note) {
                            $stmtUpdate->execute([$valeur, $id_note]);
                        } else {
                            $stmtInsert->execute([(int)$id_eleve, $id_evaluation, $valeur]);
                        }
                    }

                    $pdo->commit();
                    $message = "Modifications enregistrées.";
                } catch (PDOException $e) {
                    $pdo->rollBack();
                    $erreur = "Erreur lors de la modification : " . $e->getMessage();
                }
            }
        }
    }
}

// ===== LISTE DES ÉVALUATIONS DE L'ENSEIGNANT =====
$stmt = $pdo->prepare("
    SELECT ev.id_evaluation, ev.libelle, ev.date_evaluation, ev.statut,
           ev.date_envoi, ev.date_validation, ev.commentaire_validation,
           m.libelle AS matiere_libelle, c.libelle AS classe_libelle, n.libelle AS niveau_libelle
    FROM evaluations ev
    JOIN matieres_classes mc ON mc.id_matiere = ev.id_matiere AND mc.id_classe = ev.id_classe
    JOIN matieres m ON m.id_matiere = ev.id_matiere
    JOIN classes c ON c.id_classe = ev.id_classe
    JOIN niveaux n ON n.id_niveau = c.id_niveau
    WHERE mc.id_enseignant = ? AND (ev.archive IS NULL OR ev.archive = 0)
    ORDER BY ev.date_evaluation DESC
");
$stmt->execute([$id_enseignant]);
$evaluations = $stmt->fetchAll();

// ===== CHARGEMENT DU FORMULAIRE D'ÉDITION (si demandé) =====
$evaluationEnEdition = null;
$elevesEdition = [];
$notesExistantes = [];

$id_edit = (int)($_GET['edit'] ?? 0);
if ($id_edit && evaluationAppartientEnseignant($pdo, $id_edit, $id_enseignant)) {
    $stmt = $pdo->prepare("
        SELECT ev.*, m.libelle AS matiere_libelle, c.libelle AS classe_libelle
        FROM evaluations ev
        JOIN matieres m ON m.id_matiere = ev.id_matiere
        JOIN classes c ON c.id_classe = ev.id_classe
        WHERE ev.id_evaluation = ?
    ");
    $stmt->execute([$id_edit]);
    $evaluationEnEdition = $stmt->fetch();

    if ($evaluationEnEdition && in_array($evaluationEnEdition['statut'], ['BROUILLON', 'REJETE'], true)) {
        $stmt = $pdo->prepare("
            SELECT e.id_eleve, e.nom, e.prenom, e.matricule
            FROM eleves e
            JOIN inscriptions i ON e.id_eleve = i.id_eleve
            WHERE i.id_classe = ? AND e.statut = 'ACTIF'
            ORDER BY e.nom, e.prenom
        ");
        $stmt->execute([$evaluationEnEdition['id_classe']]);
        $elevesEdition = $stmt->fetchAll();

        $stmt = $pdo->prepare("SELECT id_eleve, note FROM notes WHERE id_evaluation = ?");
        $stmt->execute([$id_edit]);
        $notesExistantes = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    } else {
        $evaluationEnEdition = null; // plus modifiable, on ignore la demande d'édition
    }
}

$labelsStatut = [
    'BROUILLON' => ['Brouillon', 'secondary'],
    'ENVOYE'    => ['En attente de validation', 'warning'],
    'VALIDE'    => ['Validée', 'success'],
    'REJETE'    => ['Rejetée', 'danger'],
];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mes évaluations - Centre Scolaire Henri Asnath</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.0/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    <style>
        :root {
            --primary: #4CAF50; --primary-light: #E8F5E9; --navy: #1A2A3A;
            --gray-light: #F8F9FA; --gray: #A0AEC0; --text-dark: #2D3748;
            --success: #48BB78; --danger: #FC8181; --warning: #F6AD55;
        }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Inter', sans-serif; background: var(--gray-light); min-height: 100vh; }
        .container-custom { max-width: 1100px; margin: 0 auto; padding: 24px; }
        .header { background: white; border-radius: 16px; padding: 24px; margin-bottom: 24px; box-shadow: 0 2px 10px rgba(0,0,0,0.04); }
        .card-custom { background: white; border-radius: 16px; padding: 24px; box-shadow: 0 2px 10px rgba(0,0,0,0.04); margin-bottom: 24px; }
        .back-link { display: inline-flex; align-items: center; gap: 8px; color: var(--gray); text-decoration: none; font-weight: 500; margin-bottom: 16px; }
        .back-link:hover { color: var(--primary); }
        .alert-custom { border-radius: 12px; border: none; }
        .eval-row { border: 1px solid #e9ecef; border-radius: 12px; padding: 16px 20px; margin-bottom: 12px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; }
        .eval-row .titre { font-weight: 600; color: var(--navy); }
        .eval-row .sous-titre { font-size: 0.8rem; color: var(--gray); }
        .eval-row .rejet-motif { font-size: 0.8rem; color: var(--danger); margin-top: 4px; }
        .btn-sm-custom { font-size: 0.8rem; padding: 6px 14px; border-radius: 8px; border: none; font-weight: 600; }
        .btn-modifier { background: var(--navy); color: white; }
        .btn-envoyer { background: var(--primary); color: white; }
        .note-input { width: 80px; padding: 8px 12px; border: 2px solid #e9ecef; border-radius: 8px; font-weight: 600; text-align: center; }
        .eleve-row { border-bottom: 1px solid #f1f3f5; padding: 12px 0; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; }
    </style>
</head>
<body>
<div class="container-custom">
    <a href="admin_enseignant_dashboard.php" class="back-link"><i class="fas fa-arrow-left"></i> Retour au tableau de bord</a>
    <h4 style="color: var(--navy); font-weight: 700; margin-bottom: 20px;">
        <i class="fas fa-tasks" style="color: var(--primary);"></i> Mes évaluations
    </h4>

    <?php if($message): ?>
    <div class="alert alert-success alert-custom"><i class="fas fa-check-circle"></i> <?= htmlspecialchars($message) ?></div>
    <?php endif; ?>
    <?php if($erreur): ?>
    <div class="alert alert-danger alert-custom"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($erreur) ?></div>
    <?php endif; ?>

    <?php if ($evaluationEnEdition): ?>
    <!-- ===== FORMULAIRE D'ÉDITION D'UN BROUILLON / ÉVALUATION REJETÉE ===== -->
    <div class="card-custom">
        <h6 style="color: var(--navy); font-weight: 700; margin-bottom: 16px;">
            <i class="fas fa-edit" style="color: var(--primary);"></i> Modifier :
            <?= htmlspecialchars($evaluationEnEdition['matiere_libelle']) ?> —
            <?= htmlspecialchars($evaluationEnEdition['classe_libelle']) ?>
        </h6>

        <?php if ($evaluationEnEdition['statut'] === 'REJETE' && $evaluationEnEdition['commentaire_validation']): ?>
        <div class="alert alert-danger alert-custom">
            <i class="fas fa-exclamation-circle"></i> Motif du rejet : <?= htmlspecialchars($evaluationEnEdition['commentaire_validation']) ?>
        </div>
        <?php endif; ?>

        <form method="POST">
            <input type="hidden" name="action" value="modifier_evaluation">
            <input type="hidden" name="id_evaluation" value="<?= $evaluationEnEdition['id_evaluation'] ?>">

            <div class="row g-3 mb-4">
                <div class="col-md-8">
                    <label class="form-label">Libellé de l'évaluation</label>
                    <input type="text" name="libelle_evaluation" class="form-control" required
                           value="<?= htmlspecialchars($evaluationEnEdition['libelle']) ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label">Date</label>
                    <input type="date" name="date_evaluation" class="form-control" required
                           value="<?= htmlspecialchars($evaluationEnEdition['date_evaluation']) ?>">
                </div>
            </div>

            <h6 style="color: var(--navy); font-weight: 600; margin-bottom: 12px;">Notes</h6>
            <?php foreach($elevesEdition as $eleve): ?>
            <div class="eleve-row">
                <div>
                    <strong><?= htmlspecialchars($eleve['prenom'] . ' ' . $eleve['nom']) ?></strong>
                    <div style="font-size: 0.8rem; color: var(--gray);"><?= htmlspecialchars($eleve['matricule']) ?></div>
                </div>
                <input type="number" name="notes[<?= $eleve['id_eleve'] ?>]" class="note-input"
                       min="0" max="20" step="0.5" placeholder="--"
                       value="<?= isset($notesExistantes[$eleve['id_eleve']]) ? htmlspecialchars($notesExistantes[$eleve['id_eleve']]) : '' ?>">
            </div>
            <?php endforeach; ?>

            <div class="d-flex justify-content-end gap-2 mt-4">
                <a href="mes_evaluations_enseignant.php" class="btn btn-outline-secondary btn-sm-custom">Annuler</a>
                <button type="submit" class="btn btn-sm-custom btn-modifier">
                    <i class="fas fa-save"></i> Enregistrer les modifications
                </button>
            </div>
        </form>
    </div>
    <?php endif; ?>

    <!-- ===== LISTE DES ÉVALUATIONS ===== -->
    <div class="card-custom">
        <h6 style="color: var(--navy); font-weight: 700; margin-bottom: 16px;">
            <i class="fas fa-list" style="color: var(--primary);"></i> Historique
        </h6>

        <?php if (empty($evaluations)): ?>
        <div class="text-center text-muted py-4">Aucune évaluation créée pour le moment.</div>
        <?php endif; ?>

        <?php foreach($evaluations as $ev):
            [$labelStatut, $couleurStatut] = $labelsStatut[$ev['statut']] ?? [$ev['statut'], 'secondary'];
        ?>
        <div class="eval-row">
            <div>
                <div class="titre">
                    <?= htmlspecialchars($ev['libelle']) ?> —
                    <?= htmlspecialchars($ev['matiere_libelle']) ?>
                </div>
                <div class="sous-titre">
                    <?= htmlspecialchars($ev['classe_libelle']) ?> (<?= htmlspecialchars($ev['niveau_libelle']) ?>)
                    · <?= date('d/m/Y', strtotime($ev['date_evaluation'])) ?>
                </div>
                <?php if ($ev['statut'] === 'REJETE' && $ev['commentaire_validation']): ?>
                <div class="rejet-motif"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($ev['commentaire_validation']) ?></div>
                <?php endif; ?>
            </div>

            <div class="d-flex align-items-center gap-2 flex-wrap">
                <span class="badge bg-<?= $couleurStatut ?>"><?= htmlspecialchars($labelStatut) ?></span>

                <?php if (in_array($ev['statut'], ['BROUILLON', 'REJETE'], true)): ?>
                    <a href="?edit=<?= $ev['id_evaluation'] ?>" class="btn-sm-custom btn-modifier">
                        <i class="fas fa-edit"></i> Modifier
                    </a>
                    <form method="POST" style="display:inline;" onsubmit="return confirm('Envoyer cette évaluation pour validation ? Vous ne pourrez plus la modifier tant qu\'elle n\'est pas rejetée.');">
                        <input type="hidden" name="action" value="envoyer_validation">
                        <input type="hidden" name="id_evaluation" value="<?= $ev['id_evaluation'] ?>">
                        <button type="submit" class="btn-sm-custom btn-envoyer">
                            <i class="fas fa-paper-plane"></i> Envoyer pour validation
                        </button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
</div>
</body>
</html>
