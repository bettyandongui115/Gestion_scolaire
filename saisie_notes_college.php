<?php
// saisie_notes_college.php - Saisie de notes Secondaire (Collège + Lycée)
// Enseignants + Directeur des Études — Saisie directe, statut VALIDE
session_start();

if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';
require_once 'bulletins_fonctions.php';

// =====================================================================
// OUTILS
// =====================================================================
if (!function_exists('h')) {
    function h($v): string
    {
        return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('initiale')) {
    function initiale($s): string
    {
        $s = trim((string)$s);
        if ($s === '') return '';
        return function_exists('mb_substr')
            ? mb_strtoupper(mb_substr($s, 0, 1, 'UTF-8'), 'UTF-8')
            : strtoupper(substr($s, 0, 1));
    }
}

/**
 * Détecte si un libellé de niveau appartient au Collège ou au Lycée.
 * Retourne 'COLLEGE', 'LYCEE' ou null.
 */
if (!function_exists('detecterCycleSecondaire')) {
    function detecterCycleSecondaire(string $libelle): ?string
    {
        $l = strtolower(strtr($libelle, [
            'é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','à'=>'a','â'=>'a','ä'=>'a',
            'î'=>'i','ï'=>'i','ô'=>'o','ö'=>'o','ù'=>'u','û'=>'u','ü'=>'u','ç'=>'c',
            "'"=>'', '’'=>''
        ]));
        $l = preg_replace('/\s+/', ' ', $l) ?? $l;

        // Collège : 6ème, 5ème, 4ème, 3ème
        if (preg_match('/\b(6eme|5eme|4eme|3eme)\b/', $l) || str_contains($l, 'college')) {
            return 'COLLEGE';
        }

        // Lycée : 2nde/Seconde, 1ère/Première, Tle/Terminale (+ séries)
        if (preg_match('/\b(2nde?|2nd|seconde|1ere?|1re|premiere|tle|terminale|term)\b/', $l)
            || str_contains($l, 'lycee')) {
            return 'LYCEE';
        }

        return null;
    }
}

/**
 * Clause WHERE pour filtrer les niveaux du secondaire (Collège + Lycée).
 *
 * @param string $aliasColonne Ex: "nv.libelle"
 * @return string Clause du type "(... OR ... OR ...)"
 */
if (!function_exists('getWhereNiveauxSecondaire')) {
    function getWhereNiveauxSecondaire(string $aliasColonne = 'nv.libelle'): string
    {
        $mots = [
            // Collège
            '6EME', '5EME', '4EME', '3EME', 'COLLÈGE', 'COLLEGE',
            // Lycée
            '2NDE', '2ND', 'SECONDE',
            '1ERE', '1ÈRE', '1RE', 'PREMIERE', 'PREMIÈRE',
            'TLE', 'TERMINALE', 'TERM',
            'LYCÉE', 'LYCEE',
        ];
        $clauses = array_map(
            fn($m) => "$aliasColonne LIKE '%" . str_replace("'", "''", $m) . "%'",
            $mots
        );
        return '(' . implode(' OR ', $clauses) . ')';
    }
}

/**
 * Droit de saisir / modifier / supprimer des notes pour une classe et une matière :
 *  - Directeur des Études : toutes les matières (périmètre des classes de la page) ;
 *  - Enseignant : uniquement ses couples classe / matière (matieres_classes).
 */
if (!function_exists('peut_saisir_notes')) {
    function peut_saisir_notes(PDO $pdo, bool $est_de, int $id_enseignant, int $id_classe, int $id_matiere): bool
    {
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

/**
 * Construit le libellé complet d'une classe (avec série si présente).
 * Ex: "Tle D — Série D" ou "6ème 1"
 */
if (!function_exists('libelleClasseComplet')) {
    function libelleClasseComplet(array $classe): string
    {
        $lib = trim((string)($classe['libelle'] ?? ''));
        $serie = trim((string)($classe['serie'] ?? ''));
        if ($serie !== '') {
            return $lib . ' — Série ' . $serie;
        }
        return $lib;
    }
}

// ===== S'ASSURER QUE LA COLONNE id_periode EXISTE SUR evaluations =====
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM evaluations LIKE 'id_periode'");
    if (!$stmt->fetch()) {
        $pdo->exec("ALTER TABLE evaluations ADD COLUMN id_periode INT(11) NULL AFTER date_evaluation");
    }
} catch (PDOException $e) {
    error_log('[saisie_notes_college] Vérification colonne id_periode : ' . $e->getMessage());
}

// ===== DÉTERMINER LE TYPE D'UTILISATEUR =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';
$user_id = (int)$_SESSION['user_id'];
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

// ===== IDENTIFICATION : ENSEIGNANT OU DIRECTEUR DES ÉTUDES UNIQUEMENT =====
$enseignant_data = null;
$id_enseignant = 0;

if ($type_utilisateur === 'enseignant') {
    $stmt = $pdo->prepare("SELECT * FROM enseignants WHERE id_enseignant = ?");
    $stmt->execute([$user_id]);
    $enseignant = $stmt->fetch();

    if(!$enseignant || $enseignant['actif'] != 1) {
        header('Location: logout.php');
        exit;
    }

    $enseignant_data = $enseignant;
    $id_enseignant = (int)$enseignant['id_enseignant'];
} elseif (!$est_directeur_etudes) {
    header('Location: acces_refuse.php');
    exit;
}

$user_prenom = $_SESSION['prenom'] ?? ($user['prenom'] ?? ($enseignant_data['prenom'] ?? ''));
$user_nom = $_SESSION['nom'] ?? ($user['nom'] ?? ($enseignant_data['nom'] ?? ''));

// ===== CYCLE GÉNÉRIQUE (surchargé dynamiquement selon la classe sélectionnée) =====
$cycle_libelle = 'Secondaire';
$cycle_icone = 'fa-university';

// ===== RÉCUPÉRER L'ANNÉE SCOLAIRE ACTIVE =====
$stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1 ORDER BY id_annee DESC LIMIT 1");
$annee_active = $stmt->fetch();
$id_annee_active = $annee_active['id_annee'] ?? 0;

// ===== PÉRIODES DISPONIBLES =====
$periodes_par_type = [];
if ($id_annee_active > 0) {
    $stmt = $pdo->prepare("
        SELECT id_periode, libelle, type, date_debut, date_fin
        FROM periodes
        WHERE id_annee = ?
          AND type IN ('mensuel','trimestriel','annuel')
        ORDER BY FIELD(type, 'mensuel', 'trimestriel', 'annuel'), date_debut ASC, id_periode ASC
    ");
    $stmt->execute([$id_annee_active]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $periodes_par_type[$p['type']][] = $p;
    }
}

// ===== CLASSES ET MATIÈRES ACCESSIBLES (Collège + Lycée) =====
$where_niveaux = getWhereNiveauxSecondaire('nv.libelle');

if ($est_directeur_etudes) {
    // Directeur des Études : toutes les classes du secondaire
    $stmt = $pdo->query("
        SELECT DISTINCT c.id_classe, c.libelle, c.serie, nv.libelle as niveau
        FROM classes c
        JOIN niveaux nv ON c.id_niveau = nv.id_niveau
        WHERE $where_niveaux
          AND c.statut = 'ACTIVE'
        ORDER BY nv.libelle, c.libelle
    ");
    $classes_college = $stmt->fetchAll();

    // Toutes les matières
    $stmt = $pdo->query("
        SELECT DISTINCT m.id_matiere, m.libelle, m.coefficient
        FROM matieres m
        ORDER BY m.libelle
    ");
    $matieres = $stmt->fetchAll();
} else {
    // Enseignant : seulement ses classes et matières, filtrées sur le secondaire
    $stmt = $pdo->prepare("
        SELECT DISTINCT c.id_classe, c.libelle, c.serie, nv.libelle as niveau
        FROM matieres_classes mc
        JOIN classes c ON mc.id_classe = c.id_classe
        JOIN niveaux nv ON c.id_niveau = nv.id_niveau
        WHERE mc.id_enseignant = ?
          AND $where_niveaux
          AND c.statut = 'ACTIVE'
        ORDER BY nv.libelle, c.libelle
    ");
    $stmt->execute([$id_enseignant]);
    $classes_college = $stmt->fetchAll();

    $stmt = $pdo->prepare("
        SELECT DISTINCT m.id_matiere, m.libelle, m.coefficient
        FROM matieres_classes mc
        JOIN matieres m ON mc.id_matiere = m.id_matiere
        JOIN classes c ON mc.id_classe = c.id_classe
        JOIN niveaux nv ON c.id_niveau = nv.id_niveau
        WHERE mc.id_enseignant = ?
          AND $where_niveaux
          AND c.statut = 'ACTIVE'
        ORDER BY m.libelle
    ");
    $stmt->execute([$id_enseignant]);
    $matieres = $stmt->fetchAll();
}
$ids_classes_college = array_map('intval', array_column($classes_college, 'id_classe'));

// Mémoriser le niveau et la série de chaque classe (pour l'affichage dynamique)
$niveau_par_classe = [];
foreach ($classes_college as $c) {
    $niveau_par_classe[(int)$c['id_classe']] = (string)$c['niveau'];
}

// ===== TRAITEMENT DU FORMULAIRE =====
$message = '';
$erreur = '';
$evaluation_id = 0;

if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action'])) {

    // SAISIR / MODIFIER LES NOTES (saisie directe, statut VALIDE)
    if($_POST['action'] == 'saisir_notes') {
        $id_classe           = (int)($_POST['id_classe'] ?? 0);
        $id_matiere          = (int)($_POST['id_matiere'] ?? 0);
        $date_evaluation     = $_POST['date_evaluation'] ?? '';
        $libelle_evaluation  = trim($_POST['libelle_evaluation'] ?? '');
        $note_sur            = (float)($_POST['note_sur'] ?? 20);
        $id_periode          = (int)($_POST['id_periode'] ?? 0);
        $notes               = is_array($_POST['notes'] ?? null) ? $_POST['notes'] : [];
        $id_evaluation_modif = isset($_POST['id_evaluation']) ? (int)$_POST['id_evaluation'] : 0;

        if(empty($id_classe) || empty($id_matiere) || empty($date_evaluation) || empty($libelle_evaluation)) {
            $erreur = 'Veuillez remplir tous les champs obligatoires.';
        } elseif($note_sur <= 0) {
            $erreur = 'La note maximale doit être supérieure à 0.';
        } elseif($id_periode <= 0) {
            $erreur = 'Veuillez sélectionner une période (mois, trimestre ou année).';
        } elseif($id_annee_active <= 0) {
            $erreur = 'Aucune année scolaire active.';
        } else {
            $stmt = $pdo->prepare("
                SELECT id_periode, libelle, type, date_debut, date_fin
                FROM periodes
                WHERE id_periode = ? AND id_annee = ? AND type IN ('mensuel','trimestriel','annuel')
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

            if (empty($erreur)) {
                try {
                    if (!in_array($id_classe, $ids_classes_college, true)) {
                        $erreur = 'Classe non autorisée.';
                    } elseif (!peut_saisir_notes($pdo, $est_directeur_etudes, $id_enseignant, $id_classe, $id_matiere)) {
                        $erreur = 'Vous n\'êtes pas autorisé à saisir des notes pour cette classe/matière.';
                    }

                    if(!$erreur) {
                        $pdo->beginTransaction();

                        if($id_evaluation_modif > 0) {
                            $stmt = $pdo->prepare("SELECT statut, id_classe, id_matiere FROM evaluations WHERE id_evaluation = ?");
                            $stmt->execute([$id_evaluation_modif]);
                            $eval_existante = $stmt->fetch();

                            if (!$eval_existante
                                || (int)$eval_existante['id_classe'] !== $id_classe
                                || (int)$eval_existante['id_matiere'] !== $id_matiere) {
                                throw new Exception('Évaluation introuvable pour cette classe et cette matière.');
                            }

                            $id_evaluation = $id_evaluation_modif;

                            $stmt = $pdo->prepare("
                                UPDATE evaluations
                                SET libelle = ?, date_evaluation = ?, id_periode = ?, note_sur = ?,
                                    statut = 'VALIDE'
                                WHERE id_evaluation = ?
                            ");
                            $stmt->execute([$libelle_evaluation, $date_evaluation, $id_periode, $note_sur, $id_evaluation]);

                            $stmt = $pdo->prepare("DELETE FROM notes WHERE id_evaluation = ?");
                            $stmt->execute([$id_evaluation]);
                        } else {
                            $stmt = $pdo->prepare("
                                INSERT INTO evaluations (id_classe, id_matiere, libelle, date_evaluation, id_periode, note_sur, statut)
                                VALUES (?, ?, ?, ?, ?, ?, 'VALIDE')
                            ");
                            $stmt->execute([$id_classe, $id_matiere, $libelle_evaluation, $date_evaluation, $id_periode, $note_sur]);
                            $id_evaluation = (int)$pdo->lastInsertId();
                        }

                        // Seuls les élèves réellement inscrits dans la classe sont acceptés
                        $stmt = $pdo->prepare("
                            SELECT e.id_eleve
                            FROM eleves e
                            JOIN inscriptions i ON e.id_eleve = i.id_eleve
                            WHERE i.id_classe = ? AND i.id_annee = ? AND e.statut = 'ACTIF'
                        ");
                        $stmt->execute([$id_classe, $id_annee_active]);
                        $ids_eleves_classe = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

                        $stmt_note = $pdo->prepare("
                            INSERT INTO notes (id_eleve, id_evaluation, note) VALUES (?, ?, ?)
                        ");

                        $notes_inserees = 0;
                        foreach($notes as $id_eleve => $valeur) {
                            $id_eleve = (int)$id_eleve;
                            if (!in_array($id_eleve, $ids_eleves_classe, true)) continue;

                            $valeur = is_string($valeur) ? trim(str_replace(',', '.', $valeur)) : '';
                            if ($valeur === '' || !is_numeric($valeur)) continue;

                            $note = (float)$valeur;
                            if($note >= 0 && $note <= $note_sur) {
                                $stmt_note->execute([$id_eleve, $id_evaluation, $note]);
                                $notes_inserees++;
                            }
                        }

                        $pdo->commit();
                        $message = $notes_inserees . ' notes enregistrées avec succès pour l\'évaluation "'
                                 . $libelle_evaluation . '" (période : ' . $periode_choisie['libelle'] . ')';
                        $evaluation_id = $id_evaluation;
                    }
                } catch(PDOException $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    error_log('[saisie_notes_college] saisir_notes : ' . $e->getMessage());
                    $erreur = 'Une erreur est survenue lors de l\'enregistrement des notes.';
                } catch(Exception $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    $erreur = 'Erreur : ' . $e->getMessage();
                }
            }
        }
    }

    // SUPPRIMER UNE ÉVALUATION
    if($_POST['action'] == 'supprimer_evaluation') {
        $id_evaluation = (int)($_POST['id_evaluation'] ?? 0);
        try {
            $stmt = $pdo->prepare("SELECT * FROM evaluations WHERE id_evaluation = ?");
            $stmt->execute([$id_evaluation]);
            $eval = $stmt->fetch();

            if($eval
                && in_array((int)$eval['id_classe'], $ids_classes_college, true)
                && peut_saisir_notes($pdo, $est_directeur_etudes, $id_enseignant, (int)$eval['id_classe'], (int)$eval['id_matiere'])) {

                $pdo->beginTransaction();
                $pdo->prepare("DELETE FROM notes WHERE id_evaluation = ?")->execute([$id_evaluation]);
                $pdo->prepare("DELETE FROM evaluations WHERE id_evaluation = ?")->execute([$id_evaluation]);
                $pdo->commit();
                $message = "Évaluation supprimée avec succès.";
            } else {
                $erreur = "Suppression impossible : évaluation introuvable ou non autorisée.";
            }
        } catch(PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('[saisie_notes_college] supprimer_evaluation : ' . $e->getMessage());
            $erreur = 'Une erreur est survenue lors de la suppression.';
        }
    }
}

// ===== RÉCUPÉRER LES DONNÉES =====
$eleves = [];
$id_classe_selected = isset($_GET['id_classe']) ? (int)$_GET['id_classe'] : 0;
if (!in_array($id_classe_selected, $ids_classes_college, true)) {
    $id_classe_selected = 0;
}

// Adapte le badge et l'icône selon la classe sélectionnée
$cycle_classe_selectionnee = null;
if ($id_classe_selected > 0 && isset($niveau_par_classe[$id_classe_selected])) {
    $cycle_classe_selectionnee = detecterCycleSecondaire($niveau_par_classe[$id_classe_selected]);
    if ($cycle_classe_selectionnee === 'LYCEE') {
        $cycle_libelle = 'Lycée';
        $cycle_icone   = 'fa-graduation-cap';
    } elseif ($cycle_classe_selectionnee === 'COLLEGE') {
        $cycle_libelle = 'Collège';
        $cycle_icone   = 'fa-university';
    }
}

if($id_classe_selected > 0) {
    $stmt = $pdo->prepare("
        SELECT e.id_eleve, e.nom, e.prenom, e.matricule
        FROM eleves e
        JOIN inscriptions i ON e.id_eleve = i.id_eleve
        WHERE i.id_classe = ? AND i.id_annee = ? AND e.statut = 'ACTIF'
        ORDER BY e.nom, e.prenom
    ");
    $stmt->execute([$id_classe_selected, $id_annee_active]);
    $eleves = $stmt->fetchAll();
}

$evaluations_existantes = [];
if($id_classe_selected > 0) {
    $sql_eval = "
        SELECT ev.*, m.libelle as matiere_libelle,
               p.libelle AS periode_libelle, p.type AS periode_type,
               COUNT(n.id_note) as nb_notes
        FROM evaluations ev
        JOIN matieres m ON ev.id_matiere = m.id_matiere
        LEFT JOIN periodes p ON p.id_periode = ev.id_periode
        LEFT JOIN notes n ON ev.id_evaluation = n.id_evaluation
        WHERE ev.id_classe = ?
    ";
    $params_eval = [$id_classe_selected];

    // Un enseignant ne voit que les évaluations de ses matières ; le DE voit tout
    if (!$est_directeur_etudes) {
        $sql_eval .= "
          AND EXISTS (
              SELECT 1 FROM matieres_classes mc
              WHERE mc.id_classe = ev.id_classe AND mc.id_matiere = ev.id_matiere AND mc.id_enseignant = ?
          )
        ";
        $params_eval[] = $id_enseignant;
    }

    $sql_eval .= " GROUP BY ev.id_evaluation ORDER BY ev.date_evaluation DESC, ev.id_evaluation DESC";

    $stmt = $pdo->prepare($sql_eval);
    $stmt->execute($params_eval);
    $evaluations_existantes = $stmt->fetchAll();
}

$evaluation_a_modifier = null;
$notes_a_modifier = [];
if($id_classe_selected > 0 && isset($_GET['modifier']) && !empty($_GET['modifier'])) {
    $id_eval = (int)$_GET['modifier'];
    $stmt = $pdo->prepare("
        SELECT ev.*, m.libelle as matiere_libelle, m.coefficient, p.type AS periode_type
        FROM evaluations ev
        JOIN matieres m ON ev.id_matiere = m.id_matiere
        LEFT JOIN periodes p ON p.id_periode = ev.id_periode
        WHERE ev.id_evaluation = ? AND ev.id_classe = ?
    ");
    $stmt->execute([$id_eval, $id_classe_selected]);
    $evaluation_a_modifier = $stmt->fetch();

    if($evaluation_a_modifier
        && peut_saisir_notes($pdo, $est_directeur_etudes, $id_enseignant, $id_classe_selected, (int)$evaluation_a_modifier['id_matiere'])) {
        $stmt = $pdo->prepare("
            SELECT n.*, e.nom, e.prenom
            FROM notes n
            JOIN eleves e ON n.id_eleve = e.id_eleve
            WHERE n.id_evaluation = ?
        ");
        $stmt->execute([$id_eval]);
        $notes_a_modifier = $stmt->fetchAll();
    } else {
        $evaluation_a_modifier = null;
    }
}

// Messages non lus
$stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE id_destinataire = ? AND lu = 0");
$stmt->execute([$user_id]);
$non_lus = $stmt->fetch()['total'] ?? 0;

// Affichage selon le profil
$badge_role = $est_directeur_etudes ? 'Directeur des études' : 'Enseignant ' . $cycle_libelle;
$url_retour = $est_directeur_etudes ? 'javascript:history.back()' : 'admin_enseignant_dashboard.php';
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Saisie de notes Secondaire - Centre Scolaire Henri Asnath</title>

    <!-- ===== BOOTSTRAP 5 ===== -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <!-- ===== FONT AWESOME ===== -->
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">

    <!-- ===== GOOGLE FONTS ===== -->
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        .fw-black { font-weight: 900 !important; }
        .min-w-0  { min-width: 0 !important; }

        @media (min-width: 992px) { main { margin-left: 260px !important; } }

        .note-input {
            width: 90px;
            padding: 8px 12px;
            border: 2px solid #E2E8F0;
            border-radius: 8px;
            font-weight: 600;
            text-align: center;
            transition: all 0.3s ease;
        }
        .note-input:focus {
            border-color: #D4AF37;
            box-shadow: 0 0 0 3px rgba(212, 175, 55, 0.15);
            outline: none;
        }
        .note-input.success { border-color: #10B981; background: #DCFCE7; }
        .note-input.warning { border-color: #F59E0B; background: #FEF3C7; }
        .note-input.danger  { border-color: #DC2626; background: #FEE2E2; }

        @media (max-width: 768px) {
            .note-input { width: 100%; }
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
            <?php if ($est_directeur_etudes): ?>
                <?php include 'sidebar_admin_content.php'; ?>
            <?php else: ?>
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
                <a href="saisie_notes_college.php"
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
                        <span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;">
                            <?= (int)$non_lus ?>
                        </span>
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
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                Menu principal
            </p>
            <a href="admin_enseignant_dashboard.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
            </a>
            <a href="saisie_notes_college.php"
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
                    <span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;">
                        <?= (int)$non_lus ?>
                    </span>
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
                    <?php if ($cycle_classe_selectionnee === 'LYCEE'): ?>
                        <span class="badge rounded-pill fw-semibold"
                              style="background: rgba(139, 92, 246, 0.15); color: #7C3AED; font-size: 0.8rem; padding: 8px 16px;">
                            <i class="fas fa-graduation-cap me-1"></i> Lycée
                        </span>
                    <?php elseif ($cycle_classe_selectionnee === 'COLLEGE'): ?>
                        <span class="badge rounded-pill fw-semibold"
                              style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.8rem; padding: 8px 16px;">
                            <i class="fas fa-university me-1"></i> Collège
                        </span>
                    <?php endif; ?>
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

            <!-- ===== MESSAGES ===== -->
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

            <!-- ===== SÉLECTION DE LA CLASSE ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                        <i class="fas fa-filter me-2" style="color: #D4AF37;"></i>
                        Sélection de la classe
                    </h6>
                    <form method="GET" class="row g-3 align-items-end">
                        <div class="col-md-6">
                            <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                                Classe (Collège / Lycée)
                            </label>
                            <select name="id_classe" class="form-select rounded-3 border-0 shadow-sm"
                                    style="padding: 10px 14px; background: #F8FAFC;"
                                    required onchange="this.form.submit()">
                                <option value="">-- Sélectionner une classe --</option>
                                <?php foreach($classes_college as $classe):
                                    $cycle_opt = detecterCycleSecondaire((string)$classe['niveau']);
                                    $prefix = $cycle_opt === 'LYCEE' ? '[Lycée] ' : ($cycle_opt === 'COLLEGE' ? '[Collège] ' : '');
                                ?>
                                <option value="<?= (int)$classe['id_classe'] ?>" <?= ($id_classe_selected == $classe['id_classe']) ? 'selected' : '' ?>>
                                    <?= h($prefix . libelleClasseComplet($classe)) ?> (<?= h($classe['niveau']) ?>)
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <?php if($id_classe_selected > 0): ?>
                            <div class="d-flex flex-wrap gap-2">
                                <span class="badge rounded-pill fw-semibold d-inline-flex align-items-center gap-2"
                                      style="background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 0.8rem; padding: 8px 16px;">
                                    <i class="fas fa-users"></i> <?= count($eleves) ?> élève(s)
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

            <?php if($id_classe_selected > 0): ?>

            <!-- ===== ÉVALUATIONS EXISTANTES ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-history me-2" style="color: #D4AF37;"></i>
                            Évaluations existantes
                        </h6>
                        <span class="badge rounded-pill fw-semibold"
                              style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.75rem; padding: 6px 14px;">
                            <?= count($evaluations_existantes) ?>
                        </span>
                    </div>

                    <?php if(count($evaluations_existantes) > 0): ?>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Évaluation</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Matière</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Période</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Date</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Notes</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach($evaluations_existantes as $eval):
                                    $periodeColors = [
                                        'mensuel' => ['#DBEAFE', '#1E40AF'],
                                        'trimestriel' => ['#D1FAE5', '#065F46'],
                                        'annuel' => ['#FEF3C7', '#92400E'],
                                        'absente' => ['#FEE2E2', '#991B1B']
                                    ];
                                    $periode_class = !empty($eval['id_periode'])
                                        ? (($eval['periode_type'] ?? '') === 'annuel' ? 'annuel' : (($eval['periode_type'] ?? '') === 'trimestriel' ? 'trimestriel' : 'mensuel'))
                                        : 'absente';
                                    $pc = $periodeColors[$periode_class];
                                    $periode_label = !empty($eval['periode_libelle']) ? $eval['periode_libelle'] : 'Non définie';
                                ?>
                                <tr>
                                    <td><strong style="color: #0A2540;"><?= h($eval['libelle']) ?></strong></td>
                                    <td class="text-secondary small"><?= h($eval['matiere_libelle']) ?></td>
                                    <td>
                                        <span class="badge rounded-pill fw-semibold"
                                              style="background: <?= $pc[0] ?>; color: <?= $pc[1] ?>; font-size: 0.65rem; padding: 5px 10px;">
                                            <i class="fas fa-calendar-check me-1"></i>
                                            <?= h($periode_label) ?>
                                        </span>
                                    </td>
                                    <td class="text-secondary small"><?= date('d/m/Y', strtotime($eval['date_evaluation'])) ?></td>
                                    <td class="text-secondary small"><?= (int)($eval['nb_notes'] ?? 0) ?> note(s)</td>
                                    <td>
                                        <a href="?id_classe=<?= (int)$id_classe_selected ?>&modifier=<?= (int)$eval['id_evaluation'] ?>"
                                           class="btn btn-sm rounded-3 fw-semibold"
                                           style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none;">
                                            <i class="fas fa-edit"></i> Modifier
                                        </a>
                                        <form method="POST" style="display:inline;" onsubmit="return confirm('Supprimer cette évaluation et toutes ses notes ?')">
                                            <input type="hidden" name="action" value="supprimer_evaluation">
                                            <input type="hidden" name="id_evaluation" value="<?= (int)$eval['id_evaluation'] ?>">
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
                    <?php else: ?>
                    <div class="text-center py-4 text-secondary">
                        <i class="fas fa-clipboard-list" style="font-size: 2rem; color: #CBD5E1;"></i>
                        <p class="mt-2 mb-0 small fw-semibold">Aucune évaluation enregistrée pour cette classe</p>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- ===== FORMULAIRE DE SAISIE ===== -->
            <?php if (empty($periodes_par_type)): ?>
                <div class="card border-0 rounded-4 shadow-sm mb-4">
                    <div class="card-body p-4">
                        <div class="alert border-0 rounded-4 d-flex align-items-center mb-0"
                             style="background: #FEE2E2; color: #991B1B; border-left: 4px solid #DC2626 !important;">
                            <i class="fas fa-exclamation-triangle me-2"></i>
                            <span class="small fw-medium flex-grow-1">
                                Aucune période (mensuelle / trimestrielle / annuelle) n'est définie pour l'année active.
                                <?= $est_directeur_etudes ? 'Configurez les périodes dans la gestion des périodes.' : 'Contactez le Directeur des Études pour configurer les périodes.' ?>
                            </span>
                        </div>
                    </div>
                </div>
            <?php elseif(count($eleves) > 0): ?>
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                        <i class="fas fa-clipboard-list me-2" style="color: #D4AF37;"></i>
                        <?= ($evaluation_a_modifier) ? 'Modifier les notes' : 'Saisie des notes' ?>
                    </h6>

                    <form method="POST" id="notesForm">
                        <input type="hidden" name="action" value="saisir_notes">
                        <input type="hidden" name="id_classe" value="<?= (int)$id_classe_selected ?>">
                        <?php if($evaluation_a_modifier): ?>
                        <input type="hidden" name="id_evaluation" value="<?= (int)$evaluation_a_modifier['id_evaluation'] ?>">
                        <?php endif; ?>

                        <div class="row g-3 mb-4">
                            <div class="col-md-3">
                                <label class="form-label fw-semibold small">Matière</label>
                                <select name="id_matiere" class="form-select rounded-3 border-0 shadow-sm"
                                        style="padding: 10px 14px; background: #F8FAFC;"
                                        required <?= $evaluation_a_modifier ? 'disabled' : '' ?>>
                                    <option value="">-- Sélectionner --</option>
                                    <?php foreach($matieres as $matiere): ?>
                                    <option value="<?= (int)$matiere['id_matiere'] ?>" <?= ($evaluation_a_modifier && $evaluation_a_modifier['id_matiere'] == $matiere['id_matiere']) ? 'selected' : '' ?>>
                                        <?= h($matiere['libelle']) ?> (Coeff. <?= number_format($matiere['coefficient'], 1) ?>)
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                                <?php if($evaluation_a_modifier): ?>
                                <input type="hidden" name="id_matiere" value="<?= (int)$evaluation_a_modifier['id_matiere'] ?>">
                                <?php endif; ?>
                            </div>

                            <div class="col-md-3">
                                <label class="form-label fw-semibold small">Type de période <span class="text-danger">*</span></label>
                                <select id="selectTypePeriode" class="form-select rounded-3 border-0 shadow-sm"
                                        style="padding: 10px 14px; background: #F8FAFC;"
                                        required onchange="onTypePeriodeChange()">
                                    <?php foreach(['mensuel','trimestriel','annuel'] as $t):
                                        if(empty($periodes_par_type[$t])) continue;
                                        $type_selectionne = $evaluation_a_modifier && (($evaluation_a_modifier['periode_type'] ?? '') === $t);
                                    ?>
                                        <option value="<?= $t ?>" <?= $type_selectionne ? 'selected' : '' ?>><?= ucfirst($t) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="col-md-3">
                                <label class="form-label fw-semibold small">Période <span class="text-danger">*</span></label>
                                <select name="id_periode" id="selectPeriode" class="form-select rounded-3 border-0 shadow-sm"
                                        style="padding: 10px 14px; background: #F8FAFC;"
                                        required onchange="onPeriodeChange()">
                                    <option value="">-- Sélectionner --</option>
                                </select>
                                <small class="text-secondary d-block mt-1" id="periodeInfo" style="font-size: 0.75rem;">
                                    <i class="fas fa-info-circle"></i> La date doit être comprise dans la période.
                                </small>
                            </div>

                            <div class="col-md-3">
                                <label class="form-label fw-semibold small">Note sur</label>
                                <input type="number" name="note_sur" id="noteSur"
                                       class="form-control rounded-3 border-0 shadow-sm"
                                       style="padding: 10px 14px; background: #F8FAFC;"
                                       required
                                       value="<?= $evaluation_a_modifier ? h($evaluation_a_modifier['note_sur']) : '20' ?>"
                                       min="1" step="0.5">
                            </div>

                            <div class="col-md-6">
                                <label class="form-label fw-semibold small">Libellé de l'évaluation <span class="text-danger">*</span></label>
                                <input type="text" name="libelle_evaluation"
                                       class="form-control rounded-3 border-0 shadow-sm"
                                       style="padding: 10px 14px; background: #F8FAFC;"
                                       required
                                       value="<?= $evaluation_a_modifier ? h($evaluation_a_modifier['libelle']) : '' ?>"
                                       placeholder="Ex: Devoir surveillé n°1, Composition 1er Trimestre...">
                            </div>

                            <div class="col-md-3">
                                <label class="form-label fw-semibold small">Date <span class="text-danger">*</span></label>
                                <input type="date" name="date_evaluation" id="dateEvaluation"
                                       class="form-control rounded-3 border-0 shadow-sm"
                                       style="padding: 10px 14px; background: #F8FAFC;"
                                       required
                                       value="<?= $evaluation_a_modifier ? h($evaluation_a_modifier['date_evaluation']) : date('Y-m-d') ?>">
                            </div>

                            <div class="col-md-3 d-flex align-items-end">
                                <div class="w-100">
                                    <small class="text-secondary d-block" id="periodeAide" style="font-size: 0.75rem;">
                                        Choisissez d'abord le type et la période.
                                    </small>
                                </div>
                            </div>
                        </div>

                        <!-- Liste des élèves -->
                        <div class="mb-4">
                            <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                                <h6 class="fw-bold mb-0" style="color: #0A2540;">
                                    <i class="fas fa-users me-2" style="color: #D4AF37;"></i>
                                    Élèves (<?= count($eleves) ?>)
                                </h6>
                                <span class="badge rounded-pill fw-semibold"
                                      style="background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 0.8rem; padding: 8px 16px;">
                                    <i class="fas fa-chart-line me-1"></i> Moyenne: <span id="moyenneValue">--</span>
                                </span>
                            </div>

                            <div class="row g-3 mb-3" id="statsRow" style="display: none;">
                                <div class="col-6 col-md-3">
                                    <div class="text-center p-3 rounded-3" style="background: #F8FAFC;">
                                        <div class="fw-bold" style="color: #0A2540; font-size: 1.3rem;" id="maxNote">--</div>
                                        <div class="small text-secondary fw-semibold">Note max</div>
                                    </div>
                                </div>
                                <div class="col-6 col-md-3">
                                    <div class="text-center p-3 rounded-3" style="background: #F8FAFC;">
                                        <div class="fw-bold" style="color: #0A2540; font-size: 1.3rem;" id="minNote">--</div>
                                        <div class="small text-secondary fw-semibold">Note min</div>
                                    </div>
                                </div>
                                <div class="col-6 col-md-3">
                                    <div class="text-center p-3 rounded-3" style="background: #F8FAFC;">
                                        <div class="fw-bold" style="color: #059669; font-size: 1.3rem;" id="superieur10">--</div>
                                        <div class="small text-secondary fw-semibold">≥ 10</div>
                                    </div>
                                </div>
                                <div class="col-6 col-md-3">
                                    <div class="text-center p-3 rounded-3" style="background: #F8FAFC;">
                                        <div class="fw-bold" style="color: #DC2626; font-size: 1.3rem;" id="inferieur10">--</div>
                                        <div class="small text-secondary fw-semibold">&lt; 10</div>
                                    </div>
                                </div>
                            </div>

                            <div class="table-responsive">
                                <table class="table table-hover align-middle mb-0">
                                    <thead>
                                        <tr>
                                            <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem; width:50px;">#</th>
                                            <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Élève</th>
                                            <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Matricule</th>
                                            <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem; min-width:120px;">
                                                Note / <span id="noteSurDisplay">20</span>
                                            </th>
                                            <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem; min-width:200px;">Commentaire</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php $i = 1; foreach($eleves as $eleve):
                                            $note_existante = '';
                                            if($evaluation_a_modifier) {
                                                foreach($notes_a_modifier as $n) {
                                                    if($n['id_eleve'] == $eleve['id_eleve']) {
                                                        $note_existante = $n['note'];
                                                        break;
                                                    }
                                                }
                                            }
                                        ?>
                                        <tr>
                                            <td class="text-secondary small"><?= $i++ ?></td>
                                            <td><strong style="color: #0A2540;"><?= h($eleve['prenom'] . ' ' . $eleve['nom']) ?></strong></td>
                                            <td><code style="color: #B8941F; background: rgba(212, 175, 55, 0.1); padding: 2px 8px; border-radius: 6px;"><?= h($eleve['matricule']) ?></code></td>
                                            <td>
                                                <input type="number" name="notes[<?= (int)$eleve['id_eleve'] ?>]"
                                                       class="note-input"
                                                       min="0"
                                                       max="<?= $evaluation_a_modifier ? (float)$evaluation_a_modifier['note_sur'] : 20 ?>"
                                                       step="0.25"
                                                       placeholder="--"
                                                       value="<?= $note_existante !== '' ? number_format($note_existante, 2, '.', '') : '' ?>"
                                                       onchange="updateNoteStyle(this); calculerStats()">
                                            </td>
                                            <td>
                                                <input type="text" name="commentaires[<?= (int)$eleve['id_eleve'] ?>]"
                                                       class="form-control form-control-sm rounded-3 border-0"
                                                       style="background: #F8FAFC; padding: 8px 12px;"
                                                       placeholder="Remarques sur la copie..."
                                                       value="">
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <div class="d-flex gap-2 flex-wrap">
                            <button type="submit" class="btn rounded-pill fw-semibold px-4"
                                    style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 12px 24px;">
                                <i class="fas fa-save me-1"></i>
                                <?= $evaluation_a_modifier ? 'Modifier les notes' : 'Enregistrer les notes' ?>
                            </button>
                            <?php if($evaluation_a_modifier): ?>
                            <a href="?id_classe=<?= (int)$id_classe_selected ?>"
                               class="btn rounded-pill fw-semibold px-4"
                               style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none; padding: 12px 24px;">
                                <i class="fas fa-times me-1"></i> Annuler
                            </a>
                            <?php endif; ?>
                            <button type="reset" class="btn rounded-pill fw-semibold px-4"
                                    style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none; padding: 12px 24px;">
                                <i class="fas fa-undo me-1"></i> Réinitialiser
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            <?php else: ?>
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-5 text-center">
                    <i class="fas fa-users" style="font-size: 3rem; color: #CBD5E1;"></i>
                    <h6 class="mt-3 fw-bold" style="color: #0A2540;">Aucun élève dans cette classe</h6>
                    <p class="text-secondary small mb-0">Vérifiez les inscriptions de la classe pour l'année <?= h($annee_active['libelle'] ?? 'en cours') ?>.</p>
                </div>
            </div>
            <?php endif; ?>

            <?php else: ?>
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-5 text-center">
                    <i class="fas fa-hand-pointer" style="font-size: 3rem; color: #CBD5E1;"></i>
                    <h6 class="mt-3 fw-bold" style="color: #0A2540;">Sélectionnez une classe</h6>
                    <p class="text-secondary small mb-0">Choisissez une classe dans le menu déroulant ci-dessus pour commencer la saisie.</p>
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

<script>
// ===== PÉRIODES PHP → JS =====
const PERIODES_PAR_TYPE = <?= json_encode($periodes_par_type, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '{}' ?>;
const PERIODE_PRESELECTIONNEE = <?= $evaluation_a_modifier && !empty($evaluation_a_modifier['id_periode']) ? (int)$evaluation_a_modifier['id_periode'] : 0 ?>;

function onTypePeriodeChange() {
    const typeSelect = document.getElementById('selectTypePeriode');
    const periodeSelect = document.getElementById('selectPeriode');
    if (!typeSelect || !periodeSelect) return;

    const type = typeSelect.value;
    const liste = PERIODES_PAR_TYPE[type] || [];

    periodeSelect.innerHTML = '<option value="">-- Sélectionner --</option>';
    liste.forEach(function(p) {
        const opt = document.createElement('option');
        opt.value = p.id_periode;
        opt.textContent = p.libelle;
        opt.setAttribute('data-debut', p.date_debut || '');
        opt.setAttribute('data-fin', p.date_fin || '');
        opt.setAttribute('data-type', p.type);
        periodeSelect.appendChild(opt);
    });

    if (PERIODE_PRESELECTIONNEE > 0) {
        const exists = liste.find(p => parseInt(p.id_periode) === PERIODE_PRESELECTIONNEE);
        if (exists) periodeSelect.value = PERIODE_PRESELECTIONNEE;
    }

    onPeriodeChange();
}

function onPeriodeChange() {
    const periodeSelect = document.getElementById('selectPeriode');
    const dateInput = document.getElementById('dateEvaluation');
    const info = document.getElementById('periodeInfo');
    if (!periodeSelect || !dateInput) return;

    const option = periodeSelect.options[periodeSelect.selectedIndex];
    const debut = option ? option.getAttribute('data-debut') : '';
    const fin = option ? option.getAttribute('data-fin') : '';
    const libelle = option ? option.textContent.trim() : '';

    if (!debut || !fin) {
        dateInput.removeAttribute('min');
        dateInput.removeAttribute('max');
        if (info) info.innerHTML = '<i class="fas fa-info-circle"></i> La date doit être comprise dans la période.';
        return;
    }

    dateInput.min = debut;
    dateInput.max = fin;

    const v = dateInput.value;
    if (v && (v < debut || v > fin)) dateInput.value = debut;

    if (info) {
        info.innerHTML = '<i class="fas fa-check-circle" style="color: #10B981;"></i> '
                       + libelle + ' — du ' + formatDateFr(debut) + ' au ' + formatDateFr(fin);
    }
}

function formatDateFr(iso) {
    if (!iso) return '';
    const [y, m, d] = iso.split('-');
    return `${d}/${m}/${y}`;
}

function updateNoteStyle(input) {
    const value = parseFloat(input.value);
    input.classList.remove('success', 'danger', 'warning');
    if(!isNaN(value) && value >= 0) {
        const maxNote = parseFloat(document.getElementById('noteSur')?.value || 20);
        const pourcentage = (value / maxNote) * 100;
        if(pourcentage >= 80) input.classList.add('success');
        else if(pourcentage >= 50) input.classList.add('warning');
        else input.classList.add('danger');
    }
}

function majNoteSur() {
    const noteSur = document.getElementById('noteSur');
    if (!noteSur) return;
    const max = parseFloat(noteSur.value) || 20;
    document.querySelectorAll('.note-input').forEach(function(i) { i.max = max; });
    const affichage = document.getElementById('noteSurDisplay');
    if (affichage) affichage.textContent = noteSur.value || '20';
}

function calculerStats() {
    const noteInputs = document.querySelectorAll('.note-input');
    let total = 0, count = 0, max = -Infinity, min = Infinity, superieur10 = 0, inferieur10 = 0;
    const maxNote = parseFloat(document.getElementById('noteSur')?.value || 20);
    const seuil = maxNote / 2;

    noteInputs.forEach(input => {
        const value = parseFloat(input.value);
        if(!isNaN(value) && value >= 0 && value <= maxNote) {
            total += value; count++;
            if(value > max) max = value;
            if(value < min) min = value;
            if(value >= seuil) superieur10++; else inferieur10++;
        }
    });

    const moyenneElement = document.getElementById('moyenneValue');
    const statsRow = document.getElementById('statsRow');
    if (!statsRow) return;

    if(count > 0) {
        if (moyenneElement) moyenneElement.textContent = (total / count).toFixed(2);
        statsRow.style.display = 'flex';
        document.getElementById('maxNote').textContent = max.toFixed(2);
        document.getElementById('minNote').textContent = min.toFixed(2);
        document.getElementById('superieur10').textContent = superieur10;
        document.getElementById('inferieur10').textContent = inferieur10;
    } else {
        if (moyenneElement) moyenneElement.textContent = '--';
        statsRow.style.display = 'none';
    }
}

document.addEventListener('DOMContentLoaded', function() {
    const noteSurInput = document.getElementById('noteSur');
    if (noteSurInput) {
        noteSurInput.addEventListener('change', function() { majNoteSur(); calculerStats(); });
        noteSurInput.addEventListener('input', majNoteSur);
        majNoteSur();
    }
    onTypePeriodeChange();
    setTimeout(calculerStats, 300);
});
</script>

</body>
</html>+