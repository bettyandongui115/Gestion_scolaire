<?php
// get_archive_details.php - API pour récupérer les détails d'une archive
session_start();

// Vérifier si l'utilisateur est connecté
if(!isset($_SESSION['user_id'])) {
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Non connecté']);
    exit;
}

require_once 'database.php';

// Vérifier que l'utilisateur est le promoteur
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';
$user_id = $_SESSION['user_id'];

$acces_autorise = false;

if($type_utilisateur == 'utilisateur') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role 
        FROM utilisateurs u 
        JOIN roles r ON u.id_role = r.id_role 
        WHERE u.id_utilisateur = ?
    ");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch();
    
    if($role && $role['nom_role'] === 'PROMOTEUR') {
        $acces_autorise = true;
    }
}

if(!$acces_autorise) {
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Accès non autorisé']);
    exit;
}

// Récupérer l'ID de l'archive
$id_archive = (int)($_GET['id'] ?? 0);

if($id_archive <= 0) {
    header('Content-Type: application/json');
    echo json_encode(['error' => 'ID archive invalide']);
    exit;
}

try {
    // Récupérer l'archive
    $stmt = $pdo->prepare("SELECT * FROM archives WHERE id_archive = ?");
    $stmt->execute([$id_archive]);
    $archive = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if(!$archive) {
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Archive introuvable']);
        exit;
    }
    
    // Décoder les données JSON
    $data_json = json_decode($archive['data_json'], true);
    
    // Ajouter le type d'archive à la réponse
    $data_json['type_archive'] = $archive['type_archive'];
    $data_json['id_archive'] = $archive['id_archive'];
    $data_json['raison'] = $archive['raison'];
    $data_json['date_archive'] = $archive['date_archive'];
    
    header('Content-Type: application/json');
    echo json_encode($data_json);
    
} catch(PDOException $e) {
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Erreur : ' . $e->getMessage()]);
}
?>