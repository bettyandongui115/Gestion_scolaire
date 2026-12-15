<?php
// parent_dashboard.php - Tableau de bord Parent (avec suivi des dettes et paiements)
session_start();

// Activer l'affichage des erreurs pour le debug
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Vérifier si l'utilisateur est connecté
if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// ===== VÉRIFICATION PARENT =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$user_id = (int) ($_SESSION['parent_id'] ?? $_SESSION['user_id']);

if($user_id <= 0 || ($type_utilisateur !== 'parent' && ($_SESSION['role_nom'] ?? '') !== 'PARENT')) {
    header('Location: acces_refuse.php');
    exit;
}

// Récupérer les informations du parent directement depuis parents_tuteurs
$stmt = $pdo->prepare("
    SELECT pt.*, r.nom_role
    FROM parents_tuteurs pt
    LEFT JOIN roles r ON pt.id_role = r.id_role
    WHERE pt.id_parent = ?
");
$stmt->execute([$user_id]);
$parent = $stmt->fetch();

if(!$parent) {
    header('Location: logout.php');
    exit;
}

$_SESSION['user_id'] = (int) $parent['id_parent'];
$_SESSION['parent_id'] = (int) $parent['id_parent'];
$_SESSION['type_utilisateur'] = 'parent';

// Mettre à jour la session avec les infos du parent
$_SESSION['nom'] = $parent['nom'];
$_SESSION['prenom'] = $parent['prenom'];
$_SESSION['email'] = $parent['email'];
$_SESSION['role_nom'] = $parent['nom_role'] ?? 'PARENT';

// ===== RÉCUPÉRER LES ENFANTS DU PARENT =====
$enfants = [];

// Récupérer l'année active
$stmt = $pdo->query("SELECT id_annee FROM annees_scolaires WHERE active = 1 LIMIT 1");
$annee_active_data = $stmt->fetch();
$annee_active_id = $annee_active_data ? $annee_active_data['id_annee'] : null;

if ($annee_active_id) {
    // Requête avec l'année active
    $stmt = $pdo->prepare("
        SELECT e.*, 
               COALESCE(i.id_classe, e.id_classe) AS id_classe, 
               i.id_annee,
               c.libelle as classe
        FROM eleves e
        JOIN eleves_parents ep ON e.id_eleve = ep.id_eleve
        LEFT JOIN inscriptions i ON e.id_eleve = i.id_eleve AND i.id_annee = ?
        LEFT JOIN classes c ON c.id_classe = COALESCE(i.id_classe, e.id_classe)
        WHERE ep.id_parent = ?
          AND e.statut = 'ACTIF'
          AND (c.statut = 'ACTIVE' OR c.statut IS NULL)
        ORDER BY e.nom, e.prenom
    ");
    $stmt->execute([$annee_active_id, $user_id]);
    $enfants = $stmt->fetchAll();
}

// Si aucun enfant trouvé avec l'année active, essayer sans filtre d'année
if (empty($enfants)) {
    $stmt = $pdo->prepare("
        SELECT e.*, 
               COALESCE(i.id_classe, e.id_classe) AS id_classe, 
               i.id_annee,
               c.libelle as classe
        FROM eleves e
        JOIN eleves_parents ep ON e.id_eleve = ep.id_eleve
        LEFT JOIN inscriptions i ON e.id_eleve = i.id_eleve
        LEFT JOIN classes c ON c.id_classe = COALESCE(i.id_classe, e.id_classe)
        WHERE ep.id_parent = ?
          AND e.statut = 'ACTIF'
          AND (c.statut = 'ACTIVE' OR c.statut IS NULL)
        ORDER BY e.nom, e.prenom
    ");
    $stmt->execute([$user_id]);
    $enfants = $stmt->fetchAll();
}

// ===== RÉCUPÉRER LES NOTES DES ENFANTS =====
$notes_enfants = [];
foreach($enfants as $enfant) {
    try {
        $stmt = $pdo->prepare("
            SELECT n.*, 
                   ev.libelle as evaluation, 
                   m.libelle as matiere, 
                   ev.date_evaluation
            FROM notes n
            JOIN evaluations ev ON n.id_evaluation = ev.id_evaluation
            JOIN matieres m ON ev.id_matiere = m.id_matiere
            WHERE n.id_eleve = ? 
            ORDER BY ev.date_evaluation DESC
            LIMIT 10
        ");
        $stmt->execute([$enfant['id_eleve']]);
        $notes_enfants[$enfant['id_eleve']] = $stmt->fetchAll();
    } catch (PDOException $e) {
        error_log('Erreur récupération notes: ' . $e->getMessage());
        $notes_enfants[$enfant['id_eleve']] = [];
    }
}

// ===== RÉCUPÉRER LES DETTES (FRAIS IMPAYÉS) ET PAIEMENTS =====
$dettes_enfants = [];
$paiements_enfants = [];
$total_dettes = 0;
$total_paye = 0;
$nb_dettes = 0;

foreach($enfants as $enfant) {
    $id_eleve = $enfant['id_eleve'];
    $dettes = [];
    $paiements = [];

    try {
        // 1. Récupérer les frais impayés (dettes)
        // Supposons une table 'frais' avec id_frais, id_eleve, montant, date_echeance, statut ('impaye' ou 'paye')
        // ou 'factures' avec montant_restant > 0
        $stmt = $pdo->prepare("
            SELECT f.*, 
                   COALESCE(SUM(p.montant_paye), 0) as total_regle
            FROM frais f
            LEFT JOIN paiements p ON f.id_frais = p.id_frais
            WHERE f.id_eleve = ? AND f.statut = 'impaye'
            GROUP BY f.id_frais
            ORDER BY f.date_echeance ASC
        ");
        $stmt->execute([$id_eleve]);
        $dettes = $stmt->fetchAll();

        // 2. Récupérer l'historique des paiements (pour tous les frais)
        $stmt = $pdo->prepare("
            SELECT p.*, f.libelle as libelle_frais
            FROM paiements p
            JOIN frais f ON p.id_frais = f.id_frais
            WHERE f.id_eleve = ?
            ORDER BY p.date_paiement DESC
            LIMIT 20
        ");
        $stmt->execute([$id_eleve]);
        $paiements = $stmt->fetchAll();

    } catch (PDOException $e) {
        error_log('Erreur récupération dettes/paiements: ' . $e->getMessage());
        // Si les tables n'existent pas, on initialise avec des données vides
        $dettes = [];
        $paiements = [];
    }

    $dettes_enfants[$id_eleve] = $dettes;
    $paiements_enfants[$id_eleve] = $paiements;

    // Cumuls pour les statistiques
    foreach($dettes as $dette) {
        $total_dettes += $dette['montant'] - ($dette['total_regle'] ?? 0);
        $nb_dettes++;
    }
    foreach($paiements as $paiement) {
        $total_paye += $paiement['montant_paye'];
    }
}

// ===== RÉCUPÉRER LES ANNONCES =====
$idsClasses = array_values(array_unique(array_filter(array_column($enfants, 'id_classe'))));

try {
    if (!empty($idsClasses)) {
        $in = implode(',', array_fill(0, count($idsClasses), '?'));
        $stmt = $pdo->prepare("
            SELECT * FROM annonces
            WHERE id_classe IS NULL OR id_classe IN ($in)
            ORDER BY date_publication DESC
            LIMIT 5
        ");
        $stmt->execute($idsClasses);
    } else {
        $stmt = $pdo->prepare("
            SELECT * FROM annonces
            WHERE id_classe IS NULL
            ORDER BY date_publication DESC
            LIMIT 5
        ");
        $stmt->execute();
    }
    $annonces = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log('Erreur récupération annonces: ' . $e->getMessage());
    $annonces = [];
}

// ===== MESSAGES DE LA DIRECTION =====
try {
    $stmt = $pdo->prepare("
        SELECT m.*, 
               CASE 
                   WHEN m.type_expediteur = 'utilisateur' THEN u.nom 
                   WHEN m.type_expediteur = 'personnel' THEN p.nom 
                   ELSE 'Système'
               END as expediteur_nom,
               CASE 
                   WHEN m.type_expediteur = 'utilisateur' THEN u.prenom 
                   WHEN m.type_expediteur = 'personnel' THEN p.prenom 
                   ELSE 'Système'
               END as expediteur_prenom,
               r.nom_role
        FROM messages m
        LEFT JOIN utilisateurs u ON m.id_parent = u.id_utilisateur AND m.type_expediteur = 'utilisateur'
        LEFT JOIN personnel_administratif p ON m.id_parent = p.id_personnel AND m.type_expediteur = 'personnel'
        LEFT JOIN roles r ON u.id_role = r.id_role OR p.id_role = r.id_role
        WHERE m.id_destinataire = ? 
        AND m.type_destinataire = 'parent_tuteur'
        AND m.lu = 0
        ORDER BY m.date_envoi DESC
        LIMIT 5
    ");
    $stmt->execute([$user_id]);
    $messages_direction = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log('Erreur récupération messages: ' . $e->getMessage());
    $messages_direction = [];
}

// ===== STATISTIQUES =====
$stats = [
    'enfants' => count($enfants),
    'messages_non_lus' => count($messages_direction),
    'annonces' => count($annonces),
    'nb_dettes' => $nb_dettes,
    'total_dettes' => number_format($total_dettes, 2, ',', ' '),
    'total_paye' => number_format($total_paye, 2, ',', ' '),
];

// Calculer les moyennes générales des enfants
foreach($enfants as $key => $enfant) {
    try {
        $stmt = $pdo->prepare("
            SELECT ROUND(AVG(n.note), 2) as moyenne
            FROM notes n
            JOIN evaluations ev ON n.id_evaluation = ev.id_evaluation
            WHERE n.id_eleve = ?
        ");
        $stmt->execute([$enfant['id_eleve']]);
        $moyenne = $stmt->fetch()['moyenne'] ?? 0;
        $enfants[$key]['moyenne_generale'] = $moyenne;
    } catch (PDOException $e) {
        error_log('Erreur calcul moyenne: ' . $e->getMessage());
        $enfants[$key]['moyenne_generale'] = 0;
    }
}

// Année scolaire active
$stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1");
$annee_active = $stmt->fetch();

// Calcul de la moyenne familiale
$moyenne_familiale = 0;
if(count($enfants) > 0) {
    $total = 0;
    foreach($enfants as $enfant) {
        $total += $enfant['moyenne_generale'];
    }
    $moyenne_familiale = round($total / count($enfants), 2);
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tableau de bord Parent - Centre Scolaire Henri Asnath</title>
    
    <link href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.0/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    
    <style>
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
        
        .sidebar-nav .nav-link .badge.danger {
            background: var(--danger);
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
            grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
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
            font-size: 2rem;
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
        .stat-blue .stat-icon { background: #EBF4FF; color: #4A6CF7; }
        .stat-purple .stat-icon { background: #EDE7F6; color: #7C3AED; }
        .stat-red .stat-icon { background: #FDE8E8; color: var(--danger); }
        .stat-yellow .stat-icon { background: #FFF8E1; color: #F9A825; }
        
        .widget {
            background: white;
            border-radius: 16px;
            padding: 24px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.04);
            height: 100%;
        }
        
        .widget-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 16px;
        }
        
        .widget-header h6 {
            font-weight: 700;
            margin-bottom: 0;
            color: var(--navy);
        }
        
        .widget-header a {
            font-size: 0.8rem;
            color: var(--primary);
            text-decoration: none;
            font-weight: 600;
        }
        
        .widget-header a:hover { text-decoration: underline; }
        
        .enfant-card {
            border: 1px solid #e9ecef;
            border-radius: 12px;
            padding: 20px;
            margin-bottom: 16px;
            transition: all 0.3s ease;
        }
        
        .enfant-card:hover {
            box-shadow: 0 4px 12px rgba(0,0,0,0.08);
            transform: translateY(-2px);
        }
        
        .enfant-card .header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 12px;
            flex-wrap: wrap;
            gap: 8px;
        }
        
        .enfant-card .header .info {
            display: flex;
            align-items: center;
            gap: 12px;
        }
        
        .enfant-card .header .avatar {
            width: 40px;
            height: 40px;
            border-radius: 50%;
            background: var(--primary);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-weight: 700;
            color: white;
            flex-shrink: 0;
        }
        
        .enfant-card .header .moyenne {
            text-align: right;
        }
        
        .enfant-card .header .moyenne-value {
            font-size: 1.5rem;
            font-weight: 800;
            color: var(--navy);
        }
        
        .enfant-card .header .moyenne-label {
            font-size: 0.75rem;
            color: var(--gray);
        }
        
        .activity-item {
            display: flex;
            align-items: center;
            padding: 10px 0;
            border-bottom: 1px solid #f1f3f5;
        }
        
        .activity-item:last-child { border-bottom: none; }
        
        .activity-item .activity-icon {
            width: 36px;
            height: 36px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            margin-right: 14px;
            flex-shrink: 0;
            font-size: 0.8rem;
        }
        
        .activity-item .activity-content {
            flex: 1;
        }
        
        .activity-item .activity-content .activity-text {
            font-size: 0.9rem;
            margin-bottom: 2px;
            color: var(--text-dark);
        }
        
        .activity-item .activity-content .activity-text strong {
            font-weight: 600;
        }
        
        .activity-item .activity-content .activity-time {
            font-size: 0.75rem;
            color: var(--gray);
        }
        
        .annee-badge {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 6px 16px;
            background: var(--primary-light);
            color: var(--primary);
            border-radius: 30px;
            font-size: 0.8rem;
            font-weight: 600;
        }
        
        .annee-badge .dot {
            width: 6px;
            height: 6px;
            background: var(--success);
            border-radius: 50%;
            animation: pulse 2s infinite;
        }
        
        @keyframes pulse {
            0%, 100% { opacity: 1; }
            50% { opacity: 0.3; }
        }
        
        .widgets-grid {
            display: grid;
            grid-template-columns: 2fr 1fr;
            gap: 24px;
            margin-bottom: 28px;
        }
        
        .table-dettes th, .table-paiements th {
            font-size: 0.75rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--gray);
        }
        
        .badge-dette {
            background: #FDE8E8;
            color: var(--danger);
            font-weight: 600;
        }
        
        .badge-paye {
            background: #E6F7E6;
            color: var(--success);
            font-weight: 600;
        }
        
        @media (max-width: 992px) {
            .sidebar {
                transform: translateX(-100%);
                width: 280px;
            }
            .sidebar.open { transform: translateX(0); }
            .main-content { margin-left: 0; padding: 16px; }
            .mobile-toggle { display: inline-flex !important; }
            .widgets-grid { grid-template-columns: 1fr; }
        }
        
        @media (max-width: 576px) {
            .stats-grid { grid-template-columns: 1fr 1fr; }
            .topbar .page-title h4 { font-size: 1.1rem; }
            .stat-card .stat-number { font-size: 1.5rem; }
        }
    </style>
</head>
<body>

<!-- ===== SIDEBAR OVERLAY ===== -->
<div class="sidebar-overlay" id="sidebarOverlay"></div>

<!-- ===== SIDEBAR ===== -->
<aside class="sidebar" id="sidebar">
    <div class="sidebar-brand">
        <div class="brand-icon"><i class="fas fa-graduation-cap"></i></div>
        <div class="brand-text">
            <span class="brand-name">Henri Asnath</span>
            <span class="brand-sub">Centre Scolaire</span>
        </div>
    </div>
    
    <div class="sidebar-user">
        <div class="avatar"><?= strtoupper(substr($parent['prenom'] ?? 'A', 0, 1) . substr($parent['nom'] ?? 'U', 0, 1)) ?></div>
        <div class="user-name"><?= htmlspecialchars($parent['prenom'] . ' ' . $parent['nom']) ?></div>
        <div class="user-role">Parent</div>
    </div>
    
    <nav class="sidebar-nav">
        <div class="nav-label">Menu principal</div>
        <a href="parent_dashboard.php" class="nav-link active">
            <i class="fas fa-home"></i> Tableau de bord
        </a>
        
        <div class="nav-label">Mes enfants</div>
        <?php foreach($enfants as $enfant): ?>
        <a href="#enfant-<?= $enfant['id_eleve'] ?>" class="nav-link">
            <i class="fas fa-user-graduate"></i> <?= htmlspecialchars($enfant['prenom']) ?>
        </a>
        <?php endforeach; ?>
        
        <div class="nav-label">Communication</div>
        <a href="parent_messagerie.php" class="nav-link">
            <i class="fas fa-envelope"></i> Messagerie Direction
            <?php if($stats['messages_non_lus'] > 0): ?>
            <span class="badge danger"><?= $stats['messages_non_lus'] ?></span>
            <?php endif; ?>
        </a>
        
        <div class="nav-label">Informations</div>
        <a href="#annonces" class="nav-link">
            <i class="fas fa-bullhorn"></i> Annonces
        </a>
        
        <a href="logout.php" class="nav-link" style="color: var(--danger); margin-top:16px;">
            <i class="fas fa-sign-out-alt"></i> Déconnexion
        </a>
    </nav>
</aside>

<!-- ===== MAIN CONTENT ===== -->
<main class="main-content">
    <!-- Top Bar -->
    <div class="topbar">
        <div>
            <button class="mobile-toggle" id="mobileToggle">
                <i class="fas fa-bars"></i>
            </button>
            <div class="page-title">
                <h4><i class="fas fa-home" style="color: var(--primary);"></i> Tableau de bord Parent</h4>
                <p>
                    <i class="fas fa-calendar-alt"></i> 
                    <?= date('l d F Y', strtotime('now')) ?> 
                    <?php if($annee_active): ?>
                    <span class="annee-badge ms-2">
                        <span class="dot"></span>
                        <?= htmlspecialchars($annee_active['libelle']) ?>
                    </span>
                    <?php endif; ?>
                </p>
            </div>
        </div>
        <div class="topbar-actions">
            <a href="logout.php" class="btn-logout">
                <i class="fas fa-sign-out-alt"></i> Déconnexion
            </a>
        </div>
    </div>

    <!-- ===== STATISTIQUES (avec dettes et paiements) ===== -->
    <div class="stats-grid">
        <div class="stat-card stat-orange">
            <div class="stat-icon"><i class="fas fa-child"></i></div>
            <div class="stat-number"><?= $stats['enfants'] ?></div>
            <div class="stat-label">Enfants scolarisés</div>
        </div>
        
        <div class="stat-card stat-green">
            <div class="stat-icon"><i class="fas fa-chart-line"></i></div>
            <div class="stat-number"><?= $moyenne_familiale ?></div>
            <div class="stat-label">Moyenne familiale</div>
        </div>

        <div class="stat-card stat-yellow">
            <div class="stat-icon"><i class="fas fa-coins"></i></div>
            <div class="stat-number"><?= $stats['total_dettes'] ?> €</div>
            <div class="stat-label">Total dû</div>
        </div>
        
        <div class="stat-card stat-blue">
            <div class="stat-icon"><i class="fas fa-credit-card"></i></div>
            <div class="stat-number"><?= $stats['total_paye'] ?> €</div>
            <div class="stat-label">Total réglé</div>
        </div>
        
        <div class="stat-card stat-red">
            <div class="stat-icon"><i class="fas fa-exclamation-triangle"></i></div>
            <div class="stat-number"><?= $stats['nb_dettes'] ?></div>
            <div class="stat-label">Dettes en attente</div>
        </div>
    </div>

    <!-- ===== WIDGETS (Messages + Annonces) ===== -->
    <div class="widgets-grid">
        <!-- Messages de la Direction -->
        <div class="widget" id="messagerie">
            <div class="widget-header">
                <h6><i class="fas fa-envelope" style="color: var(--primary);"></i> Messages de la Direction</h6>
                <a href="parent_messagerie.php">Voir tout</a>
            </div>
            <?php if(count($messages_direction) > 0): ?>
                <?php foreach($messages_direction as $msg): ?>
                <div class="activity-item">
                    <div class="activity-icon" style="background: var(--primary-light); color: var(--primary);">
                        <i class="fas fa-envelope"></i>
                    </div>
                    <div class="activity-content">
                        <div class="activity-text">
                            <strong><?= htmlspecialchars($msg['expediteur_prenom'] . ' ' . $msg['expediteur_nom']) ?></strong>
                            <span class="text-muted">·</span>
                            <?= htmlspecialchars($msg['nom_role'] ?? 'Direction') ?>
                        </div>
                        <div class="activity-time">
                            <?= date('d/m/Y H:i', strtotime($msg['date_envoi'])) ?>
                            <span class="badge bg-primary ms-1">Non lu</span>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            <?php else: ?>
                <div class="text-center py-4 text-muted">
                    <i class="fas fa-inbox" style="font-size: 2rem; color: var(--gray);"></i>
                    <p class="mt-2 mb-0">Aucun message de la Direction</p>
                </div>
            <?php endif; ?>
        </div>

        <!-- Annonces -->
        <div class="widget" id="annonces">
            <div class="widget-header">
                <h6><i class="fas fa-bullhorn" style="color: var(--primary);"></i> Annonces</h6>
                <a href="parent_annonces.php">Voir tout</a>
            </div>
            <?php if(count($annonces) > 0): ?>
                <?php foreach($annonces as $annonce): ?>
                <div class="activity-item">
                    <div class="activity-icon" style="background: var(--primary-light); color: var(--primary);">
                        <i class="fas fa-bullhorn"></i>
                    </div>
                    <div class="activity-content">
                        <div class="activity-text">
                            <strong><?= htmlspecialchars($annonce['titre']) ?></strong>
                        </div>
                        <div class="activity-time">
                            <?= date('d/m/Y', strtotime($annonce['date_publication'])) ?>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            <?php else: ?>
                <div class="text-center py-4 text-muted">
                    <i class="fas fa-bullhorn" style="font-size: 2rem; color: var(--gray);"></i>
                    <p class="mt-2 mb-0">Aucune annonce</p>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- ===== SECTION DETTES ET PAIEMENTS ===== -->
    <div class="widget" style="margin-bottom: 28px;">
        <div class="widget-header">
            <h6><i class="fas fa-file-invoice" style="color: var(--primary);"></i> Dettes et paiements par enfant</h6>
        </div>
        <?php if(count($enfants) > 0): ?>
            <?php foreach($enfants as $enfant): ?>
            <div class="enfant-card" id="enfant-<?= $enfant['id_eleve'] ?>">
                <div class="header">
                    <div class="info">
                        <div class="avatar">
                            <?= strtoupper(substr($enfant['prenom'], 0, 1) . substr($enfant['nom'], 0, 1)) ?>
                        </div>
                        <div>
                            <strong><?= htmlspecialchars($enfant['prenom'] . ' ' . $enfant['nom']) ?></strong>
                            <div style="font-size: 0.85rem; color: var(--gray);">
                                <?= htmlspecialchars($enfant['classe'] ?? 'Classe non définie') ?>
                            </div>
                        </div>
                    </div>
                    <div>
                        <?php
                        // Calcul du solde pour cet enfant
                        $solde_enfant = 0;
                        if(isset($dettes_enfants[$enfant['id_eleve']])) {
                            foreach($dettes_enfants[$enfant['id_eleve']] as $dette) {
                                $solde_enfant += $dette['montant'] - ($dette['total_regle'] ?? 0);
                            }
                        }
                        ?>
                        <span class="badge <?= $solde_enfant > 0 ? 'badge-dette' : 'badge-paye' ?>">
                            <?= $solde_enfant > 0 ? 'Solde : ' . number_format($solde_enfant, 2, ',', ' ') . ' €' : 'À jour' ?>
                        </span>
                    </div>
                </div>

                <!-- Tableau des dettes -->
                <?php if(isset($dettes_enfants[$enfant['id_eleve']]) && count($dettes_enfants[$enfant['id_eleve']]) > 0): ?>
                <div class="table-responsive mt-2">
                    <h6 class="text-danger"><i class="fas fa-exclamation-circle"></i> Frais impayés</h6>
                    <table class="table table-sm table-dettes">
                        <thead>
                            <tr>
                                <th>Libellé</th>
                                <th>Montant</th>
                                <th>Échéance</th>
                                <th>Réglé</th>
                                <th>Reste</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach($dettes_enfants[$enfant['id_eleve']] as $dette): ?>
                            <tr>
                                <td><?= htmlspecialchars($dette['libelle'] ?? 'Frais') ?></td>
                                <td><?= number_format($dette['montant'], 2, ',', ' ') ?> €</td>
                                <td><?= date('d/m/Y', strtotime($dette['date_echeance'])) ?></td>
                                <td><?= number_format($dette['total_regle'] ?? 0, 2, ',', ' ') ?> €</td>
                                <td><strong class="text-danger"><?= number_format($dette['montant'] - ($dette['total_regle'] ?? 0), 2, ',', ' ') ?> €</strong></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php else: ?>
                <div class="text-muted small mt-2">
                    <i class="fas fa-check-circle text-success"></i> Aucune dette pour cet enfant.
                </div>
                <?php endif; ?>

                <!-- Tableau des paiements -->
                <?php if(isset($paiements_enfants[$enfant['id_eleve']]) && count($paiements_enfants[$enfant['id_eleve']]) > 0): ?>
                <div class="table-responsive mt-3">
                    <h6 class="text-success"><i class="fas fa-history"></i> Historique des paiements</h6>
                    <table class="table table-sm table-paiements">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Libellé</th>
                                <th>Montant</th>
                                <th>Mode</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach($paiements_enfants[$enfant['id_eleve']] as $paiement): ?>
                            <tr>
                                <td><?= date('d/m/Y', strtotime($paiement['date_paiement'])) ?></td>
                                <td><?= htmlspecialchars($paiement['libelle_frais'] ?? 'Paiement') ?></td>
                                <td><?= number_format($paiement['montant_paye'], 2, ',', ' ') ?> €</td>
                                <td><?= htmlspecialchars($paiement['mode_paiement'] ?? '') ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php else: ?>
                <div class="text-muted small mt-2">
                    <i class="fas fa-info-circle"></i> Aucun paiement enregistré.
                </div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="text-center py-4 text-muted">
                <i class="fas fa-users" style="font-size: 2rem; color: var(--gray);"></i>
                <p class="mt-2 mb-0">Aucun enfant scolarisé</p>
            </div>
        <?php endif; ?>
    </div>

    <!-- ===== RÉSULTATS SCOLAIRES (conservé) ===== -->
    <div class="widget">
        <div class="widget-header">
            <h6><i class="fas fa-chart-bar" style="color: var(--primary);"></i> Résultats scolaires de mes enfants</h6>
        </div>
        
        <?php if(count($enfants) > 0): ?>
            <?php foreach($enfants as $enfant): ?>
            <div class="enfant-card">
                <div class="header">
                    <div class="info">
                        <div class="avatar">
                            <?= strtoupper(substr($enfant['prenom'], 0, 1) . substr($enfant['nom'], 0, 1)) ?>
                        </div>
                        <div>
                            <strong><?= htmlspecialchars($enfant['prenom'] . ' ' . $enfant['nom']) ?></strong>
                            <div style="font-size: 0.85rem; color: var(--gray);">
                                <?= htmlspecialchars($enfant['classe'] ?? 'Classe non définie') ?>
                            </div>
                        </div>
                    </div>
                    <div class="moyenne">
                        <div class="moyenne-value"><?= $enfant['moyenne_generale'] ?? '--' ?>/20</div>
                        <div class="moyenne-label">Moyenne générale</div>
                    </div>
                </div>
                
                <?php if(isset($notes_enfants[$enfant['id_eleve']]) && count($notes_enfants[$enfant['id_eleve']]) > 0): ?>
                <div class="table-responsive">
                    <table class="table table-hover align-middle">
                        <thead>
                            <tr>
                                <th>Évaluation</th>
                                <th>Matière</th>
                                <th>Note</th>
                                <th>Date</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach($notes_enfants[$enfant['id_eleve']] as $note): ?>
                            <tr>
                                <td><?= htmlspecialchars($note['evaluation']) ?></td>
                                <td><?= htmlspecialchars($note['matiere']) ?></td>
                                <td>
                                    <span class="badge <?= $note['note'] >= 10 ? 'bg-success' : 'bg-danger' ?>">
                                        <?= number_format($note['note'], 2) ?>/20
                                    </span>
                                </td>
                                <td><?= date('d/m/Y', strtotime($note['date_evaluation'])) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php else: ?>
                <div class="text-center py-3 text-muted">
                    <i class="fas fa-clipboard-list" style="font-size: 1.5rem; color: var(--gray);"></i>
                    <p class="mt-2 mb-0">Aucune note disponible</p>
                </div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="text-center py-4 text-muted">
                <i class="fas fa-users" style="font-size: 2rem; color: var(--gray);"></i>
                <p class="mt-2 mb-0">Aucun enfant scolarisé</p>
                <p class="mt-2 text-muted small" style="font-size:0.8rem;">
                    Parent ID: <?= $user_id ?> 
                    (Vérifiez la table eleves_parents)
                </p>
            </div>
        <?php endif; ?>
    </div>

    <!-- Footer -->
    <div class="text-center text-muted mt-4" style="font-size:0.8rem; border-top:1px solid #e9ecef; padding-top:20px;">
        &copy; <?= date('Y') ?> Centre Scolaire Henri Asnath - Tous droits réservés
    </div>
</main>

<!-- ===== SCRIPTS ===== -->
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