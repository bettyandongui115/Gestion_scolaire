<?php
// masse_salariale.php - Gestion de la masse salariale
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

// Rôles autorisés
$roles_autorises = ['DAF', 'DG', 'DGA', 'PROMOTEUR'];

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

// Vérifier l'accès
if(!in_array($role_nom, $roles_autorises)) {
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

// ===== TRAITEMENT DES ACTIONS AJAX =====
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json');
    $response = ['success' => false, 'message' => 'Action non reconnue'];
    
    try {
        $action = $_POST['action'];
        
        // === MODIFICATION SALAIRE ENSEIGNANT ===
        if ($action === 'update_salaire_enseignant' && isset($_POST['id_enseignant'], $_POST['salaire_base'])) {
            $id = (int)$_POST['id_enseignant'];
            $salaire = (float)$_POST['salaire_base'];
            
            $stmt = $pdo->prepare("UPDATE enseignants SET salaire_base = ? WHERE id_enseignant = ? AND actif = 1");
            $result = $stmt->execute([$salaire, $id]);
            
            if ($result) {
                $response = ['success' => true, 'message' => 'Salaire mis à jour avec succès'];
            } else {
                $response = ['success' => false, 'message' => 'Erreur lors de la mise à jour'];
            }
        }
        
        // === MODIFICATION SALAIRE PERSONNEL ===
        elseif ($action === 'update_salaire_personnel' && isset($_POST['id_personnel'], $_POST['salaire_base'])) {
            $id = (int)$_POST['id_personnel'];
            $salaire = (float)$_POST['salaire_base'];
            
            $stmt = $pdo->prepare("UPDATE personnel_administratif SET salaire_base = ? WHERE id_personnel = ? AND actif = 1");
            $result = $stmt->execute([$salaire, $id]);
            
            if ($result) {
                $response = ['success' => true, 'message' => 'Salaire mis à jour avec succès'];
            } else {
                $response = ['success' => false, 'message' => 'Erreur lors de la mise à jour'];
            }
        }
        
        // === AJOUT PRIME ===
        elseif ($action === 'ajouter_prime' && isset($_POST['id_employe'], $_POST['type_employe'], $_POST['montant'], $_POST['motif'])) {
            $id_employe = (int)$_POST['id_employe'];
            $type_employe = $_POST['type_employe'];
            $montant = (float)$_POST['montant'];
            $motif = trim($_POST['motif']);
            
            if ($montant <= 0) {
                throw new Exception('Le montant doit être supérieur à 0.');
            }
            
            // Vérifier si la table primes existe
            $stmt = $pdo->query("SHOW TABLES LIKE 'primes'");
            if ($stmt->rowCount() == 0) {
                // Créer la table primes si elle n'existe pas
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS primes (
                        id_prime INT AUTO_INCREMENT PRIMARY KEY,
                        id_employe INT NOT NULL,
                        type_employe ENUM('enseignant', 'personnel') NOT NULL,
                        montant DECIMAL(15,2) NOT NULL,
                        motif VARCHAR(255) NOT NULL,
                        date_creation DATETIME DEFAULT CURRENT_TIMESTAMP,
                        mois INT,
                        annee INT
                    )
                ");
            }
            
            $stmt = $pdo->prepare("
                INSERT INTO primes (id_employe, type_employe, montant, motif, mois, annee)
                VALUES (?, ?, ?, ?, MONTH(CURRENT_DATE()), YEAR(CURRENT_DATE()))
            ");
            $stmt->execute([$id_employe, $type_employe, $montant, $motif]);
            
            $response = ['success' => true, 'message' => 'Prime ajoutée avec succès'];
        }
        
        // === SUPPRESSION PRIME ===
        elseif ($action === 'supprimer_prime' && isset($_POST['id_prime'])) {
            $id_prime = (int)$_POST['id_prime'];
            $stmt = $pdo->prepare("DELETE FROM primes WHERE id_prime = ?");
            $stmt->execute([$id_prime]);
            
            $response = ['success' => true, 'message' => 'Prime supprimée avec succès'];
        }
        
    } catch (Exception $e) {
        $response = ['success' => false, 'message' => $e->getMessage()];
    }
    
    echo json_encode($response);
    exit;
}

// ===== RÉCUPÉRATION DES DONNÉES =====

// Enseignants avec leurs salaires
$enseignants = [];
try {
    $stmt = $pdo->query("
        SELECT e.*, 
               COALESCE(SUM(CASE WHEN p.statut = 'valide' THEN p.montant_paye ELSE 0 END), 0) as total_percu,
               COALESCE(SUM(pr.montant), 0) as total_primes
        FROM enseignants e
        LEFT JOIN paiements p ON p.id_enseignant = e.id_enseignant
        LEFT JOIN primes pr ON pr.id_employe = e.id_enseignant AND pr.type_employe = 'enseignant' 
            AND MONTH(pr.date_creation) = MONTH(CURRENT_DATE()) 
            AND YEAR(pr.date_creation) = YEAR(CURRENT_DATE())
        WHERE e.actif = 1
        GROUP BY e.id_enseignant
        ORDER BY e.nom, e.prenom
    ");
    $enseignants = $stmt->fetchAll();
} catch (PDOException $e) {
    $enseignants = [];
}

// Personnel administratif avec leurs salaires
$personnel = [];
try {
    $stmt = $pdo->query("
        SELECT p.*, r.nom_role as role,
               COALESCE(SUM(CASE WHEN p2.statut = 'valide' THEN p2.montant_paye ELSE 0 END), 0) as total_percu,
               COALESCE(SUM(pr.montant), 0) as total_primes
        FROM personnel_administratif p
        LEFT JOIN roles r ON r.id_role = p.id_role
        LEFT JOIN paiements p2 ON p2.id_personnel = p.id_personnel
        LEFT JOIN primes pr ON pr.id_employe = p.id_personnel AND pr.type_employe = 'personnel'
            AND MONTH(pr.date_creation) = MONTH(CURRENT_DATE()) 
            AND YEAR(pr.date_creation) = YEAR(CURRENT_DATE())
        WHERE p.actif = 1
        GROUP BY p.id_personnel
        ORDER BY p.nom, p.prenom
    ");
    $personnel = $stmt->fetchAll();
} catch (PDOException $e) {
    $personnel = [];
}

// Calcul des totaux
$total_enseignants = 0;
$total_enseignants_salaire = 0;
$total_enseignants_primes = 0;
foreach ($enseignants as $e) {
    $total_enseignants++;
    $total_enseignants_salaire += (float)($e['salaire_base'] ?? 0);
    $total_enseignants_primes += (float)($e['total_primes'] ?? 0);
}

$total_personnel = 0;
$total_personnel_salaire = 0;
$total_personnel_primes = 0;
foreach ($personnel as $p) {
    $total_personnel++;
    $total_personnel_salaire += (float)($p['salaire_base'] ?? 0);
    $total_personnel_primes += (float)($p['total_primes'] ?? 0);
}

$masse_salariale_totale = $total_enseignants_salaire + $total_personnel_salaire;
$primes_totales = $total_enseignants_primes + $total_personnel_primes;
$total_employes = $total_enseignants + $total_personnel;

// Récupérer les primes du mois
$primes_mois = [];
try {
    $stmt = $pdo->query("
        SELECT pr.*,
               CASE 
                   WHEN pr.type_employe = 'enseignant' THEN CONCAT(e.prenom, ' ', e.nom)
                   WHEN pr.type_employe = 'personnel' THEN CONCAT(pa.prenom, ' ', pa.nom)
               END as nom_employe,
               CASE 
                   WHEN pr.type_employe = 'enseignant' THEN e.matricule
                   WHEN pr.type_employe = 'personnel' THEN pa.matricule
               END as matricule
        FROM primes pr
        LEFT JOIN enseignants e ON pr.type_employe = 'enseignant' AND pr.id_employe = e.id_enseignant
        LEFT JOIN personnel_administratif pa ON pr.type_employe = 'personnel' AND pr.id_employe = pa.id_personnel
        WHERE MONTH(pr.date_creation) = MONTH(CURRENT_DATE()) 
        AND YEAR(pr.date_creation) = YEAR(CURRENT_DATE())
        ORDER BY pr.date_creation DESC
    ");
    $primes_mois = $stmt->fetchAll();
} catch (PDOException $e) {
    $primes_mois = [];
}

// Messages non lus
$stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE id_destinataire = ? AND lu = 0");
$stmt->execute([$_SESSION['user_id']]);
$non_lus = (int)$stmt->fetch()['total'];

// Fonction de formatage
function formatMontant($montant) {
    return number_format((float)$montant, 0, ',', ' ') . ' FCFA';
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Masse Salariale - CSHA</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@400;700;900&family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        /* ============================================================
           PALETTE : BLEU NUIT, BLEU ROYAL, BLEU CLAIR, BLANC, OR
           ============================================================ */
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
        }

        * { box-sizing: border-box; margin: 0; padding: 0; font-family: 'Inter', system-ui, sans-serif; }
        body { background: var(--surface); color: var(--text); min-height: 100vh; display: flex; }

        /* ===== SIDEBAR ===== */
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
            box-shadow: 4px 0 20px rgba(10,26,47,0.5);
            z-index: 100;
        }
        .sidebar .brand {
            font-size: 20px;
            font-weight: bold;
            padding: 0 20px 20px 20px;
            border-bottom: 1px solid var(--gold);
            display: flex;
            align-items: center;
            gap: 10px;
            color: var(--white);
        }
        .sidebar .brand img {
            height: 40px;
            width: 40px;
            border-radius: 50%;
            object-fit: cover;
            border: 2px solid var(--gold);
        }
        .sidebar .brand span { color: var(--white); }
        .sidebar ul {
            list-style: none;
            margin-top: 20px;
        }
        .sidebar ul li a {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 12px 20px;
            color: #94A3B8;
            text-decoration: none;
            transition: all 0.3s;
            font-size: 14px;
            border-left: 3px solid transparent;
        }
        .sidebar ul li a:hover,
        .sidebar ul li a.active {
            background: rgba(96, 165, 250, 0.1);
            color: var(--blue-light);
            border-left-color: var(--gold);
        }
        .sidebar ul li a i { width: 20px; }
        .sidebar .menu-section {
            padding: 12px 24px 8px;
            font-size: 11px;
            text-transform: uppercase;
            letter-spacing: 1px;
            opacity: 0.4;
            font-weight: 700;
            color: var(--white);
        }
        .logout-btn {
            margin: 20px;
            padding: 10px;
            background: rgba(239, 68, 68, 0.2);
            color: var(--white);
            text-align: center;
            text-decoration: none;
            border-radius: 8px;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            transition: all 0.3s;
            border: 1px solid var(--danger);
        }
        .logout-btn:hover { background: var(--danger); }

        /* ===== MAIN ===== */
        .main {
            margin-left: var(--sidebar-width);
            flex: 1;
            padding: 25px;
        }

        /* ===== TOPBAR ===== */
        .topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 25px;
            background: var(--white);
            padding: 15px 25px;
            border-radius: 12px;
            box-shadow: 0 2px 10px rgba(10,26,47,0.05);
            border: 1px solid var(--surface);
            border-bottom: 3px solid var(--blue-light);
        }
        .topbar h1 {
            font-size: 22px;
            color: var(--primary);
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .topbar h1 i { color: var(--secondary); }
        
        .topbar-right {
            display: flex;
            align-items: center;
            gap: 15px;
        }
        
        .btn-logout-topbar {
            padding: 8px 16px;
            border-radius: 8px;
            background: var(--danger);
            color: var(--white);
            text-decoration: none;
            font-weight: 600;
            font-size: 13px;
            display: flex;
            align-items: center;
            gap: 6px;
            transition: all 0.3s ease;
            border: none;
            cursor: pointer;
        }
        .btn-logout-topbar:hover {
            background: #DC2626;
            transform: translateY(-2px);
            box-shadow: 0 4px 15px rgba(239,68,68,0.3);
        }
        
        .user-info {
            display: flex;
            align-items: center;
            gap: 12px;
            background: var(--surface);
            padding: 6px 16px 6px 6px;
            border-radius: 50px;
        }
        .user-info .avatar {
            width: 38px;
            height: 38px;
            border-radius: 50%;
            background: var(--secondary);
            color: var(--white);
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: bold;
            border: 2px solid var(--gold);
        }
        .user-info .name { font-weight: 600; font-size: 14px; color: var(--primary); }
        .user-info .role { font-size: 12px; color: var(--text-light); }

        /* ===== STATS ===== */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 20px;
            margin-bottom: 25px;
        }
        .stat-card {
            background: var(--white);
            padding: 22px;
            border-radius: 14px;
            box-shadow: 0 2px 10px rgba(10,26,47,0.04);
            display: flex;
            justify-content: space-between;
            align-items: center;
            transition: transform 0.3s ease, box-shadow 0.3s ease;
            border-top: 4px solid var(--secondary);
            cursor: pointer;
        }
        .stat-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 6px 20px rgba(10,26,47,0.08);
        }
        .stat-card .info .label {
            font-size: 13px;
            color: var(--text-light);
            margin-bottom: 6px;
            font-weight: 500;
        }
        .stat-card .info .value {
            font-size: 22px;
            font-weight: 700;
            color: var(--primary);
        }
        .stat-card .info .sub {
            font-size: 12px;
            margin-top: 4px;
            color: var(--text-light);
        }
        .stat-card .icon {
            width: 55px;
            height: 55px;
            border-radius: 14px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 24px;
        }
        .stat-card.green .icon { background: #CCFBF1; color: var(--success); }
        .stat-card.blue .icon { background: #E0F2FE; color: var(--blue-light); }
        .stat-card.orange .icon { background: #FEF3C7; color: var(--warning); }
        .stat-card.purple .icon { background: #EDE9FE; color: #8B5CF6; }
        .stat-card.teal .icon { background: #CCFBF1; color: #14B8A6; }
        .stat-card.indigo .icon { background: #E0E7FF; color: #6366F1; }
        .stat-card.red .icon { background: #FEE2E2; color: var(--danger); }

        /* ===== CARDS ===== */
        .card {
            background: var(--white);
            border-radius: 14px;
            box-shadow: 0 2px 10px rgba(10,26,47,0.04);
            border: 1px solid var(--surface);
            margin-bottom: 25px;
            overflow: hidden;
        }
        .card-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 18px 24px;
            border-bottom: 1px solid var(--surface);
            background: var(--white);
        }
        .card-header h3 {
            font-size: 16px;
            font-weight: 700;
            color: var(--primary);
        }
        .card-header h3 i {
            margin-right: 8px;
            color: var(--secondary);
        }
        .card-header .badge {
            padding: 4px 12px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 600;
        }
        .badge-success { background: #DCFCE7; color: #166534; }
        .badge-danger { background: #FEE2E2; color: #991B1B; }
        .badge-warning { background: #FEF3C7; color: #92400E; }
        .badge-info { background: #DBEAFE; color: var(--secondary); }
        .badge-purple { background: #EDE9FE; color: #5B21B6; }
        .badge-primary { background: var(--secondary); color: var(--white); }
        
        .card-body {
            padding: 24px;
        }

        /* ===== TABLE ===== */
        .table-responsive { overflow-x: auto; }
        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13px;
        }
        thead th {
            background: #F8FAFC;
            padding: 12px 14px;
            text-align: left;
            color: var(--text-light);
            font-weight: 700;
            font-size: 12px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            border-bottom: 2px solid var(--surface);
        }
        tbody td {
            padding: 12px 14px;
            border-bottom: 1px solid var(--surface);
            color: var(--text);
            vertical-align: middle;
        }
        tbody tr:hover { background: #F8FAFC; }
        tbody tr:last-child td { border-bottom: none; }

        /* ===== BADGES STATUT ===== */
        .badge-status {
            padding: 4px 12px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 600;
        }
        .badge-status.actif { background: #D1FAE5; color: #065F46; }
        .badge-status.inactif { background: #FEE2E2; color: #991B1B; }
        .badge-status.enseignant { background: #DBEAFE; color: var(--secondary); }
        .badge-status.personnel { background: #EDE9FE; color: #5B21B6; }

        /* ===== BUTTONS ===== */
        .btn {
            padding: 6px 12px;
            border: none;
            border-radius: 6px;
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s ease;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }
        .btn-primary {
            background: var(--secondary);
            color: var(--white);
        }
        .btn-primary:hover {
            background: var(--blue-light);
            transform: translateY(-2px);
        }
        .btn-success {
            background: var(--success);
            color: var(--white);
        }
        .btn-success:hover {
            background: #16A34A;
            transform: translateY(-2px);
        }
        .btn-danger {
            background: var(--danger);
            color: var(--white);
        }
        .btn-danger:hover {
            background: #DC2626;
            transform: translateY(-2px);
        }
        .btn-warning {
            background: var(--warning);
            color: var(--white);
        }
        .btn-warning:hover {
            background: #D97706;
            transform: translateY(-2px);
        }
        .btn-sm { padding: 4px 10px; font-size: 11px; }

        .salaire-input {
            width: 120px;
            padding: 6px 10px;
            border: 2px solid var(--surface);
            border-radius: 6px;
            font-size: 13px;
            transition: border-color 0.3s ease;
            background: var(--white);
            color: var(--text);
        }
        .salaire-input:focus {
            outline: none;
            border-color: var(--blue-light);
            box-shadow: 0 0 0 4px rgba(96,165,250,0.1);
        }
        .salaire-input.edited {
            border-color: var(--warning);
            background: #FFFBEB;
        }

        .empty-state {
            text-align: center;
            padding: 40px 20px;
            color: var(--text-light);
        }
        .empty-state i {
            font-size: 48px;
            color: var(--blue-light);
            margin-bottom: 15px;
        }

        .mobile-menu-toggle {
            display: none;
            background: var(--primary);
            color: var(--white);
            border: none;
            font-size: 24px;
            padding: 8px 12px;
            border-radius: 8px;
            cursor: pointer;
        }

        .toast {
            position: fixed;
            bottom: 20px;
            right: 20px;
            padding: 15px 25px;
            border-radius: 10px;
            color: var(--white);
            font-weight: 600;
            z-index: 1000;
            transform: translateY(100px);
            opacity: 0;
            transition: all 0.5s ease;
            box-shadow: 0 4px 15px rgba(0,0,0,0.2);
        }
        .toast.show {
            transform: translateY(0);
            opacity: 1;
        }
        .toast.success { background: var(--success); }
        .toast.error { background: var(--danger); }

        .modal-overlay {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(10,26,47,0.6);
            z-index: 1000;
            justify-content: center;
            align-items: center;
            backdrop-filter: blur(4px);
        }
        .modal-overlay.active { display: flex; }
        .modal-content {
            background: var(--white);
            border-radius: 14px;
            width: 100%;
            max-width: 500px;
            max-height: 90vh;
            overflow-y: auto;
            padding: 30px;
            box-shadow: 0 5px 30px rgba(10,26,47,0.3);
            border-top: 5px solid var(--gold);
        }
        .modal-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            border-bottom: 2px solid var(--surface);
            padding-bottom: 15px;
            margin-bottom: 20px;
        }
        .modal-header h2 {
            font-size: 18px;
            color: var(--primary);
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .modal-header h2 i { color: var(--secondary); }
        .modal-close {
            background: none;
            border: none;
            font-size: 24px;
            cursor: pointer;
            color: var(--text-light);
            transition: all 0.3s;
        }
        .modal-close:hover {
            color: var(--danger);
            transform: rotate(90deg);
        }

        .form-group {
            margin-bottom: 15px;
        }
        .form-group label {
            display: block;
            font-weight: 600;
            font-size: 13px;
            color: var(--secondary);
            margin-bottom: 6px;
        }
        .form-group label .required { color: var(--danger); }
        .form-group input, .form-group select, .form-group textarea {
            width: 100%;
            padding: 10px 14px;
            border: 2px solid var(--surface);
            border-radius: 8px;
            font-size: 14px;
            transition: all 0.3s;
            background: var(--white);
            color: var(--text);
        }
        .form-group input:focus, .form-group select:focus, .form-group textarea:focus {
            outline: none;
            border-color: var(--blue-light);
            box-shadow: 0 0 0 4px rgba(96,165,250,0.1);
        }
        .btn-submit {
            width: 100%;
            padding: 12px;
            background: var(--primary);
            color: var(--white);
            border: none;
            border-radius: 8px;
            font-weight: bold;
            font-size: 16px;
            cursor: pointer;
            transition: all 0.3s;
            border: 1px solid var(--gold);
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
        }
        .btn-submit:hover {
            background: var(--secondary);
            transform: translateY(-2px);
            box-shadow: 0 4px 15px rgba(30,58,138,0.3);
        }

        @media (max-width: 768px) {
            .sidebar { transform: translateX(-100%); width: 280px; }
            .sidebar.open { transform: translateX(0); }
            .main { margin-left: 0; padding: 15px; }
            .topbar h1 { font-size: 18px; }
            .mobile-menu-toggle { display: block !important; }
            .topbar { flex-direction: column; gap: 10px; }
            .topbar-right { width: 100%; justify-content: space-between; flex-wrap: wrap; }
            .stats-grid { grid-template-columns: 1fr 1fr; }
        }
        @media (max-width: 480px) {
            .stats-grid { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>

<!-- ===== SIDEBAR ===== -->
<aside class="sidebar" id="sidebar">
    <div>
        <div class="brand">
            <img src="de.jpg" alt="CSHA">
            <span>CSHA</span>
            <br>
            <p style="font-size:12px;opacity:0.7;margin:0;">Centre Scolaire Henri Asnath</p>
        </div>
        <div class="menu-section">Principal</div>
        <ul>
            <li><a href="admin_daf.php"><i class="fas fa-tachometer-alt"></i> Tableau de bord</a></li>
            <li><a href="admin_inscriptions.php"><i class="fas fa-clipboard-list"></i> Inscriptions</a></li>
            <li><a href="admin_paiements.php"><i class="fas fa-money-bill-wave"></i> Paiements</a></li>
            <li><a href="admin_frais.php"><i class="fas fa-file-invoice-dollar"></i> Frais scolaires</a></li>
            <li><a href="masse_salariale.php" class="active"><i class="fas fa-coins"></i> Masse salariale</a></li>
        </ul>
        <div class="menu-section">Finances</div>
        <ul>
            <li><a href="admin_caisses.php"><i class="fas fa-wallet"></i> Caisse</a></li>
            <li><a href="rapports_financiers.php"><i class="fas fa-chart-line"></i> Rapports</a></li>
            <li><a href="periodes_recouvrement.php"><i class="fas fa-calendar-alt"></i> Périodes</a></li>
        </ul>
        <div class="menu-section">Administration</div>
        <ul>
            <li><a href="parametreses.php"><i class="fas fa-cog"></i> Paramètres</a></li>
            <li><a href="utilisateurs.php"><i class="fas fa-user-shield"></i> Utilisateurs</a></li>
        </ul>
    </div>
    <a href="logout.php" class="logout-btn"><i class="fas fa-sign-out-alt"></i> Déconnexion</a>
</aside>

<!-- ===== MAIN ===== -->
<main class="main">

    <!-- ===== TOPBAR ===== -->
    <div class="topbar">
        <div style="display:flex;align-items:center;gap:15px;">
            <button class="mobile-menu-toggle" onclick="toggleSidebar()">
                <i class="fas fa-bars"></i>
            </button>
            <h1>
                <i class="fas fa-coins"></i> Masse Salariale
            </h1>
        </div>
        <div class="topbar-right">
            <a href="logout.php" class="btn-logout-topbar">
                <i class="fas fa-sign-out-alt"></i> Déconnexion
            </a>
            <div class="user-info">
                <div class="avatar"><?= strtoupper(substr($user['prenom'] ?? 'D', 0, 1) . substr($user['nom'] ?? 'A', 0, 1)) ?></div>
                <div>
                    <div class="name"><?= htmlspecialchars(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? '')) ?></div>
                    <div class="role"><?= htmlspecialchars($role_nom ?? 'DAF') ?></div>
                </div>
            </div>
        </div>
    </div>

    <!-- ===== STATISTIQUES ===== -->
    <div class="stats-grid">
        <div class="stat-card green">
            <div class="info">
                <div class="label">Total Employés</div>
                <div class="value"><?= $total_employes ?></div>
                <div class="sub">👨‍🏫 <?= $total_enseignants ?> enseignants - 👔 <?= $total_personnel ?> personnel</div>
            </div>
            <div class="icon"><i class="fas fa-users"></i></div>
        </div>

        <div class="stat-card blue">
            <div class="info">
                <div class="label">Masse Salariale</div>
                <div class="value"><?= formatMontant($masse_salariale_totale) ?></div>
                <div class="sub">Salaire de base mensuel</div>
            </div>
            <div class="icon"><i class="fas fa-wallet"></i></div>
        </div>

        <div class="stat-card orange">
            <div class="info">
                <div class="label">Primes du mois</div>
                <div class="value"><?= formatMontant($primes_totales) ?></div>
                <div class="sub"><?= date('F Y') ?> - <?= count($primes_mois) ?> prime(s)</div>
            </div>
            <div class="icon"><i class="fas fa-star"></i></div>
        </div>

        <div class="stat-card purple">
            <div class="info">
                <div class="label">Salaire moyen</div>
                <div class="value"><?= $total_employes > 0 ? formatMontant($masse_salariale_totale / $total_employes) : '0 FCFA' ?></div>
                <div class="sub">Par employé</div>
            </div>
            <div class="icon"><i class="fas fa-chart-bar"></i></div>
        </div>
    </div>

    <!-- ===== ENSEIGNANTS ===== -->
    <div class="card">
        <div class="card-header">
            <h3><i class="fas fa-chalkboard-teacher"></i> Enseignants</h3>
            <span class="badge badge-primary"><?= $total_enseignants ?></span>
        </div>
        <div class="card-body">
            <div class="table-responsive">
                <?php if (empty($enseignants)): ?>
                <div class="empty-state">
                    <i class="fas fa-chalkboard-teacher"></i>
                    <p>Aucun enseignant enregistré</p>
                </div>
                <?php else: ?>
                <table>
                    <thead>
                        <tr>
                            <th>Matricule</th>
                            <th>Nom</th>
                            <th>Prénom</th>
                            <th>Spécialité</th>
                            <th>Salaire base</th>
                            <th>Primes (mois)</th>
                            <th>Total perçu</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($enseignants as $e): ?>
                        <tr>
                            <td><strong><?= htmlspecialchars($e['matricule']) ?></strong></td>
                            <td><?= htmlspecialchars($e['nom'] ?? '') ?></td>
                            <td><?= htmlspecialchars($e['prenom'] ?? '') ?></td>
                            <td><?= htmlspecialchars($e['specialite'] ?? '-') ?></td>
                            <td>
                                <input type="number" class="salaire-input" 
                                       id="salaire_ens_<?= $e['id_enseignant'] ?>"
                                       value="<?= $e['salaire_base'] ?? 0 ?>"
                                       data-original="<?= $e['salaire_base'] ?? 0 ?>"
                                       data-type="enseignant"
                                       data-id="<?= $e['id_enseignant'] ?>">
                            </td>
                            <td><?= formatMontant($e['total_primes'] ?? 0) ?></td>
                            <td><strong><?= formatMontant(($e['salaire_base'] ?? 0) + ($e['total_primes'] ?? 0)) ?></strong></td>
                            <td>
                                <button class="btn btn-primary btn-sm" onclick="updateSalaire('enseignant', <?= $e['id_enseignant'] ?>)">
                                    <i class="fas fa-save"></i>
                                </button>
                                <button class="btn btn-success btn-sm" onclick="openPrimeModal('enseignant', <?= $e['id_enseignant'] ?>, '<?= htmlspecialchars($e['prenom'] . ' ' . $e['nom']) ?>')">
                                    <i class="fas fa-plus"></i>
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- ===== PERSONNEL ADMINISTRATIF ===== -->
    <div class="card">
        <div class="card-header">
            <h3><i class="fas fa-user-tie"></i> Personnel Administratif</h3>
            <span class="badge badge-purple"><?= $total_personnel ?></span>
        </div>
        <div class="card-body">
            <div class="table-responsive">
                <?php if (empty($personnel)): ?>
                <div class="empty-state">
                    <i class="fas fa-user-tie"></i>
                    <p>Aucun personnel administratif enregistré</p>
                </div>
                <?php else: ?>
                <table>
                    <thead>
                        <tr>
                            <th>Matricule</th>
                            <th>Nom</th>
                            <th>Prénom</th>
                            <th>Fonction</th>
                            <th>Salaire base</th>
                            <th>Primes (mois)</th>
                            <th>Total perçu</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($personnel as $p): ?>
                        <tr>
                            <td><strong><?= htmlspecialchars($p['matricule']) ?></strong></td>
                            <td><?= htmlspecialchars($p['nom'] ?? '') ?></td>
                            <td><?= htmlspecialchars($p['prenom'] ?? '') ?></td>
                            <td><?= htmlspecialchars($p['role'] ?? $p['fonction'] ?? '-') ?></td>
                            <td>
                                <input type="number" class="salaire-input" 
                                       id="salaire_pers_<?= $p['id_personnel'] ?>"
                                       value="<?= $p['salaire_base'] ?? 0 ?>"
                                       data-original="<?= $p['salaire_base'] ?? 0 ?>"
                                       data-type="personnel"
                                       data-id="<?= $p['id_personnel'] ?>">
                            </td>
                            <td><?= formatMontant($p['total_primes'] ?? 0) ?></td>
                            <td><strong><?= formatMontant(($p['salaire_base'] ?? 0) + ($p['total_primes'] ?? 0)) ?></strong></td>
                            <td>
                                <button class="btn btn-primary btn-sm" onclick="updateSalaire('personnel', <?= $p['id_personnel'] ?>)">
                                    <i class="fas fa-save"></i>
                                </button>
                                <button class="btn btn-success btn-sm" onclick="openPrimeModal('personnel', <?= $p['id_personnel'] ?>, '<?= htmlspecialchars($p['prenom'] . ' ' . $p['nom']) ?>')">
                                    <i class="fas fa-plus"></i>
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- ===== PRIMES DU MOIS ===== -->
    <div class="card">
        <div class="card-header">
            <h3><i class="fas fa-star"></i> Primes du mois</h3>
            <span class="badge badge-warning"><?= date('F Y') ?></span>
        </div>
        <div class="card-body">
            <div class="table-responsive">
                <?php if (empty($primes_mois)): ?>
                <div class="empty-state">
                    <i class="fas fa-star"></i>
                    <p>Aucune prime enregistrée pour ce mois</p>
                </div>
                <?php else: ?>
                <table>
                    <thead>
                        <tr>
                            <th>Employé</th>
                            <th>Matricule</th>
                            <th>Type</th>
                            <th>Montant</th>
                            <th>Motif</th>
                            <th>Date</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($primes_mois as $prime): ?>
                        <tr>
                            <td><strong><?= htmlspecialchars($prime['nom_employe'] ?? 'Inconnu') ?></strong></td>
                            <td><?= htmlspecialchars($prime['matricule'] ?? '-') ?></td>
                            <td>
                                <span class="badge-status <?= $prime['type_employe'] == 'enseignant' ? 'enseignant' : 'personnel' ?>">
                                    <?= $prime['type_employe'] == 'enseignant' ? 'Enseignant' : 'Personnel' ?>
                                </span>
                            </td>
                            <td><strong><?= formatMontant($prime['montant']) ?></strong></td>
                            <td><?= htmlspecialchars($prime['motif']) ?></td>
                            <td><?= date('d/m/Y', strtotime($prime['date_creation'])) ?></td>
                            <td>
                                <button class="btn btn-danger btn-sm" onclick="supprimerPrime(<?= $prime['id_prime'] ?>)">
                                    <i class="fas fa-trash-alt"></i>
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php endif; ?>
            </div>
        </div>
    </div>

</main>

<!-- ===== MODAL AJOUT PRIME ===== -->
<div class="modal-overlay" id="primeModal">
    <div class="modal-content">
        <div class="modal-header">
            <h2><i class="fas fa-star"></i> Ajouter une prime</h2>
            <button class="modal-close" onclick="closeModal('primeModal')">&times;</button>
        </div>
        <form id="primeForm">
            <input type="hidden" name="action" value="ajouter_prime">
            <input type="hidden" name="id_employe" id="prime_employe_id">
            <input type="hidden" name="type_employe" id="prime_employe_type">
            
            <div class="form-group">
                <label>Employé</label>
                <input type="text" class="form-control" id="prime_employe_nom" disabled>
            </div>
            <div class="form-group">
                <label>Montant <span class="required">*</span></label>
                <input type="number" name="montant" step="100" min="0" required placeholder="Ex: 50000">
            </div>
            <div class="form-group">
                <label>Motif <span class="required">*</span></label>
                <input type="text" name="motif" required placeholder="Ex: Prime de performance">
            </div>
            <button type="submit" class="btn-submit">
                <i class="fas fa-plus"></i> Ajouter la prime
            </button>
        </form>
    </div>
</div>

<!-- ===== TOAST ===== -->
<div id="toast" class="toast"></div>

<script>
    // ===== TOGGLE SIDEBAR =====
    function toggleSidebar() {
        document.getElementById('sidebar').classList.toggle('open');
    }

    document.addEventListener('click', function(event) {
        const sidebar = document.getElementById('sidebar');
        const toggleBtn = document.querySelector('.mobile-menu-toggle');
        if (window.innerWidth <= 768) {
            if (!sidebar.contains(event.target) && !toggleBtn?.contains(event.target)) {
                sidebar.classList.remove('open');
            }
        }
    });

    // ===== MODAL =====
    function openModal(id) {
        document.getElementById(id).classList.add('active');
        document.body.style.overflow = 'hidden';
    }

    function closeModal(id) {
        document.getElementById(id).classList.remove('active');
        document.body.style.overflow = '';
    }

    document.querySelectorAll('.modal-overlay').forEach(modal => {
        modal.addEventListener('click', function(e) {
            if (e.target === this) {
                this.classList.remove('active');
                document.body.style.overflow = '';
            }
        });
    });

    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') {
            document.querySelectorAll('.modal-overlay.active').forEach(modal => {
                modal.classList.remove('active');
                document.body.style.overflow = '';
            });
        }
    });

    // ===== OPEN PRIME MODAL =====
    function openPrimeModal(type, id, nom) {
        document.getElementById('prime_employe_id').value = id;
        document.getElementById('prime_employe_type').value = type;
        document.getElementById('prime_employe_nom').value = nom;
        document.getElementById('primeForm').reset();
        document.getElementById('primeForm').querySelector('input[name="montant"]').value = '';
        document.getElementById('primeForm').querySelector('input[name="motif"]').value = '';
        openModal('primeModal');
    }

    // ===== FORMULAIRE PRIME =====
    document.getElementById('primeForm').addEventListener('submit', function(e) {
        e.preventDefault();
        
        const formData = new FormData(this);
        
        fetch(window.location.href, {
            method: 'POST',
            body: formData
        })
        .then(response => response.json())
        .then(result => {
            if (result.success) {
                showToast(result.message, 'success');
                closeModal('primeModal');
                setTimeout(() => location.reload(), 1000);
            } else {
                showToast(result.message, 'error');
            }
        })
        .catch(error => {
            showToast('Erreur de connexion', 'error');
            console.error(error);
        });
    });

    // ===== SUPPRIMER PRIME =====
    function supprimerPrime(id) {
        if (!confirm('Supprimer définitivement cette prime ?')) return;
        
        const formData = new FormData();
        formData.append('action', 'supprimer_prime');
        formData.append('id_prime', id);
        
        fetch(window.location.href, {
            method: 'POST',
            body: formData
        })
        .then(response => response.json())
        .then(result => {
            if (result.success) {
                showToast(result.message, 'success');
                setTimeout(() => location.reload(), 1000);
            } else {
                showToast(result.message, 'error');
            }
        })
        .catch(error => {
            showToast('Erreur de connexion', 'error');
            console.error(error);
        });
    }

    // ===== TOAST =====
    function showToast(message, type = 'success') {
        const toast = document.getElementById('toast');
        toast.textContent = message;
        toast.className = 'toast ' + type + ' show';
        setTimeout(() => {
            toast.classList.remove('show');
        }, 3000);
    }

    // ===== MISE À JOUR SALAIRE =====
    function updateSalaire(type, id) {
        let inputId, field;
        if (type === 'enseignant') {
            inputId = 'salaire_ens_' + id;
            field = 'id_enseignant';
        } else {
            inputId = 'salaire_pers_' + id;
            field = 'id_personnel';
        }
        
        const input = document.getElementById(inputId);
        const salaire = parseFloat(input.value);
        const original = parseFloat(input.dataset.original);
        
        if (isNaN(salaire) || salaire < 0) {
            showToast('Veuillez entrer un salaire valide', 'error');
            return;
        }
        
        if (salaire === original) {
            showToast('Aucune modification détectée', 'error');
            return;
        }
        
        const action = type === 'enseignant' ? 'update_salaire_enseignant' : 'update_salaire_personnel';
        const data = new FormData();
        data.append('action', action);
        data.append(field, id);
        data.append('salaire_base', salaire);
        
        fetch(window.location.href, {
            method: 'POST',
            body: data
        })
        .then(response => response.json())
        .then(result => {
            if (result.success) {
                showToast(result.message, 'success');
                input.dataset.original = salaire;
                input.classList.remove('edited');
                location.reload();
            } else {
                showToast(result.message, 'error');
            }
        })
        .catch(error => {
            showToast('Erreur de connexion', 'error');
            console.error(error);
        });
    }

    // ===== DÉTECTER CHANGEMENTS INPUTS =====
    document.addEventListener('input', function(e) {
        if (e.target.classList.contains('salaire-input')) {
            const original = parseFloat(e.target.dataset.original);
            const current = parseFloat(e.target.value);
            if (current !== original) {
                e.target.classList.add('edited');
            } else {
                e.target.classList.remove('edited');
            }
        }
    });
</script>

</body>
</html>