<?php
// admin_paiements.php - Gestion des paiements avec mise à jour automatique des caisses
// RÔLES AUTORISÉS : DAF, GESTIONNAIRE, COMPTABLE

session_start();

// Vérifier si l'utilisateur est connecté
if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// =========================================================
// FONCTIONS (définies avant toute utilisation)
// =========================================================
if (!function_exists('generateNumeroRecu')) {
    function generateNumeroRecu(PDO $pdo): string {
        do {
            $num = 'REC-' . date('Y') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM paiements WHERE numero_recu = ?");
            $stmt->execute([$num]);
        } while ((int) $stmt->fetchColumn() > 0);
        return $num;
    }
}

// =========================================================
// CONFIGURATION UTILISATEUR
// =========================================================
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$user_id = (int)($_SESSION['user_id'] ?? 0);
$user = null;
$role_nom = 'UTILISATEUR';
$user_role_id = 0;

if ($type_utilisateur === 'enseignant') {
    $stmt = $pdo->prepare("SELECT e.*, COALESCE(r.nom_role, 'ENSEIGNANT') AS nom_role, e.id_role
                           FROM enseignants e
                           LEFT JOIN roles r ON e.id_role = r.id_role
                           WHERE e.id_enseignant = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user || (int)($user['actif'] ?? 0) !== 1) {
        header('Location: logout.php');
        exit;
    }
    $role_nom = $user['nom_role'] ?? 'ENSEIGNANT';
    $user_role_id = (int)($user['id_role'] ?? 0);
} elseif ($type_utilisateur === 'personnel') {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user || (int)($user['actif'] ?? 0) !== 1) {
        header('Location: logout.php');
        exit;
    }
    $role_nom = 'PERSONNEL';
} elseif ($type_utilisateur === 'parent') {
    $stmt = $pdo->prepare("SELECT * FROM parents_tuteurs WHERE id_parent = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) {
        header('Location: logout.php');
        exit;
    }
    $role_nom = 'PARENT';
} else {
    $stmt = $pdo->prepare("SELECT u.*, r.nom_role, u.id_role
                           FROM utilisateurs u
                           LEFT JOIN roles r ON u.id_role = r.id_role
                           WHERE u.id_utilisateur = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user || (int)($user['actif'] ?? 0) !== 1) {
        header('Location: logout.php');
        exit;
    }
    $role_nom = $user['nom_role'] ?? 'UTILISATEUR';
    $user_role_id = (int)($user['id_role'] ?? 0);
}

// ===== DÉTERMINER L'URL DU TABLEAU DE BORD =====
if ($role_nom === 'DAF') {
    $dashboard_url = 'admin_daf.php';
} elseif ($role_nom === 'GESTIONNAIRE') {
    $dashboard_url = 'gestionnaire_dashboard.php';
} elseif ($role_nom === 'DIRECTEUR_ETUDES') {
    $dashboard_url = 'directeur_dashboard.php';
} elseif ($role_nom === 'PROMOTEUR') {
    $dashboard_url = 'promoteur_dashboard.php';
} elseif ($role_nom === 'COMPTABLE') {
    $dashboard_url = 'admin_comptable.php';
} else {
    $dashboard_url = 'gestionnaire_dashboard.php';
}

// ===== DÉTECTION DES CLÉS =====
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM eleves LIKE 'id_eleve'");
    $primary_key = $stmt->rowCount() > 0 ? 'id_eleve' : 'id';
} catch (PDOException $e) {
    $primary_key = 'id';
}

// ===== TOKEN CSRF =====
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_token'];

// ===== GESTION DES MESSAGES (via session) =====
if (isset($_SESSION['flash_success'])) {
    $success = $_SESSION['flash_success'];
    unset($_SESSION['flash_success']);
}
if (isset($_SESSION['flash_error'])) {
    $error = $_SESSION['flash_error'];
    unset($_SESSION['flash_error']);
}
if (isset($_SESSION['flash_info'])) {
    $info = $_SESSION['flash_info'];
    unset($_SESSION['flash_info']);
}

// =========================================================
// TRAITEMENTS POST
// =========================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // ===== AJOUT / MODIFICATION =====
    if ($action === 'add_paiement') {
        if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
            die('Erreur de sécurité : token CSRF invalide.');
        }

        $edit_id = (int)($_POST['edit_id'] ?? 0);
        $mode_familial = isset($_POST['mode_familial']) && $_POST['mode_familial'] == '1';
        $famille_id = !empty($_POST['famille_id']) ? (int)$_POST['famille_id'] : 0;
        $id_type_frais = (int)($_POST['id_type_frais'] ?? 0);
        $date_paiement = !empty($_POST['date_paiement']) ? $_POST['date_paiement'] : date('Y-m-d H:i:s');
        $reference_paiement = trim((string)($_POST['reference_paiement'] ?? ''));
        // ----- MOTIF SUPPRIMÉ (on envoie une chaîne vide) -----
        $motif = '';
        $statut = $_POST['statut'] ?? 'valide';
        if (!in_array($statut, ['valide', 'annule', 'partiel', 'impaye'], true)) {
            $statut = 'valide';
        }
        $mode_paiement = $_POST['mode_paiement'] ?? 'ESPECES';
        if (!in_array($mode_paiement, ['ESPECES', 'MOBILE_MONEY', 'VIREMENT', 'CHEQUE'], true)) {
            $mode_paiement = 'ESPECES';
        }
        $recu_par = (int)($_POST['recu_par'] ?? $user_id);
        $remise = (int)($_POST['remise'] ?? 0);
        $id_caisse = !empty($_POST['id_caisse']) ? (int)$_POST['id_caisse'] : null;
        $mois = !empty($_POST['mois']) ? (int)$_POST['mois'] : null;

        $errors = [];

        // Mode familial
        if ($mode_familial && $famille_id > 0) {
            $stmt = $pdo->prepare("SELECT $primary_key AS id_eleve, nom, prenom FROM eleves WHERE id_famille = ? AND statut = 'ACTIF'");
            $stmt->execute([$famille_id]);
            $enfants = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (empty($enfants)) {
                $errors[] = "Cette famille n'a pas d'enfants actifs.";
            }

            $montants_enfants = $_POST['montant_enfant'] ?? [];
            if (count($montants_enfants) != count($enfants)) {
                $errors[] = "Le nombre de montants ne correspond pas au nombre d'enfants.";
            }

            foreach ($montants_enfants as $m) {
                if ((float)$m < 0) {
                    $errors[] = "Les montants doivent être positifs ou nuls.";
                    break;
                }
            }

            if (empty($errors)) {
                try {
                    $pdo->beginTransaction();
                    foreach ($enfants as $index => $enfant) {
                        $montant = (float)($montants_enfants[$index] ?? 0);
                        if ($montant <= 0) continue;

                        $numero_recu = generateNumeroRecu($pdo);
                        $stmt = $pdo->prepare("INSERT INTO paiements 
                            (numero_recu, id_eleve, id_type_frais, montant_paye, montant_total, date_paiement, 
                            reference_paiement, motif, statut, mode_paiement, recu_par, remise, 
                            id_famille, id_caisse, mois, reste, id_roles)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                        
                        $stmt->execute([
                            $numero_recu,
                            $enfant['id_eleve'],
                            $id_type_frais,
                            $montant,
                            $montant,
                            $date_paiement,
                            $reference_paiement,
                            $motif,
                            $statut,
                            $mode_paiement,
                            $recu_par,
                            $remise,
                            $famille_id,
                            $id_caisse,
                            $mois,
                            0,
                            $user_role_id
                        ]);

                        if ($id_caisse > 0 && $montant > 0) {
                            $pdo->prepare("UPDATE caisses SET solde_actuel = solde_actuel + ? WHERE id_caisse = ?")
                                ->execute([$montant, $id_caisse]);
                        }
                    }
                    $pdo->commit();
                    $_SESSION['flash_success'] = "✅ Paiements familiaux enregistrés avec succès (" . count($enfants) . " enfants).";
                    header('Location: admin_paiements.php');
                    exit;
                } catch (Exception $e) {
                    $pdo->rollBack();
                    $_SESSION['flash_error'] = "Erreur lors de l'enregistrement familial : " . $e->getMessage();
                    header('Location: admin_paiements.php');
                    exit;
                }
            } else {
                $_SESSION['flash_error'] = implode("<br>", $errors);
                header('Location: admin_paiements.php');
                exit;
            }
        } else {
            // Mode normal
            $eleve_id = (int)($_POST['eleve_id'] ?? 0);
            $montant_paye = (float) str_replace(',', '.', $_POST['montant_paye'] ?? '0');
            $montant_total = (float) str_replace(',', '.', $_POST['montant_total'] ?? '0');
            $reste = (float) str_replace(',', '.', $_POST['reste'] ?? '0');

            if ($eleve_id <= 0) $errors[] = "Veuillez sélectionner un élève.";
            if ($montant_paye < 0) $errors[] = "Le montant payé ne peut pas être négatif.";
            if ($montant_total <= 0) $montant_total = $montant_paye;
            if ($reste == 0 && $montant_total > 0) {
                $reste = max(0, $montant_total - $montant_paye);
            }

            if ($eleve_id > 0) {
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM eleves WHERE $primary_key = ?");
                $stmt->execute([$eleve_id]);
                if ((int)$stmt->fetchColumn() == 0) $errors[] = "L'élève sélectionné n'existe pas.";
            }

            if ($id_caisse !== null && $id_caisse > 0) {
                $stmt = $pdo->prepare("SELECT id_caisse, solde_actuel FROM caisses WHERE id_caisse = ? AND actif = 1");
                $stmt->execute([$id_caisse]);
                $caisse = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$caisse) $errors[] = "La caisse sélectionnée n'existe pas ou est inactive.";
            }

            if (empty($errors)) {
                try {
                    $pdo->beginTransaction();

                    if ($edit_id > 0) {
                        // MODIFICATION
                        $stmt = $pdo->prepare("SELECT montant_paye, id_caisse FROM paiements WHERE id_paiement = ?");
                        $stmt->execute([$edit_id]);
                        $old = $stmt->fetch(PDO::FETCH_ASSOC);
                        if (!$old) throw new Exception("Paiement introuvable.");

                        $stmt = $pdo->prepare("UPDATE paiements SET 
                            id_eleve = ?, id_type_frais = ?, montant_paye = ?, montant_total = ?,
                            date_paiement = ?, reference_paiement = ?, motif = ?, statut = ?,
                            mode_paiement = ?, recu_par = ?, remise = ?, numero_recu = ?,
                            id_famille = ?, id_caisse = ?, mois = ?, reste = ?
                            WHERE id_paiement = ?");
                        
                        $stmt->execute([
                            $eleve_id, $id_type_frais, $montant_paye, $montant_total,
                            $date_paiement, $reference_paiement, $motif, $statut,
                            $mode_paiement, $recu_par, $remise, $_POST['numero_recu'] ?? '',
                            $famille_id, $id_caisse, $mois, $reste, $edit_id
                        ]);

                        if ($old['id_caisse'] != $id_caisse && $old['id_caisse'] > 0 && $id_caisse > 0) {
                            $pdo->prepare("UPDATE caisses SET solde_actuel = solde_actuel - ? WHERE id_caisse = ?")
                                ->execute([$old['montant_paye'], $old['id_caisse']]);
                            $pdo->prepare("UPDATE caisses SET solde_actuel = solde_actuel + ? WHERE id_caisse = ?")
                                ->execute([$montant_paye, $id_caisse]);
                        } elseif ($id_caisse > 0 && $old['id_caisse'] == $id_caisse) {
                            $diff = $montant_paye - $old['montant_paye'];
                            if ($diff != 0) {
                                $pdo->prepare("UPDATE caisses SET solde_actuel = solde_actuel + ? WHERE id_caisse = ?")
                                    ->execute([$diff, $id_caisse]);
                            }
                        }

                        $_SESSION['flash_success'] = "Paiement mis à jour avec succès.";
                    } else {
                        // NOUVEAU PAIEMENT
                        $numero_recu = !empty($_POST['numero_recu']) ? $_POST['numero_recu'] : generateNumeroRecu($pdo);
                        
                        $stmt = $pdo->prepare("INSERT INTO paiements 
                            (numero_recu, id_eleve, id_type_frais, montant_paye, montant_total, date_paiement, 
                            reference_paiement, motif, statut, mode_paiement, recu_par, remise, 
                            id_famille, id_caisse, mois, reste, id_roles)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                        
                        $stmt->execute([
                            $numero_recu, $eleve_id, $id_type_frais, $montant_paye, $montant_total,
                            $date_paiement, $reference_paiement, $motif, $statut,
                            $mode_paiement, $recu_par, $remise,
                            $famille_id, $id_caisse, $mois, $reste, $user_role_id
                        ]);

                        if ($id_caisse > 0 && $montant_paye > 0) {
                            $pdo->prepare("UPDATE caisses SET solde_actuel = solde_actuel + ? WHERE id_caisse = ?")
                                ->execute([$montant_paye, $id_caisse]);
                        }
                        
                        $_SESSION['flash_success'] = "✅ Paiement enregistré avec succès. Reçu N° $numero_recu.";
                    }

                    $pdo->commit();
                    header('Location: admin_paiements.php');
                    exit;
                } catch (Exception $e) {
                    $pdo->rollBack();
                    $_SESSION['flash_error'] = "Erreur lors de l'enregistrement : " . $e->getMessage();
                    header('Location: admin_paiements.php');
                    exit;
                }
            } else {
                $_SESSION['flash_error'] = implode("<br>", $errors);
                header('Location: admin_paiements.php');
                exit;
            }
        }
    }

    // ===== SUPPRESSION =====
    if ($action === 'delete_paiement') {
        if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
            die('Erreur de sécurité : token CSRF invalide.');
        }
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) {
            try {
                $pdo->beginTransaction();
                $stmt = $pdo->prepare("SELECT montant_paye, id_caisse FROM paiements WHERE id_paiement = ?");
                $stmt->execute([$id]);
                $paiement = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($paiement && $paiement['id_caisse'] > 0) {
                    $pdo->prepare("UPDATE caisses SET solde_actuel = solde_actuel - ? WHERE id_caisse = ?")
                        ->execute([$paiement['montant_paye'], $paiement['id_caisse']]);
                }
                $pdo->prepare("DELETE FROM paiements WHERE id_paiement = ?")->execute([$id]);
                $pdo->commit();
                $_SESSION['flash_info'] = "Le paiement a été supprimé.";
                header('Location: admin_paiements.php');
                exit;
            } catch (Exception $e) {
                $pdo->rollBack();
                $_SESSION['flash_error'] = "Erreur lors de la suppression : " . $e->getMessage();
                header('Location: admin_paiements.php');
                exit;
            }
        }
    }
}

// =========================================================
// CHARGEMENT DES DONNÉES POUR L'AFFICHAGE
// =========================================================

// Charger les caisses
$caisses = [];
try {
    $caisses = $pdo->query("SELECT * FROM caisses WHERE actif = 1 ORDER BY nom")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $caisses = [];
}

// Charger les élèves avec leurs classes et niveaux pour l'affichage
$eleves = [];
try {
    $eleves = $pdo->query("
        SELECT e.$primary_key AS id_eleve, e.nom, e.prenom, e.matricule, e.id_famille,
               c.libelle AS classe_libelle, c.id_classe,
               n.libelle AS niveau_libelle, n.id_niveau
        FROM eleves e
        LEFT JOIN classes c ON e.id_classe = c.id_classe
        LEFT JOIN niveaux n ON c.id_niveau = n.id_niveau
        WHERE e.statut = 'ACTIF'
        ORDER BY e.nom, e.prenom
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $eleves = [];
}

// Charger les classes et niveaux pour les filtres
$classes = [];
$niveaux = [];
try {
    $classes = $pdo->query("SELECT c.*, n.libelle as niveau_libelle FROM classes c LEFT JOIN niveaux n ON n.id_niveau = c.id_niveau ORDER BY c.libelle")->fetchAll(PDO::FETCH_ASSOC);
    $niveaux = $pdo->query("SELECT * FROM niveaux ORDER BY libelle")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $classes = [];
    $niveaux = [];
}

// Charger les types de frais
$types_frais = [];
try {
    $stmt = $pdo->query("SELECT * FROM types_frais ORDER BY libelle");
    if ($stmt) {
        $types_frais = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (PDOException $e) {
    $types_frais = [];
}

// Charger les familles
$familles = [];
try {
    $stmt = $pdo->query("SHOW TABLES LIKE 'familles'");
    if ($stmt && $stmt->rowCount() > 0) {
        $familles = $pdo->query("SELECT * FROM familles ORDER BY nom_famille")->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (PDOException $e) {
    $familles = [];
}

// ===== FILTRES ET RECHERCHE =====
$search = trim((string)($_GET['search'] ?? ''));
$f_eleve = (int)($_GET['eleve'] ?? 0);
$f_caisse = (int)($_GET['caisse'] ?? 0);
$f_statut = $_GET['statut'] ?? '';
$f_date_debut = $_GET['date_debut'] ?? '';
$f_date_fin = $_GET['date_fin'] ?? '';

$query = "SELECT p.*, e.nom, e.prenom, e.matricule, c.nom as caisse_nom,
                 cls.libelle as classe_libelle, nv.libelle as niveau_libelle
          FROM paiements p
          LEFT JOIN eleves e ON e.$primary_key = p.id_eleve
          LEFT JOIN classes cls ON e.id_classe = cls.id_classe
          LEFT JOIN niveaux nv ON cls.id_niveau = nv.id_niveau
          LEFT JOIN caisses c ON c.id_caisse = p.id_caisse
          WHERE 1=1";
$params = [];

if ($search !== '') {
    $query .= " AND (e.nom LIKE ? OR e.prenom LIKE ? OR e.matricule LIKE ? OR p.numero_recu LIKE ? OR p.reference_paiement LIKE ?)";
    $params[] = "%$search%";
    $params[] = "%$search%";
    $params[] = "%$search%";
    $params[] = "%$search%";
    $params[] = "%$search%";
}
if ($f_eleve > 0) {
    $query .= " AND p.id_eleve = ?";
    $params[] = $f_eleve;
}
if ($f_caisse > 0) {
    $query .= " AND p.id_caisse = ?";
    $params[] = $f_caisse;
}
if ($f_statut !== '' && in_array($f_statut, ['valide', 'annule', 'partiel', 'impaye'], true)) {
    $query .= " AND p.statut = ?";
    $params[] = $f_statut;
}
if ($f_date_debut !== '') {
    $query .= " AND DATE(p.date_paiement) >= ?";
    $params[] = $f_date_debut;
}
if ($f_date_fin !== '') {
    $query .= " AND DATE(p.date_paiement) <= ?";
    $params[] = $f_date_fin;
}
$query .= " ORDER BY p.id_paiement DESC";

$stmt = $pdo->prepare($query);
$stmt->execute($params);
$paiements = $stmt->fetchAll(PDO::FETCH_ASSOC);

// ===== STATISTIQUES =====
$total_paiements = (float) $pdo->query("SELECT COALESCE(SUM(montant_paye),0) FROM paiements WHERE statut = 'valide'")->fetchColumn();
$nb_paiements = (int) $pdo->query("SELECT COUNT(*) FROM paiements WHERE statut = 'valide'")->fetchColumn();

// ===== GESTION DU MODE ÉDITION (préremplissage) =====
$edit_data = null;
if (isset($_GET['edit']) && $_GET['edit'] > 0) {
    $edit_id = (int)$_GET['edit'];
    $stmt = $pdo->prepare("SELECT * FROM paiements WHERE id_paiement = ?");
    $stmt->execute([$edit_id]);
    $edit_data = $stmt->fetch(PDO::FETCH_ASSOC);
}

// ===== PRÉPARER LES DONNÉES POUR LE JAVASCRIPT =====
$eleves_json = [];
foreach ($eleves as $e) {
    $eleves_json[] = [
        'id' => $e['id_eleve'],
        'nom' => $e['nom'],
        'prenom' => $e['prenom'],
        'matricule' => $e['matricule'],
        'classe' => $e['classe_libelle'] ?? '',
        'niveau' => $e['niveau_libelle'] ?? '',
        'id_famille' => $e['id_famille'] ?? 0
    ];
}
$eleves_json = json_encode($eleves_json);

// =========================================================
// DÉBUT DU HTML
// =========================================================
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestion des Paiements</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        /* === STYLES (identiques à l'original) === */
        :root {
            --primary: #0F172A;
            --primary-light: #1E293B;
            --secondary: #3B82F6;
            --secondary-hover: #2563EB;
            --gold: #FBBF24;
            --success: #22C55E;
            --danger: #EF4444;
            --warning: #F59E0B;
            --info: #60A5FA;
            --surface: #F8FAFC;
            --white: #FFFFFF;
            --text: #0F172A;
            --text-light: #64748B;
            --border: #E2E8F0;
            --shadow-sm: 0 1px 2px rgba(0,0,0,0.05);
            --shadow: 0 4px 20px rgba(15,23,42,0.08);
            --shadow-lg: 0 10px 40px rgba(15,23,42,0.12);
            --radius: 12px;
            --radius-sm: 8px;
            --transition: all 0.25s ease;
        }

        * { margin:0; padding:0; box-sizing:border-box; font-family:'Inter',sans-serif; }
        body { display:flex; background:#F1F5F9; color:var(--text); min-height:100vh; }
        .sidebar { width:260px; background:var(--primary); color:var(--white); padding:0; position:fixed; height:100vh; display:flex; flex-direction:column; justify-content:space-between; box-shadow:4px 0 20px rgba(0,0,0,0.25); z-index:1000; overflow-y:auto; }
        .sidebar .brand { padding:28px 24px 20px; border-bottom:1px solid rgba(255,255,255,0.06); display:flex; align-items:center; gap:14px; font-size:20px; font-weight:700; }
        .sidebar .brand img { height:44px; width:44px; border-radius:50%; object-fit:cover; border:2px solid var(--gold); background:var(--white); }
        .sidebar .brand .brand-text { letter-spacing:-0.5px; background:linear-gradient(135deg,var(--gold),#FCD34D); -webkit-background-clip:text; -webkit-text-fill-color:transparent; background-clip:text; }
        .sidebar ul { list-style:none; padding:16px 12px; flex:1; }
        .sidebar ul li { margin-bottom:2px; }
        .sidebar ul li a { display:flex; align-items:center; gap:14px; padding:12px 16px; color:#94A3B8; text-decoration:none; border-radius:var(--radius-sm); font-size:14px; font-weight:500; transition:var(--transition); position:relative; }
        .sidebar ul li a i { width:22px; text-align:center; font-size:16px; }
        .sidebar ul li a:hover { background:rgba(255,255,255,0.06); color:var(--white); }
        .sidebar ul li a.active { background:rgba(59,130,246,0.15); color:var(--gold); box-shadow:inset 3px 0 0 var(--gold); }
        .sidebar ul li a.active i { color:var(--gold); }
        .logout-btn { margin:16px 20px 24px; padding:12px; background:rgba(239,68,68,0.12); color:var(--white); text-align:center; text-decoration:none; border-radius:var(--radius-sm); display:flex; align-items:center; justify-content:center; gap:10px; transition:var(--transition); border:1px solid rgba(239,68,68,0.2); font-weight:500; font-size:14px; }
        .logout-btn:hover { background:var(--danger); border-color:var(--danger); color:white; }
        .main { margin-left:260px; flex:1; padding:28px 32px 40px; min-height:100vh; }
        .topbar { display:flex; justify-content:space-between; align-items:center; padding-bottom:24px; border-bottom:1px solid var(--border); margin-bottom:28px; flex-wrap:wrap; gap:16px; }
        .topbar h1 { font-size:26px; font-weight:700; letter-spacing:-0.5px; display:flex; align-items:center; gap:12px; color:var(--primary); }
        .topbar h1 i { color:var(--secondary); background:rgba(59,130,246,0.10); padding:8px 10px; border-radius:var(--radius-sm); }
        .user-info { display:flex; align-items:center; gap:16px; }
        .user-info .avatar { width:44px; height:44px; border-radius:50%; background:linear-gradient(135deg,var(--secondary),#1D4ED8); color:white; display:flex; align-items:center; justify-content:center; font-weight:700; font-size:18px; text-transform:uppercase; box-shadow:0 2px 8px rgba(59,130,246,0.3); }
        .user-info .name { font-weight:600; font-size:15px; }
        .user-info .role { font-size:13px; color:var(--text-light); font-weight:500; }
        .alert { padding:16px 20px; border-radius:var(--radius); margin-bottom:24px; font-weight:500; display:flex; align-items:center; gap:12px; border-left:5px solid; box-shadow:var(--shadow-sm); }
        .alert-success { background:#F0FDF4; border-left-color:var(--success); color:#166534; }
        .alert-error { background:#FEF2F2; border-left-color:var(--danger); color:#991B1B; }
        .alert-info { background:#EFF6FF; border-left-color:var(--info); color:#1E3A8A; }
        .alert i { font-size:20px; }
        .stats-row { display:grid; grid-template-columns:repeat(auto-fit,minmax(200px,1fr)); gap:20px; margin-bottom:32px; }
        .stat-card { background:var(--white); border-radius:var(--radius); padding:20px 24px; display:flex; align-items:center; gap:18px; box-shadow:var(--shadow); border:1px solid var(--border); transition:var(--transition); }
        .stat-card:hover { transform:translateY(-3px); box-shadow:var(--shadow-lg); }
        .stat-card .icon { width:52px; height:52px; border-radius:50%; background:rgba(59,130,246,0.10); color:var(--secondary); display:flex; align-items:center; justify-content:center; font-size:22px; flex-shrink:0; }
        .stat-card .value { font-size:24px; font-weight:700; color:var(--primary); line-height:1.2; }
        .stat-card .label { font-size:13px; color:var(--text-light); font-weight:500; }
        .search-bar { background:var(--white); border-radius:var(--radius); padding:20px 24px; margin-bottom:28px; box-shadow:var(--shadow); border:1px solid var(--border); }
        .search-form { display:flex; flex-wrap:wrap; align-items:flex-end; gap:16px 20px; }
        .search-form .form-group { display:flex; flex-direction:column; gap:4px; flex:1 1 160px; min-width:140px; }
        .search-form .form-group label { font-size:13px; font-weight:600; color:var(--text-light); display:flex; align-items:center; gap:6px; }
        .search-form .form-group label i { font-size:14px; color:var(--secondary); }
        .search-form .form-group input, .search-form .form-group select { padding:10px 14px; border:1px solid var(--border); border-radius:var(--radius-sm); font-size:14px; background:var(--surface); transition:var(--transition); outline:none; color:var(--text); width:100%; }
        .search-form .form-group input:focus, .search-form .form-group select:focus { border-color:var(--secondary); box-shadow:0 0 0 3px rgba(59,130,246,0.15); background:var(--white); }
        .btn { padding:10px 20px; border:none; border-radius:var(--radius-sm); font-weight:600; font-size:14px; cursor:pointer; transition:var(--transition); display:inline-flex; align-items:center; gap:8px; text-decoration:none; color:var(--white); background:var(--secondary); }
        .btn:hover { background:var(--secondary-hover); transform:scale(1.02); }
        .btn-search { background:var(--secondary); color:white; }
        .btn-search:hover { background:var(--secondary-hover); }
        .btn-add { background:var(--success); }
        .btn-add:hover { background:#16A34A; }
        .btn-repartir { background:var(--warning); color:var(--text); }
        .btn-repartir:hover { background:#D97706; color:white; }
        .actions-bar { display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:16px; margin-bottom:20px; }
        .actions-bar h2 { font-size:20px; font-weight:600; display:flex; align-items:center; gap:10px; }
        .actions-bar h2 i { color:var(--secondary); }
        .table-container { background:var(--white); border-radius:var(--radius); box-shadow:var(--shadow); border:1px solid var(--border); overflow:hidden; }
        .table-wrapper { overflow-x:auto; padding:4px 0; }
        table { width:100%; border-collapse:collapse; font-size:14px; }
        table thead { background:var(--surface); border-bottom:2px solid var(--border); }
        table thead th { padding:16px 18px; text-align:left; font-weight:600; color:var(--text-light); text-transform:uppercase; font-size:12px; letter-spacing:0.3px; }
        table tbody td { padding:14px 18px; border-bottom:1px solid var(--border); vertical-align:middle; }
        table tbody tr:last-child td { border-bottom:none; }
        table tbody tr:hover { background:#FAFBFC; }
        .badge-statut { padding:5px 14px; border-radius:30px; font-size:12px; font-weight:600; display:inline-block; }
        .statut-valide { background:#DCFCE7; color:#166534; }
        .statut-annule { background:#FEE2E2; color:#991B1B; }
        .statut-partiel { background:#FEF3C7; color:#92400E; }
        .statut-impaye { background:#FEE2E2; color:#991B1B; }
        .empty-state { text-align:center; padding:60px 20px; color:var(--text-light); }
        .empty-state i { font-size:56px; color:#CBD5E1; margin-bottom:16px; }
        .empty-state h3 { font-weight:500; font-size:18px; }
        .actions-cell { display:flex; gap:8px; flex-wrap:wrap; }
        .actions-cell a, .actions-cell button { background:var(--surface); color:var(--text-light); padding:6px 10px; border-radius:50%; transition:var(--transition); border:none; cursor:pointer; }
        .actions-cell a:hover, .actions-cell button:hover { transform:scale(1.1); }
        .btn-edit:hover { background:#DBEAFE !important; color:#1E40AF !important; }
        .btn-delete:hover { background:#FEE2E2 !important; color:var(--danger) !important; }
        .modal { display:none; position:fixed; inset:0; background:rgba(15,23,42,0.5); backdrop-filter:blur(4px); justify-content:center; align-items:center; z-index:2000; padding:20px; animation:fadeIn 0.25s ease; }
        .modal.active { display:flex; }
        @keyframes fadeIn { from { opacity:0; transform:scale(0.96); } to { opacity:1; transform:scale(1); } }
        .modal-content { background:var(--white); border-radius:var(--radius); max-width:800px; width:100%; max-height:90vh; overflow-y:auto; padding:32px 36px; box-shadow:var(--shadow-lg); position:relative; }
        .modal-header { display:flex; justify-content:space-between; align-items:center; margin-bottom:24px; padding-bottom:16px; border-bottom:1px solid var(--border); }
        .modal-header h2 { font-size:22px; font-weight:700; display:flex; align-items:center; gap:12px; color:var(--primary); }
        .modal-header h2 i { color:var(--secondary); }
        .modal-close { background:none; border:none; font-size:28px; line-height:1; cursor:pointer; color:var(--text-light); transition:var(--transition); padding:0 8px; }
        .modal-close:hover { color:var(--danger); transform:rotate(90deg); }
        .modal form { display:flex; flex-direction:column; gap:18px; }
        .modal .form-row { display:grid; grid-template-columns:1fr 1fr; gap:16px; }
        @media (max-width:600px) { .modal .form-row { grid-template-columns:1fr; } }
        .modal .form-group { display:flex; flex-direction:column; gap:4px; }
        .modal .form-group label { font-size:14px; font-weight:600; color:var(--text); }
        .modal .form-group label i { color:var(--secondary); width:18px; }
        .modal .form-group input, .modal .form-group select, .modal .form-group textarea { padding:10px 14px; border:1px solid var(--border); border-radius:var(--radius-sm); font-size:14px; transition:var(--transition); background:var(--surface); width:100%; }
        .modal .form-group input:focus, .modal .form-group select:focus, .modal .form-group textarea:focus { border-color:var(--secondary); box-shadow:0 0 0 3px rgba(59,130,246,0.12); background:var(--white); outline:none; }
        .btn-submit { padding:12px 28px; background:var(--secondary); color:white; border:none; border-radius:var(--radius-sm); font-weight:700; font-size:16px; cursor:pointer; transition:var(--transition); align-self:flex-start; margin-top:8px; display:inline-flex; align-items:center; gap:8px; }
        .btn-submit:hover { background:var(--secondary-hover); transform:scale(1.02); box-shadow:0 4px 12px rgba(59,130,246,0.3); }
        .enfant-item { display:flex; align-items:center; gap:12px; padding:8px 0; border-bottom:1px solid var(--border); }
        .enfant-item .enfant-nom { flex:1; font-weight:500; }
        .enfant-item .enfant-input { width:150px; }
        .enfants-section { background:var(--surface); padding:12px 16px; border-radius:var(--radius-sm); margin-top:8px; }
        .checkbox-label { display:flex; align-items:center; gap:8px; cursor:pointer; }
        .toggle-familial { margin-bottom:12px; }
        #eleveInfos { margin-top:5px; font-size:13px; color:var(--text-light); }

        /* ===== STYLES POUR LA RECHERCHE ===== */
        .search-eleve-wrapper {
            position: relative;
        }
        .suggestions-box {
            position: absolute;
            top: 100%;
            left: 0;
            right: 0;
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 0 0 var(--radius-sm) var(--radius-sm);
            max-height: 200px;
            overflow-y: auto;
            z-index: 1000;
            box-shadow: var(--shadow);
            display: none;
        }
        .suggestions-box .suggestion-item {
            padding: 8px 14px;
            cursor: pointer;
            border-bottom: 1px solid var(--border);
            transition: var(--transition);
        }
        .suggestions-box .suggestion-item:last-child {
            border-bottom: none;
        }
        .suggestions-box .suggestion-item:hover {
            background: var(--surface);
        }
        .suggestions-box .suggestion-item .detail {
            font-size: 12px;
            color: var(--text-light);
        }
        .champ-lecture {
            background: #F1F5F9;
            cursor: not-allowed;
        }

        @media (max-width:768px) {
            .sidebar { width:72px; overflow:hidden; }
            .sidebar .brand .brand-text, .sidebar ul li a span, .sidebar .logout-btn span { display:none; }
            .sidebar ul li a { justify-content:center; padding:14px 0; }
            .sidebar ul li a i { font-size:22px; margin:0; }
            .sidebar .brand { justify-content:center; padding:16px 0; }
            .sidebar .brand img { height:40px; width:40px; }
            .logout-btn { padding:12px 0; margin:12px 12px 16px; font-size:0; }
            .logout-btn i { font-size:20px; }
            .main { margin-left:72px; padding:20px 16px; }
            .topbar h1 { font-size:20px; }
            .stats-row { grid-template-columns:1fr 1fr; }
            .search-form { flex-direction:column; align-items:stretch; }
            .search-form .form-group { flex:1 1 auto; min-width:auto; }
            .actions-bar { flex-direction:column; align-items:stretch; }
            .actions-bar > div { display:flex; flex-wrap:wrap; gap:8px; }
        }
        @media (max-width:480px) { .stats-row { grid-template-columns:1fr; } }
    </style>
</head>
<body>

<!-- SIDEBAR -->
<aside class="sidebar">
    <div>
        <div class="brand"><img src="de.jpg" alt="Logo"> <span class="brand-text">CSHA</span></div>
        <ul>
            <li><a href="<?= htmlspecialchars((string)$dashboard_url) ?>"><i class="fas fa-home"></i> Tableau de bord</a></li>
            <li><a href="admin_inscriptions.php"><i class="fas fa-clipboard-list"></i> Inscriptions</a></li>
            <li><a href="admin_liste_eleves.php"><i class="fas fa-users"></i> Élèves</a></li>
            <li><a href="admin_paiements.php" class="active"><i class="fas fa-money-bill-wave"></i> Paiements</a></li>
            <li><a href="admin_impayes.php"><i class="fas fa-chart-pie"></i> Impayés</a></li>
        </ul>
    </div>
    <a href="logout.php" class="logout-btn"><i class="fas fa-sign-out-alt"></i> Déconnexion</a>
</aside>

<!-- MAIN -->
<main class="main">
    <!-- TOPBAR -->
    <div class="topbar">
        <h1><i class="fas fa-money-bill-wave"></i> Gestion des Paiements</h1>
        <div class="user-info">
            <div class="avatar"><?= htmlspecialchars((string)strtoupper((string)substr((string)($user['prenom'] ?? 'U'), 0, 1))) ?></div>
            <div>
                <div class="name"><?= htmlspecialchars((string)trim(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? 'Utilisateur'))) ?></div>
                <div class="role"><?= htmlspecialchars((string)($role_nom ?? 'Gestionnaire')) ?></div>
            </div>
        </div>
    </div>

    <!-- Messages -->
    <?php if (isset($success)): ?><div class="alert alert-success"><i class="fas fa-check-circle"></i> <?= $success ?></div><?php endif; ?>
    <?php if (isset($error)): ?><div class="alert alert-error"><i class="fas fa-exclamation-circle"></i> <?= $error ?></div><?php endif; ?>
    <?php if (isset($info)): ?><div class="alert alert-info"><i class="fas fa-info-circle"></i> <?= $info ?></div><?php endif; ?>

    <!-- Statistiques -->
    <div class="stats-row">
        <div class="stat-card">
            <div class="icon"><i class="fas fa-receipt"></i></div>
            <div><div class="value"><?= $nb_paiements ?></div><div class="label">Total paiements</div></div>
        </div>
        <div class="stat-card">
            <div class="icon" style="background:rgba(34,197,94,0.1); color:var(--success);"><i class="fas fa-hand-holding-usd"></i></div>
            <div><div class="value"><?= number_format($total_paiements, 0, ',', ' ') ?> F</div><div class="label">Montant total encaissé</div></div>
        </div>
    </div>

    <!-- FILTRES ET RECHERCHE -->
    <div class="search-bar">
        <form method="GET" action="admin_paiements.php" class="search-form">
            <div class="form-group">
                <label><i class="fas fa-search"></i> Recherche</label>
                <input type="text" name="search" value="<?= htmlspecialchars((string)$search) ?>" placeholder="Nom, prénom, matricule, reçu...">
            </div>
            <div class="form-group">
                <label><i class="fas fa-user-graduate"></i> Élève</label>
                <select name="eleve">
                    <option value="">Tous</option>
                    <?php foreach ($eleves as $e): ?>
                        <option value="<?= (int)$e['id_eleve'] ?>" <?= $f_eleve == $e['id_eleve'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars((string)($e['nom'] . ' ' . $e['prenom'] . ' (' . $e['matricule'] . ')')) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label><i class="fas fa-cash-register"></i> Caisse</label>
                <select name="caisse">
                    <option value="">Toutes</option>
                    <?php foreach ($caisses as $c): ?>
                        <option value="<?= (int)$c['id_caisse'] ?>" <?= $f_caisse == $c['id_caisse'] ? 'selected' : '' ?>><?= htmlspecialchars((string)$c['nom']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label><i class="fas fa-filter"></i> Statut</label>
                <select name="statut">
                    <option value="">Tous</option>
                    <option value="valide" <?= $f_statut == 'valide' ? 'selected' : '' ?>>Valide</option>
                    <option value="annule" <?= $f_statut == 'annule' ? 'selected' : '' ?>>Annulé</option>
                    <option value="partiel" <?= $f_statut == 'partiel' ? 'selected' : '' ?>>Partiel</option>
                    <option value="impaye" <?= $f_statut == 'impaye' ? 'selected' : '' ?>>Impayé</option>
                </select>
            </div>
            <div class="form-group">
                <label><i class="fas fa-calendar"></i> Date début</label>
                <input type="date" name="date_debut" value="<?= htmlspecialchars((string)$f_date_debut) ?>">
            </div>
            <div class="form-group">
                <label><i class="fas fa-calendar"></i> Date fin</label>
                <input type="date" name="date_fin" value="<?= htmlspecialchars((string)$f_date_fin) ?>">
            </div>
            <button type="submit" class="btn btn-search"><i class="fas fa-search"></i> Filtrer</button>
            <a href="admin_paiements.php" class="btn" style="background:var(--text-light);color:white;"><i class="fas fa-times"></i> Réinitialiser</a>
        </form>
    </div>

    <!-- ACTIONS -->
    <div class="actions-bar">
        <h2><i class="fas fa-list"></i> Liste des Paiements <span style="color:var(--text-light);font-weight:normal;font-size:14px;">(<?= count($paiements) ?>)</span></h2>
        <button type="button" class="btn btn-add" id="openModalBtn"><i class="fas fa-plus"></i> Nouveau paiement</button>
    </div>

    <!-- TABLEAU -->
    <div class="table-container">
        <div class="table-wrapper">
            <?php if (empty($paiements)): ?>
                <div class="empty-state"><i class="fas fa-receipt"></i><h3>Aucun paiement trouvé</h3></div>
            <?php else: ?>
                <table>
                    <thead>
                        <tr>
                            <th>N° Reçu</th>
                            <th>Élève</th>
                            <th>Niveau</th>
                            <th>Classe</th>
                            <th>Type frais</th>
                            <th>Montant</th>
                            <th>Mode</th>
                            <th>Date</th>
                            <th>Caisse</th>
                            <th>Statut</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($paiements as $p): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars((string)($p['numero_recu'] ?? $p['reference_paiement'] ?? '-')) ?></strong></td>
                                <td><?= htmlspecialchars((string)(($p['nom'] ?? '') . ' ' . ($p['prenom'] ?? ''))) ?><br><small style="color:var(--text-light);"><?= htmlspecialchars((string)($p['matricule'] ?? '')) ?></small></td>
                                <td><?= htmlspecialchars((string)($p['niveau_libelle'] ?? '-')) ?></td>
                                <td><?= htmlspecialchars((string)($p['classe_libelle'] ?? '-')) ?></td>
                                <td><?= htmlspecialchars((string)($p['id_type_frais'] > 0 ? 'Frais #' . $p['id_type_frais'] : '-')) ?></td>
                                <td class="montant-cell"><?= number_format((float)$p['montant_paye'], 0, ',', ' ') ?> F</td>
                                <td><span style="font-size:11px;"><?= htmlspecialchars((string)$p['mode_paiement']) ?></span></td>
                                <td><?= date('d/m/Y H:i', strtotime($p['date_paiement'])) ?></td>
                                <td><?= htmlspecialchars((string)($p['caisse_nom'] ?? '-')) ?></td>
                                <td>
                                    <span class="badge-statut statut-<?= htmlspecialchars((string)$p['statut']) ?>">
                                        <?= htmlspecialchars((string)strtoupper($p['statut'] ?? 'VALIDE')) ?>
                                    </span>
                                </td>
                                <td>
                                    <div class="actions-cell">
                                        <a href="?edit=<?= (int)$p['id_paiement'] ?>" class="btn-edit" title="Modifier"><i class="fas fa-edit"></i></a>
                                        <form method="POST" style="display:inline;" onsubmit="return confirm('Supprimer ce paiement ?')">
                                            <input type="hidden" name="action" value="delete_paiement">
                                            <input type="hidden" name="id" value="<?= (int)$p['id_paiement'] ?>">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string)$csrf_token) ?>">
                                            <button type="submit" class="btn-delete" title="Supprimer"><i class="fas fa-trash-alt"></i></button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </div>
</main>

<!-- ===== MODAL AJOUT / MODIFICATION ===== -->
<div class="modal <?= $edit_data ? 'active' : '' ?>" id="paiementModal">
    <div class="modal-content">
        <div class="modal-header">
            <h2><i class="fas fa-edit"></i> <span id="modalTitle"><?= $edit_data ? 'Modifier le Paiement' : 'Nouveau Paiement' ?></span></h2>
            <button type="button" class="modal-close" id="closeModalBtn">&times;</button>
        </div>
        <form method="POST" action="admin_paiements.php" id="paiementForm">
            <input type="hidden" name="action" value="add_paiement">
            <input type="hidden" name="edit_id" id="edit_id" value="<?= $edit_data ? (int)$edit_data['id_paiement'] : 0 ?>">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string)$csrf_token) ?>">
            <input type="hidden" name="mode_familial" id="mode_familial" value="0">
            <!-- Champ caché pour l'ID de l'élève -->
            <input type="hidden" name="eleve_id" id="eleve_id" value="<?= $edit_data ? (int)$edit_data['id_eleve'] : 0 ?>">

            <!-- Mode familial : toggle -->
            <div class="form-group toggle-familial">
                <label class="checkbox-label">
                    <input type="checkbox" id="toggleFamilial" <?= $edit_data ? 'disabled' : '' ?>>
                    <i class="fas fa-users"></i> Paiement familial (répartir entre les enfants)
                </label>
            </div>

            <!-- Section normale (élève unique) -->
            <div id="normalSection" class="<?= $edit_data ? '' : '' ?>">
                <!-- Recherche élève -->
                <div class="form-row">
                    <div class="form-group search-eleve-wrapper">
                        <label><i class="fas fa-user-graduate"></i> Nom de l'élève *</label>
                        <input type="text" id="recherche_eleve" placeholder="Tapez le nom, prénom ou matricule..." autocomplete="off" required>
                        <div id="suggestions" class="suggestions-box"></div>
                        <div id="eleveInfos" style="margin-top:6px; font-size:13px; color:var(--text-light);"></div>
                    </div>
                    <div class="form-group">
                        <label><i class="fas fa-tags"></i> Type de frais</label>
                        <select name="id_type_frais" id="id_type_frais">
                            <option value="0" data-montant="0">Aucun</option>
                            <?php foreach ($types_frais as $tf): ?>
                                <option value="<?= (int)$tf['id_type_frais'] ?>" data-montant="<?= (float)($tf['montant'] ?? 0) ?>"
                                    <?= ($edit_data && (int)$edit_data['id_type_frais'] == (int)$tf['id_type_frais']) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars((string)($tf['libelle'] ?? 'Type #' . $tf['id_type_frais'])) ?>
                                    <?php if (!empty($tf['montant'])): ?> (<?= number_format((float)$tf['montant'], 0, ',', ' ') ?> F)<?php endif; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <!-- Affichage Niveau et Classe (lecture seule) -->
                <div class="form-row">
                    <div class="form-group">
                        <label><i class="fas fa-layer-group"></i> Niveau</label>
                        <input type="text" id="niveau" class="champ-lecture" readonly placeholder="Sélectionnez un élève">
                    </div>
                    <div class="form-group">
                        <label><i class="fas fa-door-open"></i> Classe</label>
                        <input type="text" id="classe" class="champ-lecture" readonly placeholder="Sélectionnez un élève">
                    </div>
                </div>

                <!-- Montants -->
                <div class="form-row">
                    <div class="form-group">
                        <label><i class="fas fa-money-bill-wave"></i> Montant total *</label>
                        <input type="number" step="0.01" name="montant_total" id="montant_total" required placeholder="0.00" value="<?= $edit_data ? (float)$edit_data['montant_total'] : '' ?>">
                    </div>
                    <div class="form-group">
                        <label><i class="fas fa-hand-holding-usd"></i> Montant payé *</label>
                        <input type="number" step="0.01" name="montant_paye" id="montant_paye" required placeholder="0.00" value="<?= $edit_data ? (float)$edit_data['montant_paye'] : '' ?>">
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label><i class="fas fa-percentage"></i> Remise</label>
                        <input type="number" step="0.01" name="remise" id="remise" placeholder="0" value="<?= $edit_data ? (float)$edit_data['remise'] : '0' ?>">
                    </div>
                    <div class="form-group">
                        <label><i class="fas fa-coins"></i> Reste</label>
                        <input type="number" step="0.01" name="reste" id="reste" placeholder="0.00" value="<?= $edit_data ? (float)$edit_data['reste'] : '' ?>" readonly>
                    </div>
                </div>
            </div>

            <!-- Section familiale -->
            <div id="familialSection" style="display:none;">
                <div class="form-row">
                    <div class="form-group">
                        <label><i class="fas fa-users"></i> Famille *</label>
                        <select name="famille_id" id="famille_id">
                            <option value="">Sélectionner une famille</option>
                            <?php foreach ($familles as $fam): ?>
                                <option value="<?= (int)$fam['id_famille'] ?>">
                                    <?= htmlspecialchars((string)$fam['nom_famille']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group" style="justify-content:flex-end;">
                        <button type="button" class="btn" style="background:var(--info);color:white;" id="loadEnfantsBtn">
                            <i class="fas fa-sync-alt"></i> Charger les enfants
                        </button>
                    </div>
                </div>

                <div class="form-group">
                    <label><i class="fas fa-money-bill-wave"></i> Montant total à répartir</label>
                    <div style="display:flex; gap:10px; align-items:center;">
                        <input type="number" step="0.01" id="montantTotalFamilial" placeholder="0.00" style="flex:1;">
                        <button type="button" class="btn btn-repartir" id="repartirBtn">
                            <i class="fas fa-divide"></i> Répartir équitablement
                        </button>
                    </div>
                </div>

                <div id="enfantsContainer" class="enfants-section" style="margin-top:12px;">
                    <p style="color:var(--text-light); font-size:13px;">Chargement des enfants...</p>
                </div>
            </div>

            <!-- Champs communs -->
            <div class="form-row">
                <div class="form-group">
                    <label><i class="fas fa-calendar"></i> Date de paiement</label>
                    <input type="datetime-local" name="date_paiement" value="<?= $edit_data ? date('Y-m-d\TH:i', strtotime($edit_data['date_paiement'])) : date('Y-m-d\TH:i') ?>">
                </div>
                <div class="form-group">
                    <label><i class="fas fa-hashtag"></i> Référence</label>
                    <input type="text" name="reference_paiement" placeholder="Référence optionnelle" value="<?= $edit_data ? htmlspecialchars((string)$edit_data['reference_paiement']) : '' ?>">
                </div>
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label><i class="fas fa-credit-card"></i> Mode de paiement</label>
                    <select name="mode_paiement">
                        <option value="ESPECES" <?= ($edit_data && $edit_data['mode_paiement'] === 'ESPECES') ? 'selected' : '' ?>>Espèces</option>
                        <option value="MOBILE_MONEY" <?= ($edit_data && $edit_data['mode_paiement'] === 'MOBILE_MONEY') ? 'selected' : '' ?>>Mobile Money</option>
                        <option value="VIREMENT" <?= ($edit_data && $edit_data['mode_paiement'] === 'VIREMENT') ? 'selected' : '' ?>>Virement</option>
                        <option value="CHEQUE" <?= ($edit_data && $edit_data['mode_paiement'] === 'CHEQUE') ? 'selected' : '' ?>>Chèque</option>
                    </select>
                </div>
                <div class="form-group">
                    <label><i class="fas fa-cash-register"></i> Caisse</label>
                    <select name="id_caisse">
                        <option value="">Sans caisse</option>
                        <?php foreach ($caisses as $c): ?>
                            <option value="<?= (int)$c['id_caisse'] ?>" <?= ($edit_data && (int)$edit_data['id_caisse'] == (int)$c['id_caisse']) ? 'selected' : '' ?>>
                                <?= htmlspecialchars((string)$c['nom']) ?> (Solde: <?= number_format((float)($c['solde_actuel'] ?? 0), 0, ',', ' ') ?> F)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label><i class="fas fa-calendar-alt"></i> Mois concerné</label>
                    <select name="mois">
                        <option value="">Mois non spécifié</option>
                        <?php for($i = 1; $i <= 12; $i++): ?>
                            <option value="<?= $i ?>" <?= ($edit_data && (int)$edit_data['mois'] == $i) ? 'selected' : '' ?>>
                                <?= date('F', mktime(0, 0, 0, $i, 1, date('Y'))) ?>
                            </option>
                        <?php endfor; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label><i class="fas fa-check-circle"></i> Statut</label>
                    <select name="statut">
                        <option value="valide" <?= ($edit_data && $edit_data['statut'] === 'valide') ? 'selected' : '' ?>>Validé</option>
                        <option value="annule" <?= ($edit_data && $edit_data['statut'] === 'annule') ? 'selected' : '' ?>>Annulé</option>
                        <option value="partiel" <?= ($edit_data && $edit_data['statut'] === 'partiel') ? 'selected' : '' ?>>Partiel</option>
                        <option value="impaye" <?= ($edit_data && $edit_data['statut'] === 'impaye') ? 'selected' : '' ?>>Impayé</option>
                    </select>
                </div>
            </div>

            <div class="form-group">
                <label><i class="fas fa-receipt"></i> Numéro de reçu</label>
                <input type="text" name="numero_recu" placeholder="Généré automatiquement si vide" value="<?= $edit_data ? htmlspecialchars((string)$edit_data['numero_recu']) : '' ?>">
            </div>

            <button type="submit" class="btn-submit">
                <i class="fas fa-save"></i> <?= $edit_data ? 'Mettre à jour' : 'Enregistrer le paiement' ?>
            </button>
        </form>
    </div>
</div>
                    <label><i class="fas fa-calendar-day"></i> Date *</label>
                    <input type="datetime-local" name="date_paiement" id="date_paiement" value="<?= $edit_data ? date('Y-m-d\TH:i', strtotime($edit_data['date_paiement'])) : date('Y-m-d\TH:i') ?>" required>
                </div>
                <div class="form-group">
                    <label><i class="fas fa-calendar-alt"></i> Mois</label>
                    <input type="number" name="mois" id="mois" placeholder="Format: 202609" value="<?= $edit_data ? (int)$edit_data['mois'] : date('Ym') ?>">
                    <small style="color:var(--text-light);font-size:11px;">Format: AAAAMM (ex: 202609)</small>
                </div>
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label><i class="fas fa-cash-register"></i> Caisse</label>
                    <select name="id_caisse" id="id_caisse">
                        <option value="">Aucune</option>
                        <?php foreach ($caisses as $c): ?>
                            <option value="<?= (int)$c['id_caisse'] ?>" <?= ($edit_data && (int)$edit_data['id_caisse'] == (int)$c['id_caisse']) ? 'selected' : '' ?>><?= htmlspecialchars((string)$c['nom']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label><i class="fas fa-credit-card"></i> Mode de paiement *</label>
                    <select name="mode_paiement" id="mode_paiement" required>
                        <option value="ESPECES" <?= ($edit_data && $edit_data['mode_paiement'] == 'ESPECES') || !$edit_data ? 'selected' : '' ?>>Espèces</option>
                        <option value="MOBILE_MONEY" <?= ($edit_data && $edit_data['mode_paiement'] == 'MOBILE_MONEY') ? 'selected' : '' ?>>Mobile Money</option>
                        <option value="VIREMENT" <?= ($edit_data && $edit_data['mode_paiement'] == 'VIREMENT') ? 'selected' : '' ?>>Virement</option>
                        <option value="CHEQUE" <?= ($edit_data && $edit_data['mode_paiement'] == 'CHEQUE') ? 'selected' : '' ?>>Chèque</option>
                    </select>
                </div>
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label><i class="fas fa-barcode"></i> Numéro reçu</label>
                    <input type="text" name="numero_recu" id="numero_recu" placeholder="Auto-généré si vide" value="<?= $edit_data ? htmlspecialchars((string)$edit_data['numero_recu']) : '' ?>">
                </div>
                <div class="form-group">
                    <label><i class="fas fa-file-invoice"></i> Référence</label>
                    <input type="text" name="reference_paiement" id="reference_paiement" placeholder="N° reçu" value="<?= $edit_data ? htmlspecialchars((string)$edit_data['reference_paiement']) : '' ?>">
                </div>
            </div>

            <!-- SUPPRESSION DU CHAMP MOTIF -->

            <div class="form-row">
                <div class="form-group">
                    <label><i class="fas fa-check-circle"></i> Statut</label>
                    <select name="statut" id="statut">
                        <option value="valide" <?= ($edit_data && $edit_data['statut'] == 'valide') || !$edit_data ? 'selected' : '' ?>>Valide</option>
                        <option value="annule" <?= ($edit_data && $edit_data['statut'] == 'annule') ? 'selected' : '' ?>>Annulé</option>
                        <option value="partiel" <?= ($edit_data && $edit_data['statut'] == 'partiel') ? 'selected' : '' ?>>Partiel</option>
                        <option value="impaye" <?= ($edit_data && $edit_data['statut'] == 'impaye') ? 'selected' : '' ?>>Impayé</option>
                    </select>
                </div>
                <div class="form-group">
                    <label><i class="fas fa-user"></i> Reçu par</label>
                    <input type="hidden" name="recu_par" value="<?= (int)($edit_data['recu_par'] ?? $user_id) ?>">
                    <input type="text" disabled value="<?= htmlspecialchars((string)($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? '')) ?>">
                </div>
            </div>

            <button type="submit" class="btn-submit"><i class="fas fa-save"></i> Enregistrer</button>
        </form>
    </div>
</div>

<!-- ===== SCRIPTS ===== -->
<script>
    document.addEventListener('DOMContentLoaded', function() {
        // ===== DONNÉES DES ÉLÈVES =====
        const elevesData = <?= $eleves_json ?>;

        // ===== ÉLÉMENTS DOM =====
        const modal = document.getElementById('paiementModal');
        const openModalBtn = document.getElementById('openModalBtn');
        const closeModalBtn = document.getElementById('closeModalBtn');
        const toggleFamilial = document.getElementById('toggleFamilial');
        const normalSection = document.getElementById('normalSection');
        const familialSection = document.getElementById('familialSection');
        const modeFamilialInput = document.getElementById('mode_familial');
        const familleSelect = document.getElementById('famille_id');
        const loadEnfantsBtn = document.getElementById('loadEnfantsBtn');
        const enfantsContainer = document.getElementById('enfantsContainer');
        const montantTotalFamilial = document.getElementById('montantTotalFamilial');
        const repartirBtn = document.getElementById('repartirBtn');
        const typeFraisSelect = document.getElementById('id_type_frais');
        const montantTotalInput = document.getElementById('montant_total');
        const montantPayeInput = document.getElementById('montant_paye');
        const remiseInput = document.getElementById('remise');
        const resteInput = document.getElementById('reste');

        // Nouveaux champs
        const rechercheEleve = document.getElementById('recherche_eleve');
        const suggestionsBox = document.getElementById('suggestions');
        const eleveIdInput = document.getElementById('eleve_id');
        const niveauInput = document.getElementById('niveau');
        const classeInput = document.getElementById('classe');
        const eleveInfosDiv = document.getElementById('eleveInfos');

        // ===== FONCTION DE RECHERCHE =====
        function rechercherEleves(term) {
            const lower = term.toLowerCase().trim();
            if (lower.length === 0) {
                suggestionsBox.style.display = 'none';
                return [];
            }
            const results = elevesData.filter(e => 
                e.nom.toLowerCase().includes(lower) ||
                e.prenom.toLowerCase().includes(lower) ||
                e.matricule.toLowerCase().includes(lower) ||
                (e.nom + ' ' + e.prenom).toLowerCase().includes(lower)
            );
            return results;
        }

        // ===== AFFICHER LES SUGGESTIONS =====
        function afficherSuggestions(results) {
            suggestionsBox.innerHTML = '';
            if (results.length === 0) {
                const div = document.createElement('div');
                div.className = 'suggestion-item';
                div.textContent = 'Aucun élève trouvé';
                suggestionsBox.appendChild(div);
                suggestionsBox.style.display = 'block';
                return;
            }
            results.forEach(e => {
                const div = document.createElement('div');
                div.className = 'suggestion-item';
                div.innerHTML = `
                    <strong>${e.nom} ${e.prenom}</strong>
                    <span style="margin-left:10px;color:var(--text-light);">${e.matricule}</span>
                    <div class="detail">Niveau: ${e.niveau || '-'} | Classe: ${e.classe || '-'}</div>
                `;
                div.dataset.id = e.id;
                div.dataset.niveau = e.niveau;
                div.dataset.classe = e.classe;
                div.addEventListener('click', function() {
                    selectionnerEleve(e.id, e.nom, e.prenom, e.niveau, e.classe);
                });
                suggestionsBox.appendChild(div);
            });
            suggestionsBox.style.display = 'block';
        }

        // ===== SÉLECTIONNER UN ÉLÈVE =====
        function selectionnerEleve(id, nom, prenom, niveau, classe) {
            eleveIdInput.value = id;
            const eleve = elevesData.find(e => e.id == id);
            if (eleve) {
                rechercheEleve.value = eleve.nom + ' ' + eleve.prenom + ' (' + eleve.matricule + ')';
                niveauInput.value = eleve.niveau || '';
                classeInput.value = eleve.classe || '';
                eleveInfosDiv.innerHTML = `<span><strong>Niveau :</strong> ${eleve.niveau || '-'}</span> <span style="margin-left:15px;"><strong>Classe :</strong> ${eleve.classe || '-'}</span>`;
            } else {
                niveauInput.value = niveau || '';
                classeInput.value = classe || '';
                eleveInfosDiv.innerHTML = `<span><strong>Niveau :</strong> ${niveau || '-'}</span> <span style="margin-left:15px;"><strong>Classe :</strong> ${classe || '-'}</span>`;
            }
            suggestionsBox.style.display = 'none';
            // Mettre à jour les montants si un type de frais est sélectionné
            setMontantFromFrais();
            calculerReste();
        }

        // ===== ÉVÉNEMENT SUR LA SAISIE =====
        rechercheEleve.addEventListener('input', function() {
            const term = this.value;
            if (term.length === 0) {
                suggestionsBox.style.display = 'none';
                return;
            }
            const results = rechercherEleves(term);
            afficherSuggestions(results);
        });

        // Cacher les suggestions quand on clique ailleurs
        document.addEventListener('click', function(e) {
            if (!e.target.closest('.search-eleve-wrapper')) {
                suggestionsBox.style.display = 'none';
            }
        });

        // ===== AUTO-REMPLISSAGE DES MONTANTS SELON LE TYPE DE FRAIS =====
        function setMontantFromFrais() {
            const selected = typeFraisSelect.options[typeFraisSelect.selectedIndex];
            if (!selected) return;
            const montant = parseFloat(selected.getAttribute('data-montant')) || 0;
            if (montant > 0) {
                montantTotalInput.value = montant.toFixed(2);
                montantPayeInput.value = montant.toFixed(2);
                calculerReste();
            }
        }
        typeFraisSelect.addEventListener('change', setMontantFromFrais);
        if (typeFraisSelect.value) setMontantFromFrais();

        // ===== CALCUL DU RESTE =====
        function calculerReste() {
            const total = parseFloat(montantTotalInput.value) || 0;
            const paye = parseFloat(montantPayeInput.value) || 0;
            const remise = parseFloat(remiseInput.value) || 0;
            const reste = Math.max(0, total - paye - remise);
            resteInput.value = reste.toFixed(2);
        }

        [montantTotalInput, montantPayeInput, remiseInput].forEach(el => {
            el.addEventListener('input', calculerReste);
        });

        // ===== GESTION DU TOGGLE FAMILIAL =====
        if (toggleFamilial) {
            toggleFamilial.addEventListener('change', function() {
                const checked = this.checked;
                normalSection.style.display = checked ? 'none' : 'block';
                familialSection.style.display = checked ? 'block' : 'none';
                modeFamilialInput.value = checked ? '1' : '0';
                if (checked) {
                    rechercheEleve.disabled = true;
                    if (familleSelect.value) {
                        loadEnfants();
                    }
                } else {
                    rechercheEleve.disabled = false;
                    enfantsContainer.innerHTML = '<p style="color:var(--text-light); font-size:13px;">Chargement des enfants...</p>';
                }
            });
        }

        // ===== CHARGER LES ENFANTS =====
        function loadEnfants() {
            const familleId = familleSelect.value;
            if (!familleId) {
                enfantsContainer.innerHTML = '<p style="color:var(--text-light);">Veuillez sélectionner une famille.</p>';
                return;
            }
            enfantsContainer.innerHTML = '<p style="color:var(--text-light);">Chargement...</p>';
            fetch('ajax_get_enfants.php?famille_id=' + familleId)
                .then(response => response.json())
                .then(data => {
                    if (data.error) {
                        enfantsContainer.innerHTML = '<p style="color:var(--danger);">' + data.error + '</p>';
                        return;
                    }
                    if (data.length === 0) {
                        enfantsContainer.innerHTML = '<p style="color:var(--text-light);">Aucun enfant actif dans cette famille.</p>';
                        return;
                    }
                    let html = '<div class="enfants-list">';
                    data.forEach((enfant, index) => {
                        html += `
                            <div class="enfant-item">
                                <span class="enfant-nom">${enfant.nom} ${enfant.prenom} (${enfant.matricule})</span>
                                <div class="enfant-input">
                                    <input type="number" step="0.01" name="montant_enfant[]" class="montant-enfant" placeholder="0.00" data-index="${index}">
                                </div>
                            </div>
                        `;
                    });
                    html += '</div>';
                    enfantsContainer.innerHTML = html;
                })
                .catch(err => {
                    enfantsContainer.innerHTML = '<p style="color:var(--danger);">Erreur de chargement.</p>';
                    console.error(err);
                });
        }

        if (loadEnfantsBtn) {
            loadEnfantsBtn.addEventListener('click', loadEnfants);
        }

        // ===== RÉPARTITION ÉQUITABLE =====
        if (repartirBtn) {
            repartirBtn.addEventListener('click', function() {
                const total = parseFloat(montantTotalFamilial.value) || 0;
                const inputs = document.querySelectorAll('.montant-enfant');
                const count = inputs.length;
                if (count === 0) {
                    alert('Aucun enfant chargé.');
                    return;
                }
                const part = total / count;
                inputs.forEach(input => {
                    input.value = part.toFixed(2);
                });
            });
        }

        // ===== OUVERTURE MODALE (nouveau) =====
        if (openModalBtn) {
            openModalBtn.addEventListener('click', function() {
                // Réinitialiser le formulaire
                document.getElementById('edit_id').value = 0;
                eleveIdInput.value = '';
                rechercheEleve.value = '';
                niveauInput.value = '';
                classeInput.value = '';
                eleveInfosDiv.innerHTML = '';
                typeFraisSelect.value = '0';
                montantTotalInput.value = '';
                montantPayeInput.value = '';
                remiseInput.value = '0';
                resteInput.value = '';
                document.getElementById('date_paiement').value = '<?= date('Y-m-d\TH:i') ?>';
                document.getElementById('mois').value = '<?= date('Ym') ?>';
                document.getElementById('id_caisse').value = '';
                document.getElementById('mode_paiement').value = 'ESPECES';
                document.getElementById('numero_recu').value = '';
                document.getElementById('reference_paiement').value = '';
                document.getElementById('statut').value = 'valide';
                document.getElementById('modalTitle').innerText = 'Nouveau Paiement';
                // Réinitialiser le toggle
                toggleFamilial.checked = false;
                normalSection.style.display = 'block';
                familialSection.style.display = 'none';
                modeFamilialInput.value = '0';
                rechercheEleve.disabled = false;
                suggestionsBox.style.display = 'none';
                enfantsContainer.innerHTML = '<p style="color:var(--text-light); font-size:13px;">Chargement des enfants...</p>';
                modal.classList.add('active');
            });
        }

        // ===== FERMETURE MODALE =====
        if (closeModalBtn) {
            closeModalBtn.addEventListener('click', function() {
                modal.classList.remove('active');
            });
        }

        window.addEventListener('click', function(e) {
            if (e.target === modal) {
                modal.classList.remove('active');
            }
        });

        // ===== SI MODIFICATION, préremplir les champs =====
        <?php if ($edit_data): ?>
            (function() {
                // Trouver l'élève correspondant
                const eleve = elevesData.find(e => e.id == <?= (int)$edit_data['id_eleve'] ?>);
                if (eleve) {
                    rechercheEleve.value = eleve.nom + ' ' + eleve.prenom + ' (' + eleve.matricule + ')';
                    eleveIdInput.value = eleve.id;
                    niveauInput.value = eleve.niveau || '';
                    classeInput.value = eleve.classe || '';
                    eleveInfosDiv.innerHTML = `<span><strong>Niveau :</strong> ${eleve.niveau || '-'}</span> <span style="margin-left:15px;"><strong>Classe :</strong> ${eleve.classe || '-'}</span>`;
                }
                // Recalculer le reste
                calculerReste();
            })();
        <?php endif; ?>
    });
</script>

</body>
</html>