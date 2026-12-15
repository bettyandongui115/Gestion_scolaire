<?php
// liste_enseignants.php - Liste des enseignants par type d'établissement et classe
session_start();

// Vérifier si l'utilisateur est connecté
if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// ===== DÉTERMINER LE TYPE D'UTILISATEUR =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';
$user_id = $_SESSION['user_id'];

$acces_autorise = false;
$est_directeur = false;
$est_responsable = false;
$type_etablissement_responsable = null;
$type_etablissement_responsable_id = null;

$roles_autorises = ['DIRECTEUR_ETUDES', 'PROMOTEUR', 'DG', 'DGA', 'RESPONSABLE_PEDAGOGIQUE', 'DAF'];

// Vérifier les autorisations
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
        if(in_array($role_nom, ['DIRECTEUR_ETUDES', 'PROMOTEUR', 'DG', 'DGA', 'DAF'])) {
            $est_directeur = true;
        }
    }
} elseif($type_utilisateur == 'personnel') {
    $stmt = $pdo->prepare("
        SELECT p.*, r.nom_role
        FROM personnel_administratif p
        LEFT JOIN roles r ON p.id_role = r.id_role
        WHERE p.id_personnel = ? AND p.actif = 1
    ");
    $stmt->execute([$user_id]);
    $personnel = $stmt->fetch();
    
    if($personnel && in_array($personnel['nom_role'], $roles_autorises)) {
        $acces_autorise = true;
        $role_nom = $personnel['nom_role'];
        $_SESSION['nom'] = $personnel['nom'];
        $_SESSION['prenom'] = $personnel['prenom'];
        $_SESSION['role_nom'] = $personnel['nom_role'];
        
        if($role_nom == 'RESPONSABLE_PEDAGOGIQUE') {
            $est_responsable = true;
            $type_etablissement_responsable = $personnel['cycle'] ?? '';
            
            // Récupérer l'ID du type d'établissement du responsable
            if(!empty($type_etablissement_responsable)) {
                $stmt2 = $pdo->prepare("SELECT id_niveau FROM niveaux WHERE LOWER(libelle) LIKE ?");
                $stmt2->execute(['%' . strtolower($type_etablissement_responsable) . '%']);
                $type = $stmt2->fetch();
                if($type) {
                    $type_etablissement_responsable_id = $type['id_niveau'];
                }
            }
        } else {
            $est_directeur = true;
        }
    }
}

if(!$acces_autorise) {
    header('Location: acces_refuse.php');
    exit;
}

// ===== DÉTERMINER LE TABLEAU DE BORD SELON LE RÔLE =====
$dashboard_url = 'index.php';
switch($role_nom) {
    case 'DIRECTEUR_ETUDES':
        $dashboard_url = 'admin_directeur_etudes.php';
        break;
    case 'RESPONSABLE_PEDAGOGIQUE':
        $dashboard_url = 'admin_responsable_dashboard.php';
        break;
    case 'DAF':
        $dashboard_url = 'admin_daf.php';
        break;
    case 'DG':
    case 'DGA':
    case 'PROMOTEUR':
        $dashboard_url = 'admin.php';
        break;
}

// ===== RÉCUPÉRER LES TYPES D'ÉTABLISSEMENT =====
$types_disponibles = [];
$stmt = $pdo->query("SELECT * FROM niveaux ORDER BY libelle");
while($row = $stmt->fetch()) {
    $types_disponibles[] = $row['libelle'];
}

// ===== RÉCUPÉRER L'ANNÉE SCOLAIRE ACTIVE =====
$stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1");
$annee_active = $stmt->fetch();
$id_annee_active = $annee_active['id_annee'] ?? 0;

// ===== RÉCUPÉRER LES PARAMÈTRES =====
$type_filter = $_GET['type'] ?? '';
$id_classe_filter = (int)($_GET['id_classe'] ?? 0);
$recherche = $_GET['recherche'] ?? '';

// ===== RÉCUPÉRER L'ID DU TYPE FILTRÉ =====
$type_filter_id = null;
if(!empty($type_filter)) {
    $stmt = $pdo->prepare("SELECT id_niveau FROM niveaux WHERE libelle = ?");
    $stmt->execute([$type_filter]);
    $type = $stmt->fetch();
    if($type) {
        $type_filter_id = $type['id_niveau'];
    }
}

// ===== CONSTRUCTION DES CONDITIONS =====
$type_condition_classe = "";

if($est_responsable && $type_etablissement_responsable_id !== null) {
    $type_condition_classe = " AND nv.id_niveau = " . $type_etablissement_responsable_id;
} elseif($type_filter_id !== null) {
    $type_condition_classe = " AND nv.id_niveau = " . $type_filter_id;
}

// ===== RÉCUPÉRER LES CLASSES =====
$query_classes = "
    SELECT c.id_classe, c.libelle, c.serie, nv.libelle as type_libelle
    FROM classes c
    JOIN niveaux nv ON c.id_niveau = nv.id_niveau
    WHERE 1=1 $type_condition_classe
    ORDER BY nv.libelle, c.libelle
";
$stmt = $pdo->query($query_classes);
$classes = $stmt->fetchAll();

// ===== RÉCUPÉRER LES ENSEIGNANTS =====
$query = "
    SELECT 
        e.id_enseignant,
        e.nom,
        e.prenom,
        e.matricule,
        e.specialite,
        e.telephone,
        e.email,
        e.actif,
        e.situation,
        e.statut_emploi,
        GROUP_CONCAT(DISTINCT c.libelle ORDER BY c.libelle SEPARATOR ', ') as classes,
        GROUP_CONCAT(DISTINCT c.serie ORDER BY c.serie SEPARATOR ', ') as series,
        GROUP_CONCAT(DISTINCT nv.libelle ORDER BY nv.libelle SEPARATOR ', ') as types_etablissement
    FROM enseignants e
    LEFT JOIN matieres_classes mc ON e.id_enseignant = mc.id_enseignant
    LEFT JOIN classes c ON mc.id_classe = c.id_classe
    LEFT JOIN niveaux nv ON c.id_niveau = nv.id_niveau
    WHERE 1=1
";

if($est_responsable && $type_etablissement_responsable_id !== null) {
    $query .= " AND (nv.id_niveau = " . $type_etablissement_responsable_id . " OR nv.id_niveau IS NULL)";
} elseif($type_filter_id !== null) {
    $query .= " AND (nv.id_niveau = " . $type_filter_id . " OR nv.id_niveau IS NULL)";
}

$params = [];

if($id_classe_filter > 0) {
    $query .= " AND c.id_classe = ?";
    $params[] = $id_classe_filter;
}

if(!empty($recherche)) {
    $query .= " AND (e.nom LIKE ? OR e.prenom LIKE ? OR e.matricule LIKE ?)";
    $params[] = "%$recherche%";
    $params[] = "%$recherche%";
    $params[] = "%$recherche%";
}

$query .= " GROUP BY e.id_enseignant ORDER BY e.nom, e.prenom";

$stmt = $pdo->prepare($query);
$stmt->execute($params);
$enseignants = $stmt->fetchAll();

// ===== STATISTIQUES =====
$total_enseignants = count($enseignants);
$actifs = 0;
$inactifs = 0;
$titulaires = 0;
$stagiaires = 0;
$permanents = 0;
$prestataires = 0;

foreach($enseignants as $ens) {
    if($ens['actif']) $actifs++;
    else $inactifs++;
    
    // Logique harmonisée pour la situation (Titulaire par défaut si non renseigné ou égal à 'titulaire')
    $situation = strtolower(trim($ens['situation'] ?? ''));
    if($situation === '' || $situation === 'titulaire') {
        $titulaires++;
    } else {
        $stagiaires++;
    }
    
    if(isset($ens['statut_emploi']) && strtoupper($ens['statut_emploi']) == 'PERMANENT') {
        $permanents++;
    } else {
        $prestataires++;
    }
}

// Fonctions utilitaires
function adjustColor($hex, $percent) {
    $hex = str_replace('#', '', $hex);
    $r = hexdec(substr($hex, 0, 2));
    $g = hexdec(substr($hex, 2, 2));
    $b = hexdec(substr($hex, 4, 2));
    
    $r = (int)($r + (255 - $r) * $percent);
    $g = (int)($g + (255 - $g) * $percent);
    $b = (int)($b + (255 - $b) * $percent);
    
    return '#' . str_pad(dechex($r), 2, '0', STR_PAD_LEFT) . 
                   str_pad(dechex($g), 2, '0', STR_PAD_LEFT) . 
                   str_pad(dechex($b), 2, '0', STR_PAD_LEFT);
}

function hexToRgb($hex) {
    $hex = str_replace('#', '', $hex);
    $r = hexdec(substr($hex, 0, 2));
    $g = hexdec(substr($hex, 2, 2));
    $b = hexdec(substr($hex, 4, 2));
    return "$r, $g, $b";
}

// Déterminer la couleur du type d'établissement
$type_couleur = '#4A6CF7';
$type_icone = 'fa-chalkboard-teacher';
if($est_responsable && !empty($type_etablissement_responsable)) {
    $libelle = strtolower($type_etablissement_responsable);
    if(strpos($libelle, 'crèche') !== false || strpos($libelle, 'creche') !== false) {
        $type_couleur = '#9C27B0';
        $type_icone = 'fa-baby';
    } elseif(strpos($libelle, 'préscolaire') !== false || strpos($libelle, 'prescolaire') !== false) {
        $type_couleur = '#FF6B6B';
        $type_icone = 'fa-child';
    } elseif(strpos($libelle, 'collège') !== false || strpos($libelle, 'college') !== false) {
        $type_couleur = '#2196F3';
        $type_icone = 'fa-university';
    } elseif(strpos($libelle, 'lycée') !== false) {
        $type_couleur = '#FF9800';
        $type_icone = 'fa-school';
    } else {
        $type_couleur = '#4CAF50';
        $type_icone = 'fa-book-reader';
    }
}
// ===== RÉCUPÉRATION DES INFOS UTILISATEUR POUR LA SIDEBAR =====
if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ? LIMIT 1");
} else {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ? LIMIT 1");
}
$stmt->execute([$user_id]);
$user_info = $stmt->fetch(PDO::FETCH_ASSOC) ?: [
    'prenom' => $_SESSION['prenom'] ?? 'Utilisateur',
    'nom'    => $_SESSION['nom'] ?? '',
];

// Messages non lus pour le badge
$non_lus = 0;
try {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE id_destinataire = ? AND lu = 0");
    $stmt->execute([$user_id]);
    $non_lus = (int)$stmt->fetchColumn();
} catch (PDOException $e) {}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Liste des enseignants - Centre Scolaire Henri Asnath</title>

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

                <a href="<?= htmlspecialchars($dashboard_url) ?>"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
                </a>

                <a href="liste_eleves.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-users" style="width: 20px; text-align: center;"></i> Élèves
                </a>

                <a href="liste_enseignants.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                    <i class="fas fa-chalkboard-teacher" style="width: 20px; text-align: center;"></i> Enseignants
                </a>

                <?php if($role_nom == 'DIRECTEUR_ETUDES'): ?>
                    <a href="admin_directeur_etudes_notes.php"
                       class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                       style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                        <i class="fas fa-clipboard-check" style="width: 20px; text-align: center;"></i> Validation notes
                    </a>
                    <a href="generation_bulletins.php"
                       class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                       style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                        <i class="fas fa-file-alt" style="width: 20px; text-align: center;"></i> Bulletins
                    </a>
                <?php elseif($role_nom == 'RESPONSABLE_PEDAGOGIQUE'): ?>
                    <a href="alerte_decrochage.php"
                       class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                       style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                        <i class="fas fa-exclamation-triangle" style="width: 20px; text-align: center;"></i> Alertes décrochage
                    </a>
                <?php endif; ?>

                <p class="text-uppercase fw-bold mb-2 px-2 mt-4"
                   style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                    Messagerie
                </p>

                <a href="admin_messagerie.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-envelope" style="width: 20px; text-align: center;"></i>
                    <span class="flex-grow-1">Messagerie</span>
                    <?php if($non_lus > 0): ?>
                        <span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;">
                            <?= (int)$non_lus ?>
                        </span>
                    <?php endif; ?>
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
                    <?= strtoupper(substr($user_info['prenom'] ?? 'U', 0, 1) . substr($user_info['nom'] ?? 'N', 0, 1)) ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= htmlspecialchars(($user_info['prenom'] ?? '') . ' ' . ($user_info['nom'] ?? 'Utilisateur')) ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        <?= htmlspecialchars(str_replace('_', ' ', $role_nom)) ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">

            <p class="text-uppercase fw-bold mb-2 px-2 mt-2"
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                Menu principal
            </p>

            <a href="<?= htmlspecialchars($dashboard_url) ?>"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
            </a>

            <a href="liste_eleves.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-users" style="width: 20px; text-align: center;"></i> Élèves
            </a>

            <a href="liste_enseignants.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                <i class="fas fa-chalkboard-teacher" style="width: 20px; text-align: center;"></i> Enseignants
            </a>

            <?php if($role_nom == 'DIRECTEUR_ETUDES'): ?>
                
                <a href="generation_bulletins.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-file-alt" style="width: 20px; text-align: center;"></i> Bulletins
                </a>
            <?php elseif($role_nom == 'RESPONSABLE_PEDAGOGIQUE'): ?>
                <a href="alerte_decrochage.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-exclamation-triangle" style="width: 20px; text-align: center;"></i> Alertes décrochage
                </a>
            <?php endif; ?>

            <p class="text-uppercase fw-bold mb-2 px-2 mt-4"
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                Messagerie
            </p>

            <a href="admin_messagerie.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-envelope" style="width: 20px; text-align: center;"></i>
                <span class="flex-grow-1">Messagerie</span>
                <?php if($non_lus > 0): ?>
                    <span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;">
                        <?= (int)$non_lus ?>
                    </span>
                <?php endif; ?>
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
                            <i class="fas <?= htmlspecialchars($type_icone) ?> me-2" style="color: #D4AF37;"></i>
                            Liste des enseignants
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-calendar-alt me-1" style="color: #D4AF37;"></i>
                            <?php
                            $jours_fr = ['Sunday'=>'Dimanche','Monday'=>'Lundi','Tuesday'=>'Mardi','Wednesday'=>'Mercredi','Thursday'=>'Jeudi','Friday'=>'Vendredi','Saturday'=>'Samedi'];
                            $mois_fr  = ['January'=>'Janvier','February'=>'Février','March'=>'Mars','April'=>'Avril','May'=>'Mai','June'=>'Juin','July'=>'Juillet','August'=>'Août','September'=>'Septembre','October'=>'Octobre','November'=>'Novembre','December'=>'Décembre'];
                            echo $jours_fr[date('l')] . ' ' . date('d') . ' ' . $mois_fr[date('F')] . ' ' . date('Y');
                            ?>
                            <span class="badge rounded-pill ms-2 fw-semibold"
                                  style="background: rgba(10, 37, 64, 0.08); color: #0A2540;">
                                <span class="d-inline-block rounded-circle me-1" style="width:6px; height:6px; background:#10B981;"></span>
                                <?= htmlspecialchars($annee_active['libelle'] ?? 'Aucune année active') ?>
                            </span>
                        </p>
                    </div>
                </div>

                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <a href="<?= htmlspecialchars($dashboard_url) ?>"
                       class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: 1px solid rgba(10, 37, 64, 0.15); padding: 8px 18px;">
                        <i class="fas fa-home me-1"></i> Tableau de bord
                    </a>
                </div>
            </div>

            <!-- ===== BADGE TYPE ÉTABLISSEMENT ===== -->
            <div class="mb-4">
                <span class="badge rounded-pill fw-semibold d-inline-flex align-items-center gap-2"
                      style="background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 0.85rem; padding: 10px 20px;">
                    <i class="fas <?= htmlspecialchars($type_icone) ?>"></i>
                    <?php if($est_responsable && !empty($type_etablissement_responsable)): ?>
                        <?= ucfirst(strtolower(htmlspecialchars($type_etablissement_responsable))) ?>
                    <?php else: ?>
                        Tous les types d'établissement
                    <?php endif; ?>
                    <span class="text-secondary fw-normal ms-2" style="font-size: 0.8rem;">
                        <i class="fas fa-chalkboard-teacher me-1"></i><?= (int)$total_enseignants ?> enseignants
                    </span>
                </span>
            </div>

            <!-- ============================================================ -->
            <!-- ===== STATISTIQUES ===== -->
            <!-- ============================================================ -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-md-2">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="fw-black mb-1" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;">
                            <?= (int)$total_enseignants ?>
                        </div>
                        <div class="small text-secondary fw-semibold text-uppercase" style="font-size: 0.68rem; letter-spacing: 0.06em;">
                            Total
                        </div>
                    </div>
                </div>

                <div class="col-6 col-md-2">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="fw-black mb-1" style="font-size: 1.85rem; color: #059669; letter-spacing: -0.5px;">
                            <?= (int)$actifs ?>
                        </div>
                        <div class="small text-secondary fw-semibold text-uppercase" style="font-size: 0.68rem; letter-spacing: 0.06em;">
                            Actifs
                        </div>
                    </div>
                </div>

                <div class="col-6 col-md-2">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="fw-black mb-1" style="font-size: 1.85rem; color: #DC2626; letter-spacing: -0.5px;">
                            <?= (int)$inactifs ?>
                        </div>
                        <div class="small text-secondary fw-semibold text-uppercase" style="font-size: 0.68rem; letter-spacing: 0.06em;">
                            Inactifs
                        </div>
                    </div>
                </div>

                <div class="col-6 col-md-2">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="fw-black mb-1" style="font-size: 1.85rem; color: #2563EB; letter-spacing: -0.5px;">
                            <?= (int)$titulaires ?>
                        </div>
                        <div class="small text-secondary fw-semibold text-uppercase" style="font-size: 0.68rem; letter-spacing: 0.06em;">
                            Titulaires
                        </div>
                    </div>
                </div>

                <div class="col-6 col-md-2">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="fw-black mb-1" style="font-size: 1.85rem; color: #059669; letter-spacing: -0.5px;">
                            <?= (int)$permanents ?>
                        </div>
                        <div class="small text-secondary fw-semibold text-uppercase" style="font-size: 0.68rem; letter-spacing: 0.06em;">
                            Permanents
                        </div>
                    </div>
                </div>

                <div class="col-6 col-md-2">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="fw-black mb-1" style="font-size: 1.85rem; color: #9D174D; letter-spacing: -0.5px;">
                            <?= (int)$prestataires ?>
                        </div>
                        <div class="small text-secondary fw-semibold text-uppercase" style="font-size: 0.68rem; letter-spacing: 0.06em;">
                            Prestataires
                        </div>
                    </div>
                </div>
            </div>

            <!-- ============================================================ -->
            <!-- ===== FILTRES ===== -->
            <!-- ============================================================ -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <form method="GET" class="row g-3 align-items-end">

                        <?php if(!$est_responsable): ?>
                            <div class="col-md-3">
                                <label class="form-label fw-semibold small text-uppercase"
                                       style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                    <i class="fas fa-layer-group me-1" style="color: #D4AF37;"></i>Type d'établissement
                                </label>
                                <select name="type" onchange="this.form.submit()"
                                        class="form-select rounded-3"
                                        style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                                    <option value="">Tous les types</option>
                                    <?php foreach($types_disponibles as $type): ?>
                                        <option value="<?= htmlspecialchars($type) ?>" <?= $type_filter == $type ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($type) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        <?php endif; ?>

                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                <i class="fas fa-school me-1" style="color: #D4AF37;"></i>Classe
                            </label>
                            <select name="id_classe" onchange="this.form.submit()"
                                    class="form-select rounded-3"
                                    style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                                <option value="0">Toutes les classes</option>
                                <?php foreach($classes as $classe): ?>
                                    <option value="<?= (int)$classe['id_classe'] ?>" <?= $id_classe_filter == $classe['id_classe'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($classe['libelle']) ?>
                                        <?php if(!empty($classe['serie'])): ?>
                                            — <?= htmlspecialchars($classe['serie']) ?>
                                        <?php endif; ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                <i class="fas fa-search me-1" style="color: #D4AF37;"></i>Recherche
                            </label>
                            <input type="text" name="recherche" placeholder="Nom, prénom ou matricule..."
                                   value="<?= htmlspecialchars($recherche) ?>"
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                        </div>

                        <div class="col-md-2 d-flex gap-2">
                            <button type="submit" class="btn rounded-3 fw-semibold flex-grow-1 text-white"
                                    style="background: #0A2540; border: none; padding: 10px 16px;">
                                <i class="fas fa-search me-1" style="color: #D4AF37;"></i> Filtrer
                            </button>
                            <?php if(!empty($recherche) || $id_classe_filter > 0 || !empty($type_filter)): ?>
                                <a href="liste_enseignants.php"
                                   class="btn rounded-3 fw-semibold"
                                   style="background: #F1F5F9; color: #64748B; border: none; padding: 10px 16px;"
                                   title="Réinitialiser">
                                    <i class="fas fa-times"></i>
                                </a>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>
            </div>

            <!-- ============================================================ -->
            <!-- ===== LISTE DES ENSEIGNANTS ===== -->
            <!-- ============================================================ -->
            <div class="card border-0 rounded-4 shadow-sm">
                <div class="card-body p-4">

                    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-list me-2" style="color: #D4AF37;"></i>
                            Liste des enseignants
                            <span class="text-secondary fw-normal ms-1" style="font-size: 0.85rem;">
                                (<?= (int)$total_enseignants ?>)
                            </span>
                        </h6>
                    </div>

                    <?php if(count($enseignants) > 0): ?>
                        <div class="table-responsive">
                            <table class="table align-middle mb-0">
                                <thead>
                                    <tr class="border-bottom">
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">#</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Matricule</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Nom & Prénom</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Spécialité</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Classes</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Séries</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Types</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Situation</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Emploi</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Statut</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php $i = 1; foreach($enseignants as $ens):
                                        $sit = strtolower(trim($ens['situation'] ?? ''));
                                        $est_titulaire = ($sit === '' || $sit === 'titulaire');
                                    ?>
                                        <tr class="border-bottom">
                                            <td class="small text-secondary"><?= $i++ ?></td>
                                            <td>
                                                <code class="px-2 py-1 rounded-2"
                                                      style="background: #F1F5F9; color: #0A2540; font-size: 0.8rem;">
                                                    <?= htmlspecialchars($ens['matricule']) ?>
                                                </code>
                                            </td>
                                            <td>
                                                <strong style="color: #0A2540; font-size: 0.9rem;">
                                                    <?= htmlspecialchars($ens['prenom'] . ' ' . $ens['nom']) ?>
                                                </strong>
                                                <div class="small text-secondary mt-1">
                                                    <?php if(!empty($ens['telephone'])): ?>
                                                        <div><i class="fas fa-phone me-1"></i><?= htmlspecialchars($ens['telephone']) ?></div>
                                                    <?php endif; ?>
                                                    <?php if(!empty($ens['email'])): ?>
                                                        <div class="text-truncate" style="max-width: 200px;">
                                                            <i class="fas fa-envelope me-1"></i><?= htmlspecialchars($ens['email']) ?>
                                                        </div>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                            <td class="small text-secondary">
                                                <?= htmlspecialchars($ens['specialite'] ?? '—') ?>
                                            </td>
                                            <td class="small text-secondary">
                                                <?= !empty($ens['classes']) ? htmlspecialchars($ens['classes']) : '—' ?>
                                            </td>
                                            <td>
                                                <?php if(!empty($ens['series'])):
                                                    $series = explode(', ', $ens['series']);
                                                    foreach($series as $serie):
                                                ?>
                                                    <span class="badge rounded-pill fw-semibold me-1"
                                                          style="background: #EDE9FE; color: #5B21B6; font-size: 0.65rem; padding: 4px 10px;">
                                                        <?= htmlspecialchars($serie) ?>
                                                    </span>
                                                <?php endforeach; else: ?>
                                                    <span class="text-secondary small">—</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="small text-secondary">
                                                <?= !empty($ens['types_etablissement']) ? htmlspecialchars($ens['types_etablissement']) : '—' ?>
                                            </td>
                                            <td>
                                                <span class="badge rounded-pill fw-semibold"
                                                      style="background: <?= $est_titulaire ? '#DBEAFE' : '#FEF3C7' ?>;
                                                             color: <?= $est_titulaire ? '#1E40AF' : '#92400E' ?>;
                                                             font-size: 0.68rem; padding: 4px 12px;">
                                                    <?= $est_titulaire ? 'Titulaire' : 'Stagiaire' ?>
                                                </span>
                                            </td>
                                            <td>
                                                <?php $is_perm = isset($ens['statut_emploi']) && strtoupper($ens['statut_emploi']) == 'PERMANENT'; ?>
                                                <span class="badge rounded-pill fw-semibold"
                                                      style="background: <?= $is_perm ? '#DCFCE7' : '#FCE7F3' ?>;
                                                             color: <?= $is_perm ? '#065F46' : '#9D174D' ?>;
                                                             font-size: 0.68rem; padding: 4px 12px;">
                                                    <?= ucfirst(strtolower($ens['statut_emploi'] ?? 'PERMANENT')) ?>
                                                </span>
                                            </td>
                                            <td>
                                                <span class="badge rounded-pill fw-semibold"
                                                      style="background: <?= $ens['actif'] ? '#DCFCE7' : '#FEE2E2' ?>;
                                                             color: <?= $ens['actif'] ? '#166534' : '#991B1B' ?>;
                                                             font-size: 0.68rem; padding: 4px 12px;">
                                                    <?= $ens['actif'] ? 'Actif' : 'Inactif' ?>
                                                </span>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <div class="text-center py-5" style="color: #94A3B8;">
                            <i class="fas fa-chalkboard-teacher d-block mb-3" style="font-size: 3rem; color: #CBD5E1;"></i>
                            <h5 class="fw-bold" style="color: #0A2540;">Aucun enseignant trouvé</h5>
                            <p class="small mb-0">Aucun enseignant ne correspond à vos critères de recherche.</p>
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

<!-- ===== BOOTSTRAP JS ===== -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>