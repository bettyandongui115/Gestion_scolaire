<?php
// parametreses.php - Paramètres du système (Bootstrap 5 - version corrigée avec upload)
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

$debug = false; // passer à true en développement pour afficher le détail des erreurs SQL

// =============================================
// FONCTIONS UTILITAIRES
// =============================================
if (!function_exists('esc')) {
    function esc($v): string {
        return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
    }
}

function prm_flash(string $type, string $texte): void {
    $_SESSION['flash'] = ['type' => $type, 'texte' => $texte];
}

function prm_redirect(string $tab): void {
    header('Location: parametreses.php?tab=' . urlencode($tab));
    exit;
}

function prm_alerte(string $type, string $texte): string {
    $styles = [
        'success' => ['#DCFCE7', '#166534', '#10B981', 'fa-check-circle'],
        'danger'  => ['#FEE2E2', '#991B1B', '#DC2626', 'fa-exclamation-circle'],
        'info'    => ['#DBEAFE', '#1E40AF', '#3B82F6', 'fa-info-circle'],
    ];
    [$bg, $fg, $bd, $ico] = $styles[$type] ?? $styles['info'];
    return '<div class="alert border-0 rounded-4 d-flex align-items-center mb-3" style="background:' . $bg . ';color:' . $fg . ';border-left:4px solid ' . $bd . ' !important;">'
         . '<i class="fas ' . $ico . ' me-2"></i>'
         . '<span class="small fw-medium flex-grow-1">' . esc($texte) . '</span>'
         . '<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>';
}

function prm_csrf(): string {
    return '<input type="hidden" name="csrf_token" value="' . esc($_SESSION['csrf_token'] ?? '') . '">';
}

// Autorise uniquement couleurs / dégradés simples (pas de url(), pas d'injection CSS)
function prm_css(string $v, string $defaut): string {
    $v = trim($v);
    if ($v === '' || strlen($v) > 150
        || !preg_match('/^[\w\s#%.,()\-]+$/', $v)
        || preg_match('/url\s*\(|expression|javascript/i', $v)) {
        return $defaut;
    }
    return $v;
}

// Classes Font Awesome : lettres, chiffres, tirets, espaces
function prm_icone(string $v): string {
    $v = trim(preg_replace('/[^a-z0-9\- ]/i', '', $v));
    return $v !== '' ? $v : 'fas fa-check';
}

// Nom de fichier image OU chemin uploadé
function prm_image(string $nom): string {
    $nom = trim(str_replace('\\', '/', $nom));
    if ($nom === '') {
        throw new Exception("Le nom de l'image est obligatoire.");
    }
    
    // Cas 1 : chemin uploadé (uploads/galerie/xxx.jpg)
    if (strpos($nom, 'uploads/') === 0) {
        if (strpos($nom, '..') !== false
            || !preg_match('#^uploads/galerie/[\w\-]+\.(jpe?g|png|gif|webp|svg|avif)$#i', $nom)) {
            throw new Exception("Chemin d'image invalide.");
        }
        return $nom;
    }
    
    // Cas 2 : ancien nom de fichier simple (compatibilité)
    if (strpos($nom, '..') !== false || $nom[0] === '/'
        || !preg_match('#^[\p{L}\d_\-. /()]+\.(jpe?g|png|gif|webp|svg|avif)$#iu', $nom)) {
        throw new Exception("Nom de fichier invalide.");
    }
    return $nom;
}

// ===== UPLOAD D'IMAGE =====
function prm_upload_image(array $fichier, string $dossier = 'uploads/galerie/'): string {
    if (!isset($fichier['error']) || is_array($fichier['error'])) {
        throw new Exception("Fichier invalide.");
    }
    
    switch ($fichier['error']) {
        case UPLOAD_ERR_OK:
            break;
        case UPLOAD_ERR_NO_FILE:
            throw new Exception("Aucun fichier sélectionné.");
        case UPLOAD_ERR_INI_SIZE:
        case UPLOAD_ERR_FORM_SIZE:
            throw new Exception("Fichier trop volumineux (max " . ini_get('upload_max_filesize') . ").");
        default:
            throw new Exception("Erreur lors de l'upload (code : " . $fichier['error'] . ").");
    }
    
    // Vérifier la taille (5 Mo max)
    if ($fichier['size'] > 5 * 1024 * 1024) {
        throw new Exception("Fichier trop volumineux (max 5 Mo).");
    }
    
    // Vérifier le type MIME réel
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($fichier['tmp_name']);
    $extensions_autorisees = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/gif'  => 'gif',
        'image/webp' => 'webp',
        'image/avif' => 'avif',
        'image/svg+xml' => 'svg',
    ];
    
    if (!array_key_exists($mime, $extensions_autorisees)) {
        throw new Exception("Format non autorisé. Formats acceptés : JPG, PNG, GIF, WEBP, AVIF, SVG.");
    }
    
    $extension = $extensions_autorisees[$mime];
    
    // Créer le dossier si nécessaire
    if (!is_dir($dossier)) {
        if (!mkdir($dossier, 0755, true)) {
            throw new Exception("Impossible de créer le dossier d'upload.");
        }
    }
    
    // Générer un nom unique et sécurisé
    $nom_fichier = bin2hex(random_bytes(8)) . '_' . time() . '.' . $extension;
    $chemin_complet = rtrim($dossier, '/') . '/' . $nom_fichier;
    
    if (!move_uploaded_file($fichier['tmp_name'], $chemin_complet)) {
        throw new Exception("Impossible d'enregistrer le fichier.");
    }
    
    // Retourner le chemin relatif pour stockage en BDD
    return $chemin_complet;
}

// Supprimer un fichier image uploadé
function prm_supprimer_image(?string $chemin): void {
    if (empty($chemin)) return;
    // Ne supprimer que les fichiers dans uploads/ (sécurité)
    if (strpos($chemin, 'uploads/') === 0 && is_file($chemin)) {
        @unlink($chemin);
    }
}

// ===== DÉTERMINER LE TYPE ET LE RÔLE =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$user_id = (int)($_SESSION['user_id'] ?? 0);

$role = null;
if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role FROM utilisateurs u
        INNER JOIN roles r ON r.id_role = u.id_role
        WHERE u.id_utilisateur = ? LIMIT 1
    ");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch(PDO::FETCH_ASSOC);
} elseif ($type_utilisateur === 'personnel') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role FROM personnel_administratif p
        INNER JOIN roles r ON r.id_role = p.id_role
        WHERE p.id_personnel = ? AND p.actif = 1 LIMIT 1
    ");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch(PDO::FETCH_ASSOC);
}

$role_nom = $role['nom_role'] ?? '';
$_SESSION['role_nom'] = $role_nom;

$roles_autorises = ['DAF', 'DG', 'DGA', 'PROMOTEUR', 'DIRECTEUR_ETUDES', 'ADMIN'];
if (!in_array($role_nom, $roles_autorises, true)) {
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
// CRÉATION DES TABLES (frais, galerie, établissement, application)
// =============================================
try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS accueil_frais (
            id INT AUTO_INCREMENT PRIMARY KEY,
            titre VARCHAR(150) NOT NULL,
            icone VARCHAR(80) DEFAULT 'fas fa-check',
            items TEXT,
            couleur_bordure VARCHAR(50) DEFAULT '#CBD5E1',
            fond VARCHAR(150) DEFAULT '#FFFFFF',
            mis_en_avant TINYINT(1) DEFAULT 0,
            ordre INT DEFAULT 0,
            actif TINYINT(1) DEFAULT 1,
            date_creation TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS accueil_galerie (
            id INT AUTO_INCREMENT PRIMARY KEY,
            titre VARCHAR(150) DEFAULT '',
            image VARCHAR(255) NOT NULL,
            ordre INT DEFAULT 0,
            actif TINYINT(1) DEFAULT 1,
            date_creation TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS parametres_etablissement (
            id INT PRIMARY KEY AUTO_INCREMENT,
            nom VARCHAR(200) DEFAULT 'Centre Scolaire Henri Asnath',
            slogan VARCHAR(200) DEFAULT 'Grandir naturellement, réussir durablement',
            adresse TEXT,
            telephone VARCHAR(50),
            email VARCHAR(150),
            site_web VARCHAR(200),
            devise VARCHAR(20) DEFAULT 'FCFA',
            annee_creation VARCHAR(10),
            logo VARCHAR(200),
            date_creation TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            date_modification TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS parametres_application (
            id INT PRIMARY KEY AUTO_INCREMENT,
            nom_app VARCHAR(100) DEFAULT 'G-École',
            version VARCHAR(20) DEFAULT '1.0.0',
            maintenance TINYINT(1) DEFAULT 0,
            date_creation TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Données par défaut si tables vides
    if ((int)$pdo->query("SELECT COUNT(*) FROM accueil_frais")->fetchColumn() === 0) {
        $pdo->exec("
            INSERT INTO accueil_frais (titre, icone, items, couleur_bordure, fond, mis_en_avant, ordre) VALUES
            ('Dossier à fournir', 'fas fa-check',
             '1 photocopie d''acte de naissance|1 photocopie de carnet de vaccination|2 derniers bulletins (obligatoire)|2 cartes photos format identité',
             '#CBD5E1', '#FFFFFF', 0, 1),
            ('Scolarité', 'fas fa-check',
             'Crèche|Préscolaire|Primaire|Collège',
             '#D4AF37', 'linear-gradient(180deg, #FFFBEB 0%, white 100%)', 1, 2),
            ('Frais annexes', 'fas fa-check',
             'Cantine|Équipement sportif|Sorties pédagogiques',
             '#CBD5E1', '#FFFFFF', 0, 3)
        ");
    }

    if ((int)$pdo->query("SELECT COUNT(*) FROM accueil_galerie")->fetchColumn() === 0) {
        $pdo->exec("
            INSERT INTO accueil_galerie (titre, image, ordre) VALUES
            ('Bibliothèque', 'biblio1.jpg', 1),
            ('Salle de classe', 'biblio2.jpg', 2),
            ('Cour de récréation', 'img1.jpg', 3),
            ('Cérémonie CEPE', 'cepe1.jpg', 4),
            ('Cérémonie CEPE 2', 'cepe2.jpg', 5)
        ");
    }

    if ((int)$pdo->query("SELECT COUNT(*) FROM parametres_etablissement")->fetchColumn() === 0) {
        $pdo->exec("INSERT INTO parametres_etablissement (nom, slogan, devise) VALUES ('Centre Scolaire Henri Asnath', 'Grandir naturellement, réussir durablement', 'FCFA')");
    }

    if ((int)$pdo->query("SELECT COUNT(*) FROM parametres_application")->fetchColumn() === 0) {
        $pdo->exec("INSERT INTO parametres_application (nom_app, version) VALUES ('G-École', '1.0.0')");
    }
} catch (PDOException $e) {
    error_log('[parametreses.php] init tables : ' . $e->getMessage());
}

// =============================================
// ONGLET ACTIF (liste blanche) + JETON CSRF
// =============================================
$tabs = [
    'general'       => ['fa-sliders-h', 'Général'],
    'etablissement' => ['fa-building',  'Établissement'],
    'frais'         => ['fa-coins',     'Frais scolaires'],
    'galerie'       => ['fa-images',    'Galerie'],
    'application'   => ['fa-code',      'Application'],
];
$active_tab = $_GET['tab'] ?? 'general';
if (!array_key_exists($active_tab, $tabs)) {
    $active_tab = 'general';
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$devises = ['FCFA', 'CFA', 'Euro', 'Dollar', 'Cedi'];

// =============================================
// TRAITEMENT DES FORMULAIRES (Post / Redirect / Get)
// =============================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = (string)$_POST['action'];
    $tab_retour = $active_tab;

    if (!hash_equals($_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        prm_flash('danger', 'Session expirée ou requête invalide. Veuillez réessayer.');
        prm_redirect($tab_retour);
    }

    try {
        switch ($action) {

            // ----- PARAMÈTRES GÉNÉRAUX -----
            case 'update_parametres':
                $tab_retour = 'general';
                $stmt = $pdo->prepare("UPDATE parametres SET valeur = :valeur WHERE cle = :cle");
                $pdo->beginTransaction();
                foreach ($_POST as $cle => $valeur) {
                    if (strpos($cle, 'param_') === 0 && !is_array($valeur)) {
                        $stmt->execute([':valeur' => trim((string)$valeur), ':cle' => substr($cle, 6)]);
                    }
                }
                $pdo->commit();
                prm_flash('success', 'Paramètres mis à jour avec succès !');
                break;

            // ----- ÉTABLISSEMENT -----
            case 'update_etablissement':
                $tab_retour = 'etablissement';
                $nom = trim($_POST['nom'] ?? '');
                if ($nom === '') {
                    throw new Exception("Le nom de l'établissement est obligatoire.");
                }
                $id_etab = (int)$pdo->query("SELECT id FROM parametres_etablissement ORDER BY id ASC LIMIT 1")->fetchColumn();
                if ($id_etab === 0) {
                    throw new Exception("Aucune fiche établissement trouvée.");
                }
                $devise = $_POST['devise'] ?? 'FCFA';
                if (!in_array($devise, $devises, true)) {
                    $devise = 'FCFA';
                }
                $annee = trim($_POST['annee_creation'] ?? '');

                $pdo->beginTransaction();
                $stmt = $pdo->prepare("UPDATE parametres_etablissement SET
                    nom = :nom, slogan = :slogan, adresse = :adresse,
                    telephone = :telephone, email = :email, site_web = :site_web,
                    devise = :devise, annee_creation = :annee_creation
                    WHERE id = :id");
                $stmt->execute([
                    ':nom'            => $nom,
                    ':slogan'         => trim($_POST['slogan'] ?? ''),
                    ':adresse'        => trim($_POST['adresse'] ?? ''),
                    ':telephone'      => trim($_POST['telephone'] ?? ''),
                    ':email'          => trim($_POST['email'] ?? ''),
                    ':site_web'       => trim($_POST['site_web'] ?? ''),
                    ':devise'         => $devise,
                    ':annee_creation' => $annee !== '' ? $annee : null,
                    ':id'             => $id_etab,
                ]);
                $stmt = $pdo->prepare("UPDATE parametres SET valeur = :valeur WHERE cle = 'site_name'");
                $stmt->execute([':valeur' => $nom]);
                $pdo->commit();
                prm_flash('success', "Informations de l'établissement mises à jour !");
                break;

            // ----- RESET -----
            case 'reset_parametres':
                $tab_retour = 'general';
                $annee_scolaire = $pdo->query("
                    SELECT libelle
                    FROM annees_scolaires
                    WHERE active = 1
                    LIMIT 1
                ")->fetchColumn();
                $stmt = $pdo->prepare("UPDATE parametres SET valeur =
                    CASE cle
                        WHEN 'site_name' THEN 'Centre Scolaire Henri Asnath'
                        WHEN 'site_slogan' THEN 'Grandir naturellement, réussir durablement'
                        WHEN 'admin_email' THEN 'admin@csha.edu'
                        WHEN 'annee_scolaire' THEN :annee
                        WHEN 'taux_tva' THEN '18'
                        WHEN 'devise' THEN 'FCFA'
                        WHEN 'nb_eleves_par_classe' THEN '30'
                        WHEN 'sms_notification' THEN '1'
                        WHEN 'email_notification' THEN '1'
                        ELSE valeur
                    END");
                $stmt->execute([':annee' => $annee_scolaire ?: '']);
                prm_flash('info', 'Paramètres réinitialisés aux valeurs par défaut !');
                break;

            // ----- AJOUTER / MODIFIER UN FRAIS -----
            case 'save_frais':
                $tab_retour = 'frais';
                $id_f  = (int)($_POST['id_frais'] ?? 0);
                $titre = trim($_POST['titre'] ?? '');
                if ($titre === '') {
                    throw new Exception("Le titre est obligatoire.");
                }
                $icone = prm_icone($_POST['icone'] ?? '');

                // Retours à la ligne -> séparateur |
                $lignes = preg_split('/[\r\n]+/', trim($_POST['items'] ?? ''));
                $lignes = array_map(fn($l) => trim(str_replace('|', '/', $l)), $lignes);
                $items  = implode('|', array_filter($lignes, fn($l) => $l !== ''));

                $couleur = prm_css($_POST['couleur_bordure'] ?? '', '#CBD5E1');
                $fond    = prm_css($_POST['fond'] ?? '', '#FFFFFF');
                $mise    = isset($_POST['mis_en_avant']) ? 1 : 0;
                $ordre   = (int)($_POST['ordre'] ?? 0);

                if ($id_f > 0) {
                    $stmt = $pdo->prepare("UPDATE accueil_frais SET titre=?, icone=?, items=?, couleur_bordure=?, fond=?, mis_en_avant=?, ordre=? WHERE id=?");
                    $stmt->execute([$titre, $icone, $items, $couleur, $fond, $mise, $ordre, $id_f]);
                } else {
                    $stmt = $pdo->prepare("INSERT INTO accueil_frais (titre, icone, items, couleur_bordure, fond, mis_en_avant, ordre) VALUES (?, ?, ?, ?, ?, ?, ?)");
                    $stmt->execute([$titre, $icone, $items, $couleur, $fond, $mise, $ordre]);
                }
                prm_flash('success', 'Rubrique frais enregistrée.');
                break;

            // ----- SUPPRIMER UN FRAIS -----
            case 'delete_frais':
                $tab_retour = 'frais';
                $pdo->prepare("DELETE FROM accueil_frais WHERE id = ?")->execute([(int)($_POST['id_frais'] ?? 0)]);
                prm_flash('info', 'Rubrique frais supprimée.');
                break;

            // ----- AJOUTER UNE IMAGE (upload) -----
            case 'add_galerie':
                $tab_retour = 'galerie';
                
                if (!isset($_FILES['image_fichier']) || $_FILES['image_fichier']['error'] === UPLOAD_ERR_NO_FILE) {
                    throw new Exception("Veuillez sélectionner un fichier image.");
                }
                
                $chemin = prm_upload_image($_FILES['image_fichier']);
                
                $stmt = $pdo->prepare("INSERT INTO accueil_galerie (titre, image, ordre) VALUES (?, ?, ?)");
                $stmt->execute([
                    trim($_POST['titre_image'] ?? ''),
                    $chemin,
                    (int)($_POST['ordre_image'] ?? 0)
                ]);
                prm_flash('success', 'Image ajoutée à la galerie.');
                break;

            // ----- MODIFIER UNE IMAGE -----
            case 'edit_galerie':
                $tab_retour = 'galerie';
                $id_image = (int)($_POST['id_image'] ?? 0);
                
                // Récupérer l'ancienne image
                $stmt = $pdo->prepare("SELECT image FROM accueil_galerie WHERE id = ?");
                $stmt->execute([$id_image]);
                $ancienne = $stmt->fetchColumn();
                
                // Nouvelle image uploadée OU conservation de l'ancienne
                if (isset($_FILES['image_fichier']) && $_FILES['image_fichier']['error'] !== UPLOAD_ERR_NO_FILE) {
                    $nouveau_chemin = prm_upload_image($_FILES['image_fichier']);
                    // Supprimer l'ancienne image si elle est uploadée
                    prm_supprimer_image($ancienne);
                } else {
                    $nouveau_chemin = $ancienne;
                }
                
                $stmt = $pdo->prepare("UPDATE accueil_galerie SET titre=?, image=?, ordre=? WHERE id=?");
                $stmt->execute([
                    trim($_POST['titre_image'] ?? ''),
                    $nouveau_chemin,
                    (int)($_POST['ordre_image'] ?? 0),
                    $id_image
                ]);
                prm_flash('success', 'Image modifiée.');
                break;

            // ----- SUPPRIMER UNE IMAGE -----
            case 'delete_galerie':
                $tab_retour = 'galerie';
                $id_image = (int)($_POST['id_image'] ?? 0);
                
                // Récupérer le chemin pour supprimer le fichier
                $stmt = $pdo->prepare("SELECT image FROM accueil_galerie WHERE id = ?");
                $stmt->execute([$id_image]);
                $chemin = $stmt->fetchColumn();
                
                $pdo->prepare("DELETE FROM accueil_galerie WHERE id = ?")->execute([$id_image]);
                prm_supprimer_image($chemin);
                
                prm_flash('info', 'Image supprimée de la galerie.');
                break;

            default:
                throw new Exception('Action inconnue.');
        }
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[parametreses.php] ' . $e->getMessage());
        prm_flash('danger', "Erreur base de données : l'opération a échoué." . ($debug ? ' ' . $e->getMessage() : ''));
    } catch (Exception $e) {
        prm_flash('danger', $e->getMessage());
    }

    prm_redirect($tab_retour);
}

// Message flash (affiché une seule fois)
$message = '';
if (!empty($_SESSION['flash'])) {
    $message = prm_alerte($_SESSION['flash']['type'], $_SESSION['flash']['texte']);
    unset($_SESSION['flash']);
}

// =============================================
// RÉCUPÉRATION DES DONNÉES
// =============================================
try {
    $parametres = $pdo->query("SELECT * FROM parametres ORDER BY ordre ASC, cle ASC")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) { $parametres = []; }

try {
    $etablissement = $pdo->query("SELECT * FROM parametres_etablissement ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $e) { $etablissement = null; }
if (!$etablissement) {
    $etablissement = ['nom' => 'Centre Scolaire Henri Asnath', 'slogan' => 'Grandir naturellement, réussir durablement', 'devise' => 'FCFA'];
}

try {
    $app = $pdo->query("SELECT * FROM parametres_application ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $e) { $app = null; }
if (!$app) {
    $app = ['nom_app' => 'G-École', 'version' => '1.0.0', 'maintenance' => 0];
}

try {
    $version_mysql = (string)$pdo->query("SELECT VERSION()")->fetchColumn();
} catch (PDOException $e) { $version_mysql = 'Inconnue'; }

$devise_actuelle = $etablissement['devise'] ?? 'FCFA';
if (!in_array($devise_actuelle, $devises, true)) {
    array_unshift($devises, $devise_actuelle);
}

try {
    $frais_liste = $pdo->query("SELECT * FROM accueil_frais ORDER BY ordre ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) { $frais_liste = []; }

try {
    $galerie_liste = $pdo->query("SELECT * FROM accueil_galerie ORDER BY ordre ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) { $galerie_liste = []; }

$prochain_ordre_frais   = $frais_liste   ? (int)max(array_column($frais_liste, 'ordre')) + 1   : 1;
$prochain_ordre_galerie = $galerie_liste ? (int)max(array_column($galerie_liste, 'ordre')) + 1 : 1;

// Menu latéral (utilisé par la sidebar desktop et mobile)
$menu_items = [
    ['admin_daf.php',                  'fa-tachometer-alt', 'Tableau de bord'],
    ['admin_liste_eleves.php',         'fa-users',          'Élèves'],
    ['admin_inscriptions.php',         'fa-clipboard-list', 'Inscriptions'],
    ['admin_paiements.php',            'fa-money-bill-wave','Paiements'],
    ['admin_caisses.php',              'fa-cash-register',  'Caisses'],
    ['admin_rapport_financier.php',    'fa-chart-pie',      'Rapport financier'],
    
    ['admin_parents.php',        'fa-user-friends',   'Parents'],
    
];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Paramètres - CSHA</title>

    <!-- ===== BOOTSTRAP 5 ===== -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <!-- ===== FONT AWESOME ===== -->
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">

    <!-- ===== GOOGLE FONTS ===== -->
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        /* La sidebar desktop est fixe (260px) : on décale le contenu */
        @media (min-width: 992px) {
            .main-content { margin-left: 260px; }
        }
    </style>
</head>
<body style="font-family: 'Inter', sans-serif; background: #F1F5F9; color: #1e293b;">

<div class="d-flex" style="min-height: 100vh;">

    <!-- ===== SIDEBAR MOBILE ===== -->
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
                <p class="text-uppercase fw-bold mb-2 px-2 mt-2" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Menu principal</p>
                <?php foreach ($menu_items as [$href, $icon, $label]):
                    $actif = ($href === 'parametreses.php');
                    $style = $actif
                        ? 'background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37;'
                        : 'color: rgba(255,255,255,0.65);';
                ?>
                    <a href="<?= esc($href) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="<?= $style ?> font-size: 0.875rem;">
                        <i class="fas <?= esc($icon) ?>" style="width: 20px; text-align: center;"></i> <?= esc($label) ?>
                    </a>
                <?php endforeach; ?>
                <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mt-4 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
            </div>
        </div>
    </div>

    <!-- ===== SIDEBAR DESKTOP ===== -->
    <aside class="d-none d-lg-flex flex-column flex-shrink-0 text-white position-fixed top-0 start-0 h-100 overflow-auto"
           style="width: 260px; background: linear-gradient(180deg, #0A2540 0%, #051A2E 100%); z-index: 1030;">

        <div class="p-4 border-bottom border-white border-opacity-10">
            <div class="d-flex align-items-center gap-2">
                <div class="d-flex align-items-center justify-content-center rounded-3 flex-shrink-0"
                     style="width: 44px; height: 44px; background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); box-shadow: 0 8px 20px rgba(212, 175, 55, 0.3);">
                    <i class="fas fa-graduation-cap" style="color: #0A2540; font-size: 1.1rem;"></i>
                </div>
                <div class="lh-1">
                    <span class="d-block fw-bold text-white" style="font-family: 'Playfair Display', serif; font-size: 1.05rem;">Henri Asnath</span>
                    <span class="d-block text-uppercase fw-bold" style="color: #D4AF37; font-size: 0.55rem; letter-spacing: 0.2em;">Centre Scolaire</span>
                </div>
            </div>
        </div>

        <div class="p-3 border-bottom border-white border-opacity-10">
            <div class="d-flex align-items-center gap-2 p-2 rounded-3 bg-white bg-opacity-10">
                <div class="d-flex align-items-center justify-content-center rounded-circle flex-shrink-0 fw-bold"
                     style="width: 38px; height: 38px; background: rgba(212, 175, 55, 0.2); color: #D4AF37; border: 1px solid rgba(212, 175, 55, 0.4);">
                    <?= esc(strtoupper(mb_substr($user['prenom'] ?? 'U', 0, 1))) ?>
                </div>
                <div class="flex-grow-1" style="min-width: 0;">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= esc(trim(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? 'Utilisateur'))) ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        <?= esc(str_replace('_', ' ', $role_nom ?: 'ADMIN')) ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <p class="text-uppercase fw-bold mb-2 px-2 mt-2" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Menu principal</p>
            <?php foreach ($menu_items as [$href, $icon, $label]):
                $actif = ($href === 'parametreses.php');
                $style = $actif
                    ? 'background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37;'
                    : 'color: rgba(255,255,255,0.65);';
            ?>
                <a href="<?= esc($href) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="<?= $style ?> font-size: 0.875rem;">
                    <i class="fas <?= esc($icon) ?>" style="width: 20px; text-align: center;"></i> <?= esc($label) ?>
                </a>
            <?php endforeach; ?>
        </nav>

        <div class="p-3 border-top border-white border-opacity-10">
            <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
        </div>
    </aside>

    <!-- ===== CONTENU PRINCIPAL ===== -->
    <main class="flex-grow-1 main-content" style="min-width: 0;">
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
                        <h4 class="fw-bold mb-1" style="font-family: 'Playfair Display', serif; color: #0A2540;">
                            <i class="fas fa-cog me-2" style="color: #D4AF37;"></i> Paramètres
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-sliders-h me-1" style="color: #D4AF37;"></i>
                            Configuration du système
                        </p>
                    </div>
                </div>

                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <a href="admin_daf.php" class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none; padding: 8px 18px;">
                        <i class="fas fa-arrow-left me-1"></i> Retour
                    </a>
                    <a href="logout.php" class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(220, 38, 38, 0.08); color: #DC2626; border: 1px solid rgba(220, 38, 38, 0.15); padding: 8px 18px;">
                        <i class="fas fa-sign-out-alt me-1"></i> Déconnexion
                    </a>
                </div>
            </div>

            <!-- ===== MESSAGES ===== -->
            <?= $message ?>

            <!-- ===== TABS ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-2">
                    <ul class="nav nav-pills flex-wrap gap-1 mb-0">
                        <?php foreach ($tabs as $cle_tab => [$tab_icone, $tab_label]):
                            $est_actif = ($active_tab === $cle_tab);
                        ?>
                        <li class="nav-item">
                            <a href="?tab=<?= esc($cle_tab) ?>" class="nav-link rounded-3 fw-semibold px-3 py-2 <?= $est_actif ? 'active' : '' ?>"
                               style="<?= $est_actif ? 'background:#1E3A8A;color:white;' : 'color:#64748B;' ?>">
                                <i class="fas <?= esc($tab_icone) ?> me-1"></i> <?= esc($tab_label) ?>
                            </a>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>

            <!-- ===== CONTENU ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">

                <?php if ($active_tab === 'general'): ?>
                    <!-- ===== PARAMÈTRES GÉNÉRAUX ===== -->
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 pb-3 mb-4 border-bottom">
                        <h5 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-sliders-h me-2" style="color: #D4AF37;"></i> Paramètres généraux
                        </h5>
                        <span class="badge rounded-pill fw-semibold"
                              style="background: rgba(30, 58, 138, 0.1); color: #1E3A8A; padding: 6px 14px;">
                            <i class="fas fa-list me-1"></i> <?= count($parametres) ?> paramètres
                        </span>
                    </div>

                    <?php if (empty($parametres)): ?>
                        <div class="text-center py-5 text-secondary">
                            <i class="fas fa-inbox" style="font-size: 3rem; color: #CBD5E1;"></i>
                            <p class="mt-3 mb-0">Aucun paramètre disponible.</p>
                        </div>
                    <?php else: ?>
                    <form method="POST" action="?tab=general">
                        <input type="hidden" name="action" value="update_parametres">
                        <?= prm_csrf() ?>

                        <div class="row g-4">
                            <?php foreach ($parametres as $p):
                                $cle_p  = (string)($p['cle'] ?? '');
                                $champ  = 'param_' . $cle_p;
                                $type   = $p['type'] ?? 'text';
                                $value  = $p['valeur'] ?? '';
                                $col    = (($p['categorie'] ?? '') === 'general') ? 'col-12' : 'col-12 col-md-6';
                            ?>
                            <div class="<?= $col ?>">
                                <label for="<?= esc($champ) ?>" class="form-label fw-semibold small text-uppercase" style="color: #1E3A8A; letter-spacing: 0.05em;">
                                    <?= esc($p['label'] ?? $cle_p) ?>
                                    <?php if ($type === 'boolean'): ?>
                                        <span class="text-secondary text-lowercase fw-normal">(activer/désactiver)</span>
                                    <?php endif; ?>
                                </label>

                                <?php if ($type === 'boolean'): ?>
                                    <div class="form-check form-switch">
                                        <!-- Valeur 0 envoyée si la case est décochée -->
                                        <input type="hidden" name="<?= esc($champ) ?>" value="0">
                                        <input class="form-check-input" type="checkbox" id="<?= esc($champ) ?>"
                                               name="<?= esc($champ) ?>" value="1" <?= ((string)$value === '1') ? 'checked' : '' ?>>
                                        <label class="form-check-label small" for="<?= esc($champ) ?>">Activé</label>
                                    </div>
                                <?php elseif ($type === 'textarea'): ?>
                                    <textarea class="form-control rounded-3 border-0 shadow-sm" id="<?= esc($champ) ?>"
                                              name="<?= esc($champ) ?>" rows="3"
                                              style="padding: 10px 14px; background: #F8FAFC;"><?= esc($value) ?></textarea>
                                <?php elseif ($type === 'select'): ?>
                                    <select class="form-select rounded-3 border-0 shadow-sm" id="<?= esc($champ) ?>" name="<?= esc($champ) ?>"
                                            style="padding: 10px 14px; background: #F8FAFC;">
                                        <?php foreach (explode(',', (string)($p['options'] ?? '')) as $opt): $opt = trim($opt); ?>
                                            <option value="<?= esc($opt) ?>" <?= ((string)$value === $opt) ? 'selected' : '' ?>><?= esc($opt) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                <?php else: ?>
                                    <input type="<?= $type === 'number' ? 'number' : ($type === 'email' ? 'email' : ($type === 'url' ? 'url' : 'text')) ?>"
                                           class="form-control rounded-3 border-0 shadow-sm"
                                           id="<?= esc($champ) ?>" name="<?= esc($champ) ?>"
                                           value="<?= esc($value) ?>"
                                           <?= $type === 'number' ? 'step="0.01"' : '' ?>
                                           style="padding: 10px 14px; background: #F8FAFC;">
                                <?php endif; ?>

                                <?php if (!empty($p['description'])): ?>
                                    <small class="text-secondary d-block mt-1"><?= esc($p['description']) ?></small>
                                <?php endif; ?>
                            </div>
                            <?php endforeach; ?>
                        </div>

                        <div class="d-flex gap-2 flex-wrap pt-4 mt-4 border-top">
                            <button type="submit" class="btn rounded-pill fw-semibold px-4"
                                    style="background: linear-gradient(135deg, #0A2540 0%, #1E3A8A 100%); color: white; border: none;">
                                <i class="fas fa-save me-1"></i> Enregistrer les paramètres
                            </button>
                            <!-- Le bouton déclenche le formulaire séparé "formReset" -->
                            <button type="submit" form="formReset"
                                    class="btn rounded-pill fw-semibold px-4"
                                    style="background: #FEF3C7; color: #92400E; border: none;"
                                    onclick="return confirm('Voulez-vous vraiment réinitialiser tous les paramètres ?')">
                                <i class="fas fa-undo me-1"></i> Réinitialiser
                            </button>
                        </div>
                    </form>

                    <form id="formReset" method="POST" action="?tab=general" class="d-none">
                        <input type="hidden" name="action" value="reset_parametres">
                        <?= prm_csrf() ?>
                    </form>
                    <?php endif; ?>

                <?php elseif ($active_tab === 'etablissement'): ?>
                    <!-- ===== ÉTABLISSEMENT ===== -->
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 pb-3 mb-4 border-bottom">
                        <h5 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-building me-2" style="color: #D4AF37;"></i> Informations de l'établissement
                        </h5>
                        <span class="badge rounded-pill fw-semibold"
                              style="background: rgba(30, 58, 138, 0.1); color: #1E3A8A; padding: 6px 14px;">
                            <i class="fas fa-edit me-1"></i> Modifiable
                        </span>
                    </div>

                    <form method="POST" action="?tab=etablissement">
                        <input type="hidden" name="action" value="update_etablissement">
                        <?= prm_csrf() ?>

                        <div class="row g-4">
                            <div class="col-12">
                                <label class="form-label fw-semibold small text-uppercase" style="color: #1E3A8A;">Nom de l'établissement *</label>
                                <input type="text" name="nom" required class="form-control rounded-3 border-0 shadow-sm"
                                       value="<?= esc($etablissement['nom'] ?? '') ?>"
                                       style="padding: 10px 14px; background: #F8FAFC;">
                            </div>
                            <div class="col-12">
                                <label class="form-label fw-semibold small text-uppercase" style="color: #1E3A8A;">Slogan</label>
                                <input type="text" name="slogan" class="form-control rounded-3 border-0 shadow-sm"
                                       value="<?= esc($etablissement['slogan'] ?? '') ?>"
                                       style="padding: 10px 14px; background: #F8FAFC;">
                            </div>
                            <div class="col-12">
                                <label class="form-label fw-semibold small text-uppercase" style="color: #1E3A8A;">Adresse</label>
                                <textarea name="adresse" class="form-control rounded-3 border-0 shadow-sm" rows="2"
                                          style="padding: 10px 14px; background: #F8FAFC;"><?= esc($etablissement['adresse'] ?? '') ?></textarea>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold small text-uppercase" style="color: #1E3A8A;">Téléphone</label>
                                <input type="text" name="telephone" class="form-control rounded-3 border-0 shadow-sm"
                                       value="<?= esc($etablissement['telephone'] ?? '') ?>"
                                       style="padding: 10px 14px; background: #F8FAFC;">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold small text-uppercase" style="color: #1E3A8A;">Email</label>
                                <input type="email" name="email" class="form-control rounded-3 border-0 shadow-sm"
                                       value="<?= esc($etablissement['email'] ?? '') ?>"
                                       style="padding: 10px 14px; background: #F8FAFC;">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold small text-uppercase" style="color: #1E3A8A;">Site web</label>
                                <input type="url" name="site_web" class="form-control rounded-3 border-0 shadow-sm"
                                       value="<?= esc($etablissement['site_web'] ?? '') ?>"
                                       style="padding: 10px 14px; background: #F8FAFC;">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label fw-semibold small text-uppercase" style="color: #1E3A8A;">Devise</label>
                                <select name="devise" class="form-select rounded-3 border-0 shadow-sm"
                                        style="padding: 10px 14px; background: #F8FAFC;">
                                    <?php foreach ($devises as $d): ?>
                                        <option value="<?= esc($d) ?>" <?= $devise_actuelle === $d ? 'selected' : '' ?>><?= esc($d) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label fw-semibold small text-uppercase" style="color: #1E3A8A;">Année de création</label>
                                <input type="number" name="annee_creation" min="1900" max="<?= date('Y') ?>"
                                       class="form-control rounded-3 border-0 shadow-sm"
                                       value="<?= esc($etablissement['annee_creation'] ?? '') ?>"
                                       style="padding: 10px 14px; background: #F8FAFC;">
                            </div>
                        </div>

                        <div class="pt-4 mt-4 border-top">
                            <button type="submit" class="btn rounded-pill fw-semibold px-4"
                                    style="background: linear-gradient(135deg, #0A2540 0%, #1E3A8A 100%); color: white; border: none;">
                                <i class="fas fa-save me-1"></i> Enregistrer les modifications
                            </button>
                        </div>
                    </form>

                <?php elseif ($active_tab === 'frais'): ?>
                    <!-- ===== FRAIS SCOLAIRES ===== -->
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 pb-3 mb-4 border-bottom">
                        <h5 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-coins me-2" style="color: #D4AF37;"></i> Rubriques « Nos frais scolaires »
                        </h5>
                        <button type="button" class="btn btn-sm rounded-pill fw-semibold"
                                data-bs-toggle="modal" data-bs-target="#modalAddFrais"
                                style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 6px 16px;">
                            <i class="fas fa-plus me-1"></i> Ajouter une rubrique
                        </button>
                    </div>

                    <?php if (empty($frais_liste)): ?>
                        <div class="text-center py-5 text-secondary">
                            <i class="fas fa-inbox" style="font-size: 3rem; color: #CBD5E1;"></i>
                            <p class="mt-3 mb-0">Aucune rubrique frais enregistrée.</p>
                        </div>
                    <?php else: ?>
                        <div class="row g-3">
                            <?php foreach ($frais_liste as $f):
                                $items_arr = array_filter(
                                    array_map('trim', preg_split('/[\|\r\n]+/', (string)($f['items'] ?? ''))),
                                    fn($s) => $s !== ''
                                );
                            ?>
                            <div class="col-md-6 col-lg-4">
                                <div class="card border-0 rounded-4 shadow-sm h-100"
                                     style="border-top: 4px solid <?= esc(prm_css((string)$f['couleur_bordure'], '#CBD5E1')) ?> !important; background: <?= esc(prm_css((string)$f['fond'], '#FFFFFF')) ?>;">
                                    <div class="card-body p-3">
                                        <div class="d-flex justify-content-between align-items-start mb-2">
                                            <div class="d-flex align-items-center gap-2">
                                                <div class="d-flex align-items-center justify-content-center rounded-3 flex-shrink-0"
                                                     style="width: 40px; height: 40px; background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 1.1rem;">
                                                    <i class="<?= esc(prm_icone((string)$f['icone'])) ?>"></i>
                                                </div>
                                                <div>
                                                    <h6 class="fw-bold mb-0" style="color: #0A2540;"><?= esc($f['titre']) ?></h6>
                                                    <small class="text-secondary">Ordre : <?= (int)$f['ordre'] ?></small>
                                                </div>
                                            </div>
                                            <?php if ((int)$f['mis_en_avant'] === 1): ?>
                                                <span class="badge rounded-pill" style="background: #FEF3C7; color: #92400E; font-size: 0.6rem;">
                                                    <i class="fas fa-star"></i>
                                                </span>
                                            <?php endif; ?>
                                        </div>

                                        <ul class="list-unstyled small mb-3">
                                            <?php foreach ($items_arr as $it): ?>
                                                <li class="py-1 border-bottom"><i class="fas fa-check me-2" style="color: #D4AF37;"></i><?= esc($it) ?></li>
                                            <?php endforeach; ?>
                                        </ul>

                                        <div class="d-flex gap-2">
                                            <button type="button" class="btn btn-sm rounded-pill fw-semibold flex-grow-1"
                                                    data-bs-toggle="modal" data-bs-target="#modalEditFrais<?= (int)$f['id'] ?>"
                                                    style="background: rgba(59, 130, 246, 0.1); color: #2563EB; border: none;">
                                                <i class="fas fa-edit me-1"></i> Modifier
                                            </button>
                                            <form method="POST" onsubmit="return confirm('Supprimer cette rubrique ?')">
                                                <input type="hidden" name="action" value="delete_frais">
                                                <input type="hidden" name="id_frais" value="<?= (int)$f['id'] ?>">
                                                <?= prm_csrf() ?>
                                                <button type="submit" class="btn btn-sm rounded-pill fw-semibold"
                                                        style="background: rgba(220, 38, 38, 0.1); color: #DC2626; border: none;">
                                                    <i class="fas fa-trash"></i>
                                                </button>
                                            </form>
                                        </div>
                                    </div>
                                </div>
                            </div><!-- /col -->
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <!-- ===== MODALS FRAIS (ajout + édition) : hors de la grille ===== -->
                    <?php
                    $nouveau_frais = [
                        'id' => 0, 'titre' => '', 'icone' => 'fas fa-check', 'items' => '',
                        'couleur_bordure' => '#CBD5E1', 'fond' => '#FFFFFF',
                        'mis_en_avant' => 0, 'ordre' => $prochain_ordre_frais,
                    ];
                    foreach (array_merge([$nouveau_frais], $frais_liste) as $f):
                        $fid = (int)$f['id'];
                        $est_nouveau = ($fid === 0);
                        $modal_id = $est_nouveau ? 'modalAddFrais' : 'modalEditFrais' . $fid;
                    ?>
                    <div class="modal fade" id="<?= $modal_id ?>" tabindex="-1" aria-hidden="true">
                        <div class="modal-dialog modal-dialog-centered">
                            <div class="modal-content border-0 rounded-4 shadow">
                                <form method="POST" action="?tab=frais">
                                    <input type="hidden" name="action" value="save_frais">
                                    <input type="hidden" name="id_frais" value="<?= $fid ?>">
                                    <?= prm_csrf() ?>
                                    <div class="modal-header border-bottom">
                                        <h6 class="modal-title fw-bold" style="color: #0A2540;">
                                            <i class="fas <?= $est_nouveau ? 'fa-plus' : 'fa-edit' ?> me-1" style="color: #D4AF37;"></i>
                                            <?= $est_nouveau ? 'Ajouter une rubrique frais' : 'Modifier la rubrique' ?>
                                        </h6>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                    </div>
                                    <div class="modal-body">

                                        <div class="mb-3">
                                            <label class="form-label fw-semibold small text-uppercase" style="color: #1E3A8A;">Titre *</label>
                                            <input type="text" name="titre" required class="form-control rounded-3 border-0 shadow-sm"
                                                   value="<?= esc($f['titre']) ?>"
                                                   placeholder="Ex: Dossier à fournir"
                                                   style="padding: 10px 14px; background: #F8FAFC;">
                                        </div>

                                        <div class="mb-3">
                                            <label class="form-label fw-semibold small text-uppercase" style="color: #1E3A8A;">Icône Font Awesome</label>
                                            <input type="text" name="icone" class="form-control rounded-3 border-0 shadow-sm"
                                                   value="<?= esc($f['icone']) ?>"
                                                   placeholder="fas fa-check"
                                                   style="padding: 10px 14px; background: #F8FAFC;">
                                            <small class="text-secondary">Ex : <code>fas fa-check</code>, <code>fas fa-book</code></small>
                                        </div>

                                        <div class="mb-3">
                                            <label class="form-label fw-semibold small text-uppercase" style="color: #1E3A8A;">Éléments (un par ligne)</label>
                                            <textarea name="items" class="form-control rounded-3 border-0 shadow-sm" rows="4"
                                                      placeholder="1 photocopie d'acte de naissance&#10;2 derniers bulletins"
                                                      style="padding: 10px 14px; background: #F8FAFC;"><?= esc(str_replace('|', "\n", (string)$f['items'])) ?></textarea>
                                            <small class="text-secondary">Un élément par ligne.</small>
                                        </div>

                                        <div class="row g-2 mb-3">
                                            <div class="col-6">
                                                <label class="form-label fw-semibold small text-uppercase" style="color: #1E3A8A;">Couleur bordure</label>
                                                <input type="text" name="couleur_bordure" class="form-control rounded-3 border-0 shadow-sm"
                                                       value="<?= esc($f['couleur_bordure']) ?>"
                                                       placeholder="#CBD5E1"
                                                       style="padding: 10px 14px; background: #F8FAFC;">
                                            </div>
                                            <div class="col-6">
                                                <label class="form-label fw-semibold small text-uppercase" style="color: #1E3A8A;">Ordre</label>
                                                <input type="number" name="ordre" class="form-control rounded-3 border-0 shadow-sm"
                                                       value="<?= (int)$f['ordre'] ?>"
                                                       style="padding: 10px 14px; background: #F8FAFC;">
                                            </div>
                                        </div>

                                        <div class="mb-3">
                                            <label class="form-label fw-semibold small text-uppercase" style="color: #1E3A8A;">Fond (CSS)</label>
                                            <input type="text" name="fond" class="form-control rounded-3 border-0 shadow-sm"
                                                   value="<?= esc($f['fond']) ?>"
                                                   placeholder="#FFFFFF ou linear-gradient(...)"
                                                   style="padding: 10px 14px; background: #F8FAFC;">
                                        </div>

                                        <div class="form-check form-switch mb-2">
                                            <input class="form-check-input" type="checkbox" name="mis_en_avant"
                                                   id="mise_avant_<?= $fid ?>" value="1"
                                                   <?= (int)$f['mis_en_avant'] === 1 ? 'checked' : '' ?>>
                                            <label class="form-check-label small fw-semibold" for="mise_avant_<?= $fid ?>" style="color: #0A2540;">
                                                <i class="fas fa-star" style="color: #D4AF37;"></i> Mettre en avant
                                            </label>
                                        </div>

                                    </div>
                                    <div class="modal-footer border-top">
                                        <button type="button" class="btn rounded-pill fw-semibold" data-bs-dismiss="modal"
                                                style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none;">Annuler</button>
                                        <button type="submit" class="btn rounded-pill fw-semibold"
                                                style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none;">
                                            <i class="fas fa-save me-1"></i> Enregistrer
                                        </button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>

                <?php elseif ($active_tab === 'galerie'): ?>
                    <!-- ===== GALERIE « Notre établissement en images » ===== -->
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 pb-3 mb-4 border-bottom">
                        <h5 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-images me-2" style="color: #D4AF37;"></i> Rubrique « Notre établissement en images »
                        </h5>
                        <button type="button" class="btn btn-sm rounded-pill fw-semibold"
                                data-bs-toggle="modal" data-bs-target="#modalAddGalerie"
                                style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 6px 16px;">
                            <i class="fas fa-plus me-1"></i> Ajouter une image
                        </button>
                    </div>

                    <div class="alert border-0 rounded-4 d-flex align-items-center mb-3"
                         style="background: #DBEAFE; color: #1E40AF; border-left: 4px solid #3B82F6 !important;">
                        <i class="fas fa-info-circle me-2"></i>
                        <span class="small fw-medium flex-grow-1">
                            Sélectionnez une image depuis votre ordinateur (JPG, PNG, GIF, WEBP, AVIF, SVG — max 5 Mo). Les fichiers sont enregistrés dans <code>uploads/galerie/</code>.
                        </span>
                    </div>

                    <?php if (empty($galerie_liste)): ?>
                        <div class="text-center py-5 text-secondary">
                            <i class="fas fa-images" style="font-size: 3rem; color: #CBD5E1;"></i>
                            <p class="mt-3 mb-0">Aucune image dans la galerie.</p>
                        </div>
                    <?php else: ?>
                        <div class="row g-3">
                            <?php foreach ($galerie_liste as $g): ?>
                            <div class="col-6 col-md-4 col-lg-3">
                                <div class="card border-0 rounded-4 shadow-sm h-100 overflow-hidden">
                                    <img src="<?= esc($g['image']) ?>"
                                         alt="<?= esc($g['titre']) ?>"
                                         class="card-img-top w-100"
                                         style="height: 150px; object-fit: cover; background: #E2E8F0;"
                                         onerror="this.onerror=null;this.src='data:image/svg+xml;utf8,<svg xmlns=%22http://www.w3.org/2000/svg%22 width=%22200%22 height=%22150%22><rect width=%22200%22 height=%22150%22 fill=%22%23E2E8F0%22/><text x=%2250%25%22 y=%2250%25%22 text-anchor=%22middle%22 fill=%22%2394A3B8%22 font-size=%2213%22 dy=%22.3em%22>Image introuvable</text></svg>'">
                                    <div class="card-body p-2">
                                        <div class="fw-semibold small mb-1 text-truncate" style="color: #0A2540;">
                                            <?= esc(($g['titre'] ?? '') !== '' ? $g['titre'] : 'Sans titre') ?>
                                        </div>
                                        <small class="text-secondary d-block mb-2">Ordre : <?= (int)$g['ordre'] ?></small>
                                        <div class="d-flex gap-1">
                                            <button type="button" class="btn btn-sm rounded-pill flex-grow-1 fw-semibold"
                                                    data-bs-toggle="modal" data-bs-target="#modalEditGalerie<?= (int)$g['id'] ?>"
                                                    style="background: rgba(59, 130, 246, 0.1); color: #2563EB; border: none; font-size: 0.7rem;">
                                                <i class="fas fa-edit"></i>
                                            </button>
                                            <form method="POST" onsubmit="return confirm('Supprimer cette image ?')">
                                                <input type="hidden" name="action" value="delete_galerie">
                                                <input type="hidden" name="id_image" value="<?= (int)$g['id'] ?>">
                                                <?= prm_csrf() ?>
                                                <button type="submit" class="btn btn-sm rounded-pill fw-semibold"
                                                        style="background: rgba(220, 38, 38, 0.1); color: #DC2626; border: none; font-size: 0.7rem;">
                                                    <i class="fas fa-trash"></i>
                                                </button>
                                            </form>
                                        </div>
                                    </div>
                                </div>
                            </div><!-- /col -->
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <!-- ===== MODALS GALERIE (ajout + édition) : hors de la grille ===== -->
                    <?php
                    $nouvelle_image = ['id' => 0, 'titre' => '', 'image' => '', 'ordre' => $prochain_ordre_galerie];
                    foreach (array_merge([$nouvelle_image], $galerie_liste) as $g):
                        $gid = (int)$g['id'];
                        $est_nouveau = ($gid === 0);
                        $modal_id = $est_nouveau ? 'modalAddGalerie' : 'modalEditGalerie' . $gid;
                    ?>
                    <div class="modal fade" id="<?= $modal_id ?>" tabindex="-1" aria-hidden="true">
                        <div class="modal-dialog modal-dialog-centered">
                            <div class="modal-content border-0 rounded-4 shadow">
                                <form method="POST" action="?tab=galerie" enctype="multipart/form-data">
                                    <input type="hidden" name="action" value="<?= $est_nouveau ? 'add_galerie' : 'edit_galerie' ?>">
                                    <?php if (!$est_nouveau): ?>
                                        <input type="hidden" name="id_image" value="<?= $gid ?>">
                                    <?php endif; ?>
                                    <?= prm_csrf() ?>
                                    <div class="modal-header border-bottom">
                                        <h6 class="modal-title fw-bold" style="color: #0A2540;">
                                            <i class="fas <?= $est_nouveau ? 'fa-plus' : 'fa-edit' ?> me-1" style="color: #D4AF37;"></i>
                                            <?= $est_nouveau ? 'Ajouter une image' : "Modifier l'image" ?>
                                        </h6>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                    </div>
                                    <div class="modal-body">
                                        <div class="mb-3">
                                            <label class="form-label fw-semibold small text-uppercase" style="color: #1E3A8A;">Titre (optionnel)</label>
                                            <input type="text" name="titre_image" class="form-control rounded-3 border-0 shadow-sm"
                                                   value="<?= esc($g['titre']) ?>"
                                                   placeholder="Ex: Bibliothèque"
                                                   style="padding: 10px 14px; background: #F8FAFC;">
                                        </div>
                                        
                                        <div class="mb-3">
                                            <label class="form-label fw-semibold small text-uppercase" style="color: #1E3A8A;">
                                                Image <?= $est_nouveau ? '*' : '(laisser vide pour conserver)' ?>
                                            </label>
                                            <input type="file" name="image_fichier" accept="image/*"
                                                   class="form-control rounded-3 border-0 shadow-sm"
                                                   <?= $est_nouveau ? 'required' : '' ?>
                                                   style="padding: 10px 14px; background: #F8FAFC;"
                                                   onchange="previewImage(this, 'preview_<?= $modal_id ?>')">
                                            <small class="text-secondary">Formats : JPG, PNG, GIF, WEBP, AVIF, SVG — Max 5 Mo</small>
                                            
                                            <?php if (!$est_nouveau && !empty($g['image'])): ?>
                                                <div class="mt-2">
                                                    <small class="text-secondary d-block mb-1">Image actuelle :</small>
                                                    <img src="<?= esc($g['image']) ?>" 
                                                         alt="Image actuelle"
                                                         style="max-height: 100px; border-radius: 8px; border: 1px solid #E2E8F0;">
                                                </div>
                                            <?php endif; ?>
                                            
                                            <div id="preview_<?= $modal_id ?>" class="mt-2"></div>
                                        </div>
                                        
                                        <div class="mb-3">
                                            <label class="form-label fw-semibold small text-uppercase" style="color: #1E3A8A;">Ordre d'affichage</label>
                                            <input type="number" name="ordre_image" class="form-control rounded-3 border-0 shadow-sm"
                                                   value="<?= (int)$g['ordre'] ?>"
                                                   style="padding: 10px 14px; background: #F8FAFC;">
                                        </div>
                                    </div>
                                    <div class="modal-footer border-top">
                                        <button type="button" class="btn rounded-pill fw-semibold" data-bs-dismiss="modal"
                                                style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none;">Annuler</button>
                                        <button type="submit" class="btn rounded-pill fw-semibold"
                                                style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none;">
                                            <i class="fas fa-save me-1"></i> Enregistrer
                                        </button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>

                <?php elseif ($active_tab === 'application'): ?>
                    <!-- ===== APPLICATION ===== -->
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 pb-3 mb-4 border-bottom">
                        <h5 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-code me-2" style="color: #D4AF37;"></i> Informations de l'application
                        </h5>
                        <span class="badge rounded-pill fw-semibold"
                              style="background: rgba(30, 58, 138, 0.1); color: #1E3A8A; padding: 6px 14px;">
                            Version <?= esc($app['version'] ?? '1.0.0') ?>
                        </span>
                    </div>

                    <div class="row g-4">
                        <div class="col-md-6">
                            <div class="card border-0 rounded-4 shadow-sm h-100" style="background: #F8FAFC;">
                                <div class="card-body p-4">
                                    <div class="d-flex align-items-center gap-3 mb-3">
                                        <div class="d-flex align-items-center justify-content-center rounded-3"
                                             style="width: 48px; height: 48px; background: #0A2540; color: white; font-size: 1.5rem;">
                                            <i class="fas fa-cube"></i>
                                        </div>
                                        <div>
                                            <div class="fw-bold" style="font-size: 1.25rem; color: #0A2540;"><?= esc($app['nom_app'] ?? 'G-École') ?></div>
                                            <div class="text-secondary small">Version <?= esc($app['version'] ?? '1.0.0') ?></div>
                                        </div>
                                    </div>

                                    <div class="row g-2 mt-3">
                                        <div class="col-6">
                                            <div class="bg-white rounded-3 p-3 text-center border">
                                                <div class="fw-bold" style="color: #1E3A8A;">PHP <?= esc(PHP_VERSION) ?></div>
                                                <div class="text-secondary small">Version PHP</div>
                                            </div>
                                        </div>
                                        <div class="col-6">
                                            <div class="bg-white rounded-3 p-3 text-center border">
                                                <div class="fw-bold text-truncate" style="color: #1E3A8A;">MySQL <?= esc($version_mysql) ?></div>
                                                <div class="text-secondary small">Base de données</div>
                                            </div>
                                        </div>
                                    </div>

                                    <div class="mt-3 p-3 rounded-3" style="background: #EBF4FF; border-left: 4px solid #1E3A8A;">
                                        <div class="small">
                                            <i class="fas fa-info-circle" style="color: #1E3A8A;"></i>
                                            Application développée pour le Centre Scolaire Henri Asnath
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <div class="card border-0 rounded-4 shadow-sm h-100" style="background: #F8FAFC;">
                                <div class="card-body p-4">
                                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                                        <i class="fas fa-shield-alt me-1" style="color: #1E3A8A;"></i> Sécurité
                                    </h6>
                                    <div class="d-flex flex-column gap-2">
                                        <div class="d-flex justify-content-between py-2 border-bottom">
                                            <span class="small">Session active</span>
                                            <span class="small fw-semibold" style="color: #16A34A;"><i class="fas fa-check-circle"></i> OK</span>
                                        </div>
                                        <div class="d-flex justify-content-between py-2 border-bottom">
                                            <span class="small">Base de données</span>
                                            <span class="small fw-semibold" style="color: #16A34A;"><i class="fas fa-check-circle"></i> Connectée</span>
                                        </div>
                                        <div class="d-flex justify-content-between py-2">
                                            <span class="small">Mode maintenance</span>
                                            <span class="small fw-semibold" style="color: <?= !empty($app['maintenance']) ? '#DC2626' : '#16A34A' ?>;">
                                                <?= !empty($app['maintenance'])
                                                    ? '<i class="fas fa-exclamation-triangle"></i> Activé'
                                                    : '<i class="fas fa-check-circle"></i> Désactivé' ?>
                                            </span>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

                </div>
            </div>

            <!-- ===== FOOTER ===== -->
            <div class="text-center text-secondary py-4 mt-4 border-top">
                <small><i class="fas fa-cog me-1"></i> Paramètres · <?= date('Y') ?> · Centre Scolaire Henri Asnath</small>
            </div>

        </div>
    </main>
</div>

<!-- ===== BOOTSTRAP JS ===== -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<!-- ===== PRÉVISUALISATION DES IMAGES ===== -->
<script>
function previewImage(input, previewId) {
    const preview = document.getElementById(previewId);
    preview.innerHTML = '';
    if (input.files && input.files[0]) {
        const reader = new FileReader();
        reader.onload = function(e) {
            const img = document.createElement('img');
            img.src = e.target.result;
            img.style.maxHeight = '120px';
            img.style.borderRadius = '8px';
            img.style.border = '1px solid #E2E8F0';
            preview.appendChild(img);
        };
        reader.readAsDataURL(input.files[0]);
    }
}
</script>

</body>
</html>