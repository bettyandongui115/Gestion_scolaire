<?php
/**
 * bulletin_primaire_mensuel_pdf.php
 * Génère le bulletin PRIMAIRE d'UNE SEULE période (mensuel Octobre,
 * mensuel Novembre… ou annuel Examen de passage) — une ligne unique,
 * au format "bulletin primaire" (points bruts, pas de moyenne /20).
 *
 * Modes :
 * - Individuel : id_eleve + id_periode
 * - Classe     : id_classe + id_periode (tous les élèves de la classe)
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
 * PARAMÈTRES
 * ============================================================ */
$id_eleve           = (int)($_GET['id_eleve'] ?? 0);
$id_classe_demande  = (int)($_GET['id_classe'] ?? 0);
$id_periode         = (int)($_GET['id_periode'] ?? 0);

$mode_classe = ($id_eleve <= 0 && $id_classe_demande > 0);

if ($mode_classe && $id_classe_demande <= 0) {
    http_response_code(400);
    exit('Classe non spécifiée.');
}
if (!$mode_classe && $id_eleve <= 0) {
    http_response_code(400);
    exit('Élève non spécifié.');
}
if ($id_periode <= 0) {
    http_response_code(400);
    exit('Période non spécifiée.');
}

try {
    /* ============================================================
     * ANNÉE ACTIVE + PÉRIODE
     * ============================================================ */
    $stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1 ORDER BY id_annee DESC LIMIT 1");
    $annee_active = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$annee_active) {
        exit('Aucune année scolaire active.');
    }
    $id_annee = (int)$annee_active['id_annee'];

    $stmt = $pdo->prepare("
        SELECT id_periode, libelle, type, date_debut, date_fin
        FROM periodes
        WHERE id_periode = ? AND id_annee = ?
        LIMIT 1
    ");
    $stmt->execute([$id_periode, $id_annee]);
    $periode = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$periode) {
        exit('Période introuvable pour l\'année active.');
    }
    if (!in_array($periode['type'], ['mensuel', 'annuel'], true)) {
        exit('Cette période n\'est pas une période primaire valide (mensuel ou annuel).');
    }

    $libellePeriodeAffiche = ($periode['type'] === 'annuel')
        ? 'Examen de passage'
        : $periode['libelle'];

    /* ============================================================
     * RÉCUPÉRATION DES ÉLÈVES
     * ============================================================ */
    if ($mode_classe) {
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
            exit('Aucun élève actif trouvé dans cette classe.');
        }
    } else {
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
        if ($id_classe <= 0) {
            exit('Classe invalide.');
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

        $eleves = [$eleve];
    }

    /* ============================================================
     * DONNÉES BULLETIN PAR ÉLÈVE (une seule ligne)
     * ============================================================ */
    $bulletins = [];
    foreach ($eleves as $eleve) {
        $donnees = recupererBulletinPrimaireMensuel(
            $pdo,
            (int)$eleve['id_eleve'],
            $id_classe,
            $id_annee,
            $id_periode
        );
        if (is_array($donnees) && !empty($donnees['lignes'])) {
            $bulletins[] = [
                'eleve'   => $eleve,
                'donnees' => $donnees,
            ];
        }
    }

    if (empty($bulletins)) {
        exit('Aucun bulletin généré pour cette période. Générez d\'abord le bulletin mensuel depuis la page de génération.');
    }

    $ecole = [
        'nom1'      => 'CENTRE SCOLAIRE',
        'nom2'      => 'HENRI ASNATH',
        'direction' => 'Direction des études',
        'filieres'  => 'Crèche - Garderie - Préscolaire - Primaire - Collège - Lycée',
        'adresse'   => "Avenue de l'ORSTOM n°07, Château d'eau",
        'tel'       => 'Tel : 06 884 14 30',
    ];

    /* ============================================================
     * GÉNÉRATION PDF
     * ============================================================ */
    $cheminLogo = __DIR__ . '/logo_csha.jpeg';
    $pdf = new BulletinPDF($cheminLogo, 'P', 'mm', 'A4');
    $pdf->SetMargins(10, 10, 10);
    $pdf->SetAutoPageBreak(true, 10);

    $titrePeriode = ($periode['type'] === 'annuel') ? 'Examen de passage' : $periode['libelle'];

    foreach ($bulletins as $bulletin) {
        $pdf->ajouterBulletinPrimaireAnnuel(
            $ecole, $bulletin['eleve'],
            $classeLabel,
            (string)$annee_active['libelle'],
            $bulletin['donnees']['matieres'] ?? [],
            $bulletin['donnees']['lignes'],       // ← une seule ligne (le mois choisi)
            'Fait à Brazzaville, le ' . date('d/m/Y'),
            'Henriette BADIA',
            $titrePeriode                         // ← titre de la période
        );
    }

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    if ($mode_classe) {
        $nomFichier = 'bulletin_primaire_' . $periode['type'] . '_' . preg_replace('/[^A-Za-z0-9]/', '_', $periode['libelle']) . '_classe_' . $id_classe . '.pdf';
    } else {
        $nomFichier = 'bulletin_primaire_' . $periode['type'] . '_' . preg_replace('/[^A-Za-z0-9]/', '_', $periode['libelle']) . '_eleve_' . $id_eleve . '.pdf';
    }

    $pdf->Output('I', $nomFichier);
    exit;

} catch (Throwable $e) {
    http_response_code(500);
    exit('Impossible de générer le bulletin primaire mensuel.');
}