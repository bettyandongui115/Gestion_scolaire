<?php
// admin_daf.php - Dashboard DAF (Directeur des Affaires Financières et Administratives)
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

$roles_financiers = ['DAF', 'DG', 'DGA', 'PROMOTEUR'];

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

if(!in_array($role_nom, $roles_financiers)) {
    header('Location: acces_refuse.php');
    exit;
}

if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ? LIMIT 1");
} else {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ? AND actif = 1 LIMIT 1");
}
$stmt->execute([$user_id]);
$user = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

// =============================================
// DÉTECTION DE LA COLONNE D'ANNÉE ACTIVE
// =============================================
$has_active = false;
$has_statut = false;
$annee_active = null;
$annee_active_id = null;

try {
    $stmt = $pdo->query("SHOW COLUMNS FROM annees_scolaires LIKE 'active'");
    $has_active = $stmt->rowCount() > 0;
    
    $stmt = $pdo->query("SHOW COLUMNS FROM annees_scolaires LIKE 'statut'");
    $has_statut = $stmt->rowCount() > 0;
    
    if ($has_active) {
        $stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1 LIMIT 1");
        $annee_active = $stmt->fetch();
    } elseif ($has_statut) {
        $stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE statut = 'active' LIMIT 1");
        $annee_active = $stmt->fetch();
    } else {
        $stmt = $pdo->query("SELECT * FROM annees_scolaires LIMIT 1");
        $annee_active = $stmt->fetch();
    }
    
    if ($annee_active) {
        $annee_active_id = $annee_active['id_annee'];
    }
} catch (PDOException $e) {}

// =============================================
// TRAITEMENT DES ACTIONS (AJAX)
// =============================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json');
    $response = ['success' => false, 'message' => 'Action non reconnue'];
    
    try {
        $action = $_POST['action'];
        
        if ($action === 'update_salaire_enseignant' && isset($_POST['id_enseignant'], $_POST['salaire_base'])) {
            $id = (int)$_POST['id_enseignant'];
            $salaire = (float)$_POST['salaire_base'];
            
            $stmt = $pdo->prepare("UPDATE enseignants SET salaire_base = ? WHERE id_enseignant = ? AND actif = 1");
            $result = $stmt->execute([$salaire, $id]);
            $response = $result ? ['success' => true, 'message' => 'Salaire mis à jour avec succès'] : ['success' => false, 'message' => 'Erreur lors de la mise à jour'];
        }
        elseif ($action === 'update_salaire_personnel' && isset($_POST['id_personnel'], $_POST['salaire_base'])) {
            $id = (int)$_POST['id_personnel'];
            $salaire = (float)$_POST['salaire_base'];
            
            $stmt = $pdo->prepare("UPDATE personnel_administratif SET salaire_base = ? WHERE id_personnel = ? AND actif = 1");
            $result = $stmt->execute([$salaire, $id]);
            $response = $result ? ['success' => true, 'message' => 'Salaire mis à jour avec succès'] : ['success' => false, 'message' => 'Erreur lors de la mise à jour'];
        }
        elseif ($action === 'update_frais_eleve' && isset($_POST['id_eleve'], $_POST['montant_frais'])) {
            $id = (int)$_POST['id_eleve'];
            $montant = (float)$_POST['montant_frais'];
            
            $stmt = $pdo->prepare("
                SELECT c.id_classe 
                FROM inscriptions i
                JOIN classes c ON c.id_classe = i.id_classe
                WHERE i.id_eleve = ?
                ORDER BY i.id_inscription DESC
                LIMIT 1
            ");
            $stmt->execute([$id]);
            $classe = $stmt->fetch();
            
            if ($classe) {
                $stmt = $pdo->prepare("UPDATE classes SET frais_scolaire = ? WHERE id_classe = ?");
                $result = $stmt->execute([$montant, $classe['id_classe']]);
                $response = $result ? ['success' => true, 'message' => 'Frais de scolarité mis à jour avec succès'] : ['success' => false, 'message' => 'Erreur lors de la mise à jour'];
            } else {
                $response = ['success' => false, 'message' => 'Aucune classe trouvée pour cet élève'];
            }
        }
        elseif ($action === 'update_statut_paiement' && isset($_POST['id_eleve'], $_POST['statut'])) {
            $id = (int)$_POST['id_eleve'];
            $statut = $_POST['statut'];
            $statuts_valides = ['valide', 'impaye', 'partiel'];
            
            if (!in_array($statut, $statuts_valides)) {
                throw new Exception('Statut invalide');
            }
            
            $stmt = $pdo->prepare("UPDATE paiements SET statut = ? WHERE id_eleve = ? AND statut != 'valide' ORDER BY date_paiement DESC LIMIT 1");
            $result = $stmt->execute([$statut, $id]);
            $response = $result ? ['success' => true, 'message' => 'Statut de paiement mis à jour avec succès'] : ['success' => false, 'message' => 'Erreur lors de la mise à jour'];
        }
        
    } catch (Exception $e) {
        $response = ['success' => false, 'message' => $e->getMessage()];
    }
    
    echo json_encode($response);
    exit;
}

// =============================================
// RÉCUPÉRATION DE TOUTES LES DONNÉES
// =============================================

$stats = [
    'total_collecte' => 0,
    'objectif_annuel' => 0,
    'en_attente' => 0,
    'total_eleves' => 0,
    'eleves_regle' => 0,
    'eleves_retard' => 0,
    'total_enseignants' => 0,
    'total_personnel' => 0,
    'masse_salariale' => 0,
    'charges_fixes' => 0,
    'total_paiements' => 0,
    'total_classes' => 0,
    'total_depenses' => 0,
    'depenses_en_attente' => 0,
    'depenses_validees' => 0,
    'depenses_payees' => 0
];

$derniers_paiements = [];
$top_retards = [];
$classes = [];
$mois = ['Jan', 'Fév', 'Mar', 'Avr', 'Mai', 'Jun', 'Jul', 'Aoû', 'Sep', 'Oct', 'Nov', 'Déc'];
$recettes = array_fill(0, 12, 0);
$repartition_frais = [];
$taux_recouvrement = 0;
$liste_eleves = [];
$liste_enseignants = [];
$liste_personnel = [];
$statistiques_paiements = [];

try {
    $stmt = $pdo->query("SELECT COALESCE(SUM(montant_paye), 0) as total FROM paiements WHERE statut = 'valide'");
    $stats['total_collecte'] = (float)$stmt->fetch()['total'];
    
    $stmt = $pdo->query("SELECT COUNT(*) as total FROM eleves WHERE statut = 'ACTIF'");
    $stats['total_eleves'] = (int)$stmt->fetch()['total'];
    
    $stmt = $pdo->query("SELECT COUNT(*) as total FROM paiements WHERE statut = 'valide'");
    $stats['total_paiements'] = (int)$stmt->fetch()['total'];
    
    $stmt = $pdo->query("SELECT COUNT(*) as total FROM classes");
    $stats['total_classes'] = (int)$stmt->fetch()['total'];
    
    if ($annee_active_id) {
        $stmt = $pdo->prepare("
            SELECT COALESCE(SUM(c.frais_scolaire), 0) AS total
            FROM inscriptions i
            INNER JOIN classes c ON c.id_classe = i.id_classe
            WHERE i.id_annee = ?
        ");
        $stmt->execute([$annee_active_id]);
    } else {
        $stmt = $pdo->query("
            SELECT COALESCE(SUM(c.frais_scolaire), 0) AS total
            FROM inscriptions i
            INNER JOIN classes c ON c.id_classe = i.id_classe
        ");
    }
    $stats['objectif_annuel'] = (float)$stmt->fetch()['total'];
    
    $stmt = $pdo->query("
        SELECT COALESCE(SUM(montant_total - montant_paye), 0) as total 
        FROM paiements 
        WHERE statut = 'partiel'
    ");
    $stats['en_attente'] = (float)$stmt->fetch()['total'];
    
    $stmt = $pdo->query("SELECT COUNT(DISTINCT id_eleve) as total FROM paiements WHERE statut = 'valide'");
    $stats['eleves_regle'] = (int)$stmt->fetch()['total'];
    
    $stmt = $pdo->query("SELECT COUNT(DISTINCT id_eleve) as total FROM paiements WHERE statut = 'impaye'");
    $stats['eleves_retard'] = (int)$stmt->fetch()['total'];
    
    $stmt = $pdo->query("SELECT COUNT(*) as total FROM enseignants WHERE actif = 1");
    $stats['total_enseignants'] = (int)$stmt->fetch()['total'];
    
    $stmt = $pdo->query("SELECT COUNT(*) as total FROM personnel_administratif WHERE actif = 1");
    $stats['total_personnel'] = (int)$stmt->fetch()['total'];
    
    $stmt = $pdo->query("SELECT COALESCE(SUM(salaire_base), 0) as total FROM enseignants WHERE actif = 1");
    $masse_enseignants = (float)$stmt->fetch()['total'];
    
    $stmt = $pdo->query("SELECT COALESCE(SUM(salaire_base), 0) as total FROM personnel_administratif WHERE actif = 1");
    $masse_personnel = (float)$stmt->fetch()['total'];
    $stats['masse_salariale'] = $masse_enseignants + $masse_personnel;
    $stats['charges_fixes'] = $stats['masse_salariale'] * 0.15;
    
    // Dépenses
    try {
        $stmt = $pdo->query("SELECT COALESCE(SUM(montant), 0) as total FROM depenses");
        $stats['total_depenses'] = (float)$stmt->fetch()['total'];
        
        $stmt = $pdo->query("SELECT COALESCE(SUM(montant), 0) as total FROM depenses WHERE statut = 'en_attente'");
        $stats['depenses_en_attente'] = (float)$stmt->fetch()['total'];
        
        $stmt = $pdo->query("SELECT COALESCE(SUM(montant), 0) as total FROM depenses WHERE statut = 'valide'");
        $stats['depenses_validees'] = (float)$stmt->fetch()['total'];
        
        $stmt = $pdo->query("SELECT COALESCE(SUM(montant), 0) as total FROM depenses WHERE statut = 'paye'");
        $stats['depenses_payees'] = (float)$stmt->fetch()['total'];
    } catch(PDOException $e) {
        // Table depenses might not exist yet
        $stats['total_depenses'] = 0;
        $stats['depenses_en_attente'] = 0;
        $stats['depenses_validees'] = 0;
        $stats['depenses_payees'] = 0;
    }
    
    $stmt = $pdo->query("
        SELECT p.*, e.nom, e.prenom, e.matricule, tf.libelle as type_frais,
               CONCAT(e.prenom, ' ', e.nom) as eleve_nom
        FROM paiements p
        JOIN eleves e ON p.id_eleve = e.id_eleve
        LEFT JOIN types_frais tf ON p.id_type_frais = tf.id_type_frais
        WHERE p.statut = 'valide'
        ORDER BY p.date_paiement DESC 
        LIMIT 10
    ");
    $derniers_paiements = $stmt->fetchAll();
    
    $stmt = $pdo->query("
        SELECT e.id_eleve, e.nom, e.prenom, e.matricule,
               CONCAT(e.prenom, ' ', e.nom) as eleve_nom,
               COALESCE(SUM(p.montant_total - p.montant_paye), 0) as montant_du,
               COUNT(p.id_paiement) as nb_impayes
        FROM eleves e
        JOIN paiements p ON p.id_eleve = e.id_eleve
        WHERE p.statut = 'impaye'
        GROUP BY e.id_eleve
        ORDER BY montant_du DESC
        LIMIT 5
    ");
    $top_retards = $stmt->fetchAll();
    
    if ($annee_active_id) {
        $stmt = $pdo->prepare("
            SELECT 
                c.libelle as classe,
                c.id_classe,
                c.frais_scolaire,
                COUNT(DISTINCT i.id_eleve) as nb_eleves,
                COALESCE(SUM(p.montant_paye), 0) as total_paye
            FROM classes c
            LEFT JOIN inscriptions i ON i.id_classe = c.id_classe AND i.id_annee = ?
            LEFT JOIN paiements p ON p.id_eleve = i.id_eleve AND p.statut = 'valide'
            WHERE c.id_annee = ?
            GROUP BY c.id_classe
            ORDER BY c.libelle
        ");
        $stmt->execute([$annee_active_id, $annee_active_id]);
    } else {
        $stmt = $pdo->query("
            SELECT 
                c.libelle as classe,
                c.id_classe,
                c.frais_scolaire,
                COUNT(DISTINCT i.id_eleve) as nb_eleves,
                COALESCE(SUM(p.montant_paye), 0) as total_paye
            FROM classes c
            LEFT JOIN inscriptions i ON i.id_classe = c.id_classe
            LEFT JOIN paiements p ON p.id_eleve = i.id_eleve AND p.statut = 'valide'
            GROUP BY c.id_classe
            ORDER BY c.libelle
        ");
    }
    $classes = $stmt->fetchAll();
    
    $stmt = $pdo->query("
        SELECT MONTH(date_paiement) as mois, 
               COALESCE(SUM(montant_paye), 0) as total
        FROM paiements 
        WHERE statut = 'valide' 
        AND YEAR(date_paiement) = YEAR(CURRENT_DATE())
        GROUP BY MONTH(date_paiement)
        ORDER BY mois
    ");
    $recettes_mensuelles = $stmt->fetchAll();
    foreach ($recettes_mensuelles as $r) {
        $recettes[$r['mois'] - 1] = (float)$r['total'];
    }
    
    $stmt = $pdo->query("
        SELECT tf.libelle as label, 
               COALESCE(SUM(p.montant_paye), 0) as total,
               COUNT(p.id_paiement) as nb_paiements
        FROM paiements p
        JOIN types_frais tf ON p.id_type_frais = tf.id_type_frais
        WHERE p.statut = 'valide'
        GROUP BY tf.id_type_frais
        ORDER BY total DESC
    ");
    $repartition_data = $stmt->fetchAll();
    
    $couleurs = ['#1E3A8A', '#60A5FA', '#FACC15', '#22C55E', '#EF4444', '#8B5CF6', '#EC4899'];
    foreach ($repartition_data as $index => $item) {
        if ($item['total'] > 0) {
            $repartition_frais[] = [
                'label' => $item['label'],
                'valeur' => (float)$item['total'],
                'nb_paiements' => (int)$item['nb_paiements'],
                'couleur' => $couleurs[$index % count($couleurs)]
            ];
        }
    }
    
    $stmt = $pdo->query("
        SELECT 
            COUNT(*) as total_paiements,
            COALESCE(SUM(montant_paye), 0) as total_montant,
            statut
        FROM paiements
        GROUP BY statut
    ");
    $statistiques_paiements = $stmt->fetchAll();
    
    $taux_recouvrement = $stats['objectif_annuel'] > 0 
        ? round(($stats['total_collecte'] / $stats['objectif_annuel']) * 100, 1) 
        : 0;
    
    $stmt = $pdo->query("
        SELECT e.*, 
               COALESCE(SUM(CASE WHEN p.statut = 'valide' THEN p.montant_paye ELSE 0 END), 0) as total_percu
        FROM enseignants e
        LEFT JOIN paiements p ON p.id_enseignant = e.id_enseignant
        WHERE e.actif = 1
        GROUP BY e.id_enseignant
        ORDER BY e.nom, e.prenom
    ");
    $liste_enseignants = $stmt->fetchAll();
    
    $stmt = $pdo->query("
        SELECT p.*, r.nom_role as role,
               COALESCE(SUM(CASE WHEN p2.statut = 'valide' THEN p2.montant_paye ELSE 0 END), 0) as total_percu
        FROM personnel_administratif p
        LEFT JOIN roles r ON r.id_role = p.id_role
        LEFT JOIN paiements p2 ON p2.id_personnel = p.id_personnel
        WHERE p.actif = 1
        GROUP BY p.id_personnel
        ORDER BY p.nom, p.prenom
    ");
    $liste_personnel = $stmt->fetchAll();
    
    $stmt = $pdo->query("
        SELECT 
            e.id_eleve,
            e.matricule,
            e.nom,
            e.prenom,
            e.statut as eleve_statut,
            c.libelle as classe,
            c.id_classe as classe_id,
            c.frais_scolaire,
            n.libelle as niveau,
            COALESCE(SUM(p.montant_paye), 0) as total_paye,
            (SELECT COUNT(*) FROM paiements WHERE id_eleve = e.id_eleve AND statut = 'valide') as nb_paiements,
            (SELECT statut FROM paiements WHERE id_eleve = e.id_eleve ORDER BY date_paiement DESC LIMIT 1) as dernier_statut,
            (SELECT COALESCE(SUM(montant_total - montant_paye), 0) FROM paiements WHERE id_eleve = e.id_eleve AND statut = 'impaye') as montant_du
        FROM eleves e
        LEFT JOIN inscriptions i ON i.id_eleve = e.id_eleve
        LEFT JOIN classes c ON c.id_classe = i.id_classe
        LEFT JOIN niveaux n ON n.id_niveau = c.id_niveau
        LEFT JOIN paiements p ON p.id_eleve = e.id_eleve AND p.statut = 'valide'
        WHERE e.statut = 'ACTIF'
        GROUP BY e.id_eleve
        ORDER BY e.nom, e.prenom
    ");
    $liste_eleves = $stmt->fetchAll();
    
    if (empty($liste_eleves)) {
        $check_eleves = $pdo->query("SELECT COUNT(*) as total FROM eleves WHERE statut = 'ACTIF'")->fetch();
        if ($check_eleves['total'] > 0) {
            $info_message = "Des élèves existent mais n'ont pas d'inscription.";
        } else {
            $info_message = "Aucun élève actif trouvé.";
        }
    }
    
} catch (PDOException $e) {
    error_log("Erreur admin_daf.php: " . $e->getMessage());
}

// ===== NOUVEAU : ENVOI DE RAPPORTS AU COMPTABLE =====
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'envoyer_rapport_comptable') {
    try {
        $titre = trim($_POST['titre'] ?? '');
        $contenu = trim($_POST['contenu'] ?? '');
        $type_rapport = $_POST['type_rapport'] ?? 'financier';
        
        if (!empty($titre) && !empty($contenu)) {
            $stmt = $pdo->prepare("
                INSERT INTO rapports_gestionnaire (id_utilisateur, titre, contenu, type_rapport, date_creation, lu)
                VALUES (?, ?, ?, ?, NOW(), 0)
            ");
            $stmt->execute([$user_id, $titre, $contenu, $type_rapport]);
            $success = "Rapport envoyé au comptable avec succès.";
        } else {
            $error = "Le titre et le contenu sont obligatoires.";
        }
    } catch (PDOException $e) {
        $error = "Erreur lors de l'envoi du rapport : " . $e->getMessage();
    }
}

// ===== RAPPORTS DÉJÀ ENVOYÉS =====
$rapports_envoyes = [];
try {
    $stmt = $pdo->query("
        SELECT 
            r.*,
            CONCAT(u.nom, ' ', u.prenom) as envoye_par,
            CASE WHEN r.lu = 1 THEN 'Lu' ELSE 'Non lu' END as statut_lecture
        FROM rapports_gestionnaire r
        LEFT JOIN utilisateurs u ON u.id_utilisateur = r.id_utilisateur
        WHERE r.id_utilisateur = ? OR r.type_rapport = 'daf'
        ORDER BY r.date_creation DESC
        LIMIT 20
    ");
    $stmt->execute([$user_id]);
    $rapports_envoyes = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log("Erreur récupération rapports envoyés: " . $e->getMessage());
}

function formatMontant(float $montant): string {
    return number_format($montant, 0, ',', ' ') . ' FCFA';
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tableau de bord DAF - Centre Scolaire Henri Asnath</title>

    <!-- ===== BOOTSTRAP 5 ===== -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <!-- ===== FONT AWESOME ===== -->
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">

    <!-- ===== GOOGLE FONTS ===== -->
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

    <!-- ===== CHART.JS ===== -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>

    <style>
        .fw-black { font-weight: 900 !important; }
        .min-w-0  { min-width: 0 !important; }

        @media (min-width: 992px) { main { margin-left: 260px !important; } }

        .salaire-input {
            width: 110px;
            padding: 6px 10px;
            border: 2px solid #E2E8F0;
            border-radius: 8px;
            font-size: 0.8rem;
            font-weight: 600;
            background: #F8FAFC;
            transition: all 0.2s;
        }
        .salaire-input:focus {
            border-color: #D4AF37;
            background: white;
            outline: none;
        }
        .salaire-input.edited {
            border-color: #F59E0B;
            background: #FFFBEB;
        }

        .scrollable-table {
            max-height: 450px;
            overflow-y: auto;
        }
        .scrollable-table thead th {
            position: sticky;
            top: 0;
            background: #F8FAFC;
            z-index: 1;
        }

        .toast-custom {
            position: fixed;
            bottom: 20px;
            right: 20px;
            padding: 14px 22px;
            border-radius: 12px;
            font-weight: 600;
            z-index: 9999;
            transform: translateY(120px);
            opacity: 0;
            transition: all 0.4s ease;
            box-shadow: 0 10px 30px rgba(0,0,0,0.15);
            color: white;
        }
        .toast-custom.show { transform: translateY(0); opacity: 1; }
        .toast-custom.success { background: linear-gradient(135deg, #10B981 0%, #059669 100%); }
        .toast-custom.error { background: linear-gradient(135deg, #EF4444 0%, #DC2626 100%); }
    </style>
</head>
<body style="font-family: 'Inter', sans-serif; background: #F1F5F9; color: #1e293b;">

<div class="d-flex" style="min-height: 100vh;">

    <!-- ============================================================ -->
    <!-- ===== SIDEBAR MOBILE ===== -->
    <!-- ============================================================ -->
    <div class="offcanvas offcanvas-start text-white d-lg-none" tabindex="-1" id="sidebarMobile"
         style="background: linear-gradient(180deg, #0A2540 0%, #051A2E 100%); width: 280px;">
        <div class="offcanvas-header border-bottom border-white border-opacity-10">
            <div class="d-flex align-items-center gap-2">
                <div class="d-flex align-items-center justify-content-center rounded-3"
                     style="width: 40px; height: 40px; background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%);">
                    <i class="fas fa-graduation-cap" style="color: #0A2540;"></i>
                </div>
                <div class="lh-1">
                    <span class="d-block fw-bold text-white" style="font-family: 'Playfair Display', serif; font-size: 1rem;">Henri Asnath</span>
                    <span class="d-block text-uppercase fw-bold" style="color: #D4AF37; font-size: 0.55rem; letter-spacing: 0.2em;">Centre Scolaire</span>
                </div>
            </div>
            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="offcanvas"></button>
        </div>
        <div class="offcanvas-body p-0">
            <div class="p-3">
                <p class="text-uppercase fw-bold mb-2 px-2 mt-2"
                   style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Principal</p>
                <a href="admin_daf.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-tachometer-alt" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
                <a href="admin_inscriptions.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-clipboard-list" style="width: 20px; text-align: center;"></i> Inscriptions</a>
                <a href="admin_paiements.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-money-bill-wave" style="width: 20px; text-align: center;"></i> Paiements</a>
                <a href="admin_liste_eleves.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-list" style="width: 20px; text-align: center;"></i> Liste des élèves</a>
                <a href="admin_frais.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-tags" style="width: 20px; text-align: center;"></i> Frais</a>
                <a href="admin_parents.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-users" style="width: 20px; text-align: center;"></i> Liste des parents</a>
                <a href="liste_enseignants.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-chalkboard-teacher" style="width: 20px; text-align: center;"></i> Enseignants</a>
                <a href="admin_liste_personnels.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-user-tie" style="width: 20px; text-align: center;"></i> Personnel</a>
                <a href="admin_depenses.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-file-invoice-dollar" style="width: 20px; text-align: center;"></i> Dépenses</a>
                <p class="text-uppercase fw-bold mb-2 px-2 mt-4" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Finances</p>
                <a href="daf_rapports_recus.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-inbox" style="width: 20px; text-align: center;"></i> Rapports reçus</a>
                <a href="admin_impayes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-exclamation-circle" style="width: 20px; text-align: center;"></i> Impayés</a>
                <a href="admin_caisses.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-wallet" style="width: 20px; text-align: center;"></i> Caisse</a>
                <a href="admin_salaire.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-money-check-alt" style="width: 20px; text-align: center;"></i> Salaires</a>
                <a href="daf_paiements_salaires.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-hand-holding-usd" style="width: 20px; text-align: center;"></i> Paiements salaires</a>
                <a href="admin_messagerie.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-envelope" style="width: 20px; text-align: center;"></i> Messagerie</a>

                <p class="text-uppercase fw-bold mb-2 px-2 mt-4" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Administration</p>
                <a href="historique_paiements.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-history" style="width: 20px; text-align: center;"></i> Historique paiements</a>
                <a href="parametreses.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-cog" style="width: 20px; text-align: center;"></i> Paramètres</a>

                <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mt-4 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
            </div>
        </div>
    </div>

    <!-- ============================================================ -->
    <!-- ===== SIDEBAR DESKTOP ===== -->
    <!-- ============================================================ -->
    <aside class="d-none d-lg-flex flex-column flex-shrink-0 text-white position-fixed top-0 start-0 h-100 overflow-auto"
           style="width: 260px; background: linear-gradient(180deg, #0A2540 0%, #051A2E 100%); z-index: 1030;">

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
                <div class="d-flex align-items-center justify-content-center rounded-circle flex-shrink-0 fw-bold"
                     style="width: 38px; height: 38px; background: rgba(212, 175, 55, 0.2); color: #D4AF37; border: 1px solid rgba(212, 175, 55, 0.4);">
                    <?= strtoupper(substr($user['prenom'] ?? 'D', 0, 1) . substr($user['nom'] ?? 'A', 0, 1)) ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= htmlspecialchars(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? '')) ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        <?= htmlspecialchars($role_nom ?: 'DAF') ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <p class="text-uppercase fw-bold mb-2 px-2 mt-2" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Principal</p>
            <a href="admin_daf.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-tachometer-alt" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
            <a href="admin_inscriptions.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-clipboard-list" style="width: 20px; text-align: center;"></i> Inscriptions</a>
            <a href="admin_paiements.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-money-bill-wave" style="width: 20px; text-align: center;"></i> Paiements</a>
            <a href="admin_liste_eleves.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-list" style="width: 20px; text-align: center;"></i> Liste des élèves</a>
            <a href="admin_frais.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-tags" style="width: 20px; text-align: center;"></i> Frais</a>
            <a href="admin_parents.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-users" style="width: 20px; text-align: center;"></i> Liste des parents</a>
            <a href="liste_enseignants.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-chalkboard-teacher" style="width: 20px; text-align: center;"></i> Enseignants</a>
            <a href="admin_liste_personnels.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-user-tie" style="width: 20px; text-align: center;"></i> Personnel</a>
            <a href="admin_depenses.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-file-invoice-dollar" style="width: 20px; text-align: center;"></i> Dépenses</a>

            <p class="text-uppercase fw-bold mb-2 px-2 mt-4" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Finances</p>
            <a href="daf_rapports_recus.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-inbox" style="width: 20px; text-align: center;"></i> Rapports reçus</a>
            <a href="admin_impayes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-exclamation-circle" style="width: 20px; text-align: center;"></i> Impayés</a>
            <a href="admin_caisses.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-wallet" style="width: 20px; text-align: center;"></i> Caisse</a>
            <a href="admin_salaire.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-money-check-alt" style="width: 20px; text-align: center;"></i> Salaires</a>
            <a href="admin_messagerie.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-envelope" style="width: 20px; text-align: center;"></i> Messagerie</a>

            <p class="text-uppercase fw-bold mb-2 px-2 mt-4" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Administration</p>
            <a href="historique_paiements.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-history" style="width: 20px; text-align: center;"></i> Historique paiements</a>
            <a href="parametreses.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-cog" style="width: 20px; text-align: center;"></i> Paramètres</a>
        </nav>

        <div class="p-3 border-top border-white border-opacity-10">
            <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
        </div>
    </aside>

    <!-- ============================================================ -->
    <!-- ===== CONTENU PRINCIPAL ===== -->
    <!-- ============================================================ -->
    <main class="flex-grow-1" style="min-width: 0;">
        <div class="p-3 p-lg-4">

            <!-- ===== TOP BAR ===== -->
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
                <div class="d-flex align-items-center gap-3">
                    <button class="btn d-lg-none border-0 p-2" type="button"
                            data-bs-toggle="offcanvas" data-bs-target="#sidebarMobile"
                            style="background: white; box-shadow: 0 2px 10px rgba(0,0,0,0.08);">
                        <i class="fas fa-bars" style="color: #0A2540; font-size: 1.2rem;"></i>
                    </button>

                    <div>
                        <h4 class="fw-black mb-1" style="font-family: 'Playfair Display', serif; color: #0A2540;">
                            <i class="fas fa-tachometer-alt me-2" style="color: #D4AF37;"></i>
                            Tableau de bord DAF
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-calendar-alt me-1" style="color: #D4AF37;"></i>
                            Direction des Affaires Financières et Administratives
                        </p>
                    </div>
                </div>

                <a href="logout.php"
                   class="btn btn-sm rounded-pill fw-semibold"
                   style="background: rgba(220, 38, 38, 0.08); color: #DC2626; border: 1px solid rgba(220, 38, 38, 0.15); padding: 8px 18px;">
                    <i class="fas fa-sign-out-alt me-1"></i> Déconnexion
                </a>
            </div>

            <!-- ===== BANNIÈRE ACCUEIL ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4"
                 style="background: linear-gradient(135deg, #EBF4FF 0%, #DBEAFE 100%); border-top: 3px solid #D4AF37 !important;">
                <div class="card-body p-4 text-center">
                    <div class="d-flex justify-content-center mb-3">
                        <div class="d-flex align-items-center justify-content-center rounded-circle"
                             style="width: 72px; height: 72px; background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; font-size: 2rem; box-shadow: 0 8px 20px rgba(212, 175, 55, 0.3);">
                            <i class="fas fa-hand-sparkles"></i>
                        </div>
                    </div>
                    <h5 class="fw-black mb-2" style="font-family: 'Playfair Display', serif; color: #0A2540;">
                        Bienvenue dans votre espace de gestion financière
                    </h5>
                    <p class="text-secondary small mb-0">
                        Consultez en un coup d'œil toutes les informations de l'établissement.
                    </p>
                </div>
            </div>

            <!-- ===== ACTIONS RAPIDES ===== -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-md-3">
                    <a href="admin_paiements.php" class="text-decoration-none">
                        <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 3px solid #10B981 !important; transition: all 0.3s;">
                            <div class="d-flex justify-content-center mb-2">
                                <div class="d-flex align-items-center justify-content-center rounded-3"
                                     style="width: 48px; height: 48px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.3rem;">
                                    <i class="fas fa-money-bill-wave"></i>
                                </div>
                            </div>
                            <div class="fw-bold" style="color: #0A2540; font-size: 0.9rem;">Enregistrer paiement</div>
                            <div class="small text-secondary">Nouveau paiement</div>
                        </div>
                    </a>
                </div>
                <div class="col-6 col-md-3">
                    <a href="admin_inscriptions.php" class="text-decoration-none">
                        <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 3px solid #2563EB !important; transition: all 0.3s;">
                            <div class="d-flex justify-content-center mb-2">
                                <div class="d-flex align-items-center justify-content-center rounded-3"
                                     style="width: 48px; height: 48px; background: rgba(37, 99, 235, 0.12); color: #2563EB; font-size: 1.3rem;">
                                    <i class="fas fa-clipboard-list"></i>
                                </div>
                            </div>
                            <div class="fw-bold" style="color: #0A2540; font-size: 0.9rem;">Nouvelle inscription</div>
                            <div class="small text-secondary">Inscrire un élève</div>
                        </div>
                    </a>
                </div>
                <div class="col-6 col-md-3">
                    <a href="masse_salariale.php" class="text-decoration-none">
                        <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 3px solid #F59E0B !important; transition: all 0.3s;">
                            <div class="d-flex justify-content-center mb-2">
                                <div class="d-flex align-items-center justify-content-center rounded-3"
                                     style="width: 48px; height: 48px; background: rgba(245, 158, 11, 0.12); color: #D97706; font-size: 1.3rem;">
                                    <i class="fas fa-users-cog"></i>
                                </div>
                            </div>
                            <div class="fw-bold" style="color: #0A2540; font-size: 0.9rem;">Masse salariale</div>
                            <div class="small text-secondary">Gérer les salaires</div>
                        </div>
                    </a>
                </div>
                <div class="col-6 col-md-3">
                    <a href="admin_liste_eleves.php" class="text-decoration-none">
                        <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 3px solid #8B5CF6 !important; transition: all 0.3s;">
                            <div class="d-flex justify-content-center mb-2">
                                <div class="d-flex align-items-center justify-content-center rounded-3"
                                     style="width: 48px; height: 48px; background: rgba(139, 92, 246, 0.12); color: #7C3AED; font-size: 1.3rem;">
                                    <i class="fas fa-list"></i>
                                </div>
                            </div>
                            <div class="fw-bold" style="color: #0A2540; font-size: 0.9rem;">Liste des élèves</div>
                            <div class="small text-secondary">Voir tous les élèves</div>
                        </div>
                    </a>
                </div>
            </div>

            <!-- ===== STATISTIQUES FINANCIÈRES ===== -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-md-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #10B981 !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.3rem;">
                                <i class="fas fa-coins"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.4rem; color: #059669;"><?= formatMontant($stats['total_collecte']) ?></div>
                        <div class="small text-secondary fw-semibold">Total Collecté</div>
                        <div class="small text-success mt-1"><i class="fas fa-check-circle me-1"></i> <?= $stats['eleves_regle'] ?> élèves à jour</div>
                    </div>
                </div>
                <div class="col-6 col-md-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #2563EB !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(37, 99, 235, 0.12); color: #2563EB; font-size: 1.3rem;">
                                <i class="fas fa-bullseye"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.4rem; color: #2563EB;"><?= $taux_recouvrement ?>%</div>
                        <div class="small text-secondary fw-semibold">Taux de recouvrement</div>
                        <div class="progress mt-2" style="height: 6px;">
                            <div class="progress-bar" role="progressbar" style="width: <?= min($taux_recouvrement, 100) ?>%; background: linear-gradient(90deg, #D4AF37, #B8941F);"></div>
                        </div>
                        <div class="small text-secondary mt-1">Objectif : <?= formatMontant($stats['objectif_annuel']) ?></div>
                    </div>
                </div>
                <div class="col-6 col-md-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #F59E0B !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(245, 158, 11, 0.12); color: #D97706; font-size: 1.3rem;">
                                <i class="fas fa-hourglass-half"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.4rem; color: #D97706;"><?= formatMontant($stats['en_attente']) ?></div>
                        <div class="small text-secondary fw-semibold">Frais en attente</div>
                        <div class="small mt-1" style="color: #D97706;"><i class="fas fa-exclamation-triangle me-1"></i> <?= $stats['eleves_retard'] ?> élèves</div>
                    </div>
                </div>
                <div class="col-6 col-md-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #EF4444 !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(239, 68, 68, 0.12); color: #DC2626; font-size: 1.3rem;">
                                <i class="fas fa-exclamation-circle"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.4rem; color: #DC2626;"><?= $stats['eleves_retard'] ?></div>
                        <div class="small text-secondary fw-semibold">Élèves en retard</div>
                        <div class="small text-danger mt-1">Actions nécessaires</div>
                    </div>
                </div>
            </div>

            <!-- ===== EFFECTIFS ===== -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #8B5CF6 !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(139, 92, 246, 0.12); color: #7C3AED; font-size: 1.3rem;">
                                <i class="fas fa-user-graduate"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.5rem; color: #7C3AED;"><?= $stats['total_eleves'] ?></div>
                        <div class="small text-secondary fw-semibold">Élèves actifs</div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #14B8A6 !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(20, 184, 166, 0.12); color: #0D9488; font-size: 1.3rem;">
                                <i class="fas fa-chalkboard-teacher"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.5rem; color: #0D9488;"><?= $stats['total_enseignants'] ?></div>
                        <div class="small text-secondary fw-semibold">Enseignants</div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #6366F1 !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(99, 102, 241, 0.12); color: #4F46E5; font-size: 1.3rem;">
                                <i class="fas fa-user-tie"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.5rem; color: #4F46E5;"><?= $stats['total_personnel'] ?></div>
                        <div class="small text-secondary fw-semibold">Personnel admin.</div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #D97706 !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(217, 119, 6, 0.12); color: #B45309; font-size: 1.3rem;">
                                <i class="fas fa-wallet"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.2rem; color: #B45309;"><?= formatMontant($stats['masse_salariale']) ?></div>
                        <div class="small text-secondary fw-semibold">Masse salariale</div>
                        <div class="small text-secondary mt-1">Charges : <?= formatMontant($stats['charges_fixes']) ?></div>
                    </div>
                </div>
            </div>

            <!-- ===== STATISTIQUES DÉPENSES ===== -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #EF4444 !important;">
                        <div class="fw-black" style="font-size: 1.2rem; color: #DC2626;"><?= formatMontant($stats['total_depenses']) ?></div>
                        <div class="small text-secondary fw-semibold">Total Dépenses</div>
                        <div class="small text-secondary">Sorties totales</div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #F59E0B !important;">
                        <div class="fw-black" style="font-size: 1.2rem; color: #D97706;"><?= formatMontant($stats['depenses_en_attente']) ?></div>
                        <div class="small text-secondary fw-semibold">En attente</div>
                        <div class="small" style="color: #D97706;"><i class="fas fa-clock me-1"></i> À valider</div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #2563EB !important;">
                        <div class="fw-black" style="font-size: 1.2rem; color: #2563EB;"><?= formatMontant($stats['depenses_validees']) ?></div>
                        <div class="small text-secondary fw-semibold">Validées</div>
                        <div class="small text-success"><i class="fas fa-check-circle me-1"></i> Prêtes au paiement</div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #10B981 !important;">
                        <div class="fw-black" style="font-size: 1.2rem; color: #059669;"><?= formatMontant($stats['depenses_payees']) ?></div>
                        <div class="small text-secondary fw-semibold">Payées</div>
                        <div class="small text-success"><i class="fas fa-money-bill-wave me-1"></i> Décaissées</div>
                    </div>
                </div>
            </div>

            <!-- ===== STATISTIQUES PAR STATUT DE PAIEMENT ===== -->
            <?php if (!empty($statistiques_paiements)): ?>
            <div class="row g-3 mb-4">
                <?php foreach ($statistiques_paiements as $stat):
                    $couleur = $stat['statut'] === 'valide' ? ['#DCFCE7', '#166534', 'fa-check-circle']
                              : ($stat['statut'] === 'impaye' ? ['#FEE2E2', '#991B1B', 'fa-times-circle']
                              : ['#FEF3C7', '#92400E', 'fa-clock']);
                ?>
                <div class="col-md-4">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex align-items-center gap-3">
                            <div class="d-flex align-items-center justify-content-center rounded-3 flex-shrink-0"
                                 style="width: 48px; height: 48px; background: <?= $couleur[0] ?>; color: <?= $couleur[1] ?>; font-size: 1.3rem;">
                                <i class="fas <?= $couleur[2] ?>"></i>
                            </div>
                            <div class="flex-grow-1 min-w-0">
                                <div class="fw-bold mb-0" style="color: #0A2540; font-size: 0.95rem;"><?= ucfirst($stat['statut']) ?></div>
                                <div class="small text-secondary"><?= $stat['total_paiements'] ?> paiement(s)</div>
                                <div class="fw-bold mt-1" style="color: <?= $couleur[1] ?>; font-size: 1.1rem;"><?= formatMontant($stat['total_montant']) ?></div>
                            </div>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <!-- ===== GRAPHIQUES ===== -->
            <div class="row g-3 mb-4">
                <div class="col-lg-8">
                    <div class="card border-0 rounded-4 shadow-sm">
                        <div class="card-body p-4">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h6 class="fw-bold mb-0" style="color: #0A2540;">
                                    <i class="fas fa-chart-line me-2" style="color: #D4AF37;"></i>
                                    Évolution des recettes
                                </h6>
                                <span class="badge rounded-pill fw-semibold"
                                      style="background: rgba(10, 37, 64, 0.08); color: #0A2540;"><?= date('Y') ?></span>
                            </div>
                            <div style="height: 260px;"><canvas id="chartRecettes"></canvas></div>
                        </div>
                    </div>
                </div>
                <div class="col-lg-4">
                    <div class="card border-0 rounded-4 shadow-sm">
                        <div class="card-body p-4">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h6 class="fw-bold mb-0" style="color: #0A2540;">
                                    <i class="fas fa-chart-pie me-2" style="color: #D4AF37;"></i>
                                    Répartition des frais
                                </h6>
                            </div>
                            <div style="height: 260px;"><canvas id="chartRepartition"></canvas></div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ===== TOP 5 RETARDS ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4" style="border-top: 3px solid #EF4444 !important;">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-exclamation-triangle me-2" style="color: #DC2626;"></i>
                            Top 5 des élèves en retard
                        </h6>
                        <span class="badge rounded-pill fw-semibold"
                              style="background: #FEE2E2; color: #991B1B; font-size: 0.75rem; padding: 6px 14px;">
                            <?= count($top_retards) ?> élève(s)
                        </span>
                    </div>

                    <?php if (empty($top_retards)): ?>
                        <div class="text-center py-4">
                            <i class="fas fa-check-circle" style="font-size: 3rem; color: #10B981;"></i>
                            <h6 class="mt-3 fw-bold" style="color: #0A2540;">Aucun retard</h6>
                            <p class="text-secondary small mb-0">Tous les élèves sont à jour !</p>
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Élève</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Matricule</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Montant dû</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-center" style="font-size: 0.7rem;">Nb impayés</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($top_retards as $r): ?>
                                    <tr>
                                        <td><strong style="color: #0A2540;"><?= htmlspecialchars($r['eleve_nom'] ?? $r['prenom'] . ' ' . $r['nom']) ?></strong></td>
                                        <td><code style="color: #B8941F; background: rgba(212, 175, 55, 0.1); padding: 2px 8px; border-radius: 6px;"><?= htmlspecialchars($r['matricule'] ?? '-') ?></code></td>
                                        <td class="text-end">
                                            <span class="badge rounded-pill fw-semibold"
                                                  style="background: #FEE2E2; color: #991B1B; font-size: 0.75rem; padding: 5px 12px;">
                                                <?= formatMontant($r['montant_du']) ?>
                                            </span>
                                        </td>
                                        <td class="text-center"><strong style="color: #0A2540;"><?= $r['nb_impayes'] ?></strong></td>
                                        <td class="text-end">
                                            <button class="btn btn-sm rounded-pill fw-semibold"
                                                    style="background: #FEF3C7; color: #92400E; border: none; padding: 6px 14px;"
                                                    onclick="updateStatutPaiement(<?= $r['id_eleve'] ?>, 'valide')">
                                                <i class="fas fa-check me-1"></i> Régulariser
                                            </button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- ===== TABLEAUX PRINCIPAUX ===== -->
            <div class="row g-3 mb-4">
                <!-- Derniers paiements -->
                <div class="col-lg-6">
                    <div class="card border-0 rounded-4 shadow-sm h-100">
                        <div class="card-body p-4">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h6 class="fw-bold mb-0" style="color: #0A2540;">
                                    <i class="fas fa-receipt me-2" style="color: #D4AF37;"></i>
                                    Derniers paiements
                                </h6>
                                <a href="admin_paiements.php" class="btn btn-sm rounded-pill fw-semibold"
                                   style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 6px 14px;">
                                    <i class="fas fa-plus me-1"></i> Nouveau
                                </a>
                            </div>

                            <?php if (empty($derniers_paiements)): ?>
                                <div class="text-center py-4 text-secondary">
                                    <i class="fas fa-inbox" style="font-size: 2rem; color: #CBD5E1;"></i>
                                    <p class="mt-2 mb-0 small fw-semibold">Aucun paiement</p>
                                </div>
                            <?php else: ?>
                                <div class="table-responsive">
                                    <table class="table table-hover align-middle mb-0">
                                        <thead>
                                            <tr>
                                                <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Élève</th>
                                                <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Montant</th>
                                                <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Type</th>
                                                <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Date</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($derniers_paiements as $p): ?>
                                                <tr>
                                                    <td><?= htmlspecialchars($p['eleve_nom'] ?? $p['prenom'] . ' ' . $p['nom']) ?></td>
                                                    <td class="text-end"><strong style="color: #059669;"><?= formatMontant($p['montant_paye']) ?></strong></td>
                                                    <td class="text-secondary small"><?= htmlspecialchars($p['type_frais'] ?? '-') ?></td>
                                                    <td class="text-secondary small"><?= date('d/m/Y', strtotime($p['date_paiement'])) ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Recouvrement par classe -->
                <div class="col-lg-6">
                    <div class="card border-0 rounded-4 shadow-sm h-100">
                        <div class="card-body p-4">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h6 class="fw-bold mb-0" style="color: #0A2540;">
                                    <i class="fas fa-school me-2" style="color: #D4AF37;"></i>
                                    Recouvrement par classe
                                </h6>
                                <span class="badge rounded-pill fw-semibold"
                                      style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.75rem; padding: 6px 14px;">
                                    <?= $stats['total_classes'] ?> classes
                                </span>
                            </div>

                            <?php if (empty($classes)): ?>
                                <div class="text-center py-4 text-secondary">
                                    <i class="fas fa-chalkboard" style="font-size: 2rem; color: #CBD5E1;"></i>
                                    <p class="mt-2 mb-0 small fw-semibold">Aucune classe configurée</p>
                                </div>
                            <?php else: ?>
                                <div class="table-responsive">
                                    <table class="table table-hover align-middle mb-0">
                                        <thead>
                                            <tr>
                                                <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Classe</th>
                                                <th class="text-uppercase small fw-bold text-secondary text-center" style="font-size: 0.7rem;">Élèves</th>
                                                <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Recouvrement</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($classes as $c):
                                                $taux = $c['nb_eleves'] > 0 && ($c['frais_scolaire'] ?? 0) > 0
                                                    ? round(($c['total_paye'] / ($c['nb_eleves'] * $c['frais_scolaire'])) * 100, 1)
                                                    : 0;
                                                $bar_color = $taux >= 80 ? '#10B981' : ($taux >= 50 ? '#F59E0B' : '#EF4444');
                                            ?>
                                                <tr>
                                                    <td><strong style="color: #0A2540;"><?= htmlspecialchars($c['classe']) ?></strong></td>
                                                    <td class="text-center"><?= $c['nb_eleves'] ?></td>
                                                    <td>
                                                        <div class="d-flex align-items-center gap-2">
                                                            <div class="progress flex-grow-1" style="height: 6px; max-width: 100px;">
                                                                <div class="progress-bar" role="progressbar" style="width: <?= min($taux, 100) ?>%; background: <?= $bar_color ?>;"></div>
                                                            </div>
                                                            <small class="fw-bold" style="color: <?= $bar_color ?>; font-size: 0.75rem;"><?= $taux ?>%</small>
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
                </div>
            </div>

            <!-- ===== SECTION GESTION SALAIRES & FRAIS ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4" style="border-top: 3px solid #10B981 !important;">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-edit me-2" style="color: #D4AF37;"></i>
                            Gestion des salaires & frais
                        </h6>
                        <span class="badge rounded-pill fw-semibold"
                              style="background: #DCFCE7; color: #166534; font-size: 0.75rem; padding: 6px 14px;">
                            <i class="fas fa-check me-1"></i> Modifiable
                        </span>
                    </div>

                    <!-- Onglets -->
                    <ul class="nav nav-pills mb-3 gap-2" role="tablist">
                        <li class="nav-item" role="presentation">
                            <button class="nav-link active rounded-pill fw-semibold px-3 py-2"
                                    data-bs-toggle="pill" data-bs-target="#tab-enseignants" type="button"
                                    style="font-size: 0.85rem;">
                                <i class="fas fa-chalkboard-teacher me-1"></i> Enseignants (<?= count($liste_enseignants) ?>)
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link rounded-pill fw-semibold px-3 py-2"
                                    data-bs-toggle="pill" data-bs-target="#tab-personnel" type="button"
                                    style="font-size: 0.85rem; color: #475569;">
                                <i class="fas fa-user-tie me-1"></i> Personnel (<?= count($liste_personnel) ?>)
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link rounded-pill fw-semibold px-3 py-2"
                                    data-bs-toggle="pill" data-bs-target="#tab-eleves" type="button"
                                    style="font-size: 0.85rem; color: #475569;">
                                <i class="fas fa-user-graduate me-1"></i> Élèves (<?= count($liste_eleves) ?>)
                            </button>
                        </li>
                    </ul>

                    <div class="tab-content">

                        <!-- Onglet Enseignants -->
                        <div class="tab-pane fade show active" id="tab-enseignants">
                            <div class="scrollable-table">
                                <?php if (empty($liste_enseignants)): ?>
                                    <div class="text-center py-4 text-secondary">
                                        <i class="fas fa-chalkboard-teacher" style="font-size: 2rem; color: #CBD5E1;"></i>
                                        <p class="mt-2 mb-0 small fw-semibold">Aucun enseignant enregistré</p>
                                    </div>
                                <?php else: ?>
                                    <table class="table table-hover align-middle mb-0">
                                        <thead>
                                            <tr>
                                                <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Nom</th>
                                                <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Prénom</th>
                                                <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Spécialité</th>
                                                <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Salaire base</th>
                                                <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Total perçu</th>
                                                <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Action</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                        <?php foreach ($liste_enseignants as $e): ?>
                                            <tr>
                                                <td><strong style="color: #0A2540;"><?= htmlspecialchars($e['nom'] ?? '') ?></strong></td>
                                                <td><?= htmlspecialchars($e['prenom'] ?? '') ?></td>
                                                <td class="text-secondary small"><?= htmlspecialchars($e['specialite'] ?? '-') ?></td>
                                                <td>
                                                    <input type="number" class="salaire-input"
                                                           id="salaire_ens_<?= $e['id_enseignant'] ?>"
                                                           value="<?= $e['salaire_base'] ?? 0 ?>"
                                                           data-original="<?= $e['salaire_base'] ?? 0 ?>">
                                                </td>
                                                <td class="text-end"><strong style="color: #059669;"><?= formatMontant($e['total_percu'] ?? 0) ?></strong></td>
                                                <td class="text-end">
                                                    <button class="btn btn-sm rounded-pill fw-semibold"
                                                            style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 6px 14px;"
                                                            onclick="updateSalaire('enseignant', <?= $e['id_enseignant'] ?>)">
                                                        <i class="fas fa-save"></i>
                                                    </button>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- Onglet Personnel -->
                        <div class="tab-pane fade" id="tab-personnel">
                            <div class="scrollable-table">
                                <?php if (empty($liste_personnel)): ?>
                                    <div class="text-center py-4 text-secondary">
                                        <i class="fas fa-user-tie" style="font-size: 2rem; color: #CBD5E1;"></i>
                                        <p class="mt-2 mb-0 small fw-semibold">Aucun personnel enregistré</p>
                                    </div>
                                <?php else: ?>
                                    <table class="table table-hover align-middle mb-0">
                                        <thead>
                                            <tr>
                                                <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Nom</th>
                                                <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Prénom</th>
                                                <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Rôle</th>
                                                <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Salaire base</th>
                                                <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Total perçu</th>
                                                <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Action</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                        <?php foreach ($liste_personnel as $p): ?>
                                            <tr>
                                                <td><strong style="color: #0A2540;"><?= htmlspecialchars($p['nom'] ?? '') ?></strong></td>
                                                <td><?= htmlspecialchars($p['prenom'] ?? '') ?></td>
                                                <td>
                                                    <span class="badge rounded-pill fw-semibold"
                                                          style="background: #EDE9FE; color: #5B21B6; font-size: 0.7rem; padding: 5px 12px;">
                                                        <?= htmlspecialchars($p['role'] ?? '-') ?>
                                                    </span>
                                                </td>
                                                <td>
                                                    <input type="number" class="salaire-input"
                                                           id="salaire_pers_<?= $p['id_personnel'] ?>"
                                                           value="<?= $p['salaire_base'] ?? 0 ?>"
                                                           data-original="<?= $p['salaire_base'] ?? 0 ?>">
                                                </td>
                                                <td class="text-end"><strong style="color: #059669;"><?= formatMontant($p['total_percu'] ?? 0) ?></strong></td>
                                                <td class="text-end">
                                                    <button class="btn btn-sm rounded-pill fw-semibold"
                                                            style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 6px 14px;"
                                                            onclick="updateSalaire('personnel', <?= $p['id_personnel'] ?>)">
                                                        <i class="fas fa-save"></i>
                                                    </button>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- Onglet Élèves -->
                        <div class="tab-pane fade" id="tab-eleves">
                            <div class="scrollable-table">
                                <?php if (empty($liste_eleves)): ?>
                                    <div class="text-center py-4 text-secondary">
                                        <i class="fas fa-user-graduate" style="font-size: 2rem; color: #CBD5E1;"></i>
                                        <h6 class="mt-3 fw-bold" style="color: #0A2540;">
                                            <?= isset($info_message) ? htmlspecialchars($info_message) : 'Aucun élève enregistré' ?>
                                        </h6>
                                        <a href="admin_eleves.php" class="btn rounded-pill fw-semibold mt-2"
                                           style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 8px 18px;">
                                            <i class="fas fa-plus me-1"></i> Ajouter un élève
                                        </a>
                                    </div>
                                <?php else: ?>
                                    <table class="table table-hover align-middle mb-0">
                                        <thead>
                                            <tr>
                                                <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Matricule</th>
                                                <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Nom</th>
                                                <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Prénom</th>
                                                <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Classe</th>
                                                <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Frais</th>
                                                <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Total payé</th>
                                                <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Statut</th>
                                                <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Action</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                        <?php foreach ($liste_eleves as $e):
                                            $statut_class = ($e['dernier_statut'] ?? '') === 'impaye' ? ['#FEE2E2', '#991B1B']
                                                          : (($e['dernier_statut'] ?? '') === 'partiel' ? ['#FEF3C7', '#92400E']
                                                          : ['#DCFCE7', '#166534']);
                                        ?>
                                            <tr>
                                                <td><code style="color: #B8941F; background: rgba(212, 175, 55, 0.1); padding: 2px 8px; border-radius: 6px;"><?= htmlspecialchars($e['matricule'] ?? '-') ?></code></td>
                                                <td><strong style="color: #0A2540;"><?= htmlspecialchars($e['nom'] ?? '') ?></strong></td>
                                                <td><?= htmlspecialchars($e['prenom'] ?? '') ?></td>
                                                <td>
                                                    <?php if (!empty($e['classe'])): ?>
                                                        <span class="badge rounded-pill fw-semibold"
                                                              style="background: #DBEAFE; color: #1E40AF; font-size: 0.7rem; padding: 5px 12px;">
                                                            <?= htmlspecialchars($e['classe']) ?>
                                                        </span>
                                                    <?php else: ?>
                                                        <span class="badge rounded-pill fw-semibold"
                                                              style="background: #FEF3C7; color: #92400E; font-size: 0.7rem; padding: 5px 12px;">
                                                            Non inscrit
                                                        </span>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="text-end"><?= !empty($e['frais_scolaire']) ? formatMontant($e['frais_scolaire']) : '-' ?></td>
                                                <td class="text-end"><strong style="color: #059669;"><?= formatMontant($e['total_paye'] ?? 0) ?></strong></td>
                                                <td>
                                                    <span class="badge rounded-pill fw-semibold"
                                                          style="background: <?= $statut_class[0] ?>; color: <?= $statut_class[1] ?>; font-size: 0.7rem; padding: 5px 12px;">
                                                        <?= htmlspecialchars(ucfirst($e['dernier_statut'] ?? 'Aucun')) ?>
                                                    </span>
                                                </td>
                                                <td class="text-end">
                                                    <?php if (!empty($e['frais_scolaire']) && $e['frais_scolaire'] > 0): ?>
                                                        <button class="btn btn-sm rounded-pill fw-semibold"
                                                                style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 6px 14px;"
                                                                onclick="updateFraisEleve(<?= $e['id_eleve'] ?>)">
                                                            <i class="fas fa-save"></i>
                                                        </button>
                                                    <?php else: ?>
                                                        <button class="btn btn-sm rounded-pill fw-semibold"
                                                                style="background: #FEF3C7; color: #92400E; border: none; padding: 6px 14px;"
                                                                onclick="window.location.href='admin_inscriptions.php?eleve_id=<?= $e['id_eleve'] ?>'">
                                                            <i class="fas fa-clipboard-list"></i>
                                                        </button>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                <?php endif; ?>
                            </div>
                        </div>

                    </div>
                </div>
            </div>

            <!-- ===== FOOTER ===== -->
            <div class="text-center text-secondary py-4 mt-4 border-top">
                <small>&copy; <?= date('Y') ?> Centre Scolaire Henri Asnath — Tous droits réservés</small>
            </div>

        </div>
    </main>
</div>

<div id="toast" class="toast-custom"></div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
    // ===== TOAST =====
    function showToast(message, type = 'success') {
        const toast = document.getElementById('toast');
        toast.textContent = message;
        toast.className = 'toast-custom ' + type + ' show';
        setTimeout(() => { toast.classList.remove('show'); }, 3000);
    }

    // ===== UPDATE SALAIRE =====
    function updateSalaire(type, id) {
        let inputId, field;
        if (type === 'enseignant') { inputId = 'salaire_ens_' + id; field = 'id_enseignant'; }
        else { inputId = 'salaire_pers_' + id; field = 'id_personnel'; }

        const input = document.getElementById(inputId);
        const salaire = parseFloat(input.value);
        const original = parseFloat(input.dataset.original);

        if (isNaN(salaire) || salaire < 0) { showToast('Veuillez entrer un salaire valide', 'error'); return; }
        if (salaire === original) { showToast('Aucune modification détectée', 'error'); return; }

        const data = new FormData();
        data.append('action', type === 'enseignant' ? 'update_salaire_enseignant' : 'update_salaire_personnel');
        data.append(field, id);
        data.append('salaire_base', salaire);

        fetch(window.location.href, { method: 'POST', body: data })
        .then(response => response.json())
        .then(result => {
            if (result.success) {
                showToast(result.message, 'success');
                input.dataset.original = salaire;
                input.classList.remove('edited');
                setTimeout(() => location.reload(), 1000);
            } else { showToast(result.message, 'error'); }
        }).catch(() => showToast('Erreur de connexion', 'error'));
    }

    // ===== UPDATE FRAIS ÉLÈVE =====
    function updateFraisEleve(id) {
        if (!confirm('⚠️ Cette action modifiera les frais de la classe entière. Continuer ?')) return;

        const input = document.getElementById('frais_eleve_' + id);
        if (!input) { showToast('Champ de frais introuvable', 'error'); return; }

        const montant = parseFloat(input.value);
        const original = parseFloat(input.dataset.original);

        if (isNaN(montant) || montant < 0) { showToast('Veuillez entrer un montant valide', 'error'); return; }
        if (montant === original) { showToast('Aucune modification détectée', 'error'); return; }

        const data = new FormData();
        data.append('action', 'update_frais_eleve');
        data.append('id_eleve', id);
        data.append('montant_frais', montant);

        fetch(window.location.href, { method: 'POST', body: data })
        .then(response => response.json())
        .then(result => {
            if (result.success) {
                showToast(result.message, 'success');
                input.dataset.original = montant;
                input.classList.remove('edited');
                setTimeout(() => location.reload(), 1000);
            } else { showToast(result.message, 'error'); }
        }).catch(() => showToast('Erreur de connexion', 'error'));
    }

    // ===== UPDATE STATUT PAIEMENT =====
    function updateStatutPaiement(id, statut) {
        if (!confirm('Confirmer le changement de statut de paiement ?')) return;
        const data = new FormData();
        data.append('action', 'update_statut_paiement');
        data.append('id_eleve', id);
        data.append('statut', statut);

        fetch(window.location.href, { method: 'POST', body: data })
        .then(response => response.json())
        .then(result => {
            if (result.success) { showToast(result.message, 'success'); setTimeout(() => location.reload(), 1000); }
            else { showToast(result.message, 'error'); }
        }).catch(() => showToast('Erreur de connexion', 'error'));
    }

    // ===== STYLE INPUT ÉDITÉ =====
    document.addEventListener('input', function(e) {
        if (e.target.classList.contains('salaire-input')) {
            e.target.classList.toggle('edited', parseFloat(e.target.value) !== parseFloat(e.target.dataset.original));
        }
    });

    // ===== GRAPHIQUE RECETTES =====
    const ctxRecettes = document.getElementById('chartRecettes').getContext('2d');
    new Chart(ctxRecettes, {
        type: 'line',
        data: {
            labels: <?= json_encode($mois) ?>,
            datasets: [{
                label: 'Recettes (FCFA)',
                data: <?= json_encode($recettes) ?>,
                backgroundColor: 'rgba(212, 175, 55, 0.15)',
                borderColor: '#D4AF37',
                borderWidth: 3,
                pointBackgroundColor: '#0A2540',
                pointBorderColor: '#FFFFFF',
                pointBorderWidth: 2,
                pointRadius: 5,
                fill: true,
                tension: 0.4
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { display: false },
                tooltip: { callbacks: { label: function(c) { return c.parsed.y.toLocaleString('fr-FR') + ' FCFA'; } } }
            },
            scales: {
                y: { beginAtZero: true, ticks: { callback: function(v) { return (v / 1000000).toFixed(1) + 'M'; } } }
            }
        }
    });

    // ===== GRAPHIQUE RÉPARTITION =====
    const ctxRepartition = document.getElementById('chartRepartition').getContext('2d');
    <?php if (!empty($repartition_frais)): ?>
    new Chart(ctxRepartition, {
        type: 'doughnut',
        data: {
            labels: <?= json_encode(array_column($repartition_frais, 'label')) ?>,
            datasets: [{
                data: <?= json_encode(array_column($repartition_frais, 'valeur')) ?>,
                backgroundColor: <?= json_encode(array_column($repartition_frais, 'couleur')) ?>,
                borderWidth: 0
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { position: 'bottom', labels: { padding: 15, usePointStyle: true, pointStyle: 'circle' } },
                tooltip: {
                    callbacks: {
                        label: function(c) {
                            const total = c.dataset.data.reduce((a, b) => a + b, 0);
                            const pct = total > 0 ? ((c.parsed / total) * 100).toFixed(1) : 0;
                            return c.label + ': ' + c.parsed.toLocaleString('fr-FR') + ' FCFA (' + pct + '%)';
                        }
                    }
                }
            },
            cutout: '65%'
        }
    });
    <?php else: ?>
    new Chart(ctxRepartition, {
        type: 'doughnut',
        data: { labels: ['Aucune donnée'], datasets: [{ data: [1], backgroundColor: ['#E2E8F0'], borderWidth: 0 }] },
        options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, cutout: '65%' }
    });
    <?php endif; ?>
</script>

</body>
</html>