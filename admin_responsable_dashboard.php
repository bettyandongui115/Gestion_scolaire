<?php
// admin_responsable_dashboard.php - Tableau de bord Responsable Pédagogique
session_start();

// Vérifier si l'utilisateur est connecté
if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// ===== DÉTERMINER LE TYPE D'UTILISATEUR =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';
$user_id = $_SESSION['user_id'];

$acces_autorise = false;
$roles_autorises = ['RESPONSABLE_PEDAGOGIQUE', 'DIRECTEUR_ETUDES', 'PROMOTEUR', 'DG', 'DGA'];

// Vérifier les autorisations
if($type_utilisateur == 'utilisateur') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role 
        FROM utilisateurs u 
        JOIN roles r ON u.id_role = r.id_role 
        WHERE u.id_utilisateur = ?
    ");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch();
    
    if($role && in_array($role['nom_role'], $roles_autorises)) {
        $acces_autorise = true;
        $role_nom = $role['nom_role'];
    }
} elseif($type_utilisateur == 'personnel') {
    $stmt = $pdo->prepare("
        SELECT p.*, r.nom_role
        FROM personnel_administratif p
        LEFT JOIN roles r ON p.id_role = r.id_role
        WHERE p.id_personnel = ? AND p.actif = 1
    ");
    $stmt->execute([$user_id]);
    $personnel = $stmt->fetch();
    
    if($personnel && in_array($personnel['nom_role'], $roles_autorises)) {
        $acces_autorise = true;
        $role_nom = $personnel['nom_role'];
        $_SESSION['nom'] = $personnel['nom'];
        $_SESSION['prenom'] = $personnel['prenom'];
        $_SESSION['email'] = $personnel['email'];
        $_SESSION['role_nom'] = $personnel['nom_role'];
    }
}

if(!$acces_autorise) {
    header('Location: acces_refuse.php');
    exit;
}

// ===== DÉTERMINER LE TYPE D'ÉTABLISSEMENT DU RESPONSABLE =====
$type_etablissement_responsable = null;
$type_libelle = '';
$type_couleur = '';
$type_icone = '';

// Récupérer le type d'établissement du responsable depuis la table personnel_administratif
$type_personnel = $personnel['type_etablissement'] ?? '';

if($type_personnel) {
    $libelle = strtolower($type_personnel);
    
    if(strpos($libelle, 'crèche') !== false || strpos($libelle, 'creche') !== false) {
        $type_etablissement_responsable = 'creche';
        $type_libelle = 'Crèche';
        $type_couleur = '#9C27B0';
        $type_icone = 'fa-baby';
    } elseif(strpos($libelle, 'préscolaire') !== false || strpos($libelle, 'prescolaire') !== false) {
        $type_etablissement_responsable = 'prescolaire';
        $type_libelle = 'Préscolaire';
        $type_couleur = '#FF6B6B';
        $type_icone = 'fa-child';
    } elseif(strpos($libelle, 'collège') !== false || strpos($libelle, 'college') !== false) {
        $type_etablissement_responsable = 'college';
        $type_libelle = 'Collège';
        $type_couleur = '#2196F3';
        $type_icone = 'fa-university';
    } elseif(strpos($libelle, 'lycée') !== false) {
        $type_etablissement_responsable = 'lycee';
        $type_libelle = 'Lycée';
        $type_couleur = '#FF9800';
        $type_icone = 'fa-school';
    } else {
        $type_etablissement_responsable = 'primaire';
        $type_libelle = 'Primaire';
        $type_couleur = '#4CAF50';
        $type_icone = 'fa-book-reader';
    }
}

// Si aucun type détecté, utiliser une valeur par défaut
if(!$type_etablissement_responsable) {
    $type_etablissement_responsable = 'primaire';
    $type_libelle = 'Primaire';
    $type_couleur = '#4CAF50';
    $type_icone = 'fa-book-reader';
}

// Récupérer l'ID du type d'établissement
$type_etablissement_id = null;
if(!empty($type_personnel)) {
    $stmt = $pdo->prepare("SELECT id_niveau FROM niveaux WHERE LOWER(libelle) LIKE ?");
    $stmt->execute(['%' . strtolower($type_personnel) . '%']);
    $type = $stmt->fetch();
    if($type) {
        $type_etablissement_id = $type['id_niveau'];
    }
}

// ===== RÉCUPÉRER L'ANNÉE SCOLAIRE ACTIVE =====
$stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1");
$annee_active = $stmt->fetch();
$id_annee_active = $annee_active['id_annee'] ?? 0;

// ===== CRÉATION/MISE À JOUR DE LA TABLE PROGRESSION_PROGRAMMES =====
$pdo->exec("
    CREATE TABLE IF NOT EXISTS progression_programmes (
        id_progression INT AUTO_INCREMENT PRIMARY KEY,
        id_enseignant INT NOT NULL,
        id_matiere INT NOT NULL,
        mois INT NOT NULL,
        annee INT NOT NULL,
        chapitres_prevus INT DEFAULT 0,
        chapitres_realises INT DEFAULT 0,
        seances_prevues INT DEFAULT 0,
        seances_realisees INT DEFAULT 0,
        observations TEXT,
        envoye TINYINT(1) DEFAULT 0,
        date_envoi DATETIME,
        statut ENUM('EN_ATTENTE', 'VALIDE', 'REJETE') DEFAULT 'EN_ATTENTE',
        commentaire_responsable TEXT,
        date_validation DATETIME,
        est_complet TINYINT(1) DEFAULT 0,
        transfert_directeur TINYINT(1) DEFAULT 0,
        date_transfert_directeur DATETIME,
        transfert_par INT,
        UNIQUE KEY unique_progression (id_enseignant, id_matiere, mois, annee)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

// Vérification et ajout des colonnes si elles n'existent pas
$columns_to_add = [
    'transfert_directeur' => "TINYINT(1) DEFAULT 0",
    'date_transfert_directeur' => "DATETIME",
    'transfert_par' => "INT"
];

foreach ($columns_to_add as $column_name => $column_type) {
    $stmt = $pdo->query("SHOW COLUMNS FROM progression_programmes LIKE '$column_name'");
    if (!$stmt->fetch()) {
        $pdo->exec("ALTER TABLE progression_programmes ADD COLUMN $column_name $column_type");
    }
}

// ===== STATISTIQUES =====
$stats = [];

// Construction de la condition WHERE selon le type d'établissement
$type_condition = "";
$type_condition_join = "";

if($type_etablissement_id !== null) {
    $type_condition = " AND c.id_niveau = " . $type_etablissement_id;
    $type_condition_join = " AND c.id_niveau = " . $type_etablissement_id;
}

// Nombre de classes dans le type
$stmt = $pdo->prepare("
    SELECT COUNT(DISTINCT c.id_classe) as total 
    FROM classes c
    WHERE 1=1 $type_condition
");
$stmt->execute();
$stats['classes'] = $stmt->fetch()['total'] ?? 0;

// Nombre d'élèves dans le type (pour l'année active)
$stmt = $pdo->prepare("
    SELECT COUNT(DISTINCT e.id_eleve) as total 
    FROM eleves e
    JOIN inscriptions i ON e.id_eleve = i.id_eleve
    JOIN classes c ON i.id_classe = c.id_classe
    WHERE e.statut = 'ACTIF' 
    AND i.id_annee = ?
    $type_condition
");
$stmt->execute([$id_annee_active]);
$stats['eleves'] = $stmt->fetch()['total'] ?? 0;

// Nombre d'enseignants dans le type
$stmt = $pdo->prepare("
    SELECT COUNT(DISTINCT e.id_enseignant) as total 
    FROM enseignants e
    JOIN matieres_classes mc ON e.id_enseignant = mc.id_enseignant
    JOIN classes c ON mc.id_classe = c.id_classe
    WHERE e.actif = 1 $type_condition
");
$stmt->execute();
$stats['enseignants'] = $stmt->fetch()['total'] ?? 0;

// ===== PROGRESSIONS EN ATTENTE =====
$stats['progressions_attente'] = 0;
$progressions_attente = [];

$stmt = $pdo->prepare("
    SELECT p.*, 
           m.libelle as matiere_libelle,
           e.nom as enseignant_nom, 
           e.prenom as enseignant_prenom,
           c.libelle as classe_libelle
    FROM progression_programmes p
    JOIN matieres m ON p.id_matiere = m.id_matiere
    JOIN enseignants e ON p.id_enseignant = e.id_enseignant
    JOIN matieres_classes mc ON m.id_matiere = mc.id_matiere AND e.id_enseignant = mc.id_enseignant
    JOIN classes c ON mc.id_classe = c.id_classe
    WHERE p.envoye = 1 
      AND (p.statut IS NULL OR p.statut = 'EN_ATTENTE')
      AND (p.est_complet IS NULL OR p.est_complet = 0)
      $type_condition
    ORDER BY p.date_envoi DESC
    LIMIT 15
");
$stmt->execute();
$progressions_attente = $stmt->fetchAll();
$stats['progressions_attente'] = count($progressions_attente);

// ===== PROGRESSIONS VALIDÉES RÉCEMMENT =====
$progressions_validees = [];

$stmt = $pdo->prepare("
    SELECT p.*, 
           m.libelle as matiere_libelle,
           e.nom as enseignant_nom, 
           e.prenom as enseignant_prenom,
           c.libelle as classe_libelle
    FROM progression_programmes p
    JOIN matieres m ON p.id_matiere = m.id_matiere
    JOIN enseignants e ON p.id_enseignant = e.id_enseignant
    JOIN matieres_classes mc ON m.id_matiere = mc.id_matiere AND e.id_enseignant = mc.id_enseignant
    JOIN classes c ON mc.id_classe = c.id_classe
    WHERE p.statut = 'VALIDE'
      AND p.est_complet = 1
      $type_condition
    ORDER BY p.date_validation DESC
    LIMIT 10
");
$stmt->execute();
$progressions_validees = $stmt->fetchAll();

// ===== PROGRESSIONS REJETÉES =====
$progressions_rejetees = [];

$stmt = $pdo->prepare("
    SELECT p.*, 
           m.libelle as matiere_libelle,
           e.nom as enseignant_nom, 
           e.prenom as enseignant_prenom,
           c.libelle as classe_libelle
    FROM progression_programmes p
    JOIN matieres m ON p.id_matiere = m.id_matiere
    JOIN enseignants e ON p.id_enseignant = e.id_enseignant
    JOIN matieres_classes mc ON m.id_matiere = mc.id_matiere AND e.id_enseignant = mc.id_enseignant
    JOIN classes c ON mc.id_classe = c.id_classe
    WHERE p.statut = 'REJETE'
      AND p.est_complet = 1
      $type_condition
    ORDER BY p.date_validation DESC
    LIMIT 10
");
$stmt->execute();
$progressions_rejetees = $stmt->fetchAll();

// ===== ÉVALUATIONS EN ATTENTE DE VALIDATION =====
$stmt = $pdo->prepare("
    SELECT ev.*, c.libelle as classe, m.libelle as matiere, 
           e.nom as enseignant_nom, e.prenom as enseignant_prenom,
           COUNT(DISTINCT n.id_note) as nb_notes
    FROM evaluations ev
    JOIN classes c ON ev.id_classe = c.id_classe
    JOIN matieres m ON ev.id_matiere = m.id_matiere
    JOIN matieres_classes mc ON ev.id_classe = mc.id_classe AND ev.id_matiere = mc.id_matiere
    JOIN enseignants e ON mc.id_enseignant = e.id_enseignant
    LEFT JOIN notes n ON ev.id_evaluation = n.id_evaluation
    WHERE ev.statut = 'ENVOYE' $type_condition
    GROUP BY ev.id_evaluation
    ORDER BY ev.date_evaluation DESC
    LIMIT 10
");
$stmt->execute();
$evaluations_attente = $stmt->fetchAll();
$stats['en_attente'] = count($evaluations_attente);

// ===== ÉVALUATIONS VALIDÉES =====
$stmt = $pdo->prepare("
    SELECT COUNT(*) as total
    FROM evaluations ev
    JOIN classes c ON ev.id_classe = c.id_classe
    WHERE ev.statut = 'VALIDE' $type_condition
");
$stmt->execute();
$stats['validees'] = $stmt->fetch()['total'] ?? 0;

// ===== ÉVALUATIONS REJETÉES =====
$stmt = $pdo->prepare("
    SELECT COUNT(*) as total
    FROM evaluations ev
    JOIN classes c ON ev.id_classe = c.id_classe
    WHERE ev.statut = 'REJETE' $type_condition
");
$stmt->execute();
$stats['rejetees'] = $stmt->fetch()['total'] ?? 0;

// Messages non lus
$stmt = $pdo->prepare("
    SELECT COUNT(*) as total 
    FROM messages 
    WHERE id_destinataire = ? AND lu = 0
");
$stmt->execute([$user_id]);
$stats['messages_non_lus'] = $stmt->fetch()['total'] ?? 0;

// ===== ALERTES DÉCROCHAGE À NOTIFIER =====
$stmt = $pdo->prepare("
    SELECT COUNT(*) as total
    FROM alertes_decrochage a
    JOIN eleves e ON a.id_eleve = e.id_eleve
    JOIN inscriptions i ON e.id_eleve = i.id_eleve
    JOIN classes c ON i.id_classe = c.id_classe
    WHERE a.parent_notifie = 0 
    AND a.statut != 'RESOLUE'
    AND i.id_annee = ?
    $type_condition
");
$stmt->execute([$id_annee_active]);
$stats['alertes_a_notifier'] = $stmt->fetch()['total'] ?? 0;

// Récupérer les alertes à notifier
$alertes_a_notifier = [];
if($stats['alertes_a_notifier'] > 0) {
    $stmt = $pdo->prepare("
        SELECT a.*, e.prenom, e.nom, c.libelle as classe_libelle
        FROM alertes_decrochage a
        JOIN eleves e ON a.id_eleve = e.id_eleve
        JOIN inscriptions i ON e.id_eleve = i.id_eleve
        JOIN classes c ON i.id_classe = c.id_classe
        WHERE a.parent_notifie = 0 
        AND a.statut != 'RESOLUE'
        AND i.id_annee = ?
        $type_condition
        ORDER BY a.date_creation DESC
        LIMIT 5
    ");
    $stmt->execute([$id_annee_active]);
    $alertes_a_notifier = $stmt->fetchAll();
}

// ===== PROGRESSIONS TRANSFÉRÉES AU DIRECTEUR =====
$stmt = $pdo->prepare("
    SELECT COUNT(*) as total
    FROM progression_programmes p
    JOIN matieres m ON p.id_matiere = m.id_matiere
    JOIN enseignants e ON p.id_enseignant = e.id_enseignant
    JOIN matieres_classes mc ON m.id_matiere = mc.id_matiere AND e.id_enseignant = mc.id_enseignant
    JOIN classes c ON mc.id_classe = c.id_classe
    WHERE p.transfert_directeur = 1
    $type_condition
");
$stmt->execute();
$stats['transferees_directeur'] = $stmt->fetch()['total'] ?? 0;

// Récupérer les progressions transférées
$progressions_transferees = [];
if($stats['transferees_directeur'] > 0) {
    $stmt = $pdo->prepare("
        SELECT p.*, 
               m.libelle as matiere_libelle,
               e.nom as enseignant_nom, 
               e.prenom as enseignant_prenom,
               c.libelle as classe_libelle
        FROM progression_programmes p
        JOIN matieres m ON p.id_matiere = m.id_matiere
        JOIN enseignants e ON p.id_enseignant = e.id_enseignant
        JOIN matieres_classes mc ON m.id_matiere = mc.id_matiere AND e.id_enseignant = mc.id_enseignant
        JOIN classes c ON mc.id_classe = c.id_classe
        WHERE p.transfert_directeur = 1
        $type_condition
        ORDER BY p.date_transfert_directeur DESC
        LIMIT 5
    ");
    $stmt->execute();
    $progressions_transferees = $stmt->fetchAll();
}

// ===== TRAITEMENT DES FORMULAIRES =====
$message = '';
$erreur = '';

if($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Transférer progression au directeur des études
    if(isset($_POST['action']) && $_POST['action'] === 'transférer_directeur') {
        $id_progression = (int)$_POST['id_progression'];
        
        try {
            $stmt = $pdo->prepare("
                UPDATE progression_programmes 
                SET transfert_directeur = 1, 
                    date_transfert_directeur = NOW(),
                    transfert_par = ?
                WHERE id_progression = ?
            ");
            $stmt->execute([$user_id, $id_progression]);
            $message = 'Progression transférée au directeur des études avec succès !';
        } catch(PDOException $e) {
            $erreur = 'Erreur lors du transfert : ' . $e->getMessage();
        }
    }
    
    // Notifier parent pour alerte décrochage
    if(isset($_POST['action']) && $_POST['action'] === 'notifier_parent') {
        $id_alerte = (int)$_POST['id_alerte'];
        
        try {
            $stmt = $pdo->prepare("
                SELECT a.*, e.prenom, e.nom, pt.id_parent AS parent_tuteur, u.id_utilisateur AS parent_utilisateur
                FROM alertes_decrochage a
                JOIN eleves e ON e.id_eleve = a.id_eleve
                LEFT JOIN eleves_parents ep ON ep.id_eleve = e.id_eleve
                LEFT JOIN parents_tuteurs pt ON pt.id_parent = ep.id_parent
                LEFT JOIN utilisateurs u ON u.id_utilisateur = pt.id_utilisateur AND u.actif = 1
                WHERE a.id_alerte = ? LIMIT 1
            ");
            $stmt->execute([$id_alerte]);
            $alerte_parent = $stmt->fetch();
            
            if(!$alerte_parent || !$alerte_parent['parent_tuteur'] || !$alerte_parent['parent_utilisateur']) {
                $erreur = 'Aucun compte parent actif n\'est associé à cet élève.';
            } else {
                $contenu = "Bonjour,\n\nNous souhaitons vous informer que " . $alerte_parent['prenom'] . ' ' . $alerte_parent['nom'] . " présente plusieurs indicateurs de difficulté scolaire. Nous vous invitons à prendre contact avec l'équipe pédagogique afin de construire un accompagnement adapté.\n\nCordialement,\nLe responsable pédagogique";
                
                $stmt = $pdo->prepare("
                    INSERT INTO messages (id_parent, type_expediteur, id_destinataire, type_destinataire, contenu, expediteur, date_envoi, lu) 
                    VALUES (?, 'personnel', ?, 'parent_tuteur', ?, 'DESTINATAIRE', NOW(), 0)
                ");
                $stmt->execute([$user_id, $alerte_parent['parent_tuteur'], $contenu]);
                
                $stmt = $pdo->prepare("
                    UPDATE alertes_decrochage 
                    SET parent_notifie = 1, date_notification = NOW(), traite_par = ? 
                    WHERE id_alerte = ?
                ");
                $stmt->execute([$user_id, $id_alerte]);
                $message = 'Le parent a été notifié via la messagerie.';
            }
        } catch(PDOException $e) {
            $erreur = 'Erreur lors de la notification : ' . $e->getMessage();
        }
    }
}

// ===== STATISTIQUES PAR CLASSE =====
$stmt = $pdo->prepare("
    SELECT c.id_classe, c.libelle, 
           COUNT(DISTINCT i.id_eleve) as nb_eleves,
           COUNT(DISTINCT mc.id_enseignant) as nb_enseignants
    FROM classes c
    LEFT JOIN inscriptions i ON c.id_classe = i.id_classe AND i.id_annee = ?
    LEFT JOIN matieres_classes mc ON c.id_classe = mc.id_classe
    WHERE 1=1 $type_condition
    GROUP BY c.id_classe
    ORDER BY c.libelle
");
$stmt->execute([$id_annee_active]);
$classes_stats = $stmt->fetchAll();

// Fonctions utilitaires pour les couleurs
function adjustColor($hex, $percent) {
    $hex = str_replace('#', '', $hex);
    $r = hexdec(substr($hex, 0, 2));
    $g = hexdec(substr($hex, 2, 2));
    $b = hexdec(substr($hex, 4, 2));
    
    $r = (int)($r + (255 - $r) * $percent);
    $g = (int)($g + (255 - $g) * $percent);
    $b = (int)($b + (255 - $b) * $percent);
    
    return '#' . str_pad(dechex($r), 2, '0', STR_PAD_LEFT) . 
                   str_pad(dechex($g), 2, '0', STR_PAD_LEFT) . 
                   str_pad(dechex($b), 2, '0', STR_PAD_LEFT);
}

function hexToRgb($hex) {
    $hex = str_replace('#', '', $hex);
    $r = hexdec(substr($hex, 0, 2));
    $g = hexdec(substr($hex, 2, 2));
    $b = hexdec(substr($hex, 4, 2));
    
    return "$r, $g, $b";
}

function getMoisLibelle($mois) {
    $mois_liste = [
        1 => 'Janvier', 2 => 'Février', 3 => 'Mars', 4 => 'Avril',
        5 => 'Mai', 6 => 'Juin', 7 => 'Juillet', 8 => 'Août',
        9 => 'Septembre', 10 => 'Octobre', 11 => 'Novembre', 12 => 'Décembre'
    ];
    return $mois_liste[$mois] ?? $mois;
}
// ===== LIEN TABLEAU DE BORD =====
function lienTableauDeBord($role_nom) {
    switch ($role_nom) {
        case 'PROMOTEUR':               return 'admin.php';
        case 'DG':                      return 'admin_dg.php';
        case 'DGA':                     return 'admin_dg.php';
        case 'DAF':                     return 'admin_daf.php';
        case 'RESPONSABLE_PEDAGOGIQUE': return 'admin_responsable_dashboard.php';
        case 'DIRECTEUR_ETUDES':        return 'admin_directeur_etudes.php';
        case 'SURVEILLANT_GENERAL':     return 'admin_surveillant.php';
        case 'COMPTABLE':               return 'admin_comptable.php';
        case 'GESTIONNAIRE':
        case 'CAISSE':                  return 'gestionnaire_dashboard.php';
        case 'SUPERVISEUR':             return 'admin_superviseur.php';
        default:                        return 'admin_responsable_dashboard.php';
    }
}
$lien_dashboard = lienTableauDeBord($role_nom);

// ===== RÉCUPÉRATION DE L'UTILISATEUR CONNECTÉ =====
if ($type_utilisateur == 'utilisateur') {
    $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ? LIMIT 1");
} else {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ? LIMIT 1");
}
$stmt->execute([$user_id]);
$user_info = $stmt->fetch(PDO::FETCH_ASSOC) ?: [
    'prenom' => $_SESSION['prenom'] ?? 'Utilisateur',
    'nom'    => $_SESSION['nom'] ?? '',
];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tableau de bord - Responsable Pédagogique <?= htmlspecialchars($type_libelle) ?></title>

    <!-- ===== BOOTSTRAP 5 ===== -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <!-- ===== FONT AWESOME ===== -->
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">

    <!-- ===== GOOGLE FONTS ===== -->
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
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
                   style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                    Menu principal
                </p>

                <a href="admin_responsable_dashboard.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                    <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
                </a>

                <a href="admin_messagerie.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-envelope" style="width: 20px; text-align: center;"></i>
                    <span class="flex-grow-1">Messagerie</span>
                    <?php if(($stats['messages_non_lus'] ?? 0) > 0): ?>
                        <span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;">
                            <?= (int)$stats['messages_non_lus'] ?>
                        </span>
                    <?php endif; ?>
                </a>

                <p class="text-uppercase fw-bold mb-2 px-2 mt-4"
                   style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                    Gestion pédagogique
                </p>

                <a href="progression_programmes.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-chart-line" style="width: 20px; text-align: center;"></i>
                    <span class="flex-grow-1">Progressions</span>
                    <?php if(($stats['progressions_attente'] ?? 0) > 0): ?>
                        <span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;">
                            <?= (int)$stats['progressions_attente'] ?>
                        </span>
                    <?php endif; ?>
                </a>

                <a href="liste_eleves.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-users" style="width: 20px; text-align: center;"></i> Élèves
                </a>

                <a href="liste_enseignants.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-chalkboard-teacher" style="width: 20px; text-align: center;"></i> Enseignants
                </a>

                <a href="responsable_presences.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-file-alt" style="width: 20px; text-align: center;"></i> Présences
                </a>

                <a href="conception_emploi.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-calendar-alt" style="width: 20px; text-align: center;"></i> Emploi du temps
                </a>

                <a href="alerte_decrochage.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-exclamation-triangle" style="width: 20px; text-align: center;"></i>
                    <span class="flex-grow-1">Alertes décrochage</span>
                    <?php if(($stats['alertes_a_notifier'] ?? 0) > 0): ?>
                        <span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;">
                            <?= (int)$stats['alertes_a_notifier'] ?>
                        </span>
                    <?php endif; ?>
                </a>

                <a href="logout.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mt-4 text-decoration-none fw-medium"
                   style="color: #FCA5A5; font-size: 0.875rem;">
                    <i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion
                </a>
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
                    <span class="d-block fw-black text-white" style="font-family: 'Playfair Display', serif; font-size: 1.05rem;">
                        Henri Asnath
                    </span>
                    <span class="d-block text-uppercase fw-bold" style="color: #D4AF37; font-size: 0.55rem; letter-spacing: 0.2em;">
                        Centre Scolaire
                    </span>
                </div>
            </div>
        </div>

        <div class="p-3 border-bottom border-white border-opacity-10">
            <div class="d-flex align-items-center gap-2 p-2 rounded-3 bg-white bg-opacity-10">
                <div class="d-flex align-items-center justify-content-center rounded-circle flex-shrink-0 fw-bold"
                     style="width: 38px; height: 38px; background: rgba(212, 175, 55, 0.2); color: #D4AF37; border: 1px solid rgba(212, 175, 55, 0.4);">
                    <?= strtoupper(substr($user_info['prenom'] ?? 'A', 0, 1) . substr($user_info['nom'] ?? 'U', 0, 1)) ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= htmlspecialchars(($user_info['prenom'] ?? '') . ' ' . ($user_info['nom'] ?? 'Utilisateur')) ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        Resp. <?= htmlspecialchars($type_libelle) ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">

            <p class="text-uppercase fw-bold mb-2 px-2 mt-2"
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                Menu principal
            </p>

            <a href="admin_responsable_dashboard.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
            </a>

            <a href="admin_messagerie.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-envelope" style="width: 20px; text-align: center;"></i>
                <span class="flex-grow-1">Messagerie</span>
                <?php if(($stats['messages_non_lus'] ?? 0) > 0): ?>
                    <span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;">
                        <?= (int)$stats['messages_non_lus'] ?>
                    </span>
                <?php endif; ?>
            </a>

            <p class="text-uppercase fw-bold mb-2 px-2 mt-4"
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                Gestion pédagogique
            </p>

            <a href="progression_programmes.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-chart-line" style="width: 20px; text-align: center;"></i>
                <span class="flex-grow-1">Progressions</span>
                <?php if(($stats['progressions_attente'] ?? 0) > 0): ?>
                    <span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;">
                        <?= (int)$stats['progressions_attente'] ?>
                    </span>
                <?php endif; ?>
            </a>

            <a href="liste_eleves.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-users" style="width: 20px; text-align: center;"></i> Élèves
            </a>

            <a href="liste_enseignants.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-chalkboard-teacher" style="width: 20px; text-align: center;"></i> Enseignants
            </a>

            <a href="responsable_presences.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-file-alt" style="width: 20px; text-align: center;"></i> Présences
            </a>

            <a href="conception_emploi.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-calendar-alt" style="width: 20px; text-align: center;"></i> Emploi du temps
            </a>

            <a href="alerte_decrochage.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-exclamation-triangle" style="width: 20px; text-align: center;"></i>
                <span class="flex-grow-1">Alertes décrochage</span>
                <?php if(($stats['alertes_a_notifier'] ?? 0) > 0): ?>
                    <span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;">
                        <?= (int)$stats['alertes_a_notifier'] ?>
                    </span>
                <?php endif; ?>
            </a>
        </nav>

        <div class="p-3 border-top border-white border-opacity-10">
            <a href="logout.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 text-decoration-none fw-medium"
               style="color: #FCA5A5; font-size: 0.875rem;">
                <i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i>
                Déconnexion
            </a>
        </div>
    </aside>

    <!-- ============================================================ -->
    <!-- ===== CONTENU PRINCIPAL ===== -->
    <!-- ============================================================ -->
    <main class="flex-grow-1" style="min-width: 0;">
        <style>@media(min-width: 992px){main{ margin-left: 260px !important; }}</style>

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
                            <i class="fas <?= htmlspecialchars($type_icone) ?> me-2" style="color: #D4AF37;"></i>
                            Responsable <?= htmlspecialchars($type_libelle) ?>
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-calendar-alt me-1" style="color: #D4AF37;"></i>
                            <?php
                            $jours_fr = ['Sunday'=>'Dimanche','Monday'=>'Lundi','Tuesday'=>'Mardi','Wednesday'=>'Mercredi','Thursday'=>'Jeudi','Friday'=>'Vendredi','Saturday'=>'Samedi'];
                            $mois_fr  = ['January'=>'Janvier','February'=>'Février','March'=>'Mars','April'=>'Avril','May'=>'Mai','June'=>'Juin','July'=>'Juillet','August'=>'Août','September'=>'Septembre','October'=>'Octobre','November'=>'Novembre','December'=>'Décembre'];
                            echo $jours_fr[date('l')] . ' ' . date('d') . ' ' . $mois_fr[date('F')] . ' ' . date('Y');
                            ?>
                            <span class="badge rounded-pill ms-2 fw-semibold"
                                  style="background: rgba(10, 37, 64, 0.08); color: #0A2540;">
                                <span class="d-inline-block rounded-circle me-1" style="width:6px; height:6px; background:#10B981;"></span>
                                <?= htmlspecialchars($annee_active['libelle'] ?? 'Aucune année active') ?>
                            </span>
                        </p>
                    </div>
                </div>

                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <a href="<?= htmlspecialchars($lien_dashboard) ?>"
                       class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: 1px solid rgba(10, 37, 64, 0.15); padding: 8px 18px;">
                        <i class="fas fa-home me-1"></i> Tableau de bord
                    </a>
                </div>
            </div>

            <!-- ===== ALERTES ===== -->
            <?php if($message): ?>
                <div class="alert border-0 rounded-3 d-flex align-items-center mb-3"
                     style="background: #DCFCE7; color: #166534; border-left: 4px solid #10B981 !important;">
                    <i class="fas fa-check-circle me-2"></i>
                    <span class="small fw-medium flex-grow-1"><?= htmlspecialchars($message) ?></span>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>
            <?php if($erreur): ?>
                <div class="alert border-0 rounded-3 d-flex align-items-center mb-3"
                     style="background: #FEE2E2; color: #991B1B; border-left: 4px solid #DC2626 !important;">
                    <i class="fas fa-exclamation-circle me-2"></i>
                    <span class="small fw-medium flex-grow-1"><?= htmlspecialchars($erreur) ?></span>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <!-- ===== BADGE TYPE ÉTABLISSEMENT ===== -->
            <div class="mb-4">
                <span class="badge rounded-pill fw-semibold d-inline-flex align-items-center gap-2"
                      style="background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 0.85rem; padding: 10px 20px;">
                    <i class="fas <?= htmlspecialchars($type_icone) ?>"></i>
                    <?= htmlspecialchars($type_libelle) ?>
                    <span class="text-secondary fw-normal ms-2" style="font-size: 0.8rem;">
                        <i class="fas fa-school me-1"></i><?= (int)$stats['classes'] ?> classes
                        <span class="mx-1">·</span>
                        <i class="fas fa-users me-1"></i><?= (int)$stats['eleves'] ?> élèves
                    </span>
                </span>
            </div>

            <!-- ============================================================ -->
            <!-- ===== STATISTIQUES ===== -->
            <!-- ============================================================ -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-md-4 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 1.3rem;">
                                <i class="fas fa-school"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;">
                            <?= (int)($stats['classes'] ?? 0) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Classes</div>
                    </div>
                </div>

                <div class="col-6 col-md-4 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.3rem;">
                                <i class="fas fa-users"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #059669; letter-spacing: -0.5px;">
                            <?= (int)($stats['eleves'] ?? 0) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Élèves</div>
                    </div>
                </div>

                <div class="col-6 col-md-4 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 1.3rem;">
                                <i class="fas fa-chalkboard-teacher"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;">
                            <?= (int)($stats['enseignants'] ?? 0) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Enseignants</div>
                    </div>
                </div>

                <div class="col-6 col-md-4 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(245, 158, 11, 0.12); color: #D97706; font-size: 1.3rem;">
                                <i class="fas fa-clock"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #D97706; letter-spacing: -0.5px;">
                            <?= (int)($stats['progressions_attente'] ?? 0) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Progressions en attente</div>
                    </div>
                </div>

                <div class="col-6 col-md-4 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(139, 92, 246, 0.12); color: #7C3AED; font-size: 1.3rem;">
                                <i class="fas fa-check-circle"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #7C3AED; letter-spacing: -0.5px;">
                            <?= (int)($stats['validees'] ?? 0) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Évaluations validées</div>
                    </div>
                </div>

                <div class="col-6 col-md-4 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(220, 38, 38, 0.12); color: #DC2626; font-size: 1.3rem;">
                                <i class="fas fa-envelope"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #DC2626; letter-spacing: -0.5px;">
                            <?= (int)($stats['messages_non_lus'] ?? 0) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Messages non lus</div>
                    </div>
                </div>

                <div class="col-6 col-md-4 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(245, 158, 11, 0.12); color: #D97706; font-size: 1.3rem;">
                                <i class="fas fa-exclamation-triangle"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #D97706; letter-spacing: -0.5px;">
                            <?= (int)($stats['alertes_a_notifier'] ?? 0) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Alertes à notifier</div>
                    </div>
                </div>

                <div class="col-6 col-md-4 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(59, 130, 246, 0.12); color: #2563EB; font-size: 1.3rem;">
                                <i class="fas fa-share-square"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #2563EB; letter-spacing: -0.5px;">
                            <?= (int)($stats['transferees_directeur'] ?? 0) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Transférées directeur</div>
                    </div>
                </div>
            </div>

            <!-- ============================================================ -->
            <!-- ===== WIDGETS (Progressions) ===== -->
            <!-- ============================================================ -->
            <div class="row g-4 mb-4">
                <!-- Progressions en attente -->
                <div class="col-lg-6">
                    <div class="card border-0 rounded-4 shadow-sm h-100">
                        <div class="card-body p-4">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h6 class="fw-bold mb-0" style="color: #0A2540;">
                                    <i class="fas fa-chart-line me-2" style="color: #D4AF37;"></i>
                                    Progressions en attente
                                </h6>
                                <a href="progression_programmes.php" class="text-decoration-none fw-semibold small" style="color: #0A2540;">
                                    Voir tout <i class="fas fa-arrow-right ms-1"></i>
                                </a>
                            </div>

                            <?php if(count($progressions_attente) > 0): ?>
                                <?php foreach($progressions_attente as $prog): ?>
                                    <div class="d-flex align-items-center py-2 border-bottom" style="border-color: #F1F5F9 !important;">
                                        <div class="d-flex align-items-center justify-content-center rounded-circle me-3 flex-shrink-0"
                                             style="width: 36px; height: 36px; background: #FEF3C7; color: #D97706;">
                                            <i class="fas fa-clock" style="font-size: 0.85rem;"></i>
                                        </div>
                                        <div class="flex-grow-1 min-w-0">
                                            <div class="fw-semibold" style="color: #0A2540; font-size: 0.9rem;">
                                                <?= htmlspecialchars($prog['matiere_libelle']) ?>
                                                <span class="badge rounded-pill ms-1 fw-semibold"
                                                      style="background: #FEF3C7; color: #92400E; font-size: 0.6rem; padding: 3px 8px;">
                                                    En attente
                                                </span>
                                            </div>
                                            <div class="small text-secondary">
                                                <?= htmlspecialchars($prog['enseignant_prenom'] . ' ' . $prog['enseignant_nom']) ?>
                                                <span class="mx-1">·</span>
                                                <?= getMoisLibelle($prog['mois']) ?> <?= $prog['annee'] ?>
                                                <span class="mx-1">·</span>
                                                <?= (int)$prog['chapitres_realises'] ?>/<?= (int)$prog['chapitres_prevus'] ?> chapitres
                                            </div>
                                        </div>
                                        <a href="progression_programmes.php?edit=<?= (int)$prog['id_progression'] ?>"
                                           class="btn btn-sm rounded-3"
                                           style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none;"
                                           title="Voir détails">
                                            <i class="fas fa-eye"></i>
                                        </a>
                                    </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <div class="text-center py-4 text-secondary">
                                    <i class="fas fa-check-circle" style="color: #059669; font-size: 2rem;"></i>
                                    <p class="mt-2 mb-0 small fw-semibold">Aucune progression en attente</p>
                                    <small>Toutes les progressions ont été traitées.</small>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Progressions validées -->
                <div class="col-lg-6">
                    <div class="card border-0 rounded-4 shadow-sm h-100">
                        <div class="card-body p-4">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h6 class="fw-bold mb-0" style="color: #0A2540;">
                                    <i class="fas fa-check-circle me-2" style="color: #059669;"></i>
                                    Progressions validées
                                </h6>
                                <a href="progression_programmes.php" class="text-decoration-none fw-semibold small" style="color: #0A2540;">
                                    Voir tout <i class="fas fa-arrow-right ms-1"></i>
                                </a>
                            </div>

                            <?php if(count($progressions_validees) > 0): ?>
                                <?php foreach(array_slice($progressions_validees, 0, 5) as $prog): ?>
                                    <div class="d-flex align-items-center py-2 border-bottom" style="border-color: #F1F5F9 !important;">
                                        <div class="d-flex align-items-center justify-content-center rounded-circle me-3 flex-shrink-0"
                                             style="width: 36px; height: 36px; background: #DCFCE7; color: #059669;">
                                            <i class="fas fa-check" style="font-size: 0.85rem;"></i>
                                        </div>
                                        <div class="flex-grow-1 min-w-0">
                                            <div class="fw-semibold" style="color: #0A2540; font-size: 0.9rem;">
                                                <?= htmlspecialchars($prog['matiere_libelle']) ?>
                                                <span class="badge rounded-pill ms-1 fw-semibold"
                                                      style="background: #DCFCE7; color: #166534; font-size: 0.6rem; padding: 3px 8px;">
                                                    Validée
                                                </span>
                                            </div>
                                            <div class="small text-secondary">
                                                <?= htmlspecialchars($prog['enseignant_prenom'] . ' ' . $prog['enseignant_nom']) ?>
                                                <span class="mx-1">·</span>
                                                <?= getMoisLibelle($prog['mois']) ?> <?= $prog['annee'] ?>
                                            </div>
                                        </div>
                                        <?php if(isset($prog['transfert_directeur']) && $prog['transfert_directeur'] == 1): ?>
                                            <span class="badge rounded-pill fw-semibold"
                                                  style="background: #DBEAFE; color: #1E40AF; font-size: 0.65rem; padding: 5px 10px;">
                                                Transférée
                                            </span>
                                        <?php else: ?>
                                            <form method="POST" class="d-inline">
                                                <input type="hidden" name="action" value="transférer_directeur">
                                                <input type="hidden" name="id_progression" value="<?= (int)$prog['id_progression'] ?>">
                                                <button type="submit" class="btn btn-sm rounded-3"
                                                        style="background: #DCFCE7; color: #059669; border: none;"
                                                        title="Transférer au directeur">
                                                    <i class="fas fa-share-square"></i>
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <div class="text-center py-4 text-secondary">
                                    <i class="fas fa-clipboard-list" style="font-size: 2rem; color: #CBD5E1;"></i>
                                    <p class="mt-2 mb-0 small fw-semibold">Aucune progression validée</p>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ============================================================ -->
            <!-- ===== ALERTES DÉCROCHAGE ===== -->
            <!-- ============================================================ -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-exclamation-triangle me-2" style="color: #D4AF37;"></i>
                            Alertes décrochage — Parents à notifier
                        </h6>
                        <a href="alerte_decrochage.php" class="text-decoration-none fw-semibold small" style="color: #0A2540;">
                            Voir tout <i class="fas fa-arrow-right ms-1"></i>
                        </a>
                    </div>

                    <?php if(count($alertes_a_notifier) > 0): ?>
                        <?php foreach($alertes_a_notifier as $alerte): ?>
                            <div class="d-flex align-items-center py-2 border-bottom" style="border-color: #F1F5F9 !important;">
                                <div class="d-flex align-items-center justify-content-center rounded-circle me-3 flex-shrink-0"
                                     style="width: 36px; height: 36px; background: #FEE2E2; color: #DC2626;">
                                    <i class="fas fa-exclamation-circle" style="font-size: 0.85rem;"></i>
                                </div>
                                <div class="flex-grow-1 min-w-0">
                                    <div class="fw-semibold" style="color: #0A2540; font-size: 0.9rem;">
                                        <?= htmlspecialchars($alerte['prenom'] . ' ' . $alerte['nom']) ?>
                                        <span class="badge rounded-pill ms-1 fw-semibold"
                                              style="background: #FEE2E2; color: #991B1B; font-size: 0.6rem; padding: 3px 8px;">
                                            <?= htmlspecialchars($alerte['niveau']) ?>
                                        </span>
                                    </div>
                                    <div class="small text-secondary">
                                        <?= htmlspecialchars($alerte['classe_libelle']) ?>
                                        <span class="mx-1">·</span>
                                        Créée le <?= date('d/m/Y', strtotime($alerte['date_creation'])) ?>
                                    </div>
                                </div>
                                <form method="POST" class="d-inline">
                                    <input type="hidden" name="action" value="notifier_parent">
                                    <input type="hidden" name="id_alerte" value="<?= (int)$alerte['id_alerte'] ?>">
                                    <button type="submit" class="btn btn-sm rounded-3"
                                            style="background: #FEE2E2; color: #DC2626; border: none;"
                                            title="Notifier le parent">
                                        <i class="fas fa-bell"></i>
                                    </button>
                                </form>
                            </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="text-center py-4 text-secondary">
                            <i class="fas fa-check-circle" style="color: #059669; font-size: 2rem;"></i>
                            <p class="mt-2 mb-0 small fw-semibold">Aucune alerte à notifier</p>
                            <small>Tous les parents ont été informés.</small>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- ============================================================ -->
            <!-- ===== PROGRESSIONS TRANSFÉRÉES ===== -->
            <!-- ============================================================ -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-share-square me-2" style="color: #2563EB;"></i>
                            Progressions transférées au directeur
                        </h6>
                        <a href="progression_programmes.php" class="text-decoration-none fw-semibold small" style="color: #0A2540;">
                            Voir tout <i class="fas fa-arrow-right ms-1"></i>
                        </a>
                    </div>

                    <?php if(count($progressions_transferees) > 0): ?>
                        <?php foreach($progressions_transferees as $prog): ?>
                            <div class="d-flex align-items-center py-2 border-bottom" style="border-color: #F1F5F9 !important;">
                                <div class="d-flex align-items-center justify-content-center rounded-circle me-3 flex-shrink-0"
                                     style="width: 36px; height: 36px; background: #DBEAFE; color: #2563EB;">
                                    <i class="fas fa-paper-plane" style="font-size: 0.85rem;"></i>
                                </div>
                                <div class="flex-grow-1 min-w-0">
                                    <div class="fw-semibold" style="color: #0A2540; font-size: 0.9rem;">
                                        <?= htmlspecialchars($prog['matiere_libelle']) ?>
                                        <span class="badge rounded-pill ms-1 fw-semibold"
                                              style="background: #DBEAFE; color: #1E40AF; font-size: 0.6rem; padding: 3px 8px;">
                                            Transférée
                                        </span>
                                    </div>
                                    <div class="small text-secondary">
                                        <?= htmlspecialchars($prog['enseignant_prenom'] . ' ' . $prog['enseignant_nom']) ?>
                                        <span class="mx-1">·</span>
                                        <?= getMoisLibelle($prog['mois']) ?> <?= $prog['annee'] ?>
                                        <span class="mx-1">·</span>
                                        <?= htmlspecialchars($prog['classe_libelle']) ?>
                                    </div>
                                </div>
                                <span class="badge rounded-pill fw-semibold"
                                      style="background: #DBEAFE; color: #1E40AF; font-size: 0.65rem; padding: 5px 10px;">
                                    <?= date('d/m', strtotime($prog['date_transfert_directeur'])) ?>
                                </span>
                            </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="text-center py-4 text-secondary">
                            <i class="fas fa-inbox" style="font-size: 2rem; color: #CBD5E1;"></i>
                            <p class="mt-2 mb-0 small fw-semibold">Aucune progression transférée</p>
                            <small>Les progressions validées peuvent être transférées au directeur.</small>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- ============================================================ -->
            <!-- ===== CLASSES DU TYPE ===== -->
            <!-- ============================================================ -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-school me-2" style="color: #D4AF37;"></i>
                            Classes du <?= htmlspecialchars($type_libelle) ?>
                        </h6>
                    </div>

                    <?php if(count($classes_stats) > 0): ?>
                        <div class="row g-3">
                            <?php foreach($classes_stats as $classe): ?>
                                <div class="col-6 col-md-4 col-lg-3">
                                    <div class="p-3 rounded-3 h-100 text-center"
                                         style="background: #F8FAFC; border: 1px solid #E2E8F0;">
                                        <div class="fw-bold mb-2" style="color: #0A2540;">
                                            <?= htmlspecialchars($classe['libelle']) ?>
                                        </div>
                                        <div class="small text-secondary">
                                            <i class="fas fa-users me-1"></i><?= (int)($classe['nb_eleves'] ?? 0) ?> élèves
                                            <br>
                                            <i class="fas fa-chalkboard-teacher me-1"></i><?= (int)($classe['nb_enseignants'] ?? 0) ?> enseignants
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <div class="text-center py-4 text-secondary">
                            <i class="fas fa-school" style="font-size: 2rem; color: #CBD5E1;"></i>
                            <p class="mt-2 mb-0 small">Aucune classe trouvée pour ce type</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- ===== FOOTER ===== -->
            <div class="text-center text-secondary py-4 mt-4 border-top">
                <small>&copy; <?= date('Y') ?> Centre Scolaire Henri Asnath — Tous droits réservés</small>
            </div>

        </div>
    </main>

</div>

<!-- ===== BOOTSTRAP JS ===== -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>