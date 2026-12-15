<?php
// generer_rapport_pdf.php - Version Dompdf (HTML/CSS + UTF-8 natif)
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['user_id'])) {
    http_response_code(403);
    return;
}

require_once 'database.php';

// Chargement de Dompdf
if (file_exists(__DIR__ . '/dompdf/autoload.inc.php')) {
    require_once __DIR__ . '/dompdf/autoload.inc.php';
} elseif (file_exists(__DIR__ . '/dompdf/vendor/autoload.php')) {
    require_once __DIR__ . '/dompdf/vendor/autoload.php';
} elseif (file_exists(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
} else {
    die('Dompdf introuvable dans le dossier /dompdf à la racine du projet.');
}

use Dompdf\Dompdf;
use Dompdf\Options;

// Helpers UTF-8
function u($str) {
    if ($str === null) return '';
    if (function_exists('mb_convert_encoding')) {
        return mb_convert_encoding((string)$str, 'ISO-8859-1', 'UTF-8');
    }
    return utf8_decode((string)$str);
}

function h($str) {
    return htmlspecialchars((string)$str, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function utf8_upper($str) {
    if (function_exists('mb_strtoupper')) {
        return mb_strtoupper((string)$str, 'UTF-8');
    }
    return strtoupper((string)$str);
}

// ===== Récupération des paramètres =====
$id_classe   = (int)($_GET['id_classe'] ?? 0);
$id_matiere  = (int)($_GET['id_matiere'] ?? 0);
$cycle       = $_GET['cycle'] ?? 'Primaire';
$mode        = $_GET['mode'] ?? 'inline';

// ✅ NOUVEAU : on récupère UNE SEULE date (celle du jour)
// On accepte plusieurs noms de paramètres pour compatibilité :
// - 'date' (recommandé)
// - 'date_jour' (utilisé dans controle_presences.php)
// - sinon, la date du jour
$date_rapport = $_GET['date'] ?? $_GET['date_jour'] ?? date('Y-m-d');

// Validation du format
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date_rapport)) {
    $date_rapport = date('Y-m-d');
}

// Pour compatibilité avec le reste du code (BETWEEN $date_debut AND $date_fin)
$date_debut = $date_rapport;
$date_fin   = $date_rapport;

if ($id_classe <= 0) {
    echo json_encode(['success' => false, 'erreur' => 'Classe invalide']);
    return;
}

// ===== Récupération des infos =====
$stmt = $pdo->prepare("SELECT libelle FROM classes WHERE id_classe = ?");
$stmt->execute([$id_classe]);
$classe_libelle = $stmt->fetchColumn() ?: 'Classe inconnue';

$matiere_libelle = '';
if ($id_matiere > 0) {
    $stmt = $pdo->prepare("SELECT libelle FROM matieres WHERE id_matiere = ?");
    $stmt->execute([$id_matiere]);
    $matiere_libelle = $stmt->fetchColumn() ?: '';
}

$annee_active = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1")->fetch();
$annee_libelle = $annee_active['libelle'] ?? 'N/A';

// ===== Stats par élève (sur UNE journée) =====
if ($id_matiere > 0) {
    $stmt = $pdo->prepare("
        SELECT e.id_eleve, e.nom, e.prenom, e.matricule,
               COUNT(CASE WHEN p.statut = 'PRESENT' THEN 1 END) as presents,
               COUNT(CASE WHEN p.statut = 'ABSENT' THEN 1 END) as absents,
               COUNT(CASE WHEN p.statut = 'RETARD' THEN 1 END) as retards,
               COUNT(CASE WHEN p.statut = 'ABSENT_JUSTIFIE' THEN 1 END) as justifies,
               COUNT(p.id_presence) as total_jours,
               MAX(p.motif) as motif
        FROM eleves e
        JOIN inscriptions i ON e.id_eleve = i.id_eleve
        LEFT JOIN presences_eleves p ON e.id_eleve = p.id_eleve
            AND p.date_jour = ?
            AND p.id_matiere = ?
        WHERE i.id_classe = ? AND e.statut = 'ACTIF'
        GROUP BY e.id_eleve
        ORDER BY e.nom, e.prenom
    ");
    $stmt->execute([$date_rapport, $id_matiere, $id_classe]);
} else {
    $stmt = $pdo->prepare("
        SELECT e.id_eleve, e.nom, e.prenom, e.matricule,
               COUNT(CASE WHEN p.statut = 'PRESENT' THEN 1 END) as presents,
               COUNT(CASE WHEN p.statut = 'ABSENT' THEN 1 END) as absents,
               COUNT(CASE WHEN p.statut = 'RETARD' THEN 1 END) as retards,
               COUNT(CASE WHEN p.statut = 'ABSENT_JUSTIFIE' THEN 1 END) as justifies,
               COUNT(p.id_presence) as total_jours,
               MAX(p.motif) as motif
        FROM eleves e
        JOIN inscriptions i ON e.id_eleve = i.id_eleve
        LEFT JOIN presences_eleves p ON e.id_eleve = p.id_eleve
            AND p.date_jour = ?
        WHERE i.id_classe = ? AND e.statut = 'ACTIF'
        GROUP BY e.id_eleve
        ORDER BY e.nom, e.prenom
    ");
    $stmt->execute([$date_rapport, $id_classe]);
}
$eleves_stats = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Totaux
$tot_presents = 0; $tot_absents = 0; $tot_retards = 0; $tot_justifies = 0; $tot_total = 0;
foreach ($eleves_stats as $e) {
    $tot_presents   += (int)$e['presents'];
    $tot_absents    += (int)$e['absents'];
    $tot_retards    += (int)$e['retards'];
    $tot_justifies  += (int)$e['justifies'];
    $tot_total      += (int)$e['total_jours'];
}
$taux_general = $tot_total > 0 ? round(($tot_presents / $tot_total) * 100, 1) : 0;

// Nombre de jours = 1 (une seule journée)
$nb_jours = 1;

// Logo base64
$logo_path = __DIR__ . '/assets/logo.png';
$logo_base64 = '';
if (file_exists($logo_path)) {
    $type = strtolower(pathinfo($logo_path, PATHINFO_EXTENSION));
    if (in_array($type, ['png', 'jpg', 'jpeg', 'gif', 'svg'], true)) {
        $data = file_get_contents($logo_path);
        $mime = ($type === 'svg') ? 'svg+xml' : $type;
        $logo_base64 = 'data:image/' . $mime . ';base64,' . base64_encode($data);
    }
}

// Hauteurs des barres
$max_val = max($tot_presents, $tot_absents, $tot_retards, $tot_justifies, 1);
$h_p = max(2, (int)round(($tot_presents  / $max_val) * 50));
$h_a = max(2, (int)round(($tot_absents   / $max_val) * 50));
$h_r = max(2, (int)round(($tot_retards   / $max_val) * 50));
$h_j = max(2, (int)round(($tot_justifies / $max_val) * 50));

// =========================================================
// CONSTRUCTION DU HTML
// =========================================================
ob_start();
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title>Rapport de Présences</title>
    <style>
        @page { margin: 120px 25px 55px 25px; }
        body {
            font-family: DejaVu Sans, sans-serif;
            font-size: 10px;
            color: #2d3748;
            margin: 0;
            padding: 0;
        }
        header {
            position: fixed;
            top: -110px;
            left: -25px;
            right: -25px;
            height: 95px;
            background-color: #0f203a;
            color: #ffffff;
            padding: 12px 25px 0 25px;
            border-bottom: 3px solid #3b82f6;
        }
        header .logo {
            float: left;
            width: 60px;
            height: auto;
            margin-right: 15px;
        }
        header .header-text { margin-left: 75px; }
        header h1 {
            margin: 0;
            font-size: 16px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        header p {
            margin: 3px 0;
            font-size: 10px;
            color: #93c5fd;
        }
        footer {
            position: fixed;
            bottom: -40px;
            left: 0;
            right: 0;
            height: 30px;
            text-align: center;
            font-size: 8px;
            color: #64748b;
            border-top: 1px solid #e2e8f0;
            padding-top: 6px;
        }
        .doc-title {
            text-align: center;
            background-color: #dbeafe;
            color: #1e40af;
            font-weight: bold;
            font-size: 12px;
            padding: 7px;
            text-transform: uppercase;
            margin-bottom: 14px;
        }
        .info-box {
            background-color: #f8fafc;
            border-left: 3px solid #3b82f6;
            padding: 10px 14px;
            margin-bottom: 14px;
        }
        .info-table { width: 100%; border-collapse: collapse; }
        .info-table td {
            padding: 3px 4px;
            font-size: 9px;
            vertical-align: top;
        }
        .info-table td.label {
            font-weight: bold;
            width: 14%;
            color: #0f203a;
        }
        .cards-table {
            width: 100%;
            border-collapse: separate;
            border-spacing: 8px 0;
            margin-bottom: 16px;
        }
        .card { text-align: center; padding: 10px 4px; }
        .card .val { font-size: 18px; font-weight: bold; line-height: 1.2; }
        .card .lbl { font-size: 8px; margin-top: 3px; letter-spacing: 0.5px; }
        .card-green  { background-color: #dcfce7; color: #166534; border-top: 3px solid #22c55e; }
        .card-red    { background-color: #fee2e2; color: #991b1b; border-top: 3px solid #ef4444; }
        .card-orange { background-color: #fef3c7; color: #92400e; border-top: 3px solid #f59e0b; }
        .card-blue   { background-color: #dbeafe; color: #1e40af; border-top: 3px solid #3b82f6; }
        .section-title {
            font-size: 11px;
            font-weight: bold;
            color: #0f203a;
            margin-bottom: 8px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        .graph-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 18px;
        }
        .graph-table .bar-cell {
            width: 25%;
            height: 60px;
            text-align: center;
            vertical-align: bottom;
            border-bottom: 1px solid #0f203a;
        }
        .graph-table .bar {
            width: 34px;
            margin: 0 auto;
        }
        .graph-table .label-cell {
            width: 25%;
            text-align: center;
            font-size: 8px;
            color: #2d3748;
            padding-top: 4px;
            font-weight: bold;
        }
        .data-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 5px;
        }
        .data-table th {
            background-color: #0f203a;
            color: #ffffff;
            font-size: 8px;
            font-weight: bold;
            padding: 7px 4px;
            border: 1px solid #0f203a;
            text-align: center;
            text-transform: uppercase;
        }
        .data-table td {
            padding: 6px 4px;
            border: 1px solid #e2e8f0;
            font-size: 8.5px;
        }
        .data-table tr:nth-child(even) { background-color: #f8fafc; }
        .text-center { text-align: center; }
        .text-left   { text-align: left; }
        .text-right  { text-align: right; }
        .font-bold   { font-weight: bold; }
        .taux-bon     { color: #166534; font-weight: bold; }
        .taux-moyen   { color: #92400e; font-weight: bold; }
        .taux-mauvais { color: #991b1b; font-weight: bold; }
        .row-totaux td {
            background-color: #0f203a;
            color: #ffffff;
            font-weight: bold;
            font-size: 9px;
            border: 1px solid #0f203a;
            padding: 8px 4px;
        }
        .signatures-table {
            width: 100%;
            margin-top: 30px;
        }
        .signatures-table td {
            width: 50%;
            text-align: center;
            vertical-align: top;
            padding: 0 20px;
        }
        .sig-title { font-weight: bold; font-size: 10px; margin-bottom: 40px; }
        .sig-line {
            border-bottom: 1px dashed #64748b;
            margin: 0 20px 5px 20px;
            height: 1px;
        }
        .sig-sub { font-size: 8px; color: #64748b; }
    </style>
</head>
<body>

    <header>
        <?php if ($logo_base64): ?>
            <img src="<?= $logo_base64 ?>" class="logo" alt="Logo">
        <?php endif; ?>
        <div class="header-text">
            <h1>CENTRE SCOLAIRE HENRI ASNATH</h1>
            <p>Rapport de Présences Scolaires</p>
            <p style="color: #cbd5e1;">Année scolaire : <?= h($annee_libelle) ?></p>
        </div>
    </header>

    <footer>
        Rapport généré automatiquement — <?= date('Y') ?>
    </footer>

    <div class="doc-title">
        RAPPORT DE PRÉSENCES — <?= h(utf8_upper($cycle)) ?>
    </div>

    <div class="info-box">
        <table class="info-table">
            <tr>
                <td class="label">Classe :</td>
                <td><?= h($classe_libelle) ?></td>
                <td class="label">Date :</td>
                <td><?= date('d/m/Y', strtotime($date_rapport)) ?></td>
            </tr>
            <tr>
                <td class="label">Matière :</td>
                <td><?= h($matiere_libelle ?: 'Toutes matières') ?></td>
                <td class="label">Jour :</td>
                <td><?= date('l', strtotime($date_rapport)) ?></td>
            </tr>
            <tr>
                <td class="label">Généré par :</td>
                <td><?= h(($_SESSION['prenom'] ?? '') . ' ' . ($_SESSION['nom'] ?? '')) ?></td>
                <td class="label">Émis le :</td>
                <td><?= date('d/m/Y H:i') ?></td>
            </tr>
        </table>
    </div>

    <table class="cards-table">
        <tr>
            <td class="card card-green" width="25%">
                <div class="val"><?= $tot_presents ?></div>
                <div class="lbl">PRÉSENTS</div>
            </td>
            <td class="card card-red" width="25%">
                <div class="val"><?= $tot_absents ?></div>
                <div class="lbl">ABSENTS</div>
            </td>
            <td class="card card-orange" width="25%">
                <div class="val"><?= $tot_retards ?></div>
                <div class="lbl">RETARDS</div>
            </td>
            <td class="card card-blue" width="25%">
                <div class="val"><?= $taux_general ?>%</div>
                <div class="lbl">TAUX GLOBAL</div>
            </td>
        </tr>
    </table>

    <div class="section-title">Répartition Globale</div>
    <table class="graph-table">
        <tr>
            <td class="bar-cell">
                <div class="bar" style="height: <?= $h_p ?>px; background-color: #22c55e;"></div>
            </td>
            <td class="bar-cell">
                <div class="bar" style="height: <?= $h_a ?>px; background-color: #ef4444;"></div>
            </td>
            <td class="bar-cell">
                <div class="bar" style="height: <?= $h_r ?>px; background-color: #f59e0b;"></div>
            </td>
            <td class="bar-cell">
                <div class="bar" style="height: <?= $h_j ?>px; background-color: #3b82f6;"></div>
            </td>
        </tr>
        <tr>
            <td class="label-cell">Présents : <?= $tot_presents ?></td>
            <td class="label-cell">Absents : <?= $tot_absents ?></td>
            <td class="label-cell">Retards : <?= $tot_retards ?></td>
            <td class="label-cell">Justifiés : <?= $tot_justifies ?></td>
        </tr>
    </table>

    <div class="section-title" style="border-bottom: 2px solid #0f203a; padding-bottom: 4px;">DÉTAIL PAR ÉLÈVE</div>

    <table class="data-table">
        <thead>
            <tr>
                <th width="5%">N°</th>
                <th width="15%" class="text-left">Matricule</th>
                <th width="35%" class="text-left">Nom et Prénom</th>
                <th width="10%">Statut</th>
                <th width="25%" class="text-left">Motif</th>
                <th width="10%">Total</th>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($eleves_stats)): ?>
                <tr>
                    <td colspan="6" class="text-center" style="padding: 15px; color: #64748b;">
                        Aucun élève trouvé pour cette sélection.
                    </td>
                </tr>
            <?php else: ?>
                <?php $i = 1; foreach ($eleves_stats as $e):
                    $total = (int)$e['total_jours'];
                    // Déterminer le statut du jour (un seul jour)
                    $statut_jour = 'NON SAISI';
                    if ((int)$e['presents'] > 0) $statut_jour = 'PRÉSENT';
                    elseif ((int)$e['absents'] > 0) $statut_jour = 'ABSENT';
                    elseif ((int)$e['retards'] > 0) $statut_jour = 'RETARD';
                    elseif ((int)$e['justifies'] > 0) $statut_jour = 'ABSENT JUSTIFIÉ';

                    // Classe CSS selon statut
                    $cls_statut = '';
                    if ($statut_jour === 'PRÉSENT') $cls_statut = 'taux-bon';
                    elseif ($statut_jour === 'ABSENT') $cls_statut = 'taux-mauvais';
                    elseif ($statut_jour === 'RETARD') $cls_statut = 'taux-moyen';
                    elseif ($statut_jour === 'ABSENT JUSTIFIÉ') $cls_statut = 'taux-moyen';
                ?>
                <tr>
                    <td class="text-center"><?= $i++ ?></td>
                    <td class="text-left"><?= h($e['matricule']) ?></td>
                    <td class="text-left font-bold"><?= h($e['prenom'] . ' ' . $e['nom']) ?></td>
                    <td class="text-center <?= $cls_statut ?>"><?= h($statut_jour) ?></td>
                    <td class="text-left"><?= h($e['motif'] ?? '') ?></td>
                    <td class="text-center"><?= $total ?></td>
                </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
        <tfoot>
            <tr class="row-totaux">
                <td colspan="3" class="text-right">TOTAUX :</td>
                <td class="text-center">
                    <?= $tot_presents ?> P / <?= $tot_absents ?> A / <?= $tot_retards ?> R / <?= $tot_justifies ?> J
                </td>
                <td class="text-center">Taux : <?= $taux_general ?>%</td>
                <td class="text-center"><?= $tot_total ?></td>
            </tr>
        </tfoot>
    </table>

    <table class="signatures-table">
        <tr>
            <td>
                <div class="sig-title">Signature de l'enseignant</div>
                <div class="sig-line"></div>
                <div class="sig-sub">Nom et signature</div>
            </td>
            <td>
                <div class="sig-title">Visa du Responsable Pédagogique</div>
                <div class="sig-line"></div>
                <div class="sig-sub">Nom et signature</div>
            </td>
        </tr>
    </table>

</body>
</html>
<?php
$html = ob_get_clean();

// =========================================================
// GÉNÉRATION DOMPDF
// =========================================================
$options = new Options();
$options->set('isHtml5ParserEnabled', true);
$options->set('isRemoteEnabled', false);
$options->set('defaultFont', 'DejaVu Sans');
$options->set('chroot', [__DIR__]);

$dompdf = new Dompdf($options);
$dompdf->loadHtml($html, 'UTF-8');
$dompdf->setPaper('A4', 'portrait');
$dompdf->render();

// Dossier de destination
$dossier = __DIR__ . '/uploads/rapports/';
if (!is_dir($dossier)) {
    mkdir($dossier, 0777, true);
}

$nom_fichier = 'rapport_presences_' . $id_classe . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.pdf';
$chemin_fichier = $dossier . $nom_fichier;
$chemin_web = 'uploads/rapports/' . $nom_fichier;

// Sauvegarde du PDF
file_put_contents($chemin_fichier, $dompdf->output());

// ===== MODE save_only : on retourne le JSON et on SORT PROPREMENT =====
if ($mode === 'save_only') {
    echo json_encode([
        'success' => true,
        'chemin'  => $chemin_web,
        'nom'     => $nom_fichier
    ]);
    return;   // ✅ Sort proprement, SANS tuer le parent
}

// ===== MODES download / inline =====
while (ob_get_level() > 0) {
    ob_end_clean();
}

$attachment = ($mode === 'download') ? 1 : 0;
$dompdf->stream($nom_fichier, ['Attachment' => $attachment]);
exit;