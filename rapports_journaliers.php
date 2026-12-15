<?php
// rapports_journaliers.php - Page Gestionnaire pour envoyer des rapports quotidiens au DAF

session_start();

// Vérifier si l'utilisateur est connecté
if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// =========================================================
// CONFIGURATION UTILISATEUR
// =========================================================
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$user_id = (int)($_SESSION['user_id'] ?? 0);
$user = [];
$role_nom = 'UTILISATEUR';

// Récupérer les infos de l'utilisateur
if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("
        SELECT u.*, r.nom_role
        FROM utilisateurs u
        LEFT JOIN roles r ON r.id_role = u.id_role
        WHERE u.id_utilisateur = ?
        LIMIT 1
    ");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
} elseif ($type_utilisateur === 'personnel') {
    $stmt = $pdo->prepare("
        SELECT p.*, r.nom_role
        FROM personnel_administratif p
        LEFT JOIN roles r ON r.id_role = p.id_role
        WHERE p.id_personnel = ? AND p.actif = 1
        LIMIT 1
    ");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
}

$role_nom = $user['nom_role'] ?? 'UTILISATEUR';

// =========================================================
// CRÉATION DE LA TABLE RAPPORTS_DAF SI ELLE N'EXISTE PAS (Sécurité)
// =========================================================
try {
    $stmt = $pdo->query("SHOW TABLES LIKE 'rapports_daf'");
    if ($stmt->rowCount() == 0) {
        $pdo->exec("
            CREATE TABLE rapports_daf (
                id_rapport INT PRIMARY KEY AUTO_INCREMENT,
                id_utilisateur INT NOT NULL,
                titre VARCHAR(200) NOT NULL,
                contenu TEXT NOT NULL,
                type_rapport ENUM('financier', 'operationnel', 'recouvrement', 'alerte') DEFAULT 'operationnel',
                statut ENUM('envoye', 'lu', 'traite') DEFAULT 'envoye',
                priorite ENUM('basse', 'normale', 'haute', 'urgente') DEFAULT 'normale',
                date_creation TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                date_lecture TIMESTAMP NULL,
                date_traitement TIMESTAMP NULL,
                commentaire_daf TEXT,
                FOREIGN KEY (id_utilisateur) REFERENCES utilisateurs(id_utilisateur) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }
} catch (PDOException $e) {
    // Ignorer
}

// =========================================================
// TRAITEMENT DU FORMULAIRE D'ENVOI
// =========================================================
$message = '';
$message_type = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'envoyer_rapport') {
        $titre = trim($_POST['titre'] ?? '');
        $contenu = trim($_POST['contenu'] ?? '');
        $type_rapport = $_POST['type_rapport'] ?? 'operationnel';
        $priorite = $_POST['priorite'] ?? 'normale';

        if (!in_array($type_rapport, ['financier', 'operationnel', 'recouvrement', 'alerte'], true)) {
            $type_rapport = 'operationnel';
        }
        if (!in_array($priorite, ['basse', 'normale', 'haute', 'urgente'], true)) {
            $priorite = 'normale';
        }

        if (empty($titre) || empty($contenu)) {
            $message = "Veuillez renseigner le titre et le contenu du rapport.";
            $message_type = 'error';
        } else {
            try {
                $stmt = $pdo->prepare("INSERT INTO rapports_daf (id_utilisateur, titre, contenu, type_rapport, priorite) VALUES (?, ?, ?, ?, ?)");
                $stmt->execute([$user_id, $titre, $contenu, $type_rapport, $priorite]);

                $message = "✅ Rapport envoyé avec succès au DAF !";
                $message_type = 'success';
            } catch (PDOException $e) {
                $message = "Erreur lors de l'envoi : " . $e->getMessage();
                $message_type = 'error';
            }
        }
    }
}

// =========================================================
// RÉCUPÉRATION DE L'HISTORIQUE DES RAPPORTS ENVOYÉS
// =========================================================
$mes_rapports = [];
try {
    $stmt = $pdo->prepare("SELECT * FROM rapports_daf WHERE id_utilisateur = ? ORDER BY date_creation DESC LIMIT 50");
    $stmt->execute([$user_id]);
    $mes_rapports = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $mes_rapports = [];
}

// Statistiques personnelles
$nb_total = count($mes_rapports);
$nb_envoye = count(array_filter($mes_rapports, fn($r) => $r['statut'] === 'envoye'));
$nb_lu = count(array_filter($mes_rapports, fn($r) => $r['statut'] === 'lu'));
$nb_traite = count(array_filter($mes_rapports, fn($r) => $r['statut'] === 'traite'));

// Fonctions utilitaires pour l'affichage
function formatDate($date) {
    if (empty($date)) return '-';
    return date('d/m/Y H:i', strtotime($date));
}

function getBadgeStatut($statut) {
    $badges = [
        'envoye' => '<span class="badge badge-warning">Envoyé</span>',
        'lu' => '<span class="badge badge-info">Lu (à traiter)</span>',
        'traite' => '<span class="badge badge-success">Traité</span>'
    ];
    return $badges[$statut] ?? '<span class="badge badge-secondary">' . $statut . '</span>';
}

function getBadgePriorite($priorite) {
    $badges = [
        'basse' => '<span class="badge badge-secondary">Basse</span>',
        'normale' => '<span class="badge badge-info">Normale</span>',
        'haute' => '<span class="badge badge-warning">Haute</span>',
        'urgente' => '<span class="badge badge-danger">Urgente</span>'
    ];
    return $badges[$priorite] ?? '<span class="badge badge-secondary">' . $priorite . '</span>';
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Rapports Journaliers - CSHA</title>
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

        .alert {
            padding: 14px 20px; border-radius: var(--radius); margin-bottom: 20px; display: flex; align-items: center; gap: 12px;
        }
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

        .form-group { margin-bottom: 15px; }
        .form-group label { display: block; font-size: 14px; font-weight: 600; color: var(--secondary); margin-bottom: 5px; }
        .form-group input, .form-group select, .form-group textarea {
            width: 100%; padding: 10px 12px; border: 2px solid var(--surface); border-radius: 8px; font-size: 14px; outline: none; transition: all 0.3s; background: #F8FAFC;
        }
        .form-group input:focus, .form-group select:focus, .form-group textarea:focus {
            border-color: var(--blue-light); box-shadow: 0 0 0 4px rgba(96,165,250,0.1); background: var(--white);
        }
        .form-group textarea { min-height: 120px; resize: vertical; }
        .form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 15px; }

        .btn { padding: 10px 20px; border: none; border-radius: 8px; font-weight: 600; cursor: pointer; display: inline-flex; align-items: center; gap: 8px; font-size: 14px; transition: all 0.3s; }
        .btn:hover { transform: translateY(-2px); opacity: 0.9; }
        .btn-primary { background: var(--secondary); color: white; border: 1px solid var(--blue-light); }
        .btn-success { background: var(--success); color: white; }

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

        .empty-state { text-align: center; padding: 40px; color: var(--text-light); }
        .empty-state i { font-size: 48px; margin-bottom: 10px; }

        @media (max-width: 768px) {
            .sidebar { transform: translateX(-100%); position: fixed; z-index: 200; width: 280px; }
            .sidebar.open { transform: translateX(0); }
            .main { margin-left: 0; padding: 15px; }
            .stats-grid { grid-template-columns: repeat(2, 1fr); }
            .form-row { grid-template-columns: 1fr; }
            .topbar { flex-direction: column; align-items: flex-start; }
        }
    </style>
</head>
<body>

<aside class="sidebar">
    <div>
        <div class="brand"><img src="de.jpg" alt="Logo"> CSHA</div>
        <ul>
            <li><a href="gestionnaire_dashboard.php"><i class="fas fa-tachometer-alt"></i> Tableau de bord</a></li>
            <li><a href="rapports_journaliers.php" class="active"><i class="fas fa-paper-plane"></i> Rapports Journaliers</a></li>
            <li><a href="admin_paiements.php"><i class="fas fa-money-bill-wave"></i> Paiements</a></li>
        </ul>
    </div>
    <a href="logout.php" class="logout-btn"><i class="fas fa-sign-out-alt"></i> Déconnexion</a>
</aside>

<main class="main">
    <div class="topbar">
        <h1><i class="fas fa-paper-plane"></i> Rapports Journaliers</h1>
        <div class="user-info">
            <div class="avatar"><?= strtoupper(substr($user['prenom'] ?? 'G', 0, 1)) ?></div>
            <div>
                <div class="name"><?= htmlspecialchars($user['prenom'] ?? '') . ' ' . htmlspecialchars($user['nom'] ?? 'Gestionnaire') ?></div>
                <div class="role"><?= htmlspecialchars($role_nom ?? 'GESTIONNAIRE') ?></div>
            </div>
        </div>
    </div>

    <?php if (!empty($message)): ?>
        <div class="alert alert-<?= $message_type ?>">
            <i class="fas <?= $message_type === 'success' ? 'fa-check-circle' : 'fa-exclamation-circle' ?>"></i>
            <?= htmlspecialchars($message) ?>
        </div>
    <?php endif; ?>

    <!-- STATISTIQUES -->
    <div class="stats-grid">
        <div class="stat-card">
            <div class="icon" style="background:var(--secondary);"><i class="fas fa-file-alt"></i></div>
            <div><div class="value"><?= $nb_total ?></div><div class="label">Total envoyés</div></div>
        </div>
        <div class="stat-card">
            <div class="icon" style="background:var(--warning);"><i class="fas fa-clock"></i></div>
            <div><div class="value"><?= $nb_envoye ?></div><div class="label">En attente</div></div>
        </div>
        <div class="stat-card">
            <div class="icon" style="background:var(--blue-light);"><i class="fas fa-eye"></i></div>
            <div><div class="value"><?= $nb_lu ?></div><div class="label">Lus par le DAF</div></div>
        </div>
        <div class="stat-card">
            <div class="icon" style="background:var(--success);"><i class="fas fa-check-double"></i></div>
            <div><div class="value"><?= $nb_traite ?></div><div class="label">Traités</div></div>
        </div>
    </div>

    <!-- CARD FORMULAIRE -->
    <div class="card">
        <div class="card-header">
            <h3><i class="fas fa-edit" style="color:var(--secondary);"></i> Rédiger un rapport du jour</h3>
        </div>
        <form method="POST" action="rapports_journaliers.php">
            <input type="hidden" name="action" value="envoyer_rapport">
            
            <div class="form-group">
                <label><i class="fas fa-heading"></i> Titre du rapport <span style="color:var(--danger);">*</span></label>
                <input type="text" name="titre" placeholder="Ex: Rapport quotidien - Encaissements du jour" required>
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label><i class="fas fa-tag"></i> Type de rapport</label>
                    <select name="type_rapport">
                        <option value="operationnel">Opérationnel</option>
                        <option value="financier">Financier</option>
                        <option value="recouvrement">Recouvrement</option>
                        <option value="alerte">Alerte</option>
                    </select>
                </div>
                <div class="form-group">
                    <label><i class="fas fa-exclamation-triangle"></i> Priorité</label>
                    <select name="priorite">
                        <option value="normale">Normale</option>
                        <option value="basse">Basse</option>
                        <option value="haute">Haute</option>
                        <option value="urgente">Urgente</option>
                    </select>
                </div>
            </div>

            <div class="form-group">
                <label><i class="fas fa-align-left"></i> Contenu détaillé <span style="color:var(--danger);">*</span></label>
                <textarea name="contenu" placeholder="Décrivez les opérations du jour, les difficultés rencontrées, les encaissements, etc." required></textarea>
            </div>

            <button type="submit" class="btn btn-primary">
                <i class="fas fa-paper-plane"></i> Envoyer au DAF
            </button>
        </form>
    </div>

    <!-- CARD HISTORIQUE -->
    <div class="card">
        <div class="card-header">
            <h3><i class="fas fa-history" style="color:var(--secondary);"></i> Historique de mes rapports</h3>
        </div>
        
        <?php if (empty($mes_rapports)): ?>
            <div class="empty-state">
                <i class="fas fa-folder-open"></i>
                <h3>Aucun rapport envoyé pour le moment</h3>
                <p>Vos rapports apparaîtront ici dès que vous les aurez envoyés.</p>
            </div>
        <?php else: ?>
            <div class="table-wrapper">
                <table>
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Titre</th>
                            <th>Type</th>
                            <th>Priorité</th>
                            <th>Statut</th>
                            <th>Réponse du DAF</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($mes_rapports as $r): ?>
                            <tr>
                                <td><strong><?= formatDate($r['date_creation']) ?></strong></td>
                                <td><?= htmlspecialchars($r['titre']) ?></td>
                                <td><?= htmlspecialchars($r['type_rapport']) ?></td>
                                <td><?= getBadgePriorite($r['priorite']) ?></td>
                                <td><?= getBadgeStatut($r['statut']) ?></td>
                                <td>
                                    <?php if (!empty($r['commentaire_daf'])): ?>
                                        <small style="color:var(--text-light);"><i class="fas fa-comment"></i> <?= nl2br(htmlspecialchars($r['commentaire_daf'])) ?></small>
                                    <?php else: ?>
                                        <small style="color:var(--text-light);">-</small>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</main>

</body>
</html>