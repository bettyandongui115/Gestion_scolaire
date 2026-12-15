<?php
// admin_caisses.php - Gestion des caisses (Version simplifiée)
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
$roles_autorises = ['DAF', 'DG', 'DGA', 'PROMOTEUR', 'GESTIONNAIRE', 'CAISSE', 'COMPTABLE'];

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

// Types de devise autorisés
$devises = [
    'FCFA' => 'Franc CFA',
    'EUR'  => 'Euro (€)',
    'USD'  => 'Dollar ($)',
    'GBP'  => 'Livre sterling (£)',
    'CAD'  => 'Dollar canadien (C$)',
    'XOF'  => 'Franc CFA UEMOA'
];

// ---------- AJOUT / MODIFICATION ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $edit_id       = (int)($_POST['edit_id'] ?? 0);
    $nom           = trim($_POST['nom'] ?? '');
    $devise        = trim($_POST['devise'] ?? 'FCFA');
    $montant_initial = (float)str_replace(',', '.', $_POST['montant_initial'] ?? '0');
    $actif         = isset($_POST['actif']) ? 1 : 0;

    // Vérifier que la devise est valide
    if (!array_key_exists($devise, $devises)) $devise = 'FCFA';

    if ($nom !== '') {
        try {
            if ($edit_id > 0) {
                // Mise à jour - le solde actuel ne change pas si on modifie le solde initial
                $stmt = $pdo->prepare("UPDATE caisses SET nom = ?, devise = ?, solde_initial = ?, actif = ? WHERE id_caisse = ?");
                $stmt->execute([$nom, $devise, $montant_initial, $actif, $edit_id]);
                $success = "Caisse mise à jour avec succès.";
            } else {
                // Nouvelle caisse - solde actuel = montant initial
                $stmt = $pdo->prepare("INSERT INTO caisses (nom, devise, solde_initial, solde_actuel, actif) VALUES (?,?,?,?,?)");
                $stmt->execute([$nom, $devise, $montant_initial, $montant_initial, $actif]);
                $success = "Caisse ajoutée avec succès.";
            }
        } catch (PDOException $e) {
            $error = "Erreur lors de l'enregistrement : " . $e->getMessage();
        }
    } else {
        $error = "Le nom de la caisse est obligatoire.";
    }
}

// ---------- SUPPRESSION / ACTIVATION ----------
if (isset($_GET['action']) && isset($_GET['id'])) {
    $id = (int)$_GET['id'];

    if ($_GET['action'] === 'delete') {
        try {
            // Vérifier si la caisse est utilisée dans des paiements
            $stmt = $pdo->prepare("SELECT COUNT(*) as total FROM paiements WHERE id_caisse = ?");
            $stmt->execute([$id]);
            $count = $stmt->fetch(PDO::FETCH_ASSOC)['total'];
            
            if ($count > 0) {
                header('Location: gestionnaire_caisses.php?msg=fk_error');
                exit;
            } else {
                $pdo->prepare("DELETE FROM caisses WHERE id_caisse = ?")->execute([$id]);
                header('Location: gestionnaire_caisses.php?msg=deleted');
                exit;
            }
        } catch (PDOException $e) {
            header('Location: gestionnaire_caisses.php?msg=fk_error');
            exit;
        }
    }

    if ($_GET['action'] === 'toggle') {
        $pdo->prepare("UPDATE caisses SET actif = IF(actif = 1, 0, 1) WHERE id_caisse = ?")->execute([$id]);
        header('Location: gestionnaire_caisses.php?msg=toggled');
        exit;
    }
}

if (isset($_GET['msg'])) {
    if ($_GET['msg'] === 'deleted')  $info  = "La caisse a été supprimée.";
    if ($_GET['msg'] === 'toggled')  $info  = "Le statut de la caisse a été mis à jour.";
    if ($_GET['msg'] === 'fk_error') $error = "Impossible de supprimer cette caisse : elle est utilisée par des paiements.";
}

// ---------- DONNÉES POUR MODIFICATION ----------
$edit_caisse = null;
$open_modal_on_load = false;
if (isset($_GET['action']) && $_GET['action'] === 'edit' && isset($_GET['id'])) {
    $stmt = $pdo->prepare("SELECT * FROM caisses WHERE id_caisse = ?");
    $stmt->execute([(int)$_GET['id']]);
    $edit_caisse = $stmt->fetch();
    if ($edit_caisse) $open_modal_on_load = true;
}

// ---------- RECHERCHE + LISTE ----------
$search_term = trim($_GET['search'] ?? '');
$devise_filter = trim($_GET['devise'] ?? '');

$query  = "SELECT * FROM caisses WHERE 1=1";
$params = [];

if ($search_term !== '') {
    $query .= " AND nom LIKE ?";
    $params[] = "%$search_term%";
}
if ($devise_filter !== '' && array_key_exists($devise_filter, $devises)) {
    $query .= " AND devise = ?";
    $params[] = $devise_filter;
}
$query .= " ORDER BY actif DESC, nom ASC";

$stmt = $pdo->prepare($query);
$stmt->execute($params);
$caisses = $stmt->fetchAll();

// ---------- STATISTIQUES ----------
$nb_actives  = (int)$pdo->query("SELECT COUNT(*) FROM caisses WHERE actif = 1")->fetchColumn();
$total_solde = (float)$pdo->query("SELECT COALESCE(SUM(solde_actuel),0) FROM caisses WHERE actif = 1")->fetchColumn();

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
    <title>Gestion des Caisses</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        /* ============================================================
           PALETTE : BLEU NUIT, BLEU ROYAL, BLEU CLAIR, BLANC, OR
           ============================================================ */
        :root {
            --primary: #0A1A2F;
            --secondary: #1E3A8A;
            --blue-light: #60A5FA;
            --surface: #E2E8F0;
            --white: #FFFFFF;
            --gold: #FACC15;
            --success: #22C55E;
            --danger: #EF4444;
            --warning: #F59E0B;
            --text: #1E293B;
            --text-light: #64748B;
            --sidebar-width: 250px;
            --radius: 14px;
            --shadow: 0 4px 20px rgba(10,26,47,0.08);
        }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { 
            font-family: 'Inter', 'Segoe UI', sans-serif; 
            background: #F1F5F9; 
            color: var(--text); 
            min-height: 100vh;
            display: flex;
        }

        /* ===== SIDEBAR ===== */
        .sidebar {
            width: var(--sidebar-width);
            background: var(--primary);
            color: var(--white);
            padding: 20px 0;
            position: fixed;
            height: 100vh;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            box-shadow: 4px 0 20px rgba(10,26,47,0.3);
            z-index: 100;
        }
        .sidebar .brand {
            font-size: 18px;
            font-weight: 800;
            padding: 0 20px 20px 20px;
            border-bottom: 1px solid rgba(250,204,21,0.2);
            display: flex;
            align-items: center;
            gap: 12px;
        }
        .sidebar .brand img {
            height: 40px;
            width: 40px;
            border-radius: 50%;
            object-fit: cover;
            border: 2px solid var(--gold);
        }
        .sidebar ul {
            list-style: none;
            margin-top: 20px;
        }
        .sidebar ul li a {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 12px 20px;
            color: #94A3B8;
            text-decoration: none;
            transition: all 0.3s;
            font-size: 14px;
            border-left: 3px solid transparent;
        }
        .sidebar ul li a:hover,
        .sidebar ul li a.active {
            background: rgba(96,165,250,0.1);
            color: var(--blue-light);
            border-left-color: var(--gold);
        }
        .sidebar ul li a i {
            width: 20px;
        }
        .sidebar ul li a .badge {
            background: var(--danger);
            color: white;
            font-size: 10px;
            padding: 1px 8px;
            border-radius: 10px;
            margin-left: auto;
        }
        .logout-btn {
            margin: 20px;
            padding: 10px;
            background: rgba(239,68,68,0.15);
            color: var(--white);
            text-align: center;
            text-decoration: none;
            border-radius: 8px;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            transition: all 0.3s;
            border: 1px solid rgba(239,68,68,0.3);
        }
        .logout-btn:hover {
            background: var(--danger);
        }

        /* ===== MAIN ===== */
        .main {
            margin-left: var(--sidebar-width);
            flex: 1;
            padding: 25px 30px;
        }

        /* ===== TOPBAR ===== */
        .topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 25px;
            background: var(--white);
            padding: 15px 25px;
            border-radius: var(--radius);
            box-shadow: var(--shadow);
            border: 1px solid var(--surface);
            border-bottom: 3px solid var(--gold);
            flex-wrap: wrap;
            gap: 10px;
        }
        .topbar h1 {
            font-size: 20px;
            color: var(--primary);
            display: flex;
            align-items: center;
            gap: 12px;
        }
        .topbar h1 i {
            color: var(--gold);
        }
        .topbar .user-info {
            display: flex;
            align-items: center;
            gap: 15px;
        }
        .topbar .user-info .avatar {
            width: 42px;
            height: 42px;
            border-radius: 50%;
            background: var(--secondary);
            color: var(--white);
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 700;
            font-size: 16px;
            border: 2px solid var(--gold);
        }
        .topbar .user-info .name {
            font-weight: 600;
            font-size: 14px;
            color: var(--primary);
        }
        .topbar .user-info .role {
            font-size: 12px;
            color: var(--text-light);
        }

        /* ===== ALERTS ===== */
        .alert {
            padding: 14px 20px;
            border-radius: var(--radius);
            margin-bottom: 20px;
            display: flex;
            align-items: center;
            gap: 12px;
        }
        .alert-success {
            background: #D1FAE5;
            color: #065F46;
            border-left: 4px solid var(--success);
        }
        .alert-error {
            background: #FEE2E2;
            color: #991B1B;
            border-left: 4px solid var(--danger);
        }
        .alert-info {
            background: #DBEAFE;
            color: var(--secondary);
            border-left: 4px solid var(--blue-light);
        }
        .alert-warning {
            background: #FEF3C7;
            color: #92400E;
            border-left: 4px solid var(--warning);
        }

        /* ===== STATS ===== */
        .stats-row {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 15px;
            margin-bottom: 25px;
        }
        .stat-card {
            background: var(--white);
            border-radius: var(--radius);
            padding: 18px 20px;
            box-shadow: var(--shadow);
            display: flex;
            align-items: center;
            gap: 15px;
            border: 1px solid var(--surface);
            border-top: 3px solid var(--gold);
            transition: transform 0.3s;
        }
        .stat-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 8px 30px rgba(10,26,47,0.12);
        }
        .stat-card .icon {
            width: 48px;
            height: 48px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 20px;
            color: var(--white);
            border: 1px solid var(--blue-light);
        }
        .stat-card .value {
            font-size: 22px;
            font-weight: 700;
            color: var(--primary);
        }
        .stat-card .label {
            font-size: 12px;
            color: var(--text-light);
        }

        /* ===== SEARCH ===== */
        .search-bar {
            background: var(--white);
            padding: 18px 22px;
            border-radius: var(--radius);
            margin-bottom: 20px;
            box-shadow: var(--shadow);
            border: 1px solid var(--surface);
        }
        .search-form {
            display: flex;
            gap: 12px;
            align-items: flex-end;
            flex-wrap: wrap;
        }
        .form-group {
            display: flex;
            flex-direction: column;
            gap: 4px;
        }
        .form-group label {
            font-size: 12px;
            font-weight: 600;
            color: var(--secondary);
            text-transform: uppercase;
            letter-spacing: 0.3px;
        }
        .form-group input,
        .form-group select {
            padding: 8px 12px;
            border: 2px solid var(--surface);
            border-radius: 8px;
            font-size: 13px;
            outline: none;
            background: var(--white);
            transition: all 0.3s;
            min-width: 150px;
        }
        .form-group input:focus,
        .form-group select:focus {
            border-color: var(--blue-light);
            box-shadow: 0 0 0 4px rgba(96,165,250,0.1);
        }

        /* ===== BUTTONS ===== */
        .btn {
            padding: 8px 18px;
            border: none;
            border-radius: 8px;
            cursor: pointer;
            font-weight: 600;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            font-size: 13px;
            transition: all 0.3s;
        }
        .btn:hover {
            transform: translateY(-2px);
            opacity: 0.9;
        }
        .btn-search {
            background: var(--secondary);
            color: var(--white);
            border: 1px solid var(--blue-light);
        }
        .btn-add {
            background: var(--primary);
            color: var(--white);
            border: 1px solid var(--gold);
        }
        .btn-edit {
            background: var(--secondary);
            color: var(--white);
        }
        .btn-delete {
            background: var(--danger);
            color: var(--white);
        }
        .btn-toggle {
            background: var(--warning);
            color: var(--white);
        }
        .btn-reset {
            background: var(--text-light);
            color: var(--white);
        }
        .btn-back {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 8px 16px;
            background: var(--surface);
            color: var(--text);
            border-radius: 8px;
            text-decoration: none;
            font-size: 13px;
            font-weight: 500;
            transition: all 0.3s;
        }
        .btn-back:hover {
            background: #CBD5E1;
        }

        .actions-bar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 15px;
            flex-wrap: wrap;
            gap: 10px;
        }
        .actions-bar h2 {
            font-size: 18px;
            color: var(--primary);
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .actions-bar h2 span {
            font-weight: 400;
            font-size: 14px;
            color: var(--text-light);
        }

        /* ===== TABLE ===== */
        .table-container {
            background: var(--white);
            border-radius: var(--radius);
            box-shadow: var(--shadow);
            overflow: hidden;
            border: 1px solid var(--surface);
        }
        .table-wrapper {
            overflow-x: auto;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13px;
        }
        th {
            background: var(--primary);
            color: var(--white);
            padding: 12px 16px;
            font-size: 11px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            border-bottom: 2px solid var(--gold);
            text-align: left;
            white-space: nowrap;
        }
        td {
            padding: 12px 16px;
            border-bottom: 1px solid var(--surface);
            vertical-align: middle;
        }
        tr:hover {
            background: #F8FAFC;
        }

        .badge-devise {
            padding: 4px 12px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: #DBEAFE;
            color: var(--secondary);
        }

        .badge-statut {
            padding: 3px 12px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 600;
            text-transform: uppercase;
        }
        .badge-statut.actif {
            background: #D1FAE5;
            color: #065F46;
        }
        .badge-statut.inactif {
            background: #FEE2E2;
            color: #991B1B;
        }

        .solde-cell {
            font-weight: 700;
            color: var(--primary);
        }

        .actions-cell {
            display: flex;
            gap: 6px;
            flex-wrap: wrap;
        }
        .actions-cell a {
            width: 32px;
            height: 32px;
            border-radius: 6px;
            display: flex;
            align-items: center;
            justify-content: center;
            color: var(--white);
            text-decoration: none;
            font-size: 13px;
            transition: all 0.3s;
        }
        .actions-cell a:hover {
            transform: scale(1.1);
        }

        .empty-state {
            text-align: center;
            padding: 50px 20px;
            color: var(--text-light);
        }
        .empty-state i {
            font-size: 48px;
            color: var(--blue-light);
            margin-bottom: 15px;
        }

        /* ===== MODAL ===== */
        .modal {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(10,26,47,0.6);
            z-index: 1000;
            justify-content: center;
            align-items: center;
            backdrop-filter: blur(4px);
        }
        .modal.active {
            display: flex;
        }
        .modal-content {
            background: var(--white);
            border-radius: var(--radius);
            width: 100%;
            max-width: 520px;
            max-height: 90vh;
            overflow-y: auto;
            padding: 28px;
            box-shadow: 0 5px 30px rgba(10,26,47,0.3);
            border-top: 5px solid var(--gold);
        }
        .modal-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            border-bottom: 2px solid var(--surface);
            padding-bottom: 15px;
            margin-bottom: 20px;
        }
        .modal-header h2 {
            font-size: 18px;
            color: var(--primary);
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .modal-header h2 i {
            color: var(--gold);
        }
        .modal-close {
            background: none;
            border: none;
            font-size: 24px;
            cursor: pointer;
            color: var(--text-light);
            transition: all 0.3s;
            padding: 0 8px;
        }
        .modal-close:hover {
            color: var(--danger);
            transform: rotate(90deg);
        }

        .form-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 15px;
        }
        .full-width {
            grid-column: span 2;
        }
        .required {
            color: var(--danger);
        }
        .checkbox-group {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 8px 0;
        }
        .checkbox-group input {
            width: 18px;
            height: 18px;
            accent-color: var(--secondary);
            cursor: pointer;
        }
        .checkbox-group label {
            font-size: 14px;
            font-weight: 500;
            color: var(--text);
            cursor: pointer;
        }

        .btn-submit {
            grid-column: span 2;
            padding: 12px;
            background: var(--primary);
            color: var(--white);
            border: none;
            border-radius: 8px;
            font-weight: 700;
            font-size: 16px;
            cursor: pointer;
            margin-top: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            transition: all 0.3s;
            border: 1px solid var(--gold);
        }
        .btn-submit:hover {
            background: var(--secondary);
            transform: translateY(-2px);
            box-shadow: 0 4px 15px rgba(30,58,138,0.3);
        }

        .info-auto {
            font-size: 12px;
            color: var(--text-light);
            margin-top: 4px;
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .info-auto i {
            color: var(--blue-light);
        }

        .mobile-menu-btn {
            display: none;
            background: var(--primary);
            color: white;
            border: none;
            padding: 8px 12px;
            border-radius: 8px;
            font-size: 18px;
            cursor: pointer;
        }

        @media (max-width: 768px) {
            .sidebar {
                transform: translateX(-100%);
                position: fixed;
                z-index: 200;
                width: 280px;
            }
            .sidebar.open {
                transform: translateX(0);
            }
            .main {
                margin-left: 0;
                padding: 15px;
            }
            .stats-row {
                grid-template-columns: 1fr 1fr;
            }
            .search-form {
                flex-direction: column;
                align-items: stretch;
            }
            .form-group input,
            .form-group select {
                min-width: 100%;
            }
            .topbar {
                flex-direction: column;
                gap: 10px;
                align-items: flex-start;
            }
            .mobile-menu-btn {
                display: block !important;
            }
            .form-grid {
                grid-template-columns: 1fr;
            }
            .full-width {
                grid-column: span 1;
            }
            .btn-submit {
                grid-column: span 1;
            }
        }
    </style>
</head>
<body>

<!-- ===== SIDEBAR ===== -->
<aside class="sidebar" id="sidebar">
    <div>
        <div class="brand"><img src="de.jpg" alt="Logo"> CSHA</div>
        <ul>
            <li><a href="gestionnaire_dashboard.php"><i class="fas fa-tachometer-alt"></i> Tableau de bord</a></li>
            <li><a href="admin_liste_eleves.php"><i class="fas fa-users"></i> Élèves</a></li>
            <li><a href="admin_inscriptions.php"><i class="fas fa-clipboard-list"></i> Inscriptions</a></li>
            <li><a href="gestionnaire_paiements.php"><i class="fas fa-money-bill-wave"></i> Paiements</a></li>
    </div>
    <a href="logout.php" class="logout-btn"><i class="fas fa-sign-out-alt"></i> Déconnexion</a>
</aside>

<!-- ===== MAIN ===== -->
<main class="main">

    <!-- ===== TOPBAR ===== -->
    <div class="topbar">
        <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
            <button class="mobile-menu-btn" onclick="toggleSidebar()"><i class="fas fa-bars"></i></button>
            <h1><i class="fas fa-cash-register"></i> Gestion des Caisses</h1>
            <a href="admin_daf.php" class="btn-back"><i class="fas fa-arrow-left"></i> Retour</a>
        </div>
        <div class="user-info">
            <div>
                <div class="name"><?= htmlspecialchars(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? 'Utilisateur')) ?></div>
                <div class="role"><?= htmlspecialchars($role_nom ?? 'Administrateur') ?></div>
            </div>
            <div class="avatar"><?= strtoupper(substr($user['prenom'] ?? 'U', 0, 1)) ?></div>
        </div>
    </div>

    <!-- ===== ALERTS ===== -->
    <?php if (isset($success)): ?><div class="alert alert-success"><i class="fas fa-check-circle"></i> <?= htmlspecialchars($success) ?></div><?php endif; ?>
    <?php if (isset($error)): ?><div class="alert alert-error"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($error) ?></div><?php endif; ?>
    <?php if (isset($info)): ?><div class="alert alert-info"><i class="fas fa-info-circle"></i> <?= htmlspecialchars($info) ?></div><?php endif; ?>

    <!-- ===== STATISTIQUES ===== -->
    <div class="stats-row">
        <div class="stat-card">
            <div class="icon" style="background:var(--secondary);"><i class="fas fa-cash-register"></i></div>
            <div>
                <div class="value"><?= count($caisses) ?></div>
                <div class="label">Total caisses</div>
            </div>
        </div>
        <div class="stat-card">
            <div class="icon" style="background:var(--success);"><i class="fas fa-check-circle"></i></div>
            <div>
                <div class="value"><?= $nb_actives ?></div>
                <div class="label">Caisses actives</div>
            </div>
        </div>
        <div class="stat-card">
            <div class="icon" style="background:#8B5CF6;"><i class="fas fa-hand-holding-usd"></i></div>
            <div>
                <div class="value"><?= number_format($total_solde, 0, ',', ' ') ?></div>
                <div class="label">Solde total</div>
            </div>
        </div>
    </div>

    <!-- ===== RECHERCHE ===== -->
    <div class="search-bar">
        <form method="GET" action="gestionnaire_caisses.php" class="search-form">
            <div class="form-group">
                <label><i class="fas fa-search"></i> Rechercher</label>
                <input type="text" name="search" value="<?= htmlspecialchars($search_term) ?>" placeholder="Nom de la caisse...">
            </div>
            <div class="form-group">
                <label><i class="fas fa-filter"></i> Devise</label>
                <select name="devise">
                    <option value="">Toutes</option>
                    <?php foreach ($devises as $key => $label): ?>
                        <option value="<?= $key ?>" <?= $devise_filter === $key ? 'selected' : '' ?>><?= $label ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button type="submit" class="btn btn-search"><i class="fas fa-search"></i> Filtrer</button>
            <?php if ($search_term !== '' || $devise_filter !== ''): ?>
                <a href="gestionnaire_caisses.php" class="btn btn-reset"><i class="fas fa-times"></i> Réinitialiser</a>
            <?php endif; ?>
        </form>
    </div>

    <!-- ===== ACTIONS ===== -->
    <div class="actions-bar">
        <h2><i class="fas fa-list"></i> Liste des caisses <span>(<?= count($caisses) ?>)</span></h2>
        <button type="button" class="btn btn-add" id="openModalBtn">
            <i class="fas fa-plus"></i> Nouvelle caisse
        </button>
    </div>

    <!-- ===== TABLEAU ===== -->
    <div class="table-container">
        <div class="table-wrapper">
            <?php if (empty($caisses)): ?>
                <div class="empty-state">
                    <i class="fas fa-cash-register"></i>
                    <h3>Aucune caisse trouvée</h3>
                    <p>Créez une nouvelle caisse ou modifiez vos critères de recherche.</p>
                </div>
            <?php else: ?>
                <table>
                    <thead>
                        <tr>
                            <th>Nom</th>
                            <th>Devise</th>
                            <th>Montant initial</th>
                            <th>Solde actuel</th>
                            <th>Statut</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($caisses as $c): ?>
                            <tr>
                                <td><strong style="color:var(--primary);"><?= htmlspecialchars($c['nom']) ?></strong></td>
                                <td>
                                    <span class="badge-devise">
                                        <i class="fas fa-coins"></i>
                                        <?= htmlspecialchars($c['devise'] ?? 'FCFA') ?>
                                    </span>
                                </td>
                                <td><?= number_format((float)$c['solde_initial'], 0, ',', ' ') ?></td>
                                <td class="solde-cell"><?= number_format((float)$c['solde_actuel'], 0, ',', ' ') ?></td>
                                <td>
                                    <span class="badge-statut <?= $c['actif'] ? 'actif' : 'inactif' ?>">
                                        <?= $c['actif'] ? '✅ Actif' : '❌ Inactif' ?>
                                    </span>
                                </td>
                                <td>
                                    <div class="actions-cell">
                                        <a href="gestionnaire_caisses.php?action=edit&id=<?= $c['id_caisse'] ?>" class="btn-edit" title="Modifier"><i class="fas fa-edit"></i></a>
                                        <a href="gestionnaire_caisses.php?action=toggle&id=<?= $c['id_caisse'] ?>" class="btn-toggle" title="<?= $c['actif'] ? 'Désactiver' : 'Activer' ?>" onclick="return confirm('Changer le statut de cette caisse ?');"><i class="fas fa-power-off"></i></a>
                                        <a href="gestionnaire_caisses.php?action=delete&id=<?= $c['id_caisse'] ?>" class="btn-delete" title="Supprimer" onclick="return confirm('Supprimer définitivement cette caisse ?');"><i class="fas fa-trash-alt"></i></a>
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

<!-- ===== MODAL AJOUT / MODIFICATION ===== -->
<div class="modal <?= $open_modal_on_load ? 'active' : '' ?>" id="caisseModal">
    <div class="modal-content">
        <div class="modal-header">
            <h2><i class="fas <?= $edit_caisse ? 'fa-edit' : 'fa-plus-circle' ?>"></i> <?= $edit_caisse ? 'Modifier la caisse' : 'Nouvelle caisse' ?></h2>
            <button type="button" class="modal-close" id="closeModalBtn">&times;</button>
        </div>

        <form method="POST" action="gestionnaire_caisses.php">
            <input type="hidden" name="edit_id" value="<?= $edit_caisse['id_caisse'] ?? 0 ?>">

            <div class="form-grid">
                <div class="form-group full-width">
                    <label><i class="fas fa-cash-register"></i> Nom de la caisse <span class="required">*</span></label>
                    <input type="text" name="nom" required value="<?= htmlspecialchars($edit_caisse['nom'] ?? '') ?>" placeholder="Ex: Caisse principale">
                </div>

                <div class="form-group">
                    <label><i class="fas fa-coins"></i> Devise</label>
                    <select name="devise">
                        <?php foreach ($devises as $key => $label): ?>
                            <option value="<?= $key ?>" <?= ($edit_caisse['devise'] ?? 'FCFA') === $key ? 'selected' : '' ?>><?= $label ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label><i class="fas fa-money-bill-wave"></i> Montant initial</label>
                    <input type="number" step="0.01" name="montant_initial" value="<?= htmlspecialchars($edit_caisse['solde_initial'] ?? '0') ?>" placeholder="0">
                    <div class="info-auto">
                        <i class="fas fa-info-circle"></i> 
                        <?= $edit_caisse ? 'Modifie le solde initial (le solde actuel reste inchangé)' : 'Le solde actuel sera égal au montant initial' ?>
                    </div>
                </div>

                <div class="form-group full-width checkbox-group">
                    <input type="checkbox" name="actif" id="actif" value="1" <?= ($edit_caisse['actif'] ?? 1) ? 'checked' : '' ?>>
                    <label for="actif">Caisse active</label>
                </div>

                <button type="submit" class="btn-submit">
                    <i class="fas <?= $edit_caisse ? 'fa-save' : 'fa-plus-circle' ?>"></i>
                    <?= $edit_caisse ? 'Enregistrer les modifications' : 'Ajouter la caisse' ?>
                </button>
            </div>
        </form>
    </div>
</div>

<script>
    // ===== TOGGLE SIDEBAR MOBILE =====
    function toggleSidebar() {
        document.getElementById('sidebar').classList.toggle('open');
    }

    document.addEventListener('click', function(e) {
        const sidebar = document.getElementById('sidebar');
        const menuBtn = document.querySelector('.mobile-menu-btn');
        if (window.innerWidth <= 768) {
            if (!sidebar.contains(e.target) && !menuBtn.contains(e.target)) {
                sidebar.classList.remove('open');
            }
        }
    });

    // ===== MODAL =====
    document.addEventListener('DOMContentLoaded', function() {
        const modal = document.getElementById('caisseModal');
        const openBtn = document.getElementById('openModalBtn');
        const closeBtn = document.getElementById('closeModalBtn');

        if (openBtn) {
            openBtn.addEventListener('click', function() {
                modal.classList.add('active');
                // Réinitialiser le formulaire si c'est un nouvel ajout
                if (!modal.querySelector('input[name="edit_id"]').value) {
                    modal.querySelector('form').reset();
                    document.getElementById('actif').checked = true;
                }
            });
        }

        if (closeBtn) {
            closeBtn.addEventListener('click', function() {
                modal.classList.remove('active');
                if (window.location.search.includes('action=edit')) {
                    window.location.href = 'gestionnaire_caisses.php';
                }
            });
        }

        window.addEventListener('click', function(e) {
            if (e.target === modal) {
                modal.classList.remove('active');
                if (window.location.search.includes('action=edit')) {
                    window.location.href = 'gestionnaire_caisses.php';
                }
            }
        });

        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                modal.classList.remove('active');
                if (window.location.search.includes('action=edit')) {
                    window.location.href = 'gestionnaire_caisses.php';
                }
            }
        });
    });
</script>

</body>
</html>