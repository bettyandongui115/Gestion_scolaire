<?php
// =====================================================
// SUIVI DES DETTES ET SOLDES - Version corrigée
// =====================================================
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';
require_once 'get_dashboard_url.php';

$roles_autorises = ['DAF', 'ADMIN', 'GESTIONNAIRE', 'COMPTABLE', 'DIRECTEUR_ETUDES'];
$role_session = strtoupper($_SESSION['role_nom'] ?? $_SESSION['role'] ?? '');
if (!in_array($role_session, $roles_autorises)) {
    header('Location: acces_refuse.php');
    exit;
}

$user_id = (int)$_SESSION['user_id'];
$user_role = $role_session;
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';

$dashboard_url = getDashboardUrl($user_role, $type_utilisateur);

$user = null;
if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ? LIMIT 1");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
}
if (!$user) {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ? AND actif = 1 LIMIT 1");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
}
if (!$user) {
    $user = ['prenom' => 'Utilisateur', 'nom' => ''];
}

function formatMontant(float $montant): string {
    $signe = $montant < 0 ? '-' : '';
    return $signe . number_format(abs($montant), 0, ',', ' ') . ' FCFA';
}

/**
 * Badge basé sur le solde RÉEL.
 *   - Si négatif → avance : on affiche le montant exact (en positif)
 *   - Si 0        → à jour
 *   - Si > 0      → retard (léger / important)
 */
function getBadgeStatut(float $solde_reel): string {
    if ($solde_reel < 0) {
        $montant_avance = abs($solde_reel);
        return '<span class="badge-statut dettes-avance" title="A payé plus que dû">'
             . '<i class="fas fa-piggy-bank"></i> Avance : ' . formatMontant($montant_avance)
             . '</span>';
    } elseif ($solde_reel == 0) {
        return '<span class="badge-statut dettes-ok"><i class="fas fa-check-circle"></i> À jour</span>';
    } elseif ($solde_reel <= 50000) {
        return '<span class="badge-statut dettes-warn"><i class="fas fa-clock"></i> Retard léger</span>';
    } else {
        return '<span class="badge-statut dettes-danger"><i class="fas fa-exclamation-triangle"></i> Retard important</span>';
    }
}

$filtre_classe = isset($_GET['classe']) ? (int)$_GET['classe'] : 0;
$filtre_niveau = isset($_GET['niveau']) ? (int)$_GET['niveau'] : 0;
$filtre_statut = isset($_GET['statut']) ? $_GET['statut'] : 'tous';
$search = isset($_GET['search']) ? trim($_GET['search']) : '';

$classes = [];
$niveaux = [];
try {
    $classes = $pdo->query("SELECT id_classe, libelle FROM classes ORDER BY libelle")->fetchAll();
    $niveaux = $pdo->query("SELECT id_niveau, libelle FROM niveaux ORDER BY libelle")->fetchAll();
} catch (PDOException $e) {}

$sql = "
    SELECT 
        e.id_eleve, e.nom, e.prenom, e.matricule,
        c.id_classe, c.libelle AS classe_libelle,
        n.id_niveau, n.libelle AS niveau_libelle,
        COALESCE((SELECT SUM(i.montant_net) FROM inscriptions i WHERE i.id_eleve = e.id_eleve AND i.statut != 'annule'), 0) AS total_dû,
        COALESCE((SELECT SUM(p.montant_paye) FROM paiements p WHERE p.id_eleve = e.id_eleve AND p.statut = 'valide'), 0) AS total_paye
    FROM eleves e
    LEFT JOIN inscriptions ins ON ins.id_eleve = e.id_eleve
    LEFT JOIN classes c ON c.id_classe = ins.id_classe
    LEFT JOIN niveaux n ON n.id_niveau = c.id_niveau
    WHERE e.statut = 'ACTIF'
";
$params = [];

if (!empty($search)) {
    $sql .= " AND (e.nom LIKE ? OR e.prenom LIKE ? OR e.matricule LIKE ?)";
    $params[] = '%' . $search . '%';
    $params[] = '%' . $search . '%';
    $params[] = '%' . $search . '%';
}
if ($filtre_classe > 0) {
    $sql .= " AND c.id_classe = ?";
    $params[] = $filtre_classe;
}
if ($filtre_niveau > 0) {
    $sql .= " AND n.id_niveau = ?";
    $params[] = $filtre_niveau;
}

$sql .= " GROUP BY e.id_eleve, c.id_classe ORDER BY n.libelle ASC, c.libelle ASC, e.nom ASC, e.prenom ASC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$eleves = $stmt->fetchAll();

// ============================================================
// Calcul des soldes
//   - solde_reel  : dû - payé (peut être négatif = avance)
//                   → sert au badge et à la carte "Total avances"
//   - solde       : max(0, solde_reel)
//                   → montant AFFICHÉ, jamais négatif
// ============================================================
foreach ($eleves as &$e) {
    $e['solde_reel'] = $e['total_dû'] - $e['total_paye'];
    $e['solde']      = max(0, $e['solde_reel']);
}
unset($e);

// Filtres statut — basés sur le solde RÉEL
if ($filtre_statut === 'a_jour') {
    $eleves = array_filter($eleves, function($e) { return $e['solde_reel'] <= 0; });
} elseif ($filtre_statut === 'retard') {
    $eleves = array_filter($eleves, function($e) { return $e['solde_reel'] > 0; });
}

$peut_voir_montants = in_array($user_role, ['DAF', 'COMPTABLE', 'ADMIN', 'DIRECTEUR_ETUDES']);

if ($peut_voir_montants) {
    $total_dû       = array_sum(array_column($eleves, 'total_dû'));
    $total_paye     = array_sum(array_column($eleves, 'total_paye'));
    $total_solde    = array_sum(array_column($eleves, 'solde'));   // plafonné à 0 par élève
    $total_avances  = array_sum(array_map(function($e) {
        return $e['solde_reel'] < 0 ? abs($e['solde_reel']) : 0;
    }, $eleves));
} else {
    $total_dû = $total_paye = $total_solde = $total_avances = 0;
}

$nb_eleves  = count($eleves);
$nb_retard  = count(array_filter($eleves, function($e) { return $e['solde_reel'] > 0; }));

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    if (!$peut_voir_montants) {
        header('Location: suivi_dettes_soldes.php?error=no_permission');
        exit;
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=suivi_dettes_' . date('Y-m-d') . '.csv');
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Niveau', 'Classe', 'Matricule', 'Nom', 'Prénom', 'Total dû', 'Total payé', 'Solde', 'Avance', 'Statut']);
    foreach ($eleves as $e) {
        if ($e['solde_reel'] < 0) {
            $statut = 'Avance';
            $avance = abs($e['solde_reel']);
        } elseif ($e['solde_reel'] == 0) {
            $statut = 'À jour';
            $avance = 0;
        } else {
            $statut = 'Retard';
            $avance = 0;
        }

        fputcsv($output, [
            $e['niveau_libelle'] ?? '',
            $e['classe_libelle'] ?? '',
            $e['matricule'], $e['nom'], $e['prenom'],
            $e['total_dû'], $e['total_paye'], $e['solde'], $avance,
            $statut
        ]);
    }
    fclose($output);
    exit;
}

// Groupes niveau / classe — on agrège le solde AFFICHÉ (plafonné)
$groupes = [];
foreach ($eleves as $e) {
    $niveau = $e['niveau_libelle'] ?? 'Sans niveau';
    $classe = $e['classe_libelle'] ?? 'Sans classe';
    if (!isset($groupes[$niveau])) {
        $groupes[$niveau] = ['total_dû' => 0, 'total_paye' => 0, 'total_solde' => 0, 'classes' => []];
    }
    if (!isset($groupes[$niveau]['classes'][$classe])) {
        $groupes[$niveau]['classes'][$classe] = ['total_dû' => 0, 'total_paye' => 0, 'total_solde' => 0, 'eleves' => []];
    }
    $groupes[$niveau]['classes'][$classe]['eleves'][] = $e;
    $groupes[$niveau]['classes'][$classe]['total_dû']    += $e['total_dû'];
    $groupes[$niveau]['classes'][$classe]['total_paye']  += $e['total_paye'];
    $groupes[$niveau]['classes'][$classe]['total_solde'] += $e['solde'];
    $groupes[$niveau]['total_dû']    += $e['total_dû'];
    $groupes[$niveau]['total_paye']  += $e['total_paye'];
    $groupes[$niveau]['total_solde'] += $e['solde'];
}

if ($peut_voir_montants) {
    $grand_total_dû    = array_sum(array_column($groupes, 'total_dû'));
    $grand_total_paye  = array_sum(array_column($groupes, 'total_paye'));
    $grand_total_solde = array_sum(array_column($groupes, 'total_solde'));
} else {
    $grand_total_dû = $grand_total_paye = $grand_total_solde = 0;
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Suivi des dettes et soldes - CSHA</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        .fw-black { font-weight: 900 !important; }
        .min-w-0  { min-width: 0 !important; }
        @media (min-width: 992px) { main { margin-left: 260px !important; } }
        body { font-family: 'Inter', sans-serif; background: #F1F5F9; color: #1e293b; }

        .badge-statut { display: inline-flex; align-items: center; gap: 6px; padding: 4px 12px; border-radius: 50rem; font-size: 0.68rem; font-weight: 700; }
        .badge-statut.dettes-ok     { background: #DCFCE7; color: #166534; }
        .badge-statut.dettes-warn   { background: #FEF3C7; color: #92400E; }
        .badge-statut.dettes-danger { background: #FEE2E2; color: #991B1B; }
        .badge-statut.dettes-avance { background: #DBEAFE; color: #1E40AF; }

        /* Lignes groupes */
        tr.niveau-group { background: #1E3A8A !important; color: white; cursor: pointer; user-select: none; }
        tr.niveau-group:hover { background: #2A4BA8 !important; }
        tr.niveau-group td { background: #1E3A8A; color: white; padding: 14px 18px; font-weight: 700; border-top: 3px solid #D4AF37; }
        tr.niveau-group .toggle-icon { display: inline-block; width: 20px; transition: transform 0.2s; }

        tr.classe-group { cursor: pointer; user-select: none; }
        tr.classe-group:hover { background: #CBD5E1 !important; }
        tr.classe-group td { background: #E2E8F0; padding: 11px 18px 11px 45px; font-weight: 600; color: #0A2540; border-top: 2px solid #F1F5F9; }
        tr.classe-group .toggle-icon { display: inline-block; width: 20px; transition: transform 0.2s; }

        tr.eleve-row { display: none; background: white; }
        tr.eleve-row.visible { display: table-row; }
        tr.eleve-row:hover { background: #F8FAFC; }
        tr.eleve-row td:first-child { padding-left: 70px; }

        tr.total-general td { background: #0A2540; color: white; font-weight: 800; padding: 14px 18px; font-size: 0.95rem; border-top: 3px solid #D4AF37; }

        @media print {
            body { background: white; }
            .sidebar, .topbar-actions, .filters-card, .no-print { display: none !important; }
            main { margin-left: 0 !important; }
            tr.niveau-group td { background: #1E3A8A !important; color: white !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            tr.classe-group td { background: #E2E8F0 !important; color: #0A2540 !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            tr.eleve-row { display: table-row !important; }
            tr.total-general td { background: #0A2540 !important; color: white !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            .badge-statut { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        }
    </style>
</head>
<body>

<div class="d-flex" style="min-height: 100vh;">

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
                <a href="<?= htmlspecialchars($dashboard_url) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-tachometer-alt" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
                <a href="admin_rapport_financier.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-chart-pie" style="width: 20px; text-align: center;"></i> Rapport financier</a>
                <a href="suivi_dettes_soldes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-hand-holding-usd" style="width: 20px; text-align: center;"></i> Suivi des dettes</a>
                <a href="admin_inscriptions.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-clipboard-list" style="width: 20px; text-align: center;"></i> Inscriptions</a>
                <a href="admin_paiements.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-money-bill-wave" style="width: 20px; text-align: center;"></i> Paiements</a>
                <a href="admin_caisses.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-cash-register" style="width: 20px; text-align: center;"></i> Caisses</a>

                <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mt-4 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
            </div>
        </div>
    </div>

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
                    <?= strtoupper(substr($user['prenom'] ?? 'U', 0, 1)) ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= htmlspecialchars(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? 'Utilisateur')) ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase" style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        <?= htmlspecialchars($user_role) ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <a href="<?= htmlspecialchars($dashboard_url) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-tachometer-alt" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
            <a href="admin_rapport_financier.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-chart-pie" style="width: 20px; text-align: center;"></i> Rapport financier</a>
            <a href="suivi_dettes_soldes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-hand-holding-usd" style="width: 20px; text-align: center;"></i> Suivi des dettes</a>
            <a href="admin_inscriptions.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-clipboard-list" style="width: 20px; text-align: center;"></i> Inscriptions</a>
            <a href="admin_paiements.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-money-bill-wave" style="width: 20px; text-align: center;"></i> Paiements</a>
            <a href="admin_caisses.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-cash-register" style="width: 20px; text-align: center;"></i> Caisses</a>
        </nav>

        <div class="p-3 border-top border-white border-opacity-10">
            <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
        </div>
    </aside>

    <main class="flex-grow-1" style="min-width: 0;">
        <div class="p-3 p-lg-4">

            <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
                <div class="d-flex align-items-center gap-3">
                    <button class="btn d-lg-none border-0 p-2 no-print" type="button"
                            data-bs-toggle="offcanvas" data-bs-target="#sidebarMobile"
                            style="background: white; box-shadow: 0 2px 10px rgba(0,0,0,0.08);">
                        <i class="fas fa-bars" style="color: #0A2540; font-size: 1.2rem;"></i>
                    </button>
                    <div>
                        <h4 class="fw-black mb-1" style="font-family: 'Playfair Display', serif; color: #0A2540;">
                            <i class="fas fa-hand-holding-usd me-2" style="color: #D4AF37;"></i>
                            Suivi des dettes et soldes
                            <span class="badge rounded-pill ms-2" style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; font-size: 0.65rem; padding: 5px 12px;"><?= htmlspecialchars($user_role) ?></span>
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-info-circle me-1" style="color: #D4AF37;"></i>
                            Vue groupée par niveau et par classe
                        </p>
                    </div>
                </div>
                <div class="d-flex gap-2 topbar-actions">
                    <a href="<?= htmlspecialchars($dashboard_url) ?>" class="btn btn-sm rounded-pill fw-semibold no-print"
                       style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: 1px solid rgba(10, 37, 64, 0.15); padding: 8px 18px;">
                        <i class="fas fa-arrow-left me-1"></i> Retour
                    </a>
                    <a href="logout.php" class="btn btn-sm rounded-pill fw-semibold no-print"
                       style="background: rgba(220, 38, 38, 0.08); color: #DC2626; border: 1px solid rgba(220, 38, 38, 0.15); padding: 8px 18px;">
                        <i class="fas fa-sign-out-alt me-1"></i> Déconnexion
                    </a>
                </div>
            </div>

            <!-- STATS -->
            <div class="row g-3 mb-4">
                <?php if ($peut_voir_montants): ?>
                    <div class="col-6 col-lg-3">
                        <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #EF4444 !important;">
                            <div class="small text-secondary fw-semibold mb-1"><i class="fas fa-arrow-up me-1"></i> Total dû</div>
                            <div class="fw-black" style="font-size: 1.1rem; color: #DC2626;"><?= formatMontant($total_dû) ?></div>
                        </div>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #10B981 !important;">
                            <div class="small text-secondary fw-semibold mb-1"><i class="fas fa-arrow-down me-1"></i> Total payé</div>
                            <div class="fw-black" style="font-size: 1.1rem; color: #059669;"><?= formatMontant($total_paye) ?></div>
                        </div>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #8B5CF6 !important;">
                            <div class="small text-secondary fw-semibold mb-1"><i class="fas fa-balance-scale me-1"></i> Solde global</div>
                            <div class="fw-black" style="font-size: 1.1rem; color: <?= $total_solde > 0 ? '#DC2626' : '#059669' ?>;"><?= formatMontant($total_solde) ?></div>
                        </div>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #2563EB !important;">
                            <div class="small text-secondary fw-semibold mb-1"><i class="fas fa-piggy-bank me-1"></i> Total avances</div>
                            <div class="fw-black" style="font-size: 1.1rem; color: #2563EB;"><?= formatMontant($total_avances) ?></div>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="col-6 col-lg-3">
                        <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #2563EB !important;">
                            <div class="small text-secondary fw-semibold mb-1"><i class="fas fa-user-graduate me-1"></i> Élèves</div>
                            <div class="fw-black" style="font-size: 1.5rem; color: #2563EB;"><?= $nb_eleves ?></div>
                        </div>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #F59E0B !important;">
                            <div class="small text-secondary fw-semibold mb-1"><i class="fas fa-school me-1"></i> Niveaux</div>
                            <div class="fw-black" style="font-size: 1.5rem; color: #D97706;"><?= count($groupes) ?></div>
                        </div>
                    </div>
                <?php endif; ?>
                <div class="col-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #F59E0B !important;">
                        <div class="small text-secondary fw-semibold mb-1"><i class="fas fa-exclamation-triangle me-1"></i> Retards</div>
                        <div class="fw-black" style="font-size: 1.1rem; color: #D97706;"><?= $nb_retard ?> / <?= $nb_eleves ?></div>
                    </div>
                </div>
            </div>

            <!-- FILTRES -->
            <div class="card border-0 rounded-4 shadow-sm mb-4 filters-card no-print">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                        <i class="fas fa-filter me-2" style="color: #D4AF37;"></i>
                        Filtres
                    </h6>
                    <form method="GET" action="suivi_dettes_soldes.php" class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label fw-semibold small"><i class="fas fa-search me-1"></i> Recherche</label>
                            <input type="text" name="search" class="form-control rounded-3" value="<?= htmlspecialchars($search) ?>" placeholder="Nom, prénom, matricule">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fw-semibold small"><i class="fas fa-layer-group me-1"></i> Niveau</label>
                            <select name="niveau" class="form-select rounded-3">
                                <option value="0">Tous</option>
                                <?php foreach ($niveaux as $n): ?>
                                    <option value="<?= $n['id_niveau'] ?>" <?= $filtre_niveau == $n['id_niveau'] ? 'selected' : '' ?>><?= htmlspecialchars($n['libelle']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fw-semibold small"><i class="fas fa-door-open me-1"></i> Classe</label>
                            <select name="classe" class="form-select rounded-3">
                                <option value="0">Toutes</option>
                                <?php foreach ($classes as $c): ?>
                                    <option value="<?= $c['id_classe'] ?>" <?= $filtre_classe == $c['id_classe'] ? 'selected' : '' ?>><?= htmlspecialchars($c['libelle']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fw-semibold small"><i class="fas fa-filter me-1"></i> Statut</label>
                            <select name="statut" class="form-select rounded-3">
                                <option value="tous" <?= $filtre_statut === 'tous' ? 'selected' : '' ?>>Tous</option>
                                <option value="a_jour" <?= $filtre_statut === 'a_jour' ? 'selected' : '' ?>>À jour</option>
                                <option value="retard" <?= $filtre_statut === 'retard' ? 'selected' : '' ?>>En retard</option>
                            </select>
                        </div>
                        <div class="col-md-2 d-flex align-items-end">
                            <button type="submit" class="btn rounded-pill fw-semibold w-100"
                                    style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 9px 16px;">
                                <i class="fas fa-filter me-1"></i> Filtrer
                            </button>
                        </div>
                        <div class="col-md-12 d-flex flex-wrap gap-2">
                            <a href="suivi_dettes_soldes.php" class="btn rounded-pill fw-semibold btn-sm"
                               style="background: #94a3b8; color: white; border: none; padding: 7px 14px;">
                                <i class="fas fa-times me-1"></i> Réinitialiser
                            </a>
                            <?php if ($peut_voir_montants): ?>
                                <a href="suivi_dettes_soldes.php?export=csv&<?= http_build_query($_GET) ?>"
                                   class="btn rounded-pill fw-semibold btn-sm"
                                   style="background: #10B981; color: white; border: none; padding: 7px 14px;">
                                    <i class="fas fa-file-csv me-1"></i> Exporter CSV
                                </a>
                            <?php endif; ?>
                            <button type="button" onclick="window.print()"
                                    class="btn rounded-pill fw-semibold btn-sm"
                                    style="background: #8B5CF6; color: white; border: none; padding: 7px 14px;">
                                <i class="fas fa-print me-1"></i> Imprimer
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- TABLEAU -->
            <div class="card border-0 rounded-4 shadow-sm">
                <div class="card-body p-4">
                    <?php if (empty($groupes)): ?>
                        <div class="text-center py-5 text-secondary">
                            <i class="fas fa-user-graduate" style="font-size: 2.5rem; color: #CBD5E1;"></i>
                            <h6 class="mt-3 fw-bold" style="color: #0A2540;">Aucun élève trouvé</h6>
                            <p class="small mb-0">Ajustez vos filtres ou vérifiez qu'il y a des inscriptions.</p>
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Matricule</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Nom & Prénom</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Classe</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Niveau</th>
                                        <?php if ($peut_voir_montants): ?>
                                            <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Total dû</th>
                                            <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Total payé</th>
                                            <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Solde</th>
                                        <?php endif; ?>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Statut</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-end no-print" style="font-size: 0.7rem;">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php
                                    $niveau_index = 0;
                                    foreach ($groupes as $niveau => $data_niveau):
                                        $niveau_index++;
                                        $classe_index = 0;
                                    ?>
                                        <!-- Ligne Niveau -->
                                        <tr class="niveau-group" data-niveau-index="<?= $niveau_index ?>" onclick="toggleNiveau(<?= $niveau_index ?>)">
                                            <td colspan="<?= $peut_voir_montants ? 9 : 6 ?>">
                                                <span class="toggle-icon" id="niveau-icon-<?= $niveau_index ?>"><i class="fas fa-chevron-right"></i></span>
                                                <i class="fas fa-layer-group me-2"></i>
                                                Niveau : <?= htmlspecialchars($niveau) ?>
                                                <?php if ($peut_voir_montants): ?>
                                                    <span class="ms-3 small" style="font-weight:500;">
                                                        <span class="badge rounded-pill me-2" style="background: rgba(255,255,255,0.15); color: white; padding: 4px 12px; font-size: 0.7rem;">Dû : <?= formatMontant($data_niveau['total_dû']) ?></span>
                                                        <span class="badge rounded-pill me-2" style="background: rgba(16,185,129,0.3); color: white; padding: 4px 12px; font-size: 0.7rem;">Payé : <?= formatMontant($data_niveau['total_paye']) ?></span>
                                                        <span class="badge rounded-pill" style="background: rgba(250,204,21,0.3); color: white; padding: 4px 12px; font-size: 0.7rem;">Solde : <?= formatMontant($data_niveau['total_solde']) ?></span>
                                                    </span>
                                                <?php else: ?>
                                                    <span class="ms-3 small" style="font-weight:500;">
                                                        <span class="badge rounded-pill" style="background: rgba(255,255,255,0.15); color: white; padding: 4px 12px; font-size: 0.7rem;"><?= count($data_niveau['classes']) ?> classe(s)</span>
                                                    </span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                        <?php foreach ($data_niveau['classes'] as $classe => $data_classe):
                                            $classe_index++;
                                            $unique_id = $niveau_index . '-' . $classe_index;
                                        ?>
                                            <!-- Ligne Classe -->
                                            <tr class="classe-group"
                                                data-niveau-index="<?= $niveau_index ?>"
                                                data-classe-id="<?= $unique_id ?>"
                                                onclick="toggleClasse('<?= $unique_id ?>')"
                                                style="display:none;">
                                                <td colspan="<?= $peut_voir_montants ? 9 : 6 ?>">
                                                    <span class="toggle-icon" id="classe-icon-<?= $unique_id ?>"><i class="fas fa-chevron-right"></i></span>
                                                    <i class="fas fa-door-open me-2"></i>
                                                    Classe : <?= htmlspecialchars($classe) ?>
                                                    <?php if ($peut_voir_montants): ?>
                                                        <span class="ms-3 small" style="font-weight:500;">
                                                            <span class="badge rounded-pill me-2" style="background: rgba(30,58,138,0.1); color: #1E3A8A; padding: 3px 10px; font-size: 0.68rem;">Dû : <?= formatMontant($data_classe['total_dû']) ?></span>
                                                            <span class="badge rounded-pill me-2" style="background: rgba(16,185,129,0.15); color: #059669; padding: 3px 10px; font-size: 0.68rem;">Payé : <?= formatMontant($data_classe['total_paye']) ?></span>
                                                            <span class="badge rounded-pill" style="background: rgba(250,204,21,0.2); color: #92400E; padding: 3px 10px; font-size: 0.68rem;">Solde : <?= formatMontant($data_classe['total_solde']) ?></span>
                                                        </span>
                                                    <?php else: ?>
                                                        <span class="ms-3 small" style="font-weight:500;">
                                                            <span class="badge rounded-pill" style="background: rgba(30,58,138,0.1); color: #1E3A8A; padding: 3px 10px; font-size: 0.68rem;"><?= count($data_classe['eleves']) ?> élève(s)</span>
                                                        </span>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                            <!-- Lignes Élèves -->
                                            <?php foreach ($data_classe['eleves'] as $e): ?>
                                                <tr class="eleve-row"
                                                    data-niveau-index="<?= $niveau_index ?>"
                                                    data-classe-id="<?= $unique_id ?>">
                                                    <td>
                                                        <code style="color: #B8941F; background: rgba(212, 175, 55, 0.1); padding: 2px 8px; border-radius: 6px; font-size: 0.78rem;"><?= htmlspecialchars($e['matricule']) ?></code>
                                                    </td>
                                                    <td><strong style="color: #0A2540;"><?= htmlspecialchars($e['nom'] . ' ' . $e['prenom']) ?></strong></td>
                                                    <td class="text-secondary small"><?= htmlspecialchars($e['classe_libelle'] ?? '-') ?></td>
                                                    <td class="text-secondary small"><?= htmlspecialchars($e['niveau_libelle'] ?? '-') ?></td>
                                                    <?php if ($peut_voir_montants): ?>
                                                        <td class="text-end" style="color: #DC2626; font-weight: 700;"><?= formatMontant($e['total_dû']) ?></td>
                                                        <td class="text-end" style="color: #059669; font-weight: 700;"><?= formatMontant($e['total_paye']) ?></td>
                                                        <?php /* Montant affiché = plafonné à 0 → jamais négatif */ ?>
                                                        <td class="text-end" style="color: <?= $e['solde'] > 0 ? '#DC2626' : '#059669' ?>; font-weight: 700;"><?= formatMontant($e['solde']) ?></td>
                                                    <?php endif; ?>
                                                    <td><?= getBadgeStatut($e['solde_reel']) ?></td>
                                                    <td class="text-end no-print">
                                                        <div class="d-flex gap-1 justify-content-end">
                                                            <a href="fiche_eleve.php?id=<?= $e['id_eleve'] ?>"
                                                               class="btn btn-sm rounded-circle d-flex align-items-center justify-content-center"
                                                               style="width: 32px; height: 32px; background: #DBEAFE; color: #2563EB; border: none;"
                                                               title="Détail">
                                                                <i class="fas fa-eye"></i>
                                                            </a>
                                                            <a href="admin_paiements.php?eleve=<?= $e['id_eleve'] ?>"
                                                               class="btn btn-sm rounded-circle d-flex align-items-center justify-content-center"
                                                               style="width: 32px; height: 32px; background: #DCFCE7; color: #059669; border: none;"
                                                               title="Paiements">
                                                                <i class="fas fa-credit-card"></i>
                                                            </a>
                                                        </div>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php endforeach; ?>
                                    <?php endforeach; ?>

                                    <!-- Total général -->
                                    <tr class="total-general">
                                        <?php if ($peut_voir_montants): ?>
                                            <td colspan="4" class="text-end"><i class="fas fa-calculator me-2"></i> TOTAL GÉNÉRAL</td>
                                            <td class="text-end"><?= formatMontant($grand_total_dû) ?></td>
                                            <td class="text-end"><?= formatMontant($grand_total_paye) ?></td>
                                            <td class="text-end"><?= formatMontant($grand_total_solde) ?></td>
                                            <td colspan="2"></td>
                                        <?php else: ?>
                                            <td colspan="4" class="text-end"><i class="fas fa-calculator me-2"></i> TOTAL GÉNÉRAL</td>
                                            <td colspan="3">
                                                <?= $nb_eleves ?> élèves répartis dans <?= count($groupes) ?> niveau(x)
                                            </td>
                                        <?php endif; ?>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="text-center text-secondary py-4 mt-4 border-top no-print">
                <small>&copy; <?= date('Y') ?> Centre Scolaire Henri Asnath — Tous droits réservés</small>
            </div>
        </div>
    </main>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
function toggleNiveau(index) {
    var icon = document.getElementById('niveau-icon-' + index);
    var classesDuNiveau = document.querySelectorAll('tr.classe-group[data-niveau-index="' + index + '"]');
    var elevesDuNiveau = document.querySelectorAll('tr.eleve-row[data-niveau-index="' + index + '"]');
    var isOpen = icon.innerHTML.indexOf('fa-chevron-down') !== -1;

    if (isOpen) {
        classesDuNiveau.forEach(function(row) { row.style.display = 'none'; });
        elevesDuNiveau.forEach(function(row) { row.style.display = 'none'; });
        icon.innerHTML = '<i class="fas fa-chevron-right"></i>';
        classesDuNiveau.forEach(function(row) {
            var classeId = row.dataset.classeId;
            var ic = document.getElementById('classe-icon-' + classeId);
            if (ic) ic.innerHTML = '<i class="fas fa-chevron-right"></i>';
        });
    } else {
        classesDuNiveau.forEach(function(row) { row.style.display = 'table-row'; });
        elevesDuNiveau.forEach(function(row) { row.style.display = 'none'; });
        icon.innerHTML = '<i class="fas fa-chevron-down"></i>';
    }
}

function toggleClasse(classeId) {
    var icon = document.getElementById('classe-icon-' + classeId);
    var elevesDeLaClasse = document.querySelectorAll('tr.eleve-row[data-classe-id="' + classeId + '"]');
    var isOpen = icon.innerHTML.indexOf('fa-chevron-down') !== -1;

    if (isOpen) {
        elevesDeLaClasse.forEach(function(row) { row.style.display = 'none'; });
        icon.innerHTML = '<i class="fas fa-chevron-right"></i>';
    } else {
        elevesDeLaClasse.forEach(function(row) { row.style.display = 'table-row'; });
        icon.innerHTML = '<i class="fas fa-chevron-down"></i>';
    }
}

window.addEventListener('beforeprint', function() {
    document.querySelectorAll('tr.classe-group').forEach(function(row) {
        row.style.display = 'table-row';
    });
    document.querySelectorAll('tr.eleve-row').forEach(function(row) {
        row.style.display = 'table-row';
    });
    document.querySelectorAll('.toggle-icon').forEach(function(el) {
        el.innerHTML = '<i class="fas fa-chevron-down"></i>';
    });
});
</script>

</body>
</html>