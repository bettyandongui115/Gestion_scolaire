<?php
// sidebar_admin_content.php
// Contenu dynamique de la sidebar selon le rôle de l'utilisateur connecté
// Variables attendues : $role_nom, $stats, $non_lus, $current_page

if (!isset($role_nom)) $role_nom = '';
if (!isset($non_lus)) $non_lus = 0;
if (!isset($current_page)) $current_page = basename($_SERVER['PHP_SELF']);

if (!isset($stats)) {
    $stats = ['eleves' => 0, 'classes' => 0, 'enseignants' => 0];
}

// Helper : retourne 'active' si le fichier courant correspond
if (!function_exists('navActive')) {
    function navActive($page, $current_page) {
        return ($current_page === $page) ? 'active' : '';
    }
}

// Helper : vérifie si le rôle fait partie de la liste
if (!function_exists('roleIn')) {
    function roleIn($role_nom, array $roles) {
        return in_array($role_nom, $roles, true);
    }
}

// =========================================================
// GROUPES DE RÔLES
// =========================================================
// Direction générale (accès large)
$ROLES_DIRECTION = ['PROMOTEUR', 'DG', 'DGA', 'DAF'];

// Direction + DAF (accès financier/admin étendu)
$ROLES_ADMIN = ['PROMOTEUR', 'DG', 'DGA', 'DAF'];

// Pédagogie (Direction des Études + direction générale)
$ROLES_PEDAGOGIE = ['DIRECTEUR_ETUDES'];

// =========================================================
// LIEN DU TABLEAU DE BORD SELON LE RÔLE
// =========================================================
$lien_dashboard_role = 'admin.php';
switch ($role_nom) {
    case 'PROMOTEUR':               $lien_dashboard_role = 'admin.php'; break;
    case 'DG':                      $lien_dashboard_role = 'admin_dg.php'; break;
    case 'DGA':                     $lien_dashboard_role = 'admin_dg.php'; break;
    case 'DAF':                     $lien_dashboard_role = 'admin_daf.php'; break;
    case 'DIRECTEUR_ETUDES':        $lien_dashboard_role = 'admin_directeur_etudes.php'; break;
    case 'RESPONSABLE_PEDAGOGIQUE': $lien_dashboard_role = 'admin_responsable_dashboard.php'; break;
    case 'SURVEILLANT_GENERAL':     $lien_dashboard_role = 'admin_surveillant_general.php'; break;
    case 'COMPTABLE':               $lien_dashboard_role = 'admin_comptable.php'; break;
    case 'GESTIONNAIRE':
    case 'CAISSE':                  $lien_dashboard_role = 'gestionnaire_dashboard.php'; break;
    case 'SUPERVISEUR':             $lien_dashboard_role = 'admin_superviseur.php'; break;
    default:                        $lien_dashboard_role = 'admin.php';
}
?>

<style>
.sidebar-link {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 10px 14px;
    border-radius: 10px;
    text-decoration: none;
    font-size: 0.875rem;
    font-weight: 500;
    color: rgba(255,255,255,0.65);
    transition: all 0.2s ease;
    margin-bottom: 2px;
}
.sidebar-link:hover {
    background: rgba(255,255,255,0.06);
    color: #FFFFFF;
}
.sidebar-link.active {
    background: rgba(212, 175, 55, 0.15);
    color: #D4AF37;
    border-left: 3px solid #D4AF37;
}
.sidebar-link i.sidebar-icon {
    width: 20px;
    text-align: center;
    font-size: 0.95rem;
}
.sidebar-link .badge-sidebar {
    margin-left: auto;
    background: rgba(212, 175, 55, 0.2);
    color: #E8C860;
    font-size: 0.65rem;
    padding: 2px 10px;
    border-radius: 20px;
}
.sidebar-link .badge-sidebar.danger {
    background: #DC2626;
    color: #FFFFFF;
}
.sidebar-label {
    color: rgba(212, 175, 55, 0.7);
    font-size: 0.65rem;
    letter-spacing: 0.15em;
    text-transform: uppercase;
    font-weight: 700;
    padding: 8px 14px;
    margin-top: 12px;
}
</style>

<!-- ===== MENU PRINCIPAL ===== -->
<p class="sidebar-label">Menu principal</p>

<a href="<?= htmlspecialchars($lien_dashboard_role) ?>" class="sidebar-link <?= navActive($lien_dashboard_role, $current_page) ?>">
    <i class="fas fa-home sidebar-icon"></i> Tableau de bord
</a>

<?php if (roleIn($role_nom, $ROLES_PEDAGOGIE)): ?>
<a href="liste_eleves.php" class="sidebar-link <?= navActive('liste_eleves.php', $current_page) ?>">
    <i class="fas fa-users sidebar-icon"></i>
    <span class="flex-grow-1">Élèves</span>
    <?php if (!empty($stats['eleves'])): ?>
        <span class="badge-sidebar"><?= (int)$stats['eleves'] ?></span>
    <?php endif; ?>
</a>
<?php endif; ?>

<?php if (roleIn($role_nom, $ROLES_ADMIN)): ?>
<a href="admin_annees_scolaires.php" class="sidebar-link <?= navActive('admin_annees_scolaires.php', $current_page) ?>">
    <i class="fas fa-calendar-alt sidebar-icon"></i> Années scolaires
</a>
<?php endif; ?>

<!-- ===== PÉDAGOGIE ===== -->
<?php if (roleIn($role_nom, $ROLES_PEDAGOGIE)): ?>
<p class="sidebar-label">Pédagogie</p>

<a href="admin_classes.php" class="sidebar-link <?= navActive('admin_classes.php', $current_page) ?>">
    <i class="fas fa-school sidebar-icon"></i>
    <span class="flex-grow-1">Classes</span>
    <?php if (!empty($stats['classes'])): ?>
        <span class="badge-sidebar"><?= (int)$stats['classes'] ?></span>
    <?php endif; ?>
</a>

<a href="admin_matieres.php" class="sidebar-link <?= navActive('admin_matieres.php', $current_page) ?>">
    <i class="fas fa-book sidebar-icon"></i>
    <span class="flex-grow-1">Matières</span>
</a>

<a href="admin_competences.php" class="sidebar-link <?= navActive('admin_competences.php', $current_page) ?>">
    <i class="fas fa-tasks sidebar-icon"></i>
    <span class="flex-grow-1">Compétences</span>
</a>

<a href="admin_parents.php" class="sidebar-link <?= navActive('admin_parents.php', $current_page) ?>">
    <i class="fas fa-users sidebar-icon"></i> Liste des parents
</a>

<a href="admin_periodes.php" class="sidebar-link <?= navActive('admin_periodes.php', $current_page) ?>">
    <i class="fas fa-calendar-day sidebar-icon"></i> Périodes
</a>
<?php endif; ?>

<!-- ===== NOTES & BULLETINS ===== -->
<?php if (roleIn($role_nom, $ROLES_PEDAGOGIE)): ?>
<p class="sidebar-label">Notes &amp; Bulletins</p>

<a href="saisie_notes_primaire.php" class="sidebar-link <?= navActive('saisie_notes_primaire.php', $current_page) ?>">
    <i class="fas fa-pen-to-square sidebar-icon"></i> Saisie Notes Primaire
</a>

<a href="saisie_notes_prescolaire.php" class="sidebar-link <?= navActive('saisie_notes_prescolaire.php', $current_page) ?>">
    <i class="fas fa-star sidebar-icon"></i> Saisie Compétences
</a>

<a href="saisie_notes_college.php" class="sidebar-link <?= navActive('saisie_notes_college.php', $current_page) ?>">
    <i class="fas fa-graduation-cap sidebar-icon"></i> Saisie Notes Collège/Lycée
</a>

<a href="admin_conduite_eleves.php" class="sidebar-link <?= navActive('admin_conduite_eleves.php', $current_page) ?>">
    <i class="fas fa-user-shield sidebar-icon"></i> Conduite des élèves
</a>

<a href="generation_bulletins.php" class="sidebar-link <?= navActive('generation_bulletins.php', $current_page) ?>">
    <i class="fas fa-file-alt sidebar-icon"></i> Génération Bulletins
</a>

<?php endif; ?>

<!-- ===== VALIDATION & ENVOI (Direction) ===== -->
<?php if (roleIn($role_nom, $ROLES_DIRECTION)): ?>
<a href="admin_validation_bulletins.php" class="sidebar-link <?= navActive('admin_validation_bulletins.php', $current_page) ?>">
    <i class="fas fa-check-circle sidebar-icon"></i>
    <span class="flex-grow-1">Validation Bulletins</span>
</a>

<a href="admin_envoi_bulletins.php" class="sidebar-link <?= navActive('admin_envoi_bulletins.php', $current_page) ?>">
    <i class="fas fa-paper-plane sidebar-icon"></i>
    <span class="flex-grow-1">Envoi Bulletins</span>
</a>

<a href="admin_notifications_parent.php" class="sidebar-link <?= navActive('admin_notifications_parent.php', $current_page) ?>">
    <i class="fas fa-bell sidebar-icon"></i>
    <span class="flex-grow-1">Notifications Parents</span>
    <?php if (!empty($stats['notifications_non_lues'])): ?>
        <span class="badge-sidebar danger"><?= (int)$stats['notifications_non_lues'] ?></span>
    <?php endif; ?>
</a>
<?php endif; ?>

<!-- ===== GESTION DES COMPTES (Direction uniquement) ===== -->
<?php if (roleIn($role_nom, $ROLES_DIRECTION)): ?>
<p class="sidebar-label">Gestion des comptes</p>

<a href="admin_utilisateurs.php" class="sidebar-link <?= navActive('admin_utilisateurs.php', $current_page) ?>">
    <i class="fas fa-user-cog sidebar-icon"></i>
    <span class="flex-grow-1">Utilisateurs</span>
    <?php if (!empty($stats['utilisateurs'])): ?>
        <span class="badge-sidebar"><?= (int)$stats['utilisateurs'] ?></span>
    <?php endif; ?>
</a>

<a href="admin_dg_personnel.php" class="sidebar-link <?= navActive('admin_dg_personnel.php', $current_page) ?>">
    <i class="fas fa-user-tie sidebar-icon"></i>
    <span class="flex-grow-1">Personnel administratif</span>
    <?php if (!empty($stats['personnel'])): ?>
        <span class="badge-sidebar"><?= (int)$stats['personnel'] ?></span>
    <?php endif; ?>
</a>

<a href="admin_enseignants.php" class="sidebar-link <?= navActive('admin_enseignants.php', $current_page) ?>">
    <i class="fas fa-chalkboard-teacher sidebar-icon"></i>
    <span class="flex-grow-1">Enseignants</span>
    <?php if (!empty($stats['enseignants'])): ?>
        <span class="badge-sidebar"><?= (int)$stats['enseignants'] ?></span>
    <?php endif; ?>
</a>
<a href="gestion_responsables_cycles.php" class="sidebar-link <?= navActive('gestion_responsables_cycles.php', $current_page) ?>">
    <i class="fas fa-users-cog sidebar-icon"></i> Responsables cycles
</a>
 <p class="text-uppercase fw-bold mb-2 px-2 mt-4"
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Gestion des salaires</p>

            <a href="admin_salaire.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-money-bill-wave" style="width: 20px; text-align: center;"></i> Salaires
            </a>
            <a href="admin_parametres_paie.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-cog" style="width: 20px; text-align: center;"></i> Paramètres paie
            </a>
             <a href="admin_generer_paie.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-file-pdf" style="width: 20px; text-align: center;"></i> Générer Fiches</a>

<a href="admin_messagerie_promoteur.php" class="sidebar-link <?= navActive('admin_messagerie_promoteur.php', $current_page) ?>">
    <i class="fas fa-history sidebar-icon"></i>  Historique des messages
</a>

<a href="admin_statistiques_presence.php" class="sidebar-link <?= navActive('admin_statistiques_presence.php', $current_page) ?>">
    <i class="fas fa-chart-bar sidebar-icon"></i>  Statistiques de présence
</a>
<a href="historiques.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-history" style="width: 20px; text-align: center;"></i> Journal d'activités</a>

<a href="parametreses.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-cog" style="width: 20px; text-align: center;"></i> Paramètres de l'application</a>

 <a href="gestion_niveaux.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="  fas fa-tasks" style="width: 20px; text-align: center;"></i> Gestion des cycles
            </a>

<?php endif; ?>

<!-- ===== MESSAGERIE ===== -->
<p class="sidebar-label">Messagerie</p>

<a href="admin_messagerie.php" class="sidebar-link <?= navActive('admin_messagerie.php', $current_page) ?>">
    <i class="fas fa-envelope sidebar-icon"></i>
    <span class="flex-grow-1">Messagerie</span>
    <?php if ($non_lus > 0): ?>
        <span class="badge-sidebar danger"><?= (int)$non_lus ?></span>
    <?php endif; ?>
</a>

<!-- ===== DÉCONNEXION ===== -->
<a href="logout.php" class="sidebar-link mt-3" style="color: #FCA5A5;">
    <i class="fas fa-sign-out-alt sidebar-icon"></i> Déconnexion
</a>