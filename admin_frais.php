<?php
// admin_frais.php - Gestion des types de frais
session_start();

// Vérifier si l'utilisateur est connecté
if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';
require_once 'get_dashboard_url.php';

// ===== DÉTERMINER LE TYPE ET LE RÔLE DE L'UTILISATEUR =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';
$user_id = (int)($_SESSION['user_id'] ?? 0);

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

$roles_autorises = ['DAF', 'DG', 'DGA', 'PROMOTEUR'];

if(!in_array($role_nom, $roles_autorises)) {
    header('Location: acces_refuse.php');
    exit;
}

$dashboard_url = getDashboardUrl($role_nom, $type_utilisateur);

if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ? LIMIT 1");
} else {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ? AND actif = 1 LIMIT 1");
}
$stmt->execute([$user_id]);
$user = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

// ===== RÉCUPÉRER L'ANNÉE ACTIVE =====
$id_annee_default = null;
$annee_active_label = '';

try {
    $stmt = $pdo->query("SELECT id_annee, libelle FROM annees_scolaires WHERE active = 1 LIMIT 1");
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $id_annee_default = $row['id_annee'];
        $annee_active_label = $row['libelle'];
    } else {
        $stmt = $pdo->query("SELECT id_annee, libelle FROM annees_scolaires LIMIT 1");
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $id_annee_default = $row['id_annee'];
            $annee_active_label = $row['libelle'];
        }
    }
} catch(PDOException $e) {
    $id_annee_default = null;
    $annee_active_label = date('Y');
}

$annees_list = [];
try {
    $stmt = $pdo->query("SELECT id_annee, libelle, active FROM annees_scolaires ORDER BY id_annee DESC");
    $annees_list = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch(PDOException $e) {
    $annees_list = [];
}

$niveaux_list = [];
try {
    $stmt = $pdo->query("SELECT * FROM niveaux ORDER BY libelle");
    $niveaux_list = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch(PDOException $e) {
    $niveaux_list = [];
}

$classes_list = [];
try {
    $stmt = $pdo->query("SELECT c.id_classe, c.libelle, n.libelle as niveau_libelle 
                         FROM classes c 
                         LEFT JOIN niveaux n ON n.id_niveau = c.id_niveau 
                         ORDER BY n.libelle, c.libelle");
    $classes_list = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch(PDOException $e) {
    $classes_list = [];
}

$search_term = '';
$search_type = 'nom';
$frais_list = [];

if (isset($_GET['search']) && !empty($_GET['search'])) {
    $search_term = trim($_GET['search']);
    $search_type = $_GET['search_type'] ?? 'nom';

    try {
        switch($search_type) {
            case 'id':
                if (is_numeric($search_term)) {
                    $stmt = $pdo->prepare("SELECT * FROM types_frais WHERE id_type_frais = ? ORDER BY libelle");
                    $stmt->execute([$search_term]);
                } else {
                    $error = "L'ID doit être un nombre valide.";
                    $stmt = $pdo->query("SELECT * FROM types_frais ORDER BY libelle");
                }
                break;
            case 'nom':
                $stmt = $pdo->prepare("SELECT * FROM types_frais WHERE libelle LIKE ? ORDER BY libelle");
                $search_pattern = "%" . $search_term . "%";
                $stmt->execute([$search_pattern]);
                break;
            default:
                $stmt = $pdo->query("SELECT * FROM types_frais ORDER BY libelle");
        }
        $frais_list = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($frais_list) && !isset($error)) {
            $info = "Aucun type de frais trouvé pour : '" . htmlspecialchars($search_term) . "'";
        }
    } catch(PDOException $e) {
        $error = "Erreur lors de la recherche : " . $e->getMessage();
        $stmt = $pdo->query("SELECT * FROM types_frais ORDER BY libelle");
        $frais_list = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
} else {
    try {
        $stmt = $pdo->query("SELECT * FROM types_frais ORDER BY libelle");
        $frais_list = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch(PDOException $e) {
        $error = "Erreur lors de la récupération des types de frais : " . $e->getMessage();
    }
}

$action = $_GET['action'] ?? '';
$id = (int)($_GET['id'] ?? 0);

if ($action === 'delete' && $id > 0) {
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) as total FROM paiements WHERE id_type_frais = ?");
        $stmt->execute([$id]);
        $count = $stmt->fetch(PDO::FETCH_ASSOC)['total'];

        if ($count > 0) {
            $error = "Impossible de supprimer ce type de frais car il est utilisé dans $count paiement(s).";
        } else {
            $stmt = $pdo->prepare("DELETE FROM types_frais WHERE id_type_frais = ?");
            $stmt->execute([$id]);
            $success = "Type de frais supprimé avec succès !";
            $stmt = $pdo->query("SELECT * FROM types_frais ORDER BY libelle");
            $frais_list = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch(PDOException $e) {
        $error = "Erreur lors de la suppression : " . $e->getMessage();
    }
}

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $libelle = trim($_POST['libelle'] ?? '');
    $montant = (float)str_replace(',', '.', $_POST['montant'] ?? '0');
    $id_annee = !empty($_POST['id_annee']) ? (int)$_POST['id_annee'] : null;
    $id_classe = !empty($_POST['id_classe']) ? (int)$_POST['id_classe'] : null;
    $id_niveau = !empty($_POST['id_niveau']) ? (int)$_POST['id_niveau'] : null;
    $obligatoire = isset($_POST['obligatoire']) ? 1 : 0;
    $edit_id = (int)($_POST['edit_id'] ?? 0);

    $errors = [];
    if (empty($libelle)) $errors[] = "Le nom du frais est obligatoire.";
    if ($montant <= 0) $errors[] = "Le montant doit être supérieur à 0.";
    if (empty($id_annee)) $errors[] = "Veuillez sélectionner une année scolaire.";

    if (empty($errors)) {
        try {
            if ($edit_id > 0) {
                $sql = "UPDATE types_frais SET 
                        libelle = ?, montant = ?, id_annee = ?, 
                        id_classe = ?, id_niveau = ?, obligatoire = ?
                        WHERE id_type_frais = ?";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([$libelle, $montant, $id_annee, $id_classe, $id_niveau, $obligatoire, $edit_id]);
                $success = "Type de frais modifié avec succès !";
            } else {
                $sql = "INSERT INTO types_frais (libelle, montant, id_annee, id_classe, id_niveau, obligatoire) 
                        VALUES (?, ?, ?, ?, ?, ?)";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([$libelle, $montant, $id_annee, $id_classe, $id_niveau, $obligatoire]);
                $success = "Type de frais ajouté avec succès !";
            }
            $stmt = $pdo->query("SELECT * FROM types_frais ORDER BY libelle");
            $frais_list = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch(PDOException $e) {
            $error = "Erreur lors de l'enregistrement : " . $e->getMessage();
        }
    } else {
        $error = implode("<br>", $errors);
    }
}

$edit_frais = null;
if ($action === 'edit' && $id > 0) {
    try {
        $stmt = $pdo->prepare("SELECT * FROM types_frais WHERE id_type_frais = ?");
        $stmt->execute([$id]);
        $edit_frais = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch(PDOException $e) {
        $error = "Erreur lors de la récupération : " . $e->getMessage();
    }
}

$total_frais = count($frais_list);
$obligatoire_count = 0;
foreach ($frais_list as $f) {
    if ($f['obligatoire'] == 1) $obligatoire_count++;
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestion des Frais Scolaires - CSHA</title>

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

        body { font-family: 'Inter', sans-serif; background: #F1F5F9; color: #1e293b; }

        .badge-soft {
            display: inline-block;
            padding: 4px 12px;
            border-radius: 50rem;
            font-size: 0.7rem;
            font-weight: 700;
        }
        .badge-soft.badge-annee    { background: #DBEAFE; color: #1E40AF; }
        .badge-soft.badge-classe   { background: #FEF3C7; color: #92400E; }
        .badge-soft.badge-niveau   { background: #EDE9FE; color: #5B21B6; }
        .badge-soft.badge-oui      { background: #DCFCE7; color: #166534; }
        .badge-soft.badge-non      { background: #FEE2E2; color: #991B1B; }
    </style>
</head>
<body>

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
                   style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Principal</p>
                <a href="<?= htmlspecialchars((string)$dashboard_url) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-tachometer-alt" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
                <a href="admin_frais.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-file-invoice-dollar" style="width: 20px; text-align: center;"></i> Frais scolaires</a>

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
                    <?= strtoupper(substr($user['prenom'] ?? 'U', 0, 1)) ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= htmlspecialchars(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? 'Utilisateur')) ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        <?= htmlspecialchars($role_nom ?: 'Gestionnaire') ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <p class="text-uppercase fw-bold mb-2 px-2 mt-2" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Principal</p>
            <a href="<?= htmlspecialchars((string)$dashboard_url) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-tachometer-alt" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
            <a href="admin_frais.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-file-invoice-dollar" style="width: 20px; text-align: center;"></i> Frais scolaires</a>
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
                            <i class="fas fa-file-invoice-dollar me-2" style="color: #D4AF37;"></i>
                            Gestion des Frais Scolaires
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-info-circle me-1" style="color: #D4AF37;"></i>
                            Configuration des types de frais par année, classe et niveau
                        </p>
                    </div>
                </div>

                <div class="d-flex align-items-center gap-2">
                    <div class="d-none d-md-flex align-items-center gap-2 px-3 py-2 rounded-pill"
                         style="background: white; box-shadow: 0 2px 10px rgba(0,0,0,0.05);">
                        <div class="d-flex align-items-center justify-content-center rounded-circle fw-bold"
                             style="width: 32px; height: 32px; background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; font-size: 0.8rem;">
                            <?= strtoupper(substr($user['prenom'] ?? 'U', 0, 1)) ?>
                        </div>
                        <div class="lh-1">
                            <div class="fw-bold" style="color: #0A2540; font-size: 0.8rem;">
                                <?= htmlspecialchars(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? 'Utilisateur')) ?>
                            </div>
                            <small class="text-secondary" style="font-size: 0.7rem;">
                                <?= htmlspecialchars($role_nom ?: 'Gestionnaire') ?>
                            </small>
                        </div>
                    </div>

                    <a href="logout.php"
                       class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(220, 38, 38, 0.08); color: #DC2626; border: 1px solid rgba(220, 38, 38, 0.15); padding: 8px 18px;">
                        <i class="fas fa-sign-out-alt me-1"></i> Déconnexion
                    </a>
                </div>
            </div>

            <!-- ===== ALERTES ===== -->
            <?php if (isset($error)): ?>
                <div class="alert alert-danger alert-dismissible fade show rounded-4 border-0 shadow-sm" role="alert">
                    <i class="fas fa-exclamation-circle me-1"></i> <?= $error ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>
            <?php if (isset($success)): ?>
                <div class="alert alert-success alert-dismissible fade show rounded-4 border-0 shadow-sm" role="alert">
                    <i class="fas fa-check-circle me-1"></i> <?= $success ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>
            <?php if (isset($info)): ?>
                <div class="alert alert-info alert-dismissible fade show rounded-4 border-0 shadow-sm" role="alert">
                    <i class="fas fa-info-circle me-1"></i> <?= $info ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <!-- ===== STATISTIQUES ===== -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #D4AF37 !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(212, 175, 55, 0.12); color: #B8941F; font-size: 1.3rem;">
                                <i class="fas fa-tags"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.4rem; color: #B8941F;"><?= $total_frais ?></div>
                        <div class="small text-secondary fw-semibold">Total Frais</div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #10B981 !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.3rem;">
                                <i class="fas fa-check-circle"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.4rem; color: #059669;"><?= $obligatoire_count ?></div>
                        <div class="small text-secondary fw-semibold">Frais obligatoires</div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #2563EB !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(37, 99, 235, 0.12); color: #2563EB; font-size: 1.3rem;">
                                <i class="fas fa-calendar"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.1rem; color: #2563EB;">
                            <?= !empty($annee_active_label) ? htmlspecialchars($annee_active_label) : date('Y') ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Année active</div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #8B5CF6 !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(139, 92, 246, 0.12); color: #7C3AED; font-size: 1.3rem;">
                                <i class="fas fa-school"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.4rem; color: #7C3AED;"><?= count($classes_list) ?></div>
                        <div class="small text-secondary fw-semibold">Classes</div>
                    </div>
                </div>
            </div>

            <!-- ===== RECHERCHE ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                        <i class="fas fa-search me-2" style="color: #D4AF37;"></i> Rechercher un frais
                    </h6>
                    <form method="GET" action="admin_frais.php" class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label fw-semibold small">Recherche</label>
                            <input type="text" name="search" class="form-control rounded-3"
                                   placeholder="Saisissez votre recherche..."
                                   value="<?= htmlspecialchars($search_term) ?>">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-semibold small">Type de recherche</label>
                            <select name="search_type" class="form-select rounded-3">
                                <option value="nom" <?= $search_type === 'nom' ? 'selected' : '' ?>>Nom</option>
                                <option value="id" <?= $search_type === 'id' ? 'selected' : '' ?>>ID</option>
                            </select>
                        </div>
                        <div class="col-md-3 d-flex align-items-end gap-2">
                            <button type="submit" class="btn rounded-pill fw-semibold flex-grow-1"
                                    style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 9px 16px;">
                                <i class="fas fa-search me-1"></i> Rechercher
                            </button>
                            <?php if (!empty($search_term)): ?>
                                <a href="admin_frais.php" class="btn rounded-pill fw-semibold"
                                   style="background: #94a3b8; color: white; border: none; padding: 9px 16px;">
                                    <i class="fas fa-times"></i>
                                </a>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>
            </div>

            <!-- ===== TABLEAU ===== -->
            <div class="card border-0 rounded-4 shadow-sm">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-list me-2" style="color: #D4AF37;"></i>
                            Liste des Types de Frais
                            <span class="badge rounded-pill ms-2"
                                  style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.7rem; padding: 5px 12px;">
                                <?= $total_frais ?>
                            </span>
                            <?php if (!empty($search_term)): ?>
                                <span class="badge rounded-pill ms-2"
                                      style="background: #DBEAFE; color: #1E40AF; font-size: 0.7rem; padding: 5px 12px;">
                                    <i class="fas fa-filter me-1"></i> <?= htmlspecialchars($search_term) ?>
                                </span>
                            <?php endif; ?>
                        </h6>
                        <button type="button" class="btn rounded-pill fw-semibold px-4"
                                id="openModalBtn"
                                style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 9px 20px;">
                            <i class="fas fa-plus me-1"></i> Ajouter un frais
                        </button>
                    </div>

                    <?php if (empty($frais_list)): ?>
                        <div class="text-center py-5 text-secondary">
                            <i class="fas fa-file-invoice-dollar" style="font-size: 2.5rem; color: #CBD5E1;"></i>
                            <h6 class="mt-3 fw-bold" style="color: #0A2540;">
                                <?= !empty($search_term) ? 'Aucun résultat trouvé' : 'Aucun type de frais' ?>
                            </h6>
                            <p class="small mb-0">
                                <?= !empty($search_term) ? 'Aucun type de frais ne correspond à votre recherche.' : 'Commencez par ajouter votre premier type de frais.' ?>
                            </p>
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">#</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">ID</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Nom</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Montant</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Année</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Classe</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Niveau</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Obligatoire</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($frais_list as $index => $frais):
                                        $annee_libelle = '';
                                        foreach ($annees_list as $a) {
                                            if ($a['id_annee'] == $frais['id_annee']) {
                                                $annee_libelle = $a['libelle'];
                                                break;
                                            }
                                        }

                                        $classe_libelle = '';
                                        $niveau_libelle = '';
                                        foreach ($classes_list as $c) {
                                            if ($c['id_classe'] == $frais['id_classe']) {
                                                $classe_libelle = $c['libelle'];
                                                $niveau_libelle = $c['niveau_libelle'] ?? '';
                                                break;
                                            }
                                        }

                                        if (empty($niveau_libelle) && !empty($frais['id_niveau'])) {
                                            foreach ($niveaux_list as $n) {
                                                if ($n['id_niveau'] == $frais['id_niveau']) {
                                                    $niveau_libelle = $n['libelle'];
                                                    break;
                                                }
                                            }
                                        }
                                    ?>
                                        <tr>
                                            <td class="text-secondary small"><?= $index + 1 ?></td>
                                            <td class="text-secondary small"><?= $frais['id_type_frais'] ?></td>
                                            <td><strong style="color: #0A2540;"><?= htmlspecialchars($frais['libelle']) ?></strong></td>
                                            <td class="text-end"><strong style="color: #DC2626;"><?= number_format((float)$frais['montant'], 0, ',', ' ') ?> FCFA</strong></td>
                                            <td>
                                                <span class="badge-soft badge-annee">
                                                    <?= htmlspecialchars($annee_libelle ?: 'Non définie') ?>
                                                </span>
                                            </td>
                                            <td>
                                                <?php if (!empty($classe_libelle)): ?>
                                                    <span class="badge-soft badge-classe"><?= htmlspecialchars($classe_libelle) ?></span>
                                                <?php else: ?>
                                                    <span class="text-secondary small">-</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if (!empty($niveau_libelle)): ?>
                                                    <span class="badge-soft badge-niveau"><?= htmlspecialchars($niveau_libelle) ?></span>
                                                <?php else: ?>
                                                    <span class="text-secondary small">-</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <span class="badge-soft badge-<?= $frais['obligatoire'] == 1 ? 'oui' : 'non' ?>">
                                                    <?= $frais['obligatoire'] == 1 ? '✅ Oui' : '❌ Non' ?>
                                                </span>
                                            </td>
                                            <td>
                                                <div class="d-flex gap-1 justify-content-end">
                                                    <a href="?action=edit&id=<?= $frais['id_type_frais'] ?>"
                                                       class="btn btn-sm rounded-circle d-flex align-items-center justify-content-center"
                                                       style="width: 34px; height: 34px; background: #DBEAFE; color: #2563EB; border: none;"
                                                       title="Modifier">
                                                        <i class="fas fa-edit"></i>
                                                    </a>
                                                    <a href="?action=delete&id=<?= $frais['id_type_frais'] ?>"
                                                       class="btn btn-sm rounded-circle d-flex align-items-center justify-content-center"
                                                       style="width: 34px; height: 34px; background: #FEE2E2; color: #DC2626; border: none;"
                                                       title="Supprimer"
                                                       onclick="return confirm('Êtes-vous sûr de vouloir supprimer ce type de frais ?')">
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
<!-- ===== MODAL BOOTSTRAP : AJOUT / MODIFICATION ===== -->
<!-- ============================================================ -->
<div class="modal fade" id="fraisModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 rounded-4 shadow-lg" style="border-top: 5px solid #D4AF37 !important;">
            <div class="modal-header border-bottom" style="border-color: #E2E8F0 !important;">
                <h5 class="modal-title fw-black" style="font-family: 'Playfair Display', serif; color: #0A2540;">
                    <i class="fas <?= $edit_frais ? 'fa-edit' : 'fa-plus-circle' ?> me-2" style="color: #D4AF37;"></i>
                    <?= $edit_frais ? 'Modifier le type de frais' : 'Ajouter un type de frais' ?>
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
            </div>

            <form method="POST" action="admin_frais.php" id="fraisForm">
                <input type="hidden" name="edit_id" value="<?= $edit_frais['id_type_frais'] ?? 0 ?>">

                <div class="modal-body p-4">
                    <div class="row g-3">
                        <div class="col-md-12">
                            <label class="form-label fw-semibold small">
                                <i class="fas fa-tag me-1" style="color: #D4AF37;"></i>
                                Nom du frais <span class="text-danger">*</span>
                            </label>
                            <input type="text" name="libelle" class="form-control rounded-3"
                                   value="<?= htmlspecialchars($edit_frais['libelle'] ?? '') ?>"
                                   placeholder="Ex: Frais d'inscription" required>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold small">
                                <i class="fas fa-money-bill me-1" style="color: #D4AF37;"></i>
                                Montant (FCFA) <span class="text-danger">*</span>
                            </label>
                            <input type="number" step="100" min="0" name="montant" class="form-control rounded-3"
                                   value="<?= htmlspecialchars($edit_frais['montant'] ?? '0') ?>" required>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold small">
                                <i class="fas fa-calendar me-1" style="color: #D4AF37;"></i>
                                Année scolaire <span class="text-danger">*</span>
                            </label>
                            <select name="id_annee" class="form-select rounded-3" required>
                                <option value="">-- Sélectionner --</option>
                                <?php foreach ($annees_list as $a): ?>
                                    <option value="<?= $a['id_annee'] ?>"
                                            <?= ($edit_frais['id_annee'] ?? $id_annee_default) == $a['id_annee'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($a['libelle']) ?> <?= $a['active'] ? '(Active)' : '' ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold small">
                                <i class="fas fa-school me-1" style="color: #D4AF37;"></i>
                                Classe concernée
                            </label>
                            <select name="id_classe" class="form-select rounded-3">
                                <option value="">-- Toutes les classes --</option>
                                <?php foreach ($classes_list as $c): ?>
                                    <option value="<?= $c['id_classe'] ?>"
                                            <?= ($edit_frais['id_classe'] ?? '') == $c['id_classe'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($c['libelle']) ?>
                                        <?= !empty($c['niveau_libelle']) ? '(' . htmlspecialchars($c['niveau_libelle']) . ')' : '' ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold small">
                                <i class="fas fa-layer-group me-1" style="color: #D4AF37;"></i>
                                Niveau concerné
                            </label>
                            <select name="id_niveau" class="form-select rounded-3">
                                <option value="">-- Tous les niveaux --</option>
                                <?php foreach ($niveaux_list as $n): ?>
                                    <option value="<?= $n['id_niveau'] ?>"
                                            <?= ($edit_frais['id_niveau'] ?? '') == $n['id_niveau'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($n['libelle']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-12">
                            <div class="form-check p-3 rounded-3" style="background: #F8FAFC; border: 1px solid #E2E8F0;">
                                <input type="checkbox" class="form-check-input" id="obligatoire"
                                       name="obligatoire" value="1"
                                       <?= ($edit_frais['obligatoire'] ?? 0) == 1 ? 'checked' : '' ?>>
                                <label class="form-check-label fw-semibold small ms-2" for="obligatoire">
                                    <i class="fas fa-check-circle me-1" style="color: #10B981;"></i>
                                    Ce frais est obligatoire pour tous les élèves
                                </label>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="modal-footer border-top" style="border-color: #E2E8F0 !important;">
                    <button type="button" class="btn rounded-pill fw-semibold px-4"
                            data-bs-dismiss="modal"
                            style="background: #94a3b8; color: white; border: none;">
                        <i class="fas fa-times me-1"></i> Annuler
                    </button>
                    <button type="submit" class="btn rounded-pill fw-semibold px-4"
                            style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none;">
                        <i class="fas fa-save me-1"></i> <?= $edit_frais ? 'Modifier' : 'Ajouter' ?>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ===== BOOTSTRAP JS ===== -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const modalEl = document.getElementById('fraisModal');
    const modal = new bootstrap.Modal(modalEl);
    const openBtn = document.getElementById('openModalBtn');

    if (openBtn) {
        openBtn.addEventListener('click', function() {
            modal.show();
        });
    }

    <?php if ($edit_frais): ?>
        modal.show();
    <?php endif; ?>

    // Validation du formulaire
    const form = document.getElementById('fraisForm');
    if (form) {
        form.addEventListener('submit', function(e) {
            const libelle = this.querySelector('[name="libelle"]').value.trim();
            const montant = parseFloat(this.querySelector('[name="montant"]').value);
            const id_annee = this.querySelector('[name="id_annee"]').value;

            if (!libelle) {
                e.preventDefault();
                alert('Veuillez saisir le nom du frais.');
                return false;
            }
            if (!montant || montant <= 0) {
                e.preventDefault();
                alert('Veuillez saisir un montant valide supérieur à 0.');
                return false;
            }
            if (!id_annee) {
                e.preventDefault();
                alert('Veuillez sélectionner une année scolaire.');
                return false;
            }
        });
    }
});
</script>

</body>
</html>