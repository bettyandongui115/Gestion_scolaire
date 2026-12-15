<?php
// parent_dashboard.php - Tableau de bord Parent
session_start();

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Vérifier si l'utilisateur est connecté
if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';
require_once 'bulletins_fonctions.php';

// ===== VÉRIFICATION PARENT =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$user_id = (int) ($_SESSION['parent_id'] ?? $_SESSION['user_id']);

if($user_id <= 0 || ($type_utilisateur !== 'parent' && ($_SESSION['role_nom'] ?? '') !== 'PARENT')) {
    header('Location: acces_refuse.php');
    exit;
}

// Récupérer les informations du parent
$stmt = $pdo->prepare("
    SELECT pt.*, r.nom_role
    FROM parents_tuteurs pt
    LEFT JOIN roles r ON pt.id_role = r.id_role
    WHERE pt.id_parent = ?
");
$stmt->execute([$user_id]);
$parent = $stmt->fetch();

if(!$parent) {
    header('Location: logout.php');
    exit;
}

$_SESSION['user_id'] = (int) $parent['id_parent'];
$_SESSION['parent_id'] = (int) $parent['id_parent'];
$_SESSION['type_utilisateur'] = 'parent';

$_SESSION['nom'] = $parent['nom'];
$_SESSION['prenom'] = $parent['prenom'];
$_SESSION['email'] = $parent['email'];
$_SESSION['role_nom'] = $parent['nom_role'] ?? 'PARENT';

// ===== RÉCUPÉRER LES ENFANTS DU PARENT =====
$enfants = [];

$stmt = $pdo->query("SELECT id_annee FROM annees_scolaires WHERE active = 1 LIMIT 1");
$annee_active_data = $stmt->fetch();
$annee_active_id = $annee_active_data ? $annee_active_data['id_annee'] : null;

if ($annee_active_id) {
    $stmt = $pdo->prepare("
        SELECT e.*, 
               COALESCE(i.id_classe, e.id_classe) AS id_classe, 
               i.id_annee,
               c.libelle as classe
        FROM eleves e
        JOIN eleves_parents ep ON e.id_eleve = ep.id_eleve
        LEFT JOIN inscriptions i ON e.id_eleve = i.id_eleve AND i.id_annee = ?
        LEFT JOIN classes c ON c.id_classe = COALESCE(i.id_classe, e.id_classe)
        WHERE ep.id_parent = ?
          AND e.statut = 'ACTIF'
          AND (c.statut = 'ACTIVE' OR c.statut IS NULL)
        ORDER BY e.nom, e.prenom
    ");
    $stmt->execute([$annee_active_id, $user_id]);
    $enfants = $stmt->fetchAll();
}

if (empty($enfants)) {
    $stmt = $pdo->prepare("
        SELECT e.*, 
               COALESCE(i.id_classe, e.id_classe) AS id_classe, 
               i.id_annee,
               c.libelle as classe
        FROM eleves e
        JOIN eleves_parents ep ON e.id_eleve = ep.id_eleve
        LEFT JOIN inscriptions i ON e.id_eleve = i.id_eleve
        LEFT JOIN classes c ON c.id_classe = COALESCE(i.id_classe, e.id_classe)
        WHERE ep.id_parent = ?
          AND e.statut = 'ACTIF'
          AND (c.statut = 'ACTIVE' OR c.statut IS NULL)
        ORDER BY e.nom, e.prenom
    ");
    $stmt->execute([$user_id]);
    $enfants = $stmt->fetchAll();
}

// ===== DÉTECTER LE CYCLE DE CHAQUE ENFANT =====
$cycle_par_enfant = [];
foreach ($enfants as $enfant) {
    if (!empty($enfant['id_classe'])) {
        try {
            $cycle_par_enfant[(int)$enfant['id_eleve']] = detecterCycleClasse($pdo, (int)$enfant['id_classe']);
        } catch (Exception $e) {
            $cycle_par_enfant[(int)$enfant['id_eleve']] = null;
        }
    } else {
        $cycle_par_enfant[(int)$enfant['id_eleve']] = null;
    }
}

// ===== RÉCUPÉRER LES NOTES DES ENFANTS =====
$notes_enfants = [];
foreach($enfants as $enfant) {
    try {
        $stmt = $pdo->prepare("
            SELECT n.*, 
                   ev.libelle as evaluation, 
                   ev.note_sur as note_sur,
                   m.libelle as matiere, 
                   ev.date_evaluation
            FROM notes n
            JOIN evaluations ev ON n.id_evaluation = ev.id_evaluation
            JOIN matieres m ON ev.id_matiere = m.id_matiere
            WHERE n.id_eleve = ? 
            ORDER BY ev.date_evaluation DESC
            LIMIT 10
        ");
        $stmt->execute([$enfant['id_eleve']]);
        $notes_enfants[$enfant['id_eleve']] = $stmt->fetchAll();
    } catch (PDOException $e) {
        error_log('Erreur récupération notes: ' . $e->getMessage());
        $notes_enfants[$enfant['id_eleve']] = [];
    }
}

// ===== RÉCUPÉRER LES ANNONCES =====
$idsClasses = array_values(array_unique(array_filter(array_column($enfants, 'id_classe'))));

try {
    if (!empty($idsClasses)) {
        $in = implode(',', array_fill(0, count($idsClasses), '?'));
        $stmt = $pdo->prepare("
            SELECT * FROM annonces
            WHERE id_classe IS NULL OR id_classe IN ($in)
            ORDER BY date_publication DESC
            LIMIT 5
        ");
        $stmt->execute($idsClasses);
    } else {
        $stmt = $pdo->prepare("
            SELECT * FROM annonces
            WHERE id_classe IS NULL
            ORDER BY date_publication DESC
            LIMIT 5
        ");
        $stmt->execute();
    }
    $annonces = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log('Erreur récupération annonces: ' . $e->getMessage());
    $annonces = [];
}

// ===== MESSAGES DE LA DIRECTION =====
try {
    $stmt = $pdo->prepare("
        SELECT m.*, 
               CASE 
                   WHEN m.type_expediteur = 'utilisateur' THEN u.nom 
                   WHEN m.type_expediteur = 'personnel' THEN p.nom 
                   ELSE 'Système'
               END as expediteur_nom,
               CASE 
                   WHEN m.type_expediteur = 'utilisateur' THEN u.prenom 
                   WHEN m.type_expediteur = 'personnel' THEN p.prenom 
                   ELSE 'Système'
               END as expediteur_prenom,
               r.nom_role
        FROM messages m
        LEFT JOIN utilisateurs u ON m.id_parent = u.id_utilisateur AND m.type_expediteur = 'utilisateur'
        LEFT JOIN personnel_administratif p ON m.id_parent = p.id_personnel AND m.type_expediteur = 'personnel'
        LEFT JOIN roles r ON u.id_role = r.id_role OR p.id_role = r.id_role
        WHERE m.id_destinataire = ? 
        AND m.type_destinataire = 'parent_tuteur'
        AND m.lu = 0
        ORDER BY m.date_envoi DESC
        LIMIT 5
    ");
    $stmt->execute([$user_id]);
    $messages_direction = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log('Erreur récupération messages: ' . $e->getMessage());
    $messages_direction = [];
}

// ===== STATISTIQUES =====
$stats = [
    'enfants' => count($enfants),
    'messages_non_lus' => count($messages_direction),
    'annonces' => count($annonces)
];

// ===== CALCUL DE LA MOYENNE GÉNÉRALE PAR ENFANT =====
foreach($enfants as $key => $enfant) {
    $idEleve = (int)$enfant['id_eleve'];
    $cycle = $cycle_par_enfant[$idEleve] ?? null;

    $baseMoyenne = ($cycle === 'PRIMAIRE') ? 10 : 20;

    try {
        if ($cycle === 'PRIMAIRE') {
            $stmt = $pdo->prepare("
                SELECT 
                    SUM(n.note) AS total_obtenu,
                    SUM(ev.note_sur) AS total_max
                FROM notes n
                JOIN evaluations ev ON n.id_evaluation = ev.id_evaluation
                WHERE n.id_eleve = ?
                  AND ev.statut = 'VALIDE'
            ");
            $stmt->execute([$idEleve]);
            $row = $stmt->fetch();
            $total_obtenu = (float)($row['total_obtenu'] ?? 0);
            $total_max    = (float)($row['total_max'] ?? 0);

            $moyenne = ($total_max > 0) ? round($total_obtenu / $total_max * 10, 2) : 0;
        } else {
            $stmt = $pdo->prepare("
                SELECT 
                    ROUND(AVG(CASE 
                        WHEN ev.note_sur > 0 THEN n.note / ev.note_sur * 20 
                        ELSE n.note 
                    END), 2) AS moyenne
                FROM notes n
                JOIN evaluations ev ON n.id_evaluation = ev.id_evaluation
                WHERE n.id_eleve = ?
                  AND ev.statut = 'VALIDE'
            ");
            $stmt->execute([$idEleve]);
            $moyenne = (float)($stmt->fetch()['moyenne'] ?? 0);
        }

        $enfants[$key]['moyenne_generale'] = $moyenne;
        $enfants[$key]['base_moyenne'] = $baseMoyenne;
    } catch (PDOException $e) {
        error_log('Erreur calcul moyenne: ' . $e->getMessage());
        $enfants[$key]['moyenne_generale'] = 0;
        $enfants[$key]['base_moyenne'] = $baseMoyenne;
    }
}

// Année scolaire active
$stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1");
$annee_active = $stmt->fetch();

// ===== MOYENNE FAMILIALE =====
$moyenne_familiale = 0;
if(count($enfants) > 0) {
    $totalSur10 = 0;
    $nbEnfantsAvecMoyenne = 0;
    foreach($enfants as $enfant) {
        $moy = (float)($enfant['moyenne_generale'] ?? 0);
        $base = (int)($enfant['base_moyenne'] ?? 20);
        if ($base > 0) {
            $totalSur10 += ($moy / $base) * 10;
            $nbEnfantsAvecMoyenne++;
        }
    }
    if ($nbEnfantsAvecMoyenne > 0) {
        $moyenne_familiale = round($totalSur10 / $nbEnfantsAvecMoyenne, 2);
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tableau de bord Parent - Centre Scolaire Henri Asnath</title>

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
                <a href="parent_dashboard.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                    <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
                </a>

                <p class="text-uppercase fw-bold mb-2 px-2 mt-4"
                   style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                    Mes enfants
                </p>
                <?php foreach($enfants as $enfant): ?>
                <a href="parent_suivi_enfant.php?id_eleve=<?= (int)$enfant['id_eleve'] ?>"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-user-graduate" style="width: 20px; text-align: center;"></i>
                    <?= htmlspecialchars($enfant['prenom']) ?>
                </a>
                <?php endforeach; ?>

                <a href="parent_bulletins.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-file-alt" style="width: 20px; text-align: center;"></i> Bulletins
                </a>

                <p class="text-uppercase fw-bold mb-2 px-2 mt-4"
                   style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                    Communication
                </p>
                <a href="parent_messagerie.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-envelope" style="width: 20px; text-align: center;"></i>
                    <span class="flex-grow-1">Messagerie Direction</span>
                    <?php if($stats['messages_non_lus'] > 0): ?>
                        <span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;">
                            <?= (int)$stats['messages_non_lus'] ?>
                        </span>
                    <?php endif; ?>
                </a>

                <p class="text-uppercase fw-bold mb-2 px-2 mt-4"
                   style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                    Informations
                </p>
                <a href="parent_annonces.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-bullhorn" style="width: 20px; text-align: center;"></i> Annonces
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
                    <?= strtoupper(substr($parent['prenom'] ?? 'A', 0, 1) . substr($parent['nom'] ?? 'U', 0, 1)) ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= htmlspecialchars(($parent['prenom'] ?? '') . ' ' . ($parent['nom'] ?? 'Parent')) ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        Parent
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <p class="text-uppercase fw-bold mb-2 px-2 mt-2"
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                Menu principal
            </p>

            <a href="parent_dashboard.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
            </a>

            <p class="text-uppercase fw-bold mb-2 px-2 mt-4"
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                Mes enfants
            </p>

            <?php foreach($enfants as $enfant): ?>
            <a href="parent_suivi_enfant.php?id_eleve=<?= (int)$enfant['id_eleve'] ?>"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-user-graduate" style="width: 20px; text-align: center;"></i>
                <?= htmlspecialchars($enfant['prenom']) ?>
            </a>
            <?php endforeach; ?>

            <a href="parent_bulletins.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-file-alt" style="width: 20px; text-align: center;"></i> Bulletins
            </a>

            <p class="text-uppercase fw-bold mb-2 px-2 mt-4"
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                Communication
            </p>

            <a href="parent_messagerie.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-envelope" style="width: 20px; text-align: center;"></i>
                <span class="flex-grow-1">Messagerie Direction</span>
                <?php if($stats['messages_non_lus'] > 0): ?>
                    <span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;">
                        <?= (int)$stats['messages_non_lus'] ?>
                    </span>
                <?php endif; ?>
            </a>

            <p class="text-uppercase fw-bold mb-2 px-2 mt-4"
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                Informations
            </p>

            <a href="parent_annonces.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-bullhorn" style="width: 20px; text-align: center;"></i> Annonces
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
                            <i class="fas fa-home me-2" style="color: #D4AF37;"></i>
                            Tableau de bord Parent
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-calendar-alt me-1" style="color: #D4AF37;"></i>
                            <?php
                            $jours_fr = ['Sunday'=>'Dimanche','Monday'=>'Lundi','Tuesday'=>'Mardi','Wednesday'=>'Mercredi','Thursday'=>'Jeudi','Friday'=>'Vendredi','Saturday'=>'Samedi'];
                            $mois_fr  = ['January'=>'Janvier','February'=>'Février','March'=>'Mars','April'=>'Avril','May'=>'Mai','June'=>'Juin','July'=>'Juillet','August'=>'Août','September'=>'Septembre','October'=>'Octobre','November'=>'Novembre','December'=>'Décembre'];
                            echo $jours_fr[date('l')] . ' ' . date('d') . ' ' . $mois_fr[date('F')] . ' ' . date('Y');
                            ?>
                            <?php if($annee_active): ?>
                            <span class="badge rounded-pill ms-2 fw-semibold"
                                  style="background: rgba(10, 37, 64, 0.08); color: #0A2540;">
                                <span class="d-inline-block rounded-circle me-1" style="width:6px; height:6px; background:#10B981;"></span>
                                <?= htmlspecialchars($annee_active['libelle']) ?>
                            </span>
                            <?php endif; ?>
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

            <!-- ===== STATISTIQUES ===== -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-md-4 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 1.3rem;">
                                <i class="fas fa-child"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;">
                            <?= (int)$stats['enfants'] ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Enfants scolarisés</div>
                    </div>
                </div>

                <div class="col-6 col-md-4 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.3rem;">
                                <i class="fas fa-chart-line"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #059669; letter-spacing: -0.5px;">
                            <?= rtrim(rtrim(number_format((float)$moyenne_familiale, 2, '.', ''), '0'), '.') ?>/10
                        </div>
                        <div class="small text-secondary fw-semibold">Moyenne familiale</div>
                    </div>
                </div>

                <div class="col-6 col-md-4 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(59, 130, 246, 0.12); color: #2563EB; font-size: 1.3rem;">
                                <i class="fas fa-bullhorn"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #2563EB; letter-spacing: -0.5px;">
                            <?= (int)$stats['annonces'] ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Annonces</div>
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
                            <?= (int)$stats['messages_non_lus'] ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Messages Direction</div>
                    </div>
                </div>
            </div>

            <!-- ===== WIDGETS ===== -->
            <div class="row g-4 mb-4">
                <!-- Messages de la Direction -->
                <div class="col-lg-6" id="messagerie">
                    <div class="card border-0 rounded-4 shadow-sm h-100">
                        <div class="card-body p-4">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h6 class="fw-bold mb-0" style="color: #0A2540;">
                                    <i class="fas fa-envelope me-2" style="color: #D4AF37;"></i>
                                    Messages de la Direction
                                </h6>
                                <a href="parent_messagerie.php" class="text-decoration-none fw-semibold small" style="color: #0A2540;">
                                    Voir tout <i class="fas fa-arrow-right ms-1"></i>
                                </a>
                            </div>

                            <?php if(count($messages_direction) > 0): ?>
                                <?php foreach($messages_direction as $msg): ?>
                                <div class="d-flex align-items-center py-2 border-bottom" style="border-color: #F1F5F9 !important;">
                                    <div class="d-flex align-items-center justify-content-center rounded-circle me-3 flex-shrink-0"
                                         style="width: 36px; height: 36px; background: rgba(212, 175, 55, 0.15); color: #B8941F;">
                                        <i class="fas fa-envelope" style="font-size: 0.85rem;"></i>
                                    </div>
                                    <div class="flex-grow-1 min-w-0">
                                        <div class="fw-semibold" style="color: #0A2540; font-size: 0.9rem;">
                                            <?= htmlspecialchars($msg['expediteur_prenom'] . ' ' . $msg['expediteur_nom']) ?>
                                            <span class="text-secondary mx-1">·</span>
                                            <span class="small text-secondary"><?= htmlspecialchars($msg['nom_role'] ?? 'Direction') ?></span>
                                        </div>
                                        <div class="small text-secondary">
                                            <?= date('d/m/Y H:i', strtotime($msg['date_envoi'])) ?>
                                            <span class="badge rounded-pill ms-1 fw-semibold"
                                                  style="background: #DBEAFE; color: #1E40AF; font-size: 0.6rem; padding: 3px 8px;">
                                                Non lu
                                            </span>
                                        </div>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <div class="text-center py-4 text-secondary">
                                    <i class="fas fa-inbox" style="font-size: 2rem; color: #CBD5E1;"></i>
                                    <p class="mt-2 mb-0 small fw-semibold">Aucun message de la Direction</p>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Annonces -->
                <div class="col-lg-6" id="annonces">
                    <div class="card border-0 rounded-4 shadow-sm h-100">
                        <div class="card-body p-4">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h6 class="fw-bold mb-0" style="color: #0A2540;">
                                    <i class="fas fa-bullhorn me-2" style="color: #D4AF37;"></i>
                                    Annonces
                                </h6>
                                <a href="parent_annonces.php" class="text-decoration-none fw-semibold small" style="color: #0A2540;">
                                    Voir tout <i class="fas fa-arrow-right ms-1"></i>
                                </a>
                            </div>

                            <?php if(count($annonces) > 0): ?>
                                <?php foreach($annonces as $annonce): ?>
                                <div class="d-flex align-items-center py-2 border-bottom" style="border-color: #F1F5F9 !important;">
                                    <div class="d-flex align-items-center justify-content-center rounded-circle me-3 flex-shrink-0"
                                         style="width: 36px; height: 36px; background: rgba(212, 175, 55, 0.15); color: #B8941F;">
                                        <i class="fas fa-bullhorn" style="font-size: 0.85rem;"></i>
                                    </div>
                                    <div class="flex-grow-1 min-w-0">
                                        <div class="fw-semibold" style="color: #0A2540; font-size: 0.9rem;">
                                            <?= htmlspecialchars($annonce['titre']) ?>
                                        </div>
                                        <div class="small text-secondary">
                                            <?= date('d/m/Y', strtotime($annonce['date_publication'])) ?>
                                        </div>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <div class="text-center py-4 text-secondary">
                                    <i class="fas fa-bullhorn" style="font-size: 2rem; color: #CBD5E1;"></i>
                                    <p class="mt-2 mb-0 small fw-semibold">Aucune annonce</p>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ===== RÉSULTATS DES ENFANTS ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-chart-bar me-2" style="color: #D4AF37;"></i>
                            Résultats scolaires de mes enfants
                        </h6>
                    </div>

                    <?php if(count($enfants) > 0): ?>
                        <?php foreach($enfants as $enfant): ?>
                        <div class="rounded-4 p-3 mb-3" id="enfant-<?= $enfant['id_eleve'] ?>"
                             style="background: #F8FAFC; border: 1px solid #E2E8F0;">
                            <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-3">
                                <div class="d-flex align-items-center gap-3">
                                    <div class="d-flex align-items-center justify-content-center rounded-circle flex-shrink-0 fw-bold"
                                         style="width: 48px; height: 48px; background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 1.1rem; border: 1px solid rgba(212, 175, 55, 0.3);">
                                        <?= strtoupper(substr($enfant['prenom'], 0, 1) . substr($enfant['nom'], 0, 1)) ?>
                                    </div>
                                    <div>
                                        <strong style="color: #0A2540; font-size: 1rem;">
                                            <?= htmlspecialchars($enfant['prenom'] . ' ' . $enfant['nom']) ?>
                                        </strong>
                                        <div class="small text-secondary">
                                            <i class="fas fa-school me-1"></i>
                                            <?= htmlspecialchars($enfant['classe'] ?? 'Classe non définie') ?>
                                        </div>
                                    </div>
                                </div>
                                <?php
                                    $baseAffichee = (int)($enfant['base_moyenne'] ?? 20);
                                    $moyAff = $enfant['moyenne_generale'] ?? null;
                                    $moyAffichee = ($moyAff !== null)
                                        ? rtrim(rtrim(number_format((float)$moyAff, 2, '.', ''), '0'), '.')
                                        : '--';
                                    // Couleur selon la moyenne
                                    $pourcentage = ($baseAffichee > 0) ? ($moyAff / $baseAffichee) * 100 : 0;
                                    if ($pourcentage >= 80) { $moyColor = ['#DCFCE7', '#166534']; }
                                    elseif ($pourcentage >= 70) { $moyColor = ['#DBEAFE', '#1E40AF']; }
                                    elseif ($pourcentage >= 50) { $moyColor = ['#FEF3C7', '#92400E']; }
                                    else { $moyColor = ['#FEE2E2', '#991B1B']; }
                                ?>
                                <div class="text-end">
                                    <div class="fw-black" style="font-size: 1.6rem; color: <?= $moyColor[1] ?>; letter-spacing: -0.5px;">
                                        <?= $moyAffichee ?>/<?= $baseAffichee ?>
                                    </div>
                                    <div class="small text-secondary fw-semibold">Moyenne générale</div>
                                </div>
                            </div>

                            <?php if(isset($notes_enfants[$enfant['id_eleve']]) && count($notes_enfants[$enfant['id_eleve']]) > 0): ?>
                            <div class="table-responsive">
                                <table class="table table-hover align-middle mb-0">
                                    <thead>
                                        <tr>
                                            <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Évaluation</th>
                                            <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Matière</th>
                                            <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Note</th>
                                            <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Date</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach($notes_enfants[$enfant['id_eleve']] as $note): 
                                            $noteSur = isset($note['note_sur']) && $note['note_sur'] > 0
                                                ? (float)$note['note_sur']
                                                : 20.0;

                                            $noteRameneeSur20 = ($noteSur > 0) ? ($note['note'] / $noteSur * 20) : 0;

                                            if ($noteRameneeSur20 >= 16) { $badgeColor = ['#DCFCE7', '#166534']; }
                                            elseif ($noteRameneeSur20 >= 12) { $badgeColor = ['#DBEAFE', '#1E40AF']; }
                                            elseif ($noteRameneeSur20 >= 10) { $badgeColor = ['#FEF3C7', '#92400E']; }
                                            else { $badgeColor = ['#FEE2E2', '#991B1B']; }

                                            $noteSurAffiche = rtrim(rtrim(number_format($noteSur, 2, '.', ''), '0'), '.');
                                            $noteAffichee = rtrim(rtrim(number_format((float)$note['note'], 2, '.', ''), '0'), '.');
                                        ?>
                                        <tr>
                                            <td class="small" style="color: #0A2540;"><?= htmlspecialchars($note['evaluation']) ?></td>
                                            <td class="small text-secondary"><?= htmlspecialchars($note['matiere']) ?></td>
                                            <td>
                                                <span class="badge rounded-pill fw-semibold"
                                                      style="background: <?= $badgeColor[0] ?>; color: <?= $badgeColor[1] ?>; font-size: 0.7rem; padding: 5px 12px;">
                                                    <?= $noteAffichee ?>/<?= $noteSurAffiche ?>
                                                </span>
                                            </td>
                                            <td class="small text-secondary"><?= date('d/m/Y', strtotime($note['date_evaluation'])) ?></td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <?php else: ?>
                            <div class="text-center py-3 text-secondary">
                                <i class="fas fa-clipboard-list" style="font-size: 1.5rem; color: #CBD5E1;"></i>
                                <p class="mt-2 mb-0 small fw-semibold">Aucune note disponible</p>
                            </div>
                            <?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="text-center py-4 text-secondary">
                            <i class="fas fa-users" style="font-size: 2rem; color: #CBD5E1;"></i>
                            <p class="mt-2 mb-0 small fw-semibold">Aucun enfant scolarisé</p>
                            <p class="mt-2 text-secondary" style="font-size:0.8rem;">
                                Parent ID: <?= $user_id ?>
                            </p>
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