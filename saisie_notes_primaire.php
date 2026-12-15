<?php
// saisie_notes_primaire.php - Saisie de notes Primaire (Enseignant + Directeur des Études)
session_start();

if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';
require_once 'bulletins_fonctions.php';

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

// Colonne id_periode sur evaluations
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM evaluations LIKE 'id_periode'");
    if (!$stmt->fetch()) {
        $pdo->exec("ALTER TABLE evaluations ADD COLUMN id_periode INT(11) NULL AFTER date_evaluation");
    }
} catch (PDOException $e) {
    error_log('[saisie_notes_primaire] Vérification colonne id_periode : ' . $e->getMessage());
}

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

$cycle_libelle = 'Primaire';
$cycle_icone   = 'fa-book-reader';

$stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1 ORDER BY id_annee DESC LIMIT 1");
$annee_active = $stmt->fetch();
$id_annee_active = $annee_active ? (int)$annee_active['id_annee'] : 0;

$periodes_primaire = [];
if ($id_annee_active > 0) {
    try {
        $periodes_primaire = getPeriodesPrimaireAnnee($pdo, $id_annee_active);
    } catch (Exception $e) {
        $stmt = $pdo->prepare("
            SELECT id_periode, libelle, type, date_debut, date_fin
            FROM periodes
            WHERE id_annee = ? AND type IN ('mensuel','annuel')
            ORDER BY FIELD(type, 'mensuel', 'annuel'), date_debut ASC, id_periode ASC
        ");
        $stmt->execute([$id_annee_active]);
        $periodes_primaire = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

if (!function_exists('peut_saisir_notes_primaire')) {
    function peut_saisir_notes_primaire(PDO $pdo, bool $est_de, int $id_enseignant, int $id_classe, int $id_matiere): bool {
        if ($est_de) return true;
        if ($id_enseignant <= 0) return false;
        $stmt = $pdo->prepare("
            SELECT COUNT(*) FROM matieres_classes
            WHERE id_enseignant = ? AND id_classe = ? AND id_matiere = ?
        ");
        $stmt->execute([$id_enseignant, $id_classe, $id_matiere]);
        return (int)$stmt->fetchColumn() > 0;
    }
}

// =====================================================================
// TRAITEMENT DU FORMULAIRE
// =====================================================================
$message = '';
$erreur = '';

if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && in_array($_POST['action'], ['saisir_notes', 'modifier_notes'])) {
    $id_classe          = (int)($_POST['id_classe'] ?? 0);
    $id_matiere         = (int)($_POST['id_matiere'] ?? 0);
    $date_evaluation    = $_POST['date_evaluation'] ?? '';
    $libelle_evaluation = trim($_POST['libelle_evaluation'] ?? '');
    $id_periode         = (int)($_POST['id_periode'] ?? 0);
    $notes              = is_array($_POST['notes'] ?? null) ? $_POST['notes'] : [];
    $id_evaluation      = isset($_POST['id_evaluation']) ? (int)$_POST['id_evaluation'] : 0;

    $note_sur = isset($_POST['note_sur']) ? (float)str_replace(',', '.', $_POST['note_sur']) : 20;
    if ($note_sur <= 0 || $note_sur > 100) $note_sur = 20;

    if(empty($id_classe) || empty($id_matiere) || empty($date_evaluation) || empty($libelle_evaluation)) {
        $erreur = 'Veuillez remplir tous les champs obligatoires.';
    } elseif ($id_periode <= 0) {
        $erreur = 'Veuillez sélectionner une période (Octobre, Novembre… ou Examen de passage).';
    } elseif ($id_annee_active <= 0) {
        $erreur = 'Aucune année scolaire active.';
    } else {
        $stmt = $pdo->prepare("
            SELECT id_periode, libelle, type, date_debut, date_fin
            FROM periodes
            WHERE id_periode = ? AND id_annee = ? AND type IN ('mensuel','annuel')
            LIMIT 1
        ");
        $stmt->execute([$id_periode, $id_annee_active]);
        $periode_choisie = $stmt->fetch();

        if (!$periode_choisie) {
            $erreur = 'Période introuvable ou non autorisée pour cette année scolaire.';
        } elseif (!empty($periode_choisie['date_debut']) && !empty($periode_choisie['date_fin'])) {
            if ($date_evaluation < $periode_choisie['date_debut'] || $date_evaluation > $periode_choisie['date_fin']) {
                $erreur = "La date de l'évaluation (" . date('d/m/Y', strtotime($date_evaluation)) . ") "
                        . "n'est pas comprise dans la période « {$periode_choisie['libelle']} » "
                        . "(" . date('d/m/Y', strtotime($periode_choisie['date_debut']))
                        . " au " . date('d/m/Y', strtotime($periode_choisie['date_fin'])) . ").";
            }
        }
    }

    if (empty($erreur)) {
        try {
            if (!peut_saisir_notes_primaire($pdo, $est_directeur_etudes, $id_enseignant, $id_classe, $id_matiere)) {
                throw new Exception("Vous n'êtes pas autorisé à saisir des notes pour cette classe/matière.");
            }

            $pdo->beginTransaction();

            if ($id_evaluation > 0) {
                $stmt = $pdo->prepare("
                    UPDATE evaluations
                    SET id_classe = ?, id_matiere = ?, libelle = ?, date_evaluation = ?, id_periode = ?, note_sur = ?,
                        statut = 'VALIDE'
                    WHERE id_evaluation = ?
                ");
                $stmt->execute([$id_classe, $id_matiere, $libelle_evaluation, $date_evaluation, $id_periode, $note_sur, $id_evaluation]);

                $pdo->prepare("DELETE FROM notes WHERE id_evaluation = ?")->execute([$id_evaluation]);
                $message_action = "modifiée";
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO evaluations (id_classe, id_matiere, libelle, date_evaluation, id_periode, note_sur, statut, archive)
                    VALUES (?, ?, ?, ?, ?, ?, 'VALIDE', 0)
                ");
                $stmt->execute([$id_classe, $id_matiere, $libelle_evaluation, $date_evaluation, $id_periode, $note_sur]);
                $id_evaluation = $pdo->lastInsertId();
                $message_action = "créée";
            }

            $stmt = $pdo->prepare("
                SELECT e.id_eleve
                FROM eleves e
                JOIN inscriptions i ON e.id_eleve = i.id_eleve
                WHERE i.id_classe = ? AND i.id_annee = ? AND e.statut = 'ACTIF'
            ");
            $stmt->execute([$id_classe, $id_annee_active]);
            $ids_eleves_classe = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

            $stmtNote = $pdo->prepare("INSERT INTO notes (id_eleve, id_evaluation, note) VALUES (?, ?, ?)");
            $nb_notes_enregistrees = 0;
            foreach($notes as $id_eleve => $note) {
                $id_eleve = (int)$id_eleve;
                if (!in_array($id_eleve, $ids_eleves_classe, true)) continue;
                if ($note === '' || $note === null) continue;
                $note = (float)str_replace(',', '.', $note);
                if($note >= 0 && $note <= $note_sur) {
                    $stmtNote->execute([$id_eleve, $id_evaluation, $note]);
                    $nb_notes_enregistrees++;
                }
            }

            $pdo->commit();
            $message = "Évaluation $message_action avec $nb_notes_enregistrees note(s) sur "
                     . rtrim(rtrim(number_format($note_sur, 2, '.', ''), '0'), '.')
                     . " pour la période « {$periode_choisie['libelle']} ».";
        } catch(Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('[saisie_notes_primaire] saisir/modifier : ' . $e->getMessage());
            $erreur = 'Erreur : ' . $e->getMessage();
        }
    }
}

// Suppression d'une évaluation
if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'supprimer_evaluation') {
    $id_evaluation = (int)$_POST['id_evaluation'];
    try {
        $stmt = $pdo->prepare("SELECT * FROM evaluations WHERE id_evaluation = ? AND archive = 0");
        $stmt->execute([$id_evaluation]);
        $eval = $stmt->fetch();

        if ($eval
            && ($est_directeur_etudes || peut_saisir_notes_primaire($pdo, false, $id_enseignant, (int)$eval['id_classe'], (int)$eval['id_matiere']))) {
            $pdo->prepare("DELETE FROM notes WHERE id_evaluation = ?")->execute([$id_evaluation]);
            $pdo->prepare("DELETE FROM evaluations WHERE id_evaluation = ?")->execute([$id_evaluation]);
            $message = "Évaluation supprimée avec succès.";
        } else {
            $erreur = "Suppression impossible : évaluation introuvable ou non autorisée.";
        }
    } catch(PDOException $e) {
        error_log('[saisie_notes_primaire] supprimer : ' . $e->getMessage());
        $erreur = 'Une erreur est survenue lors de la suppression.';
    }
}

// Classes primaires
if ($est_directeur_etudes) {
    $stmt = $pdo->query("
        SELECT DISTINCT c.id_classe, c.libelle, n.libelle as niveau
        FROM classes c
        JOIN niveaux n ON c.id_niveau = n.id_niveau
        WHERE n.libelle LIKE '%CP%' OR n.libelle LIKE '%CE1%' OR n.libelle LIKE '%CE2%' 
           OR n.libelle LIKE '%CM1%' OR n.libelle LIKE '%CM2%' OR n.libelle LIKE '%PRIMAIRE%'
        ORDER BY n.libelle, c.libelle
    ");
    $classes_primaires = $stmt->fetchAll();
} else {
    $stmt = $pdo->prepare("
        SELECT DISTINCT c.id_classe, c.libelle, n.libelle as niveau
        FROM matieres_classes mc
        JOIN classes c ON mc.id_classe = c.id_classe
        JOIN niveaux n ON c.id_niveau = n.id_niveau
        WHERE mc.id_enseignant = ?
        AND (n.libelle LIKE '%CP%' OR n.libelle LIKE '%CE1%' OR n.libelle LIKE '%CE2%' OR n.libelle LIKE '%CM1%' OR n.libelle LIKE '%CM2%' OR n.libelle LIKE '%PRIMAIRE%')
        ORDER BY n.libelle, c.libelle
    ");
    $stmt->execute([$id_enseignant]);
    $classes_primaires = $stmt->fetchAll();
}

$ids_classes_primaire = array_map('intval', array_column($classes_primaires, 'id_classe'));

$id_classe_get = (int)($_GET['id_classe'] ?? 0);
if (!in_array($id_classe_get, $ids_classes_primaire, true)) $id_classe_get = 0;

$matieres = [];
if ($id_classe_get) {
    if ($est_directeur_etudes) {
        $stmt = $pdo->prepare("
            SELECT DISTINCT m.id_matiere, m.libelle, m.coefficient
            FROM matieres_classes mc
            JOIN matieres m ON mc.id_matiere = m.id_matiere
            WHERE mc.id_classe = ?
            ORDER BY m.libelle
        ");
        $stmt->execute([$id_classe_get]);
        $matieres = $stmt->fetchAll();
    } else {
        $stmt = $pdo->prepare("
            SELECT DISTINCT m.id_matiere, m.libelle, m.coefficient
            FROM matieres_classes mc
            JOIN matieres m ON mc.id_matiere = m.id_matiere
            WHERE mc.id_enseignant = ? AND mc.id_classe = ?
            ORDER BY m.libelle
        ");
        $stmt->execute([$id_enseignant, $id_classe_get]);
        $matieres = $stmt->fetchAll();
    }
}

$eleves = [];
if ($id_classe_get) {
    $stmt = $pdo->prepare("
        SELECT e.id_eleve, e.nom, e.prenom, e.matricule
        FROM eleves e
        JOIN inscriptions i ON e.id_eleve = i.id_eleve
        WHERE i.id_classe = ? AND i.id_annee = ? AND e.statut = 'ACTIF'
        ORDER BY e.nom, e.prenom
    ");
    $stmt->execute([$id_classe_get, $id_annee_active]);
    $eleves = $stmt->fetchAll();
}

$evaluations_enseignant = [];
if ($id_classe_get) {
    if ($est_directeur_etudes) {
        $stmt = $pdo->prepare("
            SELECT e.*, m.libelle AS matiere_libelle, m.coefficient,
                   p.libelle AS periode_libelle, p.type AS periode_type,
                   (SELECT COUNT(*) FROM notes n WHERE n.id_evaluation = e.id_evaluation) AS nb_notes,
                   (SELECT COUNT(*) FROM eleves el
                    JOIN inscriptions i ON el.id_eleve = i.id_eleve
                    WHERE i.id_classe = e.id_classe AND i.id_annee = ? AND el.statut = 'ACTIF') AS nb_eleves
            FROM evaluations e
            JOIN matieres m ON e.id_matiere = m.id_matiere
            LEFT JOIN periodes p ON p.id_periode = e.id_periode
            WHERE e.id_classe = ? AND e.archive = 0
            ORDER BY e.date_evaluation DESC, e.id_evaluation DESC
        ");
        $stmt->execute([$id_annee_active, $id_classe_get]);
        $evaluations_enseignant = $stmt->fetchAll();
    } else {
        $stmt = $pdo->prepare("
            SELECT e.*, m.libelle AS matiere_libelle, m.coefficient,
                   p.libelle AS periode_libelle, p.type AS periode_type,
                   (SELECT COUNT(*) FROM notes n WHERE n.id_evaluation = e.id_evaluation) AS nb_notes,
                   (SELECT COUNT(*) FROM eleves el
                    JOIN inscriptions i ON el.id_eleve = i.id_eleve
                    WHERE i.id_classe = e.id_classe AND i.id_annee = ? AND el.statut = 'ACTIF') AS nb_eleves
            FROM evaluations e
            JOIN matieres_classes mc ON mc.id_classe = e.id_classe AND mc.id_matiere = e.id_matiere
            JOIN matieres m ON e.id_matiere = m.id_matiere
            LEFT JOIN periodes p ON p.id_periode = e.id_periode
            WHERE mc.id_enseignant = ? AND e.id_classe = ? AND e.archive = 0
            ORDER BY e.date_evaluation DESC, e.id_evaluation DESC
        ");
        $stmt->execute([$id_annee_active, $id_enseignant, $id_classe_get]);
        $evaluations_enseignant = $stmt->fetchAll();
    }
}

$evaluation_a_modifier = null;
$notes_existantes = [];
$id_eval_modif = (int)($_GET['id_evaluation'] ?? 0);
if ($id_eval_modif > 0) {
    if ($est_directeur_etudes) {
        $stmt = $pdo->prepare("
            SELECT e.*, m.libelle AS matiere_libelle, m.coefficient
            FROM evaluations e
            JOIN matieres m ON e.id_matiere = m.id_matiere
            WHERE e.id_evaluation = ? AND e.archive = 0
        ");
        $stmt->execute([$id_eval_modif]);
    } else {
        $stmt = $pdo->prepare("
            SELECT e.*, m.libelle AS matiere_libelle, m.coefficient
            FROM evaluations e
            JOIN matieres_classes mc ON mc.id_classe = e.id_classe AND mc.id_matiere = e.id_matiere
            JOIN matieres m ON e.id_matiere = m.id_matiere
            WHERE e.id_evaluation = ? AND mc.id_enseignant = ? AND e.archive = 0
        ");
        $stmt->execute([$id_eval_modif, $id_enseignant]);
    }
    $evaluation_a_modifier = $stmt->fetch();

    if ($evaluation_a_modifier) {
        $stmt = $pdo->prepare("SELECT id_eleve, note FROM notes WHERE id_evaluation = ?");
        $stmt->execute([$id_eval_modif]);
        while ($row = $stmt->fetch()) {
            $notes_existantes[$row['id_eleve']] = $row['note'];
        }
    }
}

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
    <title>Saisie de notes Primaire - Centre Scolaire Henri Asnath</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        .fw-black { font-weight: 900 !important; }
        .min-w-0  { min-width: 0 !important; }
        @media (min-width: 992px) { main { margin-left: 260px !important; } }
        .note-input {
            width: 90px; padding: 8px 12px;
            border: 2px solid #E2E8F0; border-radius: 8px;
            font-weight: 600; text-align: center; transition: all 0.3s ease;
        }
        .note-input:focus {
            border-color: #D4AF37;
            box-shadow: 0 0 0 3px rgba(212, 175, 55, 0.15);
            outline: none;
        }
        .note-input.success { border-color: #10B981; background: #DCFCE7; }
        .note-input.warning { border-color: #F59E0B; background: #FEF3C7; }
        .note-input.danger  { border-color: #DC2626; background: #FEE2E2; }
        @media (max-width: 768px) { .note-input { width: 100%; } }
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
                <a href="saisie_notes_primaire.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                    <i class="fas fa-clipboard-list" style="width: 20px; text-align: center;"></i> Saisie de notes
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
            <a href="saisie_notes_primaire.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                <i class="fas fa-clipboard-list" style="width: 20px; text-align: center;"></i> Saisie de notes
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
                            Saisie de notes <?= h($cycle_libelle) ?>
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

            <!-- SÉLECTION DE LA CLASSE -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                        <i class="fas fa-filter me-2" style="color: #D4AF37;"></i> Sélection de la classe
                    </h6>
                    <form method="GET" class="row g-3 align-items-end">
                        <div class="col-md-6">
                            <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                                Classe primaire
                            </label>
                            <select name="id_classe" class="form-select rounded-3 border-0 shadow-sm"
                                    style="padding: 10px 14px; background: #F8FAFC;"
                                    required onchange="this.form.submit()">
                                <option value="">-- Sélectionner une classe --</option>
                                <?php foreach($classes_primaires as $classe): ?>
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
                                    <i class="fas fa-users"></i> <?= count($eleves) ?> élève(s)
                                </span>
                                <span class="badge rounded-pill fw-semibold d-inline-flex align-items-center gap-2"
                                      style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.8rem; padding: 8px 16px;">
                                    <i class="fas fa-book"></i> <?= count($matieres) ?> matière(s)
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

            <?php if($id_classe_get && count($evaluations_enseignant) > 0): ?>
            <!-- LISTE DES ÉVALUATIONS EXISTANTES -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-history me-2" style="color: #D4AF37;"></i>
                            Évaluations existantes
                        </h6>
                        <span class="badge rounded-pill fw-semibold"
                              style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.75rem; padding: 6px 14px;">
                            <?= count($evaluations_enseignant) ?>
                        </span>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Matière</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Évaluation</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Période</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Date</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Notes</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach($evaluations_enseignant as $ev):
                                    $periode_label = !empty($ev['periode_libelle']) ? $ev['periode_libelle'] : 'Non définie';
                                    $periode_class = !empty($ev['id_periode'])
                                        ? (($ev['periode_type'] ?? '') === 'annuel' ? ['#FEF3C7', '#92400E'] : ['#DBEAFE', '#1E40AF'])
                                        : ['#FEE2E2', '#991B1B'];
                                ?>
                                <tr>
                                    <td><strong style="color: #0A2540;"><?= h($ev['matiere_libelle']) ?></strong></td>
                                    <td class="text-secondary small"><?= h($ev['libelle']) ?></td>
                                    <td>
                                        <span class="badge rounded-pill fw-semibold"
                                              style="background: <?= $periode_class[0] ?>; color: <?= $periode_class[1] ?>; font-size: 0.65rem; padding: 5px 10px;">
                                            <i class="fas fa-calendar-check me-1"></i>
                                            <?= h($periode_label) ?>
                                            <?= ($ev['periode_type'] ?? '') === 'annuel' ? ' (Examen)' : '' ?>
                                        </span>
                                    </td>
                                    <td class="text-secondary small"><?= date('d/m/Y', strtotime($ev['date_evaluation'])) ?></td>
                                    <td class="text-secondary small"><?= (int)$ev['nb_notes'] ?>/<?= (int)$ev['nb_eleves'] ?></td>
                                    <td>
                                        <a href="?id_classe=<?= (int)$id_classe_get ?>&id_evaluation=<?= (int)$ev['id_evaluation'] ?>"
                                           class="btn btn-sm rounded-3 fw-semibold"
                                           style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none;">
                                            <i class="fas fa-edit"></i> Modifier
                                        </a>
                                        <form method="POST" style="display:inline;" onsubmit="return confirm('Supprimer cette évaluation et toutes ses notes ?')">
                                            <input type="hidden" name="action" value="supprimer_evaluation">
                                            <input type="hidden" name="id_evaluation" value="<?= (int)$ev['id_evaluation'] ?>">
                                            <button type="submit" class="btn btn-sm rounded-3 fw-semibold"
                                                    style="background: #FEE2E2; color: #991B1B; border: none;">
                                                <i class="fas fa-trash"></i>
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- FORMULAIRE DE SAISIE / MODIFICATION -->
            <?php if($id_classe_get && count($eleves) > 0): ?>
            <div class="card border-0 rounded-4 shadow-sm mb-4"
                 style="<?= $evaluation_a_modifier ? 'border-left: 4px solid #F59E0B !important;' : '' ?>">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <?php if($evaluation_a_modifier): ?>
                                <i class="fas fa-pen-to-square me-2" style="color: #F59E0B;"></i>
                                Modification de l'évaluation
                                <a href="?id_classe=<?= (int)$id_classe_get ?>"
                                   class="btn btn-sm rounded-pill fw-semibold ms-2"
                                   style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none; padding: 6px 14px; font-size: 0.75rem;">
                                    <i class="fas fa-plus me-1"></i> Nouvelle évaluation
                                </a>
                            <?php else: ?>
                                <i class="fas fa-clipboard-list me-2" style="color: #D4AF37;"></i>
                                Nouvelle saisie de notes
                            <?php endif; ?>
                        </h6>
                    </div>

                    <?php if(empty($matieres)): ?>
                    <div class="alert border-0 rounded-4 d-flex align-items-center"
                         style="background: #FEF3C7; color: #92400E; border-left: 4px solid #F59E0B !important;">
                        <i class="fas fa-exclamation-triangle me-2"></i>
                        <span class="small fw-medium flex-grow-1">
                            Aucune matière <?= $est_directeur_etudes ? 'définie pour cette classe' : 'ne vous est attribuée pour cette classe' ?>.
                        </span>
                    </div>
                    <?php elseif(empty($periodes_primaire)): ?>
                    <div class="alert border-0 rounded-4 d-flex align-items-center"
                         style="background: #FEE2E2; color: #991B1B; border-left: 4px solid #DC2626 !important;">
                        <i class="fas fa-exclamation-triangle me-2"></i>
                        <span class="small fw-medium flex-grow-1">
                            Aucune période primaire définie pour l'année active.
                        </span>
                    </div>
                    <?php else: ?>

                    <form method="POST" id="formSaisieNotes">
                        <input type="hidden" name="action" value="<?= $evaluation_a_modifier ? 'modifier_notes' : 'saisir_notes' ?>">
                        <input type="hidden" name="id_classe" value="<?= (int)$id_classe_get ?>">
                        <?php if($evaluation_a_modifier): ?>
                            <input type="hidden" name="id_evaluation" value="<?= (int)$evaluation_a_modifier['id_evaluation'] ?>">
                        <?php endif; ?>

                        <div class="row g-3 mb-4">
                            <div class="col-md-3">
                                <label class="form-label fw-semibold small">Matière <span class="text-danger">*</span></label>
                                <select name="id_matiere" class="form-select rounded-3 border-0 shadow-sm"
                                        style="padding: 10px 14px; background: #F8FAFC;" required>
                                    <option value="">-- Sélectionner une matière --</option>
                                    <?php foreach($matieres as $matiere): ?>
                                    <option value="<?= (int)$matiere['id_matiere'] ?>"
                                        <?= ($evaluation_a_modifier && $evaluation_a_modifier['id_matiere'] == $matiere['id_matiere']) ? 'selected' : '' ?>>
                                        <?= h($matiere['libelle']) ?> (coef. <?= number_format($matiere['coefficient'], 1) ?>)
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="col-md-3">
                                <label class="form-label fw-semibold small">Période <span class="text-danger">*</span></label>
                                <select name="id_periode" id="selectPeriode" class="form-select rounded-3 border-0 shadow-sm"
                                        style="padding: 10px 14px; background: #F8FAFC;" required onchange="onPeriodeChange()">
                                    <option value="">-- Sélectionner la période --</option>
                                    <?php foreach($periodes_primaire as $p): ?>
                                        <option value="<?= (int)$p['id_periode'] ?>"
                                                data-debut="<?= h($p['date_debut']) ?>"
                                                data-fin="<?= h($p['date_fin']) ?>"
                                                data-type="<?= h($p['type']) ?>"
                                                <?= ($evaluation_a_modifier && (int)$evaluation_a_modifier['id_periode'] === (int)$p['id_periode']) ? 'selected' : '' ?>>
                                            <?= h($p['libelle']) ?><?= $p['type'] === 'annuel' ? ' (Examen de passage)' : '' ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <small class="text-secondary d-block mt-1" id="periodeInfo" style="font-size: 0.75rem;">
                                    <i class="fas fa-info-circle"></i> Choisissez le mois correspondant à la composition.
                                </small>
                            </div>

                            <div class="col-md-3">
                                <label class="form-label fw-semibold small">Libellé de l'évaluation <span class="text-danger">*</span></label>
                                <input type="text" name="libelle_evaluation"
                                       class="form-control rounded-3 border-0 shadow-sm"
                                       style="padding: 10px 14px; background: #F8FAFC;" required
                                       placeholder="Ex: Composition Octobre, examen de passage, ..."
                                       value="<?= $evaluation_a_modifier ? h($evaluation_a_modifier['libelle']) : '' ?>">
                            </div>

                            <div class="col-md-2">
                                <label class="form-label fw-semibold small">Date <span class="text-danger">*</span></label>
                                <input type="date" name="date_evaluation" id="dateEvaluation"
                                       class="form-control rounded-3 border-0 shadow-sm"
                                       style="padding: 10px 14px; background: #F8FAFC;" required
                                       value="<?= $evaluation_a_modifier ? h($evaluation_a_modifier['date_evaluation']) : date('Y-m-d') ?>">
                            </div>

                            <div class="col-md-1">
                                <label class="form-label fw-semibold small">Note sur</label>
                                <input type="number" name="note_sur" id="note_sur_input"
                                       class="form-control rounded-3 border-0 shadow-sm"
                                       style="padding: 10px 14px; background: #F8FAFC;"
                                       min="1" max="100" step="0.5"
                                       value="<?= $evaluation_a_modifier ? h($evaluation_a_modifier['note_sur']) : 20 ?>" required>
                            </div>
                        </div>

                        <div class="p-3 rounded-4 mb-3 d-flex align-items-center gap-2 flex-wrap"
                             style="background: #F8FAFC;">
                            <i class="fas fa-bolt" style="color: #D4AF37;"></i>
                            <span class="small fw-semibold" style="color: #0A2540;">Remplir les cases vides :</span>
                            <input type="number" id="quickFillValue" class="note-input" min="0" step="0.5" placeholder="--">
                            <button type="button" class="btn btn-sm rounded-pill fw-semibold"
                                    style="background: white; border: 2px solid #D4AF37; color: #B8941F; padding: 6px 14px;"
                                    onclick="remplirNotesVides()">
                                <i class="fas fa-fill me-1"></i> Appliquer
                            </button>
                            <button type="button" class="btn btn-sm rounded-pill fw-semibold"
                                    style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none; padding: 6px 14px;"
                                    onclick="viderNotes()">
                                <i class="fas fa-eraser me-1"></i> Tout effacer
                            </button>
                            <div class="ms-auto">
                                <input type="text" id="rechercheEleve"
                                       class="form-control form-control-sm rounded-pill border-0"
                                       style="background: white; padding: 8px 14px; min-width: 220px;"
                                       placeholder="Rechercher un élève..."
                                       oninput="filtrerEleves()">
                            </div>
                        </div>

                        <div class="mb-2">
                            <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                                <h6 class="fw-bold mb-0" style="color: #0A2540;">
                                    <i class="fas fa-users me-2" style="color: #D4AF37;"></i>
                                    Élèves
                                    <span class="badge rounded-pill ms-2 fw-semibold" id="progresValue"
                                          style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.75rem;">
                                        (0 / <?= count($eleves) ?> notes)
                                    </span>
                                </h6>
                                <span class="badge rounded-pill fw-semibold"
                                      style="background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 0.8rem; padding: 8px 16px;">
                                    <i class="fas fa-chart-line me-1"></i> Moyenne : <span id="moyenneValue">--</span>
                                </span>
                            </div>

                            <?php foreach($eleves as $eleve):
                                $note_existante = $notes_existantes[$eleve['id_eleve']] ?? '';
                            ?>
                            <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 p-3 rounded-3 mb-2 eleve-row"
                                 data-nom="<?= h(mb_strtolower($eleve['prenom'] . ' ' . $eleve['nom'])) ?>"
                                 style="background: #F8FAFC;">
                                <div class="d-flex align-items-center gap-2 min-w-0">
                                    <div class="d-flex align-items-center justify-content-center rounded-circle flex-shrink-0 fw-bold"
                                         style="width: 40px; height: 40px; background: rgba(212, 175, 55, 0.2); color: #B8941F; border: 1px solid rgba(212, 175, 55, 0.4); font-size: 0.8rem;">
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
                                <div>
                                    <label class="form-label d-block text-center small text-secondary fw-semibold mb-1">
                                        Note / <span class="note-sur-label"><?= $evaluation_a_modifier ? rtrim(rtrim(number_format($evaluation_a_modifier['note_sur'], 2, '.', ''), '0'), '.') : '20' ?></span>
                                    </label>
                                    <input type="number" name="notes[<?= (int)$eleve['id_eleve'] ?>]"
                                           class="note-input" min="0"
                                           max="<?= $evaluation_a_modifier ? (float)$evaluation_a_modifier['note_sur'] : 20 ?>"
                                           step="0.5" placeholder="--"
                                           value="<?= $note_existante !== '' ? rtrim(rtrim(number_format($note_existante, 2, '.', ''), '0'), '.') : '' ?>"
                                           onchange="updateNoteStyle(this); calculerMoyenne()"
                                           oninput="updateNoteStyle(this); calculerMoyenne()"
                                           onkeydown="deplacerAvecEntree(event)">
                                </div>
                            </div>
                            <?php endforeach; ?>

                            <div id="aucunResultat" class="text-center text-secondary py-3" style="display: none;">
                                <i class="fas fa-search"></i> Aucun élève ne correspond à la recherche
                            </div>
                        </div>

                        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 pt-3 mt-3 border-top">
                            <div class="text-secondary small">
                                <i class="fas fa-info-circle me-1" style="color: #D4AF37;"></i>
                                <?php if($evaluation_a_modifier): ?>
                                    Modifiez les notes puis enregistrez pour mettre à jour l'évaluation.
                                <?php else: ?>
                                    Choisissez une <strong>période</strong> cohérente avec la date d'évaluation, puis enregistrez.
                                <?php endif; ?>
                            </div>
                            <div class="d-flex gap-2">
                                <?php if($evaluation_a_modifier): ?>
                                    <a href="?id_classe=<?= (int)$id_classe_get ?>"
                                       class="btn rounded-pill fw-semibold px-4"
                                       style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none; padding: 12px 24px;">
                                        <i class="fas fa-times me-1"></i> Annuler
                                    </a>
                                    <button type="submit" class="btn rounded-pill fw-semibold px-4"
                                            style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 12px 24px;">
                                        <i class="fas fa-save me-1"></i> Enregistrer les modifications
                                    </button>
                                <?php else: ?>
                                    <button type="submit" class="btn rounded-pill fw-semibold px-4"
                                            style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 12px 24px;">
                                        <i class="fas fa-save me-1"></i> Enregistrer les notes
                                    </button>
                                <?php endif; ?>
                            </div>
                        </div>
                    </form>
                    <?php endif; ?>
                </div>
            </div>
            <?php elseif($id_classe_get): ?>
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-5 text-center">
                    <i class="fas fa-users" style="font-size: 3rem; color: #CBD5E1;"></i>
                    <h6 class="mt-3 fw-bold" style="color: #0A2540;">Aucun élève dans cette classe</h6>
                    <p class="text-secondary small mb-0">Vérifiez les inscriptions de la classe pour l'année <?= h($annee_active['libelle'] ?? 'en cours') ?>.</p>
                </div>
            </div>
            <?php else: ?>
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-5 text-center">
                    <i class="fas fa-hand-pointer" style="font-size: 3rem; color: #CBD5E1;"></i>
                    <h6 class="mt-3 fw-bold" style="color: #0A2540;">Sélectionnez une classe</h6>
                    <p class="text-secondary small mb-0">Choisissez une classe dans le menu déroulant ci-dessus pour commencer la saisie.</p>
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
function onPeriodeChange() {
    const selectPeriode = document.getElementById('selectPeriode');
    const dateInput = document.getElementById('dateEvaluation');
    const info = document.getElementById('periodeInfo');
    if (!selectPeriode || !dateInput) return;

    const option = selectPeriode.options[selectPeriode.selectedIndex];
    const debut = option.getAttribute('data-debut');
    const fin = option.getAttribute('data-fin');
    const libelle = option.textContent.trim();

    if (!debut || !fin) {
        dateInput.removeAttribute('min');
        dateInput.removeAttribute('max');
        if (info) info.innerHTML = '<i class="fas fa-info-circle"></i> Choisissez le mois correspondant à la composition.';
        return;
    }

    dateInput.min = debut;
    dateInput.max = fin;
    const valeur = dateInput.value;
    if (valeur && (valeur < debut || valeur > fin)) dateInput.value = debut;

    if (info) {
        info.innerHTML = `<i class="fas fa-check-circle" style="color: #10B981;"></i> ${libelle} — du ${formatDateFr(debut)} au ${formatDateFr(fin)}`;
    }
}

function formatDateFr(iso) {
    if (!iso) return '';
    const [y, m, d] = iso.split('-');
    return `${d}/${m}/${y}`;
}

function getNoteSur() {
    const input = document.getElementById('note_sur_input');
    if (!input) return 20;
    const v = parseFloat(input.value);
    return (!isNaN(v) && v > 0) ? v : 20;
}

function updateNoteStyle(input) {
    const value = parseFloat(input.value);
    const noteSur = getNoteSur();
    input.classList.remove('success', 'danger', 'warning');
    if (!isNaN(value)) {
        const pct = (value / noteSur) * 100;
        if (pct >= 60) input.classList.add('success');
        else if (pct >= 50) input.classList.add('warning');
        else input.classList.add('danger');
    }
}

function calculerMoyenne() {
    const noteSur = getNoteSur();
    const noteInputs = document.querySelectorAll('.eleve-row .note-input');
    let total = 0, count = 0;
    noteInputs.forEach(input => {
        const value = parseFloat(input.value);
        if (!isNaN(value) && value >= 0 && value <= noteSur) {
            total += value;
            count++;
        }
    });

    const moyenneElement = document.getElementById('moyenneValue');
    const progresElement = document.getElementById('progresValue');

    if (count > 0 && moyenneElement) moyenneElement.textContent = (total / count).toFixed(2) + ' / ' + noteSur;
    else if (moyenneElement) moyenneElement.textContent = '--';

    if (progresElement) progresElement.textContent = '(' + count + ' / ' + noteInputs.length + ' notes)';
}

function onNoteSurChange() {
    const noteSur = getNoteSur();
    document.querySelectorAll('.note-sur-label').forEach(el => el.textContent = noteSur);
    document.querySelectorAll('.eleve-row .note-input').forEach(input => {
        input.max = noteSur;
        updateNoteStyle(input);
    });
    calculerMoyenne();
}

document.getElementById('note_sur_input')?.addEventListener('input', onNoteSurChange);

function remplirNotesVides() {
    const valeur = document.getElementById('quickFillValue').value;
    if (valeur === '') return;
    document.querySelectorAll('.eleve-row:not(.masque) .note-input').forEach(input => {
        if (input.value === '') {
            input.value = valeur;
            updateNoteStyle(input);
        }
    });
    calculerMoyenne();
}

function viderNotes() {
    if (!confirm('Effacer toutes les notes saisies pour cette évaluation ?')) return;
    document.querySelectorAll('.eleve-row .note-input').forEach(input => {
        input.value = '';
        input.classList.remove('success', 'danger', 'warning');
    });
    calculerMoyenne();
}

function filtrerEleves() {
    const recherche = document.getElementById('rechercheEleve').value.trim().toLowerCase();
    const lignes = document.querySelectorAll('.eleve-row');
    let visibles = 0;
    lignes.forEach(ligne => {
        const correspond = ligne.dataset.nom.includes(recherche);
        ligne.classList.toggle('masque', !correspond);
        if (correspond) visibles++;
    });
    const aucun = document.getElementById('aucunResultat');
    if (aucun) aucun.style.display = (visibles === 0) ? 'block' : 'none';
}

function deplacerAvecEntree(event) {
    if (event.key !== 'Enter') return;
    event.preventDefault();
    const inputsVisibles = Array.from(document.querySelectorAll('.eleve-row:not(.masque) .note-input'));
    const index = inputsVisibles.indexOf(event.target);
    if (index > -1 && index < inputsVisibles.length - 1) {
        inputsVisibles[index + 1].focus();
        inputsVisibles[index + 1].select();
    }
}

document.addEventListener('DOMContentLoaded', function() {
    onPeriodeChange();
    document.querySelectorAll('.eleve-row .note-input').forEach(input => updateNoteStyle(input));
    calculerMoyenne();
});
</script>

</body>
</html>