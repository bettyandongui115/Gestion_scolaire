<?php
// responsable_presences.php - Consultation des rapports de présence pour le responsable pédagogique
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
$roles_autorises = ['RESPONSABLE_PEDAGOGIQUE', 'DIRECTEUR_ETUDES', 'PROMOTEUR', 'DG', 'DGA'];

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
        $_SESSION['email'] = $personnel['email'];
        $_SESSION['role_nom'] = $personnel['nom_role'];
        $_SESSION['cycle'] = $personnel['cycle'];
    }
}

if(!$acces_autorise) {
    header('Location: acces_refuse.php');
    exit;
}

// ===== DÉTERMINER LE CYCLE DU RESPONSABLE =====
$cycle_responsable = null;
$cycle_libelle = '';
$cycle_couleur = '';
$cycle_icone = '';

$cycle_personnel = $personnel['cycle'] ?? $_SESSION['cycle'] ?? '';

if($cycle_personnel) {
    $libelle = strtolower($cycle_personnel);
    
    if(strpos($libelle, 'crèche') !== false || strpos($libelle, 'creche') !== false) {
        $cycle_responsable = 'creche';
        $cycle_libelle = 'Crèche';
        $cycle_couleur = '#9C27B0';
        $cycle_icone = 'fa-baby';
    } elseif(strpos($libelle, 'préscolaire') !== false || strpos($libelle, 'prescolaire') !== false) {
        $cycle_responsable = 'prescolaire';
        $cycle_libelle = 'Préscolaire';
        $cycle_couleur = '#FF6B6B';
        $cycle_icone = 'fa-child';
    } elseif(strpos($libelle, 'collège') !== false || strpos($libelle, 'college') !== false) {
        $cycle_responsable = 'college';
        $cycle_libelle = 'Collège';
        $cycle_couleur = '#2196F3';
        $cycle_icone = 'fa-university';
    } else {
        $cycle_responsable = 'primaire';
        $cycle_libelle = 'Primaire';
        $cycle_couleur = '#4CAF50';
        $cycle_icone = 'fa-book-reader';
    }
}

if(!$cycle_responsable) {
    $cycle_responsable = 'primaire';
    $cycle_libelle = 'Primaire';
    $cycle_couleur = '#4CAF50';
    $cycle_icone = 'fa-book-reader';
}

// ===== RÉCUPÉRER L'ANNÉE SCOLAIRE ACTIVE =====
$stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1");
$annee_active = $stmt->fetch();
$id_annee_active = $annee_active['id_annee'] ?? 0;

// ===== FILTRES =====
$id_classe_filter = isset($_GET['id_classe']) ? (int)$_GET['id_classe'] : 0;
$date_debut_filter = $_GET['date_debut'] ?? date('Y-m-d', strtotime('-30 days'));
$date_fin_filter = $_GET['date_fin'] ?? date('Y-m-d');
$enseignant_filter = isset($_GET['id_enseignant']) ? (int)$_GET['id_enseignant'] : 0;

// ===== RÉCUPÉRER LES DONNÉES =====
// Classes du cycle
$cycle_condition = "";
if($cycle_responsable == 'creche') {
    $cycle_condition = "AND (nv.libelle LIKE '%CRÈCHE%' OR nv.libelle LIKE '%CRECHE%' OR nv.libelle LIKE '%BÉBÉ%' OR nv.libelle LIKE '%BEBE%')";
} elseif($cycle_responsable == 'prescolaire') {
    $cycle_condition = "AND (nv.libelle LIKE '%PETITE%' OR nv.libelle LIKE '%MOYENNE%' OR nv.libelle LIKE '%GRANDE%' OR nv.libelle LIKE '%PRÉSCOLAIRE%' OR nv.libelle LIKE '%PRESCOLAIRE%' OR nv.libelle LIKE '%MATERNELLE%')";
} elseif($cycle_responsable == 'college') {
    $cycle_condition = "AND (nv.libelle LIKE '%6EME%' OR nv.libelle LIKE '%5EME%' OR nv.libelle LIKE '%4EME%' OR nv.libelle LIKE '%3EME%' OR nv.libelle LIKE '%COLLÈGE%' OR nv.libelle LIKE '%COLLEGE%')";
} else {
    $cycle_condition = "AND (nv.libelle LIKE '%CP%' OR nv.libelle LIKE '%CE1%' OR nv.libelle LIKE '%CE2%' OR nv.libelle LIKE '%CM1%' OR nv.libelle LIKE '%CM2%' OR nv.libelle LIKE '%PRIMAIRE%')";
}

// Récupérer toutes les classes du cycle
$stmt = $pdo->prepare("
    SELECT c.id_classe, c.libelle
    FROM classes c
    JOIN niveaux nv ON c.id_niveau = nv.id_niveau
    WHERE 1=1 $cycle_condition
    ORDER BY c.libelle
");
$stmt->execute();
$classes = $stmt->fetchAll();

// Récupérer les enseignants du cycle
$stmt = $pdo->prepare("
    SELECT DISTINCT e.id_enseignant, e.nom, e.prenom
    FROM enseignants e
    JOIN matieres_classes mc ON e.id_enseignant = mc.id_enseignant
    JOIN classes c ON mc.id_classe = c.id_classe
    JOIN niveaux nv ON c.id_niveau = nv.id_niveau
    WHERE e.actif = 1 $cycle_condition
    ORDER BY e.nom, e.prenom
");
$stmt->execute();
$enseignants = $stmt->fetchAll();

// Construction de la requête de présence avec filtres
$query = "
    SELECT p.*, 
           e.nom as eleve_nom, e.prenom as eleve_prenom, e.matricule,
           c.libelle as classe_libelle,
           m.libelle as matiere_libelle,
           ens.nom as enseignant_nom, ens.prenom as enseignant_prenom,
           u.nom as saisi_nom, u.prenom as saisi_prenom
    FROM presences_eleves p
    JOIN eleves e ON p.id_eleve = e.id_eleve
    JOIN classes c ON p.id_classe = c.id_classe
    JOIN niveaux nv ON c.id_niveau = nv.id_niveau
    LEFT JOIN matieres m ON p.id_matiere = m.id_matiere
    LEFT JOIN enseignants ens ON p.id_enseignant = ens.id_enseignant
    LEFT JOIN utilisateurs u ON p.saisi_par = u.id_utilisateur
    WHERE 1=1 $cycle_condition
";

$params = [];

if($id_classe_filter > 0) {
    $query .= " AND p.id_classe = ?";
    $params[] = $id_classe_filter;
}

if($date_debut_filter) {
    $query .= " AND p.date_jour >= ?";
    $params[] = $date_debut_filter;
}

if($date_fin_filter) {
    $query .= " AND p.date_jour <= ?";
    $params[] = $date_fin_filter;
}

if($enseignant_filter > 0) {
    $query .= " AND p.id_enseignant = ?";
    $params[] = $enseignant_filter;
}

$query .= " ORDER BY p.date_jour DESC, c.libelle, e.nom";

$stmt = $pdo->prepare($query);
$stmt->execute($params);
$presences = $stmt->fetchAll();

// ===== STATISTIQUES =====
$stats = [
    'total' => count($presences),
    'present' => 0,
    'absent' => 0,
    'retard' => 0,
    'absent_justifie' => 0,
    'classes' => 0
];

$classes_presence = [];
foreach($presences as $p) {
    if($p['statut'] == 'PRESENT') $stats['present']++;
    elseif($p['statut'] == 'ABSENT') $stats['absent']++;
    elseif($p['statut'] == 'RETARD') $stats['retard']++;
    elseif($p['statut'] == 'ABSENT_JUSTIFIE') $stats['absent_justifie']++;
    
    if(!isset($classes_presence[$p['id_classe']])) {
        $classes_presence[$p['id_classe']] = 1;
    }
}
$stats['classes'] = count($classes_presence);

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

function getStatutLabel($statut) {
    $labels = [
        'PRESENT' => 'Présent',
        'ABSENT' => 'Absent',
        'RETARD' => 'Retard',
        'ABSENT_JUSTIFIE' => 'Absent justifié'
    ];
    return $labels[$statut] ?? $statut;
}

function getStatutBadgeClass($statut) {
    $classes = [
        'PRESENT' => 'bg-success',
        'ABSENT' => 'bg-danger',
        'RETARD' => 'bg-warning',
        'ABSENT_JUSTIFIE' => 'bg-info'
    ];
    return $classes[$statut] ?? 'bg-secondary';
}

// Fonction pour générer un PDF (via HTML)
function generatePDF($html, $filename) {
    // Utilisation de la bibliothèque DomPDF ou autre
    // Pour cet exemple, on va générer un fichier HTML qui sera imprimable en PDF
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    
    // Option: utiliser un service comme html2pdf ou dompdf
    // Pour l'instant, on affiche un message indiquant la génération
    echo "Fonction de génération PDF à implémenter avec DomPDF/TCPDF";
    exit;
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
    <title>Rapports de présence - Centre Scolaire Henri Asnath</title>

    <!-- ===== BOOTSTRAP 5 ===== -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <!-- ===== FONT AWESOME ===== -->
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">

    <!-- ===== GOOGLE FONTS ===== -->
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

    <!-- ===== STYLE IMPRESSION UNIQUEMENT (indispensable) ===== -->
    <style>
        @media print {
            @page { size: auto; margin: 12mm; }

            html, body {
                background: white !important;
                margin: 0 !important;
                padding: 0 !important;
            }

            .sidebar, .offcanvas, .sidebar-overlay,
            .topbar, .filter-section, .no-print, .app-footer {
                display: none !important;
            }

            .main-content {
                margin-left: 0 !important;
                padding: 0 !important;
                min-height: 0 !important;
            }

            .card-presence {
                box-shadow: none !important;
                border: 1px solid #ddd !important;
                padding: 0 !important;
            }

            .card-presence .table th {
                background: #333 !important;
                color: white !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }

            .status-badge {
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }

            .table {
                page-break-inside: auto;
                font-size: 0.85rem;
            }

            tr {
                page-break-inside: avoid;
                page-break-after: auto;
            }
        }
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
            <div class="p-3">

                <p class="text-uppercase fw-bold mb-2 px-2 mt-2"
                   style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                    Menu principal
                </p>

                <a href="admin_responsable_dashboard.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
                </a>

                <a href="alerte_decrochage.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-triangle-exclamation" style="width: 20px; text-align: center;"></i> Alertes décrochage
                </a>

                <a href="responsable_presences.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                    <i class="fas fa-user-check" style="width: 20px; text-align: center;"></i> Rapports de présence
                </a>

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
                    <?= strtoupper(substr($user_info['prenom'] ?? 'A', 0, 1) . substr($user_info['nom'] ?? 'U', 0, 1)) ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= htmlspecialchars(($user_info['prenom'] ?? '') . ' ' . ($user_info['nom'] ?? 'Utilisateur')) ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        Resp. <?= htmlspecialchars($cycle_libelle) ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">

            <p class="text-uppercase fw-bold mb-2 px-2 mt-2"
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                Menu principal
            </p>

            <a href="admin_responsable_dashboard.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
            </a>

            <a href="alerte_decrochage.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-triangle-exclamation" style="width: 20px; text-align: center;"></i> Alertes décrochage
            </a>

            <a href="responsable_presences.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                <i class="fas fa-user-check" style="width: 20px; text-align: center;"></i> Rapports de présence
            </a>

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
    <main class="main-content flex-grow-1" style="min-width: 0;">
        <style>@media(min-width: 992px){.main-content{ margin-left: 260px !important; }}</style>

        <div class="p-3 p-lg-4">

            <!-- ===== TOP BAR ===== -->
            <div class="topbar d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
                <div class="d-flex align-items-center gap-3">
                    <button class="btn d-lg-none border-0 p-2" type="button"
                            data-bs-toggle="offcanvas" data-bs-target="#sidebarMobile"
                            style="background: white; box-shadow: 0 2px 10px rgba(0,0,0,0.08);">
                        <i class="fas fa-bars" style="color: #0A2540; font-size: 1.2rem;"></i>
                    </button>

                    <div>
                        <h4 class="fw-black mb-1" style="font-family: 'Playfair Display', serif; color: #0A2540;">
                            <i class="fas fa-user-check me-2" style="color: #D4AF37;"></i>
                            Rapports de présence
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
                    <a href="admin_responsable_dashboard.php"
                       class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: 1px solid rgba(10, 37, 64, 0.15); padding: 8px 18px;">
                        <i class="fas fa-home me-1"></i> Tableau de bord
                    </a>
                </div>
            </div>

            <!-- ===== BADGE CYCLE ===== -->
            <div class="mb-4">
                <span class="badge rounded-pill fw-semibold d-inline-flex align-items-center gap-2"
                      style="background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 0.85rem; padding: 10px 20px;">
                    <i class="fas <?= htmlspecialchars($cycle_icone) ?>"></i>
                    Cycle <?= htmlspecialchars($cycle_libelle) ?>
                    <span class="text-secondary fw-normal ms-2" style="font-size: 0.8rem;">
                        <i class="fas fa-calendar-week me-1"></i>
                        <?= date('d/m/Y', strtotime($date_debut_filter)) ?> - <?= date('d/m/Y', strtotime($date_fin_filter)) ?>
                    </span>
                </span>
            </div>

            <!-- ============================================================ -->
            <!-- ===== FILTRES ===== -->
            <!-- ============================================================ -->
            <div class="filter-section card border-0 rounded-4 shadow-sm mb-4 no-print">
                <div class="card-body p-4">
                    <form method="GET" class="row g-3 align-items-end">
                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                <i class="fas fa-school me-1" style="color: #D4AF37;"></i>Classe
                            </label>
                            <select name="id_classe" class="form-select rounded-3"
                                    style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                                <option value="0">Toutes les classes</option>
                                <?php foreach($classes as $classe): ?>
                                    <option value="<?= (int)$classe['id_classe'] ?>" <?= $id_classe_filter == $classe['id_classe'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($classe['libelle']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                <i class="fas fa-chalkboard-teacher me-1" style="color: #D4AF37;"></i>Enseignant
                            </label>
                            <select name="id_enseignant" class="form-select rounded-3"
                                    style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                                <option value="0">Tous les enseignants</option>
                                <?php foreach($enseignants as $ens): ?>
                                    <option value="<?= (int)$ens['id_enseignant'] ?>" <?= $enseignant_filter == $ens['id_enseignant'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($ens['prenom'] . ' ' . $ens['nom']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-2">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                <i class="fas fa-calendar me-1" style="color: #D4AF37;"></i>Date début
                            </label>
                            <input type="date" name="date_debut" value="<?= htmlspecialchars($date_debut_filter) ?>"
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                        </div>

                        <div class="col-md-2">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                <i class="fas fa-calendar me-1" style="color: #D4AF37;"></i>Date fin
                            </label>
                            <input type="date" name="date_fin" value="<?= htmlspecialchars($date_fin_filter) ?>"
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                        </div>

                        <div class="col-md-2 d-flex gap-2">
                            <button type="submit" class="btn rounded-3 fw-semibold flex-grow-1 text-white"
                                    style="background: #0A2540; border: none; padding: 10px 16px;">
                                <i class="fas fa-search me-1" style="color: #D4AF37;"></i> Filtrer
                            </button>
                            <?php if($id_classe_filter > 0 || $enseignant_filter > 0 || !empty($_GET['date_debut']) || !empty($_GET['date_fin'])): ?>
                                <a href="responsable_presences.php"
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
            <!-- ===== STATISTIQUES ===== -->
            <!-- ============================================================ -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-md-4 col-lg-2">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 44px; height: 44px; background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 1.2rem;">
                                <i class="fas fa-clipboard-list"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;">
                            <?= (int)$stats['total'] ?>
                        </div>
                        <div class="small text-secondary fw-semibold text-uppercase" style="font-size: 0.68rem; letter-spacing: 0.06em;">
                            Total
                        </div>
                    </div>
                </div>

                <div class="col-6 col-md-4 col-lg-2">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 44px; height: 44px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.2rem;">
                                <i class="fas fa-check-circle"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #059669; letter-spacing: -0.5px;">
                            <?= (int)$stats['present'] ?>
                        </div>
                        <div class="small text-secondary fw-semibold text-uppercase" style="font-size: 0.68rem; letter-spacing: 0.06em;">
                            Présents
                        </div>
                    </div>
                </div>

                <div class="col-6 col-md-4 col-lg-2">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 44px; height: 44px; background: rgba(220, 38, 38, 0.12); color: #DC2626; font-size: 1.2rem;">
                                <i class="fas fa-times-circle"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #DC2626; letter-spacing: -0.5px;">
                            <?= (int)$stats['absent'] ?>
                        </div>
                        <div class="small text-secondary fw-semibold text-uppercase" style="font-size: 0.68rem; letter-spacing: 0.06em;">
                            Absents
                        </div>
                    </div>
                </div>

                <div class="col-6 col-md-4 col-lg-2">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 44px; height: 44px; background: rgba(245, 158, 11, 0.12); color: #D97706; font-size: 1.2rem;">
                                <i class="fas fa-clock"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #D97706; letter-spacing: -0.5px;">
                            <?= (int)$stats['retard'] ?>
                        </div>
                        <div class="small text-secondary fw-semibold text-uppercase" style="font-size: 0.68rem; letter-spacing: 0.06em;">
                            Retards
                        </div>
                    </div>
                </div>

                <div class="col-6 col-md-4 col-lg-2">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 44px; height: 44px; background: rgba(59, 130, 246, 0.12); color: #2563EB; font-size: 1.2rem;">
                                <i class="fas fa-file-alt"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #2563EB; letter-spacing: -0.5px;">
                            <?= (int)$stats['absent_justifie'] ?>
                        </div>
                        <div class="small text-secondary fw-semibold text-uppercase" style="font-size: 0.68rem; letter-spacing: 0.06em;">
                            Justifiés
                        </div>
                    </div>
                </div>

                <div class="col-6 col-md-4 col-lg-2">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 44px; height: 44px; background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 1.2rem;">
                                <i class="fas fa-school"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #B8941F; letter-spacing: -0.5px;">
                            <?= (int)$stats['classes'] ?>
                        </div>
                        <div class="small text-secondary fw-semibold text-uppercase" style="font-size: 0.68rem; letter-spacing: 0.06em;">
                            Classes
                        </div>
                    </div>
                </div>
            </div>

            <!-- ============================================================ -->
            <!-- ===== TABLEAU DES PRÉSENCES ===== -->
            <!-- ============================================================ -->
            <div class="card-presence card border-0 rounded-4 shadow-sm">
                <div class="card-body p-4">

                    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-list me-2" style="color: #D4AF37;"></i>
                            Liste des présences
                            <span class="text-secondary fw-normal ms-1" style="font-size: 0.85rem;">
                                (<?= count($presences) ?>)
                            </span>
                        </h6>

                        <div class="d-flex gap-2 flex-wrap no-print">
                            <button type="button" onclick="exportCSV()"
                                    class="btn btn-sm rounded-pill fw-semibold"
                                    style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: 1px solid rgba(10, 37, 64, 0.15); padding: 8px 18px;">
                                <i class="fas fa-file-csv me-1" style="color: #D4AF37;"></i> Exporter CSV
                            </button>
                            <button type="button" onclick="window.print()"
                                    class="btn btn-sm rounded-pill fw-semibold text-white"
                                    style="background: #0A2540; border: none; padding: 8px 20px;">
                                <i class="fas fa-print me-1" style="color: #D4AF37;"></i> Exporter PDF
                            </button>
                        </div>
                    </div>

                    <?php if(count($presences) > 0): ?>
                        <div class="table-responsive">
                            <table class="table align-middle mb-0" id="presenceTable">
                                <thead>
                                    <tr class="border-bottom">
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">#</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Date</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Élève</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Matricule</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Classe</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Matière</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Statut</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Enseignant</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Motif</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php $i = 1; foreach($presences as $p):
                                        $statut_lower = strtolower(str_replace('_', '', $p['statut']));
                                        $couleurs_statut = [
                                            'PRESENT'         => ['bg' => '#DCFCE7', 'color' => '#166534', 'icon' => 'fa-check-circle'],
                                            'ABSENT'          => ['bg' => '#FEE2E2', 'color' => '#991B1B', 'icon' => 'fa-times-circle'],
                                            'RETARD'          => ['bg' => '#FEF3C7', 'color' => '#92400E', 'icon' => 'fa-clock'],
                                            'ABSENT_JUSTIFIE' => ['bg' => '#DBEAFE', 'color' => '#1E40AF', 'icon' => 'fa-file-alt'],
                                        ];
                                        $sc = $couleurs_statut[$p['statut']] ?? ['bg' => '#F1F5F9', 'color' => '#475569', 'icon' => 'fa-question'];
                                    ?>
                                        <tr class="border-bottom">
                                            <td class="small text-secondary"><?= $i++ ?></td>
                                            <td class="small text-secondary">
                                                <?= date('d/m/Y', strtotime($p['date_jour'])) ?>
                                            </td>
                                            <td>
                                                <strong style="color: #0A2540; font-size: 0.88rem;">
                                                    <?= htmlspecialchars($p['eleve_prenom'] . ' ' . $p['eleve_nom']) ?>
                                                </strong>
                                            </td>
                                            <td>
                                                <code class="px-2 py-1 rounded-2"
                                                      style="background: #F1F5F9; color: #0A2540; font-size: 0.78rem;">
                                                    <?= htmlspecialchars($p['matricule']) ?>
                                                </code>
                                            </td>
                                            <td style="font-size: 0.88rem; color: #334155;">
                                                <?= htmlspecialchars($p['classe_libelle']) ?>
                                            </td>
                                            <td class="small text-secondary">
                                                <?= htmlspecialchars($p['matiere_libelle'] ?? '—') ?>
                                            </td>
                                            <td>
                                                <span class="badge rounded-pill fw-semibold"
                                                      style="background: <?= $sc['bg'] ?>;
                                                             color: <?= $sc['color'] ?>;
                                                             font-size: 0.7rem; padding: 5px 12px;">
                                                    <i class="fas <?= $sc['icon'] ?> me-1"></i>
                                                    <?= htmlspecialchars(getStatutLabel($p['statut'])) ?>
                                                </span>
                                            </td>
                                            <td class="small text-secondary">
                                                <?= htmlspecialchars(($p['enseignant_prenom'] ?? '') . ' ' . ($p['enseignant_nom'] ?? '')) ?>
                                            </td>
                                            <td class="small text-secondary">
                                                <?= htmlspecialchars($p['motif'] ?? '—') ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>

                        <div class="mt-3 small text-secondary">
                            <i class="fas fa-info-circle me-1" style="color: #D4AF37;"></i>
                            Total : <strong style="color: #0A2540;"><?= count($presences) ?></strong> enregistrement(s)
                            <span class="mx-1">·</span>
                            Période : <strong style="color: #0A2540;"><?= date('d/m/Y', strtotime($date_debut_filter)) ?></strong>
                            au <strong style="color: #0A2540;"><?= date('d/m/Y', strtotime($date_fin_filter)) ?></strong>
                        </div>
                    <?php else: ?>
                        <div class="text-center py-5" style="color: #94A3B8;">
                            <i class="fas fa-user-check d-block mb-3" style="font-size: 3rem; color: #CBD5E1;"></i>
                            <h5 class="fw-bold" style="color: #0A2540;">Aucun enregistrement de présence</h5>
                            <p class="small mb-0">Aucune présence n'a été enregistrée pour la période sélectionnée.</p>
                        </div>
                    <?php endif; ?>

                </div>
            </div>

            <!-- ===== FOOTER ===== -->
            <div class="text-center text-secondary py-4 mt-4 border-top no-print app-footer">
                <small>&copy; <?= date('Y') ?> Centre Scolaire Henri Asnath — Tous droits réservés</small>
            </div>

        </div>
    </main>

</div>

<!-- ===== BOOTSTRAP JS ===== -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
/* ============================================================ */
/* ===== EXPORT CSV ===== */
/* ============================================================ */
function exportCSV() {
    const table = document.getElementById('presenceTable');
    if (!table) {
        alert('Aucune donnée à exporter.');
        return;
    }

    let csv = [];
    const headers = ['N°', 'Date', 'Élève', 'Matricule', 'Classe', 'Matière', 'Statut', 'Enseignant', 'Motif'];
    csv.push(headers.join(','));

    const rows = table.querySelectorAll('tbody tr');
    rows.forEach(row => {
        const cells = row.querySelectorAll('td');
        const rowData = [];
        cells.forEach(cell => {
            let text = cell.textContent.trim().replace(/\s+/g, ' ');
            text = text.replace(/"/g, '""');
            if (text.includes(',') || text.includes('"') || text.includes('\n')) {
                text = '"' + text + '"';
            }
            rowData.push(text);
        });
        csv.push(rowData.join(','));
    });

    const blob = new Blob(['\uFEFF' + csv.join('\n')], { type: 'text/csv;charset=utf-8;' });
    const link = document.createElement('a');
    const url = URL.createObjectURL(blob);
    link.setAttribute('href', url);
    link.setAttribute('download', 'rapport_presences_' + new Date().toISOString().slice(0,10) + '.csv');
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
}
</script>

</body>
</html>