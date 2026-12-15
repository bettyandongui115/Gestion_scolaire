<?php
// admin_notifications_parent.php - Notifications des lectures de bulletins par les parents (DG/DGA)
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// ===== VÉRIFICATION DES AUTORISATIONS =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';
$user_id = $_SESSION['user_id'];

$acces_autorise = false;
$roles_autorises = ['DG', 'DGA'];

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

// ===== MARQUER LES NOTIFICATIONS COMME LUES =====
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'marquer_lu') {
        $id_notification = (int)($_POST['id_notification'] ?? 0);
        
        if ($id_notification > 0) {
            $stmt = $pdo->prepare("
                UPDATE notifications_parent_lecture 
                SET lu_par_direction = 1, date_lecture_direction = NOW()
                WHERE id_notification = ?
            ");
            $stmt->execute([$id_notification]);
        }
        
        header('Location: admin_notifications_parent.php');
        exit;
    }
    
    if ($_POST['action'] === 'marquer_tous_lus') {
        $stmt = $pdo->prepare("
            UPDATE notifications_parent_lecture 
            SET lu_par_direction = 1, date_lecture_direction = NOW()
            WHERE lu_par_direction = 0
        ");
        $stmt->execute();
        
        header('Location: admin_notifications_parent.php');
        exit;
    }
}

// ===== RÉCUPÉRATION DES NOTIFICATIONS =====
$stmt = $pdo->query("
    SELECT npl.*, 
           e.nom as eleve_nom, e.prenom as eleve_prenom, e.matricule,
           p.nom as parent_nom, p.prenom as parent_prenom, p.telephone,
           c.libelle as classe_libelle,
           per.libelle as periode_libelle,
           b.type_bulletin
    FROM notifications_parent_lecture npl
    JOIN bulletins b ON b.id_bulletin = npl.id_bulletin
    JOIN eleves e ON e.id_eleve = npl.id_eleve
    JOIN parents_tuteurs p ON p.id_parent = npl.id_parent
    JOIN inscriptions i ON i.id_eleve = e.id_eleve
    JOIN classes c ON c.id_classe = i.id_classe
    LEFT JOIN periodes per ON per.id_periode = b.id_periode
    ORDER BY npl.date_lecture DESC
");
$notifications = $stmt->fetchAll();

// Statistiques
$stmt = $pdo->query("
    SELECT 
        COUNT(*) as total,
        COUNT(CASE WHEN lu_par_direction = 0 THEN 1 END) as non_lus
    FROM notifications_parent_lecture
");
$stats = $stmt->fetch();

// Messages non lus
$stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE id_destinataire = ? AND lu = 0");
$stmt->execute([$_SESSION['user_id']]);
$non_lus = $stmt->fetch()['total'] ?? 0;

// Récupérer les infos de l'utilisateur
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
    <title>Notifications Parents - DG/DGA</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --primary: #D4AF37;
            --primary-dark: #B8941F;
            --navy: #0A2540;
            --navy-light: #051A2E;
            --success: #10B981;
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
        
        .notification-item {
            border-left: 4px solid var(--primary);
            background: #FAFBFC;
            border-radius: 8px;
            padding: 16px;
            margin-bottom: 12px;
        }
        
        .notification-item.non-lu {
            border-left-color: var(--success);
            background: #F0FDF4;
        }
        
        .notification-time {
            font-size: 0.8rem;
            color: #64748B;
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
            <a href="admin_dg.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
            </a>
            
            <p class="text-uppercase fw-bold mb-2 px-2 mt-4" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                Bulletins
            </p>
            <a href="admin_validation_bulletins.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-check-circle" style="width: 20px; text-align: center;"></i> Validation Bulletins
            </a>
            <a href="admin_envoi_bulletins.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-paper-plane" style="width: 20px; text-align: center;"></i> Envoi Bulletins
            </a>
            <a href="admin_notifications_parent.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                <i class="fas fa-bell" style="width: 20px; text-align: center;"></i> Notifications Parents
                <?php if($stats['non_lus'] > 0): ?>
                    <span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;"><?= (int)$stats['non_lus'] ?></span>
                <?php endif; ?>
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
                            <i class="fas fa-bell me-2" style="color: #D4AF37;"></i> Notifications Parents
                        </h4>
                        <p class="text-secondary small mb-0">
                            Suivi des confirmations de lecture des bulletins par les parents
                        </p>
                    </div>
                </div>
                <?php if($stats['non_lus'] > 0): ?>
                <form method="POST">
                    <input type="hidden" name="action" value="marquer_tous_lus">
                    <button type="submit" class="btn btn-sm" style="background: var(--primary); border: none; color: white;">
                        <i class="fas fa-check-double me-2"></i>Tout marquer comme lu
                    </button>
                </form>
                <?php endif; ?>
            </div>

            <!-- Statistiques -->
            <div class="row g-3 mb-4">
                <div class="col-md-6">
                    <div class="card-custom p-4">
                        <div class="d-flex align-items-center gap-3">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 50px; height: 50px; background: rgba(212, 175, 55, 0.15); color: #D4AF37;">
                                <i class="fas fa-bell fa-lg"></i>
                            </div>
                            <div>
                                <div class="text-muted small text-uppercase fw-semibold">Total notifications</div>
                                <div class="fw-bold" style="font-size: 1.5rem; color: var(--navy);"><?= (int)($stats['total'] ?? 0) ?></div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="card-custom p-4">
                        <div class="d-flex align-items-center gap-3">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 50px; height: 50px; background: rgba(16, 185, 129, 0.15); color: var(--success);">
                                <i class="fas fa-envelope-open fa-lg"></i>
                            </div>
                            <div>
                                <div class="text-muted small text-uppercase fw-semibold">Non lues</div>
                                <div class="fw-bold" style="font-size: 1.5rem; color: var(--success);"><?= (int)($stats['non_lus'] ?? 0) ?></div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Liste des notifications -->
            <div class="card-custom p-4">
                <?php if(empty($notifications)): ?>
                <div class="text-center py-5 text-muted">
                    <i class="fas fa-inbox fa-3x mb-3" style="color: #CBD5E1;"></i>
                    <p>Aucune notification pour le moment.</p>
                </div>
                <?php else: ?>
                <?php foreach($notifications as $notif): ?>
                <div class="notification-item <?= $notif['lu_par_direction'] == 0 ? 'non-lu' : '' ?>">
                    <div class="d-flex justify-content-between align-items-start">
                        <div class="flex-grow-1">
                            <div class="d-flex align-items-center gap-2 mb-2">
                                <i class="fas fa-check-circle" style="color: var(--success);"></i>
                                <span class="fw-semibold" style="color: var(--navy);">
                                    <?= htmlspecialchars($notif['parent_prenom'] . ' ' . $notif['parent_nom']) ?>
                                </span>
                                <span class="text-muted">a confirmé la lecture du bulletin de</span>
                                <span class="fw-semibold" style="color: var(--navy);">
                                    <?= htmlspecialchars($notif['eleve_prenom'] . ' ' . $notif['eleve_nom']) ?>
                                </span>
                            </div>
                            <div class="small text-muted mb-2">
                                <i class="fas fa-school me-1"></i><?= htmlspecialchars($notif['classe_libelle']) ?>
                                <span class="mx-2">•</span>
                                <i class="fas fa-file-alt me-1"></i><?= htmlspecialchars($notif['type_bulletin']) ?>
                                <?php if($notif['periode_libelle']): ?>
                                    <span class="mx-2">•</span>
                                    <i class="fas fa-calendar me-1"></i><?= htmlspecialchars($notif['periode_libelle']) ?>
                                <?php endif; ?>
                            </div>
                            <div class="notification-time">
                                <i class="fas fa-clock me-1"></i>Le <?= date('d/m/Y à H:i', strtotime($notif['date_lecture'])) ?>
                            </div>
                        </div>
                        <?php if($notif['lu_par_direction'] == 0): ?>
                        <form method="POST" class="ms-3">
                            <input type="hidden" name="action" value="marquer_lu">
                            <input type="hidden" name="id_notification" value="<?= $notif['id_notification'] ?>">
                            <button type="submit" class="btn btn-sm" style="background: var(--primary); border: none; color: white;">
                                <i class="fas fa-check"></i>
                            </button>
                        </form>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </main>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>