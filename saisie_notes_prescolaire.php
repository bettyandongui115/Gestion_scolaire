<?php
// saisie_notes_prescolaire.php - Saisie des compétences Crèche / Préscolaire (V/J/R)
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

if (!function_exists('h')) {
    function h($v): string {
        return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    }
}
if (!function_exists('initiale')) {
    function initiale($s): string {
        $s = trim((string)$s);
        if ($s === '') return '';
        return function_exists('mb_substr')
            ? mb_strtoupper(mb_substr($s, 0, 1, 'UTF-8'), 'UTF-8')
            : strtoupper(substr($s, 0, 1));
    }
}

// Colonne id_periode sur evaluations_competences
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM evaluations_competences LIKE 'id_periode'");
    if (!$stmt->fetch()) {
        $pdo->exec("
            ALTER TABLE evaluations_competences
            ADD COLUMN id_periode INT(11) NULL AFTER id_competence,
            ADD INDEX fk_eval_comp_periode (id_periode)
        ");
    }
} catch (PDOException $e) {
    error_log('[saisie_notes_prescolaire] Vérification colonne id_periode : ' . $e->getMessage());
}

const TYPES_PERIODE_MATERNELLE = ['trimestriel'];

// Identification utilisateur
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom         = $_SESSION['role_nom'] ?? '';
$user_id          = (int)$_SESSION['user_id'];
$est_directeur_etudes = false;
$user = [];

$nom_role_trouve = null;
if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role FROM utilisateurs u
        JOIN roles r ON u.id_role = r.id_role
        WHERE u.id_utilisateur = ?
    ");
    $stmt->execute([$user_id]);
    $nom_role_trouve = $stmt->fetchColumn();
} elseif ($type_utilisateur === 'personnel') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role FROM personnel_administratif p
        JOIN roles r ON p.id_role = r.id_role
        WHERE p.id_personnel = ? AND p.actif = 1
    ");
    $stmt->execute([$user_id]);
    $nom_role_trouve = $stmt->fetchColumn();
}

if ($nom_role_trouve === 'DIRECTEUR_ETUDES') {
    $est_directeur_etudes = true;
    $role_nom = 'DIRECTEUR_ETUDES';
    if ($type_utilisateur === 'utilisateur') {
        $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ?");
    } else {
        $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ?");
    }
    $stmt->execute([$user_id]);
    $user = $stmt->fetch() ?: [];
}

$enseignant_data = null;
$id_enseignant = 0;

if ($type_utilisateur === 'enseignant') {
    $stmt = $pdo->prepare("SELECT * FROM enseignants WHERE id_enseignant = ?");
    $stmt->execute([$user_id]);
    $enseignant_data = $stmt->fetch();
    if (!$enseignant_data || $enseignant_data['actif'] != 1) {
        header('Location: logout.php');
        exit;
    }
    $id_enseignant = (int)$enseignant_data['id_enseignant'];
} elseif (!$est_directeur_etudes) {
    header('Location: acces_refuse.php');
    exit;
}

$user_prenom = $_SESSION['prenom'] ?? ($user['prenom'] ?? ($enseignant_data['prenom'] ?? ''));
$user_nom    = $_SESSION['nom']    ?? ($user['nom']    ?? ($enseignant_data['nom']    ?? ''));

$cycle_libelle = 'Crèche / Préscolaire';
$cycle_icone   = 'fa-child';

$stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1 ORDER BY id_annee DESC LIMIT 1");
$annee_active = $stmt->fetch();
$id_annee_active = $annee_active ? (int)$annee_active['id_annee'] : 0;

$periodes = [];
if ($id_annee_active > 0) {
    $placeholders = implode(',', array_fill(0, count(TYPES_PERIODE_MATERNELLE), '?'));
    $stmt = $pdo->prepare("
        SELECT id_periode, libelle, type, date_debut, date_fin
        FROM periodes
        WHERE id_annee = ? AND type IN ($placeholders)
        ORDER BY date_debut ASC, id_periode ASC
    ");
    $stmt->execute(array_merge([$id_annee_active], TYPES_PERIODE_MATERNELLE));
    $periodes = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// Classes accessibles
$classes = [];
$ids_classes_autorisees = [];

if ($est_directeur_etudes) {
    $stmt = $pdo->query("
        SELECT DISTINCT c.id_classe, c.libelle, n.libelle as niveau, n.id_niveau
        FROM classes c
        JOIN niveaux n ON c.id_niveau = n.id_niveau
        WHERE n.libelle LIKE '%CRÈCHE%' OR n.libelle LIKE '%CRECHE%'
           OR n.libelle LIKE '%PETITE%' OR n.libelle LIKE '%MOYENNE%' OR n.libelle LIKE '%GRANDE%'
           OR n.libelle LIKE '%PRÉSCOLAIRE%' OR n.libelle LIKE '%PRESCOLAIRE%'
        ORDER BY n.libelle, c.libelle
    ");
    $classes = $stmt->fetchAll();
} elseif ($type_utilisateur === 'enseignant') {
    $stmt = $pdo->prepare("
        SELECT DISTINCT c.id_classe, c.libelle, n.libelle as niveau, n.id_niveau
        FROM matieres_classes mc
        JOIN classes c ON mc.id_classe = c.id_classe
        JOIN niveaux n ON c.id_niveau = n.id_niveau
        WHERE mc.id_enseignant = ?
          AND (n.libelle LIKE '%CRÈCHE%' OR n.libelle LIKE '%CRECHE%'
            OR n.libelle LIKE '%PETITE%' OR n.libelle LIKE '%MOYENNE%' OR n.libelle LIKE '%GRANDE%'
            OR n.libelle LIKE '%PRÉSCOLAIRE%' OR n.libelle LIKE '%PRESCOLAIRE%')
        ORDER BY n.libelle, c.libelle
    ");
    $stmt->execute([$id_enseignant]);
    $classes = $stmt->fetchAll();
}

$ids_classes_autorisees = array_map('intval', array_column($classes, 'id_classe'));

if (!function_exists('peut_saisir_classe_maternelle')) {
    function peut_saisir_classe_maternelle(PDO $pdo, bool $est_de, int $id_enseignant, int $id_classe): bool {
        if ($est_de) return true;
        if ($id_enseignant <= 0 || $id_classe <= 0) return false;
        $stmt = $pdo->prepare("
            SELECT COUNT(*) FROM matieres_classes WHERE id_enseignant = ? AND id_classe = ?
        ");
        $stmt->execute([$id_enseignant, $id_classe]);
        return (int)$stmt->fetchColumn() > 0;
    }
}

$message = '';
$erreur  = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action     = $_POST['action'];
    $id_classe  = (int)($_POST['id_classe'] ?? 0);
    $id_periode = (int)($_POST['id_periode'] ?? 0);

    $classe_autorisee = in_array($id_classe, $ids_classes_autorisees, true)
        && peut_saisir_classe_maternelle($pdo, $est_directeur_etudes, $id_enseignant, $id_classe);

    // SAISIE DIRECTE (sans validation)
    if ($action === 'saisir_competences') {
        if (empty($id_classe) || empty($id_periode)) {
            $erreur = 'Veuillez sélectionner une classe et une période.';
        } elseif ($id_annee_active <= 0) {
            $erreur = 'Aucune année scolaire active.';
        } elseif (!$classe_autorisee) {
            $erreur = "Vous n'êtes pas autorisé à saisir pour cette classe.";
        } else {
            $placeholders = implode(',', array_fill(0, count(TYPES_PERIODE_MATERNELLE), '?'));
            $stmt = $pdo->prepare("
                SELECT id_periode, libelle FROM periodes
                WHERE id_periode = ? AND id_annee = ? AND type IN ($placeholders)
                LIMIT 1
            ");
            $stmt->execute(array_merge([$id_periode, $id_annee_active], TYPES_PERIODE_MATERNELLE));
            $periode_choisie = $stmt->fetch();

            if (!$periode_choisie) {
                $erreur = 'Période introuvable ou non autorisée.';
            } else {
                $stmt = $pdo->prepare("
                    SELECT e.id_eleve
                    FROM eleves e
                    JOIN inscriptions i ON e.id_eleve = i.id_eleve
                    WHERE i.id_classe = ? AND i.id_annee = ? AND e.statut = 'ACTIF'
                ");
                $stmt->execute([$id_classe, $id_annee_active]);
                $ids_eleves_classe = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

                $stmt = $pdo->prepare("SELECT id_niveau FROM classes WHERE id_classe = ?");
                $stmt->execute([$id_classe]);
                $id_niveau = (int)$stmt->fetchColumn();

                $ids_competences_niveau = [];
                if ($id_niveau > 0) {
                    $stmt = $pdo->prepare("SELECT id_competence FROM competences WHERE id_niveau = ?");
                    $stmt->execute([$id_niveau]);
                    $ids_competences_niveau = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
                }

                $niveaux = $_POST['niveaux'] ?? [];

                try {
                    $pdo->beginTransaction();

                    $stmtCheck = $pdo->prepare("
                        SELECT id_eval_competence FROM evaluations_competences
                        WHERE id_eleve = ? AND id_competence = ? AND id_periode = ?
                    ");
                    $stmtInsert = $pdo->prepare("
                        INSERT INTO evaluations_competences
                        (id_eleve, id_competence, id_periode, niveau_acquisition, statut_validation)
                        VALUES (?, ?, ?, ?, 'valide')
                    ");
                    $stmtUpdate = $pdo->prepare("
                        UPDATE evaluations_competences
                        SET niveau_acquisition = ?, statut_validation = 'valide'
                        WHERE id_eval_competence = ?
                    ");

                    $nb_saisies = 0;
                    foreach ($niveaux as $id_eleve => $parCompetence) {
                        $id_eleve = (int)$id_eleve;
                        if (!in_array($id_eleve, $ids_eleves_classe, true)) continue;
                        if (!is_array($parCompetence)) continue;

                        foreach ($parCompetence as $id_competence => $niveau) {
                            $id_competence = (int)$id_competence;
                            if (!in_array($id_competence, $ids_competences_niveau, true)) continue;
                            if (!in_array($niveau, ['V', 'J', 'R'], true)) continue;

                            $stmtCheck->execute([$id_eleve, $id_competence, $id_periode]);
                            $existant = $stmtCheck->fetch();

                            if ($existant) {
                                $stmtUpdate->execute([$niveau, $existant['id_eval_competence']]);
                            } else {
                                $stmtInsert->execute([$id_eleve, $id_competence, $id_periode, $niveau]);
                            }
                            $nb_saisies++;
                        }
                    }

                    $pdo->commit();
                    $message = "Compétences enregistrées ($nb_saisies saisies) pour la période « {$periode_choisie['libelle']} ».";
                } catch (PDOException $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    error_log('[saisie_notes_prescolaire] saisir_competences : ' . $e->getMessage());
                    $erreur = "Une erreur est survenue lors de l'enregistrement.";
                }
            }
        }
    }
}

$id_classe_get  = (int)($_GET['id_classe']  ?? 0);
$id_periode_get = (int)($_GET['id_periode'] ?? 0);

if (!in_array($id_classe_get, $ids_classes_autorisees, true)) {
    $id_classe_get = 0;
}

$competences = [];
$eleves      = [];
$nb_eleves   = 0;

if ($id_classe_get > 0) {
    $stmt = $pdo->prepare("SELECT id_niveau FROM classes WHERE id_classe = ?");
    $stmt->execute([$id_classe_get]);
    $id_niveau = (int)$stmt->fetchColumn();

    if ($id_niveau > 0) {
        $stmt = $pdo->prepare("SELECT id_competence, libelle FROM competences WHERE id_niveau = ? ORDER BY libelle");
        $stmt->execute([$id_niveau]);
        $competences = $stmt->fetchAll();
    }

    $stmt = $pdo->prepare("
        SELECT e.id_eleve, e.nom, e.prenom, e.matricule
        FROM eleves e
        JOIN inscriptions i ON e.id_eleve = i.id_eleve
        WHERE i.id_classe = ? AND i.id_annee = ? AND e.statut = 'ACTIF'
        ORDER BY e.nom, e.prenom
    ");
    $stmt->execute([$id_classe_get, $id_annee_active]);
    $eleves    = $stmt->fetchAll();
    $nb_eleves = count($eleves);
}

// Stats par période
$evaluations_par_periode = [];

if ($id_classe_get > 0 && !empty($periodes) && !empty($eleves) && !empty($competences)) {
    $idsEleves = array_column($eleves, 'id_eleve');
    $in = implode(',', array_fill(0, count($idsEleves), '?'));

    foreach ($periodes as $p) {
        $pid = (int)$p['id_periode'];

        $stmt = $pdo->prepare("
            SELECT COUNT(*) AS nb_saisies
            FROM evaluations_competences
            WHERE id_periode = ? AND id_eleve IN ($in)
        ");
        $stmt->execute(array_merge([$pid], $idsEleves));
        $nb_saisies = (int)$stmt->fetchColumn();

        $nb_attendu  = $nb_eleves * count($competences);
        $progression = $nb_attendu > 0 ? round(($nb_saisies / $nb_attendu) * 100) : 0;

        $evaluations_par_periode[$pid] = [
            'id_periode'    => $pid,
            'libelle'       => $p['libelle'],
            'date_debut'    => $p['date_debut'],
            'date_fin'      => $p['date_fin'],
            'nb_saisies'    => $nb_saisies,
            'nb_attendu'    => $nb_attendu,
            'progression'   => $progression,
        ];
    }
}

$niveauxExistants     = [];
$periode_selectionnee = null;

if ($id_classe_get > 0 && $id_periode_get > 0 && !empty($eleves)) {
    foreach ($periodes as $p) {
        if ((int)$p['id_periode'] === $id_periode_get) {
            $periode_selectionnee = $p;
            break;
        }
    }

    $idsEleves = array_column($eleves, 'id_eleve');
    $in = implode(',', array_fill(0, count($idsEleves), '?'));
    $stmt = $pdo->prepare("
        SELECT id_eleve, id_competence, niveau_acquisition
        FROM evaluations_competences
        WHERE id_periode = ? AND id_eleve IN ($in)
    ");
    $stmt->execute(array_merge([$id_periode_get], $idsEleves));
    foreach ($stmt->fetchAll() as $row) {
        $niveauxExistants[(int)$row['id_eleve']][(int)$row['id_competence']] = $row['niveau_acquisition'];
    }
}

$estLectseule = ($type_utilisateur !== 'enseignant' && !$est_directeur_etudes);

$badge_role = $est_directeur_etudes ? 'Directeur des études' : 'Enseignant ' . $cycle_libelle;
$url_retour = $est_directeur_etudes ? 'javascript:history.back()' : 'admin_enseignant_dashboard.php';

$stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE id_destinataire = ? AND lu = 0");
$stmt->execute([$user_id]);
$non_lus = $stmt->fetch()['total'] ?? 0;
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Saisie des compétences - Centre Scolaire Henri Asnath</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        .fw-black { font-weight: 900 !important; }
        .min-w-0  { min-width: 0 !important; }
        @media (min-width: 992px) { main { margin-left: 260px !important; } }

        .niveau-pastille {
            width: 28px; height: 28px; border-radius: 50%;
            display: inline-flex; align-items: center; justify-content: center;
            font-size: 0.75rem; font-weight: 700; color: white;
            cursor: pointer; opacity: 0.35;
            transition: all 0.2s ease; user-select: none;
        }
        .niveau-pastille.v { background: #22C55E; }
        .niveau-pastille.j { background: #EAB308; }
        .niveau-pastille.r { background: #EF4444; }
        .niveau-pastille.selected { opacity: 1; box-shadow: 0 0 0 2px #0A2540; transform: scale(1.05); }
        .niveau-pastille:hover { opacity: 0.7; }
        .niveau-pastille.readonly { cursor: not-allowed; opacity: 0.25; }
        .niveau-pastille.readonly.selected { opacity: 1; box-shadow: none; transform: none; }

        .progression-bar { height: 6px; background: #E2E8F0; border-radius: 3px; overflow: hidden; margin-top: 8px; width: 180px; }
        .progression-bar > div { height: 100%; background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); border-radius: 3px; transition: width 0.3s; }
        .progression-bar.incomplete > div { background: linear-gradient(135deg, #F59E0B 0%, #D97706 100%); }
    </style>
</head>
<body style="font-family: 'Inter', sans-serif; background: #F1F5F9; color: #1e293b;">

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
            <?php if ($est_directeur_etudes): ?>
                <?php include 'sidebar_admin_content.php'; ?>
            <?php else: ?>
            <div class="p-3">
                <p class="text-uppercase fw-bold mb-2 px-2 mt-2"
                   style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Menu principal</p>
                <a href="admin_enseignant_dashboard.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
                </a>
                <a href="saisie_notes_prescolaire.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                    <i class="fas fa-clipboard-list" style="width: 20px; text-align: center;"></i> Saisie compétences
                </a>
                <a href="mes_eleves.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-users" style="width: 20px; text-align: center;"></i> Mes élèves
                </a>
                <a href="admin_messagerie.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-envelope" style="width: 20px; text-align: center;"></i>
                    <span class="flex-grow-1">Messagerie</span>
                    <?php if($non_lus > 0): ?>
                        <span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;"><?= (int)$non_lus ?></span>
                    <?php endif; ?>
                </a>
                <a href="emploi_enseignant.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-calendar-alt" style="width: 20px; text-align: center;"></i> Mon emploi du temps
                </a>
                <a href="logout.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mt-4 text-decoration-none fw-medium"
                   style="color: #FCA5A5; font-size: 0.875rem;">
                    <i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion
                </a>
            </div>
            <?php endif; ?>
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
        <div class="p-3 border-bottom border-white border-opacity-10">
            <div class="d-flex align-items-center gap-2 p-2 rounded-3 bg-white bg-opacity-10">
                <div class="d-flex align-items-center justify-content-center rounded-circle flex-shrink-0 fw-bold"
                     style="width: 38px; height: 38px; background: rgba(212, 175, 55, 0.2); color: #D4AF37; border: 1px solid rgba(212, 175, 55, 0.4);">
                    <?= h((initiale($user_prenom) ?: 'A') . (initiale($user_nom) ?: 'U')) ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= h(trim($user_prenom . ' ' . $user_nom) ?: 'Utilisateur') ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        <?= h($badge_role) ?>
                    </span>
                </div>
            </div>
        </div>
        <nav class="flex-grow-1 p-3 overflow-auto">
            <?php if ($est_directeur_etudes): ?>
                <?php include 'sidebar_admin_content.php'; ?>
            <?php else: ?>
            <p class="text-uppercase fw-bold mb-2 px-2 mt-2"
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Menu principal</p>
            <a href="admin_enseignant_dashboard.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
            </a>
            <a href="saisie_notes_prescolaire.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                <i class="fas fa-clipboard-list" style="width: 20px; text-align: center;"></i> Saisie compétences
            </a>
            <a href="mes_eleves.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-users" style="width: 20px; text-align: center;"></i> Mes élèves
            </a>
            <a href="admin_messagerie.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-envelope" style="width: 20px; text-align: center;"></i>
                <span class="flex-grow-1">Messagerie</span>
                <?php if($non_lus > 0): ?>
                    <span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;"><?= (int)$non_lus ?></span>
                <?php endif; ?>
            </a>
            <a href="emploi_enseignant.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-calendar-alt" style="width: 20px; text-align: center;"></i> Mon emploi du temps
            </a>
            <?php endif; ?>
        </nav>
        <div class="p-3 border-top border-white border-opacity-10">
            <a href="logout.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 text-decoration-none fw-medium"
               style="color: #FCA5A5; font-size: 0.875rem;">
                <i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion
            </a>
        </div>
    </aside>

    <!-- CONTENU PRINCIPAL -->
    <main class="flex-grow-1" style="min-width: 0;">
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
                            <i class="fas <?= h($cycle_icone) ?> me-2" style="color: #D4AF37;"></i>
                            Saisie des compétences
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
                                <?= h($annee_active['libelle'] ?? 'Aucune année active') ?>
                            </span>
                        </p>
                    </div>
                </div>
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <span class="badge rounded-pill fw-semibold"
                          style="background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 0.8rem; padding: 8px 16px;">
                        <i class="fas fa-child me-1"></i> <?= h($cycle_libelle) ?>
                    </span>
                    <a href="<?= h($url_retour) ?>"
                       class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: 1px solid rgba(10, 37, 64, 0.15); padding: 8px 18px;">
                        <i class="fas fa-arrow-left me-1"></i> Retour
                    </a>
                    <a href="logout.php"
                       class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(220, 38, 38, 0.08); color: #DC2626; border: 1px solid rgba(220, 38, 38, 0.15); padding: 8px 18px;">
                        <i class="fas fa-sign-out-alt me-1"></i> Déconnexion
                    </a>
                </div>
            </div>

            <!-- MESSAGES -->
            <?php if($message): ?>
            <div class="alert border-0 rounded-4 d-flex align-items-center mb-3"
                 style="background: #DCFCE7; color: #166534; border-left: 4px solid #10B981 !important;">
                <i class="fas fa-check-circle me-2"></i>
                <span class="small fw-medium flex-grow-1"><?= h($message) ?></span>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
            <?php endif; ?>
            <?php if($erreur): ?>
            <div class="alert border-0 rounded-4 d-flex align-items-center mb-3"
                 style="background: #FEE2E2; color: #991B1B; border-left: 4px solid #DC2626 !important;">
                <i class="fas fa-exclamation-circle me-2"></i>
                <span class="small fw-medium flex-grow-1"><?= h($erreur) ?></span>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
            <?php endif; ?>

            <?php if (empty($periodes) && $id_annee_active > 0): ?>
            <div class="alert border-0 rounded-4 d-flex align-items-center mb-3"
                 style="background: #FEF3C7; color: #92400E; border-left: 4px solid #F59E0B !important;">
                <i class="fas fa-exclamation-triangle me-2"></i>
                <span class="small fw-medium flex-grow-1">
                    <strong>Aucune période trimestrielle définie pour l'année active.</strong>
                </span>
            </div>
            <?php endif; ?>

            <!-- SÉLECTION CLASSE -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                        <i class="fas fa-filter me-2" style="color: #D4AF37;"></i>
                        Sélection de la classe
                    </h6>
                    <form method="GET" class="row g-3 align-items-end">
                        <div class="col-md-6">
                            <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                                Classe
                            </label>
                            <select name="id_classe" class="form-select rounded-3 border-0 shadow-sm"
                                    style="padding: 10px 14px; background: #F8FAFC;"
                                    required onchange="this.form.submit()">
                                <option value="">-- Sélectionner une classe --</option>
                                <?php foreach($classes as $classe): ?>
                                <option value="<?= (int)$classe['id_classe'] ?>" <?= ($id_classe_get === (int)$classe['id_classe']) ? 'selected' : '' ?>>
                                    <?= h($classe['libelle']) ?> (<?= h($classe['niveau']) ?>)
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <?php if($id_classe_get > 0): ?>
                            <div class="d-flex flex-wrap gap-2">
                                <span class="badge rounded-pill fw-semibold d-inline-flex align-items-center gap-2"
                                      style="background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 0.8rem; padding: 8px 16px;">
                                    <i class="fas fa-users"></i> <?= (int)$nb_eleves ?> élève(s)
                                </span>
                                <span class="badge rounded-pill fw-semibold d-inline-flex align-items-center gap-2"
                                      style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.8rem; padding: 8px 16px;">
                                    <i class="fas fa-star"></i> <?= count($competences) ?> compétence(s)
                                </span>
                                <span class="badge rounded-pill fw-semibold d-inline-flex align-items-center gap-2"
                                      style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.8rem; padding: 8px 16px;">
                                    <i class="fas fa-calendar-alt"></i> <?= h($annee_active['libelle'] ?? 'Année active') ?>
                                </span>
                            </div>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>
            </div>

            <!-- LISTE DES PÉRIODES (sans onglets, juste la liste) -->
            <?php if($id_classe_get && !empty($evaluations_par_periode)): ?>
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-list-check me-2" style="color: #D4AF37;"></i>
                            Périodes disponibles
                        </h6>
                    </div>

                    <?php foreach($evaluations_par_periode as $ev):
                        $complet = ($ev['nb_saisies'] >= $ev['nb_attendu'] && $ev['nb_attendu'] > 0);
                        $enCours = ($id_periode_get === $ev['id_periode']);
                    ?>
                    <div class="p-3 rounded-4 mb-2 d-flex justify-content-between align-items-center flex-wrap gap-3"
                         style="background: #F8FAFC; <?= $enCours ? 'border-left: 4px solid #F59E0B;' : '' ?>">
                        <div class="flex-grow-1 min-w-0">
                            <div class="d-flex align-items-center gap-2 flex-wrap mb-1">
                                <strong style="color: #0A2540;">
                                    <i class="fas fa-calendar-check me-1" style="color: #D4AF37;"></i>
                                    <?= h($ev['libelle']) ?>
                                </strong>
                                <?php if($enCours): ?>
                                <span class="badge rounded-pill fw-semibold"
                                      style="background: #FEF3C7; color: #92400E; font-size: 0.65rem; padding: 4px 10px;">
                                    <i class="fas fa-pen me-1"></i> En cours
                                </span>
                                <?php endif; ?>
                                <?php if($complet): ?>
                                <span class="badge rounded-pill fw-semibold"
                                      style="background: #DCFCE7; color: #166534; font-size: 0.65rem; padding: 4px 10px;">
                                    <i class="fas fa-check-circle me-1"></i> Complet
                                </span>
                                <?php endif; ?>
                            </div>
                            <small class="text-secondary d-block">
                                <i class="fas fa-calendar-alt me-1"></i>
                                <?= $ev['date_debut'] ? date('d/m/Y', strtotime($ev['date_debut'])) : '' ?>
                                <?= $ev['date_fin'] ? ' → ' . date('d/m/Y', strtotime($ev['date_fin'])) : '' ?>
                                &nbsp;•&nbsp;
                                <i class="fas fa-tasks me-1"></i>
                                <?= (int)$ev['nb_saisies'] ?>/<?= (int)$ev['nb_attendu'] ?> compétences saisies
                            </small>
                            <div class="progression-bar <?= $complet ? '' : 'incomplete' ?>">
                                <div style="width: <?= (int)$ev['progression'] ?>%;"></div>
                            </div>
                        </div>
                        <div class="d-flex gap-2 align-items-center flex-wrap">
                            <a href="?id_classe=<?= (int)$id_classe_get ?>&id_periode=<?= (int)$ev['id_periode'] ?>"
                               class="btn btn-sm rounded-pill fw-semibold"
                               style="background: white; border: 2px solid #D4AF37; color: #B8941F; padding: 6px 14px;">
                                <i class="fas fa-pen me-1"></i> Saisir
                            </a>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <!-- GRILLE DE SAISIE -->
            <?php if($id_classe_get && $id_periode_get && $periode_selectionnee && !empty($eleves) && !empty($competences)): ?>
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">

                    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-clipboard-list me-2" style="color: #D4AF37;"></i>
                            Saisie des compétences
                            <a href="?id_classe=<?= (int)$id_classe_get ?>"
                               class="btn btn-sm rounded-pill fw-semibold ms-2"
                               style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none; padding: 6px 14px; font-size: 0.75rem;">
                                <i class="fas fa-times me-1"></i> Fermer
                            </a>
                        </h6>
                        <div class="d-flex align-items-center gap-2 flex-wrap">
                            <span class="badge rounded-pill fw-semibold"
                                  style="background: #DBEAFE; color: #1E40AF; font-size: 0.75rem; padding: 6px 14px;">
                                <i class="fas fa-calendar-check me-1"></i>
                                <?= h($periode_selectionnee['libelle']) ?>
                            </span>
                            <?php if($periode_selectionnee['date_debut'] && $periode_selectionnee['date_fin']): ?>
                            <small class="text-secondary">
                                du <?= date('d/m/Y', strtotime($periode_selectionnee['date_debut'])) ?>
                                au <?= date('d/m/Y', strtotime($periode_selectionnee['date_fin'])) ?>
                            </small>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Légende V/J/R -->
                    <div class="d-flex flex-wrap gap-3 mb-3 small text-secondary fw-semibold">
                        <span class="d-inline-flex align-items-center gap-2">
                            <span class="d-inline-block rounded-circle" style="width:12px; height:12px; background:#22C55E;"></span>
                            V — Très bon
                        </span>
                        <span class="d-inline-flex align-items-center gap-2">
                            <span class="d-inline-block rounded-circle" style="width:12px; height:12px; background:#EAB308;"></span>
                            J — Bon
                        </span>
                        <span class="d-inline-flex align-items-center gap-2">
                            <span class="d-inline-block rounded-circle" style="width:12px; height:12px; background:#EF4444;"></span>
                            R — En progrès
                        </span>
                    </div>

                    <form method="POST" id="formCompetences">
                        <input type="hidden" name="action" value="saisir_competences">
                        <input type="hidden" name="id_classe" value="<?= (int)$id_classe_get ?>">
                        <input type="hidden" name="id_periode" value="<?= (int)$id_periode_get ?>">

                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem; min-width: 200px;">Élève</th>
                                        <?php foreach($competences as $comp): ?>
                                        <th class="text-uppercase small fw-bold text-secondary text-center" style="font-size: 0.7rem; min-width: 110px;">
                                            <?= h($comp['libelle']) ?>
                                        </th>
                                        <?php endforeach; ?>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach($eleves as $eleve): ?>
                                    <tr>
                                        <td>
                                            <div class="d-flex align-items-center gap-2">
                                                <div class="d-flex align-items-center justify-content-center rounded-circle flex-shrink-0 fw-bold"
                                                     style="width: 34px; height: 34px; background: rgba(212, 175, 55, 0.2); color: #B8941F; border: 1px solid rgba(212, 175, 55, 0.4); font-size: 0.75rem;">
                                                    <?= h(strtoupper(substr($eleve['prenom'], 0, 1) . substr($eleve['nom'], 0, 1))) ?>
                                                </div>
                                                <div class="min-w-0">
                                                    <strong style="color: #0A2540; font-size: 0.9rem;" class="d-block text-truncate">
                                                        <?= h($eleve['prenom'] . ' ' . $eleve['nom']) ?>
                                                    </strong>
                                                    <code style="color: #B8941F; background: rgba(212, 175, 55, 0.1); padding: 1px 6px; border-radius: 4px; font-size: 0.7rem;">
                                                        <?= h($eleve['matricule']) ?>
                                                    </code>
                                                </div>
                                            </div>
                                        </td>
                                        <?php foreach($competences as $comp):
                                            $niveauActuel = $niveauxExistants[(int)$eleve['id_eleve']][(int)$comp['id_competence']] ?? null;
                                            $nom = 'niveaux[' . $eleve['id_eleve'] . '][' . $comp['id_competence'] . ']';
                                            $idBase = 'niv_' . $eleve['id_eleve'] . '_' . $comp['id_competence'];
                                        ?>
                                        <td class="text-center">
                                            <div class="d-inline-flex gap-1" data-group="<?= h($idBase) ?>">
                                                <?php foreach(['V' => 'v', 'J' => 'j', 'R' => 'r'] as $lettre => $css): ?>
                                                <input type="radio" name="<?= h($nom) ?>" value="<?= h($lettre) ?>"
                                                       id="<?= h($idBase . '_' . $lettre) ?>" class="d-none"
                                                       <?= $niveauActuel === $lettre ? 'checked' : '' ?>
                                                       <?= $estLectseule ? 'disabled' : '' ?>>
                                                <label for="<?= h($idBase . '_' . $lettre) ?>"
                                                       class="niveau-pastille <?= h($css) ?> <?= $niveauActuel === $lettre ? 'selected' : '' ?> <?= $estLectseule ? 'readonly' : '' ?>"
                                                       <?php if(!$estLectseule): ?>onclick="selectPastille('<?= h($idBase) ?>', this)"<?php endif; ?>>
                                                    <?= h($lettre) ?>
                                                </label>
                                                <?php endforeach; ?>
                                            </div>
                                        </td>
                                        <?php endforeach; ?>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>

                        <div class="d-flex justify-content-between align-items-center mt-4 flex-wrap gap-2">
                            <div class="text-secondary small">
                                <i class="fas fa-info-circle me-1" style="color: #D4AF37;"></i>
                                Enregistrez vos saisies. Les compétences sont directement validées.
                            </div>
                            <div class="d-flex gap-2 flex-wrap">
                                <button type="submit" class="btn rounded-pill fw-semibold px-4"
                                        style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 12px 24px;">
                                    <i class="fas fa-save me-1"></i> Enregistrer les compétences
                                </button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>

            <?php elseif($id_classe_get && empty($competences)): ?>
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-5 text-center">
                    <i class="fas fa-exclamation-triangle" style="font-size: 3rem; color: #CBD5E1;"></i>
                    <h6 class="mt-3 fw-bold" style="color: #0A2540;">Aucune compétence définie pour ce niveau</h6>
                </div>
            </div>
            <?php elseif($id_classe_get && empty($eleves)): ?>
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-5 text-center">
                    <i class="fas fa-users" style="font-size: 3rem; color: #CBD5E1;"></i>
                    <h6 class="mt-3 fw-bold" style="color: #0A2540;">Aucun élève dans cette classe</h6>
                </div>
            </div>
            <?php elseif(!$id_classe_get): ?>
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-5 text-center">
                    <i class="fas fa-hand-pointer" style="font-size: 3rem; color: #CBD5E1;"></i>
                    <h6 class="mt-3 fw-bold" style="color: #0A2540;">Sélectionnez une classe</h6>
                </div>
            </div>
            <?php endif; ?>

            <div class="text-center text-secondary py-4 mt-4 border-top">
                <small>&copy; <?= date('Y') ?> Centre Scolaire Henri Asnath — Tous droits réservés</small>
            </div>

        </div>
    </main>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
function selectPastille(groupId, label) {
    document.querySelectorAll('[data-group="' + groupId + '"] .niveau-pastille').forEach(p => p.classList.remove('selected'));
    label.classList.add('selected');
}
</script>

</body>
</html>