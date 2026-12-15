<?php
// historique_notes_validees.php - Historique des notes validées par le Directeur des études
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// ===== DÉTERMINER LE TYPE D'UTILISATEUR (identique à admin_directeur_etudes_notes.php) =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';
$user_id = $_SESSION['user_id'];

$acces_autorise = false;
$roles_autorises = ['DIRECTEUR_ETUDES', 'PROMOTEUR', 'DG', 'DGA', 'ADMIN'];

if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role
        FROM utilisateurs u
        JOIN roles r ON u.id_role = r.id_role
        WHERE u.id_utilisateur = ?
    ");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch();

    if ($role && in_array($role['nom_role'], $roles_autorises, true)) {
        $acces_autorise = true;
        $role_nom = $role['nom_role'];
    }
} elseif ($type_utilisateur === 'personnel') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role
        FROM personnel_administratif p
        LEFT JOIN roles r ON p.id_role = r.id_role
        WHERE p.id_personnel = ? AND p.actif = 1
    ");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch();

    if ($role && in_array($role['nom_role'], $roles_autorises, true)) {
        $acces_autorise = true;
        $role_nom = $role['nom_role'];
    }
}

if (!$acces_autorise) {
    header('Location: acces_refuse.php');
    exit;
}

// ===== FONCTION : retrouver le nom d'un validateur, qu'il vienne de utilisateurs ou de personnel_administratif =====
// NOTE POUR BETTY : d'après ce qu'on a établi, seuls Promoteur/DG/DGA/DAF ont un compte dans `utilisateurs`,
// le Directeur des études est dans `personnel_administratif`. valide_par peut donc pointer vers l'une ou l'autre table.
function getNomValidateur(PDO $pdo, ?int $id): string
{
    if (!$id) {
        return '—';
    }

    $stmt = $pdo->prepare("SELECT nom, prenom FROM personnel_administratif WHERE id_personnel = ?");
    $stmt->execute([$id]);
    $p = $stmt->fetch();
    if ($p) {
        return trim($p['prenom'] . ' ' . $p['nom']);
    }

    $stmt = $pdo->prepare("SELECT nom, prenom FROM utilisateurs WHERE id_utilisateur = ?");
    $stmt->execute([$id]);
    $u = $stmt->fetch();
    if ($u) {
        return trim($u['prenom'] . ' ' . $u['nom']);
    }

    return '—';
}

// ===== FILTRES =====
$cycle_filter = $_GET['cycle'] ?? '';
$niveau_filter = $_GET['niveau'] ?? '';
$date_debut = $_GET['date_debut'] ?? '';
$date_fin = $_GET['date_fin'] ?? '';
$recherche = trim($_GET['recherche'] ?? '');

// ===== NIVEAUX DISPONIBLES =====
$stmt = $pdo->query("SELECT id_niveau, libelle FROM niveaux ORDER BY libelle");
$niveaux = $stmt->fetchAll();

// ===== ÉVALUATIONS CLASSIQUES VALIDÉES (PRIMAIRE / COLLÈGE / LYCÉE) =====
$query = "
    SELECT ev.*, c.libelle as classe, m.libelle as matiere, nv.libelle as niveau, nv.id_niveau,
           COALESCE(e.nom, 'N/A') as enseignant_nom, COALESCE(e.prenom, '') as enseignant_prenom,
           COUNT(DISTINCT nt.id_note) as nb_notes,
           ROUND(AVG(nt.note), 2) as moyenne_classe
    FROM evaluations ev
    JOIN classes c ON ev.id_classe = c.id_classe
    JOIN niveaux nv ON c.id_niveau = nv.id_niveau
    JOIN matieres m ON ev.id_matiere = m.id_matiere
    LEFT JOIN matieres_classes mc ON ev.id_classe = mc.id_classe AND ev.id_matiere = mc.id_matiere
    LEFT JOIN enseignants e ON mc.id_enseignant = e.id_enseignant
    LEFT JOIN notes nt ON ev.id_evaluation = nt.id_evaluation
    WHERE ev.statut = 'VALIDE'
";
$params = [];

if (!empty($cycle_filter)) {
    $query .= " AND nv.libelle LIKE ?";
    $params[] = "%$cycle_filter%";
}
if (!empty($niveau_filter)) {
    $query .= " AND nv.id_niveau = ?";
    $params[] = $niveau_filter;
}
if (!empty($date_debut)) {
    $query .= " AND DATE(ev.date_validation) >= ?";
    $params[] = $date_debut;
}
if (!empty($date_fin)) {
    $query .= " AND DATE(ev.date_validation) <= ?";
    $params[] = $date_fin;
}
if ($recherche !== '') {
    $query .= " AND (ev.libelle LIKE ? OR c.libelle LIKE ? OR m.libelle LIKE ? OR e.nom LIKE ? OR e.prenom LIKE ?)";
    $like = "%$recherche%";
    array_push($params, $like, $like, $like, $like, $like);
}

$query .= " GROUP BY ev.id_evaluation ORDER BY ev.date_validation DESC";

$stmt = $pdo->prepare($query);
$stmt->execute($params);
$evaluations_validees = $stmt->fetchAll();

// ===== GRILLES DE COMPÉTENCES VALIDÉES (CRÈCHE / PRÉSCOLAIRE) =====
$sqlPrescolaire = "
    SELECT
        ec.id_periode,
        c.id_classe,
        c.libelle AS classe_nom,
        n.libelle AS niveau_nom,
        n.id_niveau,
        p.libelle AS periode_nom,
        MAX(ec.date_soumission) AS date_soumission,
        COUNT(DISTINCT ec.id_eleve) AS total_eleves,
        COUNT(ec.id_eval_competence) AS total_notes
    FROM evaluations_competences ec
    JOIN inscriptions i ON ec.id_eleve = i.id_eleve
    JOIN classes c ON i.id_classe = c.id_classe
    JOIN niveaux n ON c.id_niveau = n.id_niveau
    JOIN periodes p ON ec.id_periode = p.id_periode
    WHERE ec.statut_validation = 'valide'
";
$paramsPrescolaire = [];

if (!empty($niveau_filter)) {
    $sqlPrescolaire .= " AND n.id_niveau = ?";
    $paramsPrescolaire[] = $niveau_filter;
}
if (!empty($cycle_filter) && !in_array($cycle_filter, ['CRÈCHE', 'PRÉSCOLAIRE'], true)) {
    // Le cycle demandé ne concerne pas ce bloc : on vide le résultat plus bas
    $paramsPrescolaire = null;
}
if ($paramsPrescolaire !== null) {
    if (!empty($date_debut)) {
        $sqlPrescolaire .= " AND DATE(ec.date_soumission) >= ?";
        $paramsPrescolaire[] = $date_debut;
    }
    if (!empty($date_fin)) {
        $sqlPrescolaire .= " AND DATE(ec.date_soumission) <= ?";
        $paramsPrescolaire[] = $date_fin;
    }
    if ($recherche !== '') {
        $sqlPrescolaire .= " AND (c.libelle LIKE ? OR p.libelle LIKE ?)";
        $like = "%$recherche%";
        array_push($paramsPrescolaire, $like, $like);
    }

    $sqlPrescolaire .= " GROUP BY ec.id_periode, c.id_classe ORDER BY date_soumission DESC";

    $stmtPrescolaire = $pdo->prepare($sqlPrescolaire);
    $stmtPrescolaire->execute($paramsPrescolaire);
    $competences_validees = $stmtPrescolaire->fetchAll();
} else {
    $competences_validees = [];
}

$total_valides = count($evaluations_validees) + count($competences_validees);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Historique des Validations - Directeur des Études</title>

    <link href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.0/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">

    <style>
        :root {
            --primary: #4A6CF7; --primary-light: #EBF4FF; --navy: #1A2A3A;
            --gray-light: #F8F9FA; --gray: #A0AEC0; --text-dark: #2D3748;
            --success: #48BB78; --danger: #FC8181; --warning: #F6AD55; --info: #63B3ED;
        }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Inter', sans-serif; background: var(--gray-light); min-height: 100vh; }
        .container-custom { max-width: 1400px; margin: 0 auto; padding: 24px; }
        .header { background: white; border-radius: 16px; padding: 24px; margin-bottom: 24px; box-shadow: 0 2px 10px rgba(0,0,0,0.04); }
        .card-custom { background: white; border-radius: 16px; padding: 24px; box-shadow: 0 2px 10px rgba(0,0,0,0.04); margin-bottom: 24px; }
        .back-link { display: inline-flex; align-items: center; gap: 8px; color: var(--gray); text-decoration: none; font-weight: 500; margin-bottom: 16px; }
        .back-link:hover { color: var(--primary); }
        .status-badge { padding: 6px 12px; border-radius: 20px; font-size: 0.75rem; font-weight: 600; text-transform: uppercase; }
        .status-badge.valide { background: #E6F7E6; color: var(--success); }
        .evaluation-card { border: 1px solid #e9ecef; border-radius: 12px; padding: 20px; margin-bottom: 16px; transition: all 0.3s ease; }
        .evaluation-card:hover { box-shadow: 0 4px 12px rgba(0,0,0,0.08); transform: translateY(-2px); }
        .btn-action { padding: 8px 16px; border-radius: 8px; font-size: 0.85rem; font-weight: 600; border: none; }
        .btn-info-custom { background: var(--info); color: white; }
        .btn-info-custom:hover { background: #4299E1; color: white; }
        .btn-primary-custom { background: var(--primary); color: white; }
        .btn-primary-custom:hover { background: #3B5998; color: white; }
        .btn-pdf-custom { background: var(--navy); color: white; }
        .btn-pdf-custom:hover { background: #0f1824; color: white; }
        .stats-row { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 16px; margin-bottom: 24px; }
        .stat-box { background: white; border-radius: 12px; padding: 20px; text-align: center; box-shadow: 0 2px 10px rgba(0,0,0,0.04); }
        .stat-box .value { font-size: 2rem; font-weight: 800; color: var(--navy); }
        .stat-box .label { font-size: 0.8rem; color: var(--gray); text-transform: uppercase; }
        .info-box { background: var(--primary-light); border-left: 4px solid var(--primary); padding: 16px; border-radius: 8px; margin-bottom: 24px; }
    </style>
</head>
<body>

<div class="container-custom">
    <div class="header">
        <a href="admin_directeur_etudes.php" class="back-link">
            <i class="fas fa-arrow-left"></i> Retour sur le tableau de bord
        </a>
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h4 style="color: var(--navy); font-weight: 700;">
                    <i class="fas fa-folder-open" style="color: var(--primary);"></i> Historique des Validations
                </h4>
                <p style="color: var(--gray); margin: 4px 0 0;">
                    Consultez et téléchargez en PDF les notes que vous avez validées
                </p>
            </div>
        </div>
    </div>

    <div class="info-box">
        <div style="font-weight: 600; color: var(--navy); margin-bottom: 4px;">
            <i class="fas fa-info-circle"></i> À propos de cet historique
        </div>
        <div style="font-size: 0.9rem; color: var(--text-dark);">
            Toutes les évaluations et grilles de compétences déjà validées restent enregistrées en base ;
            cette page permet simplement de les retrouver et d'en garder une trace en PDF.
        </div>
    </div>

    <div class="stats-row">
        <div class="stat-box">
            <div class="value"><?= $total_valides ?></div>
            <div class="label">Total validées</div>
        </div>
        <div class="stat-box">
            <div class="value" style="color: var(--primary);"><?= count($evaluations_validees) ?></div>
            <div class="label">Évaluations notées</div>
        </div>
        <div class="stat-box">
            <div class="value" style="color: #FF6B6B;"><?= count($competences_validees) ?></div>
            <div class="label">Grilles de compétences</div>
        </div>
    </div>

    <!-- Filtres -->
    <div class="card-custom">
        <h6 style="color: var(--navy); font-weight: 700; margin-bottom: 16px;">
            <i class="fas fa-filter" style="color: var(--primary);"></i> Filtres
        </h6>

        <form method="GET" class="row g-3">
            <div class="col-md-2">
                <label class="form-label">Cycle</label>
                <select name="cycle" class="form-select">
                    <option value="">Tous</option>
                    <option value="CRÈCHE" <?= $cycle_filter === 'CRÈCHE' ? 'selected' : '' ?>>Crèche</option>
                    <option value="PRÉSCOLAIRE" <?= $cycle_filter === 'PRÉSCOLAIRE' ? 'selected' : '' ?>>Préscolaire</option>
                    <option value="PRIMAIRE" <?= $cycle_filter === 'PRIMAIRE' ? 'selected' : '' ?>>Primaire</option>
                    <option value="COLLÈGE" <?= $cycle_filter === 'COLLÈGE' ? 'selected' : '' ?>>Collège</option>
                    <option value="LYCÉE" <?= $cycle_filter === 'LYCÉE' ? 'selected' : '' ?>>Lycée</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label">Niveau</label>
                <select name="niveau" class="form-select">
                    <option value="">Tous</option>
                    <?php foreach ($niveaux as $niv): ?>
                    <option value="<?= $niv['id_niveau'] ?>" <?= (string)$niveau_filter === (string)$niv['id_niveau'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($niv['libelle']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label">Validé depuis le</label>
                <input type="date" name="date_debut" class="form-control" value="<?= htmlspecialchars($date_debut) ?>">
            </div>
            <div class="col-md-2">
                <label class="form-label">Jusqu'au</label>
                <input type="date" name="date_fin" class="form-control" value="<?= htmlspecialchars($date_fin) ?>">
            </div>
            <div class="col-md-3">
                <label class="form-label">Recherche</label>
                <input type="text" name="recherche" class="form-control" placeholder="Classe, matière, enseignant..." value="<?= htmlspecialchars($recherche) ?>">
            </div>
            <div class="col-md-1 d-flex align-items-end">
                <button type="submit" class="btn btn-primary-custom w-100">
                    <i class="fas fa-search"></i>
                </button>
            </div>
        </form>
    </div>

    <!-- Grilles de compétences validées (Crèche / Préscolaire) -->
    <?php if (count($competences_validees) > 0): ?>
    <div class="card-custom">
        <h6 style="color: var(--navy); font-weight: 700; margin-bottom: 16px;">
            <i class="fas fa-child" style="color: #FF6B6B;"></i> Grilles de compétences validées
            <span class="badge bg-primary ms-2"><?= count($competences_validees) ?></span>
        </h6>

        <?php foreach ($competences_validees as $comp): ?>
        <div class="evaluation-card border-start border-4 border-warning">
            <div class="row align-items-center">
                <div class="col-md-8">
                    <div class="d-flex align-items-center gap-3 mb-2 flex-wrap">
                        <h6 style="color: var(--navy); font-weight: 700; margin: 0;">
                            Grille de compétences
                        </h6>
                        <span class="badge bg-warning text-dark"><i class="fas fa-child"></i> Préscolaire</span>
                        <span class="status-badge valide">Validée</span>
                    </div>
                    <div class="row g-2">
                        <div class="col-md-6">
                            <small style="color: var(--gray);">
                                <i class="fas fa-graduation-cap"></i>
                                <?= htmlspecialchars($comp['classe_nom']) ?> (<?= htmlspecialchars($comp['niveau_nom']) ?>)
                            </small>
                        </div>
                        <div class="col-md-6">
                            <small style="color: var(--gray);">
                                <i class="fas fa-calendar-alt"></i> Période :
                                <strong><?= htmlspecialchars($comp['periode_nom']) ?></strong>
                            </small>
                        </div>
                    </div>
                </div>
                <div class="col-md-4 text-end">
                    <div class="mb-2">
                        <small style="color: var(--gray);"><?= $comp['total_eleves'] ?> élève(s) évalué(s)</small>
                    </div>
                    <div class="d-flex gap-2 justify-content-end flex-wrap">
                        <a href="valider_notes_prescolaire.php?id_classe=<?= $comp['id_classe'] ?>&id_periode=<?= $comp['id_periode'] ?>"
                           class="btn btn-action btn-info-custom">
                            <i class="fas fa-eye"></i> Consulter
                        </a>
                        <a href="pdf_evaluation_validee.php?type=competences&id_classe=<?= $comp['id_classe'] ?>&id_periode=<?= $comp['id_periode'] ?>"
                           class="btn btn-action btn-pdf-custom" target="_blank">
                            <i class="fas fa-file-pdf"></i> PDF
                        </a>
                    </div>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <!-- Évaluations classiques validées -->
    <div class="card-custom">
        <h6 style="color: var(--navy); font-weight: 700; margin-bottom: 16px;">
            <i class="fas fa-list" style="color: var(--primary);"></i> Évaluations validées
            <span class="badge bg-secondary ms-2"><?= count($evaluations_validees) ?></span>
        </h6>

        <?php if (count($evaluations_validees) > 0): ?>
            <?php foreach ($evaluations_validees as $evaluation): ?>
            <div class="evaluation-card">
                <div class="row align-items-center">
                    <div class="col-md-8">
                        <div class="d-flex align-items-center gap-3 mb-2 flex-wrap">
                            <h6 style="color: var(--navy); font-weight: 700; margin: 0;">
                                <?= htmlspecialchars($evaluation['libelle']) ?>
                            </h6>
                            <span class="status-badge valide">Validée</span>
                        </div>
                        <div class="row g-2">
                            <div class="col-md-6">
                                <small style="color: var(--gray);">
                                    <i class="fas fa-graduation-cap"></i>
                                    <?= htmlspecialchars($evaluation['classe']) ?> (<?= htmlspecialchars($evaluation['niveau']) ?>)
                                </small>
                            </div>
                            <div class="col-md-6">
                                <small style="color: var(--gray);">
                                    <i class="fas fa-book"></i> <?= htmlspecialchars($evaluation['matiere']) ?>
                                </small>
                            </div>
                            <div class="col-md-6">
                                <small style="color: var(--gray);">
                                    <i class="fas fa-user"></i>
                                    <?= htmlspecialchars($evaluation['enseignant_prenom'] . ' ' . $evaluation['enseignant_nom']) ?>
                                </small>
                            </div>
                            <div class="col-md-6">
                                <small style="color: var(--gray);">
                                    <i class="fas fa-calendar-check"></i> Validée le
                                    <?= $evaluation['date_validation'] ? date('d/m/Y', strtotime($evaluation['date_validation'])) : '—' ?>
                                    par <strong><?= htmlspecialchars(getNomValidateur($pdo, $evaluation['valide_par'] !== null ? (int)$evaluation['valide_par'] : null)) ?></strong>
                                </small>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4 text-end">
                        <div class="mb-2">
                            <small style="color: var(--gray);">
                                <?= $evaluation['nb_notes'] ?> note(s) · Moyenne: <?= $evaluation['moyenne_classe'] ?? '--' ?>/20
                            </small>
                        </div>
                        <div class="d-flex gap-2 justify-content-end flex-wrap">
                            <a href="details_evaluation.php?id=<?= $evaluation['id_evaluation'] ?>" class="btn btn-action btn-info-custom">
                                <i class="fas fa-eye"></i> Détails
                            </a>
                            <a href="pdf_evaluation_validee.php?type=classique&id=<?= $evaluation['id_evaluation'] ?>" class="btn btn-action btn-pdf-custom" target="_blank">
                                <i class="fas fa-file-pdf"></i> PDF
                            </a>
                        </div>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="text-center py-4 text-muted">
                <i class="fas fa-clipboard-list" style="font-size: 3rem; color: var(--gray);"></i>
                <p class="mt-3 mb-0">Aucune évaluation validée trouvée pour ces filtres</p>
            </div>
        <?php endif; ?>
    </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.0/js/bootstrap.bundle.min.js"></script>
</body>
</html>
