<?php
// admin_periodes.php - Gestion des périodes (Directeur des études)
session_start();

// Vérifier si l'utilisateur est connecté
if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// ===== DÉTERMINER LE TYPE D'UTILISATEUR =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';
$user_id = $_SESSION['user_id'];

$acces_autorise = false;
$roles_autorises = ['DIRECTEUR_ETUDES', 'PROMOTEUR', 'DG', 'DGA'];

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
    }
} elseif($type_utilisateur == 'personnel') {
    $stmt = $pdo->prepare("
        SELECT p.*, r.nom_role
        FROM personnel_administratif p
        LEFT JOIN roles r ON p.id_role = r.id_role
        WHERE p.id_personnel = ? AND p.actif = 1
    ");
    $stmt->execute([$user_id]);
    $personnel = $stmt->fetch();
    
    if($personnel && in_array($personnel['nom_role'], $roles_autorises)) {
        $acces_autorise = true;
        $role_nom = $personnel['nom_role'];
        $_SESSION['nom'] = $personnel['nom'];
        $_SESSION['prenom'] = $personnel['prenom'];
        $_SESSION['role_nom'] = $personnel['nom_role'];
    }
}

if(!$acces_autorise) {
    header('Location: acces_refuse.php');
    exit;
}

// Récupérer les infos de l'utilisateur pour l'affichage
$user_info = $_SESSION;

// ===== TRAITEMENT DES FORMULAIRES =====
$message = '';
$erreur = '';

// === AJOUTER UNE PÉRIODE ===
if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'ajouter_periode') {
    $type = $_POST['type'] ?? '';
    $id_annee = (int)($_POST['id_annee'] ?? 0);
    $libelle = trim($_POST['libelle'] ?? '');
    $date_debut = $_POST['date_debut'] ?? null;
    $date_fin = $_POST['date_fin'] ?? null;
    $actif = isset($_POST['actif']) ? 1 : 0;
    
    if(empty($type) || empty($libelle) || $id_annee <= 0) {
        $erreur = 'Veuillez remplir tous les champs obligatoires.';
    } elseif(!empty($date_debut) && !empty($date_fin) && $date_debut > $date_fin) {
        $erreur = 'La date de début doit être antérieure à la date de fin.';
    } else {
        try {
            // Si on active cette période, désactiver les autres du même type
            if($actif == 1) {
                $stmt = $pdo->prepare("
                    UPDATE periodes 
                    SET actif = 0 
                    WHERE type = ? AND id_annee = ?
                ");
                $stmt->execute([$type, $id_annee]);
            }
            
            $stmt = $pdo->prepare("
                INSERT INTO periodes (type, id_annee, libelle, date_debut, date_fin, actif)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([$type, $id_annee, $libelle, $date_debut, $date_fin, $actif]);
            
            $message = 'Période ajoutée avec succès !';
        } catch(PDOException $e) {
            $erreur = 'Erreur lors de l\'ajout : ' . $e->getMessage();
        }
    }
}

// === MODIFIER UNE PÉRIODE ===
if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'modifier_periode') {
    $id_periode = (int)$_POST['id_periode'];
    $type = $_POST['type'] ?? '';
    $id_annee = (int)($_POST['id_annee'] ?? 0);
    $libelle = trim($_POST['libelle'] ?? '');
    $date_debut = $_POST['date_debut'] ?? null;
    $date_fin = $_POST['date_fin'] ?? null;
    $actif = isset($_POST['actif']) ? 1 : 0;
    
    if(empty($type) || empty($libelle) || $id_annee <= 0 || $id_periode <= 0) {
        $erreur = 'Veuillez remplir tous les champs obligatoires.';
    } elseif(!empty($date_debut) && !empty($date_fin) && $date_debut > $date_fin) {
        $erreur = 'La date de début doit être antérieure à la date de fin.';
    } else {
        try {
            // Si on active cette période, désactiver les autres du même type
            if($actif == 1) {
                $stmt = $pdo->prepare("
                    UPDATE periodes 
                    SET actif = 0 
                    WHERE type = ? AND id_annee = ? AND id_periode != ?
                ");
                $stmt->execute([$type, $id_annee, $id_periode]);
            }
            
            $stmt = $pdo->prepare("
                UPDATE periodes 
                SET type = ?, id_annee = ?, libelle = ?, date_debut = ?, date_fin = ?, actif = ?
                WHERE id_periode = ?
            ");
            $stmt->execute([$type, $id_annee, $libelle, $date_debut, $date_fin, $actif, $id_periode]);
            
            $message = 'Période modifiée avec succès !';
        } catch(PDOException $e) {
            $erreur = 'Erreur lors de la modification : ' . $e->getMessage();
        }
    }
}

// === SUPPRIMER UNE PÉRIODE ===
if(isset($_GET['supprimer']) && isset($_GET['id'])) {
    $id_periode = (int)$_GET['id'];
    try {
        $stmt = $pdo->prepare("DELETE FROM periodes WHERE id_periode = ?");
        $stmt->execute([$id_periode]);
        $message = 'Période supprimée avec succès !';
    } catch(PDOException $e) {
        $erreur = 'Impossible de supprimer cette période.';
    }
}

// ===== RÉCUPÉRATION DES DONNÉES =====
// Récupérer toutes les années scolaires
$stmt = $pdo->query("SELECT * FROM annees_scolaires ORDER BY libelle DESC");
$annees = $stmt->fetchAll();

// Récupérer toutes les périodes avec le libellé de l'année
$stmt = $pdo->query("
    SELECT p.*, a.libelle as annee_libelle
    FROM periodes p
    LEFT JOIN annees_scolaires a ON p.id_annee = a.id_annee
    ORDER BY a.libelle DESC, p.type, p.date_debut
");
$periodes = $stmt->fetchAll();

// Statistiques
$stmt = $pdo->query("SELECT COUNT(*) as total FROM periodes");
$total_periodes = $stmt->fetch()['total'] ?? 0;

$stmt = $pdo->query("SELECT COUNT(*) as total FROM periodes WHERE actif = 1");
$total_actives = $stmt->fetch()['total'] ?? 0;

// Types de périodes disponibles
$types_periodes = ['mensuel', 'trimestriel', 'annuel'];
$types_labels = [
    'mensuel' => 'Mensuel',
    'trimestriel' => 'Trimestriel',
    'annuel' => 'Annuel'
];

// Récupérer la période active par type
$periodes_actives = [];
foreach($types_periodes as $type) {
    $stmt = $pdo->prepare("
        SELECT p.*, a.libelle as annee_libelle
        FROM periodes p
        LEFT JOIN annees_scolaires a ON p.id_annee = a.id_annee
        WHERE p.type = ? AND p.actif = 1
        LIMIT 1
    ");
    $stmt->execute([$type]);
    $periodes_actives[$type] = $stmt->fetch();
}

// Fonctions utilitaires
function getTypeLabel($type) {
    $labels = [
        'mensuel' => 'Mensuel',
        'trimestriel' => 'Trimestriel',
        'annuel' => 'Annuel'
    ];
    return $labels[$type] ?? $type;
}

function getTypeBadgeClass($type) {
    $classes = [
        'mensuel' => 'primary',
        'trimestriel' => 'success',
        'annuel' => 'warning'
    ];
    return $classes[$type] ?? 'secondary';
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestion des périodes - Directeur des études</title>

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
                        <?= htmlspecialchars(str_replace('_', ' ', $role_nom ?: 'Directeur des études')) ?>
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
                            <i class="fas fa-calendar-alt me-2" style="color: #D4AF37;"></i>
                            Gestion des périodes
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-info-circle me-1" style="color: #D4AF37;"></i>
                            Créer et gérer les périodes (mensuelles, trimestrielles, annuelles)
                        </p>
                    </div>
                </div>

                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <a href="logout.php" class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(220, 38, 38, 0.08); color: #DC2626; border: 1px solid rgba(220, 38, 38, 0.15); padding: 8px 18px;">
                        <i class="fas fa-sign-out-alt me-1"></i> Déconnexion
                    </a>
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

            <!-- ===== STATISTIQUES ===== -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-md-4">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(59, 130, 246, 0.12); color: #2563EB; font-size: 1.3rem;">
                                <i class="fas fa-calendar-alt"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;"><?= (int)$total_periodes ?></div>
                        <div class="small text-secondary fw-semibold">Total périodes</div>
                    </div>
                </div>
                <div class="col-6 col-md-4">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.3rem;">
                                <i class="fas fa-check-circle"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;"><?= (int)$total_actives ?></div>
                        <div class="small text-secondary fw-semibold">Périodes actives</div>
                    </div>
                </div>
                <div class="col-6 col-md-4">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(139, 92, 246, 0.12); color: #7C3AED; font-size: 1.3rem;">
                                <i class="fas fa-layer-group"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;"><?= count($types_periodes) ?></div>
                        <div class="small text-secondary fw-semibold">Types de périodes</div>
                    </div>
                </div>
            </div>

            <!-- ===== PÉRIODES ACTIVES ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                        <i class="fas fa-check-circle me-2" style="color: #D4AF37;"></i> Périodes actives par type
                    </h6>
                    <div class="row g-3">
                        <?php foreach($types_periodes as $type): ?>
                        <div class="col-md-4">
                            <div class="card h-100 border-0 rounded-4 shadow-sm"
                                 style="background: <?= isset($periodes_actives[$type]) && $periodes_actives[$type] ? '#F0FDF4' : '#F8FAFC' ?>; border: 1px solid <?= isset($periodes_actives[$type]) && $periodes_actives[$type] ? '#BBF7D0' : '#E2E8F0' ?> !important;">
                                <div class="card-body text-center p-3">
                                    <span class="badge rounded-pill fw-semibold mb-2"
                                          style="background: <?= $type === 'mensuel' ? '#DBEAFE' : ($type === 'trimestriel' ? '#DCFCE7' : '#FEF3C7') ?>;
                                                 color: <?= $type === 'mensuel' ? '#1E40AF' : ($type === 'trimestriel' ? '#166534' : '#92400E') ?>;
                                                 font-size: 0.7rem; padding: 5px 14px;">
                                        <?= getTypeLabel($type) ?>
                                    </span>
                                    <?php if(isset($periodes_actives[$type]) && $periodes_actives[$type]): ?>
                                        <p class="mb-2 mt-2">
                                            <strong style="color: #0A2540;"><?= htmlspecialchars($periodes_actives[$type]['libelle']) ?></strong>
                                            <br>
                                            <small class="text-secondary">
                                                <?= $periodes_actives[$type]['date_debut'] ? date('d/m/Y', strtotime($periodes_actives[$type]['date_debut'])) : 'N/A' ?>
                                                -
                                                <?= $periodes_actives[$type]['date_fin'] ? date('d/m/Y', strtotime($periodes_actives[$type]['date_fin'])) : 'N/A' ?>
                                            </small>
                                            <br>
                                            <small class="text-secondary">Année: <?= htmlspecialchars($periodes_actives[$type]['annee_libelle'] ?? 'N/A') ?></small>
                                        </p>
                                        <span class="badge rounded-pill fw-semibold"
                                              style="background: #DCFCE7; color: #166534; font-size: 0.7rem; padding: 5px 14px;">
                                            <i class="fas fa-check-circle me-1"></i> Active
                                        </span>
                                    <?php else: ?>
                                        <p class="text-secondary small mb-2 mt-2">Aucune période active</p>
                                        <span class="badge rounded-pill fw-semibold"
                                              style="background: #F1F5F9; color: #64748B; font-size: 0.7rem; padding: 5px 14px;">
                                            Inactive
                                        </span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <!-- ===== AJOUTER UNE PÉRIODE ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                        <i class="fas fa-plus-circle me-2" style="color: #D4AF37;"></i> Ajouter une période
                    </h6>
                    <form method="POST" id="ajouterPeriodeForm">
                        <input type="hidden" name="action" value="ajouter_periode">
                        <div class="row g-3">
                            <div class="col-md-3">
                                <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">Type *</label>
                                <select name="type" class="form-select rounded-3 border-0 shadow-sm" style="padding: 10px 14px; background: #F8FAFC;" required>
                                    <option value="">-- Sélectionner --</option>
                                    <?php foreach($types_periodes as $type): ?>
                                    <option value="<?= $type ?>"><?= getTypeLabel($type) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">Année scolaire *</label>
                                <select name="id_annee" class="form-select rounded-3 border-0 shadow-sm" style="padding: 10px 14px; background: #F8FAFC;" required>
                                    <option value="">-- Sélectionner --</option>
                                    <?php foreach($annees as $annee): ?>
                                    <option value="<?= $annee['id_annee'] ?>" <?= isset($annee['active']) && $annee['active'] == 1 ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($annee['libelle']) ?>
                                        <?= isset($annee['active']) && $annee['active'] == 1 ? '(Active)' : '' ?>
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">Libellé *</label>
                                <input type="text" name="libelle" class="form-control rounded-3 border-0 shadow-sm"
                                       style="padding: 10px 14px; background: #F8FAFC;"
                                       placeholder="Ex: Janvier 2025" required>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">Active</label>
                                <div class="form-check form-switch mt-2">
                                    <input class="form-check-input" type="checkbox" name="actif" id="actifAjout" value="1">
                                    <label class="form-check-label small" for="actifAjout">Activer cette période</label>
                                </div>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">Date début</label>
                                <input type="date" name="date_debut" class="form-control rounded-3 border-0 shadow-sm" style="padding: 10px 14px; background: #F8FAFC;">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">Date fin</label>
                                <input type="date" name="date_fin" class="form-control rounded-3 border-0 shadow-sm" style="padding: 10px 14px; background: #F8FAFC;">
                            </div>
                            <div class="col-12 d-flex gap-2">
                                <button type="submit" class="btn rounded-pill fw-semibold text-white"
                                        style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); border: none; padding: 10px 24px;">
                                    <i class="fas fa-save me-1"></i> Ajouter la période
                                </button>
                                <button type="reset" class="btn rounded-pill fw-semibold"
                                        style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none; padding: 10px 20px;">
                                    <i class="fas fa-undo me-1"></i> Réinitialiser
                                </button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>

            <!-- ===== LISTE DES PÉRIODES ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-list me-2" style="color: #D4AF37;"></i> Liste des périodes
                        </h6>
                        <span class="badge rounded-pill fw-semibold"
                              style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.7rem; padding: 5px 14px;">
                            <?= (int)$total_periodes ?>
                        </span>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none;">ID</th>
                                    <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none;">Type</th>
                                    <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none;">Année</th>
                                    <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none;">Libellé</th>
                                    <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none;">Date début</th>
                                    <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none;">Date fin</th>
                                    <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none;">Statut</th>
                                    <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none; text-align: right;">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if(count($periodes) > 0): ?>
                                    <?php foreach($periodes as $periode): ?>
                                    <tr style="<?= $periode['actif'] == 1 ? 'background: #F0FDF4;' : '' ?>">
                                        <td><strong style="color: #0A2540;">#<?= $periode['id_periode'] ?></strong></td>
                                        <td>
                                            <span class="badge rounded-pill fw-semibold"
                                                  style="background: <?= getTypeBadgeClass($periode['type']) === 'primary' ? '#DBEAFE' : (getTypeBadgeClass($periode['type']) === 'success' ? '#DCFCE7' : '#FEF3C7') ?>;
                                                         color: <?= getTypeBadgeClass($periode['type']) === 'primary' ? '#1E40AF' : (getTypeBadgeClass($periode['type']) === 'success' ? '#166534' : '#92400E') ?>;
                                                         font-size: 0.7rem; padding: 5px 12px;">
                                                <?= getTypeLabel($periode['type']) ?>
                                            </span>
                                        </td>
                                        <td class="small text-secondary"><?= htmlspecialchars($periode['annee_libelle'] ?? 'N/A') ?></td>
                                        <td><strong style="color: #0A2540;"><?= htmlspecialchars($periode['libelle']) ?></strong></td>
                                        <td class="small text-secondary"><?= $periode['date_debut'] ? date('d/m/Y', strtotime($periode['date_debut'])) : '-' ?></td>
                                        <td class="small text-secondary"><?= $periode['date_fin'] ? date('d/m/Y', strtotime($periode['date_fin'])) : '-' ?></td>
                                        <td>
                                            <span class="badge rounded-pill fw-semibold"
                                                  style="background: <?= $periode['actif'] ? '#DCFCE7' : '#FEE2E2' ?>;
                                                         color: <?= $periode['actif'] ? '#166534' : '#991B1B' ?>;
                                                         font-size: 0.7rem; padding: 5px 12px;">
                                                <?= $periode['actif'] ? 'Active' : 'Inactive' ?>
                                            </span>
                                        </td>
                                        <td class="text-end">
                                            <div class="d-inline-flex gap-1">
                                                <button class="btn btn-sm rounded-3"
                                                        style="background: #DBEAFE; color: #1E40AF; border: none;"
                                                        data-bs-toggle="modal"
                                                        data-bs-target="#modifierModal"
                                                        data-id="<?= $periode['id_periode'] ?>"
                                                        data-type="<?= $periode['type'] ?>"
                                                        data-id_annee="<?= $periode['id_annee'] ?>"
                                                        data-libelle="<?= htmlspecialchars($periode['libelle'], ENT_QUOTES, 'UTF-8') ?>"
                                                        data-date_debut="<?= $periode['date_debut'] ?>"
                                                        data-date_fin="<?= $periode['date_fin'] ?>"
                                                        data-actif="<?= $periode['actif'] ?>"
                                                        title="Modifier">
                                                    <i class="fas fa-edit"></i>
                                                </button>
                                                <a href="?supprimer=1&id=<?= $periode['id_periode'] ?>"
                                                   class="btn btn-sm rounded-3"
                                                   style="background: #FEE2E2; color: #991B1B; border: none;"
                                                   onclick="return confirm('Supprimer définitivement cette période ?')"
                                                   title="Supprimer">
                                                    <i class="fas fa-trash"></i>
                                                </a>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="8" class="text-center py-5">
                                            <i class="fas fa-calendar-alt" style="font-size: 3rem; color: #CBD5E1;"></i>
                                            <h6 class="mt-3 fw-bold" style="color: #0A2540;">Aucune période enregistrée</h6>
                                            <p class="text-secondary small mb-0">Commencez par ajouter une période.</p>
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- ===== FOOTER ===== -->
            <div class="text-center text-secondary py-4 mt-4 border-top">
                <small>&copy; <?= date('Y') ?> Centre Scolaire Henri Asnath — Tous droits réservés</small>
            </div>

        </div>
    </main>
</div>

<!-- ===== MODAL MODIFIER ===== -->
<div class="modal fade" id="modifierModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 rounded-4 shadow">
            <div class="modal-header border-bottom" style="border-color: #E2E8F0 !important;">
                <h5 class="modal-title fw-bold" style="color: #0A2540; font-family: 'Playfair Display', serif;">
                    <i class="fas fa-edit me-2" style="color: #D4AF37;"></i> Modifier la période
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST" id="modifierPeriodeForm">
                <div class="modal-body">
                    <input type="hidden" name="action" value="modifier_periode">
                    <input type="hidden" name="id_periode" id="edit-id">
                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">Type *</label>
                            <select name="type" id="edit-type" class="form-select rounded-3 border-0 shadow-sm" style="padding: 10px 14px; background: #F8FAFC;" required>
                                <option value="">-- Sélectionner --</option>
                                <?php foreach($types_periodes as $type): ?>
                                <option value="<?= $type ?>"><?= getTypeLabel($type) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">Année scolaire *</label>
                            <select name="id_annee" id="edit-id_annee" class="form-select rounded-3 border-0 shadow-sm" style="padding: 10px 14px; background: #F8FAFC;" required>
                                <option value="">-- Sélectionner --</option>
                                <?php foreach($annees as $annee): ?>
                                <option value="<?= $annee['id_annee'] ?>">
                                    <?= htmlspecialchars($annee['libelle']) ?>
                                    <?= isset($annee['active']) && $annee['active'] == 1 ? '(Active)' : '' ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">Libellé *</label>
                            <input type="text" name="libelle" id="edit-libelle" class="form-control rounded-3 border-0 shadow-sm"
                                   style="padding: 10px 14px; background: #F8FAFC;" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">Date début</label>
                            <input type="date" name="date_debut" id="edit-date_debut" class="form-control rounded-3 border-0 shadow-sm"
                                   style="padding: 10px 14px; background: #F8FAFC;">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">Date fin</label>
                            <input type="date" name="date_fin" id="edit-date_fin" class="form-control rounded-3 border-0 shadow-sm"
                                   style="padding: 10px 14px; background: #F8FAFC;">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">Active</label>
                            <div class="form-check form-switch mt-2">
                                <input class="form-check-input" type="checkbox" name="actif" id="edit-actif" value="1">
                                <label class="form-check-label small" for="edit-actif">Activer cette période</label>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer border-top" style="border-color: #E2E8F0 !important;">
                    <button type="button" class="btn rounded-pill fw-semibold" data-bs-dismiss="modal"
                            style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none; padding: 10px 20px;">
                        Annuler
                    </button>
                    <button type="submit" class="btn rounded-pill fw-semibold"
                            style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 10px 24px;">
                        <i class="fas fa-save me-1"></i> Enregistrer
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ===== BOOTSTRAP JS ===== -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
    // ===== MODAL MODIFICATION =====
    const modifierModal = document.getElementById('modifierModal');
    modifierModal?.addEventListener('show.bs.modal', function(event) {
        const button = event.relatedTarget;
        if (!button) return;
        document.getElementById('edit-id').value = button.dataset.id || '';
        document.getElementById('edit-type').value = button.dataset.type || '';
        document.getElementById('edit-id_annee').value = button.dataset.id_annee || '';
        document.getElementById('edit-libelle').value = button.dataset.libelle || '';
        document.getElementById('edit-date_debut').value = button.dataset.date_debut || '';
        document.getElementById('edit-date_fin').value = button.dataset.date_fin || '';
        document.getElementById('edit-actif').checked = button.dataset.actif == '1';
    });
</script>
</body>
</html>