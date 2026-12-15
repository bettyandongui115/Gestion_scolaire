<?php
// gestion_responsables.php - Gestion des responsables pédagogiques par type d'établissement
session_start();

if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// ===== DÉTERMINER LE TYPE D'UTILISATEUR =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$user_id = $_SESSION['user_id'];

$acces_autorise = false;
$roles_autorises = ['DIRECTEUR_ETUDES', 'PROMOTEUR', 'DG', 'DGA'];
$role_nom = '';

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
    }
} elseif($type_utilisateur == 'personnel') {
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
    }
}

if(!$acces_autorise) {
    header('Location: acces_refuse.php');
    exit;
}

// ===== RÉCUPÉRER LES INFOS UTILISATEUR =====
if($type_utilisateur == 'utilisateur') {
    $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ?");
} else {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ?");
}
$stmt->execute([$user_id]);
$user = $stmt->fetch() ?: [];

// ===== VÉRIFICATION DE LA COLONNE TYPE_ETABLISSEMENT =====
$type_column_exists = false;
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM personnel_administratif LIKE 'type_etablissement'");
    $type_column_exists = $stmt->rowCount() > 0;
} catch(PDOException $e) {
    $type_column_exists = false;
}

if(!$type_column_exists) {
    try {
        $pdo->exec("ALTER TABLE personnel_administratif ADD COLUMN type_etablissement VARCHAR(50) DEFAULT NULL COMMENT 'Type d\'établissement responsable'");
        $type_column_exists = true;
    } catch(PDOException $e) {
        // Continuer sans la colonne
    }
}

// ===== TRAITEMENT DES FORMULAIRES =====
$message = '';
$erreur = '';

if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action'])) {
    if($_POST['action'] == 'ajouter_responsable') {
        $id_personnel = (int)$_POST['id_personnel'];
        $type_etablissement = trim($_POST['type_etablissement']);
        
        if(empty($id_personnel) || empty($type_etablissement)) {
            $erreur = 'Veuillez remplir tous les champs obligatoires.';
        } else {
            try {
                if($type_column_exists) {
                    $stmt = $pdo->prepare("
                        SELECT id_personnel 
                        FROM personnel_administratif 
                        WHERE type_etablissement = ? AND actif = 1
                    ");
                    $stmt->execute([$type_etablissement]);
                    $ancien_responsable = $stmt->fetch();
                    
                    if($ancien_responsable) {
                        $stmt = $pdo->prepare("
                            UPDATE personnel_administratif 
                            SET type_etablissement = NULL
                            WHERE type_etablissement = ? AND actif = 1
                        ");
                        $stmt->execute([$type_etablissement]);
                    }
                    
                    $stmt = $pdo->prepare("
                        UPDATE personnel_administratif 
                        SET type_etablissement = ? 
                        WHERE id_personnel = ? AND actif = 1
                    ");
                    $stmt->execute([$type_etablissement, $id_personnel]);
                } else {
                    $pdo->exec("CREATE TABLE IF NOT EXISTS responsables_types (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        id_personnel INT NOT NULL,
                        type_etablissement VARCHAR(50) NOT NULL,
                        date_affectation DATE DEFAULT CURRENT_DATE,
                        actif TINYINT(1) DEFAULT 1,
                        FOREIGN KEY (id_personnel) REFERENCES personnel_administratif(id_personnel)
                    )");
                    
                    $stmt = $pdo->prepare("UPDATE responsables_types SET actif = 0 WHERE type_etablissement = ?");
                    $stmt->execute([$type_etablissement]);
                    
                    $stmt = $pdo->prepare("INSERT INTO responsables_types (id_personnel, type_etablissement) VALUES (?, ?)");
                    $stmt->execute([$id_personnel, $type_etablissement]);
                }
                
                $message = 'Responsable pédagogique affecté avec succès !';
            } catch(PDOException $e) {
                error_log('[gestion_responsables] ajouter : ' . $e->getMessage());
                $erreur = 'Une erreur est survenue lors de l\'affectation.';
            }
        }
    }
    
    if($_POST['action'] == 'supprimer_responsable') {
        $id_personnel = (int)$_POST['id_personnel'];
        
        try {
            if($type_column_exists) {
                $stmt = $pdo->prepare("
                    UPDATE personnel_administratif 
                    SET type_etablissement = NULL 
                    WHERE id_personnel = ? AND actif = 1
                ");
                $stmt->execute([$id_personnel]);
            } else {
                $stmt = $pdo->prepare("UPDATE responsables_types SET actif = 0 WHERE id_personnel = ?");
                $stmt->execute([$id_personnel]);
            }
            
            $message = 'Responsable pédagogique retiré avec succès !';
        } catch(PDOException $e) {
            error_log('[gestion_responsables] supprimer : ' . $e->getMessage());
            $erreur = 'Une erreur est survenue lors de la suppression.';
        }
    }
}

// ===== RÉCUPÉRER LES DONNÉES =====
$types_etablissement = [];
$stmt = $pdo->query("SELECT * FROM niveaux ORDER BY libelle");
while($row = $stmt->fetch()) {
    $types_etablissement[] = $row['libelle'];
}

$stmt = $pdo->query("
    SELECT p.id_personnel, p.nom, p.prenom, p.fonction, p.type_etablissement, r.nom_role
    FROM personnel_administratif p
    LEFT JOIN roles r ON p.id_role = r.id_role
    WHERE p.actif = 1
    ORDER BY p.nom, p.prenom
");
$personnel = $stmt->fetchAll();

if($type_column_exists) {
    $stmt = $pdo->query("
        SELECT p.id_personnel, p.nom, p.prenom, p.fonction, p.type_etablissement
        FROM personnel_administratif p
        WHERE p.type_etablissement IS NOT NULL AND p.type_etablissement != '' AND p.actif = 1
        ORDER BY p.type_etablissement
    ");
    $responsables_actifs = $stmt->fetchAll();
} else {
    $stmt = $pdo->query("
        SELECT p.id_personnel, p.nom, p.prenom, p.fonction, rt.type_etablissement
        FROM responsables_types rt
        JOIN personnel_administratif p ON rt.id_personnel = p.id_personnel
        WHERE rt.actif = 1 AND p.actif = 1
        ORDER BY rt.type_etablissement
    ");
    $responsables_actifs = $stmt->fetchAll();
}

$stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1");
$annee_active = $stmt->fetch();

$stats = [];
foreach($types_etablissement as $type) {
    if($type_column_exists) {
        $stmt = $pdo->prepare("
            SELECT COUNT(*) as total 
            FROM personnel_administratif 
            WHERE type_etablissement = ? AND actif = 1
        ");
        $stmt->execute([$type]);
        $stats[$type] = $stmt->fetch()['total'];
    } else {
        $stmt = $pdo->prepare("
            SELECT COUNT(*) as total 
            FROM responsables_types rt
            JOIN personnel_administratif p ON rt.id_personnel = p.id_personnel
            WHERE rt.type_etablissement = ? AND rt.actif = 1 AND p.actif = 1
        ");
        $stmt->execute([$type]);
        $stats[$type] = $stmt->fetch()['total'];
    }
}

$stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE id_destinataire = ? AND lu = 0");
$stmt->execute([$_SESSION['user_id']]);
$non_lus = $stmt->fetch()['total'] ?? 0;

// Couleurs associées à chaque type
$type_colors = [
    'Crèche'          => ['icon' => 'fa-baby',       'badge_bg' => '#FCE7F3', 'badge_color' => '#9F1239'],
    'Préscolaire'     => ['icon' => 'fa-child',      'badge_bg' => '#EDE9FE', 'badge_color' => '#5B21B6'],
    'Primaire'        => ['icon' => 'fa-book-reader','badge_bg' => '#DBEAFE', 'badge_color' => '#1E40AF'],
    'Collège'         => ['icon' => 'fa-university', 'badge_bg' => '#DCFCE7', 'badge_color' => '#166534'],
    'Lycée Général'   => ['icon' => 'fa-school',     'badge_bg' => '#FEF3C7', 'badge_color' => '#92400E'],
    'Lycée Technique' => ['icon' => 'fa-tools',      'badge_bg' => '#F1F5F9', 'badge_color' => '#475569'],
];

$user_prenom = $user['prenom'] ?? $_SESSION['prenom'] ?? 'Utilisateur';
$user_nom    = $user['nom']    ?? $_SESSION['nom']    ?? '';
$user_initiales = strtoupper(substr($user_prenom, 0, 1) . substr($user_nom, 0, 1));

// Pour l'affichage : responsabilités déjà attribuées (par id_personnel)
$types_par_personnel = [];
foreach($responsables_actifs as $resp) {
    $types_par_personnel[(int)$resp['id_personnel']] = $resp['type_etablissement'] ?? '';
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestion des Responsables Pédagogiques</title>

    <!-- ===== BOOTSTRAP 5 ===== -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <!-- ===== FONT AWESOME ===== -->
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">

    <!-- ===== GOOGLE FONTS ===== -->
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        .fw-black { font-weight: 900 !important; }
        .min-w-0  { min-width: 0 !important; }

        @media (min-width: 992px) { main { margin-left: 260px !important; } }

        /* Badges type établissement */
        .badge-type { display: inline-flex; align-items: center; gap: 6px; padding: 6px 14px; border-radius: 20px; font-weight: 600; font-size: 0.8rem; }

        /* Personne sélectionnée (déjà responsable) */
        .selected-personnel { background-color: #DCFCE7 !important; font-weight: 600; }
    </style>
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
                <p class="text-uppercase fw-bold mb-2 px-2 mt-2" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Menu principal</p>
                <a href="admin_directeur_etudes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
                <a href="liste_eleves.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-users" style="width: 20px; text-align: center;"></i> Élèves</a>
                <a href="admin_classes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-school" style="width: 20px; text-align: center;"></i> Classes</a>
                <a href="admin_matieres.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-book" style="width: 20px; text-align: center;"></i> Matières</a>
                <a href="admin_competences.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-tasks" style="width: 20px; text-align: center;"></i> Compétences</a>

                <p class="text-uppercase fw-bold mb-2 px-2 mt-4" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Enseignants</p>
                <a href="liste_enseignants.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-chalkboard-teacher" style="width: 20px; text-align: center;"></i> Gestion</a>
                <a href="conception_emploi.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-calendar-check" style="width: 20px; text-align: center;"></i> Planning</a>

                <p class="text-uppercase fw-bold mb-2 px-2 mt-4" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Responsables</p>
                <a href="gestion_responsables.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-user-tie" style="width: 20px; text-align: center;"></i> Responsables cycles</a>

                <p class="text-uppercase fw-bold mb-2 px-2 mt-4" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Messagerie</p>
                <a href="admin_messagerie.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-envelope" style="width: 20px; text-align: center;"></i>
                    <span class="flex-grow-1">Messagerie</span>
                    <?php if($non_lus > 0): ?>
                        <span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;"><?= (int)$non_lus ?></span>
                    <?php endif; ?>
                </a>

                <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mt-4 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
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
                        <?= htmlspecialchars(str_replace('_', ' ', $role_nom ?: 'Directeur des études')) ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <p class="text-uppercase fw-bold mb-2 px-2 mt-2" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Menu principal</p>
            <a href="admin_directeur_etudes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
            <a href="liste_eleves.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-users" style="width: 20px; text-align: center;"></i> Élèves</a>
            <a href="admin_classes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-school" style="width: 20px; text-align: center;"></i> Classes</a>
            <a href="admin_matieres.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-book" style="width: 20px; text-align: center;"></i> Matières</a>
            <a href="admin_competences.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-tasks" style="width: 20px; text-align: center;"></i> Compétences</a>

            <p class="text-uppercase fw-bold mb-2 px-2 mt-4" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Enseignants</p>
            <a href="liste_enseignants.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-chalkboard-teacher" style="width: 20px; text-align: center;"></i> Gestion</a>
            <a href="conception_emploi.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-calendar-check" style="width: 20px; text-align: center;"></i> Planning</a>

            <p class="text-uppercase fw-bold mb-2 px-2 mt-4" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Responsables</p>
            <a href="gestion_responsables.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-user-tie" style="width: 20px; text-align: center;"></i> Responsables cycles</a>

            <p class="text-uppercase fw-bold mb-2 px-2 mt-4" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Messagerie</p>
            <a href="admin_messagerie.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-envelope" style="width: 20px; text-align: center;"></i>
                <span class="flex-grow-1">Messagerie</span>
                <?php if($non_lus > 0): ?>
                    <span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;"><?= (int)$non_lus ?></span>
                <?php endif; ?>
            </a>
        </nav>

        <div class="p-3 border-top border-white border-opacity-10">
            <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
        </div>
    </aside>

    <!-- ============================================================ -->
    <!-- ===== CONTENU PRINCIPAL ===== -->
    <!-- ============================================================ -->
    <main class="flex-grow-1" style="min-width: 0;">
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
                            <i class="fas fa-user-tie me-2" style="color: #D4AF37;"></i>
                            Gestion des Responsables Pédagogiques
                        </h4>
                        <p class="text-secondary small mb-0">
                            Attribution des responsables pédagogiques par type d'établissement
                        </p>
                    </div>
                </div>

                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <span class="badge rounded-pill fw-semibold"
                          style="background: rgba(10, 37, 64, 0.08); color: #0A2540; padding: 8px 16px;">
                        <i class="fas fa-calendar-alt me-1" style="color: #D4AF37;"></i>
                        <?= htmlspecialchars($annee_active['libelle'] ?? 'Aucune année active') ?>
                    </span>
                    <a href="logout.php" class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(220, 38, 38, 0.08); color: #DC2626; border: 1px solid rgba(220, 38, 38, 0.15); padding: 8px 18px;">
                        <i class="fas fa-sign-out-alt me-1"></i> Déconnexion
                    </a>
                </div>
            </div>

            <!-- ===== MESSAGES ===== -->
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

            <!-- ===== INFO ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4"
                 style="background: #EBF4FF; border-left: 4px solid #4A6CF7 !important;">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-2" style="color: #0A2540;">
                        <i class="fas fa-info-circle me-2" style="color: #4A6CF7;"></i>
                        Information importante
                    </h6>
                    <div class="small" style="color: #1e293b; line-height: 1.7;">
                        Les responsables pédagogiques sont sélectionnés parmi le personnel administratif de l'établissement.
                        Chaque type d'établissement (Crèche, Préscolaire, Primaire, Collège, Lycée Général, Lycée Technique)
                        peut avoir un responsable désigné. Le responsable supervise les enseignants de son type et valide
                        les notes avant leur officialisation.
                    </div>
                </div>
            </div>

            <!-- ===== VUE D'ENSEMBLE DES TYPES ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                        <i class="fas fa-th-large me-2" style="color: #D4AF37;"></i>
                        Vue d'ensemble des types d'établissement
                    </h6>

                    <div class="row g-3">
                        <?php foreach($types_etablissement as $type):
                            $responsable_type = null;
                            foreach($responsables_actifs as $resp) {
                                if(isset($resp['type_etablissement']) && $resp['type_etablissement'] === $type) {
                                    $responsable_type = $resp;
                                    break;
                                }
                            }
                            $info = $type_colors[$type] ?? ['icon' => 'fa-building', 'badge_bg' => '#F1F5F9', 'badge_color' => '#475569'];
                        ?>
                        <div class="col-md-4 col-6">
                            <div class="p-3 rounded-4 h-100 text-center" style="background: #F8FAFC; border: 1px solid #E2E8F0;">
                                <div class="d-flex justify-content-center mb-2">
                                    <div class="d-flex align-items-center justify-content-center rounded-3"
                                         style="width: 48px; height: 48px; background: <?= $info['badge_bg'] ?>; color: <?= $info['badge_color'] ?>; font-size: 1.4rem;">
                                        <i class="fas <?= $info['icon'] ?>"></i>
                                    </div>
                                </div>
                                <div class="fw-bold mb-2" style="color: #0A2540; font-size: 0.95rem;">
                                    <?= htmlspecialchars($type) ?>
                                </div>
                                <div class="small">
                                    <?php if($responsable_type): ?>
                                        <span class="d-inline-block rounded-circle me-1" style="width: 8px; height: 8px; background: #10B981; vertical-align: middle;"></span>
                                        <span style="color: #0A2540; font-weight: 600;">
                                            <?= htmlspecialchars($responsable_type['prenom'] . ' ' . $responsable_type['nom']) ?>
                                        </span>
                                        <div class="text-secondary" style="font-size: 0.75rem;">
                                            <?= htmlspecialchars($responsable_type['fonction']) ?>
                                        </div>
                                    <?php else: ?>
                                        <span class="d-inline-block rounded-circle me-1" style="width: 8px; height: 8px; background: #DC2626; vertical-align: middle;"></span>
                                        <span class="text-secondary">Aucun responsable</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <!-- ===== FORMULAIRE D'AFFECTATION ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                        <i class="fas fa-user-plus me-2" style="color: #D4AF37;"></i>
                        Affecter un responsable pédagogique
                    </h6>

                    <form method="POST">
                        <input type="hidden" name="action" value="ajouter_responsable">

                        <div class="row g-3 align-items-end">
                            <div class="col-md-5">
                                <label class="form-label fw-semibold small">Personnel <span class="text-danger">*</span></label>
                                <select name="id_personnel" class="form-select rounded-3 border-0 shadow-sm"
                                        style="padding: 10px 14px; background: #F8FAFC;" required>
                                    <option value="">-- Sélectionner un membre du personnel --</option>
                                    <?php foreach($personnel as $pers):
                                        $est_responsable = isset($types_par_personnel[(int)$pers['id_personnel']]);
                                        $type_responsable = $est_responsable ? $types_par_personnel[(int)$pers['id_personnel']] : '';
                                    ?>
                                    <option value="<?= $pers['id_personnel'] ?>" <?= ($est_responsable ? 'class="selected-personnel"' : '') ?>>
                                        <?= htmlspecialchars($pers['nom'] . ' ' . $pers['prenom']) ?>
                                        (<?= htmlspecialchars($pers['fonction']) ?>)
                                        <?= ($est_responsable ? ' — Responsable ' . htmlspecialchars($type_responsable) : '') ?>
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                                <small class="text-secondary d-block mt-1" style="font-size: 0.75rem;">
                                    Les membres déjà responsables d'un type sont surlignés en vert.
                                </small>
                            </div>

                            <div class="col-md-4">
                                <label class="form-label fw-semibold small">Type d'établissement <span class="text-danger">*</span></label>
                                <select name="type_etablissement" class="form-select rounded-3 border-0 shadow-sm"
                                        style="padding: 10px 14px; background: #F8FAFC;" required>
                                    <option value="">-- Sélectionner un type --</option>
                                    <?php foreach($types_etablissement as $type): ?>
                                    <option value="<?= htmlspecialchars($type) ?>"><?= htmlspecialchars($type) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="col-md-3">
                                <button type="submit" class="btn w-100 rounded-pill fw-semibold"
                                        style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 12px 24px;">
                                    <i class="fas fa-plus me-1"></i> Affecter
                                </button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>

            <!-- ===== LISTE DES RESPONSABLES ACTIFS ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-users me-2" style="color: #D4AF37;"></i>
                            Responsables actifs par type
                        </h6>
                        <span class="badge rounded-pill fw-semibold"
                              style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.75rem; padding: 6px 14px;">
                            <?= count($responsables_actifs) ?>
                        </span>
                    </div>

                    <?php if(count($responsables_actifs) > 0): ?>
                        <?php foreach($responsables_actifs as $responsable):
                            $type_responsable = $responsable['type_etablissement'] ?? '';
                            $info = $type_colors[$type_responsable] ?? ['icon' => 'fa-building', 'badge_bg' => '#F1F5F9', 'badge_color' => '#475569'];
                        ?>
                        <div class="p-3 rounded-4 mb-3"
                             style="background: #F8FAFC; border-left: 4px solid #D4AF37;">
                            <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                                <span class="badge-type" style="background: <?= $info['badge_bg'] ?>; color: <?= $info['badge_color'] ?>;">
                                    <i class="fas <?= $info['icon'] ?>"></i>
                                    <?= htmlspecialchars($type_responsable) ?>
                                </span>
                                <span class="badge rounded-pill fw-semibold"
                                      style="background: #DCFCE7; color: #166534; font-size: 0.7rem; padding: 5px 12px;">
                                    <i class="fas fa-check-circle me-1"></i> Actif
                                </span>
                            </div>
                            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                                <div>
                                    <strong style="color: #0A2540;"><?= htmlspecialchars($responsable['prenom'] . ' ' . $responsable['nom']) ?></strong>
                                    <div class="text-secondary small"><?= htmlspecialchars($responsable['fonction']) ?></div>
                                </div>
                                <form method="POST" style="display: inline;"
                                      onsubmit="return confirm('Retirer ce responsable de son type ?');">
                                    <input type="hidden" name="action" value="supprimer_responsable">
                                    <input type="hidden" name="id_personnel" value="<?= $responsable['id_personnel'] ?>">
                                    <button type="submit" class="btn btn-sm rounded-pill fw-semibold"
                                            style="background: #FEE2E2; color: #991B1B; border: none; padding: 6px 14px;">
                                        <i class="fas fa-user-slash me-1"></i> Retirer
                                    </button>
                                </form>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="text-center py-4 text-secondary">
                            <i class="fas fa-users" style="font-size: 2rem; color: #CBD5E1;"></i>
                            <p class="mt-2 mb-0 small fw-semibold">Aucun responsable pédagogique actif</p>
                            <small>Affectez un responsable en utilisant le formulaire ci-dessus.</small>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- ===== STATISTIQUES ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                        <i class="fas fa-chart-pie me-2" style="color: #D4AF37;"></i>
                        Statistiques par type d'établissement
                    </h6>

                    <div class="row g-3">
                        <?php foreach($types_etablissement as $type):
                            $info = $type_colors[$type] ?? ['icon' => 'fa-building', 'badge_bg' => '#F1F5F9', 'badge_color' => '#475569'];
                        ?>
                        <div class="col-md-3 col-6">
                            <div class="p-3 rounded-4 text-center h-100"
                                 style="background: #F8FAFC; border-top: 3px solid #D4AF37;">
                                <div class="fw-black" style="font-size: 1.8rem; color: #0A2540;">
                                    <?= (int)($stats[$type] ?? 0) ?>
                                </div>
                                <div class="small text-secondary fw-semibold">
                                    <i class="fas <?= $info['icon'] ?> me-1" style="color: <?= $info['badge_color'] ?>;"></i>
                                    <?= htmlspecialchars($type) ?>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <!-- ===== FOOTER ===== -->
            <div class="text-center text-secondary py-4 mt-4 border-top">
                <small>&copy; <?= date('Y') ?> Centre Scolaire Henri Asnath — Tous droits réservés</small>
            </div>

        </div>
    </main>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>