<?php
// admin_generer_paie.php - Liste des salaires pour génération de fiches avec aperçu détaillé
session_start();
if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';
require_once 'calcul_paie.php';

// ✅ get_dashboard_url.php est optionnel — on l'inclut s'il existe
$has_helper = file_exists(__DIR__ . '/get_dashboard_url.php');
if ($has_helper) {
    require_once 'get_dashboard_url.php';
}

$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom         = $_SESSION['role_nom'] ?? '';
$user_id          = (int)$_SESSION['user_id'];

$acces_autorise  = false;
$roles_autorises = ['DGA', 'DAF', 'DG', 'PROMOTEUR'];

if ($type_utilisateur === 'utilisateur' && in_array($role_nom, $roles_autorises)) {
    $acces_autorise = true;
} elseif ($type_utilisateur === 'personnel' && in_array($role_nom, $roles_autorises)) {
    $acces_autorise = true;
}

if (!$acces_autorise) {
    header('Location: acces_refuse.php');
    exit;
}

// =====================================================
// ✅ FONCTION : LIEN TABLEAU DE BORD SELON LE RÔLE
// =====================================================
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
        default:                        return 'admin_superviseur.php';
    }
}

// =====================================================
// ✅ DÉTECTION DYNAMIQUE DU TABLEAU DE BORD
// =====================================================
$dashboard_url = '';

// 1) Essayer d'abord le helper s'il existe
if ($has_helper && function_exists('getDashboardUrl')) {
    $dashboard_url = getDashboardUrl($role_nom, $type_utilisateur);
}

// 2) Fallback : utiliser la fonction lienTableauDeBord
if (empty($dashboard_url)) {
    $dashboard_url = lienTableauDeBord($role_nom);

    // Vérifier que le fichier existe vraiment, sinon fallback
    if (!file_exists(__DIR__ . '/' . $dashboard_url)) {
        $dashboard_url = 'index.php';
    }
}

// =====================================================
// ✅ RÉCUPÉRATION UTILISATEUR CONNECTÉ (selon son type)
// =====================================================
$user = null;

if ($type_utilisateur === 'personnel') {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ? LIMIT 1");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
} elseif ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("
        SELECT u.*, r.nom_role 
        FROM utilisateurs u
        LEFT JOIN roles r ON u.id_role = r.id_role
        WHERE u.id_utilisateur = ?
        LIMIT 1
    ");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($user && !empty($user['nom_role'])) {
        $role_nom = $user['nom_role'];
    }
}

// Fallback : utilise la session si la BDD ne renvoie rien
if (!$user) {
    $user = [
        'nom'    => $_SESSION['nom']    ?? '',
        'prenom' => $_SESSION['prenom'] ?? ''
    ];
}

// Variables sidebar
$sidebar_prenom    = $_SESSION['prenom'] ?? ($user['prenom'] ?? '');
$sidebar_nom       = $_SESSION['nom']    ?? ($user['nom']    ?? '');
$sidebar_initiales = strtoupper(substr($sidebar_prenom, 0, 1) . substr($sidebar_nom, 0, 1));
$sidebar_fullname  = trim($sidebar_prenom . ' ' . $sidebar_nom);

// Libellé lisible du rôle
$role_libelle = ucwords(strtolower(str_replace('_', ' ', $role_nom)));

// =====================================================
// RÉCUPÉRATION DES SALAIRES
// =====================================================
$mois  = (int)($_GET['mois'] ?? date('m'));
$annee = (int)($_GET['annee'] ?? date('Y'));

$stmt = $pdo->prepare("SELECT * FROM salaires WHERE mois = ? AND annee = ? ORDER BY nom_employe ASC");
$stmt->execute([$mois, $annee]);
$salaires = $stmt->fetchAll(PDO::FETCH_ASSOC);

foreach ($salaires as &$salaire) {
    $id_utilisateur = (int)($salaire['id_utilisateur'] ?? 0);
    $type_employe   = $salaire['type_employe'] ?? null;

    if ($id_utilisateur > 0 && $type_employe) {
        try {
            $paie_info   = calculerPaieEmploye($id_utilisateur, $type_employe, $mois, $annee, $pdo);
            $heures_info = getHeuresTravailleesJournalieres($pdo, $id_utilisateur, $type_employe, $mois, $annee);

            $salaire['heures_detail'] = $heures_info;
            $salaire['paie_info']     = $paie_info;
        } catch (Exception $e) {
            $salaire['heures_detail'] = ['heures_travaillees' => 0, 'jours_presents' => 0];
            $salaire['paie_info']     = null;
        }
    }
}
unset($salaire);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Génération fiches de paie - <?= htmlspecialchars(sprintf('%02d/%04d', $mois, $annee)) ?></title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        .fw-black { font-weight: 900 !important; }
        .min-w-0  { min-width: 0 !important; }
        @media (min-width: 992px) { main { margin-left: 260px !important; } }
        body { font-family: 'Inter', sans-serif; background: #F1F5F9; color: #1e293b; }

        .badge-type-emp {
            display: inline-block; padding: 4px 12px; border-radius: 50rem;
            font-size: 0.7rem; font-weight: 700;
        }
        .badge-type-emp.enseignant { background: #DBEAFE; color: #1E40AF; }
        .badge-type-emp.personnel  { background: #DCFCE7; color: #166534; }

        .badge-contrat {
            display: inline-block; padding: 4px 12px; border-radius: 50rem;
            font-size: 0.7rem; font-weight: 700;
        }
        .badge-contrat.fixe { background: #DBEAFE; color: #1E40AF; }
        .badge-contrat.vacataire { background: #FEF3C7; color: #92400E; }

        .badge-statut-sal {
            display: inline-block; padding: 4px 14px; border-radius: 50rem;
            font-size: 0.72rem; font-weight: 700; text-transform: uppercase;
        }
        .badge-statut-sal.paye        { background: #DCFCE7; color: #166534; }
        .badge-statut-sal.partiel     { background: #FEF3C7; color: #92400E; }
        .badge-statut-sal.attente     { background: #FEE2E2; color: #991B1B; }
        .badge-statut-sal.en_attente  { background: #FEE2E2; color: #991B1B; }

        .detail-row { cursor: pointer; }
        .detail-row:hover { background-color: #F8FAFC; }
        .detail-content { display: none; }
        .detail-content.show { display: table-row; }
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
                <!-- ✅ LIEN TABLEAU DE BORD DYNAMIQUE -->
                <a href="<?= htmlspecialchars($dashboard_url) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
                <a href="admin_presences.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-qrcode" style="width: 20px; text-align: center;"></i> Présences</a>
                <a href="admin_salaire.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-money-bill-wave" style="width: 20px; text-align: center;"></i> Salaires</a>
                <a href="admin_synthese_mensuelle.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-chart-line" style="width: 20px; text-align: center;"></i> Synthèse Mensuelle</a>
                <a href="admin_generer_paie.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-file-pdf" style="width: 20px; text-align: center;"></i> Générer Fiches</a>
                <a href="admin_parametres_paie.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-cog" style="width: 20px; text-align: center;"></i> Paramètres Paie</a>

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
                    <?= htmlspecialchars($sidebar_initiales ?: 'U') ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= htmlspecialchars($sidebar_fullname ?: 'Utilisateur') ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        <?= htmlspecialchars($role_libelle ?: 'Administrateur') ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <!-- ✅ LIEN TABLEAU DE BORD DYNAMIQUE -->
            <a href="<?= htmlspecialchars($dashboard_url) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
            <a href="admin_presences.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-qrcode" style="width: 20px; text-align: center;"></i> Présences</a>
            <a href="admin_salaire.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-money-bill-wave" style="width: 20px; text-align: center;"></i> Salaires</a>
            <a href="admin_synthese_mensuelle.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-chart-line" style="width: 20px; text-align: center;"></i> Synthèse Mensuelle</a>
            <a href="admin_generer_paie.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-file-pdf" style="width: 20px; text-align: center;"></i> Générer Fiches</a>
            <a href="admin_parametres_paie.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-cog" style="width: 20px; text-align: center;"></i> Paramètres Paie</a>
        </nav>

        <div class="p-3 border-top border-white border-opacity-10">
            <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
        </div>
    </aside>

    <!-- CONTENU PRINCIPAL -->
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
                            <i class="fas fa-file-pdf me-2" style="color: #D4AF37;"></i>
                            Génération des Fiches de Paie
                            <span class="badge rounded-pill ms-2" style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; font-size: 0.65rem; padding: 5px 12px;"><?= htmlspecialchars($role_libelle) ?></span>
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-calendar me-1" style="color: #D4AF37;"></i>
                            <?= date('F Y', mktime(0, 0, 0, $mois, 1, $annee)) ?>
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

            <!-- SÉLECTEUR DE PÉRIODE -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                        <i class="fas fa-filter me-2" style="color: #D4AF37;"></i> Filtrer par période
                    </h6>
                    <form method="GET" class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label fw-semibold small">Mois</label>
                            <select name="mois" class="form-select rounded-3">
                                <?php for ($m = 1; $m <= 12; $m++): ?>
                                    <option value="<?= $m ?>" <?= $m == $mois ? 'selected' : '' ?>>
                                        <?= date('F', mktime(0, 0, 0, $m, 1)) ?>
                                    </option>
                                <?php endfor; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold small">Année</label>
                            <select name="annee" class="form-select rounded-3">
                                <?php for ($y = date('Y') - 2; $y <= date('Y') + 1; $y++): ?>
                                    <option value="<?= $y ?>" <?= $y == $annee ? 'selected' : '' ?>><?= $y ?></option>
                                <?php endfor; ?>
                            </select>
                        </div>
                        <div class="col-md-4 d-flex align-items-end">
                            <button type="submit" class="btn rounded-pill fw-semibold px-4"
                                    style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none;">
                                <i class="fas fa-filter me-1"></i> Filtrer
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- STATISTIQUES -->
            <?php if (!empty($salaires)): ?>
            <div class="row g-3 mb-4">
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #2563EB !important;">
                        <div class="fw-black" style="font-size: 1.5rem; color: #2563EB;"><?= count($salaires) ?></div>
                        <div class="small text-secondary fw-semibold">Total fiches</div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #10B981 !important;">
                        <div class="fw-black" style="font-size: 1rem; color: #10B981;"><?= number_format(array_sum(array_column($salaires, 'salaire_net')), 0, ',', ' ') ?> F</div>
                        <div class="small text-secondary fw-semibold">Masse salariale</div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #F59E0B !important;">
                        <div class="fw-black" style="font-size: 1.5rem; color: #D97706;"><?= number_format(array_sum(array_column($salaires, 'heures_travaillees')), 1) ?>h</div>
                        <div class="small text-secondary fw-semibold">Total heures</div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #EF4444 !important;">
                        <div class="fw-black" style="font-size: 1.5rem; color: #DC2626;"><?= number_format(array_sum(array_column($salaires, 'heures_annulees')), 1) ?>h</div>
                        <div class="small text-secondary fw-semibold">Heures annulées</div>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- LISTE -->
            <div class="card border-0 rounded-4 shadow-sm">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-list me-2" style="color: #D4AF37;"></i>
                            Fiches de paie
                        </h6>
                        <?php if (!empty($salaires)): ?>
                            <button class="btn btn-sm rounded-pill fw-semibold px-4"
                                    style="background: linear-gradient(135deg, #10B981 0%, #059669 100%); color: white; border: none; padding: 8px 18px;"
                                    onclick="genererToutesLesFiches()">
                                <i class="fas fa-file-pdf me-1"></i> Générer toutes les fiches
                            </button>
                        <?php endif; ?>
                    </div>

                    <?php if (empty($salaires)): ?>
                        <div class="text-center py-5 text-secondary">
                            <i class="fas fa-folder-open" style="font-size: 2.5rem; color: #CBD5E1;"></i>
                            <h6 class="mt-3 fw-bold" style="color: #0A2540;">Aucune fiche de paie pour cette période</h6>
                            <p class="small mb-3">Créez d'abord des fiches de paie dans la section Salaires.</p>
                            <a href="admin_salaire.php" class="btn rounded-pill fw-semibold px-4"
                               style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none;">
                                <i class="fas fa-plus me-1"></i> Créer des fiches de paie
                            </a>
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0" id="salairesTable">
                                <thead>
                                    <tr>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Employé</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Type</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Contrat</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">H. travaillées</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">H. validées</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">H. annulées</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Retard</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Pénalités</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Salaire net</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Statut</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($salaires as $s): ?>
                                    <tr class="detail-row" onclick="togglePreview(<?= $s['id_salaire'] ?>)">
                                        <td>
                                            <strong style="color: #0A2540;"><?= htmlspecialchars(trim(($s['prenom_employe'] ?? '') . ' ' . ($s['nom_employe'] ?? ''))) ?></strong>
                                        </td>
                                        <td>
                                            <span class="badge-type-emp <?= $s['type_employe'] === 'enseignant' ? 'enseignant' : 'personnel' ?>">
                                                <?= $s['type_employe'] === 'enseignant' ? 'Enseignant' : 'Personnel' ?>
                                            </span>
                                        </td>
                                        <td>
                                            <span class="badge-contrat <?= ($s['type_enseignant'] ?? 'fixe') === 'vacataire' ? 'vacataire' : 'fixe' ?>">
                                                <?= ($s['type_enseignant'] ?? 'fixe') === 'vacataire' ? 'Vacataire' : 'Fixe' ?>
                                            </span>
                                        </td>
                                        <td class="text-secondary small"><?= number_format($s['heures_travaillees'] ?? 0, 1) ?>h</td>
                                        <td class="text-secondary small"><?= number_format($s['heures_travaillees'] ?? 0, 1) ?>h</td>
                                        <td class="<?= ($s['heures_annulees'] ?? 0) > 0 ? 'text-danger fw-bold' : 'text-secondary' ?> small">
                                            <?= number_format($s['heures_annulees'] ?? 0, 1) ?>h
                                        </td>
                                        <td class="<?= ($s['minutes_retard'] ?? 0) > 0 ? 'text-danger fw-bold' : 'text-secondary' ?> small">
                                            <?= number_format($s['minutes_retard'] ?? 0) ?> min
                                        </td>
                                        <td class="text-end text-secondary small"><?= number_format($s['retenues'] ?? 0, 0, ',', ' ') ?></td>
                                        <td class="text-end"><strong style="color: #0A2540;"><?= number_format($s['salaire_net'] ?? 0, 0, ',', ' ') ?></strong></td>
                                        <td>
                                            <span class="badge-statut-sal <?= strtolower($s['statut'] ?? 'attente') ?>">
                                                <?= htmlspecialchars($s['statut'] ?? '') ?>
                                            </span>
                                        </td>
                                        <td class="text-end">
                                            <button class="btn btn-sm rounded-circle d-flex align-items-center justify-content-center ms-auto"
                                                    style="width: 34px; height: 34px; background: #DBEAFE; color: #2563EB; border: none;">
                                                <i class="fas fa-eye"></i>
                                            </button>
                                        </td>
                                    </tr>
                                    <tr class="detail-content" id="preview-<?= $s['id_salaire'] ?>">
                                        <td colspan="11" style="padding: 0; border: none;">
                                            <div class="p-4" style="background: #F8FAFC;">
                                                <div class="row g-3">
                                                    <div class="col-md-6">
                                                        <h6 class="fw-bold" style="color: #0A2540;"><i class="fas fa-info-circle me-1" style="color: #D4AF37;"></i> Détails de la paie</h6>
                                                        <table class="table table-sm table-borderless mb-0">
                                                            <tr><td class="text-secondary small">Salaire base:</td><td class="fw-bold text-end"><?= number_format($s['montant'] ?? 0, 0, ',', ' ') ?> FCFA</td></tr>
                                                            <tr><td class="text-secondary small">Primes:</td><td class="fw-bold text-end"><?= number_format($s['primes'] ?? 0, 0, ',', ' ') ?> FCFA</td></tr>
                                                            <tr><td class="text-secondary small">Retenues:</td><td class="fw-bold text-end"><?= number_format($s['retenues'] ?? 0, 0, ',', ' ') ?> FCFA</td></tr>
                                                            <tr><td class="text-secondary small">Montant payé:</td><td class="fw-bold text-end"><?= number_format($s['montant_paye'] ?? 0, 0, ',', ' ') ?> FCFA</td></tr>
                                                            <tr><td class="text-secondary small">Reste à payer:</td><td class="fw-bold text-end" style="color: #DC2626;"><?= number_format($s['reste'] ?? 0, 0, ',', ' ') ?> FCFA</td></tr>
                                                        </table>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <h6 class="fw-bold" style="color: #0A2540;"><i class="fas fa-clock me-1" style="color: #D4AF37;"></i> Détails présence</h6>
                                                        <?php if (isset($s['heures_detail'])): ?>
                                                        <table class="table table-sm table-borderless mb-0">
                                                            <tr><td class="text-secondary small">Jours présents:</td><td class="fw-bold text-end"><?= $s['heures_detail']['jours_presents'] ?? 0 ?></td></tr>
                                                            <tr><td class="text-secondary small">Heures totales:</td><td class="fw-bold text-end"><?= number_format($s['heures_detail']['heures_travaillees'] ?? 0, 1) ?>h</td></tr>
                                                        </table>
                                                        <?php endif; ?>
                                                    </div>
                                                </div>
                                                <div class="d-flex gap-2 mt-3">
                                                    <a href="generate_payslip.php?id_salaire=<?= $s['id_salaire'] ?>" target="_blank"
                                                       class="btn btn-sm rounded-pill fw-semibold px-3"
                                                       style="background: #2563EB; color: white; border: none;">
                                                        <i class="fas fa-download me-1"></i> Télécharger PDF
                                                    </a>
                                                    <a href="admin_salaire.php" class="btn btn-sm rounded-pill fw-semibold px-3"
                                                       style="background: #94a3b8; color: white; border: none;">
                                                        <i class="fas fa-edit me-1"></i> Modifier
                                                    </a>
                                                </div>
                                            </div>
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

<script>
function togglePreview(id) {
    const previewRow = document.getElementById('preview-' + id);
    previewRow.classList.toggle('show');
}

function genererToutesLesFiches() {
    if (confirm('Voulez-vous vraiment générer toutes les fiches de paie ? Cela ouvrira plusieurs fenêtres.')) {
        const rows = document.querySelectorAll('#salairesTable tbody tr.detail-row');
        rows.forEach(row => {
            const onclick = row.getAttribute('onclick');
            const match = onclick.match(/togglePreview\((\d+)\)/);
            if (match) {
                const id = match[1];
                window.open('generate_payslip.php?id_salaire=' + id, '_blank');
            }
        });
    }
}
</script>

</body>
</html>