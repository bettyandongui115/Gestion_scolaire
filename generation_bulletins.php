<?php
// generation_bulletins.php - Génération de bulletins par classe
session_start();

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_token'];

if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';
require_once 'bulletins_fonctions.php';

// ===== DÉTERMINER LE TYPE D'UTILISATEUR =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';
$user_id = $_SESSION['user_id'];

$acces_autorise = false;
$roles_autorises = ['DIRECTEUR_ETUDES', 'PROMOTEUR', 'DG', 'DGA'];

if($type_utilisateur == 'utilisateur') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role
        FROM utilisateurs u
        JOIN roles r ON u.id_role = r.id_role
        WHERE u.id_utilisateur = ?
    ");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch();
    if($role && in_array($role['nom_role'], $roles_autorises)) {
        $acces_autorise = true;
        $role_nom = $role['nom_role'];
    }
} elseif($type_utilisateur == 'personnel') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role
        FROM personnel_administratif p
        LEFT JOIN roles r ON p.id_role = r.id_role
        WHERE p.id_personnel = ? AND p.actif = 1
    ");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch();
    if($role && in_array($role['nom_role'], $roles_autorises)) {
        $acces_autorise = true;
        $role_nom = $role['nom_role'];
    }
}

if(!$acces_autorise) {
    header('Location: acces_refuse.php');
    exit;
}

// ===== CHARGER L'ANNÉE ACTIVE =====
$stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1 ORDER BY id_annee DESC LIMIT 1");
$annee_active = $stmt->fetch();

// ===== TRAITEMENT DU FORMULAIRE =====
$message = '';
$erreur = '';

if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action'])) {

    if (!hash_equals($csrf_token, $_POST['csrf_token'] ?? '')) {
        $erreur = 'Session expirée. Rechargez la page puis réessayez.';

    // ÉTAPE 1 : Sélection des paramètres (classe + période)
    } elseif ($_POST['action'] == 'selectionner_parametres') {
        $id_classe = (int)($_POST['id_classe'] ?? 0);
        $type_periode = $_POST['type_periode'] ?? '';
        $periode_specifique = $_POST['periode_specifique'] ?? '';

        if (empty($id_classe) || empty($type_periode)) {
            $erreur = 'Veuillez remplir tous les champs obligatoires.';
        } elseif (!$annee_active) {
            $erreur = 'Aucune année scolaire active.';
        } else {
            try {
                $cycle = detecterCycleClasse($pdo, $id_classe);
                $freqsDisponibles = FREQUENCES_DISPONIBLES_PAR_CYCLE[$cycle] ?? [];

                if (!in_array($type_periode, $freqsDisponibles, true)) {
                    $erreur = "Ce type de période n'est pas disponible pour le cycle de cette classe.";
                } else {
                    if ($type_periode === 'annuel') {
                        $periode_specifique = '';
                    }

                    // CAS 1 : PRIMAIRE MENSUEL
                    if ($cycle === 'PRIMAIRE' && $type_periode === 'mensuel') {
                        try {
                            $resolue = resoudrePeriode($pdo, (int)$annee_active['id_annee'], 'mensuel', $periode_specifique);
                            $id_periode = (int)$resolue['id_periode'];

                            genererBulletinsClasse($pdo, $id_classe, 'mensuel', $periode_specifique);

                            $query = http_build_query([
                                'id_classe'  => $id_classe,
                                'id_periode' => $id_periode,
                            ]);
                            header("Location: bulletin_primaire_mensuel_pdf.php?$query");
                            exit;
                        } catch (Exception $e) {
                            $erreur = "Erreur lors de la génération primaire mensuelle : " . $e->getMessage();
                        }
                    }

                    // CAS 2 : PRIMAIRE ANNUEL
                    elseif ($cycle === 'PRIMAIRE' && $type_periode === 'annuel') {
                        try {
                            genererBulletinsClasse($pdo, $id_classe, 'annuel', '');

                            $query = http_build_query([
                                'id_classe' => $id_classe,
                            ]);
                            header("Location: bulletin_primaire_pdf.php?$query");
                            exit;
                        } catch (Exception $e) {
                            $erreur = "Erreur lors de la génération primaire annuelle : " . $e->getMessage();
                        }
                    }

                    // CAS 3 : CRÈCHE / PRÉSCOLAIRE
                    elseif ($cycle === 'CRECHE' || $cycle === 'PRESCOLAIRE') {
                        try {
                            genererBulletinsCompetencesClasse($pdo, $id_classe);

                            $query = http_build_query([
                                'id_classe' => $id_classe,
                            ]);
                            header("Location: selection_eleve_bulletin_maternelle.php?$query");
                            exit;
                        } catch (Exception $e) {
                            $erreur = "Erreur lors de la génération maternelle : " . $e->getMessage();
                        }
                    }

                    // CAS 4 : COLLÈGE / LYCÉE
                    else {
                        $query = http_build_query([
                            'etape'              => 'selection_matieres',
                            'id_classe'          => $id_classe,
                            'type_periode'       => $type_periode,
                            'periode_specifique' => $periode_specifique,
                        ]);
                        header("Location: generation_bulletins.php?$query");
                        exit;
                    }
                }
            } catch (Exception $e) {
                $erreur = $e->getMessage();
            }
        }

    // ÉTAPE 2 : Sélection des matières puis génération
    } elseif($_POST['action'] == 'generer_bulletins') {
        $id_classe = (int)($_POST['id_classe'] ?? 0);
        $type_periode = $_POST['type_periode'] ?? '';
        $periode_specifique = $_POST['periode_specifique'] ?? '';
        $matieres_selectionnees = $_POST['matieres'] ?? [];

        if (empty($id_classe) || empty($type_periode)) {
            $erreur = 'Veuillez remplir tous les champs obligatoires.';
        } elseif (empty($matieres_selectionnees)) {
            $erreur = 'Veuillez sélectionner au moins une matière.';
        } elseif (!$annee_active) {
            $erreur = 'Aucune année scolaire active.';
        } else {
            $matieres_selectionnees = array_values(array_filter(array_map('intval', (array)$matieres_selectionnees)));
            $matieres_selectionnees = array_values(array_unique($matieres_selectionnees));

            if ($matieres_selectionnees === []) {
                $erreur = 'Une ou plusieurs matières ne sont pas affectées à cette classe.';
            } else {
                $placeholders = implode(',', array_fill(0, count($matieres_selectionnees), '?'));
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM matieres_classes WHERE id_classe = ? AND id_matiere IN ($placeholders)");
                $stmt->execute(array_merge([$id_classe], $matieres_selectionnees));

                if ((int)$stmt->fetchColumn() !== count($matieres_selectionnees)) {
                    $erreur = 'Une ou plusieurs matières ne sont pas affectées à cette classe.';
                } else {
                    try {
                        $cycle = detecterCycleClasse($pdo, $id_classe);
                        $freqsDisponibles = FREQUENCES_DISPONIBLES_PAR_CYCLE[$cycle] ?? [];

                        if (!in_array($type_periode, $freqsDisponibles, true)) {
                            $erreur = "Ce type de période n'est pas disponible pour le cycle de cette classe.";
                        } else {
                            if ($type_periode === 'annuel') {
                                $periode_specifique = '';
                            }
                            $matieres_param = implode(',', $matieres_selectionnees);
                            $query = http_build_query([
                                'id_classe'          => $id_classe,
                                'type_periode'       => $type_periode,
                                'periode_specifique' => $periode_specifique,
                                'matieres'           => $matieres_param,
                            ]);
                            header("Location: visualisation_bulletins.php?$query");
                            exit;
                        }
                    } catch (Exception $e) {
                        $erreur = $e->getMessage();
                    }
                }
            }
        }
    }
}

// ===== RÉCUPÉRER LES DONNÉES POUR L'AFFICHAGE =====
$etape = $_GET['etape'] ?? 'parametres';
$id_classe_selectionne = (int)($_GET['id_classe'] ?? 0);
$type_periode_selectionne = $_GET['type_periode'] ?? '';
$periode_specifique_selectionne = $_GET['periode_specifique'] ?? '';

// Classes disponibles
$stmt = $pdo->query("
    SELECT c.id_classe, c.libelle, n.libelle as niveau
    FROM classes c
    JOIN niveaux n ON c.id_niveau = n.id_niveau
    ORDER BY n.libelle, c.libelle
");
$classes = $stmt->fetchAll();

// Périodes de l'année active, groupées par type
$periodes_generation = [];
if ($annee_active) {
    $stmt = $pdo->prepare("SELECT id_periode, type, libelle, date_debut, date_fin
                           FROM periodes
                           WHERE id_annee = ?
                           ORDER BY date_debut, id_periode");
    $stmt->execute([(int)$annee_active['id_annee']]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $periode) {
        $periodes_generation[$periode['type']][] = $periode;
    }
}

// Matières disponibles pour la classe sélectionnée (étape 2)
$matieres_disponibles = [];
if($etape === 'selection_matieres' && $id_classe_selectionne > 0) {
    $stmt = $pdo->prepare("
        SELECT m.id_matiere, m.libelle, m.coefficient
        FROM matieres_classes mc
        JOIN matieres m ON m.id_matiere = mc.id_matiere
        WHERE mc.id_classe = ?
        ORDER BY m.libelle
    ");
    $stmt->execute([$id_classe_selectionne]);
    $matieres_disponibles = $stmt->fetchAll();
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Génération de Bulletins - Directeur des Études</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
</head>
<body style="font-family: 'Inter', sans-serif; background: #F1F5F9; color: #1e293b; min-height: 100vh;">

<div class="container py-4" style="max-width: 1200px;">

    <!-- ===== EN-TÊTE ===== -->
    <div class="card border-0 rounded-4 shadow-sm mb-4">
        <div class="card-body p-4">
            <a href="admin_directeur_etudes.php"
               class="d-inline-flex align-items-center gap-2 text-decoration-none fw-medium mb-3"
               style="color: #64748B; font-size: 0.9rem;">
                <i class="fas fa-arrow-left"></i> Retour au tableau de bord
            </a>
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
                <div>
                    <h4 class="fw-black mb-1" style="font-family: 'Playfair Display', serif; color: #0A2540;">
                        <i class="fas fa-file-alt me-2" style="color: #D4AF37;"></i>
                        Génération de Bulletins
                    </h4>
                    <p class="text-secondary small mb-0">
                        Sélectionnez une classe, puis la fréquence si le cycle le permet
                    </p>
                </div>
                <div>
                    <span class="badge rounded-pill fw-semibold"
                          style="background: rgba(10, 37, 64, 0.08); color: #0A2540; padding: 8px 16px;">
                        <i class="fas fa-calendar-alt me-1" style="color: #D4AF37;"></i>
                        <?= htmlspecialchars($annee_active['libelle'] ?? 'Aucune année active') ?>
                    </span>
                </div>
            </div>
        </div>
    </div>

    <!-- ===== MESSAGES ===== -->
    <?php if($message): ?>
    <div class="alert border-0 rounded-4 d-flex align-items-center mb-3"
         style="background: #DCFCE7; color: #166534; border-left: 4px solid #10B981 !important;">
        <i class="fas fa-check-circle me-2"></i>
        <span class="small fw-medium flex-grow-1"><?= htmlspecialchars($message) ?></span>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
    <?php endif; ?>

    <?php if($erreur): ?>
    <div class="alert border-0 rounded-4 d-flex align-items-center mb-3"
         style="background: #FEE2E2; color: #991B1B; border-left: 4px solid #DC2626 !important;">
        <i class="fas fa-exclamation-circle me-2"></i>
        <span class="small fw-medium flex-grow-1"><?= htmlspecialchars($erreur) ?></span>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
    <?php endif; ?>

    <!-- ===== INFO GÉNÉRALE ===== -->
    <div class="card border-0 rounded-4 shadow-sm mb-4"
         style="background: #EBF4FF; border-left: 4px solid #4A6CF7 !important;">
        <div class="card-body p-4">
            <h6 class="fw-bold mb-2" style="color: #0A2540;">
                <i class="fas fa-info-circle me-2" style="color: #4A6CF7;"></i>
                Information importante
            </h6>
            <div class="small" style="color: #1e293b; line-height: 1.7;">
                Seules les évaluations validées par le Directeur des études sont prises en compte.
                <br><br>
                <strong>Crèche & Préscolaire</strong> : bulletin annuel unique — grille de compétences (V/J/R).<br>
                <strong>Primaire</strong> : un bulletin combiné contient toutes les compositions mensuelles (Octobre → Mai)
                puis l'examen de passage. Chaque génération met à jour <strong>uniquement la ligne du mois choisi</strong>.<br>
                <strong>Collège & Lycée</strong> : évaluations mensuelles, trimestrielles et annuelles ; choisissez la
                fréquence puis les matières à faire figurer.
            </div>
        </div>
    </div>

    <!-- ===== ÉTAPE 1 : PARAMÈTRES ===== -->
    <?php if($etape === 'parametres'): ?>
    <div class="card border-0 rounded-4 shadow-sm mb-4">
        <div class="card-body p-4">
            <h6 class="fw-bold mb-4" style="color: #0A2540;">
                <i class="fas fa-cog me-2" style="color: #D4AF37;"></i>
                Étape 1 : Paramètres de génération
            </h6>

            <form method="POST" id="formGeneration">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                <input type="hidden" name="action" value="selectionner_parametres">

                <div class="row g-4 mb-4">
                    <div class="col-md-4">
                        <label class="form-label fw-semibold small">Classe <span class="text-danger">*</span></label>
                        <select name="id_classe" id="selectClasse"
                                class="form-select rounded-3 border-0 shadow-sm"
                                style="padding: 10px 14px; background: #F8FAFC;"
                                required onchange="onClasseChange()">
                            <option value="">-- Sélectionner une classe --</option>
                            <?php foreach($classes as $classe):
                                try {
                                    $cycle = detecterCycleParLibelleNiveau($classe['niveau']);
                                    $format = FORMAT_PAR_CYCLE[$cycle] ?? '';
                                } catch (Exception $e) {
                                    $cycle = ''; $format = '';
                                }
                            ?>
                            <option value="<?= $classe['id_classe'] ?>" data-cycle="<?= $cycle ?>" data-format="<?= $format ?>">
                                <?= htmlspecialchars($classe['libelle']) ?> (<?= htmlspecialchars($classe['niveau']) ?>)
                            </option>
                            <?php endforeach; ?>
                        </select>
                        <div id="cycleInfo" class="mt-2"></div>
                    </div>

                    <div class="col-md-4" id="typePeriodeContainer" style="display: none;">
                        <label class="form-label fw-semibold small">Type de période <span class="text-danger">*</span></label>
                        <select name="type_periode" class="form-select rounded-3 border-0 shadow-sm"
                                style="padding: 10px 14px; background: #F8FAFC;"
                                id="selectTypePeriode" onchange="onTypePeriodeChange()">
                            <option value="">-- Sélectionner --</option>
                        </select>
                    </div>

                    <div class="col-md-4" id="periodeContainer" style="display: none;">
                        <label class="form-label fw-semibold small">Période <span class="text-danger">*</span></label>
                        <select name="periode_specifique" class="form-select rounded-3 border-0 shadow-sm"
                                style="padding: 10px 14px; background: #F8FAFC;"
                                id="periodeSpecifique">
                            <option value="">-- Sélectionner --</option>
                        </select>
                    </div>
                </div>

                <!-- Avertissement primaire -->
                <div id="infoPrimaire" class="alert border-0 rounded-4 mb-4"
                     style="display: none; background: #FEF3C7; color: #92400E; border-left: 4px solid #F59E0B !important;">
                    <i class="fas fa-info-circle me-2"></i>
                    <strong>Cycle primaire :</strong> le bulletin est un document unique qui contient
                    <em>toutes les compositions mensuelles</em> (Octobre → Mai) puis l'<em>examen de passage</em>.
                    Chaque génération ne met à jour <strong>que la ligne du mois choisi</strong> ; les autres lignes
                    déjà générées restent intactes.
                </div>

                <div class="text-end">
                    <button type="submit" class="btn rounded-pill fw-semibold px-4"
                            style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 12px 24px;">
                        <i class="fas fa-arrow-right me-1"></i> Continuer
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- ===== ÉTAPE 2 : MATIÈRES ===== -->
    <?php elseif($etape === 'selection_matieres'): ?>
    <div class="card border-0 rounded-4 shadow-sm mb-4">
        <div class="card-body p-4">
            <h6 class="fw-bold mb-4" style="color: #0A2540;">
                <i class="fas fa-cog me-2" style="color: #D4AF37;"></i>
                Étape 2 : Sélection des matières
            </h6>

            <div class="alert border-0 rounded-4 d-flex align-items-center mb-3"
                 style="background: #EBF4FF; color: #1E40AF; border-left: 4px solid #4A6CF7 !important;">
                <i class="fas fa-info-circle me-2"></i>
                <span class="small fw-medium">
                    Sélectionnez les matières qui doivent figurer dans le bulletin pour cette classe.
                </span>
            </div>

            <form method="POST" id="formMatieres">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                <input type="hidden" name="action" value="generer_bulletins">
                <input type="hidden" name="id_classe" value="<?= $id_classe_selectionne ?>">
                <input type="hidden" name="type_periode" value="<?= htmlspecialchars($type_periode_selectionne) ?>">
                <input type="hidden" name="periode_specifique" value="<?= htmlspecialchars($periode_specifique_selectionne) ?>">

                <?php if(empty($matieres_disponibles)): ?>
                <div class="alert border-0 rounded-4 mb-3"
                     style="background: #FEF3C7; color: #92400E; border-left: 4px solid #F59E0B !important;">
                    <i class="fas fa-exclamation-triangle me-2"></i>
                    Aucune matière n'est affectée à cette classe. Veuillez d'abord attribuer des matières à cette classe.
                </div>
                <a href="generation_bulletins.php" class="btn rounded-pill fw-semibold px-4"
                   style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none; padding: 12px 24px;">
                    <i class="fas fa-arrow-left me-1"></i> Retour
                </a>
                <?php else: ?>
                <div class="row mb-4">
                    <div class="col-md-6">
                        <div class="form-check">
                            <input type="checkbox" id="selectAllMatieres"
                                   class="form-check-input" onchange="toggleAllMatieres()">
                            <label for="selectAllMatieres" class="form-check-label fw-bold" style="color: #0A2540;">
                                Sélectionner toutes les matières
                            </label>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <?php foreach($matieres_disponibles as $matiere): ?>
                    <div class="col-md-4 mb-3">
                        <div class="card border-0 rounded-4 shadow-sm p-3 h-100" style="background: #F8FAFC;">
                            <div class="form-check">
                                <input type="checkbox" name="matieres[]" value="<?= $matiere['id_matiere'] ?>"
                                       id="matiere_<?= $matiere['id_matiere'] ?>"
                                       class="form-check-input matiere-checkbox" checked>
                                <label for="matiere_<?= $matiere['id_matiere'] ?>" class="form-check-label">
                                    <strong style="color: #0A2540;"><?= htmlspecialchars($matiere['libelle']) ?></strong>
                                    <span class="badge rounded-pill fw-semibold ms-2"
                                          style="background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 0.7rem; padding: 3px 10px;">
                                        Coef <?= htmlspecialchars($matiere['coefficient']) ?>
                                    </span>
                                </label>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>

                <div class="text-end mt-4">
                    <a href="generation_bulletins.php"
                       class="btn rounded-pill fw-semibold px-4 me-2"
                       style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none; padding: 12px 24px;">
                        <i class="fas fa-arrow-left me-1"></i> Retour
                    </a>
                    <button type="submit" class="btn rounded-pill fw-semibold px-4"
                            style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 12px 24px;">
                        <i class="fas fa-file-export me-1"></i> Générer les bulletins
                    </button>
                </div>
                <?php endif; ?>
            </form>
        </div>
    </div>
    <?php endif; ?>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
const FREQUENCES_PAR_CYCLE = <?= json_encode(FREQUENCES_DISPONIBLES_PAR_CYCLE) ?>;
const PERIODES_GENERATION = <?= json_encode($periodes_generation, JSON_UNESCAPED_UNICODE) ?>;

const LABELS_FREQ = { 'annuel': 'Annuel', 'mensuel': 'Mensuel', 'trimestriel': 'Trimestriel' };
const CSS_FREQ = {
    'annuel':      'background:#FEF3C7; color:#92400E;',
    'mensuel':     'background:#DBEAFE; color:#1E40AF;',
    'trimestriel': 'background:#D1FAE5; color:#065F46;'
};

function onClasseChange() {
    const select = document.getElementById('selectClasse');
    const option = select.options[select.selectedIndex];
    const cycle = option.getAttribute('data-cycle');
    const format = option.getAttribute('data-format');

    const cycleInfo = document.getElementById('cycleInfo');
    const typePeriodeContainer = document.getElementById('typePeriodeContainer');
    const typePeriodeSelect = document.getElementById('selectTypePeriode');
    const periodeContainer = document.getElementById('periodeContainer');
    const periodeSelect = document.getElementById('periodeSpecifique');
    const infoPrimaire = document.getElementById('infoPrimaire');

    if (infoPrimaire) {
        infoPrimaire.style.display = (cycle === 'PRIMAIRE') ? 'block' : 'none';
    }

    typePeriodeSelect.innerHTML = '<option value="">-- Sélectionner --</option>';
    periodeSelect.innerHTML = '<option value="">-- Sélectionner --</option>';
    periodeContainer.style.display = 'none';
    periodeSelect.removeAttribute('required');

    const freqs = FREQUENCES_PAR_CYCLE[cycle] || [];
    if (!cycle || freqs.length === 0) {
        cycleInfo.innerHTML = '';
        typePeriodeContainer.style.display = 'none';
        typePeriodeSelect.removeAttribute('required');
        return;
    }

    const formatLabel = format === 'competences' ? ' — grille de compétences (V/J/R)' : ' — notes classiques';

    if (freqs.length === 1) {
        const freq = freqs[0];
        cycleInfo.innerHTML = `<span class="badge rounded-pill fw-semibold" style="${CSS_FREQ[freq]} padding: 6px 14px;">Bulletin ${LABELS_FREQ[freq].toLowerCase()} unique${formatLabel}</span>`;
        typePeriodeContainer.style.display = 'none';
        typePeriodeSelect.removeAttribute('required');
        typePeriodeSelect.innerHTML = `<option value="${freq}" selected>${LABELS_FREQ[freq]}</option>`;
        onTypePeriodeChange();
    } else {
        cycleInfo.innerHTML = `<span class="badge rounded-pill fw-semibold" style="background: rgba(10, 37, 64, 0.08); color: #0A2540; padding: 6px 14px;">Cycle avec plusieurs fréquences possibles${formatLabel}</span>`;
        typePeriodeContainer.style.display = 'block';
        typePeriodeSelect.setAttribute('required', 'required');
        freqs.forEach(f => {
            typePeriodeSelect.innerHTML += `<option value="${f}">${LABELS_FREQ[f]}</option>`;
        });
    }
}

function onTypePeriodeChange() {
    const type = document.getElementById('selectTypePeriode').value;
    const periodeContainer = document.getElementById('periodeContainer');
    const periodeSelect = document.getElementById('periodeSpecifique');

    periodeSelect.innerHTML = '<option value="">-- Sélectionner --</option>';

    const periodes = PERIODES_GENERATION[type] || [];
    if (type === 'annuel') {
        periodeContainer.style.display = 'none';
        periodeSelect.removeAttribute('required');
    } else if (periodes.length > 0) {
        periodes.forEach(function(periode) {
            const debut = periode.date_debut ? ' - ' + periode.date_debut : '';
            const fin = periode.date_fin ? ' au ' + periode.date_fin : '';
            periodeSelect.innerHTML += `<option value="${escapeHtml(periode.libelle)}">${escapeHtml(periode.libelle + debut + fin)}</option>`;
        });
        periodeContainer.style.display = 'block';
        periodeSelect.setAttribute('required', 'required');
    } else {
        periodeContainer.style.display = 'none';
        periodeSelect.removeAttribute('required');
    }
}

function escapeHtml(value) {
    return String(value ?? '').replace(/[&<>'"]/g, function(character) {
        return {'&':'&amp;', '<':'&lt;', '>':'&gt;', "'":'&#039;', '"':'&quot;'}[character];
    });
}

function toggleAllMatieres() {
    const selectAll = document.getElementById('selectAllMatieres');
    const checkboxes = document.querySelectorAll('.matiere-checkbox');
    checkboxes.forEach(cb => {
        cb.checked = selectAll.checked;
    });
}
</script>

</body>
</html>