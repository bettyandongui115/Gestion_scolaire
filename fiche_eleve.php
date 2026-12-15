<?php
// fiche_eleve.php - Fiche détaillée d'un élève
// RÔLES AUTORISÉS : DAF, GESTIONNAIRE, COMPTABLE, ADMIN

session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';
require_once 'get_dashboard_url.php';

// =========================================================
// FONCTIONS
// =========================================================
if (!function_exists('nomMois')) {
    function nomMois(int $num): string {
        $mois = [
            1 => 'Janvier', 2 => 'Février', 3 => 'Mars', 4 => 'Avril',
            5 => 'Mai', 6 => 'Juin', 7 => 'Juillet', 8 => 'Août',
            9 => 'Septembre', 10 => 'Octobre', 11 => 'Novembre', 12 => 'Décembre'
        ];
        return $mois[$num] ?? '';
    }
}

// =========================================================
// CONFIGURATION UTILISATEUR
// =========================================================
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$user_id = (int)($_SESSION['user_id'] ?? 0);
$user = null;
$role_nom = 'UTILISATEUR';

if ($type_utilisateur === 'enseignant') {
    $stmt = $pdo->prepare("SELECT e.*, COALESCE(r.nom_role, 'ENSEIGNANT') AS nom_role FROM enseignants e LEFT JOIN roles r ON e.id_role = r.id_role WHERE e.id_enseignant = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user || (int)($user['actif'] ?? 0) !== 1) { header('Location: logout.php'); exit; }
    $role_nom = $user['nom_role'] ?? 'ENSEIGNANT';
} elseif ($type_utilisateur === 'personnel') {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user || (int)($user['actif'] ?? 0) !== 1) { header('Location: logout.php'); exit; }
    $role_nom = $_SESSION['role_nom'] ?? 'PERSONNEL';
} elseif ($type_utilisateur === 'parent') {
    $stmt = $pdo->prepare("SELECT * FROM parents_tuteurs WHERE id_parent = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) { header('Location: logout.php'); exit; }
    $role_nom = 'PARENT';
} else {
    $stmt = $pdo->prepare("SELECT u.*, r.nom_role FROM utilisateurs u LEFT JOIN roles r ON u.id_role = r.id_role WHERE u.id_utilisateur = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user || (int)($user['actif'] ?? 0) !== 1) { header('Location: logout.php'); exit; }
    $role_nom = $user['nom_role'] ?? 'UTILISATEUR';
}

$dashboard_url = getDashboardUrl($role_nom, $type_utilisateur);
$isGestionnaire = ($role_nom === 'GESTIONNAIRE');

// ===== CLÉ PRIMAIRE ELEVES =====
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM eleves LIKE 'id_eleve'");
    $primary_key = $stmt->rowCount() > 0 ? 'id_eleve' : 'id';
} catch (PDOException $e) { $primary_key = 'id'; }

// =========================================================
// RÉCUPÉRATION DE L'ÉLÈVE
// =========================================================
$eleve_id = (int)($_GET['id'] ?? 0);
if ($eleve_id <= 0) {
    header('Location: admin_liste_eleves.php');
    exit;
}

$stmt = $pdo->prepare("
    SELECT e.*, 
           c.libelle AS classe_libelle, c.id_classe, c.id_niveau,
           n.libelle AS niveau_libelle, n.id_niveau
    FROM eleves e
    LEFT JOIN classes c ON e.id_classe = c.id_classe
    LEFT JOIN niveaux n ON c.id_niveau = n.id_niveau
    WHERE e.$primary_key = ?
");
$stmt->execute([$eleve_id]);
$eleve = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$eleve) {
    header('Location: admin_liste_eleves.php');
    exit;
}

// =========================================================
// FRAIS APPLICABLES À L'ÉLÈVE
// =========================================================
$id_classe = (int)($eleve['id_classe'] ?? 0);
$id_niveau = (int)($eleve['id_niveau'] ?? 0);

$types_frais_applicables = [];
try {
    if ($id_classe > 0) {
        $stmt = $pdo->prepare("SELECT * FROM types_frais WHERE id_classe = ? ORDER BY libelle");
        $stmt->execute([$id_classe]);
        $types_frais_applicables = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    if (empty($types_frais_applicables) && $id_niveau > 0) {
        $stmt = $pdo->prepare("SELECT * FROM types_frais WHERE id_niveau = ? AND (id_classe IS NULL OR id_classe = 0) ORDER BY libelle");
        $stmt->execute([$id_niveau]);
        $types_frais_applicables = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    if (empty($types_frais_applicables)) {
        $stmt = $pdo->query("SELECT * FROM types_frais WHERE (id_classe IS NULL OR id_classe = 0) AND (id_niveau IS NULL OR id_niveau = 0) ORDER BY libelle");
        $types_frais_applicables = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (PDOException $e) { $types_frais_applicables = []; }

$total_frais_annuel = 0;
foreach ($types_frais_applicables as $tf) {
    $total_frais_annuel += (float)$tf['montant'];
}

// =========================================================
// HISTORIQUE DES PAIEMENTS
// =========================================================
$paiements = [];
try {
    $stmt = $pdo->prepare("
        SELECT p.*, 
               tf.libelle AS type_frais_libelle,
               c.nom AS caisse_nom,
               COALESCE(
                   NULLIF(TRIM(CONCAT(COALESCE(u.prenom,''), ' ', COALESCE(u.nom,''))), ''),
                   NULLIF(TRIM(CONCAT(COALESCE(pa.prenom,''), ' ', COALESCE(pa.nom,''))), '')
               ) AS recu_par_nom
        FROM paiements p
        LEFT JOIN types_frais tf ON tf.id_type_frais = p.id_type_frais
        LEFT JOIN caisses c ON c.id_caisse = p.id_caisse
        LEFT JOIN utilisateurs u ON u.id_utilisateur = p.recu_par
        LEFT JOIN personnel_administratif pa ON pa.id_personnel = p.recu_par
        WHERE p.id_eleve = ?
        ORDER BY p.date_paiement DESC, p.id_paiement DESC
    ");
    $stmt->execute([$eleve_id]);
    $paiements = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) { $paiements = []; }

// ===== TOTAUX =====
$total_paye = 0;
$total_remise = 0;
foreach ($paiements as $p) {
    if (($p['statut'] ?? '') === 'valide') {
        $total_paye   += (float)($p['montant_paye'] ?? 0);
        $total_remise += (float)($p['remise'] ?? 0);
    }
}
$reste_a_payer = max(0, $total_frais_annuel - $total_paye);
$pourcentage_paye = $total_frais_annuel > 0 ? min(100, round(($total_paye / $total_frais_annuel) * 100)) : 0;

// ===== FRÈRES / SŒURS =====
$freres_soeurs = [];
if (!empty($eleve['famille'])) {
    try {
        $stmt = $pdo->prepare("
            SELECT e.$primary_key AS id, e.nom, e.prenom, e.matricule,
                   c.libelle AS classe_libelle
            FROM eleves e
            LEFT JOIN classes c ON c.id_classe = e.id_classe
            WHERE e.famille = ? AND e.statut = 'ACTIF' AND e.$primary_key != ?
            ORDER BY e.nom, e.prenom
        ");
        $stmt->execute([$eleve['famille'], $eleve_id]);
        $freres_soeurs = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {}
}

// ===== STATUT =====
$statut_eleve = strtoupper((string)($eleve['statut'] ?? 'ACTIF'));
$classe_statut = $statut_eleve === 'ACTIF' ? 'actif' : 'inactif';

// ===== DATE NAISSANCE / ÂGE =====
$date_naissance = $eleve['date_naissance'] ?? $eleve['date_naiss'] ?? $eleve['naissance'] ?? null;
$age = '';
if (!empty($date_naissance)) {
    try {
        $dn = new DateTime($date_naissance);
        $now = new DateTime();
        $age = $now->diff($dn)->y;
    } catch (Exception $e) { $age = ''; }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Fiche élève — <?= htmlspecialchars(($eleve['nom'] ?? '') . ' ' . ($eleve['prenom'] ?? '')) ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --primary: #0F172A; --secondary: #3B82F6; --gold: #FBBF24;
            --success: #22C55E; --danger: #EF4444; --warning: #F59E0B;
            --surface: #F8FAFC; --white: #FFFFFF; --text: #0F172A;
            --text-light: #64748B; --border: #E2E8F0;
            --shadow: 0 4px 20px rgba(15,23,42,0.08);
            --radius: 12px; --radius-sm: 8px;
        }
        * { margin:0; padding:0; box-sizing:border-box; font-family:'Inter',sans-serif; }
        body { display:flex; background:#F1F5F9; color:var(--text); min-height:100vh; }

        /* ===== SIDEBAR (identique à admin_paiements.php) ===== */
        .sidebar { width:260px; background:var(--primary); color:var(--white); padding:0; position:fixed; height:100vh; display:flex; flex-direction:column; justify-content:space-between; box-shadow:4px 0 20px rgba(0,0,0,0.25); z-index:1000; overflow-y:auto; }
        .sidebar .brand { padding:28px 24px 20px; border-bottom:1px solid rgba(255,255,255,0.06); display:flex; align-items:center; gap:14px; font-size:20px; font-weight:700; }
        .sidebar .brand img { height:44px; width:44px; border-radius:50%; object-fit:cover; border:2px solid var(--gold); }
        .sidebar ul { list-style:none; padding:16px 12px; flex:1; }
        .sidebar ul li a { display:flex; align-items:center; gap:14px; padding:12px 16px; color:#94A3B8; text-decoration:none; border-radius:var(--radius-sm); font-size:14px; font-weight:500; transition:all 0.3s; }
        .sidebar ul li a:hover, .sidebar ul li a.active { background:rgba(96,165,250,0.1); color:var(--gold); border-left:3px solid var(--gold); }
        .logout-btn { margin:20px; padding:10px; background:rgba(239,68,68,0.15); color:var(--white); text-align:center; text-decoration:none; border-radius:8px; display:flex; align-items:center; justify-content:center; gap:8px; border:1px solid rgba(239,68,68,0.3); }
        .logout-btn:hover { background:var(--danger); }

        /* ===== MAIN ===== */
        .main { margin-left:260px; flex:1; padding:25px 30px; }
        .topbar { display:flex; justify-content:space-between; align-items:center; margin-bottom:25px; background:var(--white); padding:15px 25px; border-radius:var(--radius); box-shadow:var(--shadow); gap:15px; flex-wrap:wrap; }
        .topbar h1 { font-size:22px; display:flex; align-items:center; gap:10px; }

        .btn { padding:10px 20px; border:none; border-radius:8px; font-weight:600; cursor:pointer; display:inline-flex; align-items:center; gap:8px; background:var(--secondary); color:white; text-decoration:none; font-size:14px; }
        .btn:hover { opacity:0.9; }
        .btn-print { background: linear-gradient(135deg, #22C55E, #16A34A); }
        .btn-back  { background: #64748B; }

        /* ===== PROFIL HEADER ===== */
        .profile-header {
            background: linear-gradient(135deg, #1E3A8A, #3B82F6);
            color: white; border-radius: var(--radius);
            padding: 30px; margin-bottom: 25px;
            display: flex; align-items: center; gap: 25px;
            box-shadow: 0 10px 30px rgba(30,58,138,0.25);
            position: relative; overflow: hidden;
        }
        .profile-header::before {
            content: ''; position: absolute; top: -50%; right: -10%;
            width: 400px; height: 400px; border-radius: 50%;
            background: rgba(255,255,255,0.05); pointer-events: none;
        }
        .profile-avatar {
            width: 110px; height: 110px; border-radius: 50%;
            background: linear-gradient(135deg, var(--gold), #F59E0B);
            color: #0F172A; display: flex; align-items: center; justify-content: center;
            font-size: 42px; font-weight: 800;
            border: 4px solid rgba(255,255,255,0.3); flex-shrink: 0;
            z-index: 1; box-shadow: 0 8px 20px rgba(0,0,0,0.2);
        }
        .profile-info { flex: 1; z-index: 1; }
        .profile-info h1 { font-size: 28px; font-weight: 800; letter-spacing: 0.5px; margin-bottom: 8px; }
        .profile-info .subtitle { font-size: 14px; opacity: 0.9; display: flex; flex-wrap: wrap; gap: 15px; margin-top: 8px; }
        .profile-info .subtitle span { display: inline-flex; align-items: center; gap: 6px; }
        .profile-badge {
            display: inline-block; padding: 5px 14px; border-radius: 20px;
            font-size: 11px; font-weight: 700; text-transform: uppercase;
            letter-spacing: 0.5px; margin-top: 10px;
        }
        .profile-badge.actif { background: #D1FAE5; color: #065F46; }
        .profile-badge.inactif { background: #FEE2E2; color: #991B1B; }

        /* ===== STATS CARDS ===== */
        .stats-grid {
            display: grid; grid-template-columns: repeat(4, 1fr);
            gap: 15px; margin-bottom: 25px;
        }
        .stat-card {
            background: white; border-radius: var(--radius);
            padding: 20px; box-shadow: var(--shadow);
            display: flex; align-items: center; gap: 15px;
            transition: transform 0.2s;
        }
        .stat-card:hover { transform: translateY(-3px); }
        .stat-card .icon {
            width: 50px; height: 50px; border-radius: 12px;
            display: flex; align-items: center; justify-content: center;
            font-size: 20px; color: white; flex-shrink: 0;
        }
        .stat-card .value { font-size: 22px; font-weight: 800; line-height: 1.1; }
        .stat-card .label { font-size: 12px; color: var(--text-light); margin-top: 3px; font-weight: 500; }

        /* ===== GRILLE PRINCIPALE ===== */
        .grid-2 {
            display: grid; grid-template-columns: 1fr 1fr; gap: 20px;
            margin-bottom: 25px;
        }
        .card {
            background: white; border-radius: var(--radius);
            box-shadow: var(--shadow); overflow: hidden;
        }
        .card-header {
            background: #F8FAFC; padding: 16px 22px;
            border-bottom: 2px solid var(--border);
            display: flex; justify-content: space-between; align-items: center;
        }
        .card-header h3 {
            font-size: 15px; font-weight: 700;
            display: flex; align-items: center; gap: 10px;
            color: var(--text);
        }
        .card-header h3 i { color: var(--secondary); }
        .card-body { padding: 22px; }

        .info-row {
            display: flex; justify-content: space-between;
            padding: 10px 0; border-bottom: 1px dashed var(--border);
            font-size: 14px;
        }
        .info-row:last-child { border-bottom: none; }
        .info-row .label { color: var(--text-light); font-weight: 500; }
        .info-row .value { font-weight: 600; color: var(--text); text-align: right; }

        /* ===== PROGRESSION ===== */
        .progress-bar-container {
            background: #F1F5F9; border-radius: 20px; height: 14px;
            overflow: hidden; margin: 12px 0; position: relative;
        }
        .progress-bar-fill {
            height: 100%; border-radius: 20px;
            background: linear-gradient(90deg, #22C55E, #16A34A);
            transition: width 0.8s ease; display: flex;
            align-items: center; justify-content: flex-end;
            padding-right: 8px; color: white; font-size: 10px; font-weight: 700;
        }
        .progress-label {
            display: flex; justify-content: space-between;
            font-size: 12px; color: var(--text-light); margin-top: 5px;
        }

        /* ===== TABLE PAIEMENTS ===== */
        .table-container { background: white; border-radius: var(--radius); box-shadow: var(--shadow); overflow: hidden; overflow-x: auto; margin-bottom: 25px; }
        table { width: 100%; border-collapse: collapse; }
        th { background: var(--primary); color: white; padding: 12px 15px; text-align: left; font-size: 12px; text-transform: uppercase; letter-spacing: 0.3px; white-space: nowrap; }
        td { padding: 12px 15px; border-bottom: 1px solid var(--border); font-size: 13px; white-space: nowrap; }
        tr:hover td { background: #F8FAFC; }

        .badge-statut { display:inline-block; padding:3px 10px; border-radius:12px; font-size:11px; font-weight:700; text-transform:uppercase; }
        .badge-statut.valide { background:#D1FAE5; color:#065F46; }
        .badge-statut.annule { background:#FEE2E2; color:#991B1B; }
        .badge-statut.partiel { background:#FEF3C7; color:#92400E; }
        .badge-statut.impaye { background:#FEE2E2; color:#991B1B; }

        .badge-mois {
            display: inline-flex; align-items: center; gap: 5px;
            padding: 3px 10px; border-radius: 20px;
            font-size: 11px; font-weight: 700;
            background: linear-gradient(135deg, #E0E7FF, #C7D2FE);
            color: #3730A3; border: 1px solid #A5B4FC;
            text-transform: uppercase;
        }

        .badge-frais {
            display: inline-block; padding: 3px 10px; border-radius: 12px;
            font-size: 11px; font-weight: 700;
            background: #FEF3C7; color: #92400E;
        }

        .no-data {
            text-align: center; padding: 40px 20px;
            color: var(--text-light); font-size: 14px;
        }
        .no-data i { font-size: 40px; display: block; margin-bottom: 15px; opacity: 0.4; }

        /* ===== FRÈRES / SŒURS ===== */
        .fratrie-item {
            display: flex; align-items: center; gap: 12px;
            padding: 12px; border-radius: 8px;
            background: #F8FAFC; margin-bottom: 8px;
            text-decoration: none; color: var(--text);
            transition: all 0.2s; border: 1px solid transparent;
        }
        .fratrie-item:hover { background: #EFF6FF; border-color: var(--secondary); }
        .fratrie-item .avatar {
            width: 40px; height: 40px; border-radius: 50%;
            background: linear-gradient(135deg, #3B82F6, #2563EB);
            color: white; display: flex; align-items: center; justify-content: center;
            font-size: 14px; font-weight: 700; flex-shrink: 0;
        }
        .fratrie-item .info { flex: 1; }
        .fratrie-item .info .name { font-weight: 700; font-size: 13px; }
        .fratrie-item .info .meta { font-size: 11px; color: var(--text-light); margin-top: 2px; }
        .fratrie-item .arrow { color: var(--text-light); font-size: 14px; }

        /* ===== PRINT ===== */
        @media print {
            body { background: white; }
            .sidebar, .btn-print, .btn-back, .no-print { display: none !important; }
            .main { margin-left: 0; padding: 0; }
            .topbar { box-shadow: none; border-bottom: 2px solid #111; border-radius: 0; }
            .profile-header { background: #1E3A8A !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            .stat-card, .card, .table-container { box-shadow: none; border: 1px solid #E2E8F0; }
            .grid-2 { grid-template-columns: 1fr 1fr; }
            @page { size: A4; margin: 10mm; }
        }

        /* ===== RESPONSIVE ===== */
        @media (max-width: 1100px) {
            .stats-grid { grid-template-columns: repeat(2, 1fr); }
            .grid-2 { grid-template-columns: 1fr; }
        }
        @media (max-width: 768px) {
            .sidebar { width: 0; overflow: hidden; }
            .main { margin-left: 0; padding: 15px; }
            .stats-grid { grid-template-columns: 1fr; }
            .profile-header { flex-direction: column; text-align: center; }
            .profile-info .subtitle { justify-content: center; }
        }
    </style>
</head>
<body>

<aside class="sidebar">
    <div>
        <div class="brand"><img src="de.jpg" alt="Logo"> CSHA</div>
        <ul>
            <li><a href="<?= htmlspecialchars((string)$dashboard_url) ?>"><i class="fas fa-home"></i> Tableau de bord</a></li>
            <li><a href="admin_inscriptions.php"><i class="fas fa-clipboard-list"></i> Inscriptions</a></li>
            <li><a href="admin_liste_eleves.php" class="active"><i class="fas fa-users"></i> Élèves</a></li>
            <li><a href="admin_paiements.php"><i class="fas fa-money-bill-wave"></i> Paiements</a></li>
        </ul>
    </div>
    <a href="logout.php" class="logout-btn"><i class="fas fa-sign-out-alt"></i> Déconnexion</a>
</aside>

<main class="main">

    <!-- ===== TOPBAR ===== -->
    <div class="topbar">
        <h1><i class="fas fa-user-graduate"></i> Fiche élève</h1>
        <div style="display:flex; gap:10px;">
            <a href="admin_liste_eleves.php" class="btn btn-back"><i class="fas fa-arrow-left"></i> Retour</a>
            <button class="btn btn-print" onclick="window.print()"><i class="fas fa-print"></i> Imprimer la fiche</button>
        </div>
    </div>

    <!-- ===== PROFIL HEADER ===== -->
    <div class="profile-header">
        <div class="profile-avatar">
            <?= htmlspecialchars(strtoupper(substr($eleve['prenom'] ?? '', 0, 1) . substr($eleve['nom'] ?? '', 0, 1))) ?>
        </div>
        <div class="profile-info">
            <h1><?= htmlspecialchars(trim(($eleve['nom'] ?? '') . ' ' . ($eleve['prenom'] ?? ''))) ?></h1>
            <div class="subtitle">
                <span><i class="fas fa-id-card"></i> <?= htmlspecialchars((string)($eleve['matricule'] ?? '-')) ?></span>
                <span><i class="fas fa-school"></i> <?= htmlspecialchars((string)($eleve['niveau_libelle'] ?? '-')) ?></span>
                <span><i class="fas fa-door-open"></i> <?= htmlspecialchars((string)($eleve['classe_libelle'] ?? 'Non attribuée')) ?></span>
                <?php if (!empty($age)): ?>
                <span><i class="fas fa-birthday-cake"></i> <?= (int)$age ?> ans</span>
                <?php endif; ?>
            </div>
            <span class="profile-badge <?= $classe_statut ?>">
                <i class="fas fa-circle" style="font-size:8px;"></i> <?= htmlspecialchars($statut_eleve) ?>
            </span>
        </div>
    </div>

    <!-- ===== STATS ===== -->
    <div class="stats-grid">
        <div class="stat-card">
            <div class="icon" style="background:linear-gradient(135deg,#3B82F6,#2563EB);"><i class="fas fa-coins"></i></div>
            <div>
                <div class="value"><?= number_format($total_frais_annuel, 0, ',', ' ') ?> F</div>
                <div class="label">Frais annuels</div>
            </div>
        </div>
        <div class="stat-card">
            <div class="icon" style="background:linear-gradient(135deg,#22C55E,#16A34A);"><i class="fas fa-hand-holding-usd"></i></div>
            <div>
                <div class="value" style="color:#065F46;"><?= number_format($total_paye, 0, ',', ' ') ?> F</div>
                <div class="label">Total payé</div>
            </div>
        </div>
        <div class="stat-card">
            <div class="icon" style="background:linear-gradient(135deg,#F59E0B,#D97706);"><i class="fas fa-hourglass-half"></i></div>
            <div>
                <div class="value" style="color:#92400E;"><?= number_format($reste_a_payer, 0, ',', ' ') ?> F</div>
                <div class="label">Reste à payer</div>
            </div>
        </div>
        <div class="stat-card">
            <div class="icon" style="background:linear-gradient(135deg,#8B5CF6,#6D28D9);"><i class="fas fa-receipt"></i></div>
            <div>
                <div class="value"><?= count($paiements) ?></div>
                <div class="label">Paiements enregistrés</div>
            </div>
        </div>
    </div>

    <!-- ===== INFOS + PROGRESSION ===== -->
    <div class="grid-2">
        <div class="card">
            <div class="card-header">
                <h3><i class="fas fa-user-circle"></i> Informations personnelles</h3>
            </div>
            <div class="card-body">
                <div class="info-row">
                    <span class="label">Nom complet</span>
                    <span class="value"><?= htmlspecialchars(trim(($eleve['nom'] ?? '') . ' ' . ($eleve['prenom'] ?? ''))) ?></span>
                </div>
                <div class="info-row">
                    <span class="label">Matricule</span>
                    <span class="value"><?= htmlspecialchars((string)($eleve['matricule'] ?? '-')) ?></span>
                </div>
                <?php if (!empty($date_naissance)): ?>
                <div class="info-row">
                    <span class="label">Date de naissance</span>
                    <span class="value">
                        <?= htmlspecialchars(date('d/m/Y', strtotime($date_naissance))) ?>
                        <?= !empty($age) ? ' (' . (int)$age . ' ans)' : '' ?>
                    </span>
                </div>
                <?php endif; ?>
                <div class="info-row">
                    <span class="label">Niveau</span>
                    <span class="value"><?= htmlspecialchars((string)($eleve['niveau_libelle'] ?? '-')) ?></span>
                </div>
                <div class="info-row">
                    <span class="label">Classe</span>
                    <span class="value"><?= htmlspecialchars((string)($eleve['classe_libelle'] ?? 'Non attribuée')) ?></span>
                </div>
                <?php if (!empty($eleve['famille'])): ?>
                <div class="info-row">
                    <span class="label">Famille</span>
                    <span class="value"><?= htmlspecialchars((string)$eleve['famille']) ?></span>
                </div>
                <?php endif; ?>
                <?php if (!empty($eleve['sexe']) || !empty($eleve['genre'])): ?>
                <div class="info-row">
                    <span class="label">Sexe</span>
                    <span class="value"><?= htmlspecialchars((string)($eleve['sexe'] ?? $eleve['genre'] ?? '-')) ?></span>
                </div>
                <?php endif; ?>
                <?php if (!empty($eleve['telephone']) || !empty($eleve['tel'])): ?>
                <div class="info-row">
                    <span class="label">Téléphone</span>
                    <span class="value"><?= htmlspecialchars((string)($eleve['telephone'] ?? $eleve['tel'] ?? '-')) ?></span>
                </div>
                <?php endif; ?>
                <?php if (!empty($eleve['adresse'])): ?>
                <div class="info-row">
                    <span class="label">Adresse</span>
                    <span class="value"><?= htmlspecialchars((string)$eleve['adresse']) ?></span>
                </div>
                <?php endif; ?>
                <?php if (!empty($eleve['date_inscription'])): ?>
                <div class="info-row">
                    <span class="label">Inscrit le</span>
                    <span class="value"><?= htmlspecialchars(date('d/m/Y', strtotime($eleve['date_inscription']))) ?></span>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="card">
            <div class="card-header">
                <h3><i class="fas fa-chart-line"></i> Progression du paiement</h3>
            </div>
            <div class="card-body">
                <div style="text-align:center; margin-bottom: 20px;">
                    <div style="font-size: 42px; font-weight: 800; color: <?= $pourcentage_paye >= 100 ? '#22C55E' : ($pourcentage_paye >= 50 ? '#F59E0B' : '#EF4444') ?>;">
                        <?= $pourcentage_paye ?>%
                    </div>
                    <div style="color: var(--text-light); font-size: 13px; margin-top: 4px;">de la scolarité réglée</div>
                </div>
                <div class="progress-bar-container">
                    <div class="progress-bar-fill" style="width: <?= $pourcentage_paye ?>%;"></div>
                </div>
                <div class="progress-label">
                    <span><?= number_format($total_paye, 0, ',', ' ') ?> F</span>
                    <span><?= number_format($total_frais_annuel, 0, ',', ' ') ?> F</span>
                </div>

                <?php if ($total_remise > 0): ?>
                <div style="margin-top: 20px; padding: 12px; background: #FEF3C7; border-radius: 8px; border-left: 4px solid var(--gold);">
                    <div style="font-size: 12px; color: #92400E; font-weight: 600;">
                        <i class="fas fa-gift"></i> Remise totale accordée :
                        <strong><?= number_format($total_remise, 0, ',', ' ') ?> FCFA</strong>
                    </div>
                </div>
                <?php endif; ?>

                <?php if ($total_frais_annuel > 0 && $pourcentage_paye >= 100): ?>
                <div style="margin-top: 20px; padding: 12px; background: #D1FAE5; border-radius: 8px; border-left: 4px solid var(--success);">
                    <div style="font-size: 13px; color: #065F46; font-weight: 700;">
                        <i class="fas fa-check-circle"></i> Scolarité entièrement réglée. Félicitations !
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- ===== FRÈRES / SŒURS ===== -->
    <?php if (!empty($freres_soeurs)): ?>
    <div class="card" style="margin-bottom: 25px;">
        <div class="card-header">
            <h3><i class="fas fa-users"></i> Frères et sœurs (famille : <?= htmlspecialchars((string)$eleve['famille']) ?>)</h3>
            <span style="font-size:12px; color: var(--text-light);"><?= count($freres_soeurs) ?> autre(s)</span>
        </div>
        <div class="card-body">
            <?php foreach ($freres_soeurs as $fs): 
                $init = strtoupper(substr($fs['prenom'] ?? '', 0, 1) . substr($fs['nom'] ?? '', 0, 1));
            ?>
                <a href="fiche_eleve.php?id=<?= (int)$fs['id'] ?>" class="fratrie-item">
                    <div class="avatar"><?= htmlspecialchars($init) ?></div>
                    <div class="info">
                        <div class="name"><?= htmlspecialchars(trim(($fs['nom'] ?? '') . ' ' . ($fs['prenom'] ?? ''))) ?></div>
                        <div class="meta">
                            <?= htmlspecialchars((string)($fs['matricule'] ?? '-')) ?> —
                            <?= htmlspecialchars((string)($fs['classe_libelle'] ?? 'Non attribuée')) ?>
                        </div>
                    </div>
                    <i class="fas fa-chevron-right arrow"></i>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- ===== TYPES DE FRAIS APPLICABLES ===== -->
    <?php if (!empty($types_frais_applicables) && !$isGestionnaire): ?>
    <div class="card" style="margin-bottom: 25px;">
        <div class="card-header">
            <h3><i class="fas fa-list-ul"></i> Frais applicables à cet élève</h3>
        </div>
        <div class="card-body">
            <?php foreach ($types_frais_applicables as $tf): ?>
                <div class="info-row">
                    <span class="label"><?= htmlspecialchars((string)$tf['libelle']) ?></span>
                    <span class="value"><?= number_format((float)$tf['montant'], 0, ',', ' ') ?> FCFA</span>
                </div>
            <?php endforeach; ?>
            <div class="info-row" style="border-top: 2px solid var(--primary); margin-top: 10px; padding-top: 15px;">
                <span class="label" style="font-weight: 700; color: var(--text); font-size: 15px;">TOTAL ANNUEL</span>
                <span class="value" style="color: var(--secondary); font-size: 18px; font-weight: 800;">
                    <?= number_format($total_frais_annuel, 0, ',', ' ') ?> FCFA
                </span>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- ===== HISTORIQUE DES PAIEMENTS ===== -->
    <div class="card" style="margin-bottom: 25px;">
        <div class="card-header">
            <h3><i class="fas fa-history"></i> Historique des paiements (<?= count($paiements) ?>)</h3>
        </div>
    </div>

    <div class="table-container">
        <?php if (empty($paiements)): ?>
            <div class="no-data">
                <i class="fas fa-receipt"></i>
                Aucun paiement enregistré pour cet élève pour le moment.
            </div>
        <?php else: ?>
            <table>
                <thead>
                    <tr>
                        <th>N° Reçu</th>
                        <th>Type de frais</th>
                        <th>Mois</th>
                        <th>Montant total</th>
                        <?php if (!$isGestionnaire): ?>
                        <th>Remise</th>
                        <?php endif; ?>
                        <th>Montant payé</th>
                        <th>Reste</th>
                        <th>Mode</th>
                        <th>Date</th>
                        <th>Caisse</th>
                        <th>Statut</th>
                        <th>Reçu par</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($paiements as $p): 
                        $mois_num = (int)($p['mois'] ?? 0);
                        $mois_label = $mois_num > 0 ? nomMois($mois_num) . ' ' . date('Y', strtotime($p['date_paiement'])) : '—';
                    ?>
                    <tr>
                        <td><strong><?= htmlspecialchars((string)($p['numero_recu'] ?? '-')) ?></strong></td>
                        <td>
                            <span class="badge-frais">
                                <?= htmlspecialchars((string)($p['type_frais_libelle'] ?? 'Frais scolaires')) ?>
                            </span>
                        </td>
                        <td>
                            <?php if ($mois_num > 0): ?>
                                <span class="badge-mois"><i class="fas fa-calendar-check"></i> <?= htmlspecialchars($mois_label) ?></span>
                            <?php else: ?>
                                <span style="color: var(--text-light); font-style: italic; font-size: 12px;">—</span>
                            <?php endif; ?>
                        </td>
                        <td><?= number_format((float)($p['montant_total'] ?? 0), 0, ',', ' ') ?> F</td>
                        <?php if (!$isGestionnaire): ?>
                        <td style="color: #92400E;"><?= number_format((float)($p['remise'] ?? 0), 0, ',', ' ') ?> F</td>
                        <?php endif; ?>
                        <td style="color: #065F46; font-weight: 700;"><?= number_format((float)($p['montant_paye'] ?? 0), 0, ',', ' ') ?> F</td>
                        <td style="color: <?= ((float)($p['reste'] ?? 0) > 0 ? '#991B1B' : '#065F46') ?>;">
                            <?= number_format((float)($p['reste'] ?? 0), 0, ',', ' ') ?> F
                        </td>
                        <td><?= htmlspecialchars((string)($p['mode_paiement'] ?? 'ESPECES')) ?></td>
                        <td><?= date('d/m/Y H:i', strtotime($p['date_paiement'])) ?></td>
                        <td><?= htmlspecialchars((string)($p['caisse_nom'] ?? '-')) ?></td>
                        <td>
                            <span class="badge-statut <?= htmlspecialchars((string)$p['statut']) ?>">
                                <?= htmlspecialchars(strtoupper((string)$p['statut'])) ?>
                            </span>
                        </td>
                        <td style="font-size: 12px;"><?= htmlspecialchars((string)($p['recu_par_nom'] ?? '—')) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
                <?php if (!$isGestionnaire): ?>
                <tfoot>
                    <tr style="background: #F8FAFC; font-weight: 800;">
                        <td colspan="4" style="text-align: right; padding: 15px; border-top: 2px solid var(--primary);">TOTAUX :</td>
                        <td style="padding: 15px; border-top: 2px solid var(--primary); color: #92400E;">
                            <?= number_format($total_remise, 0, ',', ' ') ?> F
                        </td>
                        <td style="padding: 15px; border-top: 2px solid var(--primary); color: #065F46;">
                            <?= number_format($total_paye, 0, ',', ' ') ?> F
                        </td>
                        <td style="padding: 15px; border-top: 2px solid var(--primary); color: #991B1B;">
                            <?= number_format($reste_a_payer, 0, ',', ' ') ?> F
                        </td>
                        <td colspan="5" style="border-top: 2px solid var(--primary);"></td>
                    </tr>
                </tfoot>
                <?php endif; ?>
            </table>
        <?php endif; ?>
    </div>

</main>

</body>
</html>