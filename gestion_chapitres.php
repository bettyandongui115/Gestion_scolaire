<?php
// gestion_chapitres.php - Gestion des chapitres par les enseignants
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

if(!$est_enseignant && !$est_responsable) {
    header('Location: acces_refuse.php');
    exit;
}

// ===== TOKEN CSRF =====
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_token'];

// ===== RÉCUPÉRATION DES INFORMATIONS DE L'ENSEIGNANT =====
$enseignant = null;
$matieres_enseignant = [];

if($est_enseignant) {
    $stmt = $pdo->prepare("SELECT e.*, n.libelle as niveau_libelle 
                            FROM enseignants e 
                            LEFT JOIN niveaux n ON e.id_niveau = n.id_niveau 
                            WHERE e.id_enseignant = ? AND e.actif = 1");
    $stmt->execute([$user_id]);
    $enseignant = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if($enseignant) {
        $stmt = $pdo->prepare("
            SELECT DISTINCT m.id_matiere, m.libelle as matiere_libelle
            FROM matieres m
            JOIN matieres_classes mc ON mc.id_matiere = m.id_matiere
            WHERE mc.id_enseignant = ?
            ORDER BY m.libelle
        ");
        $stmt->execute([$user_id]);
        $matieres_enseignant = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

// ===== DÉTERMINER LE CYCLE =====
$cycle_libelle = 'Primaire';
$cycle_icone = 'fa-book-reader';
if($est_enseignant && !empty($enseignant['niveau_libelle'])) {
    $libelle = strtolower($enseignant['niveau_libelle']);
    if(strpos($libelle, 'crèche') !== false || strpos($libelle, 'creche') !== false) {
        $cycle_libelle = 'Crèche';
        $cycle_icone = 'fa-baby';
    } elseif(strpos($libelle, 'préscolaire') !== false || strpos($libelle, 'prescolaire') !== false || strpos($libelle, 'maternelle') !== false) {
        $cycle_libelle = 'Préscolaire';
        $cycle_icone = 'fa-child';
    } elseif(strpos($libelle, 'collège') !== false || strpos($libelle, 'college') !== false) {
        $cycle_libelle = 'Collège';
        $cycle_icone = 'fa-university';
    } elseif(strpos($libelle, 'lycée') !== false) {
        $cycle_libelle = 'Lycée';
        $cycle_icone = 'fa-school';
    }
}

// ===== RÉCUPÉRATION DES RESPONSABLES PÉDAGOGIQUES =====
$responsables_pedagogiques = [];
$stmt = $pdo->query("
    SELECT p.id_personnel, p.nom, p.prenom, p.telephone, p.email, r.nom_role
    FROM personnel_administratif p
    JOIN roles r ON r.id_role = p.id_role
    WHERE r.nom_role = 'RESPONSABLE_PEDAGOGIQUE' AND p.actif = 1
    ORDER BY p.nom, p.prenom
");
$responsables_pedagogiques = $stmt->fetchAll(PDO::FETCH_ASSOC);

// ===== TRAITEMENT DES FORMULAIRES =====
$message = '';
$erreur = '';

if($_SERVER['REQUEST_METHOD'] === 'POST') {
    if(!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        $erreur = 'Erreur de sécurité : token CSRF invalide.';
    } else {
        $action = $_POST['action'] ?? '';
        
        if($action === 'sauvegarder_chapitre' && $est_enseignant) {
            $id_chapitre = (int)($_POST['id_chapitre'] ?? 0);
            $id_matiere = (int)($_POST['id_matiere'] ?? 0);
            $libelle = trim($_POST['libelle'] ?? '');
            $description = trim($_POST['description'] ?? '');
            $ordre = (int)($_POST['ordre'] ?? 0);
            
            if(empty($id_matiere)) {
                $erreur = 'Veuillez sélectionner une matière.';
            } elseif(empty($libelle)) {
                $erreur = 'Veuillez saisir le libellé du chapitre.';
            } else {
                try {
                    if($id_chapitre > 0) {
                        $stmt = $pdo->prepare("
                            UPDATE chapitres 
                            SET id_matiere = ?, libelle = ?, description = ?, ordre = ?
                            WHERE id_chapitre = ?
                        ");
                        $stmt->execute([$id_matiere, $libelle, $description, $ordre, $id_chapitre]);
                        $message = 'Chapitre modifié avec succès !';
                    } else {
                        $stmt = $pdo->prepare("
                            INSERT INTO chapitres (id_matiere, libelle, description, ordre)
                            VALUES (?, ?, ?, ?)
                        ");
                        $stmt->execute([$id_matiere, $libelle, $description, $ordre]);
                        $message = 'Chapitre ajouté avec succès !';
                    }
                    
                    header('Location: gestion_chapitres.php?success=' . urlencode($message));
                    exit;
                } catch(PDOException $e) {
                    $erreur = 'Erreur : ' . $e->getMessage();
                }
            }
        }
        
        if($action === 'envoyer_responsable' && $est_enseignant) {
            $id_chapitre = (int)($_POST['id_chapitre'] ?? 0);
            $id_responsable = (int)($_POST['id_responsable'] ?? 0);
            $message_personnalise = trim($_POST['message_personnalise'] ?? '');
            
            if($id_chapitre <= 0) {
                $erreur = 'Veuillez sélectionner un chapitre.';
            } elseif($id_responsable <= 0) {
                $erreur = 'Veuillez sélectionner un responsable pédagogique.';
            } else {
                try {
                    $stmt = $pdo->prepare("
                        SELECT c.*, m.libelle as matiere_libelle, e.nom as enseignant_nom, e.prenom as enseignant_prenom
                        FROM chapitres c
                        JOIN matieres m ON m.id_matiere = c.id_matiere
                        JOIN matieres_classes mc ON mc.id_matiere = m.id_matiere
                        JOIN enseignants e ON e.id_enseignant = mc.id_enseignant
                        WHERE c.id_chapitre = ? AND mc.id_enseignant = ?
                    ");
                    $stmt->execute([$id_chapitre, $user_id]);
                    $chapitre = $stmt->fetch(PDO::FETCH_ASSOC);
                    
                    if(!$chapitre) {
                        $erreur = 'Chapitre introuvable ou vous n\'avez pas les droits.';
                    } else {
                        $contenu_message = "Chapitre : " . $chapitre['libelle'] . "\n";
                        $contenu_message .= "Matière : " . $chapitre['matiere_libelle'] . "\n";
                        $contenu_message .= "Description : " . ($chapitre['description'] ?? 'Non renseignée') . "\n";
                        if(!empty($message_personnalise)) {
                            $contenu_message .= "\nMessage de l'enseignant : " . $message_personnalise;
                        }
                        
                        $sujet = "Nouveau chapitre proposé - " . $chapitre['matiere_libelle'];
                        
                        $stmt = $pdo->prepare("
                            INSERT INTO messages 
                            (id_parent, type_expediteur, id_destinataire, type_destinataire, sujet, contenu, date_envoi, lu)
                            VALUES (?, 'enseignant', ?, 'personnel', ?, ?, NOW(), 0)
                        ");
                        $stmt->execute([
                            $user_id,
                            $id_responsable,
                            $sujet,
                            $contenu_message
                        ]);
                        
                        $stmt = $pdo->prepare("
                            UPDATE chapitres 
                            SET envoye_responsable = 1, date_envoi_responsable = NOW()
                            WHERE id_chapitre = ?
                        ");
                        $stmt->execute([$id_chapitre]);
                        
                        $message = 'Chapitre envoyé au responsable pédagogique avec succès !';
                    }
                } catch(PDOException $e) {
                    $erreur = 'Erreur : ' . $e->getMessage();
                }
            }
        }
        
        if($action === 'supprimer_chapitre' && $est_enseignant) {
            $id_chapitre = (int)($_POST['id_chapitre'] ?? 0);
            
            if($id_chapitre <= 0) {
                $erreur = 'Chapitre invalide.';
            } else {
                try {
                    $stmt = $pdo->prepare("
                        SELECT c.id_chapitre
                        FROM chapitres c
                        JOIN matieres m ON m.id_matiere = c.id_matiere
                        JOIN matieres_classes mc ON mc.id_matiere = m.id_matiere
                        WHERE c.id_chapitre = ? AND mc.id_enseignant = ?
                    ");
                    $stmt->execute([$id_chapitre, $user_id]);
                    
                    if($stmt->fetch()) {
                        $pdo->prepare("DELETE FROM chapitres WHERE id_chapitre = ?")->execute([$id_chapitre]);
                        $message = 'Chapitre supprimé avec succès !';
                    } else {
                        $erreur = 'Vous n\'avez pas le droit de supprimer ce chapitre.';
                    }
                } catch(PDOException $e) {
                    $erreur = 'Erreur : ' . $e->getMessage();
                }
            }
        }
    }
}

if(isset($_GET['success']) && $_GET['success'] !== '') {
    $message = (string)$_GET['success'];
}

// ===== RÉCUPÉRATION DES CHAPITRES =====
$chapitres = [];
if($est_enseignant && !empty($matieres_enseignant)) {
    $ids_matieres = array_column($matieres_enseignant, 'id_matiere');
    if(!empty($ids_matieres)) {
        $placeholders = implode(',', array_fill(0, count($ids_matieres), '?'));
        $stmt = $pdo->prepare("
            SELECT c.*, m.libelle as matiere_libelle, 
                   CASE WHEN c.envoye_responsable = 1 THEN 1 ELSE 0 END as est_envoye
            FROM chapitres c
            JOIN matieres m ON m.id_matiere = c.id_matiere
            WHERE c.id_matiere IN ($placeholders)
            ORDER BY m.libelle, c.ordre, c.libelle
        ");
        $stmt->execute($ids_matieres);
        $chapitres = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

if($est_responsable) {
    $stmt = $pdo->query("
        SELECT c.*, m.libelle as matiere_libelle, e.nom as enseignant_nom, e.prenom as enseignant_prenom,
               CASE WHEN c.envoye_responsable = 1 THEN 1 ELSE 0 END as est_envoye
        FROM chapitres c
        JOIN matieres m ON m.id_matiere = c.id_matiere
        LEFT JOIN matieres_classes mc ON mc.id_matiere = m.id_matiere
        LEFT JOIN enseignants e ON e.id_enseignant = mc.id_enseignant
        ORDER BY m.libelle, c.ordre, c.libelle
    ");
    $chapitres = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

$chapitre_edit = null;
if(isset($_GET['action']) && $_GET['action'] === 'edit' && isset($_GET['id'])) {
    $stmt = $pdo->prepare("SELECT * FROM chapitres WHERE id_chapitre = ?");
    $stmt->execute([(int)$_GET['id']]);
    $chapitre_edit = $stmt->fetch(PDO::FETCH_ASSOC);
}

// Messages non lus
$stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE id_destinataire = ? AND lu = 0");
$stmt->execute([$user_id]);
$non_lus = $stmt->fetch()['total'] ?? 0;
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestion des Chapitres - Centre Scolaire Henri Asnath</title>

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
                <a href="admin_enseignant_dashboard.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
                </a>
                <a href="gestion_chapitres.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                    <i class="fas fa-book-open" style="width: 20px; text-align: center;"></i> Chapitres
                </a>
                <a href="progression_programmes.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-chart-line" style="width: 20px; text-align: center;"></i> Progression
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
                    <?= strtoupper(substr($_SESSION['prenom'] ?? 'A', 0, 1) . substr($_SESSION['nom'] ?? 'U', 0, 1)) ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= htmlspecialchars(($_SESSION['prenom'] ?? '') . ' ' . ($_SESSION['nom'] ?? 'Utilisateur')) ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        <?= $est_responsable ? 'Responsable' : 'Enseignant ' . htmlspecialchars($cycle_libelle) ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <p class="text-uppercase fw-bold mb-2 px-2 mt-2"
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                Menu principal
            </p>

            <?php if($est_enseignant): ?>
            <a href="admin_enseignant_dashboard.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
            </a>
            <?php else: ?>
            <a href="admin_responsable_dashboard.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
            </a>
            <?php endif; ?>

            <a href="gestion_chapitres.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                <i class="fas fa-book-open" style="width: 20px; text-align: center;"></i> Chapitres
            </a>

            <a href="progression_programmes.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-chart-line" style="width: 20px; text-align: center;"></i> Progression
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
                            <i class="fas fa-book-open me-2" style="color: #D4AF37;"></i>
                            Gestion des Chapitres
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
                                <?= count($chapitres) ?> chapitre(s)
                            </span>
                        </p>
                    </div>
                </div>

                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <?php if($est_enseignant): ?>
                    <button class="btn btn-sm rounded-pill fw-semibold"
                            data-bs-toggle="modal" data-bs-target="#chapitreModal"
                            style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 8px 18px;">
                        <i class="fas fa-plus me-1"></i> Nouveau chapitre
                    </button>
                    <?php endif; ?>
                    <a href="logout.php"
                       class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(220, 38, 38, 0.08); color: #DC2626; border: 1px solid rgba(220, 38, 38, 0.15); padding: 8px 18px;">
                        <i class="fas fa-sign-out-alt me-1"></i> Déconnexion
                    </a>
                </div>
            </div>

            <!-- ===== ALERTES ===== -->
            <?php if($message): ?>
            <div class="alert border-0 rounded-4 d-flex align-items-center mb-3"
                 style="background: #DCFCE7; color: #166534; border-left: 4px solid #10B981 !important;">
                <i class="fas fa-check-circle me-2"></i>
                <span class="small fw-medium flex-grow-1"><?= htmlspecialchars($message) ?></span>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
            <?php endif; ?>
            <?php if($erreur): ?>
            <div class="alert border-0 rounded-4 d-flex align-items-center mb-3"
                 style="background: #FEE2E2; color: #991B1B; border-left: 4px solid #DC2626 !important;">
                <i class="fas fa-exclamation-circle me-2"></i>
                <span class="small fw-medium flex-grow-1"><?= htmlspecialchars($erreur) ?></span>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
            <?php endif; ?>

            <?php if($est_enseignant && empty($matieres_enseignant)): ?>
            <div class="alert border-0 rounded-4 d-flex align-items-center mb-3"
                 style="background: #FEF3C7; color: #92400E; border-left: 4px solid #F59E0B !important;">
                <i class="fas fa-exclamation-triangle me-2"></i>
                <div class="small fw-medium flex-grow-1">
                    <strong class="d-block mb-1">Aucune matière assignée</strong>
                    Vous n'avez pas de matière assignée à votre compte. Veuillez contacter l'administration.
                </div>
            </div>
            <?php endif; ?>

            <!-- ===== LISTE DES CHAPITRES ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-list me-2" style="color: #D4AF37;"></i>
                            Liste des chapitres
                        </h6>
                        <span class="badge rounded-pill fw-semibold"
                              style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.75rem; padding: 6px 14px;">
                            <?= count($chapitres) ?> chapitre(s)
                        </span>
                    </div>

                    <?php if(empty($chapitres)): ?>
                    <div class="text-center py-5">
                        <i class="fas fa-folder-open" style="font-size: 3rem; color: #CBD5E1;"></i>
                        <h6 class="mt-3 fw-bold" style="color: #0A2540;">Aucun chapitre enregistré</h6>
                        <p class="text-secondary small mb-0">Commencez par ajouter un nouveau chapitre.</p>
                    </div>
                    <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Matière</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Chapitre</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Description</th>
                                    <th class="text-uppercase small fw-bold text-secondary text-center" style="font-size: 0.7rem;">Ordre</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Statut</th>
                                    <?php if($est_enseignant): ?>
                                    <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Actions</th>
                                    <?php endif; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach($chapitres as $chap): ?>
                                <tr>
                                    <td>
                                        <span class="fw-semibold" style="color: #0A2540;">
                                            <?= htmlspecialchars($chap['matiere_libelle']) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <strong style="color: #0A2540;"><?= htmlspecialchars($chap['libelle']) ?></strong>
                                        <?php if($est_responsable && !empty($chap['enseignant_prenom'])): ?>
                                        <br><small class="text-secondary">
                                            <i class="fas fa-user me-1"></i>
                                            <?= htmlspecialchars($chap['enseignant_prenom'] . ' ' . $chap['enseignant_nom']) ?>
                                        </small>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="text-secondary small">
                                            <?= htmlspecialchars(mb_strimwidth($chap['description'] ?? 'Non renseignée', 0, 80, '...')) ?>
                                        </span>
                                    </td>
                                    <td class="text-center">
                                        <span class="badge rounded-pill fw-semibold"
                                              style="background: #F1F5F9; color: #475569; font-size: 0.7rem; padding: 5px 12px;">
                                            <?= (int)$chap['ordre'] ?>
                                        </span>
                                    </td>
                                    <td>
                                        <?php if($chap['est_envoye']): ?>
                                            <span class="badge rounded-pill fw-semibold"
                                                  style="background: #DCFCE7; color: #166534; font-size: 0.65rem; padding: 5px 10px;">
                                                <i class="fas fa-check-circle me-1"></i> Envoyé
                                            </span>
                                            <?php if(isset($chap['date_envoi_responsable'])): ?>
                                                <div class="small text-secondary mt-1">
                                                    <?= date('d/m/Y', strtotime($chap['date_envoi_responsable'])) ?>
                                                </div>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="badge rounded-pill fw-semibold"
                                                  style="background: #FEE2E2; color: #991B1B; font-size: 0.65rem; padding: 5px 10px;">
                                                <i class="fas fa-clock me-1"></i> Non envoyé
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <?php if($est_enseignant): ?>
                                    <td class="text-end">
                                        <div class="d-inline-flex gap-1">
                                            <button class="btn btn-sm rounded-3 fw-semibold"
                                                    style="background: #DBEAFE; color: #1E40AF; border: none;"
                                                    title="Envoyer au responsable"
                                                    onclick="envoyerResponsable(<?= $chap['id_chapitre'] ?>)">
                                                <i class="fas fa-paper-plane"></i>
                                            </button>
                                            <button class="btn btn-sm rounded-3 fw-semibold"
                                                    style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none;"
                                                    title="Modifier"
                                                    onclick="modifierChapitre(<?= $chap['id_chapitre'] ?>)">
                                                <i class="fas fa-pen"></i>
                                            </button>
                                            <button class="btn btn-sm rounded-3 fw-semibold"
                                                    style="background: #FEE2E2; color: #991B1B; border: none;"
                                                    title="Supprimer"
                                                    onclick="supprimerChapitre(<?= $chap['id_chapitre'] ?>)">
                                                <i class="fas fa-trash"></i>
                                            </button>
                                        </div>
                                    </td>
                                    <?php endif; ?>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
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

<!-- ============================================================ -->
<!-- ===== MODAL AJOUT / MODIFICATION ===== -->
<!-- ============================================================ -->
<div class="modal fade" id="chapitreModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 rounded-4 shadow">
            <div class="modal-header border-bottom" style="border-color: #E2E8F0 !important;">
                <h5 class="modal-title fw-bold" style="color: #0A2540; font-family: 'Playfair Display', serif;">
                    <i class="fas <?= $chapitre_edit ? 'fa-edit' : 'fa-plus-circle' ?> me-2" style="color: #D4AF37;"></i>
                    <?= $chapitre_edit ? 'Modifier le chapitre' : 'Nouveau chapitre' ?>
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST" action="gestion_chapitres.php">
                <input type="hidden" name="action" value="sauvegarder_chapitre">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                <input type="hidden" name="id_chapitre" value="<?= $chapitre_edit['id_chapitre'] ?? 0 ?>">
                
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                            Matière <span class="text-danger">*</span>
                        </label>
                        <select name="id_matiere" class="form-select rounded-3 border-0 shadow-sm"
                                style="padding: 10px 14px; background: #F8FAFC;" required>
                            <option value="">-- Sélectionner une matière --</option>
                            <?php foreach($matieres_enseignant as $mat): ?>
                                <option value="<?= $mat['id_matiere'] ?>" 
                                        <?= ($chapitre_edit['id_matiere'] ?? 0) == $mat['id_matiere'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($mat['matiere_libelle']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                            Libellé du chapitre <span class="text-danger">*</span>
                        </label>
                        <input type="text" name="libelle" class="form-control rounded-3 border-0 shadow-sm"
                               style="padding: 10px 14px; background: #F8FAFC;"
                               value="<?= htmlspecialchars($chapitre_edit['libelle'] ?? '') ?>" 
                               placeholder="Ex: Chapitre 1 - Introduction" required>
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                            Description
                        </label>
                        <textarea name="description" class="form-control rounded-3 border-0 shadow-sm"
                                  style="padding: 10px 14px; background: #F8FAFC;" rows="3"
                                  placeholder="Description synthétique du chapitre..."><?= htmlspecialchars($chapitre_edit['description'] ?? '') ?></textarea>
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                            Ordre d'affichage
                        </label>
                        <input type="number" name="ordre" class="form-control rounded-3 border-0 shadow-sm"
                               style="padding: 10px 14px; background: #F8FAFC;"
                               value="<?= $chapitre_edit['ordre'] ?? 1 ?>" min="1">
                    </div>
                </div>
                
                <div class="modal-footer border-top" style="border-color: #E2E8F0 !important;">
                    <button type="button" class="btn rounded-pill fw-semibold"
                            data-bs-dismiss="modal"
                            style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none; padding: 10px 20px;">
                        Annuler
                    </button>
                    <button type="submit" class="btn rounded-pill fw-semibold"
                            style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 10px 24px;">
                        <i class="fas fa-save me-1"></i> Enregistrer
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ============================================================ -->
<!-- ===== MODAL ENVOI RESPONSABLE ===== -->
<!-- ============================================================ -->
<div class="modal fade" id="envoiModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 rounded-4 shadow">
            <div class="modal-header border-bottom" style="border-color: #E2E8F0 !important;">
                <h5 class="modal-title fw-bold" style="color: #0A2540; font-family: 'Playfair Display', serif;">
                    <i class="fas fa-paper-plane me-2" style="color: #D4AF37;"></i>
                    Envoyer au responsable
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST" action="gestion_chapitres.php">
                <input type="hidden" name="action" value="envoyer_responsable">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                <input type="hidden" name="id_chapitre" id="chapitre_id_envoi">
                
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                            Responsable pédagogique <span class="text-danger">*</span>
                        </label>
                        <select name="id_responsable" class="form-select rounded-3 border-0 shadow-sm"
                                style="padding: 10px 14px; background: #F8FAFC;" required>
                            <option value="">-- Sélectionner un responsable --</option>
                            <?php foreach($responsables_pedagogiques as $resp): ?>
                                <option value="<?= $resp['id_personnel'] ?>">
                                    <?= htmlspecialchars($resp['prenom'] . ' ' . $resp['nom']) ?>
                                    <?php if(!empty($resp['telephone'])): ?>
                                        (<?= htmlspecialchars($resp['telephone']) ?>)
                                    <?php endif; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                            Message (optionnel)
                        </label>
                        <textarea name="message_personnalise" class="form-control rounded-3 border-0 shadow-sm"
                                  style="padding: 10px 14px; background: #F8FAFC;" rows="3"
                                  placeholder="Note ou commentaire pour le responsable..."></textarea>
                    </div>
                </div>
                
                <div class="modal-footer border-top" style="border-color: #E2E8F0 !important;">
                    <button type="button" class="btn rounded-pill fw-semibold"
                            data-bs-dismiss="modal"
                            style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none; padding: 10px 20px;">
                        Annuler
                    </button>
                    <button type="submit" class="btn rounded-pill fw-semibold"
                            style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 10px 24px;">
                        <i class="fas fa-paper-plane me-1"></i> Transmettre
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ===== BOOTSTRAP JS ===== -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
    function modifierChapitre(id) {
        window.location.href = 'gestion_chapitres.php?action=edit&id=' + id;
    }
    
    function envoyerResponsable(id) {
        document.getElementById('chapitre_id_envoi').value = id;
        new bootstrap.Modal(document.getElementById('envoiModal')).show();
    }
    
    function supprimerChapitre(id) {
        if(confirm('Voulez-vous vraiment supprimer ce chapitre ?')) {
            const form = document.createElement('form');
            form.method = 'POST';
            form.action = 'gestion_chapitres.php';
            
            const csrfToken = document.createElement('input');
            csrfToken.type = 'hidden';
            csrfToken.name = 'csrf_token';
            csrfToken.value = '<?= htmlspecialchars($csrf_token) ?>';
            form.appendChild(csrfToken);
            
            const action = document.createElement('input');
            action.type = 'hidden';
            action.name = 'action';
            action.value = 'supprimer_chapitre';
            form.appendChild(action);
            
            const idChapitre = document.createElement('input');
            idChapitre.type = 'hidden';
            idChapitre.name = 'id_chapitre';
            idChapitre.value = id;
            form.appendChild(idChapitre);
            
            document.body.appendChild(form);
            form.submit();
        }
    }
    
    <?php if($chapitre_edit): ?>
    document.addEventListener('DOMContentLoaded', function() {
        new bootstrap.Modal(document.getElementById('chapitreModal')).show();
    });
    <?php endif; ?>
</script>

</body>
</html>