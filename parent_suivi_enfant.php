<?php
// parent_suivi_enfant.php - Suivi scolaire et assiduité d'un enfant
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$parent_id = (int)($_SESSION['parent_id'] ?? $_SESSION['user_id']);

if ($parent_id <= 0 || ($type_utilisateur !== 'parent' && ($_SESSION['role_nom'] ?? '') !== 'PARENT')) {
    header('Location: acces_refuse.php');
    exit;
}

$stmt = $pdo->prepare('SELECT * FROM parents_tuteurs WHERE id_parent = ?');
$stmt->execute([$parent_id]);
$parent = $stmt->fetch();

if (!$parent) {
    header('Location: logout.php');
    exit;
}

// Seuls les enfants effectivement rattachés à ce parent sont sélectionnables.
$stmt = $pdo->prepare("
    SELECT e.id_eleve, e.nom, e.prenom, e.matricule,
           COALESCE(i.id_classe, e.id_classe) AS id_classe,
           c.libelle AS classe
    FROM eleves e
    JOIN eleves_parents ep ON ep.id_eleve = e.id_eleve
    LEFT JOIN inscriptions i ON i.id_eleve = e.id_eleve
        AND i.id_annee = (SELECT id_annee FROM annees_scolaires WHERE active = 1 LIMIT 1)
    LEFT JOIN classes c ON c.id_classe = COALESCE(i.id_classe, e.id_classe)
    WHERE ep.id_parent = ? AND e.statut = 'ACTIF'
    ORDER BY e.nom, e.prenom
");
$stmt->execute([$parent_id]);
$enfants = $stmt->fetchAll();

$selected_id = (int)($_GET['id_eleve'] ?? ($enfants[0]['id_eleve'] ?? 0));
$enfant = null;
foreach ($enfants as $candidate) {
    if ((int)$candidate['id_eleve'] === $selected_id) {
        $enfant = $candidate;
        break;
    }
}

$notes = [];
$presences = [];
$presence_stats = ['total' => 0, 'PRESENT' => 0, 'ABSENT' => 0, 'RETARD' => 0, 'ABSENT_JUSTIFIE' => 0];
$moyenne = null;

if ($enfant) {
    $selected_id = (int)$enfant['id_eleve'];

    try {
        $stmt = $pdo->prepare("
            SELECT n.note, ev.libelle AS evaluation, ev.date_evaluation,
                   m.libelle AS matiere
            FROM notes n
            JOIN evaluations ev ON ev.id_evaluation = n.id_evaluation
            LEFT JOIN matieres m ON m.id_matiere = ev.id_matiere
            WHERE n.id_eleve = ?
            ORDER BY ev.date_evaluation DESC
            LIMIT 30
        ");
        $stmt->execute([$selected_id]);
        $notes = $stmt->fetchAll();

        $stmt = $pdo->prepare("SELECT ROUND(AVG(note), 2) FROM notes WHERE id_eleve = ?");
        $stmt->execute([$selected_id]);
        $moyenne = $stmt->fetchColumn();
    } catch (PDOException $e) {
        error_log('Erreur suivi notes parent: ' . $e->getMessage());
    }

    try {
        $stmt = $pdo->prepare("
            SELECT p.date_jour, p.statut, p.motif, m.libelle AS matiere
            FROM presences_eleves p
            LEFT JOIN matieres m ON m.id_matiere = p.id_matiere
            WHERE p.id_eleve = ?
            ORDER BY p.date_jour DESC
            LIMIT 60
        ");
        $stmt->execute([$selected_id]);
        $presences = $stmt->fetchAll();

        foreach ($presences as $presence) {
            $statut = $presence['statut'];
            if (isset($presence_stats[$statut])) {
                $presence_stats[$statut]++;
            }
            $presence_stats['total']++;
        }
    } catch (PDOException $e) {
        error_log('Erreur suivi presences parent: ' . $e->getMessage());
    }
}

$presence_rate = $presence_stats['total'] > 0
    ? round(($presence_stats['PRESENT'] / $presence_stats['total']) * 100)
    : 0;

function statut_presence(string $statut): array {
    return match ($statut) {
        'PRESENT' => ['Présent', ['#DCFCE7', '#166534']],
        'ABSENT' => ['Absent', ['#FEE2E2', '#991B1B']],
        'RETARD' => ['Retard', ['#FEF3C7', '#92400E']],
        'ABSENT_JUSTIFIE' => ['Absent justifié', ['#DBEAFE', '#1E40AF']],
        default => [$statut, ['#F1F5F9', '#475569']],
    };
}

// Messages non lus
$stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE id_destinataire = ? AND lu = 0 AND type_destinataire = 'parent_tuteur'");
$stmt->execute([$parent_id]);
$non_lus = $stmt->fetch()['total'] ?? 0;
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Suivi de mon enfant - Centre Scolaire Henri Asnath</title>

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
                <a href="parent_dashboard.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
                </a>

                <p class="text-uppercase fw-bold mb-2 px-2 mt-4"
                   style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                    Mes enfants
                </p>
                <?php foreach($enfants as $candidate): ?>
                <a href="parent_suivi_enfant.php?id_eleve=<?= (int)$candidate['id_eleve'] ?>"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="<?= (int)$candidate['id_eleve'] === $selected_id ? 'background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37;' : 'color: rgba(255,255,255,0.65);' ?> font-size: 0.875rem;">
                    <i class="fas fa-user-graduate" style="width: 20px; text-align: center;"></i>
                    <?= htmlspecialchars($candidate['prenom']) ?>
                </a>
                <?php endforeach; ?>

                <a href="parent_bulletins.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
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

            <?php foreach($enfants as $candidate): ?>
            <a href="parent_suivi_enfant.php?id_eleve=<?= (int)$candidate['id_eleve'] ?>"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="<?= (int)$candidate['id_eleve'] === $selected_id ? 'background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37;' : 'color: rgba(255,255,255,0.65);' ?> font-size: 0.875rem;">
                <i class="fas fa-user-graduate" style="width: 20px; text-align: center;"></i>
                <?= htmlspecialchars($candidate['prenom']) ?>
            </a>
            <?php endforeach; ?>

            <a href="parent_bulletins.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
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
                            <i class="fas fa-chart-line me-2" style="color: #D4AF37;"></i>
                            Suivi scolaire
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-user-graduate me-1" style="color: #D4AF37;"></i>
                            <?= $enfant ? htmlspecialchars($enfant['prenom'] . ' ' . $enfant['nom']) : 'Aucun enfant sélectionné' ?>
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

            <?php if (!$enfant): ?>
                <div class="card border-0 rounded-4 shadow-sm mb-4">
                    <div class="card-body p-5 text-center">
                        <i class="fas fa-child" style="font-size: 3rem; color: #CBD5E1;"></i>
                        <h6 class="mt-3 fw-bold" style="color: #0A2540;">Aucun enfant scolarisé</h6>
                        <p class="text-secondary small mb-0">Aucun enfant n'est rattaché à votre compte.</p>
                    </div>
                </div>
            <?php else: ?>

                <!-- ===== SÉLECTION ENFANT + INFOS ===== -->
                <div class="card border-0 rounded-4 shadow-sm mb-4">
                    <div class="card-body p-4">
                        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
                            <div class="d-flex align-items-center gap-3">
                                <div class="d-flex align-items-center justify-content-center rounded-circle flex-shrink-0 fw-bold"
                                     style="width: 56px; height: 56px; background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 1.3rem; border: 1px solid rgba(212, 175, 55, 0.3);">
                                    <?= strtoupper(substr($enfant['prenom'], 0, 1) . substr($enfant['nom'], 0, 1)) ?>
                                </div>
                                <div>
                                    <h5 class="fw-bold mb-1" style="color: #0A2540; font-family: 'Playfair Display', serif;">
                                        <?= htmlspecialchars($enfant['prenom'] . ' ' . $enfant['nom']) ?>
                                    </h5>
                                    <div class="text-secondary small">
                                        <i class="fas fa-school me-1" style="color: #D4AF37;"></i>
                                        <?= htmlspecialchars($enfant['classe'] ?? 'Classe non définie') ?>
                                        <span class="mx-2">·</span>
                                        <i class="fas fa-id-card me-1" style="color: #D4AF37;"></i>
                                        <?= htmlspecialchars($enfant['matricule'] ?? '-') ?>
                                    </div>
                                </div>
                            </div>

                            <?php if (count($enfants) > 1): ?>
                            <form method="get" class="d-flex align-items-center gap-2">
                                <label for="id_eleve" class="form-label fw-semibold small mb-0" style="color: #0A2540;">
                                    Enfant suivi
                                </label>
                                <select class="form-select rounded-3 border-0 shadow-sm"
                                        style="padding: 10px 14px; background: #F8FAFC; min-width: 220px;"
                                        id="id_eleve" name="id_eleve" onchange="this.form.submit()">
                                    <?php foreach ($enfants as $candidate): ?>
                                    <option value="<?= (int)$candidate['id_eleve'] ?>" <?= (int)$candidate['id_eleve'] === $selected_id ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($candidate['prenom'] . ' ' . $candidate['nom']) ?>
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                            </form>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- ===== STATISTIQUES ===== -->
                <div class="row g-3 mb-4">
                    <div class="col-6 col-md-3">
                        <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                            <div class="d-flex justify-content-center mb-2">
                                <div class="d-flex align-items-center justify-content-center rounded-3"
                                     style="width: 48px; height: 48px; background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 1.3rem;">
                                    <i class="fas fa-star"></i>
                                </div>
                            </div>
                            <div class="fw-black" style="font-size: 1.65rem; color: #0A2540; letter-spacing: -0.5px;">
                                <?= $moyenne !== null ? number_format((float)$moyenne, 2) . '/20' : '--' ?>
                            </div>
                            <div class="small text-secondary fw-semibold">Moyenne générale</div>
                        </div>
                    </div>

                    <div class="col-6 col-md-3">
                        <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                            <div class="d-flex justify-content-center mb-2">
                                <div class="d-flex align-items-center justify-content-center rounded-3"
                                     style="width: 48px; height: 48px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.3rem;">
                                    <i class="fas fa-calendar-check"></i>
                                </div>
                            </div>
                            <div class="fw-black" style="font-size: 1.65rem; color: #059669; letter-spacing: -0.5px;">
                                <?= $presence_rate ?>%
                            </div>
                            <div class="small text-secondary fw-semibold">Taux de présence</div>
                        </div>
                    </div>

                    <div class="col-6 col-md-3">
                        <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                            <div class="d-flex justify-content-center mb-2">
                                <div class="d-flex align-items-center justify-content-center rounded-3"
                                     style="width: 48px; height: 48px; background: rgba(220, 38, 38, 0.12); color: #DC2626; font-size: 1.3rem;">
                                    <i class="fas fa-user-xmark"></i>
                                </div>
                            </div>
                            <div class="fw-black" style="font-size: 1.65rem; color: #DC2626; letter-spacing: -0.5px;">
                                <?= $presence_stats['ABSENT'] + $presence_stats['ABSENT_JUSTIFIE'] ?>
                            </div>
                            <div class="small text-secondary fw-semibold">Absences</div>
                        </div>
                    </div>

                    <div class="col-6 col-md-3">
                        <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                            <div class="d-flex justify-content-center mb-2">
                                <div class="d-flex align-items-center justify-content-center rounded-3"
                                     style="width: 48px; height: 48px; background: rgba(245, 158, 11, 0.12); color: #D97706; font-size: 1.3rem;">
                                    <i class="fas fa-clock"></i>
                                </div>
                            </div>
                            <div class="fw-black" style="font-size: 1.65rem; color: #D97706; letter-spacing: -0.5px;">
                                <?= $presence_stats['RETARD'] ?>
                            </div>
                            <div class="small text-secondary fw-semibold">Retards</div>
                        </div>
                    </div>
                </div>

                <!-- ===== NOTES & PRÉSENCES ===== -->
                <div class="row g-4 mb-4">
                    <!-- Dernières notes -->
                    <div class="col-lg-6">
                        <div class="card border-0 rounded-4 shadow-sm h-100">
                            <div class="card-body p-4">
                                <div class="d-flex justify-content-between align-items-center mb-3">
                                    <h6 class="fw-bold mb-0" style="color: #0A2540;">
                                        <i class="fas fa-book-open me-2" style="color: #D4AF37;"></i>
                                        Dernières notes
                                    </h6>
                                    <span class="badge rounded-pill fw-semibold"
                                          style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.7rem; padding: 5px 12px;">
                                        <?= count($notes) ?>
                                    </span>
                                </div>

                                <?php if ($notes): ?>
                                <div class="table-responsive">
                                    <table class="table table-hover align-middle mb-0">
                                        <thead>
                                            <tr>
                                                <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Évaluation</th>
                                                <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Matière</th>
                                                <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Note</th>
                                                <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Date</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($notes as $note): 
                                                $noteVal = (float)$note['note'];
                                                if ($noteVal >= 16) { $badgeColor = ['#DCFCE7', '#166534']; }
                                                elseif ($noteVal >= 12) { $badgeColor = ['#DBEAFE', '#1E40AF']; }
                                                elseif ($noteVal >= 10) { $badgeColor = ['#FEF3C7', '#92400E']; }
                                                else { $badgeColor = ['#FEE2E2', '#991B1B']; }
                                            ?>
                                            <tr>
                                                <td class="small" style="color: #0A2540;"><?= htmlspecialchars($note['evaluation'] ?? '-') ?></td>
                                                <td class="small text-secondary"><?= htmlspecialchars($note['matiere'] ?? '-') ?></td>
                                                <td>
                                                    <span class="badge rounded-pill fw-semibold"
                                                          style="background: <?= $badgeColor[0] ?>; color: <?= $badgeColor[1] ?>; font-size: 0.7rem; padding: 5px 12px;">
                                                        <?= number_format($noteVal, 2) ?>/20
                                                    </span>
                                                </td>
                                                <td class="small text-secondary">
                                                    <?= !empty($note['date_evaluation']) ? date('d/m/Y', strtotime($note['date_evaluation'])) : '-' ?>
                                                </td>
                                            </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                                <?php else: ?>
                                <div class="text-center py-4 text-secondary">
                                    <i class="fas fa-clipboard-list" style="font-size: 2rem; color: #CBD5E1;"></i>
                                    <p class="mt-2 mb-0 small fw-semibold">Aucune note disponible</p>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <!-- Présences récentes -->
                    <div class="col-lg-6">
                        <div class="card border-0 rounded-4 shadow-sm h-100">
                            <div class="card-body p-4">
                                <div class="d-flex justify-content-between align-items-center mb-3">
                                    <h6 class="fw-bold mb-0" style="color: #0A2540;">
                                        <i class="fas fa-calendar-days me-2" style="color: #D4AF37;"></i>
                                        Présences récentes
                                    </h6>
                                    <span class="badge rounded-pill fw-semibold"
                                          style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.7rem; padding: 5px 12px;">
                                        <?= count($presences) ?>
                                    </span>
                                </div>

                                <?php if ($presences): ?>
                                <div class="table-responsive">
                                    <table class="table table-hover align-middle mb-0">
                                        <thead>
                                            <tr>
                                                <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Date</th>
                                                <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Matière</th>
                                                <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Statut</th>
                                                <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Motif</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($presences as $presence): 
                                                [$label, $colors] = statut_presence($presence['statut']);
                                            ?>
                                            <tr>
                                                <td class="small" style="color: #0A2540;">
                                                    <?= date('d/m/Y', strtotime($presence['date_jour'])) ?>
                                                </td>
                                                <td class="small text-secondary"><?= htmlspecialchars($presence['matiere'] ?? '-') ?></td>
                                                <td>
                                                    <span class="badge rounded-pill fw-semibold"
                                                          style="background: <?= $colors[0] ?>; color: <?= $colors[1] ?>; font-size: 0.7rem; padding: 5px 12px;">
                                                        <?= htmlspecialchars($label) ?>
                                                    </span>
                                                </td>
                                                <td class="small text-secondary"><?= htmlspecialchars($presence['motif'] ?? '-') ?></td>
                                            </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                                <?php else: ?>
                                <div class="text-center py-4 text-secondary">
                                    <i class="fas fa-calendar-xmark" style="font-size: 2rem; color: #CBD5E1;"></i>
                                    <p class="mt-2 mb-0 small fw-semibold">Aucune présence enregistrée</p>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>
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

</body>
</html>