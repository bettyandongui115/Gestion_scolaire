<?php
// emploi_enseignant.php - Emploi du temps personnalisé pour les enseignants
session_start();

// Vérifier si l'utilisateur est connecté
if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// ===== DÉTERMINER LE TYPE D'UTILISATEUR =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$user_id = $_SESSION['user_id'];
$enseignant_id = null;

// Récupérer les infos de l'enseignant
if($type_utilisateur == 'enseignant') {
    $stmt = $pdo->prepare("
        SELECT e.*, r.nom_role, nv.libelle as niveau_libelle
        FROM enseignants e
        LEFT JOIN roles r ON e.id_role = r.id_role
        LEFT JOIN niveaux nv ON e.id_niveau = nv.id_niveau
        WHERE e.id_enseignant = ?
    ");
    $stmt->execute([$user_id]);
    $enseignant = $stmt->fetch();
    
    if(!$enseignant || $enseignant['actif'] != 1) {
        header('Location: logout.php');
        exit;
    }
    
    $enseignant_id = $enseignant['id_enseignant'];
    $_SESSION['nom'] = $enseignant['nom'];
    $_SESSION['prenom'] = $enseignant['prenom'];
    $_SESSION['role_nom'] = $enseignant['nom_role'] ?? 'ENSEIGNANT';
    $_SESSION['enseignant_id'] = $enseignant['id_enseignant'];
    $user = $enseignant;
    
} else {
    $stmt = $pdo->prepare("
        SELECT e.*, r.nom_role, nv.libelle as niveau_libelle
        FROM enseignants e
        LEFT JOIN roles r ON e.id_role = r.id_role
        LEFT JOIN niveaux nv ON e.id_niveau = nv.id_niveau
        WHERE e.id_utilisateur = ?
    ");
    $stmt->execute([$user_id]);
    $enseignant = $stmt->fetch();
    
    if(!$enseignant || $enseignant['actif'] != 1) {
        header('Location: acces_refuse.php');
        exit;
    }
    
    $enseignant_id = $enseignant['id_enseignant'];
    $user = $enseignant;
}

// ===== DÉTERMINER LE CYCLE DE L'ENSEIGNANT =====
$cycle_enseignant = 'primaire';
$cycle_libelle = 'Primaire';
$cycle_icone = 'fa-book-reader';
if(!empty($enseignant['niveau_libelle'])) {
    $libelle = strtolower($enseignant['niveau_libelle']);
    if(strpos($libelle, 'crèche') !== false || strpos($libelle, 'creche') !== false) {
        $cycle_enseignant = 'creche';
        $cycle_libelle = 'Crèche';
        $cycle_icone = 'fa-baby';
    } elseif(strpos($libelle, 'préscolaire') !== false || strpos($libelle, 'prescolaire') !== false || strpos($libelle, 'maternelle') !== false) {
        $cycle_enseignant = 'prescolaire';
        $cycle_libelle = 'Préscolaire';
        $cycle_icone = 'fa-child';
    } elseif(strpos($libelle, 'collège') !== false || strpos($libelle, 'college') !== false) {
        $cycle_enseignant = 'college';
        $cycle_libelle = 'Collège';
        $cycle_icone = 'fa-university';
    }
}

// ===== RÉCUPÉRER L'ANNÉE SCOLAIRE ACTIVE =====
$stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1");
$annee_active = $stmt->fetch();
$id_annee_active = $annee_active['id_annee'] ?? 0;

// ===== RÉCUPÉRER LES CLASSES DE L'ENSEIGNANT =====
$stmt = $pdo->prepare("
    SELECT DISTINCT c.id_classe, c.libelle as classe_libelle, 
           nv.libelle as niveau_libelle, nv.id_niveau
    FROM matieres_classes mc
    JOIN classes c ON mc.id_classe = c.id_classe
    JOIN niveaux nv ON c.id_niveau = nv.id_niveau
    WHERE mc.id_enseignant = ?
    ORDER BY nv.libelle, c.libelle
");
$stmt->execute([$enseignant_id]);
$classes_enseignant = $stmt->fetchAll();

$classes_disponibles = [];
foreach($classes_enseignant as $classe) {
    $classes_disponibles[$classe['id_classe']] = $classe['classe_libelle'] . ' (' . $classe['niveau_libelle'] . ')';
}

$has_classes = count($classes_disponibles) > 0;

$id_classe_selected = isset($_GET['id_classe']) ? (int)$_GET['id_classe'] : 
                      ($has_classes ? array_key_first($classes_disponibles) : 0);

// ===== RÉCUPÉRER L'EMPLOI DU TEMPS =====
$emploi = null;
$structure_emploi = [];
$matieres_enseignant = [];

if($id_classe_selected > 0) {
    $stmt = $pdo->prepare("
        SELECT e.*, c.libelle as classe_libelle, nv.libelle as niveau_libelle
        FROM emplois_temps e
        JOIN classes c ON e.id_classe = c.id_classe
        JOIN niveaux nv ON c.id_niveau = nv.id_niveau
        WHERE e.id_classe = ? 
        AND e.id_annee = ?
        AND e.est_actif = 1
        AND e.statut IN ('VALIDE_DIRECTEUR', 'ENVOYE_ENSEIGNANTS')
        ORDER BY e.version DESC
        LIMIT 1
    ");
    $stmt->execute([$id_classe_selected, $id_annee_active]);
    $emploi = $stmt->fetch();
    
    $stmt = $pdo->prepare("
        SELECT DISTINCT m.id_matiere, m.libelle as matiere_libelle, m.coefficient
        FROM matieres_classes mc
        JOIN matieres m ON mc.id_matiere = m.id_matiere
        WHERE mc.id_classe = ? AND mc.id_enseignant = ?
        ORDER BY m.libelle
    ");
    $stmt->execute([$id_classe_selected, $enseignant_id]);
    $matieres_enseignant = $stmt->fetchAll();
    
    if($emploi) {
        $stmt = $pdo->prepare("
            SELECT * FROM emplois_temps_jours 
            WHERE id_emploi = ? 
            ORDER BY ordre
        ");
        $stmt->execute([$emploi['id_emploi']]);
        $jours_emploi = $stmt->fetchAll();
        
        foreach($jours_emploi as $jour) {
            $id_jour = $jour['id_jour'];
            $jour_semaine = $jour['jour_semaine'];
            
            $stmt = $pdo->prepare("
                SELECT * FROM emplois_temps_creneaux 
                WHERE id_jour = ? 
                ORDER BY ordre
            ");
            $stmt->execute([$id_jour]);
            $creneaux = $stmt->fetchAll();
            
            $structure_emploi[$jour_semaine] = [
                'id_jour' => $id_jour,
                'creneaux' => []
            ];
            
            foreach($creneaux as $creneau) {
                $cours = null;
                if(!$creneau['est_pause']) {
                    $stmt = $pdo->prepare("
                        SELECT c.*, m.libelle as matiere_libelle, 
                               e.nom, e.prenom,
                               m.coefficient
                        FROM emplois_temps_cours c
                        JOIN matieres m ON c.id_matiere = m.id_matiere
                        JOIN enseignants e ON c.id_enseignant = e.id_enseignant
                        WHERE c.id_creneau = ?
                    ");
                    $stmt->execute([$creneau['id_creneau']]);
                    $cours = $stmt->fetch();
                }
                
                $structure_emploi[$jour_semaine]['creneaux'][] = [
                    'id_creneau' => $creneau['id_creneau'],
                    'heure_debut' => $creneau['heure_debut'],
                    'heure_fin' => $creneau['heure_fin'],
                    'ordre' => $creneau['ordre'],
                    'est_pause' => $creneau['est_pause'],
                    'libelle_pause' => $creneau['libelle_pause'],
                    'cours' => $cours
                ];
            }
        }
    }
}

// ===== FONCTIONS UTILITAIRES =====
function getStatutBadge($statut) {
    $classes = [
        'BROUILLON' => 'secondary',
        'ENVOYE_DIRECTEUR' => 'warning',
        'VALIDE_DIRECTEUR' => 'success',
        'REJETE_DIRECTEUR' => 'danger',
        'ENVOYE_ENSEIGNANTS' => 'primary',
        'TERMINE' => 'info'
    ];
    $labels = [
        'BROUILLON' => 'Brouillon',
        'ENVOYE_DIRECTEUR' => 'En attente validation',
        'VALIDE_DIRECTEUR' => 'Validé',
        'REJETE_DIRECTEUR' => 'Rejeté',
        'ENVOYE_ENSEIGNANTS' => 'Diffusé',
        'TERMINE' => 'Terminé'
    ];
    return [
        'class' => $classes[$statut] ?? 'secondary',
        'label' => $labels[$statut] ?? $statut
    ];
}

// ===== STATISTIQUES =====
$total_heures = 0;
$jours_travailles = count($structure_emploi);

foreach($structure_emploi as $jour) {
    foreach($jour['creneaux'] as $creneau) {
        if(!$creneau['est_pause'] && $creneau['cours']) {
            $debut = strtotime($creneau['heure_debut']);
            $fin = strtotime($creneau['heure_fin']);
            $total_heures += ($fin - $debut) / 3600;
        }
    }
}

// Messages non lus
$stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE id_destinataire = ? AND lu = 0");
$stmt->execute([$user_id]);
$non_lus = $stmt->fetch()['total'] ?? 0;
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mon emploi du temps - Centre Scolaire Henri Asnath</title>

    <!-- ===== BOOTSTRAP 5 ===== -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <!-- ===== FONT AWESOME ===== -->
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">

    <!-- ===== GOOGLE FONTS ===== -->
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        @media print {
            .sidebar, .no-print, .offcanvas {
                display: none !important;
            }
            main {
                margin-left: 0 !important;
                padding: 16px !important;
            }
            .card {
                box-shadow: none !important;
                border: 1px solid #e2e8f0 !important;
            }
            .emploi-grid {
                page-break-inside: avoid;
            }
            .day-column {
                page-break-inside: avoid;
            }
        }
        @media(min-width: 992px) {
            main { margin-left: 260px !important; }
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

                <a href="admin_enseignant_dashboard.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
                </a>

                <a href="emploi_enseignant.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                    <i class="fas fa-calendar-alt" style="width: 20px; text-align: center;"></i> Mon emploi du temps
                </a>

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
                    <?= strtoupper(substr($_SESSION['prenom'] ?? 'A', 0, 1) . substr($_SESSION['nom'] ?? 'U', 0, 1)) ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= htmlspecialchars(($_SESSION['prenom'] ?? '') . ' ' . ($_SESSION['nom'] ?? 'Utilisateur')) ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        Enseignant <?= htmlspecialchars($cycle_libelle) ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">

            <p class="text-uppercase fw-bold mb-2 px-2 mt-2"
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                Menu principal
            </p>

            <a href="admin_enseignant_dashboard.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
            </a>

            <a href="emploi_enseignant.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                <i class="fas fa-calendar-alt" style="width: 20px; text-align: center;"></i> Mon emploi du temps
            </a>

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

        <div class="p-3 p-lg-4">

            <!-- ===== TOP BAR ===== -->
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
                <div class="d-flex align-items-center gap-3">
                    <button class="btn d-lg-none border-0 p-2 no-print" type="button"
                            data-bs-toggle="offcanvas" data-bs-target="#sidebarMobile"
                            style="background: white; box-shadow: 0 2px 10px rgba(0,0,0,0.08);">
                        <i class="fas fa-bars" style="color: #0A2540; font-size: 1.2rem;"></i>
                    </button>

                    <div>
                        <h4 class="fw-black mb-1" style="font-family: 'Playfair Display', serif; color: #0A2540;">
                            <i class="fas fa-calendar-alt me-2" style="color: #D4AF37;"></i>
                            Mon emploi du temps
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

                <div class="d-flex align-items-center gap-2 flex-wrap no-print">
                    <button class="btn btn-sm rounded-pill fw-semibold"
                            onclick="window.print()"
                            style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: 1px solid rgba(10, 37, 64, 0.15); padding: 8px 18px;">
                        <i class="fas fa-print me-1"></i> Imprimer
                    </button>
                    <a href="logout.php"
                       class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(220, 38, 38, 0.08); color: #DC2626; border: 1px solid rgba(220, 38, 38, 0.15); padding: 8px 18px;">
                        <i class="fas fa-sign-out-alt me-1"></i> Déconnexion
                    </a>
                </div>
            </div>

            <!-- ===== BADGE ENSEIGNANT ===== -->
            <div class="mb-4">
                <span class="badge rounded-pill fw-semibold d-inline-flex align-items-center gap-2"
                      style="background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 0.85rem; padding: 10px 20px;">
                    <i class="fas fa-chalkboard-teacher"></i>
                    <?= htmlspecialchars(($_SESSION['prenom'] ?? '') . ' ' . ($_SESSION['nom'] ?? '')) ?>
                    <span class="text-secondary fw-normal ms-2" style="font-size: 0.8rem;">
                        <i class="fas <?= htmlspecialchars($cycle_icone) ?> me-1"></i><?= htmlspecialchars($cycle_libelle) ?>
                    </span>
                </span>
            </div>

            <!-- ===== SÉLECTION DE LA CLASSE ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4 no-print">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                        <i class="fas fa-school me-2" style="color: #D4AF37;"></i>
                        Sélection de la classe
                    </h6>
                    <?php if($has_classes): ?>
                    <form method="GET" class="row g-3 align-items-end">
                        <div class="col-md-6">
                            <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                                Ma classe
                            </label>
                            <select name="id_classe" class="form-select rounded-3 border-0 shadow-sm"
                                    style="padding: 10px 14px; background: #F8FAFC;"
                                    onchange="this.form.submit()">
                                <?php foreach($classes_disponibles as $id => $libelle): ?>
                                <option value="<?= $id ?>" <?= $id_classe_selected == $id ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($libelle) ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <?php if($emploi): ?>
                            <span class="badge rounded-pill fw-semibold d-inline-flex align-items-center gap-2"
                                  style="background: #DCFCE7; color: #166534; font-size: 0.85rem; padding: 10px 18px;">
                                <i class="fas fa-check-circle"></i> Emploi du temps disponible
                            </span>
                            <?php else: ?>
                            <span class="badge rounded-pill fw-semibold d-inline-flex align-items-center gap-2"
                                  style="background: #FEF3C7; color: #92400E; font-size: 0.85rem; padding: 10px 18px;">
                                <i class="fas fa-clock"></i> En attente de publication
                            </span>
                            <?php endif; ?>
                        </div>
                    </form>
                    <?php else: ?>
                    <div class="alert border-0 rounded-4 d-flex align-items-center mb-0"
                         style="background: #DBEAFE; color: #1E40AF; border-left: 4px solid #2563EB !important;">
                        <i class="fas fa-info-circle me-2"></i>
                        <span class="small fw-medium flex-grow-1">
                            Vous n'êtes actuellement assigné à aucune classe. Veuillez contacter l'administration.
                        </span>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <?php if($has_classes && $id_classe_selected > 0): ?>
                <!-- ===== STATISTIQUES ===== -->
                <div class="row g-3 mb-4">
                    <div class="col-6 col-md-3">
                        <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                            <div class="d-flex justify-content-center mb-2">
                                <div class="d-flex align-items-center justify-content-center rounded-3"
                                     style="width: 48px; height: 48px; background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 1.3rem;">
                                    <i class="fas fa-calendar-day"></i>
                                </div>
                            </div>
                            <div class="fw-black" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;">
                                <?= $jours_travailles ?>
                            </div>
                            <div class="small text-secondary fw-semibold">Jours de cours</div>
                        </div>
                    </div>

                    <div class="col-6 col-md-3">
                        <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                            <div class="d-flex justify-content-center mb-2">
                                <div class="d-flex align-items-center justify-content-center rounded-3"
                                     style="width: 48px; height: 48px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.3rem;">
                                    <i class="fas fa-clock"></i>
                                </div>
                            </div>
                            <div class="fw-black" style="font-size: 1.85rem; color: #059669; letter-spacing: -0.5px;">
                                <?= number_format($total_heures, 1) ?>
                            </div>
                            <div class="small text-secondary fw-semibold">Heures / semaine</div>
                        </div>
                    </div>

                    <div class="col-6 col-md-3">
                        <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                            <div class="d-flex justify-content-center mb-2">
                                <div class="d-flex align-items-center justify-content-center rounded-3"
                                     style="width: 48px; height: 48px; background: rgba(139, 92, 246, 0.12); color: #7C3AED; font-size: 1.3rem;">
                                    <i class="fas fa-book"></i>
                                </div>
                            </div>
                            <div class="fw-black" style="font-size: 1.85rem; color: #7C3AED; letter-spacing: -0.5px;">
                                <?= count($matieres_enseignant) ?>
                            </div>
                            <div class="small text-secondary fw-semibold">Matières enseignées</div>
                        </div>
                    </div>

                    <div class="col-6 col-md-3">
                        <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                            <div class="d-flex justify-content-center mb-2">
                                <div class="d-flex align-items-center justify-content-center rounded-3"
                                     style="width: 48px; height: 48px; background: rgba(245, 158, 11, 0.12); color: #D97706; font-size: 1.3rem;">
                                    <i class="fas fa-<?= $emploi ? 'check-circle' : 'hourglass-half' ?>"></i>
                                </div>
                            </div>
                            <div class="fw-black" style="font-size: 1.85rem; color: #D97706; letter-spacing: -0.5px;">
                                <?= $emploi ? '✓' : '⏳' ?>
                            </div>
                            <div class="small text-secondary fw-semibold">Statut</div>
                        </div>
                    </div>
                </div>

                <!-- ===== EMPLOI DU TEMPS ===== -->
                <div class="card border-0 rounded-4 shadow-sm mb-4">
                    <div class="card-body p-4">
                        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                            <h6 class="fw-bold mb-0" style="color: #0A2540;">
                                <i class="fas fa-table me-2" style="color: #D4AF37;"></i>
                                Emploi du temps — <?= htmlspecialchars($classes_disponibles[$id_classe_selected] ?? '') ?>
                            </h6>
                            <?php if($emploi): 
                                $badge = getStatutBadge($emploi['statut']);
                                $badgeColors = [
                                    'success' => ['#DCFCE7', '#166534'],
                                    'warning' => ['#FEF3C7', '#92400E'],
                                    'danger'  => ['#FEE2E2', '#991B1B'],
                                    'primary' => ['#DBEAFE', '#1E40AF'],
                                    'info'    => ['#E0F2FE', '#075985'],
                                    'secondary' => ['#F1F5F9', '#475569']
                                ];
                                $bc = $badgeColors[$badge['class']] ?? $badgeColors['secondary'];
                            ?>
                            <span class="badge rounded-pill fw-semibold"
                                  style="background: <?= $bc[0] ?>; color: <?= $bc[1] ?>; font-size: 0.75rem; padding: 6px 14px;">
                                <?= htmlspecialchars($badge['label']) ?>
                            </span>
                            <?php endif; ?>
                        </div>

                        <?php if($emploi && count($structure_emploi) > 0): ?>
                        <div class="row g-3">
                            <?php 
                            $jours_labels = [
                                'LUNDI' => 'Lundi',
                                'MARDI' => 'Mardi',
                                'MERCREDI' => 'Mercredi',
                                'JEUDI' => 'Jeudi',
                                'VENDREDI' => 'Vendredi',
                                'SAMEDI' => 'Samedi'
                            ];
                            foreach($structure_emploi as $jour_semaine => $jour_data): 
                            ?>
                            <div class="col-12 col-md-6 col-xl-4">
                                <div class="rounded-4 p-3 h-100" style="background: #F8FAFC;">
                                    <div class="text-center pb-2 mb-3 border-bottom"
                                         style="border-color: #E2E8F0 !important;">
                                        <span class="fw-bold text-uppercase"
                                              style="color: #0A2540; font-size: 0.85rem; letter-spacing: 0.05em;">
                                            <?= $jours_labels[$jour_semaine] ?? $jour_semaine ?>
                                        </span>
                                    </div>
                                    <?php foreach($jour_data['creneaux'] as $creneau): ?>
                                    <div class="rounded-3 p-2 mb-2"
                                         style="background: <?= $creneau['est_pause'] ? '#FEF3C7' : 'white' ?>;
                                                border: 1px solid <?= $creneau['est_pause'] ? '#FCD34D' : '#E2E8F0' ?>;">
                                        <div class="d-flex justify-content-between align-items-center mb-1">
                                            <span class="fw-semibold" style="font-size: 0.7rem; color: #64748B;">
                                                <i class="far fa-clock me-1"></i>
                                                <?= substr($creneau['heure_debut'], 0, 5) ?> - <?= substr($creneau['heure_fin'], 0, 5) ?>
                                            </span>
                                            <?php if($creneau['est_pause']): ?>
                                            <span class="badge rounded-pill fw-semibold"
                                                  style="background: #F59E0B; color: white; font-size: 0.55rem; padding: 2px 8px;">
                                                Pause
                                            </span>
                                            <?php endif; ?>
                                        </div>
                                        <?php if($creneau['cours']): ?>
                                            <div class="fw-bold" style="color: #0A2540; font-size: 0.85rem;">
                                                <?= htmlspecialchars($creneau['cours']['matiere_libelle']) ?>
                                            </div>
                                            <div class="d-flex flex-wrap gap-1 mt-1">
                                                <?php if(!empty($creneau['cours']['coefficient'])): ?>
                                                <span class="badge rounded-pill fw-semibold"
                                                      style="background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 0.55rem; padding: 2px 8px;">
                                                    Coef. <?= htmlspecialchars($creneau['cours']['coefficient']) ?>
                                                </span>
                                                <?php endif; ?>
                                                <?php if(!empty($creneau['cours']['salle'])): ?>
                                                <span class="badge rounded-pill fw-semibold"
                                                      style="background: #F1F5F9; color: #475569; font-size: 0.55rem; padding: 2px 8px;">
                                                    <i class="fas fa-door-open me-1"></i><?= htmlspecialchars($creneau['cours']['salle']) ?>
                                                </span>
                                                <?php endif; ?>
                                            </div>
                                            <div class="text-secondary mt-1" style="font-size: 0.7rem;">
                                                <i class="fas fa-user me-1"></i>
                                                <?= htmlspecialchars($creneau['cours']['prenom'] . ' ' . $creneau['cours']['nom']) ?>
                                            </div>
                                        <?php elseif($creneau['est_pause']): ?>
                                            <div class="text-secondary" style="font-size: 0.8rem;">
                                                <i class="fas fa-coffee me-1"></i>
                                                <?= htmlspecialchars($creneau['libelle_pause'] ?? 'Pause') ?>
                                            </div>
                                        <?php else: ?>
                                            <div class="text-secondary" style="font-size: 0.8rem;">
                                                <i class="fas fa-hourglass me-1"></i> Cours non défini
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <?php else: ?>
                        <div class="text-center py-5">
                            <i class="fas fa-calendar-alt" style="font-size: 3.5rem; color: #CBD5E1;"></i>
                            <h6 class="mt-3 fw-bold" style="color: #0A2540;">Aucun emploi du temps disponible</h6>
                            <p class="text-secondary small mb-0">
                                <?php if($emploi): ?>
                                L'emploi du temps n'a pas encore été configuré pour cette classe.
                                <?php else: ?>
                                Aucun emploi du temps validé n'est disponible pour cette classe.
                                <?php endif; ?>
                            </p>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- ===== LÉGENDE ===== -->
                <div class="card border-0 rounded-4 shadow-sm mb-4 no-print">
                    <div class="card-body p-4">
                        <h6 class="fw-bold mb-3" style="color: #0A2540;">
                            <i class="fas fa-info-circle me-2" style="color: #D4AF37;"></i>
                            Informations
                        </h6>
                        <div class="row g-3">
                            <div class="col-md-4">
                                <div class="d-flex align-items-center">
                                    <span class="badge rounded-pill fw-semibold me-2"
                                          style="background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 0.7rem; padding: 5px 12px;">
                                        Coef. X
                                    </span>
                                    <span class="text-secondary small">Coefficient de la matière</span>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="d-flex align-items-center">
                                    <span class="badge rounded-pill fw-semibold me-2"
                                          style="background: #F59E0B; color: white; font-size: 0.7rem; padding: 5px 12px;">
                                        Pause
                                    </span>
                                    <span class="text-secondary small">Créneau de pause</span>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="d-flex align-items-center">
                                    <span class="badge rounded-pill fw-semibold me-2"
                                          style="background: #F1F5F9; color: #475569; font-size: 0.7rem; padding: 5px 12px;">
                                        <i class="fas fa-door-open"></i>
                                    </span>
                                    <span class="text-secondary small">Salle de cours</span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            <?php elseif($has_classes): ?>
                <div class="alert border-0 rounded-4 d-flex align-items-center mb-4"
                     style="background: #FEF3C7; color: #92400E; border-left: 4px solid #F59E0B !important;">
                    <i class="fas fa-exclamation-triangle me-2"></i>
                    <span class="small fw-medium flex-grow-1">
                        Veuillez sélectionner une classe pour visualiser votre emploi du temps.
                    </span>
                </div>
            <?php endif; ?>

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