<?php
// previsions_financieres.php - Gestion des prévisions financières (avec indicateurs annuels)
session_start();

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

$role = $_SESSION['role_nom'] ?? '';
if(!in_array($role, ['ADMIN', 'DIRECTION', 'COMPTABLE'])) {
    header('Location: acces_refuse.php');
    exit;
}

// ===== GESTION DES ACTIONS =====
$message = '';
$message_type = '';

if(isset($_POST['action'])) {
    $action = $_POST['action'];
    $libelle = trim($_POST['libelle'] ?? '');
    $categorie = $_POST['categorie'] ?? '';
    $montant_prevu = (float) ($_POST['montant_prevu'] ?? 0);
    $montant_realise = (float) ($_POST['montant_realise'] ?? 0);
    $mois = (int) ($_POST['mois'] ?? date('m'));
    $annee = (int) ($_POST['annee'] ?? date('Y'));
    $id = (int) ($_POST['id_prevision'] ?? 0);

    if($libelle && $categorie && $montant_prevu >= 0 && $mois >= 1 && $mois <= 12 && $annee >= 2000) {
        try {
            if($action === 'ajouter') {
                $stmt = $pdo->prepare("
                    INSERT INTO previsions_financieres (libelle, categorie, montant_prevu, montant_realise, mois, annee)
                    VALUES (?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([$libelle, $categorie, $montant_prevu, $montant_realise, $mois, $annee]);
                $message = "Prévision ajoutée avec succès.";
                $message_type = "success";
            } elseif($action === 'modifier' && $id > 0) {
                $stmt = $pdo->prepare("
                    UPDATE previsions_financieres
                    SET libelle = ?, categorie = ?, montant_prevu = ?, montant_realise = ?, mois = ?, annee = ?
                    WHERE id_prevision = ?
                ");
                $stmt->execute([$libelle, $categorie, $montant_prevu, $montant_realise, $mois, $annee, $id]);
                $message = "Prévision mise à jour.";
                $message_type = "success";
            }
        } catch (PDOException $e) {
            error_log('Erreur prévision: ' . $e->getMessage());
            $message = "Erreur lors de l'enregistrement.";
            $message_type = "danger";
        }
    } else {
        $message = "Veuillez remplir tous les champs correctement.";
        $message_type = "warning";
    }
}

if(isset($_GET['delete']) && is_numeric($_GET['delete'])) {
    $id = (int) $_GET['delete'];
    try {
        $stmt = $pdo->prepare("DELETE FROM previsions_financieres WHERE id_prevision = ?");
        $stmt->execute([$id]);
        $message = "Prévision supprimée.";
        $message_type = "success";
    } catch (PDOException $e) {
        error_log('Erreur suppression: ' . $e->getMessage());
        $message = "Erreur lors de la suppression.";
        $message_type = "danger";
    }
}

// ===== FILTRE ANNÉE =====
$annee_courante = date('Y');
$annee_selectionnee = isset($_GET['annee']) ? (int)$_GET['annee'] : $annee_courante;
$filtre_categorie = isset($_GET['categorie']) ? $_GET['categorie'] : 'toutes';

// Construction de la requête avec filtre année et catégorie
$where = "WHERE annee = :annee";
$params = [':annee' => $annee_selectionnee];
if($filtre_categorie === 'recette') {
    $where .= " AND categorie = 'recette'";
} elseif($filtre_categorie === 'depense') {
    $where .= " AND categorie = 'depense'";
}
$query = "SELECT * FROM previsions_financieres $where ORDER BY mois DESC, id_prevision DESC";
$stmt = $pdo->prepare($query);
$stmt->execute($params);
$previsions = $stmt->fetchAll();

// ===== CALCUL DES INDICATEURS ANNUELS =====
// Recettes et dépenses annuelles (prévues)
$recettes_annuelles = 0;
$depenses_annuelles = 0;
foreach($previsions as $p) {
    if($p['categorie'] === 'recette') {
        $recettes_annuelles += $p['montant_prevu'];
    } else {
        $depenses_annuelles += $p['montant_prevu'];
    }
}

// Charges fixes mensuelles : moyenne des dépenses dont le libellé contient 'fixe' ou 'charge'
$charges_fixes_total = 0;
$masse_salariale_total = 0;
foreach($previsions as $p) {
    if($p['categorie'] === 'depense') {
        $lib = strtolower($p['libelle']);
        if(strpos($lib, 'fixe') !== false || strpos($lib, 'charge') !== false) {
            $charges_fixes_total += $p['montant_prevu'];
        }
        if(strpos($lib, 'salaire') !== false || strpos($lib, 'salari') !== false) {
            $masse_salariale_total += $p['montant_prevu'];
        }
    }
}
// On divise par 12 pour avoir une moyenne mensuelle (si l'année est complète)
// Sinon, on pourrait diviser par le nombre de mois, mais on simplifie
$charges_fixes_mensuelles = round($charges_fixes_total / 12, 2);
$masse_salariale_mensuelle = round($masse_salariale_total / 12, 2);

// Solde annuel prévu et taux de réalisation (basé sur le réalisé des recettes)
$total_realise_recettes = 0;
foreach($previsions as $p) {
    if($p['categorie'] === 'recette') {
        $total_realise_recettes += $p['montant_realise'];
    }
}
$taux_realisation = $recettes_annuelles > 0 ? round(($total_realise_recettes / $recettes_annuelles) * 100) : 0;
$solde_prevu = $recettes_annuelles - $depenses_annuelles;

// Pour l'édition
$edit_item = null;
if(isset($_GET['edit']) && is_numeric($_GET['edit'])) {
    $id_edit = (int) $_GET['edit'];
    $stmt = $pdo->prepare("SELECT * FROM previsions_financieres WHERE id_prevision = ?");
    $stmt->execute([$id_edit]);
    $edit_item = $stmt->fetch();
}

// Générer les années pour le filtre
$annees_disponibles = range($annee_courante - 5, $annee_courante + 5);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Prévisions financières - Centre Scolaire Henri Asnath</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.0/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    <style>
        /* (styles identiques à ceux de la version précédente) */
        :root {
            --primary: #FF9800;
            --primary-light: #FFF3E0;
            --navy: #1A2A3A;
            --white: #FFFFFF;
            --gray-light: #F8F9FA;
            --gray: #A0AEC0;
            --text-dark: #2D3748;
            --success: #48BB78;
            --danger: #FC8181;
            --warning: #F6AD55;
            --sidebar-width: 260px;
        }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: 'Inter', sans-serif;
            background: var(--gray-light);
            overflow-x: hidden;
        }
        .sidebar {
            position: fixed;
            top: 0;
            left: 0;
            width: var(--sidebar-width);
            height: 100vh;
            background: var(--navy);
            color: white;
            z-index: 1000;
            transition: all 0.3s ease;
            overflow-y: auto;
        }
        .sidebar::-webkit-scrollbar { width: 4px; }
        .sidebar::-webkit-scrollbar-thumb { background: rgba(255,255,255,0.2); border-radius: 4px; }
        .sidebar-brand {
            padding: 24px 20px;
            border-bottom: 1px solid rgba(255,255,255,0.05);
        }
        .sidebar-brand .brand-icon {
            width: 48px;
            height: 48px;
            background: var(--primary);
            border-radius: 12px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 1.3rem;
            margin-right: 12px;
        }
        .sidebar-brand .brand-text {
            display: inline-block;
            vertical-align: middle;
        }
        .sidebar-brand .brand-name {
            display: block;
            font-weight: 800;
            font-size: 1.1rem;
            letter-spacing: -0.5px;
            color: white;
        }
        .sidebar-brand .brand-sub {
            display: block;
            font-size: 0.6rem;
            opacity: 0.5;
            text-transform: uppercase;
            letter-spacing: 1px;
        }
        .sidebar-user {
            padding: 20px;
            border-bottom: 1px solid rgba(255,255,255,0.05);
        }
        .sidebar-user .avatar {
            width: 40px;
            height: 40px;
            border-radius: 50%;
            background: var(--primary);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-weight: 700;
            font-size: 1.1rem;
            margin-right: 12px;
        }
        .sidebar-user .user-name {
            font-weight: 600;
            font-size: 0.9rem;
        }
        .sidebar-user .user-role {
            font-size: 0.7rem;
            opacity: 0.5;
        }
        .sidebar-nav {
            padding: 16px 12px;
        }
        .sidebar-nav .nav-label {
            font-size: 0.65rem;
            text-transform: uppercase;
            letter-spacing: 1px;
            opacity: 0.3;
            padding: 8px 12px;
            margin-top: 12px;
        }
        .sidebar-nav .nav-link {
            display: flex;
            align-items: center;
            padding: 12px 16px;
            color: rgba(255,255,255,0.6);
            text-decoration: none;
            border-radius: 10px;
            transition: all 0.3s ease;
            margin: 2px 0;
            font-size: 0.9rem;
            font-weight: 500;
        }
        .sidebar-nav .nav-link i {
            width: 24px;
            font-size: 1rem;
            margin-right: 12px;
        }
        .sidebar-nav .nav-link:hover {
            background: rgba(255,255,255,0.05);
            color: white;
        }
        .sidebar-nav .nav-link.active {
            background: var(--primary);
            color: white;
            box-shadow: 0 4px 15px rgba(255, 152, 0, 0.3);
        }
        .sidebar-nav .nav-link .badge {
            margin-left: auto;
            background: rgba(255,255,255,0.1);
            color: white;
            font-size: 0.65rem;
            padding: 2px 10px;
            border-radius: 20px;
        }
        .main-content {
            margin-left: var(--sidebar-width);
            min-height: 100vh;
            padding: 24px 32px 40px;
        }
        .topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 16px 0 24px;
            flex-wrap: wrap;
            gap: 12px;
        }
        .topbar .page-title h4 {
            font-weight: 700;
            margin-bottom: 4px;
            color: var(--navy);
        }
        .topbar .page-title p {
            color: var(--gray);
            font-size: 0.9rem;
            margin-bottom: 0;
        }
        .topbar-actions .btn-logout {
            padding: 8px 20px;
            border-radius: 10px;
            border: 1px solid #e9ecef;
            background: white;
            font-weight: 600;
            font-size: 0.85rem;
            color: var(--danger);
            transition: 0.3s;
            text-decoration: none;
        }
        .topbar-actions .btn-logout:hover {
            background: var(--danger);
            color: white;
            border-color: var(--danger);
        }
        .mobile-toggle {
            display: none;
            background: none;
            border: none;
            font-size: 1.3rem;
            color: var(--navy);
            padding: 8px;
        }
        .sidebar-overlay {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0,0,0,0.3);
            z-index: 999;
        }
        .sidebar-overlay.active { display: block; }
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 20px;
            margin-bottom: 28px;
        }
        .stat-card {
            background: white;
            border-radius: 16px;
            padding: 20px 24px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.04);
            transition: all 0.3s ease;
            text-align: center;
        }
        .stat-card:hover {
            transform: translateY(-4px);
            box-shadow: 0 8px 30px rgba(0,0,0,0.08);
        }
        .stat-card .stat-icon {
            width: 48px;
            height: 48px;
            border-radius: 12px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 1.3rem;
            margin-bottom: 8px;
        }
        .stat-card .stat-number {
            font-size: 1.8rem;
            font-weight: 800;
            letter-spacing: -0.5px;
            color: var(--navy);
        }
        .stat-card .stat-label {
            font-size: 0.8rem;
            color: var(--gray);
            font-weight: 500;
        }
        .stat-orange .stat-icon { background: var(--primary-light); color: var(--primary); }
        .stat-green .stat-icon { background: #E6F7E6; color: var(--success); }
        .stat-red .stat-icon { background: #FDE8E8; color: var(--danger); }
        .stat-blue .stat-icon { background: #EBF4FF; color: #4A6CF7; }
        .stat-purple .stat-icon { background: #EDE7F6; color: #7C3AED; }
        .stat-yellow .stat-icon { background: #FFF8E1; color: #F9A825; }
        .widget {
            background: white;
            border-radius: 16px;
            padding: 24px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.04);
            margin-bottom: 28px;
        }
        .widget-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 16px;
            flex-wrap: wrap;
            gap: 10px;
        }
        .widget-header h6 {
            font-weight: 700;
            margin-bottom: 0;
            color: var(--navy);
        }
        .widget-header .btn-group .btn {
            font-size: 0.8rem;
        }
        .table-finance th {
            font-size: 0.75rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--gray);
            border-top: none;
        }
        .table-finance td {
            vertical-align: middle;
        }
        .progress-bar-custom {
            height: 8px;
            border-radius: 4px;
            background: #e9ecef;
            overflow: hidden;
            width: 100%;
        }
        .progress-bar-custom .fill {
            height: 100%;
            background: var(--primary);
            border-radius: 4px;
            transition: width 0.6s ease;
        }
        .badge-recette { background: #E6F7E6; color: var(--success); }
        .badge-depense { background: #FDE8E8; color: var(--danger); }
        .form-prevision {
            background: var(--gray-light);
            border-radius: 12px;
            padding: 20px;
            margin-bottom: 20px;
        }
        .filtre-annee {
            display: flex;
            align-items: center;
            gap: 10px;
        }
        @media (max-width: 992px) {
            .sidebar {
                transform: translateX(-100%);
                width: 280px;
            }
            .sidebar.open { transform: translateX(0); }
            .main-content { margin-left: 0; padding: 16px; }
            .mobile-toggle { display: inline-flex !important; }
        }
        @media (max-width: 576px) {
            .stats-grid { grid-template-columns: 1fr 1fr; }
            .topbar .page-title h4 { font-size: 1.1rem; }
            .stat-card .stat-number { font-size: 1.4rem; }
        }
    </style>
</head>
<body>

<div class="sidebar-overlay" id="sidebarOverlay"></div>

<aside class="sidebar" id="sidebar">
    <div class="sidebar-brand">
        <div class="brand-icon"><i class="fas fa-graduation-cap"></i></div>
        <div class="brand-text">
            <span class="brand-name">Henri Asnath</span>
            <span class="brand-sub">Centre Scolaire</span>
        </div>
    </div>
    <div class="sidebar-user">
        <div class="avatar"><?= strtoupper(substr($_SESSION['prenom'] ?? 'A', 0, 1) . substr($_SESSION['nom'] ?? 'U', 0, 1)) ?></div>
        <div class="user-name"><?= htmlspecialchars($_SESSION['prenom'] . ' ' . $_SESSION['nom']) ?></div>
        <div class="user-role"><?= htmlspecialchars($role) ?></div>
    </div>
    <nav class="sidebar-nav">
        <div class="nav-label">Menu principal</div>
        <a href="dashboard_admin.php" class="nav-link"><i class="fas fa-home"></i> Tableau de bord</a>
        <a href="previsions_financieres.php" class="nav-link active"><i class="fas fa-chart-pie"></i> Prévisions financières</a>
        <a href="gestion_eleves.php" class="nav-link"><i class="fas fa-user-graduate"></i> Gestion des élèves</a>
        <a href="gestion_personnel.php" class="nav-link"><i class="fas fa-users"></i> Personnel</a>
        <div class="nav-label">Communication</div>
        <a href="messagerie_admin.php" class="nav-link"><i class="fas fa-envelope"></i> Messagerie</a>
        <a href="logout.php" class="nav-link" style="color: var(--danger); margin-top:16px;"><i class="fas fa-sign-out-alt"></i> Déconnexion</a>
    </nav>
</aside>

<main class="main-content">
    <div class="topbar">
        <div>
            <button class="mobile-toggle" id="mobileToggle"><i class="fas fa-bars"></i></button>
            <div class="page-title">
                <h4><i class="fas fa-chart-pie" style="color: var(--primary);"></i> Prévisions financières</h4>
                <p>Gestion des recettes et dépenses prévues / réalisées</p>
            </div>
        </div>
        <div class="topbar-actions">
            <a href="logout.php" class="btn-logout"><i class="fas fa-sign-out-alt"></i> Déconnexion</a>
        </div>
    </div>

    <?php if($message): ?>
    <div class="alert alert-<?= $message_type ?> alert-dismissible fade show" role="alert">
        <?= htmlspecialchars($message) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
    <?php endif; ?>

    <!-- ===== INDICATEURS ANNUELS ===== -->
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h5 class="mb-0">Prévisions financières annuelles</h5>
        <div class="filtre-annee">
            <label for="selectAnnee" class="form-label mb-0 me-2">Année :</label>
            <select id="selectAnnee" class="form-select form-select-sm" style="width: auto;" onchange="window.location.href='?annee='+this.value+'&categorie=<?= $filtre_categorie ?>'">
                <?php foreach($annees_disponibles as $a): ?>
                <option value="<?= $a ?>" <?= $a == $annee_selectionnee ? 'selected' : '' ?>><?= $a ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    </div>

    <div class="stats-grid">
        <div class="stat-card stat-green">
            <div class="stat-icon"><i class="fas fa-arrow-up"></i></div>
            <div class="stat-number"><?= number_format($recettes_annuelles, 0, ',', ' ') ?> FCFA</div>
            <div class="stat-label">Recettes Annuelles</div>
        </div>
        <div class="stat-card stat-red">
            <div class="stat-icon"><i class="fas fa-arrow-down"></i></div>
            <div class="stat-number"><?= number_format($depenses_annuelles, 0, ',', ' ') ?> FCFA</div>
            <div class="stat-label">Dépenses Annuelles</div>
        </div>
        <div class="stat-card stat-blue">
            <div class="stat-icon"><i class="fas fa-file-invoice"></i></div>
            <div class="stat-number"><?= number_format($charges_fixes_mensuelles, 0, ',', ' ') ?> FCFA</div>
            <div class="stat-label">Charges Fixes Mensuelles</div>
        </div>
        <div class="stat-card stat-purple">
            <div class="stat-icon"><i class="fas fa-users"></i></div>
            <div class="stat-number"><?= number_format($masse_salariale_mensuelle, 0, ',', ' ') ?> FCFA</div>
            <div class="stat-label">Masse Salariale Mensuelle</div>
        </div>
        <div class="stat-card stat-yellow">
            <div class="stat-icon"><i class="fas fa-wallet"></i></div>
            <div class="stat-number"><?= number_format($solde_prevu, 0, ',', ' ') ?> FCFA</div>
            <div class="stat-label">Solde Annuel Prévu</div>
        </div>
        <div class="stat-card stat-orange">
            <div class="stat-icon"><i class="fas fa-percent"></i></div>
            <div class="stat-number"><?= $taux_realisation ?>%</div>
            <div class="stat-label">Taux de Réalisation (Recettes)</div>
        </div>
    </div>

    <!-- ===== FORMULAIRE ===== -->
    <div class="widget">
        <div class="widget-header">
            <h6><i class="fas fa-edit"></i> <?= $edit_item ? 'Modifier une prévision' : 'Ajouter une prévision' ?></h6>
        </div>
        <form method="POST" class="form-prevision row g-3">
            <input type="hidden" name="action" value="<?= $edit_item ? 'modifier' : 'ajouter' ?>">
            <?php if($edit_item): ?>
            <input type="hidden" name="id_prevision" value="<?= $edit_item['id_prevision'] ?>">
            <?php endif; ?>
            
            <div class="col-md-5">
                <label class="form-label">Libellé *</label>
                <input type="text" name="libelle" class="form-control" required
                       value="<?= $edit_item ? htmlspecialchars($edit_item['libelle']) : '' ?>">
            </div>
            <div class="col-md-2">
                <label class="form-label">Catégorie *</label>
                <select name="categorie" class="form-select" required>
                    <option value="recette" <?= $edit_item && $edit_item['categorie'] === 'recette' ? 'selected' : '' ?>>Recette</option>
                    <option value="depense" <?= $edit_item && $edit_item['categorie'] === 'depense' ? 'selected' : '' ?>>Dépense</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label">Montant prévu (FCFA) *</label>
                <input type="number" step="0.01" min="0" name="montant_prevu" class="form-control" required
                       value="<?= $edit_item ? $edit_item['montant_prevu'] : '' ?>">
            </div>
            <div class="col-md-2">
                <label class="form-label">Montant réalisé (FCFA)</label>
                <input type="number" step="0.01" min="0" name="montant_realise" class="form-control"
                       value="<?= $edit_item ? $edit_item['montant_realise'] : 0 ?>">
            </div>
            <div class="col-md-3">
                <label class="form-label">Mois</label>
                <select name="mois" class="form-select">
                    <?php for($m=1; $m<=12; $m++): ?>
                    <option value="<?= $m ?>" <?= $edit_item && $edit_item['mois'] == $m ? 'selected' : ($m == date('m') ? 'selected' : '') ?>>
                        <?= date('F', mktime(0,0,0,$m,1)) ?>
                    </option>
                    <?php endfor; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label">Année</label>
                <select name="annee" class="form-select">
                    <?php foreach($annees_disponibles as $y): ?>
                    <option value="<?= $y ?>" <?= $edit_item && $edit_item['annee'] == $y ? 'selected' : ($y == $annee_selectionnee ? 'selected' : '') ?>>
                        <?= $y ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-12 d-flex gap-2">
                <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> <?= $edit_item ? 'Mettre à jour' : 'Ajouter' ?></button>
                <?php if($edit_item): ?>
                <a href="previsions_financieres.php?annee=<?= $annee_selectionnee ?>" class="btn btn-secondary">Annuler</a>
                <?php endif; ?>
            </div>
        </form>
    </div>

    <!-- ===== LISTE DES PRÉVISIONS ===== -->
    <div class="widget">
        <div class="widget-header">
            <h6><i class="fas fa-list"></i> Liste des prévisions</h6>
            <div class="btn-group" role="group">
                <a href="?annee=<?= $annee_selectionnee ?>&categorie=toutes" class="btn btn-sm btn-outline-secondary <?= $filtre_categorie === 'toutes' ? 'active' : '' ?>">Toutes</a>
                <a href="?annee=<?= $annee_selectionnee ?>&categorie=recette" class="btn btn-sm btn-outline-success <?= $filtre_categorie === 'recette' ? 'active' : '' ?>">Recettes</a>
                <a href="?annee=<?= $annee_selectionnee ?>&categorie=depense" class="btn btn-sm btn-outline-danger <?= $filtre_categorie === 'depense' ? 'active' : '' ?>">Dépenses</a>
            </div>
        </div>

        <?php if(count($previsions) > 0): ?>
        <div class="table-responsive">
            <table class="table table-finance table-hover">
                <thead>
                    <tr>
                        <th>Libellé</th>
                        <th>Catégorie</th>
                        <th>Mois</th>
                        <th>Année</th>
                        <th>Prévu</th>
                        <th>Réalisé</th>
                        <th>Écart</th>
                        <th>Réalisation</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach($previsions as $p): 
                        $ecart = $p['montant_prevu'] - $p['montant_realise'];
                        $taux = $p['montant_prevu'] > 0 ? round(($p['montant_realise'] / $p['montant_prevu']) * 100) : 0;
                        $couleur_ecart = $ecart > 0 ? 'text-danger' : ($ecart < 0 ? 'text-success' : '');
                    ?>
                    <tr>
                        <td><strong><?= htmlspecialchars($p['libelle']) ?></strong></td>
                        <td><span class="badge <?= $p['categorie'] === 'recette' ? 'badge-recette' : 'badge-depense' ?>"><?= $p['categorie'] === 'recette' ? 'Recette' : 'Dépense' ?></span></td>
                        <td><?= date('F', mktime(0,0,0,$p['mois'],1)) ?></td>
                        <td><?= $p['annee'] ?></td>
                        <td><?= number_format($p['montant_prevu'], 2, ',', ' ') ?> FCFA</td>
                        <td><?= number_format($p['montant_realise'], 2, ',', ' ') ?> FCFA</td>
                        <td class="<?= $couleur_ecart ?>"><?= number_format($ecart, 2, ',', ' ') ?> FCFA</td>
                        <td style="min-width: 100px;">
                            <div class="progress-bar-custom">
                                <div class="fill" style="width: <?= min($taux, 100) ?>%; background: <?= $taux >= 80 ? 'var(--success)' : ($taux >= 50 ? 'var(--warning)' : 'var(--danger)') ?>;"></div>
                            </div>
                            <small><?= $taux ?>%</small>
                        </td>
                        <td>
                            <div class="d-flex gap-1">
                                <a href="?edit=<?= $p['id_prevision'] ?>&annee=<?= $annee_selectionnee ?>" class="btn btn-sm btn-outline-primary"><i class="fas fa-pen"></i></a>
                                <a href="?delete=<?= $p['id_prevision'] ?>&annee=<?= $annee_selectionnee ?>" class="btn btn-sm btn-outline-danger" onclick="return confirm('Supprimer cette prévision ?')"><i class="fas fa-trash"></i></a>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
        <div class="text-center py-4 text-muted">
            <i class="fas fa-file-invoice" style="font-size: 2rem; color: var(--gray);"></i>
            <p class="mt-2 mb-0">Aucune prévision pour cette année.</p>
        </div>
        <?php endif; ?>
    </div>

    <div class="text-center text-muted mt-4" style="font-size:0.8rem; border-top:1px solid #e9ecef; padding-top:20px;">
        &copy; <?= date('Y') ?> Centre Scolaire Henri Asnath - Tous droits réservés
    </div>
</main>

<script src="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.0/js/bootstrap.bundle.min.js"></script>
<script>
    const mobileToggle = document.getElementById('mobileToggle');
    const sidebar = document.getElementById('sidebar');
    const overlay = document.getElementById('sidebarOverlay');
    function toggleSidebar() {
        sidebar.classList.toggle('open');
        overlay.classList.toggle('active');
        document.body.style.overflow = sidebar.classList.contains('open') ? 'hidden' : '';
    }
    mobileToggle?.addEventListener('click', toggleSidebar);
    overlay?.addEventListener('click', toggleSidebar);
    window.addEventListener('resize', function() {
        if (window.innerWidth > 992 && sidebar.classList.contains('open')) {
            sidebar.classList.remove('open');
            overlay.classList.remove('active');
            document.body.style.overflow = '';
        }
    });
</script>
</body>
</html>