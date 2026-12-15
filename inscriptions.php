<?php
// admin_inscriptions.php - Gestion des inscriptions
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

// Rôles autorisés
$roles_autorises = ['DAF', 'DG', 'DGA', 'PROMOTEUR', 'DIRECTEUR_ETUDES'];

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

// Détection clé primaire eleves
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM eleves LIKE 'id_eleve'");
    $primary_key = $stmt->rowCount() > 0 ? 'id_eleve' : 'id';
} catch (PDOException $e) {
    $primary_key = 'id';
}

// ---------- Fonctions utilitaires ----------
function tableExists($pdo, $table) {
    $stmt = $pdo->prepare("SHOW TABLES LIKE ?");
    $stmt->execute([$table]);
    return $stmt->rowCount() > 0;
}

function getLabel($row, $candidates = ['libelle','nom','label','designation','intitule','titre']) {
    foreach ($candidates as $c) {
        if (isset($row[$c]) && $row[$c] !== '') return $row[$c];
    }
    return 'N° ' . ($row['id'] ?? '-');
}

function classLabel($c) {
    if (!$c) return '-';
    return $c['libelle'] ?? '-';
}

function anneeLabel($a) {
    return $a ? ($a['libelle'] ?? ('N°' . $a['id_annee'])) : '-';
}

function generateNumeroRecu($pdo) {
    do {
        $num = 'REC-' . date('Y') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM paiements WHERE numero_recu = ?");
        $stmt->execute([$num]);
        $exists = (int)$stmt->fetchColumn() > 0;
    } while ($exists);
    return $num;
}

// ---------- Chargement des tables liées ----------
$eleves_liste = $pdo->query("SELECT $primary_key AS id_eleve, nom, prenom, matricule FROM eleves ORDER BY nom, prenom")->fetchAll();

$classes = [];
try {
    $stmt = $pdo->query("SELECT c.*, n.libelle as niveau_libelle FROM classes c LEFT JOIN niveaux n ON n.id_niveau = c.id_niveau ORDER BY c.libelle");
    $classes = $stmt->fetchAll();
} catch (PDOException $e) {
    $classes = [];
}

$classes_map = [];
foreach ($classes as $c) $classes_map[$c['id_classe']] = $c;

$annees = [];
try {
    $stmt = $pdo->query("SELECT * FROM annees_scolaires ORDER BY id_annee DESC");
    $annees = $stmt->fetchAll();
} catch (PDOException $e) {
    $annees = [];
}

$annees_map = [];
foreach ($annees as $a) $annees_map[$a['id_annee']] = $a;

// Année par défaut : la première "active"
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

// Effectifs par classe et par année (pour le contrôle de capacité)
$inscr_counts = [];
try {
    $stmt = $pdo->query("SELECT id_classe, id_annee, COUNT(*) AS nb FROM inscriptions GROUP BY id_classe, id_annee");
    foreach ($stmt->fetchAll() as $r) {
        $inscr_counts[(int)$r['id_annee']][(int)$r['id_classe']] = (int)$r['nb'];
    }
} catch (PDOException $e) { 
    $inscr_counts = []; 
}

// Données pour le JavaScript
$classes_js = [];
foreach ($classes as $c) {
    $classes_js[$c['id_classe']] = [
        'capacite' => (int)($c['capacite'] ?? 0),
        'frais'    => (float)($c['frais_scolaire'] ?? 0),
        'nom'      => classLabel($c)
    ];
}
$classes_json = json_encode($classes_js);
$counts_json  = json_encode($inscr_counts);

$can_add = !empty($eleves_liste) && !empty($classes) && !empty($annees);

// ---------- AJOUT / MODIFICATION ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $edit_id    = (int)($_POST['edit_id'] ?? 0);
    $eleve_id   = (int)($_POST['eleve_id'] ?? 0);
    $classe_id  = (int)($_POST['classe_id'] ?? 0);
    $annee_id   = (int)($_POST['annee_scolaire_id'] ?? 0);
    $type       = in_array($_POST['type_inscription'] ?? '', ['inscription','reinscription']) ? $_POST['type_inscription'] : 'inscription';
    $date_inscription = !empty($_POST['date_inscription']) ? $_POST['date_inscription'] : date('Y-m-d');
    $montant    = (float)str_replace(',', '.', $_POST['montant_inscription'] ?? '0');
    $remise     = (float)str_replace(',', '.', $_POST['remise'] ?? '0');
    $montant_net = max(0, $montant - $remise);
    $statut     = in_array($_POST['statut'] ?? '', ['en_attente','partielle','payee']) ? $_POST['statut'] : 'en_attente';

    $encaisser  = isset($_POST['encaisser']) && $edit_id === 0;
    $caisse_id  = !empty($_POST['caisse_id']) ? (int)$_POST['caisse_id'] : null;

    $errors = [];
    if ($eleve_id <= 0)  $errors[] = "Veuillez sélectionner un élève.";
    if ($classe_id <= 0) $errors[] = "Veuillez sélectionner une classe.";
    if ($annee_id <= 0)  $errors[] = "Veuillez sélectionner une année scolaire.";
    if ($encaisser && !$caisse_id) $errors[] = "Sélectionnez une caisse pour encaisser le paiement.";

    $classe_row = $classes_map[$classe_id] ?? null;
    $annee_row  = $annees_map[$annee_id] ?? null;

    // Année ouverte uniquement pour une nouvelle inscription
    if ($edit_id === 0 && $annee_row && ($annee_row['active'] ?? 0) != 1) {
        $errors[] = "L'année scolaire " . anneeLabel($annee_row) . " n'est pas active. Aucune inscription possible.";
    }

    // Contrôle de capacité de la classe
    if ($classe_row && $annee_id > 0) {
        $cap = (int)($classe_row['capacite'] ?? 0);
        if ($cap > 0) {
            $sql_cnt = "SELECT COUNT(*) FROM inscriptions WHERE id_classe = ? AND id_annee = ?";
            $p_cnt = [$classe_id, $annee_id];
            if ($edit_id > 0) { $sql_cnt .= " AND id_inscription != ?"; $p_cnt[] = $edit_id; }
            $stmt = $pdo->prepare($sql_cnt);
            $stmt->execute($p_cnt);
            $nb = (int)$stmt->fetchColumn();
            if ($nb >= $cap) {
                $errors[] = "La classe " . classLabel($classe_row) . " est complète ($nb/$cap élèves).";
            }
        }
    }

    // Anti-doublon élève + année
    if ($eleve_id > 0 && $annee_id > 0) {
        $sql_dup = "SELECT COUNT(*) FROM inscriptions WHERE id_eleve = ? AND id_annee = ?";
        $p_dup = [$eleve_id, $annee_id];
        if ($edit_id > 0) { $sql_dup .= " AND id_inscription != ?"; $p_dup[] = $edit_id; }
        $stmt = $pdo->prepare($sql_dup);
        $stmt->execute($p_dup);
        if ((int)$stmt->fetchColumn() > 0) {
            $errors[] = "Cet élève est déjà inscrit pour cette année scolaire.";
        }
    }

    if (empty($errors)) {
        try {
            $pdo->beginTransaction();

            if ($edit_id > 0) {
                $stmt = $pdo->prepare("UPDATE inscriptions SET
                    id_eleve = ?, id_classe = ?, id_annee = ?, type_inscription = ?,
                    date_inscription = ?, montant_inscription = ?, remise = ?, montant_net = ?, statut = ?
                    WHERE id_inscription = ?");
                $stmt->execute([$eleve_id, $classe_id, $annee_id, $type, $date_inscription, $montant, $remise, $montant_net, $statut, $edit_id]);
                $inscription_id = $edit_id;
                $success = "Inscription mise à jour avec succès.";
            } else {
                $stmt = $pdo->prepare("INSERT INTO inscriptions
                    (id_eleve, id_classe, id_annee, type_inscription, date_inscription,
                     montant_inscription, remise, montant_net, statut)
                    VALUES (?,?,?,?,?,?,?,?,?)");
                $stmt->execute([$eleve_id, $classe_id, $annee_id, $type, $date_inscription, $montant, $remise, $montant_net, $statut]);
                $inscription_id = (int)$pdo->lastInsertId();
                $success = "Inscription enregistrée avec succès.";
            }

            // ===== LIAISON PAIEMENTS + CAISSES =====
            if ($encaisser && $montant_net > 0 && $caisse_id) {
                $nom_eleve = '';
                foreach ($eleves_liste as $e) {
                    if ($e['id_eleve'] == $eleve_id) { 
                        $nom_eleve = $e['nom'] . ' ' . $e['prenom']; 
                        break; 
                    }
                }
                $motif_paiement = "Frais d'" . ($type === 'reinscription' ? 'réinscription' : 'inscription') .
                                  " - " . anneeLabel($annee_row) . " ($nom_eleve)";

                $numero_recu = generateNumeroRecu($pdo);
                $stmt = $pdo->prepare("INSERT INTO paiements
                    (numero_recu, id_eleve, id_type_frais, montant_paye, montant_total,
                     date_paiement, reference_paiement, motif, observation, statut, recu_par, id_caisse)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([
                    $numero_recu, $eleve_id, null, $montant_net, $montant_net,
                    date('Y-m-d H:i:s'), null, $motif_paiement,
                    "Inscription N° $inscription_id", 'valide', $_SESSION['user_id'], $caisse_id
                ]);

                // Mise à jour du solde de la caisse
                $pdo->prepare("UPDATE caisses SET solde_actuel = solde_actuel + ? WHERE id_caisse = ?")
                    ->execute([$montant_net, $caisse_id]);

                // Mise à jour du statut de l'inscription
                $pdo->prepare("UPDATE inscriptions SET statut = 'payee' WHERE id_inscription = ?")->execute([$inscription_id]);

                $success .= " Reçu $numero_recu généré et caisse mise à jour.";
            }

            $pdo->commit();
        } catch (Exception $e) {
            $pdo->rollBack();
            $error = "Erreur lors de l'enregistrement : " . $e->getMessage();
        }
    } else {
        $error = implode("<br>", $errors);
    }
}

// ---------- ACTIONS GET ----------
if (isset($_GET['action']) && isset($_GET['id'])) {
    $id = (int)$_GET['id'];
    if ($_GET['action'] === 'delete') {
        $pdo->prepare("DELETE FROM inscriptions WHERE id_inscription = ?")->execute([$id]);
        header('Location: admin_inscriptions.php?msg=deleted'); 
        exit;
    }
    if ($_GET['action'] === 'statut' && isset($_GET['statut'])) {
        $new_statut = in_array($_GET['statut'], ['en_attente','partielle','payee']) ? $_GET['statut'] : 'en_attente';
        $pdo->prepare("UPDATE inscriptions SET statut = ? WHERE id_inscription = ?")->execute([$new_statut, $id]);
        header('Location: admin_inscriptions.php?msg=statut'); 
        exit;
    }
}

if (isset($_GET['msg'])) {
    if ($_GET['msg'] === 'deleted') $info = "L'inscription a été supprimée.";
    if ($_GET['msg'] === 'statut')  $info = "Le statut de l'inscription a été mis à jour.";
}

// ---------- DONNÉES POUR MODIFICATION ----------
$edit_inscription = null;
$open_modal_on_load = false;
if (isset($_GET['action']) && $_GET['action'] === 'edit' && isset($_GET['id'])) {
    $stmt = $pdo->prepare("SELECT * FROM inscriptions WHERE id_inscription = ?");
    $stmt->execute([(int)$_GET['id']]);
    $edit_inscription = $stmt->fetch();
    if ($edit_inscription) $open_modal_on_load = true;
}

// ---------- RECHERCHE + FILTRES + LISTE ----------
$search_term = trim($_GET['search'] ?? '');
$f_annee     = (int)($_GET['annee'] ?? 0);
$f_classe    = (int)($_GET['classe'] ?? 0);
$f_statut    = $_GET['statut'] ?? '';

$query = "SELECT i.*, e.nom, e.prenom, e.matricule
          FROM inscriptions i
          LEFT JOIN eleves e ON e.$primary_key = i.id_eleve
          WHERE 1=1";
$params = [];

if ($search_term !== '') {
    $query .= " AND (e.nom LIKE ? OR e.prenom LIKE ? OR e.matricule LIKE ?)";
    $params[] = "%$search_term%";
    $params[] = "%$search_term%";
    $params[] = "%$search_term%";
}
if ($f_annee > 0)  { 
    $query .= " AND i.id_annee = ?";  
    $params[] = $f_annee; 
}
if ($f_classe > 0) { 
    $query .= " AND i.id_classe = ?";         
    $params[] = $f_classe; 
}
if ($f_statut !== '') { 
    $query .= " AND i.statut = ?";         
    $params[] = $f_statut; 
}
$query .= " ORDER BY i.id_inscription DESC";

$stmt = $pdo->prepare($query);
$stmt->execute($params);
$inscriptions = $stmt->fetchAll();

// ---------- STATISTIQUES ----------
$nb_total     = (int)$pdo->query("SELECT COUNT(*) FROM inscriptions")->fetchColumn();
$nb_payee     = (int)$pdo->query("SELECT COUNT(*) FROM inscriptions WHERE statut = 'payee'")->fetchColumn();
$nb_attente   = (int)$pdo->query("SELECT COUNT(*) FROM inscriptions WHERE statut = 'en_attente'")->fetchColumn();
$nb_partielle = (int)$pdo->query("SELECT COUNT(*) FROM inscriptions WHERE statut = 'partielle'")->fetchColumn();
$total_encaisse = (float)$pdo->query("SELECT COALESCE(SUM(montant_net),0) FROM inscriptions WHERE statut = 'payee'")->fetchColumn();

// Messages non lus
$stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE id_destinataire = ? AND lu = 0");
$stmt->execute([$_SESSION['user_id']]);
$non_lus = (int)$stmt->fetch()['total'];

// Statistiques générales pour la sidebar
$total_actualites = (int)$pdo->query("SELECT COUNT(*) as total FROM actualites")->fetch()['total'];
$total_eleves = (int)$pdo->query("SELECT COUNT(*) as total FROM eleves WHERE statut = 'ACTIF'")->fetch()['total'];
$total_classes = (int)$pdo->query("SELECT COUNT(*) as total FROM classes")->fetch()['total'];
$total_enseignants = (int)$pdo->query("SELECT COUNT(*) as total FROM enseignants WHERE actif = 1")->fetch()['total'];
$total_personnel = (int)$pdo->query("SELECT COUNT(*) as total FROM personnel_administratif WHERE actif = 1")->fetch()['total'];

// ---------- IMPRESSION FICHE ----------
if (isset($_GET['print']) && $_GET['print'] === 'fiche' && isset($_GET['id'])) {
    $stmt = $pdo->prepare("
        SELECT i.*, e.nom, e.prenom, e.matricule, e.date_naissance, e.sexe,
               c.libelle as classe_libelle, a.libelle as annee_libelle
        FROM inscriptions i
        LEFT JOIN eleves e ON e.$primary_key = i.id_eleve
        LEFT JOIN classes c ON c.id_classe = i.id_classe
        LEFT JOIN annees_scolaires a ON a.id_annee = i.id_annee
        WHERE i.id_inscription = ?
    ");
    $stmt->execute([(int)$_GET['id']]);
    $st = $stmt->fetch();
    if ($st) {
        ?>
        <!DOCTYPE html>
        <html lang="fr">
        <head>
            <meta charset="UTF-8">
            <title>Fiche d'inscription - <?= htmlspecialchars($st['nom'] ?? '') ?></title>
            <style>
                body { font-family: Arial, sans-serif; margin: 40px; color: #333; background:#f0f4f8; }
                .fiche-header { display:flex; align-items:center; justify-content:center; gap:20px;
                    border-bottom:3px double #1a365d; padding-bottom:20px; margin-bottom:25px; background:#1a365d; padding:20px; border-radius:10px 10px 0 0; }
                .fiche-header img { height:90px; width:90px; border-radius:50%; object-fit:cover; border:3px solid #fff; }
                .fiche-header h2 { color:#fff; margin:0 0 5px 0; font-size:20px; }
                .fiche-header h3 { color:#93c5fd; margin:0; font-size:16px; font-weight:normal; }
                .card { border:2px solid #1a365d; padding:30px; border-radius:0 0 10px 10px; max-width:650px; margin:auto; background:white; }
                .info-group { margin-bottom:12px; font-size:14px; padding:8px 12px; border-bottom:1px solid #e2e8f0; }
                .info-group label { font-weight:bold; display:inline-block; width:200px; color:#1a365d; }
                .montant-box { background:linear-gradient(135deg, #1a365d, #3b82f6); padding:15px; text-align:center; font-size:18px; font-weight:bold; color:#fff; margin:20px 0; border-radius:8px; }
                .montant-box span { color:#93c5fd; }
                .signatures { display:flex; justify-content:space-between; margin-top:50px; }
                .signatures div { text-align:center; font-size:13px; font-weight:bold; color:#1a365d; }
                .signatures .space { height:70px; }
                .footer { margin-top:30px; text-align:center; font-size:11px; color:#64748b; border-top:1px solid #e2e8f0; padding-top:10px; }
            </style>
        </head>
        <body onload="window.print()">
            <div class="fiche-header">
                <img src="de.jpg" alt="Logo">
                <div>
                    <h2>CENTRE SCOLAIRE HENRI ASNATH</h2>
                    <h3>FICHE D'INSCRIPTION</h3>
                </div>
                <img src="de.jpg" alt="Logo">
            </div>
            <div class="card">
                <div class="info-group"><label>N° Inscription :</label> #<?= $st['id_inscription'] ?></div>
                <div class="info-group"><label>Élève :</label> <?= htmlspecialchars(($st['nom'] ?? '-') . ' ' . ($st['prenom'] ?? '')) ?></div>
                <div class="info-group"><label>Matricule :</label> <?= htmlspecialchars($st['matricule'] ?? '-') ?></div>
                <?php if (!empty($st['date_naissance'])): ?>
                <div class="info-group"><label>Date de naissance :</label> <?= date('d/m/Y', strtotime($st['date_naissance'])) ?></div>
                <?php endif; ?>
                <div class="info-group"><label>Classe :</label> <?= htmlspecialchars($st['classe_libelle'] ?? '-') ?></div>
                <div class="info-group"><label>Année scolaire :</label> <?= htmlspecialchars($st['annee_libelle'] ?? '-') ?></div>
                <div class="info-group"><label>Type :</label> <?= $st['type_inscription'] === 'reinscription' ? 'Réinscription' : 'Inscription' ?></div>
                <div class="info-group"><label>Date d'inscription :</label> <?= date('d/m/Y', strtotime($st['date_inscription'])) ?></div>
                <div class="montant-box">
                    Montant : <span><?= number_format((float)$st['montant_inscription'], 0, ',', ' ') ?></span>
                    | Remise : <span><?= number_format((float)$st['remise'], 0, ',', ' ') ?></span>
                    | NET : <span><?= number_format((float)$st['montant_net'], 0, ',', ' ') ?></span>
                </div>
                <div class="info-group"><label>Statut :</label> 
                    <span style="background:<?= $st['statut'] === 'payee' ? '#22c55e' : '#f59e0b' ?>; color:#fff; padding:3px 12px; border-radius:12px; font-size:12px; font-weight:bold;">
                        <?= strtoupper(str_replace('_', ' ', $st['statut'])) ?>
                    </span>
                </div>
                <div class="signatures">
                    <div>La Direction<div class="space"></div>_____________________</div>
                    <div>Le Parent<div class="space"></div>_____________________</div>
                </div>
            </div>
            <div class="footer"><p>Document généré le <?= date('d/m/Y à H:i') ?> - Centre Scolaire Henri Asnath</p></div>
        </body>
        </html>
        <?php
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestion des Inscriptions</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        /* Styles identiques à l'original */
        :root { 
            --primary:#0a1628; 
            --secondary:#1a365d; 
            --secondary-light:#2d5a8a;
            --blue-sky:#3b82f6; 
            --blue-light:#93c5fd; 
            --success:#22c55e; 
            --danger:#ef4444; 
            --warning:#f59e0b;
            --sidebar-width:250px; 
        }
        * { box-sizing:border-box; margin:0; padding:0; font-family:'Segoe UI',Tahoma,Geneva,Verdana,sans-serif; }
        body { display:flex; background:#f0f4f8; color:#1e293b; min-height:100vh; }

        /* ===== SIDEBAR ===== */
        .sidebar { width:var(--sidebar-width); background:linear-gradient(180deg, #0a1628, #1a365d); color:white; padding:20px 0; position:fixed; height:100vh; display:flex; flex-direction:column; justify-content:space-between; box-shadow:4px 0 20px rgba(10,22,40,0.3); }
        .sidebar .brand { font-size:20px; font-weight:bold; padding:0 20px 20px 20px; border-bottom:1px solid rgba(255,255,255,0.08); display:flex; align-items:center; gap:10px; }
        .sidebar .brand img { height:40px; width:40px; border-radius:50%; object-fit:cover; border:2px solid rgba(255,255,255,0.2); }
        .sidebar ul { list-style:none; margin-top:20px; }
        .sidebar ul li a { display:flex; align-items:center; gap:12px; padding:12px 20px; color:rgba(255,255,255,0.7); text-decoration:none; transition:all 0.3s; font-size:14px; border-left:3px solid transparent; }
        .sidebar ul li a:hover, .sidebar ul li a.active { background:rgba(255,255,255,0.06); color:white; border-left-color:#3b82f6; }
        .sidebar ul li a i { width:20px; }
        .logout-btn { margin:20px; padding:10px; background:rgba(239,68,68,0.6); color:white; text-align:center; text-decoration:none; border-radius:8px; display:flex; align-items:center; justify-content:center; gap:8px; transition:all 0.3s; border:1px solid rgba(239,68,68,0.2); }
        .logout-btn:hover { background:rgba(239,68,68,0.8); }

        /* ===== MAIN ===== */
        .main { margin-left:var(--sidebar-width); flex:1; padding:25px; }

        /* ===== TOPBAR ===== */
        .topbar { display:flex; justify-content:space-between; align-items:center; margin-bottom:25px; background:white; padding:15px 25px; border-radius:12px; box-shadow:0 2px 10px rgba(0,0,0,0.04); border:1px solid #e2e8f0; }
        .topbar h1 { font-size:22px; color:#0a1628; display:flex; align-items:center; gap:10px; }
        .topbar h1 img { height:40px; width:40px; border-radius:50%; object-fit:cover; border:2px solid #e2e8f0; }
        .topbar h1 i { color:#1a365d; }
        .user-info { display:flex; align-items:center; gap:12px; }
        .user-info .avatar { width:38px; height:38px; border-radius:50%; background:linear-gradient(135deg, #1a365d, #3b82f6); color:white; display:flex; align-items:center; justify-content:center; font-weight:bold; }
        .user-info .name { font-weight:600; font-size:14px; color:#0a1628; }
        .user-info .role { font-size:12px; color:#64748b; }

        /* ===== ALERTS ===== */
        .alert { padding:12px 20px; border-radius:8px; margin-bottom:20px; display:flex; align-items:center; gap:10px; }
        .alert-success { background:#d1fae5; color:#065f46; border-left:4px solid #22c55e; }
        .alert-error { background:#fee2e2; color:#991b1b; border-left:4px solid #ef4444; }
        .alert-info { background:#dbeafe; color:#1a365d; border-left:4px solid #3b82f6; }
        .alert-warning { background:#fef3c7; color:#92400e; border-left:4px solid #f59e0b; }

        /* ===== STATS ===== */
        .stats-row { display:grid; grid-template-columns:repeat(4,1fr); gap:15px; margin-bottom:20px; }
        .stat-card { background:white; border-radius:12px; padding:18px; box-shadow:0 2px 10px rgba(0,0,0,0.04); display:flex; align-items:center; gap:15px; border:1px solid #e2e8f0; transition:transform 0.3s; }
        .stat-card:hover { transform:translateY(-3px); box-shadow:0 8px 25px rgba(26,54,93,0.1); }
        .stat-card .icon { width:48px; height:48px; border-radius:10px; display:flex; align-items:center; justify-content:center; font-size:20px; color:white; }
        .stat-card .value { font-size:20px; font-weight:bold; color:#0a1628; }
        .stat-card .label { font-size:12px; color:#64748b; }

        /* ===== SEARCH ===== */
        .search-bar { background:white; padding:15px 20px; border-radius:12px; margin-bottom:20px; box-shadow:0 2px 10px rgba(0,0,0,0.04); border:1px solid #e2e8f0; }
        .search-form { display:flex; gap:15px; align-items:flex-end; flex-wrap:wrap; }
        .form-group { display:flex; flex-direction:column; gap:5px; }
        .form-group label { font-size:13px; font-weight:600; color:#1a365d; }
        .form-group input, .form-group select, .form-group textarea { padding:9px 12px; border:2px solid #e2e8f0; border-radius:8px; font-size:14px; outline:none; background:#f8fafc; transition:all 0.3s; }
        .form-group input:focus, .form-group select:focus { border-color:#3b82f6; box-shadow:0 0 0 4px rgba(59,130,246,0.1); background:white; }

        /* ===== BUTTONS ===== */
        .btn { padding:9px 16px; border:none; border-radius:8px; cursor:pointer; font-weight:600; text-decoration:none; display:inline-flex; align-items:center; gap:8px; font-size:14px; transition:all 0.3s; }
        .btn:hover { transform:translateY(-2px); opacity:0.9; }
        .btn-search { background:linear-gradient(135deg, #1a365d, #3b82f6); color:white; }
        .btn-add { background:linear-gradient(135deg, #22c55e, #16a34a); color:white; }
        .btn-print { background:#8e44ad; color:white; }
        .btn-edit { background:#3b82f6; color:white; }
        .btn-pay { background:#22c55e; color:white; }
        .btn-delete { background:#ef4444; color:white; }

        .actions-bar { display:flex; justify-content:space-between; align-items:center; margin-bottom:15px; flex-wrap:wrap; gap:10px; }
        .actions-bar h2 { font-size:18px; color:#0a1628; display:flex; align-items:center; gap:10px; }

        /* ===== TABLE ===== */
        .table-container { background:white; border-radius:12px; box-shadow:0 2px 10px rgba(0,0,0,0.04); overflow:hidden; border:1px solid #e2e8f0; }
        .table-wrapper { overflow-x:auto; }
        table { width:100%; border-collapse:collapse; text-align:left; }
        th { background:#f8fafc; color:#1a365d; padding:12px 15px; font-size:12px; text-transform:uppercase; letter-spacing:0.5px; border-bottom:2px solid #e2e8f0; }
        td { padding:12px 15px; border-bottom:1px solid #f1f5f9; vertical-align:middle; font-size:14px; }
        tr:hover { background:#f0f7ff; }

        /* ===== BADGES ===== */
        .badge-type { padding:4px 10px; border-radius:12px; font-size:11px; font-weight:bold; }
        .type-inscription { background:#dbeafe; color:#1a365d; }
        .type-reinscription { background:#ede7f6; color:#5e35b1; }
        .badge-statut { padding:4px 10px; border-radius:12px; font-size:11px; font-weight:bold; text-transform:uppercase; }
        .statut-en_attente { background:#fef3c7; color:#92400e; }
        .statut-partielle { background:#dbeafe; color:#1a365d; }
        .statut-payee { background:#d1fae5; color:#065f46; }
        .badge-annee { padding:3px 10px; border-radius:12px; font-size:11px; font-weight:600; background:#dbeafe; color:#1a365d; }
        .montant-cell { font-weight:bold; color:#0a1628; }

        /* ===== ACTIONS ===== */
        .actions-cell { display:flex; gap:8px; }
        .actions-cell a { width:32px; height:32px; border-radius:6px; display:flex; align-items:center; justify-content:center; color:white; text-decoration:none; font-size:13px; transition:all 0.3s; }
        .actions-cell a:hover { transform:scale(1.1); }

        .empty-state { text-align:center; padding:40px 20px; color:#64748b; }
        .empty-state i { font-size:48px; color:#93c5fd; margin-bottom:10px; }

        /* ===== MODAL ===== */
        .modal { display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(10,22,40,0.5); z-index:1000; justify-content:center; align-items:center; backdrop-filter:blur(4px); }
        .modal.active { display:flex; }
        .modal-content { background:white; border-radius:12px; width:100%; max-width:720px; max-height:90vh; overflow-y:auto; padding:25px; box-shadow:0 5px 30px rgba(10,22,40,0.3); border:1px solid #e2e8f0; }
        .modal-header { display:flex; justify-content:space-between; align-items:center; border-bottom:2px solid #e2e8f0; padding-bottom:15px; margin-bottom:20px; }
        .modal-header h2 { font-size:18px; color:#0a1628; display:flex; align-items:center; gap:10px; }
        .modal-header h2 i { color:#1a365d; }
        .modal-close { background:none; border:none; font-size:24px; cursor:pointer; color:#94a3b8; transition:all 0.3s; }
        .modal-close:hover { color:#ef4444; transform:rotate(90deg); }

        .form-grid { display:grid; grid-template-columns:1fr 1fr; gap:15px; }
        .full-width { grid-column:span 2; }
        .required { color:#ef4444; }
        .btn-submit { grid-column:span 2; padding:12px; background:linear-gradient(135deg, #22c55e, #16a34a); color:white; border:none; border-radius:8px; font-weight:bold; font-size:16px; cursor:pointer; margin-top:10px; display:flex; align-items:center; justify-content:center; gap:8px; transition:all 0.3s; }
        .btn-submit:hover { transform:translateY(-2px); box-shadow:0 4px 15px rgba(34,197,94,0.3); }

        .net-display { background:#f0fdf4; border:2px solid #bbf7d0; padding:9px 12px; border-radius:8px; font-weight:bold; color:#065f46; font-size:16px; }
        .info-box { padding:9px 12px; border-radius:8px; font-size:13px; font-weight:600; background:#dbeafe; border:1px solid #93c5fd; color:#1a365d; }
        .paiement-section { background:#dbeafe; border:2px solid #93c5fd; border-radius:8px; padding:15px; margin-top:5px; display:none; }
        .paiement-section.active { display:block; }
        .checkbox-group { display:flex; align-items:center; gap:8px; }
        .checkbox-group input { width:18px; height:18px; accent-color:#1a365d; }

        @media (max-width:768px) {
            .sidebar { transform:translateX(-100%); position:fixed; z-index:200; }
            .main { margin-left:0; padding:15px; }
            .stats-row { grid-template-columns:1fr 1fr; }
            .form-grid { grid-template-columns:1fr; }
            .full-width { grid-column:span 1; }
        }
    </style>
</head>
<body>

<aside class="sidebar">
    <div>
        <div class="brand"><img src="de.jpg" alt="Logo"> CSHA</div>
        <ul>
            <li><a href="admin_daf.php"><i class="fas fa-tachometer-alt"></i> Tableau de bord</a></li>
            <li><a href="admin_eleves.php"><i class="fas fa-users"></i> Gestion Élèves</a></li>
            <li><a href="admin_inscriptions.php" class="active"><i class="fas fa-clipboard-list"></i> Inscriptions</a></li>
            <li><a href="admin_paiements.php"><i class="fas fa-money-bill-wave"></i> Paiements</a></li>
            <li><a href="admin_frais.php"><i class="fas fa-file-invoice-dollar"></i> Frais scolaires</a></li>
            <li><a href="admin_classes.php"><i class="fas fa-door-open"></i> Classes</a></li>
            <li><a href="annees_scolaires.php"><i class="fas fa-calendar-alt"></i> Années scolaires</a></li>
        </ul>
    </div>
    <a href="logout.php" class="logout-btn"><i class="fas fa-sign-out-alt"></i> Déconnexion</a>
</aside>

<main class="main">
    <div class="topbar">
        <h1><img src="de.jpg" alt="Logo"> <i class="fas fa-clipboard-list"></i> Gestion des Inscriptions</h1>
        <div class="user-info">
            <div class="avatar"><?= strtoupper(substr($user['prenom'] ?? 'U', 0, 1)) ?></div>
            <div>
                <div class="name"><?= htmlspecialchars(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? 'Utilisateur')) ?></div>
                <div class="role"><?= htmlspecialchars($role_nom ?? 'Administrateur') ?></div>
            </div>
        </div>
    </div>

    <?php if (isset($success)): ?><div class="alert alert-success"><i class="fas fa-check-circle"></i> <?= $success ?></div><?php endif; ?>
    <?php if (isset($error)): ?><div class="alert alert-error"><i class="fas fa-exclamation-circle"></i> <?= $error ?></div><?php endif; ?>
    <?php if (isset($info)): ?><div class="alert alert-info"><i class="fas fa-info-circle"></i> <?= $info ?></div><?php endif; ?>

    <?php if (!$can_add): ?>
        <div class="alert alert-warning">
            <i class="fas fa-exclamation-triangle"></i>
            Impossible de créer une inscription : vérifiez qu'il existe au moins un <strong>élève</strong>, une <strong>classe</strong> et une <strong>année scolaire</strong>.
        </div>
    <?php endif; ?>

    <!-- Statistiques -->
    <div class="stats-row">
        <div class="stat-card">
            <div class="icon" style="background:linear-gradient(135deg, #1a365d, #3b82f6);"><i class="fas fa-clipboard-list"></i></div>
            <div><div class="value"><?= $nb_total ?></div><div class="label">Total inscriptions</div></div>
        </div>
        <div class="stat-card">
            <div class="icon" style="background:linear-gradient(135deg, #22c55e, #16a34a);"><i class="fas fa-check-circle"></i></div>
            <div><div class="value"><?= $nb_payee ?></div><div class="label">Payées</div></div>
        </div>
        <div class="stat-card">
            <div class="icon" style="background:linear-gradient(135deg, #f59e0b, #d97706);"><i class="fas fa-hourglass-half"></i></div>
            <div><div class="value"><?= $nb_attente + $nb_partielle ?></div><div class="label">En attente / partielles</div></div>
        </div>
        <div class="stat-card">
            <div class="icon" style="background:linear-gradient(135deg, #8e44ad, #6b21a8);"><i class="fas fa-hand-holding-usd"></i></div>
            <div><div class="value"><?= number_format($total_encaisse, 0, ',', ' ') ?></div><div class="label">Total encaissé</div></div>
        </div>
    </div>

    <!-- Recherche / Filtres -->
    <div class="search-bar">
        <form method="GET" action="admin_inscriptions.php" class="search-form">
            <div class="form-group">
                <label><i class="fas fa-search"></i> Élève (nom, matricule)</label>
                <input type="text" name="search" value="<?= htmlspecialchars($search_term) ?>" placeholder="Entrez un terme...">
            </div>
            <div class="form-group">
                <label><i class="fas fa-calendar"></i> Année</label>
                <select name="annee">
                    <option value="">Toutes</option>
                    <?php foreach ($annees as $a): ?>
                        <option value="<?= $a['id_annee'] ?>" <?= $f_annee == $a['id_annee'] ? 'selected' : '' ?>><?= htmlspecialchars(anneeLabel($a)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label><i class="fas fa-door-open"></i> Classe</label>
                <select name="classe">
                    <option value="">Toutes</option>
                    <?php foreach ($classes as $c): ?>
                        <option value="<?= $c['id_classe'] ?>" <?= $f_classe == $c['id_classe'] ? 'selected' : '' ?>><?= htmlspecialchars(classLabel($c)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label><i class="fas fa-filter"></i> Statut</label>
                <select name="statut">
                    <option value="">Tous</option>
                    <option value="en_attente" <?= $f_statut === 'en_attente' ? 'selected' : '' ?>>En attente</option>
                    <option value="partielle" <?= $f_statut === 'partielle' ? 'selected' : '' ?>>Partielle</option>
                    <option value="payee" <?= $f_statut === 'payee' ? 'selected' : '' ?>>Payée</option>
                </select>
            </div>
            <button type="submit" class="btn btn-search"><i class="fas fa-search"></i> Filtrer</button>
            <a href="admin_inscriptions.php" class="btn" style="background:#94a3b8;color:white;"><i class="fas fa-times"></i> Réinitialiser</a>
        </form>
    </div>

    <div class="actions-bar">
        <h2><i class="fas fa-list"></i> Liste des Inscriptions <span style="color:#64748b;font-weight:normal;font-size:14px;">(<?= count($inscriptions) ?>)</span></h2>
        <?php if ($can_add): ?>
        <button type="button" class="btn btn-add" id="openModalBtn"><i class="fas fa-user-plus"></i> Nouvelle inscription</button>
        <?php endif; ?>
    </div>

    <!-- Tableau -->
    <div class="table-container">
        <div class="table-wrapper">
            <?php if (empty($inscriptions)): ?>
                <div class="empty-state">
                    <i class="fas fa-clipboard-list"></i>
                    <h3>Aucune inscription trouvée</h3>
                    <p>Enregistrez une nouvelle inscription ou modifiez vos filtres.</p>
                </div>
            <?php else: ?>
                <table>
                    <thead>
                        <tr>
                            <th>Élève</th>
                            <th>Classe</th>
                            <th>Année</th>
                            <th>Type</th>
                            <th>Date</th>
                            <th>Montant net</th>
                            <th>Statut</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($inscriptions as $i): ?>
                            <tr>
                                <td>
                                    <strong style="color:#0a1628;"><?= htmlspecialchars(($i['nom'] ?? '-') . ' ' . ($i['prenom'] ?? '')) ?></strong>
                                    <br><small style="color:#94a3b8;"><?= htmlspecialchars($i['matricule'] ?? '') ?></small>
                                </td>
                                <td><?= htmlspecialchars(classLabel($classes_map[$i['id_classe']] ?? null)) ?></td>
                                <td><span class="badge-annee"><?= htmlspecialchars(anneeLabel($annees_map[$i['id_annee']] ?? null)) ?></span></td>
                                <td><span class="badge-type type-<?= $i['type_inscription'] ?>"><?= $i['type_inscription'] === 'reinscription' ? 'Réinscription' : 'Inscription' ?></span></td>
                                <td><?= date('d/m/Y', strtotime($i['date_inscription'])) ?></td>
                                <td class="montant-cell"><?= number_format((float)$i['montant_net'], 0, ',', ' ') ?></td>
                                <td><span class="badge-statut statut-<?= $i['statut'] ?>"><?= strtoupper(str_replace('_', ' ', $i['statut'])) ?></span></td>
                                <td>
                                    <div class="actions-cell">
                                        <a href="admin_inscriptions.php?print=fiche&id=<?= $i['id_inscription'] ?>" target="_blank" class="btn-print" title="Imprimer la fiche"><i class="fas fa-print"></i></a>
                                        <a href="admin_inscriptions.php?action=edit&id=<?= $i['id_inscription'] ?>" class="btn-edit" title="Modifier"><i class="fas fa-edit"></i></a>
                                        <?php if ($i['statut'] !== 'payee'): ?>
                                            <a href="admin_inscriptions.php?action=statut&id=<?= $i['id_inscription'] ?>&statut=payee" class="btn-pay" title="Marquer payée" onclick="return confirm('Marquer cette inscription comme payée ?');"><i class="fas fa-check"></i></a>
                                        <?php endif; ?>
                                        <a href="admin_inscriptions.php?action=delete&id=<?= $i['id_inscription'] ?>" class="btn-delete" title="Supprimer" onclick="return confirm('Supprimer cette inscription ?');"><i class="fas fa-trash-alt"></i></a>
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

<!-- MODAL AJOUT / MODIFICATION -->
<div class="modal <?= $open_modal_on_load ? 'active' : '' ?>" id="inscriptionModal">
    <div class="modal-content">
        <div class="modal-header">
            <h2><i class="fas <?= $edit_inscription ? 'fa-edit' : 'fa-user-plus' ?>"></i> <?= $edit_inscription ? "Modifier l'Inscription" : 'Nouvelle Inscription' ?></h2>
            <button type="button" class="modal-close" id="closeModalBtn">&times;</button>
        </div>

        <form method="POST" action="admin_inscriptions.php">
            <input type="hidden" name="edit_id" value="<?= $edit_inscription['id_inscription'] ?? 0 ?>">

            <div class="form-grid">
                <div class="form-group full-width">
                    <label><i class="fas fa-user"></i> Élève <span class="required">*</span></label>
                    <select name="eleve_id" required>
                        <option value="">-- Sélectionner un élève --</option>
                        <?php foreach ($eleves_liste as $e): ?>
                            <option value="<?= $e['id_eleve'] ?>" <?= ($edit_inscription['id_eleve'] ?? 0) == $e['id_eleve'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($e['nom'] . ' ' . $e['prenom'] . ' (' . $e['matricule'] . ')') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label><i class="fas fa-door-open"></i> Classe <span class="required">*</span></label>
                    <select name="classe_id" id="classeSelect" required onchange="onClasseChange()">
                        <option value="">-- Sélectionner --</option>
                        <?php foreach ($classes as $c): ?>
                            <option value="<?= $c['id_classe'] ?>" <?= ($edit_inscription['id_classe'] ?? 0) == $c['id_classe'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars(classLabel($c)) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label><i class="fas fa-calendar"></i> Année scolaire <span class="required">*</span></label>
                    <select name="annee_scolaire_id" id="anneeSelect" required onchange="updateClasseInfo()">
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

                <div class="form-group full-width">
                    <div class="info-box" id="classeInfo" style="display:none;"></div>
                </div>

                <div class="form-group">
                    <label><i class="fas fa-tag"></i> Type</label>
                    <select name="type_inscription">
                        <option value="inscription" <?= ($edit_inscription['type_inscription'] ?? '') === 'inscription' ? 'selected' : '' ?>>Inscription</option>
                        <option value="reinscription" <?= ($edit_inscription['type_inscription'] ?? '') === 'reinscription' ? 'selected' : '' ?>>Réinscription</option>
                    </select>
                </div>

                <div class="form-group">
                    <label><i class="fas fa-calendar-alt"></i> Date d'inscription</label>
                    <input type="date" name="date_inscription" value="<?= htmlspecialchars($edit_inscription['date_inscription'] ?? date('Y-m-d')) ?>">
                </div>

                <div class="form-group">
                    <label><i class="fas fa-money-bill"></i> Montant inscription</label>
                    <input type="number" step="0.01" min="0" name="montant_inscription" id="montant_inscription" value="<?= htmlspecialchars($edit_inscription['montant_inscription'] ?? '0') ?>" oninput="calculNet()">
                </div>

                <div class="form-group">
                    <label><i class="fas fa-percent"></i> Remise</label>
                    <input type="number" step="0.01" min="0" name="remise" id="remise" value="<?= htmlspecialchars($edit_inscription['remise'] ?? '0') ?>" oninput="calculNet()">
                </div>

                <div class="form-group full-width">
                    <label><i class="fas fa-calculator"></i> Montant net à payer</label>
                    <div class="net-display" id="netDisplay">0</div>
                </div>

                <div class="form-group">
                    <label><i class="fas fa-info-circle"></i> Statut</label>
                    <select name="statut">
                        <option value="en_attente" <?= ($edit_inscription['statut'] ?? 'en_attente') === 'en_attente' ? 'selected' : '' ?>>En attente</option>
                        <option value="partielle" <?= ($edit_inscription['statut'] ?? '') === 'partielle' ? 'selected' : '' ?>>Partielle</option>
                        <option value="payee" <?= ($edit_inscription['statut'] ?? '') === 'payee' ? 'selected' : '' ?>>Payée</option>
                    </select>
                </div>

                <?php if (!$edit_inscription && !empty($caisses)): ?>
                <div class="form-group full-width checkbox-group">
                    <input type="checkbox" name="encaisser" id="encaisser" value="1">
                    <label for="encaisser" style="font-size:14px;color:#1a365d;"><i class="fas fa-hand-holding-usd"></i> Encaisser immédiatement (crée le reçu + met à jour la caisse)</label>
                </div>

                <div class="form-group full-width paiement-section" id="paiementSection">
                    <div class="form-grid">
                        <div class="form-group">
                            <label><i class="fas fa-cash-register"></i> Caisse <span class="required">*</span></label>
                            <select name="caisse_id">
                                <option value="">-- Sélectionner --</option>
                                <?php foreach ($caisses as $c): ?>
                                    <option value="<?= $c['id_caisse'] ?>"><?= htmlspecialchars($c['nom']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <button type="submit" class="btn-submit">
                    <i class="fas <?= $edit_inscription ? 'fa-save' : 'fa-plus-circle' ?>"></i>
                    <?= $edit_inscription ? 'Enregistrer les modifications' : "Enregistrer l'inscription" ?>
                </button>
            </div>
        </form>
    </div>
</div>

<script>
const CLASSES = <?= $classes_json ?>;
const COUNTS  = <?= $counts_json ?>;

document.addEventListener('DOMContentLoaded', function() {
    const modal = document.getElementById('inscriptionModal');
    const openBtn = document.getElementById('openModalBtn');
    if (openBtn) openBtn.addEventListener('click', () => modal.classList.add('active'));
    document.getElementById('closeModalBtn').addEventListener('click', () => {
        modal.classList.remove('active');
        if (window.location.search.includes('action=edit')) window.location.href = 'admin_inscriptions.php';
    });
    window.addEventListener('click', e => {
        if (e.target === modal) {
            modal.classList.remove('active');
            if (window.location.search.includes('action=edit')) window.location.href = 'admin_inscriptions.php';
        }
    });
    document.addEventListener('keydown', e => { if (e.key === 'Escape') modal.classList.remove('active'); });

    const chk = document.getElementById('encaisser');
    if (chk) {
        chk.addEventListener('change', () => {
            document.getElementById('paiementSection').classList.toggle('active', chk.checked);
        });
    }

    calculNet();
    updateClasseInfo();
});

// Pré-remplit le montant avec les frais scolaires de la classe
function onClasseChange() {
    const classeId = document.getElementById('classeSelect').value;
    if (classeId && CLASSES[classeId] && CLASSES[classeId].frais > 0) {
        document.getElementById('montant_inscription').value = CLASSES[classeId].frais;
        calculNet();
    }
    updateClasseInfo();
}

// Affiche l'effectif actuel / capacité de la classe pour l'année choisie
function updateClasseInfo() {
    const classeId = document.getElementById('classeSelect').value;
    const anneeId  = document.getElementById('anneeSelect').value;
    const box = document.getElementById('classeInfo');
    if (!classeId || !CLASSES[classeId]) { box.style.display = 'none'; return; }

    const cap = CLASSES[classeId].capacite;
    const nb  = (COUNTS[anneeId] && COUNTS[anneeId][classeId]) ? COUNTS[anneeId][classeId] : 0;
    box.style.display = 'block';

    if (cap > 0) {
        const reste = cap - nb;
        if (reste <= 0) {
            box.innerHTML = '⚠️ Classe <strong>' + CLASSES[classeId].nom + '</strong> complète : ' + nb + '/' + cap + ' élèves. Aucune place disponible.';
            box.style.background = '#fef2f2'; box.style.borderColor = '#fecaca'; box.style.color = '#991b1b';
        } else {
            box.innerHTML = '👥 <strong>' + CLASSES[classeId].nom + '</strong> — Effectif : ' + nb + '/' + cap + ' | Places restantes : ' + reste;
            box.style.background = '#dbeafe'; box.style.borderColor = '#93c5fd'; box.style.color = '#1a365d';
        }
    } else {
        box.innerHTML = '👥 Effectif actuel : <strong>' + nb + '</strong> élève(s)';
        box.style.background = '#dbeafe'; box.style.borderColor = '#93c5fd'; box.style.color = '#1a365d';
    }
}

function calculNet() {
    const m = parseFloat(document.getElementById('montant_inscription').value) || 0;
    const r = parseFloat(document.getElementById('remise').value) || 0;
    const net = Math.max(0, m - r);
    document.getElementById('netDisplay').textContent = net.toLocaleString('fr-FR');
}
</script>

</body>
</html>