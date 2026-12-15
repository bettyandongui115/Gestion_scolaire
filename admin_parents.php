<?php
// admin_liste_parents.php - Liste des parents
session_start();

// Vérifier si l'utilisateur est connecté
if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

$user_id = (int)$_SESSION['user_id'];
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';

// Rôles autorisés
$roles_autorises = ['DAF', 'DG', 'DGA', 'PROMOTEUR', 'DIRECTEUR_ETUDES'];

// Vérifier l'accès
if(!in_array($role_nom, $roles_autorises)) {
    header('Location: acces_refuse.php');
    exit;
}

// Récupérer les informations de l'utilisateur connecté
if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ? LIMIT 1");
} else {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ? AND actif = 1 LIMIT 1");
}
$stmt->execute([$user_id]);
$user = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

// ===== VARIABLES SIDEBAR =====
$sidebar_prenom    = $_SESSION['prenom'] ?? ($user['prenom'] ?? '');
$sidebar_nom       = $_SESSION['nom']    ?? ($user['nom']    ?? '');
$sidebar_initiales = strtoupper(substr($sidebar_prenom, 0, 1) . substr($sidebar_nom, 0, 1));
$sidebar_fullname  = trim($sidebar_prenom . ' ' . $sidebar_nom);

// Libellé lisible du rôle
$role_libelle = ucwords(strtolower(str_replace('_', ' ', $role_nom)));

// ===== FONCTION : LIEN TABLEAU DE BORD SELON LE RÔLE =====
function lienTableauDeBord(string $role_nom): string {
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

// ===== FONCTION DE GÉNÉRATION DE MATRICULE =====
function generateMatriculeParent($pdo) {
    do {
        $random = str_pad((string) random_int(0, 999), 3, '0', STR_PAD_LEFT);
        $matricule = 'PAR' . $random;

        $stmt = $pdo->prepare("SELECT COUNT(*) FROM parents_tuteurs WHERE matricule = ?");
        $stmt->execute([$matricule]);
    } while ((int)$stmt->fetchColumn() > 0);

    return $matricule;
}

// ===== AJOUT D'UN PARENT =====
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_parent') {
    $nom = trim($_POST['nom'] ?? '');
    $prenom = trim($_POST['prenom'] ?? '');
    $telephone = trim($_POST['telephone'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $profession = trim($_POST['profession'] ?? '');
    $identifiant = strtolower($prenom . '.' . $nom);
    $mot_de_passe = md5('password123');
    $id_role = 4; // ID du rôle parent

    // Force le mot de passe par défaut pour les parents, même si la colonne est nulle.
    $mot_de_passe = md5('password123');

    try {
        // Insertion directe dans parents_tuteurs
        $stmt = $pdo->prepare("
            INSERT INTO parents_tuteurs (
                nom, 
                prenom, 
                matricule, 
                telephone, 
                email, 
                profession, 
                id_role, 
                mot_de_passe, 
                actif,
                date_creation
            ) 
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, NOW())
        ");
        $stmt->execute([
            $nom, 
            $prenom, 
            generateMatriculeParent($pdo), 
            $telephone, 
            $email, 
            $profession, 
            $id_role, 
            $mot_de_passe
        ]);
        
        $success = "✅ Parent ajouté avec succès !<br>
                    Matricule: <strong>" . generateMatriculeParent($pdo) . "</strong><br>
                    Identifiant de connexion: <strong>$identifiant</strong><br>
                    Mot de passe: <strong>password123</strong>";
        
    } catch (Exception $e) {
        $error = "Erreur : " . $e->getMessage();
    }
}

// ===== AJOUT D'UN LIEN PARENT-ENFANT =====
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_lien_parent_enfant') {
    $id_parent = (int)($_POST['id_parent'] ?? 0);
    $id_eleve = (int)($_POST['id_eleve'] ?? 0);
    $lien_parente = $_POST['lien_parente'] ?? 'TUTEUR';
    
    // Validation des liens autorisés
    $liens_autorises = ['PERE', 'MERE', 'TUTEUR'];
    if (!in_array($lien_parente, $liens_autorises)) {
        $lien_parente = 'TUTEUR';
    }
    
    try {
        // Vérifier si le lien existe déjà
        $stmt = $pdo->prepare("
            SELECT COUNT(*) FROM eleves_parents 
            WHERE id_eleve = ? AND id_parent = ?
        ");
        $stmt->execute([$id_eleve, $id_parent]);
        if ((int)$stmt->fetchColumn() > 0) {
            $error = "⚠️ Ce parent est déjà lié à cet élève !";
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO eleves_parents (id_eleve, id_parent, lien_parente) 
                VALUES (?, ?, ?)
            ");
            $stmt->execute([$id_eleve, $id_parent, $lien_parente]);
            $success = "✅ Lien parent-enfant ajouté avec succès !";
        }
    } catch (Exception $e) {
        $error = "Erreur : " . $e->getMessage();
    }
}

// ===== SUPPRESSION D'UN LIEN PARENT-ENFANT =====
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_lien_parent_enfant') {
    $id_parent = (int)($_POST['id_parent'] ?? 0);
    $id_eleve = (int)($_POST['id_eleve'] ?? 0);
    
    try {
        $stmt = $pdo->prepare("
            DELETE FROM eleves_parents 
            WHERE id_parent = ? AND id_eleve = ?
        ");
        $stmt->execute([$id_parent, $id_eleve]);
        $success = "✅ Lien parent-enfant supprimé avec succès !";
    } catch (Exception $e) {
        $error = "Erreur : " . $e->getMessage();
    }
}

// ===== MODIFICATION D'UN PARENT =====
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_parent') {
    $id_parent = (int)($_POST['id_parent'] ?? 0);
    $nom = trim($_POST['nom'] ?? '');
    $prenom = trim($_POST['prenom'] ?? '');
    $telephone = trim($_POST['telephone'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $profession = trim($_POST['profession'] ?? '');
    $actif = isset($_POST['actif']) ? 1 : 0;

    if ($id_parent > 0 && $nom !== '' && $prenom !== '') {
        try {
            $stmt = $pdo->prepare("UPDATE parents_tuteurs SET nom = ?, prenom = ?, telephone = ?, email = ?, profession = ?, actif = ? WHERE id_parent = ?");
            $stmt->execute([$nom, $prenom, $telephone, $email, $profession, $actif, $id_parent]);

            $_SESSION['flash_message'] = '✅ Informations du parent mises à jour avec succès.';
            $_SESSION['flash_type'] = 'success';
            header('Location: admin_parents.php');
            exit;
        } catch (Exception $e) {
            $_SESSION['flash_message'] = '❌ Erreur lors de la mise à jour : ' . $e->getMessage();
            $_SESSION['flash_type'] = 'error';
            header('Location: admin_parents.php');
            exit;
        }
    }

    $_SESSION['flash_message'] = '⚠️ Le nom et le prénom du parent sont obligatoires.';
    $_SESSION['flash_type'] = 'error';
    header('Location: admin_parents.php');
    exit;
}

// ===== RECHERCHE ET FILTRES =====
$search_term = trim($_GET['search'] ?? '');
$f_eleve = trim($_GET['eleve'] ?? '');
$f_actif = isset($_GET['actif']) && $_GET['actif'] !== '' ? (int)$_GET['actif'] : null;

// ===== CHARGEMENT DU PARENT À MODIFIER =====
$edit_parent = null;
if (isset($_GET['action']) && $_GET['action'] === 'edit' && isset($_GET['id'])) {
    $edit_id = (int)$_GET['id'];
    $stmt = $pdo->prepare("SELECT * FROM parents_tuteurs WHERE id_parent = ? LIMIT 1");
    $stmt->execute([$edit_id]);
    $edit_parent = $stmt->fetch(PDO::FETCH_ASSOC);
}

// ===== RÉCUPÉRER LA LISTE DES PARENTS =====
$query = "
    SELECT 
        p.id_parent,
        p.nom,
        p.prenom,
        p.matricule,
        p.telephone,
        p.email,
        p.profession,
        p.actif,
        p.mot_de_passe,
        p.date_creation,
        p.derniere_connexion,
        COUNT(DISTINCT ep.id_eleve) as nb_enfants,
        GROUP_CONCAT(DISTINCT CONCAT(e.nom, ' ', e.prenom) SEPARATOR ', ') as enfants_noms,
        GROUP_CONCAT(DISTINCT e.matricule SEPARATOR ', ') as enfants_matricules,
        GROUP_CONCAT(DISTINCT CONCAT(e.nom, ' ', e.prenom, ' (', ep.lien_parente, ')') SEPARATOR ', ') as enfants_detailles,
        GROUP_CONCAT(DISTINCT ep.lien_parente SEPARATOR ', ') as liens_parente
    FROM parents_tuteurs p
    LEFT JOIN eleves_parents ep ON ep.id_parent = p.id_parent
    LEFT JOIN eleves e ON e.id_eleve = ep.id_eleve
    WHERE 1=1
";

$params = [];

if ($search_term !== '') {
    $query .= " AND (p.nom LIKE ? OR p.prenom LIKE ? OR p.matricule LIKE ? OR p.telephone LIKE ? OR p.email LIKE ?)";
    $params[] = "%$search_term%";
    $params[] = "%$search_term%";
    $params[] = "%$search_term%";
    $params[] = "%$search_term%";
    $params[] = "%$search_term%";
}

if ($f_eleve !== '') {
    $query .= " AND (e.nom LIKE ? OR e.prenom LIKE ?)";
    $params[] = "%$f_eleve%";
    $params[] = "%$f_eleve%";
}

if ($f_actif !== null) {
    $query .= " AND p.actif = ?";
    $params[] = $f_actif;
}

$query .= " GROUP BY p.id_parent ORDER BY p.nom, p.prenom";

$stmt = $pdo->prepare($query);
$stmt->execute($params);
$parents = $stmt->fetchAll();

// Statistiques
$total_parents = count($parents);
$nb_actifs = 0;
$nb_inactifs = 0;
$total_enfants = 0;

foreach ($parents as $p) {
    if ((int)$p['actif'] === 1) {
        $nb_actifs++;
    } else {
        $nb_inactifs++;
    }
    $total_enfants += (int)$p['nb_enfants'];
}

// Messages non lus (pour l'admin)
$stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE id_destinataire = ? AND lu = 0");
$stmt->execute([$user_id]);
$non_lus = (int)$stmt->fetch()['total'];

$total_eleves = (int)$pdo->query("SELECT COUNT(*) as total FROM eleves WHERE statut = 'ACTIF'")->fetch()['total'];
$total_classes = (int)$pdo->query("SELECT COUNT(*) as total FROM classes")->fetch()['total'];

// Récupérer la liste des élèves pour le formulaire de lien
$eleves_list = $pdo->query("SELECT id_eleve, nom, prenom, matricule FROM eleves WHERE statut = 'ACTIF' ORDER BY nom, prenom")->fetchAll();

// Fonction pour générer l'identifiant
function generateIdentifiant($prenom, $nom) {
    return strtolower($prenom . '.' . $nom);
}

?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Liste des Parents - Centre Scolaire Henri Asnath</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        .fw-black { font-weight: 900 !important; }
        .min-w-0  { min-width: 0 !important; }

        @media (min-width: 992px) { main { margin-left: 260px !important; } }
    </style>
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
                <p class="text-uppercase fw-bold mb-2 px-2 mt-2"
                   style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Menu principal</p>

                <!-- ✅ TABLEAU DE BORD DE LA PERSONNE CONNECTÉE -->
                <a href="<?= htmlspecialchars($lien_dashboard) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-tachometer-alt" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
                <a href="admin_liste_eleves.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-users" style="width: 20px; text-align: center;"></i> Élèves</a>
                <a href="admin_inscriptions.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-clipboard-list" style="width: 20px; text-align: center;"></i> Inscriptions</a>
                <a href="admin_paiements.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-money-bill-wave" style="width: 20px; text-align: center;"></i> Paiements</a>
                <a href="admin_liste_parents.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-user-friends" style="width: 20px; text-align: center;"></i> Parents</a>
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
                    <?= htmlspecialchars($sidebar_initiales ?: 'U') ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= htmlspecialchars($sidebar_fullname ?: 'Utilisateur') ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        <?= htmlspecialchars($role_libelle ?: 'Administrateur') ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <p class="text-uppercase fw-bold mb-2 px-2 mt-2" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Menu principal</p>

            <!-- ✅ TABLEAU DE BORD DE LA PERSONNE CONNECTÉE -->
            <a href="<?= htmlspecialchars($lien_dashboard) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-tachometer-alt" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
            <a href="admin_liste_eleves.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-users" style="width: 20px; text-align: center;"></i> Élèves</a>
            <a href="admin_inscriptions.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-clipboard-list" style="width: 20px; text-align: center;"></i> Inscriptions</a>
            <a href="admin_paiements.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-money-bill-wave" style="width: 20px; text-align: center;"></i> Paiements</a>
            <a href="admin_liste_parents.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-user-friends" style="width: 20px; text-align: center;"></i> Parents</a>
        </nav>

        <div class="p-3 border-top border-white border-opacity-10">
            <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
        </div>
    </aside>

    <!-- ===== CONTENU PRINCIPAL ===== -->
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
                            <i class="fas fa-user-friends me-2" style="color: #D4AF37;"></i>
                            Liste des Parents
                            <span class="badge rounded-pill ms-2" style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; font-size: 0.65rem; padding: 5px 12px;"><?= htmlspecialchars($role_libelle) ?></span>
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-calendar-alt me-1" style="color: #D4AF37;"></i>
                            <?php
                            $jours_fr = ['Sunday'=>'Dimanche','Monday'=>'Lundi','Tuesday'=>'Mardi','Wednesday'=>'Mercredi','Thursday'=>'Jeudi','Friday'=>'Vendredi','Saturday'=>'Samedi'];
                            $mois_fr  = ['January'=>'Janvier','February'=>'Février','March'=>'Mars','April'=>'Avril','May'=>'Mai','June'=>'Juin','July'=>'Juillet','August'=>'Août','September'=>'Septembre','October'=>'Octobre','November'=>'Novembre','December'=>'Décembre'];
                            echo $jours_fr[date('l')] . ' ' . date('d') . ' ' . $mois_fr[date('F')] . ' ' . date('Y');
                            ?>
                        </p>
                    </div>
                </div>

                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <a href="<?= htmlspecialchars($lien_dashboard) ?>"
                       class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: 1px solid rgba(10, 37, 64, 0.15); padding: 8px 18px;">
                        <i class="fas fa-arrow-left me-1"></i> Retour
                    </a>
                    <a href="logout.php"
                       class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(220, 38, 38, 0.08); color: #DC2626; border: 1px solid rgba(220, 38, 38, 0.15); padding: 8px 18px;">
                        <i class="fas fa-sign-out-alt me-1"></i> Déconnexion
                    </a>
                </div>
            </div>

            <!-- ===== MESSAGES ===== -->
            <?php if (isset($success)): ?>
            <div class="alert border-0 rounded-4 d-flex align-items-center mb-3"
                 style="background: #DCFCE7; color: #166534; border-left: 4px solid #10B981 !important;">
                <i class="fas fa-check-circle me-2"></i>
                <span class="small fw-medium flex-grow-1"><?= $success ?></span>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
            <?php endif; ?>
            <?php if (isset($error)): ?>
            <div class="alert border-0 rounded-4 d-flex align-items-center mb-3"
                 style="background: #FEE2E2; color: #991B1B; border-left: 4px solid #DC2626 !important;">
                <i class="fas fa-exclamation-circle me-2"></i>
                <span class="small fw-medium flex-grow-1"><?= $error ?></span>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
            <?php endif; ?>
            <?php if (isset($info)): ?>
            <div class="alert border-0 rounded-4 d-flex align-items-center mb-3"
                 style="background: #DBEAFE; color: #1E40AF; border-left: 4px solid #3B82F6 !important;">
                <i class="fas fa-info-circle me-2"></i>
                <span class="small fw-medium flex-grow-1"><?= $info ?></span>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
            <?php endif; ?>

            <!-- ===== STATISTIQUES ===== -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #2563EB !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(37, 99, 235, 0.12); color: #2563EB; font-size: 1.3rem;">
                                <i class="fas fa-user-friends"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;"><?= (int)$total_parents ?></div>
                        <div class="small text-secondary fw-semibold">Total parents</div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #10B981 !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.3rem;">
                                <i class="fas fa-user-check"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #059669; letter-spacing: -0.5px;"><?= (int)$nb_actifs ?></div>
                        <div class="small text-secondary fw-semibold">Comptes actifs</div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #DC2626 !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(220, 38, 38, 0.12); color: #DC2626; font-size: 1.3rem;">
                                <i class="fas fa-user-slash"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #DC2626; letter-spacing: -0.5px;"><?= (int)$nb_inactifs ?></div>
                        <div class="small text-secondary fw-semibold">Comptes inactifs</div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #8B5CF6 !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(139, 92, 246, 0.12); color: #7C3AED; font-size: 1.3rem;">
                                <i class="fas fa-child"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #7C3AED; letter-spacing: -0.5px;"><?= (int)$total_enfants ?></div>
                        <div class="small text-secondary fw-semibold">Enfants liés</div>
                    </div>
                </div>
            </div>

            <!-- ===== FILTRES ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                        <i class="fas fa-filter me-2" style="color: #D4AF37;"></i> Filtres
                    </h6>
                    <form method="GET" action="admin_parents.php" class="row g-3 align-items-end">
                        <div class="col-md-4">
                            <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                                <i class="fas fa-search me-1"></i> Rechercher
                            </label>
                            <input type="text" name="search" class="form-control rounded-3 border-0 shadow-sm"
                                   style="padding: 10px 14px; background: #F8FAFC;"
                                   value="<?= htmlspecialchars($search_term) ?>"
                                   placeholder="Nom, prénom, matricule, téléphone, email...">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                                <i class="fas fa-child me-1"></i> Enfant
                            </label>
                            <input type="text" name="eleve" class="form-control rounded-3 border-0 shadow-sm"
                                   style="padding: 10px 14px; background: #F8FAFC;"
                                   value="<?= htmlspecialchars($f_eleve) ?>"
                                   placeholder="Nom de l'enfant...">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                                <i class="fas fa-user me-1"></i> Statut
                            </label>
                            <select name="actif" class="form-select rounded-3 border-0 shadow-sm" style="padding: 10px 14px; background: #F8FAFC;">
                                <option value="">Tous</option>
                                <option value="1" <?= $f_actif === 1 ? 'selected' : '' ?>>Actif</option>
                                <option value="0" <?= $f_actif === 0 ? 'selected' : '' ?>>Inactif</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <div class="d-flex gap-2">
                                <button type="submit" class="btn flex-grow-1 rounded-3 fw-semibold"
                                        style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 10px 14px;">
                                    <i class="fas fa-filter me-1"></i> Filtrer
                                </button>
                                <a href="admin_liste_parents.php" class="btn rounded-3 fw-semibold flex-grow-1"
                                   style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none; padding: 10px 14px;">
                                    <i class="fas fa-times me-1"></i> Reset
                                </a>
                            </div>
                        </div>
                    </form>
                </div>
            </div>

            <!-- ===== ACTIONS + LISTE ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-3">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-list me-2" style="color: #D4AF37;"></i>
                            Liste des parents
                            <span class="badge rounded-pill fw-semibold ms-2"
                                  style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.75rem; padding: 4px 12px;">
                                <?= (int)$total_parents ?>
                            </span>
                        </h6>
                        <div class="d-flex gap-2 flex-wrap">
                            <button type="button" class="btn btn-sm rounded-pill fw-semibold"
                                    data-bs-toggle="modal" data-bs-target="#addParentModal"
                                    style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 8px 18px;">
                                <i class="fas fa-user-plus me-1"></i> Ajouter un parent
                            </button>
                            <button type="button" class="btn btn-sm rounded-pill fw-semibold"
                                    data-bs-toggle="modal" data-bs-target="#lienModal"
                                    style="background: linear-gradient(135deg, #8B5CF6 0%, #7C3AED 100%); color: white; border: none; padding: 8px 18px;">
                                <i class="fas fa-link me-1"></i> Lier à un élève
                            </button>
                        </div>
                    </div>

                    <?php if (empty($parents)): ?>
                        <div class="text-center py-5">
                            <i class="fas fa-user-friends" style="font-size: 3rem; color: #CBD5E1;"></i>
                            <h6 class="mt-3 fw-bold" style="color: #0A2540;">Aucun parent trouvé</h6>
                            <p class="text-secondary small mb-0">Ajoutez un nouveau parent ou modifiez vos filtres de recherche.</p>
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Parent</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Contact</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Enfants liés</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Lien</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Matricule</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Identifiant</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Statut</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($parents as $p):
                                        $identifiant = generateIdentifiant($p['prenom'], $p['nom']);
                                    ?>
                                        <tr>
                                            <td>
                                                <strong style="color: #0A2540;"><?= htmlspecialchars($p['prenom'] . ' ' . $p['nom']) ?></strong>
                                                <?php if (!empty($p['profession'])): ?>
                                                    <div class="text-secondary small"><i class="fas fa-briefcase me-1"></i> <?= htmlspecialchars($p['profession']) ?></div>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if (!empty($p['telephone'])): ?>
                                                    <div class="small"><i class="fas fa-phone me-1" style="color: #D4AF37;"></i> <?= htmlspecialchars($p['telephone']) ?></div>
                                                <?php endif; ?>
                                                <?php if (!empty($p['email'])): ?>
                                                    <div class="small text-secondary"><i class="fas fa-envelope me-1"></i> <?= htmlspecialchars($p['email']) ?></div>
                                                <?php endif; ?>
                                            </td>
                                            <td style="max-width: 260px;">
                                                <?php if ((int)$p['nb_enfants'] > 0): ?>
                                                    <div class="fw-semibold small" style="color: #0A2540;">
                                                        <?= (int)$p['nb_enfants'] ?> enfant(s)
                                                    </div>
                                                    <div class="d-flex flex-wrap gap-1 mt-1">
                                                        <?php
                                                        $enfants_detailles = explode(', ', $p['enfants_detailles'] ?? '');
                                                        foreach (array_slice($enfants_detailles, 0, 3) as $detail):
                                                        ?>
                                                            <span class="badge rounded-pill fw-medium"
                                                                  style="background: #F0F4FF; color: #1E40AF; font-size: 0.65rem; padding: 3px 10px;">
                                                                <?= htmlspecialchars($detail) ?>
                                                            </span>
                                                        <?php endforeach; ?>
                                                        <?php if (count($enfants_detailles) > 3): ?>
                                                            <span class="badge rounded-pill fw-medium"
                                                                  style="background: #E2E8F0; color: #475569; font-size: 0.65rem; padding: 3px 10px;">
                                                                +<?= count($enfants_detailles) - 3 ?>
                                                            </span>
                                                        <?php endif; ?>
                                                    </div>
                                                <?php else: ?>
                                                    <span class="text-secondary fst-italic small">Aucun enfant lié</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php
                                                $liens = explode(', ', $p['liens_parente'] ?? '');
                                                $classes_lien = [
                                                    'PERE'   => ['#DBEAFE', '#1E40AF'],
                                                    'MERE'   => ['#FCE7F3', '#9F1239'],
                                                    'TUTEUR' => ['#FEF3C7', '#92400E'],
                                                ];
                                                foreach (array_slice($liens, 0, 3) as $lien):
                                                    $cl = $classes_lien[$lien] ?? ['#F1F5F9', '#475569'];
                                                ?>
                                                    <span class="badge rounded-pill fw-semibold me-1"
                                                          style="background: <?= $cl[0] ?>; color: <?= $cl[1] ?>; font-size: 0.65rem; padding: 3px 10px;">
                                                        <?= htmlspecialchars($lien) ?>
                                                    </span>
                                                <?php endforeach; ?>
                                                <?php if (empty($liens) || (count($liens) === 1 && $liens[0] === '')): ?>
                                                    <span class="text-secondary fst-italic small">-</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <code style="color: #B8941F; background: rgba(212, 175, 55, 0.1); padding: 2px 8px; border-radius: 6px; font-size: 0.75rem;">
                                                    <?= htmlspecialchars($p['matricule'] ?? 'N/A') ?>
                                                </code>
                                            </td>
                                            <td>
                                                <div class="small">
                                                    <span style="background: #F0F4FF; color: #1E40AF; padding: 4px 10px; border-radius: 6px; font-weight: 600; font-size: 0.75rem;">
                                                        <i class="fas fa-user me-1"></i> <?= htmlspecialchars($identifiant) ?>
                                                    </span>
                                                </div>
                                                <div class="text-secondary" style="font-size: 0.7rem;">
                                                    Mot de passe : <strong>password123</strong>
                                                </div>
                                            </td>
                                            <td>
                                                <?php if ((int)$p['actif'] === 1): ?>
                                                    <span class="badge rounded-pill fw-semibold"
                                                          style="background: #DCFCE7; color: #166534; font-size: 0.7rem; padding: 5px 12px;">
                                                        <i class="fas fa-check-circle me-1"></i> Actif
                                                    </span>
                                                <?php else: ?>
                                                    <span class="badge rounded-pill fw-semibold"
                                                          style="background: #FEE2E2; color: #991B1B; font-size: 0.7rem; padding: 5px 12px;">
                                                        <i class="fas fa-times-circle me-1"></i> Inactif
                                                    </span>
                                                <?php endif; ?>
                                                <?php if (!empty($p['derniere_connexion'])): ?>
                                                    <div class="text-secondary mt-1" style="font-size: 0.7rem;">
                                                        <i class="far fa-clock me-1"></i>
                                                        <?= date('d/m/Y H:i', strtotime($p['derniere_connexion'])) ?>
                                                    </div>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-end">
                                                <div class="d-flex gap-1 justify-content-end">
                                                    <a href="admin_dashboard_parents.php?parent_id=<?= (int)$p['id_parent'] ?>"
                                                       class="btn btn-sm rounded-3 fw-semibold"
                                                       style="background: #8B5CF6; color: white; border: none; padding: 6px 10px;"
                                                       title="Voir le tableau de bord">
                                                        <i class="fas fa-tachometer-alt"></i>
                                                    </a>
                                                    <a href="admin_parents.php?action=edit&id=<?= (int)$p['id_parent'] ?>"
                                                       class="btn btn-sm rounded-3 fw-semibold"
                                                       style="background: linear-gradient(135deg, #3B82F6 0%, #2563EB 100%); color: white; border: none; padding: 6px 10px;"
                                                       title="Modifier">
                                                        <i class="fas fa-edit"></i>
                                                    </a>
                                                    <form method="POST" style="display:inline;" onsubmit="return confirm('Confirmer cette action ?');">
                                                        <input type="hidden" name="id_parent" value="<?= (int)$p['id_parent'] ?>">
                                                        <input type="hidden" name="action" value="toggle_actif">
                                                        <button type="submit" class="btn btn-sm rounded-3 fw-semibold"
                                                                style="background: #FEF3C7; color: #92400E; border: none; padding: 6px 10px;"
                                                                title="<?= (int)$p['actif'] === 1 ? 'Désactiver' : 'Activer' ?>">
                                                            <i class="fas <?= (int)$p['actif'] === 1 ? 'fa-pause' : 'fa-play' ?>"></i>
                                                        </button>
                                                    </form>
                                                    <a href="admin_supprimer_parent.php?id=<?= (int)$p['id_parent'] ?>"
                                                       class="btn btn-sm rounded-3 fw-semibold"
                                                       style="background: #FEE2E2; color: #991B1B; border: none; padding: 6px 10px;"
                                                       title="Supprimer"
                                                       onclick="return confirm('Supprimer ce parent ?');">
                                                        <i class="fas fa-trash-alt"></i>
                                                    </a>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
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

<!-- ===== MODAL AJOUT PARENT ===== -->
<div class="modal fade" id="addParentModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
        <div class="modal-content border-0 rounded-4 shadow">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title fw-bold" style="color: #0A2540; font-family: 'Playfair Display', serif;">
                    <i class="fas fa-user-plus me-2" style="color: #D4AF37;"></i> Ajouter un parent
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>

            <form method="POST" action="admin_parents.php">
                <input type="hidden" name="action" value="add_parent">

                <div class="modal-body">
                    <div class="alert border-0 rounded-3 d-flex align-items-center mb-3"
                         style="background: #F0FDF4; color: #166534; border-left: 4px solid #10B981 !important;">
                        <i class="fas fa-info-circle me-2"></i>
                        <div class="small">
                            Un compte sera automatiquement créé avec :<br>
                            <strong>Identifiant :</strong> prénom.nom &nbsp;•&nbsp; <strong>Mot de passe :</strong> password123
                        </div>
                    </div>

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label fw-semibold small">Nom <span class="text-danger">*</span></label>
                            <input type="text" name="nom" class="form-control rounded-3 border-0 shadow-sm"
                                   style="padding: 10px 14px; background: #F8FAFC;" required placeholder="Nom de famille">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold small">Prénom <span class="text-danger">*</span></label>
                            <input type="text" name="prenom" class="form-control rounded-3 border-0 shadow-sm"
                                   style="padding: 10px 14px; background: #F8FAFC;" required placeholder="Prénom(s)">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold small">Téléphone</label>
                            <input type="text" name="telephone" class="form-control rounded-3 border-0 shadow-sm"
                                   style="padding: 10px 14px; background: #F8FAFC;" placeholder="Ex : 77 123 45 67">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold small">Email</label>
                            <input type="email" name="email" class="form-control rounded-3 border-0 shadow-sm"
                                   style="padding: 10px 14px; background: #F8FAFC;" placeholder="email@exemple.com">
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-semibold small">Profession</label>
                            <input type="text" name="profession" class="form-control rounded-3 border-0 shadow-sm"
                                   style="padding: 10px 14px; background: #F8FAFC;" placeholder="Profession">
                        </div>
                        <div class="col-12">
                            <div class="p-3 rounded-3" style="background: #F0FDF4; border: 2px solid #BBF7D0;">
                                <div class="small">
                                    <i class="fas fa-key me-1" style="color: #D97706;"></i>
                                    <strong>Identifiant généré :</strong>
                                    <span id="previewUsername" class="fw-bold ms-1" style="color: #1E40AF;">prenom.nom</span>
                                    <br>
                                    <span class="text-secondary">Mot de passe : <strong>password123</strong></span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn rounded-pill fw-semibold"
                            data-bs-dismiss="modal"
                            style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none; padding: 10px 20px;">
                        Annuler
                    </button>
                    <button type="submit" class="btn rounded-pill fw-semibold"
                            style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 10px 24px;">
                        <i class="fas fa-save me-1"></i> Ajouter le parent
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ===== MODAL LIER PARENT-ENFANT ===== -->
<div class="modal fade" id="lienModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 rounded-4 shadow">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title fw-bold" style="color: #0A2540; font-family: 'Playfair Display', serif;">
                    <i class="fas fa-link me-2" style="color: #D4AF37;"></i> Lier un parent à un élève
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>

            <form method="POST" action="admin_parents.php">
                <input type="hidden" name="action" value="add_lien_parent_enfant">

                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-12">
                            <label class="form-label fw-semibold small">Parent <span class="text-danger">*</span></label>
                            <select name="id_parent" class="form-select rounded-3 border-0 shadow-sm"
                                    style="padding: 10px 14px; background: #F8FAFC;" required>
                                <option value="">Sélectionnez un parent</option>
                                <?php foreach ($parents as $p): ?>
                                    <option value="<?= (int)$p['id_parent'] ?>">
                                        <?= htmlspecialchars($p['prenom'] . ' ' . $p['nom'] . ' (' . $p['matricule'] . ')') ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-semibold small">Élève <span class="text-danger">*</span></label>
                            <select name="id_eleve" class="form-select rounded-3 border-0 shadow-sm"
                                    style="padding: 10px 14px; background: #F8FAFC;" required>
                                <option value="">Sélectionnez un élève</option>
                                <?php foreach ($eleves_list as $e): ?>
                                    <option value="<?= (int)$e['id_eleve'] ?>">
                                        <?= htmlspecialchars($e['prenom'] . ' ' . $e['nom'] . ' (' . $e['matricule'] . ')') ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-semibold small">Lien de parenté <span class="text-danger">*</span></label>
                            <select name="lien_parente" class="form-select rounded-3 border-0 shadow-sm"
                                    style="padding: 10px 14px; background: #F8FAFC;" required>
                                <option value="PERE">Père</option>
                                <option value="MERE">Mère</option>
                                <option value="TUTEUR" selected>Tuteur</option>
                            </select>
                        </div>
                    </div>
                </div>

                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn rounded-pill fw-semibold"
                            data-bs-dismiss="modal"
                            style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none; padding: 10px 20px;">
                        Annuler
                    </button>
                    <button type="submit" class="btn rounded-pill fw-semibold"
                            style="background: linear-gradient(135deg, #8B5CF6 0%, #7C3AED 100%); color: white; border: none; padding: 10px 24px;">
                        <i class="fas fa-link me-1"></i> Lier
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ===== MODAL MODIFICATION PARENT ===== -->
<?php if ($edit_parent): ?>
<div class="modal fade show" id="editParentModal" tabindex="-1" aria-hidden="true"
     style="display:block; background: rgba(10,26,47,0.6);">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 rounded-4 shadow">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title fw-bold" style="color: #0A2540; font-family: 'Playfair Display', serif;">
                    <i class="fas fa-user-edit me-2" style="color: #D4AF37;"></i> Modifier le parent
                </h5>
                <a href="admin_parents.php" class="btn-close"></a>
            </div>

            <form method="POST" action="admin_parents.php">
                <input type="hidden" name="action" value="update_parent">
                <input type="hidden" name="id_parent" value="<?= (int)($edit_parent['id_parent'] ?? 0) ?>">

                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-12">
                            <label class="form-label fw-semibold small">Matricule</label>
                            <input type="text" class="form-control rounded-3 border-0 shadow-sm"
                                   style="padding: 10px 14px; background: #F1F5F9;"
                                   value="<?= htmlspecialchars($edit_parent['matricule'] ?? '') ?>" readonly>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold small">Nom <span class="text-danger">*</span></label>
                            <input type="text" name="nom" class="form-control rounded-3 border-0 shadow-sm"
                                   style="padding: 10px 14px; background: #F8FAFC;"
                                   value="<?= htmlspecialchars($edit_parent['nom'] ?? '') ?>" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold small">Prénom <span class="text-danger">*</span></label>
                            <input type="text" name="prenom" class="form-control rounded-3 border-0 shadow-sm"
                                   style="padding: 10px 14px; background: #F8FAFC;"
                                   value="<?= htmlspecialchars($edit_parent['prenom'] ?? '') ?>" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold small">Téléphone</label>
                            <input type="text" name="telephone" class="form-control rounded-3 border-0 shadow-sm"
                                   style="padding: 10px 14px; background: #F8FAFC;"
                                   value="<?= htmlspecialchars($edit_parent['telephone'] ?? '') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold small">Email</label>
                            <input type="email" name="email" class="form-control rounded-3 border-0 shadow-sm"
                                   style="padding: 10px 14px; background: #F8FAFC;"
                                   value="<?= htmlspecialchars($edit_parent['email'] ?? '') ?>">
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-semibold small">Profession</label>
                            <input type="text" name="profession" class="form-control rounded-3 border-0 shadow-sm"
                                   style="padding: 10px 14px; background: #F8FAFC;"
                                   value="<?= htmlspecialchars($edit_parent['profession'] ?? '') ?>">
                        </div>
                        <div class="col-12">
                            <div class="form-check">
                                <input type="checkbox" name="actif" id="actif_edit"
                                       class="form-check-input"
                                       <?= ((int)($edit_parent['actif'] ?? 0) === 1) ? 'checked' : '' ?>>
                                <label for="actif_edit" class="form-check-label fw-semibold small">
                                    Compte actif
                                </label>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="modal-footer border-0 pt-0">
                    <a href="admin_parents.php" class="btn rounded-pill fw-semibold"
                       style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none; padding: 10px 20px;">
                        Annuler
                    </a>
                    <button type="submit" class="btn rounded-pill fw-semibold"
                            style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 10px 24px;">
                        <i class="fas fa-save me-1"></i> Enregistrer
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- ===== BOOTSTRAP JS ===== -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
// ===== APERÇU DE L'IDENTIFIANT (Modal Ajout) =====
document.addEventListener('DOMContentLoaded', function () {
    const addModal = document.getElementById('addParentModal');
    if (!addModal) return;

    const nomInput = addModal.querySelector('input[name="nom"]');
    const prenomInput = addModal.querySelector('input[name="prenom"]');
    const previewUsername = document.getElementById('previewUsername');

    function updatePreview() {
        if (!previewUsername) return;
        const nom = nomInput ? nomInput.value.trim().toLowerCase() : '';
        const prenom = prenomInput ? prenomInput.value.trim().toLowerCase() : '';
        if (prenom && nom) {
            previewUsername.textContent = prenom + '.' + nom;
        } else if (prenom) {
            previewUsername.textContent = prenom + '.nom';
        } else if (nom) {
            previewUsername.textContent = 'prenom.' + nom;
        } else {
            previewUsername.textContent = 'prenom.nom';
        }
    }

    if (nomInput) nomInput.addEventListener('input', updatePreview);
    if (prenomInput) prenomInput.addEventListener('input', updatePreview);
});
</script>

</body>
</html>