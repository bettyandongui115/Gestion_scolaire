<?php
declare(strict_types=1);

// ========================================
// DAF - GESTION DES SALAIRES ET PAIEMENTS
// ========================================

session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// Messages (initialisés tout en haut pour ne pas être écrasés plus loin)
$message = '';
$message_type = '';

// ===== RÉCUPÉRATION DU RÔLE =====
$user_id = (int)$_SESSION['user_id'];
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';

$role_nom = null;
if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role
        FROM utilisateurs u
        INNER JOIN roles r ON r.id_role = u.id_role
        WHERE u.id_utilisateur = ?
        LIMIT 1
    ");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch(PDO::FETCH_ASSOC);
    $role_nom = $role['nom_role'] ?? null;
} elseif ($type_utilisateur === 'personnel') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role
        FROM personnel_administratif p
        INNER JOIN roles r ON r.id_role = p.id_role
        WHERE p.id_personnel = ? AND p.actif = 1
        LIMIT 1
    ");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch(PDO::FETCH_ASSOC);
    $role_nom = $role['nom_role'] ?? null;
}

$_SESSION['role_nom'] = $role_nom;

if ($role_nom !== 'DAF') {
    header('Location: admin_gestionnaire.php');
    exit;
}

// ===== INFOS UTILISATEUR =====
if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ? LIMIT 1");
} else {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ? AND actif = 1 LIMIT 1");
}
$stmt->execute([$user_id]);
$user = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
$user_name = ($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? 'Utilisateur');

// ============================================================
// VÉRIFICATION / CRÉATION / MISE À JOUR DES TABLES
// ============================================================

/**
 * Vérifie si une table existe dans la base courante.
 *
 * @param PDO    $pdo
 * @param string $table
 * @return bool
 */
function tableExists(PDO $pdo, string $table): bool {
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
        $stmt->execute([$table]);
        return (int)$stmt->fetchColumn() > 0;
    } catch (PDOException $e) {
        return false;
    }
}

/**
 * Vérifie si une colonne existe dans une table.
 *
 * @param PDO    $pdo
 * @param string $table
 * @param string $column
 * @return bool
 */
function columnExists(PDO $pdo, string $table, string $column): bool {
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
        $stmt->execute([$table, $column]);
        return (int)$stmt->fetchColumn() > 0;
    } catch (PDOException $e) {
        return false;
    }
}

try {
    if (!tableExists($pdo, 'paiements_salaires')) {
        $pdo->exec("
            CREATE TABLE paiements_salaires (
                id_paiement_salaire INT AUTO_INCREMENT PRIMARY KEY,
                enseignant_id INT NOT NULL,
                mois_paiement VARCHAR(7) NOT NULL,
                montant DECIMAL(10,2) NOT NULL,
                statut ENUM('valide','approuve','annule','en_attente') DEFAULT 'en_attente',
                caisse_id INT,
                reference VARCHAR(50),
                date_paiement DATETIME DEFAULT CURRENT_TIMESTAMP,
                valide_par INT,
                commentaire TEXT
            )
        ");
    } else {
        // La table existe déjà (ancienne version) : on ajoute les colonnes manquantes,
        // ce qui corrige l'erreur « Unknown column 'p.reference' ».
        $colonnes_requises = [
            'enseignant_id' => 'INT NULL',
            'mois_paiement' => 'VARCHAR(7) NULL',
            'montant'       => 'DECIMAL(10,2) NOT NULL DEFAULT 0',
            'statut'        => "ENUM('valide','approuve','annule','en_attente') NOT NULL DEFAULT 'en_attente'",
            'caisse_id'     => 'INT NULL',
            'reference'     => 'VARCHAR(50) NULL',
            'date_paiement' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
            'valide_par'    => 'INT NULL',
            'commentaire'   => 'TEXT NULL',
        ];
        foreach ($colonnes_requises as $colonne => $definition) {
            if (!columnExists($pdo, 'paiements_salaires', $colonne)) {
                $pdo->exec("ALTER TABLE paiements_salaires ADD COLUMN `$colonne` $definition");
            }
        }
    }
} catch (PDOException $e) {
    $message = "❌ Erreur table paiements_salaires : " . $e->getMessage();
    $message_type = 'danger';
}

// ============================================================
// TRAITEMENT DES ACTIONS (approuver / annuler)
// ============================================================
$action = $_GET['action'] ?? '';
$id = (int)($_GET['id'] ?? 0);

if ($action === 'approuver' && $id > 0) {
    try {
        $stmt = $pdo->prepare("SELECT statut FROM paiements_salaires WHERE id_paiement_salaire = ?");
        $stmt->execute([$id]);
        $statut = $stmt->fetchColumn();
        if ($statut === 'en_attente') {
            $stmt = $pdo->prepare("UPDATE paiements_salaires SET statut = 'approuve', valide_par = ? WHERE id_paiement_salaire = ?");
            $stmt->execute([$user_id, $id]);
            $message = "✅ Paiement approuvé avec succès.";
            $message_type = 'success';
        } else {
            $message = "❌ Ce paiement ne peut pas être approuvé (statut actuel : " . (string)$statut . ").";
            $message_type = 'danger';
        }
    } catch (PDOException $e) {
        $message = "❌ Erreur : " . $e->getMessage();
        $message_type = 'danger';
    }
}

if ($action === 'annuler' && $id > 0) {
    try {
        $stmt = $pdo->prepare("UPDATE paiements_salaires SET statut = 'annule' WHERE id_paiement_salaire = ?");
        $stmt->execute([$id]);
        $message = "✅ Paiement annulé.";
        $message_type = 'success';
    } catch (PDOException $e) {
        $message = "❌ Erreur : " . $e->getMessage();
        $message_type = 'danger';
    }
}

// ============================================================
// FILTRES ET RÉCUPÉRATION DES DONNÉES
// ============================================================
$mois_filter = $_GET['mois'] ?? date('Y-m');
$statut_filter = $_GET['statut'] ?? 'tous';

// Liste des enseignants avec salaire défini pour le mois + éventuel paiement
$salaires = [];
try {
    $query = "
        SELECT 
            e.id_enseignant,
            e.matricule,
            e.prenom,
            e.nom,
            e.specialite,
            d.salaire_defini,
            d.mois,
            d.commentaire AS daf_commentaire,
            p.id_paiement_salaire,
            p.statut AS paiement_statut,
            p.montant AS paiement_montant,
            p.date_paiement,
            p.reference,
            p.caisse_id
        FROM daf_liste_enseignants d
        INNER JOIN enseignants e ON e.id_enseignant = d.enseignant_id
        LEFT JOIN paiements_salaires p ON p.enseignant_id = e.id_enseignant 
            AND p.mois_paiement = d.mois
        WHERE d.mois = ? AND d.statut = 'actif'
    ";
    $params = [$mois_filter];

    if ($statut_filter === 'null') {
        // Non payé = aucun paiement enregistré
        $query .= " AND p.id_paiement_salaire IS NULL";
    } elseif ($statut_filter !== 'tous') {
        $query .= " AND p.statut = ?";
        $params[] = $statut_filter;
    }

    $query .= " ORDER BY e.nom ASC";

    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $salaires = $stmt->fetchAll();

} catch (PDOException $e) {
    $salaires = [];
    $message = "Erreur SQL : " . $e->getMessage();
    $message_type = 'danger';
}

// ============================================================
// STATISTIQUES
// ============================================================
try {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM daf_liste_enseignants WHERE mois = ? AND statut = 'actif'");
    $stmt->execute([$mois_filter]);
    $total_definis = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare("
        SELECT COUNT(*) 
        FROM daf_liste_enseignants d
        LEFT JOIN paiements_salaires p ON p.enseignant_id = d.enseignant_id AND p.mois_paiement = d.mois
        WHERE d.mois = ? AND d.statut = 'actif' AND p.id_paiement_salaire IS NULL
    ");
    $stmt->execute([$mois_filter]);
    $non_payes = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare("
        SELECT COUNT(*) 
        FROM paiements_salaires p
        INNER JOIN daf_liste_enseignants d ON d.enseignant_id = p.enseignant_id AND d.mois = p.mois_paiement
        WHERE p.mois_paiement = ? AND p.statut = 'en_attente' AND d.statut = 'actif'
    ");
    $stmt->execute([$mois_filter]);
    $en_attente = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare("
        SELECT COUNT(*) 
        FROM paiements_salaires p
        INNER JOIN daf_liste_enseignants d ON d.enseignant_id = p.enseignant_id AND d.mois = p.mois_paiement
        WHERE p.mois_paiement = ? AND p.statut = 'approuve' AND d.statut = 'actif'
    ");
    $stmt->execute([$mois_filter]);
    $approuves = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare("
        SELECT COUNT(*) 
        FROM paiements_salaires p
        INNER JOIN daf_liste_enseignants d ON d.enseignant_id = p.enseignant_id AND d.mois = p.mois_paiement
        WHERE p.mois_paiement = ? AND p.statut = 'valide' AND d.statut = 'actif'
    ");
    $stmt->execute([$mois_filter]);
    $valides = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare("
        SELECT COUNT(*) 
        FROM paiements_salaires p
        INNER JOIN daf_liste_enseignants d ON d.enseignant_id = p.enseignant_id AND d.mois = p.mois_paiement
        WHERE p.mois_paiement = ? AND p.statut = 'annule' AND d.statut = 'actif'
    ");
    $stmt->execute([$mois_filter]);
    $annules = (int)$stmt->fetchColumn();

    $stats = [
        'total_definis' => $total_definis,
        'non_payes'     => $non_payes,
        'en_attente'    => $en_attente,
        'approuves'     => $approuves,
        'valides'       => $valides,
        'annules'       => $annules,
    ];
} catch (PDOException $e) {
    $stats = [
        'total_definis' => 0,
        'non_payes'     => 0,
        'en_attente'    => 0,
        'approuves'     => 0,
        'valides'       => 0,
        'annules'       => 0,
    ];
}

// ============================================================
// FONCTIONS
// ============================================================

/**
 * @param float $montant
 * @return string
 */
function formatMontant(float $montant): string {
    return number_format($montant, 0, ',', ' ') . ' FCFA';
}

/**
 * @param string|null $statut
 * @return string
 */
function getStatutBadge(?string $statut): string {
    if ($statut === null) {
        return '<span class="badge badge-secondary"><i class="fas fa-minus-circle"></i> Non payé</span>';
    }
    $badges = [
        'en_attente' => '<span class="badge badge-warning"><i class="fas fa-clock"></i> En attente</span>',
        'approuve'   => '<span class="badge badge-info"><i class="fas fa-check-circle"></i> Approuvé</span>',
        'valide'     => '<span class="badge badge-success"><i class="fas fa-check-double"></i> Validé</span>',
        'annule'     => '<span class="badge badge-danger"><i class="fas fa-times-circle"></i> Annulé</span>'
    ];
    return $badges[$statut] ?? '<span class="badge badge-secondary">' . htmlspecialchars($statut) . '</span>';
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>DAF - Salaires et paiements | CSHA</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        /* ===== STYLES ===== */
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
            --info: #3B82F6;
            --daf-color: #8B5CF6;
            --text: #1E293B;
            --text-light: #64748B;
            --shadow: 0 4px 20px rgba(10,26,47,0.08);
        }
        * { margin:0; padding:0; box-sizing:border-box; }
        body { display:flex; background:#F1F5F9; font-family:'Inter','Segoe UI',sans-serif; min-height:100vh; }

        .sidebar { width:250px; background:var(--primary); color:var(--white); padding:20px 0; position:fixed; height:100vh; display:flex; flex-direction:column; justify-content:space-between; box-shadow:4px 0 20px rgba(10,26,47,0.5); z-index:100; }
        .sidebar .brand { font-size:20px; font-weight:bold; padding:0 20px 20px 20px; border-bottom:1px solid var(--gold); display:flex; align-items:center; gap:10px; }
        .sidebar .brand img { height:40px; width:40px; border-radius:50%; object-fit:cover; border:2px solid var(--gold); }
        .sidebar ul { list-style:none; margin-top:20px; }
        .sidebar ul li a { display:flex; align-items:center; gap:12px; padding:12px 20px; color:#94A3B8; text-decoration:none; transition:all 0.3s; font-size:14px; border-left:3px solid transparent; }
        .sidebar ul li a:hover, .sidebar ul li a.active { background:rgba(96,165,250,0.1); color:var(--blue-light); border-left-color:var(--gold); }
        .sidebar ul li a i { width:20px; }
        .logout-btn { margin:20px; padding:10px; background:rgba(239,68,68,0.2); color:var(--white); text-align:center; text-decoration:none; border-radius:8px; display:flex; align-items:center; justify-content:center; gap:8px; transition:all 0.3s; border:1px solid var(--danger); }
        .logout-btn:hover { background:var(--danger); }

        .main { margin-left:250px; flex:1; padding:25px; }

        .topbar { display:flex; justify-content:space-between; align-items:center; margin-bottom:25px; background:var(--white); padding:15px 25px; border-radius:12px; box-shadow:var(--shadow); border:1px solid var(--surface); border-bottom:3px solid var(--gold); flex-wrap:wrap; gap:10px; }
        .topbar h1 { font-size:22px; color:var(--primary); display:flex; align-items:center; gap:10px; flex-wrap:wrap; }
        .topbar h1 i { color:var(--gold); }
        .topbar h1 .role-badge { font-size:12px; padding:4px 14px; border-radius:20px; font-weight:500; background:var(--daf-color); color:white; }
        .user-info { display:flex; align-items:center; gap:12px; }
        .user-info .avatar { width:38px; height:38px; border-radius:50%; background:var(--secondary); color:var(--white); display:flex; align-items:center; justify-content:center; font-weight:bold; border:2px solid var(--gold); }
        .user-info .name { font-weight:600; font-size:14px; color:var(--primary); }
        .user-info .role { font-size:12px; color:var(--text-light); }

        .alert { padding:12px 20px; border-radius:8px; margin-bottom:20px; display:flex; align-items:center; gap:10px; }
        .alert-success { background:#D1FAE5; color:#065F46; border-left:4px solid var(--success); }
        .alert-danger { background:#FEE2E2; color:#991B1B; border-left:4px solid var(--danger); }
        .alert-warning { background:#FEF3C7; color:#92400E; border-left:4px solid var(--warning); }
        .alert-info { background:#DBEAFE; color:var(--secondary); border-left:4px solid var(--blue-light); }

        .stats-row { display:grid; grid-template-columns:repeat(auto-fit, minmax(160px,1fr)); gap:15px; margin-bottom:20px; }
        .stat-card { background:var(--white); border-radius:12px; padding:18px; box-shadow:var(--shadow); border:1px solid var(--surface); border-top:3px solid var(--gold); transition:transform 0.3s; cursor:pointer; }
        .stat-card:hover { transform:translateY(-3px); box-shadow:0 8px 25px rgba(30,58,138,0.1); }
        .stat-card .icon { width:44px; height:44px; border-radius:10px; display:flex; align-items:center; justify-content:center; font-size:18px; color:var(--white); margin-bottom:8px; }
        .stat-card .value { font-size:22px; font-weight:bold; color:var(--primary); }
        .stat-card .label { font-size:12px; color:var(--text-light); }

        .filter-bar { display:flex; gap:10px; flex-wrap:wrap; margin-bottom:15px; align-items:center; background:var(--white); padding:12px 15px; border-radius:10px; border:1px solid var(--surface); }
        .filter-bar select, .filter-bar input { padding:7px 12px; border:2px solid var(--surface); border-radius:20px; font-size:13px; background:var(--white); outline:none; }
        .filter-bar select:focus, .filter-bar input:focus { border-color:var(--blue-light); }

        .btn { padding:9px 16px; border:none; border-radius:8px; cursor:pointer; font-weight:600; text-decoration:none; display:inline-flex; align-items:center; gap:8px; font-size:13px; transition:all 0.3s; }
        .btn:hover { transform:translateY(-2px); opacity:0.9; }
        .btn-primary { background:var(--secondary); color:var(--white); }
        .btn-success { background:var(--success); color:var(--white); }
        .btn-danger { background:var(--danger); color:var(--white); }
        .btn-warning { background:var(--warning); color:#333; }
        .btn-info { background:var(--info); color:var(--white); }
        .btn-outline { background:transparent; border:2px solid var(--surface); color:var(--text); }
        .btn-sm { padding:5px 12px; font-size:12px; }
        .btn-xs { padding:3px 8px; font-size:11px; }

        .table-container { background:var(--white); border-radius:12px; box-shadow:var(--shadow); overflow:hidden; border:1px solid var(--surface); margin-bottom:20px; }
        .table-wrapper { overflow-x:auto; }
        table { width:100%; border-collapse:collapse; }
        th { background:var(--primary); color:var(--white); padding:12px 15px; font-size:11px; text-transform:uppercase; letter-spacing:0.5px; border-bottom:2px solid var(--gold); white-space:nowrap; }
        td { padding:12px 15px; border-bottom:1px solid var(--surface); vertical-align:middle; font-size:13px; }
        tr:hover { background:#F8FAFC; }
        tr.paye { background:#F0FDF4; }

        .badge { padding:4px 12px; border-radius:20px; font-size:11px; font-weight:600; display:inline-block; }
        .badge-success { background:#D1FAE5; color:#065F46; }
        .badge-danger { background:#FEE2E2; color:#991B1B; }
        .badge-warning { background:#FEF3C7; color:#92400E; }
        .badge-info { background:#DBEAFE; color:var(--secondary); }
        .badge-secondary { background:#E2E8F0; color:var(--text); }

        .empty-state { text-align:center; padding:40px; color:var(--text-light); }
        .empty-state i { font-size:48px; color:var(--blue-light); margin-bottom:10px; }

        @media (max-width:768px) {
            .sidebar { transform:translateX(-100%); position:fixed; z-index:200; }
            .sidebar.open { transform:translateX(0); }
            .main { margin-left:0; padding:15px; }
            .stats-row { grid-template-columns:1fr 1fr; }
            .topbar { flex-direction:column; align-items:flex-start; }
        }
        @media (max-width:480px) {
            .stats-row { grid-template-columns:1fr; }
        }
    </style>
</head>
<body>

    <!-- SIDEBAR -->
    <nav class="sidebar" id="sidebar">
        <div>
            <div class="brand">
                <img src="de.jpg" alt="Logo CSHA">
                <span>CSHA</span>
            </div>
            <ul>
                <li><a href="admin_daf.php"><i class="fas fa-th-large"></i> Tableau de bord</a></li>
                <li><a href="list_enseignants.php"><i class="fas fa-users"></i> Enseignants</a></li>
                <li><a href="daf_paiements_salaires.php" class="active"><i class="fas fa-hand-holding-usd"></i> Salaires & Paiements</a></li>
            </ul>
        </div>
        <a href="logout.php" class="logout-btn"><i class="fas fa-sign-out-alt"></i> Déconnexion</a>
    </nav>

    <!-- MAIN CONTENT -->
    <div class="main">

        <!-- TOPBAR -->
        <header class="topbar">
            <h1>
                <i class="fas fa-hand-holding-usd"></i> 
                Salaires et paiements
                <span class="role-badge"><i class="fas fa-user-tie"></i> DAF</span>
            </h1>
            <div class="user-info">
                <div class="avatar"><?= strtoupper(substr($user_name, 0, 1)) ?></div>
                <div>
                    <div class="name"><?= htmlspecialchars($user_name) ?></div>
                    <div class="role">DAF</div>
                </div>
            </div>
        </header>

        <!-- MESSAGES -->
        <?php if (!empty($message)): ?>
        <div class="alert alert-<?= $message_type === 'success' ? 'success' : ($message_type === 'danger' ? 'danger' : 'info') ?>">
            <i class="fas <?= $message_type === 'success' ? 'fa-check-circle' : ($message_type === 'danger' ? 'fa-exclamation-circle' : 'fa-info-circle') ?>"></i>
            <?= htmlspecialchars($message) ?>
            <button onclick="this.parentElement.remove()" style="margin-left:auto;background:none;border:none;font-size:18px;cursor:pointer;color:inherit;">&times;</button>
        </div>
        <?php endif; ?>

        <!-- STATISTIQUES -->
        <div class="stats-row">
            <div class="stat-card">
                <div class="icon" style="background:var(--primary);"><i class="fas fa-users"></i></div>
                <div class="value"><?= $stats['total_definis'] ?></div>
                <div class="label">Salaires définis</div>
            </div>
            <div class="stat-card">
                <div class="icon" style="background:var(--secondary);"><i class="fas fa-user-clock"></i></div>
                <div class="value"><?= $stats['non_payes'] ?></div>
                <div class="label">Non payés</div>
            </div>
            <div class="stat-card">
                <div class="icon" style="background:var(--warning);"><i class="fas fa-clock"></i></div>
                <div class="value"><?= $stats['en_attente'] ?></div>
                <div class="label">En attente d'approbation</div>
            </div>
            <div class="stat-card">
                <div class="icon" style="background:var(--info);"><i class="fas fa-check-circle"></i></div>
                <div class="value"><?= $stats['approuves'] ?></div>
                <div class="label">Approuvés</div>
            </div>
            <div class="stat-card">
                <div class="icon" style="background:var(--success);"><i class="fas fa-check-double"></i></div>
                <div class="value"><?= $stats['valides'] ?></div>
                <div class="label">Validés (payés)</div>
            </div>
            <div class="stat-card">
                <div class="icon" style="background:var(--danger);"><i class="fas fa-times-circle"></i></div>
                <div class="value"><?= $stats['annules'] ?></div>
                <div class="label">Annulés</div>
            </div>
        </div>

        <!-- FILTRES -->
        <div class="filter-bar">
            <select onchange="window.location='?mois='+this.value+'&statut=<?= urlencode($statut_filter) ?>'">
                <option value="<?= date('Y-m') ?>" <?= $mois_filter === date('Y-m') ? 'selected' : '' ?>>Mois en cours</option>
                <option value="<?= date('Y-m', strtotime('-1 month')) ?>" <?= $mois_filter === date('Y-m', strtotime('-1 month')) ? 'selected' : '' ?>>Mois dernier</option>
                <?php for ($i = 2; $i <= 12; $i++): ?>
                    <option value="<?= date('Y-m', strtotime("-{$i} month")) ?>" <?= $mois_filter === date('Y-m', strtotime("-{$i} month")) ? 'selected' : '' ?>>
                        <?= date('m/Y', strtotime("-{$i} month")) ?>
                    </option>
                <?php endfor; ?>
            </select>

            <select onchange="window.location='?mois=<?= urlencode($mois_filter) ?>&statut='+this.value">
                <option value="tous" <?= $statut_filter === 'tous' ? 'selected' : '' ?>>Tous statuts</option>
                <option value="en_attente" <?= $statut_filter === 'en_attente' ? 'selected' : '' ?>>En attente</option>
                <option value="approuve" <?= $statut_filter === 'approuve' ? 'selected' : '' ?>>Approuvé</option>
                <option value="valide" <?= $statut_filter === 'valide' ? 'selected' : '' ?>>Validé</option>
                <option value="annule" <?= $statut_filter === 'annule' ? 'selected' : '' ?>>Annulé</option>
                <option value="null" <?= $statut_filter === 'null' ? 'selected' : '' ?>>Non payé (aucun paiement)</option>
            </select>
        </div>

        <!-- TABLEAU -->
        <div class="table-container">
            <div style="padding:12px 15px;background:#F8FAFC;border-bottom:1px solid var(--surface);display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;">
                <h3 style="font-size:15px;color:var(--primary);display:flex;align-items:center;gap:8px;">
                    <i class="fas fa-list" style="color:var(--gold);"></i> 
                    Enseignants avec salaire défini
                    <span class="badge badge-secondary"><?= count($salaires) ?></span>
                </h3>
                <div>
                    <span class="text-muted">Mois: <?= date('m/Y', strtotime($mois_filter . '-01')) ?></span>
                </div>
            </div>

            <?php if (!empty($salaires)): ?>
            <div class="table-wrapper">
                <table>
                    <thead>
                        <tr>
                            <th>Matricule</th>
                            <th>Enseignant</th>
                            <th>Spécialité</th>
                            <th>Salaire défini</th>
                            <th>Statut paiement</th>
                            <th>Référence</th>
                            <th>Date paiement</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($salaires as $s): 
                            $est_paye = ($s['paiement_statut'] === 'valide');
                            $row_class = $est_paye ? 'paye' : '';
                        ?>
                        <tr class="<?= $row_class ?>">
                            <td><strong><?= htmlspecialchars((string)$s['matricule']) ?></strong></td>
                            <td><?= htmlspecialchars($s['prenom'] . ' ' . $s['nom']) ?></td>
                            <td><?= htmlspecialchars($s['specialite'] ?? '-') ?></td>
                            <td style="font-weight:600;color:var(--secondary);"><?= formatMontant((float)$s['salaire_defini']) ?></td>
                            <td><?= getStatutBadge($s['paiement_statut']) ?></td>
                            <td><?= htmlspecialchars($s['reference'] ?? '-') ?></td>
                            <td><?= $s['date_paiement'] ? date('d/m/Y H:i', strtotime($s['date_paiement'])) : '-' ?></td>
                            <td>
                                <?php if ($s['paiement_statut'] === 'en_attente'): ?>
                                    <a href="?action=approuver&id=<?= (int)$s['id_paiement_salaire'] ?>&mois=<?= urlencode($mois_filter) ?>&statut=<?= urlencode($statut_filter) ?>" 
                                       class="btn btn-success btn-xs" 
                                       onclick="return confirm('Approuver ce paiement ?')">
                                        <i class="fas fa-check"></i> Approuver
                                    </a>
                                    <a href="?action=annuler&id=<?= (int)$s['id_paiement_salaire'] ?>&mois=<?= urlencode($mois_filter) ?>&statut=<?= urlencode($statut_filter) ?>" 
                                       class="btn btn-danger btn-xs" 
                                       onclick="return confirm('Annuler ce paiement ?')">
                                        <i class="fas fa-times"></i> Annuler
                                    </a>
                                <?php elseif ($s['paiement_statut'] === 'approuve'): ?>
                                    <span class="badge badge-info">En attente validation finale</span>
                                <?php elseif ($s['paiement_statut'] === 'valide'): ?>
                                    <span class="badge badge-success"><i class="fas fa-check-double"></i> Payé</span>
                                <?php elseif ($s['paiement_statut'] === null): ?>
                                    <span class="badge badge-secondary">Aucun paiement</span>
                                <?php else: ?>
                                    <span class="badge badge-secondary">-</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
            <div class="empty-state">
                <i class="fas fa-inbox"></i>
                <p>Aucun salaire défini pour ce mois.</p>
                <p class="text-muted" style="font-size:13px;">Utilisez la <a href="list_enseignants.php">liste des enseignants</a> pour ajouter des salaires.</p>
            </div>
            <?php endif; ?>
        </div>

    </div>

    <script>
        // Aucun script particulier nécessaire
    </script>
</body>
</html>