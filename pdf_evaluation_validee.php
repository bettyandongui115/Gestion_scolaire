<?php
// pdf_evaluation_validee.php - Version Dompdf (HTML/CSS + UTF-8 natif), sur le modele de generer_rapport_pdf.php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// ===== Chargement de Dompdf (meme detection que generer_rapport_pdf.php) =====
if (file_exists(__DIR__ . '/dompdf/autoload.inc.php')) {
    require_once __DIR__ . '/dompdf/autoload.inc.php';
} elseif (file_exists(__DIR__ . '/dompdf/vendor/autoload.php')) {
    require_once __DIR__ . '/dompdf/vendor/autoload.php';
} elseif (file_exists(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
} else {
    die('Dompdf introuvable dans le dossier /dompdf a la racine du projet.');
}

use Dompdf\Dompdf;
use Dompdf\Options;

// ===== ACCES (memes roles que la page de validation des notes) =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$user_id = $_SESSION['user_id'];
$acces_autorise = false;
$roles_autorises = ['DIRECTEUR_ETUDES', 'PROMOTEUR', 'DG', 'DGA', 'ADMIN'];

if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("SELECT r.nom_role FROM utilisateurs u JOIN roles r ON u.id_role = r.id_role WHERE u.id_utilisateur = ?");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch();
    if ($role && in_array($role['nom_role'], $roles_autorises, true)) {
        $acces_autorise = true;
    }
} elseif ($type_utilisateur === 'personnel') {
    $stmt = $pdo->prepare("SELECT r.nom_role FROM personnel_administratif p LEFT JOIN roles r ON p.id_role = r.id_role WHERE p.id_personnel = ? AND p.actif = 1");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch();
    if ($role && in_array($role['nom_role'], $roles_autorises, true)) {
        $acces_autorise = true;
    }
}

if (!$acces_autorise) {
    header('Location: acces_refuse.php');
    exit;
}

// ===== Helpers UTF-8 (identiques a generer_rapport_pdf.php) =====
function h($str) {
    return htmlspecialchars((string)$str, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function getNomValidateur(PDO $pdo, ?int $id): string
{
    if (!$id) {
        return 'N/A';
    }
    $stmt = $pdo->prepare("SELECT nom, prenom FROM personnel_administratif WHERE id_personnel = ?");
    $stmt->execute([$id]);
    $p = $stmt->fetch();
    if ($p) {
        return trim($p['prenom'] . ' ' . $p['nom']);
    }
    $stmt = $pdo->prepare("SELECT nom, prenom FROM utilisateurs WHERE id_utilisateur = ?");
    $stmt->execute([$id]);
    $u = $stmt->fetch();
    if ($u) {
        return trim($u['prenom'] . ' ' . $u['nom']);
    }
    return 'N/A';
}

$type = $_GET['type'] ?? 'classique';
$mode = $_GET['mode'] ?? 'inline';

$annee_active = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1")->fetch();
$annee_libelle = $annee_active['libelle'] ?? 'N/A';

// Logo base64 (comme generer_rapport_pdf.php)
$logo_path = __DIR__ . '/assets/logo.png';
$logo_base64 = '';
if (file_exists($logo_path)) {
    $ext = strtolower(pathinfo($logo_path, PATHINFO_EXTENSION));
    if (in_array($ext, ['png', 'jpg', 'jpeg', 'gif'], true)) {
        $data = file_get_contents($logo_path);
        $logo_base64 = 'data:image/' . $ext . ';base64,' . base64_encode($data);
    }
}

// =========================================================
// STYLE COMMUN (repris de generer_rapport_pdf.php)
// =========================================================
$style_commun = <<<CSS
    @page { margin: 120px 25px 55px 25px; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #2d3748; margin: 0; padding: 0; }
    header {
        position: fixed; top: -110px; left: -25px; right: -25px; height: 95px;
        background-color: #0f203a; color: #ffffff; padding: 12px 25px 0 25px;
        border-bottom: 3px solid #3b82f6;
    }
    header .logo { float: left; width: 60px; height: auto; margin-right: 15px; }
    header .header-text { margin-left: 75px; }
    header h1 { margin: 0; font-size: 16px; text-transform: uppercase; letter-spacing: 0.5px; }
    header p { margin: 3px 0; font-size: 10px; color: #93c5fd; }
    footer {
        position: fixed; bottom: -40px; left: 0; right: 0; height: 30px;
        text-align: center; font-size: 8px; color: #64748b;
        border-top: 1px solid #e2e8f0; padding-top: 6px;
    }
    .doc-title {
        text-align: center; background-color: #dbeafe; color: #1e40af; font-weight: bold;
        font-size: 12px; padding: 7px; text-transform: uppercase; margin-bottom: 14px;
    }
    .info-box { background-color: #f8fafc; border-left: 3px solid #3b82f6; padding: 10px 14px; margin-bottom: 14px; }
    .info-table { width: 100%; border-collapse: collapse; }
    .info-table td { padding: 3px 4px; font-size: 9px; vertical-align: top; }
    .info-table td.label { font-weight: bold; width: 16%; color: #0f203a; }
    .cards-table { width: 100%; border-collapse: separate; border-spacing: 8px 0; margin-bottom: 16px; }
    .card { text-align: center; padding: 10px 4px; }
    .card .val { font-size: 18px; font-weight: bold; line-height: 1.2; }
    .card .lbl { font-size: 8px; margin-top: 3px; letter-spacing: 0.5px; }
    .card-green  { background-color: #dcfce7; color: #166534; border-top: 3px solid #22c55e; }
    .card-red    { background-color: #fee2e2; color: #991b1b; border-top: 3px solid #ef4444; }
    .card-orange { background-color: #fef3c7; color: #92400e; border-top: 3px solid #f59e0b; }
    .card-blue   { background-color: #dbeafe; color: #1e40af; border-top: 3px solid #3b82f6; }
    .section-title {
        font-size: 11px; font-weight: bold; color: #0f203a; margin-bottom: 8px;
        text-transform: uppercase; letter-spacing: 0.5px;
        border-bottom: 2px solid #0f203a; padding-bottom: 4px;
    }
    .data-table { width: 100%; border-collapse: collapse; margin-top: 5px; }
    .data-table th {
        background-color: #0f203a; color: #ffffff; font-size: 8px; font-weight: bold;
        padding: 7px 4px; border: 1px solid #0f203a; text-align: center; text-transform: uppercase;
    }
    .data-table td { padding: 6px 4px; border: 1px solid #e2e8f0; font-size: 8.5px; }
    .data-table tr:nth-child(even) { background-color: #f8fafc; }
    .text-center { text-align: center; }
    .text-left   { text-align: left; }
    .text-right  { text-align: right; }
    .font-bold   { font-weight: bold; }
    .note-bon     { color: #166534; font-weight: bold; }
    .note-moyen   { color: #92400e; font-weight: bold; }
    .note-mauvais { color: #991b1b; font-weight: bold; }
    .row-totaux td {
        background-color: #0f203a; color: #ffffff; font-weight: bold; font-size: 9px;
        border: 1px solid #0f203a; padding: 8px 4px;
    }
    .signatures-table { width: 100%; margin-top: 30px; }
    .signatures-table td { width: 50%; text-align: center; vertical-align: top; padding: 0 20px; }
    .sig-title { font-weight: bold; font-size: 10px; margin-bottom: 40px; }
    .sig-line { border-bottom: 1px dashed #64748b; margin: 0 20px 5px 20px; height: 1px; }
    .sig-sub { font-size: 8px; color: #64748b; }
    .badge-competence {
        display: inline-block; width: 20px; height: 20px; line-height: 20px;
        border-radius: 50%; font-weight: bold; font-size: 8px; color: #ffffff;
    }
    .badge-v { background-color: #22c55e; }
    .badge-j { background-color: #f59e0b; }
    .badge-r { background-color: #ef4444; }
    .badge-vide { background-color: #cbd5e1; color: #64748b; }
CSS;

$paper_orientation = 'portrait';

// =========================================================
// TYPE 1 : EVALUATION CLASSIQUE (PRIMAIRE / COLLEGE / LYCEE)
// =========================================================
if ($type === 'classique') {
    $id_evaluation = (int)($_GET['id'] ?? 0);

    $stmt = $pdo->prepare("
        SELECT ev.*, c.libelle as classe, m.libelle as matiere, nv.libelle as niveau,
               COALESCE(e.nom, 'N/A') as enseignant_nom, COALESCE(e.prenom, '') as enseignant_prenom
        FROM evaluations ev
        JOIN classes c ON ev.id_classe = c.id_classe
        JOIN niveaux nv ON c.id_niveau = nv.id_niveau
        JOIN matieres m ON ev.id_matiere = m.id_matiere
        LEFT JOIN matieres_classes mc ON ev.id_classe = mc.id_classe AND ev.id_matiere = mc.id_matiere
        LEFT JOIN enseignants e ON mc.id_enseignant = e.id_enseignant
        WHERE ev.id_evaluation = ? AND ev.statut = 'VALIDE'
    ");
    $stmt->execute([$id_evaluation]);
    $evaluation = $stmt->fetch();

    if (!$evaluation) {
        die('Evaluation introuvable ou non validee.');
    }

    $stmt = $pdo->prepare("
        SELECT el.matricule, el.nom, el.prenom, nt.note
        FROM notes nt
        JOIN eleves el ON nt.id_eleve = el.id_eleve
        WHERE nt.id_evaluation = ?
        ORDER BY el.nom, el.prenom
    ");
    $stmt->execute([$id_evaluation]);
    $notes = $stmt->fetchAll();

    $note_sur = (float)$evaluation['note_sur'];
    $valeurs = array_filter(array_column($notes, 'note'), fn($n) => $n !== null);
    $nb_notes = count($valeurs);
    $moyenne = $nb_notes > 0 ? round(array_sum($valeurs) / $nb_notes, 2) : 0;
    $note_max = $nb_notes > 0 ? max($valeurs) : 0;
    $note_min = $nb_notes > 0 ? min($valeurs) : 0;

    $valide_par = $evaluation['valide_par'] !== null ? (int)$evaluation['valide_par'] : null;

    $logo_bloc = $logo_base64 ? '<img src="' . $logo_base64 . '" class="logo" alt="Logo">' : '';
    $sous_titre = 'Releve de Notes Valide';
    $annee_libelle_html = h($annee_libelle);
    $header_html = <<<HTML
<header>
    {$logo_bloc}
    <div class="header-text">
        <h1>CENTRE SCOLAIRE HENRI ASNATH</h1>
        <p>{$sous_titre}</p>
        <p style="color: #cbd5e1;">Annee scolaire : {$annee_libelle_html}</p>
    </div>
</header>
HTML;

    ob_start();
    ?>
    <!DOCTYPE html>
    <html lang="fr">
    <head>
        <meta charset="UTF-8">
        <title>Releve de Notes Valide</title>
        <style><?= $style_commun ?></style>
    </head>
    <body>
        <?= $header_html ?>
        <footer>Rapport genere automatiquement &mdash; <?= date('Y') ?></footer>

        <div class="doc-title">Releve de notes valide &mdash; <?= h($evaluation['matiere']) ?></div>

        <div class="info-box">
            <table class="info-table">
                <tr>
                    <td class="label">Classe :</td>
                    <td><?= h($evaluation['classe'] . ' (' . $evaluation['niveau'] . ')') ?></td>
                    <td class="label">Matiere :</td>
                    <td><?= h($evaluation['matiere']) ?></td>
                </tr>
                <tr>
                    <td class="label">Enseignant :</td>
                    <td><?= h(trim($evaluation['enseignant_prenom'] . ' ' . $evaluation['enseignant_nom'])) ?></td>
                    <td class="label">Evaluation :</td>
                    <td><?= h($evaluation['libelle']) ?></td>
                </tr>
                <tr>
                    <td class="label">Date evaluation :</td>
                    <td><?= date('d/m/Y', strtotime($evaluation['date_evaluation'])) ?></td>
                    <td class="label">Note sur :</td>
                    <td><?= h($evaluation['note_sur']) ?></td>
                </tr>
                <tr>
                    <td class="label">Valide le :</td>
                    <td><?= $evaluation['date_validation'] ? date('d/m/Y \a\ H:i', strtotime($evaluation['date_validation'])) : 'N/A' ?></td>
                    <td class="label">Valide par :</td>
                    <td><?= h(getNomValidateur($pdo, $valide_par)) ?></td>
                </tr>
            </table>
        </div>

        <table class="cards-table">
            <tr>
                <td class="card card-blue" width="25%">
                    <div class="val"><?= $nb_notes ?></div>
                    <div class="lbl">NOTES SAISIES</div>
                </td>
                <td class="card card-green" width="25%">
                    <div class="val"><?= $moyenne ?></div>
                    <div class="lbl">MOYENNE / <?= h($note_sur) ?></div>
                </td>
                <td class="card card-orange" width="25%">
                    <div class="val"><?= $note_max ?></div>
                    <div class="lbl">NOTE MAX</div>
                </td>
                <td class="card card-red" width="25%">
                    <div class="val"><?= $note_min ?></div>
                    <div class="lbl">NOTE MIN</div>
                </td>
            </tr>
        </table>

        <div class="section-title">Detail par eleve</div>
        <table class="data-table">
            <thead>
                <tr>
                    <th width="5%">N&deg;</th>
                    <th width="20%" class="text-left">Matricule</th>
                    <th width="45%" class="text-left">Nom et Prenom</th>
                    <th width="30%">Note / <?= h($note_sur) ?></th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($notes)): ?>
                    <tr><td colspan="4" class="text-center" style="padding:15px; color:#64748b;">Aucune note saisie.</td></tr>
                <?php else: ?>
                    <?php $i = 1; foreach ($notes as $n):
                        $ratio = ($n['note'] !== null && $note_sur > 0) ? ((float)$n['note'] / $note_sur) : null;
                        $c_class = $ratio === null ? '' : (($ratio >= 0.7) ? 'note-bon' : (($ratio >= 0.5) ? 'note-moyen' : 'note-mauvais'));
                    ?>
                    <tr>
                        <td class="text-center"><?= $i++ ?></td>
                        <td class="text-left"><?= h($n['matricule']) ?></td>
                        <td class="text-left font-bold"><?= h($n['prenom'] . ' ' . $n['nom']) ?></td>
                        <td class="text-center <?= $c_class ?>"><?= $n['note'] !== null ? number_format((float)$n['note'], 2) : '&mdash;' ?></td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
            <tfoot>
                <tr class="row-totaux">
                    <td colspan="3" class="text-right">MOYENNE DE LA CLASSE :</td>
                    <td class="text-center"><?= $moyenne ?> / <?= h($note_sur) ?></td>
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
                    <div class="sig-title">Visa du Directeur des Etudes</div>
                    <div class="sig-line"></div>
                    <div class="sig-sub">Nom et signature</div>
                </td>
            </tr>
        </table>
    </body>
    </html>
    <?php
    $html = ob_get_clean();
    $nom_fichier = 'evaluation_validee_' . $id_evaluation . '.pdf';
}

// =========================================================
// TYPE 2 : GRILLE DE COMPETENCES VALIDEE (CRECHE / PRESCOLAIRE)
// =========================================================
elseif ($type === 'competences') {
    $id_classe = (int)($_GET['id_classe'] ?? 0);
    $id_periode = (int)($_GET['id_periode'] ?? 0);

    $stmt = $pdo->prepare("SELECT c.libelle as classe, n.libelle as niveau FROM classes c JOIN niveaux n ON c.id_niveau = n.id_niveau WHERE c.id_classe = ?");
    $stmt->execute([$id_classe]);
    $classe = $stmt->fetch();

    $stmt = $pdo->prepare("SELECT libelle FROM periodes WHERE id_periode = ?");
    $stmt->execute([$id_periode]);
    $periode = $stmt->fetch();

    if (!$classe || !$periode) {
        die('Classe ou periode introuvable.');
    }

    // NOTE POUR BETTY : a revalider selon les vraies colonnes de `competences` /
    // `evaluations_competences` (id_competence, libelle / id_eleve, id_competence, niveau_acquisition)
    $stmt = $pdo->prepare("SELECT id_competence, libelle FROM competences WHERE id_niveau = (SELECT id_niveau FROM classes WHERE id_classe = ?) ORDER BY libelle");
    $stmt->execute([$id_classe]);
    $competences = $stmt->fetchAll();

    $stmt = $pdo->prepare("
        SELECT el.id_eleve, el.matricule, el.nom, el.prenom
        FROM inscriptions i
        JOIN eleves el ON i.id_eleve = el.id_eleve
        WHERE i.id_classe = ?
        ORDER BY el.nom, el.prenom
    ");
    $stmt->execute([$id_classe]);
    $eleves = $stmt->fetchAll();

    $stmt = $pdo->prepare("
        SELECT id_eleve, id_competence, niveau_acquisition
        FROM evaluations_competences
        WHERE id_periode = ? AND id_eleve IN (SELECT id_eleve FROM inscriptions WHERE id_classe = ?)
    ");
    $stmt->execute([$id_periode, $id_classe]);
    $grille = [];
    foreach ($stmt->fetchAll() as $row) {
        $grille[$row['id_eleve']][$row['id_competence']] = $row['niveau_acquisition'];
    }

    $paper_orientation = 'landscape';

    $logo_bloc = $logo_base64 ? '<img src="' . $logo_base64 . '" class="logo" alt="Logo">' : '';
    $sous_titre = 'Grille de Competences Validee';
    $annee_libelle_html = h($annee_libelle);
    $header_html = <<<HTML
<header>
    {$logo_bloc}
    <div class="header-text">
        <h1>CENTRE SCOLAIRE HENRI ASNATH</h1>
        <p>{$sous_titre}</p>
        <p style="color: #cbd5e1;">Annee scolaire : {$annee_libelle_html}</p>
    </div>
</header>
HTML;

    ob_start();
    ?>
    <!DOCTYPE html>
    <html lang="fr">
    <head>
        <meta charset="UTF-8">
        <title>Grille de Competences Validee</title>
        <style><?= $style_commun ?></style>
    </head>
    <body>
        <?= $header_html ?>
        <footer>Rapport genere automatiquement &mdash; <?= date('Y') ?></footer>

        <div class="doc-title">Grille de competences validee</div>

        <div class="info-box">
            <table class="info-table">
                <tr>
                    <td class="label">Classe :</td>
                    <td><?= h($classe['classe'] . ' (' . $classe['niveau'] . ')') ?></td>
                    <td class="label">Periode :</td>
                    <td><?= h($periode['libelle']) ?></td>
                </tr>
                <tr>
                    <td class="label">Eleves evalues :</td>
                    <td><?= count($eleves) ?></td>
                    <td class="label">Competences :</td>
                    <td><?= count($competences) ?></td>
                </tr>
            </table>
        </div>

        <div class="section-title">Grille eleve x competences</div>
        <table class="data-table">
            <thead>
                <tr>
                    <th width="20%" class="text-left">Eleve</th>
                    <?php foreach ($competences as $comp): ?>
                        <th><?= h($comp['libelle']) ?></th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($eleves)): ?>
                    <tr><td colspan="<?= count($competences) + 1 ?>" class="text-center" style="padding:15px; color:#64748b;">Aucun eleve trouve.</td></tr>
                <?php else: ?>
                    <?php foreach ($eleves as $el): ?>
                    <tr>
                        <td class="text-left font-bold"><?= h($el['prenom'] . ' ' . $el['nom']) ?></td>
                        <?php foreach ($competences as $comp):
                            $niveau_acq = strtoupper((string)($grille[$el['id_eleve']][$comp['id_competence']] ?? ''));
                            $classe_badge = match ($niveau_acq) {
                                'V' => 'badge-v',
                                'J' => 'badge-j',
                                'R' => 'badge-r',
                                default => 'badge-vide',
                            };
                            $lettre = in_array($niveau_acq, ['V', 'J', 'R'], true) ? $niveau_acq : '-';
                        ?>
                        <td class="text-center"><span class="badge-competence <?= $classe_badge ?>"><?= $lettre ?></span></td>
                        <?php endforeach; ?>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>

        <p style="margin-top: 10px; font-size: 8.5px; color: #64748b;">
            V = Tres bon &nbsp;&nbsp; J = Bon &nbsp;&nbsp; R = En progres
        </p>

        <table class="signatures-table">
            <tr>
                <td>
                    <div class="sig-title">Signature de l'enseignant</div>
                    <div class="sig-line"></div>
                    <div class="sig-sub">Nom et signature</div>
                </td>
                <td>
                    <div class="sig-title">Visa du Directeur des Etudes</div>
                    <div class="sig-line"></div>
                    <div class="sig-sub">Nom et signature</div>
                </td>
            </tr>
        </table>
    </body>
    </html>
    <?php
    $html = ob_get_clean();
    $nom_fichier = 'competences_validees_' . $id_classe . '_' . $id_periode . '.pdf';
}

else {
    die('Type de document non reconnu.');
}

// =========================================================
// GENERATION DOMPDF (identique a generer_rapport_pdf.php)
// =========================================================
$options = new Options();
$options->set('isHtml5ParserEnabled', true);
$options->set('isRemoteEnabled', false);
$options->set('defaultFont', 'DejaVu Sans');
$options->set('chroot', [__DIR__]);

$dompdf = new Dompdf($options);
$dompdf->loadHtml($html, 'UTF-8');
$dompdf->setPaper('A4', $paper_orientation);
$dompdf->render();

while (ob_get_level() > 0) {
    ob_end_clean();
}

$attachment = ($mode === 'download') ? 1 : 0;
$dompdf->stream($nom_fichier, ['Attachment' => $attachment]);
exit;