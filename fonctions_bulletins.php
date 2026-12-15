<?php
/**
 * bulletins_fonctions.php
 *
 * Logique métier de génération des bulletins (calcul des moyennes, rangs,
 * mentions, statistiques de classe) et persistance dans les tables
 * `bulletins` / `bulletin_matiere` — plus, désormais, la génération des
 * bulletins de compétences (crèche/préscolaire) dans `bulletin_competence`.
 *
 * CHANGEMENTS PAR RAPPORT À LA VERSION PRÉCÉDENTE :
 *  - La branche 'annuel' de genererBulletinsClasse() prenait auparavant
 *    les dates globales de l'année scolaire (annees_scolaires.date_debut/
 *    date_fin), ce qui agrégeait TOUTES les évaluations de l'année.
 *    Corrigé : elle résout maintenant la vraie ligne `periodes` de type
 *    'annuel' (comme le fait déjà mensuel/trimestriel), donc un bulletin
 *    annuel ne prend en compte QUE les évaluations de cette période
 *    annuelle — décision actée avec Betty pour le bulletin unique du
 *    primaire.
 *  - Nouvelle fonction genererBulletinsCompetencesClasse() : même
 *    principe que genererBulletinsClasse(), mais pour crèche/préscolaire
 *    (grille de compétences V/J/R au lieu de moyennes/rangs). Règle
 *    actée : pour chaque compétence, on garde la DERNIÈRE évaluation de
 *    l'année (pas de moyenne, pas d'historique).
 *  - Nouvelle fonction detecterCycleClasse() : détecte le cycle
 *    (CRECHE/PRESCOLAIRE/PRIMAIRE/COLLEGE/LYCEE) d'une classe via
 *    niveaux.libelle, pour que generation_bulletins.php sache quelle
 *    fonction appeler.
 *
 * Hypothèses inchangées / à confirmer avec Betty si besoin :
 *  - "Conduite" est saisie manuellement (texte libre) via l'écran de
 *    visualisation, puis stockée dans bulletins.conduite.
 *  - "Total/400" : libellé fixe repris de la maquette papier.
 *  - La moyenne par matière est la moyenne des notes des évaluations
 *    VALIDÉES de cette matière/classe, ramenées sur 20, sur la période
 *    demandée (bornes date_evaluation).
 *  - Rang "compétition" (ex-æquo = même rang, rang suivant sauté).
 */

// ------------------------------------------------------------------
// Détection du cycle d'une classe (nouveau)
// ------------------------------------------------------------------

/**
 * Détecte le cycle à partir du LIBELLÉ de niveau lui-même (pas d'accès DB).
 * Fonction pure, réutilisable partout où on a déjà le libellé sous la main
 * (ex: generation_bulletins.php construit sa liste de classes avec une
 * jointure niveaux — pas besoin de refaire un aller-retour DB).
 *
 * IMPORTANT : niveaux.libelle contient le nom de la CLASSE précise
 * (CP, CE1, CE2, CM1, CM2 ; Petite/Moyenne/Grande section ; 6ème...3ème ;
 * Seconde, 1ère X, Terminale X), PAS le nom du cycle lui-même. Chercher
 * littéralement "primaire"/"college"/"lycee" ne fonctionne donc pas — il
 * faut matcher sur les vrais libellés de classe.
 *
 * @throws Exception si le cycle n'est pas reconnu
 */
function detecterCycleParLibelleNiveau(string $libelle): string
{
    $l = strtolower(strtr($libelle, [
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'à' => 'a', 'ô' => 'o', 'î' => 'i', "'" => ''
    ]));

    // Crèche : niveau "Crèche" tel quel (pas subdivisé par section)
    if (str_contains($l, 'creche')) {
        return 'CRECHE';
    }

    // Préscolaire : sections Petite / Moyenne / Grande
    if (str_contains($l, 'petite') || str_contains($l, 'moyenne') || str_contains($l, 'grande') || str_contains($l, 'prescolaire')) {
        return 'PRESCOLAIRE';
    }

    // Primaire : CP, CE1, CE2, CM1, CM2, et variantes avec chiffre (CP1, CE2, CM1 ...)
    if (
        preg_match('/\b(cp\d*|ce[12]|cm[12])\b/i', $l) ||
        preg_match('/\b(cp|ce1|ce2|cm1|cm2)\b/i', $l) ||
        str_contains($l, 'primaire')
    ) {
        return 'PRIMAIRE';
    }

    // Collège : 6ème, 5ème, 4ème, 3ème
    if (preg_match('/\b(6eme|5eme|4eme|3eme)\b/', $l) || str_contains($l, 'college')) {
        return 'COLLEGE';
    }

    // Lycée : Seconde, 1ère [série], Terminale [série]
    if (str_contains($l, 'seconde') || str_contains($l, '1ere') || str_contains($l, 'terminale') || str_contains($l, 'lycee')) {
        return 'LYCEE';
    }

    throw new Exception("Cycle non reconnu pour le niveau « $libelle ».");
}

/**
 * Détecte le cycle d'une classe via niveaux.libelle (accès DB).
 * Retourne 'CRECHE' | 'PRESCOLAIRE' | 'PRIMAIRE' | 'COLLEGE' | 'LYCEE'.
 * @throws Exception si la classe est introuvable ou le cycle non reconnu
 */
function detecterCycleClasse(PDO $pdo, int $id_classe): string
{
    $stmt = $pdo->prepare("
        SELECT n.libelle
        FROM classes c
        JOIN niveaux n ON n.id_niveau = c.id_niveau
        WHERE c.id_classe = ?
    ");
    $stmt->execute([$id_classe]);
    $libelle = $stmt->fetchColumn();

    if ($libelle === false) {
        throw new Exception("Classe introuvable (id_classe=$id_classe).");
    }

    return detecterCycleParLibelleNiveau($libelle);
}

/** Fréquence "officielle" par cycle — le bulletin envoyé par défaut aux parents. */
const FREQUENCE_PAR_CYCLE = [
    'CRECHE'      => 'annuel',
    'PRESCOLAIRE' => 'annuel',
    'PRIMAIRE'    => 'annuel',
    'COLLEGE'     => 'mensuel',
    'LYCEE'       => 'trimestriel',
];

/**
 * Fréquences de génération disponibles par cycle. Crèche/Préscolaire/Primaire
 * n'ont qu'un bulletin annuel unique (pas de choix). Collège et Lycée ont
 * aussi des évaluations trimestrielles et annuelles en plus des mensuelles —
 * la direction peut donc générer un bulletin à n'importe laquelle des trois
 * fréquences selon le besoin, ce n'est pas figé à la fréquence "officielle"
 * ci-dessus.
 */
const FREQUENCES_DISPONIBLES_PAR_CYCLE = [
    'CRECHE'      => ['annuel'],
    'PRESCOLAIRE' => ['annuel'],
    'PRIMAIRE'    => ['mensuel', 'annuel'], // compositions mensuelles (Oct.-Mai) + examen de passage (annuel)
    'COLLEGE'     => ['mensuel', 'trimestriel', 'annuel'],
    'LYCEE'       => ['mensuel', 'trimestriel', 'annuel'],
];

/** Format de bulletin par cycle : 'notes' ou 'competences'. */
const FORMAT_PAR_CYCLE = [
    'CRECHE'      => 'competences',
    'PRESCOLAIRE' => 'competences',
    'PRIMAIRE'    => 'notes',
    'COLLEGE'     => 'notes',
    'LYCEE'       => 'notes',
];

// ------------------------------------------------------------------
// Accusé de lecture — créé/mis à jour automatiquement à chaque génération
// ------------------------------------------------------------------

/**
 * HYPOTHÈSE confirmée par Betty : table de liaison élève <-> parent
 * nommée `eleves_parents(id_eleve, id_parent)`. Si le nom réel diffère,
 * seule cette fonction est à modifier.
 */
function getParentsDeEleve(PDO $pdo, int $idEleve): array
{
    $stmt = $pdo->prepare("SELECT id_parent FROM eleves_parents WHERE id_eleve = :id_eleve");
    $stmt->execute(['id_eleve' => $idEleve]);
    return $stmt->fetchAll(PDO::FETCH_COLUMN, 0);
}

/**
 * Crée (si absente) une ligne bulletin_lecture par parent de l'élève.
 * N'écrase jamais une confirmation déjà donnée par un parent : si la
 * ligne existe déjà, on ne fait rien (le renvoi/la lecture déjà actés
 * pour une période donnée ne doivent pas être réinitialisés par une
 * régénération du même bulletin).
 */
function creerAccuseLecture(PDO $pdo, int $idBulletin, int $idEleve, string $cycle): void
{
    $renvoiRequis = in_array($cycle, ['CRECHE', 'PRESCOLAIRE', 'PRIMAIRE'], true) ? 1 : 0;

    $idsParents = getParentsDeEleve($pdo, $idEleve);
    foreach ($idsParents as $idParent) {
        $stmt = $pdo->prepare("
            SELECT id_lecture FROM bulletin_lecture
            WHERE id_bulletin = ? AND id_parent = ?
        ");
        $stmt->execute([$idBulletin, $idParent]);
        if ($stmt->fetchColumn()) {
            continue; // déjà créée (et potentiellement déjà confirmée) — on ne touche pas
        }

        $stmt2 = $pdo->prepare("
            INSERT INTO bulletin_lecture (id_bulletin, id_parent, renvoi_requis)
            VALUES (?, ?, ?)
        ");
        $stmt2->execute([$idBulletin, $idParent, $renvoiRequis]);
    }
}

/**
 * Vérifie si un parent est à jour sur les paiements mensuels d'écolage.
 * 
 * @param PDO $pdo Connexion à la base de données
 * @param int $idParent Identifiant du parent
 * @param int $idAnnee Identifiant de l'année scolaire
 * @return array ['a_jour' => bool, 'details' => array]
 */
function verifierPaiementsParent(PDO $pdo, int $idParent, int $idAnnee): array
{
    // Récupérer les enfants du parent pour l'année scolaire
    $stmt = $pdo->prepare("
        SELECT e.id_eleve, e.nom, e.prenom
        FROM eleves e
        JOIN eleves_parents ep ON e.id_eleve = ep.id_eleve
        JOIN inscriptions i ON i.id_eleve = e.id_eleve
        WHERE ep.id_parent = ? AND i.id_annee = ? AND e.statut = 'ACTIF'
    ");
    $stmt->execute([$idParent, $idAnnee]);
    $enfants = $stmt->fetchAll();

    if (empty($enfants)) {
        return ['a_jour' => true, 'details' => []];
    }

    // Récupérer les types de frais correspondant à l'écolage mensuel
    $stmt = $pdo->prepare("
        SELECT id_type_frais, libelle 
        FROM types_frais 
        WHERE (libelle LIKE '%ecolage%' OR libelle LIKE '%mensuel%') 
        AND (id_annee = ? OR id_annee IS NULL)
    ");
    $stmt->execute([$idAnnee]);
    $types_frais = $stmt->fetchAll();

    if (empty($types_frais)) {
        // Si aucun type de frais d'écolage n'est défini, on considère que le parent est à jour
        return ['a_jour' => true, 'details' => []];
    }

    $ids_types_frais = array_column($types_frais, 'id_type_frais');
    $details = [];
    $tous_a_jour = true;

    foreach ($enfants as $enfant) {
        $enfant_a_jour = true;
        $mois_impayes = [];

        // Vérifier les paiements pour chaque mois de l'année scolaire en cours
        $stmt = $pdo->prepare("
            SELECT DISTINCT mois 
            FROM paiements 
            WHERE id_eleve = ? AND id_type_frais IN (" . implode(',', array_fill(0, count($ids_types_frais), '?')) . ")
            AND statut = 'valide'
        ");
        $stmt->execute(array_merge([$enfant['id_eleve']], $ids_types_frais));
        $mois_payes = $stmt->fetchAll(PDO::FETCH_COLUMN);

        // Déterminer les mois qui devraient être payés (jusqu'au mois actuel)
        $mois_actuel = (int)date('m');
        $mois_attendus = range(1, $mois_actuel);

        foreach ($mois_attendus as $mois) {
            if (!in_array($mois, $mois_payes)) {
                $mois_impayes[] = $mois;
                $enfant_a_jour = false;
            }
        }

        $details[] = [
            'eleve' => $enfant,
            'a_jour' => $enfant_a_jour,
            'mois_impayes' => $mois_impayes
        ];

        if (!$enfant_a_jour) {
            $tous_a_jour = false;
        }
    }

    return [
        'a_jour' => $tous_a_jour,
        'details' => $details
    ];
}

// ------------------------------------------------------------------
// Résolution d'une période (factorisée pour être réutilisée telle quelle)
// ------------------------------------------------------------------

/**
 * Normalise un libellé de période pour permettre les comparaisons
 * sans tenir compte des accents, de la casse et des espaces.
 */
function normaliserTextePeriode($valeur): string
{
    $valeur = trim((string)$valeur);
    $valeur = mb_strtolower($valeur, 'UTF-8');
    $valeur = strtr($valeur, [
        'é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','à'=>'a','â'=>'a','ä'=>'a',
        'î'=>'i','ï'=>'i','ô'=>'o','ö'=>'o','ù'=>'u','û'=>'u','ü'=>'u','ç'=>'c'
    ]);
    $valeur = preg_replace('/\s+/', ' ', $valeur) ?? $valeur;
    return trim((string)$valeur);
}

function resoudrePeriode(PDO $pdo, int $id_annee, string $type_periode, $periode_specifique): array
{
    $type_periode = normaliserTextePeriode($type_periode);

    if ($type_periode === 'annuel') {
        $stmt = $pdo->prepare("SELECT * FROM periodes WHERE type='annuel' AND id_annee=? ORDER BY id_periode DESC LIMIT 1");
        $stmt->execute([$id_annee]);
        $periode = $stmt->fetch();
        if (!$periode) throw new Exception("Aucune période de type 'annuel' définie pour l'année scolaire active.");

    } elseif ($type_periode === 'mensuel') {
        $mois = [1=>'Janvier',2=>'Février',3=>'Mars',4=>'Avril',5=>'Mai',6=>'Juin',7=>'Juillet',8=>'Août',9=>'Septembre',10=>'Octobre',11=>'Novembre',12=>'Décembre'];
        $valeur = trim((string)$periode_specifique);
        $numero = null;

        if (ctype_digit($valeur) && (int)$valeur >= 1 && (int)$valeur <= 12) {
            $numero = (int)$valeur;
        } else {
            $v = normaliserTextePeriode($valeur);
            foreach ($mois as $n=>$nom) {
                if ($v === normaliserTextePeriode($nom)) { $numero=$n; break; }
            }
        }
        if ($numero === null) throw new Exception("Mois invalide pour le bulletin mensuel : $valeur");

        $periode = resoudrePeriodeParLibelle($pdo, $id_annee, 'mensuel', $mois[$numero]);
        if (!$periode) $periode = resoudrePeriodeSouple($pdo, $id_annee, 'mensuel', $mois[$numero]);

    } elseif ($type_periode === 'trimestriel') {
        $trimestres = [1=>'1er Trimestre',2=>'2ème Trimestre',3=>'3ème Trimestre'];
        $valeur = trim((string)$periode_specifique);
        $numero = null;

        if (ctype_digit($valeur) && (int)$valeur >= 1 && (int)$valeur <= 3) {
            $numero = (int)$valeur;
        } else {
            $v = normaliserTextePeriode($valeur);

            if (preg_match('/^(1er|1er trimestre)$/', $v) === 1) {
                $numero = 1;
            } elseif (preg_match('/^(2eme|2eme trimestre)$/', $v) === 1) {
                $numero = 2;
            } elseif (preg_match('/^(3eme|3eme trimestre)$/', $v) === 1) {
                $numero = 3;
            }
        }
        if ($numero === null) throw new Exception("Trimestre invalide : $valeur");

        $periode = resoudrePeriodeParLibelle($pdo, $id_annee, 'trimestriel', $trimestres[$numero]);
        if (!$periode) $periode = resoudrePeriodeSouple($pdo, $id_annee, 'trimestriel', $trimestres[$numero]);
    } else {
        throw new Exception("Type de période invalide : $type_periode");
    }

    if (!$periode) throw new Exception("Période « $periode_specifique » introuvable pour l'année scolaire active.");

    return [
        'id_periode'=>(int)$periode['id_periode'],
        'date_debut'=>$periode['date_debut'],
        'date_fin'=>$periode['date_fin']
    ];
}

/**
 * Retourne, pour une année scolaire, toutes les périodes de type 'mensuel'
 * (compositions Oct.-Mai) puis la période 'annuel' (examen de passage),
 * dans l'ordre chronologique.
 *
 * @return array<int, array{id_periode:int, libelle:string, type:string, date_debut:string, date_fin:string}>
 */
function getPeriodesPrimaireAnnee(PDO $pdo, int $id_annee): array
{
    $stmt = $pdo->prepare("
        SELECT id_periode, libelle, type, date_debut, date_fin
        FROM periodes
        WHERE id_annee = ?
          AND type IN ('mensuel', 'annuel')
        ORDER BY FIELD(type, 'mensuel', 'annuel'), date_debut ASC, id_periode ASC
    ");
    $stmt->execute([$id_annee]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function resoudrePeriodeParLibelle(PDO $pdo, int $id_annee, string $type_periode, string $libelle_periode): ?array
{
    $stmt=$pdo->prepare("SELECT * FROM periodes WHERE type=? AND libelle=? AND (id_annee=? OR id_annee IS NULL) ORDER BY CASE WHEN id_annee=? THEN 0 ELSE 1 END, id_periode DESC LIMIT 1");
    $stmt->execute([$type_periode,$libelle_periode,$id_annee,$id_annee]);
    return $stmt->fetch() ?: null;
}

function resoudrePeriodeSouple(PDO $pdo, int $id_annee, string $type_periode, string $libelle_recherche): ?array
{
    $stmt=$pdo->prepare("SELECT * FROM periodes WHERE type=? AND (id_annee=? OR id_annee IS NULL) ORDER BY CASE WHEN id_annee=? THEN 0 ELSE 1 END, id_periode DESC");
    $stmt->execute([$type_periode,$id_annee,$id_annee]);
    $recherche=normaliserTextePeriode($libelle_recherche);
    while($periode=$stmt->fetch()) {
        if(normaliserTextePeriode($periode['libelle'] ?? '') === $recherche) return $periode;
    }
    return null;
}

/**
 * Identifie la "ligne" du bulletin primaire combiné correspondant à une
 * période donnée (id_periode). Retourne null si la période n'est pas
 * une période primaire valide.
 */
function getLigneBulletinPrimaire(PDO $pdo, int $id_annee, int $id_periode): ?array
{
    $periodes = getPeriodesPrimaireAnnee($pdo, $id_annee);
    foreach ($periodes as $index => $p) {
        if ((int)$p['id_periode'] === $id_periode) {
            return [
                'index'      => $index,
                'id_periode' => (int)$p['id_periode'],
                'libelle'    => $p['libelle'],
                'type'       => $p['type'],
                'date_debut' => $p['date_debut'],
                'date_fin'   => $p['date_fin'],
                'est_examen' => ($p['type'] === 'annuel'),
            ];
        }
    }
    return null;
}

// ------------------------------------------------------------------
// Génération — format "notes" (collège mensuel, lycée trimestriel,
// primaire annuel — désormais limité à la vraie période annuelle)
// ------------------------------------------------------------------

/**
 * Génère (ou met à jour) les bulletins "notes" d'une classe pour une
 * période donnée.
 *
 * @param PDO    $pdo
 * @param int    $id_classe
 * @param string $type_periode      'mensuel' | 'trimestriel' | 'annuel'
 * @param mixed  $periode_specifique numéro du mois (1-12) ou du trimestre (1-3),
 *                                    ignoré pour 'annuel'
 * @return array  résultats indexés par id_eleve
 * @throws Exception
 */
function genererBulletinsClasse(PDO $pdo, int $id_classe, string $type_periode, $periode_specifique): array
{
    // 1. Année scolaire active
    $annee = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1")->fetch();
    if (!$annee) {
        throw new Exception("Aucune année scolaire active.");
    }
    $id_annee = (int)$annee['id_annee'];

    // 2. Résolution de la période et des bornes de dates (factorisé)
    $resolue = resoudrePeriode($pdo, $id_annee, $type_periode, $periode_specifique);
    $id_periode = $resolue['id_periode'];
    $date_debut = $resolue['date_debut'];
    $date_fin   = $resolue['date_fin'];

    // 3. Élèves actifs inscrits dans la classe pour l'année active
    $stmt = $pdo->prepare("
    SELECT e.*, c.serie AS serie_classe
    FROM eleves e
    JOIN inscriptions i ON i.id_eleve = e.id_eleve
    JOIN classes c ON c.id_classe = i.id_classe
    WHERE i.id_classe = ? AND i.id_annee = ? AND e.statut = 'ACTIF'
    ORDER BY e.nom, e.prenom
    ");
    $stmt->execute([$id_classe, $id_annee]);
    $eleves = $stmt->fetchAll();

    if (empty($eleves)) {
        throw new Exception("Aucun élève actif inscrit dans cette classe pour l'année active.");
    }

    // 4. Matières affectées à la classe (+ enseignant)
    $stmt = $pdo->prepare("
        SELECT m.id_matiere, m.libelle, m.coefficient, m.ordre_affichage,
               mc.id_enseignant, en.nom AS ens_nom, en.prenom AS ens_prenom
        FROM matieres_classes mc
        JOIN matieres m ON m.id_matiere = mc.id_matiere
        LEFT JOIN enseignants en ON en.id_enseignant = mc.id_enseignant
        WHERE mc.id_classe = ?
        ORDER BY m.ordre_affichage, m.libelle
    ");
    $stmt->execute([$id_classe]);
    $matieres = $stmt->fetchAll();

    if (empty($matieres)) {
        throw new Exception("Aucune matière n'est affectée à cette classe.");
    }

    // Cycle de la classe, pour savoir si le renvoi papier est requis sur l'accusé de lecture
    $cycle = detecterCycleClasse($pdo, $id_classe);

    $pdo->beginTransaction();
    try {
        $resultats = [];

        // 5. Calcul des moyennes par matière et de la moyenne générale
        //    ATTENTION : le primaire suit une logique différente du collège/lycée,
        //    calquée sur le bulletin papier (compositions mensuelles) — somme BRUTE
        //    des points obtenus par matière (chaque matière a son propre barème :
        //    Dictée/10, Calcul écrit/20...), SANS coefficient, ramenée sur 10 à la fin
        //    (Moyenne = Total_obtenu / (Total_max / 10)). Le collège/lycée gardent la
        //    moyenne pondérée par coefficient, ramenée sur 20.
        foreach ($eleves as $eleve) {
            $notes_matieres = [];

            if ($cycle === 'PRIMAIRE') {
                $total_obtenu = 0.0;
                $total_max = 0.0;
                $auMoinsUneNote = false;

                foreach ($matieres as $mat) {
                    $sql = "
                        SELECT SUM(n.note) AS points_obtenus, SUM(ev.note_sur) AS points_max
                        FROM notes n
                        JOIN evaluations ev ON ev.id_evaluation = n.id_evaluation
                        WHERE n.id_eleve = ? AND ev.id_matiere = ? AND ev.id_classe = ?
                          AND ev.statut = 'VALIDE'
                          AND ev.date_evaluation BETWEEN ? AND ?
                    ";
                    $stmt2 = $pdo->prepare($sql);
                    $stmt2->execute([$eleve['id_eleve'], $mat['id_matiere'], $id_classe, $date_debut, $date_fin]);
                    $ligne = $stmt2->fetch();
                    $pts = $ligne && $ligne['points_obtenus'] !== null ? (float)$ligne['points_obtenus'] : null;
                    $ptsMax = $ligne && $ligne['points_max'] !== null ? (float)$ligne['points_max'] : null;

                    $notes_matieres[$mat['id_matiere']] = $pts; // points bruts obtenus, pas une moyenne /20

                    if ($pts !== null && $ptsMax !== null) {
                        $total_obtenu += $pts;
                        $total_max += $ptsMax;
                        $auMoinsUneNote = true;
                    }
                }

                $moyenne_generale = ($auMoinsUneNote && $total_max > 0) ? round($total_obtenu / $total_max * 10, 2) : null;
                $total_brut = round($total_obtenu, 2);
                $total_coef = $total_max > 0 ? round($total_max, 2) : 0; // réutilisé comme "total des points maximum possibles"
            } else {
                $total_pts  = 0.0;
                $total_coef = 0.0;

                foreach ($matieres as $mat) {
                    $sql = "
                        SELECT AVG(n.note / ev.note_sur * 20) AS moyenne
                        FROM notes n
                        JOIN evaluations ev ON ev.id_evaluation = n.id_evaluation
                        WHERE n.id_eleve = ? AND ev.id_matiere = ? AND ev.id_classe = ?
                          AND ev.statut = 'VALIDE'
                          AND ev.date_evaluation BETWEEN ? AND ?
                    ";
                    $stmt2 = $pdo->prepare($sql);
                    $stmt2->execute([$eleve['id_eleve'], $mat['id_matiere'], $id_classe, $date_debut, $date_fin]);
                    $moy = $stmt2->fetchColumn();
                    $moy = ($moy !== null && $moy !== false) ? round((float)$moy, 2) : null;

                    $notes_matieres[$mat['id_matiere']] = $moy;

                    if ($moy !== null) {
                        $total_pts  += $moy * (float)$mat['coefficient'];
                        $total_coef += (float)$mat['coefficient'];
                    }
                }

                $moyenne_generale = $total_coef > 0 ? round($total_pts / $total_coef, 2) : null;
                $total_brut = round(array_sum(array_filter($notes_matieres, fn($v) => $v !== null)), 2);
            }

            $resultats[$eleve['id_eleve']] = [
                'eleve'            => $eleve,
                'notes_matieres'   => $notes_matieres,
                'moyenne_generale' => $moyenne_generale,
                'total_coef'       => $total_coef,
                'total_brut'       => $total_brut,
            ];
        }

        // 6. Rang général (classement "compétition", ex-æquo = même rang)
        attribuerRangs($resultats, 'moyenne_generale', 'rang');

        // 7. Rang par matière
        foreach ($matieres as $mat) {
            $idm = $mat['id_matiere'];
            $tmp = [];
            foreach ($resultats as $id_eleve => $data) {
                $tmp[$id_eleve] = ['valeur' => $data['notes_matieres'][$idm]];
            }
            attribuerRangs($tmp, 'valeur', 'rang');
            foreach ($tmp as $id_eleve => $t) {
                $resultats[$id_eleve]['rangs_matieres'][$idm] = $t['rang'];
            }
        }

        // 8. Persistance : bulletins + bulletin_matiere
        foreach ($resultats as $id_eleve => $data) {
            $stmt3 = $pdo->prepare("
                SELECT id_bulletin FROM bulletins
                WHERE id_eleve = ? AND type_bulletin = ? AND (id_periode <=> ?)
            ");
            $stmt3->execute([$id_eleve, $type_periode, $id_periode]);
            $id_bulletin = $stmt3->fetchColumn();

            if ($id_bulletin) {
                $stmt4 = $pdo->prepare("
                    UPDATE bulletins
                    SET moyenne_generale = ?, rang = ?, date_generation = NOW()
                    WHERE id_bulletin = ?
                ");
                $stmt4->execute([$data['moyenne_generale'], $data['rang'], $id_bulletin]);
            } else {
                $stmt4 = $pdo->prepare("
                    INSERT INTO bulletins (id_eleve, moyenne_generale, rang, date_generation, type_bulletin, id_periode)
                    VALUES (?, ?, ?, NOW(), ?, ?)
                ");
                $stmt4->execute([$id_eleve, $data['moyenne_generale'], $data['rang'], $type_periode, $id_periode]);
                $id_bulletin = (int)$pdo->lastInsertId();
            }

            foreach ($matieres as $mat) {
                $idm    = $mat['id_matiere'];
                $moy    = $data['notes_matieres'][$idm];
                $rangm  = $data['rangs_matieres'][$idm] ?? null;
                // Le primaire stocke des points bruts (barème variable par matière),
                // pas une moyenne /20 : la mention littérale n'a pas de sens ici.
                $ment   = ($cycle === 'PRIMAIRE') ? null : mentionPourMoyenne($moy);

                $stmt5 = $pdo->prepare("
                    SELECT id_bulletin_matiere FROM bulletin_matiere
                    WHERE id_bulletin = ? AND id_matiere = ?
                ");
                $stmt5->execute([$id_bulletin, $idm]);
                $id_bm = $stmt5->fetchColumn();

                if ($id_bm) {
                    $stmt6 = $pdo->prepare("
                        UPDATE bulletin_matiere
                        SET moyenne_matiere = ?, coefficient = ?, rang_matiere = ?, appreciation = ?
                        WHERE id_bulletin_matiere = ?
                    ");
                    $stmt6->execute([$moy, $mat['coefficient'], $rangm, $ment, $id_bm]);
                } else {
                    $stmt6 = $pdo->prepare("
                        INSERT INTO bulletin_matiere (id_bulletin, id_matiere, moyenne_matiere, coefficient, rang_matiere, appreciation)
                        VALUES (?, ?, ?, ?, ?, ?)
                    ");
                    $stmt6->execute([$id_bulletin, $idm, $moy, $mat['coefficient'], $rangm, $ment]);
                }
            }

            $resultats[$id_eleve]['id_bulletin'] = $id_bulletin;
            creerAccuseLecture($pdo, $id_bulletin, $id_eleve, $cycle);
        }

        $pdo->commit();

        return [
            'annee'         => $annee,
            'id_periode'    => $id_periode,
            'type_periode'  => $type_periode,
            'date_debut'    => $date_debut,
            'date_fin'      => $date_fin,
            'matieres'      => $matieres,
            'resultats'     => $resultats,
            'statistiques'  => statistiquesClasse($resultats),
        ];
    } catch (Exception $e) {
        $pdo->rollBack();
        throw $e;
    }
}

// ------------------------------------------------------------------
// Génération — format "compétences" (crèche / préscolaire, annuel) — NOUVEAU
// ------------------------------------------------------------------

/**
 * Génère (ou met à jour) les bulletins de compétences (V/J/R) d'une classe
 * de crèche ou préscolaire, pour l'année scolaire active.
 *
 * Règle actée : pour chaque compétence, on garde la DERNIÈRE évaluation
 * de l'année (peu importe qu'elle vienne d'une période mensuelle,
 * trimestrielle ou annuelle) — pas de moyenne, pas d'historique conservé
 * dans le bulletin final.
 *
 * @return array résultats indexés par id_eleve
 * @throws Exception
 */
/**
 * Récupère tous les bulletins d'un élève du primaire pour une année scolaire
 * (les bulletins mensuels Oct.-Mai + le bulletin annuel "Examen de passage"),
 * avec leur détail par matière — pour le rendu PDF combiné (une page,
 * mois en lignes, matières en colonnes, comme le bulletin papier).
 *
 * @return array{matieres: array, lignes: array} 'matieres' = liste ordonnée
 *         des matières de la classe ; 'lignes' = une entrée par période avec
 *         ses notes, total, moyenne, rang, inscrits, conduite.
 */
function recupererBulletinsPrimaireAnnee(PDO $pdo, int $id_eleve, int $id_classe, int $id_annee): array
{
    // Matières de la classe
    $stmt = $pdo->prepare("
        SELECT m.id_matiere, m.libelle, m.ordre_affichage
        FROM matieres_classes mc
        JOIN matieres m ON m.id_matiere = mc.id_matiere
        WHERE mc.id_classe = ?
        ORDER BY m.ordre_affichage, m.libelle
    ");
    $stmt->execute([$id_classe]);
    $matieres = $stmt->fetchAll();

    // Toutes les périodes primaire de l'année
    $periodes_annee = getPeriodesPrimaireAnnee($pdo, $id_annee);

    // Bulletins existants indexés par id_periode
    $stmt = $pdo->prepare("
        SELECT b.id_bulletin, b.type_bulletin, b.moyenne_generale, b.rang, b.conduite, b.id_periode,
               p.libelle AS periode_libelle, p.date_debut
        FROM bulletins b
        JOIN periodes p ON p.id_periode = b.id_periode
        WHERE b.id_eleve = ? AND p.id_annee = ?
        ORDER BY p.date_debut ASC
    ");
    $stmt->execute([$id_eleve, $id_annee]);
    $bulletinsParPeriode = [];
    foreach ($stmt->fetchAll() as $b) {
        $bulletinsParPeriode[(int)$b['id_periode']] = $b;
    }

    $lignes = [];
    foreach ($periodes_annee as $p) {
        $id_p = (int)$p['id_periode'];
        $b = $bulletinsParPeriode[$id_p] ?? null;

        $parMatiere = [];
        if ($b) {
            $stmt2 = $pdo->prepare("
                SELECT id_matiere, moyenne_matiere AS points
                FROM bulletin_matiere
                WHERE id_bulletin = ?
            ");
            $stmt2->execute([$b['id_bulletin']]);
            $parMatiere = $stmt2->fetchAll(PDO::FETCH_KEY_PAIR);
        }

        $inscrits = 0;
        if ($b) {
            $stmt3 = $pdo->prepare("
                SELECT COUNT(*) FROM bulletins b2
                JOIN inscriptions i2 ON i2.id_eleve = b2.id_eleve
                WHERE b2.id_periode = ? AND b2.type_bulletin = ? AND i2.id_classe = ?
            ");
            $stmt3->execute([$id_p, $b['type_bulletin'], $id_classe]);
            $inscrits = (int) $stmt3->fetchColumn();
        }

        $lignes[] = [
            'id_periode'       => $id_p,
            'type_bulletin'    => $b['type_bulletin'] ?? $p['type'],
            'libelle_periode'  => $p['type'] === 'annuel' ? 'Examen de passage' : $p['libelle'],
            'notes_matieres'   => $parMatiere,
            'total'            => round(array_sum(array_filter($parMatiere, fn($v) => $v !== null)), 2),
            'moyenne_generale' => $b['moyenne_generale'] ?? null,
            'rang'             => $b['rang'] ?? null,
            'inscrits'         => $inscrits,
            'conduite'         => $b['conduite'] ?? '',
            'generee'          => $b !== null,
        ];
    }

    return ['matieres' => $matieres, 'lignes' => $lignes];
}

/**
 * Récupère le bulletin primaire d'un élève pour UNE SEULE période
 * (mensuel Octobre, mensuel Novembre… ou annuel Examen de passage).
 *
 * Renvoie exactement la même structure que recupererBulletinsPrimaireAnnee()
 * mais avec une seule ligne — ce qui permet de réutiliser le même template
 * PDF (ajouterBulletinPrimaireAnnuel) en lui passant un tableau d'une ligne.
 *
 * @return array{matieres: array, lignes: array}
 */
function recupererBulletinPrimaireMensuel(PDO $pdo, int $id_eleve, int $id_classe, int $id_annee, int $id_periode): array
{
    // Matières de la classe, dans l'ordre d'affichage réel
    $stmt = $pdo->prepare("
        SELECT m.id_matiere, m.libelle, m.ordre_affichage
        FROM matieres_classes mc
        JOIN matieres m ON m.id_matiere = mc.id_matiere
        WHERE mc.id_classe = ?
        ORDER BY m.ordre_affichage, m.libelle
    ");
    $stmt->execute([$id_classe]);
    $matieres = $stmt->fetchAll();

    // Le bulletin de l'élève pour cette période précise
    $stmt = $pdo->prepare("
        SELECT b.id_bulletin, b.type_bulletin, b.moyenne_generale, b.rang, b.conduite, b.id_periode,
               p.libelle AS periode_libelle, p.type AS periode_type, p.date_debut
        FROM bulletins b
        JOIN periodes p ON p.id_periode = b.id_periode
        WHERE b.id_eleve = ? AND b.id_periode = ? AND p.id_annee = ?
        LIMIT 1
    ");
    $stmt->execute([$id_eleve, $id_periode, $id_annee]);
    $b = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$b) {
        return ['matieres' => $matieres, 'lignes' => []];
    }

    // Détail par matière (points bruts)
    $stmt2 = $pdo->prepare("
        SELECT id_matiere, moyenne_matiere AS points
        FROM bulletin_matiere
        WHERE id_bulletin = ?
    ");
    $stmt2->execute([$b['id_bulletin']]);
    $parMatiere = $stmt2->fetchAll(PDO::FETCH_KEY_PAIR);

    // Nombre d'élèves de la classe ayant un bulletin pour cette même période
    $stmt3 = $pdo->prepare("
        SELECT COUNT(*) FROM bulletins b2
        JOIN inscriptions i2 ON i2.id_eleve = b2.id_eleve
        WHERE b2.id_periode = ? AND b2.type_bulletin = ? AND i2.id_classe = ?
    ");
    $stmt3->execute([$b['id_periode'], $b['type_bulletin'], $id_classe]);
    $inscrits = (int) $stmt3->fetchColumn();

    $ligne = [
        'id_periode'       => (int)$b['id_periode'],
        'type_bulletin'    => $b['type_bulletin'],
        'libelle_periode'  => $b['type_bulletin'] === 'annuel'
                                ? 'Examen de passage'
                                : $b['periode_libelle'],
        'notes_matieres'   => $parMatiere,
        'total'            => round(array_sum(array_filter($parMatiere, fn($v) => $v !== null)), 2),
        'moyenne_generale' => $b['moyenne_generale'],
        'rang'             => $b['rang'],
        'inscrits'         => $inscrits,
        'conduite'         => $b['conduite'] ?? '',
        'generee'          => true,
    ];

    return ['matieres' => $matieres, 'lignes' => [$ligne]];
}

function recupererBulletinMaternelleAnnee(PDO $pdo, int $id_eleve, int $id_classe, int $id_annee): array
{
    /* ============================================================
     * 1) NIVEAU + COMPÉTENCES
     *
     * Architecture retenue : toutes les compétences sont dans la table
     * `competences`. La colonne `type_competence` détermine uniquement la
     * rubrique du bulletin : PEDAGOGIQUE ou PSYCHOLOGIQUE.
     * ============================================================ */
    $stmt = $pdo->prepare("SELECT id_niveau FROM classes WHERE id_classe = ? LIMIT 1");
    $stmt->execute([$id_classe]);
    $id_niveau = (int)$stmt->fetchColumn();

    if ($id_niveau <= 0) {
        throw new Exception("Classe introuvable (id_classe=$id_classe).");
    }

    // La nouvelle architecture exige une colonne `type_competence`.
    $stmt = $pdo->query("SHOW COLUMNS FROM competences LIKE 'type_competence'");
    if (!$stmt->fetch(PDO::FETCH_ASSOC)) {
        throw new Exception(
            "La colonne `type_competence` manque dans la table `competences`. " .
            "La colonne doit être de type ENUM('PEDAGOGIQUE','PSYCHOLOGIQUE')."
        );
    }

    $stmt = $pdo->prepare("
        SELECT id_competence, libelle, type_competence
        FROM competences
        WHERE id_niveau = ?
        ORDER BY id_competence ASC
    ");
    $stmt->execute([$id_niveau]);
    $rowsCompetences = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (!$rowsCompetences) {
        throw new Exception("Aucune compétence définie pour ce niveau.");
    }

    $competences = [];
    foreach ($rowsCompetences as $row) {
        $libelle = trim((string)($row['libelle'] ?? ''));
        if ($libelle === '') {
            continue;
        }

        $type_competence = strtoupper(trim((string)($row['type_competence'] ?? 'PEDAGOGIQUE')));
        $type_competence = strtr($type_competence, [
            'É' => 'E', 'È' => 'E', 'Ê' => 'E', 'Ë' => 'E',
            'À' => 'A', 'Â' => 'A', 'Ä' => 'A', 'Ç' => 'C'
        ]);

        if (str_contains($type_competence, 'PSYCH')) {
            $type_competence = 'PSYCHOLOGIQUE';
        } else {
            $type_competence = 'PEDAGOGIQUE';
        }

        $competences[] = [
            'id_competence' => (int)$row['id_competence'],
            'libelle'       => $libelle,
            'type_competence' => $type_competence,
        ];
    }

    if (!$competences) {
        throw new Exception("Les compétences du niveau sont vides.");
    }

    /* ============================================================
     * 2) ÉVALUATIONS V/J/R PAR TRIMESTRE
     * ============================================================ */
    $evaluations = ['1T' => [], '2T' => [], '3T' => []];

    $stmt = $pdo->prepare("
        SELECT ec.id_competence, ec.niveau_acquisition,
               p.id_periode, p.libelle AS periode_libelle,
               p.date_debut, p.date_fin
        FROM evaluations_competences ec
        JOIN periodes p ON p.id_periode = ec.id_periode
        WHERE ec.id_eleve = ?
          AND p.id_annee = ?
          AND p.type = 'trimestriel'
        ORDER BY p.date_debut ASC, ec.id_eval_competence ASC
    ");
    $stmt->execute([$id_eleve, $id_annee]);
    $rowsEval = $stmt->fetchAll(PDO::FETCH_ASSOC);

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

    foreach ($rowsEval as $row) {
        $trimestre = $normaliserPeriode($row['periode_libelle'] ?? '');

        if (!in_array($trimestre, ['1T', '2T', '3T'], true) && !empty($row['date_debut'])) {
            // Année scolaire : 1T = oct.-déc., 2T = janv.-mars, 3T = avr.-juin.
            $mois = (int)date('n', strtotime((string)$row['date_debut']));
            if ($mois >= 10) {
                $trimestre = '1T';
            } elseif ($mois >= 1 && $mois <= 3) {
                $trimestre = '2T';
            } elseif ($mois >= 4 && $mois <= 6) {
                $trimestre = '3T';
            }
        }

        if (!in_array($trimestre, ['1T', '2T', '3T'], true)) {
            continue;
        }

        $idc = (int)($row['id_competence'] ?? 0);
        $niveau = strtoupper(trim((string)($row['niveau_acquisition'] ?? '')));

        if ($idc <= 0 || $niveau === '') {
            continue;
        }

        $evaluations[$trimestre][$idc] = $niveau;
    }

    /* ============================================================
     * 3) NOMBRE D'ÉLÈVES DE LA CLASSE
     * ============================================================ */
    $stmt = $pdo->prepare("
        SELECT COUNT(DISTINCT i.id_eleve)
        FROM inscriptions i
        JOIN eleves e ON e.id_eleve = i.id_eleve
        WHERE i.id_classe = ?
          AND i.id_annee = ?
          AND e.statut = 'ACTIF'
    ");
    $stmt->execute([$id_classe, $id_annee]);
    $nombreEleves = (int)$stmt->fetchColumn();

    /* ============================================================
     * 4) RÉSULTATS PAR RUBRIQUE
     * ============================================================ */
    $parId = [];
    foreach ($competences as $comp) {
        $parId[(int)$comp['id_competence']] = $comp;
    }

    $resultats = [];
    foreach (['1T', '2T', '3T'] as $trimestre) {
        $totalPedagogique = 0;
        $totalPsychologique = 0;

        foreach ($evaluations[$trimestre] as $idc => $niveau) {
            if (!isset($parId[$idc])) {
                continue;
            }

            if ($parId[$idc]['type_competence'] === 'PSYCHOLOGIQUE') {
                $totalPsychologique++;
            } else {
                $totalPedagogique++;
            }
        }

        $resultats[$trimestre] = [
            'total'                 => $totalPedagogique,
            'nombre_activites'      => $totalPedagogique,
            'moyenne'               => '',
            'rang'                  => '',
            'nombre_eleves'         => $nombreEleves,
            'total_psychologique'   => $totalPsychologique,
            'nombre_activites_psy'  => $totalPsychologique,
        ];
    }

    return [
        'competences' => $competences,
        'evaluations' => $evaluations,
        'resultats' => $resultats,
        'appreciations' => [
            '1T' => ['educatrice' => '', 'directeur' => '', 'parents' => ''],
            '2T' => ['educatrice' => '', 'directeur' => '', 'parents' => ''],
            '3T' => ['educatrice' => '', 'directeur' => '', 'parents' => ''],
        ],
    ];
}

function genererBulletinsCompetencesClasse(PDO $pdo, int $id_classe): array
{
    // 1. Année scolaire active
    $annee = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1")->fetch();
    if (!$annee) {
        throw new Exception("Aucune année scolaire active.");
    }
    $id_annee = (int)$annee['id_annee'];

    // 2. Niveau de la classe -> compétences applicables
    $stmt = $pdo->prepare("SELECT id_niveau FROM classes WHERE id_classe = ?");
    $stmt->execute([$id_classe]);
    $id_niveau = $stmt->fetchColumn();
    if (!$id_niveau) {
        throw new Exception("Classe introuvable.");
    }

    $stmt = $pdo->prepare("SELECT id_competence, id_niveau, libelle, type_competence FROM competences WHERE id_niveau = ? ORDER BY libelle");
    $stmt->execute([$id_niveau]);
    $competences = $stmt->fetchAll();
    if (empty($competences)) {
        throw new Exception("Aucune compétence définie pour ce niveau.");
    }

    // 3. Élèves actifs inscrits dans la classe pour l'année active
    $stmt = $pdo->prepare("
        SELECT e.*
        FROM eleves e
        JOIN inscriptions i ON i.id_eleve = e.id_eleve
        WHERE i.id_classe = ? AND i.id_annee = ? AND e.statut = 'ACTIF'
        ORDER BY e.nom, e.prenom
    ");
    $stmt->execute([$id_classe, $id_annee]);
    $eleves = $stmt->fetchAll();
    if (empty($eleves)) {
        throw new Exception("Aucun élève actif inscrit dans cette classe pour l'année active.");
    }

    $cycle = detecterCycleClasse($pdo, $id_classe);

    $pdo->beginTransaction();
    try {
        $resultats = [];

        foreach ($eleves as $eleve) {
            $niveaux_finaux = [];

            foreach ($competences as $comp) {
                // Dernière évaluation de l'année pour cette compétence
                $sql = "
                    SELECT ec.niveau_acquisition
                    FROM evaluations_competences ec
                    JOIN periodes p ON p.id_periode = ec.id_periode
                    WHERE ec.id_eleve = ? AND ec.id_competence = ? AND p.id_annee = ?
                    ORDER BY p.date_debut DESC, ec.id_eval_competence DESC
                    LIMIT 1
                ";
                $stmt2 = $pdo->prepare($sql);
                $stmt2->execute([$eleve['id_eleve'], $comp['id_competence'], $id_annee]);
                $niveau = $stmt2->fetchColumn();

                $niveaux_finaux[$comp['id_competence']] = $niveau !== false ? $niveau : null;
            }

            $resultats[$eleve['id_eleve']] = [
                'eleve'          => $eleve,
                'niveaux'        => $niveaux_finaux,
            ];
        }

        // Persistance : bulletins (type_bulletin='annuel', id_periode NULL) + bulletin_competence
        foreach ($resultats as $id_eleve => $data) {
            $stmt3 = $pdo->prepare("
                SELECT id_bulletin FROM bulletins
                WHERE id_eleve = ? AND type_bulletin = 'annuel' AND id_periode IS NULL
            ");
            $stmt3->execute([$id_eleve]);
            $id_bulletin = $stmt3->fetchColumn();

            if ($id_bulletin) {
                $stmt4 = $pdo->prepare("UPDATE bulletins SET date_generation = NOW() WHERE id_bulletin = ?");
                $stmt4->execute([$id_bulletin]);
            } else {
                $stmt4 = $pdo->prepare("
                    INSERT INTO bulletins (id_eleve, date_generation, type_bulletin, id_periode)
                    VALUES (?, NOW(), 'annuel', NULL)
                ");
                $stmt4->execute([$id_eleve]);
                $id_bulletin = (int)$pdo->lastInsertId();
            }

            foreach ($competences as $comp) {
                $idc = $comp['id_competence'];
                $niveau = $data['niveaux'][$idc];
                if ($niveau === null) {
                    continue; // pas d'évaluation trouvée pour cette compétence -> pas de ligne
                }

                $stmt5 = $pdo->prepare("
                    SELECT id_bulletin_competence FROM bulletin_competence
                    WHERE id_bulletin = ? AND id_competence = ?
                ");
                $stmt5->execute([$id_bulletin, $idc]);
                $id_bc = $stmt5->fetchColumn();

                if ($id_bc) {
                    $stmt6 = $pdo->prepare("UPDATE bulletin_competence SET niveau_final = ? WHERE id_bulletin_competence = ?");
                    $stmt6->execute([$niveau, $id_bc]);
                } else {
                    $stmt6 = $pdo->prepare("
                        INSERT INTO bulletin_competence (id_bulletin, id_competence, niveau_final)
                        VALUES (?, ?, ?)
                    ");
                    $stmt6->execute([$id_bulletin, $idc, $niveau]);
                }
            }

            $resultats[$id_eleve]['id_bulletin'] = $id_bulletin;
            creerAccuseLecture($pdo, $id_bulletin, $id_eleve, $cycle);
        }

        $pdo->commit();

        return [
            'annee'        => $annee,
            'type_periode' => 'annuel',
            'competences'  => $competences,
            'resultats'    => $resultats,
        ];
    } catch (Exception $e) {
        $pdo->rollBack();
        throw $e;
    }
}

// ------------------------------------------------------------------
// Fonctions utilitaires (inchangées)
// ------------------------------------------------------------------

/**
 * Attribue un rang "compétition" (ex-æquo = même rang, rang suivant sauté)
 * en modifiant $resultats par référence. Trie sur $champValeur (desc),
 * écrit le rang dans $champRang. Les valeurs null n'ont pas de rang.
 */
function attribuerRangs(array &$resultats, string $champValeur, string $champRang): void
{
    $classement = $resultats;
    uasort($classement, function ($a, $b) use ($champValeur) {
        return ($b[$champValeur] ?? -INF) <=> ($a[$champValeur] ?? -INF);
    });

    $position = 0;
    $rangAffiche = 0;
    $precedente = null;
    $premierTour = true;

    foreach ($classement as $id => $data) {
        $position++;
        $valeur = $data[$champValeur];
        if ($valeur === null) {
            $resultats[$id][$champRang] = null;
            continue;
        }
        if ($premierTour || $valeur !== $precedente) {
            $rangAffiche = $position;
            $precedente = $valeur;
            $premierTour = false;
        }
        $resultats[$id][$champRang] = $rangAffiche;
    }
}

/** Mention littérale à partir d'une moyenne sur 20. */
if (!function_exists('mentionPourMoyenne')) {
    function mentionPourMoyenne($moyenne): string
    {
        if ($moyenne === null) return '';
        if ($moyenne >= 16) return 'Très Bien';
        if ($moyenne >= 14) return 'Bien';
        if ($moyenne >= 12) return 'Assez Bien';
        if ($moyenne >= 10) return 'Passable';
        return 'Insuffisant';
    }
}

/** Statistiques globales de la classe à partir des résultats calculés. */
function statistiquesClasse(array $resultats): array
{
    $moyennes = array_values(array_filter(
        array_column($resultats, 'moyenne_generale'),
        fn($m) => $m !== null
    ));
    $inscrits = count($resultats);
    $admis = count(array_filter($moyennes, fn($m) => $m >= 10));

    return [
        'inscrits'      => $inscrits,
        'admis'         => $admis,
        'moyenne_min'   => $moyennes ? round(min($moyennes), 2) : null,
        'moyenne_max'   => $moyennes ? round(max($moyennes), 2) : null,
        'taux_reussite' => $inscrits > 0 ? round($admis / $inscrits * 100, 1) : 0.0,
    ];
}

/** Libellé d'affichage du type de période, pour le titre du bulletin. */
function libellePeriode(string $type_periode): string
{
    return [
        'mensuel'     => 'MENSUEL',
        'trimestriel' => 'TRIMESTRIEL',
        'annuel'      => 'ANNUEL',
    ][$type_periode] ?? strtoupper($type_periode);
}

/**
 * Enregistre la conduite (texte libre) d'un bulletin.
 * Nécessite la colonne `conduite` sur la table `bulletins`.
 */
function enregistrerConduite(PDO $pdo, int $id_bulletin, string $conduite): void
{
    $stmt = $pdo->prepare("UPDATE bulletins SET conduite = ? WHERE id_bulletin = ?");
    $stmt->execute([$conduite, $id_bulletin]);
}