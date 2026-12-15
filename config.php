<?php
// config.php - Configuration globale et inclusions communes

// Gestion des erreurs en développement
error_reporting(E_ALL);
ini_set('display_errors', 1);

// Fuseau horaire
date_default_timezone_set('Africa/Abidjan');

// Inclusion du gestionnaire de session
require_once __DIR__ . '/core/SessionManager.php';

// Initialisation de la session
SessionManager::init();

// Vérification de l'authentification pour toutes les pages sauf login et logout
$current_page = basename($_SERVER['PHP_SELF']);
$public_pages = ['login.php', 'logout.php', 'acces_refuse.php'];

if (!in_array($current_page, $public_pages)) {
    SessionManager::requireAuth();
}

// Inclusion de la base de données
require_once __DIR__ . '/database.php';

// Fonctions globales utiles
function formatMontant($montant) {
    return number_format($montant, 0, ',', ' ') . ' FCFA';
}

function formatDate($date) {
    if (empty($date)) return '-';
    return date('d/m/Y H:i', strtotime($date));
}

function getBadgeStatut($statut) {
    $badges = [
        'valide' => '<span class="badge badge-success">Payé</span>',
        'impaye' => '<span class="badge badge-danger">Impayé</span>',
        'partiel' => '<span class="badge badge-warning">Partiel</span>',
        'annule' => '<span class="badge badge-secondary">Annulé</span>',
        'en_attente' => '<span class="badge badge-warning">En attente</span>',
        'payee' => '<span class="badge badge-success">Payé</span>',
        'en_attente' => '<span class="badge badge-warning">En attente</span>',
        'partielle' => '<span class="badge badge-warning">Partielle</span>'
    ];
    return $badges[$statut] ?? '<span class="badge badge-secondary">' . $statut . '</span>';
}
?>