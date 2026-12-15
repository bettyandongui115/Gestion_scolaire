<?php
// admin_superviseur.php - Tableau de bord Superviseur
session_start();

// Vérifier si l'utilisateur est connecté
if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// ===== DÉTERMINER LE TYPE D'UTILISATEUR =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';

$acces_autorise = false;
$user_id = $_SESSION['user_id'];

// Cas 1 : Utilisateur standard avec rôle SUPERVISEUR
if($type_utilisateur == 'utilisateur' && $role_nom == 'SUPERVISEUR') {
    $acces_autorise = true;
}
// Cas 2 : Personnel connecté avec rôle SUPERVISEUR
elseif($type_utilisateur == 'personnel' && $role_nom == 'SUPERVISEUR') {
    $acces_autorise = true;
}

// Cas 3 : Vérification directe dans la base pour les personnels
if(!$acces_autorise && $type_utilisateur == 'personnel') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role 
        FROM personnel_administratif p
        LEFT JOIN roles r ON p.id_role = r.id_role
        WHERE p.id_personnel = ? AND p.actif = 1
    ");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch();
    
    if($role && $role['nom_role'] == 'SUPERVISEUR') {
        $acces_autorise = true;
        $_SESSION['role_nom'] = 'SUPERVISEUR';
    }
}

if(!$acces_autorise) {
    header('Location: acces_refuse.php');
    exit;
}

// Récupérer les infos de l'utilisateur
if($type_utilisateur == 'utilisateur') {
    $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch();
} else {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch();
}

// Récupérer le nombre de messages non lus pour le badge
$stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE id_destinataire = ? AND lu = 0");
$stmt->execute([$_SESSION['user_id']]);
$non_lus = $stmt->fetch()['total'] ?? 0;

// ===== STATISTIQUES =====
$stats = [];

// Enseignants permanents actifs
$stmt = $pdo->query("SELECT COUNT(*) as total FROM enseignants WHERE actif = 1 AND statut_emploi = 'PERMANENT'");
$stats['enseignants_permanents'] = $stmt->fetch()['total'] ?? 0;

// Enseignants prestataires actifs
$stmt = $pdo->query("SELECT COUNT(*) as total FROM enseignants WHERE actif = 1 AND statut_emploi = 'PRESTATAIRE'");
$stats['prestataires'] = $stmt->fetch()['total'] ?? 0;

// Total enseignants (permanents + prestataires)
$stats['enseignants'] = $stats['enseignants_permanents'] + $stats['prestataires'];

// Total personnel administratif actif
$stmt = $pdo->query("SELECT COUNT(*) as total FROM personnel_administratif WHERE actif = 1");
$stats['personnel'] = $stmt->fetch()['total'] ?? 0;

// Total global des employés
$stats['total_employes'] = $stats['enseignants'] + $stats['personnel'];

// Présences du jour - Enseignants Permanents
$stmt = $pdo->query("
    SELECT COUNT(DISTINCT p.id_utilisateur) as total 
    FROM presences p
    JOIN enseignants e ON p.id_utilisateur = e.id_enseignant
    WHERE p.date_jour = CURDATE() 
    AND p.statut = 'PRESENT'
    AND p.type_employe = 'enseignant'
    AND e.statut_emploi = 'PERMANENT'
");
$stats['enseignants_presents'] = $stmt->fetch()['total'] ?? 0;

// Présences du jour - Prestataires
$stmt = $pdo->query("
    SELECT COUNT(DISTINCT p.id_utilisateur) as total 
    FROM presences p
    JOIN enseignants e ON p.id_utilisateur = e.id_enseignant
    WHERE p.date_jour = CURDATE() 
    AND p.statut = 'PRESENT'
    AND p.type_employe = 'enseignant'
    AND e.statut_emploi = 'PRESTATAIRE'
");
$stats['prestataires_presents'] = $stmt->fetch()['total'] ?? 0;

// Présences du jour - Personnel administratif
$stmt = $pdo->query("
    SELECT COUNT(DISTINCT id_utilisateur) as total 
    FROM presences 
    WHERE date_jour = CURDATE() 
    AND statut = 'PRESENT'
    AND type_employe = 'personnel'
");
$stats['personnel_presents'] = $stmt->fetch()['total'] ?? 0;

// Total présents du jour
$stmt = $pdo->query("
    SELECT COUNT(DISTINCT id_utilisateur) as total 
    FROM presences 
    WHERE date_jour = CURDATE() AND statut = 'PRESENT'
");
$stats['total_presents'] = $stmt->fetch()['total'] ?? 0;

// Encore sur site (arrivée badgée, pas encore de départ)
$stmt = $pdo->query("
    SELECT COUNT(DISTINCT id_utilisateur) as total 
    FROM presences 
    WHERE date_jour = CURDATE() AND statut = 'PRESENT' AND heure_depart IS NULL
");
$stats['encore_sur_site'] = $stmt->fetch()['total'] ?? 0;

// Absents du jour (calcul)
$stats['total_absents'] = $stats['total_employes'] - $stats['total_presents'];

// En retard du jour
$stmt = $pdo->query("
    SELECT COUNT(DISTINCT id_utilisateur) as total 
    FROM presences 
    WHERE date_jour = CURDATE() AND statut = 'RETARD'
");
$stats['retards'] = $stmt->fetch()['total'] ?? 0;

// Dernières présences avec récupération du statut d'emploi
$stmt = $pdo->query("
    SELECT p.*, 
           CASE 
               WHEN p.type_employe = 'enseignant' THEN e.nom
               WHEN p.type_employe = 'personnel' THEN pa.nom
           END as nom,
           CASE 
               WHEN p.type_employe = 'enseignant' THEN e.prenom
               WHEN p.type_employe = 'personnel' THEN pa.prenom
           END as prenom,
           CASE 
               WHEN p.type_employe = 'enseignant' THEN e.matricule
               WHEN p.type_employe = 'personnel' THEN pa.matricule
           END as matricule,
           e.statut_emploi
    FROM presences p
    LEFT JOIN enseignants e ON p.type_employe = 'enseignant' AND p.id_utilisateur = e.id_enseignant
    LEFT JOIN personnel_administratif pa ON p.type_employe = 'personnel' AND p.id_utilisateur = pa.id_personnel
    ORDER BY p.date_presence DESC
    LIMIT 10
");
$dernieres_presences = $stmt->fetchAll();

// Liste des employés pour la génération de QR Code
$employes = [];

// Enseignants (Permanents & Prestataires)
$stmt = $pdo->query("
    SELECT id_enseignant as id, matricule, nom, prenom, statut_emploi, 'enseignant' as type
    FROM enseignants WHERE actif = 1
    ORDER BY nom
");
while($row = $stmt->fetch()) {
    $employes[] = $row;
}

// Personnel administratif
$stmt = $pdo->query("
    SELECT id_personnel as id, matricule, nom, prenom, 'PERMANENT' as statut_emploi, 'personnel' as type
    FROM personnel_administratif WHERE actif = 1
    ORDER BY nom
");
while($row = $stmt->fetch()) {
    $employes[] = $row;
}
// ===== LIEN TABLEAU DE BORD =====
function lienTableauDeBord($role_nom) {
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
$lien_dashboard = lienTableauDeBord($role_nom);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Superviseur - Centre Scolaire Henri Asnath</title>

    <!-- ===== QR Code Library ===== -->
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>

    <!-- ===== BOOTSTRAP 5 ===== -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <!-- ===== FONT AWESOME ===== -->
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">

    <!-- ===== GOOGLE FONTS ===== -->
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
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

            <!-- ====== NAVIGATION SUPERVISEUR (MOBILE) ====== -->
            <div class="p-3">

                <p class="text-uppercase fw-bold mb-2 px-2 mt-2"
                   style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                    Menu principal
                </p>

                <a href="admin_superviseur.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                    <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
                </a>

                <a href="admin_presences.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-qrcode" style="width: 20px; text-align: center;"></i> Scanner QR Code
                </a>

                <a href="admin_employes.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-users" style="width: 20px; text-align: center;"></i>
                    <span class="flex-grow-1">Employés</span>
                    <span class="badge rounded-pill" style="background: rgba(255,255,255,0.1); color: white; font-size: 0.65rem;">
                        <?= (int)$stats['total_employes'] ?>
                    </span>
                </a>

                <a href="admin_badges.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-id-card" style="width: 20px; text-align: center;"></i> Badges
                </a>

                <p class="text-uppercase fw-bold mb-2 px-2 mt-4"
                   style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                    Messagerie
                </p>

                <a href="admin_messagerie.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-envelope" style="width: 20px; text-align: center;"></i>
                    <span class="flex-grow-1">Messagerie</span>
                    <?php if($non_lus > 0): ?>
                        <span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;">
                            <?= (int)$non_lus ?>
                        </span>
                    <?php endif; ?>
                </a>

                <p class="text-uppercase fw-bold mb-2 px-2 mt-4"
                   style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                    Présences
                </p>

                <a href="admin_statistiques_presence.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-chart-bar"></i> Staitistiques & Historiques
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

        <!-- Brand -->
        <div class="p-4 border-bottom border-white border-opacity-10">
            <div class="d-flex align-items-center gap-2">
                <div class="d-flex align-items-center justify-content-center rounded-3 flex-shrink-0"
                     style="width: 44px; height: 44px; background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); box-shadow: 0 8px 20px rgba(212, 175, 55, 0.3);">
                    <i class="fas fa-graduation-cap" style="color: #0A2540; font-size: 1.1rem;"></i>
                </div>
                <div class="lh-1">
                    <span class="d-block fw-black text-white" style="font-family: 'Playfair Display', serif; font-size: 1.05rem;">
                        Henri Asnath
                    </span>
                    <span class="d-block text-uppercase fw-bold" style="color: #D4AF37; font-size: 0.55rem; letter-spacing: 0.2em;">
                        Centre Scolaire
                    </span>
                </div>
            </div>
        </div>

        <!-- User -->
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
                        Superviseur
                    </span>
                </div>
            </div>
        </div>

        <!-- ====== NAVIGATION SUPERVISEUR (DESKTOP) ====== -->
        <nav class="flex-grow-1 p-3 overflow-auto">

            <p class="text-uppercase fw-bold mb-2 px-2 mt-2"
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                Menu principal
            </p>

            <a href="admin_superviseur.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
            </a>

            <a href="admin_presences.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-qrcode" style="width: 20px; text-align: center;"></i> Scanner QR Code
            </a>

            <a href="admin_employes.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-users" style="width: 20px; text-align: center;"></i>
                <span class="flex-grow-1">Employés</span>
                <span class="badge rounded-pill" style="background: rgba(255,255,255,0.1); color: white; font-size: 0.65rem;">
                    <?= (int)$stats['total_employes'] ?>
                </span>
            </a>

            <a href="admin_badges.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-id-card" style="width: 20px; text-align: center;"></i> Badges
            </a>

            <p class="text-uppercase fw-bold mb-2 px-2 mt-4"
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                Messagerie
            </p>

            <a href="admin_messagerie.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-envelope" style="width: 20px; text-align: center;"></i>
                <span class="flex-grow-1">Messagerie</span>
                <?php if($non_lus > 0): ?>
                    <span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;">
                        <?= (int)$non_lus ?>
                    </span>
                <?php endif; ?>
            </a>

            <p class="text-uppercase fw-bold mb-2 px-2 mt-4"
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                Présences
            </p>

            <a href="admin_statistiques_presence.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-chart-bar" style="width: 20px; text-align: center;"></i> Staitistiques & Historiques
            </a>
        </nav>

        <div class="p-3 border-top border-white border-opacity-10">
            <a href="logout.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 text-decoration-none fw-medium"
               style="color: #FCA5A5; font-size: 0.875rem;">
                <i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i>
                Déconnexion
            </a>
        </div>
    </aside>

    <!-- ============================================================ -->
    <!-- ===== CONTENU PRINCIPAL ===== -->
    <!-- ============================================================ -->
    <main class="flex-grow-1" style="min-width: 0;">
        <style>@media(min-width: 992px){main{ margin-left: 260px !important; }}</style>

        <div class="p-3 p-lg-4">

            <!-- ===== TOP BAR ===== -->
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
                <div class="d-flex align-items-center gap-3">
                    <button class="btn d-lg-none border-0 p-2" type="button"
                            data-bs-toggle="offcanvas" data-bs-target="#sidebarMobile"
                            style="background: white; box-shadow: 0 2px 10px rgba(0,0,0,0.08);">
                        <i class="fas fa-bars" style="color: #0A2540; font-size: 1.2rem;"></i>
                    </button>

                    <div>
                        <h4 class="fw-black mb-1" style="font-family: 'Playfair Display', serif; color: #0A2540;">
                            <i class="fas fa-qrcode me-2" style="color: #D4AF37;"></i>
                            Tableau de bord — Superviseur
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-calendar-alt me-1" style="color: #D4AF37;"></i>
                            <?php
                            $jours_fr = ['Sunday'=>'Dimanche','Monday'=>'Lundi','Tuesday'=>'Mardi','Wednesday'=>'Mercredi','Thursday'=>'Jeudi','Friday'=>'Vendredi','Saturday'=>'Samedi'];
                            $mois_fr  = ['January'=>'Janvier','February'=>'Février','March'=>'Mars','April'=>'Avril','May'=>'Mai','June'=>'Juin','July'=>'Juillet','August'=>'Août','September'=>'Septembre','October'=>'Octobre','November'=>'Novembre','December'=>'Décembre'];
                            echo $jours_fr[date('l')] . ' ' . date('d') . ' ' . $mois_fr[date('F')] . ' ' . date('Y');
                            ?>
                            <span class="badge rounded-pill ms-2 fw-semibold"
                                  style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.7rem;">
                                <i class="fas fa-user-shield me-1" style="color: #D4AF37;"></i>Superviseur
                            </span>
                        </p>
                    </div>
                </div>

                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <a href="admin_badges.php"
                       class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: 1px solid rgba(10, 37, 64, 0.15); padding: 8px 18px;">
                        <i class="fas fa-id-card me-1"></i> Badges
                    </a>
                    <a href="admin_presences.php"
                       class="btn btn-sm rounded-pill fw-semibold text-white"
                       style="background: #0A2540; border: none; padding: 8px 20px;">
                        <i class="fas fa-qrcode me-1" style="color: #D4AF37;"></i> Scanner QR Code
                    </a>
                </div>
            </div>

            <!-- ============================================================ -->
            <!-- ===== STATISTIQUES ===== -->
            <!-- ============================================================ -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-md-4 col-lg">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 1.3rem;">
                                <i class="fas fa-users"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;">
                            <?= number_format($stats['total_employes']) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Total employés</div>
                    </div>
                </div>

                <div class="col-6 col-md-4 col-lg">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.3rem;">
                                <i class="fas fa-check-circle"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #059669; letter-spacing: -0.5px;">
                            <?= number_format($stats['total_presents']) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Présents aujourd'hui</div>
                    </div>
                </div>

                <div class="col-6 col-md-4 col-lg">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(20, 184, 166, 0.12); color: #0D9488; font-size: 1.3rem;">
                                <i class="fas fa-door-open"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #0D9488; letter-spacing: -0.5px;">
                            <?= number_format($stats['encore_sur_site']) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Encore sur site</div>
                    </div>
                </div>

                <div class="col-6 col-md-4 col-lg">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(220, 38, 38, 0.12); color: #DC2626; font-size: 1.3rem;">
                                <i class="fas fa-times-circle"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #DC2626; letter-spacing: -0.5px;">
                            <?= number_format($stats['total_absents']) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Absents aujourd'hui</div>
                    </div>
                </div>

                <div class="col-6 col-md-4 col-lg">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(245, 158, 11, 0.12); color: #D97706; font-size: 1.3rem;">
                                <i class="fas fa-clock"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #D97706; letter-spacing: -0.5px;">
                            <?= number_format($stats['retards']) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">En retard</div>
                    </div>
                </div>
            </div>

            <!-- ============================================================ -->
            <!-- ===== PRÉSENCES PAR PROFIL ===== -->
            <!-- ============================================================ -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-clock me-2" style="color: #D4AF37;"></i>
                            Présences du jour par profil
                        </h6>
                        <a href="admin_presences.php" class="text-decoration-none fw-semibold small" style="color: #0A2540;">
                            Voir tout <i class="fas fa-arrow-right ms-1"></i>
                        </a>
                    </div>

                    <div class="row g-3 text-center">
                        <div class="col-md-3 col-6">
                            <div class="p-3 rounded-3" style="background: rgba(16, 185, 129, 0.1);">
                                <div class="fw-black mb-1" style="font-size: 1.85rem; color: #059669; letter-spacing: -0.5px;">
                                    <?= number_format($stats['enseignants_presents']) ?>
                                </div>
                                <small class="fw-semibold text-secondary">Enseignants (Permanents)</small>
                            </div>
                        </div>

                        <div class="col-md-3 col-6">
                            <div class="p-3 rounded-3" style="background: rgba(245, 158, 11, 0.1);">
                                <div class="fw-black mb-1" style="font-size: 1.85rem; color: #D97706; letter-spacing: -0.5px;">
                                    <?= number_format($stats['prestataires_presents']) ?>
                                </div>
                                <small class="fw-semibold text-secondary">Prestataires (Vacataires)</small>
                            </div>
                        </div>

                        <div class="col-md-3 col-6">
                            <div class="p-3 rounded-3" style="background: rgba(10, 37, 64, 0.08);">
                                <div class="fw-black mb-1" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;">
                                    <?= number_format($stats['personnel_presents']) ?>
                                </div>
                                <small class="fw-semibold text-secondary">Personnel Admin.</small>
                            </div>
                        </div>

                        <div class="col-md-3 col-6">
                            <div class="p-3 rounded-3" style="background: rgba(59, 130, 246, 0.1);">
                                <div class="fw-black mb-1" style="font-size: 1.85rem; color: #2563EB; letter-spacing: -0.5px;">
                                    <?= number_format($stats['total_presents']) ?>
                                </div>
                                <small class="fw-semibold text-secondary">Total Présents</small>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ============================================================ -->
            <!-- ===== DERNIÈRES PRÉSENCES ===== -->
            <!-- ============================================================ -->
            <div class="card border-0 rounded-4 shadow-sm">
                <div class="card-body p-4">

                    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-history me-2" style="color: #D4AF37;"></i>
                            Dernières présences enregistrées
                        </h6>
                        <a href="admin_presences.php" class="text-decoration-none fw-semibold small" style="color: #0A2540;">
                            Voir tout <i class="fas fa-arrow-right ms-1"></i>
                        </a>
                    </div>

                    <?php if(count($dernieres_presences) > 0): ?>
                        <div class="table-responsive">
                            <table class="table align-middle mb-0">
                                <thead>
                                    <tr class="border-bottom">
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Employé</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Matricule</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Statut</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Date</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Arrivée</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Départ</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach($dernieres_presences as $presence):
                                        $statut = strtolower($presence['statut'] ?? '');
                                        $couleurs_statut = [
                                            'present'         => ['bg' => '#DCFCE7', 'color' => '#166534'],
                                            'absent'          => ['bg' => '#FEE2E2', 'color' => '#991B1B'],
                                            'retard'          => ['bg' => '#FEF3C7', 'color' => '#92400E'],
                                            'absent_justifie' => ['bg' => '#DBEAFE', 'color' => '#1E40AF'],
                                        ];
                                        $cs = $couleurs_statut[$statut] ?? ['bg' => '#F1F5F9', 'color' => '#475569'];
                                    ?>
                                        <tr class="border-bottom">
                                            <td>
                                                <strong style="color: #0A2540; font-size: 0.9rem;">
                                                    <?= htmlspecialchars(($presence['prenom'] ?? '') . ' ' . ($presence['nom'] ?? '')) ?>
                                                </strong>
                                                <?php if(($presence['statut_emploi'] ?? '') === 'PRESTATAIRE'): ?>
                                                    <span class="badge rounded-pill ms-1 fw-semibold"
                                                          style="background: #FEF3C7; color: #92400E; font-size: 0.6rem; padding: 3px 8px;">
                                                        PRESTATAIRE
                                                    </span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="small text-secondary"><?= htmlspecialchars($presence['matricule'] ?? '') ?></td>
                                            <td>
                                                <span class="badge rounded-pill fw-semibold"
                                                      style="background: <?= $cs['bg'] ?>; color: <?= $cs['color'] ?>; font-size: 0.7rem; padding: 5px 12px;">
                                                    <?= htmlspecialchars($presence['statut'] ?? '') ?>
                                                </span>
                                            </td>
                                            <td class="small text-secondary">
                                                <?= date('d/m/Y', strtotime($presence['date_jour'])) ?>
                                            </td>
                                            <td>
                                                <span class="fw-bold" style="color: #0A2540; font-size: 0.85rem;">
                                                    <?= date('H:i', strtotime($presence['date_presence'])) ?>
                                                </span>
                                            </td>
                                            <td>
                                                <?php if(!empty($presence['heure_depart'])): ?>
                                                    <span class="fw-bold" style="color: #0A2540; font-size: 0.85rem;">
                                                        <?= date('H:i', strtotime($presence['heure_depart'])) ?>
                                                    </span>
                                                <?php else: ?>
                                                    <span class="text-secondary">—</span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <div class="text-center py-5" style="color: #94A3B8;">
                            <i class="fas fa-clock d-block mb-3" style="font-size: 3rem; color: #CBD5E1;"></i>
                            <h5 class="fw-bold" style="color: #0A2540;">Aucune présence enregistrée</h5>
                            <p class="small mb-0">Aucune présence n'a été enregistrée aujourd'hui.</p>
                        </div>
                    <?php endif; ?>

                </div>
            </div>

            <!-- ===== FOOTER ===== -->
            <div class="text-center text-secondary py-4 mt-4 border-top">
                <small>&copy; <?= date('Y') ?> Centre Scolaire Henri Asnath — Tous droits réservés</small>
            </div>

        </div>
    </main>

</div>

<!-- ===== BOOTSTRAP JS ===== -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>