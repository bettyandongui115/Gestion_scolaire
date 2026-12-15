<?php
// ajax_get_heures_presence.php
session_start();
if (!isset($_SESSION['user_id'])) die(json_encode(['success' => false, 'message' => 'Non autorisé']));

require_once 'database.php'; // connexion PDO
require_once 'calcul_paie.php';

$id_utilisateur = (int)($_GET['id_utilisateur'] ?? 0);
$mois = (int)($_GET['mois'] ?? 0);
$annee = (int)($_GET['annee'] ?? 0);
$type = $_GET['type'] ?? null; // 'enseignant' ou 'personnel'

if ($id_utilisateur <= 0 || $mois <= 0 || $annee <= 0) {
    echo json_encode(['success' => false, 'message' => 'Paramètres invalides']);
    exit;
}

// Si possible, utiliser le moteur centralisé de calcul pour cohérence
try {
    if ($type) {
        $resultat = calculerPaieEmploye($id_utilisateur, $type, $mois, $annee, $pdo);
        if ($resultat) {
            // Pour les enseignants prestataires/vacataires, renvoyer heures validées
            if (($resultat['type_contrat'] ?? '') === 'PRESTATAIRE') {
                $heures = (float)($resultat['heures_validees'] ?? 0);
                $jours = (int)0; // non fourni par ce calcul précis
                echo json_encode(['success' => true, 'heures' => $heures, 'jours' => $jours, 'detail' => $resultat]);
                exit;
            }

            // Pour les contrats fixes, fournir heures totales informatives et jours
            $detail = getHeuresTravailleesJournalieres($pdo, $id_utilisateur, $type, $mois, $annee);
            $heures = (float)($detail['heures_travaillees'] ?? 0);
            $jours = (int)($detail['jours_presents'] ?? 0);
            echo json_encode(['success' => true, 'heures' => $heures, 'jours' => $jours, 'detail' => $detail, 'paie' => $resultat]);
            exit;
        }
    }
} catch (Exception $e) {
    // Continuer sur fallback
}

// Fallback : calcul simple depuis la table presences (compatibilité)
$stmt = $pdo->prepare("SELECT SUM(heures) as total FROM presences 
    WHERE id_utilisateur = ? AND mois = ? AND annee = ? AND statut = 'present'");
$stmt->execute([$id_utilisateur, $mois, $annee]);
$heures = (float)($stmt->fetch()['total'] ?? 0);

$stmt = $pdo->prepare("SELECT COUNT(DISTINCT date_jour) as jours FROM presences 
    WHERE id_utilisateur = ? AND mois = ? AND annee = ? AND statut = 'present'");
$stmt->execute([$id_utilisateur, $mois, $annee]);
$jours = (int)($stmt->fetch()['jours'] ?? 0);

echo json_encode([
    'success' => true,
    'heures' => $heures,
    'jours' => $jours
]);