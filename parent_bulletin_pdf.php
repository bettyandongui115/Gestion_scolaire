<?php
// parent_bulletin_pdf.php - Export PDF d'un bulletin unique, côté parent
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';
require_once 'bulletins_fonctions.php'; // pour mentionPourMoyenne(), libellePeriode()
require_once 'fpdf_bulletin.php';

$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$user_id = (int) ($_SESSION['parent_id'] ?? $_SESSION['user_id']);

if ($user_id <= 0 || ($type_utilisateur !== 'parent' && ($_SESSION['role_nom'] ?? '') !== 'PARENT')) {
    header('Location: acces_refuse.php');
    exit;
}

$id_bulletin = (int) ($_GET['id_bulletin'] ?? 0);

// ===== VÉRIFICATION DE PROPRIÉTÉ =====
// Le bulletin doit être associé à ce parent via bulletin_lecture
// (cette table est justement créée pour CHAQUE parent de l'élève à la génération)
$stmt = $pdo->prepare("
    SELECT b.*, e.nom, e.prenom, e.matricule, e.date_naissance, e.lieu_naissance, e.sexe, e.adresse,
           e.id_classe AS id_classe_eleve
    FROM bulletins b
    JOIN bulletin_lecture bl ON bl.id_bulletin = b.id_bulletin
    JOIN eleves e ON e.id_eleve = b.id_eleve
    WHERE b.id_bulletin = ? AND bl.id_parent = ?
");
$stmt->execute([$id_bulletin, $user_id]);
$bulletin = $stmt->fetch();

if (!$bulletin) {
    header('Location: acces_refuse.php');
    exit;
}

$eleve = [
    'matricule' => $bulletin['matricule'],
    'nom' => $bulletin['nom'],
    'prenom' => $bulletin['prenom'],
    'date_naissance' => $bulletin['date_naissance'],
    'lieu_naissance' => $bulletin['lieu_naissance'],
    'sexe' => $bulletin['sexe'],
    'adresse' => $bulletin['adresse'],
];

// Classe / niveau de l'élève (via inscriptions de l'année active, avec fallback comme ailleurs)
$stmt = $pdo->query("SELECT id_annee, libelle FROM annees_scolaires WHERE active = 1 LIMIT 1");
$annee_active = $stmt->fetch();

$id_classe = null;
if ($annee_active) {
    $stmt = $pdo->prepare("SELECT id_classe FROM inscriptions WHERE id_eleve = ? AND id_annee = ?");
    $stmt->execute([$bulletin['id_eleve'], $annee_active['id_annee']]);
    $id_classe = $stmt->fetchColumn() ?: null;
}
$id_classe = $id_classe ?: $bulletin['id_classe_eleve'];

$stmt = $pdo->prepare("
    SELECT c.libelle AS classe_libelle, n.libelle AS niveau_libelle
    FROM classes c JOIN niveaux n ON n.id_niveau = c.id_niveau
    WHERE c.id_classe = ?
");
$stmt->execute([$id_classe]);
$classeInfo = $stmt->fetch();
$classeLabel = ($classeInfo['classe_libelle'] ?? '') . ' (' . ($classeInfo['niveau_libelle'] ?? '') . ')';

$ecole = [
    'nom1' => 'CENTRE SCOLAIRE',
    'nom2' => 'HENRI ASNATH',
    'direction' => 'Direction des études',
    'filieres' => 'Crèche-Garderie-Préscolaire-Primaire-Collège',
    'adresse' => "Avenue de l'ORSTOM n°07, Château d'eau",
    'tel' => 'Tel : 06 884 14 30',
];
$anneeLabel = $annee_active['libelle'] ?? '';
$lieuDate = 'Fait à Brazzaville, le ' . date('d/m/Y');
$signataire = 'Henriette BADIA';

$pdf = new BulletinPDF(__DIR__ . '/logo_csha.jpeg');

// id_periode NULL = bulletin de compétences (crèche/préscolaire)
if ($bulletin['id_periode'] === null) {
    $stmt = $pdo->prepare("
        SELECT bc.id_competence, bc.niveau_final, c.libelle
        FROM bulletin_competence bc
        JOIN competences c ON c.id_competence = bc.id_competence
        WHERE bc.id_bulletin = ?
        ORDER BY c.libelle
    ");
    $stmt->execute([$id_bulletin]);
    $lignes = $stmt->fetchAll();

    $competences = [];
    $niveaux = [];
    foreach ($lignes as $l) {
        $competences[] = ['id_competence' => $l['id_competence'], 'libelle' => $l['libelle']];
        $niveaux[$l['id_competence']] = $l['niveau_final'];
    }

    $pdf->ajouterBulletinCompetences($ecole, $eleve, $classeLabel, $anneeLabel, $competences, $niveaux, $lieuDate, $signataire);
} else {
    // Détail des matières déjà persisté lors de la génération
    $stmt = $pdo->prepare("
        SELECT bm.id_matiere, bm.moyenne_matiere, bm.coefficient, bm.rang_matiere, bm.appreciation,
               m.libelle, mc.id_enseignant, en.nom AS ens_nom, en.prenom AS ens_prenom
        FROM bulletin_matiere bm
        JOIN matieres m ON m.id_matiere = bm.id_matiere
        LEFT JOIN matieres_classes mc ON mc.id_matiere = m.id_matiere AND mc.id_classe = ?
        LEFT JOIN enseignants en ON en.id_enseignant = mc.id_enseignant
        WHERE bm.id_bulletin = ?
        ORDER BY m.ordre_affichage, m.libelle
    ");
    $stmt->execute([$id_classe, $id_bulletin]);
    $lignesMatieres = $stmt->fetchAll();

    $matieres = [];
    $notesEleve = [];
    foreach ($lignesMatieres as $l) {
        $idm = $l['id_matiere'];
        $matieres[] = [
            'id_matiere' => $idm,
            'libelle' => $l['libelle'],
            'coefficient' => $l['coefficient'],
            'ens_nom' => $l['ens_nom'],
            'ens_prenom' => $l['ens_prenom'],
        ];
        $notesEleve[$idm] = [
            'moyenne' => $l['moyenne_matiere'],
            'rang' => $l['rang_matiere'],
            'mention' => $l['appreciation'] ?: mentionPourMoyenne($l['moyenne_matiere']),
        ];
    }

    $bulletinEleve = [
        'moyenne_generale' => $bulletin['moyenne_generale'],
        'rang' => $bulletin['rang'],
        'total_coef' => array_sum(array_column($matieres, 'coefficient')),
        'total_brut' => round(array_sum(array_filter(array_column($notesEleve, 'moyenne'), fn($v) => $v !== null)), 2),
        'total_label' => 'Total',
        'conduite' => $bulletin['conduite'] ?? '',
    ];

    // Statistiques de classe recalculées à partir des bulletins déjà persistés des camarades
    // (même id_periode/type_bulletin), sans relancer tout le moteur de génération
    $stmt = $pdo->prepare("
        SELECT COUNT(DISTINCT b2.id_eleve) AS inscrits,
               SUM(CASE WHEN b2.moyenne_generale >= 10 THEN 1 ELSE 0 END) AS admis,
               MIN(b2.moyenne_generale) AS moyenne_min,
               MAX(b2.moyenne_generale) AS moyenne_max
        FROM bulletins b2
        JOIN eleves e2 ON e2.id_eleve = b2.id_eleve
        JOIN inscriptions i2 ON i2.id_eleve = e2.id_eleve AND i2.id_classe = ? AND i2.id_annee = ?
        WHERE b2.type_bulletin = ? AND (b2.id_periode <=> ?)
    ");
    $stmt->execute([$id_classe, $annee_active['id_annee'], $bulletin['type_bulletin'], $bulletin['id_periode']]);
    $stats = $stmt->fetch();
    $inscrits = (int) ($stats['inscrits'] ?? 0);
    $admis = (int) ($stats['admis'] ?? 0);
    $statsClasse = [
        'inscrits' => $inscrits,
        'admis' => $admis,
        'moyenne_min' => $stats['moyenne_min'] !== null ? round((float)$stats['moyenne_min'], 2) : null,
        'moyenne_max' => $stats['moyenne_max'] !== null ? round((float)$stats['moyenne_max'], 2) : null,
        'taux_reussite' => $inscrits > 0 ? round($admis / $inscrits * 100, 1) : 0.0,
    ];

    $pdf->ajouterBulletin(
        $ecole, $eleve, $classeLabel, $anneeLabel, $bulletin['type_bulletin'],
        $matieres, $notesEleve, $bulletinEleve, $statsClasse, $lieuDate, $signataire
    );
}

$pdf->Output('I', 'bulletin_' . $bulletin['id_eleve'] . '_' . $id_bulletin . '.pdf');
