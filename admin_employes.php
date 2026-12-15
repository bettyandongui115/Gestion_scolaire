<?php
// admin_employes.php - Liste des employés (Superviseur)
session_start();

// Vérifier si l'utilisateur est connecté
if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// ===== DÉTERMINER LE TYPE D'UTILISATEUR =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom         = $_SESSION['role_nom'] ?? '';
$user_id          = (int)$_SESSION['user_id'];

$acces_autorise = false;

// Récupérer le rôle depuis la BDD (comme admin_presences.php)
if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role 
        FROM utilisateurs u 
        INNER JOIN roles r ON u.id_role = r.id_role 
        WHERE u.id_utilisateur = ?
        LIMIT 1
    ");
    $stmt->execute([$user_id]);
    $row = $stmt->fetch();

    if ($row && !empty($row['nom_role'])) {
        $role_nom = $row['nom_role'];
        $_SESSION['role_nom'] = $role_nom;
    }
} elseif ($type_utilisateur === 'personnel') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role
        FROM personnel_administratif p
        INNER JOIN roles r ON r.id_role = p.id_role
        WHERE p.id_personnel = ? AND p.actif = 1
        LIMIT 1
    ");
    $stmt->execute([$user_id]);
    $row = $stmt->fetch();

    if ($row && !empty($row['nom_role'])) {
        $role_nom = $row['nom_role'];
        $_SESSION['role_nom'] = $role_nom;
    }
}

// Vérifier l'accès
if ($role_nom === 'SUPERVISEUR' || $role_nom === 'PROMOTEUR' || $role_nom === 'DG' || $role_nom === 'DGA' || $role_nom === 'DAF') {
    $acces_autorise = true;
}

if (!$acces_autorise) {
    header('Location: acces_refuse.php');
    exit;
}

// ===== RÉCUPÉRATION DE L'UTILISATEUR CONNECTÉ =====
if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ? LIMIT 1");
} else {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ? AND actif = 1 LIMIT 1");
}
$stmt->execute([$user_id]);
$user = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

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
        case 'SUPERVISEUR':             return 'admin_superviseur.php';
        default:                        return 'admin_superviseur.php';
    }
}
$lien_dashboard = lienTableauDeBord($role_nom);

// ===== FILTRES =====
$filtre_type      = $_GET['type']       ?? 'tous';
$filtre_recherche = trim($_GET['recherche'] ?? '');
$filtre_statut    = $_GET['statut']     ?? '';

$employes = [];

// ===== ENSEIGNANTS =====
if (in_array($filtre_type, ['tous', 'enseignant'], true)) {
    $sql = "SELECT id_enseignant as id, matricule, nom, prenom, telephone, email,
                   'enseignant' as type_employe, specialite as fonction,
                   date_embauche, actif, NULL as cycle
            FROM enseignants
            WHERE 1=1";
    $params = [];

    if ($filtre_recherche !== '') {
        $sql .= " AND (nom LIKE ? OR prenom LIKE ? OR matricule LIKE ?)";
        $like = '%' . $filtre_recherche . '%';
        $params[] = $like; $params[] = $like; $params[] = $like;
    }
    if ($filtre_statut !== '') {
        $sql .= " AND actif = ?";
        $params[] = ($filtre_statut === 'actif') ? 1 : 0;
    }
    $sql .= " ORDER BY nom ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $employes = array_merge($employes, $stmt->fetchAll());
}

// ===== PERSONNEL ADMINISTRATIF =====
if (in_array($filtre_type, ['tous', 'personnel'], true)) {
    $sql = "SELECT id_personnel as id, matricule, nom, prenom, telephone, email,
                   'personnel' as type_employe, fonction,
                   date_embauche, actif, cycle
            FROM personnel_administratif
            WHERE 1=1";
    $params = [];

    if ($filtre_recherche !== '') {
        $sql .= " AND (nom LIKE ? OR prenom LIKE ? OR matricule LIKE ?)";
        $like = '%' . $filtre_recherche . '%';
        $params[] = $like; $params[] = $like; $params[] = $like;
    }
    if ($filtre_statut !== '') {
        $sql .= " AND actif = ?";
        $params[] = ($filtre_statut === 'actif') ? 1 : 0;
    }
    $sql .= " ORDER BY nom ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $employes = array_merge($employes, $stmt->fetchAll());
}

// Trier par nom
usort($employes, function($a, $b) {
    return strcmp($a['nom'], $b['nom']);
});

// ===== STATISTIQUES =====
$stmt = $pdo->query("SELECT COUNT(*) as total FROM enseignants WHERE actif = 1");
$total_enseignants = $stmt->fetch()['total'] ?? 0;

$stmt = $pdo->query("SELECT COUNT(*) as total FROM personnel_administratif WHERE actif = 1");
$total_personnel = $stmt->fetch()['total'] ?? 0;

$total_employes = $total_enseignants + $total_personnel;

// Messages non lus pour le badge
$stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE id_destinataire = ? AND lu = 0");
$stmt->execute([$_SESSION['user_id']]);
$non_lus = $stmt->fetch()['total'] ?? 0;
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Employés - Centre Scolaire Henri Asnath</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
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

                <!-- ✅ TABLEAU DE BORD DE LA PERSONNE CONNECTÉE -->
                <a href="<?= htmlspecialchars($lien_dashboard) ?>"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
                </a>

                <a href="admin_presences.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-qrcode" style="width: 20px; text-align: center;"></i> Scanner QR Code
                </a>

                <a href="admin_employes.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                    <i class="fas fa-users" style="width: 20px; text-align: center;"></i>
                    <span class="flex-grow-1">Employés</span>
                    <span class="badge rounded-pill" style="background: rgba(255,255,255,0.1); color: white; font-size: 0.65rem;">
                        <?= (int)$total_employes ?>
                    </span>
                </a>

                <a href="admin_badges.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-id-card" style="width: 20px; text-align: center;"></i> Badges
                </a>

                <p class="text-uppercase fw-bold mb-2 px-2 mt-4"
                   style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                    Gestion des salaires
                </p>

                <a href="admin_parametres_paie.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-cog" style="width: 20px; text-align: center;"></i> Paramètres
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
                    <?= htmlspecialchars($sidebar_initiales ?: 'U') ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= htmlspecialchars($sidebar_fullname ?: 'Utilisateur') ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        <?= htmlspecialchars($role_libelle ?: 'Utilisateur') ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">

            <p class="text-uppercase fw-bold mb-2 px-2 mt-2"
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                Menu principal
            </p>

            <!-- ✅ TABLEAU DE BORD DE LA PERSONNE CONNECTÉE -->
            <a href="<?= htmlspecialchars($lien_dashboard) ?>"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
            </a>

            <a href="admin_presences.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-qrcode" style="width: 20px; text-align: center;"></i> Scanner QR Code
            </a>

            <a href="admin_employes.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                <i class="fas fa-users" style="width: 20px; text-align: center;"></i>
                <span class="flex-grow-1">Employés</span>
                <span class="badge rounded-pill" style="background: rgba(255,255,255,0.1); color: white; font-size: 0.65rem;">
                    <?= (int)$total_employes ?>
                </span>
            </a>

            <a href="admin_badges.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-id-card" style="width: 20px; text-align: center;"></i> Badges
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
                            <i class="fas fa-users me-2" style="color: #D4AF37;"></i>
                            Employés
                            <span class="badge rounded-pill ms-2" style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; font-size: 0.65rem; padding: 5px 12px;"><?= htmlspecialchars($role_libelle) ?></span>
                        </h4>
                        <p class="text-secondary small mb-0">
                            Liste complète du personnel administratif et des enseignants
                        </p>
                    </div>
                </div>
            </div>

            <!-- ===== STATISTIQUES ===== -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-md-4">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="fw-black mb-1" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;">
                            <?= number_format($total_employes) ?>
                        </div>
                        <div class="small text-secondary fw-semibold text-uppercase" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                            Total employés
                        </div>
                    </div>
                </div>

                <div class="col-6 col-md-4">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="fw-black mb-1" style="font-size: 1.85rem; color: #059669; letter-spacing: -0.5px;">
                            <?= number_format($total_enseignants) ?>
                        </div>
                        <div class="small text-secondary fw-semibold text-uppercase" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                            Enseignants
                        </div>
                    </div>
                </div>

                <div class="col-6 col-md-4">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="fw-black mb-1" style="font-size: 1.85rem; color: #2563EB; letter-spacing: -0.5px;">
                            <?= number_format($total_personnel) ?>
                        </div>
                        <div class="small text-secondary fw-semibold text-uppercase" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                            Personnel administratif
                        </div>
                    </div>
                </div>
            </div>

            <!-- ===== FILTRES ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <form method="GET" class="row g-3 align-items-end">
                        <div class="col-md-4">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                <i class="fas fa-search me-1" style="color: #D4AF37;"></i>Recherche
                            </label>
                            <input type="text" name="recherche"
                                   value="<?= htmlspecialchars($filtre_recherche) ?>"
                                   placeholder="Nom, prénom ou matricule..."
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                        </div>

                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                <i class="fas fa-users me-1" style="color: #D4AF37;"></i>Type
                            </label>
                            <select name="type" class="form-select rounded-3"
                                    style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                                <option value="tous"       <?= $filtre_type == 'tous'       ? 'selected' : '' ?>>Tous</option>
                                <option value="enseignant" <?= $filtre_type == 'enseignant' ? 'selected' : '' ?>>Enseignants</option>
                                <option value="personnel"  <?= $filtre_type == 'personnel'  ? 'selected' : '' ?>>Personnel administratif</option>
                            </select>
                        </div>

                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                <i class="fas fa-toggle-on me-1" style="color: #D4AF37;"></i>Statut
                            </label>
                            <select name="statut" class="form-select rounded-3"
                                    style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                                <option value=""        <?= $filtre_statut == ''        ? 'selected' : '' ?>>Tous</option>
                                <option value="actif"   <?= $filtre_statut == 'actif'   ? 'selected' : '' ?>>Actif</option>
                                <option value="inactif" <?= $filtre_statut == 'inactif' ? 'selected' : '' ?>>Inactif</option>
                            </select>
                        </div>

                        <div class="col-md-2 d-flex gap-2">
                            <button type="submit" class="btn rounded-3 fw-semibold flex-grow-1 text-white"
                                    style="background: #0A2540; border: none; padding: 10px 16px;">
                                <i class="fas fa-search me-1" style="color: #D4AF37;"></i> Filtrer
                            </button>
                            <?php if($filtre_recherche !== '' || $filtre_type !== 'tous' || $filtre_statut !== ''): ?>
                                <a href="admin_employes.php" class="btn rounded-3 fw-semibold"
                                   style="background: #F1F5F9; color: #64748B; border: none; padding: 10px 16px;"
                                   title="Réinitialiser">
                                    <i class="fas fa-times"></i>
                                </a>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>
            </div>

            <!-- ===== LISTE DES EMPLOYÉS ===== -->
            <div class="card border-0 rounded-4 shadow-sm">
                <div class="card-body p-4">

                    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-list me-2" style="color: #D4AF37;"></i>
                            Liste des employés
                            <span class="text-secondary fw-normal ms-1" style="font-size: 0.85rem;">
                                (<?= count($employes) ?>)
                            </span>
                        </h6>
                    </div>

                    <?php if(count($employes) > 0): ?>
                        <div class="table-responsive">
                            <table class="table align-middle mb-0">
                                <thead>
                                    <tr class="border-bottom">
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Matricule</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Nom complet</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Type</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Fonction / Spécialité</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Contact</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Statut</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach($employes as $emp):
                                        $type = $emp['type_employe'];
                                        $couleur_type = $type === 'enseignant'
                                            ? ['bg' => '#DCFCE7', 'color' => '#059669', 'label' => 'Enseignant']
                                            : ['bg' => 'rgba(10, 37, 64, 0.08)', 'color' => '#0A2540', 'label' => 'Personnel'];
                                    ?>
                                        <tr class="border-bottom">
                                            <td>
                                                <strong style="color: #0A2540; font-size: 0.85rem;">
                                                    <?= htmlspecialchars($emp['matricule']) ?>
                                                </strong>
                                            </td>
                                            <td style="font-size: 0.9rem;">
                                                <?= htmlspecialchars($emp['prenom'] . ' ' . $emp['nom']) ?>
                                            </td>
                                            <td>
                                                <span class="badge rounded-pill fw-semibold"
                                                      style="background: <?= $couleur_type['bg'] ?>;
                                                             color: <?= $couleur_type['color'] ?>;
                                                             font-size: 0.7rem; padding: 5px 12px;">
                                                    <?= $couleur_type['label'] ?>
                                                </span>
                                            </td>
                                            <td style="font-size: 0.88rem; color: #334155;">
                                                <?= htmlspecialchars($emp['fonction'] ?? '—') ?>
                                                <?php if($type === 'personnel' && !empty($emp['cycle'])): ?>
                                                    <div class="small text-secondary mt-1">
                                                        <i class="fas fa-layer-group me-1" style="color: #D4AF37;"></i>
                                                        <?= htmlspecialchars($emp['cycle']) ?>
                                                    </div>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <div class="small text-secondary">
                                                    <?php if($emp['telephone']): ?>
                                                        <div><i class="fas fa-phone me-1"></i><?= htmlspecialchars($emp['telephone']) ?></div>
                                                    <?php endif; ?>
                                                    <?php if($emp['email']): ?>
                                                        <div class="text-truncate" style="max-width: 220px;">
                                                            <i class="fas fa-envelope me-1"></i><?= htmlspecialchars($emp['email']) ?>
                                                        </div>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                            <td>
                                                <span class="badge rounded-pill fw-semibold"
                                                      style="background: <?= $emp['actif'] ? '#DCFCE7' : '#FEE2E2' ?>;
                                                             color: <?= $emp['actif'] ? '#166534' : '#991B1B' ?>;
                                                             font-size: 0.7rem; padding: 5px 12px;">
                                                    <?= $emp['actif'] ? 'Actif' : 'Inactif' ?>
                                                </span>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <div class="text-center py-5" style="color: #94A3B8;">
                            <i class="fas fa-users d-block mb-3" style="font-size: 3rem; color: #CBD5E1;"></i>
                            <h5 class="fw-bold" style="color: #0A2540;">Aucun employé trouvé</h5>
                            <p class="small mb-0">Aucun employé ne correspond à vos critères de recherche.</p>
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

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>