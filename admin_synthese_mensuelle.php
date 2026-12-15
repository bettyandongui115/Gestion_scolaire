<?php
// admin_synthese_mensuelle.php - Synthèse mensuelle des présences et salaires
// VERSION OPTIMISÉE - Préchargement en masse pour éviter les timeouts MySQL
session_start();

if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';
require_once 'calcul_paie.php';

// Optimisations PHP pour éviter les timeouts
ini_set('max_execution_time', 300);
ini_set('memory_limit', '512M');

// Allonger les timeouts MySQL côté session
if (isset($pdo)) {
    try {
        $pdo->exec("SET SESSION wait_timeout = 600");
        $pdo->exec("SET SESSION interactive_timeout = 600");
    } catch (PDOException $e) {
        // silencieux
    }
}

// ✅ get_dashboard_url.php est optionnel — on l'inclut s'il existe
$has_helper = file_exists(__DIR__ . '/get_dashboard_url.php');
if ($has_helper) {
    require_once 'get_dashboard_url.php';
}

$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';
$user_id = $_SESSION['user_id'];

$acces_autorise = false;
$roles_autorises = ['DGA', 'DAF', 'DG', 'PROMOTEUR','SUPERVISEUR'];

if($type_utilisateur == 'utilisateur' && in_array($role_nom, $roles_autorises)) {
    $acces_autorise = true;
} elseif($type_utilisateur == 'personnel' && in_array($role_nom, $roles_autorises)) {
    $acces_autorise = true;
}

if(!$acces_autorise) {
    header('Location: acces_refuse.php');
    exit;
}

// ===== Récupérer les infos utilisateur pour la sidebar =====
if($type_utilisateur == 'utilisateur') {
    $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch();
} else {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch();
}

// =====================================================
// ✅ DÉTECTION DYNAMIQUE DU TABLEAU DE BORD SELON LE RÔLE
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
        'DGA'                     => 'admin_dg.php',
        'PROMOTEUR'               => 'admin.php',
    ];

    if (isset($map_dashboards[$role_upper])) {
        $dashboard_url = $map_dashboards[$role_upper];
    } else {
        $dashboard_url = 'index.php';
    }

    if (!file_exists(__DIR__ . '/' . $dashboard_url)) {
        $dashboard_url = 'index.php';
    }
}

// Badge messages non lus pour la sidebar
$stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE id_destinataire = ? AND lu = 0");
$stmt->execute([$user_id]);
$non_lus = $stmt->fetch()['total'] ?? 0;

// =====================================================
// FONCTIONS UTILITAIRES
// =====================================================

function columnExists(PDO $pdo, string $table, string $column): bool {
    static $cache = [];
    $key = $table . '.' . $column;
    if (isset($cache[$key])) return $cache[$key];
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
        $stmt->execute([$table, $column]);
        $cache[$key] = (int)$stmt->fetchColumn() > 0;
    } catch (PDOException $e) {
        $cache[$key] = false;
    }
    return $cache[$key];
}

function firstExistingColumn(PDO $pdo, string $table, array $candidats): ?string {
    foreach ($candidats as $c) {
        if (columnExists($pdo, $table, $c)) return $c;
    }
    return null;
}

$col_date          = firstExistingColumn($pdo, 'presences', ['date_jour', 'date_presence', 'date']);
$col_arrivee       = firstExistingColumn($pdo, 'presences', ['heure_arrivee', 'heure_entree', 'arrivee']);
$col_depart        = firstExistingColumn($pdo, 'presences', ['heure_depart', 'heure_sortie', 'depart']);
$col_duree         = firstExistingColumn($pdo, 'presences', ['duree', 'duree_travail', 'heures_travaillees']);
$col_retard        = firstExistingColumn($pdo, 'presences', ['minutes_retard', 'retard_minutes', 'retard']);
$col_statut        = firstExistingColumn($pdo, 'presences', ['statut', 'statut_presence']);
$col_id_utilisateur = firstExistingColumn($pdo, 'presences', ['id_utilisateur', 'utilisateur_id']);
$col_type_employe  = firstExistingColumn($pdo, 'presences', ['type_employe', 'type_utilisateur']);

$presences_table_ok = $col_date && $col_id_utilisateur;

$mois = (int)($_GET['mois'] ?? date('m'));
$annee = (int)($_GET['annee'] ?? date('Y'));
$type_filtre = $_GET['type'] ?? 'tout';
$niveau_filtre = (int)($_GET['niveau'] ?? 0);

// =====================================================
// RÉCUPÉRATION DES EMPLOYÉS
// =====================================================

$enseignants = [];
if($type_filtre == 'tout' || $type_filtre == 'enseignant') {
    $sql_enseignants = "SELECT e.*, n.libelle as niveau_libelle 
                        FROM enseignants e 
                        LEFT JOIN niveaux n ON e.id_niveau = n.id_niveau 
                        WHERE e.actif = 1";
    if($niveau_filtre > 0) $sql_enseignants .= " AND e.id_niveau = " . (int)$niveau_filtre;
    $enseignants = $pdo->query($sql_enseignants)->fetchAll(PDO::FETCH_ASSOC);
}

$personnel = [];
if($type_filtre == 'tout' || $type_filtre == 'personnel') {
    $sql_personnel = "SELECT p.*, r.nom_role as role_nom 
                      FROM personnel_administratif p 
                      LEFT JOIN roles r ON p.id_role = r.id_role 
                      WHERE p.actif = 1";
    $personnel = $pdo->query($sql_personnel)->fetchAll(PDO::FETCH_ASSOC);
}

$niveaux = $pdo->query("SELECT * FROM niveaux ORDER BY libelle")->fetchAll(PDO::FETCH_ASSOC);

$date_debut = sprintf('%04d-%02d-01', $annee, $mois);
$date_fin = date('Y-m-t', strtotime($date_debut));

// =====================================================
// ⚡ PRÉCHARGEMENT EN MASSE (évite les timeouts MySQL)
// =====================================================

// 1) Toutes les présences du mois, en UNE seule requête
$presences_par_employe = [];
if ($presences_table_ok) {
    $select_masse = [];
    $select_masse[] = "`$col_id_utilisateur` AS id_utilisateur";
    if ($col_type_employe) $select_masse[] = "`$col_type_employe` AS type_employe";
    $select_masse[] = "`$col_date` AS date_jour";
    $select_masse[] = $col_arrivee ? "`$col_arrivee` AS heure_arrivee" : "NULL AS heure_arrivee";
    $select_masse[] = $col_depart  ? "`$col_depart`  AS heure_depart"  : "NULL AS heure_depart";
    $select_masse[] = $col_duree   ? "`$col_duree`   AS duree"         : "NULL AS duree";
    $select_masse[] = $col_retard  ? "`$col_retard`  AS minutes_retard": "0 AS minutes_retard";
    $select_masse[] = $col_statut  ? "`$col_statut`  AS statut"        : "NULL AS statut";

    $sql_masse = "SELECT " . implode(', ', $select_masse) . "
                  FROM presences
                  WHERE `$col_date` BETWEEN :d1 AND :d2
                  ORDER BY `$col_date`, `$col_id_utilisateur`";

    try {
        $stmt = $pdo->prepare($sql_masse);
        $stmt->execute(['d1' => $date_debut, 'd2' => $date_fin]);
        $toutes_presences = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($toutes_presences as $row) {
            $id_u = (int)$row['id_utilisateur'];
            $type_u = $row['type_employe'] ?? 'inconnu';
            $key = $type_u . '-' . $id_u;
            if (!isset($presences_par_employe[$key])) {
                $presences_par_employe[$key] = [];
            }
            $presences_par_employe[$key][] = $row;
        }
    } catch (PDOException $e) {
        error_log("[SYNTHESE] Erreur préchargement présences: " . $e->getMessage());
        $presences_par_employe = [];
    }
}

// 2) Précalcul des retards par employé (en une passe)
$retards_par_employe = [];
foreach ($presences_par_employe as $key => $rows) {
    $total_min = 0;
    $jours_retard = 0;
    foreach ($rows as $r) {
        $min = (int)($r['minutes_retard'] ?? 0);
        if ($min > 0) {
            $jours_retard++;
            $total_min += $min;
        }
    }
    $retards_par_employe[$key] = [
        'minutes' => $total_min,
        'jours'   => $jours_retard
    ];
}

// 3) Précalcul des heures travaillées par employé (basé sur les présences déjà chargées)
$heures_par_employe = [];
foreach ($presences_par_employe as $key => $rows) {
    // Grouper par date_jour
    $par_jour = [];
    foreach ($rows as $r) {
        $jour = $r['date_jour'];
        if (!isset($par_jour[$jour])) {
            $par_jour[$jour] = ['arrivee' => null, 'depart' => null, 'nb' => 0];
        }
        // On se base sur heure_arrivee et heure_depart si dispo, sinon date_presence
        if (!empty($r['heure_arrivee'])) {
            $arr = $r['date_jour'] . ' ' . $r['heure_arrivee'];
            if ($par_jour[$jour]['arrivee'] === null || $arr < $par_jour[$jour]['arrivee']) {
                $par_jour[$jour]['arrivee'] = $arr;
            }
        }
        if (!empty($r['heure_depart'])) {
            $dep = $r['date_jour'] . ' ' . $r['heure_depart'];
            if ($par_jour[$jour]['depart'] === null || $dep > $par_jour[$jour]['depart']) {
                $par_jour[$jour]['depart'] = $dep;
            }
        }
        $par_jour[$jour]['nb']++;
    }

    $total_heures = 0;
    foreach ($par_jour as $jour => $info) {
        // Nécessite au moins 2 scans (arrivée + départ) pour compter des heures
        if ($info['nb'] >= 2 && $info['arrivee'] && $info['depart']) {
            $duree = (strtotime($info['depart']) - strtotime($info['arrivee'])) / 3600;
            $total_heures += max(0, $duree);
        }
    }

    $heures_par_employe[$key] = [
        'heures_travaillees' => $total_heures,
        'jours_presents'     => count($par_jour)
    ];
}

// =====================================================
// CALCUL DE LA SYNTHÈSE
// =====================================================

$synthese_data = [];

// --- Enseignants ---
foreach($enseignants as $ens) {
    $id_utilisateur = (int)$ens['id_enseignant'];
    $key = 'enseignant-' . $id_utilisateur;

    // Paie : appel unique et léger (requête indexée sur l'employé)
    $paie = calculerPaieEmploye($id_utilisateur, 'enseignant', $mois, $annee, $pdo);

    // Heures et jours : depuis le préchargement
    $heures_info = $heures_par_employe[$key] ?? ['heures_travaillees' => 0, 'jours_presents' => 0];

    // Détail présences : depuis le préchargement
    $presences = $presences_par_employe[$key] ?? [];

    // Retards : depuis le préchargement
    $retard_info = $retards_par_employe[$key] ?? ['minutes' => 0, 'jours' => 0];

    $synthese_data[] = [
        'type' => 'enseignant',
        'id' => $id_utilisateur,
        'nom' => $ens['prenom'] . ' ' . $ens['nom'],
        'niveau' => $ens['niveau_libelle'] ?? 'Non défini',
        'statut_emploi' => $ens['statut_emploi'] ?? 'PERMANENT',
        'heures_travaillees' => $heures_info['heures_travaillees'],
        'jours_presents' => $heures_info['jours_presents'],
        'minutes_retard' => $retard_info['minutes'],
        'jours_avec_retard' => $retard_info['jours'],
        'salaire_base' => $paie['salaire_base'] ?? 0,
        'salaire_net' => $paie['salaire_net'] ?? 0,
        'penalites' => $paie['penalites'] ?? 0,
        'heures_validees' => $paie['heures_validees'] ?? 0,
        'heures_annulees' => $paie['heures_annulees'] ?? 0,
        'type_contrat' => $paie['type_contrat'] ?? 'PERMANENT',
        'presences_detail' => $presences
    ];
}

// --- Personnel ---
foreach($personnel as $pers) {
    $id_utilisateur = (int)$pers['id_personnel'];
    $key = 'personnel-' . $id_utilisateur;

    $paie = calculerPaieEmploye($id_utilisateur, 'personnel', $mois, $annee, $pdo);
    $heures_info = $heures_par_employe[$key] ?? ['heures_travaillees' => 0, 'jours_presents' => 0];
    $presences = $presences_par_employe[$key] ?? [];
    $retard_info = $retards_par_employe[$key] ?? ['minutes' => 0, 'jours' => 0];

    $synthese_data[] = [
        'type' => 'personnel',
        'id' => $id_utilisateur,
        'nom' => $pers['prenom'] . ' ' . $pers['nom'],
        'niveau' => $pers['role_nom'] ?? 'Administration',
        'statut_emploi' => 'PERMANENT',
        'heures_travaillees' => $heures_info['heures_travaillees'],
        'jours_presents' => $heures_info['jours_presents'],
        'minutes_retard' => $retard_info['minutes'],
        'jours_avec_retard' => $retard_info['jours'],
        'salaire_base' => $paie['salaire_base'] ?? 0,
        'salaire_net' => $paie['salaire_net'] ?? 0,
        'penalites' => $paie['penalites'] ?? 0,
        'heures_validees' => 0,
        'heures_annulees' => 0,
        'type_contrat' => 'PERMANENT',
        'presences_detail' => $presences
    ];
}

$total_heures_travaillees = array_sum(array_column($synthese_data, 'heures_travaillees'));
$total_minutes_retard = array_sum(array_column($synthese_data, 'minutes_retard'));
$total_penalites = array_sum(array_column($synthese_data, 'penalites'));
$total_salaire_net = array_sum(array_column($synthese_data, 'salaire_net'));
$total_heures_annulees = array_sum(array_column($synthese_data, 'heures_annulees'));

usort($synthese_data, fn($a, $b) => strcmp($a['nom'], $b['nom']));
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Synthèse Mensuelle - Centre Scolaire Henri Asnath</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        .fw-black { font-weight: 900 !important; }
        .min-w-0  { min-width: 0 !important; }
        @media (min-width: 992px) { main { margin-left: 260px !important; } }
        body { font-family: 'Inter', sans-serif; background: #F1F5F9; color: #1e293b; }

        .badge-type-emp {
            display: inline-block; padding: 4px 12px; border-radius: 50rem;
            font-size: 0.7rem; font-weight: 700;
        }
        .badge-type-emp.enseignant { background: #DBEAFE; color: #1E40AF; }
        .badge-type-emp.personnel  { background: #DCFCE7; color: #166534; }
        .badge-type-emp.prestataire { background: #FEE2E2; color: #991B1B; }
        .badge-type-emp.permanent  { background: #E0E7FF; color: #3730A3; }

        .retard-alert { color: #DC2626; font-weight: 700; }

        .detail-row { cursor: pointer; }
        .detail-row:hover { background-color: #F8FAFC; }
        .detail-content { display: none; }
        .detail-content.show { display: table-row; }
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
                <a href="<?= htmlspecialchars($dashboard_url) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
                <a href="admin_presences.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-qrcode" style="width: 20px; text-align: center;"></i> Présences</a>

                <a href="admin_synthese_mensuelle.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-chart-line" style="width: 20px; text-align: center;"></i> Synthèse Mensuelle</a>
               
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

        <nav class="flex-grow-1 p-3 overflow-auto">
            <a href="<?= htmlspecialchars($dashboard_url) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
            <a href="admin_presences.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-qrcode" style="width: 20px; text-align: center;"></i> Présences</a>

            <a href="admin_synthese_mensuelle.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-chart-line" style="width: 20px; text-align: center;"></i> Synthèse Mensuelle</a>
            
        </nav>

        <div class="p-3 border-top border-white border-opacity-10">
            <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
        </div>
    </aside>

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
                            <i class="fas fa-chart-line me-2" style="color: #D4AF37;"></i>
                            Synthèse Mensuelle
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-calendar me-1" style="color: #D4AF37;"></i>
                            <?= date('F Y', mktime(0, 0, 0, $mois, 1, $annee)) ?>
                            <span class="ms-2 badge rounded-pill" style="background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 0.65rem;">
                                <?= htmlspecialchars($role_nom) ?>
                            </span>
                        </p>
                    </div>
                </div>

                <div class="d-flex gap-2 flex-wrap">
                    <a href="<?= htmlspecialchars($dashboard_url) ?>" class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: 1px solid rgba(10, 37, 64, 0.15); padding: 8px 18px;">
                        <i class="fas fa-arrow-left me-1"></i> Retour au tableau de bord
                    </a>
                    <a href="logout.php" class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(220, 38, 38, 0.08); color: #DC2626; border: 1px solid rgba(220, 38, 38, 0.15); padding: 8px 18px;">
                        <i class="fas fa-sign-out-alt me-1"></i> Déconnexion
                    </a>
                </div>
            </div>

            <?php if (!$presences_table_ok): ?>
                <div class="alert alert-warning rounded-4 border-0 shadow-sm" role="alert">
                    <i class="fas fa-exclamation-triangle me-1"></i>
                    La table <code>presences</code> ne contient pas les colonnes attendues (date et identifiant utilisateur). Le détail des présences ne peut pas être affiché ; les autres données (salaires, heures calculées) restent correctes.
                </div>
            <?php endif; ?>

            <!-- FILTRES -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                        <i class="fas fa-filter me-2" style="color: #D4AF37;"></i>
                        Filtres
                    </h6>
                    <form method="GET" class="row g-3">
                        <div class="col-md-2">
                            <label class="form-label fw-semibold small">Mois</label>
                            <select name="mois" class="form-select rounded-3">
                                <?php for($m = 1; $m <= 12; $m++): ?>
                                    <option value="<?= $m ?>" <?= $m == $mois ? 'selected' : '' ?>><?= date('F', mktime(0, 0, 0, $m, 1)) ?></option>
                                <?php endfor; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fw-semibold small">Année</label>
                            <select name="annee" class="form-select rounded-3">
                                <?php for($y = date('Y') - 2; $y <= date('Y') + 1; $y++): ?>
                                    <option value="<?= $y ?>" <?= $y == $annee ? 'selected' : '' ?>><?= $y ?></option>
                                <?php endfor; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fw-semibold small">Type</label>
                            <select name="type" class="form-select rounded-3">
                                <option value="tout" <?= $type_filtre == 'tout' ? 'selected' : '' ?>>Tout</option>
                                <option value="enseignant" <?= $type_filtre == 'enseignant' ? 'selected' : '' ?>>Enseignants</option>
                                <option value="personnel" <?= $type_filtre == 'personnel' ? 'selected' : '' ?>>Personnel</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-semibold small">Niveau</label>
                            <select name="niveau" class="form-select rounded-3">
                                <option value="0">Tous les niveaux</option>
                                <?php foreach($niveaux as $n): ?>
                                    <option value="<?= $n['id_niveau'] ?>" <?= $niveau_filtre == $n['id_niveau'] ? 'selected' : '' ?>><?= htmlspecialchars($n['libelle']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3 d-flex align-items-end gap-2">
                            <button type="submit" class="btn rounded-pill fw-semibold flex-grow-1"
                                    style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 9px 16px;">
                                <i class="fas fa-filter me-1"></i> Filtrer
                            </button>
                            <a href="admin_synthese_mensuelle.php" class="btn rounded-pill fw-semibold"
                               style="background: #94a3b8; color: white; border: none; padding: 9px 16px;">
                                <i class="fas fa-undo"></i>
                            </a>
                        </div>
                    </form>
                </div>
            </div>

            <!-- STATISTIQUES -->
            <div class="row g-3 mb-4">
                <div class="col-md-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #3B82F6 !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(59, 130, 246, 0.12); color: #2563EB; font-size: 1.3rem;">
                                <i class="fas fa-clock"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.4rem; color: #2563EB;"><?= number_format($total_heures_travaillees, 1) ?>h</div>
                        <div class="small text-secondary fw-semibold">Heures travaillées</div>
                    </div>
                </div>
                <div class="col-md-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #F59E0B !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(245, 158, 11, 0.12); color: #D97706; font-size: 1.3rem;">
                                <i class="fas fa-exclamation-triangle"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.4rem; color: #D97706;"><?= number_format($total_minutes_retard) ?> min</div>
                        <div class="small text-secondary fw-semibold">Retard total</div>
                    </div>
                </div>
                <div class="col-md-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #10B981 !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.3rem;">
                                <i class="fas fa-money-bill-wave"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.1rem; color: #059669;"><?= number_format($total_salaire_net, 0, ',', ' ') ?> F</div>
                        <div class="small text-secondary fw-semibold">Masse salariale</div>
                    </div>
                </div>
                <div class="col-md-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #8B5CF6 !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(139, 92, 246, 0.12); color: #7C3AED; font-size: 1.3rem;">
                                <i class="fas fa-times-circle"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.4rem; color: #7C3AED;"><?= number_format($total_heures_annulees, 1) ?>h</div>
                        <div class="small text-secondary fw-semibold">Heures annulées</div>
                    </div>
                </div>
            </div>

            <!-- TABLEAU -->
            <div class="card border-0 rounded-4 shadow-sm">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-users me-2" style="color: #D4AF37;"></i>
                            Détail par employé
                        </h6>
                        <button class="btn btn-sm rounded-pill fw-semibold px-4"
                                style="background: linear-gradient(135deg, #10B981 0%, #059669 100%); color: white; border: none; padding: 8px 18px;"
                                onclick="exportToExcel()">
                            <i class="fas fa-file-excel me-1"></i> Exporter Excel
                        </button>
                    </div>

                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0" id="syntheseTable">
                            <thead>
                                <tr>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Employé</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Type</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Niveau/Rôle</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Contrat</th>
                                    <th class="text-uppercase small fw-bold text-secondary text-center" style="font-size: 0.7rem;">Jours</th>
                                    <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Heures</th>
                                    <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Retard</th>
                                    <th class="text-uppercase small fw-bold text-secondary text-center" style="font-size: 0.7rem;">Jours retard</th>
                                    <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">H. validées</th>
                                    <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">H. annulées</th>
                                    <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Pénalités</th>
                                    <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Salaire net</th>
                                    <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach($synthese_data as $data): ?>
                                <tr class="detail-row" onclick="toggleDetail(<?= $data['id'] ?>, '<?= $data['type'] ?>')">
                                    <td><strong style="color: #0A2540;"><?= htmlspecialchars($data['nom']) ?></strong></td>
                                    <td>
                                        <span class="badge-type-emp <?= $data['type'] ?>">
                                            <?= $data['type'] === 'enseignant' ? 'Enseignant' : 'Personnel' ?>
                                        </span>
                                    </td>
                                    <td class="text-secondary small"><?= htmlspecialchars($data['niveau']) ?></td>
                                    <td>
                                        <span class="badge-type-emp <?= $data['type_contrat'] === 'PRESTATAIRE' ? 'prestataire' : 'permanent' ?>">
                                            <?= $data['type_contrat'] ?>
                                        </span>
                                    </td>
                                    <td class="text-center"><?= $data['jours_presents'] ?></td>
                                    <td class="text-end"><?= number_format($data['heures_travaillees'], 1) ?>h</td>
                                    <td class="text-end <?= $data['minutes_retard'] > 0 ? 'retard-alert' : '' ?>">
                                        <?= number_format($data['minutes_retard']) ?>
                                    </td>
                                    <td class="text-center"><?= $data['jours_avec_retard'] ?></td>
                                    <td class="text-end"><?= number_format($data['heures_validees'], 1) ?>h</td>
                                    <td class="text-end <?= $data['heures_annulees'] > 0 ? 'retard-alert' : '' ?>">
                                        <?= number_format($data['heures_annulees'], 1) ?>h
                                    </td>
                                    <td class="text-end text-secondary small"><?= number_format($data['penalites'], 0, ',', ' ') ?></td>
                                    <td class="text-end"><strong style="color: #0A2540;"><?= number_format($data['salaire_net'], 0, ',', ' ') ?></strong></td>
                                    <td class="text-end">
                                        <button class="btn btn-sm rounded-circle d-flex align-items-center justify-content-center ms-auto"
                                                style="width: 34px; height: 34px; background: #DBEAFE; color: #2563EB; border: none;">
                                            <i class="fas fa-chevron-down"></i>
                                        </button>
                                    </td>
                                </tr>
                                <tr class="detail-content" id="detail-<?= $data['type'] ?>-<?= $data['id'] ?>">
                                    <td colspan="13" style="padding: 0; border: none;">
                                        <div class="p-4" style="background: #F8FAFC;">
                                            <h6 class="fw-bold mb-3" style="color: #0A2540;">
                                                <i class="fas fa-calendar-check me-2" style="color: #D4AF37;"></i>
                                                Détail des présences
                                            </h6>
                                            <?php if(!empty($data['presences_detail'])): ?>
                                                <div class="table-responsive">
                                                    <table class="table table-sm table-bordered mb-0">
                                                        <thead>
                                                            <tr>
                                                                <th class="text-uppercase small fw-bold" style="font-size: 0.7rem;">Date</th>
                                                                <th class="text-uppercase small fw-bold" style="font-size: 0.7rem;">Arrivée</th>
                                                                <th class="text-uppercase small fw-bold" style="font-size: 0.7rem;">Départ</th>
                                                                <th class="text-uppercase small fw-bold" style="font-size: 0.7rem;">Durée</th>
                                                                <th class="text-uppercase small fw-bold" style="font-size: 0.7rem;">Retard (min)</th>
                                                                <th class="text-uppercase small fw-bold" style="font-size: 0.7rem;">Statut</th>
                                                            </tr>
                                                        </thead>
                                                        <tbody>
                                                            <?php foreach($data['presences_detail'] as $presence): ?>
                                                            <tr>
                                                                <td class="small"><?= !empty($presence['date_jour']) ? date('d/m/Y', strtotime($presence['date_jour'])) : '-' ?></td>
                                                                <td class="small"><?= !empty($presence['heure_arrivee']) ? substr($presence['heure_arrivee'], 0, 5) : '-' ?></td>
                                                                <td class="small"><?= !empty($presence['heure_depart']) ? substr($presence['heure_depart'], 0, 5) : '-' ?></td>
                                                                <td class="small"><?= $presence['duree'] !== null && $presence['duree'] !== '' ? number_format((float)$presence['duree'], 1) . 'h' : '-' ?></td>
                                                                <td class="<?= (int)$presence['minutes_retard'] > 0 ? 'retard-alert' : '' ?>"><?= (int)$presence['minutes_retard'] ?></td>
                                                                <td>
                                                                    <span class="badge rounded-pill <?= ($presence['statut'] ?? '') === 'RETARD' ? 'bg-danger' : 'bg-success' ?>">
                                                                        <?= htmlspecialchars($presence['statut'] ?? '-') ?>
                                                                    </span>
                                                                </td>
                                                            </tr>
                                                            <?php endforeach; ?>
                                                        </tbody>
                                                    </table>
                                                </div>
                                            <?php else: ?>
                                                <p class="text-secondary small mb-0">Aucune présence enregistrée ce mois-ci</p>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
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
<script src="https://cdnjs.cloudflare.com/ajax/libs/xlsx/0.18.5/xlsx.full.min.js"></script>

<script>
    function toggleDetail(id, type) {
        const detailRow = document.getElementById('detail-' + type + '-' + id);
        detailRow.classList.toggle('show');
    }

    function exportToExcel() {
        const table = document.getElementById('syntheseTable');
        const wb = XLSX.utils.table_to_book(table, {sheet: "Synthèse"});
        XLSX.writeFile(wb, 'synthese_mensuelle_<?= $mois ?>_<?= $annee ?>.xlsx');
    }
</script>

</body>
</html>