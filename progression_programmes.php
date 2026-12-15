<?php
// progression_programmes.php - Gestion de la progression pédagogique
session_start();

// Vérifier si l'utilisateur est connecté
if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// ===== DÉTERMINER LE TYPE D'UTILISATEUR =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$user_id = $_SESSION['user_id'];
$role_nom = $_SESSION['role_nom'] ?? '';

$est_enseignant = ($type_utilisateur === 'enseignant' || $role_nom === 'ENSEIGNANT');
$est_responsable = ($role_nom === 'RESPONSABLE_PEDAGOGIQUE');
$est_direction = in_array($role_nom, ['DIRECTEUR_ETUDES', 'PROMOTEUR', 'DG', 'DGA', 'DAF'], true);

// Vérifier les autorisations
if(!$est_enseignant && !$est_responsable && !$est_direction) {
    header('Location: acces_refuse.php');
    exit;
}

// Récupérer les infos de l'enseignant
if($type_utilisateur === 'enseignant') {
    $stmt = $pdo->prepare("SELECT e.*, nv.libelle as niveau_libelle FROM enseignants e LEFT JOIN niveaux nv ON e.id_niveau = nv.id_niveau WHERE e.id_enseignant = ? AND e.actif = 1");
    $stmt->execute([$user_id]);
    $enseignant = $stmt->fetch();
    if(!$enseignant) {
        header('Location: logout.php');
        exit;
    }
    $niveau_enseignant = $enseignant['niveau_libelle'] ?? '';
    $est_creche_prescolaire = false;
    if($niveau_enseignant) {
        $libelle = strtolower($niveau_enseignant);
        if(strpos($libelle, 'crèche') !== false || strpos($libelle, 'creche') !== false || 
           strpos($libelle, 'préscolaire') !== false || strpos($libelle, 'prescolaire') !== false ||
           strpos($libelle, 'maternelle') !== false) {
            $est_creche_prescolaire = true;
        }
    }
} else {
    $niveau_enseignant = '';
    $est_creche_prescolaire = false;
}

// ===== FONCTION POUR DÉTERMINER LE TYPE DE NIVEAU =====
function estNiveauCrechePrescolaire($libelle) {
    if(empty($libelle)) return false;
    $libelle = strtolower($libelle);
    return (strpos($libelle, 'crèche') !== false || strpos($libelle, 'creche') !== false || 
            strpos($libelle, 'préscolaire') !== false || strpos($libelle, 'prescolaire') !== false ||
            strpos($libelle, 'maternelle') !== false);
}

// ===== TRAITEMENT DES FORMULAIRES =====
$message = '';
$erreur = '';

// Message de succès après redirection
if(isset($_GET['success']) && $_GET['success'] !== '') {
    $message = (string)$_GET['success'];
}

// === AJOUT/MODIFICATION D'UNE PROGRESSION (réservé aux enseignants) ===
if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $est_enseignant) {
    if($_POST['action'] == 'sauvegarder_progression') {
        $id_progression = (int)$_POST['id_progression'] ?? 0;
        $id_matiere = isset($_POST['id_matiere']) ? (int)$_POST['id_matiere'] : null;
        $id_competence = isset($_POST['id_competence']) ? (int)$_POST['id_competence'] : null;
        $mois = (int)$_POST['mois'];
        $annee = (int)$_POST['annee'];
        $chapitres_prevus = (int)$_POST['chapitres_prevus'];
        $chapitres_realises = (int)$_POST['chapitres_realises'];
        $seances_prevues = (int)$_POST['seances_prevues'];
        $seances_realisees = (int)$_POST['seances_realisees'];
        $observations = trim($_POST['observations'] ?? '');
        
        if(empty($mois) || empty($annee)) {
            $erreur = 'Veuillez remplir tous les champs obligatoires.';
        } elseif(!$id_matiere && !$id_competence) {
            $erreur = 'Veuillez sélectionner une matière ou une compétence.';
        } else {
            try {
                // Vérifier si une progression existe déjà pour cette combinaison
                $sql = "SELECT id_progression, est_complet, statut
                        FROM progression_programmes 
                        WHERE id_enseignant = ? 
                          AND mois = ? 
                          AND annee = ?";
                $params = [$user_id, $mois, $annee];
                
                if($id_matiere) {
                    $sql .= " AND id_matiere = ?";
                    $params[] = $id_matiere;
                } elseif($id_competence) {
                    $sql .= " AND id_competence = ? AND id_matiere IS NULL";
                    $params[] = $id_competence;
                }
                
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
                $existant = $stmt->fetch(PDO::FETCH_ASSOC);
                
                if($existant) {
                    // Vérifier si la progression est complète (ne peut plus être modifiée)
                    if($existant['est_complet'] == 1) {
                        $erreur = 'Cette progression est complète et ne peut plus être modifiée.';
                    } else {
                        // Mise à jour
                        $sql = "UPDATE progression_programmes 
                                SET chapitres_prevus = ?, chapitres_realises = ?,
                                    seances_prevues = ?, seances_realisees = ?,
                                    observations = ?
                                WHERE id_progression = ? AND id_enseignant = ?";
                        $stmt = $pdo->prepare($sql);
                        $stmt->execute([
                            $chapitres_prevus, $chapitres_realises,
                            $seances_prevues, $seances_realisees,
                            $observations,
                            $existant['id_progression'], $user_id
                        ]);
                        $message = 'Progression mise à jour avec succès !';
                    }
                } else {
                    // Nouvelle insertion
                    $sql = "INSERT INTO progression_programmes 
                            (id_enseignant, id_matiere, id_competence, mois, annee, 
                             chapitres_prevus, chapitres_realises,
                             seances_prevues, seances_realisees, observations)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
                    $stmt = $pdo->prepare($sql);
                    $stmt->execute([
                        $user_id, $id_matiere, $id_competence, $mois, $annee,
                        $chapitres_prevus, $chapitres_realises,
                        $seances_prevues, $seances_realisees,
                        $observations
                    ]);
                    $message = 'Progression enregistrée avec succès !';
                }
                
                // Redirection pour éviter le double envoi
                if(empty($erreur)) {
                    header('Location: progression_programmes.php?success=' . urlencode($message));
                    exit;
                }
            } catch(PDOException $e) {
                $erreur = 'Erreur : ' . $e->getMessage();
            }
        }
    }
    
    // === ENVOYER AU RESPONSABLE (réservé aux enseignants) ===
    if($_POST['action'] == 'envoyer_responsable' && $est_enseignant) {
        $id_progression = (int)$_POST['id_progression'];
        
        try {
            // Vérifier si la progression est déjà complète
            $stmt = $pdo->prepare("
                SELECT est_complet, statut 
                FROM progression_programmes 
                WHERE id_progression = ? AND id_enseignant = ?
            ");
            $stmt->execute([$id_progression, $user_id]);
            $prog = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if($prog && $prog['est_complet'] == 1) {
                $erreur = 'Cette progression est déjà complète.';
            } else {
                $stmt = $pdo->prepare("
                    UPDATE progression_programmes 
                    SET envoye = 1, 
                        date_envoi = NOW(), 
                        statut = 'EN_ATTENTE'
                    WHERE id_progression = ? AND id_enseignant = ?
                ");
                $stmt->execute([$id_progression, $user_id]);
                $message = 'Progression envoyée au responsable pédagogique avec succès !';
                
                header('Location: progression_programmes.php?success=' . urlencode($message));
                exit;
            }
        } catch(PDOException $e) {
            $erreur = 'Erreur : ' . $e->getMessage();
        }
    }
    
    // === VALIDER PAR LE RESPONSABLE (réservé au responsable pédagogique et direction) ===
    if($_POST['action'] == 'valider_progression' && ($est_responsable || $est_direction)) {
        $id_progression = (int)$_POST['id_progression'];
        $statut = $_POST['statut'] ?? 'VALIDE';
        $commentaire = trim($_POST['commentaire'] ?? '');
        
        try {
            $stmt = $pdo->prepare("
                UPDATE progression_programmes 
                SET statut = ?, 
                    commentaire_responsable = ?, 
                    date_validation = NOW(),
                    est_complet = 1
                WHERE id_progression = ?
            ");
            $stmt->execute([$statut, $commentaire, $id_progression]);
            $message = 'Progression ' . ($statut == 'VALIDE' ? 'validée' : 'renvoyée pour correction') . ' avec succès !';
            
            header('Location: progression_programmes.php?success=' . urlencode($message));
            exit;
        } catch(PDOException $e) {
            $erreur = 'Erreur : ' . $e->getMessage();
        }
    }
    
    // === TRANSFÉRER AU DIRECTEUR (réservé au responsable pédagogique) ===
    if($_POST['action'] == 'transférer_directeur' && $est_responsable) {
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
            
            header('Location: progression_programmes.php?success=' . urlencode($message));
            exit;
        } catch(PDOException $e) {
            $erreur = 'Erreur : ' . $e->getMessage();
        }
    }
}

// ===== RÉCUPÉRATION DES DONNÉES =====

// Récupérer les matières de l'enseignant (si ce n'est pas Crèche/Préscolaire)
if($est_enseignant && !$est_creche_prescolaire) {
    $stmt = $pdo->prepare("
        SELECT m.id_matiere, m.libelle, m.coefficient,
               GROUP_CONCAT(DISTINCT c.libelle SEPARATOR ', ') as classes,
               NULL as id_competence, NULL as competence_libelle, 'matiere' as type
        FROM matieres m
        JOIN matieres_classes mc ON m.id_matiere = mc.id_matiere
        JOIN classes c ON mc.id_classe = c.id_classe
        WHERE mc.id_enseignant = ?
        GROUP BY m.id_matiere
        ORDER BY m.libelle
    ");
    $stmt->execute([$user_id]);
    $elements = $stmt->fetchAll();
} elseif($est_enseignant && $est_creche_prescolaire) {
    // Pour Crèche/Préscolaire : récupérer les compétences
    $stmt = $pdo->prepare("
        SELECT c.id_competence, c.libelle, NULL as coefficient,
               NULL as classes,
               c.id_competence as id_competence, c.libelle as competence_libelle, 'competence' as type
        FROM competences c
        WHERE c.id_niveau = (SELECT id_niveau FROM enseignants WHERE id_enseignant = ?)
        ORDER BY c.libelle
    ");
    $stmt->execute([$user_id]);
    $elements = $stmt->fetchAll();
} else {
    // Pour responsable ou direction : toutes les matières et compétences
    $matieres_stmt = $pdo->query("
        SELECT m.id_matiere, m.libelle, m.coefficient,
               GROUP_CONCAT(DISTINCT c.libelle SEPARATOR ', ') as classes,
               NULL as id_competence, NULL as competence_libelle, 'matiere' as type
        FROM matieres m
        JOIN matieres_classes mc ON m.id_matiere = mc.id_matiere
        JOIN classes c ON mc.id_classe = c.id_classe
        GROUP BY m.id_matiere
        ORDER BY m.libelle
    ");
    $matieres = $matieres_stmt->fetchAll();
    
    $competences_stmt = $pdo->query("
        SELECT c.id_competence, c.libelle, NULL as coefficient,
               NULL as classes,
               c.id_competence as id_competence, c.libelle as competence_libelle, 'competence' as type
        FROM competences c
        ORDER BY c.libelle
    ");
    $competences = $competences_stmt->fetchAll();
    
    $elements = array_merge($matieres, $competences);
}

// Récupérer les progressions
if($est_enseignant) {
    $stmt = $pdo->prepare("
        SELECT p.*, 
               m.libelle as matiere_libelle, m.coefficient,
               c.libelle as competence_libelle,
               e.nom as enseignant_nom, e.prenom as enseignant_prenom
        FROM progression_programmes p
        LEFT JOIN matieres m ON p.id_matiere = m.id_matiere
        LEFT JOIN competences c ON p.id_competence = c.id_competence
        JOIN enseignants e ON p.id_enseignant = e.id_enseignant
        WHERE p.id_enseignant = ?
        ORDER BY p.annee DESC, p.mois DESC, p.date_mise_a_jour DESC
    ");
    $stmt->execute([$user_id]);
    $progressions = $stmt->fetchAll();
} else {
    // Pour responsable ou direction : toutes les progressions
    $stmt = $pdo->prepare("
        SELECT p.*, 
               m.libelle as matiere_libelle, m.coefficient,
               c.libelle as competence_libelle,
               e.nom as enseignant_nom, e.prenom as enseignant_prenom
        FROM progression_programmes p
        LEFT JOIN matieres m ON p.id_matiere = m.id_matiere
        LEFT JOIN competences c ON p.id_competence = c.id_competence
        JOIN enseignants e ON p.id_enseignant = e.id_enseignant
        ORDER BY p.date_mise_a_jour DESC
    ");
    $stmt->execute();
    $progressions = $stmt->fetchAll();
}

// Mois pour le select
$mois_liste = [
    1 => 'Janvier', 2 => 'Février', 3 => 'Mars', 4 => 'Avril',
    5 => 'Mai', 6 => 'Juin', 7 => 'Juillet', 8 => 'Août',
    9 => 'Septembre', 10 => 'Octobre', 11 => 'Novembre', 12 => 'Décembre'
];

// Années pour le select
$annees = [];
for($i = date('Y') - 1; $i <= date('Y') + 1; $i++) {
    $annees[] = $i;
}

// Messages non lus pour la messagerie
$stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE id_destinataire = ? AND lu = 0");
$stmt->execute([$_SESSION['user_id']]);
$non_lus = $stmt->fetch()['total'] ?? 0;

// ===== STATISTIQUES =====
$stats = [
    'total' => count($progressions),
    'valides' => 0,
    'en_attente' => 0,
    'rejetes' => 0,
    'envoyes' => 0,
    'completes' => 0
];

foreach($progressions as $p) {
    if(isset($p['envoye']) && $p['envoye'] == 1) {
        $stats['envoyes']++;
    }
    if(isset($p['est_complet']) && $p['est_complet'] == 1) {
        $stats['completes']++;
    }
    if(isset($p['statut'])) {
        if($p['statut'] == 'VALIDE') {
            $stats['valides']++;
        } elseif($p['statut'] == 'REJETE') {
            $stats['rejetes']++;
        } elseif($p['statut'] == 'EN_ATTENTE') {
            $stats['en_attente']++;
        }
    }
}
$stats['en_attente'] = $stats['total'] - $stats['valides'] - $stats['rejetes'];

// Déterminer la vue
$vue = $_GET['vue'] ?? 'mes_progressions';
$progression_modif = null;

if(isset($_GET['edit']) && $_GET['edit'] > 0) {
    $stmt = $pdo->prepare("
        SELECT p.*, m.libelle as matiere_libelle, c.libelle as competence_libelle
        FROM progression_programmes p
        LEFT JOIN matieres m ON p.id_matiere = m.id_matiere
        LEFT JOIN competences c ON p.id_competence = c.id_competence
        WHERE p.id_progression = ? AND p.id_enseignant = ?
    ");
    $stmt->execute([$_GET['edit'], $user_id]);
    $progression_modif = $stmt->fetch();
}

// Fonction pour le statut
function getStatutBadge($statut) {
    $badges = [
        'VALIDE' => '<span class="badge bg-success"><i class="fas fa-check"></i> Validé</span>',
        'EN_ATTENTE' => '<span class="badge bg-warning text-dark"><i class="fas fa-clock"></i> En attente</span>',
        'REJETE' => '<span class="badge bg-danger"><i class="fas fa-times"></i> Rejeté</span>'
    ];
    return $badges[$statut] ?? '<span class="badge bg-secondary">Non envoyé</span>';
}

function getMoisLibelle($mois) {
    $mois_liste = [
        1 => 'Janvier', 2 => 'Février', 3 => 'Mars', 4 => 'Avril',
        5 => 'Mai', 6 => 'Juin', 7 => 'Juillet', 8 => 'Août',
        9 => 'Septembre', 10 => 'Octobre', 11 => 'Novembre', 12 => 'Décembre'
    ];
    return $mois_liste[$mois] ?? $mois;
}
// ===== LIEN TABLEAU DE BORD SELON LE RÔLE =====
function lienTableauDeBord($role_nom, $type_utilisateur) {
    if ($type_utilisateur === 'enseignant' || $role_nom === 'ENSEIGNANT') {
        return 'admin_enseignant_dashboard.php';
    }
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
        default:                        return 'admin_enseignant_dashboard.php';
    }
}
$lien_dashboard = lienTableauDeBord($role_nom, $type_utilisateur);

// ===== RÉCUPÉRATION UTILISATEUR POUR SIDEBAR =====
if ($type_utilisateur === 'enseignant') {
    $stmt = $pdo->prepare("SELECT * FROM enseignants WHERE id_enseignant = ? LIMIT 1");
} elseif ($type_utilisateur === 'utilisateur') {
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
    <title>Progression des programmes - Centre Scolaire Henri Asnath</title>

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

                <a href="<?= htmlspecialchars($lien_dashboard) ?>"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
                </a>

                <a href="progression_programmes.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                    <i class="fas fa-chart-line" style="width: 20px; text-align: center;"></i>
                    <span class="flex-grow-1"><?= $est_enseignant ? 'Progression' : 'Progressions' ?></span>
                </a>

                <a href="admin_messagerie.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-envelope" style="width: 20px; text-align: center;"></i>
                    <span class="flex-grow-1">Messagerie</span>
                    <?php if($non_lus > 0): ?>
                        <span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;">
                            <?= (int)$non_lus ?>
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
                        <?= htmlspecialchars($role_nom ?: 'Utilisateur') ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">

            <p class="text-uppercase fw-bold mb-2 px-2 mt-2"
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                Menu principal
            </p>

            <a href="<?= htmlspecialchars($lien_dashboard) ?>"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
            </a>

            <a href="progression_programmes.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                <i class="fas fa-chart-line" style="width: 20px; text-align: center;"></i>
                <span class="flex-grow-1"><?= $est_enseignant ? 'Progression' : 'Progressions' ?></span>
            </a>

            <a href="admin_messagerie.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-envelope" style="width: 20px; text-align: center;"></i>
                <span class="flex-grow-1">Messagerie</span>
                <?php if($non_lus > 0): ?>
                    <span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;">
                        <?= (int)$non_lus ?>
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
                            <i class="fas fa-chart-line me-2" style="color: #D4AF37;"></i>
                            Progression des programmes
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-calendar-alt me-1" style="color: #D4AF37;"></i>
                            <?php
                            $jours_fr = ['Sunday'=>'Dimanche','Monday'=>'Lundi','Tuesday'=>'Mardi','Wednesday'=>'Mercredi','Thursday'=>'Jeudi','Friday'=>'Vendredi','Saturday'=>'Samedi'];
                            $mois_fr  = ['January'=>'Janvier','February'=>'Février','March'=>'Mars','April'=>'Avril','May'=>'Mai','June'=>'Juin','July'=>'Juillet','August'=>'Août','September'=>'Septembre','October'=>'Octobre','November'=>'Novembre','December'=>'Décembre'];
                            echo $jours_fr[date('l')] . ' ' . date('d') . ' ' . $mois_fr[date('F')] . ' ' . date('Y');
                            ?>
                            <?php if($est_enseignant): ?>
                                <span class="badge rounded-pill ms-2 fw-semibold"
                                      style="background: rgba(10, 37, 64, 0.08); color: #0A2540;">
                                    <i class="fas fa-chalkboard-teacher me-1" style="color: #D4AF37;"></i>Enseignant
                                </span>
                                <?php if($est_creche_prescolaire): ?>
                                    <span class="badge rounded-pill ms-1 fw-semibold"
                                          style="background: #DBEAFE; color: #1E40AF;">
                                        Crèche / Préscolaire
                                    </span>
                                <?php endif; ?>
                            <?php elseif($est_responsable): ?>
                                <span class="badge rounded-pill ms-2 fw-semibold"
                                      style="background: rgba(212, 175, 55, 0.15); color: #B8941F;">
                                    <i class="fas fa-user-tie me-1"></i>Responsable pédagogique
                                </span>
                            <?php elseif($est_direction): ?>
                                <span class="badge rounded-pill ms-2 fw-semibold"
                                      style="background: #EDE9FE; color: #5B21B6;">
                                    <i class="fas fa-crown me-1"></i>Direction
                                </span>
                            <?php endif; ?>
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

            <!-- ============================================================ -->
            <!-- ===== STATISTIQUES ===== -->
            <!-- ============================================================ -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 1.3rem;">
                                <i class="fas fa-file-alt"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;">
                            <?= (int)$stats['total'] ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Total progressions</div>
                    </div>
                </div>

                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.3rem;">
                                <i class="fas fa-check-circle"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #059669; letter-spacing: -0.5px;">
                            <?= (int)$stats['valides'] ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Validées</div>
                    </div>
                </div>

                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(245, 158, 11, 0.12); color: #D97706; font-size: 1.3rem;">
                                <i class="fas fa-clock"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #D97706; letter-spacing: -0.5px;">
                            <?= (int)$stats['en_attente'] ?>
                        </div>
                        <div class="small text-secondary fw-semibold">En attente</div>
                    </div>
                </div>

                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(220, 38, 38, 0.12); color: #DC2626; font-size: 1.3rem;">
                                <i class="fas fa-times-circle"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #DC2626; letter-spacing: -0.5px;">
                            <?= (int)$stats['rejetes'] ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Rejetées</div>
                    </div>
                </div>
            </div>

            <!-- ============================================================ -->
            <!-- ===== FORMULAIRE DE SAISIE (enseignants uniquement) ===== -->
            <!-- ============================================================ -->
            <?php if($est_enseignant): ?>
                <div class="card border-0 rounded-4 shadow-sm mb-4">
                    <div class="card-header bg-white border-bottom py-3 px-4" style="border-color: #F1F5F9 !important;">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas <?= $progression_modif ? 'fa-edit' : 'fa-plus-circle' ?> me-2" style="color: #D4AF37;"></i>
                            <?= $progression_modif ? 'Modifier la progression' : 'Ajouter une progression' ?>
                            <?php if($progression_modif && isset($progression_modif['est_complet']) && $progression_modif['est_complet'] == 1): ?>
                                <span class="badge rounded-pill ms-2 fw-semibold"
                                      style="background: #DCFCE7; color: #166534; font-size: 0.7rem; padding: 5px 12px;">
                                    <i class="fas fa-check-circle me-1"></i> Complète
                                </span>
                            <?php endif; ?>
                        </h6>
                    </div>
                    <div class="card-body p-4">

                        <?php if($progression_modif && isset($progression_modif['est_complet']) && $progression_modif['est_complet'] == 1): ?>
                            <div class="alert border-0 rounded-3 mb-3 d-flex align-items-start"
                                 style="background: #DBEAFE; color: #1E40AF;">
                                <i class="fas fa-info-circle me-2 mt-1"></i>
                                <div class="small">
                                    Cette progression est <strong>complète</strong> et ne peut plus être modifiée.
                                    <?php if(isset($progression_modif['statut']) && $progression_modif['statut'] == 'REJETE'): ?>
                                        <br>Elle a été <strong class="text-danger">rejetée</strong>. Veuillez contacter votre responsable pédagogique.
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endif; ?>

                        <form method="POST">
                            <input type="hidden" name="action" value="sauvegarder_progression">
                            <?php if($progression_modif): ?>
                                <input type="hidden" name="id_progression" value="<?= (int)$progression_modif['id_progression'] ?>">
                            <?php endif; ?>

                            <div class="row g-3">
                                <div class="col-md-4">
                                    <label class="form-label fw-semibold small text-uppercase"
                                           style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                        <i class="fas <?= $est_creche_prescolaire ? 'fa-tasks' : 'fa-book' ?> me-1" style="color: #D4AF37;"></i>
                                        <?= $est_creche_prescolaire ? 'Compétence' : 'Matière' ?> <span class="text-danger">*</span>
                                    </label>
                                    <select name="<?= $est_creche_prescolaire ? 'id_competence' : 'id_matiere' ?>" required
                                            class="form-select rounded-3"
                                            style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                                        <option value="">-- Sélectionner --</option>
                                        <?php foreach($elements as $element): ?>
                                            <option value="<?= $element[$est_creche_prescolaire ? 'id_competence' : 'id_matiere'] ?>"
                                                <?= ($progression_modif && 
                                                    (($est_creche_prescolaire && $progression_modif['id_competence'] == $element['id_competence']) ||
                                                     (!$est_creche_prescolaire && $progression_modif['id_matiere'] == $element['id_matiere']))) ? 'selected' : '' ?>>
                                                <?= htmlspecialchars($element[$est_creche_prescolaire ? 'competence_libelle' : 'libelle']) ?>
                                                <?php if(!$est_creche_prescolaire && !empty($element['classes'])): ?>
                                                    — <?= htmlspecialchars($element['classes']) ?>
                                                <?php endif; ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="col-md-3">
                                    <label class="form-label fw-semibold small text-uppercase"
                                           style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                        <i class="fas fa-calendar me-1" style="color: #D4AF37;"></i>Mois <span class="text-danger">*</span>
                                    </label>
                                    <select name="mois" required class="form-select rounded-3"
                                            style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                                        <option value="">-- Sélectionner --</option>
                                        <?php foreach($mois_liste as $num => $libelle): ?>
                                            <option value="<?= $num ?>" <?= ($progression_modif && $progression_modif['mois'] == $num) ? 'selected' : '' ?>>
                                                <?= $libelle ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="col-md-3">
                                    <label class="form-label fw-semibold small text-uppercase"
                                           style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                        <i class="fas fa-calendar-alt me-1" style="color: #D4AF37;"></i>Année <span class="text-danger">*</span>
                                    </label>
                                    <select name="annee" required class="form-select rounded-3"
                                            style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                                        <option value="">-- Sélectionner --</option>
                                        <?php foreach($annees as $annee): ?>
                                            <option value="<?= $annee ?>" <?= ($progression_modif && $progression_modif['annee'] == $annee) ? 'selected' : '' ?>>
                                                <?= $annee ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="col-md-2">
                                    <label class="form-label fw-semibold small text-uppercase"
                                           style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                        <i class="fas fa-info-circle me-1" style="color: #D4AF37;"></i>Statut
                                    </label>
                                    <input type="text" readonly
                                           value="<?= $progression_modif ? strip_tags(getStatutBadge($progression_modif['statut'] ?? 'EN_ATTENTE')) : 'Non envoyé' ?>"
                                           class="form-control rounded-3"
                                           style="background: #F1F5F9; border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                                </div>

                                <div class="col-md-3">
                                    <label class="form-label fw-semibold small text-uppercase"
                                           style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                        <i class="fas fa-list-ol me-1" style="color: #D4AF37;"></i>Activités prévues
                                    </label>
                                    <input type="number" name="chapitres_prevus" min="0"
                                           value="<?= $progression_modif ? (int)$progression_modif['chapitres_prevus'] : '' ?>"
                                           class="form-control rounded-3"
                                           style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                                </div>

                                <div class="col-md-3">
                                    <label class="form-label fw-semibold small text-uppercase"
                                           style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                        <i class="fas fa-check me-1" style="color: #D4AF37;"></i>Activités réalisées
                                    </label>
                                    <input type="number" name="chapitres_realises" min="0"
                                           value="<?= $progression_modif ? (int)$progression_modif['chapitres_realises'] : '' ?>"
                                           class="form-control rounded-3"
                                           style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                                </div>

                                <div class="col-md-3">
                                    <label class="form-label fw-semibold small text-uppercase"
                                           style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                        <i class="fas fa-clock me-1" style="color: #D4AF37;"></i>Séances prévues
                                    </label>
                                    <input type="number" name="seances_prevues" min="0"
                                           value="<?= $progression_modif ? (int)$progression_modif['seances_prevues'] : '' ?>"
                                           class="form-control rounded-3"
                                           style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                                </div>

                                <div class="col-md-3">
                                    <label class="form-label fw-semibold small text-uppercase"
                                           style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                        <i class="fas fa-clock me-1" style="color: #D4AF37;"></i>Séances réalisées
                                    </label>
                                    <input type="number" name="seances_realisees" min="0"
                                           value="<?= $progression_modif ? (int)$progression_modif['seances_realisees'] : '' ?>"
                                           class="form-control rounded-3"
                                           style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                                </div>

                                <div class="col-12">
                                    <label class="form-label fw-semibold small text-uppercase"
                                           style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                        <i class="fas fa-comment me-1" style="color: #D4AF37;"></i>Observations
                                    </label>
                                    <textarea name="observations" rows="3"
                                              placeholder="Observations sur la progression..."
                                              class="form-control rounded-3"
                                              style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;"><?= $progression_modif ? htmlspecialchars($progression_modif['observations']) : '' ?></textarea>
                                </div>

                                <div class="col-12 d-flex gap-2 flex-wrap">
                                    <?php if(!$progression_modif || (isset($progression_modif['est_complet']) && $progression_modif['est_complet'] == 0)): ?>
                                        <button type="submit" class="btn rounded-pill fw-semibold text-white px-4"
                                                style="background: #0A2540; border: none; padding: 10px 24px;">
                                            <i class="fas fa-save me-1" style="color: #D4AF37;"></i>
                                            <?= $progression_modif ? 'Mettre à jour' : 'Enregistrer' ?>
                                        </button>
                                    <?php else: ?>
                                        <button type="button" class="btn rounded-pill fw-semibold px-4" disabled
                                                style="background: #F1F5F9; color: #94A3B8; border: none; padding: 10px 24px;">
                                            <i class="fas fa-lock me-1"></i> Modification non autorisée
                                        </button>
                                    <?php endif; ?>

                                    <?php if($progression_modif): ?>
                                        <a href="progression_programmes.php"
                                           class="btn rounded-pill fw-semibold px-4"
                                           style="background: #F1F5F9; color: #64748B; border: none; padding: 10px 24px;">
                                            <i class="fas fa-times me-1"></i> Annuler
                                        </a>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>
            <?php endif; ?>

            <!-- ============================================================ -->
            <!-- ===== LISTE DES PROGRESSIONS ===== -->
            <!-- ============================================================ -->
            <div class="card border-0 rounded-4 shadow-sm">
                <div class="card-body p-4">

                    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-list me-2" style="color: #D4AF37;"></i>
                            <?= $est_enseignant ? 'Mes progressions' : 'Progressions des enseignants' ?>
                            <span class="text-secondary fw-normal ms-1" style="font-size: 0.85rem;">
                                (<?= count($progressions) ?>)
                            </span>
                        </h6>
                    </div>

                    <?php if(count($progressions) > 0): ?>
                        <?php foreach($progressions as $prog):
                            $taux_chapitres = ($prog['chapitres_prevus'] ?? 0) > 0 ? round(($prog['chapitres_realises'] / $prog['chapitres_prevus']) * 100) : 0;
                            $taux_seances  = ($prog['seances_prevues'] ?? 0) > 0 ? round(($prog['seances_realisees'] / $prog['seances_prevues']) * 100) : 0;
                            $taux_global   = $taux_chapitres > 0 ? round(($taux_chapitres + $taux_seances) / 2) : $taux_seances;

                            $couleur_taux = '#DC2626';
                            if($taux_global >= 75)      $couleur_taux = '#059669';
                            elseif($taux_global >= 50)  $couleur_taux = '#D97706';

                            $est_complet = isset($prog['est_complet']) && $prog['est_complet'] == 1;
                            $est_valide  = isset($prog['statut']) && $prog['statut'] == 'VALIDE';
                            $est_rejete  = isset($prog['statut']) && $prog['statut'] == 'REJETE';
                            $est_envoye  = isset($prog['envoye']) && $prog['envoye'] == 1;

                            $libelle_progression = $prog['matiere_libelle'] ?? $prog['competence_libelle'] ?? 'Non défini';
                            $type_progression = $prog['matiere_libelle'] ? 'Matière' : 'Compétence';
                        ?>
                            <div class="p-3 mb-3 rounded-4" style="border: 1px solid #E2E8F0; background: #FFFFFF;">

                                <!-- Header -->
                                <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-2">
                                    <div>
                                        <div class="fw-bold d-flex align-items-center flex-wrap gap-2"
                                             style="color: #0A2540; font-size: 0.95rem;">
                                            <i class="fas <?= $prog['matiere_libelle'] ? 'fa-book' : 'fa-tasks' ?>" style="color: #D4AF37;"></i>
                                            <?= htmlspecialchars($libelle_progression) ?>
                                            <span class="badge rounded-pill fw-semibold"
                                                  style="background: #F1F5F9; color: #475569; font-size: 0.65rem; padding: 3px 10px;">
                                                <?= $type_progression ?>
                                            </span>
                                            <?php if($est_complet): ?>
                                                <span class="badge rounded-pill fw-semibold"
                                                      style="background: #DCFCE7; color: #166534; font-size: 0.65rem; padding: 3px 10px;">
                                                    <i class="fas fa-check-circle me-1"></i>Complet
                                                </span>
                                            <?php else: ?>
                                                <span class="badge rounded-pill fw-semibold"
                                                      style="background: #FEF3C7; color: #92400E; font-size: 0.65rem; padding: 3px 10px;">
                                                    <i class="fas fa-clock me-1"></i>En cours
                                                </span>
                                            <?php endif; ?>
                                        </div>

                                        <?php if(!$est_enseignant): ?>
                                            <div class="small text-secondary mt-1">
                                                <i class="fas fa-user me-1"></i>
                                                <?= htmlspecialchars($prog['enseignant_prenom'] . ' ' . $prog['enseignant_nom']) ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>

                                    <div class="text-end">
                                        <div class="small text-secondary mb-1">
                                            <i class="far fa-calendar-alt me-1"></i>
                                            <?= getMoisLibelle($prog['mois']) ?> <?= $prog['annee'] ?>
                                        </div>
                                        <div>
                                            <?= getStatutBadge($prog['statut'] ?? ($prog['envoye'] ? 'EN_ATTENTE' : '')) ?>
                                            <?php if($est_envoye && !$est_complet): ?>
                                                <span class="badge rounded-pill fw-semibold ms-1"
                                                      style="background: #DBEAFE; color: #1E40AF; font-size: 0.65rem; padding: 3px 10px;">
                                                    <i class="fas fa-paper-plane me-1"></i>Envoyé
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>

                                <!-- Barres de progression -->
                                <div class="row g-2 mt-2">
                                    <div class="col-md-4">
                                        <div class="d-flex justify-content-between align-items-center mb-1">
                                            <small class="text-secondary">Activités</small>
                                            <small class="fw-bold" style="color: #0A2540;">
                                                <?= (int)$prog['chapitres_realises'] ?>/<?= (int)$prog['chapitres_prevus'] ?>
                                            </small>
                                        </div>
                                        <div class="rounded-pill overflow-hidden" style="height: 6px; background: #F1F5F9;">
                                            <div style="width: <?= $taux_chapitres ?>%; height: 100%; background: <?= $taux_chapitres >= 75 ? '#059669' : ($taux_chapitres >= 50 ? '#D97706' : '#DC2626') ?>; transition: width 0.3s;"></div>
                                        </div>
                                    </div>

                                    <div class="col-md-4">
                                        <div class="d-flex justify-content-between align-items-center mb-1">
                                            <small class="text-secondary">Séances</small>
                                            <small class="fw-bold" style="color: #0A2540;">
                                                <?= (int)$prog['seances_realisees'] ?>/<?= (int)$prog['seances_prevues'] ?>
                                            </small>
                                        </div>
                                        <div class="rounded-pill overflow-hidden" style="height: 6px; background: #F1F5F9;">
                                            <div style="width: <?= $taux_seances ?>%; height: 100%; background: <?= $taux_seances >= 75 ? '#059669' : ($taux_seances >= 50 ? '#D97706' : '#DC2626') ?>; transition: width 0.3s;"></div>
                                        </div>
                                    </div>

                                    <div class="col-md-4 text-end">
                                        <small class="fw-bold" style="color: <?= $couleur_taux ?>;">
                                            <i class="fas fa-percent"></i> <?= $taux_global ?>% de réalisation
                                        </small>
                                    </div>
                                </div>

                                <!-- Observations -->
                                <?php if(!empty($prog['observations'])): ?>
                                    <div class="mt-2 small text-secondary">
                                        <i class="fas fa-comment me-1" style="color: #D4AF37;"></i>
                                        <?= htmlspecialchars($prog['observations']) ?>
                                    </div>
                                <?php endif; ?>

                                <?php if(!empty($prog['commentaire_responsable'])): ?>
                                    <div class="mt-2 p-2 rounded-3 small"
                                         style="background: #F8FAFC; border-left: 3px solid #D4AF37;">
                                        <i class="fas fa-user-tie me-1" style="color: #B8941F;"></i>
                                        <strong style="color: #0A2540;">Responsable :</strong>
                                        <?= htmlspecialchars($prog['commentaire_responsable']) ?>
                                    </div>
                                <?php endif; ?>

                                <!-- Actions -->
                                <div class="mt-3 d-flex gap-2 flex-wrap align-items-center">
                                    <?php if($est_enseignant && !$est_complet): ?>
                                        <?php if(!$est_envoye): ?>
                                            <form method="POST" class="d-inline">
                                                <input type="hidden" name="action" value="envoyer_responsable">
                                                <input type="hidden" name="id_progression" value="<?= (int)$prog['id_progression'] ?>">
                                                <button type="submit" class="btn btn-sm rounded-pill fw-semibold"
                                                        style="background: #DCFCE7; color: #166534; border: none; padding: 6px 16px;"
                                                        onclick="return confirm('Envoyer cette progression au responsable pédagogique ?')">
                                                    <i class="fas fa-paper-plane me-1"></i> Envoyer au responsable
                                                </button>
                                            </form>
                                        <?php else: ?>
                                            <span class="badge rounded-pill fw-semibold"
                                                  style="background: #DBEAFE; color: #1E40AF; font-size: 0.7rem; padding: 5px 12px;">
                                                <i class="fas fa-paper-plane me-1"></i> Envoyé au responsable
                                            </span>
                                        <?php endif; ?>

                                        <a href="?edit=<?= (int)$prog['id_progression'] ?>"
                                           class="btn btn-sm rounded-pill fw-semibold"
                                           style="background: #FEF3C7; color: #92400E; border: none; padding: 6px 16px;">
                                            <i class="fas fa-edit me-1"></i> Modifier
                                        </a>

                                        <?php if($est_rejete): ?>
                                            <span class="badge rounded-pill fw-semibold"
                                                  style="background: #FEE2E2; color: #991B1B; font-size: 0.7rem; padding: 5px 12px;">
                                                <i class="fas fa-times me-1"></i> Rejeté - Veuillez modifier et renvoyer
                                            </span>
                                        <?php endif; ?>

                                    <?php elseif($est_enseignant && $est_complet && $est_valide): ?>
                                        <span class="badge rounded-pill fw-semibold"
                                              style="background: #DCFCE7; color: #166534; font-size: 0.7rem; padding: 5px 12px;">
                                            <i class="fas fa-check-circle me-1"></i> Progression validée et complète
                                        </span>

                                    <?php elseif($est_enseignant && $est_complet && $est_rejete): ?>
                                        <span class="badge rounded-pill fw-semibold"
                                              style="background: #FEE2E2; color: #991B1B; font-size: 0.7rem; padding: 5px 12px;">
                                            <i class="fas fa-times-circle me-1"></i> Progression rejetée
                                        </span>
                                        <small class="text-secondary ms-1">Contactez votre responsable pédagogique</small>
                                    <?php endif; ?>

                                    <?php if($est_responsable || $est_direction): ?>
                                        <?php if(!$est_complet): ?>
                                            <button type="button" class="btn btn-sm rounded-pill fw-semibold"
                                                    style="background: #DCFCE7; color: #166534; border: none; padding: 6px 16px;"
                                                    data-bs-toggle="modal" data-bs-target="#validerModal<?= (int)$prog['id_progression'] ?>">
                                                <i class="fas fa-check me-1"></i> Valider
                                            </button>
                                            <?php if($est_envoye): ?>
                                                <button type="button" class="btn btn-sm rounded-pill fw-semibold"
                                                        style="background: #FEF3C7; color: #92400E; border: none; padding: 6px 16px;"
                                                        data-bs-toggle="modal" data-bs-target="#rejeterModal<?= (int)$prog['id_progression'] ?>">
                                                    <i class="fas fa-times me-1"></i> Rejeter
                                                </button>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="badge rounded-pill fw-semibold"
                                                  style="background: <?= $est_valide ? '#DCFCE7' : '#FEE2E2' ?>;
                                                         color: <?= $est_valide ? '#166534' : '#991B1B' ?>;
                                                         font-size: 0.7rem; padding: 5px 12px;">
                                                <?= $est_valide ? '<i class="fas fa-check-circle me-1"></i> Validé' : '<i class="fas fa-times-circle me-1"></i> Rejeté' ?>
                                            </span>
                                            <?php if($est_responsable && $est_valide && empty($prog['transfert_directeur'])): ?>
                                                <button type="button" class="btn btn-sm rounded-pill fw-semibold ms-1"
                                                        style="background: #DBEAFE; color: #1E40AF; border: none; padding: 6px 16px;"
                                                        data-bs-toggle="modal" data-bs-target="#transfertModal<?= (int)$prog['id_progression'] ?>">
                                                    <i class="fas fa-share-square me-1"></i> Transférer au directeur
                                                </button>
                                            <?php endif; ?>
                                            <?php if(!empty($prog['transfert_directeur'])): ?>
                                                <span class="badge rounded-pill fw-semibold ms-1"
                                                      style="background: #DBEAFE; color: #1E40AF; font-size: 0.7rem; padding: 5px 12px;">
                                                    <i class="fas fa-paper-plane me-1"></i> Transférée
                                                </span>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    <?php endif; ?>

                                    <small class="text-secondary ms-auto">
                                        <i class="far fa-clock me-1"></i>
                                        Mis à jour le <?= date('d/m/Y H:i', strtotime($prog['date_mise_a_jour'] ?? 'now')) ?>
                                    </small>
                                </div>

                            </div>

                            <!-- ===== MODALES ===== -->
                            <?php if($est_responsable || $est_direction): ?>

                                <!-- Modal Valider -->
                                <div class="modal fade" id="validerModal<?= (int)$prog['id_progression'] ?>" tabindex="-1">
                                    <div class="modal-dialog modal-dialog-centered">
                                        <div class="modal-content border-0 rounded-4 overflow-hidden">
                                            <div class="modal-header text-white border-0"
                                                 style="background: linear-gradient(135deg, #059669 0%, #047857 100%);">
                                                <h5 class="modal-title fw-bold">
                                                    <i class="fas fa-check me-2"></i> Valider la progression
                                                </h5>
                                                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                                            </div>
                                            <form method="POST">
                                                <div class="modal-body p-4">
                                                    <input type="hidden" name="action" value="valider_progression">
                                                    <input type="hidden" name="id_progression" value="<?= (int)$prog['id_progression'] ?>">
                                                    <input type="hidden" name="statut" value="VALIDE">

                                                    <div class="mb-3">
                                                        <div class="small text-secondary"><?= $prog['matiere_libelle'] ? 'Matière' : 'Compétence' ?></div>
                                                        <strong style="color: #0A2540;"><?= htmlspecialchars($libelle_progression) ?></strong>
                                                    </div>
                                                    <div class="mb-3">
                                                        <div class="small text-secondary">Enseignant</div>
                                                        <strong style="color: #0A2540;"><?= htmlspecialchars($prog['enseignant_prenom'] . ' ' . $prog['enseignant_nom']) ?></strong>
                                                    </div>
                                                    <div class="mb-3">
                                                        <div class="small text-secondary">Période</div>
                                                        <strong style="color: #0A2540;"><?= getMoisLibelle($prog['mois']) ?> <?= $prog['annee'] ?></strong>
                                                    </div>
                                                    <div class="mb-3">
                                                        <div class="small text-secondary">Taux de réalisation</div>
                                                        <strong style="color: <?= $couleur_taux ?>; font-size: 1.1rem;"><?= $taux_global ?>%</strong>
                                                    </div>
                                                    <div class="mb-3">
                                                        <label class="form-label fw-semibold small text-uppercase"
                                                               style="color: #0A2540; font-size: 0.72rem;">
                                                            <i class="fas fa-comment me-1" style="color: #D4AF37;"></i>Commentaire (optionnel)
                                                        </label>
                                                        <textarea name="commentaire" rows="3"
                                                                  placeholder="Ajouter un commentaire..."
                                                                  class="form-control rounded-3"
                                                                  style="border: 2px solid #E2E8F0; padding: 10px 14px;"></textarea>
                                                    </div>
                                                </div>
                                                <div class="modal-footer border-0">
                                                    <button type="button" class="btn rounded-pill fw-semibold px-4"
                                                            style="background: #F1F5F9; color: #64748B; border: none;"
                                                            data-bs-dismiss="modal">
                                                        Annuler
                                                    </button>
                                                    <button type="submit" class="btn rounded-pill fw-semibold text-white px-4"
                                                            style="background: #059669; border: none;">
                                                        <i class="fas fa-check me-1"></i> Valider
                                                    </button>
                                                </div>
                                            </form>
                                        </div>
                                    </div>
                                </div>

                                <!-- Modal Rejeter -->
                                <div class="modal fade" id="rejeterModal<?= (int)$prog['id_progression'] ?>" tabindex="-1">
                                    <div class="modal-dialog modal-dialog-centered">
                                        <div class="modal-content border-0 rounded-4 overflow-hidden">
                                            <div class="modal-header text-white border-0"
                                                 style="background: linear-gradient(135deg, #DC2626 0%, #991B1B 100%);">
                                                <h5 class="modal-title fw-bold">
                                                    <i class="fas fa-times me-2"></i> Rejeter la progression
                                                </h5>
                                                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                                            </div>
                                            <form method="POST">
                                                <div class="modal-body p-4">
                                                    <input type="hidden" name="action" value="valider_progression">
                                                    <input type="hidden" name="id_progression" value="<?= (int)$prog['id_progression'] ?>">
                                                    <input type="hidden" name="statut" value="REJETE">

                                                    <div class="mb-3">
                                                        <div class="small text-secondary"><?= $prog['matiere_libelle'] ? 'Matière' : 'Compétence' ?></div>
                                                        <strong style="color: #0A2540;"><?= htmlspecialchars($libelle_progression) ?></strong>
                                                    </div>
                                                    <div class="mb-3">
                                                        <div class="small text-secondary">Enseignant</div>
                                                        <strong style="color: #0A2540;"><?= htmlspecialchars($prog['enseignant_prenom'] . ' ' . $prog['enseignant_nom']) ?></strong>
                                                    </div>
                                                    <div class="mb-3">
                                                        <div class="small text-secondary">Période</div>
                                                        <strong style="color: #0A2540;"><?= getMoisLibelle($prog['mois']) ?> <?= $prog['annee'] ?></strong>
                                                    </div>
                                                    <div class="mb-3">
                                                        <label class="form-label fw-semibold small text-uppercase"
                                                               style="color: #0A2540; font-size: 0.72rem;">
                                                            <i class="fas fa-comment me-1" style="color: #DC2626;"></i>Motif du rejet <span class="text-danger">*</span>
                                                        </label>
                                                        <textarea name="commentaire" rows="3" required
                                                                  placeholder="Expliquer les modifications à apporter..."
                                                                  class="form-control rounded-3"
                                                                  style="border: 2px solid #E2E8F0; padding: 10px 14px;"></textarea>
                                                    </div>
                                                </div>
                                                <div class="modal-footer border-0">
                                                    <button type="button" class="btn rounded-pill fw-semibold px-4"
                                                            style="background: #F1F5F9; color: #64748B; border: none;"
                                                            data-bs-dismiss="modal">
                                                        Annuler
                                                    </button>
                                                    <button type="submit" class="btn rounded-pill fw-semibold text-white px-4"
                                                            style="background: #DC2626; border: none;">
                                                        <i class="fas fa-times me-1"></i> Rejeter
                                                    </button>
                                                </div>
                                            </form>
                                        </div>
                                    </div>
                                </div>

                                <?php if($est_responsable): ?>
                                    <!-- Modal Transférer -->
                                    <div class="modal fade" id="transfertModal<?= (int)$prog['id_progression'] ?>" tabindex="-1">
                                        <div class="modal-dialog modal-dialog-centered">
                                            <div class="modal-content border-0 rounded-4 overflow-hidden">
                                                <div class="modal-header text-white border-0"
                                                     style="background: linear-gradient(135deg, #2563EB 0%, #1E40AF 100%);">
                                                    <h5 class="modal-title fw-bold">
                                                        <i class="fas fa-share-square me-2"></i> Transférer au directeur des études
                                                    </h5>
                                                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                                                </div>
                                                <form method="POST">
                                                    <div class="modal-body p-4">
                                                        <input type="hidden" name="action" value="transférer_directeur">
                                                        <input type="hidden" name="id_progression" value="<?= (int)$prog['id_progression'] ?>">

                                                        <div class="mb-3">
                                                            <div class="small text-secondary"><?= $prog['matiere_libelle'] ? 'Matière' : 'Compétence' ?></div>
                                                            <strong style="color: #0A2540;"><?= htmlspecialchars($libelle_progression) ?></strong>
                                                        </div>
                                                        <div class="mb-3">
                                                            <div class="small text-secondary">Enseignant</div>
                                                            <strong style="color: #0A2540;"><?= htmlspecialchars($prog['enseignant_prenom'] . ' ' . $prog['enseignant_nom']) ?></strong>
                                                        </div>
                                                        <div class="mb-3">
                                                            <div class="small text-secondary">Période</div>
                                                            <strong style="color: #0A2540;"><?= getMoisLibelle($prog['mois']) ?> <?= $prog['annee'] ?></strong>
                                                        </div>

                                                        <div class="alert border-0 rounded-3 d-flex align-items-start"
                                                             style="background: #DBEAFE; color: #1E40AF;">
                                                            <i class="fas fa-info-circle me-2 mt-1"></i>
                                                            <span class="small">
                                                                Cette progression sera transférée au directeur des études pour validation finale.
                                                            </span>
                                                        </div>
                                                    </div>
                                                    <div class="modal-footer border-0">
                                                        <button type="button" class="btn rounded-pill fw-semibold px-4"
                                                                style="background: #F1F5F9; color: #64748B; border: none;"
                                                                data-bs-dismiss="modal">
                                                            Annuler
                                                        </button>
                                                        <button type="submit" class="btn rounded-pill fw-semibold text-white px-4"
                                                                style="background: #2563EB; border: none;">
                                                            <i class="fas fa-share-square me-1"></i> Transférer
                                                        </button>
                                                    </div>
                                                </form>
                                            </div>
                                        </div>
                                    </div>
                                <?php endif; ?>
                            <?php endif; ?>

                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="text-center py-5" style="color: #94A3B8;">
                            <i class="fas fa-chart-line d-block mb-3" style="font-size: 3rem; color: #CBD5E1;"></i>
                            <h5 class="fw-bold" style="color: #0A2540;">Aucune progression enregistrée</h5>
                            <p class="small mb-3">
                                <?php if($est_enseignant): ?>
                                    Commencez à saisir vos progressions pédagogiques.
                                <?php else: ?>
                                    Aucun enseignant n'a encore enregistré de progression.
                                <?php endif; ?>
                            </p>
                            <?php if($est_enseignant && empty($elements)): ?>
                                <p class="text-secondary small mb-0">
                                    <?php if($est_creche_prescolaire): ?>
                                        Vous n'êtes pas encore affecté à des compétences. Contactez votre responsable pédagogique.
                                    <?php else: ?>
                                        Vous n'êtes pas encore affecté à des matières. Contactez votre responsable pédagogique.
                                    <?php endif; ?>
                                </p>
                            <?php endif; ?>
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