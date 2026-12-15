<?php
// annees_scolaires.php - Gestion des années scolaires
session_start();

// Vérifier si l'utilisateur est connecté
if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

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
$roles_autorises = ['DAF', 'DG', 'DGA', 'PROMOTEUR', 'DIRECTEUR_ETUDES'];

// Vérifier l'accès
if(!in_array($role_nom, $roles_autorises)) {
    header('Location: acces_refuse.php');
    exit;
}

// Récupérer les informations de l'utilisateur connecté
if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ? LIMIT 1");
} else {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ? AND actif = 1 LIMIT 1");
}
$stmt->execute([$user_id]);
$user = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

// Détection des colonnes de la table annees_scolaires
$has_active = false;
$has_statut = false;

try {
    $stmt = $pdo->query("SHOW COLUMNS FROM annees_scolaires LIKE 'active'");
    $has_active = $stmt->rowCount() > 0;
    
    $stmt = $pdo->query("SHOW COLUMNS FROM annees_scolaires LIKE 'statut'");
    $has_statut = $stmt->rowCount() > 0;
} catch (PDOException $e) {
    // Ignorer
}

// ---------- AJOUT / MODIFICATION ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $edit_id    = (int)($_POST['edit_id'] ?? 0);
    $libelle    = trim($_POST['libelle'] ?? '');
    $date_debut = !empty($_POST['date_debut']) ? $_POST['date_debut'] : null;
    $date_fin   = !empty($_POST['date_fin']) ? $_POST['date_fin'] : null;
    $active     = 0;
    $statut     = 'inactive';

    if ($libelle === '' || $date_debut === null || $date_fin === null) {
        $error = "Le libellé et les dates de début et de fin sont obligatoires.";
    } elseif (strtotime($date_fin) <= strtotime($date_debut)) {
        $error = "La date de fin doit être postérieure à la date de début.";
    } else {
        // Vérification unicité du libellé
        $sql_dup = "SELECT COUNT(*) FROM annees_scolaires WHERE libelle = ?";
        $p_dup = [$libelle];
        if ($edit_id > 0) { $sql_dup .= " AND id_annee != ?"; $p_dup[] = $edit_id; }
        $stmt = $pdo->prepare($sql_dup);
        $stmt->execute($p_dup);
        if ((int)$stmt->fetchColumn() > 0) {
            $error = "Une année scolaire avec le libellé « $libelle » existe déjà.";
        } else {
            try {
                $pdo->beginTransaction();

                if ($edit_id > 0) {
                    if ($has_active) {
                        $sql = "UPDATE annees_scolaires SET libelle = ?, date_debut = ?, date_fin = ?, active = ? WHERE id_annee = ?";
                        $stmt = $pdo->prepare($sql);
                        $stmt->execute([$libelle, $date_debut, $date_fin, $active, $edit_id]);
                    } else {
                        $sql = "UPDATE annees_scolaires SET libelle = ?, date_debut = ?, date_fin = ?, statut = ? WHERE id_annee = ?";
                        $stmt = $pdo->prepare($sql);
                        $stmt->execute([$libelle, $date_debut, $date_fin, $statut, $edit_id]);
                    }
                    $success = "Année scolaire modifiée. Son activation sera déterminée automatiquement par ses dates.";
                } else {
                    if ($has_active) {
                        $sql = "INSERT INTO annees_scolaires (libelle, date_debut, date_fin, active) VALUES (?,?,?,?)";
                        $stmt = $pdo->prepare($sql);
                        $stmt->execute([$libelle, $date_debut, $date_fin, $active]);
                    } else {
                        $sql = "INSERT INTO annees_scolaires (libelle, date_debut, date_fin, statut) VALUES (?,?,?,?)";
                        $stmt = $pdo->prepare($sql);
                        $stmt->execute([$libelle, $date_debut, $date_fin, $statut]);
                    }
                    $success = "Année scolaire ajoutée. Elle sera activée automatiquement pendant sa période.";
                }

                $pdo->commit();
            } catch (Exception $e) {
                $pdo->rollBack();
                $error = "Erreur lors de l'enregistrement : " . $e->getMessage();
            }
        }
    }
}

// ---------- SUPPRESSION / STATUT ----------
if (isset($_GET['action']) && isset($_GET['id'])) {
    $id = (int)$_GET['id'];
    if ($_GET['action'] === 'delete') {
        try {
            // Vérifier si l'année est utilisée dans des classes ou inscriptions
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM classes WHERE id_annee = ?");
            $stmt->execute([$id]);
            $classes_count = (int)$stmt->fetchColumn();
            
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM inscriptions WHERE id_annee = ?");
            $stmt->execute([$id]);
            $inscriptions_count = (int)$stmt->fetchColumn();
            
            if ($classes_count > 0 || $inscriptions_count > 0) {
                $error = "Impossible de supprimer cette année : elle est utilisée dans $classes_count classes et $inscriptions_count inscriptions.";
            } else {
                $pdo->prepare("DELETE FROM annees_scolaires WHERE id_annee = ?")->execute([$id]);
                header('Location: annees_scolaires.php?msg=deleted'); 
                exit;
            }
        } catch (PDOException $e) {
            header('Location: annees_scolaires.php?msg=fk_error'); 
            exit;
        }
    }
    if ($_GET['action'] === 'toggle') {
        header('Location: annees_scolaires.php?msg=auto');
        exit;
    }
}

if (isset($_GET['msg'])) {
    if ($_GET['msg'] === 'deleted')  $info  = "L'année scolaire a été supprimée.";
    if ($_GET['msg'] === 'auto')     $info  = "L'année active est déterminée automatiquement par les dates de début et de fin.";
    if ($_GET['msg'] === 'fk_error') $error = "Impossible de supprimer cette année : des données y sont liées.";
}

// ---------- DONNÉES POUR MODIFICATION ----------
$edit_annee = null;
$open_modal_on_load = false;
if (isset($_GET['action']) && $_GET['action'] === 'edit' && isset($_GET['id'])) {
    $stmt = $pdo->prepare("SELECT * FROM annees_scolaires WHERE id_annee = ?");
    $stmt->execute([(int)$_GET['id']]);
    $edit_annee = $stmt->fetch();
    if ($edit_annee) $open_modal_on_load = true;
}

// ---------- LISTE ----------
if ($has_active) {
    $annees = $pdo->query("SELECT * FROM annees_scolaires ORDER BY id_annee DESC")->fetchAll();
    $annee_active = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1")->fetch();
} else {
    $annees = $pdo->query("SELECT * FROM annees_scolaires ORDER BY id_annee DESC")->fetchAll();
    $annee_active = $pdo->query("SELECT * FROM annees_scolaires WHERE statut = 'active'")->fetch();
}

// ---------- STATISTIQUES PAR ANNÉE (inscriptions + encaissé) ----------
$stats_annee = [];
try {
    $stmt = $pdo->query("
        SELECT i.id_annee,
               COUNT(*) AS nb,
               COALESCE(SUM(i.montant_net), 0) AS total
        FROM inscriptions i
        GROUP BY i.id_annee
    ");
    foreach ($stmt->fetchAll() as $r) {
        $stats_annee[(int)$r['id_annee']] = ['nb' => (int)$r['nb'], 'total' => (float)$r['total']];
    }
} catch (PDOException $e) {
    $stats_annee = [];
}

$nb_annees  = count($annees);
$nb_inscrits_ouverts = $annee_active ? ($stats_annee[$annee_active['id_annee']]['nb'] ?? 0) : 0;
$total_encaisse_ouvert = $annee_active ? ($stats_annee[$annee_active['id_annee']]['total'] ?? 0) : 0;

// Messages non lus
$stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE id_destinataire = ? AND lu = 0");
$stmt->execute([$_SESSION['user_id']]);
$non_lus = (int)$stmt->fetch()['total'];

// Statistiques générales pour la sidebar
$total_actualites = (int)$pdo->query("SELECT COUNT(*) as total FROM actualites")->fetch()['total'];
$total_eleves = (int)$pdo->query("SELECT COUNT(*) as total FROM eleves WHERE statut = 'ACTIF'")->fetch()['total'];
$total_classes = (int)$pdo->query("SELECT COUNT(*) as total FROM classes")->fetch()['total'];
$total_enseignants = (int)$pdo->query("SELECT COUNT(*) as total FROM enseignants WHERE actif = 1")->fetch()['total'];
$total_personnel = (int)$pdo->query("SELECT COUNT(*) as total FROM personnel_administratif WHERE actif = 1")->fetch()['total'];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Années Scolaires</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root { --primary:#2c3e50; --secondary:#3498db; --success:#2ecc71; --danger:#e74c3c; --sidebar-width:250px; }
        * { box-sizing:border-box; margin:0; padding:0; font-family:'Segoe UI',Tahoma,Geneva,Verdana,sans-serif; }
        body { display:flex; background-color:#f5f6fa; color:#333; min-height:100vh; }
        .sidebar { width:var(--sidebar-width); background-color:var(--primary); color:white; padding:20px 0; position:fixed; height:100vh; display:flex; flex-direction:column; justify-content:space-between; }
        .sidebar .brand { font-size:20px; font-weight:bold; padding:0 20px 20px 20px; border-bottom:1px solid rgba(255,255,255,0.1); display:flex; align-items:center; gap:10px; }
        .sidebar .brand img { height:36px; width:auto; border-radius:4px; }
        .sidebar ul { list-style:none; margin-top:20px; }
        .sidebar ul li a { display:flex; align-items:center; gap:12px; padding:12px 20px; color:#bdc3c7; text-decoration:none; transition:all 0.3s; }
        .sidebar ul li a:hover, .sidebar ul li a.active { background-color:rgba(255,255,255,0.1); color:white; border-left:4px solid var(--secondary); }
        .logout-btn { margin:20px; padding:10px; background-color:var(--danger); color:white; text-align:center; text-decoration:none; border-radius:5px; display:flex; align-items:center; justify-content:center; gap:8px; }
        .main { margin-left:var(--sidebar-width); flex:1; padding:25px; }
        .topbar { display:flex; justify-content:space-between; align-items:center; margin-bottom:25px; background:white; padding:15px 25px; border-radius:8px; box-shadow:0 2px 5px rgba(0,0,0,0.05); }
        .topbar h1 { font-size:22px; color:var(--primary); display:flex; align-items:center; gap:10px; }
        .topbar h1 img { height:40px; width:auto; }
        .user-info { display:flex; align-items:center; gap:12px; }
        .user-info .avatar { width:38px; height:38px; border-radius:50%; background-color:var(--secondary); color:white; display:flex; align-items:center; justify-content:center; font-weight:bold; }
        .user-info .name { font-weight:600; font-size:14px; }
        .user-info .role { font-size:12px; color:#7f8c8d; }
        .alert { padding:12px 20px; border-radius:6px; margin-bottom:20px; display:flex; align-items:center; gap:10px; }
        .alert-success { background-color:#d4edda; color:#155724; border:1px solid #c3e6cb; }
        .alert-error { background-color:#f8d7da; color:#721c24; border:1px solid #f5c6cb; }
        .alert-info { background-color:#d1ecf1; color:#0c5460; border:1px solid #bee5eb; }
        .stats-row { display:grid; grid-template-columns:repeat(4,1fr); gap:15px; margin-bottom:20px; }
        .stat-card { background:white; border-radius:8px; padding:18px; box-shadow:0 2px 5px rgba(0,0,0,0.05); display:flex; align-items:center; gap:15px; }
        .stat-card .icon { width:48px; height:48px; border-radius:8px; display:flex; align-items:center; justify-content:center; font-size:20px; color:white; }
        .stat-card .value { font-size:20px; font-weight:bold; color:var(--primary); }
        .stat-card .label { font-size:12px; color:#7f8c8d; }
        .actions-bar { display:flex; justify-content:space-between; align-items:center; margin-bottom:15px; flex-wrap:wrap; gap:10px; }
        .actions-bar h2 { font-size:18px; color:var(--primary); display:flex; align-items:center; gap:10px; }
        .btn { padding:9px 16px; border:none; border-radius:5px; cursor:pointer; font-weight:600; text-decoration:none; display:inline-flex; align-items:center; gap:8px; font-size:14px; transition:opacity 0.2s; }
        .btn:hover { opacity:0.9; }
        .btn-add { background-color:var(--success); color:white; }
        .table-container { background:white; border-radius:8px; box-shadow:0 2px 5px rgba(0,0,0,0.05); overflow:hidden; }
        .table-wrapper { overflow-x:auto; }
        table { width:100%; border-collapse:collapse; text-align:left; }
        th { background-color:#f8f9fa; color:var(--primary); padding:12px 15px; font-size:13px; text-transform:uppercase; letter-spacing:0.5px; border-bottom:2px solid #eee; }
        td { padding:12px 15px; border-bottom:1px solid #eee; vertical-align:middle; font-size:14px; }
        tr:hover { background-color:#f9f9f9; }
        tr.row-active { background-color:#f0fdf4; }
        .badge-statut { padding:4px 10px; border-radius:12px; font-size:11px; font-weight:bold; text-transform:uppercase; }
        .badge-active { background-color:#e8f5e9; color:#2e7d32; }
        .badge-inactive { background-color:#efebe9; color:#6d4c41; }
        .montant-cell { font-weight:bold; color:var(--primary); }
        .actions-cell { display:flex; gap:8px; }
        .actions-cell a { width:32px; height:32px; border-radius:5px; display:flex; align-items:center; justify-content:center; color:white; text-decoration:none; font-size:13px; }
        .btn-edit { background-color:var(--secondary); }
        .btn-toggle { background-color:var(--success); }
        .btn-delete { background-color:var(--danger); }
        .empty-state { text-align:center; padding:40px 20px; color:#7f8c8d; }
        .empty-state i { font-size:48px; margin-bottom:10px; }
        .modal { display:none; position:fixed; top:0; left:0; width:100%; height:100%; background-color:rgba(0,0,0,0.5); z-index:1000; justify-content:center; align-items:center; }
        .modal.active { display:flex; }
        .modal-content { background-color:white; border-radius:8px; width:100%; max-width:600px; max-height:90vh; overflow-y:auto; padding:25px; box-shadow:0 5px 15px rgba(0,0,0,0.3); }
        .modal-header { display:flex; justify-content:space-between; align-items:center; border-bottom:1px solid #eee; padding-bottom:15px; margin-bottom:20px; }
        .modal-header h2 { font-size:18px; color:var(--primary); }
        .modal-close { background:none; border:none; font-size:24px; cursor:pointer; color:#999; }
        .form-grid { display:grid; grid-template-columns:1fr 1fr; gap:15px; }
        .full-width { grid-column:span 2; }
        .required { color:var(--danger); }
        .btn-submit { grid-column:span 2; padding:12px; background-color:var(--success); color:white; border:none; border-radius:5px; font-weight:bold; font-size:16px; cursor:pointer; margin-top:10px; display:flex; align-items:center; justify-content:center; gap:8px; }
        .info-note { background:#eff6ff; padding:10px 15px; border-radius:6px; margin-bottom:15px; color:#1e3a8a; font-size:13px; border:1px solid #bfdbfe; }
        @media (max-width:768px) {
            .sidebar { transform:translateX(-100%); }
            .main { margin-left:0; padding:15px; }
            .stats-row { grid-template-columns:1fr 1fr; }
            .form-grid { grid-template-columns:1fr; }
            .full-width { grid-column:span 1; }
        }
    </style>
</head>
<body>

<aside class="sidebar">
    <div>
        <div class="brand"><img src="de.jpg" alt="Logo"> CSHA</div>
        <ul>
            <li><a href="admin_daf.php"><i class="fas fa-tachometer-alt"></i> Tableau de bord</a></li>
            <li><a href="admin_eleves.php"><i class="fas fa-users"></i> Gestion Élèves</a></li>
            <li><a href="admin_inscriptions.php"><i class="fas fa-clipboard-list"></i> Inscriptions</a></li>
            <li><a href="admin_paiements.php"><i class="fas fa-money-bill-wave"></i> Paiements</a></li>
            <li><a href="admin_caisses.php"><i class="fas fa-cash-register"></i> Caisses</a></li>
            <li><a href="admin_classes.php"><i class="fas fa-door-open"></i> Classes</a></li>
            <li><a href="annees_scolaires.php" class="active"><i class="fas fa-calendar-alt"></i> Années scolaires</a></li>
        </ul>
    </div>
    <a href="logout.php" class="logout-btn"><i class="fas fa-sign-out-alt"></i> Déconnexion</a>
</aside>

<main class="main">
    <div class="topbar">
        <h1><img src="de.jpg" alt="Logo"> <i class="fas fa-calendar-alt"></i> Années Scolaires</h1>
        <div class="user-info">
            <div class="avatar"><?= strtoupper(substr($user['prenom'] ?? 'U', 0, 1)) ?></div>
            <div>
                <div class="name"><?= htmlspecialchars(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? 'Utilisateur')) ?></div>
                <div class="role"><?= htmlspecialchars($role_nom ?? 'Administrateur') ?></div>
            </div>
        </div>
    </div>

    <?php if (isset($success)): ?><div class="alert alert-success"><i class="fas fa-check-circle"></i> <?= htmlspecialchars($success) ?></div><?php endif; ?>
    <?php if (isset($error)): ?><div class="alert alert-error"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($error) ?></div><?php endif; ?>
    <?php if (isset($info)): ?><div class="alert alert-info"><i class="fas fa-info-circle"></i> <?= htmlspecialchars($info) ?></div><?php endif; ?>

    <div class="stats-row">
        <div class="stat-card">
            <div class="icon" style="background:#3498db;"><i class="fas fa-calendar-alt"></i></div>
            <div><div class="value"><?= $nb_annees ?></div><div class="label">Années créées</div></div>
        </div>
        <div class="stat-card">
            <div class="icon" style="background:#2ecc71;"><i class="fas fa-door-open"></i></div>
            <div><div class="value"><?= htmlspecialchars($annee_active['libelle'] ?? 'Aucune') ?></div><div class="label">Année active</div></div>
        </div>
        <div class="stat-card">
            <div class="icon" style="background:#8e44ad;"><i class="fas fa-users"></i></div>
            <div><div class="value"><?= $nb_inscrits_ouverts ?></div><div class="label">Inscrits (année active)</div></div>
        </div>
        <div class="stat-card">
            <div class="icon" style="background:#f39c12;"><i class="fas fa-hand-holding-usd"></i></div>
            <div><div class="value"><?= number_format($total_encaisse_ouvert, 0, ',', ' ') ?></div><div class="label">Encaissé (année active)</div></div>
        </div>
    </div>

    <div class="actions-bar">
        <h2><i class="fas fa-list"></i> Liste des Années Scolaires</h2>
        <button type="button" class="btn btn-add" id="openModalBtn"><i class="fas fa-plus"></i> Nouvelle année</button>
    </div>

    <div class="table-container">
        <div class="table-wrapper">
            <?php if (empty($annees)): ?>
                <div class="empty-state">
                    <i class="fas fa-calendar-alt"></i>
                    <h3>Aucune année scolaire</h3>
                    <p>Créez une année scolaire avec ses dates de début et de fin pour l’activation automatique.</p>
                </div>
            <?php else: ?>
                <table>
                    <thead>
                        <tr>
                            <th>Libellé</th>
                            <th>Début</th>
                            <th>Fin</th>
                            <th>Inscriptions</th>
                            <th>Encaissé (payé)</th>
                            <th>Statut</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php 
                        $is_active_col = $has_active ? 'active' : 'statut';
                        $is_active_val = $has_active ? 1 : 'active';
                        foreach ($annees as $a): 
                            $st = $stats_annee[$a['id_annee']] ?? ['nb' => 0, 'total' => 0];
                            $is_active = ($has_active && $a['active'] == 1) || (!$has_active && $a['statut'] === 'active');
                        ?>
                            <tr class="<?= $is_active ? 'row-active' : '' ?>">
                                <td><strong><i class="fas fa-calendar"></i> <?= htmlspecialchars($a['libelle']) ?></strong></td>
                                <td><?= !empty($a['date_debut']) ? date('d/m/Y', strtotime($a['date_debut'])) : '-' ?></td>
                                <td><?= !empty($a['date_fin']) ? date('d/m/Y', strtotime($a['date_fin'])) : '-' ?></td>
                                <td><?= $st['nb'] ?></td>
                                <td class="montant-cell"><?= number_format($st['total'], 0, ',', ' ') ?></td>
                                <td>
                                    <span class="badge-statut <?= $is_active ? 'badge-active' : 'badge-inactive' ?>">
                                        <?= $is_active ? 'ACTIVE' : 'INACTIVE' ?>
                                    </span>
                                </td>
                                <td>
                                    <div class="actions-cell">
                                        <a href="annees_scolaires.php?action=edit&id=<?= $a['id_annee'] ?>" class="btn-edit" title="Modifier"><i class="fas fa-edit"></i></a>
                                        <a href="annees_scolaires.php?action=delete&id=<?= $a['id_annee'] ?>" class="btn-delete" title="Supprimer" onclick="return confirm('Supprimer cette année scolaire ?');"><i class="fas fa-trash-alt"></i></a>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </div>
</main>

<!-- MODAL -->
<div class="modal <?= $open_modal_on_load ? 'active' : '' ?>" id="anneeModal">
    <div class="modal-content">
        <div class="modal-header">
            <h2><i class="fas <?= $edit_annee ? 'fa-edit' : 'fa-plus-circle' ?>"></i> <?= $edit_annee ? "Modifier l'Année" : 'Nouvelle Année Scolaire' ?></h2>
            <button type="button" class="modal-close" id="closeModalBtn">&times;</button>
        </div>

        <div class="info-note">
            <i class="fas fa-info-circle"></i> L’année active est déterminée automatiquement selon la date du jour et les dates de début et de fin renseignées.
        </div>

        <form method="POST" action="annees_scolaires.php">
            <input type="hidden" name="edit_id" value="<?= $edit_annee['id_annee'] ?? 0 ?>">
            <div class="form-grid">
                <div class="form-group full-width">
                    <label><i class="fas fa-calendar"></i> Libellé <span class="required">*</span></label>
                    <input type="text" name="libelle" required value="<?= htmlspecialchars($edit_annee['libelle'] ?? '') ?>" placeholder="Ex: AAAA-AAAA" maxlength="20">
                </div>
                <div class="form-group">
                    <label><i class="fas fa-play"></i> Date de début</label>
                    <input type="date" name="date_debut" value="<?= htmlspecialchars($edit_annee['date_debut'] ?? '') ?>" required>
                </div>
                <div class="form-group">
                    <label><i class="fas fa-flag-checkered"></i> Date de fin</label>
                    <input type="date" name="date_fin" value="<?= htmlspecialchars($edit_annee['date_fin'] ?? '') ?>" required>
                </div>
                <button type="submit" class="btn-submit">
                    <i class="fas <?= $edit_annee ? 'fa-save' : 'fa-plus-circle' ?>"></i>
                    <?= $edit_annee ? 'Enregistrer les modifications' : "Ajouter l'année" ?>
                </button>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const modal = document.getElementById('anneeModal');
    const openBtn = document.getElementById('openModalBtn');
    const closeBtn = document.getElementById('closeModalBtn');

    if (openBtn) {
        openBtn.addEventListener('click', function() {
            modal.classList.add('active');
        });
    }

    if (closeBtn) {
        closeBtn.addEventListener('click', function() {
            modal.classList.remove('active');
            if (window.location.search.includes('action=edit')) {
                window.location.href = 'annees_scolaires.php';
            }
        });
    }

    window.addEventListener('click', function(e) {
        if (e.target === modal) {
            modal.classList.remove('active');
            if (window.location.search.includes('action=edit')) {
                window.location.href = 'annees_scolaires.php';
            }
        }
    });

    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') {
            modal.classList.remove('active');
            if (window.location.search.includes('action=edit')) {
                window.location.href = 'annees_scolaires.php';
            }
        }
    });
});
</script>

</body>
</html>