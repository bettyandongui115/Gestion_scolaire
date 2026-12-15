<?php
// admin_classes.php - Gestion des classes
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

// ===== RÉCUPÉRER L'ANNÉE ACTIVE =====
$open_annee_id = null;
$open_annee_libelle = '';
try {
    $stmt = $pdo->query("SELECT id_annee, libelle FROM annees_scolaires WHERE active = 1 LIMIT 1");
    $row = $stmt->fetch();
    if ($row) {
        $open_annee_id = $row['id_annee'];
        $open_annee_libelle = $row['libelle'];
    }
} catch (PDOException $e) {
    $open_annee_id = null;
    $open_annee_libelle = '';
}

// ===== RÉCUPÉRER LES NIVEAUX =====
$niveaux = [];
try {
    $stmt = $pdo->query("SELECT * FROM niveaux ORDER BY libelle");
    $niveaux = $stmt->fetchAll();
} catch (PDOException $e) {
    $niveaux = [];
}

// ---------- AJOUT / MODIFICATION ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $edit_id     = (int)($_POST['edit_id'] ?? 0);
    $libelle     = trim($_POST['libelle'] ?? '');
    $id_niveau   = !empty($_POST['id_niveau']) ? (int)$_POST['id_niveau'] : null;
    $id_annee    = !empty($_POST['id_annee']) ? (int)$_POST['id_annee'] : $open_annee_id;
    $frais       = (float)str_replace(',', '.', $_POST['frais_scolaire'] ?? '0');
    $capacite    = (int)($_POST['capacite'] ?? 30);
    $statut      = in_array($_POST['statut'] ?? '', ['ACTIVE','INACTIVE']) ? $_POST['statut'] : 'ACTIVE';
    $description = trim($_POST['description'] ?? '');
    $cycle       = trim($_POST['cycle'] ?? '');

    if ($libelle !== '') {
        try {
            if ($edit_id > 0) {
                $sql = "UPDATE classes SET 
                        libelle = ?, id_niveau = ?, id_annee = ?, frais_scolaire = ?, 
                        capacite = ?, statut = ?, description = ?, cycle = ?
                        WHERE id_classe = ?";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([
                    $libelle, $id_niveau, $id_annee, $frais, 
                    $capacite, $statut, $description ?: null, $cycle,
                    $edit_id
                ]);
                $success = "Classe mise à jour avec succès.";
            } else {
                $sql = "INSERT INTO classes (libelle, id_niveau, id_annee, frais_scolaire, capacite, statut, description, cycle) 
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?)";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([
                    $libelle, $id_niveau, $id_annee, $frais, 
                    $capacite, $statut, $description ?: null, $cycle
                ]);
                $success = "Classe ajoutée avec succès.";
            }
        } catch (PDOException $e) {
            $error = "Erreur lors de l'enregistrement : " . $e->getMessage();
        }
    } else {
        $error = "Le nom de la classe est obligatoire.";
    }
}

// ---------- SUPPRESSION / STATUT ----------
if (isset($_GET['action']) && isset($_GET['id'])) {
    $id = (int)$_GET['id'];
    if ($_GET['action'] === 'delete') {
        try {
            $pdo->prepare("DELETE FROM classes WHERE id_classe = ?")->execute([$id]);
            header('Location: admin_classes.php?msg=deleted'); 
            exit;
        } catch (PDOException $e) {
            header('Location: admin_classes.php?msg=fk_error'); 
            exit;
        }
    }
    if ($_GET['action'] === 'toggle') {
        $pdo->prepare("UPDATE classes SET statut = IF(statut = 'ACTIVE', 'INACTIVE', 'ACTIVE') WHERE id_classe = ?")->execute([$id]);
        header('Location: admin_classes.php?msg=toggled'); 
        exit;
    }
}

if (isset($_GET['msg'])) {
    if ($_GET['msg'] === 'deleted')  $info  = "La classe a été supprimée.";
    if ($_GET['msg'] === 'toggled')  $info  = "Le statut de la classe a été mis à jour.";
    if ($_GET['msg'] === 'fk_error') $error = "Impossible de supprimer cette classe : des inscriptions y sont liées.";
}

// ---------- DONNÉES POUR MODIFICATION ----------
$edit_classe = null;
$open_modal_on_load = false;
if (isset($_GET['action']) && $_GET['action'] === 'edit' && isset($_GET['id'])) {
    $stmt = $pdo->prepare("SELECT * FROM classes WHERE id_classe = ?");
    $stmt->execute([(int)$_GET['id']]);
    $edit_classe = $stmt->fetch();
    if ($edit_classe) $open_modal_on_load = true;
}

// ---------- RECHERCHE + LISTE ----------
$search_term = trim($_GET['search'] ?? '');
$f_statut    = $_GET['statut'] ?? '';

$query = "SELECT c.*, n.libelle as niveau_libelle 
          FROM classes c
          LEFT JOIN niveaux n ON n.id_niveau = c.id_niveau
          WHERE 1=1";
$params = [];

if ($search_term !== '') {
    $query .= " AND (c.libelle LIKE ? OR n.libelle LIKE ? OR c.cycle LIKE ?)";
    $params[] = "%$search_term%";
    $params[] = "%$search_term%";
    $params[] = "%$search_term%";
}
if ($f_statut !== '') {
    $query .= " AND c.statut = ?";
    $params[] = $f_statut;
}
$query .= " ORDER BY n.libelle, c.libelle ASC";

$stmt = $pdo->prepare($query);
$stmt->execute($params);
$classes = $stmt->fetchAll();

// ---------- EFFECTIFS (année active) ----------
$effectifs = [];
if ($open_annee_id) {
    $stmt = $pdo->prepare("SELECT id_classe, COUNT(*) AS nb FROM inscriptions WHERE id_annee = ? GROUP BY id_classe");
    $stmt->execute([$open_annee_id]);
    foreach ($stmt->fetchAll() as $r) {
        $effectifs[(int)$r['id_classe']] = (int)$r['nb'];
    }
} else {
    $stmt = $pdo->query("SELECT id_classe, COUNT(*) AS nb FROM inscriptions GROUP BY id_classe");
    foreach ($stmt->fetchAll() as $r) {
        $effectifs[(int)$r['id_classe']] = (int)$r['nb'];
    }
}

// ---------- STATISTIQUES ----------
$nb_classes   = (int)$pdo->query("SELECT COUNT(*) FROM classes")->fetchColumn();
$nb_actives   = (int)$pdo->query("SELECT COUNT(*) FROM classes WHERE statut = 'ACTIVE'")->fetchColumn();
$capacite_tot = (int)$pdo->query("SELECT COALESCE(SUM(capacite),0) FROM classes WHERE statut = 'ACTIVE'")->fetchColumn();
$nb_eleves    = array_sum($effectifs);

// Messages non lus
$stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE id_destinataire = ? AND lu = 0");
$stmt->execute([$_SESSION['user_id']]);
$non_lus = (int)$stmt->fetch()['total'];

// Statistiques générales pour la sidebar
$total_actualites = (int)$pdo->query("SELECT COUNT(*) as total FROM actualites")->fetch()['total'];
$total_eleves = (int)$pdo->query("SELECT COUNT(*) as total FROM eleves WHERE statut = 'ACTIF'")->fetch()['total'];
$total_classes = $nb_classes;
$total_enseignants = (int)$pdo->query("SELECT COUNT(*) as total FROM enseignants WHERE actif = 1")->fetch()['total'];
$total_personnel = (int)$pdo->query("SELECT COUNT(*) as total FROM personnel_administratif WHERE actif = 1")->fetch()['total'];

// Récupérer toutes les années pour le formulaire
$annees_list = [];
try {
    $stmt = $pdo->query("SELECT id_annee, libelle, active FROM annees_scolaires ORDER BY id_annee DESC");
    $annees_list = $stmt->fetchAll();
} catch (PDOException $e) {
    $annees_list = [];
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestion des Classes</title>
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
        .search-bar { background:white; padding:15px 20px; border-radius:8px; margin-bottom:20px; box-shadow:0 2px 5px rgba(0,0,0,0.05); }
        .search-form { display:flex; gap:15px; align-items:flex-end; flex-wrap:wrap; }
        .form-group { display:flex; flex-direction:column; gap:5px; }
        .form-group label { font-size:13px; font-weight:600; color:#555; }
        .form-group input, .form-group select, .form-group textarea { padding:9px 12px; border:1px solid #ddd; border-radius:5px; font-size:14px; outline:none; }
        .form-group input:focus, .form-group select:focus, .form-group textarea:focus { border-color:var(--secondary); }
        .btn { padding:9px 16px; border:none; border-radius:5px; cursor:pointer; font-weight:600; text-decoration:none; display:inline-flex; align-items:center; gap:8px; font-size:14px; transition:opacity 0.2s; }
        .btn:hover { opacity:0.9; }
        .btn-search { background-color:var(--secondary); color:white; }
        .btn-add { background-color:var(--success); color:white; }
        .actions-bar { display:flex; justify-content:space-between; align-items:center; margin-bottom:15px; flex-wrap:wrap; gap:10px; }
        .actions-bar h2 { font-size:18px; color:var(--primary); display:flex; align-items:center; gap:10px; }
        .table-container { background:white; border-radius:8px; box-shadow:0 2px 5px rgba(0,0,0,0.05); overflow:hidden; }
        .table-wrapper { overflow-x:auto; }
        table { width:100%; border-collapse:collapse; text-align:left; }
        th { background-color:#f8f9fa; color:var(--primary); padding:12px 15px; font-size:13px; text-transform:uppercase; letter-spacing:0.5px; border-bottom:2px solid #eee; }
        td { padding:12px 15px; border-bottom:1px solid #eee; vertical-align:middle; font-size:14px; }
        tr:hover { background-color:#f9f9f9; }
        .badge-statut { padding:4px 10px; border-radius:12px; font-size:11px; font-weight:bold; text-transform:uppercase; }
        .badge-active { background-color:#e8f5e9; color:#2e7d32; }
        .badge-inactive { background-color:#efebe9; color:#6d4c41; }
        .progress { background:#eee; border-radius:10px; height:8px; width:130px; overflow:hidden; margin-top:4px; }
        .progress .bar { height:100%; border-radius:10px; }
        .actions-cell { display:flex; gap:8px; }
        .actions-cell a { width:32px; height:32px; border-radius:5px; display:flex; align-items:center; justify-content:center; color:white; text-decoration:none; font-size:13px; }
        .btn-edit { background-color:var(--secondary); }
        .btn-toggle { background-color:#f39c12; }
        .btn-delete { background-color:var(--danger); }
        .empty-state { text-align:center; padding:40px 20px; color:#7f8c8d; }
        .empty-state i { font-size:48px; margin-bottom:10px; }
        .modal { display:none; position:fixed; top:0; left:0; width:100%; height:100%; background-color:rgba(0,0,0,0.5); z-index:1000; justify-content:center; align-items:center; }
        .modal.active { display:flex; }
        .modal-content { background-color:white; border-radius:8px; width:100%; max-width:650px; max-height:90vh; overflow-y:auto; padding:25px; box-shadow:0 5px 15px rgba(0,0,0,0.3); }
        .modal-header { display:flex; justify-content:space-between; align-items:center; border-bottom:1px solid #eee; padding-bottom:15px; margin-bottom:20px; }
        .modal-header h2 { font-size:18px; color:var(--primary); }
        .modal-close { background:none; border:none; font-size:24px; cursor:pointer; color:#999; }
        .form-grid { display:grid; grid-template-columns:1fr 1fr; gap:15px; }
        .full-width { grid-column:span 2; }
        .required { color:var(--danger); }
        .btn-submit { grid-column:span 2; padding:12px; background-color:var(--success); color:white; border:none; border-radius:5px; font-weight:bold; font-size:16px; cursor:pointer; margin-top:10px; display:flex; align-items:center; justify-content:center; gap:8px; }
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
            <li><a href="admin_classes.php" class="active"><i class="fas fa-door-open"></i> Classes</a></li>
            <li><a href="admin_paiements.php"><i class="fas fa-money-bill-wave"></i> Paiements</a></li>
            <li><a href="admin_frais.php"><i class="fas fa-file-invoice-dollar"></i> Frais scolaires</a></li>
            <li><a href="annees_scolaires.php"><i class="fas fa-calendar-alt"></i> Années scolaires</a></li>
        </ul>
    </div>
    <a href="logout.php" class="logout-btn"><i class="fas fa-sign-out-alt"></i> Déconnexion</a>
</aside>

<main class="main">
    <div class="topbar">
        <h1><img src="de.jpg" alt="Logo"> <i class="fas fa-door-open"></i> Gestion des Classes</h1>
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
            <div class="icon" style="background:#3498db;"><i class="fas fa-door-open"></i></div>
            <div><div class="value"><?= $nb_classes ?></div><div class="label">Total classes</div></div>
        </div>
        <div class="stat-card">
            <div class="icon" style="background:#2ecc71;"><i class="fas fa-check-circle"></i></div>
            <div><div class="value"><?= $nb_actives ?></div><div class="label">Classes actives</div></div>
        </div>
        <div class="stat-card">
            <div class="icon" style="background:#8e44ad;"><i class="fas fa-users"></i></div>
            <div><div class="value"><?= $nb_eleves ?></div><div class="label">Inscrits <?= $open_annee_libelle ? "($open_annee_libelle)" : '' ?></div></div>
        </div>
        <div class="stat-card">
            <div class="icon" style="background:#f39c12;"><i class="fas fa-chair"></i></div>
            <div><div class="value"><?= $capacite_tot ?></div><div class="label">Capacité totale (actives)</div></div>
        </div>
    </div>

    <div class="search-bar">
        <form method="GET" action="admin_classes.php" class="search-form">
            <div class="form-group">
                <label><i class="fas fa-search"></i> Recherche (nom, niveau, cycle)</label>
                <input type="text" name="search" value="<?= htmlspecialchars($search_term) ?>" placeholder="Entrez un terme...">
            </div>
            <div class="form-group">
                <label><i class="fas fa-filter"></i> Statut</label>
                <select name="statut">
                    <option value="">Tous</option>
                    <option value="ACTIVE" <?= $f_statut === 'ACTIVE' ? 'selected' : '' ?>>Active</option>
                    <option value="INACTIVE" <?= $f_statut === 'INACTIVE' ? 'selected' : '' ?>>Inactive</option>
                </select>
            </div>
            <button type="submit" class="btn btn-search"><i class="fas fa-search"></i> Rechercher</button>
            <a href="admin_classes.php" class="btn" style="background:#95a5a6;color:white;"><i class="fas fa-times"></i> Réinitialiser</a>
        </form>
    </div>

    <div class="actions-bar">
        <h2><i class="fas fa-list"></i> Liste des Classes <span style="color:#7f8c8d;">(<?= count($classes) ?>)</span></h2>
        <button type="button" class="btn btn-add" id="openModalBtn"><i class="fas fa-plus"></i> Nouvelle classe</button>
    </div>

    <div class="table-container">
        <div class="table-wrapper">
            <?php if (empty($classes)): ?>
                <div class="empty-state">
                    <i class="fas fa-door-open"></i>
                    <h3>Aucune classe trouvée</h3>
                    <p>Créez une nouvelle classe pour commencer.</p>
                </div>
            <?php else: ?>
                <table>
                    <thead>
                        <tr>
                            <th>Classe</th>
                            <th>Niveau</th>
                            <th>Frais scolaire</th>
                            <th>Effectif <?= $open_annee_libelle ? "($open_annee_libelle)" : '' ?></th>
                            <th>Statut</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($classes as $c): 
                            $nb = $effectifs[$c['id_classe']] ?? 0;
                            $cap = (int)$c['capacite'];
                            $pct = $cap > 0 ? min(100, round($nb / $cap * 100)) : 0;
                            $bar_color = $pct >= 100 ? '#e74c3c' : ($pct >= 70 ? '#f39c12' : '#2ecc71');
                        ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($c['libelle']) ?></strong></td>
                                <td><?= htmlspecialchars($c['niveau_libelle'] ?? '-') ?></td>
                                <td><strong><?= number_format((float)$c['frais_scolaire'], 0, ',', ' ') ?></strong></td>
                                <td>
                                    <?= $nb ?> / <?= $cap ?>
                                    <div class="progress"><div class="bar" style="width:<?= $pct ?>%;background:<?= $bar_color ?>;"></div></div>
                                </td>
                                <td><span class="badge-statut badge-<?= strtolower($c['statut']) ?>"><?= htmlspecialchars($c['statut']) ?></span></td>
                                <td>
                                    <div class="actions-cell">
                                        <a href="admin_classes.php?action=edit&id=<?= $c['id_classe'] ?>" class="btn-edit" title="Modifier"><i class="fas fa-edit"></i></a>
                                        <a href="admin_classes.php?action=toggle&id=<?= $c['id_classe'] ?>" class="btn-toggle" title="Activer/ Désactiver" onclick="return confirm('Changer le statut de cette classe ?');"><i class="fas fa-power-off"></i></a>
                                        <a href="admin_classes.php?action=delete&id=<?= $c['id_classe'] ?>" class="btn-delete" title="Supprimer" onclick="return confirm('Supprimer cette classe ?');"><i class="fas fa-trash-alt"></i></a>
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
<div class="modal <?= $open_modal_on_load ? 'active' : '' ?>" id="classeModal">
    <div class="modal-content">
        <div class="modal-header">
            <h2><i class="fas <?= $edit_classe ? 'fa-edit' : 'fa-plus-circle' ?>"></i> <?= $edit_classe ? 'Modifier la Classe' : 'Nouvelle Classe' ?></h2>
            <button type="button" class="modal-close" id="closeModalBtn">&times;</button>
        </div>

        <form method="POST" action="admin_classes.php">
            <input type="hidden" name="edit_id" value="<?= $edit_classe['id_classe'] ?? 0 ?>">
            <div class="form-grid">
                <div class="form-group full-width">
                    <label><i class="fas fa-door-open"></i> Nom de la classe <span class="required">*</span></label>
                    <input type="text" name="libelle" required value="<?= htmlspecialchars($edit_classe['libelle'] ?? '') ?>" placeholder="Ex: 6ème A, CM2 B...">
                </div>

                <div class="form-group">
                    <label><i class="fas fa-layer-group"></i> Niveau <span class="required">*</span></label>
                    <select name="id_niveau" required>
                        <option value="">-- Sélectionner --</option>
                        <?php foreach ($niveaux as $n): ?>
                            <option value="<?= $n['id_niveau'] ?>" <?= ($edit_classe['id_niveau'] ?? '') == $n['id_niveau'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($n['libelle']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label><i class="fas fa-calendar-alt"></i> Année scolaire</label>
                    <select name="id_annee">
                        <option value="">-- Sélectionner --</option>
                        <?php foreach ($annees_list as $a): ?>
                            <option value="<?= $a['id_annee'] ?>" <?= ($edit_classe['id_annee'] ?? $open_annee_id) == $a['id_annee'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($a['libelle']) ?> <?= $a['active'] ? '(Active)' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label><i class="fas fa-money-bill"></i> Frais scolaire</label>
                    <input type="number" step="0.01" min="0" name="frais_scolaire" value="<?= htmlspecialchars($edit_classe['frais_scolaire'] ?? '0') ?>">
                </div>

                <div class="form-group">
                    <label><i class="fas fa-chair"></i> Capacité</label>
                    <input type="number" min="1" name="capacite" value="<?= htmlspecialchars($edit_classe['capacite'] ?? '30') ?>">
                </div>

                <div class="form-group">
                    <label><i class="fas fa-info-circle"></i> Statut</label>
                    <select name="statut">
                        <option value="ACTIVE" <?= ($edit_classe['statut'] ?? 'ACTIVE') === 'ACTIVE' ? 'selected' : '' ?>>Active</option>
                        <option value="INACTIVE" <?= ($edit_classe['statut'] ?? '') === 'INACTIVE' ? 'selected' : '' ?>>Inactive</option>
                    </select>
                </div>

                <div class="form-group full-width">
                    <label><i class="fas fa-tag"></i> Cycle</label>
                    <input type="text" name="cycle" value="<?= htmlspecialchars($edit_classe['cycle'] ?? '') ?>" placeholder="Ex: Primaire, Collège...">
                </div>

                <div class="form-group full-width">
                    <label><i class="fas fa-comment"></i> Description</label>
                    <textarea name="description" rows="2"><?= htmlspecialchars($edit_classe['description'] ?? '') ?></textarea>
                </div>

                <button type="submit" class="btn-submit">
                    <i class="fas <?= $edit_classe ? 'fa-save' : 'fa-plus-circle' ?>"></i>
                    <?= $edit_classe ? 'Enregistrer les modifications' : 'Ajouter la classe' ?>
                </button>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const modal = document.getElementById('classeModal');
    const openBtn = document.getElementById('openModalBtn');
    const closeBtn = document.getElementById('closeModalBtn');

    if (openBtn) {
        openBtn.addEventListener('click', function() {
            modal.classList.add('active');
            // Réinitialiser le formulaire si c'est un nouvel ajout
            if (!modal.querySelector('input[name="edit_id"]').value) {
                modal.querySelector('form').reset();
            }
        });
    }

    if (closeBtn) {
        closeBtn.addEventListener('click', function() {
            modal.classList.remove('active');
            if (window.location.search.includes('action=edit')) {
                window.location.href = 'admin_classes.php';
            }
        });
    }

    window.addEventListener('click', function(e) {
        if (e.target === modal) {
            modal.classList.remove('active');
            if (window.location.search.includes('action=edit')) {
                window.location.href = 'admin_classes.php';
            }
        }
    });

    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') {
            modal.classList.remove('active');
            if (window.location.search.includes('action=edit')) {
                window.location.href = 'admin_classes.php';
            }
        }
    });
});
</script>

</body>
</html>