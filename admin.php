<?php
// admin.php - Dashboard SuperAdmin (Promoteur)
session_start();

if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

$stmt = $pdo->prepare("
    SELECT r.nom_role 
    FROM utilisateurs u 
    JOIN roles r ON u.id_role = r.id_role 
    WHERE u.id_utilisateur = ?
");
$stmt->execute([$_SESSION['user_id']]);
$role = $stmt->fetch();

if(!$role || !in_array($role['nom_role'], ['PROMOTEUR', 'DG', 'DGA'])) {
    header('Location: acces_refuse.php');
    exit;
}

// ⚠️ VARIABLES ATTENDUES PAR sidebar_admin_content.php
$role_nom = $role['nom_role'] ?? '';
$type_utilisateur = $_SESSION['type_utilisateur'] ?? 'utilisateur';

$stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ?");
$stmt->execute([$_SESSION['user_id']]);
$user = $stmt->fetch();

// ===== DATE EN FRANÇAIS =====
function dateFrancaise() {
    $jours = ['Sunday'=>'Dimanche','Monday'=>'Lundi','Tuesday'=>'Mardi','Wednesday'=>'Mercredi','Thursday'=>'Jeudi','Friday'=>'Vendredi','Saturday'=>'Samedi'];
    $mois = ['January'=>'Janvier','February'=>'Février','March'=>'Mars','April'=>'Avril','May'=>'Mai','June'=>'Juin','July'=>'Juillet','August'=>'Août','September'=>'Septembre','October'=>'Octobre','November'=>'Novembre','December'=>'Décembre'];
    return $jours[date('l')] . ' ' . date('d') . ' ' . $mois[date('F')] . ' ' . date('Y');
}

// ===== STATISTIQUES =====
$stats = [];

$stmt = $pdo->query("SELECT COUNT(*) as total, SUM(statut = 'ACTIF') as actifs FROM eleves");
$eleves_row = $stmt->fetch();
$stats['eleves'] = $eleves_row['actifs'] ?? 0;
$stats['eleves_total'] = $eleves_row['total'] ?? 0;

$stmt = $pdo->query("
    SELECT
        COUNT(CASE WHEN DATE(date_paiement) = CURDATE() THEN 1 END) as nb_jour,
        COALESCE(SUM(CASE WHEN DATE(date_paiement) = CURDATE() THEN montant_paye END), 0) as montant_jour,
        COUNT(CASE WHEN MONTH(date_paiement) = MONTH(CURDATE()) AND YEAR(date_paiement) = YEAR(CURDATE()) THEN 1 END) as nb_mois,
        COALESCE(SUM(CASE WHEN MONTH(date_paiement) = MONTH(CURDATE()) AND YEAR(date_paiement) = YEAR(CURDATE()) THEN montant_paye END), 0) as montant_mois
    FROM paiements
");
$paiements_row = $stmt->fetch();
$stats['paiements_jour'] = $paiements_row['nb_jour'] ?? 0;
$stats['montant_jour'] = $paiements_row['montant_jour'] ?? 0;
$stats['paiements_mois'] = $paiements_row['nb_mois'] ?? 0;
$stats['montant_mois'] = $paiements_row['montant_mois'] ?? 0;

$stmt = $pdo->prepare("
    SELECT
        (SELECT COUNT(*) FROM classes) as classes,
        (SELECT COUNT(*) FROM enseignants WHERE actif = 1) as enseignants,
        (SELECT COUNT(*) FROM personnel_administratif WHERE actif = 1) as personnel,
        (SELECT COUNT(*) FROM utilisateurs WHERE actif = 1) as utilisateurs,
        (SELECT COUNT(*) FROM messages WHERE id_destinataire = ? AND lu = 0) as messages_non_lus
");
$stmt->execute([$_SESSION['user_id']]);
$compteurs_row = $stmt->fetch();
$stats['classes'] = $compteurs_row['classes'] ?? 0;
$stats['enseignants'] = $compteurs_row['enseignants'] ?? 0;
$stats['personnel'] = $compteurs_row['personnel'] ?? 0;
$stats['utilisateurs'] = $compteurs_row['utilisateurs'] ?? 0;
$non_lus = $compteurs_row['messages_non_lus'] ?? 0;

$stmt = $pdo->query("SELECT COUNT(*) as total FROM actualites");
$total_actualites = $stmt->fetch()['total'] ?? 0;

$stmt = $pdo->query("
    SELECT * FROM actualites 
    WHERE publie = 1 
    ORDER BY important DESC, date_publication DESC 
    LIMIT 3
");
$dernieres_actus = $stmt->fetchAll();

$stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1");
$annee_active = $stmt->fetch();

$stmt = $pdo->query("
    SELECT i.*, e.nom, e.prenom, e.matricule, c.libelle as classe 
    FROM inscriptions i
    JOIN eleves e ON i.id_eleve = e.id_eleve
    JOIN classes c ON i.id_classe = c.id_classe
    ORDER BY i.date_inscription DESC
    LIMIT 5
");
$dernieres_inscriptions = $stmt->fetchAll();

$stmt = $pdo->query("
    SELECT p.*, e.nom, e.prenom, e.matricule, tf.libelle as frais
    FROM paiements p
    JOIN eleves e ON p.id_eleve = e.id_eleve
    JOIN types_frais tf ON p.id_type_frais = tf.id_type_frais
    ORDER BY p.date_paiement DESC
    LIMIT 5
");
$derniers_paiements = $stmt->fetchAll();

$stmt = $pdo->query("SELECT sexe, COUNT(*) as total FROM eleves GROUP BY sexe");
$sexe_stats = [];
while($row = $stmt->fetch()) {
    $sexe_stats[$row['sexe']] = $row['total'];
}

$stmt = $pdo->query("SELECT statut, COUNT(*) as total FROM eleves GROUP BY statut");
$statut_stats = [];
while($row = $stmt->fetch()) {
    $statut_stats[$row['statut']] = $row['total'];
}

// Variables utiles pour la sidebar
$current_page = basename($_SERVER['PHP_SELF']);

?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard - Centre Scolaire Henri Asnath</title>

    <!-- ===== BOOTSTRAP 5 ===== -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <!-- ===== FONT AWESOME ===== -->
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">

    <!-- ===== GOOGLE FONTS ===== -->
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
</head>
<body style="font-family: 'Inter', sans-serif; background: #F1F5F9;">

<div class="d-flex" style="min-height: 100vh;">

    <!-- ============================================================ -->
    <!-- ===== SIDEBAR (Desktop fixe + Mobile offcanvas) ===== -->
    <!-- ============================================================ -->

    <!-- Offcanvas mobile -->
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
            <?php include 'sidebar_admin_content.php'; ?>
        </div>
    </div>

    <!-- Sidebar desktop (fixe) -->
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

        <!-- User info -->
        <div class="p-3 border-bottom border-white border-opacity-10">
            <div class="d-flex align-items-center gap-2 p-2 rounded-3 bg-white bg-opacity-10">
                <div class="d-flex align-items-center justify-content-center rounded-circle flex-shrink-0 fw-bold"
                     style="width: 38px; height: 38px; background: rgba(212, 175, 55, 0.2); color: #D4AF37; border: 1px solid rgba(212, 175, 55, 0.4);">
                    <?= strtoupper(substr($user['prenom'] ?? 'A', 0, 1) . substr($user['nom'] ?? 'U', 0, 1)) ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= htmlspecialchars($user['prenom'] . ' ' . $user['nom']) ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem; letter-spacing: 0.05em;">
                        <?= htmlspecialchars($role['nom_role'] ?? 'Administrateur') ?>
                    </span>
                </div>
            </div>
        </div>

        <!-- Navigation desktop -->
        <nav class="flex-grow-1 p-3">
            <?php include 'sidebar_admin_content.php'; ?>
        </nav>

        <!-- Déconnexion -->
        <div class="p-3 border-top border-white border-opacity-10">
            <a href="logout.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 text-decoration-none fw-medium"
               style="color: #FCA5A5; font-size: 0.875rem;">
                <i class="fas fa-right-from-bracket" style="width: 20px; text-align: center;"></i>
                Déconnexion
            </a>
        </div>
    </aside>

    <!-- ============================================================ -->
    <!-- ===== CONTENU PRINCIPAL ===== -->
    <!-- ============================================================ -->
    <main class="flex-grow-1" style="margin-left: 0; min-width: 0;">

        <!-- Style desktop : décalage à gauche -->
        <style>@media(min-width: 992px){main{ margin-left: 260px !important; }}</style>

        <div class="p-3 p-lg-4">

            <!-- ===== TOP BAR ===== -->
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
                <div class="d-flex align-items-center gap-3">
                    <!-- Bouton menu mobile -->
                    <button class="btn d-lg-none border-0 p-2" type="button" data-bs-toggle="offcanvas" data-bs-target="#sidebarMobile"
                            style="background: white; box-shadow: 0 2px 10px rgba(0,0,0,0.08);">
                        <i class="fas fa-bars" style="color: #0A2540; font-size: 1.2rem;"></i>
                    </button>

                    <div>
                        <h4 class="fw-black mb-1" style="font-family: 'Playfair Display', serif; color: #0A2540;">
                            Tableau de bord
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-calendar-alt me-1" style="color: #D4AF37;"></i>
                            <?= dateFrancaise() ?>
                            <span class="badge rounded-pill ms-2 fw-semibold"
                                  style="background: rgba(10, 37, 64, 0.08); color: #0A2540;">
                                <span class="d-inline-block rounded-circle me-1" style="width:6px; height:6px; background:#10B981;"></span>
                                <?= htmlspecialchars($annee_active['libelle'] ?? 'Aucune année active') ?>
                            </span>
                        </p>
                    </div>
                </div>

                <div class="d-flex align-items-center gap-2">
                    <a href="admin_actualites.php" class="btn btn-sm rounded-pill fw-semibold text-white d-none d-md-inline-flex align-items-center"
                       style="background: #0A2540; border: none; padding: 8px 18px;">
                        <i class="fas fa-newspaper me-2"></i> Actualités
                    </a>
                    <button class="btn rounded-circle position-relative border-0"
                            style="width: 42px; height: 42px; background: white; box-shadow: 0 2px 10px rgba(0,0,0,0.08);">
                        <i class="fas fa-bell" style="color: #0A2540;"></i>
                        <span class="position-absolute rounded-circle"
                              style="top: 10px; right: 10px; width: 8px; height: 8px; background: #EF4444; border: 2px solid white;"></span>
                    </button>
                    <a href="logout.php" class="btn btn-sm rounded-pill fw-semibold"
                       style="background: #FEE2E2; color: #DC2626; border: none; padding: 8px 18px;">
                        <i class="fas fa-sign-out-alt me-1"></i> Déconnexion
                    </a>
                </div>
            </div>

            <!-- ===== STATISTIQUES ===== -->
            <div class="row g-3 mb-4">
                <!-- Élèves -->
                <div class="col-md-6 col-lg-4 col-xl">
                    <div class="card border-0 rounded-4 shadow-sm h-100 p-3">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Élèves actifs
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 1.1rem;">
                                <i class="fas fa-users"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;">
                            <?= number_format($stats['eleves']) ?>
                        </div>
                        <div class="small fw-semibold mt-1" style="color: #10B981;">
                            <i class="fas fa-arrow-up me-1"></i> Total : <?= number_format($stats['eleves_total']) ?>
                        </div>
                    </div>
                </div>

                <!-- Classes -->
                <div class="col-md-6 col-lg-4 col-xl">
                    <div class="card border-0 rounded-4 shadow-sm h-100 p-3">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Classes
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(30, 58, 95, 0.1); color: #1E3A5F; font-size: 1.1rem;">
                                <i class="fas fa-school"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #1E3A5F; letter-spacing: -0.5px;">
                            <?= number_format($stats['classes']) ?>
                        </div>
                        <div class="small fw-semibold mt-1" style="color: #10B981;">
                            <i class="fas fa-chalkboard-teacher me-1"></i> Enseignants : <?= number_format($stats['enseignants']) ?>
                        </div>
                    </div>
                </div>

                <!-- Personnel -->
                <div class="col-md-6 col-lg-4 col-xl">
                    <div class="card border-0 rounded-4 shadow-sm h-100 p-3">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Personnel
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 1.1rem;">
                                <i class="fas fa-user-tie"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #B8941F; letter-spacing: -0.5px;">
                            <?= number_format($stats['personnel']) ?>
                        </div>
                        <div class="small fw-semibold mt-1" style="color: #10B981;">
                            <i class="fas fa-user-cog me-1"></i> Utilisateurs : <?= number_format($stats['utilisateurs']) ?>
                        </div>
                    </div>
                </div>

                <!-- Paiements jour -->
                <div class="col-md-6 col-lg-4 col-xl">
                    <div class="card border-0 rounded-4 shadow-sm h-100 p-3">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Paiements aujourd'hui
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(245, 158, 11, 0.12); color: #D97706; font-size: 1.1rem;">
                                <i class="fas fa-credit-card"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #D97706; letter-spacing: -0.5px;">
                            <?= number_format($stats['paiements_jour']) ?>
                        </div>
                        <div class="small fw-semibold mt-1" style="color: #10B981;">
                            <i class="fas fa-money-bill me-1"></i> <?= number_format($stats['montant_jour'], 0, ',', ' ') ?> FCFA
                        </div>
                    </div>
                </div>

                <!-- Paiements mois -->
                <div class="col-md-6 col-lg-4 col-xl">
                    <div class="card border-0 rounded-4 shadow-sm h-100 p-3">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Paiements du mois
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(239, 68, 68, 0.12); color: #DC2626; font-size: 1.1rem;">
                                <i class="fas fa-calendar-check"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #DC2626; letter-spacing: -0.5px;">
                            <?= number_format($stats['paiements_mois']) ?>
                        </div>
                        <div class="small fw-semibold mt-1" style="color: #10B981;">
                            <i class="fas fa-money-bill-wave me-1"></i> <?= number_format($stats['montant_mois'], 0, ',', ' ') ?> FCFA
                        </div>
                    </div>
                </div>
            </div>

            <!-- ===== DERNIÈRES ACTUALITÉS ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-newspaper me-2" style="color: #D4AF37;"></i> Dernières actualités
                        </h6>
                        <a href="admin_actualites.php" class="text-decoration-none fw-semibold small" style="color: #0A2540;">
                            Voir toutes les actualités <i class="fas fa-arrow-right ms-1"></i>
                        </a>
                    </div>

                    <?php if(count($dernieres_actus) > 0): ?>
                        <div class="row g-3">
                            <?php foreach($dernieres_actus as $actu): ?>
                                <div class="col-md-4">
                                    <div class="card h-100 border rounded-4 overflow-hidden shadow-sm">
                                        <?php if(!empty($actu['image'])): ?>
                                            <img src="uploads/actualites/<?= htmlspecialchars($actu['image']) ?>"
                                                 class="card-img-top"
                                                 alt="<?= htmlspecialchars($actu['titre']) ?>"
                                                 style="height:150px;object-fit:cover;">
                                        <?php else: ?>
                                            <div class="card-img-top d-flex align-items-center justify-content-center"
                                                 style="height:150px; background: linear-gradient(135deg, #0A2540 0%, #1E3A5F 100%); color:white;">
                                                <i class="fas fa-newspaper" style="font-size:3rem; opacity:0.5;"></i>
                                            </div>
                                        <?php endif; ?>
                                        <div class="card-body">
                                            <?php if($actu['important'] == 1): ?>
                                                <span class="badge rounded-pill mb-2 fw-semibold"
                                                      style="background: #D4AF37; color: #0A2540;">
                                                    ⭐ À la une
                                                </span>
                                            <?php endif; ?>
                                            <h6 class="card-title fw-bold" style="color: #0A2540;">
                                                <?= htmlspecialchars($actu['titre']) ?>
                                            </h6>
                                            <p class="card-text small text-secondary mb-0">
                                                <?= htmlspecialchars(substr(strip_tags($actu['contenu']), 0, 80)) ?>...
                                            </p>
                                        </div>
                                        <div class="card-footer bg-transparent border-0 pt-0">
                                            <small class="text-secondary">
                                                <i class="fas fa-calendar-alt me-1" style="color: #D4AF37;"></i>
                                                <?= date('d/m/Y', strtotime($actu['date_publication'])) ?>
                                            </small>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <div class="text-center py-4 text-secondary">
                            <i class="fas fa-newspaper" style="font-size: 2rem; color: #CBD5E1;"></i>
                            <p class="mt-2 mb-2">Aucune actualité publiée</p>
                            <a href="admin_actualites.php" class="btn btn-sm rounded-pill fw-semibold text-white"
                               style="background: #0A2540; border: none;">
                                <i class="fas fa-plus me-1"></i> Ajouter une actualité
                            </a>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- ===== WIDGETS (Inscriptions + Paiements) ===== -->
            <div class="row g-4 mb-4">
                <!-- Dernières inscriptions -->
                <div class="col-lg-7">
                    <div class="card border-0 rounded-4 shadow-sm h-100">
                        <div class="card-body p-4">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h6 class="fw-bold mb-0" style="color: #0A2540;">
                                    <i class="fas fa-user-plus me-2" style="color: #D4AF37;"></i> Dernières inscriptions
                                </h6>
                                <a href="admin_inscriptions.php" class="text-decoration-none fw-semibold small" style="color: #0A2540;">
                                    Voir tout <i class="fas fa-arrow-right ms-1"></i>
                                </a>
                            </div>

                            <?php if(count($dernieres_inscriptions) > 0): ?>
                                <?php foreach($dernieres_inscriptions as $inscription): ?>
                                    <div class="d-flex align-items-center py-2 border-bottom">
                                        <div class="d-flex align-items-center justify-content-center rounded-circle me-3 flex-shrink-0"
                                             style="width: 38px; height: 38px; background: rgba(10, 37, 64, 0.08); color: #0A2540;">
                                            <i class="fas fa-user-plus" style="font-size: 0.85rem;"></i>
                                        </div>
                                        <div class="flex-grow-1 min-w-0">
                                            <div class="small">
                                                <strong style="color: #0A2540;"><?= htmlspecialchars($inscription['prenom'] . ' ' . $inscription['nom']) ?></strong>
                                                <span class="text-secondary mx-1">·</span>
                                                <span class="text-secondary"><?= htmlspecialchars($inscription['matricule']) ?></span>
                                            </div>
                                            <small class="text-secondary">
                                                Classe : <?= htmlspecialchars($inscription['classe']) ?>
                                            </small>
                                        </div>
                                        <div class="text-end">
                                            <small class="text-secondary d-block">
                                                <i class="far fa-calendar-alt"></i>
                                                <?= date('d/m/Y', strtotime($inscription['date_inscription'])) ?>
                                            </small>
                                            <span class="badge rounded-pill mt-1 fw-semibold"
                                                  style="background: <?= $inscription['type_inscription'] == 'INSCRIPTION' ? '#DBEAFE' : '#DCFCE7' ?>; color: <?= $inscription['type_inscription'] == 'INSCRIPTION' ? '#1E40AF' : '#166534' ?>; font-size: 0.65rem;">
                                                <?= htmlspecialchars($inscription['type_inscription']) ?>
                                            </span>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <div class="text-center py-4 text-secondary">
                                    <i class="fas fa-inbox" style="font-size: 2rem; color: #CBD5E1;"></i>
                                    <p class="mt-2 mb-0">Aucune inscription récente</p>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Derniers paiements -->
                <div class="col-lg-5">
                    <div class="card border-0 rounded-4 shadow-sm h-100">
                        <div class="card-body p-4">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h6 class="fw-bold mb-0" style="color: #0A2540;">
                                    <i class="fas fa-credit-card me-2" style="color: #D4AF37;"></i> Derniers paiements
                                </h6>
                                <a href="admin_paiements.php" class="text-decoration-none fw-semibold small" style="color: #0A2540;">
                                    Voir tout <i class="fas fa-arrow-right ms-1"></i>
                                </a>
                            </div>

                            <?php if(count($derniers_paiements) > 0): ?>
                                <?php foreach($derniers_paiements as $paiement): ?>
                                    <div class="d-flex align-items-center py-2 border-bottom">
                                        <div class="d-flex align-items-center justify-content-center rounded-circle me-3 flex-shrink-0"
                                             style="width: 38px; height: 38px; background: rgba(16, 185, 129, 0.12); color: #059669;">
                                            <i class="fas fa-money-bill" style="font-size: 0.85rem;"></i>
                                        </div>
                                        <div class="flex-grow-1 min-w-0">
                                            <div class="small">
                                                <strong style="color: #0A2540;"><?= htmlspecialchars($paiement['prenom'] . ' ' . $paiement['nom']) ?></strong>
                                                <span class="text-secondary mx-1">·</span>
                                                <span class="text-secondary"><?= htmlspecialchars($paiement['matricule']) ?></span>
                                            </div>
                                            <small class="text-secondary"><?= htmlspecialchars($paiement['frais']) ?></small>
                                        </div>
                                        <div class="text-end">
                                            <small class="text-secondary d-block">
                                                <i class="far fa-calendar-alt"></i>
                                                <?= date('d/m/Y', strtotime($paiement['date_paiement'])) ?>
                                            </small>
                                            <span class="badge rounded-pill mt-1 fw-semibold"
                                                  style="background: #DCFCE7; color: #166534; font-size: 0.65rem;">
                                                <?= number_format($paiement['montant_paye'], 0, ',', ' ') ?> FCFA
                                            </span>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <div class="text-center py-4 text-secondary">
                                    <i class="fas fa-inbox" style="font-size: 2rem; color: #CBD5E1;"></i>
                                    <p class="mt-2 mb-0">Aucun paiement récent</p>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ===== STATS DÉTAILLÉES ===== -->
            <div class="row g-4 mb-4">
                <!-- Répartition par sexe -->
                <div class="col-md-6">
                    <div class="card border-0 rounded-4 shadow-sm h-100">
                        <div class="card-body p-4">
                            <h6 class="fw-bold mb-3" style="color: #0A2540;">
                                <i class="fas fa-venus-mars me-2" style="color: #D4AF37;"></i> Répartition par sexe
                            </h6>
                            <?php if(!empty($sexe_stats)): ?>
                                <div class="row g-3 text-center">
                                    <div class="col-6">
                                        <div class="p-3 rounded-3" style="background: rgba(10, 37, 64, 0.06);">
                                            <h2 class="fw-black mb-0" style="color: #0A2540;"><?= $sexe_stats['M'] ?? 0 ?></h2>
                                            <small class="text-secondary fw-semibold text-uppercase" style="font-size: 0.7rem; letter-spacing: 0.08em;">Garçons</small>
                                        </div>
                                    </div>
                                    <div class="col-6">
                                        <div class="p-3 rounded-3" style="background: rgba(212, 175, 55, 0.1);">
                                            <h2 class="fw-black mb-0" style="color: #B8941F;"><?= $sexe_stats['F'] ?? 0 ?></h2>
                                            <small class="text-secondary fw-semibold text-uppercase" style="font-size: 0.7rem; letter-spacing: 0.08em;">Filles</small>
                                        </div>
                                    </div>
                                </div>
                            <?php else: ?>
                                <div class="text-center py-3 text-secondary">Aucune donnée</div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Répartition par statut -->
                <div class="col-md-6">
                    <div class="card border-0 rounded-4 shadow-sm h-100">
                        <div class="card-body p-4">
                            <h6 class="fw-bold mb-3" style="color: #0A2540;">
                                <i class="fas fa-chart-pie me-2" style="color: #D4AF37;"></i> Répartition par statut
                            </h6>
                            <?php if(!empty($statut_stats)): ?>
                                <div class="d-flex flex-wrap gap-2">
                                    <?php
                                    $couleurs = [
                                        'ACTIF' => ['bg' => '#DCFCE7', 'color' => '#166534'],
                                        'TRANSFERE' => ['bg' => '#FEF3C7', 'color' => '#92400E'],
                                        'EXCLU' => ['bg' => '#FEE2E2', 'color' => '#991B1B'],
                                        'DIPLOME' => ['bg' => '#DBEAFE', 'color' => '#1E40AF'],
                                        'ABANDON' => ['bg' => '#F1F5F9', 'color' => '#475569'],
                                    ];
                                    foreach($statut_stats as $statut => $total):
                                        $c = $couleurs[$statut] ?? ['bg' => '#F1F5F9', 'color' => '#475569'];
                                    ?>
                                        <span class="badge rounded-pill fw-semibold px-3 py-2"
                                              style="background: <?= $c['bg'] ?>; color: <?= $c['color'] ?>; font-size: 0.8rem;">
                                            <?= htmlspecialchars($statut) ?> : <?= $total ?>
                                        </span>
                                    <?php endforeach; ?>
                                </div>
                            <?php else: ?>
                                <div class="text-center py-3 text-secondary">Aucune donnée</div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ===== FOOTER ===== -->
            <div class="text-center text-secondary py-4 mt-4 border-top">
                <small>
                    &copy; <?= date('Y') ?> Centre Scolaire Henri Asnath — Tous droits réservés
                    <span class="mx-2">|</span>
                    Version 1.0
                </small>
            </div>

        </div>
    </main>

</div>

<!-- ===== BOOTSTRAP JS ===== -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>