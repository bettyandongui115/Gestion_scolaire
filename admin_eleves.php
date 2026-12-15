<?php
// admin_eleves.php - Gestion des élèves (CRUD de base)
session_start();

// Vérifier si l'utilisateur est connecté
if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// ===== DÉTERMINER LE TYPE ET LE RÔLE DE L'UTILISATEUR =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';
$user_id = (int)($_SESSION['user_id'] ?? 0);

// Récupérer le rôle depuis la base de données
$role = null;
if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role
        FROM utilisateurs u
        INNER JOIN roles r ON r.id_role = u.id_role
        WHERE u.id_utilisateur = ?
        LIMIT 1
    ");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch(PDO::FETCH_ASSOC);
} elseif ($type_utilisateur === 'personnel') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role
        FROM personnel_administratif p
        INNER JOIN roles r ON r.id_role = p.id_role
        WHERE p.id_personnel = ? AND p.actif = 1
        LIMIT 1
    ");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch(PDO::FETCH_ASSOC);
}

$role_nom = $role['nom_role'] ?? '';
$_SESSION['role_nom'] = $role_nom;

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

// Détection de la clé primaire de la table eleves
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM eleves LIKE 'id_eleve'");
    $has_id_eleve = $stmt->rowCount() > 0;
    
    if (!$has_id_eleve) {
        $stmt = $pdo->query("SHOW COLUMNS FROM eleves LIKE 'id'");
        $has_id = $stmt->rowCount() > 0;
        
        if (!$has_id) {
            die("Erreur : La table 'eleves' n'a ni colonne 'id_eleve' ni colonne 'id'.");
        }
    }
    
    $primary_key = $has_id_eleve ? 'id_eleve' : 'id';
} catch (PDOException $e) {
    die("Erreur lors de la vérification de la structure de la table : " . $e->getMessage());
}

// Vérification et ajout des colonnes manquantes
try {
    // Vérification de la colonne famille
    $stmt = $pdo->query("SHOW COLUMNS FROM eleves LIKE 'famille'");
    if ($stmt->rowCount() == 0) {
        $pdo->exec("ALTER TABLE eleves ADD COLUMN famille VARCHAR(100) DEFAULT NULL");
    }
    
    // Vérification de la colonne id_parent
    $stmt = $pdo->query("SHOW COLUMNS FROM eleves LIKE 'id_parent'");
    if ($stmt->rowCount() == 0) {
        $pdo->exec("ALTER TABLE eleves ADD COLUMN id_parent INT(11) DEFAULT NULL");
    }
} catch (PDOException $e) {
    // Ignorer si les colonnes existent déjà
}

$classes = [];
try {
    $classes = $pdo->query("SELECT c.id_classe, c.libelle, c.id_niveau, n.libelle AS niveau_libelle
                            FROM classes c
                            LEFT JOIN niveaux n ON n.id_niveau = c.id_niveau
                            ORDER BY n.libelle, c.libelle")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $classes = [];
}

// Dossier d'upload
$upload_dir = 'uploads/eleves/';
if (!is_dir($upload_dir)) {
    mkdir($upload_dir, 0777, true);
}

// Fonction pour générer un matricule unique
function generateMatricule() {
    return 'ELV-' . date('Y') . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
}

// ===== TRAITEMENT DES ACTIONS =====

// --- AJOUT / MODIFICATION ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['add_multiple'])) {
    $edit_id        = isset($_POST['edit_id']) ? (int)$_POST['edit_id'] : 0;
    $matricule      = trim($_POST['matricule'] ?? '');
    $nom            = trim($_POST['nom'] ?? '');
    $prenom         = trim($_POST['prenom'] ?? '');
    $date_naissance = $_POST['date_naissance'] ?? '';
    $sexe           = $_POST['sexe'] ?? 'M';
    $lieu_naissance = trim($_POST['lieu_naissance'] ?? '');
    $statut         = $_POST['statut'] ?? 'ACTIF';
    $adresse        = trim($_POST['adresse'] ?? '');
    $famille        = trim($_POST['famille'] ?? '');
    $id_classe      = (int)($_POST['id_classe'] ?? 0);
    $photo_path     = $_POST['photo_actuelle'] ?? '';

    // Upload de la photo
    if (isset($_FILES['photo']) && $_FILES['photo']['error'] === UPLOAD_ERR_OK) {
        $file_tmp  = $_FILES['photo']['tmp_name'];
        $file_name = $_FILES['photo']['name'];
        $file_ext  = strtolower(pathinfo($file_name, PATHINFO_EXTENSION));
        $allowed   = ['jpg', 'jpeg', 'png', 'webp'];

        if (in_array($file_ext, $allowed)) {
            $new_filename = 'eleve_' . time() . '_' . uniqid() . '.' . $file_ext;
            $destination  = $upload_dir . $new_filename;
            if (move_uploaded_file($file_tmp, $destination)) {
                if (!empty($photo_path) && file_exists($photo_path)) {
                    unlink($photo_path);
                }
                $photo_path = $destination;
            }
        }
    }

    if (!empty($matricule) && !empty($nom) && !empty($prenom) && !empty($date_naissance)) {
        try {
            if ($edit_id > 0) {
                $sql = "UPDATE eleves SET 
                        matricule = ?, nom = ?, prenom = ?, 
                        date_naissance = ?, sexe = ?, 
                        lieu_naissance = ?, statut = ?, 
                        adresse = ?, photo = ?, famille = ?, id_classe = ?
                        WHERE $primary_key = ?";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([
                    $matricule, $nom, $prenom,
                    $date_naissance, $sexe,
                    $lieu_naissance, $statut,
                    $adresse, $photo_path, $famille, $id_classe,
                    $edit_id
                ]);
                $_SESSION['flash_message'] = "Élève mis à jour avec succès.";
                $_SESSION['flash_type'] = 'success';
            } else {
                $sql = "INSERT INTO eleves (matricule, nom, prenom, date_naissance, sexe, lieu_naissance, statut, adresse, photo, famille, id_classe) 
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([
                    $matricule, $nom, $prenom,
                    $date_naissance, $sexe,
                    $lieu_naissance, $statut,
                    $adresse, $photo_path, $famille, $id_classe
                ]);
                $_SESSION['flash_message'] = "Élève ajouté avec succès.";
                $_SESSION['flash_type'] = 'success';
            }
            header('Location: admin_eleves.php');
            exit;
        } catch (PDOException $e) {
            $error = "Erreur lors de l'enregistrement : " . $e->getMessage();
        }
    } else {
        $error = "Veuillez remplir tous les champs obligatoires (*).";
    }
}

// --- SUPPRESSION ---
if (isset($_GET['action']) && $_GET['action'] === 'delete' && isset($_GET['id'])) {
    $delete_id = (int)$_GET['id'];
    
    $stmt = $pdo->prepare("SELECT photo FROM eleves WHERE $primary_key = ?");
    $stmt->execute([$delete_id]);
    $eleve = $stmt->fetch();
    if ($eleve && !empty($eleve['photo']) && file_exists($eleve['photo'])) {
        unlink($eleve['photo']);
    }

    $stmt = $pdo->prepare("DELETE FROM eleves WHERE $primary_key = ?");
    $stmt->execute([$delete_id]);
    $_SESSION['flash_message'] = "L'élève a été supprimé avec succès.";
    $_SESSION['flash_type'] = 'info';
    header('Location: admin_eleves.php');
    exit;
}

// --- RECHERCHE ---
$search_type = $_GET['search_type'] ?? 'nom';
$search_term = trim($_GET['search'] ?? '');

$query = "SELECT e.*, c.libelle AS classe, n.libelle AS niveau_libelle
          FROM eleves e
          LEFT JOIN classes c ON c.id_classe = e.id_classe
          LEFT JOIN niveaux n ON n.id_niveau = c.id_niveau
          WHERE 1=1";
$params = [];

if (!empty($search_term)) {
    if ($search_type === 'matricule') {
        $query .= " AND e.matricule LIKE ?";
        $params[] = "%$search_term%";
    } elseif ($search_type === 'id') {
        $query .= " AND e.$primary_key = ?";
        $params[] = (int)$search_term;
    } elseif ($search_type === 'statut') {
        $query .= " AND e.statut LIKE ?";
        $params[] = "%$search_term%";
    } elseif ($search_type === 'famille') {
        $query .= " AND e.famille LIKE ?";
        $params[] = "%$search_term%";
    } elseif ($search_type === 'classe') {
        $query .= " AND c.libelle LIKE ?";
        $params[] = "%$search_term%";
    } else {
        $query .= " AND (e.nom LIKE ? OR e.prenom LIKE ?)";
        $params[] = "%$search_term%";
        $params[] = "%$search_term%";
    }
}

$query .= " ORDER BY e.nom, e.prenom";
$stmt = $pdo->prepare($query);
$stmt->execute($params);
$students = $stmt->fetchAll();

// Récupérer les familles uniques
$familles_liste = [];
try {
    $stmt = $pdo->query("SELECT DISTINCT famille FROM eleves WHERE famille IS NOT NULL AND famille != '' ORDER BY famille");
    $familles_liste = $stmt->fetchAll(PDO::FETCH_COLUMN);
} catch (PDOException $e) {
    $familles_liste = [];
}

// Récupérer les classes uniques
$classes_liste = [];
try {
    $stmt = $pdo->query("SELECT DISTINCT c.libelle
                         FROM eleves e
                         INNER JOIN classes c ON c.id_classe = e.id_classe
                         WHERE c.libelle IS NOT NULL AND c.libelle != ''
                         ORDER BY c.libelle");
    $classes_liste = $stmt->fetchAll(PDO::FETCH_COLUMN);
} catch (PDOException $e) {
    $classes_liste = [];
}

// --- RÉCUPÉRATION POUR MODIFICATION ---
$edit_student = null;
$open_modal_on_load = false;

if (isset($_GET['action']) && $_GET['action'] === 'edit' && isset($_GET['id'])) {
    $edit_id = (int)$_GET['id'];
    $stmt = $pdo->prepare("SELECT * FROM eleves WHERE $primary_key = ?");
    $stmt->execute([$edit_id]);
    $edit_student = $stmt->fetch();
    if ($edit_student) {
        $open_modal_on_load = true;
    }
}

// Récupération des messages flash
$success = null;
$error = null;
$info = null;

if (isset($_SESSION['flash_message'])) {
    if ($_SESSION['flash_type'] === 'success') {
        $success = $_SESSION['flash_message'];
    } elseif ($_SESSION['flash_type'] === 'error') {
        $error = $_SESSION['flash_message'];
    } else {
        $info = $_SESSION['flash_message'];
    }
    unset($_SESSION['flash_message']);
    unset($_SESSION['flash_type']);
}

// --- STATISTIQUES ---
$total_eleves = (int)$pdo->query("SELECT COUNT(*) FROM eleves WHERE statut = 'ACTIF'")->fetchColumn();
$total_eleves_inactifs = (int)$pdo->query("SELECT COUNT(*) FROM eleves WHERE statut != 'ACTIF'")->fetchColumn();
$total_familles = count($familles_liste);

// Messages non lus
$stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE id_destinataire = ? AND lu = 0");
$stmt->execute([$_SESSION['user_id']]);
$non_lus = (int)$stmt->fetch()['total'];

// ===== VARIABLES POUR LA SIDEBAR PARTAGÉE =====
$current_page = basename($_SERVER['PHP_SELF']);
$total_actualites = 0;
try {
    $total_actualites = (int)$pdo->query("SELECT COUNT(*) FROM actualites WHERE publie = 1")->fetchColumn();
} catch (PDOException $e) {
    $total_actualites = 0;
}
$stats = [
    'eleves'      => $total_eleves,
    'classes'     => count($classes_liste),
    'personnel'   => 0,
    'enseignants' => 0,
    'utilisateurs'=> 0,
];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestion des Élèves - Centre Scolaire Henri Asnath</title>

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
                            <i class="fas fa-users me-2" style="color: #D4AF37;"></i>
                            Gestion des Élèves
                        </h4>
                        <p class="text-secondary small mb-0">
                            Gérez les informations des élèves du centre
                        </p>
                    </div>
                </div>

                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <!-- ✅ NOUVEL ÉLÈVE → page dédiée admin_inscription.php -->
                    <a href="admin_inscriptions.php"
                       class="btn btn-sm rounded-pill fw-semibold text-white"
                       style="background: #0A2540; border: none; padding: 8px 20px;">
                        <i class="fas fa-user-plus me-1" style="color: #D4AF37;"></i> Inscrire un nouvel élève
                    </a>

                    <!-- ✅ IMPRIMER → liste des élèves -->
                    <a href="admin_eleves.php?print=list" target="_blank"
                       class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: 1px solid rgba(10, 37, 64, 0.15); padding: 8px 18px;">
                        <i class="fas fa-print me-1"></i> Imprimer la liste
                    </a>
                </div>
            </div>

            <!-- ===== ALERTES ===== -->
            <?php if (isset($success)): ?>
                <div class="alert border-0 rounded-3 d-flex align-items-center mb-3"
                     style="background: #DCFCE7; color: #166534; border-left: 4px solid #10B981 !important;">
                    <i class="fas fa-check-circle me-2"></i>
                    <span class="small fw-medium flex-grow-1"><?= $success ?></span>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>
            <?php if (isset($error)): ?>
                <div class="alert border-0 rounded-3 d-flex align-items-center mb-3"
                     style="background: #FEE2E2; color: #991B1B; border-left: 4px solid #DC2626 !important;">
                    <i class="fas fa-exclamation-circle me-2"></i>
                    <span class="small fw-medium flex-grow-1"><?= $error ?></span>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>
            <?php if (isset($info)): ?>
                <div class="alert border-0 rounded-3 d-flex align-items-center mb-3"
                     style="background: #DBEAFE; color: #1E40AF; border-left: 4px solid #3B82F6 !important;">
                    <i class="fas fa-info-circle me-2"></i>
                    <span class="small fw-medium flex-grow-1"><?= $info ?></span>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <!-- ===== STATISTIQUES ===== -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Actifs
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 1.1rem;">
                                <i class="fas fa-user-graduate"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;">
                            <?= number_format($total_eleves) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Élèves actifs</div>
                    </div>
                </div>

                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Inactifs
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(139, 92, 246, 0.12); color: #7C3AED; font-size: 1.1rem;">
                                <i class="fas fa-user-slash"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #7C3AED; letter-spacing: -0.5px;">
                            <?= number_format($total_eleves_inactifs) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Élèves inactifs</div>
                    </div>
                </div>

                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Familles
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 1.1rem;">
                                <i class="fas fa-users"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #B8941F; letter-spacing: -0.5px;">
                            <?= number_format($total_familles) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Familles distinctes</div>
                    </div>
                </div>

                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Classes
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.1rem;">
                                <i class="fas fa-door-open"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #059669; letter-spacing: -0.5px;">
                            <?= count($classes_liste) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Classes actives</div>
                    </div>
                </div>
            </div>

            <!-- ===== RECHERCHE ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <form method="GET" action="admin_eleves.php" class="row g-3 align-items-end">
                        <div class="col-md-4">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; letter-spacing: 0.04em; font-size: 0.75rem;">
                                <i class="fas fa-filter me-1" style="color: #D4AF37;"></i>Rechercher par
                            </label>
                            <select name="search_type" class="form-select rounded-3"
                                    style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                                <option value="nom" <?= $search_type === 'nom' ? 'selected' : '' ?>>Nom ou Prénom</option>
                                <option value="matricule" <?= $search_type === 'matricule' ? 'selected' : '' ?>>Matricule</option>
                                <option value="famille" <?= $search_type === 'famille' ? 'selected' : '' ?>>Famille</option>
                                <option value="classe" <?= $search_type === 'classe' ? 'selected' : '' ?>>Classe</option>
                                <option value="statut" <?= $search_type === 'statut' ? 'selected' : '' ?>>Statut</option>
                            </select>
                        </div>

                        <div class="col-md-5">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; letter-spacing: 0.04em; font-size: 0.75rem;">
                                <i class="fas fa-search me-1" style="color: #D4AF37;"></i>Terme de recherche
                            </label>
                            <input type="text" name="search" value="<?= htmlspecialchars($search_term) ?>"
                                   placeholder="Entrez un terme..."
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                        </div>

                        <div class="col-md-3 d-flex gap-2">
                            <button type="submit" class="btn rounded-3 fw-semibold flex-grow-1 text-white"
                                    style="background: #0A2540; border: none; padding: 10px 16px;">
                                <i class="fas fa-search me-1"></i> Rechercher
                            </button>
                            <?php if (!empty($search_term)): ?>
                                <a href="admin_eleves.php" class="btn rounded-3 fw-semibold"
                                   style="background: #F1F5F9; color: #64748B; border: none; padding: 10px 16px;"
                                   title="Réinitialiser">
                                    <i class="fas fa-times"></i>
                                </a>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>
            </div>

            <!-- ===== LISTE DES ÉLÈVES ===== -->
            <div class="card border-0 rounded-4 shadow-sm">
                <div class="card-body p-4">

                    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-list me-2" style="color: #D4AF37;"></i>
                            Liste des élèves
                            <span class="text-secondary fw-normal ms-1" style="font-size: 0.85rem;">
                                (<?= count($students) ?>)
                            </span>
                        </h6>
                    </div>

                    <?php if (empty($students)): ?>
                        <div class="text-center py-5" style="color: #94A3B8;">
                            <i class="fas fa-user-slash d-block mb-3" style="font-size: 3rem; color: #CBD5E1;"></i>
                            <h5 class="fw-bold" style="color: #0A2540;">Aucun élève trouvé</h5>
                            <p class="small mb-3">Ajoutez un nouvel élève ou modifiez vos filtres de recherche.</p>
                            <a href="admin_inscription.php"
                               class="btn rounded-pill fw-semibold text-white px-4"
                               style="background: #0A2540; border: none;">
                                <i class="fas fa-user-plus me-1" style="color: #D4AF37;"></i> Inscrire un élève
                            </a>
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table align-middle mb-0">
                                <thead>
                                    <tr class="border-bottom">
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Photo</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Matricule</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Nom & Prénom</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Sexe</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Naissance</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Classe</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Famille</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Statut</th>
                                        <th class="text-end text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($students as $s): ?>
                                        <tr class="border-bottom">
                                            <td>
                                                <?php if (!empty($s['photo']) && file_exists($s['photo'])): ?>
                                                    <img src="<?= htmlspecialchars($s['photo']) ?>" alt="Photo"
                                                         style="width: 40px; height: 40px; object-fit: cover; border-radius: 50%; border: 2px solid #E2E8F0;">
                                                <?php else: ?>
                                                    <div class="d-flex align-items-center justify-content-center rounded-circle fw-bold"
                                                         style="width: 40px; height: 40px; background: #F1F5F9; color: #64748B; font-size: 0.9rem;">
                                                        <?= strtoupper(substr($s['prenom'] ?? 'E', 0, 1)) ?>
                                                    </div>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <strong style="color: #0A2540; font-size: 0.85rem;">
                                                    <?= htmlspecialchars($s['matricule']) ?>
                                                </strong>
                                            </td>
                                            <td style="font-size: 0.9rem;">
                                                <?= htmlspecialchars($s['nom'] . ' ' . $s['prenom']) ?>
                                            </td>
                                            <td>
                                                <span class="fw-bold" style="color: <?= $s['sexe'] === 'M' ? '#3B82F6' : '#EC4899' ?>;">
                                                    <?= $s['sexe'] === 'M' ? '♂ M' : '♀ F' ?>
                                                </span>
                                            </td>
                                            <td class="small text-secondary">
                                                <?= date('d/m/Y', strtotime($s['date_naissance'])) ?>
                                            </td>
                                            <td>
                                                <?php if (!empty($s['classe'])): ?>
                                                    <span class="badge rounded-pill fw-semibold"
                                                          style="background: #FEF3C7; color: #92400E; font-size: 0.7rem; padding: 5px 12px;">
                                                        <?= htmlspecialchars($s['classe']) ?>
                                                    </span>
                                                <?php else: ?>
                                                    <span class="text-secondary small">—</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if (!empty($s['famille'])): ?>
                                                    <a href="admin_eleves.php?search_type=famille&search=<?= urlencode($s['famille']) ?>"
                                                       class="badge rounded-pill fw-semibold text-decoration-none"
                                                       style="background: #F0F4FF; color: #1E3A8A; font-size: 0.7rem; padding: 5px 12px;">
                                                        <i class="fas fa-users me-1"></i><?= htmlspecialchars($s['famille']) ?>
                                                    </a>
                                                <?php else: ?>
                                                    <span class="text-secondary small">—</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php
                                                $statut = $s['statut'] ?? 'ACTIF';
                                                $couleurs_statut = [
                                                    'ACTIF'    => ['bg' => '#DCFCE7', 'color' => '#166534'],
                                                    'TRANSFERT'=> ['bg' => '#FEF3C7', 'color' => '#92400E'],
                                                    'EXCLU'    => ['bg' => '#FEE2E2', 'color' => '#991B1B'],
                                                    'DIPLOMÉ'  => ['bg' => '#DBEAFE', 'color' => '#1E40AF'],
                                                    'DIPLOME'  => ['bg' => '#DBEAFE', 'color' => '#1E40AF'],
                                                    'ABANDON'  => ['bg' => '#F1F5F9', 'color' => '#475569'],
                                                ];
                                                $c = $couleurs_statut[$statut] ?? ['bg' => '#F1F5F9', 'color' => '#475569'];
                                                ?>
                                                <span class="badge rounded-pill fw-semibold"
                                                      style="background: <?= $c['bg'] ?>; color: <?= $c['color'] ?>; font-size: 0.7rem; padding: 5px 12px;">
                                                    <?= htmlspecialchars($statut) ?>
                                                </span>
                                            </td>
                                            <td class="text-end">
                                                <div class="d-inline-flex gap-1">
                                                    <a href="admin_eleves.php?action=edit&id=<?= $s[$primary_key] ?>"
                                                       class="btn btn-sm rounded-3"
                                                       style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none;"
                                                       title="Modifier">
                                                        <i class="fas fa-edit"></i>
                                                    </a>
                                                    <a href="admin_eleves.php?print=fiche&id=<?= $s[$primary_key] ?>"
                                                       target="_blank"
                                                       class="btn btn-sm rounded-3"
                                                       style="background: #EDE9FE; color: #6D28D9; border: none;"
                                                       title="Fiche individuelle">
                                                        <i class="fas fa-file-alt"></i>
                                                    </a>
                                                    <a href="admin_eleves.php?action=delete&id=<?= $s[$primary_key] ?>"
                                                       class="btn btn-sm rounded-3"
                                                       style="background: #FEE2E2; color: #DC2626; border: none;"
                                                       title="Supprimer"
                                                       onclick="return confirm('Êtes-vous sûr de vouloir supprimer cet élève ?');">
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

<!-- ============================================================ -->
<!-- ===== MODAL MODIFICATION UNIQUEMENT ===== -->
<!-- ============================================================ -->
<div class="modal fade" id="studentModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 rounded-4 overflow-hidden">

            <div class="modal-header text-white border-0"
                 style="background: linear-gradient(135deg, #0A2540 0%, #1E3A5F 100%);">
                <h5 class="modal-title fw-bold">
                    <i class="fas fa-user-edit me-2" style="color: #D4AF37;"></i>
                    Modifier l'Élève
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>

            <div class="modal-body p-4">
                <form method="POST" action="admin_eleves.php" enctype="multipart/form-data">
                    <input type="hidden" name="edit_id" value="<?= $edit_student[$primary_key] ?? 0 ?>">
                    <input type="hidden" name="photo_actuelle" value="<?= htmlspecialchars($edit_student['photo'] ?? '') ?>">

                    <div class="row g-3">

                        <div class="col-md-6">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.75rem; letter-spacing: 0.04em;">
                                <i class="fas fa-barcode me-1" style="color: #D4AF37;"></i>Matricule <span class="text-danger">*</span>
                            </label>
                            <input type="text" name="matricule" required
                                   value="<?= htmlspecialchars($edit_student['matricule'] ?? generateMatricule()) ?>"
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.75rem; letter-spacing: 0.04em;">
                                <i class="fas fa-user me-1" style="color: #D4AF37;"></i>Nom <span class="text-danger">*</span>
                            </label>
                            <input type="text" name="nom" required
                                   value="<?= htmlspecialchars($edit_student['nom'] ?? '') ?>"
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.75rem; letter-spacing: 0.04em;">
                                <i class="fas fa-user me-1" style="color: #D4AF37;"></i>Prénom <span class="text-danger">*</span>
                            </label>
                            <input type="text" name="prenom" required
                                   value="<?= htmlspecialchars($edit_student['prenom'] ?? '') ?>"
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.75rem; letter-spacing: 0.04em;">
                                <i class="fas fa-calendar-alt me-1" style="color: #D4AF37;"></i>Date de naissance <span class="text-danger">*</span>
                            </label>
                            <input type="date" name="date_naissance" required
                                   value="<?= $edit_student['date_naissance'] ?? '' ?>"
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.75rem; letter-spacing: 0.04em;">
                                <i class="fas fa-venus-mars me-1" style="color: #D4AF37;"></i>Sexe <span class="text-danger">*</span>
                            </label>
                            <select name="sexe" required class="form-select rounded-3"
                                    style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                                <option value="M" <?= ($edit_student['sexe'] ?? '') === 'M' ? 'selected' : '' ?>>Masculin</option>
                                <option value="F" <?= ($edit_student['sexe'] ?? '') === 'F' ? 'selected' : '' ?>>Féminin</option>
                            </select>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.75rem; letter-spacing: 0.04em;">
                                <i class="fas fa-map-marker-alt me-1" style="color: #D4AF37;"></i>Lieu de naissance
                            </label>
                            <input type="text" name="lieu_naissance"
                                   value="<?= htmlspecialchars($edit_student['lieu_naissance'] ?? '') ?>"
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                        </div>

                        <div class="col-12">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.75rem; letter-spacing: 0.04em;">
                                <i class="fas fa-door-open me-1" style="color: #D4AF37;"></i>Classe
                            </label>
                            <select name="id_classe" class="form-select rounded-3"
                                    style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                                <option value="">-- Sélectionner une classe --</option>
                                <?php foreach ($classes as $classe_option): ?>
                                    <option value="<?= (int)$classe_option['id_classe'] ?>"
                                        <?= ((int)($edit_student['id_classe'] ?? 0) === (int)$classe_option['id_classe']) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($classe_option['libelle']) ?><?= !empty($classe_option['niveau_libelle']) ? ' — ' . htmlspecialchars($classe_option['niveau_libelle']) : '' ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-12">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.75rem; letter-spacing: 0.04em;">
                                <i class="fas fa-users me-1" style="color: #D4AF37;"></i>Famille
                            </label>
                            <input type="text" name="famille" placeholder="Nom de la famille"
                                   value="<?= htmlspecialchars($edit_student['famille'] ?? '') ?>"
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.75rem; letter-spacing: 0.04em;">
                                <i class="fas fa-info-circle me-1" style="color: #D4AF37;"></i>Statut
                            </label>
                            <select name="statut" class="form-select rounded-3"
                                    style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                                <?php foreach (['ACTIF', 'TRANSFERT', 'EXCLU', 'DIPLOMÉ', 'ABANDON'] as $opt): ?>
                                    <option value="<?= $opt ?>" <?= ($edit_student['statut'] ?? 'ACTIF') === $opt ? 'selected' : '' ?>>
                                        <?= $opt ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-12">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.75rem; letter-spacing: 0.04em;">
                                <i class="fas fa-home me-1" style="color: #D4AF37;"></i>Adresse
                            </label>
                            <textarea name="adresse" rows="2" class="form-control rounded-3"
                                      style="border: 2px solid #E2E8F0; padding: 10px 14px;"><?= htmlspecialchars($edit_student['adresse'] ?? '') ?></textarea>
                        </div>

                        <div class="col-12">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.75rem; letter-spacing: 0.04em;">
                                <i class="fas fa-camera me-1" style="color: #D4AF37;"></i>Photo d'identité
                            </label>
                            <input type="file" name="photo" accept="image/*" class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 8px 14px;">
                            <?php if (!empty($edit_student['photo']) && file_exists($edit_student['photo'])): ?>
                                <div class="mt-2 d-flex align-items-center gap-2">
                                    <small class="text-secondary">Photo actuelle :</small>
                                    <img src="<?= htmlspecialchars($edit_student['photo']) ?>" alt="Aperçu"
                                         style="width: 60px; height: 60px; object-fit: cover; border-radius: 8px; border: 2px solid #E2E8F0;">
                                </div>
                            <?php endif; ?>
                        </div>

                        <div class="col-12">
                            <button type="submit" class="btn w-100 rounded-3 fw-bold text-white"
                                    style="background: #0A2540; border: none; padding: 14px;">
                                <i class="fas fa-save me-2" style="color: #D4AF37;"></i>
                                Enregistrer les modifications
                            </button>
                        </div>

                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- ===== BOOTSTRAP JS ===== -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
// ===== MODAL DE MODIFICATION =====
document.addEventListener('DOMContentLoaded', function() {
    const modal = document.getElementById('studentModal');
    if (!modal) return;

    const bsModal = new bootstrap.Modal(modal);

    // ✅ Le modal ne s'ouvre QUE si on est en mode édition (action=edit)
    <?php if ($open_modal_on_load): ?>
        bsModal.show();
    <?php endif; ?>

    // ✅ À la fermeture en mode édition → nettoyer l'URL
    modal.addEventListener('hidden.bs.modal', function() {
        if (window.location.search.includes('action=edit')) {
            window.location.href = 'admin_eleves.php';
        }
    });
});
</script>

</body>
</html>