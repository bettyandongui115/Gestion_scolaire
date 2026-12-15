<?php
// admin_tarifs.php / admin_daf.php
session_start();

if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';
$user_id = (int)($_SESSION['user_id'] ?? 0);

$roles_financiers = ['DAF', 'DG', 'DGA', 'PROMOTEUR'];

$role = null;
if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role
        FROM utilisateurs u
        INNER JOIN roles r ON r.id_role = u.id_role
        WHERE u.id_utilisateur = ?
        LIMIT 1
    ");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch(PDO::FETCH_ASSOC);
} elseif ($type_utilisateur === 'personnel') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role
        FROM personnel_administratif p
        INNER JOIN roles r ON r.id_role = p.id_role
        WHERE p.id_personnel = ? AND p.actif = 1
        LIMIT 1
    ");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch(PDO::FETCH_ASSOC);
}

$role_nom = $role['nom_role'] ?? '';
$_SESSION['role_nom'] = $role_nom;

if(!in_array($role_nom, $roles_financiers)) {
    header('Location: acces_refuse.php');
    exit;
}

$message = '';
$message_type = '';

// ===== SUPPRESSION D'UN TARIF =====
if (isset($_GET['action']) && $_GET['action'] === 'supprimer' && isset($_GET['id'])) {
    $id_tarif = (int)$_GET['id'];
    $stmt = $pdo->prepare("DELETE FROM tarifs_horaires WHERE id_tarif = ?");
    if ($stmt->execute([$id_tarif])) {
        $message = "Le tarif a été supprimé avec succès.";
        $message_type = "success";
    } else {
        $message = "Erreur lors de la suppression du tarif.";
        $message_type = "danger";
    }
}

// ===== AJOUT / MODIFICATION DE TARIFS =====
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id_tarif = $_POST['id_tarif'] ?? null;
    $matieres_selected = $_POST['id_matieres'] ?? [];
    $id_niveau = (int)($_POST['id_niveau'] ?? 0);
    $taux_horaire = (float)($_POST['taux_horaire'] ?? 0);

    if (empty($matieres_selected)) {
        $message = "Veuillez cocher au moins une matière.";
        $message_type = "warning";
    } elseif ($id_niveau <= 0 || $taux_horaire < 0) {
        $message = "Veuillez choisir un niveau et indiquer un taux horaire valide.";
        $message_type = "warning";
    } else {
        try {
            // Modification
            if (!empty($id_tarif)) {
                $id_matiere = (int)$matieres_selected[0];
                $stmt = $pdo->prepare("
                    UPDATE tarifs_horaires 
                    SET id_matiere = ?, id_niveau = ?, taux_horaire = ? 
                    WHERE id_tarif = ?
                ");
                $stmt->execute([$id_matiere, $id_niveau, $taux_horaire, $id_tarif]);
                $message = "Tarif mis à jour avec succès.";
                $message_type = "success";
            } 
            // Ajout multiple
            else {
                $stmt = $pdo->prepare("
                    INSERT INTO tarifs_horaires (id_matiere, id_niveau, taux_horaire) 
                    VALUES (?, ?, ?)
                    ON DUPLICATE KEY UPDATE taux_horaire = VALUES(taux_horaire)
                ");
                
                $count = 0;
                foreach ($matieres_selected as $id_mat) {
                    $id_mat = (int)$id_mat;
                    if ($id_mat > 0) {
                        $stmt->execute([$id_mat, $id_niveau, $taux_horaire]);
                        $count++;
                    }
                }

                if ($count > 0) {
                    $message = "$count tarif(s) enregistré(s) avec succès.";
                    $message_type = "success";
                }
            }
        } catch (PDOException $e) {
            $message = "Erreur SQL : " . $e->getMessage();
            $message_type = "danger";
        }
    }
}

// ===== RÉCUPÉRATION DES NIVEAUX =====
// On récupère TOUS les niveaux pour éviter de masquer des options si la colonne libelle varie
$niveaux = $pdo->query("SELECT * FROM niveaux ORDER BY libelle ASC")->fetchAll();

// ===== RÉCUPÉRATION DES MATIÈRES =====
$matieres = $pdo->query("SELECT * FROM matieres ORDER BY libelle ASC")->fetchAll();

// ===== RÉCUPÉRATION DE LA LISTE DES TARIFS (REQUÊTE CORRIGÉE) =====
// Utilisation de LEFT JOIN et suppression du WHERE restrictif pour garantit le chargement de toutes les données
$sql_tarifs = "
    SELECT 
        th.id_tarif,
        th.id_matiere,
        th.id_niveau,
        th.taux_horaire,
        COALESCE(m.libelle, 'Matière inconnue') AS matiere_nom, 
        COALESCE(n.libelle, 'Niveau inconnu') AS niveau_nom 
    FROM tarifs_horaires th
    LEFT JOIN matieres m ON th.id_matiere = m.id_matiere
    LEFT JOIN niveaux n ON th.id_niveau = n.id_niveau
    ORDER BY m.libelle ASC, n.libelle ASC
";
$tarifs = $pdo->query($sql_tarifs)->fetchAll();
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestion des Tarifs Horaires</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.0/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Inter', sans-serif; background-color: #f8f9fa; color: #2d3748; }
        .card { border-radius: 12px; border: none; box-shadow: 0 2px 10px rgba(0,0,0,0.05); }
        .btn-primary { background-color: #4A6CF7; border-color: #4A6CF7; }
        .btn-primary:hover { background-color: #3b5bd9; }
        .table th { background-color: #1A2A3A; color: white; border: none; }
        .checkbox-dropdown-container {
            max-height: 180px;
            overflow-y: auto;
            border: 1px solid #ced4da;
            border-radius: 6px;
            padding: 8px 12px;
            background-color: #ffffff;
        }
        .form-check { margin-bottom: 6px; }
        .form-check:last-child { margin-bottom: 0; }
    </style>
</head>
<body>

<div class="container py-5">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h3 class="fw-bold mb-1"><i class="fas fa-coins text-warning me-2"></i>Tarifs horaires des prestataires</h3>
            <p class="text-muted mb-0">Définissez le <strong>taux horaire</strong> des enseignants prestataires.</p>
        </div>
        <a href="admin_daf.php" class="btn btn-outline-secondary">
            <i class="fas fa-arrow-left me-1"></i> Retour au tableau de bord
        </a>
    </div>

    <?php if (!empty($message)): ?>
        <div class="alert alert-<?= $message_type ?> alert-dismissible fade show" role="alert">
            <?= htmlspecialchars($message) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <div class="row g-4">
        <!-- FORMULAIRE -->
        <div class="col-lg-4">
            <div class="card p-4">
                <h5 class="fw-bold mb-3" id="formTitle"><i class="fas fa-plus-circle me-2 text-primary"></i>Ajouter un taux horaire</h5>
                
                <form action="<?= htmlspecialchars($_SERVER['PHP_SELF']) ?>" method="POST" id="tarifForm" onsubmit="return validateForm()">
                    <input type="hidden" name="id_tarif" id="id_tarif" value="">

                    <div class="mb-3">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <label class="form-label font-weight-bold mb-0">Matières concernées</label>
                            <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none" id="btnToggleAll" onclick="toggleSelectAll()">Tout cocher</button>
                        </div>
                        
                        <div class="checkbox-dropdown-container">
                            <?php if (!empty($matieres)): ?>
                                <?php foreach ($matieres as $m): ?>
                                    <div class="form-check">
                                        <input class="form-check-input matiere-checkbox" 
                                               type="checkbox" 
                                               name="id_matieres[]" 
                                               value="<?= $m['id_matiere'] ?>" 
                                               id="mat_<?= $m['id_matiere'] ?>">
                                        <label class="form-check-label" for="mat_<?= $m['id_matiere'] ?>">
                                            <?= htmlspecialchars($m['libelle']) ?>
                                        </label>
                                    </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <span class="text-muted small">Aucune matière trouvée en BD.</span>
                            <?php endif; ?>
                        </div>
                        <small class="text-muted d-block mt-1">Cochez une ou plusieurs matières.</small>
                    </div>

                    <div class="mb-3">
                        <label for="id_niveau" class="form-label font-weight-bold">Niveau</label>
                        <select class="form-select" name="id_niveau" id="id_niveau" required>
                            <option value="">-- Sélectionner un niveau --</option>
                            <?php foreach ($niveaux as $n): ?>
                                <option value="<?= $n['id_niveau'] ?>"><?= htmlspecialchars($n['libelle']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label for="taux_horaire" class="form-label font-weight-bold">Taux horaire prestataire (FCFA / heure)</label>
                        <div class="input-group">
                            <input type="number" step="50" min="0" class="form-control" name="taux_horaire" id="taux_horaire" placeholder="Ex: 3000" required>
                            <span class="input-group-text">FCFA</span>
                        </div>
                    </div>

                    <div class="d-grid gap-2">
                        <button type="submit" class="btn btn-primary fw-semibold"><i class="fas fa-save me-1"></i> Enregistrer</button>
                        <button type="button" class="btn btn-light text-muted d-none" id="btnCancel" onclick="resetForm()">Annuler la modification</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- TABLEAU DES TARIFS -->
        <div class="col-lg-8">
            <div class="card p-4">
                <h5 class="fw-bold mb-3"><i class="fas fa-list me-2 text-primary"></i>Grille des taux horaires</h5>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Matière</th>
                                <th>Niveau</th>
                                <th>Taux horaire</th>
                                <th class="text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (count($tarifs) > 0): ?>
                                <?php foreach ($tarifs as $t): ?>
                                    <tr>
                                        <td><strong><?= htmlspecialchars($t['matiere_nom']) ?></strong></td>
                                        <td><span class="badge bg-light text-dark border"><?= htmlspecialchars($t['niveau_nom']) ?></span></td>
                                        <td><span class="fw-bold text-success"><?= number_format($t['taux_horaire'], 0, ',', ' ') ?> FCFA / heure</span></td>
                                        <td class="text-end">
                                            <button class="btn btn-sm btn-outline-primary me-1" 
                                                    onclick="editTarif(<?= $t['id_tarif'] ?>, <?= $t['id_matiere'] ?>, <?= $t['id_niveau'] ?>, <?= $t['taux_horaire'] ?>)">
                                                <i class="fas fa-edit"></i>
                                            </button>
                                            <a href="<?= htmlspecialchars($_SERVER['PHP_SELF']) ?>?action=supprimer&id=<?= $t['id_tarif'] ?>" 
                                               class="btn btn-sm btn-outline-danger" 
                                               onclick="return confirm('Êtes-vous sûr de vouloir supprimer ce tarif ?');">
                                                <i class="fas fa-trash"></i>
                                            </a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="4" class="text-center py-4 text-muted">
                                        <i class="fas fa-info-circle mb-2" style="font-size: 1.5rem;"></i>
                                        <p class="mb-0">Aucun tarif horaire n'est présent dans la base de données.</p>
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.0/js/bootstrap.bundle.min.js"></script>
<script>
    let allSelected = false;

    function toggleSelectAll() {
        const checkboxes = document.querySelectorAll('.matiere-checkbox');
        allSelected = !allSelected;
        checkboxes.forEach(cb => cb.checked = allSelected);
        document.getElementById('btnToggleAll').innerText = allSelected ? 'Tout décocher' : 'Tout cocher';
    }

    function validateForm() {
        const checked = document.querySelectorAll('.matiere-checkbox:checked');
        if (checked.length === 0) {
            alert('Veuillez cocher au moins une matière.');
            return false;
        }
        return true;
    }

    function editTarif(id, idMatiere, idNiveau, taux) {
        document.getElementById('id_tarif').value = id;
        
        const checkboxes = document.querySelectorAll('.matiere-checkbox');
        checkboxes.forEach(cb => cb.checked = false);
        
        const targetCb = document.getElementById('mat_' + idMatiere);
        if (targetCb) {
            targetCb.checked = true;
        }

        document.getElementById('id_niveau').value = idNiveau;
        document.getElementById('taux_horaire').value = taux;

        document.getElementById('formTitle').innerHTML = '<i class="fas fa-edit me-2 text-primary"></i>Modifier le taux horaire';
        document.getElementById('btnCancel').classList.remove('d-none');
    }

    function resetForm() {
        document.getElementById('id_tarif').value = '';
        
        const checkboxes = document.querySelectorAll('.matiere-checkbox');
        checkboxes.forEach(cb => cb.checked = false);
        allSelected = false;
        document.getElementById('btnToggleAll').innerText = 'Tout cocher';

        document.getElementById('id_niveau').value = '';
        document.getElementById('taux_horaire').value = '';

        document.getElementById('formTitle').innerHTML = '<i class="fas fa-plus-circle me-2 text-primary"></i>Ajouter un taux horaire';
        document.getElementById('btnCancel').add('d-none');
    }
</script>
</body>
</html>