<?php
// admin_familles.php - Gestion des familles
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

// Rôles autorisés
$roles_autorises = ['DAF', 'DG', 'DGA', 'PROMOTEUR', 'DIRECTEUR_ETUDES'];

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

// Détection clé primaire eleves
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM eleves LIKE 'id_eleve'");
    $primary_key_eleve = $stmt->rowCount() > 0 ? 'id_eleve' : 'id';
} catch (PDOException $e) {
    $primary_key_eleve = 'id';
}

// =============================================
// GESTION DES FAMILLES
// =============================================

// Variables
$familles = [];
$enfants_par_famille = [];
$erreur = '';
$success = '';
$action = $_GET['action'] ?? 'liste';
$famille_recherchee = '';
$enfants_existants = [];

// Récupérer les familles avec leurs statistiques
try {
    $stmt = $pdo->query("
        SELECT f.*, 
               (SELECT COUNT(*) FROM eleves WHERE id_famille = f.id_famille) as nb_eleves,
               (SELECT COUNT(*) FROM paiements WHERE id_famille = f.id_famille AND statut = 'valide') as nb_paiements
        FROM familles f
        ORDER BY f.nom_famille
    ");
    $familles = $stmt->fetchAll();
    
    // Récupérer les enfants pour chaque famille
    foreach ($familles as $famille) {
        $stmt_enfants = $pdo->prepare("
            SELECT e.*, c.libelle as classe_libelle 
            FROM eleves e
            LEFT JOIN classes c ON c.id_classe = e.id_classe
            WHERE e.id_famille = ?
            ORDER BY e.nom, e.prenom
        ");
        $stmt_enfants->execute([$famille['id_famille']]);
        $enfants_par_famille[$famille['id_famille']] = $stmt_enfants->fetchAll();
    }
} catch (PDOException $e) {
    $erreur = "Erreur de chargement des familles : " . $e->getMessage();
}

// Traitement du formulaire d'ajout
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajouter'])) {
    $nom_famille = trim($_POST['nom_famille'] ?? '');
    $telephone = trim($_POST['telephone'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $adresse = trim($_POST['adresse'] ?? '');

    if (empty($nom_famille)) {
        $erreur = "Le nom de la famille est obligatoire";
    } else {
        try {
            // Vérifier si la famille existe déjà
            $check = $pdo->prepare("SELECT id_famille FROM familles WHERE nom_famille = ?");
            $check->execute([$nom_famille]);
            $existing = $check->fetch();
            
            if ($existing) {
                // La famille existe déjà
                $famille_recherchee = $nom_famille;
                $success = "La famille existe déjà ! Voici les enfants enregistrés avec ce nom.";
                
                // Récupérer les enfants de cette famille
                $stmt_enfants = $pdo->prepare("
                    SELECT e.*, c.libelle as classe_libelle 
                    FROM eleves e
                    LEFT JOIN classes c ON c.id_classe = e.id_classe
                    WHERE e.id_famille = ?
                    ORDER BY e.nom, e.prenom
                ");
                $stmt_enfants->execute([$existing['id_famille']]);
                $enfants_existants = $stmt_enfants->fetchAll();
                
            } else {
                // Ajouter la nouvelle famille
                $stmt = $pdo->prepare("
                    INSERT INTO familles (nom_famille, telephone, email, adresse)
                    VALUES (?, ?, ?, ?)
                ");
                $stmt->execute([$nom_famille, $telephone, $email, $adresse]);
                $new_id = (int)$pdo->lastInsertId();
                $success = "Famille ajoutée avec succès !";
                
                // Recharger la liste
                $stmt = $pdo->query("
                    SELECT f.*, 
                           (SELECT COUNT(*) FROM eleves WHERE id_famille = f.id_famille) as nb_eleves,
                           (SELECT COUNT(*) FROM paiements WHERE id_famille = f.id_famille AND statut = 'valide') as nb_paiements
                    FROM familles f
                    ORDER BY f.nom_famille
                ");
                $familles = $stmt->fetchAll();
                
                // Récupérer les enfants pour chaque famille
                foreach ($familles as $famille) {
                    $stmt_enfants = $pdo->prepare("
                        SELECT e.*, c.libelle as classe_libelle 
                        FROM eleves e
                        LEFT JOIN classes c ON c.id_classe = e.id_classe
                        WHERE e.id_famille = ?
                        ORDER BY e.nom, e.prenom
                    ");
                    $stmt_enfants->execute([$famille['id_famille']]);
                    $enfants_par_famille[$famille['id_famille']] = $stmt_enfants->fetchAll();
                }
            }
        } catch (PDOException $e) {
            $erreur = "Erreur lors de l'ajout : " . $e->getMessage();
        }
    }
}

// Modification d'une famille
if (isset($_GET['modifier'])) {
    $id = (int)$_GET['modifier'];
    if ($id > 0) {
        try {
            $stmt = $pdo->prepare("SELECT * FROM familles WHERE id_famille = ?");
            $stmt->execute([$id]);
            $famille_a_modifier = $stmt->fetch();
        } catch (PDOException $e) {
            $erreur = "Erreur lors de la récupération de la famille : " . $e->getMessage();
        }
    }
}

// Traitement du formulaire de modification
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['modifier'])) {
    $id_famille = (int)($_POST['id_famille'] ?? 0);
    $nom_famille = trim($_POST['nom_famille'] ?? '');
    $telephone = trim($_POST['telephone'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $adresse = trim($_POST['adresse'] ?? '');

    if (empty($nom_famille) || $id_famille <= 0) {
        $erreur = "Le nom de la famille est obligatoire";
    } else {
        try {
            $stmt = $pdo->prepare("
                UPDATE familles 
                SET nom_famille = ?, telephone = ?, email = ?, adresse = ?
                WHERE id_famille = ?
            ");
            $stmt->execute([$nom_famille, $telephone, $email, $adresse, $id_famille]);
            $success = "Famille modifiée avec succès !";
            
            // Recharger la liste
            $stmt = $pdo->query("
                SELECT f.*, 
                       (SELECT COUNT(*) FROM eleves WHERE id_famille = f.id_famille) as nb_eleves,
                       (SELECT COUNT(*) FROM paiements WHERE id_famille = f.id_famille AND statut = 'valide') as nb_paiements
                FROM familles f
                ORDER BY f.nom_famille
            ");
            $familles = $stmt->fetchAll();
            
            foreach ($familles as $famille) {
                $stmt_enfants = $pdo->prepare("
                    SELECT e.*, c.libelle as classe_libelle 
                    FROM eleves e
                    LEFT JOIN classes c ON c.id_classe = e.id_classe
                    WHERE e.id_famille = ?
                    ORDER BY e.nom, e.prenom
                ");
                $stmt_enfants->execute([$famille['id_famille']]);
                $enfants_par_famille[$famille['id_famille']] = $stmt_enfants->fetchAll();
            }
            
            // Rediriger pour éviter la double soumission
            header('Location: admin_familles.php?msg=updated');
            exit;
        } catch (PDOException $e) {
            $erreur = "Erreur lors de la modification : " . $e->getMessage();
        }
    }
}

// Suppression d'une famille
if (isset($_GET['supprimer'])) {
    $id = (int)$_GET['supprimer'];
    if ($id > 0) {
        try {
            // Vérifier si la famille a des enfants
            $check = $pdo->prepare("SELECT COUNT(*) FROM eleves WHERE id_famille = ?");
            $check->execute([$id]);
            $nb_enfants = (int)$check->fetchColumn();
            
            if ($nb_enfants > 0) {
                $erreur = "Impossible de supprimer cette famille car elle a $nb_enfants enfant(s) associé(s).";
            } else {
                $stmt = $pdo->prepare("DELETE FROM familles WHERE id_famille = ?");
                $stmt->execute([$id]);
                $success = "Famille supprimée avec succès !";
                
                // Recharger la liste
                $stmt = $pdo->query("
                    SELECT f.*, 
                           (SELECT COUNT(*) FROM eleves WHERE id_famille = f.id_famille) as nb_eleves,
                           (SELECT COUNT(*) FROM paiements WHERE id_famille = f.id_famille AND statut = 'valide') as nb_paiements
                    FROM familles f
                    ORDER BY f.nom_famille
                ");
                $familles = $stmt->fetchAll();
                
                foreach ($familles as $famille) {
                    $stmt_enfants = $pdo->prepare("
                        SELECT e.*, c.libelle as classe_libelle 
                        FROM eleves e
                        LEFT JOIN classes c ON c.id_classe = e.id_classe
                        WHERE e.id_famille = ?
                        ORDER BY e.nom, e.prenom
                    ");
                    $stmt_enfants->execute([$famille['id_famille']]);
                    $enfants_par_famille[$famille['id_famille']] = $stmt_enfants->fetchAll();
                }
            }
        } catch (PDOException $e) {
            $erreur = "Erreur lors de la suppression : " . $e->getMessage();
        }
    }
}

// Messages de redirection
if (isset($_GET['msg'])) {
    if ($_GET['msg'] === 'updated') {
        $success = "Famille modifiée avec succès !";
    }
}

// Récupérer une famille pour modification
$famille_a_modifier = null;
if (isset($_GET['modifier'])) {
    $id = (int)$_GET['modifier'];
    if ($id > 0) {
        try {
            $stmt = $pdo->prepare("SELECT * FROM familles WHERE id_famille = ?");
            $stmt->execute([$id]);
            $famille_a_modifier = $stmt->fetch();
        } catch (PDOException $e) {
            $famille_a_modifier = null;
        }
    }
}

// Fonction de formatage
function formatMontant($montant) {
    return number_format($montant, 0, ',', ' ') . ' FCFA';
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
    <title>Gestion des familles - CSHA</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        /* Styles identiques à l'original */
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: #f1f5f9;
            color: #1e293b;
            display: flex;
            min-height: 100vh;
        }

        .sidebar {
            width: 260px;
            background: linear-gradient(180deg, #0f172a 0%, #1a2332 50%, #1e293b 100%);
            color: #ffffff;
            padding: 20px 0;
            position: fixed;
            height: 100vh;
            overflow-y: auto;
            box-shadow: 4px 0 20px rgba(0,0,0,0.1);
            z-index: 100;
        }

        .sidebar-header {
            padding: 0 20px 20px;
            border-bottom: 1px solid rgba(255,255,255,0.1);
            text-align: center;
        }

        .sidebar-header img {
            width: 70px;
            height: 70px;
            border-radius: 50%;
            border: 3px solid #38bdf8;
            padding: 4px;
            background: #ffffff;
            margin-bottom: 10px;
        }

        .sidebar-header h3 {
            font-size: 18px;
            font-weight: 700;
            margin-bottom: 4px;
            color: #38bdf8;
        }

        .sidebar-header p {
            font-size: 12px;
            opacity: 0.7;
        }

        .sidebar-menu {
            list-style: none;
            padding: 20px 0;
        }

        .sidebar-menu li {
            margin: 2px 0;
        }

        .sidebar-menu a {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 12px 24px;
            color: rgba(255,255,255,0.7);
            text-decoration: none;
            font-size: 14px;
            font-weight: 500;
            transition: all 0.3s ease;
            border-left: 3px solid transparent;
        }

        .sidebar-menu a:hover {
            background: rgba(56, 189, 248, 0.1);
            border-left-color: #38bdf8;
            color: #ffffff;
        }

        .sidebar-menu a.active {
            background: rgba(56, 189, 248, 0.15);
            border-left-color: #38bdf8;
            color: #ffffff;
        }

        .sidebar-menu a i {
            width: 20px;
            font-size: 16px;
            color: #38bdf8;
        }

        .menu-section {
            padding: 12px 24px 8px;
            font-size: 11px;
            text-transform: uppercase;
            letter-spacing: 1px;
            opacity: 0.4;
            font-weight: 700;
        }

        .logout-btn {
            margin: 20px;
            display: block;
            padding: 10px;
            background: rgba(239, 68, 68, 0.2);
            color: #f87171;
            text-align: center;
            border-radius: 10px;
            text-decoration: none;
            font-size: 14px;
            transition: all 0.3s ease;
            border: 1px solid rgba(239, 68, 68, 0.2);
        }

        .logout-btn:hover {
            background: rgba(239, 68, 68, 0.4);
            border-color: #ef4444;
        }

        .logout-btn i {
            color: #f87171;
        }

        .main {
            margin-left: 260px;
            flex: 1;
            padding: 20px 30px;
        }

        .topbar {
            background: #ffffff;
            padding: 15px 25px;
            border-radius: 14px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 25px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.04);
        }

        .topbar h1 {
            font-size: 22px;
            color: #0f172a;
            font-weight: 700;
        }

        .topbar h1 i {
            margin-right: 10px;
            color: #38bdf8;
        }

        .topbar-right {
            display: flex;
            align-items: center;
            gap: 20px;
        }

        .search-box {
            position: relative;
        }

        .search-box input {
            padding: 8px 14px 8px 38px;
            border: 2px solid #e2e8f0;
            border-radius: 10px;
            font-size: 14px;
            width: 250px;
            background: #f8fafc;
            transition: all 0.3s ease;
        }

        .search-box input:focus {
            outline: none;
            border-color: #38bdf8;
            box-shadow: 0 0 0 3px rgba(56, 189, 248, 0.1);
        }

        .search-box i {
            position: absolute;
            left: 14px;
            top: 50%;
            transform: translateY(-50%);
            color: #94a3b8;
        }

        .user-info {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 6px 14px;
            background: #f1f5f9;
            border-radius: 50px;
            cursor: pointer;
        }

        .user-info .avatar {
            width: 36px;
            height: 36px;
            background: linear-gradient(135deg, #38bdf8, #0ea5e9);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #ffffff;
            font-weight: 700;
        }

        .user-info .name {
            font-weight: 600;
            font-size: 14px;
            color: #1e293b;
        }

        .user-info .role {
            font-size: 11px;
            color: #64748b;
        }

        .table-container {
            background: #ffffff;
            border-radius: 14px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.04);
            padding: 22px;
            overflow-x: auto;
            margin-bottom: 25px;
        }

        .table-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
            flex-wrap: wrap;
            gap: 10px;
        }

        .table-header h3 {
            font-size: 18px;
            color: #0f172a;
            font-weight: 700;
        }

        .table-header h3 i {
            color: #38bdf8;
            margin-right: 10px;
        }

        .badge-status {
            padding: 4px 12px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 600;
        }

        .badge-success {
            background: #d1fae5;
            color: #065f46;
        }

        .badge-warning {
            background: #fef3c7;
            color: #92400e;
        }

        .badge-danger {
            background: #fee2e2;
            color: #991b1b;
        }

        .badge-info {
            background: #dbeafe;
            color: #1e40af;
        }

        .badge-primary {
            background: #e0f2fe;
            color: #0f172a;
        }

        .btn {
            padding: 8px 16px;
            border: none;
            border-radius: 8px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s ease;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }

        .btn-primary {
            background: linear-gradient(135deg, #38bdf8, #0ea5e9);
            color: #ffffff;
        }

        .btn-primary:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 15px rgba(56, 189, 248, 0.3);
        }

        .btn-success {
            background: linear-gradient(135deg, #0d9488, #0f766e);
            color: #ffffff;
        }

        .btn-success:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 15px rgba(13, 148, 136, 0.3);
        }

        .btn-danger {
            background: linear-gradient(135deg, #ef4444, #dc2626);
            color: #ffffff;
        }

        .btn-danger:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 15px rgba(239, 68, 68, 0.3);
        }

        .btn-warning {
            background: linear-gradient(135deg, #f59e0b, #d97706);
            color: #ffffff;
        }

        .btn-warning:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 15px rgba(245, 158, 11, 0.3);
        }

        .btn-info {
            background: linear-gradient(135deg, #8b5cf6, #7c3aed);
            color: #ffffff;
        }

        .btn-info:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 15px rgba(139, 92, 246, 0.3);
        }

        .btn-sm {
            padding: 4px 10px;
            font-size: 12px;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13px;
        }

        thead th {
            background: #f8fafc;
            padding: 12px 14px;
            text-align: left;
            color: #64748b;
            font-weight: 700;
            font-size: 12px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        tbody td {
            padding: 12px 14px;
            border-bottom: 1px solid #f1f5f9;
            color: #334155;
        }

        tbody tr:hover {
            background: #f8fafc;
        }

        tbody tr:last-child td {
            border-bottom: none;
        }

        .alert {
            padding: 12px 16px;
            border-radius: 10px;
            margin-bottom: 20px;
            font-size: 14px;
        }

        .alert-success {
            background: #d1fae5;
            color: #065f46;
            border: 1px solid #a7f3d0;
        }

        .alert-danger {
            background: #fee2e2;
            color: #991b1b;
            border: 1px solid #fecaca;
        }

        .alert-info {
            background: #dbeafe;
            color: #1e40af;
            border: 1px solid #93c5fd;
        }

        .alert i {
            margin-right: 8px;
        }

        .empty-state {
            text-align: center;
            padding: 40px 20px;
        }

        .empty-state i {
            font-size: 64px;
            color: #cbd5e1;
            margin-bottom: 15px;
        }

        .empty-state h4 {
            color: #64748b;
            font-size: 18px;
            margin-bottom: 8px;
        }

        .empty-state p {
            color: #94a3b8;
            font-size: 14px;
        }

        .modal-overlay {
            display: <?= ($action === 'ajouter' || isset($famille_a_modifier) || $erreur || $success) ? 'flex' : 'none' ?>;
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: rgba(0,0,0,0.5);
            backdrop-filter: blur(4px);
            z-index: 1000;
            align-items: center;
            justify-content: center;
            animation: fadeIn 0.3s ease;
        }

        .modal {
            background: #ffffff;
            border-radius: 16px;
            padding: 30px;
            max-width: 500px;
            width: 95%;
            box-shadow: 0 20px 60px rgba(0,0,0,0.2);
            max-height: 90vh;
            overflow-y: auto;
        }

        .modal h2 {
            color: #0f172a;
            font-size: 20px;
            margin-bottom: 5px;
        }

        .modal .subtitle {
            color: #64748b;
            font-size: 14px;
            margin-bottom: 20px;
        }

        .modal .form-group {
            margin-bottom: 16px;
        }

        .modal .form-group label {
            display: block;
            font-weight: 600;
            color: #0f172a;
            font-size: 14px;
            margin-bottom: 6px;
        }

        .modal .form-group label i {
            color: #38bdf8;
            margin-right: 8px;
        }

        .modal .form-group input,
        .modal .form-group textarea {
            width: 100%;
            padding: 10px 14px;
            border: 2px solid #e2e8f0;
            border-radius: 10px;
            font-size: 14px;
            transition: all 0.3s ease;
            background: #f8fafc;
            color: #0f172a;
        }

        .modal .form-group input:focus,
        .modal .form-group textarea:focus {
            outline: none;
            border-color: #38bdf8;
            box-shadow: 0 0 0 3px rgba(56, 189, 248, 0.1);
        }

        .modal .form-group textarea {
            resize: vertical;
            min-height: 60px;
        }

        .modal .form-actions {
            display: flex;
            gap: 10px;
            margin-top: 20px;
        }

        .modal .form-actions .btn {
            flex: 1;
            justify-content: center;
        }

        /* Styles pour la liste des enfants */
        .enfants-container {
            background: #f8fafc;
            border-radius: 10px;
            padding: 15px;
            margin-top: 15px;
            border: 1px solid #e2e8f0;
        }

        .enfants-container h4 {
            color: #0f172a;
            margin-bottom: 10px;
            font-size: 14px;
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .enfants-container .enfant-item {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 8px 12px;
            background: #ffffff;
            border-radius: 8px;
            margin-bottom: 5px;
            border: 1px solid #e2e8f0;
        }

        .enfants-container .enfant-item:last-child {
            margin-bottom: 0;
        }

        .enfants-container .enfant-item .enfant-info {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .enfants-container .enfant-item .enfant-info .nom {
            font-weight: 600;
            color: #0f172a;
        }

        .enfants-container .enfant-item .enfant-info .classe {
            font-size: 12px;
            color: #64748b;
            background: #e0f2fe;
            padding: 2px 10px;
            border-radius: 12px;
        }

        .enfants-container .enfant-item .enfant-info .matricule {
            font-size: 11px;
            color: #94a3b8;
        }

        .enfant-badge {
            display: inline-block;
            padding: 2px 8px;
            border-radius: 4px;
            font-size: 10px;
            font-weight: 600;
            background: #dbeafe;
            color: #1e40af;
        }

        .sub-table {
            width: 100%;
            margin-top: 10px;
            border-collapse: collapse;
            font-size: 12px;
        }

        .sub-table thead th {
            background: #f1f5f9;
            padding: 8px 12px;
            font-size: 11px;
            color: #64748b;
        }

        .sub-table tbody td {
            padding: 8px 12px;
            border-bottom: 1px solid #e8edf3;
        }

        .sub-table tbody tr:hover {
            background: #f8fafc;
        }

        @keyframes fadeIn {
            from { opacity: 0; transform: scale(0.95); }
            to { opacity: 1; transform: scale(1); }
        }

        .mobile-menu-toggle {
            display: none;
            background: #0f172a;
            color: #fff;
            border: none;
            font-size: 24px;
            padding: 8px 12px;
            border-radius: 8px;
            cursor: pointer;
        }

        @media (max-width: 1024px) {
            .sidebar {
                transform: translateX(-100%);
                width: 280px;
            }
            .sidebar.open {
                transform: translateX(0);
            }
            .main {
                margin-left: 0;
                padding: 15px;
            }
            .search-box input {
                width: 150px;
            }
            .topbar h1 {
                font-size: 18px;
            }
            .mobile-menu-toggle {
                display: block !important;
            }
            .modal {
                margin: 20px;
                max-width: 100%;
            }
        }

        @media (max-width: 480px) {
            .topbar {
                flex-direction: column;
                gap: 10px;
            }
            .topbar-right {
                width: 100%;
                justify-content: space-between;
            }
            .search-box input {
                width: 100%;
            }
            .table-header {
                flex-direction: column;
                align-items: stretch;
            }
            .modal {
                padding: 20px;
            }
            .modal .form-actions {
                flex-direction: column;
            }
        }
    </style>
</head>
<body>

<aside class="sidebar" id="sidebar">
    <div class="sidebar-header">
        <img src="de.jpg" alt="CSHA">
        <h3>CSHA</h3>
        <p>Centre Scolaire Henri Asnath</p>
    </div>

    <div class="menu-section">Principal</div>
    <ul class="sidebar-menu">
        <li><a href="admin_daf.php"><i class="fas fa-tachometer-alt"></i> Tableau de bord</a></li>
        <li><a href="admin_paiements.php"><i class="fas fa-money-bill-wave"></i> Paiements</a></li>
        <li><a href="admin_frais.php"><i class="fas fa-file-invoice-dollar"></i> Frais scolaires</a></li>
        <li><a href="admin_eleves.php"><i class="fas fa-users"></i> Élèves</a></li>
        <li><a href="admin_classes.php"><i class="fas fa-chalkboard"></i> Classes</a></li>
    </ul>

    <div class="menu-section">Finances</div>
    <ul class="sidebar-menu">
        <li><a href="admin_caisses.php"><i class="fas fa-wallet"></i> Caisse</a></li>
        <li><a href="admin_recus.php"><i class="fas fa-receipt"></i> Reçus</a></li>
        <li><a href="admin_familles.php" class="active"><i class="fas fa-users"></i> Familles</a></li>
    </ul>

    <div class="menu-section">Administration</div>
    <ul class="sidebar-menu">
        <li><a href="annees_scolaires.php"><i class="fas fa-calendar-alt"></i> Année scolaire</a></li>
        <li><a href="admin_parametres.php"><i class="fas fa-cog"></i> Paramètres</a></li>
        <li><a href="admin_utilisateurs.php"><i class="fas fa-user-shield"></i> Utilisateurs</a></li>
    </ul>

    <a href="logout.php" class="logout-btn">
        <i class="fas fa-sign-out-alt"></i> Déconnexion
    </a>
</aside>

<main class="main">
    
    <div class="topbar">
        <div style="display:flex;align-items:center;gap:15px;">
            <button class="mobile-menu-toggle" onclick="toggleSidebar()">
                <i class="fas fa-bars"></i>
            </button>
            <h1>
                <i class="fas fa-users"></i> Gestion des familles
            </h1>
        </div>
        <div class="topbar-right">
            <div class="search-box">
                <i class="fas fa-search"></i>
                <input type="text" placeholder="Rechercher une famille..." id="searchInput">
            </div>
            <div class="user-info">
                <div class="avatar"><?= strtoupper(substr($user['prenom'] ?? 'D', 0, 1)) ?></div>
                <div>
                    <div class="name"><?= htmlspecialchars(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? 'Utilisateur')) ?></div>
                    <div class="role"><?= htmlspecialchars($role_nom ?? 'Administrateur') ?></div>
                </div>
            </div>
        </div>
    </div>

    <!-- Messages -->
    <?php if ($success): ?>
    <div class="alert alert-success">
        <i class="fas fa-check-circle"></i> <?= htmlspecialchars($success) ?>
    </div>
    <?php endif; ?>

    <?php if ($erreur): ?>
    <div class="alert alert-danger">
        <i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($erreur) ?>
    </div>
    <?php endif; ?>

    <!-- Affichage des enfants existants si la famille existe déjà -->
    <?php if (isset($enfants_existants) && !empty($enfants_existants)): ?>
    <div class="alert alert-info">
        <i class="fas fa-info-circle"></i> 
        <strong><?= count($enfants_existants) ?> enfant(s)</strong> trouvé(s) avec le nom <strong><?= htmlspecialchars($famille_recherchee) ?></strong> :
    </div>
    <div class="table-container">
        <div class="table-header">
            <h3><i class="fas fa-child"></i> Enfants de la famille <?= htmlspecialchars($famille_recherchee) ?></h3>
        </div>
        <table>
            <thead>
                <tr>
                    <th>Matricule</th>
                    <th>Nom & Prénom</th>
                    <th>Classe</th>
                    <th>Sexe</th>
                    <th>Statut</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($enfants_existants as $enfant): ?>
                <tr>
                    <td><strong><?= htmlspecialchars($enfant['matricule'] ?? '-') ?></strong></td>
                    <td><?= htmlspecialchars($enfant['nom'] ?? '') . ' ' . htmlspecialchars($enfant['prenom'] ?? '') ?></td>
                    <td>
                        <span class="badge-status badge-primary">
                            <?= htmlspecialchars($enfant['classe_libelle'] ?? 'Non assigné') ?>
                        </span>
                    </td>
                    <td><?= ($enfant['sexe'] ?? '') === 'M' ? 'Masculin' : 'Féminin' ?></td>
                    <td>
                        <span class="badge-status <?= ($enfant['statut'] ?? 'ACTIF') === 'ACTIF' ? 'badge-success' : 'badge-danger' ?>">
                            <?= htmlspecialchars($enfant['statut'] ?? 'ACTIF') ?>
                        </span>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>

    <!-- Tableau des familles -->
    <div class="table-container">
        <div class="table-header">
            <h3><i class="fas fa-list"></i> Liste des familles</h3>
            <a href="?action=ajouter" class="btn btn-success">
                <i class="fas fa-plus"></i> Ajouter une famille
            </a>
        </div>

        <?php if (empty($familles)): ?>
        <div class="empty-state">
            <i class="fas fa-users"></i>
            <h4>Aucune famille</h4>
            <p>Commencez par ajouter votre première famille.</p>
            <br>
            <a href="?action=ajouter" class="btn btn-success">
                <i class="fas fa-plus"></i> Ajouter une famille
            </a>
        </div>
        <?php else: ?>
        <table id="famillesTable">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Nom de la famille</th>
                    <th>Téléphone</th>
                    <th>Email</th>
                    <th>Adresse</th>
                    <th>Élèves</th>
                    <th>Paiements</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($familles as $famille): 
                    $enfants = $enfants_par_famille[$famille['id_famille']] ?? [];
                ?>
                <tr>
                    <td><?= $famille['id_famille'] ?></td>
                    <td>
                        <strong><?= htmlspecialchars($famille['nom_famille']) ?></strong>
                        <?php if (!empty($enfants)): ?>
                            <span class="badge-status badge-info" style="font-size:10px;margin-left:5px;">
                                <?= count($enfants) ?> enfant(s)
                            </span>
                        <?php endif; ?>
                    </td>
                    <td><?= htmlspecialchars($famille['telephone'] ?? '-') ?></td>
                    <td><?= htmlspecialchars($famille['email'] ?? '-') ?></td>
                    <td><?= htmlspecialchars($famille['adresse'] ?? '-') ?></td>
                    <td>
                        <span class="badge-status badge-primary">
                            <?= $famille['nb_eleves'] ?? 0 ?>
                        </span>
                        <?php if (!empty($enfants)): ?>
                            <button onclick="toggleEnfants(<?= $famille['id_famille'] ?>)" class="btn btn-info btn-sm" style="margin-left:5px;">
                                <i class="fas fa-eye"></i>
                            </button>
                        <?php endif; ?>
                    </td>
                    <td>
                        <span class="badge-status badge-success">
                            <?= $famille['nb_paiements'] ?? 0 ?>
                        </span>
                    </td>
                    <td>
                        <a href="?modifier=<?= $famille['id_famille'] ?>" class="btn btn-primary btn-sm">
                            <i class="fas fa-edit"></i>
                        </a>
                        <a href="?supprimer=<?= $famille['id_famille'] ?>" class="btn btn-danger btn-sm" onclick="return confirm('Êtes-vous sûr de vouloir supprimer cette famille ?')">
                            <i class="fas fa-trash"></i>
                        </a>
                    </td>
                </tr>
                <!-- Ligne pour afficher les enfants -->
                <tr id="enfants-<?= $famille['id_famille'] ?>" style="display:none;">
                    <td colspan="8">
                        <div class="enfants-container">
                            <h4><i class="fas fa-child"></i> Enfants de la famille <?= htmlspecialchars($famille['nom_famille']) ?></h4>
                            <?php if (empty($enfants)): ?>
                                <p style="color:#94a3b8;font-size:13px;">Aucun enfant enregistré pour cette famille.</p>
                            <?php else: ?>
                                <table class="sub-table">
                                    <thead>
                                        <tr>
                                            <th>Matricule</th>
                                            <th>Nom & Prénom</th>
                                            <th>Classe</th>
                                            <th>Sexe</th>
                                            <th>Statut</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($enfants as $enfant): ?>
                                        <tr>
                                            <td><strong><?= htmlspecialchars($enfant['matricule'] ?? '-') ?></strong></td>
                                            <td><?= htmlspecialchars($enfant['nom'] ?? '') . ' ' . htmlspecialchars($enfant['prenom'] ?? '') ?></td>
                                            <td>
                                                <span class="badge-status badge-primary">
                                                    <?= htmlspecialchars($enfant['classe_libelle'] ?? 'Non assigné') ?>
                                                </span>
                                            </td>
                                            <td><?= ($enfant['sexe'] ?? '') === 'M' ? 'Masculin' : 'Féminin' ?></td>
                                            <td>
                                                <span class="badge-status <?= ($enfant['statut'] ?? 'ACTIF') === 'ACTIF' ? 'badge-success' : 'badge-danger' ?>">
                                                    <?= htmlspecialchars($enfant['statut'] ?? 'ACTIF') ?>
                                                </span>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>

    <!-- Modal d'ajout -->
    <div class="modal-overlay" id="modalAjout" style="<?= ($action === 'ajouter' && !isset($famille_a_modifier)) ? 'display:flex;' : 'display:none;' ?>">
        <div class="modal">
            <h2><i class="fas fa-user-plus" style="color:#38bdf8;"></i> Ajouter une famille</h2>
            <p class="subtitle">Remplissez les informations ci-dessous pour ajouter une nouvelle famille.</p>
            <p class="subtitle" style="color:#f59e0b;font-size:12px;">
                <i class="fas fa-info-circle"></i> Si une famille avec le même nom existe déjà, la liste des enfants s'affichera.
            </p>
            
            <form method="POST" action="">
                <div class="form-group">
                    <label><i class="fas fa-user"></i> Nom de la famille <span style="color:red;">*</span></label>
                    <input type="text" name="nom_famille" placeholder="Ex: Famille Diallo" required>
                </div>

                <div class="form-group">
                    <label><i class="fas fa-phone"></i> Téléphone</label>
                    <input type="text" name="telephone" placeholder="Ex: 771234567">
                </div>

                <div class="form-group">
                    <label><i class="fas fa-envelope"></i> Email</label>
                    <input type="email" name="email" placeholder="Ex: famille@email.com">
                </div>

                <div class="form-group">
                    <label><i class="fas fa-map-marker-alt"></i> Adresse</label>
                    <textarea name="adresse" placeholder="Adresse complète de la famille"></textarea>
                </div>

                <div class="form-actions">
                    <button type="submit" name="ajouter" class="btn btn-success">
                        <i class="fas fa-save"></i> Enregistrer
                    </button>
                    <a href="?" class="btn btn-danger">
                        <i class="fas fa-times"></i> Annuler
                    </a>
                </div>
            </form>
        </div>
    </div>

    <!-- Modal de modification -->
    <?php if (isset($famille_a_modifier)): ?>
    <div class="modal-overlay" style="display:flex;">
        <div class="modal">
            <h2><i class="fas fa-edit" style="color:#38bdf8;"></i> Modifier la famille</h2>
            <p class="subtitle">Modifiez les informations de la famille.</p>
            
            <form method="POST" action="">
                <input type="hidden" name="id_famille" value="<?= $famille_a_modifier['id_famille'] ?>">
                <div class="form-group">
                    <label><i class="fas fa-user"></i> Nom de la famille <span style="color:red;">*</span></label>
                    <input type="text" name="nom_famille" value="<?= htmlspecialchars($famille_a_modifier['nom_famille'] ?? '') ?>" required>
                </div>

                <div class="form-group">
                    <label><i class="fas fa-phone"></i> Téléphone</label>
                    <input type="text" name="telephone" value="<?= htmlspecialchars($famille_a_modifier['telephone'] ?? '') ?>">
                </div>

                <div class="form-group">
                    <label><i class="fas fa-envelope"></i> Email</label>
                    <input type="email" name="email" value="<?= htmlspecialchars($famille_a_modifier['email'] ?? '') ?>">
                </div>

                <div class="form-group">
                    <label><i class="fas fa-map-marker-alt"></i> Adresse</label>
                    <textarea name="adresse"><?= htmlspecialchars($famille_a_modifier['adresse'] ?? '') ?></textarea>
                </div>

                <div class="form-actions">
                    <button type="submit" name="modifier" class="btn btn-success">
                        <i class="fas fa-save"></i> Enregistrer
                    </button>
                    <a href="?" class="btn btn-danger">
                        <i class="fas fa-times"></i> Annuler
                    </a>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

</main>

<script>
    function toggleSidebar() {
        document.getElementById('sidebar').classList.toggle('open');
    }

    // Fonction pour afficher/masquer les enfants
    function toggleEnfants(familleId) {
        const row = document.getElementById('enfants-' + familleId);
        if (row) {
            if (row.style.display === 'none') {
                row.style.display = 'table-row';
            } else {
                row.style.display = 'none';
            }
        }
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

    // Recherche
    document.getElementById('searchInput').addEventListener('keyup', function() {
        const filter = this.value.toLowerCase();
        const rows = document.querySelectorAll('#famillesTable tbody tr');
        rows.forEach((row, index) => {
            // Ignorer les lignes d'enfants
            if (row.id && row.id.startsWith('enfants-')) {
                return;
            }
            const text = row.textContent.toLowerCase();
            const shouldShow = text.includes(filter);
            row.style.display = shouldShow ? '' : 'none';
            
            // Cacher la ligne des enfants associée si la famille est cachée
            if (!shouldShow) {
                const nextRow = rows[index + 1];
                if (nextRow && nextRow.id && nextRow.id.startsWith('enfants-')) {
                    nextRow.style.display = 'none';
                }
            }
        });
    });

    // Fermer la modale avec Escape
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') {
            const modalAjout = document.getElementById('modalAjout');
            if (modalAjout && modalAjout.style.display === 'flex') {
                window.location.href = '?';
            }
        }
    });

    console.log('%c🏫 CSHA - Gestion des familles v2.0', 'font-size: 20px; font-weight: bold; color: #38bdf8;');
</script>

</body>
</html>