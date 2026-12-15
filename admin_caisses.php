<?php
// admin_caisses.php - Gestion des caisses + affichage des paiements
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

// ===== DÉTERMINER L'URL DU TABLEAU DE BORD =====
if ($role_nom === 'DAF') {
    $dashboard_url = 'daf_dashboard.php';
} elseif ($role_nom === 'GESTIONNAIRE' || $role_nom === 'ADMIN') {
    $dashboard_url = 'gestionnaire_dashboard.php';
} elseif ($role_nom === 'DIRECTEUR_ETUDES') {
    $dashboard_url = 'directeur_dashboard.php';
} elseif ($role_nom === 'PROMOTEUR') {
    $dashboard_url = 'promoteur_dashboard.php';
} elseif ($role_nom === 'COMPTABLE') {
    $dashboard_url = 'admin_comptable.php';
} else {
    $dashboard_url = 'gestionnaire_dashboard.php';
}

// Récupérer les informations de l'utilisateur connecté
if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ? LIMIT 1");
} else {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ? AND actif = 1 LIMIT 1");
}
$stmt->execute([$user_id]);
$user = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

// Types autorisés (correspond à l'ENUM de la table)
$types_caisse = [
    'ESPECES'      => ['label' => 'Espèces',      'icon' => 'fa-money-bill-wave'],
    'MOBILE_MONEY' => ['label' => 'Mobile Money', 'icon' => 'fa-mobile-alt'],
    'AUTRE'        => ['label' => 'Autre',        'icon' => 'fa-wallet']
];

// ---------- AJOUT / MODIFICATION ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $edit_id       = (int)($_POST['edit_id'] ?? 0);
    $nom           = trim($_POST['nom'] ?? '');
    $type          = strtoupper(trim($_POST['type'] ?? 'ESPECES'));
    $numero_compte = trim($_POST['numero_compte'] ?? '');
    $solde_initial = (float)str_replace(',', '.', $_POST['solde_initial'] ?? '0');
    $solde_actuel  = (isset($_POST['solde_actuel']) && $_POST['solde_actuel'] !== '')
                     ? (float)str_replace(',', '.', $_POST['solde_actuel'])
                     : $solde_initial;
    $actif         = isset($_POST['actif']) ? 1 : 0;

    if (!array_key_exists($type, $types_caisse)) $type = 'ESPECES';

    if ($nom !== '') {
        try {
            if ($edit_id > 0) {
                $stmt = $pdo->prepare("UPDATE caisses SET nom = ?, type = ?, numero_compte = ?, solde_initial = ?, solde_actuel = ?, actif = ? WHERE id_caisse = ?");
                $stmt->execute([$nom, $type, $numero_compte !== '' ? $numero_compte : null, $solde_initial, $solde_actuel, $actif, $edit_id]);
                $success = "Caisse mise à jour avec succès.";
            } else {
                $stmt = $pdo->prepare("INSERT INTO caisses (nom, type, numero_compte, solde_initial, solde_actuel, actif) VALUES (?,?,?,?,?,?)");
                $stmt->execute([$nom, $type, $numero_compte !== '' ? $numero_compte : null, $solde_initial, $solde_actuel, $actif]);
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
            $stmt = $pdo->prepare("SELECT COUNT(*) as total FROM paiements WHERE id_caisse = ?");
            $stmt->execute([$id]);
            $count = $stmt->fetch(PDO::FETCH_ASSOC)['total'];
            
            if ($count > 0) {
                header('Location: admin_caisses.php?msg=fk_error'); 
                exit;
            } else {
                $pdo->prepare("DELETE FROM caisses WHERE id_caisse = ?")->execute([$id]);
                header('Location: admin_caisses.php?msg=deleted'); 
                exit;
            }
        } catch (PDOException $e) {
            header('Location: admin_caisses.php?msg=fk_error'); 
            exit;
        }
    }

    if ($_GET['action'] === 'toggle') {
        $pdo->prepare("UPDATE caisses SET actif = IF(actif = 1, 0, 1) WHERE id_caisse = ?")->execute([$id]);
        header('Location: admin_caisses.php?msg=toggled'); 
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

// ---------- RECHERCHE + LISTE DES CAISSES ----------
$search_term = trim($_GET['search'] ?? '');
$type_filter = strtoupper(trim($_GET['type'] ?? ''));

$query  = "SELECT * FROM caisses WHERE 1=1";
$params = [];

if ($search_term !== '') {
    $query .= " AND (nom LIKE ? OR numero_compte LIKE ?)";
    $params[] = "%$search_term%";
    $params[] = "%$search_term%";
}
if ($type_filter !== '' && array_key_exists($type_filter, $types_caisse)) {
    $query .= " AND type = ?";
    $params[] = $type_filter;
}
$query .= " ORDER BY actif DESC, nom ASC";

$stmt = $pdo->prepare($query);
$stmt->execute($params);
$caisses = $stmt->fetchAll();

// ---------- STATISTIQUES CAISSES ----------
$nb_actives  = (int)$pdo->query("SELECT COUNT(*) FROM caisses WHERE actif = 1")->fetchColumn();
$total_solde = (float)$pdo->query("SELECT COALESCE(SUM(solde_actuel),0) FROM caisses WHERE actif = 1")->fetchColumn();

// ---------- RÉCUPÉRATION DES PAIEMENTS ----------
$filter_caisse_id = isset($_GET['filter_caisse']) ? (int)$_GET['filter_caisse'] : 0;

// ✅ Vérifie si la table types_frais existe pour adapter la requête
$has_types_frais = false;
try {
    $pdo->query("SELECT 1 FROM types_frais LIMIT 1");
    $has_types_frais = true;
} catch (PDOException $e) { $has_types_frais = false; }

// ✅ Vérifie si la colonne "mois" existe dans paiements
$has_mois = false;
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM paiements LIKE 'mois'");
    $has_mois = $stmt->rowCount() > 0;
} catch (PDOException $e) { $has_mois = false; }

// ✅ Vérifie si la colonne "motif" existe dans paiements
$has_motif = false;
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM paiements LIKE 'motif'");
    $has_motif = $stmt->rowCount() > 0;
} catch (PDOException $e) { $has_motif = false; }

// Construction dynamique de la requête
$select_extra = "";
if ($has_types_frais) {
    $select_extra .= ", tf.libelle AS type_frais_libelle";
}
if ($has_mois) {
    $select_extra .= ", p.mois AS mois_paiement";
}
if ($has_motif) {
    $select_extra .= ", p.motif AS motif_paiement";
}

$join_extra = "";
if ($has_types_frais) {
    $join_extra .= " LEFT JOIN types_frais tf ON p.id_type_frais = tf.id_type_frais ";
}

$sql_paiements = "
    SELECT p.*, 
           CONCAT(e.nom, ' ', e.prenom) AS eleve_nom,
           c.nom AS caisse_nom,
           c.type AS caisse_type
           $select_extra
    FROM paiements p
    LEFT JOIN eleves e ON p.id_eleve = e.id_eleve
    LEFT JOIN caisses c ON p.id_caisse = c.id_caisse
    $join_extra
    WHERE 1=1
";
$params_paiements = [];
if ($filter_caisse_id > 0) {
    $sql_paiements .= " AND p.id_caisse = ?";
    $params_paiements[] = $filter_caisse_id;
}
$sql_paiements .= " ORDER BY p.date_paiement DESC LIMIT 50";

$stmt = $pdo->prepare($sql_paiements);
$stmt->execute($params_paiements);
$paiements = $stmt->fetchAll();

$total_paiements = count($paiements);
$montant_total = array_sum(array_column($paiements, 'montant_paye'));

// ✅ Table des mois pour affichage
$mois_noms = [
    1 => 'Janvier', 2 => 'Février', 3 => 'Mars', 4 => 'Avril',
    5 => 'Mai', 6 => 'Juin', 7 => 'Juillet', 8 => 'Août',
    9 => 'Septembre', 10 => 'Octobre', 11 => 'Novembre', 12 => 'Décembre'
];

// Messages non lus (pour la sidebar)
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
    <title>Gestion des Caisses & Paiements</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        /* ============================================================
           PALETTE : BLEU NUIT, BLEU ROYAL, BLEU CLAIR, BLANC, OR
           ============================================================ */
        :root {
            --primary: #0A1A2F;          /* Bleu nuit profond */
            --secondary: #1E3A8A;        /* Bleu royal */
            --blue-light: #60A5FA;       /* Bleu clair */
            --surface: #E2E8F0;          /* Gris bleuté */
            --white: #FFFFFF;            /* Blanc pur */
            --gold: #FACC15;             /* Or doux */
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
            border-bottom: 3px solid var(--blue-light);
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

        .badge-type {
            padding: 4px 12px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .badge-ESPECES {
            background: #D1FAE5;
            color: #065F46;
        }
        .badge-MOBILE_MONEY {
            background: #FEF3C7;
            color: #92400E;
        }
        .badge-AUTRE {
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

        /* ✅ Badges nature du paiement */
        .nature-paiement {
            display: flex;
            flex-direction: column;
            gap: 3px;
        }
        .nature-libelle {
            font-weight: 600;
            color: var(--primary);
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 12px;
        }
        .nature-libelle i {
            color: var(--secondary);
        }
        .nature-mois {
            font-size: 11px;
            color: #92400E;
            background: #FEF3C7;
            padding: 1px 8px;
            border-radius: 10px;
            display: inline-block;
            font-weight: 600;
            width: fit-content;
        }
        .nature-motif {
            font-size: 11px;
            color: var(--text-light);
            font-style: italic;
        }
        .nature-vide {
            color: var(--text-light);
            font-style: italic;
            font-size: 12px;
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
            max-width: 600px;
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
            <li><a href="admin_comptable.php"><i class="fas fa-home"></i> Tableau de bord</a></li>
            <li><a href="admin_caisses.php" class="active"><i class="fas fa-cash-register"></i> Caisses</a></li>
        </ul>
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

    <!-- ===== STATISTIQUES CAISSES ===== -->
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

    <!-- ===== RECHERCHE CAISSES ===== -->
    <div class="search-bar">
        <form method="GET" action="admin_caisses.php" class="search-form">
            <div class="form-group">
                <label><i class="fas fa-search"></i> Rechercher</label>
                <input type="text" name="search" value="<?= htmlspecialchars($search_term) ?>" placeholder="Nom ou numéro de compte...">
            </div>
            <div class="form-group">
                <label><i class="fas fa-filter"></i> Type</label>
                <select name="type">
                    <option value="">Tous</option>
                    <?php foreach ($types_caisse as $key => $t): ?>
                        <option value="<?= $key ?>" <?= $type_filter === $key ? 'selected' : '' ?>><?= $t['label'] ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button type="submit" class="btn btn-search"><i class="fas fa-search"></i> Filtrer</button>
            <?php if ($search_term !== '' || $type_filter !== ''): ?>
                <a href="admin_caisses.php" class="btn btn-reset"><i class="fas fa-times"></i> Réinitialiser</a>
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

    <!-- ===== TABLEAU DES CAISSES ===== -->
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
                            <th>Type</th>
                            <th>N° Compte</th>
                            <th>Solde initial</th>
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
                                    <span class="badge-type badge-<?= $c['type'] ?>">
                                        <i class="fas <?= $types_caisse[$c['type']]['icon'] ?>"></i>
                                        <?= $types_caisse[$c['type']]['label'] ?>
                                    </span>
                                </td>
                                <td><?= htmlspecialchars($c['numero_compte'] ?? '-') ?></td>
                                <td><?= number_format((float)$c['solde_initial'], 0, ',', ' ') ?></td>
                                <td class="solde-cell"><?= number_format((float)$c['solde_actuel'], 0, ',', ' ') ?></td>
                                <td>
                                    <span class="badge-statut <?= $c['actif'] ? 'actif' : 'inactif' ?>">
                                        <?= $c['actif'] ? '✅ Actif' : '❌ Inactif' ?>
                                    </span>
                                </td>
                                <td>
                                    <div class="actions-cell">
                                        <a href="admin_caisses.php?action=edit&id=<?= $c['id_caisse'] ?>" class="btn-edit" title="Modifier"><i class="fas fa-edit"></i></a>
                                        <a href="admin_caisses.php?action=toggle&id=<?= $c['id_caisse'] ?>" class="btn-toggle" title="<?= $c['actif'] ? 'Désactiver' : 'Activer' ?>" onclick="return confirm('Changer le statut de cette caisse ?');"><i class="fas fa-power-off"></i></a>
                                        <a href="admin_caisses.php?action=delete&id=<?= $c['id_caisse'] ?>" class="btn-delete" title="Supprimer" onclick="return confirm('Supprimer définitivement cette caisse ?');"><i class="fas fa-trash-alt"></i></a>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </div>

    <!-- ============================================================ -->
    <!-- ===== SECTION : HISTORIQUE DES PAIEMENTS ===== -->
    <!-- ============================================================ -->
    <div style="margin-top:40px;">
        <div class="actions-bar">
            <h2><i class="fas fa-history"></i> Derniers paiements enregistrés</h2>
            <div style="display:flex;gap:10px;align-items:center;">
                <form method="GET" style="display:flex;gap:8px;align-items:center;">
                    <select name="filter_caisse" onchange="this.form.submit()" style="padding:6px 12px;border-radius:8px;border:2px solid var(--surface);background:white;">
                        <option value="0">Toutes les caisses</option>
                        <?php foreach ($caisses as $c): ?>
                            <option value="<?= $c['id_caisse'] ?>" <?= ($filter_caisse_id == $c['id_caisse']) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($c['nom']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($filter_caisse_id > 0): ?>
                        <a href="admin_caisses.php" class="btn btn-reset" style="padding:6px 12px;"><i class="fas fa-times"></i></a>
                    <?php endif; ?>
                </form>
            </div>
        </div>

        <!-- Statistiques paiements -->
        <div class="stats-row" style="grid-template-columns: repeat(2,1fr);">
            <div class="stat-card">
                <div class="icon" style="background:#3B82F6;"><i class="fas fa-receipt"></i></div>
                <div>
                    <div class="value"><?= $total_paiements ?></div>
                    <div class="label">Nombre de paiements (derniers 50)</div>
                </div>
            </div>
            <div class="stat-card">
                <div class="icon" style="background:#10B981;"><i class="fas fa-coins"></i></div>
                <div>
                    <div class="value"><?= number_format($montant_total, 0, ',', ' ') ?></div>
                    <div class="label">Montant total encaissé</div>
                </div>
            </div>
        </div>

        <!-- Tableau des paiements -->
        <div class="table-container">
            <div class="table-wrapper">
                <?php if (empty($paiements)): ?>
                    <div class="empty-state">
                        <i class="fas fa-receipt"></i>
                        <h3>Aucun paiement trouvé</h3>
                        <p>Les paiements apparaîtront ici dès qu'ils seront enregistrés.</p>
                    </div>
                <?php else: ?>
                    <table>
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Élève</th>
                                <th>Nature du paiement</th>
                                <th>Montant</th>
                                <th>Caisse</th>
                                <th>Type</th>
                                <th>Statut</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($paiements as $p): ?>
                                <tr>
                                    <td><?= date('d/m/Y H:i', strtotime($p['date_paiement'])) ?></td>
                                    <td><?= htmlspecialchars($p['eleve_nom'] ?? 'Inconnu') ?></td>
                                    <td>
                                        <div class="nature-paiement">
                                            <?php
                                            // ✅ Nature principale : libellé du type de frais
                                            $nature_libelle = $p['type_frais_libelle'] ?? null;

                                            if (!empty($nature_libelle)) {
                                                echo '<span class="nature-libelle"><i class="fas fa-tag"></i> '
                                                     . htmlspecialchars($nature_libelle)
                                                     . '</span>';
                                            } elseif (!empty($p['motif_paiement'])) {
                                                echo '<span class="nature-libelle"><i class="fas fa-file-alt"></i> '
                                                     . htmlspecialchars($p['motif_paiement'])
                                                     . '</span>';
                                            } else {
                                                echo '<span class="nature-vide">— Non spécifié —</span>';
                                            }

                                            // ✅ Mois concerné (si présent)
                                            if (!empty($p['mois_paiement'])) {
                                                $mois_num = (int)$p['mois_paiement'];
                                                $mois_label = $mois_noms[$mois_num] ?? ('Mois ' . $mois_num);
                                                echo '<span class="nature-mois"><i class="fas fa-calendar"></i> '
                                                     . htmlspecialchars($mois_label)
                                                     . '</span>';
                                            }

                                            // ✅ Motif en complément (si présent et différent)
                                            if (!empty($p['motif_paiement']) && !empty($nature_libelle)) {
                                                echo '<span class="nature-motif">Motif : '
                                                     . htmlspecialchars($p['motif_paiement'])
                                                     . '</span>';
                                            }
                                            ?>
                                        </div>
                                    </td>
                                    <td class="solde-cell"><?= number_format((float)$p['montant_paye'], 0, ',', ' ') ?></td>
                                    <td><?= htmlspecialchars($p['caisse_nom'] ?? 'Non définie') ?></td>
                                    <td>
                                        <span class="badge-type badge-<?= $p['caisse_type'] ?>">
                                            <i class="fas <?= $types_caisse[$p['caisse_type']]['icon'] ?? 'fa-wallet' ?>"></i>
                                            <?= $types_caisse[$p['caisse_type']]['label'] ?? $p['caisse_type'] ?>
                                        </span>
                                    </td>
                                    <td>
                                        <span class="badge-statut <?= $p['statut'] === 'VALIDÉ' ? 'actif' : 'inactif' ?>">
                                            <?= $p['statut'] ?? 'EN ATTENTE' ?>
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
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

        <form method="POST" action="admin_caisses.php">
            <input type="hidden" name="edit_id" value="<?= $edit_caisse['id_caisse'] ?? 0 ?>">

            <div class="form-grid">
                <div class="form-group full-width">
                    <label><i class="fas fa-cash-register"></i> Nom de la caisse <span class="required">*</span></label>
                    <input type="text" name="nom" required value="<?= htmlspecialchars($edit_caisse['nom'] ?? '') ?>" placeholder="Ex: Caisse principale, Compte BICICI...">
                </div>

                <div class="form-group">
                    <label><i class="fas fa-tag"></i> Type</label>
                    <select name="type">
                        <?php foreach ($types_caisse as $key => $t): ?>
                            <option value="<?= $key ?>" <?= ($edit_caisse['type'] ?? 'ESPECES') === $key ? 'selected' : '' ?>><?= $t['label'] ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label><i class="fas fa-hashtag"></i> N° de compte</label>
                    <input type="text" name="numero_compte" value="<?= htmlspecialchars($edit_caisse['numero_compte'] ?? '') ?>" placeholder="Ex: 0123456789">
                </div>

                <div class="form-group">
                    <label><i class="fas fa-coins"></i> Solde initial</label>
                    <input type="number" step="0.01" name="solde_initial" value="<?= htmlspecialchars($edit_caisse['solde_initial'] ?? '0.00') ?>">
                </div>

                <div class="form-group">
                    <label><i class="fas fa-wallet"></i> Solde actuel</label>
                    <input type="number" step="0.01" name="solde_actuel" value="<?= htmlspecialchars($edit_caisse['solde_actuel'] ?? '') ?>" placeholder="Laisser vide = solde initial">
                </div>

                <div class="form-group full-width checkbox-group">
                    <input type="checkbox" name="actif" id="actif" value="1" <?= ($edit_caisse['actif'] ?? 1) ? 'checked' : '' ?>>
                    <label for="actif">Caisse active (disponible pour les paiements)</label>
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
                    window.location.href = 'admin_caisses.php';
                }
            });
        }

        window.addEventListener('click', function(e) {
            if (e.target === modal) {
                modal.classList.remove('active');
                if (window.location.search.includes('action=edit')) {
                    window.location.href = 'admin_caisses.php';
                }
            }
        });

        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                modal.classList.remove('active');
                if (window.location.search.includes('action=edit')) {
                    window.location.href = 'admin_caisses.php';
                }
            }
        });
    });
</script>

</body>
</html>