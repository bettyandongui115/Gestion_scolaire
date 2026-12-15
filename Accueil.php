<?php
// Accueil.php - VERSION FINALE avec reveal au scroll + sections dynamiques
error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once 'database.php';
require_once 'fonctions.php';

$etablissement = [
    'nom' => 'Centre Scolaire Henri Asnath',
    'slogan' => 'Grandir naturellement, réussir durablement',
    'adresse' => "7, Avenue de l'ORSTOM, non loin du parking Général MOKOKO. Quartier Chateau d'eau",
    'telephone' => '+242 06 884 14 30',
    'email' => 'contact@henriasnath.ci',
];
try {
    $stmt = $pdo->query("SELECT nom, slogan, adresse, telephone, email FROM parametres_etablissement ORDER BY id ASC LIMIT 1");
    $informations = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    foreach ($etablissement as $cle => $_) {
        if (array_key_exists($cle, $informations) && $informations[$cle] !== null) {
            $etablissement[$cle] = $informations[$cle];
        }
    }
} catch (PDOException $e) {
    error_log('[Accueil.php] lecture établissement : ' . $e->getMessage());
}

$annee_scolaire = null;
try {
    $colonnesAnnees = array_column(
        $pdo->query("SHOW COLUMNS FROM annees_scolaires")->fetchAll(),
        'Field'
    );
    $conditionAnneeActive = in_array('active', $colonnesAnnees, true)
        ? 'active = 1'
        : (in_array('statut', $colonnesAnnees, true) ? "statut = 'active'" : null);
    if ($conditionAnneeActive !== null) {
        $annee_scolaire = $pdo->query("
            SELECT libelle FROM annees_scolaires WHERE $conditionAnneeActive LIMIT 1
        ")->fetchColumn();
    }
} catch (PDOException $e) {
    error_log('[Accueil.php] lecture année scolaire active : ' . $e->getMessage());
}

// ===== RÉCUPÉRATION DU RÔLE UTILISATEUR =====
$role_nom = $_SESSION['role_nom'] ?? '';
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$user_id = $_SESSION['user_id'] ?? 0;

if(empty($role_nom) && !empty($user_id)) {
    if($type_utilisateur == 'utilisateur') {
        $stmt = $pdo->prepare("
            SELECT r.nom_role 
            FROM utilisateurs u 
            JOIN roles r ON u.id_role = r.id_role 
            WHERE u.id_utilisateur = ?
        ");
        $stmt->execute([$user_id]);
        $role = $stmt->fetch();
        if($role) {
            $role_nom = $role['nom_role'];
            $_SESSION['role_nom'] = $role_nom;
        }
    } elseif($type_utilisateur == 'personnel') {
        $stmt = $pdo->prepare("
            SELECT r.nom_role 
            FROM personnel_administratif p
            LEFT JOIN roles r ON p.id_role = r.id_role
            WHERE p.id_personnel = ? AND p.actif = 1
        ");
        $stmt->execute([$user_id]);
        $role = $stmt->fetch();
        if($role) {
            $role_nom = $role['nom_role'];
            $_SESSION['role_nom'] = $role_nom;
        }
    }
}

$roles_actualites = ['PROMOTEUR', 'DG', 'DGA', 'DAF'];
$peut_gerer_actualites = in_array($role_nom, $roles_actualites);

$stats = getStatsEcole();
if(!isset($stats['total_eleves'])) $stats['total_eleves'] = 0;
if(!isset($stats['total_classes'])) $stats['total_classes'] = 0;
if(!isset($stats['taux_reussite'])) $stats['taux_reussite'] = 0;

$stmt = $pdo->query("
    SELECT * FROM actualites 
    WHERE publie = 1 
    ORDER BY important DESC, date_publication DESC 
    LIMIT 5
");
$dernieres_actus = $stmt->fetchAll();

$stmt = $pdo->query("SELECT COUNT(*) as total FROM actualites WHERE publie = 1");
$total_actus = $stmt->fetch()['total'] ?? 0;

// ============================================================
// CHARGEMENT DES RUBRIQUES DYNAMIQUES (Frais + Galerie)
// ============================================================
$frais_accueil = [];
$galerie_accueil = [];

try {
    $frais_accueil = $pdo->query("SELECT * FROM accueil_frais WHERE actif = 1 ORDER BY ordre ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) { $frais_accueil = []; }

try {
    $galerie_accueil = $pdo->query("SELECT * FROM accueil_galerie WHERE actif = 1 ORDER BY ordre ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) { $galerie_accueil = []; }
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($etablissement['nom'], ENT_QUOTES, 'UTF-8') ?></title>

    <!-- ===== BOOTSTRAP 5 ===== -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <!-- ===== FONT AWESOME ===== -->
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">

    <!-- ===== GOOGLE FONTS ===== -->
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
</head>
<body style="font-family: 'Inter', sans-serif; color: #1e293b;">

<!-- ===== TOP BAR ===== -->
<div class="py-2" style="background: #0A2540; border-bottom: 2px solid #D4AF37;">
    <div class="container">
        <div class="row align-items-center g-2">
            <div class="col-md-6 text-center text-md-start">
                <span class="text-white me-3 small">
                    <i class="fas fa-phone-alt me-1" style="color: #D4AF37;"></i> <?= htmlspecialchars($etablissement['telephone'], ENT_QUOTES, 'UTF-8') ?>
                </span>
                <span class="text-white small">
                    <i class="fas fa-envelope me-1" style="color: #D4AF37;"></i> <?= htmlspecialchars($etablissement['email'], ENT_QUOTES, 'UTF-8') ?>
                </span>
            </div>
            <div class="col-md-6 text-center text-md-end d-none d-md-block">
                <?php if(isset($_SESSION['user_id'])): ?>
                    <a href="logout.php" class="btn btn-sm rounded-pill fw-semibold text-white"
                       style="background: #dc2626; border: none; padding: 4px 18px; font-size: 0.8rem;">
                        <i class="fas fa-sign-out-alt me-1"></i> Déconnexion
                    </a>
                <?php else: ?>
                    <a href="login.php" class="btn btn-sm rounded-pill fw-semibold"
                       style="background: #F8F9FA; color: #0A2540; border: none; padding: 4px 18px; font-size: 0.8rem;">
                        <i class="fas fa-sign-in-alt me-1"></i> Se connecter
                    </a>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- ===== NAVIGATION (STICKY DYNAMIQUE) ===== -->
<nav id="mainNavbar" class="navbar navbar-expand-lg navbar-dark sticky-top py-3"
     style="background: transparent; transition: background 0.4s ease, box-shadow 0.4s ease, padding 0.4s ease; border-bottom: 1px solid rgba(212, 175, 55, 0.2);">
    <div class="container">
        <a class="navbar-brand d-flex flex-column lh-1" href="#accueil">
            <span class="fw-black text-white" style="font-family: 'Playfair Display', serif; font-size: 1.35rem; letter-spacing: -0.5px;">
                <?= htmlspecialchars($etablissement['nom'], ENT_QUOTES, 'UTF-8') ?>
            </span>
            <span class="fw-bold text-uppercase" style="color: #D4AF37; font-size: 0.65rem; letter-spacing: 0.2em;">
                <?= htmlspecialchars($etablissement['slogan'], ENT_QUOTES, 'UTF-8') ?>
            </span>
        </a>

        <button class="navbar-toggler border-light" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav">
            <span class="navbar-toggler-icon"></span>
        </button>

        <div class="collapse navbar-collapse" id="navbarNav">
            <ul class="navbar-nav ms-auto align-items-lg-center mt-3 mt-lg-0 pt-3 pt-lg-0"
                style="border-top: 1px solid rgba(212, 175, 55, 0.15);">
                <li class="nav-item">
                    <a class="nav-link active fw-semibold px-3 py-2 rounded-3 text-white d-flex align-items-center" href="#accueil">
                        <i class="fas fa-home me-2 d-lg-none" style="color: #D4AF37; width: 18px;"></i> Accueil
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link fw-semibold px-3 py-2 rounded-3 text-white-50 d-flex align-items-center" href="#a-propos">
                        <i class="fas fa-info-circle me-2 d-lg-none" style="color: #D4AF37; width: 18px;"></i> À propos
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link fw-semibold px-3 py-2 rounded-3 text-white-50 d-flex align-items-center" href="#programmes">
                        <i class="fas fa-graduation-cap me-2 d-lg-none" style="color: #D4AF37; width: 18px;"></i> Programmes
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link fw-semibold px-3 py-2 rounded-3 text-white-50 d-flex align-items-center" href="#frais">
                        <i class="fas fa-coins me-2 d-lg-none" style="color: #D4AF37; width: 18px;"></i> Frais
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link fw-semibold px-3 py-2 rounded-3 text-white-50 d-flex align-items-center" href="#galerie">
                        <i class="fas fa-images me-2 d-lg-none" style="color: #D4AF37; width: 18px;"></i> Galerie
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link fw-semibold px-3 py-2 rounded-3 text-white-50 d-flex align-items-center" href="#contact">
                        <i class="fas fa-envelope me-2 d-lg-none" style="color: #D4AF37; width: 18px;"></i> Contact
                    </a>
                </li>
                <?php if($peut_gerer_actualites): ?>
                    <li class="nav-item ms-lg-2 mt-2 mt-lg-0">
                        <a class="nav-link fw-bold px-3 py-2 rounded-3 d-flex align-items-center"
                           href="admin_actualites.php"
                           style="color: #D4AF37; border: 1px solid rgba(212, 175, 55, 0.3);">
                            <i class="fas fa-newspaper me-2" style="width: 18px;"></i> Administration
                        </a>
                    </li>
                <?php endif; ?>
            </ul>

            <!-- Bouton connexion/déconnexion sur mobile -->
            <div class="d-lg-none mt-3 pt-3" style="border-top: 1px solid rgba(212, 175, 55, 0.15);">
                <?php if(isset($_SESSION['user_id'])): ?>
                    <a href="logout.php" class="btn w-100 rounded-pill fw-semibold text-white"
                       style="background: #dc2626; border: none;">
                        <i class="fas fa-sign-out-alt me-2"></i> Déconnexion
                    </a>
                <?php else: ?>
                    <a href="login.php" class="btn w-100 rounded-pill fw-semibold"
                       style="background: #D4AF37; color: #0A2540; border: none;">
                        <i class="fas fa-sign-in-alt me-2"></i> Se connecter
                    </a>
                <?php endif; ?>
            </div>
        </div>
    </div>
</nav>

<!-- ===== HERO SECTION ===== -->
<section id="accueil" class="position-relative overflow-hidden d-flex align-items-center"
         style="min-height: 100vh; background: #0A2540;">

    <img src="img1.png" alt="<?= htmlspecialchars($etablissement['nom'], ENT_QUOTES, 'UTF-8') ?>"
         class="position-absolute top-0 start-0 w-100 h-100"
         style="object-fit: cover; filter: brightness(0.75) saturate(1.1); z-index: 0;">

    <div class="position-absolute top-0 start-0 w-100 h-100 d-none d-lg-block"
         style="background: linear-gradient(to right, rgba(0,0,0,0.6) 0%, rgba(0,0,0,0.2) 50%, transparent 100%); z-index: 1;"></div>

    <div class="position-absolute top-0 start-0 w-100 h-100 d-lg-none"
         style="background: linear-gradient(180deg, rgba(0,0,0,0.3) 0%, rgba(0,0,0,0.75) 100%); z-index: 1;"></div>

    <div class="container position-relative py-5" style="z-index: 2;">
        <div class="row align-items-center" style="min-height: calc(100vh - 80px);">
            <div class="col-lg-7 text-center text-lg-start">

                <div class="mb-3">
                    <?php if (!empty($annee_scolaire)): ?>
                    <span class="badge rounded-pill fw-semibold px-3 px-md-4 py-2"
                          style="background: rgba(212, 175, 55, 0.95); color: #0A2540; font-size: 0.75rem; letter-spacing: 0.1em; text-transform: uppercase;">
                        <i class="fas fa-calendar-alt me-1"></i> Année scolaire <?= htmlspecialchars((string)$annee_scolaire, ENT_QUOTES, 'UTF-8') ?>
                    </span>
                    <?php endif; ?>
                </div>

                <h1 class="fw-black text-white mb-3"
                    style="font-family: 'Playfair Display', serif; 
                           font-size: clamp(2rem, 8vw, 4rem); 
                           line-height: 1.1; 
                           text-shadow: 0 4px 30px rgba(0,0,0,0.8), 0 2px 10px rgba(0,0,0,0.6);">
                    Bienvenue au <br>
                    <span style="color: #D4AF37;"><?= htmlspecialchars($etablissement['nom'], ENT_QUOTES, 'UTF-8') ?></span>
                </h1>

                <p class="lead text-white mb-4 mx-auto mx-lg-0"
                   style="max-width: 520px; 
                          font-size: clamp(1rem, 2.5vw, 1.2rem); 
                          line-height: 1.7;
                          text-shadow: 0 2px 20px rgba(0,0,0,0.9), 0 1px 5px rgba(0,0,0,0.7);">
                    <?= htmlspecialchars($etablissement['slogan'], ENT_QUOTES, 'UTF-8') ?>
                </p>

                <div class="d-flex gap-3 flex-wrap justify-content-center justify-content-lg-start mb-5">
                    <a href="#a-propos" 
                       class="btn btn-lg rounded-pill fw-bold px-4 py-3"
                       style="background: #D4AF37; color: #0A2540; border: none; box-shadow: 0 8px 30px rgba(212, 175, 55, 0.4);">
                        <i class="fas fa-info-circle me-2"></i> En savoir plus
                    </a>
                </div>

                <div class="row g-3 g-md-4 pt-4" style="border-top: 1px solid rgba(255,255,255,0.2);">
                    <div class="col-4">
                        <h3 class="fw-black mb-1"
                            style="font-family: 'Playfair Display', serif; 
                                   font-size: clamp(1.5rem, 5vw, 2.75rem); 
                                   color: #D4AF37;
                                   text-shadow: 0 3px 20px rgba(0,0,0,0.8);">
                            <?= number_format($stats['total_eleves'] ?? 0) ?>
                        </h3>
                        <p class="text-white fw-semibold text-uppercase mb-0"
                           style="font-size: clamp(0.65rem, 1.5vw, 0.8rem); letter-spacing: 0.1em; text-shadow: 0 2px 10px rgba(0,0,0,0.9);">
                            Élèves
                        </p>
                    </div>
                    <div class="col-4">
                        <h3 class="fw-black mb-1"
                            style="font-family: 'Playfair Display', serif; 
                                   font-size: clamp(1.5rem, 5vw, 2.75rem); 
                                   color: #D4AF37;
                                   text-shadow: 0 3px 20px rgba(0,0,0,0.8);">
                            <?= number_format($stats['total_classes'] ?? 0) ?>
                        </h3>
                        <p class="text-white fw-semibold text-uppercase mb-0"
                           style="font-size: clamp(0.65rem, 1.5vw, 0.8rem); letter-spacing: 0.1em; text-shadow: 0 2px 10px rgba(0,0,0,0.9);">
                            Classes
                        </p>
                    </div>
                    <div class="col-4">
                        <h3 class="fw-black mb-1"
                            style="font-family: 'Playfair Display', serif; 
                                   font-size: clamp(1.5rem, 5vw, 2.75rem); 
                                   color: #D4AF37;
                                   text-shadow: 0 3px 20px rgba(0,0,0,0.8);">
                            <?= number_format($stats['taux_reussite'] ?? 0) ?>%
                        </h3>
                        <p class="text-white fw-semibold text-uppercase mb-0"
                           style="font-size: clamp(0.65rem, 1.5vw, 0.8rem); letter-spacing: 0.1em; text-shadow: 0 2px 10px rgba(0,0,0,0.9);">
                            Réussite
                        </p>
                    </div>
                </div>

            </div>
        </div>
    </div>
</section>

<!-- ===== À PROPOS ===== -->
<section id="a-propos" class="py-5 reveal" style="background: #F8FAFC;">
    <div class="container py-4">
        <div class="row align-items-center g-5">
            <div class="col-lg-6 reveal-left">
                <span class="badge rounded-pill fw-bold px-3 py-2 mb-3 text-uppercase"
                      style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.7rem; letter-spacing: 0.15em;">
                    À propos
                </span>

                <h2 class="fw-black mb-3"
                    style="font-family: 'Playfair Display', serif; font-size: 2.5rem; color: #0A2540; line-height: 1.2;">
                    Pourquoi choisir le <span style="color: #D4AF37;"><?= htmlspecialchars($etablissement['nom'], ENT_QUOTES, 'UTF-8') ?></span> ?
                </h2>

                <p class="text-secondary mb-4" style="font-size: 1.1rem; line-height: 1.8;">
                    Depuis notre création, nous nous engageons à offrir une éducation de qualité dans un environnement propice à l'apprentissage.
                </p>

                <div class="row g-3">
                    <div class="col-6">
                        <div class="d-flex align-items-center gap-3 p-3 bg-white rounded-3 shadow-sm h-100">
                            <i class="fas fa-users" style="color: #D4AF37; font-size: 1.75rem;"></i>
                            <div>
                                <h6 class="mb-0 fw-bold" style="color: #0A2540;">Encadrement</h6>
                                <small class="text-secondary">Personnalisé</small>
                            </div>
                        </div>
                    </div>
                    <div class="col-6">
                        <div class="d-flex align-items-center gap-3 p-3 bg-white rounded-3 shadow-sm h-100">
                            <i class="fas fa-book-open" style="color: #D4AF37; font-size: 1.75rem;"></i>
                            <div>
                                <h6 class="mb-0 fw-bold" style="color: #0A2540;">Programme</h6>
                                <small class="text-secondary">d'excellence</small>
                            </div>
                        </div>
                    </div>
                    <div class="col-6">
                        <div class="d-flex align-items-center gap-3 p-3 bg-white rounded-3 shadow-sm h-100">
                            <i class="fas fa-chalkboard-teacher" style="color: #D4AF37; font-size: 1.75rem;"></i>
                            <div>
                                <h6 class="mb-0 fw-bold" style="color: #0A2540;">Enseignants</h6>
                                <small class="text-secondary">Qualifiés</small>
                            </div>
                        </div>
                    </div>
                    <div class="col-6">
                        <div class="d-flex align-items-center gap-3 p-3 bg-white rounded-3 shadow-sm h-100">
                            <i class="fas fa-hand-holding-heart" style="color: #D4AF37; font-size: 1.75rem;"></i>
                            <div>
                                <h6 class="mb-0 fw-bold" style="color: #0A2540;">Valeurs</h6>
                                <small class="text-secondary">Éducatives</small>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-lg-6 reveal-right">
                <div class="bg-white p-5 rounded-4 shadow-lg text-center" style="border: 2px solid #D4AF37;">
                    <i class="fas fa-graduation-cap mb-3" style="font-size: 5rem; color: #0A2540;"></i>
                    <h3 class="fw-black mb-2" style="font-family: 'Playfair Display', serif; color: #0A2540;">+8 ans</h3>
                    <p class="text-secondary mb-0">d'excellence éducative</p>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- ===== PROGRAMMES ===== -->
<section id="programmes" class="py-5" style="background: white;">
    <div class="container py-4">
        <div class="text-center mb-5 reveal">
            <span class="badge rounded-pill fw-bold px-3 py-2 mb-3 text-uppercase"
                  style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.7rem; letter-spacing: 0.15em;">
                Nos programmes
            </span>
            <h2 class="fw-black mb-3"
                style="font-family: 'Playfair Display', serif; font-size: 2.5rem; color: #0A2540;">
                Des parcours <span style="color: #D4AF37;">adaptés</span> à chaque âge
            </h2>
            <p class="text-secondary mx-auto mb-0" style="max-width: 600px; font-size: 1.05rem;">
                De la maternelle au collège, nous accompagnons vos enfants à chaque étape.
            </p>
        </div>

        <div class="row g-4">
            <div class="col-md-4 reveal" data-delay="0">
                <div class="card border-0 shadow-sm h-100 rounded-4 overflow-hidden text-center p-4">
                    <div class="d-inline-flex align-items-center justify-content-center rounded-circle mx-auto mb-3"
                         style="width: 70px; height: 70px; background: #0A2540; color: white; font-size: 1.75rem;">
                        <i class="fas fa-child"></i>
                    </div>
                    <h4 class="fw-bold mb-2" style="font-family: 'Playfair Display', serif; color: #0A2540;">Maternelle</h4>
                    <p class="text-secondary small mb-3">Éveil et développement des tout-petits dans un cadre sécurisé.</p>
                    <span class="badge rounded-pill mb-3 mx-auto fw-semibold"
                          style="background: #0A2540; color: white; padding: 6px 16px;">
                        3 - 5 ans
                    </span>
                    <ul class="list-unstyled text-start small mb-0">
                        <li class="py-1"><i class="fas fa-check me-2" style="color: #D4AF37;"></i> Éveil sensoriel</li>
                        <li class="py-1"><i class="fas fa-check me-2" style="color: #D4AF37;"></i> Activités ludiques</li>
                        <li class="py-1"><i class="fas fa-check me-2" style="color: #D4AF37;"></i> Socialisation</li>
                    </ul>
                </div>
            </div>

            <div class="col-md-4 reveal" data-delay="150">
                <div class="card border-0 shadow-sm h-100 rounded-4 overflow-hidden text-center p-4">
                    <div class="d-inline-flex align-items-center justify-content-center rounded-circle mx-auto mb-3"
                         style="width: 70px; height: 70px; background: #1E3A5F; color: white; font-size: 1.75rem;">
                        <i class="fas fa-book-open"></i>
                    </div>
                    <h4 class="fw-bold mb-2" style="font-family: 'Playfair Display', serif; color: #0A2540;">Primaire</h4>
                    <p class="text-secondary small mb-3">Des fondations solides pour l'apprentissage des fondamentaux.</p>
                    <span class="badge rounded-pill mb-3 mx-auto fw-semibold"
                          style="background: #1E3A5F; color: white; padding: 6px 16px;">
                        CP au CM2
                    </span>
                    <ul class="list-unstyled text-start small mb-0">
                        <li class="py-1"><i class="fas fa-check me-2" style="color: #D4AF37;"></i> Français</li>
                        <li class="py-1"><i class="fas fa-check me-2" style="color: #D4AF37;"></i> Mathématiques</li>
                        <li class="py-1"><i class="fas fa-check me-2" style="color: #D4AF37;"></i> Découverte du monde</li>
                    </ul>
                </div>
            </div>

            <div class="col-md-4 reveal" data-delay="300">
                <div class="card border-0 shadow-sm h-100 rounded-4 overflow-hidden text-center p-4">
                    <div class="d-inline-flex align-items-center justify-content-center rounded-circle mx-auto mb-3"
                         style="width: 70px; height: 70px; background: #D4AF37; color: #0A2540; font-size: 1.75rem;">
                        <i class="fas fa-flask"></i>
                    </div>
                    <h4 class="fw-bold mb-2" style="font-family: 'Playfair Display', serif; color: #0A2540;">Collège</h4>
                    <p class="text-secondary small mb-3">Préparation à l'excellence académique et à l'orientation.</p>
                    <span class="badge rounded-pill mb-3 mx-auto fw-semibold"
                          style="background: #D4AF37; color: #0A2540; padding: 6px 16px;">
                        6ème à 3ème
                    </span>
                    <ul class="list-unstyled text-start small mb-0">
                        <li class="py-1"><i class="fas fa-check me-2" style="color: #D4AF37;"></i> Sciences</li>
                        <li class="py-1"><i class="fas fa-check me-2" style="color: #D4AF37;"></i> Langues</li>
                        <li class="py-1"><i class="fas fa-check me-2" style="color: #D4AF37;"></i> Orientation</li>
                    </ul>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- ===== FRAIS (Dynamique depuis parametres.php) ===== -->
<section id="frais" class="py-5" style="background: #F8FAFC;">
    <div class="container py-4">
        <div class="text-center mb-5 reveal">
            <span class="badge rounded-pill fw-bold px-3 py-2 mb-3 text-uppercase"
                  style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.7rem; letter-spacing: 0.15em;">
                Tarifs
            </span>
            <h2 class="fw-black mb-0"
                style="font-family: 'Playfair Display', serif; font-size: 2.5rem; color: #0A2540;">
                Nos <span style="color: #D4AF37;">frais scolaires</span>
            </h2>
        </div>

        <div class="row g-4 justify-content-center">
            <?php if (!empty($frais_accueil)): ?>
                <?php foreach ($frais_accueil as $i_f => $f):
                    $items = array_filter(array_map('trim', preg_split('/[\|\n\r]+/', (string)$f['items'])));
                    $is_mise_avant = ((int)$f['mis_en_avant'] === 1);
                ?>
                <div class="col-md-4 reveal" data-delay="<?= $i_f * 150 ?>">
                    <div class="card rounded-4 h-100 p-4"
                         style="border: 2px solid <?= htmlspecialchars($f['couleur_bordure'] ?: '#CBD5E1') ?> !important;
                                background: <?= htmlspecialchars($f['fond'] ?: '#FFFFFF') ?>;">
                        <div class="card-body text-center p-2">
                            <h5 class="fw-bold mb-4" style="color: #0A2540;"><?= htmlspecialchars($f['titre']) ?></h5>
                            <ul class="list-unstyled text-start mb-0">
                                <?php foreach ($items as $it): ?>
                                    <li class="py-2 border-bottom small">
                                        <i class="<?= htmlspecialchars($f['icone'] ?: 'fas fa-check') ?> me-2" style="color: #D4AF37;"></i>
                                        <?= htmlspecialchars($it) ?>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            <?php else: ?>
                <div class="col-md-4 reveal">
                    <div class="card border rounded-4 h-100 p-4 text-center text-secondary">
                        <i class="fas fa-coins" style="font-size: 2.5rem; color: #CBD5E1;"></i>
                        <p class="mt-3 mb-0 small">Aucune rubrique frais configurée.</p>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
</section>

<!-- ===== GALERIE (Dynamique depuis parametres.php) ===== -->
<section id="galerie" class="py-5" style="background: white;">
    <div class="container py-4">
        <div class="text-center mb-5 reveal">
            <span class="badge rounded-pill fw-bold px-3 py-2 mb-3 text-uppercase"
                  style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.7rem; letter-spacing: 0.15em;">
                Galerie
            </span>
            <h2 class="fw-black mb-3"
                style="font-family: 'Playfair Display', serif; font-size: 2.5rem; color: #0A2540;">
                Notre <span style="color: #D4AF37;">établissement</span> en images
            </h2>
            <p class="text-secondary mx-auto mb-0" style="max-width: 600px; font-size: 1.05rem;">
                Découvrez notre environnement scolaire à travers ces images
            </p>
        </div>

        <?php if (!empty($galerie_accueil)): ?>
        <div class="reveal">
            <div id="galerieCarousel" class="carousel slide carousel-fade shadow-lg rounded-4 overflow-hidden"
                 data-bs-ride="carousel" data-bs-interval="4000">

                <div class="carousel-indicators">
                    <?php foreach ($galerie_accueil as $i_g => $g): ?>
                        <button type="button" data-bs-target="#galerieCarousel"
                                data-bs-slide-to="<?= $i_g ?>"
                                class="rounded-circle <?= $i_g === 0 ? 'active' : '' ?>"
                                style="width:10px;height:10px;"
                                aria-label="Image <?= $i_g + 1 ?>"></button>
                    <?php endforeach; ?>
                </div>

                <div class="carousel-inner">
                    <?php foreach ($galerie_accueil as $i_g => $g): ?>
                        <div class="carousel-item <?= $i_g === 0 ? 'active' : '' ?>">
                            <img src="<?= htmlspecialchars($g['image']) ?>"
                                 class="d-block w-100"
                                 alt="<?= htmlspecialchars($g['titre'] ?: 'Galerie') ?>"
                                 style="height: 500px; object-fit: cover;"
                                 onerror="this.onerror=null;this.src='data:image/svg+xml;utf8,<svg xmlns=%22http://www.w3.org/2000/svg%22 width=%221200%22 height=%22500%22><rect width=%221200%22 height=%22500%22 fill=%22%23E2E8F0%22/><text x=%2250%25%22 y=%2250%25%22 text-anchor=%22middle%22 fill=%22%2394A3B8%22 font-size=%2224%22 dy=%22.3em%22>Image introuvable</text></svg>'">
                        </div>
                    <?php endforeach; ?>
                </div>

                <button class="carousel-control-prev" type="button" data-bs-target="#galerieCarousel" data-bs-slide="prev">
                    <span class="carousel-control-prev-icon rounded-circle p-4" style="background-color: rgba(10, 37, 64, 0.85);"></span>
                    <span class="visually-hidden">Précédent</span>
                </button>
                <button class="carousel-control-next" type="button" data-bs-target="#galerieCarousel" data-bs-slide="next">
                    <span class="carousel-control-next-icon rounded-circle p-4" style="background-color: rgba(10, 37, 64, 0.85);"></span>
                    <span class="visually-hidden">Suivant</span>
                </button>
            </div>
        </div>
        <?php else: ?>
            <div class="text-center text-secondary py-5 reveal">
                <i class="fas fa-images" style="font-size: 3rem; color: #CBD5E1;"></i>
                <p class="mt-3 mb-0">Aucune image dans la galerie pour le moment.</p>
            </div>
        <?php endif; ?>
    </div>
</section>

<!-- ===== ACTUALITÉS ===== -->
<section id="actualites" class="py-5" style="background: #F8FAFC;">
    <div class="container py-4">
        <div class="text-center mb-5 reveal">
            <span class="badge rounded-pill fw-bold px-3 py-2 mb-3 text-uppercase"
                  style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.7rem; letter-spacing: 0.15em;">
                Actualités
            </span>
            <h2 class="fw-black mb-0"
                style="font-family: 'Playfair Display', serif; font-size: 2.5rem; color: #0A2540;">
                Dernières <span style="color: #D4AF37;">actualités</span>
            </h2>
        </div>

        <div class="card border-0 shadow-sm rounded-4 overflow-hidden reveal">
            <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2 py-3 px-4 border-0"
                 style="background: linear-gradient(135deg, #0A2540 0%, #1E3A5F 100%);">
                <span class="text-white fw-semibold">
                    <i class="fas fa-newspaper me-2" style="color: #D4AF37;"></i> Dernières actualités
                </span>
                <?php if($peut_gerer_actualites): ?>
                    <div class="d-flex gap-2">
                        <a href="admin_actualites.php" class="btn btn-sm rounded-pill fw-semibold"
                           style="background: rgba(255,255,255,0.15); color: white; border: 1px solid rgba(255,255,255,0.3);">
                            <i class="fas fa-cog me-1"></i> Gérer
                        </a>
                        <button class="btn btn-sm rounded-pill fw-semibold"
                                style="background: #D4AF37; color: #0A2540; border: none;"
                                data-bs-toggle="modal" data-bs-target="#ajouterActuModal">
                            <i class="fas fa-plus me-1"></i> Ajouter
                        </button>
                    </div>
                <?php endif; ?>
            </div>

            <div class="card-body p-4">
                <?php if(count($dernieres_actus) > 0): ?>
                    <div class="row g-4">
                        <?php $i = 0; foreach($dernieres_actus as $actu): ?>
                            <div class="col-md-6 col-lg-4 reveal" data-delay="<?= ($i % 3) * 150 ?>">
                                <div class="card h-100 border rounded-4 overflow-hidden shadow-sm">
                                    <?php if(!empty($actu['image'])): ?>
                                        <img src="uploads/actualites/<?= htmlspecialchars($actu['image']) ?>"
                                             class="card-img-top"
                                             alt="<?= htmlspecialchars($actu['titre']) ?>"
                                             style="height:180px;object-fit:cover;">
                                    <?php else: ?>
                                        <div class="card-img-top d-flex align-items-center justify-content-center"
                                             style="height:180px; background: linear-gradient(135deg, #0A2540 0%, #1E3A5F 100%); color:white;">
                                            <i class="fas fa-newspaper" style="font-size:3rem; opacity:0.5;"></i>
                                        </div>
                                    <?php endif; ?>

                                    <div class="card-body">
                                        <?php if($actu['important'] == 1): ?>
                                            <span class="badge rounded-pill mb-2 fw-semibold"
                                                  style="background: #D4AF37; color: #0A2540;">
                                                ⭐ À la une
                                            </span>
                                        <?php endif; ?>
                                        <h5 class="card-title fw-bold" style="color: #0A2540; font-size: 1.05rem;">
                                            <?= htmlspecialchars($actu['titre']) ?>
                                        </h5>
                                        <p class="card-text text-secondary small mb-0">
                                            <?= htmlspecialchars(substr(strip_tags($actu['contenu']), 0, 120)) ?>...
                                        </p>
                                    </div>

                                    <div class="card-footer bg-transparent border-0 pt-0">
                                        <small class="text-secondary">
                                            <i class="fas fa-calendar-alt me-1" style="color: #D4AF37;"></i>
                                            <?= date('d/m/Y', strtotime($actu['date_publication'])) ?>
                                        </small>
                                    </div>
                                </div>
                            </div>
                        <?php $i++; endforeach; ?>
                    </div>

                    <?php if($total_actus > 5): ?>
                        <div class="text-center mt-4">
                            <a href="#" class="btn btn-sm rounded-pill fw-semibold px-4"
                               style="border: 1px solid #0A2540; color: #0A2540;">
                                <i class="fas fa-eye me-1"></i> Voir toutes les actualités
                            </a>
                        </div>
                    <?php endif; ?>
                <?php else: ?>
                    <div class="text-center py-5 text-secondary">
                        <i class="fas fa-newspaper" style="font-size: 2.5rem; color: #CBD5E1;"></i>
                        <p class="mt-3 mb-3">Aucune actualité disponible pour le moment</p>
                        <?php if($peut_gerer_actualites): ?>
                            <button class="btn rounded-pill fw-semibold px-4"
                                    style="background: #0A2540; color: white; border: none;"
                                    data-bs-toggle="modal" data-bs-target="#ajouterActuModal">
                                <i class="fas fa-plus me-1"></i> Ajouter la première actualité
                            </button>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</section>

<!-- ===== CONTACT ===== -->
<section id="contact" class="py-5" style="background: white;">
    <div class="container py-4">
        <div class="row g-5 justify-content-center">
            <div class="col-lg-8 reveal-left">
                <span class="badge rounded-pill fw-bold px-3 py-2 mb-3 text-uppercase"
                      style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.7rem; letter-spacing: 0.15em;">
                    Contact
                </span>
                <h2 class="fw-black mb-3"
                    style="font-family: 'Playfair Display', serif; font-size: 2.5rem; color: #0A2540;">
                    Prenez <span style="color: #D4AF37;">contact</span> avec nous
                </h2>
                <p class="text-secondary mb-4" style="font-size: 1.05rem;">
                    Nous sommes à votre disposition pour toute information.
                </p>

                <div class="d-flex flex-column gap-3">
                    <div class="d-flex gap-3">
                        <div class="d-flex align-items-center justify-content-center rounded-3 flex-shrink-0"
                             style="width: 56px; height: 56px; background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 1.5rem;">
                            <i class="fas fa-map-marker-alt"></i>
                        </div>
                        <div>
                            <h6 class="fw-bold mb-1" style="color: #0A2540;">Adresse</h6>
                            <p class="text-secondary small mb-0"><?= nl2br(htmlspecialchars((string)$etablissement['adresse'], ENT_QUOTES, 'UTF-8')) ?></p>
                        </div>
                    </div>

                    <div class="d-flex gap-3">
                        <div class="d-flex align-items-center justify-content-center rounded-3 flex-shrink-0"
                             style="width: 56px; height: 56px; background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 1.5rem;">
                            <i class="fas fa-phone"></i>
                        </div>
                        <div>
                            <h6 class="fw-bold mb-1" style="color: #0A2540;">Téléphone</h6>
                            <p class="text-secondary small mb-0"><?= htmlspecialchars((string)$etablissement['telephone'], ENT_QUOTES, 'UTF-8') ?></p>
                        </div>
                    </div>

                    <div class="d-flex gap-3">
                        <div class="d-flex align-items-center justify-content-center rounded-3 flex-shrink-0"
                             style="width: 56px; height: 56px; background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 1.5rem;">
                            <i class="fas fa-envelope"></i>
                        </div>
                        <div>
                            <h6 class="fw-bold mb-1" style="color: #0A2540;">Email</h6>
                            <p class="text-secondary small mb-0"><?= htmlspecialchars((string)$etablissement['email'], ENT_QUOTES, 'UTF-8') ?></p>
                        </div>
                    </div>
                </div>
            </div>

        </div>
    </div>
</section>

<!-- ===== FOOTER ===== -->
<footer style="background: linear-gradient(180deg, #0A2540 0%, #051A2E 100%); color: white; padding: 60px 0 20px; border-top: 3px solid #D4AF37;">
    <div class="container">
        <div class="row g-4">
            <div class="col-lg-4">
                <div class="mb-3">
                    <span class="d-block fw-black" style="font-family: 'Playfair Display', serif; font-size: 1.75rem; color: white; line-height: 1.1;">
                        Henri Asnath
                    </span>
                    <span class="d-block fw-bold text-uppercase" style="color: #D4AF37; font-size: 0.7rem; letter-spacing: 0.25em;">
                        Centre Scolaire
                    </span>
                </div>
                <p class="text-white-50 mb-3" style="line-height: 1.8;">
                    Une éducation d'excellence pour former l'élite de demain.
                </p>
                <div class="d-flex gap-2">
                    <a href="#" class="d-flex align-items-center justify-content-center rounded-circle text-decoration-none"
                       style="width: 40px; height: 40px; border: 1px solid rgba(255,255,255,0.2); color: #CBD5E1;">
                        <i class="fab fa-facebook-f"></i>
                    </a>
                    <a href="#" class="d-flex align-items-center justify-content-center rounded-circle text-decoration-none"
                       style="width: 40px; height: 40px; border: 1px solid rgba(255,255,255,0.2); color: #CBD5E1;">
                        <i class="fab fa-twitter"></i>
                    </a>
                    <a href="#" class="d-flex align-items-center justify-content-center rounded-circle text-decoration-none"
                       style="width: 40px; height: 40px; border: 1px solid rgba(255,255,255,0.2); color: #CBD5E1;">
                        <i class="fab fa-youtube"></i>
                    </a>
                    <a href="#" class="d-flex align-items-center justify-content-center rounded-circle text-decoration-none"
                       style="width: 40px; height: 40px; border: 1px solid rgba(255,255,255,0.2); color: #CBD5E1;">
                        <i class="fab fa-instagram"></i>
                    </a>
                </div>
            </div>

            <div class="col-lg-2 col-md-4">
                <h6 class="fw-bold text-uppercase mb-3" style="font-size: 0.85rem; letter-spacing: 0.1em; color: white;">
                    Liens rapides
                </h6>
                <ul class="list-unstyled mb-0">
                    <li class="py-1"><a href="#accueil" class="text-decoration-none" style="color: #CBD5E1;">Accueil</a></li>
                    <li class="py-1"><a href="#a-propos" class="text-decoration-none" style="color: #CBD5E1;">À propos</a></li>
                    <li class="py-1"><a href="#programmes" class="text-decoration-none" style="color: #CBD5E1;">Programmes</a></li>
                    <li class="py-1"><a href="#frais" class="text-decoration-none" style="color: #CBD5E1;">Frais</a></li>
                </ul>
            </div>

            <div class="col-lg-3 col-md-4">
                <h6 class="fw-bold text-uppercase mb-3" style="font-size: 0.85rem; letter-spacing: 0.1em; color: white;">
                    Horaires
                </h6>
                <ul class="list-unstyled mb-0">
                    <li class="py-1 text-white-50"><span class="text-white fw-semibold">Lundi - Vendredi</span> 7h30 - 17h00</li>
                    <li class="py-1 text-white-50"><span class="text-white fw-semibold">Samedi</span> 8h00 - 12h00</li>
                    <li class="py-1 text-white-50"><span class="text-white fw-semibold">Dimanche</span> Fermé</li>
                </ul>
            </div>
        </div>

        <hr style="border-color: rgba(255,255,255,0.08); margin: 40px 0 20px;">

        <div class="text-center">
            <p class="mb-0 text-white-50 small">
                &copy; <?= date('Y') ?> <?= htmlspecialchars($etablissement['nom'], ENT_QUOTES, 'UTF-8') ?>. Tous droits réservés.
            </p>
        </div>
    </div>
</footer>

<?php if($peut_gerer_actualites): ?>
<!-- ===== MODAL AJOUTER ACTUALITÉ ===== -->
<div class="modal fade" id="ajouterActuModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 rounded-4 overflow-hidden">
            <div class="modal-header text-white border-0" style="background: linear-gradient(135deg, #0A2540 0%, #1E3A5F 100%);">
                <h5 class="modal-title fw-bold">
                    <i class="fas fa-plus me-2" style="color: #D4AF37;"></i> Ajouter une actualité
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <form method="POST" action="admin_actualites.php" enctype="multipart/form-data">
                    <input type="hidden" name="action" value="ajouter_actualite">

                    <div class="mb-3">
                        <label class="form-label fw-semibold">Titre *</label>
                        <input type="text" name="titre" class="form-control form-control-lg rounded-3"
                               placeholder="Titre de l'actualité" required
                               style="border: 2px solid #E2E8F0;">
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-semibold">Contenu *</label>
                        <textarea name="contenu" class="form-control rounded-3" rows="4"
                                  placeholder="Contenu de l'actualité..." required
                                  style="border: 2px solid #E2E8F0;"></textarea>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-semibold">Image (optionnelle)</label>
                        <input type="file" name="image" class="form-control rounded-3" accept="image/*">
                        <small class="text-secondary">Formats acceptés : JPG, PNG, GIF, WEBP</small>
                    </div>

                    <div class="row">
                        <div class="col-md-6">
                            <div class="form-check mb-3">
                                <input type="checkbox" name="publie" class="form-check-input" id="publie_rapide" checked>
                                <label class="form-check-label" for="publie_rapide">Publier immédiatement</label>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-check mb-3">
                                <input type="checkbox" name="important" class="form-check-input" id="important_rapide">
                                <label class="form-check-label" for="important_rapide">⭐ Mettre à la une</label>
                            </div>
                        </div>
                    </div>

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn rounded-pill fw-semibold px-4 text-white"
                                style="background: #0A2540; border: none;">
                            <i class="fas fa-save me-1"></i> Publier
                        </button>
                        <button type="button" class="btn btn-secondary rounded-pill fw-semibold px-4"
                                data-bs-dismiss="modal">
                            Annuler
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- ===== BOOTSTRAP JS ===== -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<!-- ===== SCRIPTS PERSONNALISÉS ===== -->
<script>
document.addEventListener('DOMContentLoaded', function() {

    // ============================================================
    // 1. HEADER STICKY DYNAMIQUE
    // ============================================================
    const navbar = document.getElementById('mainNavbar');
    const SCROLL_THRESHOLD = 100;

    function handleScroll() {
        if (window.scrollY > SCROLL_THRESHOLD) {
            navbar.style.background = 'rgba(10, 37, 64, 0.98)';
            navbar.style.backdropFilter = 'blur(20px)';
            navbar.style.webkitBackdropFilter = 'blur(20px)';
            navbar.style.boxShadow = '0 4px 30px rgba(0, 0, 0, 0.25)';
            navbar.style.paddingTop = '10px';
            navbar.style.paddingBottom = '10px';
        } else {
            navbar.style.background = 'transparent';
            navbar.style.backdropFilter = 'none';
            navbar.style.webkitBackdropFilter = 'none';
            navbar.style.boxShadow = 'none';
            navbar.style.paddingTop = '16px';
            navbar.style.paddingBottom = '16px';
        }
    }
    window.addEventListener('scroll', handleScroll);
    handleScroll();

    // ============================================================
    // 2. CARROUSEL AUTO
    // ============================================================
    const carousel = document.getElementById('galerieCarousel');
    if (carousel) {
        new bootstrap.Carousel(carousel, {
            interval: 4000,
            pause: 'hover',
            wrap: true
        });
    }

    // ============================================================
    // 3. FERMER LE MENU MOBILE AU CLIC
    // ============================================================
    document.querySelectorAll('#navbarNav .nav-link').forEach(link => {
        link.addEventListener('click', () => {
            const navbarCollapse = document.getElementById('navbarNav');
            if (navbarCollapse.classList.contains('show')) {
                const bsCollapse = bootstrap.Collapse.getInstance(navbarCollapse)
                                || new bootstrap.Collapse(navbarCollapse);
                bsCollapse.hide();
            }
        });
    });

    // ============================================================
    // 4. SMOOTH SCROLL
    // ============================================================
    document.querySelectorAll('a[href^="#"]').forEach(anchor => {
        anchor.addEventListener('click', function(e) {
            const target = document.querySelector(this.getAttribute('href'));
            if (target) {
                e.preventDefault();
                const offsetTop = target.offsetTop - 80;
                window.scrollTo({ top: offsetTop, behavior: 'smooth' });
            }
        });
    });

    // ============================================================
    // 5. ANIMATION REVEAL AU SCROLL (Intersection Observer)
    // ============================================================
    const revealElements = document.querySelectorAll('.reveal, .reveal-left, .reveal-right');

    revealElements.forEach(el => {
        el.style.opacity = '0';
        el.style.transition = 'opacity 0.8s cubic-bezier(0.4, 0, 0.2, 1), transform 0.8s cubic-bezier(0.4, 0, 0.2, 1)';
        el.style.willChange = 'opacity, transform';

        if (el.classList.contains('reveal-left')) {
            el.style.transform = 'translateX(-50px)';
        } else if (el.classList.contains('reveal-right')) {
            el.style.transform = 'translateX(50px)';
        } else {
            el.style.transform = 'translateY(40px)';
        }
    });

    const revealObserver = new IntersectionObserver((entries) => {
        entries.forEach(entry => {
            if (entry.isIntersecting) {
                const el = entry.target;
                const delay = parseInt(el.dataset.delay || 0);

                setTimeout(() => {
                    el.style.opacity = '1';
                    el.style.transform = 'translate(0, 0)';
                }, delay);

                revealObserver.unobserve(el);
            }
        });
    }, {
        threshold: 0.12,
        rootMargin: '0px 0px -60px 0px'
    });

    revealElements.forEach(el => revealObserver.observe(el));

});
</script>

</body>
</html>