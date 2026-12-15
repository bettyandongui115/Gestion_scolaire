<?php
// parent_annonces.php - Annonces pour les parents
session_start();

// Vérifier si l'utilisateur est connecté
if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// ===== VÉRIFICATION PARENT =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$user_id = (int) ($_SESSION['parent_id'] ?? $_SESSION['user_id']);

if($user_id <= 0 || ($type_utilisateur !== 'parent' && ($_SESSION['role_nom'] ?? '') !== 'PARENT')) {
    header('Location: acces_refuse.php');
    exit;
}

// Récupérer les informations du parent
$stmt = $pdo->prepare("
    SELECT pt.*
    FROM parents_tuteurs pt
    WHERE pt.id_parent = ?
");
$stmt->execute([$user_id]);
$parent = $stmt->fetch();

if(!$parent) {
    header('Location: logout.php');
    exit;
}

// ===== RÉCUPÉRER LES ANNONCES =====
$stmt = $pdo->query("
    SELECT a.*,
           COALESCE(CONCAT(u.prenom, ' ', u.nom), 'Administration') AS auteur,
           'NORMALE' AS importance,
           'TOUS' AS destinataire
    FROM annonces a
    LEFT JOIN utilisateurs u ON a.publie_par = u.id_utilisateur
    WHERE a.id_classe IS NULL
    ORDER BY a.date_publication DESC
");
$annonces = $stmt->fetchAll();

// ===== RÉCUPÉRER LES ENFANTS DU PARENT (pour la sidebar) =====
$stmt = $pdo->prepare("
    SELECT e.*, c.libelle as classe
    FROM eleves e
    JOIN eleves_parents ep ON e.id_eleve = ep.id_eleve
    LEFT JOIN classes c ON e.id_classe = c.id_classe
    WHERE ep.id_parent = ? AND e.statut = 'ACTIF'
    ORDER BY e.nom, e.prenom
");
$stmt->execute([$user_id]);
$enfants = $stmt->fetchAll();

// Messages non lus
$stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE id_destinataire = ? AND lu = 0 AND type_destinataire = 'parent_tuteur'");
$stmt->execute([$user_id]);
$non_lus = $stmt->fetch()['total'] ?? 0;

// Année scolaire active
$stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1");
$annee_active = $stmt->fetch();
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Annonces - Centre Scolaire Henri Asnath</title>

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
            <div class="p-3">
                <p class="text-uppercase fw-bold mb-2 px-2 mt-2"
                   style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                    Menu principal
                </p>
                <a href="parent_dashboard.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
                </a>

                <p class="text-uppercase fw-bold mb-2 px-2 mt-4"
                   style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                    Mes enfants
                </p>
                <?php foreach($enfants as $enfant): ?>
                <a href="parent_suivi_enfant.php?id_eleve=<?= (int)$enfant['id_eleve'] ?>"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-user-graduate" style="width: 20px; text-align: center;"></i>
                    <?= htmlspecialchars($enfant['prenom']) ?>
                </a>
                <?php endforeach; ?>

                <a href="parent_bulletins.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-file-alt" style="width: 20px; text-align: center;"></i> Bulletins
                </a>

                <p class="text-uppercase fw-bold mb-2 px-2 mt-4"
                   style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                    Communication
                </p>
                <a href="parent_messagerie.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-envelope" style="width: 20px; text-align: center;"></i>
                    <span class="flex-grow-1">Messagerie Direction</span>
                    <?php if($non_lus > 0): ?>
                        <span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;">
                            <?= (int)$non_lus ?>
                        </span>
                    <?php endif; ?>
                </a>

                <a href="parent_annonces.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                    <i class="fas fa-bullhorn" style="width: 20px; text-align: center;"></i> Annonces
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
                    <?= strtoupper(substr($parent['prenom'] ?? 'A', 0, 1) . substr($parent['nom'] ?? 'U', 0, 1)) ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= htmlspecialchars(($parent['prenom'] ?? '') . ' ' . ($parent['nom'] ?? 'Parent')) ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        Parent
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <p class="text-uppercase fw-bold mb-2 px-2 mt-2"
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                Menu principal
            </p>

            <a href="parent_dashboard.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
            </a>

            <p class="text-uppercase fw-bold mb-2 px-2 mt-4"
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                Mes enfants
            </p>

            <?php foreach($enfants as $enfant): ?>
            <a href="parent_suivi_enfant.php?id_eleve=<?= (int)$enfant['id_eleve'] ?>"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-user-graduate" style="width: 20px; text-align: center;"></i>
                <?= htmlspecialchars($enfant['prenom']) ?>
            </a>
            <?php endforeach; ?>

            <a href="parent_bulletins.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-file-alt" style="width: 20px; text-align: center;"></i> Bulletins
            </a>

            <p class="text-uppercase fw-bold mb-2 px-2 mt-4"
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                Communication
            </p>

            <a href="parent_messagerie.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-envelope" style="width: 20px; text-align: center;"></i>
                <span class="flex-grow-1">Messagerie Direction</span>
                <?php if($non_lus > 0): ?>
                    <span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;">
                        <?= (int)$non_lus ?>
                    </span>
                <?php endif; ?>
            </a>

            <a href="parent_annonces.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                <i class="fas fa-bullhorn" style="width: 20px; text-align: center;"></i> Annonces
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
                            <i class="fas fa-bullhorn me-2" style="color: #D4AF37;"></i>
                            Annonces
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-info-circle me-1" style="color: #D4AF37;"></i>
                            Informations et communications de l'établissement
                            <?php if($annee_active): ?>
                            <span class="badge rounded-pill ms-2 fw-semibold"
                                  style="background: rgba(10, 37, 64, 0.08); color: #0A2540;">
                                <span class="d-inline-block rounded-circle me-1" style="width:6px; height:6px; background:#10B981;"></span>
                                <?= htmlspecialchars($annee_active['libelle']) ?>
                            </span>
                            <?php endif; ?>
                        </p>
                    </div>
                </div>

                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <a href="parent_dashboard.php"
                       class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: 1px solid rgba(10, 37, 64, 0.15); padding: 8px 18px;">
                        <i class="fas fa-arrow-left me-1"></i> Tableau de bord
                    </a>
                    <a href="logout.php"
                       class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(220, 38, 38, 0.08); color: #DC2626; border: 1px solid rgba(220, 38, 38, 0.15); padding: 8px 18px;">
                        <i class="fas fa-sign-out-alt me-1"></i> Déconnexion
                    </a>
                </div>
            </div>

            <!-- ===== COMPTEUR ===== -->
            <div class="mb-4">
                <span class="badge rounded-pill fw-semibold d-inline-flex align-items-center gap-2"
                      style="background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 0.85rem; padding: 10px 20px;">
                    <i class="fas fa-bullhorn"></i>
                    <?= count($annonces) ?> annonce(s) publiée(s)
                </span>
            </div>

            <!-- ===== LISTE DES ANNONCES ===== -->
            <?php if(count($annonces) > 0): ?>
                <?php foreach($annonces as $annonce): 
                    // Couleur du badge selon l'importance
                    $importance = $annonce['importance'] ?? 'NORMALE';
                    if ($importance === 'HAUTE') {
                        $badgeColors = ['#FEE2E2', '#991B1B'];
                        $badgeIcon = 'fa-exclamation-triangle';
                    } elseif ($importance === 'MOYENNE') {
                        $badgeColors = ['#DBEAFE', '#1E40AF'];
                        $badgeIcon = 'fa-info-circle';
                    } else {
                        $badgeColors = ['#DCFCE7', '#166534'];
                        $badgeIcon = 'fa-check-circle';
                    }

                    // Date relative
                    $jours = (time() - strtotime($annonce['date_publication'])) / 86400;
                    if($jours < 1) $dateRelative = "Publié aujourd'hui";
                    elseif($jours < 7) $dateRelative = "Publié il y a " . floor($jours) . " jour(s)";
                    else $dateRelative = "Publié le " . date('d/m/Y', strtotime($annonce['date_publication']));
                ?>
                <div class="card border-0 rounded-4 shadow-sm mb-3">
                    <div class="card-body p-4">
                        <!-- En-tête : Titre + badge importance -->
                        <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
                            <h5 class="fw-bold mb-0" style="color: #0A2540; font-family: 'Playfair Display', serif; font-size: 1.15rem;">
                                <?= htmlspecialchars($annonce['titre']) ?>
                            </h5>
                            <span class="badge rounded-pill fw-semibold"
                                  style="background: <?= $badgeColors[0] ?>; color: <?= $badgeColors[1] ?>; font-size: 0.7rem; padding: 6px 14px;">
                                <i class="fas <?= $badgeIcon ?> me-1"></i>
                                <?= htmlspecialchars($importance) ?>
                            </span>
                        </div>

                        <!-- Méta : date, heure, auteur -->
                        <div class="d-flex flex-wrap gap-3 mb-3 pb-3 border-bottom" style="border-color: #F1F5F9 !important;">
                            <div class="text-secondary small">
                                <i class="fas fa-calendar me-1" style="color: #D4AF37;"></i>
                                <?= date('d/m/Y', strtotime($annonce['date_publication'])) ?>
                            </div>
                            <div class="text-secondary small">
                                <i class="fas fa-clock me-1" style="color: #D4AF37;"></i>
                                <?= date('H:i', strtotime($annonce['date_publication'])) ?>
                            </div>
                            <div class="text-secondary small">
                                <i class="fas fa-user me-1" style="color: #D4AF37;"></i>
                                <?= htmlspecialchars($annonce['auteur'] ?? 'Administration') ?>
                            </div>
                        </div>

                        <!-- Contenu -->
                        <div class="mb-3" style="color: #334155; line-height: 1.7;">
                            <?= nl2br(htmlspecialchars($annonce['contenu'])) ?>
                        </div>

                        <!-- Pied : destinataire + date relative -->
                        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 pt-3 border-top" style="border-color: #F1F5F9 !important;">
                            <span class="badge rounded-pill fw-semibold"
                                  style="background: #F1F5F9; color: #475569; font-size: 0.7rem; padding: 5px 12px;">
                                <i class="fas fa-users me-1"></i>
                                <?= htmlspecialchars($annonce['destinataire']) ?>
                            </span>
                            <span class="text-secondary" style="font-size: 0.8rem;">
                                <i class="far fa-clock me-1"></i>
                                <?= htmlspecialchars($dateRelative) ?>
                            </span>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            <?php else: ?>
                <div class="card border-0 rounded-4 shadow-sm mb-4">
                    <div class="card-body p-5 text-center">
                        <i class="fas fa-bullhorn" style="font-size: 3.5rem; color: #CBD5E1;"></i>
                        <h5 class="mt-3 fw-bold" style="color: #0A2540; font-family: 'Playfair Display', serif;">
                            Aucune annonce disponible
                        </h5>
                        <p class="text-secondary small mb-0">
                            Il n'y a actuellement aucune annonce à afficher pour les parents.
                        </p>
                    </div>
                </div>
            <?php endif; ?>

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