<?php
// admin_parametres_paie.php - Configuration des salaires et taux horaires

session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// ===== DÉTERMINER LE TYPE D'UTILISATEUR ET LES ACCÈS =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom         = $_SESSION['role_nom'] ?? '';
$user_id          = (int)$_SESSION['user_id'];

$acces_autorise  = false;
$roles_autorises = ['PROMOTEUR', 'DG', 'DGA', 'DAF'];

if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role 
        FROM utilisateurs u 
        JOIN roles r ON u.id_role = r.id_role 
        WHERE u.id_utilisateur = ?
    ");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch();

    if ($role && in_array($role['nom_role'], $roles_autorises)) {
        $acces_autorise = true;
        $role_nom = $role['nom_role'];
    }
} elseif ($type_utilisateur === 'personnel') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role
        FROM personnel_administratif p
        LEFT JOIN roles r ON p.id_role = r.id_role
        WHERE p.id_personnel = ? AND p.actif = 1
    ");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch();

    if ($role && in_array($role['nom_role'], $roles_autorises)) {
        $acces_autorise = true;
        $role_nom = $role['nom_role'];
    }
}

if (!$acces_autorise) {
    header('Location: acces_refuse.php');
    exit;
}

// ===== RÉCUPÉRATION DE L'UTILISATEUR CONNECTÉ (selon son type) =====
$user = null;

if ($type_utilisateur === 'personnel') {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch();
} elseif ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("
        SELECT u.*, r.nom_role 
        FROM utilisateurs u
        LEFT JOIN roles r ON u.id_role = r.id_role
        WHERE u.id_utilisateur = ?
    ");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch();
    if ($user && !empty($user['nom_role'])) {
        $role_nom = $user['nom_role'];
    }
}

// Fallback : utilise la session si la BDD ne renvoie rien
if (!$user) {
    $user = [
        'nom'    => $_SESSION['nom']    ?? '',
        'prenom' => $_SESSION['prenom'] ?? ''
    ];
}

// Variables sidebar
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

// ===== TRAITEMENT DU FORMULAIRE =====
$message = '';
$message_type = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'save') {
        $id_param     = (int)($_POST['id_param'] ?? 0);
        $type_employe = $_POST['type_employe'] ?? 'enseignant';

        $id_niveau = in_array($type_employe, ['enseignant', 'prestataire']) ? (int)($_POST['id_niveau'] ?? 0) : null;
        $id_role   = ($type_employe === 'personnel') ? (int)($_POST['id_role'] ?? 0) : null;

        $salaire_fixe             = (float)str_replace(',', '.', $_POST['salaire_fixe'] ?? 0);
        $penalite_retard_minute   = (float)str_replace(',', '.', $_POST['penalite_retard_minute'] ?? 0);
        $seuil_retard_annulation  = (int)($_POST['seuil_retard_annulation'] ?? 10);

        if ($salaire_fixe < 0 || $penalite_retard_minute < 0) {
            $message = "❌ Le montant (salaire ou taux horaire) et la pénalité doivent être positifs.";
            $message_type = 'danger';
        } else {
            try {
                if ($id_param > 0) {
                    $stmt = $pdo->prepare("
                        UPDATE parametres_paie SET
                            id_niveau = ?,
                            id_role = ?,
                            type_employe = ?,
                            salaire_fixe = ?,
                            penalite_retard_minute = ?,
                            seuil_retard_annulation = ?
                        WHERE id_param = ?
                    ");
                    $stmt->execute([
                        $id_niveau, $id_role, $type_employe, $salaire_fixe,
                        $penalite_retard_minute, $seuil_retard_annulation, $id_param
                    ]);
                    $message = "✅ Paramètres mis à jour avec succès !";
                    $message_type = 'success';
                } else {
                    if ($type_employe === 'personnel') {
                        $stmt = $pdo->prepare("SELECT id_param FROM parametres_paie WHERE id_role = ? AND type_employe = 'personnel'");
                        $stmt->execute([$id_role]);
                    } else {
                        $stmt = $pdo->prepare("SELECT id_param FROM parametres_paie WHERE id_niveau = ? AND type_employe = ?");
                        $stmt->execute([$id_niveau, $type_employe]);
                    }

                    if ($stmt->fetch()) {
                        throw new Exception("Une configuration existe déjà pour ce type et ce profil.");
                    }

                    $stmt = $pdo->prepare("
                        INSERT INTO parametres_paie (
                            id_niveau, id_role, type_employe, salaire_fixe,
                            penalite_retard_minute, seuil_retard_annulation
                        ) VALUES (?, ?, ?, ?, ?, ?)
                    ");
                    $stmt->execute([
                        $id_niveau, $id_role, $type_employe, $salaire_fixe,
                        $penalite_retard_minute, $seuil_retard_annulation
                    ]);
                    $message = "✅ Paramètres ajoutés avec succès !";
                    $message_type = 'success';
                }
            } catch (Exception $e) {
                $message = "❌ " . $e->getMessage();
                $message_type = 'danger';
            } catch (PDOException $e) {
                $message = "❌ Erreur base de données : " . $e->getMessage();
                $message_type = 'danger';
            }
        }
    }

    if ($action === 'delete') {
        $id_param = (int)($_POST['id_param'] ?? 0);
        if ($id_param > 0) {
            try {
                $stmt = $pdo->prepare("DELETE FROM parametres_paie WHERE id_param = ?");
                $stmt->execute([$id_param]);
                $message = "🗑️ Configuration supprimée !";
                $message_type = 'success';
            } catch (PDOException $e) {
                $message = "❌ Erreur lors de la suppression : " . $e->getMessage();
                $message_type = 'danger';
            }
        }
    }
}

// ===== RÉCUPÉRATION DES LISTES =====
$niveaux = [];
try {
    $stmt = $pdo->query("SELECT * FROM niveaux ORDER BY libelle");
    $niveaux = $stmt->fetchAll();
} catch (PDOException $e) {
    $niveaux = [];
}

$roles = [];
try {
    $stmt = $pdo->query("SELECT * FROM roles ORDER BY nom_role");
    $roles = $stmt->fetchAll();
} catch (PDOException $e) {
    $roles = [];
}

$params = [];
try {
    $stmt = $pdo->query("
        SELECT pp.*, n.libelle as niveau_libelle, r.nom_role as role_libelle
        FROM parametres_paie pp
        LEFT JOIN niveaux n ON pp.id_niveau = n.id_niveau
        LEFT JOIN roles r ON pp.id_role = r.id_role
        ORDER BY pp.type_employe, n.libelle, r.nom_role
    ");
    $params = $stmt->fetchAll();
} catch (PDOException $e) {
    $params = [];
}

$edit_param = null;
if (isset($_GET['edit']) && is_numeric($_GET['edit'])) {
    $stmt = $pdo->prepare("SELECT * FROM parametres_paie WHERE id_param = ?");
    $stmt->execute([(int)$_GET['edit']]);
    $edit_param = $stmt->fetch();
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Paramètres des salaires - Centre Scolaire Henri Asnath</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        .fw-black { font-weight: 900 !important; }
        .min-w-0  { min-width: 0 !important; }
        @media (min-width: 992px) { main { margin-left: 260px !important; } }
        body { font-family: 'Inter', sans-serif; background: #F1F5F9; color: #1e293b; }
    </style>
</head>
<body>

<div class="d-flex" style="min-height: 100vh;">

    <!-- SIDEBAR MOBILE -->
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
                <a href="<?= htmlspecialchars($lien_dashboard) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-tachometer-alt" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
                <a href="admin_inscriptions.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-clipboard-list" style="width: 20px; text-align: center;"></i> Inscriptions</a>
                <a href="admin_paiements.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-money-bill-wave" style="width: 20px; text-align: center;"></i> Paiements</a>
                <a href="admin_liste_eleves.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-list" style="width: 20px; text-align: center;"></i> Liste des élèves</a>
                <a href="admin_frais.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-file-invoice-dollar" style="width: 20px; text-align: center;"></i> Frais scolaires</a>
                <a href="admin_salaire.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-coins" style="width: 20px; text-align: center;"></i> Salaires</a>
                <a href="admin_generer_paie.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-file-invoice" style="width: 20px; text-align: center;"></i> Fiches de paie</a>
                <a href="admin_parametres_paie.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-cog" style="width: 20px; text-align: center;"></i> Paramètres</a>
                <a href="admin_horaires_travail.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-clock" style="width: 20px; text-align: center;"></i> Horaires</a>
                <a href="recus.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-receipt" style="width: 20px; text-align: center;"></i> Reçus</a>

                <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mt-4 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
            </div>
        </div>
    </div>

    <!-- SIDEBAR DESKTOP -->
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
            <p class="text-uppercase fw-bold mb-2 px-2 mt-2" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Principal</p>
            <a href="<?= htmlspecialchars($lien_dashboard) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-tachometer-alt" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
            <a href="admin_inscriptions.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-clipboard-list" style="width: 20px; text-align: center;"></i> Inscriptions</a>
            <a href="admin_paiements.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-money-bill-wave" style="width: 20px; text-align: center;"></i> Paiements</a>
            <a href="admin_liste_eleves.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-list" style="width: 20px; text-align: center;"></i> Liste des élèves</a>
            <a href="admin_frais.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-file-invoice-dollar" style="width: 20px; text-align: center;"></i> Frais scolaires</a>
            <a href="admin_salaire.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-coins" style="width: 20px; text-align: center;"></i> Salaires</a>
            <a href="admin_generer_paie.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-file-invoice" style="width: 20px; text-align: center;"></i> Fiches de paie</a>
            <a href="admin_parametres_paie.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-cog" style="width: 20px; text-align: center;"></i> Paramètres</a>
            <a href="admin_horaires_travail.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-clock" style="width: 20px; text-align: center;"></i> Horaires</a>
            <a href="recus.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-receipt" style="width: 20px; text-align: center;"></i> Reçus</a>
        </nav>

        <div class="p-3 border-top border-white border-opacity-10">
            <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
        </div>
    </aside>

    <!-- ===== CONTENU PRINCIPAL ===== -->
    <main class="flex-grow-1" style="min-width: 0;">
        <div class="p-3 p-lg-4">

            <!-- TOP BAR -->
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
                <div class="d-flex align-items-center gap-3">
                    <button class="btn d-lg-none border-0 p-2" type="button"
                            data-bs-toggle="offcanvas" data-bs-target="#sidebarMobile"
                            style="background: white; box-shadow: 0 2px 10px rgba(0,0,0,0.08);">
                        <i class="fas fa-bars" style="color: #0A2540; font-size: 1.2rem;"></i>
                    </button>
                    <div>
                        <h4 class="fw-black mb-1" style="font-family: 'Playfair Display', serif; color: #0A2540;">
                            <i class="fas fa-cog me-2" style="color: #D4AF37;"></i>
                            Paramètres des salaires & tarifs
                            <span class="badge rounded-pill ms-2" style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; font-size: 0.65rem; padding: 5px 12px;"><?= htmlspecialchars($role_libelle) ?></span>
                        </h4>
                        <p class="text-secondary small mb-0">
                            Configuration des salaires, taux horaires et pénalités
                        </p>
                    </div>
                </div>
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <a href="admin_salaire.php"
                       class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: 1px solid rgba(10, 37, 64, 0.15); padding: 8px 18px;">
                        <i class="fas fa-arrow-left me-1"></i> Retour
                    </a>
                </div>
            </div>

            <?php if ($message): ?>
                <div class="alert alert-<?= $message_type ?> alert-dismissible fade show rounded-4 border-0 shadow-sm" role="alert">
                    <i class="fas <?= $message_type === 'success' ? 'fa-check-circle' : 'fa-exclamation-circle' ?> me-1"></i>
                    <?= $message ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <!-- Formulaire d'ajout / édition -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-header bg-white border-0 p-4">
                    <h5 class="fw-bold mb-0" style="color: #0A2540;">
                        <i class="fas fa-edit me-2" style="color: #D4AF37;"></i>
                        <?= $edit_param ? 'Modifier la configuration' : 'Ajouter une configuration de salaire / tarif' ?>
                    </h5>
                </div>
                <div class="card-body p-4">
                    <form method="POST" id="formParametres">
                        <input type="hidden" name="action" value="save">
                        <input type="hidden" name="id_param" value="<?= $edit_param['id_param'] ?? 0 ?>">

                        <div class="row g-3">
                            <div class="col-md-3">
                                <label class="form-label fw-semibold small text-uppercase" style="color:#0A2540; font-size:0.7rem; letter-spacing:0.05em;">
                                    Type d'employé <span class="text-danger">*</span>
                                </label>
                                <select name="type_employe" id="type_employe" class="form-select rounded-3" required>
                                    <option value="enseignant" <?= ($edit_param['type_employe'] ?? '') === 'enseignant' ? 'selected' : '' ?>>
                                        👨‍🏫 Enseignant permanent
                                    </option>
                                    <option value="prestataire" <?= ($edit_param['type_employe'] ?? '') === 'prestataire' ? 'selected' : '' ?>>
                                        ⏱️ Enseignant prestataire (à l'heure)
                                    </option>
                                    <option value="personnel" <?= ($edit_param['type_employe'] ?? '') === 'personnel' ? 'selected' : '' ?>>
                                        👔 Personnel administratif
                                    </option>
                                </select>
                            </div>

                            <!-- Bloc Niveau (Enseignants & Prestataires) -->
                            <div class="col-md-3" id="bloc_niveau">
                                <label class="form-label fw-semibold small text-uppercase" style="color:#0A2540; font-size:0.7rem; letter-spacing:0.05em;">
                                    Niveau / Cycle <span class="text-danger">*</span>
                                </label>
                                <select name="id_niveau" id="id_niveau" class="form-select rounded-3">
                                    <option value="">-- Sélectionner un niveau --</option>
                                    <?php foreach ($niveaux as $n): ?>
                                        <option value="<?= $n['id_niveau'] ?>" <?= ($edit_param['id_niveau'] ?? '') == $n['id_niveau'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($n['libelle']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <!-- Bloc Fonction/Rôle (Personnel) -->
                            <div class="col-md-3" id="bloc_role" style="display: none;">
                                <label class="form-label fw-semibold small text-uppercase" style="color:#0A2540; font-size:0.7rem; letter-spacing:0.05em;">
                                    Fonction / Rôle <span class="text-danger">*</span>
                                </label>
                                <select name="id_role" id="id_role" class="form-select rounded-3">
                                    <option value="">-- Sélectionner une fonction --</option>
                                    <?php foreach ($roles as $r): ?>
                                        <option value="<?= $r['id_role'] ?>" <?= ($edit_param['id_role'] ?? '') == $r['id_role'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($r['nom_role']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label fw-semibold small text-uppercase" style="color:#0A2540; font-size:0.7rem; letter-spacing:0.05em;">Libellé généré</label>
                                <input type="text" id="libelle_auto" class="form-control rounded-3" disabled value="---">
                                <small class="text-secondary" style="font-size: 0.72rem;">Type et périmètre d'application.</small>
                            </div>
                        </div>

                        <div class="row g-3 mt-2">
                            <div class="col-md-4">
                                <label class="form-label fw-semibold small text-uppercase" style="color:#0A2540; font-size:0.7rem; letter-spacing:0.05em;" id="label_salaire">
                                    Salaire fixe mensuel <span class="text-danger">*</span>
                                </label>
                                <div class="input-group">
                                    <input type="number" name="salaire_fixe" class="form-control rounded-start-3" step="0.01"
                                           value="<?= htmlspecialchars($edit_param['salaire_fixe'] ?? 0) ?>"
                                           placeholder="0" required>
                                    <span class="input-group-text rounded-end-3" id="unit_salaire">FCFA</span>
                                </div>
                                <small class="text-secondary" style="font-size: 0.72rem;" id="help_salaire">Base salariale fixe mensuelle</small>
                            </div>

                            <div class="col-md-4">
                                <label class="form-label fw-semibold small text-uppercase" style="color:#0A2540; font-size:0.7rem; letter-spacing:0.05em;" id="label_penalite">
                                    Pénalité / min
                                </label>
                                <div class="input-group">
                                    <input type="number" name="penalite_retard_minute" class="form-control rounded-start-3" step="0.01"
                                           value="<?= htmlspecialchars($edit_param['penalite_retard_minute'] ?? 0) ?>"
                                           placeholder="0">
                                    <span class="input-group-text rounded-end-3">FCFA</span>
                                </div>
                                <small class="text-secondary" style="font-size: 0.72rem;" id="help_penalite">Retenue financière par minute de retard</small>
                            </div>

                            <div class="col-md-4">
                                <label class="form-label fw-semibold small text-uppercase" style="color:#0A2540; font-size:0.7rem; letter-spacing:0.05em;" id="label_seuil">
                                    Seuil de tolérance
                                </label>
                                <div class="input-group">
                                    <input type="number" name="seuil_retard_annulation" class="form-control rounded-start-3"
                                           value="<?= htmlspecialchars($edit_param['seuil_retard_annulation'] ?? 10) ?>">
                                    <span class="input-group-text rounded-end-3">min</span>
                                </div>
                                <small class="text-secondary" style="font-size: 0.72rem;" id="help_seuil">Au-delà de cette tolérance, l'heure en cours est annulée (prestataires)</small>
                            </div>
                        </div>

                        <div class="mt-4 d-flex gap-2 flex-wrap">
                            <button type="submit" class="btn rounded-pill fw-semibold px-4"
                                    style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none;">
                                <i class="fas fa-save me-1"></i> <?= $edit_param ? 'Mettre à jour' : 'Enregistrer' ?>
                            </button>
                            <?php if ($edit_param): ?>
                                <a href="admin_parametres_paie.php" class="btn rounded-pill fw-semibold px-4"
                                   style="background: #94a3b8; color: white; border: none;">
                                    <i class="fas fa-times me-1"></i> Annuler
                                </a>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Liste des configurations -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-header bg-white border-0 p-4 d-flex justify-content-between align-items-center">
                    <h5 class="fw-bold mb-0" style="color: #0A2540;">
                        <i class="fas fa-list me-2" style="color: #D4AF37;"></i>
                        Liste des configurations salariales
                        <span class="badge rounded-pill ms-2" style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.7rem; padding: 5px 12px;"><?= count($params) ?></span>
                    </h5>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead style="background:#F8FAFC;">
                            <tr style="font-size:0.78rem; text-transform:uppercase; letter-spacing:0.04em; color:#64748B;">
                                <th class="ps-4">Type</th>
                                <th>Niveau / Fonction</th>
                                <th>Base / Taux horaire</th>
                                <th>Pénalité/min</th>
                                <th>Tolérance Retard</th>
                                <th class="pe-4">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($params)): ?>
                                <tr>
                                    <td colspan="6" class="text-center p-5">
                                        <i class="fas fa-cog fa-3x mb-2" style="color:#CBD5E1;"></i>
                                        <p class="text-muted mb-0">Aucune configuration enregistrée</p>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($params as $p): ?>
                                    <tr>
                                        <td class="ps-4">
                                            <?php if ($p['type_employe'] === 'enseignant'): ?>
                                                <span class="badge rounded-pill bg-primary-subtle text-primary-emphasis">👨‍🏫 Permanent</span>
                                            <?php elseif ($p['type_employe'] === 'prestataire'): ?>
                                                <span class="badge rounded-pill bg-warning-subtle text-warning-emphasis">⏱️ Prestataire</span>
                                            <?php else: ?>
                                                <span class="badge rounded-pill bg-success-subtle text-success-emphasis">👔 Personnel</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if (in_array($p['type_employe'], ['enseignant', 'prestataire'])): ?>
                                                <strong style="color: #0A2540;"><?= htmlspecialchars($p['niveau_libelle'] ?? 'Tous niveaux') ?></strong>
                                            <?php else: ?>
                                                <strong style="color: #0A2540;"><?= htmlspecialchars($p['role_libelle'] ?? 'Toutes fonctions') ?></strong>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="fw-semibold" style="color: #0A2540;">
                                                <?= number_format($p['salaire_fixe'], 0, ',', ' ') ?> FCFA
                                            </span>
                                            <?= $p['type_employe'] === 'prestataire' ? '<small class="text-secondary">/ horaire</small>' : '' ?>
                                        </td>
                                        <td><?= number_format($p['penalite_retard_minute'], 0, ',', ' ') ?> FCFA</td>
                                        <td>
                                            <?= $p['seuil_retard_annulation'] ?> min
                                            <?php if ($p['type_employe'] === 'prestataire'): ?>
                                                <small class="text-secondary d-block">(Heure annulée si dépassé)</small>
                                            <?php endif; ?>
                                        </td>
                                        <td class="pe-4">
                                            <div class="d-flex gap-2">
                                                <a href="?edit=<?= $p['id_param'] ?>"
                                                   class="btn btn-sm rounded-circle d-flex align-items-center justify-content-center"
                                                   style="width: 34px; height: 34px; background: #FEF3C7; color: #92400E; border: none;"
                                                   title="Modifier">
                                                    <i class="fas fa-edit"></i>
                                                </a>
                                                <form method="POST" class="d-inline" onsubmit="return confirm('Voulez-vous vraiment supprimer cette configuration ?')">
                                                    <input type="hidden" name="action" value="delete">
                                                    <input type="hidden" name="id_param" value="<?= $p['id_param'] ?>">
                                                    <button type="submit"
                                                            class="btn btn-sm rounded-circle d-flex align-items-center justify-content-center"
                                                            style="width: 34px; height: 34px; background: #FEE2E2; color: #DC2626; border: none;"
                                                            title="Supprimer">
                                                        <i class="fas fa-trash"></i>
                                                    </button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Note explicative -->
            <div class="card border-0 rounded-4 shadow-sm" style="border-left: 4px solid #0A2540 !important;">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                        <i class="fas fa-info-circle me-2" style="color: #D4AF37;"></i>
                        Règles d'application de la paie
                    </h6>
                    <ul class="mb-0 small text-secondary">
                        <li><strong style="color:#0A2540;">Permanents :</strong> Salaire mensuel fixe calculé selon le niveau ou le cycle d'affectation.</li>
                        <li><strong style="color:#0A2540;">Prestataires :</strong> Payés au taux horaire. Un retard de plus de <u><?= $edit_param['seuil_retard_annulation'] ?? 10 ?> minutes</u> annule le paiement du créneau horaire en cours. Les créneaux suivants restent comptabilisés dès l'arrivée de l'enseignant.</li>
                        <li><strong style="color:#0A2540;">Personnel administratif :</strong> Payé sur la base d'un forfait fixe mensuel par rôle/fonction.</li>
                    </ul>
                </div>
            </div>

            <div class="text-center text-secondary py-4 mt-4 border-top">
                <small>&copy; <?= date('Y') ?> Centre Scolaire Henri Asnath — Tous droits réservés</small>
            </div>
        </div>
    </main>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const typeSelect = document.getElementById('type_employe');
    const blocNiveau = document.getElementById('bloc_niveau');
    const blocRole = document.getElementById('bloc_role');
    const selectNiveau = document.getElementById('id_niveau');
    const selectRole = document.getElementById('id_role');
    const inputLibelle = document.getElementById('libelle_auto');
    const labelSalaire = document.getElementById('label_salaire');
    const helpSalaire = document.getElementById('help_salaire');
    const unitSalaire = document.getElementById('unit_salaire');
    const helpSeuil = document.getElementById('help_seuil');

    function updateForm() {
        const type = typeSelect.value;

        if (type === 'enseignant') {
            blocNiveau.style.display = 'block';
            blocRole.style.display = 'none';
            selectNiveau.required = true;
            selectRole.required = false;

            labelSalaire.innerHTML = 'Salaire fixe mensuel <span class="text-danger">*</span>';
            helpSalaire.textContent = 'Base salariale mensuelle du permanent';
            unitSalaire.textContent = 'FCFA';
            helpSeuil.textContent = 'Seuil de retard toléré avant déduction financière';

        } else if (type === 'prestataire') {
            blocNiveau.style.display = 'block';
            blocRole.style.display = 'none';
            selectNiveau.required = true;
            selectRole.required = false;

            labelSalaire.innerHTML = 'Taux horaire <span class="text-danger">*</span>';
            helpSalaire.textContent = 'Montant payé par heure de cours effectuée';
            unitSalaire.textContent = 'FCFA / h';
            helpSeuil.textContent = 'Au-delà de ce délai, l\'heure de cours en cours est annulée';

        } else {
            blocNiveau.style.display = 'none';
            blocRole.style.display = 'block';
            selectNiveau.required = false;
            selectRole.required = true;

            labelSalaire.innerHTML = 'Salaire fixe mensuel <span class="text-danger">*</span>';
            helpSalaire.textContent = 'Base salariale mensuelle du personnel administratif';
            unitSalaire.textContent = 'FCFA';
            helpSeuil.textContent = 'Seuil de retard toléré avant déduction financière';
        }

        updateLibelle();
    }

    function updateLibelle() {
        const type = typeSelect.value;
        if (type === 'enseignant') {
            const opt = selectNiveau.options[selectNiveau.selectedIndex];
            const text = (opt && opt.value) ? opt.text.trim() : 'Sélectionner un niveau';
            inputLibelle.value = 'Enseignant permanent - ' + text;
        } else if (type === 'prestataire') {
            const opt = selectNiveau.options[selectNiveau.selectedIndex];
            const text = (opt && opt.value) ? opt.text.trim() : 'Sélectionner un niveau';
            inputLibelle.value = 'Enseignant prestataire - ' + text;
        } else {
            const opt = selectRole.options[selectRole.selectedIndex];
            const text = (opt && opt.value) ? opt.text.trim() : 'Sélectionner une fonction';
            inputLibelle.value = 'Personnel administratif - ' + text;
        }
    }

    typeSelect.addEventListener('change', updateForm);
    selectNiveau.addEventListener('change', updateLibelle);
    selectRole.addEventListener('change', updateLibelle);

    updateForm();
});
</script>

</body>
</html>