<?php
// parent_messagerie.php - Messagerie Parent (Réception uniquement)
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

$stmt = $pdo->prepare("SELECT * FROM parents_tuteurs WHERE id_parent = ?");
$stmt->execute([$user_id]);
$parent = $stmt->fetch();

if(!$parent) {
    header('Location: logout.php');
    exit;
}

// ===== RÔLES DE LA DIRECTION =====
$roles_direction = ['PROMOTEUR', 'DG', 'DGA', 'DAF', 'DIRECTEUR_ETUDES'];
$roles_direction_list = "'" . implode("','", $roles_direction) . "'";

// ===== TRAITEMENT DU FORMULAIRE =====
$message = '';
$erreur = '';

if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action'])) {
    // === MARQUER COMME LU ===
    if($_POST['action'] == 'marquer_lu') {
        $id_message = (int)$_POST['id_message'];
        
        try {
            $stmt = $pdo->prepare("
                UPDATE messages 
                SET lu = 1 
                WHERE id_message = ? 
                AND id_destinataire = ?
                AND type_destinataire = 'parent_tuteur'
            ");
            $stmt->execute([$id_message, $user_id]);
            
            $message = 'Message marqué comme lu.';
        } catch(PDOException $e) {
            $erreur = 'Erreur : ' . $e->getMessage();
        }
    }
    
    // === ARCHIVER UN MESSAGE ===
    if($_POST['action'] == 'archiver') {
        $id_message = (int)$_POST['id_message'];
        
        try {
            $stmt = $pdo->prepare("
                SELECT id_message FROM messages 
                WHERE id_message = ? 
                AND id_destinataire = ?
                AND type_destinataire = 'parent_tuteur'
            ");
            $stmt->execute([$id_message, $user_id]);
            
            if($stmt->fetch()) {
                $stmt = $pdo->prepare("
                    UPDATE messages 
                    SET archive = 1 
                    WHERE id_message = ?
                ");
                $stmt->execute([$id_message]);
                $message = 'Message archivé.';
            } else {
                $erreur = 'Vous n\'êtes pas autorisé à archiver ce message.';
            }
        } catch(PDOException $e) {
            $erreur = 'Erreur : ' . $e->getMessage();
        }
    }
    
    // === RESTAURER UN MESSAGE ===
    if($_POST['action'] == 'restaurer') {
        $id_message = (int)$_POST['id_message'];
        
        try {
            $stmt = $pdo->prepare("
                SELECT id_message FROM messages 
                WHERE id_message = ? 
                AND id_destinataire = ?
                AND type_destinataire = 'parent_tuteur'
            ");
            $stmt->execute([$id_message, $user_id]);
            
            if($stmt->fetch()) {
                $stmt = $pdo->prepare("
                    UPDATE messages 
                    SET archive = 0 
                    WHERE id_message = ?
                ");
                $stmt->execute([$id_message]);
                $message = 'Message restauré.';
            } else {
                $erreur = 'Vous n\'êtes pas autorisé à restaurer ce message.';
            }
        } catch(PDOException $e) {
            $erreur = 'Erreur : ' . $e->getMessage();
        }
    }
    
    // === SUPPRIMER DÉFINITIVEMENT UN MESSAGE ===
    if($_POST['action'] == 'supprimer_definitivement') {
        $id_message = (int)$_POST['id_message'];
        
        try {
            $stmt = $pdo->prepare("
                SELECT id_message, fichier_chemin FROM messages 
                WHERE id_message = ? 
                AND id_destinataire = ?
                AND type_destinataire = 'parent_tuteur'
            ");
            $stmt->execute([$id_message, $user_id]);
            $msg = $stmt->fetch();
            
            if($msg) {
                if(!empty($msg['fichier_chemin']) && file_exists($msg['fichier_chemin'])) {
                    @unlink($msg['fichier_chemin']);
                }
                
                $stmt = $pdo->prepare("DELETE FROM messages WHERE id_message = ?");
                $stmt->execute([$id_message]);
                $message = 'Message supprimé définitivement.';
            } else {
                $erreur = 'Vous n\'êtes pas autorisé à supprimer ce message.';
            }
        } catch(PDOException $e) {
            $erreur = 'Erreur : ' . $e->getMessage();
        }
    }
}

// ===== RÉCUPÉRER LES MESSAGES =====

$vue = $_GET['vue'] ?? 'recus';

// Messages reçus par le parent (la Direction envoie au parent)
if($vue == 'recus') {
    $stmt = $pdo->prepare("
        SELECT m.*, u.nom, u.prenom, r.nom_role
        FROM messages m
        JOIN utilisateurs u ON m.id_parent = u.id_utilisateur
        JOIN roles r ON u.id_role = r.id_role
        WHERE m.id_destinataire = ? 
        AND m.type_destinataire = 'parent_tuteur'
        AND m.type_expediteur = 'utilisateur'
        AND r.nom_role IN ($roles_direction_list)
        AND (m.archive IS NULL OR m.archive = 0)
        ORDER BY m.date_envoi DESC
    ");
    $stmt->execute([$user_id]);
    $messages_recus = $stmt->fetchAll();
} else {
    $messages_recus = [];
}

// Messages archivés
if($vue == 'archives') {
    $stmt = $pdo->prepare("
        SELECT m.*, u.nom, u.prenom, r.nom_role
        FROM messages m
        JOIN utilisateurs u ON m.id_parent = u.id_utilisateur
        JOIN roles r ON u.id_role = r.id_role
        WHERE m.id_destinataire = ? 
        AND m.type_destinataire = 'parent_tuteur'
        AND m.type_expediteur = 'utilisateur'
        AND r.nom_role IN ($roles_direction_list)
        AND m.archive = 1
        ORDER BY m.date_envoi DESC
    ");
    $stmt->execute([$user_id]);
    $messages_archives = $stmt->fetchAll();
} else {
    $messages_archives = [];
}

// ===== STATISTIQUES =====
$stmt = $pdo->prepare("
    SELECT COUNT(*) as total 
    FROM messages 
    WHERE id_destinataire = ? 
    AND type_destinataire = 'parent_tuteur'
    AND lu = 0
    AND (archive IS NULL OR archive = 0)
");
$stmt->execute([$user_id]);
$non_lus = $stmt->fetch()['total'] ?? 0;

$stmt = $pdo->prepare("
    SELECT COUNT(*) as total 
    FROM messages 
    WHERE id_destinataire = ?
    AND type_destinataire = 'parent_tuteur'
    AND archive = 1
");
$stmt->execute([$user_id]);
$total_archives = $stmt->fetch()['total'] ?? 0;

// ===== RÉCUPÉRER LES ENFANTS DU PARENT =====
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

// Année scolaire active
$stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1");
$annee_active = $stmt->fetch();
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Messagerie Direction - Centre Scolaire Henri Asnath</title>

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
                   style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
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
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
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
               style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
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
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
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
                            <i class="fas fa-envelope me-2" style="color: #D4AF37;"></i>
                            Messagerie Direction
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-user me-1" style="color: #D4AF37;"></i>
                            <?= htmlspecialchars($parent['prenom'] . ' ' . $parent['nom']) ?>
                            <?php if($non_lus > 0): ?>
                                <span class="badge rounded-pill ms-2 fw-semibold"
                                      style="background: #FEE2E2; color: #991B1B; font-size: 0.7rem; padding: 4px 10px;">
                                    <i class="fas fa-envelope me-1"></i><?= (int)$non_lus ?> non lu(s)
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

            <!-- ===== ALERTES ===== -->
            <?php if($message): ?>
            <div class="alert border-0 rounded-4 d-flex align-items-center mb-3"
                 style="background: #DCFCE7; color: #166534; border-left: 4px solid #10B981 !important;">
                <i class="fas fa-check-circle me-2"></i>
                <span class="small fw-medium flex-grow-1"><?= htmlspecialchars($message) ?></span>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
            <?php endif; ?>

            <?php if($erreur): ?>
            <div class="alert border-0 rounded-4 d-flex align-items-center mb-3"
                 style="background: #FEE2E2; color: #991B1B; border-left: 4px solid #DC2626 !important;">
                <i class="fas fa-exclamation-circle me-2"></i>
                <span class="small fw-medium flex-grow-1"><?= htmlspecialchars($erreur) ?></span>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
            <?php endif; ?>

            <!-- ===== INFO : LECTURE UNIQUEMENT ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4"
                 style="background: #FEF3C7; border-left: 4px solid #F59E0B !important;">
                <div class="card-body p-4 d-flex align-items-start gap-3">
                    <i class="fas fa-info-circle" style="font-size: 1.5rem; color: #92400E;"></i>
                    <div>
                        <h6 class="fw-bold mb-1" style="color: #92400E;">Messagerie en lecture seule</h6>
                        <p class="mb-0 small" style="color: #92400E;">
                            En tant que parent, vous recevez les communications de la Direction (Promoteur, DG, DGA, DAF, Directeur des Études).
                            Vous ne pouvez pas envoyer de messages depuis cet espace. Pour toute demande, veuillez contacter le secrétariat.
                        </p>
                    </div>
                </div>
            </div>

            <!-- ===== ONGLETS ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-2">
                    <ul class="nav nav-pills nav-fill gap-2" role="tablist">
                        <li class="nav-item" role="presentation">
                            <a class="nav-link rounded-3 fw-semibold <?= $vue == 'recus' ? 'active' : '' ?>"
                               href="?vue=recus"
                               style="<?= $vue == 'recus' ? 'background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white;' : 'color: #64748B;' ?>">
                                <i class="fas fa-inbox me-1"></i> Reçus
                                <span class="badge rounded-pill ms-1"
                                      style="<?= $vue == 'recus' ? 'background: rgba(255,255,255,0.25); color: white;' : 'background: #F1F5F9; color: #475569;' ?>">
                                    <?= count($messages_recus) ?>
                                </span>
                            </a>
                        </li>
                        <li class="nav-item" role="presentation">
                            <a class="nav-link rounded-3 fw-semibold <?= $vue == 'archives' ? 'active' : '' ?>"
                               href="?vue=archives"
                               style="<?= $vue == 'archives' ? 'background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white;' : 'color: #64748B;' ?>">
                                <i class="fas fa-archive me-1"></i> Archives
                                <span class="badge rounded-pill ms-1"
                                      style="<?= $vue == 'archives' ? 'background: rgba(255,255,255,0.25); color: white;' : 'background: #F1F5F9; color: #475569;' ?>">
                                    <?= count($messages_archives) ?>
                                </span>
                            </a>
                        </li>
                    </ul>
                </div>
            </div>

            <!-- ===== MESSAGES REÇUS ===== -->
            <?php if($vue == 'recus'): ?>
                <?php if(count($messages_recus) > 0): ?>
                    <?php foreach($messages_recus as $msg): ?>
                    <div class="card border-0 rounded-4 shadow-sm mb-3"
                         style="<?= $msg['lu'] == 0 ? 'border-left: 4px solid #D4AF37 !important;' : '' ?>">
                        <div class="card-body p-4">
                            <!-- En-tête -->
                            <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
                                <div class="d-flex align-items-center gap-2">
                                    <div class="d-flex align-items-center justify-content-center rounded-circle flex-shrink-0 fw-bold"
                                         style="width: 40px; height: 40px; background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 0.9rem; border: 1px solid rgba(212, 175, 55, 0.3);">
                                        <?= strtoupper(substr($msg['prenom'] ?? 'D', 0, 1) . substr($msg['nom'] ?? 'I', 0, 1)) ?>
                                    </div>
                                    <div>
                                        <div class="fw-semibold" style="color: #0A2540;">
                                            <?= htmlspecialchars($msg['prenom'] . ' ' . $msg['nom']) ?>
                                        </div>
                                        <span class="badge rounded-pill fw-semibold"
                                              style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.65rem; padding: 3px 10px;">
                                            <?= htmlspecialchars($msg['nom_role']) ?>
                                        </span>
                                    </div>
                                </div>
                                <div class="text-secondary small">
                                    <i class="far fa-clock me-1"></i>
                                    <?= date('d/m/Y H:i', strtotime($msg['date_envoi'])) ?>
                                </div>
                            </div>

                            <!-- Sujet -->
                            <div class="fw-bold mb-2" style="color: #0A2540; font-size: 1.05rem;">
                                <?= htmlspecialchars($msg['sujet']) ?>
                            </div>

                            <!-- Contenu -->
                            <div class="mb-3" style="color: #334155; line-height: 1.6;">
                                <?= nl2br(htmlspecialchars($msg['contenu'])) ?>
                            </div>

                            <!-- Pièce jointe -->
                            <?php if(!empty($msg['fichier_chemin'])): ?>
                            <div class="mb-3">
                                <a href="<?= htmlspecialchars($msg['fichier_chemin']) ?>" target="_blank"
                                   class="btn btn-sm rounded-pill fw-semibold"
                                   style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: 1px solid rgba(10, 37, 64, 0.15); padding: 6px 14px;">
                                    <i class="fas fa-paperclip me-1"></i>
                                    <?= htmlspecialchars($msg['fichier_nom'] ?? 'Pièce jointe') ?>
                                </a>
                            </div>
                            <?php endif; ?>

                            <!-- Actions -->
                            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 pt-2 border-top" style="border-color: #F1F5F9 !important;">
                                <div>
                                    <?php if($msg['lu'] == 0): ?>
                                        <span class="badge rounded-pill fw-semibold"
                                              style="background: #FEF3C7; color: #92400E; font-size: 0.7rem; padding: 5px 12px;">
                                            <i class="fas fa-circle me-1" style="font-size: 0.5rem;"></i> Non lu
                                        </span>
                                    <?php else: ?>
                                        <span class="badge rounded-pill fw-semibold"
                                              style="background: #DCFCE7; color: #166534; font-size: 0.7rem; padding: 5px 12px;">
                                            <i class="fas fa-check me-1"></i> Lu
                                        </span>
                                    <?php endif; ?>
                                </div>
                                <div class="d-flex gap-2 flex-wrap">
                                    <?php if($msg['lu'] == 0): ?>
                                    <form method="POST" style="display: inline;">
                                        <input type="hidden" name="action" value="marquer_lu">
                                        <input type="hidden" name="id_message" value="<?= (int)$msg['id_message'] ?>">
                                        <button type="submit" class="btn btn-sm rounded-pill fw-semibold"
                                                style="background: #DCFCE7; color: #166534; border: none; padding: 6px 14px;">
                                            <i class="fas fa-check me-1"></i> Marquer comme lu
                                        </button>
                                    </form>
                                    <?php endif; ?>
                                    <form method="POST" style="display: inline;">
                                        <input type="hidden" name="action" value="archiver">
                                        <input type="hidden" name="id_message" value="<?= (int)$msg['id_message'] ?>">
                                        <button type="submit" class="btn btn-sm rounded-pill fw-semibold"
                                                style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none; padding: 6px 14px;">
                                            <i class="fas fa-archive me-1"></i> Archiver
                                        </button>
                                    </form>
                                    <form method="POST" style="display: inline;" onsubmit="return confirm('Supprimer définitivement ce message ?')">
                                        <input type="hidden" name="action" value="supprimer_definitivement">
                                        <input type="hidden" name="id_message" value="<?= (int)$msg['id_message'] ?>">
                                        <button type="submit" class="btn btn-sm rounded-pill fw-semibold"
                                                style="background: #FEE2E2; color: #991B1B; border: none; padding: 6px 14px;">
                                            <i class="fas fa-trash me-1"></i> Supprimer
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div class="card border-0 rounded-4 shadow-sm mb-4">
                        <div class="card-body p-5 text-center">
                            <i class="fas fa-inbox" style="font-size: 3rem; color: #CBD5E1;"></i>
                            <h6 class="mt-3 fw-bold" style="color: #0A2540;">Aucun message reçu</h6>
                            <p class="text-secondary small mb-0">Les messages de la Direction apparaîtront ici.</p>
                        </div>
                    </div>
                <?php endif; ?>
            <?php endif; ?>

            <!-- ===== MESSAGES ARCHIVÉS ===== -->
            <?php if($vue == 'archives'): ?>
                <?php if(count($messages_archives) > 0): ?>
                    <?php foreach($messages_archives as $msg): ?>
                    <div class="card border-0 rounded-4 shadow-sm mb-3" style="background: #F8FAFC;">
                        <div class="card-body p-4">
                            <!-- En-tête -->
                            <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
                                <div class="d-flex align-items-center gap-2">
                                    <div class="d-flex align-items-center justify-content-center rounded-circle flex-shrink-0 fw-bold"
                                         style="width: 40px; height: 40px; background: rgba(100, 116, 139, 0.15); color: #475569; font-size: 0.9rem; border: 1px solid rgba(100, 116, 139, 0.3);">
                                        <?= strtoupper(substr($msg['prenom'] ?? 'D', 0, 1) . substr($msg['nom'] ?? 'I', 0, 1)) ?>
                                    </div>
                                    <div>
                                        <div class="fw-semibold" style="color: #0A2540;">
                                            <?= htmlspecialchars($msg['prenom'] . ' ' . $msg['nom']) ?>
                                        </div>
                                        <span class="badge rounded-pill fw-semibold"
                                              style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.65rem; padding: 3px 10px;">
                                            <?= htmlspecialchars($msg['nom_role']) ?>
                                        </span>
                                    </div>
                                </div>
                                <div class="text-secondary small">
                                    <i class="far fa-clock me-1"></i>
                                    <?= date('d/m/Y H:i', strtotime($msg['date_envoi'])) ?>
                                </div>
                            </div>

                            <div class="fw-bold mb-2" style="color: #0A2540; font-size: 1.05rem;">
                                <?= htmlspecialchars($msg['sujet']) ?>
                            </div>

                            <div class="mb-3" style="color: #334155; line-height: 1.6;">
                                <?= nl2br(htmlspecialchars($msg['contenu'])) ?>
                            </div>

                            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 pt-2 border-top" style="border-color: #E2E8F0 !important;">
                                <div>
                                    <span class="badge rounded-pill fw-semibold"
                                          style="background: #F1F5F9; color: #475569; font-size: 0.7rem; padding: 5px 12px;">
                                        <i class="fas fa-archive me-1"></i> Archivé
                                    </span>
                                    <?php if($msg['lu'] == 1): ?>
                                        <span class="badge rounded-pill fw-semibold ms-1"
                                              style="background: #DCFCE7; color: #166534; font-size: 0.7rem; padding: 5px 12px;">
                                            <i class="fas fa-check me-1"></i> Lu
                                        </span>
                                    <?php endif; ?>
                                </div>
                                <div class="d-flex gap-2 flex-wrap">
                                    <form method="POST" style="display: inline;">
                                        <input type="hidden" name="action" value="restaurer">
                                        <input type="hidden" name="id_message" value="<?= (int)$msg['id_message'] ?>">
                                        <button type="submit" class="btn btn-sm rounded-pill fw-semibold"
                                                style="background: #DBEAFE; color: #1E40AF; border: none; padding: 6px 14px;">
                                            <i class="fas fa-undo me-1"></i> Restaurer
                                        </button>
                                    </form>
                                    <form method="POST" style="display: inline;" onsubmit="return confirm('Supprimer définitivement ce message ?')">
                                        <input type="hidden" name="action" value="supprimer_definitivement">
                                        <input type="hidden" name="id_message" value="<?= (int)$msg['id_message'] ?>">
                                        <button type="submit" class="btn btn-sm rounded-pill fw-semibold"
                                                style="background: #FEE2E2; color: #991B1B; border: none; padding: 6px 14px;">
                                            <i class="fas fa-trash me-1"></i> Supprimer
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div class="card border-0 rounded-4 shadow-sm mb-4">
                        <div class="card-body p-5 text-center">
                            <i class="fas fa-archive" style="font-size: 3rem; color: #CBD5E1;"></i>
                            <h6 class="mt-3 fw-bold" style="color: #0A2540;">Aucun message archivé</h6>
                            <p class="text-secondary small mb-0">Les messages que vous archivez apparaîtront ici.</p>
                        </div>
                    </div>
                <?php endif; ?>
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