<?php
/**
 * bulletin_maternelle_pdf.php
 *
 * Génère le bulletin commun CRÈCHE / PRÉSCOLAIRE.
 *
 * IMPORTANT :
 * La mise en page est complète et dynamique, mais la récupération des
 * évaluations dépend de la structure exacte de votre table d'évaluation
 * des compétences. Le fichier appelle donc volontairement une fonction
 * métier `recupererBulletinMaternelleAnnee()` qui doit retourner :
 *
 * [
 *   'competences' => [
 *      ['id_competence'=>1,'libelle'=>'Motricité','groupe'=>'competences'],
 *      ['id_competence'=>2,'libelle'=>'Motivation','groupe'=>'psychologique'],
 *   ],
 *   'evaluations' => [
 *      '1T' => [1=>'V', 2=>'J'],
 *      '2T' => [1=>'J', 2=>'V'],
 *      '3T' => [1=>'V', 2=>'V'],
 *   ],
 *   'resultats' => [
 *      '1T'=>['total'=>..., 'nombre_activites'=>..., 'moyenne'=>..., 'rang'=>..., 'nombre_eleves'=>...],
 *      '2T'=>[...],
 *      '3T'=>[...],
 *   ],
 *   'appreciations' => [
 *      '1T'=>['educatrice'=>'', 'directeur'=>'', 'parents'=>''],
 *      '2T'=>[...],
 *      '3T'=>[...],
 *   ]
 * ]
 */

session_start();
ini_set('display_errors', '0');
error_reporting(E_ALL);

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/bulletins_fonctions.php';
require_once __DIR__ . '/fpdf_bulletin.php';

$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$user_id = (int)($_SESSION['user_id'] ?? 0);
$roles_autorises = ['DIRECTEUR_ETUDES', 'PROMOTEUR', 'DG', 'DGA'];
$acces_autorise = false;

try {
    if ($type_utilisateur === 'utilisateur') {
        $stmt = $pdo->prepare("SELECT r.nom_role
                               FROM utilisateurs u
                               JOIN roles r ON u.id_role = r.id_role
                               WHERE u.id_utilisateur = ?
                               LIMIT 1");
        $stmt->execute([$user_id]);
        $role = $stmt->fetch(PDO::FETCH_ASSOC);
        $acces_autorise = $role && in_array($role['nom_role'], $roles_autorises, true);
    } elseif ($type_utilisateur === 'personnel') {
        $stmt = $pdo->prepare("SELECT r.nom_role
                               FROM personnel_administratif p
                               LEFT JOIN roles r ON p.id_role = r.id_role
                               WHERE p.id_personnel = ? AND p.actif = 1
                               LIMIT 1");
        $stmt->execute([$user_id]);
        $role = $stmt->fetch(PDO::FETCH_ASSOC);
        $acces_autorise = $role && in_array($role['nom_role'], $roles_autorises, true);
    }
} catch (Throwable $e) {
    http_response_code(500);
    exit('Erreur lors de la vérification des autorisations.');
}

if (!$acces_autorise) {
    header('Location: acces_refuse.php');
    exit;
}

$id_eleve = (int)($_GET['id_eleve'] ?? 0);
$id_classe_demande = (int)($_GET['id_classe'] ?? 0);

if ($id_eleve <= 0) {
    http_response_code(400);
    exit('Élève non spécifié.');
}

try {
    $stmt = $pdo->prepare("SELECT e.*, COALESCE(i.id_classe, e.id_classe) AS id_classe
                           FROM eleves e
                           LEFT JOIN inscriptions i ON i.id_eleve = e.id_eleve
                           WHERE e.id_eleve = ?
                           ORDER BY i.id_annee DESC
                           LIMIT 1");
    $stmt->execute([$id_eleve]);
    $eleve = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$eleve) {
        http_response_code(404);
        exit('Élève introuvable.');
    }

    $id_classe = (int)($eleve['id_classe'] ?? 0);
    if ($id_classe <= 0 || ($id_classe_demande > 0 && $id_classe_demande !== $id_classe)) {
        exit('Classe invalide ou discordante.');
    }

    $stmt = $pdo->query("SELECT * FROM annees_scolaires
                         WHERE active = 1
                         ORDER BY id_annee DESC
                         LIMIT 1");
    $annee_active = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$annee_active) {
        exit('Aucune année scolaire active.');
    }

    $stmt = $pdo->prepare("SELECT c.libelle AS classe_libelle,
                                  n.libelle AS niveau_libelle
                           FROM classes c
                           JOIN niveaux n ON n.id_niveau = c.id_niveau
                           WHERE c.id_classe = ?
                           LIMIT 1");
    $stmt->execute([$id_classe]);
    $classeInfo = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$classeInfo) {
        exit('Classe introuvable.');
    }

    $niveau = mb_strtolower((string)$classeInfo['niveau_libelle'], 'UTF-8');
    $maternelle = str_contains($niveau, 'crèche')
        || str_contains($niveau, 'creche')
        || str_contains($niveau, 'préscolaire')
        || str_contains($niveau, 'prescolaire')
        || str_contains($niveau, 'maternelle');

    if (!$maternelle) {
        exit('Ce bulletin est réservé à la crèche et au préscolaire.');
    }

    if (!function_exists('recupererBulletinMaternelleAnnee')) {
        exit('La fonction recupererBulletinMaternelleAnnee() doit être ajoutée à bulletins_fonctions.php avec la structure réelle de vos évaluations de compétences.');
    }

    $donnees = recupererBulletinMaternelleAnnee(
        $pdo,
        $id_eleve,
        $id_classe,
        (int)$annee_active['id_annee']
    );

    if (!is_array($donnees) || empty($donnees['competences'])) {
        exit('Aucune compétence configurée pour cet élève / cette classe.');
    }

    $ecole = [
        'nom1'      => 'CENTRE SCOLAIRE',
        'nom2'      => 'HENRI ASNATH',
        'direction' => 'Direction des études',
        'filieres'  => 'Crèche - Garderie - Préscolaire - Primaire - Collège',
        'adresse'   => "Avenue de l'ORSTOM n°07, Château d'eau",
        'tel'       => 'Tel : 06 884 14 30',
    ];

    $cheminLogo = __DIR__ . '/logo_csha.jpeg';
    $pdf = new BulletinPDF($cheminLogo);

    $pdf->ajouterBulletinMaternelle(
        $ecole,
        $eleve,
        (string)$classeInfo['classe_libelle'],
        (string)$annee_active['libelle'],
        $donnees['competences'] ?? [],
        $donnees['evaluations'] ?? [],
        $donnees['resultats'] ?? [],
        $donnees['appreciations'] ?? [],
        'Fait à Brazzaville, le ' . date('d/m/Y'),
        'Henriette BADIA'
    );

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    $nomFichier = 'bulletin_creche_prescolaire_' . $id_eleve . '_' . $annee_active['id_annee'] . '.pdf';
    $pdf->Output('I', $nomFichier);
    exit;

} catch (Throwable $e) {
    http_response_code(500);
    exit('Impossible de générer le bulletin crèche / préscolaire.');
}
