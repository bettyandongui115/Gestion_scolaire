<?php
// gestionnaire_rapports.php - Système de rapports vers le DAF
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

$has_helper = file_exists(__DIR__ . '/get_dashboard_url.php');
if ($has_helper) {
    require_once 'get_dashboard_url.php';
}

$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';
$user_id = (int)($_SESSION['user_id'] ?? 0);

$roles_autorises = ['GESTIONNAIRE', 'COMPTABLE', 'DAF', 'DIRECTEUR_ETUDES'];
if (!in_array($role_nom, $roles_autorises)) {
    header('Location: acces_refuse.php');
    exit;
}

// =====================================================
// DÉTECTION DYNAMIQUE DU TABLEAU DE BORD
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
        'ADMIN'                   => 'gestionnaire_dashboard.php',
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
        $dashboard_url = 'index.php';
    }
}

// =====================================================
// EXPÉDITEUR
// =====================================================
$id_expediteur_admin = null;
$id_utilisateur_rapport = null;
$user = [];

if ($type_utilisateur === 'personnel') {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ? AND actif = 1 LIMIT 1");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $id_expediteur_admin = $user_id;
} elseif ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ? LIMIT 1");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $id_utilisateur_rapport = $user_id;
}

// =====================================================
// FONCTIONS
// =====================================================
function formatDate(?string $date): string {
    if (empty($date)) return '-';
    return date('d/m/Y H:i', strtotime($date));
}
function getBadgeStatut(string $statut): string {
    $badges = [
        'envoye' => '<span class="badge-statut envoye">Envoyé</span>',
        'lu' => '<span class="badge-statut lu">Lu</span>',
        'traite' => '<span class="badge-statut traite">Traité</span>'
    ];
    return $badges[$statut] ?? '<span class="badge-statut">' . $statut . '</span>';
}
function getBadgePriorite(string $priorite): string {
    $badges = [
        'basse' => '<span class="badge-prio basse">Basse</span>',
        'normale' => '<span class="badge-prio normale">Normale</span>',
        'haute' => '<span class="badge-prio haute">Haute</span>',
        'urgente' => '<span class="badge-prio urgente">Urgente</span>'
    ];
    return $badges[$priorite] ?? '<span class="badge-prio">' . $priorite . '</span>';
}

// =====================================================
// TRAITEMENT : ENVOI DU RAPPORT
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'envoyer_rapport') {
    $titre = trim($_POST['titre'] ?? '');
    $contenu = trim($_POST['contenu'] ?? '');
    $type_rapport = $_POST['type_rapport'] ?? 'financier';
    $priorite = $_POST['priorite'] ?? 'normale';

    $errors = [];
    if (empty($titre)) $errors[] = "Le titre est obligatoire.";
    if (empty($contenu)) $errors[] = "Le contenu est obligatoire.";

    if (empty($errors)) {
        try {
            // Récupérer l'ID du DAF
            $stmt = $pdo->prepare("SELECT u.id_utilisateur FROM utilisateurs u INNER JOIN roles r ON u.id_role = r.id_role WHERE r.nom_role = 'DAF' LIMIT 1");
            $stmt->execute();
            $daf = $stmt->fetch(PDO::FETCH_ASSOC);
            $id_daf = $daf ? $daf['id_utilisateur'] : null;

            // Détecter les colonnes existantes
            $cols_dispo = $pdo->query("SHOW COLUMNS FROM rapports_daf")->fetchAll(PDO::FETCH_COLUMN);

            $colonnes = [];
            $valeurs = [];

            // ✅ On ajoute une colonne UNIQUEMENT si sa valeur n'est pas NULL
            if (in_array('id_utilisateur', $cols_dispo) && $id_utilisateur_rapport !== null) {
                $colonnes[] = 'id_utilisateur';
                $valeurs[] = $id_utilisateur_rapport;
            }
            if (in_array('id_expediteur_admin', $cols_dispo) && $id_expediteur_admin !== null) {
                $colonnes[] = 'id_expediteur_admin';
                $valeurs[] = $id_expediteur_admin;
            }
            if (in_array('id_daf', $cols_dispo)) {
                $colonnes[] = 'id_daf';
                $valeurs[] = $id_daf; // peut être null (OK si colonne nullable)
            }
            if (in_array('titre', $cols_dispo)) {
                $colonnes[] = 'titre';
                $valeurs[] = $titre;
            }
            if (in_array('contenu', $cols_dispo)) {
                $colonnes[] = 'contenu';
                $valeurs[] = $contenu;
            }
            if (in_array('type_rapport', $cols_dispo)) {
                $colonnes[] = 'type_rapport';
                $valeurs[] = $type_rapport;
            }
            if (in_array('priorite', $cols_dispo)) {
                $colonnes[] = 'priorite';
                $valeurs[] = $priorite;
            }
            if (in_array('statut', $cols_dispo)) {
                $colonnes[] = 'statut';
                $valeurs[] = 'envoye';
            }

            if (empty($colonnes)) {
                throw new Exception("Aucune colonne valide détectée dans la table rapports_daf.");
            }

            $placeholders = implode(',', array_fill(0, count($valeurs), '?'));
            $cols_sql = '`' . implode('`,`', $colonnes) . '`';

            $sql = "INSERT INTO rapports_daf ($cols_sql) VALUES ($placeholders)";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($valeurs);

            $id_rapport = $pdo->lastInsertId();
            $success = "Rapport envoyé au DAF avec succès. ID: #" . $id_rapport;
        } catch (PDOException $e) {
            $error = "Erreur lors de l'envoi : " . $e->getMessage();
        } catch (Exception $e) {
            $error = "Erreur : " . $e->getMessage();
        }
    } else {
        $error = implode("<br>", $errors);
    }
}

// =====================================================
// MES RAPPORTS
// =====================================================
$mes_rapports = [];
try {
    $conditions = [];
    $params = [];

    if ($id_expediteur_admin !== null) {
        $conditions[] = "(r.id_expediteur_admin IS NOT NULL AND r.id_expediteur_admin = ?)";
        $params[] = $id_expediteur_admin;
    }
    if ($id_utilisateur_rapport !== null) {
        $conditions[] = "(r.id_utilisateur IS NOT NULL AND r.id_utilisateur = ?)";
        $params[] = $id_utilisateur_rapport;
    }

    $where_sql = !empty($conditions) ? 'WHERE ' . implode(' OR ', $conditions) : 'WHERE 1=0';

    $stmt = $pdo->prepare("
        SELECT r.*, 
               CONCAT(u.nom, ' ', u.prenom) as envoye_par,
               CONCAT(p.nom, ' ', p.prenom) as expediteur_admin,
               CONCAT(d.nom, ' ', d.prenom) as daf_nom
        FROM rapports_daf r
        LEFT JOIN utilisateurs u ON u.id_utilisateur = r.id_utilisateur
        LEFT JOIN personnel_administratif p ON p.id_personnel = r.id_expediteur_admin
        LEFT JOIN utilisateurs d ON d.id_utilisateur = r.id_daf
        $where_sql
        ORDER BY r.date_creation DESC
        LIMIT 50
    ");
    $stmt->execute($params);
    $mes_rapports = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log("Erreur récupération rapports: " . $e->getMessage());
    $mes_rapports = [];
}

// =====================================================
// STATISTIQUES
// =====================================================
$stats = ['total' => 0, 'en_attente' => 0, 'lus' => 0, 'traites' => 0, 'urgents' => 0];
try {
    $conditions = [];
    $params = [];

    if ($id_expediteur_admin !== null) {
        $conditions[] = "(id_expediteur_admin IS NOT NULL AND id_expediteur_admin = ?)";
        $params[] = $id_expediteur_admin;
    }
    if ($id_utilisateur_rapport !== null) {
        $conditions[] = "(id_utilisateur IS NOT NULL AND id_utilisateur = ?)";
        $params[] = $id_utilisateur_rapport;
    }

    $where_sql = !empty($conditions) ? 'WHERE ' . implode(' OR ', $conditions) : 'WHERE 1=0';

    $stmt = $pdo->prepare("
        SELECT 
            COUNT(*) as total,
            COUNT(CASE WHEN statut = 'envoye' THEN 1 END) as en_attente,
            COUNT(CASE WHEN statut = 'lu' THEN 1 END) as lus,
            COUNT(CASE WHEN statut = 'traite' THEN 1 END) as traites,
            COUNT(CASE WHEN priorite = 'urgente' THEN 1 END) as urgents
        FROM rapports_daf
        $where_sql
    ");
    $stmt->execute($params);
    $stats = $stmt->fetch(PDO::FETCH_ASSOC) ?: $stats;
} catch (PDOException $e) {
    error_log("Erreur statistiques rapports: " . $e->getMessage());
}

// =====================================================
// NOM DU DAF
// =====================================================
$nom_daf = 'Non assigné';
try {
    $stmt = $pdo->prepare("SELECT CONCAT(nom, ' ', prenom) as nom_complet FROM utilisateurs u INNER JOIN roles r ON u.id_role = r.id_role WHERE r.nom_role = 'DAF' LIMIT 1");
    $stmt->execute();
    $daf_info = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($daf_info) $nom_daf = $daf_info['nom_complet'];
} catch (PDOException $e) { $nom_daf = 'Non assigné'; }

$nom_expediteur = trim(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? 'Inconnu'));
if ($nom_expediteur === '') $nom_expediteur = 'Inconnu';
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Rapports DAF - CSHA</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        .fw-black { font-weight: 900 !important; }
        .min-w-0  { min-width: 0 !important; }
        @media (min-width: 992px) { main { margin-left: 260px !important; } }
        body { font-family: 'Inter', sans-serif; background: #F1F5F9; color: #1e293b; }

        .badge-statut { display:inline-block; padding:4px 12px; border-radius:50rem; font-size:0.68rem; font-weight:700; text-transform:uppercase; }
        .badge-statut.envoye { background:#FEF3C7; color:#92400E; }
        .badge-statut.lu     { background:#DBEAFE; color:#1E40AF; }
        .badge-statut.traite { background:#DCFCE7; color:#166534; }

        .badge-prio { display:inline-block; padding:4px 12px; border-radius:50rem; font-size:0.68rem; font-weight:700; }
        .badge-prio.basse    { background:#F1F5F9; color:#475569; }
        .badge-prio.normale  { background:#DBEAFE; color:#1E40AF; }
        .badge-prio.haute    { background:#FEF3C7; color:#92400E; }
        .badge-prio.urgente  { background:#FEE2E2; color:#991B1B; }

        .comment-box { background: #F0FDF4; padding: 14px 18px; border-left: 4px solid #22C55E; border-radius: 8px; margin: 6px 0; }
    </style>
</head>
<body>

<div class="d-flex" style="min-height: 100vh;">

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
                <a href="gestionnaire_rapports.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-file-alt" style="width: 20px; text-align: center;"></i> Rapports DAF</a>
                <a href="admin_liste_eleves.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-users" style="width: 20px; text-align: center;"></i> Élèves</a>
                <a href="admin_inscriptions.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-clipboard-list" style="width: 20px; text-align: center;"></i> Inscriptions</a>
                <a href="gestionnaire_paiements.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-money-bill-wave" style="width: 20px; text-align: center;"></i> Paiements</a>

                <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mt-4 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
            </div>
        </div>
    </div>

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
                        <?= htmlspecialchars($nom_expediteur) ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase" style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        <?= htmlspecialchars($role_nom ?? 'Gestionnaire') ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <a href="<?= htmlspecialchars($dashboard_url) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-tachometer-alt" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
            <a href="gestionnaire_rapports.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-file-alt" style="width: 20px; text-align: center;"></i> Rapports DAF</a>
            <a href="admin_liste_eleves.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-users" style="width: 20px; text-align: center;"></i> Élèves</a>
            <a href="admin_inscriptions.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-clipboard-list" style="width: 20px; text-align: center;"></i> Inscriptions</a>
            <a href="gestionnaire_paiements.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-money-bill-wave" style="width: 20px; text-align: center;"></i> Paiements</a>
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
                            <i class="fas fa-file-alt me-2" style="color: #D4AF37;"></i>
                            Rapports au DAF
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-info-circle me-1" style="color: #D4AF37;"></i>
                            Communication avec la Direction Financière
                        </p>
                    </div>
                </div>
                <div class="d-flex gap-2">
                    <a href="<?= htmlspecialchars($dashboard_url) ?>" class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: 1px solid rgba(10, 37, 64, 0.15); padding: 8px 18px;">
                        <i class="fas fa-arrow-left me-1"></i> Retour
                    </a>
                    <a href="logout.php" class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(220, 38, 38, 0.08); color: #DC2626; border: 1px solid rgba(220, 38, 38, 0.15); padding: 8px 18px;">
                        <i class="fas fa-sign-out-alt me-1"></i> Déconnexion
                    </a>
                </div>
            </div>

            <?php if (isset($success)): ?>
                <div class="alert alert-success alert-dismissible fade show rounded-4 border-0 shadow-sm" role="alert">
                    <i class="fas fa-check-circle me-1"></i> <?= $success ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>
            <?php if (isset($error)): ?>
                <div class="alert alert-danger alert-dismissible fade show rounded-4 border-0 shadow-sm" role="alert">
                    <i class="fas fa-exclamation-circle me-1"></i> <?= $error ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <!-- INFO DESTINATAIRE -->
            <div class="alert rounded-4 border-0 shadow-sm mb-4" style="background: #DBEAFE; border-left: 4px solid #2563EB !important;">
                <div class="d-flex flex-wrap align-items-center gap-3 small" style="color: #1E40AF;">
                    <span><i class="fas fa-info-circle me-1"></i><strong>Destinataire :</strong> <?= htmlspecialchars($nom_daf) ?> (DAF)</span>
                    <span class="text-secondary">|</span>
                    <span><strong>Expéditeur :</strong> <?= htmlspecialchars($nom_expediteur) ?></span>
                </div>
            </div>

            <!-- STATISTIQUES -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #2563EB !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(37, 99, 235, 0.12); color: #2563EB; font-size: 1.3rem;">
                                <i class="fas fa-paper-plane"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.5rem; color: #2563EB;"><?= $stats['total'] ?? 0 ?></div>
                        <div class="small text-secondary fw-semibold">Total envoyés</div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #F59E0B !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(245, 158, 11, 0.12); color: #D97706; font-size: 1.3rem;">
                                <i class="fas fa-clock"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.5rem; color: #D97706;"><?= $stats['en_attente'] ?? 0 ?></div>
                        <div class="small text-secondary fw-semibold">En attente</div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #3B82F6 !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(59, 130, 246, 0.12); color: #2563EB; font-size: 1.3rem;">
                                <i class="fas fa-eye"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.5rem; color: #2563EB;"><?= $stats['lus'] ?? 0 ?></div>
                        <div class="small text-secondary fw-semibold">Lus par DAF</div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #10B981 !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.3rem;">
                                <i class="fas fa-check"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.5rem; color: #059669;"><?= $stats['traites'] ?? 0 ?></div>
                        <div class="small text-secondary fw-semibold">Traités</div>
                    </div>
                </div>
            </div>

            <!-- FORMULAIRE NOUVEAU RAPPORT -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                        <i class="fas fa-plus-circle me-2" style="color: #D4AF37;"></i>
                        Nouveau rapport
                    </h6>
                    <form method="POST" action="gestionnaire_rapports.php">
                        <input type="hidden" name="action" value="envoyer_rapport">

                        <div class="mb-3">
                            <label class="form-label fw-semibold small"><i class="fas fa-heading me-1" style="color: #D4AF37;"></i> Titre du rapport <span class="text-danger">*</span></label>
                            <input type="text" name="titre" class="form-control rounded-3" placeholder="Ex: Situation financière mensuelle" required>
                        </div>

                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label fw-semibold small"><i class="fas fa-tag me-1" style="color: #D4AF37;"></i> Type de rapport</label>
                                <select name="type_rapport" class="form-select rounded-3">
                                    <option value="financier">Financier</option>
                                    <option value="operationnel">Opérationnel</option>
                                    <option value="recouvrement">Recouvrement</option>
                                    <option value="alerte">Alerte</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold small"><i class="fas fa-exclamation-triangle me-1" style="color: #D4AF37;"></i> Priorité</label>
                                <select name="priorite" class="form-select rounded-3">
                                    <option value="basse">Basse</option>
                                    <option value="normale" selected>Normale</option>
                                    <option value="haute">Haute</option>
                                    <option value="urgente">Urgente</option>
                                </select>
                            </div>
                        </div>

                        <div class="mt-3">
                            <label class="form-label fw-semibold small"><i class="fas fa-align-left me-1" style="color: #D4AF37;"></i> Contenu du rapport <span class="text-danger">*</span></label>
                            <textarea name="contenu" class="form-control rounded-3" rows="6" placeholder="Décrivez en détail la situation ou les informations à communiquer au DAF..." required></textarea>
                        </div>

                        <div class="mt-3">
                            <button type="submit" class="btn rounded-pill fw-semibold px-4"
                                    style="background: linear-gradient(135deg, #10B981 0%, #059669 100%); color: white; border: none;">
                                <i class="fas fa-paper-plane me-1"></i> Envoyer au DAF
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- LISTE DES RAPPORTS -->
            <div class="card border-0 rounded-4 shadow-sm">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-history me-2" style="color: #D4AF37;"></i>
                            Mes rapports envoyés
                        </h6>
                        <span class="badge rounded-pill" style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.7rem; padding: 5px 12px;">
                            <?= count($mes_rapports) ?> rapport(s)
                        </span>
                    </div>

                    <?php if (empty($mes_rapports)): ?>
                        <div class="text-center py-5 text-secondary">
                            <i class="fas fa-file-alt" style="font-size: 2.5rem; color: #CBD5E1;"></i>
                            <h6 class="mt-3 fw-bold" style="color: #0A2540;">Aucun rapport envoyé</h6>
                            <p class="small mb-0">Utilisez le formulaire ci-dessus pour envoyer votre premier rapport au DAF.</p>
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">#</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Titre</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Type</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Priorité</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Statut</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Date d'envoi</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Réponse</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($mes_rapports as $rapport): ?>
                                        <tr>
                                            <td><strong style="color: #0A2540;">#<?= $rapport['id_rapport'] ?></strong></td>
                                            <td><strong style="color: #0A2540;"><?= htmlspecialchars($rapport['titre']) ?></strong></td>
                                            <td class="text-secondary small"><?= htmlspecialchars($rapport['type_rapport']) ?></td>
                                            <td><?= getBadgePriorite($rapport['priorite']) ?></td>
                                            <td><?= getBadgeStatut($rapport['statut']) ?></td>
                                            <td class="text-secondary small"><?= formatDate($rapport['date_creation']) ?></td>
                                            <td>
                                                <?php if (!empty($rapport['commentaire_daf'])): ?>
                                                    <span class="badge-statut traite">Répondu</span>
                                                <?php else: ?>
                                                    <span class="badge-statut" style="background:#F1F5F9;color:#475569;">En attente</span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                        <?php if (!empty($rapport['commentaire_daf'])): ?>
                                            <tr>
                                                <td colspan="7" style="padding: 0; border: none;">
                                                    <div class="comment-box">
                                                        <strong style="color: #059669;"><i class="fas fa-comment me-1"></i> Réponse du DAF :</strong>
                                                        <span class="text-secondary"><?= htmlspecialchars($rapport['commentaire_daf']) ?></span>
                                                        <?php if (!empty($rapport['date_traitement'])): ?>
                                                            <br><small class="text-secondary"><i class="fas fa-clock me-1"></i> Traité le <?= formatDate($rapport['date_traitement']) ?></small>
                                                        <?php endif; ?>
                                                    </div>
                                                </td>
                                            </tr>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="text-center text-secondary py-4 mt-4 border-top">
                <small>&copy; <?= date('Y') ?> Centre Scolaire Henri Asnath — Tous droits réservés</small>
            </div>
        </div>
    </main>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>