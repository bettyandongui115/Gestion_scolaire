<?php
/**
 * fpdf_bulletin.php
 * Génération FPDF des bulletins :
 * - collège / lycée : bulletin classique
 * - primaire : bulletin annuel "COMPOSITIONS MENSUELLES"
 * - préscolaire : bulletin de compétences V/J/R
 *
 * IMPORTANT :
 * Ce fichier suppose que FPDF est installé dans :
 *     /fpdf/fpdf.php
 */

require_once __DIR__ . '/fpdf/fpdf.php';

class BulletinPDF extends FPDF
{
    const COULEUR_BANNIERE = [14, 74, 105];
    const MARGE_X = 12;

    const COULEUR_V = [34, 197, 94];
    const COULEUR_J = [234, 179, 8];
    const COULEUR_R = [239, 68, 68];

    const LABELS_NIVEAU = [
        'V' => 'Très bon',
        'J' => 'Bon',
        'R' => 'En progrès'
    ];

    private string $cheminLogo;

    public function __construct(string $cheminLogo = '')
    {
        parent::__construct('P', 'mm', 'A4');
        $this->cheminLogo = $cheminLogo;
        $this->SetAutoPageBreak(false);
        $this->SetMargins(self::MARGE_X, 8, self::MARGE_X);
        $this->SetTitle('Bulletin scolaire');
        $this->SetAuthor('Centre Scolaire Héritier');
    }

    private function utf8ToLatin(string $txt): string
    {
        $conv = @iconv('UTF-8', 'ISO-8859-1//TRANSLIT', $txt);
        return $conv !== false ? $conv : $txt;
    }

    public function Cell(
        $w,
        $h = 0,
        $txt = '',
        $border = 0,
        $ln = 0,
        $align = '',
        $fill = false,
        $link = ''
    ) {
        parent::Cell(
            $w,
            $h,
            $this->utf8ToLatin((string)$txt),
            $border,
            $ln,
            $align,
            $fill,
            $link
        );
    }

    public function MultiCell(
        $w,
        $h,
        $txt,
        $border = 0,
        $align = 'J',
        $fill = false
    ) {
        parent::MultiCell(
            $w,
            $h,
            $this->utf8ToLatin((string)$txt),
            $border,
            $align,
            $fill
        );
    }

    /**
     * En-tête portrait utilisé pour collège/lycée/compétences.
     */
    private function dessinerEntete(array $ecole): void
    {
        $x0 = self::MARGE_X;

        $this->SetDrawColor(0, 0, 0);
        $this->Rect(6, 6, 198, 285);

        if ($this->cheminLogo && file_exists($this->cheminLogo)) {
            $this->Image($this->cheminLogo, $x0 + 1, 11, 22, 22);
        }

        $this->SetTextColor(0, 0, 0);

        $this->SetXY($x0 + 26, 11);
        $this->SetFont('Times', '', 11);
        $this->Cell(90, 5, $ecole['nom1'] ?? '', 0, 2);

        $this->SetFont('Times', 'B', 13);
        $this->SetX($x0 + 26);
        $this->Cell(90, 6, $ecole['nom2'] ?? '', 0, 2);

        $this->SetFont('Times', '', 9);
        $this->SetX($x0 + 26);
        $this->Cell(90, 4, '***********', 0, 2);

        $this->SetFont('Times', '', 10);
        $this->SetX($x0 + 26);
        $this->Cell(90, 5, $ecole['direction'] ?? '', 0, 2);

        $this->SetFont('Times', '', 9);
        $this->SetX($x0 + 26);
        $this->Cell(90, 4, '**********', 0, 2);

        $this->SetFont('Arial', 'B', 10);
        $this->SetXY($x0 + 110, 11);
        $this->Cell(76, 5, 'République du Congo', 0, 2, 'R');
        $this->SetX($x0 + 110);
        $this->Cell(76, 5, 'Unité-Travail-Progrès', 0, 2, 'R');

        $this->SetXY($x0 + 110, 21);
        $this->Cell(76, 5, '*************', 0, 2, 'R');

        $this->SetFont('Arial', 'B', 9);
        $this->SetXY($x0, 37);
        $this->Cell(186, 5, $ecole['filieres'] ?? '', 0, 1, 'C');

        $this->SetFont('Arial', '', 8.5);
        $this->Cell(186, 4.5, $ecole['adresse'] ?? '', 0, 1, 'C');
        $this->Cell(186, 4.5, $ecole['tel'] ?? '', 0, 1, 'C');
    }

    private function dessinerBandeauTitre(string $titre): void
    {
        $x0 = self::MARGE_X;

        $this->SetFillColor(...self::COULEUR_BANNIERE);
        $this->SetTextColor(255, 255, 255);
        $this->SetFont('Arial', 'B', 14);
        $this->SetXY($x0, 56);
        $this->Cell(186, 10, $titre, 0, 1, 'C', true);

        $this->SetTextColor(0, 0, 0);
    }
private function dessinerBlocEleve(
    array $eleve,
    string $classeLabel,
    string $anneeLabel
): float {
    $x0 = self::MARGE_X;
    $y = 71;

    $ligne = function (
        string $label,
        string $valeur,
        ?string $label2 = null,
        ?string $valeur2 = null
    ) use ($x0, &$y) {
        $this->SetFont('Arial', 'B', 9);
        $this->SetXY($x0, $y);
        $this->Cell(48, 6, $label, 0, 0);

        $this->SetFont('Arial', '', 9);
        $largeurVal = $label2 ? 60 : 130;
        $this->Cell($largeurVal, 6, $valeur, 0, 0);

        if ($label2 !== null) {
            $this->SetFont('Arial', 'B', 9);
            $this->Cell(8, 6, $label2, 0, 0);

            $this->SetFont('Arial', '', 9);
            $this->Cell(60, 6, $valeur2 ?? '', 0, 0);
        }

        $y += 6.5;
    };

    $nom = trim((string)($eleve['nom'] ?? ''));
    $prenom = trim((string)($eleve['prenom'] ?? ''));

    $dateNaiss = '';
    if (!empty($eleve['date_naissance'])) {
        $timestamp = strtotime($eleve['date_naissance']);
        if ($timestamp !== false) {
            $dateNaiss = date('d/m/Y', $timestamp);
        }
    }

    $genre = '';
    if (($eleve['sexe'] ?? '') === 'M') {
        $genre = 'Masculin';
    } elseif (($eleve['sexe'] ?? '') === 'F') {
        $genre = 'Féminin';
    }

    // --------------------------------------------------------
    // SÉRIE — affichée uniquement si présente (Lycée, sinon rien)
    // Accepte 'serie_classe' (nouveau) ou 'serie' (fallback)
    // --------------------------------------------------------
    $serie = trim((string)($eleve['serie_classe'] ?? $eleve['serie'] ?? ''));

    $ligne('Matricule', (string)($eleve['matricule'] ?? ''));
    $ligne('Nom (s)', $nom);
    $ligne('Prénom (s)', $prenom);
    $ligne(
        'Date et lieu de naissance',
        $dateNaiss,
        'à',
        (string)($eleve['lieu_naissance'] ?? '')
    );
    $ligne('Genre', $genre);
    $ligne('Classe', $classeLabel);

    // Ligne Série affichée seulement si non vide
    if ($serie !== '') {
        $ligne('Série', $serie);
    }

    $ligne('Adresse', (string)($eleve['adresse'] ?? ''));
    $ligne('Année scolaire', $anneeLabel);

    return $y;
}

    /**
     * Bulletin classique collège/lycée.
     */
    public function ajouterBulletin(
        array $ecole,
        array $eleve,
        string $classeLabel,
        string $anneeLabel,
        string $typePeriode,
        array $matieres,
        array $notesEleve,
        array $bulletinEleve,
        array $statsClasse,
        string $lieuDate,
        string $signataire
    ): void {
        $this->AddPage('P');
        $x0 = self::MARGE_X;

        $this->dessinerEntete($ecole);
        $this->dessinerBandeauTitre(
            'BULLETIN DE NOTES ' . (function_exists('libellePeriode')
                ? libellePeriode($typePeriode)
                : strtoupper($typePeriode))
        );

        $y = $this->dessinerBlocEleve(
            $eleve,
            $classeLabel,
            $anneeLabel
        );

        $y += 3;

        $colDisciplines = 55;
        $colNotes = 18;
        $colCoef = 15;
        $colMoyPond = 23;
        $colRang = 15;
        $colMention = 30;
        $colEnseignant = 30;
        $hRow = 7;

        $this->SetFillColor(...self::COULEUR_BANNIERE);
        $this->SetTextColor(255, 255, 255);
        $this->SetFont('Arial', 'B', 8);

        $this->SetXY($x0, $y);
        $this->Cell($colDisciplines, $hRow, 'Disciplines', 1, 0, 'L', true);
        $this->Cell($colNotes, $hRow, 'Notes/20', 1, 0, 'C', true);
        $this->Cell($colCoef, $hRow, 'Coef.', 1, 0, 'C', true);
        $this->Cell($colMoyPond, $hRow, 'Moy. Pond.', 1, 0, 'C', true);
        $this->Cell($colRang, $hRow, 'Rang', 1, 0, 'C', true);
        $this->Cell($colMention, $hRow, 'Mention', 1, 0, 'C', true);
        $this->Cell($colEnseignant, $hRow, 'Enseignant', 1, 1, 'C', true);

        $y += $hRow;
        $this->SetTextColor(0, 0, 0);
        $this->SetFont('Arial', '', 8);

        foreach ($matieres as $mat) {
            $idm = $mat['id_matiere'];
            $note = $notesEleve[$idm] ?? [];
            $moy = $note['moyenne'] ?? null;

            $coef = (float)($mat['coefficient'] ?? 1);
            $moyPond = $moy !== null ? round((float)$moy * $coef, 2) : null;

            $enseignant = trim(
                (string)($mat['ens_nom'] ?? '') . ' ' .
                (string)($mat['ens_prenom'] ?? '')
            );

            $this->SetXY($x0, $y);
            $this->Cell($colDisciplines, $hRow, (string)$mat['libelle'], 1, 0, 'L');
            $this->Cell(
                $colNotes,
                $hRow,
                $moy !== null ? number_format((float)$moy, 2) : '',
                1,
                0,
                'C'
            );
            $this->Cell($colCoef, $hRow, number_format($coef, 1), 1, 0, 'C');
            $this->Cell(
                $colMoyPond,
                $hRow,
                $moyPond !== null ? number_format($moyPond, 2) : '',
                1,
                0,
                'C'
            );
            $this->Cell($colRang, $hRow, (string)($note['rang'] ?? ''), 1, 0, 'C');
            $this->Cell($colMention, $hRow, (string)($note['mention'] ?? ''), 1, 0, 'C');
            $this->Cell($colEnseignant, $hRow, $enseignant ?: '-', 1, 1, 'L');

            $y += $hRow;
        }

        $y += 2;

        $wLabel = 28;
        $wValue = 12;
        $wConduite = 37;
        $wTotal = 28;
        $wCoef = 18;
        $wMoyenne = 30;
        $wRang = 33;

        $this->SetFillColor(...self::COULEUR_BANNIERE);
        $this->SetTextColor(255, 255, 255);
        $this->SetFont('Arial', 'B', 8);

        $this->SetXY($x0, $y);
        $this->Cell($wLabel + $wValue, $hRow, 'Classe', 1, 0, 'C', true);
        $this->Cell($wConduite, $hRow, 'Conduite', 1, 0, 'C', true);
        $this->Cell($wTotal, $hRow, 'Total', 1, 0, 'C', true);
        $this->Cell($wCoef, $hRow, 'Coef.', 1, 0, 'C', true);
        $this->Cell($wMoyenne, $hRow, 'Moyenne', 1, 0, 'C', true);
        $this->Cell($wRang, $hRow, 'Rang', 1, 1, 'C', true);

        $y += $hRow;
        $this->SetTextColor(0, 0, 0);
        $this->SetFont('Arial', '', 8);

        $this->SetXY($x0, $y);
        $this->Cell($wLabel, $hRow, 'Inscrits', 1, 0, 'L');
        $this->Cell($wValue, $hRow, (string)($statsClasse['inscrits'] ?? ''), 1, 0, 'C');
        $this->Cell($wConduite, $hRow, (string)($bulletinEleve['conduite'] ?? ''), 1, 0, 'C');
        $this->Cell(
            $wTotal,
            $hRow,
            ($bulletinEleve['total_brut'] ?? '') !== ''
                ? number_format((float)$bulletinEleve['total_brut'], 2)
                : '',
            1,
            0,
            'C'
        );
        $this->Cell(
            $wCoef,
            $hRow,
            ($bulletinEleve['total_coef'] ?? '') !== ''
                ? number_format((float)$bulletinEleve['total_coef'], 1)
                : '',
            1,
            0,
            'C'
        );
        $this->Cell(
            $wMoyenne,
            $hRow * 2,
            ($bulletinEleve['moyenne_generale'] ?? null) !== null
                ? number_format((float)$bulletinEleve['moyenne_generale'], 2)
                : '',
            1,
            0,
            'C'
        );
        $this->Cell(
            $wRang,
            $hRow * 2,
            ($bulletinEleve['rang'] ?? null) !== null
                ? (string)$bulletinEleve['rang']
                : '',
            1,
            1,
            'C'
        );

        $y += $hRow;

        $this->SetXY($x0, $y);
        $this->Cell($wLabel, $hRow, 'Admis', 1, 0, 'L');
        $this->Cell($wValue, $hRow, (string)($statsClasse['admis'] ?? ''), 1, 0, 'C');
        $y += $hRow;

        $this->SetXY($x0, $y);
        $this->Cell($wLabel, $hRow, 'Moyenne min', 1, 0, 'L');
        $this->Cell(
            $wValue,
            $hRow,
            ($statsClasse['moyenne_min'] ?? null) !== null
                ? number_format((float)$statsClasse['moyenne_min'], 2)
                : '',
            1,
            0,
            'C'
        );
        $y += $hRow;

        $this->SetXY($x0, $y);
        $this->Cell($wLabel, $hRow, 'Moyenne max', 1, 0, 'L');
        $this->Cell(
            $wValue,
            $hRow,
            ($statsClasse['moyenne_max'] ?? null) !== null
                ? number_format((float)$statsClasse['moyenne_max'], 2)
                : '',
            1,
            0,
            'C'
        );
        $y += $hRow;

        $this->SetXY($x0, $y);
        $this->Cell($wLabel, $hRow, 'Taux de réussite', 1, 0, 'L');
        $this->Cell(
            $wValue,
            $hRow,
            number_format((float)($statsClasse['taux_reussite'] ?? 0), 1) . '%',
            1,
            0,
            'C'
        );

        $this->dessinerSignature($y + 2, $lieuDate, $signataire);
    }

    /**
     * Bulletin annuel de compétences V/J/R.
     */
    public function ajouterBulletinCompetences(
        array $ecole,
        array $eleve,
        string $classeLabel,
        string $anneeLabel,
        array $competences,
        array $niveaux,
        string $lieuDate,
        string $signataire
    ): void {
        $this->AddPage('P');

        $this->dessinerEntete($ecole);
        $this->dessinerBandeauTitre('BULLETIN ANNUEL DE COMPÉTENCES');

        $y = $this->dessinerBlocEleve(
            $eleve,
            $classeLabel,
            $anneeLabel
        );

        $y += 3;

        $this->SetFont('Arial', 'B', 9);
        $this->SetXY(self::MARGE_X, $y);
        $this->Cell(20, 6, 'Légende :', 0, 0, 'L');

        $legende = [
            'V' => self::COULEUR_V,
            'J' => self::COULEUR_J,
            'R' => self::COULEUR_R
        ];

        foreach ($legende as $lettre => $couleur) {
            $this->SetFillColor(...$couleur);
            $this->SetTextColor(255, 255, 255);
            $this->SetFont('Arial', 'B', 9);
            $this->Cell(8, 6, $lettre, 1, 0, 'C', true);

            $this->SetTextColor(0, 0, 0);
            $this->SetFont('Arial', '', 9);
            $this->Cell(38, 6, self::LABELS_NIVEAU[$lettre], 0, 0, 'L');
        }

        $y += 10;

        $colCompetence = 130;
        $colNiveau = 56;
        $hRow = 8;

        $this->SetFillColor(...self::COULEUR_BANNIERE);
        $this->SetTextColor(255, 255, 255);
        $this->SetFont('Arial', 'B', 9);

        $this->SetXY(self::MARGE_X, $y);
        $this->Cell($colCompetence, $hRow, 'Compétence', 1, 0, 'L', true);
        $this->Cell($colNiveau, $hRow, 'Niveau atteint', 1, 1, 'C', true);

        $y += $hRow;

        $this->SetTextColor(0, 0, 0);
        $this->SetFont('Arial', '', 9);

        foreach ($competences as $comp) {
            $idc = $comp['id_competence'];
            $niveau = $niveaux[$idc] ?? null;

            $this->SetXY(self::MARGE_X, $y);
            $this->Cell(
                $colCompetence,
                $hRow,
                (string)$comp['libelle'],
                1,
                0,
                'L'
            );

            if ($niveau && isset($legende[$niveau])) {
                $this->SetFillColor(...$legende[$niveau]);
                $this->SetTextColor(255, 255, 255);
                $this->SetFont('Arial', 'B', 9);

                $this->Cell(
                    $colNiveau,
                    $hRow,
                    $niveau . ' - ' . self::LABELS_NIVEAU[$niveau],
                    1,
                    1,
                    'C',
                    true
                );
            } else {
                $this->SetTextColor(0, 0, 0);
                $this->SetFont('Arial', '', 9);
                $this->Cell(
                    $colNiveau,
                    $hRow,
                    'Non évalué',
                    1,
                    1,
                    'C'
                );
            }

            $y += $hRow;
        }

        $this->dessinerSignature($y + 5, $lieuDate, $signataire);
    }

    private function dessinerSignature(
        float $y,
        string $lieuDate,
        string $signataire
    ): void {
        $this->SetFont('Arial', '', 9);
        $this->SetXY(self::MARGE_X + 100, $y + 12);
        $this->Cell(86, 5, $lieuDate, 0, 1, 'R');

        $this->SetFont('Arial', 'B', 9);
        $this->SetX(self::MARGE_X + 100);
        $this->Cell(86, 5, 'La Directrice Générale', 0, 1, 'R');

        $this->SetXY(self::MARGE_X + 100, $y + 28);
        $this->Cell(86, 5, $signataire, 0, 1, 'R');
    }

    /**
     * ================================================================
     * BULLETIN PRIMAIRE ANNUEL
     * Reproduit la structure de la maquette :
     *
     * Octobre / Novembre / Décembre / Janvier / Février
     * Mars / Avril / Mai / Examen de passage
     *
     * Colonnes :
     * Dictée /10, Questions /10, Calcul écrit /20, Calcul mental /10,
     * Français /20, Écriture /10, Question de cours /20, Dessin /10,
     * Lecture /10, Récitation /10, Total /150, Moyenne /10, Rang,
     * Nombre d'élèves, Conduite.
     * ================================================================
     */
    public function ajouterBulletinPrimaireAnnuel(
        array $ecole,
        array $eleve,
        string $classeLabel,
        string $anneeLabel,
        array $matieres,
        array $lignes,
        string $lieuDate,
        string $signataire,
        string $titrePeriode = 'Bulletin annuel'
    ): void {
        /*
         * MAQUETTE PRIMAIRE — A4 PAYSAGE
         * ------------------------------------------------------------
         * Design moderne avec couleurs professionnelles et meilleure lisibilité.
         */
        $this->AddPage('L');

        $pageW = 297;
        $pageH = 210;
        $marge = 7;
        $largeur = $pageW - (2 * $marge);

        $this->SetAutoPageBreak(false);

        // Couleurs professionnelles
        $colorHeader = [212, 175, 55];      // Or professionnel
        $colorHeaderBg = [248, 250, 252];   // Gris très clair
        $colorBorder = [44, 62, 80];        // Bleu marine foncé
        $colorAlternate = [241, 245, 249];  // Gris très clair alterné

        $this->SetDrawColor($colorBorder[0], $colorBorder[1], $colorBorder[2]);
        $this->SetTextColor(44, 62, 80);

        /* ============================================================
         * CADRE EXTÉRIEUR — bordure élégante avec double trait
         * ============================================================ */
        $this->SetLineWidth(0.8);
        $this->Rect(4.5, 4.5, 288, 201);
        $this->SetLineWidth(0.3);
        $this->Rect(6.5, 6.5, 284, 197);

        /* ============================================================
         * EN-TÊTE PRIMAIRE — fond coloré et typographie moderne
         * ============================================================ */
        $this->SetFillColor($colorHeaderBg[0], $colorHeaderBg[1], $colorHeaderBg[2]);
        $this->Rect($marge, 8, $largeur, 25, 'F');

        // Logo
        if ($this->cheminLogo && file_exists($this->cheminLogo)) {
            $this->Image($this->cheminLogo, 10, 10, 25, 25);
        }

        // Bloc établissement à gauche
        $this->SetTextColor($colorHeader[0], $colorHeader[1], $colorHeader[2]);
        $this->SetFont('Arial', 'B', 11);
        $this->SetXY(40, 10);
        $this->Cell(70, 5, strtoupper((string)($ecole['nom1'] ?? 'CENTRE SCOLAIRE')), 0, 1, 'L');

        $this->SetFont('Arial', 'B', 14);
        $this->SetX(40);
        $this->Cell(70, 6, strtoupper((string)($ecole['nom2'] ?? 'HENRI ASNATH')), 0, 1, 'L');

        $this->SetTextColor(71, 85, 105);
        $this->SetFont('Arial', '', 7.5);
        $this->SetX(40);
        $this->Cell(70, 4, 'Direction des études', 0, 1, 'L');
        $this->SetX(40);
        $this->Cell(70, 4, str_repeat('—', 15), 0, 1, 'L');

        // Titre central
        $this->SetTextColor($colorBorder[0], $colorBorder[1], $colorBorder[2]);
        $this->SetFont('Arial', 'B', 15);
        $this->SetXY(110, 9);
        $this->Cell(85, 8, 'COMPOSITIONS MENSUELLES', 0, 1, 'C');

        $this->SetTextColor(71, 85, 105);
        $this->SetFont('Arial', 'B', 8);
        $this->SetXY(110, 18);
        $this->Cell(85, 4.5, 'Crèche - Garderie - Préscolaire - Primaire - Collège - Lycée', 0, 1, 'C');

        $this->SetFont('Arial', '', 7.5);
        $this->SetXY(110, 23);
        $this->Cell(85, 4, "Avenue de l'ORSTOM n°07, Château d'eau", 0, 1, 'C');
        $this->SetXY(110, 27);
        $this->Cell(85, 4, 'Tel : 06 884 14 30', 0, 1, 'C');

        // Bloc République à droite
        $this->SetTextColor($colorBorder[0], $colorBorder[1], $colorBorder[2]);
        $this->SetFont('Arial', 'B', 10);
        $this->SetXY(205, 10);
        $this->Cell(75, 5, 'RÉPUBLIQUE DU CONGO', 0, 1, 'R');
        $this->SetX(205);
        $this->Cell(75, 5, 'Unité - Travail - Progrès', 0, 1, 'R');
        $this->SetX(205);
        $this->Cell(75, 5, str_repeat('—', 15), 0, 1, 'R');

        // Séparation élégante
        $this->SetLineWidth(0.5);
        $this->SetDrawColor($colorHeader[0], $colorHeader[1], $colorHeader[2]);
        $this->Line($marge, 34, $pageW - $marge, 34);
        $this->SetLineWidth(0.2);
        $this->SetDrawColor($colorBorder[0], $colorBorder[1], $colorBorder[2]);
/* ============================================================
 * INFORMATIONS ÉLÈVE
 * ============================================================ */
$nom = trim((string)($eleve['nom'] ?? ''));
$prenom = trim((string)($eleve['prenom'] ?? ''));
$nomComplet = trim($nom . ' ' . $prenom);

$dateNaiss = '';
if (!empty($eleve['date_naissance'])) {
    $ts = strtotime((string)$eleve['date_naissance']);
    if ($ts !== false) {
        $dateNaiss = date('d/m/Y', $ts);
    }
}

$this->SetFillColor($colorHeaderBg[0], $colorHeaderBg[1], $colorHeaderBg[2]);
$this->Rect($marge, 36, $largeur, 8, 'F');

// ----- Bloc 1 : NOM(S) ET PRÉNOM(S) -----
$this->SetTextColor($colorBorder[0], $colorBorder[1], $colorBorder[2]);
$this->SetFont('Arial', 'B', 7.5);
$this->SetXY($marge + 2, 37);
$this->Cell(34, 6, 'NOM(S) ET PRÉNOM(S)', 0, 0, 'L');   // ← 34mm au lieu de 28

$this->SetTextColor(44, 62, 80);
$this->SetFont('Arial', '', 7.5);
$this->Cell(73, 6, $nomComplet, 0, 0, 'L');              // ← 73mm au lieu de 80

// ----- Bloc 2 : NÉ(E) -----
$this->SetTextColor($colorBorder[0], $colorBorder[1], $colorBorder[2]);
$this->SetFont('Arial', 'B', 7.5);
$this->Cell(13, 6, 'NÉ(E)', 0, 0, 'L');

$this->SetTextColor(44, 62, 80);
$this->SetFont('Arial', '', 7.5);
$this->Cell(32, 6, $dateNaiss, 0, 0, 'L');

// ----- Bloc 3 : COURS -----
$this->SetTextColor($colorBorder[0], $colorBorder[1], $colorBorder[2]);
$this->SetFont('Arial', 'B', 7.5);
$this->Cell(15, 6, 'COURS', 0, 0, 'L');

$this->SetTextColor(44, 62, 80);
$this->SetFont('Arial', '', 7.5);
$this->Cell(38, 6, $classeLabel, 0, 0, 'L');

// ----- Bloc 4 : ANNÉE -----
$this->SetTextColor($colorBorder[0], $colorBorder[1], $colorBorder[2]);
$this->SetFont('Arial', 'B', 7.5);
$this->Cell(14, 6, 'ANNÉE', 0, 0, 'L');

$this->SetTextColor(44, 62, 80);
$this->SetFont('Arial', '', 7.5);
$this->Cell(32, 6, $anneeLabel, 0, 1, 'L');

        $this->SetLineWidth(0.4);
        $this->SetDrawColor($colorHeader[0], $colorHeader[1], $colorHeader[2]);
        $this->Line($marge, 45, $pageW - $marge, 45);
        $this->SetLineWidth(0.2);
        $this->SetDrawColor($colorBorder[0], $colorBorder[1], $colorBorder[2]);

        /* ============================================================
         * NORMALISATION DES MATIÈRES
         * ============================================================ */
        $normaliser = function ($texte): string {
            $texte = trim(mb_strtolower((string)$texte, 'UTF-8'));
            $texte = strtr($texte, [
                'é'=>'e', 'è'=>'e', 'ê'=>'e', 'ë'=>'e',
                'à'=>'a', 'â'=>'a', 'ä'=>'a',
                'î'=>'i', 'ï'=>'i',
                'ô'=>'o', 'ö'=>'o',
                'ù'=>'u', 'û'=>'u', 'ü'=>'u',
                'ç'=>'c'
            ]);
            return preg_replace('/\s+/', ' ', $texte) ?? $texte;
        };

        /* ============================================================
         * NORMALISATION DES LIBELLÉS DE PÉRIODE (mois + examen)
         * ------------------------------------------------------------
         * CORRECTION MAJEURE : cette closure gère tous les formats :
         *   'Oct.'    → 'octobre'
         *   'Octobre' → 'octobre'
         *   'OCT'     → 'octobre'
         *   'Janv.'   → 'janvier'
         *   '1er Trimestre' → '1er trimestre'
         *   etc.
         * Sans elle, la conduite d'Octobre/Novembre/Décembre/Janvier/Février
         * n'était pas retrouvée (le point dans 'Oct.' cassait le match).
         * ============================================================ */
        $normaliserMois = function ($texte) use ($normaliser): string {
            $cle = $normaliser((string)$texte);
            // Retirer les points et les espaces en début/fin
            $cle = trim(str_replace('.', '', $cle));
            $cle = preg_replace('/\s+/', ' ', $cle) ?? $cle;

            // Dictionnaire d'alias → clé canonique
            $alts = [
                'oct'         => 'octobre',
                'octo'        => 'octobre',
                'nov'         => 'novembre',
                'dec'         => 'decembre',
                'jan'         => 'janvier',
                'janv'        => 'janvier',
                'fev'         => 'fevrier',
                'fevr'        => 'fevrier',
                'avr'         => 'avril',
                'juil'        => 'juillet',
                'juill'       => 'juillet',
                'aout'        => 'aout',
                'sept'        => 'septembre',
                'septembre'   => 'septembre',
                '1er'         => '1er trimestre',
                '1er tr'      => '1er trimestre',
                '1er trim'    => '1er trimestre',
                '1er trimestre' => '1er trimestre',
                '2e'          => '2e trimestre',
                '2eme'        => '2e trimestre',
                '2e tr'       => '2e trimestre',
                '2e trim'     => '2e trimestre',
                '2e trimestre' => '2e trimestre',
                '3e'          => '3e trimestre',
                '3eme'        => '3e trimestre',
                '3e tr'       => '3e trimestre',
                '3e trim'     => '3e trimestre',
                '3e trimestre' => '3e trimestre',
                'exam'        => 'examen de passage',
                'examen'      => 'examen de passage',
                'examen de passage' => 'examen de passage',
                'examen passage'    => 'examen de passage',
            ];

            return $alts[$cle] ?? $cle;
        };

        /*
         * Aucun array_slice(), aucun remplissage artificiel.
         * Toutes les matières reçues sont affichées.
         */
        $matieresFinales = [];
        foreach ($matieres as $mat) {
            if (!is_array($mat)) {
                continue;
            }

            $id = $mat['id_matiere'] ?? null;
            $libelle = trim((string)($mat['libelle'] ?? ''));

            if ($id === null || $libelle === '') {
                continue;
            }

            $mat['bareme'] = $mat['bareme'] ?? $mat['max'] ?? 10;
            $matieresFinales[] = $mat;
        }

        /*
         * Libellé court uniquement pour la lisibilité visuelle.
         */
        $abreviations = [
            'calcul ecrit'      => "CALCUL\nÉCRIT",
            'calcul mental'     => "CALCUL\nMENTAL",
            'question de cours' => "QUESTION\nDE COURS",
            'education physique'=> "ÉDUCATION\nPHYSIQUE",
            'education civique' => "ÉDUCATION\nCIVIQUE",
            'sciences de la vie et de la terre' => "SVT",
            'sciences naturelles'=> "SCIENCES\nNATURELLES",
        ];

        $libelleAffichage = function (string $libelle) use ($normaliser, $abreviations): string {
            $n = $normaliser($libelle);
            if (isset($abreviations[$n])) {
                return $abreviations[$n];
            }

            $mots = preg_split('/\s+/', trim($libelle)) ?: [$libelle];
            $ligne1 = '';
            $ligne2 = '';

            foreach ($mots as $mot) {
                if ($ligne2 !== '') {
                    $ligne2 .= ' ' . $mot;
                } elseif ($ligne1 === '') {
                    $ligne1 = $mot;
                } elseif (mb_strlen($ligne1 . ' ' . $mot, 'UTF-8') <= 13) {
                    $ligne1 .= ' ' . $mot;
                } else {
                    $ligne2 = $mot;
                }
            }

            if ($ligne2 === '') {
                return mb_strlen($ligne1, 'UTF-8') > 14
                    ? mb_substr($ligne1, 0, 13, 'UTF-8') . '…'
                    : $ligne1;
            }

            if (mb_strlen($ligne2, 'UTF-8') > 14) {
                $ligne2 = mb_substr($ligne2, 0, 13, 'UTF-8') . '…';
            }

            return $ligne1 . "\n" . $ligne2;
        };

        /* ============================================================
         * TABLEAU PRINCIPAL DYNAMIQUE
         * ============================================================ */
        $y = 47;

        $colMois = 25;
        $colTotal = 14;
        $colMoy = 14;
        $colRang = 13;
        $colIns = 15;
        $colonnesFixes = $colMois + $colTotal + $colMoy + $colRang + $colIns;

        $nbMatieres = count($matieresFinales);
        $espaceMatieres = $largeur - $colonnesFixes;
        $colMatiere = $nbMatieres > 0 ? $espaceMatieres / $nbMatieres : $espaceMatieres;

        if ($nbMatieres <= 8) {
            $fontEntete = 6.8;
            $fontNote = 6.5;
        } elseif ($nbMatieres <= 12) {
            $fontEntete = 6.2;
            $fontNote = 6.0;
        } elseif ($nbMatieres <= 18) {
            $fontEntete = 5.6;
            $fontNote = 5.5;
        } else {
            $fontEntete = 5.0;
            $fontNote = 5.0;
        }

        $h1 = 10;
        $h2 = 6;
        $hRow = 7;

        // En-tête tableau
        $this->SetXY($marge, $y);
        $this->SetFillColor($colorHeader[0], $colorHeader[1], $colorHeader[2]);
        $this->SetTextColor(255, 255, 255);
        $this->SetFont('Arial', 'B', 7);

        $this->Cell($colMois, $h1 + $h2, 'MOIS', 1, 0, 'C', true);

        foreach ($matieresFinales as $mat) {
            $lib = $libelleAffichage((string)$mat['libelle']);
            $x = $this->GetX();
            $yHeader = $this->GetY();

            $this->SetFont('Arial', 'B', $fontEntete);
            $this->MultiCell($colMatiere, $h1 / 2, $lib, 1, 'C', true);
            $this->SetXY($x + $colMatiere, $yHeader);
        }

        $this->SetFont('Arial', 'B', 6.5);
        $this->Cell($colTotal, $h1 + $h2, 'TOTAL', 1, 0, 'C', true);
        $this->Cell($colMoy, $h1 + $h2, 'MOY.', 1, 0, 'C', true);
        $this->Cell($colRang, $h1 + $h2, 'RANG', 1, 0, 'C', true);
        $this->Cell($colIns, $h1 + $h2, "NB\nÉLÈVES", 1, 1, 'C', true);

        /* Barèmes dynamiques */
        $this->SetXY($marge + $colMois, $y + $h1);
        $this->SetFillColor(248, 250, 252);
        $this->SetTextColor(71, 85, 105);
        $this->SetFont('Arial', 'B', max(4.5, $fontEntete - 0.3));

        foreach ($matieresFinales as $mat) {
            $bareme = $mat['bareme'] ?? 10;
            $this->Cell($colMatiere, $h2, 'Sur ' . $bareme, 1, 0, 'C', true);
        }

        $this->Cell($colTotal, $h2, '', 0, 0, 'C', true);
        $this->Cell($colMoy, $h2, '', 0, 0, 'C', true);
        $this->Cell($colRang, $h2, '', 0, 0, 'C', true);
        $this->Cell($colIns, $h2, '', 0, 1, 'C', true);

        $y += $h1 + $h2;

        /* ============================================================
         * PÉRIODES — libellés courts pour la maquette
         * ============================================================ */
        $periodesParDefaut = [
            'Oct.',
            'Nov.',
            'Déc.',
            'Janv.',
            'Fév.',
            'Mars',
            'Avril',
            'Mai',
            'Examen de passage'
        ];

        /* ============================================================
         * INDEXATION DES LIGNES REÇUES
         * ------------------------------------------------------------
         * CORRECTION : on utilise $normaliserMois() au lieu de $normaliser()
         * pour que 'Octobre' (venant de la base) matche 'Oct.' (venant du PDF).
         * ============================================================ */
        $lignesIndex = [];
        foreach ($lignes as $ligne) {
            if (!is_array($ligne)) {
                continue;
            }
            $cle = $normaliserMois($ligne['libelle_periode'] ?? '');
            if ($cle !== '') {
                $lignesIndex[$cle] = $ligne;
            }
        }

        $this->SetTextColor(44, 62, 80);
        $this->SetFont('Arial', '', $fontNote);
        $rowIndex = 0;

        foreach ($periodesParDefaut as $periode) {
            $cle = $normaliserMois($periode);        // ← CORRIGÉ
            $ligne = $lignesIndex[$cle] ?? null;

            if ($ligne === null) {
                // Fallback : recherche partielle avec la clé normalisée
                foreach ($lignesIndex as $k => $v) {
                    if ($k !== '' && ($k === $cle || str_contains($k, $cle) || str_contains($cle, $k))) {
                        $ligne = $v;
                        break;
                    }
                }
            }

            $ligne = $ligne ?? [
                'notes_matieres' => [],
                'total' => null,
                'moyenne_generale' => null,
                'rang' => null,
                'inscrits' => '',
                'conduite' => ''
            ];

            $fill = ($rowIndex % 2 === 0);
            if ($fill) {
                $this->SetFillColor($colorAlternate[0], $colorAlternate[1], $colorAlternate[2]);
            } else {
                $this->SetFillColor(255, 255, 255);
            }

            $this->SetXY($marge, $y);
            $this->Cell($colMois, $hRow, $periode, 1, 0, 'L', $fill);

            foreach ($matieresFinales as $mat) {
                $id = $mat['id_matiere'];
                $pts = $ligne['notes_matieres'][$id] ?? null;

                if ($pts === null) {
                    $pts = $ligne['notes_matieres'][(string)$id] ?? null;
                }

                $this->Cell(
                    $colMatiere,
                    $hRow,
                    ($pts !== null && $pts !== '') ? number_format((float)$pts, 1) : '',
                    1,
                    0,
                    'C',
                    $fill
                );
            }

            $total = $ligne['total'] ?? null;
            $moy = $ligne['moyenne_generale'] ?? null;
            $rang = $ligne['rang'] ?? null;
            $inscrits = $ligne['inscrits'] ?? '';

            $boldTotal = ($total !== null && $total !== '');
            $boldMoy = ($moy !== null && $moy !== '');

            $this->SetFont('Arial', $boldTotal ? 'B' : '', $fontNote);
            $this->Cell(
                $colTotal,
                $hRow,
                ($total !== null && $total !== '') ? number_format((float)$total, 1) : '',
                1,
                0,
                'C',
                $fill
            );

            $this->SetFont('Arial', $boldMoy ? 'B' : '', $fontNote);
            $this->Cell(
                $colMoy,
                $hRow,
                ($moy !== null && $moy !== '') ? number_format((float)$moy, 2) : '',
                1,
                0,
                'C',
                $fill
            );

            $this->SetFont('Arial', '', $fontNote);
            $this->Cell(
                $colRang,
                $hRow,
                ($rang !== null && $rang !== '') ? (string)$rang : '',
                1,
                0,
                'C'
            );
            $this->Cell($colIns, $hRow, (string)$inscrits, 1, 1, 'C');

            $y += $hRow;
        }

        /* ============================================================
         * APPRÉCIATIONS — avec CONDUITE
         * ============================================================ */
        $y += 3;

        $colMoisApp = 31;
        $colApp = ($largeur - $colMoisApp) / 4;
        $hAppHeader = 7;
        $hAppRow = 5.5;

        $this->SetXY($marge, $y);
        $this->SetFillColor($colorHeader[0], $colorHeader[1], $colorHeader[2]);
        $this->SetTextColor(255, 255, 255);
        $this->SetFont('Arial', 'B', 7);

        $this->Cell($largeur, $hAppHeader, 'APPRÉCIATIONS', 1, 1, 'C', true);

        $this->SetXY($marge, $y + $hAppHeader);
        $this->SetFillColor($colorHeaderBg[0], $colorHeaderBg[1], $colorHeaderBg[2]);
        $this->SetTextColor($colorBorder[0], $colorBorder[1], $colorBorder[2]);
        $this->SetFont('Arial', 'B', 6.5);

        $this->Cell($colMoisApp, $hAppHeader, 'MOIS', 1, 0, 'C', true);
        $this->Cell($colApp, $hAppHeader, 'CONDUITE', 1, 0, 'C', true);
        $this->Cell($colApp, $hAppHeader, 'MAÎTRE', 1, 0, 'C', true);
        $this->Cell($colApp, $hAppHeader, 'DIRECTEUR', 1, 0, 'C', true);
        $this->Cell($colApp, $hAppHeader, 'SIGNATURE DES PARENTS', 1, 1, 'C', true);

        $y += $hAppHeader * 2;
        $this->SetTextColor(44, 62, 80);
        $this->SetFont('Arial', '', 6);
        $rowIndex = 0;

        foreach ($periodesParDefaut as $periode) {
            /* ---------------------------------------------
             * CORRECTION : recherche avec $normaliserMois()
             * pour retrouver la conduite du bon mois.
             * --------------------------------------------- */
            $cle = $normaliserMois($periode);
            $ligne = $lignesIndex[$cle] ?? [];

            if (!$ligne) {
                foreach ($lignesIndex as $k => $v) {
                    if ($k !== '' && ($k === $cle || str_contains($k, $cle) || str_contains($cle, $k))) {
                        $ligne = $v;
                        break;
                    }
                }
            }

            $conduite = (string)($ligne['conduite'] ?? '');

            $fill = ($rowIndex % 2 === 0);
            if ($fill) {
                $this->SetFillColor($colorAlternate[0], $colorAlternate[1], $colorAlternate[2]);
            } else {
                $this->SetFillColor(255, 255, 255);
            }

            $this->SetXY($marge, $y);
            $this->Cell($colMoisApp, $hAppRow, $periode, 1, 0, 'L', $fill);
            $this->Cell($colApp, $hAppRow, $conduite, 1, 0, 'C', $fill);
            $this->Cell($colApp, $hAppRow, '', 1, 0, 'C', $fill);
            $this->Cell($colApp, $hAppRow, '', 1, 0, 'C', $fill);
            $this->Cell($colApp, $hAppRow, '', 1, 1, 'C', $fill);

            $y += $hAppRow;
            $rowIndex++;
        }

        /* ============================================================
         * NOTE AUX PARENTS + SIGNATURE
         * ============================================================ */
        $y += 5;

        $this->SetFillColor($colorHeaderBg[0], $colorHeaderBg[1], $colorHeaderBg[2]);
        $this->Rect($marge, $y, $largeur, 12, 'F');

        $this->SetTextColor($colorBorder[0], $colorBorder[1], $colorBorder[2]);
        $this->SetFont('Arial', 'B', 6.5);
        $this->SetXY($marge + 2, $y + 2);
        $this->Cell(80, 4, 'NOTE AUX PARENTS', 0, 1, 'L');

        $this->SetTextColor(71, 85, 105);
        $this->SetFont('Arial', 'I', 6);
        $this->SetXY($marge + 2, $y + 6);
        $this->MultiCell(
            $largeur - 4,
            3.5,
            'Votre enfant doit vous présenter ce bulletin de notes à signer chaque mois. ' .
            'En cas de non présentation, veuillez-vous rapprocher de la direction. ' .
            'Le total étant calculé selon les barèmes des matières de la classe, un bon élève doit au moins avoir la moyenne.',
            0,
            'L'
        );

        $y += 15;

        $this->SetFillColor($colorHeaderBg[0], $colorHeaderBg[1], $colorHeaderBg[2]);
        $this->Rect($marge, $y, $largeur, 10, 'F');

        $this->SetTextColor($colorBorder[0], $colorBorder[1], $colorBorder[2]);
        $this->SetFont('Arial', '', 6.5);
        $this->SetXY($marge + 2, $y + 2);
        $this->Cell(100, 4, $lieuDate, 0, 1, 'L');

        $this->SetFont('Arial', 'B', 6.5);
        $this->SetXY($marge + 2, $y + 6);
        $this->Cell(100, 4, 'Signature', 0, 1, 'L');

        $this->SetFont('Arial', 'B', 7);
        $this->SetXY($pageW - $marge - 85, $y + 2);
        $this->Cell(80, 4, 'La Direction', 0, 1, 'R');

        $this->SetFont('Arial', '', 6.5);
        $this->SetXY($pageW - $marge - 85, $y + 6);
        $this->Cell(80, 4, $signataire, 0, 1, 'R');
    }

    /**
     * Bulletin commun CRÈCHE / PRÉSCOLAIRE.
     */
    public function ajouterBulletinMaternelle(
        array $ecole,
        array $eleve,
        string $classeLabel,
        string $anneeLabel,
        array $competences,
        array $evaluations,
        array $resultats = [],
        array $appreciations = [],
        string $lieuDate = '',
        string $signataire = ''
    ): void {
        $this->AddPage('L');
        $this->SetAutoPageBreak(false);
        $this->SetDrawColor(0, 0, 0);
        $this->SetTextColor(0, 0, 0);
        $this->SetLineWidth(0.25);

        $W = 297.0;
        $H = 210.0;
        $m = 8.0;
        $tableW = $W - (2 * $m);

        // Cadre double de la maquette papier.
        $this->SetLineWidth(0.45);
        $this->Rect(4.5, 4.5, 288, 201);
        $this->SetLineWidth(0.18);
        $this->Rect(6.5, 6.5, 284, 197);

        /* ============================================================
         * EN-TÊTE
         * ============================================================ */
        if ($this->cheminLogo && file_exists($this->cheminLogo)) {
            $this->Image($this->cheminLogo, 11, 10, 20, 20);
        }

        $this->SetTextColor(0, 0, 0);
        $this->SetFont('Times', 'B', 12);
        $this->SetXY(33, 9);
        $this->Cell(67, 5, strtoupper((string)($ecole['nom1'] ?? 'CENTRE SCOLAIRE')), 0, 1, 'L');

        $this->SetFont('Times', 'B', 15);
        $this->SetX(33);
        $this->Cell(75, 7, strtoupper((string)($ecole['nom2'] ?? 'HENRI ASNATH')), 0, 1, 'L');

        $this->SetFont('Arial', '', 6.5);
        $this->SetX(33);
        $this->Cell(75, 3.5, '***********', 0, 1, 'L');
        $this->SetX(33);
        $this->Cell(75, 3.5, (string)($ecole['direction'] ?? 'Direction des études'), 0, 1, 'L');
        $this->SetX(33);
        $this->Cell(75, 3.5, '***********', 0, 1, 'L');

        $this->SetFont('Arial', 'B', 9);
        $this->SetXY(211, 9);
        $this->Cell(75, 4.5, 'République du Congo', 0, 1, 'R');
        $this->SetX(211);
        $this->Cell(75, 4.5, 'Unité-Travail-Progrès', 0, 1, 'R');
        $this->SetX(211);
        $this->Cell(75, 4.5, '*************', 0, 1, 'R');

        $this->SetFont('Times', 'B', 12);
        $this->SetXY(105, 9);
        $this->Cell(87, 6, 'COMPOSITIONS TRIMESTRIELLES', 0, 1, 'C');

        $this->SetFont('Arial', 'B', 7);
        $this->SetXY(105, 16);
        $this->Cell(87, 4, (string)($ecole['filieres'] ?? 'Crèche - Garderie - Préscolaire - Primaire - Collège - Lycée'), 0, 1, 'C');
        $this->SetFont('Arial', '', 6.3);
        $this->SetX(105);
        $this->Cell(87, 4, (string)($ecole['adresse'] ?? ''), 0, 1, 'C');
        $this->SetX(105);
        $this->Cell(87, 4, (string)($ecole['tel'] ?? ''), 0, 1, 'C');

        /* ============================================================
         * IDENTIFICATION
         * ============================================================ */
        $nom = trim((string)($eleve['nom'] ?? ''));
        $prenom = trim((string)($eleve['prenom'] ?? ''));
        $nomComplet = trim($nom . ' ' . $prenom);

        $dateNaiss = '';
        if (!empty($eleve['date_naissance'])) {
            $ts = strtotime((string)$eleve['date_naissance']);
            if ($ts !== false) {
                $dateNaiss = date('d/m/Y', $ts);
            }
        }

        $this->SetFont('Arial', 'B', 6.3);
        $this->SetXY($m, 29);
        $this->Cell(29, 4, 'Nom(s) et Prénom(s) :', 0, 0, 'L');
        $this->SetFont('Arial', '', 6.3);
        $this->Cell(63, 4, $nomComplet, 0, 0, 'L');
        $this->SetFont('Arial', 'B', 6.3);
        $this->Cell(14, 4, 'Né(e) le :', 0, 0, 'L');
        $this->SetFont('Arial', '', 6.3);
        $this->Cell(27, 4, $dateNaiss, 0, 0, 'L');
        $this->SetFont('Arial', 'B', 6.3);
        $this->Cell(12, 4, 'Cours :', 0, 0, 'L');
        $this->SetFont('Arial', '', 6.3);
        $this->Cell(52, 4, $classeLabel, 0, 0, 'L');
        $this->SetFont('Arial', 'B', 6.3);
        $this->Cell(12, 4, 'Année :', 0, 0, 'L');
        $this->SetFont('Arial', '', 6.3);
        $this->Cell(43, 4, $anneeLabel, 0, 1, 'L');

        /* ============================================================
         * NORMALISATION DES DONNÉES
         * ============================================================ */
        $normaliserPeriode = static function ($v): string {
            $v = strtoupper(trim((string)$v));
            $v = strtr($v, [
                'É'=>'E','È'=>'E','Ê'=>'E','Ë'=>'E','À'=>'A','Â'=>'A','Ä'=>'A',
                'Î'=>'I','Ï'=>'I','Ô'=>'O','Ö'=>'O','Ù'=>'U','Û'=>'U','Ü'=>'U','Ç'=>'C'
            ]);
            $v = preg_replace('/\s+/', ' ', $v) ?? $v;
            if (in_array($v, ['1','1T','T1','1ER','1ER TRIMESTRE','PREMIER'], true)) return '1T';
            if (in_array($v, ['2','2T','T2','2E','2E TRIMESTRE','DEUXIEME'], true)) return '2T';
            if (in_array($v, ['3','3T','T3','3E','3E TRIMESTRE','TROISIEME'], true)) return '3T';
            return $v;
        };

        $evalIndex = [];
        foreach ($evaluations as $periode => $vals) {
            $evalIndex[$normaliserPeriode($periode)] = is_array($vals) ? $vals : [];
        }

        $resultIndex = [];
        foreach ($resultats as $periode => $vals) {
            $resultIndex[$normaliserPeriode($periode)] = is_array($vals) ? $vals : [];
        }

        $appIndex = [];
        foreach ($appreciations as $periode => $vals) {
            $appIndex[$normaliserPeriode($periode)] = is_array($vals) ? $vals : [];
        }

        $pedagogiques = [];
        $psychologiques = [];
        foreach ($competences as $comp) {
            if (!is_array($comp) || empty($comp['id_competence'])) continue;
            $libelle = trim((string)($comp['libelle'] ?? ''));
            if ($libelle === '') continue;

            $type_competence = strtoupper(trim((string)(
                $comp['type_competence'] ?? ''
            )));

            if (str_contains($type_competence, 'PSYCH')) {
                $psychologiques[] = $comp;
            } else {
                $pedagogiques[] = $comp;
            }
        }

        $couleurs = [
            'V' => self::COULEUR_V,
            'J' => self::COULEUR_J,
            'R' => self::COULEUR_R
        ];

        $getCode = static function (array $index, string $periode, int $idc): string {
            $v = $index[$periode][$idc] ?? $index[$periode][(string)$idc] ?? '';
            if (is_array($v)) {
                $v = $v['niveau'] ?? $v['code'] ?? $v['evaluation'] ?? $v['valeur'] ?? '';
            }
            return strtoupper(trim((string)$v));
        };

        $texte = static function ($v): string {
            return trim((string)($v ?? ''));
        };

        /* ============================================================
         * TABLEAU 1 — COMPÉTENCES PÉDAGOGIQUES
         * ============================================================ */
        $y = 35;
        $hHeader = 13;
        $hRow = 5.8;
        $wTrim = 12;
        $wTotal = 13;
        $wActivites = 17;
        $wMoyenne = 13;
        $wRang = 12;
        $wNbEleves = 15;
        $wEduc = 13;
        $wDir = 13;
        $wParents = 17;

        $fixed = $wTrim + $wTotal + $wActivites + $wMoyenne + $wRang + $wNbEleves
               + $wEduc + $wDir + $wParents;
        $n = count($pedagogiques);
        $wComp = $n > 0 ? ($tableW - $fixed) / $n : 0;
        if ($wComp < 5.5 && $n > 0) {
            $wComp = 5.5;
        }

        $fontHead = $n <= 18 ? 4.4 : ($n <= 24 ? 3.8 : 3.3);
        $fontCell = $n <= 18 ? 5.4 : ($n <= 24 ? 4.8 : 4.2);

        $this->SetFillColor(...self::COULEUR_BANNIERE);
        $this->SetTextColor(255, 255, 255);
        $this->SetFont('Arial', 'B', 4.5);
        $this->SetXY($m, $y);
        $this->Cell($wTrim, $hHeader, 'TRIMESTRE', 1, 0, 'C', true);

        foreach ($pedagogiques as $comp) {
            $xx = $this->GetX();
            $yy = $this->GetY();
            $this->SetFont('Arial', 'B', $fontHead);
            $this->MultiCell($wComp, 4.4, (string)$comp['libelle'], 1, 'C', true);
            $this->SetXY($xx + $wComp, $yy);
        }

        $this->SetFont('Arial', 'B', 4.0);
        $this->Cell($wTotal, $hHeader, 'TOTAL', 1, 0, 'C', true);
        $this->Cell($wActivites, $hHeader, 'NOMBRE D’ACTIVITÉS', 1, 0, 'C', true);
        $this->Cell($wMoyenne, $hHeader, 'MOYENNE', 1, 0, 'C', true);
        $this->Cell($wRang, $hHeader, 'RANG', 1, 0, 'C', true);
        $this->Cell($wNbEleves, $hHeader, 'NOMBRE D’ÉLÈVES', 1, 0, 'C', true);
        $this->Cell($wEduc, $hHeader, 'ÉDUCATRICE', 1, 0, 'C', true);
        $this->Cell($wDir, $hHeader, 'DIRECTEUR', 1, 0, 'C', true);
        $this->Cell($wParents, $hHeader, 'LUE PARENTS ☐', 1, 1, 'C', true);

        foreach (['1T', '2T', '3T'] as $t) {
            $this->SetTextColor(0, 0, 0);
            $this->SetXY($m, $y + $hHeader + (array_search($t, ['1T','2T','3T'], true) * $hRow));
            $this->SetFont('Arial', 'B', 5.0);
            $this->Cell($wTrim, $hRow, $t === '1T' ? '1er T' : ($t === '2T' ? '2e T' : '3e T'), 1, 0, 'C');

            foreach ($pedagogiques as $comp) {
                $code = $getCode($evalIndex, $t, (int)$comp['id_competence']);
                if (isset($couleurs[$code])) {
                    $this->SetFillColor(...$couleurs[$code]);
                    $this->SetTextColor(255, 255, 255);
                    $this->SetFont('Arial', 'B', $fontCell);
                    $this->Cell($wComp, $hRow, $code, 1, 0, 'C', true);
                } else {
                    $this->SetTextColor(0, 0, 0);
                    $this->SetFont('Arial', '', $fontCell);
                    $this->Cell($wComp, $hRow, '', 1, 0, 'C');
                }
            }

            $r = $resultIndex[$t] ?? [];
            $this->SetTextColor(0, 0, 0);
            $this->SetFont('Arial', '', $fontCell);
            $this->Cell($wTotal, $hRow, $texte($r['total'] ?? ''), 1, 0, 'C');
            $this->Cell($wActivites, $hRow, $texte($r['nombre_activites'] ?? ''), 1, 0, 'C');
            $moy = $r['moyenne'] ?? '';
            $this->Cell($wMoyenne, $hRow, is_numeric($moy) ? number_format((float)$moy, 2) : $texte($moy), 1, 0, 'C');
            $this->Cell($wRang, $hRow, $texte($r['rang'] ?? ''), 1, 0, 'C');
            $this->Cell($wNbEleves, $hRow, $texte($r['nombre_eleves'] ?? ''), 1, 0, 'C');

            $a = $appIndex[$t] ?? [];
            $this->Cell($wEduc, $hRow, $texte($a['educatrice'] ?? $a['maitre'] ?? ''), 1, 0, 'C');
            $this->Cell($wDir, $hRow, $texte($a['directeur'] ?? ''), 1, 0, 'C');
            $this->Cell($wParents, $hRow, $texte($a['parents'] ?? ''), 1, 1, 'C');
        }

        /* ============================================================
         * TABLEAU 2 — SUIVI PSYCHOLOGIQUE DE L’ENFANT
         * ============================================================ */
        $y2 = $y + $hHeader + (3 * $hRow) + 3;
        $nPsy = count($psychologiques);
        $wPsyTrim = 12;
        $wPsyRang = 12;
        $wPsyNb = 15;
        $wPsyEduc = 13;
        $wPsyDir = 13;
        $wPsyParents = 17;
        $fixedPsy = $wPsyTrim + $wPsyRang + $wPsyNb + $wPsyEduc + $wPsyDir + $wPsyParents;
        $wPsy = $nPsy > 0 ? ($tableW - $fixedPsy) / $nPsy : 0;
        if ($wPsy < 5.5 && $nPsy > 0) {
            $wPsy = 5.5;
        }

        $fontPsy = $nPsy <= 14 ? 4.3 : ($nPsy <= 20 ? 3.8 : 3.3);
        $hPsyTitle = 6;
        $hPsyHeader = 12;
        $hPsyRow = 5.8;

        if ($nPsy > 0) {
            $this->SetXY($m, $y2);
            $this->SetFillColor(255, 255, 255);
            $this->SetTextColor(0, 0, 0);
            $this->SetFont('Arial', 'B', 6.2);
            $this->Cell($tableW, $hPsyTitle, 'SUIVI PSYCHOLOGIQUE DE L’ENFANT', 1, 1, 'C');

            $this->SetFillColor(...self::COULEUR_BANNIERE);
            $this->SetTextColor(255, 255, 255);
            $this->SetXY($m, $y2 + $hPsyTitle);
            $this->SetFont('Arial', 'B', 4.3);
            $this->Cell($wPsyTrim, $hPsyHeader, 'TRIMESTRE', 1, 0, 'C', true);

            foreach ($psychologiques as $comp) {
                $xx = $this->GetX();
                $yy = $this->GetY();
                $this->SetFont('Arial', 'B', $fontPsy);
                $this->MultiCell($wPsy, 4.0, (string)$comp['libelle'], 1, 'C', true);
                $this->SetXY($xx + $wPsy, $yy);
            }

            $this->SetFont('Arial', 'B', 4.0);
            $this->Cell($wPsyRang, $hPsyHeader, 'RANG', 1, 0, 'C', true);
            $this->Cell($wPsyNb, $hPsyHeader, 'NOMBRE D’ÉLÈVES', 1, 0, 'C', true);
            $this->Cell($wPsyEduc, $hPsyHeader, 'ÉDUCATRICE', 1, 0, 'C', true);
            $this->Cell($wPsyDir, $hPsyHeader, 'DIRECTEUR', 1, 0, 'C', true);
            $this->Cell($wPsyParents, $hPsyHeader, 'LUE PARENTS ☐', 1, 1, 'C', true);

            foreach (['1T', '2T', '3T'] as $idx => $t) {
                $this->SetXY($m, $y2 + $hPsyTitle + $hPsyHeader + ($idx * $hPsyRow));
                $this->SetTextColor(0, 0, 0);
                $this->SetFont('Arial', 'B', 5.0);
                $this->Cell($wPsyTrim, $hPsyRow, $t === '1T' ? '1er T' : ($t === '2T' ? '2e T' : '3e T'), 1, 0, 'C');

                foreach ($psychologiques as $comp) {
                    $code = $getCode($evalIndex, $t, (int)$comp['id_competence']);
                    if (isset($couleurs[$code])) {
                        $this->SetFillColor(...$couleurs[$code]);
                        $this->SetTextColor(255, 255, 255);
                        $this->SetFont('Arial', 'B', $fontCell);
                        $this->Cell($wPsy, $hPsyRow, $code, 1, 0, 'C', true);
                    } else {
                        $this->SetTextColor(0, 0, 0);
                        $this->SetFont('Arial', '', $fontCell);
                        $this->Cell($wPsy, $hPsyRow, '', 1, 0, 'C');
                    }
                }

                $r = $resultIndex[$t] ?? [];
                $a = $appIndex[$t] ?? [];
                $this->SetTextColor(0, 0, 0);
                $this->SetFont('Arial', '', $fontCell);
                $this->Cell($wPsyRang, $hPsyRow, $texte($r['rang'] ?? ''), 1, 0, 'C');
                $this->Cell($wPsyNb, $hPsyRow, $texte($r['nombre_eleves'] ?? ''), 1, 0, 'C');
                $this->Cell($wPsyEduc, $hPsyRow, $texte($a['educatrice'] ?? $a['maitre'] ?? ''), 1, 0, 'C');
                $this->Cell($wPsyDir, $hPsyRow, $texte($a['directeur'] ?? ''), 1, 0, 'C');
                $this->Cell($wPsyParents, $hPsyRow, $texte($a['parents'] ?? ''), 1, 1, 'C');
            }
        }

        /* ============================================================
         * LÉGENDE ET NOTE
         * ============================================================ */
        $this->SetTextColor(0, 0, 0);
        $this->SetFont('Arial', '', 6.2);
        $this->SetXY($m, 189);
        $this->Cell(190, 4, 'Code : V = Vert = Très bon        J = Jaune = Bon        R = Rouge = En progrès', 0, 0, 'L');
        $this->Cell(91, 4, 'NB : Le passage en classe supérieure est facultatif.', 0, 1, 'R');

        if ($lieuDate !== '') {
            $this->SetFont('Arial', '', 6.0);
            $this->SetXY(195, 194);
            $this->Cell(90, 4, $lieuDate, 0, 1, 'R');
        }
        if ($signataire !== '') {
            $this->SetFont('Arial', 'B', 6.0);
            $this->SetX(195);
            $this->Cell(90, 4, $signataire, 0, 1, 'R');
        }
    }

    private function RotatedText(
        float $x,
        float $y,
        string $text,
        float $angle = 90
    ): void {
        $txt = $this->utf8ToLatin($text);

        $this->_out('q');

        $a = cos(deg2rad($angle));
        $b = sin(deg2rad($angle));
        $c = -sin(deg2rad($angle));
        $d = cos(deg2rad($angle));

        $this->_out(
            sprintf(
                '%.5F %.5F %.5F %.5F %.5F %.5F cm',
                $a,
                $b,
                $c,
                $d,
                $x,
                $y
            )
        );

        $this->SetFont('Arial', 'B', 7);

        $this->_out('BT');
        $this->_out(
            '(' .
            str_replace(
                ')',
                '\\)',
                str_replace('\\', '\\\\', $txt)
            ) .
            ') Tj'
        );
        $this->_out('ET');

        $this->_out('Q');
    }
}