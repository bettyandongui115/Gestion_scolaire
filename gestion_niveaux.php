<?php
// gestion_niveaux.php - Gestion des types d'établissement
session_start();

// Vérifier si l'utilisateur est connecté
if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// ===== VÉRIFICATION DES DROITS =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';
$user_id = $_SESSION['user_id'];

$acces_autorise = false;
$roles_autorises = ['DG', 'DGA', 'PROMOTEUR'];

// Vérifier les autorisations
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
        $_SESSION['role_nom'] = $role_nom;
    }
}

if(!$acces_autorise) {
    header('Location: acces_refuse.php');
    exit;
}

// ===== TRAITEMENT DES FORMULAIRES =====
$message = '';
$erreur = '';

// --- AJOUT D'UN TYPE D'ÉTABLISSEMENT ---
if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action'])) {
    if($_POST['action'] == 'ajouter_niveau') {
        $libelle = trim($_POST['libelle']);
        
        if(empty($libelle)) {
            $erreur = 'Le libellé est obligatoire.';
        } else {
            try {
                // Vérifier si le libellé existe déjà
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM niveaux WHERE libelle = ?");
                $stmt->execute([$libelle]);
                if($stmt->fetchColumn() > 0) {
                    $erreur = 'Ce type d\'établissement existe déjà.';
                } else {
                    $stmt = $pdo->prepare("INSERT INTO niveaux (libelle) VALUES (?)");
                    $stmt->execute([$libelle]);
                    $message = 'Type d\'établissement ajouté avec succès !';
                }
            } catch(PDOException $e) {
                $erreur = 'Erreur : ' . $e->getMessage();
            }
        }
    }
    
    // --- MODIFICATION D'UN TYPE D'ÉTABLISSEMENT ---
    if($_POST['action'] == 'modifier_niveau') {
        $id_niveau = (int)$_POST['id_niveau'];
        $libelle = trim($_POST['libelle']);
        
        if(empty($libelle)) {
            $erreur = 'Le libellé est obligatoire.';
        } else {
            try {
                $stmt = $pdo->prepare("UPDATE niveaux SET libelle = ? WHERE id_niveau = ?");
                $stmt->execute([$libelle, $id_niveau]);
                $message = 'Type d\'établissement modifié avec succès !';
            } catch(PDOException $e) {
                $erreur = 'Erreur : ' . $e->getMessage();
            }
        }
    }
    
    // --- SUPPRESSION D'UN TYPE D'ÉTABLISSEMENT ---
    if($_POST['action'] == 'supprimer_niveau') {
        $id_niveau = (int)$_POST['id_niveau'];
        
        try {
            // Vérifier si des classes utilisent ce niveau
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM classes WHERE id_niveau = ?");
            $stmt->execute([$id_niveau]);
            if($stmt->fetchColumn() > 0) {
                $erreur = 'Impossible de supprimer ce type car des classes y sont rattachées.';
            } else {
                $stmt = $pdo->prepare("DELETE FROM niveaux WHERE id_niveau = ?");
                $stmt->execute([$id_niveau]);
                $message = 'Type d\'établissement supprimé avec succès !';
            }
        } catch(PDOException $e) {
            $erreur = 'Erreur : ' . $e->getMessage();
        }
    }
}

// ===== RÉCUPÉRER LES TYPES D'ÉTABLISSEMENT =====
$stmt = $pdo->query("SELECT * FROM niveaux ORDER BY libelle");
$niveaux = $stmt->fetchAll();

// ===== RÉCUPÉRER UN NIVEAU POUR MODIFICATION =====
$niveau_modif = null;
if(isset($_GET['edit']) && $_GET['edit'] > 0) {
    $stmt = $pdo->prepare("SELECT * FROM niveaux WHERE id_niveau = ?");
    $stmt->execute([$_GET['edit']]);
    $niveau_modif = $stmt->fetch();
}
// ===== RÉCUPÉRATION DE L'UTILISATEUR CONNECTÉ =====
$stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ? LIMIT 1");
$stmt->execute([$user_id]);
$user = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

// ===== LIEN TABLEAU DE BORD =====
function lienTableauDeBord($role_nom) {
    switch ($role_nom) {
        case 'PROMOTEUR':               return 'admin.php';
        case 'DG':                      return 'admin_dg.php';
        case 'DGA':                     return 'admin_dg.php';
        case 'DAF':                     return 'admin_daf.php';
        case 'RESPONSABLE_PEDAGOGIQUE': return 'admin_responsable_dashboard.php';
        case 'DIRECTEUR_ETUDES':        return 'admin_directeur_etudes.php';
        case 'SURVEILLANT_GENERAL':     return 'admin_surveillant.php';
        case 'COMPTABLE':               return 'admin_comptable.php';
        case 'GESTIONNAIRE':
        case 'CAISSE':                  return 'gestionnaire_dashboard.php';
        case 'SUPERVISEUR':             return 'admin_superviseur.php';
        default:                        return 'admin.php';
    }
}
$lien_dashboard = lienTableauDeBord($role_nom);

// ===== VARIABLES POUR LA SIDEBAR PARTAGÉE =====
$current_page = basename($_SERVER['PHP_SELF']);

$total_actualites = 0;
try { $total_actualites = (int)$pdo->query("SELECT COUNT(*) FROM actualites WHERE publie = 1")->fetchColumn(); } catch (PDOException $e) {}

$non_lus = 0;
try {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE id_destinataire = ? AND lu = 0");
    $stmt->execute([$user_id]);
    $non_lus = (int)$stmt->fetchColumn();
} catch (PDOException $e) {}

$sidebar_stats = [
    'eleves'       => 0,
    'classes'      => 0,
    'personnel'    => 0,
    'enseignants'  => 0,
    'utilisateurs' => 0,
];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Niveaux & Cycles - Centre Scolaire Henri Asnath</title>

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
            <?php
            $stats_original = $stats ?? null;
            $stats          = $sidebar_stats;
            include 'sidebar_admin_content.php';
            $stats          = $stats_original;
            ?>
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
                    <?= strtoupper(substr($user['prenom'] ?? 'A', 0, 1) . substr($user['nom'] ?? 'U', 0, 1)) ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= htmlspecialchars(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? 'Utilisateur')) ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        <?= htmlspecialchars($role_nom ?: 'Administrateur') ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <?php
            $stats_original = $stats ?? null;
            $stats          = $sidebar_stats;
            include 'sidebar_admin_content.php';
            $stats          = $stats_original;
            ?>
        </nav>

        <div class="p-3 border-top border-white border-opacity-10">
            <a href="logout.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 text-decoration-none fw-medium"
               style="color: #FCA5A5; font-size: 0.875rem;">
                <i class="fas fa-right-from-bracket" style="width: 20px; text-align: center;"></i>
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
                            <i class="fas fa-layer-group me-2" style="color: #D4AF37;"></i>
                            Niveaux & Cycles
                        </h4>
                        <p class="text-secondary small mb-0">
                            Crèche, Préscolaire, Primaire, Collège, Lycée Général, Lycée Technique
                        </p>
                    </div>
                </div>

                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <!-- ✅ LIEN DYNAMIQUE SELON LE RÔLE -->
                    <a href="<?= htmlspecialchars($lien_dashboard) ?>"
                       class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: 1px solid rgba(10, 37, 64, 0.15); padding: 8px 18px;">
                        <i class="fas fa-home me-1"></i> Tableau de bord
                    </a>
                </div>
            </div>

            <!-- ===== ALERTES ===== -->
            <?php if($message): ?>
                <div class="alert border-0 rounded-3 d-flex align-items-center mb-3"
                     style="background: #DCFCE7; color: #166534; border-left: 4px solid #10B981 !important;">
                    <i class="fas fa-check-circle me-2"></i>
                    <span class="small fw-medium flex-grow-1"><?= htmlspecialchars($message) ?></span>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>
            <?php if($erreur): ?>
                <div class="alert border-0 rounded-3 d-flex align-items-center mb-3"
                     style="background: #FEE2E2; color: #991B1B; border-left: 4px solid #DC2626 !important;">
                    <i class="fas fa-exclamation-circle me-2"></i>
                    <span class="small fw-medium flex-grow-1"><?= htmlspecialchars($erreur) ?></span>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <!-- ===== STATISTIQUE ===== -->
            <div class="row g-3 mb-4">
                <div class="col-md-4">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Total types
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 1.1rem;">
                                <i class="fas fa-layer-group"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;">
                            <?= count($niveaux) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Types d'établissement</div>
                    </div>
                </div>

                <div class="col-md-8">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Rappel
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 1.1rem;">
                                <i class="fas fa-info-circle"></i>
                            </div>
                        </div>
                        <div class="small text-secondary">
                            Les types d'établissement définissent les cycles : <strong>Crèche, Préscolaire, Primaire, Collège, Lycée Général, Lycée Technique</strong>.
                            Ils sont utilisés lors de la création des <strong>classes</strong> et des <strong>frais scolaires</strong>.
                        </div>
                    </div>
                </div>
            </div>

            <!-- ===== FORMULAIRE D'AJOUT / MODIFICATION ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-header bg-white border-bottom py-3 px-4" style="border-color: #F1F5F9 !important;">
                    <h6 class="fw-bold mb-0" style="color: #0A2540;">
                        <i class="fas <?= $niveau_modif ? 'fa-edit' : 'fa-plus-circle' ?> me-2" style="color: #D4AF37;"></i>
                        <?= $niveau_modif ? 'Modifier un type d\'établissement' : 'Ajouter un type d\'établissement' ?>
                    </h6>
                </div>
                <div class="card-body p-4">

                    <?php if($niveau_modif): ?>
                        <div class="alert border-0 rounded-3 mb-3 d-flex align-items-center"
                             style="background: #FEF3C7; color: #92400E;">
                            <i class="fas fa-info-circle me-2"></i>
                            <span class="small">
                                Vous modifiez actuellement <strong><?= htmlspecialchars($niveau_modif['libelle']) ?></strong>.
                            </span>
                        </div>
                    <?php endif; ?>

                    <form method="POST">
                        <input type="hidden" name="action" value="<?= $niveau_modif ? 'modifier_niveau' : 'ajouter_niveau' ?>">
                        <?php if($niveau_modif): ?>
                            <input type="hidden" name="id_niveau" value="<?= (int)$niveau_modif['id_niveau'] ?>">
                        <?php endif; ?>

                        <div class="row g-3">
                            <div class="col-md-8">
                                <label class="form-label fw-semibold small text-uppercase"
                                       style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                    <i class="fas fa-tag me-1" style="color: #D4AF37;"></i>Libellé <span class="text-danger">*</span>
                                </label>
                                <input type="text" name="libelle" required
                                       placeholder="Ex : Lycée Général, Lycée Technique, Collège..."
                                       value="<?= $niveau_modif ? htmlspecialchars($niveau_modif['libelle']) : '' ?>"
                                       class="form-control rounded-3"
                                       style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                            </div>

                            <div class="col-md-4 d-flex align-items-end gap-2">
                                <button type="submit" class="btn rounded-pill fw-semibold text-white flex-grow-1"
                                        style="background: #0A2540; border: none; padding: 10px 20px;">
                                    <i class="fas <?= $niveau_modif ? 'fa-save' : 'fa-plus-circle' ?> me-1" style="color: #D4AF37;"></i>
                                    <?= $niveau_modif ? 'Modifier' : 'Ajouter' ?>
                                </button>

                                <?php if($niveau_modif): ?>
                                    <a href="gestion_niveaux.php"
                                       class="btn rounded-pill fw-semibold"
                                       style="background: #F1F5F9; color: #64748B; border: none; padding: 10px 20px;">
                                        <i class="fas fa-times me-1"></i> Annuler
                                    </a>
                                <?php endif; ?>
                            </div>
                        </div>
                    </form>
                </div>
            </div>

            <!-- ===== LISTE DES TYPES ===== -->
            <div class="card border-0 rounded-4 shadow-sm">
                <div class="card-body p-4">

                    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-list me-2" style="color: #D4AF37;"></i>
                            Liste des types d'établissement
                        </h6>
                        <span class="badge rounded-pill fw-semibold"
                              style="background: rgba(10, 37, 64, 0.08); color: #0A2540; padding: 6px 14px;">
                            <?= count($niveaux) ?>
                        </span>
                    </div>

                    <?php if(count($niveaux) > 0): ?>
                        <div class="table-responsive">
                            <table class="table align-middle mb-0">
                                <thead>
                                    <tr class="border-bottom">
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em; width: 60px;">#</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Libellé</th>
                                        <th class="text-end text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php $i = 1; foreach($niveaux as $niveau): ?>
                                        <tr class="border-bottom">
                                            <td class="small text-secondary fw-semibold">
                                                <?= $i++ ?>
                                            </td>
                                            <td>
                                                <strong style="color: #0A2540; font-size: 0.92rem;">
                                                    <?= htmlspecialchars($niveau['libelle']) ?>
                                                </strong>
                                            </td>
                                            <td class="text-end">
                                                <div class="d-inline-flex gap-1">
                                                    <a href="?edit=<?= (int)$niveau['id_niveau'] ?>"
                                                       class="btn btn-sm rounded-3"
                                                       style="background: #FEF3C7; color: #92400E; border: none;"
                                                       title="Modifier">
                                                        <i class="fas fa-edit"></i>
                                                    </a>
                                                    <form method="POST" class="d-inline"
                                                          onsubmit="return confirm('Supprimer ce type d\'établissement ?')">
                                                        <input type="hidden" name="action" value="supprimer_niveau">
                                                        <input type="hidden" name="id_niveau" value="<?= (int)$niveau['id_niveau'] ?>">
                                                        <button type="submit" class="btn btn-sm rounded-3"
                                                                style="background: #FEE2E2; color: #DC2626; border: none;"
                                                                title="Supprimer">
                                                            <i class="fas fa-trash-alt"></i>
                                                        </button>
                                                    </form>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <div class="text-center py-5" style="color: #94A3B8;">
                            <i class="fas fa-layer-group d-block mb-3" style="font-size: 3rem; color: #CBD5E1;"></i>
                            <h5 class="fw-bold" style="color: #0A2540;">Aucun type d'établissement enregistré</h5>
                            <p class="small mb-3">Ajoutez un type via le formulaire ci-dessus</p>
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

<!-- ===== BOOTSTRAP JS ===== -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>