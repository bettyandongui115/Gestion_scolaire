<?php
// admin_impayes.php - Impayés scolarité + cantine (mensuel avec montants) + non-inscrits
// Détection cantine à 3 niveaux + montants Dû/Payé/Reste
session_start();

if (!isset($_SESSION['user_id'])) { header('Location: login.php'); exit; }
require_once 'database.php';

// ✅ get_dashboard_url.php est optionnel — on l'inclut s'il existe
$has_helper = file_exists(__DIR__ . '/get_dashboard_url.php');
if ($has_helper) {
    require_once 'get_dashboard_url.php';
}

// ============================================================
// CONFIGURATION CANTINE
// ============================================================
define('CANTINE_TARIF_MENSUEL_DEFAUT', 15000);

$roles_autorises = ['GESTIONNAIRE','DG', 'COMPTABLE', 'DAF', 'DGA', 'PROMOTEUR'];
if (!in_array($_SESSION['role_nom'] ?? '', $roles_autorises)) {
    header('Location: acces_refuse.php'); exit;
}

$user_id   = (int)$_SESSION['user_id'];
$user_name = ($_SESSION['prenom'] ?? '') . ' ' . ($_SESSION['nom'] ?? 'Utilisateur');
$user_role = $_SESSION['role_nom'] ?? 'GESTIONNAIRE';
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';

// =====================================================
// ✅ DÉTECTION DYNAMIQUE DU TABLEAU DE BORD SELON LE RÔLE
// =====================================================
$dashboard_url = '';

// 1) Essayer d'abord le helper s'il existe
if ($has_helper && function_exists('getDashboardUrl')) {
    $dashboard_url = getDashboardUrl($user_role, $type_utilisateur);
}

// 2) Fallback : mapping direct par rôle (garantit toujours une URL valide)
if (empty($dashboard_url)) {
    $role_upper = strtoupper(trim($user_role));

    $map_dashboards = [
        // Rôles autorisés sur cette page
        'SUPERVISEUR'             => 'admin_superviseur.php',
        'DAF'                     => 'admin_daf.php',
        'DG'                      => 'admin_dg.php',
        'DGA'                     => 'admin_dga.php',
        'PROMOTEUR'               => 'admin.php',
        

        // Autres rôles possibles
       
        'GESTIONNAIRE'            => 'gestionnaire_dashboard.php',
        'COMPTABLE'               => 'admin_comptable.php',
    ];

    if (isset($map_dashboards[$role_upper])) {
        $dashboard_url = $map_dashboards[$role_upper];
    } else {
        // Fallback générique
        $dashboard_url = 'index.php';
    }

    // Vérifier que le fichier existe vraiment, sinon remonter d'un cran
    if (!file_exists(__DIR__ . '/' . $dashboard_url)) {
        if ($role_upper === 'RESPONSABLE_PEDAGOGIQUE' && file_exists(__DIR__ . '/admin_responsable_dashboard.php')) {
            $dashboard_url = 'admin_responsable_dashboard.php';
        } else {
            $dashboard_url = 'index.php';
        }
    }
}

// Filtres
$search   = trim($_GET['search'] ?? '');
$f_classe = (int)($_GET['classe'] ?? 0);
$f_statut = $_GET['statut'] ?? 'tous';
$f_mois   = (int)($_GET['mois'] ?? 0);
$f_source = $_GET['source'] ?? 'tous';

// ============================================================
// DÉTECTION CLÉS
// ============================================================
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM eleves LIKE 'id_eleve'");
    $primary_key = $stmt->rowCount() > 0 ? 'id_eleve' : 'id';
} catch (PDOException $e) { $primary_key = 'id'; }

$fk_eleve = 'id_eleve';
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM inscriptions LIKE 'id_t_eleve'");
    if ($stmt->rowCount() > 0) $fk_eleve = 'id_t_eleve';
    else {
        $stmt = $pdo->query("SHOW COLUMNS FROM inscriptions LIKE 'id_eleve'");
        if ($stmt->rowCount() > 0) $fk_eleve = 'id_eleve';
    }
} catch (PDOException $e) {}

// ============================================================
// DÉTECTION COLONNES paiements
// ============================================================
$pay_cols = [];
try {
    foreach ($pdo->query("SHOW COLUMNS FROM paiements")->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $pay_cols[] = $c['Field'];
    }
} catch (PDOException $e) {}

$has_type_periode   = in_array('type_periode', $pay_cols, true);
$has_periode_numero = in_array('periode_numero', $pay_cols, true);
$has_mois_col       = in_array('mois', $pay_cols, true);
$has_trimestre      = in_array('trimestre', $pay_cols, true);
$has_semestre       = in_array('semestre', $pay_cols, true);

$mots_cantine = ['cantine','resto','restaurant','repas','menu','nutrition','aliment','abo','abonnement cantine'];

// DÉTECTION NIVEAU 1 : colonne discriminante par NOM
$col_type_paiement = null;
$candidats_col = [
    'type_paiement','categorie','service','nature','type_frais','type',
    'motif','libelle','designation','description','objet','element',
    'type_element','rubrique','prestation','categorie_paiement'
];
foreach ($candidats_col as $cand) {
    if (in_array($cand, $pay_cols, true)) { $col_type_paiement = $cand; break; }
}

// DÉTECTION NIVEAU 2 : scan des VALEURS des colonnes texte
if (!$col_type_paiement) {
    $cols_texte = [];
    try {
        foreach ($pdo->query("SHOW COLUMNS FROM paiements")->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $t = strtolower($c['Type']);
            if (strpos($t,'char')!==false || strpos($t,'text')!==false
                || strpos($t,'enum')!==false || strpos($t,'varchar')!==false) {
                $cols_texte[] = $c['Field'];
            }
        }
    } catch (PDOException $e) {}

    foreach ($cols_texte as $c) {
        try {
            $stmt = $pdo->query("SELECT DISTINCT `$c` FROM paiements WHERE `$c` IS NOT NULL AND `$c` != '' LIMIT 100");
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $val) {
                $v = strtolower((string)$val);
                foreach ($mots_cantine as $mot) {
                    if (strpos($v, $mot) !== false) { $col_type_paiement = $c; break 3; }
                }
            }
        } catch (PDOException $e) {}
    }
}

// DÉTECTION NIVEAU 3 : table externe cantine
$cantine_table = null;
$cantine_cols  = [];

if (!$col_type_paiement) {
    try {
        $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
        $exclure = ['paiements','eleves','inscriptions','classes','users','roles','logs','sessions','caisses','historiques','parametres'];

        foreach ($tables as $t) {
            $tl = strtolower($t);
            if (in_array($tl, $exclure, true)) continue;

            $match = false;
            foreach (['cantine','resto','repas','menu','nutrition'] as $kw) {
                if (strpos($tl, $kw) !== false) { $match = true; break; }
            }

            if (!$match && (strpos($tl,'paiement')!==false || strpos($tl,'abonnement')!==false)) {
                try {
                    $cols_all = $pdo->query("SHOW COLUMNS FROM `$t`")->fetchAll(PDO::FETCH_ASSOC);
                    foreach ($cols_all as $cc) {
                        $type = strtolower($cc['Type']);
                        if (strpos($type,'char')===false && strpos($type,'text')===false) continue;
                        $stmt = $pdo->query("SELECT DISTINCT `{$cc['Field']}` FROM `$t` WHERE `{$cc['Field']}` IS NOT NULL AND `{$cc['Field']}` != '' LIMIT 30");
                        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $val) {
                            $v = strtolower((string)$val);
                            foreach ($mots_cantine as $mot) {
                                if (strpos($v, $mot) !== false) { $match = true; break 4; }
                            }
                        }
                    }
                } catch (PDOException $e) {}
            }

            if (!$match) continue;

            $cols_all = $pdo->query("SHOW COLUMNS FROM `$t`")->fetchAll(PDO::FETCH_ASSOC);
            $colsByName = [];
            foreach ($cols_all as $cc) $colsByName[$cc['Field']] = strtolower($cc['Type']);

            $col_el = null;
            foreach (['id_eleve','id_t_eleve','eleve_id','id_eleves'] as $k)
                if (isset($colsByName[$k])) { $col_el = $k; break; }

            $col_mont = null;
            foreach (['montant_paye','montant','montant_net','montant_verse','prix','montant_du','montant_total','valeur'] as $k)
                if (isset($colsByName[$k])) { $col_mont = $k; break; }

            $col_mois = null;
            foreach (['mois','periode_numero','numero_mois','periode'] as $k)
                if (isset($colsByName[$k])) { $col_mois = $k; break; }

            $col_statut = null;
            foreach (['statut','etat'] as $k)
                if (isset($colsByName[$k])) { $col_statut = $k; break; }

            $col_date = null;
            foreach (['date_paiement','date_pay','date_operation','date_creation','date'] as $k)
                if (isset($colsByName[$k])) { $col_date = $k; break; }

            if ($col_el && $col_mont && $col_mois) {
                $cantine_table = $t;
                $cantine_cols = [
                    'eleve'   => $col_el,
                    'montant' => $col_mont,
                    'mois'    => $col_mois,
                    'statut'  => $col_statut,
                    'date'    => $col_date,
                ];
                break;
            }
        }
    } catch (PDOException $e) {}
}

$cantine_active = ($col_type_paiement !== null) || ($cantine_table !== null);
$cantine_mode = $col_type_paiement ? 'colonne_paiements'
              : ($cantine_table  ? 'table_externe'
                                 : 'inactive');

// ============================================================
// ANNÉE SCOLAIRE
// ============================================================
$current_year  = (int)date('Y');
$current_month = (int)date('n');
$school_year_start = $current_month >= 9 ? $current_year : $current_year - 1;
$school_year_end   = $school_year_start + 1;

$mois_noms = [1=>'Janvier',2=>'Février',3=>'Mars',4=>'Avril',5=>'Mai',6=>'Juin',7=>'Juillet',8=>'Août',9=>'Septembre',10=>'Octobre',11=>'Novembre',12=>'Décembre'];

$mois_attendus = [];
for ($m = 9; $m <= 12; $m++) {
    if ($school_year_start < $current_year || ($school_year_start == $current_year && $m <= $current_month)) $mois_attendus[] = $m;
}
for ($m = 1; $m <= 6; $m++) {
    if ($school_year_end < $current_year || ($school_year_end == $current_year && $m <= $current_month)) $mois_attendus[] = $m;
}
if (empty($mois_attendus)) $mois_attendus = [9,10,11,12];

$mois_labels_court = [9=>'Sep',10=>'Oct',11=>'Nov',12=>'Déc',1=>'Jan',2=>'Fév',3=>'Mar',4=>'Avr',5=>'Mai',6=>'Juin'];
$mois_labels_long  = [9=>'Septembre',10=>'Octobre',11=>'Novembre',12=>'Décembre',1=>'Janvier',2=>'Février',3=>'Mars',4=>'Avril',5=>'Mai',6=>'Juin'];

// ============================================================
// CHARGEMENT DES PAIEMENTS
// ============================================================
$paiements_scolarite = [];
$paiements_cantine   = [];
$totaux_scolarite    = [];
$totaux_cantine      = [];

try {
    $sql = "SELECT p.id_eleve, p.montant_paye";
    if ($has_mois_col)      $sql .= ", p.mois";
    if ($col_type_paiement) $sql .= ", p.`$col_type_paiement` AS type_val";
    $sql .= " FROM paiements p
              WHERE p.statut = 'valide'
                AND p.date_paiement >= ? AND p.date_paiement <= ?";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        sprintf('%04d-09-01 00:00:00', $school_year_start),
        sprintf('%04d-08-31 23:59:59', $school_year_end)
    ]);

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $eid = (int)$r['id_eleve'];
        $mois = $has_mois_col ? (int)($r['mois'] ?? 0) : 0;
        $montant = (float)$r['montant_paye'];
        if ($mois < 1 || $mois > 12) continue;

        $source = 'scolarite';
        if ($col_type_paiement) {
            $val = strtolower(trim((string)($r['type_val'] ?? '')));
            if ($val !== '') {
                foreach ($mots_cantine as $mot) {
                    if (strpos($val, $mot) !== false) { $source = 'cantine'; break; }
                }
            }
        }
        if ($source === 'cantine') {
            $paiements_cantine[$eid][$mois] = ($paiements_cantine[$eid][$mois] ?? 0) + $montant;
            $totaux_cantine[$eid] = ($totaux_cantine[$eid] ?? 0) + $montant;
        } else {
            $paiements_scolarite[$eid][$mois] = ($paiements_scolarite[$eid][$mois] ?? 0) + $montant;
            $totaux_scolarite[$eid] = ($totaux_scolarite[$eid] ?? 0) + $montant;
        }
    }
} catch (PDOException $e) {}

// --- Source 2 : table externe cantine ---
if ($cantine_table && $cantine_cols) {
    try {
        $sql = "SELECT `{$cantine_cols['eleve']}` AS id_eleve,
                       `{$cantine_cols['montant']}` AS montant,
                       `{$cantine_cols['mois']}` AS mois
                FROM `{$cantine_table}`
                WHERE 1=1";
        $params = [];
        if ($cantine_cols['statut']) {
            $sql .= " AND `{$cantine_cols['statut']}` = 'valide'";
        }
        if ($cantine_cols['date']) {
            $sql .= " AND `{$cantine_cols['date']}` >= ? AND `{$cantine_cols['date']}` <= ?";
            $params[] = sprintf('%04d-09-01 00:00:00', $school_year_start);
            $params[] = sprintf('%04d-08-31 23:59:59', $school_year_end);
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $eid = (int)$r['id_eleve'];
            $mois = (int)$r['mois'];
            if ($mois < 1 || $mois > 12) continue;
            $montant = (float)$r['montant'];
            $paiements_cantine[$eid][$mois] = ($paiements_cantine[$eid][$mois] ?? 0) + $montant;
            $totaux_cantine[$eid] = ($totaux_cantine[$eid] ?? 0) + $montant;
        }
    } catch (PDOException $e) {}
}

// --- Tarif mensuel cantine par élève ---
$cantine_tarifs = [];
if ($cantine_table && $cantine_cols) {
    try {
        $cols_all = $pdo->query("SHOW COLUMNS FROM `{$cantine_table}`")->fetchAll(PDO::FETCH_ASSOC);
        $colsByName = [];
        foreach ($cols_all as $cc) $colsByName[$cc['Field']] = strtolower($cc['Type']);

        $col_tarif = null;
        foreach (['montant_mensuel','tarif_mensuel','tarif','prix_mensuel','prix','montant_net','montant_du','montant'] as $k) {
            if (isset($colsByName[$k])) { $col_tarif = $k; break; }
        }
        if ($col_tarif && $col_tarif !== $cantine_cols['montant']) {
            $stmt = $pdo->query("SELECT `{$cantine_cols['eleve']}` AS eid, `$col_tarif` AS tarif
                                 FROM `{$cantine_table}`");
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $eid = (int)$r['eid'];
                $t = (float)$r['tarif'];
                if ($t > 0) $cantine_tarifs[$eid] = $t;
            }
        }
    } catch (PDOException $e) {}
}

// ============================================================
// REQUÊTE ÉLÈVES + MONTANT DÛ SCOLARITÉ
// ============================================================
$query = "
    SELECT 
        e.$primary_key as id_eleve,
        e.matricule, e.nom, e.prenom, e.photo,
        MAX(c.libelle) as classe_nom,
        MAX(c.id_classe) as id_classe,
        COUNT(DISTINCT i.id_inscription) as nb_inscriptions,
        COALESCE(SUM(DISTINCT i.montant_net), 0) as montant_du_scolarite
    FROM eleves e
    LEFT JOIN inscriptions i ON i.$fk_eleve = e.$primary_key AND i.statut != 'annule'
    LEFT JOIN classes c ON i.id_classe = c.id_classe
    WHERE e.statut = 'ACTIF'
";

$params = [];
if (!empty($search)) {
    $query .= " AND (e.nom LIKE ? OR e.prenom LIKE ? OR e.matricule LIKE ?)";
    array_push($params, "%$search%", "%$search%", "%$search%");
}
if ($f_classe > 0) {
    $query .= " AND i.id_classe = ?";
    $params[] = $f_classe;
}
$query .= " GROUP BY e.$primary_key";

$stmt = $pdo->prepare($query);
$stmt->execute($params);
$tous_eleves = $stmt->fetchAll();

// ============================================================
// ENRICHISSEMENT
// ============================================================
foreach ($tous_eleves as &$el) {
    $eid = (int)$el['id_eleve'];
    $el['nb_inscriptions']     = (int)$el['nb_inscriptions'];
    $el['montant_du_scolarite']= (float)$el['montant_du_scolarite'];
    $el['montant_paye_scolarite'] = $totaux_scolarite[$eid] ?? 0;
    $el['reste_scolarite']     = max(0, $el['montant_du_scolarite'] - $el['montant_paye_scolarite']);
    $el['mois_payes_scolarite']= $paiements_scolarite[$eid] ?? [];
    $el['mois_payes_cantine']  = $paiements_cantine[$eid] ?? [];

    $mois_impayes_scol = [];
    if ($el['nb_inscriptions'] > 0 && $el['reste_scolarite'] > 0) {
        foreach ($mois_attendus as $m) {
            if (!isset($el['mois_payes_scolarite'][$m]) || $el['mois_payes_scolarite'][$m] <= 0) {
                $mois_impayes_scol[] = $m;
            }
        }
    }
    $el['mois_impayes_scolarite'] = $mois_impayes_scol;

    $est_abonne_cantine = !empty($el['mois_payes_cantine']);
    $mois_impayes_cant  = [];
    if ($cantine_active && $est_abonne_cantine) {
        foreach ($mois_attendus as $m) {
            if (!isset($el['mois_payes_cantine'][$m]) || $el['mois_payes_cantine'][$m] <= 0) {
                $mois_impayes_cant[] = $m;
            }
        }
    }
    $el['est_abonne_cantine']       = $est_abonne_cantine;
    $el['mois_impayes_cantine']     = $mois_impayes_cant;
    $el['nb_mois_impayes_cantine']  = count($mois_impayes_cant);

    $impaye_scol = (count($mois_impayes_scol) > 0) || ($el['nb_inscriptions'] > 0 && $el['reste_scolarite'] > 0);
    $impaye_cant = (count($mois_impayes_cant) > 0);

    if ($el['nb_inscriptions'] === 0)                  $el['statut_global'] = 'non_inscrit';
    elseif ($impaye_scol && $impaye_cant)              $el['statut_global'] = 'impaye_mixte';
    elseif ($impaye_scol)                              $el['statut_global'] = 'impaye';
    elseif ($impaye_cant)                              $el['statut_global'] = 'impaye_cantine';
    else                                                $el['statut_global'] = 'a_jour';

    $tarif_mensuel = $cantine_tarifs[$eid] ?? CANTINE_TARIF_MENSUEL_DEFAUT;
    $el['cantine_tarif_mensuel'] = $tarif_mensuel;

    $nb_mois_attendus_cantine = $est_abonne_cantine ? count($mois_attendus) : 0;
    $el['cantine_mois_attendus'] = $nb_mois_attendus_cantine;
    $el['cantine_du_total']      = $tarif_mensuel * $nb_mois_attendus_cantine;
    $el['cantine_paye_total']    = $totaux_cantine[$eid] ?? 0;
    $el['cantine_reste']         = max(0, $el['cantine_du_total'] - $el['cantine_paye_total']);

    $el['cantine_impaye_estime'] = $el['cantine_reste'];
    $el['cantine_du_estime']     = $el['cantine_du_total'];

    $el['reste_global'] = $el['reste_scolarite'] + $el['cantine_reste'];
}
unset($el);

// ============================================================
// FILTRAGE
// ============================================================
$eleves_non_a_jour = [];
foreach ($tous_eleves as $el) {
    if ($f_statut === 'impaye') {
        if (!in_array($el['statut_global'], ['impaye','impaye_cantine','impaye_mixte'], true)) continue;
    } elseif ($f_statut === 'non_inscrit') {
        if ($el['statut_global'] !== 'non_inscrit') continue;
    } else {
        if ($el['statut_global'] === 'a_jour') continue;
    }
    if ($f_source === 'scolarite' && !in_array($el['statut_global'], ['impaye','impaye_mixte','non_inscrit'], true)) continue;
    if ($f_source === 'cantine'  && !in_array($el['statut_global'], ['impaye_cantine','impaye_mixte'], true)) continue;
    if ($f_mois > 0) {
        $ok = in_array($f_mois, $el['mois_impayes_scolarite'], true)
           || in_array($f_mois, $el['mois_impayes_cantine'], true);
        if (!$ok) continue;
    }
    $eleves_non_a_jour[] = $el;
}

usort($eleves_non_a_jour, fn($a,$b) => ($b['reste_global'] ?? 0) <=> ($a['reste_global'] ?? 0));

// ============================================================
// STATISTIQUES
// ============================================================
$total_eleves = count($eleves_non_a_jour);
$nb_impayes_scolarite = 0;
$nb_impayes_cantine   = 0;
$nb_impayes_mixtes    = 0;
$nb_non_inscrits      = 0;
$nb_avec_mois_impayes = 0;
$total_impaye_scolarite = 0;
$total_impaye_cantine   = 0;
$total_impaye_global    = 0;

$repartition_scol_par_mois = array_fill_keys($mois_attendus, 0);
$repartition_cant_par_mois = array_fill_keys($mois_attendus, 0);

foreach ($eleves_non_a_jour as $e) {
    switch ($e['statut_global']) {
        case 'impaye':         $nb_impayes_scolarite++; break;
        case 'impaye_cantine': $nb_impayes_cantine++;   break;
        case 'impaye_mixte':   $nb_impayes_mixtes++;    break;
        case 'non_inscrit':    $nb_non_inscrits++;      break;
    }
    $total_impaye_scolarite += $e['reste_scolarite'];
    $total_impaye_cantine   += $e['cantine_reste'];
    $total_impaye_global    += $e['reste_global'];

    foreach ($e['mois_impayes_scolarite'] as $m) $repartition_scol_par_mois[$m] = ($repartition_scol_par_mois[$m] ?? 0) + 1;
    foreach ($e['mois_impayes_cantine'] as $m)   $repartition_cant_par_mois[$m] = ($repartition_cant_par_mois[$m] ?? 0) + 1;
    if (!empty($e['mois_impayes_scolarite'])) $nb_avec_mois_impayes++;
}

$classes = [];
try { $classes = $pdo->query("SELECT id_classe, libelle FROM classes ORDER BY libelle")->fetchAll(); } catch (PDOException $e) {}

// ===== HELPERS =====
function formatMontant(float $m): string { return number_format($m, 0, ',', ' ') . ' FCFA'; }
function getStatutBadge(string $s): string {
    switch ($s) {
        case 'impaye':          return '<span class="badge-statut badge-scol"><i class="fas fa-graduation-cap"></i> Impayé scolarité</span>';
        case 'impaye_cantine':  return '<span class="badge-statut badge-cant"><i class="fas fa-utensils"></i> Impayé cantine</span>';
        case 'impaye_mixte':    return '<span class="badge-statut badge-mixte"><i class="fas fa-exclamation-triangle"></i> Impayé mixte</span>';
        case 'non_inscrit':     return '<span class="badge-statut badge-warn"><i class="fas fa-user-slash"></i> Non inscrit</span>';
        default:                return '<span class="badge-statut badge-ok"><i class="fas fa-check"></i> À jour</span>';
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Élèves non à jour - CSHA</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">

    <style>
        .fw-black { font-weight: 900 !important; }
        .min-w-0  { min-width: 0 !important; }
        @media (min-width: 992px) { main { margin-left: 260px !important; } }
        body { font-family: 'Inter', sans-serif; background: #F1F5F9; color: #1e293b; }

        /* Badges statut */
        .badge-statut {
            display: inline-flex; align-items: center; gap: 5px;
            padding: 5px 12px; border-radius: 50rem;
            font-size: 0.72rem; font-weight: 700; text-transform: uppercase;
            white-space: nowrap;
        }
        .badge-statut.badge-scol   { background: #FEF3C7; color: #92400E; }
        .badge-statut.badge-cant   { background: #FCE7F3; color: #9D174D; }
        .badge-statut.badge-mixte  { background: linear-gradient(135deg, #FEE2E2, #FCE7F3); color: #7C3AED; }
        .badge-statut.badge-warn   { background: #FEF3C7; color: #92400E; }
        .badge-statut.badge-ok     { background: #DCFCE7; color: #166534; }

        /* Montants */
        .m-scol { color: #D97706; font-weight: 700; }
        .m-cant { color: #EC4899; font-weight: 700; }
        .m-glob { color: #7C3AED; font-weight: 800; font-size: 0.95rem; }
        .m-zero { color: #059669; font-weight: 700; }

        /* Blocs inventaire */
        .inventaire-bloc { background: #F8FAFC; border-radius: 10px; padding: 9px 11px; border-left: 4px solid #3B82F6; margin-bottom: 7px; }
        .inventaire-bloc .inv-head { display: flex; align-items: center; gap: 8px; font-size: 0.72rem; font-weight: 700; color: #0A2540; margin-bottom: 6px; }
        .inventaire-bloc .inv-head i { color: #3B82F6; }
        .inventaire-bloc .inv-head .retard { margin-left: auto; background: #FEE2E2; color: #991B1B; padding: 2px 8px; border-radius: 20px; font-size: 0.62rem; font-weight: 800; text-transform: uppercase; }
        .inventaire-bloc.cantine-bloc { background: linear-gradient(135deg, #FDF2F8, #FCE7F3); border-left-color: #EC4899; }
        .inventaire-bloc.cantine-bloc .inv-head i { color: #EC4899; }

        .mois-list { display: flex; flex-wrap: wrap; gap: 3px; }
        .mois-badge { display: inline-block; padding: 3px 8px; border-radius: 20px; font-size: 0.62rem; font-weight: 700; text-transform: uppercase; }
        .mois-badge.impaye { background: linear-gradient(135deg, #FEE2E2, #FECACA); color: #991B1B; border: 1px solid #FCA5A5; }
        .mois-badge.paye   { background: linear-gradient(135deg, #D1FAE5, #A7F3D0); color: #065F46; border: 1px solid #6EE7B7; }
        .no-inv { font-style: italic; color: #94A3B8; font-size: 0.72rem; }

        /* Répartition par mois */
        .repart-row { display: grid; grid-template-columns: repeat(auto-fit, minmax(70px, 1fr)); gap: 8px; margin-bottom: 10px; }
        .repart-cell { background: #fff; border-radius: 10px; padding: 10px 6px; text-align: center; box-shadow: 0 3px 10px rgba(10,26,47,.06); border-top: 3px solid var(--c, #3B82F6); }
        .repart-cell .mois { font-size: 0.68rem; font-weight: 700; color: #94A3B8; text-transform: uppercase; }
        .repart-cell .cnt  { font-size: 1rem; font-weight: 800; color: var(--c, #3B82F6); line-height: 1.2; margin-top: 4px; }
        .repart-cell .lbl  { font-size: 0.6rem; color: #94A3B8; }

        @media print {
            .sidebar, .topbar-actions, .filter-card, .banner, .no-print, .actions-col { display: none !important; }
            main { margin-left: 0 !important; }
            body { background: white !important; }
            .card { box-shadow: none !important; border: 1px solid #ddd !important; }
        }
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
                <a href="<?= htmlspecialchars($dashboard_url) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
                <a href="admin_liste_eleves.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-user-graduate" style="width: 20px; text-align: center;"></i> Élèves</a>
                <a href="admin_impayes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-exclamation-triangle" style="width: 20px; text-align: center;"></i> Non à jour</a>
                <a href="admin_inscriptions.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-user-plus" style="width: 20px; text-align: center;"></i> Inscriptions</a>
                <a href="historiques.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-history" style="width: 20px; text-align: center;"></i> Historique</a>
                <a href="gestionnaire_caisses.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-cash-register" style="width: 20px; text-align: center;"></i> Caisses</a>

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
            <a href="admin_liste_eleves.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-user-graduate" style="width: 20px; text-align: center;"></i> Élèves</a>
            <a href="admin_impayes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-exclamation-triangle" style="width: 20px; text-align: center;"></i> Non à jour</a>
            <a href="admin_inscriptions.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-user-plus" style="width: 20px; text-align: center;"></i> Inscriptions</a>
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
                    <button class="btn d-lg-none border-0 p-2 no-print" type="button"
                            data-bs-toggle="offcanvas" data-bs-target="#sidebarMobile"
                            style="background: white; box-shadow: 0 2px 10px rgba(0,0,0,0.08);">
                        <i class="fas fa-bars" style="color: #0A2540; font-size: 1.2rem;"></i>
                    </button>
                    <div>
                        <h4 class="fw-black mb-1" style="font-family: 'Playfair Display', serif; color: #0A2540;">
                            <i class="fas fa-exclamation-triangle me-2" style="color: #D4AF37;"></i>
                            Élèves non à jour
                            <span class="badge rounded-pill ms-2" style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; font-size: 0.65rem; padding: 5px 12px;"><?= htmlspecialchars($user_role) ?></span>
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-info-circle me-1" style="color: #D4AF37;"></i>
                            Suivi des impayés scolarité et cantine — Année <?= $school_year_start ?>-<?= $school_year_end ?>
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

            <!-- BANNIÈRE -->
            <div class="alert rounded-4 border-0 shadow-sm mb-3 banner" style="background: linear-gradient(135deg, #D1FAE5, #A7F3D0); border-left: 4px solid #10B981 !important;">
                <div class="d-flex align-items-center gap-2">
                    <i class="fas fa-sync-alt fa-spin" style="color: #065F46; animation-duration: 2s;"></i>
                    <span style="color: #065F46;">Régularisation <strong>automatique</strong> : dès qu'un paiement (scolarité <strong>ou</strong> cantine) est enregistré, le statut est recalculé.</span>
                </div>
            </div>

            <?php if ($cantine_active): ?>
                <div class="alert rounded-4 border-0 shadow-sm mb-4 banner" style="background: linear-gradient(135deg, #DBEAFE, #BFDBFE); border-left: 4px solid #3B82F6 !important;">
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <i class="fas fa-utensils" style="color: #1E40AF;"></i>
                        <span style="color: #1E40AF;">Module cantine <strong>actif</strong> —
                        <?php if ($cantine_mode === 'colonne_paiements'): ?>
                            colonne : <code class="px-2 py-1 bg-white rounded"><?= htmlspecialchars($col_type_paiement) ?></code> dans <code class="px-2 py-1 bg-white rounded">paiements</code>.
                        <?php elseif ($cantine_mode === 'table_externe'): ?>
                            table : <code class="px-2 py-1 bg-white rounded"><?= htmlspecialchars($cantine_table) ?></code>.
                        <?php endif; ?>
                        Tarif par défaut : <code class="px-2 py-1 bg-white rounded"><?= formatMontant(CANTINE_TARIF_MENSUEL_DEFAUT) ?>/mois</code>
                        <?php if (!empty($cantine_tarifs)): ?>
                            · <strong><?= count($cantine_tarifs) ?> tarif(s) personnalisé(s)</strong>
                        <?php endif; ?>
                        </span>
                    </div>
                </div>
            <?php else: ?>
                <div class="alert rounded-4 border-0 shadow-sm mb-4 banner" style="background: linear-gradient(135deg, #FEF3C7, #FDE68A); border-left: 4px solid #F59E0B !important;">
                    <div class="d-flex align-items-center gap-2">
                        <i class="fas fa-exclamation-circle" style="color: #92400E;"></i>
                        <span style="color: #92400E;">Module cantine <strong>introuvable</strong> malgré la triple détection. Vérifiez que des données cantine existent réellement en base.</span>
                    </div>
                </div>
            <?php endif; ?>

            <!-- STATISTIQUES -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-lg">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #EF4444 !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(239, 68, 68, 0.12); color: #DC2626; font-size: 1.3rem;">
                                <i class="fas fa-users"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.5rem; color: #DC2626;"><?= $total_eleves ?></div>
                        <div class="small text-secondary fw-semibold">Total non à jour</div>
                    </div>
                </div>
                <div class="col-6 col-lg">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #F59E0B !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(245, 158, 11, 0.12); color: #D97706; font-size: 1.3rem;">
                                <i class="fas fa-graduation-cap"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.5rem; color: #D97706;"><?= $nb_impayes_scolarite ?></div>
                        <div class="small text-secondary fw-semibold">Impayés scolarité</div>
                    </div>
                </div>
                <div class="col-6 col-lg">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #EC4899 !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(236, 72, 153, 0.12); color: #BE185D; font-size: 1.3rem;">
                                <i class="fas fa-utensils"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.5rem; color: #BE185D;"><?= $nb_impayes_cantine ?></div>
                        <div class="small text-secondary fw-semibold">Impayés cantine</div>
                    </div>
                </div>
                <div class="col-6 col-lg">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #7C3AED !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(124, 58, 237, 0.12); color: #6D28D9; font-size: 1.3rem;">
                                <i class="fas fa-layer-group"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.5rem; color: #6D28D9;"><?= $nb_impayes_mixtes ?></div>
                        <div class="small text-secondary fw-semibold">Impayés mixtes</div>
                    </div>
                </div>
                <div class="col-12 col-lg">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #7C3AED !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: linear-gradient(135deg, #7C3AED, #4C1D95); color: white; font-size: 1.3rem;">
                                <i class="fas fa-coins"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1rem; color: #7C3AED;"><?= formatMontant($total_impaye_global) ?></div>
                        <div class="small text-secondary fw-semibold">Total impayé global</div>
                    </div>
                </div>
            </div>

            <!-- 3 CARTES DUALES -->
            <div class="row g-3 mb-4">
                <div class="col-lg-4">
                    <div class="card border-0 rounded-4 shadow-sm h-100" style="border-top: 4px solid #F59E0B !important;">
                        <div class="card-body p-4">
                            <div class="d-flex align-items-center gap-3 mb-3">
                                <div class="d-flex align-items-center justify-content-center rounded-3 flex-shrink-0"
                                     style="width: 46px; height: 46px; background: #F59E0B; color: white; font-size: 1.25rem;">
                                    <i class="fas fa-graduation-cap"></i>
                                </div>
                                <div>
                                    <div class="fw-bold" style="color: #0A2540; font-size: 0.95rem;">Impayés scolarité</div>
                                    <div class="small text-secondary">Frais scolaires restants</div>
                                </div>
                            </div>
                            <div class="fw-black" style="font-size: 1.4rem; color: #F59E0B; line-height: 1.1;"><?= formatMontant($total_impaye_scolarite) ?></div>
                            <div class="small text-secondary text-uppercase fw-bold mt-1" style="letter-spacing: 0.5px; font-size: 0.68rem;">Restant à recouvrer</div>
                            <div class="d-flex gap-4 mt-3 pt-3 border-top">
                                <div>
                                    <div class="fw-black" style="font-size: 1rem; color: #0A2540;"><?= $nb_impayes_scolarite + $nb_impayes_mixtes ?></div>
                                    <div class="small text-secondary fw-semibold" style="font-size: 0.7rem;">Élèves</div>
                                </div>
                                <div>
                                    <div class="fw-black" style="font-size: 1rem; color: #0A2540;"><?= $nb_avec_mois_impayes ?></div>
                                    <div class="small text-secondary fw-semibold" style="font-size: 0.7rem;">Avec mois impayés</div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-lg-4">
                    <div class="card border-0 rounded-4 shadow-sm h-100" style="border-top: 4px solid #EC4899 !important;">
                        <div class="card-body p-4">
                            <div class="d-flex align-items-center gap-3 mb-3">
                                <div class="d-flex align-items-center justify-content-center rounded-3 flex-shrink-0"
                                     style="width: 46px; height: 46px; background: #EC4899; color: white; font-size: 1.25rem;">
                                    <i class="fas fa-utensils"></i>
                                </div>
                                <div>
                                    <div class="fw-bold" style="color: #0A2540; font-size: 0.95rem;">Impayés cantine</div>
                                    <div class="small text-secondary"><?= $cantine_active ? 'Mensuel · ' . formatMontant(CANTINE_TARIF_MENSUEL_DEFAUT) . '/mois' : 'Module non détecté' ?></div>
                                </div>
                            </div>
                            <div class="fw-black" style="font-size: 1.4rem; color: #EC4899; line-height: 1.1;"><?= formatMontant($total_impaye_cantine) ?></div>
                            <div class="small text-secondary text-uppercase fw-bold mt-1" style="letter-spacing: 0.5px; font-size: 0.68rem;">Restant à recouvrer</div>
                            <div class="d-flex gap-4 mt-3 pt-3 border-top">
                                <div>
                                    <div class="fw-black" style="font-size: 1rem; color: #0A2540;"><?= $nb_impayes_cantine + $nb_impayes_mixtes ?></div>
                                    <div class="small text-secondary fw-semibold" style="font-size: 0.7rem;">Élèves</div>
                                </div>
                                <div>
                                    <div class="fw-black" style="font-size: 1rem; color: #0A2540;"><?= array_sum($repartition_cant_par_mois) ?></div>
                                    <div class="small text-secondary fw-semibold" style="font-size: 0.7rem;">Mois en retard</div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-lg-4">
                    <div class="card border-0 rounded-4 shadow-sm h-100" style="border-top: 4px solid #7C3AED !important;">
                        <div class="card-body p-4">
                            <div class="d-flex align-items-center gap-3 mb-3">
                                <div class="d-flex align-items-center justify-content-center rounded-3 flex-shrink-0"
                                     style="width: 46px; height: 46px; background: #7C3AED; color: white; font-size: 1.25rem;">
                                    <i class="fas fa-coins"></i>
                                </div>
                                <div>
                                    <div class="fw-bold" style="color: #0A2540; font-size: 0.95rem;">Impayés globaux</div>
                                    <div class="small text-secondary">Scolarité + Cantine</div>
                                </div>
                            </div>
                            <div class="fw-black" style="font-size: 1.4rem; color: #7C3AED; line-height: 1.1;"><?= formatMontant($total_impaye_global) ?></div>
                            <div class="small text-secondary text-uppercase fw-bold mt-1" style="letter-spacing: 0.5px; font-size: 0.68rem;">Total général</div>
                            <div class="d-flex gap-4 mt-3 pt-3 border-top">
                                <div>
                                    <div class="fw-black" style="font-size: 1rem; color: #0A2540;"><?= $nb_impayes_scolarite + $nb_impayes_cantine + $nb_impayes_mixtes ?></div>
                                    <div class="small text-secondary fw-semibold" style="font-size: 0.7rem;">Total élèves</div>
                                </div>
                                <div>
                                    <div class="fw-black" style="font-size: 1rem; color: #0A2540;"><?= $nb_non_inscrits ?></div>
                                    <div class="small text-secondary fw-semibold" style="font-size: 0.7rem;">Non-inscrits</div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- RÉPARTITION PAR MOIS -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                        <i class="fas fa-calendar-alt me-2" style="color: #D4AF37;"></i>
                        Répartition des impayés par mois — Année <?= $school_year_start ?>-<?= $school_year_end ?>
                    </h6>

                    <div class="small fw-semibold text-secondary mb-2"><i class="fas fa-graduation-cap me-1" style="color: #F59E0B;"></i> Scolarité (nombre d'élèves en retard)</div>
                    <div class="repart-row">
                        <?php foreach ($mois_attendus as $m): ?>
                            <div class="repart-cell" style="--c: #F59E0B;">
                                <div class="mois"><?= htmlspecialchars($mois_labels_court[$m]) ?></div>
                                <div class="cnt"><?= $repartition_scol_par_mois[$m] ?? 0 ?></div>
                                <div class="lbl">élèves</div>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <?php if ($cantine_active): ?>
                        <div class="small fw-semibold text-secondary mb-2 mt-3"><i class="fas fa-utensils me-1" style="color: #EC4899;"></i> Cantine (nombre d'élèves en retard)</div>
                        <div class="repart-row">
                            <?php foreach ($mois_attendus as $m): ?>
                                <div class="repart-cell" style="--c: #EC4899;">
                                    <div class="mois"><?= htmlspecialchars($mois_labels_court[$m]) ?></div>
                                    <div class="cnt"><?= $repartition_cant_par_mois[$m] ?? 0 ?></div>
                                    <div class="lbl">élèves</div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- FILTRES -->
            <div class="card border-0 rounded-4 shadow-sm mb-4 filter-card">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                        <i class="fas fa-filter me-2" style="color: #D4AF37;"></i> Filtres
                    </h6>
                    <form method="GET" class="row g-3">
                        <div class="col-md-3">
                            <label class="form-label fw-semibold small"><i class="fas fa-search text-primary"></i> Recherche</label>
                            <input type="text" name="search" class="form-control rounded-3" value="<?= htmlspecialchars($search) ?>" placeholder="Nom, matricule...">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fw-semibold small">Classe</label>
                            <select name="classe" class="form-select rounded-3">
                                <option value="">Toutes</option>
                                <?php foreach ($classes as $c): ?>
                                    <option value="<?= $c['id_classe'] ?>" <?= $f_classe == $c['id_classe'] ? 'selected' : '' ?>><?= htmlspecialchars($c['libelle']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fw-semibold small">Statut</label>
                            <select name="statut" class="form-select rounded-3">
                                <option value="tous" <?= $f_statut==='tous'?'selected':'' ?>>Tous</option>
                                <option value="impaye" <?= $f_statut==='impaye'?'selected':'' ?>>Impayés</option>
                                <option value="non_inscrit" <?= $f_statut==='non_inscrit'?'selected':'' ?>>Non-inscrits</option>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fw-semibold small">Source</label>
                            <select name="source" class="form-select rounded-3">
                                <option value="tous" <?= $f_source==='tous'?'selected':'' ?>>Toutes</option>
                                <option value="scolarite" <?= $f_source==='scolarite'?'selected':'' ?>>Scolarité</option>
                                <option value="cantine" <?= $f_source==='cantine'?'selected':'' ?>>Cantine</option>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fw-semibold small">Mois</label>
                            <select name="mois" class="form-select rounded-3">
                                <option value="0">Tous</option>
                                <?php foreach ($mois_noms as $num => $nom): ?>
                                    <option value="<?= $num ?>" <?= $f_mois == $num ? 'selected' : '' ?>><?= htmlspecialchars($nom) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-12 d-flex flex-wrap gap-2">
                            <button type="submit" class="btn rounded-pill fw-semibold"
                                    style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 9px 20px;">
                                <i class="fas fa-filter me-1"></i> Filtrer
                            </button>
                            <a href="admin_impayes.php" class="btn rounded-pill fw-semibold"
                               style="background: #94a3b8; color: white; border: none; padding: 9px 20px;">
                                <i class="fas fa-times me-1"></i> Réinitialiser
                            </a>
                            <a href="admin_impayes.php?export=csv&source=<?= urlencode($f_source) ?><?= $f_mois ? '&mois='.$f_mois : '' ?><?= $f_statut!=='tous'?'&statut='.urlencode($f_statut):'' ?>"
                               class="btn rounded-pill fw-semibold"
                               style="background: linear-gradient(135deg, #8B5CF6, #6D28D9); color: white; border: none; padding: 9px 20px;">
                                <i class="fas fa-file-csv me-1"></i> Export CSV
                            </a>
                            <a href="admin_impayes.php?print=1&source=<?= urlencode($f_source) ?><?= $f_mois ? '&mois='.$f_mois : '' ?>"
                               target="_blank" class="btn rounded-pill fw-semibold"
                               style="background: white; color: #0A2540; border: 1px solid #E2E8F0; padding: 9px 20px;">
                                <i class="fas fa-print me-1"></i> Imprimer
                            </a>
                        </div>
                    </form>
                </div>
            </div>

            <!-- TABLEAU DÉTAIL -->
            <div class="card border-0 rounded-4 shadow-sm">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-exclamation-triangle me-2" style="color: #DC2626;"></i>
                            Détail des élèves non à jour
                            <span class="badge rounded-pill ms-2"
                                  style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.7rem; padding: 5px 12px;">
                                <?= $total_eleves ?>
                            </span>
                            <?php if ($f_source !== 'tous'): ?>
                                <span class="badge rounded-pill ms-1"
                                      style="background: <?= $f_source==='cantine' ? '#FCE7F3' : '#FEF3C7' ?>; color: <?= $f_source==='cantine' ? '#9D174D' : '#92400E' ?>; font-size: 0.7rem; padding: 5px 12px;">
                                    <i class="fas <?= $f_source==='cantine'?'fa-utensils':'fa-graduation-cap' ?>"></i> <?= $f_source==='cantine'?'Cantine':'Scolarité' ?>
                                </span>
                            <?php endif; ?>
                        </h6>
                        <span class="fw-bold" style="color: #7C3AED; font-size: 0.9rem;">
                            Total impayé global : <?= formatMontant($total_impaye_global) ?>
                        </span>
                    </div>

                    <?php if (empty($eleves_non_a_jour)): ?>
                        <div class="text-center py-5 text-secondary">
                            <i class="fas fa-check-circle" style="font-size: 3rem; color: #10B981;"></i>
                            <h6 class="mt-3 fw-bold" style="color: #0A2540;">Tous les élèves sont à jour</h6>
                            <p class="small mb-0">Aucun impayé (scolarité ou cantine) ni non-inscrit.</p>
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Matricule</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Élève</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Classe</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Impayé scolarité</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Impayé cantine</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Impayé global</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Statut</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">📋 Inventaire des impayés</th>
                                    </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($eleves_non_a_jour as $e):
                                    $has_scol = !empty($e['mois_impayes_scolarite']);
                                    $has_cant = !empty($e['mois_impayes_cantine']);
                                ?>
                                    <tr>
                                        <td><code style="color: #B8941F; background: rgba(212, 175, 55, 0.1); padding: 2px 8px; border-radius: 6px;"><?= htmlspecialchars($e['matricule'] ?? '') ?></code></td>
                                        <td><strong style="color: #0A2540;"><?= htmlspecialchars(($e['prenom'] ?? '').' '.($e['nom'] ?? '')) ?></strong></td>
                                        <td class="text-secondary small"><?= htmlspecialchars($e['classe_nom'] ?? 'Non attribuée') ?></td>
                                        <td class="text-end <?= $e['reste_scolarite'] > 0 ? 'm-scol' : 'm-zero' ?>">
                                            <?= $e['reste_scolarite'] > 0 ? formatMontant($e['reste_scolarite']) : '<i class="fas fa-check"></i> 0' ?>
                                        </td>
                                        <td class="text-end <?= $e['cantine_reste'] > 0 ? 'm-cant' : 'm-zero' ?>">
                                            <?php if (!$cantine_active): ?>
                                                <span class="no-inv">—</span>
                                            <?php elseif (!$e['est_abonne_cantine']): ?>
                                                <span class="no-inv" style="font-size: 0.7rem;">non abonné</span>
                                            <?php else: ?>
                                                <div style="font-size: 0.85rem; font-weight: 800;"><?= formatMontant($e['cantine_reste']) ?></div>
                                                <div style="font-size: 0.65rem; font-weight: 600; color: #9D174D; opacity: 0.85; margin-top: 2px;">
                                                    Payé <?= formatMontant($e['cantine_paye_total']) ?> / <?= formatMontant($e['cantine_du_total']) ?>
                                                </div>
                                                <div style="font-size: 0.6rem; font-weight: 600; opacity: 0.75; margin-top: 1px;">
                                                    <?= $e['nb_mois_impayes_cantine'] ?> mois × <?= formatMontant($e['cantine_tarif_mensuel']) ?>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-end m-glob"><?= formatMontant($e['reste_global']) ?></td>
                                        <td><?= getStatutBadge($e['statut_global']) ?></td>
                                        <td style="min-width: 320px;">
                                            <?php if ($has_scol): ?>
                                                <div class="inventaire-bloc">
                                                    <div class="inv-head">
                                                        <i class="fas fa-graduation-cap"></i> Scolarité
                                                        <span class="retard"><?= count($e['mois_impayes_scolarite']) ?> en retard</span>
                                                    </div>
                                                    <div class="mois-list">
                                                        <?php foreach ($mois_attendus as $m): ?>
                                                            <?php if (in_array($m, $e['mois_impayes_scolarite'], true)): ?>
                                                                <span class="mois-badge impaye" title="<?= $mois_labels_long[$m] ?> — non payé"><?= $mois_labels_court[$m] ?></span>
                                                            <?php else: ?>
                                                                <span class="mois-badge paye" title="<?= $mois_labels_long[$m] ?> — payé"><i class="fas fa-check" style="font-size: 8px;"></i> <?= $mois_labels_court[$m] ?></span>
                                                            <?php endif; ?>
                                                        <?php endforeach; ?>
                                                    </div>
                                                </div>
                                            <?php endif; ?>

                                            <?php if ($has_cant): ?>
                                                <div class="inventaire-bloc cantine-bloc">
                                                    <div class="inv-head">
                                                        <i class="fas fa-utensils"></i> Cantine
                                                        <span class="retard" style="background: #FCE7F3; color: #9D174D;">
                                                            <?= $e['nb_mois_impayes_cantine'] ?> en retard
                                                        </span>
                                                    </div>
                                                    <div class="mois-list">
                                                        <?php foreach ($mois_attendus as $m): ?>
                                                            <?php if (in_array($m, $e['mois_impayes_cantine'], true)): ?>
                                                                <span class="mois-badge impaye" title="<?= $mois_labels_long[$m] ?> — non payé"><?= $mois_labels_court[$m] ?></span>
                                                            <?php else: ?>
                                                                <span class="mois-badge paye" title="<?= $mois_labels_long[$m] ?> — payé"><i class="fas fa-check" style="font-size: 8px;"></i> <?= $mois_labels_court[$m] ?></span>
                                                            <?php endif; ?>
                                                        <?php endforeach; ?>
                                                    </div>
                                                    <div class="mt-2 pt-2 border-top" style="border-color: #FBCFE8 !important; display: flex; gap: 12px; font-size: 0.7rem;">
                                                        <span>Dû : <strong style="color: #9D174D;"><?= formatMontant($e['cantine_du_total']) ?></strong></span>
                                                        <span>Payé : <strong style="color: #10B981;"><?= formatMontant($e['cantine_paye_total']) ?></strong></span>
                                                        <span>Reste : <strong style="color: #DC2626;"><?= formatMontant($e['cantine_reste']) ?></strong></span>
                                                    </div>
                                                </div>
                                            <?php endif; ?>

                                            <?php if (!$has_scol && !$has_cant): ?>
                                                <span class="no-inv">
                                                    <?php if ($e['statut_global'] === 'non_inscrit'): ?><i class="fas fa-user-slash"></i> Non inscrit<?php else: ?>Aucune période spécifique<?php endif; ?>
                                                </span>
                                            <?php endif; ?>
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

<!-- ===== SCRIPTS ===== -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<!-- EXPORT CSV -->
<?php if (isset($_GET['export']) && $_GET['export'] === 'csv'): ?>
<?php
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=non_a_jour_'.$f_source.'_'.date('Y-m-d').'.csv');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, [
        'Matricule','Nom','Prénom','Classe',
        'Impayé scolarité',
        'Cantine Dû','Cantine Payé','Cantine Reste','Impayé cantine',
        'Impayé GLOBAL','Statut',
        'Mois impayés scolarité','Mois impayés cantine'
    ]);
    foreach ($eleves_non_a_jour as $r) {
        $sc = implode(', ', array_map(fn($m)=>$mois_labels_long[$m]??$m, $r['mois_impayes_scolarite']));
        $ca = implode(', ', array_map(fn($m)=>$mois_labels_long[$m]??$m, $r['mois_impayes_cantine']));
        fputcsv($out, [
            $r['matricule']??'', $r['nom']??'', $r['prenom']??'', $r['classe_nom']??'Non attribuée',
            $r['reste_scolarite'],
            $r['cantine_du_total'], $r['cantine_paye_total'], $r['cantine_reste'], $r['cantine_reste'],
            $r['reste_global'], $r['statut_global'], $sc, $ca
        ]);
    }
    fclose($out);
    exit;
?>
<?php endif; ?>

<!-- IMPRESSION -->
<?php if (isset($_GET['print']) && $_GET['print'] == 1): ?>
<script>window.onload = function(){ window.print(); }</script>
<?php endif; ?>

</body>
</html>