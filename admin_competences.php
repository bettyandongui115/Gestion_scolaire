<?php
// admin_competences.php - Gestion des compétences (Préscolaire & Crèche)
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// =====================================================================
// OUTILS
// =====================================================================

/** Échappement HTML sûr (guillemets simples inclus). */
function h($v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

/** Lit un champ POST texte (ignore les tableaux injectés). */
function post(string $cle): string
{
    $v = $_POST[$cle] ?? '';
    return is_string($v) ? trim($v) : '';
}

function longueur(string $s): int
{
    return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
}

function normaliserType(string $t): string
{
    return $t === 'PSYCHOLOGIQUE' ? 'PSYCHOLOGIQUE' : 'PEDAGOGIQUE';
}

/** [libellé affiché, fond, texte] */
function infoType(?string $type): array
{
    return $type === 'PSYCHOLOGIQUE'
        ? ['Psychologique', '#FEF3C7', '#92400E']
        : ['Pédagogique', '#DBEAFE', '#1E40AF'];
}

/** Placeholders "?,?,?" pour un IN (...). Liste vide => NULL (aucun résultat). */
function placeholders(array $ids): string
{
    return $ids ? implode(',', array_fill(0, count($ids), '?')) : 'NULL';
}

// ===== FONCTION POUR DÉTERMINER SI UN NIVEAU EST CRÈCHE OU PRÉSCOLAIRE =====
/**
 * Mots-clés qui identifient un niveau Crèche / Préscolaire.
 * Comparés sans accents, sans majuscules et sans ponctuation.
 * Ajoutez ici les noms utilisés dans votre table « niveaux ».
 */
const MOTS_CLES_NIVEAUX = [
    'creche',
    'prescolaire',
    'pre scolaire',
    'maternelle',
    'petite section',
    'moyenne section',
    'grande section',
];

/** Minuscules, sans accents ni ponctuation : "Pré-scolaire" => "pre scolaire". */
function normaliserTexte($s): string
{
    $s = trim((string)$s);
    $s = function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);

    if (class_exists('Normalizer')) {
        $n = Normalizer::normalize($s, Normalizer::FORM_D);
        if ($n !== false) {
            $s = preg_replace('/\p{Mn}+/u', '', $n) ?? $n;
        }
    } else {
        $s = strtr($s, [
            'à' => 'a', 'â' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c',
        ]);
    }

    return trim(preg_replace('/[^a-z0-9]+/', ' ', $s));
}

function estCrecheOuPrescolaire($libelle)
{
    $texte = normaliserTexte($libelle);
    foreach (MOTS_CLES_NIVEAUX as $mot) {
        if (strpos($texte, $mot) !== false) {
            return true;
        }
    }
    return false;
}

// ===== PROTECTION CSRF =====
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

// =====================================================================
// VÉRIFICATION DES ACCÈS
// =====================================================================
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$user_id = (int)$_SESSION['user_id'];
$roles_autorises = ['DIRECTEUR_ETUDES', 'PROMOTEUR', 'DG', 'DGA', 'DAF'];
$acces_autorise = false;
$role_nom = '';

if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("SELECT r.nom_role FROM utilisateurs u JOIN roles r ON u.id_role=r.id_role WHERE u.id_utilisateur=?");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch();
} elseif ($type_utilisateur === 'personnel') {
    $stmt = $pdo->prepare("SELECT r.nom_role FROM personnel_administratif p LEFT JOIN roles r ON p.id_role=r.id_role WHERE p.id_personnel=? AND p.actif=1");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch();
} else {
    $role = false;
}

if ($role && in_array($role['nom_role'], $roles_autorises, true)) {
    $acces_autorise = true;
    $role_nom = $role['nom_role'];
}

if (!$acces_autorise) {
    header('Location: acces_refuse.php');
    exit;
}

// Récupérer les infos de l'utilisateur
if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur=?");
} else {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel=?");
}
$stmt->execute([$user_id]);
$user = $stmt->fetch() ?: [];

// =====================================================================
// TABLES (à déplacer idéalement dans un script de migration SQL)
// =====================================================================
try {
    $stmt = $pdo->query("SHOW TABLES LIKE 'competences'");
    if (!$stmt->fetch()) {
        $pdo->exec("
            CREATE TABLE competences (
                id_competence INT(11) NOT NULL AUTO_INCREMENT,
                id_niveau INT(11) NOT NULL,
                libelle VARCHAR(150) NOT NULL,
                type_competence ENUM('PEDAGOGIQUE','PSYCHOLOGIQUE') NOT NULL DEFAULT 'PEDAGOGIQUE',
                PRIMARY KEY (id_competence),
                UNIQUE KEY uniq_competence_niveau (id_niveau, libelle),
                CONSTRAINT fk_competence_niveau FOREIGN KEY (id_niveau) REFERENCES niveaux(id_niveau) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    } else {
        $stmt = $pdo->query("SHOW COLUMNS FROM competences LIKE 'type_competence'");
        if (!$stmt->fetch()) {
            $pdo->exec("ALTER TABLE competences ADD COLUMN type_competence ENUM('PEDAGOGIQUE','PSYCHOLOGIQUE') NOT NULL DEFAULT 'PEDAGOGIQUE' AFTER libelle");
        }
    }

    $stmt = $pdo->query("SHOW TABLES LIKE 'competences_enseignants'");
    if (!$stmt->fetch()) {
        $pdo->exec("
            CREATE TABLE competences_enseignants (
                id_competence_enseignant INT(11) NOT NULL AUTO_INCREMENT,
                id_competence INT(11) NOT NULL,
                id_enseignant INT(11) NOT NULL,
                id_classe INT(11) NOT NULL,
                date_attribution DATETIME DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id_competence_enseignant),
                UNIQUE KEY unique_competence_enseignant_classe (id_competence, id_enseignant, id_classe),
                KEY fk_ce_enseignant (id_enseignant),
                KEY fk_ce_classe (id_classe),
                CONSTRAINT fk_ce_competence FOREIGN KEY (id_competence) REFERENCES competences(id_competence) ON DELETE CASCADE,
                CONSTRAINT fk_ce_enseignant FOREIGN KEY (id_enseignant) REFERENCES enseignants(id_enseignant) ON DELETE CASCADE,
                CONSTRAINT fk_ce_classe FOREIGN KEY (id_classe) REFERENCES classes(id_classe) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }
} catch (PDOException $e) {
    error_log('[admin_competences] Création/vérification des tables : ' . $e->getMessage());
}

// =====================================================================
// NIVEAUX AUTORISÉS (Crèche / Préscolaire) - calculés AVANT les actions
// pour pouvoir valider toutes les données reçues.
// =====================================================================
$niveaux = [];
$tous_niveaux = [];
foreach ($pdo->query("SELECT id_niveau, libelle FROM niveaux ORDER BY libelle") as $niv) {
    $tous_niveaux[] = $niv['libelle'];
    if (estCrecheOuPrescolaire($niv['libelle'])) {
        $niveaux[] = $niv;
    }
}
$ids_niveaux = array_map('intval', array_column($niveaux, 'id_niveau'));
$in = placeholders($ids_niveaux);

// =====================================================================
// ACTIONS (chaque action retourne [type, message] : 'succes' ou 'erreur')
// =====================================================================

function actionAjouter(PDO $pdo, array $ids): array
{
    $id_niveau = (int)($_POST['id_niveau'] ?? 0);
    $libelle = post('libelle');
    $type = normaliserType(post('type_competence'));

    if ($libelle === '') {
        return ['erreur', 'Le libellé de la compétence est obligatoire.'];
    }
    if (longueur($libelle) > 150) {
        return ['erreur', 'Le libellé ne doit pas dépasser 150 caractères.'];
    }
    if (!in_array($id_niveau, $ids, true)) {
        return ['erreur', 'Veuillez sélectionner un niveau valide (Crèche ou Préscolaire).'];
    }

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM competences WHERE LOWER(TRIM(libelle))=LOWER(TRIM(?)) AND id_niveau=?");
    $stmt->execute([$libelle, $id_niveau]);
    if ((int)$stmt->fetchColumn() > 0) {
        return ['erreur', 'Cette compétence existe déjà pour ce niveau.'];
    }

    try {
        $stmt = $pdo->prepare("INSERT INTO competences (id_niveau, libelle, type_competence) VALUES (?, ?, ?)");
        $stmt->execute([$id_niveau, $libelle, $type]);
    } catch (PDOException $e) {
        if (($e->errorInfo[1] ?? 0) == 1062) {
            return ['erreur', 'Cette compétence existe déjà pour ce niveau.'];
        }
        throw $e;
    }
    return ['succes', 'Compétence ajoutée avec succès !'];
}

function actionModifier(PDO $pdo, array $ids): array
{
    $id_competence = (int)($_POST['id_competence'] ?? 0);
    $id_niveau = (int)($_POST['id_niveau'] ?? 0);
    $libelle = post('libelle');
    $type = normaliserType(post('type_competence'));

    // La compétence doit exister ET appartenir à la Crèche / au Préscolaire
    $stmt = $pdo->prepare("SELECT id_niveau FROM competences WHERE id_competence=?");
    $stmt->execute([$id_competence]);
    $actuelle = $stmt->fetch();
    if (!$actuelle || !in_array((int)$actuelle['id_niveau'], $ids, true)) {
        return ['erreur', 'Compétence invalide.'];
    }
    if ($libelle === '') {
        return ['erreur', 'Le libellé de la compétence est obligatoire.'];
    }
    if (longueur($libelle) > 150) {
        return ['erreur', 'Le libellé ne doit pas dépasser 150 caractères.'];
    }
    if (!in_array($id_niveau, $ids, true)) {
        return ['erreur', 'Veuillez sélectionner un niveau valide (Crèche ou Préscolaire).'];
    }

    // Changer de niveau rendrait incohérentes les attributions existantes (classe d'un autre niveau)
    if ($id_niveau !== (int)$actuelle['id_niveau']) {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM competences_enseignants WHERE id_competence=?");
        $stmt->execute([$id_competence]);
        if ((int)$stmt->fetchColumn() > 0) {
            return ['erreur', 'Impossible de changer le niveau : cette compétence est déjà attribuée. Supprimez d\'abord ses attributions.'];
        }
    }

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM competences WHERE LOWER(TRIM(libelle))=LOWER(TRIM(?)) AND id_niveau=? AND id_competence!=?");
    $stmt->execute([$libelle, $id_niveau, $id_competence]);
    if ((int)$stmt->fetchColumn() > 0) {
        return ['erreur', 'Une autre compétence porte déjà ce nom pour ce niveau.'];
    }

    try {
        $stmt = $pdo->prepare("UPDATE competences SET id_niveau=?, libelle=?, type_competence=? WHERE id_competence=?");
        $stmt->execute([$id_niveau, $libelle, $type, $id_competence]);
    } catch (PDOException $e) {
        if (($e->errorInfo[1] ?? 0) == 1062) {
            return ['erreur', 'Une autre compétence porte déjà ce nom pour ce niveau.'];
        }
        throw $e;
    }
    return ['succes', 'Compétence modifiée avec succès !'];
}

function actionSupprimer(PDO $pdo, array $ids): array
{
    $id_competence = (int)($_POST['id_competence'] ?? 0);
    $in = placeholders($ids);

    // Les attributions liées sont supprimées automatiquement (ON DELETE CASCADE)
    $stmt = $pdo->prepare("DELETE FROM competences WHERE id_competence=? AND id_niveau IN ($in)");
    $stmt->execute(array_merge([$id_competence], $ids));

    if ($stmt->rowCount() === 0) {
        return ['erreur', 'Compétence introuvable.'];
    }
    return ['succes', 'Compétence supprimée avec succès.'];
}

function actionAttribuer(PDO $pdo, array $ids): array
{
    $id_competence = (int)($_POST['id_competence'] ?? 0);
    $id_enseignant = (int)($_POST['id_enseignant'] ?? 0);
    $id_classe = (int)($_POST['id_classe'] ?? 0);
    $in = placeholders($ids);

    if ($id_competence <= 0 || $id_enseignant <= 0 || $id_classe <= 0) {
        return ['erreur', 'Veuillez remplir tous les champs.'];
    }

    $stmt = $pdo->prepare("SELECT id_niveau FROM competences WHERE id_competence=? AND id_niveau IN ($in)");
    $stmt->execute(array_merge([$id_competence], $ids));
    $competence = $stmt->fetch();
    if (!$competence) {
        return ['erreur', 'La compétence sélectionnée est invalide.'];
    }

    $stmt = $pdo->prepare("SELECT id_enseignant FROM enseignants WHERE id_enseignant=? AND actif=1 AND id_niveau IN ($in)");
    $stmt->execute(array_merge([$id_enseignant], $ids));
    if (!$stmt->fetch()) {
        return ['erreur', 'L\'enseignant sélectionné est introuvable ou inactif.'];
    }

    $stmt = $pdo->prepare("SELECT id_classe, id_niveau FROM classes WHERE id_classe=?");
    $stmt->execute([$id_classe]);
    $classe = $stmt->fetch();
    if (!$classe) {
        return ['erreur', 'La classe sélectionnée est invalide.'];
    }
    if ((int)$classe['id_niveau'] !== (int)$competence['id_niveau']) {
        return ['erreur', 'Cette compétence n\'appartient pas au niveau de la classe sélectionnée.'];
    }

    try {
        $stmt = $pdo->prepare("INSERT INTO competences_enseignants (id_competence, id_enseignant, id_classe) VALUES (?, ?, ?)");
        $stmt->execute([$id_competence, $id_enseignant, $id_classe]);
    } catch (PDOException $e) {
        if (($e->errorInfo[1] ?? 0) == 1062) {
            return ['erreur', 'Cette compétence est déjà attribuée à cet enseignant pour cette classe.'];
        }
        throw $e; // journalisé plus bas, sans afficher les détails SQL à l'utilisateur
    }
    return ['succes', 'Compétence attribuée avec succès à l\'enseignant !'];
}

function actionSupprimerAttribution(PDO $pdo, array $ids): array
{
    $id = (int)($_POST['id_competence_enseignant'] ?? 0);
    $in = placeholders($ids);

    $stmt = $pdo->prepare("
        DELETE ce FROM competences_enseignants ce
        JOIN competences c ON ce.id_competence = c.id_competence
        WHERE ce.id_competence_enseignant = ? AND c.id_niveau IN ($in)
    ");
    $stmt->execute(array_merge([$id], $ids));

    if ($stmt->rowCount() === 0) {
        return ['erreur', 'Attribution introuvable.'];
    }
    return ['succes', 'Attribution supprimée avec succès.'];
}

// ===== TRAITEMENT DES FORMULAIRES (POST uniquement + CSRF + Post/Redirect/Get) =====
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $resultat = ['erreur', 'Requête invalide ou session expirée. Veuillez réessayer.'];

    if (hash_equals($csrf, (string)($_POST['csrf_token'] ?? ''))) {
        try {
            switch ($_POST['action'] ?? '') {
                case 'ajouter_competence':
                    $resultat = actionAjouter($pdo, $ids_niveaux);
                    break;
                case 'modifier_competence':
                    $resultat = actionModifier($pdo, $ids_niveaux);
                    break;
                case 'supprimer_competence':
                    $resultat = actionSupprimer($pdo, $ids_niveaux);
                    break;
                case 'attribuer_competence':
                    $resultat = actionAttribuer($pdo, $ids_niveaux);
                    break;
                case 'supprimer_attribution':
                    $resultat = actionSupprimerAttribution($pdo, $ids_niveaux);
                    break;
                default:
                    $resultat = ['erreur', 'Action inconnue.'];
            }
        } catch (PDOException $e) {
            error_log('[admin_competences] ' . $e->getMessage());
            $resultat = ['erreur', 'Une erreur est survenue. Veuillez réessayer.'];
        }
    }

    $_SESSION['flash'] = $resultat;
    header('Location: admin_competences.php');
    exit;
}

// ===== MESSAGES FLASH =====
$message = '';
$erreur = '';
if (!empty($_SESSION['flash'])) {
    [$flash_type, $flash_texte] = $_SESSION['flash'];
    if ($flash_type === 'succes') {
        $message = $flash_texte;
    } else {
        $erreur = $flash_texte;
    }
    unset($_SESSION['flash']);
}

// Diagnostic : aucun niveau reconnu => toute la page serait vide sans explication
if (!$niveaux && $erreur === '') {
    $erreur = $tous_niveaux
        ? 'Aucun niveau Crèche/Préscolaire reconnu. Niveaux présents en base : ' . implode(', ', $tous_niveaux)
          . '. Le nom du niveau doit contenir l\'un de ces mots : ' . implode(', ', MOTS_CLES_NIVEAUX)
          . ' (liste MOTS_CLES_NIVEAUX en haut du fichier).'
        : 'La table « niveaux » est vide : ajoutez d\'abord les niveaux (Crèche, Préscolaire...).';
}

// =====================================================================
// RÉCUPÉRATION DES DONNÉES
// =====================================================================

// Compétences
$stmt = $pdo->prepare("
    SELECT c.id_competence, c.id_niveau, c.libelle, c.type_competence,
           n.libelle AS niveau_libelle,
           (SELECT COUNT(*) FROM competences_enseignants ce WHERE ce.id_competence = c.id_competence) AS nb_attributions
    FROM competences c
    LEFT JOIN niveaux n ON c.id_niveau = n.id_niveau
    WHERE c.id_niveau IN ($in)
    ORDER BY n.libelle, c.libelle
");
$stmt->execute($ids_niveaux);
$competences = $stmt->fetchAll();

// Enseignants de la Crèche et du Préscolaire
$stmt = $pdo->prepare("
    SELECT e.id_enseignant, e.nom, e.prenom, e.id_niveau, n.libelle AS niveau_libelle
    FROM enseignants e
    LEFT JOIN niveaux n ON e.id_niveau = n.id_niveau
    WHERE e.actif = 1 AND e.id_niveau IN ($in)
    ORDER BY n.libelle, e.nom ASC
");
$stmt->execute($ids_niveaux);
$enseignants = $stmt->fetchAll();

// Classes
$stmt = $pdo->prepare("
    SELECT c.id_classe, c.libelle, c.id_niveau, n.libelle AS niveau_libelle
    FROM classes c
    LEFT JOIN niveaux n ON c.id_niveau = n.id_niveau
    WHERE c.id_niveau IN ($in)
    ORDER BY n.libelle, c.libelle
");
$stmt->execute($ids_niveaux);
$classes = $stmt->fetchAll();

// Attributions
$stmt = $pdo->prepare("
    SELECT ce.id_competence_enseignant, ce.id_enseignant,
           c.libelle AS competence_libelle,
           c.type_competence,
           n.libelle AS niveau_libelle,
           e.nom AS enseignant_nom,
           e.prenom AS enseignant_prenom,
           cl.libelle AS classe_libelle
    FROM competences_enseignants ce
    JOIN competences c ON ce.id_competence = c.id_competence
    JOIN enseignants e ON ce.id_enseignant = e.id_enseignant
    JOIN classes cl ON ce.id_classe = cl.id_classe
    LEFT JOIN niveaux n ON c.id_niveau = n.id_niveau
    WHERE c.id_niveau IN ($in)
    ORDER BY n.libelle, c.libelle, e.nom
");
$stmt->execute($ids_niveaux);
$attributions = $stmt->fetchAll();

// Regroupement par enseignant (évite une requête SQL par enseignant dans l'onglet "Enseignants")
$attr_par_ens = [];
foreach ($attributions as $a) {
    $attr_par_ens[(int)$a['id_enseignant']][] = $a;
}

// Statistiques
$total_competences = count($competences);
$total_attributions = count($attributions);

// Messages non lus (utilisé par la sidebar)
$stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE id_destinataire = ? AND lu = 0");
$stmt->execute([$user_id]);
$non_lus = $stmt->fetch()['total'] ?? 0;
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestion des compétences - Centre Scolaire Henri Asnath</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        /* Classes utilisées dans la page mais absentes de Bootstrap */
        .fw-black { font-weight: 900 !important; }
        .min-w-0  { min-width: 0 !important; }

        @media (min-width: 992px) { main { margin-left: 260px !important; } }

        /* Boutons et en-têtes de tableaux */
        .btn-gold { background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); border: none; color: #fff; }
        .btn-gold:hover, .btn-gold:focus { color: #fff; filter: brightness(1.06); }
        .tbl-head th { background: #0A2540; color: #fff; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none; }

        /* Onglets : l'état actif est géré par la classe .active (et non par un style inline) */
        .nav-pills .nav-link { color: #64748B; }
        .nav-pills .nav-link.active { background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: #fff; }
        .nav-pills .nav-link .tab-count { background: #F1F5F9; color: #475569; }
        .nav-pills .nav-link.active .tab-count { background: rgba(255, 255, 255, 0.25); color: #fff; }
    </style>
</head>
<body style="font-family: 'Inter', sans-serif; background: #F1F5F9; color: #1e293b;">

<div class="d-flex" style="min-height: 100vh;">

    <!-- ===== SIDEBAR MOBILE ===== -->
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
            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="offcanvas" aria-label="Fermer"></button>
        </div>
        <div class="offcanvas-body p-0">
            <?php include 'sidebar_admin_content.php'; ?>
        </div>
    </div>

    <!-- ===== SIDEBAR DESKTOP ===== -->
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
                    <?= h(strtoupper(substr($user['prenom'] ?? 'A', 0, 1) . substr($user['nom'] ?? 'U', 0, 1))) ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= h(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? 'Utilisateur')) ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        <?= h(str_replace('_', ' ', $role_nom ?: 'Administrateur')) ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <?php include 'sidebar_admin_content.php'; ?>
        </nav>

        <div class="p-3 border-top border-white border-opacity-10">
            <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;">
                <i class="fas fa-right-from-bracket" style="width: 20px; text-align: center;"></i>
                Déconnexion
            </a>
        </div>
    </aside>

    <!-- ===== CONTENU PRINCIPAL ===== -->
    <main class="flex-grow-1" style="min-width: 0;">

        <div class="p-3 p-lg-4">

            <!-- ===== TOP BAR ===== -->
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
                <div class="d-flex align-items-center gap-3">
                    <button class="btn d-lg-none border-0 p-2" type="button"
                            data-bs-toggle="offcanvas" data-bs-target="#sidebarMobile" aria-label="Ouvrir le menu"
                            style="background: white; box-shadow: 0 2px 10px rgba(0,0,0,0.08);">
                        <i class="fas fa-bars" style="color: #0A2540; font-size: 1.2rem;"></i>
                    </button>

                    <div>
                        <h4 class="fw-black mb-1" style="font-family: 'Playfair Display', serif; color: #0A2540;">
                            <i class="fas fa-tasks me-2" style="color: #D4AF37;"></i>
                            Gestion des compétences
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-info-circle me-1" style="color: #D4AF37;"></i>
                            Compétences pour la Crèche et le Préscolaire
                        </p>
                    </div>
                </div>

                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <button class="btn btn-gold btn-sm rounded-pill fw-semibold" style="padding: 8px 20px;"
                            data-bs-toggle="modal" data-bs-target="#ajouterModal">
                        <i class="fas fa-plus me-1"></i> Ajouter une compétence
                    </button>
                    <a href="logout.php" class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(220, 38, 38, 0.08); color: #DC2626; border: 1px solid rgba(220, 38, 38, 0.15); padding: 8px 18px;">
                        <i class="fas fa-sign-out-alt me-1"></i> Déconnexion
                    </a>
                </div>
            </div>

            <!-- ===== ALERTES ===== -->
            <?php if ($message): ?>
            <div class="alert border-0 rounded-4 d-flex align-items-center mb-3"
                 style="background: #DCFCE7; color: #166534; border-left: 4px solid #10B981 !important;">
                <i class="fas fa-check-circle me-2"></i>
                <span class="small fw-medium flex-grow-1"><?= h($message) ?></span>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Fermer"></button>
            </div>
            <?php endif; ?>
            <?php if ($erreur): ?>
            <div class="alert border-0 rounded-4 d-flex align-items-center mb-3"
                 style="background: #FEE2E2; color: #991B1B; border-left: 4px solid #DC2626 !important;">
                <i class="fas fa-exclamation-circle me-2"></i>
                <span class="small fw-medium flex-grow-1"><?= h($erreur) ?></span>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Fermer"></button>
            </div>
            <?php endif; ?>

            <!-- ===== STATISTIQUES ===== -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(139, 92, 246, 0.12); color: #7C3AED; font-size: 1.3rem;">
                                <i class="fas fa-tasks"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;"><?= (int)$total_competences ?></div>
                        <div class="small text-secondary fw-semibold">Compétences</div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(236, 72, 153, 0.12); color: #DB2777; font-size: 1.3rem;">
                                <i class="fas fa-user-tag"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;"><?= (int)$total_attributions ?></div>
                        <div class="small text-secondary fw-semibold">Attributions</div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(59, 130, 246, 0.12); color: #2563EB; font-size: 1.3rem;">
                                <i class="fas fa-users"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;"><?= count($enseignants) ?></div>
                        <div class="small text-secondary fw-semibold">Enseignants</div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.3rem;">
                                <i class="fas fa-school"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;"><?= count($classes) ?></div>
                        <div class="small text-secondary fw-semibold">Classes</div>
                    </div>
                </div>
            </div>

            <!-- ===== ONGLETS ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-2">
                    <ul class="nav nav-pills nav-fill gap-2" role="tablist">
                        <li class="nav-item" role="presentation">
                            <button class="nav-link rounded-3 fw-semibold active" id="tab-list"
                                    data-bs-toggle="pill" data-bs-target="#pane-list" type="button" role="tab"
                                    aria-controls="pane-list" aria-selected="true">
                                <i class="fas fa-list me-1"></i> Liste
                                <span class="badge rounded-pill ms-1 tab-count"><?= $total_competences ?></span>
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link rounded-3 fw-semibold" id="tab-attrib"
                                    data-bs-toggle="pill" data-bs-target="#pane-attrib" type="button" role="tab"
                                    aria-controls="pane-attrib" aria-selected="false">
                                <i class="fas fa-user-plus me-1"></i> Attributions
                                <span class="badge rounded-pill ms-1 tab-count"><?= $total_attributions ?></span>
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link rounded-3 fw-semibold" id="tab-enseignants"
                                    data-bs-toggle="pill" data-bs-target="#pane-enseignants" type="button" role="tab"
                                    aria-controls="pane-enseignants" aria-selected="false">
                                <i class="fas fa-chalkboard-teacher me-1"></i> Enseignants
                                <span class="badge rounded-pill ms-1 tab-count"><?= count($enseignants) ?></span>
                            </button>
                        </li>
                    </ul>
                </div>
            </div>

            <div class="tab-content">
                <!-- ===== PANEL 1 : LISTE ===== -->
                <div class="tab-pane fade show active" id="pane-list" role="tabpanel" aria-labelledby="tab-list">
                    <div class="card border-0 rounded-4 shadow-sm mb-4">
                        <div class="card-body p-4">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h6 class="fw-bold mb-0" style="color: #0A2540;">
                                    <i class="fas fa-tasks me-2" style="color: #D4AF37;"></i> Compétences par niveau
                                </h6>
                                <button class="btn btn-gold btn-sm rounded-pill fw-semibold"
                                        data-bs-toggle="modal" data-bs-target="#ajouterModal">
                                    <i class="fas fa-plus me-1"></i> Ajouter
                                </button>
                            </div>
                            <?php if (count($competences) > 0): ?>
                            <div class="table-responsive">
                                <table class="table table-hover align-middle mb-0">
                                    <thead class="tbl-head">
                                        <tr>
                                            <th>Compétence</th>
                                            <th>Type</th>
                                            <th>Niveau</th>
                                            <th>Attributions</th>
                                            <th class="text-end">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($competences as $comp):
                                            $niveau_libelle = $comp['niveau_libelle'] ?? 'Non défini';
                                            $type_comp = normaliserType((string)($comp['type_competence'] ?? ''));
                                            [$type_label, $type_bg, $type_fg] = infoType($type_comp);
                                            $nb_attr = (int)$comp['nb_attributions'];
                                        ?>
                                        <tr>
                                            <td><strong style="color: #0A2540;"><?= h($comp['libelle']) ?></strong></td>
                                            <td>
                                                <span class="badge rounded-pill fw-semibold"
                                                      style="background: <?= $type_bg ?>; color: <?= $type_fg ?>; font-size: 0.7rem; padding: 5px 12px;">
                                                    <?= h($type_label) ?>
                                                </span>
                                            </td>
                                            <td class="small text-secondary"><?= h($niveau_libelle) ?></td>
                                            <td>
                                                <span class="badge rounded-pill fw-semibold"
                                                      style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.7rem; padding: 5px 12px;">
                                                    <?= $nb_attr ?>
                                                </span>
                                            </td>
                                            <td class="text-end">
                                                <div class="d-inline-flex gap-1">
                                                    <button type="button" class="btn btn-sm rounded-3"
                                                            style="background: #DBEAFE; color: #1E40AF; border: none;"
                                                            data-bs-toggle="modal" data-bs-target="#modifierModal"
                                                            data-id="<?= (int)$comp['id_competence'] ?>"
                                                            data-libelle="<?= h($comp['libelle']) ?>"
                                                            data-niveau="<?= (int)$comp['id_niveau'] ?>"
                                                            data-type="<?= h($type_comp) ?>"
                                                            data-nb-attributions="<?= $nb_attr ?>"
                                                            title="Modifier" aria-label="Modifier">
                                                        <i class="fas fa-edit"></i>
                                                    </button>
                                                    <!-- Suppression en POST + CSRF (et non plus via un lien GET) -->
                                                    <form method="POST" class="d-inline"
                                                          onsubmit="return confirm('Supprimer définitivement cette compétence<?= $nb_attr > 0 ? ' et ses ' . $nb_attr . ' attribution(s)' : '' ?> ?')">
                                                        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                                                        <input type="hidden" name="action" value="supprimer_competence">
                                                        <input type="hidden" name="id_competence" value="<?= (int)$comp['id_competence'] ?>">
                                                        <button type="submit" class="btn btn-sm rounded-3"
                                                                style="background: #FEE2E2; color: #991B1B; border: none;"
                                                                title="Supprimer" aria-label="Supprimer">
                                                            <i class="fas fa-trash"></i>
                                                        </button>
                                                    </form>
                                                </div>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <?php else: ?>
                            <div class="text-center py-5">
                                <i class="fas fa-tasks" style="font-size: 3rem; color: #CBD5E1;"></i>
                                <h6 class="mt-3 fw-bold" style="color: #0A2540;">Aucune compétence enregistrée</h6>
                                <p class="text-secondary small mb-3">Commencez par ajouter une compétence.</p>
                                <button class="btn btn-gold rounded-pill fw-semibold"
                                        data-bs-toggle="modal" data-bs-target="#ajouterModal">
                                    <i class="fas fa-plus me-1"></i> Ajouter une compétence
                                </button>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- ===== PANEL 2 : ATTRIBUTIONS ===== -->
                <div class="tab-pane fade" id="pane-attrib" role="tabpanel" aria-labelledby="tab-attrib">
                    <div class="card border-0 rounded-4 shadow-sm mb-4">
                        <div class="card-body p-4">
                            <h6 class="fw-bold mb-3" style="color: #0A2540;">
                                <i class="fas fa-user-plus me-2" style="color: #D4AF37;"></i> Attribuer une compétence
                            </h6>
                            <form method="POST" class="row g-3 align-items-end mb-4">
                                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                                <input type="hidden" name="action" value="attribuer_competence">
                                <div class="col-md-4">
                                    <label for="select_competence" class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">Compétence *</label>
                                    <select name="id_competence" id="select_competence" class="form-select rounded-3 border-0 shadow-sm" style="padding: 10px 14px; background: #F8FAFC;" required>
                                        <option value="">-- Sélectionner --</option>
                                        <?php foreach ($competences as $comp): ?>
                                        <option value="<?= (int)$comp['id_competence'] ?>" data-niveau="<?= (int)$comp['id_niveau'] ?>">
                                            [<?= h(infoType($comp['type_competence'] ?? null)[0]) ?>] <?= h($comp['libelle']) ?> (<?= h($comp['niveau_libelle'] ?? '') ?>)
                                        </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-4">
                                    <label for="select_enseignant" class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">Enseignant *</label>
                                    <select name="id_enseignant" id="select_enseignant" class="form-select rounded-3 border-0 shadow-sm" style="padding: 10px 14px; background: #F8FAFC;" required>
                                        <option value="">-- Sélectionner --</option>
                                        <?php foreach ($enseignants as $ens): ?>
                                        <option value="<?= (int)$ens['id_enseignant'] ?>">
                                            <?= h($ens['prenom'] . ' ' . $ens['nom']) ?> (<?= h($ens['niveau_libelle'] ?? '') ?>)
                                        </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <label for="select_classe" class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">Classe *</label>
                                    <select name="id_classe" id="select_classe" class="form-select rounded-3 border-0 shadow-sm" style="padding: 10px 14px; background: #F8FAFC;" required>
                                        <option value="">-- Sélectionner --</option>
                                        <?php foreach ($classes as $classe): ?>
                                        <option value="<?= (int)$classe['id_classe'] ?>" data-niveau="<?= (int)$classe['id_niveau'] ?>">
                                            <?= h($classe['libelle']) ?> (<?= h($classe['niveau_libelle'] ?? '') ?>)
                                        </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <button type="submit" class="btn btn-gold w-100 rounded-3 fw-semibold" style="padding: 10px 14px;">
                                        <i class="fas fa-user-plus me-1"></i> Attribuer
                                    </button>
                                </div>
                            </form>

                            <hr class="my-4">

                            <div class="table-responsive">
                                <table class="table table-hover align-middle mb-0">
                                    <thead class="tbl-head">
                                        <tr>
                                            <th>Compétence</th>
                                            <th>Type</th>
                                            <th>Niveau</th>
                                            <th>Enseignant</th>
                                            <th>Classe</th>
                                            <th class="text-end">Action</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (count($attributions) > 0): ?>
                                        <?php foreach ($attributions as $attr):
                                            [$type_label, $type_bg, $type_fg] = infoType($attr['type_competence'] ?? null);
                                        ?>
                                        <tr>
                                            <td><strong style="color: #0A2540;"><?= h($attr['competence_libelle']) ?></strong></td>
                                            <td>
                                                <span class="badge rounded-pill fw-semibold"
                                                      style="background: <?= $type_bg ?>; color: <?= $type_fg ?>; font-size: 0.7rem; padding: 5px 12px;">
                                                    <?= h($type_label) ?>
                                                </span>
                                            </td>
                                            <td class="small text-secondary"><?= h($attr['niveau_libelle'] ?? '') ?></td>
                                            <td><?= h($attr['enseignant_prenom'] . ' ' . $attr['enseignant_nom']) ?></td>
                                            <td class="small text-secondary"><?= h($attr['classe_libelle']) ?></td>
                                            <td class="text-end">
                                                <form method="POST" class="d-inline" onsubmit="return confirm('Supprimer cette attribution ?')">
                                                    <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                                                    <input type="hidden" name="action" value="supprimer_attribution">
                                                    <input type="hidden" name="id_competence_enseignant" value="<?= (int)$attr['id_competence_enseignant'] ?>">
                                                    <button type="submit" class="btn btn-sm rounded-3"
                                                            style="background: #FEE2E2; color: #991B1B; border: none;"
                                                            title="Supprimer" aria-label="Supprimer l'attribution">
                                                        <i class="fas fa-trash"></i>
                                                    </button>
                                                </form>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                        <?php else: ?>
                                        <tr><td colspan="6" class="text-center text-secondary py-4 small fw-semibold">
                                            Aucune attribution pour le moment.
                                        </td></tr>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- ===== PANEL 3 : ENSEIGNANTS ===== -->
                <div class="tab-pane fade" id="pane-enseignants" role="tabpanel" aria-labelledby="tab-enseignants">
                    <div class="card border-0 rounded-4 shadow-sm mb-4">
                        <div class="card-body p-4">
                            <h6 class="fw-bold mb-3" style="color: #0A2540;">
                                <i class="fas fa-chalkboard-teacher me-2" style="color: #D4AF37;"></i>
                                Enseignants et leurs compétences attribuées
                            </h6>
                            <?php if (count($enseignants) > 0): ?>
                            <div class="accordion" id="accordionEnseignants">
                                <?php foreach ($enseignants as $idx => $ens):
                                    $comp_ens = $attr_par_ens[(int)$ens['id_enseignant']] ?? [];
                                ?>
                                <div class="accordion-item border-0 rounded-4 mb-2" style="background: #F8FAFC;">
                                    <h2 class="accordion-header" id="heading-<?= $idx ?>">
                                        <button class="accordion-button <?= $idx > 0 ? 'collapsed' : '' ?> rounded-4 fw-semibold"
                                                type="button" data-bs-toggle="collapse" data-bs-target="#collapse-<?= $idx ?>"
                                                aria-expanded="<?= $idx === 0 ? 'true' : 'false' ?>"
                                                aria-controls="collapse-<?= $idx ?>"
                                                style="background: #F8FAFC; color: #0A2540;">
                                            <i class="fas fa-user-circle me-2" style="color: #D4AF37;"></i>
                                            <?= h($ens['prenom'] . ' ' . $ens['nom']) ?>
                                            <span class="badge rounded-pill fw-semibold ms-2"
                                                  style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.65rem; padding: 4px 12px;">
                                                <?= count($comp_ens) ?> compétence(s)
                                            </span>
                                            <span class="badge rounded-pill fw-semibold ms-2"
                                                  style="background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 0.65rem; padding: 4px 12px;">
                                                <?= h($ens['niveau_libelle'] ?? '') ?>
                                            </span>
                                        </button>
                                    </h2>
                                    <div id="collapse-<?= $idx ?>" class="accordion-collapse collapse <?= $idx === 0 ? 'show' : '' ?>"
                                         aria-labelledby="heading-<?= $idx ?>" data-bs-parent="#accordionEnseignants">
                                        <div class="accordion-body">
                                            <?php if (count($comp_ens) > 0): ?>
                                            <div class="d-flex flex-wrap gap-2">
                                                <?php foreach ($comp_ens as $ce):
                                                    [$type_label, $type_bg, $type_fg] = infoType($ce['type_competence'] ?? null);
                                                ?>
                                                <span class="badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1"
                                                      style="background: #F8FAFC; color: #0A2540; border: 1px solid #E2E8F0; font-size: 0.75rem; padding: 6px 12px;">
                                                    <i class="fas fa-check-circle" style="color: #10B981;"></i>
                                                    <span class="badge rounded-pill" style="background: <?= $type_bg ?>; color: <?= $type_fg ?>; font-size: 0.6rem;">
                                                        <?= h($type_label) ?>
                                                    </span>
                                                    <?= h($ce['competence_libelle']) ?>
                                                    <span class="badge rounded-pill" style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.6rem;">
                                                        <?= h($ce['classe_libelle']) ?>
                                                    </span>
                                                </span>
                                                <?php endforeach; ?>
                                            </div>
                                            <?php else: ?>
                                            <p class="text-secondary small mb-0">
                                                <i class="fas fa-info-circle me-1" style="color: #D4AF37;"></i>
                                                Aucune compétence attribuée
                                            </p>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                            <?php else: ?>
                            <div class="text-center py-4 text-secondary">
                                <i class="fas fa-chalkboard-teacher" style="font-size: 2.5rem; color: #CBD5E1;"></i>
                                <p class="mt-2 mb-0 small fw-semibold">Aucun enseignant de la Crèche ou du Préscolaire</p>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ===== FOOTER ===== -->
            <div class="text-center text-secondary py-4 mt-4 border-top">
                <small>&copy; <?= date('Y') ?> Centre Scolaire Henri Asnath — Tous droits réservés</small>
            </div>

        </div>
    </main>
</div>

<!-- ===== MODAL AJOUTER ===== -->
<div class="modal fade" id="ajouterModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 rounded-4 shadow">
            <div class="modal-header border-bottom" style="border-color: #E2E8F0 !important;">
                <h5 class="modal-title fw-bold" style="color: #0A2540; font-family: 'Playfair Display', serif;">
                    <i class="fas fa-plus-circle me-2" style="color: #D4AF37;"></i> Ajouter une compétence
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
            </div>
            <form method="POST">
                <div class="modal-body">
                    <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                    <input type="hidden" name="action" value="ajouter_competence">

                    <div class="mb-3">
                        <label for="add-niveau" class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                            <i class="fas fa-layer-group me-1"></i> Niveau <span class="text-danger">*</span>
                        </label>
                        <select name="id_niveau" id="add-niveau" class="form-select rounded-3 border-0 shadow-sm" style="padding: 10px 14px; background: #F8FAFC;" required>
                            <option value="" disabled selected>-- Choisir le niveau --</option>
                            <?php foreach ($niveaux as $niv): ?>
                            <option value="<?= (int)$niv['id_niveau'] ?>"><?= h($niv['libelle']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label for="add-type" class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                            <i class="fas fa-tag me-1"></i> Type <span class="text-danger">*</span>
                        </label>
                        <select name="type_competence" id="add-type" class="form-select rounded-3 border-0 shadow-sm" style="padding: 10px 14px; background: #F8FAFC;" required>
                            <option value="PEDAGOGIQUE">Pédagogique</option>
                            <option value="PSYCHOLOGIQUE">Psychologique</option>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label for="add-libelle" class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                            <i class="fas fa-tasks me-1"></i> Libellé <span class="text-danger">*</span>
                        </label>
                        <input type="text" name="libelle" id="add-libelle" class="form-control rounded-3 border-0 shadow-sm"
                               style="padding: 10px 14px; background: #F8FAFC;"
                               maxlength="150" placeholder="Ex: Motricité fine" required>
                    </div>
                </div>
                <div class="modal-footer border-top" style="border-color: #E2E8F0 !important;">
                    <button type="button" class="btn rounded-pill fw-semibold" data-bs-dismiss="modal"
                            style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none; padding: 10px 20px;">
                        Annuler
                    </button>
                    <button type="submit" class="btn btn-gold rounded-pill fw-semibold" style="padding: 10px 24px;">
                        <i class="fas fa-save me-1"></i> Ajouter
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ===== MODAL MODIFIER ===== -->
<div class="modal fade" id="modifierModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 rounded-4 shadow">
            <div class="modal-header border-bottom" style="border-color: #E2E8F0 !important;">
                <h5 class="modal-title fw-bold" style="color: #0A2540; font-family: 'Playfair Display', serif;">
                    <i class="fas fa-edit me-2" style="color: #D4AF37;"></i> Modifier une compétence
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
            </div>
            <form method="POST">
                <div class="modal-body">
                    <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                    <input type="hidden" name="action" value="modifier_competence">
                    <input type="hidden" name="id_competence" id="edit-id">

                    <div class="mb-3">
                        <label for="edit-niveau" class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                            <i class="fas fa-layer-group me-1"></i> Niveau <span class="text-danger">*</span>
                        </label>
                        <select name="id_niveau" id="edit-niveau" class="form-select rounded-3 border-0 shadow-sm" style="padding: 10px 14px; background: #F8FAFC;" required>
                            <option value="" disabled>-- Choisir le niveau --</option>
                            <?php foreach ($niveaux as $niv): ?>
                            <option value="<?= (int)$niv['id_niveau'] ?>"><?= h($niv['libelle']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div id="edit-niveau-aide" class="form-text text-warning-emphasis d-none">
                            <i class="fas fa-lock me-1"></i> Le niveau ne peut pas être changé tant que la compétence est attribuée.
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="edit-type" class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                            <i class="fas fa-tag me-1"></i> Type <span class="text-danger">*</span>
                        </label>
                        <select name="type_competence" id="edit-type" class="form-select rounded-3 border-0 shadow-sm" style="padding: 10px 14px; background: #F8FAFC;" required>
                            <option value="PEDAGOGIQUE">Pédagogique</option>
                            <option value="PSYCHOLOGIQUE">Psychologique</option>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label for="edit-libelle" class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                            <i class="fas fa-tasks me-1"></i> Libellé <span class="text-danger">*</span>
                        </label>
                        <input type="text" name="libelle" id="edit-libelle" class="form-control rounded-3 border-0 shadow-sm"
                               style="padding: 10px 14px; background: #F8FAFC;" maxlength="150" required>
                    </div>
                </div>
                <div class="modal-footer border-top" style="border-color: #E2E8F0 !important;">
                    <button type="button" class="btn rounded-pill fw-semibold" data-bs-dismiss="modal"
                            style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none; padding: 10px 20px;">
                        Annuler
                    </button>
                    <button type="submit" class="btn btn-gold rounded-pill fw-semibold" style="padding: 10px 24px;">
                        <i class="fas fa-save me-1"></i> Enregistrer
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ===== BOOTSTRAP JS ===== -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
// ===== MODAL MODIFICATION =====
const modifierModal = document.getElementById('modifierModal');
modifierModal?.addEventListener('show.bs.modal', function (event) {
    const button = event.relatedTarget;
    if (!button) return;

    document.getElementById('edit-id').value = button.dataset.id || '';
    document.getElementById('edit-libelle').value = button.dataset.libelle || '';
    document.getElementById('edit-niveau').value = button.dataset.niveau || '';
    document.getElementById('edit-type').value = button.dataset.type || 'PEDAGOGIQUE';

    // Le serveur refuse de changer le niveau d'une compétence déjà attribuée :
    // on l'indique dès l'interface.
    const attribuee = parseInt(button.dataset.nbAttributions || '0', 10) > 0;
    const selectNiveau = document.getElementById('edit-niveau');
    document.getElementById('edit-niveau-aide').classList.toggle('d-none', !attribuee);
    Array.from(selectNiveau.options).forEach(function (opt) {
        opt.disabled = attribuee && opt.value !== '' && opt.value !== button.dataset.niveau;
    });
});

// ===== PERSISTANCE DE L'ONGLET ACTIF =====
document.querySelectorAll('.nav-pills .nav-link').forEach(function (tab) {
    tab.addEventListener('shown.bs.tab', function () {
        try { sessionStorage.setItem('activeTabCompetences', this.id); } catch (e) {}
    });
});

try {
    const activeTabId = sessionStorage.getItem('activeTabCompetences');
    const tabToActivate = activeTabId ? document.getElementById(activeTabId) : null;
    if (tabToActivate) {
        new bootstrap.Tab(tabToActivate).show();
    }
} catch (e) {}

// ===== FILTRAGE DYNAMIQUE DES CLASSES PAR NIVEAU DE LA COMPÉTENCE SÉLECTIONNÉE =====
// (hidden + disabled : "display:none" n'est pas respecté sur les <option> par Safari / iOS)
const selectCompetence = document.getElementById('select_competence');
const selectClasse = document.getElementById('select_classe');

if (selectCompetence && selectClasse) {
    selectCompetence.addEventListener('change', function () {
        const niveauId = this.options[this.selectedIndex]?.dataset.niveau || '';

        Array.from(selectClasse.options).forEach(function (option) {
            if (option.value === '') return;
            const visible = !niveauId || option.dataset.niveau === niveauId;
            option.hidden = !visible;
            option.disabled = !visible;
            if (!visible && option.selected) selectClasse.value = '';
        });
    });
}
</script>

</body>
</html>