<?php
// admin_dg.php - Dashboard DG/DGA avec Présences & Comptabilité
session_start();

// Vérifier si l'utilisateur est connecté
if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// Vérifier que l'utilisateur a le rôle DG ou DGA
$role = null;

$stmt = $pdo->prepare("
    SELECT r.nom_role 
    FROM utilisateurs u 
    JOIN roles r ON u.id_role = r.id_role 
    WHERE u.id_utilisateur = ?
");
$stmt->execute([$_SESSION['user_id']]);
$role = $stmt->fetch();

if(!$role) {
    $stmt = $pdo->prepare("
        SELECT r.nom_role 
        FROM personnel_administratif p
        JOIN roles r ON p.id_role = r.id_role
        WHERE p.id_personnel = ? AND p.actif = 1
    ");
    $stmt->execute([$_SESSION['user_id']]);
    $role = $stmt->fetch();
}

if(!$role || !in_array($role['nom_role'], ['DG', 'DGA'])) {
    $session_role = $_SESSION['role_nom'] ?? '';
    if($session_role !== 'DG' && $session_role !== 'DGA') {
        header('Location: acces_refuse.php');
        exit;
    }
}

// Définir $role_nom pour la sidebar
$role_nom = $role['nom_role'] ?? 'DG';
$_SESSION['role_nom'] = $role_nom;

// Récupérer les infos de l'utilisateur
$stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ?");
$stmt->execute([$_SESSION['user_id']]);
$user = $stmt->fetch();

// ===== STATISTIQUES GÉNÉRALES =====
$stats = [];

// Total élèves actifs
$stmt = $pdo->query("SELECT COUNT(*) as total FROM eleves WHERE statut = 'ACTIF'");
$stats['eleves'] = $stmt->fetch()['total'] ?? 0;

// Total classes
$stmt = $pdo->query("SELECT COUNT(*) as total FROM classes");
$stats['classes'] = $stmt->fetch()['total'] ?? 0;

// Total enseignants actifs
$stmt = $pdo->query("SELECT COUNT(*) as total FROM enseignants WHERE actif = 1");
$stats['enseignants'] = $stmt->fetch()['total'] ?? 0;

// Total personnel administratif actif
$stmt = $pdo->query("SELECT COUNT(*) as total FROM personnel_administratif WHERE actif = 1");
$stats['personnel'] = $stmt->fetch()['total'] ?? 0;

// Année scolaire active
$stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1");
$annee_active = $stmt->fetch();

// ===== PRÉSENCES DU JOUR (DYNAMIQUES) =====

// Présences élèves - Présents
$stmt = $pdo->query("
    SELECT COUNT(*) as total 
    FROM presences_eleves 
    WHERE date_jour = CURDATE() AND statut = 'PRESENT'
");
$stats['eleves_presents'] = $stmt->fetch()['total'] ?? 0;

// Présences élèves - Absents
$stmt = $pdo->query("
    SELECT COUNT(*) as total 
    FROM presences_eleves 
    WHERE date_jour = CURDATE() AND statut = 'ABSENT'
");
$stats['eleves_absents'] = $stmt->fetch()['total'] ?? 0;

// Présences élèves - Retards
$stmt = $pdo->query("
    SELECT COUNT(*) as total 
    FROM presences_eleves 
    WHERE date_jour = CURDATE() AND statut = 'RETARD'
");
$stats['eleves_retards'] = $stmt->fetch()['total'] ?? 0;

// Total élèves ayant pointé aujourd'hui
$stmt = $pdo->query("
    SELECT COUNT(*) as total 
    FROM presences_eleves 
    WHERE date_jour = CURDATE()
");
$stats['eleves_total_pointes'] = $stmt->fetch()['total'] ?? 0;

// Présences personnel - Présents
$stmt = $pdo->query("
    SELECT COUNT(*) as total 
    FROM presences
    WHERE date_jour = CURDATE() AND statut = 'PRESENT'
");
$stats['personnel_presents'] = $stmt->fetch()['total'] ?? 0;

// Présences personnel - Absents
$stmt = $pdo->query("
    SELECT COUNT(*) as total 
    FROM presences
    WHERE date_jour = CURDATE() AND statut = 'ABSENT'
");
$stats['personnel_absents'] = $stmt->fetch()['total'] ?? 0;

// Présences personnel - Retards
$stmt = $pdo->query("
    SELECT COUNT(*) as total 
    FROM presences
    WHERE date_jour = CURDATE() AND statut = 'RETARD'
");
$stats['personnel_retards'] = $stmt->fetch()['total'] ?? 0;

// Total personnel ayant pointé aujourd'hui
$stmt = $pdo->query("
    SELECT COUNT(*) as total 
    FROM presences
    WHERE date_jour = CURDATE()
");
$stats['personnel_total_pointes'] = $stmt->fetch()['total'] ?? 0;

// ===== COMPTABILITÉ =====

// Total des paiements du jour
$stmt = $pdo->query("
    SELECT COUNT(*) as total, COALESCE(SUM(montant_paye), 0) as montant 
    FROM paiements 
    WHERE DATE(date_paiement) = CURDATE()
");
$paiements_jour = $stmt->fetch();
$stats['paiements_jour'] = $paiements_jour['total'] ?? 0;
$stats['montant_jour'] = $paiements_jour['montant'] ?? 0;

// Total des paiements du mois
$stmt = $pdo->query("
    SELECT COUNT(*) as total, COALESCE(SUM(montant_paye), 0) as montant 
    FROM paiements 
    WHERE MONTH(date_paiement) = MONTH(CURDATE()) 
    AND YEAR(date_paiement) = YEAR(CURDATE())
");
$paiements_mois = $stmt->fetch();
$stats['paiements_mois'] = $paiements_mois['total'] ?? 0;
$stats['montant_mois'] = $paiements_mois['montant'] ?? 0;

// ===== NOTIFICATIONS BULLETINS =====

// Bulletins en attente de validation
$stmt = $pdo->query("
    SELECT COUNT(*) as total 
    FROM bulletin_validation 
    WHERE statut_validation = 'EN_ATTENTE'
");
$stats['bulletins_en_attente'] = $stmt->fetch()['total'] ?? 0;

// Notifications de lecture des parents non lues
$stmt = $pdo->query("
    SELECT COUNT(*) as total 
    FROM notifications_parent_lecture 
    WHERE lu_par_direction = 0
");
$stats['notifications_non_lues'] = $stmt->fetch()['total'] ?? 0;

// Total des paiements de l'année
$stmt = $pdo->query("
    SELECT COUNT(*) as total, COALESCE(SUM(montant_paye), 0) as montant 
    FROM paiements 
    WHERE YEAR(date_paiement) = YEAR(CURDATE())
");
$paiements_annee = $stmt->fetch();
$stats['paiements_annee'] = $paiements_annee['total'] ?? 0;
$stats['montant_annee'] = $paiements_annee['montant'] ?? 0;

// Total des paiements de la cantine du mois
$stmt = $pdo->query("
    SELECT COUNT(*) as total, COALESCE(SUM(montant_paye), 0) as montant 
    FROM paiements_cantine 
    WHERE MONTH(date_paiement) = MONTH(CURDATE()) 
    AND YEAR(date_paiement) = YEAR(CURDATE())
");
$cantine_mois = $stmt->fetch();
$stats['cantine_mois'] = $cantine_mois['total'] ?? 0;
$stats['cantine_montant_mois'] = $cantine_mois['montant'] ?? 0;

// ===== ACTUALITÉS =====
// Récupérer le nombre total d'actualités
$stmt = $pdo->query("SELECT COUNT(*) as total FROM actualites");
$total_actualites = $stmt->fetch()['total'] ?? 0;

// Récupérer les 3 dernières actualités publiées
$stmt = $pdo->query("
    SELECT * FROM actualites 
    WHERE publie = 1 
    ORDER BY important DESC, date_publication DESC 
    LIMIT 3
");
$dernieres_actus = $stmt->fetchAll();

// ===== LISTES =====

// Élèves présents aujourd'hui
$stmt = $pdo->query("
    SELECT e.nom, e.prenom, e.matricule, c.libelle as classe, pe.statut
    FROM presences_eleves pe
    JOIN eleves e ON pe.id_eleve = e.id_eleve
    JOIN classes c ON pe.id_classe = c.id_classe
    WHERE pe.date_jour = CURDATE() AND pe.statut = 'PRESENT'
    LIMIT 10
");
$eleves_presents = $stmt->fetchAll();

// Élèves absents aujourd'hui
$stmt = $pdo->query("
    SELECT e.nom, e.prenom, e.matricule, c.libelle as classe, pe.statut, pe.motif
    FROM presences_eleves pe
    JOIN eleves e ON pe.id_eleve = e.id_eleve
    JOIN classes c ON pe.id_classe = c.id_classe
    WHERE pe.date_jour = CURDATE() AND pe.statut = 'ABSENT'
    LIMIT 10
");
$eleves_absents = $stmt->fetchAll();

// Personnel présent aujourd'hui
$stmt = $pdo->query("
    SELECT u.nom, u.prenom, u.identifiant, r.nom_role, pp.statut
    FROM presences pp
    JOIN utilisateurs u ON pp.id_utilisateur = u.id_utilisateur
    JOIN roles r ON u.id_role = r.id_role
    WHERE pp.date_jour = CURDATE() AND pp.statut = 'PRESENT'
    LIMIT 10
");
$personnel_presents = $stmt->fetchAll();

// Personnel absent aujourd'hui
$stmt = $pdo->query("
    SELECT u.nom, u.prenom, u.identifiant, r.nom_role, pp.statut, pp.motif
    FROM presences pp
    JOIN utilisateurs u ON pp.id_utilisateur = u.id_utilisateur
    JOIN roles r ON u.id_role = r.id_role
    WHERE pp.date_jour = CURDATE() AND pp.statut = 'ABSENT'
    LIMIT 10
");
$personnel_absents = $stmt->fetchAll();

// Derniers paiements
$stmt = $pdo->query("
    SELECT p.*, e.nom, e.prenom, e.matricule, tf.libelle as frais
    FROM paiements p
    JOIN eleves e ON p.id_eleve = e.id_eleve
    JOIN types_frais tf ON p.id_type_frais = tf.id_type_frais
    ORDER BY p.date_paiement DESC
    LIMIT 10
");
$derniers_paiements = $stmt->fetchAll();

// Messages non lus pour le badge
$stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE id_destinataire = ? AND lu = 0");
$stmt->execute([$_SESSION['user_id']]);
$non_lus = $stmt->fetch()['total'] ?? 0;

// ===== VÉRIFIER LA TABLE ACTUALITÉS =====
// Si la table n'existe pas, créer une variable par défaut
// (gère l'erreur si la table n'est pas encore créée)
if(!isset($total_actualites)) {
    $total_actualites = 0;
    $dernieres_actus = [];
}
// ===== LIEN TABLEAU DE BORD + SIDEBAR =====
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
        default:                        return 'admin.php';
    }
}
$lien_dashboard = lienTableauDeBord($role['nom_role'] ?? $_SESSION['role_nom'] ?? '');

// ===== VARIABLES POUR LA SIDEBAR PARTAGÉE =====
$current_page = basename($_SERVER['PHP_SELF']);

$sidebar_stats = [
    'eleves'                 => $stats['eleves']      ?? 0,
    'classes'                => $stats['classes']     ?? 0,
    'personnel'              => $stats['personnel']   ?? 0,
    'enseignants'            => $stats['enseignants'] ?? 0,
    'utilisateurs'           => 0,
    'notifications_non_lues' => 0,
];

// Compter les notifications non lues pour le DG/DGA
$stmt = $pdo->query("
    SELECT COUNT(*) as total 
    FROM notifications_parent_lecture 
    WHERE lu_par_direction = 0
");
$sidebar_stats['notifications_non_lues'] = $stmt->fetch()['total'] ?? 0;
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard DG/DGA - Centre Scolaire Henri Asnath</title>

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
            <?php
            $stats_original = $stats ?? null;
            $stats          = $sidebar_stats;
            include 'sidebar_admin_content.php';
            $stats          = $stats_original;
            ?>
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
                    <span class="d-block fw-black text-white" style="font-family: 'Playfair Display', serif; font-size: 1.05rem;">
                        Henri Asnath
                    </span>
                    <span class="d-block text-uppercase fw-bold" style="color: #D4AF37; font-size: 0.55rem; letter-spacing: 0.2em;">
                        Centre Scolaire
                    </span>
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
                        <?= htmlspecialchars($role['nom_role'] ?? 'DG') ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <?php
            $stats_original = $stats ?? null;
            $stats          = $sidebar_stats;
            include 'sidebar_admin_content.php';
            $stats          = $stats_original;
            ?>
        </nav>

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
                            Tableau de bord — Direction
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-calendar-alt me-1" style="color: #D4AF37;"></i>
                            <?php
                            // Date en français
                            $jours_fr = ['Sunday'=>'Dimanche','Monday'=>'Lundi','Tuesday'=>'Mardi','Wednesday'=>'Mercredi','Thursday'=>'Jeudi','Friday'=>'Vendredi','Saturday'=>'Samedi'];
                            $mois_fr  = ['January'=>'Janvier','February'=>'Février','March'=>'Mars','April'=>'Avril','May'=>'Mai','June'=>'Juin','July'=>'Juillet','August'=>'Août','September'=>'Septembre','October'=>'Octobre','November'=>'Novembre','December'=>'Décembre'];
                            echo $jours_fr[date('l')] . ' ' . date('d') . ' ' . $mois_fr[date('F')] . ' ' . date('Y');
                            ?>
                            <span class="badge rounded-pill ms-2 fw-semibold"
                                  style="background: rgba(10, 37, 64, 0.08); color: #0A2540;">
                                <span class="d-inline-block rounded-circle me-1" style="width:6px; height:6px; background:#10B981;"></span>
                                <?= htmlspecialchars($annee_active['libelle'] ?? 'Aucune année active') ?>
                            </span>
                        </p>
                    </div>
                </div>

                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <a href="admin_historique_presences.php"
                       class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: 1px solid rgba(10, 37, 64, 0.15); padding: 8px 18px;">
                        <i class="fas fa-calendar-check me-1"></i> Historique
                    </a>
                    <a href="<?= htmlspecialchars($lien_dashboard) ?>"
                       class="btn btn-sm rounded-pill fw-semibold"
                       style="background: #F1F5F9; color: #64748B; border: none; padding: 8px 18px;">
                        <i class="fas fa-home me-1"></i> Tableau de bord
                    </a>
                </div>
            </div>

            <!-- ============================================================ -->
            <!-- ===== STATISTIQUES GÉNÉRALES ===== -->
            <!-- ============================================================ -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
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
                        <div class="small text-secondary fw-semibold">
                            <?= number_format($stats['classes']) ?> classes
                        </div>
                    </div>
                </div>

                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Enseignants
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.1rem;">
                                <i class="fas fa-chalkboard-teacher"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #059669; letter-spacing: -0.5px;">
                            <?= number_format($stats['enseignants']) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">
                            <?= number_format($stats['personnel']) ?> personnel
                        </div>
                    </div>
                </div>

                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Présents aujourd'hui
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 1.1rem;">
                                <i class="fas fa-user-check"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #B8941F; letter-spacing: -0.5px;">
                            <?= number_format($stats['eleves_presents'] + $stats['personnel_presents']) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">
                            Élèves : <?= $stats['eleves_presents'] ?> · Pers. : <?= $stats['personnel_presents'] ?>
                        </div>
                    </div>
                </div>

                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Absents aujourd'hui
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(220, 38, 38, 0.12); color: #DC2626; font-size: 1.1rem;">
                                <i class="fas fa-user-times"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #DC2626; letter-spacing: -0.5px;">
                            <?= number_format($stats['eleves_absents'] + $stats['personnel_absents']) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">
                            Élèves : <?= $stats['eleves_absents'] ?> · Pers. : <?= $stats['personnel_absents'] ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ============================================================ -->
            <!-- ===== BULLETINS ===== -->
            <!-- ============================================================ -->
            <div class="row g-4 mb-4">
                <div class="col-md-6">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Bulletins en attente
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 1.1rem;">
                                <i class="fas fa-clock"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #B8941F; letter-spacing: -0.5px;">
                            <?= number_format($stats['bulletins_en_attente']) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">
                            En attente de validation
                        </div>
                        <a href="admin_validation_bulletins.php" class="btn btn-sm mt-2" style="background: var(--primary); border: none; color: white;">
                            <i class="fas fa-check-circle me-1"></i> Valider
                        </a>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Notifications parents
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.1rem;">
                                <i class="fas fa-bell"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #059669; letter-spacing: -0.5px;">
                            <?= number_format($stats['notifications_non_lues']) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">
                            Confirmations de lecture
                        </div>
                        <a href="admin_notifications_parent.php" class="btn btn-sm mt-2" style="background: #059669; border: none; color: white;">
                            <i class="fas fa-eye me-1"></i> Voir
                        </a>
                    </div>
                </div>
            </div>

            <!-- ============================================================ -->
            <!-- ===== PRÉSENCES ===== -->
            <!-- ============================================================ -->
            <div class="row g-4 mb-4">
                <!-- Présences Élèves -->
                <div class="col-lg-6">
                    <div class="card border-0 rounded-4 shadow-sm h-100">
                        <div class="card-body p-4">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h6 class="fw-bold mb-0" style="color: #0A2540;">
                                    <i class="fas fa-user-graduate me-2" style="color: #D4AF37;"></i>
                                    Présences élèves
                                </h6>
                                <span class="badge rounded-pill fw-semibold"
                                      style="background: #0A2540; color: white; font-size: 0.7rem; padding: 5px 12px;">
                                    Aujourd'hui
                                </span>
                            </div>

                            <div class="row g-2 mb-3">
                                <div class="col-4">
                                    <div class="p-2 text-center rounded-3" style="background: #DCFCE7;">
                                        <span class="d-block fw-black" style="color: #059669; font-size: 1.25rem;">
                                            <?= $stats['eleves_presents'] ?>
                                        </span>
                                        <small class="text-secondary fw-semibold" style="font-size: 0.72rem;">Présents</small>
                                    </div>
                                </div>
                                <div class="col-4">
                                    <div class="p-2 text-center rounded-3" style="background: #FEF3C7;">
                                        <span class="d-block fw-black" style="color: #D97706; font-size: 1.25rem;">
                                            <?= $stats['eleves_retards'] ?>
                                        </span>
                                        <small class="text-secondary fw-semibold" style="font-size: 0.72rem;">Retards</small>
                                    </div>
                                </div>
                                <div class="col-4">
                                    <div class="p-2 text-center rounded-3" style="background: #FEE2E2;">
                                        <span class="d-block fw-black" style="color: #DC2626; font-size: 1.25rem;">
                                            <?= $stats['eleves_absents'] ?>
                                        </span>
                                        <small class="text-secondary fw-semibold" style="font-size: 0.72rem;">Absents</small>
                                    </div>
                                </div>
                            </div>

                            <?php if(count($eleves_absents) > 0): ?>
                                <div class="mt-2">
                                    <small class="text-secondary fw-bold text-uppercase" style="font-size: 0.7rem; letter-spacing: 0.05em;">
                                        Derniers absents
                                    </small>
                                    <?php foreach(array_slice($eleves_absents, 0, 3) as $absent): ?>
                                        <div class="d-flex align-items-center py-2 border-bottom" style="border-color: #F1F5F9 !important;">
                                            <div class="flex-grow-1">
                                                <div class="fw-semibold" style="color: #0A2540; font-size: 0.88rem;">
                                                    <?= htmlspecialchars($absent['prenom'] . ' ' . $absent['nom']) ?>
                                                </div>
                                                <div class="small text-secondary">
                                                    <?= htmlspecialchars($absent['matricule']) ?> · <?= htmlspecialchars($absent['classe']) ?>
                                                </div>
                                            </div>
                                            <span class="badge rounded-pill fw-semibold"
                                                  style="background: #FEE2E2; color: #DC2626; font-size: 0.65rem; padding: 4px 10px;">
                                                <?= htmlspecialchars($absent['statut']) ?>
                                            </span>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php else: ?>
                                <div class="text-center py-3 text-secondary">
                                    <i class="fas fa-check-circle" style="color: #059669; font-size: 1.5rem;"></i>
                                    <small class="d-block mt-1">Aucun élève absent aujourd'hui</small>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Présences Personnel -->
                <div class="col-lg-6">
                    <div class="card border-0 rounded-4 shadow-sm h-100">
                        <div class="card-body p-4">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h6 class="fw-bold mb-0" style="color: #0A2540;">
                                    <i class="fas fa-user-tie me-2" style="color: #D4AF37;"></i>
                                    Présences personnel
                                </h6>
                                <span class="badge rounded-pill fw-semibold"
                                      style="background: #0A2540; color: white; font-size: 0.7rem; padding: 5px 12px;">
                                    Aujourd'hui
                                </span>
                            </div>

                            <div class="row g-2 mb-3">
                                <div class="col-4">
                                    <div class="p-2 text-center rounded-3" style="background: #DCFCE7;">
                                        <span class="d-block fw-black" style="color: #059669; font-size: 1.25rem;">
                                            <?= $stats['personnel_presents'] ?>
                                        </span>
                                        <small class="text-secondary fw-semibold" style="font-size: 0.72rem;">Présents</small>
                                    </div>
                                </div>
                                <div class="col-4">
                                    <div class="p-2 text-center rounded-3" style="background: #FEF3C7;">
                                        <span class="d-block fw-black" style="color: #D97706; font-size: 1.25rem;">
                                            <?= $stats['personnel_retards'] ?>
                                        </span>
                                        <small class="text-secondary fw-semibold" style="font-size: 0.72rem;">Retards</small>
                                    </div>
                                </div>
                                <div class="col-4">
                                    <div class="p-2 text-center rounded-3" style="background: #FEE2E2;">
                                        <span class="d-block fw-black" style="color: #DC2626; font-size: 1.25rem;">
                                            <?= $stats['personnel_absents'] ?>
                                        </span>
                                        <small class="text-secondary fw-semibold" style="font-size: 0.72rem;">Absents</small>
                                    </div>
                                </div>
                            </div>

                            <?php if(count($personnel_absents) > 0): ?>
                                <div class="mt-2">
                                    <small class="text-secondary fw-bold text-uppercase" style="font-size: 0.7rem; letter-spacing: 0.05em;">
                                        Derniers absents
                                    </small>
                                    <?php foreach(array_slice($personnel_absents, 0, 3) as $absent): ?>
                                        <div class="d-flex align-items-center py-2 border-bottom" style="border-color: #F1F5F9 !important;">
                                            <div class="flex-grow-1">
                                                <div class="fw-semibold" style="color: #0A2540; font-size: 0.88rem;">
                                                    <?= htmlspecialchars($absent['prenom'] . ' ' . $absent['nom']) ?>
                                                </div>
                                                <div class="small text-secondary">
                                                    <?= htmlspecialchars($absent['identifiant']) ?> · <?= htmlspecialchars($absent['nom_role']) ?>
                                                </div>
                                            </div>
                                            <span class="badge rounded-pill fw-semibold"
                                                  style="background: #FEE2E2; color: #DC2626; font-size: 0.65rem; padding: 4px 10px;">
                                                <?= htmlspecialchars($absent['statut']) ?>
                                            </span>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php else: ?>
                                <div class="text-center py-3 text-secondary">
                                    <i class="fas fa-check-circle" style="color: #059669; font-size: 1.5rem;"></i>
                                    <small class="d-block mt-1">Aucun personnel absent aujourd'hui</small>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ============================================================ -->
            <!-- ===== COMPTABILITÉ ===== -->
            <!-- ============================================================ -->
            <div class="row g-3 mb-4">
                <div class="col-md-3 col-6">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start">
                            <div>
                                <div class="text-uppercase fw-bold text-secondary mb-1" style="font-size: 0.68rem; letter-spacing: 0.08em;">
                                    Aujourd'hui
                                </div>
                                <div class="fw-black" style="font-size: 1.5rem; color: #0A2540; letter-spacing: -0.5px;">
                                    <?= number_format($stats['montant_jour'], 0, ',', ' ') ?>
                                </div>
                                <div class="small text-secondary" style="font-size: 0.72rem;">
                                    <?= $stats['paiements_jour'] ?> paiements
                                </div>
                            </div>
                            <i class="fas fa-coins" style="font-size: 1.75rem; color: rgba(10, 37, 64, 0.15);"></i>
                        </div>
                    </div>
                </div>

                <div class="col-md-3 col-6">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start">
                            <div>
                                <div class="text-uppercase fw-bold text-secondary mb-1" style="font-size: 0.68rem; letter-spacing: 0.08em;">
                                    Ce mois
                                </div>
                                <div class="fw-black" style="font-size: 1.5rem; color: #059669; letter-spacing: -0.5px;">
                                    <?= number_format($stats['montant_mois'], 0, ',', ' ') ?>
                                </div>
                                <div class="small text-secondary" style="font-size: 0.72rem;">
                                    <?= $stats['paiements_mois'] ?> paiements
                                </div>
                            </div>
                            <i class="fas fa-calendar-alt" style="font-size: 1.75rem; color: rgba(5, 150, 105, 0.15);"></i>
                        </div>
                    </div>
                </div>

                <div class="col-md-3 col-6">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start">
                            <div>
                                <div class="text-uppercase fw-bold text-secondary mb-1" style="font-size: 0.68rem; letter-spacing: 0.08em;">
                                    Cette année
                                </div>
                                <div class="fw-black" style="font-size: 1.5rem; color: #B8941F; letter-spacing: -0.5px;">
                                    <?= number_format($stats['montant_annee'], 0, ',', ' ') ?>
                                </div>
                                <div class="small text-secondary" style="font-size: 0.72rem;">
                                    <?= $stats['paiements_annee'] ?> paiements
                                </div>
                            </div>
                            <i class="fas fa-calendar" style="font-size: 1.75rem; color: rgba(184, 148, 31, 0.15);"></i>
                        </div>
                    </div>
                </div>

                <div class="col-md-3 col-6">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start">
                            <div>
                                <div class="text-uppercase fw-bold text-secondary mb-1" style="font-size: 0.68rem; letter-spacing: 0.08em;">
                                    Cantine (mois)
                                </div>
                                <div class="fw-black" style="font-size: 1.5rem; color: #7C3AED; letter-spacing: -0.5px;">
                                    <?= number_format($stats['cantine_montant_mois'], 0, ',', ' ') ?>
                                </div>
                                <div class="small text-secondary" style="font-size: 0.72rem;">
                                    <?= $stats['cantine_mois'] ?> inscriptions
                                </div>
                            </div>
                            <i class="fas fa-utensils" style="font-size: 1.75rem; color: rgba(124, 58, 237, 0.15);"></i>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ============================================================ -->
            <!-- ===== DERNIÈRES ACTUALITÉS ===== -->
            <!-- ============================================================ -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-newspaper me-2" style="color: #D4AF37;"></i>
                            Dernières actualités
                        </h6>
                        <a href="admin_actualites.php" class="text-decoration-none fw-semibold small" style="color: #0A2540;">
                            Gérer <i class="fas fa-arrow-right ms-1"></i>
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
                                                      style="background: #D4AF37; color: #0A2540; font-size: 0.7rem; padding: 4px 10px;">
                                                    ⭐ À la une
                                                </span>
                                            <?php endif; ?>
                                            <h6 class="fw-bold mb-2" style="color: #0A2540; font-size: 0.92rem;">
                                                <?= htmlspecialchars($actu['titre']) ?>
                                            </h6>
                                            <p class="small text-secondary mb-0">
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
                            <p class="mt-2 mb-3">Aucune actualité publiée</p>
                            <a href="admin_actualites.php"
                               class="btn btn-sm rounded-pill fw-semibold text-white"
                               style="background: #0A2540; border: none; padding: 8px 20px;">
                                <i class="fas fa-plus me-1" style="color: #D4AF37;"></i> Ajouter une actualité
                            </a>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- ============================================================ -->
            <!-- ===== DERNIÈRES ACTIVITÉS ===== -->
            <!-- ============================================================ -->
            <div class="row g-4 mb-4">
                <!-- Derniers paiements -->
                <div class="col-lg-6">
                    <div class="card border-0 rounded-4 shadow-sm h-100">
                        <div class="card-body p-4">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h6 class="fw-bold mb-0" style="color: #0A2540;">
                                    <i class="fas fa-credit-card me-2" style="color: #D4AF37;"></i>
                                    Derniers paiements
                                </h6>
                                <a href="admin_paiements.php" class="text-decoration-none fw-semibold small" style="color: #0A2540;">
                                    Voir tout <i class="fas fa-arrow-right ms-1"></i>
                                </a>
                            </div>

                            <?php if(count($derniers_paiements) > 0): ?>
                                <?php foreach(array_slice($derniers_paiements, 0, 5) as $paiement): ?>
                                    <div class="d-flex align-items-center py-2 border-bottom" style="border-color: #F1F5F9 !important;">
                                        <div class="d-flex align-items-center justify-content-center rounded-circle me-3 flex-shrink-0"
                                             style="width: 36px; height: 36px; background: #DCFCE7; color: #059669;">
                                            <i class="fas fa-money-bill" style="font-size: 0.8rem;"></i>
                                        </div>
                                        <div class="flex-grow-1 min-w-0">
                                            <div class="small">
                                                <strong style="color: #0A2540;">
                                                    <?= htmlspecialchars($paiement['prenom'] . ' ' . $paiement['nom']) ?>
                                                </strong>
                                                <span class="text-secondary mx-1">·</span>
                                                <span class="text-secondary"><?= htmlspecialchars($paiement['frais']) ?></span>
                                            </div>
                                            <div class="text-secondary" style="font-size: 0.72rem;">
                                                <i class="far fa-calendar-alt me-1"></i>
                                                <?= date('d/m/Y', strtotime($paiement['date_paiement'])) ?>
                                            </div>
                                        </div>
                                        <div class="fw-bold" style="color: #059669; font-size: 0.85rem;">
                                            <?= number_format($paiement['montant_paye'], 0, ',', ' ') ?> F
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <div class="text-center py-4 text-secondary">
                                    <i class="fas fa-inbox" style="font-size: 1.75rem; color: #CBD5E1;"></i>
                                    <p class="mt-2 mb-0 small">Aucun paiement récent</p>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Activités récentes -->
                <div class="col-lg-6">
                    <div class="card border-0 rounded-4 shadow-sm h-100">
                        <div class="card-body p-4">
                            <h6 class="fw-bold mb-3" style="color: #0A2540;">
                                <i class="fas fa-clock me-2" style="color: #D4AF37;"></i>
                                Activités récentes
                            </h6>

                            <div class="d-flex align-items-center py-2 border-bottom" style="border-color: #F1F5F9 !important;">
                                <div class="d-flex align-items-center justify-content-center rounded-circle me-3 flex-shrink-0"
                                     style="width: 36px; height: 36px; background: rgba(10, 37, 64, 0.08); color: #0A2540;">
                                    <i class="fas fa-user-plus" style="font-size: 0.8rem;"></i>
                                </div>
                                <div>
                                    <div class="fw-semibold small" style="color: #0A2540;">Nouvelle inscription</div>
                                    <div class="text-secondary" style="font-size: 0.72rem;">Il y a 2 heures</div>
                                </div>
                            </div>

                            <div class="d-flex align-items-center py-2 border-bottom" style="border-color: #F1F5F9 !important;">
                                <div class="d-flex align-items-center justify-content-center rounded-circle me-3 flex-shrink-0"
                                     style="width: 36px; height: 36px; background: #FEF3C7; color: #D97706;">
                                    <i class="fas fa-user-times" style="font-size: 0.8rem;"></i>
                                </div>
                                <div>
                                    <div class="fw-semibold small" style="color: #0A2540;">Absence signalée</div>
                                    <div class="text-secondary" style="font-size: 0.72rem;">Il y a 3 heures</div>
                                </div>
                            </div>

                            <div class="d-flex align-items-center py-2 border-bottom" style="border-color: #F1F5F9 !important;">
                                <div class="d-flex align-items-center justify-content-center rounded-circle me-3 flex-shrink-0"
                                     style="width: 36px; height: 36px; background: #DCFCE7; color: #059669;">
                                    <i class="fas fa-credit-card" style="font-size: 0.8rem;"></i>
                                </div>
                                <div>
                                    <div class="fw-semibold small" style="color: #0A2540;">Paiement effectué</div>
                                    <div class="text-secondary" style="font-size: 0.72rem;">Il y a 5 heures</div>
                                </div>
                            </div>

                            <div class="d-flex align-items-center py-2">
                                <div class="d-flex align-items-center justify-content-center rounded-circle me-3 flex-shrink-0"
                                     style="width: 36px; height: 36px; background: #FEE2E2; color: #DC2626;">
                                    <i class="fas fa-exclamation-triangle" style="font-size: 0.8rem;"></i>
                                </div>
                                <div>
                                    <div class="fw-semibold small" style="color: #0A2540;">Alerte : retard de paiement</div>
                                    <div class="text-secondary" style="font-size: 0.72rem;">Il y a 1 jour</div>
                                </div>
                            </div>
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