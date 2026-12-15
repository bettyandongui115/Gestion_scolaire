<?php
// admin_enseignants.php - Gestion des enseignants (Promoteur) - Multi-niveaux + Spécialité Collège/Lycée
session_start();

// Vérifier si l'utilisateur est connecté
if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// Vérifier que l'utilisateur a le rôle PROMOTEUR, DG ou DGA
$stmt = $pdo->prepare("
    SELECT r.nom_role 
    FROM utilisateurs u 
    JOIN roles r ON u.id_role = r.id_role 
    WHERE u.id_utilisateur = ?
");
$stmt->execute([$_SESSION['user_id']]);
$role = $stmt->fetch();

if(!$role || !in_array($role['nom_role'], ['DG', 'DGA', 'PROMOTEUR'])) {
    header('Location: acces_refuse.php');
    exit;
}

// Récupérer les infos de l'utilisateur
$stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ?");
$stmt->execute([$_SESSION['user_id']]);
$user = $stmt->fetch();

// ===== VÉRIFIER QUE LA COLONNE statut_emploi EXISTE =====
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM enseignants LIKE 'statut_emploi'");
    $colonne_existe = $stmt->fetch();
    
    if(!$colonne_existe) {
        $pdo->exec("ALTER TABLE enseignants ADD COLUMN statut_emploi ENUM('PERMANENT', 'PRESTATAIRE') NOT NULL DEFAULT 'PERMANENT' AFTER situation");
    }
} catch(PDOException $e) {}

// ===== VÉRIFIER QUE LA COLONNE situation EXISTE =====
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM enseignants LIKE 'situation'");
    $colonne_existe = $stmt->fetch();
    
    if(!$colonne_existe) {
        $pdo->exec("ALTER TABLE enseignants ADD COLUMN situation ENUM('stagiaire', 'titulaire') NOT NULL DEFAULT 'titulaire' AFTER actif");
    }
} catch(PDOException $e) {}

// ===== VÉRIFIER QUE LA COLONNE id_role EXISTE =====
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM enseignants LIKE 'id_role'");
    $colonne_existe = $stmt->fetch();
    
    if(!$colonne_existe) {
        $pdo->exec("ALTER TABLE enseignants ADD COLUMN id_role INT NULL AFTER id_utilisateur");
        $pdo->exec("ALTER TABLE enseignants ADD CONSTRAINT fk_enseignant_role FOREIGN KEY (id_role) REFERENCES roles(id_role) ON DELETE SET NULL");
        $pdo->exec("
            UPDATE enseignants 
            SET id_role = (SELECT id_role FROM roles WHERE nom_role = 'ENSEIGNANT') 
            WHERE id_role IS NULL
        ");
    }
} catch(PDOException $e) {}

// ===== VÉRIFIER QUE LA COLONNE id_niveau EXISTE =====
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM enseignants LIKE 'id_niveau'");
    $colonne_existe = $stmt->fetch();
    
    if(!$colonne_existe) {
        $pdo->exec("ALTER TABLE enseignants ADD COLUMN id_niveau INT NULL AFTER id_role");
        $pdo->exec("ALTER TABLE enseignants ADD CONSTRAINT fk_enseignant_niveau FOREIGN KEY (id_niveau) REFERENCES niveaux(id_niveau) ON DELETE SET NULL");
    }
} catch(PDOException $e) {}

// ===== CRÉER LA TABLE enseignant_niveaux (MULTI-NIVEAUX) =====
try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS enseignant_niveaux (
            id_enseignant INT NOT NULL,
            id_niveau INT NOT NULL,
            PRIMARY KEY (id_enseignant, id_niveau),
            FOREIGN KEY (id_enseignant) REFERENCES enseignants(id_enseignant) ON DELETE CASCADE,
            FOREIGN KEY (id_niveau) REFERENCES niveaux(id_niveau) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    
    // Migration des données existantes
    $pdo->exec("
        INSERT IGNORE INTO enseignant_niveaux (id_enseignant, id_niveau)
        SELECT id_enseignant, id_niveau FROM enseignants WHERE id_niveau IS NOT NULL
    ");
} catch(PDOException $e) {}

// ===== FONCTIONS DE GÉNÉRATION =====
function genererMatriculeEnseignant($pdo) {
    $stmt = $pdo->query("
        SELECT matricule FROM enseignants 
        WHERE matricule LIKE 'ENS%' 
        ORDER BY id_enseignant DESC LIMIT 1
    ");
    $last = $stmt->fetch();
    
    if($last) {
        $num = (int) substr($last['matricule'], -4) + 1;
        return 'ENS' . str_pad($num, 4, '0', STR_PAD_LEFT);
    } else {
        return 'ENS0001';
    }
}

// Normalise une chaîne : supprime les accents et passe en majuscules
function normaliserLibelle($libelle) {
    if(empty($libelle)) return '';
    $accents    = ['à','â','ä','á','é','è','ê','ë','î','ï','ì','ô','ö','ò','ù','û','ü','ú','ç','ñ',
                   'À','Â','Ä','Á','É','È','Ê','Ë','Î','Ï','Ì','Ô','Ö','Ò','Ù','Û','Ü','Ú','Ç','Ñ'];
    $sans_accent = ['a','a','a','a','e','e','e','e','i','i','i','o','o','o','u','u','u','u','c','n',
                    'A','A','A','A','E','E','E','E','I','I','I','O','O','O','U','U','U','U','C','N'];
    $libelle = str_replace($accents, $sans_accent, $libelle);
    return strtoupper(trim($libelle));
}

// Vérifie si un niveau correspond au collège
function estNiveauCollege($libelle) {
    return normaliserLibelle($libelle) === 'COLLEGE';
}

// Vérifie si un niveau correspond à un lycée (général ou technique)
function estNiveauLycee($libelle) {
    $norm = normaliserLibelle($libelle);
    return $norm === 'LYCEE GENERAL' 
        || $norm === 'LYCEE TECHNIQUE' 
        || $norm === 'LYCEE';
}

// Vérifie si un niveau requiert une spécialité (Collège OU Lycée)
function niveauRequiertSpecialite($libelle) {
    return estNiveauCollege($libelle) || estNiveauLycee($libelle);
}

// ===== TRAITEMENT DES FORMULAIRES =====
$message = '';
$erreur = '';

// === AJOUTER UN ENSEIGNANT ===
if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'ajouter_enseignant') {
    $nom = trim($_POST['nom'] ?? '');
    $prenom = trim($_POST['prenom'] ?? '');
    $telephone = trim($_POST['telephone'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $specialite = trim($_POST['specialite'] ?? '');
    $date_embauche = $_POST['date_embauche'] ?? date('Y-m-d');
    $id_niveaux = array_values(array_unique(array_filter(array_map('intval', $_POST['id_niveaux'] ?? []))));
    $situation = $_POST['situation'] ?? 'titulaire';
    $statut_emploi = $_POST['statut_emploi'] ?? 'PERMANENT';
    $mot_de_passe_hash = password_hash('password123', PASSWORD_DEFAULT);
    
    if(empty($nom) || empty($prenom)) {
        $erreur = 'Veuillez remplir tous les champs obligatoires.';
    } elseif(empty($id_niveaux)) {
        $erreur = 'Veuillez sélectionner au moins un niveau.';
    } else {
        // Vérifier si AU MOINS UN niveau requiert une spécialité (Collège OU Lycée)
        $placeholders = implode(',', array_fill(0, count($id_niveaux), '?'));
        $stmt = $pdo->prepare("SELECT libelle FROM niveaux WHERE id_niveau IN ($placeholders)");
        $stmt->execute($id_niveaux);
        $libelles = $stmt->fetchAll(PDO::FETCH_COLUMN);
        
        $contient_specialite_requise = false;
        $niveaux_concernes = [];
        foreach($libelles as $lib) {
            if(niveauRequiertSpecialite($lib)) { 
                $contient_specialite_requise = true; 
                $niveaux_concernes[] = $lib;
            }
        }
        
        // CONTRÔLE : spécialité obligatoire si Collège ou Lycée
        if($contient_specialite_requise && empty($specialite)) {
            $erreur = 'La spécialité est obligatoire car l\'enseignant intervient au ' 
                    . implode(' / ', array_unique($niveaux_concernes)) . '.';
        } else {
            // Si aucun niveau ne requiert de spécialité, on la met à NULL
            if(!$contient_specialite_requise) $specialite = null;
            
            if(empty($erreur)) {
                // Récupérer l'id du rôle ENSEIGNANT
                $stmt = $pdo->prepare("SELECT id_role FROM roles WHERE nom_role = 'ENSEIGNANT'");
                $stmt->execute();
                $role_enseignant = $stmt->fetch();
                
                if(!$role_enseignant) {
                    $pdo->exec("INSERT IGNORE INTO roles (nom_role, description) VALUES ('ENSEIGNANT', 'Enseignant de l\'établissement')");
                    $stmt = $pdo->prepare("SELECT id_role FROM roles WHERE nom_role = 'ENSEIGNANT'");
                    $stmt->execute();
                    $role_enseignant = $stmt->fetch();
                }
                
                $id_role = $role_enseignant['id_role'] ?? null;
                
                if(!$id_role) {
                    $erreur = 'Erreur : rôle ENSEIGNANT introuvable.';
                } else {
                    $matricule = genererMatriculeEnseignant($pdo);
                    $premier_niveau = $id_niveaux[0]; // Compatibilité avec id_niveau
                    
                    $pdo->beginTransaction();
                    try {
                        $stmt = $pdo->prepare("
                            INSERT INTO enseignants (matricule, nom, prenom, telephone, email, specialite, date_embauche, actif, situation, statut_emploi, mot_de_passe, id_role, id_niveau)
                            VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?)
                        ");
                        $stmt->execute([$matricule, $nom, $prenom, $telephone, $email, $specialite, $date_embauche, $situation, $statut_emploi, $mot_de_passe_hash, $id_role, $premier_niveau]);
                        
                        $id_enseignant = (int)$pdo->lastInsertId();
                        
                        // Insérer les niveaux dans la table de liaison
                        $stmt = $pdo->prepare("INSERT INTO enseignant_niveaux (id_enseignant, id_niveau) VALUES (?, ?)");
                        foreach($id_niveaux as $id_niv) {
                            $stmt->execute([$id_enseignant, $id_niv]);
                        }
                        
                        $pdo->commit();
                        $message = "Enseignant ajouté avec succès ! Matricule : <strong>$matricule</strong> (Mot de passe: password123)";
                    } catch(Exception $e) {
                        $pdo->rollBack();
                        $erreur = 'Erreur lors de l\'ajout : ' . $e->getMessage();
                    }
                }
            }
        }
    }
}

// === MODIFIER UN ENSEIGNANT ===
if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'modifier_enseignant') {
    $id = (int)$_POST['id_enseignant'];
    $nom = trim($_POST['nom'] ?? '');
    $prenom = trim($_POST['prenom'] ?? '');
    $telephone = trim($_POST['telephone'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $specialite = trim($_POST['specialite'] ?? '');
    $date_embauche = $_POST['date_embauche'] ?? null;
    $actif = isset($_POST['actif']) ? 1 : 0;
    $id_niveaux = array_values(array_unique(array_filter(array_map('intval', $_POST['id_niveaux'] ?? []))));
    $situation = $_POST['situation'] ?? 'titulaire';
    $statut_emploi = $_POST['statut_emploi'] ?? 'PERMANENT';
    
    if(empty($nom) || empty($prenom)) {
        $erreur = 'Veuillez remplir tous les champs obligatoires.';
    } elseif(empty($id_niveaux)) {
        $erreur = 'Veuillez sélectionner au moins un niveau.';
    } else {
        $placeholders = implode(',', array_fill(0, count($id_niveaux), '?'));
        $stmt = $pdo->prepare("SELECT libelle FROM niveaux WHERE id_niveau IN ($placeholders)");
        $stmt->execute($id_niveaux);
        $libelles = $stmt->fetchAll(PDO::FETCH_COLUMN);
        
        $contient_specialite_requise = false;
        $niveaux_concernes = [];
        foreach($libelles as $lib) {
            if(niveauRequiertSpecialite($lib)) { 
                $contient_specialite_requise = true; 
                $niveaux_concernes[] = $lib;
            }
        }
        
        // CONTRÔLE : spécialité obligatoire si Collège ou Lycée
        if($contient_specialite_requise && empty($specialite)) {
            $erreur = 'La spécialité est obligatoire car l\'enseignant intervient au ' 
                    . implode(' / ', array_unique($niveaux_concernes)) . '.';
        } else {
            if(!$contient_specialite_requise) $specialite = null;
            
            if(empty($erreur)) {
                $premier_niveau = $id_niveaux[0];
                
                $pdo->beginTransaction();
                try {
                    $stmt = $pdo->prepare("
                        UPDATE enseignants 
                        SET nom = ?, prenom = ?, telephone = ?, email = ?, specialite = ?, 
                            date_embauche = ?, actif = ?, id_niveau = ?, situation = ?, statut_emploi = ?
                        WHERE id_enseignant = ?
                    ");
                    $stmt->execute([$nom, $prenom, $telephone, $email, $specialite, $date_embauche, $actif, $premier_niveau, $situation, $statut_emploi, $id]);
                    
                    // Mettre à jour les niveaux dans la table de liaison
                    $pdo->prepare("DELETE FROM enseignant_niveaux WHERE id_enseignant = ?")->execute([$id]);
                    $stmt = $pdo->prepare("INSERT INTO enseignant_niveaux (id_enseignant, id_niveau) VALUES (?, ?)");
                    foreach($id_niveaux as $id_niv) {
                        $stmt->execute([$id, $id_niv]);
                    }
                    
                    $pdo->commit();
                    $message = 'Enseignant modifié avec succès !';
                } catch(Exception $e) {
                    $pdo->rollBack();
                    $erreur = 'Erreur : ' . $e->getMessage();
                }
            }
        }
    }
}

// === SUPPRIMER UN ENSEIGNANT ===
if(isset($_GET['supprimer']) && isset($_GET['id'])) {
    $id = (int)$_GET['id'];
    try {
        $stmt = $pdo->prepare("DELETE FROM enseignants WHERE id_enseignant = ?");
        $stmt->execute([$id]);
        $message = 'Enseignant supprimé avec succès.';
    } catch(PDOException $e) {
        $erreur = "Impossible de supprimer cet enseignant : il est encore lié à des données (notes, présences...). Désactivez-le plutôt.";
    }
}

// ===== RÉCUPÉRATION DES DONNÉES =====

// Tous les niveaux
$stmt = $pdo->query("SELECT * FROM niveaux ORDER BY libelle");
$niveaux = $stmt->fetchAll();

// Tous les enseignants AVEC leurs niveaux (multi-niveaux)
$stmt = $pdo->query("
    SELECT e.*, 
           GROUP_CONCAT(n.libelle ORDER BY n.libelle SEPARATOR ', ') AS niveaux_libelles,
           GROUP_CONCAT(n.id_niveau ORDER BY n.libelle SEPARATOR ',') AS niveaux_ids
    FROM enseignants e
    LEFT JOIN enseignant_niveaux en ON e.id_enseignant = en.id_enseignant
    LEFT JOIN niveaux n ON en.id_niveau = n.id_niveau
    GROUP BY e.id_enseignant
    ORDER BY e.nom ASC
");
$enseignants = $stmt->fetchAll();

// Statistiques
$stmt = $pdo->query("SELECT COUNT(*) as total FROM enseignants WHERE actif = 1");
$total_actifs = $stmt->fetch()['total'] ?? 0;

$stmt = $pdo->query("SELECT COUNT(*) as total FROM enseignants WHERE actif = 0");
$total_inactifs = $stmt->fetch()['total'] ?? 0;

$total_enseignants = $total_actifs + $total_inactifs;

// Statistiques par situation
$stmt = $pdo->query("SELECT COUNT(*) as total FROM enseignants WHERE situation = 'titulaire' AND actif = 1");
$total_titulaires = $stmt->fetch()['total'] ?? 0;

$stmt = $pdo->query("SELECT COUNT(*) as total FROM enseignants WHERE situation = 'stagiaire' AND actif = 1");
$total_stagiaires = $stmt->fetch()['total'] ?? 0;

// Statistiques par statut d'emploi
$stmt = $pdo->query("SELECT COUNT(*) as total FROM enseignants WHERE statut_emploi = 'PERMANENT' AND actif = 1");
$total_permanents = $stmt->fetch()['total'] ?? 0;

$stmt = $pdo->query("SELECT COUNT(*) as total FROM enseignants WHERE statut_emploi = 'PRESTATAIRE' AND actif = 1");
$total_prestataires = $stmt->fetch()['total'] ?? 0;

// Spécialités pour le filtre
$stmt = $pdo->query("
    SELECT DISTINCT e.specialite
    FROM enseignants e
    WHERE e.specialite IS NOT NULL
      AND e.specialite != ''
    ORDER BY e.specialite
");
$specialites = $stmt->fetchAll();

// ===== LIEN TABLEAU DE BORD SELON LE RÔLE =====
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
$lien_dashboard = lienTableauDeBord($role['nom_role'] ?? '');

// ===== VARIABLES POUR LA SIDEBAR PARTAGÉE =====
$current_page = basename($_SERVER['PHP_SELF']);

$total_actualites = 0;
try {
    $total_actualites = (int)$pdo->query("SELECT COUNT(*) FROM actualites WHERE publie = 1")->fetchColumn();
} catch (PDOException $e) { $total_actualites = 0; }

$stats = [
    'eleves'       => 0,
    'classes'      => 0,
    'personnel'    => 0,
    'enseignants'  => $total_actifs,
    'utilisateurs' => 0,
];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestion des enseignants - Centre Scolaire Henri Asnath</title>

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
            <?php include 'sidebar_admin_content.php'; ?>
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
                    <?= strtoupper(substr($user['prenom'] ?? 'A', 0, 1) . substr($user['nom'] ?? 'U', 0, 1)) ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= htmlspecialchars(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? 'Utilisateur')) ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        <?= htmlspecialchars($role['nom_role'] ?? 'Administrateur') ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <?php include 'sidebar_admin_content.php'; ?>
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
                            <i class="fas fa-chalkboard-teacher me-2" style="color: #D4AF37;"></i>
                            Gestion des enseignants
                        </h4>
                        <p class="text-secondary small mb-0">
                            Gérez les enseignants de l'établissement (multi-niveaux)
                        </p>
                    </div>
                </div>

                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <a href="<?= htmlspecialchars($lien_dashboard) ?>"
                       class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: 1px solid rgba(10, 37, 64, 0.15); padding: 8px 18px;">
                        <i class="fas fa-home me-1"></i> Tableau de bord
                    </a>

                    <button class="btn btn-sm rounded-pill fw-semibold text-white"
                            style="background: #0A2540; border: none; padding: 8px 20px;"
                            data-bs-toggle="modal" data-bs-target="#ajouterModal">
                        <i class="fas fa-user-plus me-1" style="color: #D4AF37;"></i> Ajouter un enseignant
                    </button>
                </div>
            </div>

            <!-- ===== ALERTES ===== -->
            <?php if($message): ?>
                <div class="alert border-0 rounded-3 d-flex align-items-center mb-3"
                     style="background: #DCFCE7; color: #166534; border-left: 4px solid #10B981 !important;">
                    <i class="fas fa-check-circle me-2"></i>
                    <span class="small fw-medium flex-grow-1"><?= $message ?></span>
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

            <!-- ===== STATISTIQUES ===== -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-md-4 col-lg-2">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="fw-black mb-1" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;">
                            <?= $total_enseignants ?>
                        </div>
                        <div class="small text-secondary fw-semibold text-uppercase" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                            Total
                        </div>
                    </div>
                </div>

                <div class="col-6 col-md-4 col-lg-2">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="fw-black mb-1" style="font-size: 1.85rem; color: #059669; letter-spacing: -0.5px;">
                            <?= $total_actifs ?>
                        </div>
                        <div class="small text-secondary fw-semibold text-uppercase" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                            Actifs
                        </div>
                    </div>
                </div>

                <div class="col-6 col-md-4 col-lg-2">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="fw-black mb-1" style="font-size: 1.85rem; color: #1E40AF; letter-spacing: -0.5px;">
                            <?= $total_titulaires ?>
                        </div>
                        <div class="small text-secondary fw-semibold text-uppercase" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                            Titulaires
                        </div>
                    </div>
                </div>

                <div class="col-6 col-md-4 col-lg-2">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="fw-black mb-1" style="font-size: 1.85rem; color: #D97706; letter-spacing: -0.5px;">
                            <?= $total_stagiaires ?>
                        </div>
                        <div class="small text-secondary fw-semibold text-uppercase" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                            Stagiaires
                        </div>
                    </div>
                </div>

                <div class="col-6 col-md-4 col-lg-2">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="fw-black mb-1" style="font-size: 1.85rem; color: #065F46; letter-spacing: -0.5px;">
                            <?= $total_permanents ?>
                        </div>
                        <div class="small text-secondary fw-semibold text-uppercase" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                            Permanents
                        </div>
                    </div>
                </div>

                <div class="col-6 col-md-4 col-lg-2">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="fw-black mb-1" style="font-size: 1.85rem; color: #9D174D; letter-spacing: -0.5px;">
                            <?= $total_prestataires ?>
                        </div>
                        <div class="small text-secondary fw-semibold text-uppercase" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                            Prestataires
                        </div>
                    </div>
                </div>
            </div>

            <!-- ===== FILTRES ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <form method="GET" class="row g-3 align-items-end">
                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.75rem; letter-spacing: 0.04em;">
                                <i class="fas fa-search me-1" style="color: #D4AF37;"></i>Recherche
                            </label>
                            <input type="text" name="recherche" placeholder="Nom, prénom..."
                                   value="<?= htmlspecialchars($_GET['recherche'] ?? '') ?>"
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                        </div>

                        <div class="col-md-2">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.75rem; letter-spacing: 0.04em;">
                                <i class="fas fa-layer-group me-1" style="color: #D4AF37;"></i>Niveau
                            </label>
                            <select name="niveau" class="form-select rounded-3"
                                    style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                                <option value="">Tous</option>
                                <?php foreach($niveaux as $niv): ?>
                                    <option value="<?= $niv['id_niveau'] ?>"
                                        <?= (isset($_GET['niveau']) && $_GET['niveau'] == $niv['id_niveau']) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($niv['libelle']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-2">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.75rem; letter-spacing: 0.04em;">
                                <i class="fas fa-toggle-on me-1" style="color: #D4AF37;"></i>Statut
                            </label>
                            <select name="statut" class="form-select rounded-3"
                                    style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                                <option value="">Tous</option>
                                <option value="1" <?= (isset($_GET['statut']) && $_GET['statut'] == '1') ? 'selected' : '' ?>>Actif</option>
                                <option value="0" <?= (isset($_GET['statut']) && $_GET['statut'] == '0') ? 'selected' : '' ?>>Inactif</option>
                            </select>
                        </div>

                        <div class="col-md-2">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.75rem; letter-spacing: 0.04em;">
                                <i class="fas fa-info-circle me-1" style="color: #D4AF37;"></i>Situation
                            </label>
                            <select name="situation" class="form-select rounded-3"
                                    style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                                <option value="">Toutes</option>
                                <option value="titulaire" <?= (isset($_GET['situation']) && $_GET['situation'] == 'titulaire') ? 'selected' : '' ?>>Titulaire</option>
                                <option value="stagiaire" <?= (isset($_GET['situation']) && $_GET['situation'] == 'stagiaire') ? 'selected' : '' ?>>Stagiaire</option>
                            </select>
                        </div>

                        <div class="col-md-2">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.75rem; letter-spacing: 0.04em;">
                                <i class="fas fa-briefcase me-1" style="color: #D4AF37;"></i>Type d'emploi
                            </label>
                            <select name="statut_emploi" class="form-select rounded-3"
                                    style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                                <option value="">Tous</option>
                                <option value="PERMANENT" <?= (isset($_GET['statut_emploi']) && $_GET['statut_emploi'] == 'PERMANENT') ? 'selected' : '' ?>>Permanent</option>
                                <option value="PRESTATAIRE" <?= (isset($_GET['statut_emploi']) && $_GET['statut_emploi'] == 'PRESTATAIRE') ? 'selected' : '' ?>>Prestataire</option>
                            </select>
                        </div>

                        <div class="col-md-1 d-flex align-items-end">
                            <button type="submit" class="btn rounded-3 fw-semibold w-100 text-white"
                                    style="background: #0A2540; border: none; padding: 10px;">
                                <i class="fas fa-search"></i>
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- ===== LISTE DES ENSEIGNANTS ===== -->
            <div class="card border-0 rounded-4 shadow-sm">
                <div class="card-body p-4">

                    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-list me-2" style="color: #D4AF37;"></i>
                            Liste des enseignants
                            <span class="text-secondary fw-normal ms-1" style="font-size: 0.85rem;">
                                (<?= $total_enseignants ?>)
                            </span>
                        </h6>
                    </div>

                    <?php if(count($enseignants) > 0): ?>
                        <div class="table-responsive">
                            <table class="table align-middle mb-0">
                                <thead>
                                    <tr class="border-bottom">
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Matricule</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Nom complet</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Niveaux</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Spécialité</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Situation</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Emploi</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Contact</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Embauche</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Statut</th>
                                        <th class="text-end text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach($enseignants as $ens):
                                        $situation = $ens['situation'] ?? 'titulaire';
                                        $couleur_situation = $situation === 'titulaire'
                                            ? ['bg' => '#DBEAFE', 'color' => '#1E40AF']
                                            : ['bg' => '#FEF3C7', 'color' => '#92400E'];
                                        $statut_emploi = $ens['statut_emploi'] ?? 'PERMANENT';
                                        $couleur_emploi = $statut_emploi === 'PERMANENT'
                                            ? ['bg' => '#DCFCE7', 'color' => '#065F46']
                                            : ['bg' => '#FCE7F3', 'color' => '#9D174D'];

                                        $niveaux_liste = !empty($ens['niveaux_libelles']) ? explode(', ', $ens['niveaux_libelles']) : [];
                                    ?>
                                        <tr class="border-bottom">
                                            <td>
                                                <strong style="color: #0A2540; font-size: 0.85rem;">
                                                    <?= htmlspecialchars($ens['matricule']) ?>
                                                </strong>
                                            </td>
                                            <td style="font-size: 0.9rem;">
                                                <?= htmlspecialchars($ens['prenom'] . ' ' . $ens['nom']) ?>
                                            </td>
                                            <td>
                                                <?php if(!empty($niveaux_liste)): ?>
                                                    <?php foreach($niveaux_liste as $niv_lib):
                                                        $niv_norm = normaliserLibelle($niv_lib);
                                                        $couleur_niveau = ['bg' => '#F1F5F9', 'color' => '#475569'];
                                                        if ($niv_norm === 'MATERNELLE')      $couleur_niveau = ['bg' => '#FEF3E2', 'color' => '#92400E'];
                                                        elseif ($niv_norm === 'PRIMAIRE')    $couleur_niveau = ['bg' => '#DCFCE7', 'color' => '#166534'];
                                                        elseif ($niv_norm === 'COLLEGE')     $couleur_niveau = ['bg' => '#E0E7FF', 'color' => '#3730A3'];
                                                        elseif (strpos($niv_norm, 'LYCEE') === 0) $couleur_niveau = ['bg' => '#EDE9FE', 'color' => '#5B21B6'];
                                                    ?>
                                                        <span class="badge rounded-pill fw-semibold me-1 mb-1"
                                                              style="background: <?= $couleur_niveau['bg'] ?>; color: <?= $couleur_niveau['color'] ?>; font-size: 0.7rem; padding: 5px 10px;">
                                                            <?= htmlspecialchars($niv_lib) ?>
                                                        </span>
                                                    <?php endforeach; ?>
                                                <?php else: ?>
                                                    <span class="text-secondary small">—</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="small text-secondary">
                                                <?php if(!empty($ens['specialite'])): ?>
                                                    <?= htmlspecialchars($ens['specialite']) ?>
                                                <?php else: ?>
                                                    <span class="text-secondary">—</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <span class="badge rounded-pill fw-semibold"
                                                      style="background: <?= $couleur_situation['bg'] ?>; color: <?= $couleur_situation['color'] ?>; font-size: 0.7rem; padding: 5px 12px;">
                                                    <?= ucfirst($situation) ?>
                                                </span>
                                            </td>
                                            <td>
                                                <span class="badge rounded-pill fw-semibold"
                                                      style="background: <?= $couleur_emploi['bg'] ?>; color: <?= $couleur_emploi['color'] ?>; font-size: 0.7rem; padding: 5px 12px;">
                                                    <?= ucfirst(strtolower($statut_emploi)) ?>
                                                </span>
                                            </td>
                                            <td>
                                                <div class="small text-secondary">
                                                    <?php if(!empty($ens['telephone'])): ?>
                                                        <div><i class="fas fa-phone me-1"></i><?= htmlspecialchars($ens['telephone']) ?></div>
                                                    <?php endif; ?>
                                                    <?php if(!empty($ens['email'])): ?>
                                                        <div class="text-truncate" style="max-width: 180px;">
                                                            <i class="fas fa-envelope me-1"></i><?= htmlspecialchars($ens['email']) ?>
                                                        </div>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                            <td class="small text-secondary">
                                                <?= !empty($ens['date_embauche']) ? date('d/m/Y', strtotime($ens['date_embauche'])) : '—' ?>
                                            </td>
                                            <td>
                                                <span class="badge rounded-pill fw-semibold"
                                                      style="background: <?= $ens['actif'] ? '#DCFCE7' : '#FEE2E2' ?>;
                                                             color: <?= $ens['actif'] ? '#166534' : '#991B1B' ?>;
                                                             font-size: 0.7rem; padding: 5px 12px;">
                                                    <?= $ens['actif'] ? 'Actif' : 'Inactif' ?>
                                                </span>
                                            </td>
                                            <td class="text-end">
                                                <div class="d-inline-flex gap-1">
                                                    <button class="btn btn-sm rounded-3"
                                                            style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none;"
                                                            data-bs-toggle="modal"
                                                            data-bs-target="#modifierModal"
                                                            data-id="<?= $ens['id_enseignant'] ?>"
                                                            data-matricule="<?= htmlspecialchars($ens['matricule']) ?>"
                                                            data-nom="<?= htmlspecialchars($ens['nom']) ?>"
                                                            data-prenom="<?= htmlspecialchars($ens['prenom']) ?>"
                                                            data-telephone="<?= htmlspecialchars($ens['telephone'] ?? '') ?>"
                                                            data-email="<?= htmlspecialchars($ens['email'] ?? '') ?>"
                                                            data-specialite="<?= htmlspecialchars($ens['specialite'] ?? '') ?>"
                                                            data-date_embauche="<?= htmlspecialchars($ens['date_embauche'] ?? '') ?>"
                                                            data-actif="<?= $ens['actif'] ?>"
                                                            data-niveau="<?= $ens['id_niveau'] ?? '' ?>"
                                                            data-niveaux_ids="<?= htmlspecialchars($ens['niveaux_ids'] ?? '') ?>"
                                                            data-situation="<?= $situation ?>"
                                                            data-statut_emploi="<?= $statut_emploi ?>"
                                                            title="Modifier">
                                                        <i class="fas fa-edit"></i>
                                                    </button>
                                                    <a href="?supprimer=1&id=<?= $ens['id_enseignant'] ?>"
                                                       class="btn btn-sm rounded-3"
                                                       style="background: #FEE2E2; color: #DC2626; border: none;"
                                                       onclick="return confirm('Supprimer définitivement cet enseignant ?')"
                                                       title="Supprimer">
                                                        <i class="fas fa-trash-alt"></i>
                                                    </a>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <div class="text-center py-5" style="color: #94A3B8;">
                            <i class="fas fa-user-graduate d-block mb-3" style="font-size: 3rem; color: #CBD5E1;"></i>
                            <h5 class="fw-bold" style="color: #0A2540;">Aucun enseignant enregistré</h5>
                            <p class="small mb-3">Ajoutez un enseignant pour commencer</p>
                            <button class="btn rounded-pill fw-semibold text-white px-4"
                                    style="background: #0A2540; border: none;"
                                    data-bs-toggle="modal" data-bs-target="#ajouterModal">
                                <i class="fas fa-user-plus me-1" style="color: #D4AF37;"></i> Ajouter un enseignant
                            </button>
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
<!-- ===== MODAL AJOUTER ENSEIGNANT ===== -->
<!-- ============================================================ -->
<div class="modal fade" id="ajouterModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 rounded-4 overflow-hidden">

            <div class="modal-header text-white border-0"
                 style="background: linear-gradient(135deg, #0A2540 0%, #1E3A5F 100%);">
                <h5 class="modal-title fw-bold">
                    <i class="fas fa-user-plus me-2" style="color: #D4AF37;"></i> Ajouter un enseignant
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>

            <div class="modal-body p-4">

                <div class="alert border-0 rounded-3 mb-4 d-flex align-items-start"
                     style="background: #DBEAFE; color: #1E40AF;">
                    <i class="fas fa-info-circle me-2 mt-1"></i>
                    <div class="small">
                        Le matricule sera généré automatiquement :
                        <strong style="font-family: 'Courier New', monospace; color: #0A2540;">ENS0001, ENS0002, ...</strong>
                        <br>
                        <strong>Mot de passe par défaut : password123</strong>
                    </div>
                </div>

                <form method="POST" id="ajouterEnseignantForm">
                    <input type="hidden" name="action" value="ajouter_enseignant">

                    <div class="row g-3">
                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                Matricule
                            </label>
                            <input type="text" value="Généré automatiquement" disabled
                                   class="form-control rounded-3"
                                   style="background: #F1F5F9; border: 2px solid #E2E8F0; padding: 10px 14px;">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                Nom <span class="text-danger">*</span>
                            </label>
                            <input type="text" name="nom" placeholder="Nom" required
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                Prénom <span class="text-danger">*</span>
                            </label>
                            <input type="text" name="prenom" placeholder="Prénom" required
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                Date d'embauche
                            </label>
                            <input type="date" name="date_embauche" value="<?= date('Y-m-d') ?>"
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                        </div>

                        <div class="col-md-4">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                Téléphone
                            </label>
                            <input type="text" name="telephone" placeholder="05 55 55 55 55"
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                Email
                            </label>
                            <input type="email" name="email" placeholder="email@exemple.ci"
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                Situation
                            </label>
                            <select name="situation" class="form-select rounded-3"
                                    style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                                <option value="titulaire" selected>Titulaire</option>
                                <option value="stagiaire">Stagiaire</option>
                            </select>
                        </div>

                        <!-- ===== MULTI-NIVEAUX ===== -->
                        <div class="col-md-12">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                Niveaux d'enseignement <span class="text-danger">*</span>
                                <small class="text-secondary fw-normal text-lowercase ms-1">(plusieurs choix possibles)</small>
                            </label>
                            <div class="border rounded-3 p-3" style="border: 2px solid #E2E8F0 !important; max-height: 180px; overflow-y: auto;">
                                <?php foreach($niveaux as $niveau): ?>
                                    <div class="form-check">
                                        <input class="form-check-input niveau-checkbox" type="checkbox"
                                               name="id_niveaux[]" value="<?= $niveau['id_niveau'] ?>"
                                               id="niv_<?= $niveau['id_niveau'] ?>"
                                               data-libelle="<?= htmlspecialchars($niveau['libelle']) ?>">
                                        <label class="form-check-label small" for="niv_<?= $niveau['id_niveau'] ?>">
                                            <?= htmlspecialchars($niveau['libelle']) ?>
                                        </label>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                            <small class="text-secondary">Sélectionnez un ou plusieurs niveaux.</small>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                Type d'emploi
                            </label>
                            <select name="statut_emploi" class="form-select rounded-3"
                                    style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                                <option value="PERMANENT" selected>Permanent</option>
                                <option value="PRESTATAIRE">Prestataire</option>
                            </select>
                        </div>

                        <div class="col-md-6 d-none" id="specialiteContainer">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                Spécialité <span id="specialiteObligatoire" class="text-danger d-none">*</span>
                            </label>
                            <input type="text" name="specialite" id="specialiteInput"
                                   placeholder="Mathématiques, Français, Physique, ..."
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                            <small class="text-secondary" id="specialiteInfo"></small>
                        </div>
                    </div>

                    <div class="mt-4 d-flex gap-2">
                        <button type="submit" class="btn rounded-pill fw-semibold text-white px-4"
                                style="background: #0A2540; border: none; padding: 10px 24px;">
                            <i class="fas fa-save me-1" style="color: #D4AF37;"></i> Ajouter l'enseignant
                        </button>
                        <button type="button" class="btn rounded-pill fw-semibold px-4"
                                style="background: #F1F5F9; color: #64748B; border: none; padding: 10px 24px;"
                                data-bs-dismiss="modal">
                            Annuler
                        </button>
                    </div>
                </form>

            </div>
        </div>
    </div>
</div>

<!-- ============================================================ -->
<!-- ===== MODAL MODIFIER ENSEIGNANT ===== -->
<!-- ============================================================ -->
<div class="modal fade" id="modifierModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 rounded-4 overflow-hidden">

            <div class="modal-header text-white border-0"
                 style="background: linear-gradient(135deg, #0A2540 0%, #1E3A5F 100%);">
                <h5 class="modal-title fw-bold">
                    <i class="fas fa-user-edit me-2" style="color: #D4AF37;"></i> Modifier un enseignant
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>

            <div class="modal-body p-4">
                <form method="POST" id="modifierEnseignantForm">
                    <input type="hidden" name="action" value="modifier_enseignant">
                    <input type="hidden" name="id_enseignant" id="edit-id">

                    <div class="row g-3">
                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                Matricule
                            </label>
                            <input type="text" id="edit-matricule" disabled
                                   class="form-control rounded-3"
                                   style="background: #F1F5F9; border: 2px solid #E2E8F0; padding: 10px 14px;">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                Nom <span class="text-danger">*</span>
                            </label>
                            <input type="text" name="nom" id="edit-nom" required
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                Prénom <span class="text-danger">*</span>
                            </label>
                            <input type="text" name="prenom" id="edit-prenom" required
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                Date d'embauche
                            </label>
                            <input type="date" name="date_embauche" id="edit-date_embauche"
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                        </div>

                        <div class="col-md-4">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                Téléphone
                            </label>
                            <input type="text" name="telephone" id="edit-telephone" placeholder="05 55 55 55 55"
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                Email
                            </label>
                            <input type="email" name="email" id="edit-email" placeholder="email@exemple.ci"
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                Situation
                            </label>
                            <select name="situation" id="edit-situation"
                                    class="form-select rounded-3"
                                    style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                                <option value="titulaire">Titulaire</option>
                                <option value="stagiaire">Stagiaire</option>
                            </select>
                        </div>

                        <!-- ===== MULTI-NIVEAUX ===== -->
                        <div class="col-md-12">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                Niveaux d'enseignement <span class="text-danger">*</span>
                                <small class="text-secondary fw-normal text-lowercase ms-1">(plusieurs choix possibles)</small>
                            </label>
                            <div class="border rounded-3 p-3" style="border: 2px solid #E2E8F0 !important; max-height: 180px; overflow-y: auto;">
                                <?php foreach($niveaux as $niveau): ?>
                                    <div class="form-check">
                                        <input class="form-check-input edit-niveau-checkbox" type="checkbox"
                                               name="id_niveaux[]" value="<?= $niveau['id_niveau'] ?>"
                                               id="edit_niv_<?= $niveau['id_niveau'] ?>"
                                               data-libelle="<?= htmlspecialchars($niveau['libelle']) ?>">
                                        <label class="form-check-label small" for="edit_niv_<?= $niveau['id_niveau'] ?>">
                                            <?= htmlspecialchars($niveau['libelle']) ?>
                                        </label>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                Type d'emploi
                            </label>
                            <select name="statut_emploi" id="edit-statut_emploi"
                                    class="form-select rounded-3"
                                    style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                                <option value="PERMANENT">Permanent</option>
                                <option value="PRESTATAIRE">Prestataire</option>
                            </select>
                        </div>

                        <div class="col-md-6 d-none" id="editSpecialiteContainer">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                Spécialité <span id="editSpecialiteObligatoire" class="text-danger d-none">*</span>
                            </label>
                            <input type="text" name="specialite" id="edit-specialite"
                                   placeholder="Mathématiques, Français, Physique, ..."
                                   class="form-control rounded-3"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px;">
                            <small class="text-secondary" id="editSpecialiteInfo"></small>
                        </div>

                        <div class="col-12">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="actif"
                                       id="edit-actif" value="1" checked>
                                <label class="form-check-label fw-semibold small" for="edit-actif" style="color: #0A2540;">
                                    Actif
                                </label>
                            </div>
                        </div>
                    </div>

                    <div class="mt-4 d-flex gap-2">
                        <button type="submit" class="btn rounded-pill fw-semibold text-white px-4"
                                style="background: #0A2540; border: none; padding: 10px 24px;">
                            <i class="fas fa-save me-1" style="color: #D4AF37;"></i> Enregistrer
                        </button>
                        <button type="button" class="btn rounded-pill fw-semibold px-4"
                                style="background: #F1F5F9; color: #64748B; border: none; padding: 10px 24px;"
                                data-bs-dismiss="modal">
                            Annuler
                        </button>
                    </div>
                </form>
            </div>

        </div>
    </div>
</div>

<!-- ===== BOOTSTRAP JS ===== -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
document.addEventListener('DOMContentLoaded', function() {
    'use strict';

    // ===== NORMALISATION =====
    function normaliser(str) {
        return (str || '')
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .toUpperCase()
            .trim();
    }

    // ===== DÉTECTION : Collège OU Lycée (Général / Technique) =====
    function niveauRequiertSpecialite(libelle) {
        const norm = normaliser(libelle);
        return norm === 'COLLEGE' 
            || norm === 'LYCEE GENERAL' 
            || norm === 'LYCEE TECHNIQUE' 
            || norm === 'LYCEE';
    }

    function checkSpecialiteRequise(containerSelector) {
        const container = document.querySelector(containerSelector);
        if (!container) return false;
        const checkboxes = container.querySelectorAll('input[type="checkbox"]:checked');
        for (const cb of checkboxes) {
            if (niveauRequiertSpecialite(cb.dataset.libelle)) return true;
        }
        return false;
    }

    function toggleSpecialiteMulti(containerSelector, specialiteContainer, specialiteInput, specialiteObligatoire, specialiteInfo, effacerSiCache) {
        if (!specialiteContainer || !specialiteInput || !specialiteObligatoire) return;
        
        const requise = checkSpecialiteRequise(containerSelector);
        
        if (requise) {
            specialiteContainer.classList.remove('d-none');
            specialiteObligatoire.classList.remove('d-none');
            specialiteInput.required = true;
            if (specialiteInfo) {
                specialiteInfo.textContent = 'La spécialité est obligatoire pour le Collège et le Lycée';
                specialiteInfo.style.color = '#DC2626';
            }
        } else {
            specialiteContainer.classList.add('d-none');
            specialiteObligatoire.classList.add('d-none');
            specialiteInput.required = false;
            if (effacerSiCache === true) {
                specialiteInput.value = '';
            }
            if (specialiteInfo) {
                specialiteInfo.textContent = '';
            }
        }
    }

    // ============================================================
    // ===== MODAL AJOUTER =====
    // ============================================================
    const ajouterModalEl = document.getElementById('ajouterModal');
    const ajouterSpecialiteContainer = document.getElementById('specialiteContainer');
    const ajouterSpecialiteInput = document.getElementById('specialiteInput');
    const ajouterSpecialiteObligatoire = document.getElementById('specialiteObligatoire');
    const ajouterSpecialiteInfo = document.getElementById('specialiteInfo');
    const ajouterForm = document.getElementById('ajouterEnseignantForm');

    document.querySelectorAll('#ajouterModal .niveau-checkbox').forEach(cb => {
        cb.addEventListener('change', function() {
            toggleSpecialiteMulti(
                '#ajouterModal',
                ajouterSpecialiteContainer,
                ajouterSpecialiteInput,
                ajouterSpecialiteObligatoire,
                ajouterSpecialiteInfo,
                true
            );
        });
    });

    ajouterModalEl?.addEventListener('hidden.bs.modal', function() {
        document.querySelectorAll('#ajouterModal .niveau-checkbox').forEach(cb => cb.checked = false);
        if (ajouterSpecialiteInput) ajouterSpecialiteInput.value = '';
        if (ajouterSpecialiteContainer) ajouterSpecialiteContainer.classList.add('d-none');
        if (ajouterSpecialiteObligatoire) ajouterSpecialiteObligatoire.classList.add('d-none');
    });

    // ============================================================
    // ===== MODAL MODIFIER =====
    // ============================================================
    const modifierModalEl = document.getElementById('modifierModal');
    const editSpecialiteContainer = document.getElementById('editSpecialiteContainer');
    const editSpecialiteInput = document.getElementById('edit-specialite');
    const editSpecialiteObligatoire = document.getElementById('editSpecialiteObligatoire');
    const editSpecialiteInfo = document.getElementById('editSpecialiteInfo');
    const modifierForm = document.getElementById('modifierEnseignantForm');

    function reinitialiserModalModifier(button) {
        if (!button) return;

        document.getElementById('edit-id').value = button.dataset.id || '';
        document.getElementById('edit-matricule').value = button.dataset.matricule || '';
        document.getElementById('edit-nom').value = button.dataset.nom || '';
        document.getElementById('edit-prenom').value = button.dataset.prenom || '';
        document.getElementById('edit-telephone').value = button.dataset.telephone || '';
        document.getElementById('edit-email').value = button.dataset.email || '';
        document.getElementById('edit-specialite').value = button.dataset.specialite || '';
        document.getElementById('edit-date_embauche').value = button.dataset.date_embauche || '';
        document.getElementById('edit-actif').checked = button.dataset.actif == '1';
        document.getElementById('edit-situation').value = button.dataset.situation || 'titulaire';
        document.getElementById('edit-statut_emploi').value = button.dataset.statut_emploi || 'PERMANENT';

        document.querySelectorAll('#modifierModal .edit-niveau-checkbox').forEach(cb => cb.checked = false);

        const niveauxIds = (button.dataset.niveaux_ids || '')
            .split(',')
            .map(x => x.trim())
            .filter(x => x !== '');

        niveauxIds.forEach(id => {
            const cb = document.getElementById('edit_niv_' + id);
            if (cb) cb.checked = true;
        });

        toggleSpecialiteMulti(
            '#modifierModal',
            editSpecialiteContainer,
            editSpecialiteInput,
            editSpecialiteObligatoire,
            editSpecialiteInfo,
            false
        );
    }

    modifierModalEl?.addEventListener('show.bs.modal', function(event) {
        reinitialiserModalModifier(event.relatedTarget);
    });

    modifierModalEl?.addEventListener('shown.bs.modal', function(event) {
        reinitialiserModalModifier(event.relatedTarget);
    });

    document.querySelectorAll('#modifierModal .edit-niveau-checkbox').forEach(cb => {
        cb.addEventListener('change', function() {
            toggleSpecialiteMulti(
                '#modifierModal',
                editSpecialiteContainer,
                editSpecialiteInput,
                editSpecialiteObligatoire,
                editSpecialiteInfo,
                false
            );
        });
    });

    // ============================================================
    // ===== VALIDATION AVANT SOUMISSION =====
    // ============================================================
    ajouterForm?.addEventListener('submit', function(e) {
        const requise = checkSpecialiteRequise('#ajouterModal');
        const input = document.getElementById('specialiteInput');
        if (requise && (!input.value || !input.value.trim())) {
            e.preventDefault();
            alert('Veuillez renseigner la spécialité : elle est obligatoire pour le Collège et le Lycée.');
            input.focus();
            return false;
        }
    });

    modifierForm?.addEventListener('submit', function(e) {
        const requise = checkSpecialiteRequise('#modifierModal');
        const input = document.getElementById('edit-specialite');
        if (requise && (!input.value || !input.value.trim())) {
            e.preventDefault();
            alert('Veuillez renseigner la spécialité : elle est obligatoire pour le Collège et le Lycée.');
            input.focus();
            return false;
        }
    });
});
</script>

</body>
</html>