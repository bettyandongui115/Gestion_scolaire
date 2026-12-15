<?php
// fonctions.php - À la racine de CSHA/
require_once 'database.php';

function getDernieresAnnonces($limite = 3) {
    global $pdo;
    try {
        $stmt = $pdo->prepare("
            SELECT a.*, u.nom, u.prenom 
            FROM annonces a
            LEFT JOIN utilisateurs u ON a.publie_par = u.id_utilisateur
            ORDER BY a.date_publication DESC
            LIMIT ?
        ");
        $stmt->execute([$limite]);
        return $stmt->fetchAll();
    } catch(PDOException $e) {
        return [];
    }
}

function getStatsEcole() {
    global $pdo;
    try {
        $stats = [];
        $stmt = $pdo->query("SELECT COUNT(*) as total FROM eleves WHERE statut = 'ACTIF'");
        $stats['total_eleves'] = $stmt->fetch()['total'] ?? 0;
        
        $stmt = $pdo->query("SELECT COUNT(*) as total FROM classes");
        $stats['total_classes'] = $stmt->fetch()['total'] ?? 0;
        
        $stmt = $pdo->query("SELECT ROUND(AVG(moyenne_generale) * 5) as taux FROM bulletins WHERE moyenne_generale IS NOT NULL");
        $result = $stmt->fetch();
        $stats['taux_reussite'] = $result['taux'] ?? 98;
        
        return $stats;
    } catch(PDOException $e) {
        return ['total_eleves' => 0, 'total_classes' => 0, 'taux_reussite' => 0];
    }
}
?>