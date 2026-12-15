<?php
// ========================================
// TABLEAU DE BORD DU GESTIONNAIRE
// ========================================

session_start();

// Vérifier l'accès - Rôles autorisés : GESTIONNAIRE, CAISSE, COMPTABLE
if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

$roles_autorises = ['GESTIONNAIRE', 'CAISSE', 'COMPTABLE'];
if (!in_array($_SESSION['role_nom'] ?? '', $roles_autorises)) {
    header('Location: acces_refuse.php');
    exit;
}

require_once 'database.php';

// Récupérer les infos de l'utilisateur
$user_id = (int)$_SESSION['user_id'];
$user_name = ($_SESSION['prenom'] ?? '') . ' ' . ($_SESSION['nom'] ?? 'Gestionnaire');
$user_role = $_SESSION['role_nom'] ?? 'GESTIONNAIRE';

// ============================================================
// 1. STATISTIQUES DES PAIEMENTS
// ============================================================

// Enseignants actifs (à payer) - Utilisation de colonnes existantes
$teachersToPay = $pdo->query("
    SELECT 
        e.id_enseignant as enseignant_id,
        e.matricule as code_enseignant,
        e.prenom,
        e.nom,
        e.specialite as matiere,
        0 as montant_a_payer
    FROM enseignants e
    WHERE e.actif = 1
    LIMIT 10
")->fetchAll();

// Total des enseignants actifs
$totalTeachers = (int)$pdo->query("SELECT COUNT(*) FROM enseignants WHERE actif = 1")->fetchColumn();

// Enseignants déjà payés (ce mois-ci)
$paidCount = (int)$pdo->query("
    SELECT COUNT(DISTINCT enseignant_id) 
    FROM decaissements_salaires 
    WHERE statut_paiement = 'décaissé'
    AND MONTH(date_paiement) = MONTH(CURDATE())
    AND YEAR(date_paiement) = YEAR(CURDATE())
")->fetchColumn();

// Enseignants en attente
$pendingCount = (int)$pdo->query("
    SELECT COUNT(*) 
    FROM enseignants e
    WHERE e.actif = 1
    AND NOT EXISTS (
        SELECT 1 FROM decaissements_salaires d 
        WHERE d.enseignant_id = e.id_enseignant
        AND d.statut_paiement = 'décaissé'
        AND MONTH(d.date_paiement) = MONTH(CURDATE())
        AND YEAR(d.date_paiement) = YEAR(CURDATE())
    )
")->fetchColumn();

// Montant total à payer
$totalPending = 0;
try {
    $totalPending = (float)$pdo->query("
        SELECT COALESCE(SUM(e.salaire), 0) 
        FROM enseignants e
        WHERE e.actif = 1
        AND NOT EXISTS (
            SELECT 1 FROM decaissements_salaires d 
            WHERE d.enseignant_id = e.id_enseignant
            AND d.statut_paiement = 'décaissé'
            AND MONTH(d.date_paiement) = MONTH(CURDATE())
            AND YEAR(d.date_paiement) = YEAR(CURDATE())
        )
    ")->fetchColumn();
} catch (PDOException $e) {
    try {
        $totalPending = (float)$pdo->query("
            SELECT COALESCE(SUM(e.salaire_base), 0) 
            FROM enseignants e
            WHERE e.actif = 1
            AND NOT EXISTS (
                SELECT 1 FROM decaissements_salaires d 
                WHERE d.enseignant_id = e.id_enseignant
                AND d.statut_paiement = 'décaissé'
                AND MONTH(d.date_paiement) = MONTH(CURDATE())
                AND YEAR(d.date_paiement) = YEAR(CURDATE())
            )
        ")->fetchColumn();
    } catch (PDOException $e2) {
        $totalPending = 0;
    }
}

// Montant total déjà décaissé
$totalDisbursed = (float)$pdo->query("
    SELECT COALESCE(SUM(montant_a_decaisser), 0) 
    FROM decaissements_salaires 
    WHERE statut_paiement = 'décaissé'
")->fetchColumn();

// Paiements aujourd'hui
$paidToday = (int)$pdo->query("
    SELECT COUNT(*) 
    FROM decaissements_salaires 
    WHERE DATE(date_paiement) = CURDATE()
    AND statut_paiement = 'décaissé'
")->fetchColumn();

// Montant payé aujourd'hui
$amountToday = (float)$pdo->query("
    SELECT COALESCE(SUM(montant_a_decaisser), 0) 
    FROM decaissements_salaires 
    WHERE DATE(date_paiement) = CURDATE()
    AND statut_paiement = 'décaissé'
")->fetchColumn();

// ============================================================
// 2. STATISTIQUES DES CAISSES
// ============================================================
try {
    $totalCaisses = (int)$pdo->query("SELECT COUNT(*) FROM caisses")->fetchColumn();
    $caissesActives = (int)$pdo->query("SELECT COUNT(*) FROM caisses WHERE actif = 1")->fetchColumn();
    $totalSolde = (float)$pdo->query("SELECT COALESCE(SUM(solde_actuel),0) FROM caisses WHERE actif = 1")->fetchColumn();
} catch (PDOException $e) {
    $totalCaisses = 0;
    $caissesActives = 0;
    $totalSolde = 0;
}

// ============================================================
// 3. SOLDE DE CAISSE
// ============================================================
try {
    $cashBalance = (float)$pdo->query("
        SELECT COALESCE(SUM(montant), 0) 
        FROM mouvements_caisse 
        WHERE statut = 'complete'
    ")->fetchColumn();
} catch (PDOException $e) {
    $cashBalance = 0;
}

// ============================================================
// 4. RAPPORTS DAF
// ============================================================
try {
    $dafReports = $pdo->query("
        SELECT 
            r.*, 
            u.nom as cree_par_nom,
            CASE WHEN r.lu_par IS NOT NULL THEN 1 ELSE 0 END as is_read
        FROM rapports_daf r
        LEFT JOIN utilisateurs u ON r.cree_par = u.id_utilisateur
        ORDER BY r.date_creation DESC
        LIMIT 5
    ")->fetchAll();
} catch (PDOException $e) {
    $dafReports = [];
}

try {
    $unreadReports = (int)$pdo->query("
        SELECT COUNT(*) FROM rapports_daf WHERE lu_par IS NULL
    ")->fetchColumn();
} catch (PDOException $e) {
    $unreadReports = 0;
}

// ============================================================
// 5. DERNIÈRES INSCRIPTIONS
// ============================================================
try {
    $recentEnrollments = $pdo->query("
        SELECT 
            e.id_eleve as id,
            e.matricule,
            e.prenom,
            e.nom,
            e.date_inscription,
            e.photo,
            c.nom as classe_nom
        FROM eleves e
        LEFT JOIN classes c ON e.id_classe = c.id_classe
        WHERE e.statut = 'ACTIF'
        ORDER BY e.date_inscription DESC
        LIMIT 5
    ")->fetchAll();
} catch (PDOException $e) {
    $recentEnrollments = [];
}

// ============================================================
// 6. ACTIVITÉS RÉCENTES
// ============================================================
try {
    $stmt = $pdo->prepare("
        SELECT 
            ja.*, 
            u.nom as user_name,
            'system' as icon_class,
            'fa-circle' as icon,
            ja.date_creation
        FROM journaux_activites ja
        LEFT JOIN utilisateurs u ON ja.utilisateur_id = u.id_utilisateur
        WHERE ja.utilisateur_id = ?
        ORDER BY ja.date_creation DESC
        LIMIT 10
    ");
    $stmt->execute([$user_id]);
    $recentActivities = $stmt->fetchAll();
} catch (PDOException $e) {
    $recentActivities = [];
}

if (empty($recentActivities)) {
    $recentActivities = [
        [
            'details' => 'Bienvenue sur votre tableau de bord',
            'action' => 'connexion',
            'date_creation' => date('Y-m-d H:i:s'),
            'icon' => 'fa-user-check',
            'icon_class' => 'system',
            'user_name' => $user_name
        ]
    ];
}

// ============================================================
// 7. DONNÉES POUR LE GRAPHIQUE (30 jours)
// ============================================================
$chartData = ['labels' => [], 'amounts' => [], 'counts' => []];
for ($i = 29; $i >= 0; $i--) {
    $date = date('Y-m-d', strtotime("-$i days"));
    $chartData['labels'][] = date('d/m', strtotime($date));
    
    try {
        $stmt = $pdo->prepare("
            SELECT COALESCE(SUM(montant_a_decaisser), 0) 
            FROM decaissements_salaires 
            WHERE DATE(date_paiement) = ?
            AND statut_paiement = 'décaissé'
        ");
        $stmt->execute([$date]);
        $chartData['amounts'][] = (float)$stmt->fetchColumn() ?: 0;
    } catch (PDOException $e) {
        $chartData['amounts'][] = 0;
    }
    
    try {
        $stmt = $pdo->prepare("
            SELECT COUNT(*) 
            FROM decaissements_salaires 
            WHERE DATE(date_paiement) = ?
            AND statut_paiement = 'décaissé'
        ");
        $stmt->execute([$date]);
        $chartData['counts'][] = (int)$stmt->fetchColumn() ?: 0;
    } catch (PDOException $e) {
        $chartData['counts'][] = 0;
    }
}

// ============================================================
// 8. ALERTES
// ============================================================
$alerts = [];

if ($pendingCount > 0) {
    $alerts[] = [
        'type' => 'info',
        'icon' => 'fa-chalkboard-teacher',
        'message' => "$pendingCount enseignant(s) à payer ce mois",
        'link' => 'gestionnaire_paiements.php'
    ];
}

if ($cashBalance < 100000) {
    $alerts[] = [
        'type' => 'danger',
        'icon' => 'fa-coins',
        'message' => 'Solde de caisse bas (' . number_format($cashBalance, 0, ',', ' ') . ' FCFA)',
        'link' => 'gestionnaire_caisses.php'
    ];
}

try {
    $unconfirmed = (int)$pdo->query("
        SELECT COUNT(*) 
        FROM decaissements_salaires 
        WHERE daf_confirme = 0
        AND statut_paiement = 'décaissé'
    ")->fetchColumn();
    if ($unconfirmed > 0) {
        $alerts[] = [
            'type' => 'warning',
            'icon' => 'fa-clock',
            'message' => "$unconfirmed décaissement(s) en attente de validation DAF",
            'link' => 'gestionnaire_paiements.php'
        ];
    }
} catch (PDOException $e) {}

if ($unreadReports > 0) {
    $alerts[] = [
        'type' => 'info',
        'icon' => 'fa-file-alt',
        'message' => "$unreadReports nouveau(x) rapport(s) DAF disponible(s)",
        'link' => 'gestionnaire_rapports.php'
    ];
}

// ============================================================
// 9. NOTIFICATIONS
// ============================================================
try {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE id_destinataire = ? AND lu = 0");
    $stmt->execute([$user_id]);
    $totalNotifications = (int)$stmt->fetchColumn();
} catch (PDOException $e) {
    $totalNotifications = 0;
}

// ============================================================
// 10. STATISTIQUES DE PAIEMENT
// ============================================================
$paymentStats = [
    'teachers_to_pay' => count($teachersToPay),
    'pending_count' => $pendingCount ?: 0,
    'paid_count' => $paidCount ?: 0,
    'total_teachers' => $totalTeachers ?: 0,
    'payment_progress' => ($totalTeachers > 0) ? round((($paidCount ?: 0) / $totalTeachers) * 100) : 0,
    'total_amount_pending' => $totalPending ?: 0,
    'total_amount_disbursed' => $totalDisbursed ?: 0,
    'paid_today' => $paidToday ?: 0,
    'total_amount_today' => $amountToday ?: 0
];

// ============================================================
// FONCTION TIMEAGO
// ============================================================
function timeAgo($timestamp) {
    if (empty($timestamp)) return 'à l\'instant';
    
    $time = strtotime($timestamp);
    $diff = time() - $time;
    
    if ($diff < 60) return 'à l\'instant';
    if ($diff < 3600) return "il y a " . floor($diff / 60) . " minute" . (floor($diff / 60) > 1 ? 's' : '');
    if ($diff < 86400) return "il y a " . floor($diff / 3600) . " heure" . (floor($diff / 3600) > 1 ? 's' : '');
    if ($diff < 604800) return "il y a " . floor($diff / 86400) . " jour" . (floor($diff / 86400) > 1 ? 's' : '');
    if ($diff < 2592000) return "il y a " . floor($diff / 604800) . " semaine" . (floor($diff / 604800) > 1 ? 's' : '');
    return date('d/m/Y', $time);
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tableau de bord - Gestionnaire | Centre Scolaire Henri Asnath</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@400;700;900&family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    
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
        
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { display: flex; background: #F1F5F9; color: var(--text); min-height: 100vh; font-family: 'Inter', 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }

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
            box-shadow: 4px 0 20px rgba(10,26,47,0.5); 
            z-index: 100;
            transition: all 0.3s ease;
        }
        .sidebar.collapsed { width: 70px; }
        .sidebar.collapsed .sidebar-header .logo span,
        .sidebar.collapsed .sidebar-header .school-name,
        .sidebar.collapsed .user-details,
        .sidebar.collapsed .sidebar-menu span,
        .sidebar.collapsed .sidebar-footer .date-time span,
        .sidebar.collapsed .menu-item .badge { display: none; }
        .sidebar.collapsed .sidebar-menu .menu-item a { justify-content: center; padding: 12px 0; }
        .sidebar.collapsed .sidebar-menu .menu-item a i { font-size: 20px; margin: 0; }

        .sidebar-header { 
            padding: 20px 15px; 
            border-bottom: 1px solid rgba(250,204,21,0.2); 
            flex-shrink: 0; 
            text-align: center;
        }
        .sidebar-header .logo { 
            display: flex; 
            align-items: center; 
            justify-content: center;
            gap: 12px; 
            margin-bottom: 10px;
        }
        .sidebar-header .logo img { 
            width: 50px; 
            height: 50px; 
            border-radius: 50%; 
            object-fit: cover; 
            border: 2px solid var(--gold);
        }
        .sidebar-header .logo span { 
            font-size: 18px; 
            font-weight: 800; 
            color: var(--white);
        }
        .sidebar-header .school-name {
            font-size: 11px;
            color: var(--gold);
            font-weight: 600;
            letter-spacing: 0.5px;
            display: block;
            margin-top: 4px;
            font-family: 'Playfair Display', serif;
        }
        
        .user-info { 
            display: flex; 
            align-items: center; 
            gap: 12px; 
            margin-top: 15px;
            padding: 10px 5px;
            background: rgba(255,255,255,0.05);
            border-radius: 10px;
        }
        .user-info .avatar { 
            width: 44px; 
            height: 44px; 
            background: rgba(255,255,255,0.1); 
            border-radius: 50%; 
            display: flex; 
            align-items: center; 
            justify-content: center; 
            font-size: 28px; 
            color: var(--blue-light); 
            flex-shrink: 0; 
            border: 2px solid var(--gold); 
        }
        .user-info .user-details { flex: 1; min-width: 0; text-align: left; }
        .user-info .user-name { font-weight: 600; font-size: 14px; display: block; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .user-info .user-role { font-size: 11px; color: rgba(255,255,255,0.7); display: block; }

        .sidebar-menu { flex: 1; padding: 15px 0; list-style: none; overflow-y: auto; overflow-x: hidden; }
        .sidebar-menu::-webkit-scrollbar { width: 4px; }
        .sidebar-menu::-webkit-scrollbar-thumb { background: rgba(255,255,255,0.2); border-radius: 4px; }
        .sidebar-menu .menu-item { margin: 2px 10px; border-radius: 8px; transition: all 0.3s; }
        .sidebar-menu .menu-item a { display: flex; align-items: center; gap: 14px; padding: 12px 15px; color: #94A3B8; text-decoration: none; border-radius: 8px; transition: all 0.3s; position: relative; white-space: nowrap; }
        .sidebar-menu .menu-item a i { font-size: 18px; width: 24px; text-align: center; flex-shrink: 0; }
        .sidebar-menu .menu-item a .badge { margin-left: auto; background: var(--danger); color: #fff; font-size: 11px; padding: 2px 8px; border-radius: 20px; flex-shrink: 0; }
        .sidebar-menu .menu-item a .badge.badge-info { background: var(--blue-light); }
        .sidebar-menu .menu-item:hover a { background: rgba(96,165,250,0.1); color: var(--blue-light); }
        .sidebar-menu .menu-item.active a { background: rgba(96,165,250,0.15); color: var(--blue-light); border-right: 3px solid var(--gold); }
        .sidebar-menu .menu-item.logout { margin-top: 20px; border-top: 1px solid rgba(255,255,255,0.08); padding-top: 15px; }
        .sidebar-menu .menu-item.logout a { color: #f5576c; }
        .sidebar-menu .menu-item.logout a:hover { background: rgba(245,87,108,0.15); }

        .sidebar-footer { padding: 15px 20px; border-top: 1px solid rgba(255,255,255,0.08); font-size: 13px; color: rgba(255,255,255,0.5); flex-shrink: 0; }
        .sidebar-footer .date-time { display: flex; align-items: center; gap: 10px; padding: 4px 0; }
        .sidebar-footer .date-time i { width: 16px; text-align: center; }

        /* ===== MAIN CONTENT ===== */
        .main-content { margin-left: var(--sidebar-width); flex: 1; padding: 25px 30px; min-height: 100vh; transition: all 0.3s ease; }
        .main-content.expanded { margin-left: 70px; }

        /* ===== HEADER ===== */
        .main-header { 
            background: var(--white); 
            padding: 15px 25px; 
            display: flex; 
            align-items: center; 
            justify-content: space-between; 
            box-shadow: var(--shadow); 
            border-radius: var(--radius); 
            border: 1px solid var(--surface); 
            border-bottom: 3px solid var(--gold);
            margin-bottom: 25px; 
            flex-wrap: wrap; 
            gap: 10px; 
        }
        .header-left { display: flex; align-items: center; gap: 20px; }
        .header-left .toggle-sidebar { background: none; border: none; font-size: 22px; color: var(--text); cursor: pointer; padding: 5px; transition: all 0.3s; }
        .header-left .toggle-sidebar:hover { color: var(--blue-light); }
        .header-left h1 { 
            font-size: 22px; 
            font-weight: 700; 
            margin: 0; 
            color: var(--primary); 
            display: flex; 
            align-items: center; 
            gap: 12px; 
        }
        .header-left h1 i { color: var(--gold); }
        .header-left .school-header {
            font-size: 13px;
            color: var(--text-light);
            font-weight: 400;
            font-family: 'Playfair Display', serif;
        }
        .header-left .school-header i {
            color: var(--gold);
            font-size: 12px;
        }
        
        .header-right { display: flex; align-items: center; gap: 20px; }
        .header-right .notifications { position: relative; font-size: 22px; color: var(--text-light); cursor: pointer; transition: all 0.3s; }
        .header-right .notifications:hover { color: var(--blue-light); }
        .header-right .notifications .notification-badge { position: absolute; top: -6px; right: -8px; background: var(--danger); color: #fff; font-size: 10px; padding: 2px 7px; border-radius: 20px; font-weight: 600; animation: pulse 2s infinite; }
        @keyframes pulse { 0%, 100% { transform: scale(1); } 50% { transform: scale(1.1); } }
        
        .header-right .search-bar { position: relative; }
        .header-right .search-bar input { padding: 8px 35px 8px 15px; border: 2px solid var(--surface); border-radius: 20px; font-size: 14px; width: 220px; transition: all 0.3s; background: #F8FAFC; }
        .header-right .search-bar input:focus { outline: none; border-color: var(--blue-light); width: 280px; background: var(--white); box-shadow: 0 0 0 4px rgba(96,165,250,0.1); }
        .header-right .search-bar i { position: absolute; right: 12px; top: 50%; transform: translateY(-50%); color: #999; }

        /* ===== ALERTS ===== */
        .alerts-container { display: flex; flex-direction: column; gap: 10px; margin-bottom: 20px; }
        .alert { padding: 14px 20px; border-radius: var(--radius); display: flex; align-items: center; gap: 12px; animation: slideDown 0.5s ease; }
        @keyframes slideDown { from { opacity: 0; transform: translateY(-20px); } to { opacity: 1; transform: translateY(0); } }
        .alert .alert-icon { font-size: 22px; color: rgba(255,255,255,0.9); flex-shrink: 0; }
        .alert .alert-content { flex: 1; display: flex; align-items: center; gap: 15px; flex-wrap: wrap; }
        .alert .alert-message { font-weight: 500; }
        .alert .alert-link { color: rgba(255,255,255,0.9); text-decoration: underline; font-weight: 500; }
        .alert .alert-link:hover { color: #fff; }
        .alert .btn-close { filter: brightness(0) invert(1); }
        
        .alert-success { background: linear-gradient(135deg, var(--success), #20c997); color: #fff; }
        .alert-danger { background: linear-gradient(135deg, var(--danger), #e74a3b); color: #fff; }
        .alert-warning { background: linear-gradient(135deg, var(--warning), #fd7e14); color: #333; }
        .alert-info { background: linear-gradient(135deg, var(--blue-light), #4facfe); color: #fff; }

        /* ===== KPI CARDS ===== */
        .kpi-section { margin-bottom: 20px; }
        .kpi-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 20px; }
        .kpi-card { background: var(--white); border-radius: var(--radius); padding: 20px; display: flex; align-items: center; gap: 18px; box-shadow: var(--shadow); border: 1px solid var(--surface); border-top: 3px solid var(--gold); transition: all 0.3s; cursor: pointer; }
        .kpi-card:hover { transform: translateY(-5px); box-shadow: 0 8px 30px rgba(10,26,47,0.12); }
        .kpi-icon-wrapper .kpi-icon { width: 56px; height: 56px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 26px; color: #fff; transition: all 0.3s; border: 1px solid var(--blue-light); }
        .kpi-card:hover .kpi-icon { transform: scale(1.05); }
        .kpi-content { flex: 1; min-width: 0; }
        .kpi-content .kpi-number { font-size: 26px; font-weight: 700; margin: 0; line-height: 1.2; color: var(--primary); }
        .kpi-content .kpi-number.text-danger { color: var(--danger); }
        .kpi-content .kpi-label { font-size: 14px; color: var(--text-light); margin: 2px 0 8px 0; }
        .kpi-content .kpi-sub { font-size: 12px; color: var(--text-light); }
        .kpi-content .badge { font-size: 12px; padding: 4px 12px; }
        .kpi-progress { width: 100%; height: 4px; background: var(--surface); border-radius: 4px; margin: 8px 0; overflow: hidden; }
        .kpi-progress .progress-bar { height: 100%; border-radius: 4px; transition: width 0.6s ease; }

        /* ===== DASHBOARD GRID ===== */
        .dashboard-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-bottom: 20px; }

        /* ===== CARDS ===== */
        .card { background: var(--white); border-radius: var(--radius); box-shadow: var(--shadow); overflow: hidden; border: 1px solid var(--surface); transition: all 0.3s; }
        .card:hover { box-shadow: 0 8px 30px rgba(10,26,47,0.12); }
        .card-header { padding: 16px 20px; border-bottom: 1px solid var(--surface); display: flex; align-items: center; justify-content: space-between; background: #F8FAFC; }
        .card-header h3 { font-size: 15px; font-weight: 600; margin: 0; display: flex; align-items: center; gap: 10px; color: var(--primary); }
        .card-header h3 i { color: var(--blue-light); }
        .card-header .btn-link { font-size: 13px; color: var(--blue-light); text-decoration: none; font-weight: 500; }
        .card-header .btn-link:hover { text-decoration: underline; }
        .card-header .form-select-sm { padding: 4px 12px; border: 2px solid var(--surface); border-radius: 8px; font-size: 12px; background: var(--white); }
        .card-body { padding: 20px; }
        .card-body.p-0 { padding: 0; }

        /* ===== REPORT LIST ===== */
        .report-list { display: flex; flex-direction: column; gap: 12px; }
        .report-item { display: flex; align-items: flex-start; gap: 15px; padding: 12px; background: var(--surface); border-radius: 8px; border-left: 3px solid transparent; transition: all 0.3s; }
        .report-item.unread { background: #DBEAFE; border-left-color: var(--blue-light); }
        .report-item:hover { background: #CBD5E1; }
        .report-item .report-icon { font-size: 28px; color: var(--danger); flex-shrink: 0; }
        .report-content { flex: 1; min-width: 0; }
        .report-content .report-title { font-weight: 600; margin-bottom: 4px; display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
        .report-content .report-meta { font-size: 12px; color: var(--text-light); display: flex; gap: 15px; flex-wrap: wrap; margin-bottom: 6px; }
        .report-content .report-meta i { margin-right: 4px; }
        .report-content .report-stats { font-size: 13px; display: flex; gap: 15px; color: var(--text); flex-wrap: wrap; }
        .report-item .report-action { flex-shrink: 0; }
        .report-item .report-action .btn { font-size: 13px; padding: 4px 12px; }

        /* ===== STUDENT LIST ===== */
        .student-list { display: flex; flex-direction: column; gap: 10px; }
        .student-item { display: flex; align-items: center; gap: 15px; padding: 10px 12px; background: var(--surface); border-radius: 8px; transition: all 0.3s; }
        .student-item:hover { background: #CBD5E1; }
        .student-item .student-avatar { width: 40px; height: 40px; border-radius: 50%; background: #CBD5E1; display: flex; align-items: center; justify-content: center; font-size: 28px; color: var(--text-light); overflow: hidden; flex-shrink: 0; }
        .student-item .student-avatar i { color: var(--secondary); }
        .student-item .student-avatar img { width: 100%; height: 100%; object-fit: cover; }
        .student-item .student-info { flex: 1; min-width: 0; }
        .student-item .student-info .student-name { font-weight: 600; color: var(--primary); }
        .student-item .student-info .student-details { font-size: 12px; color: var(--text-light); display: flex; gap: 15px; flex-wrap: wrap; }
        .student-item .student-date { font-size: 12px; color: var(--text-light); flex-shrink: 0; }

        /* ===== ACTIVITY TIMELINE ===== */
        .activity-timeline { padding: 0; }
        .activity-item { display: flex; gap: 15px; padding: 12px 20px; border-bottom: 1px solid var(--surface); transition: all 0.3s; }
        .activity-item:last-child { border-bottom: none; }
        .activity-item:hover { background: #F8FAFC; }
        .activity-item .activity-icon { width: 36px; height: 36px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 16px; color: #fff; flex-shrink: 0; }
        .activity-item .activity-icon.payment { background: var(--success); }
        .activity-item .activity-icon.enrollment { background: var(--secondary); }
        .activity-item .activity-icon.inventory { background: var(--warning); color: #333; }
        .activity-item .activity-icon.report { background: #8B5CF6; }
        .activity-item .activity-icon.system { background: var(--blue-light); }
        .activity-item .activity-icon.salary { background: var(--danger); }
        .activity-item .activity-content { flex: 1; min-width: 0; }
        .activity-item .activity-content .activity-text { font-size: 14px; color: var(--text); }
        .activity-item .activity-content .activity-time { font-size: 12px; color: var(--text-light); }

        /* ===== QUICK ACTIONS ===== */
        .quick-actions-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; }
        .quick-action { display: flex; flex-direction: column; align-items: center; gap: 8px; padding: 16px 10px; background: var(--surface); border-radius: 10px; text-decoration: none; color: var(--text); transition: all 0.3s; text-align: center; }
        .quick-action:hover { background: #CBD5E1; transform: translateY(-3px); box-shadow: 0 4px 15px rgba(10,26,47,0.1); color: var(--primary); }
        .quick-action i { font-size: 28px; }
        .quick-action span { font-size: 13px; font-weight: 500; }

        /* ===== TABLE ===== */
        .table { margin: 0; font-size: 14px; }
        .table thead th { background: var(--primary); color: var(--white); border-bottom: 2px solid var(--gold); font-weight: 600; font-size: 12px; text-transform: uppercase; letter-spacing: 0.5px; padding: 12px 16px; white-space: nowrap; }
        .table tbody td { padding: 12px 16px; vertical-align: middle; border-bottom: 1px solid var(--surface); }
        .table tbody tr:hover { background: #F8FAFC; }
        .table .badge { font-size: 11px; padding: 4px 12px; border-radius: 20px; font-weight: 600; }
        .badge-success { background: #D1FAE5; color: #065F46; }
        .badge-danger { background: #FEE2E2; color: #991B1B; }
        .badge-warning { background: #FEF3C7; color: #92400E; }
        .badge-info { background: #DBEAFE; color: var(--secondary); }
        .badge-primary { background: var(--secondary); color: var(--white); }

        /* ===== BUTTONS ===== */
        .btn { padding: 8px 18px; border: none; border-radius: 8px; cursor: pointer; font-weight: 600; text-decoration: none; display: inline-flex; align-items: center; gap: 8px; font-size: 13px; transition: all 0.3s; }
        .btn:hover { transform: translateY(-2px); opacity: 0.9; }
        .btn-success { background: var(--success); color: var(--white); }
        .btn-primary { background: var(--secondary); color: var(--white); }
        .btn-sm { padding: 4px 12px; font-size: 12px; }

        /* ===== EMPTY STATE ===== */
        .empty-state { text-align: center; padding: 40px 20px; color: var(--text-light); }
        .empty-state i { font-size: 48px; color: var(--blue-light); margin-bottom: 10px; }

        /* ===== FOOTER ===== */
        .main-footer { padding: 20px 0; margin-top: 20px; border-top: 1px solid var(--surface); }
        .footer-content { display: flex; justify-content: space-between; align-items: center; font-size: 13px; color: var(--text-light); flex-wrap: wrap; gap: 10px; }
        .footer-content .footer-school {
            font-family: 'Playfair Display', serif;
            font-weight: 700;
            color: var(--secondary);
        }
        .footer-links { display: flex; gap: 20px; }
        .footer-links a { color: var(--text-light); text-decoration: none; transition: all 0.3s; }
        .footer-links a:hover { color: var(--blue-light); }

        /* ===== RESPONSIVE ===== */
        @media (max-width: 1200px) {
            .kpi-grid { grid-template-columns: repeat(2, 1fr); }
            .dashboard-grid { grid-template-columns: 1fr; }
        }
        @media (max-width: 768px) {
            .sidebar { transform: translateX(-100%); position: fixed; z-index: 200; width: 280px; }
            .sidebar.open { transform: translateX(0); }
            .main-content { margin-left: 0; padding: 15px; }
            .kpi-grid { grid-template-columns: 1fr 1fr; }
            .dashboard-grid { grid-template-columns: 1fr; gap: 15px; }
            .quick-actions-grid { grid-template-columns: repeat(2, 1fr); }
            .main-header { flex-direction: column; align-items: flex-start; gap: 10px; }
            .mobile-menu-btn { display: block !important; background: var(--primary); color: white; border: none; padding: 8px 12px; border-radius: 8px; font-size: 18px; cursor: pointer; }
            .header-left h1 { font-size: 18px; }
        }
        @media (max-width: 480px) {
            .kpi-grid { grid-template-columns: 1fr; }
            .quick-actions-grid { grid-template-columns: 1fr 1fr; gap: 8px; }
            .quick-action { padding: 12px 8px; font-size: 12px; }
            .quick-action i { font-size: 22px; }
        }
        .mobile-menu-btn { display: none; }
    </style>
</head>
<body>

    <!-- ======================================== -->
    <!-- SIDEBAR -->
    <!-- ======================================== -->
    <nav class="sidebar" id="sidebar">
        <div class="sidebar-header">
            <div class="logo">
                <img src="de.jpg" alt="Logo CSHA">
                <span>CSHA</span>
            </div>
            <span class="school-name">Centre Scolaire Henri Asnath</span>
            
            <div class="user-info">
                <div class="avatar">
                    <i class="fas fa-user-circle"></i>
                </div>
                <div class="user-details">
                    <span class="user-name"><?= htmlspecialchars($user_name) ?></span>
                    <span class="user-role"><?= htmlspecialchars($user_role) ?></span>
                </div>
            </div>
        </div>
        
        <ul class="sidebar-menu">
            <li class="menu-item active">
                <a href="gestionnaire_dashboard.php">
                    <i class="fas fa-th-large"></i>
                    <span>Tableau de bord</span>
                </a>
            </li>
            <li class="menu-item">
                <a href="gestionnaire_paiements.php">
                    <i class="fas fa-hand-holding-usd"></i>
                    <span>Paiements</span>
                    <?php if (!empty($paymentStats['pending_count']) && $paymentStats['pending_count'] > 0): ?>
                        <span class="badge"><?= $paymentStats['pending_count'] ?></span>
                    <?php endif; ?>
                </a>
            </li>
            <li class="menu-item">
                <a href="gestionnaire_caisses.php">
                    <i class="fas fa-cash-register"></i>
                    <span>Caisses</span>
                </a>
            </li>
            <li class="menu-item">
                <a href="gestionnaire_rapports.php">
                    <i class="fas fa-file-alt"></i>
                    <span>Rapports DAF</span>
                    <?php if (!empty($unreadReports) && $unreadReports > 0): ?>
                        <span class="badge badge-info"><?= $unreadReports ?></span>
                    <?php endif; ?>
                </a>
            </li>
            <li class="menu-item">
                <a href="gestionnaire_eleves.php">
                    <i class="fas fa-user-graduate"></i>
                    <span>Élèves</span>
                </a>
            </li>
            <li class="menu-item">
                <a href="gestionnaire_inventaire.php">
                    <i class="fas fa-boxes"></i>
                    <span>Inventaire</span>
                </a>
            </li>
            <li class="menu-item logout">
                <a href="logout.php">
                    <i class="fas fa-sign-out-alt"></i>
                    <span>Déconnexion</span>
                </a>
            </li>
        </ul>
        
        <div class="sidebar-footer">
            <div class="date-time">
                <i class="far fa-calendar-alt"></i>
                <span><?= date('d/m/Y') ?></span>
            </div>
            <div class="date-time">
                <i class="far fa-clock"></i>
                <span id="currentTime"><?= date('H:i:s') ?></span>
            </div>
        </div>
    </nav>

    <!-- ======================================== -->
    <!-- MAIN CONTENT -->
    <!-- ======================================== -->
    <main class="main-content" id="mainContent">
        <!-- Header -->
        <header class="main-header">
            <div class="header-left">
                <button class="toggle-sidebar" id="toggleSidebar">
                    <i class="fas fa-bars"></i>
                </button>
                <div>
                    <h1>
                        <i class="fas fa-th-large"></i> 
                        Tableau de bord
                    </h1>
                    <div class="school-header">
                        <i class="fas fa-school"></i> Centre Scolaire Henri Asnath
                    </div>
                </div>
            </div>
            <div class="header-right">
                <div class="notifications" title="Notifications">
                    <i class="fas fa-bell"></i>
                    <?php if (!empty($totalNotifications) && $totalNotifications > 0): ?>
                        <span class="notification-badge"><?= $totalNotifications ?></span>
                    <?php endif; ?>
                </div>
                <div class="search-bar">
                    <input type="text" placeholder="Rechercher...">
                    <i class="fas fa-search"></i>
                </div>
            </div>
        </header>

        <!-- ======================================== -->
        <!-- ALERTES -->
        <!-- ======================================== -->
        <?php if (!empty($alerts)): ?>
        <div class="alerts-container">
            <?php foreach ($alerts as $alert): ?>
            <div class="alert alert-<?= $alert['type'] === 'danger' ? 'danger' : ($alert['type'] === 'warning' ? 'warning' : 'info') ?> alert-dismissible fade show" role="alert">
                <div class="alert-icon">
                    <i class="fas <?= $alert['icon'] ?? 'fa-info-circle' ?>"></i>
                </div>
                <div class="alert-content">
                    <span class="alert-message"><?= htmlspecialchars($alert['message']) ?></span>
                    <?php if (!empty($alert['link']) && $alert['link'] !== '#'): ?>
                        <a href="<?= $alert['link'] ?>" class="alert-link">Voir détails →</a>
                    <?php endif; ?>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <!-- ======================================== -->
        <!-- KPI CARDS -->
        <!-- ======================================== -->
        <section class="kpi-section fade-in">
            <div class="kpi-grid">
                <!-- Carte 1: Enseignants à payer -->
                <div class="kpi-card" onclick="window.location='gestionnaire_paiements.php'">
                    <div class="kpi-icon-wrapper">
                        <div class="kpi-icon" style="background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);">
                            <i class="fas fa-chalkboard-teacher"></i>
                        </div>
                    </div>
                    <div class="kpi-content">
                        <h3 class="kpi-number"><?= number_format($paymentStats['teachers_to_pay'] ?? 0) ?></h3>
                        <p class="kpi-label">Enseignants à payer</p>
                        <div class="kpi-progress">
                            <div class="progress-bar" style="width: <?= $paymentStats['payment_progress'] ?? 0 ?>%; background: #667eea;"></div>
                        </div>
                        <small class="kpi-sub"><?= number_format($paymentStats['paid_count'] ?? 0) ?> payés / <?= number_format($paymentStats['total_teachers'] ?? 0) ?> total</small>
                    </div>
                </div>

                <!-- Carte 2: Montant à décaisser -->
                <div class="kpi-card" onclick="window.location='gestionnaire_paiements.php'">
                    <div class="kpi-icon-wrapper">
                        <div class="kpi-icon" style="background: linear-gradient(135deg, #f093fb 0%, #f5576c 100%);">
                            <i class="fas fa-money-bill-wave"></i>
                        </div>
                    </div>
                    <div class="kpi-content">
                        <h3 class="kpi-number"><?= number_format($paymentStats['total_amount_pending'] ?? 0, 0, ',', ' ') ?> FCFA</h3>
                        <p class="kpi-label">Montant à décaisser</p>
                        <small class="kpi-sub"><?= number_format($paymentStats['total_amount_disbursed'] ?? 0, 0, ',', ' ') ?> FCFA déjà décaissés</small>
                    </div>
                </div>

                <!-- Carte 3: Solde de caisse -->
                <div class="kpi-card" onclick="window.location='gestionnaire_caisses.php'">
                    <div class="kpi-icon-wrapper">
                        <div class="kpi-icon" style="background: linear-gradient(135deg, #4facfe 0%, #00f2fe 100%);">
                            <i class="fas fa-coins"></i>
                        </div>
                    </div>
                    <div class="kpi-content">
                        <h3 class="kpi-number <?= ($cashBalance ?? 0) < 100000 ? 'text-danger' : '' ?>">
                            <?= number_format($cashBalance ?? 0, 0, ',', ' ') ?> FCFA
                        </h3>
                        <p class="kpi-label">Solde de caisse</p>
                        <?php if (($cashBalance ?? 0) < 100000): ?>
                            <span class="badge badge-danger">⚠️ Solde bas</span>
                        <?php else: ?>
                            <span class="badge badge-success">✅ Suffisant</span>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Carte 4: Paiements aujourd'hui -->
                <div class="kpi-card" onclick="window.location='gestionnaire_paiements.php'">
                    <div class="kpi-icon-wrapper">
                        <div class="kpi-icon" style="background: linear-gradient(135deg, #fa709a 0%, #fee140 100%);">
                            <i class="fas fa-check-double"></i>
                        </div>
                    </div>
                    <div class="kpi-content">
                        <h3 class="kpi-number"><?= number_format($paymentStats['paid_today'] ?? 0) ?></h3>
                        <p class="kpi-label">Paiements aujourd'hui</p>
                        <small class="kpi-sub"><?= number_format($paymentStats['total_amount_today'] ?? 0, 0, ',', ' ') ?> FCFA décaissés</small>
                    </div>
                </div>
            </div>
        </section>

        <!-- ======================================== -->
        <!-- RAPPORTS DAF & ACTIVITÉS RÉCENTES -->
        <!-- ======================================== -->
        <section class="dashboard-grid">
            <!-- Colonne gauche: Rapports DAF -->
            <div class="col-left">
                <div class="card fade-in">
                    <div class="card-header">
                        <h3><i class="fas fa-file-alt"></i> Derniers rapports DAF</h3>
                        <a href="gestionnaire_rapports.php" class="btn-link">Voir tous →</a>
                    </div>
                    <div class="card-body">
                        <?php if (!empty($dafReports)): ?>
                            <div class="report-list">
                                <?php foreach ($dafReports as $report): ?>
                                <div class="report-item <?= empty($report['is_read']) ? 'unread' : '' ?>">
                                    <div class="report-icon">
                                        <i class="fas fa-file-pdf"></i>
                                    </div>
                                    <div class="report-content">
                                        <div class="report-title">
                                            <?= htmlspecialchars($report['resume'] ?? 'Rapport DAF') ?>
                                            <?php if (empty($report['is_read'])): ?>
                                                <span class="badge badge-primary">Nouveau</span>
                                            <?php endif; ?>
                                        </div>
                                        <div class="report-meta">
                                            <span><i class="far fa-calendar-alt"></i> <?= date('d/m/Y', strtotime($report['date_rapport'] ?? 'now')) ?></span>
                                            <span><i class="far fa-user"></i> <?= htmlspecialchars($report['cree_par_nom'] ?? 'DAF') ?></span>
                                            <span class="badge badge-info"><?= ucfirst($report['type_rapport'] ?? 'quotidien') ?></span>
                                        </div>
                                        <div class="report-stats">
                                            <span>👨‍🎓 <?= number_format($report['nombre_eleves'] ?? 0) ?> élèves</span>
                                            <span>📊 <?= number_format($report['taux_presence'] ?? 0) ?>% présence</span>
                                        </div>
                                    </div>
                                    <div class="report-action">
                                        <a href="gestionnaire_rapport_detail.php?id=<?= $report['id_rapport'] ?? $report['id'] ?>" class="btn btn-primary btn-sm">
                                            <i class="fas fa-eye"></i> Voir
                                        </a>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <div class="empty-state">
                                <i class="fas fa-inbox"></i>
                                <p>Aucun rapport DAF disponible</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Élèves récents inscrits -->
                <div class="card mt-3 fade-in">
                    <div class="card-header">
                        <h3><i class="fas fa-user-graduate"></i> Dernières inscriptions</h3>
                        <a href="gestionnaire_eleves.php" class="btn-link">Voir tous →</a>
                    </div>
                    <div class="card-body">
                        <?php if (!empty($recentEnrollments)): ?>
                            <div class="student-list">
                                <?php foreach ($recentEnrollments as $student): ?>
                                <div class="student-item">
                                    <div class="student-avatar">
                                        <?php if (!empty($student['photo'])): ?>
                                            <img src="uploads/<?= htmlspecialchars($student['photo']) ?>" alt="Photo">
                                        <?php else: ?>
                                            <i class="fas fa-user-circle"></i>
                                        <?php endif; ?>
                                    </div>
                                    <div class="student-info">
                                        <div class="student-name"><?= htmlspecialchars(($student['prenom'] ?? '') . ' ' . ($student['nom'] ?? '')) ?></div>
                                        <div class="student-details">
                                            <span>Matricule: <?= htmlspecialchars($student['matricule'] ?? '') ?></span>
                                            <span>Classe: <?= htmlspecialchars($student['classe_nom'] ?? 'Non attribué') ?></span>
                                        </div>
                                    </div>
                                    <div class="student-date">
                                        <small><?= date('d/m/Y', strtotime($student['date_inscription'] ?? 'now')) ?></small>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <div class="empty-state">
                                <i class="fas fa-user-plus"></i>
                                <p>Aucune inscription récente</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Colonne droite: Graphique & Activités -->
            <div class="col-right">
                <!-- Graphique des paiements -->
                <div class="card fade-in">
                    <div class="card-header">
                        <h3><i class="fas fa-chart-bar"></i> Évolution des paiements</h3>
                        <div class="card-header-actions">
                            <select class="form-select form-select-sm" id="chartPeriod">
                                <option value="7">7 jours</option>
                                <option value="15">15 jours</option>
                                <option value="30" selected>30 jours</option>
                                <option value="90">3 mois</option>
                            </select>
                        </div>
                    </div>
                    <div class="card-body">
                        <canvas id="paymentChart" height="250"></canvas>
                    </div>
                </div>

                <!-- Activités récentes -->
                <div class="card mt-3 fade-in">
                    <div class="card-header">
                        <h3><i class="fas fa-history"></i> Activités récentes</h3>
                    </div>
                    <div class="card-body p-0">
                        <?php if (!empty($recentActivities)): ?>
                            <div class="activity-timeline">
                                <?php foreach ($recentActivities as $activity): ?>
                                <div class="activity-item">
                                    <div class="activity-icon <?= $activity['icon_class'] ?? 'system' ?>">
                                        <i class="fas <?= $activity['icon'] ?? 'fa-circle' ?>"></i>
                                    </div>
                                    <div class="activity-content">
                                        <div class="activity-text"><?= htmlspecialchars($activity['details'] ?? $activity['action'] ?? 'Action') ?></div>
                                        <div class="activity-time">
                                            <i class="far fa-clock"></i>
                                            <?= timeAgo($activity['date_creation'] ?? 'now') ?>
                                        </div>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <div class="empty-state">
                                <i class="fas fa-clock"></i>
                                <p>Aucune activité récente</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Actions rapides -->
                <div class="card mt-3 fade-in">
                    <div class="card-header">
                        <h3><i class="fas fa-bolt"></i> Actions rapides</h3>
                    </div>
                    <div class="card-body">
                        <div class="quick-actions-grid">
                            <a href="gestionnaire_paiements.php" class="quick-action">
                                <i class="fas fa-hand-holding-usd" style="color: var(--success);"></i>
                                <span>Payer enseignants</span>
                            </a>
                            <a href="gestionnaire_inscription.php" class="quick-action">
                                <i class="fas fa-user-plus" style="color: var(--secondary);"></i>
                                <span>Inscrire élève</span>
                            </a>
                            <a href="gestionnaire_inventaire.php" class="quick-action">
                                <i class="fas fa-boxes" style="color: var(--warning);"></i>
                                <span>Inventaire</span>
                            </a>
                            <a href="gestionnaire_caisses.php" class="quick-action">
                                <i class="fas fa-wallet" style="color: var(--blue-light);"></i>
                                <span>Gérer caisses</span>
                            </a>
                            <a href="gestionnaire_rapports.php" class="quick-action">
                                <i class="fas fa-file-alt" style="color: #8B5CF6;"></i>
                                <span>Consulter rapports</span>
                            </a>
                            <a href="gestionnaire_listes_paiement.php" class="quick-action">
                                <i class="fas fa-list" style="color: var(--danger);"></i>
                                <span>Listes de paiement</span>
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- ======================================== -->
        <!-- LISTE DES ENSEIGNANTS À PAYER (RÉSUMÉ) -->
        <!-- ======================================== -->
        <?php if (!empty($teachersToPay)): ?>
        <section class="card mt-3 fade-in" style="margin: 0 30px 20px;">
            <div class="card-header">
                <h3><i class="fas fa-chalkboard-teacher"></i> Enseignants à payer - Liste active</h3>
                <a href="gestionnaire_paiements.php" class="btn btn-success btn-sm">
                    <i class="fas fa-arrow-right"></i> Payer maintenant
                </a>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead>
                            <tr>
                                <th>Code</th>
                                <th>Nom complet</th>
                                <th>Spécialité</th>
                                <th>Montant à payer</th>
                                <th>Statut</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($teachersToPay as $teacher): ?>
                            <tr>
                                <td><small><?= htmlspecialchars($teacher['code_enseignant'] ?? '') ?></small></td>
                                <td><?= htmlspecialchars(($teacher['prenom'] ?? '') . ' ' . ($teacher['nom'] ?? '')) ?></td>
                                <td><?= htmlspecialchars($teacher['matiere'] ?? '') ?></td>
                                <td><strong><?= number_format($teacher['montant_a_payer'] ?? 0, 0, ',', ' ') ?> FCFA</strong></td>
                                <td>
                                    <span class="badge badge-warning">En attente</span>
                                </td>
                                <td>
                                    <button class="btn btn-primary btn-sm" onclick="alert('Paiement à implémenter')">
                                        <i class="fas fa-hand-holding-usd"></i> Payer
                                    </button>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </section>
        <?php endif; ?>

        <!-- ======================================== -->
        <!-- FOOTER -->
        <!-- ======================================== -->
        <footer class="main-footer">
            <div class="footer-content">
                <p>
                    &copy; <?= date('Y') ?> 
                    <span class="footer-school">Centre Scolaire Henri Asnath</span> 
                    - Tous droits réservés
                </p>
                <div class="footer-links">
                    <a href="#"><i class="fas fa-question-circle"></i> Aide</a>
                    <a href="#"><i class="fas fa-headset"></i> Support</a>
                    <a href="#"><i class="fas fa-envelope"></i> Contact</a>
                </div>
            </div>
        </footer>
    </main>

    <!-- ======================================== -->
    <!-- SCRIPTS -->
    <!-- ======================================== -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script>
        // ========================================
        // 1. SIDEBAR TOGGLE
        // ========================================
        document.getElementById('toggleSidebar').addEventListener('click', function() {
            document.getElementById('sidebar').classList.toggle('collapsed');
            document.getElementById('mainContent').classList.toggle('expanded');
        });

        // Responsive: fermer la sidebar sur mobile
        if (window.innerWidth < 992) {
            document.getElementById('sidebar').classList.remove('collapsed');
            document.getElementById('mainContent').classList.remove('expanded');
        }

        // ========================================
        // 2. HORLOGE EN TEMPS RÉEL
        // ========================================
        function updateClock() {
            const now = new Date();
            const time = now.toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
            document.getElementById('currentTime').textContent = time;
        }
        setInterval(updateClock, 1000);
        updateClock();

        // ========================================
        // 3. GRAPHIQUE DES PAIEMENTS
        // ========================================
        const ctx = document.getElementById('paymentChart').getContext('2d');
        const paymentChart = new Chart(ctx, {
            type: 'bar',
            data: {
                labels: <?= json_encode($chartData['labels'] ?? []) ?>,
                datasets: [
                    {
                        label: 'Montant décaissé (FCFA)',
                        data: <?= json_encode($chartData['amounts'] ?? []) ?>,
                        backgroundColor: 'rgba(30, 58, 138, 0.8)',
                        borderColor: 'rgba(30, 58, 138, 1)',
                        borderWidth: 2,
                        borderRadius: 4,
                        yAxisID: 'y'
                    },
                    {
                        label: "Nombre d'enseignants payés",
                        data: <?= json_encode($chartData['counts'] ?? []) ?>,
                        backgroundColor: 'rgba(250, 204, 21, 0.8)',
                        borderColor: 'rgba(250, 204, 21, 1)',
                        borderWidth: 2,
                        borderRadius: 4,
                        yAxisID: 'y1'
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        display: true,
                        position: 'top',
                        labels: {
                            usePointStyle: true,
                            boxWidth: 10,
                            padding: 15
                        }
                    }
                },
                scales: {
                    y: {
                        beginAtZero: true,
                        position: 'left',
                        ticks: {
                            callback: function(value) {
                                if (value >= 1000000) {
                                    return (value / 1000000).toFixed(1) + 'M';
                                } else if (value >= 1000) {
                                    return (value / 1000).toFixed(0) + 'k';
                                }
                                return value;
                            }
                        }
                    },
                    y1: {
                        beginAtZero: true,
                        position: 'right',
                        grid: {
                            drawOnChartArea: false
                        },
                        ticks: {
                            stepSize: 1
                        }
                    },
                    x: {
                        grid: {
                            display: false
                        }
                    }
                }
            }
        });

        // ========================================
        // 4. CHANGEMENT DE PÉRIODE POUR LE GRAPHIQUE
        // ========================================
        document.getElementById('chartPeriod')?.addEventListener('change', function() {
            const period = this.value;
            fetch(`api_chart.php?period=${period}`)
                .then(response => response.json())
                .then(data => {
                    paymentChart.data.labels = data.labels;
                    paymentChart.data.datasets[0].data = data.amounts;
                    paymentChart.data.datasets[1].data = data.counts;
                    paymentChart.update();
                })
                .catch(err => console.log('Erreur de chargement des données'));
        });

        // ========================================
        // 5. AUTO-RAFRÂCHISSEMENT DES STATS
        // ========================================
        function refreshStats() {
            fetch('api_dashboard_stats.php')
                .then(response => response.json())
                .then(data => {
                    const kpiNumbers = document.querySelectorAll('.kpi-card .kpi-number');
                    if (kpiNumbers.length >= 4) {
                        kpiNumbers[0].textContent = data.teachers_to_pay || 0;
                        kpiNumbers[1].textContent = (data.total_amount_pending || 0).toLocaleString('fr-FR') + ' FCFA';
                        kpiNumbers[2].textContent = (data.cash_balance || 0).toLocaleString('fr-FR') + ' FCFA';
                        kpiNumbers[3].textContent = data.paid_today || 0;
                    }
                })
                .catch(err => console.log('Erreur de rafraîchissement des stats'));
        }
        setInterval(refreshStats, 60000);
    </script>
</body>
</html>