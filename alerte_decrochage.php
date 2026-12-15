<?php
// alerte_decrochage.php - Suivi des élèves présentant un risque de décrochage
declare(strict_types=1);
session_start();

require_once 'database.php';

/* ---------- Helpers ---------- */
function e(?string $v): string {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

/* ---------- Constantes de risque (ajustables) ---------- */
const SEUIL_ABSENCE_POINTS   = 2;
const SEUIL_RETARD_POINTS    = 1;
const SEUIL_SCORE_ELEVE      = 5;
const SEUIL_SCORE_CRITIQUE   = 8;
const SEUIL_NOTES_ELEVE      = 2;
const SEUIL_NOTES_CRITIQUE   = 3;
const SEUIL_SCORE_MIN        = 3;   // en dessous => pas d'alerte
const SEUIL_NOTES_MIN        = 3;

/* ---------- Authentification ---------- */
if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

$user_id          = (int)$_SESSION['user_id'];
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$roles_autorises  = ['RESPONSABLE_PEDAGOGIQUE', 'DIRECTEUR_ETUDES', 'PROMOTEUR', 'DG', 'DGA'];
$role_nom         = $_SESSION['role_nom'] ?? '';
$personnel        = null;

if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("SELECT r.nom_role FROM utilisateurs u JOIN roles r ON u.id_role = r.id_role WHERE u.id_utilisateur = ?");
    $stmt->execute([$user_id]);
    $role_nom = $stmt->fetchColumn() ?: $role_nom;
} elseif ($type_utilisateur === 'personnel') {
    $stmt = $pdo->prepare("SELECT p.*, r.nom_role FROM personnel_administratif p LEFT JOIN roles r ON p.id_role = r.id_role WHERE p.id_personnel = ? AND p.actif = 1");
    $stmt->execute([$user_id]);
    $personnel = $stmt->fetch() ?: null;
    $role_nom  = $personnel['nom_role'] ?? $role_nom;
}

if (!in_array($role_nom, $roles_autorises, true)) {
    header('Location: acces_refuse.php');
    exit;
}

if ($personnel) {
    $_SESSION['nom']       = $personnel['nom'];
    $_SESSION['prenom']    = $personnel['prenom'];
    $_SESSION['role_nom']  = $role_nom;
}

/* ---------- CSRF ---------- */
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_token'];

function csrf_check(): void {
    $t = $_POST['csrf_token'] ?? '';
    if (!is_string($t) || !hash_equals($_SESSION['csrf_token'] ?? '', $t)) {
        http_response_code(403);
        exit('Jeton CSRF invalide.');
    }
}

/* ---------- Filtre cycle ---------- */
$cycle = strtolower((string)($personnel['cycle'] ?? $_SESSION['cycle'] ?? ''));
$cycle_condition = '';
$cycle_label = 'Tous les cycles';

if ($cycle !== '') {
    if (str_contains($cycle, 'crèche') || str_contains($cycle, 'creche')) {
        $cycle_condition = "AND (n.libelle LIKE '%CRÈCHE%' OR n.libelle LIKE '%CRECHE%' OR n.libelle LIKE '%BÉBÉ%' OR n.libelle LIKE '%BEBE%')";
        $cycle_label = 'Crèche';
    } elseif (str_contains($cycle, 'préscolaire') || str_contains($cycle, 'prescolaire')) {
        $cycle_condition = "AND (n.libelle LIKE '%PETITE%' OR n.libelle LIKE '%MOYENNE%' OR n.libelle LIKE '%GRANDE%' OR n.libelle LIKE '%PRÉSCOLAIRE%' OR n.libelle LIKE '%PRESCOLAIRE%' OR n.libelle LIKE '%MATERNELLE%')";
        $cycle_label = 'Préscolaire';
    } elseif (str_contains($cycle, 'collège') || str_contains($cycle, 'college')) {
        $cycle_condition = "AND (n.libelle LIKE '%6EME%' OR n.libelle LIKE '%5EME%' OR n.libelle LIKE '%4EME%' OR n.libelle LIKE '%3EME%' OR n.libelle LIKE '%COLLÈGE%' OR n.libelle LIKE '%COLLEGE%')";
        $cycle_label = 'Collège';
    } else {
        $cycle_condition = "AND (n.libelle LIKE '%CP%' OR n.libelle LIKE '%CE1%' OR n.libelle LIKE '%CE2%' OR n.libelle LIKE '%CM1%' OR n.libelle LIKE '%CM2%' OR n.libelle LIKE '%PRIMAIRE%')";
        $cycle_label = 'Primaire';
    }
}

/* ---------- Schéma ---------- */
try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS alertes_decrochage (
            id_alerte INT AUTO_INCREMENT PRIMARY KEY,
            id_eleve INT NOT NULL,
            id_annee INT NOT NULL,
            niveau ENUM('MOYEN','ELEVE','CRITIQUE') NOT NULL DEFAULT 'MOYEN',
            statut ENUM('A_TRAITER','EN_SUIVI','RESOLUE') NOT NULL DEFAULT 'A_TRAITER',
            commentaire TEXT NULL,
            plan_objectifs TEXT NULL,
            plan_actions TEXT NULL,
            plan_echeance DATE NULL,
            parent_notifie TINYINT(1) NOT NULL DEFAULT 0,
            date_notification DATETIME NULL,
            traite_par INT NULL,
            date_creation DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            date_maj DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY alerte_eleve_annee (id_eleve, id_annee),
            KEY idx_statut (statut),
            KEY idx_niveau (niveau)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // Ajout des colonnes manquantes en une seule requête
    $existing = [];
    $stmt = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS 
                         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'alertes_decrochage'");
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $col) {
        $existing[$col] = true;
    }
    $to_add = [
        'plan_objectifs'    => "TEXT NULL",
        'plan_actions'      => "TEXT NULL",
        'plan_echeance'     => "DATE NULL",
        'parent_notifie'    => "TINYINT(1) NOT NULL DEFAULT 0",
        'date_notification' => "DATETIME NULL",
    ];
    foreach ($to_add as $col => $type) {
        if (!isset($existing[$col])) {
            $pdo->exec("ALTER TABLE alertes_decrochage ADD COLUMN $col $type");
        }
    }
} catch (PDOException $e) {
    error_log('Erreur schéma alertes_decrochage: ' . $e->getMessage());
}

/* ---------- Année active ---------- */
$stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1 LIMIT 1");
$annee_active = $stmt->fetch();
$id_annee = (int)($annee_active['id_annee'] ?? 0);

/* ---------- Filtres GET sécurisés ---------- */
function validate_date(?string $d, string $fallback): string {
    if (!$d) return $fallback;
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    return ($dt && $dt->format('Y-m-d') === $d) ? $d : $fallback;
}

$date_debut    = validate_date($_GET['date_debut'] ?? null, date('Y-m-01'));
$date_fin      = validate_date($_GET['date_fin']   ?? null, date('Y-m-t'));
$id_classe     = max(0, (int)($_GET['id_classe'] ?? 0));
$statut_filter = $_GET['statut'] ?? 'tous';
$statuts_valides_filtre = ['tous', 'A_TRAITER', 'EN_SUIVI', 'RESOLUE'];
if (!in_array($statut_filter, $statuts_valides_filtre, true)) {
    $statut_filter = 'tous';
}

// Cohérence période
if ($date_fin < $date_debut) {
    [$date_debut, $date_fin] = [$date_fin, $date_debut];
}

$message = '';
$erreur  = '';

/* ---------- Traitement POST ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';

    if ($action === 'mettre_a_jour') {
        $id_alerte     = (int)($_POST['id_alerte'] ?? 0);
        $statut        = $_POST['statut'] ?? 'A_TRAITER';
        $commentaire   = trim($_POST['commentaire'] ?? '');
        $plan_obj      = trim($_POST['plan_objectifs'] ?? '');
        $plan_act      = trim($_POST['plan_actions'] ?? '');
        $plan_echeance = trim($_POST['plan_echeance'] ?? '');
        $statuts_valides = ['A_TRAITER', 'EN_SUIVI', 'RESOLUE'];

        // Validation échéance
        if ($plan_echeance !== '') {
            $dt = DateTime::createFromFormat('Y-m-d', $plan_echeance);
            if (!$dt || $dt->format('Y-m-d') !== $plan_echeance) {
                $plan_echeance = null;
            }
        } else {
            $plan_echeance = null;
        }

        if ($id_alerte <= 0 || !in_array($statut, $statuts_valides, true)) {
            $erreur = 'Les informations de suivi sont invalides.';
        } else {
            $stmt = $pdo->prepare("
                UPDATE alertes_decrochage
                SET statut = ?, commentaire = ?, plan_objectifs = ?, plan_actions = ?,
                    plan_echeance = ?, traite_par = ?
                WHERE id_alerte = ?
            ");
            $stmt->execute([
                $statut,
                $commentaire !== '' ? $commentaire : null,
                $plan_obj !== '' ? $plan_obj : null,
                $plan_act !== '' ? $plan_act : null,
                $plan_echeance,
                $user_id,
                $id_alerte,
            ]);
            $message = 'Le suivi de l’alerte a été enregistré.';
        }
    } elseif ($action === 'notifier_parent') {
        $id_alerte = (int)($_POST['id_alerte'] ?? 0);
        $stmt = $pdo->prepare("
            SELECT a.*, e.prenom, e.nom, pt.id_parent AS parent_tuteur, u.id_utilisateur AS parent_utilisateur
            FROM alertes_decrochage a
            JOIN eleves e ON e.id_eleve = a.id_eleve
            LEFT JOIN eleves_parents ep ON ep.id_eleve = e.id_eleve
            LEFT JOIN parents_tuteurs pt ON pt.id_parent = ep.id_parent
            LEFT JOIN utilisateurs u ON u.id_utilisateur = pt.id_utilisateur AND u.actif = 1
            WHERE a.id_alerte = ? LIMIT 1
        ");
        $stmt->execute([$id_alerte]);
        $alerte_parent = $stmt->fetch();

        if (!$alerte_parent || !$alerte_parent['parent_tuteur'] || !$alerte_parent['parent_utilisateur']) {
            $erreur = 'Aucun compte parent actif n’est associé à cet élève.';
        } else {
            $contenu = "Bonjour,\n\nNous souhaitons vous informer que {$alerte_parent['prenom']} {$alerte_parent['nom']} présente plusieurs indicateurs de difficulté scolaire. Nous vous invitons à prendre contact avec l’équipe pédagogique afin de construire un accompagnement adapté.\n\nCordialement,\nLe responsable pédagogique";
            $stmt = $pdo->prepare("
                INSERT INTO messages (id_parent, type_expediteur, id_destinataire, type_destinataire, contenu, expediteur, date_envoi, lu)
                VALUES (?, 'personnel', ?, 'parent_tuteur', ?, 'DESTINATAIRE', NOW(), 0)
            ");
            $stmt->execute([$user_id, $alerte_parent['parent_tuteur'], $contenu]);

            $stmt = $pdo->prepare("
                UPDATE alertes_decrochage
                SET parent_notifie = 1, date_notification = NOW(), traite_par = ?
                WHERE id_alerte = ?
            ");
            $stmt->execute([$user_id, $id_alerte]);
            $message = 'Le parent a été notifié via la messagerie.';
        }
    }
}

/* ---------- Classes ---------- */
$stmt = $pdo->prepare("
    SELECT c.id_classe, c.libelle
    FROM classes c
    JOIN niveaux n ON c.id_niveau = n.id_niveau
    WHERE 1=1 $cycle_condition
    ORDER BY c.libelle
");
$stmt->execute();
$classes = $stmt->fetchAll();

/* ---------- Requête principale (agrégats + filtre risque en SQL) ---------- */
$query = "
    SELECT
        e.id_eleve, e.nom, e.prenom, e.matricule,
        c.id_classe, c.libelle AS classe,
        n.libelle AS niveau,
        COALESCE(SUM(p.statut = 'ABSENT'), 0)          AS absences,
        COALESCE(SUM(p.statut = 'RETARD'), 0)          AS retards,
        COALESCE(SUM(p.statut = 'ABSENT_JUSTIFIE'), 0) AS absences_justifiees,
        COUNT(p.id_presence)                            AS observations,
        (
            SELECT COUNT(DISTINCT ev.id_evaluation)
            FROM evaluations ev
            JOIN notes nt ON nt.id_evaluation = ev.id_evaluation
            WHERE ev.id_classe = c.id_classe
              AND nt.id_eleve = e.id_eleve
              AND nt.note < 10
              AND ev.date_evaluation BETWEEN ? AND ?
        ) AS evaluations_sous_moyenne,
        a.id_alerte, a.niveau AS niveau_alerte, a.statut, a.commentaire,
        a.plan_objectifs, a.plan_actions, a.plan_echeance,
        a.parent_notifie, a.date_maj, a.date_creation
    FROM eleves e
    JOIN inscriptions i ON i.id_eleve = e.id_eleve AND i.id_annee = ?
    JOIN classes c ON c.id_classe = i.id_classe
    JOIN niveaux n ON n.id_niveau = c.id_niveau
    LEFT JOIN presences_eleves p
        ON p.id_eleve = e.id_eleve AND p.date_jour BETWEEN ? AND ?
    LEFT JOIN alertes_decrochage a
        ON a.id_eleve = e.id_eleve AND a.id_annee = ?
    WHERE e.statut = 'ACTIF' $cycle_condition
";

$params = [$date_debut, $date_fin, $id_annee, $date_debut, $date_fin, $id_annee];

if ($id_classe > 0) {
    $query .= " AND c.id_classe = ?";
    $params[] = $id_classe;
}

$query .= " GROUP BY e.id_eleve, c.id_classe, n.id_niveau, a.id_alerte
            HAVING (
                COALESCE(SUM(CASE WHEN p.statut = 'ABSENT' THEN 1 ELSE 0 END), 0) * " . SEUIL_ABSENCE_POINTS . "
              + COALESCE(SUM(CASE WHEN p.statut = 'RETARD' THEN 1 ELSE 0 END), 0) * " . SEUIL_RETARD_POINTS . "
            ) >= " . SEUIL_SCORE_MIN . "
            OR (
                SELECT COUNT(DISTINCT ev.id_evaluation)
                FROM evaluations ev
                JOIN notes nt ON nt.id_evaluation = ev.id_evaluation
                WHERE ev.id_classe = c.id_classe
                  AND nt.id_eleve = e.id_eleve
                  AND nt.note < 10
                  AND ev.date_evaluation BETWEEN ? AND ?
            ) >= " . SEUIL_NOTES_MIN;

// IMPORTANT : ajouter les 2 params pour la sous-requête du HAVING
$params[] = $date_debut;
$params[] = $date_fin;

if ($statut_filter !== 'tous') {
    $query .= " AND a.statut = ?";
    $params[] = $statut_filter;
}

$query .= " ORDER BY (
                COALESCE(SUM(CASE WHEN p.statut = 'ABSENT' THEN 1 ELSE 0 END), 0) * " . SEUIL_ABSENCE_POINTS . "
              + COALESCE(SUM(CASE WHEN p.statut = 'RETARD' THEN 1 ELSE 0 END), 0) * " . SEUIL_RETARD_POINTS . "
            ) DESC, e.nom, e.prenom";

$stmt = $pdo->prepare($query);
$stmt->execute($params);
$eleves = $stmt->fetchAll();

/* ---------- Calcul du niveau + création/mise à jour batch ---------- */
$alertes        = [];
$to_create      = [];
$to_update      = [];

foreach ($eleves as $eleve) {
    $score          = (int)$eleve['absences'] * SEUIL_ABSENCE_POINTS + (int)$eleve['retards'] * SEUIL_RETARD_POINTS;
    $notes_a_risque = (int)$eleve['evaluations_sous_moyenne'];

    $niveau_calcule = ($notes_a_risque >= SEUIL_NOTES_CRITIQUE || $score >= SEUIL_SCORE_CRITIQUE)
        ? 'CRITIQUE'
        : ((($score >= SEUIL_SCORE_ELEVE) || ($notes_a_risque >= SEUIL_NOTES_ELEVE)) ? 'ELEVE' : 'MOYEN');

    $eleve['niveau_calcule'] = $niveau_calcule;

    if (!$eleve['id_alerte']) {
        $to_create[] = [
            'id_eleve' => (int)$eleve['id_eleve'],
            'id_annee' => $id_annee,
            'niveau'   => $niveau_calcule,
        ];
        // Valeurs par défaut en attendant le re-fetch
        $eleve['id_alerte']       = 0;
        $eleve['statut']          = 'A_TRAITER';
        $eleve['commentaire']     = null;
        $eleve['niveau_alerte']   = $niveau_calcule;
        $eleve['plan_objectifs']  = null;
        $eleve['plan_actions']    = null;
        $eleve['plan_echeance']   = null;
        $eleve['parent_notifie']  = 0;
        $eleve['date_creation']   = date('Y-m-d H:i:s');
    } elseif ($eleve['niveau_alerte'] !== $niveau_calcule && $eleve['statut'] !== 'RESOLUE') {
        $to_update[] = ['niveau' => $niveau_calcule, 'id_alerte' => (int)$eleve['id_alerte']];
        $eleve['niveau_alerte'] = $niveau_calcule;
    }

    $alertes[] = $eleve;
}

// Insertions batch
if ($to_create) {
    $pdo->beginTransaction();
    try {
        $ins = $pdo->prepare("
            INSERT INTO alertes_decrochage (id_eleve, id_annee, niveau)
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE niveau = VALUES(niveau)
        ");
        foreach ($to_create as $row) {
            $ins->execute([$row['id_eleve'], $row['id_annee'], $row['niveau']]);
        }
        $pdo->commit();
    } catch (PDOException $e) {
        $pdo->rollBack();
        error_log('Batch insert alertes: ' . $e->getMessage());
    }

    // Re-récupération des id_alerte pour les nouveaux
    $ids = array_column($to_create, 'id_eleve');
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("
            SELECT id_alerte, id_eleve, statut, commentaire, niveau AS niveau_alerte,
                   plan_objectifs, plan_actions, plan_echeance, parent_notifie, date_creation, date_maj
            FROM alertes_decrochage
            WHERE id_annee = ? AND id_eleve IN ($in)
        ");
        $stmt->execute(array_merge([$id_annee], $ids));
        $map = [];
        foreach ($stmt->fetchAll() as $r) {
            $map[(int)$r['id_eleve']] = $r;
        }
        foreach ($alertes as &$a) {
            if ($a['id_alerte'] === 0 && isset($map[(int)$a['id_eleve']])) {
                $a = array_merge($a, $map[(int)$a['id_eleve']]);
            }
        }
        unset($a);
    }
}

// Mises à jour batch
if ($to_update) {
    $pdo->beginTransaction();
    try {
        $upd = $pdo->prepare("UPDATE alertes_decrochage SET niveau = ? WHERE id_alerte = ?");
        foreach ($to_update as $row) {
            $upd->execute([$row['niveau'], $row['id_alerte']]);
        }
        $pdo->commit();
    } catch (PDOException $e) {
        $pdo->rollBack();
        error_log('Batch update alertes: ' . $e->getMessage());
    }
}

/* ---------- Stats ---------- */
$stats = ['total' => count($alertes), 'critique' => 0, 'suivi' => 0, 'a_traiter' => 0, 'resolue' => 0];
foreach ($alertes as $a) {
    if (($a['niveau_alerte'] ?? '') === 'CRITIQUE') $stats['critique']++;
    if (($a['statut'] ?? '') === 'EN_SUIVI')         $stats['suivi']++;
    if (($a['statut'] ?? '') === 'A_TRAITER')        $stats['a_traiter']++;
    if (($a['statut'] ?? '') === 'RESOLUE')          $stats['resolue']++;
}

/* ---------- Pagination ---------- */
$par_page    = 25;
$page        = max(1, (int)($_GET['page'] ?? 1));
$total_pages = max(1, (int)ceil(count($alertes) / $par_page));
$page        = min($page, $total_pages);
$offset      = ($page - 1) * $par_page;
$alertes_page = array_slice($alertes, $offset, $par_page);

/* ---------- Helpers de rendu ---------- */
function build_query(array $overrides = []): string {
    $params = array_merge($_GET, $overrides);
    return '?' . http_build_query($params);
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
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Alertes décrochage - Centre Scolaire Henri Asnath</title>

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

                <a href="admin_responsable_dashboard.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
                </a>

                <a href="alerte_decrochage.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                    <i class="fas fa-triangle-exclamation" style="width: 20px; text-align: center;"></i> Alertes décrochage
                </a>

                <a href="responsable_presences.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-user-check" style="width: 20px; text-align: center;"></i> Présences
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
                    <?= strtoupper(substr($user_info['prenom'] ?? 'U', 0, 1) . substr($user_info['nom'] ?? 'N', 0, 1)) ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= e(($user_info['prenom'] ?? '') . ' ' . ($user_info['nom'] ?? 'Utilisateur')) ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        Resp. <?= e($cycle_label) ?>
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
               style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                <i class="fas fa-triangle-exclamation" style="width: 20px; text-align: center;"></i> Alertes décrochage
            </a>

            <a href="responsable_presences.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-user-check" style="width: 20px; text-align: center;"></i> Présences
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
                            <i class="fas fa-triangle-exclamation me-2" style="color: #D4AF37;"></i>
                            Alertes décrochage
                        </h4>
                        <p class="text-secondary small mb-0">
                            Repérer et accompagner les élèves en situation de fragilité
                        </p>
                    </div>
                </div>

                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <a href="admin_responsable_dashboard.php"
                       class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: 1px solid rgba(10, 37, 64, 0.15); padding: 8px 18px;">
                        <i class="fas fa-arrow-left me-1"></i> Tableau de bord
                    </a>
                </div>
            </div>

            <!-- ===== TOASTS ===== -->
            <?php if ($message): ?>
                <div class="position-fixed top-0 end-0 p-3" style="z-index: 2000;">
                    <div class="toast show align-items-center text-white border-0 rounded-3"
                         style="background: linear-gradient(135deg, #059669 0%, #047857 100%);">
                        <div class="d-flex">
                            <div class="toast-body small fw-semibold">
                                <i class="fas fa-check-circle me-2"></i><?= e($message) ?>
                            </div>
                            <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
            <?php if ($erreur): ?>
                <div class="position-fixed top-0 end-0 p-3" style="z-index: 2000;">
                    <div class="toast show align-items-center text-white border-0 rounded-3"
                         style="background: linear-gradient(135deg, #DC2626 0%, #991B1B 100%);">
                        <div class="d-flex">
                            <div class="toast-body small fw-semibold">
                                <i class="fas fa-exclamation-circle me-2"></i><?= e($erreur) ?>
                            </div>
                            <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <!-- ============================================================ -->
            <!-- ===== STATISTIQUES ===== -->
            <!-- ============================================================ -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100"
                         style="border-left: 4px solid #0A2540 !important;">
                        <div class="small text-secondary fw-semibold text-uppercase" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                            Alertes affichées
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;">
                            <?= (int)$stats['total'] ?>
                        </div>
                    </div>
                </div>

                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100"
                         style="border-left: 4px solid #DC2626 !important;">
                        <div class="small text-secondary fw-semibold text-uppercase" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                            Priorité critique
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #DC2626; letter-spacing: -0.5px;">
                            <?= (int)$stats['critique'] ?>
                        </div>
                    </div>
                </div>

                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100"
                         style="border-left: 4px solid #D97706 !important;">
                        <div class="small text-secondary fw-semibold text-uppercase" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                            En cours de suivi
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #D97706; letter-spacing: -0.5px;">
                            <?= (int)$stats['suivi'] ?>
                        </div>
                    </div>
                </div>

                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100"
                         style="border-left: 4px solid #059669 !important;">
                        <div class="small text-secondary fw-semibold text-uppercase" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                            À traiter
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #059669; letter-spacing: -0.5px;">
                            <?= (int)$stats['a_traiter'] ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ============================================================ -->
            <!-- ===== FILTRES ===== -->
            <!-- ============================================================ -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <form method="get" class="row g-3 align-items-end">
                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                <i class="fas fa-calendar me-1" style="color: #D4AF37;"></i>Du
                            </label>
                            <input type="date" name="date_debut" value="<?= e($date_debut) ?>"
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                        </div>

                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                <i class="fas fa-calendar me-1" style="color: #D4AF37;"></i>Au
                            </label>
                            <input type="date" name="date_fin" value="<?= e($date_fin) ?>"
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                        </div>

                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                <i class="fas fa-school me-1" style="color: #D4AF37;"></i>Classe
                            </label>
                            <select name="id_classe" class="form-select rounded-3"
                                    style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                                <option value="0">Toutes les classes</option>
                                <?php foreach ($classes as $classe): ?>
                                    <option value="<?= (int)$classe['id_classe'] ?>" <?= $id_classe === (int)$classe['id_classe'] ? 'selected' : '' ?>>
                                        <?= e($classe['libelle']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-2">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                <i class="fas fa-filter me-1" style="color: #D4AF37;"></i>Statut
                            </label>
                            <select name="statut" class="form-select rounded-3"
                                    style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                                <option value="tous"      <?= $statut_filter === 'tous' ? 'selected' : '' ?>>Tous</option>
                                <option value="A_TRAITER" <?= $statut_filter === 'A_TRAITER' ? 'selected' : '' ?>>À traiter</option>
                                <option value="EN_SUIVI"  <?= $statut_filter === 'EN_SUIVI' ? 'selected' : '' ?>>En suivi</option>
                                <option value="RESOLUE"   <?= $statut_filter === 'RESOLUE' ? 'selected' : '' ?>>Résolue</option>
                            </select>
                        </div>

                        <div class="col-md-1">
                            <button type="submit" class="btn w-100 rounded-3 fw-semibold text-white"
                                    style="background: #0A2540; border: none; padding: 10px;">
                                <i class="fas fa-filter"></i>
                            </button>
                        </div>
                    </form>

                    <div class="alert border-0 rounded-3 mt-3 mb-0 small d-flex align-items-start"
                         style="background: #F8FAFC; color: #475569;">
                        <i class="fas fa-info-circle me-2 mt-1" style="color: #D4AF37;"></i>
                        <div>
                            L'alerte se déclenche après <strong><?= SEUIL_NOTES_MIN ?></strong> évaluations sous 10/20 dans la période, ou à partir de <strong><?= SEUIL_SCORE_MIN ?></strong> points d'assiduité
                            (absence = <?= SEUIL_ABSENCE_POINTS ?> pts, retard = <?= SEUIL_RETARD_POINTS ?> pt).
                            <br>Période : <?= date('d/m/Y', strtotime($date_debut)) ?> au <?= date('d/m/Y', strtotime($date_fin)) ?>.
                        </div>
                    </div>
                </div>
            </div>

            <!-- ============================================================ -->
            <!-- ===== LISTE DES ALERTES ===== -->
            <!-- ============================================================ -->
            <div class="card border-0 rounded-4 shadow-sm">
                <div class="card-body p-4">

                    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                        <div>
                            <h6 class="fw-bold mb-0" style="color: #0A2540;">
                                <i class="fas fa-list me-2" style="color: #D4AF37;"></i>
                                Élèves à accompagner
                            </h6>
                            <small class="text-secondary"><?= e($cycle_label) ?></small>
                        </div>
                        <div class="position-relative" style="min-width: 240px;">
                            <i class="fas fa-search position-absolute top-50 translate-middle-y ms-3"
                               style="color: #94A3B8; font-size: 0.9rem; left: 0;"></i>
                            <input type="text" id="searchInput" placeholder="Rechercher un élève..."
                                   class="form-control form-control-sm rounded-3 ps-5"
                                   style="border: 2px solid #E2E8F0; padding: 8px 14px 8px 44px; font-size: 0.85rem;">
                        </div>
                    </div>

                    <div class="table-responsive" style="max-height: 70vh; overflow-y: auto;">
                        <table class="table align-middle mb-0" id="alertesTable">
                            <thead style="position: sticky; top: 0; background: white; z-index: 2;">
                                <tr class="border-bottom">
                                    <th data-sort="eleve" class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em; cursor: pointer;">
                                        Élève <i class="fas fa-sort ms-1" style="color: #CBD5E1;"></i>
                                    </th>
                                    <th data-sort="classe" class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em; cursor: pointer;">
                                        Classe <i class="fas fa-sort ms-1" style="color: #CBD5E1;"></i>
                                    </th>
                                    <th data-sort="notes" class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em; cursor: pointer;">
                                        Résultats <i class="fas fa-sort ms-1" style="color: #CBD5E1;"></i>
                                    </th>
                                    <th data-sort="assiduite" class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em; cursor: pointer;">
                                        Assiduité <i class="fas fa-sort ms-1" style="color: #CBD5E1;"></i>
                                    </th>
                                    <th data-sort="priorite" class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em; cursor: pointer;">
                                        Priorité <i class="fas fa-sort ms-1" style="color: #CBD5E1;"></i>
                                    </th>
                                    <th data-sort="suivi" class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em; cursor: pointer;">
                                        Suivi <i class="fas fa-sort ms-1" style="color: #CBD5E1;"></i>
                                    </th>
                                    <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;"></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!$alertes_page): ?>
                                    <tr>
                                        <td colspan="7" class="text-center py-5 text-secondary">
                                            <i class="fas fa-circle-check d-block mb-3" style="font-size: 3rem; color: #059669;"></i>
                                            <h5 class="fw-bold" style="color: #0A2540;">Aucune alerte</h5>
                                            <p class="small mb-0">Aucune alerte pour les filtres sélectionnés.</p>
                                        </td>
                                    </tr>
                                <?php endif; ?>

                                <?php foreach ($alertes_page as $alerte):
                                    $niveau = $alerte['niveau_alerte'] ?: $alerte['niveau_calcule'];
                                    $is_new = !empty($alerte['date_creation']) && strtotime($alerte['date_creation']) > time() - 86400;
                                    $score_sort = ((int)$alerte['absences'] * SEUIL_ABSENCE_POINTS) + (int)$alerte['retards'];

                                    $couleurs_risk = [
                                        'CRITIQUE' => ['bg' => '#FEE2E2', 'color' => '#991B1B'],
                                        'ELEVE'    => ['bg' => '#FEF3C7', 'color' => '#92400E'],
                                        'MOYEN'    => ['bg' => '#DBEAFE', 'color' => '#1E40AF'],
                                    ];
                                    $risk = $couleurs_risk[$niveau] ?? ['bg' => '#F1F5F9', 'color' => '#475569'];

                                    $couleurs_statut = [
                                        'A_TRAITER' => ['bg' => '#FEE2E2', 'color' => '#991B1B'],
                                        'EN_SUIVI'  => ['bg' => '#FEF3C7', 'color' => '#92400E'],
                                        'RESOLUE'   => ['bg' => '#DCFCE7', 'color' => '#166534'],
                                    ];
                                    $statut_c = $couleurs_statut[$alerte['statut']] ?? ['bg' => '#F1F5F9', 'color' => '#475569'];
                                ?>
                                    <tr class="border-bottom"
                                        data-eleve="<?= e(mb_strtolower($alerte['prenom'] . ' ' . $alerte['nom'] . ' ' . ($alerte['matricule'] ?? ''))) ?>"
                                        data-classe="<?= e(mb_strtolower($alerte['classe'])) ?>"
                                        data-notes="<?= (int)$alerte['evaluations_sous_moyenne'] ?>"
                                        data-assiduite="<?= $score_sort ?>"
                                        data-priorite="<?= e($niveau) ?>"
                                        data-suivi="<?= e($alerte['statut']) ?>">
                                        <td>
                                            <strong style="color: #0A2540; font-size: 0.9rem;">
                                                <?= e($alerte['prenom'] . ' ' . $alerte['nom']) ?>
                                            </strong>
                                            <?php if ($is_new): ?>
                                                <span class="badge rounded-pill ms-1 fw-bold"
                                                      style="background: #D4AF37; color: #0A2540; font-size: 0.6rem; padding: 2px 8px;">
                                                    NOUVEAU
                                                </span>
                                            <?php endif; ?>
                                            <div class="small text-secondary"><?= e($alerte['matricule'] ?? '') ?></div>
                                        </td>
                                        <td>
                                            <div style="color: #0A2540; font-size: 0.88rem;"><?= e($alerte['classe']) ?></div>
                                            <small class="text-secondary"><?= e($alerte['niveau']) ?></small>
                                        </td>
                                        <td>
                                            <span class="fw-bold" style="color: #DC2626; font-size: 0.95rem;">
                                                <?= (int)$alerte['evaluations_sous_moyenne'] ?>
                                            </span>
                                            <small class="text-secondary d-block">éval. sous 10/20</small>
                                        </td>
                                        <td>
                                            <span class="fw-bold" style="color: #DC2626;"><?= (int)$alerte['absences'] ?></span> abs.
                                            <span class="mx-1">·</span>
                                            <span class="fw-bold" style="color: #D97706;"><?= (int)$alerte['retards'] ?></span> ret.
                                        </td>
                                        <td>
                                            <span class="badge rounded-pill fw-semibold"
                                                  style="background: <?= $risk['bg'] ?>; color: <?= $risk['color'] ?>; font-size: 0.7rem; padding: 5px 12px;">
                                                <?= e($niveau) ?>
                                            </span>
                                        </td>
                                        <td>
                                            <span class="badge rounded-pill fw-semibold"
                                                  style="background: <?= $statut_c['bg'] ?>; color: <?= $statut_c['color'] ?>; font-size: 0.7rem; padding: 5px 12px;">
                                                <?= e(str_replace('_', ' ', $alerte['statut'])) ?>
                                            </span>
                                            <?php if (!empty($alerte['parent_notifie'])): ?>
                                                <div class="small text-success mt-1" style="font-size: 0.7rem;">
                                                    <i class="fas fa-check me-1"></i> Parent notifié
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-end">
                                            <div class="d-inline-flex gap-1">
                                                <button type="button" class="btn btn-sm rounded-3"
                                                        style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none;"
                                                        data-bs-toggle="modal" data-bs-target="#suiviModal"
                                                        data-id="<?= (int)$alerte['id_alerte'] ?>"
                                                        data-statut="<?= e($alerte['statut']) ?>"
                                                        data-commentaire="<?= e($alerte['commentaire'] ?? '') ?>"
                                                        data-objectifs="<?= e($alerte['plan_objectifs'] ?? '') ?>"
                                                        data-actions="<?= e($alerte['plan_actions'] ?? '') ?>"
                                                        data-echeance="<?= e($alerte['plan_echeance'] ?? '') ?>"
                                                        title="Définir un plan de suivi">
                                                    <i class="fas fa-pen"></i>
                                                </button>

                                                <?php if (empty($alerte['parent_notifie']) && !empty($alerte['id_alerte'])): ?>
                                                    <form method="post" class="d-inline">
                                                        <input type="hidden" name="csrf_token" value="<?= e($csrf_token) ?>">
                                                        <input type="hidden" name="action" value="notifier_parent">
                                                        <input type="hidden" name="id_alerte" value="<?= (int)$alerte['id_alerte'] ?>">
                                                        <button type="submit" class="btn btn-sm rounded-3"
                                                                style="background: #DCFCE7; color: #166534; border: none;"
                                                                title="Notifier le parent">
                                                            <i class="fas fa-paper-plane"></i>
                                                        </button>
                                                    </form>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <!-- ===== PAGINATION ===== -->
                    <?php if ($total_pages > 1): ?>
                        <nav class="mt-4">
                            <ul class="pagination pagination-sm justify-content-center mb-0">
                                <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
                                    <a class="page-link rounded-3" href="<?= e(build_query(['page' => $page - 1])) ?>">&laquo;</a>
                                </li>
                                <?php for ($p = max(1, $page - 2); $p <= min($total_pages, $page + 2); $p++): ?>
                                    <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                                        <a class="page-link rounded-3" href="<?= e(build_query(['page' => $p])) ?>"
                                           <?= $p === $page ? 'style="background: #0A2540; border-color: #0A2540; color: white;"' : '' ?>>
                                            <?= $p ?>
                                        </a>
                                    </li>
                                <?php endfor; ?>
                                <li class="page-item <?= $page >= $total_pages ? 'disabled' : '' ?>">
                                    <a class="page-link rounded-3" href="<?= e(build_query(['page' => $page + 1])) ?>">&raquo;</a>
                                </li>
                            </ul>
                        </nav>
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

<!-- ============================================================ -->
<!-- ===== MODAL SUIVI ===== -->
<!-- ============================================================ -->
<div class="modal fade" id="suiviModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 rounded-4 overflow-hidden">

            <div class="modal-header text-white border-0"
                 style="background: linear-gradient(135deg, #0A2540 0%, #1E3A5F 100%);">
                <h5 class="modal-title fw-bold">
                    <i class="fas fa-clipboard-list me-2" style="color: #D4AF37;"></i>
                    Plan de suivi personnalisé
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>

            <div class="modal-body p-4">
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf_token) ?>">
                    <input type="hidden" name="action" value="mettre_a_jour">
                    <input type="hidden" name="id_alerte" id="idAlerte">

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                <i class="fas fa-flag me-1" style="color: #D4AF37;"></i>Statut
                            </label>
                            <select name="statut" id="statutAlerte" class="form-select rounded-3"
                                    style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                                <option value="A_TRAITER">À traiter</option>
                                <option value="EN_SUIVI">En suivi</option>
                                <option value="RESOLUE">Résolue</option>
                            </select>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                <i class="fas fa-calendar-check me-1" style="color: #D4AF37;"></i>Échéance du plan
                            </label>
                            <input type="date" name="plan_echeance" id="echeanceAlerte"
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                <i class="fas fa-bullseye me-1" style="color: #D4AF37;"></i>Objectifs personnalisés
                            </label>
                            <textarea name="plan_objectifs" id="objectifsAlerte" rows="4"
                                      placeholder="Ex. reprendre les bases en mathématiques..."
                                      class="form-control rounded-3"
                                      style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;"></textarea>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                <i class="fas fa-tasks me-1" style="color: #D4AF37;"></i>Actions et responsables
                            </label>
                            <textarea name="plan_actions" id="actionsAlerte" rows="4"
                                      placeholder="Ex. tutorat, rendez-vous famille, exercices ciblés..."
                                      class="form-control rounded-3"
                                      style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;"></textarea>
                        </div>

                        <div class="col-12">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                <i class="fas fa-comment me-1" style="color: #D4AF37;"></i>Compte rendu / commentaire
                            </label>
                            <textarea name="commentaire" id="commentaireAlerte" rows="3"
                                      placeholder="Observations et prochaines étapes..."
                                      class="form-control rounded-3"
                                      style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;"></textarea>
                        </div>
                    </div>
                </form>
            </div>

            <div class="modal-footer border-0">
                <button type="button" class="btn rounded-pill fw-semibold px-4"
                        style="background: #F1F5F9; color: #64748B; border: none; padding: 10px 24px;"
                        data-bs-dismiss="modal">
                    Annuler
                </button>
                <button type="submit" form="" class="btn rounded-pill fw-semibold text-white px-4"
                        style="background: #0A2540; border: none; padding: 10px 24px;"
                        onclick="document.querySelector('#suiviModal form').submit();">
                    <i class="fas fa-save me-1" style="color: #D4AF37;"></i>Enregistrer le plan
                </button>
            </div>

        </div>
    </div>
</div>

<!-- ===== BOOTSTRAP JS ===== -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
/* ============================================================ */
/* ===== MODAL : PRÉ-REMPLISSAGE ===== */
/* ============================================================ */
const suiviModal = document.getElementById('suiviModal');
if (suiviModal) {
    suiviModal.addEventListener('show.bs.modal', function (e) {
        const b = e.relatedTarget;
        if (!b) return;
        document.getElementById('idAlerte').value          = b.dataset.id || '';
        document.getElementById('statutAlerte').value      = b.dataset.statut || 'A_TRAITER';
        document.getElementById('commentaireAlerte').value = b.dataset.commentaire || '';
        document.getElementById('objectifsAlerte').value   = b.dataset.objectifs || '';
        document.getElementById('actionsAlerte').value     = b.dataset.actions || '';
        document.getElementById('echeanceAlerte').value    = b.dataset.echeance || '';
    });
}

/* ============================================================ */
/* ===== RECHERCHE LIVE ===== */
/* ============================================================ */
const searchInput = document.getElementById('searchInput');
if (searchInput) {
    searchInput.addEventListener('input', function () {
        const q = this.value.trim().toLowerCase();
        document.querySelectorAll('#alertesTable tbody tr[data-eleve]').forEach(tr => {
            tr.style.display = tr.dataset.eleve.includes(q) ? '' : 'none';
        });
    });
}

/* ============================================================ */
/* ===== TRI COLONNES ===== */
/* ============================================================ */
document.querySelectorAll('#alertesTable th[data-sort]').forEach(th => {
    th.addEventListener('click', () => {
        const key = th.dataset.sort;
        const tbody = th.closest('table').querySelector('tbody');
        const rows = Array.from(tbody.querySelectorAll('tr[data-eleve]'));
        const asc = th.dataset.order !== 'asc';
        th.dataset.order = asc ? 'asc' : 'desc';

        rows.sort((a, b) => {
            let va = a.dataset[key] || '';
            let vb = b.dataset[key] || '';
            const na = parseFloat(va), nb = parseFloat(vb);
            if (!isNaN(na) && !isNaN(nb)) { va = na; vb = nb; }
            if (va < vb) return asc ? -1 : 1;
            if (va > vb) return asc ?  1 : -1;
            return 0;
        });
        rows.forEach(r => tbody.appendChild(r));
    });
});

/* ============================================================ */
/* ===== AUTO-DISMISS TOASTS ===== */
/* ============================================================ */
setTimeout(() => {
    document.querySelectorAll('.toast').forEach(t => t.classList.remove('show'));
}, 4000);
</script>

</body>
</html>