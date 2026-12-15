<?php
// parent_recus_embed.php
// Vue parent embarquée dans admin_paiements.php
// Auto-suffisant : charge lui-même les variables nécessaires.
// Le reçu est IDENTIQUE à celui de la page paiement.

// =========================================================
// CHARGEMENT AUTONOME DU CONTEXTE
// (au cas où le fichier est ouvert seul, ou inclus depuis admin_paiements.php)
// =========================================================
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($pdo)) {
    require_once __DIR__ . '/database.php';
}

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

// Détermine le type d'utilisateur et charge le parent connecté
/** @var string $type_utilisateur */
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';

/** @var int $user_id */
$user_id = (int)($_SESSION['user_id'] ?? 0);

/** @var array<string,mixed>|null $user */
if (!isset($user) || !is_array($user)) {
    $user = null;
}

// Si l'utilisateur n'est pas encore chargé (cas d'accès direct au fichier), on le charge
if ($user === null) {
    if ($type_utilisateur === 'parent') {
        $stmt = $pdo->prepare("SELECT * FROM parents_tuteurs WHERE id_parent = ?");
        $stmt->execute([$user_id]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
    } elseif ($type_utilisateur === 'personnel') {
        $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ?");
        $stmt->execute([$user_id]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
    } elseif ($type_utilisateur === 'enseignant') {
        $stmt = $pdo->prepare("SELECT * FROM enseignants WHERE id_enseignant = ?");
        $stmt->execute([$user_id]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
    } else {
        $stmt = $pdo->prepare("SELECT u.*, r.nom_role FROM utilisateurs u LEFT JOIN roles r ON u.id_role = r.id_role WHERE u.id_utilisateur = ?");
        $stmt->execute([$user_id]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
    }
}

// Sécurité : ce fichier est réservé aux parents
if ($type_utilisateur !== 'parent' || empty($user)) {
    header('Location: login.php');
    exit;
}

// Détection de la clé primaire eleves
/** @var string $primary_key */
if (!isset($primary_key)) {
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM eleves LIKE 'id_eleve'");
        $primary_key = $stmt->rowCount() > 0 ? 'id_eleve' : 'id';
    } catch (PDOException $e) {
        $primary_key = 'id';
    }
}

// Le parent lui-même
/** @var array<string,mixed> $parent */
$parent = $user;
$parent_nom = trim(($parent['prenom'] ?? '') . ' ' . ($parent['nom'] ?? ''));

// =========================================================
// UTILITAIRES
// =========================================================
if (!function_exists('nomMois')) {
    /**
     * @param int|string $num
     */
    function nomMois($num): string {
        $num = (int)$num;
        $mois = [
            1 => 'Janvier', 2 => 'Février', 3 => 'Mars', 4 => 'Avril',
            5 => 'Mai', 6 => 'Juin', 7 => 'Juillet', 8 => 'Août',
            9 => 'Septembre', 10 => 'Octobre', 11 => 'Novembre', 12 => 'Décembre'
        ];
        return $mois[$num] ?? '';
    }
}

// =========================================================
// ENFANTS DU PARENT
// =========================================================
$parent_enfants = [];
try {
    $has_id_parent = false;
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM eleves LIKE 'id_parent'");
        $has_id_parent = $stmt->rowCount() > 0;
    } catch (PDOException $e) {}

    if ($has_id_parent) {
        $stmt = $pdo->prepare("SELECT `$primary_key` AS id_eleve, nom, prenom, matricule, famille, id_classe
                                FROM eleves
                                WHERE id_parent = ? AND statut = 'ACTIF'
                                ORDER BY nom, prenom");
        $stmt->execute([$user_id]);
        $parent_enfants = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // Fallback : recherche par famille
    if (empty($parent_enfants)) {
        $fam = trim((string)($parent['famille'] ?? ''));
        if ($fam !== '') {
            $stmt = $pdo->prepare("SELECT `$primary_key` AS id_eleve, nom, prenom, matricule, famille, id_classe
                                    FROM eleves
                                    WHERE famille = ? AND statut = 'ACTIF'
                                    ORDER BY nom, prenom");
            $stmt->execute([$fam]);
            $parent_enfants = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    }
} catch (PDOException $e) {
    $parent_enfants = [];
}

$ids_enfants = array_map(function($e) { return (int)$e['id_eleve']; }, $parent_enfants);

// =========================================================
// FILTRES
// =========================================================
$f_enfant   = (int)($_GET['enfant'] ?? 0);
$f_search   = trim((string)($_GET['search'] ?? ''));
$f_date_deb = trim((string)($_GET['date_debut'] ?? ''));
$f_date_fin = trim((string)($_GET['date_fin'] ?? ''));

// =========================================================
// PAIEMENTS DES ENFANTS
// =========================================================
$paiements = [];
if (!empty($ids_enfants)) {
    $ph = implode(',', array_fill(0, count($ids_enfants), '?'));
    $sql = "SELECT p.*,
                   e.nom, e.prenom, e.matricule, e.famille AS eleve_famille,
                   cls.libelle AS classe_libelle, nv.libelle AS niveau_libelle,
                   tf.libelle AS type_frais_libelle,
                   c.nom AS caisse_nom,
                   COALESCE(NULLIF(TRIM(CONCAT(COALESCE(u_recu.prenom,''), ' ', COALESCE(u_recu.nom,''))), ''),
                            NULLIF(TRIM(CONCAT(COALESCE(pa_recu.prenom,''), ' ', COALESCE(pa_recu.nom,''))), '')) AS recu_par_nom,
                   r_recu.nom_role AS recu_par_role
            FROM paiements p
            LEFT JOIN eleves e ON e.`$primary_key` = p.id_eleve
            LEFT JOIN classes cls ON cls.id_classe = e.id_classe
            LEFT JOIN niveaux nv ON nv.id_niveau = cls.id_niveau
            LEFT JOIN types_frais tf ON tf.id_type_frais = p.id_type_frais
            LEFT JOIN caisses c ON c.id_caisse = p.id_caisse
            LEFT JOIN utilisateurs u_recu ON u_recu.id_utilisateur = p.recu_par
            LEFT JOIN personnel_administratif pa_recu ON pa_recu.id_personnel = p.recu_par
            LEFT JOIN roles r_recu ON r_recu.id_role = p.id_roles
            WHERE p.id_eleve IN ($ph)
              AND p.statut != 'annule'
            ORDER BY p.date_paiement DESC, p.id_paiement DESC";
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($ids_enfants);
        $paiements = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $paiements = [];
    }
}

// Filtrage
$paiements_filtres = array_filter($paiements, function($p) use ($f_enfant, $f_search, $f_date_deb, $f_date_fin) {
    if ($f_enfant > 0 && (int)$p['id_eleve'] !== $f_enfant) return false;
    if ($f_date_deb !== '' && date('Y-m-d', strtotime($p['date_paiement'])) < $f_date_deb) return false;
    if ($f_date_fin !== '' && date('Y-m-d', strtotime($p['date_paiement'])) > $f_date_fin) return false;
    if ($f_search !== '') {
        $hay = strtolower(
            ($p['numero_recu'] ?? '') . ' ' .
            ($p['nom'] ?? '') . ' ' .
            ($p['prenom'] ?? '') . ' ' .
            ($p['type_frais_libelle'] ?? '')
        );
        if (strpos($hay, strtolower($f_search)) === false) return false;
    }
    return true;
});
$paiements_filtres = array_values($paiements_filtres);

$total_paye_global = 0;
foreach ($paiements_filtres as $p) $total_paye_global += (float)($p['montant_paye'] ?? 0);

$mois_courant  = (int)date('n');
$annee_courante = (int)date('Y');
$total_mois_courant = 0;
foreach ($paiements_filtres as $p) {
    if ((int)date('n', strtotime($p['date_paiement'])) === $mois_courant
        && (int)date('Y', strtotime($p['date_paiement'])) === $annee_courante) {
        $total_mois_courant += (float)($p['montant_paye'] ?? 0);
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Mes reçus - Centre Scolaire Henri Asnath</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<style>
* { margin:0; padding:0; box-sizing:border-box; }
body {
    font-family: 'Georgia', 'Times New Roman', serif;
    background: #F4F4F4;
    color: #222;
    line-height: 1.5;
    font-size: 14px;
}
a { color: #1E40AF; text-decoration: none; }
a:hover { text-decoration: underline; }

.header {
    background: #FFFFFF;
    border-bottom: 3px solid #1E40AF;
    padding: 18px 30px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    box-shadow: 0 1px 3px rgba(0,0,0,0.08);
}
.header .brand { display:flex; align-items:center; gap:14px; }
.header .brand img {
    width:50px; height:50px; border-radius:50%;
    border:2px solid #1E40AF; object-fit:cover;
}
.header .brand h1 { font-size:20px; font-weight:700; color:#0F172A; letter-spacing:0.5px; }
.header .brand p  { font-size:12px; color:#666; font-style:italic; }
.header .user { text-align:right; font-size:13px; }
.header .user .name { font-weight:700; color:#0F172A; font-size:14px; }
.header .user .role { color:#888; font-size:11px; text-transform:uppercase; letter-spacing:0.5px; }

.container { max-width:1200px; margin:24px auto; padding:0 20px; }

.page-title {
    font-size:22px; font-weight:700; color:#0F172A;
    margin-bottom:6px; padding-bottom:8px; border-bottom:2px solid #1E40AF;
}
.page-subtitle { font-size:13px; color:#666; margin-bottom:20px; }

.stats { display:grid; grid-template-columns:repeat(3,1fr); gap:16px; margin-bottom:22px; }
@media (max-width:760px) { .stats { grid-template-columns:1fr; } }
.stat-card {
    background:#FFFFFF; border:1px solid #DDD; border-left:5px solid #1E40AF;
    padding:16px 20px; border-radius:4px;
}
.stat-card .label {
    font-size:12px; color:#666; text-transform:uppercase;
    letter-spacing:0.5px; margin-bottom:4px;
}
.stat-card .value { font-size:22px; font-weight:700; color:#0F172A; }

.filters {
    background:#FFFFFF; border:1px solid #DDD; border-radius:4px;
    padding:16px 20px; margin-bottom:18px;
    display:flex; gap:14px; flex-wrap:wrap; align-items:flex-end;
}
.filters .field { display:flex; flex-direction:column; gap:4px; }
.filters .field label {
    font-size:12px; font-weight:700; color:#333;
    text-transform:uppercase; letter-spacing:0.4px;
}
.filters .field input,
.filters .field select {
    padding:8px 12px; border:1px solid #BBB; border-radius:3px;
    font-family:inherit; font-size:14px; background:#FFF; min-width:160px;
}
.filters .field input:focus,
.filters .field select:focus { outline:none; border-color:#1E40AF; }

.btn {
    display:inline-flex; align-items:center; gap:7px;
    padding:9px 18px; border:1px solid transparent; border-radius:3px;
    cursor:pointer; font-family:inherit; font-size:13px; font-weight:700;
    text-decoration:none; transition:all 0.15s;
}
.btn:hover { text-decoration:none; }
.btn-primary { background:#1E40AF; color:#FFF; border-color:#1E40AF; }
.btn-primary:hover { background:#1E3A8A; }
.btn-secondary { background:#FFF; color:#333; border-color:#BBB; }
.btn-secondary:hover { background:#F4F4F4; }

.table-card {
    background:#FFF; border:1px solid #DDD; border-radius:4px;
    overflow:hidden; margin-bottom:24px;
}
.table-card .card-header {
    background:#F8F8F8; padding:14px 20px; border-bottom:1px solid #DDD;
    display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;
}
.table-card .card-header h3 { font-size:15px; font-weight:700; color:#0F172A; }
.table-card .card-header .count { font-size:13px; color:#666; font-weight:400; }

table { width:100%; border-collapse:collapse; font-family:'Georgia', serif; }
thead { background:#1E40AF; color:#FFF; }
thead th {
    padding:12px 15px; text-align:left; font-size:12px;
    text-transform:uppercase; letter-spacing:0.5px;
    font-weight:700; white-space:nowrap;
}
tbody td { padding:12px 15px; border-bottom:1px solid #EEE; font-size:13px; vertical-align:middle; }
tbody tr:hover { background:#F9F9F9; }
tbody tr:last-child td { border-bottom:none; }

.montant { font-weight:700; color:#0F172A; font-family:'Courier New', monospace; }
.badge {
    display:inline-block; padding:3px 10px; border-radius:3px;
    font-size:11px; font-weight:700; text-transform:uppercase;
    letter-spacing:0.3px; font-family:'Arial', sans-serif;
}
.badge-mois   { background:#FEF3C7; color:#92400E; border:1px solid #FCD34D; }
.badge-vide   { background:#F1F5F9; color:#94A3B8; border:1px solid #E2E8F0; }
.badge-valide { background:#D1FAE5; color:#065F46; }
.badge-annule { background:#FEE2E2; color:#991B1B; }
.badge-partiel{ background:#FEF3C7; color:#92400E; }

.empty { text-align:center; padding:50px 20px; color:#888; }
.empty i { font-size:42px; color:#CCC; margin-bottom:12px; display:block; }

.action-btn {
    display:inline-flex; align-items:center; gap:5px;
    padding:6px 12px; border:1px solid #1E40AF; color:#1E40AF; background:#FFF;
    border-radius:3px; font-size:12px; font-weight:700;
    cursor:pointer; font-family:inherit; text-decoration:none;
    transition:all 0.15s;
}
.action-btn:hover { background:#1E40AF; color:#FFF; text-decoration:none; }

.modal {
    display:none; position:fixed; inset:0;
    background:rgba(0,0,0,0.55); z-index:2000;
    justify-content:center; align-items:center;
}
.modal.active { display:flex; }

.recu-modal-content {
    background:#FFF; border-radius:4px; max-width:820px; width:94%;
    max-height:94vh; overflow-y:auto;
    box-shadow:0 20px 60px rgba(0,0,0,0.3); padding:0;
}
.recu-toolbar {
    position:sticky; top:0; z-index:10;
    background:#1E293B; border-bottom:3px solid #8B5CF6;
    padding:14px 22px;
    display:flex; justify-content:space-between; align-items:center;
    border-radius:4px 4px 0 0;
}
.recu-toolbar h3 {
    font-size:15px; font-weight:700; color:#FFF;
    display:flex; align-items:center; gap:10px;
    font-family:'Arial', sans-serif;
}
.recu-toolbar h3 i { color:#C4B5FD; }
.recu-toolbar-actions { display:flex; gap:8px; }
.btn-print-recu {
    background:#16A34A; color:#FFF; padding:8px 18px; border:none;
    border-radius:3px; font-weight:700; cursor:pointer;
    display:inline-flex; align-items:center; gap:8px;
    font-size:13px; font-family:'Arial', sans-serif;
}
.btn-print-recu:hover { background:#15803D; }
.btn-close-recu {
    background:rgba(255,255,255,0.1); color:#FFF;
    padding:6px 14px; border:none; border-radius:3px;
    font-weight:700; cursor:pointer; font-size:18px; line-height:1;
}
.btn-close-recu:hover { background:#EF4444; }

.recu-zone {
    padding:30px 40px; background:#FFFCF5;
    font-family:'Courier New', 'Times New Roman', monospace;
    color:#111; position:relative;
    border:1px dashed #CCC; margin:12px;
}
.recu-entete {
    display:flex; align-items:flex-start; gap:15px;
    padding-bottom:12px; margin-bottom:15px;
}
.recu-logo-zone { flex-shrink:0; }
.recu-logo-circle {
    width:130px; height:130px; border-radius:50%;
    border:2.5px solid #111; background:#FFFCF5;
    position:relative; box-sizing:border-box;
    display:flex; align-items:center; justify-content:center;
    overflow:hidden;
}
.recu-logo-circle::after {
    content:''; position:absolute; inset:5px;
    border-radius:50%; border:1px solid #111;
    pointer-events:none; z-index:2;
}
.recu-logo-svg {
    position:absolute; inset:0; width:100%; height:100%; z-index:1;
}
.recu-arc-text {
    font-family:'Arial', 'Helvetica', sans-serif;
    font-size:9px; font-weight:800; fill:#111;
    letter-spacing:1.2px; text-transform:uppercase;
}
.recu-logo-img {
    width:58px; height:58px; border-radius:50%;
    object-fit:cover; background:#FFF;
    z-index:3; position:relative; border:1px solid #111;
}
.recu-titre-zone { flex:1; text-align:center; padding-top:4px; }
.recu-titre-zone h2 {
    font-size:15px; font-weight:700; letter-spacing:1px;
    color:#111; font-family:'Arial Black', sans-serif;
}
.recu-titre-zone h1 {
    font-size:24px; font-weight:900; letter-spacing:2px;
    color:#111; font-family:'Arial Black', sans-serif; margin:2px 0;
}
.recu-titre-zone .devise {
    font-size:11px; font-style:italic; color:#333;
    margin-top:4px; font-family:'Georgia', serif;
}
.recu-titre-zone .contact { font-size:11px; color:#333; margin-top:2px; }
.recu-boxes-zone {
    flex-shrink:0; display:flex; flex-direction:column; gap:4px;
}
.recu-box {
    border:1.5px solid #111; display:flex;
    min-height:24px; background:#FFFCF5;
}
.recu-box .box-label {
    padding:3px 6px; font-size:10px; font-weight:700;
    border-right:1px solid #111; min-width:55px;
    background:#F5F5F5; display:flex; align-items:center;
}
.recu-box .box-value {
    padding:3px 8px; font-size:11px; font-weight:700;
    flex:1; display:flex; align-items:center;
    font-family:'Courier New', monospace;
    letter-spacing:0.5px; min-width:130px;
}
.recu-box.small .box-label { font-size:8px; min-width:55px; line-height:1.1; }

.recu-corps { margin-top:25px; }
.recu-ligne-eleve {
    display:flex; align-items:baseline; gap:8px;
    font-size:14px; margin-bottom:15px;
    font-style:italic; font-family:'Georgia', serif;
}
.recu-ligne-eleve .lbl { font-weight:600; color:#111; white-space:nowrap; }
.recu-ligne-eleve .dotted-fill {
    flex:1; border-bottom:1px dotted #333;
    padding:0 6px 2px; font-style:normal;
    font-family:'Courier New', monospace;
    font-weight:700; color:#111; min-height:18px;
}
.recu-lignes-montant {
    margin:20px 0 6px;
    display:flex; flex-direction:column; gap:6px;
}
.recu-ligne-dotted {
    border-bottom:1px dotted #555; height:22px; position:relative;
}
.recu-ligne-dotted.filled {
    font-family:'Courier New', monospace;
    font-weight:700; font-size:13px;
    padding:0 6px; line-height:22px; letter-spacing:0.5px;
}
.recu-ligne-dotted.filled .left {
    position:absolute; left:6px; top:0;
}
.recu-en-lettres {
    font-size:10px; font-style:italic;
    color:#555; text-align:center;
    margin-bottom:25px; letter-spacing:0.5px;
}
.recu-ligne-pour {
    display:flex; align-items:baseline; gap:8px;
    font-size:14px; margin-bottom:40px;
    font-style:italic; font-family:'Georgia', serif;
}
.recu-ligne-pour .lbl { font-weight:600; }
.recu-ligne-pour .dotted-fill {
    flex:1; border-bottom:1px dotted #333;
    padding:0 6px 2px; font-style:normal;
    font-family:'Courier New', monospace;
    font-weight:700; font-size:13px;
}
.recu-mois-encadre {
    display:inline-block; background:#FEF3C7; color:#78350F;
    padding:2px 10px; border-radius:4px;
    border:1px solid #FCD34D; font-weight:800; font-size:12px;
    margin-left:6px; font-family:'Courier New', monospace;
    letter-spacing:0.5px;
}
.recu-signature {
    text-align:right; font-family:'Georgia', serif; margin-top:20px;
}
.recu-signature .lieu-date {
    font-size:13px; font-style:italic; color:#111;
}
.recu-signature .signature-label {
    margin-top:50px; font-size:13px;
    font-weight:700; font-style:italic;
    color:#111; padding-right:20px;
}

@media print {
    body * { visibility:hidden !important; }
    #recuModal, #recuModal * { visibility:visible !important; }
    #recuModal {
        position:absolute !important; inset:0 !important;
        background:#FFF !important; display:block !important;
        overflow:visible !important; padding:0 !important;
    }
    .recu-modal-content {
        box-shadow:none !important; max-width:100% !important;
        width:100% !important; max-height:none !important;
        border-radius:0 !important; padding:0 !important;
    }
    .recu-toolbar { display:none !important; }
    .recu-zone {
        border:none !important; margin:0 !important;
        padding:25px 30px !important; background:#FFF !important;
    }
    @page { size:A4; margin:8mm; }
}

.footer {
    text-align:center; font-size:12px; color:#888;
    padding:24px 0; border-top:1px solid #DDD;
    margin-top:30px; font-family:'Georgia', serif;
}
</style>
</head>
<body>

<div class="header">
    <div class="brand">
        <img src="de.jpg" alt="Logo">
        <div>
            <h1>Centre Scolaire Henri Asnath</h1>
            <p>Espace parent — Mes reçus de paiement</p>
        </div>
    </div>
    <div class="user">
        <div class="name"><?= htmlspecialchars($parent_nom) ?></div>
        <div class="role">Parent / Tuteur</div>
        <a href="logout.php" style="font-size:12px;color:#888;">Déconnexion <i class="fas fa-sign-out-alt"></i></a>
    </div>
</div>

<div class="container">

    <h1 class="page-title">Mes reçus de paiement</h1>
    <p class="page-subtitle">
        Retrouvez ci-dessous tous les paiements enregistrés pour vos enfants.
        Vous pouvez consulter et imprimer chaque reçu.
    </p>

    <div class="stats">
        <div class="stat-card">
            <div class="label">Enfants inscrits</div>
            <div class="value"><?= count($parent_enfants) ?></div>
        </div>
        <div class="stat-card">
            <div class="label">Reçus disponibles</div>
            <div class="value"><?= count($paiements) ?></div>
        </div>
        <div class="stat-card" style="border-left-color:#16A34A;">
            <div class="label">Total payé (mois en cours)</div>
            <div class="value"><?= number_format($total_mois_courant, 0, ',', ' ') ?> F</div>
        </div>
    </div>

    <?php if (!empty($parent_enfants)): ?>
    <form method="GET" action="admin_paiements.php" class="filters">
        <div class="field">
            <label><i class="fas fa-child"></i> Enfant</label>
            <select name="enfant">
                <option value="0">Tous mes enfants</option>
                <?php foreach ($parent_enfants as $e): ?>
                    <option value="<?= (int)$e['id_eleve'] ?>" <?= $f_enfant === (int)$e['id_eleve'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($e['prenom'] . ' ' . $e['nom']) ?>
                        <?= !empty($e['matricule']) ? ' (' . htmlspecialchars($e['matricule']) . ')' : '' ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label><i class="fas fa-search"></i> Recherche</label>
            <input type="text" name="search" value="<?= htmlspecialchars($f_search) ?>" placeholder="N° reçu, rubrique...">
        </div>
        <div class="field">
            <label><i class="fas fa-calendar"></i> Du</label>
            <input type="date" name="date_debut" value="<?= htmlspecialchars($f_date_deb) ?>">
        </div>
        <div class="field">
            <label><i class="fas fa-calendar"></i> Au</label>
            <input type="date" name="date_fin" value="<?= htmlspecialchars($f_date_fin) ?>">
        </div>
        <button type="submit" class="btn btn-primary"><i class="fas fa-filter"></i> Filtrer</button>
        <a href="admin_paiements.php" class="btn btn-secondary"><i class="fas fa-times"></i> Réinitialiser</a>
    </form>
    <?php endif; ?>

    <div class="table-card">
        <div class="card-header">
            <h3>
                <i class="fas fa-receipt"></i> Liste de mes reçus
                <span class="count">(<?= count($paiements_filtres) ?>)</span>
            </h3>
            <?php if (!empty($paiements_filtres)): ?>
                <span style="font-size:13px;color:#666;">
                    Total filtré : <strong><?= number_format($total_paye_global, 0, ',', ' ') ?> F</strong>
                </span>
            <?php endif; ?>
        </div>

        <?php if (empty($parent_enfants)): ?>
            <div class="empty">
                <i class="fas fa-user-slash"></i>
                <p style="font-size:15px;">Aucun enfant n'est associé à votre compte.</p>
                <p style="font-size:13px;margin-top:6px;">Veuillez contacter l'administration.</p>
            </div>
        <?php elseif (empty($paiements_filtres)): ?>
            <div class="empty">
                <i class="fas fa-inbox"></i>
                <p style="font-size:15px;">Aucun reçu trouvé.</p>
                <p style="font-size:13px;margin-top:6px;">Modifiez vos filtres ou vérifiez auprès de l'administration.</p>
            </div>
        <?php else: ?>
            <div style="overflow-x:auto;">
                <table>
                    <thead>
                        <tr>
                            <th>N° Reçu</th>
                            <th>Date</th>
                            <th>Élève</th>
                            <th>Classe</th>
                            <th>Rubrique</th>
                            <th>Mois</th>
                            <th>Montant payé</th>
                            <th>Statut</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($paiements_filtres as $p):
                        $mois_num = (int)($p['mois'] ?? 0);
                        $mois_annee = ($mois_num > 0 && !empty($p['date_paiement']))
                            ? nomMois($mois_num) . ' ' . date('Y', strtotime($p['date_paiement']))
                            : '';
                        $recu_par_nom = trim((string)($p['recu_par_nom'] ?? ''));
                        $recu_par_role = trim((string)($p['recu_par_role'] ?? ''));

                        $recu_data = [
                            'numero_recu'     => (string)($p['numero_recu'] ?? '-'),
                            'date_paiement'   => !empty($p['date_paiement']) ? date('d/m/Y', strtotime($p['date_paiement'])) : '-',
                            'date_jour'       => !empty($p['date_paiement']) ? date('d', strtotime($p['date_paiement'])) : date('d'),
                            'date_mois'       => !empty($p['date_paiement']) ? date('m', strtotime($p['date_paiement'])) : date('m'),
                            'date_annee'      => !empty($p['date_paiement']) ? date('Y', strtotime($p['date_paiement'])) : date('Y'),
                            'eleve_nom'       => trim(($p['nom'] ?? '') . ' ' . ($p['prenom'] ?? '')),
                            'eleve_matricule' => (string)($p['matricule'] ?? '-'),
                            'niveau'          => (string)($p['niveau_libelle'] ?? '-'),
                            'classe'          => (string)($p['classe_libelle'] ?? '-'),
                            'type_frais'      => (string)($p['type_frais_libelle'] ?? 'Frais scolaires'),
                            'mois_num'        => $mois_num,
                            'mois_nom'        => $mois_num > 0 ? nomMois($mois_num) : '',
                            'mois_annee'      => $mois_annee,
                            'montant_total'   => (float)($p['montant_total'] ?? 0),
                            'remise'          => (float)($p['remise'] ?? 0),
                            'montant_paye'    => (float)($p['montant_paye'] ?? 0),
                            'reste'           => (float)($p['reste'] ?? 0),
                            'mode_paiement'   => (string)($p['mode_paiement'] ?? 'ESPECES'),
                            'caisse'          => (string)($p['caisse_nom'] ?? '-'),
                            'statut'          => (string)($p['statut'] ?? 'valide'),
                            'recu_par_nom'    => $recu_par_nom !== '' ? $recu_par_nom : 'La Gestionnaire',
                            'recu_par_role'   => $recu_par_role !== '' ? str_replace('_', ' ', $recu_par_role) : 'GESTIONNAIRE',
                            'id_paiement'     => (int)$p['id_paiement'],
                        ];
                    ?>
                        <tr>
                            <td><strong style="font-family:'Courier New',monospace;"><?= htmlspecialchars((string)$p['numero_recu']) ?></strong></td>
                            <td><?= date('d/m/Y H:i', strtotime($p['date_paiement'])) ?></td>
                            <td>
                                <strong><?= htmlspecialchars(trim($p['prenom'] . ' ' . $p['nom'])) ?></strong>
                                <?php if (!empty($p['matricule'])): ?>
                                    <br><small style="color:#888;"><?= htmlspecialchars($p['matricule']) ?></small>
                                <?php endif; ?>
                            </td>
                            <td><?= htmlspecialchars((string)($p['classe_libelle'] ?? '-')) ?></td>
                            <td><?= htmlspecialchars((string)($p['type_frais_libelle'] ?? 'Frais scolaires')) ?></td>
                            <td>
                                <?php if ($mois_num > 0): ?>
                                    <span class="badge badge-mois"><i class="fas fa-calendar-check"></i> <?= htmlspecialchars($mois_annee) ?></span>
                                <?php else: ?>
                                    <span class="badge badge-vide">Non spécifié</span>
                                <?php endif; ?>
                            </td>
                            <td class="montant"><?= number_format((float)$p['montant_paye'], 0, ',', ' ') ?> F</td>
                            <td><span class="badge badge-<?= htmlspecialchars((string)$p['statut']) ?>"><?= strtoupper(htmlspecialchars((string)$p['statut'])) ?></span></td>
                            <td>
                                <button type="button" class="action-btn" onclick='afficherRecu(<?= json_encode($recu_data, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>)'>
                                    <i class="fas fa-eye"></i> Voir
                                </button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <div class="footer">
        &copy; <?= date('Y') ?> Centre Scolaire Henri Asnath — Tous droits réservés<br>
        Tél. : 06 884 14 30 — Brazzaville, République du Congo
    </div>
</div>

<div class="modal" id="recuModal">
    <div class="recu-modal-content">
        <div class="recu-toolbar">
            <h3><i class="fas fa-receipt"></i> Aperçu du reçu</h3>
            <div class="recu-toolbar-actions">
                <button type="button" class="btn-print-recu" onclick="window.print()">
                    <i class="fas fa-print"></i> Imprimer
                </button>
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

<script>
function nombreEnLettres(n) {
    n = Math.round(parseFloat(n) || 0);
    if (n === 0) return 'ZÉRO FRANCS CFA';
    const unites = ['','un','deux','trois','quatre','cinq','six','sept','huit','neuf','dix','onze','douze','treize','quatorze','quinze','seize','dix-sept','dix-huit','dix-neuf'];
    const dizaines = ['','','vingt','trente','quarante','cinquante','soixante','soixante','quatre-vingt','quatre-vingt'];
    function convert(num) {
        if (num < 20) return unites[num];
        if (num < 100) {
            const d = Math.floor(num / 10); const u = num % 10;
            if (d === 7 || d === 9) return dizaines[d] + '-' + unites[10 + u];
            if (d === 8 && u === 0) return 'quatre-vingts';
            if (u === 0) return dizaines[d];
            if (u === 1 && (d >= 2 && d <= 6)) return dizaines[d] + '-et-un';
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

function afficherRecu(data) {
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
    } else {
        moisBadge.style.display = 'none';
    }

    document.getElementById('recu_date_j').textContent = txt(data.date_jour);
    document.getElementById('recu_date_m').textContent = txt(data.date_mois);
    document.getElementById('recu_date_a').textContent = txt(data.date_annee);

    var sigLabel = data.recu_par_role || 'GESTIONNAIRE';
    sigLabel = sigLabel.replace(/_/g, ' ');
    sigLabel = sigLabel.charAt(0).toUpperCase() + sigLabel.slice(1).toLowerCase();
    if (sigLabel.toUpperCase() === 'GESTIONNAIRE' || !data.recu_par_role) {
        sigLabel = 'La Gestionnaire';
    } else {
        sigLabel = 'Le/La ' + sigLabel;
    }
    document.getElementById('recu_sig_label').textContent = sigLabel;

    document.getElementById('recuModal').classList.add('active');
    document.body.style.overflow = 'hidden';
}

function fermerRecu() {
    document.getElementById('recuModal').classList.remove('active');
    document.body.style.overflow = '';
}

document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') fermerRecu();
});
document.getElementById('recuModal').addEventListener('click', function(e) {
    if (e.target === this) fermerRecu();
});
</script>

</body>
</html>