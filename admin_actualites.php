<?php
// admin_actualites.php - Gestion des actualités
session_start();

if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// ===== DÉTERMINER LE TYPE D'UTILISATEUR =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';
$user_id = $_SESSION['user_id'];

$acces_autorise = false;
$roles_autorises = ['PROMOTEUR', 'DG', 'DGA', 'DAF'];

if($type_utilisateur == 'utilisateur') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role 
        FROM utilisateurs u 
        JOIN roles r ON u.id_role = r.id_role 
        WHERE u.id_utilisateur = ?
    ");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch();
    
    if($role && in_array($role['nom_role'], $roles_autorises)) {
        $acces_autorise = true;
        $role_nom = $role['nom_role'];
        $_SESSION['role_nom'] = $role_nom;
    }
}
elseif($type_utilisateur == 'personnel') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role 
        FROM personnel_administratif p
        LEFT JOIN roles r ON p.id_role = r.id_role
        WHERE p.id_personnel = ? AND p.actif = 1
    ");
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

// ===== LIEN DU TABLEAU DE BORD SELON LE RÔLE =====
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

// ===== INFOS UTILISATEUR =====
if($type_utilisateur == 'utilisateur') {
    $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch();
    $id_auteur = $user['id_utilisateur'];
    $type_auteur = 'utilisateur';
} else {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch();
    $id_auteur = $user['id_personnel'];
    $type_auteur = 'personnel';
}

// ===== TRAITEMENT DES FORMULAIRES =====
$message = '';
$erreur = '';

if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action'])) {

    // === AJOUTER ===
    if($_POST['action'] == 'ajouter_actualite') {
        $titre = trim($_POST['titre'] ?? '');
        $contenu = trim($_POST['contenu'] ?? '');
        $publie = isset($_POST['publie']) ? 1 : 0;
        $important = isset($_POST['important']) ? 1 : 0;

        if(empty($titre) || empty($contenu)) {
            $erreur = 'Veuillez remplir tous les champs obligatoires.';
        } else {
            $image_name = '';
            if(isset($_FILES['image']) && $_FILES['image']['error'] == 0) {
                $allowed = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
                $ext = strtolower(pathinfo($_FILES['image']['name'], PATHINFO_EXTENSION));
                if(in_array($ext, $allowed)) {
                    $image_name = time() . '_' . uniqid() . '.' . $ext;
                    $upload_dir = 'uploads/actualites/';
                    if(!is_dir($upload_dir)) mkdir($upload_dir, 0777, true);
                    move_uploaded_file($_FILES['image']['tmp_name'], $upload_dir . $image_name);
                } else {
                    $erreur = 'Format d\'image non autorisé.';
                }
            }

            if(empty($erreur)) {
                $stmt = $pdo->prepare("
                    INSERT INTO actualites (titre, contenu, image, publie, important, id_utilisateur, id_personnel, date_publication)
                    VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
                ");
                $stmt->execute([
                    $titre, $contenu, $image_name, $publie, $important,
                    ($type_auteur == 'utilisateur') ? $id_auteur : null,
                    ($type_auteur == 'personnel') ? $id_auteur : null
                ]);
                $message = 'Actualité ajoutée avec succès !';
            }
        }
    }

    // === MODIFIER ===
    if($_POST['action'] == 'modifier_actualite') {
        $id_actualite = (int)$_POST['id_actualite'];
        $titre = trim($_POST['titre'] ?? '');
        $contenu = trim($_POST['contenu'] ?? '');
        $publie = isset($_POST['publie']) ? 1 : 0;
        $important = isset($_POST['important']) ? 1 : 0;
        $supprimer_image = isset($_POST['supprimer_image']) ? 1 : 0;

        if(empty($titre) || empty($contenu)) {
            $erreur = 'Veuillez remplir tous les champs obligatoires.';
        } else {
            $stmt = $pdo->prepare("SELECT image FROM actualites WHERE id_actualite = ?");
            $stmt->execute([$id_actualite]);
            $image_actuelle = $stmt->fetch()['image'] ?? '';

            if($supprimer_image && !empty($image_actuelle)) {
                if(file_exists('uploads/actualites/' . $image_actuelle)) {
                    unlink('uploads/actualites/' . $image_actuelle);
                }
                $image_actuelle = '';
            }

            if(isset($_FILES['image']) && $_FILES['image']['error'] == 0) {
                $allowed = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
                $ext = strtolower(pathinfo($_FILES['image']['name'], PATHINFO_EXTENSION));
                if(in_array($ext, $allowed)) {
                    if(!empty($image_actuelle) && file_exists('uploads/actualites/' . $image_actuelle)) {
                        unlink('uploads/actualites/' . $image_actuelle);
                    }
                    $image_name = time() . '_' . uniqid() . '.' . $ext;
                    move_uploaded_file($_FILES['image']['tmp_name'], 'uploads/actualites/' . $image_name);
                    $image_actuelle = $image_name;
                } else {
                    $erreur = 'Format d\'image non autorisé.';
                }
            }

            if(empty($erreur)) {
                $stmt = $pdo->prepare("
                    UPDATE actualites 
                    SET titre = ?, contenu = ?, image = ?, publie = ?, important = ?, date_modification = NOW()
                    WHERE id_actualite = ?
                ");
                $stmt->execute([$titre, $contenu, $image_actuelle, $publie, $important, $id_actualite]);
                $message = 'Actualité modifiée avec succès !';
            }
        }
    }

    // === SUPPRIMER ===
    if($_POST['action'] == 'supprimer_actualite') {
        $id_actualite = (int)$_POST['id_actualite'];
        $stmt = $pdo->prepare("SELECT image FROM actualites WHERE id_actualite = ?");
        $stmt->execute([$id_actualite]);
        $actu = $stmt->fetch();
        if($actu && !empty($actu['image']) && file_exists('uploads/actualites/' . $actu['image'])) {
            unlink('uploads/actualites/' . $actu['image']);
        }
        $stmt = $pdo->prepare("DELETE FROM actualites WHERE id_actualite = ?");
        $stmt->execute([$id_actualite]);
        $message = 'Actualité supprimée avec succès !';
    }
}

// ===== RÉCUPÉRATION DES DONNÉES =====
$stmt = $pdo->query("
    SELECT a.*,
           COALESCE(u.nom, p.nom) as auteur_nom,
           COALESCE(u.prenom, p.prenom) as auteur_prenom
    FROM actualites a
    LEFT JOIN utilisateurs u ON a.id_utilisateur = u.id_utilisateur
    LEFT JOIN personnel_administratif p ON a.id_personnel = p.id_personnel
    ORDER BY a.important DESC, a.date_publication DESC
");
$actualites = $stmt->fetchAll();

$stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE id_destinataire = ? AND lu = 0");
$stmt->execute([$_SESSION['user_id']]);
$non_lus = $stmt->fetch()['total'] ?? 0;

$total_actualites  = count($actualites);
$total_publiees    = count(array_filter($actualites, fn($a) => $a['publie'] == 1));
$total_importantes = count(array_filter($actualites, fn($a) => $a['important'] == 1));

// Variables pour la sidebar partagée
$current_page = basename($_SERVER['PHP_SELF']);
$stats = [];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestion des actualités - Centre Scolaire Henri Asnath</title>

    <!-- ===== BOOTSTRAP 5 ===== -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <!-- ===== FONT AWESOME ===== -->
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">

    <!-- ===== GOOGLE FONTS ===== -->
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

    <!-- ===== CKEDITOR 5 ===== -->
    <script src="https://cdn.ckeditor.com/ckeditor5/41.4.2/classic/ckeditor.js"></script>
</head>
<body style="font-family: 'Inter', sans-serif; background: #F1F5F9;">

<div class="d-flex" style="min-height: 100vh;">

    <!-- ============================================================ -->
    <!-- ===== SIDEBAR MOBILE (Offcanvas) ===== -->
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
            <?php include 'sidebar_admin_content.php'; ?>
        </div>
    </div>

    <!-- ============================================================ -->
    <!-- ===== SIDEBAR DESKTOP (Fixe) ===== -->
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
                        <?= htmlspecialchars(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? '')) ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        <?= htmlspecialchars($role_nom ?: 'Administrateur') ?>
                    </span>
                </div>
            </div>
        </div>

        <!-- Navigation (partagée) -->
        <nav class="flex-grow-1 p-3 overflow-auto">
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
                            <i class="fas fa-newspaper me-2" style="color: #D4AF37;"></i>
                            Gestion des actualités
                        </h4>
                        <p class="text-secondary small mb-0">
                            Gérez les actualités du centre scolaire
                        </p>
                    </div>
                </div>

                <div class="d-flex align-items-center gap-2">
                    <!-- ✅ LIEN DYNAMIQUE SELON LE RÔLE -->
                    <a href="<?= htmlspecialchars($lien_dashboard) ?>" class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: 1px solid rgba(10, 37, 64, 0.15); padding: 8px 18px;">
                        <i class="fas fa-home me-1"></i> Tableau de bord
                    </a>
                    <a href="logout.php" class="btn btn-sm rounded-pill fw-semibold"
                       style="background: #FEE2E2; color: #DC2626; border: none; padding: 8px 18px;">
                        <i class="fas fa-sign-out-alt me-1"></i> Déconnexion
                    </a>
                </div>
            </div>

            <!-- ===== STATISTIQUES ===== -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Total
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 1.1rem;">
                                <i class="fas fa-newspaper"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;">
                            <?= $total_actualites ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Toutes les actualités</div>
                    </div>
                </div>

                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Publiées
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.1rem;">
                                <i class="fas fa-check-circle"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #059669; letter-spacing: -0.5px;">
                            <?= $total_publiees ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Visible publiquement</div>
                    </div>
                </div>

                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                À la une
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 1.1rem;">
                                <i class="fas fa-star"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #B8941F; letter-spacing: -0.5px;">
                            <?= $total_importantes ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Mises en avant</div>
                    </div>
                </div>

                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Brouillons
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(239, 68, 68, 0.12); color: #DC2626; font-size: 1.1rem;">
                                <i class="fas fa-clock"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #DC2626; letter-spacing: -0.5px;">
                            <?= $total_actualites - $total_publiees ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Non publiés</div>
                    </div>
                </div>
            </div>

            <!-- ===== LISTE DES ACTUALITÉS ===== -->
            <div class="card border-0 rounded-4 shadow-sm">
                <div class="card-body p-4">

                    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-list me-2" style="color: #D4AF37;"></i> Liste des actualités
                        </h6>
                        <button class="btn btn-sm rounded-pill fw-semibold text-white"
                                style="background: #0A2540; border: none; padding: 8px 20px;"
                                data-bs-toggle="modal" data-bs-target="#ajouterModal">
                            <i class="fas fa-plus me-1"></i> Ajouter une actualité
                        </button>
                    </div>

                    <?php if($message): ?>
                        <div class="alert border-0 rounded-3 d-flex align-items-center"
                             style="background: #DCFCE7; color: #166534;">
                            <i class="fas fa-check-circle me-2"></i>
                            <span class="small fw-medium flex-grow-1"><?= htmlspecialchars($message) ?></span>
                            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                        </div>
                    <?php endif; ?>

                    <?php if($erreur): ?>
                        <div class="alert border-0 rounded-3 d-flex align-items-center"
                             style="background: #FEE2E2; color: #991B1B;">
                            <i class="fas fa-exclamation-circle me-2"></i>
                            <span class="small fw-medium flex-grow-1"><?= htmlspecialchars($erreur) ?></span>
                            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                        </div>
                    <?php endif; ?>

                    <?php if(count($actualites) > 0): ?>
                        <div class="table-responsive">
                            <table class="table align-middle mb-0">
                                <thead>
                                    <tr class="border-bottom">
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Image</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Titre</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Extrait</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Auteur</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Statut</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Date</th>
                                        <th class="text-end text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach($actualites as $actu): ?>
                                        <tr class="border-bottom">
                                            <td>
                                                <?php if(!empty($actu['image'])): ?>
                                                    <img src="uploads/actualites/<?= htmlspecialchars($actu['image']) ?>"
                                                         alt="<?= htmlspecialchars($actu['titre']) ?>"
                                                         style="width: 60px; height: 45px; object-fit: cover; border-radius: 6px;">
                                                <?php else: ?>
                                                    <div class="d-flex align-items-center justify-content-center rounded-2"
                                                         style="width: 60px; height: 45px; background: #F1F5F9; color: #CBD5E1;">
                                                        <i class="fas fa-image"></i>
                                                    </div>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <div class="fw-semibold" style="color: #0A2540; font-size: 0.9rem;">
                                                    <?= htmlspecialchars($actu['titre']) ?>
                                                </div>
                                                <?php if($actu['important'] == 1): ?>
                                                    <span class="badge rounded-pill mt-1 fw-semibold"
                                                          style="background: #FEF3C7; color: #92400E; font-size: 0.65rem;">
                                                        ⭐ À la une
                                                    </span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <small class="text-secondary">
                                                    <?= htmlspecialchars(substr(strip_tags($actu['contenu']), 0, 80)) ?>...
                                                </small>
                                            </td>
                                            <td>
                                                <small class="text-secondary">
                                                    <?php if($actu['auteur_prenom'] || $actu['auteur_nom']): ?>
                                                        <?= htmlspecialchars(trim(($actu['auteur_prenom'] ?? '') . ' ' . ($actu['auteur_nom'] ?? ''))) ?>
                                                    <?php else: ?>
                                                        Inconnu
                                                    <?php endif; ?>
                                                </small>
                                            </td>
                                            <td>
                                                <?php if($actu['publie'] == 1): ?>
                                                    <span class="badge rounded-pill fw-semibold"
                                                          style="background: #DCFCE7; color: #166534; font-size: 0.7rem;">
                                                        ✅ Publiée
                                                    </span>
                                                <?php else: ?>
                                                    <span class="badge rounded-pill fw-semibold"
                                                          style="background: #FEE2E2; color: #991B1B; font-size: 0.7rem;">
                                                        📝 Brouillon
                                                    </span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <small class="text-secondary">
                                                    <?= date('d/m/Y H:i', strtotime($actu['date_publication'])) ?>
                                                    <?php if(!empty($actu['date_modification'])): ?>
                                                        <br><span style="font-size: 0.7rem; color: #94A3B8;">
                                                            Modifié : <?= date('d/m/Y H:i', strtotime($actu['date_modification'])) ?>
                                                        </span>
                                                    <?php endif; ?>
                                                </small>
                                            </td>
                                            <td class="text-end">
                                                <div class="d-inline-flex gap-1">
                                                    <button class="btn btn-sm rounded-3"
                                                            style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none;"
                                                            data-bs-toggle="modal"
                                                            data-bs-target="#modifierModal"
                                                            data-id="<?= $actu['id_actualite'] ?>"
                                                            data-titre="<?= htmlspecialchars($actu['titre'], ENT_QUOTES) ?>"
                                                            data-contenu="<?= htmlspecialchars($actu['contenu'], ENT_QUOTES) ?>"
                                                            data-image="<?= htmlspecialchars($actu['image']) ?>"
                                                            data-publie="<?= $actu['publie'] ?>"
                                                            data-important="<?= $actu['important'] ?>"
                                                            title="Modifier">
                                                        <i class="fas fa-edit"></i>
                                                    </button>
                                                    <form method="POST" style="display:inline;">
                                                        <input type="hidden" name="action" value="supprimer_actualite">
                                                        <input type="hidden" name="id_actualite" value="<?= $actu['id_actualite'] ?>">
                                                        <button type="submit" class="btn btn-sm rounded-3"
                                                                style="background: #FEE2E2; color: #DC2626; border: none;"
                                                                onclick="return confirm('Supprimer cette actualité ?')"
                                                                title="Supprimer">
                                                            <i class="fas fa-trash"></i>
                                                        </button>
                                                    </form>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <div class="text-center py-5 text-secondary">
                            <i class="fas fa-newspaper" style="font-size: 3rem; color: #CBD5E1;"></i>
                            <p class="mt-3 mb-3">Aucune actualité pour le moment</p>
                            <button class="btn rounded-pill fw-semibold text-white px-4"
                                    style="background: #0A2540; border: none;"
                                    data-bs-toggle="modal" data-bs-target="#ajouterModal">
                                <i class="fas fa-plus me-1"></i> Ajouter la première actualité
                            </button>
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

<!-- ============================================================ -->
<!-- ===== MODAL AJOUTER ===== -->
<!-- ============================================================ -->
<div class="modal fade" id="ajouterModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 rounded-4 overflow-hidden">
            <div class="modal-header text-white border-0"
                 style="background: linear-gradient(135deg, #0A2540 0%, #1E3A5F 100%);">
                <h5 class="modal-title fw-bold">
                    <i class="fas fa-plus me-2" style="color: #D4AF37;"></i> Ajouter une actualité
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <form method="POST" enctype="multipart/form-data">
                    <input type="hidden" name="action" value="ajouter_actualite">

                    <div class="mb-3">
                        <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                            Titre *
                        </label>
                        <input type="text" name="titre" class="form-control form-control-lg rounded-3"
                               placeholder="Titre de l'actualité" required
                               style="border: 2px solid #E2E8F0;">
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                            Contenu *
                        </label>
                        <textarea name="contenu" id="contenu_ajout" class="form-control" rows="6"
                                  placeholder="Contenu de l'actualité..."></textarea>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                            Image (optionnelle)
                        </label>
                        <input type="file" name="image" class="form-control rounded-3" accept="image/*">
                        <small class="text-secondary">Formats acceptés : JPG, PNG, GIF, WEBP</small>
                    </div>

                    <div class="row">
                        <div class="col-md-6">
                            <div class="form-check mb-3">
                                <input type="checkbox" name="publie" class="form-check-input" id="publie_ajout" checked>
                                <label class="form-check-label" for="publie_ajout">Publier immédiatement</label>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-check mb-3">
                                <input type="checkbox" name="important" class="form-check-input" id="important_ajout">
                                <label class="form-check-label" for="important_ajout">⭐ Mettre à la une</label>
                            </div>
                        </div>
                    </div>

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn rounded-pill fw-semibold px-4 text-white"
                                style="background: #0A2540; border: none;">
                            <i class="fas fa-save me-1"></i> Publier l'actualité
                        </button>
                        <button type="button" class="btn btn-secondary rounded-pill fw-semibold px-4"
                                data-bs-dismiss="modal">
                            Annuler
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- ============================================================ -->
<!-- ===== MODAL MODIFIER ===== -->
<!-- ============================================================ -->
<div class="modal fade" id="modifierModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 rounded-4 overflow-hidden">
            <div class="modal-header text-white border-0"
                 style="background: linear-gradient(135deg, #0A2540 0%, #1E3A5F 100%);">
                <h5 class="modal-title fw-bold">
                    <i class="fas fa-edit me-2" style="color: #D4AF37;"></i> Modifier l'actualité
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <form method="POST" enctype="multipart/form-data">
                    <input type="hidden" name="action" value="modifier_actualite">
                    <input type="hidden" name="id_actualite" id="edit-id">

                    <div class="mb-3">
                        <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                            Titre *
                        </label>
                        <input type="text" name="titre" id="edit-titre" class="form-control form-control-lg rounded-3"
                               required style="border: 2px solid #E2E8F0;">
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                            Contenu *
                        </label>
                        <textarea name="contenu" id="contenu_modif" class="form-control" rows="6"></textarea>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                            Image actuelle
                        </label>
                        <div id="edit-image-preview" class="mb-2"></div>
                        <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                            Changer l'image
                        </label>
                        <input type="file" name="image" class="form-control rounded-3" accept="image/*">
                        <small class="text-secondary">Formats acceptés : JPG, PNG, GIF, WEBP</small>
                    </div>

                    <div class="form-check mb-3">
                        <input type="checkbox" name="supprimer_image" class="form-check-input" id="supprimer_image">
                        <label class="form-check-label text-danger small fw-semibold" for="supprimer_image">
                            <i class="fas fa-trash me-1"></i> Supprimer l'image actuelle
                        </label>
                    </div>

                    <div class="row">
                        <div class="col-md-6">
                            <div class="form-check mb-3">
                                <input type="checkbox" name="publie" class="form-check-input" id="edit-publie">
                                <label class="form-check-label" for="edit-publie">Publiée</label>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-check mb-3">
                                <input type="checkbox" name="important" class="form-check-input" id="edit-important">
                                <label class="form-check-label" for="edit-important">⭐ À la une</label>
                            </div>
                        </div>
                    </div>

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn rounded-pill fw-semibold px-4 text-white"
                                style="background: #0A2540; border: none;">
                            <i class="fas fa-save me-1"></i> Enregistrer
                        </button>
                        <button type="button" class="btn btn-secondary rounded-pill fw-semibold px-4"
                                data-bs-dismiss="modal">
                            Annuler
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- ============================================================ -->
<!-- ===== SCRIPTS ===== -->
<!-- ============================================================ -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
// ===== CKEDITOR 5 =====
let editorAjout, editorModif;

function initEditor(selector, placeholder) {
    const el = document.querySelector(selector);
    if (!el) return Promise.resolve(null);

    return ClassicEditor
        .create(el, {
            toolbar: {
                items: [
                    'heading', '|',
                    'bold', 'italic', 'underline', 'strikethrough', '|',
                    'bulletedList', 'numberedList', '|',
                    'link', 'blockQuote', 'insertTable', '|',
                    'undo', 'redo'
                ]
            },
            heading: {
                options: [
                    { model: 'paragraph', title: 'Paragraphe', class: 'ck-heading_paragraph' },
                    { model: 'heading1', view: 'h1', title: 'Titre 1', class: 'ck-heading_heading1' },
                    { model: 'heading2', view: 'h2', title: 'Titre 2', class: 'ck-heading_heading2' },
                    { model: 'heading3', view: 'h3', title: 'Titre 3', class: 'ck-heading_heading3' }
                ]
            },
            language: 'fr',
            placeholder: placeholder || 'Rédigez votre contenu ici...'
        })
        .then(editor => editor)
        .catch(error => {
            console.error('Erreur CKEditor:', error);
            return null;
        });
}

document.addEventListener('DOMContentLoaded', function() {
    initEditor('#contenu_ajout', 'Rédigez votre contenu ici...').then(editor => {
        editorAjout = editor;
    });
    initEditor('#contenu_modif', 'Rédigez votre contenu ici...').then(editor => {
        editorModif = editor;
    });
});

// ===== MODAL MODIFICATION : pré-remplissage =====
const modifierModal = document.getElementById('modifierModal');
modifierModal?.addEventListener('show.bs.modal', function(event) {
    const button = event.relatedTarget;
    if (!button) return;

    document.getElementById('edit-id').value = button.dataset.id || '';
    document.getElementById('edit-titre').value = button.dataset.titre || '';

    if (editorModif) {
        editorModif.setData(button.dataset.contenu || '');
    }

    const imagePreview = document.getElementById('edit-image-preview');
    const imagePath = button.dataset.image || '';
    if (imagePath) {
        imagePreview.innerHTML = `<img src="uploads/actualites/${imagePath}" style="max-width:150px;max-height:100px;border-radius:8px;object-fit:cover;">`;
    } else {
        imagePreview.innerHTML = '<span class="text-secondary small">Aucune image</span>';
    }

    document.getElementById('edit-publie').checked = button.dataset.publie == '1';
    document.getElementById('edit-important').checked = button.dataset.important == '1';
    document.getElementById('supprimer_image').checked = false;
});

// ===== SYNCHRONISATION AVANT SOUMISSION =====
document.querySelector('#ajouterModal form')?.addEventListener('submit', function() {
    if (editorAjout) {
        document.querySelector('#contenu_ajout').value = editorAjout.getData();
    }
});

document.querySelector('#modifierModal form')?.addEventListener('submit', function() {
    if (editorModif) {
        document.querySelector('#contenu_modif').value = editorModif.getData();
    }
});

// ===== RÉINITIALISATION À LA FERMETURE =====
document.getElementById('ajouterModal')?.addEventListener('hidden.bs.modal', function() {
    if (editorAjout) editorAjout.setData('');
});

document.getElementById('modifierModal')?.addEventListener('hidden.bs.modal', function() {
    if (editorModif) editorModif.setData('');
});
</script>

</body>
</html>