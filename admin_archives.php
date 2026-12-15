<?php
// admin_archives.php - Système d'archivage réservé au promoteur
session_start();

if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// ===== DÉTERMINER LE TYPE D'UTILISATEUR =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';
$user_id = (int)$_SESSION['user_id'];

// ACCÈS RÉSERVÉ AU PROMOTEUR UNIQUEMENT
$acces_autorise = false;

if($type_utilisateur == 'utilisateur') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role 
        FROM utilisateurs u 
        JOIN roles r ON u.id_role = r.id_role 
        WHERE u.id_utilisateur = ?
    ");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch();
    
    if($role && $role['nom_role'] === 'PROMOTEUR') {
        $acces_autorise = true;
        $role_nom = 'PROMOTEUR';
    }
}

if(!$acces_autorise) {
    header('Location: acces_refuse.php');
    exit;
}

// ===== RÉCUPÉRATION DES INFOS UTILISATEUR =====
$stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ? LIMIT 1");
$stmt->execute([$user_id]);
$user = $stmt->fetch(PDO::FETCH_ASSOC) ?: [
    'prenom' => 'Promoteur',
    'nom'    => '',
];

// ===== TOKEN CSRF =====
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_token'];

// ===== TRAITEMENT DES FORMULAIRES =====
$message = '';
$erreur = '';

if($_SERVER['REQUEST_METHOD'] === 'POST') {
    if(!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        $erreur = 'Erreur de sécurité : token CSRF invalide.';
    } else {
        $action = $_POST['action'] ?? '';
        
        // === ARCHIVER UNE ÉVALUATION ===
        if($action === 'archiver_evaluation') {
            $id_evaluation = (int)($_POST['id_evaluation'] ?? 0);
            $raison = trim($_POST['raison'] ?? '');
            
            if($id_evaluation <= 0) {
                $erreur = 'Veuillez sélectionner une évaluation.';
            } elseif(empty($raison)) {
                $erreur = 'Veuillez indiquer la raison de l\'archivage.';
            } else {
                try {
                    $stmt = $pdo->prepare("
                        SELECT ev.*, c.libelle as classe, m.libelle as matiere, nv.libelle as niveau,
                               e.nom as enseignant_nom, e.prenom as enseignant_prenom, e.id_enseignant
                        FROM evaluations ev
                        JOIN classes c ON ev.id_classe = c.id_classe
                        JOIN niveaux nv ON c.id_niveau = nv.id_niveau
                        JOIN matieres m ON ev.id_matiere = m.id_matiere
                        JOIN matieres_classes mc ON mc.id_matiere = m.id_matiere AND mc.id_classe = c.id_classe
                        JOIN enseignants e ON mc.id_enseignant = e.id_enseignant
                        WHERE ev.id_evaluation = ?
                    ");
                    $stmt->execute([$id_evaluation]);
                    $evaluation = $stmt->fetch(PDO::FETCH_ASSOC);
                    
                    if(!$evaluation) {
                        $erreur = 'Évaluation introuvable.';
                    } else {
                        $data_json = json_encode([
                            'evaluation' => $evaluation,
                            'date_archive' => date('Y-m-d H:i:s')
                        ]);
                        
                        $stmt = $pdo->prepare("SELECT id_annee FROM evaluations WHERE id_evaluation = ?");
                        $stmt->execute([$id_evaluation]);
                        $id_annee = $stmt->fetchColumn();
                        
                        $id_enseignant = $evaluation['id_enseignant'] ?? 0;
                        $stmt = $pdo->prepare("
                            INSERT INTO archives 
                            (id_evaluation, id_annee_scolaire, id_enseignant, type_archive, 
                             raison, archive_par, type_archiveur, data_json)
                            VALUES (?, ?, ?, 'EVALUATION', ?, ?, 'PROMOTEUR', ?)
                        ");
                        $stmt->execute([
                            $id_evaluation,
                            $id_annee,
                            $id_enseignant,
                            $raison,
                            $user_id,
                            $data_json
                        ]);
                        
                        $stmt = $pdo->prepare("UPDATE evaluations SET statut = 'ARCHIVE' WHERE id_evaluation = ?");
                        $stmt->execute([$id_evaluation]);
                        
                        $message = '✅ Évaluation archivée avec succès !';
                    }
                } catch(PDOException $e) {
                    $erreur = 'Erreur : ' . $e->getMessage();
                }
            }
        }
        
        // === ARCHIVER DES NOTES ===
        if($action === 'archiver_notes') {
            $id_evaluation = (int)($_POST['id_evaluation'] ?? 0);
            $raison = trim($_POST['raison'] ?? '');
            
            if($id_evaluation <= 0) {
                $erreur = 'Veuillez sélectionner une évaluation.';
            } elseif(empty($raison)) {
                $erreur = 'Veuillez indiquer la raison de l\'archivage.';
            } else {
                try {
                    $stmt = $pdo->prepare("
                        SELECT ev.*, c.libelle as classe, m.libelle as matiere, nv.libelle as niveau,
                               e.nom as enseignant_nom, e.prenom as enseignant_prenom, e.id_enseignant
                        FROM evaluations ev
                        JOIN classes c ON ev.id_classe = c.id_classe
                        JOIN niveaux nv ON c.id_niveau = nv.id_niveau
                        JOIN matieres m ON ev.id_matiere = m.id_matiere
                        JOIN matieres_classes mc ON mc.id_matiere = m.id_matiere AND mc.id_classe = c.id_classe
                        JOIN enseignants e ON mc.id_enseignant = e.id_enseignant
                        WHERE ev.id_evaluation = ?
                    ");
                    $stmt->execute([$id_evaluation]);
                    $evaluation = $stmt->fetch(PDO::FETCH_ASSOC);
                    
                    if(!$evaluation) {
                        $erreur = 'Évaluation introuvable.';
                    } else {
                        $stmt = $pdo->prepare("
                            SELECT nt.*, el.nom as eleve_nom, el.prenom as eleve_prenom
                            FROM notes nt
                            JOIN eleves el ON el.id_eleve = nt.id_eleve
                            WHERE nt.id_evaluation = ?
                            ORDER BY el.nom, el.prenom
                        ");
                        $stmt->execute([$id_evaluation]);
                        $notes = $stmt->fetchAll(PDO::FETCH_ASSOC);
                        
                        $data_json = json_encode([
                            'evaluation' => $evaluation,
                            'notes' => $notes,
                            'date_archive' => date('Y-m-d H:i:s')
                        ]);
                        
                        $stmt = $pdo->prepare("SELECT id_annee FROM evaluations WHERE id_evaluation = ?");
                        $stmt->execute([$id_evaluation]);
                        $id_annee = $stmt->fetchColumn();
                        
                        $id_enseignant = $evaluation['id_enseignant'] ?? 0;
                        $stmt = $pdo->prepare("
                            INSERT INTO archives 
                            (id_evaluation, id_annee_scolaire, id_enseignant, type_archive, 
                             raison, archive_par, type_archiveur, data_json)
                            VALUES (?, ?, ?, 'NOTES', ?, ?, 'PROMOTEUR', ?)
                        ");
                        $stmt->execute([
                            $id_evaluation,
                            $id_annee,
                            $id_enseignant,
                            $raison,
                            $user_id,
                            $data_json
                        ]);
                        
                        $message = '✅ Notes archivées avec succès !';
                    }
                } catch(PDOException $e) {
                    $erreur = 'Erreur : ' . $e->getMessage();
                }
            }
        }
        
        // === ARCHIVER UN BULLETIN ===
        if($action === 'archiver_bulletin') {
            $id_bulletin = (int)($_POST['id_bulletin'] ?? 0);
            $raison = trim($_POST['raison'] ?? '');
            
            if($id_bulletin <= 0) {
                $erreur = 'Veuillez sélectionner un bulletin.';
            } elseif(empty($raison)) {
                $erreur = 'Veuillez indiquer la raison de l\'archivage.';
            } else {
                try {
                    $stmt = $pdo->query("SHOW TABLES LIKE 'bulletins'");
                    if($stmt->rowCount() === 0) {
                        $erreur = 'La table bulletins n\'existe pas encore dans la base de données.';
                    } else {
                        $stmt = $pdo->prepare("
                            SELECT b.*, el.nom as eleve_nom, el.prenom as eleve_prenom, 
                                   c.libelle as classe, nv.libelle as niveau, an.libelle as annee_scolaire
                            FROM bulletins b
                            JOIN eleves el ON el.id_eleve = b.id_eleve
                            JOIN classes c ON c.id_classe = b.id_classe
                            JOIN niveaux nv ON nv.id_niveau = c.id_niveau
                            JOIN annees_scolaires an ON an.id_annee = b.id_annee
                            WHERE b.id_bulletin = ?
                        ");
                        $stmt->execute([$id_bulletin]);
                        $bulletin = $stmt->fetch(PDO::FETCH_ASSOC);
                        
                        if(!$bulletin) {
                            $erreur = 'Bulletin introuvable.';
                        } else {
                            $data_json = json_encode([
                                'bulletin' => $bulletin,
                                'date_archive' => date('Y-m-d H:i:s')
                            ]);
                            
                            $stmt = $pdo->prepare("
                                INSERT INTO archives 
                                (id_evaluation, id_annee_scolaire, id_enseignant, type_archive, 
                                 raison, archive_par, type_archiveur, data_json)
                                VALUES (?, ?, NULL, 'BULLETIN', ?, ?, 'PROMOTEUR', ?)
                            ");
                            $stmt->execute([
                                $id_bulletin,
                                $bulletin['id_annee'],
                                $raison,
                                $user_id,
                                $data_json
                            ]);
                            
                            $message = '✅ Bulletin archivé avec succès !';
                        }
                    }
                } catch(PDOException $e) {
                    $erreur = 'Erreur : ' . $e->getMessage();
                }
            }
        }
        
        // === RESTAURER UNE ARCHIVE ===
        if($action === 'restaurer_archive') {
            $id_archive = (int)($_POST['id_archive'] ?? 0);
            
            if($id_archive <= 0) {
                $erreur = 'Archive invalide.';
            } else {
                try {
                    $stmt = $pdo->prepare("SELECT * FROM archives WHERE id_archive = ?");
                    $stmt->execute([$id_archive]);
                    $archive = $stmt->fetch(PDO::FETCH_ASSOC);
                    
                    if(!$archive) {
                        $erreur = 'Archive introuvable.';
                    } else {
                        if($archive['type_archive'] === 'EVALUATION' && !empty($archive['id_evaluation'])) {
                            $stmt = $pdo->prepare("UPDATE evaluations SET statut = 'VALIDE' WHERE id_evaluation = ?");
                            $stmt->execute([$archive['id_evaluation']]);
                            $message = '✅ Évaluation restaurée avec succès !';
                        } elseif($archive['type_archive'] === 'NOTES' && !empty($archive['id_evaluation'])) {
                            $message = '✅ Notes restaurées avec succès !';
                        } elseif($archive['type_archive'] === 'BULLETIN' && !empty($archive['id_evaluation'])) {
                            $message = '✅ Bulletin restauré avec succès !';
                        } else {
                            $erreur = 'Type d\'archive non supporté pour la restauration.';
                        }
                    }
                } catch(PDOException $e) {
                    $erreur = 'Erreur : ' . $e->getMessage();
                }
            }
        }
        
        // === SUPPRIMER UNE ARCHIVE ===
        if($action === 'supprimer_archive') {
            $id_archive = (int)($_POST['id_archive'] ?? 0);
            
            if($id_archive <= 0) {
                $erreur = 'Archive invalide.';
            } else {
                try {
                    $pdo->prepare("DELETE FROM archives WHERE id_archive = ?")->execute([$id_archive]);
                    $message = '🗑️ Archive supprimée avec succès !';
                } catch(PDOException $e) {
                    $erreur = 'Erreur : ' . $e->getMessage();
                }
            }
        }
    }
}

// ===== RÉCUPÉRATION DES DONNÉES =====

// Années scolaires
$annees = $pdo->query("SELECT * FROM annees_scolaires ORDER BY id_annee DESC")->fetchAll(PDO::FETCH_ASSOC);

// Récupérer les évaluations disponibles
$evaluations_disponibles = [];
try {
    $stmt = $pdo->query("
        SELECT ev.*, c.libelle as classe, m.libelle as matiere, nv.libelle as niveau,
               e.nom as enseignant_nom, e.prenom as enseignant_prenom
        FROM evaluations ev
        JOIN classes c ON ev.id_classe = c.id_classe
        JOIN niveaux nv ON c.id_niveau = nv.id_niveau
        JOIN matieres m ON ev.id_matiere = m.id_matiere
        JOIN matieres_classes mc ON mc.id_matiere = m.id_matiere AND mc.id_classe = c.id_classe
        JOIN enseignants e ON mc.id_enseignant = e.id_enseignant
        WHERE ev.statut IN ('VALIDE', 'ENVOYE', 'BROUILLON')
        ORDER BY ev.date_evaluation DESC
        LIMIT 50
    ");
    $evaluations_disponibles = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch(PDOException $e) {
    try {
        $stmt = $pdo->query("
            SELECT ev.*, c.libelle as classe, m.libelle as matiere, nv.libelle as niveau
            FROM evaluations ev
            JOIN classes c ON ev.id_classe = c.id_classe
            JOIN niveaux nv ON c.id_niveau = nv.id_niveau
            JOIN matieres m ON ev.id_matiere = m.id_matiere
            WHERE ev.statut IN ('VALIDE', 'ENVOYE', 'BROUILLON')
            ORDER BY ev.date_evaluation DESC
            LIMIT 50
        ");
        $evaluations_disponibles = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch(PDOException $e2) {
        $evaluations_disponibles = [];
    }
}

// Récupérer les bulletins disponibles
$bulletins_disponibles = [];
try {
    $stmt = $pdo->query("
        SELECT b.*, el.nom as eleve_nom, el.prenom as eleve_prenom, 
               c.libelle as classe, nv.libelle as niveau, an.libelle as annee_scolaire
        FROM bulletins b
        JOIN eleves el ON el.id_eleve = b.id_eleve
        JOIN classes c ON c.id_classe = b.id_classe
        JOIN niveaux nv ON nv.id_niveau = c.id_niveau
        JOIN annees_scolaires an ON an.id_annee = b.id_annee
        ORDER BY b.date_generation DESC
        LIMIT 50
    ");
    $bulletins_disponibles = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch(PDOException $e) {
    $bulletins_disponibles = [];
}

// Récupérer les archives + décoder data_json
$archives = [];
try {
    $stmt = $pdo->query("SELECT * FROM archives ORDER BY date_archive DESC");
    $archives = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($archives as &$archive) {
        $data = json_decode($archive['data_json'] ?? '{}', true);
        if (!is_array($data)) $data = [];
        $archive['_data'] = $data;

        if (in_array($archive['type_archive'], ['EVALUATION', 'NOTES'], true)) {
            $ev = $data['evaluation'] ?? [];
            $archive['titre_element'] = $ev['libelle'] ?? ('Évaluation #' . $archive['id_evaluation']);
            $archive['auteur_element'] = trim(($ev['enseignant_prenom'] ?? '') . ' ' . ($ev['enseignant_nom'] ?? '')) ?: '—';
            $archive['matiere_element'] = $ev['matiere'] ?? '—';
            $archive['classe_element']  = $ev['classe']  ?? '—';
            $archive['niveau_element']  = $ev['niveau']  ?? '—';
        } elseif ($archive['type_archive'] === 'BULLETIN') {
            $b = $data['bulletin'] ?? [];
            $archive['titre_element'] = 'Bulletin';
            $archive['auteur_element'] = trim(($b['eleve_prenom'] ?? '') . ' ' . ($b['eleve_nom'] ?? '')) ?: '—';
            $archive['classe_element'] = $b['classe'] ?? '—';
            $archive['niveau_element'] = $b['niveau'] ?? '—';
        } else {
            $archive['titre_element'] = 'Élément inconnu';
            $archive['auteur_element'] = '—';
        }
    }
    unset($archive);
} catch (PDOException $e) {
    $archives = [];
}

// Statistiques
$stats = [
    'total_archives'       => count($archives),
    'archives_evaluations' => count(array_filter($archives, fn($a) => $a['type_archive'] === 'EVALUATION')),
    'archives_notes'       => count(array_filter($archives, fn($a) => $a['type_archive'] === 'NOTES')),
    'archives_bulletins'   => count(array_filter($archives, fn($a) => $a['type_archive'] === 'BULLETIN')),
];

// ===== LIEN TABLEAU DE BORD + SIDEBAR =====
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
        default:                        return 'admin.php';
    }
}
$lien_dashboard = lienTableauDeBord($role_nom);

$current_page = basename($_SERVER['PHP_SELF']);

$total_actualites = 0;
try { $total_actualites = (int)$pdo->query("SELECT COUNT(*) FROM actualites WHERE publie = 1")->fetchColumn(); } catch (PDOException $e) {}

$non_lus = 0;
try {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE id_destinataire = ? AND lu = 0");
    $stmt->execute([$user_id]);
    $non_lus = (int)$stmt->fetchColumn();
} catch (PDOException $e) {}

$sidebar_stats = [
    'eleves'       => 0,
    'classes'      => 0,
    'personnel'    => 0,
    'enseignants'  => 0,
    'utilisateurs' => 0,
];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Système d'Archivage - Centre Scolaire Henri Asnath</title>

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
            <?php
            $stats_original = $stats ?? null;
            $stats          = $sidebar_stats;
            include 'sidebar_admin_content.php';
            $stats          = $stats_original;
            ?>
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
                    <?= strtoupper(substr($user['prenom'] ?? 'P', 0, 1) . substr($user['nom'] ?? 'U', 0, 1)) ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= htmlspecialchars(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? 'Promoteur')) ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        <i class="fas fa-crown me-1"></i><?= htmlspecialchars($role_nom ?: 'PROMOTEUR') ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <?php
            $stats_original = $stats ?? null;
            $stats          = $sidebar_stats;
            include 'sidebar_admin_content.php';
            $stats          = $stats_original;
            ?>
        </nav>

        <div class="p-3 border-top border-white border-opacity-10">
            <a href="logout.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 text-decoration-none fw-medium"
               style="color: #FCA5A5; font-size: 0.875rem;">
                <i class="fas fa-right-from-bracket" style="width: 20px; text-align: center;"></i>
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
                            <i class="fas fa-archive me-2" style="color: #D4AF37;"></i>
                            Système d'Archivage
                        </h4>
                        <p class="text-secondary small mb-0">
                            Archivez et gérez les évaluations, notes et bulletins
                        </p>
                    </div>
                </div>

                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <span class="badge rounded-pill fw-semibold d-flex align-items-center gap-1"
                          style="background: rgba(212, 175, 55, 0.15); color: #B8941F; padding: 8px 16px; font-size: 0.78rem;">
                        <i class="fas fa-crown"></i> Promoteur
                    </span>
                    <a href="<?= htmlspecialchars($lien_dashboard) ?>"
                       class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: 1px solid rgba(10, 37, 64, 0.15); padding: 8px 18px;">
                        <i class="fas fa-home me-1"></i> Tableau de bord
                    </a>
                </div>
            </div>

            <!-- ===== ALERTES ===== -->
            <?php if(!empty($message)): ?>
                <div class="alert border-0 rounded-3 d-flex align-items-center mb-3"
                     style="background: #DCFCE7; color: #166534; border-left: 4px solid #10B981 !important;">
                    <i class="fas fa-check-circle me-2"></i>
                    <span class="small fw-medium flex-grow-1"><?= $message ?></span>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>
            <?php if(!empty($erreur)): ?>
                <div class="alert border-0 rounded-3 d-flex align-items-center mb-3"
                     style="background: #FEE2E2; color: #991B1B; border-left: 4px solid #DC2626 !important;">
                    <i class="fas fa-exclamation-circle me-2"></i>
                    <span class="small fw-medium flex-grow-1"><?= $erreur ?></span>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <!-- ===== STATISTIQUES ===== -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Total
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 1.1rem;">
                                <i class="fas fa-archive"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;">
                            <?= $stats['total_archives'] ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Archives totales</div>
                    </div>
                </div>

                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Évaluations
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(59, 130, 246, 0.12); color: #2563EB; font-size: 1.1rem;">
                                <i class="fas fa-clipboard-check"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #2563EB; letter-spacing: -0.5px;">
                            <?= $stats['archives_evaluations'] ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Évaluations</div>
                    </div>
                </div>

                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Notes
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.1rem;">
                                <i class="fas fa-edit"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #059669; letter-spacing: -0.5px;">
                            <?= $stats['archives_notes'] ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Notes</div>
                    </div>
                </div>

                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                                Bulletins
                            </span>
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 40px; height: 40px; background: rgba(245, 158, 11, 0.12); color: #D97706; font-size: 1.1rem;">
                                <i class="fas fa-file-alt"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #D97706; letter-spacing: -0.5px;">
                            <?= $stats['archives_bulletins'] ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Bulletins</div>
                    </div>
                </div>
            </div>

            <!-- ===== ONGLETS ===== -->
            <ul class="nav nav-pills mb-4 flex-wrap gap-2" role="tablist">
                <li class="nav-item" role="presentation">
                    <button class="nav-link active fw-semibold rounded-pill px-4 py-2"
                            id="archives-tab" data-bs-toggle="pill" data-bs-target="#archives" type="button"
                            style="background: #0A2540; color: white; border: none;">
                        <i class="fas fa-list me-1" style="color: #D4AF37;"></i> Liste des archives
                    </button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link fw-semibold rounded-pill px-4 py-2"
                            id="archiver-tab" data-bs-toggle="pill" data-bs-target="#archiver" type="button"
                            style="background: white; color: #0A2540; border: 1.5px solid rgba(10, 37, 64, 0.15);">
                        <i class="fas fa-plus-circle me-1" style="color: #D4AF37;"></i> Nouvel archivage
                    </button>
                </li>
            </ul>

            <div class="tab-content">

                <!-- ============================================================ -->
                <!-- ===== ONGLET 1 : LISTE DES ARCHIVES ===== -->
                <!-- ============================================================ -->
                <div class="tab-pane fade show active" id="archives" role="tabpanel">
                    <div class="card border-0 rounded-4 shadow-sm">
                        <div class="card-body p-4">

                            <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                                <h6 class="fw-bold mb-0" style="color: #0A2540;">
                                    <i class="fas fa-list me-2" style="color: #D4AF37;"></i>
                                    Liste des archives
                                </h6>
                                <span class="badge rounded-pill fw-semibold"
                                      style="background: rgba(10, 37, 64, 0.08); color: #0A2540; padding: 6px 14px;">
                                    <?= count($archives) ?>
                                </span>
                            </div>

                            <?php if(empty($archives)): ?>
                                <div class="text-center py-5" style="color: #94A3B8;">
                                    <i class="fas fa-archive d-block mb-3" style="font-size: 3rem; color: #CBD5E1;"></i>
                                    <h5 class="fw-bold" style="color: #0A2540;">Aucune archive enregistrée</h5>
                                    <p class="small mb-0">Utilisez l'onglet "Nouvel archivage" pour commencer.</p>
                                </div>
                            <?php else: ?>
                                <div class="table-responsive">
                                    <table class="table align-middle mb-0">
                                        <thead>
                                            <tr class="border-bottom">
                                                <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Type</th>
                                                <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Élément</th>
                                                <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Auteur</th>
                                                <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Année</th>
                                                <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Raison</th>
                                                <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Date</th>
                                                <th class="text-end text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach($archives as $index => $archive):
                                                $type = $archive['type_archive'];
                                                $couleurs_type = [
                                                    'EVALUATION' => ['bg' => '#DBEAFE', 'color' => '#1E40AF', 'icon' => 'fa-clipboard-check', 'label' => 'Évaluation'],
                                                    'NOTES'      => ['bg' => '#DCFCE7', 'color' => '#166534', 'icon' => 'fa-edit', 'label' => 'Notes'],
                                                    'BULLETIN'   => ['bg' => '#FEF3C7', 'color' => '#92400E', 'icon' => 'fa-file-alt', 'label' => 'Bulletin'],
                                                ];
                                                $ct = $couleurs_type[$type] ?? ['bg' => '#F1F5F9', 'color' => '#475569', 'icon' => 'fa-question', 'label' => $type];

                                                $annee_libelle = '—';
                                                if(!empty($archive['id_annee_scolaire'])) {
                                                    foreach($annees as $a) {
                                                        if($a['id_annee'] == $archive['id_annee_scolaire']) {
                                                            $annee_libelle = $a['libelle'];
                                                            break;
                                                        }
                                                    }
                                                }
                                            ?>
                                                <tr class="border-bottom">
                                                    <td>
                                                        <span class="badge rounded-pill fw-semibold"
                                                              style="background: <?= $ct['bg'] ?>; color: <?= $ct['color'] ?>; font-size: 0.7rem; padding: 5px 12px;">
                                                            <i class="fas <?= $ct['icon'] ?> me-1"></i><?= $ct['label'] ?>
                                                        </span>
                                                    </td>
                                                    <td style="color: #0A2540; font-size: 0.88rem; font-weight: 500;">
                                                        <?= htmlspecialchars($archive['titre_element'] ?? '—') ?>
                                                    </td>
                                                    <td class="small text-secondary">
                                                        <?= htmlspecialchars($archive['auteur_element'] ?? '—') ?>
                                                    </td>
                                                    <td>
                                                        <span class="badge rounded-pill fw-semibold"
                                                              style="background: #DBEAFE; color: #1E40AF; font-size: 0.7rem; padding: 5px 10px;">
                                                            <?= htmlspecialchars($annee_libelle) ?>
                                                        </span>
                                                    </td>
                                                    <td class="small text-secondary" style="max-width: 200px;">
                                                        <?= htmlspecialchars($archive['raison'] ?? 'Non renseignée') ?>
                                                    </td>
                                                    <td class="small text-secondary">
                                                        <?= date('d/m/Y H:i', strtotime($archive['date_archive'])) ?>
                                                    </td>
                                                    <td class="text-end">
                                                        <div class="d-inline-flex gap-1">
                                                            <button type="button"
                                                                    class="btn btn-sm rounded-3 btn-view-details"
                                                                    style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none;"
                                                                    data-archive-index="<?= $index ?>"
                                                                    title="Détails">
                                                                <i class="fas fa-eye"></i>
                                                            </button>
                                                            <button type="button"
                                                                    class="btn btn-sm rounded-3"
                                                                    style="background: #DCFCE7; color: #166534; border: none;"
                                                                    onclick="restaurerArchive(<?= (int)$archive['id_archive'] ?>)"
                                                                    title="Restaurer">
                                                                <i class="fas fa-undo"></i>
                                                            </button>
                                                            <button type="button"
                                                                    class="btn btn-sm rounded-3"
                                                                    style="background: #FEE2E2; color: #DC2626; border: none;"
                                                                    onclick="supprimerArchive(<?= (int)$archive['id_archive'] ?>)"
                                                                    title="Supprimer">
                                                                <i class="fas fa-trash-alt"></i>
                                                            </button>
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

                <!-- ============================================================ -->
                <!-- ===== ONGLET 2 : NOUVEL ARCHIVAGE ===== -->
                <!-- ============================================================ -->
                <div class="tab-pane fade" id="archiver" role="tabpanel">
                    <div class="card border-0 rounded-4 shadow-sm">
                        <div class="card-body p-4">

                            <h6 class="fw-bold mb-3" style="color: #0A2540;">
                                <i class="fas fa-plus-circle me-2" style="color: #D4AF37;"></i>
                                Archiver un élément
                            </h6>

                            <form method="POST" action="admin_archives.php" id="archiveForm">
                                <input type="hidden" name="action" id="actionInput" value="">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">

                                <div class="mb-3">
                                    <label class="form-label fw-semibold small text-uppercase"
                                           style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                        <i class="fas fa-filter me-1" style="color: #D4AF37;"></i>Type d'archivage <span class="text-danger">*</span>
                                    </label>
                                    <select name="type_archivage" id="type_archivage" required
                                            class="form-select rounded-3"
                                            style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                                        <option value="">-- Sélectionner le type --</option>
                                        <option value="evaluation">Évaluation</option>
                                        <option value="notes">Notes d'évaluation</option>
                                        <option value="bulletin">Bulletin</option>
                                    </select>
                                </div>

                                <!-- Formulaire évaluation / notes -->
                                <div id="formulaire_evaluation" class="d-none">
                                    <div class="mb-3">
                                        <label class="form-label fw-semibold small text-uppercase"
                                               style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                            <i class="fas fa-clipboard-check me-1" style="color: #D4AF37;"></i>Évaluation <span class="text-danger">*</span>
                                        </label>
                                        <select name="id_evaluation" id="select_evaluation"
                                                class="form-select rounded-3"
                                                style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                                            <option value="">-- Sélectionner une évaluation --</option>
                                            <?php foreach($evaluations_disponibles as $eval): ?>
                                                <option value="<?= (int)$eval['id_evaluation'] ?>">
                                                    <?= htmlspecialchars(($eval['libelle'] ?? 'Évaluation') . ' — ' . ($eval['matiere'] ?? '') . ' — ' . ($eval['classe'] ?? '')) ?>
                                                    (<?= !empty($eval['date_evaluation']) ? date('d/m/Y', strtotime($eval['date_evaluation'])) : '—' ?>)
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <?php if(empty($evaluations_disponibles)): ?>
                                            <div class="alert border-0 rounded-3 mt-2 small d-flex align-items-center"
                                                 style="background: #FEF3C7; color: #92400E;">
                                                <i class="fas fa-info-circle me-2"></i>
                                                Aucune évaluation disponible pour archivage.
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <!-- Formulaire bulletin -->
                                <div id="formulaire_bulletin" class="d-none">
                                    <div class="mb-3">
                                        <label class="form-label fw-semibold small text-uppercase"
                                               style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                            <i class="fas fa-file-alt me-1" style="color: #D4AF37;"></i>Bulletin <span class="text-danger">*</span>
                                        </label>
                                        <select name="id_bulletin" id="select_bulletin"
                                                class="form-select rounded-3"
                                                style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                                            <option value="">-- Sélectionner un bulletin --</option>
                                            <?php foreach($bulletins_disponibles as $bull): ?>
                                                <option value="<?= (int)$bull['id_bulletin'] ?>">
                                                    <?= htmlspecialchars(($bull['eleve_prenom'] ?? '') . ' ' . ($bull['eleve_nom'] ?? '')) ?>
                                                    — <?= htmlspecialchars($bull['classe'] ?? '') ?>
                                                    (<?= htmlspecialchars($bull['annee_scolaire'] ?? '') ?>)
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <?php if(empty($bulletins_disponibles)): ?>
                                            <div class="alert border-0 rounded-3 mt-2 small d-flex align-items-center"
                                                 style="background: #FEF3C7; color: #92400E;">
                                                <i class="fas fa-info-circle me-2"></i>
                                                Aucun bulletin disponible pour archivage.
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label fw-semibold small text-uppercase"
                                           style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                        <i class="fas fa-comment-alt me-1" style="color: #D4AF37;"></i>Raison de l'archivage <span class="text-danger">*</span>
                                    </label>
                                    <textarea name="raison" rows="3" required
                                              placeholder="Expliquez pourquoi vous archivez cet élément..."
                                              class="form-control rounded-3"
                                              style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;"></textarea>
                                </div>

                                <button type="button" onclick="archiverElement()"
                                        class="btn rounded-pill fw-semibold text-white px-4"
                                        style="background: #0A2540; border: none; padding: 10px 24px;">
                                    <i class="fas fa-archive me-1" style="color: #D4AF37;"></i> Archiver
                                </button>
                            </form>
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

<!-- ============================================================ -->
<!-- ===== MODAL DÉTAILS ===== -->
<!-- ============================================================ -->
<div class="modal fade" id="detailsModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 rounded-4 overflow-hidden">

            <div class="modal-header text-white border-0"
                 style="background: linear-gradient(135deg, #0A2540 0%, #1E3A5F 100%);">
                <h5 class="modal-title fw-bold">
                    <i class="fas fa-info-circle me-2" style="color: #D4AF37;"></i> Détails de l'archive
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>

            <div class="modal-body p-4" id="detailsContent">
                <p class="text-secondary small mb-0">Chargement…</p>
            </div>

            <div class="modal-footer border-0">
                <button type="button" class="btn rounded-pill fw-semibold px-4"
                        style="background: #F1F5F9; color: #64748B; border: none; padding: 10px 24px;"
                        data-bs-dismiss="modal">
                    Fermer
                </button>
            </div>

        </div>
    </div>
</div>

<!-- ============================================================ -->
<!-- ===== FORMULAIRE CACHÉ POUR RESTAURER/SUPPRIMER ===== -->
<!-- ============================================================ -->
<form method="POST" action="admin_archives.php" id="actionForm" style="display:none;">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
    <input type="hidden" name="action" id="actionFormAction">
    <input type="hidden" name="id_archive" id="actionFormId">
</form>

<!-- ===== BOOTSTRAP JS ===== -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
// ===== DONNÉES DES ARCHIVES (JSON côté JS pour la modal détails) =====
var archivesData = <?= json_encode($archives, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

// ===== AFFICHER LE BON FORMULAIRE SELON LE TYPE =====
document.getElementById('type_archivage').addEventListener('change', function() {
    var type = this.value;
    var blocEval     = document.getElementById('formulaire_evaluation');
    var blocBulletin = document.getElementById('formulaire_bulletin');

    if (type === 'evaluation' || type === 'notes') {
        blocEval.classList.remove('d-none');
        blocBulletin.classList.add('d-none');
    } else if (type === 'bulletin') {
        blocEval.classList.add('d-none');
        blocBulletin.classList.remove('d-none');
    } else {
        blocEval.classList.add('d-none');
        blocBulletin.classList.add('d-none');
    }
});

// ===== ARCHIVER =====
function archiverElement() {
    var type = document.getElementById('type_archivage').value;
    var form = document.getElementById('archiveForm');
    var actionInput = document.getElementById('actionInput');
    var raison = form.querySelector('[name="raison"]').value.trim();

    if (!type) {
        alert('Veuillez sélectionner un type d\'archivage.');
        return;
    }
    if (!raison) {
        alert('Veuillez indiquer la raison de l\'archivage.');
        return;
    }

    if (type === 'evaluation' || type === 'notes') {
        var idEval = document.getElementById('select_evaluation').value;
        if (!idEval) {
            alert('Veuillez sélectionner une évaluation.');
            return;
        }
        actionInput.value = 'archiver_' + type;
        form.submit();
    } else if (type === 'bulletin') {
        var idBull = document.getElementById('select_bulletin').value;
        if (!idBull) {
            alert('Veuillez sélectionner un bulletin.');
            return;
        }
        actionInput.value = 'archiver_bulletin';
        form.submit();
    } else {
        alert('Type d\'archivage non valide.');
    }
}

// ===== RESTAURER UNE ARCHIVE =====
function restaurerArchive(id) {
    if (!confirm('Êtes-vous sûr de vouloir restaurer cet élément ?')) return;
    document.getElementById('actionFormAction').value = 'restaurer_archive';
    document.getElementById('actionFormId').value = id;
    document.getElementById('actionForm').submit();
}

// ===== SUPPRIMER UNE ARCHIVE =====
function supprimerArchive(id) {
    if (!confirm('Êtes-vous sûr de vouloir supprimer cette archive définitivement ?')) return;
    document.getElementById('actionFormAction').value = 'supprimer_archive';
    document.getElementById('actionFormId').value = id;
    document.getElementById('actionForm').submit();
}

// ===== DÉTAILS (via data-archive-index) =====
document.querySelectorAll('.btn-view-details').forEach(function(btn) {
    btn.addEventListener('click', function() {
        var index = parseInt(this.dataset.archiveIndex, 10);
        var archive = archivesData[index];
        if (!archive) return;

        var html = '';
        var data = archive._data || {};

        if (archive.type_archive === 'EVALUATION' && data.evaluation) {
            var ev = data.evaluation;
            html = `
                <h6 class="fw-bold mb-3" style="color:#0A2540;">
                    <i class="fas fa-clipboard-check me-2" style="color:#D4AF37;"></i>Évaluation archivée
                </h6>
                <table class="table table-sm align-middle">
                    <tr><td class="text-secondary">Libellé :</td><td><strong>${escapeHtml(ev.libelle || '—')}</strong></td></tr>
                    <tr><td class="text-secondary">Matière :</td><td>${escapeHtml(ev.matiere || '—')}</td></tr>
                    <tr><td class="text-secondary">Classe :</td><td>${escapeHtml(ev.classe || '—')}</td></tr>
                    <tr><td class="text-secondary">Niveau :</td><td>${escapeHtml(ev.niveau || '—')}</td></tr>
                    <tr><td class="text-secondary">Enseignant :</td><td>${escapeHtml((ev.enseignant_prenom || '') + ' ' + (ev.enseignant_nom || ''))}</td></tr>
                    <tr><td class="text-secondary">Date :</td><td>${ev.date_evaluation ? new Date(ev.date_evaluation).toLocaleDateString('fr-FR') : '—'}</td></tr>
                    <tr><td class="text-secondary">Statut :</td><td>${escapeHtml(ev.statut || '—')}</td></tr>
                </table>
            `;
        } else if (archive.type_archive === 'NOTES' && data.evaluation) {
            var ev = data.evaluation;
            var notes = data.notes || [];
            html = `
                <h6 class="fw-bold mb-3" style="color:#0A2540;">
                    <i class="fas fa-edit me-2" style="color:#D4AF37;"></i>Notes archivées
                </h6>
                <table class="table table-sm align-middle">
                    <tr><td class="text-secondary">Matière :</td><td><strong>${escapeHtml(ev.matiere || '—')}</strong></td></tr>
                    <tr><td class="text-secondary">Classe :</td><td>${escapeHtml(ev.classe || '—')}</td></tr>
                    <tr><td class="text-secondary">Enseignant :</td><td>${escapeHtml((ev.enseignant_prenom || '') + ' ' + (ev.enseignant_nom || ''))}</td></tr>
                    <tr><td class="text-secondary">Nombre de notes :</td><td><strong>${notes.length}</strong></td></tr>
                </table>
                <h6 class="fw-bold mt-3 mb-2" style="color:#0A2540;">Liste des notes</h6>
                <div class="table-responsive">
                    <table class="table table-sm align-middle">
                        <thead>
                            <tr class="border-bottom">
                                <th class="text-uppercase fw-bold text-secondary" style="font-size:0.7rem;">Élève</th>
                                <th class="text-uppercase fw-bold text-secondary" style="font-size:0.7rem;">Note</th>
                            </tr>
                        </thead>
                        <tbody>
                            ${notes.map(n => `
                                <tr class="border-bottom">
                                    <td>${escapeHtml((n.eleve_prenom || '') + ' ' + (n.eleve_nom || ''))}</td>
                                    <td><strong>${escapeHtml(String(n.note ?? '—'))}</strong></td>
                                </tr>
                            `).join('')}
                        </tbody>
                    </table>
                </div>
            `;
        } else if (archive.type_archive === 'BULLETIN' && data.bulletin) {
            var b = data.bulletin;
            html = `
                <h6 class="fw-bold mb-3" style="color:#0A2540;">
                    <i class="fas fa-file-alt me-2" style="color:#D4AF37;"></i>Bulletin archivé
                </h6>
                <table class="table table-sm align-middle">
                    <tr><td class="text-secondary">Élève :</td><td><strong>${escapeHtml((b.eleve_prenom || '') + ' ' + (b.eleve_nom || ''))}</strong></td></tr>
                    <tr><td class="text-secondary">Classe :</td><td>${escapeHtml(b.classe || '—')}</td></tr>
                    <tr><td class="text-secondary">Niveau :</td><td>${escapeHtml(b.niveau || '—')}</td></tr>
                    <tr><td class="text-secondary">Année :</td><td>${escapeHtml(b.annee_scolaire || '—')}</td></tr>
                </table>
            `;
        } else {
            html = '<p class="text-secondary small mb-0">Aucun détail disponible pour cette archive.</p>';
        }

        // Ajouter métadonnées communes
        html += `
            <hr>
            <table class="table table-sm align-middle mb-0">
                <tr><td class="text-secondary">Date d'archive :</td><td>${escapeHtml(archive.date_archive || '—')}</td></tr>
                <tr><td class="text-secondary">Raison :</td><td>${escapeHtml(archive.raison || '—')}</td></tr>
            </table>
        `;

        document.getElementById('detailsContent').innerHTML = html;
        new bootstrap.Modal(document.getElementById('detailsModal')).show();
    });
});

// ===== ESCAPER HTML =====
function escapeHtml(str) {
    return String(str || '').replace(/[&<>'"]/g, function(c) {
        return {'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#039;','"':'&quot;'}[c];
    });
}

// ===== COMPORTEMENT DES ONGLETS (couleur active) =====
document.querySelectorAll('.nav-pills .nav-link').forEach(function(btn) {
    btn.addEventListener('shown.bs.tab', function(e) {
        document.querySelectorAll('.nav-pills .nav-link').forEach(function(b) {
            b.style.background = 'white';
            b.style.color = '#0A2540';
            b.style.border = '1.5px solid rgba(10, 37, 64, 0.15)';
        });
        e.target.style.background = '#0A2540';
        e.target.style.color = 'white';
        e.target.style.border = 'none';
    });
});
</script>

</body>
</html>