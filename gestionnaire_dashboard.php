<?php
// ========================================
// TABLEAU DE BORD DU GESTIONNAIRE
// ========================================

session_start();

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

$user_id   = (int)$_SESSION['user_id'];
$user_name = trim(($_SESSION['prenom'] ?? '') . ' ' . ($_SESSION['nom'] ?? ''));
if ($user_name === '') $user_name = 'Gestionnaire';
$user_role = $_SESSION['role_nom'] ?? 'GESTIONNAIRE';

// ============================================================
// HELPERS : DÉTECTION DE COLONNES DYNAMIQUE
// ============================================================
function col_existe(PDO $pdo, string $table, string $col): bool {
    static $cache = [];
    $k = $table . '.' . $col;
    if (isset($cache[$k])) return $cache[$k];
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS
                               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
        $stmt->execute([$table, $col]);
        $cache[$k] = ((int)$stmt->fetchColumn() > 0);
    } catch (PDOException $e) { $cache[$k] = false; }
    return $cache[$k];
}
function first_col(PDO $pdo, string $table, array $cands): ?string {
    foreach ($cands as $c) if (col_existe($pdo, $table, $c)) return $c;
    return null;
}
function table_existe(PDO $pdo, string $table): bool {
    static $cache = [];
    if (isset($cache[$table])) return $cache[$table];
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES
                               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
        $stmt->execute([$table]);
        $cache[$table] = ((int)$stmt->fetchColumn() > 0);
    } catch (PDOException $e) { $cache[$table] = false; }
    return $cache[$table];
}

// ============================================================
// LIEN TABLEAU DE BORD SELON LE RÔLE
// ============================================================
function lienTableauDeBord(string $role_nom): string {
    switch ($role_nom) {
        case 'PROMOTEUR':               return 'admin.php';
        case 'DG':                      return 'admin_dg.php';
        case 'DGA':                     return 'admin_dg.php';
        case 'DAF':                     return 'admin_daf.php';
        case 'RESPONSABLE_PEDAGOGIQUE': return 'admin_responsable_dashboard.php';
        case 'DIRECTEUR_ETUDES':        return 'admin_directeur_etudes.php';
        case 'SURVEILLANT_GENERAL':     return 'admin_surveillant.php';
        case 'COMPTABLE':               return 'admin_comptable.php';
        case 'GESTIONNAIRE':
        case 'CAISSE':                  return 'gestionnaire_dashboard.php';
        case 'SUPERVISEUR':             return 'admin_superviseur.php';
        default:                        return 'gestionnaire_dashboard.php';
    }
}
$lien_dashboard = lienTableauDeBord($user_role);

// ============================================================
// DÉTECTION DES COLONNES DE `journaux_activites`
// ============================================================
$ja_table_existe = table_existe($pdo, 'journaux_activites');
$ja_user_col     = $ja_table_existe ? first_col($pdo, 'journaux_activites', ['utilisateur_id', 'id_utilisateur', 'user_id', 'id_user']) : null;
$ja_action_col   = $ja_table_existe ? first_col($pdo, 'journaux_activites', ['action', 'type_action', 'nom_action']) : null;
$ja_details_col  = $ja_table_existe ? first_col($pdo, 'journaux_activites', ['details', 'description', 'message', 'detail']) : null;
$ja_date_col     = $ja_table_existe ? first_col($pdo, 'journaux_activites', ['date_creation', 'date_action', 'created_at', 'date_log', 'date']) : null;

// ============================================================
// 1. STATISTIQUES DES PAIEMENTS (défensif)
// ============================================================
try {
    $teachersToPay = $pdo->query("
        SELECT e.id_enseignant as enseignant_id, e.matricule as code_enseignant,
               e.prenom, e.nom, e.specialite as matiere, 0 as montant_a_payer
        FROM enseignants e WHERE e.actif = 1 LIMIT 10
    ")->fetchAll();
} catch (PDOException $e) { $teachersToPay = []; }

try {
    $totalTeachers = (int)$pdo->query("SELECT COUNT(*) FROM enseignants WHERE actif = 1")->fetchColumn();
} catch (PDOException $e) { $totalTeachers = 0; }

$paidCount = 0;
$pendingCount = 0;
$totalPending = 0.0;
$totalDisbursed = 0.0;
$paidToday = 0;
$amountToday = 0.0;

if (table_existe($pdo, 'decaissements_salaires')) {
    try {
        $paidCount = (int)$pdo->query("
            SELECT COUNT(DISTINCT enseignant_id) FROM decaissements_salaires
            WHERE statut_paiement = 'décaissé'
            AND MONTH(date_paiement) = MONTH(CURDATE())
            AND YEAR(date_paiement) = YEAR(CURDATE())
        ")->fetchColumn();
    } catch (PDOException $e) { $paidCount = 0; }

    try {
        $pendingCount = (int)$pdo->query("
            SELECT COUNT(*) FROM enseignants e WHERE e.actif = 1
            AND NOT EXISTS (
                SELECT 1 FROM decaissements_salaires d
                WHERE d.enseignant_id = e.id_enseignant
                AND d.statut_paiement = 'décaissé'
                AND MONTH(d.date_paiement) = MONTH(CURDATE())
                AND YEAR(d.date_paiement) = YEAR(CURDATE())
            )
        ")->fetchColumn();
    } catch (PDOException $e) { $pendingCount = 0; }

    try {
        $totalDisbursed = (float)$pdo->query("
            SELECT COALESCE(SUM(montant_a_decaisser), 0) FROM decaissements_salaires
            WHERE statut_paiement = 'décaissé'
        ")->fetchColumn();
    } catch (PDOException $e) { $totalDisbursed = 0; }

    try {
        $paidToday = (int)$pdo->query("
            SELECT COUNT(*) FROM decaissements_salaires
            WHERE DATE(date_paiement) = CURDATE() AND statut_paiement = 'décaissé'
        ")->fetchColumn();
    } catch (PDOException $e) { $paidToday = 0; }

    try {
        $amountToday = (float)$pdo->query("
            SELECT COALESCE(SUM(montant_a_decaisser), 0) FROM decaissements_salaires
            WHERE DATE(date_paiement) = CURDATE() AND statut_paiement = 'décaissé'
        ")->fetchColumn();
    } catch (PDOException $e) { $amountToday = 0; }
}

// ============================================================
// 2. CAISSES
// ============================================================
$totalCaisses = 0; $caissesActives = 0; $totalSolde = 0.0;
if (table_existe($pdo, 'caisses')) {
    try {
        $totalCaisses   = (int)$pdo->query("SELECT COUNT(*) FROM caisses")->fetchColumn();
        $caissesActives = (int)$pdo->query("SELECT COUNT(*) FROM caisses WHERE actif = 1")->fetchColumn();
        $totalSolde     = (float)$pdo->query("SELECT COALESCE(SUM(solde_actuel),0) FROM caisses WHERE actif = 1")->fetchColumn();
    } catch (PDOException $e) {}
}

// ============================================================
// 3. SOLDE DE CAISSE
// ============================================================
$cashBalance = 0.0;
if (table_existe($pdo, 'mouvements_caisse')) {
    try {
        $cashBalance = (float)$pdo->query("
            SELECT COALESCE(SUM(montant), 0) FROM mouvements_caisse WHERE statut = 'complete'
        ")->fetchColumn();
    } catch (PDOException $e) { $cashBalance = 0; }
}

// ============================================================
// 4. RAPPORTS DAF
// ============================================================
$dafReports = [];
$unreadReports = 0;
if (table_existe($pdo, 'rapports_daf')) {
    try {
        $dafReports = $pdo->query("
            SELECT r.*, u.nom as cree_par_nom,
                   CASE WHEN r.lu_par IS NOT NULL THEN 1 ELSE 0 END as is_read
            FROM rapports_daf r
            LEFT JOIN utilisateurs u ON r.cree_par = u.id_utilisateur
            ORDER BY r.date_creation DESC LIMIT 5
        ")->fetchAll();
    } catch (PDOException $e) { $dafReports = []; }

    try {
        $unreadReports = (int)$pdo->query("SELECT COUNT(*) FROM rapports_daf WHERE lu_par IS NULL")->fetchColumn();
    } catch (PDOException $e) { $unreadReports = 0; }
}

// ============================================================
// 5. DERNIÈRES INSCRIPTIONS
// ============================================================
$recentEnrollments = [];
try {
    $recentEnrollments = $pdo->query("
        SELECT e.id_eleve as id, e.matricule, e.prenom, e.nom, e.date_inscription, e.photo,
               c.nom as classe_nom
        FROM eleves e
        LEFT JOIN classes c ON e.id_classe = c.id_classe
        WHERE e.statut = 'ACTIF'
        ORDER BY e.date_inscription DESC LIMIT 5
    ")->fetchAll();
} catch (PDOException $e) { $recentEnrollments = []; }

// ============================================================
// 6. ACTIVITÉS RÉCENTES (adapté aux vraies colonnes)
// ============================================================
$recentActivities = [];
if ($ja_table_existe && $ja_date_col) {
    try {
        $sel_user    = $ja_user_col    ? "ja.`$ja_user_col`"   : "NULL";
        $sel_action  = $ja_action_col  ? "ja.`$ja_action_col`" : "NULL";
        $sel_details = $ja_details_col ? "ja.`$ja_details_col`" : "NULL";
        $sel_date    = $ja_date_col    ? "ja.`$ja_date_col`"   : "NULL";

        $join_user = $ja_user_col
            ? "LEFT JOIN utilisateurs u ON ja.`$ja_user_col` = u.id_utilisateur"
            : "LEFT JOIN utilisateurs u ON 1=0";

        $sql = "
            SELECT $sel_action AS action,
                   $sel_details AS details,
                   $sel_date AS date_creation,
                   u.nom AS user_name
            FROM journaux_activites ja
            $join_user
            WHERE " . ($ja_user_col ? "ja.`$ja_user_col` = ?" : "1=1") . "
            ORDER BY ja.`$ja_date_col` DESC
            LIMIT 10
        ";
        $stmt = $pdo->prepare($sql);
        if ($ja_user_col) {
            $stmt->execute([$user_id]);
        } else {
            $stmt->execute();
        }
        $recentActivities = $stmt->fetchAll();
    } catch (PDOException $e) {
        $recentActivities = [];
    }
}

// Enrichir avec icônes / classes CSS
foreach ($recentActivities as &$act) {
    $action = strtolower((string)($act['action'] ?? ''));
    $cls = 'system';
    $ico = 'fa-circle';
    if (strpos($action, 'paiement') !== false)    { $cls = 'payment';    $ico = 'fa-money-bill-wave'; }
    elseif (strpos($action, 'inscription') !== false) { $cls = 'enrollment'; $ico = 'fa-user-plus'; }
    elseif (strpos($action, 'salaire') !== false) { $cls = 'salary';     $ico = 'fa-coins'; }
    elseif (strpos($action, 'rapport') !== false) { $cls = 'report';     $ico = 'fa-file-alt'; }
    elseif (strpos($action, 'inventaire') !== false) { $cls = 'inventory'; $ico = 'fa-boxes'; }
    elseif (strpos($action, 'connexion') !== false) { $cls = 'system';   $ico = 'fa-sign-in-alt'; }
    $act['icon_class'] = $cls;
    $act['icon'] = $ico;
}
unset($act);

if (empty($recentActivities)) {
    $recentActivities = [[
        'details'       => 'Bienvenue sur votre tableau de bord',
        'action'        => 'connexion',
        'date_creation' => date('Y-m-d H:i:s'),
        'icon'          => 'fa-user-check',
        'icon_class'    => 'system',
        'user_name'     => $user_name
    ]];
}

// ============================================================
// 7. GRAPHIQUE (90 jours, filtré côté navigateur)
//    → 1 seule requête groupée au lieu de 60 requêtes
// ============================================================
$chartData = ['labels' => [], 'amounts' => [], 'counts' => []];
$parJour = [];

if (table_existe($pdo, 'decaissements_salaires')) {
    try {
        $stmt = $pdo->query("
            SELECT DATE(date_paiement) AS jour,
                   COALESCE(SUM(montant_a_decaisser), 0) AS total,
                   COUNT(*) AS nb
            FROM decaissements_salaires
            WHERE statut_paiement = 'décaissé'
              AND date_paiement >= DATE_SUB(CURDATE(), INTERVAL 89 DAY)
            GROUP BY DATE(date_paiement)
        ");
        foreach ($stmt->fetchAll() as $r) {
            $parJour[$r['jour']] = ['total' => (float)$r['total'], 'nb' => (int)$r['nb']];
        }
    } catch (PDOException $e) {}
}

for ($i = 89; $i >= 0; $i--) {
    $date = date('Y-m-d', strtotime("-$i days"));
    $chartData['labels'][]  = date('d/m', strtotime($date));
    $chartData['amounts'][] = $parJour[$date]['total'] ?? 0;
    $chartData['counts'][]  = $parJour[$date]['nb'] ?? 0;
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

if (table_existe($pdo, 'decaissements_salaires')) {
    try {
        $unconfirmed = (int)$pdo->query("
            SELECT COUNT(*) FROM decaissements_salaires
            WHERE daf_confirme = 0 AND statut_paiement = 'décaissé'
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
}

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
$totalNotifications = 0;
if (table_existe($pdo, 'notifications')) {
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE id_destinataire = ? AND lu = 0");
        $stmt->execute([$user_id]);
        $totalNotifications = (int)$stmt->fetchColumn();
    } catch (PDOException $e) { $totalNotifications = 0; }
}

// ============================================================
// 10. STATS DE PAIEMENT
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
function timeAgo($timestamp): string {
    if (empty($timestamp)) return 'à l\'instant';

    $time = is_numeric($timestamp) ? (int)$timestamp : strtotime((string)$timestamp);
    if ($time === false || $time <= 0) return 'à l\'instant';

    $diff = time() - $time;
    if ($diff < 60)     return 'à l\'instant';
    if ($diff < 3600)   return "il y a " . floor($diff / 60)     . " minute"  . (floor($diff / 60) > 1 ? 's' : '');
    if ($diff < 86400)  return "il y a " . floor($diff / 3600)   . " heure"   . (floor($diff / 3600) > 1 ? 's' : '');
    if ($diff < 604800) return "il y a " . floor($diff / 86400)  . " jour"    . (floor($diff / 86400) > 1 ? 's' : '');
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

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <!-- Chart.js est chargé une seule fois, en bas de page -->

    <style>
        .fw-black { font-weight: 900 !important; }
        .min-w-0  { min-width: 0 !important; }
        @media (min-width: 992px) { main { margin-left: 260px !important; } }
        body { font-family: 'Inter', sans-serif; background: #F1F5F9; color: #1e293b; }

        .badge-statut-b {
            display: inline-flex; align-items: center; gap: 5px;
            padding: 4px 12px; border-radius: 50rem;
            font-size: 0.7rem; font-weight: 700; text-transform: uppercase;
            white-space: nowrap;
        }
        .badge-statut-b.success { background: #DCFCE7; color: #166534; }
        .badge-statut-b.danger  { background: #FEE2E2; color: #991B1B; }
        .badge-statut-b.warning { background: #FEF3C7; color: #92400E; }
        .badge-statut-b.info    { background: #DBEAFE; color: #1E40AF; }
        .badge-statut-b.primary { background: #0A2540; color: #FFFFFF; }

        .alerte-card-b {
            padding: 14px 20px; border-radius: 1rem;
            display: flex; align-items: center; gap: 14px;
            box-shadow: 0 4px 16px rgba(10,26,47,.08);
            border-left: 4px solid;
            animation: slideDown 0.5s ease;
        }
        @keyframes slideDown { from{opacity:0;transform:translateY(-20px)} to{opacity:1;transform:translateY(0)} }
        .alerte-card-b.danger  { background: linear-gradient(90deg, #FEF2F2, #FFF5F5); border-color: #EF4444; }
        .alerte-card-b.warning { background: linear-gradient(90deg, #FFFBEB, #FFFAF0); border-color: #F59E0B; }
        .alerte-card-b.info    { background: linear-gradient(90deg, #EFF6FF, #F0F9FF); border-color: #3B82F6; }
        .alerte-card-b i { font-size: 1.4rem; }
        .alerte-card-b.danger i  { color: #EF4444; }
        .alerte-card-b.warning i { color: #F59E0B; }
        .alerte-card-b.info i    { color: #3B82F6; }

        .kpi-icon-b {
            width: 56px; height: 56px; border-radius: 12px;
            display: flex; align-items: center; justify-content: center;
            font-size: 1.5rem; color: white;
        }
        .kpi-progress-b { width: 100%; height: 4px; background: #E2E8F0; border-radius: 4px; overflow: hidden; margin: 8px 0; }
        .kpi-progress-b .bar { height: 100%; border-radius: 4px; transition: width 0.6s ease; }

        .activity-icon-b {
            width: 38px; height: 38px; border-radius: 50%;
            display: flex; align-items: center; justify-content: center;
            font-size: 0.9rem; color: white; flex-shrink: 0;
        }
        .activity-icon-b.payment    { background: #22C55E; }
        .activity-icon-b.enrollment { background: #1E3A8A; }
        .activity-icon-b.inventory  { background: #F59E0B; }
        .activity-icon-b.report     { background: #8B5CF6; }
        .activity-icon-b.system     { background: #60A5FA; }
        .activity-icon-b.salary     { background: #EF4444; }

        .quick-action-b {
            display: flex; flex-direction: column; align-items: center; gap: 8px;
            padding: 16px 10px; background: #F8FAFC; border-radius: 10px;
            text-decoration: none; color: #1e293b; text-align: center;
            transition: all 0.3s; height: 100%;
        }
        .quick-action-b:hover {
            background: #E2E8F0; transform: translateY(-3px);
            box-shadow: 0 4px 15px rgba(10,26,47,0.1); color: #0A2540;
        }
        .quick-action-b i { font-size: 1.6rem; }
        .quick-action-b span { font-size: 0.78rem; font-weight: 500; }

        .report-item-b {
            display: flex; align-items: center; gap: 15px;
            padding: 12px; background: #F8FAFC; border-radius: 10px;
            transition: all 0.3s;
        }
        .report-item-b:hover { background: #E2E8F0; }
        .report-item-b.unread { background: #EFF6FF; border-left: 3px solid #60A5FA; }

        .student-item-b {
            display: flex; align-items: center; gap: 15px;
            padding: 12px; background: #F8FAFC; border-radius: 10px;
            transition: all 0.3s;
        }
        .student-item-b:hover { background: #E2E8F0; }
        .student-avatar-b {
            width: 42px; height: 42px; border-radius: 50%;
            background: #CBD5E1; display: flex; align-items: center;
            justify-content: center; overflow: hidden; flex-shrink: 0;
            color: #64748B; font-size: 1.4rem;
        }
        .student-avatar-b img { width: 100%; height: 100%; object-fit: cover; }

        /* CORRECTION : conteneur à hauteur fixe pour le graphique
           (évite la boucle de redimensionnement infinie de Chart.js) */
        .chart-wrapper {
            position: relative;
            width: 100%;
            height: 280px;
            overflow: hidden;
        }

        .fade-in { animation: fadeIn 0.5s ease; }
        @keyframes fadeIn { from{opacity:0;transform:translateY(10px)} to{opacity:1;transform:translateY(0)} }
    </style>
</head>
<body>

<div class="d-flex" style="min-height: 100vh;">

    <!-- SIDEBAR MOBILE -->
    <div class="offcanvas offcanvas-start text-white d-lg-none" tabindex="-1" id="sidebarMobile"
         style="background: linear-gradient(180deg, #0A2540 0%, #051A2E 100%); width: 280px;">
        <div class="offcanvas-header border-bottom border-white border-opacity-10">
            <div class="d-flex align-items-center gap-2">
                <div class="d-flex align-items-center justify-content-center rounded-3"
                     style="width: 40px; height: 40px; background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%);">
                    <i class="fas fa-graduation-cap" style="color: #0A2540;"></i>
                </div>
                <div class="lh-1">
                    <span class="d-block fw-bold text-white" style="font-family: 'Playfair Display', serif; font-size: 1rem;">Henri Asnath</span>
                    <span class="d-block text-uppercase fw-bold" style="color: #D4AF37; font-size: 0.55rem; letter-spacing: 0.2em;">Centre Scolaire</span>
                </div>
            </div>
            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="offcanvas"></button>
        </div>
        <div class="offcanvas-body p-0">
            <div class="p-3">
                <a href="<?= htmlspecialchars($lien_dashboard) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-th-large" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
                <a href="admin_paiements.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-hand-holding-usd" style="width: 20px; text-align: center;"></i> Paiements</a>
                <a href="gestionnaire_rapports.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-file-alt" style="width: 20px; text-align: center;"></i> Rapports DAF</a>
                <a href="admin_liste_eleves.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-user-graduate" style="width: 20px; text-align: center;"></i> Élèves</a>
                <a href="gestionnaire_inventaire.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-boxes" style="width: 20px; text-align: center;"></i> Inventaire</a>
                <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mt-4 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
            </div>
        </div>
    </div>

    <!-- SIDEBAR DESKTOP -->
    <aside class="d-none d-lg-flex flex-column flex-shrink-0 text-white position-fixed top-0 start-0 h-100 overflow-auto"
           style="width: 260px; background: linear-gradient(180deg, #0A2540 0%, #051A2E 100%); z-index: 1030;">
        <div class="p-4 border-bottom border-white border-opacity-10">
            <div class="d-flex align-items-center gap-2">
                <div class="d-flex align-items-center justify-content-center rounded-3 flex-shrink-0"
                     style="width: 44px; height: 44px; background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); box-shadow: 0 8px 20px rgba(212, 175, 55, 0.3);">
                    <i class="fas fa-graduation-cap" style="color: #0A2540; font-size: 1.1rem;"></i>
                </div>
                <div class="lh-1">
                    <span class="d-block fw-black text-white" style="font-family: 'Playfair Display', serif; font-size: 1.05rem;">Henri Asnath</span>
                    <span class="d-block text-uppercase fw-bold" style="color: #D4AF37; font-size: 0.55rem; letter-spacing: 0.2em;">Centre Scolaire</span>
                </div>
            </div>
        </div>

        <div class="p-3 border-bottom border-white border-opacity-10">
            <div class="d-flex align-items-center gap-2 p-2 rounded-3 bg-white bg-opacity-10">
                <div class="d-flex align-items-center justify-content-center rounded-circle flex-shrink-0 fw-bold"
                     style="width: 38px; height: 38px; background: rgba(212, 175, 55, 0.2); color: #D4AF37; border: 1px solid rgba(212, 175, 55, 0.4);">
                    <?= strtoupper(substr($user_name, 0, 1)) ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;"><?= htmlspecialchars($user_name) ?></p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        <?= htmlspecialchars($user_role) ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <a href="<?= htmlspecialchars($lien_dashboard) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-th-large" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
            <a href="admin_paiements.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-hand-holding-usd" style="width: 20px; text-align: center;"></i> Paiements
                <?php if (!empty($paymentStats['pending_count']) && $paymentStats['pending_count'] > 0): ?>
                    <span class="badge rounded-pill ms-auto" style="background: #D4AF37; color: #0A2540; font-size: 0.65rem;"><?= $paymentStats['pending_count'] ?></span>
                <?php endif; ?>
            </a>
            <a href="gestionnaire_rapports.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-file-alt" style="width: 20px; text-align: center;"></i> Rapports DAF
                <?php if (!empty($unreadReports) && $unreadReports > 0): ?>
                    <span class="badge rounded-pill ms-auto" style="background: #60A5FA; color: #0A2540; font-size: 0.65rem;"><?= $unreadReports ?></span>
                <?php endif; ?>
            </a>
            <a href="admin_liste_eleves.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-user-graduate" style="width: 20px; text-align: center;"></i> Élèves</a>
            <a href="admin_impayes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-exclamation-triangle" style="width: 20px; text-align: center;"></i> Non à jour</a>
            <a href="admin_messagerie.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-envelope" style="width: 20px; text-align: center;"></i> Messagerie</a>
        </nav>

        <div class="p-3 border-top border-white border-opacity-10">
            <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
        </div>
    </aside>

    <!-- CONTENU PRINCIPAL -->
    <main class="flex-grow-1" style="min-width: 0;">
        <div class="p-3 p-lg-4">

            <!-- TOP BAR -->
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
                <div class="d-flex align-items-center gap-3">
                    <button class="btn d-lg-none border-0 p-2" type="button"
                            data-bs-toggle="offcanvas" data-bs-target="#sidebarMobile"
                            style="background: white; box-shadow: 0 2px 10px rgba(0,0,0,0.08);">
                        <i class="fas fa-bars" style="color: #0A2540; font-size: 1.2rem;"></i>
                    </button>
                    <div>
                        <h4 class="fw-black mb-1" style="font-family: 'Playfair Display', serif; color: #0A2540;">
                            <i class="fas fa-th-large me-2" style="color: #D4AF37;"></i>
                            Tableau de bord
                            <span class="badge rounded-pill ms-2" style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; font-size: 0.65rem; padding: 5px 12px;"><?= htmlspecialchars($user_role) ?></span>
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-school me-1" style="color: #D4AF37;"></i>
                            Centre Scolaire Henri Asnath
                        </p>
                    </div>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <div class="position-relative">
                        <button class="btn btn-sm rounded-circle position-relative"
                                style="width: 42px; height: 42px; background: white; border: 1px solid #E2E8F0; color: #1E3A8A;"
                                title="Notifications">
                            <i class="fas fa-bell"></i>
                            <?php if (!empty($totalNotifications) && $totalNotifications > 0): ?>
                                <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill" style="background: #EF4444; color: white; font-size: 0.6rem;">
                                    <?= $totalNotifications ?>
                                </span>
                            <?php endif; ?>
                        </button>
                    </div>
                    <a href="logout.php" class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(220, 38, 38, 0.08); color: #DC2626; border: 1px solid rgba(220, 38, 38, 0.15); padding: 8px 18px;">
                        <i class="fas fa-sign-out-alt me-1"></i> Déconnexion
                    </a>
                </div>
            </div>

            <!-- ALERTES -->
            <?php if (!empty($alerts)): ?>
            <div class="d-flex flex-column gap-2 mb-4">
                <?php foreach ($alerts as $alert): ?>
                <div class="alerte-card-b <?= htmlspecialchars($alert['type'] === 'danger' ? 'danger' : ($alert['type'] === 'warning' ? 'warning' : 'info')) ?>">
                    <i class="fas <?= htmlspecialchars($alert['icon'] ?? 'fa-info-circle') ?>"></i>
                    <div class="flex-grow-1">
                        <span class="fw-semibold" style="color: #0A2540;"><?= htmlspecialchars($alert['message']) ?></span>
                    </div>
                    <?php if (!empty($alert['link']) && $alert['link'] !== '#'): ?>
                        <a href="<?= htmlspecialchars($alert['link']) ?>" class="btn btn-sm rounded-pill fw-semibold"
                           style="background: #0A2540; color: white; border: none;">
                            Voir détails <i class="fas fa-arrow-right ms-1"></i>
                        </a>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <!-- KPI -->
            <div class="row g-3 mb-4 fade-in">
                <div class="col-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100" style="cursor: pointer;" onclick="window.location='gestionnaire_paiements.php'">
                        <div class="d-flex align-items-center gap-3 mb-2">
                            <div class="kpi-icon-b" style="background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);">
                                <i class="fas fa-chalkboard-teacher"></i>
                            </div>
                            <div class="flex-grow-1 min-w-0">
                                <div class="fw-black" style="font-size: 1.4rem; color: #0A2540; line-height: 1.1;"><?= number_format($paymentStats['teachers_to_pay'] ?? 0) ?></div>
                                <div class="small text-secondary fw-semibold">Enseignants à payer</div>
                            </div>
                        </div>
                        <div class="kpi-progress-b">
                            <div class="bar" style="width: <?= $paymentStats['payment_progress'] ?? 0 ?>%; background: #667eea;"></div>
                        </div>
                        <small class="text-secondary" style="font-size: 0.7rem;"><?= number_format($paymentStats['paid_count'] ?? 0) ?> payés / <?= number_format($paymentStats['total_teachers'] ?? 0) ?> total</small>
                    </div>
                </div>

                <div class="col-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100" style="cursor: pointer;" onclick="window.location='gestionnaire_paiements.php'">
                        <div class="d-flex align-items-center gap-3 mb-2">
                            <div class="kpi-icon-b" style="background: linear-gradient(135deg, #f093fb 0%, #f5576c 100%);">
                                <i class="fas fa-money-bill-wave"></i>
                            </div>
                            <div class="flex-grow-1 min-w-0">
                                <div class="fw-black" style="font-size: 1rem; color: #0A2540; line-height: 1.2;"><?= number_format($paymentStats['total_amount_pending'] ?? 0, 0, ',', ' ') ?> FCFA</div>
                                <div class="small text-secondary fw-semibold">Montant à décaisser</div>
                            </div>
                        </div>
                        <small class="text-secondary" style="font-size: 0.7rem;"><?= number_format($paymentStats['total_amount_disbursed'] ?? 0, 0, ',', ' ') ?> FCFA déjà décaissés</small>
                    </div>
                </div>

                <div class="col-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100" style="cursor: pointer;" onclick="window.location='gestionnaire_caisses.php'">
                        <div class="d-flex align-items-center gap-3 mb-2">
                            <div class="kpi-icon-b" style="background: linear-gradient(135deg, #4facfe 0%, #00f2fe 100%);">
                                <i class="fas fa-coins"></i>
                            </div>
                            <div class="flex-grow-1 min-w-0">
                                <div class="fw-black" style="font-size: 1rem; color: <?= ($cashBalance ?? 0) < 100000 ? '#DC2626' : '#0A2540' ?>; line-height: 1.2;">
                                    <?= number_format($cashBalance ?? 0, 0, ',', ' ') ?> FCFA
                                </div>
                                <div class="small text-secondary fw-semibold">Solde de caisse</div>
                            </div>
                        </div>
                        <?php if (($cashBalance ?? 0) < 100000): ?>
                            <span class="badge-statut-b danger"><i class="fas fa-exclamation-triangle"></i> Solde bas</span>
                        <?php else: ?>
                            <span class="badge-statut-b success"><i class="fas fa-check-circle"></i> Suffisant</span>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="col-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100" style="cursor: pointer;" onclick="window.location='gestionnaire_paiements.php'">
                        <div class="d-flex align-items-center gap-3 mb-2">
                            <div class="kpi-icon-b" style="background: linear-gradient(135deg, #fa709a 0%, #fee140 100%);">
                                <i class="fas fa-check-double"></i>
                            </div>
                            <div class="flex-grow-1 min-w-0">
                                <div class="fw-black" style="font-size: 1.4rem; color: #0A2540; line-height: 1.1;"><?= number_format($paymentStats['paid_today'] ?? 0) ?></div>
                                <div class="small text-secondary fw-semibold">Paiements aujourd'hui</div>
                            </div>
                        </div>
                        <small class="text-secondary" style="font-size: 0.7rem;"><?= number_format($paymentStats['total_amount_today'] ?? 0, 0, ',', ' ') ?> FCFA décaissés</small>
                    </div>
                </div>
            </div>

            <!-- GRILLE RAPPORTS + ACTIVITÉS -->
            <div class="row g-3 mb-4">

                <div class="col-lg-6 d-flex flex-column gap-3">
                    <div class="card border-0 rounded-4 shadow-sm fade-in">
                        <div class="card-body p-4">
                            <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                                <h6 class="fw-bold mb-0" style="color: #0A2540;">
                                    <i class="fas fa-file-alt me-2" style="color: #D4AF37;"></i> Derniers rapports DAF
                                </h6>
                                <a href="gestionnaire_rapports.php" class="fw-semibold text-decoration-none" style="color: #1E3A8A; font-size: 0.85rem;">Voir tous →</a>
                            </div>
                            <?php if (!empty($dafReports)): ?>
                                <div class="d-flex flex-column gap-2">
                                    <?php foreach ($dafReports as $report): ?>
                                    <div class="report-item-b <?= empty($report['is_read']) ? 'unread' : '' ?>">
                                        <div style="font-size: 1.8rem; color: #EF4444;"><i class="fas fa-file-pdf"></i></div>
                                        <div class="flex-grow-1 min-w-0">
                                            <div class="fw-semibold d-flex align-items-center gap-2 flex-wrap" style="color: #0A2540; font-size: 0.85rem;">
                                                <?= htmlspecialchars($report['resume'] ?? 'Rapport DAF') ?>
                                                <?php if (empty($report['is_read'])): ?>
                                                    <span class="badge-statut-b primary">Nouveau</span>
                                                <?php endif; ?>
                                            </div>
                                            <div class="text-secondary d-flex gap-3 flex-wrap mt-1" style="font-size: 0.72rem;">
                                                <span><i class="far fa-calendar-alt"></i> <?= date('d/m/Y', strtotime($report['date_rapport'] ?? 'now')) ?></span>
                                                <span><i class="far fa-user"></i> <?= htmlspecialchars($report['cree_par_nom'] ?? 'DAF') ?></span>
                                                <span class="badge-statut-b info"><?= ucfirst($report['type_rapport'] ?? 'quotidien') ?></span>
                                            </div>
                                            <div class="d-flex gap-3 mt-1" style="font-size: 0.75rem; color: #1e293b;">
                                                <span>👨‍🎓 <?= number_format($report['nombre_eleves'] ?? 0) ?> élèves</span>
                                                <span>📊 <?= number_format($report['taux_presence'] ?? 0) ?>% présence</span>
                                            </div>
                                        </div>
                                        <div>
                                            <a href="gestionnaire_rapport_detail.php?id=<?= $report['id_rapport'] ?? $report['id'] ?? 0 ?>"
                                               class="btn btn-sm rounded-pill fw-semibold"
                                               style="background: #1E3A8A; color: white; border: none;">
                                                <i class="fas fa-eye me-1"></i> Voir
                                            </a>
                                        </div>
                                    </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php else: ?>
                                <div class="text-center py-4 text-secondary">
                                    <i class="fas fa-inbox" style="font-size: 2.5rem; color: #CBD5E1;"></i>
                                    <p class="small mt-2 mb-0">Aucun rapport DAF disponible</p>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="card border-0 rounded-4 shadow-sm fade-in">
                        <div class="card-body p-4">
                            <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                                <h6 class="fw-bold mb-0" style="color: #0A2540;">
                                    <i class="fas fa-user-graduate me-2" style="color: #D4AF37;"></i> Dernières inscriptions
                                </h6>
                                <a href="gestionnaire_eleves.php" class="fw-semibold text-decoration-none" style="color: #1E3A8A; font-size: 0.85rem;">Voir tous →</a>
                            </div>
                            <?php if (!empty($recentEnrollments)): ?>
                                <div class="d-flex flex-column gap-2">
                                    <?php foreach ($recentEnrollments as $student): ?>
                                    <div class="student-item-b">
                                        <div class="student-avatar-b">
                                            <?php if (!empty($student['photo'])): ?>
                                                <img src="uploads/<?= htmlspecialchars($student['photo']) ?>" alt="Photo">
                                            <?php else: ?>
                                                <i class="fas fa-user-circle"></i>
                                            <?php endif; ?>
                                        </div>
                                        <div class="flex-grow-1 min-w-0">
                                            <div class="fw-semibold" style="color: #0A2540; font-size: 0.88rem;"><?= htmlspecialchars(($student['prenom'] ?? '') . ' ' . ($student['nom'] ?? '')) ?></div>
                                            <div class="text-secondary d-flex gap-3 flex-wrap" style="font-size: 0.72rem;">
                                                <span>Matricule: <?= htmlspecialchars($student['matricule'] ?? '') ?></span>
                                                <span>Classe: <?= htmlspecialchars($student['classe_nom'] ?? 'Non attribué') ?></span>
                                            </div>
                                        </div>
                                        <small class="text-secondary" style="font-size: 0.72rem;"><?= date('d/m/Y', strtotime($student['date_inscription'] ?? 'now')) ?></small>
                                    </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php else: ?>
                                <div class="text-center py-4 text-secondary">
                                    <i class="fas fa-user-plus" style="font-size: 2.5rem; color: #CBD5E1;"></i>
                                    <p class="small mt-2 mb-0">Aucune inscription récente</p>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <div class="col-lg-6 d-flex flex-column gap-3">
                    <div class="card border-0 rounded-4 shadow-sm fade-in">
                        <div class="card-body p-4">
                            <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                                <h6 class="fw-bold mb-0" style="color: #0A2540;">
                                    <i class="fas fa-chart-bar me-2" style="color: #D4AF37;"></i> Évolution des paiements
                                </h6>
                                <select class="form-select form-select-sm rounded-3" id="chartPeriod" style="width: auto; min-width: 120px;">
                                    <option value="7">7 jours</option>
                                    <option value="15">15 jours</option>
                                    <option value="30" selected>30 jours</option>
                                    <option value="90">3 mois</option>
                                </select>
                            </div>
                            <!-- CORRECTION : conteneur à hauteur fixe autour du canvas -->
                            <div class="chart-wrapper">
                                <canvas id="paymentChart"></canvas>
                            </div>
                        </div>
                    </div>

                    <div class="card border-0 rounded-4 shadow-sm fade-in">
                        <div class="card-body p-4">
                            <h6 class="fw-bold mb-3" style="color: #0A2540;">
                                <i class="fas fa-history me-2" style="color: #D4AF37;"></i> Activités récentes
                            </h6>
                            <?php if (!empty($recentActivities)): ?>
                                <div class="d-flex flex-column">
                                    <?php foreach ($recentActivities as $activity): ?>
                                    <div class="d-flex gap-3 py-2 border-bottom">
                                        <div class="activity-icon-b <?= htmlspecialchars($activity['icon_class'] ?? 'system') ?>">
                                            <i class="fas <?= htmlspecialchars($activity['icon'] ?? 'fa-circle') ?>"></i>
                                        </div>
                                        <div class="flex-grow-1 min-w-0">
                                            <div style="font-size: 0.85rem; color: #1e293b;"><?= htmlspecialchars($activity['details'] ?? $activity['action'] ?? 'Action') ?></div>
                                            <div class="text-secondary" style="font-size: 0.72rem;">
                                                <i class="far fa-clock"></i>
                                                <?= timeAgo($activity['date_creation'] ?? 'now') ?>
                                            </div>
                                        </div>
                                    </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php else: ?>
                                <div class="text-center py-4 text-secondary">
                                    <i class="fas fa-clock" style="font-size: 2.5rem; color: #CBD5E1;"></i>
                                    <p class="small mt-2 mb-0">Aucune activité récente</p>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="card border-0 rounded-4 shadow-sm fade-in">
                        <div class="card-body p-4">
                            <h6 class="fw-bold mb-3" style="color: #0A2540;">
                                <i class="fas fa-bolt me-2" style="color: #D4AF37;"></i> Actions rapides
                            </h6>
                            <div class="row g-2">
                                <div class="col-6 col-md-4">
                                    <a href="admin_inscription.php" class="quick-action-b">
                                        <i class="fas fa-user-plus" style="color: #1E3A8A;"></i>
                                        <span>Inscrire élève</span>
                                    </a>
                                </div>
                                <div class="col-6 col-md-4">
                                    <a href="admin_impayes.php" class="quick-action-b">
                                        <i class="fas fa-exclamation-triangle" style="color: #EF4444;"></i>
                                        <span>Retards</span>
                                    </a>
                                </div>
                                <div class="col-6 col-md-4">
                                    <a href="gestionnaire_rapports.php" class="quick-action-b">
                                        <i class="fas fa-file-alt" style="color: #8B5CF6;"></i>
                                        <span>Consulter rapports</span>
                                    </a>
                                </div>
                                <div class="col-6 col-md-4">
                                    <a href="gestionnaire_listes_paiement.php" class="quick-action-b">
                                        <i class="fas fa-list" style="color: #EF4444;"></i>
                                        <span>Listes de paiement</span>
                                    </a>
                                </div>
                                <div class="col-6 col-md-4">
                                    <a href="admin_paiements.php" class="quick-action-b">
                                        <i class="fas fa-money-bill-wave" style="color: #10B981;"></i>
                                        <span>Paiements</span>
                                    </a>
                                </div>
                                <div class="col-6 col-md-4">
                                    <a href="gestionnaire_caisses.php" class="quick-action-b">
                                        <i class="fas fa-coins" style="color: #D4AF37;"></i>
                                        <span>Caisses</span>
                                    </a>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

            </div>

            <!-- LISTE ENSEIGNANTS À PAYER -->
            <?php if (!empty($teachersToPay)): ?>
            <div class="card border-0 rounded-4 shadow-sm mb-4 fade-in">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-chalkboard-teacher me-2" style="color: #D4AF37;"></i> Enseignants à payer - Liste active
                        </h6>
                        <a href="gestionnaire_paiements.php" class="btn btn-sm rounded-pill fw-semibold"
                           style="background: linear-gradient(135deg, #10B981, #059669); color: white; border: none;">
                            <i class="fas fa-arrow-right me-1"></i> Payer maintenant
                        </a>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Code</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Nom complet</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Spécialité</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Montant à payer</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Statut</th>
                                    <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($teachersToPay as $teacher): ?>
                                <tr>
                                    <td><small class="text-secondary"><?= htmlspecialchars($teacher['code_enseignant'] ?? '') ?></small></td>
                                    <td><strong style="color: #0A2540;"><?= htmlspecialchars(($teacher['prenom'] ?? '') . ' ' . ($teacher['nom'] ?? '')) ?></strong></td>
                                    <td class="text-secondary small"><?= htmlspecialchars($teacher['matiere'] ?? '') ?></td>
                                    <td><strong style="color: #0A2540;"><?= number_format($teacher['montant_a_payer'] ?? 0, 0, ',', ' ') ?> FCFA</strong></td>
                                    <td><span class="badge-statut-b warning"><i class="fas fa-clock"></i> En attente</span></td>
                                    <td class="text-end">
                                        <a href="gestionnaire_paiements.php" class="btn btn-sm rounded-pill fw-semibold"
                                           style="background: #1E3A8A; color: white; border: none;">
                                            <i class="fas fa-hand-holding-usd me-1"></i> Payer
                                        </a>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- FOOTER -->
            <div class="text-center text-secondary py-4 mt-4 border-top">
                <small>&copy; <?= date('Y') ?> <span style="font-family: 'Playfair Display', serif; font-weight: 700; color: #1E3A8A;">Centre Scolaire Henri Asnath</span> — Tous droits réservés</small>
            </div>

        </div>
    </main>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<!-- Chart.js : chargé une seule fois, version fixée -->
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
<script>
    // Données des 90 derniers jours, filtrées ensuite selon la période choisie
    const allLabels  = <?= json_encode($chartData['labels']) ?>;
    const allAmounts = <?= json_encode($chartData['amounts']) ?>;
    const allCounts  = <?= json_encode($chartData['counts']) ?>;

    const paymentChart = new Chart(document.getElementById('paymentChart'), {
        type: 'bar',
        data: {
            labels: [],
            datasets: [
                {
                    label: 'Montant décaissé (FCFA)',
                    data: [],
                    backgroundColor: 'rgba(30, 58, 138, 0.8)',
                    borderColor: 'rgba(30, 58, 138, 1)',
                    borderWidth: 2,
                    borderRadius: 4,
                    yAxisID: 'y'
                },
                {
                    label: "Nombre d'enseignants payés",
                    data: [],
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
            animation: false,
            plugins: {
                legend: { display: true, position: 'top', labels: { usePointStyle: true, boxWidth: 10, padding: 15 } }
            },
            scales: {
                y: {
                    beginAtZero: true,
                    position: 'left',
                    ticks: {
                        callback: function (v) {
                            if (v >= 1000000) return (v / 1000000).toFixed(1) + 'M';
                            if (v >= 1000)    return (v / 1000).toFixed(0) + 'k';
                            return v;
                        }
                    }
                },
                y1: { beginAtZero: true, position: 'right', grid: { drawOnChartArea: false }, ticks: { stepSize: 1 } },
                x: { grid: { display: false } }
            }
        }
    });

    function updateChart(days) {
        days = parseInt(days, 10);
        paymentChart.data.labels           = allLabels.slice(-days);
        paymentChart.data.datasets[0].data = allAmounts.slice(-days);
        paymentChart.data.datasets[1].data = allCounts.slice(-days);
        paymentChart.update();
    }

    document.getElementById('chartPeriod').addEventListener('change', function (e) {
        updateChart(e.target.value);
    });
    updateChart(document.getElementById('chartPeriod').value);
</script>
</body>
</html>