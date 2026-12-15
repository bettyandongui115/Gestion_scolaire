<?php
// creer_annonce_parents.php - Créer une annonce pour tous les parents
session_start();

// Vérifier si l'utilisateur est connecté
if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// ===== VÉRIFICATION DES DROITS =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$user_id = (int) ($_SESSION['user_id']);
$role_nom = '';

// Variable pour stocker les infos de l'utilisateur
$user_info = null;
$autorise = false;
$source_table = '';
$dashboard_retour = 'Accueil.php';
$roles_autorises = ['PROMOTEUR', 'DG', 'DGA', 'DIRECTEUR_ETUDES'];

// Vérifier le rôle réel en base
if($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("
        SELECT u.*, r.nom_role 
        FROM utilisateurs u
        LEFT JOIN roles r ON u.id_role = r.id_role
        WHERE u.id_utilisateur = ? AND u.actif = 1
    ");
    $stmt->execute([$user_id]);
    $user_info = $stmt->fetch();
    
    if($user_info && in_array($user_info['nom_role'] ?? '', $roles_autorises, true)) {
        $autorise = true;
        $source_table = 'utilisateurs';
        $role_nom = $user_info['nom_role'];
        $user_info['type'] = 'Utilisateur';
        $user_info['nom_complet'] = $user_info['prenom'] . ' ' . $user_info['nom'];
        $user_info['type'] = $role_nom;

        switch($role_nom) {
            case 'PROMOTEUR':
                $dashboard_retour = 'admin.php';
                break;
            case 'DG':
            case 'DGA':
                $dashboard_retour = 'admin_dg.php';
                break;
            case 'DIRECTEUR_ETUDES':
                $dashboard_retour = 'admin_directeur_etudes.php';
                break;
        }
    }
}

// ===== SI NON AUTORISÉ, REDIRIGER =====
if(!$autorise || !$user_info) {
    header('Location: acces_refuse.php');
    exit;
}

// ===== TRAITEMENT DES ACTIONS =====
$message = '';
$message_type = '';
$annonce_edit = null;

// --- SUPPRESSION D'UNE ANNONCE ---
if(isset($_GET['action']) && $_GET['action'] === 'delete' && isset($_GET['id'])) {
    $id_annonce = (int) $_GET['id'];
    
    // Vérifier que l'annonce existe et appartient à l'utilisateur ou qu'il est admin
    $stmt = $pdo->prepare("SELECT * FROM annonces WHERE id_annonce = ?");
    $stmt->execute([$id_annonce]);
    $annonce_a_supprimer = $stmt->fetch();
    
    if($annonce_a_supprimer) {
        // Vérifier les droits (l'auteur ou un admin peut supprimer)
        $peut_supprimer = ($annonce_a_supprimer['publie_par'] == $user_id) || 
                          in_array($role_nom, ['PROMOTEUR', 'DG', 'DGA']);
        
        if($peut_supprimer) {
            try {
                // Supprimer d'abord les entrées dans annonce_lecture (si existe)
                try {
                    $stmt = $pdo->prepare("DELETE FROM annonce_lecture WHERE id_annonce = ?");
                    $stmt->execute([$id_annonce]);
                } catch(PDOException $e) {
                    // Ignorer si la table n'existe pas
                }
                
                // Supprimer l'annonce
                $stmt = $pdo->prepare("DELETE FROM annonces WHERE id_annonce = ?");
                $stmt->execute([$id_annonce]);
                
                $message = "✅ L'annonce a été supprimée avec succès !";
                $message_type = "success";
            } catch(PDOException $e) {
                $message = "❌ Erreur lors de la suppression : " . $e->getMessage();
                $message_type = "danger";
            }
        } else {
            $message = "❌ Vous n'avez pas les droits pour supprimer cette annonce.";
            $message_type = "danger";
        }
    } else {
        $message = "❌ Annonce introuvable.";
        $message_type = "danger";
    }
}

// --- MODIFICATION D'UNE ANNONCE ---
if(isset($_GET['action']) && $_GET['action'] === 'edit' && isset($_GET['id'])) {
    $id_annonce = (int) $_GET['id'];
    
    $stmt = $pdo->prepare("SELECT * FROM annonces WHERE id_annonce = ?");
    $stmt->execute([$id_annonce]);
    $annonce_edit = $stmt->fetch();
    
    if(!$annonce_edit) {
        $message = "❌ Annonce introuvable.";
        $message_type = "danger";
        $annonce_edit = null;
    } else {
        // Vérifier les droits (l'auteur ou un admin peut modifier)
        $peut_modifier = ($annonce_edit['publie_par'] == $user_id) || 
                         in_array($role_nom, ['PROMOTEUR', 'DG', 'DGA']);
        
        if(!$peut_modifier) {
            $message = "❌ Vous n'avez pas les droits pour modifier cette annonce.";
            $message_type = "danger";
            $annonce_edit = null;
        }
    }
}

// --- TRAITEMENT DU FORMULAIRE (AJOUT OU MODIFICATION) ---
if($_SERVER['REQUEST_METHOD'] === 'POST') {
    $titre = trim($_POST['titre'] ?? '');
    $contenu = trim($_POST['contenu'] ?? '');
    $id_classe = null; // NULL pour une annonce générale pour tous les parents
    $id_annonce_modif = isset($_POST['id_annonce']) ? (int) $_POST['id_annonce'] : 0;
    $is_edit = ($id_annonce_modif > 0);
    
    // Validation
    $erreurs = [];
    if(empty($titre)) {
        $erreurs[] = "Le titre est obligatoire.";
    }
    if(empty($contenu)) {
        $erreurs[] = "Le contenu est obligatoire.";
    }
    if(strlen($titre) > 150) {
        $erreurs[] = "Le titre ne doit pas dépasser 150 caractères.";
    }
    if(strlen($contenu) < 10) {
        $erreurs[] = "Le contenu doit faire au moins 10 caractères.";
    }
    
    if(empty($erreurs)) {
        try {
            if($is_edit) {
                // MODIFICATION
                // Vérifier que l'annonce existe et appartient à l'utilisateur
                $stmt = $pdo->prepare("SELECT * FROM annonces WHERE id_annonce = ?");
                $stmt->execute([$id_annonce_modif]);
                $annonce_existante = $stmt->fetch();
                
                if(!$annonce_existante) {
                    throw new Exception("L'annonce à modifier n'existe pas.");
                }
                
                $peut_modifier = ($annonce_existante['publie_par'] == $user_id) || 
                                 in_array($role_nom, ['PROMOTEUR', 'DG', 'DGA']);
                
                if(!$peut_modifier) {
                    throw new Exception("Vous n'avez pas les droits pour modifier cette annonce.");
                }
                
                $stmt = $pdo->prepare("
                    UPDATE annonces 
                    SET titre = ?, 
                        contenu = ?
                    WHERE id_annonce = ?
                ");
                $stmt->execute([$titre, $contenu, $id_annonce_modif]);
                
                $message = "✅ L'annonce a été modifiée avec succès !";
                $message_type = "success";
                
                // Réinitialiser l'édition
                $annonce_edit = null;
                
            } else {
                // AJOUT
                $stmt = $pdo->prepare("
                    INSERT INTO annonces (
                        titre, 
                        contenu, 
                        id_classe, 
                        publie_par, 
                        date_publication
                    ) VALUES (
                        ?, 
                        ?, 
                        ?, 
                        ?, 
                        NOW()
                    )
                ");
                
                $stmt->execute([
                    $titre,
                    $contenu,
                    $id_classe,
                    $user_id
                ]);
                
                $annonce_id = $pdo->lastInsertId();
                
                // Marquer l'annonce comme lue pour l'auteur
                try {
                    $stmt = $pdo->prepare("
                        INSERT INTO annonce_lecture (id_annonce, id_utilisateur, date_lecture) 
                        VALUES (?, ?, NOW())
                    ");
                    $stmt->execute([$annonce_id, $user_id]);
                } catch(PDOException $e) {
                    // Ignorer si la table n'existe pas
                }
                
                $message = "✅ L'annonce a été publiée avec succès pour tous les parents !";
                $message_type = "success";
            }
            
            // Réinitialiser le formulaire
            $_POST = [];
            
        } catch(Exception $e) {
            $message = "❌ " . $e->getMessage();
            $message_type = "danger";
        } catch(PDOException $e) {
            $message = "❌ Erreur lors de l'opération : " . $e->getMessage();
            $message_type = "danger";
        }
    } else {
        $message = "❌ " . implode("<br>", $erreurs);
        $message_type = "danger";
    }
}

// Récupérer les dernières annonces générales (id_classe IS NULL)
$stmt = $pdo->prepare("
    SELECT a.*, 
           CONCAT(u.prenom, ' ', u.nom) AS auteur_nom,
           u.id_utilisateur as auteur_id
    FROM annonces a
    LEFT JOIN utilisateurs u ON a.publie_par = u.id_utilisateur
    WHERE a.id_classe IS NULL
    ORDER BY a.date_publication DESC
    LIMIT 10
");
$stmt->execute();
$dernieres_annonces = $stmt->fetchAll();

// Récupérer le nom du dashboard pour l'affichage
$dashboard_nom = str_replace('_dashboard.php', '', $dashboard_retour);
$dashboard_nom = ucfirst(str_replace('_', ' ', $dashboard_nom));
?>

<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Créer une annonce - Centre Scolaire Henri Asnath</title>

    <!-- ===== BOOTSTRAP 5 ===== -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <!-- ===== FONT AWESOME ===== -->
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">

    <!-- ===== GOOGLE FONTS ===== -->
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
</head>
<body style="font-family: 'Inter', sans-serif; background: #F1F5F9; color: #1e293b;">

<div class="container py-4" style="max-width: 1100px;">

    <!-- ===== HEADER ===== -->
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
        <div>
            <a href="<?= htmlspecialchars($dashboard_retour) ?>"
               class="text-decoration-none fw-semibold d-inline-flex align-items-center gap-2 mb-2"
               style="color: #64748B; font-size: 0.9rem;">
                <i class="fas fa-arrow-left"></i>
                Retour au tableau de bord
                <span class="badge rounded-pill ms-2 fw-semibold"
                      style="background: #DCFCE7; color: #166534; font-size: 0.7rem; padding: 4px 12px;">
                    <i class="fas fa-th-large me-1"></i><?= htmlspecialchars($dashboard_nom) ?>
                </span>
            </a>

            <h4 class="fw-black mb-1" style="font-family: 'Playfair Display', serif; color: #0A2540;">
                <i class="fas fa-bullhorn me-2" style="color: #D4AF37;"></i>
                <?= $annonce_edit ? 'Modifier l\'annonce' : 'Nouvelle annonce' ?>
            </h4>
            <p class="text-secondary small mb-0">
                <?= $annonce_edit ? 'Modifiez le contenu de l\'annonce' : 'Destinée à tous les parents d\'élèves' ?>
            </p>
        </div>

        <div class="d-flex align-items-center gap-2 flex-wrap">
            <span class="badge rounded-pill fw-semibold"
                  style="background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 0.78rem; padding: 8px 16px;">
                <i class="fas fa-user-cog me-1"></i><?= htmlspecialchars($user_info['type'] ?? 'Utilisateur') ?>
            </span>
            <span class="badge rounded-pill fw-semibold"
                  style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.78rem; padding: 8px 16px;">
                <i class="fas fa-user me-1"></i><?= htmlspecialchars($user_info['nom_complet'] ?? '') ?>
            </span>
        </div>
    </div>

    <!-- ===== INFO BOX (création uniquement) ===== -->
    <?php if(!$annonce_edit): ?>
        <div class="alert border-0 rounded-3 mb-4 d-flex align-items-start"
             style="background: #FEF3C7; color: #92400E; border-left: 4px solid #D4AF37 !important;">
            <i class="fas fa-info-circle me-2 mt-1"></i>
            <div class="small">
                <strong class="d-block mb-1" style="color: #0A2540;">Information importante</strong>
                En tant que <strong><?= htmlspecialchars($user_info['type'] ?? '') ?></strong>,
                vous avez le privilège de publier des annonces destinées à
                <strong>tous les parents</strong>.
                Cette annonce sera visible par tous les parents connectés à la plateforme.
            </div>
        </div>
    <?php endif; ?>

    <!-- ===== MESSAGES ===== -->
    <?php if($message): ?>
        <div class="alert border-0 rounded-3 d-flex align-items-center mb-3"
             style="background: <?= $message_type === 'success' ? '#DCFCE7' : '#FEE2E2' ?>;
                    color: <?= $message_type === 'success' ? '#166534' : '#991B1B' ?>;
                    border-left: 4px solid <?= $message_type === 'success' ? '#10B981' : '#DC2626' ?> !important;">
            <i class="fas <?= $message_type === 'success' ? 'fa-check-circle' : 'fa-exclamation-circle' ?> me-2"></i>
            <span class="small fw-medium flex-grow-1"><?= $message ?></span>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <!-- ===== FORMULAIRE ===== -->
    <div class="card border-0 rounded-4 shadow-sm mb-4">
        <div class="card-body p-4">

            <?php if($annonce_edit): ?>
                <div class="alert border-0 rounded-3 mb-3 d-flex align-items-center flex-wrap gap-2"
                     style="background: #FEF3C7; color: #92400E;">
                    <i class="fas fa-edit"></i>
                    <span class="small">
                        <strong>Mode édition :</strong> Vous êtes en train de modifier l'annonce
                        « <strong><?= htmlspecialchars($annonce_edit['titre']) ?></strong> »
                    </span>
                    <a href="creer_annonce_parents.php"
                       class="btn btn-sm rounded-pill ms-auto"
                       style="background: white; color: #92400E; border: 1px solid #FDE68A;">
                        <i class="fas fa-times me-1"></i> Annuler
                    </a>
                </div>
            <?php endif; ?>

            <form method="POST" action="" id="annonceForm">
                <?php if($annonce_edit): ?>
                    <input type="hidden" name="id_annonce" value="<?= (int)$annonce_edit['id_annonce'] ?>">
                <?php endif; ?>

                <!-- Titre -->
                <div class="mb-4">
                    <label for="titre" class="form-label fw-semibold small text-uppercase"
                           style="color: #0A2540; font-size: 0.75rem; letter-spacing: 0.04em;">
                        <i class="fas fa-heading me-1" style="color: #D4AF37;"></i>
                        Titre de l'annonce <span class="text-danger">*</span>
                    </label>
                    <input type="text" id="titre" name="titre" maxlength="150" required
                           placeholder="Ex : Réunion des parents d'élèves"
                           value="<?= htmlspecialchars($annonce_edit ? $annonce_edit['titre'] : ($_POST['titre'] ?? '')) ?>"
                           class="form-control rounded-3"
                           style="border: 2px solid #E2E8F0; padding: 12px 16px; font-size: 0.95rem;">
                    <div class="d-flex justify-content-between mt-1">
                        <small class="text-secondary">Maximum 150 caractères.</small>
                        <small id="titreCount" class="text-secondary fw-semibold">0/150</small>
                    </div>
                </div>

                <!-- Contenu -->
                <div class="mb-4">
                    <label for="contenu" class="form-label fw-semibold small text-uppercase"
                           style="color: #0A2540; font-size: 0.75rem; letter-spacing: 0.04em;">
                        <i class="fas fa-align-left me-1" style="color: #D4AF37;"></i>
                        Contenu <span class="text-danger">*</span>
                    </label>
                    <textarea id="contenu" name="contenu" rows="8" required
                              placeholder="Rédigez le message que vous souhaitez transmettre aux parents..."
                              class="form-control rounded-3"
                              style="border: 2px solid #E2E8F0; padding: 12px 16px; font-size: 0.95rem; resize: vertical;"><?= htmlspecialchars($annonce_edit ? $annonce_edit['contenu'] : ($_POST['contenu'] ?? '')) ?></textarea>
                    <div class="d-flex justify-content-between mt-1">
                        <small class="text-secondary">Minimum 10 caractères. Retours à la ligne possibles.</small>
                        <small id="contenuCount" class="text-secondary fw-semibold">0 caractères (min. 10)</small>
                    </div>
                </div>

                <!-- Destinataires -->
                <div class="mb-4">
                    <label class="form-label fw-semibold small text-uppercase"
                           style="color: #0A2540; font-size: 0.75rem; letter-spacing: 0.04em;">
                        <i class="fas fa-users me-1" style="color: #D4AF37;"></i>
                        Destinataires
                    </label>
                    <div class="p-3 rounded-3 d-flex align-items-center gap-2"
                         style="background: #F8FAFC; border: 1px solid #E2E8F0;">
                        <i class="fas fa-check-circle" style="color: #059669;"></i>
                        <span class="fw-semibold small" style="color: #0A2540;">
                            Tous les parents d'élèves
                        </span>
                        <span class="text-secondary small ms-2">
                            (Annonce générale — sans restriction de classe)
                        </span>
                    </div>
                    <input type="hidden" name="id_classe" value="">
                </div>

                <!-- Boutons -->
                <div class="d-flex gap-2 flex-wrap">
                    <button type="submit"
                            class="btn rounded-pill fw-semibold text-white px-4"
                            style="background: #0A2540; border: none; padding: 12px 28px;">
                        <i class="fas <?= $annonce_edit ? 'fa-save' : 'fa-paper-plane' ?> me-1" style="color: #D4AF37;"></i>
                        <?= $annonce_edit ? 'Mettre à jour' : 'Publier l\'annonce' ?>
                    </button>

                    <?php if(!$annonce_edit): ?>
                        <button type="reset"
                                class="btn rounded-pill fw-semibold px-4"
                                style="background: #F1F5F9; color: #64748B; border: none; padding: 12px 28px;">
                            <i class="fas fa-undo me-1"></i> Réinitialiser
                        </button>
                    <?php endif; ?>

                    <?php if($annonce_edit): ?>
                        <a href="creer_annonce_parents.php"
                           class="btn rounded-pill fw-semibold px-4"
                           style="background: #F1F5F9; color: #64748B; border: none; padding: 12px 28px;">
                            <i class="fas fa-times me-1"></i> Annuler
                        </a>
                    <?php endif; ?>
                </div>
            </form>
        </div>
    </div>

    <!-- ===== DERNIÈRES ANNONCES ===== -->
    <?php if(count($dernieres_annonces) > 0): ?>
        <div class="card border-0 rounded-4 shadow-sm mb-4">
            <div class="card-body p-4">

                <h6 class="fw-bold mb-3" style="color: #0A2540;">
                    <i class="fas fa-clock me-2" style="color: #D4AF37;"></i>
                    Dernières annonces publiées
                </h6>

                <?php foreach($dernieres_annonces as $annonce):
                    $est_auteur    = ($annonce['publie_par'] == $user_id);
                    $peut_modifier = $est_auteur || in_array($role_nom, ['PROMOTEUR', 'DG', 'DGA']);
                ?>
                    <div class="py-3 border-bottom" style="border-color: #F1F5F9 !important;">
                        <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-2">
                            <div>
                                <div class="fw-semibold d-inline-flex align-items-center flex-wrap gap-2"
                                     style="color: #0A2540; font-size: 0.92rem;">
                                    <?= htmlspecialchars($annonce['titre']) ?>
                                    <?php if($est_auteur): ?>
                                        <span class="badge rounded-pill fw-semibold"
                                              style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.65rem; padding: 3px 10px;">
                                            <i class="fas fa-pen me-1"></i>Votre annonce
                                        </span>
                                    <?php endif; ?>
                                </div>
                                <div class="small text-secondary mt-1">
                                    <i class="fas fa-user me-1"></i>
                                    <?= htmlspecialchars($annonce['auteur_nom'] ?? 'Utilisateur inconnu') ?>
                                    <span class="mx-2">·</span>
                                    <i class="fas fa-calendar-alt me-1"></i>
                                    <?= date('d/m/Y H:i', strtotime($annonce['date_publication'])) ?>
                                </div>
                            </div>

                            <?php if($peut_modifier): ?>
                                <div class="d-inline-flex gap-1">
                                    <a href="?action=edit&id=<?= (int)$annonce['id_annonce'] ?>"
                                       class="btn btn-sm rounded-3"
                                       style="background: #FEF3C7; color: #92400E; border: none;"
                                       title="Modifier cette annonce">
                                        <i class="fas fa-edit"></i>
                                    </a>
                                    <a href="?action=delete&id=<?= (int)$annonce['id_annonce'] ?>"
                                       class="btn btn-sm rounded-3"
                                       style="background: #FEE2E2; color: #DC2626; border: none;"
                                       onclick="return confirm('Êtes-vous sûr de vouloir supprimer cette annonce ? Cette action est irréversible.');"
                                       title="Supprimer cette annonce">
                                        <i class="fas fa-trash-alt"></i>
                                    </a>
                                </div>
                            <?php endif; ?>
                        </div>

                        <div class="small text-secondary">
                            <?= htmlspecialchars(substr($annonce['contenu'], 0, 100)) ?>
                            <?= strlen($annonce['contenu']) > 100 ? '…' : '' ?>
                        </div>
                    </div>
                <?php endforeach; ?>

            </div>
        </div>
    <?php endif; ?>

    <!-- ===== FOOTER ===== -->
    <div class="text-center text-secondary py-4 mt-2">
        <small>&copy; <?= date('Y') ?> Centre Scolaire Henri Asnath — Tous droits réservés</small>
    </div>

</div>

<!-- ===== BOOTSTRAP JS ===== -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
document.addEventListener('DOMContentLoaded', function() {

    // ===== COMPTEUR TITRE =====
    var titreInput = document.getElementById('titre');
    var titreCount = document.getElementById('titreCount');

    function updateTitreCount() {
        var length = titreInput.value.length;
        titreCount.textContent = length + '/150';
        titreCount.style.color = length > 130 ? '#DC2626' : '#64748B';
    }
    titreInput.addEventListener('input', updateTitreCount);
    updateTitreCount();

    // ===== COMPTEUR CONTENU =====
    var contenuInput = document.getElementById('contenu');
    var contenuCount = document.getElementById('contenuCount');

    function updateContenuCount() {
        var length = contenuInput.value.length;
        contenuCount.textContent = length + ' caractères (min. 10)';
        contenuCount.style.color = length < 10 ? '#DC2626' : '#64748B';
    }
    contenuInput.addEventListener('input', updateContenuCount);
    updateContenuCount();

    // ===== VALIDATION + CONFIRMATION =====
    var form = document.getElementById('annonceForm');
    form.addEventListener('submit', function(e) {
        var titre   = titreInput.value.trim();
        var contenu = contenuInput.value.trim();
        var isEdit  = form.querySelector('input[name="id_annonce"]') !== null;

        if (!titre || !contenu) {
            e.preventDefault();
            alert('Veuillez remplir tous les champs obligatoires.');
            return false;
        }
        if (contenu.length < 10) {
            e.preventDefault();
            alert('Le contenu est trop court (minimum 10 caractères).');
            return false;
        }

        var action = isEdit ? 'modifier' : 'publier';
        if (!confirm('Êtes-vous sûr de vouloir ' + action + ' cette annonce pour tous les parents ?')) {
            e.preventDefault();
            return false;
        }
    });

});
</script>

</body>
</html>