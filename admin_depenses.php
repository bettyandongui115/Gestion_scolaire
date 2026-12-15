<?php
// ============================================================
// admin_depenses.php - Gestion des dépenses (100% dynamique)
// Version : choix de la caisse à débiter pour chaque dépense
// ============================================================
session_start();

if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';
require_once 'get_dashboard_url.php';

// ===== INITIALISATION DES MESSAGES =====
$success = '';
$error   = '';

// ===== TOKEN CSRF =====
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_token'];

// ===== DÉTERMINER LE TYPE ET LE RÔLE DE L'UTILISATEUR =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$user_id = (int)($_SESSION['user_id'] ?? 0);
$role_nom = '';

if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("SELECT r.nom_role FROM utilisateurs u INNER JOIN roles r ON r.id_role = u.id_role WHERE u.id_utilisateur = ? LIMIT 1");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch(PDO::FETCH_ASSOC);
    $role_nom = $role['nom_role'] ?? '';
} elseif ($type_utilisateur === 'personnel') {
    $stmt = $pdo->prepare("SELECT r.nom_role FROM personnel_administratif p INNER JOIN roles r ON r.id_role = p.id_role WHERE p.id_personnel = ? AND p.actif = 1 LIMIT 1");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch(PDO::FETCH_ASSOC);
    $role_nom = $role['nom_role'] ?? '';
}

$_SESSION['role_nom'] = $role_nom;

$roles_autorises = ['DAF', 'DG', 'DGA', 'PROMOTEUR', 'COMPTABLE'];
if(!in_array($role_nom, $roles_autorises)) {
    header('Location: acces_refuse.php');
    exit;
}

$dashboard_url = getDashboardUrl($role_nom, $type_utilisateur);

if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ? LIMIT 1");
} else {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ? AND actif = 1 LIMIT 1");
}
$stmt->execute([$user_id]);
$user = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

// ============================================================
// DÉTECTION DYNAMIQUE DES COLONNES DE LA TABLE DEPENSES
// ============================================================
$cols_depenses = [];
try {
    $cols_depenses = array_column($pdo->query("SHOW COLUMNS FROM depenses")->fetchAll(PDO::FETCH_ASSOC), 'Field');
} catch(PDOException $e) {
    $cols_depenses = [];
}

$has = function(string $col) use ($cols_depenses): bool {
    return in_array($col, $cols_depenses, true);
};

$pk_col = 'id_depense';
foreach (['id_depense', 'id', 'id_depenses'] as $cand) {
    if ($has($cand)) { $pk_col = $cand; break; }
}

// ============================================================
// DÉTECTION DE LA COLONNE "NOM" DE LA TABLE CAISSES
// ============================================================
$col_caisse_nom = 'nom';
try {
    $cols_caisses = array_column($pdo->query("SHOW COLUMNS FROM caisses")->fetchAll(PDO::FETCH_ASSOC), 'Field');
    foreach (['nom_caisse', 'nom', 'libelle', 'designation', 'intitule'] as $candidat) {
        if (in_array($candidat, $cols_caisses, true)) {
            $col_caisse_nom = $candidat;
            break;
        }
    }
} catch(PDOException $e) {
    $col_caisse_nom = 'nom';
}

// ============================================================
// DÉTECTION DE LA CAISSE PRINCIPALE (sélectionnée par défaut)
// ============================================================
$caisse_principale = null;
$id_caisse_principale = null;

try {
    $cols = array_column($pdo->query("SHOW COLUMNS FROM caisses")->fetchAll(PDO::FETCH_ASSOC), 'Field');
    $sql_principale = "SELECT * FROM caisses WHERE actif = 1";
    $order_by = "";
    if (in_array('est_principale', $cols, true)) {
        $order_by = " ORDER BY est_principale DESC, id_caisse ASC";
    } elseif (in_array('principale', $cols, true)) {
        $order_by = " ORDER BY principale DESC, id_caisse ASC";
    } elseif (in_array('type_caisse', $cols, true)) {
        $order_by = " ORDER BY (type_caisse = 'PRINCIPALE') DESC, id_caisse ASC";
    } else {
        $order_by = " ORDER BY id_caisse ASC";
    }
    $stmt = $pdo->query($sql_principale . $order_by . " LIMIT 1");
    $caisse_principale = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($caisse_principale) {
        $id_caisse_principale = (int)$caisse_principale['id_caisse'];
    }
} catch(PDOException $e) {
    $error .= "Erreur lors de la détection de la caisse principale : " . $e->getMessage() . "<br>";
}

// ============================================================
// DÉTECTION DES COLONNES DE TRI
// ============================================================
$order_by_parts = [];
if ($has('date_depense')) $order_by_parts[] = "d.`date_depense` DESC";
if ($has('date_creation')) $order_by_parts[] = "d.`date_creation` DESC";
elseif ($has('created_at')) $order_by_parts[] = "d.`created_at` DESC";
if (empty($order_by_parts) && $has($pk_col)) $order_by_parts[] = "d.`$pk_col` DESC";
$order_by_sql = !empty($order_by_parts) ? " ORDER BY " . implode(", ", $order_by_parts) : "";

// ============================================================
// RÉCUPÉRATION DES CAISSES ACTIVES
// ============================================================
$caisses = [];
try {
    $stmt = $pdo->query("SELECT * FROM caisses WHERE actif = 1 ORDER BY `$col_caisse_nom`");
    $caisses = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch(PDOException $e) {
    $error .= "Erreur lors de la récupération des caisses : " . $e->getMessage() . "<br>";
}

// ============================================================
// RÉCUPÉRATION DES DÉPENSES
// ============================================================
$depenses_list = [];
try {
    $select_cols = [];
    foreach (['numero_depense', 'description', 'montant', 'date_depense', 'mode_paiement', 'reference_facture', 'id_caisse', 'note', 'statut', 'id_utilisateur', 'date_creation', 'created_at', 'date_validation', 'date_paiement', 'updated_at'] as $c) {
        if ($has($c)) $select_cols[] = "d.`$c`";
    }
    $select_cols[] = "d.`$pk_col` AS id_depense";

    $sql_dep = "
        SELECT " . implode(", ", $select_cols) . ",
               c.`$col_caisse_nom` AS nom_caisse,
               u.nom AS utilisateur_nom
        FROM depenses d
        LEFT JOIN caisses c ON c.id_caisse = d.id_caisse
        LEFT JOIN utilisateurs u ON u.id_utilisateur = d.id_utilisateur
        $order_by_sql
    ";
    $stmt = $pdo->query($sql_dep);
    $depenses_list = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch(PDOException $e) {
    $error .= "Erreur lors de la récupération des dépenses : " . $e->getMessage() . "<br>";
}

// ============================================================
// TRAITEMENT DES ACTIONS POST
// ============================================================
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        die('Erreur de sécurité : token CSRF invalide.');
    }

    // Caisse choisie dans le formulaire (obligatoire, aucun choix par défaut)
    $id_caisse = (int)($_POST['id_caisse'] ?? 0);

    $post_action = $_POST['action'] ?? 'add_update';

    // --- SUPPRESSION ---
    if ($post_action === 'delete') {
        $id = (int)($_POST['id_depense'] ?? 0);
        if ($id > 0) {
            try {
                $stmt = $pdo->prepare("SELECT `statut`, `montant`, `id_caisse` FROM depenses WHERE `$pk_col` = ?");
                $stmt->execute([$id]);
                $depense = $stmt->fetch(PDO::FETCH_ASSOC);

                if ($depense && ($depense['statut'] ?? '') === 'paye') {
                    $error .= "Impossible de supprimer une dépense déjà payée.<br>";
                } elseif ($depense) {
                    $pdo->beginTransaction();
                    // Remboursement sur la caisse d'origine de la dépense
                    if (!empty($depense['id_caisse']) && (float)$depense['montant'] > 0) {
                        $stmt = $pdo->prepare("UPDATE caisses SET solde_actuel = solde_actuel + ? WHERE id_caisse = ?");
                        $stmt->execute([$depense['montant'], $depense['id_caisse']]);
                    }
                    $stmt = $pdo->prepare("DELETE FROM depenses WHERE `$pk_col` = ?");
                    $stmt->execute([$id]);
                    $pdo->commit();
                    $success .= "Dépense supprimée et caisse remboursée avec succès !<br>";
                } else {
                    $error .= "Dépense introuvable.<br>";
                }
            } catch(PDOException $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $error .= "Erreur lors de la suppression : " . $e->getMessage() . "<br>";
            }
        }
    }
    // --- VALIDATION ---
    elseif ($post_action === 'validate') {
        $id = (int)($_POST['id_depense'] ?? 0);
        if ($id > 0 && $has('statut')) {
            try {
                if ($has('date_validation')) {
                    $stmt = $pdo->prepare("UPDATE depenses SET `statut` = 'valide', `date_validation` = NOW() WHERE `$pk_col` = ?");
                } else {
                    $stmt = $pdo->prepare("UPDATE depenses SET `statut` = 'valide' WHERE `$pk_col` = ?");
                }
                $stmt->execute([$id]);
                $success .= "Dépense validée avec succès !<br>";
            } catch(PDOException $e) {
                $error .= "Erreur lors de la validation : " . $e->getMessage() . "<br>";
            }
        }
    }
    // --- PAIEMENT ---
    elseif ($post_action === 'pay') {
        $id = (int)($_POST['id_depense'] ?? 0);
        if ($id > 0 && $has('statut')) {
            try {
                if ($has('date_paiement')) {
                    $stmt = $pdo->prepare("UPDATE depenses SET `statut` = 'paye', `date_paiement` = NOW() WHERE `$pk_col` = ?");
                } else {
                    $stmt = $pdo->prepare("UPDATE depenses SET `statut` = 'paye' WHERE `$pk_col` = ?");
                }
                $stmt->execute([$id]);
                $success .= "Dépense marquée comme payée avec succès !<br>";
            } catch(PDOException $e) {
                $error .= "Erreur lors du paiement : " . $e->getMessage() . "<br>";
            }
        }
    }
    // --- AJOUT / MODIFICATION ---
    else {
        $numero_depense = trim($_POST['numero_depense'] ?? '');
        $description    = trim($_POST['description'] ?? '');
        $montant        = (float)str_replace(',', '.', $_POST['montant'] ?? '0');
        $date_depense   = trim($_POST['date_depense'] ?? date('Y-m-d'));
        $mode_paiement  = trim($_POST['mode_paiement'] ?? 'especes');
        $reference_facture = trim($_POST['reference_facture'] ?? '');
        $note           = trim($_POST['note'] ?? '');
        $edit_id        = (int)($_POST['edit_id'] ?? 0);

        $errors = [];
        if (empty($description)) $errors[] = "La description est obligatoire.";
        if ($montant <= 0) $errors[] = "Le montant doit être supérieur à 0.";
        if (empty($date_depense)) $errors[] = "La date de dépense est obligatoire.";

        // La caisse choisie doit faire partie des caisses actives
        $ids_caisses_valides = array_map('intval', array_column($caisses, 'id_caisse'));
        if (empty($id_caisse) || !in_array($id_caisse, $ids_caisses_valides, true)) {
            $errors[] = "Veuillez choisir une caisse active valide.";
        }

        if (empty($errors)) {
            try {
                if (empty($numero_depense)) {
                    $numero_depense = 'DEP-' . date('Ymd-His');
                }

                $pdo->beginTransaction();

                $stmt = $pdo->prepare("SELECT `$col_caisse_nom` AS nom_caisse, solde_actuel FROM caisses WHERE id_caisse = ? FOR UPDATE");
                $stmt->execute([$id_caisse]);
                $caisse_info = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$caisse_info) {
                    throw new Exception("Caisse introuvable.");
                }

                if ($edit_id > 0) {
                    $stmt = $pdo->prepare("SELECT `montant`, `id_caisse` FROM depenses WHERE `$pk_col` = ?");
                    $stmt->execute([$edit_id]);
                    $old = $stmt->fetch(PDO::FETCH_ASSOC);

                    if (!$old) throw new Exception("Dépense introuvable.");

                    $old_caisse = !empty($old['id_caisse']) ? (int)$old['id_caisse'] : null;
                    $old_montant = (float)$old['montant'];

                    // Remboursement de l'ancienne caisse (peut être différente de la nouvelle)
                    if ($old_caisse && $old_montant > 0) {
                        $stmt = $pdo->prepare("UPDATE caisses SET solde_actuel = solde_actuel + ? WHERE id_caisse = ?");
                        $stmt->execute([$old_montant, $old_caisse]);
                    }

                    // Relecture du solde de la nouvelle caisse (après remboursement éventuel)
                    $stmt = $pdo->prepare("SELECT solde_actuel, `$col_caisse_nom` AS nom_caisse FROM caisses WHERE id_caisse = ? FOR UPDATE");
                    $stmt->execute([$id_caisse]);
                    $c_new = $stmt->fetch(PDO::FETCH_ASSOC);

                    if (!$c_new) throw new Exception("Caisse introuvable.");

                    if ((float)$c_new['solde_actuel'] < $montant) {
                        throw new Exception("Solde insuffisant dans la caisse « " . $c_new['nom_caisse'] . " » (Solde : " . number_format((float)$c_new['solde_actuel'], 0, ',', ' ') . " FCFA, Dépense : " . number_format($montant, 0, ',', ' ') . " FCFA).");
                    }

                    $stmt = $pdo->prepare("UPDATE caisses SET solde_actuel = solde_actuel - ? WHERE id_caisse = ?");
                    $stmt->execute([$montant, $id_caisse]);

                    $update_fields = [];
                    $update_values = [];
                    if ($has('numero_depense'))     { $update_fields[] = "`numero_depense` = ?";     $update_values[] = $numero_depense; }
                    if ($has('description'))        { $update_fields[] = "`description` = ?";        $update_values[] = $description; }
                    if ($has('montant'))            { $update_fields[] = "`montant` = ?";            $update_values[] = $montant; }
                    if ($has('date_depense'))       { $update_fields[] = "`date_depense` = ?";       $update_values[] = $date_depense; }
                    if ($has('mode_paiement'))      { $update_fields[] = "`mode_paiement` = ?";      $update_values[] = $mode_paiement; }
                    if ($has('reference_facture'))  { $update_fields[] = "`reference_facture` = ?";  $update_values[] = $reference_facture; }
                    if ($has('id_caisse'))          { $update_fields[] = "`id_caisse` = ?";          $update_values[] = $id_caisse; }
                    if ($has('note'))               { $update_fields[] = "`note` = ?";               $update_values[] = $note; }
                    if ($has('updated_at'))         { $update_fields[] = "`updated_at` = NOW()"; }

                    $update_values[] = $edit_id;
                    $sql = "UPDATE depenses SET " . implode(", ", $update_fields) . " WHERE `$pk_col` = ?";
                    $stmt = $pdo->prepare($sql);
                    $stmt->execute($update_values);
                    $success .= "Dépense modifiée avec succès ! Caisse ajustée.<br>";
                } else {
                    if ((float)$caisse_info['solde_actuel'] < $montant) {
                        throw new Exception("Solde insuffisant dans la caisse « " . $caisse_info['nom_caisse'] . " » (Solde : " . number_format((float)$caisse_info['solde_actuel'], 0, ',', ' ') . " FCFA, Dépense : " . number_format($montant, 0, ',', ' ') . " FCFA).");
                    }

                    $ins_fields = [];
                    $ins_values = [];
                    if ($has('numero_depense'))     { $ins_fields[] = "`numero_depense`";     $ins_values[] = $numero_depense; }
                    if ($has('description'))        { $ins_fields[] = "`description`";        $ins_values[] = $description; }
                    if ($has('montant'))            { $ins_fields[] = "`montant`";            $ins_values[] = $montant; }
                    if ($has('date_depense'))       { $ins_fields[] = "`date_depense`";       $ins_values[] = $date_depense; }
                    if ($has('mode_paiement'))      { $ins_fields[] = "`mode_paiement`";      $ins_values[] = $mode_paiement; }
                    if ($has('reference_facture'))  { $ins_fields[] = "`reference_facture`";  $ins_values[] = $reference_facture; }
                    if ($has('id_caisse'))          { $ins_fields[] = "`id_caisse`";          $ins_values[] = $id_caisse; }
                    if ($has('note'))               { $ins_fields[] = "`note`";               $ins_values[] = $note; }
                    if ($has('id_utilisateur'))     { $ins_fields[] = "`id_utilisateur`";     $ins_values[] = $user_id; }
                    if ($has('statut'))             { $ins_fields[] = "`statut`";             $ins_values[] = 'en_attente'; }
                    if ($has('date_creation'))      { $ins_fields[] = "`date_creation`";      $ins_values[] = date('Y-m-d H:i:s'); }
                    elseif ($has('created_at'))     { $ins_fields[] = "`created_at`";         $ins_values[] = date('Y-m-d H:i:s'); }

                    $placeholders = implode(", ", array_fill(0, count($ins_fields), "?"));
                    $sql = "INSERT INTO depenses (" . implode(", ", $ins_fields) . ") VALUES ($placeholders)";
                    $stmt = $pdo->prepare($sql);
                    $stmt->execute($ins_values);

                    $stmt = $pdo->prepare("UPDATE caisses SET solde_actuel = solde_actuel - ? WHERE id_caisse = ?");
                    $stmt->execute([$montant, $id_caisse]);

                    $success .= "Dépense ajoutée avec succès ! Le montant a été déduit de la caisse « " . htmlspecialchars($caisse_info['nom_caisse']) . " ».<br>";
                }

                $pdo->commit();
            } catch(Exception $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $error .= "Erreur lors de l'enregistrement : " . $e->getMessage() . "<br>";
            }
        } else {
            $error .= implode("<br>", $errors) . "<br>";
        }
    }

    // Rafraîchir la liste
    try {
        $select_cols = [];
        foreach (['numero_depense', 'description', 'montant', 'date_depense', 'mode_paiement', 'reference_facture', 'id_caisse', 'note', 'statut', 'id_utilisateur', 'date_creation', 'created_at', 'date_validation', 'date_paiement', 'updated_at'] as $c) {
            if ($has($c)) $select_cols[] = "d.`$c`";
        }
        $select_cols[] = "d.`$pk_col` AS id_depense";

        $sql_dep = "
            SELECT " . implode(", ", $select_cols) . ",
                   c.`$col_caisse_nom` AS nom_caisse,
                   u.nom AS utilisateur_nom
            FROM depenses d
            LEFT JOIN caisses c ON c.id_caisse = d.id_caisse
            LEFT JOIN utilisateurs u ON u.id_utilisateur = d.id_utilisateur
            $order_by_sql
        ";
        $stmt = $pdo->query($sql_dep);
        $depenses_list = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch(PDOException $e) {
        $error .= "Erreur lors du rafraîchissement des dépenses : " . $e->getMessage() . "<br>";
    }

    // Recharger les caisses (soldes à jour)
    try {
        $stmt = $pdo->query("SELECT * FROM caisses WHERE actif = 1 ORDER BY `$col_caisse_nom`");
        $caisses = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($id_caisse_principale) {
            $stmt = $pdo->prepare("SELECT * FROM caisses WHERE id_caisse = ?");
            $stmt->execute([$id_caisse_principale]);
            $caisse_principale = $stmt->fetch(PDO::FETCH_ASSOC);
        }
    } catch(PDOException $e) {
        $error .= "Erreur lors du rechargement des caisses : " . $e->getMessage() . "<br>";
    }
}

// ============================================================
// PRÉPARATION ÉDITION + TOTAUX
// ============================================================
$action_get = $_GET['action'] ?? '';
$id_get = (int)($_GET['id'] ?? 0);
$edit_data = [];
if ($action_get === 'edit' && $id_get > 0) {
    foreach ($depenses_list as $depense) {
        if ((int)$depense['id_depense'] === $id_get) {
            $edit_data = $depense;
            break;
        }
    }
}

// Caisse présélectionnée dans le formulaire :
// - en modification : la caisse de la dépense
// - nouvelle dépense : aucune (l'utilisateur doit choisir)
$selected_caisse = !empty($edit_data['id_caisse'])
    ? (int)$edit_data['id_caisse']
    : 0;

$total_depenses = 0;
$total_en_attente = 0;
$total_valide = 0;
$total_paye = 0;
foreach ($depenses_list as $depense) {
    $montant = (float)($depense['montant'] ?? 0);
    $total_depenses += $montant;
    switch($depense['statut'] ?? '') {
        case 'en_attente': $total_en_attente += $montant; break;
        case 'valide': $total_valide += $montant; break;
        case 'paye': $total_paye += $montant; break;
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestion des Dépenses - CSHA</title>

    <!-- ===== BOOTSTRAP 5 ===== -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- ===== FONT AWESOME ===== -->
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <!-- ===== GOOGLE FONTS ===== -->
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        .fw-black { font-weight: 900 !important; }
        .min-w-0  { min-width: 0 !important; }

        @media (min-width: 992px) { main { margin-left: 260px !important; } }

        body { font-family: 'Inter', sans-serif; background: #F1F5F9; color: #1e293b; }

        /* Statut badges */
        .badge-statut {
            display: inline-block;
            padding: 5px 14px;
            border-radius: 50rem;
            font-size: 0.72rem;
            font-weight: 700;
        }
        .badge-statut.statut-en_attente { background: #FEF3C7; color: #92400E; }
        .badge-statut.statut-partielle  { background: #DBEAFE; color: #1E40AF; }
        .badge-statut.statut-payee      { background: #DCFCE7; color: #166534; }
        .badge-statut.statut-refuse     { background: #FEE2E2; color: #991B1B; }
    </style>
</head>
<body>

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
                <a href="<?= htmlspecialchars((string)$dashboard_url) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
                <a href="admin_paiements.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-credit-card" style="width: 20px; text-align: center;"></i> Paiements</a>
                <a href="admin_depenses.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-file-invoice-dollar" style="width: 20px; text-align: center;"></i> Dépenses</a>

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
                    <?= htmlspecialchars(strtoupper(substr((string)($user['nom'] ?? 'U'), 0, 1))) ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= htmlspecialchars((string)($user['nom'] ?? 'Utilisateur')) ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        <?= htmlspecialchars((string)$role_nom) ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <p class="text-uppercase fw-bold mb-2 px-2 mt-2" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Principal</p>
            <a href="<?= htmlspecialchars((string)$dashboard_url) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
            <a href="admin_paiements.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-credit-card" style="width: 20px; text-align: center;"></i> Paiements</a>
            <a href="admin_depenses.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-file-invoice-dollar" style="width: 20px; text-align: center;"></i> Dépenses</a>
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
                            <i class="fas fa-file-invoice-dollar me-2" style="color: #D4AF37;"></i>
                            Gestion des Dépenses
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-calendar-alt me-1" style="color: #D4AF37;"></i>
                            Suivi et validation des dépenses
                        </p>
                    </div>
                </div>

                <div class="d-flex align-items-center gap-2">
                    <div class="d-none d-md-flex align-items-center gap-2 px-3 py-2 rounded-pill"
                         style="background: white; box-shadow: 0 2px 10px rgba(0,0,0,0.05);">
                        <div class="d-flex align-items-center justify-content-center rounded-circle fw-bold"
                             style="width: 32px; height: 32px; background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; font-size: 0.8rem;">
                            <?= htmlspecialchars(strtoupper(substr((string)($user['nom'] ?? 'U'), 0, 1))) ?>
                        </div>
                        <div class="lh-1">
                            <div class="fw-bold" style="color: #0A2540; font-size: 0.8rem;">
                                <?= htmlspecialchars((string)($user['nom'] ?? 'Utilisateur')) ?>
                            </div>
                            <small class="text-secondary" style="font-size: 0.7rem;">
                                <?= htmlspecialchars((string)$role_nom) ?>
                            </small>
                        </div>
                    </div>

                    <a href="logout.php"
                       class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(220, 38, 38, 0.08); color: #DC2626; border: 1px solid rgba(220, 38, 38, 0.15); padding: 8px 18px;">
                        <i class="fas fa-sign-out-alt me-1"></i> Déconnexion
                    </a>
                </div>
            </div>

            <!-- ===== ALERTES ===== -->
            <?php if ($success !== ''): ?>
                <div class="alert alert-success alert-dismissible fade show rounded-4 border-0 shadow-sm" role="alert">
                    <i class="fas fa-check-circle me-1"></i> <?= $success ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <?php if ($error !== ''): ?>
                <div class="alert alert-danger alert-dismissible fade show rounded-4 border-0 shadow-sm" role="alert">
                    <i class="fas fa-exclamation-triangle me-1"></i> <?= $error ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <!-- ===== STATISTIQUES ===== -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #6366F1 !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(99, 102, 241, 0.12); color: #4F46E5; font-size: 1.3rem;">
                                <i class="fas fa-coins"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.2rem; color: #4F46E5;"><?= number_format($total_depenses, 0, ',', ' ') ?> FCFA</div>
                        <div class="small text-secondary fw-semibold">Total Dépenses</div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #F59E0B !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(245, 158, 11, 0.12); color: #D97706; font-size: 1.3rem;">
                                <i class="fas fa-clock"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.2rem; color: #D97706;"><?= number_format($total_en_attente, 0, ',', ' ') ?> FCFA</div>
                        <div class="small text-secondary fw-semibold">En attente</div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #3B82F6 !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(59, 130, 246, 0.12); color: #2563EB; font-size: 1.3rem;">
                                <i class="fas fa-check"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.2rem; color: #2563EB;"><?= number_format($total_valide, 0, ',', ' ') ?> FCFA</div>
                        <div class="small text-secondary fw-semibold">Validées</div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #10B981 !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.3rem;">
                                <i class="fas fa-money-bill-wave"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.2rem; color: #059669;"><?= number_format($total_paye, 0, ',', ' ') ?> FCFA</div>
                        <div class="small text-secondary fw-semibold">Payées</div>
                    </div>
                </div>
            </div>

            <!-- ===== INFO CAISSE PRINCIPALE ===== -->
            <?php if ($caisse_principale): ?>
                <div class="card border-0 rounded-4 shadow-sm mb-4"
                     style="background: linear-gradient(90deg, #ECFDF5 0%, #F0FDF4 100%); border-left: 4px solid #22C55E !important;">
                    <div class="card-body p-3">
                        <div class="d-flex flex-wrap align-items-center gap-3">
                            <strong style="color:#065F46; font-size: 0.95rem;">
                                <i class="fas fa-cash-register me-1"></i> Caisse principale :
                            </strong>
                            <span class="badge rounded-pill fw-bold"
                                  style="background:#FFFFFF; color:#065F46; padding:8px 18px; font-size:0.85rem; border:2px solid #22C55E; box-shadow: 0 2px 8px rgba(34,197,94,0.15);">
                                <?= htmlspecialchars((string)($caisse_principale[$col_caisse_nom] ?? '')) ?> :
                                <?= number_format((float)($caisse_principale['solde_actuel'] ?? 0), 0, ',', ' ') ?> FCFA
                            </span>
                            <small class="ms-auto fst-italic" style="color:#065F46; font-size: 0.78rem;">
                                <i class="fas fa-info-circle"></i> Choisissez la caisse à débiter dans le formulaire pour chaque dépense.
                            </small>
                        </div>
                    </div>
                </div>
            <?php elseif (empty($caisses)): ?>
                <div class="alert alert-danger rounded-4 border-0 shadow-sm d-flex align-items-center" role="alert">
                    <i class="fas fa-exclamation-triangle me-2"></i>
                    <strong>Aucune caisse active n'a été trouvée.</strong>
                    <span class="ms-2">Veuillez en configurer une avant d'enregistrer des dépenses.</span>
                </div>
            <?php endif; ?>

            <!-- ===== FORMULAIRE AJOUT / MODIFICATION ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                        <i class="fas fa-plus-circle me-2" style="color: #D4AF37;"></i>
                        <?= !empty($edit_data) ? 'Modifier une dépense' : 'Nouvelle dépense' ?>
                    </h6>

                    <form method="POST" action="" class="row g-3">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string)$csrf_token) ?>">
                        <input type="hidden" name="edit_id" value="<?= (int)($edit_data['id_depense'] ?? 0) ?>">

                        <?php if ($has('numero_depense')): ?>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold small">Numéro de dépense</label>
                                <input type="text" name="numero_depense" class="form-control rounded-3"
                                       value="<?= htmlspecialchars((string)($edit_data['numero_depense'] ?? 'DEP-' . date('Ymd-His'))) ?>"
                                       placeholder="Auto-généré si vide">
                            </div>
                        <?php endif; ?>

                        <?php if ($has('date_depense')): ?>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold small">Date de dépense <span class="text-danger">*</span></label>
                                <input type="date" name="date_depense" class="form-control rounded-3"
                                       value="<?= htmlspecialchars((string)($edit_data['date_depense'] ?? date('Y-m-d'))) ?>" required>
                            </div>
                        <?php endif; ?>

                        <?php if ($has('description')): ?>
                            <div class="col-md-12">
                                <label class="form-label fw-semibold small">Description <span class="text-danger">*</span></label>
                                <textarea name="description" rows="2" class="form-control rounded-3" required
                                          placeholder="Ex : Achat de fournitures scolaires, facture électricité..."><?= htmlspecialchars((string)($edit_data['description'] ?? '')) ?></textarea>
                            </div>
                        <?php endif; ?>

                        <?php if ($has('montant')): ?>
                            <div class="col-md-4">
                                <label class="form-label fw-semibold small">Montant (FCFA) <span class="text-danger">*</span></label>
                                <input type="number" name="montant" step="0.01" class="form-control rounded-3"
                                       value="<?= htmlspecialchars((string)($edit_data['montant'] ?? '')) ?>" required>
                            </div>
                        <?php endif; ?>

                        <?php if ($has('mode_paiement')): ?>
                            <div class="col-md-4">
                                <label class="form-label fw-semibold small">Mode de paiement</label>
                                <select name="mode_paiement" class="form-select rounded-3">
                                    <option value="especes"  <?= ($edit_data['mode_paiement'] ?? '') === 'especes'  ? 'selected' : '' ?>>Espèces</option>
                                    <option value="cheque"   <?= ($edit_data['mode_paiement'] ?? '') === 'cheque'   ? 'selected' : '' ?>>Chèque</option>
                                    <option value="virement" <?= ($edit_data['mode_paiement'] ?? '') === 'virement' ? 'selected' : '' ?>>Virement</option>
                                    <option value="carte"    <?= ($edit_data['mode_paiement'] ?? '') === 'carte'    ? 'selected' : '' ?>>Carte bancaire</option>
                                </select>
                            </div>
                        <?php endif; ?>

                        <?php if ($has('reference_facture')): ?>
                            <div class="col-md-4">
                                <label class="form-label fw-semibold small">Référence facture</label>
                                <input type="text" name="reference_facture" class="form-control rounded-3"
                                       value="<?= htmlspecialchars((string)($edit_data['reference_facture'] ?? '')) ?>"
                                       placeholder="Ex : FAC-2024-001">
                            </div>
                        <?php endif; ?>

                        <!-- ===== CHOIX DE LA CAISSE À DÉBITER ===== -->
                        <div class="col-md-12">
                                <div class="p-3 rounded-3" style="background: #ECFDF5; border: 1px solid #A7F3D0;">
                                    <label class="form-label fw-semibold small mb-2" style="color:#065F46;">
                                        <i class="fas fa-cash-register me-1"></i> Caisse à débiter <span class="text-danger">*</span>
                                    </label>
                                    <select name="id_caisse" class="form-select rounded-3" required
                                            style="font-weight:600; color:#065F46; border: 1px solid #A7F3D0;">
                                        <option value="" <?= $selected_caisse === 0 ? 'selected' : '' ?>>Choisissez une caisse</option>
                                        <?php foreach ($caisses as $c): ?>
                                            <option value="<?= (int)$c['id_caisse'] ?>"
                                                <?= (int)$c['id_caisse'] === $selected_caisse ? 'selected' : '' ?>>
                                                <?= htmlspecialchars((string)($c[$col_caisse_nom] ?? '')) ?>
                                                — Solde : <?= number_format((float)($c['solde_actuel'] ?? 0), 0, ',', ' ') ?> FCFA
                                                <?= (int)$c['id_caisse'] === (int)$id_caisse_principale ? ' (principale)' : '' ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                        </div>

                        <?php if ($has('note')): ?>
                            <div class="col-md-12">
                                <label class="form-label fw-semibold small">Note</label>
                                <textarea name="note" rows="2" class="form-control rounded-3"><?= htmlspecialchars((string)($edit_data['note'] ?? '')) ?></textarea>
                            </div>
                        <?php endif; ?>

                        <div class="col-md-12">
                            <div class="alert mb-3 rounded-3 border-0" style="background: #FEF3C7; border-left: 4px solid #F59E0B !important;">
                                <small style="color: #B45309;">
                                    <i class="fas fa-info-circle"></i>
                                    <strong>Important :</strong> Le montant de la dépense sera <strong>immédiatement déduit de la caisse sélectionnée</strong> dès l'enregistrement.
                                </small>
                            </div>
                        </div>

                        <div class="col-md-12 d-flex gap-2">
                            <button type="submit" class="btn rounded-pill fw-semibold px-4"
                                    style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none;"
                                    <?= empty($caisses) ? 'disabled' : '' ?>>
                                <i class="fas fa-save me-1"></i> <?= !empty($edit_data) ? 'Modifier' : 'Ajouter' ?>
                            </button>
                            <?php if (!empty($edit_data)): ?>
                                <a href="admin_depenses.php" class="btn rounded-pill fw-semibold px-4" style="background: #94a3b8; color: white; border: none;">
                                    <i class="fas fa-times me-1"></i> Annuler
                                </a>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>
            </div>

            <!-- ===== TABLEAU DES DÉPENSES ===== -->
            <div class="card border-0 rounded-4 shadow-sm">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-list me-2" style="color: #D4AF37;"></i>
                            Historique des dépenses
                        </h6>
                        <span class="badge rounded-pill fw-semibold"
                              style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.75rem; padding: 6px 14px;">
                            <?= count($depenses_list) ?> dépense(s)
                        </span>
                    </div>

                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <?php if ($has('numero_depense')): ?><th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Numéro</th><?php endif; ?>
                                    <?php if ($has('date_depense')): ?><th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Date</th><?php endif; ?>
                                    <?php if ($has('description')): ?><th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Description</th><?php endif; ?>
                                    <?php if ($has('montant')): ?><th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Montant</th><?php endif; ?>
                                    <?php if ($has('mode_paiement')): ?><th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Mode</th><?php endif; ?>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Caisse</th>
                                    <?php if ($has('statut')): ?><th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Statut</th><?php endif; ?>
                                    <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($depenses_list)): ?>
                                    <tr>
                                        <td colspan="8" class="text-center py-5 text-secondary">
                                            <i class="fas fa-inbox" style="font-size: 2.5rem; color: #CBD5E1;"></i>
                                            <p class="mt-3 mb-0 fw-semibold">Aucune dépense enregistrée.</p>
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($depenses_list as $depense):
                                        $dep_desc = (string)($depense['description'] ?? '');
                                        $dep_desc_court = mb_substr($dep_desc, 0, 70);
                                        $dep_mode = (string)($depense['mode_paiement'] ?? '');
                                        $dep_statut = (string)($depense['statut'] ?? 'en_attente');
                                    ?>
                                        <tr>
                                            <?php if ($has('numero_depense')): ?>
                                                <td><strong style="color: #0A2540;"><?= htmlspecialchars((string)($depense['numero_depense'] ?? '-')) ?></strong></td>
                                            <?php endif; ?>
                                            <?php if ($has('date_depense')): ?>
                                                <td class="text-secondary small"><?= !empty($depense['date_depense']) ? htmlspecialchars(date('d/m/Y', strtotime($depense['date_depense']))) : '-' ?></td>
                                            <?php endif; ?>
                                            <?php if ($has('description')): ?>
                                                <td><?= htmlspecialchars($dep_desc_court) ?><?= mb_strlen($dep_desc) > 70 ? '...' : '' ?></td>
                                            <?php endif; ?>
                                            <?php if ($has('montant')): ?>
                                                <td class="text-end"><strong style="color: #DC2626;"><?= number_format((float)($depense['montant'] ?? 0), 0, ',', ' ') ?> FCFA</strong></td>
                                            <?php endif; ?>
                                            <?php if ($has('mode_paiement')): ?>
                                                <td class="text-secondary small"><?= htmlspecialchars($dep_mode !== '' ? ucfirst($dep_mode) : '-') ?></td>
                                            <?php endif; ?>
                                            <td class="text-secondary small"><?= htmlspecialchars((string)($depense['nom_caisse'] ?? '-')) ?></td>
                                            <?php if ($has('statut')): ?>
                                                <td>
                                                    <?php
                                                    $statut_class = 'statut-en_attente';
                                                    $statut_label = 'En attente';
                                                    switch($dep_statut) {
                                                        case 'valide':  $statut_class = 'statut-partielle'; $statut_label = 'Validé';  break;
                                                        case 'paye':    $statut_class = 'statut-payee';     $statut_label = 'Payé';    break;
                                                        case 'refuse':  $statut_class = 'statut-refuse';    $statut_label = 'Refusé';  break;
                                                    }
                                                    ?>
                                                    <span class="badge-statut <?= $statut_class ?>"><?= $statut_label ?></span>
                                                </td>
                                            <?php endif; ?>
                                            <td>
                                                <div class="d-flex gap-1 justify-content-end">
                                                    <a href="admin_depenses.php?action=edit&id=<?= (int)$depense['id_depense'] ?>"
                                                       class="btn btn-sm rounded-circle d-flex align-items-center justify-content-center"
                                                       style="width: 34px; height: 34px; background: #DBEAFE; color: #2563EB; border: none;"
                                                       title="Modifier">
                                                        <i class="fas fa-edit"></i>
                                                    </a>

                                                    <?php if ($has('statut') && $dep_statut === 'en_attente'): ?>
                                                        <form method="POST" style="display:inline;" onsubmit="return confirm('Valider cette dépense ?');">
                                                            <input type="hidden" name="action" value="validate">
                                                            <input type="hidden" name="id_depense" value="<?= (int)$depense['id_depense'] ?>">
                                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string)$csrf_token) ?>">
                                                            <button type="submit"
                                                                    class="btn btn-sm rounded-circle d-flex align-items-center justify-content-center"
                                                                    style="width: 34px; height: 34px; background: #DBEAFE; color: #2563EB; border: none;"
                                                                    title="Valider">
                                                                <i class="fas fa-check"></i>
                                                            </button>
                                                        </form>
                                                    <?php endif; ?>

                                                    <?php if ($has('statut') && $dep_statut === 'valide'): ?>
                                                        <form method="POST" style="display:inline;" onsubmit="return confirm('Marquer comme payée ?');">
                                                            <input type="hidden" name="action" value="pay">
                                                            <input type="hidden" name="id_depense" value="<?= (int)$depense['id_depense'] ?>">
                                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string)$csrf_token) ?>">
                                                            <button type="submit"
                                                                    class="btn btn-sm rounded-circle d-flex align-items-center justify-content-center"
                                                                    style="width: 34px; height: 34px; background: #DCFCE7; color: #059669; border: none;"
                                                                    title="Marquer comme payé">
                                                                <i class="fas fa-money-bill-wave"></i>
                                                            </button>
                                                        </form>
                                                    <?php endif; ?>

                                                    <?php if (!$has('statut') || $dep_statut !== 'paye'): ?>
                                                        <form method="POST" style="display:inline;" onsubmit="return confirm('Supprimer cette dépense ? Le montant sera remboursé à la caisse.');">
                                                            <input type="hidden" name="action" value="delete">
                                                            <input type="hidden" name="id_depense" value="<?= (int)$depense['id_depense'] ?>">
                                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string)$csrf_token) ?>">
                                                            <button type="submit"
                                                                    class="btn btn-sm rounded-circle d-flex align-items-center justify-content-center"
                                                                    style="width: 34px; height: 34px; background: #FEE2E2; color: #DC2626; border: none;"
                                                                    title="Supprimer">
                                                                <i class="fas fa-trash"></i>
                                                            </button>
                                                        </form>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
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

<!-- ===== BOOTSTRAP JS ===== -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>