<?php
// admin_utilisateurs.php - Gestion des membres de l'administration
session_start();

if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// Vérifier que l'utilisateur a le rôle PROMOTEUR
$stmt = $pdo->prepare("
    SELECT r.nom_role 
    FROM utilisateurs u 
    JOIN roles r ON u.id_role = r.id_role 
    WHERE u.id_utilisateur = ?
");
$stmt->execute([$_SESSION['user_id']]);
$role = $stmt->fetch();

if(!$role || $role['nom_role'] !== 'PROMOTEUR') {
    header('Location: acces_refuse.php');
    exit;
}

// Récupérer les infos de l'utilisateur
$stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ?");
$stmt->execute([$_SESSION['user_id']]);
$user = $stmt->fetch();

// ===== FONCTION DE GÉNÉRATION D'IDENTIFIANT =====
function genererIdentifiant($pdo, $role_nom) {
    $prefix = $role_nom;
    $stmt = $pdo->prepare("
        SELECT MAX(CAST(SUBSTRING(identifiant, LENGTH(?) + 1) AS UNSIGNED)) as max_num 
        FROM utilisateurs 
        WHERE identifiant LIKE ?
    ");
    $stmt->execute([$prefix, $prefix . '%']);
    $result = $stmt->fetch();
    $next_num = ($result['max_num'] ?? 0) + 1;
    $numero = str_pad($next_num, 3, '0', STR_PAD_LEFT);
    return $prefix . $numero;
}

// ===== TRAITEMENT DES FORMULAIRES =====
$message = '';
$erreur = '';

// Ajouter un utilisateur
if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'ajouter') {
    $nom = trim($_POST['nom'] ?? '');
    $prenom = trim($_POST['prenom'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $telephone = trim($_POST['telephone'] ?? '');
    $id_role = isset($_POST['id_role']) ? (int)$_POST['id_role'] : 0;
    $mot_de_passe = $_POST['mot_de_passe'] ?? '';
    $cycle = !empty($_POST['cycle']) ? $_POST['cycle'] : null;
    
    if(empty($nom) || empty($prenom) || empty($id_role) || empty($mot_de_passe)) {
        $erreur = 'Veuillez remplir tous les champs obligatoires (*).';
    } else {
        $stmt = $pdo->prepare("SELECT nom_role FROM roles WHERE id_role = ?");
        $stmt->execute([$id_role]);
        $role_data = $stmt->fetch();
        $role_nom = $role_data['nom_role'] ?? '';
        
        $roles_autorises = ['PROMOTEUR', 'DG', 'DGA', 'DAF'];
        if(!in_array($role_nom, $roles_autorises)) {
            $erreur = 'Seuls les rôles PROMOTEUR, DG, DGA et DAF peuvent être ajoutés ici.';
        } else {
            $identifiant = genererIdentifiant($pdo, $role_nom);

            $stmt = $pdo->prepare("SELECT COUNT(*) FROM utilisateurs WHERE identifiant = ?");
            $stmt->execute([$identifiant]);
            if($stmt->fetchColumn() > 0) {
                $identifiant .= rand(1, 9);
            }
            
            // Vérifier l'email (si fourni)
            if(!empty($email)) {
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM utilisateurs WHERE email = ?");
                $stmt->execute([$email]);
                if($stmt->fetchColumn() > 0) {
                    $erreur = 'Cet email est déjà utilisé.';
                }
            }
            
            if(empty($erreur)) {
                try {
                    $hash = password_hash($mot_de_passe, PASSWORD_DEFAULT);
                    
                    // ✅ CRUCIAL : chaîne vide → NULL (permet plusieurs vides avec UNIQUE)
                    $email_db     = ($email !== '')     ? $email     : null;
                    $telephone_db = ($telephone !== '') ? $telephone : null;
                    
                    $stmt = $pdo->prepare("
                        INSERT INTO utilisateurs 
                            (identifiant, nom, prenom, email, telephone, mot_de_passe, id_role, cycle, actif)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)
                    ");
                    $stmt->execute([$identifiant, $nom, $prenom, $email_db, $telephone_db, $hash, $id_role, $cycle]);
                    
                    $message = "Utilisateur ajouté avec succès ! Identifiant : <strong>" . htmlspecialchars($identifiant) . "</strong>";
                } catch (PDOException $e) {
                    if ($e->getCode() == 23000) {
                        $erreur = "Cet email est déjà utilisé par un autre compte.";
                    } else {
                        $erreur = "Erreur lors de l'ajout : " . htmlspecialchars($e->getMessage());
                    }
                }
            }
        }
    }
}

// Activer/Désactiver/Supprimer
if(isset($_GET['action']) && isset($_GET['id'])) {
    $id = (int)$_GET['id'];
    $action = $_GET['action'];
    
    if($action == 'activer') {
        $stmt = $pdo->prepare("UPDATE utilisateurs SET actif = 1 WHERE id_utilisateur = ?");
        $stmt->execute([$id]);
        $message = 'Utilisateur activé avec succès.';
    } elseif($action == 'desactiver') {
        $stmt = $pdo->prepare("UPDATE utilisateurs SET actif = 0 WHERE id_utilisateur = ?");
        $stmt->execute([$id]);
        $message = 'Utilisateur désactivé avec succès.';
    } elseif($action == 'supprimer') {
        if($id != $_SESSION['user_id']) {
            $stmt = $pdo->prepare("DELETE FROM utilisateurs WHERE id_utilisateur = ?");
            $stmt->execute([$id]);
            $message = 'Utilisateur supprimé avec succès.';
        } else {
            $erreur = 'Vous ne pouvez pas supprimer votre propre compte.';
        }
    }
}

// ===== RÉCUPÉRATION DES DONNÉES =====
$stmt = $pdo->query("
    SELECT u.*, r.nom_role 
    FROM utilisateurs u
    JOIN roles r ON u.id_role = r.id_role
    ORDER BY u.date_creation DESC
");
$utilisateurs = $stmt->fetchAll();

$stmt = $pdo->prepare("
    SELECT * FROM roles 
    WHERE nom_role IN ('PROMOTEUR', 'DG', 'DGA', 'DAF')
    ORDER BY nom_role
");
$stmt->execute();
$roles = $stmt->fetchAll();

$cycles = ['PRESCOLAIRE', 'PRIMAIRE', 'COLLEGE'];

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
$lien_dashboard = lienTableauDeBord($role['nom_role'] ?? '');

// ===== VARIABLES POUR LA SIDEBAR =====
$current_page = basename($_SERVER['PHP_SELF']);

$total_actualites = 0;
try {
    $total_actualites = (int)$pdo->query("SELECT COUNT(*) FROM actualites WHERE publie = 1")->fetchColumn();
} catch (PDOException $e) { $total_actualites = 0; }

$non_lus = 0;
try {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE id_destinataire = ? AND lu = 0");
    $stmt->execute([$_SESSION['user_id']]);
    $non_lus = (int)$stmt->fetchColumn();
} catch (PDOException $e) { $non_lus = 0; }

$sidebar_stats = [
    'eleves'       => 0,
    'classes'      => 0,
    'personnel'    => 0,
    'enseignants'  => 0,
    'utilisateurs' => count($utilisateurs),
];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestion des utilisateurs - Centre Scolaire Henri Asnath</title>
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
            <?php
            $stats_original = $stats ?? null;
            $stats          = $sidebar_stats;
            include 'sidebar_admin_content.php';
            $stats          = $stats_original;
            ?>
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
                    <?= strtoupper(substr($user['prenom'] ?? 'A', 0, 1) . substr($user['nom'] ?? 'U', 0, 1)) ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= htmlspecialchars(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? 'Utilisateur')) ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        <?= htmlspecialchars($role['nom_role'] ?? 'Administrateur') ?>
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
                            <i class="fas fa-user-cog me-2" style="color: #D4AF37;"></i>
                            Gestion des utilisateurs
                        </h4>
                        <p class="text-secondary small mb-0">
                            Gérez les membres de l'administration de l'établissement
                        </p>
                    </div>
                </div>

                <div class="d-flex align-items-center gap-2 flex-wrap">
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
                    <span class="small fw-medium flex-grow-1"><?= $message ?></span>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>
            <?php if($erreur): ?>
                <div class="alert border-0 rounded-3 d-flex align-items-center mb-3"
                     style="background: #FEE2E2; color: #991B1B; border-left: 4px solid #DC2626 !important;">
                    <i class="fas fa-exclamation-circle me-2"></i>
                    <span class="small fw-medium flex-grow-1"><?= $erreur ?></span>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <!-- ===== STATISTIQUES ===== -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-md-4">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Total
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 1.1rem;">
                                <i class="fas fa-users"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;">
                            <?= count($utilisateurs) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Membres inscrits</div>
                    </div>
                </div>

                <div class="col-6 col-md-4">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Actifs
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.1rem;">
                                <i class="fas fa-user-check"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #059669; letter-spacing: -0.5px;">
                            <?php
                            $actifs = 0;
                            foreach ($utilisateurs as $u) { if ($u['actif']) $actifs++; }
                            echo $actifs;
                            ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Comptes actifs</div>
                    </div>
                </div>

                <div class="col-6 col-md-4">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Inactifs
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(220, 38, 38, 0.12); color: #DC2626; font-size: 1.1rem;">
                                <i class="fas fa-user-slash"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #DC2626; letter-spacing: -0.5px;">
                            <?= count($utilisateurs) - $actifs ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Comptes désactivés</div>
                    </div>
                </div>
            </div>

            <!-- ===== FORMULAIRE D'AJOUT ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-header bg-white border-bottom py-3 px-4" style="border-color: #F1F5F9 !important;">
                    <h6 class="fw-bold mb-0" style="color: #0A2540;">
                        <i class="fas fa-plus-circle me-2" style="color: #D4AF37;"></i>
                        Ajouter un membre de l'administration
                    </h6>
                </div>
                <div class="card-body p-4">

                    <div class="alert border-0 rounded-3 mb-4 d-flex align-items-start"
                         style="background: #DBEAFE; color: #1E40AF;">
                        <i class="fas fa-info-circle me-2 mt-1"></i>
                        <div class="small">
                            L'identifiant sera généré automatiquement selon le format :
                            <strong style="font-family: 'Courier New', monospace; color: #0A2540;">[RÔLE][NUMÉRO]</strong>
                            <br>
                            <span class="text-secondary">Exemple : <strong>DG001</strong> pour le premier Directeur Général ajouté.</span>
                        </div>
                    </div>

                    <form method="POST">
                        <input type="hidden" name="action" value="ajouter">
                        <div class="row g-3">
                            <div class="col-md-3">
                                <label class="form-label fw-semibold small text-uppercase"
                                       style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                    <i class="fas fa-barcode me-1" style="color: #D4AF37;"></i>Identifiant
                                </label>
                                <input type="text" class="form-control rounded-3"
                                       value="Généré automatiquement" disabled
                                       style="background: #F1F5F9; border: 2px solid #E2E8F0; padding: 10px 14px;">
                                <input type="hidden" name="identifiant" value="">
                            </div>

                            <div class="col-md-3">
                                <label class="form-label fw-semibold small text-uppercase"
                                       style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                    <i class="fas fa-user me-1" style="color: #D4AF37;"></i>Nom <span class="text-danger">*</span>
                                </label>
                                <input type="text" name="nom" placeholder="Entrez le nom" required
                                       class="form-control rounded-3"
                                       style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                            </div>

                            <div class="col-md-3">
                                <label class="form-label fw-semibold small text-uppercase"
                                       style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                    <i class="fas fa-user me-1" style="color: #D4AF37;"></i>Prénom <span class="text-danger">*</span>
                                </label>
                                <input type="text" name="prenom" placeholder="Entrez le prénom" required
                                       class="form-control rounded-3"
                                       style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                            </div>

                            <div class="col-md-3">
                                <label class="form-label fw-semibold small text-uppercase"
                                       style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                    <i class="fas fa-lock me-1" style="color: #D4AF37;"></i>Mot de passe <span class="text-danger">*</span>
                                </label>
                                <input type="password" name="mot_de_passe" placeholder="Entrez un mot de passe" required
                                       class="form-control rounded-3"
                                       style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                            </div>

                            <div class="col-md-4">
                                <label class="form-label fw-semibold small text-uppercase"
                                       style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                    <i class="fas fa-envelope me-1" style="color: #D4AF37;"></i>Email
                                </label>
                                <input type="email" name="email" placeholder="exemple@email.ci"
                                       class="form-control rounded-3"
                                       style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                            </div>

                            <div class="col-md-4">
                                <label class="form-label fw-semibold small text-uppercase"
                                       style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                    <i class="fas fa-phone me-1" style="color: #D4AF37;"></i>Téléphone
                                </label>
                                <input type="text" name="telephone" placeholder="05 55 55 55 55"
                                       class="form-control rounded-3"
                                       style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                            </div>

                            <div class="col-md-4">
                                <label class="form-label fw-semibold small text-uppercase"
                                       style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                    <i class="fas fa-user-tag me-1" style="color: #D4AF37;"></i>Rôle <span class="text-danger">*</span>
                                </label>
                                <select name="id_role" required
                                        class="form-select rounded-3"
                                        style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                                    <option value="">-- Sélectionner un rôle --</option>
                                    <?php foreach($roles as $role_item): ?>
                                        <option value="<?= $role_item['id_role'] ?>">
                                            <?= htmlspecialchars($role_item['nom_role']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="col-12">
                                <button type="submit" class="btn rounded-pill fw-semibold text-white px-4"
                                        style="background: #0A2540; border: none; padding: 10px 24px;">
                                    <i class="fas fa-user-plus me-1" style="color: #D4AF37;"></i> Ajouter l'utilisateur
                                </button>
                                <button type="reset" class="btn rounded-pill fw-semibold px-4 ms-2"
                                        style="background: #F1F5F9; color: #64748B; border: none; padding: 10px 24px;">
                                    <i class="fas fa-undo me-1"></i> Réinitialiser
                                </button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>

            <!-- ===== LISTE DES UTILISATEURS ===== -->
            <div class="card border-0 rounded-4 shadow-sm">
                <div class="card-body p-4">

                    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-list me-2" style="color: #D4AF37;"></i>
                            Membres de l'administration
                        </h6>
                        <span class="badge rounded-pill fw-semibold"
                              style="background: rgba(10, 37, 64, 0.08); color: #0A2540; padding: 6px 14px;">
                            <?= count($utilisateurs) ?> membres
                        </span>
                    </div>

                    <?php if(count($utilisateurs) > 0): ?>
                        <div class="table-responsive">
                            <table class="table align-middle mb-0">
                                <thead>
                                    <tr class="border-bottom">
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Identifiant</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Nom complet</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Rôle</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Contact</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Statut</th>
                                        <th class="text-end text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach($utilisateurs as $utilisateur): ?>
                                        <tr class="border-bottom">
                                            <td>
                                                <strong style="color: #0A2540; font-size: 0.85rem;">
                                                    <?= htmlspecialchars($utilisateur['identifiant']) ?>
                                                </strong>
                                            </td>
                                            <td style="font-size: 0.9rem;">
                                                <?= htmlspecialchars($utilisateur['prenom'] . ' ' . $utilisateur['nom']) ?>
                                            </td>
                                            <td>
                                                <span class="badge rounded-pill fw-semibold"
                                                      style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.7rem; padding: 5px 12px;">
                                                    <?= htmlspecialchars($utilisateur['nom_role']) ?>
                                                </span>
                                                <?php if(!empty($utilisateur['cycle'])): ?>
                                                    <div class="small text-secondary mt-1">
                                                        <?= htmlspecialchars($utilisateur['cycle']) ?>
                                                    </div>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <div class="small text-secondary">
                                                    <?php if(!empty($utilisateur['email'])): ?>
                                                        <div><i class="fas fa-envelope me-1"></i><?= htmlspecialchars($utilisateur['email']) ?></div>
                                                    <?php endif; ?>
                                                    <?php if(!empty($utilisateur['telephone'])): ?>
                                                        <div><i class="fas fa-phone me-1"></i><?= htmlspecialchars($utilisateur['telephone']) ?></div>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                            <td>
                                                <span class="badge rounded-pill fw-semibold"
                                                      style="background: <?= $utilisateur['actif'] ? '#DCFCE7' : '#FEE2E2' ?>;
                                                             color: <?= $utilisateur['actif'] ? '#166534' : '#991B1B' ?>;
                                                             font-size: 0.7rem; padding: 5px 12px;">
                                                    <?= $utilisateur['actif'] ? 'Actif' : 'Inactif' ?>
                                                </span>
                                            </td>
                                            <td class="text-end">
                                                <div class="d-inline-flex gap-1">
                                                    <?php if($utilisateur['id_utilisateur'] != $_SESSION['user_id']): ?>
                                                        <?php if($utilisateur['actif']): ?>
                                                            <a href="?action=desactiver&id=<?= $utilisateur['id_utilisateur'] ?>"
                                                               class="btn btn-sm rounded-3"
                                                               style="background: #FEF3C7; color: #92400E; border: none;"
                                                               onclick="return confirm('Désactiver cet utilisateur ?')"
                                                               title="Désactiver">
                                                                <i class="fas fa-pause"></i>
                                                            </a>
                                                        <?php else: ?>
                                                            <a href="?action=activer&id=<?= $utilisateur['id_utilisateur'] ?>"
                                                               class="btn btn-sm rounded-3"
                                                               style="background: #DCFCE7; color: #166534; border: none;"
                                                               title="Activer">
                                                                <i class="fas fa-play"></i>
                                                            </a>
                                                        <?php endif; ?>
                                                        <a href="?action=supprimer&id=<?= $utilisateur['id_utilisateur'] ?>"
                                                           class="btn btn-sm rounded-3"
                                                           style="background: #FEE2E2; color: #DC2626; border: none;"
                                                           onclick="return confirm('Supprimer définitivement cet utilisateur ?')"
                                                           title="Supprimer">
                                                            <i class="fas fa-trash-alt"></i>
                                                        </a>
                                                    <?php else: ?>
                                                        <span class="badge rounded-pill fw-semibold"
                                                              style="background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 0.7rem; padding: 5px 12px;">
                                                            <i class="fas fa-crown me-1"></i>Vous
                                                        </span>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <div class="text-center py-5" style="color: #94A3B8;">
                            <i class="fas fa-users d-block mb-3" style="font-size: 3rem; color: #CBD5E1;"></i>
                            <h5 class="fw-bold" style="color: #0A2540;">Aucun utilisateur enregistré</h5>
                            <p class="small mb-0">Ajoutez un premier membre avec le formulaire ci-dessus.</p>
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

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>