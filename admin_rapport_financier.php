<?php
// rapports_financiers.php - Page DAF / Administrateur pour la gestion des rapports financiers
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// ✅ get_dashboard_url.php est optionnel — on l'inclut s'il existe
$has_helper = file_exists(__DIR__ . '/get_dashboard_url.php');
if ($has_helper) {
    require_once 'get_dashboard_url.php';
}

// Vérification du rôle (DAF, DG, DGA, PROMOTEUR, COMPTABLE)
$role_nom = $_SESSION['role_nom'] ?? '';
$roles_autorises = ['DAF', 'DG', 'DGA', 'PROMOTEUR', 'COMPTABLE'];

if (!in_array($role_nom, $roles_autorises)) {
    header('Location: acces_refuse.php');
    exit;
}

$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';

// =====================================================
// ✅ DÉTECTION DYNAMIQUE DU TABLEAU DE BORD SELON LE RÔLE
// =====================================================
$dashboard_url = '';

// 1) Essayer d'abord le helper s'il existe
if ($has_helper && function_exists('getDashboardUrl')) {
    $dashboard_url = getDashboardUrl($role_nom, $type_utilisateur);
}

// 2) Fallback : mapping direct par rôle
if (empty($dashboard_url)) {
    $role_upper = strtoupper(trim($role_nom));

    $map_dashboards = [
        'SUPERVISEUR'             => 'admin_superviseur.php',
        'DAF'                     => 'admin_daf.php',
        'DG'                      => 'admin_dg.php',
        'DGA'                     => 'admin_dga.php',
        'PROMOTEUR'               => 'admin.php',
        'RESPONSABLE_PEDAGOGIQUE' => 'admin_responsable_dashboard.php',
        'DIRECTEUR_ETUDES'        => 'admin_responsable_dashboard.php',
        'ADMIN'                   => 'admin.php',
        'GESTIONNAIRE'            => 'gestionnaire_dashboard.php',
        'COMPTABLE'               => 'admin_comptable.php',
        'CAISSE'                  => 'gestionnaire_dashboard.php',
        'ENSEIGNANT'              => 'enseignant_dashboard.php',
        'PARENT'                  => 'parent_dashboard.php',
    ];

    if (isset($map_dashboards[$role_upper])) {
        $dashboard_url = $map_dashboards[$role_upper];
    } else {
        $dashboard_url = 'index.php';
    }

    if (!file_exists(__DIR__ . '/' . $dashboard_url)) {
        if ($role_upper === 'RESPONSABLE_PEDAGOGIQUE' && file_exists(__DIR__ . '/admin_responsable_dashboard.php')) {
            $dashboard_url = 'admin_responsable_dashboard.php';
        } else {
            $dashboard_url = 'index.php';
        }
    }
}

// Récupérer les infos de l'utilisateur connecté (pour la sidebar)
$user_id = (int)$_SESSION['user_id'];
$user = [];
try {
    if ($type_utilisateur === 'utilisateur') {
        $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ? LIMIT 1");
    } else {
        $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ? LIMIT 1");
    }
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
} catch (PDOException $e) { $user = []; }

// =========================================================
// FONCTIONS
// =========================================================
function getRapportsFinanciers(PDO $pdo): array {
    try {
        $stmt = $pdo->query("SELECT * FROM rapports_financiers ORDER BY date_creation DESC");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return [];
    }
}

function getRapportById(PDO $pdo, int $reportId): ?array {
    try {
        $stmt = $pdo->prepare("SELECT * FROM rapports_financiers WHERE id_rapport = ?");
        $stmt->execute([$reportId]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result ?: null;
    } catch (PDOException $e) {
        return null;
    }
}

function updateRapportStatut(PDO $pdo, int $reportId, string $statut): bool {
    try {
        $stmt = $pdo->prepare("UPDATE rapports_financiers SET statut = ? WHERE id_rapport = ?");
        return $stmt->execute([$statut, $reportId]);
    } catch (PDOException $e) {
        return false;
    }
}

function validerRapport(PDO $pdo, int $reportId): bool {
    return updateRapportStatut($pdo, $reportId, 'valide');
}

function rejeterRapport(PDO $pdo, int $reportId): bool {
    return updateRapportStatut($pdo, $reportId, 'rejete');
}

function calculerTotalMontants(array $rapports): float {
    $total = 0.0;
    foreach ($rapports as $rapport) {
        $total += (float)($rapport['montant'] ?? 0);
    }
    return $total;
}

function calculerSoldeFinal(float $montant, float $solde): float {
    return $solde + $montant;
}

function getExpediteurNom(PDO $pdo, int $expediteurId): ?string {
    try {
        $stmt = $pdo->prepare("SELECT CONCAT(nom, ' ', prenom) AS nom_complet FROM utilisateurs WHERE id_utilisateur = ?");
        $stmt->execute([$expediteurId]);
        $result = $stmt->fetchColumn();
        return $result ?: null;
    } catch (PDOException $e) {
        return null;
    }
}

// =========================================================
// TRAITEMENT DES ACTIONS (POST)
// =========================================================
$message = '';
$message_type = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'valider' && isset($_POST['id_rapport'])) {
        if (validerRapport($pdo, (int)$_POST['id_rapport'])) {
            $message = 'Rapport validé avec succès.';
            $message_type = 'success';
        } else {
            $message = 'Erreur lors de la validation.';
            $message_type = 'error';
        }
    }
    
    if ($_POST['action'] === 'rejeter' && isset($_POST['id_rapport'])) {
        if (rejeterRapport($pdo, (int)$_POST['id_rapport'])) {
            $message = 'Rapport rejeté.';
            $message_type = 'success';
        } else {
            $message = 'Erreur lors du rejet.';
            $message_type = 'error';
        }
    }
}

// =========================================================
// RÉCUPÉRATION DES DONNÉES
// =========================================================
$rapports = getRapportsFinanciers($pdo);
$total_global = calculerTotalMontants($rapports);
$solde_initial = 1000000;
$solde_final = calculerSoldeFinal($total_global, $solde_initial);

// Stats
$nb_total = count($rapports);
$nb_valides = 0;
$nb_rejetes = 0;
$nb_attente = 0;
foreach ($rapports as $r) {
    $s = $r['statut'] ?? 'en_attente';
    if ($s === 'valide')     $nb_valides++;
    elseif ($s === 'rejete') $nb_rejetes++;
    else                     $nb_attente++;
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Rapports Financiers - CSHA</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        .fw-black { font-weight: 900 !important; }
        .min-w-0  { min-width: 0 !important; }
        @media (min-width: 992px) { main { margin-left: 260px !important; } }
        body { font-family: 'Inter', sans-serif; background: #F1F5F9; color: #1e293b; }

        .badge-statut {
            display: inline-block; padding: 5px 14px; border-radius: 50rem;
            font-size: 0.72rem; font-weight: 700; text-transform: uppercase;
        }
        .badge-statut.valide       { background: #DCFCE7; color: #166534; }
        .badge-statut.rejete       { background: #FEE2E2; color: #991B1B; }
        .badge-statut.en_attente   { background: #FEF3C7; color: #92400E; }
        .badge-statut.traite       { background: #F1F5F9; color: #64748B; }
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
                <p class="text-uppercase fw-bold mb-2 px-2 mt-2" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Principal</p>
                <a href="<?= htmlspecialchars($dashboard_url) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-tachometer-alt" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
                <a href="rapports_financiers.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-file-invoice-dollar" style="width: 20px; text-align: center;"></i> Rapports financiers</a>
                <a href="admin_inscriptions.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-clipboard-list" style="width: 20px; text-align: center;"></i> Inscriptions</a>
                <a href="admin_paiements.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-money-bill-wave" style="width: 20px; text-align: center;"></i> Paiements</a>
                <a href="admin_caisses.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-wallet" style="width: 20px; text-align: center;"></i> Caisse</a>
                <a href="admin_messagerie.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-envelope" style="width: 20px; text-align: center;"></i> Messagerie</a>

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
                    <?= strtoupper(substr($user['prenom'] ?? 'C', 0, 1) . substr($user['nom'] ?? 'S', 0, 1)) ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= htmlspecialchars(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? '')) ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        <?= htmlspecialchars($role_nom ?: 'Utilisateur') ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <p class="text-uppercase fw-bold mb-2 px-2 mt-2" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Principal</p>
            <a href="<?= htmlspecialchars($dashboard_url) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-tachometer-alt" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
            <a href="admin_rapport_financier.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-file-invoice-dollar" style="width: 20px; text-align: center;"></i> Rapports financiers</a>
            <a href="admin_inscriptions.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-clipboard-list" style="width: 20px; text-align: center;"></i> Inscriptions</a>
            <a href="admin_paiements.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-money-bill-wave" style="width: 20px; text-align: center;"></i> Paiements</a>
            <a href="admin_caisses.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-wallet" style="width: 20px; text-align: center;"></i> Caisse</a>
            <a href="admin_messagerie.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-envelope" style="width: 20px; text-align: center;"></i> Messagerie</a>
        </nav>

        <div class="p-3 border-top border-white border-opacity-10">
            <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
        </div>
    </aside>

    <main class="flex-grow-1" style="min-width: 0;">
        <div class="p-3 p-lg-4">

            <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
                <div class="d-flex align-items-center gap-3">
                    <button class="btn d-lg-none border-0 p-2" type="button"
                            data-bs-toggle="offcanvas" data-bs-target="#sidebarMobile"
                            style="background: white; box-shadow: 0 2px 10px rgba(0,0,0,0.08);">
                        <i class="fas fa-bars" style="color: #0A2540; font-size: 1.2rem;"></i>
                    </button>
                    <div>
                        <h4 class="fw-black mb-1" style="font-family: 'Playfair Display', serif; color: #0A2540;">
                            <i class="fas fa-file-invoice-dollar me-2" style="color: #D4AF37;"></i>
                            Rapports Financiers
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-info-circle me-1" style="color: #D4AF37;"></i>
                            Validation et suivi des rapports financiers
                        </p>
                    </div>
                </div>
                <div class="d-flex gap-2 flex-wrap">
                    <a href="<?= htmlspecialchars($dashboard_url) ?>" class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: 1px solid rgba(10, 37, 64, 0.15); padding: 8px 18px;">
                        <i class="fas fa-arrow-left me-1"></i> Retour au tableau de bord
                    </a>
                    <a href="logout.php" class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(220, 38, 38, 0.08); color: #DC2626; border: 1px solid rgba(220, 38, 38, 0.15); padding: 8px 18px;">
                        <i class="fas fa-sign-out-alt me-1"></i> Déconnexion
                    </a>
                </div>
            </div>

            <?php if ($message): ?>
                <div class="alert alert-<?= $message_type === 'success' ? 'success' : 'danger' ?> alert-dismissible fade show rounded-4 border-0 shadow-sm" role="alert">
                    <i class="fas fa-<?= $message_type === 'success' ? 'check-circle' : 'exclamation-circle' ?> me-1"></i>
                    <?= htmlspecialchars($message) ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <!-- STATISTIQUES -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #2563EB !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(37, 99, 235, 0.12); color: #2563EB; font-size: 1.3rem;">
                                <i class="fas fa-coins"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.1rem; color: #2563EB;"><?= number_format($total_global, 0, ',', ' ') ?> F</div>
                        <div class="small text-secondary fw-semibold">Total Global</div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #10B981 !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.3rem;">
                                <i class="fas fa-wallet"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.1rem; color: #059669;"><?= number_format($solde_initial, 0, ',', ' ') ?> F</div>
                        <div class="small text-secondary fw-semibold">Solde Initial</div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #F59E0B !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(245, 158, 11, 0.12); color: #D97706; font-size: 1.3rem;">
                                <i class="fas fa-balance-scale"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.1rem; color: #D97706;"><?= number_format($solde_final, 0, ',', ' ') ?> F</div>
                        <div class="small text-secondary fw-semibold">Solde Final Estimé</div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #EF4444 !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(239, 68, 68, 0.12); color: #DC2626; font-size: 1.3rem;">
                                <i class="fas fa-file-alt"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.5rem; color: #DC2626;"><?= $nb_total ?></div>
                        <div class="small text-secondary fw-semibold">Total rapports</div>
                    </div>
                </div>
            </div>

            <div class="row g-3 mb-4">
                <div class="col-md-4">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #10B981 !important;">
                        <div class="fw-black" style="font-size: 1.5rem; color: #059669;"><?= $nb_valides ?></div>
                        <div class="small text-secondary fw-semibold">Validés</div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #F59E0B !important;">
                        <div class="fw-black" style="font-size: 1.5rem; color: #D97706;"><?= $nb_attente ?></div>
                        <div class="small text-secondary fw-semibold">En attente</div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #EF4444 !important;">
                        <div class="fw-black" style="font-size: 1.5rem; color: #DC2626;"><?= $nb_rejetes ?></div>
                        <div class="small text-secondary fw-semibold">Rejetés</div>
                    </div>
                </div>
            </div>

            <!-- LISTE -->
            <div class="card border-0 rounded-4 shadow-sm">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-list me-2" style="color: #D4AF37;"></i>
                            Liste des Rapports
                            <span class="badge rounded-pill ms-2" style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.7rem; padding: 5px 12px;"><?= $nb_total ?></span>
                        </h6>
                    </div>

                    <?php if (empty($rapports)): ?>
                        <div class="text-center py-5 text-secondary">
                            <i class="fas fa-inbox" style="font-size: 2.5rem; color: #CBD5E1;"></i>
                            <h6 class="mt-3 fw-bold" style="color: #0A2540;">Aucun rapport financier</h6>
                            <p class="small mb-0">Aucun rapport n'a encore été enregistré.</p>
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">ID</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Titre</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Expéditeur</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Montant</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Statut</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($rapports as $rapport): 
                                        $statut = $rapport['statut'] ?? 'en_attente';
                                        $badge_class = $statut;
                                    ?>
                                    <tr>
                                        <td><strong style="color: #0A2540;">#<?= (int)$rapport['id_rapport'] ?></strong></td>
                                        <td><?= htmlspecialchars($rapport['titre']) ?></td>
                                        <td class="text-secondary small">
                                            <?php 
                                            $nom_expediteur = getExpediteurNom($pdo, (int)$rapport['id_utilisateur']);
                                            echo htmlspecialchars($nom_expediteur ?? 'Inconnu');
                                            ?>
                                        </td>
                                        <td class="text-end"><strong style="color: #0A2540;"><?= number_format((float)$rapport['montant'], 0, ',', ' ') ?> FCFA</strong></td>
                                        <td>
                                            <span class="badge-statut <?= $badge_class ?>">
                                                <?= htmlspecialchars(str_replace('_', ' ', $statut)) ?>
                                            </span>
                                        </td>
                                        <td class="text-end">
                                            <?php if ($statut === 'en_attente'): ?>
                                                <form method="POST" style="display:inline;">
                                                    <input type="hidden" name="action" value="valider">
                                                    <input type="hidden" name="id_rapport" value="<?= (int)$rapport['id_rapport'] ?>">
                                                    <button type="submit" class="btn btn-sm rounded-pill fw-semibold px-3"
                                                            style="background: #10B981; color: white; border: none; font-size: 0.75rem;"
                                                            onclick="return confirm('Valider ce rapport ?')">
                                                        <i class="fas fa-check me-1"></i> Valider
                                                    </button>
                                                </form>
                                                <form method="POST" style="display:inline;">
                                                    <input type="hidden" name="action" value="rejeter">
                                                    <input type="hidden" name="id_rapport" value="<?= (int)$rapport['id_rapport'] ?>">
                                                    <button type="submit" class="btn btn-sm rounded-pill fw-semibold px-3"
                                                            style="background: #DC2626; color: white; border: none; font-size: 0.75rem;"
                                                            onclick="return confirm('Rejeter ce rapport ?')">
                                                        <i class="fas fa-times me-1"></i> Rejeter
                                                    </button>
                                                </form>
                                            <?php else: ?>
                                                <span class="badge-statut traite"><i class="fas fa-lock me-1"></i> Traité</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="text-center text-secondary py-4 mt-4 border-top">
                <small>&copy; <?= date('Y') ?> Centre Scolaire Henri Asnath — Tous droits réservés</small>
            </div>
        </div>
    </main>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>