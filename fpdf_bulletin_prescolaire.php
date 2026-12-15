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
     * Octobre
     * Novembre
     * Décembre
     * Janvier
     * Février
     * Mars
     * Avril
     * Mai
     * Examen de passage
     *
     * Colonnes :
     * Dictée /10
     * Questions /10
     * Calcul écrit /20
     * Calcul mental /10
     * Français /20
     * Écriture /10
     * Question de cours /20
     * Dessin /10
     * Lecture /10
     * Récitation /10
     * Total /150
     * Moyenne /10
     * Rang
     * Nombre d'élèves
     * ================================================================
     *
     * $matieres :
     * [
     *   ['id_matiere'=>1,'libelle'=>'Dictée','bareme'=>10],
     *   ...
     * ]
     *
     * $lignes :
     * [
     *   [
     *      'libelle_periode'=>'Oct.',
     *      'notes_matieres'=>[id_matiere=>note],
     *      'total'=>...,
     *      'moyenne_generale'=>...,
     *      'rang'=>...,
     *      'inscrits'=>...,
     *      'conduite'=>'...'
     *   ]
     * ]
     */
    public function ajouterBulletinPrimaireAnnuel(
        array $ecole,
        array $eleve,
        string $classeLabel,
        string $anneeLabel,
        array $matieres,
        array $lignes,
        string $lieuDate,
        string $signataire
    ): void {
        /*
         * MAQUETTE PRIMAIRE — A4 PAYSAGE
         * ------------------------------------------------------------
         * Les matières NE SONT PAS codées en dur :
         * - le nombre de colonnes dépend de $matieres ;
         * - le libellé de chaque colonne vient de la base ;
         * - le barème vient de $mat['bareme'] ou $mat['max'] ;
         * - les notes sont recherchées par id_matiere.
         */
        $this->AddPage('L');

        $pageW = 297;
        $pageH = 210;
        $marge = 7;
        $largeur = $pageW - (2 * $marge);

        $this->SetAutoPageBreak(false);
        $this->SetDrawColor(0, 0, 0);
        $this->SetTextColor(0, 0, 0);

        /* ============================================================
         * CADRE EXTÉRIEUR — double filet comme sur la maquette
         * ============================================================ */
        $this->SetLineWidth(0.45);
        $this->Rect(4.5, 4.5, 288, 201);
        $this->SetLineWidth(0.18);
        $this->Rect(6.5, 6.5, 284, 197);

        /* ============================================================
         * EN-TÊTE
         * ============================================================ */
        if ($this->cheminLogo && file_exists($this->cheminLogo)) {
            $this->Image($this->cheminLogo, 10, 10, 20, 20);
        }

        $this->SetTextColor(0, 0, 0);

        $this->SetFont('Times', 'B', 10);
        $this->SetXY(33, 9);
        $this->Cell(95, 4.5, strtoupper((string)($ecole['nom1'] ?? 'CENTRE SCOLAIRE')), 0, 1, 'L');

        $this->SetFont('Times', 'B', 13);
        $this->SetX(33);
        $this->Cell(95, 5.5, strtoupper((string)($ecole['nom2'] ?? 'HENRI ASNATH')), 0, 1, 'L');

        $this->SetFont('Arial', '', 7);
        $this->SetX(33);
        $this->Cell(110, 4, (string)($ecole['adresse'] ?? ''), 0, 1, 'L');
        $this->SetX(33);
        $this->Cell(110, 4, (string)($ecole['tel'] ?? ''), 0, 1, 'L');

        $this->SetFont('Arial', 'B', 9);
        $this->SetXY(205, 9);
        $this->Cell(80, 4.5, 'RÉPUBLIQUE DU CONGO', 0, 1, 'R');
        $this->SetX(205);
        $this->Cell(80, 4.5, 'Unité-Travail-Progrès', 0, 1, 'R');

        $this->SetFont('Arial', 'B', 13);
        $this->SetXY(65, 9);
        $this->Cell(170, 7, 'COMPOSITIONS MENSUELLES', 0, 1, 'C');

        $this->SetFont('Arial', '', 7);
        $this->SetXY(65, 16);
        $this->Cell(170, 4, 'BULLETIN DE NOTES — PRIMAIRE', 0, 1, 'C');

        $this->SetLineWidth(0.25);
        $this->Line($marge, 24, $pageW - $marge, 24);

        /* ============================================================
         * INFORMATIONS ÉLÈVE — présentation proche de la photo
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

        $this->SetFont('Arial', 'B', 7.5);
        $this->SetXY($marge, 26);
        $this->Cell(31, 5, 'NOM(S) ET PRÉNOM(S)', 0, 0, 'L');
        $this->SetFont('Arial', '', 7.5);
        $this->Cell(82, 5, $nomComplet, 0, 0, 'L');

        $this->SetFont('Arial', 'B', 7.5);
        $this->Cell(13, 5, 'NÉ(E)', 0, 0, 'L');
        $this->SetFont('Arial', '', 7.5);
        $this->Cell(31, 5, $dateNaiss, 0, 0, 'L');

        $this->SetFont('Arial', 'B', 7.5);
        $this->Cell(17, 5, 'COURS', 0, 0, 'L');
        $this->SetFont('Arial', '', 7.5);
        $this->Cell(35, 5, $classeLabel, 0, 0, 'L');

        $this->SetFont('Arial', 'B', 7.5);
        $this->Cell(14, 5, 'ANNÉE', 0, 0, 'L');
        $this->SetFont('Arial', '', 7.5);
        $this->Cell(34, 5, $anneeLabel, 0, 1, 'L');

        $this->SetLineWidth(0.25);
        $this->Line($marge, 32, $pageW - $marge, 32);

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
         * Il ne modifie jamais le libellé stocké en base.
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

            // Deux lignes maximum pour les noms libres de la base.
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
        $y = 34;

        $colMois = 25;
        $colTotal = 14;
        $colMoy = 14;
        $colRang = 13;
        $colIns = 15;
        $colonnesFixes = $colMois + $colTotal + $colMoy + $colRang + $colIns;

        $nbMatieres = count($matieresFinales);
        $espaceMatieres = $largeur - $colonnesFixes;
        $colMatiere = $nbMatieres > 0 ? $espaceMatieres / $nbMatieres : $espaceMatieres;

        // Taille adaptée automatiquement au nombre de matières.
        if ($nbMatieres <= 8) {
            $fontEntete = 6.4;
            $fontNote = 6.2;
        } elseif ($nbMatieres <= 12) {
            $fontEntete = 5.7;
            $fontNote = 5.8;
        } elseif ($nbMatieres <= 18) {
            $fontEntete = 5.0;
            $fontNote = 5.2;
        } else {
            $fontEntete = 4.2;
            $fontNote = 4.6;
        }

        $h1 = 9;
        $h2 = 6;
        $hRow = 6.5;

        $this->SetXY($marge, $y);
        $this->SetFillColor(230, 230, 230);
        $this->SetTextColor(0, 0, 0);
        $this->SetFont('Arial', 'B', 6.2);

        $this->Cell($colMois, $h1 + $h2, 'MOIS', 1, 0, 'C', true);

        foreach ($matieresFinales as $mat) {
            $lib = $libelleAffichage((string)$mat['libelle']);
            $x = $this->GetX();
            $yHeader = $this->GetY();

            $this->SetFont('Arial', 'B', $fontEntete);
            $this->MultiCell($colMatiere, $h1 / 2, $lib, 1, 'C', true);
            $this->SetXY($x + $colMatiere, $yHeader);
        }

        $this->SetFont('Arial', 'B', 5.8);
        $this->Cell($colTotal, $h1 + $h2, 'TOTAL', 1, 0, 'C', true);
        $this->Cell($colMoy, $h1 + $h2, 'MOY.', 1, 0, 'C', true);
        $this->Cell($colRang, $h1 + $h2, 'RANG', 1, 0, 'C', true);
        $this->Cell($colIns, $h1 + $h2, 'NB\nÉLÈVES', 1, 1, 'C', true);

        /* Barèmes dynamiques */
        $this->SetXY($marge + $colMois, $y + $h1);
        $this->SetFont('Arial', 'B', max(4.0, $fontEntete - 0.2));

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
         * PÉRIODES — conservées conformément à la maquette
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

        $lignesIndex = [];
        foreach ($lignes as $ligne) {
            if (!is_array($ligne)) {
                continue;
            }
            $cle = $normaliser($ligne['libelle_periode'] ?? '');
            if ($cle !== '') {
                $lignesIndex[$cle] = $ligne;
            }
        }

        $this->SetTextColor(0, 0, 0);
        $this->SetFont('Arial', '', $fontNote);

        foreach ($periodesParDefaut as $periode) {
            $cle = $normaliser($periode);
            $ligne = $lignesIndex[$cle] ?? null;

            if ($ligne === null) {
                foreach ($lignesIndex as $k => $v) {
                    if (str_contains($k, $cle) || str_contains($cle, $k)) {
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

            $this->SetXY($marge, $y);
            $this->Cell($colMois, $hRow, $periode, 1, 0, 'L');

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
                    'C'
                );
            }

            $total = $ligne['total'] ?? null;
            $moy = $ligne['moyenne_generale'] ?? null;
            $rang = $ligne['rang'] ?? null;
            $inscrits = $ligne['inscrits'] ?? '';

            $this->Cell(
                $colTotal,
                $hRow,
                ($total !== null && $total !== '') ? number_format((float)$total, 1) : '',
                1,
                0,
                'C'
            );
            $this->Cell(
                $colMoy,
                $hRow,
                ($moy !== null && $moy !== '') ? number_format((float)$moy, 2) : '',
                1,
                0,
                'C'
            );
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
         * APPRÉCIATIONS — structure identique à la maquette
         * ============================================================ */
        $y += 2;

        $colMoisApp = 31;
        $colApp = ($largeur - $colMoisApp) / 4;
        $hAppHeader = 6;
        $hAppRow = 5.1;

        $this->SetXY($marge, $y);
        $this->SetFillColor(230, 230, 230);
        $this->SetTextColor(0, 0, 0);
        $this->SetFont('Arial', 'B', 6);

        $this->Cell($largeur, $hAppHeader, 'APPRÉCIATIONS', 1, 1, 'C', true);

        $this->SetXY($marge, $y + $hAppHeader);
        $this->Cell($colMoisApp, $hAppHeader, 'MOIS', 1, 0, 'C', true);
        $this->Cell($colApp, $hAppHeader, 'CONDUITE', 1, 0, 'C', true);
        $this->Cell($colApp, $hAppHeader, 'MAÎTRE', 1, 0, 'C', true);
        $this->Cell($colApp, $hAppHeader, 'DIRECTEUR', 1, 0, 'C', true);
        $this->Cell($colApp, $hAppHeader, 'SIGNATURE DES PARENTS', 1, 1, 'C', true);

        $y += $hAppHeader * 2;
        $this->SetFont('Arial', '', 5.8);

        foreach ($periodesParDefaut as $periode) {
            $cle = $normaliser($periode);
            $ligne = $lignesIndex[$cle] ?? [];

            if (!$ligne) {
                foreach ($lignesIndex as $k => $v) {
                    if (str_contains($k, $cle) || str_contains($cle, $k)) {
                        $ligne = $v;
                        break;
                    }
                }
            }

            $conduite = (string)($ligne['conduite'] ?? '');

            $this->SetXY($marge, $y);
            $this->Cell($colMoisApp, $hAppRow, $periode, 1, 0, 'L');
            $this->Cell($colApp, $hAppRow, $conduite, 1, 0, 'C');
            $this->Cell($colApp, $hAppRow, '', 1, 0, 'C');
            $this->Cell($colApp, $hAppRow, '', 1, 0, 'C');
            $this->Cell($colApp, $hAppRow, '', 1, 1, 'C');

            $y += $hAppRow;
        }

        /* ============================================================
         * NOTE AUX PARENTS + SIGNATURE
         * ============================================================ */
        $this->SetFont('Arial', 'I', 6.3);
        $this->SetXY($marge, 184);
        $this->MultiCell(
            190,
            3.2,
            'Aux Parents : Votre enfant doit vous présenter ce bulletin de notes à signer chaque mois. ' .
            'En cas de non présentation, veuillez-vous rapprocher de la direction. ' .
            'Le total étant calculé selon les barèmes des matières de la classe, un bon élève doit au moins avoir la moyenne.',
            0,
            'L'
        );

        $this->SetFont('Arial', '', 6.5);
        $this->SetXY(205, 184);
        $this->Cell(80, 4, $lieuDate, 0, 1, 'R');

        $this->SetFont('Arial', 'B', 6.5);
        $this->SetX(205);
        $this->Cell(80, 4, 'La Directrice Générale', 0, 1, 'R');

        $this->SetXY(205, 194);
        $this->Cell(80, 4, $signataire, 0, 1, 'R');
    }

    /**
     * Bulletin commun CRÈCHE / PRÉSCOLAIRE.
     *
     * La maquette est basée sur le bulletin fourni :
     * - A4 paysage ;
     * - compétences dynamiques provenant de la table competences ;
     * - 3 lignes d'évaluation par période (1T, 2T, 3T) ;
     * - indicateurs Total / Nombre d'activités / Moyenne / Rang / Nombre d'élèves ;
     * - bloc de suivi psychologique ;
     * - appréciations et signatures.
     *
     * $competences :
     * [
     *   ['id_competence'=>1,'libelle'=>'Motricité','groupe'=>'competences'],
     *   ['id_competence'=>2,'libelle'=>'Civique','groupe'=>'competences'],
     *   ['id_competence'=>3,'libelle'=>'Motivation','groupe'=>'psychologique'],
     *   ...
     * ]
     *
     * $evaluations : [
     *   '1T' => [id_competence => 'V|J|R'],
     *   '2T' => [id_competence => 'V|J|R'],
     *   '3T' => [id_competence => 'V|J|R']
     * ]
     *
     * $resultats : [
     *   '1T'=>['total'=>..., 'nombre_activites'=>..., 'moyenne'=>..., 'rang'=>..., 'nombre_eleves'=>...],
     *   ...
     * ]
     *
     * $appreciations : [
     *   '1T'=>['educatrice'=>'','directeur'=>'','parents'=>''], ...
     * ]
     */
    /**
     * Bulletin commun CRÈCHE / PRÉSCOLAIRE.
     *
     * La maquette est celle du bulletin trimestriel papier :
     * les compétences sont des COLONNES dynamiques et les 1T/2T/3T
     * sont les lignes. Aucune compétence n'est codée en dur.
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

        $W = 297.0;
        $H = 210.0;
        $m = 6.5;
        $innerW = $W - 2 * $m;

        // Cadre double.
        $this->SetLineWidth(0.45);
        $this->Rect(4.5, 4.5, 288, 201);
        $this->SetLineWidth(0.18);
        $this->Rect(6.5, 6.5, 284, 197);

        // ----------------------------------------------------------------
        // EN-TÊTE
        // ----------------------------------------------------------------
        if ($this->cheminLogo && file_exists($this->cheminLogo)) {
            $this->Image($this->cheminLogo, 10, 9, 20, 20);
        }

        $this->SetFont('Times', '', 10);
        $this->SetXY(32, 9);
        $this->Cell(80, 5, $ecole['nom1'] ?? 'CENTRE SCOLAIRE', 0, 1, 'L');

        $this->SetFont('Times', 'B', 13);
        $this->SetX(32);
        $this->Cell(90, 6, $ecole['nom2'] ?? 'HENRI ASNATH', 0, 1, 'L');

        $this->SetFont('Arial', '', 6);
        $this->SetX(32);
        $this->Cell(90, 4, 'Direction des études', 0, 1, 'L');

        $this->SetFont('Arial', 'B', 6.3);
        $this->SetXY(190, 8);
        $this->Cell(96, 4, 'République du Congo', 0, 1, 'R');
        $this->SetX(190);
        $this->Cell(96, 4, 'Unité-Travail-Progrès', 0, 1, 'R');

        $this->SetFont('Times', 'B', 10.5);
        $this->SetXY(104, 9);
        $this->Cell(88, 5, 'COMPOSITIONS TRIMESTRIELLES', 0, 1, 'C');

        $this->SetFont('Arial', 'B', 6);
        $this->SetXY(104, 15);
        $this->Cell(88, 4, 'Crèche-Garderie-Préscolaire-Primaire-Collège', 0, 1, 'C');

        $this->SetFont('Arial', '', 5.7);
        $this->SetX(104);
        $this->Cell(88, 4, $ecole['adresse'] ?? "Avenue de l'ORSTOM n°07, Château d'eau", 0, 1, 'C');
        $this->SetX(104);
        $this->Cell(88, 4, $ecole['tel'] ?? 'Tel : 06 884 14 30', 0, 1, 'C');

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

        // Ligne signalétique compacte.
        $this->SetFont('Arial', 'B', 6.1);
        $this->SetXY($m, 25);
        $this->Cell(32, 4, 'Nom(s) et Prénom(s) :', 0, 0, 'L');
        $this->SetFont('Arial', '', 6.1);
        $this->Cell(66, 4, $nomComplet, 0, 0, 'L');
        $this->SetFont('Arial', 'B', 6.1);
        $this->Cell(17, 4, 'Né(e) le :', 0, 0, 'L');
        $this->SetFont('Arial', '', 6.1);
        $this->Cell(29, 4, $dateNaiss, 0, 0, 'L');
        $this->SetFont('Arial', 'B', 6.1);
        $this->Cell(13, 4, 'Cours :', 0, 0, 'L');
        $this->SetFont('Arial', '', 6.1);
        $this->Cell(47, 4, $classeLabel, 0, 0, 'L');
        $this->SetFont('Arial', 'B', 6.1);
        $this->Cell(13, 4, 'Année :', 0, 0, 'L');
        $this->SetFont('Arial', '', 6.1);
        $this->Cell(30, 4, $anneeLabel, 0, 1, 'L');

        // ----------------------------------------------------------------
        // NORMALISATION DES DONNÉES
        // ----------------------------------------------------------------
        $normaliserPeriode = static function ($p): string {
            $p = strtoupper(trim((string)$p));
            $p = strtr($p, [
                'É'=>'E','È'=>'E','Ê'=>'E','Ë'=>'E',
                'À'=>'A','Â'=>'A','Î'=>'I','Ï'=>'I',
                'Ô'=>'O','Ù'=>'U','Û'=>'U'
            ]);

            if (in_array($p, ['1','1T','T1','1ER','1ER TRIMESTRE','PREMIER'], true)) return '1T';
            if (in_array($p, ['2','2T','T2','2E','2E TRIMESTRE','DEUXIEME'], true)) return '2T';
            if (in_array($p, ['3','3T','T3','3E','3E TRIMESTRE','TROISIEME'], true)) return '3T';
            return $p;
        };

        $trimestres = ['1T', '2T', '3T'];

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

        // Les catégories restent dynamiques.
        $groupes = ['competences' => [], 'psychologique' => []];

        foreach ($competences as $comp) {
            if (!is_array($comp) || !isset($comp['id_competence'])) continue;

            $lib = trim((string)($comp['libelle'] ?? ''));
            if ($lib === '') continue;

            $groupe = strtolower(trim((string)(
                $comp['groupe'] ?? $comp['categorie'] ?? $comp['type'] ?? 'competences'
            )));

            if (str_contains($groupe, 'psych')) {
                $groupes['psychologique'][] = $comp;
            } else {
                $groupes['competences'][] = $comp;
            }
        }

        // Si la base n'a pas encore de catégorie psychologique, on répartit
        // les compétences en conservant leur ordre. Le comportement normal
        // reste celui de la colonne "groupe"/"categorie" de la base.
        if (empty($groupes['psychologique']) && count($groupes['competences']) > 0) {
            // Ne pas inventer une catégorie : la zone psychologique restera vide.
        }

        $couleurs = [
            'V' => self::COULEUR_V,
            'J' => self::COULEUR_J,
            'R' => self::COULEUR_R
        ];

        $labels = [
            'V' => 'Très bon',
            'J' => 'Bon',
            'R' => 'En progrès'
        ];

        $getEval = static function (array $index, string $periode, int $idc) {
            $v = $index[$periode][$idc] ?? $index[$periode][(string)$idc] ?? '';

            if (is_array($v)) {
                $v = $v['niveau']
                    ?? $v['code']
                    ?? $v['evaluation']
                    ?? $v['valeur']
                    ?? '';
            }

            return strtoupper(trim((string)$v));
        };

        $fmt = static function ($v, int $dec = 0): string {
            if ($v === null || $v === '') return '';
            return is_numeric($v) ? number_format((float)$v, $dec) : (string)$v;
        };

        /**
         * Grille de la maquette.
         *
         * Les compétences sont des COLONNES :
         * TRIMESTRE | Comp1 | Comp2 | ... | TOTAL | NB ACTIVITÉS |
         * MOYENNE | RANG | NB ÉLÈVES | appréciations...
         */
        $dessinerGrille = function (
            float $x,
            float $y,
            float $w,
            array $liste,
            bool $avecAppreciations = true,
            string $titreLateral = ''
        ) use (
            $trimestres,
            $evalIndex,
            $resultIndex,
            $appIndex,
            $couleurs,
            $labels,
            $getEval,
            $fmt
        ): float {
            $nb = count($liste);

            // Bloc appréciations à droite.
            $colEduc = $avecAppreciations ? 13 : 0;
            $colDir = $avecAppreciations ? 13 : 0;
            $colParents = $avecAppreciations ? 17 : 0;

            // Résultats.
            $colTrim = 12;
            $colTotal = 13;
            $colActivites = 16;
            $colMoy = 13;
            $colRang = 12;
            $colNb = 15;

            $fixes = $colTrim + $colTotal + $colActivites + $colMoy
                   + $colRang + $colNb + $colEduc + $colDir + $colParents;

            $colComp = $nb > 0
                ? max(5.2, ($w - $fixes) / $nb)
                : 8;

            // Réduire légèrement les colonnes fixes si beaucoup de compétences.
            if ($nb > 20) {
                $colTotal = 11;
                $colActivites = 13;
                $colMoy = 11;
                $colRang = 10;
                $colNb = 12;
                $fixes = $colTrim + $colTotal + $colActivites + $colMoy
                       + $colRang + $colNb + $colEduc + $colDir + $colParents;
                $colComp = $nb > 0 ? max(4.5, ($w - $fixes) / $nb) : 7;
            }

            if ($nb <= 10) {
                $fontComp = 5.0;
                $fontCell = 5.8;
            } elseif ($nb <= 16) {
                $fontComp = 4.4;
                $fontCell = 5.2;
            } elseif ($nb <= 22) {
                $fontComp = 3.9;
                $fontCell = 4.7;
            } else {
                $fontComp = 3.4;
                $fontCell = 4.2;
            }

            $hHead = 13;
            $hRow = 5.8;

            // Bandeau latéral pour la deuxième partie.
            if ($titreLateral !== '') {
                $this->SetFont('Arial', 'B', 5.2);
                $this->SetXY($x, $y);
                $this->Cell(12, $hHead + ($hRow * 3), $titreLateral, 1, 0, 'C');
                $x += 12;
                $w -= 12;
            }

            // Recalcul de la largeur des compétences après le bandeau.
            $fixesSansComp = $colTrim + $colTotal + $colActivites + $colMoy
                           + $colRang + $colNb + $colEduc + $colDir + $colParents;
            $colComp = $nb > 0 ? max(4.2, ($w - $fixesSansComp) / $nb) : 7;

            $this->SetFillColor(255, 255, 255);
            $this->SetTextColor(0, 0, 0);
            $this->SetXY($x, $y);

            // Colonne trimestre.
            $this->SetFont('Arial', 'B', 5.1);
            $this->Cell($colTrim, $hHead, 'TRIMESTRE', 1, 0, 'C');

            // Compétences dynamiques.
            foreach ($liste as $comp) {
                $lib = trim((string)($comp['libelle'] ?? ''));

                $xx = $this->GetX();
                $yy = $this->GetY();

                $this->SetFont('Arial', 'B', $fontComp);
                $this->MultiCell($colComp, 4.8, $lib, 1, 'C', false);
                $this->SetXY($xx + $colComp, $yy);
            }

            // Résultats.
            $this->SetFont('Arial', 'B', 4.7);
            $this->Cell($colTotal, $hHead, 'TOTAL', 1, 0, 'C');
            $this->Cell($colActivites, $hHead, 'NOMBRE D’ACTIVITÉS', 1, 0, 'C');
            $this->Cell($colMoy, $hHead, 'MOYENNE', 1, 0, 'C');
            $this->Cell($colRang, $hHead, 'RANG', 1, 0, 'C');
            $this->Cell($colNb, $hHead, 'NOMBRE D’ÉLÈVES', 1, 0, 'C');

            // Appréciations : en-tête vertical compact.
            if ($avecAppreciations) {
                $this->Cell($colEduc, $hHead, 'ÉDUCATRICE', 1, 0, 'C');
                $this->Cell($colDir, $hHead, 'DIRECTEUR', 1, 0, 'C');
                $this->Cell($colParents, $hHead, 'SIGNATURE DES PARENTS', 1, 1, 'C');
            } else {
                $this->Cell(0, 0, '', 0, 1);
            }

            $y += $hHead;

            // Trois lignes trimestrielles.
            foreach ($trimestres as $t) {
                $this->SetXY($x, $y);
                $this->SetFont('Arial', 'B', 5.2);
                $this->Cell($colTrim, $hRow, $t, 1, 0, 'C');

                foreach ($liste as $comp) {
                    $idc = (int)$comp['id_competence'];
                    $code = $getEval($evalIndex, $t, $idc);

                    if (isset($couleurs[$code])) {
                        $this->SetFillColor(...$couleurs[$code]);
                        $this->SetTextColor(255, 255, 255);
                        $this->SetFont('Arial', 'B', $fontCell);
                        $this->Cell($colComp, $hRow, $code, 1, 0, 'C', true);
                        $this->SetTextColor(0, 0, 0);
                    } else {
                        $this->SetFillColor(255, 255, 255);
                        $this->SetFont('Arial', '', $fontCell);
                        $this->Cell($colComp, $hRow, $code, 1, 0, 'C');
                    }
                }

                $r = $resultIndex[$t] ?? [];

                $total = $r['total'] ?? $r['total_general'] ?? '';
                $activites = $r['nombre_activites']
                    ?? $r['nb_activites']
                    ?? '';
                $moyenne = $r['moyenne']
                    ?? $r['moyenne_generale']
                    ?? '';
                $rang = $r['rang'] ?? '';
                $nbEleves = $r['nombre_eleves']
                    ?? $r['nb_eleves']
                    ?? $r['inscrits']
                    ?? '';

                $this->SetFont('Arial', '', $fontCell);
                $this->Cell($colTotal, $hRow, $fmt($total), 1, 0, 'C');
                $this->Cell($colActivites, $hRow, $fmt($activites), 1, 0, 'C');
                $this->Cell($colMoy, $hRow, $fmt($moyenne, 2), 1, 0, 'C');
                $this->Cell($colRang, $hRow, (string)$rang, 1, 0, 'C');
                $this->Cell($colNb, $hRow, (string)$nbEleves, 1, 0, 'C');

                if ($avecAppreciations) {
                    $a = $appIndex[$t] ?? [];
                    $this->Cell(
                        $colEduc,
                        $hRow,
                        (string)($a['educatrice'] ?? $a['maitre'] ?? ''),
                        1,
                        0,
                        'C'
                    );
                    $this->Cell(
                        $colDir,
                        $hRow,
                        (string)($a['directeur'] ?? ''),
                        1,
                        0,
                        'C'
                    );
                    $this->Cell(
                        $colParents,
                        $hRow,
                        (string)($a['parents'] ?? ''),
                        1,
                        1,
                        'C'
                    );
                } else {
                    $this->Cell(0, 0, '', 0, 1);
                }

                $y += $hRow;
            }

            return $y;
        };

        // ----------------------------------------------------------------
        // TABLEAU 1 : COMPÉTENCES
        // ----------------------------------------------------------------
        $yTop = 31.5;

        $y1 = $dessinerGrille(
            $m,
            $yTop,
            $innerW,
            $groupes['competences'],
            true,
            ''
        );

        // ----------------------------------------------------------------
        // TABLEAU 2 : SUIVI PSYCHOLOGIQUE
        // ----------------------------------------------------------------
        $y2 = $y1 + 1.5;

        if (!empty($groupes['psychologique'])) {
            $y2 = $dessinerGrille(
                $m,
                $y2,
                $innerW,
                $groupes['psychologique'],
                true,
                'SUIVI PSYCHOLOGIQUE DE L’ENFANT'
            );
        } else {
            // Zone vide de même nature que la maquette si la table
            // competences ne possède pas encore de catégorie psychologique.
            $this->SetFont('Arial', 'B', 5.2);
            $this->SetXY($m, $y2);
            $this->Cell(
                $innerW,
                4.5,
                'SUIVI PSYCHOLOGIQUE DE L’ENFANT',
                1,
                1,
                'C'
            );

            $y2 += 4.5;

            $this->SetFont('Arial', 'B', 5.1);
            $this->SetXY($m, $y2);
            $this->Cell(12, 17.4, 'TRIMESTRE', 1, 0, 'C');
            $this->Cell(70, 17.4, 'Observation', 1, 0, 'C');
            $this->Cell(18, 17.4, 'RANG', 1, 0, 'C');
            $this->Cell(22, 17.4, 'NOMBRE D’ÉLÈVES', 1, 0, 'C');
            $this->Cell(
                $innerW - 122,
                17.4,
                'Appréciation',
                1,
                1,
                'C'
            );

            $y2 += 17.4;

            foreach ($trimestres as $t) {
                $r = $resultIndex[$t] ?? [];
                $this->SetXY($m, $y2);
                $this->SetFont('Arial', '', 5.1);
                $this->Cell(12, 5.8, $t, 1, 0, 'C');
                $this->Cell(70, 5.8, '', 1, 0, 'L');
                $this->Cell(18, 5.8, (string)($r['rang'] ?? ''), 1, 0, 'C');
                $this->Cell(22, 5.8, (string)($r['nombre_eleves'] ?? $r['nb_eleves'] ?? ''), 1, 0, 'C');
                $this->Cell($innerW - 122, 5.8, '', 1, 1, 'C');
                $y2 += 5.8;
            }
        }

        // ----------------------------------------------------------------
        // LÉGENDE ET NOTE
        // ----------------------------------------------------------------
        $this->SetFont('Arial', '', 5.8);
        $this->SetXY($m, 184.5);
        $this->Cell(
            145,
            4,
            'Code : V = Vert = Très bon     J = Jaune = Bon     R = Rouge = En progrès',
            0,
            0,
            'L'
        );

        $this->Cell(
            138,
            4,
            'NB : Le passage en classe supérieure est facultatif.',
            0,
            1,
            'R'
        );

        // ----------------------------------------------------------------
        // DATE / SIGNATURE
        // ----------------------------------------------------------------
        $this->SetFont('Arial', '', 5.8);
        $this->SetXY(205, 193.5);
        $this->Cell(80, 3.5, $lieuDate, 0, 1, 'R');

        $this->SetFont('Arial', 'B', 5.8);
        $this->SetX(205);
        $this->Cell(80, 3.5, $signataire, 0, 1, 'R');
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
