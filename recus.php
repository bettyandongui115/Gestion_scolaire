<?php
// admin_recus.php - Gestion des reçus
session_start();

// Vérifier si l'utilisateur est connecté
if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// ===== DÉTERMINER LE TYPE ET LE RÔLE DE L'UTILISATEUR =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';
$user_id = (int)($_SESSION['user_id'] ?? 0);

// Récupérer le rôle depuis la base de données
$role = null;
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
}

$role_nom = $role['nom_role'] ?? '';
$_SESSION['role_nom'] = $role_nom;

// Récupérer les informations de l'utilisateur connecté
if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ? LIMIT 1");
} else {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ? AND actif = 1 LIMIT 1");
}
$stmt->execute([$user_id]);
$user = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

// Détection clé primaire eleves
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM eleves LIKE 'id_eleve'");
    $primary_key = $stmt->rowCount() > 0 ? 'id_eleve' : 'id';
} catch (PDOException $e) {
    $primary_key = 'id';
}

// Générer un numéro de reçu unique
function generateReceiptNumber() {
    return 'REC-' . date('Y') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
}

function formatMontant($montant) {
    return number_format($montant, 0, ',', ' ') . ' FCFA';
}

// Récupérer un reçu spécifique pour visualisation
$receipt_to_view = null;
if (isset($_GET['view_id'])) {
    try {
        $stmt = $pdo->prepare("
            SELECT r.*, 
                   e.nom as eleve_nom, e.prenom as eleve_prenom, e.matricule, e.classe, e.adresse,
                   u.prenom as encaisseur_prenom, u.nom as encaisseur_nom,
                   tf.libelle as type_frais
            FROM paiements r
            LEFT JOIN eleves e ON e.$primary_key = r.id_eleve
            LEFT JOIN utilisateurs u ON u.id_utilisateur = r.recu_par
            LEFT JOIN types_frais tf ON tf.id_type_frais = r.id_type_frais
            WHERE r.id_paiement = ?
        ");
        $stmt->execute([(int)$_GET['view_id']]);
        $receipt_to_view = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch(PDOException $e) {
        $receipt_to_view = null;
    }
}

// Traitement du formulaire d'ajout
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'add_recu') {
        $eleve_id = (int)($_POST['eleve_id'] ?? 0);
        $id_type_frais = !empty($_POST['id_type_frais']) ? (int)$_POST['id_type_frais'] : null;
        $montant = (float)str_replace(',', '.', $_POST['montant'] ?? '0');
        $mode_paiement = $_POST['mode_paiement'] ?? 'ESPECES';
        $mois = trim($_POST['mois'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $reference = trim($_POST['reference'] ?? '');
        $id_caisse = !empty($_POST['id_caisse']) ? (int)$_POST['id_caisse'] : null;
        $statut = $_POST['statut'] ?? 'valide';

        // Vérification du mode de paiement
        $modes_valides = ['ESPECES', 'MOBILE_MONEY', 'VIREMENT', 'CHEQUE'];
        if (!in_array($mode_paiement, $modes_valides)) {
            $mode_paiement = 'ESPECES';
        }

        $num_recu = generateReceiptNumber();
        $errors = [];

        if ($eleve_id <= 0) {
            $errors[] = "Veuillez sélectionner un élève.";
        }
        if ($montant <= 0) {
            $errors[] = "Le montant doit être supérieur à 0.";
        }

        if (empty($errors)) {
            try {
                $pdo->beginTransaction();

                // Récupérer le nom de l'élève pour le motif
                $stmt = $pdo->prepare("SELECT nom, prenom FROM eleves WHERE $primary_key = ?");
                $stmt->execute([$eleve_id]);
                $eleve = $stmt->fetch();
                $nom_eleve = $eleve ? ($eleve['nom'] . ' ' . $eleve['prenom']) : 'Élève';

                $motif = !empty($description) ? $description : "Paiement de frais scolaires - $nom_eleve";

                $sql = "INSERT INTO paiements 
                        (numero_recu, id_eleve, id_type_frais, montant_paye, montant_total,
                         date_paiement, mode_paiement, reference_paiement, motif, observation, 
                         statut, recu_par, id_caisse)
                        VALUES (?, ?, ?, ?, ?, NOW(), ?, ?, ?, ?, ?, ?, ?)";

                $stmt = $pdo->prepare($sql);
                $stmt->execute([
                    $num_recu,
                    $eleve_id,
                    $id_type_frais,
                    $montant,
                    $montant,
                    $mode_paiement,
                    $reference !== '' ? $reference : null,
                    $motif,
                    $description !== '' ? $description : null,
                    $statut,
                    $_SESSION['user_id'],
                    $id_caisse
                ]);

                // Mise à jour du solde de la caisse si paiement validé
                if ($statut === 'valide' && $id_caisse) {
                    $pdo->prepare("UPDATE caisses SET solde_actuel = solde_actuel + ? WHERE id_caisse = ?")
                        ->execute([$montant, $id_caisse]);
                }

                $pdo->commit();
                $_SESSION['success'] = "Reçu n° $num_recu créé avec succès !";
                header("Location: admin_recus.php");
                exit();

            } catch (Exception $e) {
                $pdo->rollBack();
                $_SESSION['error'] = "Erreur lors de la création : " . $e->getMessage();
            }
        } else {
            $_SESSION['error'] = implode("<br>", $errors);
        }
    }
}

// Récupération des reçus (paiements)
try {
    $stmt = $pdo->query("
        SELECT r.*, 
               e.nom as eleve_nom, e.prenom as eleve_prenom, e.matricule, e.classe,
               u.prenom as encaisseur_prenom, u.nom as encaisseur_nom,
               tf.libelle as type_frais
        FROM paiements r
        LEFT JOIN eleves e ON e.$primary_key = r.id_eleve
        LEFT JOIN utilisateurs u ON u.id_utilisateur = r.recu_par
        LEFT JOIN types_frais tf ON tf.id_type_frais = r.id_type_frais
        ORDER BY r.date_paiement DESC, r.id_paiement DESC
    ");
    $recus = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch(PDOException $e) {
    $recus = [];
}

// Récupération des classes
try {
    $stmt = $pdo->query("SELECT DISTINCT classe FROM eleves WHERE classe IS NOT NULL AND classe != '' ORDER BY classe");
    $classes = $stmt->fetchAll(PDO::FETCH_COLUMN);
} catch(PDOException $e) {
    $classes = [];
}

// Récupérer les élèves
try {
    $stmt = $pdo->query("SELECT $primary_key AS id, nom, prenom, classe FROM eleves ORDER BY nom ASC");
    $eleves = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch(PDOException $e) {
    $eleves = [];
}

// Récupérer les types de frais
try {
    $stmt = $pdo->query("SELECT * FROM types_frais ORDER BY libelle ASC");
    $types_frais = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch(PDOException $e) {
    $types_frais = [];
}

// Récupérer les caisses
try {
    $stmt = $pdo->query("SELECT * FROM caisses WHERE actif = 1 ORDER BY nom");
    $caisses = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch(PDOException $e) {
    $caisses = [];
}

// Statistiques
$totalEncaisse = 0;
$totalRecus = 0;
$totalAnnules = 0;
$totalAttente = 0;
$totalRecusEmis = count($recus);

foreach ($recus as $r) {
    if ($r['statut'] == 'valide') {
        $totalEncaisse += $r['montant_paye'];
        $totalRecus++;
    } elseif ($r['statut'] == 'en_attente') {
        $totalAttente++;
    } elseif ($r['statut'] == 'annule') {
        $totalAnnules++;
    }
}

// Messages non lus
$stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE id_destinataire = ? AND lu = 0");
$stmt->execute([$_SESSION['user_id']]);
$non_lus = (int)$stmt->fetch()['total'];

// Statistiques générales pour la sidebar
$total_actualites = (int)$pdo->query("SELECT COUNT(*) as total FROM actualites")->fetch()['total'];
$total_eleves = (int)$pdo->query("SELECT COUNT(*) as total FROM eleves WHERE statut = 'ACTIF'")->fetch()['total'];
$total_classes = (int)$pdo->query("SELECT COUNT(*) as total FROM classes")->fetch()['total'];
$total_enseignants = (int)$pdo->query("SELECT COUNT(*) as total FROM enseignants WHERE actif = 1")->fetch()['total'];
$total_personnel = (int)$pdo->query("SELECT COUNT(*) as total FROM personnel_administratif WHERE actif = 1")->fetch()['total'];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Reçus - CSHA</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<style>
/* ===== STYLE MODERNE (identique aux autres pages) ===== */
:root {
    --primary: #0F172A;
    --primary-light: #1E293B;
    --secondary: #3B82F6;
    --secondary-hover: #2563EB;
    --gold: #FBBF24;
    --success: #22C55E;
    --danger: #EF4444;
    --warning: #F59E0B;
    --info: #60A5FA;
    --surface: #F8FAFC;
    --white: #FFFFFF;
    --text: #0F172A;
    --text-light: #64748B;
    --border: #E2E8F0;
    --shadow-sm: 0 1px 2px rgba(0,0,0,0.05);
    --shadow: 0 4px 20px rgba(15,23,42,0.08);
    --shadow-lg: 0 10px 40px rgba(15,23,42,0.12);
    --radius: 12px;
    --radius-sm: 8px;
    --transition: all 0.25s ease;
}

* { margin:0; padding:0; box-sizing:border-box; font-family:'Inter',sans-serif; }
body { display:flex; background:#F1F5F9; color:var(--text); min-height:100vh; }

/* ===== SIDEBAR ===== */
.sidebar {
    width:260px;
    background:var(--primary);
    color:var(--white);
    padding:0;
    position:fixed;
    height:100vh;
    display:flex;
    flex-direction:column;
    justify-content:space-between;
    box-shadow:4px 0 20px rgba(0,0,0,0.25);
    z-index:1000;
    overflow-y:auto;
}
.sidebar .sidebar-header {
    padding:28px 24px 20px;
    border-bottom:1px solid rgba(255,255,255,0.06);
    display:flex;
    align-items:center;
    gap:14px;
    font-size:20px;
    font-weight:700;
}
.sidebar .sidebar-header img {
    height:44px; width:44px; border-radius:50%; object-fit:cover; border:2px solid var(--gold); background:var(--white);
}
.sidebar .sidebar-header h3 {
    letter-spacing:-0.5px;
    background:linear-gradient(135deg,var(--gold),#FCD34D);
    -webkit-background-clip:text;
    -webkit-text-fill-color:transparent;
    background-clip:text;
    font-size:20px;
}
.sidebar .sidebar-header p { display:none; }
.sidebar-menu {
    list-style:none;
    padding:16px 12px;
    flex:1;
}
.sidebar-menu li { margin-bottom:2px; }
.sidebar-menu a {
    display:flex;
    align-items:center;
    gap:14px;
    padding:12px 16px;
    color:#94A3B8;
    text-decoration:none;
    border-radius:var(--radius-sm);
    font-size:14px;
    font-weight:500;
    transition:var(--transition);
}
.sidebar-menu a i { width:22px; text-align:center; font-size:16px; }
.sidebar-menu a:hover { background:rgba(255,255,255,0.06); color:var(--white); }
.sidebar-menu a.active { background:rgba(59,130,246,0.15); color:var(--gold); box-shadow:inset 3px 0 0 var(--gold); }
.sidebar-menu a.active i { color:var(--gold); }
.menu-section {
    padding:12px 16px 6px;
    font-size:11px;
    text-transform:uppercase;
    letter-spacing:1px;
    opacity:0.4;
    font-weight:700;
}
.logout-btn {
    margin:16px 20px 24px;
    padding:12px;
    background:rgba(239,68,68,0.12);
    color:var(--white);
    text-align:center;
    text-decoration:none;
    border-radius:var(--radius-sm);
    display:flex;
    align-items:center;
    justify-content:center;
    gap:10px;
    transition:var(--transition);
    border:1px solid rgba(239,68,68,0.2);
    font-weight:500;
    font-size:14px;
}
.logout-btn:hover { background:var(--danger); border-color:var(--danger); color:white; }

/* ===== MAIN ===== */
.main {
    margin-left:260px;
    flex:1;
    padding:28px 32px 40px;
    min-height:100vh;
}

/* ===== TOPBAR ===== */
.topbar {
    display:flex;
    justify-content:space-between;
    align-items:center;
    padding-bottom:24px;
    border-bottom:1px solid var(--border);
    margin-bottom:28px;
    flex-wrap:wrap;
    gap:16px;
    background:transparent;
}
.topbar h1 {
    font-size:26px;
    font-weight:700;
    letter-spacing:-0.5px;
    display:flex;
    align-items:center;
    gap:12px;
    color:var(--primary);
}
.topbar h1 i { color:var(--secondary); background:rgba(59,130,246,0.10); padding:8px 10px; border-radius:var(--radius-sm); }
.topbar-right { display:flex; align-items:center; gap:20px; }
.user-info {
    display:flex;
    align-items:center;
    gap:12px;
    background:transparent;
    padding:0;
}
.user-info .avatar {
    width:44px;
    height:44px;
    border-radius:50%;
    background:linear-gradient(135deg,var(--secondary),#1D4ED8);
    color:white;
    display:flex;
    align-items:center;
    justify-content:center;
    font-weight:700;
    font-size:18px;
    text-transform:uppercase;
    box-shadow:0 2px 8px rgba(59,130,246,0.3);
}
.user-info .name { font-weight:600; font-size:15px; }
.user-info .role { font-size:13px; color:var(--text-light); font-weight:500; }

/* ===== STATS ===== */
.stats-grid {
    display:grid;
    grid-template-columns:repeat(auto-fit,minmax(200px,1fr));
    gap:20px;
    margin-bottom:32px;
}
.stat-card {
    background:var(--white);
    border-radius:var(--radius);
    padding:20px 24px;
    display:flex;
    align-items:center;
    gap:18px;
    box-shadow:var(--shadow);
    border:1px solid var(--border);
    transition:var(--transition);
}
.stat-card:hover { transform:translateY(-3px); box-shadow:var(--shadow-lg); }
.stat-card .icon {
    width:52px;
    height:52px;
    border-radius:50%;
    display:flex;
    align-items:center;
    justify-content:center;
    font-size:22px;
    flex-shrink:0;
}
.stat-card.green .icon { background:#D1FAE5; color:#065F46; }
.stat-card.blue .icon { background:#DBEAFE; color:#1D4ED8; }
.stat-card.orange .icon { background:#FEF3C7; color:#92400E; }
.stat-card.red .icon { background:#FEE2E2; color:#991B1B; }
.stat-card .info .label { font-size:13px; color:var(--text-light); font-weight:500; }
.stat-card .info .value { font-size:24px; font-weight:700; color:var(--primary); line-height:1.2; }
.stat-card .info .sub { font-size:12px; color:var(--text-light); margin-top:4px; }

/* ===== CARTE ===== */
.card {
    background:var(--white);
    border-radius:var(--radius);
    padding:24px;
    box-shadow:var(--shadow);
    border:1px solid var(--border);
    margin-bottom:28px;
}
.card-header {
    display:flex;
    justify-content:space-between;
    align-items:center;
    margin-bottom:18px;
    flex-wrap:wrap;
    gap:12px;
}
.card-header h3 {
    font-size:20px;
    font-weight:600;
    display:flex;
    align-items:center;
    gap:10px;
}
.card-header h3 i { color:var(--secondary); }

/* ===== FILTRES ===== */
.filters {
    display:flex;
    gap:12px;
    margin-bottom:20px;
    flex-wrap:wrap;
    align-items:center;
}
.filters input, .filters select {
    padding:10px 14px;
    border:1px solid var(--border);
    border-radius:var(--radius-sm);
    font-size:14px;
    background:var(--surface);
    transition:var(--transition);
    outline:none;
    color:var(--text);
    font-family:inherit;
}
.filters input:focus, .filters select:focus {
    border-color:var(--secondary);
    box-shadow:0 0 0 3px rgba(59,130,246,0.15);
    background:var(--white);
}
.filters input[type="search"] { flex:1; min-width:200px; }

/* ===== BOUTONS ===== */
.btn {
    padding:10px 20px;
    border:none;
    border-radius:var(--radius-sm);
    font-weight:600;
    font-size:14px;
    cursor:pointer;
    transition:var(--transition);
    display:inline-flex;
    align-items:center;
    gap:8px;
    text-decoration:none;
    color:var(--white);
    background:var(--secondary);
}
.btn:hover { background:var(--secondary-hover); transform:scale(1.02); }
.btn-primary { background:var(--secondary); color:white; }
.btn-primary:hover { background:var(--secondary-hover); }
.btn-ghost { background:transparent; color:var(--text); border:1px solid var(--border); }
.btn-ghost:hover { background:var(--surface); }
.btn-sm { padding:6px 12px; font-size:12px; }
.btn-danger { background:var(--danger); }
.btn-danger:hover { background:#DC2626; }
.btn-success { background:var(--success); }
.btn-success:hover { background:#16A34A; }

/* ===== TABLEAU ===== */
table { width:100%; border-collapse:collapse; font-size:14px; }
thead th { padding:14px 16px; text-align:left; font-weight:600; color:var(--text-light); text-transform:uppercase; font-size:12px; letter-spacing:0.3px; border-bottom:2px solid var(--border); background:var(--surface); }
tbody td { padding:14px 16px; border-bottom:1px solid var(--border); vertical-align:middle; }
tbody tr:hover { background:#FAFBFC; }
.actions-cell { display:flex; gap:4px; justify-content:flex-end; }

/* ===== BADGES ===== */
.badge {
    padding:5px 14px;
    border-radius:30px;
    font-size:12px;
    font-weight:600;
    display:inline-block;
}
.badge-pay { background:#DCFCE7; color:#166534; }
.badge-wait { background:#FEF3C7; color:#92400E; }
.badge-cancel { background:#FEE2E2; color:#991B1B; }

/* ===== MODALS ===== */
.modal {
    display:none;
    position:fixed;
    inset:0;
    background:rgba(15,23,42,0.6);
    backdrop-filter:blur(4px);
    justify-content:center;
    align-items:center;
    z-index:2000;
    padding:20px;
}
.modal.show { display:flex; animation:fadeIn 0.25s ease; }
@keyframes fadeIn { from { opacity:0; transform:scale(0.96); } to { opacity:1; transform:scale(1); } }
.modal-content {
    background:var(--white);
    border-radius:var(--radius);
    max-width:700px;
    width:100%;
    max-height:90vh;
    overflow-y:auto;
    box-shadow:var(--shadow-lg);
}
.modal-lg .modal-content { max-width:800px; }
.modal-header {
    padding:20px 24px;
    border-bottom:1px solid var(--border);
    display:flex;
    justify-content:space-between;
    align-items:center;
}
.modal-header h3 { font-size:22px; font-weight:700; display:flex; align-items:center; gap:12px; color:var(--primary); }
.modal-header h3 i { color:var(--secondary); }
.modal-close {
    background:none;
    border:none;
    font-size:28px;
    cursor:pointer;
    color:var(--text-light);
    transition:var(--transition);
    padding:0 8px;
}
.modal-close:hover { color:var(--danger); transform:rotate(90deg); }
.modal-body { padding:24px; }
.modal-footer {
    padding:16px 24px;
    border-top:1px solid var(--border);
    display:flex;
    gap:10px;
    justify-content:flex-end;
    flex-wrap:wrap;
}

/* ===== FORMULAIRES ===== */
.form-group { margin-bottom:16px; }
.form-group label { display:block; font-size:14px; font-weight:600; color:var(--text); margin-bottom:4px; }
.form-group label i { color:var(--secondary); width:18px; }
.form-group input, .form-group select, .form-group textarea {
    width:100%;
    padding:10px 14px;
    border:1px solid var(--border);
    border-radius:var(--radius-sm);
    font-size:14px;
    transition:var(--transition);
    background:var(--surface);
    font-family:inherit;
}
.form-group input:focus, .form-group select:focus, .form-group textarea:focus {
    border-color:var(--secondary);
    box-shadow:0 0 0 3px rgba(59,130,246,0.12);
    background:var(--white);
    outline:none;
}
.form-row { display:grid; grid-template-columns:1fr 1fr; gap:16px; }

/* ===== ALERTES ===== */
.alert {
    padding:16px 20px;
    border-radius:var(--radius);
    margin-bottom:24px;
    font-weight:500;
    display:flex;
    align-items:center;
    gap:12px;
    border-left:5px solid;
    box-shadow:var(--shadow-sm);
}
.alert-success { background:#F0FDF4; border-left-color:var(--success); color:#166534; }
.alert-error { background:#FEF2F2; border-left-color:var(--danger); color:#991B1B; }

/* ===== EMPTY STATE ===== */
.empty-state { text-align:center; padding:60px 20px; color:var(--text-light); }
.empty-state i { font-size:56px; color:#CBD5E1; margin-bottom:16px; display:block; }
.empty-state h4 { font-weight:500; font-size:18px; }
.empty-state p { font-size:14px; }

/* ===== RECU ===== */
.receipt-wrapper {
    max-width:340px;
    margin:0 auto;
    font-family:'Courier New',Courier,monospace;
    font-size:12px;
    background:#fff;
    padding:20px 18px;
    border:2px solid #000;
    min-height:500px;
}
.receipt-header { text-align:center; border-bottom:2px solid #000; padding-bottom:8px; margin-bottom:12px; }
.receipt-header .school-name { font-size:14px; font-weight:bold; letter-spacing:2px; color:#800000; text-transform:uppercase; }
.receipt-header .school-title { font-size:16px; font-weight:bold; letter-spacing:1px; text-transform:uppercase; margin:2px 0; }
.receipt-header .school-motto { font-size:11px; font-style:italic; }
.receipt-header .school-address { font-size:10px; }
.receipt-info { border:1px solid #000; padding:8px 12px; margin-bottom:10px; }
.receipt-info .row { display:flex; justify-content:space-between; padding:2px 0; }
.receipt-info .row .label { font-weight:bold; }
.receipt-for { border:1px solid #000; padding:8px 12px; margin-bottom:10px; }
.receipt-for .label { font-weight:bold; font-size:11px; }
.receipt-for .name { text-transform:uppercase; font-size:14px; font-weight:bold; margin:3px 0; letter-spacing:1px; }
.receipt-for .sub { font-size:10px; font-style:italic; }
.receipt-branche { border:1px solid #000; padding:8px 12px; margin-bottom:10px; }
.receipt-branche .label { font-weight:bold; font-size:11px; }
.receipt-branche .value { font-size:13px; font-weight:bold; text-transform:uppercase; margin-top:3px; }
.receipt-branche .sub { font-size:10px; font-style:italic; }
.receipt-details { border:1px solid #013102; padding:8px 12px; margin:10px 0; font-size:10px; background:#fafafa; }
.receipt-details div { padding:2px 0; }
.receipt-details .montant { font-size:14px; font-weight:bold; color:#800000; }
.receipt-time { text-align:right; font-size:10px; margin-top:8px; color:#666; }
.receipt-signature { display:flex; justify-content:space-between; margin-top:20px; font-size:10px; }
.receipt-footer { text-align:center; margin-top:15px; font-size:8px; border-top:1px solid #ccc; padding-top:6px; color:#666; }
.receipt-print-btn { text-align:center; margin-top:15px; }

/* ===== RESPONSIVE ===== */
@media (max-width:992px) {
    .sidebar { width:72px; overflow:hidden; }
    .sidebar .sidebar-header h3, .sidebar .sidebar-header p, .sidebar-menu a span, .sidebar .logout-btn span, .menu-section { display:none; }
    .sidebar-menu a { justify-content:center; padding:14px 0; }
    .sidebar-menu a i { font-size:22px; margin:0; }
    .sidebar .sidebar-header { justify-content:center; padding:16px 0; }
    .sidebar .sidebar-header img { height:40px; width:40px; }
    .logout-btn { padding:12px 0; margin:12px 12px 16px; font-size:0; }
    .logout-btn i { font-size:20px; }
    .main { margin-left:72px; padding:20px 16px; }
    .topbar h1 { font-size:20px; }
    .stats-grid { grid-template-columns:1fr 1fr; }
    .filters { flex-direction:column; align-items:stretch; }
    .filters input[type="search"] { min-width:auto; }
    .form-row { grid-template-columns:1fr; }
}
@media (max-width:480px) {
    .stats-grid { grid-template-columns:1fr; }
}

/* ===== IMPRESSION ===== */
@media print {
    .sidebar, .topbar, .stats-grid, .filters, .card-header, .no-print, .modal, .receipt-print-btn { display:none !important; }
    .main { margin:0 !important; padding:0 !important; }
    .receipt-wrapper { border:2px solid #000 !important; padding:15px !important; }
    table { display:none !important; }
}
</style>
</head>
<body>

<!-- SIDEBAR -->
<aside class="sidebar no-print">
    <div class="sidebar-header">
        <img src="de.jpg" alt="CSHA">
        <h3>CSHA</h3>
        <p>Centre Scolaire Henri Asnath</p>
    </div>
    <div class="menu-section">Principal</div>
    <ul class="sidebar-menu">
        <li><a href="admin_daf.php"><i class="fas fa-tachometer-alt"></i><span> Tableau de bord</span></a></li>
        <li><a href="admin_paiements.php"><i class="fas fa-money-bill-wave"></i><span> Paiements</span></a></li>
    </ul>
    <div class="menu-section">Finances</div>
    <ul class="sidebar-menu">
        <li><a href="admin_caisses.php"><i class="fas fa-wallet"></i><span> Caisse</span></a></li>
        <li><a href="admin_recus.php" class="active"><i class="fas fa-receipt"></i><span> Reçus</span></a></li>
    </ul>
    <div class="menu-section">Administration</div>
    <ul class="sidebar-menu">
    <li><a href="admin_parametres.php"><i class="fas fa-cog"></i><span> Paramètres</span></a></li>
    </ul>
    <a href="logout.php" class="logout-btn"><i class="fas fa-sign-out-alt"></i><span> Déconnexion</span></a>
</aside>

<!-- MAIN -->
<main class="main">
    <div class="topbar no-print">
        <h1><i class="fas fa-receipt"></i> Reçus de paiement</h1>
        <div class="topbar-right">
            <div class="user-info">
                <div class="avatar"><?= strtoupper(substr($user['prenom'] ?? 'U', 0, 1)) ?></div>
                <div>
                    <div class="name"><?= htmlspecialchars(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? 'Utilisateur')) ?></div>
                    <div class="role"><?= htmlspecialchars($role_nom ?? 'Gestionnaire') ?></div>
                </div>
            </div>
        </div>
    </div>

    <!-- Messages -->
    <?php if (isset($_SESSION['success'])): ?>
        <div class="alert alert-success no-print"><i class="fas fa-check-circle"></i> <?= $_SESSION['success']; unset($_SESSION['success']); ?></div>
    <?php endif; ?>
    <?php if (isset($_SESSION['error'])): ?>
        <div class="alert alert-error no-print"><i class="fas fa-exclamation-circle"></i> <?= $_SESSION['error']; unset($_SESSION['error']); ?></div>
    <?php endif; ?>

    <!-- STATS -->
    <div class="stats-grid no-print">
        <div class="stat-card green">
            <div class="icon"><i class="fas fa-coins"></i></div>
            <div class="info">
                <div class="label">Total encaissé</div>
                <div class="value"><?= formatMontant($totalEncaisse) ?></div>
                <div class="sub"><?= $totalRecus ?> reçu(s) validé(s)</div>
            </div>
        </div>
        <div class="stat-card blue">
            <div class="icon"><i class="fas fa-file-invoice"></i></div>
            <div class="info">
                <div class="label">Total reçus émis</div>
                <div class="value"><?= $totalRecusEmis ?></div>
                <div class="sub">Tous statuts confondus</div>
            </div>
        </div>
        <div class="stat-card orange">
            <div class="icon"><i class="fas fa-hourglass-half"></i></div>
            <div class="info">
                <div class="label">En attente</div>
                <div class="value"><?= $totalAttente ?></div>
                <div class="sub">Paiements en attente</div>
            </div>
        </div>
        <div class="stat-card red">
            <div class="icon"><i class="fas fa-times-circle"></i></div>
            <div class="info">
                <div class="label">Annulés</div>
                <div class="value"><?= $totalAnnules ?></div>
                <div class="sub">Reçus annulés</div>
            </div>
        </div>
    </div>

    <!-- LISTE -->
    <div class="card no-print">
        <div class="card-header">
            <h3><i class="fas fa-list"></i> Historique des reçus</h3>
            <button class="btn btn-primary" onclick="openModal('addModal')"><i class="fas fa-plus"></i> Nouveau reçu</button>
        </div>

        <div class="filters">
            <input type="search" id="search" placeholder="🔍 Rechercher par numéro, élève...">
            <select id="filterClasse">
                <option value="">Toutes les classes</option>
                <?php foreach ($classes as $c): ?>
                    <option><?= htmlspecialchars($c) ?></option>
                <?php endforeach; ?>
            </select>
            <select id="filterStatut">
                <option value="">Tous statuts</option>
                <option value="valide">Payé</option>
                <option value="en_attente">En attente</option>
                <option value="annule">Annulé</option>
            </select>
            <button class="btn btn-ghost btn-sm" onclick="resetFilters()"><i class="fas fa-redo"></i> Réinitialiser</button>
        </div>

        <div style="overflow-x:auto">
        <table id="recusTable">
            <thead>
                <tr>
                    <th>N° Reçu</th><th>Date</th><th>Élève</th><th>Classe</th><th>Montant</th><th>Statut</th><th style="text-align:right">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($recus)): ?>
                    <tr><td colspan="7"><div class="empty-state"><i class="fas fa-receipt"></i><h4>Aucun reçu</h4><p>Créez votre premier reçu en cliquant sur "Nouveau reçu".</p></div></td></tr>
                <?php else: ?>
                    <?php foreach ($recus as $r): 
                        $badge = $r['statut'] === 'valide' ? '<span class="badge badge-pay">✓ Payé</span>' : 
                                ($r['statut'] === 'en_attente' ? '<span class="badge badge-wait">◷ En attente</span>' : 
                                '<span class="badge badge-cancel">✕ Annulé</span>');
                    ?>
                    <tr data-classe="<?= $r['classe'] ?>" data-statut="<?= $r['statut'] ?>" data-search="<?= strtolower($r['numero_recu'].' '.$r['eleve_nom'].' '.$r['eleve_prenom']) ?>">
                        <td><strong><?= htmlspecialchars($r['numero_recu']) ?></strong></td>
                        <td><?= date('d/m/Y', strtotime($r['date_paiement'] ?? $r['date_creation'] ?? 'now')) ?></td>
                        <td><?= htmlspecialchars($r['eleve_nom'] . ' ' . $r['eleve_prenom']) ?></td>
                        <td><span style="background:var(--surface);padding:3px 8px;border-radius:6px;font-size:12px;"><?= htmlspecialchars($r['classe'] ?? '-') ?></span></td>
                        <td><strong><?= formatMontant($r['montant_paye']) ?></strong></td>
                        <td><?= $badge ?></td>
                        <td>
                            <div class="actions-cell">
                                <button class="btn btn-ghost btn-sm" onclick="viewReceipt(<?= $r['id_paiement'] ?>)"><i class="fas fa-eye"></i></button>
                                <button class="btn btn-ghost btn-sm" onclick="printReceipt(<?= $r['id_paiement'] ?>)"><i class="fas fa-print"></i></button>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
        </div>
    </div>
</main>

<!-- MODAL AJOUT -->
<div class="modal no-print" id="addModal">
    <div class="modal-content">
        <div class="modal-header">
            <h3><i class="fas fa-plus-circle"></i> Nouveau reçu</h3>
            <button class="modal-close" onclick="closeModal('addModal')">×</button>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="add_recu">
            <div class="modal-body">
                <div class="form-group">
                    <label>Élève *</label>
                    <select name="eleve_id" required>
                        <option value="">Sélectionner</option>
                        <?php foreach ($eleves as $e): ?>
                            <option value="<?= $e['id'] ?>"><?= htmlspecialchars($e['nom'].' '.$e['prenom'].' ('.$e['classe'].')') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label>Type de frais</label>
                        <select name="id_type_frais">
                            <option value="">-- Aucun --</option>
                            <?php foreach ($types_frais as $tf): ?>
                                <option value="<?= $tf['id_type_frais'] ?>"><?= htmlspecialchars($tf['libelle']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Montant (FCFA) *</label>
                        <input type="number" step="100" name="montant" placeholder="0" min="0" required>
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label>Mode de paiement</label>
                        <select name="mode_paiement">
                            <option value="ESPECES">Espèces</option>
                            <option value="MOBILE_MONEY">Mobile Money</option>
                            <option value="VIREMENT">Virement</option>
                            <option value="CHEQUE">Chèque</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Période</label>
                        <input type="text" name="mois" placeholder="Ex: Septembre 2025">
                    </div>
                </div>
                <div class="form-group">
                    <label>Description</label>
                    <input type="text" name="description" placeholder="Description du paiement">
                </div>
                <div class="form-group">
                    <label>Référence</label>
                    <input type="text" name="reference" placeholder="N° de chèque, transaction mobile...">
                </div>
                <?php if (!empty($caisses)): ?>
                <div class="form-group">
                    <label>Caisse</label>
                    <select name="id_caisse">
                        <option value="">-- Aucune --</option>
                        <?php foreach ($caisses as $c): ?>
                            <option value="<?= $c['id_caisse'] ?>"><?= htmlspecialchars($c['nom']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
                <div class="form-group">
                    <label>Statut</label>
                    <select name="statut">
                        <option value="valide">Validé</option>
                        <option value="en_attente">En attente</option>
                        <option value="annule">Annulé</option>
                    </select>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-ghost" onclick="closeModal('addModal')">Annuler</button>
                <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> Enregistrer</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL VISUALISATION RECU -->
<div class="modal modal-lg" id="viewModal">
    <div class="modal-content">
        <div class="modal-header">
            <h3><i class="fas fa-receipt"></i> Reçu de paiement</h3>
            <button class="modal-close" onclick="closeModal('viewModal')">×</button>
        </div>
        <div class="modal-body" id="receiptContent">
            <?php if ($receipt_to_view): ?>
            <!-- RECU FORMAT HENRI ASNAATH -->
            <div class="receipt-wrapper" id="receiptToPrint">
                <div class="receipt-header">
                    <div class="school-name">HENRI ASNAATH</div>
                    <div class="school-title">CENTRE SCOLAIRE</div>
                    <div class="school-motto">Travail - Rigueur - Réussite</div>
                    <div class="school-address">Brazzaville - Rép. du Congo</div>
                    <div class="school-address">Tél : 068 84 14 30</div>
                </div>

                <div class="receipt-info">
                    <div class="row">
                        <span class="label">Classe :</span>
                        <span><?= htmlspecialchars($receipt_to_view['classe'] ?? '') ?></span>
                    </div>
                    <div class="row">
                        <span class="label">Nom :</span>
                        <span><?= htmlspecialchars($receipt_to_view['eleve_nom'] ?? '') ?></span>
                    </div>
                    <div class="row">
                        <span class="label">Prénom :</span>
                        <span><?= htmlspecialchars($receipt_to_view['eleve_prenom'] ?? '') ?></span>
                    </div>
                </div>

                <div class="receipt-for">
                    <div class="label">Pour :</div>
                    <div class="name"><?= htmlspecialchars($receipt_to_view['type_frais'] ?? 'Frais scolaires') ?></div>
                    <div class="sub">(En toutes lettres)</div>
                </div>

                <div class="receipt-branche">
                    <div class="label">Branche :</div>
                    <div class="value">Scolaire</div>
                    <div class="sub">(En toutes lettres)</div>
                </div>

                <div class="receipt-details">
                    <div><strong>N° Reçu :</strong> <?= htmlspecialchars($receipt_to_view['numero_recu']) ?></div>
                    <div><strong>Date :</strong> <?= date('d/m/Y', strtotime($receipt_to_view['date_paiement'] ?? $receipt_to_view['date_creation'] ?? 'now')) ?></div>
                    <div><strong>Montant :</strong> <span class="montant"><?= number_format($receipt_to_view['montant_paye'], 0, ',', ' ') ?> FCFA</span></div>
                    <div><strong>Mode :</strong> <?= htmlspecialchars($receipt_to_view['mode_paiement'] ?? 'Espèces') ?></div>
                    <?php if(!empty($receipt_to_view['mois'])): ?>
                        <div><strong>Période :</strong> <?= htmlspecialchars($receipt_to_view['mois']) ?></div>
                    <?php endif; ?>
                    <?php if(!empty($receipt_to_view['motif'])): ?>
                        <div><strong>Motif :</strong> <?= htmlspecialchars($receipt_to_view['motif']) ?></div>
                    <?php endif; ?>
                    <div><strong>Statut :</strong> 
                        <?= $receipt_to_view['statut'] === 'valide' ? '✓ Payé' : 
                            ($receipt_to_view['statut'] === 'en_attente' ? '◷ En attente' : '✕ Annulé') ?>
                    </div>
                    <div class="receipt-time">
                        Heure : <?= date('H:i', strtotime($receipt_to_view['date_paiement'] ?? $receipt_to_view['date_creation'] ?? 'now')) ?>
                    </div>
                </div>

                <div class="receipt-signature">
                    <div>Fait à Brazzaville, le <?= date('d/m/Y', strtotime($receipt_to_view['date_paiement'] ?? $receipt_to_view['date_creation'] ?? 'now')) ?></div>
                    <div>Signature : _____________</div>
                </div>

                <div class="receipt-footer">
                    Reçu n° <?= htmlspecialchars($receipt_to_view['numero_recu']) ?> - Émis le <?= date('d/m/Y H:i', strtotime($receipt_to_view['date_paiement'] ?? $receipt_to_view['date_creation'] ?? 'now')) ?>
                </div>
            </div>

            <div class="receipt-print-btn no-print">
                <button class="btn btn-primary" onclick="printReceiptNow()"><i class="fas fa-print"></i> Imprimer le reçu</button>
            </div>
            <?php else: ?>
            <div style="text-align:center;padding:30px;color:var(--text-light);">
                <i class="fas fa-receipt" style="font-size:48px;color:#CBD5E1;margin-bottom:15px;display:block"></i>
                <p>Sélectionnez un reçu à visualiser</p>
            </div>
            <?php endif; ?>
        </div>
        <div class="modal-footer no-print">
            <button class="btn btn-ghost" onclick="closeModal('viewModal')">Fermer</button>
            <?php if ($receipt_to_view): ?>
            <button class="btn btn-primary" onclick="printReceiptNow()"><i class="fas fa-print"></i> Imprimer</button>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
// Gestion des modals
function openModal(id){ 
    document.getElementById(id).classList.add('show'); 
}

function closeModal(id){ 
    document.getElementById(id).classList.remove('show'); 
}

// Fermer modal en cliquant à l'extérieur
document.querySelectorAll('.modal').forEach(m => {
    m.addEventListener('click', function(e){
        if(e.target === this) this.classList.remove('show');
    });
});

// Recherche et filtres
const search = document.getElementById('search');
const filterClasse = document.getElementById('filterClasse');
const filterStatut = document.getElementById('filterStatut');
const rows = document.querySelectorAll('#recusTable tbody tr');

function applyFilters(){
    const q = search.value.toLowerCase().trim();
    const c = filterClasse.value;
    const s = filterStatut.value;
    let visible = 0;
    rows.forEach(r => {
        if (r.dataset.search === undefined) return;
        const match = (!q || r.dataset.search.includes(q)) &&
                      (!c || r.dataset.classe === c) &&
                      (!s || r.dataset.statut === s);
        r.style.display = match ? '' : 'none';
        if(match) visible++;
    });
}

function resetFilters(){
    search.value = '';
    filterClasse.value = '';
    filterStatut.value = '';
    applyFilters();
}

[search, filterClasse, filterStatut].forEach(el => {
    if(el) el.addEventListener('input', applyFilters);
    if(el && el.tagName === 'SELECT') el.addEventListener('change', applyFilters);
});

// Voir un reçu
function viewReceipt(id) {
    window.location.href = 'recus.php?view_id=' + id;
}

// Ouvrir le modal automatiquement si view_id est présent
<?php if (isset($_GET['view_id'])): ?>
document.addEventListener('DOMContentLoaded', function() {
    openModal('viewModal');
});
<?php endif; ?>

// Imprimer un reçu
function printReceipt(id) {
    window.open('recus.php?view_id=' + id, '_blank');
}

// Imprimer le reçu actuel
function printReceiptNow() {
    const content = document.getElementById('receiptToPrint');
    if (!content) return;
    
    const win = window.open('', '_blank', 'width=400,height=650');
    win.document.write('<!DOCTYPE html><html><head><title>Reçu - Centre Scolaire HENRI ASNAATH</title>');
    win.document.write('<style>');
    win.document.write('body{margin:0;padding:20px;background:#fff;font-family:"Courier New",Courier,monospace}');
    win.document.write('.receipt-wrapper{max-width:340px;margin:0 auto;padding:18px;border:2px solid #000;background:#fff;min-height:450px}');
    win.document.write('.receipt-header{text-align:center;border-bottom:2px solid #000;padding-bottom:8px;margin-bottom:12px}');
    win.document.write('.receipt-header .school-name{font-size:14px;font-weight:bold;letter-spacing:2px;color:#800000;text-transform:uppercase}');
    win.document.write('.receipt-header .school-title{font-size:16px;font-weight:bold;letter-spacing:1px;text-transform:uppercase;margin:2px 0}');
    win.document.write('.receipt-header .school-motto{font-size:11px;font-style:italic}');
    win.document.write('.receipt-header .school-address{font-size:10px}');
    win.document.write('.receipt-info{border:1px solid #000;padding:8px 12px;margin-bottom:10px}');
    win.document.write('.receipt-info .row{display:flex;justify-content:space-between;padding:2px 0}');
    win.document.write('.receipt-info .row .label{font-weight:bold}');
    win.document.write('.receipt-for{border:1px solid #000;padding:8px 12px;margin-bottom:10px}');
    win.document.write('.receipt-for .label{font-weight:bold;font-size:11px}');
    win.document.write('.receipt-for .name{text-transform:uppercase;font-size:14px;font-weight:bold;margin:3px 0;letter-spacing:1px}');
    win.document.write('.receipt-for .sub{font-size:10px;font-style:italic}');
    win.document.write('.receipt-branche{border:1px solid #000;padding:8px 12px;margin-bottom:10px}');
    win.document.write('.receipt-branche .label{font-weight:bold;font-size:11px}');
    win.document.write('.receipt-branche .value{font-size:13px;font-weight:bold;text-transform:uppercase;margin-top:3px}');
    win.document.write('.receipt-branche .sub{font-size:10px;font-style:italic}');
    win.document.write('.receipt-details{border:1px solid #000;padding:8px 12px;margin:10px 0;font-size:10px;background:#fafafa}');
    win.document.write('.receipt-details div{padding:2px 0}');
    win.document.write('.receipt-details .montant{font-size:14px;font-weight:bold;color:#800000}');
    win.document.write('.receipt-time{text-align:right;font-size:10px;margin-top:8px;color:#666}');
    win.document.write('.receipt-signature{display:flex;justify-content:space-between;margin-top:20px;font-size:10px}');
    win.document.write('.receipt-footer{text-align:center;margin-top:15px;font-size:8px;border-top:1px solid #ccc;padding-top:6px;color:#666}');
    win.document.write('@media print{body{padding:0}.receipt-wrapper{border:2px solid #000 !important;padding:15px !important}}');
    win.document.write('</style></head><body>');
    win.document.write(content.innerHTML);
    win.document.write('</body></html>');
    win.document.close();
    setTimeout(function() {
        win.print();
        win.close();
    }, 500);
}
</script>
</body>
</html>