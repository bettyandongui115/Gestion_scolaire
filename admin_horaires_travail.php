<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// ✅ get_dashboard_url.php est optionnel — on l'inclut s'il existe
$has_helper = file_exists(__DIR__ . '/get_dashboard_url.php');
if ($has_helper) {
    require_once 'get_dashboard_url.php';
}

$pdo->exec("
    CREATE TABLE IF NOT EXISTS horaires_travail (
        id_horaire INT AUTO_INCREMENT PRIMARY KEY,
        type_cible ENUM('personnel', 'enseignant') NOT NULL,
        id_personnel INT NULL,
        id_enseignant INT NULL,
        id_niveau INT NULL,
        heure_arrivee TIME NOT NULL,
        heure_depart TIME NOT NULL,
        actif TINYINT(1) NOT NULL DEFAULT 1,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_type_cible (type_cible),
        KEY idx_id_personnel (id_personnel),
        KEY idx_id_enseignant (id_enseignant),
        KEY idx_id_niveau (id_niveau),
        CONSTRAINT fk_horaire_personnel FOREIGN KEY (id_personnel) REFERENCES personnel_administratif(id_personnel) ON DELETE CASCADE,
        CONSTRAINT fk_horaire_enseignant FOREIGN KEY (id_enseignant) REFERENCES enseignants(id_enseignant) ON DELETE CASCADE,
        CONSTRAINT fk_horaire_niveau FOREIGN KEY (id_niveau) REFERENCES niveaux(id_niveau) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

function columnExists(PDO $pdo, string $table, string $column): bool {
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
        $stmt->execute([$table, $column]);
        return (int)$stmt->fetchColumn() > 0;
    } catch (PDOException $e) {
        return false;
    }
}

$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';
$user_id = (int)$_SESSION['user_id'];

$acces_autorise = false;
$roles_autorises = ['PROMOTEUR', 'DG', 'DGA', 'DAF', 'SUPERVISEUR'];

if ($type_utilisateur == 'utilisateur') {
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
} elseif ($type_utilisateur == 'personnel') {
    $stmt = $pdo->prepare("
        SELECT p.*, r.nom_role
        FROM personnel_administratif p
        LEFT JOIN roles r ON p.id_role = r.id_role
        WHERE p.id_personnel = ? AND p.actif = 1
    ");
    $stmt->execute([$user_id]);
    $personnel = $stmt->fetch();
    if ($personnel && in_array($personnel['nom_role'], $roles_autorises)) {
        $acces_autorise = true;
        $role_nom = $personnel['nom_role'];
    }
}

if (!$acces_autorise) {
    header('Location: acces_refuse.php');
    exit;
}

// =====================================================
// ✅ DÉTECTION DYNAMIQUE DU TABLEAU DE BORD
// =====================================================
$dashboard_url = '';

if ($has_helper && function_exists('getDashboardUrl')) {
    $dashboard_url = getDashboardUrl($role_nom, $type_utilisateur);
}

if (empty($dashboard_url)) {
    $role_upper = strtoupper(trim($role_nom));

    $map_dashboards = [
        'SUPERVISEUR'             => 'admin_superviseur.php',
        'DAF'                     => 'admin_daf.php',
        'DG'                      => 'admin_dg.php',
        'DGA'                     => 'admin_dga.php',
        'PROMOTEUR'               => 'admin.php',
        'RESPONSABLE_PEDAGOGIQUE' => 'admin_responsable_dashboard.php',
        'DIRECTEUR_ETUDES'        => 'directeur_dashboard.php',
        'ADMIN'                   => 'admin.php',
        'GESTIONNAIRE'            => 'gestionnaire_dashboard.php',
        'COMPTABLE'               => 'admin_comptable.php',
        'CAISSE'                  => 'gestionnaire_dashboard.php',
        'ENSEIGNANT'              => 'enseignant_dashboard.php',
        'PARENT'                  => 'parent_dashboard.php',
    ];

    if (isset($map_dashboards[$role_upper])) {
        $dashboard_url = $map_dashboards[$role_upper];
    } else {
        $dashboard_url = 'index.php';
    }

    if (!file_exists(__DIR__ . '/' . $dashboard_url)) {
        if ($role_upper === 'RESPONSABLE_PEDAGOGIQUE' && file_exists(__DIR__ . '/admin_responsable_dashboard.php')) {
            $dashboard_url = 'admin_responsable_dashboard.php';
        } else {
            $dashboard_url = 'index.php';
        }
    }
}

$message = '';
$message_type = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];

    if ($action === 'save') {
        $id_horaire = (int)($_POST['id_horaire'] ?? 0);
        $type_cible = $_POST['type_cible'] ?? 'personnel';
        $id_personnel = !empty($_POST['id_personnel']) ? (int)$_POST['id_personnel'] : null;
        $id_enseignant = !empty($_POST['id_enseignant']) ? (int)$_POST['id_enseignant'] : null;
        $id_niveau = !empty($_POST['id_niveau']) ? (int)$_POST['id_niveau'] : null;
        $heure_arrivee = $_POST['heure_arrivee'] ?? '08:00';
        $heure_depart = $_POST['heure_depart'] ?? '17:00';
        $actif = isset($_POST['actif']) ? (int)$_POST['actif'] : 1;

        if ($type_cible === 'personnel') {
            $id_enseignant = null;
            if (!$id_personnel) {
                $message = '❌ Veuillez choisir un membre du personnel administratif.';
                $message_type = 'danger';
            }
        } else {
            $id_personnel = null;
            if (!$id_enseignant) {
                $message = '❌ Veuillez choisir un enseignant permanent.';
                $message_type = 'danger';
            }
        }

        if (empty($message)) {
            if ($heure_arrivee >= $heure_depart) {
                $message = '❌ L\'heure de départ doit être supérieure à l\'heure d\'arrivée.';
                $message_type = 'danger';
            } else {
                try {
                    if ($id_horaire > 0) {
                        $stmt = $pdo->prepare("
                            UPDATE horaires_travail
                            SET type_cible = ?, id_personnel = ?, id_enseignant = ?, id_niveau = ?,
                                heure_arrivee = ?, heure_depart = ?, actif = ?
                            WHERE id_horaire = ?
                        ");
                        $stmt->execute([$type_cible, $id_personnel, $id_enseignant, $id_niveau, $heure_arrivee, $heure_depart, $actif, $id_horaire]);
                        $message = '✅ Horaire modifié avec succès.';
                    } else {
                        $stmt = $pdo->prepare("
                            INSERT INTO horaires_travail (type_cible, id_personnel, id_enseignant, id_niveau, heure_arrivee, heure_depart, actif)
                            VALUES (?, ?, ?, ?, ?, ?, ?)
                        ");
                        $stmt->execute([$type_cible, $id_personnel, $id_enseignant, $id_niveau, $heure_arrivee, $heure_depart, $actif]);
                        $message = '✅ Horaire ajouté avec succès.';
                    }
                    $message_type = 'success';
                } catch (Exception $e) {
                    $message = '❌ ' . $e->getMessage();
                    $message_type = 'danger';
                }
            }
        }
    }

    if ($action === 'delete') {
        $id_horaire = (int)($_POST['id_horaire'] ?? 0);
        if ($id_horaire > 0) {
            $stmt = $pdo->prepare("DELETE FROM horaires_travail WHERE id_horaire = ?");
            $stmt->execute([$id_horaire]);
            $message = '🗑️ Horaire supprimé avec succès.';
            $message_type = 'success';
        }
    }
}

$edit_horaire = null;
if (isset($_GET['edit']) && is_numeric($_GET['edit'])) {
    $stmt = $pdo->prepare("SELECT * FROM horaires_travail WHERE id_horaire = ?");
    $stmt->execute([(int)$_GET['edit']]);
    $edit_horaire = $stmt->fetch();
}

$personnels = $pdo->query("
    SELECT id_personnel, nom, prenom, fonction
    FROM personnel_administratif
    WHERE actif = 1
    ORDER BY nom, prenom
")->fetchAll();

$has_statut_emploi = columnExists($pdo, 'enseignants', 'statut_emploi');
$has_type_enseignant = columnExists($pdo, 'enseignants', 'type_enseignant');
$has_actif_enseignant = columnExists($pdo, 'enseignants', 'actif');

$conditions_enseignants = [];
if ($has_actif_enseignant) {
    $conditions_enseignants[] = "e.actif = 1";
}
if ($has_statut_emploi) {
    $conditions_enseignants[] = "e.statut_emploi = 'PERMANENT'";
} elseif ($has_type_enseignant) {
    $conditions_enseignants[] = "LOWER(e.type_enseignant) IN ('permanent','fixe')";
}

$where_enseignants = !empty($conditions_enseignants) ? ('WHERE ' . implode(' AND ', $conditions_enseignants)) : '';

$enseignants = $pdo->query("
    SELECT e.id_enseignant, e.nom, e.prenom, e.id_niveau, n.libelle AS niveau_libelle
    FROM enseignants e
    LEFT JOIN niveaux n ON n.id_niveau = e.id_niveau
    $where_enseignants
    ORDER BY n.libelle, e.nom, e.prenom
")->fetchAll();

$niveaux = $pdo->query("
    SELECT *
    FROM niveaux
    WHERE LOWER(libelle) LIKE '%creche%'
       OR LOWER(libelle) LIKE '%prescolaire%'
       OR LOWER(libelle) LIKE '%primaire%'
       OR LOWER(libelle) LIKE '%maternelle%'
    ORDER BY libelle
")->fetchAll();

$horaires = $pdo->query("
    SELECT h.*, 
           CASE WHEN h.type_cible = 'personnel' THEN CONCAT(pa.nom, ' ', pa.prenom)
                ELSE CONCAT(e.nom, ' ', e.prenom)
           END AS nom_complet,
           CASE WHEN h.type_cible = 'personnel' THEN pa.fonction
                ELSE n.libelle
           END AS cible_detail,
           n.libelle AS niveau_libelle
    FROM horaires_travail h
    LEFT JOIN personnel_administratif pa ON h.type_cible = 'personnel' AND pa.id_personnel = h.id_personnel
    LEFT JOIN enseignants e ON h.type_cible = 'enseignant' AND e.id_enseignant = h.id_enseignant
    LEFT JOIN niveaux n ON n.id_niveau = h.id_niveau
    ORDER BY h.type_cible, nom_complet
")->fetchAll();

// =====================================================
// ✅ RÉCUPÉRATION DE L'UTILISATEUR CONNECTÉ (corrigée)
// =====================================================
if ($type_utilisateur === 'utilisateur') {
    $st = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ? LIMIT 1");
    $st->execute([$user_id]);
    $user = $st->fetch(PDO::FETCH_ASSOC);
} elseif ($type_utilisateur === 'personnel') {
    $st = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ? LIMIT 1");
    $st->execute([$user_id]);
    $user = $st->fetch(PDO::FETCH_ASSOC);
} else {
    $user = null;
}

if (!$user) {
    $user = ['prenom' => 'Admin', 'nom' => ''];
}

$selected_type = $edit_horaire['type_cible'] ?? 'personnel';
$selected_id_personnel = $edit_horaire['id_personnel'] ?? '';
$selected_id_enseignant = $edit_horaire['id_enseignant'] ?? '';
$selected_id_niveau = $edit_horaire['id_niveau'] ?? '';
$selected_arrivee = $edit_horaire['heure_arrivee'] ?? '08:00';
$selected_depart = $edit_horaire['heure_depart'] ?? '17:00';
$selected_actif = $edit_horaire['actif'] ?? 1;
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Horaires de travail - CSHA</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        .fw-black { font-weight: 900 !important; }
        .min-w-0  { min-width: 0 !important; }
        @media (min-width: 992px) { main { margin-left: 260px !important; } }
        body { font-family: 'Inter', sans-serif; background: #F1F5F9; color: #1e293b; }

        .badge-cible {
            display: inline-block;
            padding: 5px 14px;
            border-radius: 50rem;
            font-size: 0.72rem;
            font-weight: 700;
        }
        .badge-cible.personnel  { background: #DCFCE7; color: #166534; }
        .badge-cible.enseignant { background: #FEE2E2; color: #991B1B; }

        .badge-actif-h {
            display: inline-block;
            padding: 5px 14px;
            border-radius: 50rem;
            font-size: 0.72rem;
            font-weight: 700;
        }
        .badge-actif-h.actif   { background: #DCFCE7; color: #166534; }
        .badge-actif-h.inactif { background: #FEE2E2; color: #991B1B; }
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
                <a href="<?= htmlspecialchars($dashboard_url) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-tachometer-alt" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
                <a href="admin_salaire.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-coins" style="width: 20px; text-align: center;"></i> Salaires</a>
                <a href="admin_parametres_paie.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-cog" style="width: 20px; text-align: center;"></i> Paramètres</a>
                <a href="admin_horaires_travail.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-clock" style="width: 20px; text-align: center;"></i> Horaires de travail</a>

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

        <nav class="flex-grow-1 p-3 overflow-auto">
            <a href="<?= htmlspecialchars($dashboard_url) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-tachometer-alt" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
            <a href="admin_salaire.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-coins" style="width: 20px; text-align: center;"></i> Salaires</a>
            <a href="admin_parametres_paie.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-cog" style="width: 20px; text-align: center;"></i> Paramètres</a>
            <a href="admin_horaires_travail.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-clock" style="width: 20px; text-align: center;"></i> Horaires de travail</a>
        </nav>

        <div class="p-3 border-top border-white border-opacity-10">
            <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
        </div>
    </aside>

    <!-- CONTENU PRINCIPAL -->
    <main class="flex-grow-1" style="min-width: 0;">
        <div class="p-3 p-lg-4">

            <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
                <div class="d-flex align-items-center gap-3">
                    <button class="btn d-lg-none border-0 p-2" type="button"
                            data-bs-toggle="offcanvas" data-bs-target="#sidebarMobile"
                            style="background: white; box-shadow: 0 2px 10px rgba(0,0,0,0.08);">
                        <i class="fas fa-bars" style="color: #0A2540; font-size: 1.2rem;"></i>
                    </button>
                    <div>
                        <h4 class="fw-black mb-1" style="font-family: 'Playfair Display', serif; color: #0A2540;">
                            <i class="fas fa-clock me-2" style="color: #D4AF37;"></i>
                            Horaires de travail
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-info-circle me-1" style="color: #D4AF37;"></i>
                            Gestion des horaires du personnel et des enseignants permanents
                        </p>
                    </div>
                </div>
                <div class="d-flex gap-2 flex-wrap">
                    <a href="<?= htmlspecialchars($dashboard_url) ?>" class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: 1px solid rgba(10, 37, 64, 0.15); padding: 8px 18px;">
                        <i class="fas fa-arrow-left me-1"></i> Retour au tableau de bord
                    </a>
                    <a href="admin_salaire.php" class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(30, 58, 138, 0.08); color: #1E3A8A; border: 1px solid rgba(30, 58, 138, 0.15); padding: 8px 18px;">
                        <i class="fas fa-coins me-1"></i> Salaires
                    </a>
                </div>
            </div>

            <?php if ($message): ?>
                <div class="alert alert-<?= $message_type == 'success' ? 'success' : 'danger' ?> alert-dismissible fade show rounded-4 border-0 shadow-sm" role="alert">
                    <?= htmlspecialchars($message) ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <?php if (empty($enseignants)): ?>
                <div class="alert alert-warning rounded-4 border-0 shadow-sm" role="alert">
                    <i class="fas fa-exclamation-triangle me-1"></i>
                    Aucun enseignant permanent trouvé. Vérifiez que la table <code>enseignants</code> contient bien des lignes actives correspondant à un statut « permanent ».
                </div>
            <?php endif; ?>

            <!-- FORMULAIRE -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                        <i class="fas fa-clipboard-list me-2" style="color: #D4AF37;"></i>
                        <?= $edit_horaire ? 'Modifier l\'horaire' : 'Définir un nouvel horaire' ?>
                    </h6>
                    <div class="alert mb-3 rounded-3 border-0" style="background: #DBEAFE; border-left: 4px solid #2563EB !important;">
                        <small style="color: #1E40AF;">
                            <i class="fas fa-info-circle me-1"></i>
                            Cette page permet de fixer les heures d'arrivée et de départ pour le personnel administratif et les enseignants permanents des cycles Crèche, Préscolaire et Primaire.
                        </small>
                    </div>

                    <form method="POST" action="admin_horaires_travail.php" class="row g-3">
                        <input type="hidden" name="action" value="save">
                        <input type="hidden" name="id_horaire" value="<?= htmlspecialchars((string)($edit_horaire['id_horaire'] ?? 0)) ?>">

                        <div class="col-md-3">
                            <label class="form-label fw-semibold small">Catégorie <span class="text-danger">*</span></label>
                            <select class="form-select rounded-3" name="type_cible" id="type_cible" required>
                                <option value="personnel" <?= (($selected_type ?? 'personnel') === 'personnel' ? 'selected' : '') ?>>Personnel administratif</option>
                                <option value="enseignant" <?= (($selected_type ?? 'personnel') === 'enseignant' ? 'selected' : '') ?>>Enseignant permanent</option>
                            </select>
                        </div>

                        <div class="col-md-3 target-personnel">
                            <label class="form-label fw-semibold small">Personnel <span class="text-danger">*</span></label>
                            <select class="form-select rounded-3" name="id_personnel" id="id_personnel">
                                <option value="">-- Choisir --</option>
                                <?php foreach ($personnels as $p): ?>
                                    <option value="<?= $p['id_personnel'] ?>" <?= ((string)($selected_id_personnel ?? '') === (string)$p['id_personnel'] ? 'selected' : '') ?>><?= htmlspecialchars($p['nom'] . ' ' . $p['prenom']) ?> (<?= htmlspecialchars($p['fonction'] ?? 'Fonction') ?>)</option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-3 target-enseignant d-none">
                            <label class="form-label fw-semibold small">Enseignant <span class="text-danger">*</span></label>
                            <select class="form-select rounded-3" name="id_enseignant" id="id_enseignant">
                                <option value="">-- Choisir --</option>
                                <?php foreach ($enseignants as $e): ?>
                                    <option value="<?= $e['id_enseignant'] ?>" <?= ((string)($selected_id_enseignant ?? '') === (string)$e['id_enseignant'] ? 'selected' : '') ?>><?= htmlspecialchars($e['nom'] . ' ' . $e['prenom']) ?> - <?= htmlspecialchars($e['niveau_libelle'] ?? 'Niveau') ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-3">
                            <label class="form-label fw-semibold small">Niveau concerné</label>
                            <select class="form-select rounded-3" name="id_niveau">
                                <option value="">-- Aucun niveau spécifique --</option>
                                <?php foreach ($niveaux as $n): ?>
                                    <option value="<?= $n['id_niveau'] ?>" <?= ((string)($selected_id_niveau ?? '') === (string)$n['id_niveau'] ? 'selected' : '') ?>><?= htmlspecialchars($n['libelle']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-3">
                            <label class="form-label fw-semibold small">Heure d'arrivée <span class="text-danger">*</span></label>
                            <input type="time" class="form-control rounded-3" name="heure_arrivee" value="<?= htmlspecialchars($selected_arrivee) ?>" required>
                        </div>

                        <div class="col-md-3">
                            <label class="form-label fw-semibold small">Heure de départ <span class="text-danger">*</span></label>
                            <input type="time" class="form-control rounded-3" name="heure_depart" value="<?= htmlspecialchars($selected_depart) ?>" required>
                        </div>

                        <div class="col-md-3">
                            <label class="form-label fw-semibold small">Statut</label>
                            <select class="form-select rounded-3" name="actif">
                                <option value="1" <?= ((string)($selected_actif ?? 1) === '1' ? 'selected' : '') ?>>Actif</option>
                                <option value="0" <?= ((string)($selected_actif ?? 1) === '0' ? 'selected' : '') ?>>Inactif</option>
                            </select>
                        </div>

                        <div class="col-md-3 d-flex align-items-end gap-2">
                            <button type="submit" class="btn rounded-pill fw-semibold flex-grow-1"
                                    style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 9px 16px;">
                                <i class="fas fa-save me-1"></i> Enregistrer
                            </button>
                            <?php if ($edit_horaire): ?>
                                <a href="admin_horaires_travail.php" class="btn rounded-pill fw-semibold"
                                   style="background: #94a3b8; color: white; border: none; padding: 9px 16px;">
                                    <i class="fas fa-times"></i>
                                </a>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>
            </div>

            <!-- TABLEAU -->
            <div class="card border-0 rounded-4 shadow-sm">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                        <i class="fas fa-table me-2" style="color: #D4AF37;"></i>
                        Horaires enregistrés
                    </h6>

                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Catégorie</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Nom</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Niveau</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Arrivée</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Départ</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Statut</th>
                                    <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!empty($horaires)): ?>
                                    <?php foreach ($horaires as $h): ?>
                                        <tr>
                                            <td>
                                                <span class="badge-cible <?= $h['type_cible'] === 'personnel' ? 'personnel' : 'enseignant' ?>">
                                                    <?= $h['type_cible'] === 'personnel' ? 'Personnel' : 'Enseignant' ?>
                                                </span>
                                            </td>
                                            <td><strong style="color: #0A2540;"><?= htmlspecialchars($h['nom_complet'] ?? '—') ?></strong></td>
                                            <td class="text-secondary small"><?= htmlspecialchars($h['niveau_libelle'] ?: ($h['cible_detail'] ?? '—')) ?></td>
                                            <td><i class="fas fa-sign-in-alt me-1" style="color: #10B981;"></i> <?= htmlspecialchars($h['heure_arrivee']) ?></td>
                                            <td><i class="fas fa-sign-out-alt me-1" style="color: #DC2626;"></i> <?= htmlspecialchars($h['heure_depart']) ?></td>
                                            <td>
                                                <span class="badge-actif-h <?= $h['actif'] ? 'actif' : 'inactif' ?>">
                                                    <?= $h['actif'] ? 'Actif' : 'Inactif' ?>
                                                </span>
                                            </td>
                                            <td class="text-end">
                                                <div class="d-flex gap-1 justify-content-end">
                                                    <a href="admin_horaires_travail.php?edit=<?= $h['id_horaire'] ?>"
                                                       class="btn btn-sm rounded-circle d-flex align-items-center justify-content-center"
                                                       style="width: 34px; height: 34px; background: #DBEAFE; color: #2563EB; border: none;"
                                                       title="Modifier">
                                                        <i class="fas fa-edit"></i>
                                                    </a>
                                                    <form method="POST" action="admin_horaires_travail.php" style="display:inline;">
                                                        <input type="hidden" name="action" value="delete">
                                                        <input type="hidden" name="id_horaire" value="<?= $h['id_horaire'] ?>">
                                                        <button type="submit"
                                                                class="btn btn-sm rounded-circle d-flex align-items-center justify-content-center"
                                                                style="width: 34px; height: 34px; background: #FEE2E2; color: #DC2626; border: none;"
                                                                onclick="return confirm('Supprimer cet horaire ?')"
                                                                title="Supprimer">
                                                            <i class="fas fa-trash"></i>
                                                        </button>
                                                    </form>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="7" class="text-center py-5 text-secondary">
                                            <i class="fas fa-clock" style="font-size: 2.5rem; color: #CBD5E1;"></i>
                                            <p class="mt-3 mb-0 fw-semibold">Aucun horaire enregistré pour le moment.</p>
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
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
    function toggleTargetFields() {
        const type = document.getElementById('type_cible').value;
        const personnelBlock = document.querySelector('.target-personnel');
        const enseignantBlock = document.querySelector('.target-enseignant');

        if (type === 'personnel') {
            personnelBlock.classList.remove('d-none');
            enseignantBlock.classList.add('d-none');
            document.getElementById('id_personnel').setAttribute('required', 'required');
            document.getElementById('id_enseignant').removeAttribute('required');
        } else {
            personnelBlock.classList.add('d-none');
            enseignantBlock.classList.remove('d-none');
            document.getElementById('id_enseignant').setAttribute('required', 'required');
            document.getElementById('id_personnel').removeAttribute('required');
        }
    }

    document.addEventListener('DOMContentLoaded', function () {
        const select = document.getElementById('type_cible');
        if (select) {
            select.addEventListener('change', toggleTargetFields);
            toggleTargetFields();
        }
    });
</script>
</body>
</html>