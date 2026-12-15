<?php
// admin_messagerie_promoteur.php - Messagerie globale pour le promoteur (lecture seule)
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// =========================================================
// CONFIGURATION UTILISATEUR
// =========================================================
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$user_id = (int)$_SESSION['user_id'];
$role_nom = $_SESSION['role_nom'] ?? '';

// Vérifier que l'utilisateur est le promoteur
if ($role_nom !== 'PROMOTEUR') {
    header('Location: acces_refuse.php');
    exit;
}

// Récupérer les infos du promoteur
if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("SELECT u.*, r.nom_role
                           FROM utilisateurs u
                           LEFT JOIN roles r ON u.id_role = r.id_role
                           WHERE u.id_utilisateur = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user || (int)$user['actif'] !== 1) {
        header('Location: logout.php');
        exit;
    }
} elseif ($type_utilisateur === 'personnel') {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user || (int)$user['actif'] !== 1) {
        header('Location: logout.php');
        exit;
    }
}

// =========================================================
// FILTRES
// =========================================================
$filtre_type = $_GET['filtre_type'] ?? 'tous';
$filtre_date_debut = $_GET['filtre_date_debut'] ?? date('Y-m-01');
$filtre_date_fin = $_GET['filtre_date_fin'] ?? date('Y-m-t');
$filtre_recherche = $_GET['filtre_recherche'] ?? '';

// Construction de la requête de base
$where_conditions = ["1=1"];
$params = [];

if ($filtre_type !== 'tous') {
    $where_conditions[] = "(type_expediteur = ? OR type_destinataire = ?)";
    $params[] = $filtre_type;
    $params[] = $filtre_type;
}

if ($filtre_date_debut && $filtre_date_fin) {
    $where_conditions[] = "DATE(date_envoi) BETWEEN ? AND ?";
    $params[] = $filtre_date_debut;
    $params[] = $filtre_date_fin;
}

if ($filtre_recherche) {
    $where_conditions[] = "(contenu LIKE ? OR expediteur LIKE ?)";
    $params[] = "%$filtre_recherche%";
    $params[] = "%$filtre_recherche%";
}

$where_clause = implode(' AND ', $where_conditions);

// =========================================================
// RÉCUPÉRATION DES MESSAGES
// =========================================================
$messages_par_page = 20;
$page = (int)($_GET['page'] ?? 1);
$offset = ($page - 1) * $messages_par_page;

// Compter le total de messages
$stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE $where_clause");
$stmt->execute($params);
$total_messages = $stmt->fetch()['total'];
$total_pages = ceil($total_messages / $messages_par_page);

// Récupérer les messages
$stmt = $pdo->prepare("
    SELECT m.*,
           CASE 
               WHEN m.type_expediteur = 'enseignant' THEN (SELECT CONCAT(e.prenom, ' ', e.nom) FROM enseignants e WHERE e.id_enseignant = m.id_parent)
               WHEN m.type_expediteur = 'personnel' THEN (SELECT CONCAT(p.prenom, ' ', p.nom) FROM personnel_administratif p WHERE p.id_personnel = m.id_parent)
               WHEN m.type_expediteur = 'parent_tuteur' THEN (SELECT CONCAT(pt.prenom, ' ', pt.nom) FROM parents_tuteurs pt WHERE pt.id_parent = m.id_parent)
               WHEN m.type_expediteur = 'utilisateur' THEN (SELECT CONCAT(u.prenom, ' ', u.nom) FROM utilisateurs u WHERE u.id_utilisateur = m.id_parent)
               ELSE m.expediteur
           END as expediteur_nom,
           CASE 
               WHEN m.type_destinataire = 'enseignant' THEN (SELECT CONCAT(e.prenom, ' ', e.nom) FROM enseignants e WHERE e.id_enseignant = m.id_destinataire)
               WHEN m.type_destinataire = 'personnel' THEN (SELECT CONCAT(p.prenom, ' ', p.nom) FROM personnel_administratif p WHERE p.id_personnel = m.id_destinataire)
               WHEN m.type_destinataire = 'parent_tuteur' THEN (SELECT CONCAT(pt.prenom, ' ', pt.nom) FROM parents_tuteurs pt WHERE pt.id_parent = m.id_destinataire)
               WHEN m.type_destinataire = 'utilisateur' THEN (SELECT CONCAT(u.prenom, ' ', u.nom) FROM utilisateurs u WHERE u.id_utilisateur = m.id_destinataire)
               ELSE 'Destinataire inconnu'
           END as destinataire_nom
    FROM messages m
    WHERE $where_clause
    ORDER BY m.date_envoi DESC
    LIMIT ? OFFSET ?
");
$params[] = $messages_par_page;
$params[] = $offset;
$stmt->execute($params);
$messages = $stmt->fetchAll(PDO::FETCH_ASSOC);

// =========================================================
// STATISTIQUES (pour la page)
// =========================================================
$stats = [];
$stmt = $pdo->query("SELECT COUNT(*) as total FROM messages");
$stats['total'] = $stmt->fetch()['total'];

$stmt = $pdo->query("SELECT COUNT(*) as total FROM messages WHERE DATE(date_envoi) = CURDATE()");
$stats['aujourdhui'] = $stmt->fetch()['total'];

$stmt = $pdo->query("SELECT COUNT(*) as total FROM messages WHERE DATE(date_envoi) >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)");
$stats['semaine'] = $stmt->fetch()['total'];

$stmt = $pdo->query("SELECT type_expediteur, COUNT(*) as count FROM messages GROUP BY type_expediteur");
$stats['par_type'] = $stmt->fetchAll(PDO::FETCH_ASSOC);

// =========================================================
// FONCTIONS UTILITAIRES
// =========================================================
function getExpediteurIcon($type) {
    switch ($type) {
        case 'enseignant': return 'fa-chalkboard-teacher';
        case 'personnel': return 'fa-user-tie';
        case 'parent_tuteur': return 'fa-user';
        case 'utilisateur': return 'fa-user';
        default: return 'fa-user';
    }
}

function getExpediteurColor($type) {
    switch ($type) {
        case 'enseignant': return '#2196F3';
        case 'personnel': return '#FF9800';
        case 'parent_tuteur': return '#4CAF50';
        case 'utilisateur': return '#9C27B0';
        default: return '#607D8B';
    }
}

function getTypeLibelle($type) {
    switch ($type) {
        case 'enseignant': return 'Enseignant';
        case 'personnel': return 'Personnel';
        case 'parent_tuteur': return 'Parent';
        case 'utilisateur': return 'Utilisateur';
        default: return ucfirst($type);
    }
}

// ===== LIEN TABLEAU DE BORD SELON LE RÔLE =====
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
$lien_dashboard = lienTableauDeBord($role_nom);

// ===== VARIABLES POUR LA SIDEBAR PARTAGÉE =====
$current_page = basename($_SERVER['PHP_SELF']);

$total_actualites = 0;
try {
    $total_actualites = (int)$pdo->query("SELECT COUNT(*) FROM actualites WHERE publie = 1")->fetchColumn();
} catch (PDOException $e) { $total_actualites = 0; }

$non_lus = 0;
try {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE id_destinataire = ? AND lu = 0");
    $stmt->execute([$user_id]);
    $non_lus = (int)$stmt->fetchColumn();
} catch (PDOException $e) { $non_lus = 0; }

// ✅ Tableau SÉPARÉ pour la sidebar — ne remplace PAS $stats de la page
$sidebar_stats = [
    'eleves'       => 0,
    'classes'      => 0,
    'personnel'    => 0,
    'enseignants'  => 0,
    'utilisateurs' => 0,
];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Messagerie Globale - Centre Scolaire Henri Asnath</title>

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
            // ✅ SAUVEGARDER / BASCULER / RESTAURER pour éviter le conflit de $stats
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
                        <?= htmlspecialchars($role_nom ?: 'Utilisateur') ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <?php
            // ✅ SAUVEGARDER / BASCULER / RESTAURER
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
                            <i class="fas fa-globe me-2" style="color: #D4AF37;"></i>
                            Messagerie Globale
                        </h4>
                        <p class="text-secondary small mb-0">
                            Surveillance de tous les messages échangés sur la plateforme
                        </p>
                    </div>
                </div>

                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <span class="badge rounded-pill fw-semibold d-flex align-items-center gap-1"
                          style="background: #FEF3C7; color: #92400E; padding: 8px 16px; font-size: 0.78rem;">
                        <i class="fas fa-eye"></i> Lecture seule
                    </span>
                    <a href="<?= htmlspecialchars($lien_dashboard) ?>"
                       class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: 1px solid rgba(10, 37, 64, 0.15); padding: 8px 18px;">
                        <i class="fas fa-home me-1"></i> Tableau de bord
                    </a>
                </div>
            </div>

            <!-- ===== STATISTIQUES ===== -->
            <div class="row g-3 mb-4">
                <div class="col-md-4">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Total messages
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 1.1rem;">
                                <i class="fas fa-envelope"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;">
                            <?= number_format($stats['total'] ?? 0) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Tous les échanges</div>
                    </div>
                </div>

                <div class="col-md-4">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Aujourd'hui
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.1rem;">
                                <i class="fas fa-calendar-day"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #059669; letter-spacing: -0.5px;">
                            <?= number_format($stats['aujourdhui'] ?? 0) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Messages du jour</div>
                    </div>
                </div>

                <div class="col-md-4">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Cette semaine
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 1.1rem;">
                                <i class="fas fa-calendar-week"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #B8941F; letter-spacing: -0.5px;">
                            <?= number_format($stats['semaine'] ?? 0) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">7 derniers jours</div>
                    </div>
                </div>
            </div>

            <!-- ===== FILTRES ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <form method="GET" class="row g-3 align-items-end">
                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                <i class="fas fa-filter me-1" style="color: #D4AF37;"></i>Type de message
                            </label>
                            <select name="filtre_type" class="form-select rounded-3"
                                    style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                                <option value="tous" <?= $filtre_type === 'tous' ? 'selected' : '' ?>>Tous les types</option>
                                <option value="enseignant" <?= $filtre_type === 'enseignant' ? 'selected' : '' ?>>Enseignants</option>
                                <option value="personnel" <?= $filtre_type === 'personnel' ? 'selected' : '' ?>>Personnel</option>
                                <option value="parent_tuteur" <?= $filtre_type === 'parent_tuteur' ? 'selected' : '' ?>>Parents</option>
                                <option value="utilisateur" <?= $filtre_type === 'utilisateur' ? 'selected' : '' ?>>Utilisateurs</option>
                            </select>
                        </div>

                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                <i class="fas fa-calendar me-1" style="color: #D4AF37;"></i>Date début
                            </label>
                            <input type="date" name="filtre_date_debut" value="<?= htmlspecialchars($filtre_date_debut) ?>"
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                        </div>

                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                <i class="fas fa-calendar me-1" style="color: #D4AF37;"></i>Date fin
                            </label>
                            <input type="date" name="filtre_date_fin" value="<?= htmlspecialchars($filtre_date_fin) ?>"
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                        </div>

                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                <i class="fas fa-search me-1" style="color: #D4AF37;"></i>Recherche
                            </label>
                            <input type="text" name="filtre_recherche" placeholder="Contenu, expéditeur..."
                                   value="<?= htmlspecialchars($filtre_recherche) ?>"
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                        </div>

                        <div class="col-12">
                            <button type="submit" class="btn rounded-pill fw-semibold text-white px-4"
                                    style="background: #0A2540; border: none; padding: 10px 24px;">
                                <i class="fas fa-filter me-1" style="color: #D4AF37;"></i> Filtrer
                            </button>
                            <a href="admin_messagerie_promoteur.php"
                               class="btn rounded-pill fw-semibold px-4 ms-2"
                               style="background: #F1F5F9; color: #64748B; border: none; padding: 10px 24px;">
                                <i class="fas fa-times me-1"></i> Réinitialiser
                            </a>
                        </div>
                    </form>
                </div>
            </div>

            <!-- ===== LISTE DES MESSAGES ===== -->
            <div class="card border-0 rounded-4 shadow-sm overflow-hidden">

                <?php if(count($messages) > 0): ?>
                    <?php foreach($messages as $message):
                        $couleur_exp = getExpediteurColor($message['type_expediteur']);
                        $couleur_dest = getExpediteurColor($message['type_destinataire'] ?? 'utilisateur');
                    ?>
                        <div class="p-4 border-bottom" style="border-color: #F1F5F9 !important;">
                            <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
                                <div class="d-flex align-items-center gap-3">
                                    <div class="d-flex align-items-center justify-content-center rounded-circle flex-shrink-0 text-white"
                                         style="width: 42px; height: 42px; background: <?= $couleur_exp ?>; font-size: 1rem;">
                                        <i class="fas <?= getExpediteurIcon($message['type_expediteur']) ?>"></i>
                                    </div>
                                    <div>
                                        <div class="fw-semibold" style="color: #0A2540; font-size: 0.92rem;">
                                            <?= htmlspecialchars($message['expediteur_nom'] ?? $message['expediteur']) ?>
                                        </div>
                                        <span class="badge rounded-pill fw-semibold mt-1"
                                              style="background: <?= $couleur_exp ?>20; color: <?= $couleur_exp ?>; font-size: 0.68rem; padding: 3px 10px;">
                                            <?= getTypeLibelle($message['type_expediteur']) ?>
                                        </span>
                                    </div>
                                </div>
                                <div class="text-secondary small">
                                    <i class="far fa-clock me-1"></i>
                                    <?= date('d/m/Y H:i', strtotime($message['date_envoi'])) ?>
                                </div>
                            </div>

                            <div class="rounded-3 p-3 mb-3"
                                 style="background: #F8FAFC; border: 1px solid #F1F5F9; color: #334155; font-size: 0.9rem; line-height: 1.6; white-space: pre-wrap;">
                                <?= htmlspecialchars($message['contenu']) ?>
                            </div>

                            <div class="d-flex flex-wrap gap-3 small text-secondary">
                                <span class="d-flex align-items-center gap-1">
                                    <i class="fas fa-arrow-right" style="color: #D4AF37;"></i>
                                    <span>Destinataire :</span>
                                    <strong style="color: #0A2540;">
                                        <?= htmlspecialchars($message['destinataire_nom'] ?? 'Inconnu') ?>
                                    </strong>
                                    <span class="badge rounded-pill fw-semibold ms-1"
                                          style="background: <?= $couleur_dest ?>20; color: <?= $couleur_dest ?>; font-size: 0.65rem; padding: 3px 10px;">
                                        <?= getTypeLibelle($message['type_destinataire']) ?>
                                    </span>
                                </span>

                                <span class="d-flex align-items-center gap-1">
                                    <i class="fas fa-eye" style="color: <?= $message['lu'] ? '#059669' : '#D97706' ?>;"></i>
                                    <?= $message['lu'] ? 'Lu' : 'Non lu' ?>
                                </span>

                                <?php if(!empty($message['sujet'])): ?>
                                    <span class="d-flex align-items-center gap-1">
                                        <i class="fas fa-tag" style="color: #D4AF37;"></i>
                                        <?= htmlspecialchars($message['sujet']) ?>
                                    </span>
                                <?php endif; ?>

                                <?php if(!empty($message['fichier_chemin'])): ?>
                                    <span class="d-flex align-items-center gap-1">
                                        <i class="fas fa-paperclip" style="color: #D4AF37;"></i>
                                        Pièce jointe
                                    </span>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>

                    <!-- ===== PAGINATION ===== -->
                    <?php if($total_pages > 1):
                        $build_url = function($p) use ($filtre_type, $filtre_date_debut, $filtre_date_fin, $filtre_recherche) {
                            return '?' . http_build_query([
                                'page' => $p,
                                'filtre_type' => $filtre_type,
                                'filtre_date_debut' => $filtre_date_debut,
                                'filtre_date_fin' => $filtre_date_fin,
                                'filtre_recherche' => $filtre_recherche,
                            ]);
                        };
                    ?>
                        <div class="d-flex justify-content-center py-4 flex-wrap gap-1">
                            <?php if($page > 1): ?>
                                <a href="<?= $build_url($page - 1) ?>"
                                   class="btn btn-sm rounded-3 fw-semibold"
                                   style="background: white; border: 1px solid #E2E8F0; color: #0A2540; padding: 6px 12px;">
                                    <i class="fas fa-chevron-left"></i>
                                </a>
                            <?php endif; ?>

                            <?php
                            $start = max(1, $page - 2);
                            $end = min($total_pages, $page + 2);
                            if ($start > 1) {
                                echo '<a href="' . $build_url(1) . '" class="btn btn-sm rounded-3 fw-semibold" style="background: white; border: 1px solid #E2E8F0; color: #0A2540; padding: 6px 14px;">1</a>';
                                if ($start > 2) echo '<span class="px-2 align-self-center text-secondary">...</span>';
                            }
                            for($i = $start; $i <= $end; $i++):
                                if($i == $page):
                            ?>
                                <span class="btn btn-sm rounded-3 fw-bold text-white"
                                      style="background: #0A2540; border: 1px solid #0A2540; padding: 6px 14px;">
                                    <?= $i ?>
                                </span>
                            <?php else: ?>
                                <a href="<?= $build_url($i) ?>"
                                   class="btn btn-sm rounded-3 fw-semibold"
                                   style="background: white; border: 1px solid #E2E8F0; color: #0A2540; padding: 6px 14px;">
                                    <?= $i ?>
                                </a>
                            <?php
                                endif;
                            endfor;
                            if ($end < $total_pages) {
                                if ($end < $total_pages - 1) echo '<span class="px-2 align-self-center text-secondary">...</span>';
                                echo '<a href="' . $build_url($total_pages) . '" class="btn btn-sm rounded-3 fw-semibold" style="background: white; border: 1px solid #E2E8F0; color: #0A2540; padding: 6px 14px;">' . $total_pages . '</a>';
                            }
                            ?>

                            <?php if($page < $total_pages): ?>
                                <a href="<?= $build_url($page + 1) ?>"
                                   class="btn btn-sm rounded-3 fw-semibold"
                                   style="background: white; border: 1px solid #E2E8F0; color: #0A2540; padding: 6px 12px;">
                                    <i class="fas fa-chevron-right"></i>
                                </a>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                <?php else: ?>
                    <div class="text-center py-5" style="color: #94A3B8;">
                        <i class="fas fa-inbox d-block mb-3" style="font-size: 3rem; color: #CBD5E1;"></i>
                        <h5 class="fw-bold" style="color: #0A2540;">Aucun message trouvé</h5>
                        <p class="small mb-0">Aucun message ne correspond à vos critères de recherche.</p>
                    </div>
                <?php endif; ?>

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