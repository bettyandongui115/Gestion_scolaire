<?php
// admin_historique_presences.php - Historique des présences avec impression
session_start();

// Vérifier si l'utilisateur est connecté
if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// ===== DÉTERMINER LE TYPE D'UTILISATEUR ET SON RÔLE =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';
$user_id = $_SESSION['user_id'];

// ===== LISTE DES RÔLES AUTORISÉS =====
$roles_autorises = ['PROMOTEUR', 'DG', 'DGA', 'DAF', 'SUPERVISEUR'];

$acces_autorise = false;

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
// Cas 3 : Enseignant (table enseignants)
elseif($type_utilisateur == 'enseignant') {
    $acces_autorise = false;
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
} elseif($type_utilisateur == 'personnel') {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch();
} else {
    $user = $_SESSION;
}

// ===== DÉTERMINER LE TABLEAU DE BORD SELON LE RÔLE =====
$dashboard_url = 'admin_personnel_dashboard.php';

switch($role_nom) {
    case 'PROMOTEUR':
        $dashboard_url = 'admin.php';
        break;
    case 'DG':
    case 'DGA':
        $dashboard_url = 'admin_dg.php';
        break;
    case 'DAF':
        $dashboard_url = 'admin_daf.php';
        break;
    case 'SUPERVISEUR':
        $dashboard_url = 'admin_superviseur.php';
        break;
    default:
        $dashboard_url = 'admin_personnel_dashboard.php';
        break;
}

// ===== FILTRES =====
$filtre_date_debut = isset($_GET['date_debut']) ? $_GET['date_debut'] : date('Y-m-d', strtotime('-30 days'));
$filtre_date_fin = isset($_GET['date_fin']) ? $_GET['date_fin'] : date('Y-m-d');
$filtre_type = isset($_GET['type']) ? $_GET['type'] : 'tous';
$filtre_statut = isset($_GET['statut']) ? $_GET['statut'] : 'tous';
$filtre_recherche = isset($_GET['recherche']) ? trim($_GET['recherche']) : '';
$vue = isset($_GET['vue']) ? $_GET['vue'] : 'jour';

// ===== RÉCUPÉRATION DE L'HISTORIQUE (requête paramétrée) =====
// Avant : type/statut/recherche étaient concaténés directement dans le SQL.
// Un caractère comme une apostrophe dans une recherche (ex: "N'Guessan")
// faisait planter la requête et la page retombait sur d'anciennes données.
$sql = "
    SELECT p.*, 
           CASE 
               WHEN p.type_employe = 'enseignant' THEN e.nom
               WHEN p.type_employe = 'personnel' THEN pa.nom
           END as nom,
           CASE 
               WHEN p.type_employe = 'enseignant' THEN e.prenom
               WHEN p.type_employe = 'personnel' THEN pa.prenom
           END as prenom,
           CASE 
               WHEN p.type_employe = 'enseignant' THEN e.matricule
               WHEN p.type_employe = 'personnel' THEN pa.matricule
           END as matricule,
           CASE 
               WHEN p.type_employe = 'enseignant' THEN e.specialite
               WHEN p.type_employe = 'personnel' THEN pa.fonction
           END as fonction
    FROM presences p
    LEFT JOIN enseignants e ON p.type_employe = 'enseignant' AND p.id_utilisateur = e.id_enseignant
    LEFT JOIN personnel_administratif pa ON p.type_employe = 'personnel' AND p.id_utilisateur = pa.id_personnel
    WHERE p.date_jour BETWEEN :date_debut AND :date_fin
";

$params = [
    'date_debut' => $filtre_date_debut,
    'date_fin'   => $filtre_date_fin,
];

if($filtre_type != 'tous') {
    $sql .= " AND p.type_employe = :type_employe";
    $params['type_employe'] = $filtre_type;
}
if($filtre_statut != 'tous') {
    $sql .= " AND p.statut = :statut";
    $params['statut'] = $filtre_statut;
}
if($filtre_recherche !== '') {
    $sql .= " AND (e.nom LIKE :r1 OR e.prenom LIKE :r2 OR e.matricule LIKE :r3
               OR pa.nom LIKE :r4 OR pa.prenom LIKE :r5 OR pa.matricule LIKE :r6)";
    $recherche_like = '%' . $filtre_recherche . '%';
    $params['r1'] = $recherche_like;
    $params['r2'] = $recherche_like;
    $params['r3'] = $recherche_like;
    $params['r4'] = $recherche_like;
    $params['r5'] = $recherche_like;
    $params['r6'] = $recherche_like;
}

$sql .= " ORDER BY p.date_jour DESC, p.date_presence DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$historique = $stmt->fetchAll();

// ===== REGROUPEMENT PAR PÉRIODE =====
function getPeriode($date, $vue) {
    $timestamp = strtotime($date);
    if($vue == 'jour') {
        return date('Y-m-d', $timestamp);
    } elseif($vue == 'semaine') {
        $semaine = date('W', $timestamp);
        $annee = date('Y', $timestamp);
        return "Semaine $semaine - $annee";
    } elseif($vue == 'mois') {
        return date('F Y', $timestamp);
    }
    return date('Y-m-d', $timestamp);
}

function getPeriodeSort($date, $vue) {
    $timestamp = strtotime($date);
    if($vue == 'jour') {
        return date('Y-m-d', $timestamp);
    } elseif($vue == 'semaine') {
        $semaine = date('W', $timestamp);
        $annee = date('Y', $timestamp);
        return $annee . '-' . str_pad($semaine, 2, '0', STR_PAD_LEFT);
    } elseif($vue == 'mois') {
        return date('Y-m', $timestamp);
    }
    return date('Y-m-d', $timestamp);
}

// Grouper les données
$groupes = [];
foreach($historique as $row) {
    $periode = getPeriode($row['date_jour'], $vue);
    $sort_key = getPeriodeSort($row['date_jour'], $vue);
    
    if(!isset($groupes[$periode])) {
        $groupes[$periode] = [
            'sort_key' => $sort_key,
            'items' => [],
            'total' => 0,
            'present' => 0,
            'absent' => 0,
            'retard' => 0,
            'absent_justifie' => 0
        ];
    }
    
    $groupes[$periode]['items'][] = $row;
    $groupes[$periode]['total']++;
    
    if($row['statut'] == 'PRESENT') $groupes[$periode]['present']++;
    elseif($row['statut'] == 'ABSENT') $groupes[$periode]['absent']++;
    elseif($row['statut'] == 'RETARD') $groupes[$periode]['retard']++;
    elseif($row['statut'] == 'ABSENT_JUSTIFIE') $groupes[$periode]['absent_justifie']++;
}

// Trier les groupes
uksort($groupes, function($a, $b) use ($groupes) {
    return strcmp($groupes[$b]['sort_key'], $groupes[$a]['sort_key']);
});

// ===== STATISTIQUES GLOBALES =====
$total_presences = count($historique);
$stats_par_statut = [];
$stats_par_statut['PRESENT'] = 0;
$stats_par_statut['ABSENT'] = 0;
$stats_par_statut['RETARD'] = 0;
$stats_par_statut['ABSENT_JUSTIFIE'] = 0;

foreach($historique as $row) {
    if(isset($stats_par_statut[$row['statut']])) {
        $stats_par_statut[$row['statut']]++;
    }
}

// Messages non lus
$stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE id_destinataire = ? AND lu = 0");
$stmt->execute([$_SESSION['user_id']]);
$non_lus = $stmt->fetch()['total'] ?? 0;

// ===== TOTAUX RAPIDES : JOUR / SEMAINE / MOIS (indépendants des filtres) =====
function getStatsPeriode($pdo, $date_debut, $date_fin) {
    $stmt = $pdo->prepare("
        SELECT statut, COUNT(*) as nb
        FROM presences
        WHERE date_jour BETWEEN :d1 AND :d2
        GROUP BY statut
    ");
    $stmt->execute(['d1' => $date_debut, 'd2' => $date_fin]);
    $rows = $stmt->fetchAll();

    $stats = ['total' => 0, 'PRESENT' => 0, 'ABSENT' => 0, 'RETARD' => 0, 'ABSENT_JUSTIFIE' => 0];
    foreach($rows as $r) {
        if(isset($stats[$r['statut']])) {
            $stats[$r['statut']] = (int)$r['nb'];
        }
        $stats['total'] += (int)$r['nb'];
    }
    return $stats;
}

$aujourdhui = date('Y-m-d');
$debut_semaine = date('Y-m-d', strtotime('monday this week'));
$fin_semaine = date('Y-m-d', strtotime('sunday this week'));
$debut_mois = date('Y-m-01');
$fin_mois = date('Y-m-t');

$stats_jour = getStatsPeriode($pdo, $aujourdhui, $aujourdhui);
$stats_semaine = getStatsPeriode($pdo, $debut_semaine, $fin_semaine);
$stats_mois = getStatsPeriode($pdo, $debut_mois, $fin_mois);

// Déterminer la période pour l'impression
$periode_impression = '';
if($vue == 'jour') {
    $periode_impression = 'Jour';
} elseif($vue == 'semaine') {
    $periode_impression = 'Semaine';
} else {
    $periode_impression = 'Mois';
}
// ===== VARIABLES POUR LA SIDEBAR PARTAGÉE =====
$current_page = basename($_SERVER['PHP_SELF']);

$total_actualites = 0;
try {
    $total_actualites = (int)$pdo->query("SELECT COUNT(*) FROM actualites WHERE publie = 1")->fetchColumn();
} catch (PDOException $e) { $total_actualites = 0; }

$stats = [
    'eleves'       => 0,
    'classes'      => 0,
    'personnel'    => 0,
    'enseignants'  => 0,
    'utilisateurs' => 0,
];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Historique des présences - Centre Scolaire Henri Asnath</title>

    <!-- ===== BOOTSTRAP 5 ===== -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <!-- ===== FONT AWESOME ===== -->
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">

    <!-- ===== GOOGLE FONTS ===== -->
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

    <!-- ===== STYLE IMPRESSION UNIQUEMENT (indispensable) ===== -->
    <style>
        @media print {
            @page { margin: 1.5cm; }
            body { background: white !important; }
            .sidebar, .offcanvas, .mobile-toggle-btn,
            .topbar-actions, .filter-card, .vue-selector,
            .quick-stats-grid, .screen-only, .no-print {
                display: none !important;
            }
            .main-printable {
                margin-left: 0 !important;
                padding: 0 !important;
            }
            .print-only { display: block !important; }
            .quick-stat-card {
                box-shadow: none !important;
                border: 1px solid #ccc !important;
                break-inside: avoid;
            }
            .groupe-periode {
                background: #eee !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
                break-inside: avoid;
            }
            table { page-break-inside: auto; }
            tr { page-break-inside: avoid; }
            .badge-statut, .badge-type {
                border: 1px solid #ccc;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
        }
        .print-only { display: none; }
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
            <?php include 'sidebar_admin_content.php'; ?>
        </div>
    </div>

    <!-- ============================================================ -->
    <!-- ===== SIDEBAR DESKTOP ===== -->
    <!-- ============================================================ -->
    <aside class="sidebar d-none d-lg-flex flex-column flex-shrink-0 text-white position-fixed top-0 start-0 h-100 overflow-auto"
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
                        <?= htmlspecialchars($role_nom ?: 'Utilisateur') ?>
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
    <main class="main-printable flex-grow-1" style="min-width: 0;">
        <style>@media(min-width: 992px){.main-printable{ margin-left: 260px !important; }}</style>

        <div class="p-3 p-lg-4">

            <!-- ===== TOP BAR ===== -->
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
                <div class="d-flex align-items-center gap-3">
                    <button class="mobile-toggle-btn btn d-lg-none border-0 p-2" type="button"
                            data-bs-toggle="offcanvas" data-bs-target="#sidebarMobile"
                            style="background: white; box-shadow: 0 2px 10px rgba(0,0,0,0.08);">
                        <i class="fas fa-bars" style="color: #0A2540; font-size: 1.2rem;"></i>
                    </button>

                    <div>
                        <h4 class="fw-black mb-1" style="font-family: 'Playfair Display', serif; color: #0A2540;">
                            <i class="fas fa-calendar-check me-2" style="color: #D4AF37;"></i>
                            Historique des présences
                        </h4>
                        <p class="text-secondary small mb-0">
                            Consultez l'historique complet des présences
                        </p>
                    </div>
                </div>

                <div class="topbar-actions d-flex align-items-center gap-2 flex-wrap">
                    <!-- ✅ LIEN DYNAMIQUE SELON LE RÔLE -->
                    <a href="<?= htmlspecialchars($dashboard_url) ?>"
                       class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: 1px solid rgba(10, 37, 64, 0.15); padding: 8px 18px;">
                        <i class="fas fa-home me-1"></i> Tableau de bord
                    </a>

                    <button class="btn btn-sm rounded-pill fw-semibold"
                            style="background: #DCFCE7; color: #166534; border: none; padding: 8px 18px;"
                            onclick="window.print()">
                        <i class="fas fa-print me-1"></i> Imprimer
                    </button>
                </div>
            </div>

            <!-- ===== EN-TÊTE IMPRESSION (masqué à l'écran) ===== -->
            <div class="print-only text-center mb-4 pb-3 border-bottom border-2" style="border-color: #0A2540 !important;">
                <h2 class="fw-black mb-1" style="font-family: 'Playfair Display', serif; color: #0A2540;">
                    Centre Scolaire Henri Asnath
                </h2>
                <p class="mb-1 small">
                    Historique des présences — Vue par <strong><?= htmlspecialchars($periode_impression) ?></strong>
                </p>
                <p class="mb-1 small">
                    Période du <strong><?= date('d/m/Y', strtotime($filtre_date_debut)) ?></strong>
                    au <strong><?= date('d/m/Y', strtotime($filtre_date_fin)) ?></strong>
                </p>
                <p class="mb-0 small text-secondary">
                    Imprimé le <?= date('d/m/Y à H:i') ?>
                </p>
            </div>

            <!-- ============================================================ -->
            <!-- ===== VUE D'ENSEMBLE (Jour / Semaine / Mois) ===== -->
            <!-- ============================================================ -->
            <div class="screen-only mb-3">
                <h6 class="text-uppercase fw-bold text-secondary mb-3"
                    style="font-size: 0.75rem; letter-spacing: 0.08em;">
                    <i class="fas fa-chart-line me-1" style="color: #D4AF37;"></i>Vue d'ensemble
                </h6>
            </div>

            <div class="row g-3 mb-4 quick-stats-grid">
                <?php
                $periodes_rapides = [
                    [
                        'label' => "Aujourd'hui",
                        'icon' => 'fa-calendar-day',
                        'dates' => date('d/m/Y', strtotime($aujourdhui)),
                        'stats' => $stats_jour,
                    ],
                    [
                        'label' => 'Cette semaine',
                        'icon' => 'fa-calendar-week',
                        'dates' => date('d/m', strtotime($debut_semaine)) . ' — ' . date('d/m/Y', strtotime($fin_semaine)),
                        'stats' => $stats_semaine,
                    ],
                    [
                        'label' => 'Ce mois',
                        'icon' => 'fa-calendar-alt',
                        'dates' => date('F Y', strtotime($debut_mois)),
                        'stats' => $stats_mois,
                    ],
                ];
                foreach($periodes_rapides as $p):
                    $t = max($p['stats']['total'], 1);
                    $pct_present = round($p['stats']['PRESENT'] / $t * 100);
                    $pct_absent = round($p['stats']['ABSENT'] / $t * 100);
                    $pct_retard = round($p['stats']['RETARD'] / $t * 100);
                    $pct_justifie = round($p['stats']['ABSENT_JUSTIFIE'] / $t * 100);
                ?>
                    <div class="col-md-4">
                        <div class="card border-0 rounded-4 shadow-sm h-100 quick-stat-card overflow-hidden">
                            <div style="height: 4px; background: linear-gradient(90deg, #0A2540 0%, #D4AF37 100%);"></div>
                            <div class="card-body p-4">
                                <div class="d-flex justify-content-between align-items-start mb-3">
                                    <div>
                                        <div class="fw-bold mb-1" style="color: #0A2540; font-size: 0.95rem;">
                                            <?= htmlspecialchars($p['label']) ?>
                                        </div>
                                        <div class="text-secondary" style="font-size: 0.72rem; font-weight: 500;">
                                            <?= htmlspecialchars($p['dates']) ?>
                                        </div>
                                    </div>
                                    <div class="d-flex align-items-center justify-content-center rounded-3 flex-shrink-0"
                                         style="width: 44px; height: 44px; background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 1.1rem;">
                                        <i class="fas <?= $p['icon'] ?>"></i>
                                    </div>
                                </div>

                                <div class="fw-black mb-1" style="font-size: 2.2rem; color: #0A2540; letter-spacing: -1px; line-height: 1;">
                                    <?= $p['stats']['total'] ?>
                                </div>
                                <div class="text-secondary fw-semibold text-uppercase mb-3"
                                     style="font-size: 0.72rem; letter-spacing: 0.05em;">
                                    Enregistrement<?= $p['stats']['total'] > 1 ? 's' : '' ?>
                                </div>

                                <div class="d-flex flex-wrap gap-2">
                                    <span class="badge rounded-pill fw-semibold"
                                          style="background: #DCFCE7; color: #166534; font-size: 0.72rem; padding: 5px 10px;">
                                        <i class="fas fa-circle me-1" style="font-size: 0.5rem;"></i>
                                        <?= $p['stats']['PRESENT'] ?> présents
                                    </span>
                                    <span class="badge rounded-pill fw-semibold"
                                          style="background: #FEE2E2; color: #991B1B; font-size: 0.72rem; padding: 5px 10px;">
                                        <i class="fas fa-circle me-1" style="font-size: 0.5rem;"></i>
                                        <?= $p['stats']['ABSENT'] ?> absents
                                    </span>
                                    <span class="badge rounded-pill fw-semibold"
                                          style="background: #FEF3C7; color: #92400E; font-size: 0.72rem; padding: 5px 10px;">
                                        <i class="fas fa-circle me-1" style="font-size: 0.5rem;"></i>
                                        <?= $p['stats']['RETARD'] ?> retards
                                    </span>
                                    <?php if($p['stats']['ABSENT_JUSTIFIE'] > 0): ?>
                                        <span class="badge rounded-pill fw-semibold"
                                              style="background: #DBEAFE; color: #1E40AF; font-size: 0.72rem; padding: 5px 10px;">
                                            <i class="fas fa-circle me-1" style="font-size: 0.5rem;"></i>
                                            <?= $p['stats']['ABSENT_JUSTIFIE'] ?> justifiés
                                        </span>
                                    <?php endif; ?>
                                </div>

                                <?php if($p['stats']['total'] > 0): ?>
                                    <div class="d-flex mt-3 rounded-pill overflow-hidden" style="height: 6px; background: #F1F5F9;">
                                        <span style="width: <?= $pct_present ?>%; background: #10B981;"></span>
                                        <span style="width: <?= $pct_absent ?>%; background: #DC2626;"></span>
                                        <span style="width: <?= $pct_retard ?>%; background: #F59E0B;"></span>
                                        <span style="width: <?= $pct_justifie ?>%; background: #3B82F6;"></span>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <!-- ============================================================ -->
            <!-- ===== STATISTIQUES DE LA PÉRIODE FILTRÉE ===== -->
            <!-- ============================================================ -->
            <div class="screen-only mb-3">
                <h6 class="text-uppercase fw-bold text-secondary mb-3"
                    style="font-size: 0.75rem; letter-spacing: 0.08em;">
                    <i class="fas fa-filter me-1" style="color: #D4AF37;"></i>Résultats du filtre sélectionné
                </h6>
            </div>

            <div class="row g-3 mb-4">
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Total
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 1.1rem;">
                                <i class="fas fa-clock"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;">
                            <?= $total_presences ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Enregistrements</div>
                    </div>
                </div>

                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Présents
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.1rem;">
                                <i class="fas fa-check-circle"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #059669; letter-spacing: -0.5px;">
                            <?= $stats_par_statut['PRESENT'] ?? 0 ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Présences</div>
                    </div>
                </div>

                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Absents
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(220, 38, 38, 0.12); color: #DC2626; font-size: 1.1rem;">
                                <i class="fas fa-times-circle"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #DC2626; letter-spacing: -0.5px;">
                            <?= $stats_par_statut['ABSENT'] ?? 0 ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Absences</div>
                    </div>
                </div>

                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Retards
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(245, 158, 11, 0.12); color: #D97706; font-size: 1.1rem;">
                                <i class="fas fa-clock"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #D97706; letter-spacing: -0.5px;">
                            <?= $stats_par_statut['RETARD'] ?? 0 ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Retards</div>
                    </div>
                </div>
            </div>

            <!-- ============================================================ -->
            <!-- ===== FILTRES ===== -->
            <!-- ============================================================ -->
            <div class="card border-0 rounded-4 shadow-sm mb-4 filter-card">
                <div class="card-body p-4">
                    <form method="GET" class="row g-3 align-items-end" id="filtreForm">
                        <input type="hidden" name="vue" value="<?= htmlspecialchars($vue) ?>">

                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                <i class="fas fa-calendar me-1" style="color: #D4AF37;"></i>Date début
                            </label>
                            <input type="date" name="date_debut" value="<?= htmlspecialchars($filtre_date_debut) ?>"
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                        </div>

                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                <i class="fas fa-calendar me-1" style="color: #D4AF37;"></i>Date fin
                            </label>
                            <input type="date" name="date_fin" value="<?= htmlspecialchars($filtre_date_fin) ?>"
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                        </div>

                        <div class="col-md-2">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                <i class="fas fa-users me-1" style="color: #D4AF37;"></i>Type
                            </label>
                            <select name="type" class="form-select rounded-3"
                                    style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                                <option value="tous" <?= $filtre_type == 'tous' ? 'selected' : '' ?>>Tous</option>
                                <option value="enseignant" <?= $filtre_type == 'enseignant' ? 'selected' : '' ?>>Enseignants</option>
                                <option value="personnel" <?= $filtre_type == 'personnel' ? 'selected' : '' ?>>Personnel</option>
                            </select>
                        </div>

                        <div class="col-md-2">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                <i class="fas fa-info-circle me-1" style="color: #D4AF37;"></i>Statut
                            </label>
                            <select name="statut" class="form-select rounded-3"
                                    style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                                <option value="tous" <?= $filtre_statut == 'tous' ? 'selected' : '' ?>>Tous</option>
                                <option value="PRESENT" <?= $filtre_statut == 'PRESENT' ? 'selected' : '' ?>>Présent</option>
                                <option value="ABSENT" <?= $filtre_statut == 'ABSENT' ? 'selected' : '' ?>>Absent</option>
                                <option value="RETARD" <?= $filtre_statut == 'RETARD' ? 'selected' : '' ?>>Retard</option>
                                <option value="ABSENT_JUSTIFIE" <?= $filtre_statut == 'ABSENT_JUSTIFIE' ? 'selected' : '' ?>>Absent justifié</option>
                            </select>
                        </div>

                        <div class="col-md-2">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                <i class="fas fa-search me-1" style="color: #D4AF37;"></i>Recherche
                            </label>
                            <input type="text" name="recherche" placeholder="Nom, matricule..."
                                   value="<?= htmlspecialchars($filtre_recherche) ?>"
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                        </div>

                        <div class="col-12">
                            <button type="submit" class="btn rounded-pill fw-semibold text-white px-4"
                                    style="background: #0A2540; border: none; padding: 10px 24px;">
                                <i class="fas fa-search me-1" style="color: #D4AF37;"></i> Filtrer
                            </button>
                            <a href="admin_historique_presences.php"
                               class="btn rounded-pill fw-semibold px-4 ms-2"
                               style="background: #F1F5F9; color: #64748B; border: none; padding: 10px 24px;">
                                <i class="fas fa-times me-1"></i> Réinitialiser
                            </a>
                        </div>
                    </form>
                </div>
            </div>

            <!-- ============================================================ -->
            <!-- ===== VUE SELECTOR (Jour / Semaine / Mois) ===== -->
            <!-- ============================================================ -->
            <div class="d-flex gap-2 mb-3 flex-wrap vue-selector">
                <a href="?<?= http_build_query(array_merge($_GET, ['vue' => 'jour'])) ?>"
                   class="btn btn-sm rounded-pill fw-semibold"
                   style="<?= $vue == 'jour'
                       ? 'background: #0A2540; color: white; border: none; padding: 8px 20px;'
                       : 'background: white; color: #0A2540; border: 1.5px solid rgba(10, 37, 64, 0.15); padding: 8px 20px;' ?>">
                    <i class="fas fa-calendar-day me-1" style="<?= $vue == 'jour' ? 'color: #D4AF37;' : 'color: #D4AF37;' ?>"></i> Jour
                </a>
                <a href="?<?= http_build_query(array_merge($_GET, ['vue' => 'semaine'])) ?>"
                   class="btn btn-sm rounded-pill fw-semibold"
                   style="<?= $vue == 'semaine'
                       ? 'background: #0A2540; color: white; border: none; padding: 8px 20px;'
                       : 'background: white; color: #0A2540; border: 1.5px solid rgba(10, 37, 64, 0.15); padding: 8px 20px;' ?>">
                    <i class="fas fa-calendar-week me-1" style="<?= $vue == 'semaine' ? 'color: #D4AF37;' : 'color: #D4AF37;' ?>"></i> Semaine
                </a>
                <a href="?<?= http_build_query(array_merge($_GET, ['vue' => 'mois'])) ?>"
                   class="btn btn-sm rounded-pill fw-semibold"
                   style="<?= $vue == 'mois'
                       ? 'background: #0A2540; color: white; border: none; padding: 8px 20px;'
                       : 'background: white; color: #0A2540; border: 1.5px solid rgba(10, 37, 64, 0.15); padding: 8px 20px;' ?>">
                    <i class="fas fa-calendar-alt me-1" style="<?= $vue == 'mois' ? 'color: #D4AF37;' : 'color: #D4AF37;' ?>"></i> Mois
                </a>
            </div>

            <!-- ============================================================ -->
            <!-- ===== HISTORIQUE DÉTAILLÉ ===== -->
            <!-- ============================================================ -->
            <div class="screen-only mb-3">
                <h6 class="text-uppercase fw-bold text-secondary mb-3"
                    style="font-size: 0.75rem; letter-spacing: 0.08em;">
                    <i class="fas fa-list me-1" style="color: #D4AF37;"></i>Historique détaillé
                </h6>
            </div>

            <div id="historiqueContainer">
                <?php if(count($groupes) > 0): ?>
                    <?php foreach($groupes as $periode => $groupe): ?>

                        <!-- Bandeau de période -->
                        <div class="groupe-periode rounded-3 p-3 mb-3 d-flex justify-content-between align-items-center flex-wrap gap-2"
                             style="background: rgba(10, 37, 64, 0.06); border: 1px solid rgba(10, 37, 64, 0.12);">
                            <span class="fw-bold" style="color: #0A2540; font-size: 0.95rem;">
                                <i class="fas fa-folder-open me-1" style="color: #D4AF37;"></i>
                                <?= htmlspecialchars($periode) ?>
                            </span>
                            <div class="d-flex flex-wrap gap-3" style="font-size: 0.82rem;">
                                <span style="color: #059669;">
                                    <i class="fas fa-check-circle me-1"></i> <?= $groupe['present'] ?>
                                </span>
                                <span style="color: #DC2626;">
                                    <i class="fas fa-times-circle me-1"></i> <?= $groupe['absent'] ?>
                                </span>
                                <span style="color: #D97706;">
                                    <i class="fas fa-clock me-1"></i> <?= $groupe['retard'] ?>
                                </span>
                                <span style="color: #1E40AF;">
                                    <i class="fas fa-check me-1"></i> <?= $groupe['absent_justifie'] ?>
                                </span>
                                <span class="fw-bold" style="color: #0A2540;">
                                    Total : <?= $groupe['total'] ?>
                                </span>
                            </div>
                        </div>

                        <!-- Tableau du groupe -->
                        <div class="card border-0 rounded-4 shadow-sm mb-4 overflow-hidden">
                            <div class="table-responsive">
                                <table class="table align-middle mb-0">
                                    <thead>
                                        <tr class="border-bottom" style="background: #F8FAFC;">
                                            <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Date</th>
                                            <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Employé</th>
                                            <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Matricule</th>
                                            <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Type</th>
                                            <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Statut</th>
                                            <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Arrivée</th>
                                            <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Départ</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach($groupe['items'] as $row):
                                            $statut_lower = strtolower($row['statut']);
                                            $couleurs_statut = [
                                                'present'          => ['bg' => '#DCFCE7', 'color' => '#166534'],
                                                'absent'           => ['bg' => '#FEE2E2', 'color' => '#991B1B'],
                                                'retard'           => ['bg' => '#FEF3C7', 'color' => '#92400E'],
                                                'absent_justifie'  => ['bg' => '#DBEAFE', 'color' => '#1E40AF'],
                                            ];
                                            $cs = $couleurs_statut[$statut_lower] ?? ['bg' => '#F1F5F9', 'color' => '#475569'];

                                            $type_lower = $row['type_employe'];
                                            $couleur_type = $type_lower === 'enseignant'
                                                ? ['bg' => '#DCFCE7', 'color' => '#059669']
                                                : ['bg' => 'rgba(10, 37, 64, 0.08)', 'color' => '#0A2540'];
                                        ?>
                                            <tr class="border-bottom">
                                                <td class="small text-secondary">
                                                    <?= date('d/m/Y', strtotime($row['date_jour'])) ?>
                                                </td>
                                                <td>
                                                    <strong style="color: #0A2540; font-size: 0.88rem;">
                                                        <?= htmlspecialchars(($row['prenom'] ?? '') . ' ' . ($row['nom'] ?? '')) ?>
                                                    </strong>
                                                </td>
                                                <td class="small text-secondary">
                                                    <?= htmlspecialchars($row['matricule'] ?? '—') ?>
                                                </td>
                                                <td>
                                                    <span class="badge rounded-pill fw-semibold"
                                                          style="background: <?= $couleur_type['bg'] ?>;
                                                                 color: <?= $couleur_type['color'] ?>;
                                                                 font-size: 0.68rem; padding: 5px 10px;">
                                                        <?= $type_lower == 'enseignant' ? 'Enseignant' : 'Personnel' ?>
                                                    </span>
                                                </td>
                                                <td>
                                                    <span class="badge rounded-pill fw-semibold"
                                                          style="background: <?= $cs['bg'] ?>;
                                                                 color: <?= $cs['color'] ?>;
                                                                 font-size: 0.68rem; padding: 5px 12px;">
                                                        <?= htmlspecialchars(str_replace('_', ' ', $row['statut'])) ?>
                                                    </span>
                                                </td>
                                                <td class="small" style="color: #0A2540; font-weight: 600;">
                                                    <?= date('H:i', strtotime($row['date_presence'])) ?>
                                                </td>
                                                <td class="small" style="color: #0A2540; font-weight: 600;">
                                                    <?php if(!empty($row['heure_depart'])): ?>
                                                        <?= date('H:i', strtotime($row['heure_depart'])) ?>
                                                    <?php else: ?>
                                                        <span class="text-secondary">—</span>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                    <?php endforeach; ?>
                <?php else: ?>
                    <div class="card border-0 rounded-4 shadow-sm">
                        <div class="card-body text-center py-5" style="color: #94A3B8;">
                            <i class="fas fa-inbox d-block mb-3" style="font-size: 3rem; color: #CBD5E1;"></i>
                            <h5 class="fw-bold" style="color: #0A2540;">Aucun enregistrement trouvé</h5>
                            <p class="small mb-0">Aucun résultat pour la période et les filtres sélectionnés.</p>
                        </div>
                    </div>
                <?php endif; ?>
            </div>

            <!-- ===== FOOTER ===== -->
            <div class="text-center text-secondary py-4 mt-4 border-top screen-only">
                <small>&copy; <?= date('Y') ?> Centre Scolaire Henri Asnath — Tous droits réservés</small>
            </div>

        </div>
    </main>

</div>

<!-- ===== BOOTSTRAP JS ===== -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>