<?php
// mes_eleves.php - Liste des élèves par classe pour l'enseignant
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

// Si c'est un enseignant connecté via la table enseignants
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
    
    if(!isset($_SESSION['nom'])) {
        $_SESSION['nom'] = $enseignant['nom'];
        $_SESSION['prenom'] = $enseignant['prenom'];
        $_SESSION['email'] = $enseignant['email'];
        $_SESSION['role_nom'] = $enseignant['nom_role'] ?? 'ENSEIGNANT';
        $_SESSION['enseignant_id'] = $enseignant['id_enseignant'];
    }
    
    $user = $enseignant;
    $role = ['nom_role' => $_SESSION['role_nom']];
    $enseignant_data = $enseignant;
    $enseignant_id = $enseignant['id_enseignant'];
    
} else {
    $stmt = $pdo->prepare("
        SELECT r.nom_role 
        FROM utilisateurs u 
        JOIN roles r ON u.id_role = r.id_role 
        WHERE u.id_utilisateur = ?
    ");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch();
    
    if(!$role || !in_array($role['nom_role'], ['ENSEIGNANT'])) {
        header('Location: acces_refuse.php');
        exit;
    }
    
    $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch();
    
    $stmt = $pdo->prepare("
        SELECT e.*, nv.libelle as niveau_libelle
        FROM enseignants e
        LEFT JOIN niveaux nv ON e.id_niveau = nv.id_niveau
        WHERE e.id_utilisateur = ?
    ");
    $stmt->execute([$user_id]);
    $enseignant_data = $stmt->fetch();
    $enseignant_id = $enseignant_data['id_enseignant'] ?? 0;
}

// ===== RÉCUPÉRER LES CLASSES DE L'ENSEIGNANT =====
$stmt = $pdo->prepare("
    SELECT DISTINCT c.id_classe, c.libelle as classe_libelle, c.serie, 
           nv.libelle as niveau_libelle, nv.id_niveau
    FROM matieres_classes mc
    JOIN classes c ON mc.id_classe = c.id_classe
    JOIN niveaux nv ON c.id_niveau = nv.id_niveau
    WHERE mc.id_enseignant = ?
    ORDER BY nv.libelle, c.libelle
");
$stmt->execute([$enseignant_id]);
$classes_enseignant = $stmt->fetchAll();

// ===== DÉTERMINER LA CLASSE SÉLECTIONNÉE =====
$classe_selectionnee = isset($_GET['id_classe']) ? (int)$_GET['id_classe'] : 0;

if(count($classes_enseignant) == 1 && $classe_selectionnee == 0) {
    $classe_selectionnee = $classes_enseignant[0]['id_classe'];
}

// ===== RÉCUPÉRER LES ÉLÈVES DE LA CLASSE SÉLECTIONNÉE =====
$eleves = [];
$info_classe = null;

if($classe_selectionnee > 0) {
    $stmt = $pdo->prepare("
        SELECT c.*, nv.libelle as niveau_libelle
        FROM classes c
        JOIN niveaux nv ON c.id_niveau = nv.id_niveau
        WHERE c.id_classe = ?
    ");
    $stmt->execute([$classe_selectionnee]);
    $info_classe = $stmt->fetch();
    
    $stmt = $pdo->prepare("
        SELECT e.id_eleve, e.matricule, e.nom, e.prenom, e.date_naissance, e.lieu_naissance,
               e.sexe, e.adresse, e.allergies, e.maladies_chroniques, e.statut,
               i.date_inscription
        FROM eleves e
        JOIN inscriptions i ON e.id_eleve = i.id_eleve
        WHERE i.id_classe = ? 
          AND i.id_annee = (SELECT id_annee FROM annees_scolaires WHERE active = 1)
          AND e.statut = 'ACTIF'
        ORDER BY e.nom ASC, e.prenom ASC
    ");
    $stmt->execute([$classe_selectionnee]);
    $eleves = $stmt->fetchAll();
}

// ===== STATISTIQUES =====
$total_eleves = count($eleves);
$total_classes = count($classes_enseignant);

// Messages non lus
$stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE id_destinataire = ? AND lu = 0");
$stmt->execute([$user_id]);
$non_lus = $stmt->fetch()['total'] ?? 0;

// Année scolaire active
$stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1");
$annee_active = $stmt->fetch();

// Déterminer le cycle de l'enseignant
$cycle_enseignant = 'primaire';
$cycle_libelle = 'Primaire';
$cycle_icone = 'fa-book-reader';
if($enseignant_data['niveau_libelle']) {
    $libelle = strtolower($enseignant_data['niveau_libelle']);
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

// Comptage allergies/maladies
$avec_allergies = 0;
$avec_maladies = 0;
foreach($eleves as $eleve) {
    if(!empty($eleve['allergies'])) $avec_allergies++;
    if(!empty($eleve['maladies_chroniques'])) $avec_maladies++;
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mes élèves - Centre Scolaire Henri Asnath</title>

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

                <a href="admin_enseignant_dashboard.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
                </a>

                <a href="mes_eleves.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                    <i class="fas fa-users" style="width: 20px; text-align: center;"></i>
                    <span class="flex-grow-1">Mes élèves</span>
                    <span class="badge rounded-pill" style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.65rem;">
                        <?= $total_eleves ?>
                    </span>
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

                <p class="text-uppercase fw-bold mb-2 px-2 mt-4"
                   style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                    Gestion <?= htmlspecialchars($cycle_libelle) ?>
                </p>

               

                <a href="emploi_enseignant.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-calendar-alt" style="width: 20px; text-align: center;"></i> Mon emploi du temps
                </a>

                <a href="progression_programmes.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-chart-line" style="width: 20px; text-align: center;"></i> Progression du programme
                </a>

                <p class="text-uppercase fw-bold mb-2 px-2 mt-4"
                   style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                    Présences
                </p>

                <a href="controle_presences.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-user-check" style="width: 20px; text-align: center;"></i> Appel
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

            <a href="mes_eleves.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                <i class="fas fa-users" style="width: 20px; text-align: center;"></i>
                <span class="flex-grow-1">Mes élèves</span>
                <span class="badge rounded-pill" style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.65rem;">
                    <?= $total_eleves ?>
                </span>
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

            <p class="text-uppercase fw-bold mb-2 px-2 mt-4"
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                Gestion <?= htmlspecialchars($cycle_libelle) ?>
            </p>

           

            <a href="emploi_enseignant.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-calendar-alt" style="width: 20px; text-align: center;"></i> Mon emploi du temps
            </a>

            <a href="progression_programmes.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-chart-line" style="width: 20px; text-align: center;"></i> Progression du programme
            </a>

            <p class="text-uppercase fw-bold mb-2 px-2 mt-4"
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                Présences
            </p>

            <a href="controle_presences.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-user-check" style="width: 20px; text-align: center;"></i> Appel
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
                            Mes élèves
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
                    <a href="logout.php"
                       class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(220, 38, 38, 0.08); color: #DC2626; border: 1px solid rgba(220, 38, 38, 0.15); padding: 8px 18px;">
                        <i class="fas fa-sign-out-alt me-1"></i> Déconnexion
                    </a>
                </div>
            </div>

            <!-- ===== SÉLECTION DE LA CLASSE ===== -->
            <?php if(count($classes_enseignant) > 1): ?>
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <form method="GET" class="row g-3 align-items-end">
                        <div class="col-md-8">
                            <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                                Sélectionner une classe
                            </label>
                            <select name="id_classe" class="form-select rounded-3 border-0 shadow-sm"
                                    style="padding: 10px 14px; background: #F8FAFC;"
                                    onchange="this.form.submit()">
                                <option value="">-- Choisir une classe --</option>
                                <?php foreach($classes_enseignant as $classe): ?>
                                <option value="<?= $classe['id_classe'] ?>" <?= $classe_selectionnee == $classe['id_classe'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($classe['classe_libelle']) ?> 
                                    <?= $classe['serie'] ? ' - ' . htmlspecialchars($classe['serie']) : '' ?>
                                    (<?= htmlspecialchars($classe['niveau_libelle']) ?>)
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <div class="d-flex align-items-center justify-content-center rounded-3 py-2"
                                 style="background: rgba(212, 175, 55, 0.15); color: #B8941F;">
                                <i class="fas fa-users me-2"></i>
                                <span class="fw-bold"><?= $total_eleves ?> élève(s)</span>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
            <?php elseif(count($classes_enseignant) == 1): ?>
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <div>
                            <h5 class="mb-0 fw-bold" style="color: #0A2540; font-family: 'Playfair Display', serif;">
                                <i class="fas fa-school me-2" style="color: #D4AF37;"></i>
                                <?= htmlspecialchars($classes_enseignant[0]['classe_libelle']) ?>
                                <?= $classes_enseignant[0]['serie'] ? ' - ' . htmlspecialchars($classes_enseignant[0]['serie']) : '' ?>
                                <span class="badge rounded-pill ms-2 fw-semibold"
                                      style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.7rem; padding: 5px 12px;">
                                    <?= htmlspecialchars($classes_enseignant[0]['niveau_libelle']) ?>
                                </span>
                            </h5>
                        </div>
                        <div class="d-flex align-items-center justify-content-center rounded-3 px-3 py-2"
                             style="background: rgba(212, 175, 55, 0.15); color: #B8941F;">
                            <i class="fas fa-users me-2"></i>
                            <span class="fw-bold"><?= $total_eleves ?> élève(s)</span>
                        </div>
                    </div>
                </div>
            </div>
            <?php else: ?>
            <div class="alert border-0 rounded-4 d-flex align-items-center mb-4"
                 style="background: #FEF3C7; color: #92400E; border-left: 4px solid #F59E0B !important;">
                <i class="fas fa-exclamation-triangle me-2"></i>
                <span class="small fw-medium flex-grow-1">
                    Vous n'êtes actuellement attribué à aucune classe. Contactez l'administration.
                </span>
            </div>
            <?php endif; ?>

            <!-- ===== LISTE DES ÉLÈVES ===== -->
            <?php if($classe_selectionnee > 0 && count($eleves) > 0): ?>
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-list me-2" style="color: #D4AF37;"></i>
                            Liste des élèves
                        </h6>
                        <span class="badge rounded-pill fw-semibold"
                              style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.75rem; padding: 6px 14px;">
                            <?= $total_eleves ?> élèves
                        </span>
                    </div>

                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Matricule</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Nom & Prénom</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Date de naissance</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Lieu de naissance</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Allergies</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Maladies chroniques</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach($eleves as $eleve): ?>
                                <tr>
                                    <td>
                                        <strong style="color: #0A2540;">
                                            <?= htmlspecialchars($eleve['matricule'] ?? '-') ?>
                                        </strong>
                                    </td>
                                    <td>
                                        <strong style="color: #0A2540;">
                                            <?= htmlspecialchars($eleve['nom'] . ' ' . $eleve['prenom']) ?>
                                        </strong>
                                        <?php if($eleve['sexe'] == 'M'): ?>
                                            <span class="badge rounded-pill ms-1 fw-semibold"
                                                  style="background: #DBEAFE; color: #1E40AF; font-size: 0.6rem; padding: 3px 8px;">M</span>
                                        <?php else: ?>
                                            <span class="badge rounded-pill ms-1 fw-semibold"
                                                  style="background: #FCE7F3; color: #BE185D; font-size: 0.6rem; padding: 3px 8px;">F</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?= $eleve['date_naissance'] ? date('d/m/Y', strtotime($eleve['date_naissance'])) : '-' ?>
                                        <?php if($eleve['date_naissance']): 
                                            $age = date_diff(date_create($eleve['date_naissance']), date_create('today'))->y;
                                        ?>
                                            <span class="badge rounded-pill ms-1 fw-semibold"
                                                  style="background: #F1F5F9; color: #475569; font-size: 0.6rem; padding: 3px 8px;">
                                                <?= $age ?> ans
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-secondary small">
                                        <?= htmlspecialchars($eleve['lieu_naissance'] ?? '-') ?>
                                    </td>
                                    <td>
                                        <?php if(!empty($eleve['allergies'])): ?>
                                            <span class="badge rounded-pill fw-semibold"
                                                  style="background: #FEE2E2; color: #991B1B; font-size: 0.7rem; padding: 5px 12px;">
                                                <i class="fas fa-exclamation-triangle me-1"></i>
                                                <?= htmlspecialchars(substr($eleve['allergies'], 0, 30)) . (strlen($eleve['allergies']) > 30 ? '...' : '') ?>
                                            </span>
                                        <?php else: ?>
                                            <span class="text-secondary small">Aucune</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if(!empty($eleve['maladies_chroniques'])): ?>
                                            <span class="badge rounded-pill fw-semibold"
                                                  style="background: #FEF3C7; color: #92400E; font-size: 0.7rem; padding: 5px 12px;">
                                                <i class="fas fa-heartbeat me-1"></i>
                                                <?= htmlspecialchars(substr($eleve['maladies_chroniques'], 0, 30)) . (strlen($eleve['maladies_chroniques']) > 30 ? '...' : '') ?>
                                            </span>
                                        <?php else: ?>
                                            <span class="text-secondary small">Aucune</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <!-- Version cartes pour mobile -->
                    <div class="d-block d-md-none mt-3">
                        <?php foreach($eleves as $eleve): ?>
                        <div class="card border-0 rounded-3 mb-3"
                             style="border-left: 4px solid #D4AF37 !important; background: #F8FAFC;">
                            <div class="card-body p-3">
                                <div class="d-flex justify-content-between align-items-start mb-2">
                                    <div>
                                        <h6 class="mb-1 fw-bold" style="color: #0A2540;">
                                            <?= htmlspecialchars($eleve['nom'] . ' ' . $eleve['prenom']) ?>
                                            <?php if($eleve['sexe'] == 'M'): ?>
                                                <span class="badge rounded-pill ms-1 fw-semibold"
                                                      style="background: #DBEAFE; color: #1E40AF; font-size: 0.6rem; padding: 3px 8px;">M</span>
                                            <?php else: ?>
                                                <span class="badge rounded-pill ms-1 fw-semibold"
                                                      style="background: #FCE7F3; color: #BE185D; font-size: 0.6rem; padding: 3px 8px;">F</span>
                                            <?php endif; ?>
                                        </h6>
                                        <small class="text-secondary">
                                            Matricule: <?= htmlspecialchars($eleve['matricule'] ?? '-') ?>
                                        </small>
                                    </div>
                                    <span class="badge rounded-pill fw-semibold"
                                          style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.65rem; padding: 5px 10px;">
                                        <?= $eleve['date_naissance'] ? date('d/m/Y', strtotime($eleve['date_naissance'])) : '-' ?>
                                    </span>
                                </div>
                                <div class="small">
                                    <div class="text-secondary mb-1">
                                        <i class="fas fa-map-marker-alt me-1" style="color: #D4AF37;"></i>
                                        <?= htmlspecialchars($eleve['lieu_naissance'] ?? '-') ?>
                                    </div>
                                    <?php if(!empty($eleve['allergies'])): ?>
                                    <div class="mb-1" style="color: #DC2626;">
                                        <i class="fas fa-exclamation-triangle me-1"></i>
                                        Allergies: <?= htmlspecialchars($eleve['allergies']) ?>
                                    </div>
                                    <?php endif; ?>
                                    <?php if(!empty($eleve['maladies_chroniques'])): ?>
                                    <div style="color: #D97706;">
                                        <i class="fas fa-heartbeat me-1"></i>
                                        Maladies: <?= htmlspecialchars($eleve['maladies_chroniques']) ?>
                                    </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
            <?php elseif($classe_selectionnee > 0 && count($eleves) == 0): ?>
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-5 text-center">
                    <i class="fas fa-users" style="font-size: 3rem; color: #CBD5E1;"></i>
                    <h6 class="mt-3 fw-bold" style="color: #0A2540;">Aucun élève dans cette classe</h6>
                    <p class="text-secondary small mb-0">Aucun élève n'est actuellement inscrit dans cette classe.</p>
                </div>
            </div>
            <?php endif; ?>

            <!-- ===== STATISTIQUES RAPIDES ===== -->
            <?php if($classe_selectionnee > 0 && count($eleves) > 0): ?>
            <div class="row g-3 mb-4">
                <div class="col-md-4">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 1.3rem;">
                                <i class="fas fa-users"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;">
                            <?= $total_eleves ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Total élèves</div>
                    </div>
                </div>

                <div class="col-md-4">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(220, 38, 38, 0.12); color: #DC2626; font-size: 1.3rem;">
                                <i class="fas fa-exclamation-triangle"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #DC2626; letter-spacing: -0.5px;">
                            <?= $avec_allergies ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Élèves avec allergies</div>
                    </div>
                </div>

                <div class="col-md-4">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(245, 158, 11, 0.12); color: #D97706; font-size: 1.3rem;">
                                <i class="fas fa-heartbeat"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #D97706; letter-spacing: -0.5px;">
                            <?= $avec_maladies ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Élèves avec maladies chroniques</div>
                    </div>
                </div>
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