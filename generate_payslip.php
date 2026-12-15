<?php
session_start();
if (!isset($_SESSION['user_id'])) {
    header('HTTP/1.1 403 Forbidden');
    echo 'Accès non autorisé';
    exit;
}

require_once 'database.php';
require_once 'fpdf.php';
require_once 'calcul_paie.php';

function pdf_utf8($text)
{
    return utf8_decode((string)$text);
}

function pdf_money($value, $decimals = 0)
{
    return number_format((float)$value, $decimals, ',', ' ') . ' FCFA';
}

$id = (int)($_GET['id_salaire'] ?? $_GET['id'] ?? $_GET['id_s'] ?? 0);
if ($id <= 0) {
    header('HTTP/1.1 400 Bad Request');
    echo 'Paramètre manquant : id_salaire=' . htmlspecialchars($_GET['id_salaire'] ?? 'non fourni') . ' | id=' . htmlspecialchars($_GET['id'] ?? 'non fourni');
    exit;
}

$stmt = $pdo->prepare("SELECT * FROM salaires WHERE id_salaire = ?");
$stmt->execute([$id]);
$s = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$s) {
    header('HTTP/1.1 404 Not Found');
    echo 'Fiche de paie introuvable';
    exit;
}

$nom = $s['nom_employe'] ?? '';
$prenom = $s['prenom_employe'] ?? '';
$periode = sprintf('%02d/%04d', $s['mois'], $s['annee']);

$id_utilisateur = (int)($s['id_utilisateur'] ?? 0);
$type_employe = $s['type_employe'] ?? null;

// Initialisation FPDF
$pdf = new FPDF('P', 'mm', 'A4');
$pdf->SetMargins(15, 15);
$pdf->SetAutoPageBreak(true, 15);
$pdf->AddPage();

// Couleurs de la charte CSHA
$color_navy = [10, 26, 47];
$color_blue = [30, 58, 138];
$color_light_bg = [245, 247, 250];
$color_green_bg = [220, 252, 231];
$color_green_text = [22, 101, 52];
$color_gray_text = [100, 116, 139];
$color_border = [226, 232, 240];
$color_red_text = [185, 28, 28];
$color_red_bg = [254, 226, 226];
$color_orange_text = [180, 83, 9];

// ===== EN-TÊTE SCOLAIRE / LOGO =====
$logoPath = __DIR__ . '/de.jpg';
if (!is_file($logoPath)) {
    $logoPath = __DIR__ . '/de.jpg'; // Fallback vers de.jpg
}

if (is_file($logoPath) && method_exists($pdf, 'Image')) {
    $pdf->Image($logoPath, 15, 12, 22, 0); 
    $pdf->SetX(42);
} else {
    $pdf->SetX(15);
}

$pdf->SetFont('Helvetica', 'B', 14);
$pdf->SetTextColor($color_navy[0], $color_navy[1], $color_navy[2]);
$pdf->Cell(100, 6, pdf_utf8('CENTRE SCOLAIRE HENRI ASNATH'), 0, 1, 'L');

$pdf->SetX(is_file($logoPath) ? 42 : 15);
$pdf->SetFont('Helvetica', '', 9);
$pdf->SetTextColor($color_gray_text[0], $color_gray_text[1], $color_gray_text[2]);
$pdf->Cell(100, 4, pdf_utf8('Direction des Affaires Financières & Administratives'), 0, 1, 'L');

$pdf->Ln(6);

// TITRE DU DOCUMENT
$pdf->SetFillColor($color_navy[0], $color_navy[1], $color_navy[2]);
$pdf->SetTextColor(255, 255, 255);
$pdf->SetFont('Helvetica', 'B', 14);
$pdf->Cell(0, 10, pdf_utf8('BULLETIN DE PAIE'), 0, 1, 'C', true);

$pdf->Ln(4);

// ===== BLOC INFORMATIONS EMPLOYÉ =====
$pdf->SetFillColor($color_light_bg[0], $color_light_bg[1], $color_light_bg[2]);
$pdf->SetDrawColor($color_border[0], $color_border[1], $color_border[2]);
$pdf->SetLineWidth(0.3);

$pdf->SetFont('Helvetica', '', 10);
$pdf->SetTextColor(30, 30, 30);

$y_info = $pdf->GetY();
$pdf->Rect(15, $y_info, 180, 22, 'DF');

$pdf->SetXY(18, $y_info + 3);
$pdf->SetFont('Helvetica', 'B', 10);
$pdf->Cell(35, 5, pdf_utf8('Nom & Prénom :'), 0, 0);
$pdf->SetFont('Helvetica', '', 10);
$pdf->Cell(55, 5, pdf_utf8(trim($prenom . ' ' . $nom)), 0, 0);

$pdf->SetFont('Helvetica', 'B', 10);
$pdf->Cell(30, 5, pdf_utf8('Période :'), 0, 0);
$pdf->SetFont('Helvetica', '', 10);
$pdf->Cell(40, 5, pdf_utf8($periode), 0, 1);

$pdf->SetX(18);
$pdf->SetFont('Helvetica', 'B', 10);
$pdf->Cell(35, 5, pdf_utf8('Statut / Fonction :'), 0, 0);
$pdf->SetFont('Helvetica', '', 10);
$pdf->Cell(55, 5, pdf_utf8(ucfirst($type_employe ?: '-')), 0, 0);

$pdf->SetFont('Helvetica', 'B', 10);
$pdf->Cell(30, 5, pdf_utf8('Type Contrat :'), 0, 0);
$pdf->SetFont('Helvetica', '', 10);
$pdf->Cell(40, 5, pdf_utf8(ucfirst($s['type_enseignant'] ?? 'Fixe')), 0, 1);

$pdf->SetY($y_info + 26);

// ===== RÉCUPÉRATION DÉTAILS PAIE, PRÉSENCES & COURS =====
$detail_jours = [];
$detail_cours = [];
$detail_resume = ['nb_cours' => 0, 'nb_cours_annules' => 0];
$paie_info = null;

if ($id_utilisateur > 0 && $type_employe) {
    try {
        $paie_info = calculerPaieEmploye($id_utilisateur, $type_employe, $s['mois'], $s['annee'], $pdo);
        $jours = getHeuresTravailleesJournalieres($pdo, $id_utilisateur, $type_employe, $s['mois'], $s['annee']);
        $detail_jours = $jours['detail_jours'] ?? [];

        // Détail par cours (uniquement prestataires — id_cours non NULL)
        if (function_exists('getDetailCoursMois')) {
            $dc = getDetailCoursMois($pdo, $id_utilisateur, $type_employe, $s['mois'], $s['annee']);
            $detail_cours  = $dc['lignes'] ?? [];
            $detail_resume = [
                'nb_cours'         => $dc['nb_cours'] ?? 0,
                'nb_cours_annules' => $dc['nb_cours_annules'] ?? 0,
            ];
        }
    } catch (Exception $e) {
        // Ignorer les erreurs si le calcul échoue
    }
}

// ===== TABLEAU DE RÉMUNÉRATION =====
$pdf->SetFillColor($color_blue[0], $color_blue[1], $color_blue[2]);
$pdf->SetTextColor(255, 255, 255);
$pdf->SetFont('Helvetica', 'B', 10);

$pdf->Cell(110, 8, pdf_utf8(' Rubriques de rémunération'), 1, 0, 'L', true);
$pdf->Cell(70, 8, pdf_utf8('Montants '), 1, 1, 'R', true);

$pdf->SetTextColor(40, 40, 40);
$pdf->SetFont('Helvetica', '', 10);
$fill = false;

$elements = [
    ['Salaire de base', pdf_money($s['montant'] ?? 0)],
    ['Primes et indemnités', '+ ' . pdf_money($s['primes'] ?? 0)],
    ['Retenues et pénalités', '- ' . pdf_money($s['retenues'] ?? 0)],
    ['Détail retards (' . ($s['minutes_retard'] ?? 0) . ' min)', '-'],
    ['Heures annulées (' . number_format($s['heures_annulees'] ?? 0, 1) . ' h)', '-']
];

foreach ($elements as $row) {
    $pdf->SetFillColor($fill ? 250 : 255, $fill ? 250 : 255, $fill ? 250 : 255);
    $pdf->Cell(110, 7, pdf_utf8(' ' . $row[0]), 1, 0, 'L', $fill);
    $pdf->Cell(70, 7, pdf_utf8($row[1] . ' '), 1, 1, 'R', $fill);
    $fill = !$fill;
}

// SALAIRE NET (SOURLIGNÉ ET MIS EN VALEUR)
$pdf->SetFillColor($color_green_bg[0], $color_green_bg[1], $color_green_bg[2]);
$pdf->SetTextColor($color_green_text[0], $color_green_text[1], $color_green_text[2]);
$pdf->SetFont('Helvetica', 'B', 11);
$pdf->Cell(110, 9, pdf_utf8(' NET À PAYER'), 1, 0, 'L', true);
$pdf->Cell(70, 9, pdf_utf8(pdf_money($s['salaire_net'] ?? 0) . ' '), 1, 1, 'R', true);

// DÉTAIL REGLEMENT
$pdf->SetTextColor(40, 40, 40);
$pdf->SetFont('Helvetica', '', 10);
$pdf->Cell(110, 7, pdf_utf8(' Montant effectivement versé'), 1, 0, 'L');
$pdf->Cell(70, 7, pdf_utf8(pdf_money($s['montant_paye'] ?? 0) . ' '), 1, 1, 'R');
$pdf->Cell(110, 7, pdf_utf8(' Solde / Reste à payer'), 1, 0, 'L');
$pdf->SetFont('Helvetica', 'B', 10);
$pdf->SetTextColor(($s['reste'] ?? 0) > 0 ? 185 : 40, ($s['reste'] ?? 0) > 0 ? 28 : 40, ($s['reste'] ?? 0) > 0 ? 28 : 40);
$pdf->Cell(70, 7, pdf_utf8(pdf_money($s['reste'] ?? 0) . ' '), 1, 1, 'R');

// ===== RÉCAPITULATIF PRÉSENCE =====
$pdf->Ln(4);
$pdf->SetFillColor($color_light_bg[0], $color_light_bg[1], $color_light_bg[2]);
$pdf->SetDrawColor($color_border[0], $color_border[1], $color_border[2]);

$pdf->SetTextColor($color_navy[0], $color_navy[1], $color_navy[2]);
$pdf->SetFont('Helvetica', 'B', 11);
$pdf->Cell(0, 6, pdf_utf8('Récapitulatif de présence :'), 0, 1, 'L');

$pdf->SetFont('Helvetica', '', 10);
$pdf->SetTextColor(40, 40, 40);

$jours_presents = $s['jours_presents'] ?? ($paie_info['jours_presents'] ?? 0);
$minutes_retard = $s['minutes_retard'] ?? ($paie_info['minutes_retard'] ?? 0);
$heures_payees  = $s['heures_payees']  ?? ($paie_info['heures_payees']  ?? $s['heures_travaillees'] ?? 0);
$heures_annulees = $s['heures_annulees'] ?? ($paie_info['heures_annulees'] ?? 0);

// Ligne 1 : jours + heures payées
$pdf->SetFont('Helvetica', 'B', 10);
$pdf->Cell(45, 6, pdf_utf8('Jours de présence :'), 0, 0);
$pdf->SetFont('Helvetica', '', 10);
$pdf->Cell(45, 6, pdf_utf8($jours_presents . ' jour(s)'), 0, 0);
$pdf->SetFont('Helvetica', 'B', 10);
$pdf->Cell(45, 6, pdf_utf8('Heures payées :'), 0, 0);
$pdf->SetFont('Helvetica', '', 10);
$pdf->SetTextColor($color_green_text[0], $color_green_text[1], $color_green_text[2]);
$pdf->Cell(45, 6, pdf_utf8(number_format((float)$heures_payees, 1, ',', ' ') . ' h'), 0, 1);
$pdf->SetTextColor(40, 40, 40);

// Ligne 2 : retards + heures annulées
$pdf->SetFont('Helvetica', 'B', 10);
$pdf->Cell(45, 6, pdf_utf8('Total retards :'), 0, 0);
$pdf->SetFont('Helvetica', '', 10);
$pdf->SetTextColor($minutes_retard > 0 ? $color_orange_text[0] : 40, $minutes_retard > 0 ? $color_orange_text[1] : 40, $minutes_retard > 0 ? $color_orange_text[2] : 40);
$pdf->Cell(45, 6, pdf_utf8($minutes_retard . ' min'), 0, 0);
$pdf->SetTextColor(40, 40, 40);
$pdf->SetFont('Helvetica', 'B', 10);
$pdf->Cell(45, 6, pdf_utf8('Heures annulées :'), 0, 0);
$pdf->SetFont('Helvetica', '', 10);
$pdf->SetTextColor($heures_annulees > 0 ? $color_red_text[0] : 40, $heures_annulees > 0 ? $color_red_text[1] : 40, $heures_annulees > 0 ? $color_red_text[2] : 40);
$pdf->Cell(45, 6, pdf_utf8(number_format((float)$heures_annulees, 1, ',', ' ') . ' h'), 0, 1);
$pdf->SetTextColor(40, 40, 40);

// ===== DÉTAIL DES COURS POINTÉS (PRESTATAIRES) =====
if (!empty($detail_cours)) {
    $pdf->Ln(4);
    $pdf->SetTextColor($color_navy[0], $color_navy[1], $color_navy[2]);
    $pdf->SetFont('Helvetica', 'B', 11);

    $titre = 'Détail des cours pointés (' . count($detail_cours) . ' cours';
    if (!empty($detail_resume['nb_cours_annules'])) {
        $titre .= ' — ' . $detail_resume['nb_cours_annules'] . ' annulé(s)';
    }
    $titre .= ')';
    $pdf->Cell(0, 6, pdf_utf8($titre), 0, 1, 'L');

    // En-tête du tableau
    $pdf->SetFillColor($color_blue[0], $color_blue[1], $color_blue[2]);
    $pdf->SetTextColor(255, 255, 255);
    $pdf->SetFont('Helvetica', 'B', 8);

    $w_date = 18;
    $w_matiere = 32;
    $w_classe = 25;
    $w_creneau = 25;
    $w_arrivee = 15;
    $w_depart = 15;
    $w_paye = 15;
    $w_annule = 15;
    $w_statut = 20;
    // Total : 180 mm

    $pdf->Cell($w_date, 7, pdf_utf8('Date'), 1, 0, 'C', true);
    $pdf->Cell($w_matiere, 7, pdf_utf8('Matière'), 1, 0, 'C', true);
    $pdf->Cell($w_classe, 7, pdf_utf8('Classe'), 1, 0, 'C', true);
    $pdf->Cell($w_creneau, 7, pdf_utf8('Créneau'), 1, 0, 'C', true);
    $pdf->Cell($w_arrivee, 7, pdf_utf8('Arr.'), 1, 0, 'C', true);
    $pdf->Cell($w_depart, 7, pdf_utf8('Dép.'), 1, 0, 'C', true);
    $pdf->Cell($w_paye, 7, pdf_utf8('Payé'), 1, 0, 'C', true);
    $pdf->Cell($w_annule, 7, pdf_utf8('Annulé'), 1, 0, 'C', true);
    $pdf->Cell($w_statut, 7, pdf_utf8('Statut'), 1, 1, 'C', true);

    // Lignes
    $pdf->SetFont('Helvetica', '', 8);
    $fill = false;

    foreach ($detail_cours as $cr) {
        // Couleur de fond selon statut
        if (!empty($cr['cours_annule'])) {
            $pdf->SetFillColor($color_red_bg[0], $color_red_bg[1], $color_red_bg[2]);
            $fill = true;
        } elseif ((float)($cr['heures_annulees'] ?? 0) > 0) {
            $pdf->SetFillColor(254, 243, 199); // orange très clair
            $fill = true;
        } else {
            $pdf->SetFillColor($fill ? 250 : 255, $fill ? 250 : 255, $fill ? 250 : 255);
        }

        $pdf->SetTextColor(40, 40, 40);

        $date_fmt = $cr['date_fmt'] ?? (isset($cr['date_jour']) ? date('d/m', strtotime($cr['date_jour'])) : '-');
        $matiere = $cr['matiere_libelle'] ?? '-';
        $classe = $cr['classe_libelle'] ?? '-';
        $creneau = $cr['creneau_prevu'] ?? '-';
        $arr = $cr['heure_arrivee_fmt'] ?? (isset($cr['heure_arrivee']) ? substr($cr['heure_arrivee'], 0, 5) : '-');
        $dep = $cr['heure_depart_fmt'] ?? (isset($cr['heure_depart']) ? substr($cr['heure_depart'], 0, 5) : '-');
        $paye = number_format((float)($cr['heures_payees'] ?? 0), 1, ',', ' ') . 'h';
        $annule = (float)($cr['heures_annulees'] ?? 0) > 0
            ? number_format((float)$cr['heures_annulees'], 1, ',', ' ') . 'h'
            : '-';
        $statut = $cr['statut_label'] ?? 'Payé';

        // Troncature des textes longs
        $matiere = mb_substr($matiere, 0, 22, 'UTF-8');
        $classe = mb_substr($classe, 0, 16, 'UTF-8');

        $pdf->Cell($w_date, 6, pdf_utf8($date_fmt), 1, 0, 'C', $fill);
        $pdf->Cell($w_matiere, 6, pdf_utf8($matiere), 1, 0, 'L', $fill);
        $pdf->Cell($w_classe, 6, pdf_utf8($classe), 1, 0, 'L', $fill);
        $pdf->Cell($w_creneau, 6, pdf_utf8($creneau), 1, 0, 'C', $fill);
        $pdf->Cell($w_arrivee, 6, pdf_utf8($arr), 1, 0, 'C', $fill);
        $pdf->Cell($w_depart, 6, pdf_utf8($dep), 1, 0, 'C', $fill);

        // Payé (vert)
        $pdf->SetTextColor($color_green_text[0], $color_green_text[1], $color_green_text[2]);
        $pdf->Cell($w_paye, 6, pdf_utf8($paye), 1, 0, 'C', $fill);

        // Annulé (rouge si > 0)
        $pdf->SetTextColor(
            (float)($cr['heures_annulees'] ?? 0) > 0 ? $color_red_text[0] : 100,
            (float)($cr['heures_annulees'] ?? 0) > 0 ? $color_red_text[1] : 100,
            (float)($cr['heures_annulees'] ?? 0) > 0 ? $color_red_text[2] : 100
        );
        $pdf->Cell($w_annule, 6, pdf_utf8($annule), 1, 0, 'C', $fill);

        // Statut
        $pdf->SetTextColor(40, 40, 40);
        $pdf->Cell($w_statut, 6, pdf_utf8($statut), 1, 1, 'C', $fill);

        $fill = !$fill;
    }

    // Ligne de totaux
    $pdf->SetFont('Helvetica', 'B', 8);
    $pdf->SetFillColor(240, 240, 240);
    $pdf->SetTextColor($color_navy[0], $color_navy[1], $color_navy[2]);

    $pdf->Cell($w_date + $w_matiere + $w_classe + $w_creneau + $w_arrivee + $w_depart, 7, pdf_utf8('TOTAUX'), 1, 0, 'R', true);

    $pdf->SetTextColor($color_green_text[0], $color_green_text[1], $color_green_text[2]);
    $pdf->Cell($w_paye, 7, pdf_utf8(number_format((float)$heures_payees, 1, ',', ' ') . 'h'), 1, 0, 'C', true);

    $pdf->SetTextColor($color_red_text[0], $color_red_text[1], $color_red_text[2]);
    $pdf->Cell($w_annule, 7, pdf_utf8(number_format((float)$heures_annulees, 1, ',', ' ') . 'h'), 1, 0, 'C', true);

    $pdf->SetTextColor(40, 40, 40);
    $pdf->Cell($w_statut, 7, '', 1, 1, 'C', true);
}

// ===== RECAPITULATIF PRÉSENCE JOUR PAR JOUR (NON-PRESTATAIRES) =====
if (empty($detail_cours) && !empty($detail_jours)) {
    $pdf->Ln(6);
    $pdf->SetTextColor($color_navy[0], $color_navy[1], $color_navy[2]);
    $pdf->SetFont('Helvetica', 'B', 11);
    $pdf->Cell(0, 6, pdf_utf8('Détail des présences du mois :'), 0, 1, 'L');

    $pdf->SetFillColor($color_light_bg[0], $color_light_bg[1], $color_light_bg[2]);
    $pdf->SetFont('Helvetica', 'B', 9);
    $pdf->SetTextColor(50, 50, 50);

    $pdf->Cell(40, 6, pdf_utf8('Date'), 1, 0, 'C', true);
    $pdf->Cell(45, 6, pdf_utf8('Heure d\'arrivée'), 1, 0, 'C', true);
    $pdf->Cell(45, 6, pdf_utf8('Heure de départ'), 1, 0, 'C', true);
    $pdf->Cell(50, 6, pdf_utf8('Durée effective (h)'), 1, 1, 'C', true);

    $pdf->SetFont('Helvetica', '', 9);
    foreach ($detail_jours as $dj) {
        $arr = $dj['arrivee'] ?? '-';
        $dep = $dj['depart'] ?? '-';
        $duree = '-';
        if (!empty($dj['nb_scans']) && $dj['nb_scans'] >= 2 && isset($dj['arrivee']) && isset($dj['depart'])) {
            $duree = number_format((strtotime($dj['depart']) - strtotime($dj['arrivee'])) / 3600, 2, ',', ' ') . ' h';
        }
        $pdf->Cell(40, 6, pdf_utf8($dj['date_jour']), 1, 0, 'C');
        $pdf->Cell(45, 6, pdf_utf8($arr), 1, 0, 'C');
        $pdf->Cell(45, 6, pdf_utf8($dep), 1, 0, 'C');
        $pdf->Cell(50, 6, pdf_utf8($duree), 1, 1, 'R');
    }
}

// ===== PIED DE PAGE & SIGNATURES =====
$pdf->Ln(8);
$pdf->SetFont('Helvetica', 'I', 8);
$pdf->SetTextColor($color_gray_text[0], $color_gray_text[1], $color_gray_text[2]);
$pdf->Cell(0, 5, pdf_utf8('Document généré le ' . date('d/m/Y à H:i')), 0, 1, 'L');

$pdf->Ln(10);
$y_sig = $pdf->GetY();

$pdf->SetFont('Helvetica', 'B', 10);
$pdf->SetTextColor(40, 40, 40);
$pdf->Cell(90, 6, pdf_utf8('Signature du Responsable'), 0, 0, 'C');
$pdf->Cell(90, 6, pdf_utf8('Signature de l\'Employé'), 0, 1, 'C');

$pdf->SetDrawColor(200, 200, 200);
$pdf->Line(25, $y_sig + 25, 80, $y_sig + 25);
$pdf->Line(115, $y_sig + 25, 170, $y_sig + 25);

$pdf->Output('I', 'fiche_paie_' . $id . '.pdf');
exit;