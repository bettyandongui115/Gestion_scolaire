<?php
// admin_paiements.php - Gestion des paiements améliorée
// Enregistrement SIMPLIFIÉ : un paiement (et un reçu) par opération
// + Option cantine facultative
// RÔLES AUTORISÉS : DAF, GESTIONNAIRE, COMPTABLE
// MODE PARENT : vue restreinte sur ses propres reçus (déléguée à parent_recus_embed.php)

session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';
require_once 'get_dashboard_url.php';

// =========================================================
// FONCTIONS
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

if (!function_exists('nomMois')) {
    function nomMois(int $num): string {
        $mois = [
            1 => 'Janvier', 2 => 'Février', 3 => 'Mars', 4 => 'Avril',
            5 => 'Mai', 6 => 'Juin', 7 => 'Juillet', 8 => 'Août',
            9 => 'Septembre', 10 => 'Octobre', 11 => 'Novembre', 12 => 'Décembre'
        ];
        return $mois[$num] ?? '';
    }
}

if (!function_exists('roleBadgeClass')) {
    function roleBadgeClass(string $role): string {
        $role = strtoupper($role);
        $map = [
            'DAF' => 'role-daf', 'GESTIONNAIRE' => 'role-gestionnaire',
            'COMPTABLE' => 'role-comptable', 'CAISSE' => 'role-caisse',
            'ADMIN' => 'role-admin', 'DIRECTEUR_ETUDES' => 'role-directeur',
            'PROMOTEUR' => 'role-promoteur', 'DG' => 'role-dg', 'DGA' => 'role-dga',
        ];
        return $map[$role] ?? 'role-default';
    }
}

if (!function_exists('detecterColonne')) {
    function detecterColonne(PDO $pdo, string $table, array $candidats): ?string {
        try {
            $cols = array_column($pdo->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_ASSOC), 'Field');
            foreach ($candidats as $c) { if (in_array($c, $cols, true)) return $c; }
        } catch (PDOException $e) {}
        return null;
    }
}

if (!function_exists('detecterPeriode')) {
    function detecterPeriode(string $valeur_colonne, string $libelle): ?string {
        foreach ([$valeur_colonne, $libelle] as $src) {
            $t = mb_strtolower(trim($src), 'UTF-8');
            $t = strtr($t, ['é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','à'=>'a','â'=>'a','î'=>'i','ï'=>'i','ô'=>'o','û'=>'u','ù'=>'u','ç'=>'c']);
            if ($t === '') continue;
            if (preg_match('/mensu|monthly|\bmois\b/', $t)) return 'MENSUEL';
            if (preg_match('/trimest|semest|quarter/', $t)) return 'TRIMESTRIEL';
            if (preg_match('/annuel|annual|yearly|\bannee\b|\ban\b/', $t)) return 'ANNUEL';
            if (preg_match('/ponctuel|unique|forfait|once|inscription/', $t)) return 'PONCTUEL';
        }
        return null;
    }
}

if (!function_exists('construireRecuHtml')) {
    function construireRecuHtml(array $p, string $parent_nom = ''): string {
        $h = function($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
        $f = function($n) { return number_format((float)$n, 0, ',', ' ') . ' F CFA'; };
        $mois = '';
        if ((int)($p['mois'] ?? 0) > 0 && !empty($p['date_paiement'])) {
            $mois = nomMois((int)$p['mois']) . ' ' . date('Y', strtotime($p['date_paiement']));
        }
        $lignes = [
            'Élève'    => trim(($p['nom'] ?? '') . ' ' . ($p['prenom'] ?? '')) . (!empty($p['matricule']) ? ' (' . $p['matricule'] . ')' : ''),
            'Classe'   => ($p['classe_libelle'] ?? '-'),
            'Rubrique' => ($p['type_frais_libelle'] ?? 'Frais scolaires') . ($mois !== '' ? ' - ' . $mois : ''),
            'Montant total' => $f($p['montant_total'] ?? 0),
        ];
        if ((float)($p['remise'] ?? 0) > 0) $lignes['Remise'] = $f($p['remise']);
        $lignes['Montant payé'] = $f($p['montant_paye'] ?? 0);
        if ((float)($p['reste'] ?? 0) > 0) $lignes['Reste à payer'] = $f($p['reste']);
        $lignes['Mode de paiement'] = str_replace('_', ' ', (string)($p['mode_paiement'] ?? 'ESPECES'));
        $lignes['Date'] = !empty($p['date_paiement']) ? date('d/m/Y', strtotime($p['date_paiement'])) : '-';
        if (!empty($p['recu_par_nom'])) $lignes['Reçu par'] = $p['recu_par_nom'];

        $rows = '';
        foreach ($lignes as $k => $v) {
            $rows .= '<tr><td style="padding:8px 12px;border-bottom:1px solid #E2E8F0;color:#64748B;width:38%;">' . $h($k) . '</td>'
                   . '<td style="padding:8px 12px;border-bottom:1px solid #E2E8F0;font-weight:700;color:#0F172A;">' . $h($v) . '</td></tr>';
        }
        $salut = 'Bonjour' . ($parent_nom !== '' ? ' ' . $h($parent_nom) : '') . ',';

        return '<!DOCTYPE html><html lang="fr"><head><meta charset="UTF-8"></head>'
            . '<body style="margin:0;padding:20px;background:#F1F5F9;font-family:Arial,Helvetica,sans-serif;color:#0F172A;">'
            . '<div style="max-width:560px;margin:0 auto;background:#FFFFFF;border-radius:10px;overflow:hidden;border:1px solid #E2E8F0;">'
            . '<div style="background:#0F172A;color:#FFFFFF;padding:18px 22px;">'
            . '<div style="font-size:12px;letter-spacing:1px;color:#FBBF24;">CENTRE SCOLAIRE</div>'
            . '<div style="font-size:20px;font-weight:800;">HENRI ASNATH</div>'
            . '<div style="font-size:12px;color:#94A3B8;margin-top:2px;">Tél. : 06 884 14 30 - Brazzaville</div></div>'
            . '<div style="padding:20px 22px;">'
            . '<p style="margin:0 0 14px;">' . $salut . '</p>'
            . '<p style="margin:0 0 16px;">Veuillez trouver ci-dessous le reçu de paiement <strong>N° ' . $h($p['numero_recu'] ?? '-') . '</strong>.</p>'
            . '<table style="width:100%;border-collapse:collapse;font-size:14px;">' . $rows . '</table>'
            . '<p style="margin:20px 0 0;font-size:13px;color:#64748B;">Merci de votre confiance.<br>Le Centre Scolaire Henri Asnath</p>'
            . '</div></div></body></html>';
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
    $stmt = $pdo->prepare("SELECT e.*, COALESCE(r.nom_role, 'ENSEIGNANT') AS nom_role, e.id_role FROM enseignants e LEFT JOIN roles r ON e.id_role = r.id_role WHERE e.id_enseignant = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user || (int)($user['actif'] ?? 0) !== 1) { header('Location: logout.php'); exit; }
    $role_nom = $user['nom_role'] ?? 'ENSEIGNANT';
    $user_role_id = (int)($user['id_role'] ?? 0);
} elseif ($type_utilisateur === 'personnel') {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user || (int)($user['actif'] ?? 0) !== 1) { header('Location: logout.php'); exit; }
    $role_nom = $_SESSION['role_nom'] ?? 'PERSONNEL';
} elseif ($type_utilisateur === 'parent') {
    $stmt = $pdo->prepare("SELECT * FROM parents_tuteurs WHERE id_parent = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) { header('Location: logout.php'); exit; }
    $role_nom = 'PARENT';
} else {
    $stmt = $pdo->prepare("SELECT u.*, r.nom_role, u.id_role FROM utilisateurs u LEFT JOIN roles r ON u.id_role = r.id_role WHERE u.id_utilisateur = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user || (int)($user['actif'] ?? 0) !== 1) { header('Location: logout.php'); exit; }
    $role_nom = $user['nom_role'] ?? 'UTILISATEUR';
    $user_role_id = (int)($user['id_role'] ?? 0);
}

$dashboard_url = getDashboardUrl($role_nom, $type_utilisateur);

// =========================================================
// MODE PARENT : vue restreinte sur ses propres reçus
// =========================================================
if ($type_utilisateur === 'parent') {
    require __DIR__ . '/parent_recus_embed.php';
    exit;
}

$isGestionnaire = ($role_nom === 'GESTIONNAIRE');

// ===== CLÉ PRIMAIRE ELEVES =====
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM eleves LIKE 'id_eleve'");
    $primary_key = $stmt->rowCount() > 0 ? 'id_eleve' : 'id';
} catch (PDOException $e) { $primary_key = 'id'; }

// =========================================================
// FRAIS PAR CLASSE
// =========================================================
$frais_par_classe = [];
$colonne_frais = null;
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM classes");
    $cols = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'Field');
    $candidats = ['frais_scolaire', 'frais_scolarite', 'frais', 'montant', 'scolarite', 'montant_scolarite', 'frais_inscription'];
    foreach ($candidats as $cand) {
        if (in_array($cand, $cols, true)) { $colonne_frais = $cand; break; }
    }
} catch (PDOException $e) {}

if ($colonne_frais) {
    try {
        $stmt = $pdo->query("SELECT id_classe, COALESCE(`$colonne_frais`, 0) AS montant FROM classes");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $frais_par_classe[(int)$row['id_classe']] = (float)$row['montant'];
        }
    } catch (PDOException $e) {}
}

try {
    $stmt = $pdo->query("SELECT id_classe, SUM(montant) AS total FROM types_frais WHERE id_classe IS NOT NULL AND id_classe > 0 GROUP BY id_classe");
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $idc = (int)$row['id_classe'];
        if (!isset($frais_par_classe[$idc]) || $frais_par_classe[$idc] == 0) {
            $frais_par_classe[$idc] = (float)$row['total'];
        }
    }
} catch (PDOException $e) {}

// =========================================================
// TYPES DE FRAIS
// =========================================================
$types_frais = [];
try { $types_frais = $pdo->query("SELECT * FROM types_frais ORDER BY libelle")->fetchAll(PDO::FETCH_ASSOC); } catch (PDOException $e) { $types_frais = []; }

$PERIODES = [
    'MENSUEL'     => ['label' => 'Frais mensuels',                   'court' => 'Mensuel',   'icon' => 'fa-calendar-day',  'color' => '#3B82F6'],
    'TRIMESTRIEL' => ['label' => 'Frais trimestriels / semestriels', 'court' => 'Trim./Sem.', 'icon' => 'fa-calendar-week', 'color' => '#8B5CF6'],
    'ANNUEL'      => ['label' => 'Frais annuels',                    'court' => 'Annuel',    'icon' => 'fa-calendar',      'color' => '#F59E0B'],
    'PONCTUEL'    => ['label' => 'Frais ponctuels / autres',         'court' => 'Ponctuel',  'icon' => 'fa-bookmark',      'color' => '#22C55E'],
];
$col_periode_tf = detecterColonne($pdo, 'types_frais', ['periodicite', 'periode', 'type_periode', 'frequence', 'type_paiement']);

// ===== DÉTECTION DE LA RUBRIQUE "CANTINE" =====
$cantine_tf_id = 0;
$cantine_montant_defaut = 0;
foreach ($types_frais as $tf) {
    if (stripos((string)($tf['libelle'] ?? ''), 'cantine') !== false) {
        $cantine_tf_id = (int)$tf['id_type_frais'];
        $cantine_montant_defaut = (float)($tf['montant'] ?? 0);
        break;
    }
}

$types_frais_par_classe = [];
$types_frais_par_niveau = [];
$types_frais_generaux   = [];
foreach ($types_frais as $tf) {
    $idc = (int)($tf['id_classe'] ?? 0);
    $idn = (int)($tf['id_niveau'] ?? 0);
    if ($idc > 0) { $types_frais_par_classe[$idc][] = $tf; }
    elseif ($idn > 0) { $types_frais_par_niveau[$idn][] = $tf; }
    else { $types_frais_generaux[] = $tf; }
}

// ===== CSRF =====
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_token'];

// ===== FLASH =====
$success = $error = $info = null;
if (isset($_SESSION['flash_success'])) { $success = $_SESSION['flash_success']; unset($_SESSION['flash_success']); }
if (isset($_SESSION['flash_error']))   { $error   = $_SESSION['flash_error'];   unset($_SESSION['flash_error']); }
if (isset($_SESSION['flash_info']))    { $info    = $_SESSION['flash_info'];    unset($_SESSION['flash_info']); }

// =========================================================
// TRAITEMENTS POST
// =========================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'add_paiement') {
        if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
            die('Erreur de sécurité : token CSRF invalide.');
        }

        $edit_id = (int)($_POST['edit_id'] ?? 0);
        $mode_familial = isset($_POST['mode_familial']) && $_POST['mode_familial'] == '1';
        $famille_valeur = trim((string)($_POST['famille_id'] ?? ''));
        $famille_id = 0;
        $id_type_frais = (int)($_POST['id_type_frais'] ?? 0);
        $date_paiement = !empty($_POST['date_paiement']) ? $_POST['date_paiement'] : date('Y-m-d H:i:s');
        $reference_paiement = trim((string)($_POST['reference_paiement'] ?? ''));
        $motif = '';
        $statut = $_POST['statut'] ?? 'valide';
        if (!in_array($statut, ['valide', 'annule', 'partiel', 'impaye'], true)) { $statut = 'valide'; }
        $mode_paiement = $_POST['mode_paiement'] ?? 'ESPECES';
        if (!in_array($mode_paiement, ['ESPECES', 'MOBILE_MONEY', 'VIREMENT', 'CHEQUE'], true)) { $mode_paiement = 'ESPECES'; }
        $recu_par = (int)($_POST['recu_par'] ?? $user_id);
        $remise = (float)str_replace(',', '.', $_POST['remise'] ?? '0');
        $id_caisse = !empty($_POST['id_caisse']) ? (int)$_POST['id_caisse'] : null;
        $mois_src = $mode_familial ? ($_POST['mois_familial'] ?? '') : ($_POST['mois'] ?? '');
        $mois = !empty($mois_src) ? (int)$mois_src : null;

        $cantine_active = isset($_POST['cantine']) && $_POST['cantine'] == '1';
        $cantine_montant = (float)str_replace(',', '.', $_POST['cantine_montant'] ?? '0');
        if ($cantine_active && $cantine_montant <= 0) {
            $cantine_active = false;
        }

        $errors = [];

        if ($mode_familial) {
            if ($famille_valeur === '') {
                $_SESSION['flash_error'] = "Sélectionnez une famille pour le paiement familial.";
                header('Location: admin_paiements.php'); exit;
            }
            $stmt = $pdo->prepare("SELECT e.$primary_key AS id_eleve, e.nom, e.prenom, e.id_famille, e.id_classe, c.libelle AS classe_libelle, c.id_niveau AS id_niveau FROM eleves e LEFT JOIN classes c ON c.id_classe = e.id_classe WHERE e.famille = ? AND e.statut = 'ACTIF' ORDER BY e.nom, e.prenom");
            $stmt->execute([$famille_valeur]);
            $enfants = $stmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($enfants as &$enfant) {
                $idc = (int)($enfant['id_classe'] ?? 0);
                $montant = (float)($frais_par_classe[$idc] ?? 0);
                $enfant['lignes'] = [['id_type_frais' => 0, 'montant' => $montant]];
                $enfant['montant_calcule'] = $montant;
            }
            unset($enfant);

            if (empty($enfants)) {
                $errors[] = "Aucun enfant actif trouvé pour la famille : " . htmlspecialchars($famille_valeur);
            } else {
                foreach ($enfants as $e) { if (!empty($e['id_famille'])) { $famille_id = (int)$e['id_famille']; break; } }
            }
            $total_brut = 0;
            foreach ($enfants as $enfant) { $total_brut += (float)($enfant['montant_calcule'] ?? 0); }
            if ($total_brut <= 0) $errors[] = "Le total des frais par enfant est nul.";
            if ($remise < 0) $errors[] = "La réduction ne peut pas être négative.";
            if ($remise > $total_brut) $errors[] = "La réduction ne peut pas dépasser le total brut.";

            if (empty($errors)) {
                try {
                    $pdo->beginTransaction();

                    $lignes = [];
                    foreach ($enfants as $enfant) {
                        foreach ($enfant['lignes'] as $l) {
                            $lignes[] = ['id_eleve' => $enfant['id_eleve'], 'id_type_frais' => $l['id_type_frais'], 'montant' => $l['montant']];
                        }
                    }

                    $remises = [];
                    if ($remise > 0 && count($lignes) > 0) {
                        $remise_c = (int)round($remise * 100);
                        $total_c = (int)round(array_sum(array_column($lignes, 'montant')) * 100);
                        $reste_c = $remise_c;
                        $last = count($lignes) - 1;
                        foreach ($lignes as $i => $l) {
                            if ($i === $last) { $part = $reste_c; }
                            else {
                                $part = ($total_c > 0) ? (int)floor($remise_c * ((int)round($l['montant'] * 100)) / $total_c) : 0;
                                $reste_c -= $part;
                            }
                            $remises[$i] = $part / 100;
                        }
                    } else {
                        foreach ($lignes as $i => $l) { $remises[$i] = 0.0; }
                    }

                    $ins = $pdo->prepare("INSERT INTO paiements (numero_recu, id_eleve, id_type_frais, montant_paye, montant_total, date_paiement, reference_paiement, motif, statut, mode_paiement, recu_par, remise, id_famille, id_caisse, mois, reste, id_roles) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $nb = 0;
                    foreach ($lignes as $i => $l) {
                        $remise_l = $remises[$i];
                        $net = max(0, $l['montant'] - $remise_l);
                        if ($net <= 0 && $remise_l <= 0) continue;
                        $numero_recu = generateNumeroRecu($pdo);
                        $ins->execute([$numero_recu, $l['id_eleve'], $l['id_type_frais'], $net, $l['montant'], $date_paiement, $reference_paiement, $motif, $statut, $mode_paiement, $recu_par, $remise_l, $famille_id, $id_caisse, $mois, 0, $user_role_id]);
                        if ($id_caisse > 0 && $net > 0) {
                            $pdo->prepare("UPDATE caisses SET solde_actuel = solde_actuel + ? WHERE id_caisse = ?")->execute([$net, $id_caisse]);
                        }
                        $nb++;
                    }

                    if ($cantine_active && $cantine_montant > 0 && !empty($enfants)) {
                        $id_eleve_cantine = (int)$enfants[0]['id_eleve'];
                        $numero_recu_c = generateNumeroRecu($pdo);
                        $ins->execute([$numero_recu_c, $id_eleve_cantine, $cantine_tf_id, $cantine_montant, $cantine_montant, $date_paiement, $reference_paiement, 'Option cantine', $statut, $mode_paiement, $recu_par, 0, $famille_id, $id_caisse, $mois, 0, $user_role_id]);
                        if ($id_caisse > 0) {
                            $pdo->prepare("UPDATE caisses SET solde_actuel = solde_actuel + ? WHERE id_caisse = ?")->execute([$cantine_montant, $id_caisse]);
                        }
                        $nb++;
                    }

                    $pdo->commit();
                    $msg = "✅ Paiement familial enregistré : $nb ligne(s), un reçu par ligne.";
                    if ($cantine_active) $msg .= " (Option cantine incluse)";
                    $_SESSION['flash_success'] = $msg;
                    header('Location: admin_paiements.php'); exit;
                } catch (Exception $e) {
                    $pdo->rollBack();
                    $_SESSION['flash_error'] = "Erreur : " . $e->getMessage();
                    header('Location: admin_paiements.php'); exit;
                }
            } else {
                $_SESSION['flash_error'] = implode("<br>", $errors);
                header('Location: admin_paiements.php'); exit;
            }
        } else {
            $eleve_id = (int)($_POST['eleve_id'] ?? 0);
            $eleve_nom = trim($_POST['eleve_nom'] ?? '');
            $eleve_prenom = trim($_POST['eleve_prenom'] ?? '');
            $eleve_matricule = trim($_POST['eleve_matricule'] ?? '');
            $classe_id = (int)($_POST['classe_id'] ?? 0);
            $montant_paye = (float) str_replace(',', '.', $_POST['montant_paye'] ?? '0');
            $montant_total = (float) str_replace(',', '.', $_POST['montant_total'] ?? '0');
            $reste = (float) str_replace(',', '.', $_POST['reste'] ?? '0');

            if ($isGestionnaire) {
                if ($montant_total <= 0 && $classe_id > 0) {
                    $montant_total = (float)($frais_par_classe[$classe_id] ?? 0);
                }
                $montant_paye = $montant_total;
                $remise = 0;
                $reste = 0;
            }

            if (empty($eleve_nom) && empty($eleve_prenom) && empty($eleve_matricule)) $errors[] = "Veuillez saisir au moins le nom, le prénom ou le matricule de l'élève.";
            if ($montant_paye < 0) $errors[] = "Le montant payé ne peut pas être négatif.";
            if ($montant_total <= 0) $montant_total = $montant_paye;
            if ($reste == 0 && $montant_total > 0) $reste = max(0, $montant_total - $montant_paye - $remise);

            if ($eleve_id > 0) {
                $stmt = $pdo->prepare("SELECT $primary_key AS id_eleve FROM eleves WHERE $primary_key = ? AND statut = 'ACTIF' LIMIT 1");
                $stmt->execute([$eleve_id]);
                if (!$stmt->fetch(PDO::FETCH_ASSOC)) $eleve_id = 0;
            }
            if ($eleve_id <= 0 && !empty($eleve_matricule)) {
                $stmt = $pdo->prepare("SELECT $primary_key AS id_eleve FROM eleves WHERE matricule = ? AND statut = 'ACTIF' LIMIT 1");
                $stmt->execute([$eleve_matricule]);
                $eleve = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($eleve) $eleve_id = (int)$eleve['id_eleve'];
            } elseif ($eleve_id <= 0 && !empty($eleve_nom) && !empty($eleve_prenom)) {
                $stmt = $pdo->prepare("SELECT $primary_key AS id_eleve FROM eleves WHERE nom = ? AND prenom = ? AND statut = 'ACTIF' LIMIT 1");
                $stmt->execute([$eleve_nom, $eleve_prenom]);
                $eleve = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($eleve) $eleve_id = (int)$eleve['id_eleve'];
            }

            if ($eleve_id > 0 && $classe_id > 0) {
                $pdo->prepare("UPDATE eleves SET id_classe = ? WHERE $primary_key = ?")->execute([$classe_id, $eleve_id]);
            } elseif ($eleve_id <= 0) {
                $errors[] = "Aucun élève trouvé avec les informations saisies.";
            }

            if ($id_caisse !== null && $id_caisse > 0) {
                $stmt = $pdo->prepare("SELECT id_caisse FROM caisses WHERE id_caisse = ? AND actif = 1");
                $stmt->execute([$id_caisse]);
                if (!$stmt->fetch(PDO::FETCH_ASSOC)) $errors[] = "La caisse sélectionnée n'existe pas ou est inactive.";
            }

            if (empty($errors)) {
                try {
                    $pdo->beginTransaction();
                    if ($edit_id > 0) {
                        $stmt = $pdo->prepare("SELECT montant_paye, id_caisse FROM paiements WHERE id_paiement = ?");
                        $stmt->execute([$edit_id]);
                        $old = $stmt->fetch(PDO::FETCH_ASSOC);
                        if (!$old) throw new Exception("Paiement introuvable.");
                        $stmt = $pdo->prepare("UPDATE paiements SET id_eleve = ?, id_type_frais = ?, montant_paye = ?, montant_total = ?, date_paiement = ?, reference_paiement = ?, motif = ?, statut = ?, mode_paiement = ?, recu_par = ?, remise = ?, numero_recu = ?, id_famille = ?, id_caisse = ?, mois = ?, reste = ? WHERE id_paiement = ?");
                        $stmt->execute([$eleve_id, $id_type_frais, $montant_paye, $montant_total, $date_paiement, $reference_paiement, $motif, $statut, $mode_paiement, $recu_par, $remise, $_POST['numero_recu'] ?? '', $famille_id, $id_caisse, $mois, $reste, $edit_id]);
                        if ($old['id_caisse'] != $id_caisse && $old['id_caisse'] > 0 && $id_caisse > 0) {
                            $pdo->prepare("UPDATE caisses SET solde_actuel = solde_actuel - ? WHERE id_caisse = ?")->execute([$old['montant_paye'], $old['id_caisse']]);
                            $pdo->prepare("UPDATE caisses SET solde_actuel = solde_actuel + ? WHERE id_caisse = ?")->execute([$montant_paye, $id_caisse]);
                        } elseif ($id_caisse > 0 && $old['id_caisse'] == $id_caisse) {
                            $diff = $montant_paye - $old['montant_paye'];
                            if ($diff != 0) { $pdo->prepare("UPDATE caisses SET solde_actuel = solde_actuel + ? WHERE id_caisse = ?")->execute([$diff, $id_caisse]); }
                        }
                        $_SESSION['flash_success'] = "Paiement mis à jour avec succès.";
                    } else {
                        $numero_recu = !empty($_POST['numero_recu']) ? $_POST['numero_recu'] : generateNumeroRecu($pdo);
                        $stmt = $pdo->prepare("INSERT INTO paiements (numero_recu, id_eleve, id_type_frais, montant_paye, montant_total, date_paiement, reference_paiement, motif, statut, mode_paiement, recu_par, remise, id_famille, id_caisse, mois, reste, id_roles) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                        $stmt->execute([$numero_recu, $eleve_id, $id_type_frais, $montant_paye, $montant_total, $date_paiement, $reference_paiement, $motif, $statut, $mode_paiement, $recu_par, $remise, $famille_id, $id_caisse, $mois, $reste, $user_role_id]);
                        if ($id_caisse > 0 && $montant_paye > 0) {
                            $pdo->prepare("UPDATE caisses SET solde_actuel = solde_actuel + ? WHERE id_caisse = ?")->execute([$montant_paye, $id_caisse]);
                        }

                        $recus = [$numero_recu];

                        if ($cantine_active && $cantine_montant > 0) {
                            $numero_recu_c = generateNumeroRecu($pdo);
                            $stmt->execute([$numero_recu_c, $eleve_id, $cantine_tf_id, $cantine_montant, $cantine_montant, $date_paiement, $reference_paiement, 'Option cantine', $statut, $mode_paiement, $recu_par, 0, $famille_id, $id_caisse, $mois, 0, $user_role_id]);
                            if ($id_caisse > 0) {
                                $pdo->prepare("UPDATE caisses SET solde_actuel = solde_actuel + ? WHERE id_caisse = ?")->execute([$cantine_montant, $id_caisse]);
                            }
                            $recus[] = $numero_recu_c;
                        }

                        $_SESSION['flash_success'] = "✅ " . count($recus) . " paiement(s) enregistré(s). Reçu(s) : " . implode(', ', $recus);
                    }
                    $pdo->commit();
                    header('Location: admin_paiements.php'); exit;
                } catch (Exception $e) {
                    $pdo->rollBack();
                    $_SESSION['flash_error'] = "Erreur : " . $e->getMessage();
                    header('Location: admin_paiements.php'); exit;
                }
            } else {
                $_SESSION['flash_error'] = implode("<br>", $errors);
                header('Location: admin_paiements.php'); exit;
            }
        }
    }

    if ($action === 'send_recu_email') {
        if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
            die('Erreur de sécurité : token CSRF invalide.');
        }
        $id_p = (int)($_POST['id_paiement'] ?? 0);
        $email_dest = trim((string)($_POST['email'] ?? ''));
        $parent_nom_msg = trim((string)preg_replace('/[\r\n]+/', ' ', (string)($_POST['parent_nom'] ?? '')));

        if ($id_p <= 0 || !filter_var($email_dest, FILTER_VALIDATE_EMAIL)) {
            $_SESSION['flash_error'] = "Adresse e-mail invalide.";
            header('Location: admin_paiements.php'); exit;
        }

        $stmt = $pdo->prepare("SELECT p.*, e.nom, e.prenom, e.matricule, cls.libelle AS classe_libelle, tf.libelle AS type_frais_libelle, COALESCE(NULLIF(TRIM(CONCAT(COALESCE(u_recu.prenom,''), ' ', COALESCE(u_recu.nom,''))), ''), NULLIF(TRIM(CONCAT(COALESCE(pa_recu.prenom,''), ' ', COALESCE(pa_recu.nom,''))), '')) AS recu_par_nom FROM paiements p LEFT JOIN eleves e ON e.$primary_key = p.id_eleve LEFT JOIN classes cls ON cls.id_classe = e.id_classe LEFT JOIN types_frais tf ON tf.id_type_frais = p.id_type_frais LEFT JOIN utilisateurs u_recu ON u_recu.id_utilisateur = p.recu_par LEFT JOIN personnel_administratif pa_recu ON pa_recu.id_personnel = p.recu_par WHERE p.id_paiement = ?");
        $stmt->execute([$id_p]);
        $p_mail = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$p_mail) {
            $_SESSION['flash_error'] = "Paiement introuvable.";
            header('Location: admin_paiements.php'); exit;
        }

        $host = (string)preg_replace('/[^a-z0-9.\-]/i', '', (string)preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost')));
        $host = preg_replace('/^www\./i', '', $host);
        $expediteur = 'no-reply@' . ($host !== '' ? $host : 'localhost');
        $sujet = 'Reçu de paiement N° ' . preg_replace('/[\r\n]+/', ' ', (string)$p_mail['numero_recu']) . ' - Centre Scolaire Henri Asnath';
        $entetes = "MIME-Version: 1.0\r\nContent-Type: text/html; charset=UTF-8\r\nFrom: Centre Scolaire Henri Asnath <$expediteur>\r\n";

        $ok = @mail($email_dest, '=?UTF-8?B?' . base64_encode($sujet) . '?=', construireRecuHtml($p_mail, $parent_nom_msg), $entetes);
        if ($ok) {
            $_SESSION['flash_success'] = "📧 Reçu N° " . htmlspecialchars((string)$p_mail['numero_recu']) . " envoyé à " . htmlspecialchars($email_dest) . ".";
        } else {
            $_SESSION['flash_error'] = "L'envoi de l'e-mail a échoué (la fonction mail() n'est peut-être pas configurée sur ce serveur). Utilisez WhatsApp ou copiez le message.";
        }
        header('Location: admin_paiements.php'); exit;
    }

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
                    $pdo->prepare("UPDATE caisses SET solde_actuel = solde_actuel - ? WHERE id_caisse = ?")->execute([$paiement['montant_paye'], $paiement['id_caisse']]);
                }
                $pdo->prepare("DELETE FROM paiements WHERE id_paiement = ?")->execute([$id]);
                $pdo->commit();
                $_SESSION['flash_info'] = "Le paiement a été supprimé.";
                header('Location: admin_paiements.php'); exit;
            } catch (Exception $e) {
                $pdo->rollBack();
                $_SESSION['flash_error'] = "Erreur : " . $e->getMessage();
                header('Location: admin_paiements.php'); exit;
            }
        }
    }
}

// =========================================================
// CHARGEMENT DES DONNÉES
// =========================================================
$caisses = [];
try { $caisses = $pdo->query("SELECT * FROM caisses WHERE actif = 1 ORDER BY nom")->fetchAll(PDO::FETCH_ASSOC); } catch (PDOException $e) { $caisses = []; }

$eleves = [];
try {
    $eleves = $pdo->query("SELECT e.$primary_key AS id_eleve, e.nom, e.prenom, e.matricule, e.famille, e.id_famille, c.libelle AS classe_libelle, c.id_classe, n.libelle AS niveau_libelle, n.id_niveau FROM eleves e LEFT JOIN classes c ON e.id_classe = c.id_classe LEFT JOIN niveaux n ON c.id_niveau = n.id_niveau WHERE e.statut = 'ACTIF' ORDER BY e.nom, e.prenom")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) { $eleves = []; }

$classes = [];
$niveaux = [];
try {
    $classes = $pdo->query("SELECT c.*, n.libelle as niveau_libelle FROM classes c LEFT JOIN niveaux n ON n.id_niveau = c.id_niveau ORDER BY c.libelle")->fetchAll(PDO::FETCH_ASSOC);
    $niveaux = $pdo->query("SELECT * FROM niveaux ORDER BY libelle")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) { $classes = []; $niveaux = []; }

$familles = [];
try {
    $familles = $pdo->query("SELECT famille AS nom_famille, COUNT(*) AS nb_eleves FROM eleves WHERE famille IS NOT NULL AND famille != '' AND statut = 'ACTIF' GROUP BY famille ORDER BY famille")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) { $familles = []; }

$classes_js = [];
foreach ($classes as $c) {
    $idc = (int)$c['id_classe'];
    $classes_js[$idc] = ['montant' => $frais_par_classe[$idc] ?? 0, 'libelle' => $c['libelle'], 'id_niveau' => (int)($c['id_niveau'] ?? 0)];
}
$classes_json = json_encode($classes_js);

$types_frais_js = [];
foreach ($types_frais as $tf) {
    $types_frais_js[$tf['id_type_frais']] = [
        'montant' => (float)($tf['montant'] ?? 0), 'libelle' => $tf['libelle'],
        'id_classe' => (int)($tf['id_classe'] ?? 0), 'id_niveau' => (int)($tf['id_niveau'] ?? 0), 'id_annee' => (int)($tf['id_annee'] ?? 0),
        'periode' => detecterPeriode($col_periode_tf ? (string)($tf[$col_periode_tf] ?? '') : '', (string)($tf['libelle'] ?? '')) ?? 'PONCTUEL'
    ];
}
$types_frais_json = json_encode($types_frais_js);

$to_js = function(array $list) use ($col_periode_tf) {
    return array_values(array_map(function($tf) use ($col_periode_tf) {
        $periode = detecterPeriode($col_periode_tf ? (string)($tf[$col_periode_tf] ?? '') : '', (string)($tf['libelle'] ?? '')) ?? 'PONCTUEL';
        return ['id' => (int)$tf['id_type_frais'], 'libelle' => $tf['libelle'], 'montant' => (float)$tf['montant'], 'periode' => $periode];
    }, $list));
};

$types_frais_par_classe_js = [];
foreach ($types_frais_par_classe as $idc => $list) { $types_frais_par_classe_js[$idc] = $to_js($list); }
$types_frais_par_niveau_js = [];
foreach ($types_frais_par_niveau as $idn => $list) { $types_frais_par_niveau_js[$idn] = $to_js($list); }
$types_frais_generaux_js = $to_js($types_frais_generaux);

$types_frais_par_classe_json = json_encode($types_frais_par_classe_js);
$types_frais_par_niveau_json = json_encode($types_frais_par_niveau_js);
$types_frais_generaux_json   = json_encode($types_frais_generaux_js);

$search = trim((string)($_GET['search'] ?? ''));
$f_eleve = (int)($_GET['eleve'] ?? 0);
$f_caisse = (int)($_GET['caisse'] ?? 0);
$f_statut = $_GET['statut'] ?? '';
$f_date_debut = $_GET['date_debut'] ?? '';
$f_date_fin = $_GET['date_fin'] ?? '';
$f_mois = (int)($_GET['mois'] ?? 0);

$query = "SELECT p.*, e.nom, e.prenom, e.matricule, e.famille AS eleve_famille, c.nom as caisse_nom, cls.libelle as classe_libelle, nv.libelle as niveau_libelle, tf.libelle as type_frais_libelle, COALESCE(NULLIF(TRIM(CONCAT(COALESCE(u_recu.prenom,''), ' ', COALESCE(u_recu.nom,''))), ''), NULLIF(TRIM(CONCAT(COALESCE(pa_recu.prenom,''), ' ', COALESCE(pa_recu.nom,''))), '')) AS recu_par_nom, r_recu.nom_role AS recu_par_role FROM paiements p LEFT JOIN eleves e ON e.$primary_key = p.id_eleve LEFT JOIN classes cls ON e.id_classe = cls.id_classe LEFT JOIN niveaux nv ON cls.id_niveau = nv.id_niveau LEFT JOIN caisses c ON c.id_caisse = p.id_caisse LEFT JOIN types_frais tf ON tf.id_type_frais = p.id_type_frais LEFT JOIN utilisateurs u_recu ON u_recu.id_utilisateur = p.recu_par LEFT JOIN personnel_administratif pa_recu ON pa_recu.id_personnel = p.recu_par LEFT JOIN roles r_recu ON r_recu.id_role = p.id_roles WHERE 1=1";
$params = [];
if ($col_periode_tf) {
    $query = str_replace('tf.libelle as type_frais_libelle,', "tf.libelle as type_frais_libelle, tf.`$col_periode_tf` AS type_frais_periode,", $query);
}

if ($search !== '') {
    $query .= " AND (e.nom LIKE ? OR e.prenom LIKE ? OR e.matricule LIKE ? OR p.numero_recu LIKE ? OR p.reference_paiement LIKE ?)";
    $params[] = "%$search%"; $params[] = "%$search%"; $params[] = "%$search%"; $params[] = "%$search%"; $params[] = "%$search%";
}
if ($f_eleve > 0) { $query .= " AND p.id_eleve = ?"; $params[] = $f_eleve; }
if ($f_caisse > 0) { $query .= " AND p.id_caisse = ?"; $params[] = $f_caisse; }
if ($f_statut !== '' && in_array($f_statut, ['valide', 'annule', 'partiel', 'impaye'], true)) { $query .= " AND p.statut = ?"; $params[] = $f_statut; }
if ($f_date_debut !== '') { $query .= " AND DATE(p.date_paiement) >= ?"; $params[] = $f_date_debut; }
if ($f_date_fin !== '')   { $query .= " AND DATE(p.date_paiement) <= ?"; $params[] = $f_date_fin; }
if ($f_mois > 0 && $f_mois <= 12) { $query .= " AND p.mois = ?"; $params[] = $f_mois; }
$query .= " ORDER BY p.id_paiement DESC";

$stmt = $pdo->prepare($query);
$stmt->execute($params);
$paiements = $stmt->fetchAll(PDO::FETCH_ASSOC);

foreach ($paiements as &$pp) {
    $per = detecterPeriode($col_periode_tf ? (string)($pp['type_frais_periode'] ?? '') : '', (string)($pp['type_frais_libelle'] ?? ''));
    if ($per === null) { $per = ((int)($pp['mois'] ?? 0) > 0) ? 'MENSUEL' : 'PONCTUEL'; }
    $pp['type_periode'] = $per;
    if (empty($pp['type_frais_libelle']) && stripos((string)($pp['motif'] ?? ''), 'cantine') !== false) {
        $pp['type_frais_libelle'] = 'Cantine';
    }
}
unset($pp);

$vue = (($_GET['vue'] ?? 'periode') === 'liste') ? 'liste' : 'periode';

$recap_periodes = [];
foreach (array_keys($PERIODES) as $k) { $recap_periodes[$k] = ['nb' => 0, 'total' => 0.0, 'remise' => 0.0, 'paye' => 0.0, 'reste' => 0.0]; }
$groupes_tmp = [];
foreach ($paiements as $pp) {
    $k = $pp['type_periode'];
    $groupes_tmp[$k][] = $pp;
    $recap_periodes[$k]['nb']++;
    if (($pp['statut'] ?? '') !== 'annule') {
        $recap_periodes[$k]['total']  += (float)($pp['montant_total'] ?? 0);
        $recap_periodes[$k]['remise'] += (float)($pp['remise'] ?? 0);
        $recap_periodes[$k]['paye']   += (float)($pp['montant_paye'] ?? 0);
        $recap_periodes[$k]['reste']  += (float)($pp['reste'] ?? 0);
    }
}
unset($pp);
if ($vue === 'periode') {
    $groupes = [];
    foreach (array_keys($PERIODES) as $k) { if (!empty($groupes_tmp[$k])) $groupes[$k] = $groupes_tmp[$k]; }
} else {
    $groupes = ['TOUS' => $paiements];
}

$contacts_parents = [];
$col_fk_parent = detecterColonne($pdo, 'eleves', ['id_parent', 'parent_id', 'id_tuteur', 'id_parent_tuteur']);
$col_pt_nom    = detecterColonne($pdo, 'parents_tuteurs', ['nom']);
$col_pt_prenom = detecterColonne($pdo, 'parents_tuteurs', ['prenom']);
$col_pt_email  = detecterColonne($pdo, 'parents_tuteurs', ['email', 'mail', 'courriel', 'email_parent']);
$col_pt_tel    = detecterColonne($pdo, 'parents_tuteurs', ['telephone', 'tel', 'phone', 'mobile', 'contact', 'whatsapp', 'telephone_1']);
$col_el_email  = detecterColonne($pdo, 'eleves', ['email_parent', 'email_tuteur', 'parent_email', 'email_pere', 'email_mere']);
$col_el_tel    = detecterColonne($pdo, 'eleves', ['telephone_parent', 'tel_parent', 'contact_parent', 'telephone_tuteur', 'parent_telephone', 'tel_tuteur']);
$ids_eleves_pai = array_values(array_unique(array_filter(array_map('intval', array_column($paiements, 'id_eleve')))));
if (!empty($ids_eleves_pai)) {
    try {
        $expr = function(?string $alias, ?string $col) { return ($alias && $col) ? "$alias.`$col`" : 'NULL'; };
        $pt = $col_fk_parent ? 'pt' : null;
        $join = $col_fk_parent ? " LEFT JOIN parents_tuteurs pt ON pt.id_parent = e.`$col_fk_parent`" : '';
        $sql_c = "SELECT e.$primary_key AS id_eleve, "
            . $expr($pt, $col_pt_nom) . " AS p_nom, " . $expr($pt, $col_pt_prenom) . " AS p_prenom, "
            . $expr($pt, $col_pt_email) . " AS p_email, " . $expr($pt, $col_pt_tel) . " AS p_tel, "
            . $expr('e', $col_el_email) . " AS e_email, " . $expr('e', $col_el_tel) . " AS e_tel"
            . " FROM eleves e" . $join
            . " WHERE e.$primary_key IN (" . implode(',', array_fill(0, count($ids_eleves_pai), '?')) . ")";
        $st_c = $pdo->prepare($sql_c);
        $st_c->execute($ids_eleves_pai);
        foreach ($st_c->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $mail_c = trim((string)($r['p_email'] ?? ''));
            if ($mail_c === '') $mail_c = trim((string)($r['e_email'] ?? ''));
            $tel_c = trim((string)($r['p_tel'] ?? ''));
            if ($tel_c === '') $tel_c = trim((string)($r['e_tel'] ?? ''));
            $contacts_parents[(int)$r['id_eleve']] = [
                'nom'   => trim(trim((string)($r['p_prenom'] ?? '')) . ' ' . trim((string)($r['p_nom'] ?? ''))),
                'email' => $mail_c,
                'tel'   => $tel_c,
            ];
        }
    } catch (PDOException $e) { $contacts_parents = []; }
}

$nb_paiements = (int) $pdo->query("SELECT COUNT(*) FROM paiements WHERE statut = 'valide'")->fetchColumn();
$total_paiements = $isGestionnaire ? 0 : (float) $pdo->query("SELECT COALESCE(SUM(montant_paye),0) FROM paiements WHERE statut = 'valide'")->fetchColumn();

$edit_data = null;
if (isset($_GET['edit']) && $_GET['edit'] > 0) {
    $edit_id = (int)$_GET['edit'];
    $stmt = $pdo->prepare("SELECT p.*, e.nom AS eleve_nom, e.prenom AS eleve_prenom, e.matricule AS eleve_matricule, e.id_famille, e.id_classe AS eleve_classe_id, c.libelle AS eleve_classe, n.id_niveau AS eleve_niveau_id, n.libelle AS eleve_niveau FROM paiements p LEFT JOIN eleves e ON e.$primary_key = p.id_eleve LEFT JOIN classes c ON c.id_classe = e.id_classe LEFT JOIN niveaux n ON n.id_niveau = c.id_niveau WHERE p.id_paiement = ?");
    $stmt->execute([$edit_id]);
    $edit_data = $stmt->fetch(PDO::FETCH_ASSOC);
}

$eleves_json = [];
foreach ($eleves as $e) {
    $eleves_json[] = [
        'id' => (int)$e['id_eleve'], 'nom' => $e['nom'], 'prenom' => $e['prenom'], 'matricule' => $e['matricule'],
        'classe' => $e['classe_libelle'] ?? '', 'niveau' => $e['niveau_libelle'] ?? '',
        'id_classe' => (int)($e['id_classe'] ?? 0), 'id_niveau' => (int)($e['id_niveau'] ?? 0),
        'id_famille' => (int)($e['id_famille'] ?? 0), 'famille' => $e['famille'] ?? ''
    ];
}
$eleves_json = json_encode($eleves_json);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestion des Paiements - CSHA</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        .fw-black { font-weight: 900 !important; }
        .min-w-0  { min-width: 0 !important; }
        @media (min-width: 992px) { main { margin-left: 260px !important; } }
        body { font-family: 'Inter', sans-serif; background: #F1F5F9; color: #1e293b; }

        .badge-statut {
            display: inline-block; padding: 5px 14px; border-radius: 50rem;
            font-size: 0.72rem; font-weight: 700; text-transform: uppercase;
        }
        .badge-statut.valide  { background: #DCFCE7; color: #166534; }
        .badge-statut.annule  { background: #FEE2E2; color: #991B1B; }
        .badge-statut.partiel { background: #FEF3C7; color: #92400E; }
        .badge-statut.impaye  { background: #FEE2E2; color: #991B1B; }

        .badge-mois {
            display: inline-flex; align-items: center; gap: 5px; padding: 4px 12px;
            border-radius: 50rem; font-size: 0.7rem; font-weight: 700;
            background: linear-gradient(135deg, #E0E7FF, #C7D2FE); color: #3730A3;
            border: 1px solid #A5B4FC; text-transform: uppercase; letter-spacing: 0.3px;
        }
        .badge-mois.vide { background: #F1F5F9; color: #94A3B8; border: 1px solid #E2E8F0; text-transform: none; font-style: italic; font-weight: 500; }
        .badge-cantine { display:inline-block; background:#FEF3C7; color:#92400E; padding:2px 8px; border-radius:10px; font-size:0.65rem; font-weight:800; text-transform:uppercase; letter-spacing:0.3px; margin-left:5px; }
        .badge-periode { display:inline-block; padding:2px 8px; border-radius:10px; font-size:0.65rem; font-weight:700; text-transform:uppercase; margin-left:6px; }

        .recu-par-cell { display: flex; align-items: center; gap: 8px; }
        .recu-par-cell .recu-avatar { width: 32px; height: 32px; border-radius: 50%; background: linear-gradient(135deg, #1E3A8A, #3B82F6); color: white; display: flex; align-items: center; justify-content: center; font-size: 12px; font-weight: 700; border: 2px solid #D4AF37; flex-shrink: 0; }
        .recu-par-cell .recu-nom { font-size: 0.78rem; font-weight: 600; color: #0A2540; }
        .role-badge { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 0.55rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.3px; width: fit-content; }
        .role-badge.role-daf { background: #EDE9FE; color: #6D28D9; }
        .role-badge.role-gestionnaire { background: #DBEAFE; color: #1E40AF; }
        .role-badge.role-comptable { background: #D1FAE5; color: #065F46; }
        .role-badge.role-caisse { background: #FEF3C7; color: #92400E; }
        .role-badge.role-admin { background: #FEE2E2; color: #991B1B; }
        .role-badge.role-directeur { background: #E0E7FF; color: #3730A3; }
        .role-badge.role-promoteur { background: #FCE7F3; color: #9F1239; }
        .role-badge.role-dg, .role-badge.role-dga { background: #FFE4E6; color: #BE123C; }
        .role-badge.role-default { background: #F1F5F9; color: #475569; }
        .no-recu { color: #94A3B8; font-style: italic; font-size: 0.75rem; }

        /* Suggestions élève */
        .suggestions-box { position:absolute; background:white; border:1px solid #E2E8F0; border-radius:8px; box-shadow:0 4px 12px rgba(0,0,0,0.1); max-height:200px; overflow-y:auto; z-index:100; width:100%; display:none; }
        .search-eleve-wrapper { position:relative; }
        .suggestion-item { padding:10px 15px; cursor:pointer; border-bottom:1px solid #E2E8F0; font-size:0.85rem; }
        .suggestion-item:hover { background:#F1F5F9; }
        .suggestion-item .detail { font-size:0.7rem; color:#64748B; }

        /* Famille */
        .family-toggle { margin-bottom: 20px; display: flex; align-items: center; gap: 10px; background: #F0F9FF; padding: 15px; border-radius: 12px; border: 1px dashed #3B82F6; cursor: pointer; }
        .family-section { display: none; background: #F8FAFC; border: 1px solid #E2E8F0; border-radius: 12px; padding: 20px; margin-bottom: 20px; }
        .family-section.active { display: block; }
        .family-child-row { display: flex; justify-content: space-between; align-items: center; padding: 12px 15px; border-bottom: 1px solid #E2E8F0; margin-bottom: 10px; background: white; border-radius: 8px; border-left: 4px solid #3B82F6; }
        .family-child-row .child-info { flex: 1; font-weight: 600; font-size: 0.82rem; }
        .family-child-row input[type="number"] { width: 130px; margin-left: 10px; padding: 8px; border: 1px solid #E2E8F0; border-radius: 6px; text-align: right; font-weight: 700; background: #F0FDF4; color: #166534; }
        .family-total { font-size: 0.9rem; margin-top: 15px; padding: 15px; background: white; border-radius: 10px; border: 2px solid #E2E8F0; text-align: right; line-height: 1.9; }
        .family-total .final { color: #22C55E; font-size: 1.2rem; font-weight: 800; padding-top: 8px; border-top: 2px solid #E2E8F0; margin-top: 8px; }

        /* Cantine */
        .cantine-toggle { display:flex; align-items:center; gap:12px; cursor:pointer; padding:14px 16px; background: linear-gradient(135deg, #FEF3C7, #FDE68A); border: 1px dashed #F59E0B; border-radius: 10px; margin-top: 10px; transition: all 0.2s; }
        .cantine-toggle:hover { background: linear-gradient(135deg, #FDE68A, #FCD34D); }
        .cantine-toggle input[type="checkbox"] { width: 20px; height: 20px; accent-color: #F59E0B; cursor: pointer; }
        .cantine-toggle .label-txt { font-weight: 700; color: #92400E; font-size: 0.88rem; }
        .cantine-toggle .label-sub { font-size: 0.72rem; font-weight: 500; color: #B45309; margin-top: 2px; }
        .cantine-box { display:none; margin-top:10px; padding:14px 16px; background:#FFFBEB; border:1px solid #FCD34D; border-left:4px solid #F59E0B; border-radius:8px; }
        .cantine-box.active { display:block; }
        .cantine-box label { font-size:0.82rem; font-weight:700; color:#92400E; display:flex; align-items:center; gap:6px; margin-bottom:6px; }

        .badge-niveau { display: inline-block; background: #DBEAFE; color: #1E3A8A; padding: 2px 8px; border-radius: 12px; font-size: 0.68rem; font-weight: 600; margin-right: 5px; }
        .badge-classe { display: inline-block; background: #D1FAE5; color: #065F46; padding: 2px 8px; border-radius: 12px; font-size: 0.68rem; font-weight: 600; }
        .badge-frais  { display: inline-block; background: #FEF3C7; color: #92400E; padding: 2px 8px; border-radius: 12px; font-size: 0.68rem; font-weight: 700; margin-left: 5px; }

        /* En-têtes de groupe dans le tableau */
        tr.groupe-head td { background:#EFF6FF; color:#1E3A8A; font-weight:800; font-size:0.9rem; }
        tr.groupe-total td { background:#F8FAFC; font-weight:800; border-top:2px solid #0A2540; color:#0A2540; }
        .groupe-count { font-weight:500; font-size:0.75rem; color: #94A3B8; margin-left:6px; }

        /* Bannière type de période */
        .periode-recap { display:grid; grid-template-columns:repeat(auto-fit,minmax(210px,1fr)); gap:12px; margin-bottom:20px; }
        .periode-card { background:#FFFFFF; border-radius:16px; box-shadow: 0 2px 10px rgba(10,26,47,0.05); padding:14px 16px; border-top:4px solid #3B82F6; }
        .periode-card .p-label { font-size:0.72rem; font-weight:700; color:#64748B; text-transform:uppercase; letter-spacing:0.3px; }
        .periode-card .p-total { font-size:1.3rem; font-weight:800; margin:6px 0 2px; color:#0A2540; }
        .periode-card .p-sub { font-size:0.72rem; color:#94A3B8; }

        /* ===== REÇU : STYLE IMPRESSION (ne pas convertir en Bootstrap) ===== */
        .recu-modal-content { background: white; border-radius: 4px; max-width: 820px; width: 94%; max-height: 94vh; overflow-y: auto; padding: 0; box-shadow: 0 20px 60px rgba(0,0,0,0.3); }
        .recu-toolbar { position: sticky; top: 0; z-index: 10; background: #1E293B; border-bottom: 3px solid #8B5CF6; padding: 14px 22px; display: flex; justify-content: space-between; align-items: center; border-radius: 4px 4px 0 0; }
        .recu-toolbar h3 { font-size: 15px; font-weight: 700; color: white; display: flex; align-items: center; gap: 10px; }
        .recu-toolbar h3 i { color: #C4B5FD; }
        .recu-toolbar-actions { display: flex; gap: 8px; }
        .btn-print-recu { background: linear-gradient(135deg, #22C55E, #16A34A); color: white; padding: 8px 18px; border: none; border-radius: 8px; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 8px; font-size: 13px; }
        .btn-close-recu { background: rgba(255,255,255,0.1); color: white; padding: 6px 14px; border: none; border-radius: 8px; font-weight: 700; cursor: pointer; font-size: 18px; line-height: 1; }
        .btn-close-recu:hover { background: #EF4444; }

        .recu-zone { padding: 30px 40px; background: #FFFCF5; font-family: 'Courier New', 'Times New Roman', monospace; color: #111; position: relative; border: 1px dashed #CCC; margin: 12px; }
        .recu-entete { display: flex; align-items: flex-start; gap: 15px; padding-bottom: 12px; margin-bottom: 15px; }
        .recu-logo-zone { flex-shrink: 0; }
        .recu-logo-circle { width: 130px; height: 130px; border-radius: 50%; border: 2.5px solid #111; background: #FFFCF5; position: relative; box-sizing: border-box; display: flex; align-items: center; justify-content: center; overflow: hidden; }
        .recu-logo-circle::after { content: ''; position: absolute; inset: 5px; border-radius: 50%; border: 1px solid #111; pointer-events: none; z-index: 2; }
        .recu-logo-svg { position: absolute; inset: 0; width: 100%; height: 100%; z-index: 1; }
        .recu-arc-text { font-family: 'Arial', 'Helvetica', sans-serif; font-size: 9px; font-weight: 800; fill: #111; letter-spacing: 1.2px; text-transform: uppercase; }
        .recu-logo-img { width: 58px; height: 58px; border-radius: 50%; object-fit: cover; background: #FFFFFF; z-index: 3; position: relative; border: 1px solid #111; }

        .recu-titre-zone { flex: 1; text-align: center; padding-top: 4px; }
        .recu-titre-zone h2 { font-size: 15px; font-weight: 700; letter-spacing: 1px; color: #111; font-family: 'Arial Black', sans-serif; }
        .recu-titre-zone h1 { font-size: 24px; font-weight: 900; letter-spacing: 2px; color: #111; font-family: 'Arial Black', sans-serif; margin: 2px 0; }
        .recu-titre-zone .devise { font-size: 11px; font-style: italic; color: #333; margin-top: 4px; font-family: 'Georgia', serif; }
        .recu-titre-zone .contact { font-size: 11px; color: #333; margin-top: 2px; }
        .recu-boxes-zone { flex-shrink: 0; display: flex; flex-direction: column; gap: 4px; }
        .recu-box { border: 1.5px solid #111; display: flex; min-height: 24px; background: #FFFCF5; }
        .recu-box .box-label { padding: 3px 6px; font-size: 10px; font-weight: 700; border-right: 1px solid #111; min-width: 55px; background: #F5F5F5; display: flex; align-items: center; }
        .recu-box .box-value { padding: 3px 8px; font-size: 11px; font-weight: 700; flex: 1; display: flex; align-items: center; font-family: 'Courier New', monospace; letter-spacing: 0.5px; min-width: 130px; }
        .recu-box.small .box-label { font-size: 8px; min-width: 55px; line-height: 1.1; }

        .recu-corps { margin-top: 25px; }
        .recu-ligne-eleve { display: flex; align-items: baseline; gap: 8px; font-size: 14px; margin-bottom: 15px; font-style: italic; font-family: 'Georgia', serif; }
        .recu-ligne-eleve .lbl { font-weight: 600; color: #111; white-space: nowrap; }
        .recu-ligne-eleve .dotted-fill { flex: 1; border-bottom: 1px dotted #333; padding: 0 6px 2px; font-style: normal; font-family: 'Courier New', monospace; font-weight: 700; color: #111; min-height: 18px; }
        .recu-lignes-montant { margin: 20px 0 6px; display: flex; flex-direction: column; gap: 6px; }
        .recu-ligne-dotted { border-bottom: 1px dotted #555; height: 22px; position: relative; }
        .recu-ligne-dotted.filled { font-family: 'Courier New', monospace; font-weight: 700; font-size: 13px; padding: 0 6px; line-height: 22px; letter-spacing: 0.5px; }
        .recu-en-lettres { font-size: 10px; font-style: italic; color: #555; text-align: center; margin-bottom: 25px; letter-spacing: 0.5px; }
        .recu-ligne-pour { display: flex; align-items: baseline; gap: 8px; font-size: 14px; margin-bottom: 40px; font-style: italic; font-family: 'Georgia', serif; }
        .recu-ligne-pour .lbl { font-weight: 600; }
        .recu-ligne-pour .dotted-fill { flex: 1; border-bottom: 1px dotted #333; padding: 0 6px 2px; font-style: normal; font-family: 'Courier New', monospace; font-weight: 700; font-size: 13px; }
        .recu-mois-encadre { display: inline-block; background: #FEF3C7; color: #78350F; padding: 2px 10px; border-radius: 4px; border: 1px solid #FCD34D; font-weight: 800; font-size: 12px; margin-left: 6px; font-family: 'Courier New', monospace; letter-spacing: 0.5px; }
        .recu-signature { text-align: right; font-family: 'Georgia', serif; margin-top: 20px; }
        .recu-signature .lieu-date { font-size: 13px; font-style: italic; color: #111; }
        .recu-signature .signature-label { margin-top: 50px; font-size: 13px; font-weight: 700; font-style: italic; color: #111; padding-right: 20px; }

        @media print {
            body * { visibility: hidden !important; }
            #recuModal, #recuModal * { visibility: visible !important; }
            #recuModal { position: absolute !important; inset: 0 !important; background: white !important; display: block !important; overflow: visible !important; padding: 0 !important; }
            .recu-modal-content { box-shadow: none !important; max-width: 100% !important; width: 100% !important; max-height: none !important; border-radius: 0 !important; padding: 0 !important; }
            .recu-toolbar { display: none !important; }
            .recu-zone { border: none !important; margin: 0 !important; padding: 25px 30px !important; background: white !important; }
            @page { size: A4; margin: 8mm; }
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
                <a href="<?= htmlspecialchars((string)$dashboard_url) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
                <a href="admin_inscriptions.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-clipboard-list" style="width: 20px; text-align: center;"></i> Inscriptions</a>
                <a href="admin_liste_eleves.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-users" style="width: 20px; text-align: center;"></i> Élèves</a>
                <a href="admin_paiements.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-money-bill-wave" style="width: 20px; text-align: center;"></i> Paiements</a>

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
                        <?= htmlspecialchars($role_nom) ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <a href="<?= htmlspecialchars((string)$dashboard_url) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
            <a href="admin_inscriptions.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-clipboard-list" style="width: 20px; text-align: center;"></i> Inscriptions</a>
            <a href="admin_liste_eleves.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-users" style="width: 20px; text-align: center;"></i> Élèves</a>
            <a href="admin_paiements.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-money-bill-wave" style="width: 20px; text-align: center;"></i> Paiements</a>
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
                            <i class="fas fa-money-bill-wave me-2" style="color: #D4AF37;"></i>
                            Gestion des Paiements
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-info-circle me-1" style="color: #D4AF37;"></i>
                            Enregistrement et suivi des paiements scolaires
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

            <!-- STATISTIQUES -->
            <div class="row g-3 mb-4">
                <div class="col-md-6">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #2563EB !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(37, 99, 235, 0.12); color: #2563EB; font-size: 1.3rem;">
                                <i class="fas fa-receipt"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.5rem; color: #2563EB;"><?= $nb_paiements ?></div>
                        <div class="small text-secondary fw-semibold">Total paiements</div>
                    </div>
                </div>
                <?php if (!$isGestionnaire): ?>
                <div class="col-md-6">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #10B981 !important;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.3rem;">
                                <i class="fas fa-hand-holding-usd"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.5rem; color: #059669;"><?= number_format($total_paiements, 0, ',', ' ') ?> F</div>
                        <div class="small text-secondary fw-semibold">Montant total</div>
                    </div>
                </div>
                <?php else: ?>
                <div class="col-md-6">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #94A3B8 !important; opacity:0.7;">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(148, 163, 184, 0.15); color: #64748B; font-size: 1.3rem;">
                                <i class="fas fa-lock"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.5rem; color: #64748B;">---</div>
                        <div class="small text-secondary fw-semibold">Accès restreint</div>
                    </div>
                </div>
                <?php endif; ?>
            </div>

            <!-- FILTRES -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                        <i class="fas fa-filter me-2" style="color: #D4AF37;"></i> Filtres
                    </h6>
                    <form method="GET" class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label fw-semibold small">Recherche</label>
                            <input type="text" name="search" class="form-control rounded-3" value="<?= htmlspecialchars($search) ?>" placeholder="Élève, N° reçu, réf...">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fw-semibold small">Mois</label>
                            <select name="mois" class="form-select rounded-3">
                                <option value="0">Tous les mois</option>
                                <?php for ($i = 1; $i <= 12; $i++): ?>
                                    <option value="<?= $i ?>" <?= $f_mois === $i ? 'selected' : '' ?>><?= nomMois($i) ?></option>
                                <?php endfor; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fw-semibold small">Statut</label>
                            <select name="statut" class="form-select rounded-3">
                                <option value="">Tous</option>
                                <option value="valide"  <?= $f_statut === 'valide' ? 'selected' : '' ?>>Validé</option>
                                <option value="annule"  <?= $f_statut === 'annule' ? 'selected' : '' ?>>Annulé</option>
                                <option value="partiel" <?= $f_statut === 'partiel' ? 'selected' : '' ?>>Partiel</option>
                                <option value="impaye"  <?= $f_statut === 'impaye' ? 'selected' : '' ?>>Impayé</option>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fw-semibold small">Du</label>
                            <input type="date" name="date_debut" class="form-control rounded-3" value="<?= htmlspecialchars($f_date_debut) ?>">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fw-semibold small">Au</label>
                            <input type="date" name="date_fin" class="form-control rounded-3" value="<?= htmlspecialchars($f_date_fin) ?>">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-semibold small">Affichage</label>
                            <select name="vue" class="form-select rounded-3">
                                <option value="periode" <?= $vue === 'periode' ? 'selected' : '' ?>>Par type de période</option>
                                <option value="liste" <?= $vue === 'liste' ? 'selected' : '' ?>>Liste simple</option>
                            </select>
                        </div>
                        <div class="col-md-9 d-flex align-items-end gap-2">
                            <button type="submit" class="btn rounded-pill fw-semibold"
                                    style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 9px 20px;">
                                <i class="fas fa-filter me-1"></i> Filtrer
                            </button>
                            <a href="admin_paiements.php" class="btn rounded-pill fw-semibold"
                               style="background: #94a3b8; color: white; border: none; padding: 9px 20px;">
                                <i class="fas fa-times me-1"></i> Réinitialiser
                            </a>
                        </div>
                    </form>
                </div>
            </div>

            <!-- BOUTON NOUVEAU PAIEMENT -->
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h6 class="fw-bold mb-0" style="color: #0A2540;">
                    <i class="fas fa-list me-2" style="color: #D4AF37;"></i>
                    Liste des Paiements
                    <span class="badge rounded-pill ms-2" style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.7rem; padding: 5px 12px;"><?= count($paiements) ?></span>
                </h6>
                <!-- CORRECTION : on appelle la modal Bootstrap via son API JS (modalPaiement.show()),
                     et non plus un classList.add('active') qui n'a aucun effet sur un modal Bootstrap -->
                <button class="btn rounded-pill fw-semibold px-4"
                        onclick="modalPaiement.show();"
                        style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 9px 20px;">
                    <i class="fas fa-plus me-1"></i> Nouveau paiement
                </button>
            </div>

            <!-- RECAP PAR PÉRIODE -->
            <?php if ($vue === 'periode' && !empty($paiements)): ?>
            <div class="periode-recap">
                <?php foreach ($PERIODES as $k => $inf_r): if ($recap_periodes[$k]['nb'] === 0) continue; ?>
                <div class="periode-card" style="border-top-color:<?= $inf_r['color'] ?>;">
                    <div class="p-label"><i class="fas <?= $inf_r['icon'] ?>" style="color:<?= $inf_r['color'] ?>;"></i> <?= htmlspecialchars($inf_r['label']) ?></div>
                    <?php if (!$isGestionnaire): ?>
                        <div class="p-total"><?= number_format($recap_periodes[$k]['paye'], 0, ',', ' ') ?> F</div>
                        <div class="p-sub"><?= (int)$recap_periodes[$k]['nb'] ?> paiement(s) · Reste : <?= number_format($recap_periodes[$k]['reste'], 0, ',', ' ') ?> F</div>
                    <?php else: ?>
                        <div class="p-total"><?= (int)$recap_periodes[$k]['nb'] ?></div>
                        <div class="p-sub">paiement(s)</div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <!-- TABLEAU -->
            <div class="card border-0 rounded-4 shadow-sm">
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">N° Reçu</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Élève</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Niveau</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Classe</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Type de frais</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">📅 Mois payé</th>
                                    <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Montant total</th>
                                    <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Remise</th>
                                    <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Montant payé</th>
                                    <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Reste</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Mode</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Date</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Caisse</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Statut</th>
                                    <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">✅ Reçu par</th>
                                    <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($groupes as $cle_groupe => $liste_groupe): ?>
                                <?php if ($vue === 'periode'): $inf_g = $PERIODES[$cle_groupe]; ?>
                                <tr class="groupe-head">
                                    <td colspan="16" style="border-left:5px solid <?= $inf_g['color'] ?>; padding: 12px 15px;">
                                        <i class="fas <?= $inf_g['icon'] ?>" style="color:<?= $inf_g['color'] ?>;"></i>
                                        <?= htmlspecialchars($inf_g['label']) ?>
                                        <span class="groupe-count">(<?= count($liste_groupe) ?> paiement<?= count($liste_groupe) > 1 ? 's' : '' ?>)</span>
                                    </td>
                                </tr>
                                <?php endif; ?>
                                <?php foreach ($liste_groupe as $p):
                                    $recu_par_nom = trim((string)($p['recu_par_nom'] ?? ''));
                                    $recu_par_role = trim((string)($p['recu_par_role'] ?? ''));
                                    $role_css = roleBadgeClass($recu_par_role ?: '');
                                    $initiales = '';
                                    if ($recu_par_nom !== '') {
                                        $parts = preg_split('/\s+/', $recu_par_nom);
                                        if (count($parts) >= 2) { $initiales = strtoupper(substr($parts[0], 0, 1) . substr(end($parts), 0, 1)); }
                                        else { $initiales = strtoupper(substr($recu_par_nom, 0, 2)); }
                                    }
                                    $mois_num  = (int)($p['mois'] ?? 0);
                                    $mois_nom  = $mois_num > 0 ? nomMois($mois_num) : '';
                                    $mois_annee = '';
                                    if ($mois_num > 0 && !empty($p['date_paiement'])) { $mois_annee = $mois_nom . ' ' . date('Y', strtotime($p['date_paiement'])); }
                                    $est_cantine = (stripos((string)($p['type_frais_libelle'] ?? ''), 'cantine') !== false)
                                                || (stripos((string)($p['motif'] ?? ''), 'cantine') !== false);
                                    $recu_data = [
                                        'numero_recu' => (string)($p['numero_recu'] ?? '-'),
                                        'date_paiement' => !empty($p['date_paiement']) ? date('d/m/Y', strtotime($p['date_paiement'])) : '-',
                                        'date_jour' => !empty($p['date_paiement']) ? date('d', strtotime($p['date_paiement'])) : date('d'),
                                        'date_mois' => !empty($p['date_paiement']) ? date('m', strtotime($p['date_paiement'])) : date('m'),
                                        'date_annee' => !empty($p['date_paiement']) ? date('Y', strtotime($p['date_paiement'])) : date('Y'),
                                        'eleve_nom' => trim(($p['nom'] ?? '') . ' ' . ($p['prenom'] ?? '')),
                                        'eleve_matricule' => (string)($p['matricule'] ?? '-'),
                                        'eleve_famille' => (string)($p['eleve_famille'] ?? '-'),
                                        'niveau' => (string)($p['niveau_libelle'] ?? '-'),
                                        'classe' => (string)($p['classe_libelle'] ?? '-'),
                                        'type_frais' => (string)($p['type_frais_libelle'] ?? 'Frais scolaires'),
                                        'mois_num' => $mois_num, 'mois_nom' => $mois_nom, 'mois_annee' => $mois_annee,
                                        'montant_total' => (float)($p['montant_total'] ?? 0),
                                        'remise' => (float)($p['remise'] ?? 0),
                                        'montant_paye' => (float)($p['montant_paye'] ?? 0),
                                        'reste' => (float)($p['reste'] ?? 0),
                                        'mode_paiement' => (string)($p['mode_paiement'] ?? 'ESPECES'),
                                        'caisse' => (string)($p['caisse_nom'] ?? 'Non spécifiée'),
                                        'statut' => (string)($p['statut'] ?? 'valide'),
                                        'reference' => (string)($p['reference_paiement'] ?? ''),
                                        'recu_par_nom' => $recu_par_nom !== '' ? $recu_par_nom : 'La Gestionnaire',
                                        'recu_par_role' => $recu_par_role !== '' ? str_replace('_', ' ', $recu_par_role) : 'GESTIONNAIRE',
                                        'id_paiement' => (int)$p['id_paiement'],
                                        'type_periode' => (string)($PERIODES[$p['type_periode']]['court'] ?? ''),
                                        'parent_nom' => (string)($contacts_parents[(int)($p['id_eleve'] ?? 0)]['nom'] ?? ''),
                                        'parent_email' => (string)($contacts_parents[(int)($p['id_eleve'] ?? 0)]['email'] ?? ''),
                                        'parent_tel' => (string)($contacts_parents[(int)($p['id_eleve'] ?? 0)]['tel'] ?? ''),
                                    ];
                                ?>
                                    <tr>
                                        <td><strong style="color: #0A2540; font-size: 0.78rem;"><?= htmlspecialchars((string)($p['numero_recu'] ?? '-')) ?></strong></td>
                                        <td style="font-size: 0.85rem;"><?= htmlspecialchars((string)(($p['nom'] ?? '') . ' ' . ($p['prenom'] ?? ''))) ?></td>
                                        <td class="text-secondary small"><?= htmlspecialchars((string)($p['niveau_libelle'] ?? '-')) ?></td>
                                        <td class="text-secondary small"><?= htmlspecialchars((string)($p['classe_libelle'] ?? '-')) ?></td>
                                        <td>
                                            <span style="font-size: 0.8rem;"><?= htmlspecialchars((string)($p['type_frais_libelle'] ?? '-')) ?></span>
                                            <?php if ($est_cantine): ?><span class="badge-cantine"><i class="fas fa-utensils"></i> Cantine</span><?php endif; ?>
                                            <?php $inf_b = $PERIODES[$p['type_periode']] ?? null; if ($inf_b): ?>
                                                <span class="badge-periode" style="background:<?= $inf_b['color'] ?>1A;color:<?= $inf_b['color'] ?>;"><?= htmlspecialchars($inf_b['court']) ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($mois_num > 0): ?>
                                                <span class="badge-mois"><i class="fas fa-calendar-check"></i> <?= htmlspecialchars($mois_annee) ?></span>
                                            <?php else: ?>
                                                <span class="badge-mois vide">Non spécifié</span>
                                            <?php endif; ?>
                                        </td>
                                        <?php if (!$isGestionnaire): ?>
                                        <td class="text-end text-secondary small"><?= number_format((float)($p['montant_total'] ?? 0), 0, ',', ' ') ?> F</td>
                                        <td class="text-end text-secondary small"><?= number_format((float)($p['remise'] ?? 0), 0, ',', ' ') ?> F</td>
                                        <td class="text-end"><strong style="color: #059669;"><?= number_format((float)($p['montant_paye'] ?? 0), 0, ',', ' ') ?> F</strong></td>
                                        <td class="text-end"><strong style="color: #DC2626;"><?= number_format((float)($p['reste'] ?? 0), 0, ',', ' ') ?> F</strong></td>
                                        <?php else: ?>
                                        <td class="text-end text-secondary">***</td><td class="text-end text-secondary">***</td><td class="text-end text-secondary">***</td><td class="text-end text-secondary">***</td>
                                        <?php endif; ?>
                                        <td class="text-secondary small"><?= htmlspecialchars((string)$p['mode_paiement']) ?></td>
                                        <td class="text-secondary small"><?= date('d/m/Y H:i', strtotime($p['date_paiement'])) ?></td>
                                        <td class="text-secondary small"><?= htmlspecialchars((string)($p['caisse_nom'] ?? '-')) ?></td>
                                        <td><span class="badge-statut <?= htmlspecialchars((string)$p['statut']) ?>"><?= htmlspecialchars((string)strtoupper($p['statut'])) ?></span></td>
                                        <td>
                                            <?php if ($recu_par_nom !== ''): ?>
                                                <div class="recu-par-cell">
                                                    <div class="recu-avatar"><?= htmlspecialchars($initiales) ?></div>
                                                    <div class="d-flex flex-column gap-1">
                                                        <span class="recu-nom"><?= htmlspecialchars($recu_par_nom) ?></span>
                                                        <?php if ($recu_par_role !== ''): ?>
                                                            <span class="role-badge <?= htmlspecialchars($role_css) ?>"><?= htmlspecialchars(str_replace('_', ' ', $recu_par_role)) ?></span>
                                                        <?php endif; ?>
                                                    </div>
                                                </div>
                                            <?php else: ?>
                                                <span class="no-recu"><i class="fas fa-user-slash"></i> Non renseigné</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <div class="d-flex gap-1 justify-content-end">
                                                <a href="?edit=<?= (int)$p['id_paiement'] ?>"
                                                   class="btn btn-sm rounded-circle d-flex align-items-center justify-content-center"
                                                   style="width: 34px; height: 34px; background: #DBEAFE; color: #2563EB; border: none;"
                                                   title="Modifier">
                                                    <i class="fas fa-edit"></i>
                                                </a>
                                                <button type="button"
                                                        class="btn btn-sm rounded-circle d-flex align-items-center justify-content-center"
                                                        style="width: 34px; height: 34px; background: #EDE9FE; color: #7C3AED; border: none;"
                                                        title="Imprimer le reçu"
                                                        onclick='afficherRecu(<?= json_encode($recu_data, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>)'>
                                                    <i class="fas fa-print"></i>
                                                </button>
                                                <button type="button"
                                                        class="btn btn-sm rounded-circle d-flex align-items-center justify-content-center"
                                                        style="width: 34px; height: 34px; background: #DCFCE7; color: #059669; border: none;"
                                                        title="Envoyer le reçu aux parents"
                                                        onclick='ouvrirEnvoiRecu(<?= json_encode($recu_data, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>)'>
                                                    <i class="fas fa-paper-plane"></i>
                                                </button>
                                                <form method="POST" style="display:inline;" onsubmit="return confirm('Supprimer ce paiement ?')">
                                                    <input type="hidden" name="action" value="delete_paiement">
                                                    <input type="hidden" name="id" value="<?= (int)$p['id_paiement'] ?>">
                                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string)$csrf_token) ?>">
                                                    <button type="submit"
                                                            class="btn btn-sm rounded-circle d-flex align-items-center justify-content-center"
                                                            style="width: 34px; height: 34px; background: #FEE2E2; color: #DC2626; border: none;"
                                                            title="Supprimer">
                                                        <i class="fas fa-trash"></i>
                                                    </button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                <?php if ($vue === 'periode'): $rp = $recap_periodes[$cle_groupe]; ?>
                                <tr class="groupe-total">
                                    <td colspan="6" style="padding: 12px 15px;">Total <?= htmlspecialchars($inf_g['label']) ?> <span class="groupe-count">(hors annulés)</span></td>
                                    <?php if (!$isGestionnaire): ?>
                                    <td class="text-end"><?= number_format($rp['total'], 0, ',', ' ') ?> F</td>
                                    <td class="text-end"><?= number_format($rp['remise'], 0, ',', ' ') ?> F</td>
                                    <td class="text-end"><?= number_format($rp['paye'], 0, ',', ' ') ?> F</td>
                                    <td class="text-end"><?= number_format($rp['reste'], 0, ',', ' ') ?> F</td>
                                    <?php else: ?>
                                    <td class="text-end">***</td><td class="text-end">***</td><td class="text-end">***</td><td class="text-end">***</td>
                                    <?php endif; ?>
                                    <td colspan="6"></td>
                                </tr>
                                <?php endif; ?>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div class="text-center text-secondary py-4 mt-4 border-top">
                <small>&copy; <?= date('Y') ?> Centre Scolaire Henri Asnath — Tous droits réservés</small>
            </div>
        </div>
    </main>
</div>

<!-- ============================================================ -->
<!-- ===== MODAL NOUVEAU PAIEMENT ===== -->
<!-- ============================================================ -->
<div class="modal fade" id="modal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 rounded-4 shadow-lg" style="border-top: 5px solid #D4AF37 !important;">
            <div class="modal-header border-bottom" style="border-color: #E2E8F0 !important;">
                <h5 class="modal-title fw-black" style="font-family: 'Playfair Display', serif; color: #0A2540;">
                    <i class="fas fa-plus-circle me-2" style="color: #D4AF37;"></i>
                    <?= $edit_data ? 'Modifier' : 'Nouveau' ?> Paiement
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>

            <form method="POST" action="admin_paiements.php" id="paiementForm">
                <div class="modal-body p-4">
                    <input type="hidden" name="action" value="add_paiement">
                    <input type="hidden" name="edit_id" value="<?= $edit_data ? (int)$edit_data['id_paiement'] : 0 ?>">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string)$csrf_token) ?>">

                    <div class="family-toggle">
                        <input type="checkbox" name="mode_familial" id="mode_familial_checkbox" value="1">
                        <label for="mode_familial_checkbox" class="mb-0 fw-semibold"><i class="fas fa-users text-primary"></i> Activer le paiement familial</label>
                    </div>

                    <div class="family-section" id="family_section">
                        <div class="alert rounded-3 border-0 mb-3" style="background: #EFF6FF; border-left: 4px solid #3B82F6 !important;">
                            <small style="color: #1E40AF;">
                                <i class="fas fa-info-circle"></i>
                                <strong><?= count($familles) ?> famille(s)</strong> — un <strong>paiement et un reçu</strong> par enfant, basé sur les frais de sa classe. Option cantine facultative.
                            </small>
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-semibold small"><i class="fas fa-users text-primary"></i> Famille</label>
                            <select name="famille_id" id="famille_select" class="form-select rounded-3" onchange="chargerEnfantsFamille()">
                                <option value="">-- Choisir une famille --</option>
                                <?php foreach ($familles as $fam): ?>
                                    <option value="<?= htmlspecialchars((string)$fam['nom_famille']) ?>"><?= htmlspecialchars((string)$fam['nom_famille']) ?> (<?= (int)$fam['nb_eleves'] ?> enfant<?= ((int)$fam['nb_eleves'] > 1) ? 's' : '' ?>)</option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div id="enfants_container" class="mb-3">
                            <p class="text-secondary small">Sélectionnez une famille pour voir les enfants.</p>
                        </div>

                        <div class="row g-3">
                            <?php if (!$isGestionnaire): ?>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold small"><i class="fas fa-percent text-primary"></i> Réduction (FCFA)</label>
                                <input type="number" step="0.01" min="0" name="remise" id="remise_familiale" class="form-control rounded-3" value="0" oninput="updateFamilyTotalFromInputs()">
                            </div>
                            <?php else: ?>
                            <input type="hidden" name="remise" value="0">
                            <?php endif; ?>

                            <div class="col-md-6">
                                <label class="form-label fw-semibold small"><i class="fas fa-cash-register text-primary"></i> Caisse</label>
                                <select name="id_caisse" id="id_caisse_familiale" class="form-select rounded-3">
                                    <option value="">-- Sans caisse --</option>
                                    <?php foreach ($caisses as $c): ?>
                                        <option value="<?= (int)$c['id_caisse'] ?>"><?= htmlspecialchars((string)$c['nom']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="mt-3">
                            <label class="form-label fw-semibold small"><i class="fas fa-calendar-check text-primary"></i> Mois payé (paiement mensuel)</label>
                            <select name="mois_familial" id="mois_familial" class="form-select rounded-3">
                                <option value="">-- Non spécifié --</option>
                                <?php for ($i = 1; $i <= 12; $i++): ?>
                                    <option value="<?= $i ?>"><?= nomMois($i) ?></option>
                                <?php endfor; ?>
                            </select>
                        </div>

                        <label class="cantine-toggle" for="cantine_checkbox_fam">
                            <input type="checkbox" name="cantine" id="cantine_checkbox_fam" value="1" onchange="toggleCantineFam()">
                            <div>
                                <div class="label-txt"><i class="fas fa-utensils"></i> Ajouter l'option cantine</div>
                                <div class="label-sub">Facultatif — ajoute une ligne distincte sur le reçu</div>
                            </div>
                        </label>
                        <div class="cantine-box" id="cantine_box_fam">
                            <label><i class="fas fa-coins"></i> Montant cantine (FCFA)</label>
                            <input type="number" step="0.01" min="0" name="cantine_montant_fam" id="cantine_montant_fam" class="form-control rounded-3" value="<?= $cantine_montant_defaut > 0 ? (float)$cantine_montant_defaut : '' ?>" placeholder="Ex : 10000">
                        </div>

                        <?php if (!$isGestionnaire): ?>
                        <div class="family-total">
                            <div class="text-secondary">Sous-total brut : <span id="fam_subtotal_display">0</span> FCFA</div>
                            <div class="text-secondary">Réduction : - <span id="fam_reduction_display">0</span> FCFA</div>
                            <div class="final">Total net : <span id="fam_total_display">0</span> FCFA</div>
                        </div>
                        <?php endif; ?>

                        <input type="hidden" name="statut" value="valide">
                        <input type="hidden" name="mode_paiement" value="ESPECES">
                        <input type="hidden" name="date_paiement" value="<?= date('Y-m-d\TH:i') ?>">
                    </div>

                    <div id="normal_section">
                        <div class="search-eleve-wrapper mb-3">
                            <label class="form-label fw-semibold small">Rechercher un élève</label>
                            <input type="search" id="eleve_recherche" class="form-control rounded-3" autocomplete="off" placeholder="Nom, prénom ou matricule...">
                            <input type="hidden" name="eleve_id" id="eleve_id" value="<?= $edit_data ? (int)$edit_data['id_eleve'] : 0 ?>">
                            <div class="suggestions-box" id="eleve_suggestions"></div>
                            <div id="eleveInfos" class="form-text mt-2">Sélectionnez un élève pour remplir automatiquement ses informations.</div>
                        </div>

                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label fw-semibold small">Nom élève</label>
                                <input type="text" name="eleve_nom" id="eleve_nom" class="form-control rounded-3" readonly value="<?= $edit_data ? htmlspecialchars((string)($edit_data['eleve_nom'] ?? '')) : '' ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold small">Prénom élève</label>
                                <input type="text" name="eleve_prenom" id="eleve_prenom" class="form-control rounded-3" readonly value="<?= $edit_data ? htmlspecialchars((string)($edit_data['eleve_prenom'] ?? '')) : '' ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold small">Matricule</label>
                                <input type="text" name="eleve_matricule" id="eleve_matricule" class="form-control rounded-3" readonly value="<?= $edit_data ? htmlspecialchars((string)($edit_data['eleve_matricule'] ?? '')) : '' ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold small">Niveau</label>
                                <select name="niveau_id" class="form-select rounded-3">
                                    <option value="">Sélectionner</option>
                                    <?php foreach ($niveaux as $n): ?>
                                        <option value="<?= (int)$n['id_niveau'] ?>" <?= $edit_data && (int)($edit_data['eleve_niveau_id'] ?? 0) == (int)$n['id_niveau'] ? 'selected' : '' ?>><?= htmlspecialchars((string)$n['libelle']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-12">
                                <label class="form-label fw-semibold small">Classe</label>
                                <select name="classe_id" id="classe_id" class="form-select rounded-3" onchange="onClasseChange()">
                                    <option value="">Sélectionner</option>
                                    <?php foreach ($classes as $c): ?>
                                        <option value="<?= (int)$c['id_classe'] ?>" <?= $edit_data && (int)($edit_data['eleve_classe_id'] ?? 0) == (int)$c['id_classe'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars((string)$c['libelle']) ?> (<?= htmlspecialchars((string)$c['niveau_libelle']) ?>) — <?= number_format($frais_par_classe[(int)$c['id_classe']] ?? 0, 0, ',', ' ') ?> F
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <?php if ($edit_data): ?>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold small">Type de frais</label>
                                <select name="id_type_frais" id="id_type_frais" class="form-select rounded-3" onchange="onTypeFraisChange()">
                                    <option value="0">Aucun</option>
                                    <?php foreach ($types_frais as $tf): ?>
                                        <option value="<?= (int)$tf['id_type_frais'] ?>" <?= (int)$edit_data['id_type_frais'] == (int)$tf['id_type_frais'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars((string)$tf['libelle']) ?> — <?= number_format((float)$tf['montant'], 0, ',', ' ') ?> F
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold small">Caisse</label>
                                <select name="id_caisse" class="form-select rounded-3">
                                    <option value="">Sans caisse</option>
                                    <?php foreach ($caisses as $c): ?>
                                        <option value="<?= (int)$c['id_caisse'] ?>" <?= $edit_data && (int)$edit_data['id_caisse'] == (int)$c['id_caisse'] ? 'selected' : '' ?>><?= htmlspecialchars((string)$c['nom']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <?php else: ?>
                            <div class="col-md-12">
                                <label class="form-label fw-semibold small">Caisse</label>
                                <select name="id_caisse" class="form-select rounded-3">
                                    <option value="">Sans caisse</option>
                                    <?php foreach ($caisses as $c): ?>
                                        <option value="<?= (int)$c['id_caisse'] ?>"><?= htmlspecialchars((string)$c['nom']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <?php endif; ?>
                        </div>

                        <?php if (!$edit_data): ?>
                        <label class="cantine-toggle" for="cantine_checkbox">
                            <input type="checkbox" name="cantine" id="cantine_checkbox" value="1" onchange="toggleCantine()">
                            <div>
                                <div class="label-txt"><i class="fas fa-utensils"></i> Ajouter l'option cantine</div>
                                <div class="label-sub">Facultatif — un reçu distinct sera généré pour la cantine</div>
                            </div>
                        </label>
                        <div class="cantine-box" id="cantine_box">
                            <label><i class="fas fa-coins"></i> Montant cantine (FCFA)</label>
                            <input type="number" step="0.01" min="0" name="cantine_montant" id="cantine_montant" class="form-control rounded-3" value="<?= $cantine_montant_defaut > 0 ? (float)$cantine_montant_defaut : '' ?>" placeholder="Ex : 10000" oninput="onClasseChange()">
                        </div>
                        <?php endif; ?>

                        <?php if (!$isGestionnaire): ?>
                        <div class="alert rounded-3 border-0 mt-3 mb-0" style="background: #ECFDF5; border-left: 4px solid #10B981 !important;">
                            <small style="color: #065F46;">
                                <i class="fas fa-magic"></i> Les montants sont remplis <strong>automatiquement</strong> à partir des frais de la classe<?= $edit_data ? '' : ' (+ cantine si activée)' ?>.
                            </small>
                        </div>
                        <div class="row g-3 mt-1">
                            <div class="col-md-6">
                                <label class="form-label fw-semibold small">Montant total</label>
                                <input type="number" step="0.01" name="montant_total" id="montant_total" class="form-control rounded-3" required <?= $edit_data ? '' : 'readonly' ?> value="<?= $edit_data ? (float)$edit_data['montant_total'] : '' ?>" oninput="calculerReste()">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold small">Montant payé</label>
                                <input type="number" step="0.01" name="montant_paye" id="montant_paye" class="form-control rounded-3" required <?= $edit_data ? '' : 'readonly' ?> value="<?= $edit_data ? (float)$edit_data['montant_paye'] : '' ?>" oninput="calculerReste()">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold small">Remise</label>
                                <input type="number" step="0.01" name="remise" id="remise_normale" class="form-control rounded-3" value="<?= $edit_data ? (float)$edit_data['remise'] : '0' ?>" oninput="calculerReste()">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold small">Reste</label>
                                <input type="number" step="0.01" name="reste" id="reste" class="form-control rounded-3" readonly value="<?= $edit_data ? (float)$edit_data['reste'] : '' ?>" style="background: #FEF3C7; font-weight: 700; color: #92400E; border-color: #D4AF37;">
                            </div>
                        </div>
                        <?php else: ?>
                        <input type="hidden" name="montant_total" id="montant_total" value="<?= $edit_data ? (float)$edit_data['montant_total'] : '0' ?>">
                        <input type="hidden" name="montant_paye" id="montant_paye" value="<?= $edit_data ? (float)$edit_data['montant_paye'] : '0' ?>">
                        <input type="hidden" name="remise" value="<?= $edit_data ? (float)$edit_data['remise'] : '0' ?>">
                        <input type="hidden" name="reste" value="<?= $edit_data ? (float)$edit_data['reste'] : '0' ?>">
                        <div class="alert mt-3 rounded-3 border-0" style="background: #FFF3CD; color: #856404;">
                            <i class="fas fa-lock"></i> Les informations financières détaillées ne sont pas accessibles.
                        </div>
                        <?php endif; ?>
                    </div>

                    <div class="row g-3 mt-3">
                        <div class="col-md-6">
                            <label class="form-label fw-semibold small">Mode paiement</label>
                            <select name="mode_paiement" class="form-select rounded-3">
                                <option value="ESPECES" <?= $edit_data && $edit_data['mode_paiement'] === 'ESPECES' ? 'selected' : '' ?>>Espèces</option>
                                <option value="MOBILE_MONEY" <?= $edit_data && $edit_data['mode_paiement'] === 'MOBILE_MONEY' ? 'selected' : '' ?>>Mobile Money</option>
                                <option value="VIREMENT" <?= $edit_data && $edit_data['mode_paiement'] === 'VIREMENT' ? 'selected' : '' ?>>Virement</option>
                                <option value="CHEQUE" <?= $edit_data && $edit_data['mode_paiement'] === 'CHEQUE' ? 'selected' : '' ?>>Chèque</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold small">Statut</label>
                            <select name="statut" class="form-select rounded-3">
                                <option value="valide" <?= $edit_data && $edit_data['statut'] === 'valide' ? 'selected' : '' ?>>Validé</option>
                                <option value="annule" <?= $edit_data && $edit_data['statut'] === 'annule' ? 'selected' : '' ?>>Annulé</option>
                                <option value="partiel" <?= $edit_data && $edit_data['statut'] === 'partiel' ? 'selected' : '' ?>>Partiel</option>
                                <option value="impaye" <?= $edit_data && $edit_data['statut'] === 'impaye' ? 'selected' : '' ?>>Impayé</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold small">Date paiement</label>
                            <input type="datetime-local" name="date_paiement" class="form-control rounded-3" value="<?= $edit_data ? date('Y-m-d\TH:i', strtotime($edit_data['date_paiement'])) : date('Y-m-d\TH:i') ?>">
                        </div>
                        <div class="col-md-6" id="mois_group_bas">
                            <label class="form-label fw-semibold small"><i class="fas fa-calendar-check text-primary"></i> Mois payé (paiement mensuel)</label>
                            <select name="mois" class="form-select rounded-3">
                                <option value="">-- Non spécifié --</option>
                                <?php for ($i = 1; $i <= 12; $i++): ?>
                                    <option value="<?= $i ?>" <?= $edit_data && (int)$edit_data['mois'] == $i ? 'selected' : '' ?>><?= nomMois($i) ?></option>
                                <?php endfor; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold small">Numéro reçu</label>
                            <input type="text" name="numero_recu" class="form-control rounded-3" placeholder="Auto-généré si vide" value="<?= $edit_data ? htmlspecialchars((string)$edit_data['numero_recu']) : '' ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold small">Référence</label>
                            <input type="text" name="reference_paiement" class="form-control rounded-3" placeholder="Référence optionnelle" value="<?= $edit_data ? htmlspecialchars((string)$edit_data['reference_paiement']) : '' ?>">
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
                        <i class="fas fa-save me-1"></i> Enregistrer
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ===== MODAL DU REÇU ===== -->
<div class="modal" id="recuModal" style="display:none; position:fixed; inset:0; background:rgba(0,0,0,0.5); justify-content:center; align-items:center; z-index:2000;">
    <div class="recu-modal-content">
        <div class="recu-toolbar">
            <h3><i class="fas fa-receipt"></i> Aperçu du reçu</h3>
            <div class="recu-toolbar-actions">
                <button type="button" class="btn-send-recu" onclick="if (recuCourant) ouvrirEnvoiRecu(recuCourant)" style="background: linear-gradient(135deg, #3B82F6, #2563EB); color:white; padding:8px 16px; border:none; border-radius:8px; font-weight:700; cursor:pointer; display:inline-flex; align-items:center; gap:8px; font-size:13px;"><i class="fas fa-paper-plane"></i> Envoyer aux parents</button>
                <button type="button" class="btn-print-recu" onclick="window.print()"><i class="fas fa-print"></i> Imprimer</button>
                <button type="button" class="btn-close-recu" onclick="fermerRecu()">&times;</button>
            </div>
        </div>

        <div class="recu-zone">
            <div class="recu-entete">
                <div class="recu-logo-zone">
                    <div class="recu-logo-circle">
                        <svg class="recu-logo-svg" viewBox="0 0 130 130" xmlns="http://www.w3.org/2000/svg">
                            <defs>
                                <path id="arcHaut" d="M 65,65 m -52,0 a 52,52 0 1,1 104,0" />
                                <path id="arcBas"  d="M 65,65 m -52,0 a 52,52 0 1,0 104,0" />
                            </defs>
                            <text class="recu-arc-text"><textPath href="#arcHaut" startOffset="50%" text-anchor="middle">CENTRE SCOLAIRE</textPath></text>
                            <text class="recu-arc-text"><textPath href="#arcBas" startOffset="50%" text-anchor="middle">HENRI ASNATH</textPath></text>
                        </svg>
                        <img src="de.jpg" alt="Logo CSHA" class="recu-logo-img">
                    </div>
                </div>
                <div class="recu-titre-zone">
                    <h2>CENTRE SCOLAIRE</h2>
                    <h1>HENRI ASNATH</h1>
                    <div class="devise">Travail - Rigueur - Réussite</div>
                    <div class="contact">Tél. : 06 884 14 30</div>
                    <div class="contact">Brazzaville - Rép. du Congo</div>
                </div>
                <div class="recu-boxes-zone">
                    <div class="recu-box"><span class="box-label">N°</span><span class="box-value" id="recu_numero">—</span></div>
                    <div class="recu-box"><span class="box-label">Classe</span><span class="box-value" id="recu_classe">—</span></div>
                    <div class="recu-box small"><span class="box-label">Montant<br>(en chiffres)</span><span class="box-value" id="recu_montant_chiffres">—</span></div>
                </div>
            </div>

            <div class="recu-corps">
                <div class="recu-ligne-eleve">
                    <span class="lbl">Reçu de l'élève :</span>
                    <span class="dotted-fill" id="recu_eleve_nom">—</span>
                    <span class="lbl">la somme de</span>
                </div>
                <div class="recu-lignes-montant">
                    <div class="recu-ligne-dotted filled"><span class="left" id="recu_montant_lettres">—</span></div>
                    <div class="recu-ligne-dotted"></div>
                    <div class="recu-ligne-dotted"></div>
                </div>
                <div class="recu-en-lettres">(En toutes lettres)</div>

                <div class="recu-ligne-pour">
                    <span class="lbl">Pour :</span>
                    <span class="dotted-fill">
                        <span id="recu_pour">—</span>
                        <span class="recu-mois-encadre" id="recu_mois_badge" style="display:none;"><i class="fas fa-calendar-check"></i> <span id="recu_mois_texte">—</span></span>
                    </span>
                </div>

                <div class="recu-signature">
                    <div class="lieu-date">Brazzaville, le <span id="recu_date_j">....</span> / <span id="recu_date_m">....</span> / 20<span id="recu_date_a">....</span></div>
                    <div class="signature-label" id="recu_sig_label">La Gestionnaire</div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- ===== MODAL ENVOI DU REÇU AUX PARENTS ===== -->
<div class="modal fade" id="envoiModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 rounded-4 shadow-lg" style="border-top: 5px solid #3B82F6 !important;">
            <div class="modal-header border-bottom" style="border-color: #E2E8F0 !important;">
                <h5 class="modal-title fw-bold" style="color: #0A2540;">
                    <i class="fas fa-paper-plane me-2" style="color: #3B82F6;"></i>
                    Envoyer le reçu aux parents
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <p id="envoi_resume" class="text-secondary small mb-3"></p>

                <div class="alert rounded-3 border-0 mb-3" id="envoi_hint" style="display:none; background:#FEF3C7; color:#92400E;">
                    <i class="fas fa-info-circle"></i> Aucun contact enregistré pour les parents de cet élève : saisissez-le ci-dessous.
                </div>

                <div class="mb-3">
                    <label class="form-label fw-semibold small">Parent / tuteur</label>
                    <input type="text" id="envoi_parent_nom" class="form-control rounded-3" placeholder="Nom du parent (optionnel)" oninput="majMessageEnvoi()">
                </div>
                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label class="form-label fw-semibold small"><i class="fab fa-whatsapp" style="color: #25D366;"></i> Téléphone / WhatsApp</label>
                        <input type="tel" id="envoi_tel" class="form-control rounded-3" placeholder="Ex : 06 884 14 30">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-semibold small"><i class="fas fa-envelope text-primary"></i> E-mail</label>
                        <input type="email" id="envoi_email" class="form-control rounded-3" placeholder="parent@exemple.com">
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold small">Message (WhatsApp / copie)</label>
                    <textarea id="envoi_message" class="form-control rounded-3" rows="10" oninput="messageModifie = true"></textarea>
                </div>

                <div class="d-flex flex-wrap gap-2">
                    <button type="button" class="btn rounded-pill fw-semibold px-4" style="background:#25D366; color:white; border:none;" onclick="envoyerWhatsApp()"><i class="fab fa-whatsapp me-1"></i> WhatsApp</button>
                    <form method="POST" action="admin_paiements.php" id="envoiEmailForm" onsubmit="return preparerEnvoiEmail()" style="display:inline;">
                        <input type="hidden" name="action" value="send_recu_email">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string)$csrf_token) ?>">
                        <input type="hidden" name="id_paiement" id="envoi_id_paiement" value="0">
                        <input type="hidden" name="email" id="envoi_email_h" value="">
                        <input type="hidden" name="parent_nom" id="envoi_parent_nom_h" value="">
                        <button type="submit" class="btn rounded-pill fw-semibold px-4" style="background: #3B82F6; color: white; border: none;"><i class="fas fa-envelope me-1"></i> E-mail</button>
                    </form>
                    <button type="button" class="btn rounded-pill fw-semibold px-4" style="background: #94a3b8; color: white; border: none;" onclick="copierMessage()"><i class="fas fa-copy me-1"></i> Copier</button>
                    <button type="button" class="btn rounded-pill fw-semibold px-4" style="background: #94a3b8; color: white; border: none;" data-bs-dismiss="modal">Fermer</button>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
var IS_GESTIONNAIRE = <?= $isGestionnaire ? 'true' : 'false' ?>;
var elevesData = <?= $eleves_json ?>;
var typesFraisData = <?= $types_frais_json ?>;
var classesData = <?= $classes_json ?>;
var typesFraisParClasse = <?= $types_frais_par_classe_json ?>;
var typesFraisParNiveau = <?= $types_frais_par_niveau_json ?>;
var typesFraisGeneraux  = <?= $types_frais_generaux_json ?>;

var PERIODES = <?= json_encode($PERIODES, JSON_UNESCAPED_UNICODE) ?>;
var ORDRE_PERIODES = Object.keys(PERIODES);

// Bootstrap modal instances
var modalPaiement = new bootstrap.Modal(document.getElementById('modal'));
var modalEnvoi = new bootstrap.Modal(document.getElementById('envoiModal'));

function nombreEnLettres(n) {
    n = Math.round(parseFloat(n) || 0);
    if (n === 0) return 'ZÉRO';
    const unites = ['', 'un', 'deux', 'trois', 'quatre', 'cinq', 'six', 'sept', 'huit', 'neuf', 'dix', 'onze', 'douze', 'treize', 'quatorze', 'quinze', 'seize', 'dix-sept', 'dix-huit', 'dix-neuf'];
    const dizaines = ['', '', 'vingt', 'trente', 'quarante', 'cinquante', 'soixante', 'soixante', 'quatre-vingt', 'quatre-vingt'];
    function convert(num) {
        if (num < 20) return unites[num];
        if (num < 100) {
            const d = Math.floor(num / 10); const u = num % 10;
            if (d === 7 || d === 9) return dizaines[d] + '-' + unites[10 + u];
            if (d === 8 && u === 0) return 'quatre-vingts';
            if (u === 0) return dizaines[d];
            if (u === 1 && (d === 2 || d === 3 || d === 4 || d === 5 || d === 6)) return dizaines[d] + '-et-un';
            return dizaines[d] + '-' + unites[u];
        }
        if (num < 1000) {
            const c = Math.floor(num / 100); const r = num % 100;
            let res = (c === 1) ? 'cent' : unites[c] + ' cent';
            if (r === 0 && c > 1) res += 's';
            if (r > 0) res += ' ' + convert(r);
            return res;
        }
        if (num < 1000000) {
            const m = Math.floor(num / 1000); const r = num % 1000;
            let res = (m === 1) ? 'mille' : convert(m) + ' mille';
            if (r > 0) res += ' ' + convert(r);
            return res;
        }
        if (num < 1000000000) {
            const m = Math.floor(num / 1000000); const r = num % 1000000;
            let res = (m === 1) ? 'un million' : convert(m) + ' millions';
            if (r > 0) res += ' ' + convert(r);
            return res;
        }
        return String(n);
    }
    return convert(n).toUpperCase() + ' FRANCS CFA';
}

var recuCourant = null;
var messageModifie = false;
var INDICATIF_PAYS = '242';

function afficherRecu(data) {
    recuCourant = data;
    function txt(v) { return (v === null || v === undefined || v === '') ? '—' : String(v); }
    function fmtNum(n) { return (parseFloat(n) || 0).toLocaleString('fr-FR'); }

    document.getElementById('recu_numero').textContent = txt(data.numero_recu);
    document.getElementById('recu_classe').textContent = txt(data.classe);
    document.getElementById('recu_montant_chiffres').textContent = fmtNum(data.montant_paye) + ' F';
    document.getElementById('recu_eleve_nom').textContent = txt(data.eleve_nom);
    document.getElementById('recu_montant_lettres').textContent = nombreEnLettres(data.montant_paye);

    var pourTexte = data.type_frais || 'Frais scolaires';
    if (data.mode_paiement) pourTexte += ' (' + data.mode_paiement + ')';
    document.getElementById('recu_pour').textContent = pourTexte + ' ';

    var moisBadge = document.getElementById('recu_mois_badge');
    var moisTexte = document.getElementById('recu_mois_texte');
    if (data.mois_num > 0 && data.mois_annee) {
        moisTexte.textContent = data.mois_annee;
        moisBadge.style.display = 'inline-block';
    } else { moisBadge.style.display = 'none'; }

    document.getElementById('recu_date_j').textContent = txt(data.date_jour);
    document.getElementById('recu_date_m').textContent = txt(data.date_mois);
    document.getElementById('recu_date_a').textContent = txt(data.date_annee);

    var sigLabel = data.recu_par_role || 'GESTIONNAIRE';
    sigLabel = sigLabel.replace(/_/g, ' ');
    sigLabel = sigLabel.charAt(0).toUpperCase() + sigLabel.slice(1).toLowerCase();
    if (sigLabel.toUpperCase() === 'GESTIONNAIRE' || !data.recu_par_role) { sigLabel = 'La Gestionnaire'; }
    else { sigLabel = 'Le/La ' + sigLabel; }
    document.getElementById('recu_sig_label').textContent = sigLabel;

    document.getElementById('recuModal').style.display = 'flex';
    document.body.style.overflow = 'hidden';
}

function fermerRecu() {
    document.getElementById('recuModal').style.display = 'none';
    document.body.style.overflow = '';
}

/* =========================================================
   OPTION CANTINE
   ========================================================= */
function toggleCantine() {
    var cb = document.getElementById('cantine_checkbox');
    var box = document.getElementById('cantine_box');
    if (!cb || !box) return;
    if (cb.checked) {
        box.classList.add('active');
        var m = document.getElementById('cantine_montant');
        if (m && !m.value) m.focus();
    } else {
        box.classList.remove('active');
    }
    onClasseChange();
}

function toggleCantineFam() {
    var cb = document.getElementById('cantine_checkbox_fam');
    var box = document.getElementById('cantine_box_fam');
    if (!cb || !box) return;
    if (cb.checked) {
        box.classList.add('active');
        var m = document.getElementById('cantine_montant_fam');
        if (m && !m.value) m.focus();
    } else {
        box.classList.remove('active');
    }
    updateFamilyTotalFromInputs();
}

function getCantineMontant(mode) {
    if (mode === 'fam') {
        var cb = document.getElementById('cantine_checkbox_fam');
        var inp = document.getElementById('cantine_montant_fam');
        if (cb && cb.checked && inp) return parseFloat(inp.value) || 0;
    } else {
        var cb2 = document.getElementById('cantine_checkbox');
        var inp2 = document.getElementById('cantine_montant');
        if (cb2 && cb2.checked && inp2) return parseFloat(inp2.value) || 0;
    }
    return 0;
}

/* =========================================================
   FAMILLE
   ========================================================= */
function toggleFamilyMode() {
    var isChecked = document.getElementById('mode_familial_checkbox').checked;
    var familySection = document.getElementById('family_section');
    var normalSection = document.getElementById('normal_section');
    var familyFields = familySection.querySelectorAll('select, input');
    var normalFields = normalSection.querySelectorAll('input, select');
    var moisBas = document.getElementById('mois_group_bas');
    if (isChecked) {
        familySection.classList.add('active');
        normalSection.style.display = 'none';
        familyFields.forEach(function(f) { f.disabled = false; });
        normalFields.forEach(function(f) { f.disabled = true; });
        if (moisBas) moisBas.style.display = 'none';
    } else {
        familySection.classList.remove('active');
        normalSection.style.display = 'block';
        familyFields.forEach(function(f) { f.disabled = true; });
        normalFields.forEach(function(f) { f.disabled = false; });
        if (moisBas) moisBas.style.display = '';
    }
}

function escapeHtml(value) {
    return String(value || '').replace(/[&<>'"]/g, function(c) {
        return {'&':'&amp;', '<':'&lt;', '>':'&gt;', "'":'&#039;', '"':'&quot;'}[c];
    });
}

function remplirEleve(eleve) {
    document.getElementById('eleve_id').value = eleve.id;
    document.getElementById('eleve_recherche').value = eleve.prenom + ' ' + eleve.nom;
    document.getElementById('eleve_nom').value = eleve.nom;
    document.getElementById('eleve_prenom').value = eleve.prenom;
    document.getElementById('eleve_matricule').value = eleve.matricule || '';
    var niveau = document.querySelector('select[name="niveau_id"]');
    if (niveau) niveau.value = eleve.id_niveau || '';
    var classe = document.getElementById('classe_id');
    if (classe) classe.value = eleve.id_classe || '';
    var infos = document.getElementById('eleveInfos');
    if (infos) infos.textContent = 'Niveau : ' + (eleve.niveau || '-') + ' | Classe : ' + (eleve.classe || '-') + ' | Matricule : ' + (eleve.matricule || '-');
    document.getElementById('eleve_suggestions').style.display = 'none';
    onClasseChange();
}

function rechercherEleve() {
    var input = document.getElementById('eleve_recherche');
    var box = document.getElementById('eleve_suggestions');
    var terme = input.value.trim().toLowerCase();
    document.getElementById('eleve_id').value = '';
    if (terme.length < 2) { box.innerHTML = ''; box.style.display = 'none'; return; }
    var resultats = elevesData.filter(function(eleve) {
        return (eleve.nom + ' ' + eleve.prenom + ' ' + eleve.matricule).toLowerCase().indexOf(terme) !== -1;
    }).slice(0, 8);
    box.innerHTML = resultats.length ? resultats.map(function(eleve, index) {
        return '<div class="suggestion-item" data-index="' + index + '"><strong>' + escapeHtml(eleve.prenom + ' ' + eleve.nom) + '</strong><div class="detail">' + escapeHtml(eleve.matricule || '-') + ' | ' + escapeHtml(eleve.classe || '-') + '</div></div>';
    }).join('') : '<div class="suggestion-item">Aucun élève trouvé</div>';
    box.style.display = 'block';
    box.querySelectorAll('.suggestion-item[data-index]').forEach(function(item) {
        item.addEventListener('mousedown', function(event) {
            event.preventDefault();
            remplirEleve(resultats[Number(item.dataset.index)]);
        });
    });
}

function chargerEnfantsFamille() {
    var familleNom = document.getElementById('famille_select').value;
    var container = document.getElementById('enfants_container');
    if (!familleNom) { container.innerHTML = '<p class="text-secondary small">Sélectionnez une famille.</p>'; updateFamilyTotalFromInputs(); return; }
    var enfants = elevesData.filter(function(e) { return String(e.famille) === String(familleNom); });
    if (enfants.length === 0) { container.innerHTML = '<p class="text-danger small">Aucun enfant actif trouvé.</p>'; updateFamilyTotalFromInputs(); return; }
    var html = '<h6 class="fw-bold mb-3"><i class="fas fa-children text-primary"></i> ' + enfants.length + ' enfant(s) :</h6>';
    var totalBrut = 0;
    enfants.forEach(function(enfant) {
        var niveauLabel = enfant.niveau || 'N/A';
        var classeLabel = enfant.classe || 'Non attribuée';
        var montant = 0;
        if (enfant.id_classe && classesData[enfant.id_classe]) {
            montant = parseFloat(classesData[enfant.id_classe].montant) || 0;
        }
        totalBrut += montant;
        html += '<div class="family-child-row">' +
            '<div class="child-info">' +
                '<div style="font-size: 0.9rem;">' + escapeHtml(enfant.prenom) + ' ' + escapeHtml(enfant.nom) + ' (' + escapeHtml(enfant.matricule || '-') + ')</div>' +
                '<div class="mt-2">' +
                    '<span class="badge-niveau">Niveau : ' + escapeHtml(niveauLabel) + '</span>' +
                    '<span class="badge-classe">Classe : ' + escapeHtml(classeLabel) + '</span>' +
                    '<span class="badge-frais">Frais : ' + montant.toLocaleString('fr-FR') + ' F</span>' +
                '</div>' +
            '</div>' +
            '<input type="number" step="0.01" name="montant_enfant[]" value="' + montant.toFixed(2) + '" readonly>' +
        '</div>';
    });
    container.innerHTML = html;
    updateFamilyTotalFromInputs();
}

function updateFamilyTotalFromInputs() {
    var inputs = document.querySelectorAll('input[name="montant_enfant[]"]');
    var remiseInput = document.getElementById('remise_familiale');
    var remise = remiseInput ? (parseFloat(remiseInput.value) || 0) : 0;
    var totalBrut = 0;
    inputs.forEach(function(input) { totalBrut += parseFloat(input.value) || 0; });
    var cantine = getCantineMontant('fam');
    var totalNet = Math.max(0, totalBrut + cantine - remise);
    var s = document.getElementById('fam_subtotal_display');
    var r = document.getElementById('fam_reduction_display');
    var d = document.getElementById('fam_total_display');
    if (s) s.textContent = (totalBrut + cantine).toLocaleString('fr-FR');
    if (r) r.textContent = remise.toLocaleString('fr-FR');
    if (d) d.textContent = totalNet.toLocaleString('fr-FR');
}

/* =========================================================
   NORMAL : calcul des montants
   ========================================================= */
function onClasseChange() {
    var classeId = document.getElementById('classe_id');
    if (!classeId) return;
    var id = classeId.value;
    var mtInput = document.getElementById('montant_total');
    var mpInput = document.getElementById('montant_paye');
    var typeFraisSelect = document.getElementById('id_type_frais');
    var base = 0;

    if (typeFraisSelect && typeFraisSelect.value && typeFraisSelect.value !== '0' && typesFraisData[typeFraisSelect.value]) {
        base = parseFloat(typesFraisData[typeFraisSelect.value].montant) || 0;
    } else if (id && classesData[id]) {
        base = parseFloat(classesData[id].montant) || 0;
    }

    var cantine = getCantineMontant('normal');
    var total = base + cantine;

    if (mtInput) mtInput.value = total.toFixed(2);
    if (mpInput) mpInput.value = total.toFixed(2);
    calculerReste();
}

function onTypeFraisChange() {
    onClasseChange();
}

function calculerReste() {
    <?php if (!$isGestionnaire): ?>
    var mtInput = document.getElementById('montant_total');
    var mpInput = document.getElementById('montant_paye');
    var ri = document.getElementById('reste');
    if (!mtInput || !mpInput || !ri) return;
    var mt = parseFloat(mtInput.value) || 0;
    var mp = parseFloat(mpInput.value) || 0;
    var remiseInput = document.getElementById('remise_normale');
    var r = remiseInput ? (parseFloat(remiseInput.value) || 0) : 0;
    var reste = Math.max(0, mt - mp - r);
    ri.value = reste.toFixed(2);
    <?php endif; ?>
}

/* =========================================================
   MESSAGES & ENVOI
   ========================================================= */
function fmtMontantMsg(n) { return (parseFloat(n) || 0).toLocaleString('fr-FR') + ' F CFA'; }

function messageRecu(d, parentNom) {
    var l = [];
    l.push('Bonjour' + (parentNom ? ' ' + parentNom : '') + ',');
    l.push('');
    l.push('Voici le reçu N° ' + (d.numero_recu || '-') + ' du Centre Scolaire Henri Asnath.');
    l.push('');
    l.push('Élève : ' + (d.eleve_nom || '-') + (d.classe && d.classe !== '-' ? ' (' + d.classe + ')' : ''));
    l.push('Rubrique : ' + (d.type_frais || 'Frais scolaires') + (d.mois_annee ? ' - ' + d.mois_annee : ''));
    l.push('Montant payé : ' + fmtMontantMsg(d.montant_paye));
    if ((parseFloat(d.reste) || 0) > 0) l.push('Reste à payer : ' + fmtMontantMsg(d.reste));
    l.push('Mode de paiement : ' + String(d.mode_paiement || '').replace(/_/g, ' '));
    l.push('Date : ' + (d.date_paiement || '-'));
    l.push('');
    l.push('Merci de votre confiance.');
    l.push('Centre Scolaire Henri Asnath - Tél. : 06 884 14 30');
    return l.join('\n');
}

function ouvrirEnvoiRecu(d) {
    recuCourant = d;
    messageModifie = false;
    document.getElementById('envoi_resume').textContent =
        'Reçu N° ' + (d.numero_recu || '-') + ' — ' + (d.eleve_nom || '') + ' — ' + fmtMontantMsg(d.montant_paye);
    document.getElementById('envoi_parent_nom').value = d.parent_nom || '';
    document.getElementById('envoi_tel').value = d.parent_tel || '';
    document.getElementById('envoi_email').value = d.parent_email || '';
    document.getElementById('envoi_hint').style.display = (d.parent_tel || d.parent_email) ? 'none' : 'flex';
    document.getElementById('envoi_message').value = messageRecu(d, d.parent_nom || '');
    modalEnvoi.show();
}

function fermerEnvoi() {
    modalEnvoi.hide();
}

function majMessageEnvoi() {
    if (messageModifie || !recuCourant) return;
    document.getElementById('envoi_message').value = messageRecu(recuCourant, document.getElementById('envoi_parent_nom').value.trim());
}

function normaliserTel(t) {
    var brut = String(t || '').trim();
    var international = /^(\+|00)/.test(brut);
    var d = brut.replace(/\D/g, '');
    if (d.indexOf('00') === 0) d = d.slice(2);
    if (international) return d;
    if (d.indexOf(INDICATIF_PAYS) === 0 && d.length >= 11) return d;
    return INDICATIF_PAYS + d;
}

function envoyerWhatsApp() {
    var num = normaliserTel(document.getElementById('envoi_tel').value);
    if (num.length < 10) { alert('Saisissez un numéro de téléphone valide.'); return; }
    var msg = document.getElementById('envoi_message').value;
    window.open('https://wa.me/' + num + '?text=' + encodeURIComponent(msg), '_blank');
}

function preparerEnvoiEmail() {
    var email = document.getElementById('envoi_email').value.trim();
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) { alert('Saisissez une adresse e-mail valide.'); return false; }
    if (!recuCourant || !recuCourant.id_paiement) { alert('Reçu introuvable.'); return false; }
    document.getElementById('envoi_id_paiement').value = recuCourant.id_paiement;
    document.getElementById('envoi_email_h').value = email;
    document.getElementById('envoi_parent_nom_h').value = document.getElementById('envoi_parent_nom').value.trim();
    return true;
}

function copierMessage() {
    var ta = document.getElementById('envoi_message');
    var texte = ta.value;
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(texte).then(function() { alert('Message copié.'); });
    } else {
        ta.select();
        document.execCommand('copy');
        alert('Message copié.');
    }
}

document.addEventListener('DOMContentLoaded', function() {
    var editData = <?= json_encode($edit_data) ?>;
    var searchInput = document.getElementById('eleve_recherche');
    if (searchInput) {
        searchInput.addEventListener('input', rechercherEleve);
        searchInput.addEventListener('focus', rechercherEleve);
        searchInput.addEventListener('blur', function() {
            setTimeout(function() { document.getElementById('eleve_suggestions').style.display = 'none'; }, 150);
        });
    }
    var familyCheckbox = document.getElementById('mode_familial_checkbox');
    if (familyCheckbox) {
        familyCheckbox.addEventListener('change', function() {
            toggleFamilyMode();
            if (familyCheckbox.checked) chargerEnfantsFamille();
        });
        toggleFamilyMode();
    }
    var remiseInput = document.getElementById('remise_familiale');
    if (remiseInput) remiseInput.addEventListener('input', updateFamilyTotalFromInputs);

    var cantineFamInput = document.getElementById('cantine_montant_fam');
    if (cantineFamInput) cantineFamInput.addEventListener('input', updateFamilyTotalFromInputs);

    var initialEleveId = document.getElementById('eleve_id');
    if (initialEleveId && initialEleveId.value) {
        var initialEleve = elevesData.find(function(e) { return String(e.id) === String(initialEleveId.value); });
        if (initialEleve) remplirEleve(initialEleve);
    }
    if (editData && editData.id_famille) {
        var mc = document.getElementById('mode_familial_checkbox');
        if (mc) { mc.checked = true; toggleFamilyMode(); }
        var sel = document.getElementById('famille_select');
        if (sel) { sel.value = editData.id_famille; chargerEnfantsFamille(); }
    }
    calculerReste();

    var recuModal = document.getElementById('recuModal');
    if (recuModal) recuModal.addEventListener('click', function(e) { if (e.target === recuModal) fermerRecu(); });
    document.addEventListener('keydown', function(e) {
        if (e.key !== 'Escape') return;
        if (recuModal.style.display === 'flex') { fermerRecu(); return; }
    });

    <?php if ($edit_data): ?>
    modalPaiement.show();
    <?php endif; ?>
});
</script>

</body>
</html>