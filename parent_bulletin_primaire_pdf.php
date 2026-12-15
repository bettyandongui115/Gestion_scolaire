<?php
// parent_bulletin_primaire_pdf.php - PDF du bulletin primaire (côté parent)
// - Si ?id_periode=X est fourni → bulletin mensuel isolé (une seule ligne)
// - Sinon → bulletin combiné complet (année entière)
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';
require_once 'bulletins_fonctions.php';
require_once 'fpdf_bulletin.php';

$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$user_id = (int) ($_SESSION['parent_id'] ?? $_SESSION['user_id']);

if ($user_id <= 0 || ($type_utilisateur !== 'parent' && ($_SESSION['role_nom'] ?? '') !== 'PARENT')) {
    header('Location: acces_refuse.php');
    exit;
}

$id_eleve = (int) ($_GET['id_eleve'] ?? 0);
$id_periode_demande = (int) ($_GET['id_periode'] ?? 0);

if ($id_eleve <= 0) {
    header('Location: acces_refuse.php');
    exit;
}

// ===== VÉRIFICATION DE PROPRIÉTÉ =====
// On vérifie qu'au moins un bulletin_lecture existe pour ce couple parent/élève.
// (Ces lignes sont créées automatiquement à chaque génération de bulletin.)
$stmt = $pdo->prepare("
    SELECT 1 FROM bulletin_lecture bl
    JOIN bulletins b ON b.id_bulletin = bl.id_bulletin
    WHERE b.id_eleve = ? AND bl.id_parent = ?
    LIMIT 1
");
$stmt->execute([$id_eleve, $user_id]);
if (!$stmt->fetchColumn()) {
    header('Location: acces_refuse.php');
    exit;
}

// ===== ANNÉE ACTIVE =====
$stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1 ORDER BY id_annee DESC LIMIT 1");
$annee_active = $stmt->fetch();
if (!$annee_active) {
    die("Aucune année scolaire active.");
}
$id_annee_active = (int) $annee_active['id_annee'];

// ===== ÉLÈVE + CLASSE DE L'ANNÉE ACTIVE =====
$stmt = $pdo->prepare("
    SELECT e.*, i.id_classe AS id_classe_inscription, e.id_classe AS id_classe_eleve
    FROM eleves e
    LEFT JOIN inscriptions i ON i.id_eleve = e.id_eleve AND i.id_annee = ?
    WHERE e.id_eleve = ?
    LIMIT 1
");
$stmt->execute([$id_annee_active, $id_eleve]);
$eleve = $stmt->fetch();

if (!$eleve) {
    die("Élève introuvable.");
}

$id_classe = (int) ($eleve['id_classe_inscription'] ?: $eleve['id_classe_eleve']);

if ($id_classe <= 0) {
    die("Impossible de déterminer la classe de l'élève pour l'année active.");
}

// ===== VÉRIFIER QUE LA CLASSE EST BIEN UNE CLASSE PRIMAIRE =====
try {
    $cycle = detecterCycleClasse($pdo, $id_classe);
    if ($cycle !== 'PRIMAIRE') {
        die("Ce bulletin est réservé au cycle primaire. Cycle détecté : " . htmlspecialchars($cycle));
    }
} catch (Exception $e) {
    die("Classe introuvable ou cycle non reconnu.");
}

// ===== LIBELLÉ DE LA CLASSE =====
$stmt = $pdo->prepare("
    SELECT c.libelle AS classe_libelle, n.libelle AS niveau_libelle
    FROM classes c
    JOIN niveaux n ON n.id_niveau = c.id_niveau
    WHERE c.id_classe = ?
    LIMIT 1
");
$stmt->execute([$id_classe]);
$classeInfo = $stmt->fetch();
if (!$classeInfo) {
    die("Classe introuvable.");
}
$classeLabel = ($classeInfo['classe_libelle'] ?? '') . ' (' . ($classeInfo['niveau_libelle'] ?? '') . ')';

// ============================================================
// RÉCUPÉRATION DES DONNÉES DU BULLETIN
// ============================================================
// Deux modes possibles :
//  - id_periode fourni  → bulletin MENSUEL isolé (une seule ligne)
//  - id_periode absent  → bulletin ANNÉE complète (toutes les lignes)
// ============================================================
if ($id_periode_demande > 0) {
    // Bulletin mensuel isolé
    $donnees = recupererBulletinPrimaireMensuel(
        $pdo,
        $id_eleve,
        $id_classe,
        $id_annee_active,
        $id_periode_demande
    );

    // Déterminer le libellé de la période pour le titre
    $stmt = $pdo->prepare("SELECT libelle FROM periodes WHERE id_periode = ? LIMIT 1");
    $stmt->execute([$id_periode_demande]);
    $libellePeriode = $stmt->fetchColumn();
    $titrePeriode = $libellePeriode ? ('Bulletin ' . $libellePeriode) : 'Bulletin mensuel';
} else {
    // Bulletin combiné complet (année entière)
    $donnees = recupererBulletinsPrimaireAnnee($pdo, $id_eleve, $id_classe, $id_annee_active);
    $titrePeriode = 'Bulletin annuel';
}

// Vérifier qu'au moins une ligne a des notes (sinon le PDF serait vide)
$auMoinsUneLigne = false;
foreach (($donnees['lignes'] ?? []) as $ligne) {
    if (!empty($ligne['notes_matieres'])) {
        $auMoinsUneLigne = true;
        break;
    }
}

if (empty($donnees['lignes']) || !$auMoinsUneLigne) {
    $messageErreur = $id_periode_demande > 0
        ? "Le bulletin de cette période n'a pas encore été généré."
        : "Le bulletin annuel de cet élève n'a pas encore été généré.";

    die("
        <div style='font-family:Inter,sans-serif;padding:40px;text-align:center;'>
            <h3 style='color:#1A2A3A;'>Aucun bulletin disponible</h3>
            <p style='color:#718096;'>
                $messageErreur
                Année : <strong>" . htmlspecialchars($annee_active['libelle']) . "</strong>.
            </p>
            <p style='color:#A0AEC0;font-size:14px;'>
                Veuillez patienter : les enseignants doivent d'abord saisir et envoyer les notes,
                puis la Direction des Études valide et génère le bulletin.
            </p>
            <a href='parent_bulletins.php' style='display:inline-block;margin-top:20px;padding:10px 20px;background:#FF9800;color:white;text-decoration:none;border-radius:8px;font-weight:600;'>
                Retour à mes bulletins
            </a>
        </div>
    ");
}

// ===== ÉCOLE =====
$ecole = [
    'nom1'      => 'CENTRE SCOLAIRE',
    'nom2'      => 'HENRI ASNATH',
    'direction' => 'Direction des études',
    'filieres'  => 'Crèche - Garderie - Préscolaire - Primaire - Collège - Lycée',
    'adresse'   => "Avenue de l'ORSTOM n°07, Château d'eau",
    'tel'       => 'Tel : 06 884 14 30',
];

// ===== GÉNÉRATION PDF =====
try {
    $pdf = new BulletinPDF(__DIR__ . '/logo_csha.jpeg');

    // Support optionnel du paramètre $titrePeriode si la méthode a été mise à jour
    $reflection = new ReflectionMethod($pdf, 'ajouterBulletinPrimaireAnnuel');
    $accepteTitrePeriode = $reflection->getNumberOfParameters() >= 9;

    if ($accepteTitrePeriode) {
        $pdf->ajouterBulletinPrimaireAnnuel(
            $ecole,
            $eleve,
            $classeLabel,
            $annee_active['libelle'],
            $donnees['matieres'],
            $donnees['lignes'],
            'Fait à Brazzaville, le ' . date('d/m/Y'),
            'Henriette BADIA',
            $titrePeriode
        );
    } else {
        // Compatibilité si la méthode n'a pas encore été mise à jour :
        // le titre par défaut du PDF sera utilisé
        $pdf->ajouterBulletinPrimaireAnnuel(
            $ecole,
            $eleve,
            $classeLabel,
            $annee_active['libelle'],
            $donnees['matieres'],
            $donnees['lignes'],
            'Fait à Brazzaville, le ' . date('d/m/Y'),
            'Henriette BADIA'
        );
    }

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    // Nom de fichier adapté selon le mode
    if ($id_periode_demande > 0) {
        $nomFichier = 'bulletin_primaire_mensuel_' . $id_eleve . '_p' . $id_periode_demande . '.pdf';
    } else {
        $nomFichier = 'bulletin_primaire_annuel_' . $id_eleve . '_' . $id_annee_active . '.pdf';
    }

    $pdf->Output('I', $nomFichier);
    exit;

} catch (Throwable $e) {
    error_log("Erreur parent_bulletin_primaire_pdf : " . $e->getMessage());
    http_response_code(500);
    die("Impossible de générer le bulletin. Contactez la Direction des Études.");
}