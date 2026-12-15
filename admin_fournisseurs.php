<?php
// ============================================================
// admin_fournisseurs.php - Gestion des fournisseurs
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

// ===== RÉCUPÉRER LES FOURNISSEURS =====
$fournisseurs_list = [];
try {
    $stmt = $pdo->query("SELECT * FROM fournisseurs ORDER BY nom");
    $fournisseurs_list = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch(PDOException $e) {
    $error = "Erreur lors de la récupération des fournisseurs : " . $e->getMessage();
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
        $stmt = $pdo->prepare("SELECT COUNT(*) as total FROM depenses WHERE id_fournisseur = ?");
        $stmt->execute([$id]);
        $count = $stmt->fetch(PDO::FETCH_ASSOC)['total'];
        
        if ($count > 0) {
            $error = "Impossible de supprimer ce fournisseur car il est utilisé dans $count dépense(s).";
        } else {
            $stmt = $pdo->prepare("DELETE FROM fournisseurs WHERE id_fournisseur = ?");
            $stmt->execute([$id]);
            $success = "Fournisseur supprimé avec succès !";
            $stmt = $pdo->query("SELECT * FROM fournisseurs ORDER BY nom");
            $fournisseurs_list = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch(PDOException $e) {
        $error = "Erreur lors de la suppression : " . $e->getMessage();
    }
}

// Activation/Désactivation
if ($action === 'toggle' && $id > 0) {
    try {
        $stmt = $pdo->prepare("UPDATE fournisseurs SET actif = NOT actif WHERE id_fournisseur = ?");
        $stmt->execute([$id]);
        $success = "Statut du fournisseur modifié avec succès !";
        $stmt = $pdo->query("SELECT * FROM fournisseurs ORDER BY nom");
        $fournisseurs_list = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch(PDOException $e) {
        $error = "Erreur lors de la modification : " . $e->getMessage();
    }
}

// Ajout ou modification
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $nom = trim($_POST['nom'] ?? '');
    $contact = trim($_POST['contact'] ?? '');
    $telephone = trim($_POST['telephone'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $adresse = trim($_POST['adresse'] ?? '');
    $siret = trim($_POST['siret'] ?? '');
    $notes = trim($_POST['notes'] ?? '');
    $edit_id = (int)($_POST['edit_id'] ?? 0);
    
    $errors = [];
    if (empty($nom)) $errors[] = "Le nom du fournisseur est obligatoire.";
    
    if (empty($errors)) {
        try {
            if ($edit_id > 0) {
                $sql = "UPDATE fournisseurs SET 
                        nom = ?, contact = ?, telephone = ?, email = ?, 
                        adresse = ?, siret = ?, notes = ?, updated_at = NOW()
                        WHERE id_fournisseur = ?";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([$nom, $contact, $telephone, $email, $adresse, $siret, $notes, $edit_id]);
                $success = "Fournisseur modifié avec succès !";
            } else {
                $sql = "INSERT INTO fournisseurs (nom, contact, telephone, email, adresse, siret, notes) 
                        VALUES (?, ?, ?, ?, ?, ?, ?)";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([$nom, $contact, $telephone, $email, $adresse, $siret, $notes]);
                $success = "Fournisseur ajouté avec succès !";
            }
            $stmt = $pdo->query("SELECT * FROM fournisseurs ORDER BY nom");
            $fournisseurs_list = $stmt->fetchAll(PDO::FETCH_ASSOC);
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
    foreach ($fournisseurs_list as $fournisseur) {
        if ($fournisseur['id_fournisseur'] == $id) {
            $edit_data = $fournisseur;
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
    <title>Gestion des Fournisseurs - CSHA</title>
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
            <li><a href="admin_rubriques_depenses.php"><i class="fas fa-list"></i> Rubriques dépenses</a></li>
            <li><a href="admin_fournisseurs.php" class="active"><i class="fas fa-truck"></i> Fournisseurs</a></li>
        </ul>
        <a href="logout.php" class="logout-btn">
            <i class="fas fa-sign-out-alt"></i> Déconnexion
        </a>
    </div>

    <div class="main">
        <div class="topbar">
            <h1>
                <img src="de.jpg" alt="Logo CSHA">
                <i class="fas fa-truck"></i> Gestion des Fournisseurs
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
                <input type="hidden" name="edit_id" value="<?= $edit_data['id_fournisseur'] ?? '' ?>">
                
                <div class="form-group">
                    <label>Nom du fournisseur <span class="required">*</span></label>
                    <input type="text" name="nom" value="<?= htmlspecialchars($edit_data['nom'] ?? '') ?>" required>
                </div>
                
                <div class="form-group">
                    <label>Contact</label>
                    <input type="text" name="contact" value="<?= htmlspecialchars($edit_data['contact'] ?? '') ?>">
                </div>
                
                <div class="form-group">
                    <label>Téléphone</label>
                    <input type="text" name="telephone" value="<?= htmlspecialchars($edit_data['telephone'] ?? '') ?>">
                </div>
                
                <div class="form-group">
                    <label>Email</label>
                    <input type="email" name="email" value="<?= htmlspecialchars($edit_data['email'] ?? '') ?>">
                </div>
                
                <div class="form-group">
                    <label>Adresse</label>
                    <textarea name="adresse" rows="2"><?= htmlspecialchars($edit_data['adresse'] ?? '') ?></textarea>
                </div>
                
                <div class="form-group">
                    <label>SIRET</label>
                    <input type="text" name="siret" value="<?= htmlspecialchars($edit_data['siret'] ?? '') ?>" maxlength="14">
                </div>
                
                <div class="form-group">
                    <label>Notes</label>
                    <textarea name="notes" rows="2"><?= htmlspecialchars($edit_data['notes'] ?? '') ?></textarea>
                </div>
                
                <button type="submit" class="btn btn-add">
                    <i class="fas fa-save"></i> 
                    <?= !empty($edit_data) ? 'Modifier' : 'Ajouter' ?>
                </button>
                
                <?php if (!empty($edit_data)): ?>
                    <a href="admin_fournisseurs.php" class="btn btn-delete">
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
                            <th>Nom</th>
                            <th>Contact</th>
                            <th>Téléphone</th>
                            <th>Email</th>
                            <th>Adresse</th>
                            <th>SIRET</th>
                            <th>Statut</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($fournisseurs_list as $fournisseur): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($fournisseur['nom']) ?></strong></td>
                                <td><?= htmlspecialchars($fournisseur['contact'] ?? '-') ?></td>
                                <td><?= htmlspecialchars($fournisseur['telephone'] ?? '-') ?></td>
                                <td><?= htmlspecialchars($fournisseur['email'] ?? '-') ?></td>
                                <td><?= htmlspecialchars(substr($fournisseur['adresse'] ?? '', 0, 30)) ?></td>
                                <td><code><?= htmlspecialchars($fournisseur['siret'] ?? '-') ?></code></td>
                                <td>
                                    <?php if ($fournisseur['actif']): ?>
                                        <span class="badge-statut statut-payee">Actif</span>
                                    <?php else: ?>
                                        <span class="badge-statut statut-en_attente">Inactif</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="actions-cell">
                                        <a href="admin_fournisseurs.php?action=edit&id=<?= $fournisseur['id_fournisseur'] ?>" class="btn-edit">
                                            <i class="fas fa-edit"></i>
                                        </a>
                                        <a href="admin_fournisseurs.php?action=toggle&id=<?= $fournisseur['id_fournisseur'] ?>" class="btn-pay">
                                            <i class="fas <?= $fournisseur['actif'] ? 'fa-eye-slash' : 'fa-eye' ?>"></i>
                                        </a>
                                        <a href="admin_fournisseurs.php?action=delete&id=<?= $fournisseur['id_fournisseur'] ?>" class="btn-delete" onclick="return confirm('Êtes-vous sûr de vouloir supprimer ce fournisseur ?');">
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