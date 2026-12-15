<?php
// admin_classes.php - Gestion des classes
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
$user_id = $_SESSION['user_id'];

$acces_autorise = false;

// Rôles autorisés à accéder à cette page
$roles_autorises = ['DIRECTEUR_ETUDES', 'PROMOTEUR', 'DG', 'DGA', 'DAF'];

// Cas 1 : Utilisateur standard (table utilisateurs)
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
// Cas 2 : Personnel (table personnel_administratif)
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

// ===== TRAITEMENT DES FORMULAIRES =====
$message = '';
$erreur = '';

// === AJOUTER UNE CLASSE ===
if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action'])) {
    if($_POST['action'] == 'ajouter_classe') {
        $libelle = trim($_POST['libelle']);
        $id_niveau = (int)$_POST['id_niveau'];
        $serie = trim($_POST['serie'] ?? '');
        $id_annee = (int)$_POST['id_annee'];
        $capacite = (int)$_POST['capacite'];
        $statut = $_POST['statut'] ?? 'ACTIVE';
        
        if(empty($libelle) || empty($id_niveau) || empty($id_annee)) {
            $erreur = 'Veuillez remplir tous les champs obligatoires.';
        } else {
            // Vérifier si la classe existe déjà pour cette année
            $stmt = $pdo->prepare("
                SELECT COUNT(*) as total 
                FROM classes 
                WHERE libelle = ? AND id_annee = ?
            ");
            $stmt->execute([$libelle, $id_annee]);
            if($stmt->fetch()['total'] > 0) {
                $erreur = 'Cette classe existe déjà pour cette année scolaire.';
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO classes (libelle, serie, id_niveau, id_annee, capacite, statut)
                    VALUES (?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([$libelle, $serie, $id_niveau, $id_annee, $capacite, $statut]);
                $message = 'Classe ajoutée avec succès !';
            }
        }
    }
    
    // === MODIFIER UNE CLASSE ===
    if($_POST['action'] == 'modifier_classe') {
        $id_classe = (int)$_POST['id_classe'];
        $libelle = trim($_POST['libelle']);
        $id_niveau = (int)$_POST['id_niveau'];
        $serie = trim($_POST['serie'] ?? '');
        $capacite = (int)$_POST['capacite'];
        $statut = $_POST['statut'] ?? 'ACTIVE';
        
        if(empty($libelle) || empty($id_niveau)) {
            $erreur = 'Veuillez remplir tous les champs obligatoires.';
        } else {
            $stmt = $pdo->prepare("
                UPDATE classes 
                SET libelle = ?, serie = ?, id_niveau = ?, capacite = ?, statut = ?
                WHERE id_classe = ?
            ");
            $stmt->execute([$libelle, $serie, $id_niveau, $capacite, $statut, $id_classe]);
            $message = 'Classe modifiée avec succès !';
        }
    }
    
    // === SUPPRIMER UNE CLASSE ===
    if($_POST['action'] == 'supprimer_classe') {
        $id_classe = (int)$_POST['id_classe'];
        
        // Vérifier si la classe a des élèves
        $stmt = $pdo->prepare("
            SELECT COUNT(*) as total 
            FROM inscriptions 
            WHERE id_classe = ? AND id_annee = (SELECT id_annee FROM annees_scolaires WHERE active = 1)
        ");
        $stmt->execute([$id_classe]);
        if($stmt->fetch()['total'] > 0) {
            $erreur = 'Impossible de supprimer cette classe car elle contient des élèves.';
        } else {
            $stmt = $pdo->prepare("DELETE FROM classes WHERE id_classe = ?");
            $stmt->execute([$id_classe]);
            $message = 'Classe supprimée avec succès !';
        }
    }
}

// ===== RÉCUPÉRATION DES DONNÉES =====

// Tous les niveaux (types d'établissement)
$stmt = $pdo->query("SELECT * FROM niveaux ORDER BY libelle");
$niveaux = $stmt->fetchAll();

// Année scolaire active
$stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1");
$annee_active = $stmt->fetch();

// Toutes les années scolaires
$stmt = $pdo->query("SELECT * FROM annees_scolaires ORDER BY libelle DESC");
$annees = $stmt->fetchAll();

// Tous les enseignants (pour statistiques)
$stmt = $pdo->query("
    SELECT * FROM enseignants 
    WHERE actif = 1 
    ORDER BY nom ASC
");
$enseignants = $stmt->fetchAll();

// Toutes les classes avec leurs informations, groupées par type d'établissement
$classes_par_niveau = [];

// Requête principale pour récupérer toutes les classes (SANS frais_scolaire)
$stmt = $pdo->query("
    SELECT c.id_classe, c.libelle, c.serie, c.id_niveau, c.id_annee, c.capacite, c.statut,
           n.libelle as type_etablissement,
           (SELECT COUNT(*) FROM inscriptions i WHERE i.id_classe = c.id_classe AND i.id_annee = c.id_annee) as total_eleves
    FROM classes c
    LEFT JOIN niveaux n ON c.id_niveau = n.id_niveau
    ORDER BY n.libelle, c.libelle
");
$classes = $stmt->fetchAll();

// Organiser les classes par type d'établissement
foreach($classes as $classe) {
    $type = $classe['type_etablissement'] ?? 'Non défini';
    if(!isset($classes_par_niveau[$type])) {
        $classes_par_niveau[$type] = [
            'type' => $type,
            'classes' => []
        ];
    }
    $classes_par_niveau[$type]['classes'][] = $classe;
}

// Messages non lus
$stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE id_destinataire = ? AND lu = 0");
$stmt->execute([$_SESSION['user_id']]);
$non_lus = $stmt->fetch()['total'] ?? 0;

// Statistiques
$total_classes = count($classes);
$total_eleves = 0;
foreach($classes as $classe) {
    $total_eleves += $classe['total_eleves'];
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

$stats = [
    'eleves'       => $total_eleves,
    'classes'      => $total_classes,
    'personnel'    => 0,
    'enseignants'  => count($enseignants),
    'utilisateurs' => 0,
];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestion des classes - Centre Scolaire Henri Asnath</title>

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
            <?php include 'sidebar_admin_content.php'; ?>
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
                        <?= htmlspecialchars($role_nom ?: 'Administrateur') ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <?php include 'sidebar_admin_content.php'; ?>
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
                            <i class="fas fa-school me-2" style="color: #D4AF37;"></i>
                            Gestion des classes
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-calendar-alt me-1" style="color: #D4AF37;"></i>
                            <?= date('d/m/Y') ?>
                            <span class="badge rounded-pill ms-2 fw-semibold"
                                  style="background: rgba(10, 37, 64, 0.08); color: #0A2540;">
                                <span class="d-inline-block rounded-circle me-1" style="width:6px; height:6px; background:#10B981;"></span>
                                <?= htmlspecialchars($annee_active['libelle'] ?? 'Aucune année active') ?>
                            </span>
                        </p>
                    </div>
                </div>

                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <!-- ✅ LIEN DYNAMIQUE SELON LE RÔLE -->
                    <a href="<?= htmlspecialchars($lien_dashboard) ?>"
                       class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: 1px solid rgba(10, 37, 64, 0.15); padding: 8px 18px;">
                        <i class="fas fa-home me-1"></i> Tableau de bord
                    </a>

                    <button class="btn btn-sm rounded-pill fw-semibold text-white"
                            style="background: #0A2540; border: none; padding: 8px 20px;"
                            data-bs-toggle="modal" data-bs-target="#ajouterModal">
                        <i class="fas fa-plus me-1" style="color: #D4AF37;"></i> Ajouter une classe
                    </button>
                </div>
            </div>

            <!-- ===== ALERTES ===== -->
            <?php if(!empty($message)): ?>
                <div class="alert border-0 rounded-3 d-flex align-items-center mb-3"
                     style="background: #DCFCE7; color: #166534; border-left: 4px solid #10B981 !important;">
                    <i class="fas fa-check-circle me-2"></i>
                    <span class="small fw-medium flex-grow-1"><?= htmlspecialchars($message) ?></span>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>
            <?php if(!empty($erreur)): ?>
                <div class="alert border-0 rounded-3 d-flex align-items-center mb-3"
                     style="background: #FEE2E2; color: #991B1B; border-left: 4px solid #DC2626 !important;">
                    <i class="fas fa-exclamation-circle me-2"></i>
                    <span class="small fw-medium flex-grow-1"><?= htmlspecialchars($erreur) ?></span>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <!-- ===== STATISTIQUES ===== -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Classes
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 1.1rem;">
                                <i class="fas fa-school"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;">
                            <?= number_format($total_classes) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Total classes</div>
                    </div>
                </div>

                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Élèves
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.1rem;">
                                <i class="fas fa-users"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #059669; letter-spacing: -0.5px;">
                            <?= number_format($total_eleves) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Élèves inscrits</div>
                    </div>
                </div>

                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Types
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(245, 158, 11, 0.12); color: #D97706; font-size: 1.1rem;">
                                <i class="fas fa-layer-group"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #D97706; letter-spacing: -0.5px;">
                            <?= count($niveaux) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Types d'établissement</div>
                    </div>
                </div>

                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Années
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(139, 92, 246, 0.12); color: #7C3AED; font-size: 1.1rem;">
                                <i class="fas fa-calendar-alt"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #7C3AED; letter-spacing: -0.5px;">
                            <?= count($annees) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Années scolaires</div>
                    </div>
                </div>
            </div>

            <!-- ===== LISTE DES CLASSES PAR ONGLETS ===== -->
            <div class="card border-0 rounded-4 shadow-sm">
                <div class="card-body p-4">

                    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-list me-2" style="color: #D4AF37;"></i>
                            Classes par type d'établissement
                        </h6>
                        <span class="badge rounded-pill fw-semibold"
                              style="background: rgba(10, 37, 64, 0.08); color: #0A2540; padding: 6px 14px;">
                            <?= $total_classes ?> classes
                        </span>
                    </div>

                    <?php if(!empty($classes_par_niveau)): ?>

                        <!-- ===== ONGLETS ===== -->
                        <ul class="nav nav-pills mb-4 flex-wrap gap-2" role="tablist">
                            <?php
                            $first = true;
                            foreach($classes_par_niveau as $type => $data):
                                $classe_count = count($data['classes']);
                                $type_id = str_replace([' ', "'", 'é', 'è', 'à', 'ç'], ['_', '', 'e', 'e', 'a', 'c'], $type);
                            ?>
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link fw-semibold rounded-pill <?= $first ? 'active' : '' ?>"
                                            id="tab-<?= $type_id ?>"
                                            data-bs-toggle="pill"
                                            data-bs-target="#type-<?= $type_id ?>"
                                            type="button"
                                            role="tab"
                                            style="<?= $first
                                                ? 'background: #0A2540; color: white; border: none; padding: 8px 20px;'
                                                : 'background: white; color: #0A2540; border: 1.5px solid rgba(10, 37, 64, 0.15); padding: 8px 20px;' ?>">
                                        <i class="fas fa-layer-group me-1" style="<?= $first ? 'color: #D4AF37;' : 'color: #D4AF37;' ?>"></i>
                                        <?= htmlspecialchars($type) ?>
                                        <span class="badge rounded-pill ms-1"
                                              style="background: <?= $first ? 'rgba(212, 175, 55, 0.25)' : 'rgba(10, 37, 64, 0.08)' ?>;
                                                     color: <?= $first ? '#E8C860' : '#0A2540' ?>;
                                                     font-size: 0.7rem;">
                                            <?= $classe_count ?>
                                        </span>
                                    </button>
                                </li>
                            <?php
                                $first = false;
                            endforeach;
                            ?>
                        </ul>

                        <!-- ===== CONTENU DES ONGLETS ===== -->
                        <div class="tab-content">
                            <?php
                            $first = true;
                            foreach($classes_par_niveau as $type => $data):
                                $classes_du_type = $data['classes'];
                                $type_id = str_replace([' ', "'", 'é', 'è', 'à', 'ç'], ['_', '', 'e', 'e', 'a', 'c'], $type);
                            ?>
                                <div class="tab-pane fade <?= $first ? 'show active' : '' ?>"
                                     id="type-<?= $type_id ?>"
                                     role="tabpanel">

                                    <?php if(!empty($classes_du_type)): ?>
                                        <div class="table-responsive">
                                            <table class="table align-middle mb-0">
                                                <thead>
                                                    <tr class="border-bottom">
                                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Classe</th>
                                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Série</th>
                                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Effectif</th>
                                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Capacité</th>
                                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Statut</th>
                                                        <th class="text-end text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Actions</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <?php foreach($classes_du_type as $classe):
                                                        $effectif = (int)($classe['total_eleves'] ?? 0);
                                                        $capacite = (int)($classe['capacite'] ?? 50);
                                                        $ratio = $capacite > 0 ? $effectif / $capacite : 0;
                                                        $couleur_effectif = $ratio >= 1 ? ['bg' => '#FEE2E2', 'color' => '#991B1B']
                                                                          : ($ratio >= 0.8 ? ['bg' => '#FEF3C7', 'color' => '#92400E']
                                                                          : ['bg' => '#DCFCE7', 'color' => '#166534']);
                                                    ?>
                                                        <tr class="border-bottom">
                                                            <td>
                                                                <strong style="color: #0A2540; font-size: 0.9rem;">
                                                                    <?= htmlspecialchars($classe['libelle']) ?>
                                                                </strong>
                                                            </td>
                                                            <td>
                                                                <?php if(!empty($classe['serie'])): ?>
                                                                    <span class="badge rounded-pill fw-semibold"
                                                                          style="background: #EDE9FE; color: #5B21B6; font-size: 0.7rem; padding: 5px 12px;">
                                                                        <i class="fas fa-tags me-1"></i><?= htmlspecialchars($classe['serie']) ?>
                                                                    </span>
                                                                <?php else: ?>
                                                                    <span class="text-secondary small">—</span>
                                                                <?php endif; ?>
                                                            </td>
                                                            <td>
                                                                <span class="badge rounded-pill fw-semibold"
                                                                      style="background: <?= $couleur_effectif['bg'] ?>;
                                                                             color: <?= $couleur_effectif['color'] ?>;
                                                                             font-size: 0.7rem; padding: 5px 12px;">
                                                                    <?= $effectif ?> élèves
                                                                </span>
                                                            </td>
                                                            <td>
                                                                <span style="color: #0A2540; font-weight: 600;">
                                                                    <?= $capacite ?>
                                                                </span>
                                                            </td>
                                                            <td>
                                                                <span class="badge rounded-pill fw-semibold"
                                                                      style="background: <?= $classe['statut'] === 'ACTIVE' ? '#DCFCE7' : '#F1F5F9' ?>;
                                                                             color: <?= $classe['statut'] === 'ACTIVE' ? '#166534' : '#475569' ?>;
                                                                             font-size: 0.7rem; padding: 5px 12px;">
                                                                    <?= htmlspecialchars($classe['statut'] ?? 'ACTIVE') ?>
                                                                </span>
                                                            </td>
                                                            <td class="text-end">
                                                                <div class="d-inline-flex gap-1">
                                                                    <button class="btn btn-sm rounded-3"
                                                                            style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none;"
                                                                            data-bs-toggle="modal"
                                                                            data-bs-target="#modifierModal"
                                                                            data-id="<?= $classe['id_classe'] ?>"
                                                                            data-libelle="<?= htmlspecialchars($classe['libelle'], ENT_QUOTES) ?>"
                                                                            data-id_niveau="<?= $classe['id_niveau'] ?>"
                                                                            data-serie="<?= htmlspecialchars($classe['serie'] ?? '', ENT_QUOTES) ?>"
                                                                            data-capacite="<?= $capacite ?>"
                                                                            data-statut="<?= htmlspecialchars($classe['statut'] ?? 'ACTIVE', ENT_QUOTES) ?>"
                                                                            title="Modifier">
                                                                        <i class="fas fa-edit"></i>
                                                                    </button>
                                                                    <form method="POST" class="d-inline">
                                                                        <input type="hidden" name="action" value="supprimer_classe">
                                                                        <input type="hidden" name="id_classe" value="<?= $classe['id_classe'] ?>">
                                                                        <button type="submit" class="btn btn-sm rounded-3"
                                                                                style="background: #FEE2E2; color: #DC2626; border: none;"
                                                                                onclick="return confirm('Supprimer cette classe ?');"
                                                                                title="Supprimer">
                                                                            <i class="fas fa-trash-alt"></i>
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
                                        <div class="text-center py-5" style="color: #94A3B8;">
                                            <i class="fas fa-school d-block mb-3" style="font-size: 3rem; color: #CBD5E1;"></i>
                                            <h5 class="fw-bold" style="color: #0A2540;">Aucune classe dans ce type</h5>
                                            <p class="small mb-0">Ajoutez une classe pour ce type d'établissement</p>
                                        </div>
                                    <?php endif; ?>

                                </div>
                            <?php
                                $first = false;
                            endforeach;
                            ?>
                        </div>

                    <?php else: ?>
                        <div class="text-center py-5" style="color: #94A3B8;">
                            <i class="fas fa-school d-block mb-3" style="font-size: 3rem; color: #CBD5E1;"></i>
                            <h5 class="fw-bold" style="color: #0A2540;">Aucune classe enregistrée</h5>
                            <p class="small mb-3">Commencez par ajouter une classe</p>
                            <button class="btn rounded-pill fw-semibold text-white px-4"
                                    style="background: #0A2540; border: none;"
                                    data-bs-toggle="modal" data-bs-target="#ajouterModal">
                                <i class="fas fa-plus me-1" style="color: #D4AF37;"></i> Ajouter une classe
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
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 rounded-4 overflow-hidden">

            <div class="modal-header text-white border-0"
                 style="background: linear-gradient(135deg, #0A2540 0%, #1E3A5F 100%);">
                <h5 class="modal-title fw-bold">
                    <i class="fas fa-plus me-2" style="color: #D4AF37;"></i> Ajouter une classe
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>

            <div class="modal-body p-4">
                <form method="POST">
                    <input type="hidden" name="action" value="ajouter_classe">

                    <div class="mb-3">
                        <label class="form-label fw-semibold small text-uppercase"
                               style="color: #0A2540; font-size: 0.75rem; letter-spacing: 0.04em;">
                            <i class="fas fa-layer-group me-1" style="color: #D4AF37;"></i>Type d'établissement <span class="text-danger">*</span>
                        </label>
                        <select name="id_niveau" id="ajout_id_niveau" class="form-select rounded-3" required
                                style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                            <option value="">-- Sélectionner --</option>
                            <?php foreach($niveaux as $niveau): ?>
                                <option value="<?= $niveau['id_niveau'] ?>"><?= htmlspecialchars($niveau['libelle']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-3 d-none" id="ajout_serie_container">
                        <label class="form-label fw-semibold small text-uppercase"
                               style="color: #0A2540; font-size: 0.75rem; letter-spacing: 0.04em;">
                            <i class="fas fa-tags me-1" style="color: #D4AF37;"></i>Série
                        </label>
                        <input type="text" name="serie" id="ajout_serie" class="form-control rounded-3"
                               placeholder="Ex: C, A4, F3, F4..."
                               style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                        <small class="text-secondary">Laissez vide pour le tronc commun</small>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-semibold small text-uppercase"
                               style="color: #0A2540; font-size: 0.75rem; letter-spacing: 0.04em;">
                            <i class="fas fa-school me-1" style="color: #D4AF37;"></i>Nom de la classe <span class="text-danger">*</span>
                        </label>
                        <input type="text" name="libelle" class="form-control rounded-3"
                               placeholder="Ex: Seconde A, 1ère C-A, Tle F4-A..."
                               required
                               style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-semibold small text-uppercase"
                               style="color: #0A2540; font-size: 0.75rem; letter-spacing: 0.04em;">
                            <i class="fas fa-calendar me-1" style="color: #D4AF37;"></i>Année scolaire
                        </label>
                        <select name="id_annee" class="form-select rounded-3" required
                                style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                            <?php foreach($annees as $annee): ?>
                                <option value="<?= $annee['id_annee'] ?>" <?= $annee['active'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($annee['libelle']) ?> <?= $annee['active'] ? '(Active)' : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-semibold small text-uppercase"
                               style="color: #0A2540; font-size: 0.75rem; letter-spacing: 0.04em;">
                            <i class="fas fa-users me-1" style="color: #D4AF37;"></i>Capacité
                        </label>
                        <input type="number" name="capacite" class="form-control rounded-3" value="30"
                               style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-semibold small text-uppercase"
                               style="color: #0A2540; font-size: 0.75rem; letter-spacing: 0.04em;">
                            <i class="fas fa-info-circle me-1" style="color: #D4AF37;"></i>Statut
                        </label>
                        <select name="statut" class="form-select rounded-3"
                                style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                            <option value="ACTIVE">ACTIVE</option>
                            <option value="INACTIVE">INACTIVE</option>
                        </select>
                    </div>

                    <button type="submit" class="btn w-100 rounded-3 fw-bold text-white"
                            style="background: #0A2540; border: none; padding: 14px;">
                        <i class="fas fa-save me-2" style="color: #D4AF37;"></i>Ajouter la classe
                    </button>
                </form>
            </div>

        </div>
    </div>
</div>

<!-- ============================================================ -->
<!-- ===== MODAL MODIFIER ===== -->
<!-- ============================================================ -->
<div class="modal fade" id="modifierModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 rounded-4 overflow-hidden">

            <div class="modal-header text-white border-0"
                 style="background: linear-gradient(135deg, #0A2540 0%, #1E3A5F 100%);">
                <h5 class="modal-title fw-bold">
                    <i class="fas fa-edit me-2" style="color: #D4AF37;"></i> Modifier la classe
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>

            <div class="modal-body p-4">
                <form method="POST">
                    <input type="hidden" name="action" value="modifier_classe">
                    <input type="hidden" name="id_classe" id="edit-id">

                    <div class="mb-3">
                        <label class="form-label fw-semibold small text-uppercase"
                               style="color: #0A2540; font-size: 0.75rem; letter-spacing: 0.04em;">
                            <i class="fas fa-layer-group me-1" style="color: #D4AF37;"></i>Type d'établissement <span class="text-danger">*</span>
                        </label>
                        <select name="id_niveau" id="edit-id_niveau" class="form-select rounded-3" required
                                style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                            <option value="">-- Sélectionner --</option>
                            <?php foreach($niveaux as $niveau): ?>
                                <option value="<?= $niveau['id_niveau'] ?>"><?= htmlspecialchars($niveau['libelle']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-3 d-none" id="edit_serie_container">
                        <label class="form-label fw-semibold small text-uppercase"
                               style="color: #0A2540; font-size: 0.75rem; letter-spacing: 0.04em;">
                            <i class="fas fa-tags me-1" style="color: #D4AF37;"></i>Série
                        </label>
                        <input type="text" name="serie" id="edit-serie" class="form-control rounded-3"
                               placeholder="Ex: C, A4, F3, F4..."
                               style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                        <small class="text-secondary">Laissez vide pour le tronc commun</small>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-semibold small text-uppercase"
                               style="color: #0A2540; font-size: 0.75rem; letter-spacing: 0.04em;">
                            <i class="fas fa-school me-1" style="color: #D4AF37;"></i>Nom de la classe <span class="text-danger">*</span>
                        </label>
                        <input type="text" name="libelle" id="edit-libelle" class="form-control rounded-3" required
                               style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-semibold small text-uppercase"
                               style="color: #0A2540; font-size: 0.75rem; letter-spacing: 0.04em;">
                            <i class="fas fa-users me-1" style="color: #D4AF37;"></i>Capacité
                        </label>
                        <input type="number" name="capacite" id="edit-capacite" class="form-control rounded-3"
                               style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-semibold small text-uppercase"
                               style="color: #0A2540; font-size: 0.75rem; letter-spacing: 0.04em;">
                            <i class="fas fa-info-circle me-1" style="color: #D4AF37;"></i>Statut
                        </label>
                        <select name="statut" id="edit-statut" class="form-select rounded-3"
                                style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                            <option value="ACTIVE">ACTIVE</option>
                            <option value="INACTIVE">INACTIVE</option>
                        </select>
                    </div>

                    <button type="submit" class="btn w-100 rounded-3 fw-bold text-white"
                            style="background: #0A2540; border: none; padding: 14px;">
                        <i class="fas fa-save me-2" style="color: #D4AF37;"></i>Enregistrer les modifications
                    </button>
                </form>
            </div>

        </div>
    </div>
</div>

<!-- ===== BOOTSTRAP JS ===== -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
// ===== AFFICHER/MASQUER LE CHAMP SÉRIE (AJOUT) =====
document.getElementById('ajout_id_niveau')?.addEventListener('change', function() {
    const selectedOption = this.options[this.selectedIndex];
    const libelle = selectedOption.textContent.trim();
    const container = document.getElementById('ajout_serie_container');

    if (libelle === 'Lycée Général' || libelle === 'Lycée Technique') {
        container.classList.remove('d-none');
    } else {
        container.classList.add('d-none');
        document.getElementById('ajout_serie').value = '';
    }
});

// ===== AFFICHER/MASQUER LE CHAMP SÉRIE (MODIFICATION) =====
document.getElementById('edit-id_niveau')?.addEventListener('change', function() {
    const selectedOption = this.options[this.selectedIndex];
    const libelle = selectedOption.textContent.trim();
    const container = document.getElementById('edit_serie_container');

    if (libelle === 'Lycée Général' || libelle === 'Lycée Technique') {
        container.classList.remove('d-none');
    } else {
        container.classList.add('d-none');
        document.getElementById('edit-serie').value = '';
    }
});

// ===== MODAL MODIFICATION : PRÉ-REMPLISSAGE =====
const modifierModal = document.getElementById('modifierModal');
modifierModal?.addEventListener('show.bs.modal', function(event) {
    const button = event.relatedTarget;
    if (!button) return;

    document.getElementById('edit-id').value = button.dataset.id;
    document.getElementById('edit-libelle').value = button.dataset.libelle;
    document.getElementById('edit-id_niveau').value = button.dataset.id_niveau;
    document.getElementById('edit-serie').value = button.dataset.serie || '';
    document.getElementById('edit-capacite').value = button.dataset.capacite || 50;
    document.getElementById('edit-statut').value = button.dataset.statut || 'ACTIVE';

    // Déclencher l'événement pour afficher/masquer la série
    const eventChange = new Event('change');
    document.getElementById('edit-id_niveau').dispatchEvent(eventChange);
});

// ===== PERSISTANCE DE L'ONGLET ACTIF =====
document.querySelectorAll('.nav-pills .nav-link').forEach(tab => {
    tab.addEventListener('shown.bs.tab', function(e) {
        sessionStorage.setItem('activeTabClasses', this.id);
    });
});

const activeTabId = sessionStorage.getItem('activeTabClasses');
if (activeTabId) {
    const tabToActivate = document.getElementById(activeTabId);
    if (tabToActivate) {
        const tabInstance = new bootstrap.Tab(tabToActivate);
        tabInstance.show();
    }
}
</script>

</body>
</html>