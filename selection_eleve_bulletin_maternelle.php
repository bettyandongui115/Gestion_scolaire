<?php
// selection_eleve_bulletin_maternelle.php - Sélection d'élève pour bulletin maternelle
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
$user_id = $_SESSION['user_id'];

$acces_autorise = false;
$roles_autorises = ['DIRECTEUR_ETUDES', 'PROMOTEUR', 'DG', 'DGA'];

if ($type_utilisateur == 'utilisateur') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role 
        FROM utilisateurs u 
        JOIN roles r ON u.id_role = r.id_role 
        WHERE u.id_utilisateur = ?
    ");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch();

    if ($role && in_array($role['nom_role'], $roles_autorises)) {
        $acces_autorise = true;
        $role_nom = $role['nom_role'];
        $_SESSION['role_nom'] = $role_nom;
    }
} elseif ($type_utilisateur == 'personnel') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role 
        FROM personnel_administratif p
        LEFT JOIN roles r ON p.id_role = r.id_role
        WHERE p.id_personnel = ? AND p.actif = 1
    ");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch();

    if ($role && in_array($role['nom_role'], $roles_autorises)) {
        $acces_autorise = true;
        $role_nom = $role['nom_role'];
        $_SESSION['role_nom'] = $role_nom;
    }
}

if (!$acces_autorise) {
    header('Location: acces_refuse.php');
    exit;
}

// ===== RÉCUPÉRATION DES PARAMÈTRES =====
$id_classe = (int)($_GET['id_classe'] ?? 0);

if ($id_classe <= 0) {
    header('Location: generation_bulletins.php');
    exit;
}

// ===== RÉCUPÉRATION DE L'ANNÉE ACTIVE =====
$stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1 LIMIT 1");
$annee_active = $stmt->fetch();

if (!$annee_active) {
    die("Aucune année scolaire active.");
}

$id_annee = (int)$annee_active['id_annee'];

// ===== RÉCUPÉRATION DES ÉLÈVES DE LA CLASSE =====
$stmt = $pdo->prepare("
    SELECT e.*, c.libelle as classe_libelle, n.libelle as niveau_libelle
    FROM eleves e
    JOIN inscriptions i ON i.id_eleve = e.id_eleve
    JOIN classes c ON c.id_classe = i.id_classe
    JOIN niveaux n ON n.id_niveau = c.id_niveau
    WHERE i.id_classe = ? AND i.id_annee = ? AND e.statut = 'ACTIF'
    ORDER BY e.nom, e.prenom
");
$stmt->execute([$id_classe, $id_annee]);
$eleves = $stmt->fetchAll();

// ===== RÉCUPÉRATION DES INFOS DE LA CLASSE =====
$stmt = $pdo->prepare("
    SELECT c.libelle, n.libelle as niveau
    FROM classes c
    JOIN niveaux n ON n.id_niveau = c.id_niveau
    WHERE c.id_classe = ?
");
$stmt->execute([$id_classe]);
$classe_info = $stmt->fetch();

// ===== MESSAGES NON LUS =====
$stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE id_destinataire = ? AND lu = 0");
$stmt->execute([$_SESSION['user_id']]);
$non_lus = $stmt->fetch()['total'] ?? 0;

// ===== INFOS UTILISATEUR =====
if($type_utilisateur == 'utilisateur') {
    $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch();
} else {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch();
}

$user_prenom = $user['prenom'] ?? $_SESSION['prenom'] ?? 'Utilisateur';
$user_nom = $user['nom'] ?? $_SESSION['nom'] ?? '';
$user_initiales = strtoupper(substr($user_prenom, 0, 1) . substr($user_nom, 0, 1));
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sélection Élève - Bulletin Maternelle</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --primary: #D4AF37;
            --primary-dark: #B8941F;
            --navy: #0A2540;
            --navy-light: #051A2E;
        }
        body { font-family: 'Inter', sans-serif; background: #F1F5F9; color: #1e293b; }
        .sidebar { 
            width: 260px; 
            background: linear-gradient(180deg, #0A2540 0%, #051A2E 100%);
            min-height: 100vh;
        }
        .main-content { margin-left: 260px; }
        @media(max-width: 991px) { .main-content { margin-left: 0; } }
        
        .card-custom {
            background: white;
            border-radius: 16px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.04);
            border: none;
        }
        
        .eleve-card {
            background: #FAFBFC;
            border: 1px solid #E2E8F0;
            border-radius: 12px;
            padding: 16px;
            margin-bottom: 12px;
            transition: all 0.2s ease;
        }
        
        .eleve-card:hover {
            border-color: var(--primary);
            box-shadow: 0 4px 12px rgba(212, 175, 55, 0.15);
        }
        
        .eleve-avatar {
            width: 50px;
            height: 50px;
            background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #0A2540;
            font-weight: 700;
            font-size: 1.1rem;
        }
    </style>
</head>
<body>
<div class="d-flex">
    <!-- Sidebar -->
    <aside class="sidebar d-none d-lg-flex flex-column text-white position-fixed">
        <div class="p-4 border-bottom border-white border-opacity-10">
            <div class="d-flex align-items-center gap-2">
                <div class="d-flex align-items-center justify-content-center rounded-3"
                     style="width: 44px; height: 44px; background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%);">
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
                <div class="d-flex align-items-center justify-content-center rounded-circle fw-bold"
                     style="width: 38px; height: 38px; background: rgba(212, 175, 55, 0.2); color: #D4AF37;">
                    <?= htmlspecialchars($user_initiales) ?>
                </div>
                <div class="flex-grow-1">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= htmlspecialchars($user_prenom . ' ' . $user_nom) ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        <?= htmlspecialchars(str_replace('_', ' ', $role_nom)) ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <p class="text-uppercase fw-bold mb-2 px-2 mt-2" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                Menu principal
            </p>
            <a href="admin_directeur_etudes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
            </a>
            
            <p class="text-uppercase fw-bold mb-2 px-2 mt-4" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                Notes & Bulletins
            </p>
            <a href="generation_bulletins.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-file-alt" style="width: 20px; text-align: center;"></i> Génération Bulletins
            </a>
            
            <p class="text-uppercase fw-bold mb-2 px-2 mt-4" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                Communication
            </p>
            <a href="admin_messagerie.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-envelope" style="width: 20px; text-align: center;"></i>
                <span class="flex-grow-1">Messagerie</span>
                <?php if($non_lus > 0): ?>
                    <span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;"><?= (int)$non_lus ?></span>
                <?php endif; ?>
            </a>
        </nav>

        <div class="p-3 border-top border-white border-opacity-10">
            <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;">
                <i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion
            </a>
        </div>
    </aside>

    <!-- Main Content -->
    <main class="main-content flex-grow-1" style="min-width: 0;">
        <div class="p-3 p-lg-4">
            <!-- Top Bar -->
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
                <div class="d-flex align-items-center gap-3">
                    <div>
                        <h4 class="fw-black mb-1" style="font-family: 'Playfair Display', serif; color: #0A2540;">
                            <i class="fas fa-file-pdf me-2" style="color: #D4AF37;"></i> Bulletins Maternelle
                        </h4>
                        <p class="text-secondary small mb-0">
                            <?= htmlspecialchars($classe_info['libelle'] ?? 'Classe') ?> (<?= htmlspecialchars($classe_info['niveau'] ?? '') ?>)
                        </p>
                    </div>
                </div>
                <a href="generation_bulletins.php" class="btn btn-sm" style="background: var(--navy); border: none; color: white;">
                    <i class="fas fa-arrow-left me-2"></i> Retour
                </a>
            </div>

            <div class="card-custom p-4">
                <div class="alert alert-info border-0 rounded-4 mb-4">
                    <i class="fas fa-info-circle me-2"></i>
                    Sélectionnez un élève pour afficher son bulletin de compétences.
                </div>

                <?php if(empty($eleves)): ?>
                <div class="text-center py-5 text-muted">
                    <i class="fas fa-users fa-3x mb-3" style="color: #CBD5E1;"></i>
                    <p>Aucun élève actif dans cette classe.</p>
                </div>
                <?php else: ?>
                <div class="row">
                    <?php foreach($eleves as $eleve): ?>
                    <div class="col-md-6 col-lg-4 mb-3">
                        <div class="eleve-card">
                            <div class="d-flex align-items-center gap-3">
                                <div class="eleve-avatar">
                                    <?= strtoupper(substr($eleve['prenom'], 0, 1) . substr($eleve['nom'], 0, 1)) ?>
                                </div>
                                <div class="flex-grow-1">
                                    <div class="fw-semibold" style="color: var(--navy);">
                                        <?= htmlspecialchars($eleve['prenom'] . ' ' . $eleve['nom']) ?>
                                    </div>
                                    <div class="small text-muted">
                                        <?= htmlspecialchars($eleve['matricule']) ?>
                                    </div>
                                </div>
                            </div>
                            <div class="mt-3">
                                <a href="bulletin_maternelle_pdf.php?id_eleve=<?= $eleve['id_eleve'] ?>&id_classe=<?= $id_classe ?>" 
                                   target="_blank"
                                   class="btn btn-sm w-100" style="background: var(--primary); border: none; color: white;">
                                    <i class="fas fa-file-pdf me-2"></i> Voir le bulletin
                                </a>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </main>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>