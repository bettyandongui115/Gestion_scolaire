<?php
// historique_paiements.php - Historique complet des paiements par élève/famille
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';
require_once 'get_dashboard_url.php';

// ===== SÉCURITÉ & RÔLE =====
$user_id          = (int)$_SESSION['user_id'];
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom         = strtoupper($_SESSION['role_nom'] ?? '');

$roles_autorises = ['DAF','DG','DGA','PROMOTEUR','DIRECTEUR_ETUDES','COMPTABLE','GESTIONNAIRE','ADMIN'];
if (!in_array($role_nom, $roles_autorises)) {
    header('Location: acces_refuse.php');
    exit;
}

// ===== DASHBOARD URL =====
$dashboard_url = null;
if (function_exists('getDashboardUrl')) {
    $dashboard_url = getDashboardUrl($role_nom, $type_utilisateur);
}
if (empty($dashboard_url)) {
    switch ($role_nom) {
        case 'DAF':                                 $dashboard_url = 'daf_dashboard.php'; break;
        case 'GESTIONNAIRE': case 'ADMIN':          $dashboard_url = 'gestionnaire_dashboard.php'; break;
        case 'DIRECTEUR_ETUDES':                    $dashboard_url = 'directeur_dashboard.php'; break;
        case 'PROMOTEUR':                           $dashboard_url = 'promoteur_dashboard.php'; break;
        case 'COMPTABLE':                           $dashboard_url = 'admin_comptable.php'; break;
        case 'DG': case 'DGA':                      $dashboard_url = 'dg_dashboard.php'; break;
        default:                                    $dashboard_url = 'gestionnaire_dashboard.php';
    }
}

// ===== UTILISATEUR =====
$user = null;
if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ? LIMIT 1");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
}
if (!$user) {
    try {
        $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ? AND actif = 1 LIMIT 1");
        $stmt->execute([$user_id]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {}
}
if (!$user) {
    $user = ['prenom' => 'Utilisateur', 'nom' => ''];
}

// ===== HELPERS =====
/**
 * Formate un montant en FCFA.
 *
 * @param float|int|string|null $m
 * @return string
 */
function fmt($m): string {
    return number_format((float)$m, 0, ',', ' ') . ' FCFA';
}

/**
 * Vérifie si une colonne existe dans une table.
 *
 * @param PDO $pdo
 * @param string $table
 * @param string $colonne
 * @return bool
 */
function colonne_existe(PDO $pdo, string $table, string $colonne): bool {
    static $cache = [];
    $k = $table . '.' . $colonne;
    if (isset($cache[$k])) return $cache[$k];
    try {
        $stmt = $pdo->prepare("
            SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = ?
              AND COLUMN_NAME = ?
        ");
        $stmt->execute([$table, $colonne]);
        $cache[$k] = ((int)$stmt->fetchColumn() > 0);
    } catch (PDOException $e) {
        $cache[$k] = false;
    }
    return $cache[$k];
}

/**
 * Vérifie si une table existe.
 *
 * @param PDO $pdo
 * @param string $table
 * @return bool
 */
function table_existe(PDO $pdo, string $table): bool {
    static $cache = [];
    if (isset($cache[$table])) return $cache[$table];
    try {
        $stmt = $pdo->prepare("
            SELECT COUNT(*) FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
        ");
        $stmt->execute([$table]);
        $cache[$table] = ((int)$stmt->fetchColumn() > 0);
    } catch (PDOException $e) {
        $cache[$table] = false;
    }
    return $cache[$table];
}

/**
 * Retourne la 1ère colonne qui existe parmi une liste de candidats.
 *
 * @param PDO $pdo
 * @param string $table
 * @param array<int,string> $candidats
 * @return string|null
 */
function premiere_colonne(PDO $pdo, string $table, array $candidats): ?string {
    foreach ($candidats as $c) {
        if (colonne_existe($pdo, $table, $c)) return $c;
    }
    return null;
}

// ===== DÉTECTION DE TOUTES LES COLONNES OPTIONNELLES =====
$detected = [
    'types_frais' => [
        'id_annee' => colonne_existe($pdo, 'types_frais', 'id_annee'),
    ],
    'inscriptions' => [
        'col_montant' => premiere_colonne($pdo, 'inscriptions', ['montant_net', 'montant_total', 'montant', 'montant_inscription']),
        'col_statut'  => premiere_colonne($pdo, 'inscriptions', ['statut', 'etat']),
        'col_annee'   => premiere_colonne($pdo, 'inscriptions', ['id_annee', 'annee_scolaire_id']),
        'col_type'    => premiere_colonne($pdo, 'inscriptions', ['id_type_frais', 'type_frais_id', 'id_frais']),
    ],
    'paiements' => [
        'col_montant'  => premiere_colonne($pdo, 'paiements', ['montant_paye', 'montant', 'montant_paie']),
        'col_statut'   => premiere_colonne($pdo, 'paiements', ['statut', 'etat']),
        'col_date'     => premiere_colonne($pdo, 'paiements', ['date_paiement', 'date_paie', 'created_at']),
        'col_type'     => premiere_colonne($pdo, 'paiements', ['id_type_frais', 'type_frais_id', 'id_frais']),
        'col_caisse'   => premiere_colonne($pdo, 'paiements', ['id_caisse', 'caisse_id']),
        'col_mode'     => premiere_colonne($pdo, 'paiements', ['mode_paiement', 'mode', 'moyen_paiement']),
        'col_motif'    => premiere_colonne($pdo, 'paiements', ['motif', 'description', 'libelle']),
        'col_recu'     => premiere_colonne($pdo, 'paiements', ['numero_recu', 'num_recu', 'reference']),
    ],
    'eleves' => [
        'col_parent' => premiere_colonne($pdo, 'eleves', ['id_parent', 'id_tuteur', 'parent_id', 'tuteur_id']),
        'col_statut' => premiere_colonne($pdo, 'eleves', ['statut', 'etat']),
        'col_classe' => premiere_colonne($pdo, 'eleves', ['id_classe', 'classe_id']),
    ],
    'caisses' => [
        'col_nom' => premiere_colonne($pdo, 'caisses', ['nom', 'libelle', 'designation']),
    ],
    'parents_tuteurs' => [
        'col_nom'       => premiere_colonne($pdo, 'parents_tuteurs', ['nom']),
        'col_prenom'    => premiere_colonne($pdo, 'parents_tuteurs', ['prenom']),
        'col_telephone' => premiere_colonne($pdo, 'parents_tuteurs', ['telephone', 'tel', 'phone']),
        'col_email'     => premiere_colonne($pdo, 'parents_tuteurs', ['email', 'mail']),
    ],
];

// Raccourcis pratiques
$insc_col_montant  = $detected['inscriptions']['col_montant'];
$insc_col_statut   = $detected['inscriptions']['col_statut'];
$insc_col_type     = $detected['inscriptions']['col_type'];
$paie_col_montant  = $detected['paiements']['col_montant'];
$paie_col_statut   = $detected['paiements']['col_statut'];
$paie_col_date     = $detected['paiements']['col_date'];
$paie_col_type     = $detected['paiements']['col_type'];
$paie_col_caisse   = $detected['paiements']['col_caisse'];
$paie_col_mode     = $detected['paiements']['col_mode'];
$paie_col_motif    = $detected['paiements']['col_motif'];
$paie_col_recu     = $detected['paiements']['col_recu'];
$eleve_col_parent  = $detected['eleves']['col_parent'];
$eleve_col_statut  = $detected['eleves']['col_statut'];
$eleve_col_classe  = $detected['eleves']['col_classe'];
$caisse_col_nom    = $detected['caisses']['col_nom'];

$tf_has_annee = $detected['types_frais']['id_annee'];

// Jointures conditionnelles pour types_frais / années
$tf_annee_join   = $tf_has_annee ? "LEFT JOIN annees_scolaires a ON a.id_annee = tf.id_annee" : "";
$tf_annee_select = $tf_has_annee ? "a.libelle AS annee_libelle" : "NULL AS annee_libelle";

// Fragment de validation paiement (statut)
$paie_statut_valide_sql = $paie_col_statut ? "p.`$paie_col_statut` = 'valide'" : "1=1";
$insc_statut_actif_sql  = $insc_col_statut  ? "i.`$insc_col_statut` != 'annule'" : "1=1";

// ===== ÉLÈVE SÉLECTIONNÉ =====
$eleve_id = (int)($_GET['eleve'] ?? 0);
$eleve    = null;

if ($eleve_id > 0) {
    $c_parent = $eleve_col_parent ? "e.`$eleve_col_parent` AS id_parent" : "NULL AS id_parent";
    $c_classe = $eleve_col_classe ? "e.`$eleve_col_classe` AS id_classe" : "NULL AS id_classe";
    $c_statut = $eleve_col_statut ? "e.`$eleve_col_statut` AS statut"    : "'ACTIF' AS statut";

    try {
        $stmt = $pdo->prepare("
            SELECT e.*,
                   $c_parent,
                   $c_classe,
                   $c_statut,
                   c.libelle AS classe_libelle,
                   n.libelle AS niveau_libelle
            FROM eleves e
            LEFT JOIN classes c ON c.id_classe = " . ($eleve_col_classe ? "e.`$eleve_col_classe`" : "NULL") . "
            LEFT JOIN niveaux n ON n.id_niveau = c.id_niveau
            WHERE e.id_eleve = ?
            LIMIT 1
        ");
        $stmt->execute([$eleve_id]);
        $eleve = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        try {
            $stmt = $pdo->prepare("SELECT * FROM eleves WHERE id_eleve = ? LIMIT 1");
            $stmt->execute([$eleve_id]);
            $eleve = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException $e2) { $eleve = null; }
    }

    if ($eleve && $eleve_col_parent && table_existe($pdo, 'parents_tuteurs')) {
        try {
            $cn = $detected['parents_tuteurs']['col_nom']       ?: "''";
            $cp = $detected['parents_tuteurs']['col_prenom']    ?: "''";
            $ct = $detected['parents_tuteurs']['col_telephone'] ?: "NULL";
            $ce = $detected['parents_tuteurs']['col_email']     ?: "NULL";
            $stmt = $pdo->prepare("
                SELECT `$cn` AS nom, `$cp` AS prenom, `$ct` AS telephone, `$ce` AS email
                FROM parents_tuteurs
                WHERE id_parent = ?
                LIMIT 1
            ");
            $stmt->execute([$eleve['id_parent']]);
            $parent = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($parent) {
                $eleve['parent_nom']       = $parent['nom'] ?? null;
                $eleve['parent_prenom']    = $parent['prenom'] ?? null;
                $eleve['parent_telephone'] = $parent['telephone'] ?? null;
                $eleve['parent_email']     = $parent['email'] ?? null;
            }
        } catch (PDOException $e) {}
    }
}

// ===== FILTRES =====
$f_type       = (int)($_GET['type_frais'] ?? 0);
$f_date_debut = $_GET['date_debut'] ?? '';
$f_date_fin   = $_GET['date_fin']   ?? '';
$f_mode       = $_GET['mode']       ?? '';
$f_search     = trim($_GET['search'] ?? '');

// ===== LISTES DÉROULANTES =====
$classes_list = $types_frais_list = $annees_list = [];
try { $classes_list = $pdo->query("SELECT id_classe, libelle FROM classes ORDER BY libelle")->fetchAll(); } catch (PDOException $e) {}

try {
    if ($tf_has_annee) {
        $types_frais_list = $pdo->query("
            SELECT tf.id_type_frais, tf.libelle, a.libelle AS annee_libelle
            FROM types_frais tf
            LEFT JOIN annees_scolaires a ON a.id_annee = tf.id_annee
            ORDER BY a.libelle DESC, tf.libelle
        ")->fetchAll();
    } else {
        $types_frais_list = $pdo->query("SELECT id_type_frais, libelle FROM types_frais ORDER BY libelle")->fetchAll();
    }
} catch (PDOException $e) {}

try { $annees_list = $pdo->query("SELECT id_annee, libelle, active FROM annees_scolaires ORDER BY id_annee DESC")->fetchAll(); } catch (PDOException $e) {}

// ===== LISTE DES ÉLÈVES =====
$eleves_liste = [];
if (!$eleve) {
    $sub_du = "0";
    if ($insc_col_montant) {
        $sub_du = "COALESCE((SELECT SUM(i.`$insc_col_montant`)
                             FROM inscriptions i
                             WHERE i.id_eleve = e.id_eleve AND $insc_statut_actif_sql), 0)";
    }
    $sub_paye = "0";
    if ($paie_col_montant) {
        $sub_paye = "COALESCE((SELECT SUM(p.`$paie_col_montant`)
                               FROM paiements p
                               WHERE p.id_eleve = e.id_eleve AND $paie_statut_valide_sql), 0)";
    }

    $where_statut = $eleve_col_statut ? "AND e.`$eleve_col_statut` = 'ACTIF'" : "";

    $sql = "
        SELECT e.id_eleve, e.nom, e.prenom, e.matricule,
               " . (colonne_existe($pdo, 'eleves', 'photo') ? "e.photo," : "NULL AS photo,") . "
               c.libelle AS classe_libelle,
               $sub_du   AS total_du,
               $sub_paye AS total_paye
        FROM eleves e
        LEFT JOIN classes c ON c.id_classe = " . ($eleve_col_classe ? "e.`$eleve_col_classe`" : "NULL") . "
        WHERE 1=1 $where_statut
    ";
    $params = [];
    if ($f_search !== '') {
        $sql .= " AND (e.nom LIKE ? OR e.prenom LIKE ? OR e.matricule LIKE ?)";
        $params[] = "%$f_search%";
        $params[] = "%$f_search%";
        $params[] = "%$f_search%";
    }
    $sql .= " ORDER BY e.nom, e.prenom";
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $eleves_liste = $stmt->fetchAll();
    } catch (PDOException $e) {
        $eleves_liste = [];
    }
}

// ===== VARIABLES DÉTAIL =====
$paiements        = [];
$total_paye_eleve = 0;
$total_du_eleve   = 0;
$solde_eleve      = 0;
$nb_paiements     = 0;
$dernier_paiement = null;
$total_filtre     = 0;
$groupes          = [];
$famille_eleves   = [];
$famille_ids      = [];
$has_famille      = false;
$vue              = 'eleve';
$cols_famille     = false;

if ($eleve) {

    // --- 1. Famille ---
    if ($eleve_col_parent && !empty($eleve['id_parent'])) {
        try {
            $stmt = $pdo->prepare("
                SELECT id_eleve, nom, prenom, matricule
                FROM eleves
                WHERE `$eleve_col_parent` = ? " .
                ($eleve_col_statut ? "AND `$eleve_col_statut` = 'ACTIF'" : "") . "
                ORDER BY nom, prenom
            ");
            $stmt->execute([$eleve['id_parent']]);
            $famille_eleves = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {}
    }
    $famille_ids = !empty($famille_eleves) ? array_column($famille_eleves, 'id_eleve') : [];
    if (!in_array($eleve_id, $famille_ids)) {
        $famille_ids[] = $eleve_id;
    }
    $has_famille = count($famille_ids) > 1;

    // --- 2. Vue élève / famille ---
    $vue = $_GET['vue'] ?? 'eleve';
    if ($vue === 'famille' && !$has_famille) $vue = 'eleve';
    $ids_cible    = ($vue === 'famille') ? $famille_ids : [$eleve_id];
    $placeholders = implode(',', array_fill(0, count($ids_cible), '?'));
    $cols_famille = ($vue === 'famille' && $has_famille);

    // --- 3. Total dû ---
    if ($insc_col_montant) {
        try {
            $stmt = $pdo->prepare("
                SELECT COALESCE(SUM(`$insc_col_montant`), 0)
                FROM inscriptions
                WHERE id_eleve IN ($placeholders) AND $insc_statut_actif_sql
            ");
            $stmt->execute($ids_cible);
            $total_du_eleve = (float)$stmt->fetchColumn();
        } catch (PDOException $e) {}
    }

    // --- 4. Total payé ---
    if ($paie_col_montant) {
        try {
            $stmt = $pdo->prepare("
                SELECT COALESCE(SUM(`$paie_col_montant`), 0)
                FROM paiements
                WHERE id_eleve IN ($placeholders) AND $paie_statut_valide_sql
            ");
            $stmt->execute($ids_cible);
            $total_paye_eleve = (float)$stmt->fetchColumn();
        } catch (PDOException $e) {}
    }
    $solde_eleve = $total_du_eleve - $total_paye_eleve;

    // --- 5. Paiements (avec filtres) ---
    if ($paie_col_montant) {
        $p_montant = "p.`$paie_col_montant` AS montant_paye";
        $p_date    = $paie_col_date    ? "p.`$paie_col_date`    AS date_paiement" : "NULL AS date_paiement";
        $p_statut  = $paie_col_statut  ? "p.`$paie_col_statut`  AS statut"        : "'valide' AS statut";
        $p_mode    = $paie_col_mode    ? "p.`$paie_col_mode`    AS mode_paiement" : "NULL AS mode_paiement";
        $p_motif   = $paie_col_motif   ? "p.`$paie_col_motif`   AS motif"         : "NULL AS motif";
        $p_recu    = $paie_col_recu    ? "p.`$paie_col_recu`    AS numero_recu"   : "NULL AS numero_recu";
        $p_type_fk = $paie_col_type    ? "p.`$paie_col_type`    AS id_type_frais" : "NULL AS id_type_frais";

        $join_tf = $paie_col_type
            ? "LEFT JOIN types_frais tf ON tf.id_type_frais = p.`$paie_col_type`"
            : "LEFT JOIN types_frais tf ON 1=0";
        $join_caisse = ($paie_col_caisse && $caisse_col_nom)
            ? "LEFT JOIN caisses c ON c.id_caisse = p.`$paie_col_caisse`"
            : "LEFT JOIN caisses c ON 1=0";
        $caisse_select = ($paie_col_caisse && $caisse_col_nom)
            ? "c.`$caisse_col_nom` AS caisse_nom"
            : "NULL AS caisse_nom";

        $sql = "
            SELECT p.*,
                   $p_montant, $p_date, $p_statut, $p_mode, $p_motif, $p_recu, $p_type_fk,
                   tf.libelle AS type_frais_libelle,
                   {$tf_annee_select},
                   $caisse_select,
                   e.nom       AS eleve_nom,
                   e.prenom    AS eleve_prenom,
                   e.matricule AS eleve_matricule
            FROM paiements p
            $join_tf
            {$tf_annee_join}
            $join_caisse
            LEFT JOIN eleves e ON e.id_eleve = p.id_eleve
            WHERE p.id_eleve IN ($placeholders)
        ";
        $params = $ids_cible;

        if ($f_type > 0 && $paie_col_type) {
            $sql .= " AND p.`$paie_col_type` = ?";
            $params[] = $f_type;
        }
        if ($f_date_debut !== '' && $paie_col_date) {
            $sql .= " AND DATE(p.`$paie_col_date`) >= ?";
            $params[] = $f_date_debut;
        }
        if ($f_date_fin !== '' && $paie_col_date) {
            $sql .= " AND DATE(p.`$paie_col_date`) <= ?";
            $params[] = $f_date_fin;
        }
        if ($f_mode !== '' && $paie_col_mode) {
            $sql .= " AND p.`$paie_col_mode` = ?";
            $params[] = $f_mode;
        }

        $ordre = $paie_col_date
            ? "ORDER BY tf.libelle ASC, p.`$paie_col_date` DESC"
            : "ORDER BY tf.libelle ASC, p.id_paiement DESC";
        $sql .= " $ordre";

        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $paiements = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            $paiements = [];
        }
    }

    $nb_paiements = count($paiements);
    if ($nb_paiements > 0) {
        $dernier_paiement = $paiements[0];
    }

    // --- 6. Groupement par type de frais ---
    foreach ($paiements as $p) {
        $key = (int)($p['id_type_frais'] ?? 0);
        if (!isset($groupes[$key])) {
            $groupes[$key] = [
                'id_type_frais' => $key,
                'libelle'       => $p['type_frais_libelle'] ?? 'Non défini',
                'annee_libelle' => $p['annee_libelle']      ?? '',
                'total_du'      => 0,
                'total_paye'    => 0,
                'paiements'     => [],
            ];
        }
        $groupes[$key]['paiements'][] = $p;
        if (($p['statut'] ?? '') === 'valide') {
            $groupes[$key]['total_paye'] += (float)$p['montant_paye'];
        }
    }

    // --- 7. Ajout des dus via inscriptions ---
    if ($insc_col_montant) {
        try {
            $sql_du = "
                SELECT " . ($insc_col_type ? "i.`$insc_col_type`" : "0") . " AS id_type_frais,
                       COALESCE(SUM(i.`$insc_col_montant`), 0) AS total_du
                FROM inscriptions i
                WHERE i.id_eleve IN ($placeholders) AND $insc_statut_actif_sql
            ";
            $params_du = $ids_cible;

            if ($f_type > 0 && $insc_col_type) {
                $sql_du .= " AND i.`$insc_col_type` = ?";
                $params_du[] = $f_type;
            }
            $sql_du .= $insc_col_type ? " GROUP BY i.`$insc_col_type`" : "";

            $stmt = $pdo->prepare($sql_du);
            $stmt->execute($params_du);

            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $key = (int)($row['id_type_frais'] ?? 0);
                $du  = (float)$row['total_du'];

                if (!isset($groupes[$key])) {
                    $libelle   = 'Frais non spécifiés';
                    $annee_lib = '';
                    if ($key > 0) {
                        try {
                            if ($tf_has_annee) {
                                $s = $pdo->prepare("
                                    SELECT tf.libelle, a.libelle AS annee_libelle
                                    FROM types_frais tf
                                    LEFT JOIN annees_scolaires a ON a.id_annee = tf.id_annee
                                    WHERE tf.id_type_frais = ?
                                ");
                            } else {
                                $s = $pdo->prepare("
                                    SELECT tf.libelle, NULL AS annee_libelle
                                    FROM types_frais tf
                                    WHERE tf.id_type_frais = ?
                                ");
                            }
                            $s->execute([$key]);
                            $tfInfo = $s->fetch(PDO::FETCH_ASSOC);
                            if ($tfInfo) {
                                $libelle   = $tfInfo['libelle'] ?? 'Sans nom';
                                $annee_lib = $tfInfo['annee_libelle'] ?? '';
                            }
                        } catch (PDOException $e) {}
                    }
                    $groupes[$key] = [
                        'id_type_frais' => $key,
                        'libelle'       => $libelle,
                        'annee_libelle' => $annee_lib,
                        'total_du'      => 0,
                        'total_paye'    => 0,
                        'paiements'     => [],
                    ];
                }
                $groupes[$key]['total_du'] += $du;
            }
        } catch (PDOException $e) {}
    }

    // --- 8. Tri alphabétique ---
    uasort($groupes, function ($a, $b) {
        return strcmp($a['libelle'], $b['libelle']);
    });

    // --- 9. Total filtré ---
    foreach ($groupes as $g) {
        $total_filtre += $g['total_paye'];
    }
}

// ===== STATISTIQUES GLOBALES =====
$stats_globales = ['total_paiements' => 0, 'montant_total' => 0, 'aujourd_hui' => 0, 'ce_mois' => 0];
if ($paie_col_montant) {
    try {
        $m  = "`$paie_col_montant`";
        $s  = $paie_col_statut ? "WHERE `$paie_col_statut` = 'valide'" : "";
        $d  = $paie_col_date;
        $stats_globales['total_paiements'] = (int)$pdo->query("SELECT COUNT(*) FROM paiements $s")->fetchColumn();
        $stats_globales['montant_total']   = (float)$pdo->query("SELECT COALESCE(SUM($m), 0) FROM paiements $s")->fetchColumn();
        if ($d) {
            $stats_globales['aujourd_hui'] = (float)$pdo->query("SELECT COALESCE(SUM($m), 0) FROM paiements $s " . ($s ? "AND" : "WHERE") . " DATE(`$d`) = CURDATE()")->fetchColumn();
            $stats_globales['ce_mois']     = (float)$pdo->query("SELECT COALESCE(SUM($m), 0) FROM paiements $s " . ($s ? "AND" : "WHERE") . " MONTH(`$d`) = MONTH(CURDATE()) AND YEAR(`$d`) = YEAR(CURDATE())")->fetchColumn();
        }
    } catch (PDOException $e) {}
}

// ===== EXPORT CSV =====
if (isset($_GET['export']) && $_GET['export'] === 'csv' && $eleve) {
    $filename = 'historique_paiements_' . ($eleve['matricule'] ?? 'eleve');
    if ($vue === 'famille') $filename .= '_famille';
    $filename .= '_' . date('Y-m-d') . '.csv';

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=' . $filename);

    $output = fopen('php://output', 'w');
    fwrite($output, "\xEF\xBB\xBF");

    $headers = ['Type de frais', 'Année', 'N° Reçu', 'Date'];
    if ($cols_famille) $headers[] = 'Élève';
    $headers = array_merge($headers, ['Montant payé', 'Mode', 'Caisse', 'Statut', 'Motif']);
    fputcsv($output, $headers);

    foreach ($groupes as $g) {
        if (empty($g['paiements'])) {
            $row = [$g['libelle'], $g['annee_libelle'] ?: '-', '-', '-'];
            if ($cols_famille) $row[] = '-';
            $row = array_merge($row, [0, '-', '-', 'IMPAYE', '-']);
            fputcsv($output, $row);
            continue;
        }
        foreach ($g['paiements'] as $p) {
            $row = [
                $g['libelle'],
                $g['annee_libelle'] ?: '-',
                $p['numero_recu']   ?? '-',
                $p['date_paiement'] ?? '-',
            ];
            if ($cols_famille) {
                $row[] = trim(($p['eleve_nom'] ?? '') . ' ' . ($p['eleve_prenom'] ?? ''));
            }
            $row = array_merge($row, [
                $p['montant_paye']  ?? 0,
                $p['mode_paiement'] ?? '-',
                $p['caisse_nom']    ?? '-',
                $p['statut']        ?? '-',
                $p['motif']         ?? '-',
            ]);
            fputcsv($output, $row);
        }
    }
    fclose($output);
    exit;
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Historique des paiements - CSHA</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        .fw-black { font-weight: 900 !important; }
        .min-w-0  { min-width: 0 !important; }
        @media (min-width: 992px) { main { margin-left: 260px !important; } }
        body { font-family: 'Inter', sans-serif; background: #F1F5F9; color: #1e293b; }

        .badge-statut-b {
            display: inline-flex; align-items: center; gap: 5px;
            padding: 5px 12px; border-radius: 50rem;
            font-size: 0.72rem; font-weight: 700; text-transform: uppercase;
            white-space: nowrap;
        }
        .badge-statut-b.valide     { background: #DCFCE7; color: #166534; }
        .badge-statut-b.annule     { background: #FEE2E2; color: #991B1B; }
        .badge-statut-b.en_attente { background: #FEF3C7; color: #92400E; }
        .badge-statut-b.a_jour     { background: #DCFCE7; color: #166534; }
        .badge-statut-b.retard     { background: #FEE2E2; color: #991B1B; }

        .badge-classe-b { display: inline-block; padding: 4px 12px; border-radius: 50rem; font-size: 0.7rem; font-weight: 700; background: #FEF3C7; color: #92400E; }
        .badge-mode-b   { display: inline-block; padding: 4px 12px; border-radius: 50rem; font-size: 0.7rem; font-weight: 700; background: #DBEAFE; color: #1E40AF; }
        .badge-annee-b  { display: inline-block; padding: 4px 12px; border-radius: 50rem; font-size: 0.7rem; font-weight: 700; background: #DBEAFE; color: #1E40AF; }
        .badge-solde-b  { display: inline-block; padding: 4px 12px; border-radius: 50rem; font-size: 0.7rem; font-weight: 700; background: #DCFCE7; color: #166534; }
        .badge-impaye-b { display: inline-block; padding: 4px 12px; border-radius: 50rem; font-size: 0.7rem; font-weight: 700; background: #FEE2E2; color: #991B1B; }

        .recu-numero-b { font-family: monospace; font-size: 0.78rem; color: #1E3A8A; font-weight: 600; }
        .montant-b { font-weight: 800; color: #166534; }

        .eleve-hero {
            background: linear-gradient(135deg, #0A2540 0%, #1E3A8A 100%);
            color: white; border-radius: 1rem; padding: 1.5rem;
            box-shadow: 0 8px 25px rgba(10, 37, 64, 0.2);
        }
        .eleve-hero .photo {
            width: 90px; height: 90px; border-radius: 50%; object-fit: cover;
            border: 3px solid #D4AF37; background: white;
        }
        .eleve-hero .photo-placeholder {
            width: 90px; height: 90px; border-radius: 50%;
            background: rgba(255,255,255,0.15);
            display: flex; align-items: center; justify-content: center;
            font-size: 2rem; font-weight: 700; border: 3px solid #D4AF37;
            color: white;
        }
        .eleve-hero .meta span {
            display: inline-flex; align-items: center; gap: 6px;
            font-size: 0.82rem; opacity: 0.92;
        }
        .eleve-hero .meta i { color: #D4AF37; }

        .photo-mini { width: 36px; height: 36px; border-radius: 50%; object-fit: cover; border: 2px solid #E2E8F0; }
        .photo-mini-placeholder { width: 36px; height: 36px; border-radius: 50%; background: #E2E8F0; color: #64748B; display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 0.85rem; }

        .debug-panel {
            background: #1E293B; color: #E2E8F0; padding: 16px 20px;
            border-radius: 1rem; font-family: monospace; font-size: 0.75rem;
            overflow: auto; max-height: 300px;
        }
        .debug-panel h3 { color: #FACC15; font-size: 0.8rem; margin-bottom: 10px; }
        .debug-panel .row { display: flex; gap: 10px; padding: 3px 0; border-bottom: 1px solid #334155; }
        .debug-panel .row .key { color: #60A5FA; min-width: 220px; }
        .debug-panel .row .val { color: #4ADE80; }
        .debug-panel .row .val.no { color: #F87171; }

        .progress-bar-custom {
            height: 24px; background: #E2E8F0; border-radius: 20px; overflow: hidden; position: relative;
        }
        .progress-fill {
            height: 100%; background: linear-gradient(90deg, #22C55E, #16A34A);
            display: flex; align-items: center; justify-content: center;
            color: white; font-weight: 700; font-size: 0.75rem; border-radius: 20px;
            transition: width .6s ease;
        }
        .progress-fill.retard { background: linear-gradient(90deg, #EF4444, #DC2626); }

        .type-frais-header {
            display: flex; justify-content: space-between; align-items: center;
            padding: 15px 20px; flex-wrap: wrap; gap: 12px;
            background: linear-gradient(135deg, #F8FAFC 0%, #EEF2F7 100%);
            border-bottom: 2px solid #60A5FA;
        }
        .tot-item { display: flex; flex-direction: column; gap: 2px; }
        .tot-label { font-size: 0.62rem; text-transform: uppercase; color: #64748B; font-weight: 700; letter-spacing: 0.5px; }
        .tot-value { font-size: 0.9rem; font-weight: 800; color: #0A2540; }
        .tot-value.success { color: #166534; }
        .tot-value.danger  { color: #991B1B; }

        .actions-cell-b a {
            width: 34px; height: 34px; border-radius: 50%; display: inline-flex;
            align-items: center; justify-content: center;
            color: white; text-decoration: none; font-size: 0.85rem;
            transition: all .2s; border: none;
        }
        .actions-cell-b a:hover { transform: scale(1.1); }

        @media print {
            .sidebar, .topbar-actions, .search-bar-b, .mobile-menu-btn, .vue-toggle-b,
            .logout-btn, .actions-cell-b, .btn, .btn-back-b, .debug-panel { display: none !important; }
            main { margin-left: 0 !important; padding: 15px !important; }
            .card { box-shadow: none !important; border: 1px solid #ddd !important; page-break-inside: avoid; }
            th { background: #0A2540 !important; color: white !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            .eleve-hero { background: #0A2540 !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        }
    </style>
</head>
<body>

<div class="d-flex" style="min-height: 100vh;">

    <!-- SIDEBAR MOBILE -->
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
                <a href="admin_liste_eleves.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-users" style="width: 20px; text-align: center;"></i> Élèves</a>
                <a href="admin_inscriptions.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-clipboard-list" style="width: 20px; text-align: center;"></i> Inscriptions</a>
                <a href="admin_paiements.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-money-bill-wave" style="width: 20px; text-align: center;"></i> Paiements</a>
                <a href="historique_paiements.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-history" style="width: 20px; text-align: center;"></i> Historique</a>
                <a href="admin_parents.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-user-friends" style="width: 20px; text-align: center;"></i> Parents</a>

                <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mt-4 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
            </div>
        </div>
    </div>

    <!-- SIDEBAR DESKTOP -->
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
            <a href="<?= htmlspecialchars($dashboard_url) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
            <a href="admin_liste_eleves.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-users" style="width: 20px; text-align: center;"></i> Élèves</a>
            <a href="admin_inscriptions.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-clipboard-list" style="width: 20px; text-align: center;"></i> Inscriptions</a>
            <a href="admin_paiements.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-money-bill-wave" style="width: 20px; text-align: center;"></i> Paiements</a>
            <a href="historique_paiements.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-history" style="width: 20px; text-align: center;"></i> Historique</a>
            <a href="admin_parents.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-user-friends" style="width: 20px; text-align: center;"></i> Parents</a>
        </nav>

        <div class="p-3 border-top border-white border-opacity-10">
            <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
        </div>
    </aside>

    <!-- CONTENU PRINCIPAL -->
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
                            <i class="fas fa-history me-2" style="color: #D4AF37;"></i>
                            Historique des paiements
                            <span class="badge rounded-pill ms-2" style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; font-size: 0.65rem; padding: 5px 12px;"><?= htmlspecialchars($role_nom ?: 'Administrateur') ?></span>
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

            <!-- DEBUG -->
            <?php if (isset($_GET['debug']) && $_GET['debug'] == 1): ?>
                <div class="debug-panel mb-4">
                    <h3>🔍 Mode debug — colonnes détectées dans la base</h3>
                    <div class="row"><span class="key">types_frais.id_annee :</span><span class="val <?= $tf_has_annee ? '' : 'no' ?>"><?= $tf_has_annee ? '✅ OUI' : '❌ NON' ?></span></div>
                    <div class="row"><span class="key">inscriptions.montant :</span><span class="val <?= $insc_col_montant ? '' : 'no' ?>"><?= $insc_col_montant ? "✅ '$insc_col_montant'" : '❌ AUCUNE' ?></span></div>
                    <div class="row"><span class="key">inscriptions.statut :</span><span class="val <?= $insc_col_statut ? '' : 'no' ?>"><?= $insc_col_statut ? "✅ '$insc_col_statut'" : '❌ AUCUNE' ?></span></div>
                    <div class="row"><span class="key">inscriptions.id_type_frais :</span><span class="val <?= $insc_col_type ? '' : 'no' ?>"><?= $insc_col_type ? "✅ '$insc_col_type'" : '❌ AUCUNE' ?></span></div>
                    <div class="row"><span class="key">paiements.montant :</span><span class="val <?= $paie_col_montant ? '' : 'no' ?>"><?= $paie_col_montant ? "✅ '$paie_col_montant'" : '❌ AUCUNE' ?></span></div>
                    <div class="row"><span class="key">paiements.statut :</span><span class="val <?= $paie_col_statut ? '' : 'no' ?>"><?= $paie_col_statut ? "✅ '$paie_col_statut'" : '❌ AUCUNE' ?></span></div>
                    <div class="row"><span class="key">paiements.date :</span><span class="val <?= $paie_col_date ? '' : 'no' ?>"><?= $paie_col_date ? "✅ '$paie_col_date'" : '❌ AUCUNE' ?></span></div>
                    <div class="row"><span class="key">paiements.id_type_frais :</span><span class="val <?= $paie_col_type ? '' : 'no' ?>"><?= $paie_col_type ? "✅ '$paie_col_type'" : '❌ AUCUNE' ?></span></div>
                    <div class="row"><span class="key">paiements.id_caisse :</span><span class="val <?= $paie_col_caisse ? '' : 'no' ?>"><?= $paie_col_caisse ? "✅ '$paie_col_caisse'" : '❌ AUCUNE' ?></span></div>
                    <div class="row"><span class="key">paiements.mode :</span><span class="val <?= $paie_col_mode ? '' : 'no' ?>"><?= $paie_col_mode ? "✅ '$paie_col_mode'" : '❌ AUCUNE' ?></span></div>
                    <div class="row"><span class="key">paiements.numero_recu :</span><span class="val <?= $paie_col_recu ? '' : 'no' ?>"><?= $paie_col_recu ? "✅ '$paie_col_recu'" : '❌ AUCUNE' ?></span></div>
                    <div class="row"><span class="key">eleves.id_parent :</span><span class="val <?= $eleve_col_parent ? '' : 'no' ?>"><?= $eleve_col_parent ? "✅ '$eleve_col_parent'" : '❌ AUCUNE' ?></span></div>
                    <div class="row"><span class="key">eleves.id_classe :</span><span class="val <?= $eleve_col_classe ? '' : 'no' ?>"><?= $eleve_col_classe ? "✅ '$eleve_col_classe'" : '❌ AUCUNE' ?></span></div>
                    <div class="row"><span class="key">eleves.statut :</span><span class="val <?= $eleve_col_statut ? '' : 'no' ?>"><?= $eleve_col_statut ? "✅ '$eleve_col_statut'" : '❌ AUCUNE' ?></span></div>
                    <div class="row"><span class="key">caisses.nom :</span><span class="val <?= $caisse_col_nom ? '' : 'no' ?>"><?= $caisse_col_nom ? "✅ '$caisse_col_nom'" : '❌ AUCUNE' ?></span></div>
                </div>
            <?php endif; ?>

            <?php if (!$eleve): ?>

                <!-- ===== VUE 1 : LISTE DES ÉLÈVES ===== -->
                <div class="row g-3 mb-4">
                    <div class="col-6 col-lg-3">
                        <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #0A2540 !important;">
                            <div class="d-flex justify-content-center mb-2">
                                <div class="d-flex align-items-center justify-content-center rounded-3"
                                     style="width: 48px; height: 48px; background: rgba(10, 37, 64, 0.1); color: #0A2540; font-size: 1.3rem;">
                                    <i class="fas fa-receipt"></i>
                                </div>
                            </div>
                            <div class="fw-black" style="font-size: 1.5rem; color: #0A2540;"><?= number_format($stats_globales['total_paiements'], 0, ',', ' ') ?></div>
                            <div class="small text-secondary fw-semibold">Total paiements</div>
                            <div class="text-secondary" style="font-size: 0.68rem;">Transactions enregistrées</div>
                        </div>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #10B981 !important;">
                            <div class="d-flex justify-content-center mb-2">
                                <div class="d-flex align-items-center justify-content-center rounded-3"
                                     style="width: 48px; height: 48px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.3rem;">
                                    <i class="fas fa-coins"></i>
                                </div>
                            </div>
                            <div class="fw-black" style="font-size: 1.1rem; color: #059669;"><?= fmt($stats_globales['montant_total']) ?></div>
                            <div class="small text-secondary fw-semibold">Montant total</div>
                            <div class="text-secondary" style="font-size: 0.68rem;">Tous paiements validés</div>
                        </div>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #F59E0B !important;">
                            <div class="d-flex justify-content-center mb-2">
                                <div class="d-flex align-items-center justify-content-center rounded-3"
                                     style="width: 48px; height: 48px; background: rgba(245, 158, 11, 0.12); color: #D97706; font-size: 1.3rem;">
                                    <i class="fas fa-calendar-day"></i>
                                </div>
                            </div>
                            <div class="fw-black" style="font-size: 1.1rem; color: #D97706;"><?= fmt($stats_globales['aujourd_hui']) ?></div>
                            <div class="small text-secondary fw-semibold">Aujourd'hui</div>
                            <div class="text-secondary" style="font-size: 0.68rem;"><?= date('d/m/Y') ?></div>
                        </div>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #8B5CF6 !important;">
                            <div class="d-flex justify-content-center mb-2">
                                <div class="d-flex align-items-center justify-content-center rounded-3"
                                     style="width: 48px; height: 48px; background: rgba(139, 92, 246, 0.12); color: #7C3AED; font-size: 1.3rem;">
                                    <i class="fas fa-calendar-alt"></i>
                                </div>
                            </div>
                            <div class="fw-black" style="font-size: 1.1rem; color: #7C3AED;"><?= fmt($stats_globales['ce_mois']) ?></div>
                            <div class="small text-secondary fw-semibold">Ce mois</div>
                            <div class="text-secondary" style="font-size: 0.68rem;"><?= date('F Y') ?></div>
                        </div>
                    </div>
                </div>

                <div class="card border-0 rounded-4 shadow-sm mb-4 search-bar-b">
                    <div class="card-body p-4">
                        <form method="GET" action="historique_paiements.php" class="row g-3 align-items-end">
                            <div class="col-md-8">
                                <label class="form-label fw-semibold small"><i class="fas fa-search me-1" style="color: #D4AF37;"></i> Rechercher un élève</label>
                                <input type="text" name="search" class="form-control rounded-3" value="<?= htmlspecialchars($f_search) ?>"
                                       placeholder="Nom, prénom ou matricule...">
                            </div>
                            <div class="col-md-4 d-flex gap-2">
                                <button type="submit" class="btn rounded-pill fw-semibold flex-grow-1"
                                        style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none;">
                                    <i class="fas fa-search me-1"></i> Rechercher
                                </button>
                                <?php if ($f_search !== ''): ?>
                                    <a href="historique_paiements.php" class="btn rounded-pill fw-semibold"
                                       style="background: #94a3b8; color: white; border: none;">
                                        <i class="fas fa-times"></i>
                                    </a>
                                <?php endif; ?>
                            </div>
                        </form>
                    </div>
                </div>

                <div class="card border-0 rounded-4 shadow-sm">
                    <div class="card-body p-4">
                        <?php if (empty($eleves_liste)): ?>
                            <div class="text-center py-5 text-secondary">
                                <i class="fas fa-user-slash" style="font-size: 3rem; color: #CBD5E1;"></i>
                                <h6 class="mt-3 fw-bold" style="color: #0A2540;">Aucun élève trouvé</h6>
                                <p class="small mb-0">Vérifie la table <code>eleves</code>, ou <a href="?debug=1">active le mode debug</a>.</p>
                            </div>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="table table-hover align-middle mb-0">
                                    <thead>
                                        <tr>
                                            <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Photo</th>
                                            <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Élève</th>
                                            <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Classe</th>
                                            <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Total dû</th>
                                            <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Total payé</th>
                                            <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Solde</th>
                                            <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Statut</th>
                                            <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($eleves_liste as $e):
                                            $solde = (float)$e['total_du'] - (float)$e['total_paye'];
                                            $en_retard = $solde > 0;
                                        ?>
                                            <tr>
                                                <td>
                                                    <?php if (!empty($e['photo']) && file_exists($e['photo'])): ?>
                                                        <img src="<?= htmlspecialchars($e['photo']) ?>" class="photo-mini" alt="">
                                                    <?php else: ?>
                                                        <div class="photo-mini-placeholder"><?= strtoupper(substr($e['prenom'] ?? 'E', 0, 1)) ?></div>
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <strong style="color: #0A2540;"><?= htmlspecialchars(($e['nom'] ?? '') . ' ' . ($e['prenom'] ?? '')) ?></strong>
                                                    <br><small style="color: #64748B;"><?= htmlspecialchars($e['matricule'] ?? '-') ?></small>
                                                </td>
                                                <td>
                                                    <?php if (!empty($e['classe_libelle'])): ?>
                                                        <span class="badge-classe-b"><?= htmlspecialchars($e['classe_libelle']) ?></span>
                                                    <?php else: ?>
                                                        <span style="color: #64748B;">-</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="text-secondary small"><?= fmt($e['total_du']) ?></td>
                                                <td class="montant-b"><?= fmt($e['total_paye']) ?></td>
                                                <td style="<?= $en_retard ? 'color:#991B1B;font-weight:700;' : 'color:#166534;font-weight:700;' ?>">
                                                    <?= fmt($solde) ?>
                                                </td>
                                                <td>
                                                    <?php if ($en_retard): ?>
                                                        <span class="badge-statut-b retard"><i class="fas fa-exclamation-triangle"></i> En retard</span>
                                                    <?php else: ?>
                                                        <span class="badge-statut-b a_jour"><i class="fas fa-check-circle"></i> À jour</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="text-end">
                                                    <div class="actions-cell-b d-flex gap-1 justify-content-end">
                                                        <a href="historique_paiements.php?eleve=<?= $e['id_eleve'] ?>"
                                                           style="background: #0A2540; color: white;" title="Voir historique">
                                                            <i class="fas fa-history"></i>
                                                        </a>
                                                        <a href="admin_paiements.php?eleve=<?= $e['id_eleve'] ?>"
                                                           style="background: #10B981; color: white;" title="Effectuer un paiement">
                                                            <i class="fas fa-plus-circle"></i>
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

            <?php else: ?>

                <!-- ===== VUE 2 : HISTORIQUE DÉTAILLÉ ===== -->
                <div class="eleve-hero mb-4">
                    <div class="d-flex align-items-center gap-4 flex-wrap">
                        <?php if (!empty($eleve['photo']) && file_exists($eleve['photo'])): ?>
                            <img src="<?= htmlspecialchars($eleve['photo']) ?>" class="photo" alt="">
                        <?php else: ?>
                            <div class="photo-placeholder"><?= strtoupper(substr($eleve['prenom'] ?? 'E', 0, 1)) ?></div>
                        <?php endif; ?>
                        <div class="flex-grow-1 min-w-0">
                            <h2 class="fw-black mb-2" style="font-family: 'Playfair Display', serif;">
                                <?= htmlspecialchars(($eleve['nom'] ?? '') . ' ' . ($eleve['prenom'] ?? '')) ?>
                            </h2>
                            <div class="meta d-flex flex-wrap gap-3">
                                <span><i class="fas fa-id-card"></i> <?= htmlspecialchars($eleve['matricule'] ?? '-') ?></span>
                                <span><i class="fas fa-door-open"></i> <?= htmlspecialchars($eleve['classe_libelle'] ?? '-') ?></span>
                                <span><i class="fas fa-layer-group"></i> <?= htmlspecialchars($eleve['niveau_libelle'] ?? '-') ?></span>
                                <?php if (!empty($eleve['parent_nom'])): ?>
                                    <span><i class="fas fa-user-tie"></i> <?= htmlspecialchars(trim(($eleve['parent_prenom'] ?? '') . ' ' . $eleve['parent_nom'])) ?></span>
                                <?php endif; ?>
                                <?php if (!empty($eleve['parent_telephone'])): ?>
                                    <span><i class="fas fa-phone"></i> <?= htmlspecialchars($eleve['parent_telephone']) ?></span>
                                <?php endif; ?>
                                <?php if ($has_famille): ?>
                                    <span><i class="fas fa-users"></i> Famille de <?= count($famille_ids) ?> élève(s)</span>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div>
                            <a href="historique_paiements.php" class="btn rounded-pill fw-semibold"
                               style="background: rgba(255,255,255,0.15); color: white; border: 1px solid rgba(255,255,255,0.3);">
                                <i class="fas fa-arrow-left me-1"></i> Retour à la liste
                            </a>
                        </div>
                    </div>
                </div>

                <?php if ($has_famille): ?>
                    <div class="d-inline-flex gap-2 mb-4 p-1 rounded-4 vue-toggle-b"
                         style="background: white; box-shadow: 0 2px 10px rgba(10,26,47,0.08); border: 1px solid #E2E8F0;">
                        <a href="?eleve=<?= $eleve_id ?>&vue=eleve"
                           class="btn rounded-3 fw-semibold"
                           style="<?= $vue === 'eleve' ? 'background: #1E3A8A; color: white; box-shadow: 0 2px 8px rgba(30,58,138,.3);' : 'color: #64748B;' ?>">
                            <i class="fas fa-user me-1"></i> Vue élève individuel
                        </a>
                        <a href="?eleve=<?= $eleve_id ?>&vue=famille"
                           class="btn rounded-3 fw-semibold"
                           style="<?= $vue === 'famille' ? 'background: #1E3A8A; color: white; box-shadow: 0 2px 8px rgba(30,58,138,.3);' : 'color: #64748B;' ?>">
                            <i class="fas fa-users me-1"></i> Vue famille
                            <span class="badge rounded-pill ms-1" style="background: #D4AF37; color: #0A2540; font-size: 0.7rem;"><?= count($famille_ids) ?></span>
                        </a>
                    </div>
                <?php endif; ?>

                <div class="row g-3 mb-4">
                    <div class="col-6 col-lg-3">
                        <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #0A2540 !important;">
                            <div class="d-flex justify-content-center mb-2">
                                <div class="d-flex align-items-center justify-content-center rounded-3"
                                     style="width: 48px; height: 48px; background: rgba(10, 37, 64, 0.1); color: #0A2540; font-size: 1.3rem;">
                                    <i class="fas fa-file-invoice"></i>
                                </div>
                            </div>
                            <div class="fw-black" style="font-size: 1.1rem; color: #0A2540;"><?= fmt($total_du_eleve) ?></div>
                            <div class="small text-secondary fw-semibold">Total dû <?= $cols_famille ? '(famille)' : '' ?></div>
                            <div class="text-secondary" style="font-size: 0.68rem;">Inscriptions</div>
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
                            <div class="fw-black" style="font-size: 1.1rem; color: #059669;"><?= fmt($total_paye_eleve) ?></div>
                            <div class="small text-secondary fw-semibold">Total payé</div>
                            <div class="text-secondary" style="font-size: 0.68rem;"><?= $nb_paiements ?> paiement(s)</div>
                        </div>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid <?= $solde_eleve > 0 ? '#EF4444' : '#10B981' ?> !important;">
                            <div class="d-flex justify-content-center mb-2">
                                <div class="d-flex align-items-center justify-content-center rounded-3"
                                     style="width: 48px; height: 48px; background: rgba(239, 68, 68, 0.12); color: #DC2626; font-size: 1.3rem;">
                                    <i class="fas fa-balance-scale"></i>
                                </div>
                            </div>
                            <div class="fw-black" style="font-size: 1.1rem; color: <?= $solde_eleve > 0 ? '#DC2626' : '#059669' ?>;"><?= fmt($solde_eleve) ?></div>
                            <div class="small text-secondary fw-semibold">Solde restant</div>
                            <div class="text-secondary" style="font-size: 0.68rem;"><?= $solde_eleve > 0 ? 'Reste à payer' : 'À jour' ?></div>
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
                            <div class="fw-black" style="font-size: 1rem; color: #D97706;">
                                <?= $dernier_paiement && !empty($dernier_paiement['date_paiement'])
                                    ? date('d/m/Y', strtotime($dernier_paiement['date_paiement']))
                                    : 'Aucun' ?>
                            </div>
                            <div class="small text-secondary fw-semibold">Dernier paiement</div>
                            <div class="text-secondary" style="font-size: 0.68rem;">
                                <?= $dernier_paiement ? fmt($dernier_paiement['montant_paye'] ?? 0) : '-' ?>
                            </div>
                        </div>
                    </div>
                </div>

                <?php $pourcentage = $total_du_eleve > 0 ? min(100, ($total_paye_eleve / $total_du_eleve) * 100) : 0; ?>
                <div class="card border-0 rounded-4 shadow-sm mb-4">
                    <div class="card-body p-4">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <h6 class="fw-bold mb-0" style="color: #0A2540;">
                                <i class="fas fa-tasks me-2" style="color: #D4AF37;"></i>
                                Progression du paiement <?= $cols_famille ? '(famille)' : '' ?>
                            </h6>
                            <span class="fw-black" style="color: #0A2540;"><?= number_format($pourcentage, 1) ?>%</span>
                        </div>
                        <div class="progress-bar-custom">
                            <div class="progress-fill <?= $pourcentage < 100 ? 'retard' : '' ?>" style="width: <?= $pourcentage ?>%;">
                                <?= $pourcentage >= 15 ? number_format($pourcentage, 0) . '%' : '' ?>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="card border-0 rounded-4 shadow-sm mb-4 search-bar-b">
                    <div class="card-body p-4">
                        <h6 class="fw-bold mb-3" style="color: #0A2540;">
                            <i class="fas fa-filter me-2" style="color: #D4AF37;"></i> Filtres
                        </h6>
                        <form method="GET" action="historique_paiements.php" class="row g-3 align-items-end">
                            <input type="hidden" name="eleve" value="<?= $eleve_id ?>">
                            <input type="hidden" name="vue"   value="<?= htmlspecialchars($vue) ?>">
                            <div class="col-md-3">
                                <label class="form-label fw-semibold small"><i class="fas fa-tag me-1" style="color: #D4AF37;"></i> Type de frais</label>
                                <select name="type_frais" class="form-select rounded-3">
                                    <option value="0">Tous</option>
                                    <?php foreach ($types_frais_list as $tf): ?>
                                        <option value="<?= $tf['id_type_frais'] ?>" <?= $f_type == $tf['id_type_frais'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($tf['libelle']) ?><?= !empty($tf['annee_libelle']) ? ' — ' . htmlspecialchars($tf['annee_libelle']) : '' ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label fw-semibold small"><i class="fas fa-credit-card me-1" style="color: #D4AF37;"></i> Mode</label>
                                <select name="mode" class="form-select rounded-3">
                                    <option value="">Tous</option>
                                    <option value="ESPECES"      <?= $f_mode === 'ESPECES'      ? 'selected' : '' ?>>Espèces</option>
                                    <option value="MOBILE_MONEY" <?= $f_mode === 'MOBILE_MONEY' ? 'selected' : '' ?>>Mobile Money</option>
                                    <option value="VIREMENT"     <?= $f_mode === 'VIREMENT'     ? 'selected' : '' ?>>Virement</option>
                                    <option value="CHEQUE"       <?= $f_mode === 'CHEQUE'       ? 'selected' : '' ?>>Chèque</option>
                                </select>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label fw-semibold small"><i class="fas fa-calendar me-1" style="color: #D4AF37;"></i> Du</label>
                                <input type="date" name="date_debut" class="form-control rounded-3" value="<?= htmlspecialchars($f_date_debut) ?>">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label fw-semibold small"><i class="fas fa-calendar me-1" style="color: #D4AF37;"></i> Au</label>
                                <input type="date" name="date_fin" class="form-control rounded-3" value="<?= htmlspecialchars($f_date_fin) ?>">
                            </div>
                            <div class="col-md-3 d-flex gap-2 flex-wrap">
                                <button type="submit" class="btn rounded-pill fw-semibold"
                                        style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none;">
                                    <i class="fas fa-filter me-1"></i> Filtrer
                                </button>
                                <a href="historique_paiements.php?eleve=<?= $eleve_id ?>&vue=<?= htmlspecialchars($vue) ?>" class="btn rounded-pill fw-semibold"
                                   style="background: #94a3b8; color: white; border: none;">
                                    <i class="fas fa-times me-1"></i> Réinitialiser
                                </a>
                            </div>
                            <div class="col-md-12 d-flex gap-2 flex-wrap">
                                <?php
                                $export_params = $_GET;
                                $export_params['eleve']  = $eleve_id;
                                $export_params['vue']    = $vue;
                                $export_params['export'] = 'csv';
                                ?>
                                <a href="historique_paiements.php?<?= htmlspecialchars(http_build_query($export_params)) ?>"
                                   class="btn rounded-pill fw-semibold"
                                   style="background: linear-gradient(135deg, #10B981, #059669); color: white; border: none;">
                                    <i class="fas fa-file-csv me-1"></i> Exporter CSV
                                </a>
                                <button type="button" onclick="window.print()" class="btn rounded-pill fw-semibold"
                                        style="background: white; color: #0A2540; border: 1px solid #E2E8F0;">
                                    <i class="fas fa-print me-1"></i> Imprimer
                                </button>
                            </div>
                        </form>
                    </div>
                </div>

                <?php if (empty($groupes)): ?>
                    <div class="card border-0 rounded-4 shadow-sm">
                        <div class="card-body p-5 text-center text-secondary">
                            <i class="fas fa-receipt" style="font-size: 3rem; color: #CBD5E1;"></i>
                            <h6 class="mt-3 fw-bold" style="color: #0A2540;">Aucun paiement trouvé</h6>
                            <p class="small mb-0">
                                <?= ($f_type || $f_date_debut || $f_date_fin || $f_mode)
                                    ? 'Aucun paiement ne correspond à vos filtres.'
                                    : 'Aucun paiement enregistré pour ' . ($cols_famille ? 'cette famille' : 'cet élève') . '.' ?>
                            </p>
                            <?php if (!$paie_col_montant): ?>
                                <p class="small mt-2" style="color:#991B1B;">
                                    ⚠️ Impossible de trouver la colonne « montant » dans la table <code>paiements</code>.
                                    <a href="?eleve=<?= $eleve_id ?>&debug=1">Voir le mode debug</a>
                                </p>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php else: ?>

                    <?php foreach ($groupes as $g):
                        $solde_g   = $g['total_du'] - $g['total_paye'];
                        $est_solde = ($g['total_du'] > 0 && $solde_g <= 0);
                    ?>
                        <div class="card border-0 rounded-4 shadow-sm mb-4">
                            <div class="type-frais-header rounded-top-4">
                                <div class="d-flex align-items-center gap-2 flex-wrap">
                                    <i class="fas fa-tag" style="color: #D4AF37; font-size: 1.1rem;"></i>
                                    <h6 class="mb-0 fw-bold" style="color: #0A2540;"><?= htmlspecialchars($g['libelle']) ?></h6>
                                    <?php if (!empty($g['annee_libelle'])): ?>
                                        <span class="badge-annee-b"><i class="fas fa-calendar-alt"></i> <?= htmlspecialchars($g['annee_libelle']) ?></span>
                                    <?php endif; ?>
                                    <span class="badge-mode-b"><?= count($g['paiements']) ?> paiement(s)</span>
                                    <?php if ($est_solde): ?>
                                        <span class="badge-solde-b"><i class="fas fa-check-circle"></i> Soldé</span>
                                    <?php elseif ($g['total_du'] > 0 && $solde_g > 0): ?>
                                        <span class="badge-impaye-b"><i class="fas fa-exclamation-triangle"></i> Impayé</span>
                                    <?php endif; ?>
                                </div>
                                <div class="d-flex gap-4 flex-wrap">
                                    <?php if ($g['total_du'] > 0): ?>
                                        <div class="tot-item">
                                            <span class="tot-label">Total dû</span>
                                            <span class="tot-value"><?= fmt($g['total_du']) ?></span>
                                        </div>
                                    <?php endif; ?>
                                    <div class="tot-item">
                                        <span class="tot-label">Payé</span>
                                        <span class="tot-value success"><?= fmt($g['total_paye']) ?></span>
                                    </div>
                                    <?php if ($g['total_du'] > 0): ?>
                                        <div class="tot-item">
                                            <span class="tot-label">Solde</span>
                                            <span class="tot-value <?= $solde_g > 0 ? 'danger' : 'success' ?>"><?= fmt($solde_g) ?></span>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <?php if (empty($g['paiements'])): ?>
                                <div class="p-4 text-center text-secondary small">
                                    <i class="fas fa-info-circle me-1"></i> Aucun paiement enregistré pour ce type de frais.
                                </div>
                            <?php else: ?>
                                <div class="table-responsive">
                                    <table class="table table-hover align-middle mb-0">
                                        <thead>
                                            <tr>
                                                <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">N° Reçu</th>
                                                <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Date</th>
                                                <?php if ($cols_famille): ?><th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Élève</th><?php endif; ?>
                                                <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Montant</th>
                                                <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Mode</th>
                                                <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Caisse</th>
                                                <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Statut</th>
                                                <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($g['paiements'] as $p): ?>
                                                <tr>
                                                    <td><span class="recu-numero-b"><?= htmlspecialchars($p['numero_recu'] ?? '-') ?></span></td>
                                                    <td class="text-secondary small"><?= !empty($p['date_paiement']) ? date('d/m/Y H:i', strtotime($p['date_paiement'])) : '-' ?></td>
                                                    <?php if ($cols_famille): ?>
                                                        <td>
                                                            <strong style="color: #0A2540;"><?= htmlspecialchars(trim(($p['eleve_nom'] ?? '') . ' ' . ($p['eleve_prenom'] ?? ''))) ?></strong>
                                                            <br><small style="color: #64748B;"><?= htmlspecialchars($p['eleve_matricule'] ?? '') ?></small>
                                                        </td>
                                                    <?php endif; ?>
                                                    <td class="montant-b"><?= fmt($p['montant_paye'] ?? 0) ?></td>
                                                    <td>
                                                        <?php if (!empty($p['mode_paiement'])): ?>
                                                            <span class="badge-mode-b"><?= htmlspecialchars($p['mode_paiement']) ?></span>
                                                        <?php else: ?>
                                                            <span style="color: #64748B;">-</span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td class="text-secondary small"><?= htmlspecialchars($p['caisse_nom'] ?? '-') ?></td>
                                                    <td>
                                                        <?php
                                                        $statut      = $p['statut'] ?? 'valide';
                                                        $badge_class = 'badge-statut-b ' . strtolower($statut);
                                                        $icone = $statut === 'valide' ? 'fa-check-circle' : ($statut === 'annule' ? 'fa-times-circle' : 'fa-clock');
                                                        ?>
                                                        <span class="<?= $badge_class ?>">
                                                            <i class="fas <?= $icone ?>"></i> <?= strtoupper($statut) ?>
                                                        </span>
                                                    </td>
                                                    <td class="text-end">
                                                        <div class="actions-cell-b d-flex gap-1 justify-content-end">
                                                            <?php if (!empty($p['numero_recu'])): ?>
                                                                <a href="recu_paiement.php?id=<?= $p['id_paiement'] ?>"
                                                                   style="background: #1E3A8A; color: white;"
                                                                   title="Voir reçu" target="_blank">
                                                                    <i class="fas fa-file-invoice"></i>
                                                                </a>
                                                            <?php endif; ?>
                                                        </div>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                        <tfoot>
                                            <tr style="background:#F8FAFC; font-weight:700; border-top:2px solid #1E3A8A;">
                                                <td colspan="<?= $cols_famille ? 3 : 2 ?>" class="text-end p-3">
                                                    <i class="fas fa-calculator me-1"></i> Sous-total (<?= htmlspecialchars($g['libelle']) ?>) :
                                                </td>
                                                <td class="montant-b" style="font-size: 1rem;"><?= fmt($g['total_paye']) ?></td>
                                                <td colspan="4"></td>
                                            </tr>
                                        </tfoot>
                                    </table>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>

                    <div class="card border-0 rounded-4 shadow-sm" style="border-left: 5px solid #1E3A8A !important;">
                        <div class="card-body p-3 d-flex justify-content-end align-items-center gap-3 flex-wrap">
                            <span class="fw-bold" style="color: #0A2540;"><i class="fas fa-calculator me-1" style="color: #D4AF37;"></i> TOTAL FILTRÉ :</span>
                            <span class="fw-black" style="color: #166534; font-size: 1.2rem;"><?= fmt($total_filtre) ?></span>
                        </div>
                    </div>

                <?php endif; ?>

            <?php endif; ?>

            <!-- FOOTER -->
            <div class="text-center text-secondary py-4 mt-4 border-top">
                <small>&copy; <?= date('Y') ?> Centre Scolaire Henri Asnath — Tous droits réservés</small>
            </div>

        </div>
    </main>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>