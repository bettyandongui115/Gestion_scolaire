<?php
// admin_periode_recouvrement.php - Gestion des périodes de recouvrement
session_start();

// Vérifier si l'utilisateur est connecté
if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

$user_id = (int)$_SESSION['user_id'];
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';

// Rôles autorisés
$roles_autorises = ['DAF', 'DG', 'DGA', 'PROMOTEUR', 'DIRECTEUR_ETUDES', 'ADMIN'];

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

// ===== CRÉER LA TABLE PERIODE_RECOUVREMENT SI ELLE N'EXISTE PAS =====
try {
    $stmt = $pdo->query("SHOW TABLES LIKE 'periode_recouvrement'");
    if ($stmt->rowCount() == 0) {
        $pdo->exec("
            CREATE TABLE periode_recouvrement (
                id_periode INT PRIMARY KEY AUTO_INCREMENT,
                libelle VARCHAR(100) NOT NULL,
                date_debut DATE NOT NULL,
                date_fin DATE NOT NULL,
                annee_scolaire VARCHAR(20) NOT NULL,
                description TEXT,
                actif TINYINT(1) DEFAULT 1,
                date_creation TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                date_modification TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                created_by INT,
                UNIQUE KEY unique_periode (libelle, annee_scolaire)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }
} catch (PDOException $e) {
    // Table déjà créée ou erreur ignorée
}

// ===== CRÉER LA TABLE RECOUVREMENT SI ELLE N'EXISTE PAS =====
try {
    $stmt = $pdo->query("SHOW TABLES LIKE 'recouvrement'");
    if ($stmt->rowCount() == 0) {
        $pdo->exec("
            CREATE TABLE recouvrement (
                id_recouvrement INT PRIMARY KEY AUTO_INCREMENT,
                id_periode INT NOT NULL,
                id_eleve INT NOT NULL,
                id_inscription INT NOT NULL,
                montant_total DECIMAL(15,2) NOT NULL,
                montant_paye DECIMAL(15,2) DEFAULT 0,
                montant_restant DECIMAL(15,2) NOT NULL,
                statut ENUM('en_attente', 'partiel', 'paye', 'en_retard') DEFAULT 'en_attente',
                date_echeance DATE,
                date_paiement DATE,
                observations TEXT,
                date_creation TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                date_modification TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                FOREIGN KEY (id_periode) REFERENCES periode_recouvrement(id_periode) ON DELETE CASCADE,
                FOREIGN KEY (id_eleve) REFERENCES eleves(id_eleve) ON DELETE CASCADE,
                FOREIGN KEY (id_inscription) REFERENCES inscriptions(id_inscription) ON DELETE CASCADE,
                UNIQUE KEY unique_recouvrement (id_periode, id_eleve, id_inscription)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }
} catch (PDOException $e) {
    // Table déjà créée ou erreur ignorée
}

// ===== TRAITEMENT DES FORMULAIRES =====

// Ajouter une période
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_periode') {
    $libelle = trim($_POST['libelle'] ?? '');
    $date_debut = $_POST['date_debut'] ?? '';
    $date_fin = $_POST['date_fin'] ?? '';
    $annee_scolaire = trim($_POST['annee_scolaire'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $actif = isset($_POST['actif']) ? 1 : 0;
    $edit_id = (int)($_POST['edit_id'] ?? 0);

    $errors = [];
    if (empty($libelle)) $errors[] = "Le libellé est obligatoire.";
    if (empty($date_debut)) $errors[] = "La date de début est obligatoire.";
    if (empty($date_fin)) $errors[] = "La date de fin est obligatoire.";
    if (empty($annee_scolaire)) $errors[] = "L'année scolaire est obligatoire.";
    if ($date_debut > $date_fin) $errors[] = "La date de début doit être antérieure à la date de fin.";

    if (empty($errors)) {
        try {
            if ($edit_id > 0) {
                $stmt = $pdo->prepare("
                    UPDATE periode_recouvrement 
                    SET libelle = ?, date_debut = ?, date_fin = ?, annee_scolaire = ?, description = ?, actif = ?
                    WHERE id_periode = ?
                ");
                $stmt->execute([$libelle, $date_debut, $date_fin, $annee_scolaire, $description, $actif, $edit_id]);
                $success = "Période mise à jour avec succès.";
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO periode_recouvrement (libelle, date_debut, date_fin, annee_scolaire, description, actif, created_by)
                    VALUES (?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([$libelle, $date_debut, $date_fin, $annee_scolaire, $description, $actif, $user_id]);
                $success = "Période ajoutée avec succès.";
            }
        } catch (PDOException $e) {
            $error = "Erreur : " . $e->getMessage();
        }
    } else {
        $error = implode("<br>", $errors);
    }
}

// Supprimer une période
if (isset($_GET['action']) && $_GET['action'] === 'delete' && isset($_GET['id'])) {
    $id = (int)$_GET['id'];
    try {
        $pdo->prepare("DELETE FROM periode_recouvrement WHERE id_periode = ?")->execute([$id]);
        header('Location: admin_periode_recouvrement.php?msg=deleted');
        exit;
    } catch (PDOException $e) {
        header('Location: admin_periode_recouvrement.php?msg=error');
        exit;
    }
}

// Activer/Désactiver une période
if (isset($_GET['action']) && $_GET['action'] === 'toggle' && isset($_GET['id'])) {
    $id = (int)$_GET['id'];
    $pdo->prepare("UPDATE periode_recouvrement SET actif = IF(actif = 1, 0, 1) WHERE id_periode = ?")->execute([$id]);
    header('Location: admin_periode_recouvrement.php?msg=toggled');
    exit;
}

// Générer les recouvrements pour une période
if (isset($_GET['action']) && $_GET['action'] === 'generate' && isset($_GET['id'])) {
    $id_periode = (int)$_GET['id'];
    
    try {
        $pdo->beginTransaction();
        
        // Récupérer la période
        $stmt = $pdo->prepare("SELECT * FROM periode_recouvrement WHERE id_periode = ?");
        $stmt->execute([$id_periode]);
        $periode = $stmt->fetch();
        
        if (!$periode) {
            throw new Exception("Période non trouvée.");
        }
        
        // Récupérer toutes les inscriptions actives pour l'année scolaire de la période
        $stmt = $pdo->prepare("
            SELECT i.*, e.nom, e.prenom, e.id_eleve
            FROM inscriptions i
            INNER JOIN eleves e ON e.id_eleve = i.id_eleve
            WHERE i.statut != 'annule'
            AND i.id_annee = (SELECT id_annee FROM annees_scolaires WHERE libelle = ? LIMIT 1)
        ");
        $stmt->execute([$periode['annee_scolaire']]);
        $inscriptions = $stmt->fetchAll();
        
        if (empty($inscriptions)) {
            throw new Exception("Aucune inscription trouvée pour cette année scolaire.");
        }
        
        $compteur = 0;
        foreach ($inscriptions as $inscription) {
            // Vérifier si le recouvrement existe déjà
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM recouvrement WHERE id_periode = ? AND id_eleve = ? AND id_inscription = ?");
            $stmt->execute([$id_periode, $inscription['id_eleve'], $inscription['id_inscription']]);
            if ((int)$stmt->fetchColumn() > 0) continue;
            
            // Calculer le montant restant
            $montant_total = (float)$inscription['montant_net'];
            
            // Récupérer les paiements déjà effectués pour cette inscription
            $stmt = $pdo->prepare("SELECT SUM(montant_paye) as total_paye FROM paiements WHERE id_eleve = ?");
            $stmt->execute([$inscription['id_eleve']]);
            $total_paye = (float)$stmt->fetch()['total_paye'] ?? 0;
            
            $montant_restant = max(0, $montant_total - $total_paye);
            $statut = $montant_restant <= 0 ? 'paye' : 'en_attente';
            
            $stmt = $pdo->prepare("
                INSERT INTO recouvrement (id_periode, id_eleve, id_inscription, montant_total, montant_paye, montant_restant, statut)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $id_periode,
                $inscription['id_eleve'],
                $inscription['id_inscription'],
                $montant_total,
                $total_paye,
                $montant_restant,
                $statut
            ]);
            $compteur++;
        }
        
        $pdo->commit();
        $success = "✅ Recouvrements générés avec succès. <strong>$compteur</strong> enregistrements créés.";
        
    } catch (Exception $e) {
        $pdo->rollBack();
        $error = "Erreur lors de la génération : " . $e->getMessage();
    }
}

// Messages
if (isset($_GET['msg'])) {
    if ($_GET['msg'] === 'deleted') $info = "La période a été supprimée.";
    if ($_GET['msg'] === 'toggled') $info = "Le statut de la période a été mis à jour.";
    if ($_GET['msg'] === 'error') $error = "Une erreur est survenue.";
}

// ===== RÉCUPÉRER LES DONNÉES =====
$search_term = trim($_GET['search'] ?? '');
$f_annee = trim($_GET['annee'] ?? '');
$f_statut = isset($_GET['statut']) ? (int)$_GET['statut'] : -1;

$query = "SELECT * FROM periode_recouvrement WHERE 1=1";
$params = [];

if ($search_term !== '') {
    $query .= " AND (libelle LIKE ? OR description LIKE ? OR annee_scolaire LIKE ?)";
    $params[] = "%$search_term%";
    $params[] = "%$search_term%";
    $params[] = "%$search_term%";
}
if ($f_annee !== '') {
    $query .= " AND annee_scolaire = ?";
    $params[] = $f_annee;
}
if ($f_statut !== -1) {
    $query .= " AND actif = ?";
    $params[] = $f_statut;
}

$query .= " ORDER BY date_debut DESC, annee_scolaire DESC";

$stmt = $pdo->prepare($query);
$stmt->execute($params);
$periodes = $stmt->fetchAll();

// Récupérer les années scolaires distinctes
$annees_scolaires = $pdo->query("SELECT DISTINCT annee_scolaire FROM periode_recouvrement ORDER BY annee_scolaire DESC")->fetchAll();

// Statistiques
$total_periodes = count($periodes);
$nb_actives = $pdo->query("SELECT COUNT(*) FROM periode_recouvrement WHERE actif = 1")->fetchColumn();
$nb_inactives = $pdo->query("SELECT COUNT(*) FROM periode_recouvrement WHERE actif = 0")->fetchColumn();

// Récupérer les statistiques de recouvrement
$stats_recouvrement = [];
try {
    $stmt = $pdo->query("
        SELECT 
            COUNT(*) as total,
            SUM(montant_total) as total_montant,
            SUM(montant_paye) as total_paye,
            SUM(montant_restant) as total_restant,
            COUNT(CASE WHEN statut = 'paye' THEN 1 END) as payes,
            COUNT(CASE WHEN statut = 'en_attente' THEN 1 END) as en_attente,
            COUNT(CASE WHEN statut = 'partiel' THEN 1 END) as partiels,
            COUNT(CASE WHEN statut = 'en_retard' THEN 1 END) as en_retard
        FROM recouvrement
    ");
    $stats_recouvrement = $stmt->fetch();
} catch (PDOException $e) {
    $stats_recouvrement = [];
}

// Messages non lus
$stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE id_destinataire = ? AND lu = 0");
$stmt->execute([$user_id]);
$non_lus = (int)$stmt->fetch()['total'];

// Statistiques générales
$total_eleves = (int)$pdo->query("SELECT COUNT(*) as total FROM eleves WHERE statut = 'ACTIF'")->fetch()['total'];
$total_classes = (int)$pdo->query("SELECT COUNT(*) as total FROM classes")->fetch()['total'];
$total_parents = (int)$pdo->query("SELECT COUNT(*) as total FROM parents_tuteurs")->fetch()['total'];

// Données pour l'édition
$edit_periode = null;
$open_modal_on_load = false;
if (isset($_GET['action']) && $_GET['action'] === 'edit' && isset($_GET['id'])) {
    $stmt = $pdo->prepare("SELECT * FROM periode_recouvrement WHERE id_periode = ?");
    $stmt->execute([(int)$_GET['id']]);
    $edit_periode = $stmt->fetch();
    if ($edit_periode) $open_modal_on_load = true;
}

?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Périodes de Recouvrement</title>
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
        body { 
            font-family: 'Inter', 'Segoe UI', sans-serif; 
            background: #F1F5F9; 
            color: var(--text); 
            min-height: 100vh;
            display: flex;
        }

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
            box-shadow: 4px 0 20px rgba(10,26,47,0.3);
            z-index: 100;
        }
        .sidebar .brand {
            font-size: 18px;
            font-weight: 800;
            padding: 0 20px 20px 20px;
            border-bottom: 1px solid rgba(250,204,21,0.2);
            display: flex;
            align-items: center;
            gap: 12px;
        }
        .sidebar .brand img {
            height: 40px;
            width: 40px;
            border-radius: 50%;
            object-fit: cover;
            border: 2px solid var(--gold);
        }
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
            background: rgba(96,165,250,0.1);
            color: var(--blue-light);
            border-left-color: var(--gold);
        }
        .sidebar ul li a i {
            width: 20px;
        }
        .sidebar ul li a .badge {
            background: var(--danger);
            color: white;
            font-size: 10px;
            padding: 1px 8px;
            border-radius: 10px;
            margin-left: auto;
        }
        .logout-btn {
            margin: 20px;
            padding: 10px;
            background: rgba(239,68,68,0.15);
            color: var(--white);
            text-align: center;
            text-decoration: none;
            border-radius: 8px;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            transition: all 0.3s;
            border: 1px solid rgba(239,68,68,0.3);
        }
        .logout-btn:hover {
            background: var(--danger);
        }

        /* ===== MAIN ===== */
        .main {
            margin-left: var(--sidebar-width);
            flex: 1;
            padding: 25px 30px;
        }

        /* ===== TOPBAR ===== */
        .topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 25px;
            background: var(--white);
            padding: 15px 25px;
            border-radius: var(--radius);
            box-shadow: var(--shadow);
            border: 1px solid var(--surface);
            flex-wrap: wrap;
            gap: 10px;
        }
        .topbar h1 {
            font-size: 20px;
            color: var(--primary);
            display: flex;
            align-items: center;
            gap: 12px;
        }
        .topbar h1 i {
            color: var(--gold);
        }
        .topbar .user-info {
            display: flex;
            align-items: center;
            gap: 15px;
        }
        .topbar .user-info .avatar {
            width: 42px;
            height: 42px;
            border-radius: 50%;
            background: var(--secondary);
            color: var(--white);
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 700;
            font-size: 16px;
            border: 2px solid var(--gold);
        }
        .topbar .user-info .name {
            font-weight: 600;
            font-size: 14px;
        }
        .topbar .user-info .role {
            font-size: 12px;
            color: var(--text-light);
        }

        .btn-back {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 8px 16px;
            background: var(--surface);
            color: var(--text);
            border-radius: 8px;
            text-decoration: none;
            font-size: 13px;
            font-weight: 500;
            transition: all 0.3s;
        }
        .btn-back:hover {
            background: #CBD5E1;
        }

        /* ===== ALERTS ===== */
        .alert {
            padding: 14px 20px;
            border-radius: var(--radius);
            margin-bottom: 20px;
            display: flex;
            align-items: center;
            gap: 12px;
        }
        .alert-success {
            background: #D1FAE5;
            color: #065F46;
            border-left: 4px solid var(--success);
        }
        .alert-error {
            background: #FEE2E2;
            color: #991B1B;
            border-left: 4px solid var(--danger);
        }
        .alert-info {
            background: #DBEAFE;
            color: var(--secondary);
            border-left: 4px solid var(--blue-light);
        }
        .alert-warning {
            background: #FEF3C7;
            color: #92400E;
            border-left: 4px solid var(--warning);
        }

        /* ===== STATS ===== */
        .stats-row {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 15px;
            margin-bottom: 25px;
        }
        .stat-card {
            background: var(--white);
            border-radius: var(--radius);
            padding: 18px 20px;
            box-shadow: var(--shadow);
            display: flex;
            align-items: center;
            gap: 15px;
            border: 1px solid var(--surface);
            transition: all 0.3s;
        }
        .stat-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 8px 30px rgba(10,26,47,0.12);
        }
        .stat-card .icon {
            width: 48px;
            height: 48px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 20px;
            color: var(--white);
        }
        .stat-card .value {
            font-size: 22px;
            font-weight: 700;
            color: var(--primary);
        }
        .stat-card .label {
            font-size: 12px;
            color: var(--text-light);
        }

        /* ===== SEARCH ===== */
        .search-bar {
            background: var(--white);
            padding: 18px 22px;
            border-radius: var(--radius);
            margin-bottom: 20px;
            box-shadow: var(--shadow);
            border: 1px solid var(--surface);
        }
        .search-form {
            display: flex;
            gap: 12px;
            align-items: flex-end;
            flex-wrap: wrap;
        }
        .form-group {
            display: flex;
            flex-direction: column;
            gap: 4px;
        }
        .form-group label {
            font-size: 12px;
            font-weight: 600;
            color: var(--secondary);
            text-transform: uppercase;
            letter-spacing: 0.3px;
        }
        .form-group input,
        .form-group select {
            padding: 8px 12px;
            border: 2px solid var(--surface);
            border-radius: 8px;
            font-size: 13px;
            outline: none;
            background: var(--white);
            transition: all 0.3s;
            min-width: 150px;
        }
        .form-group input:focus,
        .form-group select:focus {
            border-color: var(--blue-light);
            box-shadow: 0 0 0 4px rgba(96,165,250,0.1);
        }

        .btn {
            padding: 8px 18px;
            border: none;
            border-radius: 8px;
            cursor: pointer;
            font-weight: 600;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            font-size: 13px;
            transition: all 0.3s;
        }
        .btn:hover {
            transform: translateY(-2px);
            opacity: 0.9;
        }
        .btn-search {
            background: var(--secondary);
            color: var(--white);
        }
        .btn-add {
            background: var(--primary);
            color: var(--white);
            border: 1px solid var(--gold);
        }
        .btn-edit {
            background: var(--secondary);
            color: var(--white);
        }
        .btn-delete {
            background: var(--danger);
            color: var(--white);
        }
        .btn-toggle {
            background: var(--warning);
            color: var(--white);
        }
        .btn-success {
            background: var(--success);
            color: var(--white);
        }
        .btn-reset {
            background: var(--text-light);
            color: var(--white);
        }
        .btn-generate {
            background: #8B5CF6;
            color: var(--white);
        }

        .actions-bar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 15px;
            flex-wrap: wrap;
            gap: 10px;
        }
        .actions-bar h2 {
            font-size: 18px;
            color: var(--primary);
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .actions-bar h2 span {
            font-weight: 400;
            font-size: 14px;
            color: var(--text-light);
        }

        /* ===== TABLE ===== */
        .table-container {
            background: var(--white);
            border-radius: var(--radius);
            box-shadow: var(--shadow);
            overflow: hidden;
            border: 1px solid var(--surface);
        }
        .table-wrapper {
            overflow-x: auto;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13px;
        }
        th {
            background: var(--primary);
            color: var(--white);
            padding: 12px 16px;
            font-size: 11px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            border-bottom: 2px solid var(--gold);
            text-align: left;
            white-space: nowrap;
        }
        td {
            padding: 12px 16px;
            border-bottom: 1px solid var(--surface);
            vertical-align: middle;
        }
        tr:hover {
            background: #F8FAFC;
        }

        .badge-statut {
            padding: 3px 12px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 600;
            text-transform: uppercase;
        }
        .badge-statut.actif {
            background: #D1FAE5;
            color: #065F46;
        }
        .badge-statut.inactif {
            background: #FEE2E2;
            color: #991B1B;
        }

        .actions-cell {
            display: flex;
            gap: 6px;
            flex-wrap: wrap;
        }
        .actions-cell a {
            width: 32px;
            height: 32px;
            border-radius: 6px;
            display: flex;
            align-items: center;
            justify-content: center;
            color: var(--white);
            text-decoration: none;
            font-size: 13px;
            transition: all 0.3s;
        }
        .actions-cell a:hover {
            transform: scale(1.1);
        }
        .actions-cell .btn-generate-small {
            background: #8B5CF6;
            color: white;
            border: none;
            border-radius: 6px;
            padding: 4px 10px;
            font-size: 11px;
            cursor: pointer;
            display: flex;
            align-items: center;
            gap: 4px;
            transition: all 0.3s;
        }
        .actions-cell .btn-generate-small:hover {
            transform: scale(1.05);
            opacity: 0.9;
        }

        .empty-state {
            text-align: center;
            padding: 50px 20px;
            color: var(--text-light);
        }
        .empty-state i {
            font-size: 48px;
            color: var(--blue-light);
            margin-bottom: 15px;
        }

        /* ===== MODAL ===== */
        .modal {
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
        .modal.active {
            display: flex;
        }
        .modal-content {
            background: var(--white);
            border-radius: var(--radius);
            width: 100%;
            max-width: 600px;
            max-height: 90vh;
            overflow-y: auto;
            padding: 28px;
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
        .modal-header h2 i {
            color: var(--gold);
        }
        .modal-close {
            background: none;
            border: none;
            font-size: 24px;
            cursor: pointer;
            color: var(--text-light);
            transition: all 0.3s;
            padding: 0 8px;
        }
        .modal-close:hover {
            color: var(--danger);
            transform: rotate(90deg);
        }

        .form-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 15px;
        }
        .full-width {
            grid-column: span 2;
        }
        .required {
            color: var(--danger);
        }
        .checkbox-group {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 8px 0;
        }
        .checkbox-group input {
            width: 18px;
            height: 18px;
            accent-color: var(--secondary);
            cursor: pointer;
        }
        .checkbox-group label {
            font-size: 14px;
            font-weight: 500;
            color: var(--text);
            cursor: pointer;
        }

        .btn-submit {
            grid-column: span 2;
            padding: 12px;
            background: var(--primary);
            color: var(--white);
            border: none;
            border-radius: 8px;
            font-weight: 700;
            font-size: 16px;
            cursor: pointer;
            margin-top: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            transition: all 0.3s;
            border: 1px solid var(--gold);
        }
        .btn-submit:hover {
            background: var(--secondary);
            transform: translateY(-2px);
            box-shadow: 0 4px 15px rgba(30,58,138,0.3);
        }

        .mobile-menu-btn {
            display: none;
            background: var(--primary);
            color: white;
            border: none;
            padding: 8px 12px;
            border-radius: 8px;
            font-size: 18px;
            cursor: pointer;
        }

        @media (max-width: 768px) {
            .sidebar {
                transform: translateX(-100%);
                position: fixed;
                z-index: 200;
                width: 280px;
            }
            .sidebar.open {
                transform: translateX(0);
            }
            .main {
                margin-left: 0;
                padding: 15px;
            }
            .stats-row {
                grid-template-columns: 1fr 1fr;
            }
            .search-form {
                flex-direction: column;
                align-items: stretch;
            }
            .form-group input,
            .form-group select {
                min-width: 100%;
            }
            .topbar {
                flex-direction: column;
                gap: 10px;
                align-items: flex-start;
            }
            .mobile-menu-btn {
                display: block !important;
            }
            .form-grid {
                grid-template-columns: 1fr;
            }
            .full-width {
                grid-column: span 1;
            }
            .btn-submit {
                grid-column: span 1;
            }
        }
    </style>
</head>
<body>

<!-- ===== SIDEBAR ===== -->
<aside class="sidebar" id="sidebar">
    <div>
        <div class="brand"><img src="de.jpg" alt="Logo"> CSHA</div>
        <ul>
            <li><a href="admin_daf.php"><i class="fas fa-tachometer-alt"></i> Tableau de bord</a></li>
            <li><a href="admin_liste_eleves.php"><i class="fas fa-users"></i> Élèves</a></li>
            <li><a href="admin_inscriptions.php"><i class="fas fa-clipboard-list"></i> Inscriptions</a></li>
            <li><a href="admin_paiements.php"><i class="fas fa-money-bill-wave"></i> Paiements</a></li>
            <li><a href="admin_caisses.php"><i class="fas fa-cash-register"></i> Caisses</a></li>
            <li><a href="admin_rapport_financier.php"><i class="fas fa-chart-pie"></i> Rapport financier</a></li>
            <li><a href="admin_periode_recouvrement.php" class="active"><i class="fas fa-calendar-check"></i> Recouvrement</a></li>
            <li><a href="admin_liste_parents.php"><i class="fas fa-user-friends"></i> Parents</a></li>
        </ul>
    </div>
    <a href="logout.php" class="logout-btn"><i class="fas fa-sign-out-alt"></i> Déconnexion</a>
</aside>

<!-- ===== MAIN ===== -->
<main class="main">

    <!-- ===== TOPBAR ===== -->
    <div class="topbar">
        <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
            <button class="mobile-menu-btn" onclick="toggleSidebar()"><i class="fas fa-bars"></i></button>
            <h1><i class="fas fa-calendar-check"></i> Périodes de Recouvrement</h1>
            <a href="admin_daf.php" class="btn-back"><i class="fas fa-arrow-left"></i> Retour</a>
        </div>
        <div class="user-info">
            <div>
                <div class="name"><?= htmlspecialchars(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? 'Utilisateur')) ?></div>
                <div class="role"><?= htmlspecialchars($role_nom ?? 'Administrateur') ?></div>
            </div>
            <div class="avatar"><?= strtoupper(substr($user['prenom'] ?? 'U', 0, 1)) ?></div>
        </div>
    </div>

    <!-- ===== ALERTS ===== -->
    <?php if (isset($success)): ?><div class="alert alert-success"><i class="fas fa-check-circle"></i> <?= $success ?></div><?php endif; ?>
    <?php if (isset($error)): ?><div class="alert alert-error"><i class="fas fa-exclamation-circle"></i> <?= $error ?></div><?php endif; ?>
    <?php if (isset($info)): ?><div class="alert alert-info"><i class="fas fa-info-circle"></i> <?= $info ?></div><?php endif; ?>

    <!-- ===== STATISTIQUES ===== -->
    <div class="stats-row">
        <div class="stat-card">
            <div class="icon" style="background:#1E3A8A;"><i class="fas fa-calendar-alt"></i></div>
            <div>
                <div class="value"><?= $total_periodes ?></div>
                <div class="label">Total périodes</div>
            </div>
        </div>
        <div class="stat-card">
            <div class="icon" style="background:#22C55E;"><i class="fas fa-check-circle"></i></div>
            <div>
                <div class="value"><?= $nb_actives ?></div>
                <div class="label">Périodes actives</div>
            </div>
        </div>
        <div class="stat-card">
            <div class="icon" style="background:#F59E0B;"><i class="fas fa-user-slash"></i></div>
            <div>
                <div class="value"><?= $nb_inactives ?></div>
                <div class="label">Périodes inactives</div>
            </div>
        </div>
        <div class="stat-card">
            <div class="icon" style="background:#8B5CF6;"><i class="fas fa-file-invoice"></i></div>
            <div>
                <div class="value"><?= number_format($stats_recouvrement['total'] ?? 0, 0, ',', ' ') ?></div>
                <div class="label">Recouvrements générés</div>
            </div>
        </div>
    </div>

    <!-- ===== RECHERCHE ===== -->
    <div class="search-bar">
        <form method="GET" action="admin_periode_recouvrement.php" class="search-form">
            <div class="form-group">
                <label><i class="fas fa-search"></i> Rechercher</label>
                <input type="text" name="search" value="<?= htmlspecialchars($search_term) ?>" placeholder="Libellé, description, année...">
            </div>
            <div class="form-group">
                <label><i class="fas fa-calendar"></i> Année scolaire</label>
                <select name="annee">
                    <option value="">Toutes</option>
                    <?php foreach ($annees_scolaires as $a): ?>
                        <option value="<?= htmlspecialchars($a['annee_scolaire']) ?>" <?= $f_annee === $a['annee_scolaire'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($a['annee_scolaire']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label><i class="fas fa-filter"></i> Statut</label>
                <select name="statut">
                    <option value="-1">Tous</option>
                    <option value="1" <?= $f_statut === 1 ? 'selected' : '' ?>>Actif</option>
                    <option value="0" <?= $f_statut === 0 ? 'selected' : '' ?>>Inactif</option>
                </select>
            </div>
            <button type="submit" class="btn btn-search"><i class="fas fa-search"></i> Filtrer</button>
            <a href="admin_periode_recouvrement.php" class="btn btn-reset"><i class="fas fa-times"></i> Réinitialiser</a>
        </form>
    </div>

    <!-- ===== ACTIONS ===== -->
    <div class="actions-bar">
        <h2><i class="fas fa-list"></i> Liste des périodes <span>(<?= $total_periodes ?>)</span></h2>
        <button type="button" class="btn btn-add" id="openModalBtn">
            <i class="fas fa-plus"></i> Nouvelle période
        </button>
    </div>

    <!-- ===== TABLEAU ===== -->
    <div class="table-container">
        <div class="table-wrapper">
            <?php if (empty($periodes)): ?>
                <div class="empty-state">
                    <i class="fas fa-calendar-times"></i>
                    <h3>Aucune période trouvée</h3>
                    <p>Créez une nouvelle période de recouvrement.</p>
                </div>
            <?php else: ?>
                <table>
                    <thead>
                        <tr>
                            <th>Libellé</th>
                            <th>Année scolaire</th>
                            <th>Date début</th>
                            <th>Date fin</th>
                            <th>Description</th>
                            <th>Statut</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($periodes as $p): ?>
                            <tr>
                                <td><strong style="color:var(--primary);"><?= htmlspecialchars($p['libelle']) ?></strong></td>
                                <td><span class="badge-statut actif"><?= htmlspecialchars($p['annee_scolaire']) ?></span></td>
                                <td><?= date('d/m/Y', strtotime($p['date_debut'])) ?></td>
                                <td><?= date('d/m/Y', strtotime($p['date_fin'])) ?></td>
                                <td><?= htmlspecialchars($p['description'] ?? '-') ?></td>
                                <td>
                                    <span class="badge-statut <?= $p['actif'] ? 'actif' : 'inactif' ?>">
                                        <?= $p['actif'] ? '✅ Actif' : '❌ Inactif' ?>
                                    </span>
                                </td>
                                <td>
                                    <div class="actions-cell">
                                        <a href="admin_periode_recouvrement.php?action=edit&id=<?= $p['id_periode'] ?>" class="btn-edit" title="Modifier">
                                            <i class="fas fa-edit"></i>
                                        </a>
                                        <a href="admin_periode_recouvrement.php?action=toggle&id=<?= $p['id_periode'] ?>" class="btn-toggle" title="<?= $p['actif'] ? 'Désactiver' : 'Activer' ?>" onclick="return confirm('Changer le statut de cette période ?');">
                                            <i class="fas fa-power-off"></i>
                                        </a>
                                        <button class="btn-generate-small" onclick="genererRecouvrement(<?= $p['id_periode'] ?>)" title="Générer les recouvrements">
                                            <i class="fas fa-sync-alt"></i> Générer
                                        </button>
                                        <a href="admin_periode_recouvrement.php?action=delete&id=<?= $p['id_periode'] ?>" class="btn-delete" title="Supprimer" onclick="return confirm('Supprimer cette période ?');">
                                            <i class="fas fa-trash-alt"></i>
                                        </a>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </div>

</main>

<!-- ===== MODAL AJOUT / MODIFICATION ===== -->
<div class="modal <?= $open_modal_on_load ? 'active' : '' ?>" id="periodeModal">
    <div class="modal-content">
        <div class="modal-header">
            <h2><i class="fas <?= $edit_periode ? 'fa-edit' : 'fa-plus-circle' ?>"></i> <?= $edit_periode ? 'Modifier la période' : 'Nouvelle période' ?></h2>
            <button type="button" class="modal-close" id="closeModalBtn">&times;</button>
        </div>

        <form method="POST" action="admin_periode_recouvrement.php">
            <input type="hidden" name="action" value="add_periode">
            <input type="hidden" name="edit_id" value="<?= $edit_periode['id_periode'] ?? 0 ?>">

            <div class="form-grid">
                <div class="form-group full-width">
                    <label><i class="fas fa-tag"></i> Libellé <span class="required">*</span></label>
                    <input type="text" name="libelle" required value="<?= htmlspecialchars($edit_periode['libelle'] ?? '') ?>" placeholder="Ex: Recouvrement 1er trimestre">
                </div>

                <div class="form-group">
                    <label><i class="fas fa-calendar"></i> Date début <span class="required">*</span></label>
                    <input type="date" name="date_debut" required value="<?= htmlspecialchars($edit_periode['date_debut'] ?? '') ?>">
                </div>

                <div class="form-group">
                    <label><i class="fas fa-calendar"></i> Date fin <span class="required">*</span></label>
                    <input type="date" name="date_fin" required value="<?= htmlspecialchars($edit_periode['date_fin'] ?? '') ?>">
                </div>

                <div class="form-group full-width">
                    <label><i class="fas fa-school"></i> Année scolaire <span class="required">*</span></label>
                    <input type="text" name="annee_scolaire" required value="<?= htmlspecialchars($edit_periode['annee_scolaire'] ?? '') ?>" placeholder="Ex: 2024-2025">
                </div>

                <div class="form-group full-width">
                    <label><i class="fas fa-align-left"></i> Description</label>
                    <textarea name="description" rows="3" placeholder="Description de la période..."><?= htmlspecialchars($edit_periode['description'] ?? '') ?></textarea>
                </div>

                <div class="form-group full-width checkbox-group">
                    <input type="checkbox" name="actif" id="actif" value="1" <?= ($edit_periode['actif'] ?? 1) ? 'checked' : '' ?>>
                    <label for="actif">Période active</label>
                </div>

                <button type="submit" class="btn-submit">
                    <i class="fas <?= $edit_periode ? 'fa-save' : 'fa-plus-circle' ?>"></i>
                    <?= $edit_periode ? 'Enregistrer les modifications' : 'Ajouter la période' ?>
                </button>
            </div>
        </form>
    </div>
</div>

<script>
    // ===== TOGGLE SIDEBAR MOBILE =====
    function toggleSidebar() {
        document.getElementById('sidebar').classList.toggle('open');
    }

    document.addEventListener('click', function(e) {
        const sidebar = document.getElementById('sidebar');
        const menuBtn = document.querySelector('.mobile-menu-btn');
        if (window.innerWidth <= 768) {
            if (!sidebar.contains(e.target) && !menuBtn.contains(e.target)) {
                sidebar.classList.remove('open');
            }
        }
    });

    // ===== MODAL =====
    document.addEventListener('DOMContentLoaded', function() {
        const modal = document.getElementById('periodeModal');
        const openBtn = document.getElementById('openModalBtn');
        const closeBtn = document.getElementById('closeModalBtn');

        if (openBtn) {
            openBtn.addEventListener('click', function() {
                modal.classList.add('active');
                if (!modal.querySelector('input[name="edit_id"]').value) {
                    modal.querySelector('form').reset();
                    document.getElementById('actif').checked = true;
                }
            });
        }

        if (closeBtn) {
            closeBtn.addEventListener('click', function() {
                modal.classList.remove('active');
                if (window.location.search.includes('action=edit')) {
                    window.location.href = 'admin_periode_recouvrement.php';
                }
            });
        }

        window.addEventListener('click', function(e) {
            if (e.target === modal) {
                modal.classList.remove('active');
                if (window.location.search.includes('action=edit')) {
                    window.location.href = 'admin_periode_recouvrement.php';
                }
            }
        });

        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                modal.classList.remove('active');
                if (window.location.search.includes('action=edit')) {
                    window.location.href = 'admin_periode_recouvrement.php';
                }
            }
        });
    });

    // ===== GÉNÉRER LES RECOUVREMENTS =====
    function genererRecouvrement(id) {
        if (confirm('Voulez-vous générer les recouvrements pour cette période ? Cette action peut prendre quelques instants.')) {
            window.location.href = 'admin_periode_recouvrement.php?action=generate&id=' + id;
        }
    }
</script>

</body>
</html>