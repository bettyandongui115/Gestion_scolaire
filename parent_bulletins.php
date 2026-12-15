<?php
// parent_bulletins.php - Bulletins des enfants, accusé de lecture et renvoi (parent)
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';
require_once 'bulletins_fonctions.php';

$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$user_id = (int) ($_SESSION['parent_id'] ?? $_SESSION['user_id']);

if ($user_id <= 0 || ($type_utilisateur !== 'parent' && ($_SESSION['role_nom'] ?? '') !== 'PARENT')) {
    header('Location: acces_refuse.php');
    exit;
}

$stmt = $pdo->prepare("SELECT * FROM parents_tuteurs WHERE id_parent = ?");
$stmt->execute([$user_id]);
$parent = $stmt->fetch();
if (!$parent) {
    header('Location: logout.php');
    exit;
}

// =====================================================
// ===== HELPERS =====
// =====================================================
function table_existe(PDO $pdo, string $table): bool {
    static $cache = [];
    if (isset($cache[$table])) return $cache[$table];
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES
                               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
        $stmt->execute([$table]);
        $cache[$table] = ((int)$stmt->fetchColumn() > 0);
    } catch (PDOException $e) { $cache[$table] = false; }
    return $cache[$table];
}

// =====================================================
// ===== CALENDRIER SCOLAIRE : Octobre → Juin =====
// =====================================================
/**
 * Retourne la liste des mois d'écolage attendus, depuis OCTOBRE de
 * l'année scolaire jusqu'au mois cible (inclus).
 */
function getMoisEcolageAttendus(int $mois_cible, int $annee_cible): array {
    $annee_debut = ($mois_cible >= 10) ? $annee_cible : $annee_cible - 1;

    // Séquence : Oct, Nov, Déc, Jan, Fév, Mars, Avr, Mai, Juin
    $sequence = [10, 11, 12, 1, 2, 3, 4, 5, 6];

    $mois_fr = [
        1 => 'Janvier', 2 => 'Février', 3 => 'Mars', 4 => 'Avril',
        5 => 'Mai', 6 => 'Juin', 7 => 'Juillet', 8 => 'Août',
        9 => 'Septembre', 10 => 'Octobre', 11 => 'Novembre', 12 => 'Décembre'
    ];

    $attendus = [];

    foreach ($sequence as $m) {
        $annee_mois = ($m >= 10) ? $annee_debut : $annee_debut + 1;

        $attendus[] = ['mois' => $m, 'annee' => $annee_mois, 'label' => $mois_fr[$m]];

        if ($m == $mois_cible && $annee_mois == $annee_cible) {
            break;
        }
    }

    return $attendus;
}

/**
 * Vérifie si le parent est à jour des paiements MENSUELS d'écolage
 * pour un élève, jusqu'à un mois cible donné (mois du bulletin).
 */
function verifierEcolageMensuelAJour(
    PDO $pdo,
    int $id_eleve,
    int $mois_cible,
    int $annee_cible,
    ?int $id_annee_scolaire = null
): array {
    $res = [
        'ok' => true,
        'mois_attendus' => [],
        'mois_payes' => [],
        'mois_manquants' => [],
        'message' => '',
    ];

    $attendus = getMoisEcolageAttendus($mois_cible, $annee_cible);
    $res['mois_attendus'] = $attendus;

    if (empty($attendus)) {
        return $res;
    }

    // Identifier les types de frais correspondant à l'ÉCOLAGE MENSUEL
    try {
        $sql_types = "
            SELECT id_type_frais, libelle
            FROM types_frais
            WHERE (
                LOWER(libelle) LIKE '%écolage%'
                OR LOWER(libelle) LIKE '%ecolage%'
                OR LOWER(libelle) LIKE '%scolarité%'
                OR LOWER(libelle) LIKE '%scolarite%'
                OR LOWER(libelle) LIKE '%mensuel%'
            )
        ";
        $params_types = [];
        if ($id_annee_scolaire) {
            $sql_types .= " AND (id_annee = ? OR id_annee IS NULL)";
            $params_types[] = $id_annee_scolaire;
        }
        $stmt = $pdo->prepare($sql_types);
        $stmt->execute($params_types);
        $types_ecolage = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $ids_types_ecolage = array_map(fn($t) => (int)$t['id_type_frais'], $types_ecolage);

        if (empty($ids_types_ecolage)) {
            return $res;
        }

    } catch (PDOException $e) {
        error_log("[PARENT_BULLETINS] types_frais : " . $e->getMessage());
        return $res;
    }

    // Récupérer les mois payés (statut = valide) pour ces types
    try {
        $placeholders = implode(',', array_fill(0, count($ids_types_ecolage), '?'));
        $sql_pay = "
            SELECT DISTINCT mois
            FROM paiements
            WHERE id_eleve = ?
              AND id_type_frais IN ($placeholders)
              AND statut = 'valide'
              AND mois IS NOT NULL
              AND mois != ''
        ";
        $params_pay = array_merge([$id_eleve], $ids_types_ecolage);
        $stmt = $pdo->prepare($sql_pay);
        $stmt->execute($params_pay);
        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $mois_payes_normalises = [];
        foreach ($rows as $m) {
            $mois_payes_normalises[] = strtolower(trim($m));
        }
        $res['mois_payes'] = $mois_payes_normalises;

    } catch (PDOException $e) {
        error_log("[PARENT_BULLETINS] paiements : " . $e->getMessage());
        return $res;
    }

    // Comparaison
    $manquants = [];
    foreach ($attendus as $a) {
        $label_norm = strtolower(trim($a['label']));
        if (!in_array($label_norm, $mois_payes_normalises, true)) {
            $manquants[] = $a;
        }
    }

    $res['mois_manquants'] = $manquants;

    if (!empty($manquants)) {
        $res['ok'] = false;
        $labels = array_map(fn($m) => $m['label'], $manquants);
        $res['message'] = "Mois d'écolage non réglés : " . implode(', ', $labels);
    }

    return $res;
}

// =====================================================
// ===== FONCTION : extraire mois/année depuis une période =====
// =====================================================
/**
 * Détermine le mois et l'année de référence d'un bulletin.
 * Priorité : periodes.date_fin → periodes.date_debut → libelle → date_generation.
 */
function determinerMoisAnneeBulletin(array $bulletin): array {
    $mois_fr_map = [
        'janvier' => 1, 'février' => 2, 'fevrier' => 2, 'mars' => 3, 'avril' => 4,
        'mai' => 5, 'juin' => 6, 'juillet' => 7, 'août' => 8, 'aout' => 8,
        'septembre' => 9, 'octobre' => 10, 'novembre' => 11, 'décembre' => 12, 'decembre' => 12,
    ];

    // 1) Priorité : date_fin de la période
    if (!empty($bulletin['periode_date_fin'])) {
        $ts = strtotime($bulletin['periode_date_fin']);
        if ($ts) {
            return ['mois' => (int)date('n', $ts), 'annee' => (int)date('Y', $ts)];
        }
    }

    // 2) Fallback : date_debut de la période
    if (!empty($bulletin['periode_date_debut'])) {
        $ts = strtotime($bulletin['periode_date_debut']);
        if ($ts) {
            return ['mois' => (int)date('n', $ts), 'annee' => (int)date('Y', $ts)];
        }
    }

    // 3) Fallback : parser le libellé
    if (!empty($bulletin['periode_libelle'])) {
        $lib = mb_strtolower(trim($bulletin['periode_libelle']), 'UTF-8');

        foreach ($mois_fr_map as $nom => $num) {
            if (strpos($lib, $nom) !== false) {
                $annee = null;
                if (preg_match('/(\d{4})/', $bulletin['periode_libelle'], $m)) {
                    $annee = (int)$m[1];
                } elseif (!empty($bulletin['date_generation'])) {
                    $annee = (int)date('Y', strtotime($bulletin['date_generation']));
                }
                return ['mois' => $num, 'annee' => $annee];
            }
        }

        if (strpos($lib, 'trimestre') !== false || strpos($lib, 'trim') !== false) {
            $trim_mois = null;
            if (preg_match('/1(er)?\s*trim/', $lib)) $trim_mois = 12;
            elseif (preg_match('/2(e|ème|eme)?\s*trim/', $lib)) $trim_mois = 3;
            elseif (preg_match('/3(e|ème|eme)?\s*trim/', $lib)) $trim_mois = 6;

            if ($trim_mois !== null) {
                $annee = null;
                if (preg_match('/(\d{4})/', $bulletin['periode_libelle'], $m)) {
                    $annee = (int)$m[1];
                } elseif (!empty($bulletin['date_generation'])) {
                    $annee = (int)date('Y', strtotime($bulletin['date_generation']));
                }
                return ['mois' => $trim_mois, 'annee' => $annee];
            }
        }
    }

    // 4) Fallback final : date de génération
    if (!empty($bulletin['date_generation'])) {
        $ts = strtotime($bulletin['date_generation']);
        return ['mois' => (int)date('n', $ts), 'annee' => (int)date('Y', $ts)];
    }

    return ['mois' => null, 'annee' => null];
}

// =====================================================
// ===== ACTIONS AJAX : confirmation lecture / renvoi =====
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json');
    $id_bulletin = (int) ($_POST['id_bulletin'] ?? 0);

    $stmt = $pdo->prepare("SELECT id_lecture, confirme FROM bulletin_lecture WHERE id_bulletin = ? AND id_parent = ?");
    $stmt->execute([$id_bulletin, $user_id]);
    $lecture = $stmt->fetch();

    if (!$lecture) {
        echo json_encode(['ok' => false, 'erreur' => "Bulletin introuvable ou non autorisé."]);
        exit;
    }

    if ($_POST['action'] === 'confirmer_lecture') {
        if (!$lecture['confirme']) {
            $stmt = $pdo->prepare("
                UPDATE bulletin_lecture SET confirme = 1, date_confirmation = NOW()
                WHERE id_lecture = ?
            ");
            $stmt->execute([$lecture['id_lecture']]);

            $stmt2 = $pdo->prepare("SELECT id_eleve FROM bulletins WHERE id_bulletin = ?");
            $stmt2->execute([$id_bulletin]);
            $id_eleve = $stmt2->fetchColumn();

            if ($id_eleve) {
                $stmt3 = $pdo->prepare("
                    INSERT IGNORE INTO notifications_parent_lecture (id_bulletin, id_parent, id_eleve, date_lecture)
                    VALUES (?, ?, ?, NOW())
                ");
                $stmt3->execute([$id_bulletin, $user_id, $id_eleve]);
            }
        }
        echo json_encode(['ok' => true]);
        exit;
    }

    if ($_POST['action'] === 'confirmer_renvoi') {
        if (!$lecture['confirme']) {
            echo json_encode(['ok' => false, 'erreur' => "Veuillez d'abord confirmer la lecture du bulletin."]);
            exit;
        }
        $stmt = $pdo->prepare("
            UPDATE bulletin_lecture SET renvoi_effectue = 1, date_renvoi = NOW()
            WHERE id_lecture = ?
        ");
        $stmt->execute([$lecture['id_lecture']]);
        echo json_encode(['ok' => true]);
        exit;
    }

    echo json_encode(['ok' => false, 'erreur' => "Action inconnue."]);
    exit;
}

// =====================================================
// ===== ENFANTS DU PARENT =====
// =====================================================
$stmt = $pdo->query("SELECT id_annee FROM annees_scolaires WHERE active = 1 LIMIT 1");
$annee_active_data = $stmt->fetch();
$annee_active_id = $annee_active_data ? (int)$annee_active_data['id_annee'] : null;

$enfants = [];
if ($annee_active_id) {
    $stmt = $pdo->prepare("
        SELECT e.*, COALESCE(i.id_classe, e.id_classe) AS id_classe, c.libelle AS classe
        FROM eleves e
        JOIN eleves_parents ep ON e.id_eleve = ep.id_eleve
        LEFT JOIN inscriptions i ON e.id_eleve = i.id_eleve AND i.id_annee = ?
        LEFT JOIN classes c ON c.id_classe = COALESCE(i.id_classe, e.id_classe)
        WHERE ep.id_parent = ? AND e.statut = 'ACTIF'
        ORDER BY e.nom, e.prenom
    ");
    $stmt->execute([$annee_active_id, $user_id]);
    $enfants = $stmt->fetchAll();
}
if (empty($enfants)) {
    $stmt = $pdo->prepare("
        SELECT e.*, COALESCE(i.id_classe, e.id_classe) AS id_classe, c.libelle AS classe
        FROM eleves e
        JOIN eleves_parents ep ON e.id_eleve = ep.id_eleve
        LEFT JOIN inscriptions i ON e.id_eleve = i.id_eleve
        LEFT JOIN classes c ON c.id_classe = COALESCE(i.id_classe, e.id_classe)
        WHERE ep.id_parent = ? AND e.statut = 'ACTIF'
        ORDER BY e.nom, e.prenom
    ");
    $stmt->execute([$user_id]);
    $enfants = $stmt->fetchAll();
}

// =====================================================
// ===== BULLETINS DE CHAQUE ENFANT (filtrés) =====
// Visible si : statut_workflow IN ('VALIDE', 'ENVOYE')
//              ET mois d'écolage jusqu'à la période du bulletin payés
// =====================================================
$bulletinsParEnfant       = [];
$bulletinsMasquesEnfant   = [];
$cycleParEnfant           = [];
$paiementStatutParEnfant  = [];

foreach ($enfants as $enfant) {
    $id_eleve = (int)$enfant['id_eleve'];

    try {
        $cycleParEnfant[$id_eleve] = detecterCycleClasse($pdo, (int) $enfant['id_classe']);
    } catch (Exception $e) {
        $cycleParEnfant[$id_eleve] = null;
    }

    $sql_visible = "
        SELECT b.id_bulletin, b.type_bulletin, b.id_periode, b.moyenne_generale, b.rang,
               b.date_generation, b.statut_workflow, b.chemin_pdf,
               p.libelle         AS periode_libelle,
               p.type            AS periode_type,
               p.date_debut      AS periode_date_debut,
               p.date_fin        AS periode_date_fin,
               bl.confirme, bl.date_confirmation, bl.renvoi_requis, bl.renvoi_effectue, bl.date_renvoi
        FROM bulletins b
        JOIN bulletin_lecture bl ON bl.id_bulletin = b.id_bulletin AND bl.id_parent = ?
        LEFT JOIN periodes p ON p.id_periode = b.id_periode
        WHERE b.id_eleve = ?
          AND b.statut_workflow IN ('VALIDE', 'ENVOYE')
          AND (b.archive = 0 OR b.archive IS NULL)
        ORDER BY b.date_generation DESC
    ";
    $stmt = $pdo->prepare($sql_visible);
    $stmt->execute([$user_id, $id_eleve]);
    $lignes = $stmt->fetchAll();

    $bulletins_visibles = [];
    $paiements_par_bulletin = [];

    foreach ($lignes as $l) {
        $l['format'] = $l['id_periode'] === null ? 'competences' : 'notes';

        $ref = determinerMoisAnneeBulletin($l);
        $mois_ref  = $ref['mois'];
        $annee_ref = $ref['annee'];

        $paiement_info = [
            'ok' => true,
            'message' => '',
            'mois_manquants' => [],
            'mois_attendus' => [],
            'mois_payes' => [],
        ];
        if ($mois_ref !== null && $annee_ref !== null) {
            $paiement_info = verifierEcolageMensuelAJour(
                $pdo, $id_eleve, (int)$mois_ref, (int)$annee_ref, $annee_active_id
            );
        }

        $paiements_par_bulletin[$l['id_bulletin']] = $paiement_info;

        if ($paiement_info['ok']) {
            $bulletins_visibles[] = $l;
        }
    }

    $bulletinsParEnfant[$id_eleve]      = $bulletins_visibles;
    $paiementStatutParEnfant[$id_eleve] = $paiements_par_bulletin;

    try {
        $stmt = $pdo->prepare("
            SELECT COUNT(*) FROM bulletins
            WHERE id_eleve = ?
              AND statut_workflow IN ('GENERE', 'EN_ATTENTE_VALIDATION')
              AND (archive = 0 OR archive IS NULL)
        ");
        $stmt->execute([$id_eleve]);
        $bulletinsMasquesEnfant[$id_eleve] = (int)$stmt->fetchColumn();
    } catch (PDOException $e) {
        $bulletinsMasquesEnfant[$id_eleve] = 0;
    }
}

// =====================================================
// ===== MESSAGES NON LUS =====
// =====================================================
$stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE id_destinataire = ? AND lu = 0 AND type_destinataire = 'parent_tuteur'");
$stmt->execute([$user_id]);
$non_lus = $stmt->fetch()['total'] ?? 0;

// Récapitulatif paiement global par enfant
$paiementGlobalParEnfant = [];
foreach ($enfants as $enfant) {
    $id_eleve = (int)$enfant['id_eleve'];
    $bulletins = $paiementStatutParEnfant[$id_eleve] ?? [];
    if (empty($bulletins)) {
        $paiementGlobalParEnfant[$id_eleve] = ['ok' => true, 'message' => ''];
        continue;
    }
    $ok = true;
    $messages = [];
    foreach ($bulletins as $info) {
        if (!$info['ok']) {
            $ok = false;
            if (!empty($info['mois_manquants'])) {
                $labels = array_map(fn($m) => $m['label'], $info['mois_manquants']);
                $messages = array_merge($messages, $labels);
            }
        }
    }
    $paiementGlobalParEnfant[$id_eleve] = [
        'ok' => $ok,
        'message' => $ok ? '' : ("Mois non réglés : " . implode(', ', array_unique($messages))),
    ];
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Bulletins de mes enfants - Centre Scolaire Henri Asnath</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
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
                <p class="text-uppercase fw-bold mb-2 px-2 mt-2"
                   style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                    Menu principal
                </p>
                <a href="parent_dashboard.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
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
                   style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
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
                    <?php if($non_lus > 0): ?>
                        <span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;">
                            <?= (int)$non_lus ?>
                        </span>
                    <?php endif; ?>
                </a>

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
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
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
               style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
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
                <?php if($non_lus > 0): ?>
                    <span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;">
                        <?= (int)$non_lus ?>
                    </span>
                <?php endif; ?>
            </a>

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

    <!-- ===== CONTENU PRINCIPAL ===== -->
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
                            <i class="fas fa-file-alt me-2" style="color: #D4AF37;"></i>
                            Bulletins de mes enfants
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-calendar-alt me-1" style="color: #D4AF37;"></i>
                            <?php
                            $jours_fr = ['Sunday'=>'Dimanche','Monday'=>'Lundi','Tuesday'=>'Mardi','Wednesday'=>'Mercredi','Thursday'=>'Jeudi','Friday'=>'Vendredi','Saturday'=>'Samedi'];
                            $mois_fr  = ['January'=>'Janvier','February'=>'Février','March'=>'Mars','April'=>'Avril','May'=>'Mai','June'=>'Juin','July'=>'Juillet','August'=>'Août','September'=>'Septembre','October'=>'Octobre','November'=>'Novembre','December'=>'Décembre'];
                            echo $jours_fr[date('l')] . ' ' . date('d') . ' ' . $mois_fr[date('F')] . ' ' . date('Y');
                            ?>
                        </p>
                    </div>
                </div>

                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <a href="parent_dashboard.php"
                       class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: 1px solid rgba(10, 37, 64, 0.15); padding: 8px 18px;">
                        <i class="fas fa-arrow-left me-1"></i> Tableau de bord
                    </a>
                    <a href="logout.php"
                       class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(220, 38, 38, 0.08); color: #DC2626; border: 1px solid rgba(220, 38, 38, 0.15); padding: 8px 18px;">
                        <i class="fas fa-sign-out-alt me-1"></i> Déconnexion
                    </a>
                </div>
            </div>

            <!-- ===== INFO GÉNÉRALE ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4"
                 style="background: #EBF4FF; border-left: 4px solid #4A6CF7 !important;">
                <div class="card-body p-4">
                    <div class="small" style="color: #1e293b; line-height: 1.7;">
                        <i class="fas fa-info-circle me-2" style="color: #4A6CF7;"></i>
                        <strong>Conditions d'accès aux bulletins :</strong><br>
                        <span class="ms-4 d-block mt-1">
                            <i class="fas fa-check-circle me-1" style="color: #10B981;"></i>
                            Le bulletin doit avoir été <strong>validé par la Direction (DG/DGA)</strong>.<br>
                            <i class="fas fa-check-circle me-1" style="color: #10B981;"></i>
                            Vous devez être <strong>à jour des mensualités d'écolage</strong> (Octobre → Juin)
                            jusqu'au mois de fin de la période du bulletin.<br>
                            <i class="fas fa-info-circle me-1" style="color: #4A6CF7;"></i>
                            Une fois affichés, les bulletins restent disponibles à tout moment.
                        </span>
                    </div>
                </div>
            </div>

            <?php if (empty($enfants)): ?>
                <div class="card border-0 rounded-4 shadow-sm mb-4">
                    <div class="card-body p-5 text-center">
                        <i class="fas fa-file-alt" style="font-size: 3rem; color: #CBD5E1;"></i>
                        <h6 class="mt-3 fw-bold" style="color: #0A2540;">Aucun enfant scolarisé</h6>
                        <p class="text-secondary small mb-0">Aucun enfant n'est rattaché à votre compte.</p>
                    </div>
                </div>
            <?php endif; ?>

            <?php foreach ($enfants as $enfant):
                $id_eleve = (int)$enfant['id_eleve'];
                $bulletins = $bulletinsParEnfant[$id_eleve] ?? [];
                $cycleEnfant = $cycleParEnfant[$id_eleve] ?? null;
                $masques = $bulletinsMasquesEnfant[$id_eleve] ?? 0;
                $paiementGlobal = $paiementGlobalParEnfant[$id_eleve] ?? ['ok' => true, 'message' => ''];
                $parentAJour = (bool)$paiementGlobal['ok'];
            ?>
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">

                    <!-- En-tête enfant -->
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-3 pb-3 border-bottom" style="border-color: #E2E8F0 !important;">
                        <div class="d-flex align-items-center gap-3">
                            <div class="d-flex align-items-center justify-content-center rounded-circle flex-shrink-0 fw-bold"
                                 style="width: 48px; height: 48px; background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 1.1rem; border: 1px solid rgba(212, 175, 55, 0.3);">
                                <?= strtoupper(substr($enfant['prenom'], 0, 1) . substr($enfant['nom'], 0, 1)) ?>
                            </div>
                            <div>
                                <h6 class="fw-bold mb-1" style="color: #0A2540; font-family: 'Playfair Display', serif;">
                                    <?= htmlspecialchars($enfant['prenom'] . ' ' . $enfant['nom']) ?>
                                </h6>
                                <div class="text-secondary small">
                                    <i class="fas fa-school me-1" style="color: #D4AF37;"></i>
                                    <?= htmlspecialchars($enfant['classe'] ?? 'Classe non définie') ?>
                                </div>
                            </div>
                        </div>
                        <div class="d-flex align-items-center gap-2 flex-wrap">
                            <?php if ($parentAJour): ?>
                                <span class="badge rounded-pill fw-semibold"
                                      style="background: #DCFCE7; color: #166534; font-size: 0.72rem; padding: 6px 14px;">
                                    <i class="fas fa-check-circle me-1"></i> Écolage à jour
                                </span>
                            <?php else: ?>
                                <span class="badge rounded-pill fw-semibold"
                                      style="background: #FEE2E2; color: #991B1B; font-size: 0.72rem; padding: 6px 14px;">
                                    <i class="fas fa-exclamation-triangle me-1"></i> Écolage en retard
                                </span>
                            <?php endif; ?>
                            <span class="badge rounded-pill fw-semibold"
                                  style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.75rem; padding: 6px 14px;">
                                <?= count($bulletins) ?> bulletin(s) disponible(s)
                            </span>
                        </div>
                    </div>

                    <!-- Alerte si impayés -->
                    <?php if (!$parentAJour): ?>
                        <div class="alert border-0 rounded-3 d-flex align-items-start mb-3"
                             style="background: #FEF2F2; color: #991B1B; border-left: 4px solid #DC2626 !important;">
                            <i class="fas fa-exclamation-circle me-2 mt-1" style="font-size: 1.2rem;"></i>
                            <div class="small flex-grow-1">
                                <strong>Bulletins temporairement indisponibles.</strong><br>
                                <?= htmlspecialchars($paiementGlobal['message']) ?><br>
                                <span class="d-block mt-1">
                                    Veuillez régulariser les mensualités d'écolage auprès du service comptable
                                    pour accéder aux bulletins de <strong><?= htmlspecialchars($enfant['prenom']) ?></strong>.
                                </span>
                            </div>
                        </div>
                    <?php endif; ?>

                    <!-- Bulletins en attente de validation -->
                    <?php if ($masques > 0): ?>
                        <div class="alert border-0 rounded-3 d-flex align-items-center mb-3"
                             style="background: #FEF9C3; color: #854D0E; border-left: 4px solid #EAB308 !important;">
                            <i class="fas fa-hourglass-half me-2"></i>
                            <div class="small flex-grow-1">
                                <strong><?= $masques ?> bulletin(s)</strong> en attente de validation par la Direction.
                                Vous serez notifié dès leur publication.
                            </div>
                        </div>
                    <?php endif; ?>

                    <?php if (empty($bulletins)): ?>
                        <div class="text-center py-3 text-secondary">
                            <i class="fas fa-file-alt" style="font-size: 1.8rem; color: #CBD5E1;"></i>
                            <p class="mt-2 mb-0 small fw-semibold">Aucun bulletin disponible pour le moment</p>
                        </div>
                    <?php endif; ?>

                    <?php foreach ($bulletins as $b):
                        if ($cycleEnfant === 'PRIMAIRE') {
                            $urlPdf = 'parent_bulletin_primaire_pdf.php?id_eleve=' . (int)$enfant['id_eleve'];
                            if ($b['id_periode'] !== null) {
                                $urlPdf .= '&id_periode=' . (int)$b['id_periode'];
                            }
                        } else {
                            $urlPdf = 'parent_bulletin_pdf.php?id_bulletin=' . (int)$b['id_bulletin'];
                        }

                        if ($b['format'] === 'competences') {
                            $titreBulletin = 'Bulletin de compétences';
                            $sousTitreBulletin = $b['periode_libelle'] ?? 'Période non définie';
                        } else {
                            $titreBulletin = 'Bulletin de notes';
                            $sousTitreBulletin = $b['periode_libelle'] ?? 'Période non définie';
                        }
                    ?>
                    <div class="rounded-4 p-3 mb-2" data-id-bulletin="<?= (int)$b['id_bulletin'] ?>"
                         style="background: #F8FAFC; border: 1px solid #E2E8F0;">

                        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
                            <div class="flex-grow-1 min-w-0">
                                <div class="fw-bold" style="color: #0A2540; font-size: 0.95rem;">
                                    <i class="fas fa-file-pdf me-1" style="color: #D4AF37;"></i>
                                    <?= htmlspecialchars($titreBulletin) ?>
                                </div>
                                <div class="small text-secondary">
                                    <i class="far fa-calendar-alt me-1"></i>
                                    <?= htmlspecialchars($sousTitreBulletin) ?>
                                    <?php if (!empty($b['date_generation'])): ?>
                                        <span class="mx-1">·</span>
                                        Généré le <?= date('d/m/Y', strtotime($b['date_generation'])) ?>
                                    <?php endif; ?>
                                    <?php if ($b['moyenne_generale'] !== null): ?>
                                        <span class="mx-1">·</span>
                                        <strong style="color: #0A2540;">Moyenne : <?= number_format((float)$b['moyenne_generale'], 2) ?>/20</strong>
                                    <?php endif; ?>
                                    <?php if (!empty($b['rang'])): ?>
                                        <span class="mx-1">·</span>
                                        <strong style="color: #0A2540;">Rang : <?= (int)$b['rang'] ?></strong>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <div class="d-flex align-items-center gap-2 flex-wrap">
                                <a href="<?= htmlspecialchars($urlPdf) ?>" target="_blank" rel="noopener"
                                   class="btn btn-sm rounded-pill fw-semibold"
                                   style="background: white; color: #0A2540; border: 1px solid #E2E8F0; padding: 6px 14px;">
                                    <i class="fas fa-file-pdf me-1" style="color: #DC2626;"></i> Voir le PDF
                                </a>
                                <a href="<?= htmlspecialchars($urlPdf) ?>?print=1" target="_blank" rel="noopener"
                                   class="btn btn-sm rounded-pill fw-semibold"
                                   style="background: white; color: #0A2540; border: 1px solid #E2E8F0; padding: 6px 14px;">
                                    <i class="fas fa-print me-1" style="color: #0A2540;"></i> Imprimer
                                </a>
                            </div>
                        </div>

                        <div class="d-flex align-items-center gap-2 flex-wrap mt-2 pt-2 border-top" style="border-color: #E2E8F0 !important;">
                            <?php if ($b['confirme']): ?>
                                <span class="badge rounded-pill fw-semibold"
                                      style="background: #DCFCE7; color: #166534; font-size: 0.7rem; padding: 6px 12px;">
                                    <i class="fas fa-check-circle me-1"></i>
                                    Lecture attestée le <?= date('d/m/Y', strtotime($b['date_confirmation'])) ?>
                                </span>
                                <small class="text-secondary" style="font-size: 0.75rem;">
                                    Vous pouvez consulter et imprimer ce bulletin à tout moment.
                                </small>
                            <?php else: ?>
                                <button class="btn btn-sm rounded-pill fw-semibold btn-confirmer-lecture"
                                        style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 6px 14px;">
                                    <i class="fas fa-check me-1"></i> J'ai lu et j'atteste
                                </button>
                                <small class="text-secondary" style="font-size: 0.75rem;">
                                    Attester ne bloque pas l'accès : vous pourrez toujours revoir et imprimer ce bulletin.
                                </small>
                            <?php endif; ?>

                            <?php if ($b['renvoi_requis']): ?>
                                <?php if ($b['renvoi_effectue']): ?>
                                    <span class="badge rounded-pill fw-semibold ms-auto"
                                          style="background: #DCFCE7; color: #166534; font-size: 0.7rem; padding: 6px 12px;">
                                        <i class="fas fa-check-circle me-1"></i> Renvoyé le <?= date('d/m/Y', strtotime($b['date_renvoi'])) ?>
                                    </span>
                                <?php elseif ($b['confirme']): ?>
                                    <button class="btn btn-sm rounded-pill fw-semibold btn-confirmer-renvoi ms-auto"
                                            style="background: #0A2540; color: white; border: none; padding: 6px 14px;">
                                        <i class="fas fa-paper-plane me-1"></i> J'ai renvoyé le document
                                    </button>
                                <?php else: ?>
                                    <span class="badge rounded-pill fw-semibold ms-auto"
                                          style="background: #FEE2E2; color: #991B1B; font-size: 0.7rem; padding: 6px 12px;">
                                        <i class="fas fa-exclamation-circle me-1"></i> À renvoyer après lecture
                                    </span>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>

                </div>
            </div>
            <?php endforeach; ?>

            <!-- ===== FOOTER ===== -->
            <div class="text-center text-secondary py-4 mt-4 border-top">
                <small>&copy; <?= date('Y') ?> Centre Scolaire Henri Asnath — Tous droits réservés</small>
            </div>

        </div>
    </main>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
function poster(action, idBulletin, bouton) {
    bouton.disabled = true;

    fetch(window.location.pathname, {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: 'action=' + encodeURIComponent(action) + '&id_bulletin=' + encodeURIComponent(idBulletin)
    })
    .then(r => r.json())
    .then(data => {
        if (data.ok) {
            location.reload();
        } else {
            alert(data.erreur || "Une erreur est survenue.");
            bouton.disabled = false;
        }
    })
    .catch(() => {
        alert("Erreur de connexion.");
        bouton.disabled = false;
    });
}

document.querySelectorAll('.btn-confirmer-lecture').forEach(function (btn) {
    btn.addEventListener('click', function () {
        const idBulletin = this.closest('[data-id-bulletin]').dataset.idBulletin;
        if (!confirm("Confirmez-vous avoir lu et pris connaissance de ce bulletin ?\n\nVous pourrez toujours le consulter et l'imprimer par la suite.")) {
            return;
        }
        poster('confirmer_lecture', idBulletin, this);
    });
});

document.querySelectorAll('.btn-confirmer-renvoi').forEach(function (btn) {
    btn.addEventListener('click', function () {
        const idBulletin = this.closest('[data-id-bulletin]').dataset.idBulletin;
        poster('confirmer_renvoi', idBulletin, this);
    });
});
</script>

</body>
</html>