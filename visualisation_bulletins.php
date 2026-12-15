<?php
/**
 * visualisation_bulletins.php
 *
 * Visualisation des bulletins (Collège / Lycée / Primaire / Crèche / Préscolaire).
 * - Primaire : redirige vers bulletin_primaire_pdf.php
 * - Crèche / Préscolaire : redirige vers bulletin_maternelle_pdf.php
 * - Collège / Lycée : utilise BulletinPDF (fpdf_bulletin.php)
 */

session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';
require_once 'bulletins_fonctions.php';
require_once 'fpdf_bulletin.php';

/* ============================================================
 * OUTILS
 * ============================================================ */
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

/* ============================================================
 * AUTORISATIONS
 * ============================================================ */
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';
$user_id = (int)$_SESSION['user_id'];
$est_directeur_etudes = false;
$user = [];

$nom_role_trouve = null;
if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role
        FROM utilisateurs u
        JOIN roles r ON u.id_role = r.id_role
        WHERE u.id_utilisateur = ?
    ");
    $stmt->execute([$user_id]);
    $nom_role_trouve = $stmt->fetchColumn();
} elseif ($type_utilisateur === 'personnel') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role
        FROM personnel_administratif p
        JOIN roles r ON p.id_role = r.id_role
        WHERE p.id_personnel = ? AND p.actif = 1
    ");
    $stmt->execute([$user_id]);
    $nom_role_trouve = $stmt->fetchColumn();
}

$roles_autorises = ['DIRECTEUR_ETUDES', 'PROMOTEUR', 'DG', 'DGA'];
$acces_autorise = in_array($nom_role_trouve, $roles_autorises, true);

if ($nom_role_trouve === 'DIRECTEUR_ETUDES') {
    $est_directeur_etudes = true;
    $role_nom = 'DIRECTEUR_ETUDES';
}

if (!$acces_autorise) {
    header('Location: acces_refuse.php');
    exit;
}

// Récupérer les infos de l'utilisateur (pour la sidebar)
if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ?");
} else {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ?");
}
$stmt->execute([$user_id]);
$user = $stmt->fetch() ?: [];

$user_prenom = $_SESSION['prenom'] ?? ($user['prenom'] ?? '');
$user_nom    = $_SESSION['nom']    ?? ($user['nom']    ?? '');
$badge_role  = $est_directeur_etudes ? 'Directeur des études' : str_replace('_', ' ', $role_nom);

/* ============================================================
 * PARAMÈTRES
 * ============================================================ */
$id_classe = (int)($_GET['id_classe'] ?? 0);
$type_periode = $_GET['type_periode'] ?? '';
$periode_specifique = $_GET['periode_specifique'] ?? '';
$matieres_selectionnees = array_values(array_unique(array_filter(
    array_map('intval', explode(',', (string)($_GET['matieres'] ?? ''))),
    static fn (int $id): bool => $id > 0
)));
$preview_eleve = (int)($_GET['preview_eleve'] ?? 0);

if ($id_classe <= 0 || $type_periode === '') {
    header('Location: generation_bulletins.php');
    exit;
}

/* ============================================================
 * DÉTECTION DU CYCLE
 * ============================================================ */
try {
    $cycle = detecterCycleClasse($pdo, $id_classe);
    $format = FORMAT_PAR_CYCLE[$cycle] ?? 'notes';
} catch (Throwable $e) {
    $cycle = null;
    $format = 'notes';
}

/* ============================================================
 * MISE À JOUR CONDUITE (AJAX)
 * ============================================================ */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'maj_conduite') {
    header('Content-Type: application/json; charset=UTF-8');
    $id_bulletin = (int)($_POST['id_bulletin'] ?? 0);
    $conduite = trim($_POST['conduite'] ?? '');

    try {
        enregistrerConduite($pdo, $id_bulletin, $conduite);
        echo json_encode(['ok' => true]);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'erreur' => $e->getMessage()]);
    }
    exit;
}

/* ============================================================
 * GÉNÉRATION DES DONNÉES
 * ============================================================ */
$erreur = '';
$donnees = null;

try {
    if ($format === 'competences') {
        $donnees = genererBulletinsCompetencesClasse($pdo, $id_classe);
    } else {
        $donnees = genererBulletinsClasse(
            $pdo,
            $id_classe,
            $type_periode,
            $periode_specifique,
            $matieres_selectionnees
        );
    }
} catch (Throwable $e) {
    $erreur = $e->getMessage();
}

/* ============================================================
 * CONDUITES EXISTANTES (collège / lycée)
 * ============================================================ */
if ($donnees && $format === 'notes') {
    $ids = [];
    foreach ($donnees['resultats'] as $r) {
        if (!empty($r['id_bulletin'])) $ids[] = (int)$r['id_bulletin'];
    }

    if ($ids) {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("
            SELECT id_bulletin, conduite
            FROM bulletins
            WHERE id_bulletin IN ($placeholders)
        ");
        $stmt->execute($ids);
        $conduites = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

        foreach ($donnees['resultats'] as $id_eleve => &$resultat) {
            $idBulletin = $resultat['id_bulletin'] ?? null;
            $resultat['conduite'] = $idBulletin !== null
                ? ($conduites[$idBulletin] ?? '')
                : '';
        }
        unset($resultat);
    }
}

/* ============================================================
 * INFOS CLASSE
 * ============================================================ */
$stmt = $pdo->prepare("
    SELECT
        c.libelle AS classe_libelle,
        c.serie AS classe_serie,
        n.libelle AS niveau_libelle
    FROM classes c
    JOIN niveaux n ON c.id_niveau = n.id_niveau
    WHERE c.id_classe = ?
");
$stmt->execute([$id_classe]);
$classeInfo = $stmt->fetch(PDO::FETCH_ASSOC);

$serieClasse = trim((string)($classeInfo['classe_serie'] ?? ''));

$classeLabel =
    ($classeInfo['classe_libelle'] ?? '') .
    ' (' .
    ($classeInfo['niveau_libelle'] ?? '') .
    ')';

/* ============================================================
 * CONSTANTES V/J/R
 * ============================================================ */
const NIVEAU_LABELS = [
    'V' => 'Très bon',
    'J' => 'Bon',
    'R' => 'En progrès'
];

const NIVEAU_COULEURS = [
    'V' => '#22C55E',
    'J' => '#EAB308',
    'R' => '#EF4444'
];

/* ============================================================
 * INFORMATIONS ÉCOLE
 * ============================================================ */
$ecole = [
    'nom1' => 'CENTRE SCOLAIRE',
    'nom2' => 'HENRI ASNATH',
    'direction' => 'Direction des études',
    'filieres' => 'Crèche - Garderie - Préscolaire - Primaire - Collège - Lycée',
    'adresse' => "Avenue de l'ORSTOM n°07, Château d'eau",
    'tel' => 'Tel : 06 884 14 30'
];

/* ============================================================
 * ROUTAGE PDF
 * ============================================================ */
if (isset($_GET['action']) && $_GET['action'] === 'pdf') {
    $id_eleve_unique = (int)($_GET['id_eleve'] ?? 0);

    if ($cycle === 'PRIMAIRE') {
        if ($id_eleve_unique <= 0) exit('Élève non spécifié pour le bulletin primaire.');
        header('Location: bulletin_primaire_pdf.php?' . http_build_query([
            'id_eleve' => $id_eleve_unique,
            'id_classe' => $id_classe
        ]));
        exit;
    }

    if ($format === 'competences') {
        if ($id_eleve_unique <= 0) exit('Élève non spécifié pour le bulletin crèche / préscolaire.');
        header('Location: bulletin_maternelle_pdf.php?' . http_build_query([
            'id_eleve' => $id_eleve_unique,
            'id_classe' => $id_classe
        ]));
        exit;
    }

    if (!$donnees) exit('Aucune donnée de bulletin disponible.');

    $anneeLabel = $donnees['annee']['libelle'] ?? '';
    $lieuDate = 'Fait à Brazzaville, le ' . date('d/m/Y');
    $signataire = 'Henriette BADIA';
    $pdf = new BulletinPDF(__DIR__ . '/logo_csha.jpeg');

    foreach ($donnees['resultats'] as $id_eleve => $resultat) {
        if ($id_eleve_unique > 0 && (int)$id_eleve !== $id_eleve_unique) continue;

        $notesEleve = [];
        foreach ($donnees['matieres'] as $mat) {
            $idm = $mat['id_matiere'];
            $noteMoyenne = $resultat['notes_matieres'][$idm] ?? null;
            $mention = function_exists('mentionPourMoyenne')
                ? mentionPourMoyenne($noteMoyenne)
                : '';

            $notesEleve[$idm] = [
                'moyenne' => $noteMoyenne,
                'rang' => $resultat['rangs_matieres'][$idm] ?? null,
                'mention' => $mention
            ];
        }

        $bulletinEleve = [
            'moyenne_generale' => $resultat['moyenne_generale'] ?? null,
            'rang' => $resultat['rang'] ?? null,
            'total_coef' => $resultat['total_coef'] ?? null,
            'total_brut' => $resultat['total_brut'] ?? null,
            'conduite' => $resultat['conduite'] ?? ''
        ];

        $pdf->ajouterBulletin(
            $ecole,
            $resultat['eleve'],
            $classeLabel,
            $anneeLabel,
            $donnees['type_periode'],
            $donnees['matieres'],
            $notesEleve,
            $bulletinEleve,
            $donnees['statistiques'],
            $lieuDate,
            $signataire
        );
    }

    $nomFichier = $id_eleve_unique > 0
        ? 'bulletin_' . $id_eleve_unique . '.pdf'
        : 'bulletins_classe_' . $id_classe . '_' . $type_periode . '_' . $periode_specifique . '.pdf';

    $pdf->Output('I', $nomFichier);
    exit;
}

/* ============================================================
 * COMPTEURS COMPÉTENCES (maternelle)
 * ============================================================ */
$compteursCompetences = ['pedagogiques' => 0, 'psychologiques' => 0];

if ($format === 'competences' && $donnees) {
    foreach ($donnees['competences'] ?? [] as $comp) {
        $typeComp = strtoupper((string)($comp['type_competence'] ?? ''));
        if (str_contains($typeComp, 'PSYCH')) {
            $compteursCompetences['psychologiques']++;
        } else {
            $compteursPedagogiques = ($compteursCompetences['pedagogiques'] ?? 0) + 1;
            $compteursCompetences['pedagogiques'] = $compteursPedagogiques;
        }
    }
}

// Messages non lus (pour la sidebar)
$stmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE id_destinataire = ? AND lu = 0");
$stmt->execute([$user_id]);
$non_lus = (int)$stmt->fetchColumn();
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Visualisation des bulletins - Centre Scolaire Henri Asnath</title>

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
                   style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Menu principal</p>
                <a href="admin_directeur_etudes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
                <a href="generation_bulletins.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-file-alt" style="width: 20px; text-align: center;"></i> Génération Bulletins</a>
                <a href="admin_messagerie.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-envelope" style="width: 20px; text-align: center;"></i>
                    <span class="flex-grow-1">Messagerie</span>
                    <?php if($non_lus > 0): ?>
                        <span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;"><?= $non_lus ?></span>
                    <?php endif; ?>
                </a>
                <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mt-4 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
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
            <a href="admin_directeur_etudes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
            <a href="generation_bulletins.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-file-alt" style="width: 20px; text-align: center;"></i> Génération Bulletins</a>
            <a href="admin_messagerie.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-envelope" style="width: 20px; text-align: center;"></i>
                <span class="flex-grow-1">Messagerie</span>
                <?php if($non_lus > 0): ?>
                    <span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;"><?= $non_lus ?></span>
                <?php endif; ?>
            </a>
            <?php endif; ?>
        </nav>

        <div class="p-3 border-top border-white border-opacity-10">
            <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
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
                            <i class="fas fa-file-alt me-2" style="color: #D4AF37;"></i>
                            Visualisation des bulletins
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-school me-1" style="color: #D4AF37;"></i>
                            <?= h($classeLabel) ?>
                            <?php if ($serieClasse !== ''): ?>
                                <span class="badge rounded-pill ms-2 fw-semibold"
                                      style="background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 0.7rem; padding: 4px 12px;">
                                    <i class="fas fa-tag me-1"></i> Série <?= h($serieClasse) ?>
                                </span>
                            <?php endif; ?>
                        </p>
                    </div>
                </div>

                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <a href="generation_bulletins.php"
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

            <!-- ===== BADGE D'ÉTAT ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
                        <div class="d-flex align-items-center gap-2 flex-wrap">
                            <?php if ($cycle === 'PRIMAIRE'): ?>
                                <span class="badge rounded-pill fw-semibold"
                                      style="background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 0.8rem; padding: 8px 16px;">
                                    <i class="fas fa-school me-1"></i> Bulletin primaire annuel
                                </span>
                                <span class="text-secondary small">Compositions mensuelles : Oct. à Mai + examen de passage</span>

                            <?php elseif ($format === 'competences'): ?>
                                <span class="badge rounded-pill fw-semibold"
                                      style="background: rgba(139, 92, 246, 0.15); color: #7C3AED; font-size: 0.8rem; padding: 8px 16px;">
                                    <i class="fas fa-child me-1"></i> Bulletin de compétences (V/J/R)
                                </span>
                                <span class="text-secondary small">Crèche / Préscolaire</span>

                            <?php else: ?>
                                <span class="badge rounded-pill fw-semibold"
                                      style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.8rem; padding: 8px 16px;">
                                    <i class="fas fa-graduation-cap me-1"></i>
                                    Bulletin <?= h(strtolower(function_exists('libellePeriode') ? libellePeriode($type_periode) : $type_periode)) ?>
                                </span>
                                <?php if ($periode_specifique): ?>
                                    <span class="text-secondary small">Période n°<?= h($periode_specifique) ?></span>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>

                        <div class="d-flex align-items-center gap-2 flex-wrap">
                            <?php if ($donnees && $cycle === 'PRIMAIRE'): ?>
                                <a href="bulletin_primaire_pdf.php?<?= http_build_query(['id_classe' => $id_classe]) ?>"
                                   class="btn btn-sm rounded-pill fw-semibold"
                                   style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 8px 18px;"
                                   target="_blank">
                                    <i class="fas fa-file-pdf me-1"></i> Voir tous les bulletins
                                </a>
                            <?php elseif ($donnees && $format === 'competences'): ?>
                                <span class="badge rounded-pill fw-semibold"
                                      style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.75rem; padding: 6px 14px;">
                                    <i class="fas fa-info-circle me-1"></i> PDF individuel par élève
                                </span>
                            <?php elseif ($donnees): ?>
                                <a href="?<?= http_build_query([
                                    'id_classe' => $id_classe,
                                    'type_periode' => $type_periode,
                                    'periode_specifique' => $periode_specifique,
                                    'action' => 'pdf'
                                ]) ?>"
                                   class="btn btn-sm rounded-pill fw-semibold"
                                   style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 8px 18px;"
                                   target="_blank">
                                    <i class="fas fa-file-pdf me-1"></i> Télécharger les bulletins
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ===== MESSAGES ===== -->
            <?php if ($erreur): ?>
                <div class="alert border-0 rounded-4 d-flex align-items-center mb-3"
                     style="background: #FEE2E2; color: #991B1B; border-left: 4px solid #DC2626 !important;">
                    <i class="fas fa-exclamation-circle me-2"></i>
                    <span class="small fw-medium flex-grow-1"><?= h($erreur) ?></span>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php elseif (!$donnees): ?>
                <div class="card border-0 rounded-4 shadow-sm mb-4">
                    <div class="card-body p-5 text-center">
                        <i class="fas fa-inbox" style="font-size: 3rem; color: #CBD5E1;"></i>
                        <h6 class="mt-3 fw-bold" style="color: #0A2540;">Aucun bulletin disponible pour cette classe</h6>
                        <p class="text-secondary small mb-0">Vérifiez que des notes ont bien été saisies et validées.</p>
                    </div>
                </div>

            <!-- ============================================================
                 PRIMAIRE
                 ============================================================ -->
            <?php elseif ($cycle === 'PRIMAIRE'): ?>
                <div class="card border-0 rounded-4 shadow-sm mb-4">
                    <div class="card-body p-4">
                        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                            <h6 class="fw-bold mb-0" style="color: #0A2540;">
                                <i class="fas fa-list me-2" style="color: #D4AF37;"></i>
                                Bulletins primaires
                            </h6>
                            <span class="badge rounded-pill fw-semibold"
                                  style="background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 0.75rem; padding: 6px 14px;">
                                <?= count($donnees['resultats']) ?> élève(s)
                            </span>
                        </div>

                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Matricule</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Nom & Prénom</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-center" style="font-size: 0.7rem;">Moyenne</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-center" style="font-size: 0.7rem;">Rang</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Bulletin</th>
                                    </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($donnees['resultats'] as $id_eleve => $resultat): ?>
                                    <tr>
                                        <td><code style="color: #B8941F; background: rgba(212, 175, 55, 0.1); padding: 2px 8px; border-radius: 6px;"><?= h($resultat['eleve']['matricule'] ?? '') ?></code></td>
                                        <td><strong style="color: #0A2540;"><?= h(trim(($resultat['eleve']['nom'] ?? '') . ' ' . ($resultat['eleve']['prenom'] ?? ''))) ?></strong></td>
                                        <td class="text-center">
                                            <?= $resultat['moyenne_generale'] !== null
                                                ? number_format((float)$resultat['moyenne_generale'], 2)
                                                : '<span class="text-secondary">-</span>' ?>
                                        </td>
                                        <td class="text-center">
                                            <?= $resultat['rang'] !== null ? h((string)$resultat['rang']) : '<span class="text-secondary">-</span>' ?>
                                        </td>
                                        <td class="text-end">
                                            <a href="bulletin_primaire_pdf.php?<?= http_build_query([
                                                'id_eleve' => (int)$id_eleve,
                                                'id_classe' => $id_classe
                                            ]) ?>"
                                               class="btn btn-sm rounded-pill fw-semibold"
                                               style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 6px 14px;"
                                               target="_blank">
                                                <i class="fas fa-eye me-1"></i> Voir
                                            </a>
                                            <a href="?<?= http_build_query([
                                                'id_classe' => $id_classe,
                                                'type_periode' => $type_periode,
                                                'periode_specifique' => $periode_specifique,
                                                'preview_eleve' => (int)$id_eleve
                                            ]) ?>"
                                               class="btn btn-sm rounded-pill fw-semibold"
                                               style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none; padding: 6px 14px;">
                                                <i class="fas fa-display me-1"></i> Aperçu
                                            </a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <?php if ($preview_eleve > 0): ?>
                    <div class="card border-0 rounded-4 shadow-sm mb-4">
                        <div class="card-body p-4">
                            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                                <h6 class="fw-bold mb-0" style="color: #0A2540;">
                                    <i class="fas fa-file-pdf me-2" style="color: #DC2626;"></i>
                                    Aperçu du bulletin primaire
                                </h6>
                                <a href="bulletin_primaire_pdf.php?<?= http_build_query([
                                    'id_eleve' => $preview_eleve,
                                    'id_classe' => $id_classe
                                ]) ?>"
                                   class="btn btn-sm rounded-pill fw-semibold"
                                   style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 8px 18px;"
                                   target="_blank">
                                    <i class="fas fa-up-right-from-square me-1"></i> Ouvrir dans un onglet
                                </a>
                            </div>
                            <div class="rounded-4 p-2" style="background: #0A2540;">
                                <iframe src="bulletin_primaire_pdf.php?<?= http_build_query([
                                    'id_eleve' => $preview_eleve,
                                    'id_classe' => $id_classe
                                ]) ?>"
                                        title="Aperçu du bulletin primaire"
                                        class="w-100 border-0 rounded-3 bg-white"
                                        style="height: 850px;"></iframe>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

            <!-- ============================================================
                 CRÈCHE / PRÉSCOLAIRE
                 ============================================================ -->
            <?php elseif ($format === 'competences'): ?>
                <div class="card border-0 rounded-4 shadow-sm mb-4">
                    <div class="card-body p-4">
                        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                            <div>
                                <h6 class="fw-bold mb-1" style="color: #0A2540;">
                                    <i class="fas fa-list me-2" style="color: #D4AF37;"></i>
                                    Bulletins Crèche / Préscolaire
                                </h6>
                                <p class="text-secondary small mb-0">
                                    Compétences issues de la table <strong>competences</strong>
                                </p>
                            </div>
                            <div class="d-flex gap-2 flex-wrap">
                                <span class="badge rounded-pill fw-semibold"
                                      style="background: rgba(139, 92, 246, 0.15); color: #7C3AED; font-size: 0.7rem; padding: 6px 12px;">
                                    <?= (int)$compteursCompetences['pedagogiques'] ?> pédagogique(s)
                                </span>
                                <span class="badge rounded-pill fw-semibold"
                                      style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.7rem; padding: 6px 12px;">
                                    <?= (int)$compteursCompetences['psychologiques'] ?> psychologique(s)
                                </span>
                            </div>
                        </div>

                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Matricule</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Nom & Prénom</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-center" style="font-size: 0.7rem;">Niveau global</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Bulletin</th>
                                    </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($donnees['resultats'] as $id_eleve => $resultat):
                                    $niveaux = $resultat['niveaux'] ?? [];
                                    $total_v = 0; $total_j = 0; $total_r = 0;
                                    foreach ($niveaux as $niveau) {
                                        if ($niveau === 'V') $total_v++;
                                        elseif ($niveau === 'J') $total_j++;
                                        elseif ($niveau === 'R') $total_r++;
                                    }
                                    $total_evaluations = $total_v + $total_j + $total_r;
                                    $niveau_global = '-';
                                    if ($total_evaluations > 0) {
                                        $ratio_v = $total_v / $total_evaluations;
                                        if ($ratio_v >= 0.7) $niveau_global = 'V';
                                        elseif ($ratio_v >= 0.4) $niveau_global = 'J';
                                        else $niveau_global = 'R';
                                    }
                                ?>
                                    <tr>
                                        <td><code style="color: #B8941F; background: rgba(212, 175, 55, 0.1); padding: 2px 8px; border-radius: 6px;"><?= h((string)($resultat['eleve']['matricule'] ?? '')) ?></code></td>
                                        <td><strong style="color: #0A2540;"><?= h(trim(($resultat['eleve']['nom'] ?? '') . ' ' . ($resultat['eleve']['prenom'] ?? ''))) ?></strong></td>
                                        <td class="text-center">
                                            <?php if ($niveau_global !== '-'): ?>
                                                <span class="badge rounded-pill fw-bold px-3 py-2"
                                                      style="background: <?= h(NIVEAU_COULEURS[$niveau_global]) ?>; color: white; font-size: 0.75rem;">
                                                    <?= h($niveau_global) ?> — <?= h(NIVEAU_LABELS[$niveau_global]) ?>
                                                </span>
                                            <?php else: ?>
                                                <span class="text-secondary">-</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-end">
                                            <a href="?<?= http_build_query([
                                                'id_classe' => $id_classe,
                                                'type_periode' => $type_periode,
                                                'periode_specifique' => $periode_specifique,
                                                'action' => 'pdf',
                                                'id_eleve' => (int)$id_eleve
                                            ]) ?>"
                                               class="btn btn-sm rounded-pill fw-semibold"
                                               style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 6px 14px;"
                                               target="_blank">
                                                <i class="fas fa-eye me-1"></i> Voir
                                            </a>
                                            <a href="?<?= http_build_query([
                                                'id_classe' => $id_classe,
                                                'type_periode' => $type_periode,
                                                'periode_specifique' => $periode_specifique,
                                                'preview_eleve' => (int)$id_eleve
                                            ]) ?>"
                                               class="btn btn-sm rounded-pill fw-semibold"
                                               style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none; padding: 6px 14px;">
                                                <i class="fas fa-display me-1"></i> Aperçu
                                            </a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <?php if ($preview_eleve > 0): ?>
                    <div class="card border-0 rounded-4 shadow-sm mb-4">
                        <div class="card-body p-4">
                            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                                <h6 class="fw-bold mb-0" style="color: #0A2540;">
                                    <i class="fas fa-file-pdf me-2" style="color: #DC2626;"></i>
                                    Aperçu du bulletin Crèche / Préscolaire
                                </h6>
                                <a href="bulletin_maternelle_pdf.php?<?= http_build_query([
                                    'id_eleve' => $preview_eleve,
                                    'id_classe' => $id_classe
                                ]) ?>"
                                   class="btn btn-sm rounded-pill fw-semibold"
                                   style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 8px 18px;"
                                   target="_blank">
                                    <i class="fas fa-up-right-from-square me-1"></i> Ouvrir dans un onglet
                                </a>
                            </div>
                            <div class="rounded-4 p-2" style="background: #0A2540;">
                                <iframe src="bulletin_maternelle_pdf.php?<?= http_build_query([
                                    'id_eleve' => $preview_eleve,
                                    'id_classe' => $id_classe
                                ]) ?>"
                                        title="Aperçu du bulletin Crèche / Préscolaire"
                                        class="w-100 border-0 rounded-3 bg-white"
                                        style="height: 850px;"></iframe>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

            <!-- ============================================================
                 COLLÈGE / LYCÉE
                 ============================================================ -->
            <?php else: ?>
                <!-- Statistiques -->
                <div class="row g-3 mb-4">
                    <div class="col-6 col-md-4 col-lg">
                        <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                            <div class="d-flex justify-content-center mb-2">
                                <div class="d-flex align-items-center justify-content-center rounded-3"
                                     style="width: 48px; height: 48px; background: rgba(59, 130, 246, 0.12); color: #2563EB; font-size: 1.3rem;">
                                    <i class="fas fa-users"></i>
                                </div>
                            </div>
                            <div class="fw-black" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;">
                                <?= (int)($donnees['statistiques']['inscrits'] ?? 0) ?>
                            </div>
                            <div class="small text-secondary fw-semibold">Inscrits</div>
                        </div>
                    </div>
                    <div class="col-6 col-md-4 col-lg">
                        <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                            <div class="d-flex justify-content-center mb-2">
                                <div class="d-flex align-items-center justify-content-center rounded-3"
                                     style="width: 48px; height: 48px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.3rem;">
                                    <i class="fas fa-check-circle"></i>
                                </div>
                            </div>
                            <div class="fw-black" style="font-size: 1.85rem; color: #059669; letter-spacing: -0.5px;">
                                <?= (int)($donnees['statistiques']['admis'] ?? 0) ?>
                            </div>
                            <div class="small text-secondary fw-semibold">Admis</div>
                        </div>
                    </div>
                    <div class="col-6 col-md-4 col-lg">
                        <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                            <div class="d-flex justify-content-center mb-2">
                                <div class="d-flex align-items-center justify-content-center rounded-3"
                                     style="width: 48px; height: 48px; background: rgba(245, 158, 11, 0.12); color: #D97706; font-size: 1.3rem;">
                                    <i class="fas fa-arrow-down"></i>
                                </div>
                            </div>
                            <div class="fw-black" style="font-size: 1.85rem; color: #D97706; letter-spacing: -0.5px;">
                                <?= h($donnees['statistiques']['moyenne_min'] ?? '-') ?>
                            </div>
                            <div class="small text-secondary fw-semibold">Moyenne min</div>
                        </div>
                    </div>
                    <div class="col-6 col-md-4 col-lg">
                        <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                            <div class="d-flex justify-content-center mb-2">
                                <div class="d-flex align-items-center justify-content-center rounded-3"
                                     style="width: 48px; height: 48px; background: rgba(139, 92, 246, 0.12); color: #7C3AED; font-size: 1.3rem;">
                                    <i class="fas fa-arrow-up"></i>
                                </div>
                            </div>
                            <div class="fw-black" style="font-size: 1.85rem; color: #7C3AED; letter-spacing: -0.5px;">
                                <?= h($donnees['statistiques']['moyenne_max'] ?? '-') ?>
                            </div>
                            <div class="small text-secondary fw-semibold">Moyenne max</div>
                        </div>
                    </div>
                    <div class="col-6 col-md-4 col-lg">
                        <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                            <div class="d-flex justify-content-center mb-2">
                                <div class="d-flex align-items-center justify-content-center rounded-3"
                                     style="width: 48px; height: 48px; background: rgba(220, 38, 38, 0.12); color: #DC2626; font-size: 1.3rem;">
                                    <i class="fas fa-chart-line"></i>
                                </div>
                            </div>
                            <div class="fw-black" style="font-size: 1.85rem; color: #DC2626; letter-spacing: -0.5px;">
                                <?= h((string)($donnees['statistiques']['taux_reussite'] ?? '0')) ?>%
                            </div>
                            <div class="small text-secondary fw-semibold">Taux réussite</div>
                        </div>
                    </div>
                </div>

                <!-- Liste des élèves -->
                <div class="card border-0 rounded-4 shadow-sm mb-4">
                    <div class="card-body p-4">
                        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                            <h6 class="fw-bold mb-0" style="color: #0A2540;">
                                <i class="fas fa-list me-2" style="color: #D4AF37;"></i>
                                Bulletins à valider
                            </h6>
                            <span class="badge rounded-pill fw-semibold"
                                  style="background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 0.75rem; padding: 6px 14px;">
                                <?= count($donnees['resultats']) ?> élève(s)
                            </span>
                        </div>

                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Matricule</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Nom & Prénom</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-center" style="font-size: 0.7rem;">Moyenne</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-center" style="font-size: 0.7rem;">Rang</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem; min-width: 160px;">Conduite</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($donnees['resultats'] as $id_eleve => $resultat): ?>
                                    <tr>
                                        <td><code style="color: #B8941F; background: rgba(212, 175, 55, 0.1); padding: 2px 8px; border-radius: 6px;"><?= h($resultat['eleve']['matricule'] ?? '') ?></code></td>
                                        <td><strong style="color: #0A2540;"><?= h(trim(($resultat['eleve']['nom'] ?? '') . ' ' . ($resultat['eleve']['prenom'] ?? ''))) ?></strong></td>
                                        <td class="text-center">
                                            <?= $resultat['moyenne_generale'] !== null
                                                ? number_format((float)$resultat['moyenne_generale'], 2)
                                                : '<span class="text-secondary">-</span>' ?>
                                        </td>
                                        <td class="text-center">
                                            <?= $resultat['rang'] !== null ? h((string)$resultat['rang']) : '<span class="text-secondary">-</span>' ?>
                                        </td>
                                        <td>
                                            <input type="text"
                                                   class="form-control form-control-sm rounded-3 border-0 conduite-input"
                                                   style="background: #F8FAFC; padding: 8px 12px;"
                                                   data-id-bulletin="<?= (int)($resultat['id_bulletin'] ?? 0) ?>"
                                                   value="<?= h($resultat['conduite'] ?? '') ?>"
                                                   placeholder="Ex : Bien">
                                        </td>
                                        <td class="text-end">
                                            <a href="?<?= http_build_query([
                                                'id_classe' => $id_classe,
                                                'type_periode' => $type_periode,
                                                'periode_specifique' => $periode_specifique,
                                                'action' => 'pdf',
                                                'id_eleve' => (int)$id_eleve
                                            ]) ?>"
                                               class="btn btn-sm rounded-pill fw-semibold"
                                               style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 6px 14px;"
                                               target="_blank">
                                                <i class="fas fa-eye me-1"></i> Voir
                                            </a>
                                            <a href="?<?= http_build_query([
                                                'id_classe' => $id_classe,
                                                'type_periode' => $type_periode,
                                                'periode_specifique' => $periode_specifique,
                                                'preview_eleve' => (int)$id_eleve
                                            ]) ?>"
                                               class="btn btn-sm rounded-pill fw-semibold"
                                               style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none; padding: 6px 14px;">
                                                <i class="fas fa-display me-1"></i> Aperçu
                                            </a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <!-- Aperçu PDF -->
                <?php if ($preview_eleve > 0): ?>
                    <div class="card border-0 rounded-4 shadow-sm mb-4">
                        <div class="card-body p-4">
                            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                                <div>
                                    <h6 class="fw-bold mb-1" style="color: #0A2540;">
                                        <i class="fas fa-file-pdf me-2" style="color: #DC2626;"></i>
                                        Aperçu du bulletin
                                    </h6>
                                    <p class="text-secondary small mb-0">
                                        Bulletin <?= h(strtolower(libellePeriode($type_periode))) ?>
                                        <?= $serieClasse !== '' ? ' — Série ' . h($serieClasse) : '' ?>
                                    </p>
                                </div>
                                <a href="?<?= http_build_query([
                                    'id_classe' => $id_classe,
                                    'type_periode' => $type_periode,
                                    'periode_specifique' => $periode_specifique,
                                    'action' => 'pdf',
                                    'id_eleve' => $preview_eleve
                                ]) ?>"
                                   class="btn btn-sm rounded-pill fw-semibold"
                                   style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 8px 18px;"
                                   target="_blank">
                                    <i class="fas fa-up-right-from-square me-1"></i> Ouvrir dans un onglet
                                </a>
                            </div>
                            <div class="rounded-4 p-2" style="background: #0A2540;">
                                <iframe src="?<?= http_build_query([
                                    'id_classe' => $id_classe,
                                    'type_periode' => $type_periode,
                                    'periode_specifique' => $periode_specifique,
                                    'action' => 'pdf',
                                    'id_eleve' => $preview_eleve
                                ]) ?>"
                                        title="Aperçu du bulletin"
                                        class="w-100 border-0 rounded-3 bg-white"
                                        style="height: 850px;"></iframe>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

            <?php endif; ?>

            <!-- ===== FOOTER ===== -->
            <div class="text-center text-secondary py-4 mt-4 border-top">
                <small>&copy; <?= date('Y') ?> Centre Scolaire Henri Asnath — Tous droits réservés</small>
            </div>

        </div>
    </main>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
document.querySelectorAll('.conduite-input').forEach(function (input) {
    input.addEventListener('change', function () {
        const idBulletin = this.dataset.idBulletin;
        const conduite = this.value;

        fetch(window.location.pathname + window.location.search, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: 'action=maj_conduite'
                + '&id_bulletin=' + encodeURIComponent(idBulletin)
                + '&conduite=' + encodeURIComponent(conduite)
        }).catch(function () {});
    });
});
</script>

</body>
</html>