<?php
// admin_annees_scolaires.php - Gestion des années scolaires
session_start();

if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';
require_once 'get_dashboard_url.php';

// ===== DÉTERMINER LE TYPE D'UTILISATEUR =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';
$user_id = $_SESSION['user_id'];

$acces_autorise = false;
$roles_autorises = ['PROMOTEUR', 'DG', 'DGA', 'DAF', 'DIRECTEUR_ETUDES', 'SUPERVISEUR'];

if($type_utilisateur == 'utilisateur') {
    $stmt = $pdo->prepare("SELECT r.nom_role FROM utilisateurs u JOIN roles r ON u.id_role = r.id_role WHERE u.id_utilisateur = ?");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch();
    if($role && in_array($role['nom_role'], $roles_autorises)) {
        $acces_autorise = true;
        $role_nom = $role['nom_role'];
        $_SESSION['role_nom'] = $role_nom;
    }
} elseif($type_utilisateur == 'personnel') {
    $stmt = $pdo->prepare("SELECT r.nom_role FROM personnel_administratif p LEFT JOIN roles r ON p.id_role = r.id_role WHERE p.id_personnel = ? AND p.actif = 1");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch();
    if($role && in_array($role['nom_role'], $roles_autorises)) {
        $acces_autorise = true;
        $role_nom = $role['nom_role'];
        $_SESSION['role_nom'] = $role_nom;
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

$dashboard_url = function_exists('getDashboardUrl') ? getDashboardUrl($role_nom, $type_utilisateur) : 'admin.php';

// Les données des années inactives restent en base et sont réactivables.
$stmt = $pdo->query("SHOW COLUMNS FROM annees_scolaires LIKE 'archivee'");
if(!$stmt->fetch()) {
    $pdo->exec("ALTER TABLE annees_scolaires ADD COLUMN archivee TINYINT(1) NOT NULL DEFAULT 0");
    $pdo->exec("UPDATE annees_scolaires SET archivee = 1 WHERE active = 0");
}

if(empty($_SESSION['csrf_annee'])) {
    $_SESSION['csrf_annee'] = bin2hex(random_bytes(32));
}

// ===== FLASH MESSAGES =====
$message = $_SESSION['flash_success'] ?? '';
$erreur  = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

// ===== TRAITEMENT DES FORMULAIRES =====
if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action'])) {
    $actions_avec_csrf = ['ajouter_annee', 'modifier_annee', 'activer_annee'];
    if(in_array($_POST['action'], $actions_avec_csrf, true)
        && (!isset($_POST['csrf_annee'])
            || !hash_equals($_SESSION['csrf_annee'], (string)$_POST['csrf_annee']))) {
        $_SESSION['flash_error'] = 'La demande a expiré ou n’est pas valide. Rechargez la page puis réessayez.';
        header('Location: admin_annees_scolaires.php');
        exit;
    }

    // === AJOUTER ===
    if($_POST['action'] == 'ajouter_annee') {
        $libelle = trim($_POST['libelle'] ?? '');
        $date_debut = $_POST['date_debut'] ?? '';
        $date_fin = $_POST['date_fin'] ?? '';
        $active = 0;

        if(empty($libelle) || empty($date_debut) || empty($date_fin)) {
            $_SESSION['flash_error'] = 'Veuillez remplir tous les champs obligatoires.';
        } elseif(strtotime($date_fin) <= strtotime($date_debut)) {
            $_SESSION['flash_error'] = 'La date de fin doit être postérieure à la date de début.';
        } else {
            $stmt = $pdo->prepare("SELECT COUNT(*) as total FROM annees_scolaires WHERE libelle = ?");
            $stmt->execute([$libelle]);
            if($stmt->fetch()['total'] > 0) {
                $_SESSION['flash_error'] = 'Cette année scolaire existe déjà.';
            } else {
                try {
                    $pdo->beginTransaction();
                    $stmt = $pdo->prepare("INSERT INTO annees_scolaires (libelle, date_debut, date_fin, active, archivee) VALUES (?, ?, ?, ?, 0)");
                    $stmt->execute([$libelle, $date_debut, $date_fin, $active]);
                    $pdo->commit();
                    $_SESSION['flash_success'] = 'Année scolaire ajoutée. Elle sera activée automatiquement pendant sa période.';
                } catch(Exception $e) {
                    if($pdo->inTransaction()) { $pdo->rollBack(); }
                    $_SESSION['flash_error'] = 'Erreur : ' . $e->getMessage();
                }
            }
        }
        header('Location: admin_annees_scolaires.php');
        exit;
    }

    // === MODIFIER ===
    if($_POST['action'] == 'modifier_annee') {
        $id_annee = (int)($_POST['id_annee'] ?? 0);
        $libelle = trim($_POST['libelle'] ?? '');
        $date_debut = $_POST['date_debut'] ?? '';
        $date_fin = $_POST['date_fin'] ?? '';
        $active = 0;

        if(empty($libelle) || empty($date_debut) || empty($date_fin) || $id_annee <= 0) {
            $_SESSION['flash_error'] = 'Veuillez remplir tous les champs obligatoires.';
        } elseif(strtotime($date_fin) <= strtotime($date_debut)) {
            $_SESSION['flash_error'] = 'La date de fin doit être postérieure à la date de début.';
        } else {
            try {
                $pdo->beginTransaction();
                $stmt = $pdo->prepare("SELECT active, archivee FROM annees_scolaires WHERE id_annee = ? LIMIT 1 FOR UPDATE");
                $stmt->execute([$id_annee]);
                $annee_existante = $stmt->fetch();
                if(!$annee_existante) {
                    throw new RuntimeException('L’année scolaire sélectionnée est introuvable.');
                }

                $archivee = (int)$annee_existante['archivee'];
                $stmt = $pdo->prepare("UPDATE annees_scolaires SET libelle = ?, date_debut = ?, date_fin = ?, active = ?, archivee = ? WHERE id_annee = ?");
                $stmt->execute([$libelle, $date_debut, $date_fin, $active, $archivee, $id_annee]);
                $pdo->commit();
                $_SESSION['flash_success'] = 'Année scolaire modifiée. Son activation sera déterminée automatiquement par ses dates.';
            } catch(Exception $e) {
                if($pdo->inTransaction()) { $pdo->rollBack(); }
                $_SESSION['flash_error'] = 'Erreur : ' . $e->getMessage();
            }
        }
        header('Location: admin_annees_scolaires.php');
        exit;
    }

    // === SUPPRIMER ===
    if($_POST['action'] == 'supprimer_annee') {
        $id_annee = (int)($_POST['id_annee'] ?? 0);
        if($id_annee <= 0) {
            $_SESSION['flash_error'] = 'Identifiant invalide.';
        } else {
            $stmt = $pdo->prepare("SELECT COUNT(*) as total FROM classes WHERE id_annee = ?");
            $stmt->execute([$id_annee]);
            $classes_count = (int)$stmt->fetch()['total'];

            $stmt = $pdo->prepare("SELECT COUNT(*) as total FROM inscriptions WHERE id_annee = ?");
            $stmt->execute([$id_annee]);
            $inscriptions_count = (int)$stmt->fetch()['total'];

            if($classes_count > 0 || $inscriptions_count > 0) {
                $_SESSION['flash_error'] = "Impossible de supprimer cette année car elle est utilisée dans $classes_count classes et $inscriptions_count inscriptions.";
            } else {
                try {
                    $stmt = $pdo->prepare("DELETE FROM annees_scolaires WHERE id_annee = ?");
                    $stmt->execute([$id_annee]);
                    $_SESSION['flash_success'] = 'Année scolaire supprimée avec succès !';
                } catch(PDOException $e) {
                    $_SESSION['flash_error'] = 'Erreur : ' . $e->getMessage();
                }
            }
        }
        header('Location: admin_annees_scolaires.php');
        exit;
    }

    // L'année courante est déterminée par ses dates, jamais par une action manuelle.
    if($_POST['action'] == 'activer_annee') {
        $_SESSION['flash_error'] = 'L’année active est déterminée automatiquement par les dates de début et de fin.';
        header('Location: admin_annees_scolaires.php');
        exit;
    }

    if($_POST['action'] == 'desactiver_annee') {
        $_SESSION['flash_error'] = 'Une année ne peut pas être désactivée manuellement ; son statut dépend de ses dates.';
        header('Location: admin_annees_scolaires.php');
        exit;
    }
}

// ===== RÉCUPÉRATION DES DONNÉES =====
$stmt = $pdo->query("SELECT * FROM annees_scolaires ORDER BY date_debut DESC");
$annees = $stmt->fetchAll();

$stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1 LIMIT 1");
$annee_active = $stmt->fetch();

$total_annees = count($annees);

$stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE id_destinataire = ? AND lu = 0");
$stmt->execute([$_SESSION['user_id']]);
$non_lus = $stmt->fetch()['total'] ?? 0;

// ===== COMPTEURS LIÉS À L'ANNÉE ACTIVE (CORRIGÉ) =====
// Avant : ces compteurs comptaient toutes les classes / tous les élèves,
// toutes années confondues, donc les chiffres de l'année précédente
// restaient mélangés avec ceux de l'année active après un changement d'année.
if ($annee_active) {
    // Classes : la table classes est directement rattachée à id_annee
    $stmt = $pdo->prepare("SELECT COUNT(*) as total FROM classes WHERE id_annee = ?");
    $stmt->execute([$annee_active['id_annee']]);
    $total_classes = $stmt->fetch()['total'] ?? 0;

    // Élèves : eleves n'a pas de id_annee, le rattachement à une année
    // scolaire se fait via la table inscriptions
    $stmt = $pdo->prepare("
        SELECT COUNT(DISTINCT i.id_eleve) as total
        FROM inscriptions i
        JOIN eleves e ON e.id_eleve = i.id_eleve
        WHERE i.id_annee = ? AND e.statut = 'ACTIF'
    ");
    $stmt->execute([$annee_active['id_annee']]);
    $total_eleves = $stmt->fetch()['total'] ?? 0;
} else {
    // Aucune année active : pas de contexte pour ces compteurs
    $total_classes = 0;
    $total_eleves = 0;
}

$stmt = $pdo->query("SELECT COUNT(*) as total FROM actualites");
$total_actualites = $stmt->fetch()['total'] ?? 0;

$user_prenom = $user['prenom'] ?? $_SESSION['prenom'] ?? 'Utilisateur';
$user_nom = $user['nom'] ?? $_SESSION['nom'] ?? '';
$user_initiales = strtoupper(substr($user_prenom, 0, 1) . substr($user_nom, 0, 1));
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Années scolaires - Centre Scolaire Henri Asnath</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
</head>
<body style="font-family: 'Inter', sans-serif; background: #F1F5F9; color: #1e293b;">

<div class="d-flex" style="min-height: 100vh;">

    <!-- ===== SIDEBAR MOBILE ===== -->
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
                <p class="text-uppercase fw-bold mb-2 px-2 mt-2" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Menu principal</p>
                <a href="<?= htmlspecialchars($dashboard_url) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
                <a href="admin_actualites.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-newspaper" style="width: 20px; text-align: center;"></i> Actualités</a>
                <a href="admin_classes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-school" style="width: 20px; text-align: center;"></i> Classes</a>
                <a href="admin_annees_scolaires.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-calendar-alt" style="width: 20px; text-align: center;"></i> Années scolaires</a>
                <a href="admin_eleves.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-users" style="width: 20px; text-align: center;"></i> Élèves</a>
                <p class="text-uppercase fw-bold mb-2 px-2 mt-4" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Messagerie</p>
                <a href="admin_messagerie.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-envelope" style="width: 20px; text-align: center;"></i>
                    <span class="flex-grow-1">Messagerie</span>
                    <?php if($non_lus > 0): ?><span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;"><?= (int)$non_lus ?></span><?php endif; ?>
                </a>
                <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mt-4 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
            </div>
        </div>
    </div>

    <!-- ===== SIDEBAR DESKTOP ===== -->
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
                    <?= htmlspecialchars($user_initiales) ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= htmlspecialchars($user_prenom . ' ' . $user_nom) ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        <?= htmlspecialchars(str_replace('_', ' ', $role_nom)) ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <p class="text-uppercase fw-bold mb-2 px-2 mt-2" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Menu principal</p>
            <a href="<?= htmlspecialchars($dashboard_url) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
            <a href="admin_actualites.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-newspaper" style="width: 20px; text-align: center;"></i>
                <span class="flex-grow-1">Actualités</span>
                <span class="badge rounded-pill" style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.65rem;"><?= (int)$total_actualites ?></span>
            </a>
            <a href="admin_classes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-school" style="width: 20px; text-align: center;"></i>
                <span class="flex-grow-1">Classes</span>
                <span class="badge rounded-pill" style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.65rem;"><?= (int)$total_classes ?></span>
            </a>
            <a href="admin_annees_scolaires.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                <i class="fas fa-calendar-alt" style="width: 20px; text-align: center;"></i>
                <span class="flex-grow-1">Années scolaires</span>
                <span class="badge rounded-pill" style="background: rgba(212, 175, 55, 0.3); color: #E8C860; font-size: 0.65rem;"><?= (int)$total_annees ?></span>
            </a>
            <a href="admin_eleves.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-users" style="width: 20px; text-align: center;"></i>
                <span class="flex-grow-1">Élèves</span>
                <span class="badge rounded-pill" style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.65rem;"><?= (int)$total_eleves ?></span>
            </a>

            <p class="text-uppercase fw-bold mb-2 px-2 mt-4" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Messagerie</p>
            <a href="admin_messagerie.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-envelope" style="width: 20px; text-align: center;"></i>
                <span class="flex-grow-1">Messagerie</span>
                <?php if($non_lus > 0): ?><span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;"><?= (int)$non_lus ?></span><?php endif; ?>
            </a>
        </nav>

        <div class="p-3 border-top border-white border-opacity-10">
            <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
        </div>
    </aside>

    <!-- ===== CONTENU PRINCIPAL ===== -->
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
                            <i class="fas fa-calendar-alt me-2" style="color: #D4AF37;"></i>
                            Années scolaires
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-info-circle me-1" style="color: #D4AF37;"></i>
                            Gérez les années scolaires de l'établissement
                        </p>
                    </div>
                </div>

                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <button class="btn btn-sm rounded-pill fw-semibold"
                            data-bs-toggle="modal" data-bs-target="#ajouterModal"
                            style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 8px 18px;">
                        <i class="fas fa-plus me-1"></i> Ajouter une année
                    </button>
                    <a href="logout.php" class="btn btn-sm rounded-pill fw-semibold"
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

            <!-- ===== STATISTIQUES ===== -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-md-4 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(59, 130, 246, 0.12); color: #2563EB; font-size: 1.3rem;">
                                <i class="fas fa-calendar-alt"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;"><?= (int)$total_annees ?></div>
                        <div class="small text-secondary fw-semibold">Total années</div>
                    </div>
                </div>
                <div class="col-6 col-md-4 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.3rem;">
                                <i class="fas fa-check-circle"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #059669; letter-spacing: -0.5px;"><?= $annee_active ? 1 : 0 ?></div>
                        <div class="small text-secondary fw-semibold">Année active</div>
                    </div>
                </div>
                <div class="col-6 col-md-4 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(245, 158, 11, 0.12); color: #D97706; font-size: 1.3rem;">
                                <i class="fas fa-clock"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #D97706; letter-spacing: -0.5px;"><?= (int)($total_annees - ($annee_active ? 1 : 0)) ?></div>
                        <div class="small text-secondary fw-semibold">Années inactives</div>
                    </div>
                </div>
            </div>

            <!-- ===== LISTE ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-list me-2" style="color: #D4AF37;"></i>
                            Liste des années scolaires
                        </h6>
                        <span class="badge rounded-pill fw-semibold"
                              style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.75rem; padding: 6px 14px;">
                            <?= (int)$total_annees ?> année(s)
                        </span>
                    </div>

                    <?php if(count($annees) > 0): ?>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none;">Libellé</th>
                                    <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none;">Date début</th>
                                    <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none;">Date fin</th>
                                    <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none;">Statut</th>
                                    <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none; text-align: right;">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach($annees as $annee): ?>
                                <tr class="<?= $annee['active'] ? '' : '' ?>" <?= $annee['active'] ? 'style="background: #F0FDF4;"' : '' ?>>
                                    <td>
                                        <strong style="color: #0A2540;"><?= htmlspecialchars($annee['libelle']) ?></strong>
                                        <?php if($annee['active']): ?>
                                            <span class="badge rounded-pill fw-semibold ms-2"
                                                  style="background: #DCFCE7; color: #166534; font-size: 0.65rem; padding: 3px 10px;">
                                                <i class="fas fa-circle me-1" style="font-size: 0.4rem; color: #10B981;"></i> ACTIVE
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="small text-secondary"><?= date('d/m/Y', strtotime($annee['date_debut'])) ?></td>
                                    <td class="small text-secondary"><?= date('d/m/Y', strtotime($annee['date_fin'])) ?></td>
                                    <td>
                                        <?php if($annee['active']): ?>
                                            <span class="badge rounded-pill fw-semibold"
                                                  style="background: #DCFCE7; color: #166534; font-size: 0.7rem; padding: 5px 12px;">
                                                <i class="fas fa-check-circle me-1"></i> Active
                                            </span>
                                        <?php elseif(!empty($annee['archivee'])): ?>
                                            <span class="badge rounded-pill fw-semibold"
                                                  style="background: #EDE9FE; color: #5B21B6; font-size: 0.7rem; padding: 5px 12px;">
                                                <i class="fas fa-box-archive me-1"></i> Archivée
                                            </span>
                                        <?php else: ?>
                                            <span class="badge rounded-pill fw-semibold"
                                                  style="background: #F1F5F9; color: #475569; font-size: 0.7rem; padding: 5px 12px;">
                                                <i class="fas fa-circle me-1" style="font-size: 0.5rem;"></i> Inactive
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end">
                                        <div class="d-flex justify-content-end gap-1 flex-wrap">
                                            <!-- Bouton MODIFIER -->
                                            <button class="btn btn-sm rounded-3 fw-semibold"
                                                    style="background: #DBEAFE; color: #1E40AF; border: none;"
                                                    data-bs-toggle="modal"
                                                    data-bs-target="#modifierModal"
                                                    data-id="<?= (int)$annee['id_annee'] ?>"
                                                    data-libelle="<?= htmlspecialchars($annee['libelle']) ?>"
                                                    data-debut="<?= htmlspecialchars($annee['date_debut']) ?>"
                                                    data-fin="<?= htmlspecialchars($annee['date_fin']) ?>"
                                                    data-archivee="<?= (int)$annee['archivee'] ?>"
                                                    title="Modifier">
                                                <i class="fas fa-edit"></i>
                                            </button>

                                            <!-- Bouton SUPPRIMER -->
                                            <?php if(!$annee['active']): ?>
                                            <form method="POST" style="display:inline;" class="d-inline">
                                                <input type="hidden" name="action" value="supprimer_annee">
                                                <input type="hidden" name="id_annee" value="<?= (int)$annee['id_annee'] ?>">
                                                <button type="submit" class="btn btn-sm rounded-3 fw-semibold"
                                                        style="background: #FEE2E2; color: #991B1B; border: none;"
                                                        title="Supprimer cette année"
                                                        onclick="return confirm('Supprimer cette année scolaire ?')">
                                                    <i class="fas fa-trash"></i>
                                                </button>
                                            </form>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php else: ?>
                    <div class="text-center py-5">
                        <i class="fas fa-calendar-alt" style="font-size: 3rem; color: #CBD5E1;"></i>
                        <h6 class="mt-3 fw-bold" style="color: #0A2540;">Aucune année scolaire enregistrée</h6>
                        <p class="text-secondary small mb-3">Commencez par ajouter votre première année scolaire.</p>
                        <button class="btn rounded-pill fw-semibold px-4"
                                data-bs-toggle="modal" data-bs-target="#ajouterModal"
                                style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 10px 24px;">
                            <i class="fas fa-plus me-1"></i> Ajouter une année
                        </button>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- ===== BANNIÈRE ANNÉE ACTIVE ===== -->
            <?php if($annee_active): ?>
            <div class="card border-0 rounded-4 shadow-sm mb-4"
                 style="background: linear-gradient(135deg, #DCFCE7 0%, #BBF7D0 100%); border-left: 4px solid #10B981 !important;">
                <div class="card-body p-4 d-flex align-items-center gap-3">
                    <i class="fas fa-check-circle" style="font-size: 2.5rem; color: #059669;"></i>
                    <div>
                        <h6 class="mb-1 fw-bold" style="color: #166534;">
                            Année active : <?= htmlspecialchars($annee_active['libelle']) ?>
                        </h6>
                        <div class="small" style="color: #065F46;">
                            Du <?= date('d/m/Y', strtotime($annee_active['date_debut'])) ?> au <?= date('d/m/Y', strtotime($annee_active['date_fin'])) ?>
                        </div>
                    </div>
                </div>
            </div>
            <?php else: ?>
            <div class="card border-0 rounded-4 shadow-sm mb-4"
                 style="background: linear-gradient(135deg, #FEF3C7 0%, #FDE68A 100%); border-left: 4px solid #F59E0B !important;">
                <div class="card-body p-4 d-flex align-items-center gap-3">
                    <i class="fas fa-exclamation-triangle" style="font-size: 2.5rem; color: #D97706;"></i>
                    <div>
                        <h6 class="mb-1 fw-bold" style="color: #92400E;">Aucune année active</h6>
                        <div class="small" style="color: #B45309;">
                            Aucune année enregistrée ne couvre la date du jour. Vérifiez les dates de début et de fin.
                        </div>
                    </div>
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

<!-- ============================================================ -->
<!-- ===== MODAL AJOUTER ===== -->
<!-- ============================================================ -->
<div class="modal fade" id="ajouterModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 rounded-4 shadow">
            <div class="modal-header border-bottom" style="border-color: #E2E8F0 !important;">
                <h5 class="modal-title fw-bold" style="color: #0A2540; font-family: 'Playfair Display', serif;">
                    <i class="fas fa-plus-circle me-2" style="color: #D4AF37;"></i> Ajouter une année scolaire
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST" id="formAjouter">
                <div class="modal-body">
                    <input type="hidden" name="action" value="ajouter_annee">
                    <input type="hidden" name="csrf_annee" value="<?= htmlspecialchars($_SESSION['csrf_annee'], ENT_QUOTES, 'UTF-8') ?>">
                    <div class="mb-3">
                        <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                            Libellé <span class="text-danger">*</span>
                        </label>
                        <input type="text" name="libelle" class="form-control rounded-3 border-0 shadow-sm"
                               style="padding: 10px 14px; background: #F8FAFC;"
                               placeholder="Ex: AAAA-AAAA" required>
                        <small class="text-secondary d-block mt-1">Format recommandé : AAAA-AAAA</small>
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                                Date début <span class="text-danger">*</span>
                            </label>
                            <input type="date" name="date_debut" class="form-control rounded-3 border-0 shadow-sm"
                                   style="padding: 10px 14px; background: #F8FAFC;" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                                Date fin <span class="text-danger">*</span>
                            </label>
                            <input type="date" name="date_fin" class="form-control rounded-3 border-0 shadow-sm"
                                   style="padding: 10px 14px; background: #F8FAFC;" required>
                        </div>
                    </div>
                    <div class="alert alert-info border-0 rounded-3 small mb-0">
                        L’année sera activée automatiquement lorsque la date du jour se situera entre ses dates de début et de fin.
                    </div>
                </div>
                <div class="modal-footer border-top" style="border-color: #E2E8F0 !important;">
                    <button type="button" class="btn rounded-pill fw-semibold" data-bs-dismiss="modal"
                            style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none; padding: 10px 20px;">
                        Annuler
                    </button>
                    <button type="submit" class="btn rounded-pill fw-semibold"
                            style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 10px 24px;">
                        <i class="fas fa-save me-1"></i> Ajouter
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ============================================================ -->
<!-- ===== MODAL MODIFIER ===== -->
<!-- ============================================================ -->
<div class="modal fade" id="modifierModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 rounded-4 shadow">
            <div class="modal-header border-bottom" style="border-color: #E2E8F0 !important;">
                <h5 class="modal-title fw-bold" style="color: #0A2540; font-family: 'Playfair Display', serif;">
                    <i class="fas fa-edit me-2" style="color: #D4AF37;"></i> Modifier l'année scolaire
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST" id="formModifier">
                <div class="modal-body">
                    <input type="hidden" name="action" value="modifier_annee">
                    <input type="hidden" name="csrf_annee" value="<?= htmlspecialchars($_SESSION['csrf_annee'], ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="id_annee" id="edit-id">
                    <div class="mb-3">
                        <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                            Libellé <span class="text-danger">*</span>
                        </label>
                        <input type="text" name="libelle" id="edit-libelle" class="form-control rounded-3 border-0 shadow-sm"
                               style="padding: 10px 14px; background: #F8FAFC;" required>
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                                Date début <span class="text-danger">*</span>
                            </label>
                            <input type="date" name="date_debut" id="edit-debut" class="form-control rounded-3 border-0 shadow-sm"
                                   style="padding: 10px 14px; background: #F8FAFC;" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                                Date fin <span class="text-danger">*</span>
                            </label>
                            <input type="date" name="date_fin" id="edit-fin" class="form-control rounded-3 border-0 shadow-sm"
                                   style="padding: 10px 14px; background: #F8FAFC;" required>
                        </div>
                    </div>
                    <div class="alert alert-info border-0 rounded-3 small mb-0">
                        Le statut actif est calculé automatiquement à partir des dates de début et de fin.
                    </div>
                </div>
                <div class="modal-footer border-top" style="border-color: #E2E8F0 !important;">
                    <button type="button" class="btn rounded-pill fw-semibold" data-bs-dismiss="modal"
                            style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none; padding: 10px 20px;">
                        Annuler
                    </button>
                    <button type="submit" class="btn rounded-pill fw-semibold"
                            style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 10px 24px;">
                        <i class="fas fa-save me-1"></i> Enregistrer
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ===== BOOTSTRAP JS ===== -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
    // ===== MODAL MODIFICATION =====
    document.getElementById('modifierModal')?.addEventListener('show.bs.modal', function(event) {
        const button = event.relatedTarget;
        document.getElementById('edit-id').value = button.dataset.id;
        document.getElementById('edit-libelle').value = button.dataset.libelle;
        document.getElementById('edit-debut').value = button.dataset.debut;
        document.getElementById('edit-fin').value = button.dataset.fin;
    });
</script>

</body>
</html>