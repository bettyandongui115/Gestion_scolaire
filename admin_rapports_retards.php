<?php
// admin_rapports_retards.php - Rapports de suivi des retards par employé
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';
require_once 'calcul_paie.php';

// ===== DÉTERMINER LE TYPE ET LE RÔLE DE L'UTILISATEUR =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$user_id = (int)($_SESSION['user_id'] ?? 0);

// Récupérer le rôle depuis la base de données (comme dans admin_presences.php)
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
$roles_autorises = ['DAF', 'DG', 'DGA', 'PROMOTEUR', 'SUPERVISEUR'];

if (!in_array($role_nom, $roles_autorises, true)) {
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

// ===== LIEN TABLEAU DE BORD SELON LE RÔLE =====
function lienTableauDeBord($role_nom) {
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

// Libellé lisible du rôle
$role_libelle = ucwords(strtolower(str_replace('_', ' ', $role_nom)));

// Paramètres de filtrage
$mois = (int)($_GET['mois'] ?? date('m'));
$annee = (int)($_GET['annee'] ?? date('Y'));
$type_filtre = $_GET['type'] ?? 'tout';
$niveau_filtre = (int)($_GET['niveau'] ?? 0);
$seuil_retard = (int)($_GET['seuil'] ?? 0);

// Traduction des mois en français
$mois_fr = [
    1 => 'Janvier', 2 => 'Février', 3 => 'Mars', 4 => 'Avril',
    5 => 'Mai', 6 => 'Juin', 7 => 'Juillet', 8 => 'Août',
    9 => 'Septembre', 10 => 'Octobre', 11 => 'Novembre', 12 => 'Décembre'
];

// =============================================
// RÉCUPÉRATION DES DONNÉES DE RETARD
// =============================================

$date_debut = sprintf('%04d-%02d-01', $annee, $mois);
$date_fin = date('Y-m-t', strtotime($date_debut));

// 1. Retards enseignants
$retards_enseignants = [];
if ($type_filtre == 'tout' || $type_filtre == 'enseignant') {
    $sql = "
        SELECT 
            p.id_utilisateur,
            p.type_employe,
            p.date_jour,
            p.heure_arrivee,
            p.minutes_retard,
            p.statut,
            e.id_enseignant,
            e.nom,
            e.prenom,
            e.statut_emploi,
            n.libelle as niveau_libelle
        FROM presences p
        JOIN enseignants e ON e.id_enseignant = p.id_utilisateur
        LEFT JOIN niveaux n ON n.id_niveau = e.id_niveau
        WHERE p.type_employe = 'enseignant'
        AND p.date_jour BETWEEN :date_debut AND :date_fin
        AND p.minutes_retard > 0
        AND e.actif = 1
    ";
    
    $params_enseignants = [
        'date_debut' => $date_debut,
        'date_fin'   => $date_fin
    ];

    if ($niveau_filtre > 0) {
        $sql .= " AND e.id_niveau = :niveau_filtre";
        $params_enseignants['niveau_filtre'] = $niveau_filtre;
    }
    
    if ($seuil_retard > 0) {
        $sql .= " AND p.minutes_retard >= :seuil_retard";
        $params_enseignants['seuil_retard'] = $seuil_retard;
    }
    
    $sql .= " ORDER BY p.minutes_retard DESC";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params_enseignants);
    $retards_enseignants = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// 2. Retards personnel
$retards_personnel = [];
if ($type_filtre == 'tout' || $type_filtre == 'personnel') {
    $sql = "
        SELECT 
            p.id_utilisateur,
            p.type_employe,
            p.date_jour,
            p.heure_arrivee,
            p.minutes_retard,
            p.statut,
            pers.id_personnel,
            pers.nom,
            pers.prenom,
            r.nom_role as role_nom
        FROM presences p
        JOIN personnel_administratif pers ON pers.id_personnel = p.id_utilisateur
        LEFT JOIN roles r ON r.id_role = pers.id_role
        WHERE p.type_employe = 'personnel'
        AND p.date_jour BETWEEN :date_debut AND :date_fin
        AND p.minutes_retard > 0
        AND pers.actif = 1
    ";
    
    $params_personnel = [
        'date_debut' => $date_debut,
        'date_fin'   => $date_fin
    ];

    if ($seuil_retard > 0) {
        $sql .= " AND p.minutes_retard >= :seuil_retard";
        $params_personnel['seuil_retard'] = $seuil_retard;
    }
    
    $sql .= " ORDER BY p.minutes_retard DESC";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params_personnel);
    $retards_personnel = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// Fusionner et trier
$tous_retards = array_merge($retards_enseignants, $retards_personnel);
usort($tous_retards, fn($a, $b) => $b['minutes_retard'] - $a['minutes_retard']);

// Stats par employé
$stats_par_employe = [];
foreach ($tous_retards as $retard) {
    $id = $retard['id_utilisateur'];
    $type = $retard['type_employe'];
    $cle = $type . '_' . $id;
    
    if (!isset($stats_par_employe[$cle])) {
        $stats_par_employe[$cle] = [
            'id' => $id,
            'type' => $type,
            'nom' => $retard['prenom'] . ' ' . $retard['nom'],
            'niveau' => $retard['niveau_libelle'] ?? $retard['role_nom'] ?? 'Non défini',
            'statut_emploi' => $retard['statut_emploi'] ?? 'PERMANENT',
            'total_retard_minutes' => 0,
            'nombre_retards' => 0,
            'retard_max' => 0,
            'details' => []
        ];
    }
    
    $stats_par_employe[$cle]['total_retard_minutes'] += $retard['minutes_retard'];
    $stats_par_employe[$cle]['nombre_retards']++;
    $stats_par_employe[$cle]['retard_max'] = max($stats_par_employe[$cle]['retard_max'], $retard['minutes_retard']);
    $stats_par_employe[$cle]['details'][] = $retard;
}

usort($stats_par_employe, fn($a, $b) => $b['total_retard_minutes'] - $a['total_retard_minutes']);

// Stats globales
$total_retards = count($tous_retards);
$total_minutes_retard = array_sum(array_column($tous_retards, 'minutes_retard'));
$retard_moyen = $total_retards > 0 ? $total_minutes_retard / $total_retards : 0;
$employes_avec_retard = count($stats_par_employe);

// Niveaux pour filtre
$niveaux = $pdo->query("SELECT * FROM niveaux ORDER BY libelle")->fetchAll(PDO::FETCH_ASSOC);

?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Rapports de Retards - Centre Scolaire Henri Asnath</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        .detail-content { display: none; }
        .detail-content.show { display: table-row; }
        .detail-row { cursor: pointer; transition: background-color 0.2s ease; }
        .detail-row:hover { background-color: #f8fafc; }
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
                   style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                    Menu principal
                </p>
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
                <a href="admin_rapports_retards.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                    <i class="fas fa-exclamation-triangle" style="width: 20px; text-align: center;"></i> Rapports Retards
                </a>
                <a href="admin_employes.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-users" style="width: 20px; text-align: center;"></i> Employés
                </a>
                <a href="logout.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mt-4 text-decoration-none fw-medium"
                   style="color: #FCA5A5; font-size: 0.875rem;">
                    <i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion
                </a>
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
                    <span class="d-block fw-black text-white" style="font-family: 'Playfair Display', serif; font-size: 1.05rem;">
                        Henri Asnath
                    </span>
                    <span class="d-block text-uppercase fw-bold" style="color: #D4AF37; font-size: 0.55rem; letter-spacing: 0.2em;">
                        Centre Scolaire
                    </span>
                </div>
            </div>
        </div>

        <!-- Identité dynamique de la personne connectée -->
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
                        <?= htmlspecialchars($role_libelle) ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <p class="text-uppercase fw-bold mb-2 px-2 mt-2"
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                Menu principal
            </p>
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
            <a href="admin_rapports_retards.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                <i class="fas fa-exclamation-triangle" style="width: 20px; text-align: center;"></i> Rapports Retards
            </a>
            <a href="admin_employes.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-users" style="width: 20px; text-align: center;"></i> Employés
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

    <!-- ===== CONTENU PRINCIPAL ===== -->
    <main class="flex-grow-1" style="min-width: 0;">
        <style>@media(min-width: 992px){main{ margin-left: 260px !important; }}</style>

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
                            <i class="fas fa-exclamation-triangle me-2" style="color: #D4AF37;"></i>
                            Rapports de Retards
                        </h4>
                        <p class="text-secondary small mb-0">
                            Suivi des retards par employé — synthèse et détail
                        </p>
                    </div>
                </div>
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <span class="badge rounded-pill fw-semibold"
                          style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.78rem; padding: 8px 16px;">
                        <i class="far fa-calendar-alt me-1" style="color: #D4AF37;"></i><?= $mois_fr[$mois] . ' ' . $annee ?>
                    </span>
                </div>
            </div>

            <!-- Filtres -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <form method="GET" class="row g-3">
                        <div class="col-md-2">
                            <label class="form-label small fw-semibold text-uppercase" style="color:#0A2540; font-size:0.7rem; letter-spacing:0.05em;">Mois</label>
                            <select name="mois" class="form-select rounded-3">
                                <?php foreach($mois_fr as $m_num => $m_nom): ?>
                                    <option value="<?= $m_num ?>" <?= $m_num == $mois ? 'selected' : '' ?>>
                                        <?= $m_nom ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small fw-semibold text-uppercase" style="color:#0A2540; font-size:0.7rem; letter-spacing:0.05em;">Année</label>
                            <select name="annee" class="form-select rounded-3">
                                <?php for($y = date('Y') - 2; $y <= date('Y') + 1; $y++): ?>
                                    <option value="<?= $y ?>" <?= $y == $annee ? 'selected' : '' ?>><?= $y ?></option>
                                <?php endfor; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small fw-semibold text-uppercase" style="color:#0A2540; font-size:0.7rem; letter-spacing:0.05em;">Type</label>
                            <select name="type" class="form-select rounded-3">
                                <option value="tout" <?= $type_filtre == 'tout' ? 'selected' : '' ?>>Tout</option>
                                <option value="enseignant" <?= $type_filtre == 'enseignant' ? 'selected' : '' ?>>Enseignants</option>
                                <option value="personnel" <?= $type_filtre == 'personnel' ? 'selected' : '' ?>>Personnel</option>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small fw-semibold text-uppercase" style="color:#0A2540; font-size:0.7rem; letter-spacing:0.05em;">Niveau</label>
                            <select name="niveau" class="form-select rounded-3">
                                <option value="0">Tous les niveaux</option>
                                <?php foreach($niveaux as $n): ?>
                                    <option value="<?= $n['id_niveau'] ?>" <?= $niveau_filtre == $n['id_niveau'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($n['libelle']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small fw-semibold text-uppercase" style="color:#0A2540; font-size:0.7rem; letter-spacing:0.05em;">Seuil retard (min)</label>
                            <input type="number" name="seuil" class="form-control rounded-3" value="<?= $seuil_retard ?>" min="0" placeholder="Min">
                        </div>
                        <div class="col-md-2 d-flex align-items-end gap-2">
                            <button type="submit" class="btn rounded-3 fw-semibold text-white w-100"
                                    style="background:#0A2540; border:none;">
                                <i class="fas fa-filter me-1" style="color:#D4AF37;"></i> Filtrer
                            </button>
                            <a href="admin_rapports_retards.php" class="btn rounded-3 fw-semibold w-100"
                               style="background: rgba(10,37,64,0.08); color:#0A2540; border:1px solid rgba(10,37,64,0.15);">
                                <i class="fas fa-undo"></i>
                            </a>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Statistiques globales -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <div class="text-secondary fw-semibold text-uppercase mb-1" style="font-size:0.68rem; letter-spacing:0.06em;">Total retards</div>
                                <div class="fw-black" style="font-size:1.85rem; color:#DC2626; letter-spacing:-0.5px;"><?= $total_retards ?></div>
                            </div>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width:48px; height:48px; background:rgba(220,38,38,0.1);">
                                <i class="fas fa-clock" style="color:#DC2626; font-size:1.2rem;"></i>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <div class="text-secondary fw-semibold text-uppercase mb-1" style="font-size:0.68rem; letter-spacing:0.06em;">Total minutes</div>
                                <div class="fw-black" style="font-size:1.85rem; color:#D97706; letter-spacing:-0.5px;"><?= number_format($total_minutes_retard) ?></div>
                            </div>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width:48px; height:48px; background:rgba(217,119,6,0.1);">
                                <i class="fas fa-hourglass-half" style="color:#D97706; font-size:1.2rem;"></i>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <div class="text-secondary fw-semibold text-uppercase mb-1" style="font-size:0.68rem; letter-spacing:0.06em;">Retard moyen</div>
                                <div class="fw-black" style="font-size:1.85rem; color:#2563EB; letter-spacing:-0.5px;"><?= number_format($retard_moyen, 1) ?> <small class="fs-6">min</small></div>
                            </div>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width:48px; height:48px; background:rgba(37,99,235,0.1);">
                                <i class="fas fa-calculator" style="color:#2563EB; font-size:1.2rem;"></i>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <div class="text-secondary fw-semibold text-uppercase mb-1" style="font-size:0.68rem; letter-spacing:0.06em;">Employés concernés</div>
                                <div class="fw-black" style="font-size:1.85rem; color:#0A2540; letter-spacing:-0.5px;"><?= $employes_avec_retard ?></div>
                            </div>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width:48px; height:48px; background:rgba(10,37,64,0.08);">
                                <i class="fas fa-users" style="color:#0A2540; font-size:1.2rem;"></i>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Tableau classement par employé -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-header bg-white border-0 p-4 d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <h5 class="mb-0 fw-bold" style="color:#0A2540;">
                        <i class="fas fa-user-clock me-2" style="color:#D4AF37;"></i>
                        Classement des employés par retard total
                    </h5>
                    <button class="btn btn-sm rounded-pill fw-semibold px-3"
                            style="background: rgba(16,185,129,0.1); color:#059669; border:1px solid rgba(16,185,129,0.3);"
                            onclick="exportToExcel()">
                        <i class="fas fa-file-excel me-1"></i> Exporter Excel
                    </button>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0" id="retardsTable">
                        <thead style="background:#F8FAFC;">
                            <tr style="font-size:0.78rem; text-transform:uppercase; letter-spacing:0.04em; color:#64748B;">
                                <th class="ps-4">Rang</th>
                                <th>Employé</th>
                                <th>Type</th>
                                <th>Niveau/Rôle</th>
                                <th>Contrat</th>
                                <th>Nombre retards</th>
                                <th>Total retard (min)</th>
                                <th>Retard max (min)</th>
                                <th class="pe-4">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if(empty($stats_par_employe)): ?>
                                <tr>
                                    <td colspan="9" class="text-center p-5">
                                        <i class="fas fa-check-circle fa-2x mb-2" style="color:#10B981;"></i>
                                        <p class="text-muted mb-0">Aucun retard enregistré pour cette période</p>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach($stats_par_employe as $index => $stat): ?>
                                <tr class="detail-row" onclick="toggleDetail('<?= $stat['type'] ?>_<?= $stat['id'] ?>')">
                                    <td class="ps-4">
                                        <span class="badge rounded-pill <?= $index < 3 ? 'bg-danger' : 'bg-secondary' ?>">
                                            #<?= $index + 1 ?>
                                        </span>
                                    </td>
                                    <td><strong style="color:#0A2540;"><?= htmlspecialchars($stat['nom']) ?></strong></td>
                                    <td>
                                        <span class="badge rounded-pill <?= $stat['type'] === 'enseignant' ? 'bg-primary-subtle text-primary-emphasis' : 'bg-secondary-subtle text-secondary-emphasis' ?>">
                                            <?= $stat['type'] === 'enseignant' ? 'Enseignant' : 'Personnel' ?>
                                        </span>
                                    </td>
                                    <td class="text-secondary small"><?= htmlspecialchars($stat['niveau']) ?></td>
                                    <td>
                                        <span class="badge rounded-pill <?= $stat['statut_emploi'] === 'PRESTATAIRE' ? 'bg-warning-subtle text-warning-emphasis' : 'bg-info-subtle text-info-emphasis' ?>">
                                            <?= htmlspecialchars($stat['statut_emploi']) ?>
                                        </span>
                                    </td>
                                    <td><?= $stat['nombre_retards'] ?></td>
                                    <td>
                                        <strong class="<?= $stat['total_retard_minutes'] > 60 ? 'text-danger' : ($stat['total_retard_minutes'] > 30 ? 'text-warning' : 'text-success') ?>">
                                            <?= number_format($stat['total_retard_minutes']) ?>
                                        </strong>
                                    </td>
                                    <td><?= number_format($stat['retard_max']) ?></td>
                                    <td class="pe-4">
                                        <button class="btn btn-sm rounded-circle"
                                                style="background:rgba(10,37,64,0.06); color:#0A2540; width:32px; height:32px;">
                                            <i class="fas fa-chevron-down" id="icon-<?= $stat['type'] ?>_<?= $stat['id'] ?>"></i>
                                        </button>
                                    </td>
                                </tr>
                                <tr class="detail-content" id="detail-<?= $stat['type'] ?>_<?= $stat['id'] ?>">
                                    <td colspan="9" class="p-0">
                                        <div class="p-4" style="background:#F8FAFC;">
                                            <h6 class="mb-3 fw-bold" style="color:#0A2540;">
                                                <i class="fas fa-list me-1" style="color:#D4AF37;"></i>
                                                Détail des retards — <?= htmlspecialchars($stat['nom']) ?>
                                            </h6>
                                            <table class="table table-sm table-bordered bg-white mb-0">
                                                <thead style="background:#E2E8F0;">
                                                    <tr style="font-size:0.75rem; text-transform:uppercase; letter-spacing:0.04em; color:#475569;">
                                                        <th>Date</th>
                                                        <th>Heure arrivée</th>
                                                        <th>Retard (min)</th>
                                                        <th>Statut</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <?php foreach($stat['details'] as $detail): ?>
                                                    <tr>
                                                        <td><?= date('d/m/Y', strtotime($detail['date_jour'])) ?></td>
                                                        <td><?= substr($detail['heure_arrivee'], 0, 5) ?></td>
                                                        <td class="<?= $detail['minutes_retard'] > 10 ? 'text-danger fw-bold' : 'text-warning fw-semibold' ?>">
                                                            <?= number_format($detail['minutes_retard']) ?>
                                                        </td>
                                                        <td>
                                                            <span class="badge rounded-pill <?= $detail['statut'] === 'RETARD' ? 'bg-danger' : 'bg-success' ?>">
                                                                <?= htmlspecialchars($detail['statut']) ?>
                                                            </span>
                                                        </td>
                                                    </tr>
                                                    <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Liste détaillée -->
            <div class="card border-0 rounded-4 shadow-sm">
                <div class="card-header bg-white border-0 p-4">
                    <h5 class="mb-0 fw-bold" style="color:#0A2540;">
                        <i class="fas fa-list me-2" style="color:#D4AF37;"></i>
                        Liste détaillée de tous les retards
                    </h5>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle mb-0">
                        <thead style="background:#F8FAFC;">
                            <tr style="font-size:0.78rem; text-transform:uppercase; letter-spacing:0.04em; color:#64748B;">
                                <th class="ps-4">Date</th>
                                <th>Employé</th>
                                <th>Type</th>
                                <th>Heure arrivée</th>
                                <th>Retard (min)</th>
                                <th class="pe-4">Statut</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if(empty($tous_retards)): ?>
                                <tr>
                                    <td colspan="6" class="text-center p-4">
                                        <p class="text-muted mb-0">Aucun retard enregistré</p>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach($tous_retards as $retard): ?>
                                <tr>
                                    <td class="ps-4"><?= date('d/m/Y', strtotime($retard['date_jour'])) ?></td>
                                    <td><?= htmlspecialchars($retard['prenom'] . ' ' . $retard['nom']) ?></td>
                                    <td>
                                        <span class="badge rounded-pill <?= $retard['type_employe'] === 'enseignant' ? 'bg-primary-subtle text-primary-emphasis' : 'bg-secondary-subtle text-secondary-emphasis' ?>">
                                            <?= $retard['type_employe'] === 'enseignant' ? 'Ens.' : 'Pers.' ?>
                                        </span>
                                    </td>
                                    <td><?= substr($retard['heure_arrivee'], 0, 5) ?></td>
                                    <td class="<?= $retard['minutes_retard'] > 10 ? 'text-danger fw-bold' : 'text-warning fw-semibold' ?>">
                                        <?= number_format($retard['minutes_retard']) ?>
                                    </td>
                                    <td class="pe-4">
                                        <span class="badge rounded-pill <?= $retard['statut'] === 'RETARD' ? 'bg-danger' : 'bg-success' ?>">
                                            <?= htmlspecialchars($retard['statut']) ?>
                                        </span>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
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
    function toggleDetail(id) {
        const detailRow = document.getElementById('detail-' + id);
        const icon = document.getElementById('icon-' + id);
        
        detailRow.classList.toggle('show');
        if (icon) {
            icon.classList.toggle('fa-chevron-down');
            icon.classList.toggle('fa-chevron-up');
        }
    }

    function exportToExcel() {
        const originalTable = document.getElementById('retardsTable');
        const clonedTable = originalTable.cloneNode(true);
        
        // Retirer les sous-lignes de détails pour garder un fichier propre
        const detailRows = clonedTable.querySelectorAll('.detail-content');
        detailRows.forEach(row => row.remove());
        
        const wb = XLSX.utils.table_to_book(clonedTable, {sheet: "Retards"});
        XLSX.writeFile(wb, 'rapports_retards_<?= $mois ?>_<?= $annee ?>.xlsx');
    }
</script>
</body>
</html>