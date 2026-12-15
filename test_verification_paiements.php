<?php
// test_verification_paiements.php - Test de la fonction de vérification des paiements
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';
require_once 'bulletins_fonctions.php';

// ===== VÉRIFICATION DES AUTORISATIONS =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';

// Seuls les administrateurs peuvent exécuter ce test
$roles_autorises = ['DIRECTEUR_ETUDES', 'PROMOTEUR', 'DG', 'DGA', 'DAF'];
$acces_autorise = in_array($role_nom, $roles_autorises);

if (!$acces_autorise) {
    die("Accès refusé. Ce test est réservé aux administrateurs.");
}

// ===== RÉCUPÉRATION DE L'ANNÉE ACTIVE =====
$stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1 LIMIT 1");
$annee_active = $stmt->fetch();

if (!$annee_active) {
    die("Aucune année scolaire active.");
}

$id_annee = (int)$annee_active['id_annee'];

// ===== TEST DE LA FONCTION =====
echo "<h1>Test de vérification des paiements</h1>";
echo "<p>Année scolaire : " . htmlspecialchars($annee_active['libelle']) . "</p>";

// Récupérer quelques parents pour tester
$stmt = $pdo->query("
    SELECT DISTINCT p.id_parent, p.nom, p.prenom
    FROM parents_tuteurs p
    JOIN eleves_parents ep ON ep.id_parent = p.id_parent
    JOIN inscriptions i ON i.id_eleve = ep.id_eleve
    WHERE i.id_annee = $id_annee
    LIMIT 5
");
$parents = $stmt->fetchAll();

if (empty($parents)) {
    echo "<p>Aucun parent trouvé pour tester.</p>";
} else {
    echo "<h2>Résultats des tests</h2>";
    echo "<table border='1' cellpadding='10'>";
    echo "<tr><th>Parent</th><th>À jour</th><th>Détails</th></tr>";
    
    foreach ($parents as $parent) {
        $resultat = verifierPaiementsParent($pdo, $parent['id_parent'], $id_annee);
        
        echo "<tr>";
        echo "<td>" . htmlspecialchars($parent['prenom'] . ' ' . $parent['nom']) . "</td>";
        echo "<td>" . ($resultat['a_jour'] ? '<span style="color:green">OUI</span>' : '<span style="color:red">NON</span>') . "</td>";
        echo "<td>";
        
        if (!empty($resultat['details'])) {
            echo "<ul>";
            foreach ($resultat['details'] as $detail) {
                echo "<li>";
                echo "<strong>" . htmlspecialchars($detail['eleve']['prenom'] . ' ' . $detail['eleve']['nom']) . "</strong>: ";
                echo $detail['a_jour'] ? '<span style="color:green">À jour</span>' : '<span style="color:red">Non à jour</span>';
                if (!empty($detail['mois_impayes'])) {
                    echo " (Mois impayés : " . implode(', ', $detail['mois_impayes']) . ")";
                }
                echo "</li>";
            }
            echo "</ul>";
        } else {
            echo "Aucun détail disponible";
        }
        
        echo "</td>";
        echo "</tr>";
    }
    
    echo "</table>";
}

echo "<p><a href='admin_directeur_etudes.php'>Retour au tableau de bord</a></p>";
?>