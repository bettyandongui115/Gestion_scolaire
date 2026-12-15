<?php
// admin_badges.php - Génération et impression des badges QR Code
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// ===== DÉTERMINER LE TYPE D'UTILISATEUR =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom         = $_SESSION['role_nom'] ?? '';
$user_id          = (int)$_SESSION['user_id'];

$acces_autorise = false;

// Récupérer le rôle depuis la BDD (comme admin_presences.php)
if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role 
        FROM utilisateurs u 
        INNER JOIN roles r ON u.id_role = r.id_role 
        WHERE u.id_utilisateur = ?
        LIMIT 1
    ");
    $stmt->execute([$user_id]);
    $row = $stmt->fetch();

    if ($row && !empty($row['nom_role'])) {
        $role_nom = $row['nom_role'];
        $_SESSION['role_nom'] = $role_nom;
    }
} elseif ($type_utilisateur === 'personnel') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role
        FROM personnel_administratif p
        INNER JOIN roles r ON r.id_role = p.id_role
        WHERE p.id_personnel = ? AND p.actif = 1
        LIMIT 1
    ");
    $stmt->execute([$user_id]);
    $row = $stmt->fetch();

    if ($row && !empty($row['nom_role'])) {
        $role_nom = $row['nom_role'];
        $_SESSION['role_nom'] = $role_nom;
    }
}

// Vérifier l'accès
if ($role_nom === 'SUPERVISEUR' || $role_nom === 'PROMOTEUR' || $role_nom === 'DG' || $role_nom === 'DGA' || $role_nom === 'DAF') {
    $acces_autorise = true;
}

if (!$acces_autorise) {
    header('Location: acces_refuse.php');
    exit;
}

// ===== RÉCUPÉRATION DE L'UTILISATEUR CONNECTÉ =====
if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ? LIMIT 1");
} else {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ? AND actif = 1 LIMIT 1");
}
$stmt->execute([$user_id]);
$user = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

// Variables sidebar
$sidebar_prenom    = $_SESSION['prenom'] ?? ($user['prenom'] ?? '');
$sidebar_nom       = $_SESSION['nom']    ?? ($user['nom']    ?? '');
$sidebar_initiales = strtoupper(substr($sidebar_prenom, 0, 1) . substr($sidebar_nom, 0, 1));
$sidebar_fullname  = trim($sidebar_prenom . ' ' . $sidebar_nom);

// Libellé lisible du rôle
$role_libelle = ucwords(strtolower(str_replace('_', ' ', $role_nom)));

// ===== FONCTION : LIEN TABLEAU DE BORD SELON LE RÔLE =====
function lienTableauDeBord(string $role_nom): string {
    switch ($role_nom) {
        case 'PROMOTEUR':               return 'admin.php';
        case 'DG':                      return 'admin_dg.php';
        case 'DGA':                     return 'admin_dg.php';
        case 'DAF':                     return 'admin_daf.php';
        case 'SUPERVISEUR':             return 'admin_superviseur.php';
        default:                        return 'admin_superviseur.php';
    }
}
$lien_dashboard = lienTableauDeBord($role_nom);

// ===== LISTE DES EMPLOYÉS =====
$employes = [];
$employes_ignores = [];

// Enseignants
$stmt = $pdo->query("
    SELECT 
        id_enseignant AS id,
        matricule,
        nom,
        prenom,
        specialite,
        'enseignant' AS type
    FROM enseignants
    WHERE actif = 1
    ORDER BY nom, prenom
");
while ($row = $stmt->fetch()) {
    if (empty($row['id']) || (int)$row['id'] <= 0) {
        $employes_ignores[] = 'Enseignant ' . ($row['matricule'] ?? '?') 
                            . ' - ID invalide: ' . var_export($row['id'], true);
        continue;
    }
    $row['poste'] = 'Enseignant' . (!empty($row['specialite']) ? ' — ' . $row['specialite'] : '');
    $employes[] = $row;
}

// Personnel
$stmt = $pdo->query("
    SELECT 
        p.id_personnel AS id,
        p.matricule,
        p.nom,
        p.prenom,
        p.fonction,
        COALESCE(r.nom_role, '') AS nom_role,
        'personnel' AS type
    FROM personnel_administratif p
    LEFT JOIN roles r ON p.id_role = r.id_role
    WHERE p.actif = 1
    ORDER BY p.nom, p.prenom
");
while ($row = $stmt->fetch()) {
    if (empty($row['id']) || (int)$row['id'] <= 0) {
        $employes_ignores[] = 'Personnel ' . ($row['matricule'] ?? '?') 
                            . ' - ID invalide: ' . var_export($row['id'], true);
        continue;
    }
    $row['poste'] = !empty($row['fonction']) ? $row['fonction'] : ($row['nom_role'] ?: 'Personnel');
    $employes[] = $row;
}

if (!empty($employes_ignores)) {
    error_log("[BADGES] Employés ignorés (ID invalide) :\n" . implode("\n", $employes_ignores));
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Badges - Centre Scolaire Henri Asnath</title>

    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        @media print {
            @page { size: auto; margin: 10mm; }
            html, body { height: auto !important; margin: 0 !important; background: white !important; }
            .sidebar, .offcanvas, .sidebar-overlay, .topbar, .toolbar,
            .mobile-toggle-btn, .badge-actions, .app-footer { display: none !important; }
            .main-content { margin-left: 0 !important; padding: 0 !important; min-height: 0 !important; }
            .badges-grid { grid-template-columns: repeat(2, 1fr) !important; gap: 12px !important; }
            .badge-card { box-shadow: none !important; border: 1px solid #ccc !important; break-inside: avoid; page-break-inside: avoid; }
            body.print-single .badge-card:not(.print-target) { display: none !important; }
            body.print-single .badges-grid { display: block !important; margin: 0 !important; }
            body.print-single .badge-card.print-target { max-width: 340px; margin: 0 auto !important; }
        }
    </style>
</head>
<body style="font-family: 'Inter', sans-serif; background: #F1F5F9; color: #1e293b;">

<div class="d-flex" style="min-height: 100vh;">

    <!-- SIDEBAR MOBILE -->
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
                   style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Menu principal</p>

                <!-- ✅ TABLEAU DE BORD DE LA PERSONNE CONNECTÉE -->
                <a href="<?= htmlspecialchars($lien_dashboard) ?>"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
                </a>
                <a href="admin_presences.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-qrcode" style="width: 20px; text-align: center;"></i> Scanner QR Code
                </a>
                <a href="admin_employes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-users" style="width: 20px; text-align: center;"></i> Employés
                </a>
                <a href="admin_badges.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                    <i class="fas fa-id-card" style="width: 20px; text-align: center;"></i> Badges
                </a>
                <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mt-4 text-decoration-none fw-medium"
                   style="color: #FCA5A5; font-size: 0.875rem;">
                    <i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion
                </a>
            </div>
        </div>
    </div>

    <!-- SIDEBAR DESKTOP -->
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
                    <?= htmlspecialchars($sidebar_initiales ?: 'U') ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= htmlspecialchars($sidebar_fullname ?: 'Utilisateur') ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        <?= htmlspecialchars($role_libelle ?: 'Utilisateur') ?>
                    </span>
                </div>
            </div>
        </div>
        <nav class="flex-grow-1 p-3 overflow-auto">
            <p class="text-uppercase fw-bold mb-2 px-2 mt-2"
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Menu principal</p>

            <!-- ✅ TABLEAU DE BORD DE LA PERSONNE CONNECTÉE -->
            <a href="<?= htmlspecialchars($lien_dashboard) ?>"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
            </a>
            <a href="admin_presences.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-qrcode" style="width: 20px; text-align: center;"></i> Scanner QR Code
            </a>
            <a href="admin_employes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-users" style="width: 20px; text-align: center;"></i> Employés
            </a>
            <a href="admin_badges.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                <i class="fas fa-id-card" style="width: 20px; text-align: center;"></i> Badges
            </a>
        </nav>
        <div class="p-3 border-top border-white border-opacity-10">
            <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 text-decoration-none fw-medium"
               style="color: #FCA5A5; font-size: 0.875rem;">
                <i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion
            </a>
        </div>
    </aside>

    <!-- CONTENU -->
    <main class="main-content flex-grow-1" style="min-width: 0;">
        <style>@media(min-width: 992px){.main-content{ margin-left: 260px !important; }}</style>

        <div class="p-3 p-lg-4">

            <!-- TOP BAR -->
            <div class="topbar d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
                <div class="d-flex align-items-center gap-3">
                    <button class="mobile-toggle-btn btn d-lg-none border-0 p-2" type="button"
                            data-bs-toggle="offcanvas" data-bs-target="#sidebarMobile"
                            style="background: white; box-shadow: 0 2px 10px rgba(0,0,0,0.08);">
                        <i class="fas fa-bars" style="color: #0A2540; font-size: 1.2rem;"></i>
                    </button>
                    <div>
                        <h4 class="fw-black mb-1" style="font-family: 'Playfair Display', serif; color: #0A2540;">
                            <i class="fas fa-id-card me-2" style="color: #D4AF37;"></i> Badges employés
                            <span class="badge rounded-pill ms-2" style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; font-size: 0.65rem; padding: 5px 12px;"><?= htmlspecialchars($role_libelle) ?></span>
                        </h4>
                        <p class="text-secondary small mb-0">Un badge par employé, avec son QR Code de pointage</p>
                    </div>
                </div>
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <button class="btn btn-sm rounded-pill fw-semibold"
                            style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: 1px solid rgba(10, 37, 64, 0.15); padding: 8px 18px;"
                            onclick="imprimerTout()">
                        <i class="fas fa-print me-1" style="color: #D4AF37;"></i> Imprimer tous les badges
                    </button>
                </div>
            </div>

            <!-- AVERTISSEMENT SI DES EMPLOYÉS IGNORÉS -->
            <?php if (!empty($employes_ignores)): ?>
                <div class="alert rounded-4 border-0 shadow-sm mb-4" style="background: #FEF3C7; color: #92400E;">
                    <div class="d-flex align-items-start gap-2">
                        <i class="fas fa-exclamation-triangle mt-1"></i>
                        <div>
                            <strong>⚠️ <?= count($employes_ignores) ?> employé(s) ignoré(s)</strong> 
                            (ID manquant ou invalide) :<br>
                            <small>
                                <?php foreach ($employes_ignores as $ign): ?>
                                    • <?= htmlspecialchars($ign) ?><br>
                                <?php endforeach; ?>
                            </small>
                            <small class="d-block mt-2">
                                <strong>Action :</strong> vérifiez la colonne <code>id_personnel</code> / 
                                <code>id_enseignant</code> dans la base. Les IDs doivent être > 0.
                            </small>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <!-- TOOLBAR RECHERCHE -->
            <div class="toolbar card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-3">
                    <div class="d-flex align-items-center gap-3 flex-wrap">
                        <div class="flex-grow-1 position-relative" style="min-width: 240px;">
                            <i class="fas fa-search position-absolute top-50 translate-middle-y ms-3"
                               style="color: #94A3B8; font-size: 0.9rem; left: 0;"></i>
                            <input type="text" id="rechercheEmploye"
                                   placeholder="Rechercher par nom, matricule ou poste..."
                                   oninput="filtrerBadges()"
                                   class="form-control rounded-3 ps-5"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px 10px 44px; font-size: 0.9rem;">
                        </div>
                        <span class="badge rounded-pill fw-semibold"
                              style="background: rgba(10, 37, 64, 0.08); color: #0A2540; padding: 8px 16px; font-size: 0.78rem;">
                            <i class="fas fa-users me-1" style="color: #D4AF37;"></i>
                            <?= count($employes) ?> employé(s)
                        </span>
                    </div>
                </div>
            </div>

            <!-- GRILLE DES BADGES -->
            <?php if (count($employes) == 0): ?>
                <div class="text-center py-5" style="color: #94A3B8;">
                    <i class="fas fa-id-card d-block mb-3" style="font-size: 3rem; color: #CBD5E1;"></i>
                    <h5 class="fw-bold" style="color: #0A2540;">Aucun employé actif trouvé</h5>
                    <p class="small mb-0">Aucun badge ne peut être généré pour le moment.</p>
                </div>
            <?php else: ?>
                <div class="badges-grid row g-3" id="badgesGrid"
                     style="display: grid; grid-template-columns: repeat(auto-fill, minmax(340px, 1fr));">
                    <?php foreach ($employes as $emp):
                        $key = $emp['type'] . '-' . $emp['id'];
                        $nomComplet = $emp['prenom'] . ' ' . $emp['nom'];
                        $initiales = strtoupper(substr($emp['prenom'], 0, 1) . substr($emp['nom'], 0, 1));
                    ?>
                        <div class="badge-card card border-0 rounded-4 shadow-sm overflow-hidden"
                             data-key="<?= htmlspecialchars($key) ?>"
                             data-search="<?= htmlspecialchars(mb_strtolower($nomComplet . ' ' . $emp['matricule'] . ' ' . $emp['poste'])) ?>">

                            <div class="badge-top p-3 d-flex align-items-center gap-2 text-white"
                                 style="background: linear-gradient(135deg, #0A2540 0%, #1E3A5F 100%);">
                                <div class="d-flex align-items-center justify-content-center rounded-3 flex-shrink-0"
                                     style="width: 32px; height: 32px; background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%);">
                                    <i class="fas fa-graduation-cap" style="color: #0A2540; font-size: 0.85rem;"></i>
                                </div>
                                <div class="lh-1 flex-grow-1">
                                    <div class="fw-black" style="font-family: 'Playfair Display', serif; font-size: 0.85rem;">
                                        Henri Asnath
                                    </div>
                                    <div class="text-uppercase fw-bold" style="color: #D4AF37; font-size: 0.55rem; letter-spacing: 0.15em;">
                                        Badge employé
                                    </div>
                                </div>
                                <span class="badge rounded-pill fw-bold text-uppercase"
                                      style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem; letter-spacing: 0.05em;">
                                    <?= $emp['type'] == 'enseignant' ? 'Enseignant' : 'Personnel' ?>
                                </span>
                            </div>

                            <div class="badge-body d-flex align-items-center gap-3 p-3">
                                <div class="d-flex align-items-center justify-content-center rounded-circle fw-black flex-shrink-0"
                                     style="width: 56px; height: 56px; background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 1.2rem;">
                                    <?= $initiales ?>
                                </div>
                                <div class="flex-grow-1 min-w-0">
                                    <div class="fw-bold" style="color: #0A2540; font-size: 1rem; line-height: 1.2;">
                                        <?= htmlspecialchars($nomComplet) ?>
                                    </div>
                                    <div class="fw-semibold" style="color: #B8941F; font-size: 0.8rem; margin-top: 2px;">
                                        <?= htmlspecialchars($emp['poste']) ?>
                                    </div>
                                    <div class="text-secondary" style="font-size: 0.75rem; margin-top: 4px;">
                                        Matricule : <strong style="color: #0A2540;"><?= htmlspecialchars($emp['matricule']) ?></strong>
                                    </div>
                                </div>
                            </div>

                            <!-- QR Code : ID + matricule passés au JS -->
                            <div class="badge-qr d-flex justify-content-center pb-3"
                                 id="qr-<?= htmlspecialchars($key) ?>"
                                 data-type="<?= htmlspecialchars($emp['type']) ?>"
                                 data-id="<?= (int)$emp['id'] ?>"
                                 data-matricule="<?= htmlspecialchars($emp['matricule']) ?>"></div>

                            <div class="badge-actions border-top text-end px-3 py-2" style="border-color: #F1F5F9 !important;">
                                <button type="button"
                                        onclick="imprimerUnBadge('<?= htmlspecialchars($key) ?>')"
                                        class="btn btn-link text-decoration-none fw-semibold p-0"
                                        style="color: #0A2540; font-size: 0.8rem;">
                                    <i class="fas fa-print me-1" style="color: #D4AF37;"></i> Imprimer ce badge
                                </button>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <div class="app-footer text-center text-secondary py-4 mt-4 border-top">
                <small>&copy; <?= date('Y') ?> Centre Scolaire Henri Asnath — Tous droits réservés</small>
            </div>
        </div>
    </main>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
// ===== GÉNÉRATION DES QR CODES =====
document.addEventListener('DOMContentLoaded', function() {
    document.querySelectorAll('.badge-qr').forEach(function(container) {
        const type = container.dataset.type;
        const id = parseInt(container.dataset.id, 10);
        const matricule = container.dataset.matricule || '';

        // ✅ Contrôle strict : ID > 0 obligatoire
        if (!id || id <= 0) {
            container.innerHTML = 
                '<div style="color:#DC2626;font-size:0.75rem;text-align:center;padding:20px;">' +
                '⚠️ ID invalide — badge non généré</div>';
            console.error('Badge ignoré : ID invalide', {type, id, matricule});
            return;
        }

        // ✅ JSON avec type + id + matricule (matricule = secours)
        const payload = JSON.stringify({ 
            type: type, 
            id: id,
            matricule: matricule
        });
        const url = 'admin_presences.php?data=' + encodeURIComponent(payload);

        new QRCode(container, {
            text: url,
            width: 140,
            height: 140,
            colorDark: '#0A2540',
            colorLight: '#ffffff',
            correctLevel: QRCode.CorrectLevel.H
        });
    });
});

function filtrerBadges() {
    const q = document.getElementById('rechercheEmploye').value.trim().toLowerCase();
    document.querySelectorAll('.badge-card').forEach(function(card) {
        const match = card.dataset.search.includes(q);
        card.style.display = match ? '' : 'none';
    });
}

function imprimerTout() {
    document.body.classList.remove('print-single');
    window.print();
}

function imprimerUnBadge(key) {
    document.body.classList.add('print-single');
    document.querySelectorAll('.badge-card').forEach(function(card) {
        card.classList.toggle('print-target', card.dataset.key === key);
    });
    window.print();
}

window.addEventListener('afterprint', function() {
    document.body.classList.remove('print-single');
    document.querySelectorAll('.badge-card').forEach(function(card) {
        card.classList.remove('print-target');
    });
});
</script>

</body>
</html>