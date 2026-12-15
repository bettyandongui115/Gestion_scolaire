<?php
// admin_surveillant_general.php - Tableau de bord du Surveillant Général
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

/* =====================================================================
 * OUTILS
 * ===================================================================== */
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

/* =====================================================================
 * S'ASSURER QUE LES TABLES EXISTENT
 * ===================================================================== */
try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS appels_presence (
            id_appel INT AUTO_INCREMENT PRIMARY KEY,
            id_classe INT NOT NULL,
            id_annee INT NOT NULL,
            date_appel DATE NOT NULL,
            moment ENUM('MATIN','SOIR') NOT NULL,
            id_surveillant INT NOT NULL,
            date_saisie DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_appel (id_classe, date_appel, moment),
            KEY fk_appel_classe (id_classe),
            KEY fk_appel_annee (id_annee)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS appels_presence_details (
            id_detail INT AUTO_INCREMENT PRIMARY KEY,
            id_appel INT NOT NULL,
            id_eleve INT NOT NULL,
            statut ENUM('PRESENT','ABSENT','RETARD','EXCUSE') NOT NULL DEFAULT 'PRESENT',
            motif VARCHAR(255) NULL,
            KEY fk_detail_appel (id_appel),
            KEY fk_detail_eleve (id_eleve),
            CONSTRAINT fk_detail_appel FOREIGN KEY (id_appel)
                REFERENCES appels_presence(id_appel) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS punitions_eleves (
            id_punition INT AUTO_INCREMENT PRIMARY KEY,
            id_eleve INT NOT NULL,
            id_classe INT NOT NULL,
            id_annee INT NOT NULL,
            date_punition DATE NOT NULL,
            type_punition VARCHAR(100) NOT NULL,
            description TEXT NULL,
            id_surveillant INT NOT NULL,
            statut ENUM('EN_ATTENTE','VUE','TRAITEE') NOT NULL DEFAULT 'EN_ATTENTE',
            date_saisie DATETIME DEFAULT CURRENT_TIMESTAMP,
            date_notification DATETIME NULL,
            KEY fk_punition_eleve (id_eleve),
            KEY fk_punition_classe (id_classe),
            KEY fk_punition_annee (id_annee)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
} catch (PDOException $e) {
    error_log('[admin_surveillant_general] Création tables : ' . $e->getMessage());
}

/* =====================================================================
 * AUTORISATIONS
 * ===================================================================== */
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';
$user_id = (int)$_SESSION['user_id'];
$user = [];
$acces_autorise = false;

$roles_autorises = ['SURVEILLANT_GENERAL', 'PROMOTEUR', 'DG', 'DGA', 'DIRECTEUR_ETUDES','SURVEILLANT_ADJOINT'];

if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role
        FROM utilisateurs u
        JOIN roles r ON u.id_role = r.id_role
        WHERE u.id_utilisateur = ?
    ");
    $stmt->execute([$user_id]);
    $nom_role = $stmt->fetchColumn();
    if (in_array($nom_role, $roles_autorises, true)) {
        $acces_autorise = true;
        $role_nom = $nom_role;
    }
} elseif ($type_utilisateur === 'personnel') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role
        FROM personnel_administratif p
        JOIN roles r ON p.id_role = r.id_role
        WHERE p.id_personnel = ? AND p.actif = 1
    ");
    $stmt->execute([$user_id]);
    $nom_role = $stmt->fetchColumn();
    if (in_array($nom_role, $roles_autorises, true)) {
        $acces_autorise = true;
        $role_nom = $nom_role;
    }
}

if (!$acces_autorise) {
    header('Location: acces_refuse.php');
    exit;
}

// Infos utilisateur
if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ?");
} else {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ?");
}
$stmt->execute([$user_id]);
$user = $stmt->fetch() ?: [];

$user_prenom = $_SESSION['prenom'] ?? ($user['prenom'] ?? '');
$user_nom    = $_SESSION['nom']    ?? ($user['nom']    ?? '');
$badge_role  = 'Surveillant Général';

/* =====================================================================
 * ANNÉE ACTIVE
 * ===================================================================== */
$stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1 ORDER BY id_annee DESC LIMIT 1");
$annee_active = $stmt->fetch();
$id_annee_active = $annee_active ? (int)$annee_active['id_annee'] : 0;

/* =====================================================================
 * TRAITEMENT DES ACTIONS
 * ===================================================================== */
$message = '';
$erreur = '';
$action = $_POST['action'] ?? '';

// =====================================================================
// 1) ENREGISTRER UN APPEL DE PRÉSENCE
// =====================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'enregistrer_appel') {
    $id_classe = (int)($_POST['id_classe'] ?? 0);
    $moment = $_POST['moment'] ?? '';
    $statuts = $_POST['statut'] ?? [];
    $motifs = $_POST['motif'] ?? [];

    if ($id_classe <= 0 || !in_array($moment, ['MATIN', 'SOIR'], true)) {
        $erreur = 'Classe ou moment invalide.';
    } elseif ($id_annee_active <= 0) {
        $erreur = 'Aucune année scolaire active.';
    } else {
        try {
            $pdo->beginTransaction();

            $date_appel = date('Y-m-d');

            $stmt = $pdo->prepare("
                SELECT id_appel FROM appels_presence
                WHERE id_classe = ? AND date_appel = ? AND moment = ?
            ");
            $stmt->execute([$id_classe, $date_appel, $moment]);
            $id_appel = $stmt->fetchColumn();

            if ($id_appel) {
                $stmt = $pdo->prepare("
                    UPDATE appels_presence
                    SET id_surveillant = ?, date_saisie = NOW()
                    WHERE id_appel = ?
                ");
                $stmt->execute([$user_id, $id_appel]);

                $pdo->prepare("DELETE FROM appels_presence_details WHERE id_appel = ?")
                    ->execute([$id_appel]);
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO appels_presence (id_classe, id_annee, date_appel, moment, id_surveillant)
                    VALUES (?, ?, ?, ?, ?)
                ");
                $stmt->execute([$id_classe, $id_annee_active, $date_appel, $moment, $user_id]);
                $id_appel = (int)$pdo->lastInsertId();
            }

            $stmt = $pdo->prepare("
                SELECT e.id_eleve FROM eleves e
                JOIN inscriptions i ON e.id_eleve = i.id_eleve
                WHERE i.id_classe = ? AND i.id_annee = ? AND e.statut = 'ACTIF'
            ");
            $stmt->execute([$id_classe, $id_annee_active]);
            $ids_valides = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

            $stmt = $pdo->prepare("
                INSERT INTO appels_presence_details (id_appel, id_eleve, statut, motif)
                VALUES (?, ?, ?, ?)
            ");

            $nb_saisis = 0;
            foreach ($statuts as $id_eleve => $statut) {
                $id_eleve = (int)$id_eleve;
                if (!in_array($id_eleve, $ids_valides, true)) continue;
                if (!in_array($statut, ['PRESENT', 'ABSENT', 'RETARD', 'EXCUSE'], true)) continue;

                $motif = trim((string)($motifs[$id_eleve] ?? ''));
                if ($motif === '') $motif = null;

                $stmt->execute([$id_appel, $id_eleve, $statut, $motif]);
                $nb_saisis++;
            }

            $pdo->commit();
            $message = "Appel du " . ($moment === 'MATIN' ? 'matin' : 'soir') . " enregistré : $nb_saisis élève(s).";
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('[admin_surveillant_general] enregistrer_appel : ' . $e->getMessage());
            $erreur = 'Erreur lors de l\'enregistrement de l\'appel.';
        }
    }
}

// =====================================================================
// 2) ENREGISTRER UNE PUNITION + NOTIFIER LE DIRECTEUR DES ÉTUDES
// =====================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'enregistrer_punition') {
    $id_eleve = (int)($_POST['id_eleve'] ?? 0);
    $id_classe = (int)($_POST['id_classe'] ?? 0);
    $type_punition = trim($_POST['type_punition'] ?? '');
    $description = trim($_POST['description'] ?? '');

    if ($id_eleve <= 0 || $id_classe <= 0 || $type_punition === '') {
        $erreur = 'Élève, classe ou type de punition manquant.';
    } elseif ($id_annee_active <= 0) {
        $erreur = 'Aucune année scolaire active.';
    } else {
        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                INSERT INTO punitions_eleves
                    (id_eleve, id_classe, id_annee, date_punition, type_punition, description, id_surveillant, statut, date_notification)
                VALUES (?, ?, ?, CURDATE(), ?, ?, ?, 'EN_ATTENTE', NOW())
            ");
            $stmt->execute([$id_eleve, $id_classe, $id_annee_active, $type_punition, $description, $user_id]);
            $id_punition = (int)$pdo->lastInsertId();

            $stmt = $pdo->prepare("
                SELECT p.id_personnel, p.nom, p.prenom
                FROM personnel_administratif p
                JOIN roles r ON p.id_role = r.id_role
                WHERE r.nom_role = 'DIRECTEUR_ETUDES' AND p.actif = 1
                LIMIT 1
            ");
            $stmt->execute();
            $directeur = $stmt->fetch();

            $stmt = $pdo->prepare("
                SELECT e.nom, e.prenom, e.matricule, c.libelle AS classe
                FROM eleves e
                LEFT JOIN classes c ON c.id_classe = ?
                WHERE e.id_eleve = ?
            ");
            $stmt->execute([$id_classe, $id_eleve]);
            $eleve_info = $stmt->fetch();

            if ($directeur && $eleve_info) {
                $contenu  = "Bonjour,\n\n";
                $contenu .= "Une punition a été enregistrée par le Surveillant Général :\n\n";
                $contenu .= "Élève      : " . $eleve_info['prenom'] . ' ' . $eleve_info['nom'] . "\n";
                $contenu .= "Matricule  : " . $eleve_info['matricule'] . "\n";
                $contenu .= "Classe     : " . $eleve_info['classe'] . "\n";
                $contenu .= "Type       : " . $type_punition . "\n";
                $contenu .= "Description: " . ($description !== '' ? $description : '—') . "\n";
                $contenu .= "Date       : " . date('d/m/Y H:i') . "\n\n";
                $contenu .= "Merci de prendre les dispositions nécessaires.\n";

                $stmt = $pdo->prepare("
                    INSERT INTO messages
                        (id_parent, type_expediteur, expediteur, id_destinataire, type_destinataire, contenu, date_envoi, lu)
                    VALUES
                        (?, 'personnel', 'DESTINATAIRE', ?, 'personnel', ?, NOW(), 0)
                ");
                $stmt->execute([$user_id, $directeur['id_personnel'], $contenu]);
            }

            $pdo->commit();
            $message = 'Punition enregistrée et notifiée au Directeur des Études.';
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('[admin_surveillant_general] enregistrer_punition : ' . $e->getMessage());
            $erreur = 'Erreur lors de l\'enregistrement de la punition.';
        }
    }
}

/* =====================================================================
 * CHARGEMENT DES DONNÉES
 * ===================================================================== */

// Classes actives
$classes = [];
if ($id_annee_active > 0) {
    $stmt = $pdo->prepare("
        SELECT c.id_classe, c.libelle, n.libelle AS niveau
        FROM classes c
        JOIN niveaux n ON c.id_niveau = n.id_niveau
        WHERE c.statut = 'ACTIVE'
        ORDER BY n.libelle, c.libelle
    ");
    $stmt->execute();
    $classes = $stmt->fetchAll();
}

// Élèves par classe
$eleves_par_classe = [];
if ($id_annee_active > 0) {
    $stmt = $pdo->prepare("
        SELECT e.id_eleve, e.nom, e.prenom, e.matricule, i.id_classe
        FROM eleves e
        JOIN inscriptions i ON e.id_eleve = i.id_eleve
        WHERE i.id_annee = ? AND e.statut = 'ACTIF'
        ORDER BY e.nom, e.prenom
    ");
    $stmt->execute([$id_annee_active]);
    foreach ($stmt->fetchAll() as $row) {
        $eleves_par_classe[(int)$row['id_classe']][] = $row;
    }
}

// Classes sélectionnées (GET)
$id_classe_selected = (int)($_GET['id_classe'] ?? 0);
$moment_selected = $_GET['moment'] ?? 'MATIN';
if (!in_array($moment_selected, ['MATIN', 'SOIR'], true)) $moment_selected = 'MATIN';

$ids_classes = array_map('intval', array_column($classes, 'id_classe'));
if (!in_array($id_classe_selected, $ids_classes, true)) {
    $id_classe_selected = 0;
}

// Élèves de la classe sélectionnée + statuts du jour
$eleves_classe = [];
$statuts_du_jour = [];
if ($id_classe_selected > 0) {
    $eleves_classe = $eleves_par_classe[$id_classe_selected] ?? [];

    $stmt = $pdo->prepare("
        SELECT apd.id_eleve, apd.statut, apd.motif
        FROM appels_presence_details apd
        JOIN appels_presence ap ON apd.id_appel = ap.id_appel
        WHERE ap.id_classe = ? AND ap.date_appel = CURDATE() AND ap.moment = ?
    ");
    $stmt->execute([$id_classe_selected, $moment_selected]);
    foreach ($stmt->fetchAll() as $row) {
        $statuts_du_jour[(int)$row['id_eleve']] = [
            'statut' => $row['statut'],
            'motif' => $row['motif'],
        ];
    }
}

/* =====================================================================
 * STATISTIQUES DU JOUR
 * ===================================================================== */
$stats = [
    'total_eleves' => 0,
    'appels_matin' => 0,
    'appels_soir' => 0,
    'absents_jour' => 0,
    'punitions_jour' => 0,
    'punitions_non_vues' => 0,
];

if ($id_annee_active > 0) {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM eleves e
        JOIN inscriptions i ON e.id_eleve = i.id_eleve
        WHERE i.id_annee = ? AND e.statut = 'ACTIF'
    ");
    $stmt->execute([$id_annee_active]);
    $stats['total_eleves'] = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare("
        SELECT moment, COUNT(*) AS total
        FROM appels_presence
        WHERE date_appel = CURDATE() AND id_annee = ?
        GROUP BY moment
    ");
    $stmt->execute([$id_annee_active]);
    foreach ($stmt->fetchAll() as $row) {
        if ($row['moment'] === 'MATIN') $stats['appels_matin'] = (int)$row['total'];
        if ($row['moment'] === 'SOIR') $stats['appels_soir'] = (int)$row['total'];
    }

    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM appels_presence_details apd
        JOIN appels_presence ap ON apd.id_appel = ap.id_appel
        WHERE ap.date_appel = CURDATE()
          AND ap.id_annee = ?
          AND apd.statut = 'ABSENT'
    ");
    $stmt->execute([$id_annee_active]);
    $stats['absents_jour'] = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM punitions_eleves
        WHERE date_punition = CURDATE() AND id_annee = ?
    ");
    $stmt->execute([$id_annee_active]);
    $stats['punitions_jour'] = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM punitions_eleves
        WHERE statut = 'EN_ATTENTE' AND id_annee = ?
    ");
    $stmt->execute([$id_annee_active]);
    $stats['punitions_non_vues'] = (int)$stmt->fetchColumn();
}

/* =====================================================================
 * HISTORIQUE DES APPELS — TOUTE L'ANNÉE (avec filtre date optionnel)
 * ===================================================================== */
$filtre_date_appel = trim($_GET['date_appel'] ?? '');
if ($filtre_date_appel !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $filtre_date_appel)) {
    $filtre_date_appel = '';
}

$historique_appels = [];
$stats_appels_annee = ['total' => 0, 'matin' => 0, 'soir' => 0];

if ($id_annee_active > 0) {
    $sql = "
        SELECT ap.id_appel, ap.date_appel, ap.moment, ap.date_saisie,
               c.libelle AS classe, n.libelle AS niveau,
               (SELECT COUNT(*) FROM appels_presence_details apd
                WHERE apd.id_appel = ap.id_appel) AS nb_eleves,
               (SELECT COUNT(*) FROM appels_presence_details apd
                WHERE apd.id_appel = ap.id_appel AND apd.statut = 'PRESENT') AS nb_presents,
               (SELECT COUNT(*) FROM appels_presence_details apd
                WHERE apd.id_appel = ap.id_appel AND apd.statut = 'ABSENT') AS nb_absents,
               (SELECT COUNT(*) FROM appels_presence_details apd
                WHERE apd.id_appel = ap.id_appel AND apd.statut = 'RETARD') AS nb_retards,
               (SELECT COUNT(*) FROM appels_presence_details apd
                WHERE apd.id_appel = ap.id_appel AND apd.statut = 'EXCUSE') AS nb_excuses
        FROM appels_presence ap
        JOIN classes c ON ap.id_classe = c.id_classe
        JOIN niveaux n ON c.id_niveau = n.id_niveau
        WHERE ap.id_annee = ?
    ";
    $params = [$id_annee_active];

    if ($filtre_date_appel !== '') {
        $sql .= " AND ap.date_appel = ? ";
        $params[] = $filtre_date_appel;
    }

    $sql .= " ORDER BY ap.date_appel DESC, ap.moment DESC, c.libelle ASC LIMIT 500";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $historique_appels = $stmt->fetchAll();

    foreach ($historique_appels as $ap) {
        $stats_appels_annee['total']++;
        if ($ap['moment'] === 'MATIN') $stats_appels_annee['matin']++;
        if ($ap['moment'] === 'SOIR') $stats_appels_annee['soir']++;
    }
}

/* =====================================================================
 * PUNITIONS — TOUTE L'ANNÉE (avec filtre date optionnel)
 * ===================================================================== */
$filtre_date_punition = trim($_GET['date_punition'] ?? '');
if ($filtre_date_punition !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $filtre_date_punition)) {
    $filtre_date_punition = '';
}

$punitions_liste = [];
$stats_punitions = ['total' => 0, 'en_attente' => 0, 'vue' => 0, 'traitee' => 0];

if ($id_annee_active > 0) {
    $sql = "
        SELECT p.id_punition, p.date_punition, p.type_punition, p.description, p.statut,
               p.date_saisie,
               e.nom, e.prenom, e.matricule,
               c.libelle AS classe
        FROM punitions_eleves p
        JOIN eleves e ON p.id_eleve = e.id_eleve
        LEFT JOIN classes c ON p.id_classe = c.id_classe
        WHERE p.id_annee = ?
    ";
    $params = [$id_annee_active];

    if ($filtre_date_punition !== '') {
        $sql .= " AND p.date_punition = ? ";
        $params[] = $filtre_date_punition;
    }

    $sql .= " ORDER BY p.date_punition DESC, p.date_saisie DESC LIMIT 500";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $punitions_liste = $stmt->fetchAll();

    foreach ($punitions_liste as $p) {
        $stats_punitions['total']++;
        if ($p['statut'] === 'EN_ATTENTE') $stats_punitions['en_attente']++;
        elseif ($p['statut'] === 'VUE') $stats_punitions['vue']++;
        elseif ($p['statut'] === 'TRAITEE') $stats_punitions['traitee']++;
    }
}

// Messages non lus
$stmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE id_destinataire = ? AND lu = 0");
$stmt->execute([$user_id]);
$non_lus = (int)$stmt->fetchColumn();

$date_du_jour = date('d/m/Y');
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Surveillant Général - Centre Scolaire Henri Asnath</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        .fw-black { font-weight: 900 !important; }
        .min-w-0  { min-width: 0 !important; }
        @media (min-width: 992px) { main { margin-left: 260px !important; } }

        .statut-btn { width: 100%; }
        .statut-btn input { display: none; }
        .statut-btn label {
            display: block;
            padding: 6px 10px;
            border-radius: 8px;
            text-align: center;
            font-size: 0.75rem;
            font-weight: 700;
            cursor: pointer;
            border: 2px solid #E2E8F0;
            background: #F8FAFC;
            color: #475569;
            transition: all 0.15s;
        }
        .statut-btn input:checked + label[data-statut="PRESENT"] { background: #DCFCE7; border-color: #10B981; color: #166534; }
        .statut-btn input:checked + label[data-statut="ABSENT"]  { background: #FEE2E2; border-color: #DC2626; color: #991B1B; }
        .statut-btn input:checked + label[data-statut="RETARD"]  { background: #FEF3C7; border-color: #F59E0B; color: #92400E; }
        .statut-btn input:checked + label[data-statut="EXCUSE"]  { background: #DBEAFE; border-color: #2563EB; color: #1E40AF; }

        .scroll-table { max-height: 600px; overflow-y: auto; }
        .scroll-table thead th { position: sticky; top: 0; background: white; z-index: 1; box-shadow: 0 1px 0 #E2E8F0; }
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
            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="offcanvas"></button>
        </div>
        <div class="offcanvas-body p-0">
            <div class="p-3">
                <a href="admin_surveillant_general.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                    <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
                </a>
                <a href="#section-appel"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-clipboard-check" style="width: 20px; text-align: center;"></i> Appel de présence
                </a>
                <a href="#section-punition"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-gavel" style="width: 20px; text-align: center;"></i> Punition
                </a>
                <a href="#section-historique-appels"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-history" style="width: 20px; text-align: center;"></i> Historique appels
                </a>
                <a href="#section-punis"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-user-slash" style="width: 20px; text-align: center;"></i> Élèves punis
                </a>
                <a href="admin_messagerie.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-envelope" style="width: 20px; text-align: center;"></i>
                    <span class="flex-grow-1">Messagerie</span>
                    <?php if($non_lus > 0): ?>
                        <span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;"><?= $non_lus ?></span>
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
            <p class="text-uppercase fw-bold mb-2 px-2 mt-2"
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Menu principal</p>

            <a href="admin_surveillant_general.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
            </a>

            <a href="#section-appel"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-clipboard-check" style="width: 20px; text-align: center;"></i> Appel de présence
            </a>

            <a href="#section-punition"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-gavel" style="width: 20px; text-align: center;"></i> Punition
            </a>

            <p class="text-uppercase fw-bold mb-2 px-2 mt-4"
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Historique</p>

            <a href="#section-historique-appels"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-history" style="width: 20px; text-align: center;"></i> Historique appels
            </a>

            <a href="#section-punis"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-user-slash" style="width: 20px; text-align: center;"></i> Élèves punis
            </a>

            <p class="text-uppercase fw-bold mb-2 px-2 mt-4"
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Communication</p>

            <a href="admin_messagerie.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-envelope" style="width: 20px; text-align: center;"></i>
                <span class="flex-grow-1">Messagerie</span>
                <?php if($non_lus > 0): ?>
                    <span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;"><?= $non_lus ?></span>
                <?php endif; ?>
            </a>
        </nav>

        <div class="p-3 border-top border-white border-opacity-10">
            <a href="logout.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 text-decoration-none fw-medium"
               style="color: #FCA5A5; font-size: 0.875rem;">
                <i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion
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
                            data-bs-toggle="offcanvas" data-bs-target="#sidebarMobile"
                            style="background: white; box-shadow: 0 2px 10px rgba(0,0,0,0.08);">
                        <i class="fas fa-bars" style="color: #0A2540; font-size: 1.2rem;"></i>
                    </button>

                    <div>
                        <h4 class="fw-black mb-1" style="font-family: 'Playfair Display', serif; color: #0A2540;">
                            <i class="fas fa-user-shield me-2" style="color: #D4AF37;"></i>
                            Surveillant Général
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-calendar-alt me-1" style="color: #D4AF37;"></i>
                            <?= h($date_du_jour) ?>
                            <span class="badge rounded-pill ms-2 fw-semibold"
                                  style="background: rgba(10, 37, 64, 0.08); color: #0A2540;">
                                <?= h($annee_active['libelle'] ?? 'Aucune année active') ?>
                            </span>
                        </p>
                    </div>
                </div>

                <a href="logout.php"
                   class="btn btn-sm rounded-pill fw-semibold"
                   style="background: rgba(220, 38, 38, 0.08); color: #DC2626; border: 1px solid rgba(220, 38, 38, 0.15); padding: 8px 18px;">
                    <i class="fas fa-sign-out-alt me-1"></i> Déconnexion
                </a>
            </div>

            <!-- ===== MESSAGES ===== -->
            <?php if ($message): ?>
            <div class="alert border-0 rounded-4 d-flex align-items-center mb-3"
                 style="background: #DCFCE7; color: #166534; border-left: 4px solid #10B981 !important;">
                <i class="fas fa-check-circle me-2"></i>
                <span class="small fw-medium flex-grow-1"><?= h($message) ?></span>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
            <?php endif; ?>

            <?php if ($erreur): ?>
            <div class="alert border-0 rounded-4 d-flex align-items-center mb-3"
                 style="background: #FEE2E2; color: #991B1B; border-left: 4px solid #DC2626 !important;">
                <i class="fas fa-exclamation-circle me-2"></i>
                <span class="small fw-medium flex-grow-1"><?= h($erreur) ?></span>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
            <?php endif; ?>

            <!-- ===== STATISTIQUES DU JOUR ===== -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-md-4 col-lg-2">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 44px; height: 44px; background: rgba(59, 130, 246, 0.12); color: #2563EB; font-size: 1.2rem;">
                                <i class="fas fa-users"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.6rem; color: #0A2540;"><?= (int)$stats['total_eleves'] ?></div>
                        <div class="small text-secondary fw-semibold">Élèves actifs</div>
                    </div>
                </div>

                <div class="col-6 col-md-4 col-lg-2">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 44px; height: 44px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.2rem;">
                                <i class="fas fa-sun"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.6rem; color: #059669;"><?= (int)$stats['appels_matin'] ?></div>
                        <div class="small text-secondary fw-semibold">Appels matin</div>
                    </div>
                </div>

                <div class="col-6 col-md-4 col-lg-2">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 44px; height: 44px; background: rgba(139, 92, 246, 0.12); color: #7C3AED; font-size: 1.2rem;">
                                <i class="fas fa-moon"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.6rem; color: #7C3AED;"><?= (int)$stats['appels_soir'] ?></div>
                        <div class="small text-secondary fw-semibold">Appels soir</div>
                    </div>
                </div>

                <div class="col-6 col-md-4 col-lg-2">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 44px; height: 44px; background: rgba(220, 38, 38, 0.12); color: #DC2626; font-size: 1.2rem;">
                                <i class="fas fa-user-slash"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.6rem; color: #DC2626;"><?= (int)$stats['absents_jour'] ?></div>
                        <div class="small text-secondary fw-semibold">Absents (jour)</div>
                    </div>
                </div>

                <div class="col-6 col-md-4 col-lg-2">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 44px; height: 44px; background: rgba(245, 158, 11, 0.12); color: #D97706; font-size: 1.2rem;">
                                <i class="fas fa-gavel"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.6rem; color: #D97706;"><?= (int)$stats['punitions_jour'] ?></div>
                        <div class="small text-secondary fw-semibold">Punitions (jour)</div>
                    </div>
                </div>

                <div class="col-6 col-md-4 col-lg-2">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 44px; height: 44px; background: rgba(234, 88, 12, 0.12); color: #EA580C; font-size: 1.2rem;">
                                <i class="fas fa-bell"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.6rem; color: #EA580C;"><?= (int)$stats['punitions_non_vues'] ?></div>
                        <div class="small text-secondary fw-semibold">À traiter</div>
                    </div>
                </div>
            </div>

            <!-- ============================================================
                 SECTION APPEL DE PRÉSENCE
                 ============================================================ -->
            <div class="card border-0 rounded-4 shadow-sm mb-4" id="section-appel">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-clipboard-check me-2" style="color: #D4AF37;"></i>
                            Appel de présence (2× par jour)
                        </h6>
                        <span class="badge rounded-pill fw-semibold"
                              style="background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 0.75rem; padding: 6px 14px;">
                            Matin &amp; Soir
                        </span>
                    </div>

                    <form method="GET" class="row g-3 align-items-end mb-4">
                        <div class="col-md-5">
                            <label class="form-label fw-semibold small">Classe</label>
                            <select name="id_classe" class="form-select rounded-3 border-0 shadow-sm"
                                    style="padding: 10px 14px; background: #F8FAFC;"
                                    required onchange="this.form.submit()">
                                <option value="">-- Sélectionner une classe --</option>
                                <?php foreach ($classes as $cl): ?>
                                    <option value="<?= (int)$cl['id_classe'] ?>"
                                        <?= $id_classe_selected === (int)$cl['id_classe'] ? 'selected' : '' ?>>
                                        <?= h($cl['libelle']) ?> (<?= h($cl['niveau']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label fw-semibold small">Moment</label>
                            <div class="d-flex gap-2">
                                <a href="?id_classe=<?= (int)$id_classe_selected ?>&moment=MATIN"
                                   class="btn rounded-pill fw-semibold flex-grow-1"
                                   style="padding: 10px 14px; <?= $moment_selected === 'MATIN' ? 'background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none;' : 'background: #F8FAFC; color: #475569; border: 1px solid #E2E8F0;' ?>">
                                    <i class="fas fa-sun me-1"></i> Matin
                                </a>
                                <a href="?id_classe=<?= (int)$id_classe_selected ?>&moment=SOIR"
                                   class="btn rounded-pill fw-semibold flex-grow-1"
                                   style="padding: 10px 14px; <?= $moment_selected === 'SOIR' ? 'background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none;' : 'background: #F8FAFC; color: #475569; border: 1px solid #E2E8F0;' ?>">
                                    <i class="fas fa-moon me-1"></i> Soir
                                </a>
                            </div>
                        </div>

                        <div class="col-md-3">
                            <?php if ($id_classe_selected > 0): ?>
                                <div class="text-end">
                                    <small class="text-secondary d-block">
                                        <i class="fas fa-info-circle me-1" style="color: #D4AF37;"></i>
                                        <?= count($eleves_classe) ?> élève(s)
                                    </small>
                                </div>
                            <?php endif; ?>
                        </div>
                    </form>

                    <?php if ($id_classe_selected > 0 && !empty($eleves_classe)): ?>
                        <form method="POST">
                            <input type="hidden" name="action" value="enregistrer_appel">
                            <input type="hidden" name="id_classe" value="<?= (int)$id_classe_selected ?>">
                            <input type="hidden" name="moment" value="<?= h($moment_selected) ?>">

                            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3 p-3 rounded-3"
                                 style="background: #F8FAFC;">
                                <span class="small fw-semibold" style="color: #0A2540;">
                                    <i class="fas fa-bolt me-1" style="color: #D4AF37;"></i>
                                    Actions rapides
                                </span>
                                <div class="d-flex gap-2">
                                    <button type="button" class="btn btn-sm rounded-pill fw-semibold"
                                            style="background: #DCFCE7; color: #166534; border: none; padding: 6px 14px;"
                                            onclick="toutMarquer('PRESENT')">
                                        <i class="fas fa-check me-1"></i> Tous présents
                                    </button>
                                    <button type="button" class="btn btn-sm rounded-pill fw-semibold"
                                            style="background: #FEE2E2; color: #991B1B; border: none; padding: 6px 14px;"
                                            onclick="toutMarquer('ABSENT')">
                                        <i class="fas fa-times me-1"></i> Tous absents
                                    </button>
                                </div>
                            </div>

                            <div class="table-responsive">
                                <table class="table table-hover align-middle mb-0">
                                    <thead>
                                        <tr>
                                            <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem; width: 100px;">Matricule</th>
                                            <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Élève</th>
                                            <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem; min-width: 340px;">Statut</th>
                                            <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem; min-width: 200px;">Motif (si absent/retard)</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                    <?php foreach ($eleves_classe as $el):
                                        $id_el = (int)$el['id_eleve'];
                                        $statut_actuel = $statuts_du_jour[$id_el]['statut'] ?? 'PRESENT';
                                        $motif_actuel = $statuts_du_jour[$id_el]['motif'] ?? '';
                                    ?>
                                        <tr>
                                            <td>
                                                <code style="color: #B8941F; background: rgba(212, 175, 55, 0.1); padding: 2px 8px; border-radius: 6px; font-size: 0.75rem;">
                                                    <?= h($el['matricule'] ?? '') ?>
                                                </code>
                                            </td>
                                            <td>
                                                <strong style="color: #0A2540;">
                                                    <?= h($el['prenom'] . ' ' . $el['nom']) ?>
                                                </strong>
                                            </td>
                                            <td>
                                                <div class="d-flex gap-1 flex-wrap">
                                                    <?php foreach (['PRESENT' => 'Présent', 'ABSENT' => 'Absent', 'RETARD' => 'Retard', 'EXCUSE' => 'Excusé'] as $code => $lib): ?>
                                                        <div class="statut-btn flex-grow-1" style="min-width: 78px;">
                                                            <input type="radio"
                                                                   name="statut[<?= $id_el ?>]"
                                                                   id="statut_<?= $id_el ?>_<?= $code ?>"
                                                                   value="<?= $code ?>"
                                                                   <?= $statut_actuel === $code ? 'checked' : '' ?>>
                                                            <label for="statut_<?= $id_el ?>_<?= $code ?>" data-statut="<?= $code ?>">
                                                                <?= $lib ?>
                                                            </label>
                                                        </div>
                                                    <?php endforeach; ?>
                                                </div>
                                            </td>
                                            <td>
                                                <input type="text"
                                                       name="motif[<?= $id_el ?>]"
                                                       class="form-control form-control-sm rounded-3 border-0"
                                                       style="background: #F8FAFC; padding: 8px 12px;"
                                                       value="<?= h($motif_actuel) ?>"
                                                       placeholder="Raison de l'absence...">
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>

                            <div class="d-flex justify-content-end mt-3">
                                <button type="submit" class="btn rounded-pill fw-semibold px-4"
                                        style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 12px 24px;">
                                    <i class="fas fa-save me-1"></i>
                                    Enregistrer l'appel du <?= $moment_selected === 'MATIN' ? 'matin' : 'soir' ?>
                                </button>
                            </div>
                        </form>

                    <?php elseif ($id_classe_selected > 0): ?>
                        <div class="text-center py-4 text-secondary">
                            <i class="fas fa-users" style="font-size: 2rem; color: #CBD5E1;"></i>
                            <p class="mt-2 mb-0 small fw-semibold">Aucun élève dans cette classe.</p>
                        </div>
                    <?php else: ?>
                        <div class="text-center py-4 text-secondary">
                            <i class="fas fa-hand-pointer" style="font-size: 2rem; color: #CBD5E1;"></i>
                            <p class="mt-2 mb-0 small fw-semibold">Sélectionnez une classe pour commencer l'appel.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- ============================================================
                 SECTION PUNITION
                 ============================================================ -->
            <div class="card border-0 rounded-4 shadow-sm mb-4" id="section-punition">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-gavel me-2" style="color: #D4AF37;"></i>
                            Signaler une punition
                        </h6>
                        <span class="badge rounded-pill fw-semibold"
                              style="background: rgba(220, 38, 38, 0.08); color: #DC2626; font-size: 0.75rem; padding: 6px 14px;">
                            <i class="fas fa-bell me-1"></i> Notification automatique au Directeur des Études
                        </span>
                    </div>

                    <form method="POST" id="formPunition">
                        <input type="hidden" name="action" value="enregistrer_punition">

                        <div class="row g-3 mb-3">
                            <div class="col-md-4">
                                <label class="form-label fw-semibold small">Classe <span class="text-danger">*</span></label>
                                <select id="selectClassePunition" name="id_classe"
                                        class="form-select rounded-3 border-0 shadow-sm"
                                        style="padding: 10px 14px; background: #F8FAFC;" required>
                                    <option value="">-- Sélectionner --</option>
                                    <?php foreach ($classes as $cl): ?>
                                        <option value="<?= (int)$cl['id_classe'] ?>">
                                            <?= h($cl['libelle']) ?> (<?= h($cl['niveau']) ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="col-md-4">
                                <label class="form-label fw-semibold small">Élève <span class="text-danger">*</span></label>
                                <select id="selectElevePunition" name="id_eleve"
                                        class="form-select rounded-3 border-0 shadow-sm"
                                        style="padding: 10px 14px; background: #F8FAFC;" required disabled>
                                    <option value="">-- Sélectionner une classe d'abord --</option>
                                </select>
                            </div>

                            <div class="col-md-4">
                                <label class="form-label fw-semibold small">Type de punition <span class="text-danger">*</span></label>
                                <select name="type_punition" class="form-select rounded-3 border-0 shadow-sm"
                                        style="padding: 10px 14px; background: #F8FAFC;" required>
                                    <option value="">-- Sélectionner --</option>
                                    <option value="Avertissement oral">Avertissement oral</option>
                                    <option value="Avertissement écrit">Avertissement écrit</option>
                                    <option value="Retenue">Retenue</option>
                                    <option value="Travail supplémentaire">Travail supplémentaire</option>
                                    <option value="Exclusion temporaire">Exclusion temporaire</option>
                                    <option value="Convocation des parents">Convocation des parents</option>
                                    <option value="Autre">Autre</option>
                                </select>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-semibold small">Description / Motif <span class="text-danger">*</span></label>
                            <textarea name="description" rows="3"
                                      class="form-control rounded-3 border-0 shadow-sm"
                                      style="padding: 10px 14px; background: #F8FAFC;"
                                      required
                                      placeholder="Décrivez la situation : ce que l'élève a fait, le contexte, la sanction appliquée..."></textarea>
                        </div>

                        <div class="d-flex justify-content-end">
                            <button type="submit" class="btn rounded-pill fw-semibold px-4"
                                    style="background: #DC2626; color: white; border: none; padding: 12px 24px;"
                                    onclick="return confirm('Confirmez-vous l\'enregistrement de cette punition ?\n\nLe Directeur des Études recevra une notification immédiate.');">
                                <i class="fas fa-paper-plane me-1"></i>
                                Signaler la punition
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- ============================================================
                 HISTORIQUE DES APPELS DE PRÉSENCE — TOUTE L'ANNÉE
                 ============================================================ -->
            <div class="card border-0 rounded-4 shadow-sm mb-4" id="section-historique-appels">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-3">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-history me-2" style="color: #D4AF37;"></i>
                            Historique des appels — année <?= h($annee_active['libelle'] ?? '') ?>
                        </h6>
                        <span class="badge rounded-pill fw-semibold"
                              style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.75rem; padding: 6px 14px;">
                            <?= count($historique_appels) ?> appel(s)
                            <?= $filtre_date_appel !== '' ? ' (filtré)' : '' ?>
                        </span>
                    </div>

                    <!-- Statistiques -->
                    <div class="row g-2 mb-3">
                        <div class="col-6 col-md-4">
                            <div class="p-2 rounded-3 text-center" style="background: #F8FAFC;">
                                <div class="fw-bold" style="color: #0A2540; font-size: 1.2rem;"><?= (int)$stats_appels_annee['total'] ?></div>
                                <div class="small text-secondary" style="font-size: 0.7rem;">Total appels</div>
                            </div>
                        </div>
                        <div class="col-6 col-md-4">
                            <div class="p-2 rounded-3 text-center" style="background: #FEF3C7;">
                                <div class="fw-bold" style="color: #92400E; font-size: 1.2rem;"><?= (int)$stats_appels_annee['matin'] ?></div>
                                <div class="small" style="color: #92400E; font-size: 0.7rem;">Matin</div>
                            </div>
                        </div>
                        <div class="col-6 col-md-4">
                            <div class="p-2 rounded-3 text-center" style="background: #EDE9FE;">
                                <div class="fw-bold" style="color: #5B21B6; font-size: 1.2rem;"><?= (int)$stats_appels_annee['soir'] ?></div>
                                <div class="small" style="color: #5B21B6; font-size: 0.7rem;">Soir</div>
                            </div>
                        </div>
                    </div>

                    <!-- Filtre date -->
                    <form method="GET" class="row g-2 align-items-end mb-3 p-3 rounded-3" style="background: #F8FAFC;">
                        <input type="hidden" name="id_classe" value="<?= (int)$id_classe_selected ?>">
                        <input type="hidden" name="moment" value="<?= h($moment_selected) ?>">
                        <input type="hidden" name="date_punition" value="<?= h($filtre_date_punition) ?>">

                        <div class="col-md-4">
                            <label class="form-label fw-semibold small mb-1">
                                <i class="fas fa-calendar-alt me-1" style="color: #D4AF37;"></i>
                                Filtrer par date (optionnel)
                            </label>
                            <input type="date" name="date_appel" value="<?= h($filtre_date_appel) ?>"
                                   class="form-control rounded-3 border-0 shadow-sm"
                                   style="padding: 8px 14px; background: white;"
                                   onchange="this.form.submit()">
                        </div>
                        <div class="col-md-3">
                            <?php if ($filtre_date_appel !== ''): ?>
                                <a href="?id_classe=<?= (int)$id_classe_selected ?>&moment=<?= h($moment_selected) ?>&date_punition=<?= h($filtre_date_punition) ?>"
                                   class="btn rounded-pill fw-semibold w-100"
                                   style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none; padding: 8px 14px;">
                                    <i class="fas fa-times me-1"></i> Retirer le filtre
                                </a>
                            <?php else: ?>
                                <small class="text-secondary d-block">
                                    <i class="fas fa-info-circle me-1" style="color: #D4AF37;"></i>
                                    Toute l'année affichée
                                </small>
                            <?php endif; ?>
                        </div>
                        <div class="col-md-5">
                            <small class="text-secondary d-block">
                                <i class="fas fa-info-circle me-1" style="color: #D4AF37;"></i>
                                Laissez vide pour voir toute l'année scolaire.
                            </small>
                        </div>
                    </form>

                    <?php if (empty($historique_appels)): ?>
                        <div class="text-center py-4 text-secondary">
                            <i class="fas fa-inbox" style="font-size: 2rem; color: #CBD5E1;"></i>
                            <p class="mt-2 mb-0 small fw-semibold">
                                <?= $filtre_date_appel !== ''
                                    ? 'Aucun appel enregistré le ' . h(date('d/m/Y', strtotime($filtre_date_appel))) . '.'
                                    : 'Aucun appel enregistré pour cette année scolaire.' ?>
                            </p>
                        </div>
                    <?php else: ?>
                        <div class="table-responsive scroll-table">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Date</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Classe</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-center" style="font-size: 0.7rem;">Moment</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-center" style="font-size: 0.7rem;">Élèves</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-center" style="font-size: 0.7rem;">Présents</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-center" style="font-size: 0.7rem;">Absents</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-center" style="font-size: 0.7rem;">Retards</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-center" style="font-size: 0.7rem;">Excusés</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Saisi à</th>
                                    </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($historique_appels as $ap):
                                    $moment_badge = $ap['moment'] === 'MATIN'
                                        ? ['#FEF3C7', '#92400E', 'Matin', 'fa-sun']
                                        : ['#EDE9FE', '#5B21B6', 'Soir', 'fa-moon'];
                                ?>
                                    <tr>
                                        <td class="text-secondary small text-nowrap">
                                            <strong style="color: #0A2540;"><?= h(date('d/m/Y', strtotime($ap['date_appel']))) ?></strong>
                                        </td>
                                        <td>
                                            <strong style="color: #0A2540;"><?= h($ap['classe']) ?></strong>
                                            <div class="text-secondary small"><?= h($ap['niveau']) ?></div>
                                        </td>
                                        <td class="text-center">
                                            <span class="badge rounded-pill fw-semibold"
                                                  style="background: <?= $moment_badge[0] ?>; color: <?= $moment_badge[1] ?>; font-size: 0.7rem; padding: 5px 12px;">
                                                <i class="fas <?= $moment_badge[3] ?> me-1"></i> <?= h($moment_badge[2]) ?>
                                            </span>
                                        </td>
                                        <td class="text-center fw-bold" style="color: #0A2540;"><?= (int)$ap['nb_eleves'] ?></td>
                                        <td class="text-center">
                                            <span class="badge rounded-pill fw-semibold"
                                                  style="background: #DCFCE7; color: #166534; font-size: 0.7rem; padding: 4px 10px;">
                                                <?= (int)$ap['nb_presents'] ?>
                                            </span>
                                        </td>
                                        <td class="text-center">
                                            <span class="badge rounded-pill fw-semibold"
                                                  style="background: #FEE2E2; color: #991B1B; font-size: 0.7rem; padding: 4px 10px;">
                                                <?= (int)$ap['nb_absents'] ?>
                                            </span>
                                        </td>
                                        <td class="text-center">
                                            <span class="badge rounded-pill fw-semibold"
                                                  style="background: #FEF3C7; color: #92400E; font-size: 0.7rem; padding: 4px 10px;">
                                                <?= (int)$ap['nb_retards'] ?>
                                            </span>
                                        </td>
                                        <td class="text-center">
                                            <span class="badge rounded-pill fw-semibold"
                                                  style="background: #DBEAFE; color: #1E40AF; font-size: 0.7rem; padding: 4px 10px;">
                                                <?= (int)$ap['nb_excuses'] ?>
                                            </span>
                                        </td>
                                        <td class="text-end text-secondary small text-nowrap">
                                            <?= h(date('H:i', strtotime($ap['date_saisie']))) ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- ============================================================
                 ÉLÈVES PUNIS — TOUTE L'ANNÉE
                 ============================================================ -->
            <div class="card border-0 rounded-4 shadow-sm mb-4" id="section-punis">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-3">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-user-slash me-2" style="color: #D4AF37;"></i>
                            Élèves punis
                            <?= $filtre_date_punition !== ''
                                ? ' — le ' . h(date('d/m/Y', strtotime($filtre_date_punition)))
                                : ' — année ' . h($annee_active['libelle'] ?? '') ?>
                        </h6>
                        <div class="d-flex gap-2 flex-wrap">
                            <span class="badge rounded-pill fw-semibold"
                                  style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.7rem; padding: 5px 12px;">
                                Total : <?= (int)$stats_punitions['total'] ?>
                            </span>
                            <span class="badge rounded-pill fw-semibold"
                                  style="background: #FEF3C7; color: #92400E; font-size: 0.7rem; padding: 5px 12px;">
                                En attente : <?= (int)$stats_punitions['en_attente'] ?>
                            </span>
                            <span class="badge rounded-pill fw-semibold"
                                  style="background: #DCFCE7; color: #166534; font-size: 0.7rem; padding: 5px 12px;">
                                Traitées : <?= (int)$stats_punitions['traitee'] ?>
                            </span>
                        </div>
                    </div>

                    <!-- Filtre date -->
                    <form method="GET" class="row g-2 align-items-end mb-3 p-3 rounded-3" style="background: #F8FAFC;">
                        <input type="hidden" name="id_classe" value="<?= (int)$id_classe_selected ?>">
                        <input type="hidden" name="moment" value="<?= h($moment_selected) ?>">
                        <input type="hidden" name="date_appel" value="<?= h($filtre_date_appel) ?>">

                        <div class="col-md-4">
                            <label class="form-label fw-semibold small mb-1">
                                <i class="fas fa-calendar-alt me-1" style="color: #D4AF37;"></i>
                                Filtrer par date (optionnel)
                            </label>
                            <input type="date" name="date_punition" value="<?= h($filtre_date_punition) ?>"
                                   class="form-control rounded-3 border-0 shadow-sm"
                                   style="padding: 8px 14px; background: white;"
                                   onchange="this.form.submit()">
                        </div>
                        <div class="col-md-3">
                            <?php if ($filtre_date_punition !== ''): ?>
                                <a href="?id_classe=<?= (int)$id_classe_selected ?>&moment=<?= h($moment_selected) ?>&date_appel=<?= h($filtre_date_appel) ?>"
                                   class="btn rounded-pill fw-semibold w-100"
                                   style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none; padding: 8px 14px;">
                                    <i class="fas fa-times me-1"></i> Retirer le filtre
                                </a>
                            <?php else: ?>
                                <small class="text-secondary d-block">
                                    <i class="fas fa-info-circle me-1" style="color: #D4AF37;"></i>
                                    Toute l'année affichée
                                </small>
                            <?php endif; ?>
                        </div>
                        <div class="col-md-5">
                            <small class="text-secondary d-block">
                                <i class="fas fa-info-circle me-1" style="color: #D4AF37;"></i>
                                Laissez vide pour voir toutes les punitions de l'année.
                            </small>
                        </div>
                    </form>

                    <?php if (empty($punitions_liste)): ?>
                        <div class="text-center py-4 text-secondary">
                            <i class="fas fa-check-circle" style="font-size: 2rem; color: #10B981;"></i>
                            <p class="mt-2 mb-0 small fw-semibold">
                                <?= $filtre_date_punition !== ''
                                    ? 'Aucune punition enregistrée le ' . h(date('d/m/Y', strtotime($filtre_date_punition))) . '.'
                                    : 'Aucune punition enregistrée pour cette année scolaire.' ?>
                            </p>
                        </div>
                    <?php else: ?>
                        <div class="table-responsive scroll-table">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Date</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Heure</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Élève</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Classe</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Type</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Motif</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Statut</th>
                                    </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($punitions_liste as $p):
                                    $statut_badge = [
                                        'EN_ATTENTE' => ['#FEF3C7', '#92400E', 'En attente', 'fa-clock'],
                                        'VUE'        => ['#DBEAFE', '#1E40AF', 'Vue', 'fa-eye'],
                                        'TRAITEE'    => ['#DCFCE7', '#166534', 'Traitée', 'fa-check-circle'],
                                    ][$p['statut']] ?? ['#F1F5F9', '#475569', $p['statut'], 'fa-circle'];
                                ?>
                                    <tr>
                                        <td class="text-secondary small text-nowrap">
                                            <strong style="color: #0A2540;"><?= h(date('d/m/Y', strtotime($p['date_punition']))) ?></strong>
                                        </td>
                                        <td class="text-secondary small text-nowrap">
                                            <i class="far fa-clock me-1"></i><?= h(date('H:i', strtotime($p['date_saisie']))) ?>
                                        </td>
                                        <td>
                                            <strong style="color: #0A2540;"><?= h($p['prenom'] . ' ' . $p['nom']) ?></strong>
                                            <div class="text-secondary small">
                                                <code style="color: #B8941F; background: rgba(212, 175, 55, 0.1); padding: 1px 6px; border-radius: 4px; font-size: 0.7rem;">
                                                    <?= h($p['matricule'] ?? '') ?>
                                                </code>
                                            </div>
                                        </td>
                                        <td class="text-secondary small"><?= h($p['classe'] ?? '—') ?></td>
                                        <td>
                                            <span class="badge rounded-pill fw-semibold"
                                                  style="background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 0.7rem; padding: 5px 12px;">
                                                <?= h($p['type_punition']) ?>
                                            </span>
                                        </td>
                                        <td class="text-secondary small" style="max-width: 300px;">
                                            <?= h(mb_strimwidth($p['description'] ?? '—', 0, 80, '…')) ?>
                                        </td>
                                        <td>
                                            <span class="badge rounded-pill fw-semibold"
                                                  style="background: <?= $statut_badge[0] ?>; color: <?= $statut_badge[1] ?>; font-size: 0.7rem; padding: 5px 12px;">
                                                <i class="fas <?= $statut_badge[3] ?> me-1"></i>
                                                <?= h($statut_badge[2]) ?>
                                            </span>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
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

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
// ===== Charger les élèves selon la classe sélectionnée (formulaire punition) =====
const ELEVES_PAR_CLASSE = <?= json_encode($eleves_par_classe, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

const selectClassePunition = document.getElementById('selectClassePunition');
const selectElevePunition = document.getElementById('selectElevePunition');

if (selectClassePunition && selectElevePunition) {
    selectClassePunition.addEventListener('change', function () {
        const idClasse = this.value;
        selectElevePunition.innerHTML = '';

        if (!idClasse || !ELEVES_PAR_CLASSE[idClasse]) {
            selectElevePunition.disabled = true;
            selectElevePunition.innerHTML = '<option value="">-- Sélectionner une classe d\'abord --</option>';
            return;
        }

        const eleves = ELEVES_PAR_CLASSE[idClasse];
        if (eleves.length === 0) {
            selectElevePunition.disabled = true;
            selectElevePunition.innerHTML = '<option value="">Aucun élève dans cette classe</option>';
            return;
        }

        selectElevePunition.disabled = false;
        selectElevePunition.innerHTML = '<option value="">-- Sélectionner un élève --</option>';

        eleves.forEach(function (e) {
            const opt = document.createElement('option');
            opt.value = e.id_eleve;
            opt.textContent = e.prenom + ' ' + e.nom + ' (' + e.matricule + ')';
            selectElevePunition.appendChild(opt);
        });
    });
}

// ===== Actions rapides sur l'appel =====
function toutMarquer(statut) {
    document.querySelectorAll('.statut-btn input[type="radio"]').forEach(function (input) {
        if (input.value === statut) input.checked = true;
    });
}
</script>

</body>
</html>