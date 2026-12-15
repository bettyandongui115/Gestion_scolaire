<?php
// get_dashboard_url.php - Fonction centralisée pour les URLs de tableau de bord
// Cette fonction résout les problèmes de confusion de redirection

function getDashboardUrl($role_nom = null, $type_utilisateur = null) {
    // Si les paramètres ne sont pas fournis, utiliser la session
    if ($role_nom === null) {
        $role_nom = $_SESSION['role_nom'] ?? '';
    }
    if ($type_utilisateur === null) {
        $type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
    }
    
    // Normaliser le nom du rôle en majuscules
    $role_nom = strtoupper($role_nom);
    
    // Mapping unifié des rôles vers leurs tableaux de bord
    $dashboard_map = [
        'DAF' => 'admin_daf.php',
        'DG' => 'admin_dg.php',
        'DGA' => 'admin_dg.php',
        'PROMOTEUR' => 'admin.php',
        'COMPTABLE' => 'admin_comptable.php',
        'GESTIONNAIRE' => 'gestionnaire_dashboard.php',
        'DIRECTEUR_ETUDES' => 'admin_directeur_etudes.php',
        'ADMIN' => 'admin.php',
        'ENSEIGNANT' => 'admin_enseignant_dashboard.php',
        'SUPERVISEUR' => 'admin_superviseur.php',
        'RESPONSABLE' => 'admin_responsable_dashboard.php',
        'SURVEILLANT' => 'admin_surveillant.php'
    ];
    
    // Cas spécial pour les élèves et parents
    if ($type_utilisateur === 'eleve') {
        return 'eleve_dashboard.php';
    }
    if ($type_utilisateur === 'parent') {
        return 'parent_dashboard.php';
    }
    
    // Retourner l'URL du tableau de bord ou admin.php par défaut
    return $dashboard_map[$role_nom] ?? 'admin.php';
}

// Fonction pour rediriger directement vers le bon tableau de bord
function redirectToDashboard($role_nom = null, $type_utilisateur = null) {
    $url = getDashboardUrl($role_nom, $type_utilisateur);
    header('Location: ' . $url);
    exit;
}

// Fonction pour vérifier si un rôle a accès à une page spécifique
function checkPageAccess($required_roles, $current_role = null) {
    if ($current_role === null) {
        $current_role = $_SESSION['role_nom'] ?? '';
    }
    
    $current_role = strtoupper($current_role);
    $required_roles = array_map('strtoupper', (array)$required_roles);
    
    return in_array($current_role, $required_roles);
}
?>