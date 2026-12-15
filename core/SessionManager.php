<?php
// core/SessionManager.php - Gestion améliorée des sessions et redirections

class SessionManager {
    
    /**
     * Initialise la session et vérifie l'authentification
     */
    public static function init() {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
    }
    
    /**
     * Vérifie si l'utilisateur est connecté, sinon redirige vers login
     */
    public static function requireAuth() {
        self::init();
        if (!isset($_SESSION['user_id'])) {
            $_SESSION['redirect_after_login'] = $_SERVER['REQUEST_URI'];
            header('Location: login.php');
            exit;
        }
    }
    
    /**
     * Récupère l'URL du tableau de bord approprié selon le rôle
     */
    public static function getDashboardUrl() {
        $role_nom = $_SESSION['role_nom'] ?? '';
        $type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
        
        // Mapping des rôles vers leurs tableaux de bord
        $dashboard_map = [
            'DAF' => 'admin_daf.php',
            'DG' => 'admin_daf.php',
            'DGA' => 'admin_daf.php',
            'PROMOTEUR' => 'promoteur_dashboard.php',
            'COMPTABLE' => 'admin_comptable.php',
            'GESTIONNAIRE' => 'gestionnaire_dashboard.php',
            'DIRECTEUR_ETUDES' => 'directeur_dashboard.php',
            'ADMIN' => 'admin.php',
            'ENSEIGNANT' => 'admin_enseignant_dashboard.php',
            'SUPERVISEUR' => 'admin_superviseur.php'
        ];
        
        return $dashboard_map[$role_nom] ?? 'gestionnaire_dashboard.php';
    }
    
    /**
     * Redirige vers le tableau de bord approprié
     */
    public static function redirectToDashboard() {
        $dashboard = self::getDashboardUrl();
        header('Location: ' . $dashboard);
        exit;
    }
    
    /**
     * Vérifie les permissions d'accès selon les rôles autorisés
     */
    public static function checkAccess($roles_autorises) {
        self::requireAuth();
        
        $role_nom = strtoupper($_SESSION['role_nom'] ?? '');
        
        if (!in_array($role_nom, $roles_autorises)) {
            header('Location: acces_refuse.php');
            exit;
        }
    }
    
    /**
     * Détermine si l'utilisateur peut voir les montants financiers
     */
    public static function canViewAmounts() {
        $role_nom = strtoupper($_SESSION['role_nom'] ?? '');
        $roles_financiers = ['DAF', 'COMPTABLE', 'ADMIN', 'DIRECTEUR_ETUDES', 'DG', 'DGA', 'PROMOTEUR'];
        return in_array($role_nom, $roles_financiers);
    }
    
    /**
     * Récupère les informations de l'utilisateur connecté
     */
    public static function getUser() {
        if (!isset($_SESSION['user_id'])) {
            return null;
        }
        
        global $pdo;
        $user_id = (int)$_SESSION['user_id'];
        $type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
        
        if ($type_utilisateur === 'utilisateur') {
            $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ? LIMIT 1");
        } else {
            $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ? AND actif = 1 LIMIT 1");
        }
        
        $stmt->execute([$user_id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }
    
    /**
     * Définit l'URL de retour après une action
     */
    public static function setReturnUrl($url) {
        $_SESSION['return_url'] = $url;
    }
    
    /**
     * Récupère et nettoie l'URL de retour
     */
    public static function getReturnUrl($default = null) {
        $url = $_SESSION['return_url'] ?? $default;
        unset($_SESSION['return_url']);
        return $url;
    }
    
    /**
     * Définit un message flash
     */
    public static function setFlash($type, $message) {
        $_SESSION['flash_' . $type] = $message;
    }
    
    /**
     * Récupère et nettoie un message flash
     */
    public static function getFlash($type) {
        $message = $_SESSION['flash_' . $type] ?? null;
        unset($_SESSION['flash_' . $type]);
        return $message;
    }
    
    /**
     * Détruit la session
     */
    public static function destroy() {
        $_SESSION = [];
        session_destroy();
    }
}