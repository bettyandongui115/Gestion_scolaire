<?php
// login.php - Page de connexion
session_start();

require_once 'database.php';

// ============================================================
// === FONCTION CENTRALE DE REDIRECTION SELON LE RÔLE ===
// ============================================================
function rediriger_selon_role($role_nom) {
    if(empty($role_nom)) {
        header('Location: acces_refuse.php');
        exit;
    }
    
    switch ($role_nom) {
        case 'PROMOTEUR':
            header('Location: admin.php');
            break;
        case 'DG':
            header('Location: admin_dg.php');
            break;
        case 'DGA':
            header('Location: admin_dg.php');
            break;
        case 'RESPONSABLE_PEDAGOGIQUE':
            header('Location: admin_responsable_dashboard.php');
            break;
        case 'ENSEIGNANT':
            header('Location: admin_enseignant_dashboard.php');
            break;
        case 'DIRECTEUR_ETUDES':
            header('Location: admin_directeur_etudes.php');
            break;
        case 'SURVEILLANT_GENERAL':
            header('Location: admin_surveillant.php');
            break;
        case 'DAF':
            header('Location: admin_daf.php');
            break;
        case 'COMPTABLE':
             header('Location: admin_comptable.php');
            break;
        case 'GESTIONNAIRE':
        case 'CAISSE':
            header('Location: gestionnaire_dashboard.php');
            break;
        case 'SUPERVISEUR':
            header('Location: admin_superviseur.php');
            break;
        case 'AGENT_ENTRETIEN':
        case 'AGENT_SECURITE':
        case 'CANTINIERE':
            header('Location: admin_personnel_dashboard.php');
            break;
        case 'PARENT':
            header('Location: parent_dashboard.php');
            break;
        case 'ELEVE':
            header('Location: eleve_dashboard.php');
            break;
        default:
            header('Location: acces_refuse.php');
            break;
    }
    exit;
}

function verifier_mot_de_passe_parent($mot_de_passe_clair, $hash_stocke) {
    if ($hash_stocke === null) {
        return strtolower($mot_de_passe_clair) === 'password123';
    }

    $hash_stocke = trim((string)$hash_stocke);
    if ($hash_stocke === '') {
        return strtolower($mot_de_passe_clair) === 'password123';
    }

    if (password_verify($mot_de_passe_clair, $hash_stocke)) {
        return true;
    }
    if (strtolower($hash_stocke) === 'password123') {
        return strtolower($mot_de_passe_clair) === 'password123';
    }
    if (hash_equals($hash_stocke, md5($mot_de_passe_clair))) {
        return true;
    }

    if (hash_equals($hash_stocke, $mot_de_passe_clair)) {
        return true;
    }

    return false;
}

// ============================================================
// === VÉRIFICATION SI DÉJÀ CONNECTÉ ===
// ============================================================
if(isset($_SESSION['user_id'])) {
    $roles_valides = [
        'PROMOTEUR', 'DG', 'DGA', 'RESPONSABLE_PEDAGOGIQUE', 'ENSEIGNANT',
        'DIRECTEUR_ETUDES', 'SURVEILLANT_GENERAL', 'DAF', 'COMPTABLE',
        'GESTIONNAIRE', 'CAISSE', 'SUPERVISEUR', 'AGENT_ENTRETIEN',
        'AGENT_SECURITE', 'CANTINIERE', 'PARENT', 'ELEVE'
    ];

    if(in_array($_SESSION['role_nom'] ?? '', $roles_valides, true)) {
        rediriger_selon_role($_SESSION['role_nom']);
    }

    $_SESSION = [];
}

$erreur = '';
$success = '';

if(isset($_GET['deconnexion'])) {
    $success = 'Vous avez été déconnecté avec succès.';
}

if($_SERVER['REQUEST_METHOD'] == 'POST') {
    $identifiant = trim($_POST['identifiant'] ?? '');
    $mot_de_passe = $_POST['mot_de_passe'] ?? '';

    if(empty($identifiant) || empty($mot_de_passe)) {
        $erreur = 'Veuillez remplir tous les champs.';
    } else {
        try {
            // 1. UTILISATEURS
            $stmt = $pdo->prepare("
                SELECT u.*, r.nom_role
                FROM utilisateurs u
                LEFT JOIN roles r ON u.id_role = r.id_role
                WHERE (u.identifiant = ? OR u.email = ?) AND u.actif = 1
            ");
            $stmt->execute([$identifiant, $identifiant]);
            $user = $stmt->fetch();

            if($user && password_verify($mot_de_passe, $user['mot_de_passe'])) {
                $_SESSION['user_id'] = $user['id_utilisateur'];
                $_SESSION['identifiant'] = $user['identifiant'];
                $_SESSION['nom'] = $user['nom'];
                $_SESSION['prenom'] = $user['prenom'];
                $_SESSION['email'] = $user['email'];
                $_SESSION['role'] = $user['id_role'];
                $_SESSION['role_nom'] = $user['nom_role'];
                $_SESSION['cycle'] = $user['cycle'] ?? '';
                $_SESSION['type_utilisateur'] = 'utilisateur';

                $update = $pdo->prepare("UPDATE utilisateurs SET derniere_connexion = NOW() WHERE id_utilisateur = ?");
                $update->execute([$user['id_utilisateur']]);

                rediriger_selon_role($user['nom_role']);
                exit;
            }

            // 2. ENSEIGNANTS
            $stmt = $pdo->prepare("
                SELECT e.*, r.nom_role
                FROM enseignants e
                LEFT JOIN roles r ON e.id_role = r.id_role
                WHERE (e.matricule = ? OR e.email = ?) AND e.actif = 1
            ");
            $stmt->execute([$identifiant, $identifiant]);
            $enseignant = $stmt->fetch();

            if($enseignant && isset($enseignant['mot_de_passe']) && password_verify($mot_de_passe, $enseignant['mot_de_passe'])) {
                if(empty($enseignant['nom_role'])) {
                    header('Location: acces_refuse.php');
                    exit;
                }

                $_SESSION['user_id'] = $enseignant['id_enseignant'];
                $_SESSION['identifiant'] = $enseignant['matricule'];
                $_SESSION['nom'] = $enseignant['nom'];
                $_SESSION['prenom'] = $enseignant['prenom'];
                $_SESSION['email'] = $enseignant['email'];
                $_SESSION['telephone'] = $enseignant['telephone'];
                $_SESSION['role'] = $enseignant['id_role'];
                $_SESSION['role_nom'] = $enseignant['nom_role'];
                $_SESSION['type_utilisateur'] = 'enseignant';
                $_SESSION['enseignant_id'] = $enseignant['id_enseignant'];
                $_SESSION['specialite'] = $enseignant['specialite'];

                try {
                    $update = $pdo->prepare("UPDATE enseignants SET derniere_connexion = NOW() WHERE id_enseignant = ?");
                    $update->execute([$enseignant['id_enseignant']]);
                } catch(PDOException $e) {}

                rediriger_selon_role($enseignant['nom_role']);
                exit;
            }

            // 3. PERSONNEL ADMINISTRATIF
            $stmt = $pdo->prepare("
                SELECT p.*, r.nom_role
                FROM personnel_administratif p
                LEFT JOIN roles r ON p.id_role = r.id_role
                WHERE (p.matricule = ? OR p.email = ?) AND p.actif = 1
                AND r.nom_role NOT IN ('PROMOTEUR', 'DG', 'DGA', 'DAF')
            ");
            $stmt->execute([$identifiant, $identifiant]);
            $personnel = $stmt->fetch();

            if($personnel && isset($personnel['mot_de_passe']) && password_verify($mot_de_passe, $personnel['mot_de_passe'])) {
                if(empty($personnel['nom_role'])) {
                    header('Location: acces_refuse.php');
                    exit;
                }

                $_SESSION['user_id'] = $personnel['id_personnel'];
                $_SESSION['identifiant'] = $personnel['matricule'];
                $_SESSION['nom'] = $personnel['nom'];
                $_SESSION['prenom'] = $personnel['prenom'];
                $_SESSION['email'] = $personnel['email'];
                $_SESSION['telephone'] = $personnel['telephone'];
                $_SESSION['role'] = $personnel['id_role'];
                $_SESSION['role_nom'] = $personnel['nom_role'];
                $_SESSION['type_utilisateur'] = 'personnel';
                $_SESSION['personnel_id'] = $personnel['id_personnel'];
                $_SESSION['fonction'] = $personnel['fonction'];

                try {
                    $update = $pdo->prepare("UPDATE personnel_administratif SET derniere_connexion = NOW() WHERE id_personnel = ?");
                    $update->execute([$personnel['id_personnel']]);
                } catch(PDOException $e) {}

                rediriger_selon_role($personnel['nom_role']);
                exit;
            }

            // 4. PARENTS_TUTEURS
            $identifiant_parent = trim($identifiant);
            $matricule_parent = strtoupper($identifiant_parent);
            $stmt = $pdo->prepare("
                SELECT pt.*, r.nom_role
                FROM parents_tuteurs pt
                LEFT JOIN roles r ON pt.id_role = r.id_role
                WHERE UPPER(pt.matricule) = ?
                   OR LOWER(pt.email) = LOWER(?)
                   OR REPLACE(REPLACE(pt.telephone, ' ', ''), '-', '') = REPLACE(REPLACE(?, ' ', ''), '-', '')
                LIMIT 1
            ");
            $stmt->execute([$matricule_parent, $identifiant_parent, $identifiant_parent]);
            $parent = $stmt->fetch();

            if($parent && isset($parent['mot_de_passe']) && verifier_mot_de_passe_parent($mot_de_passe, $parent['mot_de_passe'])) {
                if($parent['actif'] != 1) {
                    $erreur = 'Votre compte parent est désactivé. Veuillez contacter l\'administration.';
                } else {
                    $_SESSION['user_id'] = (int) $parent['id_parent'];
                    $_SESSION['parent_id'] = (int) $parent['id_parent'];
                    $_SESSION['identifiant'] = $parent['matricule'];
                    $_SESSION['nom'] = $parent['nom'];
                    $_SESSION['prenom'] = $parent['prenom'];
                    $_SESSION['email'] = $parent['email'];
                    $_SESSION['telephone'] = $parent['telephone'];
                    $_SESSION['role'] = $parent['id_role'];
                    $_SESSION['role_nom'] = 'PARENT';
                    $_SESSION['type_utilisateur'] = 'parent';

                    try {
                        if (!password_verify($mot_de_passe, $parent['mot_de_passe']) && !hash_equals(md5($mot_de_passe), $parent['mot_de_passe']) && !hash_equals($mot_de_passe, $parent['mot_de_passe'])) {
                            throw new RuntimeException('Password verification failed.');
                        }
                        $update = $pdo->prepare("UPDATE parents_tuteurs SET derniere_connexion = NOW() WHERE id_parent = ?");
                        $update->execute([$parent['id_parent']]);
                    } catch(PDOException $e) {}
                    catch (RuntimeException $e) {}

                    rediriger_selon_role('PARENT');
                    exit;
                }

                $erreur = 'Votre compte parent est désactivé. Veuillez contacter l’administration.';
                $parent_inactif = true;
            }

            if(empty($parent_inactif)) {
                $erreur = 'Matricule ou mot de passe incorrect.';
            }

        } catch(PDOException $e) {
            $erreur = 'Erreur de connexion à la base de données.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Connexion - Centre Scolaire Henri Asnath</title>

    <!-- ===== BOOTSTRAP 5 ===== -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <!-- ===== FONT AWESOME ===== -->
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">

    <!-- ===== GOOGLE FONTS ===== -->
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
</head>
<body style="font-family: 'Inter', sans-serif; min-height: 100vh; background: linear-gradient(135deg, #0A2540 0%, #1E3A5F 100%); padding: 20px;"
      class="d-flex align-items-center justify-content-center">

    <!-- Décor : cercles lumineux en arrière-plan -->
    <div class="position-fixed top-0 start-0 w-100 h-100 overflow-hidden" style="z-index: 0; pointer-events: none;">
        <div class="position-absolute rounded-circle" 
             style="top: -100px; right: -100px; width: 400px; height: 400px; background: radial-gradient(circle, rgba(212, 175, 55, 0.15) 0%, transparent 70%);"></div>
        <div class="position-absolute rounded-circle" 
             style="bottom: -150px; left: -100px; width: 500px; height: 500px; background: radial-gradient(circle, rgba(30, 58, 95, 0.4) 0%, transparent 70%);"></div>
    </div>

    <!-- ===== CONTENEUR DE LOGIN ===== -->
    <div class="position-relative w-100" style="max-width: 460px; z-index: 1;">
        
        <!-- Carte de connexion -->
        <div class="card border-0 rounded-4 shadow-lg overflow-hidden">
            
            <!-- Bande dorée décorative en haut -->
            <div style="height: 5px; background: linear-gradient(90deg, #D4AF37 0%, #E8C860 50%, #D4AF37 100%);"></div>

            <div class="card-body p-4 p-md-5">

                <!-- ===== LOGO ===== -->
                <div class="text-center mb-4">
                    <div class="d-inline-flex align-items-center justify-content-center rounded-4 mb-3"
                         style="width: 80px; height: 80px; background: linear-gradient(135deg, #0A2540 0%, #1E3A5F 100%); box-shadow: 0 10px 30px rgba(10, 37, 64, 0.35);">
                        <i class="fas fa-graduation-cap" style="font-size: 2rem; color: #D4AF37;"></i>
                    </div>

                    <h1 class="fw-black mb-1"
                        style="font-family: 'Playfair Display', serif; font-size: 1.75rem; color: #0A2540; letter-spacing: -0.5px;">
                        Henri Asnath
                    </h1>
                    <p class="text-uppercase fw-bold mb-0"
                       style="color: #D4AF37; font-size: 0.7rem; letter-spacing: 0.25em;">
                        Centre Scolaire
                    </p>

                    <p class="text-secondary small mt-3 mb-0">
                        <i class="fas fa-lock me-1" style="color: #D4AF37;"></i> Espace Administration
                    </p>
                </div>

                <!-- ===== MESSAGES ===== -->
                <?php if($success): ?>
                    <div class="alert border-0 rounded-3 d-flex align-items-center mb-3"
                         style="background: #dcfce7; color: #166534;" role="alert">
                        <i class="fas fa-check-circle me-2" style="font-size: 1.1rem;"></i>
                        <span class="small fw-medium"><?= htmlspecialchars($success) ?></span>
                    </div>
                <?php endif; ?>

                <?php if($erreur): ?>
                    <div class="alert border-0 rounded-3 d-flex align-items-center mb-3"
                         style="background: #fee2e2; color: #991b1b;" role="alert">
                        <i class="fas fa-exclamation-circle me-2" style="font-size: 1.1rem;"></i>
                        <span class="small fw-medium"><?= htmlspecialchars($erreur) ?></span>
                    </div>
                <?php endif; ?>

                <!-- ===== FORMULAIRE ===== -->
                <form method="POST" action="">
                    
                    <!-- Champ identifiant -->
                    <div class="mb-3">
                        <label for="identifiant" class="form-label fw-semibold small text-uppercase"
                               style="color: #0A2540; letter-spacing: 0.05em;">
                            <i class="fas fa-user me-1" style="color: #D4AF37;"></i> Identifiant
                        </label>
                        <input type="text" 
                               class="form-control form-control-lg rounded-3" 
                               id="identifiant" 
                               name="identifiant"
                               placeholder="Matricule, email ou téléphone" 
                               value="<?= htmlspecialchars($_POST['identifiant'] ?? '') ?>" 
                               required
                               style="border: 2px solid #E2E8F0; font-size: 1rem;">
                    </div>

                    <!-- Champ mot de passe -->
                    <div class="mb-3">
                        <label for="mot_de_passe" class="form-label fw-semibold small text-uppercase"
                               style="color: #0A2540; letter-spacing: 0.05em;">
                            <i class="fas fa-lock me-1" style="color: #D4AF37;"></i> Mot de passe
                        </label>
                        <div class="position-relative">
                            <input type="password" 
                                   class="form-control form-control-lg rounded-3 pe-5" 
                                   id="mot_de_passe" 
                                   name="mot_de_passe"
                                   placeholder="••••••••" 
                                   required
                                   style="border: 2px solid #E2E8F0; font-size: 1rem;">
                            <button type="button" 
                                    class="btn position-absolute top-50 end-0 translate-middle-y me-2 border-0 bg-transparent"
                                    onclick="togglePassword()"
                                    aria-label="Afficher le mot de passe"
                                    style="color: #64748B;">
                                <i class="fas fa-eye" id="toggleIcon"></i>
                            </button>
                        </div>
                    </div>

                    <!-- Options -->
                    <div class="d-flex justify-content-between align-items-center mb-4">
                        <div class="form-check">
                            <input type="checkbox" class="form-check-input" id="remember" name="remember">
                            <label class="form-check-label small text-secondary" for="remember">
                                Se souvenir
                            </label>
                        </div>
                    
                    </div>

                    <!-- Bouton connexion -->
                    <button type="submit" 
                            class="btn btn-lg w-100 rounded-3 fw-bold mb-3"
                            style="background: linear-gradient(135deg, #0A2540 0%, #1E3A5F 100%); color: white; border: none; padding: 14px;">
                        <i class="fas fa-sign-in-alt me-2"></i> Se connecter
                    </button>
                </form>

                <!-- ===== FOOTER ===== -->
                <div class="text-center pt-3 mt-3" style="border-top: 1px solid #F1F5F9;">
                    <a href="Accueil.php" 
                       class="text-decoration-none small fw-semibold d-inline-flex align-items-center gap-2"
                       style="color: #0A2540;">
                        <i class="fas fa-arrow-left"></i> Retour à l'accueil
                    </a>
                </div>

            </div>

            <!-- Footer de la carte avec version -->
            <div class="text-center py-3" style="background: #F8FAFC; border-top: 1px solid #F1F5F9;">
                <small class="text-secondary">
                    <i class="fas fa-shield-alt me-1" style="color: #D4AF37;"></i>
                    v1.0 — Centre Scolaire Henri Asnath
                </small>
            </div>

        </div>

        <!-- Mention copyright sous la carte -->
        <p class="text-center text-white-50 small mt-4 mb-0">
            © <?= date('Y') ?> Centre Scolaire Henri Asnath. Tous droits réservés.
        </p>

    </div>

    <!-- ===== BOOTSTRAP JS ===== -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

    <script>
        // ===== FOCUS AUTO SUR LE CHAMP IDENTIFIANT =====
        document.addEventListener('DOMContentLoaded', function() {
            document.getElementById('identifiant').focus();
        });

        // ===== AFFICHER / MASQUER LE MOT DE PASSE =====
        function togglePassword() {
            const input = document.getElementById('mot_de_passe');
            const icon = document.getElementById('toggleIcon');
            
            if (input.type === 'password') {
                input.type = 'text';
                icon.classList.remove('fa-eye');
                icon.classList.add('fa-eye-slash');
            } else {
                input.type = 'password';
                icon.classList.remove('fa-eye-slash');
                icon.classList.add('fa-eye');
            }
        }
    </script>

</body>
</html>