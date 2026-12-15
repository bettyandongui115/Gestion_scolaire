<?php
// ========================================
// GESTION DE L'INVENTAIRE - GESTIONNAIRE
// ========================================
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

$roles_autorises = ['GESTIONNAIRE', 'CAISSE', 'COMPTABLE', 'PROMOTEUR', 'DG', 'DGA'];
if (!in_array($_SESSION['role_nom'] ?? '', $roles_autorises)) {
    header('Location: acces_refuse.php');
    exit;
}

require_once 'database.php';

$user_id   = (int)$_SESSION['user_id'];
$user_name = ($_SESSION['prenom'] ?? '') . ' ' . ($_SESSION['nom'] ?? 'Gestionnaire');
$user_role = $_SESSION['role_nom'] ?? 'GESTIONNAIRE';

// ============================================================
// AUTO-CRÉATION DE LA TABLE INVENTAIRE
// ============================================================
try {
    $pdo->query("SELECT 1 FROM inventaire LIMIT 1");
} catch (PDOException $e) {
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS inventaire (
                id_article INT(11) NOT NULL AUTO_INCREMENT,
                code_article VARCHAR(50) NOT NULL,
                nom_article VARCHAR(150) NOT NULL,
                categorie VARCHAR(80) NOT NULL,
                description TEXT DEFAULT NULL,
                quantite INT(11) NOT NULL DEFAULT 0,
                quantite_min INT(11) NOT NULL DEFAULT 5,
                prix_unitaire DECIMAL(12,2) NOT NULL DEFAULT 0.00,
                fournisseur VARCHAR(150) DEFAULT NULL,
                localisation VARCHAR(150) DEFAULT NULL,
                etat VARCHAR(30) NOT NULL DEFAULT 'BON',
                date_acquisition DATE DEFAULT NULL,
                saisi_par INT(11) DEFAULT NULL,
                date_creation DATETIME DEFAULT CURRENT_TIMESTAMP,
                date_modification DATETIME DEFAULT NULL,
                PRIMARY KEY (id_article),
                UNIQUE KEY uk_code (code_article),
                KEY idx_categorie (categorie),
                KEY idx_etat (etat)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    } catch (PDOException $e2) {}
}

// ============================================================
// TRAITEMENT DES FORMULAIRES
// ============================================================
$message = '';
$erreur  = '';

// AJOUTER
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'ajouter') {
    $code           = trim($_POST['code_article'] ?? '');
    $nom            = trim($_POST['nom_article'] ?? '');
    $categorie      = trim($_POST['categorie'] ?? '');
    $description    = trim($_POST['description'] ?? '');
    $quantite       = (int)($_POST['quantite'] ?? 0);
    $quantite_min   = (int)($_POST['quantite_min'] ?? 5);
    $prix_unitaire  = (float)($_POST['prix_unitaire'] ?? 0);
    $fournisseur    = trim($_POST['fournisseur'] ?? '');
    $localisation   = trim($_POST['localisation'] ?? '');
    $etat           = $_POST['etat'] ?? 'BON';
    $date_acq       = $_POST['date_acquisition'] ?? null;

    if ($code === '' || $nom === '' || $categorie === '') {
        $erreur = 'Code, nom et catégorie sont obligatoires.';
    } else {
        try {
            $stmt = $pdo->prepare("
                INSERT INTO inventaire
                (code_article, nom_article, categorie, description, quantite, quantite_min,
                 prix_unitaire, fournisseur, localisation, etat, date_acquisition, saisi_par)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([$code, $nom, $categorie, $description, $quantite, $quantite_min,
                            $prix_unitaire, $fournisseur, $localisation, $etat,
                            $date_acq ?: null, $user_id]);
            $_SESSION['flash_message'] = "Article ajouté avec succès.";
            $_SESSION['flash_type'] = 'success';
            header('Location: gestionnaire_inventaire.php');
            exit;
        } catch (PDOException $e) {
            if ($e->errorInfo[1] == 1062) {
                $erreur = "Ce code d'article existe déjà.";
            } else {
                $erreur = "Erreur : " . $e->getMessage();
            }
        }
    }
}

// MODIFIER
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'modifier') {
    $id             = (int)($_POST['id_article'] ?? 0);
    $code           = trim($_POST['code_article'] ?? '');
    $nom            = trim($_POST['nom_article'] ?? '');
    $categorie      = trim($_POST['categorie'] ?? '');
    $description    = trim($_POST['description'] ?? '');
    $quantite       = (int)($_POST['quantite'] ?? 0);
    $quantite_min   = (int)($_POST['quantite_min'] ?? 5);
    $prix_unitaire  = (float)($_POST['prix_unitaire'] ?? 0);
    $fournisseur    = trim($_POST['fournisseur'] ?? '');
    $localisation   = trim($_POST['localisation'] ?? '');
    $etat           = $_POST['etat'] ?? 'BON';
    $date_acq       = $_POST['date_acquisition'] ?? null;

    if ($id <= 0 || $code === '' || $nom === '' || $categorie === '') {
        $erreur = 'Champs obligatoires manquants.';
    } else {
        try {
            $stmt = $pdo->prepare("
                UPDATE inventaire SET
                    code_article = ?, nom_article = ?, categorie = ?, description = ?,
                    quantite = ?, quantite_min = ?, prix_unitaire = ?, fournisseur = ?,
                    localisation = ?, etat = ?, date_acquisition = ?, date_modification = NOW()
                WHERE id_article = ?
            ");
            $stmt->execute([$code, $nom, $categorie, $description, $quantite, $quantite_min,
                            $prix_unitaire, $fournisseur, $localisation, $etat,
                            $date_acq ?: null, $id]);
            $_SESSION['flash_message'] = "Article modifié avec succès.";
            $_SESSION['flash_type'] = 'success';
            header('Location: gestionnaire_inventaire.php');
            exit;
        } catch (PDOException $e) {
            $erreur = "Erreur : " . $e->getMessage();
        }
    }
}

// AJUSTER LE STOCK (entrée / sortie)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'ajuster_stock') {
    $id      = (int)($_POST['id_article'] ?? 0);
    $delta   = (int)($_POST['delta'] ?? 0);
    $motif   = trim($_POST['motif'] ?? '');

    if ($id > 0 && $delta != 0) {
        try {
            $stmt = $pdo->prepare("UPDATE inventaire SET quantite = GREATEST(0, quantite + ?), date_modification = NOW() WHERE id_article = ?");
            $stmt->execute([$delta, $id]);
            $sens = $delta > 0 ? "Entrée" : "Sortie";
            $_SESSION['flash_message'] = "$sens de " . abs($delta) . " article(s) enregistrée." . ($motif ? " Motif : $motif" : "");
            $_SESSION['flash_type'] = 'success';
            header('Location: gestionnaire_inventaire.php');
            exit;
        } catch (PDOException $e) {
            $erreur = "Erreur : " . $e->getMessage();
        }
    }
}

// SUPPRIMER
if (isset($_GET['delete']) && (int)$_GET['delete'] > 0) {
    try {
        $stmt = $pdo->prepare("DELETE FROM inventaire WHERE id_article = ?");
        $stmt->execute([(int)$_GET['delete']]);
        $_SESSION['flash_message'] = "Article supprimé.";
        $_SESSION['flash_type'] = 'info';
        header('Location: gestionnaire_inventaire.php');
        exit;
    } catch (PDOException $e) {
        $erreur = "Impossible de supprimer cet article.";
    }
}

// ============================================================
// RÉCUPÉRATION DES DONNÉES
// ============================================================

// Filtres
$filtre_categorie = $_GET['categorie'] ?? '';
$filtre_etat      = $_GET['etat'] ?? '';
$filtre_stock     = $_GET['stock'] ?? '';
$filtre_recherche = trim($_GET['q'] ?? '');

$sql = "SELECT * FROM inventaire WHERE 1=1";
$params = [];

if ($filtre_categorie !== '') {
    $sql .= " AND categorie = ?";
    $params[] = $filtre_categorie;
}
if ($filtre_etat !== '') {
    $sql .= " AND etat = ?";
    $params[] = $filtre_etat;
}
if ($filtre_stock === 'bas') {
    $sql .= " AND quantite <= quantite_min AND quantite > 0";
} elseif ($filtre_stock === 'rupture') {
    $sql .= " AND quantite = 0";
} elseif ($filtre_stock === 'ok') {
    $sql .= " AND quantite > quantite_min";
}
if ($filtre_recherche !== '') {
    $sql .= " AND (code_article LIKE ? OR nom_article LIKE ? OR fournisseur LIKE ? OR localisation LIKE ?)";
    $r = "%$filtre_recherche%";
    $params[] = $r; $params[] = $r; $params[] = $r; $params[] = $r;
}

$sql .= " ORDER BY nom_article ASC";

try {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $articles = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $articles = [];
}

// Catégories disponibles (liste + utilisées)
$categories_dispos = ['MOBILIER', 'INFORMATIQUE', 'FOURNITURES', 'MATERIEL_PEDAGOGIQUE',
                      'ENTRETIEN', 'SPORT', 'CULINAIRE', 'MEDICAL', 'AUTRE'];

try {
    $stmt = $pdo->query("SELECT DISTINCT categorie FROM inventaire WHERE categorie IS NOT NULL ORDER BY categorie");
    $cats_utilisees = $stmt->fetchAll(PDO::FETCH_COLUMN);
    $toutes_cats = array_unique(array_merge($categories_dispos, $cats_utilisees));
    sort($toutes_cats);
} catch (PDOException $e) {
    $toutes_cats = $categories_dispos;
}

// Statistiques
try {
    $total_articles  = (int)$pdo->query("SELECT COUNT(*) FROM inventaire")->fetchColumn();
    $stock_total     = (int)$pdo->query("SELECT COALESCE(SUM(quantite),0) FROM inventaire")->fetchColumn();
    $valeur_totale   = (float)$pdo->query("SELECT COALESCE(SUM(quantite * prix_unitaire),0) FROM inventaire")->fetchColumn();
    $stock_bas       = (int)$pdo->query("SELECT COUNT(*) FROM inventaire WHERE quantite <= quantite_min AND quantite > 0")->fetchColumn();
    $stock_rupture   = (int)$pdo->query("SELECT COUNT(*) FROM inventaire WHERE quantite = 0")->fetchColumn();
    $nb_categories   = (int)$pdo->query("SELECT COUNT(DISTINCT categorie) FROM inventaire")->fetchColumn();
} catch (PDOException $e) {
    $total_articles = 0; $stock_total = 0; $valeur_totale = 0;
    $stock_bas = 0; $stock_rupture = 0; $nb_categories = 0;
}

// Notifications
try {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE id_destinataire = ? AND lu = 0");
    $stmt->execute([$user_id]);
    $totalNotifications = (int)$stmt->fetchColumn();
} catch (PDOException $e) { $totalNotifications = 0; }

// Messages flash
$success = $error = $info = null;
if (isset($_SESSION['flash_message'])) {
    if (($_SESSION['flash_type'] ?? '') === 'success')     $success = $_SESSION['flash_message'];
    elseif (($_SESSION['flash_type'] ?? '') === 'error')   $error   = $_SESSION['flash_message'];
    else                                                    $info    = $_SESSION['flash_message'];
    unset($_SESSION['flash_message'], $_SESSION['flash_type']);
}
if ($erreur) $error = $erreur;

// Catégorie : libellé lisible
function labelCategorie($cat) {
    return ucwords(strtolower(str_replace('_', ' ', $cat)));
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Inventaire - Gestionnaire | Centre Scolaire Henri Asnath</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@400;700;900&family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
:root{
    --primary:#0A1A2F; --secondary:#1E3A8A; --blue-light:#60A5FA;
    --surface:#E2E8F0; --white:#FFFFFF; --gold:#FACC15;
    --success:#22C55E; --danger:#EF4444; --warning:#F59E0B;
    --text:#1E293B; --text-light:#64748B;
    --sidebar-width:250px; --radius:14px;
    --shadow:0 4px 20px rgba(10,26,47,0.08);
}
*{box-sizing:border-box;margin:0;padding:0;font-family:'Inter','Segoe UI',sans-serif}
body{display:flex;background:var(--surface);color:var(--text);min-height:100vh}

/* SIDEBAR */
.sidebar{width:var(--sidebar-width);background:var(--primary);color:#fff;padding:20px 0;position:fixed;height:100vh;display:flex;flex-direction:column;justify-content:space-between;box-shadow:4px 0 20px rgba(10,26,47,0.5);z-index:100;overflow-y:auto}
.sidebar-header{padding:0 20px 20px;border-bottom:1px solid var(--gold)}
.sidebar-header .logo{display:flex;align-items:center;gap:10px;font-size:20px;font-weight:800;color:#fff;margin-bottom:8px}
.sidebar-header .logo img{width:40px;height:40px;border-radius:50%;object-fit:cover;border:2px solid var(--gold)}
.sidebar-header .school-name{display:block;font-size:11px;color:var(--blue-light);opacity:.85;text-transform:uppercase;letter-spacing:.5px;margin-bottom:16px}
.sidebar-header .user-info{display:flex;align-items:center;gap:12px}
.sidebar-header .user-info .avatar{width:40px;height:40px;border-radius:50%;background:var(--secondary);display:flex;align-items:center;justify-content:center;font-size:20px;color:#fff;border:2px solid var(--gold);flex-shrink:0}
.sidebar-header .user-details{display:flex;flex-direction:column;min-width:0}
.sidebar-header .user-name{font-weight:600;font-size:13px;color:#fff}
.sidebar-header .user-role{font-size:11px;color:var(--blue-light);opacity:.85}
.sidebar-menu{list-style:none;margin-top:16px;padding:0 8px;flex:1}
.menu-item a{display:flex;align-items:center;gap:12px;padding:12px 14px;color:#94A3B8;text-decoration:none;transition:.3s;font-size:14px;border-left:3px solid transparent;border-radius:0 8px 8px 0}
.menu-item a:hover,.menu-item.active a{background:rgba(96,165,250,.1);color:var(--blue-light);border-left-color:var(--gold)}
.menu-item a i{width:20px;font-size:15px}
.menu-item.logout{margin:16px 8px 0;border-top:1px solid rgba(250,204,21,.15);padding-top:16px}
.menu-item.logout a{color:var(--danger)}
.menu-item.logout a:hover{background:rgba(239,68,68,.15);border-left-color:var(--danger);color:#fff}
.sidebar-footer{padding:16px 20px;border-top:1px solid rgba(250,204,21,.15);font-size:12px;color:#94A3B8}
.sidebar-footer .date-time{display:flex;align-items:center;gap:8px;margin-bottom:4px}
.sidebar-footer .date-time i{width:14px;color:var(--gold)}

/* MAIN */
.main-content{margin-left:var(--sidebar-width);flex:1;padding:25px 30px;min-height:100vh}
.main-header{background:var(--white);padding:15px 25px;display:flex;align-items:center;justify-content:space-between;box-shadow:var(--shadow);border-radius:var(--radius);border:1px solid var(--surface);border-bottom:3px solid var(--gold);margin-bottom:25px;flex-wrap:wrap;gap:10px}
.header-left{display:flex;align-items:center;gap:15px}
.header-right{display:flex;align-items:center;gap:16px}
.toggle-sidebar{background:var(--primary);color:#fff;border:none;width:38px;height:38px;border-radius:8px;cursor:pointer;font-size:16px;transition:.3s}
.toggle-sidebar:hover{background:var(--secondary)}
.main-header h1{font-size:22px;color:var(--primary);display:flex;align-items:center;gap:10px}
.main-header h1 i{color:var(--gold)}
.school-header{font-size:12px;color:var(--text-light);margin-top:4px}
.notifications{position:relative;font-size:20px;color:var(--secondary);cursor:pointer;padding:6px;border-radius:8px}
.notification-badge{position:absolute;top:0;right:0;background:var(--danger);color:#fff;font-size:10px;font-weight:700;padding:2px 6px;border-radius:20px;min-width:18px;text-align:center}

/* ALERTES */
.alert{padding:14px 20px;border-radius:var(--radius);display:flex;align-items:center;gap:12px;margin-bottom:15px}
.alert i{font-size:20px}
.alert-success{background:#D1FAE5;color:#065F46;border-left:4px solid var(--success)}
.alert-danger{background:#FEE2E2;color:#991B1B;border-left:4px solid var(--danger)}
.alert-info{background:#DBEAFE;color:var(--secondary);border-left:4px solid var(--blue-light)}
.alert-warning{background:#FEF3C7;color:#92400E;border-left:4px solid var(--warning)}

/* KPI */
.kpi-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:20px;margin-bottom:25px}
.kpi-card{background:var(--white);border-radius:var(--radius);padding:18px 20px;box-shadow:var(--shadow);border:1px solid var(--surface);border-top:3px solid var(--gold);display:flex;align-items:center;gap:16px;transition:.3s}
.kpi-card:hover{transform:translateY(-4px);box-shadow:0 8px 30px rgba(10,26,47,.12)}
.kpi-icon{width:52px;height:52px;border-radius:12px;display:flex;align-items:center;justify-content:center;font-size:22px;color:#fff;background:var(--secondary);border:1px solid var(--blue-light);flex-shrink:0}
.kpi-content{flex:1;min-width:0}
.kpi-number{font-size:22px;font-weight:700;color:var(--primary);line-height:1.2}
.kpi-label{font-size:12px;color:var(--text-light);margin-top:2px}

/* CARTES */
.card{background:var(--white);border-radius:var(--radius);box-shadow:var(--shadow);border:1px solid var(--surface);overflow:hidden;margin-bottom:20px}
.card-header{padding:16px 20px;border-bottom:1px solid var(--surface);display:flex;align-items:center;justify-content:space-between;background:#F8FAFC;flex-wrap:wrap;gap:10px}
.card-header h3{font-size:15px;font-weight:600;color:var(--primary);display:flex;align-items:center;gap:10px}
.card-header h3 i{color:var(--blue-light)}
.card-body{padding:20px}

/* BOUTONS */
.btn{padding:8px 18px;border:none;border-radius:8px;cursor:pointer;font-weight:600;text-decoration:none;display:inline-flex;align-items:center;gap:8px;font-size:13px;transition:.3s}
.btn:hover{transform:translateY(-2px);opacity:.9}
.btn-primary{background:var(--secondary);color:#fff}
.btn-success{background:var(--success);color:#fff}
.btn-danger{background:var(--danger);color:#fff}
.btn-warning{background:var(--warning);color:#fff}
.btn-gold{background:var(--gold);color:var(--primary);font-weight:700}
.btn-sm{padding:5px 12px;font-size:12px}
.btn-icon{width:34px;height:34px;padding:0;justify-content:center;border-radius:6px}

/* FILTRES */
.filters-bar{background:var(--white);padding:16px 20px;border-radius:var(--radius);box-shadow:var(--shadow);border:1px solid var(--surface);margin-bottom:20px}
.filters-form{display:flex;gap:12px;align-items:flex-end;flex-wrap:wrap}
.form-group{display:flex;flex-direction:column;gap:5px;min-width:150px}
.form-group label{font-size:12px;font-weight:600;color:var(--secondary);text-transform:uppercase;letter-spacing:.3px}
.form-group input,.form-group select,.form-group textarea{padding:8px 12px;border:2px solid var(--surface);border-radius:8px;font-size:13px;background:#fff;transition:.3s;outline:none;width:100%}
.form-group input:focus,.form-group select:focus,.form-group textarea:focus{border-color:var(--blue-light);box-shadow:0 0 0 4px rgba(96,165,250,.15)}

/* TABLE */
.table-scroll{overflow-x:auto}
.data-table{width:100%;border-collapse:collapse;font-size:13px}
.data-table thead th{background:var(--primary);color:#fff;padding:12px 14px;font-size:11px;text-transform:uppercase;letter-spacing:.5px;border-bottom:2px solid var(--gold);text-align:left;white-space:nowrap}
.data-table tbody td{padding:12px 14px;border-bottom:1px solid var(--surface);vertical-align:middle}
.data-table tbody tr:hover{background:#F8FAFC}
.data-table tbody tr:last-child td{border-bottom:none}

/* BADGES */
.badge{display:inline-block;padding:4px 10px;border-radius:20px;font-size:11px;font-weight:600}
.badge-success{background:#D1FAE5;color:#065F46}
.badge-danger{background:#FEE2E2;color:#991B1B}
.badge-warning{background:#FEF3C7;color:#92400E}
.badge-info{background:#DBEAFE;color:var(--secondary)}
.badge-secondary{background:#E2E8F0;color:var(--text-light)}
.badge-primary{background:var(--secondary);color:#fff}

/* MODAL */
.modal{display:none;position:fixed;inset:0;background:rgba(10,26,47,.6);z-index:1000;justify-content:center;align-items:center;backdrop-filter:blur(4px);padding:20px}
.modal.active{display:flex}
.modal-content{background:#fff;border-radius:var(--radius);width:100%;max-width:700px;max-height:90vh;overflow-y:auto;padding:25px;box-shadow:0 5px 30px rgba(10,26,47,.3);border-top:5px solid var(--gold)}
.modal-header{display:flex;justify-content:space-between;align-items:center;border-bottom:2px solid var(--surface);padding-bottom:15px;margin-bottom:20px}
.modal-header h2{font-size:18px;color:var(--primary);display:flex;align-items:center;gap:10px}
.modal-header h2 i{color:var(--secondary)}
.modal-close{background:none;border:none;font-size:24px;cursor:pointer;color:var(--text-light);transition:.3s}
.modal-close:hover{color:var(--danger);transform:rotate(90deg)}
.form-grid{display:grid;grid-template-columns:1fr 1fr;gap:15px}
.full-width{grid-column:span 2}
.required{color:var(--danger)}
.btn-submit{grid-column:span 2;padding:12px;background:var(--primary);color:#fff;border:none;border-radius:8px;font-weight:700;font-size:15px;cursor:pointer;margin-top:10px;display:flex;align-items:center;justify-content:center;gap:8px;transition:.3s;border:1px solid var(--gold)}
.btn-submit:hover{background:var(--secondary);transform:translateY(-2px)}

/* EMPTY */
.empty-state{text-align:center;padding:50px 20px;color:var(--text-light)}
.empty-state i{font-size:52px;color:var(--blue-light);margin-bottom:12px;display:block}

/* RESPONSIVE */
@media(max-width:992px){
    .sidebar{transform:translateX(-100%);transition:.3s}
    .sidebar.open{transform:translateX(0)}
    .main-content{margin-left:0;padding:15px}
}
@media(max-width:768px){
    .kpi-grid{grid-template-columns:1fr 1fr}
    .form-grid{grid-template-columns:1fr}
    .full-width{grid-column:span 1}
    .btn-submit{grid-column:span 1}
    .main-header{flex-direction:column;align-items:flex-start}
}
@media(max-width:480px){
    .kpi-grid{grid-template-columns:1fr}
}
</style>
</head>
<body>

<!-- SIDEBAR -->
<nav class="sidebar" id="sidebar">
    <div class="sidebar-header">
        <div class="logo">
            <img src="de.jpg" alt="Logo CSHA">
            <span>CSHA</span>
        </div>
        <span class="school-name">Centre Scolaire Henri Asnath</span>
        <div class="user-info">
            <div class="avatar"><i class="fas fa-user-circle"></i></div>
            <div class="user-details">
                <span class="user-name"><?= htmlspecialchars($user_name) ?></span>
                <span class="user-role"><?= htmlspecialchars($user_role) ?></span>
            </div>
        </div>
    </div>

    <ul class="sidebar-menu">
        <li class="menu-item">
            <a href="gestionnaire_dashboard.php"><i class="fas fa-th-large"></i><span>Tableau de bord</span></a>
        </li>
        <li class="menu-item">
            <a href="gestionnaire_paiements.php"><i class="fas fa-hand-holding-usd"></i><span>Paiements</span></a>
        </li>
        <li class="menu-item">
            <a href="gestionnaire_caisses.php"><i class="fas fa-cash-register"></i><span>Caisses</span></a>
        </li>
        <li class="menu-item">
            <a href="gestionnaire_rapports.php"><i class="fas fa-file-alt"></i><span>Rapports DAF</span></a>
        </li>
        <li class="menu-item">
            <a href="gestionnaire_eleves.php"><i class="fas fa-user-graduate"></i><span>Élèves</span></a>
        </li>
        <li class="menu-item active">
            <a href="gestionnaire_inventaire.php"><i class="fas fa-boxes"></i><span>Inventaire</span></a>
        </li>
        <li class="menu-item logout">
            <a href="logout.php"><i class="fas fa-sign-out-alt"></i><span>Déconnexion</span></a>
        </li>
    </ul>

    <div class="sidebar-footer">
        <div class="date-time"><i class="far fa-calendar-alt"></i><span><?= date('d/m/Y') ?></span></div>
        <div class="date-time"><i class="far fa-clock"></i><span id="currentTime"><?= date('H:i:s') ?></span></div>
    </div>
</nav>

<!-- MAIN -->
<main class="main-content" id="mainContent">
    <header class="main-header">
        <div class="header-left">
            <button class="toggle-sidebar" id="toggleSidebar"><i class="fas fa-bars"></i></button>
            <div>
                <h1><i class="fas fa-boxes"></i> Gestion de l'inventaire</h1>
                <div class="school-header"><i class="fas fa-school"></i> Centre Scolaire Henri Asnath</div>
            </div>
        </div>
        <div class="header-right">
            <div class="notifications" title="Notifications">
                <i class="fas fa-bell"></i>
                <?php if ($totalNotifications > 0): ?>
                    <span class="notification-badge"><?= $totalNotifications ?></span>
                <?php endif; ?>
            </div>
        </div>
    </header>

    <!-- FLASH -->
    <?php if ($success): ?><div class="alert alert-success"><i class="fas fa-check-circle"></i> <?= htmlspecialchars($success) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($error) ?></div><?php endif; ?>
    <?php if ($info): ?><div class="alert alert-info"><i class="fas fa-info-circle"></i> <?= htmlspecialchars($info) ?></div><?php endif; ?>

    <!-- ALERTES STOCK -->
    <?php if ($stock_rupture > 0): ?>
    <div class="alert alert-danger">
        <i class="fas fa-exclamation-triangle"></i>
        <strong><?= $stock_rupture ?> article(s) en rupture de stock</strong> — <a href="?stock=rupture" style="color:inherit;text-decoration:underline;">Voir la liste</a>
    </div>
    <?php endif; ?>
    <?php if ($stock_bas > 0): ?>
    <div class="alert alert-warning">
        <i class="fas fa-exclamation-circle"></i>
        <strong><?= $stock_bas ?> article(s) en stock bas</strong> — <a href="?stock=bas" style="color:inherit;text-decoration:underline;">Voir la liste</a>
    </div>
    <?php endif; ?>

    <!-- KPI -->
    <div class="kpi-grid">
        <div class="kpi-card">
            <div class="kpi-icon" style="background:linear-gradient(135deg,#667eea,#764ba2);"><i class="fas fa-cubes"></i></div>
            <div class="kpi-content">
                <div class="kpi-number"><?= number_format($total_articles, 0, ',', ' ') ?></div>
                <div class="kpi-label">Articles différents</div>
            </div>
        </div>
        <div class="kpi-card">
            <div class="kpi-icon" style="background:linear-gradient(135deg,#4facfe,#00f2fe);"><i class="fas fa-layer-group"></i></div>
            <div class="kpi-content">
                <div class="kpi-number"><?= number_format($stock_total, 0, ',', ' ') ?></div>
                <div class="kpi-label">Quantité totale en stock</div>
            </div>
        </div>
        <div class="kpi-card">
            <div class="kpi-icon" style="background:linear-gradient(135deg,#22c55e,#16a34a);"><i class="fas fa-coins"></i></div>
            <div class="kpi-content">
                <div class="kpi-number"><?= number_format($valeur_totale, 0, ',', ' ') ?> F</div>
                <div class="kpi-label">Valeur du stock</div>
            </div>
        </div>
        <div class="kpi-card">
            <div class="kpi-icon" style="background:linear-gradient(135deg,#f59e0b,#d97706);"><i class="fas fa-tags"></i></div>
            <div class="kpi-content">
                <div class="kpi-number"><?= $nb_categories ?></div>
                <div class="kpi-label">Catégories</div>
            </div>
        </div>
    </div>

    <!-- FILTRES -->
    <div class="filters-bar">
        <form method="GET" class="filters-form">
            <div class="form-group">
                <label><i class="fas fa-search"></i> Recherche</label>
                <input type="text" name="q" value="<?= htmlspecialchars($filtre_recherche) ?>" placeholder="Code, nom, fournisseur...">
            </div>
            <div class="form-group">
                <label><i class="fas fa-tag"></i> Catégorie</label>
                <select name="categorie">
                    <option value="">Toutes</option>
                    <?php foreach ($toutes_cats as $cat): ?>
                        <option value="<?= htmlspecialchars($cat) ?>" <?= $filtre_categorie === $cat ? 'selected' : '' ?>>
                            <?= htmlspecialchars(labelCategorie($cat)) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label><i class="fas fa-check-circle"></i> État</label>
                <select name="etat">
                    <option value="">Tous</option>
                    <option value="BON" <?= $filtre_etat === 'BON' ? 'selected' : '' ?>>Bon</option>
                    <option value="MOYEN" <?= $filtre_etat === 'MOYEN' ? 'selected' : '' ?>>Moyen</option>
                    <option value="MAUVAIS" <?= $filtre_etat === 'MAUVAIS' ? 'selected' : '' ?>>Mauvais</option>
                    <option value="HORS_SERVICE" <?= $filtre_etat === 'HORS_SERVICE' ? 'selected' : '' ?>>Hors service</option>
                </select>
            </div>
            <div class="form-group">
                <label><i class="fas fa-box"></i> Stock</label>
                <select name="stock">
                    <option value="">Tous</option>
                    <option value="ok" <?= $filtre_stock === 'ok' ? 'selected' : '' ?>>Suffisant</option>
                    <option value="bas" <?= $filtre_stock === 'bas' ? 'selected' : '' ?>>Bas</option>
                    <option value="rupture" <?= $filtre_stock === 'rupture' ? 'selected' : '' ?>>Rupture</option>
                </select>
            </div>
            <div style="display:flex;gap:8px;align-items:flex-end;">
                <button type="submit" class="btn btn-primary"><i class="fas fa-filter"></i> Filtrer</button>
                <a href="gestionnaire_inventaire.php" class="btn btn-secondary" style="background:var(--text-light);color:#fff;"><i class="fas fa-times"></i> Réinitialiser</a>
            </div>
        </form>
    </div>

    <!-- LISTE -->
    <div class="card">
        <div class="card-header">
            <h3><i class="fas fa-list"></i> Liste des articles <span style="font-weight:400;color:var(--text-light);margin-left:6px;">(<?= count($articles) ?>)</span></h3>
            <div style="display:flex;gap:8px;flex-wrap:wrap;">
                <button class="btn btn-gold" onclick="ouvrirModalAjout()"><i class="fas fa-plus"></i> Nouvel article</button>
                <a href="export_inventaire.php" class="btn btn-primary" target="_blank"><i class="fas fa-file-csv"></i> Exporter CSV</a>
            </div>
        </div>
        <div class="card-body" style="padding:0;">
            <?php if (empty($articles)): ?>
                <div class="empty-state">
                    <i class="fas fa-box-open"></i>
                    <h3>Aucun article trouvé</h3>
                    <p style="margin-top:6px;">Ajoutez votre premier article ou modifiez vos filtres.</p>
                    <button class="btn btn-gold" onclick="ouvrirModalAjout()" style="margin-top:15px;">
                        <i class="fas fa-plus"></i> Ajouter un article
                    </button>
                </div>
            <?php else: ?>
                <div class="table-scroll">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Code</th>
                                <th>Nom</th>
                                <th>Catégorie</th>
                                <th>Quantité</th>
                                <th>Prix unit.</th>
                                <th>Valeur</th>
                                <th>État</th>
                                <th>Localisation</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($articles as $a):
                                $q = (int)$a['quantite'];
                                $qmin = (int)$a['quantite_min'];
                                if ($q == 0) {
                                    $stockClass = 'badge-danger';  $stockLabel = 'Rupture';
                                } elseif ($q <= $qmin) {
                                    $stockClass = 'badge-warning'; $stockLabel = 'Bas';
                                } else {
                                    $stockClass = 'badge-success'; $stockLabel = 'OK';
                                }
                                $etatMap = [
                                    'BON'           => 'badge-success',
                                    'MOYEN'         => 'badge-warning',
                                    'MAUVAIS'       => 'badge-danger',
                                    'HORS_SERVICE'  => 'badge-secondary',
                                ];
                                $etatClass = $etatMap[$a['etat']] ?? 'badge-secondary';
                                $valeur = (float)$a['quantite'] * (float)$a['prix_unitaire'];
                            ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($a['code_article']) ?></strong></td>
                                <td><?= htmlspecialchars($a['nom_article']) ?></td>
                                <td><span class="badge badge-info"><?= htmlspecialchars(labelCategorie($a['categorie'])) ?></span></td>
                                <td>
                                    <strong><?= $q ?></strong>
                                    <span class="badge <?= $stockClass ?>" style="margin-left:4px;"><?= $stockLabel ?></span>
                                    <?php if ($qmin > 0): ?>
                                        <br><small style="color:var(--text-light);">min: <?= $qmin ?></small>
                                    <?php endif; ?>
                                </td>
                                <td><?= number_format((float)$a['prix_unitaire'], 0, ',', ' ') ?> F</td>
                                <td><strong><?= number_format($valeur, 0, ',', ' ') ?> F</strong></td>
                                <td><span class="badge <?= $etatClass ?>"><?= htmlspecialchars(str_replace('_', ' ', $a['etat'])) ?></span></td>
                                <td><?= htmlspecialchars($a['localisation'] ?? '-') ?></td>
                                <td>
                                    <div style="display:flex;gap:5px;flex-wrap:wrap;">
                                        <button class="btn btn-primary btn-sm btn-icon" title="Modifier"
                                                onclick='ouvrirModalModif(<?= json_encode($a, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                                            <i class="fas fa-edit"></i>
                                        </button>
                                        <button class="btn btn-success btn-sm btn-icon" title="Ajuster le stock"
                                                onclick='ouvrirModalStock(<?= (int)$a["id_article"] ?>, <?= json_encode($a["nom_article"], JSON_HEX_APOS | JSON_HEX_QUOT) ?>, <?= $q ?>)'>
                                            <i class="fas fa-exchange-alt"></i>
                                        </button>
                                        <a href="?delete=<?= (int)$a['id_article'] ?>" class="btn btn-danger btn-sm btn-icon" title="Supprimer"
                                           onclick="return confirm('Supprimer définitivement cet article ?');">
                                            <i class="fas fa-trash"></i>
                                        </a>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</main>

<!-- MODAL AJOUTER / MODIFIER -->
<div class="modal" id="modalArticle">
    <div class="modal-content">
        <div class="modal-header">
            <h2><i class="fas fa-boxes"></i> <span id="modalTitle">Nouvel article</span></h2>
            <button class="modal-close" onclick="fermerModal('modalArticle')">&times;</button>
        </div>
        <form method="POST" id="formArticle">
            <input type="hidden" name="action" id="formAction" value="ajouter">
            <input type="hidden" name="id_article" id="formId" value="0">

            <div class="form-grid">
                <div class="form-group">
                    <label>Code <span class="required">*</span></label>
                    <input type="text" name="code_article" id="f_code" required placeholder="Ex: INF-001">
                </div>
                <div class="form-group">
                    <label>Catégorie <span class="required">*</span></label>
                    <select name="categorie" id="f_categorie" required>
                        <?php foreach ($toutes_cats as $cat): ?>
                            <option value="<?= htmlspecialchars($cat) ?>"><?= htmlspecialchars(labelCategorie($cat)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group full-width">
                    <label>Nom de l'article <span class="required">*</span></label>
                    <input type="text" name="nom_article" id="f_nom" required placeholder="Ex: Ordinateur portable HP">
                </div>
                <div class="form-group full-width">
                    <label>Description</label>
                    <textarea name="description" id="f_description" rows="2" placeholder="Détails, référence, spécifications..."></textarea>
                </div>
                <div class="form-group">
                    <label>Quantité <span class="required">*</span></label>
                    <input type="number" name="quantite" id="f_quantite" min="0" value="0" required>
                </div>
                <div class="form-group">
                    <label>Quantité minimum (alerte)</label>
                    <input type="number" name="quantite_min" id="f_quantite_min" min="0" value="5">
                </div>
                <div class="form-group">
                    <label>Prix unitaire (FCFA)</label>
                    <input type="number" name="prix_unitaire" id="f_prix" min="0" step="0.01" value="0">
                </div>
                <div class="form-group">
                    <label>État</label>
                    <select name="etat" id="f_etat">
                        <option value="BON">Bon</option>
                        <option value="MOYEN">Moyen</option>
                        <option value="MAUVAIS">Mauvais</option>
                        <option value="HORS_SERVICE">Hors service</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Fournisseur</label>
                    <input type="text" name="fournisseur" id="f_fournisseur" placeholder="Nom du fournisseur">
                </div>
                <div class="form-group">
                    <label>Localisation</label>
                    <input type="text" name="localisation" id="f_localisation" placeholder="Ex: Salle informatique">
                </div>
                <div class="form-group full-width">
                    <label>Date d'acquisition</label>
                    <input type="date" name="date_acquisition" id="f_date">
                </div>

                <button type="submit" class="btn-submit">
                    <i class="fas fa-save"></i> <span id="formSubmitLabel">Ajouter l'article</span>
                </button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL AJUSTER STOCK -->
<div class="modal" id="modalStock">
    <div class="modal-content" style="max-width:500px;">
        <div class="modal-header">
            <h2><i class="fas fa-exchange-alt"></i> Ajuster le stock</h2>
            <button class="modal-close" onclick="fermerModal('modalStock')">&times;</button>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="ajuster_stock">
            <input type="hidden" name="id_article" id="s_id">

            <div style="background:var(--surface);padding:14px;border-radius:8px;margin-bottom:15px;">
                <div style="font-weight:700;color:var(--primary);" id="s_nom">Article</div>
                <div style="font-size:13px;color:var(--text-light);margin-top:4px;">
                    Stock actuel : <strong id="s_stock">0</strong>
                </div>
            </div>

            <div class="form-group" style="margin-bottom:15px;">
                <label>Sens du mouvement</label>
                <select id="s_sens" onchange="majDelta()">
                    <option value="entree">📥 Entrée (ajout au stock)</option>
                    <option value="sortie">📤 Sortie (retrait du stock)</option>
                </select>
            </div>

            <div class="form-group" style="margin-bottom:15px;">
                <label>Quantité <span class="required">*</span></label>
                <input type="number" id="s_qte" min="1" value="1" required onchange="majDelta()" oninput="majDelta()">
            </div>

            <input type="hidden" name="delta" id="s_delta" value="1">

            <div class="form-group" style="margin-bottom:15px;">
                <label>Motif</label>
                <input type="text" name="motif" placeholder="Ex: Achat, casse, don, retour...">
            </div>

            <div style="background:#DBEAFE;padding:12px;border-radius:8px;border-left:4px solid var(--blue-light);margin-bottom:15px;">
                <strong>Nouveau stock prévisionnel :</strong>
                <span id="s_apercu" style="font-weight:700;color:var(--secondary);">1</span>
            </div>

            <button type="submit" class="btn-submit">
                <i class="fas fa-check"></i> Valider le mouvement
            </button>
        </form>
    </div>
</div>

<script>
// Sidebar toggle
document.getElementById('toggleSidebar').addEventListener('click', () => {
    document.getElementById('sidebar').classList.toggle('open');
});

// Horloge
function updateClock() {
    const el = document.getElementById('currentTime');
    if (el) el.textContent = new Date().toLocaleTimeString('fr-FR');
}
setInterval(updateClock, 1000); updateClock();

// Modals
function fermerModal(id) {
    document.getElementById(id).classList.remove('active');
    document.body.style.overflow = '';
}
document.querySelectorAll('.modal').forEach(m => {
    m.addEventListener('click', e => { if (e.target === m) fermerModal(m.id); });
});
document.addEventListener('keydown', e => {
    if (e.key === 'Escape') {
        document.querySelectorAll('.modal.active').forEach(m => fermerModal(m.id));
    }
});

// Ouvre modal AJOUT
function ouvrirModalAjout() {
    document.getElementById('modalTitle').textContent = 'Nouvel article';
    document.getElementById('formAction').value = 'ajouter';
    document.getElementById('formId').value = '0';
    document.getElementById('formSubmitLabel').textContent = "Ajouter l'article";
    document.getElementById('formArticle').reset();
    document.getElementById('f_quantite').value = 0;
    document.getElementById('f_quantite_min').value = 5;
    document.getElementById('f_prix').value = 0;
    document.getElementById('modalArticle').classList.add('active');
    document.body.style.overflow = 'hidden';
}

// Ouvre modal MODIF
function ouvrirModalModif(a) {
    document.getElementById('modalTitle').textContent = 'Modifier l\'article';
    document.getElementById('formAction').value = 'modifier';
    document.getElementById('formId').value = a.id_article;
    document.getElementById('formSubmitLabel').textContent = 'Enregistrer les modifications';

    document.getElementById('f_code').value            = a.code_article || '';
    document.getElementById('f_nom').value             = a.nom_article || '';
    document.getElementById('f_categorie').value       = a.categorie || '';
    document.getElementById('f_description').value     = a.description || '';
    document.getElementById('f_quantite').value        = a.quantite || 0;
    document.getElementById('f_quantite_min').value    = a.quantite_min || 0;
    document.getElementById('f_prix').value            = a.prix_unitaire || 0;
    document.getElementById('f_etat').value            = a.etat || 'BON';
    document.getElementById('f_fournisseur').value     = a.fournisseur || '';
    document.getElementById('f_localisation').value    = a.localisation || '';
    document.getElementById('f_date').value            = a.date_acquisition || '';

    document.getElementById('modalArticle').classList.add('active');
    document.body.style.overflow = 'hidden';
}

// Modal STOCK
let stockActuel = 0;
function ouvrirModalStock(id, nom, stock) {
    stockActuel = parseInt(stock) || 0;
    document.getElementById('s_id').value  = id;
    document.getElementById('s_nom').textContent = nom;
    document.getElementById('s_stock').textContent = stockActuel;
    document.getElementById('s_qte').value = 1;
    document.getElementById('s_sens').value = 'entree';
    majDelta();
    document.getElementById('modalStock').classList.add('active');
    document.body.style.overflow = 'hidden';
}

function majDelta() {
    const sens = document.getElementById('s_sens').value;
    const qte  = parseInt(document.getElementById('s_qte').value) || 0;
    const delta = sens === 'entree' ? qte : -qte;
    document.getElementById('s_delta').value = delta;
    const apercu = stockActuel + delta;
    document.getElementById('s_apercu').textContent = Math.max(0, apercu);
}
</script>
</body>
</html>