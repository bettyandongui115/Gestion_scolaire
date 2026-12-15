<?php
// admin_notifications_validation.php - Notifications de validation pour le Directeur des Études
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// ===== VÉRIFICATION DES AUTORISATIONS =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';
$user_id = (int)$_SESSION['user_id'];

$acces_autorise = false;
$roles_autorises = ['DIRECTEUR_ETUDES'];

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
        SELECT r.nom_role 
        FROM personnel_administratif p
        JOIN roles r ON p.id_role = r.id_role
        WHERE p.id_personnel = ? AND p.actif = 1
    ");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch();

    if ($role && in_array($role['nom_role'], $roles_autorises, true)) {
        $acces_autorise = true;
        $role_nom = $role['nom_role'];
        $_SESSION['role_nom'] = $role_nom;
    }
}

if (!$acces_autorise) {
    header('Location: acces_refuse.php');
    exit;
}

// ===== MARQUER COMME LUES =====
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'marquer_lue') {
        $id_notification = (int)($_POST['id_notification'] ?? 0);
        if ($id_notification > 0) {
            $stmt = $pdo->prepare("
                UPDATE notifications_validation_bulletin 
                SET lu_par_directeur_etudes = 1, date_lecture_directeur_etudes = NOW()
                WHERE id_notification = ?
            ");
            $stmt->execute([$id_notification]);
        }
        $statut_filtre = $_GET['statut'] ?? 'toutes';
        header('Location: admin_notifications_validation.php?statut=' . urlencode($statut_filtre));
        exit;
    } elseif ($_POST['action'] === 'marquer_toutes_lues') {
        $stmt = $pdo->prepare("
            UPDATE notifications_validation_bulletin 
            SET lu_par_directeur_etudes = 1, date_lecture_directeur_etudes = NOW()
            WHERE lu_par_directeur_etudes = 0
        ");
        $stmt->execute();
        header('Location: admin_notifications_validation.php?statut=lues');
        exit;
    }
}

// ===== FILTRES & PAGINATION =====
$statut_filtre = $_GET['statut'] ?? 'toutes';
$page = max(1, (int)($_GET['page'] ?? 1));
$par_page = 20;
$offset = ($page - 1) * $par_page;

$where_clause = "";
if ($statut_filtre === 'non_lues') {
    $where_clause = "WHERE nv.lu_par_directeur_etudes = 0";
} elseif ($statut_filtre === 'lues') {
    $where_clause = "WHERE nv.lu_par_directeur_etudes = 1";
}

// ===== RÉCUPÉRATION DES NOTIFICATIONS =====
$sql = "
    SELECT nv.*,
           CASE
               WHEN nv.type_validateur = 'utilisateur' THEN u.nom
               WHEN nv.type_validateur = 'personnel' THEN p.nom
               ELSE NULL
           END as validateur_nom,
           CASE
               WHEN nv.type_validateur = 'utilisateur' THEN u.prenom
               WHEN nv.type_validateur = 'personnel' THEN p.prenom
               ELSE NULL
           END as validateur_prenom
    FROM notifications_validation_bulletin nv
    LEFT JOIN utilisateurs u ON nv.type_validateur = 'utilisateur' AND u.id_utilisateur = nv.id_validateur
    LEFT JOIN personnel_administratif p ON nv.type_validateur = 'personnel' AND p.id_personnel = nv.id_validateur
    $where_clause
    ORDER BY nv.date_validation DESC
    LIMIT :limit OFFSET :offset
";
$stmt = $pdo->prepare($sql);
$stmt->bindValue(':limit', $par_page, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();
$notifications = $stmt->fetchAll();

// ===== COUNT TOTAL AVEC FILTRE =====
$sql_count = "SELECT COUNT(*) as total FROM notifications_validation_bulletin nv $where_clause";
$stmt_count = $pdo->query($sql_count);
$total = $stmt_count->fetch()['total'] ?? 0;
$total_pages = ceil($total / $par_page);

// ===== STATISTIQUES =====
$stmt_total = $pdo->query("SELECT COUNT(*) as total FROM notifications_validation_bulletin");
$stats['total'] = $stmt_total->fetch()['total'] ?? 0;

$stmt_non_lues = $pdo->query("SELECT COUNT(*) as total FROM notifications_validation_bulletin WHERE lu_par_directeur_etudes = 0");
$stats['non_lues'] = $stmt_non_lues->fetch()['total'] ?? 0;

$stmt_lues = $pdo->query("SELECT COUNT(*) as total FROM notifications_validation_bulletin WHERE lu_par_directeur_etudes = 1");
$stats['lues'] = $stmt_lues->fetch()['total'] ?? 0;

// ===== ANNÉE ACTIVE =====
$stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1 LIMIT 1");
$annee_active = $stmt->fetch();

// ===== MESSAGES NON LUS =====
$stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE id_destinataire = ? AND lu = 0");
$stmt->execute([$_SESSION['user_id']]);
$non_lus = $stmt->fetch()['total'] ?? 0;

// ===== INFOS UTILISATEUR =====
if ($type_utilisateur == 'utilisateur') {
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
    <title>Notifications Validation - Directeur des Études</title>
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
            --danger: #EF4444;
            --warning: #F59E0B;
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
        
        .notification-card {
            background: #FAFBFC;
            border: 1px solid #E2E8F0;
            border-radius: 12px;
            padding: 20px;
            margin-bottom: 16px;
            transition: all 0.2s ease;
        }
        
        .notification-card.unread {
            background: #FFFBEB;
            border-left: 4px solid var(--warning);
        }
        
        .notification-card.read {
            background: #F8FAFC;
            border-left: 4px solid #CBD5E1;
        }
        
        .notification-card:hover {
            box-shadow: 0 4px 12px rgba(0,0,0,0.08);
        }
        
        .badge-validation {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 12px;
            border-radius: 8px;
            font-size: 0.8rem;
            font-weight: 600;
        }
        
        .badge-validation.valide {
            background: #D1FAE5;
            color: #065F46;
        }
        
        .badge-validation.refuse {
            background: #FEE2E2;
            color: #991B1B;
        }
        
        .filter-btn {
            padding: 8px 16px;
            border-radius: 8px;
            font-size: 0.875rem;
            font-weight: 500;
            border: 1px solid #E2E8F0;
            background: white;
            color: #64748B;
            transition: all 0.2s ease;
        }
        
        .filter-btn:hover {
            border-color: var(--primary);
            color: var(--primary);
        }
        
        .filter-btn.active {
            background: var(--primary);
            border-color: var(--primary);
            color: white;
        }
    </style>
</head>
<body>
<div class="d-flex">
    <!-- Sidebar -->
    <aside class="sidebar d-none d-lg-flex flex-column text-white position-fixed">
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
                Bulletins
            </p>
            <a href="generation_bulletins.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-file-alt" style="width: 20px; text-align: center;"></i> Génération Bulletins
            </a>
            <a href="admin_notifications_validation.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: #D4AF37; font-size: 0.875rem;">
                <i class="fas fa-bell" style="width: 20px; text-align: center;"></i>
                <span class="flex-grow-1">Notifications Validation</span>
                <?php if($stats['non_lues'] > 0): ?>
                    <span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;"><?= (int)$stats['non_lues'] ?></span>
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
                            <i class="fas fa-bell me-2" style="color: #D4AF37;"></i> Notifications Validation
                        </h4>
                        <p class="text-secondary small mb-0">
                            Suivez les validations de vos bulletins par la direction
                        </p>
                    </div>
                </div>
                <a href="admin_directeur_etudes.php" class="btn btn-sm" style="background: var(--navy); border: none; color: white;">
                    <i class="fas fa-arrow-left me-2"></i> Retour
                </a>
            </div>

            <!-- Stats Cards -->
            <div class="row g-3 mb-4">
                <div class="col-md-4">
                    <div class="card-custom p-4">
                        <div class="d-flex align-items-center gap-3">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 50px; height: 50px; background: rgba(212, 175, 55, 0.15); color: #D4AF37; font-size: 1.3rem;">
                                <i class="fas fa-bell"></i>
                            </div>
                            <div>
                                <div class="fw-black" style="font-size: 1.5rem; color: #0A2540;">
                                    <?= (int)$stats['total'] ?>
                                </div>
                                <div class="text-muted small">Total notifications</div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card-custom p-4">
                        <div class="d-flex align-items-center gap-3">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 50px; height: 50px; background: rgba(245, 158, 11, 0.15); color: #F59E0B; font-size: 1.3rem;">
                                <i class="fas fa-exclamation-circle"></i>
                            </div>
                            <div>
                                <div class="fw-black" style="font-size: 1.5rem; color: #F59E0B;">
                                    <?= (int)$stats['non_lues'] ?>
                                </div>
                                <div class="text-muted small">Non lues</div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card-custom p-4">
                        <div class="d-flex align-items-center gap-3">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 50px; height: 50px; background: rgba(16, 185, 129, 0.15); color: #10B981; font-size: 1.3rem;">
                                <i class="fas fa-check-circle"></i>
                            </div>
                            <div>
                                <div class="fw-black" style="font-size: 1.5rem; color: #10B981;">
                                    <?= (int)$stats['lues'] ?>
                                </div>
                                <div class="text-muted small">Lues</div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Filters -->
            <div class="card-custom p-4 mb-4">
                <div class="d-flex align-items-center gap-3 flex-wrap">
                    <span class="fw-semibold" style="color: #0A2540;">Filtrer :</span>
                    <a href="?statut=toutes" class="filter-btn <?= $statut_filtre === 'toutes' ? 'active' : '' ?>">
                        Toutes
                    </a>
                    <a href="?statut=non_lues" class="filter-btn <?= $statut_filtre === 'non_lues' ? 'active' : '' ?>">
                        Non lues
                    </a>
                    <a href="?statut=lues" class="filter-btn <?= $statut_filtre === 'lues' ? 'active' : '' ?>">
                        Lues
                    </a>
                    
                    <?php if($stats['non_lues'] > 0): ?>
                    <form method="POST" class="ms-auto">
                        <input type="hidden" name="action" value="marquer_toutes_lues">
                        <button type="submit" class="btn btn-sm" style="background: var(--success); border: none; color: white;">
                            <i class="fas fa-check-double me-2"></i> Marquer toutes comme lues
                        </button>
                    </form>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Notifications List -->
            <div class="card-custom p-4">
                <?php if(empty($notifications)): ?>
                <div class="text-center py-5 text-muted">
                    <i class="fas fa-inbox fa-3x mb-3" style="color: #CBD5E1;"></i>
                    <p>Aucune notification trouvée.</p>
                </div>
                <?php else: ?>
                <?php foreach($notifications as $notif): ?>
                <div class="notification-card <?= !empty($notif['lu_par_directeur_etudes']) ? 'read' : 'unread' ?>">
                    <div class="d-flex justify-content-between align-items-start mb-3">
                        <div>
                            <div class="fw-semibold mb-1" style="color: #0A2540;">
                                <i class="fas fa-user-graduate me-2" style="color: #D4AF37;"></i>
                                <?= htmlspecialchars(($notif['eleve_prenom'] ?? '') . ' ' . ($notif['eleve_nom'] ?? '')) ?>
                            </div>
                            <div class="text-muted small">
                                <i class="fas fa-school me-1"></i>
                                <?= htmlspecialchars($notif['classe_libelle'] ?? '') ?>
                                <span class="mx-2">•</span>
                                <i class="fas fa-file-alt me-1"></i>
                                <?= htmlspecialchars($notif['type_bulletin'] ?? '') ?>
                            </div>
                        </div>
                        <div class="text-end">
                            <span class="badge-validation <?= ($notif['action_validation'] ?? '') === 'VALIDE' ? 'valide' : 'refuse' ?>">
                                <i class="fas fa-<?= ($notif['action_validation'] ?? '') === 'VALIDE' ? 'check' : 'times' ?>"></i>
                                <?= ($notif['action_validation'] ?? '') === 'VALIDE' ? 'Validé' : 'Refusé' ?>
                            </span>
                        </div>
                    </div>
                    
                    <div class="mb-3">
                        <div class="text-muted small mb-1">
                            <i class="fas fa-calendar me-1"></i>
                            <?= !empty($notif['date_validation']) ? date('d/m/Y H:i', strtotime($notif['date_validation'])) : '-' ?>
                        </div>
                        <?php if(!empty($notif['validateur_nom'])): ?>
                        <div class="text-muted small">
                            <i class="fas fa-user-tie me-1"></i>
                            Par <?= htmlspecialchars(($notif['validateur_prenom'] ?? '') . ' ' . $notif['validateur_nom']) ?>
                        </div>
                        <?php endif; ?>
                    </div>
                    
                    <?php if(!empty($notif['commentaire_validation'])): ?>
                    <div class="mb-3 p-3 rounded-3" style="background: #F8FAFC; border-left: 3px solid #D4AF37;">
                        <div class="small text-muted mb-1">Commentaire :</div>
                        <div class="small" style="color: #0A2540;">
                            <?= htmlspecialchars($notif['commentaire_validation']) ?>
                        </div>
                    </div>
                    <?php endif; ?>
                    
                    <?php if(empty($notif['lu_par_directeur_etudes'])): ?>
                    <form method="POST" class="mb-0">
                        <input type="hidden" name="action" value="marquer_lue">
                        <input type="hidden" name="id_notification" value="<?= (int)$notif['id_notification'] ?>">
                        <button type="submit" class="btn btn-sm" style="background: var(--primary); border: none; color: white;">
                            <i class="fas fa-check me-2"></i> Marquer comme lue
                        </button>
                    </form>
                    <?php else: ?>
                    <div class="text-muted small">
                        <i class="fas fa-check-circle me-1" style="color: var(--success);"></i>
                        Lue le <?= !empty($notif['date_lecture_directeur_etudes']) ? date('d/m/Y H:i', strtotime($notif['date_lecture_directeur_etudes'])) : '-' ?>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
                
                <!-- Pagination -->
                <?php if($total_pages > 1): ?>
                <nav class="mt-4">
                    <ul class="pagination justify-content-center mb-0">
                        <?php for($i = 1; $i <= $total_pages; $i++): ?>
                        <li class="page-item <?= $i === $page ? 'active' : '' ?>">
                            <a class="page-link" href="?statut=<?= urlencode($statut_filtre) ?>&page=<?= $i ?>"><?= $i ?></a>
                        </li>
                        <?php endfor; ?>
                    </ul>
                </nav>
                <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </main>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>