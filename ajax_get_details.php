<?php
// ajax_get_details.php
session_start();
if(!isset($_SESSION['user_id'])) {
    echo json_encode(['error' => 'Non authentifié']);
    exit;
}

require_once 'database.php';

$id_eleve = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($id_eleve <= 0) {
    echo json_encode(['error' => 'ID invalide']);
    exit;
}

try {
    // Récupérer les informations de l'élève
    $stmt = $pdo->prepare("SELECT * FROM eleves WHERE id_eleve = ?");
    $stmt->execute([$id_eleve]);
    $eleve = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$eleve) {
        echo json_encode(['error' => 'Élève non trouvé']);
        exit;
    }
    
    // Récupérer toutes les inscriptions
    $stmt = $pdo->prepare("
        SELECT i.*, c.nom_classe, c.niveau 
        FROM inscriptions i
        LEFT JOIN classes c ON i.id_classe = c.id_classe
        WHERE i.id_eleve = ?
        ORDER BY i.date_inscription DESC
    ");
    $stmt->execute([$id_eleve]);
    $inscriptions = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Récupérer tous les paiements
    $stmt = $pdo->prepare("
        SELECT * FROM paiements 
        WHERE id_eleve = ?
        ORDER BY date_paiement DESC
    ");
    $stmt->execute([$id_eleve]);
    $paiements = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    echo json_encode([
        'eleve' => $eleve,
        'inscriptions' => $inscriptions,
        'paiements' => $paiements
    ]);
    
} catch (PDOException $e) {
    echo json_encode(['error' => $e->getMessage()]);
}
?>