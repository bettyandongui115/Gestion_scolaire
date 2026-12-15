<?php
// ajax_get_param.php - Récupérer un paramètre de paie

require_once 'database.php';
session_start();

$id = (int)($_GET['id'] ?? 0);

if($id > 0) {
    $stmt = $pdo->prepare("SELECT * FROM parametres_paie WHERE id_param = ?");
    $stmt->execute([$id]);
    $param = $stmt->fetch();
    
    if($param) {
        echo json_encode($param);
    } else {
        echo json_encode(['error' => 'Paramètre non trouvé']);
    }
} else {
    echo json_encode(['error' => 'ID invalide']);
}
?>