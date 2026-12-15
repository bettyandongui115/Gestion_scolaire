<?php
// admin_dg_personnel.php - Gestion du personnel (DG/DGA/Promoteur)
session_start();

// Vérifier si l'utilisateur est connecté
if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// Vérifier que l'utilisateur a le rôle DG, DGA ou PROMOTEUR
$stmt = $pdo->prepare("
    SELECT r.nom_role 
    FROM utilisateurs u 
    JOIN roles r ON u.id_role = r.id_role 
    WHERE u.id_utilisateur = ?
");
$stmt->execute([$_SESSION['user_id']]);
$role = $stmt->fetch();

if(!$role || !in_array($role['nom_role'], ['DG', 'DGA', 'PROMOTEUR'])) {
    header('Location: acces_refuse.php');
    exit;
}

// Récupérer les infos de l'utilisateur
$stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ?");
$stmt->execute([$_SESSION['user_id']]);
$user = $stmt->fetch();

// ===== VÉRIFIER QUE LA COLONNE situation EXISTE =====
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM personnel_administratif LIKE 'situation'");
    $colonne_existe = $stmt->fetch();
    
    if(!$colonne_existe) {
        $pdo->exec("ALTER TABLE personnel_administratif ADD COLUMN situation ENUM('stagiaire', 'titulaire') NOT NULL DEFAULT 'titulaire' AFTER actif");
    }
} catch(PDOException $e) {}

// ===== FONCTIONS DE GÉNÉRATION =====

// Générer un matricule pour personnel administratif
function genererMatriculePersonnel($pdo) {
    $stmt = $pdo->query("
        SELECT matricule FROM personnel_administratif 
        WHERE matricule LIKE 'ADM%' 
        ORDER BY id_personnel DESC LIMIT 1
    ");
    $last = $stmt->fetch();

    if($last) {
        $num = (int) substr($last['matricule'], -4) + 1;
        return 'ADM' . str_pad($num, 4, '0', STR_PAD_LEFT);
    } else {
        return 'ADM0001';
    }
}

// Générer un identifiant pour la direction (format : [RÔLE][NUMÉRO], ex: DG001)
function genererIdentifiantDirection($pdo, $role_nom) {
    $prefix = $role_nom; // DG, DGA, DAF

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

// === AJOUTER UN PERSONNEL ADMINISTRATIF ===
if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'ajouter_personnel') {
    $nom = trim($_POST['nom']);
    $prenom = trim($_POST['prenom']);
    $telephone = trim($_POST['telephone']);
    $email = trim($_POST['email']);
    $fonction = trim($_POST['fonction']);
    $date_embauche = $_POST['date_embauche'] ?? date('Y-m-d');
    $cycle = ($fonction === 'Responsable pédagogique' && !empty($_POST['cycle'])) ? $_POST['cycle'] : null;
    $situation = $_POST['situation'] ?? 'titulaire';
    
    // Mot de passe par défaut
    $mot_de_passe_hash = password_hash('password123', PASSWORD_DEFAULT);

    if(empty($nom) || empty($prenom) || empty($fonction)) {
        $erreur = 'Veuillez remplir tous les champs obligatoires.';
    } elseif($fonction === 'Responsable pédagogique' && empty($cycle)) {
        $erreur = 'Veuillez sélectionner un cycle pour un responsable pédagogique.';
    } else {
        // ===== DÉTERMINER LE RÔLE SELON LA FONCTION =====
        $id_role = null;
        
        // Correspondance fonction → rôle
        $correspondance_roles = [
            'Superviseur' => 'SUPERVISEUR',
            'Directeur des études' => 'DIRECTEUR_ETUDES',
            'Responsable pédagogique' => 'RESPONSABLE_PEDAGOGIQUE',
            'Comptable' => 'COMPTABLE',
            'Agent d\'entretien' => 'AGENT_ENTRETIEN',
            'Agent de sécurité' => 'AGENT_SECURITE',
            'Cantinière' => 'CANTINIERE',
            'Surveillant général' => 'SURVEILLANT_GENERAL',
            'Surveillant adjoint' => 'SURVEILLANT_ADJOINT',
            'Gestionnaire' => 'GESTIONNAIRE'
        ];
        
        // Récupérer l'id du rôle correspondant
        if(isset($correspondance_roles[$fonction])) {
            $nom_role = $correspondance_roles[$fonction];
            $stmt = $pdo->prepare("SELECT id_role FROM roles WHERE nom_role = ?");
            $stmt->execute([$nom_role]);
            $role = $stmt->fetch();
            if($role) {
                $id_role = $role['id_role'];
            }
        }
        
        // Si aucun rôle trouvé, attribuer SUPERVISEUR par défaut
        if(!$id_role) {
            $stmt = $pdo->prepare("SELECT id_role FROM roles WHERE nom_role = 'SUPERVISEUR'");
            $stmt->execute();
            $role = $stmt->fetch();
            $id_role = $role['id_role'] ?? null;
        }
        
        if(!$id_role) {
            $erreur = 'Erreur : aucun rôle trouvé pour cette fonction.';
        } else {
            // Générer le matricule automatiquement
            $matricule = genererMatriculePersonnel($pdo);
            
            // Insertion avec mot_de_passe, id_role et situation
            $stmt = $pdo->prepare("
                INSERT INTO personnel_administratif (matricule, nom, prenom, telephone, email, fonction, cycle, date_embauche, actif, situation, mot_de_passe, id_role)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?)
            ");
            $stmt->execute([$matricule, $nom, $prenom, $telephone, $email, $fonction, $cycle, $date_embauche, $situation, $mot_de_passe_hash, $id_role]);
            
            // Récupérer le nom du rôle pour le message
            $stmt = $pdo->prepare("SELECT nom_role FROM roles WHERE id_role = ?");
            $stmt->execute([$id_role]);
            $role_nom = $stmt->fetch()['nom_role'] ?? 'SUPERVISEUR';
            
            $message = "Personnel ajouté avec succès ! Matricule : <strong>$matricule</strong> (Rôle: $role_nom, Situation: $situation, Mot de passe: password123)";
        }
    }
}

// === MODIFIER UN PERSONNEL ADMINISTRATIF ===
if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'modifier_personnel') {
    $id = (int)$_POST['id_personnel'];
    $nom = trim($_POST['nom']);
    $prenom = trim($_POST['prenom']);
    $telephone = trim($_POST['telephone']);
    $email = trim($_POST['email']);
    $fonction = trim($_POST['fonction']);
    $date_embauche = $_POST['date_embauche'];
    $cycle = ($fonction === 'Responsable pédagogique' && !empty($_POST['cycle'])) ? $_POST['cycle'] : null;
    $actif = isset($_POST['actif']) ? 1 : 0;
    $situation = $_POST['situation'] ?? 'titulaire';
    
    if(empty($nom) || empty($prenom) || empty($fonction)) {
        $erreur = 'Veuillez remplir tous les champs obligatoires.';
    } else {
        $stmt = $pdo->prepare("
            UPDATE personnel_administratif 
            SET nom = ?, prenom = ?, telephone = ?, email = ?, fonction = ?, cycle = ?, date_embauche = ?, actif = ?, situation = ?
            WHERE id_personnel = ?
        ");
        $stmt->execute([$nom, $prenom, $telephone, $email, $fonction, $cycle, $date_embauche, $actif, $situation, $id]);
        $message = 'Personnel modifié avec succès !';
    }
}

// === AJOUTER UN MEMBRE DE LA DIRECTION ===
if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'ajouter_direction') {
    $nom = trim($_POST['nom']);
    $prenom = trim($_POST['prenom']);
    $email = trim($_POST['email']);
    $telephone = trim($_POST['telephone']);
    $fonction = trim($_POST['fonction_direction']);
    $mot_de_passe = $_POST['mot_de_passe_direction'] ?? 'password123';
    $date_nomination = $_POST['date_nomination'] ?? date('Y-m-d');

    if(empty($nom) || empty($prenom) || empty($fonction)) {
        $erreur = 'Veuillez remplir tous les champs obligatoires.';
    } else {
        if($fonction == 'PROMOTEUR') {
            $erreur = 'Seul le Promoteur peut ajouter un nouveau Promoteur.';
        } else {
            $stmt = $pdo->prepare("SELECT id_role FROM roles WHERE nom_role = ?");
            $stmt->execute([$fonction]);
            $id_role = $stmt->fetch()['id_role'] ?? null;

            if(!$id_role) {
                $erreur = 'Rôle invalide.';
            } else {
                $identifiant = genererIdentifiantDirection($pdo, $fonction);

                $stmt = $pdo->prepare("SELECT COUNT(*) FROM utilisateurs WHERE identifiant = ?");
                $stmt->execute([$identifiant]);
                if($stmt->fetchColumn() > 0) {
                    $identifiant .= rand(1, 9);
                }

                $hash = password_hash($mot_de_passe, PASSWORD_DEFAULT);

                $stmt = $pdo->prepare("
                    INSERT INTO utilisateurs (identifiant, nom, prenom, email, telephone, mot_de_passe, id_role, actif)
                    VALUES (?, ?, ?, ?, ?, ?, ?, 1)
                ");
                $stmt->execute([$identifiant, $nom, $prenom, $email, $telephone, $hash, $id_role]);

                $message = "Membre de la direction ajouté ! Identifiant : <strong>$identifiant</strong> (Mot de passe: $mot_de_passe)";
            }
        }
    }
}

// === MODIFIER UN MEMBRE DE LA DIRECTION ===
if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'modifier_direction') {
    $id = (int)$_POST['id_utilisateur'];
    $nom = trim($_POST['nom']);
    $prenom = trim($_POST['prenom']);
    $email = trim($_POST['email']);
    $telephone = trim($_POST['telephone']);
    $actif = isset($_POST['actif']) ? 1 : 0;
    
    if(empty($nom) || empty($prenom)) {
        $erreur = 'Veuillez remplir tous les champs obligatoires.';
    } else {
        $stmt = $pdo->prepare("
            UPDATE utilisateurs 
            SET nom = ?, prenom = ?, email = ?, telephone = ?, actif = ?
            WHERE id_utilisateur = ?
        ");
        $stmt->execute([$nom, $prenom, $email, $telephone, $actif, $id]);
        $message = 'Membre de la direction modifié avec succès !';
    }
}

// === ACTIVER/DÉSACTIVER UN PERSONNEL ADMINISTRATIF ===
if(isset($_GET['action_per']) && isset($_GET['id'])) {
    $id = (int)$_GET['id'];
    $action = $_GET['action_per'];

    if($action == 'activer') {
        $stmt = $pdo->prepare("UPDATE personnel_administratif SET actif = 1 WHERE id_personnel = ?");
        $stmt->execute([$id]);
        $message = 'Personnel activé.';
    } elseif($action == 'desactiver') {
        $stmt = $pdo->prepare("UPDATE personnel_administratif SET actif = 0 WHERE id_personnel = ?");
        $stmt->execute([$id]);
        $message = 'Personnel désactivé.';
    }
}

// === SUPPRIMER UN PERSONNEL ADMINISTRATIF ===
if(isset($_GET['supprimer_per']) && isset($_GET['id'])) {
    $id = (int)$_GET['id'];
    $stmt = $pdo->prepare("DELETE FROM personnel_administratif WHERE id_personnel = ?");
    $stmt->execute([$id]);
    $message = 'Personnel supprimé.';
}

// ===== RÉCUPÉRATION DES DONNÉES =====

// Tous les personnels administratifs
$stmt = $pdo->query("
    SELECT * FROM personnel_administratif 
    ORDER BY nom ASC
");
$personnel = $stmt->fetchAll();

// Membres de la direction (DG/DGA/DAF)
$roles_direction = ['DG', 'DGA', 'DAF'];
$placeholders = implode(',', array_fill(0, count($roles_direction), '?'));
$stmt = $pdo->prepare("
    SELECT u.*, r.nom_role 
    FROM utilisateurs u
    JOIN roles r ON u.id_role = r.id_role
    WHERE r.nom_role IN ($placeholders) AND u.actif = 1
    ORDER BY r.nom_role, u.nom
");
$stmt->execute($roles_direction);
$direction = $stmt->fetchAll();

// Statistiques
$stmt = $pdo->query("SELECT COUNT(*) as total FROM personnel_administratif WHERE actif = 1");
$total_personnel = $stmt->fetch()['total'] ?? 0;

$stmt = $pdo->query("SELECT COUNT(*) as total FROM utilisateurs WHERE actif = 1");
$total_utilisateurs = $stmt->fetch()['total'] ?? 0;

// Statistiques par situation
$stmt = $pdo->query("SELECT COUNT(*) as total FROM personnel_administratif WHERE situation = 'titulaire' AND actif = 1");
$total_titulaires = $stmt->fetch()['total'] ?? 0;

$stmt = $pdo->query("SELECT COUNT(*) as total FROM personnel_administratif WHERE situation = 'stagiaire' AND actif = 1");
$total_stagiaires = $stmt->fetch()['total'] ?? 0;

// Fonctions disponibles
$fonctions_disponibles = [
    'Superviseur','Directeur des études', 'Responsable pédagogique', 'Comptable','Gestionnaire', 'Surveillant général', 'Agent d\'entretien', 'Agent de sécurité',
    'Cantinière', 'Surveillant adjoint'
];

// Cycles disponibles (pour Responsable pédagogique)
$cycles = ['PRESCOLAIRE', 'PRIMAIRE', 'COLLEGE','LYCEE'];
// ===== LIEN TABLEAU DE BORD SELON LE RÔLE =====
function lienTableauDeBord($role_nom) {
    switch ($role_nom) {
        case 'PROMOTEUR':               return 'admin.php';
        case 'DG':                      return 'admin_dg.php';
        case 'DGA':                     return 'admin_dg.php';
        case 'DAF':                     return 'admin_daf.php';
        case 'RESPONSABLE_PEDAGOGIQUE': return 'admin_responsable_dashboard.php';
        case 'DIRECTEUR_ETUDES':        return 'admin_directeur_etudes.php';
        case 'SURVEILLANT_GENERAL':     return 'admin_surveillant.php';
        case 'SURVEILLANT_ADJOINT':     return 'admin_surveillant.php';
        case 'COMPTABLE':               return 'admin_comptable.php';
        case 'GESTIONNAIRE':
        case 'CAISSE':                  return 'gestionnaire_dashboard.php';
        case 'SUPERVISEUR':             return 'admin_superviseur.php';
        default:                        return 'admin.php';
    }
}
$lien_dashboard = lienTableauDeBord($role_nom ?? $role['nom_role'] ?? '');

// ===== VARIABLES POUR LA SIDEBAR PARTAGÉE =====
$current_page = basename($_SERVER['PHP_SELF']);
$total_actualites = 0;
$non_lus = 0;
try {
    $total_actualites = (int)$pdo->query("SELECT COUNT(*) FROM actualites WHERE publie = 1")->fetchColumn();
} catch (PDOException $e) { $total_actualites = 0; }

try {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE id_destinataire = ? AND lu = 0");
    $stmt->execute([$_SESSION['user_id']]);
    $non_lus = (int)$stmt->fetchColumn();
} catch (PDOException $e) { $non_lus = 0; }

$stats = [
    'eleves'       => 0,
    'classes'      => 0,
    'personnel'    => $total_personnel,
    'enseignants'  => 0,
    'utilisateurs' => $total_utilisateurs,
];

?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestion du personnel - Centre Scolaire Henri Asnath</title>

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
            <?php include 'sidebar_admin_content.php'; ?>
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
                        <?= htmlspecialchars($role['nom_role'] ?? 'Administrateur') ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <?php include 'sidebar_admin_content.php'; ?>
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
                            <i class="fas fa-user-tie me-2" style="color: #D4AF37;"></i>
                            Gestion du personnel
                        </h4>
                        <p class="text-secondary small mb-0">
                            Gérez le personnel administratif et la direction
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
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Personnel
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 1.1rem;">
                                <i class="fas fa-user-cog"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;">
                            <?= number_format($total_personnel) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Personnel admin</div>
                    </div>
                </div>

                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Direction
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(124, 58, 237, 0.12); color: #7C3AED; font-size: 1.1rem;">
                                <i class="fas fa-user-tie"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #7C3AED; letter-spacing: -0.5px;">
                            <?= count($direction) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Membres de la direction</div>
                    </div>
                </div>

                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Titulaires
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.1rem;">
                                <i class="fas fa-user-check"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #059669; letter-spacing: -0.5px;">
                            <?= number_format($total_titulaires) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Personnel titulaire</div>
                    </div>
                </div>

                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Stagiaires
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(245, 158, 11, 0.12); color: #D97706; font-size: 1.1rem;">
                                <i class="fas fa-user-clock"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #D97706; letter-spacing: -0.5px;">
                            <?= number_format($total_stagiaires) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Personnel stagiaire</div>
                    </div>
                </div>
            </div>

            <!-- ===== AJOUTER UN PERSONNEL ADMINISTRATIF ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-header bg-white border-bottom py-3 px-4" style="border-color: #F1F5F9 !important;">
                    <h6 class="fw-bold mb-0" style="color: #0A2540;">
                        <i class="fas fa-user-cog me-2" style="color: #D4AF37;"></i>
                        Ajouter un personnel administratif
                    </h6>
                </div>
                <div class="card-body p-4">

                    <div class="alert border-0 rounded-3 mb-4 d-flex align-items-start"
                         style="background: #DBEAFE; color: #1E40AF;">
                        <i class="fas fa-info-circle me-2 mt-1"></i>
                        <div class="small">
                            Le matricule sera généré automatiquement :
                            <strong style="font-family: 'Courier New', monospace; color: #0A2540;">ADM0001, ADM0002, ...</strong>
                            <br>
                            <span class="text-secondary">Pour un Responsable pédagogique, un cycle (Préscolaire / Primaire / Collège) devra être précisé.</span>
                        </div>
                    </div>

                    <form method="POST">
                        <input type="hidden" name="action" value="ajouter_personnel">
                        <div class="row g-3">
                            <div class="col-md-3">
                                <label class="form-label fw-semibold small text-uppercase"
                                       style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                    Matricule
                                </label>
                                <input type="text" class="form-control rounded-3"
                                       value="Généré automatiquement" disabled
                                       style="background: #F1F5F9; border: 2px solid #E2E8F0; padding: 10px 14px;">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label fw-semibold small text-uppercase"
                                       style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                    Nom <span class="text-danger">*</span>
                                </label>
                                <input type="text" name="nom" placeholder="Nom" required
                                       class="form-control rounded-3"
                                       style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label fw-semibold small text-uppercase"
                                       style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                    Prénom <span class="text-danger">*</span>
                                </label>
                                <input type="text" name="prenom" placeholder="Prénom" required
                                       class="form-control rounded-3"
                                       style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label fw-semibold small text-uppercase"
                                       style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                    Date d'embauche
                                </label>
                                <input type="date" name="date_embauche" value="<?= date('Y-m-d') ?>"
                                       class="form-control rounded-3"
                                       style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                            </div>

                            <div class="col-md-4">
                                <label class="form-label fw-semibold small text-uppercase"
                                       style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                    Téléphone
                                </label>
                                <input type="text" name="telephone" placeholder="05 55 55 55 55"
                                       class="form-control rounded-3"
                                       style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fw-semibold small text-uppercase"
                                       style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                    Email
                                </label>
                                <input type="email" name="email" placeholder="email@exemple.ci"
                                       class="form-control rounded-3"
                                       style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fw-semibold small text-uppercase"
                                       style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                    Fonction <span class="text-danger">*</span>
                                </label>
                                <select name="fonction" id="selectFonction" required onchange="toggleCycle()"
                                        class="form-select rounded-3"
                                        style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                                    <option value="">-- Sélectionner une fonction --</option>
                                    <?php foreach($fonctions_disponibles as $f): ?>
                                        <option value="<?= htmlspecialchars($f) ?>"><?= htmlspecialchars($f) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-4 d-none" id="blocCycle">
                                <label class="form-label fw-semibold small text-uppercase"
                                       style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                    Cycle <span class="text-danger">*</span>
                                </label>
                                <select name="cycle" id="selectCycle"
                                        class="form-select rounded-3"
                                        style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                                    <option value="">-- Sélectionner un cycle --</option>
                                    <?php foreach($cycles as $c): ?>
                                        <option value="<?= htmlspecialchars($c) ?>"><?= htmlspecialchars($c) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fw-semibold small text-uppercase"
                                       style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                    Situation
                                </label>
                                <select name="situation" class="form-select rounded-3"
                                        style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                                    <option value="titulaire" selected>Titulaire</option>
                                    <option value="stagiaire">Stagiaire</option>
                                </select>
                            </div>

                            <div class="col-12">
                                <button type="submit" class="btn rounded-pill fw-semibold text-white px-4"
                                        style="background: #0A2540; border: none; padding: 10px 24px;">
                                    <i class="fas fa-user-plus me-1" style="color: #D4AF37;"></i> Ajouter le personnel
                                </button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>

            <!-- ===== AJOUTER UN MEMBRE DE LA DIRECTION ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-header bg-white border-bottom py-3 px-4" style="border-color: #F1F5F9 !important;">
                    <h6 class="fw-bold mb-0" style="color: #0A2540;">
                        <i class="fas fa-user-tie me-2" style="color: #7C3AED;"></i>
                        Ajouter un membre de la direction
                    </h6>
                </div>
                <div class="card-body p-4">

                    <div class="alert border-0 rounded-3 mb-4 d-flex align-items-start"
                         style="background: #EDE9FE; color: #5B21B6;">
                        <i class="fas fa-info-circle me-2 mt-1"></i>
                        <div class="small">
                            L'identifiant sera généré automatiquement.
                            <br>
                            <strong style="font-family: 'Courier New', monospace; color: #5B21B6;">DG001, DGA001, DAF001, ...</strong>
                        </div>
                    </div>

                    <form method="POST">
                        <input type="hidden" name="action" value="ajouter_direction">
                        <div class="row g-3">
                            <div class="col-md-4">
                                <label class="form-label fw-semibold small text-uppercase"
                                       style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                    Nom <span class="text-danger">*</span>
                                </label>
                                <input type="text" name="nom" placeholder="Nom" required
                                       class="form-control rounded-3"
                                       style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fw-semibold small text-uppercase"
                                       style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                    Prénom <span class="text-danger">*</span>
                                </label>
                                <input type="text" name="prenom" placeholder="Prénom" required
                                       class="form-control rounded-3"
                                       style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fw-semibold small text-uppercase"
                                       style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                    Fonction <span class="text-danger">*</span>
                                </label>
                                <select name="fonction_direction" required class="form-select rounded-3"
                                        style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                                    <option value="">-- Sélectionner --</option>
                                    <option value="DG">DG</option>
                                    <option value="DGA">DGA</option>
                                    <option value="DAF">DAF</option>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fw-semibold small text-uppercase"
                                       style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                    Email
                                </label>
                                <input type="email" name="email" placeholder="email@exemple.ci"
                                       class="form-control rounded-3"
                                       style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fw-semibold small text-uppercase"
                                       style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                    Téléphone
                                </label>
                                <input type="text" name="telephone" placeholder="05 55 55 55 55"
                                       class="form-control rounded-3"
                                       style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fw-semibold small text-uppercase"
                                       style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                    Date de nomination
                                </label>
                                <input type="date" name="date_nomination" value="<?= date('Y-m-d') ?>"
                                       class="form-control rounded-3"
                                       style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                            </div>
                            <div class="col-12">
                                <div class="alert border-0 rounded-3 d-flex align-items-center"
                                     style="background: #FEF3C7; color: #92400E;">
                                    <i class="fas fa-exclamation-triangle me-2"></i>
                                    <span class="small">
                                        Mot de passe par défaut : <strong>password123</strong>
                                    </span>
                                </div>
                            </div>
                            <div class="col-12">
                                <button type="submit" class="btn rounded-pill fw-semibold text-white px-4"
                                        style="background: #7C3AED; border: none; padding: 10px 24px;">
                                    <i class="fas fa-user-plus me-1"></i> Ajouter à la direction
                                </button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>

            <!-- ===== LISTE DU PERSONNEL ADMINISTRATIF ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-header bg-white border-bottom py-3 px-4 d-flex justify-content-between align-items-center"
                     style="border-color: #F1F5F9 !important;">
                    <h6 class="fw-bold mb-0" style="color: #0A2540;">
                        <i class="fas fa-user-cog me-2" style="color: #D4AF37;"></i>
                        Personnel administratif
                    </h6>
                    <span class="badge rounded-pill fw-semibold"
                          style="background: rgba(10, 37, 64, 0.08); color: #0A2540; padding: 6px 14px;">
                        <?= count($personnel) ?>
                    </span>
                </div>
                <div class="card-body p-4">

                    <?php if(count($personnel) > 0): ?>
                        <div class="table-responsive">
                            <table class="table align-middle mb-0">
                                <thead>
                                    <tr class="border-bottom">
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Matricule</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Nom complet</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Fonction</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Situation</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Contact</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Statut</th>
                                        <th class="text-end text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach($personnel as $per):
                                        $situation = $per['situation'] ?? 'titulaire';
                                        $couleur_situation = $situation === 'titulaire'
                                            ? ['bg' => '#DBEAFE', 'color' => '#1E40AF']
                                            : ['bg' => '#FEF3C7', 'color' => '#92400E'];
                                    ?>
                                        <tr class="border-bottom">
                                            <td>
                                                <strong style="color: #0A2540; font-size: 0.85rem;">
                                                    <?= htmlspecialchars($per['matricule']) ?>
                                                </strong>
                                            </td>
                                            <td style="font-size: 0.9rem;">
                                                <?= htmlspecialchars($per['prenom'] . ' ' . $per['nom']) ?>
                                            </td>
                                            <td>
                                                <div style="color: #0A2540; font-size: 0.88rem; font-weight: 500;">
                                                    <?= htmlspecialchars($per['fonction'] ?? '-') ?>
                                                </div>
                                                <?php if(!empty($per['cycle'])): ?>
                                                    <small class="text-secondary"><?= htmlspecialchars($per['cycle']) ?></small>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <span class="badge rounded-pill fw-semibold"
                                                      style="background: <?= $couleur_situation['bg'] ?>;
                                                             color: <?= $couleur_situation['color'] ?>;
                                                             font-size: 0.7rem; padding: 5px 12px;">
                                                    <?= ucfirst($situation) ?>
                                                </span>
                                            </td>
                                            <td>
                                                <div class="small text-secondary">
                                                    <?php if($per['telephone']): ?>
                                                        <div><i class="fas fa-phone me-1"></i><?= htmlspecialchars($per['telephone']) ?></div>
                                                    <?php endif; ?>
                                                    <?php if($per['email']): ?>
                                                        <div class="text-truncate" style="max-width: 200px;">
                                                            <i class="fas fa-envelope me-1"></i><?= htmlspecialchars($per['email']) ?>
                                                        </div>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                            <td>
                                                <span class="badge rounded-pill fw-semibold"
                                                      style="background: <?= $per['actif'] ? '#DCFCE7' : '#FEE2E2' ?>;
                                                             color: <?= $per['actif'] ? '#166534' : '#991B1B' ?>;
                                                             font-size: 0.7rem; padding: 5px 12px;">
                                                    <?= $per['actif'] ? 'Actif' : 'Inactif' ?>
                                                </span>
                                            </td>
                                            <td class="text-end">
                                                <div class="d-inline-flex gap-1">
                                                    <button class="btn btn-sm rounded-3"
                                                            style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none;"
                                                            data-bs-toggle="modal"
                                                            data-bs-target="#modifierPersonnelModal"
                                                            data-id="<?= $per['id_personnel'] ?>"
                                                            data-matricule="<?= htmlspecialchars($per['matricule']) ?>"
                                                            data-nom="<?= htmlspecialchars($per['nom']) ?>"
                                                            data-prenom="<?= htmlspecialchars($per['prenom']) ?>"
                                                            data-telephone="<?= htmlspecialchars($per['telephone'] ?? '') ?>"
                                                            data-email="<?= htmlspecialchars($per['email'] ?? '') ?>"
                                                            data-fonction="<?= htmlspecialchars($per['fonction'] ?? '') ?>"
                                                            data-cycle="<?= htmlspecialchars($per['cycle'] ?? '') ?>"
                                                            data-date_embauche="<?= $per['date_embauche'] ?>"
                                                            data-actif="<?= $per['actif'] ?>"
                                                            data-situation="<?= $situation ?>"
                                                            title="Modifier">
                                                        <i class="fas fa-edit"></i>
                                                    </button>
                                                    <?php if($per['actif']): ?>
                                                        <a href="?action_per=desactiver&id=<?= $per['id_personnel'] ?>"
                                                           class="btn btn-sm rounded-3"
                                                           style="background: #FEF3C7; color: #92400E; border: none;"
                                                           onclick="return confirm('Désactiver ce personnel ?')"
                                                           title="Désactiver">
                                                            <i class="fas fa-pause"></i>
                                                        </a>
                                                    <?php else: ?>
                                                        <a href="?action_per=activer&id=<?= $per['id_personnel'] ?>"
                                                           class="btn btn-sm rounded-3"
                                                           style="background: #DCFCE7; color: #166534; border: none;"
                                                           title="Activer">
                                                            <i class="fas fa-play"></i>
                                                        </a>
                                                    <?php endif; ?>
                                                    <a href="?supprimer_per=1&id=<?= $per['id_personnel'] ?>"
                                                       class="btn btn-sm rounded-3"
                                                       style="background: #FEE2E2; color: #DC2626; border: none;"
                                                       onclick="return confirm('Supprimer définitivement ce personnel ?')"
                                                       title="Supprimer">
                                                        <i class="fas fa-trash-alt"></i>
                                                    </a>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <div class="text-center py-5" style="color: #94A3B8;">
                            <i class="fas fa-users-cog d-block mb-3" style="font-size: 3rem; color: #CBD5E1;"></i>
                            <h5 class="fw-bold" style="color: #0A2540;">Aucun personnel enregistré</h5>
                            <p class="small mb-0">Ajoutez un personnel administratif pour commencer</p>
                        </div>
                    <?php endif; ?>

                </div>
            </div>

            <!-- ===== LISTE DE LA DIRECTION ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-header bg-white border-bottom py-3 px-4 d-flex justify-content-between align-items-center"
                     style="border-color: #F1F5F9 !important;">
                    <h6 class="fw-bold mb-0" style="color: #0A2540;">
                        <i class="fas fa-user-tie me-2" style="color: #7C3AED;"></i>
                        Direction
                    </h6>
                    <span class="badge rounded-pill fw-semibold"
                          style="background: #EDE9FE; color: #5B21B6; padding: 6px 14px;">
                        <?= count($direction) ?>
                    </span>
                </div>
                <div class="card-body p-4">

                    <?php if(count($direction) > 0): ?>
                        <div class="table-responsive">
                            <table class="table align-middle mb-0">
                                <thead>
                                    <tr class="border-bottom">
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Identifiant</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Nom complet</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Fonction</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Contact</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Statut</th>
                                        <th class="text-end text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach($direction as $dir): ?>
                                        <tr class="border-bottom">
                                            <td>
                                                <strong style="color: #0A2540; font-size: 0.85rem;">
                                                    <?= htmlspecialchars($dir['identifiant']) ?>
                                                </strong>
                                            </td>
                                            <td style="font-size: 0.9rem;">
                                                <?= htmlspecialchars($dir['prenom'] . ' ' . $dir['nom']) ?>
                                            </td>
                                            <td>
                                                <span class="badge rounded-pill fw-semibold"
                                                      style="background: #EDE9FE; color: #5B21B6; font-size: 0.7rem; padding: 5px 12px;">
                                                    <?= htmlspecialchars($dir['nom_role']) ?>
                                                </span>
                                            </td>
                                            <td>
                                                <div class="small text-secondary">
                                                    <?php if($dir['email']): ?>
                                                        <div class="text-truncate" style="max-width: 220px;">
                                                            <i class="fas fa-envelope me-1"></i><?= htmlspecialchars($dir['email']) ?>
                                                        </div>
                                                    <?php endif; ?>
                                                    <?php if($dir['telephone']): ?>
                                                        <div><i class="fas fa-phone me-1"></i><?= htmlspecialchars($dir['telephone']) ?></div>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                            <td>
                                                <span class="badge rounded-pill fw-semibold"
                                                      style="background: <?= $dir['actif'] ? '#DCFCE7' : '#FEE2E2' ?>;
                                                             color: <?= $dir['actif'] ? '#166534' : '#991B1B' ?>;
                                                             font-size: 0.7rem; padding: 5px 12px;">
                                                    <?= $dir['actif'] ? 'Actif' : 'Inactif' ?>
                                                </span>
                                            </td>
                                            <td class="text-end">
                                                <button class="btn btn-sm rounded-3"
                                                        style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none;"
                                                        data-bs-toggle="modal"
                                                        data-bs-target="#modifierDirectionModal"
                                                        data-id="<?= $dir['id_utilisateur'] ?>"
                                                        data-identifiant="<?= htmlspecialchars($dir['identifiant']) ?>"
                                                        data-nom="<?= htmlspecialchars($dir['nom']) ?>"
                                                        data-prenom="<?= htmlspecialchars($dir['prenom']) ?>"
                                                        data-email="<?= htmlspecialchars($dir['email'] ?? '') ?>"
                                                        data-telephone="<?= htmlspecialchars($dir['telephone'] ?? '') ?>"
                                                        data-role="<?= htmlspecialchars($dir['nom_role']) ?>"
                                                        data-actif="<?= $dir['actif'] ?>"
                                                        title="Modifier">
                                                    <i class="fas fa-edit"></i>
                                                </button>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <div class="text-center py-5" style="color: #94A3B8;">
                            <i class="fas fa-user-tie d-block mb-3" style="font-size: 3rem; color: #CBD5E1;"></i>
                            <h5 class="fw-bold" style="color: #0A2540;">Aucun membre de la direction</h5>
                            <p class="small mb-0">Ajoutez un membre de la direction pour commencer</p>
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

<!-- ============================================================ -->
<!-- ===== MODAL MODIFIER PERSONNEL ===== -->
<!-- ============================================================ -->
<div class="modal fade" id="modifierPersonnelModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 rounded-4 overflow-hidden">

            <div class="modal-header text-white border-0"
                 style="background: linear-gradient(135deg, #0A2540 0%, #1E3A5F 100%);">
                <h5 class="modal-title fw-bold">
                    <i class="fas fa-user-edit me-2" style="color: #D4AF37;"></i> Modifier le personnel
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>

            <div class="modal-body p-4">
                <form method="POST">
                    <input type="hidden" name="action" value="modifier_personnel">
                    <input type="hidden" name="id_personnel" id="edit-per-id">

                    <div class="row g-3">
                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                Matricule
                            </label>
                            <input type="text" id="edit-per-matricule" disabled class="form-control rounded-3"
                                   style="background: #F1F5F9; border: 2px solid #E2E8F0; padding: 10px 14px;">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                Nom <span class="text-danger">*</span>
                            </label>
                            <input type="text" name="nom" id="edit-per-nom" required class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                Prénom <span class="text-danger">*</span>
                            </label>
                            <input type="text" name="prenom" id="edit-per-prenom" required class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                Date d'embauche
                            </label>
                            <input type="date" name="date_embauche" id="edit-per-date_embauche" class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                        </div>

                        <div class="col-md-4">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                Téléphone
                            </label>
                            <input type="text" name="telephone" id="edit-per-telephone" placeholder="05 55 55 55 55"
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                Email
                            </label>
                            <input type="email" name="email" id="edit-per-email" placeholder="email@exemple.ci"
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                Fonction <span class="text-danger">*</span>
                            </label>
                            <select name="fonction" id="edit-per-fonction" required onchange="toggleEditCycle()"
                                    class="form-select rounded-3"
                                    style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                                <option value="">-- Sélectionner une fonction --</option>
                                <?php foreach($fonctions_disponibles as $f): ?>
                                    <option value="<?= htmlspecialchars($f) ?>"><?= htmlspecialchars($f) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-4 d-none" id="editBlocCycle">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                Cycle <span class="text-danger">*</span>
                            </label>
                            <select name="cycle" id="edit-per-cycle" class="form-select rounded-3"
                                    style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                                <option value="">-- Sélectionner un cycle --</option>
                                <?php foreach($cycles as $c): ?>
                                    <option value="<?= htmlspecialchars($c) ?>"><?= htmlspecialchars($c) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                Situation
                            </label>
                            <select name="situation" id="edit-per-situation" class="form-select rounded-3"
                                    style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                                <option value="titulaire">Titulaire</option>
                                <option value="stagiaire">Stagiaire</option>
                            </select>
                        </div>

                        <div class="col-12">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="actif" id="edit-per-actif" value="1">
                                <label class="form-check-label fw-semibold small" for="edit-per-actif" style="color: #0A2540;">
                                    Actif
                                </label>
                            </div>
                        </div>
                    </div>

                    <div class="mt-4 d-flex gap-2">
                        <button type="submit" class="btn rounded-pill fw-semibold text-white px-4"
                                style="background: #0A2540; border: none; padding: 10px 24px;">
                            <i class="fas fa-save me-1" style="color: #D4AF37;"></i> Enregistrer
                        </button>
                        <button type="button" class="btn rounded-pill fw-semibold px-4"
                                style="background: #F1F5F9; color: #64748B; border: none; padding: 10px 24px;"
                                data-bs-dismiss="modal">
                            Annuler
                        </button>
                    </div>
                </form>
            </div>

        </div>
    </div>
</div>

<!-- ============================================================ -->
<!-- ===== MODAL MODIFIER DIRECTION ===== -->
<!-- ============================================================ -->
<div class="modal fade" id="modifierDirectionModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 rounded-4 overflow-hidden">

            <div class="modal-header text-white border-0"
                 style="background: linear-gradient(135deg, #7C3AED 0%, #5B21B6 100%);">
                <h5 class="modal-title fw-bold">
                    <i class="fas fa-user-edit me-2" style="color: #D4AF37;"></i> Modifier un membre de la direction
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>

            <div class="modal-body p-4">

                <div class="alert border-0 rounded-3 mb-4 d-flex align-items-center"
                     style="background: #EDE9FE; color: #5B21B6;">
                    <i class="fas fa-info-circle me-2"></i>
                    <span class="small">L'identifiant ne peut pas être modifié.</span>
                </div>

                <form method="POST">
                    <input type="hidden" name="action" value="modifier_direction">
                    <input type="hidden" name="id_utilisateur" id="edit-dir-id">

                    <div class="row g-3">
                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                Identifiant
                            </label>
                            <input type="text" id="edit-dir-identifiant" disabled class="form-control rounded-3"
                                   style="background: #F1F5F9; border: 2px solid #E2E8F0; padding: 10px 14px;">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                Nom <span class="text-danger">*</span>
                            </label>
                            <input type="text" name="nom" id="edit-dir-nom" required class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                Prénom <span class="text-danger">*</span>
                            </label>
                            <input type="text" name="prenom" id="edit-dir-prenom" required class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                Fonction
                            </label>
                            <input type="text" id="edit-dir-role" disabled class="form-control rounded-3"
                                   style="background: #F1F5F9; border: 2px solid #E2E8F0; padding: 10px 14px;">
                        </div>

                        <div class="col-md-4">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                Email
                            </label>
                            <input type="email" name="email" id="edit-dir-email" placeholder="email@exemple.ci"
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                Téléphone
                            </label>
                            <input type="text" name="telephone" id="edit-dir-telephone" placeholder="05 55 55 55 55"
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold small text-uppercase d-block"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                Statut
                            </label>
                            <div class="form-check form-switch mt-2">
                                <input class="form-check-input" type="checkbox" name="actif" id="edit-dir-actif" value="1">
                                <label class="form-check-label fw-semibold small" for="edit-dir-actif" style="color: #0A2540;">
                                    Actif
                                </label>
                            </div>
                        </div>
                    </div>

                    <div class="mt-4 d-flex gap-2">
                        <button type="submit" class="btn rounded-pill fw-semibold text-white px-4"
                                style="background: #7C3AED; border: none; padding: 10px 24px;">
                            <i class="fas fa-save me-1"></i> Enregistrer
                        </button>
                        <button type="button" class="btn rounded-pill fw-semibold px-4"
                                style="background: #F1F5F9; color: #64748B; border: none; padding: 10px 24px;"
                                data-bs-dismiss="modal">
                            Annuler
                        </button>
                    </div>
                </form>
            </div>

        </div>
    </div>
</div>

<!-- ===== BOOTSTRAP JS ===== -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
// ===== TOGGLE CYCLE (AJOUT) =====
function toggleCycle() {
    const fonction = document.getElementById('selectFonction').value;
    const bloc = document.getElementById('blocCycle');
    const select = document.getElementById('selectCycle');
    if (fonction === 'Responsable pédagogique') {
        bloc.classList.remove('d-none');
        select.required = true;
    } else {
        bloc.classList.add('d-none');
        select.required = false;
        select.value = '';
    }
}

// ===== TOGGLE CYCLE (MODIFICATION) =====
function toggleEditCycle() {
    const fonction = document.getElementById('edit-per-fonction').value;
    const bloc = document.getElementById('editBlocCycle');
    const select = document.getElementById('edit-per-cycle');
    if (fonction === 'Responsable pédagogique') {
        bloc.classList.remove('d-none');
        select.required = true;
    } else {
        bloc.classList.add('d-none');
        select.required = false;
        select.value = '';
    }
}

// ===== MODAL MODIFICATION PERSONNEL =====
const modifierPersonnelModal = document.getElementById('modifierPersonnelModal');
modifierPersonnelModal?.addEventListener('show.bs.modal', function(event) {
    const button = event.relatedTarget;
    if (!button) return;

    document.getElementById('edit-per-id').value = button.dataset.id;
    document.getElementById('edit-per-matricule').value = button.dataset.matricule;
    document.getElementById('edit-per-nom').value = button.dataset.nom;
    document.getElementById('edit-per-prenom').value = button.dataset.prenom;
    document.getElementById('edit-per-telephone').value = button.dataset.telephone || '';
    document.getElementById('edit-per-email').value = button.dataset.email || '';
    document.getElementById('edit-per-fonction').value = button.dataset.fonction || '';
    document.getElementById('edit-per-cycle').value = button.dataset.cycle || '';
    document.getElementById('edit-per-date_embauche').value = button.dataset.date_embauche || '';
    document.getElementById('edit-per-actif').checked = button.dataset.actif == '1';
    document.getElementById('edit-per-situation').value = button.dataset.situation || 'titulaire';

    toggleEditCycle();
});

// ===== MODAL MODIFICATION DIRECTION =====
const modifierDirectionModal = document.getElementById('modifierDirectionModal');
modifierDirectionModal?.addEventListener('show.bs.modal', function(event) {
    const button = event.relatedTarget;
    if (!button) return;

    document.getElementById('edit-dir-id').value = button.dataset.id;
    document.getElementById('edit-dir-identifiant').value = button.dataset.identifiant;
    document.getElementById('edit-dir-nom').value = button.dataset.nom;
    document.getElementById('edit-dir-prenom').value = button.dataset.prenom;
    document.getElementById('edit-dir-email').value = button.dataset.email || '';
    document.getElementById('edit-dir-telephone').value = button.dataset.telephone || '';
    document.getElementById('edit-dir-role').value = button.dataset.role || '';
    document.getElementById('edit-dir-actif').checked = button.dataset.actif == '1';
});
</script>

</body>
</html>