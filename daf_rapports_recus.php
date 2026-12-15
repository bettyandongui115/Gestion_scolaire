<?php
// daf_rapports_recus.php - Interface DAF pour la gestion des rapports reçus
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// ===== DÉTERMINER LE TYPE ET LE RÔLE =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';
$user_id = (int)($_SESSION['user_id'] ?? 0);

// Seul le DAF et les rôles de direction peuvent accéder à cette page
$roles_autorises = ['DAF', 'DG', 'DGA', 'PROMOTEUR'];

if (!in_array($role_nom, $roles_autorises, true)) {
    header('Location: acces_refuse.php');
    exit;
}

// Récupérer les informations de l'utilisateur connecté
if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ? LIMIT 1");
} else {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ? AND actif = 1 LIMIT 1");
}
$stmt->execute([$user_id]);
$user = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

// ===== TRAITEMENT DES ACTIONS (POST) =====
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'marquer_lu' && isset($_POST['id_rapport'])) {
        $id = (int)$_POST['id_rapport'];
        try {
            $stmt = $pdo->prepare("
                UPDATE rapports_daf 
                SET statut = 'lu', date_lecture = NOW() 
                WHERE id_rapport = ? AND statut = 'envoye'
            ");
            $stmt->execute([$id]);
            $_SESSION['flash_success'] = "Rapport marqué comme lu.";
        } catch (PDOException $e) {
            $_SESSION['flash_error'] = "Erreur : " . $e->getMessage();
        }
        header('Location: daf_rapports_recus.php');
        exit;
    }
    
    if ($_POST['action'] === 'traiter_rapport' && isset($_POST['id_rapport'], $_POST['commentaire'])) {
        $id = (int)$_POST['id_rapport'];
        $commentaire = trim($_POST['commentaire']);
        
        try {
            $stmt = $pdo->prepare("
                UPDATE rapports_daf 
                SET statut = 'traite', date_traitement = NOW(), commentaire_daf = ? 
                WHERE id_rapport = ?
            ");
            $stmt->execute([$commentaire, $id]);
            $_SESSION['flash_success'] = "Rapport traité avec succès.";
        } catch (PDOException $e) {
            $_SESSION['flash_error'] = "Erreur : " . $e->getMessage();
        }
        header('Location: daf_rapports_recus.php');
        exit;
    }
}

// Notification flash (post-redirection)
$success = $_SESSION['flash_success'] ?? null;
$error = $_SESSION['flash_error'] ?? null;
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

// ===== RÉCUPÉRER LES RAPPORTS REÇUS =====
$rapports_recus = [];
try {
    // 1. On récupère d'abord les rapports bruts
    $stmt = $pdo->query("SELECT * FROM rapports_daf ORDER BY date_creation DESC LIMIT 100");
    $rapports_raw = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // 2. On enrichit chaque rapport avec le nom de l'expéditeur
    foreach ($rapports_raw as $r) {
        $nom_expediteur = "Expéditeur inconnu";
        $role_expediteur = "Non spécifié";

        // Cas A : L'expéditeur est dans la table utilisateurs
        if (!empty($r['id_utilisateur'])) {
            $stmtUser = $pdo->prepare("SELECT nom, prenom, nom_role FROM utilisateurs WHERE id_utilisateur = ? LIMIT 1");
            $stmtUser->execute([$r['id_utilisateur']]);
            if ($u = $stmtUser->fetch(PDO::FETCH_ASSOC)) {
                $nom_expediteur = trim(($u['nom'] ?? '') . ' ' . ($u['prenom'] ?? ''));
                $role_expediteur = $u['nom_role'] ?? 'Utilisateur';
            }
        } 
        
        // Cas B : Si pas trouvé et qu'un ID admin est présent
        if ($nom_expediteur === "Expéditeur inconnu" && !empty($r['id_expediteur_admin'])) {
            $stmtAdmin = $pdo->prepare("SELECT nom, prenom, fonction FROM personnel_administratif WHERE id_personnel = ? LIMIT 1");
            $stmtAdmin->execute([$r['id_expediteur_admin']]);
            if ($p = $stmtAdmin->fetch(PDO::FETCH_ASSOC)) {
                $nom_expediteur = trim(($p['nom'] ?? '') . ' ' . ($p['prenom'] ?? ''));
                $role_expediteur = $p['fonction'] ?? 'Personnel Admin';
            }
        }

        // Cas C : Sécurité si l'ID utilisateur pointe en réalité vers personnel_administratif
        if ($nom_expediteur === "Expéditeur inconnu" && !empty($r['id_utilisateur'])) {
            $stmtAlt = $pdo->prepare("SELECT nom, prenom, fonction FROM personnel_administratif WHERE id_personnel = ? LIMIT 1");
            $stmtAlt->execute([$r['id_utilisateur']]);
            if ($p = $stmtAlt->fetch(PDO::FETCH_ASSOC)) {
                $nom_expediteur = trim(($p['nom'] ?? '') . ' ' . ($p['prenom'] ?? ''));
                $role_expediteur = $p['fonction'] ?? 'Personnel Admin';
            }
        }

        $r['envoye_par'] = $nom_expediteur;
        $r['role_envoyeur'] = $role_expediteur;
        $rapports_recus[] = $r;
    }
} catch (PDOException $e) {
    error_log("Erreur récupération rapports reçus: " . $e->getMessage());
}
// ===== STATISTIQUES =====
$stats = [
    'total' => 0,
    'non_lus' => 0,
    'en_attente_traitement' => 0,
    'urgents' => 0
];

try {
    $stmt = $pdo->query("
        SELECT 
            COUNT(*) as total,
            COUNT(CASE WHEN statut = 'envoye' THEN 1 END) as non_lus,
            COUNT(CASE WHEN statut = 'lu' THEN 1 END) as en_attente_traitement,
            COUNT(CASE WHEN priorite = 'urgente' AND statut != 'traite' THEN 1 END) as urgents
        FROM rapports_daf
    ");
    $resStats = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($resStats) {
        $stats = array_merge($stats, $resStats);
    }
} catch (PDOException $e) {
    error_log("Erreur statistiques rapports: " . $e->getMessage());
}

// ===== FONCTIONS UTILITAIRES =====
function formatDate(?string $date): string {
    if (empty($date)) return '-';
    return date('d/m/Y H:i', strtotime($date));
}

function getBadgeStatut(string $statut): string {
    $badges = [
        'envoye' => '<span class="badge badge-warning">Non lu</span>',
        'lu'     => '<span class="badge badge-info">À traiter</span>',
        'traite' => '<span class="badge badge-success">Traité</span>'
    ];
    return $badges[$statut] ?? '<span class="badge badge-secondary">' . htmlspecialchars($statut) . '</span>';
}

function getBadgePriorite(string $priorite): string {
    $badges = [
        'basse'   => '<span class="badge badge-secondary">Basse</span>',
        'normale' => '<span class="badge badge-info">Normale</span>',
        'haute'   => '<span class="badge badge-warning">Haute</span>',
        'urgente' => '<span class="badge badge-danger">Urgente</span>'
    ];
    return $badges[$priorite] ?? '<span class="badge badge-secondary">' . htmlspecialchars($priorite) . '</span>';
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Rapports Reçus - DAF CSHA</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --primary: #0A1A2F;
            --secondary: #1E3A8A;
            --blue-light: #60A5FA;
            --surface: #E2E8F0;
            --white: #FFFFFF;
            --gold: #FACC15;
            --success: #22C55E;
            --danger: #EF4444;
            --warning: #F59E0B;
            --text: #1E293B;
            --text-light: #64748B;
            --sidebar-width: 250px;
            --radius: 14px;
            --shadow: 0 4px 20px rgba(10,26,47,0.08);
        }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: 'Inter', sans-serif; background: #F1F5F9; color: var(--text); min-height: 100vh; display: flex; }

        .sidebar {
            width: var(--sidebar-width);
            background: var(--primary);
            color: var(--white);
            padding: 20px 0;
            position: fixed;
            height: 100vh;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            box-shadow: 4px 0 20px rgba(10,26,47,0.3);
            z-index: 100;
        }
        .sidebar .brand { font-size: 18px; font-weight: 800; padding: 0 20px 20px 20px; border-bottom: 1px solid rgba(250,204,21,0.2); display: flex; align-items: center; gap: 12px; }
        .sidebar .brand img { height: 40px; width: 40px; border-radius: 50%; object-fit: cover; border: 2px solid var(--gold); }
        .sidebar ul { list-style: none; margin-top: 20px; }
        .sidebar ul li a { display: flex; align-items: center; gap: 12px; padding: 12px 20px; color: #94A3B8; text-decoration: none; transition: all 0.3s; font-size: 14px; border-left: 3px solid transparent; }
        .sidebar ul li a:hover, .sidebar ul li a.active { background: rgba(96,165,250,0.1); color: var(--blue-light); border-left-color: var(--gold); }
        .sidebar ul li a i { width: 20px; }
        .logout-btn { margin: 20px; padding: 10px; background: rgba(239,68,68,0.15); color: var(--white); text-align: center; text-decoration: none; border-radius: 8px; display: flex; align-items: center; justify-content: center; gap: 8px; transition: all 0.3s; border: 1px solid rgba(239,68,68,0.3); }
        .logout-btn:hover { background: var(--danger); }

        .main { margin-left: var(--sidebar-width); flex: 1; padding: 25px 30px; }

        .topbar {
            display: flex; justify-content: space-between; align-items: center; margin-bottom: 25px;
            background: var(--white); padding: 15px 25px; border-radius: var(--radius); box-shadow: var(--shadow);
            border: 1px solid var(--surface); border-bottom: 3px solid var(--gold); flex-wrap: wrap; gap: 10px;
        }
        .topbar h1 { font-size: 20px; color: var(--primary); display: flex; align-items: center; gap: 12px; }
        .topbar h1 i { color: var(--gold); }
        .user-info { display: flex; align-items: center; gap: 15px; }
        .user-info .avatar { width: 42px; height: 42px; border-radius: 50%; background: var(--secondary); color: var(--white); display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 16px; border: 2px solid var(--gold); }
        .user-info .name { font-weight: 600; font-size: 14px; }
        .user-info .role { font-size: 12px; color: var(--text-light); }

        .alert { padding: 14px 20px; border-radius: var(--radius); margin-bottom: 20px; display: flex; align-items: center; gap: 12px; }
        .alert-success { background: #D1FAE5; color: #065F46; border-left: 4px solid var(--success); }
        .alert-error { background: #FEE2E2; color: #991B1B; border-left: 4px solid var(--danger); }

        .stats-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 15px; margin-bottom: 25px; }
        .stat-card { background: var(--white); border-radius: var(--radius); padding: 18px 20px; box-shadow: var(--shadow); display: flex; align-items: center; gap: 15px; border: 1px solid var(--surface); }
        .stat-card .icon { width: 48px; height: 48px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 20px; color: var(--white); }
        .stat-card .value { font-size: 24px; font-weight: 700; color: var(--primary); }
        .stat-card .label { font-size: 13px; color: var(--text-light); }

        .card { background: var(--white); border-radius: var(--radius); box-shadow: var(--shadow); border: 1px solid var(--surface); padding: 20px; margin-bottom: 25px; }
        .card-header { display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid var(--surface); padding-bottom: 15px; margin-bottom: 20px; }
        .card-header h3 { font-size: 18px; color: var(--primary); display: flex; align-items: center; gap: 10px; }

        .table-wrapper { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; }
        th { background: var(--primary); color: var(--white); padding: 12px 15px; font-size: 12px; text-transform: uppercase; letter-spacing: 0.5px; text-align: left; }
        td { padding: 12px 15px; border-bottom: 1px solid var(--surface); font-size: 14px; }
        tr:hover { background: #F8FAFC; }

        .badge { padding: 4px 10px; border-radius: 12px; font-size: 11px; font-weight: bold; display: inline-block; }
        .badge-success { background: #D1FAE5; color: #065F46; }
        .badge-warning { background: #FEF3C7; color: #92400E; }
        .badge-danger { background: #FEE2E2; color: #991B1B; }
        .badge-info { background: #DBEAFE; color: var(--secondary); }
        .badge-secondary { background: #E2E8F0; color: var(--text); }

        .btn { padding: 8px 16px; border: none; border-radius: 8px; font-weight: 600; cursor: pointer; display: inline-flex; align-items: center; gap: 8px; font-size: 13px; transition: all 0.3s; background: var(--secondary); color: white; }
        .btn:hover { transform: translateY(-2px); opacity: 0.9; }
        .btn-secondary { background: var(--text-light); }
        .btn-success { background: var(--success); }
        .btn-info { background: var(--blue-light); }
        .btn-sm { padding: 6px 12px; font-size: 12px; }

        .empty-state { text-align: center; padding: 40px; color: var(--text-light); }
        .empty-state i { font-size: 48px; margin-bottom: 10px; }

        .rapport-detail {
            background: #F8FAFC;
            border-left: 4px solid var(--secondary);
            padding: 15px;
            margin-top: 5px;
            margin-bottom: 15px;
            border-radius: 8px;
        }

        .modal {
            display: none;
            position: fixed;
            top: 0; left: 0;
            width: 100%; height: 100%;
            background: rgba(0,0,0,0.5);
            z-index: 1000;
            justify-content: center;
            align-items: center;
        }
        .modal.active { display: flex; }
        .modal-content {
            background: var(--white);
            border-radius: var(--radius);
            padding: 25px;
            width: 90%;
            max-width: 600px;
            max-height: 90vh;
            overflow-y: auto;
        }
        .modal-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; border-bottom: 2px solid var(--surface); padding-bottom: 15px; }
        .modal-header h3 { font-size: 18px; color: var(--primary); }
        .close-modal { background: none; border: none; font-size: 24px; cursor: pointer; color: var(--text-light); }

        .form-group { margin-bottom: 15px; }
        .form-group label { display: block; font-size: 14px; font-weight: 600; color: var(--secondary); margin-bottom: 5px; }
        .form-group textarea {
            width: 100%; padding: 10px 12px; border: 2px solid var(--surface); border-radius: 8px; font-size: 14px; outline: none; transition: all 0.3s; min-height: 100px; resize: vertical;
        }
        .form-group textarea:focus { border-color: var(--blue-light); box-shadow: 0 0 0 4px rgba(96,165,250,0.1); }

        @media (max-width: 768px) {
            .sidebar { transform: translateX(-100%); position: fixed; z-index: 200; width: 280px; }
            .sidebar.open { transform: translateX(0); }
            .main { margin-left: 0; padding: 15px; }
            .stats-grid { grid-template-columns: repeat(2, 1fr); }
            .topbar { flex-direction: column; align-items: flex-start; }
        }
    </style>
</head>
<body>

<aside class="sidebar">
    <div>
        <div class="brand"><img src="de.jpg" alt="Logo"> CSHA</div>
        <ul>
            <li><a href="admin_daf.php"><i class="fas fa-tachometer-alt"></i> Tableau de bord</a></li>
            <li><a href="daf_rapports_recus.php" class="active"><i class="fas fa-inbox"></i> Rapports reçus</a></li>
            <li><a href="admin_paiements.php"><i class="fas fa-money-bill-wave"></i> Paiements</a></li>
        </ul>
    </div>
    <a href="logout.php" class="logout-btn"><i class="fas fa-sign-out-alt"></i> Déconnexion</a>
</aside>

<main class="main">
    <div class="topbar">
        <h1><i class="fas fa-inbox"></i> Rapports reçus</h1>
        <div class="user-info">
            <div class="avatar"><?= htmlspecialchars(strtoupper(substr($user['prenom'] ?? 'D', 0, 1))) ?></div>
            <div>
                <div class="name"><?= htmlspecialchars(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? 'DAF')) ?></div>
                <div class="role"><?= htmlspecialchars($role_nom ?? 'DAF') ?></div>
            </div>
        </div>
    </div>

    <?php if ($success): ?><div class="alert alert-success"><i class="fas fa-check-circle"></i> <?= htmlspecialchars($success) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-error"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($error) ?></div><?php endif; ?>

    <!-- STATISTIQUES -->
    <div class="stats-grid">
        <div class="stat-card"><div class="icon" style="background:var(--secondary);"><i class="fas fa-inbox"></i></div><div><div class="value"><?= (int)($stats['total'] ?? 0) ?></div><div class="label">Total reçus</div></div></div>
        <div class="stat-card"><div class="icon" style="background:var(--warning);"><i class="fas fa-envelope"></i></div><div><div class="value"><?= (int)($stats['non_lus'] ?? 0) ?></div><div class="label">Non lus</div></div></div>
        <div class="stat-card"><div class="icon" style="background:var(--blue-light);"><i class="fas fa-tasks"></i></div><div><div class="value"><?= (int)($stats['en_attente_traitement'] ?? 0) ?></div><div class="label">À traiter</div></div></div>
        <div class="stat-card"><div class="icon" style="background:var(--danger);"><i class="fas fa-exclamation-triangle"></i></div><div><div class="value"><?= (int)($stats['urgents'] ?? 0) ?></div><div class="label">Urgents</div></div></div>
    </div>

    <!-- LISTE DES RAPPORTS REÇUS -->
    <div class="card">
        <div class="card-header">
            <h3><i class="fas fa-list" style="color:var(--secondary);"></i> Rapports reçus du gestionnaire et comptable</h3>
        </div>
        
        <?php if (empty($rapports_recus)): ?>
            <div class="empty-state">
                <i class="fas fa-inbox"></i>
                <h3>Aucun rapport reçu</h3>
                <p>Les rapports envoyés par le gestionnaire et le comptable apparaîtront ici.</p>
            </div>
        <?php else: ?>
            <div class="table-wrapper">
                <table>
                    <thead>
                        <tr>
                            <th>Envoyé par</th>
                            <th>Titre</th>
                            <th>Type</th>
                            <th>Priorité</th>
                            <th>Statut</th>
                            <th>Date</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rapports_recus as $rapport): ?>
                            <tr>
                                <td>
                                    <strong><?= htmlspecialchars(!empty($rapport['envoye_par']) ? $rapport['envoye_par'] : 'Utilisateur Inconnu') ?></strong>
                                    <br><small style="color:var(--text-light);"><?= htmlspecialchars($rapport['role_envoyeur'] ?? '') ?></small>
                                </td>
                                <td><strong><?= htmlspecialchars($rapport['titre']) ?></strong></td>
                                <td><?= htmlspecialchars($rapport['type_rapport']) ?></td>
                                <td><?= getBadgePriorite($rapport['priorite']) ?></td>
                                <td><?= getBadgeStatut($rapport['statut']) ?></td>
                                <td><?= formatDate($rapport['date_creation']) ?></td>
                                <td>
                                    <?php if ($rapport['statut'] === 'envoye'): ?>
                                        <form method="POST" style="display:inline;">
                                            <input type="hidden" name="action" value="marquer_lu">
                                            <input type="hidden" name="id_rapport" value="<?= (int)$rapport['id_rapport'] ?>">
                                            <button type="submit" class="btn btn-info btn-sm"><i class="fas fa-eye"></i> Marquer lu</button>
                                        </form>
                                    <?php elseif ($rapport['statut'] === 'lu'): ?>
                                        <button onclick="openTraitementModal(<?= (int)$rapport['id_rapport'] ?>, <?= htmlspecialchars(json_encode($rapport['titre']), ENT_QUOTES, 'UTF-8') ?>)" class="btn btn-success btn-sm"><i class="fas fa-check"></i> Traiter</button>
                                    <?php else: ?>
                                        <span class="badge badge-success"><i class="fas fa-check-double"></i> Traité</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <!-- Contenu détaillé du rapport -->
                            <tr>
                                <td colspan="7" style="padding-top:0;">
                                    <div class="rapport-detail">
                                        <strong><i class="fas fa-file-alt"></i> Contenu :</strong>
                                        <p style="margin-top:5px; white-space: pre-line;"><?= htmlspecialchars($rapport['contenu']) ?></p>
                                        <?php if (!empty($rapport['commentaire_daf'])): ?>
                                            <div style="margin-top:10px; padding:10px; background:#E2E8F0; border-radius:6px;">
                                                <strong><i class="fas fa-comment"></i> Votre commentaire :</strong>
                                                <p style="white-space: pre-line;"><?= htmlspecialchars($rapport['commentaire_daf']) ?></p>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</main>

<!-- MODAL DE TRAITEMENT -->
<div class="modal" id="traitementModal">
    <div class="modal-content">
        <div class="modal-header">
            <h3><i class="fas fa-check-circle" style="color:var(--success);"></i> Traiter le rapport</h3>
            <button class="close-modal" onclick="closeTraitementModal()">&times;</button>
        </div>
        <form method="POST" action="daf_rapports_recus.php">
            <input type="hidden" name="action" value="traiter_rapport">
            <input type="hidden" name="id_rapport" id="modalRapportId">
            <div class="form-group">
                <label><strong>Rapport :</strong> <span id="modalRapportTitre"></span></label>
            </div>
            <div class="form-group">
                <label for="commentaire"><i class="fas fa-comment"></i> Commentaire de traitement</label>
                <textarea id="commentaire" name="commentaire" placeholder="Ajoutez vos observations ou instructions pour le gestionnaire/comptable..." required></textarea>
            </div>
            <div style="display:flex; gap:10px; justify-content:flex-end;">
                <button type="button" class="btn btn-secondary" onclick="closeTraitementModal()">Annuler</button>
                <button type="submit" class="btn btn-success"><i class="fas fa-check"></i> Valider le traitement</button>
            </div>
        </form>
    </div>
</div>

<script>
function openTraitementModal(id, titre) {
    document.getElementById('modalRapportId').value = id;
    document.getElementById('modalRapportTitre').textContent = titre;
    document.getElementById('traitementModal').classList.add('active');
}

function closeTraitementModal() {
    document.getElementById('traitementModal').classList.remove('active');
}

document.getElementById('traitementModal').addEventListener('click', function(e) {
    if (e.target === this) { 
        closeTraitementModal(); 
    }
});
</script>
</body>
</html>