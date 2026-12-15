<?php
// historiques.php - Journal + Tableau de bord financier (DAF / Gestionnaire)
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// ✅ get_dashboard_url.php est optionnel — on l'inclut s'il existe
$has_helper = file_exists(__DIR__ . '/get_dashboard_url.php');
if ($has_helper) {
    require_once 'get_dashboard_url.php';
}

$user_id   = (int)$_SESSION['user_id'];
$user_name = ($_SESSION['prenom'] ?? '') . ' ' . ($_SESSION['nom'] ?? 'Utilisateur');
$user_role = $_SESSION['role_nom'] ?? 'GESTIONNAIRE';
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';

$roles_autorises = ['GESTIONNAIRE','DG', 'COMPTABLE', 'DAF', 'DGA', 'PROMOTEUR'];
if (!in_array($user_role, $roles_autorises)) {
    header('Location: acces_refuse.php');
    exit;
}

// =====================================================
// ✅ DÉTECTION DYNAMIQUE DU TABLEAU DE BORD SELON LE RÔLE
// =====================================================
$dashboard_url = '';

if ($has_helper && function_exists('getDashboardUrl')) {
    $dashboard_url = getDashboardUrl($user_role, $type_utilisateur);
}

if (empty($dashboard_url)) {
    $role_upper = strtoupper(trim($user_role));

    $map_dashboards = [
        'SUPERVISEUR'             => 'admin_superviseur.php',
        'DAF'                     => 'admin_daf.php',
        'DG'                      => 'admin_dg.php',
        'DGA'                     => 'admin_dga.php',
        'PROMOTEUR'               => 'admin.php',
        'GESTIONNAIRE'            => 'gestionnaire_dashboard.php',
        'COMPTABLE'               => 'admin_comptable.php',
    ];

    if (isset($map_dashboards[$role_upper])) {
        $dashboard_url = $map_dashboards[$role_upper];
    } else {
        $dashboard_url = 'index.php';
    }

    if (!file_exists(__DIR__ . '/' . $dashboard_url)) {
        if ($role_upper === 'RESPONSABLE_PEDAGOGIQUE' && file_exists(__DIR__ . '/admin_responsable_dashboard.php')) {
            $dashboard_url = 'admin_responsable_dashboard.php';
        } else {
            $dashboard_url = 'index.php';
        }
    }
}

// ===== HELPERS =====
function colonne_existe(PDO $pdo, string $table, string $colonne): bool {
    static $cache = [];
    $k = $table . '.' . $colonne;
    if (isset($cache[$k])) return $cache[$k];
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
        $stmt->execute([$table, $colonne]);
        $cache[$k] = ((int)$stmt->fetchColumn() > 0);
    } catch (PDOException $e) { $cache[$k] = false; }
    return $cache[$k];
}
function premiere_colonne(PDO $pdo, string $table, array $candidats): ?string {
    foreach ($candidats as $c) if (colonne_existe($pdo, $table, $c)) return $c;
    return null;
}
function table_existe(PDO $pdo, string $table): bool {
    static $cache = [];
    if (isset($cache[$table])) return $cache[$table];
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
        $stmt->execute([$table]);
        $cache[$table] = ((int)$stmt->fetchColumn() > 0);
    } catch (PDOException $e) { $cache[$table] = false; }
    return $cache[$table];
}

function fmt($m): string {
    return number_format((float)$m, 0, ',', ' ') . ' FCFA';
}
function fmt_court($m): string {
    $m = (float)$m;
    if ($m >= 1000000) return number_format($m / 1000000, 1, ',', ' ') . ' M';
    if ($m >= 1000)    return number_format($m / 1000, 0, ',', ' ') . ' K';
    return number_format($m, 0, ',', ' ');
}

// ===== VÉRIFICATION DE L'EXISTENCE DE LA TABLE JOURNAUX =====
$table_journal_existe = table_existe($pdo, 'journaux_activites');

// ===== DÉTECTION COLONNES =====
$log_action   = $table_journal_existe ? premiere_colonne($pdo, 'journaux_activites', ['action', 'type_action', 'nom_action']) : null;
$log_details  = $table_journal_existe ? premiere_colonne($pdo, 'journaux_activites', ['details', 'description', 'message', 'detail']) : null;
$log_ip       = $table_journal_existe ? premiere_colonne($pdo, 'journaux_activites', ['adresse_ip', 'ip', 'ip_address', 'adresse']) : null;
$log_date     = $table_journal_existe ? premiere_colonne($pdo, 'journaux_activites', ['date_action', 'created_at', 'date_log', 'date_creation', 'date']) : null;
$log_user_fk  = $table_journal_existe ? premiere_colonne($pdo, 'journaux_activites', ['id_utilisateur', 'user_id', 'id_user', 'utilisateur_id']) : null;

$pai_montant = premiere_colonne($pdo, 'paiements', ['montant_paye', 'montant', 'montant_paie']);
$pai_statut  = premiere_colonne($pdo, 'paiements', ['statut', 'etat']);
$pai_date    = premiere_colonne($pdo, 'paiements', ['date_paiement', 'date_paie', 'created_at', 'date']);
$pai_mode    = premiere_colonne($pdo, 'paiements', ['mode_paiement', 'mode', 'moyen_paiement']);
$pai_caisse  = premiere_colonne($pdo, 'paiements', ['id_caisse', 'caisse_id']);
$pai_type    = premiere_colonne($pdo, 'paiements', ['id_type_frais', 'type_frais_id', 'id_frais']);
$pai_eleve   = premiere_colonne($pdo, 'paiements', ['id_eleve', 'eleve_id']);
$pai_recu    = premiere_colonne($pdo, 'paiements', ['numero_recu', 'num_recu', 'reference']);

$caisses_nom = premiere_colonne($pdo, 'caisses', ['nom', 'libelle', 'designation']);
$tf_libelle  = premiere_colonne($pdo, 'types_frais', ['libelle', 'nom', 'designation']);
$insc_montant = premiere_colonne($pdo, 'inscriptions', ['montant_net', 'montant_total', 'montant']);
$insc_statut  = premiere_colonne($pdo, 'inscriptions', ['statut', 'etat']);

$pai_valide_sql = $pai_statut ? "`$pai_statut` = 'valide'" : "1=1";
$insc_actif_sql = $insc_statut ? "`$insc_statut` != 'annule'" : "1=1";

// ===== FILTRES =====
$search        = trim($_GET['search'] ?? '');
$date_debut    = $_GET['date_debut'] ?? date('Y-m-01');
$date_fin      = $_GET['date_fin']   ?? date('Y-m-d');
$action_filter = $_GET['action'] ?? '';
$role_filter   = $_GET['role'] ?? '';
$user_filter   = (int)($_GET['user'] ?? 0);
$periode       = $_GET['periode'] ?? 'mois';

if ($periode === 'jour')        { $date_debut = $date_fin = date('Y-m-d'); }
elseif ($periode === 'semaine') { $date_debut = date('Y-m-d', strtotime('monday this week')); $date_fin = date('Y-m-d'); }
elseif ($periode === 'mois')    { $date_debut = date('Y-m-01'); $date_fin = date('Y-m-d'); }
elseif ($periode === 'annee')   { $date_debut = date('Y-01-01'); $date_fin = date('Y-m-d'); }
elseif ($periode === 'tout')    { $date_debut = ''; $date_fin = ''; }

// ===== REQUÊTE JOURNAL (uniquement si la table existe) =====
$logs = [];
$flash_error = null;

if ($table_journal_existe) {
    $sql_action  = $log_action ? "j.`$log_action`  AS action"     : "NULL AS action";
    $sql_details = $log_details ? "j.`$log_details` AS details"   : "NULL AS details";
    $sql_ip      = $log_ip     ? "j.`$log_ip`      AS adresse_ip" : "NULL AS adresse_ip";
    $sql_date    = $log_date   ? "j.`$log_date`    AS date_creation" : "NULL AS date_creation";
    $join_user   = $log_user_fk ? "LEFT JOIN utilisateurs u ON j.`$log_user_fk` = u.id_utilisateur" : "LEFT JOIN utilisateurs u ON 1=0";
    $join_role   = $log_user_fk ? "LEFT JOIN roles r ON u.id_role = r.id_role" : "LEFT JOIN roles r ON 1=0";

    $query = "
        SELECT $sql_action, $sql_details, $sql_ip, $sql_date,
               u.id_utilisateur, u.nom AS nom_utilisateur, u.prenom AS prenom_utilisateur, u.email,
               r.nom_role
        FROM journaux_activites j
        $join_user
        $join_role
        WHERE 1=1
    ";
    $params = [];

    if (!empty($search)) {
        $parts = ["u.nom LIKE ?", "u.prenom LIKE ?"];
        if ($log_action)  $parts[] = "j.`$log_action` LIKE ?";
        if ($log_details) $parts[] = "j.`$log_details` LIKE ?";
        $query .= " AND (" . implode(' OR ', $parts) . ")";
        foreach ($parts as $_) $params[] = '%' . $search . '%';
    }
    if (!empty($date_debut) && $log_date) { $query .= " AND DATE(j.`$log_date`) >= ?"; $params[] = $date_debut; }
    if (!empty($date_fin) && $log_date)   { $query .= " AND DATE(j.`$log_date`) <= ?"; $params[] = $date_fin; }
    if (!empty($action_filter) && $log_action) { $query .= " AND j.`$log_action` = ?"; $params[] = $action_filter; }
    if (!empty($role_filter)) { $query .= " AND r.nom_role = ?"; $params[] = $role_filter; }
    if ($user_filter > 0 && $log_user_fk) { $query .= " AND j.`$log_user_fk` = ?"; $params[] = $user_filter; }
    if ($log_date) $query .= " ORDER BY j.`$log_date` DESC LIMIT 200";

    try {
        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        $logs = $stmt->fetchAll();
    } catch (PDOException $e) {
        error_log("historiques.php SQL journal : " . $e->getMessage());
        $flash_error = "Erreur lors de la lecture du journal : " . $e->getMessage();
    }
} else {
    // Message informatif : la table n'existe pas encore, on ne bloque pas la page
    $flash_error = "ℹ️ La table <code>journaux_activites</code> n'existe pas encore dans la base de données. "
                 . "Les statistiques financières restent disponibles, mais le journal des activités est vide. "
                 . "Créez la table pour activer le suivi.";
}

// ===== STATS JOURNAL =====
$total_actions = count($logs);
$actions_par_type = [];
$actions_par_utilisateur = [];
$actions_par_role = [];
foreach ($logs as $log) {
    $a = $log['action'] ?? 'inconnu';
    $actions_par_type[$a] = ($actions_par_type[$a] ?? 0) + 1;
    $n = trim(($log['prenom_utilisateur'] ?? '') . ' ' . ($log['nom_utilisateur'] ?? 'Inconnu'));
    if ($n === '') $n = 'Inconnu';
    $actions_par_utilisateur[$n] = ($actions_par_utilisateur[$n] ?? 0) + 1;
    $ro = $log['nom_role'] ?? 'N/A';
    $actions_par_role[$ro] = ($actions_par_role[$ro] ?? 0) + 1;
}
$derniere_activite = (!empty($logs) && !empty($logs[0]['date_creation']))
    ? date('d/m/Y H:i', strtotime($logs[0]['date_creation'])) : '-';

// ===== KPI FINANCIERS =====
$kpi = [
    'total' => 0, 'jour' => 0, 'mois' => 0, 'annee' => 0,
    'nb_total' => 0, 'nb_jour' => 0, 'nb_mois' => 0,
    'impayes' => 0, 'total_du' => 0,
];

if ($pai_montant) {
    try {
        $m = "`$pai_montant`";
        $s = $pai_statut ? "WHERE `$pai_statut` = 'valide'" : "";
        $kpi['total']    = (float)$pdo->query("SELECT COALESCE(SUM($m),0) FROM paiements $s")->fetchColumn();
        $kpi['nb_total'] = (int)$pdo->query("SELECT COUNT(*) FROM paiements $s")->fetchColumn();
        if ($pai_date) {
            $d = "`$pai_date`";
            $kpi['jour']    = (float)$pdo->query("SELECT COALESCE(SUM($m),0) FROM paiements $s " . ($s ? "AND" : "WHERE") . " DATE($d) = CURDATE()")->fetchColumn();
            $kpi['nb_jour'] = (int)$pdo->query("SELECT COUNT(*) FROM paiements $s " . ($s ? "AND" : "WHERE") . " DATE($d) = CURDATE()")->fetchColumn();
            $kpi['mois']    = (float)$pdo->query("SELECT COALESCE(SUM($m),0) FROM paiements $s " . ($s ? "AND" : "WHERE") . " MONTH($d)=MONTH(CURDATE()) AND YEAR($d)=YEAR(CURDATE())")->fetchColumn();
            $kpi['nb_mois'] = (int)$pdo->query("SELECT COUNT(*) FROM paiements $s " . ($s ? "AND" : "WHERE") . " MONTH($d)=MONTH(CURDATE()) AND YEAR($d)=YEAR(CURDATE())")->fetchColumn();
            $kpi['annee']   = (float)$pdo->query("SELECT COALESCE(SUM($m),0) FROM paiements $s " . ($s ? "AND" : "WHERE") . " YEAR($d)=YEAR(CURDATE())")->fetchColumn();
        }
    } catch (PDOException $e) {}
}
if ($insc_montant && table_existe($pdo, 'inscriptions')) {
    try {
        $kpi['total_du'] = (float)$pdo->query("SELECT COALESCE(SUM(`$insc_montant`),0) FROM inscriptions WHERE $insc_actif_sql")->fetchColumn();
        $kpi['impayes']  = max(0, $kpi['total_du'] - $kpi['total']);
    } catch (PDOException $e) {}
}

// ===== RÉPARTITIONS =====
$repartition_mode = [];
if ($pai_montant && $pai_mode) {
    try {
        $stmt = $pdo->query("SELECT `$pai_mode` AS mode, COUNT(*) AS nb, COALESCE(SUM(`$pai_montant`),0) AS total FROM paiements WHERE $pai_valide_sql AND `$pai_mode` IS NOT NULL AND `$pai_mode` != '' GROUP BY `$pai_mode` ORDER BY total DESC");
        $repartition_mode = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {}
}

$repartition_caisse = [];
if ($pai_montant && $pai_caisse && table_existe($pdo, 'caisses') && $caisses_nom) {
    try {
        $stmt = $pdo->query("SELECT c.`$caisses_nom` AS caisse, COUNT(*) AS nb, COALESCE(SUM(p.`$pai_montant`),0) AS total FROM paiements p LEFT JOIN caisses c ON c.id_caisse = p.`$pai_caisse` WHERE $pai_valide_sql GROUP BY c.`$caisses_nom` ORDER BY total DESC");
        $repartition_caisse = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {}
}

$repartition_type = [];
if ($pai_montant && $pai_type && table_existe($pdo, 'types_frais') && $tf_libelle) {
    try {
        $stmt = $pdo->query("SELECT tf.`$tf_libelle` AS type_frais, COUNT(*) AS nb, COALESCE(SUM(p.`$pai_montant`),0) AS total FROM paiements p LEFT JOIN types_frais tf ON tf.id_type_frais = p.`$pai_type` WHERE $pai_valide_sql GROUP BY tf.`$tf_libelle` ORDER BY total DESC LIMIT 10");
        $repartition_type = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {}
}

$top_utilisateurs = [];
if ($table_journal_existe && $pai_montant && $log_user_fk && $pai_date && $log_action) {
    try {
        $stmt = $pdo->prepare("SELECT u.id_utilisateur, u.nom, u.prenom, r.nom_role, COUNT(j.`$log_action`) AS nb_actions FROM journaux_activites j LEFT JOIN utilisateurs u ON j.`$log_user_fk` = u.id_utilisateur LEFT JOIN roles r ON u.id_role = r.id_role WHERE j.`$log_action` LIKE '%paiement%' GROUP BY u.id_utilisateur, u.nom, u.prenom, r.nom_role ORDER BY nb_actions DESC LIMIT 5");
        $stmt->execute();
        $top_utilisateurs = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {}
}

$evolution_7j = [];
if ($pai_montant && $pai_date) {
    try {
        $stmt = $pdo->prepare("SELECT DATE(`$pai_date`) AS jour, COUNT(*) AS nb, COALESCE(SUM(`$pai_montant`),0) AS total FROM paiements WHERE $pai_valide_sql AND DATE(`$pai_date`) >= DATE_SUB(CURDATE(), INTERVAL 6 DAY) GROUP BY DATE(`$pai_date`) ORDER BY jour ASC");
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $map = [];
        foreach ($rows as $r) $map[$r['jour']] = $r;
        for ($i = 6; $i >= 0; $i--) {
            $d = date('Y-m-d', strtotime("-$i days"));
            $evolution_7j[] = [
                'jour'  => $d,
                'label' => date('d/m', strtotime($d)),
                'nb'    => $map[$d]['nb'] ?? 0,
                'total' => $map[$d]['total'] ?? 0,
            ];
        }
    } catch (PDOException $e) {}
}
$max_evolution = 0;
foreach ($evolution_7j as $e) if ($e['total'] > $max_evolution) $max_evolution = $e['total'];

// ===== ALERTES =====
$alertes = [];
if ($pai_statut && $pai_montant && $pai_date) {
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) AS nb, COALESCE(SUM(`$pai_montant`),0) AS total FROM paiements WHERE `$pai_statut` = 'annule' AND DATE(`$pai_date`) >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)");
        $stmt->execute();
        $ann = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($ann && $ann['nb'] > 0) {
            $alertes[] = ['type' => 'warning', 'icon' => 'fa-ban', 'titre' => 'Paiements annulés (30 j)', 'valeur' => $ann['nb'] . ' annulation(s) — ' . fmt($ann['total'])];
        }
    } catch (PDOException $e) {}
}
if ($pai_montant && $pai_date) {
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) AS nb FROM paiements WHERE $pai_valide_sql AND DATE(`$pai_date`) = CURDATE() AND `$pai_montant` >= 100000");
        $stmt->execute();
        $gros = (int)$stmt->fetchColumn();
        if ($gros > 0) {
            $alertes[] = ['type' => 'info', 'icon' => 'fa-exclamation-circle', 'titre' => 'Gros paiements aujourd\'hui', 'valeur' => $gros . ' paiement(s) ≥ 100 000 FCFA'];
        }
    } catch (PDOException $e) {}
}
if ($kpi['impayes'] > 0) {
    $alertes[] = ['type' => 'danger', 'icon' => 'fa-hand-holding-usd', 'titre' => 'Impayés cumulés', 'valeur' => fmt($kpi['impayes'])];
}

$actions_list = $roles_list = $users_list = [];
try {
    if ($table_journal_existe && $log_action) {
        $actions_list = $pdo->query("SELECT DISTINCT `$log_action` FROM journaux_activites WHERE `$log_action` IS NOT NULL AND `$log_action` != '' ORDER BY `$log_action`")->fetchAll(PDO::FETCH_COLUMN);
    }
    $roles_list = $pdo->query("SELECT DISTINCT nom_role FROM roles ORDER BY nom_role")->fetchAll(PDO::FETCH_COLUMN);
    $users_list = $pdo->query("SELECT id_utilisateur, nom, prenom FROM utilisateurs WHERE actif = 1 ORDER BY nom")->fetchAll();
} catch (PDOException $e) {}

// ===== EXPORT CSV =====
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=journal_activites_' . date('Y-m-d') . '.csv');
    $output = fopen('php://output', 'w');
    fwrite($output, "\xEF\xBB\xBF");
    fputcsv($output, ['Date', 'Utilisateur', 'Rôle', 'Action', 'Détails', 'IP']);
    foreach ($logs as $log) {
        fputcsv($output, [
            !empty($log['date_creation']) ? date('d/m/Y H:i', strtotime($log['date_creation'])) : '-',
            trim(($log['prenom_utilisateur'] ?? '') . ' ' . ($log['nom_utilisateur'] ?? '')),
            $log['nom_role'] ?? 'N/A',
            $log['action'] ?? '', $log['details'] ?? '', $log['adresse_ip'] ?? ''
        ]);
    }
    fclose($output);
    exit;
}

// ===== ENVOI RAPPORT DAF =====
if (isset($_GET['send_report']) && $_GET['send_report'] == 1) {
    $stmt = $pdo->prepare("SELECT u.email FROM utilisateurs u JOIN roles r ON u.id_role = r.id_role WHERE r.nom_role = 'DAF' AND u.actif = 1 LIMIT 1");
    $stmt->execute();
    $daf_email = $stmt->fetchColumn() ?: 'daf@ecole-henri-asnath.com';

    $sujet = "Rapport financier - " . date('d/m/Y');
    $contenu = "<h2>Rapport financier & Journal d'activités</h2>";
    $contenu .= "<p><strong>Période :</strong> " . ($date_debut ?: 'début') . " au " . ($date_fin ?: "aujourd'hui") . "</p>";
    $contenu .= "<h3>KPI Financiers</h3><ul>";
    $contenu .= "<li>Total encaissé (global) : <strong>" . fmt($kpi['total']) . "</strong></li>";
    $contenu .= "<li>Encaissé aujourd'hui : <strong>" . fmt($kpi['jour']) . "</strong></li>";
    $contenu .= "<li>Encaissé ce mois : <strong>" . fmt($kpi['mois']) . "</strong></li>";
    $contenu .= "<li>Impayés cumulés : <strong>" . fmt($kpi['impayes']) . "</strong></li></ul>";
    $contenu .= "<h3>Journal des activités</h3><table border='1' cellpadding='5'><tr><th>Date</th><th>Utilisateur</th><th>Rôle</th><th>Action</th><th>Détails</th></tr>";
    foreach ($logs as $log) {
        $contenu .= "<tr><td>" . (!empty($log['date_creation']) ? date('d/m/Y H:i', strtotime($log['date_creation'])) : '-') . "</td><td>" . htmlspecialchars(trim(($log['prenom_utilisateur'] ?? '') . ' ' . ($log['nom_utilisateur'] ?? ''))) . "</td><td>" . htmlspecialchars($log['nom_role'] ?? 'N/A') . "</td><td>" . htmlspecialchars((string)($log['action'] ?? '')) . "</td><td>" . htmlspecialchars((string)($log['details'] ?? '')) . "</td></tr>";
    }
    $contenu .= "</table><p>Total : " . count($logs) . " action(s).</p>";

    $headers  = "MIME-Version: 1.0\r\n";
    $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
    $headers .= "From: " . ($_SESSION['email'] ?? 'comptable@ecole-henri-asnath.com') . "\r\n";
    $mail_sent = mail($daf_email, $sujet, $contenu, $headers);

    $_SESSION['flash_success'] = $mail_sent ? "✅ Rapport envoyé au DAF avec succès !" : "❌ Erreur lors de l'envoi du rapport.";
    header('Location: historiques.php');
    exit;
}

$flash_success = null;
if (isset($_SESSION['flash_success'])) { $flash_success = $_SESSION['flash_success']; unset($_SESSION['flash_success']); }
if (isset($_SESSION['flash_error']))   { $flash_error   = $_SESSION['flash_error'];   unset($_SESSION['flash_error']); }

function getActionIcon(string $action): string {
    $icons = [
        'connexion' => 'fa-sign-in-alt', 'deconnexion' => 'fa-sign-out-alt', 'paiement' => 'fa-money-bill-wave',
        'inscription' => 'fa-user-plus', 'modification' => 'fa-edit', 'suppression' => 'fa-trash',
        'ajout' => 'fa-plus-circle', 'export' => 'fa-file-export', 'import' => 'fa-file-import',
        'rapport' => 'fa-file-alt', 'validation' => 'fa-check-circle', 'annulation' => 'fa-times-circle'
    ];
    $k = strtolower($action);
    foreach ($icons as $needle => $ico) {
        if (strpos($k, $needle) !== false) return $ico;
    }
    return 'fa-circle';
}
function modeLabel(string $mode): string {
    $m = strtoupper($mode);
    $labels = ['ESPECES' => 'Espèces', 'MOBILE_MONEY' => 'Mobile Money', 'VIREMENT' => 'Virement', 'CHEQUE' => 'Chèque', 'CARTE' => 'Carte bancaire'];
    return $labels[$m] ?? $mode;
}
function modeIcon(string $mode): string {
    $m = strtoupper($mode);
    $icons = ['ESPECES' => 'fa-money-bill-wave', 'MOBILE_MONEY' => 'fa-mobile-alt', 'VIREMENT' => 'fa-university', 'CHEQUE' => 'fa-money-check', 'CARTE' => 'fa-credit-card'];
    return $icons[$m] ?? 'fa-credit-card';
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Journal & Finances - CSHA</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        .fw-black { font-weight: 900 !important; }
        .min-w-0  { min-width: 0 !important; }
        @media (min-width: 992px) { main { margin-left: 260px !important; } }
        body { font-family: 'Inter', sans-serif; background: #F1F5F9; color: #1e293b; }

        .kpi-card-bs { background: #FFF; border-radius: 16px; padding: 20px 22px; box-shadow: 0 4px 16px rgba(10,26,47,.08); border: 1px solid rgba(0,0,0,.02); position: relative; overflow: hidden; transition: all .3s; }
        .kpi-card-bs::before { content: ''; position: absolute; top:0; left:0; right:0; height: 4px; background: #60A5FA; }
        .kpi-card-bs.success::before { background: #22C55E; }
        .kpi-card-bs.danger::before  { background: #EF4444; }
        .kpi-card-bs.warning::before { background: #F59E0B; }
        .kpi-card-bs.purple::before  { background: #8B5CF6; }
        .kpi-card-bs.gold::before    { background: linear-gradient(90deg, #FACC15, #FBBF24); }
        .kpi-card-bs:hover { transform: translateY(-4px); box-shadow: 0 12px 32px rgba(10,26,47,.14); }

        .kpi-icon-bs { width: 46px; height: 46px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 18px; background: rgba(96,165,250,.12); color: #60A5FA; }
        .kpi-card-bs.success .kpi-icon-bs { background: rgba(34,197,94,.12); color: #15803D; }
        .kpi-card-bs.danger  .kpi-icon-bs { background: rgba(239,68,68,.12); color: #B91C1C; }
        .kpi-card-bs.warning .kpi-icon-bs { background: rgba(245,158,11,.12); color: #B45309; }
        .kpi-card-bs.purple  .kpi-icon-bs { background: rgba(139,92,246,.12); color: #6D28D9; }
        .kpi-card-bs.gold    .kpi-icon-bs { background: rgba(250,204,21,.15); color: #A16207; }

        .kpi-value-bs { font-size: 1.5rem; font-weight: 800; color: #0A2540; line-height: 1.15; letter-spacing: -0.5px; }
        .kpi-card-bs.success .kpi-value-bs { color: #166534; }
        .kpi-card-bs.danger  .kpi-value-bs { color: #991B1B; }
        .kpi-card-bs.warning .kpi-value-bs { color: #B45309; }
        .kpi-label-bs { font-size: 0.68rem; color: #94A3B8; font-weight: 700; margin-top: 4px; text-transform: uppercase; letter-spacing: 0.5px; }
        .kpi-sub-bs { font-size: 0.7rem; color: #94A3B8; margin-top: 2px; }

        .rep-row-bs { display: flex; align-items: center; gap: 12px; padding: 10px 0; border-bottom: 1px solid #E2E8F0; }
        .rep-row-bs:last-child { border-bottom: none; }
        .rep-icon-bs { width: 38px; height: 38px; border-radius: 10px; background: #F1F5F9; display: flex; align-items: center; justify-content: center; color: #1E3A8A; font-size: 15px; flex-shrink: 0; }
        .rep-name-bs { font-size: 0.82rem; font-weight: 700; color: #1e293b; }
        .rep-total-bs { font-size: 0.85rem; font-weight: 800; color: #0A2540; }
        .rep-count-bs { font-size: 0.68rem; color: #94A3B8; font-weight: 600; }
        .rep-bar-bs { height: 6px; background: #F1F5F9; border-radius: 20px; overflow: hidden; }
        .rep-fill-bs { height: 100%; background: linear-gradient(90deg, #60A5FA, #1E3A8A); border-radius: 20px; transition: width .5s; }

        .evo-chart-bs { display: flex; align-items: flex-end; justify-content: space-between; gap: 8px; height: 180px; padding: 10px 0; }
        .evo-col-bs { flex: 1; display: flex; flex-direction: column; align-items: center; gap: 6px; height: 100%; justify-content: flex-end; }
        .evo-bar-bs { width: 100%; max-width: 48px; background: linear-gradient(180deg, #60A5FA, #1E3A8A); border-radius: 8px 8px 0 0; min-height: 4px; position: relative; transition: all .4s; }
        .evo-bar-bs:hover { background: linear-gradient(180deg, #FACC15, #FBBF24); }
        .evo-total-bs { position: absolute; top: -20px; left: 50%; transform: translateX(-50%); font-size: 0.62rem; font-weight: 800; color: #0A2540; white-space: nowrap; }
        .evo-label-bs { font-size: 0.7rem; color: #64748B; font-weight: 700; }
        .evo-day-bs { font-size: 0.6rem; color: #94A3B8; font-weight: 600; }

        .badge-role-bs { padding: 5px 14px; border-radius: 50rem; font-size: 0.68rem; font-weight: 700; display: inline-flex; align-items: center; gap: 6px; background: linear-gradient(135deg, #FEF3C7, #FFFBEB); color: #92400E; border: 1px solid #FDE68A; }
        .badge-action-bs { padding: 5px 14px; border-radius: 50rem; font-size: 0.68rem; font-weight: 700; display: inline-flex; align-items: center; gap: 6px; background: linear-gradient(135deg, #DBEAFE, #EFF6FF); color: #1E3A8A; border: 1px solid #BFDBFE; }

        .mini-stats-bs { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 8px; }
        .mini-stats-bs span { background: #F1F5F9; padding: 4px 12px; border-radius: 20px; font-size: 0.68rem; font-weight: 600; color: #64748B; display: inline-flex; align-items: center; gap: 6px; }

        .alerte-card-bs { padding: 14px 18px; border-radius: 12px; display: flex; align-items: center; gap: 14px; box-shadow: 0 1px 3px rgba(10,26,47,.06); border-left: 4px solid; }
        .alerte-card-bs.warning { background: linear-gradient(90deg, #FFFBEB, #FFFAF0); border-color: #F59E0B; }
        .alerte-card-bs.info    { background: linear-gradient(90deg, #EFF6FF, #F0F9FF); border-color: #3B82F6; }
        .alerte-card-bs.danger  { background: linear-gradient(90deg, #FEF2F2, #FFF5F5); border-color: #EF4444; }
        .alerte-card-bs i { font-size: 22px; }
        .alerte-card-bs.warning i { color: #F59E0B; }
        .alerte-card-bs.info i { color: #3B82F6; }
        .alerte-card-bs.danger i { color: #EF4444; }
        .alerte-card-bs .titre { font-size: 0.68rem; font-weight: 700; color: #64748B; text-transform: uppercase; letter-spacing: .4px; }
        .alerte-card-bs .valeur { font-size: 0.85rem; font-weight: 700; color: #1e293b; }

        @media print {
            .sidebar, .topbar-actions, .filter-bar-bs, .no-print { display: none !important; }
            main { margin-left: 0 !important; }
            body { background: white !important; }
            .card, .kpi-card-bs { box-shadow: none !important; border: 1px solid #ddd !important; }
        }
    </style>
</head>
<body>

<div class="d-flex" style="min-height: 100vh;">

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
                <a href="<?= htmlspecialchars($dashboard_url) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
                <a href="admin_impayes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-hand-holding-usd" style="width: 20px; text-align: center;"></i> Impayés</a>
                <a href="historiques.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-chart-line" style="width: 20px; text-align: center;"></i> Journal & Finances</a>
                <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mt-4 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
            </div>
        </div>
    </div>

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
                    <?= strtoupper(substr($user_name, 0, 1)) ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;"><?= htmlspecialchars($user_name) ?></p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        <?= htmlspecialchars($user_role) ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <a href="<?= htmlspecialchars($dashboard_url) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
            <a href="admin_impayes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-hand-holding-usd" style="width: 20px; text-align: center;"></i> Impayés</a>
            <a href="historiques.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-chart-line" style="width: 20px; text-align: center;"></i> Journal & Finances</a>
        </nav>

        <div class="p-3 border-top border-white border-opacity-10">
            <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
        </div>
    </aside>

    <main class="flex-grow-1" style="min-width: 0;">
        <div class="p-3 p-lg-4">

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
                            Journal & Finances
                            <span class="badge rounded-pill ms-2" style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; font-size: 0.65rem; padding: 5px 12px;"><?= htmlspecialchars($user_role) ?></span>
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-clock me-1" style="color: #D4AF37;"></i>
                            <?= date('d/m/Y H:i') ?>
                        </p>
                    </div>
                </div>
                <div class="d-flex gap-2 topbar-actions">
                    <a href="<?= htmlspecialchars($dashboard_url) ?>" class="btn btn-sm rounded-pill fw-semibold no-print"
                       style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: 1px solid rgba(10, 37, 64, 0.15); padding: 8px 18px;">
                        <i class="fas fa-arrow-left me-1"></i> Tableau de bord
                    </a>
                    <a href="logout.php" class="btn btn-sm rounded-pill fw-semibold no-print"
                       style="background: rgba(220, 38, 38, 0.08); color: #DC2626; border: 1px solid rgba(220, 38, 38, 0.15); padding: 8px 18px;">
                        <i class="fas fa-sign-out-alt me-1"></i> Déconnexion
                    </a>
                </div>
            </div>

            <?php if (!empty($flash_success)): ?>
                <div class="alert alert-success alert-dismissible fade show rounded-4 border-0 shadow-sm" role="alert">
                    <i class="fas fa-check-circle me-1"></i> <?= htmlspecialchars($flash_success) ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>
            <?php if (!empty($flash_error)): ?>
                <div class="alert alert-warning alert-dismissible fade show rounded-4 border-0 shadow-sm" role="alert">
                    <i class="fas fa-info-circle me-1"></i> <?= $flash_error /* HTML autorisé pour <code> */ ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <h6 class="fw-bold mb-3 d-flex align-items-center gap-2" style="color: #0A2540;">
                <i class="fas fa-coins" style="color: #D4AF37;"></i> Indicateurs financiers
            </h6>
            <div class="row g-3 mb-4">
                <div class="col-6 col-lg-3">
                    <div class="kpi-card-bs success h-100">
                        <div class="d-flex justify-content-between align-items-start mb-3">
                            <div class="kpi-icon-bs"><i class="fas fa-sack-dollar"></i></div>
                        </div>
                        <div class="kpi-value-bs"><?= fmt($kpi['total']) ?></div>
                        <div class="kpi-label-bs">Total encaissé</div>
                        <div class="kpi-sub-bs"><?= number_format($kpi['nb_total'], 0, ',', ' ') ?> paiement(s) validés</div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="kpi-card-bs gold h-100">
                        <div class="d-flex justify-content-between align-items-start mb-3">
                            <div class="kpi-icon-bs"><i class="fas fa-calendar-day"></i></div>
                        </div>
                        <div class="kpi-value-bs"><?= fmt($kpi['jour']) ?></div>
                        <div class="kpi-label-bs">Aujourd'hui</div>
                        <div class="kpi-sub-bs"><?= $kpi['nb_jour'] ?> paiement(s)</div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="kpi-card-bs h-100">
                        <div class="d-flex justify-content-between align-items-start mb-3">
                            <div class="kpi-icon-bs"><i class="fas fa-calendar-alt"></i></div>
                        </div>
                        <div class="kpi-value-bs"><?= fmt($kpi['mois']) ?></div>
                        <div class="kpi-label-bs">Ce mois</div>
                        <div class="kpi-sub-bs"><?= $kpi['nb_mois'] ?> paiement(s)</div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="kpi-card-bs <?= $kpi['impayes'] > 0 ? 'danger' : 'success' ?> h-100">
                        <div class="d-flex justify-content-between align-items-start mb-3">
                            <div class="kpi-icon-bs"><i class="fas fa-hand-holding-usd"></i></div>
                        </div>
                        <div class="kpi-value-bs"><?= fmt($kpi['impayes']) ?></div>
                        <div class="kpi-label-bs">Impayés cumulés</div>
                        <div class="kpi-sub-bs">Sur <?= fmt($kpi['total_du']) ?> attendus</div>
                    </div>
                </div>
            </div>

            <?php if (!empty($alertes)): ?>
                <h6 class="fw-bold mb-3 d-flex align-items-center gap-2" style="color: #0A2540;">
                    <i class="fas fa-bell" style="color: #D4AF37;"></i> Alertes & points d'attention
                </h6>
                <div class="row g-3 mb-4">
                    <?php foreach ($alertes as $a): ?>
                        <div class="col-md-6 col-lg-4">
                            <div class="alerte-card-bs <?= htmlspecialchars($a['type']) ?> h-100">
                                <i class="fas <?= htmlspecialchars($a['icon']) ?>"></i>
                                <div>
                                    <div class="titre"><?= htmlspecialchars($a['titre']) ?></div>
                                    <div class="valeur"><?= htmlspecialchars($a['valeur']) ?></div>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if (!empty($evolution_7j)): ?>
                <div class="row g-3 mb-4">
                    <div class="col-lg-8">
                        <div class="card border-0 rounded-4 shadow-sm h-100">
                            <div class="card-body p-4">
                                <div class="d-flex justify-content-between align-items-center mb-3">
                                    <h6 class="fw-bold mb-0" style="color: #0A2540;">
                                        <i class="fas fa-chart-area me-2" style="color: #D4AF37;"></i>
                                        Évolution des encaissements (7 derniers jours)
                                    </h6>
                                    <span class="badge rounded-pill fw-semibold" style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.7rem; padding: 5px 12px;">Max : <?= fmt($max_evolution) ?></span>
                                </div>
                                <div class="evo-chart-bs">
                                    <?php foreach ($evolution_7j as $e):
                                        $h = $max_evolution > 0 ? max(4, ($e['total'] / $max_evolution) * 100) : 4;
                                    ?>
                                        <div class="evo-col-bs">
                                            <div class="evo-bar-bs" style="height:<?= $h ?>%;">
                                                <?php if ($e['total'] > 0): ?>
                                                    <span class="evo-total-bs"><?= fmt_court($e['total']) ?></span>
                                                <?php endif; ?>
                                            </div>
                                            <div class="evo-label-bs"><?= $e['label'] ?></div>
                                            <div class="evo-day-bs"><?= $e['nb'] ?> pay.</div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="col-lg-4">
                        <div class="card border-0 rounded-4 shadow-sm h-100">
                            <div class="card-body p-4">
                                <h6 class="fw-bold mb-3" style="color: #0A2540;">
                                    <i class="fas fa-users me-2" style="color: #D4AF37;"></i> Top encaisseurs
                                </h6>
                                <?php if (empty($top_utilisateurs)): ?>
                                    <p class="text-secondary small text-center py-4 mb-0">Aucune donnée disponible</p>
                                <?php else: ?>
                                    <?php foreach ($top_utilisateurs as $u): ?>
                                        <div class="rep-row-bs">
                                            <div class="rep-icon-bs"><i class="fas fa-user-tie"></i></div>
                                            <div class="flex-grow-1 min-w-0">
                                                <div class="d-flex justify-content-between align-items-baseline mb-1">
                                                    <span class="rep-name-bs text-truncate"><?= htmlspecialchars(trim(($u['prenom'] ?? '') . ' ' . ($u['nom'] ?? ''))) ?></span>
                                                    <span class="rep-total-bs ms-2"><?= (int)$u['nb_actions'] ?></span>
                                                </div>
                                                <div class="rep-count-bs"><?= htmlspecialchars($u['nom_role'] ?? 'N/A') ?></div>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <div class="row g-3 mb-4">
                <div class="col-md-6 col-lg-4">
                    <div class="card border-0 rounded-4 shadow-sm h-100">
                        <div class="card-body p-4">
                            <h6 class="fw-bold mb-3" style="color: #0A2540;">
                                <i class="fas fa-credit-card me-2" style="color: #D4AF37;"></i> Par mode de paiement
                            </h6>
                            <?php if (empty($repartition_mode)): ?>
                                <p class="text-secondary small text-center py-4 mb-0">Aucune donnée</p>
                            <?php else:
                                $max_mode = max(array_column($repartition_mode, 'total')) ?: 1;
                                foreach ($repartition_mode as $r):
                                    $pct = ($r['total'] / $max_mode) * 100;
                            ?>
                                <div class="rep-row-bs">
                                    <div class="rep-icon-bs"><i class="fas <?= modeIcon($r['mode'] ?? '') ?>"></i></div>
                                    <div class="flex-grow-1 min-w-0">
                                        <div class="d-flex justify-content-between align-items-baseline mb-1">
                                            <span class="rep-name-bs"><?= htmlspecialchars(modeLabel($r['mode'] ?? '')) ?></span>
                                            <span class="rep-total-bs ms-2"><?= fmt_court($r['total']) ?></span>
                                        </div>
                                        <div class="rep-bar-bs"><div class="rep-fill-bs" style="width:<?= $pct ?>%;"></div></div>
                                        <div class="rep-count-bs mt-1"><?= $r['nb'] ?> paiement(s)</div>
                                    </div>
                                </div>
                            <?php endforeach; endif; ?>
                        </div>
                    </div>
                </div>

                <div class="col-md-6 col-lg-4">
                    <div class="card border-0 rounded-4 shadow-sm h-100">
                        <div class="card-body p-4">
                            <h6 class="fw-bold mb-3" style="color: #0A2540;">
                                <i class="fas fa-cash-register me-2" style="color: #D4AF37;"></i> Par caisse
                            </h6>
                            <?php if (empty($repartition_caisse)): ?>
                                <p class="text-secondary small text-center py-4 mb-0">Aucune donnée</p>
                            <?php else:
                                $max_c = max(array_column($repartition_caisse, 'total')) ?: 1;
                                foreach ($repartition_caisse as $r):
                                    $pct = ($r['total'] / $max_c) * 100;
                            ?>
                                <div class="rep-row-bs">
                                    <div class="rep-icon-bs"><i class="fas fa-vault"></i></div>
                                    <div class="flex-grow-1 min-w-0">
                                        <div class="d-flex justify-content-between align-items-baseline mb-1">
                                            <span class="rep-name-bs text-truncate"><?= htmlspecialchars($r['caisse'] ?? 'Caisse non définie') ?></span>
                                            <span class="rep-total-bs ms-2"><?= fmt_court($r['total']) ?></span>
                                        </div>
                                        <div class="rep-bar-bs"><div class="rep-fill-bs" style="width:<?= $pct ?>%; background: linear-gradient(90deg, #FACC15, #FBBF24);"></div></div>
                                        <div class="rep-count-bs mt-1"><?= $r['nb'] ?> paiement(s)</div>
                                    </div>
                                </div>
                            <?php endforeach; endif; ?>
                        </div>
                    </div>
                </div>

                <div class="col-md-6 col-lg-4">
                    <div class="card border-0 rounded-4 shadow-sm h-100">
                        <div class="card-body p-4">
                            <h6 class="fw-bold mb-3" style="color: #0A2540;">
                                <i class="fas fa-tags me-2" style="color: #D4AF37;"></i> Par type de frais
                            </h6>
                            <?php if (empty($repartition_type)): ?>
                                <p class="text-secondary small text-center py-4 mb-0">Aucune donnée</p>
                            <?php else:
                                $max_t = max(array_column($repartition_type, 'total')) ?: 1;
                                foreach ($repartition_type as $r):
                                    $pct = ($r['total'] / $max_t) * 100;
                            ?>
                                <div class="rep-row-bs">
                                    <div class="rep-icon-bs"><i class="fas fa-file-invoice-dollar"></i></div>
                                    <div class="flex-grow-1 min-w-0">
                                        <div class="d-flex justify-content-between align-items-baseline mb-1">
                                            <span class="rep-name-bs text-truncate"><?= htmlspecialchars($r['type_frais'] ?? 'Non défini') ?></span>
                                            <span class="rep-total-bs ms-2"><?= fmt_court($r['total']) ?></span>
                                        </div>
                                        <div class="rep-bar-bs"><div class="rep-fill-bs" style="width:<?= $pct ?>%; background: linear-gradient(90deg, #8B5CF6, #A78BFA);"></div></div>
                                        <div class="rep-count-bs mt-1"><?= $r['nb'] ?> paiement(s)</div>
                                    </div>
                                </div>
                            <?php endforeach; endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <h6 class="fw-bold mb-3 d-flex align-items-center gap-2" style="color: #0A2540;">
                <i class="fas fa-history" style="color: #D4AF37;"></i> Journal des activités
            </h6>

            <div class="row g-3 mb-4">
                <div class="col-6 col-lg-3">
                    <div class="kpi-card-bs h-100">
                        <div class="mb-3"><div class="kpi-icon-bs"><i class="fas fa-list-check"></i></div></div>
                        <div class="kpi-value-bs"><?= $total_actions ?></div>
                        <div class="kpi-label-bs">Actions affichées</div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="kpi-card-bs h-100">
                        <div class="mb-3"><div class="kpi-icon-bs"><i class="fas fa-tags"></i></div></div>
                        <div class="kpi-value-bs"><?= count($actions_par_type) ?></div>
                        <div class="kpi-label-bs">Types d'actions</div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="kpi-card-bs h-100">
                        <div class="mb-3"><div class="kpi-icon-bs"><i class="fas fa-users"></i></div></div>
                        <div class="kpi-value-bs"><?= count($actions_par_utilisateur) ?></div>
                        <div class="kpi-label-bs">Utilisateurs actifs</div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="kpi-card-bs warning h-100">
                        <div class="mb-3"><div class="kpi-icon-bs"><i class="fas fa-clock"></i></div></div>
                        <div class="kpi-value-bs" style="font-size: 1rem;"><?= $derniere_activite ?></div>
                        <div class="kpi-label-bs">Dernière activité</div>
                    </div>
                </div>
            </div>

            <div class="card border-0 rounded-4 shadow-sm mb-4 filter-bar-bs">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                        <i class="fas fa-filter me-2" style="color: #D4AF37;"></i> Filtres
                    </h6>
                    <form method="GET" class="row g-2">
                        <div class="col-md-2">
                            <select name="periode" class="form-select rounded-3" onchange="this.form.submit()">
                                <option value="jour"    <?= $periode === 'jour' ? 'selected' : '' ?>>Aujourd'hui</option>
                                <option value="semaine" <?= $periode === 'semaine' ? 'selected' : '' ?>>Cette semaine</option>
                                <option value="mois"    <?= $periode === 'mois' ? 'selected' : '' ?>>Ce mois</option>
                                <option value="annee"   <?= $periode === 'annee' ? 'selected' : '' ?>>Cette année</option>
                                <option value="tout"    <?= $periode === 'tout' ? 'selected' : '' ?>>Tout</option>
                                <option value="perso"   <?= $periode === 'perso' ? 'selected' : '' ?>>Personnalisé</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <input type="text" name="search" class="form-control rounded-3" placeholder="Rechercher..." value="<?= htmlspecialchars($search) ?>">
                        </div>
                        <div class="col-md-2">
                            <input type="date" name="date_debut" class="form-control rounded-3" value="<?= htmlspecialchars($date_debut) ?>">
                        </div>
                        <div class="col-md-2">
                            <input type="date" name="date_fin" class="form-control rounded-3" value="<?= htmlspecialchars($date_fin) ?>">
                        </div>
                        <div class="col-md-1">
                            <select name="action" class="form-select rounded-3">
                                <option value="">Action</option>
                                <?php foreach ($actions_list as $act): ?>
                                    <option value="<?= htmlspecialchars($act) ?>" <?= ($action_filter == $act) ? 'selected' : '' ?>><?= htmlspecialchars($act) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-1">
                            <select name="role" class="form-select rounded-3">
                                <option value="">Rôle</option>
                                <?php foreach ($roles_list as $role): ?>
                                    <option value="<?= htmlspecialchars($role) ?>" <?= ($role_filter == $role) ? 'selected' : '' ?>><?= htmlspecialchars($role) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-1">
                            <select name="user" class="form-select rounded-3">
                                <option value="0">User</option>
                                <?php foreach ($users_list as $u): ?>
                                    <option value="<?= $u['id_utilisateur'] ?>" <?= ($user_filter == $u['id_utilisateur']) ? 'selected' : '' ?>><?= htmlspecialchars(($u['prenom'] ?? '') . ' ' . ($u['nom'] ?? '')) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-12 d-flex flex-wrap gap-2 mt-2">
                            <button type="submit" class="btn rounded-pill fw-semibold px-4" style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 9px 20px;">
                                <i class="fas fa-search me-1"></i> Filtrer
                            </button>
                            <a href="historiques.php" class="btn rounded-pill fw-semibold px-4" style="background: #94a3b8; color: white; border: none; padding: 9px 20px;">
                                <i class="fas fa-times me-1"></i> Réinitialiser
                            </a>
                            <a href="historiques.php?send_report=1" class="btn rounded-pill fw-semibold px-4" style="background: #8B5CF6; color: white; border: none; padding: 9px 20px;" onclick="return confirm('Envoyer ce rapport au DAF par email ?')">
                                <i class="fas fa-paper-plane me-1"></i> Envoyer au DAF
                            </a>
                            <a href="historiques.php?export=csv&<?= http_build_query($_GET) ?>" class="btn rounded-pill fw-semibold px-4" style="background: #10B981; color: white; border: none; padding: 9px 20px;">
                                <i class="fas fa-file-csv me-1"></i> CSV
                            </a>
                            <button type="button" onclick="window.print()" class="btn rounded-pill fw-semibold px-4" style="background: white; color: #0A2540; border: 1px solid #E2E8F0; padding: 9px 20px;">
                                <i class="fas fa-print me-1"></i> Imprimer
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            <div class="row g-3 mb-4">
                <div class="col-md-4">
                    <div class="card border-0 rounded-4 shadow-sm h-100">
                        <div class="card-body p-3">
                            <strong class="d-block mb-2" style="font-size: 0.72rem; color: #0A2540; text-transform: uppercase; letter-spacing: 0.4px;"><i class="fas fa-tag" style="color: #D4AF37;"></i> Par action</strong>
                            <div class="mini-stats-bs">
                                <?php foreach ($actions_par_type as $action => $count): ?>
                                    <span><i class="fas <?= getActionIcon((string)$action) ?>"></i> <?= htmlspecialchars((string)$action) ?> (<?= $count ?>)</span>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card border-0 rounded-4 shadow-sm h-100">
                        <div class="card-body p-3">
                            <strong class="d-block mb-2" style="font-size: 0.72rem; color: #0A2540; text-transform: uppercase; letter-spacing: 0.4px;"><i class="fas fa-users" style="color: #D4AF37;"></i> Par utilisateur</strong>
                            <div class="mini-stats-bs">
                                <?php foreach ($actions_par_utilisateur as $nom => $count): ?>
                                    <span><?= htmlspecialchars($nom) ?> (<?= $count ?>)</span>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card border-0 rounded-4 shadow-sm h-100">
                        <div class="card-body p-3">
                            <strong class="d-block mb-2" style="font-size: 0.72rem; color: #0A2540; text-transform: uppercase; letter-spacing: 0.4px;"><i class="fas fa-user-tag" style="color: #D4AF37;"></i> Par rôle</strong>
                            <div class="mini-stats-bs">
                                <?php foreach ($actions_par_role as $role => $count): ?>
                                    <span><?= htmlspecialchars($role) ?> (<?= $count ?>)</span>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="card border-0 rounded-4 shadow-sm">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-list me-2" style="color: #D4AF37;"></i>
                            Détail des mouvements
                            <span class="badge rounded-pill ms-2" style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.7rem; padding: 5px 12px;"><?= $total_actions ?></span>
                        </h6>
                        <span class="text-secondary small">Période : <?= $date_debut ?: 'début' ?> → <?= $date_fin ?: "aujourd'hui" ?></span>
                    </div>

                    <?php if (!$table_journal_existe): ?>
                        <div class="text-center py-5 text-secondary">
                            <i class="fas fa-database" style="font-size: 2.5rem; color: #CBD5E1;"></i>
                            <h6 class="mt-3 fw-bold" style="color: #0A2540;">Table du journal non créée</h6>
                            <p class="small mb-2">La table <code>journaux_activites</code> n'existe pas encore dans la base de données.</p>
                            <p class="small text-muted mb-0">Exécutez le script SQL de création fourni pour activer le suivi des activités.</p>
                        </div>
                    <?php elseif (empty($logs)): ?>
                        <div class="text-center py-5 text-secondary">
                            <i class="fas fa-inbox" style="font-size: 2.5rem; color: #CBD5E1;"></i>
                            <h6 class="mt-3 fw-bold" style="color: #0A2540;">Aucune activité sur cette période</h6>
                            <p class="small mb-0">Modifiez les filtres ou la période pour voir plus de résultats.</p>
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Date</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Utilisateur</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Rôle</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Action</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Détails</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">IP</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($logs as $log): ?>
                                    <tr>
                                        <td class="text-secondary small"><?= !empty($log['date_creation']) ? date('d/m/Y H:i', strtotime($log['date_creation'])) : '-' ?></td>
                                        <td><strong style="color: #0A2540;"><?= htmlspecialchars(trim(($log['prenom_utilisateur'] ?? '') . ' ' . ($log['nom_utilisateur'] ?? ''))) ?></strong></td>
                                        <td><span class="badge-role-bs"><?= htmlspecialchars($log['nom_role'] ?? 'N/A') ?></span></td>
                                        <td>
                                            <span class="badge-action-bs">
                                                <i class="fas <?= getActionIcon((string)($log['action'] ?? '')) ?>"></i>
                                                <?= htmlspecialchars((string)($log['action'] ?? '')) ?>
                                            </span>
                                        </td>
                                        <td class="text-secondary small"><?= htmlspecialchars((string)($log['details'] ?? '')) ?></td>
                                        <td><small class="text-muted"><?= htmlspecialchars($log['adresse_ip'] ?? '-') ?></small></td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="text-center text-secondary py-4 mt-4 border-top">
                <small>&copy; <?= date('Y') ?> Centre Scolaire Henri Asnath — Tous droits réservés</small>
            </div>
        </div>
    </main>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>