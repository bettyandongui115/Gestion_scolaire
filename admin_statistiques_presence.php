<?php
// admin_statistiques_presence.php - Statistiques de présence par département
session_start();

if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';
require_once 'calcul_paie.php';

// ===== FONCTION : lien tableau de bord selon le rôle =====
if(!function_exists('lienTableauDeBord')) {
    function lienTableauDeBord($role_nom) {
        switch ($role_nom) {
            case 'PROMOTEUR':               return 'admin.php';
            case 'DG':                      return 'admin_dg.php';
            case 'DGA':                     return 'admin_dg.php';
            case 'DAF':                     return 'admin_daf.php';
            case 'SUPERVISEUR':             return 'admin_superviseur.php';
            default:                        return 'admin_superviseur.php';
        }
    }
}

// Vérifier les droits (Superviseur, DAF, DG, Responsable pédagogique)
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';
$user_id = $_SESSION['user_id'];

$acces_autorise = false;
$roles_autorises = ['PROMOTEUR', 'DAF', 'DG', 'DGA', 'SUPERVISEUR'];

if($type_utilisateur == 'utilisateur' && in_array($role_nom, $roles_autorises)) {
    $acces_autorise = true;
} elseif($type_utilisateur == 'personnel' && in_array($role_nom, $roles_autorises)) {
    $acces_autorise = true;
}

if(!$acces_autorise) {
    header('Location: acces_refuse.php');
    exit;
}

// Récupérer les infos utilisateur pour la sidebar
if($type_utilisateur == 'utilisateur') {
    $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch();
} else {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch();
}

// Lien dynamique vers le tableau de bord
$dashboard_url = lienTableauDeBord($role_nom);

// Badge messages non lus (pour la sidebar)
$stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE id_destinataire = ? AND lu = 0");
$stmt->execute([$user_id]);
$non_lus = $stmt->fetch()['total'] ?? 0;

// Paramètres de filtrage
$mois = (int)($_GET['mois'] ?? date('m'));
$annee = (int)($_GET['annee'] ?? date('Y'));
$type_vue = $_GET['vue'] ?? 'niveau';

$date_debut = sprintf('%04d-%02d-01', $annee, $mois);
$date_fin = date('Y-m-t', strtotime($date_debut));

// =============================================
// STATISTIQUES PAR NIVEAU
// =============================================
$stats_par_niveau = [];
$niveaux = $pdo->query("SELECT * FROM niveaux ORDER BY libelle")->fetchAll(PDO::FETCH_ASSOC);

foreach($niveaux as $niveau) {
    $id_niveau = $niveau['id_niveau'];

    $stmt = $pdo->prepare("
        SELECT id_enseignant, nom, prenom, statut_emploi 
        FROM enseignants 
        WHERE id_niveau = ? AND actif = 1
    ");
    $stmt->execute([$id_niveau]);
    $enseignants_niveau = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $total_enseignants = count($enseignants_niveau);
    $total_presences = 0;
    $total_heures = 0;
    $total_retard = 0;
    $enseignants_avec_presence = 0;

    foreach($enseignants_niveau as $ens) {
        $id_enseignant = $ens['id_enseignant'];
        $stmt = $pdo->prepare("
            SELECT COUNT(*) as nb_presences, 
                   SUM(duree) as total_duree,
                   SUM(minutes_retard) as total_retard
            FROM presences 
            WHERE id_utilisateur = ? AND type_employe = 'enseignant'
            AND date_jour BETWEEN ? AND ?
        ");
        $stmt->execute([$id_enseignant, $date_debut, $date_fin]);
        $presence_data = $stmt->fetch(PDO::FETCH_ASSOC);

        if($presence_data['nb_presences'] > 0) {
            $total_presences += $presence_data['nb_presences'];
            $total_heures += $presence_data['total_duree'] ?? 0;
            $total_retard += $presence_data['total_retard'] ?? 0;
            $enseignants_avec_presence++;
        }
    }

    $stats_par_niveau[] = [
        'niveau' => $niveau['libelle'],
        'id_niveau' => $id_niveau,
        'total_enseignants' => $total_enseignants,
        'enseignants_avec_presence' => $enseignants_avec_presence,
        'total_presences' => $total_presences,
        'total_heures' => $total_heures,
        'total_retard' => $total_retard,
        'taux_presence' => $total_enseignants > 0 ? round(($enseignants_avec_presence / $total_enseignants) * 100, 1) : 0,
        'heure_moyenne_par_enseignant' => $enseignants_avec_presence > 0 ? round($total_heures / $enseignants_avec_presence, 1) : 0
    ];
}

// =============================================
// STATISTIQUES PAR RÔLE
// =============================================
$stats_par_role = [];
$roles = $pdo->query("SELECT * FROM roles ORDER BY nom_role")->fetchAll(PDO::FETCH_ASSOC);

foreach($roles as $role) {
    $id_role = $role['id_role'];

    $stmt = $pdo->prepare("
        SELECT id_personnel, nom, prenom 
        FROM personnel_administratif 
        WHERE id_role = ? AND actif = 1
    ");
    $stmt->execute([$id_role]);
    $personnel_role = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $total_personnel = count($personnel_role);
    $total_presences = 0;
    $total_heures = 0;
    $total_retard = 0;
    $personnel_avec_presence = 0;

    foreach($personnel_role as $pers) {
        $id_personnel = $pers['id_personnel'];
        $stmt = $pdo->prepare("
            SELECT COUNT(*) as nb_presences, 
                   SUM(duree) as total_duree,
                   SUM(minutes_retard) as total_retard
            FROM presences 
            WHERE id_utilisateur = ? AND type_employe = 'personnel'
            AND date_jour BETWEEN ? AND ?
        ");
        $stmt->execute([$id_personnel, $date_debut, $date_fin]);
        $presence_data = $stmt->fetch(PDO::FETCH_ASSOC);

        if($presence_data['nb_presences'] > 0) {
            $total_presences += $presence_data['nb_presences'];
            $total_heures += $presence_data['total_duree'] ?? 0;
            $total_retard += $presence_data['total_retard'] ?? 0;
            $personnel_avec_presence++;
        }
    }

    $stats_par_role[] = [
        'role' => $role['nom_role'],
        'id_role' => $id_role,
        'total_personnel' => $total_personnel,
        'personnel_avec_presence' => $personnel_avec_presence,
        'total_presences' => $total_presences,
        'total_heures' => $total_heures,
        'total_retard' => $total_retard,
        'taux_presence' => $total_personnel > 0 ? round(($personnel_avec_presence / $total_personnel) * 100, 1) : 0,
        'heure_moyenne_par_personnel' => $personnel_avec_presence > 0 ? round($total_heures / $personnel_avec_presence, 1) : 0
    ];
}

// =============================================
// STATISTIQUES GLOBALES
// =============================================
$total_enseignants = $pdo->query("SELECT COUNT(*) FROM enseignants WHERE actif = 1")->fetchColumn();
$total_personnel = $pdo->query("SELECT COUNT(*) FROM personnel_administratif WHERE actif = 1")->fetchColumn();
$total_employes = $total_enseignants + $total_personnel;

$stmt = $pdo->prepare("
    SELECT 
        COUNT(*) as total_presences,
        SUM(duree) as total_heures,
        SUM(minutes_retard) as total_retard,
        COUNT(DISTINCT id_utilisateur) as employes_avec_presence
    FROM presences 
    WHERE date_jour BETWEEN ? AND ?
");
$stmt->execute([$date_debut, $date_fin]);
$stats_globales = $stmt->fetch(PDO::FETCH_ASSOC);

$taux_presence_global = $total_employes > 0 ? round(($stats_globales['employes_avec_presence'] / $total_employes) * 100, 1) : 0;

// =============================================
// ÉVOLUTION SUR LES 6 DERNIERS MOIS
// =============================================
$evolution_mensuelle = [];
for($i = 5; $i >= 0; $i--) {
    $date_mois = date('Y-m-d', strtotime("-$i months"));
    $mois_evol = date('m', strtotime($date_mois));
    $annee_evol = date('Y', strtotime($date_mois));

    $date_debut_evol = sprintf('%04d-%02d-01', $annee_evol, $mois_evol);
    $date_fin_evol = date('Y-m-t', strtotime($date_debut_evol));

    $stmt = $pdo->prepare("
        SELECT 
            COUNT(*) as total_presences,
            SUM(duree) as total_heures,
            SUM(minutes_retard) as total_retard,
            COUNT(DISTINCT id_utilisateur) as employes_avec_presence
        FROM presences 
        WHERE date_jour BETWEEN ? AND ?
    ");
    $stmt->execute([$date_debut_evol, $date_fin_evol]);
    $data_evol = $stmt->fetch(PDO::FETCH_ASSOC);

    $evolution_mensuelle[] = [
        'mois' => date('M Y', strtotime($date_debut_evol)),
        'total_presences' => $data_evol['total_presences'] ?? 0,
        'total_heures' => $data_evol['total_heures'] ?? 0,
        'total_retard' => $data_evol['total_retard'] ?? 0,
        'employes_avec_presence' => $data_evol['employes_avec_presence'] ?? 0
    ];
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Statistiques de Présence - Centre Scolaire Henri Asnath</title>

    <!-- BOOTSTRAP 5 -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <!-- FONT AWESOME -->
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">

    <!-- GOOGLE FONTS -->
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

    <!-- CHART.JS -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
</head>
<body style="font-family: 'Inter', sans-serif; background: #F1F5F9; color: #1e293b;">

<div class="d-flex" style="min-height: 100vh;">

    <!-- ============================================================ -->
    <!-- ===== SIDEBAR MOBILE ===== -->
    <!-- ============================================================ -->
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
                <p class="text-uppercase fw-bold mb-2 px-2 mt-2"
                   style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Menu principal</p>

                <a href="<?= htmlspecialchars($dashboard_url) ?>"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
                </a>

                <a href="admin_statistiques_presence.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                    <i class="fas fa-chart-bar" style="width: 20px; text-align: center;"></i> Statistiques
                </a>

                <a href="admin_historique_presences.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-calendar-check" style="width: 20px; text-align: center;"></i> Historique
                </a>

                <p class="text-uppercase fw-bold mb-2 px-2 mt-4"
                   style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Messagerie</p>

                <a href="admin_messagerie.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-envelope" style="width: 20px; text-align: center;"></i>
                    <span class="flex-grow-1">Messagerie</span>
                    <?php if($non_lus > 0): ?>
                        <span class="badge rounded-pill" style="background: #DC2626;"><?= (int)$non_lus ?></span>
                    <?php endif; ?>
                </a>

                <a href="logout.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mt-4 text-decoration-none fw-medium"
                   style="color: #FCA5A5; font-size: 0.875rem;">
                    <i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion
                </a>
            </div>
        </div>
    </div>

    <!-- ============================================================ -->
    <!-- ===== SIDEBAR DESKTOP ===== -->
    <!-- ============================================================ -->
    <aside class="d-none d-lg-flex flex-column flex-shrink-0 text-white position-fixed top-0 start-0 h-100 overflow-auto"
           style="width: 260px; background: linear-gradient(180deg, #0A2540 0%, #051A2E 100%); z-index: 1030;">

        <div class="p-4 border-bottom border-white border-opacity-10">
            <div class="d-flex align-items-center gap-2">
                <div class="d-flex align-items-center justify-content-center rounded-3 flex-shrink-0"
                     style="width: 44px; height: 44px; background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); box-shadow: 0 8px 20px rgba(212, 175, 55, 0.3);">
                    <i class="fas fa-graduation-cap" style="color: #0A2540; font-size: 1.1rem;"></i>
                </div>
                <div class="lh-1">
                    <span class="d-block fw-bold text-white" style="font-family: 'Playfair Display', serif; font-size: 1.05rem;">Henri Asnath</span>
                    <span class="d-block text-uppercase fw-bold" style="color: #D4AF37; font-size: 0.55rem; letter-spacing: 0.2em;">Centre Scolaire</span>
                </div>
            </div>
        </div>

        <div class="p-3 border-bottom border-white border-opacity-10">
            <div class="d-flex align-items-center gap-2 p-2 rounded-3 bg-white bg-opacity-10">
                <div class="d-flex align-items-center justify-content-center rounded-circle flex-shrink-0 fw-bold"
                     style="width: 38px; height: 38px; background: rgba(212, 175, 55, 0.2); color: #D4AF37; border: 1px solid rgba(212, 175, 55, 0.4);">
                    <?= strtoupper(substr($user['prenom'] ?? 'A', 0, 1) . substr($user['nom'] ?? 'U', 0, 1)) ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= htmlspecialchars(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? 'Utilisateur')) ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        <?= htmlspecialchars($role_nom ?: 'Utilisateur') ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <p class="text-uppercase fw-bold mb-2 px-2 mt-2"
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Menu principal</p>

            <a href="<?= htmlspecialchars($dashboard_url) ?>"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
            </a>

            <a href="admin_presences.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-qrcode" style="width: 20px; text-align: center;"></i> Scanner QR Code
            </a>

            <a href="admin_synthese_mensuelle.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-chart-line" style="width: 20px; text-align: center;"></i> Synthèse mensuelle
            </a>

            <a href="admin_rapports_retards.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-exclamation-triangle" style="width: 20px; text-align: center;"></i> Rapports retards
            </a>

            

            <p class="text-uppercase fw-bold mb-2 px-2 mt-4"
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Messagerie</p>

            <a href="admin_messagerie.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-envelope" style="width: 20px; text-align: center;"></i>
                <span class="flex-grow-1">Messagerie</span>
                <?php if($non_lus > 0): ?>
                    <span class="badge rounded-pill" style="background: #DC2626;"><?= (int)$non_lus ?></span>
                <?php endif; ?>
            </a>
        </nav>

        <div class="p-3 border-top border-white border-opacity-10">
            <a href="logout.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 text-decoration-none fw-medium"
               style="color: #FCA5A5; font-size: 0.875rem;">
                <i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion
            </a>
        </div>
    </aside>

    <!-- ============================================================ -->
    <!-- ===== CONTENU PRINCIPAL ===== -->
    <!-- ============================================================ -->
    <main class="flex-grow-1" style="min-width: 0;">
        <style>@media(min-width: 992px){main{ margin-left: 260px !important; }}</style>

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
                            <i class="fas fa-chart-bar me-2" style="color: #D4AF37;"></i>
                            Statistiques de Présence
                        </h4>
                        <p class="text-secondary small mb-0">
                            Analyse par niveau, rôle et global
                        </p>
                    </div>
                </div>

                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <span class="badge rounded-pill fw-semibold"
                          style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.78rem; padding: 8px 16px;">
                        <i class="far fa-calendar-alt me-1" style="color: #D4AF37;"></i>
                        <?= date('F Y', mktime(0, 0, 0, $mois, 1, $annee)) ?>
                    </span>
                </div>
            </div>

            <!-- SÉLECTEUR DE PÉRIODE -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <form method="GET" class="row g-3 align-items-end">
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold" style="color: #0A2540;">Mois</label>
                            <select name="mois" class="form-select rounded-3" style="border: 2px solid #E2E8F0; padding: 8px 14px;">
                                <?php for($m = 1; $m <= 12; $m++): ?>
                                    <option value="<?= $m ?>" <?= $m == $mois ? 'selected' : '' ?>>
                                        <?= date('F', mktime(0, 0, 0, $m, 1)) ?>
                                    </option>
                                <?php endfor; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold" style="color: #0A2540;">Année</label>
                            <select name="annee" class="form-select rounded-3" style="border: 2px solid #E2E8F0; padding: 8px 14px;">
                                <?php for($y = date('Y') - 2; $y <= date('Y') + 1; $y++): ?>
                                    <option value="<?= $y ?>" <?= $y == $annee ? 'selected' : '' ?>><?= $y ?></option>
                                <?php endfor; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold" style="color: #0A2540;">Vue</label>
                            <select name="vue" class="form-select rounded-3" style="border: 2px solid #E2E8F0; padding: 8px 14px;">
                                <option value="niveau" <?= $type_vue == 'niveau' ? 'selected' : '' ?>>Par niveau</option>
                                <option value="role" <?= $type_vue == 'role' ? 'selected' : '' ?>>Par rôle</option>
                                <option value="global" <?= $type_vue == 'global' ? 'selected' : '' ?>>Global</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <button type="submit" class="btn rounded-3 fw-semibold text-white w-100"
                                    style="background: #0A2540; padding: 8px 20px;">
                                <i class="fas fa-filter me-1" style="color: #D4AF37;"></i> Filtrer
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- STATISTIQUES GLOBALES -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm h-100 text-white overflow-hidden position-relative"
                         style="background: linear-gradient(135deg, #0A2540 0%, #1E3A5F 100%);">
                        <div class="card-body p-3 d-flex justify-content-between align-items-center">
                            <div>
                                <div class="text-white-50 small fw-semibold">Taux présence</div>
                                <div class="fw-black" style="font-size: 1.85rem; letter-spacing: -0.5px;">
                                    <?= $taux_presence_global ?>%
                                </div>
                            </div>
                            <i class="fas fa-user-check" style="font-size: 2rem; opacity: 0.3;"></i>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm h-100 text-white overflow-hidden position-relative"
                         style="background: linear-gradient(135deg, #059669 0%, #10B981 100%);">
                        <div class="card-body p-3 d-flex justify-content-between align-items-center">
                            <div>
                                <div class="text-white-50 small fw-semibold">Total heures</div>
                                <div class="fw-black" style="font-size: 1.85rem; letter-spacing: -0.5px;">
                                    <?= number_format($stats_globales['total_heures'] ?? 0, 1) ?>h
                                </div>
                            </div>
                            <i class="fas fa-clock" style="font-size: 2rem; opacity: 0.3;"></i>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm h-100 text-white overflow-hidden position-relative"
                         style="background: linear-gradient(135deg, #D97706 0%, #F59E0B 100%);">
                        <div class="card-body p-3 d-flex justify-content-between align-items-center">
                            <div>
                                <div class="text-white-50 small fw-semibold">Total retards</div>
                                <div class="fw-black" style="font-size: 1.85rem; letter-spacing: -0.5px;">
                                    <?= number_format($stats_globales['total_retard'] ?? 0) ?> min
                                </div>
                            </div>
                            <i class="fas fa-exclamation-triangle" style="font-size: 2rem; opacity: 0.3;"></i>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm h-100 text-white overflow-hidden position-relative"
                         style="background: linear-gradient(135deg, #7C3AED 0%, #8B5CF6 100%);">
                        <div class="card-body p-3 d-flex justify-content-between align-items-center">
                            <div>
                                <div class="text-white-50 small fw-semibold">Employés actifs</div>
                                <div class="fw-black" style="font-size: 1.85rem; letter-spacing: -0.5px;">
                                    <?= $stats_globales['employes_avec_presence'] ?? 0 ?>/<?= $total_employes ?>
                                </div>
                            </div>
                            <i class="fas fa-users" style="font-size: 2rem; opacity: 0.3;"></i>
                        </div>
                    </div>
                </div>
            </div>

            <!-- GRAPHIQUE ÉVOLUTION -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                        <i class="fas fa-chart-line me-2" style="color: #D4AF37;"></i>
                        Évolution sur 6 mois
                    </h6>
                    <canvas id="evolutionChart" height="100"></canvas>
                </div>
            </div>

            <?php if($type_vue == 'niveau'): ?>
            <!-- STATS PAR NIVEAU -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                        <i class="fas fa-graduation-cap me-2" style="color: #D4AF37;"></i>
                        Statistiques par niveau (Département pédagogique)
                    </h6>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                                <tr style="background: #0A2540; color: white;">
                                    <th class="text-uppercase fw-bold" style="font-size: 0.68rem; letter-spacing: 0.6px; border-bottom: 2px solid #D4AF37; padding: 12px 15px;">Niveau</th>
                                    <th class="text-uppercase fw-bold" style="font-size: 0.68rem; letter-spacing: 0.6px; border-bottom: 2px solid #D4AF37; padding: 12px 15px;">Total ens.</th>
                                    <th class="text-uppercase fw-bold" style="font-size: 0.68rem; letter-spacing: 0.6px; border-bottom: 2px solid #D4AF37; padding: 12px 15px;">Avec présence</th>
                                    <th class="text-uppercase fw-bold" style="font-size: 0.68rem; letter-spacing: 0.6px; border-bottom: 2px solid #D4AF37; padding: 12px 15px;">Taux présence</th>
                                    <th class="text-uppercase fw-bold" style="font-size: 0.68rem; letter-spacing: 0.6px; border-bottom: 2px solid #D4AF37; padding: 12px 15px;">Total heures</th>
                                    <th class="text-uppercase fw-bold" style="font-size: 0.68rem; letter-spacing: 0.6px; border-bottom: 2px solid #D4AF37; padding: 12px 15px;">H. moy/ens</th>
                                    <th class="text-uppercase fw-bold" style="font-size: 0.68rem; letter-spacing: 0.6px; border-bottom: 2px solid #D4AF37; padding: 12px 15px;">Retard (min)</th>
                                    <th class="text-uppercase fw-bold" style="font-size: 0.68rem; letter-spacing: 0.6px; border-bottom: 2px solid #D4AF37; padding: 12px 15px;">Tendance</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach($stats_par_niveau as $stat):
                                    $taux = $stat['taux_presence'];
                                    $barColor = $taux >= 80 ? '#10B981' : ($taux >= 50 ? '#F59E0B' : '#EF4444');
                                ?>
                                <tr style="border-bottom: 1px solid #E2E8F0;">
                                    <td style="padding: 12px 15px;"><strong style="color: #0A2540;"><?= htmlspecialchars($stat['niveau']) ?></strong></td>
                                    <td style="padding: 12px 15px;"><?= $stat['total_enseignants'] ?></td>
                                    <td style="padding: 12px 15px;"><?= $stat['enseignants_avec_presence'] ?></td>
                                    <td style="padding: 12px 15px; min-width: 180px;">
                                        <div class="d-flex align-items-center gap-2">
                                            <div class="progress flex-grow-1" style="height: 8px; background: #F1F5F9;">
                                                <div class="progress-bar" role="progressbar"
                                                     style="width: <?= $taux ?>%; background: <?= $barColor ?>;"></div>
                                            </div>
                                            <small class="fw-bold" style="color: <?= $barColor ?>; min-width: 42px;"><?= $taux ?>%</small>
                                        </div>
                                    </td>
                                    <td style="padding: 12px 15px;"><?= number_format($stat['total_heures'], 1) ?>h</td>
                                    <td style="padding: 12px 15px;"><?= number_format($stat['heure_moyenne_par_enseignant'], 1) ?>h</td>
                                    <td style="padding: 12px 15px;" class="<?= $stat['total_retard'] > 100 ? 'text-danger fw-bold' : '' ?>">
                                        <?= number_format($stat['total_retard']) ?>
                                    </td>
                                    <td style="padding: 12px 15px;">
                                        <?php if($taux >= 80): ?>
                                            <i class="fas fa-arrow-up text-success"></i>
                                        <?php elseif($taux >= 50): ?>
                                            <i class="fas fa-minus text-warning"></i>
                                        <?php else: ?>
                                            <i class="fas fa-arrow-down text-danger"></i>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <?php elseif($type_vue == 'role'): ?>
            <!-- STATS PAR RÔLE -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                        <i class="fas fa-user-tie me-2" style="color: #D4AF37;"></i>
                        Statistiques par rôle (Personnel administratif)
                    </h6>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                                <tr style="background: #0A2540; color: white;">
                                    <th class="text-uppercase fw-bold" style="font-size: 0.68rem; letter-spacing: 0.6px; border-bottom: 2px solid #D4AF37; padding: 12px 15px;">Rôle</th>
                                    <th class="text-uppercase fw-bold" style="font-size: 0.68rem; letter-spacing: 0.6px; border-bottom: 2px solid #D4AF37; padding: 12px 15px;">Total pers.</th>
                                    <th class="text-uppercase fw-bold" style="font-size: 0.68rem; letter-spacing: 0.6px; border-bottom: 2px solid #D4AF37; padding: 12px 15px;">Avec présence</th>
                                    <th class="text-uppercase fw-bold" style="font-size: 0.68rem; letter-spacing: 0.6px; border-bottom: 2px solid #D4AF37; padding: 12px 15px;">Taux présence</th>
                                    <th class="text-uppercase fw-bold" style="font-size: 0.68rem; letter-spacing: 0.6px; border-bottom: 2px solid #D4AF37; padding: 12px 15px;">Total heures</th>
                                    <th class="text-uppercase fw-bold" style="font-size: 0.68rem; letter-spacing: 0.6px; border-bottom: 2px solid #D4AF37; padding: 12px 15px;">H. moy/pers</th>
                                    <th class="text-uppercase fw-bold" style="font-size: 0.68rem; letter-spacing: 0.6px; border-bottom: 2px solid #D4AF37; padding: 12px 15px;">Retard (min)</th>
                                    <th class="text-uppercase fw-bold" style="font-size: 0.68rem; letter-spacing: 0.6px; border-bottom: 2px solid #D4AF37; padding: 12px 15px;">Tendance</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach($stats_par_role as $stat):
                                    $taux = $stat['taux_presence'];
                                    $barColor = $taux >= 80 ? '#10B981' : ($taux >= 50 ? '#F59E0B' : '#EF4444');
                                ?>
                                <tr style="border-bottom: 1px solid #E2E8F0;">
                                    <td style="padding: 12px 15px;"><strong style="color: #0A2540;"><?= htmlspecialchars($stat['role']) ?></strong></td>
                                    <td style="padding: 12px 15px;"><?= $stat['total_personnel'] ?></td>
                                    <td style="padding: 12px 15px;"><?= $stat['personnel_avec_presence'] ?></td>
                                    <td style="padding: 12px 15px; min-width: 180px;">
                                        <div class="d-flex align-items-center gap-2">
                                            <div class="progress flex-grow-1" style="height: 8px; background: #F1F5F9;">
                                                <div class="progress-bar" role="progressbar"
                                                     style="width: <?= $taux ?>%; background: <?= $barColor ?>;"></div>
                                            </div>
                                            <small class="fw-bold" style="color: <?= $barColor ?>; min-width: 42px;"><?= $taux ?>%</small>
                                        </div>
                                    </td>
                                    <td style="padding: 12px 15px;"><?= number_format($stat['total_heures'], 1) ?>h</td>
                                    <td style="padding: 12px 15px;"><?= number_format($stat['heure_moyenne_par_personnel'], 1) ?>h</td>
                                    <td style="padding: 12px 15px;" class="<?= $stat['total_retard'] > 100 ? 'text-danger fw-bold' : '' ?>">
                                        <?= number_format($stat['total_retard']) ?>
                                    </td>
                                    <td style="padding: 12px 15px;">
                                        <?php if($taux >= 80): ?>
                                            <i class="fas fa-arrow-up text-success"></i>
                                        <?php elseif($taux >= 50): ?>
                                            <i class="fas fa-minus text-warning"></i>
                                        <?php else: ?>
                                            <i class="fas fa-arrow-down text-danger"></i>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <?php else: ?>
            <!-- VUE GLOBALE -->
            <div class="row g-3 mb-4">
                <div class="col-md-6">
                    <div class="card border-0 rounded-4 shadow-sm h-100">
                        <div class="card-body p-4">
                            <h6 class="fw-bold mb-3" style="color: #0A2540;">
                                <i class="fas fa-graduation-cap me-2" style="color: #D4AF37;"></i>
                                Enseignants
                            </h6>
                            <ul class="list-group list-group-flush">
                                <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                                    <span>Total enseignants</span>
                                    <span class="badge rounded-pill fw-bold" style="background: #0A2540; padding: 6px 14px;"><?= $total_enseignants ?></span>
                                </li>
                                <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                                    <span>Avec présence ce mois</span>
                                    <span class="badge rounded-pill fw-bold" style="background: #10B981; padding: 6px 14px;">
                                        <?= $pdo->query("SELECT COUNT(DISTINCT id_utilisateur) FROM presences WHERE type_employe = 'enseignant' AND date_jour BETWEEN '$date_debut' AND '$date_fin'")->fetchColumn() ?>
                                    </span>
                                </li>
                                <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                                    <span>Heures totales</span>
                                    <span class="badge rounded-pill fw-bold" style="background: #3B82F6; padding: 6px 14px;">
                                        <?= number_format($pdo->query("SELECT SUM(duree) FROM presences WHERE type_employe = 'enseignant' AND date_jour BETWEEN '$date_debut' AND '$date_fin'")->fetchColumn() ?: 0, 1) ?>h
                                    </span>
                                </li>
                            </ul>
                        </div>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="card border-0 rounded-4 shadow-sm h-100">
                        <div class="card-body p-4">
                            <h6 class="fw-bold mb-3" style="color: #0A2540;">
                                <i class="fas fa-user-tie me-2" style="color: #D4AF37;"></i>
                                Personnel administratif
                            </h6>
                            <ul class="list-group list-group-flush">
                                <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                                    <span>Total personnel</span>
                                    <span class="badge rounded-pill fw-bold" style="background: #0A2540; padding: 6px 14px;"><?= $total_personnel ?></span>
                                </li>
                                <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                                    <span>Avec présence ce mois</span>
                                    <span class="badge rounded-pill fw-bold" style="background: #10B981; padding: 6px 14px;">
                                        <?= $pdo->query("SELECT COUNT(DISTINCT id_utilisateur) FROM presences WHERE type_employe = 'personnel' AND date_jour BETWEEN '$date_debut' AND '$date_fin'")->fetchColumn() ?>
                                    </span>
                                </li>
                                <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                                    <span>Heures totales</span>
                                    <span class="badge rounded-pill fw-bold" style="background: #3B82F6; padding: 6px 14px;">
                                        <?= number_format($pdo->query("SELECT SUM(duree) FROM presences WHERE type_employe = 'personnel' AND date_jour BETWEEN '$date_debut' AND '$date_fin'")->fetchColumn() ?: 0, 1) ?>h
                                    </span>
                                </li>
                            </ul>
                        </div>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- FOOTER -->
            <div class="text-center text-secondary py-4 mt-4 border-top">
                <small>&copy; <?= date('Y') ?> Centre Scolaire Henri Asnath — Tous droits réservés</small>
            </div>

        </div>
    </main>
</div>

<!-- BOOTSTRAP JS -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
    // Graphique d'évolution
    const ctx = document.getElementById('evolutionChart').getContext('2d');
    new Chart(ctx, {
        type: 'line',
        data: {
            labels: <?= json_encode(array_column($evolution_mensuelle, 'mois')) ?>,
            datasets: [
                {
                    label: 'Heures travaillées',
                    data: <?= json_encode(array_column($evolution_mensuelle, 'total_heures')) ?>,
                    borderColor: '#0A2540',
                    backgroundColor: 'rgba(10, 37, 64, 0.1)',
                    tension: 0.4,
                    fill: true
                },
                {
                    label: 'Retards (minutes)',
                    data: <?= json_encode(array_column($evolution_mensuelle, 'total_retard')) ?>,
                    borderColor: '#D4AF37',
                    backgroundColor: 'rgba(212, 175, 55, 0.1)',
                    tension: 0.4,
                    fill: true
                }
            ]
        },
        options: {
            responsive: true,
            plugins: {
                legend: { position: 'top' }
            },
            scales: {
                y: { beginAtZero: true }
            }
        }
    });
</script>

</body>
</html>