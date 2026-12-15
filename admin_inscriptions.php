<?php
// admin_inscriptions.php - Gestion des inscriptions (avec Cantine optionnelle)
session_start();

if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';
require_once 'get_dashboard_url.php';

// ===== TOKEN CSRF =====
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_token'];

// ===== DÉTERMINER LE TYPE ET LE RÔLE DE L'UTILISATEUR =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$user_id = (int)($_SESSION['user_id'] ?? 0);
$user = [];

if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("SELECT u.*, r.nom_role, r.id_role FROM utilisateurs u LEFT JOIN roles r ON r.id_role = u.id_role WHERE u.id_utilisateur = ? LIMIT 1");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
} elseif ($type_utilisateur === 'personnel') {
    $stmt = $pdo->prepare("SELECT p.*, r.nom_role, r.id_role FROM personnel_administratif p LEFT JOIN roles r ON r.id_role = p.id_role WHERE p.id_personnel = ? AND p.actif = 1 LIMIT 1");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
}

$role_nom = $user['nom_role'] ?? 'UTILISATEUR';
$_SESSION['role_nom'] = $role_nom;

$dashboard_url = getDashboardUrl($role_nom, $type_utilisateur);

// Détection clé primaire eleves
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM eleves LIKE 'id_eleve'");
    $primary_key = $stmt->rowCount() > 0 ? 'id_eleve' : 'id';
} catch (PDOException $e) {
    $primary_key = 'id';
}

// ---------- Fonctions utilitaires ----------
function classLabel(?array $c): string {
    if (!$c) return '-';
    return $c['libelle'] ?? '-';
}

function anneeLabel(?array $a): string {
    return $a ? ($a['libelle'] ?? ('N°' . $a['id_annee'])) : '-';
}

function generateNumeroRecu(PDO $pdo): string {
    do {
        $num = 'REC-' . date('Y') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM paiements WHERE numero_recu = ?");
        $stmt->execute([$num]);
        $exists = (int)$stmt->fetchColumn() > 0;
    } while ($exists);
    return $num;
}

function generateMatriculeEleve(PDO $pdo): string {
    do {
        $matricule = 'ELV-' . date('Y') . '-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM eleves WHERE matricule = ?");
        $stmt->execute([$matricule]);
        $exists = (int)$stmt->fetchColumn() > 0;
    } while ($exists);
    return $matricule;
}

function getOrCreateTypeFraisInscription(PDO $pdo, int $annee_id): int {
    $libelle = "Frais d'inscription";
    $stmt = $pdo->prepare("SELECT id_type_frais FROM types_frais WHERE libelle = ? AND id_annee = ? LIMIT 1");
    $stmt->execute([$libelle, $annee_id]);
    $id = $stmt->fetchColumn();
    if ($id) return (int)$id;

    $stmt = $pdo->prepare("INSERT INTO types_frais (libelle, montant, id_annee, id_classe, id_niveau, obligatoire) VALUES (?, 0, ?, NULL, NULL, 1)");
    $stmt->execute([$libelle, $annee_id]);
    return (int)$pdo->lastInsertId();
}

function getOrCreateTypeFraisJuin(PDO $pdo, int $annee_id, int $classe_id = 0, int $niveau_id = 0): int {
    $stmt = $pdo->prepare("SELECT id_type_frais FROM types_frais WHERE id_annee = ? AND LOWER(libelle) LIKE '%juin%' ORDER BY id_type_frais ASC LIMIT 1");
    $stmt->execute([$annee_id]);
    $id = $stmt->fetchColumn();
    if ($id) return (int)$id;

    $stmt = $pdo->prepare("INSERT INTO types_frais (libelle, montant, id_annee, id_classe, id_niveau, obligatoire) VALUES (?, 0, ?, NULL, NULL, 0)");
    $stmt->execute(['Frais scolaire - Juin', $annee_id]);
    return (int)$pdo->lastInsertId();
}

function enregistrerPaiementJuin(PDO $pdo, int $id_eleve, int $annee_id, float $montant, int $caisse_id, int $user_id, ?int $user_role_id, int $classe_id = 0): string {
    global $annees_map;

    if ($montant <= 0) {
        throw new RuntimeException('Le montant du paiement de juin doit être supérieur à 0.');
    }
    if ($caisse_id <= 0) {
        throw new RuntimeException('La caisse est obligatoire pour le paiement de juin.');
    }

    $niveau_id = getNiveauIdFromClasse($pdo, $classe_id);
    $id_type_frais_juin = getOrCreateTypeFraisJuin($pdo, $annee_id, $classe_id, $niveau_id);
    $numero_recu = generateNumeroRecu($pdo);

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM paiements WHERE id_eleve = ? AND id_type_frais = ? AND YEAR(date_paiement) = YEAR(CURDATE()) AND LOWER(motif) LIKE '%juin%'");
    $stmt->execute([$id_eleve, $id_type_frais_juin]);
    if ((int)$stmt->fetchColumn() > 0) {
        throw new RuntimeException('Le paiement de juin existe déjà pour cet élève.');
    }

    $motif = 'Paiement du mois de juin - ' . anneeLabel($annees_map[$annee_id] ?? null);

    try {
        $hasMois = (bool)$pdo->query("SHOW COLUMNS FROM paiements LIKE 'mois'")->fetchColumn();
    } catch (Throwable $e) {
        $hasMois = false;
    }

    if ($hasMois) {
        $sql = "INSERT INTO paiements
            (numero_recu, id_eleve, id_type_frais, montant_paye, montant_total, date_paiement, reference_paiement, motif, statut, mode_paiement, recu_par, remise, id_caisse, reste, id_roles, mois)
            VALUES (?, ?, ?, ?, ?, NOW(), NULL, ?, 'valide', 'ESPECES', ?, 0, ?, 0, ?, 6)";
        $params = [$numero_recu, $id_eleve, $id_type_frais_juin, $montant, $montant, $motif, $user_id, $caisse_id, $user_role_id];
    } else {
        $sql = "INSERT INTO paiements
            (numero_recu, id_eleve, id_type_frais, montant_paye, montant_total, date_paiement, reference_paiement, motif, statut, mode_paiement, recu_par, remise, id_caisse, reste, id_roles)
            VALUES (?, ?, ?, ?, ?, NOW(), NULL, ?, 'valide', 'ESPECES', ?, 0, ?, 0, ?)";
        $params = [$numero_recu, $id_eleve, $id_type_frais_juin, $montant, $montant, $motif, $user_id, $caisse_id, $user_role_id];
    }

    $pdo->prepare($sql)->execute($params);
    $pdo->prepare("UPDATE caisses SET solde_actuel = solde_actuel + ? WHERE id_caisse = ?")->execute([$montant, $caisse_id]);

    return $numero_recu;
}

function getNiveauIdFromClasse(PDO $pdo, int $classe_id): int {
    if ($classe_id <= 0) return 0;
    try {
        $stmt = $pdo->prepare("SELECT id_niveau FROM classes WHERE id_classe = ? LIMIT 1");
        $stmt->execute([$classe_id]);
        $nid = $stmt->fetchColumn();
        return $nid ? (int)$nid : 0;
    } catch (PDOException $e) {
        return 0;
    }
}

function findTypeFraisByKeyword(PDO $pdo, int $annee_id, array $keywords, int $classe_id = 0, int $niveau_id = 0): ?array {
    if (empty($keywords) || $annee_id <= 0) return null;
    
    if ($niveau_id <= 0 && $classe_id > 0) {
        $niveau_id = getNiveauIdFromClasse($pdo, $classe_id);
    }
    
    $conditions = [];
    $params = [$annee_id];
    foreach ($keywords as $kw) {
        $conditions[] = "libelle LIKE ?";
        $params[] = '%' . $kw . '%';
    }
    
    $sql = "SELECT * FROM types_frais 
            WHERE id_annee = ? 
              AND (" . implode(' OR ', $conditions) . ")
            ORDER BY 
                CASE 
                    WHEN id_classe = ? AND id_classe > 0 THEN 1
                    WHEN id_niveau = ? AND id_niveau > 0 AND (id_classe IS NULL OR id_classe = 0) THEN 2
                    WHEN (id_classe IS NULL OR id_classe = 0) AND (id_niveau IS NULL OR id_niveau = 0) THEN 3
                    ELSE 4
                END ASC,
                id_type_frais ASC
            LIMIT 1";
    $params[] = $classe_id;
    $params[] = $niveau_id;
    
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (PDOException $e) {
        return null;
    }
}

// ---------- Chargement des tables liées ----------
$classes = [];
try {
    $stmt = $pdo->query("SELECT c.*, n.libelle as niveau_libelle FROM classes c LEFT JOIN niveaux n ON n.id_niveau = c.id_niveau ORDER BY c.libelle");
    $classes = $stmt->fetchAll();
} catch (PDOException $e) {
    $classes = [];
}

$classes_map = [];
foreach ($classes as $c) $classes_map[$c['id_classe']] = $c;

$niveaux = [];
try {
    $niveaux = $pdo->query("SELECT * FROM niveaux ORDER BY libelle")->fetchAll();
} catch (PDOException $e) {
    $niveaux = [];
}

$annees = [];
try {
    $stmt = $pdo->query("SELECT * FROM annees_scolaires ORDER BY id_annee DESC");
    $annees = $stmt->fetchAll();
} catch (PDOException $e) {
    $annees = [];
}

$annees_map = [];
foreach ($annees as $a) $annees_map[$a['id_annee']] = $a;

$default_annee_id = null;
foreach ($annees as $a) {
    if (($a['active'] ?? 0) == 1) { 
        $default_annee_id = $a['id_annee']; 
        break; 
    }
}
if ($default_annee_id === null && !empty($annees)) $default_annee_id = $annees[0]['id_annee'];

$caisses = [];
try {
    $stmt = $pdo->query("SELECT * FROM caisses WHERE actif = 1 ORDER BY nom");
    $caisses = $stmt->fetchAll();
} catch (PDOException $e) {
    $caisses = [];
}

$familles = [];
try {
    $stmt = $pdo->query("SELECT DISTINCT famille FROM eleves WHERE famille IS NOT NULL AND famille != '' ORDER BY famille");
    $familles_raw = $stmt->fetchAll(PDO::FETCH_COLUMN);
    foreach ($familles_raw as $f) {
        $familles[] = ['nom_famille' => $f];
    }
} catch (PDOException $e) {
    $familles = [];
}

$inscr_counts = [];
try {
    $stmt = $pdo->query("SELECT id_classe, id_annee, COUNT(*) AS nb FROM inscriptions GROUP BY id_classe, id_annee");
    foreach ($stmt->fetchAll() as $r) {
        $inscr_counts[(int)$r['id_annee']][(int)$r['id_classe']] = (int)$r['nb'];
    }
} catch (PDOException $e) { 
    $inscr_counts = []; 
}

$classes_js = [];
foreach ($classes as $c) {
    $classes_js[$c['id_classe']] = [
        'capacite'  => (int)($c['capacite'] ?? 0),
        'frais'     => (float)($c['frais_scolaire'] ?? 0),
        'nom'       => classLabel($c),
        'niveau'    => $c['niveau_libelle'] ?? $c['libelle_niveau'] ?? '',
        'niveau_id' => (int)($c['id_niveau'] ?? 0),
        'classe_id' => (int)$c['id_classe']
    ];
}
$classes_json = json_encode($classes_js);
$counts_json  = json_encode($inscr_counts);

$eleves_json = [];
try {
    $eleves = $pdo->query("SELECT $primary_key AS id_eleve, nom, prenom, matricule, famille, id_classe, photo, statut FROM eleves ORDER BY nom, prenom")->fetchAll();
    foreach ($eleves as $e) {
        $eleves_json[] = [
            'id' => (int)$e['id_eleve'],
            'nom' => $e['nom'],
            'prenom' => $e['prenom'],
            'matricule' => $e['matricule'],
            'famille' => $e['famille'] ?? '',
            'classe' => (int)($e['id_classe'] ?? 0),
            'photo' => $e['photo'] ?? '',
            'statut' => $e['statut'] ?? 'ACTIF'
        ];
    }
} catch (PDOException $e) {
    $eleves_json = [];
}
$eleves_json = json_encode($eleves_json);

$can_add = !empty($classes) && !empty($annees);

// =========================================================
// TYPES DE FRAIS : CANTINE (optionnelle) uniquement
// =========================================================
$types_frais_cantine_js = [];
try {
    $stmt = $pdo->query("SELECT * FROM types_frais 
                         WHERE libelle LIKE '%cantine%' 
                            OR libelle LIKE '%restauration%' 
                            OR libelle LIKE '%repas%'
                         ORDER BY id_type_frais ASC");
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $tf) {
        $types_frais_cantine_js[] = [
            'id'        => (int)$tf['id_type_frais'],
            'libelle'   => $tf['libelle'],
            'montant'   => (float)($tf['montant'] ?? 0),
            'id_annee'  => (int)($tf['id_annee'] ?? 0),
            'id_classe' => (int)($tf['id_classe'] ?? 0),
            'id_niveau' => (int)($tf['id_niveau'] ?? 0),
        ];
    }
} catch (PDOException $e) {}

$types_frais_cantine_json = json_encode($types_frais_cantine_js);

// =========================================================
// UPLOAD PHOTO
// =========================================================
function uploadPhoto(array $file): ?string {
    if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) return null;
    
    $dossier = 'uploads/eleves/';
    if (!is_dir($dossier)) mkdir($dossier, 0777, true);
    
    $allowed = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
    $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($extension, $allowed)) return null;

    $infos_image = @getimagesize($file['tmp_name']);
    if ($infos_image === false) return null;

    $nom_fichier = 'eleve_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $extension;
    $chemin = $dossier . $nom_fichier;
    
    if (move_uploaded_file($file['tmp_name'], $chemin)) return $chemin;
    return null;
}

function uploadPhotoEnfant(array $files, int $index): ?string {
    if (!isset($files['name'][$index]['photo'])) return null;
    $file = [
        'name'     => $files['name'][$index]['photo'] ?? '',
        'type'     => $files['type'][$index]['photo'] ?? '',
        'tmp_name' => $files['tmp_name'][$index]['photo'] ?? '',
        'error'    => $files['error'][$index]['photo'] ?? UPLOAD_ERR_NO_FILE,
        'size'     => $files['size'][$index]['photo'] ?? 0
    ];
    return uploadPhoto($file);
}

// =========================================================
// TRAITEMENT DU FORMULAIRE
// =========================================================
$success = null;
$error = null;
$info = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        die('Erreur de sécurité : token CSRF invalide.');
    }

    $edit_id = (int)($_POST['edit_id'] ?? 0);
    $classe_id = (int)($_POST['classe_id'] ?? 0);
    $annee_id = (int)($_POST['annee_scolaire_id'] ?? 0);
    $date_inscription = !empty($_POST['date_inscription']) ? $_POST['date_inscription'] : date('Y-m-d');

    $type_demande = $_POST['type_inscription'] ?? 'inscription';
    $type_demande = in_array($type_demande, ['inscription', 'reinscription'], true) ? $type_demande : 'inscription';

    $statut_demande = $_POST['statut'] ?? 'en_attente';
    $statut_demande = in_array($statut_demande, ['en_attente', 'partielle', 'payee'], true) ? $statut_demande : 'en_attente';

    $mode_familial = isset($_POST['mode_familial']) && $_POST['mode_familial'] === '1' && $edit_id === 0;
    $famille_nom = trim($_POST['famille_nom'] ?? '');

    $eleve_nom = trim($_POST['eleve_nom'] ?? '');
    $eleve_prenom = trim($_POST['eleve_prenom'] ?? '');
    $eleve_matricule = trim($_POST['eleve_matricule'] ?? '');
    $photo_actuelle = trim($_POST['photo_existante'] ?? '');

    $photo_upload = uploadPhoto($_FILES['photo'] ?? []);
    $photo_eleve = $photo_upload ?: $photo_actuelle;

    $maladie_chronique = isset($_POST['maladie_chronique']) ? 1 : 0;
    $description_maladie = trim($_POST['description_maladie'] ?? '');
    $allergies = isset($_POST['allergies']) ? 1 : 0;
    $description_allergies = trim($_POST['description_allergies'] ?? '');

    $parent_nom = trim($_POST['parent_nom'] ?? '');
    $parent_prenom = trim($_POST['parent_prenom'] ?? '');
    $parent_telephone = trim($_POST['parent_telephone'] ?? '');
    $parent_email = trim($_POST['parent_email'] ?? '');
    $parent_adresse = trim($_POST['parent_adresse'] ?? '');
    $parent_profession = trim($_POST['parent_profession'] ?? '');

    $encaisser = isset($_POST['encaisser']) && $_POST['encaisser'] === '1' && $edit_id === 0;
    $caisse_id = !empty($_POST['caisse_id']) ? (int)$_POST['caisse_id'] : 0;
    $montant_juin = (float)str_replace(',', '.', $_POST['montant_juin'] ?? '0');

    $errors = [];

    if ($annee_id <= 0 || !isset($annees_map[$annee_id])) {
        $errors[] = "Veuillez sélectionner une année scolaire valide.";
    }

    if ($edit_id === 0 && $annee_id > 0 && isset($annees_map[$annee_id]) && (int)($annees_map[$annee_id]['active'] ?? 0) !== 1) {
        $errors[] = "L'année scolaire " . anneeLabel($annees_map[$annee_id]) . " n'est pas active.";
    }

    $needs_caisse = ($edit_id === 0 && $montant_juin > 0) || $encaisser;
    if ($needs_caisse) {
        if ($caisse_id <= 0) {
            $errors[] = "Sélectionnez une caisse pour enregistrer le paiement.";
        } else {
            $stmt = $pdo->prepare("SELECT id_caisse FROM caisses WHERE id_caisse = ? AND actif = 1 LIMIT 1");
            $stmt->execute([$caisse_id]);
            if (!$stmt->fetchColumn()) {
                $errors[] = "La caisse sélectionnée n'est pas disponible.";
            }
        }
    }

    if ($mode_familial) {
        if ($famille_nom === '') $errors[] = "Veuillez saisir le nom de la famille.";
        
        $enfants_data = $_POST['famille_enfant'] ?? [];
        if (!is_array($enfants_data) || empty($enfants_data)) {
            $errors[] = "Ajoutez au moins un enfant.";
        } else {
            foreach ($enfants_data as $index => $enfant) {
                if (!is_array($enfant)) continue;
                if (trim($enfant['nom'] ?? '') === '' || trim($enfant['prenom'] ?? '') === '')
                    $errors[] = "Le nom et le prénom sont obligatoires pour l'enfant " . ($index + 1) . ".";
                if (trim($enfant['date_naissance'] ?? '') === '')
                    $errors[] = "La date de naissance est obligatoire pour l'enfant " . ($index + 1) . ".";
                if (empty($enfant['classe_id']))
                    $errors[] = "La classe est obligatoire pour l'enfant " . ($index + 1) . ".";
                $m = (float)str_replace(',', '.', $enfant['montant'] ?? '0');
                if ($m <= 0) $errors[] = "Le montant d'inscription est obligatoire pour l'enfant " . ($index + 1) . ".";
            }
        }
    } else {
        if ($eleve_nom === '' || $eleve_prenom === '') $errors[] = "Veuillez saisir le nom et le prénom de l'élève.";
        if ($parent_nom === '' && $parent_prenom === '') $errors[] = "Veuillez saisir au moins le nom ou le prénom du parent/tuteur.";
        if ($classe_id <= 0) $errors[] = "Veuillez sélectionner une classe.";
    }

    if (empty($errors)) {
        try {
            $pdo->beginTransaction();

            if ($mode_familial) {
                $lignes = $_POST['famille_enfant'] ?? [];
                $inscriptions_ajoutees = 0;
                $montant_total_famille = 0;
                $details_erreurs = [];
                $classes_reservees = [];

                foreach ($lignes as $index => $ligne) {
                    if (!is_array($ligne)) continue;
                    $montant_enfant = (float)str_replace(',', '.', $ligne['montant'] ?? '0');
                    if ($montant_enfant <= 0) {
                        $details_erreurs[] = "Enfant " . ($index + 1) . " : montant invalide.";
                        continue;
                    }

                    $enfant = [
                        'nom' => trim($ligne['nom'] ?? ''),
                        'prenom' => trim($ligne['prenom'] ?? ''),
                        'matricule' => trim($ligne['matricule'] ?? ''),
                        'date_naissance' => trim($ligne['date_naissance'] ?? ''),
                        'sexe' => $ligne['sexe'] ?? 'M',
                        'lieu_naissance' => trim($ligne['lieu_naissance'] ?? ''),
                        'maladie_chronique' => isset($ligne['maladie_chronique']) ? 1 : 0,
                        'description_maladie' => trim($ligne['description_maladie'] ?? ''),
                        'allergies' => isset($ligne['allergies']) ? 1 : 0,
                        'description_allergies' => trim($ligne['description_allergies'] ?? '')
                    ];
                    
                    if ($enfant['nom'] === '' || $enfant['prenom'] === '' || $enfant['date_naissance'] === '') {
                        $details_erreurs[] = "Enfant " . ($index + 1) . " : informations incomplètes.";
                        continue;
                    }

                    $classe_enfant = (int)($ligne['classe_id'] ?? 0);
                    if ($classe_enfant <= 0 || !isset($classes_map[$classe_enfant])) {
                        $details_erreurs[] = $enfant['prenom'] . ' ' . $enfant['nom'] . ' : classe invalide.';
                        continue;
                    }

                    $niveau_enfant = getNiveauIdFromClasse($pdo, $classe_enfant);

                    $cap = (int)($classes_map[$classe_enfant]['capacite'] ?? 0);
                    if ($cap > 0) {
                        if (!isset($classes_reservees[$classe_enfant])) {
                            $stmt = $pdo->prepare("SELECT COUNT(*) FROM inscriptions WHERE id_classe = ? AND id_annee = ?");
                            $stmt->execute([$classe_enfant, $annee_id]);
                            $classes_reservees[$classe_enfant] = (int)$stmt->fetchColumn();
                        }
                        if ($classes_reservees[$classe_enfant] >= $cap) {
                            $details_erreurs[] = $enfant['prenom'] . ' ' . $enfant['nom'] . ' : classe complète.';
                            continue;
                        }
                    }

                    $matricule = $enfant['matricule'] !== '' ? $enfant['matricule'] : generateMatriculeEleve($pdo);
                    
                    $stmt = $pdo->prepare("SELECT COUNT(*) FROM eleves WHERE matricule = ?");
                    $stmt->execute([$matricule]);
                    if ((int)$stmt->fetchColumn() > 0) {
                        $details_erreurs[] = $enfant['prenom'] . ' ' . $enfant['nom'] . ' : matricule déjà utilisé.';
                        continue;
                    }

                    $photo_enfant_upload = uploadPhotoEnfant($_FILES['famille_enfant'] ?? [], (int)$index);
                    $photo_enfant = $photo_enfant_upload ?: $photo_eleve;

                    $stmt = $pdo->prepare("INSERT INTO eleves 
                        (nom, prenom, matricule, date_naissance, sexe, lieu_naissance, famille, id_classe, statut, photo) 
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'ACTIF', ?)");
                    $stmt->execute([
                        $enfant['nom'], $enfant['prenom'], $matricule,
                        $enfant['date_naissance'], $enfant['sexe'], $enfant['lieu_naissance'],
                        $famille_nom, $classe_enfant, $photo_enfant
                    ]);
                    $id_eleve = (int)$pdo->lastInsertId();

                    $stmt = $pdo->prepare("INSERT INTO inscriptions
                        (id_eleve, id_classe, id_annee, type_inscription, date_inscription,
                         montant_inscription, remise, montant_net, statut, photo,
                         maladie_chronique, description_maladie, allergies, description_allergies)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'en_attente', ?, ?, ?, ?, ?)");
                    $stmt->execute([
                        $id_eleve, $classe_enfant, $annee_id, $type_demande, $date_inscription,
                        $montant_enfant, 0, $montant_enfant, $photo_enfant,
                        $enfant['maladie_chronique'], $enfant['description_maladie'],
                        $enfant['allergies'], $enfant['description_allergies']
                    ]);

                    $inscription_id = (int)$pdo->lastInsertId();
                    $inscriptions_ajoutees++;
                    $montant_total_famille += $montant_enfant;

                    if ($cap > 0) $classes_reservees[$classe_enfant]++;

                    $pdo->prepare("UPDATE eleves SET id_classe = ? WHERE $primary_key = ?")->execute([$classe_enfant, $id_eleve]);

                    $montant_juin_enfant = (float)str_replace(',', '.', $ligne['montant_juin'] ?? '0');
                    if ($montant_juin_enfant > 0) {
                        if ($caisse_id <= 0) {
                            throw new RuntimeException("La caisse est obligatoire pour enregistrer le paiement de juin de " . $enfant['prenom'] . ' ' . $enfant['nom'] . '.');
                        }
                        $user_role_id = isset($user['id_role']) ? (int)$user['id_role'] : null;
                        enregistrerPaiementJuin($pdo, $id_eleve, $annee_id, $montant_juin_enfant, $caisse_id, $user_id, $user_role_id, $classe_enfant);
                    }

                    if ($encaisser && $montant_enfant > 0) {
                        $nom_eleve_complet = trim($enfant['prenom'] . ' ' . $enfant['nom']);
                        $motif_paiement = "Frais d'inscription - " . anneeLabel($annees_map[$annee_id]) . " (" . $nom_eleve_complet . ")";
                        $numero_recu = generateNumeroRecu($pdo);
                        $user_role_id = isset($user['id_role']) ? (int)$user['id_role'] : null;
                        $id_type_frais_inscription = getOrCreateTypeFraisInscription($pdo, $annee_id);

                        $stmt = $pdo->prepare("INSERT INTO paiements
                            (numero_recu, id_eleve, id_type_frais, montant_paye, montant_total,
                             date_paiement, reference_paiement, motif, statut, mode_paiement,
                             recu_par, remise, id_caisse, reste, id_roles)
                            VALUES (?, ?, ?, ?, ?, NOW(), NULL, ?, 'valide', 'ESPECES', ?, ?, ?, 0, ?)");
                        $stmt->execute([
                            $numero_recu, $id_eleve, $id_type_frais_inscription,
                            $montant_enfant, $montant_enfant, $motif_paiement,
                            $user_id, 0, $caisse_id, $user_role_id
                        ]);
                        $pdo->prepare("UPDATE caisses SET solde_actuel = solde_actuel + ? WHERE id_caisse = ?")
                            ->execute([$montant_enfant, $caisse_id]);
                        $pdo->prepare("UPDATE inscriptions SET statut = 'payee' WHERE id_inscription = ?")
                            ->execute([$inscription_id]);

                        $souscrire_cantine_enfant = !empty($ligne['souscrire_cantine']);
                        $montant_cantine_enfant   = (float)str_replace(',', '.', $ligne['montant_cantine'] ?? '0');
                        $type_frais_cantine_id    = (int)($ligne['type_frais_cantine_id'] ?? 0);

                        if ($souscrire_cantine_enfant) {
                            if ($type_frais_cantine_id <= 0) {
                                $tf = findTypeFraisByKeyword($pdo, $annee_id, ['cantine','restauration','repas'], $classe_enfant, $niveau_enfant);
                                if ($tf) {
                                    $type_frais_cantine_id = (int)$tf['id_type_frais'];
                                    if ($montant_cantine_enfant <= 0) $montant_cantine_enfant = (float)$tf['montant'];
                                }
                            }
                            if ($montant_cantine_enfant > 0 && $type_frais_cantine_id > 0) {
                                $recu_c = generateNumeroRecu($pdo);
                                $motif_c = "Abonnement cantine - " . anneeLabel($annees_map[$annee_id]) . " (" . $nom_eleve_complet . ")";
                                $pdo->prepare("INSERT INTO paiements (numero_recu, id_eleve, id_type_frais, montant_paye, montant_total, date_paiement, motif, statut, mode_paiement, recu_par, remise, id_caisse, reste, id_roles) VALUES (?, ?, ?, ?, ?, NOW(), ?, 'valide', 'ESPECES', ?, 0, ?, 0, ?)")
                                    ->execute([$recu_c, $id_eleve, $type_frais_cantine_id, $montant_cantine_enfant, $montant_cantine_enfant, $motif_c, $user_id, $caisse_id, $user_role_id]);
                                $pdo->prepare("UPDATE caisses SET solde_actuel = solde_actuel + ? WHERE id_caisse = ?")
                                    ->execute([$montant_cantine_enfant, $caisse_id]);
                            }
                        }
                    }
                }

                if ($inscriptions_ajoutees === 0) {
                    throw new RuntimeException("Aucune inscription familiale n'a été enregistrée. " . implode(' ', $details_erreurs));
                }

                $success = "✅ " . $inscriptions_ajoutees . " inscription(s) familiale(s) enregistrée(s). Total : " . number_format($montant_total_famille, 0, ',', ' ') . " FCFA.";

            } else {
                $eleve_id_edit = 0;
                $id_parent_existant = null;
                if ($edit_id > 0) {
                    $stmt = $pdo->prepare("
                        SELECT i.id_eleve, e.id_parent
                        FROM inscriptions i
                        LEFT JOIN eleves e ON e.$primary_key = i.id_eleve
                        WHERE i.id_inscription = ?
                        LIMIT 1
                    ");
                    $stmt->execute([$edit_id]);
                    $row = $stmt->fetch(PDO::FETCH_ASSOC);
                    if ($row) {
                        $eleve_id_edit = (int)$row['id_eleve'];
                        $id_parent_existant = $row['id_parent'] ?? null;
                    }
                }

                $matricule = $eleve_matricule !== '' ? $eleve_matricule : generateMatriculeEleve($pdo);
                if ($eleve_id_edit > 0) {
                    $stmt = $pdo->prepare("SELECT COUNT(*) FROM eleves WHERE matricule = ? AND $primary_key != ?");
                    $stmt->execute([$matricule, $eleve_id_edit]);
                } else {
                    $stmt = $pdo->prepare("SELECT COUNT(*) FROM eleves WHERE matricule = ?");
                    $stmt->execute([$matricule]);
                }
                if ((int)$stmt->fetchColumn() > 0) {
                    throw new RuntimeException("Le matricule « $matricule » est déjà utilisé.");
                }

                $cap = (int)($classes_map[$classe_id]['capacite'] ?? 0);
                if ($cap > 0) {
                    if ($edit_id > 0) {
                        $stmt = $pdo->prepare("SELECT COUNT(*) FROM inscriptions WHERE id_classe = ? AND id_annee = ? AND id_inscription != ?");
                        $stmt->execute([$classe_id, $annee_id, $edit_id]);
                    } else {
                        $stmt = $pdo->prepare("SELECT COUNT(*) FROM inscriptions WHERE id_classe = ? AND id_annee = ?");
                        $stmt->execute([$classe_id, $annee_id]);
                    }
                    if ((int)$stmt->fetchColumn() >= $cap) {
                        throw new RuntimeException("La classe sélectionnée est complète.");
                    }
                }

                $id_parent = null;
                if ($parent_nom !== '' || $parent_prenom !== '' || $parent_telephone !== '' || $parent_email !== '') {
                    if ($id_parent_existant) {
                        $stmt = $pdo->prepare("UPDATE parents_tuteurs SET nom=?, prenom=?, telephone=?, email=?, adresse=?, profession=? WHERE id_parent=?");
                        $stmt->execute([$parent_nom, $parent_prenom, $parent_telephone, $parent_email, $parent_adresse, $parent_profession, $id_parent_existant]);
                        $id_parent = (int)$id_parent_existant;
                    } else {
                        $stmt = $pdo->prepare("INSERT INTO parents_tuteurs (nom, prenom, telephone, email, adresse, profession) VALUES (?, ?, ?, ?, ?, ?)");
                        $stmt->execute([$parent_nom, $parent_prenom, $parent_telephone, $parent_email, $parent_adresse, $parent_profession]);
                        $id_parent = (int)$pdo->lastInsertId();
                    }
                }

                $montant_inscription_val = (float)str_replace(',', '.', $_POST['montant_inscription'] ?? '0');
                $remise_val              = (float)str_replace(',', '.', $_POST['remise'] ?? '0');
                $montant_net             = max(0, $montant_inscription_val - $remise_val);

                if ($edit_id > 0 && $eleve_id_edit > 0) {
                    if ($id_parent) {
                        $stmt = $pdo->prepare("UPDATE eleves SET nom=?, prenom=?, matricule=?, photo=?, id_parent=?, id_classe=? WHERE $primary_key=?");
                        $stmt->execute([$eleve_nom, $eleve_prenom, $matricule, $photo_eleve, $id_parent, $classe_id, $eleve_id_edit]);
                    } else {
                        $stmt = $pdo->prepare("UPDATE eleves SET nom=?, prenom=?, matricule=?, photo=?, id_classe=? WHERE $primary_key=?");
                        $stmt->execute([$eleve_nom, $eleve_prenom, $matricule, $photo_eleve, $classe_id, $eleve_id_edit]);
                    }

                    $stmt = $pdo->prepare("UPDATE inscriptions SET id_classe=?, id_annee=?, type_inscription=?, date_inscription=?, montant_inscription=?, remise=?, montant_net=?, statut=?, photo=?, maladie_chronique=?, description_maladie=?, allergies=?, description_allergies=? WHERE id_inscription=?");
                    $stmt->execute([$classe_id, $annee_id, $type_demande, $date_inscription, $montant_inscription_val, $remise_val, $montant_net, $statut_demande, $photo_eleve, $maladie_chronique, $description_maladie, $allergies, $description_allergies, $edit_id]);

                    $success = "✅ Inscription modifiée avec succès.";

                } else {
                    if ($id_parent) {
                        $stmt = $pdo->prepare("INSERT INTO eleves (nom, prenom, matricule, famille, id_classe, statut, photo, id_parent) VALUES (?, ?, ?, ?, ?, 'ACTIF', ?, ?)");
                        $stmt->execute([$eleve_nom, $eleve_prenom, $matricule, $famille_nom, $classe_id, $photo_eleve, $id_parent]);
                    } else {
                        $stmt = $pdo->prepare("INSERT INTO eleves (nom, prenom, matricule, famille, id_classe, statut, photo) VALUES (?, ?, ?, ?, ?, 'ACTIF', ?)");
                        $stmt->execute([$eleve_nom, $eleve_prenom, $matricule, $famille_nom, $classe_id, $photo_eleve]);
                    }
                    $id_eleve = (int)$pdo->lastInsertId();

                    $stmt = $pdo->prepare("INSERT INTO inscriptions (id_eleve, id_classe, id_annee, type_inscription, date_inscription, montant_inscription, remise, montant_net, statut, photo, maladie_chronique, description_maladie, allergies, description_allergies) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $stmt->execute([$id_eleve, $classe_id, $annee_id, $type_demande, $date_inscription, $montant_inscription_val, $remise_val, $montant_net, $statut_demande, $photo_eleve, $maladie_chronique, $description_maladie, $allergies, $description_allergies]);

                    $inscription_id = (int)$pdo->lastInsertId();

                    if ($montant_juin > 0) {
                        if ($caisse_id <= 0) {
                            throw new RuntimeException('La caisse est obligatoire pour enregistrer le paiement de juin.');
                        }
                        $user_role_id = isset($user['id_role']) ? (int)$user['id_role'] : null;
                        enregistrerPaiementJuin($pdo, $id_eleve, $annee_id, $montant_juin, $caisse_id, $user_id, $user_role_id, $classe_id);
                    }

                    if ($encaisser && $montant_net > 0) {
                        $nom_eleve_complet = trim($eleve_prenom . ' ' . $eleve_nom);
                        $motif_paiement    = "Frais d'inscription - " . anneeLabel($annees_map[$annee_id]) . " (" . $nom_eleve_complet . ")";
                        $numero_recu       = generateNumeroRecu($pdo);
                        $user_role_id      = isset($user['id_role']) ? (int)$user['id_role'] : null;
                        $id_type_frais_inscription = getOrCreateTypeFraisInscription($pdo, $annee_id);

                        $stmt = $pdo->prepare("INSERT INTO paiements (numero_recu, id_eleve, id_type_frais, montant_paye, montant_total, date_paiement, reference_paiement, motif, statut, mode_paiement, recu_par, remise, id_caisse, reste, id_roles) VALUES (?, ?, ?, ?, ?, NOW(), NULL, ?, 'valide', 'ESPECES', ?, ?, ?, 0, ?)");
                        $stmt->execute([$numero_recu, $id_eleve, $id_type_frais_inscription, $montant_net, $montant_net, $motif_paiement, $user_id, $remise_val, $caisse_id, $user_role_id]);

                        $pdo->prepare("UPDATE caisses SET solde_actuel = solde_actuel + ? WHERE id_caisse = ?")->execute([$montant_net, $caisse_id]);
                        $pdo->prepare("UPDATE inscriptions SET statut = 'payee' WHERE id_inscription = ?")->execute([$inscription_id]);

                        $niveau_eleve = getNiveauIdFromClasse($pdo, $classe_id);
                        $souscrire_cantine = isset($_POST['souscrire_cantine']) && $_POST['souscrire_cantine'] === '1';
                        $montant_cantine_post = (float)str_replace(',', '.', $_POST['montant_cantine'] ?? '0');
                        $type_frais_cantine_id = (int)($_POST['type_frais_cantine_id'] ?? 0);

                        if ($souscrire_cantine) {
                            if ($type_frais_cantine_id <= 0) {
                                $tf = findTypeFraisByKeyword($pdo, $annee_id, ['cantine','restauration','repas'], $classe_id, $niveau_eleve);
                                if ($tf) {
                                    $type_frais_cantine_id = (int)$tf['id_type_frais'];
                                    if ($montant_cantine_post <= 0) $montant_cantine_post = (float)$tf['montant'];
                                }
                            }
                            if ($montant_cantine_post > 0 && $type_frais_cantine_id > 0) {
                                $numero_recu_cant = generateNumeroRecu($pdo);
                                $motif_cantine = "Abonnement cantine - " . anneeLabel($annees_map[$annee_id]) . " (" . $nom_eleve_complet . ")";
                                $stmt = $pdo->prepare("INSERT INTO paiements (numero_recu, id_eleve, id_type_frais, montant_paye, montant_total, date_paiement, reference_paiement, motif, statut, mode_paiement, recu_par, remise, id_caisse, reste, id_roles) VALUES (?, ?, ?, ?, ?, NOW(), NULL, ?, 'valide', 'ESPECES', ?, 0, ?, 0, ?)");
                                $stmt->execute([$numero_recu_cant, $id_eleve, $type_frais_cantine_id, $montant_cantine_post, $montant_cantine_post, $motif_cantine, $user_id, $caisse_id, $user_role_id]);
                                $pdo->prepare("UPDATE caisses SET solde_actuel = solde_actuel + ? WHERE id_caisse = ?")->execute([$montant_cantine_post, $caisse_id]);
                            }
                        }
                    }

                    $success = "✅ Inscription enregistrée avec succès.";
                }
            }

            $pdo->commit();

            $_SESSION['flash_message'] = $success ?? 'Opération réussie.';
            $_SESSION['flash_type'] = 'success';
            header('Location: admin_inscriptions.php');
            exit;

        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = "❌ " . $e->getMessage();
        }
    } else {
        $error = "⚠️ " . implode("<br>", $errors);
    }
}

if (isset($_SESSION['flash_message'])) {
    if ($_SESSION['flash_type'] === 'success') $success = $_SESSION['flash_message'];
    elseif ($_SESSION['flash_type'] === 'error') $error = $_SESSION['flash_message'];
    else $info = $_SESSION['flash_message'];
    unset($_SESSION['flash_message'], $_SESSION['flash_type']);
}

// ---------- ACTIONS GET ----------
if (isset($_GET['action']) && isset($_GET['id'])) {
    $id = (int)$_GET['id'];
    if ($_GET['action'] === 'delete') {
        if (!hash_equals($_SESSION['csrf_token'], $_GET['csrf_token'] ?? '')) die('Erreur de sécurité : token CSRF invalide.');
        $pdo->prepare("DELETE FROM inscriptions WHERE id_inscription = ?")->execute([$id]);
        $_SESSION['flash_message'] = "L'inscription a été supprimée.";
        $_SESSION['flash_type'] = 'info';
        header('Location: admin_inscriptions.php'); exit;
    }
}

$edit_inscription = null;
$open_modal_on_load = false;
if (isset($_GET['action']) && $_GET['action'] === 'edit' && isset($_GET['id'])) {
    $stmt = $pdo->prepare("
        SELECT i.*,
               e.nom AS nom_eleve, e.prenom AS prenom_eleve, e.matricule, e.photo AS photo_existante,
               e.id_parent, e.famille, e.date_naissance, e.sexe, e.lieu_naissance,
               pt.nom AS parent_nom, pt.prenom AS parent_prenom, pt.telephone AS parent_telephone,
               pt.email AS parent_email, pt.adresse AS parent_adresse, pt.profession AS parent_profession
        FROM inscriptions i
        LEFT JOIN eleves e ON e.$primary_key = i.id_eleve
        LEFT JOIN parents_tuteurs pt ON pt.id_parent = e.id_parent
        WHERE i.id_inscription = ?
    ");
    $stmt->execute([(int)$_GET['id']]);
    $edit_inscription = $stmt->fetch();
    if ($edit_inscription) $open_modal_on_load = true;
}

$search_term = trim($_GET['search'] ?? '');
$f_annee     = (int)($_GET['annee'] ?? 0);
$f_classe    = (int)($_GET['classe'] ?? 0);
$f_statut    = $_GET['statut'] ?? '';

$query = "SELECT i.*, e.nom, e.prenom, e.matricule, e.photo FROM inscriptions i LEFT JOIN eleves e ON e.$primary_key = i.id_eleve WHERE 1=1";
$params = [];
if ($search_term !== '') {
    $query .= " AND (e.nom LIKE ? OR e.prenom LIKE ? OR e.matricule LIKE ?)";
    array_push($params, "%$search_term%", "%$search_term%", "%$search_term%");
}
if ($f_annee > 0)  { $query .= " AND i.id_annee = ?";  $params[] = $f_annee; }
if ($f_classe > 0) { $query .= " AND i.id_classe = ?"; $params[] = $f_classe; }
if ($f_statut !== '') { $query .= " AND i.statut = ?"; $params[] = $f_statut; }
$query .= " ORDER BY i.id_inscription DESC";

$stmt = $pdo->prepare($query);
$stmt->execute($params);
$inscriptions = $stmt->fetchAll();

$nb_total     = (int)$pdo->query("SELECT COUNT(*) FROM inscriptions")->fetchColumn();
$nb_payee     = (int)$pdo->query("SELECT COUNT(*) FROM inscriptions WHERE statut = 'payee'")->fetchColumn();
$nb_attente   = (int)$pdo->query("SELECT COUNT(*) FROM inscriptions WHERE statut = 'en_attente'")->fetchColumn();
$nb_partielle = (int)$pdo->query("SELECT COUNT(*) FROM inscriptions WHERE statut = 'partielle'")->fetchColumn();
$total_encaisse = (float)$pdo->query("SELECT COALESCE(SUM(montant_net),0) FROM inscriptions WHERE statut = 'payee'")->fetchColumn();

?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestion des Inscriptions - CSHA</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        .fw-black { font-weight: 900 !important; }
        .min-w-0  { min-width: 0 !important; }
        @media (min-width: 992px) { main { margin-left: 260px !important; } }
        body { font-family: 'Inter', sans-serif; background: #F1F5F9; color: #1e293b; }

        /* Badges */
        .badge-type-insc { display: inline-block; padding: 4px 12px; border-radius: 50rem; font-size: 0.7rem; font-weight: 700; }
        .badge-type-insc.inscription { background: #DBEAFE; color: #1E40AF; }
        .badge-type-insc.reinscription { background: #EDE9FE; color: #5B21B6; }

        .badge-statut {
            display: inline-block; padding: 5px 14px; border-radius: 50rem;
            font-size: 0.72rem; font-weight: 700; text-transform: uppercase;
        }
        .badge-statut.en_attente { background: #FEF3C7; color: #92400E; }
        .badge-statut.partielle  { background: #DBEAFE; color: #1E40AF; }
        .badge-statut.payee      { background: #DCFCE7; color: #166534; }

        .badge-annee { display: inline-block; padding: 3px 10px; border-radius: 50rem; font-size: 0.7rem; font-weight: 600; background: #DBEAFE; color: #1E40AF; }
        .photo-mini { width: 40px; height: 40px; border-radius: 50%; object-fit: cover; border: 2px solid #E2E8F0; }

        /* Toggle famille */
        .family-toggle { margin-bottom: 20px; display: flex; align-items: center; gap: 10px; background: #F0F9FF; padding: 15px; border-radius: 12px; border: 1px dashed #3B82F6; cursor: pointer; }

        /* Cartes enfants familial */
        .family-child-row { background: white; border: 1px solid #E2E8F0; border-radius: 12px; padding: 15px; margin-bottom: 15px; }
        .family-child-row .child-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px; padding-bottom: 8px; border-bottom: 1px solid #E2E8F0; }
        .family-child-row .child-header .child-number { font-weight: 700; color: #0A2540; }
        .family-child-row .child-body { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 10px; }
        .family-child-row .child-body .double-width { grid-column: span 2; }
        .family-child-row .child-body .triple-width { grid-column: span 3; }
        .family-child-row .child-body label { font-size: 0.72rem; font-weight: 600; color: #1E3A8A; display: block; margin-bottom: 3px; }
        .family-child-row .child-body input, .family-child-row .child-body select { padding: 6px 10px; border: 2px solid #E2E8F0; border-radius: 6px; font-size: 0.8rem; width: 100%; }
        .family-child-row .child-body input:focus, .family-child-row .child-body select:focus { border-color: #3B82F6; outline: none; box-shadow: 0 0 0 3px rgba(59,130,246,.1); }
        .family-child-row .child-body input[disabled] { background: #F0F4F8; color: #1E3A8A; font-weight: 600; cursor: not-allowed; }
        .family-child-row .child-health { grid-column: span 3; background: #F0F4FF; padding: 10px; border-radius: 6px; margin-top: 10px; }
        .family-child-row .child-health .health-row { display: flex; gap: 20px; flex-wrap: wrap; align-items: center; }
        .family-child-row .child-health label { font-weight: 400; cursor: pointer; font-size: 0.8rem; }
        .family-child-row .child-health textarea { width: 100%; padding: 6px 10px; border: 2px solid #E2E8F0; border-radius: 6px; font-size: 0.75rem; margin-top: 5px; resize: vertical; min-height: 50px; }

        /* Bloc cantine */
        .cantine-block { background: linear-gradient(135deg, #FCE7F3, #FBCFE8); padding: 15px; border-radius: 10px; border-left: 5px solid #EC4899; }
        .cantine-block label { display: flex; align-items: center; gap: 8px; font-size: 0.85rem; font-weight: 800; color: #9D174D; }
        .cantine-badge { background: #EC4899; color: #fff; padding: 2px 10px; border-radius: 12px; font-size: 0.6rem; font-weight: 800; letter-spacing: 0.3px; }
        .cantine-checkbox-row { display: flex; align-items: center; gap: 8px; margin-top: 10px; }
        .cantine-checkbox-row input[type="checkbox"] { width: 18px; height: 18px; accent-color: #EC4899; }
        .cantine-fields { display: none; margin-top: 12px; }
        .cantine-input-wrap { display: flex; gap: 10px; align-items: center; }
        .cantine-input { flex: 1; padding: 10px 14px; border: 2px solid #EC4899; border-radius: 8px; font-weight: 800; color: #9D174D; font-size: 1rem; background: #fff; }
        .cantine-info { color: #9D174D; font-size: 0.7rem; margin-top: 6px; display: block; }
        .cantine-source-badge { display: none; padding: 2px 8px; border-radius: 10px; font-size: 0.6rem; font-weight: 700; text-transform: uppercase; }
        .cantine-source-badge.classe { background: #DBEAFE; color: #1E40AF; }
        .cantine-source-badge.niveau { background: #EDE9FE; color: #6D28D9; }
        .cantine-source-badge.generique { background: #F1F5F9; color: #475569; }

        /* Bloc juin */
        .juin-payment { background: linear-gradient(135deg,#FFF7ED,#FFEDD5); border: 2px solid #F59E0B; border-left: 6px solid #EA580C; border-radius: 10px; padding: 15px; margin: 15px 0; }
        .juin-payment h4 { margin: 0 0 8px; color: #9A3412; display: flex; align-items: center; gap: 8px; font-size: 1rem; font-weight: 700; }
        .juin-payment .juin-info { color: #9A3412; font-size: 0.75rem; margin-bottom: 10px; display: block; }
        .juin-input { width: 100%; padding: 10px 12px; border: 2px solid #F59E0B; border-radius: 8px; font-size: 1rem; font-weight: 700; background: #FFF; }
        .juin-input:focus { outline: none; border-color: #EA580C; box-shadow: 0 0 0 4px rgba(234,88,12,.1); }

        /* Net display */
        .net-display { background: #F0FDF4; border: 2px solid #BBF7D0; padding: 9px 12px; border-radius: 8px; font-weight: 700; color: #065F46; font-size: 1rem; }

        /* Info box */
        .info-box-bs { padding: 9px 12px; border-radius: 8px; font-size: 0.82rem; font-weight: 600; background: #DBEAFE; border: 1px solid #93C5FD; color: #1E3A8A; }

        /* Bloc paramètres généraux */
        .params-generaux-bs { background: #F0F9FF; border: 2px solid #93C5FD; border-radius: 10px; padding: 15px; margin-bottom: 15px; }

        /* Sous-section parent */
        .parent-section-bs { background: #F8FAFC; border: 1px solid #E2E8F0; border-radius: 10px; padding: 15px; margin: 15px 0; }

        /* Bloc signature utilisateur */
        .signature-user-bs { background: linear-gradient(135deg, #EFF6FF 0%, #DBEAFE 100%); border: 2px solid #93C5FD; border-left: 5px solid #1E3A8A; border-radius: 10px; padding: 14px 18px; margin: 18px 0 6px 0; display: flex; align-items: center; gap: 14px; }
        .signature-user-bs .avatar { width: 42px; height: 42px; border-radius: 50%; background: linear-gradient(135deg, #1E3A8A, #3B82F6); color: white; display: flex; align-items: center; justify-content: center; font-size: 1rem; font-weight: 700; border: 2px solid #FBBF24; flex-shrink: 0; }
    </style>
</head>
<body>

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
                <a href="<?= htmlspecialchars($dashboard_url) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-tachometer-alt" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
                <a href="admin_inscriptions.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-clipboard-list" style="width: 20px; text-align: center;"></i> Inscriptions</a>
                <a href="admin_paiements.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-money-bill-wave" style="width: 20px; text-align: center;"></i> Paiements</a>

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
                    <span class="d-block fw-black text-white" style="font-family: 'Playfair Display', serif; font-size: 1.05rem;">Henri Asnath</span>
                    <span class="d-block text-uppercase fw-bold" style="color: #D4AF37; font-size: 0.55rem; letter-spacing: 0.2em;">Centre Scolaire</span>
                </div>
            </div>
        </div>

        <div class="p-3 border-bottom border-white border-opacity-10">
            <div class="d-flex align-items-center gap-2 p-2 rounded-3 bg-white bg-opacity-10">
                <div class="d-flex align-items-center justify-content-center rounded-circle flex-shrink-0 fw-bold"
                     style="width: 38px; height: 38px; background: rgba(212, 175, 55, 0.2); color: #D4AF37; border: 1px solid rgba(212, 175, 55, 0.4);">
                    <?= strtoupper(substr($user['prenom'] ?? 'U', 0, 1)) ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= htmlspecialchars(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? 'Utilisateur')) ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        <?= htmlspecialchars($role_nom ?: 'Administrateur') ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <a href="<?= htmlspecialchars($dashboard_url) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-tachometer-alt" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
            <a href="admin_inscriptions.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-clipboard-list" style="width: 20px; text-align: center;"></i> Inscriptions</a>
            <a href="admin_paiements.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-money-bill-wave" style="width: 20px; text-align: center;"></i> Paiements</a>
        </nav>

        <div class="p-3 border-top border-white border-opacity-10">
            <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
        </div>
    </aside>

    <!-- ===== CONTENU PRINCIPAL ===== -->
    <main class="flex-grow-1" style="min-width: 0;">
        <div class="p-3 p-lg-4">

            <!-- TOP BAR -->
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
                <div class="d-flex align-items-center gap-3">
                    <button class="btn d-lg-none border-0 p-2" type="button"
                            data-bs-toggle="offcanvas" data-bs-target="#sidebarMobile"
                            style="background: white; box-shadow: 0 2px 10px rgba(0,0,0,0.08);">
                        <i class="fas fa-bars" style="color: #0A2540; font-size: 1.2rem;"></i>
                    </button>
                    <div>
                        <h4 class="fw-black mb-1" style="font-family: 'Playfair Display', serif; color: #0A2540;">
                            <i class="fas fa-clipboard-list me-2" style="color: #D4AF37;"></i>
                            Gestion des Inscriptions
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-info-circle me-1" style="color: #D4AF37;"></i>
                            Enregistrement individuel ou familial des élèves
                        </p>
                    </div>
                </div>
                <a href="logout.php" class="btn btn-sm rounded-pill fw-semibold"
                   style="background: rgba(220, 38, 38, 0.08); color: #DC2626; border: 1px solid rgba(220, 38, 38, 0.15); padding: 8px 18px;">
                    <i class="fas fa-sign-out-alt me-1"></i> Déconnexion
                </a>
            </div>

            <!-- ALERTES -->
            <?php if (isset($success)): ?>
                <div class="alert alert-success alert-dismissible fade show rounded-4 border-0 shadow-sm" role="alert">
                    <i class="fas fa-check-circle me-1"></i> <?= $success ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>
            <?php if (isset($error)): ?>
                <div class="alert alert-danger alert-dismissible fade show rounded-4 border-0 shadow-sm" role="alert">
                    <i class="fas fa-exclamation-circle me-1"></i> <?= $error ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>
            <?php if (isset($info)): ?>
                <div class="alert alert-info alert-dismissible fade show rounded-4 border-0 shadow-sm" role="alert">
                    <i class="fas fa-info-circle me-1"></i> <?= $info ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <?php if (!$can_add): ?>
                <div class="alert alert-warning rounded-4 border-0 shadow-sm" role="alert">
                    <i class="fas fa-exclamation-triangle me-1"></i>
                    Impossible de créer une inscription : vérifiez qu'il existe au moins une <strong>classe</strong> et une <strong>année scolaire</strong>.
                </div>
            <?php endif; ?>

            <!-- STATISTIQUES -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #2563EB !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(37, 99, 235, 0.12); color: #2563EB; font-size: 1.3rem;">
                                <i class="fas fa-clipboard-list"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.4rem; color: #2563EB;"><?= $nb_total ?></div>
                        <div class="small text-secondary fw-semibold">Total inscriptions</div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #10B981 !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.3rem;">
                                <i class="fas fa-check-circle"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.4rem; color: #059669;"><?= $nb_payee ?></div>
                        <div class="small text-secondary fw-semibold">Payées</div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #F59E0B !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(245, 158, 11, 0.12); color: #D97706; font-size: 1.3rem;">
                                <i class="fas fa-hourglass-half"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.4rem; color: #D97706;"><?= $nb_attente + $nb_partielle ?></div>
                        <div class="small text-secondary fw-semibold">En attente / partielles</div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #8B5CF6 !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(139, 92, 246, 0.12); color: #7C3AED; font-size: 1.3rem;">
                                <i class="fas fa-hand-holding-usd"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.1rem; color: #7C3AED;"><?= number_format($total_encaisse, 0, ',', ' ') ?></div>
                        <div class="small text-secondary fw-semibold">Total encaissé</div>
                    </div>
                </div>
            </div>

            <!-- FILTRES -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                        <i class="fas fa-filter me-2" style="color: #D4AF37;"></i> Filtres
                    </h6>
                    <form method="GET" action="admin_inscriptions.php" class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label fw-semibold small">Élève (nom, matricule)</label>
                            <input type="text" name="search" class="form-control rounded-3" value="<?= htmlspecialchars($search_term) ?>" placeholder="Entrez un terme...">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fw-semibold small">Année</label>
                            <select name="annee" class="form-select rounded-3">
                                <option value="">Toutes</option>
                                <?php foreach ($annees as $a): ?>
                                    <option value="<?= $a['id_annee'] ?>" <?= $f_annee == $a['id_annee'] ? 'selected' : '' ?>><?= htmlspecialchars(anneeLabel($a)) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fw-semibold small">Classe</label>
                            <select name="classe" class="form-select rounded-3">
                                <option value="">Toutes</option>
                                <?php foreach ($classes as $c): ?>
                                    <option value="<?= $c['id_classe'] ?>" <?= $f_classe == $c['id_classe'] ? 'selected' : '' ?>><?= htmlspecialchars(classLabel($c)) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fw-semibold small">Statut</label>
                            <select name="statut" class="form-select rounded-3">
                                <option value="">Tous</option>
                                <option value="en_attente" <?= $f_statut === 'en_attente' ? 'selected' : '' ?>>En attente</option>
                                <option value="partielle" <?= $f_statut === 'partielle' ? 'selected' : '' ?>>Partielle</option>
                                <option value="payee" <?= $f_statut === 'payee' ? 'selected' : '' ?>>Payée</option>
                            </select>
                        </div>
                        <div class="col-md-2 d-flex align-items-end gap-2">
                            <button type="submit" class="btn rounded-pill fw-semibold flex-grow-1"
                                    style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 9px 16px;">
                                <i class="fas fa-search me-1"></i> Filtrer
                            </button>
                            <a href="admin_inscriptions.php" class="btn rounded-pill fw-semibold"
                               style="background: #94a3b8; color: white; border: none; padding: 9px 16px;">
                                <i class="fas fa-times"></i>
                            </a>
                        </div>
                    </form>
                </div>
            </div>

            <!-- LISTE -->
            <div class="card border-0 rounded-4 shadow-sm">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-list me-2" style="color: #D4AF37;"></i>
                            Liste des Inscriptions
                            <span class="badge rounded-pill ms-2" style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.7rem; padding: 5px 12px;"><?= count($inscriptions) ?></span>
                        </h6>
                        <?php if ($can_add): ?>
                            <button type="button" class="btn rounded-pill fw-semibold px-4" id="openModalBtn"
                                    style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 9px 20px;">
                                <i class="fas fa-user-plus me-1"></i> Nouvelle inscription
                            </button>
                        <?php endif; ?>
                    </div>

                    <?php if (empty($inscriptions)): ?>
                        <div class="text-center py-5 text-secondary">
                            <i class="fas fa-clipboard-list" style="font-size: 2.5rem; color: #CBD5E1;"></i>
                            <h6 class="mt-3 fw-bold" style="color: #0A2540;">Aucune inscription trouvée</h6>
                            <p class="small mb-0">Enregistrez une nouvelle inscription ou modifiez vos filtres.</p>
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Photo</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Élève</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Classe</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Année</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Type</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Date</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Montant net</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Statut</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($inscriptions as $i): ?>
                                        <tr>
                                            <td>
                                                <?php if (!empty($i['photo'])): ?>
                                                    <img src="<?= htmlspecialchars($i['photo']) ?>" class="photo-mini" alt="Photo">
                                                <?php else: ?>
                                                    <img src="default_avatar.png" class="photo-mini" alt="Photo par défaut">
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <strong style="color: #0A2540;"><?= htmlspecialchars(($i['nom'] ?? '-') . ' ' . ($i['prenom'] ?? '')) ?></strong>
                                                <br><small class="text-secondary" style="font-size: 0.7rem;"><?= htmlspecialchars($i['matricule'] ?? '') ?></small>
                                            </td>
                                            <td class="text-secondary small"><?= htmlspecialchars(classLabel($classes_map[$i['id_classe']] ?? null)) ?></td>
                                            <td><span class="badge-annee"><?= htmlspecialchars(anneeLabel($annees_map[$i['id_annee']] ?? null)) ?></span></td>
                                            <td>
                                                <span class="badge-type-insc <?= $i['type_inscription'] ?>">
                                                    <?= $i['type_inscription'] === 'reinscription' ? 'Réinscription' : 'Inscription' ?>
                                                </span>
                                            </td>
                                            <td class="text-secondary small"><?= date('d/m/Y', strtotime($i['date_inscription'])) ?></td>
                                            <td class="text-end"><strong style="color: #0A2540;"><?= number_format((float)$i['montant_net'], 0, ',', ' ') ?></strong></td>
                                            <td>
                                                <span class="badge-statut <?= $i['statut'] ?>">
                                                    <?= strtoupper(str_replace('_', ' ', $i['statut'])) ?>
                                                </span>
                                            </td>
                                            <td class="text-end">
                                                <div class="d-flex gap-1 justify-content-end">
                                                    <a href="admin_inscriptions.php?action=edit&id=<?= $i['id_inscription'] ?>"
                                                       class="btn btn-sm rounded-circle d-flex align-items-center justify-content-center"
                                                       style="width: 34px; height: 34px; background: #DBEAFE; color: #2563EB; border: none;"
                                                       title="Modifier">
                                                        <i class="fas fa-edit"></i>
                                                    </a>
                                                    <a href="admin_inscriptions.php?action=delete&id=<?= $i['id_inscription'] ?>&csrf_token=<?= urlencode($csrf_token) ?>"
                                                       class="btn btn-sm rounded-circle d-flex align-items-center justify-content-center"
                                                       style="width: 34px; height: 34px; background: #FEE2E2; color: #DC2626; border: none;"
                                                       title="Supprimer"
                                                       onclick="return confirm('Supprimer cette inscription ?');">
                                                        <i class="fas fa-trash-alt"></i>
                                                    </button>
                                                </a>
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

            <!-- FOOTER -->
            <div class="text-center text-secondary py-4 mt-4 border-top">
                <small>&copy; <?= date('Y') ?> Centre Scolaire Henri Asnath — Tous droits réservés</small>
            </div>

        </div>
    </main>
</div>

<!-- ============================================================ -->
<!-- ===== MODAL AJOUT / MODIFICATION INSCRIPTION ===== -->
<!-- ============================================================ -->
<div class="modal fade" id="inscriptionModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered">
        <div class="modal-content border-0 rounded-4 shadow-lg" style="border-top: 5px solid #D4AF37 !important;">
            <div class="modal-header border-bottom" style="border-color: #E2E8F0 !important;">
                <h5 class="modal-title fw-black" style="font-family: 'Playfair Display', serif; color: #0A2540;">
                    <i class="fas <?= $edit_inscription ? 'fa-edit' : 'fa-user-plus' ?> me-2" style="color: #D4AF37;"></i>
                    <?= $edit_inscription ? "Modifier l'Inscription" : 'Nouvelle Inscription' ?>
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>

            <form method="POST" action="admin_inscriptions.php" enctype="multipart/form-data" id="inscriptionForm">
                <div class="modal-body p-4">
                    <input type="hidden" name="edit_id" value="<?= $edit_inscription['id_inscription'] ?? 0 ?>">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                    <input type="hidden" name="photo_existante" value="<?= htmlspecialchars($edit_inscription['photo_existante'] ?? '') ?>">

                    <!-- PARAMÈTRES GÉNÉRAUX -->
                    <div class="params-generaux-bs">
                        <h6 class="fw-bold mb-3" style="color: #1E3A8A;"><i class="fas fa-cog me-1"></i> Paramètres généraux</h6>
                        <div class="row g-3">
                            <div class="col-md-4">
                                <label class="form-label fw-semibold small"><i class="fas fa-calendar me-1 text-primary"></i> Année scolaire <span class="text-danger">*</span></label>
                                <select name="annee_scolaire_id" id="anneeSelect" class="form-select rounded-3" required onchange="updateClasseInfo()">
                                    <option value="">-- Sélectionner --</option>
                                    <?php foreach ($annees as $a): ?>
                                        <option value="<?= $a['id_annee'] ?>"
                                            <?= ($edit_inscription['id_annee'] ?? $default_annee_id) == $a['id_annee'] ? 'selected' : '' ?>
                                            <?= (!$edit_inscription && ($a['active'] ?? 0) != 1) ? 'disabled' : '' ?>>
                                            <?= htmlspecialchars(anneeLabel($a)) ?> <?= ($a['active'] ?? 0) == 1 ? '(Active)' : '' ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fw-semibold small"><i class="fas fa-tag me-1 text-primary"></i> Type d'inscription</label>
                                <select name="type_inscription" class="form-select rounded-3">
                                    <option value="inscription" <?= ($edit_inscription['type_inscription'] ?? '') === 'inscription' ? 'selected' : '' ?>>Inscription</option>
                                    <option value="reinscription" <?= ($edit_inscription['type_inscription'] ?? '') === 'reinscription' ? 'selected' : '' ?>>Réinscription</option>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fw-semibold small"><i class="fas fa-calendar-alt me-1 text-primary"></i> Date d'inscription</label>
                                <input type="date" name="date_inscription" class="form-control rounded-3" value="<?= htmlspecialchars($edit_inscription['date_inscription'] ?? date('Y-m-d')) ?>">
                            </div>
                        </div>
                    </div>

                    <?php if (!$edit_inscription): ?>
                    <div class="family-toggle">
                        <input type="checkbox" name="mode_familial" id="mode_familial_checkbox" value="1" onchange="toggleFamilyMode()" style="width: 18px; height: 18px; accent-color: #1E3A8A;">
                        <label for="mode_familial_checkbox" class="mb-0 fw-semibold"><i class="fas fa-users text-primary"></i> Activer l'inscription familiale</label>
                    </div>
                    <?php endif; ?>

                    <!-- SECTION FAMILIALE -->
                    <div class="family-section" id="family_section" style="background: #F8FAFC; border: 1px solid #E2E8F0; border-radius: 12px; padding: 20px; margin-bottom: 20px; display: none;">
                        <div class="mb-3">
                            <label class="form-label fw-semibold small">Nom de la famille <span class="text-danger">*</span></label>
                            <input type="text" name="famille_nom" id="famille_nom" class="form-control rounded-3" value="<?= htmlspecialchars($edit_inscription['famille'] ?? '') ?>" placeholder="Ex: Famille Diallo" list="famillesList">
                            <datalist id="famillesList">
                                <?php foreach ($familles as $f): ?>
                                    <option value="<?= htmlspecialchars($f['nom_famille'] ?? '') ?>">
                                <?php endforeach; ?>
                            </datalist>
                        </div>
                        
                        <div class="d-flex gap-3 align-items-end mb-3">
                            <div class="flex-grow-1">
                                <label for="nombre_enfants" class="form-label fw-semibold small">Nombre d'enfants <span class="text-danger">*</span></label>
                                <input type="number" id="nombre_enfants" class="form-control rounded-3" min="1" max="20" value="1" onchange="genererFormulairesEnfants()">
                            </div>
                            <button type="button" class="btn rounded-pill fw-semibold px-4" onclick="ajouterFormulaireEnfant()"
                                    style="background: linear-gradient(135deg, #10B981 0%, #059669 100%); color: white; border: none;">
                                <i class="fas fa-plus me-1"></i> Ajouter un enfant
                            </button>
                        </div>
                        <div id="enfants_container">
                            <p class="text-secondary small">Saisissez les informations de chaque enfant.</p>
                        </div>
                        <div class="family-total" style="background: linear-gradient(135deg, #F0FDF4, #DCFCE7); border: 2px solid #22C55E; border-radius: 10px; padding: 15px; margin-top: 15px; text-align: right;">
                            <div class="small mb-2" style="color: #065F46;">Total inscriptions : <strong id="fam_total_inscriptions">0</strong> FCFA</div>
                            <div class="small mb-2" style="color: #9A3412;">+ Paiements de juin (optionnel) : <strong id="fam_total_juin">0</strong> FCFA</div>
                            <div class="small mb-3" style="color: #9D174D;">+ Cantine (optionnelle) : <strong id="fam_total_cantine">0</strong> FCFA</div>
                            <div class="pt-2 border-top" style="border-color: #86EFAC !important; font-size: 1.15rem; font-weight: 700;">
                                TOTAL GÉNÉRAL : <span id="fam_total_display" style="color: #16A34A;">0</span> FCFA
                            </div>
                        </div>
                    </div>

                    <!-- SECTION NORMALE (INDIVIDUEL) -->
                    <div id="normal_section">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label fw-semibold small"><i class="fas fa-user me-1 text-primary"></i> Nom de l'élève <span class="text-danger">*</span></label>
                                <input type="text" name="eleve_nom" class="form-control rounded-3" required placeholder="Nom" value="<?= htmlspecialchars($edit_inscription['nom_eleve'] ?? '') ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold small"><i class="fas fa-user me-1 text-primary"></i> Prénom de l'élève <span class="text-danger">*</span></label>
                                <input type="text" name="eleve_prenom" class="form-control rounded-3" required placeholder="Prénom" value="<?= htmlspecialchars($edit_inscription['prenom_eleve'] ?? '') ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold small"><i class="fas fa-id-card me-1 text-primary"></i> Matricule (optionnel)</label>
                                <input type="text" name="eleve_matricule" class="form-control rounded-3" placeholder="Généré automatiquement si vide" value="<?= htmlspecialchars($edit_inscription['matricule'] ?? '') ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold small"><i class="fas fa-camera me-1 text-primary"></i> Photo de l'élève</label>
                                <input type="file" name="photo" class="form-control rounded-3" accept="image/*">
                                <?php if (!empty($edit_inscription['photo_existante'])): ?>
                                    <small class="text-secondary">Photo actuelle : <img src="<?= htmlspecialchars($edit_inscription['photo_existante']) ?>" style="width:40px; height:40px; border-radius:50%; vertical-align:middle;"></small>
                                <?php endif; ?>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label fw-semibold small"><i class="fas fa-layer-group me-1 text-primary"></i> Niveau</label>
                                <select name="niveau_id" id="niveauSelect" class="form-select rounded-3" onchange="filtrerClassesParNiveau()">
                                    <option value="">-- Sélectionner un niveau --</option>
                                    <?php foreach ($niveaux as $n): ?>
                                        <option value="<?= (int)$n['id_niveau'] ?>"><?= htmlspecialchars((string)$n['libelle']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label fw-semibold small"><i class="fas fa-door-open me-1 text-primary"></i> Classe <span class="text-danger">*</span></label>
                                <select name="classe_id" id="classeSelect" class="form-select rounded-3" required onchange="onClasseChange()">
                                    <option value="">-- Sélectionner --</option>
                                    <?php foreach ($classes as $c): ?>
                                        <option value="<?= $c['id_classe'] ?>" <?= ($edit_inscription['id_classe'] ?? 0) == $c['id_classe'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars(classLabel($c)) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="col-12">
                                <div class="info-box-bs" id="classeInfo" style="display:none;"></div>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label fw-semibold small"><i class="fas fa-money-bill me-1 text-primary"></i> Montant inscription</label>
                                <input type="number" step="0.01" min="0" name="montant_inscription" id="montant_inscription" class="form-control rounded-3" value="<?= htmlspecialchars($edit_inscription['montant_inscription'] ?? '0') ?>" oninput="calculNet()">
                            </div>

                            <div class="col-md-6">
                                <label class="form-label fw-semibold small"><i class="fas fa-percent me-1 text-primary"></i> Remise</label>
                                <input type="number" step="0.01" min="0" name="remise" id="remise" class="form-control rounded-3" value="<?= htmlspecialchars($edit_inscription['remise'] ?? '0') ?>" oninput="calculNet()">
                            </div>

                            <div class="col-12">
                                <label class="form-label fw-semibold small"><i class="fas fa-calculator me-1 text-primary"></i> Montant net à payer (inscription)</label>
                                <div class="net-display" id="netDisplay">0</div>
                            </div>

                            <!-- CANTINE OPTIONNELLE -->
                            <div class="col-12">
                                <div class="cantine-block">
                                    <label>
                                        <i class="fas fa-utensils"></i> Abonnement Cantine
                                        <span class="cantine-badge">OPTIONNEL</span>
                                        <span id="cantine_source_badge" class="cantine-source-badge"></span>
                                    </label>
                                    <div class="cantine-checkbox-row">
                                        <input type="checkbox" name="souscrire_cantine" id="souscrire_cantine" value="1" onchange="toggleCantine()">
                                        <label for="souscrire_cantine" style="font-weight:700; color:#9D174D; cursor:pointer; font-size:0.82rem;" class="mb-0">
                                            Souscrire à la cantine pour cet élève
                                        </label>
                                    </div>
                                    <div id="cantine_fields" class="cantine-fields">
                                        <input type="hidden" name="type_frais_cantine_id" id="type_frais_cantine_id" value="">
                                        <div class="cantine-input-wrap">
                                            <input type="number" step="0.01" min="0" name="montant_cantine" id="montant_cantine" value="0" class="cantine-input" readonly>
                                            <span style="font-weight: 800; color: #9D174D; font-size: 0.88rem;">FCFA</span>
                                        </div>
                                        <small id="cantine_info" class="cantine-info">
                                            <i class="fas fa-info-circle"></i> Tarif issu du type de frais « Cantine ».
                                        </small>
                                    </div>
                                </div>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label fw-semibold small"><i class="fas fa-info-circle me-1 text-primary"></i> Statut</label>
                                <select name="statut" class="form-select rounded-3">
                                    <option value="en_attente" <?= ($edit_inscription['statut'] ?? 'en_attente') === 'en_attente' ? 'selected' : '' ?>>En attente</option>
                                    <option value="partielle" <?= ($edit_inscription['statut'] ?? '') === 'partielle' ? 'selected' : '' ?>>Partielle</option>
                                    <option value="payee" <?= ($edit_inscription['statut'] ?? '') === 'payee' ? 'selected' : '' ?>>Payée</option>
                                </select>
                            </div>

                            <div class="col-12">
                                <div class="p-3 rounded-3" style="background: #F8FAFC; border: 1px solid #E2E8F0;">
                                    <label class="form-label fw-semibold small"><i class="fas fa-heartbeat me-1 text-primary"></i> Santé de l'élève</label>
                                    <div class="mt-2">
                                        <div class="form-check">
                                            <input type="checkbox" class="form-check-input" id="maladie_chronique" name="maladie_chronique" value="1" onchange="toggleMaladie()" <?= ($edit_inscription['maladie_chronique'] ?? 0) ? 'checked' : '' ?>>
                                            <label for="maladie_chronique" class="form-check-label fw-bold small">Maladie chronique</label>
                                        </div>
                                        <div id="div_maladie" style="display: <?= ($edit_inscription['maladie_chronique'] ?? 0) ? 'block' : 'none' ?>; margin-top: 10px;">
                                            <textarea name="description_maladie" class="form-control rounded-3" placeholder="Décrivez la maladie chronique..." rows="2"><?= htmlspecialchars($edit_inscription['description_maladie'] ?? '') ?></textarea>
                                        </div>
                                    </div>
                                    <div class="mt-3">
                                        <div class="form-check">
                                            <input type="checkbox" class="form-check-input" id="allergies" name="allergies" value="1" onchange="toggleAllergies()" <?= ($edit_inscription['allergies'] ?? 0) ? 'checked' : '' ?>>
                                            <label for="allergies" class="form-check-label fw-bold small">Allergies</label>
                                        </div>
                                        <div id="div_allergies" style="display: <?= ($edit_inscription['allergies'] ?? 0) ? 'block' : 'none' ?>; margin-top: 10px;">
                                            <textarea name="description_allergies" class="form-control rounded-3" placeholder="Décrivez les allergies..." rows="2"><?= htmlspecialchars($edit_inscription['description_allergies'] ?? '') ?></textarea>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- PARENT -->
                    <div class="parent-section-bs">
                        <h6 class="fw-bold mb-3" style="color: #1E3A8A;"><i class="fas fa-user-tie me-1"></i> Informations du Parent / Tuteur</h6>
                        <div class="row g-3">
                            <div class="col-md-4">
                                <label class="form-label fw-semibold small">Nom du parent</label>
                                <input type="text" name="parent_nom" class="form-control rounded-3" placeholder="Nom" value="<?= htmlspecialchars($edit_inscription['parent_nom'] ?? '') ?>">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fw-semibold small">Prénom du parent</label>
                                <input type="text" name="parent_prenom" class="form-control rounded-3" placeholder="Prénom" value="<?= htmlspecialchars($edit_inscription['parent_prenom'] ?? '') ?>">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fw-semibold small">Téléphone</label>
                                <input type="text" name="parent_telephone" class="form-control rounded-3" placeholder="Téléphone" value="<?= htmlspecialchars($edit_inscription['parent_telephone'] ?? '') ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold small">Email</label>
                                <input type="email" name="parent_email" class="form-control rounded-3" placeholder="Email" value="<?= htmlspecialchars($edit_inscription['parent_email'] ?? '') ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold small">Adresse</label>
                                <input type="text" name="parent_adresse" class="form-control rounded-3" placeholder="Adresse" value="<?= htmlspecialchars($edit_inscription['parent_adresse'] ?? '') ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold small">Profession</label>
                                <input type="text" name="parent_profession" class="form-control rounded-3" placeholder="Profession" value="<?= htmlspecialchars($edit_inscription['parent_profession'] ?? '') ?>">
                            </div>
                        </div>
                    </div>

                    <?php if (!$edit_inscription): ?>
                    <!-- PAIEMENT JUIN OPTIONNEL -->
                    <div class="juin-payment">
                        <h4>
                            <i class="fas fa-calendar-check"></i> Paiement du mois de juin
                            <span style="font-weight:normal; font-size:0.75rem; color:#64748B;">(optionnel)</span>
                        </h4>
                        <small class="juin-info">
                            Le paiement de juin est <strong>optionnel</strong>. <strong>Le montant est saisi manuellement</strong> et n'est pas calculé automatiquement.
                        </small>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label fw-semibold small" for="montant_juin"><i class="fas fa-money-bill-wave me-1 text-warning"></i> Montant de juin (FCFA)</label>
                                <input type="number" step="0.01" min="0" name="montant_juin" id="montant_juin" class="juin-input" value="0" placeholder="Saisir le montant (0 = aucun paiement)">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold small" for="caisse_juin"><i class="fas fa-cash-register me-1 text-warning"></i> Caisse</label>
                                <select name="caisse_id" id="caisse_juin" class="form-select rounded-3">
                                    <option value="">-- Sélectionner la caisse --</option>
                                    <?php foreach ($caisses as $c): ?>
                                        <option value="<?= $c['id_caisse'] ?>"><?= htmlspecialchars($c['nom']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                    </div>

                    <?php if (!empty($caisses)): ?>
                    <div class="form-check p-3 rounded-3" style="background: #EFF6FF;">
                        <input type="checkbox" class="form-check-input" name="encaisser" id="encaisser" value="1">
                        <label class="form-check-label fw-semibold small" for="encaisser" style="color: #1E3A8A;">
                            <i class="fas fa-hand-holding-usd me-1"></i> Encaisser aussi les frais d'inscription immédiatement
                        </label>
                    </div>
                    <?php endif; ?>
                    <?php else: ?>
                        <div class="alert rounded-3 border-0" style="background: #DBEAFE; color: #1E40AF;">
                            <i class="fas fa-info-circle me-1"></i> En modification, aucun nouveau paiement de juin n'est créé automatiquement.
                        </div>
                    <?php endif; ?>

                    <!-- SIGNATURE UTILISATEUR -->
                    <div class="signature-user-bs">
                        <div class="avatar"><?= strtoupper(substr($user['prenom'] ?? 'U', 0, 1) . substr($user['nom'] ?? '', 0, 1)) ?></div>
                        <div class="flex-grow-1">
                            <div class="small text-uppercase fw-bold mb-1" style="color: #64748B; font-size: 0.68rem; letter-spacing: 0.5px;">
                                <i class="fas fa-user-check text-success me-1"></i> Cette inscription sera enregistrée sous
                            </div>
                            <div class="fw-black" style="font-size: 0.95rem; color: #0A2540;">
                                <?= htmlspecialchars(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? '')) ?>
                                <span class="badge rounded-pill ms-2" style="background: linear-gradient(135deg, #1E3A8A, #3B82F6); color: white; font-size: 0.6rem; padding: 3px 10px; font-weight: 700; text-transform: uppercase;">
                                    <?= htmlspecialchars(str_replace('_', ' ', $role_nom ?: 'Utilisateur')) ?>
                                </span>
                            </div>
                            <div class="small text-secondary fw-semibold mt-1" style="font-size: 0.7rem;">
                                <i class="fas fa-clock"></i> <?= date('d/m/Y à H:i') ?>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="modal-footer border-top" style="border-color: #E2E8F0 !important;">
                    <button type="button" class="btn rounded-pill fw-semibold px-4"
                            data-bs-dismiss="modal"
                            style="background: #94a3b8; color: white; border: none;">
                        <i class="fas fa-times me-1"></i> Annuler
                    </button>
                    <button type="submit" class="btn rounded-pill fw-semibold px-4"
                            style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none;">
                        <i class="fas <?= $edit_inscription ? 'fa-save' : 'fa-plus-circle' ?> me-1"></i>
                        <?= $edit_inscription ? 'Enregistrer' : "Enregistrer l'inscription" ?>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
const CLASSES = <?= $classes_json ?>;
const COUNTS  = <?= $counts_json ?>;
const ELEVES  = <?= $eleves_json ?>;
const TYPES_FRAIS_CANTINE = <?= $types_frais_cantine_json ?>;

// Bootstrap modal
var inscriptionModal = new bootstrap.Modal(document.getElementById('inscriptionModal'));

function findTypeFrais(types, anneeId, classeId, niveauId) {
    if (!types || types.length === 0) return null;
    anneeId  = String(anneeId || '');
    classeId = String(classeId || '');
    niveauId = String(niveauId || '0');
    
    if (!anneeId) return null;
    
    let found = types.find(t => 
        String(t.id_annee) === anneeId 
        && t.id_classe > 0 
        && String(t.id_classe) === classeId
    );
    if (found) return { type: found, source: 'classe' };
    
    if (niveauId !== '0' && niveauId !== '') {
        found = types.find(t => 
            String(t.id_annee) === anneeId 
            && t.id_niveau > 0 
            && String(t.id_niveau) === niveauId
            && (!t.id_classe || t.id_classe == 0)
        );
        if (found) return { type: found, source: 'niveau' };
    }
    
    found = types.find(t => 
        String(t.id_annee) === anneeId 
        && (!t.id_classe || t.id_classe == 0) 
        && (!t.id_niveau || t.id_niveau == 0)
    );
    if (found) return { type: found, source: 'generique' };
    
    found = types.find(t => String(t.id_annee) === anneeId);
    if (found) return { type: found, source: 'generique' };
    
    return null;
}

function getNiveauIdFromClasse(classeId) {
    if (!classeId || !CLASSES[classeId]) return 0;
    return parseInt(CLASSES[classeId].niveau_id || 0, 10);
}

function badgeSource(source) {
    if (!source) return '';
    const labels = { 'classe': 'Par classe', 'niveau': 'Par niveau', 'generique': 'Générique' };
    return '<span class="cantine-source-badge ' + source + '">' + labels[source] + '</span>';
}

document.addEventListener('DOMContentLoaded', function() {
    const openBtn = document.getElementById('openModalBtn');
    if (openBtn) {
        openBtn.addEventListener('click', function() {
            inscriptionModal.show();
        });
    }

    const chk = document.getElementById('encaisser');
    if (chk) {
        chk.addEventListener('change', function() {
            const section = document.getElementById('paiementSection');
            if (section) section.classList.toggle('active', chk.checked);
        });
    }

    var familyCheckbox = document.getElementById('mode_familial_checkbox');
    if (familyCheckbox) {
        toggleFamilyMode();
    } else {
        genererFormulairesEnfants();
        updateCantineIndividuel();
    }

    var form = document.getElementById('inscriptionForm');
    if (form) {
        form.addEventListener('submit', function() {
            var fc = document.getElementById('mode_familial_checkbox');
            if (fc && fc.checked) {
                document.querySelectorAll('#normal_section [required]').forEach(function(el) {
                    el.removeAttribute('required');
                });
            }
        });
    }

    <?php if ($open_modal_on_load): ?>
    inscriptionModal.show();
    <?php endif; ?>
});

function toggleMaladie(index) {
    if (typeof index === 'undefined') {
        var cb = document.getElementById('maladie_chronique');
        var div = document.getElementById('div_maladie');
        if (cb && div) div.style.display = cb.checked ? 'block' : 'none';
    } else {
        var checkbox = document.getElementById('fam_maladie_' + index);
        var div2 = document.getElementById('fam_div_maladie_' + index);
        if (checkbox && div2) div2.style.display = checkbox.checked ? 'block' : 'none';
    }
}

function toggleAllergies(index) {
    if (typeof index === 'undefined') {
        var cb = document.getElementById('allergies');
        var div = document.getElementById('div_allergies');
        if (cb && div) div.style.display = cb.checked ? 'block' : 'none';
    } else {
        var checkbox = document.getElementById('fam_allergies_' + index);
        var div2 = document.getElementById('fam_div_allergies_' + index);
        if (checkbox && div2) div2.style.display = checkbox.checked ? 'block' : 'none';
    }
}

function toggleFamilyMode() {
    var checkbox = document.getElementById('mode_familial_checkbox');
    var familySection = document.getElementById('family_section');
    var normalSection = document.getElementById('normal_section');
    if (!checkbox || !familySection || !normalSection) return;
    if (checkbox.checked) {
        familySection.classList.add('active');
        familySection.style.display = 'block';
        normalSection.style.display = 'none';
        normalSection.querySelectorAll('input, select, textarea').forEach(function(el) { el.disabled = true; });
        familySection.querySelectorAll('input, select, textarea').forEach(function(el) { el.disabled = false; });
        genererFormulairesEnfants();
    } else {
        familySection.classList.remove('active');
        familySection.style.display = 'none';
        normalSection.style.display = 'block';
        normalSection.querySelectorAll('input, select, textarea').forEach(function(el) { el.disabled = false; });
        familySection.querySelectorAll('input, select, textarea').forEach(function(el) { el.disabled = true; });
    }
}

function genererFormulairesEnfants() {
    var container = document.getElementById('enfants_container');
    if (!container) return;
    var nombreInput = document.getElementById('nombre_enfants');
    if (!nombreInput) return;
    var nombre = Math.min(20, Math.max(1, parseInt(nombreInput.value, 10) || 1));
    nombreInput.value = nombre;

    var options = '<option value="">-- Sélectionner une classe --</option>';  
    Object.keys(CLASSES).forEach(function(id) {
        var c = CLASSES[id];
        var niveauInfo = c.niveau ? ' (' + c.niveau + ')' : '';
        options += '<option value="' + id + '" data-niveau-id="' + (c.niveau_id || 0) + '" data-frais="' + (c.frais || 0) + '">' + escapeHtml(c.nom) + niveauInfo + '</option>';
    });

    var html = '';
    for (var index = 0; index < nombre; index++) {
        html += `
            <div class="family-child-row" id="enfant_row_${index}">
                <div class="child-header">
                    <span class="child-number"><i class="fas fa-child text-primary"></i> Enfant ${index + 1}</span>
                </div>
                <div class="child-body">
                    <div><label>Nom <span class="text-danger">*</span></label><input type="text" name="famille_enfant[${index}][nom]" required placeholder="Nom"></div>
                    <div><label>Prénom <span class="text-danger">*</span></label><input type="text" name="famille_enfant[${index}][prenom]" required placeholder="Prénom"></div>
                    <div><label>Matricule</label><input type="text" name="famille_enfant[${index}][matricule]" placeholder="Automatique si vide"></div>
                    <div><label>Date de naissance <span class="text-danger">*</span></label><input type="date" name="famille_enfant[${index}][date_naissance]" required></div>
                    <div><label>Sexe</label><select name="famille_enfant[${index}][sexe]"><option value="M">Masculin</option><option value="F">Féminin</option></select></div>
                    <div><label>Lieu de naissance</label><input type="text" name="famille_enfant[${index}][lieu_naissance]" placeholder="Lieu de naissance"></div>
                    <div>
                        <label>Classe <span class="text-danger">*</span></label>
                        <select name="famille_enfant[${index}][classe_id]" onchange="onFamilyClassChange(this, ${index})" required>${options}</select>
                    </div>
                    <div><label>Niveau</label><input type="text" id="fam_niveau_${index}" value="" disabled></div>
                    <div><label>Montant d'inscription <span class="text-danger">*</span></label><input type="number" step="0.01" min="0" name="famille_enfant[${index}][montant]" id="fam_montant_${index}" value="0" oninput="updateFamilyTotal()" placeholder="Montant pour cet enfant"></div>
                    <div style="background:linear-gradient(135deg,#FFF7ED,#FFEDD5); padding:8px 10px; border-radius:6px; border-left:4px solid #EA580C;">
                        <label style="color:#9A3412; font-weight:800; font-size:0.65rem;">Paiement de juin <span style="font-weight:normal; opacity:0.7;">(optionnel)</span></label>
                        <input type="number" step="0.01" min="0" name="famille_enfant[${index}][montant_juin]" id="fam_montant_juin_${index}" value="0" oninput="updateFamilyTotal()" placeholder="Saisir le montant de juin (0 = aucun)" style="width:100%; padding:6px 10px; border:2px solid #F59E0B; border-radius:6px; font-weight:700;">
                    </div>
                    <div style="background:linear-gradient(135deg,#FCE7F3,#FBCFE8); padding:8px 10px; border-radius:6px; border-left:4px solid #EC4899; grid-column: span 2;">
                        <label style="color:#9D174D; font-weight:800; font-size:0.65rem; display:flex; align-items:center; gap:6px;">
                            <input type="checkbox" name="famille_enfant[${index}][souscrire_cantine]" id="fam_souscrire_cantine_${index}" value="1" onchange="onFamilyCantineToggle(${index})">
                            <span><i class="fas fa-utensils"></i> CANTINE (optionnel)</span>
                            <span id="fam_cantine_badge_${index}" style="margin-left:auto;"></span>
                        </label>
                        <input type="hidden" name="famille_enfant[${index}][type_frais_cantine_id]" id="fam_type_frais_cantine_${index}" value="">
                        <input type="number" step="0.01" min="0" name="famille_enfant[${index}][montant_cantine]" id="fam_montant_cantine_${index}" value="0" readonly disabled
                               style="width:100%; padding:6px 10px; border:2px solid #EC4899; border-radius:6px; font-weight:700; color:#9D174D; margin-top:5px;">
                    </div>
                    <div style="grid-column: span 3;">
                        <label><i class="fas fa-camera"></i> Photo de l'enfant (optionnel)</label>
                        <input type="file" name="famille_enfant[${index}][photo]" accept="image/*">
                    </div>
                </div>
                <div class="child-health">
                    <div class="health-row">
                        <label><strong><i class="fas fa-heartbeat"></i> Santé</strong></label>
                        <label><input type="checkbox" name="famille_enfant[${index}][maladie_chronique]" id="fam_maladie_${index}" value="1" onchange="toggleMaladie(${index})"> Maladie chronique</label>
                        <label><input type="checkbox" name="famille_enfant[${index}][allergies]" id="fam_allergies_${index}" value="1" onchange="toggleAllergies(${index})"> Allergies</label>
                    </div>
                    <div id="fam_div_maladie_${index}" style="display:none; margin-top:5px;"><textarea name="famille_enfant[${index}][description_maladie]" placeholder="Décrivez la maladie chronique..." rows="2"></textarea></div>
                    <div id="fam_div_allergies_${index}" style="display:none; margin-top:5px;"><textarea name="famille_enfant[${index}][description_allergies]" placeholder="Décrivez les allergies..." rows="2"></textarea></div>
                </div>
            </div>
        `;
    }

    container.innerHTML = html;
    updateFamilyTotal();

    var familyCheckbox = document.getElementById('mode_familial_checkbox');
    var isFamilyModeActive = familyCheckbox ? familyCheckbox.checked : false;
    container.querySelectorAll('input, select, textarea').forEach(function(el) {
        if (el.name && el.name.includes('[montant_cantine]')) {
            var idx = el.name.match(/\[(\d+)\]/);
            if (idx) {
                var cb = document.getElementById('fam_souscrire_cantine_' + idx[1]);
                if (cb && cb.checked) { el.disabled = false; return; }
            }
        }
        el.disabled = !isFamilyModeActive;
    });
}

function ajouterFormulaireEnfant() {
    var compteur = document.getElementById('nombre_enfants');
    if (parseInt(compteur.value, 10) < 20) compteur.value = parseInt(compteur.value, 10) + 1;
    genererFormulairesEnfants();
}

function onFamilyClassChange(select, enfantId) {
    var classeId = select.value;
    var montantInput = document.getElementById('fam_montant_' + enfantId);
    var niveauInput = document.getElementById('fam_niveau_' + enfantId);
    
    var niveauId = 0;
    if (classeId && CLASSES[classeId]) {
        var classeData = CLASSES[classeId];
        niveauId = classeData.niveau_id || 0;
        if (montantInput) montantInput.value = classeData.frais || 0;
        if (niveauInput) niveauInput.value = classeData.niveau || '-';
    } else {
        if (montantInput) montantInput.value = 0;
        if (niveauInput) niveauInput.value = '';
    }
    
    var anneeId = document.getElementById('anneeSelect') ? document.getElementById('anneeSelect').value : '';
    if (anneeId && classeId) {
        var resultCant = findTypeFrais(TYPES_FRAIS_CANTINE, anneeId, classeId, niveauId);
        var elCantId = document.getElementById('fam_type_frais_cantine_' + enfantId);
        var elCantMontant = document.getElementById('fam_montant_cantine_' + enfantId);
        var elCantBadge = document.getElementById('fam_cantine_badge_' + enfantId);
        if (resultCant) {
            if (elCantId) elCantId.value = resultCant.type.id;
            if (elCantMontant) elCantMontant.value = resultCant.type.montant;
            if (elCantBadge) elCantBadge.innerHTML = badgeSource(resultCant.source);
        } else {
            if (elCantId) elCantId.value = '';
            if (elCantMontant) elCantMontant.value = 0;
            if (elCantBadge) elCantBadge.innerHTML = '';
        }
    }
    
    updateFamilyTotal();
}

function onFamilyCantineToggle(enfantId) {
    var cb = document.getElementById('fam_souscrire_cantine_' + enfantId);
    var input = document.getElementById('fam_montant_cantine_' + enfantId);
    if (cb && input) input.disabled = !cb.checked;
    updateFamilyTotal();
}

function escapeHtml(value) {
    return String(value ?? '').replace(/[&<>'"]/g, function(c) {
        return {'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#039;','"':'&quot;'}[c];
    });
}

function updateFamilyTotal() {
    var totalInscriptions = 0;
    var totalJuin = 0;
    var totalCantine = 0;
    
    document.querySelectorAll('input[name*="[montant]"]').forEach(function(input) {
        if (input.name.includes('montant_cantine') || input.name.includes('montant_juin')) return;
        totalInscriptions += parseFloat(input.value) || 0;
    });

    document.querySelectorAll('input[name*="[montant_juin]"]').forEach(function(input) {
        totalJuin += parseFloat(input.value) || 0;
    });
    
    var cantineInputs = document.querySelectorAll('input[name*="[montant_cantine]"]');
    cantineInputs.forEach(function(input, idx) {
        var checkbox = document.querySelectorAll('input[name*="[souscrire_cantine]"]')[idx];
        if (checkbox && checkbox.checked) {
            totalCantine += parseFloat(input.value) || 0;
        }
    });
    
    var total = totalInscriptions + totalCantine + totalJuin;

    var dispInscr = document.getElementById('fam_total_inscriptions');
    var dispJuin  = document.getElementById('fam_total_juin');
    var dispCant  = document.getElementById('fam_total_cantine');
    var dispTotal = document.getElementById('fam_total_display');
    
    if (dispInscr) dispInscr.textContent = totalInscriptions.toLocaleString('fr-FR');
    if (dispJuin)  dispJuin.textContent  = totalJuin.toLocaleString('fr-FR');
    if (dispCant)  dispCant.textContent  = totalCantine.toLocaleString('fr-FR');
    if (dispTotal) dispTotal.textContent = total.toLocaleString('fr-FR');
}

function onClasseChange() {
    const classeId = document.getElementById('classeSelect').value;
    if (classeId && CLASSES[classeId] && CLASSES[classeId].frais > 0) {
        document.getElementById('montant_inscription').value = CLASSES[classeId].frais;
    }
    updateClasseInfo();
    updateCantineIndividuel();
    calculNet();
}

function filtrerClassesParNiveau() {
    var niveauId = document.getElementById('niveauSelect').value;
    var classeSelect = document.getElementById('classeSelect');
    var valeurActuelle = classeSelect.value;
    classeSelect.innerHTML = '<option value="">-- Sélectionner --</option>';

    var classesData = <?= json_encode($classes) ?>;
    var idASelectionner = valeurActuelle || '<?= $edit_inscription ? (int)$edit_inscription['id_classe'] : 0 ?>';

    classesData
        .filter(function(c) {
            return !niveauId || String(c.id_niveau) === String(niveauId);
        })
        .forEach(function(c) {
            var option = document.createElement('option');
            option.value = c.id_classe;
            option.textContent = c.libelle;
            if (idASelectionner == c.id_classe) option.selected = true;
            classeSelect.appendChild(option);
        });

    onClasseChange();
}

function updateClasseInfo() {
    const classeSelect = document.getElementById('classeSelect');
    const anneeSelect = document.getElementById('anneeSelect');
    const box = document.getElementById('classeInfo');
    if (!classeSelect || !anneeSelect || !box) return;

    const classeId = classeSelect.value;
    const anneeId = anneeSelect.value;
    if (!classeId || !CLASSES[classeId] || !anneeId) {
        box.style.display = 'none';
        return;
    }

    let count = (COUNTS[anneeId] && COUNTS[anneeId][classeId]) ? Number(COUNTS[anneeId][classeId]) : 0;
    const editId = <?= (int)($edit_inscription['id_inscription'] ?? 0) ?>;
    const editClass = <?= (int)($edit_inscription['id_classe'] ?? 0) ?>;
    const editYear = <?= (int)($edit_inscription['id_annee'] ?? 0) ?>;
    if (editId > 0 && String(editClass) === String(classeId) && String(editYear) === String(anneeId) && count > 0) {
        count--;
    }

    const capacite = Number(CLASSES[classeId].capacite || 0);
    const reste = capacite > 0 ? Math.max(0, capacite - count) : null;
    box.style.display = 'block';
    box.innerHTML = capacite > 0
        ? '<i class="fas fa-users"></i> Effectif : <strong>' + count + '/' + capacite + '</strong> — Places restantes : <strong>' + reste + '</strong>'
        : '<i class="fas fa-users"></i> Effectif actuel : <strong>' + count + '</strong> — Capacité non limitée';
    
    updateCantineIndividuel();
}

function updateCantineIndividuel() {
    const anneeId   = document.getElementById('anneeSelect') ? document.getElementById('anneeSelect').value : '';
    const classeId  = document.getElementById('classeSelect') ? document.getElementById('classeSelect').value : '';
    
    let niveauId = getNiveauIdFromClasse(classeId);
    
    if (!anneeId) return;
    
    const resultCant = findTypeFrais(TYPES_FRAIS_CANTINE, anneeId, classeId, niveauId);
    const inputCantId = document.getElementById('type_frais_cantine_id');
    const inputCantMontant = document.getElementById('montant_cantine');
    const infoCant = document.getElementById('cantine_info');
    const badgeCant = document.getElementById('cantine_source_badge');
    
    if (resultCant && inputCantId && inputCantMontant) {
        inputCantId.value = resultCant.type.id;
        inputCantMontant.value = resultCant.type.montant;
        if (infoCant) infoCant.innerHTML = '<i class="fas fa-info-circle"></i> Type de frais : <strong>' + escapeHtml(resultCant.type.libelle) + '</strong>';
        if (badgeCant) { badgeCant.style.display = 'inline-block'; badgeCant.className = 'cantine-source-badge ' + resultCant.source; badgeCant.textContent = badgeSource(resultCant.source).replace(/<[^>]+>/g,''); }
    } else {
        if (inputCantId) inputCantId.value = '';
        if (inputCantMontant) inputCantMontant.value = 0;
        if (infoCant) infoCant.innerHTML = '<i class="fas fa-exclamation-triangle"></i> Aucun type de frais « Cantine » trouvé pour cette année.';
        if (badgeCant) { badgeCant.style.display = 'none'; badgeCant.textContent = ''; }
    }
    
    calculNet();
}

function toggleCantine() {
    const cb = document.getElementById('souscrire_cantine');
    const fields = document.getElementById('cantine_fields');
    if (fields) fields.style.display = (cb && cb.checked) ? 'block' : 'none';
    calculNet();
}

function calculNet() {
    const m = parseFloat(document.getElementById('montant_inscription')?.value) || 0;
    const r = parseFloat(document.getElementById('remise')?.value) || 0;
    const cantineChecked = document.getElementById('souscrire_cantine')?.checked;
    const cantine = cantineChecked ? (parseFloat(document.getElementById('montant_cantine')?.value) || 0) : 0;
    
    const net = Math.max(0, m - r) + cantine;
    const el = document.getElementById('netDisplay');
    if (el) el.textContent = net.toLocaleString('fr-FR');
}
</script>

</body>
</html>