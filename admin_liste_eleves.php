<?php
// admin_liste_eleves.php - Vue "Classes par niveau" + liste des élèves
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';
require_once 'get_dashboard_url.php';

// =========================================================
// CONFIGURATION UTILISATEUR
// =========================================================
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$user_id = (int)$_SESSION['user_id'];
$user = null;
$role_nom = 'UTILISATEUR';

if ($type_utilisateur === 'enseignant') {
    $stmt = $pdo->prepare("SELECT e.*, COALESCE(r.nom_role, 'ENSEIGNANT') AS nom_role
                           FROM enseignants e
                           LEFT JOIN roles r ON e.id_role = r.id_role
                           WHERE e.id_enseignant = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user || (int)$user['actif'] !== 1) {
        header('Location: logout.php');
        exit;
    }
    $role_nom = $user['nom_role'] ?? 'ENSEIGNANT';

} elseif ($type_utilisateur === 'personnel') {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user || (int)$user['actif'] !== 1) {
        header('Location: logout.php');
        exit;
    }
    $role_nom = $_SESSION['role_nom'] ?? 'PERSONNEL';

} elseif ($type_utilisateur === 'parent') {
    $stmt = $pdo->prepare("SELECT * FROM parents_tuteurs WHERE id_parent = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) {
        header('Location: logout.php');
        exit;
    }
    $role_nom = 'PARENT';

} else {
    $stmt = $pdo->prepare("SELECT u.*, r.nom_role
                           FROM utilisateurs u
                           LEFT JOIN roles r ON u.id_role = r.id_role
                           WHERE u.id_utilisateur = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user || (int)$user['actif'] !== 1) {
        header('Location: logout.php');
        exit;
    }
    $role_nom = $user['nom_role'] ?? 'UTILISATEUR';
}

// =========================================================
// ✅ URL DU TABLEAU DE BORD DYNAMIQUE SELON LE RÔLE
// =========================================================
$dashboard_url = getDashboardUrl($role_nom, $type_utilisateur);
if (empty($dashboard_url)) {
    $dashboard_url = 'login.php';
}

// =========================================================
// FILTRES
// =========================================================
$search_term = trim($_GET['search'] ?? '');
$f_classe    = (int) ($_GET['classe'] ?? 0);
$f_annee     = (int) ($_GET['annee'] ?? 0);

// Chargement des listes pour filtres
$classes = [];
$annees = [];
try {
    $classes = $pdo->query("SELECT * FROM classes ORDER BY libelle")->fetchAll();
    $annees = $pdo->query("SELECT * FROM annees_scolaires ORDER BY id_annee DESC")->fetchAll();
} catch (PDOException $e) {}

// =========================================================
// STATISTIQUES GÉNÉRALES
// =========================================================
$total_eleves = (int) $pdo->query("SELECT COUNT(*) FROM eleves WHERE statut = 'ACTIF'")->fetchColumn();

$stats_sql = "
    SELECT 
        COALESCE(SUM(i.montant_net), 0) AS total_dû,
        COALESCE(SUM(p.montant_paye), 0) AS total_paye
    FROM inscriptions i
    LEFT JOIN paiements p ON p.id_eleve = i.id_eleve AND p.statut = 'valide'
    WHERE i.statut != 'annule'
";
$stats = $pdo->query($stats_sql)->fetch(PDO::FETCH_ASSOC);
$grand_total_dû = (float) $stats['total_dû'];
$grand_total_paye = (float) $stats['total_paye'];
$grand_total_solde = $grand_total_dû - $grand_total_paye;

// =========================================================
// REQUÊTE : CLASSES PAR NIVEAU
// =========================================================
$sql_classes = "
    SELECT 
        n.id_niveau,
        n.libelle AS niveau_libelle,
        c.id_classe,
        c.libelle AS classe_libelle,
        COUNT(DISTINCT e.id_eleve) AS effectif,
        MAX(a.libelle) AS annee_scolaire
    FROM niveaux n
    INNER JOIN classes c ON c.id_niveau = n.id_niveau
    LEFT JOIN inscriptions i ON i.id_classe = c.id_classe AND i.statut != 'annule'
    LEFT JOIN eleves e ON e.id_eleve = i.id_eleve AND e.statut = 'ACTIF'
    LEFT JOIN annees_scolaires a ON i.id_annee = a.id_annee
    WHERE 1=1
";

$params_classes = [];
if ($f_classe > 0) {
    $sql_classes .= " AND c.id_classe = ?";
    $params_classes[] = $f_classe;
}
if ($f_annee > 0) {
    $sql_classes .= " AND i.id_annee = ?";
    $params_classes[] = $f_annee;
}
if ($search_term !== '') {
    $sql_classes .= " AND (e.nom LIKE ? OR e.prenom LIKE ?)";
    $params_classes[] = "%$search_term%";
    $params_classes[] = "%$search_term%";
}
$sql_classes .= " GROUP BY n.id_niveau, c.id_classe ORDER BY n.libelle ASC, c.libelle ASC";

$stmt = $pdo->prepare($sql_classes);
$stmt->execute($params_classes);
$classes_data = $stmt->fetchAll();

$groupes = [];
$total_classes = 0;
foreach ($classes_data as $row) {
    $niveau = $row['niveau_libelle'] ?? 'Sans niveau';
    if (!isset($groupes[$niveau])) {
        $groupes[$niveau] = [
            'classes' => [],
            'total_eleves' => 0,
            'nb_classes' => 0
        ];
    }
    $groupes[$niveau]['classes'][] = $row;
    $groupes[$niveau]['total_eleves'] += $row['effectif'];
    $groupes[$niveau]['nb_classes']++;
    $total_classes++;
}

// =========================================================
// REQUÊTE : LISTE DÉTAILLÉE DES ÉLÈVES
// =========================================================
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM eleves LIKE 'id_eleve'");
    $primary_key = $stmt->rowCount() > 0 ? 'id_eleve' : 'id';
} catch (PDOException $e) {
    $primary_key = 'id';
}
$fk_eleve = 'id_eleve';
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM inscriptions LIKE 'id_eleve'");
    if ($stmt->rowCount() == 0) {
        $stmt = $pdo->query("SHOW COLUMNS FROM inscriptions LIKE 'id_t_eleve'");
        if ($stmt->rowCount() > 0) {
            $fk_eleve = 'id_t_eleve';
        }
    }
} catch (PDOException $e) {}

$sql_eleves = "
    SELECT 
        e.*,
        c.libelle AS classe_libelle,
        c.id_classe,
        n.libelle AS niveau_libelle,
        n.id_niveau,
        GROUP_CONCAT(
            CONCAT(
                'Classe: ', c.libelle, 
                ' (', a.libelle, 
                ') - Statut: ', i.statut,
                ' - Type: ', i.type_inscription
            ) SEPARATOR ' | '
        ) AS inscriptions_details,
        COUNT(i.id_inscription) AS nb_inscriptions,
        COALESCE(SUM(i.montant_net), 0) AS total_dû,
        COALESCE(SUM(p.montant_paye), 0) AS total_paye,
        (COALESCE(SUM(i.montant_net), 0) - COALESCE(SUM(p.montant_paye), 0)) AS solde
    FROM eleves e
    LEFT JOIN inscriptions i ON e.$primary_key = i.$fk_eleve AND i.statut != 'annule'
    LEFT JOIN classes c ON i.id_classe = c.id_classe
    LEFT JOIN niveaux n ON c.id_niveau = n.id_niveau
    LEFT JOIN annees_scolaires a ON i.id_annee = a.id_annee
    LEFT JOIN paiements p ON p.id_eleve = e.$primary_key AND p.statut = 'valide'
    WHERE e.statut = 'ACTIF'
";

$params_eleves = [];
if ($search_term !== '') {
    $sql_eleves .= " AND (e.nom LIKE ? OR e.prenom LIKE ? OR e.matricule LIKE ?)";
    $params_eleves[] = "%$search_term%";
    $params_eleves[] = "%$search_term%";
    $params_eleves[] = "%$search_term%";
}
if ($f_classe > 0) {
    $sql_eleves .= " AND i.id_classe = ?";
    $params_eleves[] = $f_classe;
}
if ($f_annee > 0) {
    $sql_eleves .= " AND i.id_annee = ?";
    $params_eleves[] = $f_annee;
}

$sql_eleves .= " GROUP BY e.$primary_key ORDER BY n.libelle ASC, c.libelle ASC, e.nom ASC, e.prenom ASC";

$stmt = $pdo->prepare($sql_eleves);
$stmt->execute($params_eleves);
$eleves = $stmt->fetchAll();
$nb_eleves_list = count($eleves);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Classes et élèves - CSHA</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        .fw-black { font-weight: 900 !important; }
        .min-w-0  { min-width: 0 !important; }
        @media (min-width: 992px) { main { margin-left: 260px !important; } }
        body { font-family: 'Inter', sans-serif; background: #F1F5F9; color: #1e293b; }

        .badge-statut {
            display: inline-block;
            padding: 5px 14px;
            border-radius: 50rem;
            font-size: 0.72rem;
            font-weight: 700;
        }
        .badge-statut.inscrit     { background: #DCFCE7; color: #166534; }
        .badge-statut.non-inscrit { background: #FEE2E2; color: #991B1B; }

        .niveau-section-title {
            font-family: 'Playfair Display', serif;
            font-weight: 700;
            color: #0A2540;
            border-bottom: 3px solid #D4AF37;
            padding-bottom: 8px;
        }

        .badge-effectif {
            display: inline-block;
            padding: 4px 12px;
            border-radius: 50rem;
            font-size: 0.72rem;
            font-weight: 700;
            background: #DBEAFE;
            color: #1E40AF;
        }
        .badge-annee {
            display: inline-block;
            padding: 4px 12px;
            border-radius: 50rem;
            font-size: 0.72rem;
            font-weight: 700;
            background: #F1F5F9;
            color: #475569;
        }

        @media print {
            .sidebar, .no-print, .topbar-actions, .filters-card { display: none !important; }
            main { margin-left: 0 !important; }
        }
    </style>
</head>
<body>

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
                <a href="<?= htmlspecialchars((string)$dashboard_url) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
                <a href="admin_inscriptions.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-clipboard-list" style="width: 20px; text-align: center;"></i> Inscriptions</a>
                <a href="admin_liste_eleves.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-users" style="width: 20px; text-align: center;"></i> Élèves</a>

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
                    <?= strtoupper(substr($user['prenom'] ?? 'U', 0, 1)) ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= htmlspecialchars(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? 'Utilisateur')) ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        <?= htmlspecialchars($role_nom ?: 'Utilisateur') ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <a href="<?= htmlspecialchars((string)$dashboard_url) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
            <a href="admin_inscriptions.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-clipboard-list" style="width: 20px; text-align: center;"></i> Inscriptions</a>
            <a href="admin_liste_eleves.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-users" style="width: 20px; text-align: center;"></i> Élèves</a>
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
                    <button class="btn d-lg-none border-0 p-2 no-print" type="button"
                            data-bs-toggle="offcanvas" data-bs-target="#sidebarMobile"
                            style="background: white; box-shadow: 0 2px 10px rgba(0,0,0,0.08);">
                        <i class="fas fa-bars" style="color: #0A2540; font-size: 1.2rem;"></i>
                    </button>
                    <div>
                        <h4 class="fw-black mb-1" style="font-family: 'Playfair Display', serif; color: #0A2540;">
                            <i class="fas fa-users me-2" style="color: #D4AF37;"></i>
                            Classes et élèves
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-info-circle me-1" style="color: #D4AF37;"></i>
                            Vue par niveau, classe et liste détaillée des élèves
                        </p>
                    </div>
                </div>
                <a href="logout.php" class="btn btn-sm rounded-pill fw-semibold no-print"
                   style="background: rgba(220, 38, 38, 0.08); color: #DC2626; border: 1px solid rgba(220, 38, 38, 0.15); padding: 8px 18px;">
                    <i class="fas fa-sign-out-alt me-1"></i> Déconnexion
                </a>
            </div>

            <!-- STATISTIQUES -->
            <div class="row g-3 mb-4">
                <div class="col-md-4">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #2563EB !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(37, 99, 235, 0.12); color: #2563EB; font-size: 1.3rem;">
                                <i class="fas fa-user-graduate"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.5rem; color: #2563EB;"><?= $total_eleves ?></div>
                        <div class="small text-secondary fw-semibold">Total élèves actifs</div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #10B981 !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.3rem;">
                                <i class="fas fa-arrow-down"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.3rem; color: #059669;"><?= number_format($grand_total_paye, 0, ',', ' ') ?> FCFA</div>
                        <div class="small text-secondary fw-semibold">Total payé</div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #F59E0B !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(245, 158, 11, 0.12); color: #D97706; font-size: 1.3rem;">
                                <i class="fas fa-arrow-up"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.3rem; color: #D97706;"><?= number_format($grand_total_dû, 0, ',', ' ') ?> FCFA</div>
                        <div class="small text-secondary fw-semibold">Total dû</div>
                    </div>
                </div>
            </div>

            <!-- FILTRES -->
            <div class="card border-0 rounded-4 shadow-sm mb-4 filters-card">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                        <i class="fas fa-filter me-2" style="color: #D4AF37;"></i> Filtres
                    </h6>
                    <form method="GET" action="admin_liste_eleves.php" class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label fw-semibold small">Nom, prénom, matricule</label>
                            <input type="text" name="search" class="form-control rounded-3"
                                   value="<?= htmlspecialchars($search_term) ?>" placeholder="Rechercher...">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-semibold small">Classe</label>
                            <select name="classe" class="form-select rounded-3">
                                <option value="0">Toutes</option>
                                <?php foreach ($classes as $c): ?>
                                    <option value="<?= $c['id_classe'] ?>" <?= $f_classe == $c['id_classe'] ? 'selected' : '' ?>><?= htmlspecialchars($c['libelle']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-semibold small">Année</label>
                            <select name="annee" class="form-select rounded-3">
                                <option value="0">Toutes</option>
                                <?php foreach ($annees as $a): ?>
                                    <option value="<?= $a['id_annee'] ?>" <?= $f_annee == $a['id_annee'] ? 'selected' : '' ?>><?= htmlspecialchars($a['libelle']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2 d-flex align-items-end gap-2">
                            <button type="submit" class="btn rounded-pill fw-semibold flex-grow-1"
                                    style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 9px 16px;">
                                <i class="fas fa-search"></i>
                            </button>
                            <button type="button" onclick="window.print()" class="btn rounded-pill fw-semibold"
                                    style="background: #8B5CF6; color: white; border: none; padding: 9px 16px;">
                                <i class="fas fa-print"></i>
                            </button>
                        </div>
                        <div class="col-12">
                            <a href="admin_liste_eleves.php" class="btn rounded-pill fw-semibold btn-sm"
                               style="background: #94a3b8; color: white; border: none; padding: 6px 14px;">
                                <i class="fas fa-times me-1"></i> Réinitialiser
                            </a>
                        </div>
                    </form>
                </div>
            </div>

            <!-- CLASSES PAR NIVEAU -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-layer-group me-2" style="color: #D4AF37;"></i>
                            Classes par niveau
                        </h6>
                        <div class="d-flex flex-wrap gap-2">
                            <?php foreach ($groupes as $niveau => $data): ?>
                                <span class="badge rounded-pill fw-bold"
                                      style="background: #DBEAFE; color: #1E40AF; padding: 6px 14px; font-size: 0.75rem;">
                                    <?= htmlspecialchars($niveau) ?>
                                    <span class="ms-1" style="background: #2563EB; color: white; padding: 1px 8px; border-radius: 50rem; font-size: 0.65rem;"><?= $data['nb_classes'] ?></span>
                                </span>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <?php if (empty($groupes)): ?>
                        <div class="text-center py-5 text-secondary">
                            <i class="fas fa-school" style="font-size: 2.5rem; color: #CBD5E1;"></i>
                            <h6 class="mt-3 fw-bold" style="color: #0A2540;">Aucune classe trouvée</h6>
                            <p class="small mb-0">Ajustez vos filtres ou vérifiez les inscriptions.</p>
                        </div>
                    <?php else: ?>
                        <?php foreach ($groupes as $niveau => $data): ?>
                            <div class="mb-4">
                                <h6 class="niveau-section-title mb-3">
                                    <i class="fas fa-graduation-cap me-2" style="color: #D4AF37;"></i>
                                    <?= htmlspecialchars($niveau) ?>
                                    <small class="fw-normal text-secondary ms-2" style="font-family: 'Inter', sans-serif; font-size: 0.8rem;">
                                        (<?= $data['nb_classes'] ?> classes, <?= $data['total_eleves'] ?> élèves)
                                    </small>
                                </h6>
                                <div class="table-responsive">
                                    <table class="table table-hover align-middle mb-0">
                                        <thead>
                                            <tr>
                                                <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Classe</th>
                                                <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Effectif</th>
                                                <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Année</th>
                                                <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($data['classes'] as $classe): ?>
                                                <tr>
                                                    <td><strong style="color: #0A2540;"><?= htmlspecialchars($classe['classe_libelle']) ?></strong></td>
                                                    <td>
                                                        <span class="badge-effectif">
                                                            <i class="fas fa-user me-1"></i><?= $classe['effectif'] ?> élève<?= $classe['effectif'] > 1 ? 's' : '' ?>
                                                        </span>
                                                    </td>
                                                    <td>
                                                        <span class="badge-annee">
                                                            <i class="fas fa-calendar-alt me-1"></i><?= htmlspecialchars($classe['annee_scolaire'] ?? 'N/A') ?>
                                                        </span>
                                                    </td>
                                                    <td class="text-end">
                                                        <a href="admin_liste_eleves.php?classe=<?= $classe['id_classe'] ?>"
                                                           class="btn btn-sm rounded-circle d-flex align-items-center justify-content-center ms-auto"
                                                           style="width: 34px; height: 34px; background: #DBEAFE; color: #2563EB; border: none;"
                                                           title="Voir les élèves">
                                                            <i class="fas fa-eye"></i>
                                                        </a>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>

            <!-- LISTE DES ÉLÈVES -->
            <div class="card border-0 rounded-4 shadow-sm">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-list me-2" style="color: #D4AF37;"></i>
                            Liste des élèves
                        </h6>
                        <span class="badge rounded-pill fw-semibold"
                              style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.75rem; padding: 6px 14px;">
                            <?= $nb_eleves_list ?> élève(s)
                        </span>
                    </div>

                    <?php if (empty($eleves)): ?>
                        <div class="text-center py-5 text-secondary">
                            <i class="fas fa-user-graduate" style="font-size: 2.5rem; color: #CBD5E1;"></i>
                            <h6 class="mt-3 fw-bold" style="color: #0A2540;">Aucun élève trouvé</h6>
                            <p class="small mb-0">Ajustez vos filtres ou vérifiez les inscriptions.</p>
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Matricule</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Nom & Prénom</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Classe</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Niveau</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Statut</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Dû</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Payé</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Solde</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($eleves as $e):
                                        $id_e = (int)($e[$primary_key] ?? $e['id_eleve'] ?? $e['id'] ?? 0);
                                        $solde = (float)$e['solde'];
                                    ?>
                                        <tr>
                                            <td><code style="color: #B8941F; background: rgba(212, 175, 55, 0.1); padding: 2px 8px; border-radius: 6px;"><?= htmlspecialchars($e['matricule'] ?? '-') ?></code></td>
                                            <td>
                                                <a href="fiche_eleve.php?id=<?= $id_e ?>" class="text-decoration-none fw-semibold" style="color: #2563EB;">
                                                    <?= htmlspecialchars($e['nom'] . ' ' . $e['prenom']) ?>
                                                </a>
                                            </td>
                                            <td class="text-secondary small"><?= htmlspecialchars($e['classe_libelle'] ?? 'Non inscrit') ?></td>
                                            <td class="text-secondary small"><?= htmlspecialchars($e['niveau_libelle'] ?? '-') ?></td>
                                            <td>
                                                <span class="badge-statut <?= ($e['nb_inscriptions'] ?? 0) > 0 ? 'inscrit' : 'non-inscrit' ?>">
                                                    <?= ($e['nb_inscriptions'] ?? 0) > 0 ? 'Inscrit' : 'Non inscrit' ?>
                                                </span>
                                            </td>
                                            <td class="text-end text-secondary small"><?= number_format((float)$e['total_dû'], 0, ',', ' ') ?></td>
                                            <td class="text-end text-secondary small"><?= number_format((float)$e['total_paye'], 0, ',', ' ') ?></td>
                                            <td class="text-end fw-bold" style="color: <?= $solde > 0 ? '#DC2626' : '#059669' ?>;">
                                                <?= number_format($solde, 0, ',', ' ') ?>
                                            </td>
                                            <td class="text-end">
                                                <a href="fiche_eleve.php?id=<?= $id_e ?>"
                                                   class="btn btn-sm rounded-circle d-flex align-items-center justify-content-center ms-auto"
                                                   style="width: 34px; height: 34px; background: #DCFCE7; color: #059669; border: none;"
                                                   title="Voir la fiche complète">
                                                    <i class="fas fa-id-card"></i>
                                                </a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- FOOTER -->
            <div class="text-center text-secondary py-4 mt-4 border-top">
                <small>&copy; <?= date('Y') ?> Centre Scolaire Henri Asnath — Tous droits réservés</small>
            </div>

        </div>
    </main>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>