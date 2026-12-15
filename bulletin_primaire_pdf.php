<?php
/**
 * bulletin_primaire_pdf.php
 * Génère le bulletin annuel PRIMAIRE à partir des données de la base.
 * Supporte deux modes :
 * - Mode individuel : bulletin d'un seul élève (id_eleve requis)
 * - Mode classe : tous les bulletins de la classe en un seul PDF (id_classe uniquement)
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

/* ============================================================
 * AUTORISATION
 * ============================================================ */
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$user_id = (int)($_SESSION['user_id'] ?? 0);

$roles_autorises = ['DIRECTEUR_ETUDES', 'PROMOTEUR', 'DG', 'DGA'];
$acces_autorise = false;

try {
    if ($type_utilisateur === 'utilisateur') {
        $stmt = $pdo->prepare("
            SELECT r.nom_role
            FROM utilisateurs u
            LEFT JOIN roles r ON u.id_role = r.id_role
            WHERE u.id_utilisateur = ?
            LIMIT 1
        ");
        $stmt->execute([$user_id]);
        $role = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($role && in_array($role['nom_role'], $roles_autorises, true)) {
            $acces_autorise = true;
        }
    } elseif ($type_utilisateur === 'personnel') {
        $stmt = $pdo->prepare("
            SELECT r.nom_role
            FROM personnel_administratif p
            LEFT JOIN roles r ON p.id_role = r.id_role
            WHERE p.id_personnel = ? AND p.actif = 1
            LIMIT 1
        ");
        $stmt->execute([$user_id]);
        $role = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($role && in_array($role['nom_role'], $roles_autorises, true)) {
            $acces_autorise = true;
        }
    }
} catch (Throwable $e) {
    http_response_code(500);
    exit('Erreur lors de la vérification des autorisations.');
}

if (!$acces_autorise) {
    header('Location: acces_refuse.php');
    exit;
}

/* ============================================================
 * PARAMÈTRES ET DÉTECTION DU MODE
 * ============================================================ */
$id_eleve = (int)($_GET['id_eleve'] ?? 0);
$id_classe_demande = (int)($_GET['id_classe'] ?? 0);

// Mode : bulletin individuel ou tous les bulletins de la classe
$mode_classe = ($id_eleve <= 0 && $id_classe_demande > 0);

if ($mode_classe) {
    // Mode classe : générer tous les bulletins de la classe
    if ($id_classe_demande <= 0) {
        http_response_code(400);
        exit('Classe non spécifiée.');
    }
} else {
    // Mode individuel : bulletin d'un seul élève
    if ($id_eleve <= 0) {
        http_response_code(400);
        exit('Élève non spécifié.');
    }
}

try {
    $stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1 ORDER BY id_annee DESC LIMIT 1");
    $annee_active = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$annee_active) {
        exit('Aucune année scolaire active.');
    }

    if ($mode_classe) {
        // Mode classe : récupérer tous les élèves de la classe
        $id_classe = $id_classe_demande;
        
        if (detecterCycleClasse($pdo, $id_classe) !== 'PRIMAIRE') {
            exit('Ce bulletin PDF est réservé au cycle primaire.');
        }

        $stmt = $pdo->prepare("
            SELECT c.libelle AS classe_libelle, n.libelle AS niveau_libelle
            FROM classes c
            JOIN niveaux n ON n.id_niveau = c.id_niveau
            WHERE c.id_classe = ?
            LIMIT 1
        ");
        $stmt->execute([$id_classe]);
        $classeInfo = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$classeInfo) {
            exit('Classe introuvable.');
        }

        $classeLabel = ($classeInfo['classe_libelle'] ?? '') . ' (' . ($classeInfo['niveau_libelle'] ?? '') . ')';

        // Récupérer tous les élèves actifs de la classe
        $stmt = $pdo->prepare("
            SELECT e.*
            FROM eleves e
            JOIN inscriptions i ON i.id_eleve = e.id_eleve
            WHERE i.id_classe = ? AND i.id_annee = ? AND e.statut = 'ACTIF'
            ORDER BY e.nom, e.prenom
        ");
        $stmt->execute([$id_classe, (int)$annee_active['id_annee']]);
        $eleves = $stmt->fetchAll();

        if (empty($eleves)) {
            exit('Aucun élève actif trouvé dans cette classe.');
        }

    } else {
        // Mode individuel : bulletin d'un seul élève
        $stmt = $pdo->prepare("
            SELECT e.*, COALESCE(i.id_classe, e.id_classe) AS id_classe
            FROM eleves e
            LEFT JOIN inscriptions i ON i.id_eleve = e.id_eleve
            WHERE e.id_eleve = ?
            ORDER BY i.id_annee DESC
            LIMIT 1
        ");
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

        if (detecterCycleClasse($pdo, $id_classe) !== 'PRIMAIRE') {
            exit('Ce bulletin PDF est réservé au cycle primaire.');
        }

        $stmt = $pdo->prepare("
            SELECT c.libelle AS classe_libelle, n.libelle AS niveau_libelle
            FROM classes c
            JOIN niveaux n ON n.id_niveau = c.id_niveau
            WHERE c.id_classe = ?
            LIMIT 1
        ");
        $stmt->execute([$id_classe]);
        $classeInfo = $stmt->fetch(PDO::FETCH_ASSOC);

        $classeLabel = ($classeInfo['classe_libelle'] ?? '') . ' (' . ($classeInfo['niveau_libelle'] ?? '') . ')';

        $eleves = [$eleve]; // Mettre l'élève dans un tableau pour unifier le traitement
    }

    // Récupérer les données de bulletins pour tous les élèves
    $bulletins = [];
    foreach ($eleves as $eleve) {
        $donnees = recupererBulletinsPrimaireAnnee($pdo, $eleve['id_eleve'], $id_classe, (int)$annee_active['id_annee']);
        if (is_array($donnees) && !empty($donnees['lignes'])) {
            $bulletins[] = [
                'eleve' => $eleve,
                'donnees' => $donnees
            ];
        }
    }
    
    if (empty($bulletins)) {
        if ($mode_classe) {
            exit('Aucun bulletin généré pour les élèves de cette classe.');
        } else {
            exit('Aucun bulletin généré pour cet élève sur l\'année scolaire active.');
        }
    }

    $ecole = [
        'nom1'      => 'CENTRE SCOLAIRE',
        'nom2'      => 'HENRI ASNATH',
        'direction' => 'Direction des études',
        'filieres'  => 'Crèche - Garderie - Préscolaire - Primaire - Collège',
        'adresse'   => "Avenue de l'ORSTOM n°07, Château d'eau",
        'tel'       => 'Tel : 06 884 14 30',
    ];

    /* ========================================================
     * GÉNÉRATION DU PDF (Orientation paysage "L" recommandé pour bulletins larges)
     * ======================================================== */
    $cheminLogo = __DIR__ . '/logo_csha.jpeg';
    
    // Si l'affichage contient de nombreuses colonnes, privilégier le format 'L' (Landscape/Paysage)
    $pdf = new BulletinPDF($cheminLogo, 'P', 'mm', 'A4');
    $pdf->SetMargins(10, 10, 10);
    $pdf->SetAutoPageBreak(true, 10);

    // Générer un bulletin pour chaque élève
    foreach ($bulletins as $bulletin) {
        $pdf->ajouterBulletinPrimaireAnnuel(
            $ecole,
            $bulletin['eleve'],
            $classeLabel,
            (string)$annee_active['libelle'],
            $bulletin['donnees']['matieres'] ?? [],
            $bulletin['donnees']['lignes'],
            'Fait à Brazzaville, le ' . date('d/m/Y'),
            'Henriette BADIA'
        );
    }

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    if ($mode_classe) {
        $nomFichier = 'bulletins_primaire_classe_' . $id_classe . '_' . $annee_active['id_annee'] . '.pdf';
    } else {
        $nomFichier = 'bulletin_primaire_' . $id_eleve . '_' . $annee_active['id_annee'] . '.pdf';
    }
    
    $pdf->Output('I', $nomFichier);
    exit;

} catch (Throwable $e) {
    http_response_code(500);
    exit('Impossible de générer le bulletin primaire.');
}