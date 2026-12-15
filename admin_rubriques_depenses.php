<?php
// ============================================================
// admin_rubriques_depenses.php - Gestion des rubriques de dépenses
// ============================================================
session_start();

// Vérifier si l'utilisateur est connecté
if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';
require_once 'get_dashboard_url.php';

// ===== DÉTERMINER LE TYPE ET LE RÔLE DE L'UTILISATEUR =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';
$user_id = (int)($_SESSION['user_id'] ?? 0);

// Récupérer le rôle depuis la base de données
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

// Rôles autorisés
$roles_autorises = ['DAF', 'DG', 'DGA', 'PROMOTEUR', 'COMPTABLE'];

// Vérifier l'accès
if(!in_array($role_nom, $roles_autorises)) {
    header('Location: acces_refuse.php');
    exit;
}

// Utiliser la fonction centralisée pour déterminer le tableau de bord
$dashboard_url = getDashboardUrl($role_nom, $type_utilisateur);

// Récupérer les informations de l'utilisateur connecté
if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ? LIMIT 1");
} else {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ? AND actif = 1 LIMIT 1");
}
$stmt->execute([$user_id]);
$user = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

// ===== RÉCUPÉRER LES RUBRIQUES =====
$rubriques_list = [];
try {
    $stmt = $pdo->query("SELECT * FROM rubriques_depenses ORDER BY ordre_affichage, nom_rubrique");
    $rubriques_list = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch(PDOException $e) {
    $error = "Erreur lors de la récupération des rubriques : " . $e->getMessage();
}

// Variables pour les messages
$success = '';
$error = '';

// Traitement des actions
$action = $_GET['action'] ?? '';
$id = (int)($_GET['id'] ?? 0);

// Suppression
if ($action === 'delete' && $id > 0) {
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) as total FROM depenses WHERE id_rubrique_depense = ?");
        $stmt->execute([$id]);
        $count = $stmt->fetch(PDO::FETCH_ASSOC)['total'];
        
        if ($count > 0) {
            $error = "Impossible de supprimer cette rubrique car elle est utilisée dans $count dépense(s).";
        } else {
            $stmt = $pdo->prepare("DELETE FROM rubriques_depenses WHERE id_rubrique_depense = ?");
            $stmt->execute([$id]);
            $success = "Rubrique supprimée avec succès !";
            $stmt = $pdo->query("SELECT * FROM rubriques_depenses ORDER BY ordre_affichage, nom_rubrique");
            $rubriques_list = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch(PDOException $e) {
        $error = "Erreur lors de la suppression : " . $e->getMessage();
    }
}

// Activation/Désactivation
if ($action === 'toggle' && $id > 0) {
    try {
        $stmt = $pdo->prepare("UPDATE rubriques_depenses SET actif = NOT actif WHERE id_rubrique_depense = ?");
        $stmt->execute([$id]);
        $success = "Statut de la rubrique modifié avec succès !";
        $stmt = $pdo->query("SELECT * FROM rubriques_depenses ORDER BY ordre_affichage, nom_rubrique");
        $rubriques_list = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch(PDOException $e) {
        $error = "Erreur lors de la modification : " . $e->getMessage();
    }
}

// Ajout ou modification
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $nom_rubrique = trim($_POST['nom_rubrique'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $couleur = trim($_POST['couleur'] ?? '#EF4444');
    $icone = trim($_POST['icone'] ?? 'fa-file-invoice-dollar');
    $ordre_affichage = (int)($_POST['ordre_affichage'] ?? 0);
    $edit_id = (int)($_POST['edit_id'] ?? 0);
    
    $errors = [];
    if (empty($nom_rubrique)) $errors[] = "Le nom de la rubrique est obligatoire.";
    if (empty($couleur)) $errors[] = "La couleur est obligatoire.";
    
    if (empty($errors)) {
        try {
            if ($edit_id > 0) {
                $sql = "UPDATE rubriques_depenses SET 
                        nom_rubrique = ?, description = ?, couleur = ?, 
                        icone = ?, ordre_affichage = ?, updated_at = NOW()
                        WHERE id_rubrique_depense = ?";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([$nom_rubrique, $description, $couleur, $icone, $ordre_affichage, $edit_id]);
                $success = "Rubrique modifiée avec succès !";
            } else {
                $sql = "INSERT INTO rubriques_depenses (nom_rubrique, description, couleur, icone, ordre_affichage) 
                        VALUES (?, ?, ?, ?, ?)";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([$nom_rubrique, $description, $couleur, $icone, $ordre_affichage]);
                $success = "Rubrique ajoutée avec succès !";
            }
            $stmt = $pdo->query("SELECT * FROM rubriques_depenses ORDER BY ordre_affichage, nom_rubrique");
            $rubriques_list = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch(PDOException $e) {
            $error = "Erreur lors de l'enregistrement : " . $e->getMessage();
        }
    } else {
        $error = implode("<br>", $errors);
    }
}

// Préparer les données pour l'édition
$edit_data = [];
if ($action === 'edit' && $id > 0) {
    foreach ($rubriques_list as $rubrique) {
        if ($rubrique['id_rubrique_depense'] == $id) {
            $edit_data = $rubrique;
            break;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Rubriques de Dépenses - CSHA</title>
    <link href="unified_style.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body>
    <div class="sidebar">
        <div class="brand">
            <img src="de.jpg" alt="Logo CSHA">
            <span>CSHA</span>
        </div>
        <ul>
            <li><a href="<?= htmlspecialchars($dashboard_url) ?>"><i class="fas fa-home"></i> Tableau de bord</a></li>
            <li><a href="admin_rubriques.php"><i class="fas fa-tags"></i> Rubriques frais</a></li>
            <li><a href="admin_frais.php"><i class="fas fa-money-bill"></i> Types de frais</a></li>
            <li><a href="admin_paiements.php"><i class="fas fa-credit-card"></i> Paiements</a></li>
            <li><a href="admin_depenses.php"><i class="fas fa-file-invoice-dollar"></i> Dépenses</a></li>
            <li><a href="admin_rubriques_depenses.php" class="active"><i class="fas fa-list"></i> Rubriques dépenses</a></li>
            <li><a href="admin_fournisseurs.php"><i class="fas fa-truck"></i> Fournisseurs</a></li>
        </ul>
        <a href="logout.php" class="logout-btn">
            <i class="fas fa-sign-out-alt"></i> Déconnexion
        </a>
    </div>

    <div class="main">
        <div class="topbar">
            <h1>
                <img src="de.jpg" alt="Logo CSHA">
                <i class="fas fa-list"></i> Gestion des Rubriques de Dépenses
            </h1>
            <div class="user-info">
                <div class="avatar"><?= strtoupper(substr($user['nom'] ?? 'U', 0, 1)) ?></div>
                <div>
                    <div class="name"><?= htmlspecialchars($user['nom'] ?? 'Utilisateur') ?></div>
                    <div class="role"><?= htmlspecialchars($role_nom) ?></div>
                </div>
            </div>
        </div>

        <?php if ($success): ?>
            <div class="alert alert-success">
                <i class="fas fa-check-circle"></i>
                <?= $success ?>
            </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="alert alert-error">
                <i class="fas fa-exclamation-triangle"></i>
                <?= $error ?>
            </div>
        <?php endif; ?>

        <div class="search-bar">
            <form method="POST" action="" class="search-form">
                <input type="hidden" name="edit_id" value="<?= $edit_data['id_rubrique_depense'] ?? '' ?>">
                
                <div class="form-group">
                    <label>Nom de la rubrique <span class="required">*</span></label>
                    <input type="text" name="nom_rubrique" value="<?= htmlspecialchars($edit_data['nom_rubrique'] ?? '') ?>" required>
                </div>
                
                <div class="form-group">
                    <label>Description</label>
                    <textarea name="description" rows="2"><?= htmlspecialchars($edit_data['description'] ?? '') ?></textarea>
                </div>
                
                <div class="form-group">
                    <label>Couleur</label>
                    <input type="color" name="couleur" value="<?= htmlspecialchars($edit_data['couleur'] ?? '#EF4444') ?>" style="height: 40px;">
                </div>
                
                <div class="form-group">
                    <label>Icône (Font Awesome)</label>
                    <input type="text" name="icone" value="<?= htmlspecialchars($edit_data['icone'] ?? 'fa-file-invoice-dollar') ?>" placeholder="fa-file-invoice-dollar">
                </div>
                
                <div class="form-group">
                    <label>Ordre d'affichage</label>
                    <input type="number" name="ordre_affichage" value="<?= $edit_data['ordre_affichage'] ?? 0 ?>" min="0">
                </div>
                
                <button type="submit" class="btn btn-add">
                    <i class="fas fa-save"></i> 
                    <?= !empty($edit_data) ? 'Modifier' : 'Ajouter' ?>
                </button>
                
                <?php if (!empty($edit_data)): ?>
                    <a href="admin_rubriques_depenses.php" class="btn btn-delete">
                        <i class="fas fa-times"></i> Annuler
                    </a>
                <?php endif; ?>
            </form>
        </div>

        <div class="table-container">
            <div class="table-wrapper">
                <table>
                    <thead>
                        <tr>
                            <th>Ordre</th>
                            <th>Icône</th>
                            <th>Nom</th>
                            <th>Description</th>
                            <th>Couleur</th>
                            <th>Statut</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rubriques_list as $rubrique): ?>
                            <tr>
                                <td><?= $rubrique['ordre_affichage'] ?></td>
                                <td><i class="fas <?= $rubrique['icone'] ?>" style="color: <?= $rubrique['couleur'] ?>"></i></td>
                                <td><strong><?= htmlspecialchars($rubrique['nom_rubrique']) ?></strong></td>
                                <td><?= htmlspecialchars(substr($rubrique['description'] ?? '', 0, 50)) ?></td>
                                <td>
                                    <span style="display: inline-block; width: 30px; height: 30px; background: <?= $rubrique['couleur'] ?>; border-radius: 50%; border: 2px solid var(--surface);"></span>
                                    <code><?= $rubrique['couleur'] ?></code>
                                </td>
                                <td>
                                    <?php if ($rubrique['actif']): ?>
                                        <span class="badge-statut statut-payee">Actif</span>
                                    <?php else: ?>
                                        <span class="badge-statut statut-en_attente">Inactif</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="actions-cell">
                                        <a href="admin_rubriques_depenses.php?action=edit&id=<?= $rubrique['id_rubrique_depense'] ?>" class="btn-edit">
                                            <i class="fas fa-edit"></i>
                                        </a>
                                        <a href="admin_rubriques_depenses.php?action=toggle&id=<?= $rubrique['id_rubrique_depense'] ?>" class="btn-pay">
                                            <i class="fas <?= $rubrique['actif'] ? 'fa-eye-slash' : 'fa-eye' ?>"></i>
                                        </a>
                                        <a href="admin_rubriques_depenses.php?action=delete&id=<?= $rubrique['id_rubrique_depense'] ?>" class="btn-delete" onclick="return confirm('Êtes-vous sûr de vouloir supprimer cette rubrique ?');">
                                            <i class="fas fa-trash"></i>
                                        </a>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</body>
</html>