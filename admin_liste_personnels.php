<?php
// =====================================================
// admin_liste_personnels.php - Liste du personnel administratif
// =====================================================
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';
require_once 'get_dashboard_url.php';

// =====================================================
// CONTRÔLE D'ACCÈS
// =====================================================
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$user_id = (int)($_SESSION['user_id'] ?? 0);
$role_nom = $_SESSION['role_nom'] ?? '';

$roles_autorises = ['DAF', 'DG', 'DGA', 'PROMOTEUR', 'ADMIN', 'GESTIONNAIRE', 'SUPERVISEUR'];

if (!in_array($role_nom, $roles_autorises)) {
    header('Location: acces_refuse.php');
    exit;
}

$dashboard_url = getDashboardUrl($role_nom, $type_utilisateur);
if (empty($dashboard_url)) $dashboard_url = 'login.php';

// =====================================================
// RÉCUPÉRATION DES INFOS UTILISATEUR CONNECTÉ
// =====================================================
$user = [];
if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ? LIMIT 1");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
} elseif ($type_utilisateur === 'personnel') {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ? AND actif = 1 LIMIT 1");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
}

// =====================================================
// ✅ FONCTION CORRIGÉE AVEC TYPE `PDO` DÉCLARÉ
// =====================================================

/**
 * Récupère la liste du personnel administratif actif
 * avec leurs rôles.
 *
 * @param PDO $pdo Instance de connexion à la base de données
 * @return array Liste des membres du personnel
 */
function getPersonnelAdministratif(PDO $pdo): array {
    try {
        $sql = "
            SELECT 
                p.id_personnel,
                p.matricule,
                p.nom,
                p.prenom,
                p.telephone,
                p.email,
                p.fonction,
                p.date_embauche,
                p.cycle,
                p.actif,
                r.nom_role AS role
            FROM personnel_administratif p
            LEFT JOIN roles r ON r.id_role = p.id_role
            WHERE p.actif = 1
            ORDER BY p.nom ASC, p.prenom ASC
        ";
        $stmt = $pdo->query($sql);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Erreur getPersonnelAdministratif : " . $e->getMessage());
        return [];
    }
}

/**
 * Compte les membres actifs du personnel administratif.
 *
 * @param PDO $pdo
 * @return int
 */
function compterPersonnelActif(PDO $pdo): int {
    try {
        return (int)$pdo->query("SELECT COUNT(*) FROM personnel_administratif WHERE actif = 1")->fetchColumn();
    } catch (PDOException $e) {
        return 0;
    }
}

/**
 * Récupère la liste des rôles disponibles.
 *
 * @param PDO $pdo
 * @return array
 */
function getRoles(PDO $pdo): array {
    try {
        return $pdo->query("SELECT * FROM roles ORDER BY nom_role ASC")->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return [];
    }
}

// =====================================================
// RÉCUPÉRATION DES DONNÉES
// =====================================================
$recherche = trim($_GET['recherche'] ?? '');
$filtre_role = trim($_GET['role'] ?? '');

$personnels = getPersonnelAdministratif($pdo);
$total_personnel = compterPersonnelActif($pdo);
$roles = getRoles($pdo);

// Filtres
if ($recherche !== '') {
    $personnels = array_filter($personnels, function ($p) use ($recherche) {
        $txt = strtolower(($p['nom'] ?? '') . ' ' . ($p['prenom'] ?? '') . ' ' . ($p['matricule'] ?? ''));
        return strpos($txt, strtolower($recherche)) !== false;
    });
}

if ($filtre_role !== '') {
    $personnels = array_filter($personnels, function ($p) use ($filtre_role) {
        return strcasecmp((string)($p['role'] ?? ''), $filtre_role) === 0;
    });
}

// Stats
$personnels_par_cycle = [];
foreach ($personnels as $p) {
    $cycle = $p['cycle'] ?: 'Non défini';
    $personnels_par_cycle[$cycle] = ($personnels_par_cycle[$cycle] ?? 0) + 1;
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Liste du personnel - CSHA</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        .fw-black { font-weight: 900 !important; }
        .min-w-0 { min-width: 0 !important; }
        @media (min-width: 992px) { main { margin-left: 260px !important; } }
        body { font-family: 'Inter', sans-serif; background: #F1F5F9; color: #1e293b; }

        .badge-role {
            display: inline-block;
            padding: 4px 12px;
            border-radius: 50rem;
            font-size: 0.68rem;
            font-weight: 700;
            background: #EDE9FE;
            color: #5B21B6;
        }
        .badge-cycle {
            display: inline-block;
            padding: 4px 12px;
            border-radius: 50rem;
            font-size: 0.68rem;
            font-weight: 700;
            background: #FEF3C7;
            color: #92400E;
        }
        .badge-actif {
            display: inline-block;
            padding: 4px 14px;
            border-radius: 50rem;
            font-size: 0.7rem;
            font-weight: 700;
        }
        .badge-actif.actif   { background: #DCFCE7; color: #166534; }
        .badge-actif.inactif { background: #FEE2E2; color: #991B1B; }
    </style>
</head>
<body>

<div class="d-flex" style="min-height: 100vh;">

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
                <a href="<?= htmlspecialchars($dashboard_url) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-tachometer-alt" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
                <a href="admin_liste_personnels.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-user-tie" style="width: 20px; text-align: center;"></i> Personnel</a>

                <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mt-4 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
            </div>
        </div>
    </div>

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
                    <?= strtoupper(substr($user['prenom'] ?? 'U', 0, 1)) ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= htmlspecialchars(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? 'Utilisateur')) ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase" style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        <?= htmlspecialchars($role_nom) ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <a href="<?= htmlspecialchars($dashboard_url) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-tachometer-alt" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
            <a href="admin_liste_personnels.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-user-tie" style="width: 20px; text-align: center;"></i> Personnel</a>
        </nav>

        <div class="p-3 border-top border-white border-opacity-10">
            <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
        </div>
    </aside>

    <main class="flex-grow-1" style="min-width: 0;">
        <div class="p-3 p-lg-4">

            <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
                <div class="d-flex align-items-center gap-3">
                    <button class="btn d-lg-none border-0 p-2" type="button"
                            data-bs-toggle="offcanvas" data-bs-target="#sidebarMobile"
                            style="background: white; box-shadow: 0 2px 10px rgba(0,0,0,0.08);">
                        <i class="fas fa-bars" style="color: #0A2540; font-size: 1.2rem;"></i>
                    </button>
                    <div>
                        <h4 class="fw-black mb-1" style="font-family: 'Playfair Display', serif; color: #0A2540;">
                            <i class="fas fa-user-tie me-2" style="color: #D4AF37;"></i>
                            Liste du Personnel
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-info-circle me-1" style="color: #D4AF37;"></i>
                            Personnel administratif actif du Centre
                        </p>
                    </div>
                </div>
                <a href="logout.php" class="btn btn-sm rounded-pill fw-semibold"
                   style="background: rgba(220, 38, 38, 0.08); color: #DC2626; border: 1px solid rgba(220, 38, 38, 0.15); padding: 8px 18px;">
                    <i class="fas fa-sign-out-alt me-1"></i> Déconnexion
                </a>
            </div>

            <div class="row g-3 mb-4">
                <div class="col-6 col-md-4">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #2563EB !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(37, 99, 235, 0.12); color: #2563EB; font-size: 1.3rem;">
                                <i class="fas fa-users"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.5rem; color: #2563EB;"><?= $total_personnel ?></div>
                        <div class="small text-secondary fw-semibold">Total personnel actif</div>
                    </div>
                </div>
                <div class="col-6 col-md-4">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #8B5CF6 !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(139, 92, 246, 0.12); color: #7C3AED; font-size: 1.3rem;">
                                <i class="fas fa-list"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.5rem; color: #7C3AED;"><?= count($personnels) ?></div>
                        <div class="small text-secondary fw-semibold">Résultats affichés</div>
                    </div>
                </div>
                <div class="col-12 col-md-4">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #10B981 !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.3rem;">
                                <i class="fas fa-layer-group"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.5rem; color: #059669;"><?= count($personnels_par_cycle) ?></div>
                        <div class="small text-secondary fw-semibold">Cycles couverts</div>
                    </div>
                </div>
            </div>

            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                        <i class="fas fa-search me-2" style="color: #D4AF37;"></i>
                        Rechercher
                    </h6>
                    <form method="GET" class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label fw-semibold small">Recherche</label>
                            <input type="text" name="recherche" class="form-control rounded-3"
                                   value="<?= htmlspecialchars($recherche) ?>"
                                   placeholder="Nom, prénom, matricule...">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold small">Rôle</label>
                            <select name="role" class="form-select rounded-3">
                                <option value="">Tous les rôles</option>
                                <?php foreach ($roles as $r): ?>
                                    <option value="<?= htmlspecialchars($r['nom_role']) ?>"
                                        <?= $filtre_role === $r['nom_role'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($r['nom_role']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2 d-flex align-items-end gap-2">
                            <button type="submit" class="btn rounded-pill fw-semibold flex-grow-1"
                                    style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 9px 16px;">
                                <i class="fas fa-search me-1"></i> Filtrer
                            </button>
                            <a href="admin_liste_personnels.php" class="btn rounded-pill fw-semibold"
                               style="background: #94a3b8; color: white; border: none; padding: 9px 16px;">
                                <i class="fas fa-times"></i>
                            </a>
                        </div>
                    </form>
                </div>
            </div>

            <div class="card border-0 rounded-4 shadow-sm">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-list me-2" style="color: #D4AF37;"></i>
                            Liste du personnel
                            <span class="badge rounded-pill ms-2" style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.7rem; padding: 5px 12px;">
                                <?= count($personnels) ?>
                            </span>
                        </h6>
                    </div>

                    <?php if (empty($personnels)): ?>
                        <div class="text-center py-5 text-secondary">
                            <i class="fas fa-user-tie" style="font-size: 2.5rem; color: #CBD5E1;"></i>
                            <h6 class="mt-3 fw-bold" style="color: #0A2540;">Aucun personnel trouvé</h6>
                            <p class="small mb-0">Ajustez vos critères de recherche.</p>
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Matricule</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Nom complet</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Fonction</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Rôle</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Cycle</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Contact</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Statut</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($personnels as $p): ?>
                                        <tr>
                                            <td>
                                                <code style="color: #B8941F; background: rgba(212, 175, 55, 0.1); padding: 2px 8px; border-radius: 6px; font-size: 0.78rem;">
                                                    <?= htmlspecialchars($p['matricule'] ?? '-') ?>
                                                </code>
                                            </td>
                                            <td>
                                                <strong style="color: #0A2540;">
                                                    <?= htmlspecialchars(($p['prenom'] ?? '') . ' ' . ($p['nom'] ?? '')) ?>
                                                </strong>
                                            </td>
                                            <td class="text-secondary small">
                                                <?= htmlspecialchars($p['fonction'] ?? '-') ?>
                                            </td>
                                            <td>
                                                <?php if (!empty($p['role'])): ?>
                                                    <span class="badge-role"><?= htmlspecialchars($p['role']) ?></span>
                                                <?php else: ?>
                                                    <span class="text-secondary small">—</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if (!empty($p['cycle'])): ?>
                                                    <span class="badge-cycle"><?= htmlspecialchars($p['cycle']) ?></span>
                                                <?php else: ?>
                                                    <span class="text-secondary small">—</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-secondary small">
                                                <?php if (!empty($p['telephone'])): ?>
                                                    <div><i class="fas fa-phone me-1" style="color: #D4AF37;"></i><?= htmlspecialchars($p['telephone']) ?></div>
                                                <?php endif; ?>
                                                <?php if (!empty($p['email'])): ?>
                                                    <div><i class="fas fa-envelope me-1" style="color: #D4AF37;"></i><?= htmlspecialchars($p['email']) ?></div>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <span class="badge-actif <?= $p['actif'] ? 'actif' : 'inactif' ?>">
                                                    <?= $p['actif'] ? 'Actif' : 'Inactif' ?>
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

            <div class="text-center text-secondary py-4 mt-4 border-top">
                <small>&copy; <?= date('Y') ?> Centre Scolaire Henri Asnath — Tous droits réservés</small>
            </div>
        </div>
    </main>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>