<?php
// admin_enseignant_dashboard.php - Tableau de bord Enseignant (Dynamique selon le cycle)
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
}

// ===== DÉTERMINER LE CYCLE DE L'ENSEIGNANT =====
$cycle_enseignant = null;
$cycle_libelle = '';
$cycle_couleur = '';
$cycle_icone = '';

$niveau_libelle = $enseignant_data['niveau_libelle'] ?? '';

if($niveau_libelle) {
    $libelle = strtolower($niveau_libelle);
    
    if(strpos($libelle, 'crèche') !== false || strpos($libelle, 'creche') !== false || strpos($libelle, 'bébé') !== false || strpos($libelle, 'bebe') !== false) {
        $cycle_enseignant = 'creche';
        $cycle_libelle = 'Crèche';
        $cycle_couleur = '#9C27B0';
        $cycle_icone = 'fa-baby';
    } elseif(strpos($libelle, 'préscolaire') !== false || strpos($libelle, 'prescolaire') !== false || strpos($libelle, 'maternelle') !== false) {
        $cycle_enseignant = 'prescolaire';
        $cycle_libelle = 'Préscolaire';
        $cycle_couleur = '#FF6B6B';
        $cycle_icone = 'fa-child';
    } elseif(strpos($libelle, 'collège') !== false || strpos($libelle, 'college') !== false || preg_match('/^(6e|5e|4e|3e|6ème|5ème|4ème|3ème)\b/iu', $niveau_libelle)) {
        $cycle_enseignant = 'college';
        $cycle_libelle = 'Collège';
        $cycle_couleur = '#2196F3';
        $cycle_icone = 'fa-university';
    } else {
        $cycle_enseignant = 'primaire';
        $cycle_libelle = 'Primaire';
        $cycle_couleur = '#4CAF50';
        $cycle_icone = 'fa-book-reader';
    }
}

if(!$cycle_enseignant) {
    $cycle_enseignant = 'primaire';
    $cycle_libelle = 'Primaire';
    $cycle_couleur = '#4CAF50';
    $cycle_icone = 'fa-book-reader';
}

// ===== STATISTIQUES DYNAMIQUES SELON LE CYCLE =====
$stats = [];
$cycle_condition = "";
$params = [$enseignant_data['id_enseignant'] ?? 0];

if($cycle_enseignant == 'creche') {
    $cycle_condition = "AND (nv.libelle LIKE '%CRÈCHE%' OR nv.libelle LIKE '%CRECHE%' OR nv.libelle LIKE '%BÉBÉ%' OR nv.libelle LIKE '%BEBE%')";
} elseif($cycle_enseignant == 'prescolaire') {
    $cycle_condition = "AND (nv.libelle LIKE '%PETITE%' OR nv.libelle LIKE '%MOYENNE%' OR nv.libelle LIKE '%GRANDE%' OR nv.libelle LIKE '%PRÉSCOLAIRE%' OR nv.libelle LIKE '%PRESCOLAIRE%' OR nv.libelle LIKE '%MATERNELLE%')";
} elseif($cycle_enseignant == 'college') {
    $cycle_condition = "AND (nv.libelle LIKE '%6EME%' OR nv.libelle LIKE '%5EME%' OR nv.libelle LIKE '%4EME%' OR nv.libelle LIKE '%3EME%' OR nv.libelle LIKE '%COLLÈGE%' OR nv.libelle LIKE '%COLLEGE%')";
} else {
    $cycle_condition = "AND (nv.libelle LIKE '%CP%' OR nv.libelle LIKE '%CE1%' OR nv.libelle LIKE '%CE2%' OR nv.libelle LIKE '%CM1%' OR nv.libelle LIKE '%CM2%' OR nv.libelle LIKE '%PRIMAIRE%')";
}

// Nombre de classes assignées
$stmt = $pdo->prepare("
    SELECT COUNT(DISTINCT c.id_classe) as total 
    FROM matieres_classes mc
    JOIN classes c ON mc.id_classe = c.id_classe
    JOIN niveaux nv ON c.id_niveau = nv.id_niveau
    WHERE mc.id_enseignant = ? $cycle_condition
");
$stmt->execute($params);
$stats['classes'] = $stmt->fetch()['total'] ?? 0;

// Nombre d'élèves
$stmt = $pdo->prepare("
    SELECT COUNT(DISTINCT e.id_eleve) as total 
    FROM eleves e
    JOIN inscriptions i ON e.id_eleve = i.id_eleve
    JOIN classes c ON i.id_classe = c.id_classe
    JOIN niveaux nv ON c.id_niveau = nv.id_niveau
    JOIN matieres_classes mc ON c.id_classe = mc.id_classe
    WHERE mc.id_enseignant = ? 
    AND e.statut = 'ACTIF'
    $cycle_condition
");
$stmt->execute($params);
$stats['eleves'] = $stmt->fetch()['total'] ?? 0;

// Nombre de matières
if($cycle_enseignant == 'primaire' || $cycle_enseignant == 'college') {
    $stmt = $pdo->prepare("
        SELECT COUNT(DISTINCT mc.id_matiere) as total 
        FROM matieres_classes mc
        JOIN classes c ON mc.id_classe = c.id_classe
        JOIN niveaux nv ON c.id_niveau = nv.id_niveau
        WHERE mc.id_enseignant = ? $cycle_condition
    ");
    $stmt->execute($params);
    $stats['matieres'] = $stmt->fetch()['total'] ?? 0;
} else {
    $stats['matieres'] = 0;
}

// Nombre de messages non lus
$stmt = $pdo->prepare("
    SELECT COUNT(*) as total 
    FROM messages 
    WHERE id_destinataire = ? AND lu = 0
");
$stmt->execute([$user_id]);
$stats['messages_non_lus'] = $stmt->fetch()['total'] ?? 0;

// Nombre d'évaluations
if($cycle_enseignant == 'creche' || $cycle_enseignant == 'prescolaire') {
    $label_stats = 'observations';
} else {
    $label_stats = 'notes';
}

$stmt = $pdo->prepare("
    SELECT COUNT(*) as total
    FROM evaluations ev
    JOIN matieres m ON ev.id_matiere = m.id_matiere
    JOIN classes c ON ev.id_classe = c.id_classe
    JOIN niveaux nv ON c.id_niveau = nv.id_niveau
    WHERE ev.id_classe IN (
        SELECT DISTINCT id_classe FROM matieres_classes WHERE id_enseignant = ?
    )
    $cycle_condition
");
$stmt->execute($params);
$stats['evaluations'] = $stmt->fetch()['total'] ?? 0;

// Dernières activités
$stmt = $pdo->prepare("
    SELECT n.*, e.nom, e.prenom, m.libelle as matiere, nv.libelle as niveau_libelle,
           ev.note_sur, ev.libelle AS eval_libelle, ev.date_evaluation AS eval_date
    FROM notes n
    JOIN eleves e ON n.id_eleve = e.id_eleve
    JOIN evaluations ev ON n.id_evaluation = ev.id_evaluation
    JOIN matieres m ON ev.id_matiere = m.id_matiere
    JOIN classes c ON ev.id_classe = c.id_classe
    JOIN niveaux nv ON c.id_niveau = nv.id_niveau
    WHERE ev.id_classe IN (
        SELECT DISTINCT id_classe FROM matieres_classes WHERE id_enseignant = ?
    )
    $cycle_condition
    AND ev.archive = 0
    ORDER BY n.id_note DESC
    LIMIT 5
");
$stmt->execute($params);
$dernieres_activites = $stmt->fetchAll();

// Prochains cours/activités
$stmt = $pdo->prepare("
    SELECT ev.*, m.libelle as matiere, c.libelle as classe
    FROM evaluations ev
    JOIN matieres m ON ev.id_matiere = m.id_matiere
    JOIN classes c ON ev.id_classe = c.id_classe
    JOIN niveaux nv ON c.id_niveau = nv.id_niveau
    WHERE ev.id_classe IN (
        SELECT DISTINCT id_classe FROM matieres_classes WHERE id_enseignant = ?
    )
    $cycle_condition
    AND ev.date_evaluation >= CURDATE()
    ORDER BY ev.date_evaluation ASC
    LIMIT 5
");
$stmt->execute($params);
$prochains_activites = $stmt->fetchAll();

// Messages non lus
$stmt = $pdo->prepare("
    SELECT m.*, u.nom, u.prenom, r.nom_role
    FROM messages m
    JOIN utilisateurs u ON m.id_parent = u.id_utilisateur
    JOIN roles r ON u.id_role = r.id_role
    WHERE m.id_destinataire = ? AND m.lu = 0
    ORDER BY m.date_envoi DESC
    LIMIT 5
");
$stmt->execute([$user_id]);
$messages_non_lus_liste = $stmt->fetchAll();

// Année scolaire active
$stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1");
$annee_active = $stmt->fetch();



// Fonctions utilitaires
function hexToRgb($hex) {
    $hex = str_replace('#', '', $hex);
    $r = hexdec(substr($hex, 0, 2));
    $g = hexdec(substr($hex, 2, 2));
    $b = hexdec(substr($hex, 4, 2));
    return "$r, $g, $b";
}

function getMoisLibelle($mois) {
    $mois_liste = [
        1 => 'Janvier', 2 => 'Février', 3 => 'Mars', 4 => 'Avril',
        5 => 'Mai', 6 => 'Juin', 7 => 'Juillet', 8 => 'Août',
        9 => 'Septembre', 10 => 'Octobre', 11 => 'Novembre', 12 => 'Décembre'
    ];
    return $mois_liste[$mois] ?? $mois;
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tableau de bord Enseignant - <?= htmlspecialchars($cycle_libelle) ?> - Centre Scolaire Henri Asnath</title>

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
                   style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                    <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
                </a>

                <a href="admin_messagerie.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-envelope" style="width: 20px; text-align: center;"></i>
                    <span class="flex-grow-1">Messagerie</span>
                    <?php if(($stats['messages_non_lus'] ?? 0) > 0): ?>
                        <span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;">
                            <?= (int)$stats['messages_non_lus'] ?>
                        </span>
                    <?php endif; ?>
                </a>

                <p class="text-uppercase fw-bold mb-2 px-2 mt-4"
                   style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                    Gestion <?= htmlspecialchars($cycle_libelle) ?>
                </p>

                <a href="mes_eleves.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-users" style="width: 20px; text-align: center;"></i>
                    Mes <?= $cycle_enseignant == 'creche' ? 'enfants' : 'élèves' ?>
                </a>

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

                <a href="gestion_chapitres.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-book-open" style="width: 20px; text-align: center;"></i> Mes chapitres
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
               style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
            </a>

            <a href="admin_messagerie.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-envelope" style="width: 20px; text-align: center;"></i>
                <span class="flex-grow-1">Messagerie</span>
                <?php if(($stats['messages_non_lus'] ?? 0) > 0): ?>
                    <span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;">
                        <?= (int)$stats['messages_non_lus'] ?>
                    </span>
                <?php endif; ?>
            </a>

            <p class="text-uppercase fw-bold mb-2 px-2 mt-4"
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                Gestion <?= htmlspecialchars($cycle_libelle) ?>
            </p>

            <a href="mes_eleves.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-users" style="width: 20px; text-align: center;"></i>
                Mes <?= $cycle_enseignant == 'creche' ? 'enfants' : 'élèves' ?>
            </a>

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

            <a href="gestion_chapitres.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-book-open" style="width: 20px; text-align: center;"></i> Mes chapitres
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
                            <i class="fas <?= htmlspecialchars($cycle_icone) ?> me-2" style="color: #D4AF37;"></i>
                            Tableau de bord <?= htmlspecialchars($cycle_libelle) ?>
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

            <!-- ===== BADGE CYCLE ===== -->
            <div class="mb-4">
                <span class="badge rounded-pill fw-semibold d-inline-flex align-items-center gap-2"
                      style="background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 0.85rem; padding: 10px 20px;">
                    <i class="fas <?= htmlspecialchars($cycle_icone) ?>"></i>
                    Cycle <?= htmlspecialchars($cycle_libelle) ?>
                    <?php if($niveau_libelle): ?>
                    <span class="text-secondary fw-normal ms-2" style="font-size: 0.8rem;">
                        <i class="fas fa-layer-group me-1"></i><?= htmlspecialchars($niveau_libelle) ?>
                    </span>
                    <?php endif; ?>
                </span>
            </div>

            <!-- ============================================================ -->
            <!-- ===== STATISTIQUES ===== -->
            <!-- ============================================================ -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-md-4 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 1.3rem;">
                                <i class="fas fa-users"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;">
                            <?= (int)($stats['eleves'] ?? 0) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">
                            <?= $cycle_enseignant == 'creche' ? 'Enfants' : 'Élèves' ?>
                        </div>
                    </div>
                </div>

                <div class="col-6 col-md-4 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.3rem;">
                                <i class="fas fa-school"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #059669; letter-spacing: -0.5px;">
                            <?= (int)($stats['classes'] ?? 0) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Classes</div>
                    </div>
                </div>

                <?php if($cycle_enseignant == 'primaire' || $cycle_enseignant == 'college'): ?>
                <div class="col-6 col-md-4 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(245, 158, 11, 0.12); color: #D97706; font-size: 1.3rem;">
                                <i class="fas fa-book"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #D97706; letter-spacing: -0.5px;">
                            <?= (int)($stats['matieres'] ?? 0) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Matières</div>
                    </div>
                </div>
                <?php endif; ?>

                <div class="col-6 col-md-4 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(139, 92, 246, 0.12); color: #7C3AED; font-size: 1.3rem;">
                                <i class="fas fa-<?= $cycle_enseignant == 'creche' || $cycle_enseignant == 'prescolaire' ? 'star' : 'clipboard-check' ?>"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #7C3AED; letter-spacing: -0.5px;">
                            <?= (int)($stats['evaluations'] ?? 0) ?>
                        </div>
                        <div class="small text-secondary fw-semibold"><?= ucfirst($label_stats) ?></div>
                    </div>
                </div>

                <div class="col-6 col-md-4 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(220, 38, 38, 0.12); color: #DC2626; font-size: 1.3rem;">
                                <i class="fas fa-envelope"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #DC2626; letter-spacing: -0.5px;">
                            <?= (int)($stats['messages_non_lus'] ?? 0) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Messages non lus</div>
                    </div>
                </div>
            </div>

            <!-- ============================================================ -->
            <!-- ===== WIDGETS ===== -->
            <!-- ============================================================ -->
            <div class="row g-4 mb-4">
                <!-- Prochaines évaluations/activités -->
                <div class="col-lg-6">
                    <div class="card border-0 rounded-4 shadow-sm h-100">
                        <div class="card-body p-4">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h6 class="fw-bold mb-0" style="color: #0A2540;">
                                    <i class="fas fa-calendar-alt me-2" style="color: #D4AF37;"></i>
                                    Prochaines <?= $cycle_enseignant == 'creche' || $cycle_enseignant == 'prescolaire' ? 'activités' : 'évaluations' ?>
                                </h6>
                                <a href="#" class="text-decoration-none fw-semibold small" style="color: #0A2540;">
                                    Voir tout <i class="fas fa-arrow-right ms-1"></i>
                                </a>
                            </div>

                            <?php if(count($prochains_activites) > 0): ?>
                                <?php foreach($prochains_activites as $activite): ?>
                                    <div class="d-flex align-items-center py-2 border-bottom" style="border-color: #F1F5F9 !important;">
                                        <div class="d-flex align-items-center justify-content-center rounded-circle me-3 flex-shrink-0"
                                             style="width: 36px; height: 36px; background: rgba(212, 175, 55, 0.15); color: #B8941F;">
                                            <i class="fas fa-calendar-check" style="font-size: 0.85rem;"></i>
                                        </div>
                                        <div class="flex-grow-1 min-w-0">
                                            <div class="fw-semibold" style="color: #0A2540; font-size: 0.9rem;">
                                                <?= htmlspecialchars($activite['matiere']) ?>
                                                <span class="text-secondary mx-1">·</span>
                                                <?= htmlspecialchars($activite['classe']) ?>
                                            </div>
                                            <div class="small text-secondary">
                                                <i class="far fa-calendar-alt me-1"></i>
                                                <?= date('d/m/Y', strtotime($activite['date_evaluation'])) ?>
                                                <span class="badge rounded-pill ms-1 fw-semibold"
                                                      style="background: #DBEAFE; color: #1E40AF; font-size: 0.6rem; padding: 3px 8px;">
                                                    <?= htmlspecialchars($activite['libelle']) ?>
                                                </span>
                                            </div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <div class="text-center py-4 text-secondary">
                                    <i class="fas fa-calendar-check" style="font-size: 2rem; color: #CBD5E1;"></i>
                                    <p class="mt-2 mb-0 small fw-semibold">
                                        Aucune <?= $cycle_enseignant == 'creche' || $cycle_enseignant == 'prescolaire' ? 'activité' : 'évaluation' ?> à venir
                                    </p>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Messages récents -->
                <div class="col-lg-6">
                    <div class="card border-0 rounded-4 shadow-sm h-100">
                        <div class="card-body p-4">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h6 class="fw-bold mb-0" style="color: #0A2540;">
                                    <i class="fas fa-envelope me-2" style="color: #D4AF37;"></i>
                                    Messages récents
                                </h6>
                                <a href="admin_messagerie.php" class="text-decoration-none fw-semibold small" style="color: #0A2540;">
                                    Voir tout <i class="fas fa-arrow-right ms-1"></i>
                                </a>
                            </div>

                            <?php if(count($messages_non_lus_liste) > 0): ?>
                                <?php foreach($messages_non_lus_liste as $msg): ?>
                                    <div class="d-flex align-items-center py-2 border-bottom" style="border-color: #F1F5F9 !important;">
                                        <div class="d-flex align-items-center justify-content-center rounded-circle me-3 flex-shrink-0"
                                             style="width: 36px; height: 36px; background: #FEE2E2; color: #DC2626;">
                                            <i class="fas fa-envelope" style="font-size: 0.85rem;"></i>
                                        </div>
                                        <div class="flex-grow-1 min-w-0">
                                            <div class="fw-semibold" style="color: #0A2540; font-size: 0.9rem;">
                                                <?= htmlspecialchars($msg['prenom'] . ' ' . $msg['nom']) ?>
                                                <span class="text-secondary mx-1">·</span>
                                                <span class="small text-secondary"><?= htmlspecialchars($msg['nom_role']) ?></span>
                                            </div>
                                            <div class="small text-secondary">
                                                <?= date('d/m/Y H:i', strtotime($msg['date_envoi'])) ?>
                                                <span class="badge rounded-pill ms-1 fw-semibold"
                                                      style="background: #FEE2E2; color: #991B1B; font-size: 0.6rem; padding: 3px 8px;">
                                                    Non lu
                                                </span>
                                            </div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <div class="text-center py-4 text-secondary">
                                    <i class="fas fa-inbox" style="font-size: 2rem; color: #CBD5E1;"></i>
                                    <p class="mt-2 mb-0 small fw-semibold">Aucun nouveau message</p>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ============================================================ -->
            <!-- ===== DERNIÈRES ACTIVITÉS ===== -->
            <!-- ============================================================ -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-<?= $cycle_enseignant == 'creche' || $cycle_enseignant == 'prescolaire' ? 'star' : 'clipboard-list' ?> me-2" style="color: #D4AF37;"></i>
                            Dernières <?= $label_stats ?>
                        </h6>
                        
                    </div>

                    <?php if(count($dernieres_activites) > 0): ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">
                                            <?= $cycle_enseignant == 'creche' ? 'Enfant' : 'Élève' ?>
                                        </th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">
                                            <?= $cycle_enseignant == 'creche' || $cycle_enseignant == 'prescolaire' ? 'Activité' : 'Matière' ?>
                                        </th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">
                                            <?= $cycle_enseignant == 'creche' || $cycle_enseignant == 'prescolaire' ? 'Observation' : 'Note' ?>
                                        </th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">
                                            Date
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach($dernieres_activites as $activite): 
                                        $note_sur = (float)($activite['note_sur'] ?? 20);
                                        $note = (float)$activite['note'];
                                        $pourcentage = $note_sur > 0 ? ($note / $note_sur) * 100 : 0;
                                        $note_sur_aff = rtrim(rtrim(number_format($note_sur, 2, '.', ''), '0'), '.');
                                        $note_aff = rtrim(rtrim(number_format($note, 2, '.', ''), '0'), '.');
                                    ?>
                                    <tr>
                                        <td>
                                            <strong style="color: #0A2540;">
                                                <?= htmlspecialchars($activite['prenom'] . ' ' . $activite['nom']) ?>
                                            </strong>
                                        </td>
                                        <td>
                                            <span style="color: #0A2540; font-weight: 500;">
                                                <?= htmlspecialchars($activite['matiere']) ?>
                                            </span>
                                            <?php if(!empty($activite['eval_libelle'])): ?>
                                                <br><small class="text-secondary"><?= htmlspecialchars($activite['eval_libelle']) ?></small>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if($cycle_enseignant == 'creche' || $cycle_enseignant == 'prescolaire'): ?>
                                                <span class="badge rounded-pill fw-semibold <?= $note >= 10 ? '' : '' ?>"
                                                      style="background: <?= $note >= 10 ? '#DCFCE7' : '#FEF3C7' ?>; color: <?= $note >= 10 ? '#166534' : '#92400E' ?>; font-size: 0.7rem; padding: 5px 12px;">
                                                    <?= $note >= 10 ? 'Acquis' : 'En cours' ?>
                                                </span>
                                            <?php else: ?>
                                                <span class="badge rounded-pill fw-semibold"
                                                      style="background: <?= $pourcentage >= 50 ? '#DCFCE7' : '#FEE2E2' ?>; color: <?= $pourcentage >= 50 ? '#166534' : '#991B1B' ?>; font-size: 0.7rem; padding: 5px 12px;">
                                                    <?= $note_aff ?>/<?= $note_sur_aff ?>
                                                </span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-secondary small">
                                            <?= date('d/m/Y', strtotime($activite['eval_date'] ?? 'now')) ?>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <div class="text-center py-4 text-secondary">
                            <i class="fas fa-<?= $cycle_enseignant == 'creche' || $cycle_enseignant == 'prescolaire' ? 'star' : 'clipboard-list' ?>" style="font-size: 2rem; color: #CBD5E1;"></i>
                            <p class="mt-2 mb-0 small fw-semibold">Aucune <?= $label_stats ?> récente</p>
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