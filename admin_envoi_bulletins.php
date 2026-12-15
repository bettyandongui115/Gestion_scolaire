<?php
// admin_envoi_bulletins.php - Envoi des bulletins aux parents (DG/DGA)
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';
require_once 'bulletins_fonctions.php';

// ===== VÉRIFICATION DES AUTORISATIONS =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';
$user_id = (int)$_SESSION['user_id'];

$acces_autorise = false;
$roles_autorises = ['DG', 'DGA']; // Seul DG/DGA peut envoyer les bulletins après validation

if ($type_utilisateur == 'utilisateur') {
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
        $_SESSION['role_nom'] = $role_nom;
    }
} elseif ($type_utilisateur == 'personnel') {
    $stmt = $pdo->prepare("
        SELECT p.*, r.nom_role 
        FROM personnel_administratif p
        LEFT JOIN roles r ON p.id_role = r.id_role
        WHERE p.id_personnel = ? AND p.actif = 1
    ");
    $stmt->execute([$user_id]);
    $personnel = $stmt->fetch();

    if ($personnel && in_array($personnel['nom_role'], $roles_autorises, true)) {
        $acces_autorise = true;
        $role_nom = $personnel['nom_role'];
        $_SESSION['role_nom'] = $role_nom;
        $_SESSION['nom'] = $personnel['nom'];
        $_SESSION['prenom'] = $personnel['prenom'];
    }
}

if (!$acces_autorise) {
    header('Location: acces_refuse.php');
    exit;
}

// ===== RÉCUPÉRATION DE L'ANNÉE ACTIVE =====
$stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1 LIMIT 1");
$annee_active = $stmt->fetch();

if (!$annee_active) {
    die("Aucune année scolaire active.");
}

$id_annee = (int)$annee_active['id_annee'];

/**
 * Construit, pour une classe + un type de bulletin donnés, la liste des élèves
 * avec, pour chacun, chaque bulletin (un par mois pour le mensuel, un par
 * trimestre pour le trimestriel, etc.) libellé avec sa période, et pour
 * chaque bulletin la liste de ses parents avec statut de paiement et d'envoi.
 */
function chargerElevesEtParents(PDO $pdo, int $id_classe, string $type_periode, int $id_annee): array
{
    $stmt = $pdo->prepare("
        SELECT b.id_bulletin, b.id_eleve, e.nom AS eleve_nom, e.prenom AS eleve_prenom,
               e.matricule, c.libelle AS classe_libelle,
               p.libelle AS periode_libelle, p.date_debut AS periode_debut,
               bv.statut_validation
        FROM bulletins b
        JOIN eleves e ON e.id_eleve = b.id_eleve
        JOIN inscriptions i ON i.id_eleve = e.id_eleve
        JOIN classes c ON c.id_classe = i.id_classe
        LEFT JOIN periodes p ON p.id_periode = b.id_periode
        LEFT JOIN bulletin_validation bv ON bv.id_bulletin = b.id_bulletin
        WHERE i.id_classe = ? AND i.id_annee = ?
        AND b.type_bulletin = ?
        AND e.statut = 'ACTIF'
        AND bv.statut_validation = 'VALIDE'
        ORDER BY e.nom, e.prenom, p.date_debut ASC, b.id_bulletin ASC
    ");
    $stmt->execute([$id_classe, $id_annee, $type_periode]);
    $bulletins = $stmt->fetchAll();

    $stmtLecture = $pdo->prepare("
        SELECT id_lecture, confirme, date_confirmation, date_envoi
        FROM bulletin_lecture
        WHERE id_bulletin = ? AND id_parent = ?
    ");
    $stmtParent = $pdo->prepare("SELECT * FROM parents_tuteurs WHERE id_parent = ?");

    $elevesParId = [];
    $totalParents = 0;
    $totalAJour = 0;
    $totalEnvoyes = 0;
    $totalBulletins = 0;

    foreach ($bulletins as $bulletin) {
        $id_eleve = (int)$bulletin['id_eleve'];

        if (!isset($elevesParId[$id_eleve])) {
            $elevesParId[$id_eleve] = [
                'id_eleve' => $id_eleve,
                'nom' => $bulletin['eleve_nom'],
                'prenom' => $bulletin['eleve_prenom'],
                'matricule' => $bulletin['matricule'],
                'classe' => $bulletin['classe_libelle'],
                'bulletins' => [],
            ];
        }

        $ids_parents = getParentsDeEleve($pdo, $id_eleve);
        $parents = [];

        foreach ($ids_parents as $id_parent) {
            $stmtParent->execute([$id_parent]);
            $parent = $stmtParent->fetch();
            if (!$parent) {
                continue;
            }

            $paiement_status = verifierPaiementsParent($pdo, $id_parent, $id_annee);

            $stmtLecture->execute([$bulletin['id_bulletin'], $id_parent]);
            $lecture = $stmtLecture->fetch();

            $a_jour = (bool)$paiement_status['a_jour'];
            $deja_envoye = $lecture && !empty($lecture['date_envoi']);
            $confirme = $lecture && !empty($lecture['confirme']);

            $totalParents++;
            if ($a_jour) $totalAJour++;
            if ($deja_envoye) $totalEnvoyes++;

            $parents[] = [
                'id_parent' => (int)$id_parent,
                'nom' => $parent['nom'],
                'prenom' => $parent['prenom'],
                'telephone' => $parent['telephone'] ?? '',
                'a_jour' => $a_jour,
                'motif_retard' => $paiement_status['motif'] ?? null,
                'accuse_existe' => (bool)$lecture,
                'deja_envoye' => $deja_envoye,
                'date_envoi' => $lecture['date_envoi'] ?? null,
                'confirme' => $confirme,
            ];
        }

        $totalBulletins++;
        $elevesParId[$id_eleve]['bulletins'][] = [
            'id_bulletin' => (int)$bulletin['id_bulletin'],
            'periode_libelle' => $bulletin['periode_libelle'] ?: null,
            'parents' => $parents,
        ];
    }

    return [
        'eleves' => array_values($elevesParId),
        'stats' => [
            'nb_eleves' => count($elevesParId),
            'nb_bulletins' => $totalBulletins,
            'nb_parents' => $totalParents,
            'nb_a_jour' => $totalAJour,
            'nb_envoyes' => $totalEnvoyes,
        ],
    ];
}

// ===== ACTION AJAX : Charger élèves + parents pour une classe/période =====
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'get_eleves_parents') {
    header('Content-Type: application/json');

    $id_classe = (int)($_POST['id_classe'] ?? 0);
    $type_periode = trim($_POST['type_periode'] ?? '');

    if ($id_classe <= 0 || $type_periode === '') {
        echo json_encode(['ok' => false, 'erreur' => 'Veuillez sélectionner une classe et un type de bulletin.']);
        exit;
    }

    try {
        $resultat = chargerElevesEtParents($pdo, $id_classe, $type_periode, $id_annee);
        echo json_encode(['ok' => true] + $resultat);
    } catch (Exception $e) {
        echo json_encode(['ok' => false, 'erreur' => "Erreur lors du chargement : " . $e->getMessage()]);
    }
    exit;
}

// ===== ACTION AJAX : Envoyer un lot de bulletins (un ou plusieurs couples bulletin/parent) =====
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'envoyer_lot') {
    header('Content-Type: application/json');

    $items_raw = $_POST['items'] ?? '';
    $items = json_decode($items_raw, true);

    if (!is_array($items) || empty($items)) {
        echo json_encode(['ok' => false, 'erreur' => 'Aucun destinataire sélectionné.']);
        exit;
    }

    $stmtLecture = $pdo->prepare("
        SELECT id_lecture, date_envoi FROM bulletin_lecture
        WHERE id_bulletin = ? AND id_parent = ?
    ");
    $stmtMaj = $pdo->prepare("
        UPDATE bulletin_lecture SET date_envoi = NOW()
        WHERE id_lecture = ?
    ");

    $envoyes = 0;
    $deja_envoyes = 0;
    $bloques = 0;
    $introuvables = 0;

    try {
        $pdo->beginTransaction();

        foreach ($items as $item) {
            $id_bulletin = (int)($item['id_bulletin'] ?? 0);
            $id_parent = (int)($item['id_parent'] ?? 0);

            if ($id_bulletin <= 0 || $id_parent <= 0) {
                continue;
            }

            // Sécurité serveur : on revérifie le statut de paiement avant tout envoi
            $paiement_status = verifierPaiementsParent($pdo, $id_parent, $id_annee);
            if (!$paiement_status['a_jour']) {
                $bloques++;
                continue;
            }

            $stmtLecture->execute([$id_bulletin, $id_parent]);
            $lecture = $stmtLecture->fetch();

            if (!$lecture) {
                $introuvables++;
                continue;
            }

            if (!empty($lecture['date_envoi'])) {
                $deja_envoyes++;
                continue;
            }

            $stmtMaj->execute([$lecture['id_lecture']]);
            $envoyes++;
        }

        $pdo->commit();

        $message = "$envoyes bulletin(s) envoyé(s).";
        if ($deja_envoyes > 0) $message .= " $deja_envoyes déjà envoyé(s) (ignoré(s)).";
        if ($bloques > 0) $message .= " $bloques bloqué(s) (paiement non à jour).";
        if ($introuvables > 0) $message .= " $introuvables accusé(s) de lecture introuvable(s).";

        echo json_encode([
            'ok' => true,
            'message' => $message,
            'envoyes' => $envoyes,
            'deja_envoyes' => $deja_envoyes,
            'bloques' => $bloques,
            'introuvables' => $introuvables,
        ]);
    } catch (Exception $e) {
        $pdo->rollBack();
        echo json_encode(['ok' => false, 'erreur' => "Erreur lors de l'envoi : " . $e->getMessage()]);
    }
    exit;
}

// ===== DONNÉES INITIALES DE LA PAGE =====

// Classes disponibles
$stmt = $pdo->query("
    SELECT c.id_classe, c.libelle, n.libelle as niveau
    FROM classes c
    JOIN niveaux n ON n.id_niveau = c.id_niveau
    ORDER BY n.libelle, c.libelle
");
$classes = $stmt->fetchAll();

// Types de périodes disponibles
$stmt = $pdo->prepare("
    SELECT DISTINCT type_bulletin 
    FROM bulletins b
    JOIN inscriptions i ON i.id_eleve = b.id_eleve
    WHERE i.id_annee = ?
    ORDER BY type_bulletin
");
$stmt->execute([$id_annee]);
$types_periodes = $stmt->fetchAll(PDO::FETCH_COLUMN);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Envoi des Bulletins - DG/DGA</title>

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
                    <?= strtoupper(substr($_SESSION['prenom'] ?? 'A', 0, 1) . substr($_SESSION['nom'] ?? 'U', 0, 1)) ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= htmlspecialchars(($_SESSION['prenom'] ?? '') . ' ' . ($_SESSION['nom'] ?? 'Utilisateur')) ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        <?= htmlspecialchars(str_replace('_', ' ', $role_nom ?: 'DG/DGA')) ?>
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
                            <i class="fas fa-paper-plane me-2" style="color: #D4AF37;"></i>
                            Envoi des Bulletins
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-info-circle me-1" style="color: #D4AF37;"></i>
                            Envoyez les bulletins aux parents qui sont à jour sur leurs paiements
                        </p>
                    </div>
                </div>

                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <span class="badge rounded-pill fw-semibold"
                          style="background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 0.75rem; padding: 8px 16px;">
                        <i class="fas fa-calendar-alt me-1"></i>
                        <?= htmlspecialchars($annee_active['libelle']) ?>
                    </span>
                    <a href="logout.php" class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(220, 38, 38, 0.08); color: #DC2626; border: 1px solid rgba(220, 38, 38, 0.15); padding: 8px 18px;">
                        <i class="fas fa-sign-out-alt me-1"></i> Déconnexion
                    </a>
                </div>
            </div>

            <!-- ===== INFO BOX ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4"
                 style="background: #FFF9E6; border-left: 4px solid #D4AF37 !important;">
                <div class="card-body p-4">
                    <div class="fw-bold mb-2" style="color: #0A2540;">
                        <i class="fas fa-info-circle me-1" style="color: #D4AF37;"></i> Règles d'envoi
                    </div>
                    <div class="small" style="color: #475569;">
                        Les bulletins ne sont envoyés qu'aux parents qui sont à jour sur les paiements mensuels d'écolage
                        et <strong>uniquement après validation par le DG/DGA</strong>.
                        Pour un type <strong>mensuel</strong>, chaque bulletin est identifié par son mois ; pour un type
                        <strong>trimestriel</strong>, par son trimestre. Pour le primaire, le préscolaire et la crèche, les bulletins
                        contiennent désormais des cases à cocher "LUE PARENTS" au lieu de signatures.
                    </div>
                </div>
            </div>

            <!-- ===== SÉLECTION ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                        <i class="fas fa-filter me-2" style="color: #D4AF37;"></i> Sélection
                    </h6>

                    <div class="row g-3">
                        <div class="col-md-5">
                            <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                                Classe <span class="text-danger">*</span>
                            </label>
                            <select id="selectClasse" class="form-select rounded-3 border-0 shadow-sm"
                                    style="padding: 10px 14px; background: #F8FAFC;">
                                <option value="">-- Sélectionner une classe --</option>
                                <?php foreach ($classes as $classe): ?>
                                <option value="<?= (int)$classe['id_classe'] ?>">
                                    <?= htmlspecialchars($classe['libelle']) ?> (<?= htmlspecialchars($classe['niveau']) ?>)
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-5">
                            <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                                Type de bulletin <span class="text-danger">*</span>
                            </label>
                            <select id="selectPeriode" class="form-select rounded-3 border-0 shadow-sm"
                                    style="padding: 10px 14px; background: #F8FAFC;">
                                <option value="">-- Sélectionner --</option>
                                <?php foreach ($types_periodes as $type): ?>
                                <option value="<?= htmlspecialchars($type) ?>"><?= htmlspecialchars($type) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2 d-flex align-items-end">
                            <button type="button" id="btnCharger" class="btn w-100 rounded-3 fw-semibold text-white"
                                    style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); border: none; padding: 10px 14px;">
                                <i class="fas fa-search me-1"></i> Afficher
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ===== RÉSULTATS ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4" id="cardResultats" style="display:none;">
                <div class="card-body p-4">

                    <!-- Statistiques -->
                    <div class="row g-3 mb-4" id="statsRow"></div>

                    <!-- Toolbar -->
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-3 pb-3 border-bottom">
                        <div class="d-flex align-items-center gap-2">
                            <input type="checkbox" id="checkAll" class="form-check-input"
                                   style="width: 18px; height: 18px; cursor: pointer;">
                            <label for="checkAll" class="fw-semibold small mb-0" style="cursor: pointer;">
                                Sélectionner tous les parents à jour
                            </label>
                        </div>
                        <button type="button" id="btnEnvoyerSelection" class="btn btn-sm rounded-pill fw-semibold text-white"
                                style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); border: none; padding: 8px 20px;" disabled>
                            <i class="fas fa-paper-plane me-1"></i> Envoyer la sélection (<span id="nbSelection">0</span>)
                        </button>
                    </div>

                    <!-- Tableau -->
                    <div class="table-responsive" style="max-height: 560px; overflow-y: auto; border: 1px solid #E2E8F0; border-radius: 12px;">
                        <table class="table table-hover align-middle mb-0">
                            <thead style="position: sticky; top: 0; z-index: 10;">
                                <tr>
                                    <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none; width: 36px;"></th>
                                    <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none;">Élève</th>
                                    <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none;">Période</th>
                                    <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none;">Parent</th>
                                    <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none;">Paiement</th>
                                    <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none;">Statut envoi</th>
                                    <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none; width: 110px;">Action</th>
                                </tr>
                            </thead>
                            <tbody id="tbodyResultats"></tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div class="card border-0 rounded-4 shadow-sm mb-4" id="cardVide">
                <div class="card-body p-5 text-center">
                    <i class="fas fa-hand-pointer" style="font-size: 3rem; color: #CBD5E1;"></i>
                    <h6 class="mt-3 fw-bold" style="color: #0A2540;">Aucune sélection</h6>
                    <p class="text-secondary small mb-0">
                        Sélectionnez une classe et un type de bulletin, puis cliquez sur « Afficher » pour voir la liste des élèves et de leurs parents.
                    </p>
                </div>
            </div>

            <!-- ===== FOOTER ===== -->
            <div class="text-center text-secondary py-4 mt-4 border-top">
                <small>&copy; <?= date('Y') ?> Centre Scolaire Henri Asnath — Tous droits réservés</small>
            </div>

        </div>
    </main>
</div>

<!-- ===== TOASTS ===== -->
<div class="position-fixed top-0 end-0 p-3" id="toastContainer" style="z-index: 2000; display: flex; flex-direction: column; gap: 10px;"></div>

<!-- ===== BOOTSTRAP JS ===== -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
const selectClasse = document.getElementById('selectClasse');
const selectPeriode = document.getElementById('selectPeriode');
const btnCharger = document.getElementById('btnCharger');
const cardResultats = document.getElementById('cardResultats');
const cardVide = document.getElementById('cardVide');
const tbodyResultats = document.getElementById('tbodyResultats');
const statsRow = document.getElementById('statsRow');
const checkAll = document.getElementById('checkAll');
const btnEnvoyerSelection = document.getElementById('btnEnvoyerSelection');
const nbSelection = document.getElementById('nbSelection');

function showToast(message, isError = false) {
    const container = document.getElementById('toastContainer');
    const toast = document.createElement('div');
    toast.className = 'shadow-sm';
    toast.style.cssText = `
        background: white; border-radius: 12px; padding: 14px 18px;
        min-width: 280px; border-left: 4px solid ${isError ? '#DC2626' : '#10B981'};
        animation: slideIn .2s ease-out;
    `;
    toast.innerHTML = `
        <div style="font-weight:600; color:${isError ? '#DC2626' : '#10B981'};">
            <i class="fas ${isError ? 'fa-exclamation-circle' : 'fa-check-circle'}"></i>
            ${isError ? 'Erreur' : 'Succès'}
        </div>
        <div style="font-size:.88rem; margin-top:4px; color:#1e293b;">${message}</div>
    `;
    container.appendChild(toast);
    setTimeout(() => toast.remove(), 5000);
}

function badgePaiement(parent) {
    return parent.a_jour
        ? `<span class="badge rounded-pill fw-semibold" style="background:#DCFCE7; color:#166534; font-size:0.7rem; padding:5px 12px;">
              <i class="fas fa-check me-1"></i> À jour
           </span>`
        : `<span class="badge rounded-pill fw-semibold" style="background:#FEE2E2; color:#991B1B; font-size:0.7rem; padding:5px 12px;">
              <i class="fas fa-times me-1"></i> Non à jour
           </span>`;
}

function badgeEnvoi(parent) {
    if (parent.deja_envoye) {
        let extra = parent.confirme ? ' · lu par le parent' : ' · en attente de lecture';
        return `<span class="badge rounded-pill fw-semibold" style="background:#DBEAFE; color:#1E40AF; font-size:0.7rem; padding:5px 12px;">
                  <i class="fas fa-paper-plane me-1"></i> Envoyé${extra}
                </span>`;
    }
    if (!parent.accuse_existe) {
        return `<span class="badge rounded-pill fw-semibold" style="background:#F1F5F9; color:#64748B; font-size:0.7rem; padding:5px 12px;">
                  <i class="fas fa-minus me-1"></i> Non généré
                </span>`;
    }
    return `<span class="badge rounded-pill fw-semibold" style="background:#F1F5F9; color:#64748B; font-size:0.7rem; padding:5px 12px;">
              <i class="fas fa-clock me-1"></i> Non envoyé
            </span>`;
}

function renderResultats(data) {
    const { eleves, stats } = data;

    statsRow.innerHTML = `
        <div class="col-6 col-md-3 col-lg">
            <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="background:#F8FAFC;">
                <div class="fw-black" style="font-size:1.6rem; color:#0A2540;">${stats.nb_eleves}</div>
                <div class="small text-secondary fw-semibold text-uppercase" style="font-size:0.7rem;">Élève(s)</div>
            </div>
        </div>
        <div class="col-6 col-md-3 col-lg">
            <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="background:#F8FAFC;">
                <div class="fw-black" style="font-size:1.6rem; color:#0A2540;">${stats.nb_bulletins}</div>
                <div class="small text-secondary fw-semibold text-uppercase" style="font-size:0.7rem;">Bulletin(s)</div>
            </div>
        </div>
        <div class="col-6 col-md-3 col-lg">
            <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="background:#F8FAFC;">
                <div class="fw-black" style="font-size:1.6rem; color:#0A2540;">${stats.nb_parents}</div>
                <div class="small text-secondary fw-semibold text-uppercase" style="font-size:0.7rem;">Ligne(s) parent</div>
            </div>
        </div>
        <div class="col-6 col-md-3 col-lg">
            <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="background:#DCFCE7;">
                <div class="fw-black" style="font-size:1.6rem; color:#166534;">${stats.nb_a_jour}</div>
                <div class="small fw-semibold text-uppercase" style="font-size:0.7rem; color:#166534;">À jour paiement</div>
            </div>
        </div>
        <div class="col-6 col-md-3 col-lg">
            <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="background:#F8FAFC;">
                <div class="fw-black" style="font-size:1.6rem; color:#0A2540;">${stats.nb_envoyes}</div>
                <div class="small text-secondary fw-semibold text-uppercase" style="font-size:0.7rem;">Déjà envoyé(s)</div>
            </div>
        </div>
    `;

    tbodyResultats.innerHTML = '';

    if (eleves.length === 0) {
        tbodyResultats.innerHTML = `<tr><td colspan="7" class="text-center text-secondary py-4 small fw-semibold">
            Aucun bulletin trouvé pour cette classe et ce type de période.</td></tr>`;
        cardResultats.style.display = 'block';
        cardVide.style.display = 'none';
        checkAll.checked = false;
        updateSelectionCount();
        return;
    }

    eleves.forEach(eleve => {
        let firstRowOfEleve = true;

        if (eleve.bulletins.length === 0) {
            const tr = document.createElement('tr');
            tr.innerHTML = `
                <td></td>
                <td>
                    <div class="fw-bold" style="color:#0A2540;">${eleve.prenom} ${eleve.nom}</div>
                    <div class="small text-secondary">${eleve.matricule} · ${eleve.classe}</div>
                </td>
                <td colspan="5" class="text-secondary small fst-italic">Aucun bulletin pour cette période</td>
            `;
            tbodyResultats.appendChild(tr);
            return;
        }

        eleve.bulletins.forEach(bulletin => {
            let firstRowOfBulletin = true;
            const periodeLabel = bulletin.periode_libelle
                ? `<span class="badge rounded-pill fw-semibold" style="background:#DBEAFE; color:#1E40AF; font-size:0.7rem; padding:5px 12px;">
                       <i class="fas fa-calendar-day me-1"></i> ${bulletin.periode_libelle}
                   </span>`
                : `<span class="text-secondary small">—</span>`;

            if (bulletin.parents.length === 0) {
                const tr = document.createElement('tr');
                tr.innerHTML = `
                    <td></td>
                    <td>${firstRowOfEleve ? `<div class="fw-bold" style="color:#0A2540;">${eleve.prenom} ${eleve.nom}</div>
                        <div class="small text-secondary">${eleve.matricule} · ${eleve.classe}</div>` : ''}</td>
                    <td>${periodeLabel}</td>
                    <td colspan="4" class="text-secondary small fst-italic">
                        <i class="fas fa-user-slash me-1"></i> Aucun parent/tuteur rattaché
                    </td>
                `;
                tbodyResultats.appendChild(tr);
                firstRowOfEleve = false;
                return;
            }

            bulletin.parents.forEach(parent => {
                const tr = document.createElement('tr');
                if (firstRowOfEleve) tr.style.borderTop = '2px solid #E2E8F0';

                const canSend = parent.a_jour && parent.accuse_existe && !parent.deja_envoye;

                tr.innerHTML = `
                    <td>
                        ${canSend ? `<input type="checkbox" class="form-check-input chk-parent"
                            style="width:18px; height:18px; cursor:pointer;"
                            data-bulletin="${bulletin.id_bulletin}" data-parent="${parent.id_parent}">` : ''}
                    </td>
                    <td>
                        ${firstRowOfEleve ? `<div class="fw-bold" style="color:#0A2540;">${eleve.prenom} ${eleve.nom}</div>
                            <div class="small text-secondary">${eleve.matricule} · ${eleve.classe}</div>` : ''}
                    </td>
                    <td>${firstRowOfBulletin ? periodeLabel : ''}</td>
                    <td>
                        <div class="fw-semibold" style="color:#0A2540;">${parent.prenom} ${parent.nom}</div>
                        <div class="small text-secondary">
                            ${parent.telephone ? '<i class="fas fa-phone me-1"></i>' + parent.telephone : 'Téléphone non renseigné'}
                        </div>
                    </td>
                    <td>${badgePaiement(parent)}</td>
                    <td>${badgeEnvoi(parent)}</td>
                    <td>
                        ${canSend
                            ? `<button class="btn btn-sm rounded-pill fw-semibold text-white btn-envoyer-unitaire"
                                style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); border: none; padding: 5px 12px; font-size: 0.75rem;"
                                data-bulletin="${bulletin.id_bulletin}" data-parent="${parent.id_parent}">
                                <i class="fas fa-paper-plane me-1"></i> Envoyer
                              </button>`
                            : ''}
                    </td>
                `;
                tbodyResultats.appendChild(tr);
                firstRowOfEleve = false;
                firstRowOfBulletin = false;
            });
        });
    });

    cardResultats.style.display = 'block';
    cardVide.style.display = 'none';
    checkAll.checked = false;
    updateSelectionCount();
}

function updateSelectionCount() {
    const checked = document.querySelectorAll('.chk-parent:checked').length;
    nbSelection.textContent = checked;
    btnEnvoyerSelection.disabled = checked === 0;
}

async function chargerListe() {
    const id_classe = selectClasse.value;
    const type_periode = selectPeriode.value;

    if (!id_classe || !type_periode) {
        showToast('Veuillez sélectionner une classe et un type de bulletin.', true);
        return;
    }

    cardVide.style.display = 'block';
    cardVide.innerHTML = `<div class="card-body p-5 text-center">
        <i class="fas fa-spinner fa-spin" style="font-size: 2.5rem; color: #D4AF37;"></i>
        <p class="text-secondary small mt-3 mb-0">Chargement de la liste des élèves et parents…</p>
    </div>`;
    cardResultats.style.display = 'none';

    try {
        const res = await fetch(window.location.href, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams({ action: 'get_eleves_parents', id_classe, type_periode })
        });
        const data = await res.json();

        if (!data.ok) {
            showToast(data.erreur || "Erreur lors du chargement.", true);
            cardVide.innerHTML = `<div class="card-body p-5 text-center">
                <i class="fas fa-exclamation-triangle" style="font-size: 2.5rem; color: #DC2626;"></i>
                <p class="text-secondary small mt-3 mb-0">${data.erreur || "Erreur lors du chargement."}</p>
            </div>`;
            return;
        }

        renderResultats(data);
    } catch (e) {
        showToast("Erreur réseau lors du chargement.", true);
        cardVide.innerHTML = `<div class="card-body p-5 text-center">
            <i class="fas fa-exclamation-triangle" style="font-size: 2.5rem; color: #DC2626;"></i>
            <p class="text-secondary small mt-3 mb-0">Erreur réseau lors du chargement.</p>
        </div>`;
    }
}

async function envoyerItems(items, btnDeclencheur) {
    if (btnDeclencheur) {
        btnDeclencheur.disabled = true;
        btnDeclencheur.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Envoi…';
    }

    try {
        const res = await fetch(window.location.href, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams({ action: 'envoyer_lot', items: JSON.stringify(items) })
        });
        const data = await res.json();

        if (!data.ok) {
            showToast(data.erreur || "Erreur lors de l'envoi.", true);
            return;
        }

        showToast(data.message);
        chargerListe(); // rafraîchit la liste avec les nouveaux statuts
    } catch (e) {
        showToast("Erreur réseau lors de l'envoi.", true);
    }
}

btnCharger.addEventListener('click', chargerListe);
selectClasse.addEventListener('change', () => { if (selectPeriode.value) chargerListe(); });
selectPeriode.addEventListener('change', () => { if (selectClasse.value) chargerListe(); });

checkAll.addEventListener('change', () => {
    document.querySelectorAll('.chk-parent').forEach(chk => chk.checked = checkAll.checked);
    updateSelectionCount();
});

tbodyResultats.addEventListener('change', (e) => {
    if (e.target.classList.contains('chk-parent')) updateSelectionCount();
});

tbodyResultats.addEventListener('click', (e) => {
    const btn = e.target.closest('.btn-envoyer-unitaire');
    if (!btn) return;
    const id_bulletin = btn.dataset.bulletin;
    const id_parent = btn.dataset.parent;
    if (!confirm('Envoyer ce bulletin à ce parent ?')) return;
    envoyerItems([{ id_bulletin, id_parent }], btn);
});

btnEnvoyerSelection.addEventListener('click', () => {
    const items = Array.from(document.querySelectorAll('.chk-parent:checked')).map(chk => ({
        id_bulletin: chk.dataset.bulletin,
        id_parent: chk.dataset.parent
    }));
    if (items.length === 0) return;
    if (!confirm(`Envoyer le bulletin à ${items.length} parent(s) sélectionné(s) ?`)) return;
    envoyerItems(items, btnEnvoyerSelection);
});

// Animation slideIn pour les toasts
const style = document.createElement('style');
style.textContent = `@keyframes slideIn { from { transform: translateX(30px); opacity: 0; } to { transform: translateX(0); opacity: 1; } }`;
document.head.appendChild(style);
</script>
</body>
</html>