<?php
// admin_comptable.php - Dashboard Comptable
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

// Rôles autorisés pour le comptable
$roles_autorises = ['COMPTABLE', 'DAF', 'DG', 'DGA', 'PROMOTEUR'];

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

// ===== DÉTECTION DE LA CLÉ PRIMAIRE DE LA TABLE ELEVES =====
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM eleves LIKE 'id_eleve'");
    $primary_key = $stmt->rowCount() > 0 ? 'id_eleve' : 'id';
} catch (PDOException $e) {
    $primary_key = 'id';
}

// ===== PERMISSIONS DU COMPTABLE =====
$peut_voir_tout = in_array($role_nom, ['DAF', 'DG', 'DGA', 'PROMOTEUR', 'ADMIN']);
$est_comptable = ($role_nom === 'COMPTABLE');

// ===== FILTRES =====
$f_date_debut = $_GET['date_debut'] ?? date('Y-m-01');
$f_date_fin = $_GET['date_fin'] ?? date('Y-m-d');
$f_statut = $_GET['statut'] ?? 'tous';
$f_classe = isset($_GET['classe']) ? (int)$_GET['classe'] : 0;
$f_type_operation = $_GET['type_operation'] ?? 'tous';

// ===== RÉCUPÉRER LES CLASSES =====
$classes = [];
try {
    $stmt = $pdo->query("SELECT c.*, n.libelle as niveau_libelle FROM classes c LEFT JOIN niveaux n ON n.id_niveau = c.id_niveau ORDER BY n.libelle, c.libelle");
    $classes = $stmt->fetchAll();
} catch (PDOException $e) {
    $classes = [];
}

// ===== STATISTIQUES GLOBALES =====
$stats = [
    'total_eleves' => 0,
    'eleves_payes' => 0,
    'eleves_impayes' => 0,
    'eleves_retard' => 0,
    'total_collecte' => 0,
    'total_du' => 0,
    'paiements_jour' => 0,
    'paiements_mois' => 0,
    'objectif_annuel' => 0,
    'taux_recouvrement' => 0,
    'moyenne_paiement' => 0,
    'total_depenses' => 0,
    'depenses_en_attente' => 0,
    'depenses_validees' => 0,
    'depenses_payees' => 0
];

try {
    // Total élèves actifs
    $stmt = $pdo->query("SELECT COUNT(*) as total FROM eleves WHERE statut = 'ACTIF'");
    $stats['total_eleves'] = (int)$stmt->fetch()['total'];

    // Élèves payés (statut paiement = valide)
    $stmt = $pdo->query("SELECT COUNT(DISTINCT id_eleve) as total FROM paiements WHERE statut = 'valide'");
    $stats['eleves_payes'] = (int)$stmt->fetch()['total'];

    // Élèves impayés
    $stmt = $pdo->query("SELECT COUNT(DISTINCT id_eleve) as total FROM paiements WHERE statut = 'impaye'");
    $stats['eleves_impayes'] = (int)$stmt->fetch()['total'];

    // Élèves en retard (paiements partiels)
    $stmt = $pdo->query("SELECT COUNT(DISTINCT id_eleve) as total FROM paiements WHERE statut = 'partiel'");
    $stats['eleves_retard'] = (int)$stmt->fetch()['total'];

    // Total collecté
    $stmt = $pdo->query("SELECT COALESCE(SUM(montant_paye), 0) as total FROM paiements WHERE statut = 'valide'");
    $stats['total_collecte'] = (float)$stmt->fetch()['total'];

    // Total dû
    $stmt = $pdo->query("SELECT COALESCE(SUM(montant_total - montant_paye), 0) as total FROM paiements WHERE statut IN ('impaye', 'partiel')");
    $stats['total_du'] = (float)$stmt->fetch()['total'];

    // Paiements du jour
    $stmt = $pdo->query("SELECT COUNT(*) as total FROM paiements WHERE DATE(date_paiement) = CURDATE()");
    $stats['paiements_jour'] = (int)$stmt->fetch()['total'];

    // Paiements du mois
    $stmt = $pdo->query("SELECT COUNT(*) as total FROM paiements WHERE MONTH(date_paiement) = MONTH(CURDATE()) AND YEAR(date_paiement) = YEAR(CURDATE())");
    $stats['paiements_mois'] = (int)$stmt->fetch()['total'];

    // Objectif annuel (total frais scolaires de l'année en cours)
    $stmt = $pdo->query("
        SELECT COALESCE(SUM(c.frais_scolaire), 0) as total
        FROM inscriptions i
        INNER JOIN classes c ON c.id_classe = i.id_classe
        WHERE i.id_annee = (SELECT id_annee FROM annees_scolaires WHERE active = 1 LIMIT 1)
    ");
    $stats['objectif_annuel'] = (float)$stmt->fetch()['total'];
    
    // Taux de recouvrement
    if ($stats['objectif_annuel'] > 0) {
        $stats['taux_recouvrement'] = round(($stats['total_collecte'] / $stats['objectif_annuel']) * 100, 1);
    }
    
    // Moyenne de paiement par élève
    if ($stats['eleves_payes'] > 0) {
        $stats['moyenne_paiement'] = round($stats['total_collecte'] / $stats['eleves_payes'], 0);
    }
    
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
} catch (PDOException $e) {
    error_log("Erreur statistiques comptable: " . $e->getMessage());
}

// ===== LISTE DES ÉLÈVES AVEC STATUT PAIEMENT =====
$eleves_financiers = [];
try {
    $query = "
        SELECT 
            e.$primary_key as id_eleve,
            e.matricule,
            e.nom,
            e.prenom,
            e.statut as eleve_statut,
            c.libelle as classe,
            c.frais_scolaire,
            n.libelle as niveau,
            COALESCE(SUM(p.montant_paye), 0) as total_paye,
            COALESCE(SUM(p.montant_total), 0) as total_facture,
            (SELECT statut FROM paiements WHERE id_eleve = e.$primary_key ORDER BY date_paiement DESC LIMIT 1) as statut_paiement,
            (SELECT COALESCE(SUM(montant_total - montant_paye), 0) FROM paiements WHERE id_eleve = e.$primary_key AND statut IN ('impaye', 'partiel')) as montant_du,
            (SELECT MAX(date_paiement) FROM paiements WHERE id_eleve = e.$primary_key) as dernier_paiement,
            (SELECT COUNT(*) FROM paiements WHERE id_eleve = e.$primary_key) as nb_paiements
        FROM eleves e
        LEFT JOIN inscriptions i ON i.id_eleve = e.$primary_key
        LEFT JOIN classes c ON c.id_classe = i.id_classe
        LEFT JOIN niveaux n ON n.id_niveau = c.id_niveau
        LEFT JOIN paiements p ON p.id_eleve = e.$primary_key AND p.statut = 'valide'
        WHERE e.statut = 'ACTIF'
        GROUP BY e.$primary_key
        ORDER BY e.nom, e.prenom
    ";
    
    $params = [];
    
    // Filtre par classe
    if ($f_classe > 0) {
        $query .= " HAVING c.id_classe = ?";
        $params[] = $f_classe;
    }
    
    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $eleves_financiers = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log("Erreur récupération élèves financiers: " . $e->getMessage());
}

// ===== HISTORIQUE DES PAIEMENTS =====
$historique_paiements = [];
try {
    $query = "
        SELECT 
            p.*,
            e.nom,
            e.prenom,
            e.matricule,
            c.libelle as classe,
            tf.libelle as type_frais,
            ca.nom as caisse_nom,
            CONCAT(u.nom, ' ', u.prenom) as recu_par
        FROM paiements p
        LEFT JOIN eleves e ON e.$primary_key = p.id_eleve
        LEFT JOIN inscriptions i ON i.id_eleve = e.$primary_key
        LEFT JOIN classes c ON c.id_classe = i.id_classe
        LEFT JOIN types_frais tf ON tf.id_type_frais = p.id_type_frais
        LEFT JOIN caisses ca ON ca.id_caisse = p.id_caisse
        LEFT JOIN utilisateurs u ON u.id_utilisateur = p.recu_par
        WHERE p.date_paiement BETWEEN ? AND ?
        ORDER BY p.date_paiement DESC
        LIMIT 50
    ";
    
    $stmt = $pdo->prepare($query);
    $stmt->execute([$f_date_debut . ' 00:00:00', $f_date_fin . ' 23:59:59']);
    $historique_paiements = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log("Erreur historique paiements: " . $e->getMessage());
}

// ===== RAPPORT JOURNALIER =====
$rapport_journalier = [];
try {
    $query = "
        SELECT 
            DATE(p.date_paiement) as date,
            COUNT(*) as nb_paiements,
            SUM(p.montant_paye) as total_montant,
            COUNT(DISTINCT p.id_eleve) as nb_eleves,
            COUNT(DISTINCT p.id_caisse) as nb_caisses
        FROM paiements p
        WHERE p.statut = 'valide'
        AND p.date_paiement BETWEEN ? AND ?
        GROUP BY DATE(p.date_paiement)
        ORDER BY date DESC
    ";
    
    $stmt = $pdo->prepare($query);
    $stmt->execute([$f_date_debut . ' 00:00:00', $f_date_fin . ' 23:59:59']);
    $rapport_journalier = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log("Erreur rapport journalier: " . $e->getMessage());
}

// ===== PROBLÈMES FINANCIERS PAR FAMILLE =====
$problemes_familles = [];
try {
    $query = "
        SELECT 
            f.nom_famille,
            COUNT(DISTINCT e.$primary_key) as nb_enfants,
            COALESCE(SUM(p.montant_total - p.montant_paye), 0) as total_du,
            COUNT(CASE WHEN p.statut = 'impaye' THEN 1 END) as nb_impayes,
            COUNT(CASE WHEN p.statut = 'partiel' THEN 1 END) as nb_partiels
        FROM familles f
        LEFT JOIN eleves e ON e.famille = f.nom_famille
        LEFT JOIN paiements p ON p.id_eleve = e.$primary_key AND p.statut IN ('impaye', 'partiel')
        WHERE e.statut = 'ACTIF'
        GROUP BY f.id_famille
        HAVING total_du > 0
        ORDER BY total_du DESC
        LIMIT 20
    ";
    
    $stmt = $pdo->query($query);
    $problemes_familles = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log("Erreur problèmes familles: " . $e->getMessage());
}

// ===== DÉPENSES =====
$depenses = [];
try {
    $query = "
        SELECT 
            d.*,
            CONCAT(u.nom, ' ', u.prenom) as cree_par,
            CONCAT(v.nom, ' ', v.prenom) as valide_par,
            c.nom as caisse_nom
        FROM depenses d
        LEFT JOIN utilisateurs u ON u.id_utilisateur = d.id_utilisateur
        LEFT JOIN utilisateurs v ON v.id_utilisateur = d.valide_par
        LEFT JOIN caisses c ON c.id_caisse = d.id_caisse
        WHERE d.date_depense BETWEEN ? AND ?
        ORDER BY d.date_depense DESC
    ";
    $stmt = $pdo->prepare($query);
    $stmt->execute([$f_date_debut . ' 00:00:00', $f_date_fin . ' 23:59:59']);
    $depenses = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log("Erreur récupération dépenses: " . $e->getMessage());
}

// ===== RAPPORTS ENVOYÉS PAR LE GESTIONNAIRE =====
$rapports = [];
try {
    $query = "
        SELECT 
            r.*,
            CONCAT(u.nom, ' ', u.prenom) as envoye_par,
            CASE WHEN r.lu = 1 THEN 'Lu' ELSE 'Non lu' END as statut_lecture
        FROM rapports_gestionnaire r
        LEFT JOIN utilisateurs u ON u.id_utilisateur = r.id_utilisateur
        ORDER BY r.date_creation DESC
    ";
    $stmt = $pdo->query($query);
    $rapports = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log("Erreur récupération rapports: " . $e->getMessage());
}

// ===== ÉLÈVES EN RETARD =====
$eleves_retard = [];
try {
    $query = "
        SELECT 
            e.$primary_key as id_eleve,
            e.matricule,
            e.nom,
            e.prenom,
            c.libelle as classe,
            c.frais_scolaire,
            COALESCE(SUM(p.montant_paye), 0) as total_paye,
            COALESCE(SUM(p.montant_total), 0) as total_facture,
            (COALESCE(SUM(p.montant_total), 0) - COALESCE(SUM(p.montant_paye), 0)) as montant_du,
            (SELECT MAX(date_paiement) FROM paiements WHERE id_eleve = e.$primary_key) as dernier_paiement,
            DATEDIFF(CURDATE(), (SELECT MAX(date_paiement) FROM paiements WHERE id_eleve = e.$primary_key)) as jours_retard
        FROM eleves e
        LEFT JOIN inscriptions i ON i.id_eleve = e.$primary_key
        LEFT JOIN classes c ON c.id_classe = i.id_classe
        LEFT JOIN paiements p ON p.id_eleve = e.$primary_key AND p.statut = 'valide'
        WHERE e.statut = 'ACTIF'
        GROUP BY e.$primary_key
        HAVING montant_du > 0
        ORDER BY montant_du DESC
        LIMIT 50
    ";
    $stmt = $pdo->query($query);
    $eleves_retard = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log("Erreur récupération élèves en retard: " . $e->getMessage());
}

// ===== SALAIRES EN RETARD =====
$salaires_retard = [];
try {
    $query = "
        SELECT 
            'enseignant' as type_personnel,
            e.id_enseignant as id_personnel,
            e.nom,
            e.prenom,
            e.salaire_base,
            COALESCE(SUM(p.montant_paye), 0) as total_paye,
            (e.salaire_base - COALESCE(SUM(p.montant_paye), 0)) as montant_du,
            (SELECT MAX(date_paiement) FROM paiements WHERE id_enseignant = e.id_enseignant) as dernier_paiement
        FROM enseignants e
        LEFT JOIN paiements p ON p.id_enseignant = e.id_enseignant AND p.statut = 'valide'
        WHERE e.actif = 1
        GROUP BY e.id_enseignant
        
        UNION ALL
        
        SELECT 
            'personnel' as type_personnel,
            p.id_personnel,
            p.nom,
            p.prenom,
            p.salaire_base,
            COALESCE(SUM(pa.montant_paye), 0) as total_paye,
            (p.salaire_base - COALESCE(SUM(pa.montant_paye), 0)) as montant_du,
            (SELECT MAX(date_paiement) FROM paiements WHERE id_personnel = p.id_personnel) as dernier_paiement
        FROM personnel_administratif p
        LEFT JOIN paiements pa ON pa.id_personnel = p.id_personnel AND pa.statut = 'valide'
        WHERE p.actif = 1
        GROUP BY p.id_personnel
        
        HAVING montant_du > 0
        ORDER BY montant_du DESC
        LIMIT 20
    ";
    $stmt = $pdo->query($query);
    $salaires_retard = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log("Erreur récupération salaires en retard: " . $e->getMessage());
}

// ===== PRÉVISIONS =====
$previsions = [];
try {
    // Recettes mensuelles
    $stmt = $pdo->query("
        SELECT 
            MONTH(date_paiement) as mois,
            SUM(montant_paye) as total_recettes
        FROM paiements
        WHERE statut = 'valide' 
        AND YEAR(date_paiement) = YEAR(CURDATE())
        GROUP BY MONTH(date_paiement)
        ORDER BY mois
    ");
    $recettes_mensuelles = $stmt->fetchAll();
    
    // Dépenses mensuelles
    $stmt = $pdo->query("
        SELECT 
            MONTH(date_depense) as mois,
            SUM(montant) as total_depenses
        FROM depenses
        WHERE YEAR(date_depense) = YEAR(CURDATE())
        GROUP BY MONTH(date_depense)
        ORDER BY mois
    ");
    $depenses_mensuelles = $stmt->fetchAll();
    
    // Masse salariale mensuelle
    $stmt = $pdo->query("SELECT COALESCE(SUM(salaire_base), 0) as masse_salariale FROM enseignants WHERE actif = 1");
    $masse_enseignants = (float)$stmt->fetch()['masse_salariale'];
    
    $stmt = $pdo->query("SELECT COALESCE(SUM(salaire_base), 0) as masse_salariale FROM personnel_administratif WHERE actif = 1");
    $masse_personnel = (float)$stmt->fetch()['masse_salariale'];
    
    $masse_salariale_mensuelle = $masse_enseignants + $masse_personnel;
    $charges_fixes = $masse_salariale_mensuelle * 0.15;
    
    $total_recettes_annee = (float)$pdo->query("SELECT COALESCE(SUM(montant_paye), 0) FROM paiements WHERE statut = 'valide' AND YEAR(date_paiement) = YEAR(CURDATE())")->fetchColumn();
    $total_depenses_annee = (float)$pdo->query("SELECT COALESCE(SUM(montant), 0) FROM depenses WHERE YEAR(date_depense) = YEAR(CURDATE())")->fetchColumn();
    
    $creances_douteuses = (float)$pdo->query("
        SELECT COALESCE(SUM(montant_total - montant_paye), 0)
        FROM paiements
        WHERE statut IN ('impaye', 'partiel')
        AND date_paiement < DATE_SUB(CURDATE(), INTERVAL 90 DAY)
    ")->fetchColumn();
    
    $previsions = [
        'recettes_mensuelles_moyenne' => $recettes_mensuelles,
        'depenses_mensuelles_moyenne' => $depenses_mensuelles,
        'masse_salariale_mensuelle' => $masse_salariale_mensuelle,
        'charges_fixes' => $charges_fixes,
        'total_recettes_annee' => $total_recettes_annee,
        'total_depenses_annee' => $total_depenses_annee,
        'benefice_net' => $total_recettes_annee - $total_depenses_annee - ($masse_salariale_mensuelle * 12) - ($charges_fixes * 12),
        'creances_douteuses' => $creances_douteuses,
        'taux_recouvrement' => $stats['objectif_annuel'] > 0 ? round(($total_recettes_annee / $stats['objectif_annuel']) * 100, 1) : 0
    ];
} catch (PDOException $e) {
    error_log("Erreur calcul prévisions: " . $e->getMessage());
}

// ===== FONCTIONS UTILITAIRES =====
function formatMontant(float $montant): string {
    return number_format($montant, 0, ',', ' ') . ' FCFA';
}

function getStatutBadge(string $statut): string {
    $badges = [
        'valide' => '<span class="badge-statut-b success">Payé</span>',
        'impaye' => '<span class="badge-statut-b danger">Impayé</span>',
        'partiel' => '<span class="badge-statut-b warning">Partiel</span>',
        'annule' => '<span class="badge-statut-b secondary">Annulé</span>',
        'en_attente' => '<span class="badge-statut-b warning">En attente</span>',
        'rejete' => '<span class="badge-statut-b danger">Rejeté</span>'
    ];
    return $badges[$statut] ?? '<span class="badge-statut-b secondary">' . $statut . '</span>';
}

function getStatutPaiementEleve(array $eleve): string {
    $total_facture = (float)($eleve['total_facture'] ?? 0);
    $total_paye = (float)($eleve['total_paye'] ?? 0);
    
    if ($total_facture <= 0) {
        return '<span class="badge-statut-b info">N/A</span>';
    } elseif ($total_paye >= $total_facture) {
        return '<span class="badge-statut-b success">À jour</span>';
    } elseif ($total_paye > 0) {
        return '<span class="badge-statut-b warning">Partiel</span>';
    } else {
        return '<span class="badge-statut-b danger">Impayé</span>';
    }
}

// Messages non lus
try {
    $stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE id_destinataire = ? AND lu = 0");
    $stmt->execute([$user_id]);
    $non_lus = (int)$stmt->fetch()['total'];
} catch (PDOException $e) {
    $non_lus = 0;
}

// Année active pour badge
$stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1");
$annee_active = $stmt->fetch();
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard Comptable - CSHA</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>

    <style>
        .fw-black { font-weight: 900 !important; }
        .min-w-0  { min-width: 0 !important; }
        @media (min-width: 992px) { main { margin-left: 260px !important; } }
        body { font-family: 'Inter', sans-serif; background: #F1F5F9; color: #1e293b; }

        /* Badges personnalisés */
        .badge-statut-b {
            display: inline-flex; align-items: center; gap: 5px;
            padding: 4px 12px; border-radius: 50rem;
            font-size: 0.7rem; font-weight: 700; text-transform: uppercase;
            white-space: nowrap;
        }
        .badge-statut-b.success   { background: #DCFCE7; color: #166534; }
        .badge-statut-b.danger    { background: #FEE2E2; color: #991B1B; }
        .badge-statut-b.warning   { background: #FEF3C7; color: #92400E; }
        .badge-statut-b.info      { background: #DBEAFE; color: #1E40AF; }
        .badge-statut-b.secondary { background: #E2E8F0; color: #475569; }

        /* KPI cards */
        .kpi-icon-b {
            width: 48px; height: 48px; border-radius: 12px;
            display: flex; align-items: center; justify-content: center;
            font-size: 1.2rem; color: white; flex-shrink: 0;
        }
        .kpi-icon-b.blue    { background: #1E3A8A; }
        .kpi-icon-b.green   { background: #22C55E; }
        .kpi-icon-b.red     { background: #EF4444; }
        .kpi-icon-b.orange  { background: #F59E0B; }
        .kpi-icon-b.purple  { background: #8B5CF6; }
        .kpi-icon-b.teal    { background: #14B8A6; }
        .kpi-icon-b.indigo  { background: #6366F1; }

        /* Annee badge */
        .annee-badge-b {
            display: inline-flex; align-items: center; gap: 8px;
            padding: 4px 16px; border-radius: 30px;
            background: linear-gradient(135deg, #F5C842, #FDE68A);
            color: #0A1628; font-size: 0.72rem; font-weight: 700;
        }
        .annee-badge-b .dot {
            width: 8px; height: 8px; background: #22C55E; border-radius: 50%;
            animation: pulse-dot 2s infinite;
        }
        @keyframes pulse-dot {
            0%, 100% { opacity: 1; transform: scale(1); }
            50% { opacity: 0.4; transform: scale(0.8); }
        }

        .fade-in { animation: fadeIn 0.5s ease; }
        @keyframes fadeIn { from{opacity:0;transform:translateY(10px)} to{opacity:1;transform:translateY(0)} }
    </style>
</head>
<body>

<div class="d-flex" style="min-height: 100vh;">

    <!-- SIDEBAR MOBILE -->
    <div class="offcanvas offcanvas-start text-white d-lg-none" tabindex="-1" id="sidebarMobile"
         style="background: linear-gradient(180deg, #0A1628 0%, #0D2449 100%); width: 280px;">
        <div class="offcanvas-header border-bottom border-white border-opacity-10">
            <div class="d-flex align-items-center gap-2">
                <div class="d-flex align-items-center justify-content-center rounded-3"
                     style="width: 40px; height: 40px; background: linear-gradient(135deg, #F5C842 0%, #FDE68A 100%);">
                    <i class="fas fa-graduation-cap" style="color: #0A1628;"></i>
                </div>
                <div class="lh-1">
                    <span class="d-block fw-bold text-white" style="font-family: 'Playfair Display', serif; font-size: 1rem;">Henri Asnath</span>
                    <span class="d-block text-uppercase fw-bold" style="color: #F5C842; font-size: 0.55rem; letter-spacing: 0.2em;">Centre Scolaire</span>
                </div>
            </div>
            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="offcanvas"></button>
        </div>
        <div class="offcanvas-body p-0">
            <div class="p-3">
                <div class="text-uppercase fw-bold px-3 mb-2" style="color: rgba(255,255,255,0.4); font-size: 0.6rem; letter-spacing: 1.2px;">Menu Principal</div>
                <a href="admin_comptable.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(245, 200, 66, 0.15); color: #F5C842; border-left: 3px solid #F5C842; font-size: 0.875rem;"><i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
                <a href="gestionnaire_rapports.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-file-alt" style="width: 20px; text-align: center;"></i> Rapports DAF</a>
                <a href="admin_paiements.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-money-bill-wave" style="width: 20px; text-align: center;"></i> Paiements</a>
                <a href="admin_inscriptions.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-user-plus" style="width: 20px; text-align: center;"></i> Inscriptions</a>
                <a href="admin_liste_eleves.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-users" style="width: 20px; text-align: center;"></i> Élèves</a>
                <a href="rapports_financiers.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-chart-line" style="width: 20px; text-align: center;"></i> Rapports</a>

                <div class="text-uppercase fw-bold px-3 mb-2 mt-3" style="color: rgba(255,255,255,0.4); font-size: 0.6rem; letter-spacing: 1.2px;">Gestion</div>
                <a href="suivi_dettes_soldes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-cash-register" style="width: 20px; text-align: center;"></i> Suivi des dettes</a>
                <a href="admin_messagerie.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-envelope" style="width: 20px; text-align: center;"></i> Messagerie</a>
                <a href="recus.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-receipt" style="width: 20px; text-align: center;"></i> Reçu</a>
                <a href="historiques.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-history" style="width: 20px; text-align: center;"></i> Journal d'activités</a>

                <div class="text-uppercase fw-bold px-3 mb-2 mt-3" style="color: rgba(255,255,255,0.4); font-size: 0.6rem; letter-spacing: 1.2px;">Finances</div>
                <a href="admin_impayes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-inbox" style="width: 20px; text-align: center;"></i> Impayés</a>
                <a href="admin_caisses.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-wallet" style="width: 20px; text-align: center;"></i> Caisse</a>

                <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mt-4 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
            </div>
        </div>
    </div>

    <!-- SIDEBAR DESKTOP -->
    <aside class="d-none d-lg-flex flex-column flex-shrink-0 text-white position-fixed top-0 start-0 h-100 overflow-auto"
           style="width: 260px; background: linear-gradient(180deg, #0A1628 0%, #0D2449 100%); z-index: 1030;">
        <div class="p-4 border-bottom border-white border-opacity-10">
            <div class="d-flex align-items-center gap-2">
                <div class="d-flex align-items-center justify-content-center rounded-3 flex-shrink-0"
                     style="width: 44px; height: 44px; background: linear-gradient(135deg, #F5C842 0%, #FDE68A 100%); box-shadow: 0 8px 20px rgba(245, 200, 66, 0.3);">
                    <i class="fas fa-graduation-cap" style="color: #0A1628; font-size: 1.1rem;"></i>
                </div>
                <div class="lh-1">
                    <span class="d-block fw-black text-white" style="font-family: 'Playfair Display', serif; font-size: 1.05rem;">Henri Asnath</span>
                    <span class="d-block text-uppercase fw-bold" style="color: #F5C842; font-size: 0.55rem; letter-spacing: 0.2em;">Centre Scolaire</span>
                </div>
            </div>
        </div>

        <div class="p-3 border-bottom border-white border-opacity-10">
            <div class="d-flex align-items-center gap-2 p-2 rounded-3 bg-white bg-opacity-10">
                <div class="d-flex align-items-center justify-content-center rounded-circle flex-shrink-0 fw-bold"
                     style="width: 38px; height: 38px; background: rgba(245, 200, 66, 0.2); color: #F5C842; border: 1px solid rgba(245, 200, 66, 0.4);">
                    <?= strtoupper(substr($user['nom'] ?? 'U', 0, 1)) ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= htmlspecialchars(($user['nom'] ?? '') . ' ' . ($user['prenom'] ?? '')) ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(245, 200, 66, 0.2); color: #FDE68A; font-size: 0.55rem;">
                        <?= htmlspecialchars($role_nom) ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <div class="text-uppercase fw-bold px-3 mb-2" style="color: rgba(255,255,255,0.4); font-size: 0.6rem; letter-spacing: 1.2px;">Menu Principal</div>
            <a href="admin_comptable.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(245, 200, 66, 0.15); color: #F5C842; border-left: 3px solid #F5C842; font-size: 0.875rem;"><i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
            <a href="gestionnaire_rapports.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-file-alt" style="width: 20px; text-align: center;"></i> Rapports DAF</a>
            <a href="admin_paiements.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-money-bill-wave" style="width: 20px; text-align: center;"></i> Paiements</a>
            <a href="admin_inscriptions.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-user-plus" style="width: 20px; text-align: center;"></i> Inscriptions</a>
            <a href="admin_liste_eleves.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-users" style="width: 20px; text-align: center;"></i> Élèves</a>
            <a href="admin_rapport_financier.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-chart-line" style="width: 20px; text-align: center;"></i> Rapports</a>

            <div class="text-uppercase fw-bold px-3 mb-2 mt-3" style="color: rgba(255,255,255,0.4); font-size: 0.6rem; letter-spacing: 1.2px;">Gestion</div>
            <a href="suivi_dettes_soldes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-cash-register" style="width: 20px; text-align: center;"></i> Suivi des dettes</a>
            <a href="admin_messagerie.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-envelope" style="width: 20px; text-align: center;"></i> Messagerie</a>
            <a href="recus.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-receipt" style="width: 20px; text-align: center;"></i> Reçu</a>
            <a href="historiques.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-history" style="width: 20px; text-align: center;"></i> Historique</a>

            <div class="text-uppercase fw-bold px-3 mb-2 mt-3" style="color: rgba(255,255,255,0.4); font-size: 0.6rem; letter-spacing: 1.2px;">Finances</div>
            <a href="admin_impayes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-inbox" style="width: 20px; text-align: center;"></i> Impayés</a>
            <a href="admin_caisses.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-wallet" style="width: 20px; text-align: center;"></i> Caisse</a>
              <a href="admin_depenses.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-wallet" style="width: 20px; text-align: center;"></i> Dépenses</a>
        </nav>

        <div class="p-3 border-top border-white border-opacity-10">
            <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
        </div>
    </aside>

    <!-- MAIN CONTENT -->
    <main class="flex-grow-1" style="min-width: 0;">
        <div class="p-3 p-lg-4">

            <!-- TOPBAR -->
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
                <div class="d-flex align-items-center gap-3">
                    <button class="btn d-lg-none border-0 p-2" type="button"
                            data-bs-toggle="offcanvas" data-bs-target="#sidebarMobile"
                            style="background: white; box-shadow: 0 2px 10px rgba(0,0,0,0.08);">
                        <i class="fas fa-bars" style="color: #0A1628; font-size: 1.2rem;"></i>
                    </button>
                    <div>
                        <h4 class="fw-black mb-1" style="font-family: 'Playfair Display', serif; color: #0A1628;">
                            <i class="fas fa-calculator me-2" style="color: #F5C842;"></i>
                            Dashboard Comptable
                            <span class="annee-badge-b ms-2">
                                <span class="dot"></span>
                                <?= $annee_active['libelle'] ?? 'Aucune année' ?>
                            </span>
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-school me-1" style="color: #F5C842;"></i>
                            Centre Scolaire Henri Asnath
                        </p>
                    </div>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <div class="d-flex align-items-center gap-2 px-3 py-1 rounded-pill" style="background: white; box-shadow: 0 2px 10px rgba(0,0,0,0.06);">
                        <div class="d-flex align-items-center justify-content-center rounded-circle fw-bold"
                             style="width: 36px; height: 36px; background: #1E3A8A; color: white; border: 2px solid #F5C842;">
                            <?= strtoupper(substr($user['nom'] ?? 'U', 0, 1)) ?>
                        </div>
                        <div class="lh-1 d-none d-md-block">
                            <div class="fw-semibold" style="font-size: 0.82rem; color: #0A1628;"><?= htmlspecialchars($user['nom'] ?? '') ?> <?= htmlspecialchars($user['prenom'] ?? '') ?></div>
                            <div class="text-secondary" style="font-size: 0.7rem;"><?= htmlspecialchars($role_nom) ?></div>
                        </div>
                    </div>
                    <a href="logout.php" class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(220, 38, 38, 0.08); color: #DC2626; border: 1px solid rgba(220, 38, 38, 0.15); padding: 8px 18px;">
                        <i class="fas fa-sign-out-alt me-1"></i> Déconnexion
                    </a>
                </div>
            </div>

            <!-- Messages flash -->
            <?php if(isset($message) && !empty($message)): ?>
                <div class="alert alert-success alert-dismissible fade show rounded-4 border-0 shadow-sm" role="alert">
                    <i class="fas fa-check-circle me-1"></i> <?= $message ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>
            <?php if(isset($erreur) && !empty($erreur)): ?>
                <div class="alert alert-danger alert-dismissible fade show rounded-4 border-0 shadow-sm" role="alert">
                    <i class="fas fa-exclamation-circle me-1"></i> <?= $erreur ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <!-- STATS 1 -->
            <div class="row g-3 mb-3 fade-in">
                <div class="col-6 col-md-4 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="kpi-icon-b blue mb-2"><i class="fas fa-users"></i></div>
                        <div class="fw-black" style="font-size: 1.5rem; color: #0A1628;"><?= $stats['total_eleves'] ?></div>
                        <div class="small text-secondary fw-semibold">Total Élèves</div>
                    </div>
                </div>
                <div class="col-6 col-md-4 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="kpi-icon-b green mb-2"><i class="fas fa-check-circle"></i></div>
                        <div class="fw-black" style="font-size: 1.5rem; color: #0A1628;"><?= $stats['eleves_payes'] ?></div>
                        <div class="small text-secondary fw-semibold">Élèves Payés</div>
                    </div>
                </div>
                <div class="col-6 col-md-4 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="kpi-icon-b red mb-2"><i class="fas fa-times-circle"></i></div>
                        <div class="fw-black" style="font-size: 1.5rem; color: #0A1628;"><?= $stats['eleves_impayes'] ?></div>
                        <div class="small text-secondary fw-semibold">Élèves Impayés</div>
                    </div>
                </div>
                <div class="col-6 col-md-4 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="kpi-icon-b orange mb-2"><i class="fas fa-exclamation-triangle"></i></div>
                        <div class="fw-black" style="font-size: 1.5rem; color: #0A1628;"><?= $stats['eleves_retard'] ?></div>
                        <div class="small text-secondary fw-semibold">Élèves en Retard</div>
                    </div>
                </div>
                <div class="col-6 col-md-4 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="kpi-icon-b purple mb-2"><i class="fas fa-coins"></i></div>
                        <div class="fw-black" style="font-size: 1rem; color: #0A1628;"><?= formatMontant($stats['total_collecte']) ?></div>
                        <div class="small text-secondary fw-semibold">Total Collecté</div>
                    </div>
                </div>
                <div class="col-6 col-md-4 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="kpi-icon-b red mb-2"><i class="fas fa-hand-holding-usd"></i></div>
                        <div class="fw-black" style="font-size: 1rem; color: #0A1628;"><?= formatMontant($stats['total_du']) ?></div>
                        <div class="small text-secondary fw-semibold">Total Dû</div>
                    </div>
                </div>
                <div class="col-6 col-md-4 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="kpi-icon-b teal mb-2"><i class="fas fa-chart-line"></i></div>
                        <div class="fw-black" style="font-size: 1.5rem; color: #0A1628;"><?= $stats['taux_recouvrement'] ?>%</div>
                        <div class="small text-secondary fw-semibold">Taux Recouvrement</div>
                    </div>
                </div>
                <div class="col-6 col-md-4 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="kpi-icon-b indigo mb-2"><i class="fas fa-calculator"></i></div>
                        <div class="fw-black" style="font-size: 1rem; color: #0A1628;"><?= formatMontant($stats['moyenne_paiement']) ?></div>
                        <div class="small text-secondary fw-semibold">Moyenne/Élève</div>
                    </div>
                </div>
            </div>

            <!-- STATS DEPENSES -->
            <div class="row g-3 mb-4 fade-in">
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="kpi-icon-b red mb-2"><i class="fas fa-file-invoice-dollar"></i></div>
                        <div class="fw-black" style="font-size: 1rem; color: #0A1628;"><?= formatMontant($stats['total_depenses']) ?></div>
                        <div class="small text-secondary fw-semibold">Total Dépenses</div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="kpi-icon-b orange mb-2"><i class="fas fa-clock"></i></div>
                        <div class="fw-black" style="font-size: 1rem; color: #0A1628;"><?= formatMontant($stats['depenses_en_attente']) ?></div>
                        <div class="small text-secondary fw-semibold">En attente</div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="kpi-icon-b blue mb-2"><i class="fas fa-check-circle"></i></div>
                        <div class="fw-black" style="font-size: 1rem; color: #0A1628;"><?= formatMontant($stats['depenses_validees']) ?></div>
                        <div class="small text-secondary fw-semibold">Validées</div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="kpi-icon-b green mb-2"><i class="fas fa-money-bill-wave"></i></div>
                        <div class="fw-black" style="font-size: 1rem; color: #0A1628;"><?= formatMontant($stats['depenses_payees']) ?></div>
                        <div class="small text-secondary fw-semibold">Payées</div>
                    </div>
                </div>
            </div>

            <!-- TABS -->
            <ul class="nav nav-pills flex-wrap gap-2 mb-4 fade-in" style="border-bottom: 2px solid #E2E8F0; padding-bottom: 12px;">
                <li class="nav-item"><button class="nav-link active rounded-pill fw-semibold" data-tab="eleves" onclick="showTab('eleves', this)">Élèves</button></li>
                <li class="nav-item"><button class="nav-link rounded-pill fw-semibold" data-tab="historique" onclick="showTab('historique', this)">Historique Paiements</button></li>
                <li class="nav-item"><button class="nav-link rounded-pill fw-semibold" data-tab="rapport" onclick="showTab('rapport', this)">Rapport Journalier</button></li>
                <li class="nav-item"><button class="nav-link rounded-pill fw-semibold" data-tab="depenses" onclick="showTab('depenses', this)">Dépenses</button></li>
                <li class="nav-item"><button class="nav-link rounded-pill fw-semibold" data-tab="rapports" onclick="showTab('rapports', this)">Rapports</button></li>
                <li class="nav-item"><button class="nav-link rounded-pill fw-semibold" data-tab="eleves_retard" onclick="showTab('eleves_retard', this)">Élèves en Retard</button></li>
                <li class="nav-item"><button class="nav-link rounded-pill fw-semibold" data-tab="salaires_retard" onclick="showTab('salaires_retard', this)">Salaires en Retard</button></li>
                <li class="nav-item"><button class="nav-link rounded-pill fw-semibold" data-tab="previsions" onclick="showTab('previsions', this)">Prévisions</button></li>
                <li class="nav-item"><button class="nav-link rounded-pill fw-semibold" data-tab="problemes" onclick="showTab('problemes', this)">Problèmes Financiers</button></li>
            </ul>

            <style>
                .nav-pills .nav-link { color: #64748B; background: transparent; padding: 8px 18px; border: none; font-size: 0.82rem; }
                .nav-pills .nav-link:hover { background: #E2E8F0; color: #0A1628; }
                .nav-pills .nav-link.active { background: #0A1628; color: white; }
            </style>

            <!-- Tab: Élèves -->
            <div id="eleves" class="tab-content-p active fade-in">
                <div class="card border-0 rounded-4 shadow-sm mb-4">
                    <div class="card-body p-4">
                        <h6 class="fw-bold mb-3" style="color: #0A1628;">
                            <i class="fas fa-users me-2" style="color: #F5C842;"></i> Liste des Élèves par Statut Paiement
                        </h6>
                        <div class="p-3 rounded-3 mb-3" style="background: #F8FAFC;">
                            <form class="row g-2 align-items-end" method="GET">
                                <div class="col-md-3">
                                    <label class="form-label fw-semibold small">Date Début</label>
                                    <input type="date" name="date_debut" class="form-control rounded-3" value="<?= $f_date_debut ?>">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label fw-semibold small">Date Fin</label>
                                    <input type="date" name="date_fin" class="form-control rounded-3" value="<?= $f_date_fin ?>">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label fw-semibold small">Classe</label>
                                    <select name="classe" class="form-select rounded-3">
                                        <option value="0">Toutes les classes</option>
                                        <?php foreach($classes as $classe): ?>
                                            <option value="<?= $classe['id_classe'] ?>" <?= $f_classe == $classe['id_classe'] ? 'selected' : '' ?>>
                                                <?= htmlspecialchars($classe['niveau_libelle'] ?? '') ?> - <?= htmlspecialchars($classe['libelle']) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-3">
                                    <button type="submit" class="btn rounded-pill fw-semibold w-100" style="background: #0A1628; color: white; border: none;">
                                        <i class="fas fa-filter me-1"></i> Filtrer
                                    </button>
                                </div>
                            </form>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Matricule</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Élève</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Classe</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Frais Scolaire</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Total Payé</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Reste à Payer</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Statut</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Dernier Paiement</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if(empty($eleves_financiers)): ?>
                                        <tr><td colspan="8" class="text-center py-5 text-secondary"><i class="fas fa-inbox" style="font-size: 2.5rem; color: #CBD5E1;"></i><p class="mt-2 mb-0">Aucun élève trouvé</p></td></tr>
                                    <?php else: ?>
                                        <?php foreach($eleves_financiers as $eleve): ?>
                                        <tr>
                                            <td class="text-secondary small"><?= htmlspecialchars($eleve['matricule']) ?></td>
                                            <td><strong style="color: #0A1628;"><?= htmlspecialchars($eleve['nom']) ?></strong><br><small class="text-secondary"><?= htmlspecialchars($eleve['prenom']) ?></small></td>
                                            <td class="text-secondary small"><?= htmlspecialchars($eleve['classe'] ?? '-') ?></td>
                                            <td><?= formatMontant($eleve['frais_scolaire'] ?? 0) ?></td>
                                            <td style="color: #22C55E; font-weight: 600;"><?= formatMontant($eleve['total_paye']) ?></td>
                                            <td style="color: #DC2626; font-weight: 600;"><?= formatMontant($eleve['montant_du'] ?? 0) ?></td>
                                            <td><?= getStatutPaiementEleve($eleve) ?></td>
                                            <td class="text-secondary small"><?= $eleve['dernier_paiement'] ? date('d/m/Y', strtotime($eleve['dernier_paiement'])) : '-' ?></td>
                                        </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Tab: Historique Paiements -->
            <div id="historique" class="tab-content-p fade-in">
                <div class="card border-0 rounded-4 shadow-sm mb-4">
                    <div class="card-body p-4">
                        <h6 class="fw-bold mb-3" style="color: #0A1628;">
                            <i class="fas fa-history me-2" style="color: #F5C842;"></i> Historique des Paiements
                        </h6>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Date</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">N° Reçu</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Élève</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Montant</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Type Frais</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Caisse</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Statut</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Reçu Par</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if(empty($historique_paiements)): ?>
                                        <tr><td colspan="8" class="text-center py-5 text-secondary"><i class="fas fa-inbox" style="font-size: 2.5rem; color: #CBD5E1;"></i><p class="mt-2 mb-0">Aucun paiement trouvé</p></td></tr>
                                    <?php else: ?>
                                        <?php foreach($historique_paiements as $paiement): ?>
                                        <tr>
                                            <td class="text-secondary small"><?= date('d/m/Y H:i', strtotime($paiement['date_paiement'])) ?></td>
                                            <td><span style="font-family: monospace; color: #1E3A8A; font-weight: 600;"><?= htmlspecialchars($paiement['numero_recu']) ?></span></td>
                                            <td><strong style="color: #0A1628;"><?= htmlspecialchars($paiement['nom']) ?></strong><br><small class="text-secondary"><?= htmlspecialchars($paiement['prenom']) ?></small></td>
                                            <td style="color: #22C55E; font-weight: 600;"><?= formatMontant($paiement['montant_paye']) ?></td>
                                            <td class="text-secondary small"><?= htmlspecialchars($paiement['type_frais'] ?? '-') ?></td>
                                            <td class="text-secondary small"><?= htmlspecialchars($paiement['caisse_nom'] ?? '-') ?></td>
                                            <td><?= getStatutBadge($paiement['statut']) ?></td>
                                            <td class="text-secondary small"><?= htmlspecialchars($paiement['recu_par'] ?? '-') ?></td>
                                        </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Tab: Rapport Journalier -->
            <div id="rapport" class="tab-content-p fade-in">
                <div class="card border-0 rounded-4 shadow-sm mb-4">
                    <div class="card-body p-4">
                        <h6 class="fw-bold mb-3" style="color: #0A1628;">
                            <i class="fas fa-chart-bar me-2" style="color: #F5C842;"></i> Rapport Journalier
                        </h6>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Date</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Nb Paiements</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Montant Total</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Nb Élèves</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Nb Caisses</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if(empty($rapport_journalier)): ?>
                                        <tr><td colspan="5" class="text-center py-5 text-secondary"><i class="fas fa-inbox" style="font-size: 2.5rem; color: #CBD5E1;"></i><p class="mt-2 mb-0">Aucune donnée pour cette période</p></td></tr>
                                    <?php else: ?>
                                        <?php foreach($rapport_journalier as $rapport): ?>
                                        <tr>
                                            <td class="text-secondary small"><?= date('d/m/Y', strtotime($rapport['date'])) ?></td>
                                            <td><?= $rapport['nb_paiements'] ?></td>
                                            <td style="color: #22C55E; font-weight: 600;"><?= formatMontant($rapport['total_montant']) ?></td>
                                            <td><?= $rapport['nb_eleves'] ?></td>
                                            <td><?= $rapport['nb_caisses'] ?></td>
                                        </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Tab: Dépenses -->
            <div id="depenses" class="tab-content-p fade-in">
                <div class="card border-0 rounded-4 shadow-sm mb-4">
                    <div class="card-body p-4">
                        <h6 class="fw-bold mb-3" style="color: #0A1628;">
                            <i class="fas fa-receipt me-2" style="color: #F5C842;"></i> Toutes les Dépenses
                        </h6>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Date</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Titre</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Montant</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Catégorie</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Caisse</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Créé par</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Validé par</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Statut</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if(empty($depenses)): ?>
                                        <tr><td colspan="8" class="text-center py-5 text-secondary"><i class="fas fa-inbox" style="font-size: 2.5rem; color: #CBD5E1;"></i><p class="mt-2 mb-0">Aucune dépense trouvée</p></td></tr>
                                    <?php else: ?>
                                        <?php foreach($depenses as $depense): ?>
                                        <tr>
                                            <td class="text-secondary small"><?= date('d/m/Y', strtotime($depense['date_depense'])) ?></td>
                                            <td><strong style="color: #0A1628;"><?= htmlspecialchars($depense['titre']) ?></strong></td>
                                            <td style="color: #DC2626; font-weight: 600;"><?= formatMontant($depense['montant']) ?></td>
                                            <td class="text-secondary small"><?= htmlspecialchars($depense['categorie'] ?? '-') ?></td>
                                            <td class="text-secondary small"><?= htmlspecialchars($depense['caisse_nom'] ?? '-') ?></td>
                                            <td class="text-secondary small"><?= htmlspecialchars($depense['cree_par'] ?? '-') ?></td>
                                            <td class="text-secondary small"><?= htmlspecialchars($depense['valide_par'] ?? '-') ?></td>
                                            <td><?= getStatutBadge($depense['statut']) ?></td>
                                        </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Tab: Rapports -->
            <div id="rapports" class="tab-content-p fade-in">
                <div class="card border-0 rounded-4 shadow-sm mb-4">
                    <div class="card-body p-4">
                        <h6 class="fw-bold mb-3" style="color: #0A1628;">
                            <i class="fas fa-file-alt me-2" style="color: #F5C842;"></i> Rapports envoyés par les gestionnaires
                        </h6>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Date</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Titre</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Type</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Destinataire</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Envoyé par</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Statut lecture</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if(empty($rapports)): ?>
                                        <tr><td colspan="6" class="text-center py-5 text-secondary"><i class="fas fa-inbox" style="font-size: 2.5rem; color: #CBD5E1;"></i><p class="mt-2 mb-0">Aucun rapport envoyé</p></td></tr>
                                    <?php else: ?>
                                        <?php foreach($rapports as $rapport): ?>
                                        <tr>
                                            <td class="text-secondary small"><?= date('d/m/Y H:i', strtotime($rapport['date_creation'])) ?></td>
                                            <td><strong style="color: #0A1628;"><?= htmlspecialchars($rapport['titre']) ?></strong></td>
                                            <td class="text-secondary small"><?= htmlspecialchars($rapport['type_rapport']) ?></td>
                                            <td><span class="badge-statut-b info"><?= htmlspecialchars($rapport['destinataire']) ?></span></td>
                                            <td class="text-secondary small"><?= htmlspecialchars($rapport['envoye_par'] ?? '-') ?></td>
                                            <td class="text-secondary small"><?= $rapport['statut_lecture'] ?></td>
                                        </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Tab: Élèves en Retard -->
            <div id="eleves_retard" class="tab-content-p fade-in">
                <div class="card border-0 rounded-4 shadow-sm mb-4">
                    <div class="card-body p-4">
                        <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                            <h6 class="fw-bold mb-0" style="color: #0A1628;">
                                <i class="fas fa-exclamation-circle me-2" style="color: #F5C842;"></i> Élèves en Retard de Paiement
                            </h6>
                            <span class="badge-statut-b danger"><?= count($eleves_retard) ?> élèves</span>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Matricule</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Élève</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Classe</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Total Facturé</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Total Payé</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Montant Dû</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Dernier Paiement</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Jours Retard</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if(empty($eleves_retard)): ?>
                                        <tr><td colspan="9" class="text-center py-5 text-secondary"><i class="fas fa-check-circle" style="font-size: 2.5rem; color: #22C55E;"></i><p class="mt-2 mb-0">Aucun élève en retard</p></td></tr>
                                    <?php else: ?>
                                        <?php foreach($eleves_retard as $eleve): ?>
                                        <tr>
                                            <td class="text-secondary small"><?= htmlspecialchars($eleve['matricule']) ?></td>
                                            <td><strong style="color: #0A1628;"><?= htmlspecialchars($eleve['nom'] . ' ' . $eleve['prenom']) ?></strong></td>
                                            <td class="text-secondary small"><?= htmlspecialchars($eleve['classe']) ?></td>
                                            <td><?= formatMontant($eleve['total_facture']) ?></td>
                                            <td style="color: #22C55E;"><?= formatMontant($eleve['total_paye']) ?></td>
                                            <td style="color: #DC2626; font-weight: 600;"><?= formatMontant($eleve['montant_du']) ?></td>
                                            <td class="text-secondary small"><?= $eleve['dernier_paiement'] ? date('d/m/Y', strtotime($eleve['dernier_paiement'])) : 'Jamais' ?></td>
                                            <td><span class="badge-statut-b <?= $eleve['jours_retard'] > 30 ? 'danger' : 'warning' ?>"><?= $eleve['jours_retard'] ?> jours</span></td>
                                            <td class="text-end">
                                                <a href="admin_paiements.php?search=<?= urlencode($eleve['matricule']) ?>" class="btn btn-sm rounded-pill fw-semibold"
                                                   style="background: #0A1628; color: white; border: none;">
                                                    <i class="fas fa-eye me-1"></i> Voir
                                                </a>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Tab: Salaires en Retard -->
            <div id="salaires_retard" class="tab-content-p fade-in">
                <div class="card border-0 rounded-4 shadow-sm mb-4">
                    <div class="card-body p-4">
                        <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                            <h6 class="fw-bold mb-0" style="color: #0A1628;">
                                <i class="fas fa-money-bill-wave me-2" style="color: #F5C842;"></i> Salaires en Retard
                            </h6>
                            <span class="badge-statut-b danger"><?= count($salaires_retard) ?> personnes</span>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Type</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Nom</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Salaire Base</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Total Payé</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Montant Dû</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Dernier Paiement</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if(empty($salaires_retard)): ?>
                                        <tr><td colspan="7" class="text-center py-5 text-secondary"><i class="fas fa-check-circle" style="font-size: 2.5rem; color: #22C55E;"></i><p class="mt-2 mb-0">Aucun salaire en retard</p></td></tr>
                                    <?php else: ?>
                                        <?php foreach($salaires_retard as $salaire): ?>
                                        <tr>
                                            <td><span class="badge-statut-b <?= $salaire['type_personnel'] === 'enseignant' ? 'info' : 'secondary' ?>"><?= ucfirst($salaire['type_personnel']) ?></span></td>
                                            <td><strong style="color: #0A1628;"><?= htmlspecialchars($salaire['nom'] . ' ' . $salaire['prenom']) ?></strong></td>
                                            <td><?= formatMontant($salaire['salaire_base']) ?></td>
                                            <td style="color: #22C55E;"><?= formatMontant($salaire['total_paye']) ?></td>
                                            <td style="color: #DC2626; font-weight: 600;"><?= formatMontant($salaire['montant_du']) ?></td>
                                            <td class="text-secondary small"><?= $salaire['dernier_paiement'] ? date('d/m/Y', strtotime($salaire['dernier_paiement'])) : 'Jamais' ?></td>
                                            <td class="text-end">
                                                <a href="admin_salaire.php" class="btn btn-sm rounded-pill fw-semibold"
                                                   style="background: #0A1628; color: white; border: none;">
                                                    <i class="fas fa-edit me-1"></i> Gérer
                                                </a>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Tab: Prévisions -->
            <div id="previsions" class="tab-content-p fade-in">
                <div class="row g-3 mb-4">
                    <div class="col-lg-8">
                        <div class="card border-0 rounded-4 shadow-sm h-100">
                            <div class="card-body p-4">
                                <h6 class="fw-bold mb-3" style="color: #0A1628;">
                                    <i class="fas fa-chart-line me-2" style="color: #F5C842;"></i> Prévisions Financières Annuelles
                                </h6>
                                <div class="row g-3">
                                    <div class="col-md-6">
                                        <div class="p-3 rounded-3 h-100" style="background: #DCFCE7;">
                                            <div class="d-flex align-items-center gap-2 mb-2">
                                                <i class="fas fa-arrow-up" style="color: #166534; font-size: 1.3rem;"></i>
                                                <div class="fw-bold small" style="color: #166534;">Recettes Annuelles</div>
                                            </div>
                                            <div class="fw-black" style="font-size: 1.1rem; color: #166534;"><?= formatMontant($previsions['total_recettes_annee'] ?? 0) ?></div>
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="p-3 rounded-3 h-100" style="background: #FEE2E2;">
                                            <div class="d-flex align-items-center gap-2 mb-2">
                                                <i class="fas fa-arrow-down" style="color: #991B1B; font-size: 1.3rem;"></i>
                                                <div class="fw-bold small" style="color: #991B1B;">Dépenses Annuelles</div>
                                            </div>
                                            <div class="fw-black" style="font-size: 1.1rem; color: #991B1B;"><?= formatMontant($previsions['total_depenses_annee'] ?? 0) ?></div>
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="p-3 rounded-3 h-100" style="background: #DBEAFE;">
                                            <div class="d-flex align-items-center gap-2 mb-2">
                                                <i class="fas fa-users" style="color: #1E40AF; font-size: 1.3rem;"></i>
                                                <div class="fw-bold small" style="color: #1E40AF;">Masse Salariale Mensuelle</div>
                                            </div>
                                            <div class="fw-black" style="font-size: 1.1rem; color: #1E40AF;"><?= formatMontant($previsions['masse_salariale_mensuelle'] ?? 0) ?></div>
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="p-3 rounded-3 h-100" style="background: #FEF3C7;">
                                            <div class="d-flex align-items-center gap-2 mb-2">
                                                <i class="fas fa-bolt" style="color: #92400E; font-size: 1.3rem;"></i>
                                                <div class="fw-bold small" style="color: #92400E;">Charges Fixes Mensuelles</div>
                                            </div>
                                            <div class="fw-black" style="font-size: 1.1rem; color: #92400E;"><?= formatMontant($previsions['charges_fixes'] ?? 0) ?></div>
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="p-3 rounded-3 h-100" style="background: <?= ($previsions['benefice_net'] ?? 0) >= 0 ? '#DCFCE7' : '#FEE2E2' ?>;">
                                            <div class="d-flex align-items-center gap-2 mb-2">
                                                <i class="fas fa-balance-scale" style="color: <?= ($previsions['benefice_net'] ?? 0) >= 0 ? '#166534' : '#991B1B' ?>; font-size: 1.3rem;"></i>
                                                <div class="fw-bold small" style="color: <?= ($previsions['benefice_net'] ?? 0) >= 0 ? '#166534' : '#991B1B' ?>;">Bénéfice Net Estimé</div>
                                            </div>
                                            <div class="fw-black" style="font-size: 1.1rem; color: <?= ($previsions['benefice_net'] ?? 0) >= 0 ? '#166534' : '#991B1B' ?>;"><?= formatMontant($previsions['benefice_net'] ?? 0) ?></div>
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="p-3 rounded-3 h-100" style="background: #E9D5FF;">
                                            <div class="d-flex align-items-center gap-2 mb-2">
                                                <i class="fas fa-percentage" style="color: #6D28D9; font-size: 1.3rem;"></i>
                                                <div class="fw-bold small" style="color: #6D28D9;">Taux de Recouvrement</div>
                                            </div>
                                            <div class="fw-black" style="font-size: 1.1rem; color: #6D28D9;"><?= $previsions['taux_recouvrement'] ?? 0 ?>%</div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-lg-4">
                        <div class="card border-0 rounded-4 shadow-sm h-100">
                            <div class="card-body p-4">
                                <h6 class="fw-bold mb-3" style="color: #0A1628;">
                                    <i class="fas fa-exclamation-triangle me-2" style="color: #F5C842;"></i> Analyse des Risques
                                </h6>
                                <div class="mb-4">
                                    <h4 class="small text-secondary fw-bold mb-2">Créances Douteuses</h4>
                                    <div class="fw-black" style="font-size: 1.4rem; color: #DC2626;"><?= formatMontant($previsions['creances_douteuses'] ?? 0) ?></div>
                                    <p class="small text-secondary mt-1 mb-0">Impayés de plus de 90 jours</p>
                                </div>
                                <div class="mb-3">
                                    <h4 class="small text-secondary fw-bold mb-2">Recettes Mensuelles Moyennes</h4>
                                    <?php if(!empty($previsions['recettes_mensuelles_moyenne'])): ?>
                                        <?php foreach($previsions['recettes_mensuelles_moyenne'] as $recette): ?>
                                            <div class="d-flex justify-content-between py-2 border-bottom">
                                                <span class="small"><?= date('F', mktime(0, 0, 0, $recette['mois'], 1)) ?></span>
                                                <span class="fw-bold small"><?= formatMontant($recette['total_recettes']) ?></span>
                                            </div>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <p class="small text-secondary mb-0">Aucune donnée disponible</p>
                                    <?php endif; ?>
                                </div>
                                <div>
                                    <h4 class="small text-secondary fw-bold mb-2">Dépenses Mensuelles Moyennes</h4>
                                    <?php if(!empty($previsions['depenses_mensuelles_moyenne'])): ?>
                                        <?php foreach($previsions['depenses_mensuelles_moyenne'] as $depense): ?>
                                            <div class="d-flex justify-content-between py-2 border-bottom">
                                                <span class="small"><?= date('F', mktime(0, 0, 0, $depense['mois'], 1)) ?></span>
                                                <span class="fw-bold small"><?= formatMontant($depense['total_depenses']) ?></span>
                                            </div>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <p class="small text-secondary mb-0">Aucune donnée disponible</p>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Tab: Problèmes Financiers -->
            <div id="problemes" class="tab-content-p fade-in">
                <div class="card border-0 rounded-4 shadow-sm mb-4">
                    <div class="card-body p-4">
                        <h6 class="fw-bold mb-3" style="color: #0A1628;">
                            <i class="fas fa-exclamation-triangle me-2" style="color: #F5C842;"></i> Problèmes Financiers par Famille
                        </h6>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Famille</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Nb Enfants</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Total Dû</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Impayés</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Partiels</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if(empty($problemes_familles)): ?>
                                        <tr><td colspan="6" class="text-center py-5 text-secondary"><i class="fas fa-check-circle" style="font-size: 2.5rem; color: #22C55E;"></i><p class="mt-2 mb-0">Aucun problème financier détecté</p></td></tr>
                                    <?php else: ?>
                                        <?php foreach($problemes_familles as $probleme): ?>
                                        <tr>
                                            <td><strong style="color: #0A1628;"><?= htmlspecialchars($probleme['nom_famille']) ?></strong></td>
                                            <td><?= $probleme['nb_enfants'] ?></td>
                                            <td style="color: #DC2626; font-weight: 600;"><?= formatMontant($probleme['total_du']) ?></td>
                                            <td><span class="badge-statut-b danger"><?= $probleme['nb_impayes'] ?></span></td>
                                            <td><span class="badge-statut-b warning"><?= $probleme['nb_partiels'] ?></span></td>
                                            <td class="text-end">
                                                <a href="admin_paiements.php?search=<?= urlencode($probleme['nom_famille']) ?>" class="btn btn-sm rounded-pill fw-semibold"
                                                   style="background: #0A1628; color: white; border: none;">
                                                    <i class="fas fa-eye me-1"></i> Voir
                                                </a>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <!-- FOOTER -->
            <div class="text-center text-secondary py-4 mt-4 border-top">
                <small>&copy; <?= date('Y') ?> <span style="font-family: 'Playfair Display', serif; font-weight: 700; color: #1E3A8A;">Centre Scolaire Henri Asnath</span> — Tous droits réservés</small>
            </div>

        </div>
    </main>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
    function showTab(tabId, element) {
        document.querySelectorAll('.tab-content-p').forEach(content => {
            content.classList.remove('active');
            content.style.display = 'none';
        });
        document.querySelectorAll('.nav-pills .nav-link').forEach(tab => {
            tab.classList.remove('active');
        });
        const target = document.getElementById(tabId);
        if (target) {
            target.classList.add('active');
            target.style.display = 'block';
        }
        if (element) element.classList.add('active');
    }

    // Initialisation : afficher le premier onglet
    document.addEventListener('DOMContentLoaded', function() {
        document.querySelectorAll('.tab-content-p').forEach(content => {
            content.style.display = content.classList.contains('active') ? 'block' : 'none';
        });
    });
</script>
</body>
</html>